<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use App\Billing\SalesLedger;

/**
 * Aceite muito abaixo da carteira: taxa de aceite (upsells pagos ÷ vendas aprovadas da rifa)
 * X% abaixo da mediana da carteira em cada um dos últimos N dias fechados (horário de Brasília).
 * Dia com poucas vendas da rifa não entra na conta (taxa instável). Pix de teste fica de fora.
 * Lê do livro de vendas (SalesLedger), o mesmo usado na fatura.
 */
class AcceptanceBelowPortfolioRule extends Rule
{
    public function key(): string { return 'aceite_baixo'; }
    public function name(): string { return 'Aceite muito abaixo da carteira'; }
    public function description(): string { return 'Taxa de aceite X% abaixo da mediana da carteira por N dias seguidos.'; }
    public function defaultSeverity(): string { return 'atencao'; }

    public function paramSpec(): array
    {
        return [
            'pct_abaixo'      => ['label' => 'Abaixo da mediana em', 'default' => 40, 'min' => 5, 'max' => 95, 'unit' => '%'],
            'dias'            => ['label' => 'Por', 'default' => 3, 'min' => 1, 'max' => 14, 'unit' => 'dias'],
            'vendas_rifa_min' => ['label' => 'Contar o dia só com pelo menos', 'default' => 20, 'min' => 1, 'max' => 10000, 'unit' => 'vendas da rifa'],
        ];
    }

    public function requiredTables(): array
    {
        return ['order_access_tokens'];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $n = (int)$p['dias'];
        $today = $ctx->localToday();
        $from = $today->modify('-' . $n . ' days')->format('Y-m-d');
        $to = $today->modify('-1 day')->format('Y-m-d');
        $days = [];
        for ($i = $n; $i >= 1; $i--) $days[] = $today->modify("-$i days")->format('Y-m-d');

        $ledger = SalesLedger::load($ctx->pdo, null, $from, $to);
        $raffle = [];
        $ups = [];
        foreach ($ledger['raffle'] as $r) $raffle[$r['ws']][$r['day']] = ($raffle[$r['ws']][$r['day']] ?? 0) + 1;
        foreach ($ledger['upsell'] as $u) $ups[$u['ws']][$u['day']] = ($ups[$u['ws']][$u['day']] ?? 0) + 1;

        // taxa[dia][ws]
        $rate = [];
        foreach ($raffle as $ws => $byDay) {
            foreach ($byDay as $day => $cnt) {
                if ($cnt < (int)$p['vendas_rifa_min']) continue;
                $rate[$day][$ws] = ($ups[$ws][$day] ?? 0) * 100 / $cnt;
            }
        }
        $median = [];
        foreach ($days as $d) {
            if (count($rate[$d] ?? []) < 3) return []; // carteira pequena demais para comparar
            $median[$d] = self::median(array_values($rate[$d]));
        }

        $names = $ctx->workspaces();
        $cut = 1 - (float)$p['pct_abaixo'] / 100;
        $out = [];
        foreach ($names as $ws => $w) {
            $below = true;
            $mine = [];
            foreach ($days as $d) {
                if (!isset($rate[$d][$ws]) || $median[$d] <= 0 || $rate[$d][$ws] >= $median[$d] * $cut) { $below = false; break; }
                $mine[] = $rate[$d][$ws];
            }
            if (!$below) continue;
            $avg = array_sum($mine) / count($mine);
            $med = array_sum($median) / count($median);
            $out[] = $this->finding(
                $ws,
                'Aceite muito abaixo da carteira',
                sprintf('Aceite médio de %s nos últimos %d dias, contra %s da mediana da carteira.', self::fmtPct(round($avg, 1)), $n, self::fmtPct(round($med, 1))),
                'Ver cliente',
                '/hub/v2/cliente.html?id=' . $ws
            );
        }
        return $out;
    }

    public static function median(array $v): float
    {
        sort($v);
        $c = count($v);
        if ($c === 0) return 0.0;
        return $c % 2 ? (float)$v[intdiv($c, 2)] : ($v[$c / 2 - 1] + $v[$c / 2]) / 2;
    }
}
