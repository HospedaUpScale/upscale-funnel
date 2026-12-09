<?php

namespace App\Metrics;

use App\Billing\SalesLedger;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Leitura das métricas já somadas (metrics_daily / metrics_hourly). API estável para as
 * outras frentes: nunca varre pedidos, só lê o que o Aggregator gravou.
 *
 *   Metrics::series($pdo, $wsId, '2026-12-01', '2026-12-09')   → um item por dia (zerados inclusos)
 *   Metrics::portfolio($pdo, [4, 7] | null, $from, $to)          → totais, por cliente e por dia
 *   Metrics::hourly($pdo, [4, 7] | null, '2026-12-09')          → 24 horas do dia
 *   Metrics::lastRun($pdo)                                      → última execução do cron
 *
 * Campos de cada linha: raffle_sales, raffle_revenue, offer_views, pix_generated, pix_paid,
 * pages_revenue, agency_revenue, accept_rate (% compradores da rifa que compraram nas páginas)
 * e pix_rate (% dos Pix gerados que foram pagos).
 */
class Metrics
{
    public const FIELDS = ['raffle_sales', 'raffle_revenue', 'offer_views', 'pix_generated', 'pix_paid', 'pages_revenue', 'agency_revenue'];

    public static function empty(): array
    {
        return array_fill_keys(self::FIELDS, 0) + ['accept_rate' => 0.0, 'pix_rate' => 0.0];
    }

    /** Série diária de um cliente (todos os dias do intervalo, inclusive os zerados). */
    public static function series(PDO $pdo, int $wsId, string $from, string $to): array
    {
        return self::portfolio($pdo, [$wsId], $from, $to)['daily'];
    }

    /**
     * Carteira: soma dos clientes pedidos (null = todos).
     * @return array{totals: array, by_workspace: array<int,array>, daily: array<int,array>}
     */
    public static function portfolio(PDO $pdo, ?array $wsIds, string $from, string $to): array
    {
        [$from, $to] = self::range($from, $to);
        $days = [];
        foreach (SalesLedger::dayRange($from, $to) as $d) $days[$d] = ['day' => $d] + self::empty();
        $byWs = [];
        $totals = self::empty();
        foreach (self::rows($pdo, 'metrics_daily', $wsIds, $from, $to) as $r) {
            $ws = (int)$r['workspace_id'];
            $day = substr((string)$r['day'], 0, 10);
            $byWs[$ws] = $byWs[$ws] ?? self::empty();
            foreach (self::FIELDS as $f) {
                $v = self::num($f, $r[$f]);
                $byWs[$ws][$f] += $v;
                $totals[$f] += $v;
                if (isset($days[$day])) $days[$day][$f] += $v;
            }
        }
        foreach ($byWs as &$w) $w = self::finish($w);
        unset($w);
        foreach ($days as &$d) $d = self::finish($d);
        unset($d);
        return ['totals' => self::finish($totals), 'by_workspace' => $byWs, 'daily' => array_values($days)];
    }

    /**
     * Linhas diárias por cliente, como foram gravadas (só dias com movimento):
     * [ws => ['YYYY-MM-DD' => linha]]. Use sum() para somar um trecho.
     */
    public static function dailyByWorkspace(PDO $pdo, ?array $wsIds, string $from, string $to): array
    {
        [$from, $to] = self::range($from, $to);
        $out = [];
        foreach (self::rows($pdo, 'metrics_daily', $wsIds, $from, $to) as $r) {
            $row = self::empty();
            foreach (self::FIELDS as $f) $row[$f] = self::num($f, $r[$f]);
            $out[(int)$r['workspace_id']][substr((string)$r['day'], 0, 10)] = self::finish($row);
        }
        return $out;
    }

    /** Soma os dias [from, to] de um mapa ['YYYY-MM-DD' => linha] (de dailyByWorkspace). */
    public static function sum(array $days, string $from, string $to): array
    {
        $s = self::empty();
        foreach ($days as $day => $r) {
            if ($day < $from || $day > $to) continue;
            foreach (self::FIELDS as $f) $s[$f] += $r[$f];
        }
        return self::finish($s);
    }

