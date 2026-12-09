<?php

namespace App\Ranking;

use App\Billing\SalesLedger;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Ranking e benchmark da carteira (frente 4 do upScale 2.0).
 *
 * Métricas por cliente:
 *  - faturamento            = vendas pagas das nossas páginas (upsell, downsell, live), em R$
 *  - aceite                 = upsells pagos ÷ vendas aprovadas da rifa × 100
 *  - receita_por_comprador  = faturamento das páginas ÷ vendas aprovadas da rifa
 *  - crescimento            = variação % do faturamento contra o período anterior de mesmo tamanho
 *
 * "Ranking justo": porte do cliente pelo faturamento total (rifa + páginas) no período,
 * dividido em tercis (pequeno / médio / grande), com a posição dentro da faixa.
 *
 * A parte de cálculo (build, median, percentile, positions, tiers, positionChange, reasons)
 * é pura e testada; load() só lê o banco e entrega os números diários por cliente.
 */
class Benchmark
{
    public const PERIODS = ['today' => 1, '7d' => 7, '30d' => 30];
    public const METRICS = [
        'faturamento'           => 'Faturamento das páginas',
        'aceite'                => 'Taxa de aceite',
        'receita_por_comprador' => 'Receita por comprador',
        'crescimento'           => 'Crescimento',
    ];
    public const TIERS = ['pequeno' => 'Pequeno', 'medio' => 'Médio', 'grande' => 'Grande'];
    public const SERIES_DAYS = 14;
    public const CACHE_TTL = 300;

    private const EMPTY = ['raffle' => 0.0, 'raffle_count' => 0, 'upsell' => 0.0, 'upsell_count' => 0, 'pix_total' => 0, 'pix_paid' => 0];

    /* ───────────────────────── Períodos ───────────────────────── */

