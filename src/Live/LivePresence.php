<?php

namespace App\Live;

use PDO;

/**
 * Presença leve na sala: a página do comprador manda um sinal a cada 15 s com um id aleatório
 * do aparelho (sem dado pessoal). "Na sala agora" = quem deu sinal nos últimos 30 s.
 *
 * Uma linha por pessoa e sala (upsert), então a tabela não cresce com o tempo da live;
 * linhas com mais de 12 h são apagadas de vez em quando. A contagem é feita no máximo
 * a cada 5 s por sala (cache em live_rooms, ver LivePulse), não a cada consulta.
 */
final class LivePresence
{
    public const WINDOW = 30;
    public const KEEP = 43200; // 12 h

    public static function validVisitor(string $v): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9]{8,32}$/', $v);
    }

    public static function beat(PDO $pdo, int $roomId, string $visitor, ?int $now = null): void
    {
        if (!self::validVisitor($visitor)) return;
        $now = $now ?? LiveRoom::now();
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO live_presence (room_id, visitor, first_seen, seen_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE seen_at = VALUES(seen_at)'
            : 'INSERT INTO live_presence (room_id, visitor, first_seen, seen_at) VALUES (?, ?, ?, ?) ON CONFLICT(room_id, visitor) DO UPDATE SET seen_at = excluded.seen_at';
        try {
            $pdo->prepare($sql)->execute([$roomId, $visitor, $now, $now]);
        } catch (\PDOException $e) {} // banco sem a 0054
    }

    /** Pessoas na sala agora (sinal nos últimos 30 s). */
    public static function count(PDO $pdo, int $roomId, ?int $now = null): int
    {
        $now = $now ?? LiveRoom::now();
        try {
            $st = $pdo->prepare('SELECT COUNT(*) FROM live_presence WHERE room_id = ? AND seen_at > ?');
            $st->execute([$roomId, $now - self::WINDOW]);
            return (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    /** Pessoas diferentes que passaram pela sala entre dois horários (para a conversão da sessão). */
    public static function unique(PDO $pdo, int $roomId, int $from, int $to): int
    {
        try {
            $st = $pdo->prepare('SELECT COUNT(*) FROM live_presence WHERE room_id = ? AND seen_at >= ? AND first_seen <= ?');
            $st->execute([$roomId, $from, $to]);
            return (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    public static function purge(PDO $pdo, ?int $now = null): void
    {
        try {
            $pdo->prepare('DELETE FROM live_presence WHERE seen_at < ?')->execute([($now ?? LiveRoom::now()) - self::KEEP]);
        } catch (\PDOException $e) {}
    }
}
