<?php
declare(strict_types=1);

namespace App\Billing;

use App\Errors\Recorder;
use PDO;

/**
 * Conciliação diária (plano 1.7): para cada cliente e dia de Brasília, confere
 *   pago (pedidos pagos por Pix real) × entregue (aviso de cotas confirmado pela rifa) × comissão estimada,
 * e aponta o que não fecha. Grava em reconciliation_reports e, se houver divergência, registra na
 * Central de erros (tipo "reconciliation") para a equipe conferir. Só lê pagamentos: não altera nada.
 *
 * Comissão: estimativa pelo plano do cliente (% sobre a base + valor por venda), sem valor fixo nem mínimo,
 * que são do ciclo. A fonte da verdade da comissão ainda é decisão em aberto (registro de decisões, P-04).
 */
final class DailyReconciliation
{
    /** Situações do aviso de cotas que contam como divergência. */
    public const DELIVERY_LABELS = [
        'delivered' => 'entregue à rifa',
        'retrying'  => 'ainda tentando avisar a rifa',
        'gave_up'   => 'rifa não confirmou (desistiu)',
        'no_url'    => 'cliente sem endereço de aviso da rifa',
        'no_row'    => 'sem registro na fila de avisos',
    ];

    /**
     * Calcula a conciliação de um dia (AAAA-MM-DD, Brasília) para os clientes com movimento.
     * @param int[]|null $workspaceIds null = todos
     * @return array<int, array> um relatório por cliente
     */
    public static function run(PDO $pdo, string $day, ?array $workspaceIds = null, bool $save = true): array
    {
        $day = SalesLedger::cleanDate($day);
        [$startUtc, $endUtc] = SalesLedger::utcBounds($day, $day);
        $ledger = SalesLedger::load($pdo, $workspaceIds, $day, $day, false);

        // Pedidos pagos por Pix real, por cliente.
        $byWs = [];
        foreach ($ledger['upsell'] as $u) {
            $byWs[$u['ws']]['orders'][$u['id']] = $u['amount'];
        }
        foreach ($ledger['raffle'] as $r) {
            $byWs[$r['ws']]['raffle'][] = $r['amount'];
        }

        // Inconsistências entre transação e pedido, e pagamentos em análise, no mesmo dia.
        $wsFilter = '';
        $wsArgs = [];
        if ($workspaceIds !== null) {
            $ids = array_values(array_unique(array_map('intval', $workspaceIds)));
            if (!$ids) return [];
            $wsFilter = ' AND o.workspace_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $wsArgs = $ids;
        }
        $st = $pdo->prepare("SELECT o.workspace_id AS ws, o.id AS order_id, t.id AS tx_id FROM transactions t JOIN orders o ON o.id = t.order_id
            WHERE t.status = 'paid' AND o.status <> 'paid' AND t.paid_at >= ? AND t.paid_at < ?" . $wsFilter);
        $st->execute(array_merge([$startUtc, $endUtc], $wsArgs));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byWs[(int)$r['ws']]['tx_paid_order_open'][] = (int)$r['order_id'];
        }
        try {
            $st = $pdo->prepare("SELECT o.workspace_id AS ws, o.id AS order_id FROM transactions t JOIN orders o ON o.id = t.order_id
                WHERE t.review_reason IS NOT NULL AND t.status <> 'paid' AND t.review_at >= ? AND t.review_at < ?" . $wsFilter);
            $st->execute(array_merge([$startUtc, $endUtc], $wsArgs));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $byWs[(int)$r['ws']]['review'][] = (int)$r['order_id'];
            }
        } catch (\PDOException $e) {
            // banco sem a migração 0065
        }

        $reports = [];
        foreach ($byWs as $ws => $d) {
            $reports[$ws] = self::report($pdo, (int)$ws, $day, $d);
            if ($save) self::save($pdo, $reports[$ws]);
        }
        ksort($reports);
        return array_values($reports);
    }

