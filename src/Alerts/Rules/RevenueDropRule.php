<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use App\Billing\SalesLedger;

/**
 * Queda de faturamento: faturamento de upsell dos últimos 7 dias fechados X% menor que o dos
 * 7 dias anteriores (horário de Brasília). Semana anterior pequena demais não conta.
 * Pix de teste fica de fora (SalesLedger).
 */
class RevenueDropRule extends Rule
{
    public function key(): string { return 'queda_faturamento'; }
    public function name(): string { return 'Queda de faturamento'; }
    public function description(): string { return 'Faturamento de upsell da semana X% menor que o da semana anterior.'; }
    public function defaultSeverity(): string { return 'atencao'; }

    public function paramSpec(): array
    {
        return [
            'pct_queda'        => ['label' => 'Queda de pelo menos', 'default' => 30, 'min' => 5, 'max' => 100, 'unit' => '%'],
            'minimo_anterior'  => ['label' => 'Só se a semana anterior passou de', 'default' => 300, 'min' => 0, 'max' => 1000000, 'unit' => 'R$'],
        ];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $today = $ctx->localToday();
        $curFrom = $today->modify('-7 days')->format('Y-m-d');
        $prevFrom = $today->modify('-14 days')->format('Y-m-d');
        $ledger = SalesLedger::load($ctx->pdo, null, $prevFrom, $today->modify('-1 day')->format('Y-m-d'));
        $cur = [];
        $prev = [];
        foreach ($ledger['upsell'] as $u) {
            if ($u['day'] >= $curFrom) $cur[$u['ws']] = ($cur[$u['ws']] ?? 0) + $u['amount'];
            else $prev[$u['ws']] = ($prev[$u['ws']] ?? 0) + $u['amount'];
        }
        $names = $ctx->workspaces();
        $out = [];
        foreach ($prev as $ws => $before) {
            if (!isset($names[$ws]) || $before < (float)$p['minimo_anterior'] || $before <= 0) continue;
            $now = $cur[$ws] ?? 0.0;
            $drop = ($before - $now) * 100 / $before;
            if ($drop < (float)$p['pct_queda']) continue;
            $out[] = $this->finding(
                $ws,
                'Queda de faturamento',
                sprintf('Upsell caiu %s: %s nos últimos 7 dias, contra %s na semana anterior.', self::fmtPct(round($drop, 1)), self::fmtBrl($now), self::fmtBrl($before)),
                'Ver cliente',
                '/hub/v2/cliente.html?id=' . $ws
            );
        }
        return $out;
    }
}
