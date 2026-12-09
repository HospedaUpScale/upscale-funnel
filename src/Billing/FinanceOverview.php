<?php

namespace App\Billing;

use DateTimeImmutable;
use PDO;

/**
 * Leituras do financeiro do super admin (upScale 2.0): visão do mês, entradas x saídas por
 * semana, lista de faturas com filtros, planos por cliente, repasses e status do Pix.
 *
 * Repasses vêm das tabelas da frente 10 (partner_ledger / partner_payouts). Enquanto elas
 * não existem, os valores ficam em zero e as listas vazias.
 */
class FinanceOverview
{
    /** "YYYY-MM" válido → primeiro e último dia. */
    public static function monthBounds(?string $ym, ?DateTimeImmutable $today = null): array
    {
        if (!$ym || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) $ym = ($today ?? Billing::today())->format('Y-m');
        $first = new DateTimeImmutable($ym . '-01');
        return [$ym, $first->format('Y-m-d'), $first->format('Y-m-t')];
    }

    /**
     * Visão do mês: a receber, recebido, vencido, repasses a pagar, custos e resultado
     * (recebido − repasses − custos), mais a série semanal de entradas x saídas.
     */
    public static function overview(PDO $pdo, ?string $ym = null, ?DateTimeImmutable $today = null, ?array $scope = null): array
    {
        [$sw, $sa] = self::scope($scope, 'workspace_id');
        [$ym, $from, $to] = self::monthBounds($ym, $today);
        $todayStr = ($today ?? Billing::today())->format('Y-m-d');

        // Em aberto (saldo, não depende do mês).
        $st = $pdo->prepare("SELECT id, amount, due_date, status FROM billing_invoices WHERE status IN ('open', 'sent', 'viewed', 'overdue') AND $sw");
        $st->execute($sa);
        $open = $st->fetchAll(PDO::FETCH_ASSOC);
        $receivable = 0.0; $receivableN = 0; $overdue = 0.0; $overdueN = 0; $drafts = 0;
        foreach ($open as $i) {
            $receivable += (float)$i['amount'];
            $receivableN++;
            if ($i['status'] === 'open') $drafts++;
            if ($i['status'] === 'overdue' || (!empty($i['due_date']) && $i['due_date'] < $todayStr)) { $overdue += (float)$i['amount']; $overdueN++; }
        }

        $paid = self::paidInRange($pdo, $from, $to, $scope);
        $received = round(array_sum(array_column($paid, 'amount')), 2);
        [, $pFrom, $pTo] = self::monthBounds((new DateTimeImmutable($from))->modify('-1 month')->format('Y-m'));
        $prevReceived = round(array_sum(array_column(self::paidInRange($pdo, $pFrom, $pTo, $scope), 'amount')), 2);

        $expenses = Billing::expenses($pdo, $from, $to);
        $costs = round(array_sum(array_column($expenses, 'amount')), 2);
        $payable = self::partnerPayable($pdo);
        $payoutsPaid = self::payoutsPaidInRange($pdo, $from, $to);

        $result = round($received - $payable - $costs, 2);
        return [
            'month' => $ym,
            'month_label' => ucfirst(Billing::monthName($ym)),
            'from' => $from,
            'to' => $to,
            'kpis' => [
                'receivable' => ['amount' => round($receivable, 2), 'count' => $receivableN, 'drafts' => $drafts],
                'received' => ['amount' => $received, 'count' => count($paid), 'previous' => $prevReceived,
                    'delta_pct' => $prevReceived > 0 ? round(($received - $prevReceived) / $prevReceived * 100, 1) : null],
                'overdue' => ['amount' => round($overdue, 2), 'count' => $overdueN],
                'payouts' => ['amount' => $payable, 'available' => self::tableExists($pdo, 'partner_ledger')],
                'costs' => ['amount' => $costs, 'count' => count($expenses)],
                'result' => ['amount' => $result],
            ],
            'weekly' => self::weekly($from, $to, $paid, $expenses, $payoutsPaid),
        ];
    }

