<?php

namespace App\Live;

use PDO;

/**
 * O que a sala do comprador consulta a cada 3 s: estado da sala + pessoas na sala, quantos
 * compraram a oferta no ar e o feed de compras.
 *
 * Para não pesar no banco com centenas de pessoas consultando ao mesmo tempo, a parte cara
 * (contar presença, somar vendas, montar o feed, rodar o roteiro) é refeita no máximo a cada
 * 5 s por sala: a primeira consulta que "pega a vez" (UPDATE condicional em live_rooms.pulse_at)
 * recalcula e grava em live_rooms.pulse_json; as outras só leem esse resumo.
 */
final class LivePulse
{
    public const TTL = 5;

    public static function state(PDO $pdo, array $room, string $visitor = ''): array
    {
        $roomId = (int)$room['id'];
        $now = LiveRoom::now();
        if ($visitor !== '') LivePresence::beat($pdo, $roomId, $visitor, $now);
        $cache = json_decode((string)($room['pulse_json'] ?? ''), true);
        if (!is_array($cache)) $cache = [];
        $claimed = false;
        try {
            $st = $pdo->prepare('UPDATE live_rooms SET pulse_at = ? WHERE id = ? AND (pulse_at IS NULL OR pulse_at <= ?)');
            $st->execute([$now, $roomId, $now - self::TTL]);
            $claimed = $st->rowCount() === 1;
        } catch (\PDOException $e) {} // banco sem a 0054: só o estado básico
        if ($claimed) {
            $room = LiveSession::tick($pdo, $room);
            $cache = self::refresh($pdo, $room, $now);
        }
        $state = LiveRoom::state($pdo, $room);
        $state['viewers'] = (int)($cache['viewers'] ?? 0);
        $state['feed'] = !empty($room['is_live']) ? array_slice((array)($cache['feed'] ?? []), 0, 8) : [];
        if ($state['offer']) {
            $state['offer']['sold'] = (int)($cache['offer_id'] ?? 0) === (int)$state['offer']['id'] ? (int)($cache['offer_sold'] ?? 0) : 0;
        }
        return $state;
    }

    /** Recalcula o resumo da sala e grava o cache (também atualiza o pico de pessoas da sessão). */
    public static function refresh(PDO $pdo, array $room, int $now): array
    {
        $roomId = (int)$room['id'];
        $viewers = LivePresence::count($pdo, $roomId, $now);
        $session = LiveSession::current($pdo, $roomId);
        $cache = ['at' => $now, 'viewers' => $viewers, 'feed' => [], 'offer_id' => 0, 'offer_sold' => 0];
        try {
            if ($session) {
                if ($viewers > (int)$session['peak_viewers']) {
                    $pdo->prepare('UPDATE live_sessions SET peak_viewers = ? WHERE id = ? AND peak_viewers < ?')->execute([$viewers, (int)$session['id'], $viewers]);
                }
                $cache['feed'] = LiveStats::feed($pdo, $room, $session, 8);
                $open = LiveSession::openLaunch($pdo, $roomId);
                if ($open && (int)$open['offer_id'] === (int)($room['current_offer_id'] ?? 0)) {
                    $cache['offer_id'] = (int)$open['offer_id'];
                    $cache['offer_sold'] = LiveStats::launch($pdo, $room, $open)['sold_count'];
                }
            }
            $pdo->prepare('UPDATE live_rooms SET viewers_count = ?, pulse_json = ? WHERE id = ?')
                ->execute([$viewers, json_encode($cache, JSON_UNESCAPED_UNICODE), $roomId]);
            if (random_int(1, 200) === 1) LivePresence::purge($pdo, $now);
        } catch (\PDOException $e) {}
        return $cache;
    }
}
