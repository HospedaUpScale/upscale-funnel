<?php

namespace App\Billing;

use App\Pix\Emv\EmvPayloadBuilder;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Financeiro da upScale: cadastro de cobrança de cada cliente, faturas pela % das
 * vendas das nossas páginas (upsell, downsell, live), Pix copia e cola e mensagem de
 * cobrança pelo WhatsApp.
 *
 * Hoje o Pix da fatura é o Pix copia e cola da chave da upScale e a baixa é manual.
 * Quando o gateway entrar, createInvoice passa a pedir a cobrança a ele e o webhook
 * do gateway chama markPaid; com a API oficial do WhatsApp, o envio sai sozinho.
 */
class Billing
{
    public const CYCLES = ['daily' => 'Diário', 'weekly' => 'Semanal', 'end_of_action' => 'Fim da ação'];
    public const STATUSES = ['open', 'sent', 'paid', 'cancelled'];
    public const SETTINGS = ['pix_key', 'merchant_name', 'merchant_city', 'due_days', 'message_intro'];

    public static function defaultAccount(int $workspaceId): array
    {
        return [
            'workspace_id' => $workspaceId, 'legal_name' => '', 'document' => '', 'contact_name' => '',
            'whatsapp' => '', 'email' => '', 'commission_pct' => 10.0, 'billing_cycle' => 'weekly',
            'notes' => '', 'is_active' => 1, 'configured' => false,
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
        $a['workspace_id'] = (int)$a['workspace_id'];
        $a['commission_pct'] = (float)$a['commission_pct'];
        $a['is_active'] = (int)$a['is_active'];
        $a['configured'] = true;
        return $a;
    }

    /** Valida e normaliza o cadastro vindo do painel. */
    public static function normalizeAccount(array $in): array
    {
        $pct = (float)str_replace(',', '.', (string)($in['commission_pct'] ?? 10));
        if ($pct < 0 || $pct > 100) throw new \InvalidArgumentException('A % de comissão precisa ficar entre 0 e 100.');
        $cycle = (string)($in['billing_cycle'] ?? 'weekly');
        if (!isset(self::CYCLES[$cycle])) throw new \InvalidArgumentException('Ciclo de cobrança inválido.');
        $phone = self::digits((string)($in['whatsapp'] ?? ''));
        if ($phone !== '' && (strlen($phone) < 10 || strlen($phone) > 13)) throw new \InvalidArgumentException('WhatsApp inválido: use DDD + número.');
        $doc = self::digits((string)($in['document'] ?? ''));
        if ($doc !== '' && !in_array(strlen($doc), [11, 14], true)) throw new \InvalidArgumentException('CPF/CNPJ inválido.');
        $email = trim((string)($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('E-mail inválido.');
        return [
            'legal_name'     => mb_substr(trim(strip_tags((string)($in['legal_name'] ?? ''))), 0, 160),
            'document'       => $doc,
            'contact_name'   => mb_substr(trim(strip_tags((string)($in['contact_name'] ?? ''))), 0, 120),
            'whatsapp'       => $phone,
            'email'          => mb_substr($email, 0, 160),
            'commission_pct' => round($pct, 2),
            'billing_cycle'  => $cycle,
            'notes'          => mb_substr(trim(strip_tags((string)($in['notes'] ?? ''))), 0, 1000),
            'is_active'      => filter_var($in['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        ];
    }

    public static function saveAccount(PDO $pdo, int $workspaceId, array $in): array
    {
        $a = self::normalizeAccount($in);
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
        return self::account($pdo, $workspaceId);
    }

    // ── Configurações da cobrança (chave Pix da upScale etc.) ──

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

    public static function saveSettings(PDO $pdo, array $in): array
    {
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
        return self::settings($pdo);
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

    // ── Ciclos e valores ──

    /** Período fechado mais recente do ciclo (o que já pode ser cobrado). null = fim da ação (manual). */
    public static function periodFor(string $cycle, ?DateTimeImmutable $today = null): ?array
    {
        $today = ($today ?? new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->setTime(0, 0);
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
        return null;
    }

    public static function commission(float $revenue, float $pct): float
    {
        return round($revenue * $pct / 100, 2);
    }

    /** Vendas das páginas que entram na cobrança (sem Pix simulado), opcionalmente de uma campanha. */
    public static function billable(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null): array
    {
        $ledger = SalesLedger::load($pdo, [$workspaceId], $from, $to, false);
        $revenue = 0.0;
        $count = 0;
        foreach ($ledger['upsell'] as $u) {
            if ($campaignId !== null && (($ledger['offers'][$u['offer_id']]['campaign_id'] ?? null) !== $campaignId)) continue;
            $revenue += $u['amount'];
            $count++;
        }
        return ['revenue' => round($revenue, 2), 'count' => $count];
    }

    public static function preview(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null): array
    {
        $acc = self::account($pdo, $workspaceId);
        $b = self::billable($pdo, $workspaceId, $from, $to, $campaignId);
        return [
            'workspace_id'   => $workspaceId,
            'campaign_id'    => $campaignId,
            'period_start'   => $from,
            'period_end'     => $to,
            'upsell_revenue' => $b['revenue'],
            'sales_count'    => $b['count'],
            'commission_pct' => $acc['commission_pct'],
            'amount'         => self::commission($b['revenue'], $acc['commission_pct']),
        ];
    }

    public static function createInvoice(PDO $pdo, int $workspaceId, string $from, string $to, ?int $campaignId = null): array
    {
        $from = SalesLedger::cleanDate($from);
        $to = SalesLedger::cleanDate($to);
        if ($from > $to) throw new \InvalidArgumentException('Período inválido.');
        $dup = $pdo->prepare("SELECT id FROM billing_invoices WHERE workspace_id = ? AND period_start = ? AND period_end = ?
            AND status <> 'cancelled' AND " . ($campaignId === null ? 'campaign_id IS NULL' : 'campaign_id = ?'));
        $dup->execute($campaignId === null ? [$workspaceId, $from, $to] : [$workspaceId, $from, $to, $campaignId]);
        if ($id = $dup->fetchColumn()) {
            throw new \DomainException('Já existe a fatura #' . $id . ' para esse período.');
        }
        $p = self::preview($pdo, $workspaceId, $from, $to, $campaignId);
        $settings = self::settings($pdo);
        $due = (new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->modify('+' . (int)$settings['due_days'] . ' days')->format('Y-m-d');
        $pdo->prepare('INSERT INTO billing_invoices (workspace_id, campaign_id, period_start, period_end, upsell_revenue, sales_count, commission_pct, amount, status, due_date)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$workspaceId, $campaignId, $from, $to, $p['upsell_revenue'], $p['sales_count'], $p['commission_pct'], $p['amount'], 'open', $due]);
        $id = (int)$pdo->lastInsertId();
        if ($p['amount'] > 0 && $settings['pix_key'] !== '') {
            $pix = self::pixCopyPaste($settings, $p['amount'], $id);
            $pdo->prepare("UPDATE billing_invoices SET pix_copy_paste = ?, gateway = 'pix_estatico' WHERE id = ?")->execute([$pix, $id]);
        }
        return self::invoice($pdo, $id);
    }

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

    private static function castInvoice(array $i): array
    {
        foreach (['id', 'workspace_id', 'sales_count'] as $k) $i[$k] = (int)$i[$k];
        $i['campaign_id'] = $i['campaign_id'] !== null ? (int)$i['campaign_id'] : null;
        foreach (['upsell_revenue', 'commission_pct', 'amount'] as $k) $i[$k] = (float)$i[$k];
        $today = (new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->format('Y-m-d');
        $i['overdue'] = in_array($i['status'], ['open', 'sent'], true) && !empty($i['due_date']) && $i['due_date'] < $today;
        return $i;
    }

    public static function setStatus(PDO $pdo, int $id, string $status): array
    {
        if (!in_array($status, self::STATUSES, true)) throw new \InvalidArgumentException('Status inválido.');
        $inv = self::invoice($pdo, $id);
        if (!$inv) throw new \DomainException('Fatura não encontrada.');
        $now = gmdate('Y-m-d H:i:s');
        if ($status === 'paid') {
            $pdo->prepare("UPDATE billing_invoices SET status = 'paid', paid_at = ? WHERE id = ?")->execute([$now, $id]);
        } elseif ($status === 'sent') {
            $pdo->prepare("UPDATE billing_invoices SET status = CASE WHEN status = 'paid' THEN status ELSE 'sent' END, sent_at = ? WHERE id = ?")->execute([$now, $id]);
        } else {
            $pdo->prepare('UPDATE billing_invoices SET status = ?, paid_at = CASE WHEN ? = \'open\' THEN NULL ELSE paid_at END WHERE id = ?')->execute([$status, $status, $id]);
        }
        return self::invoice($pdo, $id);
    }

    // ── WhatsApp ──

    public static function message(array $invoice, string $clientName, array $settings): string
    {
        $fmt = fn(float $v) => 'R$ ' . number_format($v, 2, ',', '.');
        $date = fn(string $d) => implode('/', array_reverse(explode('-', $d)));
        $periodo = $invoice['period_start'] === $invoice['period_end']
            ? $date($invoice['period_start'])
            : $date($invoice['period_start']) . ' a ' . $date($invoice['period_end']);
        $lines = [];
        $lines[] = 'Olá' . ($clientName !== '' ? ', ' . $clientName : '') . '! 👋';
        if (trim($settings['message_intro'] ?? '') !== '') $lines[] = trim($settings['message_intro']);
        $lines[] = '';
        $lines[] = '*Fatura upScale #' . $invoice['id'] . '* — ' . $periodo;
        $lines[] = '• Vendas das páginas (upsell): ' . $fmt($invoice['upsell_revenue']) . ' em ' . $invoice['sales_count'] . ' venda' . ($invoice['sales_count'] === 1 ? '' : 's');
        $lines[] = '• Comissão (' . rtrim(rtrim(number_format($invoice['commission_pct'], 2, ',', ''), '0'), ',') . '%): *' . $fmt($invoice['amount']) . '*';
        if (!empty($invoice['due_date'])) $lines[] = '• Vencimento: ' . $date($invoice['due_date']);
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

    public static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', $s) ?? '';
    }
}
