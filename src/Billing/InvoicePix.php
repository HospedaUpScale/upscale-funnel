<?php

namespace App\Billing;

use App\Pix\PixGatewayInterface;
use App\Pix\QrCode\QrEncoder;
use App\Repositories\WorkspaceRepository;
use App\Tenancy\Workspace;
use DateTimeImmutable;
use PDO;

/**
 * Uma cobrança Pix por fatura (tabela pix_charges).
 *
 * - Com gateway configurado para a conta da upScale (workspace super_admin, mesma camada
 *   de src/Pix/ usada nos funis): cobrança dinâmica com txid nosso; o aviso do gateway
 *   chega em /api/webhook/fatura.php, é conferido (HMAC do corpo ou token) e dá baixa
 *   sozinho, uma vez só (idempotente), chamando Billing::markPaid.
 * - Sem gateway: Pix copia e cola estático da chave da upScale, com o identificador da
 *   fatura (UPSFAT{id}) no campo txid, e baixa manual no Financeiro.
 *
 * Qual gateway: variável INVOICE_PIX_GATEWAY ou, sem ela, o gateway_provider do workspace
 * super_admin. "mock" só vale se pedido explicitamente em INVOICE_PIX_GATEWAY (é dinheiro de
 * mentira). O segredo do aviso vem de gateway_credentials.webhook_secret do workspace da
 * upScale ou da variável INVOICE_PIX_WEBHOOK_SECRET. Nada disso aparece em resposta nenhuma.
 */
class InvoicePix
{
    public const STATIC_PROVIDER = 'pix_estatico';
    public const PAID_WORDS = ['paid', 'approved', 'pago', 'concluido', 'concluida', 'completed', 'payment_received', 'received', 'settled', 'confirmed', 'sucesso', 'pix_received', 'pix.received', 'charge.paid', 'payment.confirmed', 'payment_confirmed'];

    /** provedor => fábrica (fn(array $config): PixGatewayInterface). Adaptadores reais se registram aqui. */
    private static array $factories = [];
    /** Gateway forçado (testes): ['provider', 'client', 'secret', 'workspace']. */
    private static ?array $override = null;

    public static function registerGateway(string $provider, callable $factory): void
    {
        self::$factories[strtolower($provider)] = $factory;
    }

    /** Só para testes: força um gateway (ou null para voltar ao normal). */
    public static function useGateway(?PixGatewayInterface $client, string $provider = 'mock', string $secret = '', ?Workspace $workspace = null): void
    {
        self::$override = $client ? ['provider' => $provider, 'client' => $client, 'secret' => $secret, 'workspace' => $workspace] : null;
    }

    /** Gateway da conta da upScale, ou null (Pix estático). Nunca devolve credenciais para fora. */
    public static function gateway(PDO $pdo, array $config): ?array
    {
        if (self::$override) return self::$override;
        $ws = self::upscaleWorkspace($pdo);
        $forced = strtolower(trim((string)getenv('INVOICE_PIX_GATEWAY')));
        $provider = $forced !== '' ? $forced : strtolower((string)($ws->gatewayProvider ?? ''));
        if ($provider === '' || $provider === 'none' || $provider === self::STATIC_PROVIDER) return null;
        if ($provider === 'mock' && $forced !== 'mock') return null;
        $factories = self::$factories + ['mock' => fn(array $c) => new \App\Pix\MockPixGateway($c['pix'] ?? [])];
        if (!isset($factories[$provider]) || !$ws) return null;
        try {
            $client = ($factories[$provider])($config);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$client instanceof PixGatewayInterface) return null;
        $secret = (string)(($ws->gatewayCredentials ?? [])['webhook_secret'] ?? '');
        if ($secret === '') $secret = (string)getenv('INVOICE_PIX_WEBHOOK_SECRET');
        return ['provider' => $provider, 'client' => $client, 'secret' => $secret, 'workspace' => $ws];
    }

