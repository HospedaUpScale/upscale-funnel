<?php
declare(strict_types=1);

namespace App\Raffle;

use PDO;

/**
 * Eventos nativos da plataforma de rifa (webhooks do painel da rifa: order.create, order.paid,
 * order.expired, user.create). Guardam as vendas da própria ação, para o painel mostrar o
 * faturamento da rifa ao lado do que o upScale vendeu.
 *
 * Tolerante ao formato: o nome do evento pode vir em event/type/name e os dados em data ou na raiz.
 * Mesma venda pode chegar várias vezes (a rifa reenvia): grava por (cliente, plataforma, pedido).
 * Comprador só por hash (CPF, ou celular sem CPF): nunca nome, CPF, celular ou e-mail em claro.
 */
final class RaffleEvents
{
    public const EVENTS = ['integration.activated', 'campaign.create', 'campaign.update', 'order.create', 'order.paid', 'order.expired', 'user.create'];

    public function __construct(private PDO $pdo, private string $provider = 'sorteamos', private string $secret = '') {}

    /** @return array{status:string, event:string, order_id?:string, sale_status?:string, campaign_id?:int|null, reason?:string} */
    public function handle(int $wsId, array $payload, string $headerEvent = ''): array
    {
        // Alguns painéis mandam uma lista com um evento só.
        if (array_is_list($payload) && isset($payload[0]) && is_array($payload[0])) $payload = $payload[0];
        $data = self::dataOf($payload);
        $received = self::rawEventName($payload, $data, $headerEvent);
        $event = self::normalizeEvent($received);
        // Sem nome de evento: deduz pelo status do pedido (pago, pendente, expirado).
        if ($event === '') $event = self::eventFromStatus($data);

        if (in_array($event, ['test', 'ping'], true)) {
            return ['status' => 'ok', 'event' => $event, 'received_event' => $received, 'reason' => 'teste recebido: o endereço e o token estão certos'];
        }
        if ($event === '' || !in_array($event, self::EVENTS, true)) {
            return ['status' => 'ignored', 'event' => $event, 'received_event' => $received, 'reason' => 'evento não usado pelo upScale',
                'accepted_events' => self::EVENTS, 'received_keys' => array_slice(array_map('strval', array_keys($payload)), 0, 30)];
        }
        if ($event === 'integration.activated' || $event === 'integration.active') {
            return ['status' => 'ok', 'event' => 'integration.activated', 'received_event' => $received, 'reason' => 'integração ativada: o endereço e o token estão certos'];
        }
        if ($event === 'campaign.create' || $event === 'campaign.update') {
            return $this->syncCampaign($wsId, $data, $event, $received);
        }
        if ($event === 'user.create') {
            return ['status' => 'ignored', 'event' => $event, 'reason' => 'cadastro de comprador não é guardado'];
        }

        $order = is_array($data['order'] ?? null) ? $data['order'] : [];
        $orderId = trim((string)($data['order_id'] ?? $data['orderId'] ?? $order['id'] ?? $data['id'] ?? $data['order_token'] ?? ''));
        if ($orderId === '') return ['status' => 'ignored', 'event' => $event, 'reason' => 'pedido sem id'];
        $orderId = mb_substr($orderId, 0, 100);

        $product = is_array($data['product'] ?? null) ? $data['product'] : [];
        $productId = self::str($product['id'] ?? $data['product_id'] ?? null, 100);
        $productTitle = self::str($product['title'] ?? $product['name'] ?? $data['product_title'] ?? null, 190);
        $user = is_array($data['user'] ?? null) ? $data['user'] : (is_array($payload['user'] ?? null) ? $payload['user'] : []);
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];

