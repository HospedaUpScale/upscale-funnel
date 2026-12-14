<?php

require_once __DIR__ . '/bootstrap.php';

use App\Http\JsonResponse;
use App\Pix\MockPixGateway;
use App\Repositories\ConversionEventRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\OfferRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PartnerSplitRuleRepository;
use App\Repositories\TransactionRepository;

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed. Use POST.', 405);
}

// Cada Pix gerado é uma cobrança no gateway: limite por IP contra geração em massa.
// 30 por minuto cobre com folga um comprador (ou vários atrás do mesmo IP de operadora).
$pixLimiter = new \App\Security\RateLimiter();
$pixLimitKey = 'pix-upsell:' . \App\Security\ClientIp::get();
if ($pixLimiter->isTooManyAttempts($pixLimitKey, (int)(getenv('PIX_UPSELL_PER_MINUTE') ?: 30), 60)) {
    header('Retry-After: ' . max(1, $pixLimiter->availableIn($pixLimitKey, 60)));
    JsonResponse::error('Muitos Pix gerados em pouco tempo. Aguarde um instante e tente de novo.', 429);
}
$pixLimiter->hit($pixLimitKey);

$input = $request->all();
\App\Errors\Recorder::watch($pdo, $workspace->id, 'server_pix', ['offer_id' => (int)($input['offer_id'] ?? 0) ?: null, 'session_key' => (string)($input['token'] ?? '')]); // Central de erros: registra se gerar este Pix falhar

// 1. Resolve Offer
$offerRepo = new OfferRepository($pdo);
$offerId = !empty($input['offer_id']) ? (int)$input['offer_id'] : null;

$offer = $offerId 
    ? $offerRepo->find($offerId, $workspace->id)
    : $offerRepo->defaultActiveForWorkspace($workspace->id);

if (!$offer || empty($offer['is_active'])) {
    JsonResponse::error('Nenhuma oferta ativa encontrada para este workspace', 404);
}
// Sem checkout (gateway real ou Pix de teste) não há venda: antes, o Pix saía "simulado" com a chave do
// cliente e o pagamento nunca era confirmado sozinho (regra do Lucas, 14/12/2026).
if (!\App\Pix\GatewayFactory::checkoutReady($pdo, $workspace->id, $offer['checkout_mode'] ?? 'pix_native')) {
    JsonResponse::error('Esta oferta ainda não está disponível para pagamento. Tente novamente mais tarde.', 409, ['code' => 'checkout_missing']);
}

// Saving an offer draft must not change the amount charged on published pages.
$published = json_decode($offer['published_config'] ?? '', true) ?: [];
$price = (float)($published['price'] ?? $offer['price']);
$offerTitle = $published['title'] ?? $offer['title'];
// Oferta da live: só enquanto estiver lançada na sala; quantidade livre = preço por número × quantidade.
$liveQuotas = null;
if (($offer['offer_role'] ?? '') === 'live') {
    $room = !empty($offer['campaign_id']) ? \App\Live\LiveRoom::forCampaign($pdo, $workspace->id, (int)$offer['campaign_id']) : null;
    if (!$room || empty($room['is_live']) || (int)$room['current_offer_id'] !== (int)$offer['id'] || (int)$room['current_ends_at'] + 60 < time()) {
        JsonResponse::error('Esta oferta da live já encerrou.', 410);
    }
    try {
        $calc = \App\Live\LiveRoom::priceFor($offer, isset($input['quantity']) ? (int)$input['quantity'] : null);
    } catch (\InvalidArgumentException $e) {
        JsonResponse::error($e->getMessage(), 422);
    }
    $price = $calc['price'];
    $liveQuotas = $calc['quotas'];
    $offerTitle .= ' (' . $liveQuotas . ' números)';
}

