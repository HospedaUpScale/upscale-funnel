<?php

namespace App\Partners;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Repasses (lotes) ao parceiro.
 *
 *   agendado → pago (super admin anexa o comprovante) → confirmado (parceiro confirma)
 *                                                    ↘ contestado (parceiro contesta com motivo)
 *   contestado → pago de novo (novo comprovante) | confirmado (resolvido) | cancelado (volta ao disponível)
 *   agendado   → cancelado (volta ao disponível)
 *
 * O lote junta tudo que está "disponível" e ainda sem lote, inclusive estornos (negativos).
 * Se o saldo líquido não for positivo, nenhum lote é montado: o negativo espera o próximo.
 */
class Payouts
{
    public const STATUSES = ['agendado', 'pago', 'confirmado', 'contestado', 'cancelado'];
    public const CYCLES = ['weekly' => 'Toda semana', 'biweekly' => 'A cada 15 dias', 'monthly' => 'Uma vez por mês'];
    public const WEEKDAYS = [1 => 'segunda', 2 => 'terça', 3 => 'quarta', 4 => 'quinta', 5 => 'sexta', 6 => 'sábado', 7 => 'domingo'];

    private static function day(?string $d = null): DateTimeImmutable
    {
        return new DateTimeImmutable($d ?? 'now', new DateTimeZone(Ledger::TZ));
    }

    /** Hoje é dia de montar o lote deste parceiro? */
    public static function isDue(array $profile, string $date): bool
    {
        $d = self::day($date);
        if ((int)$d->format('N') !== (int)($profile['payout_weekday'] ?? 5)) return false;
        $cycle = $profile['payout_cycle'] ?? 'weekly';
        if ($cycle === 'biweekly') return ((int)$d->format('W')) % 2 === 0;
        if ($cycle === 'monthly') return (int)$d->format('j') <= 7;
        return true;
    }

    /** Próxima data de repasse a partir de hoje (inclusive). */
    public static function nextDate(array $profile, ?string $from = null): string
    {
        $d = self::day($from ?? Ledger::today());
        for ($i = 0; $i < 70; $i++) {
            $c = $d->modify('+' . $i . ' days')->format('Y-m-d');
            if (self::isDue($profile, $c)) return $c;
        }
        return $d->format('Y-m-d');
    }

    public static function profile(PDO $pdo, int $partnerId): array
    {
        $st = $pdo->prepare('SELECT * FROM partner_profiles WHERE partner_id = ?');
        $st->execute([$partnerId]);
        $p = $st->fetch(PDO::FETCH_ASSOC) ?: ['partner_id' => $partnerId, 'payout_cycle' => 'weekly', 'payout_weekday' => 5];
        $p['payout_weekday'] = (int)$p['payout_weekday'];
        return $p;
    }

