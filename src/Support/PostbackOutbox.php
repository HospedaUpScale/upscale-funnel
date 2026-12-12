<?php
declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * Fila do aviso de cotas pagas para a rifa (upsell.quotas_paid), tabela postback_outbox.
 *
 * - A baixa do Pix grava a linha na MESMA transação do pagamento (enqueue): se o processo cair antes
 *   de avisar a rifa, o aviso não se perde.
 * - O aviso sai na hora (PaymentSettlement). Se a rifa não confirmar, scripts/postback-run.php
 *   reenvia com espera crescente (1, 2, 4, 8... minutos, até 1 hora entre tentativas).
 * - Depois de MAX_ATTEMPTS sem sucesso, desiste e abre alerta crítico na Central de erros.
 *   O prazo comercial para creditar as cotas ainda não foi definido (questionário do sócio, pergunta 9):
 *   ajuste POSTBACK_MAX_ATTEMPTS no ambiente quando for decidido.
 * - Todo envio leva Idempotency-Key = "upscale-order-<id>": a mesma chave em todos os reenvios do
 *   mesmo pedido, para a rifa poder ignorar repetições.
 *
 * Horários gravados em UTC (gmdate), comparados sempre com gmdate.
 */
final class PostbackOutbox
{
    public const DEFAULT_MAX_ATTEMPTS = 24;
    /** Primeira espera depois da baixa: dá tempo ao envio imediato antes de o reenvio poder pegar a linha. */
    public const FIRST_DELAY_SECONDS = 120;
    /** Linha presa em "sending" há mais que isso (processo caiu no meio): volta para a fila. */
    public const STALE_LOCK_SECONDS = 600;

    public static function maxAttempts(): int
    {
        $v = (int)(getenv('POSTBACK_MAX_ATTEMPTS') ?: 0);
        return $v > 0 ? $v : self::DEFAULT_MAX_ATTEMPTS;
    }

    public static function idempotencyKey(int $orderId): string
    {
        return 'upscale-order-' . $orderId;
    }

    /** Espera antes da próxima tentativa, depois de $attempts tentativas feitas. */
    public static function backoffSeconds(int $attempts): int
    {
        return (int)min(3600, 60 * (2 ** max(0, $attempts - 1)));
    }

    private static function now(int $plus = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $plus);
    }

    /** Grava (uma vez por pedido) o aviso a enviar. Chamada dentro da transação da baixa. */
    public static function enqueue(PDO $pdo, int $workspaceId, int $orderId): void
    {
        $now = self::now();
        $exists = $pdo->prepare('SELECT id FROM postback_outbox WHERE order_id = ?');
        $exists->execute([$orderId]);
        $found = $exists->fetchColumn();
        $exists->closeCursor();
        if ($found !== false) return;
        $pdo->prepare("INSERT INTO postback_outbox (workspace_id, order_id, status, attempts, next_attempt_at, created_at, updated_at)
                       VALUES (?, ?, 'pending', 0, ?, ?, ?)")
            ->execute([$workspaceId, $orderId, self::now(self::FIRST_DELAY_SECONDS), $now, $now]);
    }

    /**
     * Pega a linha para enviar agora (ninguém mais envia o mesmo pedido ao mesmo tempo).
     * $force: o envio imediato da baixa não espera o horário da fila.
     */
    public static function lock(PDO $pdo, int $orderId, bool $force = false): bool
    {
        $sql = "UPDATE postback_outbox SET status = 'sending', locked_at = ?, updated_at = ? WHERE order_id = ? AND status = 'pending'"
             . ($force ? '' : ' AND next_attempt_at <= ?');
        $now = self::now();
        $args = $force ? [$now, $now, $orderId] : [$now, $now, $orderId, $now];
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount() === 1;
    }

    /**
     * Registra o resultado de uma tentativa.
     * @param mixed $result resultado de RafflePostback::send ou 'no_url_configured'
     * @return string novo status: delivered | pending | no_url | gave_up
     */
    public static function record(PDO $pdo, int $orderId, mixed $result): string
    {
        $row = self::find($pdo, $orderId);
        if (!$row) return 'missing';
        $attempts = (int)$row['attempts'] + 1;
        $now = self::now();

        if ($result === 'no_url_configured') {
            // Sem endereço de retorno não há o que reenviar; o monitor de Saúde já aponta isso.
            $pdo->prepare("UPDATE postback_outbox SET status = 'no_url', attempts = ?, locked_at = NULL, last_status_code = NULL, last_error = ?, updated_at = ? WHERE order_id = ?")
                ->execute([$attempts, 'Nenhum endereço de retorno da rifa configurado.', $now, $orderId]);
            return 'no_url';
        }
        $code = is_array($result) ? (int)($result['status_code'] ?? 0) : 0;
        $error = is_array($result) ? mb_substr((string)($result['response'] ?? ''), 0, 300) : 'Resultado inválido';

        if (is_array($result) && !empty($result['delivered'])) {
            $pdo->prepare("UPDATE postback_outbox SET status = 'delivered', attempts = ?, locked_at = NULL, last_status_code = ?, last_error = NULL, delivered_at = ?, updated_at = ? WHERE order_id = ?")
                ->execute([$attempts, $code, $now, $now, $orderId]);
            return 'delivered';
        }
        if ($attempts >= self::maxAttempts()) {
            $pdo->prepare("UPDATE postback_outbox SET status = 'gave_up', attempts = ?, locked_at = NULL, last_status_code = ?, last_error = ?, updated_at = ? WHERE order_id = ?")
                ->execute([$attempts, $code, $error, $now, $orderId]);
            return 'gave_up';
        }
        $pdo->prepare("UPDATE postback_outbox SET status = 'pending', attempts = ?, locked_at = NULL, last_status_code = ?, last_error = ?, next_attempt_at = ?, updated_at = ? WHERE order_id = ?")
            ->execute([$attempts, $code, $error, self::now(self::backoffSeconds($attempts)), $now, $orderId]);
        return 'pending';
    }

    public static function find(PDO $pdo, int $orderId): ?array
    {
        $st = $pdo->prepare('SELECT * FROM postback_outbox WHERE order_id = ?');
        $st->execute([$orderId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $st->closeCursor();
        return $row;
    }

    /** Linhas que podem ser reenviadas agora (e as presas em "sending" por um processo que caiu). */
    public static function due(PDO $pdo, int $limit = 50): array
    {
        $now = self::now();
        $pdo->prepare("UPDATE postback_outbox SET status = 'pending', locked_at = NULL, updated_at = ? WHERE status = 'sending' AND locked_at < ?")
            ->execute([$now, self::now(-self::STALE_LOCK_SECONDS)]);
        $st = $pdo->prepare("SELECT order_id FROM postback_outbox WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY next_attempt_at LIMIT " . max(1, $limit));
        $st->execute([$now]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $st->closeCursor();
        return $ids;
    }
}