// 2. Resolve Customer
// Card aberto pelo token do webhook de vendas: os dados confiáveis do pedido da rifa vêm do servidor
// (nome, telefone, CPF e número do pedido), não da URL.
$cardToken = null;
if (!empty($input['token'])) {
    $stTok = $pdo->prepare('SELECT * FROM order_access_tokens WHERE token = ? AND workspace_id = ? AND expires_at > CURRENT_TIMESTAMP LIMIT 1');
    $stTok->execute([trim((string)$input['token']), $workspace->id]);
    $cardToken = $stTok->fetch(PDO::FETCH_ASSOC) ?: null;
}
// Mesmo card com um Pix ainda pendente desta oferta: devolve o mesmo Pix em vez de gerar outro
// (clicar de novo em "Ativar" não pode gerar uma segunda cobrança para o comprador).
if ($cardToken && !empty($cardToken['upsell_order_id'])) {
    $prevOrder = (new OrderRepository($pdo))->find((int)$cardToken['upsell_order_id']);
    $prevTx = $prevOrder ? (new TransactionRepository($pdo))->findByOrderId((int)$prevOrder['id']) : null;
    if ($prevOrder && $prevTx
        && (int)$prevOrder['workspace_id'] === $workspace->id
        && (int)$prevOrder['offer_id'] === (int)$offer['id']
        && $prevTx['status'] === 'pending'
        && !empty($prevTx['expires_at']) && strtotime($prevTx['expires_at']) > time() + 30
        && abs((float)$prevTx['amount'] - $price) < 0.005) {
        JsonResponse::send([
            'status'         => 'success',
            'reused'         => true,
            'order_id'       => (int)$prevOrder['id'],
            'transaction_id' => (int)$prevTx['id'],
            'status_key'     => \App\Support\PixStatusKey::for((int)$prevTx['id']),
            'pix'            => [
                'copy_paste' => $prevTx['pix_copy_paste'],
                'qr_base64'  => $prevTx['pix_qr_base64'],
                'amount'     => (float)$prevTx['amount'],
                'expires_at' => $prevTx['expires_at'],
            ],
            'test_mode'      => \App\Support\PixTestMode::active($pdo, $workspace->id)
                && \App\Support\PixTestMode::isTestTransaction($prevTx),
        ]);
    }
}

$customerName = trim($input['name'] ?? $input['customer']['name'] ?? '');
if (($customerName === '' || strcasecmp($customerName, 'Cliente') === 0) && !empty($cardToken['customer_name'])) $customerName = $cardToken['customer_name'];
if ($customerName === '') $customerName = 'Cliente';
$customerPhone = trim($input['phone'] ?? $input['telefone'] ?? $input['customer']['phone'] ?? '');
if ($customerPhone === '' && !empty($cardToken['customer_phone'])) $customerPhone = $cardToken['customer_phone'];
$customerCpf = trim($input['cpf'] ?? $input['customer']['cpf'] ?? '');
if ($customerCpf === '' && !empty($cardToken['customer_cpf'])) $customerCpf = $cardToken['customer_cpf'];
$customerEmail = trim($input['email'] ?? $input['customer']['email'] ?? '');

$customerRepo = new CustomerRepository($pdo);
$customer = $customerRepo->upsert(
    workspaceId: $workspace->id,
    name: $customerName,
    phone: $customerPhone ?: null,
    cpf: $customerCpf ?: null,
    email: $customerEmail ?: null
);

