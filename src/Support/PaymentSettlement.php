<?php

namespace App\Support;

use App\Repositories\ConversionEventRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\OfferRepository;
use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;
use PDO;

/**
 * Liquidação de um Pix do upsell: marca pago, registra o evento e avisa a rifa (cotas pagas).
 * Único caminho de baixa: aviso do gateway, consulta ao gateway, Pix de teste e confirmação manual.
 *
 * A troca pending/expired → paid, o pedido pago e o evento pix_paid acontecem numa só transação
 * de banco e só uma vez: se duas confirmações chegam juntas (aviso + consulta, clique duplo), só a
 * primeira liquida; as outras recebem settled=false e não avisam a rifa de novo.
 */
class PaymentSettlement
{
    /** Estados de onde um Pix pode ser liquidado (expired: pago no último segundo, confirmado pelo gateway). */
    public const CLAIMABLE = ['pending', 'expired'];

    /**
     * @return array{settled:bool, already_paid?:bool, quotas_awarded:int|null, customer:array|null,
     *               postback_delivery:mixed, reservation:array|null}
     */
    public static function settle(PDO $pdo, array $config, array $order, array $transaction, string $source, array $meta = []): array
    {
        $workspaceId = (int)$order['workspace_id'];
        $orderRepo = new OrderRepository($pdo);
        $eventRepo = new ConversionEventRepository($pdo);

        if (!self::claim($pdo, $order, $transaction, $source, $meta)) {
            return [
                'settled' => false, 'already_paid' => true, 'quotas_awarded' => null,
                'customer' => null, 'postback_delivery' => null, 'reservation' => null,
            ];
        }

        $customer = !empty($order['customer_id']) ? (new CustomerRepository($pdo))->find((int)$order['customer_id']) : null;
        $offer = !empty($order['offer_id']) ? (new OfferRepository($pdo))->find((int)$order['offer_id'], $workspaceId) : null;
        $orderFresh = $orderRepo->find((int)$order['id']) ?: $order;
        $payload = RafflePostback::payload($pdo, $orderFresh, $customer, $offer);
        // Campo legado: assinatura de "order_id|external_order_id" (mantido para quem já integrou).
        $secret = (string)($config['postback_secret'] ?? '');
        if ($secret !== '') {
            $payload['signature'] = hash_hmac('sha256', (string)$order['id'] . '|' . $order['external_order_id'], $secret);
        }
        // Retorno automático (endereço e chave enviados pela rifa na venda) ou retorno do workspace.
        $target = RafflePostback::target($pdo, $orderFresh, $offer);
        $url = $target['url'];
        $local = ($config['app_env'] ?? 'production') === 'local';
        if (!$url) {
            $result = 'no_url_configured';
        } elseif (!$local && !RafflePostback::resolvesPublic($url)) {
            // Retorno automático ou cadastrado no painel: só para endereço público (nunca a rede interna do servidor).
            $result = ['delivered' => false, 'attempts' => 0, 'status_code' => 0, 'response' => 'Endereço de retorno não é público.'];
        } else {
            $result = RafflePostback::send($url, $payload, $secret, $target['key']);
        }
        // Reserva mostrada no card: quantidade de cotas e os números que a rifa reservou (se ela devolveu).
        $tickets = is_array($result) && $result['delivered'] ? RafflePostback::ticketsFromResponse((string)($result['body'] ?? '')) : [];
        $reservation = ['quotas' => (int)$payload['quotas_awarded'], 'tickets' => $tickets, 'raffle_notified' => is_array($result) && $result['delivered']];
        self::saveReservation($pdo, (int)$order['id'], $reservation);
        if (is_array($result)) unset($result['body']);

        try {
            $eventRepo->log($workspaceId, (int)$order['id'], 'postback', [
                'url'    => $url ? parse_url($url, PHP_URL_HOST) : null,
                'result' => $result,
            ], ['offer_id' => $offer['id'] ?? null]);
        } catch (\Throwable $e) {
        }

        $simulated = in_array($source, ['pix_test', 'manual_test'], true);
        register_shutdown_function(static function () use ($pdo, $order, $workspaceId, $transaction, $simulated) {
            if (function_exists('fastcgi_finish_request')) {
                ignore_user_abort(true);
                fastcgi_finish_request();
            }
            SalePush::send($pdo, (int) $order['id'], $workspaceId, (float) $transaction['amount'], $simulated);
        });

        return [
            'settled'           => true,
            'quotas_awarded'    => $payload['quotas_awarded'],
            'customer'          => ['name' => $customer['name'] ?? null, 'phone' => $customer['phone'] ?? null],
            'postback_delivery' => $result,
            'reservation'       => $reservation,
        ];
    }

    /**
     * Baixa atômica: transação paga, pedido pago, card convertido e evento pix_paid, tudo ou nada.
     * Devolve false quando outra confirmação já liquidou este Pix (nada é gravado de novo).
     */
    public static function claim(PDO $pdo, array $order, array $transaction, string $source, array $meta = []): bool
    {
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $in = implode(',', array_fill(0, count(self::CLAIMABLE), '?'));
            $st = $pdo->prepare("UPDATE transactions SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ($in)");
            $st->execute(array_merge([(int)$transaction['id']], self::CLAIMABLE));
            if ($st->rowCount() !== 1) {
                if ($own) $pdo->rollBack();
                return false;
            }
            (new OrderRepository($pdo))->markPaid((int)$order['id']);
            UpsellConversion::markPaid($pdo, $order);
            (new ConversionEventRepository($pdo))->log((int)$order['workspace_id'], (int)$order['id'], 'pix_paid', array_merge([
                'transaction_id' => (int)$transaction['id'],
                'gateway'        => $transaction['gateway'] ?? 'webhook',
                'amount'         => (float)$transaction['amount'],
                'source'         => $source,
            ], $meta));
            if ($own) $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function saveReservation(PDO $pdo, int $orderId, array $reservation): void
    {
        try {
            $pdo->prepare('UPDATE orders SET reservation = ? WHERE id = ?')->execute([json_encode($reservation, JSON_UNESCAPED_UNICODE), $orderId]);
        } catch (\PDOException $e) {
            // banco ainda sem a migração 0034
        }
    }

    /** Reserva de um pedido pago (para o card): {quotas, tickets} ou null. */
    public static function reservation(PDO $pdo, array $order, ?array $offer = null): ?array
    {
        if (($order['status'] ?? '') !== 'paid') return null;
        $r = json_decode((string)($order['reservation'] ?? ''), true);
        if (is_array($r) && isset($r['quotas'])) {
            return ['quotas' => (int)$r['quotas'], 'tickets' => array_values(array_filter((array)($r['tickets'] ?? []), 'is_string'))];
        }
        // Pago antes da migração 0034: só a quantidade, pela oferta.
        $published = $offer ? (json_decode($offer['published_config'] ?? '', true) ?: []) : [];
        $q = (int)($order['quotas_requested'] ?? 0) ?: (int)($published['quota_count'] ?? $offer['quota_count'] ?? 0);
        return $q > 0 ? ['quotas' => $q, 'tickets' => []] : null;
    }
}
