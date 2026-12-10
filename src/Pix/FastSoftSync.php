<?php
declare(strict_types=1);

namespace App\Pix;

use App\Repositories\OrderRepository;
use App\Support\PaymentSettlement;
use PDO;

/**
 * Confere uma cobrança na FastSoft e, se estiver paga, liquida no upScale (cotas + aviso à rifa).
 *
 * Usado pelo aviso da FastSoft (webhook) e pela consulta do Pix na oferta (fallback).
 * Nunca confia no corpo do aviso: sempre pergunta à FastSoft o status real.
 * A troca pending → paid é atômica: aviso e consulta ao mesmo tempo não liquidam duas vezes.
 */
final class FastSoftSync
{
    /** @return array{status:string, settled:bool, reason?:string} */
    public static function sync(PDO $pdo, array $config, FastSoftGateway $gateway, array $tx, string $source): array
    {
        if (($tx['gateway'] ?? '') !== FastSoftGateway::PROVIDER) {
            return ['status' => (string)$tx['status'], 'settled' => false, 'reason' => 'not_fastsoft'];
        }
        if ($tx['status'] === 'paid') return ['status' => 'paid', 'settled' => false];

        $remote = $gateway->fetch((string)$tx['gateway_tx_id']);
        if (!$remote) return ['status' => (string)$tx['status'], 'settled' => false, 'reason' => 'not_found'];

        $status = FastSoftGateway::normalize((string)($remote['status'] ?? ''));
        if ($status === 'paid') {
            $paid = $gateway->paidAmount($remote);
            if ($paid + 0.009 < (float)$tx['amount']) {
                return ['status' => 'pending', 'settled' => false, 'reason' => 'amount_mismatch'];
            }
            // Aceita pending ou expired (pagou no último segundo): a cobrança foi paga de verdade.
            $claim = $pdo->prepare("UPDATE transactions SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ('pending','expired')");
            $claim->execute([(int)$tx['id']]);
            if ($claim->rowCount() !== 1) return ['status' => 'paid', 'settled' => false];
            $order = (new OrderRepository($pdo))->find((int)$tx['order_id']);
            if (!$order) return ['status' => 'paid', 'settled' => false, 'reason' => 'order_missing'];
            PaymentSettlement::settle($pdo, $config, $order, $tx, $source, [
                'gateway' => FastSoftGateway::PROVIDER,
                'gateway_tx_id' => (string)$tx['gateway_tx_id'],
                'gateway_paid_amount' => $paid,
                'paid_at_gateway' => $remote['paidAt'] ?? null,
            ]);
            return ['status' => 'paid', 'settled' => true];
        }
        if ($status === 'refunded' && $tx['status'] === 'paid') {
            // A tabela não tem status de estorno: avisa na Central de erros para a equipe tratar com a rifa.
            $order = (new OrderRepository($pdo))->find((int)$tx['order_id']);
            \App\Errors\Recorder::server($pdo, $order ? (int)$order['workspace_id'] : null, 'pix_refund',
                'Pix estornado/contestado na FastSoft depois de liquidado', [
                    'order_id' => (int)$tx['order_id'], 'transaction_id' => (int)$tx['id'],
                    'status_fastsoft' => (string)($remote['status'] ?? ''),
                ], 'tx:' . $tx['id']);
        }
        if (in_array($status, ['expired', 'failed'], true) && $tx['status'] === 'pending') {
            $pdo->prepare("UPDATE transactions SET status = 'expired' WHERE id = ? AND status = 'pending'")->execute([(int)$tx['id']]);
        }
        return ['status' => $status, 'settled' => false];
    }
}