    /**
     * Intervalos (dias de Brasília) do período atual, do anterior, do anterior ao anterior
     * (para a posição anterior em "crescimento") e da série de 14 dias.
     */
    public static function ranges(string $period, ?DateTimeImmutable $today = null, ?string $fromIn = null, ?string $toIn = null): array
    {
        $days = self::PERIODS[$period] ?? 7;
        $today = $today ?? new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ));
        $to = $today->format('Y-m-d');
        $from = $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        if ($fromIn !== null && $toIn !== null) { $from = $fromIn; $to = $toIn; $today = new DateTimeImmutable($toIn, new DateTimeZone(SalesLedger::TZ)); }
        [$pFrom, $pTo] = SalesLedger::previousRange($from, $to);
        [$ppFrom, $ppTo] = SalesLedger::previousRange($pFrom, $pTo);
        $sFrom = $today->modify('-' . (self::SERIES_DAYS - 1) . ' days')->format('Y-m-d');
        return [
            'from' => $from, 'to' => $to,
            'prev_from' => $pFrom, 'prev_to' => $pTo,
            'prev2_from' => $ppFrom, 'prev2_to' => $ppTo,
            'series_from' => $sFrom,
            'load_from' => min($ppFrom, $sFrom),
        ];
    }

    /* ───────────────────────── Leitura do banco ───────────────────────── */

    /**
     * Números diários por cliente: [ws => [dia => [raffle, raffle_count, upsell, upsell_count, pix_total, pix_paid]]].
     * Usa o mesmo livro de vendas do painel (SalesLedger: rifa única por pedido, sem Pix simulado).
     */
    public static function load(PDO $pdo, array $wsIds, string $from, string $to): array
    {
        $out = [];
        if (!$wsIds) return $out;
        $ledger = SalesLedger::load($pdo, $wsIds, $from, $to, false);
        foreach ($ledger['raffle'] as $r) {
            $d = &$out[$r['ws']][$r['day']];
            $d = ($d ?? self::EMPTY);
            $d['raffle'] += $r['amount'];
            $d['raffle_count']++;
            unset($d);
        }
        foreach ($ledger['upsell'] as $u) {
            $d = &$out[$u['ws']][$u['day']];
            $d = ($d ?? self::EMPTY);
            $d['upsell'] += $u['amount'];
            $d['upsell_count']++;
            unset($d);
        }

        // Pix gerado x Pix pago nas nossas páginas (pedidos criados no período).
        [$startUtc, $endUtc] = SalesLedger::utcBounds($from, $to);
        $ids = array_values(array_unique(array_map('intval', $wsIds)));
        $st = $pdo->prepare("SELECT id, workspace_id, status, created_at FROM orders WHERE created_at >= ? AND created_at < ? AND workspace_id IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute(array_merge([$startUtc, $endUtc], $ids));
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        $paidIds = array_map(fn($o) => (int)$o['id'], array_filter($orders, fn($o) => $o['status'] === 'paid'));
        $testIds = SalesLedger::testOrderIds($pdo, $paidIds); // Pix simulado não conta
        foreach ($orders as $o) {
            if (isset($testIds[(int)$o['id']])) continue;
            $day = SalesLedger::localDay((string)$o['created_at']);
            $d = &$out[(int)$o['workspace_id']][$day];
            $d = ($d ?? self::EMPTY);
            $d['pix_total']++;
            if ($o['status'] === 'paid') $d['pix_paid']++;
            unset($d);
        }
        return $out;
    }

    /**
     * Números diários vindos das métricas já somadas da frente 2 (src/Metrics, tabela metrics_daily),
     * no mesmo formato de load(). Devolve null se as métricas ainda não existem ou o cron nunca rodou.
     */
    public static function loadFromMetrics(PDO $pdo, array $wsIds, string $from, string $to): ?array
    {
        $cls = 'App\\Metrics\\Metrics';
        if (!class_exists($cls) || !method_exists($cls, 'dailyByWorkspace') || !method_exists($cls, 'lastRun')) return null;
        try {
            if (!$cls::lastRun($pdo)) return null;
            $out = [];
            foreach ($cls::dailyByWorkspace($pdo, $wsIds, $from, $to) as $ws => $days) {
                foreach ($days as $day => $m) {
                    $out[(int)$ws][$day] = [
                        'raffle' => (float)($m['raffle_revenue'] ?? 0), 'raffle_count' => (int)($m['raffle_sales'] ?? 0),
                        'upsell' => (float)($m['pages_revenue'] ?? 0), 'upsell_count' => (int)($m['pix_paid'] ?? 0),
                        'pix_total' => (int)($m['pix_generated'] ?? 0), 'pix_paid' => (int)($m['pix_paid'] ?? 0),
                    ];
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** load() com cache curto em storage/cache (5 min), por período e conjunto de clientes. */
    public static function loadCached(PDO $pdo, array $wsIds, string $from, string $to, ?string $cacheDir = null, ?bool &$hit = null): array
    {
        sort($wsIds);
        $cacheDir = $cacheDir ?? dirname(__DIR__, 2) . '/storage/cache';
        $file = $cacheDir . '/ranking-' . substr(sha1(implode(',', $wsIds) . "|$from|$to"), 0, 20) . '.json';
        $hit = false;
        if (is_file($file) && filemtime($file) > time() - self::CACHE_TTL) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data)) { $hit = true; return self::intKeys($data); }
        }
        $data = self::load($pdo, $wsIds, $from, $to);
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            @file_put_contents($file, json_encode($data), LOCK_EX);
        }
        return $data;
    }

    private static function intKeys(array $data): array
    {
        $out = [];
        foreach ($data as $ws => $days) $out[(int)$ws] = $days;
        return $out;
    }

    /* ───────────────────────── Cálculo (puro) ───────────────────────── */

    /** Soma os números diários de um cliente entre dois dias (inclusive). */
    public static function sum(array $days, string $from, string $to): array
    {
        $s = self::EMPTY;
        foreach ($days as $day => $d) {
            if ($day < $from || $day > $to) continue;
            foreach (self::EMPTY as $k => $_) $s[$k] += $d[$k] ?? 0;
        }
        $s['raffle'] = round($s['raffle'], 2);
        $s['upsell'] = round($s['upsell'], 2);
        $s['total'] = round($s['raffle'] + $s['upsell'], 2);
        return $s;
    }

    /** Valor da métrica (null = sem base para calcular, ex.: aceite sem venda da rifa). */
    public static function metricValue(string $metric, array $s, ?array $prev = null): ?float
    {
        switch ($metric) {
            case 'aceite':
                return $s['raffle_count'] > 0 ? round($s['upsell_count'] / $s['raffle_count'] * 100, 1) : null;
            case 'receita_por_comprador':
                return $s['raffle_count'] > 0 ? round($s['upsell'] / $s['raffle_count'], 2) : null;
            case 'crescimento':
                return self::growth((float)$s['upsell'], (float)($prev['upsell'] ?? 0));
            default:
                return round((float)$s['upsell'], 2);
        }
    }

    public static function growth(float $now, float $before): ?float
    {
        if ($before > 0) return round(($now - $before) / $before * 100, 1);
        return $now > 0 ? 100.0 : null;
    }

    public static function median(array $values): float
    {
        $v = array_values(array_map('floatval', array_filter($values, fn($x) => $x !== null)));
        $n = count($v);
        if (!$n) return 0.0;
        sort($v);
        $m = intdiv($n, 2);
        return round($n % 2 ? $v[$m] : ($v[$m - 1] + $v[$m]) / 2, 2);
    }

    /**
     * Percentil do valor dentro do grupo (0 a 100): quantos dos OUTROS clientes ficam abaixo,
     * empates contam pela metade. O primeiro isolado = 100, o último isolado = 0, sozinho = 100.
     */
    public static function percentile(float $value, array $values): float
    {
        $values = array_values(array_filter($values, fn($x) => $x !== null));
        $n = count($values);
        if ($n <= 1) return 100.0;
        $below = 0; $equal = 0;
        foreach ($values as $x) {
            if ((float)$x < $value) $below++;
            elseif ((float)$x == $value) $equal++;
        }
        $equal = max(0, $equal - 1); // tira o próprio cliente
        return round(($below + $equal / 2) / ($n - 1) * 100, 1);
    }

    /**
     * Posições (maior valor = 1). Empate divide a posição ("1, 2, 2, 4").
     * @param array<int,float|null> $values id => valor; null fica fora
     * @return array<int,int>
     */
    public static function positions(array $values): array
    {
        $values = array_filter($values, fn($x) => $x !== null);
        arsort($values);
        $out = []; $i = 0; $lastVal = null; $lastPos = 0;
        foreach ($values as $id => $v) {
            $i++;
            if ($lastVal === null || (float)$v != $lastVal) { $lastPos = $i; $lastVal = (float)$v; }
            $out[$id] = $lastPos;
        }
        return $out;
    }

    /** Variação de posição: positivo = subiu. null = não estava no ranking anterior. */
    public static function positionChange(?int $before, ?int $now): ?int
    {
        if ($before === null || $now === null) return null;
        return $before - $now;
    }

    /**
     * Faixas de porte por tercis do faturamento total: o terço de baixo é "pequeno",
     * o do meio "médio" e o de cima "grande". Valores iguais ficam na mesma faixa.
     * Com menos de 3 clientes não há como comparar: todos ficam "médio".
     * @param array<int,float> $revenue id => faturamento total
     * @return array<int,string>
     */
    public static function tiers(array $revenue): array
    {
        $n = count($revenue);
        if ($n === 0) return [];
        if ($n < 3) return array_fill_keys(array_keys($revenue), 'medio');
        asort($revenue);
        $names = array_keys(self::TIERS);
        $out = []; $i = 0; $prevVal = null; $prevTier = null;
        foreach ($revenue as $id => $v) {
            $tier = $names[min(2, intdiv($i * 3, $n))];
            if ($prevVal !== null && (float)$v == $prevVal) $tier = $prevTier;
            $out[$id] = $tier;
            $prevVal = (float)$v; $prevTier = $tier; $i++;
        }
        return $out;
    }

    /** Limites (menor e maior faturamento) de cada faixa. */
    public static function tierBounds(array $tiers, array $revenue): array
    {
        $out = [];
        foreach (self::TIERS as $k => $label) $out[$k] = ['label' => $label, 'count' => 0, 'min' => null, 'max' => null];
        foreach ($tiers as $id => $t) {
            $v = (float)($revenue[$id] ?? 0);
            $out[$t]['count']++;
            $out[$t]['min'] = $out[$t]['min'] === null ? $v : min($out[$t]['min'], $v);
            $out[$t]['max'] = $out[$t]['max'] === null ? $v : max($out[$t]['max'], $v);
        }
        return $out;
    }

    /**
     * Motivos prováveis de um cliente estar abaixo da carteira, do mais forte para o mais fraco.
     * $s = números do cliente; $med = medianas da carteira (aceite, rpc, pix_rate, raffle_count, upsell).
     */
    public static function reasons(array $s, array $med, ?float $growth = null): array
    {
        $out = [];
        $gap = fn(float $v, float $m) => $m > 0 ? round((1 - $v / $m) * 100) : 0;

        if ($s['raffle_count'] > 0) {
            $acc = $s['upsell_count'] / $s['raffle_count'] * 100;
            $g = $gap($acc, (float)($med['aceite'] ?? 0));
            if ($g >= 20) $out[] = ['w' => $g, 'text' => "aceite {$g}% abaixo da mediana"];
            $rpc = $s['upsell'] / $s['raffle_count'];
            $g = $gap($rpc, (float)($med['receita_por_comprador'] ?? 0));
            if ($g >= 20) $out[] = ['w' => $g - 5, 'text' => "receita por comprador {$g}% abaixo da mediana"];
        }
        if ($s['pix_total'] >= 5) {
            $rate = $s['pix_paid'] / $s['pix_total'] * 100;
            $g = $gap($rate, (float)($med['pix_rate'] ?? 0));
            if ($g >= 20) $out[] = ['w' => $g, 'text' => 'Pix pago baixo (' . round($rate) . '% dos Pix gerados)'];
        }
        $g = $gap((float)$s['raffle_count'], (float)($med['raffle_count'] ?? 0));
        if ($g >= 50) $out[] = ['w' => $g - 20, 'text' => 'poucas vendas da rifa no período'];
        if ($growth !== null && $growth <= -15) {
            $out[] = ['w' => (int)abs($growth), 'text' => 'vendas caíram ' . (int)abs(round($growth)) . '% contra o período anterior'];
        }
        if ($s['raffle_count'] > 0 && $s['upsell_count'] === 0) {
            $out[] = ['w' => 200, 'text' => 'nenhuma venda nas páginas no período'];
        }
        usort($out, fn($a, $b) => $b['w'] <=> $a['w']);
        $texts = array_values(array_unique(array_column($out, 'text')));
        return $texts ?: ['abaixo da mediana da carteira'];
    }

    /**
     * Monta o ranking completo.
     * @param array<int,string> $clients id => nome
     * @param array $data saída de load(): [ws => [dia => números]]
     * @param array $r saída de ranges()
     */
    public static function build(array $clients, array $data, array $r, string $metric, ?string $porte = null): array
    {
        $metric = isset(self::METRICS[$metric]) ? $metric : 'faturamento';
        $porte = isset(self::TIERS[(string)$porte]) ? $porte : null;

        $cur = $prev = $prev2 = [];
        foreach ($clients as $id => $_) {
            $days = $data[$id] ?? [];
            $cur[$id] = self::sum($days, $r['from'], $r['to']);
            $prev[$id] = self::sum($days, $r['prev_from'], $r['prev_to']);
            $prev2[$id] = self::sum($days, $r['prev2_from'], $r['prev2_to']);
        }

        // Clientes sem nenhum movimento no período nem no anterior ficam fora (não poluem a carteira).
        $active = array_filter(array_keys($clients), fn($id) => $cur[$id]['total'] > 0 || $prev[$id]['total'] > 0 || $cur[$id]['pix_total'] > 0);
        $active = array_values($active);

        $revenue = [];
        foreach ($active as $id) $revenue[$id] = $cur[$id]['total'];
        $tiers = self::tiers($revenue);

        $universe = $porte ? array_values(array_filter($active, fn($id) => $tiers[$id] === $porte)) : $active;

        $val = $pval = [];
        foreach ($universe as $id) {
            $val[$id] = self::metricValue($metric, $cur[$id], $prev[$id]);
            $pval[$id] = self::metricValue($metric, $prev[$id], $prev2[$id]);
        }
        $pos = self::positions($val);
        $ppos = self::positions($pval);

        // Posição geral (sem filtro de porte) e posição dentro da faixa (carteira toda daquela faixa).
        $allVal = [];
        foreach ($active as $id) $allVal[$id] = self::metricValue($metric, $cur[$id], $prev[$id]);
        $overall = self::positions($allVal);
        $tierPos = [];
        foreach (array_keys(self::TIERS) as $t) {
            $tv = [];
            foreach ($active as $id) if ($tiers[$id] === $t) $tv[$id] = $allVal[$id];
            $tierPos += self::positions($tv);
        }

        $ranked = array_filter($val, fn($x) => $x !== null);
        $median = self::median($ranked);

        // Medianas de apoio para os motivos.
        $aux = ['aceite' => [], 'receita_por_comprador' => [], 'pix_rate' => [], 'raffle_count' => [], 'upsell' => []];
        foreach ($universe as $id) {
            $s = $cur[$id];
            if ($s['raffle_count'] > 0) {
                $aux['aceite'][] = $s['upsell_count'] / $s['raffle_count'] * 100;
                $aux['receita_por_comprador'][] = $s['upsell'] / $s['raffle_count'];
            }
            if ($s['pix_total'] > 0) $aux['pix_rate'][] = $s['pix_paid'] / $s['pix_total'] * 100;
            $aux['raffle_count'][] = $s['raffle_count'];
            $aux['upsell'][] = $s['upsell'];
        }
        $medians = array_map([self::class, 'median'], $aux);

        $seriesDays = SalesLedger::dayRange($r['series_from'], $r['to']);
        $rows = [];
        foreach ($universe as $id) {
            $v = $val[$id];
            $s = $cur[$id];
            $series = [];
            foreach ($seriesDays as $day) {
                $d = self::sum([$day => $data[$id][$day] ?? self::EMPTY], $day, $day);
                $m = $metric === 'crescimento' ? 'faturamento' : $metric;
                $series[] = self::metricValue($m, $d) ?? 0.0;
            }
            $rows[] = [
                'workspace_id'     => $id,
                'name'             => $clients[$id],
                'value'            => $v,
                'position'         => $pos[$id] ?? null,
                'position_overall' => $overall[$id] ?? null,
                'prev_position'    => $ppos[$id] ?? null,
                'change'           => self::positionChange($ppos[$id] ?? null, $pos[$id] ?? null),
                'percentile'       => $v === null ? null : self::percentile($v, $ranked),
                'median_diff'      => $v === null ? null : round($v - $median, 2),
                'median_diff_pct'  => $v === null || $median == 0 ? null : round(($v / $median - 1) * 100, 1),
                'tier'             => $tiers[$id],
                'tier_position'    => $tierPos[$id] ?? null,
                'tier_size'        => count(array_filter($tiers, fn($t) => $t === $tiers[$id])),
                'series'           => $series,
                'stats'            => [
                    'raffle' => $s['raffle'], 'raffle_count' => $s['raffle_count'],
                    'upsell' => $s['upsell'], 'upsell_count' => $s['upsell_count'], 'total' => $s['total'],
                    'pix_total' => $s['pix_total'], 'pix_paid' => $s['pix_paid'],
                    'growth' => self::growth((float)$s['upsell'], (float)$prev[$id]['upsell']),
                ],
            ];
        }
        usort($rows, function ($a, $b) {
            $pa = $a['position'] ?? PHP_INT_MAX; $pb = $b['position'] ?? PHP_INT_MAX;
            return [$pa, $a['name']] <=> [$pb, $b['name']];
        });

        // Abaixo da carteira: quartil inferior (percentil até 25), precisa de pelo menos 4 clientes no ranking.
        $below = [];
        if (count($ranked) >= 4) {
            foreach ($rows as $row) {
                if ($row['percentile'] === null || $row['percentile'] > 25) continue;
                $reasons = self::reasons($cur[$row['workspace_id']], $medians, $row['stats']['growth']);
                $below[] = [
                    'workspace_id' => $row['workspace_id'], 'name' => $row['name'], 'value' => $row['value'],
                    'position' => $row['position'], 'percentile' => $row['percentile'], 'tier' => $row['tier'],
                    'median_diff_pct' => $row['median_diff_pct'],
                    'reason' => $reasons[0], 'reasons' => array_slice($reasons, 0, 3),
                ];
            }
            usort($below, fn($a, $b) => $a['percentile'] <=> $b['percentile']);
        }

        $vals = array_values($ranked);
        return [
            'metric'       => $metric,
            'metric_label' => self::METRICS[$metric],
            'porte'        => $porte,
            'from'         => $r['from'], 'to' => $r['to'],
            'previous'     => ['from' => $r['prev_from'], 'to' => $r['prev_to']],
            'series_days'  => $seriesDays,
            'summary'      => [
                'clients'   => count($clients),
                'active'    => count($active),
                'ranked'    => count($ranked),
                'inactive'  => count($clients) - count($active),
                'median'    => $median,
                'top'       => $vals ? max($vals) : 0,
                'p25'       => self::quantile($vals, .25),
                'p75'       => self::quantile($vals, .75),
                'below'     => count($below),
                'medians'   => array_map(fn($m) => round($m, 2), $medians),
            ],
            'tiers'        => self::tierBounds($tiers, $revenue),
            'rows'         => $rows,
            'below'        => $below,
        ];
    }

    /** Quantil por interpolação linear (0 a 1). */
    public static function quantile(array $values, float $q): float
    {
        $v = array_values(array_map('floatval', $values));
        $n = count($v);
        if (!$n) return 0.0;
        sort($v);
        $pos = ($n - 1) * $q;
        $lo = (int)floor($pos); $hi = (int)ceil($pos);
        return round($v[$lo] + ($v[$hi] - $v[$lo]) * ($pos - $lo), 2);
    }
}