    /** Segredo para conferir o aviso do gateway ('' = não configurado). */
    public static function webhookSecret(PDO $pdo, array $config): string
    {
        $g = self::gateway($pdo, $config);
        $s = $g['secret'] ?? '';
        return $s !== '' ? $s : (string)getenv('INVOICE_PIX_WEBHOOK_SECRET');
    }

    private static function upscaleWorkspace(PDO $pdo): ?Workspace
    {
        try {
            foreach ((new WorkspaceRepository($pdo))->all() as $w) {
                if ($w->type === 'super_admin') return $w;
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    // ── Cobrança ──

    public static function charge(PDO $pdo, int $invoiceId): ?array
    {
        $st = $pdo->prepare('SELECT * FROM pix_charges WHERE invoice_id = ?');
        $st->execute([$invoiceId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        return $c ? self::castCharge($c) : null;
    }

    private static function castCharge(array $c): array
    {
        $c['id'] = (int)$c['id'];
        $c['invoice_id'] = (int)$c['invoice_id'];
        $c['amount'] = (float)$c['amount'];
        $c['dynamic'] = $c['provider'] !== self::STATIC_PROVIDER;
        unset($c['notice_payload']);
        return $c;
    }

    /**
     * Garante a cobrança da fatura (cria, ou refaz se o valor mudou / a dinâmica venceu).
     * Fatura paga, cancelada ou zerada: devolve o que houver, sem criar nada.
     */
    public static function ensure(PDO $pdo, array $invoice, array $config = []): ?array
    {
        $id = (int)$invoice['id'];
        $amount = round((float)$invoice['amount'], 2);
        $cur = self::charge($pdo, $id);
        if (in_array($invoice['status'], ['paid', 'cancelled', 'refunded'], true) || $amount <= 0) return $cur;
        if ($cur && $cur['status'] === 'paid') return $cur;
        $now = gmdate('Y-m-d H:i:s');
        if ($cur && abs($cur['amount'] - $amount) < 0.005 && $cur['status'] === 'pending'
            && (!$cur['dynamic'] || empty($cur['expires_at']) || $cur['expires_at'] > gmdate('Y-m-d H:i:s', time() + 300))) {
            return $cur;
        }

        $row = null;
        $gw = self::gateway($pdo, $config);
        if ($gw) {
            try {
                $txid = self::newTxid($id);
                $ws = $gw['workspace'] ?? self::upscaleWorkspace($pdo);
                if ($ws) {
                    $c = $gw['client']->createCharge($ws, $id, $amount, 'Fatura upScale #' . $id);
                    $row = ['provider' => $gw['provider'], 'txid' => $txid, 'gateway_tx_id' => $c->gatewayTxId, 'copy_paste' => $c->copyPaste,
                        'expires_at' => self::utc($c->expiresAt)];
                }
            } catch (\Throwable $e) {
                error_log('[InvoicePix] gateway falhou na fatura #' . $id . ': ' . $e->getMessage());
                $row = null; // cai no estático
            }
        }
        if (!$row) {
            $settings = Billing::settings($pdo);
            $copy = $settings['pix_key'] !== '' ? Billing::pixCopyPaste($settings, $amount, $id) : (string)($invoice['pix_copy_paste'] ?? '');
            if ($copy === '') return $cur; // sem chave Pix cadastrada: a página mostra "fale com seu gestor"
            $row = ['provider' => self::STATIC_PROVIDER, 'txid' => 'UPSFAT' . $id, 'gateway_tx_id' => null, 'copy_paste' => $copy, 'expires_at' => null];
        }

        if ($cur) {
            $pdo->prepare("UPDATE pix_charges SET provider = ?, txid = ?, gateway_tx_id = ?, copy_paste = ?, amount = ?, status = 'pending', expires_at = ?, updated_at = ? WHERE id = ?")
                ->execute([$row['provider'], $row['txid'], $row['gateway_tx_id'], $row['copy_paste'], $amount, $row['expires_at'], $now, $cur['id']]);
        } else {
            $pdo->prepare("INSERT INTO pix_charges (invoice_id, provider, txid, gateway_tx_id, copy_paste, amount, status, expires_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)")
                ->execute([$id, $row['provider'], $row['txid'], $row['gateway_tx_id'], $row['copy_paste'], $amount, $row['expires_at'], $now, $now]);
        }
        return self::charge($pdo, $id);
    }

    /** txid da cobrança dinâmica: 32 caracteres [A-Za-z0-9] (o Bacen aceita 26 a 35). */
    public static function newTxid(int $invoiceId): string
    {
        $base = 'UPSF' . $invoiceId . 'X';
        return $base . substr(bin2hex(random_bytes(16)), 0, 32 - strlen($base));
    }

    public static function qrSvg(string $copyPaste, int $px = 232): string
    {
        return QrEncoder::svg($copyPaste, $px);
    }

    private static function utc(?string $local): ?string
    {
        if (!$local) return null;
        try {
            return (new DateTimeImmutable($local))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return null;
        }
    }

    // ── Aviso do gateway (webhook) ──

    /**
     * Confere o aviso: HMAC-SHA256 do corpo (X-Signature, X-Hub-Signature-256, X-Webhook-Signature,
     * aceita "sha256=" na frente) ou token igual ao segredo (Bearer, X-Webhook-Token,
     * asaas-access-token, ?token=, ?hmac=). Sem segredo configurado, nada passa.
     */
    public static function verifyNotice(string $secret, string $rawBody, array $headers, array $query = []): bool
    {
        if ($secret === '') return false;
        $h = array_change_key_case($headers, CASE_LOWER);
        $expected = hash_hmac('sha256', $rawBody, $secret);
        foreach (['x-signature', 'x-hub-signature-256', 'x-webhook-signature', 'signature'] as $k) {
            $sig = strtolower(trim((string)($h[$k] ?? '')));
            if ($sig === '') continue;
            if (str_starts_with($sig, 'sha256=')) $sig = substr($sig, 7);
            if (hash_equals($expected, $sig)) return true;
        }
        $tokens = [];
        if (preg_match('/Bearer\s+(\S+)/i', (string)($h['authorization'] ?? ''), $m)) $tokens[] = $m[1];
        foreach (['x-webhook-token', 'asaas-access-token', 'x-api-token'] as $k) if (!empty($h[$k])) $tokens[] = (string)$h[$k];
        foreach (['token', 'hmac'] as $k) if (!empty($query[$k]) && is_string($query[$k])) $tokens[] = $query[$k];
        foreach ($tokens as $t) if (hash_equals($secret, trim($t))) return true;
        return false;
    }

    /** Identificadores possíveis do aviso (padrão Bacen "pix":[{txid}] e formatos dos gateways). */
    public static function noticeIds(array $p): array
    {
        $ids = [];
        foreach ((array)($p['pix'] ?? []) as $px) if (is_array($px) && !empty($px['txid'])) $ids[] = $px['txid'];
        foreach ([['txid'], ['gateway_tx_id'], ['data', 'txid'], ['data', 'id'], ['payment', 'id'], ['charge', 'id'], ['charge', 'correlationID'], ['id'],
            ['external_reference'], ['external_id'], ['payment', 'externalReference'], ['data', 'external_id']] as $path) {
            $v = $p;
            foreach ($path as $k) $v = is_array($v) ? ($v[$k] ?? null) : null;
            if (is_scalar($v) && (string)$v !== '') $ids[] = (string)$v;
        }
        return array_values(array_unique(array_map(fn($s) => mb_substr(trim((string)$s), 0, 120), $ids)));
    }

    public static function noticeIsPaid(array $p): bool
    {
        foreach ((array)($p['pix'] ?? []) as $px) if (is_array($px) && !empty($px['endToEndId'])) return true;
        $s = $p['status'] ?? $p['payment']['status'] ?? $p['data']['status'] ?? $p['charge']['status'] ?? $p['event'] ?? $p['type'] ?? '';
        return is_scalar($s) && in_array(strtolower(trim((string)$s)), self::PAID_WORDS, true);
    }

    public static function noticeAmount(array $p): ?float
    {
        foreach ((array)($p['pix'] ?? []) as $px) if (is_array($px) && isset($px['valor'])) return (float)$px['valor'];
        foreach ([['amount'], ['value'], ['valor'], ['payment', 'value'], ['data', 'amount'], ['charge', 'value']] as $path) {
            $v = $p;
            foreach ($path as $k) $v = is_array($v) ? ($v[$k] ?? null) : null;
            if (is_numeric($v)) return (float)$v;
        }
        return null;
    }

    /**
     * Processa um aviso já autenticado. Idempotente: a baixa acontece uma vez só.
     * @return array{code:int, status:string, invoice_id?:int}
     */
    public static function handleNotice(PDO $pdo, array $payload): array
    {
        $ids = self::noticeIds($payload);
        if (!$ids) return ['code' => 400, 'status' => 'no_identifier'];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT * FROM pix_charges WHERE provider <> ? AND (txid IN ($in) OR gateway_tx_id IN ($in)) LIMIT 1");
        $st->execute(array_merge([self::STATIC_PROVIDER], $ids, $ids));
        $charge = $st->fetch(PDO::FETCH_ASSOC);
        if (!$charge) return ['code' => 404, 'status' => 'not_found'];
        $invoiceId = (int)$charge['invoice_id'];
        if ($charge['status'] === 'paid') return ['code' => 200, 'status' => 'already_paid', 'invoice_id' => $invoiceId];
        if (!self::noticeIsPaid($payload)) return ['code' => 200, 'status' => 'ignored', 'invoice_id' => $invoiceId];
        $paidAmount = self::noticeAmount($payload);
        if ($paidAmount !== null && $paidAmount + 0.005 < (float)$charge['amount']) {
            return ['code' => 422, 'status' => 'amount_mismatch', 'invoice_id' => $invoiceId];
        }
        $now = gmdate('Y-m-d H:i:s');
        $json = mb_substr(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 0, 60000);
        $up = $pdo->prepare("UPDATE pix_charges SET status = 'paid', paid_at = ?, notice_payload = ?, updated_at = ? WHERE id = ? AND status <> 'paid'");
        $up->execute([$now, $json, $now, (int)$charge['id']]);
        if ($up->rowCount() !== 1) return ['code' => 200, 'status' => 'already_paid', 'invoice_id' => $invoiceId];
        self::markInvoicePaid($pdo, $invoiceId, 'pix_auto', ['tx_id' => $charge['txid'], 'note' => 'Pix ' . $charge['provider'], 'provider' => $charge['provider'], 'amount' => $paidAmount ?? (float)$charge['amount']]);
        return ['code' => 200, 'status' => 'paid', 'invoice_id' => $invoiceId];
    }

    /**
     * Baixa da fatura: Billing::markPaid (frente 8) quando existir; senão setStatus('paid').
     * Registra o evento "paga" uma vez e fecha a cobrança Pix.
     */
    public static function markInvoicePaid(PDO $pdo, int $invoiceId, string $source, array $meta = []): void
    {
        $inv = Billing::invoice($pdo, $invoiceId);
        if (!$inv) return;
        if (in_array($inv['status'], ['cancelled', 'refunded'], true)) return;
        if ($inv['status'] !== 'paid') {
            if (method_exists(Billing::class, 'markPaid')) {
                Billing::markPaid($pdo, $invoiceId, $source, $meta);
            } else {
                Billing::setStatus($pdo, $invoiceId, 'paid');
            }
        }
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare("UPDATE pix_charges SET status = 'paid', paid_at = COALESCE(paid_at, ?), updated_at = ? WHERE invoice_id = ? AND status <> 'paid'")
            ->execute([$now, $now, $invoiceId]);
        if (!InvoiceReport::hasEvent($pdo, $invoiceId, 'paid')) {
            InvoiceReport::logEvent($pdo, $invoiceId, 'paid', ['source' => $source] + $meta);
        }
    }
}