    private static function report(PDO $pdo, int $ws, string $day, array $d): array
    {
        $orders = $d['orders'] ?? [];
        $delivery = array_fill_keys(array_keys(self::DELIVERY_LABELS), []);
        if ($orders) {
            $ids = array_keys($orders);
            $status = [];
            try {
                foreach (array_chunk($ids, 400) as $chunk) {
                    $st = $pdo->prepare('SELECT order_id, status FROM postback_outbox WHERE order_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
                    $st->execute($chunk);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $status[(int)$r['order_id']] = (string)$r['status'];
                }
            } catch (\PDOException $e) {
                // banco sem a fila (migração 0061): tudo fica "sem registro"
            }
            foreach ($ids as $id) {
                $s = $status[$id] ?? 'no_row';
                $key = match ($s) {
                    'delivered' => 'delivered',
                    'pending', 'sending' => 'retrying',
                    'gave_up' => 'gave_up',
                    'no_url' => 'no_url',
                    default => 'no_row',
                };
                $delivery[$key][] = $id;
            }
        }

        $paidAmount = round(array_sum($orders), 2);
        $raffleAmount = round(array_sum($d['raffle'] ?? []), 2);
        $acc = Billing::account($pdo, $ws);
        $all = ($acc['sales_base'] ?? 'pages') === 'all';
        $base = $all ? round($paidAmount + $raffleAmount, 2) : $paidAmount;
        $count = count($orders) + ($all ? count($d['raffle'] ?? []) : 0);
        $commission = round(Billing::commission($base, (float)($acc['commission_pct'] ?? 0)) + $count * (float)($acc['per_sale_fee'] ?? 0), 2);

        $issues = [];
        foreach (['retrying', 'gave_up', 'no_url', 'no_row'] as $k) {
            if ($delivery[$k]) $issues[] = ['tipo' => $k, 'texto' => count($delivery[$k]) . ' pedido(s) pago(s): ' . self::DELIVERY_LABELS[$k], 'pedidos' => array_slice($delivery[$k], 0, 50)];
        }
        if (!empty($d['tx_paid_order_open'])) {
            $issues[] = ['tipo' => 'tx_paid_order_open', 'texto' => count($d['tx_paid_order_open']) . ' Pix pago(s) com o pedido ainda em aberto', 'pedidos' => array_slice($d['tx_paid_order_open'], 0, 50)];
        }
        if (!empty($d['review'])) {
            $issues[] = ['tipo' => 'review', 'texto' => count($d['review']) . ' pagamento(s) em análise (valor menor que o cobrado)', 'pedidos' => array_slice($d['review'], 0, 50)];
        }

        return [
            'workspace_id'        => $ws,
            'day'                 => $day,
            'paid_count'          => count($orders),
            'paid_amount'         => $paidAmount,
            'delivered_count'     => count($delivery['delivered']),
            'raffle_sales'        => count($d['raffle'] ?? []),
            'raffle_amount'       => $raffleAmount,
            'commission_base'     => $base,
            'commission_estimate' => $commission,
            'delivery'            => array_map('count', $delivery),
            'issues'              => $issues,
            'issues_count'        => array_sum(array_map(fn($i) => count($i['pedidos']), $issues)),
        ];
    }

    private static function save(PDO $pdo, array $r): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $data = json_encode(['delivery' => $r['delivery'], 'issues' => $r['issues'], 'raffle_sales' => $r['raffle_sales'],
            'raffle_amount' => $r['raffle_amount'], 'commission_base' => $r['commission_base']], JSON_UNESCAPED_UNICODE);
        $vals = [$r['paid_count'], $r['paid_amount'], $r['delivered_count'], $r['issues_count'], $r['commission_estimate'], $data, $now];
        $up = $pdo->prepare('UPDATE reconciliation_reports SET paid_count = ?, paid_amount = ?, delivered_count = ?, issues_count = ?,
            commission_estimate = ?, data = ?, updated_at = ? WHERE workspace_id = ? AND day = ?');
        $up->execute(array_merge($vals, [$r['workspace_id'], $r['day']]));
        if ($up->rowCount() === 0) {
            $pdo->prepare('INSERT INTO reconciliation_reports (paid_count, paid_amount, delivered_count, issues_count, commission_estimate, data,
                updated_at, workspace_id, day, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge($vals, [$r['workspace_id'], $r['day'], $now]));
        }
        if ($r['issues']) {
            Recorder::server($pdo, $r['workspace_id'], 'reconciliation',
                'Conciliação de ' . date('d/m', strtotime($r['day'])) . ': ' . implode('; ', array_column($r['issues'], 'texto')),
                ['dia' => $r['day'], 'pagos' => $r['paid_count'], 'valor_pago' => $r['paid_amount'], 'entregues' => $r['delivered_count'],
                 'comissao_estimada' => $r['commission_estimate'], 'divergencias' => $r['issues']], 'recon:' . $r['workspace_id'] . ':' . $r['day']);
        }
    }
}
