<?php

namespace App\Live;

use PDO;

/**
 * Números da live: vendido na sessão, por oferta lançada, feed de compras (nome mascarado)
 * e o relatório que aparece ao desligar o "ao vivo".
 *
 * As vendas são os pedidos das ofertas da live (upsell_offers.offer_role = 'live') da campanha.
 * Um pedido conta para um lançamento se o Pix foi gerado enquanto a oferta estava no ar
 * (com 2 min de folga para quem clicou no último segundo) e conta para a sessão se foi gerado
 * entre o início e o fim da live (com 15 min de folga para o Pix pago depois).
 *
 * orders.created_at/paid_at são horários do banco (UTC no SQLite, fuso do servidor no MySQL);
 * as tabelas da live usam segundos Unix. skew() faz a ponte sem depender do fuso.
 */
final class LiveStats
{
    public const LAUNCH_GRACE = 120;
    public const SESSION_GRACE = 900;

    private static array $skew = [];

    /** Diferença (s) entre o relógio do banco e o da sala. */
    public static function skew(PDO $pdo): int
    {
        $k = spl_object_id($pdo);
        if (!isset(self::$skew[$k])) {
            $db = (string)$pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
            $t = strtotime($db . ' UTC');
            self::$skew[$k] = $t === false ? 0 : $t - LiveRoom::now();
        }
        return self::$skew[$k];
    }

    /** Esquece a diferença calculada (testes que trocam o relógio). */
    public static function forget(): void
    {
        self::$skew = [];
    }

    public static function toDb(PDO $pdo, int $epoch): string
    {
        return gmdate('Y-m-d H:i:s', $epoch + self::skew($pdo));
    }

    public static function fromDb(PDO $pdo, ?string $value): int
    {
        if (!$value) return 0;
        $t = strtotime($value . ' UTC');
        return $t === false ? 0 : $t - self::skew($pdo);
    }

