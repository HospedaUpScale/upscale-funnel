<?php

// ==============================================================================
// upScale Media Network - Webhook Receiver Universal de Pagamento Pix
// ==============================================================================
// Lê avisos em vários formatos (Infopago, Mercado Pago, Asaas, Efí, EzzePay, SuitPay, rifas),
// mas só dá baixa em Pix de teste (gateway de demonstração). Nenhum desses gateways está
// integrado para gerar cobrança; Pix real (FastSoft) é sempre conferido direto no gateway.
// ==============================================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Webhook-Token, X-Signature');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

use App\Database\Connection;
use App\Repositories\ConversionEventRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\OfferRepository;
use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;
use App\Repositories\WorkspaceRepository;
use App\Security\WebhookAuth;

$pdo = Connection::make();
$webhookAuth = new WebhookAuth(new WorkspaceRepository($pdo), (string) ($config['webhook_secret'] ?? ''));
$txRepo = new TransactionRepository($pdo);
$orderRepo = new OrderRepository($pdo);
$eventRepo = new ConversionEventRepository($pdo);
$customerRepo = new CustomerRepository($pdo);
$offerRepo = new OfferRepository($pdo);

// 1. Healthcheck se for GET (os logs de webhook não são mais expostos publicamente)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'status'             => 'online',
        'service'            => 'upScale Media Network Pix Webhook Gateway',
        'endpoint'           => '/api/webhook.php',
        'methods_accepted'   => ['POST'],
        // Aceita vários formatos de aviso, mas só dá baixa em Pix de teste (gateway de demonstração).
        // Pix real é confirmado pelo próprio gateway (FastSoft: /api/webhook/fastsoft.php).
        'confirms'           => 'Somente Pix de teste. Pix de gateway real é conferido direto no gateway.',
        'timestamp'          => date('c'),
        'instructions'       => 'Envie um HTTP POST autenticado (Authorization: Bearer <token>, X-Webhook-Token ou ?token=) com payload JSON contendo o status de pagamento e o identificador (txid, order_id ou id).'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Método não permitido. Utilize POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 1.1 Autenticação obrigatória: sem token, nada é processado.