        $row = [
            'product_id'    => $productId,
            'product_title' => $productTitle,
            'campaign_id'   => $this->campaignFor($wsId, $productId, $productTitle),
            'quantity'      => (int)($data['quantity'] ?? 0),
            'subtotal'      => self::money($data['subtotal'] ?? 0),
            'discount'      => self::money($data['discount'] ?? 0),
            'total'         => self::money($data['total'] ?? $data['amount'] ?? 0),
            'discount_code' => self::str($data['discountCode'] ?? $data['discount_code'] ?? null, 80),
            'affiliate'     => self::str(is_array($data['affiliate'] ?? null) ? ($data['affiliate']['code'] ?? $data['affiliate']['name'] ?? null) : ($data['affiliate'] ?? null), 120),
            'buyer_hash'    => $this->buyerHash($wsId, $user),
            'unit_price'    => isset($data['price']) && is_numeric(str_replace(',', '.', (string)$data['price'])) ? round((float)str_replace(',', '.', (string)$data['price']), 4) : null,
            'sold_at'       => self::when($data['createdAt'] ?? $data['created_at'] ?? $payload['timestamp'] ?? null),
            'utm_source'    => self::str($params['utm_source'] ?? null, 120),
            'utm_campaign'  => self::str($params['utm_campaign'] ?? null, 190),
        ];

        $st = $this->pdo->prepare('SELECT id, status FROM raffle_sales WHERE workspace_id = ? AND provider = ? AND external_order_id = ?');
        $st->execute([$wsId, $this->provider, $orderId]);
        $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        // Pago é final: um expired atrasado não desfaz o pagamento.
        $status = match ($event) {
            'order.paid'    => 'paid',
            'order.expired' => ($existing && $existing['status'] === 'paid') ? 'paid' : 'expired',
            default         => $existing ? (string)$existing['status'] : 'created',
        };

        if ($existing) {
            $sets = ['status = ?', 'last_event = ?', 'updated_at = CURRENT_TIMESTAMP'];
            $vals = [$status, $event];
            foreach ($row as $col => $v) {
                // Não apaga o que já se sabe com um evento que veio mais magro.
                if ($v === null || $v === 0 || $v === 0.0) continue;
                $sets[] = "$col = ?";
                $vals[] = $v;
            }
            if ($event === 'order.paid') $sets[] = 'paid_at = COALESCE(paid_at, CURRENT_TIMESTAMP)';
            $vals[] = (int)$existing['id'];
            $this->pdo->prepare('UPDATE raffle_sales SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
        } else {
            $cols = array_merge(['workspace_id', 'provider', 'external_order_id', 'status', 'last_event'], array_keys($row));
            $vals = array_merge([$wsId, $this->provider, $orderId, $status, $event], array_values($row));
            $sql = 'INSERT INTO raffle_sales (' . implode(', ', $cols) . ($event === 'order.paid' ? ', paid_at' : '') . ') VALUES ('
                 . implode(', ', array_fill(0, count($cols), '?')) . ($event === 'order.paid' ? ', CURRENT_TIMESTAMP' : '') . ')';
            try {
                $this->pdo->prepare($sql)->execute($vals);
            } catch (\PDOException $e) {
                // Duas entregas ao mesmo tempo: a outra já gravou; aplica este evento por cima.
                if (!str_contains(strtolower($e->getMessage()), 'unique') && !str_contains($e->getMessage(), '1062')) throw $e;
                return $this->handle($wsId, $payload, $headerEvent);
            }
        }

        return ['status' => 'success', 'event' => $event, 'order_id' => $orderId, 'sale_status' => $status, 'campaign_id' => $row['campaign_id']];
    }

    /** Hash do comprador (CPF, ou celular sem CPF), para reconhecer a mesma pessoa sem guardar o dado. */
    private function buyerHash(int $wsId, array $user): ?string
    {
        $cpf = preg_replace('/\D/', '', (string)($user['cpf'] ?? $user['document'] ?? ''));
        $phone = preg_replace('/\D/', '', (string)($user['phone'] ?? ''));
        if (strlen($phone) > 11 && str_starts_with($phone, '55')) $phone = substr($phone, 2);
        $id = strlen($cpf) === 11 ? 'cpf:' . $cpf : ($phone !== '' ? 'tel:' . $phone : '');
        if ($id === '') return null;
        return hash_hmac('sha256', $id, $this->secret !== '' ? $this->secret : 'upscale-buyer-v1|' . $wsId);
    }

