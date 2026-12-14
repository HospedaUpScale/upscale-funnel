<?php
declare(strict_types=1);

namespace App\Support;

use App\Alerts\Notifier;
use App\Errors\Recorder;
use App\Repositories\OrderRepository;
use PDO;

/**
 * Regras de pagamento fora do comum (Lucas, 14/12/2026). Regra geral: quem pagou recebe as cotas NA HORA;
 * "em análise" só quando o dinheiro não fecha, e sempre com aviso para a equipe na hora.
 *
 *  1. Pagou MENOR que o Pix ........... não libera, marca "em análise" (flagLowerAmount) e avisa: cobrado x pago.
 *  2. Pagou MAIOR ..................... libera normal.
 *  3. Pagou depois de vencer .......... libera normal (PaymentSettlement::CLAIMABLE aceita 'expired').
 *  4. Mesmo Pix confirmado 2 vezes .... libera uma vez só (troca pending → paid atômica).
 *  5. Mesma pessoa, 2 Pix pagos da mesma oferta → libera os dois e avisa a equipe (checkDuplicate).
 *
 * O aviso vai para a Central de erros (e a Saúde mostra os pagamentos em análise) e, se configurado,
 * para o canal do time (Telegram/webhook do Notifier), uma vez por transação.
 */
final class PaymentReview
{
    public const REASON_LOWER = 'amount_lower';
    /** Janela para considerar dois Pix pagos da mesma pessoa e oferta como possível duplicidade. */
    public const DUPLICATE_HOURS = 24;

    /** Marca a transação "em análise" (uma vez) e avisa a equipe. Devolve true na primeira marcação. */
    public static function flagLowerAmount(PDO $pdo, array $config, array $tx, float $paid, string $source): bool
    {
        $charged = (float)$tx['amount'];
        $detail = ['cobrado' => round($charged, 2), 'pago' => round($paid, 2), 'origem' => $source];
        $first = true;
        try {
            $st = $pdo->prepare('UPDATE transactions SET review_reason = ?, review_detail = ?, review_at = ? WHERE id = ? AND review_reason IS NULL');
            $st->execute([self::REASON_LOWER, json_encode($detail), gmdate('Y-m-d H:i:s'), (int)$tx['id']]);
            $first = $st->rowCount() === 1;
        } catch (\PDOException $e) {
            // banco ainda sem a migração 0065: só avisa (sem a trava de "uma vez")
        }
        if (!$first) return false;

        $order = (new OrderRepository($pdo))->find((int)$tx['order_id']);
        $wsId = $order ? (int)$order['workspace_id'] : null;
        $msg = sprintf('Pagamento em análise: pago %s, menor que o cobrado %s. As cotas NÃO foram liberadas.',
            self::brl($paid), self::brl($charged));
        Recorder::server($pdo, $wsId, 'pix_review', $msg, [
            'order_id' => (int)$tx['order_id'], 'transaction_id' => (int)$tx['id'],
            'valor_cobrado' => round($charged, 2), 'valor_pago' => round($paid, 2),
        ], 'tx:' . $tx['id']);
        self::notify($pdo, $config, $wsId, 'Pagamento em análise (valor menor)', $msg . ' Pedido ' . (int)$tx['order_id'] . '.');
        return true;
    }

    /**
     * Depois de liberar um pagamento real: se a mesma pessoa já tem outro Pix pago da mesma oferta nas
     * últimas DUPLICATE_HOURS horas, avisa a equipe para decidir se devolve um. Não bloqueia nada.
     */
    public static function checkDuplicate(PDO $pdo, array $config, array $order, array $tx): void
    {
        if (empty($order['customer_id']) || empty($order['offer_id'])) return;
        try {
            $st = $pdo->prepare("SELECT o.id FROM orders o JOIN transactions t ON t.order_id = o.id
                WHERE o.workspace_id = ? AND o.customer_id = ? AND o.offer_id = ? AND o.id <> ? AND t.status = 'paid'
                  AND t.paid_at >= ? ORDER BY o.id DESC LIMIT 5");
            $st->execute([(int)$order['workspace_id'], (int)$order['customer_id'], (int)$order['offer_id'], (int)$order['id'],
                gmdate('Y-m-d H:i:s', time() - self::DUPLICATE_HOURS * 3600)]);
            $others = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (\PDOException $e) {
            return;
        }
        if (!$others) return;
        $msg = sprintf('A mesma pessoa pagou %d Pix da mesma oferta em %d h. As cotas dos dois foram liberadas: decida se devolve um.',
            count($others) + 1, self::DUPLICATE_HOURS);
        Recorder::server($pdo, (int)$order['workspace_id'], 'pix_duplicate', $msg, [
            'order_id' => (int)$order['id'], 'transaction_id' => (int)$tx['id'], 'outros_pedidos' => $others,
            'valor' => round((float)$tx['amount'], 2),
        ], 'order:' . $order['id']);
        self::notify($pdo, $config, (int)$order['workspace_id'], 'Pix pago em dobro pela mesma pessoa',
            $msg . ' Pedidos ' . implode(', ', array_merge([(int)$order['id']], $others)) . '.');
    }

    /** Pagamentos em análise de um cliente (para a Saúde). */
    public static function openCount(PDO $pdo, int $workspaceId): int
    {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM transactions t JOIN orders o ON o.id = t.order_id
                WHERE o.workspace_id = ? AND t.review_reason IS NOT NULL AND t.status <> 'paid'");
            $st->execute([$workspaceId]);
            return (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    public static function isUnderReview(array $tx): bool
    {
        return !empty($tx['review_reason']) && ($tx['status'] ?? '') !== 'paid';
    }

    /** Aviso no canal do time, depois de responder a requisição (não atrasa o gateway nem o comprador). */
    private static function notify(PDO $pdo, array $config, ?int $wsId, string $title, string $detail): void
    {
        $name = null;
        if ($wsId) {
            try {
                $st = $pdo->prepare('SELECT name FROM workspaces WHERE id = ?');
                $st->execute([$wsId]);
                $name = $st->fetchColumn() ?: null;
            } catch (\PDOException $e) {}
        }
        $alert = ['severity' => 'critico', 'workspace_id' => $wsId, 'workspace_name' => $name, 'title' => $title,
            'detail' => $detail, 'action_url' => '/hub/v2/erros.html'];
        $notifier = new Notifier($config);
        if (!$notifier->enabled()) return;
        if (PHP_SAPI === 'cli') { $notifier->send($alert); return; }
        register_shutdown_function(static function () use ($notifier, $alert) {
            if (function_exists('fastcgi_finish_request')) { ignore_user_abort(true); fastcgi_finish_request(); }
            $notifier->send($alert);
        });
    }

    private static function brl(float $v): string
    {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }
}
