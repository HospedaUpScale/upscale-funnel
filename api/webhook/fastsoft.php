<?php
// ==============================================================================
// upScale — Aviso de pagamento da FastSoft Brasil (postbackUrl)
// URL: /api/webhook/fastsoft.php?ws={id do cliente}&k={chave do aviso}
//
// A FastSoft não assina o aviso. Por isso:
//  1) o "k" (HMAC da chave secreta do cliente) prova que o endereço é deste cliente;
//  2) o corpo só nos diz QUAL transação mudou — o status e o valor são sempre
//     reconsultados na própria FastSoft antes de liberar as cotas.
// Responde 200 sempre que o aviso foi entendido, para a FastSoft não reenviar à toa.
// ==============================================================================

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');

require_once __DIR__ . '/../../src/autoload.php';
$config = require __DIR__ . '/../../config/config.php';

use App\Database\Connection;
use App\Pix\FastSoftGateway;
use App\Pix\FastSoftSync;
use App\Pix\GatewayException;
use App\Pix\GatewayFactory;
use App\Repositories\WorkspaceRepository;

function fastsoft_out(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    fastsoft_out(200, ['status' => 'ok', 'service' => 'upscale-fastsoft-postback']);
}

$wsId = (int)($_GET['ws'] ?? 0);
$key  = (string)($_GET['k'] ?? '');
$pdo  = Connection::make();
$ws   = $wsId > 0 ? (new WorkspaceRepository($pdo))->findById($wsId) : null;
$creds = $ws && is_array($ws->gatewayCredentials) ? $ws->gatewayCredentials : [];
$secret = (string)($creds['secret_key'] ?? '');

if (!$ws || strtolower((string)$ws->gatewayProvider) !== FastSoftGateway::PROVIDER || $secret === ''
    || !hash_equals(GatewayFactory::postbackKey($wsId, $secret), $key)) {
    fastsoft_out(401, ['status' => 'error', 'message' => 'Aviso não autorizado.']);
}

$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) fastsoft_out(400, ['status' => 'error', 'message' => 'Corpo inválido.']);

$data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
$gwTxId = (string)($data['id'] ?? $payload['objectId'] ?? '');
if ($gwTxId === '') fastsoft_out(400, ['status' => 'error', 'message' => 'Transação não informada.']);

$st = $pdo->prepare("SELECT t.* FROM transactions t JOIN orders o ON o.id = t.order_id
                     WHERE t.gateway = ? AND t.gateway_tx_id = ? AND o.workspace_id = ? LIMIT 1");
$st->execute([FastSoftGateway::PROVIDER, $gwTxId, $wsId]);
$tx = $st->fetch(PDO::FETCH_ASSOC);
if (!$tx) {
    // Cobrança que não nasceu no upScale (ou de outro cliente): ignora sem erro.
    fastsoft_out(200, ['status' => 'ignored', 'message' => 'Transação não pertence ao upScale.']);
}

try {
    // Espera curta: se a FastSoft não responder a conferência, o aviso volta 503 e ela reenvia.
    $gateway = \App\Pix\GatewayFactory::quickFastSoft($creds);
    $r = FastSoftSync::sync($pdo, $config, $gateway, $tx, 'fastsoft_webhook');
} catch (GatewayException $e) {
    \App\Errors\Recorder::server($pdo, $wsId, 'gateway_query', 'FastSoft: falha ao reconsultar o pagamento — ' . $e->getMessage(), ['transaction_id' => (int)$tx['id']], 'tx:' . $tx['id']);
    // 503 faz a FastSoft tentar de novo mais tarde.
    fastsoft_out(503, ['status' => 'retry', 'message' => 'Não foi possível confirmar agora.']);
}

if (($r['reason'] ?? '') === 'amount_mismatch') {
    \App\Errors\Recorder::server($pdo, $wsId, 'pix_error', 'FastSoft: valor pago menor que o da cobrança — cotas não liberadas', ['transaction_id' => (int)$tx['id']], 'tx:' . $tx['id']);
}

fastsoft_out(200, ['status' => 'success', 'transaction_status' => $r['status'], 'settled' => $r['settled']]);
