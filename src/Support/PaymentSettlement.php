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
 * Usada pelo webhook do gateway e pela confirmação manual de Pix de teste no painel.
 */
class PaymentSettlement
{
    public static function settle(PDO $pdo, array $config, array $order, array $transaction, string $source, array $meta = []): array
    {
        $workspaceId = (int)$order['workspace_id'];
        $txRepo = new TransactionRepository($pdo);
        $orderRepo = new OrderRepository($pdo);
        $eventRepo = new ConversionEventRepository($pdo);

        $txRepo->markPaid((int)$transaction['id']);
        $orderRepo->markPaid((int)$order['id']);
        UpsellConversion::markPaid($pdo, $order);
        $eventRepo->log($workspaceId, (int)$order['id'], 'pix_paid', array_merge([
            'transaction_id' => (int)$transaction['id'],
            'gateway'        => $transaction['gateway'] ?? 'webhook',
            'amount'         => (float)$transaction['amount'],
            'source'         => $source,
        ], $meta));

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
        // Segundo destino (painel Bring Marketing): só pagamento de verdade — Pix simulado viraria receita falsa.
        $bring = null;
        if (!$simulated) {
            try {
                $bring = RafflePostback::bringTarget($pdo, $workspaceId);
            } catch (\Throwable $e) {
                $bring = null;
            }
        }
        $offerId = isset($offer['id']) ? (int)$offer['id'] : null;
        register_shutdown_function(static function () use ($pdo, $config, $order, $workspaceId, $transaction, $simulated, $bring, $payload, $offerId) {
            if (function_exists('fastcgi_finish_request')) {
                ignore_user_abort(true);
                fastcgi_finish_request();
            }
            try {
                SalePush::send($pdo, (int) $order['id'], $workspaceId, (float) $transaction['amount'], $simulated);
            } finally {
                // Depois da resposta ao comprador e da rifa: falha no Bring não atrasa nem desfaz nada.
                if ($bring) self::notifyBring($pdo, $config, $workspaceId, (int) $order['id'], $offerId, $payload, $bring);
            }
        });

        return [
            'quotas_awarded'    => $payload['quotas_awarded'],
            'customer'          => ['name' => $customer['name'] ?? null, 'phone' => $customer['phone'] ?? null],
            'postback_delivery' => $result,
            'reservation'       => $reservation,
        ];
    }

    /**
     * Envia ao Bring Marketing o mesmo aviso que foi para a rifa (sem o campo legado `signature`),
     * assinado com a chave do workspace, e registra o evento `postback_bring` (só o host, sem o corpo).
     * Nunca lança: devolve o resultado do envio, ou null se algo falhou antes dele.
     * @param array{url: string, secret: string} $bring destino de RafflePostback::bringTarget()
     */
    public static function notifyBring(PDO $pdo, array $config, int $workspaceId, int $orderId, ?int $offerId, array $payload, array $bring): ?array
    {
        try {
            $local = ($config['app_env'] ?? 'production') === 'local';
            unset($payload['signature']);
            if (!$local && !RafflePostback::resolvesPublic($bring['url'])) {
                $result = ['delivered' => false, 'attempts' => 0, 'status_code' => 0, 'response' => 'Endereço do Bring não é público.'];
            } else {
                $result = RafflePostback::send($bring['url'], $payload, $bring['secret'], null);
                unset($result['body']);
            }
        } catch (\Throwable $e) {
            $result = ['delivered' => false, 'attempts' => 0, 'status_code' => 0, 'response' => 'Falha ao enviar ao Bring.'];
        }
        try {
            (new ConversionEventRepository($pdo))->log($workspaceId, $orderId, 'postback_bring', [
                'url'    => parse_url($bring['url'], PHP_URL_HOST),
                'result' => $result,
            ], ['offer_id' => $offerId]);
        } catch (\Throwable $e) {
        }
        return $result;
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
