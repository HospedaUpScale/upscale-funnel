<?php

namespace App\Live;

use PDO;

/**
 * Sessões da live: cada vez que o "ao vivo" é ligado abre uma sessão; ao desligar, ela fecha
 * e vira o relatório (duração, pico de pessoas, vendido, ofertas lançadas).
 *
 * Também registra cada oferta lançada (live_launches) e roda o roteiro (live_schedule):
 * ofertas agendadas por minuto da live que se lançam sozinhas. O roteiro roda no servidor,
 * sem depender de alguém com o painel aberto: toda consulta da sala (comprador a cada 3 s,
 * com cache de 5 s) e o painel chamam tick(); o script scripts/live-tick.php faz o mesmo
 * pelo cron, para quando ninguém está na sala.
 *
 * Toda a parte de histórico é "best effort": se o banco ainda não tem a migração 0054,
 * a sala continua funcionando como antes (só não grava sessões).
 */
final class LiveSession
{
    /** A sessão fecha sozinha depois de tantas horas ligada (esqueceram o "ao vivo" ligado). */
    public const MAX_HOURS = 12;

    public static function current(PDO $pdo, int $roomId): ?array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM live_sessions WHERE room_id = ? AND ended_at IS NULL ORDER BY id DESC LIMIT 1');
            $st->execute([$roomId]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    public static function byId(PDO $pdo, int $roomId, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM live_sessions WHERE id = ? AND room_id = ? LIMIT 1');
        $st->execute([$id, $roomId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Sessão aberta da sala (abre uma nova se não houver). */
    public static function open(PDO $pdo, array $room): ?array
    {
        $cur = self::current($pdo, (int)$room['id']);
        if ($cur) return $cur;
        try {
            $pdo->prepare('INSERT INTO live_sessions (room_id, workspace_id, campaign_id, started_at) VALUES (?, ?, ?, ?)')
                ->execute([(int)$room['id'], (int)$room['workspace_id'], (int)$room['campaign_id'], LiveRoom::now()]);
        } catch (\PDOException $e) {
            return null;
        }
        return self::current($pdo, (int)$room['id']);
    }

    /** Fecha a sessão aberta e grava o resumo. Devolve a sessão fechada (ou null se não havia). */
    public static function close(PDO $pdo, array $room): ?array
    {
        $cur = self::current($pdo, (int)$room['id']);
        if (!$cur) return null;
        $now = LiveRoom::now();
        self::closeLaunch($pdo, (int)$room['id'], $now);
        $pdo->prepare('UPDATE live_sessions SET ended_at = ? WHERE id = ? AND ended_at IS NULL')->execute([$now, (int)$cur['id']]);
        $closed = self::byId($pdo, (int)$room['id'], (int)$cur['id']);
        LiveStats::report($pdo, $room, $closed); // grava os totais (vendido, pedidos, pessoas únicas)
        return self::byId($pdo, (int)$room['id'], (int)$cur['id']);
    }

    /** Liga/desliga o "ao vivo". Ligar abre a sessão; desligar encerra a oferta no ar e fecha a sessão. */
    public static function setLive(PDO $pdo, array $room, bool $on): ?array
    {
        $pdo->prepare('UPDATE live_rooms SET is_live = ?, current_offer_id = CASE WHEN ? = 1 THEN current_offer_id ELSE NULL END, current_ends_at = CASE WHEN ? = 1 THEN current_ends_at ELSE NULL END, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$on ? 1 : 0, $on ? 1 : 0, $on ? 1 : 0, (int)$room['id']]);
        return $on ? self::open($pdo, $room) : self::close($pdo, $room);
    }

    /**
     * Lança uma oferta na sala por N minutos (liga o "ao vivo" se estiver desligado).
     * Relançar a oferta que já está no ar só muda o tempo (ex.: "+5 min"), sem contar outro lançamento.
     */
    public static function launch(PDO $pdo, array $room, array $offer, int $minutes, string $source = 'manual'): void
    {
        $now = LiveRoom::now();
        $minutes = max(1, min(180, $minutes));
        $endsAt = $now + $minutes * 60;
        $offerId = (int)$offer['id'];
        $same = !empty($room['is_live']) && (int)($room['current_offer_id'] ?? 0) === $offerId && (int)($room['current_ends_at'] ?? 0) > $now;
        $pdo->prepare('UPDATE live_rooms SET is_live = 1, current_offer_id = ?, current_ends_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$offerId, $endsAt, (int)$room['id']]);
        $session = self::open($pdo, $room);
        if (!$session) return; // sem a migração 0054: a sala funciona, só não grava histórico
        $open = self::openLaunch($pdo, (int)$room['id']);
        if ($same && $open && (int)$open['offer_id'] === $offerId) {
            $pdo->prepare('UPDATE live_launches SET planned_end_at = ? WHERE id = ?')->execute([$endsAt, (int)$open['id']]);
            return;
        }
        self::closeLaunch($pdo, (int)$room['id'], $now);
        $title = mb_substr((string)LiveRoom::config($offer)['title'], 0, 160);
        $pdo->prepare('INSERT INTO live_launches (session_id, room_id, offer_id, offer_title, source, launched_at, planned_end_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$session['id'], (int)$room['id'], $offerId, $title, $source === 'schedule' ? 'schedule' : 'manual', $now, $endsAt]);
    }

    /** Encerra a oferta no ar (antes do tempo). */
    public static function endOffer(PDO $pdo, array $room): void
    {
        $pdo->prepare('UPDATE live_rooms SET current_offer_id = NULL, current_ends_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$room['id']]);
        try {
            self::closeLaunch($pdo, (int)$room['id'], LiveRoom::now());
        } catch (\PDOException $e) {}
    }

    /** Lançamento ainda aberto da sala (oferta no ar ou que acabou e ainda não foi fechada). */
    public static function openLaunch(PDO $pdo, int $roomId): ?array
    {
        $st = $pdo->prepare('SELECT * FROM live_launches WHERE room_id = ? AND ended_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([$roomId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Fecha o lançamento aberto: no fim planejado (se o tempo já acabou) ou agora. */
    private static function closeLaunch(PDO $pdo, int $roomId, int $now): void
    {
        $open = self::openLaunch($pdo, $roomId);
        if (!$open) return;
        $end = min($now, (int)$open['planned_end_at']);
        $pdo->prepare('UPDATE live_launches SET ended_at = ?, duration_sec = ? WHERE id = ? AND ended_at IS NULL')
            ->execute([$end, max(0, $end - (int)$open['launched_at']), (int)$open['id']]);
    }

    /**
     * Manutenção da sala, chamada a cada consulta (com cache) e pelo cron:
     * fecha o lançamento cujo tempo acabou e dispara o roteiro na hora certa.
     * Devolve a sala atualizada.
     */
    public static function tick(PDO $pdo, array $room): array
    {
        $roomId = (int)$room['id'];
        try {
            $now = LiveRoom::now();
            $open = self::openLaunch($pdo, $roomId);
            if ($open && (int)$open['planned_end_at'] <= $now) self::closeLaunch($pdo, $roomId, $now);
            if (empty($room['is_live'])) return $room;
            $session = self::current($pdo, $roomId);
            if (!$session) {
                // "Ao vivo" ligado antes da 0054 (ou pelo banco): abre a sessão agora.
                self::open($pdo, $room);
                return LiveRoom::byId($pdo, $roomId) ?? $room;
            }
            if ($now - (int)$session['started_at'] > self::MAX_HOURS * 3600) {
                self::setLive($pdo, $room, false);
                return LiveRoom::byId($pdo, $roomId) ?? $room;
            }
            $fired = LiveSchedule::due($pdo, $room, $session, $now);
            if ($fired) {
                $offer = LiveRoom::offerRow($pdo, (int)$room['workspace_id'], (int)$room['campaign_id'], (int)$fired['offer_id']);
                if ($offer) self::launch($pdo, LiveRoom::byId($pdo, $roomId) ?? $room, $offer, (int)$fired['duration_min'], 'schedule');
                return LiveRoom::byId($pdo, $roomId) ?? $room;
            }
        } catch (\PDOException $e) {
            // banco sem a migração 0054
        }
        return $room;
    }

    /** Lançamentos de uma sessão, do primeiro ao último. */
    public static function launches(PDO $pdo, int $sessionId): array
    {
        $st = $pdo->prepare('SELECT * FROM live_launches WHERE session_id = ? ORDER BY launched_at ASC, id ASC');
        $st->execute([$sessionId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Lives anteriores (mais recentes primeiro). */
    public static function history(PDO $pdo, int $roomId, int $limit = 30): array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM live_sessions WHERE room_id = ? AND ended_at IS NOT NULL ORDER BY started_at DESC, id DESC LIMIT ' . max(1, min(200, $limit)));
            $st->execute([$roomId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
    }
}