    /** "Maria Souza" → "M***a". */
    public static function mask(?string $name): string
    {
        $first = trim(explode(' ', trim((string)$name))[0] ?? '');
        if ($first === '' || mb_strtolower($first) === 'cliente') return 'Alguém';
        $first = mb_convert_case(mb_strtolower($first, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
        $len = mb_strlen($first);
        return $len <= 2 ? mb_substr($first, 0, 1) . '***' : mb_substr($first, 0, 1) . '***' . mb_substr($first, -1);
    }

    /**
     * Pedidos das ofertas da live da campanha com Pix gerado entre dois horários.
     * @return array<int, array{id:int, offer_id:int, paid:bool, amount:float, quotas:int, customer:int, name:string, created:int, paid_at:int}>
     */
    public static function orders(PDO $pdo, array $room, int $from, int $to, ?int $offerId = null): array
    {
        $sql = "SELECT o.id, o.offer_id, o.customer_id, o.status, o.total_amount, o.created_at, o.paid_at, o.quotas_requested, u.quota_count, c.name AS customer_name
                FROM orders o
                JOIN upsell_offers u ON u.id = o.offer_id AND u.offer_role = 'live'
                LEFT JOIN customers c ON c.id = o.customer_id
                WHERE o.workspace_id = ? AND u.campaign_id = ? AND o.created_at >= ? AND o.created_at <= ?";
        $args = [(int)$room['workspace_id'], (int)$room['campaign_id'], self::toDb($pdo, $from), self::toDb($pdo, $to)];
        if ($offerId) { $sql .= ' AND o.offer_id = ?'; $args[] = $offerId; }
        $st = $pdo->prepare($sql . ' ORDER BY o.created_at ASC, o.id ASC');
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $paid = $r['status'] === 'paid';
            $created = self::fromDb($pdo, $r['created_at']);
            $out[] = [
                'id' => (int)$r['id'],
                'offer_id' => (int)$r['offer_id'],
                'paid' => $paid,
                'amount' => round((float)$r['total_amount'], 2),
                'quotas' => (int)($r['quotas_requested'] ?: $r['quota_count']),
                'customer' => (int)$r['customer_id'],
                'name' => (string)($r['customer_name'] ?? ''),
                'created' => $created,
                'paid_at' => $paid ? (self::fromDb($pdo, $r['paid_at']) ?: $created) : 0,
            ];
        }
        return $out;
    }

    /** Fim usado para contar as vendas de um lançamento. */
    public static function launchEnd(array $launch, int $now): int
    {
        return $launch['ended_at'] !== null && $launch['ended_at'] !== '' ? (int)$launch['ended_at'] : min($now, (int)$launch['planned_end_at']);
    }

    /** @return array{sold_count:int, revenue:float, quotas:int, pix:int} */
    public static function launch(PDO $pdo, array $room, array $launch): array
    {
        $now = LiveRoom::now();
        $rows = self::orders($pdo, $room, (int)$launch['launched_at'], self::launchEnd($launch, $now) + self::LAUNCH_GRACE, (int)$launch['offer_id']);
        $paid = array_filter($rows, fn($r) => $r['paid']);
        return [
            'sold_count' => count($paid),
            'revenue' => round(array_sum(array_column($paid, 'amount')), 2),
            'quotas' => (int)array_sum(array_column($paid, 'quotas')),
            'pix' => count($rows),
        ];
    }

    /** Janela de vendas de uma sessão. */
    public static function sessionWindow(array $session, int $now): array
    {
        $end = $session['ended_at'] !== null && $session['ended_at'] !== '' ? (int)$session['ended_at'] + self::SESSION_GRACE : $now;
        return [(int)$session['started_at'], $end];
    }

    /** Números ao vivo da sessão (faixa do topo do painel). */
    public static function live(PDO $pdo, array $room, ?array $session, int $viewers): array
    {
        $now = LiveRoom::now();
        $base = ['viewers' => $viewers, 'peak' => $viewers, 'sold' => 0.0, 'orders' => 0, 'pix' => 0, 'buyers' => 0, 'unique' => 0,
            'conversion' => 0.0, 'per_minute' => 0.0, 'per_minute_5' => 0.0, 'minutes' => 0, 'session_id' => null, 'started_at' => null];
        if (!$session) return $base;
        [$from, $to] = self::sessionWindow($session, $now);
        $rows = self::orders($pdo, $room, $from, $to);
        $paid = array_values(array_filter($rows, fn($r) => $r['paid']));
        $sold = round(array_sum(array_column($paid, 'amount')), 2);
        $buyers = count(array_unique(array_map(fn($r) => $r['customer'] ?: -$r['id'], $paid)));
        $unique = max($viewers, LivePresence::unique($pdo, (int)$room['id'], $from, $now));
        $mins = max(1, ($now - $from) / 60);
        $recent = array_sum(array_map(fn($r) => $r['paid_at'] >= $now - 300 ? $r['amount'] : 0, $paid));
        return [
            'viewers' => $viewers,
            'peak' => max($viewers, (int)$session['peak_viewers']),
            'sold' => $sold,
            'orders' => count($paid),
            'pix' => count($rows),
            'buyers' => $buyers,
            'unique' => $unique,
            'conversion' => $unique > 0 ? round(min(100, $buyers / $unique * 100), 1) : 0.0,
            'per_minute' => round($sold / $mins, 2),
            'per_minute_5' => round($recent / min(5, $mins), 2),
            'minutes' => (int)floor(($now - $from) / 60),
            'session_id' => (int)$session['id'],
            'started_at' => (int)$session['started_at'],
        ];
    }

    /** Últimas compras pagas na sessão, com nome mascarado (feed "Acontecendo agora"). */
    public static function feed(PDO $pdo, array $room, ?array $session, int $limit = 12): array
    {
        if (!$session) return [];
        [$from, $to] = self::sessionWindow($session, LiveRoom::now());
        $paid = array_values(array_filter(self::orders($pdo, $room, $from, $to), fn($r) => $r['paid']));
        usort($paid, fn($a, $b) => $b['paid_at'] <=> $a['paid_at'] ?: $b['id'] <=> $a['id']);
        return array_map(fn($r) => ['name' => self::mask($r['name']), 'quotas' => $r['quotas'], 'amount' => $r['amount'], 'at' => $r['paid_at']], array_slice($paid, 0, $limit));
    }

    /**
     * Relatório de uma sessão (aberta ou fechada). Para sessão fechada, grava os totais
     * na própria sessão e em cada lançamento (assim a lista de lives anteriores é barata).
     */
    public static function report(PDO $pdo, array $room, array $session): array
    {
        $now = LiveRoom::now();
        $closed = $session['ended_at'] !== null && $session['ended_at'] !== '';
        [$from, $to] = self::sessionWindow($session, $now);
        $end = $closed ? (int)$session['ended_at'] : $now;
        $rows = self::orders($pdo, $room, $from, $to);
        $paid = array_values(array_filter($rows, fn($r) => $r['paid']));
        $sold = round(array_sum(array_column($paid, 'amount')), 2);
        $buyers = count(array_unique(array_map(fn($r) => $r['customer'] ?: -$r['id'], $paid)));
        $unique = $closed && (int)$session['unique_viewers'] > 0 ? (int)$session['unique_viewers'] : LivePresence::unique($pdo, (int)$room['id'], $from, $end);
        $duration = max(0, $end - $from);

        // Vendas por minuto (barras de 1 min; lives longas agrupam em 5 ou 10 min)
        $bucket = $duration > 7200 ? 10 : ($duration > 3600 ? 5 : 1);
        $n = max(1, (int)ceil(max(60, $duration) / 60 / $bucket));
        $series = [];
        for ($i = 0; $i < $n; $i++) $series[] = ['m' => $i * $bucket, 'revenue' => 0.0, 'orders' => 0];
        foreach ($paid as $r) {
            $i = (int)floor(max(0, $r['created'] - $from) / 60 / $bucket);
            $i = min($n - 1, $i);
            $series[$i]['revenue'] = round($series[$i]['revenue'] + $r['amount'], 2);
            $series[$i]['orders']++;
        }

        $launches = [];
        foreach (LiveSession::launches($pdo, (int)$session['id']) as $l) {
            $s = self::launch($pdo, $room, $l);
            $lEnd = self::launchEnd($l, $now);
            $launches[] = [
                'id' => (int)$l['id'],
                'offer_id' => (int)$l['offer_id'],
                'offer_title' => (string)$l['offer_title'],
                'source' => (string)$l['source'],
                'launched_at' => (int)$l['launched_at'],
                'ended_at' => $l['ended_at'] !== null ? (int)$l['ended_at'] : null,
                'minute' => (int)floor(max(0, (int)$l['launched_at'] - $from) / 60),
                'duration_sec' => max(0, $lEnd - (int)$l['launched_at']),
            ] + $s;
            if ($closed) {
                $pdo->prepare('UPDATE live_launches SET sold_count = ?, revenue = ?, duration_sec = ? WHERE id = ?')
                    ->execute([$s['sold_count'], $s['revenue'], max(0, $lEnd - (int)$l['launched_at']), (int)$l['id']]);
            }
        }
        $best = null;
        foreach ($launches as $l) if ($l['revenue'] > 0 && (!$best || $l['revenue'] > $best['revenue'])) $best = $l;

        if ($closed) {
            $pdo->prepare('UPDATE live_sessions SET total_sold = ?, orders_count = ?, unique_viewers = ? WHERE id = ?')
                ->execute([$sold, count($paid), $unique, (int)$session['id']]);
        }
        return [
            'session' => [
                'id' => (int)$session['id'],
                'started_at' => (int)$session['started_at'],
                'ended_at' => $closed ? (int)$session['ended_at'] : null,
                'duration_sec' => $duration,
                'peak_viewers' => (int)$session['peak_viewers'],
                'unique_viewers' => $unique,
                'open' => !$closed,
            ],
            'totals' => [
                'sold' => $sold,
                'orders' => count($paid),
                'pix' => count($rows),
                'buyers' => $buyers,
                'ticket' => count($paid) ? round($sold / count($paid), 2) : 0.0,
                'conversion' => $unique > 0 ? round(min(100, $buyers / $unique * 100), 1) : 0.0,
                'per_minute' => $duration > 0 ? round($sold / max(1, $duration / 60), 2) : 0.0,
            ],
            'best' => $best ? ['offer_title' => $best['offer_title'], 'revenue' => $best['revenue'], 'sold_count' => $best['sold_count']] : null,
            'bucket_min' => $bucket,
            'per_minute' => $series,
            'launches' => $launches,
        ];
    }

    /** Lista de lives anteriores (totais gravados ao fechar). */
    public static function history(PDO $pdo, array $room, int $limit = 30): array
    {
        $out = [];
        foreach (LiveSession::history($pdo, (int)$room['id'], $limit) as $s) {
            $best = null;
            try {
                $st = $pdo->prepare('SELECT offer_title, revenue FROM live_launches WHERE session_id = ? AND revenue > 0 ORDER BY revenue DESC LIMIT 1');
                $st->execute([(int)$s['id']]);
                $best = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (\PDOException $e) {}
            $out[] = [
                'id' => (int)$s['id'],
                'started_at' => (int)$s['started_at'],
                'ended_at' => (int)$s['ended_at'],
                'duration_sec' => max(0, (int)$s['ended_at'] - (int)$s['started_at']),
                'peak_viewers' => (int)$s['peak_viewers'],
                'unique_viewers' => (int)$s['unique_viewers'],
                'total_sold' => round((float)$s['total_sold'], 2),
                'orders_count' => (int)$s['orders_count'],
                'best_offer' => $best ? (string)$best['offer_title'] : null,
            ];
        }
        return $out;
    }
}
