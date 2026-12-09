<?php

namespace App\Billing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Relatório do cliente junto da fatura, na página pública /r/{token}.
 *
 * - Token: longo e aleatório (32 bytes, base64url), um por fatura (billing_invoices.public_token).
 * - Números: o snapshot congelado de Billing::snapshot (frente 8) quando existir; o que ele não
 *   trouxer vem do snapshot desta classe, montado do período uma vez e gravado em invoice_reports
 *   (o relatório não muda depois de enviado, mesmo que entrem estornos ou vendas atrasadas).
 * - Eventos da fatura (invoice_events): sent, viewed (primeira abertura real da página), paid, reminder.
 */
class InvoiceReport
{
    public const EVENTS = ['sent', 'viewed', 'paid', 'reminder'];
    public const TOKEN_RE = '/^[A-Za-z0-9_-]{32,64}$/';
    /** Leitores de link (prévia do WhatsApp etc.) não contam como "vista". */
    private const BOT_UA = '/whatsapp|facebookexternalhit|facebot|telegrambot|slackbot|twitterbot|discordbot|linkedinbot|skypeuripreview|googlebot|bingbot|bot\b|crawler|spider|preview|curl|wget|python-requests|headless/i';

    // ── Token ──

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function ensureToken(PDO $pdo, int $invoiceId): string
    {
        $st = $pdo->prepare('SELECT public_token FROM billing_invoices WHERE id = ?');
        $st->execute([$invoiceId]);
        $tok = $st->fetchColumn();
        if ($tok === false) throw new \DomainException('Fatura não encontrada.');
        if (is_string($tok) && $tok !== '') return $tok;
        $pdo->prepare('UPDATE billing_invoices SET public_token = ? WHERE id = ? AND public_token IS NULL')->execute([self::newToken(), $invoiceId]);
        $st->execute([$invoiceId]);
        return (string)$st->fetchColumn();
    }

    /** Troca o link (o antigo para de abrir). */
    public static function rotateToken(PDO $pdo, int $invoiceId): string
    {
        $tok = self::newToken();
        $pdo->prepare('UPDATE billing_invoices SET public_token = ? WHERE id = ?')->execute([$tok, $invoiceId]);
        return $tok;
    }

    /** Fatura pelo token público (null se inválido, inexistente ou cancelada). */
    public static function invoiceByToken(PDO $pdo, string $token): ?array
    {
        if (!preg_match(self::TOKEN_RE, $token)) return null;
        $st = $pdo->prepare('SELECT id FROM billing_invoices WHERE public_token = ? LIMIT 1');
        $st->execute([$token]);
        $id = $st->fetchColumn();
        if (!$id) return null;
        $inv = Billing::invoice($pdo, (int)$id);
        return $inv && !in_array($inv['status'], ['cancelled', 'refunded'], true) ? $inv : null;
    }