    /** Data da venda na rifa (ISO 8601 ou Unix) → 'Y-m-d H:i:s' em UTC. */
    private static function when(mixed $v): ?string
    {
        if ($v === null || $v === '' || is_array($v)) return null;
        $ts = is_numeric($v) ? (int)((float)$v > 1e12 ? (float)$v / 1000 : $v) : strtotime((string)$v);
        return $ts ? gmdate('Y-m-d H:i:s', $ts) : null;
    }

    /**
     * campaign.create / campaign.update: cria ou atualiza a campanha do cliente com os dados da ação
     * na rifa (id, título, preço da cota, situação). Liga pelo id da ação (external_campaign_id).
     * Uma campanha do upScale que já tem funil só é ligada a uma ação nova se ainda não tiver ação
     * (id vazio) e tiver o mesmo título; senão cria uma campanha nova. Nunca troca a ação de uma campanha.
     */
    private function syncCampaign(int $wsId, array $data, string $event, string $received): array
    {
        $c = is_array($data['campaign'] ?? null) ? $data['campaign'] : (is_array($data['product'] ?? null) ? $data['product'] : $data);
        $extId = self::str($c['id'] ?? $c['campaign_id'] ?? $c['product_id'] ?? $c['acao_id'] ?? $data['campaign_id'] ?? $data['product_id'] ?? null, 100);
        $title = self::str($c['title'] ?? $c['name'] ?? $c['titulo'] ?? $c['nome'] ?? null, 190);
        if ($extId === null) return ['status' => 'ignored', 'event' => $event, 'received_event' => $received, 'reason' => 'campanha sem id'];
        $priceRaw = $c['price'] ?? $c['quota_price'] ?? $c['ticket_price'] ?? $c['unit_price'] ?? $c['valor_cota'] ?? $c['valor'] ?? null;
        $price = $priceRaw === null || is_array($priceRaw) ? null : self::money($priceRaw);
        $stRaw = strtolower(trim((string)($c['status'] ?? '')));
        $status = match (true) {
            in_array($stRaw, ['finished', 'ended', 'closed', 'encerrada', 'finalizada', 'drawn', 'sorteada'], true) => 'ended',
            in_array($stRaw, ['draft', 'rascunho'], true) => 'draft',
            in_array($stRaw, ['inactive', 'paused', 'pausada', 'inativa', 'disabled'], true) => 'inactive',
            default => 'active',
        };

        $st = $this->pdo->prepare('SELECT id, title FROM campaigns WHERE workspace_id = ? AND external_campaign_id = ? ORDER BY id LIMIT 1');
        $st->execute([$wsId, $extId]);
        $id = (int)($st->fetchColumn() ?: 0);
        if (!$id && $title !== null) {
            $st = $this->pdo->prepare("SELECT id FROM campaigns WHERE workspace_id = ? AND (external_campaign_id IS NULL OR external_campaign_id IN ('', 'camp_default')) AND LOWER(title) = LOWER(?) ORDER BY id LIMIT 1");
            $st->execute([$wsId, $title]);
            $id = (int)($st->fetchColumn() ?: 0);
        }
        if (!$id) {
            // Campanha montada pela equipe ainda sem ação (ID provisório camp_default ou vazio) e com funil:
            // a primeira ação sincronizada é ligada a ela, em vez de criar uma campanha nova sem funil.
            try {
                $st = $this->pdo->prepare("SELECT c.id FROM campaigns c JOIN offer_flows f ON f.campaign_id = c.id AND f.workspace_id = c.workspace_id
                    WHERE c.workspace_id = ? AND (c.external_campaign_id IS NULL OR c.external_campaign_id IN ('', 'camp_default')) ORDER BY f.is_active DESC, c.id LIMIT 1");
                $st->execute([$wsId]);
                $id = (int)($st->fetchColumn() ?: 0);
                if ($id) $title = null; // não troca o nome que a equipe deu
            } catch (\PDOException $e) {}
        }
        if ($id) {
            $sets = ['external_campaign_id = ?', 'status = ?', 'updated_at = CURRENT_TIMESTAMP'];
            $vals = [$extId, $status];
            if ($title !== null) { $sets[] = 'title = ?'; $vals[] = $title; }
            if ($price !== null && $price > 0) { $sets[] = 'ticket_price = ?'; $vals[] = $price; }
            $vals[] = $id;
            $this->pdo->prepare('UPDATE campaigns SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
            $action = 'updated';
        } else {
            // Ação que a equipe não ligou a nenhuma campanha: não cria campanha vazia (o comprador cairia na
            // oferta de outra ação). Sem campaign_id na resposta, a rifa não mostra o botão da oferta nela.
            return ['status' => 'ignored', 'event' => $event, 'received_event' => $received, 'raffle_campaign_id' => $extId,
                'reason' => 'ação ainda não usada no upScale: a equipe liga a campanha pelo painel'];
        }
        // Vendas da ação que chegaram antes da campanha existir passam a contar nela.
        try {
            $this->pdo->prepare('UPDATE raffle_sales SET campaign_id = ? WHERE workspace_id = ? AND product_id = ? AND campaign_id IS NULL')->execute([$id, $wsId, $extId]);
        } catch (\PDOException $e) {}
        return ['status' => 'success', 'event' => $event, 'received_event' => $received, 'campaign' => $action, 'campaign_id' => $id, 'raffle_campaign_id' => $extId];
    }

    /** Onde estão os dados do pedido: data, order, payload, pedido ou a própria raiz. */
    public static function dataOf(array $payload): array
    {
        foreach (['data', 'payload', 'pedido', 'body'] as $k) {
            if (is_array($payload[$k] ?? null) && !array_is_list($payload[$k])) {
                $d = $payload[$k];
                // data.object / data.order (formato de alguns gateways)
                if (is_array($d['object'] ?? null)) return $d['object'] + $d;
                return $d;
            }
        }
        if (is_array($payload['order'] ?? null)) return $payload['order'] + ['order' => $payload['order']];
        return $payload;
    }

    /** Nome do evento como veio (corpo ou cabeçalho), antes de normalizar. */
    public static function rawEventName(array $payload, array $data, string $headerEvent = ''): string
    {
        foreach (['event', 'evento', 'type', 'event_type', 'eventType', 'event_name', 'eventName', 'topic', 'action', 'trigger', 'webhook_event', 'name'] as $k) {
            foreach ([$payload, $data] as $src) {
                $v = $src[$k] ?? null;
                if (!is_string($v) || trim($v) === '' || strlen($v) > 80) $v = is_array($v) ? $v : null;
                // "name" e "type" também podem ser o nome do comprador ou o tipo do produto: só valem com cara de evento.
                if (is_string($v) && in_array($k, ['name', 'type', 'action'], true) && !preg_match('/^[A-Za-z]+[._:\/][A-Za-z_.:\/]+$|^[A-Za-z]+_[A-Za-z_]+$|^[a-z]+[A-Z][A-Za-z]+$|^(?i:test|teste|ping)$/', trim($v))) $v = null;
                if (is_string($v)) return trim($v);
                if (is_array($v) && is_string($v['name'] ?? null)) return trim($v['name']);
            }
        }
        return trim($headerEvent);
    }

    /**
     * Normaliza o nome do evento: "ORDER_PAID", "order:paid", "orderPaid", "order/paid", "pedido.pago",
     * "order.created", "order.approved"... → order.create | order.paid | order.expired | user.create.
     */
    public static function normalizeEvent(string $name): string
    {
        $n = trim($name);
        if ($n === '') return '';
        $n = preg_replace('/([a-z])([A-Z])/', '$1.$2', $n);
        $n = strtolower($n);
        $n = preg_replace('/[^a-z0-9]+/', '.', $n);
        $n = trim($n, '.');
        if (in_array($n, ['test', 'teste', 'ping', 'webhook.test', 'test.webhook', 'webhook.teste'], true)) return 'test';
        $parts = explode('.', $n);
        $subject = $parts[0] ?? '';
        $verb = implode('.', array_slice($parts, 1));
        $isOrder = in_array($subject, ['order', 'orders', 'pedido', 'pedidos', 'compra', 'payment', 'pagamento', 'sale', 'venda'], true);
        $isUser = in_array($subject, ['user', 'users', 'usuario', 'customer', 'cliente'], true);
        $isCampaign = in_array($subject, ['campaign', 'campaigns', 'campanha', 'product', 'produto', 'acao', 'rifa', 'raffle'], true);
        $isIntegration = in_array($subject, ['integration', 'integracao', 'app', 'webhook'], true);
        if ($isIntegration && in_array($verb, ['activated', 'active', 'activate', 'ativada', 'ativado', 'ativar', 'enabled', 'installed', 'connected'], true)) return 'integration.activated';
        if ($isCampaign && in_array($verb, ['create', 'created', 'criada', 'criado', 'new', 'nova', 'published', 'publicada', 'sync', 'synced'], true)) return 'campaign.create';
        if ($isCampaign && in_array($verb, ['update', 'updated', 'atualizada', 'atualizado', 'edited', 'changed', 'finished', 'ended', 'encerrada', 'closed'], true)) return 'campaign.update';
        $paid = ['paid', 'pago', 'approved', 'aprovado', 'completed', 'confirmed', 'confirmado', 'payed', 'payment.approved', 'status.paid', 'succeeded'];
        $created = ['create', 'created', 'criado', 'novo', 'new', 'pending', 'pendente', 'generated', 'gerado'];
        $expired = ['expired', 'expire', 'expirado', 'canceled', 'cancelled', 'cancelado', 'refused', 'recusado'];
        if ($isOrder && in_array($verb, $paid, true)) return 'order.paid';
        if ($isOrder && in_array($verb, $created, true)) return 'order.create';
        if ($isOrder && in_array($verb, $expired, true)) return 'order.expired';
        if ($isUser && in_array($verb, $created, true)) return 'user.create';
        return $n;
    }

    /** Sem nome de evento: o status do pedido diz o que aconteceu. */
    public static function eventFromStatus(array $data): string
    {
        $st = $data['status'] ?? $data['payment_status'] ?? ($data['order']['status'] ?? null);
        if (!is_string($st) || $st === '') return '';
        $ev = self::normalizeEvent('order.' . $st);
        return in_array($ev, self::EVENTS, true) ? $ev : '';
    }

    /** Liga a venda à campanha do cliente: primeiro pelo id da ação na rifa, depois pelo título. */
    private function campaignFor(int $wsId, ?string $productId, ?string $title): ?int
    {
        if ($productId !== null) {
            $st = $this->pdo->prepare('SELECT id FROM campaigns WHERE workspace_id = ? AND external_campaign_id = ? LIMIT 1');
            $st->execute([$wsId, $productId]);
            if ($id = $st->fetchColumn()) return (int)$id;
        }
        if ($title !== null) {
            $st = $this->pdo->prepare('SELECT id FROM campaigns WHERE workspace_id = ? AND LOWER(title) = LOWER(?) LIMIT 1');
            $st->execute([$wsId, $title]);
            if ($id = $st->fetchColumn()) return (int)$id;
        }
        return null;
    }

    private static function str(mixed $v, int $max): ?string
    {
        if ($v === null || is_array($v)) return null;
        $s = trim((string)$v);
        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function money(mixed $v): float
    {
        if (is_string($v)) $v = str_replace(',', '.', preg_replace('/[^\d,.\-]/', '', $v));
        return round((float)$v, 2);
    }
}