// Mesmo comprador (mesmo cadastro) com um Pix desta oferta ainda pendente: devolve o mesmo Pix.
// Cobre clique duplo, voltar e clicar de novo, e reabrir o link — cada clique gerava uma cobrança nova.
$stDup = $pdo->prepare("SELECT o.id AS order_id, t.* FROM orders o JOIN transactions t ON t.order_id = o.id
    WHERE o.workspace_id = ? AND o.customer_id = ? AND o.offer_id = ? AND t.status = 'pending'
      AND t.expires_at IS NOT NULL AND t.pix_copy_paste IS NOT NULL AND t.pix_copy_paste <> ''
    ORDER BY t.id DESC LIMIT 1");
$stDup->execute([$workspace->id, (int)$customer['id'], (int)$offer['id']]);
$dup = $stDup->fetch(PDO::FETCH_ASSOC);
if ($dup && strtotime((string)$dup['expires_at']) > time() + 60 && abs((float)$dup['amount'] - $price) < 0.005) {
    if ($cardToken && empty($cardToken['upsell_order_id'])) {
        try { $pdo->prepare('UPDATE order_access_tokens SET upsell_order_id = ? WHERE id = ?')->execute([(int)$dup['order_id'], (int)$cardToken['id']]); } catch (\Throwable $e) {}
    }
    JsonResponse::send([
        'status'         => 'success',
        'reused'         => true,
        'order_id'       => (int)$dup['order_id'],
        'transaction_id' => (int)$dup['id'],
        'pix'            => [
            'copy_paste' => $dup['pix_copy_paste'],
            'qr_base64'  => $dup['pix_qr_base64'],
            'amount'     => (float)$dup['amount'],
            'expires_at' => $dup['expires_at'],
        ],
        'test_mode'      => \App\Support\PixTestMode::active($pdo, $workspace->id) && \App\Support\PixTestMode::isTestTransaction($dup),
    ]);
}

// 3. Create Order
$orderRepo = new OrderRepository($pdo);
$externalOrderId = $input['order_id'] ?? $input['pedido_id'] ?? ($cardToken['external_order_id'] ?? null) ?? uniqid('ord_');

// Canal de origem da venda (rastreamento). Valores conhecidos:
// offer_link (link exclusivo /o/{slug}), card_link (link do card pós-venda),
// funnel (funil/pressel), raffle_webhook, direct (fallback).
$allowedSources = ['offer_link', 'card_link', 'funnel', 'raffle_webhook', 'direct'];
$orderSource = strtolower(trim((string)($input['source'] ?? '')));
if (!in_array($orderSource, $allowedSources, true)) {
    // Sem origem explícita: infere pelo que veio no payload.
    if (!empty($input['offer_slug'])) {
        $orderSource = 'offer_link';
    } elseif (!empty($input['token'])) {
        $orderSource = 'card_link';
    } else {
        $orderSource = 'direct';
    }
}
$orderSourceRef = trim((string)($input['source_ref'] ?? $input['offer_slug'] ?? $input['token'] ?? ''));
$orderSourceRef = $orderSourceRef !== '' ? mb_substr($orderSourceRef, 0, 180) : null;

$order = $orderRepo->create([
    'workspace_id'      => $workspace->id,
    'customer_id'       => $customer['id'],
    'offer_id'          => $offer['id'],
    'flow_type'         => 'post_pix_upsell',
    'status'            => 'pending',
    'external_order_id' => $externalOrderId,
    'base_amount'       => 0.00,
    'upsell_amount'     => $price,
    'total_amount'      => $price,
    'utm_source'        => $input['utm_source'] ?? null,
    'utm_medium'        => $input['utm_medium'] ?? null,
    'utm_campaign'      => $input['utm_campaign'] ?? null,
    'source'            => $orderSource,
    'source_ref'        => $orderSourceRef,
]);
if ($liveQuotas !== null) {
    try {
        $pdo->prepare('UPDATE orders SET quotas_requested = ? WHERE id = ?')->execute([$liveQuotas, (int)$order['id']]);
        $order['quotas_requested'] = $liveQuotas;
    } catch (\PDOException $e) {
        JsonResponse::error('Faça o deploy para liberar as compras da live (migração 0040).', 503);
    }
}

// 4. Calculate Split
$splitRuleRepo = new PartnerSplitRuleRepository($pdo);
$splitRule = $splitRuleRepo->resolveFor($workspace);

$saasPct = (float)$splitRule['saas_rate_percentage'];
$partnerPct = (float)$splitRule['partner_rate_percentage'];
$merchantPct = (float)$splitRule['merchant_rate_percentage'];

$saasAmount = round(($price * $saasPct) / 100, 2);
$partnerAmount = round(($price * $partnerPct) / 100, 2);
$merchantAmount = round($price - $saasAmount - $partnerAmount, 2);

$splitDetails = [
    'saas_amount'     => $saasAmount,
    'partner_amount'  => $partnerAmount,
    'merchant_amount' => $merchantAmount,
    'saas_percent'    => $saasPct,
    'partner_percent' => $partnerPct,
    'merchant_percent'=> $merchantPct,
];

// 5. Create Pix Charge
// Gateway do cliente (FastSoft etc.); Pix simulado quando o Pix de teste está ligado ou não há gateway.
$gateway = \App\Pix\GatewayFactory::forWorkspace($pdo, $config, $workspace);
try {
    $charge = $gateway->createCharge(
        $workspace,
        (int)$order['id'],
        $price,
        $offerTitle,
        $customer['cpf'] ?? null,
        $customer['name'] ?? null,
        ['phone' => $customer['phone'] ?? null, 'email' => $customer['email'] ?? null, 'cpf' => $customer['cpf'] ?? null, 'name' => $customer['name'] ?? null]
    );
} catch (\App\Pix\GatewayException $e) {
    try { \App\Errors\Recorder::recordError($pdo, $workspace->id, ['kind' => 'pix_error', 'step' => 'pix', 'message' => 'Gateway: ' . $e->getMessage()]); } catch (\Throwable $ignore) {}
    JsonResponse::error('Não foi possível gerar o Pix agora. Tente de novo em instantes.', 502);
}

// 6. Record Transaction
$txRepo = new TransactionRepository($pdo);
$transaction = $txRepo->create([
    'order_id'            => $order['id'],
    'type'                => 'upsell_order',
    'status'              => 'pending',
    'gateway'             => \App\Pix\GatewayFactory::name($gateway),
    'gateway_tx_id'       => $charge->gatewayTxId,
    'pix_copy_paste'      => $charge->copyPaste,
    'pix_qr_base64'       => $charge->qrBase64,
    'amount'              => $price,
    'split_details'       => $splitDetails,
    'mock_auto_confirm_at'=> null,
    'expires_at'          => $charge->expiresAt,
]);

// 7. Log Conversion Event
$eventRepo = new ConversionEventRepository($pdo);
$eventRepo->log($workspace->id, $order['id'], 'pix_generated', [
    'transaction_id' => $transaction['id'],
    'amount'         => $price,
    'offer_id'       => $offer['id']
], ['offer_id' => (int)$offer['id']]);

// 8. Liga este Pix ao card do comprador. Só com o token válido do card deste workspace: o número do pedido
//    vem do corpo da requisição pública e não prova nada. "Convertido" é marcado só quando o Pix é PAGO
//    (PaymentSettlement), nunca aqui na geração.
if ($cardToken) {
    $pdo->prepare("UPDATE order_access_tokens SET upsell_order_id = ? WHERE token = ? AND workspace_id = ?")
        ->execute([(int)$order['id'], $cardToken['token'], $workspace->id]);
}

// 9. Return Response
JsonResponse::send([
    'status'         => 'success',
    'order_id'       => $order['id'],
    'transaction_id' => $transaction['id'],
    // Chave para consultar o status deste Pix (api/pix-status.php): sem ela a consulta é limitada.
    'status_key'     => \App\Support\PixStatusKey::for((int)$transaction['id']),
    'pix'            => [
        'copy_paste' => $charge->copyPaste,
        'qr_base64'  => $charge->qrBase64,
        'amount'     => $price,
        'expires_at' => $charge->expiresAt,
    ],
    // Pix de teste ligado no workspace: a janela do Pix mostra "Simular pagamento aprovado".
    'test_mode'      => \App\Support\PixTestMode::active($pdo, $workspace->id)
        && \App\Support\PixTestMode::isTestTransaction($transaction),
    'split_preview'  => [
        'saas_amount'     => $saasAmount,
        'partner_amount'  => $partnerAmount,
        'merchant_amount' => $merchantAmount,
    ]
], 201);
