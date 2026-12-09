<?php

namespace App\Crm;

/**
 * Saúde do cliente, de 0 a 100. Cálculo puro (sem banco): recebe os números e devolve a nota.
 *
 * Fórmula (pesos somam 100):
 *
 *   1. Vendas vs média do próprio cliente — 40%
 *      r = vendas dos últimos 7 dias ÷ média semanal das 3 semanas anteriores (dias 8 a 28).
 *      nota = (r − 0,3) ÷ 0,8, limitada entre 0 e 1.
 *        r ≤ 0,3 (caiu 70% ou mais) → 0;  r = 1 (igual à média) → 87,5;  r ≥ 1,1 → 100.
 *      Sem média (cliente novo): vendeu nos 7 dias → 100; não vendeu → 50 (neutro, sem histórico).
 *
 *   2. Pix pago ÷ Pix gerado nos últimos 7 dias — 30%
 *      nota = taxa ÷ 50%, limitada a 1 (pagar metade dos Pix gerados já é nota cheia).
 *      Nenhum Pix gerado → sem dado (o peso vai para os outros itens).
 *
 *   3. Alertas e erros abertos — 20%
 *      nota = 100 − 25 por alerta crítico − 10 por qualquer outro aberto, mínimo 0.
 *      Se as tabelas de alertas/erros não existirem (frentes 5 e 6), o item some e o peso
 *      é redistribuído proporcionalmente entre os outros.
 *
 *   4. Dias sem contato — 10%
 *      até 3 dias → 100; 14 dias ou mais → 0; linear no meio. Nunca contatado → 0.
 *
 * Itens sem dado (null) saem da conta e a nota final é a média ponderada dos que sobraram.
 */
class HealthScore
{
    public const WEIGHTS = ['sales' => 40, 'pix' => 30, 'alerts' => 20, 'contact' => 10];

    public const CRITICAL_BELOW = 40;
    public const HEALTHY_FROM = 70;

    /**
     * @param array{
     *   sales_7d?: float, sales_prev_weekly_avg?: float,
     *   pix_generated_7d?: int, pix_paid_7d?: int,
     *   alerts_available?: bool, alerts_open?: int, alerts_critical?: int,
     *   days_since_contact?: int|float|null
     * } $in
     * @return array{score:int, level:string, label:string, parts:array<string,?int>, weights:array<string,float>}
     */
    public static function compute(array $in): array
    {
        $parts = [
            'sales'   => self::salesPart((float)($in['sales_7d'] ?? 0), (float)($in['sales_prev_weekly_avg'] ?? 0)),
            'pix'     => self::pixPart((int)($in['pix_generated_7d'] ?? 0), (int)($in['pix_paid_7d'] ?? 0)),
            'alerts'  => !empty($in['alerts_available']) ? self::alertsPart((int)($in['alerts_open'] ?? 0), (int)($in['alerts_critical'] ?? 0)) : null,
            'contact' => self::contactPart(array_key_exists('days_since_contact', $in) ? $in['days_since_contact'] : null),
        ];

        // Redistribui o peso dos itens sem dado entre os que têm.
        $active = array_filter($parts, fn($p) => $p !== null);
        $totalWeight = 0;
        foreach ($active as $k => $_) $totalWeight += self::WEIGHTS[$k];
        $weights = [];
        $score = 0.0;
        foreach (self::WEIGHTS as $k => $w) {
            $weights[$k] = isset($active[$k]) && $totalWeight > 0 ? round($w / $totalWeight * 100, 1) : 0.0;
            if (isset($active[$k]) && $totalWeight > 0) $score += $active[$k] * $w / $totalWeight;
        }
        $score = (int)round(max(0, min(100, $totalWeight > 0 ? $score : 50)));

        return ['score' => $score, 'level' => self::level($score), 'label' => self::label($score), 'parts' => $parts, 'weights' => $weights];
    }

    public static function salesPart(float $sales7d, float $prevWeeklyAvg): int
    {
        if ($prevWeeklyAvg <= 0) return $sales7d > 0 ? 100 : 50;
        $r = $sales7d / $prevWeeklyAvg;
        return (int)round(max(0, min(1, ($r - 0.3) / 0.8)) * 100);
    }

    public static function pixPart(int $generated, int $paid): ?int
    {
        if ($generated <= 0) return null;
        $rate = min(1, $paid / $generated);
        return (int)round(min(1, $rate / 0.5) * 100);
    }

    public static function alertsPart(int $open, int $critical): int
    {
        $critical = max(0, min($critical, $open));
        return max(0, 100 - 25 * $critical - 10 * ($open - $critical));
    }

    public static function contactPart(int|float|null $days): int
    {
        if ($days === null) return 0;
        if ($days <= 3) return 100;
        if ($days >= 14) return 0;
        return (int)round((14 - $days) / 11 * 100);
    }

    /** ok = saudável, att = atenção, bad = crítico (mesmas classes .st do app.css). */
    public static function level(int $score): string
    {
        return $score < self::CRITICAL_BELOW ? 'bad' : ($score < self::HEALTHY_FROM ? 'att' : 'ok');
    }

    public static function label(int $score): string
    {
        return ['bad' => 'Crítico', 'att' => 'Atenção', 'ok' => 'Saudável'][self::level($score)];
    }

    /** Variação % das vendas de 7 dias contra a média semanal anterior (null = sem média). */
    public static function deltaPct(float $sales7d, float $prevWeeklyAvg): ?float
    {
        if ($prevWeeklyAvg <= 0) return null;
        return round(($sales7d - $prevWeeklyAvg) / $prevWeeklyAvg * 100, 1);
    }
}
