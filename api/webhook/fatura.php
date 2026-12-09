<?php
/**
 * Aviso do gateway de Pix da upScale para as FATURAS dos clientes (frente 9).
 * POST /api/webhook/fatura.php — cobrança dinâmica criada por App\Billing\InvoicePix.
 *
 * Autenticação obrigatória: HMAC-SHA256 do corpo com o segredo (X-Signature / X-Hub-Signature-256 /
 * X-Webhook-Signature) ou o próprio segredo como token (Authorization: Bearer, X-Webhook-Token,
 * asaas-access-token, ?token=, ?hmac=). Segredo: gateway_credentials.webhook_secret do workspace
 * da upScale ou INVOICE_PIX_WEBHOOK_SECRET. Sem segredo configurado, nada é processado.
 * Idempotente: o mesmo aviso repetido não dá baixa duas vezes.
 */

require_once __DIR__ . '/../../src/autoload.php';
$config = require __DIR__ . '/../../config/config.php';

use App\Billing\InvoicePix;
use App\Database\Connection;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = function (int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $reply(405, ['status' => 'error', 'message' => 'Use POST.']);
}

try {
    $pdo = Connection::make();
} catch (\Throwable $e) {
    $reply(503, ['status' => 'error', 'message' => 'Banco indisponível.']);
}

$secret = InvoicePix::webhookSecret($pdo, $config);
if ($secret === '') {
    $reply(503, ['status' => 'error', 'message' => 'Aviso de Pix da fatura não configurado.']);
}

$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 200000) $reply(413, ['status' => 'error', 'message' => 'Aviso grande demais.']);

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) $headers[str_replace('_', '-', substr($k, 5))] = (string)$v;
}
if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && empty($headers['AUTHORIZATION'])) $headers['AUTHORIZATION'] = (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];

if (!InvoicePix::verifyNotice($secret, $raw, $headers, $_GET)) {
    $reply(401, ['status' => 'error', 'message' => 'Assinatura inválida.']);
}

$payload = json_decode($raw, true);
if (!is_array($payload)) $payload = $_POST ?: [];

try {
    $res = InvoicePix::handleNotice($pdo, $payload);
} catch (\Throwable $e) {
    error_log('[webhook/fatura] ' . $e->getMessage());
    $reply(500, ['status' => 'error', 'message' => 'Falha ao processar o aviso.']);
}

@file_put_contents(\App\Support\LogPath::file('invoice-pix.log'), json_encode([
    'at' => gmdate('c'), 'ip' => \App\Security\ClientIp::get(), 'result' => $res['status'], 'invoice_id' => $res['invoice_id'] ?? null,
    'ids' => InvoicePix::noticeIds($payload),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);

$reply($res['code'], ['status' => $res['status']] + (isset($res['invoice_id']) && $res['code'] === 200 ? ['invoice_id' => $res['invoice_id']] : []));
