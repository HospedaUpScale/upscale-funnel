<?php

namespace App\Billing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Livro de vendas: junta as vendas da rifa (webhook → order_access_tokens) e as
 * vendas das nossas páginas (upsell, downsell, live → orders pagas), já no dia de
 * Brasília. Pix simulado (botão de teste ou confirmação manual) fica fora por padrão.
 */
class SalesLedger
{
    public const TZ = 'America/Sao_Paulo';
    /** Origem da liquidação que indica Pix simulado (ver PaymentSettlement). */
    public const TEST_SOURCES = ['pix_test', 'manual_test'];

    /**
     * @param int[]|null $workspaceIds null = todos os workspaces
     * @return array{raffle: array<int,array>, upsell: array<int,array>, offers: array<int,array>}
     */
    public static function load(PDO $pdo, ?array $workspaceIds, string $from, string $to, bool $includeTest = false): array
    {
        [$startUtc, $endUtc] = self::utcBounds($from, $to);
        $wsSql = '';
        $wsArgs = [];
        if ($workspaceIds !== null) {
            $workspaceIds = array_values(array_unique(array_map('intval', $workspaceIds)));
            if (!$workspaceIds) return ['raffle' => [], 'upsell' => [], 'offers' => []];
            $wsSql = ' AND workspace_id IN (' . implode(',', array_fill(0, count($workspaceIds), '?')) . ')';
            $wsArgs = $workspaceIds;
        }

        // 1. Vendas da rifa (uma por pedido da rifa).
        $raffle = [];
        $seen = [];
        try {
            $st = $pdo->prepare('SELECT workspace_id, external_order_id, base_amount, created_at FROM order_access_tokens
                WHERE is_paid = 1 AND created_at >= ? AND created_at < ?' . $wsSql . ' ORDER BY id ASC');
            $st->execute(array_merge([$startUtc, $endUtc], $wsArgs));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $key = $r['workspace_id'] . '|' . ($r['external_order_id'] ?? '');
                if (($r['external_order_id'] ?? '') !== '' && isset($seen[$key])) continue;
                $seen[$key] = true;
                $raffle[] = [
                    'ws'     => (int)$r['workspace_id'],
                    'amount' => round((float)$r['base_amount'], 2),
                    'day'    => self::localDay((string)$r['created_at']),
                ];
            }
        } catch (\PDOException $e) {
        }

        // 2. Vendas das páginas (upsell, downsell, live).
        $upsell = [];
        $st = $pdo->prepare("SELECT id, workspace_id, offer_id, upsell_amount, total_amount, paid_at, created_at FROM orders
            WHERE status = 'paid' AND COALESCE(paid_at, created_at) >= ? AND COALESCE(paid_at, created_at) < ?" . $wsSql . ' ORDER BY id ASC');
        $st->execute(array_merge([$startUtc, $endUtc], $wsArgs));
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        $testIds = self::testOrderIds($pdo, array_map(fn($o) => (int)$o['id'], $orders));
        $offerIds = [];
        foreach ($orders as $o) {
            $isTest = isset($testIds[(int)$o['id']]);
            if ($isTest && !$includeTest) continue;
            $amount = (float)$o['upsell_amount'] > 0 ? (float)$o['upsell_amount'] : (float)$o['total_amount'];
            $offerId = $o['offer_id'] !== null ? (int)$o['offer_id'] : 0;
            $offerIds[$offerId] = true;
            $upsell[] = [
                'id'       => (int)$o['id'],
                'ws'       => (int)$o['workspace_id'],
                'offer_id' => $offerId,
                'amount'   => round($amount, 2),
                'day'      => self::localDay((string)($o['paid_at'] ?: $o['created_at'])),
                'test'     => $isTest,
            ];
        }

        return ['raffle' => $raffle, 'upsell' => $upsell, 'offers' => self::offers($pdo, array_keys($offerIds))];
    }

    /** Pedidos pagos por Pix simulado. */
    public static function testOrderIds(PDO $pdo, array $orderIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_filter($orderIds)), 400) as $chunk) {
            $st = $pdo->prepare("SELECT order_id, metadata FROM conversion_events WHERE event_name = 'pix_paid' AND order_id IN ("
                . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta = json_decode((string)$r['metadata'], true);
                if (is_array($meta) && in_array($meta['source'] ?? '', self::TEST_SOURCES, true)) {
                    $out[(int)$r['order_id']] = true;
                }
            }
        }
        return $out;
    }

    private static function offers(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        $out = [0 => ['id' => 0, 'title' => 'Oferta removida', 'role' => 'upsell', 'campaign_id' => null]];
        if (!$ids) return $out;
        $st = $pdo->prepare('SELECT * FROM upsell_offers WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $out[(int)$o['id']] = [
                'id'          => (int)$o['id'],
                'title'       => (string)($o['title'] ?: ('Oferta #' . $o['id'])),
                'role'        => (string)($o['offer_role'] ?? 'upsell'),
                'campaign_id' => isset($o['campaign_id']) && $o['campaign_id'] !== null ? (int)$o['campaign_id'] : null,
            ];
        }
        return $out;
    }

    /** Totais por workspace: rifa, páginas, quantidade e % das páginas no total. */
    public static function byWorkspace(array $ledger): array
    {
        $out = [];
        foreach ($ledger['raffle'] as $r) {
            $w = &$out[$r['ws']];
            $w = ($w ?? []) + ['raffle' => 0.0, 'raffle_count' => 0, 'upsell' => 0.0, 'upsell_count' => 0];
            $w['raffle'] += $r['amount'];
            $w['raffle_count']++;
            unset($w);
        }
        foreach ($ledger['upsell'] as $u) {
            $w = &$out[$u['ws']];
            $w = ($w ?? []) + ['raffle' => 0.0, 'raffle_count' => 0, 'upsell' => 0.0, 'upsell_count' => 0];
            $w['upsell'] += $u['amount'];
            $w['upsell_count']++;
            unset($w);
        }
        foreach ($out as &$w) {
            $w['raffle'] = round($w['raffle'], 2);
            $w['upsell'] = round($w['upsell'], 2);
            $w['total'] = round($w['raffle'] + $w['upsell'], 2);
            $w['upsell_share'] = self::pct($w['upsell'], $w['total']);
        }
        return $out;
    }

    /**
     * Série diária (todos os dias do intervalo, inclusive os zerados) com rifa,
     * páginas, total, % das páginas no dia e o valor de cada página.
     */
    public static function daily(array $ledger, string $from, string $to): array
    {
        $days = [];
        foreach (self::dayRange($from, $to) as $d) {
            $days[$d] = ['day' => $d, 'raffle' => 0.0, 'upsell' => 0.0, 'upsell_count' => 0, 'pages' => []];
        }
        foreach ($ledger['raffle'] as $r) {
            if (isset($days[$r['day']])) $days[$r['day']]['raffle'] += $r['amount'];
        }
        foreach ($ledger['upsell'] as $u) {
            if (!isset($days[$u['day']])) continue;
            $days[$u['day']]['upsell'] += $u['amount'];
            $days[$u['day']]['upsell_count']++;
            $days[$u['day']]['pages'][$u['offer_id']] = round(($days[$u['day']]['pages'][$u['offer_id']] ?? 0) + $u['amount'], 2);
        }
        foreach ($days as &$d) {
            $d['raffle'] = round($d['raffle'], 2);
            $d['upsell'] = round($d['upsell'], 2);
            $d['total'] = round($d['raffle'] + $d['upsell'], 2);
            $d['upsell_share'] = self::pct($d['upsell'], $d['total']);
        }
        return array_values($days);
    }

    /** Uma linha por página: quanto vendeu, quantas vendas e a % no total (rifa + páginas). */
    public static function byPage(array $ledger): array
    {
        $raffleTotal = array_sum(array_column($ledger['raffle'], 'amount'));
        $upsellTotal = array_sum(array_column($ledger['upsell'], 'amount'));
        $pages = [];
        foreach ($ledger['upsell'] as $u) {
            $id = $u['offer_id'];
            if (!isset($pages[$id])) {
                $info = $ledger['offers'][$id] ?? $ledger['offers'][0];
                $pages[$id] = ['offer_id' => $id, 'title' => $info['title'], 'role' => $info['role'], 'workspace_id' => $u['ws'], 'revenue' => 0.0, 'sales' => 0];
            }
            $pages[$id]['revenue'] += $u['amount'];
            $pages[$id]['sales']++;
        }
        foreach ($pages as &$p) {
            $p['revenue'] = round($p['revenue'], 2);
            $p['ticket'] = $p['sales'] ? round($p['revenue'] / $p['sales'], 2) : 0;
            $p['share_of_pages'] = self::pct($p['revenue'], $upsellTotal);
            $p['share_of_total'] = self::pct($p['revenue'], $raffleTotal + $upsellTotal);
        }
        unset($p);
        usort($pages, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
        return $pages;
    }

    public static function pct(float $part, float $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    /** Intervalo em Brasília → limites em UTC (como o banco grava). */
    public static function utcBounds(string $from, string $to): array
    {
        $tz = new DateTimeZone(self::TZ);
        $utc = new DateTimeZone('UTC');
        $start = (new DateTimeImmutable(self::cleanDate($from) . ' 00:00:00', $tz))->setTimezone($utc);
        $end = (new DateTimeImmutable(self::cleanDate($to) . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc);
        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /** Horário gravado em UTC → dia em Brasília. */
    public static function localDay(string $utc): string
    {
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TZ))->format('Y-m-d');
        } catch (\Exception $e) {
            return substr($utc, 0, 10);
        }
    }

    public static function dayRange(string $from, string $to): array
    {
        $out = [];
        $d = new DateTimeImmutable(self::cleanDate($from));
        $end = new DateTimeImmutable(self::cleanDate($to));
        for ($i = 0; $d <= $end && $i < 400; $i++, $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }
        return $out;
    }

    public static function cleanDate(string $d): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('Y-m-d');
    }

    /** Lê from/to da requisição (padrão: últimos 7 dias, hoje incluso). Máximo de 366 dias. */
    public static function rangeFromRequest(?string $from, ?string $to, int $defaultDays = 7): array
    {
        $today = new DateTimeImmutable('now', new DateTimeZone(self::TZ));
        $to = $to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : $today->format('Y-m-d');
        $from = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : (new DateTimeImmutable($to))->modify('-' . ($defaultDays - 1) . ' days')->format('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 366) {
            $from = (new DateTimeImmutable($to))->modify('-366 days')->format('Y-m-d');
        }
        return [$from, $to];
    }

    /** Período anterior de mesmo tamanho (para a seta de tendência). */
    public static function previousRange(string $from, string $to): array
    {
        $days = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        $prevTo = (new DateTimeImmutable($from))->modify('-1 day');
        return [$prevTo->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), $prevTo->format('Y-m-d')];
    }
}