    public static function get(PDO $pdo, int $payoutId): ?array
    {
        $st = $pdo->prepare('SELECT * FROM partner_payouts WHERE id = ?');
        $st->execute([$payoutId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        return $p ? self::cast($p) : null;
    }

    public static function cast(array $p): array
    {
        foreach (['id', 'partner_id', 'items_count'] as $k) $p[$k] = (int)$p[$k];
        $p['total'] = round((float)$p['total'], 2);
        foreach (['paid_by', 'confirmed_by', 'created_by'] as $k) if (array_key_exists($k, $p)) $p[$k] = $p[$k] !== null ? (int)$p[$k] : null;
        return $p;
    }

    public static function list(PDO $pdo, int $partnerId, int $limit = 100): array
    {
        $st = $pdo->prepare('SELECT * FROM partner_payouts WHERE partner_id = ? ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
        $st->execute([$partnerId]);
        return array_map([self::class, 'cast'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Saldo que entraria no próximo lote (disponível sem lote). */
    public static function pendingTotal(PDO $pdo, int $partnerId): float
    {
        $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM partner_ledger WHERE partner_id = ? AND status = 'disponivel' AND payout_id IS NULL");
        $st->execute([$partnerId]);
        return round((float)$st->fetchColumn(), 2);
    }

    /** Monta o lote com tudo que está disponível e sem lote. */
    public static function build(PDO $pdo, int $partnerId, ?int $userId = null, ?string $scheduledFor = null): array
    {
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT id, amount, period_start, period_end FROM partner_ledger WHERE partner_id = ? AND status = 'disponivel' AND payout_id IS NULL ORDER BY id");
            $st->execute([$partnerId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $total = round(array_sum(array_map(fn($r) => (float)$r['amount'], $rows)), 2);
            if (!$rows || $total <= 0) {
                throw new \DomainException($rows ? 'O saldo disponível está negativo por causa de estornos. Ele será descontado quando entrar mais dinheiro.' : 'Não há nada disponível para repassar agora.');
            }
            $starts = array_filter(array_column($rows, 'period_start'));
            $ends = array_filter(array_column($rows, 'period_end'));
            $now = Ledger::now();
            $pdo->prepare('INSERT INTO partner_payouts (partner_id, period_start, period_end, total, items_count, status, scheduled_for, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$partnerId, $starts ? min($starts) : null, $ends ? max($ends) : null, $total, count($rows), 'agendado',
                    $scheduledFor ?? self::nextDate(self::profile($pdo, $partnerId)), $userId, $now, $now]);
            $id = (int)$pdo->lastInsertId();
            $ids = array_map(fn($r) => (int)$r['id'], $rows);
            $pdo->prepare('UPDATE partner_ledger SET payout_id = ?, updated_at = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND payout_id IS NULL AND status = 'disponivel'")
                ->execute(array_merge([$id, $now], $ids));
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        Audit::log($pdo, 'payout', 'build', $id, 'Lote #' . $id, 'montou o lote #' . $id . ' de ' . Audit::brl($total), ['partner_id' => $partnerId, 'itens' => count($rows)], $partnerId);
        return self::get($pdo, $id);
    }

    /** Para o agendador: monta o lote de quem tem repasse hoje e saldo positivo. */
    public static function buildDue(PDO $pdo, ?string $date = null): array
    {
        $date = $date ?? Ledger::today();
        $made = [];
        foreach ($pdo->query('SELECT * FROM partner_profiles')->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (!self::isDue($p, $date)) continue;
            $pid = (int)$p['partner_id'];
            $dup = $pdo->prepare("SELECT 1 FROM partner_payouts WHERE partner_id = ? AND scheduled_for = ? AND status <> 'cancelado'");
            $dup->execute([$pid, $date]);
            if ($dup->fetchColumn() || self::pendingTotal($pdo, $pid) <= 0) continue;
            try { $made[] = self::build($pdo, $pid, null, $date); } catch (\DomainException $e) {}
        }
        return $made;
    }

    public static function validReceipt(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 500) return false;
        if (preg_match('#^/uploads/[A-Za-z0-9._%-]+$#', $url)) return true;
        return (bool)filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https';
    }

    private static function setRows(PDO $pdo, int $payoutId, string $status): void
    {
        $pdo->prepare('UPDATE partner_ledger SET status = ?, updated_at = ? WHERE payout_id = ?')->execute([$status, Ledger::now(), $payoutId]);
    }

    private static function need(PDO $pdo, int $payoutId, ?int $partnerId, array $from): array
    {
        $p = self::get($pdo, $payoutId);
        if (!$p || ($partnerId !== null && $p['partner_id'] !== $partnerId)) throw new \DomainException('Lote não encontrado.');
        if (!in_array($p['status'], $from, true)) throw new \DomainException('Este lote está "' . $p['status'] . '" e não pode passar por essa ação.');
        return $p;
    }

    /** Super admin pagou o lote: exige comprovante. */
    public static function markPaid(PDO $pdo, int $payoutId, string $receiptUrl, ?int $userId = null, string $note = ''): array
    {
        if (!self::validReceipt($receiptUrl)) throw new \InvalidArgumentException('Anexe o comprovante (imagem enviada ou link https).');
        $p = self::need($pdo, $payoutId, null, ['agendado', 'contestado']);
        $now = Ledger::now();
        $wasContested = $p['status'] === 'contestado';
        $pdo->prepare("UPDATE partner_payouts SET status = 'pago', paid_at = ?, receipt_url = ?, paid_by = ?, paid_note = ?, updated_at = ?, resolution_note = ?, resolved_at = ? WHERE id = ?")
            ->execute([$now, trim($receiptUrl), $userId, mb_substr(trim($note), 0, 255), $now,
                $wasContested ? mb_substr(trim($note) ?: 'Pago de novo com novo comprovante', 0, 500) : ($p['resolution_note'] ?? null),
                $wasContested ? $now : ($p['resolved_at'] ?? null), $payoutId]);
        self::setRows($pdo, $payoutId, 'pago');
        Audit::log($pdo, 'payout', 'pay', $payoutId, 'Lote #' . $payoutId, 'pagou o lote #' . $payoutId . ' de ' . Audit::brl($p['total']), ['receipt_url' => $receiptUrl], $p['partner_id']);
        return self::get($pdo, $payoutId);
    }

    /** Parceiro confirma que recebeu. */
    public static function confirm(PDO $pdo, int $partnerId, int $payoutId, ?int $userId = null): array
    {
        $p = self::need($pdo, $payoutId, $partnerId, ['pago']);
        $now = Ledger::now();
        $pdo->prepare("UPDATE partner_payouts SET status = 'confirmado', confirmed_at = ?, confirmed_by = ?, updated_at = ? WHERE id = ?")->execute([$now, $userId, $now, $payoutId]);
        self::setRows($pdo, $payoutId, 'confirmado');
        Audit::log($pdo, 'payout', 'confirm', $payoutId, 'Lote #' . $payoutId, 'confirmou o recebimento do lote #' . $payoutId, [], $partnerId);
        return self::get($pdo, $payoutId);
    }

    /** Parceiro contesta (motivo obrigatório). */
    public static function contest(PDO $pdo, int $partnerId, int $payoutId, string $reason, ?int $userId = null): array
    {
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 5) throw new \InvalidArgumentException('Conte o motivo da contestação.');
        $p = self::need($pdo, $payoutId, $partnerId, ['pago']);
        $now = Ledger::now();
        $pdo->prepare("UPDATE partner_payouts SET status = 'contestado', contested_at = ?, contest_reason = ?, updated_at = ? WHERE id = ?")
            ->execute([$now, mb_substr($reason, 0, 500), $now, $payoutId]);
        self::setRows($pdo, $payoutId, 'contestado');
        Audit::log($pdo, 'payout', 'contest', $payoutId, 'Lote #' . $payoutId, 'contestou o lote #' . $payoutId, ['motivo' => $reason], $partnerId);
        return self::get($pdo, $payoutId);
    }

    /**
     * Super admin resolve: "repay" (paga de novo com novo comprovante), "confirm" (dá como resolvido)
     * ou "cancel" (desfaz o lote; os lançamentos voltam ao disponível para o próximo).
     */
    public static function resolve(PDO $pdo, int $payoutId, string $action, string $note = '', string $receiptUrl = '', ?int $userId = null): array
    {
        if ($action === 'repay') return self::markPaid($pdo, $payoutId, $receiptUrl, $userId, $note);
        $now = Ledger::now();
        $note = mb_substr(trim(strip_tags($note)), 0, 500);
        if ($action === 'confirm') {
            if ($note === '') throw new \InvalidArgumentException('Escreva como a contestação foi resolvida.');
            $p = self::need($pdo, $payoutId, null, ['contestado']);
            $pdo->prepare("UPDATE partner_payouts SET status = 'confirmado', confirmed_at = ?, confirmed_by = ?, resolution_note = ?, resolved_at = ?, updated_at = ? WHERE id = ?")
                ->execute([$now, $userId, $note, $now, $now, $payoutId]);
            self::setRows($pdo, $payoutId, 'confirmado');
        } elseif ($action === 'cancel') {
            $p = self::need($pdo, $payoutId, null, ['agendado', 'contestado']);
            $pdo->prepare("UPDATE partner_payouts SET status = 'cancelado', resolution_note = ?, resolved_at = ?, updated_at = ? WHERE id = ?")
                ->execute([$note ?: 'Lote cancelado', $now, $now, $payoutId]);
            $pdo->prepare("UPDATE partner_ledger SET status = 'disponivel', payout_id = NULL, updated_at = ? WHERE payout_id = ?")->execute([$now, $payoutId]);
        } else {
            throw new \InvalidArgumentException('Ação inválida.');
        }
        Audit::log($pdo, 'payout', 'resolve_' . $action, $payoutId, 'Lote #' . $payoutId, ($action === 'cancel' ? 'cancelou' : 'resolveu') . ' o lote #' . $payoutId, ['nota' => $note], $p['partner_id']);
        return self::get($pdo, $payoutId);
    }
}
