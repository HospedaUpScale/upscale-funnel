<?php

namespace App\Billing;

use App\Pix\Emv\EmvPayloadBuilder;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Financeiro da upScale: plano de cobrança de cada cliente, faturas por ciclo, linhas da
 * fatura, snapshot congelado do período, Pix copia e cola, baixa, cancelamento/estorno,
 * custos e histórico (audit_log).
 *
 * Plano de cobrança (billing_accounts): % sobre as vendas (commission_pct), valor fixo por
 * ciclo (fixed_fee), valor por venda (per_sale_fee) e mínimo do mês (monthly_minimum),
 * em qualquer combinação. Ciclos: diário, semanal, quinzenal, mensal ou fim da ação.
 *
 * Métodos públicos estáveis usados por outras frentes:
 *   - markPaid($pdo, $invoiceId, $source, $meta)  → baixa idempotente (frentes 9 e 10)
 *   - markViewed($pdo, $invoiceId, $meta)         → cliente abriu o relatório (frente 9)
 *   - snapshot($pdo, $invoiceId)                  → dados congelados do período (frente 9)
 *   - invoice(), lines(), settings(), pixCopyPaste()
 */
class Billing
{
    public const COLLECTION = ['invoice' => 'Fatura para o cliente', 'split' => 'Split no gateway (já recebe a cada Pix)'];
    public const CYCLES = ['daily' => 'Diário', 'weekly' => 'Semanal', 'biweekly' => 'Quinzenal', 'monthly' => 'Mensal', 'end_of_action' => 'Fim da ação'];
    public const STATUSES = ['open', 'sent', 'viewed', 'paid', 'overdue', 'cancelled', 'refunded'];
    public const STATUS_LABELS = [
        'open' => 'Rascunho', 'sent' => 'Enviada', 'viewed' => 'Vista pelo cliente', 'paid' => 'Paga',
        'overdue' => 'Vencida', 'cancelled' => 'Cancelada', 'refunded' => 'Estornada',
    ];
    /** Status que ainda esperam pagamento. */
    public const UNPAID = ['open', 'sent', 'viewed', 'overdue'];
    public const SETTINGS = ['pix_key', 'merchant_name', 'merchant_city', 'due_days', 'message_intro'];
    public const SALES_BASES = ['pages' => 'Vendas das páginas (upsell, downsell, live)', 'all' => 'Faturamento total (rifa + páginas)'];
    public const LINE_KINDS = [
        'sales_pct' => 'Comissão sobre as vendas', 'per_sale' => 'Valor por venda', 'fixed' => 'Valor fixo',
        'minimum' => 'Complemento do mínimo', 'adjustment' => 'Ajuste', 'discount' => 'Desconto',
    ];
    public const EXPENSE_CATEGORIES = [
        'trafego' => 'Tráfego', 'ferramentas' => 'Ferramentas e sistemas', 'equipe' => 'Equipe e freelas',
        'impostos' => 'Impostos e taxas', 'gateway' => 'Taxas de pagamento', 'outros' => 'Outros',
    ];
    public const SNAPSHOT_VERSION = 1;

    // ══════════════════════════════════════════════════════════════════
    // Cadastro e plano de cobrança
    // ══════════════════════════════════════════════════════════════════

    public static function defaultAccount(int $workspaceId): array
    {
        return [
            'workspace_id' => $workspaceId, 'legal_name' => '', 'document' => '', 'contact_name' => '',
            'whatsapp' => '', 'email' => '', 'commission_pct' => 0.0, 'billing_cycle' => 'weekly',
            'notes' => '', 'is_active' => 1, 'configured' => false, 'plan_label' => 'Sem plano', // sem % presumida (D-31)
            'plan_name' => '', 'fixed_fee' => 0.0, 'per_sale_fee' => 0.0, 'monthly_minimum' => 0.0, 'sales_base' => 'pages', 'collection_method' => 'invoice',
        ];
    }

