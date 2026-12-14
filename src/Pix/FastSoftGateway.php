<?php
declare(strict_types=1);

namespace App\Pix;

use App\Pix\QrCode\SvgQrEncoder;
use App\Tenancy\Workspace;

/**
 * Gateway FastSoft Brasil (https://developers.fastsoftbrasil.com).
 *
 * - Base: https://api.fastsoftbrasil.com
 * - Autenticação: Authorization: Basic base64("x:" + SECRET_KEY)
 * - Criar cobrança: POST /api/user/transactions  { amount, paymentMethod: "PIX", customer, items, pix, postbackUrl, metadata }
 * - Consultar:      GET  /api/user/transactions/{id}
 * - Aviso (postback): POST no postbackUrl com { type: "transaction", objectId, data: { id, status, amount, pix{qrcode,…}, paidAt, … } }
 *
 * Valores: a FastSoft trabalha com inteiros (centavos). O aviso não é assinado, por isso o upScale
 * nunca confia no corpo do aviso: sempre consulta a transação na FastSoft antes de dar baixa.
 *
 * Credenciais do workspace (gateway_credentials): { "secret_key": "sk_…", "amount_unit": "cents" }
 */
class FastSoftGateway implements PixGatewayInterface
{
    public const PROVIDER = 'fastsoft';
    public const BASE_URL = 'https://api.fastsoftbrasil.com';

    /** @var callable|null Para testes: fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string} */
    public static $transport = null;

    private string $secretKey;
    private string $baseUrl;
    private bool $cents;
    private int $expiryMinutes;
    private string $postbackUrl;
    /** Espera máxima por resposta (s). Rotinas de fundo: 12. Requisições do comprador: menos (ver GatewayFactory). */
    private int $timeout;
    /** Tentativas de uma consulta (GET). Na requisição do comprador, 1: a próxima rodada tenta de novo. */
    private int $getTries;

    public function __construct(array $credentials, array $options = [])
    {
        $this->secretKey = trim((string)($credentials['secret_key'] ?? ''));
        if ($this->secretKey === '') throw new \InvalidArgumentException('FastSoft: chave secreta não configurada.');
        $this->baseUrl = rtrim((string)($credentials['base_url'] ?? $options['base_url'] ?? self::BASE_URL), '/');
        $this->cents = ($credentials['amount_unit'] ?? 'cents') !== 'reais';
        $this->expiryMinutes = (int)($options['expiry_minutes'] ?? 15);
        $this->postbackUrl = (string)($options['postback_url'] ?? '');
        $this->timeout = max(2, (int)($options['timeout'] ?? 12));
        $this->getTries = max(1, (int)($options['get_tries'] ?? 3));
    }

