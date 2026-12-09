<?php

namespace App\Live;

use PDO;

/**
 * Roteiro da live: ofertas agendadas por minuto da live (ex.: aos 15 min lança "Horário premiado").
 *
 * O minuto conta a partir de quando o "ao vivo" foi ligado (início da sessão). Cada item dispara
 * no máximo uma vez por sessão: a marcação fired_session_id é gravada com um UPDATE condicional,
 * então duas consultas ao mesmo tempo (vários compradores, painel e cron) nunca lançam duas vezes.
 */
final class LiveSchedule
{
    public const MAX_MINUTE = 720;

    public static function list(PDO $pdo, array $room, ?array $session = null): array
    {
        try {
            $st = $pdo->prepare('SELECT s.*, u.title AS offer_title FROM live_schedule s LEFT JOIN upsell_offers u ON u.id = s.offer_id WHERE s.room_id = ? AND s.is_active = 1 ORDER BY s.at_minute ASC, s.id ASC');
            $st->execute([(int)$room['id']]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
        $sid = $session ? (int)$session['id'] : 0;
        return array_map(fn($r) => [
            'id' => (int)$r['id'],
            'offer_id' => (int)$r['offer_id'],
            'offer_title' => (string)($r['offer_title'] ?? ''),
            'at_minute' => (int)$r['at_minute'],
            'duration_min' => (int)$r['duration_min'],
            // nesta live: já disparou (ou o minuto já tinha passado quando foi criado)
            'done' => $sid > 0 && (int)$r['fired_session_id'] === $sid,
            'fires_at' => $session ? (int)$session['started_at'] + (int)$r['at_minute'] * 60 : null,
        ], $rows);
    }

    /**
     * Cria/edita um item do roteiro.
     * @throws \InvalidArgumentException
     * @return array{id:int, late:bool} late = o minuto já passou na live de agora (vale para a próxima)
     */
    public static function save(PDO $pdo, array $room, array $input): array
    {
        $id = (int)($input['id'] ?? 0);
        $offerId = (int)($input['offer_id'] ?? 0);
        $offer = LiveRoom::offerRow($pdo, (int)$room['workspace_id'], (int)$room['campaign_id'], $offerId);
        if (!$offer) throw new \InvalidArgumentException('Escolha uma das ofertas preparadas.');
        $min = (int)($input['at_minute'] ?? -1);
        if ($min < 0 || $min > self::MAX_MINUTE) throw new \InvalidArgumentException('Informe em que minuto da live a oferta entra (0 a ' . self::MAX_MINUTE . ').');
        $dur = (int)($input['duration_min'] ?? 0) ?: LiveRoom::config($offer)['duration_min'];
        $dur = max(1, min(180, $dur));
        $session = LiveSession::current($pdo, (int)$room['id']);
        // Minuto que já passou na live de agora: não dispara atrasado; fica para a próxima live.
        $late = $session && !empty($room['is_live']) && (int)$session['started_at'] + $min * 60 <= LiveRoom::now();
        $fired = $late ? (int)$session['id'] : null;
        if ($id > 0) {
            $st = $pdo->prepare('UPDATE live_schedule SET offer_id = ?, at_minute = ?, duration_min = ?, fired_session_id = ?, fired_at = NULL WHERE id = ? AND room_id = ? AND is_active = 1');
            $st->execute([$offerId, $min, $dur, $fired, $id, (int)$room['id']]);
            if (!$st->rowCount()) throw new \InvalidArgumentException('Item do roteiro não encontrado.');
        } else {
            $pdo->prepare('INSERT INTO live_schedule (room_id, offer_id, at_minute, duration_min, fired_session_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([(int)$room['id'], $offerId, $min, $dur, $fired]);
            $id = (int)$pdo->lastInsertId();
        }
        return ['id' => $id, 'late' => $late];
    }

    public static function delete(PDO $pdo, array $room, int $id): void
    {
        $pdo->prepare('UPDATE live_schedule SET is_active = 0 WHERE id = ? AND room_id = ?')->execute([$id, (int)$room['id']]);
    }

    /**
     * Itens do roteiro que chegaram na hora nesta sessão. Marca todos como disparados
     * (uma vez só, mesmo com consultas simultâneas) e devolve o que deve ir ao ar:
     * se vários venceram juntos (ex.: a sala ficou sem consultas), vai o mais recente.
     */
    public static function due(PDO $pdo, array $room, array $session, int $now): ?array
    {
        $sid = (int)$session['id'];
        $elapsedMin = intdiv(max(0, $now - (int)$session['started_at']), 60);
        $st = $pdo->prepare('SELECT * FROM live_schedule WHERE room_id = ? AND is_active = 1 AND at_minute <= ? AND (fired_session_id IS NULL OR fired_session_id <> ?) ORDER BY at_minute ASC, id ASC');
        $st->execute([(int)$room['id'], $elapsedMin, $sid]);
        $winner = null;
        $claim = $pdo->prepare('UPDATE live_schedule SET fired_session_id = ?, fired_at = ? WHERE id = ? AND (fired_session_id IS NULL OR fired_session_id <> ?)');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $claim->execute([$sid, $now, (int)$row['id'], $sid]);
            if ($claim->rowCount() === 1) $winner = $row;
        }
        return $winner;
    }
}