    /** Trecho de WHERE para o escopo de clientes (null = todos). */
    public static function scope(?array $ids, string $col): array
    {
        if ($ids === null) return ['1 = 1', []];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return ['1 = 0', []];
        return [$col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    /** Resultado do mês (função pura): recebido − repasses − custos. */
    public static function result(float $received, float $payouts, float $costs): float
    {
        return round($received - $payouts - $costs, 2);
    }

    /** Faturas pagas com paid_at dentro dos dias (Brasília). */
    public static function paidInRange(PDO $pdo, string $from, string $to, ?array $scope = null): array
    {
        [$a, $b] = SalesLedger::utcBounds($from, $to);
        [$sw, $sa] = self::scope($scope, 'workspace_id');
        $st = $pdo->prepare("SELECT id, workspace_id, amount, paid_at FROM billing_invoices WHERE status = 'paid' AND paid_at >= ? AND paid_at < ? AND $sw");
        $st->execute(array_merge([$a, $b], $sa));
        return array_map(fn($r) => ['id' => (int)$r['id'], 'workspace_id' => (int)$r['workspace_id'], 'amount' => (float)$r['amount'], 'day' => SalesLedger::localDay((string)$r['paid_at'])], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Semanas do mês (segunda a domingo, cortadas no mês). Entradas = faturas pagas;
     * saídas = custos + repasses pagos.
     */
    public static function weekly(string $from, string $to, array $paid, array $expenses, array $payouts): array
    {
        $weeks = [];
        $d = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);
        while ($d <= $end) {
            $sunday = $d->modify('+' . (7 - (int)$d->format('N')) . ' days');
            if ($sunday > $end) $sunday = $end;
            $weeks[] = ['from' => $d->format('Y-m-d'), 'to' => $sunday->format('Y-m-d'), 'label' => Billing::dayText($d->format('Y-m-d')) . '–' . Billing::dayText($sunday->format('Y-m-d')),
                'in' => 0.0, 'costs' => 0.0, 'payouts' => 0.0, 'out' => 0.0];
            $d = $sunday->modify('+1 day');
        }
        $put = function (string $day, float $v, string $k) use (&$weeks) {
            foreach ($weeks as &$w) if ($day >= $w['from'] && $day <= $w['to']) { $w[$k] = round($w[$k] + $v, 2); return; }
        };
        foreach ($paid as $p) $put($p['day'], $p['amount'], 'in');
        foreach ($expenses as $e) $put($e['spent_on'], $e['amount'], 'costs');
        foreach ($payouts as $p) $put($p['day'], $p['amount'], 'payouts');
        foreach ($weeks as &$w) $w['out'] = round($w['costs'] + $w['payouts'], 2);
        return $weeks;
    }

    // ── Repasses (tabelas da frente 10) ──

    public static function tableExists(PDO $pdo, string $table): bool
    {
        if (!preg_match('/^[a-z_]+$/', $table)) return false;
        try {
            $pdo->query("SELECT 1 FROM $table LIMIT 1");
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }

    /** Soma do partner_ledger disponível para repasse; 0 se a tabela ainda não existir. */
    public static function partnerPayable(PDO $pdo): float
    {
        if (!self::tableExists($pdo, 'partner_ledger')) return 0.0;
        try {
            // Frente 10 usa status em português ('disponivel'); 'available' fica por compatibilidade.
            return round((float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM partner_ledger WHERE status IN ('disponivel', 'available')")->fetchColumn(), 2);
        } catch (\PDOException $e) {
        }
        return 0.0;
    }

    /** Repasses pagos no intervalo (saídas do gráfico). */
    public static function payoutsPaidInRange(PDO $pdo, string $from, string $to): array
    {
        $out = [];
        foreach (self::payouts($pdo, 500) as $p) {
            if (!$p['paid'] || !$p['paid_at']) continue;
            $day = strlen((string)$p['paid_at']) <= 10 ? (string)$p['paid_at'] : SalesLedger::localDay((string)$p['paid_at']);
            if ($day >= $from && $day <= $to) $out[] = ['day' => $day, 'amount' => $p['amount']];
        }
        return $out;
    }

    /**
     * Repasses (partner_payouts), normalizados para a tela. Lê colunas com nomes prováveis
     * para não depender do formato exato da frente 10. [] se a tabela não existir.
     */
    public static function payouts(PDO $pdo, int $limit = 50, bool $pendingOnly = false): array
    {
        if (!self::tableExists($pdo, 'partner_payouts')) return [];
        try {
            $rows = $pdo->query('SELECT * FROM partner_payouts ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit)))->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
        $partnerNames = Billing::workspaceNames($pdo); // partner_id = workspace do parceiro (frente 10)
        $pick = fn(array $r, array $keys, $def = null) => array_reduce($keys, fn($c, $k) => $c ?? (isset($r[$k]) && $r[$k] !== '' ? $r[$k] : null)) ?? $def;
        $out = [];
        foreach ($rows as $r) {
            $status = strtolower((string)$pick($r, ['status', 'state'], 'pending'));
            $paidAt = $pick($r, ['paid_at', 'settled_at']);
            $cancelled = in_array($status, ['cancelled', 'canceled', 'cancelado'], true);
            $paid = in_array($status, ['paid', 'pago', 'confirmado', 'contestado', 'settled', 'done'], true) || ($paidAt !== null && !$cancelled);
            if ($pendingOnly && ($paid || $cancelled)) continue;
            $pid = (int)$pick($r, ['partner_id', 'workspace_id'], 0);
            $out[] = [
                'id' => (int)($r['id'] ?? 0),
                'partner_id' => $pid,
                'partner_name' => (string)$pick($r, ['partner_name', 'name'], $partnerNames[$pid] ?? ($pid ? 'Parceiro #' . $pid : 'Parceiro')),
                'amount' => round((float)$pick($r, ['amount', 'total', 'value'], 0), 2),
                'status' => $status,
                'paid' => $paid,
                'paid_at' => $paidAt,
                'due_date' => $pick($r, ['scheduled_for', 'due_date', 'period_end']),
                'receipt_url' => $pick($r, ['receipt_url']),
                'created_at' => $pick($r, ['created_at']),
            ];
        }
        return $out;
    }

    // ── Faturas: lista com filtros e paginação ──

    /**
     * Filtros: status (open|sent|viewed|overdue|paid|cancelled), q (nome do cliente),
     * workspace_id, month (YYYY-MM: período terminando no mês), page, per_page.
     */
    public static function invoiceList(PDO $pdo, array $f, ?DateTimeImmutable $today = null): array
    {
        $todayStr = ($today ?? Billing::today())->format('Y-m-d');
        $where = ['1 = 1'];
        $args = [];
        $status = (string)($f['status'] ?? '');
        switch ($status) {
            case 'overdue':
                $where[] = "(i.status = 'overdue' OR (i.status IN ('open', 'sent', 'viewed') AND i.due_date < ?))";
                $args[] = $todayStr;
                break;
            case 'open': case 'sent': case 'viewed':
                $where[] = 'i.status = ? AND (i.due_date IS NULL OR i.due_date >= ?)';
                array_push($args, $status, $todayStr);
                break;
            case 'unpaid':
                $where[] = "i.status IN ('open', 'sent', 'viewed', 'overdue')";
                break;
            case 'paid':
                $where[] = "i.status = 'paid'";
                break;
            case 'cancelled':
                $where[] = "i.status IN ('cancelled', 'refunded')";
                break;
        }
        if (!empty($f['workspace_id'])) { $where[] = 'i.workspace_id = ?'; $args[] = (int)$f['workspace_id']; }
        [$sw, $sa] = self::scope($f['scope'] ?? null, 'i.workspace_id');
        $where[] = $sw;
        array_push($args, ...$sa);
        if (!empty($f['month']) && preg_match('/^\d{4}-\d{2}$/', (string)$f['month'])) {
            [, $mf, $mt] = self::monthBounds((string)$f['month']);
            $where[] = 'i.period_end >= ? AND i.period_end <= ?';
            array_push($args, $mf, $mt);
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            if (preg_match('/^#?(\d+)$/', $q, $m)) { $where[] = '(i.id = ? OR w.name LIKE ?)'; array_push($args, (int)$m[1], '%' . $q . '%'); }
            else { $where[] = 'w.name LIKE ?'; $args[] = '%' . $q . '%'; }
        }
        $per = max(5, min(100, (int)($f['per_page'] ?? 20)));
        $page = max(1, (int)($f['page'] ?? 1));
        $sqlWhere = implode(' AND ', $where);
        $st = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices i LEFT JOIN workspaces w ON w.id = i.workspace_id WHERE $sqlWhere");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT i.id FROM billing_invoices i LEFT JOIN workspaces w ON w.id = i.workspace_id WHERE $sqlWhere ORDER BY i.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        $names = Billing::workspaceNames($pdo);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $i = Billing::invoice($pdo, (int)$id);
            if (!$i) continue;
            $i['workspace_name'] = $names[$i['workspace_id']] ?? ('Cliente #' . $i['workspace_id']);
            $i['sales_total'] = round($i['upsell_revenue'] + $i['raffle_revenue'], 2);
            unset($i['pix_copy_paste']);
            $rows[] = $i;
        }
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $per, 'pages' => max(1, (int)ceil($total / $per))];
    }

    // ── Planos por cliente ──

    public static function plans(PDO $pdo, ?DateTimeImmutable $today = null, ?array $scope = null): array
    {
        $accounts = Billing::accounts($pdo);
        $last = [];
        foreach ($pdo->query("SELECT workspace_id, MAX(id) AS id FROM billing_invoices WHERE status NOT IN ('cancelled', 'refunded') GROUP BY workspace_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $last[(int)$r['workspace_id']] = (int)$r['id'];
        }
        $out = [];
        foreach (Billing::clientNames($pdo) as $id => $name) {
            if ($scope !== null && !in_array($id, $scope, true)) continue;
            $acc = $accounts[$id] ?? Billing::defaultAccount($id);
            if (!$acc['configured']) $acc['plan_label'] = Billing::planLabel($acc);
            $period = Billing::periodFor($acc['billing_cycle'], $today);
            $lastInv = isset($last[$id]) ? Billing::invoice($pdo, $last[$id]) : null;
            $out[] = [
                'workspace_id' => $id,
                'workspace_name' => $name,
                'account' => $acc,
                'cycle_label' => Billing::CYCLES[$acc['billing_cycle']] ?? $acc['billing_cycle'],
                'next_period' => $period ? ['from' => $period[0], 'to' => $period[1]] : null,
                'last_invoice' => $lastInv ? ['id' => $lastInv['id'], 'amount' => $lastInv['amount'], 'status' => $lastInv['display_status'],
                    'status_label' => $lastInv['status_label'], 'period_start' => $lastInv['period_start'], 'period_end' => $lastInv['period_end']] : null,
            ];
        }
        usort($out, fn($a, $b) => [!$a['account']['configured'], mb_strtolower($a['workspace_name'])] <=> [!$b['account']['configured'], mb_strtolower($b['workspace_name'])]);
        return $out;
    }

    // ── Conta Pix da upScale ──

    public static function pixStatus(PDO $pdo): array
    {
        $s = Billing::settings($pdo);
        $configured = trim($s['pix_key']) !== '';
        $missing = 0;
        try {
            $missing = (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE status IN ('open', 'sent', 'viewed', 'overdue') AND amount > 0 AND (pix_copy_paste IS NULL OR pix_copy_paste = '')")->fetchColumn();
        } catch (\PDOException $e) {
        }
        return [
            'configured' => $configured,
            'key_masked' => Billing::maskKey($s['pix_key']),
            'merchant_name' => $s['merchant_name'],
            'merchant_city' => $s['merchant_city'],
            'due_days' => (int)$s['due_days'],
            'message_intro' => $s['message_intro'],
            'mode' => 'Pix copia e cola (chave da upScale)',
            'invoices_without_pix' => $missing,
        ];
    }
}