    public function createCharge(
        Workspace $workspace,
        int $orderId,
        float $amount,
        string $description,
        ?string $customerCpf = null,
        ?string $customerName = null,
        array $customer = []
    ): PixCharge {
        $value = $this->toApi($amount);
        $cpf = preg_replace('/\D/', '', (string)($customerCpf ?? $customer['cpf'] ?? ''));
        $phone = preg_replace('/\D/', '', (string)($customer['phone'] ?? ''));
        $email = trim((string)($customer['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // A FastSoft pede e-mail do comprador; a rifa nem sempre manda. Endereço técnico por pedido.
            $email = 'comprador+' . $orderId . '@upscalefunnel.site';
        }
        $name = trim((string)($customerName ?? $customer['name'] ?? '')) ?: 'Comprador';
        $externalRef = 'ups-' . $workspace->id . '-' . $orderId . '-' . bin2hex(random_bytes(3));

        $body = [
            'amount'        => $value,
            'paymentMethod' => 'PIX',
            'customer'      => array_filter([
                'name'     => mb_substr($name, 0, 120),
                'email'    => $email,
                'phone'    => $phone ?: null,
                'document' => $cpf !== '' ? ['number' => $cpf, 'type' => strlen($cpf) > 11 ? 'CNPJ' : 'CPF'] : null,
            ], fn($v) => $v !== null),
            'items' => [[
                'title'       => mb_substr($description !== '' ? $description : 'Oferta', 0, 120),
                'unitPrice'   => $value,
                'quantity'    => 1,
                'tangible'    => false,
                'externalRef' => 'order-' . $orderId,
            ]],
            'pix'      => ['expiresInDays' => 1],
            'metadata' => ['upscale_order_id' => (string)$orderId, 'workspace_id' => (string)$workspace->id, 'external_ref' => $externalRef],
        ];
        if ($this->postbackUrl !== '') $body['postbackUrl'] = $this->postbackUrl;

        [$code, $raw] = $this->request('POST', '/api/user/transactions', $body);
        $data = json_decode($raw, true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $msg = is_array($data) ? (string)($data['message'] ?? $data['error'] ?? '') : '';
            if (is_array($msg)) $msg = implode('; ', $msg);
            throw new GatewayException('FastSoft recusou a cobrança (HTTP ' . $code . ')' . ($msg !== '' ? ': ' . $msg : '.'), $code);
        }
        $tx = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
        $id = (string)($tx['id'] ?? $tx['objectId'] ?? '');
        $copy = (string)($tx['pix']['qrcode'] ?? $tx['pix']['qrCode'] ?? $tx['pix']['copyPaste'] ?? '');
        if ($id === '' || $copy === '') {
            throw new GatewayException('FastSoft respondeu sem o código Pix.', 502);
        }
        // Validade mostrada ao comprador: a do upScale (15 min), nunca depois da do gateway.
        $local = time() + $this->expiryMinutes * 60;
        $gw = !empty($tx['pix']['expirationDate']) ? strtotime((string)$tx['pix']['expirationDate']) : false;
        $expires = ($gw && $gw > time()) ? min($local, $gw) : $local;

        return new PixCharge(
            gatewayTxId: $id,
            copyPaste: $copy,
            qrBase64: SvgQrEncoder::encode($copy, 280),
            expiresAt: date('Y-m-d H:i:s', $expires),
            amount: $amount,
            mockAutoConfirmAt: null
        );
    }

    /** Status normalizado do upScale: paid | pending | expired | failed | refunded. */
    public function getStatus(string $gatewayTxId): string
    {
        $tx = $this->fetch($gatewayTxId);
        return $tx ? self::normalize((string)($tx['status'] ?? '')) : 'pending';
    }

    /** Transação como a FastSoft devolve (ou null se não achou). */
    public function fetch(string $gatewayTxId): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_\-]{6,80}$/', $gatewayTxId)) return null;
        [$code, $raw] = $this->request('GET', '/api/user/transactions/' . rawurlencode($gatewayTxId));
        if ($code === 404) return null;
        $data = json_decode($raw, true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            throw new GatewayException('FastSoft não respondeu a consulta (HTTP ' . $code . ').', $code);
        }
        return isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
    }

    /** Confere a chave: lista transações (não cria nada). */
    public function ping(): bool
    {
        return $this->probe()['ok'];
    }

    /**
     * Teste da chave com o motivo: ok, código HTTP e a mensagem da API (sem dados sensíveis).
     * @return array{ok:bool, code:int, message:string}
     */
    public function probe(): array
    {
        [$code, $raw] = $this->request('GET', '/api/user/transactions');
        $data = json_decode($raw, true);
        $msg = '';
        if (is_array($data)) {
            $m = $data['message'] ?? $data['error'] ?? $data['detail'] ?? '';
            $msg = is_array($m) ? implode('; ', array_map('strval', $m)) : (string)$m;
        } elseif (trim($raw) !== '') {
            $msg = trim(strip_tags($raw));
        }
        return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'message' => mb_substr($msg, 0, 160)];
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /** Valor pago, em reais, de uma transação da FastSoft. */
    public function paidAmount(array $tx): float
    {
        $v = (float)($tx['paidAmount'] ?? $tx['amount'] ?? 0);
        return $this->cents ? round($v / 100, 2) : round($v, 2);
    }

