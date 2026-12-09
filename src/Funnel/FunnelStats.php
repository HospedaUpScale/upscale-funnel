<?php

namespace App\Funnel;

use App\Billing\SalesLedger;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Números do funil por passo e por transição, das mesmas fontes do painel atual:
 *  - vistos      = eventos 'view' da página da oferta (conversion_events, gravados por api/track.php)
 *  - Pix gerados = eventos 'pix_generated' da oferta
 *  - aceitos e faturamento = pedidos pagos da oferta (SalesLedger, sem Pix de teste)
 *  - entrada     = compras aprovadas da rifa desta campanha (order_access_tokens.raffle_campaign_ref)
 */
final class FunnelStats
{
    public const PERIODS = ['hoje' => 1, '7d' => 7, '30d' => 30];
    /** Mínimo de vistos em cada lado do teste A/B para apontar uma vencedora com segurança. */
    public const AB_MIN_VIEWS = 30;

    /** [from, to] em dias de Brasília. */
    public static function range(string $period, ?DateTimeImmutable $today = null): array
    {
        $days = self::PERIODS[$period] ?? 7;
        $today = $today ?? new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ));
        return [$today->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), $today->format('Y-m-d')];
    }

    /** @return array<int, array{views:int, pix:int, accepts:int, revenue:float}> */
    public static function offerStats(PDO $pdo, int $workspaceId, array $offerIds, string $from, string $to): array
    {
        $offerIds = array_values(array_unique(array_filter(array_map('intval', $offerIds))));
        $out = [];
        foreach ($offerIds as $id) $out[$id] = ['views' => 0, 'pix' => 0, 'accepts' => 0, 'revenue' => 0.0];
        if (!$offerIds) return $out;
        [$start, $end] = SalesLedger::utcBounds($from, $to);
        try {
            $in = implode(',', array_fill(0, count($offerIds), '?'));
            $st = $pdo->prepare("SELECT offer_id, event_name, COUNT(*) AS n FROM conversion_events
                WHERE workspace_id = ? AND event_name IN ('view', 'pix_generated') AND offer_id IN ($in) AND created_at >= ? AND created_at < ?
                GROUP BY offer_id, event_name");
            $st->execute(array_merge([$workspaceId], $offerIds, [$start, $end]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $id = (int)$r['offer_id'];
                if (!isset($out[$id])) continue;
                $out[$id][$r['event_name'] === 'view' ? 'views' : 'pix'] += (int)$r['n'];
            }
        } catch (\PDOException $e) {
            // banco sem a migração 0027 (eventos sem offer_id): fica só com as vendas
        }
        $ledger = SalesLedger::load($pdo, [$workspaceId], $from, $to);
        foreach ($ledger['upsell'] as $u) {
            if (!isset($out[$u['offer_id']])) continue;
            $out[$u['offer_id']]['accepts']++;
            $out[$u['offer_id']]['revenue'] += $u['amount'];
        }
        foreach ($out as &$o) $o['revenue'] = round($o['revenue'], 2);
        return $out;
    }

    /** Compras aprovadas da rifa desta campanha no período, ou null se não dá para saber. */
    public static function entryCount(PDO $pdo, int $workspaceId, array $campaign, string $from, string $to): ?int
    {
        [$start, $end] = SalesLedger::utcBounds($from, $to);
        $refs = array_values(array_unique(array_filter([(string)($campaign['external_campaign_id'] ?? ''), (string)$campaign['id']], fn($v) => $v !== '')));
        try {
            $in = implode(',', array_fill(0, count($refs), '?'));
            $st = $pdo->prepare("SELECT COUNT(DISTINCT COALESCE(NULLIF(external_order_id, ''), token)) FROM order_access_tokens
                WHERE workspace_id = ? AND is_paid = 1 AND raffle_campaign_ref IN ($in) AND created_at >= ? AND created_at < ?");
            $st->execute(array_merge([$workspaceId], $refs, [$start, $end]));
            $n = (int)$st->fetchColumn();
            return $n > 0 ? $n : null;
        } catch (\PDOException $e) {
            return null; // banco sem a migração 0031
        }
    }

    public static function rate(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /**
     * Colunas do canvas e transições entre elas.
     * $columns: um item por passo, com 'views' e 'accepts' do upsell (somando as variantes) e 'down'
     * (views/accepts do downsell) ou null. $entry: compras aprovadas (null = desconhecido).
     *
     * Devolve:
     *  - edges: entrada→passo 1, passo k→passo k+1 e último→fim, com from/to (views), passed (% que chegou),
     *           left (quantos saíram) e leak (true no maior vazamento)
     *  - down:  por passo, quantos recusaram o upsell, quantos viram o downsell e a % (recusou → downsell)
     *  - leak:  índice da aresta com mais gente saindo (null se ninguém sai)
     */
    public static function transitions(array $columns, ?int $entry): array
    {
        $edges = [];
        $n = count($columns);
        $prev = $entry;
        for ($k = 0; $k <= $n; $k++) {
            $to = $k < $n ? (int)$columns[$k]['views'] : null;
            $edge = ['from' => $k === 0 ? 'entry' : $k - 1, 'to' => $k < $n ? $k : 'end', 'from_count' => $prev, 'to_count' => $to,
                'passed' => null, 'left' => null, 'leak' => false];
            if ($prev !== null && $to !== null) {
                $edge['passed'] = self::rate(min($to, $prev), $prev);
                $edge['left'] = max(0, $prev - $to);
            }
            $edges[] = $edge;
            if ($k < $n) $prev = (int)$columns[$k]['views'];
        }
        // Maior vazamento: entre a entrada e o último passo (chegar ao fim não é sair).
        $leak = null;
        foreach ($edges as $i => $e) {
            if ($e['to'] === 'end' || !$e['left']) continue;
            if ($leak === null || $e['left'] > $edges[$leak]['left']) $leak = $i;
        }
        if ($leak !== null) $edges[$leak]['leak'] = true;

        $down = [];
        foreach ($columns as $k => $c) {
            if (empty($c['down'])) { $down[$k] = null; continue; }
            $declined = max(0, (int)$c['views'] - (int)$c['accepts']);
            $seen = (int)$c['down']['views'];
            $down[$k] = ['declined' => $declined, 'views' => $seen, 'passed' => self::rate(min($seen, $declined), $declined)];
        }
        return ['edges' => $edges, 'down' => $down, 'leak' => $leak];
    }

    /**
     * Vencedora do teste A/B pela taxa de aceite.
     * @param array{offer_id:int, views:int, accepts:int} $a
     * @param array{offer_id:int, views:int, accepts:int} $b
     * @return array{winner:?int, rate_a:?float, rate_b:?float, confident:bool, message:string}
     */
    public static function abWinner(array $a, array $b, int $minViews = self::AB_MIN_VIEWS): array
    {
        $ra = self::rate($a['accepts'], $a['views']);
        $rb = self::rate($b['accepts'], $b['views']);
        $out = ['winner' => null, 'rate_a' => $ra, 'rate_b' => $rb, 'confident' => false, 'message' => ''];
        if ($a['views'] === 0 && $b['views'] === 0) { $out['message'] = 'Ainda sem visitas no período.'; return $out; }
        $pa = $a['views'] > 0 ? $a['accepts'] / $a['views'] : 0.0;
        $pb = $b['views'] > 0 ? $b['accepts'] / $b['views'] : 0.0;
        if (abs($pa - $pb) < 1e-9) { $out['message'] = 'Empate até agora.'; return $out; }
        $out['winner'] = $pa > $pb ? (int)$a['offer_id'] : (int)$b['offer_id'];
        $out['confident'] = $a['views'] >= $minViews && $b['views'] >= $minViews;
        $out['message'] = $out['confident'] ? 'Vencedora pela taxa de aceite.' : 'Na frente por enquanto. Espere pelo menos ' . $minViews . ' visitas em cada oferta.';
        return $out;
    }

    /**
     * Selo de saúde por oferta: checagem de aparelhos (device_checks, frente 7) e erros abertos
     * (error_groups + error_events, frente 6). Tabela que ainda não existe é ignorada (selo some).
     * @return array<int, array{devices:?string, errors:?int}> devices = ok | att | bad
     */
    public static function health(PDO $pdo, int $workspaceId, array $offerIds): array
    {
        $offerIds = array_values(array_unique(array_filter(array_map('intval', $offerIds))));
        $out = [];
        foreach ($offerIds as $id) $out[$id] = ['devices' => null, 'errors' => null];
        if (!$offerIds) return $out;
        // Última rodada da checagem de aparelhos do Estúdio (pior aparelho da rodada vale).
        try {
            if (class_exists(\App\Studio\DeviceChecks::class)) {
                foreach ((new \App\Studio\DeviceChecks($pdo))->summaries($workspaceId) as $oid => $sum) {
                    if (!isset($out[(int)$oid])) continue;
                    $st = (string)($sum['status'] ?? 'ok');
                    $out[(int)$oid]['devices'] = in_array($st, ['ok', 'att', 'bad'], true) ? $st : 'ok';
                }
            }
        } catch (\Throwable $e) {
        }
        // Grupos de erro ainda abertos (novo ou investigando) com ocorrência nesta oferta.
        $in = implode(',', array_fill(0, count($offerIds), '?'));
        try {
            $st = $pdo->prepare("SELECT e.offer_id, COUNT(DISTINCT g.id) AS n FROM error_groups g JOIN error_events e ON e.group_id = g.id
                WHERE g.workspace_id = ? AND g.status IN ('novo', 'investigando') AND e.offer_id IN ($in) GROUP BY e.offer_id");
            $st->execute(array_merge([$workspaceId], $offerIds));
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($out as &$o) $o['errors'] = 0;
            unset($o);
            foreach ($rows as $r) $out[(int)$r['offer_id']]['errors'] = (int)$r['n'];
        } catch (\PDOException $e) {
        }
        return $out;
    }
}