    public static function baseUrl(array $config = []): string
    {
        $env = trim((string)(getenv('PUBLIC_BASE_URL') ?: ''));
        if ($env !== '') return rtrim($env, '/');
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '' && preg_match('/^[a-z0-9.\-]+(:\d+)?$/', $host)) {
            $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            $local = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host);
            return ($https || !$local ? 'https' : 'http') . '://' . $host;
        }
        return 'https://upscalefunnel.site';
    }

    public static function link(PDO $pdo, int $invoiceId, array $config = []): string
    {
        return self::baseUrl($config) . '/r/' . self::ensureToken($pdo, $invoiceId);
    }

    // ── Eventos ──

    public static function logEvent(PDO $pdo, int $invoiceId, string $event, array $meta = []): void
    {
        if (!in_array($event, self::EVENTS, true)) throw new \InvalidArgumentException('Evento inválido.');
        $pdo->prepare('INSERT INTO invoice_events (invoice_id, event, meta, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$invoiceId, $event, $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null, gmdate('Y-m-d H:i:s')]);
    }

    public static function hasEvent(PDO $pdo, int $invoiceId, string $event, ?string $kind = null): bool
    {
        $st = $pdo->prepare('SELECT meta FROM invoice_events WHERE invoice_id = ? AND event = ?');
        $st->execute([$invoiceId, $event]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $meta) {
            if ($kind === null) return true;
            $m = json_decode((string)$meta, true);
            if (is_array($m) && ($m['kind'] ?? null) === $kind) return true;
        }
        return false;
    }

    public static function events(PDO $pdo, int $invoiceId): array
    {
        $st = $pdo->prepare('SELECT event, meta, created_at FROM invoice_events WHERE invoice_id = ? ORDER BY id ASC');
        $st->execute([$invoiceId]);
        return array_map(fn($r) => ['event' => $r['event'], 'meta' => json_decode((string)$r['meta'], true) ?: null, 'at' => $r['created_at']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Primeira abertura real da página. Devolve true se registrou agora. */
    public static function recordView(PDO $pdo, int $invoiceId, string $userAgent): bool
    {
        if ($userAgent === '' || preg_match(self::BOT_UA, $userAgent)) return false;
        if (self::hasEvent($pdo, $invoiceId, 'viewed')) return false;
        self::logEvent($pdo, $invoiceId, 'viewed', ['ua' => mb_substr($userAgent, 0, 160)]);
        if (method_exists(Billing::class, 'markViewed')) {
            try {
                Billing::markViewed($pdo, $invoiceId, ['user_agent' => mb_substr($userAgent, 0, 160)]);
            } catch (\Throwable $e) {
            }
        }
        return true;
    }

    // ── Snapshot ──

    /** Billing::snapshot da frente 8, se existir e devolver algo. */
    public static function billingSnapshot(PDO $pdo, int $invoiceId): ?array
    {
        if (!method_exists(Billing::class, 'snapshot')) return null;
        try {
            $s = Billing::snapshot($pdo, $invoiceId);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($s) && $s ? $s : null;
    }

    /**
     * Snapshot do relatório. Base: Billing::snapshot (congelado pela frente 8). Complementos que ele
     * não tem (aceite do Booster x carteira, Pix gerado x pago, Grupo VIP) e o relatório inteiro
     * quando não houver snapshot da frente 8: montados do período uma vez e gravados em invoice_reports.
     * Com $refresh, refaz a nossa parte (só se a fatura não estiver paga).
     */
    public static function snapshot(PDO $pdo, array $invoice, bool $refresh = false): array
    {
        $id = (int)$invoice['id'];
        $st = $pdo->prepare('SELECT snapshot FROM invoice_reports WHERE invoice_id = ?');
        $st->execute([$id]);
        $raw = $st->fetchColumn();
        $mine = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($mine) || ($refresh && $invoice['status'] !== 'paid')) {
            $mine = self::compute($pdo, $invoice);
            $pdo->prepare('DELETE FROM invoice_reports WHERE invoice_id = ?')->execute([$id]);
            $pdo->prepare('INSERT INTO invoice_reports (invoice_id, snapshot, created_at) VALUES (?, ?, ?)')
                ->execute([$id, json_encode($mine, JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s')]);
        }
        $billing = self::billingSnapshot($pdo, $id);
        if ($billing && isset($billing['sales'])) {
            $mine = array_merge($mine, self::fromBillingSnapshot($billing));
        }
        return $mine;
    }

    /** Converte o snapshot da frente 8 (Billing::salesSnapshotFromLedgers + invoice.lines) para o formato da página. */
    public static function fromBillingSnapshot(array $b): array
    {
        $sales = (array)($b['sales'] ?? []);
        $prev = (array)($b['previous'] ?? []);
        $roles = (array)($b['by_role'] ?? []);
        $byRole = ['upsell' => 0.0, 'downsell' => 0.0, 'live' => 0.0];
        $roleCount = ['upsell' => 0, 'downsell' => 0, 'live' => 0];
        foreach ($roles as $role => $r) {
            $k = isset($byRole[$role]) ? $role : 'upsell';
            $byRole[$k] = round($byRole[$k] + (float)($r['revenue'] ?? 0), 2);
            $roleCount[$k] += (int)($r['count'] ?? 0);
        }
        $daily = [];
        $best = null;
        foreach ((array)($b['daily'] ?? []) as $d) {
            $row = ['day' => (string)$d['day'], 'amount' => (float)($d['pages'] ?? 0), 'count' => (int)($d['pages_count'] ?? 0)];
            $daily[] = $row;
            if ($row['amount'] > 0 && (!$best || $row['amount'] > $best['amount'])) $best = $row;
        }
        $pagesCount = (int)($sales['pages_count'] ?? 0);
        $raffleCount = (int)($sales['raffle_count'] ?? 0);
        $out = [
            'revenue'          => (float)($sales['pages'] ?? 0),
            'sales_count'      => $pagesCount,
            'ticket'           => (float)($b['ticket']['pages'] ?? ($pagesCount ? round((float)($sales['pages'] ?? 0) / $pagesCount, 2) : 0)),
            'previous_revenue' => (float)($prev['pages'] ?? 0),
            'delta_pct'        => isset($prev['delta_pages_pct']) ? (float)$prev['delta_pages_pct'] : null,
            'raffle_revenue'   => (float)($sales['raffle'] ?? 0),
            'raffle_count'     => $raffleCount,
            'share_of_total'   => (float)($sales['pages_share'] ?? 0),
            'by_role'          => $byRole,
            'by_role_count'    => $roleCount,
            'daily'            => $daily,
            'best_day'         => $best,
            'booster_rate'     => $raffleCount > 0 ? SalesLedger::pct((float)$roleCount['upsell'], (float)$raffleCount) : null,
            'source'           => 'billing',
        ];
        if (!empty($b['period']['from'])) $out['period'] = ['from' => $b['period']['from'], 'to' => $b['period']['to'], 'days' => count($daily)];
        if (!empty($prev['from'])) $out['previous_period'] = ['from' => $prev['from'], 'to' => $prev['to']];
        $lines = [];
        foreach ((array)($b['invoice']['lines'] ?? []) as $l) {
            $label = (string)($l['description'] ?? $l['kind_label'] ?? '');
            if ($label === '' || !isset($l['amount'])) continue;
            $detail = (string)($l['kind_label'] ?? '');
            $lines[] = ['label' => $label, 'detail' => $detail !== $label ? $detail : '', 'amount' => round((float)$l['amount'], 2)];
        }
        if ($lines) $out['lines'] = $lines;
        return $out;
    }

    /** Monta os números do período da fatura (vendas das páginas, comparação, dias, aceite, Pix). */
    public static function compute(PDO $pdo, array $invoice): array
    {
        $ws = (int)$invoice['workspace_id'];
        $from = (string)$invoice['period_start'];
        $to = (string)$invoice['period_end'];
        $campaign = $invoice['campaign_id'] ?? null;
        [$pFrom, $pTo] = SalesLedger::previousRange($from, $to);

        $cur = self::filterCampaign(SalesLedger::load($pdo, [$ws], $from, $to), $campaign);
        $prev = self::filterCampaign(SalesLedger::load($pdo, [$ws], $pFrom, $pTo), $campaign);

        $revenue = round(array_sum(array_column($cur['upsell'], 'amount')), 2);
        $count = count($cur['upsell']);
        $prevRevenue = round(array_sum(array_column($prev['upsell'], 'amount')), 2);
        $raffle = round(array_sum(array_column($cur['raffle'], 'amount')), 2);
        $raffleCount = count($cur['raffle']);

        $byRole = ['upsell' => 0.0, 'downsell' => 0.0, 'live' => 0.0];
        $roleCount = ['upsell' => 0, 'downsell' => 0, 'live' => 0];
        foreach ($cur['upsell'] as $u) {
            $role = $cur['offers'][$u['offer_id']]['role'] ?? 'upsell';
            if (!isset($byRole[$role])) $role = 'upsell';
            $byRole[$role] += $u['amount'];
            $roleCount[$role]++;
        }
        $byRole = array_map(fn($v) => round($v, 2), $byRole);

        $daily = array_map(fn($d) => ['day' => $d['day'], 'amount' => $d['upsell'], 'count' => $d['upsell_count']], SalesLedger::daily($cur, $from, $to));
        $best = null;
        foreach ($daily as $d) if ($d['amount'] > 0 && (!$best || $d['amount'] > $best['amount'])) $best = $d;

        $booster = $raffleCount > 0 ? SalesLedger::pct((float)$roleCount['upsell'], (float)$raffleCount) : null;

        return [
            'version'         => 1,
            'period'          => ['from' => $from, 'to' => $to, 'days' => count($daily)],
            'previous_period' => ['from' => $pFrom, 'to' => $pTo],
            'revenue'         => $revenue,
            'sales_count'     => $count,
            'ticket'          => $count ? round($revenue / $count, 2) : 0.0,
            'previous_revenue'=> $prevRevenue,
            'delta_pct'       => $prevRevenue > 0 ? round(($revenue - $prevRevenue) / $prevRevenue * 100, 1) : null,
            'raffle_revenue'  => $raffle,
            'raffle_count'    => $raffleCount,
            'share_of_total'  => SalesLedger::pct($revenue, $revenue + $raffle),
            'by_role'         => $byRole,
            'by_role_count'   => $roleCount,
            'daily'           => $daily,
            'best_day'        => $best,
            'booster_rate'    => $booster,
            'booster_avg'     => self::portfolioBoosterAvg($pdo, $from, $to),
            'pix'             => self::pixStats($pdo, $ws, $from, $to),
            'vip_joins'       => self::vipJoins($pdo, $ws, $from, $to, $campaign),
            'lines'           => self::defaultLines($invoice),
            'built_at'        => gmdate('Y-m-d H:i:s'),
            'source'          => 'report',
        ];
    }

    private static function filterCampaign(array $ledger, $campaignId): array
    {
        if ($campaignId === null || $campaignId === '') return $ledger;
        $ledger['upsell'] = array_values(array_filter($ledger['upsell'], fn($u) => ($ledger['offers'][$u['offer_id']]['campaign_id'] ?? null) === (int)$campaignId));
        return $ledger;
    }

    /** Média da carteira: % de compradores da rifa que levaram o Booster (upsell), entre os clientes com vendas na rifa. */
    public static function portfolioBoosterAvg(PDO $pdo, string $from, string $to): ?float
    {
        try {
            $all = SalesLedger::load($pdo, null, $from, $to);
        } catch (\Throwable $e) {
            return null;
        }
        $raffle = [];
        $ups = [];
        foreach ($all['raffle'] as $r) $raffle[$r['ws']] = ($raffle[$r['ws']] ?? 0) + 1;
        foreach ($all['upsell'] as $u) {
            if (($all['offers'][$u['offer_id']]['role'] ?? 'upsell') === 'upsell') $ups[$u['ws']] = ($ups[$u['ws']] ?? 0) + 1;
        }
        $rates = [];
        foreach ($raffle as $ws => $n) if ($n > 0) $rates[] = min(100, ($ups[$ws] ?? 0) / $n * 100);
        return $rates ? round(array_sum($rates) / count($rates), 1) : null;
    }

    /** Pix gerados x pagos nas páginas do cliente (sem Pix simulado). */
    public static function pixStats(PDO $pdo, int $ws, string $from, string $to): array
    {
        [$a, $b] = SalesLedger::utcBounds($from, $to);
        try {
            $st = $pdo->prepare('SELECT id, status FROM orders WHERE workspace_id = ? AND created_at >= ? AND created_at < ?');
            $st->execute([$ws, $a, $b]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return ['generated' => 0, 'paid' => 0, 'rate' => null];
        }
        $test = SalesLedger::testOrderIds($pdo, array_map(fn($r) => (int)$r['id'], $rows));
        $gen = 0;
        $paid = 0;
        foreach ($rows as $r) {
            if (isset($test[(int)$r['id']])) continue;
            $gen++;
            if ($r['status'] === 'paid') $paid++;
        }
        return ['generated' => $gen, 'paid' => $paid, 'rate' => $gen ? SalesLedger::pct((float)$paid, (float)$gen) : null];
    }

    /** Entradas no Grupo VIP, se o fluxo registrar esse evento (null = sem dado). */
    public static function vipJoins(PDO $pdo, int $ws, string $from, string $to, $campaignId = null): ?int
    {
        [$a, $b] = SalesLedger::utcBounds($from, $to);
        try {
            $sql = "SELECT COUNT(*) FROM conversion_events WHERE workspace_id = ? AND event_name IN ('community_join', 'community_click', 'vip_join', 'group_join') AND created_at >= ? AND created_at < ?";
            $args = [$ws, $a, $b];
            if ($campaignId !== null && $campaignId !== '') { $sql .= ' AND campaign_id = ?'; $args[] = (int)$campaignId; }
            $st = $pdo->prepare($sql);
            $st->execute($args);
            $n = (int)$st->fetchColumn();
            return $n > 0 ? $n : null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    public static function defaultLines(array $invoice): array
    {
        $pct = rtrim(rtrim(number_format((float)$invoice['commission_pct'], 2, ',', ''), '0'), ',');
        return [[
            'label'  => 'Comissão de ' . $pct . '% sobre as vendas das páginas',
            'detail' => self::brl((float)$invoice['upsell_revenue']) . ' em ' . (int)$invoice['sales_count'] . ' venda' . ((int)$invoice['sales_count'] === 1 ? '' : 's'),
            'amount' => round((float)$invoice['amount'], 2),
        ]];
    }

    /** Aceita linhas no formato da frente 8 (label/description/title + amount/total/value). */
    public static function normalizeLines($lines): array
    {
        if (!is_array($lines)) return [];
        $out = [];
        foreach ($lines as $l) {
            if (!is_array($l)) continue;
            $label = (string)($l['label'] ?? $l['description'] ?? $l['title'] ?? $l['name'] ?? '');
            $amount = $l['amount'] ?? $l['total'] ?? $l['value'] ?? null;
            if ($label === '' || !is_numeric($amount)) continue;
            $out[] = ['label' => $label, 'detail' => (string)($l['detail'] ?? $l['note'] ?? ''), 'amount' => round((float)$amount, 2)];
        }
        return $out;
    }

    // ── Página ──

    /** Tudo o que a página /r/{token} precisa (sem nada sensível). */
    public static function view(PDO $pdo, array $invoice, array $config = []): array
    {
        $id = (int)$invoice['id'];
        $acc = Billing::account($pdo, (int)$invoice['workspace_id']);
        $snap = self::snapshot($pdo, $invoice);
        $charge = null;
        $paid = $invoice['status'] === 'paid';
        if ($paid) {
            if (!self::hasEvent($pdo, $id, 'paid')) InvoicePix::markInvoicePaid($pdo, $id, (string)($invoice['paid_source'] ?? '') ?: 'manual'); // baixa feita no Financeiro
            $charge = InvoicePix::charge($pdo, $id);
        } else {
            $charge = InvoicePix::ensure($pdo, $invoice, $config);
        }
        $total = round((float)$invoice['amount'], 2);
        $lines = $snap['lines'] ?: self::defaultLines($invoice);
        $linesSum = round(array_sum(array_column($lines, 'amount')), 2);
        // Linhas antigas do nosso snapshot que não fecham com o valor atual da fatura: refaz pela fatura.
        if (abs($linesSum - $total) >= 0.01 && ($snap['source'] ?? '') !== 'billing') $lines = self::defaultLines($invoice);
        return [
            'invoice' => [
                'id' => $id, 'number' => str_pad((string)$id, 5, '0', STR_PAD_LEFT), 'status' => $invoice['status'], 'overdue' => !empty($invoice['overdue']),
                'amount' => $total, 'due_date' => $invoice['due_date'] ?? null, 'paid_at' => $invoice['paid_at'] ?? null,
                'period_start' => $invoice['period_start'], 'period_end' => $invoice['period_end'], 'cycle' => (string)(($invoice['cycle'] ?? '') ?: ($acc['billing_cycle'] ?? 'weekly')),
            ],
            'client'  => ['name' => self::clientName($pdo, $invoice, $acc), 'contact' => (string)($acc['contact_name'] ?? '')],
            'report'  => $snap,
            'lines'   => $lines,
            'pix'     => $charge && !empty($charge['copy_paste']) ? [
                'copy_paste' => $charge['copy_paste'], 'dynamic' => $charge['dynamic'], 'status' => $charge['status'],
                'qr_svg' => $paid ? null : InvoicePix::qrSvg($charge['copy_paste']), 'expires_at' => $charge['expires_at'] ?? null,
            ] : null,
            'manager_whatsapp' => self::managerWhatsapp($pdo),
        ];
    }

    public static function clientName(PDO $pdo, array $invoice, array $acc): string
    {
        try {
            $st = $pdo->prepare('SELECT name FROM workspaces WHERE id = ?');
            $st->execute([(int)$invoice['workspace_id']]);
            $n = (string)($st->fetchColumn() ?: '');
        } catch (\PDOException $e) {
            $n = '';
        }
        return $n !== '' ? $n : ((string)($acc['legal_name'] ?? '') ?: 'Cliente');
    }

    /** WhatsApp do gestor: billing_settings.manager_whatsapp ou UPSCALE_MANAGER_WHATSAPP. */
    public static function managerWhatsapp(PDO $pdo): string
    {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM billing_settings WHERE setting_key = 'manager_whatsapp'");
            $st->execute();
            $v = Billing::digits((string)($st->fetchColumn() ?: ''));
            if ($v !== '') return $v;
        } catch (\PDOException $e) {
        }
        return Billing::digits((string)(getenv('UPSCALE_MANAGER_WHATSAPP') ?: ''));
    }

    // ── Mensagens ──

    public static function message(array $invoice, string $firstName, string $link, array $snap): string
    {
        $periodo = self::periodLabel($invoice['period_start'], $invoice['period_end']);
        $lines = [];
        $lines[] = 'Olá' . ($firstName !== '' ? ', ' . $firstName : '') . '!';
        $lines[] = '';
        $lines[] = 'Seu relatório ' . ($invoice['period_start'] === $invoice['period_end'] ? 'do dia ' : 'da semana ') . $periodo . ' está pronto: '
            . 'você vendeu *' . self::brl((float)($snap['revenue'] ?? $invoice['upsell_revenue'])) . '* com as páginas upScale'
            . (isset($snap['delta_pct']) && $snap['delta_pct'] !== null ? ' (' . ($snap['delta_pct'] >= 0 ? '+' : '') . self::num($snap['delta_pct']) . '% sobre o período anterior)' : '') . '.';
        $lines[] = '';
        $lines[] = 'Fatura #' . $invoice['id'] . ': *' . self::brl((float)$invoice['amount']) . '*' . (!empty($invoice['due_date']) ? ', vence em ' . self::dmy($invoice['due_date']) : '') . '.';
        $lines[] = 'Veja o relatório e pague pelo Pix neste link:';
        $lines[] = $link;
        return implode("\n", $lines);
    }

    /** $kind: due (no dia do vencimento) | overdue (2 dias depois). */
    public static function reminderMessage(array $invoice, string $firstName, string $link, string $kind): string
    {
        $hi = 'Olá' . ($firstName !== '' ? ', ' . $firstName : '') . '!';
        $val = self::brl((float)$invoice['amount']);
        $body = $kind === 'due'
            ? 'Passando para lembrar que a fatura #' . $invoice['id'] . ' da upScale, de *' . $val . '*, vence hoje (' . self::dmy((string)$invoice['due_date']) . ').'
            : 'A fatura #' . $invoice['id'] . ' da upScale, de *' . $val . '*, venceu em ' . self::dmy((string)$invoice['due_date']) . ' e ainda está em aberto.';
        return $hi . "\n\n" . $body . "\nO relatório e o Pix estão aqui:\n" . $link . "\n\nSe já pagou, pode desconsiderar.";
    }

    /**
     * Lembretes que vencem hoje: no dia do vencimento (due) e 2 dias depois (overdue),
     * só faturas em aberto com valor e que ainda não receberam aquele lembrete.
     * @return array<int, array{invoice: array, kind: string, phone: string, message: string, link: string}>
     */
    public static function dueReminders(PDO $pdo, array $config, ?DateTimeImmutable $today = null): array
    {
        $today = ($today ?? new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->setTime(0, 0);
        $targets = ['due' => $today->format('Y-m-d'), 'overdue' => $today->modify('-2 days')->format('Y-m-d')];
        $st = $pdo->prepare("SELECT id FROM billing_invoices WHERE due_date IN (?, ?) AND status IN ('open', 'sent', 'viewed', 'overdue') AND amount > 0 ORDER BY id ASC");
        $st->execute([$targets['due'], $targets['overdue']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $inv = Billing::invoice($pdo, (int)$id);
            if (!$inv) continue;
            $kind = $inv['due_date'] === $targets['due'] ? 'due' : 'overdue';
            if (self::hasEvent($pdo, (int)$id, 'reminder', $kind)) continue;
            $acc = Billing::account($pdo, (int)$inv['workspace_id']);
            $link = self::link($pdo, (int)$id, $config);
            $out[] = ['invoice' => $inv, 'kind' => $kind, 'phone' => (string)($acc['whatsapp'] ?? ''),
                'message' => self::reminderMessage($inv, self::firstName($acc), $link, $kind), 'link' => $link];
        }
        return $out;
    }

    public static function firstName(array $acc, string $fallback = ''): string
    {
        $n = trim((string)($acc['contact_name'] ?? ''));
        $f = $n !== '' ? explode(' ', $n)[0] : '';
        return $f !== '' ? $f : $fallback;
    }

    public static function periodLabel(string $from, string $to): string
    {
        if ($from === $to) return self::dmy($from);
        $a = explode('-', $from);
        $b = explode('-', $to);
        return $a[0] === $b[0] ? $a[2] . '/' . $a[1] . ' a ' . $b[2] . '/' . $b[1] : self::dmy($from) . ' a ' . self::dmy($to);
    }

    public static function brl(float $v): string
    {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }

    public static function num(float $v, int $dec = 1): string
    {
        $s = number_format($v, $dec, ',', '.');
        return $dec > 0 ? rtrim(rtrim($s, '0'), ',') : $s;
    }

    public static function dmy(string $d): string
    {
        $p = explode('-', substr($d, 0, 10));
        return count($p) === 3 ? $p[2] . '/' . $p[1] . '/' . $p[0] : $d;
    }

    /** Data/hora UTC do banco → "DD/MM" em Brasília. */
    public static function localDm(?string $utc): string
    {
        if (!$utc) return '';
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(SalesLedger::TZ))->format('d/m');
        } catch (\Exception $e) {
            return '';
        }
    }
}