    /**
     * As 24 horas de um dia somadas (null = todos os clientes). Com $byWorkspace = true
     * devolve também [ws => [hora => linha]].
     */
    public static function hourly(PDO $pdo, ?array $wsIds, string $day, bool $byWorkspace = false): array
    {
        $day = SalesLedger::cleanDate($day);
        $hours = [];
        for ($h = 0; $h < 24; $h++) $hours[$h] = ['hour' => $h] + self::empty();
        $per = [];
        foreach (self::rows($pdo, 'metrics_hourly', $wsIds, $day, $day) as $r) {
            $h = (int)$r['hour'];
            if ($h < 0 || $h > 23) continue;
            $ws = (int)$r['workspace_id'];
            foreach (self::FIELDS as $f) {
                $v = self::num($f, $r[$f]);
                $hours[$h][$f] += $v;
                if ($byWorkspace) {
                    $per[$ws][$h] = $per[$ws][$h] ?? (['hour' => $h] + self::empty());
                    $per[$ws][$h][$f] += $v;
                }
            }
        }
        foreach ($hours as &$x) $x = self::finish($x);
        unset($x);
        $out = ['day' => $day, 'hours' => array_values($hours)];
        if ($byWorkspace) $out['by_workspace'] = $per;
        return $out;
    }

    /** Soma de várias horas de vários dias por cliente: [ws => linha]. Para "até esta hora". */
    public static function hoursUntil(PDO $pdo, ?array $wsIds, string $from, string $to, int $untilHour): array
    {
        [$from, $to] = self::range($from, $to);
        $out = [];
        foreach (self::rows($pdo, 'metrics_hourly', $wsIds, $from, $to) as $r) {
            if ((int)$r['hour'] > $untilHour) continue;
            $ws = (int)$r['workspace_id'];
            $out[$ws] = $out[$ws] ?? self::empty();
            foreach (self::FIELDS as $f) $out[$ws][$f] += self::num($f, $r[$f]);
        }
        foreach ($out as &$w) $w = self::finish($w);
        return $out;
    }

    /** Última execução do agregador (ou null se nunca rodou / sem a migração 0045). */
    public static function lastRun(PDO $pdo): ?array
    {
        try {
            $last = $pdo->query('SELECT * FROM metrics_runs WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if (!$last) return null;
            $ok = $pdo->query('SELECT finished_at, last_raffle_at, last_page_sale_at FROM metrics_runs WHERE finished_at IS NOT NULL AND error IS NULL ORDER BY id DESC LIMIT 1')
                ->fetch(PDO::FETCH_ASSOC) ?: [];
            $errors24h = 0;
            $since = (new DateTimeImmutable('-1 day', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $st = $pdo->prepare('SELECT COUNT(*) FROM metrics_runs WHERE error IS NOT NULL AND started_at >= ?');
            $st->execute([$since]);
            $errors24h = (int)$st->fetchColumn();
            return [
                'finished_at'       => $last['finished_at'],
                'ok_at'             => $ok['finished_at'] ?? null,
                'mode'              => $last['mode'],
                'duration_ms'       => (int)$last['duration_ms'],
                'error'             => $last['error'],
                'errors_24h'        => $errors24h,
                'last_raffle_at'    => $ok['last_raffle_at'] ?? null,
                'last_page_sale_at' => $ok['last_page_sale_at'] ?? null,
            ];
        } catch (\PDOException $e) {
            return null;
        }
    }

    /** Taxas derivadas e arredondamento. */
    public static function finish(array $r): array
    {
        foreach (['raffle_revenue', 'pages_revenue', 'agency_revenue'] as $f) $r[$f] = round((float)$r[$f], 2);
        foreach (['raffle_sales', 'offer_views', 'pix_generated', 'pix_paid'] as $f) $r[$f] = (int)$r[$f];
        $r['accept_rate'] = SalesLedger::pct((float)$r['pix_paid'], (float)$r['raffle_sales']);
        $r['pix_rate'] = $r['pix_generated'] > 0 ? min(100.0, SalesLedger::pct((float)$r['pix_paid'], (float)$r['pix_generated'])) : 0.0;
        return $r;
    }

    private static function rows(PDO $pdo, string $table, ?array $wsIds, string $from, string $to): array
    {
        $sql = "SELECT * FROM {$table} WHERE day >= ? AND day <= ?";
        $args = [$from, $to];
        if ($wsIds !== null) {
            $wsIds = array_values(array_unique(array_map('intval', $wsIds)));
            if (!$wsIds) return [];
            $sql .= ' AND workspace_id IN (' . implode(',', array_fill(0, count($wsIds), '?')) . ')';
            $args = array_merge($args, $wsIds);
        }
        try {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return []; // sem a migração 0045
        }
    }

    private static function num(string $field, $v): float|int
    {
        return in_array($field, ['raffle_revenue', 'pages_revenue', 'agency_revenue'], true) ? (float)$v : (int)$v;
    }

    private static function range(string $from, string $to): array
    {
        $from = SalesLedger::cleanDate($from);
        $to = SalesLedger::cleanDate($to);
        return $from > $to ? [$to, $from] : [$from, $to];
    }
}