    public static function accounts(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SELECT * FROM billing_accounts')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $out[(int)$a['workspace_id']] = self::castAccount($a);
        }
        return $out;
    }

    public static function account(PDO $pdo, int $workspaceId): array
    {
        $st = $pdo->prepare('SELECT * FROM billing_accounts WHERE workspace_id = ?');
        $st->execute([$workspaceId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        return $a ? self::castAccount($a) : self::defaultAccount($workspaceId);
    }

    private static function castAccount(array $a): array
    {
        $a += ['plan_name' => '', 'fixed_fee' => 0, 'per_sale_fee' => 0, 'monthly_minimum' => 0, 'sales_base' => 'pages', 'collection_method' => 'invoice'];
        $a['workspace_id'] = (int)$a['workspace_id'];
        $a['commission_pct'] = (float)$a['commission_pct'];
        foreach (['fixed_fee', 'per_sale_fee', 'monthly_minimum'] as $k) $a[$k] = (float)$a[$k];
        $a['plan_name'] = (string)($a['plan_name'] ?? '');
        $a['sales_base'] = isset(self::SALES_BASES[$a['sales_base']]) ? $a['sales_base'] : 'pages';
        $a['collection_method'] = isset(self::COLLECTION[$a['collection_method']]) ? $a['collection_method'] : 'invoice';
        $a['is_active'] = (int)$a['is_active'];
        $a['configured'] = true;
        $a['plan_label'] = self::planLabel($a);
        return $a;
    }

    /** Valida e normaliza o cadastro + plano vindo do painel. */
    public static function normalizeAccount(array $in): array
    {
        $pct = self::money($in['commission_pct'] ?? 0);
        if ($pct < 0 || $pct > 100) throw new \InvalidArgumentException('A % de comissão precisa ficar entre 0 e 100.');
        $cycle = (string)($in['billing_cycle'] ?? 'weekly');
        if (!isset(self::CYCLES[$cycle])) throw new \InvalidArgumentException('Ciclo de cobrança inválido.');
        $phone = self::digits((string)($in['whatsapp'] ?? ''));
        if ($phone !== '' && (strlen($phone) < 10 || strlen($phone) > 13)) throw new \InvalidArgumentException('WhatsApp inválido: use DDD + número.');
        $doc = self::digits((string)($in['document'] ?? ''));
        if ($doc !== '' && !in_array(strlen($doc), [11, 14], true)) throw new \InvalidArgumentException('CPF/CNPJ inválido.');
        $email = trim((string)($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('E-mail inválido.');
        $fees = [];
        foreach (['fixed_fee' => 'O valor fixo', 'per_sale_fee' => 'O valor por venda', 'monthly_minimum' => 'O mínimo do mês'] as $k => $label) {
            $v = self::money($in[$k] ?? 0);
            if ($v < 0 || $v > 10000000) throw new \InvalidArgumentException($label . ' precisa ser zero ou positivo.');
            $fees[$k] = round($v, 2);
        }
        $collection = (string)($in['collection_method'] ?? 'invoice');
        if (!isset(self::COLLECTION[$collection])) throw new \InvalidArgumentException('Forma de recebimento inválida.');
        $base = (string)($in['sales_base'] ?? 'pages');
        if (!isset(self::SALES_BASES[$base])) throw new \InvalidArgumentException('Base de vendas inválida.');
        return [
            'legal_name'      => mb_substr(trim(strip_tags((string)($in['legal_name'] ?? ''))), 0, 160),
            'document'        => $doc,
            'contact_name'    => mb_substr(trim(strip_tags((string)($in['contact_name'] ?? ''))), 0, 120),
            'whatsapp'        => $phone,
            'email'           => mb_substr($email, 0, 160),
            'commission_pct'  => round($pct, 2),
            'billing_cycle'   => $cycle,
            'notes'           => mb_substr(trim(strip_tags((string)($in['notes'] ?? ''))), 0, 1000),
            'is_active'       => filter_var($in['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'plan_name'       => mb_substr(trim(strip_tags((string)($in['plan_name'] ?? ''))), 0, 80),
            'fixed_fee'       => $fees['fixed_fee'],
            'per_sale_fee'    => $fees['per_sale_fee'],
            'monthly_minimum' => $fees['monthly_minimum'],
            'sales_base'      => $base,
            'collection_method' => $collection,
        ];
    }

    /**
     * Salva cadastro e plano. Campos que não vieram são mantidos (o painel antigo só manda
     * o cadastro básico e não pode zerar o plano).
     */
    public static function saveAccount(PDO $pdo, int $workspaceId, array $in, ?array $actor = null): array
    {
        $before = self::account($pdo, $workspaceId);
        $merged = array_merge(array_diff_key($before, array_flip(['workspace_id', 'configured', 'plan_label', 'created_at', 'updated_at'])), $in);
        $a = self::normalizeAccount($merged);
        $exists = $pdo->prepare('SELECT 1 FROM billing_accounts WHERE workspace_id = ?');
        $exists->execute([$workspaceId]);
        $cols = array_keys($a);
        if ($exists->fetchColumn()) {
            $set = implode(', ', array_map(fn($c) => "$c = ?", $cols));
            $pdo->prepare("UPDATE billing_accounts SET $set, updated_at = CURRENT_TIMESTAMP WHERE workspace_id = ?")
                ->execute(array_merge(array_values($a), [$workspaceId]));
        } else {
            $pdo->prepare('INSERT INTO billing_accounts (workspace_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')')
                ->execute(array_merge([$workspaceId], array_values($a)));
        }
        $after = self::account($pdo, $workspaceId);
        if ($actor !== null) {
            $changed = [];
            foreach ($a as $k => $v) if (($before[$k] ?? null) != $v) $changed[$k] = ['de' => $before[$k] ?? null, 'para' => $v];
            self::audit($pdo, 'save_plan', null, $workspaceId, 'alterou o plano de cobrança: ' . $after['plan_label'], ['mudancas' => $changed], $actor);
        }
        return $after;
    }

    /** "10% das vendas", "8% + mín. R$ 5 mil", "R$ 2 mil fixo + R$ 3 por venda". */
    public static function planLabel(array $plan): string
    {
        $pct = (float)($plan['commission_pct'] ?? 0);
        $parts = [];
        if ($pct > 0) $parts[] = self::pctText($pct) . (($plan['sales_base'] ?? 'pages') === 'all' ? ' do faturamento' : ' das vendas');
        if ((float)($plan['per_sale_fee'] ?? 0) > 0) $parts[] = self::brlShort((float)$plan['per_sale_fee']) . ' por venda';
        if ((float)($plan['fixed_fee'] ?? 0) > 0) $parts[] = self::brlShort((float)$plan['fixed_fee']) . ' fixo';
        $min = (float)($plan['monthly_minimum'] ?? 0);
        if (!$parts) return $min > 0 ? 'Mínimo de ' . self::brlShort($min) . ' por mês' : 'Sem cobrança';
        $label = implode(' + ', $parts);
        if ($min > 0) $label .= count($parts) > 1 ? ' (mín. ' . self::brlShort($min) . ')' : ' + mín. ' . self::brlShort($min);
        return $label;
    }

    // ══════════════════════════════════════════════════════════════════
    // Configurações da cobrança (chave Pix da upScale etc.)
    // ══════════════════════════════════════════════════════════════════

    public static function settings(PDO $pdo): array
    {
        $out = ['pix_key' => '', 'merchant_name' => 'UPSCALE', 'merchant_city' => 'SAO PAULO', 'due_days' => '2', 'message_intro' => ''];
        try {
            foreach ($pdo->query('SELECT setting_key, setting_value FROM billing_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (in_array($r['setting_key'], self::SETTINGS, true)) $out[$r['setting_key']] = (string)$r['setting_value'];
            }
        } catch (\PDOException $e) {
        }
        return $out;
    }

    public static function saveSettings(PDO $pdo, array $in, ?array $actor = null): array
    {
        $in = array_merge(self::settings($pdo), $in);
        $clean = [
            'pix_key'       => mb_substr(trim((string)($in['pix_key'] ?? '')), 0, 77),
            'merchant_name' => mb_substr(trim(strip_tags((string)($in['merchant_name'] ?? 'UPSCALE'))), 0, 25),
            'merchant_city' => mb_substr(trim(strip_tags((string)($in['merchant_city'] ?? 'SAO PAULO'))), 0, 15),
            'due_days'      => (string)max(0, min(30, (int)($in['due_days'] ?? 2))),
            'message_intro' => mb_substr(trim(strip_tags((string)($in['message_intro'] ?? ''))), 0, 400),
        ];
        foreach ($clean as $k => $v) {
            $pdo->prepare('DELETE FROM billing_settings WHERE setting_key = ?')->execute([$k]);
            $pdo->prepare('INSERT INTO billing_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
        }
        if ($actor !== null) self::audit($pdo, 'save_settings', null, null, 'alterou as configurações de cobrança (Pix da upScale)', ['pix_key' => self::maskKey($clean['pix_key']), 'due_days' => $clean['due_days']], $actor);
        return self::settings($pdo);
    }

    public static function maskKey(string $key): string
    {
        $key = trim($key);
        $n = mb_strlen($key);
        if ($n === 0) return '';
        if ($n <= 6) return str_repeat('•', $n);
        return mb_substr($key, 0, 3) . str_repeat('•', max(3, $n - 7)) . mb_substr($key, -4);
    }

    // ── Metas ──

    public static function goal(PDO $pdo, string $period): float
    {
        try {
            $st = $pdo->prepare('SELECT target_amount FROM platform_goals WHERE period = ?');
            $st->execute([$period]);
            return (float)($st->fetchColumn() ?: 0);
        } catch (\PDOException $e) {
            return 0.0;
        }
    }

    public static function saveGoal(PDO $pdo, string $period, float $target): void
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) throw new \InvalidArgumentException('Mês inválido.');
        if ($target < 0) throw new \InvalidArgumentException('A meta não pode ser negativa.');
        $pdo->prepare('DELETE FROM platform_goals WHERE period = ?')->execute([$period]);
        $pdo->prepare('INSERT INTO platform_goals (period, target_amount) VALUES (?, ?)')->execute([$period, round($target, 2)]);
    }

    // ══════════════════════════════════════════════════════════════════
    // Ciclos e cálculo
    // ══════════════════════════════════════════════════════════════════

    public static function today(): DateTimeImmutable
    {
        return (new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->setTime(0, 0);
    }

    /** Período fechado mais recente do ciclo (o que já pode ser cobrado). null = fim da ação (manual). */
    public static function periodFor(string $cycle, ?DateTimeImmutable $today = null): ?array
    {
        $today = ($today ?? self::today())->setTime(0, 0);
        if ($cycle === 'daily') {
            $d = $today->modify('-1 day')->format('Y-m-d');
            return [$d, $d];
        }
        if ($cycle === 'weekly') {
            // Semana de segunda a domingo; a última semana completa.
            $dow = (int)$today->format('N');
            $lastSunday = $today->modify('-' . $dow . ' days');
            return [$lastSunday->modify('-6 days')->format('Y-m-d'), $lastSunday->format('Y-m-d')];
        }
        if ($cycle === 'biweekly') {
            // Quinzenas 1–15 e 16–fim do mês.
            if ((int)$today->format('j') >= 16) return [$today->format('Y-m-01'), $today->format('Y-m-15')];
            $prev = $today->modify('first day of previous month');
            return [$prev->format('Y-m-16'), $prev->format('Y-m-t')];
        }
        if ($cycle === 'monthly') {
            $prev = $today->modify('first day of previous month');
            return [$prev->format('Y-m-01'), $prev->format('Y-m-t')];
        }
        return null;
    }

    public static function commission(float $revenue, float $pct): float
    {
        return round($revenue * $pct / 100, 2);
    }

    /**
     * Linhas da fatura a partir do plano (função pura, testável).
     * $minimum = null: não aplica mínimo neste período; senão ['month' => 'YYYY-MM', 'billed' => já faturado no mês].
     *
     * @return array{lines: array<int,array>, subtotal: float, total: float}
     */
    public static function computeLines(array $plan, float $baseRevenue, int $salesCount, ?array $minimum = null): array
    {
        $lines = [];
        $pct = (float)($plan['commission_pct'] ?? 0);
        $baseLabel = ($plan['sales_base'] ?? 'pages') === 'all' ? 'do faturamento' : 'das vendas das páginas';
        if ($pct > 0) {
            $lines[] = ['kind' => 'sales_pct', 'description' => self::pctText($pct) . ' ' . $baseLabel . ' (' . self::brl($baseRevenue) . ')',
                'quantity' => 1, 'base_amount' => round($baseRevenue, 2), 'rate' => $pct, 'amount' => self::commission($baseRevenue, $pct)];
        }
        $per = (float)($plan['per_sale_fee'] ?? 0);
        if ($per > 0) {
            $lines[] = ['kind' => 'per_sale', 'description' => $salesCount . ' venda' . ($salesCount === 1 ? '' : 's') . ' × ' . self::brl($per),
                'quantity' => $salesCount, 'base_amount' => round($baseRevenue, 2), 'rate' => $per, 'amount' => round($salesCount * $per, 2)];
        }
        $fixed = (float)($plan['fixed_fee'] ?? 0);
        if ($fixed > 0) {
            $lines[] = ['kind' => 'fixed', 'description' => 'Valor fixo do ciclo', 'quantity' => 1, 'base_amount' => 0, 'rate' => $fixed, 'amount' => round($fixed, 2)];
        }
        $subtotal = round(array_sum(array_column($lines, 'amount')), 2);
        $total = $subtotal;
        $min = (float)($plan['monthly_minimum'] ?? 0);
        if ($minimum !== null && $min > 0) {
            $topup = round($min - ((float)($minimum['billed'] ?? 0) + $subtotal), 2);
            if ($topup > 0) {
                $lines[] = ['kind' => 'minimum', 'description' => 'Complemento do mínimo de ' . self::monthName((string)$minimum['month']) . ' (' . self::brl($min) . ')',
                    'quantity' => 1, 'base_amount' => round((float)($minimum['billed'] ?? 0) + $subtotal, 2), 'rate' => $min, 'amount' => $topup];
                $total = round($total + $topup, 2);
            }
        }
        return ['lines' => $lines, 'subtotal' => $subtotal, 'total' => $total];
    }

    /**
     * Comissão ESTIMADA de um movimento, com a mesma conta da fatura (D-31): % e valor por venda sobre a base
     * do plano (páginas ou tudo). O valor fixo e o mínimo do mês não dependem da venda: entram só na fatura.
     * Sem plano cadastrado devolve null (a tela mostra "sem plano", nunca uma % presumida).
     */
    public static function estimate(?array $plan, float $pagesRevenue, int $pagesCount, float $raffleRevenue = 0.0, int $raffleCount = 0): ?float
    {
        if (!$plan || empty($plan['configured'])) return null;
        $all = ($plan['sales_base'] ?? 'pages') === 'all';
        $variable = ['fixed_fee' => 0, 'monthly_minimum' => 0] + $plan;
        return self::computeLines($variable, $all ? round($pagesRevenue + $raffleRevenue, 2) : $pagesRevenue, $pagesCount + ($all ? $raffleCount : 0))['total'];
    }

    /**
     * FATURADO (faturas cujo período termina no intervalo) e RECEBIDO (pagas no intervalo, dia de Brasília).
     * Split: o fechamento diário já nasce pago, então o recebido é o que caiu no split.
     * @param int[] $workspaceIds
     * @return array<int,array{invoiced:float,received:float}>
     */
    public static function billedAndReceived(PDO $pdo, array $workspaceIds, string $from, string $to): array
    {
        $out = [];
        if (!$workspaceIds) return $out;
        [$startUtc, $endUtc] = SalesLedger::utcBounds($from, $to);
        $in = implode(',', array_fill(0, count($workspaceIds), '?'));
        $st = $pdo->prepare("SELECT workspace_id,
                SUM(CASE WHEN period_end >= ? AND period_end <= ? THEN amount ELSE 0 END) AS invoiced,
                SUM(CASE WHEN status = 'paid' AND paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END) AS received
            FROM billing_invoices WHERE workspace_id IN ($in) AND status NOT IN ('cancelled', 'refunded') GROUP BY workspace_id");
        $st->execute(array_merge([$from, $to, $startUtc, $endUtc], array_values($workspaceIds)));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['workspace_id']] = ['invoiced' => round((float)$r['invoiced'], 2), 'received' => round((float)$r['received'], 2)];
        }
        return $out;
    }

    /**
     * Mês cujo mínimo é conferido nesta fatura: a fatura cujo período contém o último dia
     * do mês fecha o mínimo daquele mês. O "já faturado" soma o subtotal (sem mínimo) das
     * outras faturas do cliente com início no mesmo mês (não canceladas nem estornadas).
     */
    public static function minimumContext(PDO $pdo, int $workspaceId, string $from, string $to, ?int $excludeInvoiceId = null): ?array
    {
        $month = null;
        for ($d = new DateTimeImmutable($from), $end = new DateTimeImmutable($to), $i = 0; $d <= $end && $i < 400; $d = $d->modify('+1 day'), $i++) {
            if ($d->format('Y-m-d') === $d->format('Y-m-t')) $month = $d->format('Y-m');
        }
        if ($month === null) return null;
        $st = $pdo->prepare("SELECT COALESCE(SUM(subtotal), 0) FROM billing_invoices WHERE workspace_id = ? AND status NOT IN ('cancelled', 'refunded')
            AND period_start >= ? AND period_start <= ? AND id <> ?");
        $st->execute([$workspaceId, $month . '-01', (new DateTimeImmutable($month . '-01'))->format('Y-m-t'), (int)$excludeInvoiceId]);
        return ['month' => $month, 'billed' => round((float)$st->fetchColumn(), 2)];
    }

    /** Vendas das páginas que entram na cobrança (sem Pix simulado), opcionalmente de uma campanha. */
    public static function billable(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null): array
    {
        $ledger = SalesLedger::load($pdo, [$workspaceId], $from, $to, false);
        return self::billableFromLedger($ledger, $campaignId);
    }

    private static function billableFromLedger(array $ledger, ?int $campaignId): array
    {
        $revenue = 0.0;
        $count = 0;
        foreach ($ledger['upsell'] as $u) {
            if ($campaignId !== null && (($ledger['offers'][$u['offer_id']]['campaign_id'] ?? null) !== $campaignId)) continue;
            $revenue += $u['amount'];
            $count++;
        }
        $raffle = array_sum(array_column($ledger['raffle'], 'amount'));
        return ['revenue' => round($revenue, 2), 'count' => $count, 'raffle' => round($raffle, 2), 'raffle_count' => count($ledger['raffle'])];
    }

    /** Cálculo completo da fatura de um cliente num período (sem gravar). */
    public static function preview(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null, ?int $excludeInvoiceId = null): array
    {
        $acc = self::account($pdo, $workspaceId);
        $ledger = SalesLedger::load($pdo, [$workspaceId], $from, $to, false);
        $b = self::billableFromLedger($ledger, $campaignId);
        $baseRevenue = $acc['sales_base'] === 'all' ? round($b['revenue'] + $b['raffle'], 2) : $b['revenue'];
        $baseCount = $acc['sales_base'] === 'all' ? $b['count'] + $b['raffle_count'] : $b['count'];
        $calc = self::computeLines($acc, $baseRevenue, $baseCount, self::minimumContext($pdo, $workspaceId, $from, $to, $excludeInvoiceId));
        return [
            'workspace_id'   => $workspaceId,
            'campaign_id'    => $campaignId,
            'period_start'   => $from,
            'period_end'     => $to,
            'upsell_revenue' => $b['revenue'],
            'sales_count'    => $b['count'],
            'raffle_revenue' => $b['raffle'],
            'base_revenue'   => $baseRevenue,
            'commission_pct' => $acc['commission_pct'],
            'plan_label'     => $acc['plan_label'],
            'cycle'          => $acc['billing_cycle'],
            'lines'          => $calc['lines'],
            'subtotal'       => $calc['subtotal'],
            'amount'         => $calc['total'],
        ];
    }

    public static function dedupeKey(int $workspaceId, string $from, string $to, ?int $campaignId): string
    {
        return $workspaceId . ':' . $from . ':' . $to . ':' . ($campaignId ?? 0);
    }

    /**
     * Cria a fatura (status "open" = rascunho), com linhas, snapshot congelado e Pix.
     * Fatura repetida para o mesmo cliente/período/campanha → DomainException.
     * $opts: origin ('manual'|'auto'), actor (quem gerou).
     */
    public static function createInvoice(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null, array $opts = []): array
    {
        $from = SalesLedger::cleanDate($from);
        $to = SalesLedger::cleanDate($to);
        if ($from > $to) throw new \InvalidArgumentException('Período inválido.');
        $key = self::dedupeKey($workspaceId, $from, $to, $campaignId);
        if ($id = self::invoiceIdByKey($pdo, $key)) throw new \DomainException('Já existe a fatura #' . $id . ' para esse período.');

        if (!self::account($pdo, $workspaceId)['configured']) throw new \DomainException('Cliente sem plano de cobrança. Cadastre o plano antes de gerar a fatura.');
        $p = self::preview($pdo, $workspaceId, $from, $to, $campaignId);
        $settings = self::settings($pdo);
        $due = self::today()->modify('+' . (int)$settings['due_days'] . ' days')->format('Y-m-d');
        $actor = $opts['actor'] ?? null;
        $actorName = $actor['name'] ?? null;

        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            try {
                $pdo->prepare('INSERT INTO billing_invoices (workspace_id, campaign_id, period_start, period_end, upsell_revenue, raffle_revenue, sales_count, commission_pct,
                    subtotal, amount, status, due_date, cycle, plan_label, dedupe_key, origin, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$workspaceId, $campaignId, $from, $to, $p['upsell_revenue'], $p['raffle_revenue'], $p['sales_count'], $p['commission_pct'],
                        $p['subtotal'], $p['amount'], 'open', $due, $p['cycle'], $p['plan_label'], $key, $opts['origin'] ?? 'manual', $actorName]);
            } catch (\PDOException $e) {
                if (stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) {
                    throw new \DomainException('Já existe uma fatura para esse período.');
                }
                throw $e;
            }
            $id = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO billing_invoice_lines (invoice_id, kind, description, quantity, base_amount, rate, amount, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($p['lines'] as $l) {
                $ins->execute([$id, $l['kind'], $l['description'], $l['quantity'], $l['base_amount'], $l['rate'], $l['amount'], $actorName]);
            }
            if ($p['amount'] > 0 && $settings['pix_key'] !== '') {
                $pdo->prepare("UPDATE billing_invoices SET pix_copy_paste = ?, gateway = 'pix_estatico' WHERE id = ?")
                    ->execute([self::pixCopyPaste($settings, $p['amount'], $id), $id]);
            }
            self::freezeSnapshot($pdo, $id);
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        self::audit($pdo, 'create_invoice', $id, $workspaceId, 'gerou a fatura #' . $id . ' de ' . self::brl($p['amount']) . ' (' . self::periodText($from, $to) . ')',
            ['origem' => $opts['origin'] ?? 'manual', 'plano' => $p['plan_label'], 'linhas' => $p['lines']], $actor);
        try { \App\Partners\Ledger::onInvoiceIssued($pdo, $id); } catch (\Throwable $e) {}
        return self::invoice($pdo, $id);
    }

    private static function invoiceIdByKey(PDO $pdo, string $key): ?int
    {
        $st = $pdo->prepare('SELECT id FROM billing_invoices WHERE dedupe_key = ?');
        $st->execute([$key]);
        $id = $st->fetchColumn();
        return $id ? (int)$id : null;
    }

    // ══════════════════════════════════════════════════════════════════
    // Geração do ciclo (botão e rotina automática)
    // ══════════════════════════════════════════════════════════════════

    /**
     * Prévia das faturas do ciclo: para cada cliente ativo com ciclo automático, o último
     * período fechado, o valor e se vai ser criada (ou por que não).
     */
    public static function cyclePreview(PDO $pdo, ?DateTimeImmutable $today = null, ?array $onlyWorkspaceIds = null): array
    {
        $names = self::clientNames($pdo);
        $out = [];
        foreach (self::accounts($pdo) as $wsId => $acc) {
            if (!$acc['is_active'] || !isset($names[$wsId])) continue;
            if ($onlyWorkspaceIds !== null && !in_array($wsId, $onlyWorkspaceIds, true)) continue;
            $period = self::periodFor($acc['billing_cycle'], $today);
            if (!$period) continue;
            $row = ['workspace_id' => $wsId, 'workspace_name' => $names[$wsId], 'cycle' => $acc['billing_cycle'], 'cycle_label' => self::CYCLES[$acc['billing_cycle']],
                'period_start' => $period[0], 'period_end' => $period[1], 'plan_label' => $acc['plan_label']];
            $existing = self::invoiceIdByKey($pdo, self::dedupeKey($wsId, $period[0], $period[1], null));
            if (($acc['collection_method'] ?? 'invoice') === 'split' && !$existing) {
                // Recebe por split: o fechamento sai sozinho já pago (settleSplit), nunca vira cobrança.
                $out[] = $row + ['action' => 'skip', 'reason' => 'Recebe por split no gateway: fecha sozinho, sem cobrança', 'amount' => 0, 'base_revenue' => 0, 'lines' => []];
                continue;
            }
            if ($existing) {
                $out[] = $row + ['action' => 'exists', 'reason' => 'Já faturado (#' . $existing . ')', 'invoice_id' => $existing, 'amount' => 0, 'base_revenue' => 0, 'lines' => []];
                continue;
            }
            $p = self::preview($pdo, $wsId, $period[0], $period[1]);
            $row += ['amount' => $p['amount'], 'base_revenue' => $p['base_revenue'], 'sales_count' => $p['sales_count'], 'lines' => $p['lines']];
            $out[] = $row + ($p['amount'] > 0 ? ['action' => 'create', 'reason' => ''] : ['action' => 'skip', 'reason' => 'Sem valor a cobrar no período']);
        }
        usort($out, fn($a, $b) => [$a['action'] !== 'create', -$a['amount']] <=> [$b['action'] !== 'create', -$b['amount']]);
        return $out;
    }

    /**
     * Gera as faturas do ciclo (idempotente: rodar de novo não duplica).
     * @return array{created: int[], skipped: int, total: float}
     */
    public static function generateCycle(PDO $pdo, ?array $actor = null, ?DateTimeImmutable $today = null, ?array $onlyWorkspaceIds = null, string $origin = 'auto'): array
    {
        $created = [];
        $skipped = 0;
        $total = 0.0;
        foreach (self::cyclePreview($pdo, $today, $onlyWorkspaceIds) as $row) {
            if ($row['action'] !== 'create') { $skipped++; continue; }
            try {
                $inv = self::createInvoice($pdo, $row['workspace_id'], $row['period_start'], $row['period_end'], null, ['origin' => $origin, 'actor' => $actor]);
                $created[] = $inv['id'];
                $total += $inv['amount'];
            } catch (\DomainException $e) {
                $skipped++;
            }
        }
        if ($created) {
            self::audit($pdo, 'generate_cycle', null, null, 'gerou ' . count($created) . ' fatura(s) do ciclo, total ' . self::brl($total), ['faturas' => $created, 'origem' => $origin], $actor);
        }
        return ['created' => $created, 'skipped' => $skipped, 'total' => round($total, 2)];
    }

    /**
     * Clientes com split no gateway: a parte da upScale já entra a cada Pix. Fecha o último período do
     * ciclo (diário: ontem) numa fatura que já nasce paga ("recebido por split"), sem cobrar o cliente.
     * Isso registra o que a upScale ganhou e lança a parte dos parceiros. Idempotente.
     * @return array{created:int[], paid:int[]}
     */
    public static function settleSplit(PDO $pdo, ?DateTimeImmutable $today = null): array
    {
        $out = ['created' => [], 'paid' => []];
        try {
            $rows = $pdo->query("SELECT workspace_id, billing_cycle FROM billing_accounts WHERE is_active = 1 AND collection_method = 'split'")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return $out; // banco sem a migração 0058
        }
        foreach ($rows as $r) {
            $ws = (int)$r['workspace_id'];
            $period = self::periodFor((string)$r['billing_cycle'], $today);
            if (!$period) continue;
            [$from, $to] = $period;
            $id = self::invoiceIdByKey($pdo, self::dedupeKey($ws, $from, $to, null));
            if (!$id) {
                if (self::preview($pdo, $ws, $from, $to)['amount'] <= 0) continue; // sem venda nas páginas no período
                try {
                    $id = (int)self::createInvoice($pdo, $ws, $from, $to, null, ['origin' => 'split', 'actor' => ['name' => 'Automático (split)']])['id'];
                    $out['created'][] = $id;
                } catch (\DomainException $e) {
                    continue;
                }
            }
            if (self::markPaid($pdo, $id, 'split', ['note' => 'Recebido por split no gateway a cada Pix (sem cobrança ao cliente).', 'paid_at' => $to])) {
                $out['paid'][] = $id;
            }
        }
        return $out;
    }

    /** Marca como vencidas as faturas não pagas com vencimento antes de hoje. Retorna quantas mudaram. */
    public static function markOverdue(PDO $pdo, ?DateTimeImmutable $today = null): int
    {
        $day = ($today ?? self::today())->format('Y-m-d');
        $st = $pdo->prepare("SELECT id, workspace_id FROM billing_invoices WHERE status IN ('open', 'sent', 'viewed') AND due_date IS NOT NULL AND due_date < ?");
        $st->execute([$day]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $now = gmdate('Y-m-d H:i:s');
        $up = $pdo->prepare("UPDATE billing_invoices SET status = 'overdue', overdue_at = ? WHERE id = ? AND status IN ('open', 'sent', 'viewed')");
        $n = 0;
        foreach ($rows as $r) {
            $up->execute([$now, $r['id']]);
            if ($up->rowCount() > 0) {
                $n++;
                self::audit($pdo, 'overdue', (int)$r['id'], (int)$r['workspace_id'], 'fatura #' . $r['id'] . ' venceu sem pagamento', [], ['name' => 'Rotina automática']);
            }
        }
        return $n;
    }

    // ══════════════════════════════════════════════════════════════════
    // Leitura
    // ══════════════════════════════════════════════════════════════════

    public static function pixCopyPaste(array $settings, float $amount, int $invoiceId): string
    {
        return EmvPayloadBuilder::build($settings['pix_key'], $settings['merchant_name'] ?: 'UPSCALE', $settings['merchant_city'] ?: 'SAO PAULO', $amount, 'UPSFAT' . $invoiceId);
    }

    public static function invoice(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM billing_invoices WHERE id = ?');
        $st->execute([$id]);
        $i = $st->fetch(PDO::FETCH_ASSOC);
        return $i ? self::castInvoice($i) : null;
    }

    public static function invoices(PDO $pdo, ?int $workspaceId = null, int $limit = 200): array
    {
        $sql = 'SELECT * FROM billing_invoices' . ($workspaceId ? ' WHERE workspace_id = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit));
        $st = $pdo->prepare($sql);
        $st->execute($workspaceId ? [$workspaceId] : []);
        return array_map([self::class, 'castInvoice'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Linhas gravadas da fatura. */
    public static function lines(PDO $pdo, int $invoiceId): array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM billing_invoice_lines WHERE invoice_id = ? ORDER BY id ASC');
            $st->execute([$invoiceId]);
        } catch (\PDOException $e) {
            return [];
        }
        return array_map(function ($l) {
            foreach (['id', 'invoice_id'] as $k) $l[$k] = (int)$l[$k];
            foreach (['quantity', 'base_amount', 'rate', 'amount'] as $k) $l[$k] = (float)$l[$k];
            $l['kind_label'] = self::LINE_KINDS[$l['kind']] ?? $l['kind'];
            return $l;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Status que a tela mostra: "overdue" também quando vencida e a rotina ainda não marcou. */
    public static function displayStatus(array $i, ?string $today = null): string
    {
        $today ??= self::today()->format('Y-m-d');
        $status = (string)$i['status'];
        if (in_array($status, ['open', 'sent', 'viewed'], true) && !empty($i['due_date']) && $i['due_date'] < $today) return 'overdue';
        return $status;
    }

    private static function castInvoice(array $i): array
    {
        foreach (['id', 'workspace_id', 'sales_count'] as $k) $i[$k] = (int)$i[$k];
        $i['campaign_id'] = $i['campaign_id'] !== null ? (int)$i['campaign_id'] : null;
        foreach (['upsell_revenue', 'commission_pct', 'amount'] as $k) $i[$k] = (float)$i[$k];
        $i['raffle_revenue'] = (float)($i['raffle_revenue'] ?? 0);
        $i['subtotal'] = (float)($i['subtotal'] ?? $i['amount']);
        $i['remind_count'] = (int)($i['remind_count'] ?? 0);
        $i['plan_label'] = ($i['plan_label'] ?? '') !== '' ? $i['plan_label'] : self::pctText($i['commission_pct']) . ' das vendas';
        $i['display_status'] = self::displayStatus($i);
        $i['status_label'] = self::STATUS_LABELS[$i['display_status']] ?? $i['display_status'];
        $i['overdue'] = $i['display_status'] === 'overdue';
        $i['has_snapshot'] = !empty($i['snapshot']);
        unset($i['snapshot'], $i['dedupe_key']);
        $meta = isset($i['paid_meta']) && $i['paid_meta'] !== null ? json_decode((string)$i['paid_meta'], true) : null;
        $i['paid_meta'] = is_array($meta) ? $meta : null;
        // Relatório público da frente 9 (/r/{token}), se a coluna existir.
        $i['report_url'] = null;
        foreach (['report_token', 'public_token', 'token'] as $col) {
            if (!empty($i[$col]) && is_string($i[$col])) { $i['report_url'] = '/r/' . rawurlencode($i[$col]); break; }
        }
        return $i;
    }

    // ══════════════════════════════════════════════════════════════════
    // Snapshot congelado do período (a frente 9 renderiza o relatório daqui)
    // ══════════════════════════════════════════════════════════════════

    /**
     * Dados congelados do período da fatura (vendas, vendas por dia, Pix pago, upsell/booster,
     * ticket médio, comparação com o período anterior, destaques e as linhas da cobrança).
     * Fatura antiga sem snapshot: monta e congela agora. null = fatura não existe.
     */
    public static function snapshot(PDO $pdo, int $invoiceId): ?array
    {
        $st = $pdo->prepare('SELECT snapshot FROM billing_invoices WHERE id = ?');
        $st->execute([$invoiceId]);
        $raw = $st->fetchColumn();
        if ($raw === false) return null;
        $snap = $raw ? json_decode((string)$raw, true) : null;
        if (is_array($snap)) return $snap;
        return self::freezeSnapshot($pdo, $invoiceId);
    }

    /** Monta e grava o snapshot. Chamado na criação e quando linhas mudam (ajuste/desconto). */
    public static function freezeSnapshot(PDO $pdo, int $invoiceId, bool $keepSales = false): ?array
    {
        $st = $pdo->prepare('SELECT * FROM billing_invoices WHERE id = ?');
        $st->execute([$invoiceId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return null;
        $old = $keepSales && !empty($inv['snapshot']) ? json_decode((string)$inv['snapshot'], true) : null;
        if (is_array($old)) {
            $snap = $old;
        } else {
            $snap = self::buildSalesSnapshot($pdo, (int)$inv['workspace_id'], (string)$inv['period_start'], (string)$inv['period_end'],
                $inv['campaign_id'] !== null ? (int)$inv['campaign_id'] : null);
        }
        $lines = self::lines($pdo, $invoiceId);
        $snap['invoice'] = [
            'id' => (int)$inv['id'], 'workspace_id' => (int)$inv['workspace_id'], 'campaign_id' => $inv['campaign_id'] !== null ? (int)$inv['campaign_id'] : null,
            'period_start' => (string)$inv['period_start'], 'period_end' => (string)$inv['period_end'], 'due_date' => $inv['due_date'],
            'cycle' => $inv['cycle'] ?? null, 'cycle_label' => self::CYCLES[$inv['cycle'] ?? ''] ?? null,
            'plan_label' => ($inv['plan_label'] ?? '') ?: self::pctText((float)$inv['commission_pct']) . ' das vendas',
            'commission_pct' => (float)$inv['commission_pct'], 'subtotal' => (float)($inv['subtotal'] ?? $inv['amount']), 'amount' => (float)$inv['amount'],
            'lines' => array_map(fn($l) => ['kind' => $l['kind'], 'kind_label' => $l['kind_label'], 'description' => $l['description'],
                'quantity' => $l['quantity'], 'base_amount' => $l['base_amount'], 'rate' => $l['rate'], 'amount' => $l['amount']], $lines),
        ];
        $snap['frozen_at'] = gmdate('Y-m-d H:i:s');
        $pdo->prepare('UPDATE billing_invoices SET snapshot = ? WHERE id = ?')->execute([json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), $invoiceId]);
        return $snap;
    }

    /** Parte de vendas do snapshot (função separada para testes e prévias). */
    public static function buildSalesSnapshot(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null): array
    {
        $ledger = SalesLedger::load($pdo, [$workspaceId], $from, $to, false);
        [$pFrom, $pTo] = SalesLedger::previousRange($from, $to);
        $prevLedger = SalesLedger::load($pdo, [$workspaceId], $pFrom, $pTo, false);
        if ($campaignId !== null) {
            $filter = fn($l) => array_values(array_filter($l['upsell'], fn($u) => ($l['offers'][$u['offer_id']]['campaign_id'] ?? null) === $campaignId));
            $ledger['upsell'] = $filter($ledger);
            $prevLedger['upsell'] = $filter($prevLedger);
        }
        $names = self::workspaceNames($pdo);
        return self::salesSnapshotFromLedgers($ledger, $prevLedger, $from, $to, $pFrom, $pTo) + [
            'version' => self::SNAPSHOT_VERSION,
            'workspace' => ['id' => $workspaceId, 'name' => $names[$workspaceId] ?? ''],
        ];
    }

    /** Puro: calcula os blocos do snapshot a partir dos livros do período e do anterior. */
    public static function salesSnapshotFromLedgers(array $ledger, array $prevLedger, string $from, string $to, string $pFrom, string $pTo): array
    {
        $sum = function (array $l): array {
            $raffle = round(array_sum(array_column($l['raffle'], 'amount')), 2);
            $pages = round(array_sum(array_column($l['upsell'], 'amount')), 2);
            $rc = count($l['raffle']);
            $pc = count($l['upsell']);
            return ['raffle' => $raffle, 'raffle_count' => $rc, 'pages' => $pages, 'pages_count' => $pc,
                'total' => round($raffle + $pages, 2), 'count' => $rc + $pc, 'pages_share' => SalesLedger::pct($pages, $raffle + $pages)];
        };
        $cur = $sum($ledger);
        $prev = $sum($prevLedger);
        $delta = fn(float $a, float $b) => $b > 0 ? round(($a - $b) / $b * 100, 1) : null;

        $byRole = [];
        foreach ($ledger['upsell'] as $u) {
            $role = (string)($ledger['offers'][$u['offer_id']]['role'] ?? 'upsell');
            $byRole[$role] ??= ['revenue' => 0.0, 'count' => 0];
            $byRole[$role]['revenue'] = round($byRole[$role]['revenue'] + $u['amount'], 2);
            $byRole[$role]['count']++;
        }
        $daily = array_map(fn($d) => ['day' => $d['day'], 'raffle' => $d['raffle'], 'pages' => $d['upsell'], 'pages_count' => $d['upsell_count'],
            'total' => $d['total'], 'pages_share' => $d['upsell_share']], SalesLedger::daily($ledger, $from, $to));
        $pages = array_map(fn($p) => ['offer_id' => $p['offer_id'], 'title' => $p['title'], 'role' => $p['role'], 'revenue' => $p['revenue'],
            'sales' => $p['sales'], 'ticket' => $p['ticket'], 'share_of_pages' => $p['share_of_pages']], array_slice(SalesLedger::byPage($ledger), 0, 10));

        $ticket = [
            'raffle' => $cur['raffle_count'] ? round($cur['raffle'] / $cur['raffle_count'], 2) : 0.0,
            'pages' => $cur['pages_count'] ? round($cur['pages'] / $cur['pages_count'], 2) : 0.0,
            'overall' => $cur['count'] ? round($cur['total'] / $cur['count'], 2) : 0.0,
        ];

        $highlights = [];
        $best = null;
        foreach ($daily as $d) if ($d['total'] > 0 && ($best === null || $d['total'] > $best['total'])) $best = $d;
        if ($best && count($daily) > 1) $highlights[] = ['key' => 'best_day', 'text' => 'Melhor dia: ' . self::dayText($best['day']) . ' com ' . self::brl($best['total']) . ' em vendas', 'value' => $best['total'], 'day' => $best['day']];
        if ($cur['pages'] > 0) $highlights[] = ['key' => 'pages', 'text' => 'As páginas da upScale renderam ' . self::brl($cur['pages']) . ($cur['total'] > 0 ? ' (' . self::pctText($cur['pages_share']) . ' do faturamento)' : ''), 'value' => $cur['pages']];
        if ($pages) $highlights[] = ['key' => 'top_page', 'text' => 'Página campeã: ' . $pages[0]['title'] . ' com ' . self::brl($pages[0]['revenue']), 'value' => $pages[0]['revenue'], 'offer_id' => $pages[0]['offer_id']];
        $dTotal = $delta($cur['total'], $prev['total']);
        if ($dTotal !== null && abs($dTotal) >= 1) $highlights[] = ['key' => 'growth', 'text' => 'Vendas ' . self::pctText(abs($dTotal)) . ($dTotal > 0 ? ' acima' : ' abaixo') . ' do período anterior', 'value' => $dTotal];
        if ($ticket['pages'] > 0) $highlights[] = ['key' => 'ticket', 'text' => 'Ticket médio das páginas: ' . self::brl($ticket['pages']), 'value' => $ticket['pages']];

        return [
            'period' => ['from' => $from, 'to' => $to, 'days' => count($daily)],
            'sales' => $cur,
            'pix_paid' => ['count' => $cur['count'], 'amount' => $cur['total'], 'raffle_count' => $cur['raffle_count'], 'pages_count' => $cur['pages_count']],
            'by_role' => $byRole,
            'upsell' => $byRole['upsell'] ?? ['revenue' => 0.0, 'count' => 0],
            'ticket' => $ticket,
            'daily' => $daily,
            'pages' => $pages,
            'previous' => ['from' => $pFrom, 'to' => $pTo] + $prev + ['delta_total_pct' => $dTotal, 'delta_pages_pct' => $delta($cur['pages'], $prev['pages']),
                'delta_count_pct' => $delta((float)$cur['count'], (float)$prev['count'])],
            'highlights' => $highlights,
        ];
    }

    // ══════════════════════════════════════════════════════════════════
    // Mudanças de status
    // ══════════════════════════════════════════════════════════════════

    /**
     * Baixa da fatura. Idempotente e segura para chamar de webhook.
     *
     * $source: 'manual' (painel), 'pix_auto' (frente 9, Pix automático), 'gateway', 'legacy'...
     * $meta (opcional): proof_url (comprovante), note, paid_at ('Y-m-d H:i:s' UTC), tx_id, actor ['id','name','role'].
     *
     * Retorna true quando a baixa foi feita AGORA; false quando a fatura já estava paga,
     * foi cancelada/estornada ou não existe (nada muda). Pode ser chamado dentro de uma
     * transação do chamador (aí o commit é do chamador).
     */
    public static function markPaid(PDO $pdo, int $invoiceId, string $source, array $meta = []): bool
    {
        $source = mb_substr(preg_replace('/[^a-z0-9_\-]/i', '', $source) ?: 'manual', 0, 40);
        $paidAt = (isset($meta['paid_at']) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', (string)$meta['paid_at']))
            ? (strlen($meta['paid_at']) === 10 ? $meta['paid_at'] . ' 15:00:00' : $meta['paid_at']) : gmdate('Y-m-d H:i:s');
        $actor = is_array($meta['actor'] ?? null) ? $meta['actor'] : null;
        $proof = isset($meta['proof_url']) ? self::cleanUrl((string)$meta['proof_url']) : null;
        $store = array_filter([
            'note' => isset($meta['note']) ? mb_substr(trim(strip_tags((string)$meta['note'])), 0, 300) : null,
            'tx_id' => isset($meta['tx_id']) ? mb_substr((string)$meta['tx_id'], 0, 120) : null,
            'by' => $actor['name'] ?? null,
            'by_user_id' => $actor['id'] ?? null,
        ], fn($v) => $v !== null && $v !== '');

        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("UPDATE billing_invoices SET status = 'paid', paid_at = ?, paid_source = ?, paid_meta = ?, proof_url = COALESCE(?, proof_url),
                gateway_tx_id = COALESCE(?, gateway_tx_id) WHERE id = ? AND status IN ('open', 'sent', 'viewed', 'overdue')");
            $st->execute([$paidAt, $source, $store ? json_encode($store, JSON_UNESCAPED_UNICODE) : null, $proof, $store['tx_id'] ?? null, $invoiceId]);
            $changed = $st->rowCount() > 0;
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if (!$changed) return false;

        $inv = self::invoice($pdo, $invoiceId);
        self::audit($pdo, 'mark_paid', $invoiceId, $inv['workspace_id'] ?? null, 'deu baixa na fatura #' . $invoiceId . ' de ' . self::brl((float)($inv['amount'] ?? 0)) . ' (' . $source . ')',
            ['origem' => $source, 'comprovante' => $proof, 'pago_em' => $paidAt] + $store, $actor ?? ['name' => $source === 'manual' ? null : 'Automático (' . $source . ')']);

        // [parceiros] lançamento da parte do parceiro
        try { \App\Partners\Ledger::onInvoicePaid($pdo, $invoiceId); } catch (\Throwable $e) {}

        return true;
    }

    /** Cliente abriu o relatório da fatura (frente 9). Idempotente; não mexe em fatura paga/cancelada. */
    public static function markViewed(PDO $pdo, int $invoiceId, array $meta = []): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare("UPDATE billing_invoices SET viewed_at = ? WHERE id = ? AND viewed_at IS NULL")->execute([$now, $invoiceId]);
        $st = $pdo->prepare("UPDATE billing_invoices SET status = 'viewed' WHERE id = ? AND status IN ('open', 'sent')");
        $st->execute([$invoiceId]);
        if ($st->rowCount() > 0) {
            self::audit($pdo, 'viewed', $invoiceId, null, 'cliente abriu a fatura #' . $invoiceId, array_intersect_key($meta, array_flip(['ip', 'user_agent'])), ['name' => 'Cliente']);
            return true;
        }
        return false;
    }

    /** Fatura enviada ao cliente (rascunho → enviada). Vencida continua vencida. */
    public static function send(PDO $pdo, int $id, ?array $actor = null): array
    {
        $inv = self::requireInvoice($pdo, $id);
        if (!in_array($inv['status'], self::UNPAID, true)) throw new \DomainException('Essa fatura não está em aberto.');
        $pdo->prepare("UPDATE billing_invoices SET status = CASE WHEN status = 'open' THEN 'sent' ELSE status END, sent_at = COALESCE(sent_at, ?) WHERE id = ?")
            ->execute([gmdate('Y-m-d H:i:s'), $id]);
        self::audit($pdo, 'send', $id, $inv['workspace_id'], 'enviou a fatura #' . $id . ' ao cliente', [], $actor);
        return self::invoice($pdo, $id);
    }

    /** Lembrete/cobrança de fatura em aberto (conta quantas vezes foi lembrada). */
    public static function remind(PDO $pdo, int $id, ?array $actor = null): array
    {
        $inv = self::requireInvoice($pdo, $id);
        if (!in_array($inv['status'], self::UNPAID, true)) throw new \DomainException('Essa fatura não está em aberto.');
        $pdo->prepare('UPDATE billing_invoices SET reminded_at = ?, remind_count = remind_count + 1, sent_at = COALESCE(sent_at, ?),
            status = CASE WHEN status = \'open\' THEN \'sent\' ELSE status END WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $id]);
        self::audit($pdo, 'remind', $id, $inv['workspace_id'], ($inv['overdue'] ? 'cobrou' : 'lembrou') . ' o cliente da fatura #' . $id, [], $actor);
        return self::invoice($pdo, $id);
    }

    /**
     * Cancela (fatura em aberto) ou estorna (fatura paga). Motivo obrigatório.
     * Libera o período para gerar outra fatura.
     */
    public static function cancel(PDO $pdo, int $id, string $reason, ?array $actor = null): array
    {
        $reason = mb_substr(trim(strip_tags($reason)), 0, 255);
        if (mb_strlen($reason) < 3) throw new \InvalidArgumentException('Diga o motivo do cancelamento.');
        $inv = self::requireInvoice($pdo, $id);
        if (in_array($inv['status'], ['cancelled', 'refunded'], true)) throw new \DomainException('Essa fatura já foi cancelada.');
        $refund = $inv['status'] === 'paid';
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('UPDATE billing_invoices SET status = ?, cancelled_at = ?, refunded_at = ?, cancel_reason = ?, dedupe_key = NULL WHERE id = ?')
            ->execute([$refund ? 'refunded' : 'cancelled', $now, $refund ? $now : null, $reason, $id]);
        self::audit($pdo, $refund ? 'refund' : 'cancel', $id, $inv['workspace_id'], ($refund ? 'estornou' : 'cancelou') . ' a fatura #' . $id . ' de ' . self::brl($inv['amount']),
            ['motivo' => $reason, 'status_anterior' => $inv['status']], $actor);
        try { \App\Partners\Ledger::onInvoiceReversed($pdo, $id, $reason); } catch (\Throwable $e) {}
        return self::invoice($pdo, $id);
    }

    /**
     * Ajuste (+) ou desconto (−) na fatura em aberto. Recalcula total, Pix e snapshot.
     */
    public static function addLine(PDO $pdo, int $id, string $kind, string $description, float $amount, ?array $actor = null): array
    {
        if (!in_array($kind, ['adjustment', 'discount'], true)) throw new \InvalidArgumentException('Tipo de lançamento inválido.');
        $description = mb_substr(trim(strip_tags($description)), 0, 255);
        if ($description === '') throw new \InvalidArgumentException('Descreva o ajuste ou desconto.');
        $amount = abs(round($amount, 2));
        if ($amount <= 0) throw new \InvalidArgumentException('Informe um valor maior que zero.');
        $inv = self::requireInvoice($pdo, $id);
        if (!in_array($inv['status'], self::UNPAID, true)) throw new \DomainException('Só dá para ajustar fatura em aberto.');
        $signed = $kind === 'discount' ? -$amount : $amount;
        if (round($inv['amount'] + $signed, 2) < 0) throw new \InvalidArgumentException('O desconto é maior que o valor da fatura.');
        $pdo->prepare('INSERT INTO billing_invoice_lines (invoice_id, kind, description, quantity, base_amount, rate, amount, created_by) VALUES (?, ?, ?, 1, 0, 0, ?, ?)')
            ->execute([$id, $kind, $description, $signed, $actor['name'] ?? null]);
        self::recalc($pdo, $id);
        self::audit($pdo, $kind === 'discount' ? 'discount' : 'adjustment', $id, $inv['workspace_id'],
            ($kind === 'discount' ? 'deu desconto de ' : 'lançou ajuste de ') . self::brl($amount) . ' na fatura #' . $id, ['descricao' => $description], $actor);
        return self::invoice($pdo, $id);
    }

    public static function removeLine(PDO $pdo, int $lineId, ?array $actor = null): array
    {
        $st = $pdo->prepare('SELECT * FROM billing_invoice_lines WHERE id = ?');
        $st->execute([$lineId]);
        $line = $st->fetch(PDO::FETCH_ASSOC);
        if (!$line || !in_array($line['kind'], ['adjustment', 'discount'], true)) throw new \DomainException('Só ajustes e descontos podem ser removidos.');
        $inv = self::requireInvoice($pdo, (int)$line['invoice_id']);
        if (!in_array($inv['status'], self::UNPAID, true)) throw new \DomainException('Só dá para ajustar fatura em aberto.');
        $pdo->prepare('DELETE FROM billing_invoice_lines WHERE id = ?')->execute([$lineId]);
        self::recalc($pdo, $inv['id']);
        self::audit($pdo, 'remove_line', $inv['id'], $inv['workspace_id'], 'removeu "' . $line['description'] . '" da fatura #' . $inv['id'], ['valor' => (float)$line['amount']], $actor);
        return self::invoice($pdo, $inv['id']);
    }

    private static function recalc(PDO $pdo, int $id): void
    {
        $st = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM billing_invoice_lines WHERE invoice_id = ?');
        $st->execute([$id]);
        $total = max(0, round((float)$st->fetchColumn(), 2));
        $settings = self::settings($pdo);
        $pix = $total > 0 && $settings['pix_key'] !== '' ? self::pixCopyPaste($settings, $total, $id) : null;
        $pdo->prepare('UPDATE billing_invoices SET amount = ?, pix_copy_paste = ?, gateway = CASE WHEN ? IS NULL THEN gateway ELSE \'pix_estatico\' END WHERE id = ?')
            ->execute([$total, $pix, $pix, $id]);
        self::freezeSnapshot($pdo, $id, true);
    }

    /** Compatibilidade com o painel antigo (api/admin/billing.php → set_status). */
    public static function setStatus(PDO $pdo, int $id, string $status, ?array $actor = null): array
    {
        if (!in_array($status, self::STATUSES, true)) throw new \InvalidArgumentException('Status inválido.');
        $inv = self::requireInvoice($pdo, $id);
        if ($status === 'paid') {
            self::markPaid($pdo, $id, 'manual', ['actor' => $actor]);
        } elseif ($status === 'sent') {
            if (in_array($inv['status'], self::UNPAID, true)) self::send($pdo, $id, $actor);
        } elseif ($status === 'viewed') {
            self::markViewed($pdo, $id);
        } elseif ($status === 'cancelled' || $status === 'refunded') {
            if (!in_array($inv['status'], ['cancelled', 'refunded'], true)) self::cancel($pdo, $id, 'Cancelada pelo painel', $actor);
        } elseif ($status === 'overdue') {
            $pdo->prepare("UPDATE billing_invoices SET status = 'overdue', overdue_at = ? WHERE id = ? AND status IN ('open', 'sent', 'viewed')")->execute([gmdate('Y-m-d H:i:s'), $id]);
        } else { // open: reabre
            $key = self::dedupeKey($inv['workspace_id'], $inv['period_start'], $inv['period_end'], $inv['campaign_id']);
            $other = self::invoiceIdByKey($pdo, $key);
            if ($other && $other !== $id) throw new \DomainException('Já existe a fatura #' . $other . ' para esse período.');
            $pdo->prepare("UPDATE billing_invoices SET status = 'open', paid_at = NULL, paid_source = NULL, cancelled_at = NULL, refunded_at = NULL, cancel_reason = NULL, dedupe_key = ? WHERE id = ?")
                ->execute([$key, $id]);
            self::audit($pdo, 'reopen', $id, $inv['workspace_id'], 'reabriu a fatura #' . $id, ['status_anterior' => $inv['status']], $actor);
        }
        return self::invoice($pdo, $id);
    }

    private static function requireInvoice(PDO $pdo, int $id): array
    {
        $inv = self::invoice($pdo, $id);
        if (!$inv) throw new \DomainException('Fatura não encontrada.');
        return $inv;
    }

    // ══════════════════════════════════════════════════════════════════
    // Custos lançados à mão
    // ══════════════════════════════════════════════════════════════════

    public static function addExpense(PDO $pdo, array $in, ?array $actor = null): array
    {
        $amount = round(self::money($in['amount'] ?? 0), 2);
        if ($amount <= 0) throw new \InvalidArgumentException('Informe o valor do custo.');
        $cat = (string)($in['category'] ?? 'outros');
        if (!isset(self::EXPENSE_CATEGORIES[$cat])) throw new \InvalidArgumentException('Categoria inválida.');
        $desc = mb_substr(trim(strip_tags((string)($in['description'] ?? ''))), 0, 255);
        if (mb_strlen($desc) < 3) throw new \InvalidArgumentException('Diga o motivo do custo.');
        $day = (string)($in['spent_on'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = self::today()->format('Y-m-d');
        $ws = !empty($in['workspace_id']) ? (int)$in['workspace_id'] : null;
        $receipt = isset($in['receipt_url']) ? self::cleanUrl((string)$in['receipt_url']) : null;
        $pdo->prepare('INSERT INTO billing_expenses (workspace_id, category, description, amount, spent_on, receipt_url, created_by_user_id, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ws, $cat, $desc, $amount, $day, $receipt, $actor['id'] ?? null, $actor['name'] ?? null]);
        $id = (int)$pdo->lastInsertId();
        self::audit($pdo, 'add_expense', null, $ws, 'lançou o custo "' . $desc . '" de ' . self::brl($amount), ['categoria' => $cat, 'dia' => $day, 'custo_id' => $id], $actor, 'expense:' . $id);
        return self::expense($pdo, $id);
    }

    public static function deleteExpense(PDO $pdo, int $id, string $reason, ?array $actor = null): void
    {
        $e = self::expense($pdo, $id);
        if (!$e || $e['deleted_at']) throw new \DomainException('Custo não encontrado.');
        $reason = mb_substr(trim(strip_tags($reason)), 0, 255);
        if (mb_strlen($reason) < 3) throw new \InvalidArgumentException('Diga por que o custo vai ser removido.');
        $pdo->prepare('UPDATE billing_expenses SET deleted_at = ?, deleted_reason = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $reason, $id]);
        self::audit($pdo, 'delete_expense', null, $e['workspace_id'], 'removeu o custo "' . $e['description'] . '" de ' . self::brl($e['amount']), ['motivo' => $reason], $actor, 'expense:' . $id);
    }

    public static function expense(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM billing_expenses WHERE id = ?');
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        return $e ? self::castExpense($e) : null;
    }

    /** Custos de um intervalo (dias em Brasília), sem os removidos. */
    public static function expenses(PDO $pdo, string $from, string $to): array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM billing_expenses WHERE deleted_at IS NULL AND spent_on >= ? AND spent_on <= ? ORDER BY spent_on DESC, id DESC');
            $st->execute([$from, $to]);
        } catch (\PDOException $e) {
            return [];
        }
        return array_map([self::class, 'castExpense'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function castExpense(array $e): array
    {
        $e['id'] = (int)$e['id'];
        $e['workspace_id'] = $e['workspace_id'] !== null ? (int)$e['workspace_id'] : null;
        $e['amount'] = (float)$e['amount'];
        $e['spent_on'] = substr((string)$e['spent_on'], 0, 10);
        $e['category_label'] = self::EXPENSE_CATEGORIES[$e['category']] ?? $e['category'];
        return $e;
    }

    // ══════════════════════════════════════════════════════════════════
    // Histórico (audit_log)
    // ══════════════════════════════════════════════════════════════════

    /**
     * Grava no histórico geral (tabela audit_log, entity = 'billing'). Nunca quebra a operação.
     * $actor: ['id' => user_id|null, 'name' => ..., 'role' => ...]
     */
    public static function audit(PDO $pdo, string $action, ?int $invoiceId, ?int $workspaceId, string $summary, array $details = [], ?array $actor = null, ?string $entityId = null): void
    {
        try {
            $now = gmdate('Y-m-d H:i:s');
            $wsName = null;
            if ($workspaceId) $wsName = self::workspaceNames($pdo)[$workspaceId] ?? null;
            $who = $actor['name'] ?? null;
            $pdo->prepare('INSERT INTO audit_log (created_at, updated_at, actor_user_id, actor_name, actor_email, actor_role, workspace_id, workspace_name, entity, action, entity_id, entity_label, summary, details, ip)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$now, $now, $actor['id'] ?? null, $who, $actor['email'] ?? null, $actor['role'] ?? null, $workspaceId, $wsName, 'billing', $action,
                    $entityId ?? ($invoiceId ? (string)$invoiceId : null), $invoiceId ? 'Fatura #' . $invoiceId : null,
                    mb_substr(trim(($who ?: 'Sistema') . ' ' . $summary), 0, 500), json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $actor['ip'] ?? null]);
        } catch (\Throwable $e) {
            // O histórico nunca pode quebrar o financeiro.
        }
    }

    /** Histórico de uma fatura (mais recente primeiro). */
    public static function history(PDO $pdo, int $invoiceId): array
    {
        try {
            $st = $pdo->prepare("SELECT created_at, actor_name, action, summary FROM audit_log WHERE entity = 'billing' AND entity_id = ? ORDER BY id DESC LIMIT 50");
            $st->execute([(string)$invoiceId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
    }

    // ══════════════════════════════════════════════════════════════════
    // WhatsApp
    // ══════════════════════════════════════════════════════════════════

    public static function message(array $invoice, string $clientName, array $settings, string $kind = 'invoice'): string
    {
        $fmt = fn(float $v) => 'R$ ' . number_format($v, 2, ',', '.');
        $date = fn(string $d) => implode('/', array_reverse(explode('-', $d)));
        $periodo = $invoice['period_start'] === $invoice['period_end']
            ? $date($invoice['period_start'])
            : $date($invoice['period_start']) . ' a ' . $date($invoice['period_end']);
        $lines = [];
        $lines[] = 'Olá' . ($clientName !== '' ? ', ' . $clientName : '') . '! 👋';
        if ($kind === 'reminder') {
            $lines[] = !empty($invoice['overdue'])
                ? 'Passando para lembrar que a fatura abaixo venceu e ainda não identificamos o pagamento.'
                : 'Passando para lembrar da fatura abaixo.';
        } elseif (trim($settings['message_intro'] ?? '') !== '') {
            $lines[] = trim($settings['message_intro']);
        }
        $lines[] = '';
        $lines[] = '*Fatura upScale #' . $invoice['id'] . '* — ' . $periodo;
        $lines[] = '• Vendas das páginas (upsell): ' . $fmt($invoice['upsell_revenue']) . ' em ' . $invoice['sales_count'] . ' venda' . ($invoice['sales_count'] === 1 ? '' : 's');
        if (!empty($invoice['plan_label']) && abs((float)$invoice['amount'] - self::commission((float)$invoice['upsell_revenue'], (float)$invoice['commission_pct'])) > 0.009) {
            $lines[] = '• Cobrança (' . $invoice['plan_label'] . '): *' . $fmt($invoice['amount']) . '*';
        } else {
            $lines[] = '• Comissão (' . rtrim(rtrim(number_format($invoice['commission_pct'], 2, ',', ''), '0'), ',') . '%): *' . $fmt($invoice['amount']) . '*';
        }
        if (!empty($invoice['due_date'])) $lines[] = '• Vencimento: ' . $date($invoice['due_date']);
        if (!empty($invoice['report_url']) && !empty($invoice['report_base'])) $lines[] = '• Relatório: ' . rtrim($invoice['report_base'], '/') . $invoice['report_url'];
        if (!empty($invoice['pix_copy_paste'])) {
            $lines[] = '';
            $lines[] = 'Pix copia e cola:';
            $lines[] = $invoice['pix_copy_paste'];
        }
        $lines[] = '';
        $lines[] = 'Qualquer dúvida é só chamar. Obrigado pela parceria! 🚀';
        return implode("\n", $lines);
    }

    public static function whatsappUrl(string $phone, string $message): string
    {
        $d = self::digits($phone);
        if ($d !== '' && strlen($d) <= 11) $d = '55' . $d;
        return 'https://wa.me/' . $d . '?text=' . rawurlencode($message);
    }

    // ══════════════════════════════════════════════════════════════════
    // Utilitários
    // ══════════════════════════════════════════════════════════════════

    public static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', $s) ?? '';
    }

    /** "5.000,50", "5000.5", "R$ 1.234", 12.5 → float. */
    public static function money(mixed $v): float
    {
        if (is_int($v) || is_float($v)) return (float)$v;
        $s = preg_replace('/[^\d,.\-]/', '', (string)$v) ?? '';
        if ($s === '' || $s === '-') return 0.0;
        if (str_contains($s, ',')) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif (substr_count($s, '.') > 1 || preg_match('/\.\d{3}$/', $s)) {
            $s = str_replace('.', '', $s);
        }
        return (float)$s;
    }

    public static function brl(float $v): string
    {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }

    /** R$ 5 mil, R$ 2,5 mil, R$ 300, R$ 3,50 */
    public static function brlShort(float $v): string
    {
        if ($v >= 1000) {
            $k = $v / 1000;
            return 'R$ ' . rtrim(rtrim(number_format($k, 1, ',', '.'), '0'), ',') . ' mil';
        }
        return 'R$ ' . (floor($v) == $v ? number_format($v, 0, ',', '.') : number_format($v, 2, ',', '.'));
    }

    public static function pctText(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') . '%';
    }

    public static function monthName(string $ym): string
    {
        $m = ['01' => 'janeiro', '02' => 'fevereiro', '03' => 'março', '04' => 'abril', '05' => 'maio', '06' => 'junho', '07' => 'julho',
            '08' => 'agosto', '09' => 'setembro', '10' => 'outubro', '11' => 'novembro', '12' => 'dezembro'];
        return ($m[substr($ym, 5, 2)] ?? substr($ym, 5, 2)) . '/' . substr($ym, 0, 4);
    }

    public static function dayText(string $d): string
    {
        return substr($d, 8, 2) . '/' . substr($d, 5, 2);
    }

    public static function periodText(string $from, string $to): string
    {
        $f = fn($d) => implode('/', array_reverse(explode('-', $d)));
        return $from === $to ? $f($from) : $f($from) . ' a ' . $f($to);
    }

    /** Só caminhos locais (/uploads/...) ou https. */
    public static function cleanUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') return null;
        if (preg_match('#^/uploads/[A-Za-z0-9_\-.%]+$#', $url) || preg_match('#^https://[^\s"<>]+$#i', $url)) return mb_substr($url, 0, 255);
        throw new \InvalidArgumentException('Comprovante inválido: envie o arquivo pelo botão de anexo.');
    }

    /** id => nome só dos clientes (merchant), sem agência e sem workspace de parceiro. */
    public static function clientNames(PDO $pdo): array
    {
        $out = [];
        try {
            foreach ($pdo->query("SELECT id, name FROM workspaces WHERE type = 'merchant' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $w) $out[(int)$w['id']] = (string)$w['name'];
        } catch (\PDOException $e) {
        }
        return $out;
    }

    /** id => nome dos workspaces (sem o workspace do super admin). */
    public static function workspaceNames(PDO $pdo): array
    {
        $out = [];
        try {
            foreach ($pdo->query("SELECT id, name FROM workspaces WHERE type <> 'super_admin'")->fetchAll(PDO::FETCH_ASSOC) as $w) $out[(int)$w['id']] = (string)$w['name'];
        } catch (\PDOException $e) {
        }
        return $out;
    }
}