$webhookToken = WebhookAuth::extractToken();
if ($webhookToken === '') {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Token de webhook ausente.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Leitura do Payload Bruto
$rawInput = file_get_contents('php://input');
$payload = json_decode($rawInput, true);

if (!is_array($payload)) {
    // Tenta ler form-data se não for JSON puro
    $payload = !empty($_POST) ? $_POST : [];
}

$clientIp = \App\Security\ClientIp::get();

// 3. Auditoria em arquivo de logs (sem tokens e com CPF mascarado)
function webhook_redact(mixed $data): mixed
{
    if (!is_array($data)) {
        return $data;
    }
    foreach ($data as $key => $value) {
        $k = strtolower((string) $key);
        if (in_array($k, ['token', 'api_token', 'access_token', 'secret', 'password'], true)) {
            $data[$key] = '[removido]';
        } elseif (in_array($k, ['cpf', 'document', 'documento', 'cpf_cnpj', 'tax_id'], true) && is_scalar($value)) {
            $digits = preg_replace('/\D/', '', (string) $value);
            $data[$key] = $digits === '' ? '' : str_repeat('*', max(0, strlen($digits) - 2)) . substr($digits, -2);
        } else {
            $data[$key] = webhook_redact($value);
        }
    }
    return $data;
}

$logEntry = [
    'timestamp' => date('Y-m-d H:i:s'),
    'ip'        => $clientIp,
    'method'    => $_SERVER['REQUEST_METHOD'],
    'query'     => webhook_redact($_GET),
    'headers'   => [
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'signature'  => $_SERVER['HTTP_X_SIGNATURE'] ?? $_SERVER['HTTP_SIGNATURE'] ?? '',
        'has_token'  => true,
    ],
    'payload'   => webhook_redact($payload)
];


// 3.1 Token precisa ser o segredo global ou o token de API de algum workspace ativo.
if (!$webhookAuth->isGlobalSecret($webhookToken) && !$webhookAuth->workspaceForToken($webhookToken)) {
    \App\Errors\Recorder::server($pdo, null, 'webhook_refused', 'Aviso de pagamento com token de webhook inválido', ['http_status' => 401]); // Central de erros
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Token de webhook inválido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3.2 Só chamadas autenticadas entram no log (fora do webroot): sem token válido, nada é gravado em disco.
@file_put_contents(\App\Support\LogPath::file('webhooks.log'), json_encode($logEntry, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);

// 4. Extração Inteligente de Identificadores e Status
$txid = $payload['txid'] 
    ?? $payload['gateway_tx_id'] 
    ?? $payload['payment']['id'] 
    ?? $payload['data']['id'] 
    ?? $payload['id'] 
    ?? $_GET['txid'] 
    ?? null;

$externalOrderId = $payload['order_id'] 
    ?? $payload['pedido_id'] 
    ?? $payload['external_reference'] 
    ?? $payload['external_id'] 
    ?? $payload['payment']['externalReference'] 
    ?? $_GET['order_id'] 
    ?? null;

// O status precisa vir explícito: ausência de status NUNCA é tratada como pagamento.
$statusString = strtolower(trim((string)(
    $payload['status']
    ?? $payload['payment']['status']
    ?? $payload['situacao']
    ?? $payload['event']
    ?? $payload['action']
    ?? ''
)));

// Termos que confirmam pagamento — comparação exata, para que "unpaid" ou "nao_pago"
// não sejam confundidos com "paid"/"pago". "payment.updated" não confirma pagamento
// (pode ser estorno ou cancelamento), por isso não está na lista.
$paidKeywords = [
    'paid', 'approved', 'pago', 'concluido', 'completed',
    'payment_received', 'settled',
    'confirmed', 'sucesso', 'pix_received', 'pix.received'
];

$isPaid = in_array($statusString, $paidKeywords, true);

// 5. Localização da Transação e do Pedido no Banco
$transaction = null;
$order = null;

if (!empty($txid)) {
    $transaction = $txRepo->findByGatewayTxId((string)$txid);
    if (!$transaction && is_numeric($txid)) {
        $transaction = $txRepo->find((int)$txid);
    }
}

if (!$transaction && !empty($externalOrderId)) {
    $order = $orderRepo->findByExternalOrderId((string)$externalOrderId);
    if (!$order && is_numeric($externalOrderId)) {
        $order = $orderRepo->find((int)$externalOrderId);
    }
    if ($order) {
        $transaction = $txRepo->findByOrderId((int)$order['id']);
    }
}

// Se encontrou transação mas não o pedido, carrega o pedido
if ($transaction && !$order) {
    $order = $orderRepo->find((int)$transaction['order_id']);
}

// Se não localizou nem por txid nem por order_id — ou o token não pertence ao workspace
// do pedido — devolve 404 (mesma resposta, para não revelar pedidos de outros clientes).
if (!$transaction || !$order
    || !$webhookAuth->authorizesWorkspace($webhookToken, (int) $order['workspace_id'])) {
    \App\Errors\Recorder::server($pdo, $webhookAuth->workspaceForToken($webhookToken)?->id, 'webhook_refused', 'Aviso de pagamento para pedido não encontrado', ['http_status' => 404, 'txid' => is_scalar($txid) ? (string)$txid : null, 'pedido' => is_scalar($externalOrderId) ? (string)$externalOrderId : null], is_scalar($txid) ? (string)$txid : null); // Central de erros
    http_response_code(404);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Nenhuma transação ou pedido correspondente localizado no sistema.',
        'searched_identifiers' => [
            'txid'              => $txid,
            'external_order_id' => $externalOrderId
        ]
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// 6. Processamento da Liquidação se Confirmado
$workspaceId = (int)$order['workspace_id'];

if ($isPaid) {
    // 6.1 Se já estiver pago, retorna idempotente com sucesso
    if ($transaction['status'] === 'paid') {
        echo json_encode([
            'status'         => 'success',
            'message'        => 'Pagamento já processado anteriormente (idempotente).',
            'order_id'       => (int)$order['id'],
            'transaction_id' => (int)$transaction['id'],
            'settled_at'     => $transaction['paid_at']
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 6.2 Pix de gateway real: este aviso NÃO dá baixa. O token aceito aqui é o mesmo que a rifa usa;
    // sem esta trava, quem tivesse o token marcaria como pago um Pix real que ninguém pagou.
    // A baixa de um Pix real só acontece quando o próprio gateway confirma o pagamento e o valor.
    if (!\App\Support\PixTestMode::isTestTransaction($transaction)) {
        $gw = strtolower((string)($transaction['gateway'] ?? ''));
        if ($gw === \App\Pix\FastSoftGateway::PROVIDER) {
            $wsRow = (new WorkspaceRepository($pdo))->findById($workspaceId);
            $creds = $wsRow && is_array($wsRow->gatewayCredentials) ? $wsRow->gatewayCredentials : [];
            if (!empty($creds['secret_key'])) {
                try {
                    // Só pergunta à FastSoft: o status e o valor vêm de lá, nunca do corpo deste aviso.
                    $r = \App\Pix\FastSoftSync::sync($pdo, $config, new \App\Pix\FastSoftGateway($creds), $transaction, 'webhook_recheck');
                    echo json_encode([
                        'status'             => $r['status'] === 'paid' ? 'success' : 'ignored',
                        'message'            => 'Pix de gateway real: status conferido direto no gateway.',
                        'order_id'           => (int)$order['id'],
                        'transaction_id'     => (int)$transaction['id'],
                        'transaction_status' => $r['status'],
                        'settled'            => $r['settled'],
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                    exit;
                } catch (\App\Pix\GatewayException $e) {
                    // Sem resposta do gateway: não libera nada; o aviso do próprio gateway resolve depois.
                }
            }
        }
        \App\Errors\Recorder::server($pdo, $workspaceId, 'webhook_refused', 'Aviso genérico tentou confirmar um Pix de gateway real: ignorado (só o gateway confirma)', ['http_status' => 409, 'transaction_id' => (int)$transaction['id'], 'gateway' => $gw], 'tx:' . $transaction['id']);
        http_response_code(409);
        echo json_encode([
            'status'  => 'error',
            'message' => 'Este Pix é de um gateway real: a confirmação vem só do próprio gateway.',
            'order_id'       => (int)$order['id'],
            'transaction_id' => (int)$transaction['id'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 6.3 Liquidação (Pix de teste): pago + evento + aviso de cotas pagas para a rifa
    $settled = \App\Support\PaymentSettlement::settle($pdo, $config, $order, $transaction, 'webhook', ['webhook_ip' => $clientIp]);
    if (!$settled['settled']) {
        // Outra confirmação liquidou este Pix entre a leitura e a baixa: nada a repetir.
        echo json_encode([
            'status'         => 'success',
            'message'        => 'Pagamento já processado anteriormente (idempotente).',
            'order_id'       => (int)$order['id'],
            'transaction_id' => (int)$transaction['id'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }
    $quotasToAdd = $settled['quotas_awarded'];
    $customer = $settled['customer'];
    $postbackResult = $settled['postback_delivery'];
    if (is_array($postbackResult) && empty($postbackResult['delivered'])) \App\Errors\Recorder::server($pdo, $workspaceId, 'raffle_notify', 'A rifa não confirmou o aviso de cotas pagas (HTTP ' . (int)($postbackResult['status_code'] ?? 0) . ')', ['order_id' => (int)$order['id'], 'offer_id' => $order['offer_id'] ?? null, 'tentativas' => $postbackResult['attempts'] ?? null, 'http_status' => $postbackResult['status_code'] ?? null, 'resposta' => mb_substr((string)($postbackResult['response'] ?? ''), 0, 300)], 'order:' . $order['id']); // Central de erros

    echo json_encode([
        'status'             => 'success',
        'message'            => 'Pagamento Pix liquidado com sucesso!',
        'order_id'           => (int)$order['id'],
        'transaction_id'     => (int)$transaction['id'],
        'amount'             => (float)$transaction['amount'],
        'quotas_awarded'     => $quotasToAdd,
        'customer'           => [
            'name'  => $customer['name'] ?? null,
            'phone' => $customer['phone'] ?? null
        ],
        'postback_delivery'  => $postbackResult
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// 7. Se status não for paid (ex: pending, expired, failed)
echo json_encode([
    'status'         => 'ignored',
    'message'        => "Status '{$statusString}' recebido. Nenhuma ação necessária.",
    'order_id'       => (int)$order['id'],
    'transaction_id' => (int)$transaction['id']
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
