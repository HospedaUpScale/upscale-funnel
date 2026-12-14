<?php
declare(strict_types=1);

namespace App\Pix;

use App\Repositories\OrderRepository;
use App\Support\PaymentReview;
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
        // Pix já pago só é reconsultado pelo aviso do gateway (é ele que avisa estorno/contestação).
        // A consulta da oferta (fastsoft_poll) não gasta chamada à API com Pix já pago.
        if ($tx['status'] === 'paid' && $source !== 'fastsoft_webhook') return ['status' => 'paid', 'settled' => false];

        $remote = $gateway->fetch((string)$tx['gateway_tx_id']);
        if (!$remote) return ['status' => (string)$tx['status'], 'settled' => false, 'reason' => 'not_found'];

        $status = FastSoftGateway::normalize((string)($remote['status'] ?? ''));
        if ($status === 'paid') {
            if ($tx['status'] === 'paid') return ['status' => 'paid', 'settled' => false];
            $paid = $gateway->paidAmount($remote);
            if ($paid + 0.009 < (float)$tx['amount']) {
                // Regra do Lucas: valor MENOR não libera; fica "em análise" e a equipe é avisada na hora
                // com cobrado x pago. Valor maior ou pago depois de vencer liberam normalmente (abaixo).
                PaymentReview::flagLowerAmount($pdo, $config, $tx, $paid, $source);
                return ['status' => 'review', 'settled' => false, 'reason' => 'amount_mismatch'];
            }
            $order = (new OrderRepository($pdo))->find((int)$tx['order_id']);
            if (!$order) return ['status' => (string)$tx['status'], 'settled' => false, 'reason' => 'order_missing'];
            // Aceita pending ou expired (pagou no último segundo): a cobrança foi paga de verdade.
            // A troca para pago é atômica dentro do settle: aviso e consulta ao mesmo tempo liquidam uma vez só.
            $r = PaymentSettlement::settle($pdo, $config, $order, $tx, $source, [
                'gateway' => FastSoftGateway::PROVIDER,
                'gateway_tx_id' => (string)$tx['gateway_tx_id'],
                'gateway_paid_amount' => $paid,
                'paid_at_gateway' => $remote['paidAt'] ?? null,
            ]);
            return ['status' => 'paid', 'settled' => (bool)$r['settled']];
        }
        if ($status === 'refunded' && $tx['status'] === 'paid') {
            // A transação continua 'paid' (o que fazer com as cotas/fatura é decisão do sócio, Q5/Q7):
            // grava o estorno na própria transação e avisa a equipe na Central de erros, uma vez só.
            $raw = strtolower(substr((string)($remote['status'] ?? 'refunded'), 0, 32));
            $first = true;
            try {
                $st = $pdo->prepare('UPDATE transactions SET refund_status = ?, refund_detected_at = ? WHERE id = ? AND refund_status IS NULL');
                $st->execute([$raw, gmdate('Y-m-d H:i:s'), (int)$tx['id']]);
                $first = $st->rowCount() === 1;
            } catch (\PDOException $e) {
                // banco ainda sem a migração 0059: só avisa
            }
            if ($first) {
                $order = (new OrderRepository($pdo))->find((int)$tx['order_id']);
                \App\Errors\Recorder::server($pdo, $order ? (int)$order['workspace_id'] : null, 'pix_refund',
                    'Pix estornado/contestado na FastSoft depois de liquidado', [
                        'order_id' => (int)$tx['order_id'], 'transaction_id' => (int)$tx['id'],
                        'status_fastsoft' => (string)($remote['status'] ?? ''),
                    ], 'tx:' . $tx['id']);
            }
        }
        if (in_array($status, ['expired', 'failed'], true) && $tx['status'] === 'pending') {
            $pdo->prepare("UPDATE transactions SET status = 'expired' WHERE id = ? AND status = 'pending'")->execute([(int)$tx['id']]);
        }
        return ['status' => $status, 'settled' => false];
    }
}
