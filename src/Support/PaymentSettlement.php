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

        if (!self::claim($pdo, $order, $transaction, $source, $meta)) {
            return [
                'settled' => false, 'already_paid' => true, 'quotas_awarded' => null,
                'customer' => null, 'postback_delivery' => null, 'reservation' => null,
            ];
        }

        // Mesma pessoa pagou outro Pix desta oferta há pouco: libera os dois e avisa a equipe (regra do Lucas).
        if (!in_array($source, ['pix_test', 'manual_test'], true)) {
            PaymentReview::checkDuplicate($pdo, $config, $order, $transaction);
        }

        // Aviso à rifa na hora; se ela não confirmar, a fila (postback_outbox) reenvia depois.
        $d = self::deliver($pdo, $config, (int)$order['id'], true);
        $customer = $d['customer'];
        $result = $d['result'];
        $reservation = $d['reservation'];
        $payload = ['quotas_awarded' => $reservation['quotas'] ?? null];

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
     * Envia (ou reenvia) o aviso de cotas pagas de um pedido pago e grava o resultado:
     * reserva mostrada no card, evento "postback" e a linha da fila (postback_outbox).
     * $force: envio imediato logo após a baixa; sem ele, só envia se a fila liberar o pedido agora.
     * @return array{sent:bool, result:mixed, reservation:?array, customer:?array, outbox:?string}
     */
    public static function deliver(PDO $pdo, array $config, int $orderId, bool $force = false): array
    {
        $none = ['sent' => false, 'result' => null, 'reservation' => null, 'customer' => null, 'outbox' => null];
        $orderRepo = new OrderRepository($pdo);
        $order = $orderRepo->find($orderId);
        if (!$order || ($order['status'] ?? '') !== 'paid') return $none;
        $useOutbox = self::outboxReady($pdo);
        if ($useOutbox && PostbackOutbox::find($pdo, $orderId) && !PostbackOutbox::lock($pdo, $orderId, $force)) {
            return $none; // outro processo está enviando este pedido, ou já foi entregue
        }
        $workspaceId = (int)$order['workspace_id'];

        $customer = !empty($order['customer_id']) ? (new CustomerRepository($pdo))->find((int)$order['customer_id']) : null;
        $offer = !empty($order['offer_id']) ? (new OfferRepository($pdo))->find((int)$order['offer_id'], $workspaceId) : null;
        $payload = RafflePostback::payload($pdo, $order, $customer, $offer);
        // Campo legado: assinatura de "order_id|external_order_id" (mantido para quem já integrou).
        $secret = (string)($config['postback_secret'] ?? '');
        if ($secret !== '') {
            $payload['signature'] = hash_hmac('sha256', (string)$order['id'] . '|' . $order['external_order_id'], $secret);
        }
        // Retorno automático (endereço e chave enviados pela rifa na venda) ou retorno do workspace.
        $target = RafflePostback::target($pdo, $order, $offer);
        $url = $target['url'];
        $local = ($config['app_env'] ?? 'production') === 'local';
        if (!$url) {
            $result = 'no_url_configured';
        } elseif (!$local && !RafflePostback::resolvesPublic($url)) {
            // Retorno automático ou cadastrado no painel: só para endereço público (nunca a rede interna do servidor).
            $result = ['delivered' => false, 'attempts' => 0, 'status_code' => 0, 'response' => 'Endereço de retorno não é público.'];
        } else {
            $result = RafflePostback::send($url, $payload, $secret, $target['key'], PostbackOutbox::idempotencyKey($orderId));
        }
        $delivered = is_array($result) && !empty($result['delivered']);
        // Reserva mostrada no card: quantidade de cotas e os números que a rifa reservou (se ela devolveu).
        $tickets = $delivered ? RafflePostback::ticketsFromResponse((string)($result['body'] ?? '')) : [];
        $prev = json_decode((string)($order['reservation'] ?? ''), true);
        if (!$tickets && is_array($prev) && !empty($prev['tickets'])) $tickets = (array)$prev['tickets'];
        $reservation = ['quotas' => (int)$payload['quotas_awarded'], 'tickets' => $tickets, 'raffle_notified' => $delivered];
        self::saveReservation($pdo, $orderId, $reservation);
        if (is_array($result)) unset($result['body']);

        try {
            (new ConversionEventRepository($pdo))->log($workspaceId, $orderId, 'postback', [
                'url'    => $url ? parse_url($url, PHP_URL_HOST) : null,
                'result' => $result,
            ], ['offer_id' => $offer['id'] ?? null]);
        } catch (\Throwable $e) {
        }

        $outbox = null;
        if ($useOutbox) {
            try {
                if (!PostbackOutbox::find($pdo, $orderId)) PostbackOutbox::enqueue($pdo, $workspaceId, $orderId);
                $outbox = PostbackOutbox::record($pdo, $orderId, $result);
            } catch (\PDOException $e) {
            }
            $httpStatus = is_array($result) ? ($result['status_code'] ?? null) : null;
            if ($outbox === 'gave_up') {
                \App\Errors\Recorder::server($pdo, $workspaceId, 'raffle_notify', 'A rifa não confirmou o aviso de cotas pagas depois de ' . PostbackOutbox::giveUpHours() . ' h de tentativas: use "Reenviar cotas à rifa" ou credite na rifa', [
                    'order_id' => $orderId, 'offer_id' => $offer['id'] ?? null, 'http_status' => $httpStatus,
                ], 'order:' . $orderId);
            } elseif ($outbox === 'pending' && (int)(PostbackOutbox::find($pdo, $orderId)['attempts'] ?? 0) === 1) {
                // Regra do CTO: avisar a equipe já na primeira falha (o sistema segue reenviando sozinho).
                \App\Errors\Recorder::server($pdo, $workspaceId, 'raffle_notify', 'A rifa não confirmou o aviso de cotas pagas: o sistema vai reenviar por até ' . PostbackOutbox::giveUpHours() . ' h', [
                    'order_id' => $orderId, 'offer_id' => $offer['id'] ?? null, 'http_status' => $httpStatus,
                ], 'order:' . $orderId);
            }
        }

        return [
            'sent' => true, 'result' => $result, 'reservation' => $reservation,
            'customer' => ['name' => $customer['name'] ?? null, 'phone' => $customer['phone'] ?? null],
            'outbox' => $outbox,
        ];
    }

    /**
     * Botão "Reenviar cotas à rifa": reabre o aviso do pedido (mesmo depois de desistir) e envia agora.
     * @return array{ok:bool, status:string, message:string}
     */
    public static function resendNow(PDO $pdo, array $config, int $orderId): array
    {
        if (!self::outboxReady($pdo)) return ['ok' => false, 'status' => 'unavailable', 'message' => 'Fila de avisos indisponível.'];
        $row = PostbackOutbox::find($pdo, $orderId);
        if (!$row) return ['ok' => false, 'status' => 'missing', 'message' => 'Este pedido não tem aviso de cotas para a rifa.'];
        if ($row['status'] === 'delivered') return ['ok' => true, 'status' => 'delivered', 'message' => 'A rifa já confirmou as cotas deste pedido.'];
        if ($row['status'] === 'sending') return ['ok' => false, 'status' => 'sending', 'message' => 'O aviso está sendo enviado agora. Tente de novo em 1 minuto.'];
        PostbackOutbox::reopen($pdo, $orderId);
        $d = self::deliver($pdo, $config, $orderId, true);
        $status = (string)($d['outbox'] ?? 'pending');
        $msg = [
            'delivered' => 'A rifa confirmou as cotas.',
            'no_url'    => 'Nenhum endereço de retorno da rifa configurado para este cliente.',
            'gave_up'   => 'A rifa recusou de novo. Credite as cotas direto na plataforma da rifa.',
        ][$status] ?? 'A rifa não confirmou; o sistema segue tentando sozinho.';
        return ['ok' => $status === 'delivered', 'status' => $status, 'message' => $msg];
    }

    /**
     * Reenvia os avisos da fila que já podem sair (scripts/postback-run.php, a cada minuto).
     * @return array<int,string> order_id => novo status da fila
     */
    public static function deliverDue(PDO $pdo, array $config, int $limit = 50): array
    {
        if (!self::outboxReady($pdo)) return [];
        $out = [];
        foreach (PostbackOutbox::due($pdo, $limit) as $orderId) {
            try {
                $d = self::deliver($pdo, $config, $orderId, false);
                if ($d['sent']) $out[$orderId] = (string)$d['outbox'];
            } catch (\Throwable $e) {
                $out[$orderId] = 'error: ' . $e->getMessage();
            }
        }
        return $out;
    }

    /** A tabela da fila já existe? (banco sem a migração 0058 continua funcionando como antes) */
    private static function outboxReady(PDO $pdo): bool
    {
        static $ready = [];
        $k = spl_object_id($pdo);
        if (!isset($ready[$k])) {
            try { $pdo->query('SELECT 1 FROM postback_outbox LIMIT 1')->closeCursor(); $ready[$k] = true; }
            catch (\PDOException $e) { $ready[$k] = false; }
        }
        return $ready[$k];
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
            // Aviso à rifa registrado junto com o pagamento: se o processo cair antes de enviar, a fila reenvia.
            if (self::outboxReady($pdo)) PostbackOutbox::enqueue($pdo, (int)$order['workspace_id'], (int)$order['id']);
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
