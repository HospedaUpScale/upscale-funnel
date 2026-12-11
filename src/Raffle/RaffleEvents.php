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
    public const EVENTS = ['order.create', 'order.paid', 'order.expired', 'user.create'];

    public function __construct(private PDO $pdo, private string $provider = 'sorteamos', private string $secret = '') {}

    /** @return array{status:string, event:string, order_id?:string, sale_status?:string, campaign_id?:int|null, reason?:string} */
    public function handle(int $wsId, array $payload, string $headerEvent = ''): array
    {
        $event = strtolower(trim((string)($payload['event'] ?? $payload['type'] ?? $payload['name'] ?? $headerEvent)));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        if ($event === '' || !in_array($event, self::EVENTS, true)) {
            return ['status' => 'ignored', 'event' => $event, 'reason' => 'evento não usado pelo upScale'];
        }
        if ($event === 'user.create') {
            return ['status' => 'ignored', 'event' => $event, 'reason' => 'cadastro de comprador não é guardado'];
        }

        $orderId = trim((string)($data['id'] ?? $data['order_id'] ?? $data['orderId'] ?? ''));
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