    public static function normalize(string $status): string
    {
        switch (strtoupper($status)) {
            case 'PAID': case 'APPROVED': case 'AUTHORIZED': return 'paid';
            case 'REFUNDED': case 'CHARGEDBACK': case 'IN_PROTEST': return 'refunded';
            case 'CANCELED': case 'CANCELLED': case 'EXPIRED': return 'expired';
            case 'REFUSED': return 'failed';
            default: return 'pending'; // PROCESSING, WAITING_PAYMENT, IN_ANALYSIS
        }
    }

    private function toApi(float $amount): int|float
    {
        return $this->cents ? (int)round($amount * 100) : round($amount, 2);
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . $path;
        $headers = [
            'Authorization: Basic ' . base64_encode('x:' . $this->secretKey),
            'Accept: application/json',
            'User-Agent: upScale/1.0',
        ];
        $json = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        if ($json !== null) $headers[] = 'Content-Type: application/json';
        // Consultas (GET) tentam de novo em falha de rede, HTTP 0 ou 5xx: a FastSoft às vezes não
        // responde a uma consulta isolada. A criação da cobrança (POST) não repete, para não gerar dois Pix.
        $tries = $method === 'GET' ? $this->getTries : 1;
        $last = null;
        // A FastSoft limita consultas (HTTP 429). Depois de um 429, as consultas param por 20 s neste
        // servidor (o aviso volta 503 e a FastSoft reenvia; a tela do comprador tenta na próxima rodada).
        $pauseKey = 'fs-429:' . substr(sha1($this->secretKey), 0, 12);
        if ($method === 'GET' && !is_callable(self::$transport) && self::pausedUntil($pauseKey) > time()) {
            throw new GatewayException('FastSoft pediu para esperar (HTTP 429).', 429);
        }
        for ($i = 1; $i <= $tries; $i++) {
            try {
                [$code, $resp] = is_callable(self::$transport)
                    ? (self::$transport)($method, $url, $headers, $json)
                    : self::curl($method, $url, $headers, $json, $this->timeout);
                if ($code === 429) {
                    if (!is_callable(self::$transport)) self::pause($pauseKey, time() + 20);
                    return [$code, (string)$resp]; // repetir agora só piora o limite
                }
                if ($i < $tries && ($code === 0 || $code >= 500)) {
                    $last = new GatewayException('FastSoft não respondeu (HTTP ' . $code . ').', $code);
                    usleep($i * 300000);
                    continue;
                }
                return [$code, (string)$resp];
            } catch (GatewayException $e) {
                $last = $e;
                if ($i < $tries) usleep($i * 300000);
            }
        }
        throw $last ?? new GatewayException('FastSoft fora do ar.', 0);
    }

    /**
     * Pausa depois de HTTP 429, valendo para todos os containers (banco, App\Support\SharedState);
     * sem banco, em arquivo local como antes.
     */
    private static function pause(string $key, int $until): void
    {
        if (\App\Support\SharedState::available()) {
            try { \App\Support\SharedState::setTime($key, $until); return; } catch (\PDOException $e) {}
        }
        @file_put_contents(sys_get_temp_dir() . '/upscale-' . str_replace(':', '-', $key), (string)$until);
    }

    private static function pausedUntil(string $key): int
    {
        if (\App\Support\SharedState::available()) {
            try { return \App\Support\SharedState::time($key); } catch (\PDOException $e) {}
        }
        $f = sys_get_temp_dir() . '/upscale-' . str_replace(':', '-', $key);
        return is_file($f) ? (int)@file_get_contents($f) : 0;
    }

    /** @return array{0:int,1:string} */
    private static function curl(string $method, string $url, array $headers, ?string $json, int $timeout = 12): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_HTTPHEADER => $headers,
            // Sem sinais: evita o "timed out after 0 milliseconds" do resolvedor de DNS dentro do PHP-FPM.
            CURLOPT_NOSIGNAL => true,
        ]);
        if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false || ($code === 0 && $err !== '')) throw new GatewayException('FastSoft fora do ar: ' . $err, 0);
        return [$code, (string)$resp];
    }
}
