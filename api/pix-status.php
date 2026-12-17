<?php

require_once __DIR__ . '/bootstrap.php';

use App\Http\JsonResponse;
use App\Repositories\ConversionEventRepository;
use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;

$txId = (int)($request->get('transaction_id') ?? $request->get('tx_id') ?? 0);
if ($txId <= 0) {
    JsonResponse::error('transaction_id is required', 400);
}

$txRepo = new TransactionRepository($pdo);
$orderRepo = new OrderRepository($pdo);
$eventRepo = new ConversionEventRepository($pdo);

$tx = $txRepo->find($txId);
if (!$tx) {
    JsonResponse::error('Transaction not found', 404);
}

// Scope check: ensure this transaction belongs to this workspace
$order = $orderRepo->find((int)$tx['order_id']);
if (!$order || (int)$order['workspace_id'] !== $workspace->id) {
    JsonResponse::error('Transaction not found in this workspace', 404);
}

// Quem pode ver os detalhes desta compra (cotas, números reservados, horário do pagamento):
// quem gerou o Pix (chave devolvida pelo pix-upsell) ou o card do comprador ligado a este pedido.
// Sem isso (ex.: página antiga em cache), a resposta diz só se está pago, pendente ou vencido.
$statusKey = $request->get('key');
$authorized = \App\Support\PixStatusKey::valid($txId, is_string($statusKey) ? $statusKey : null);
if (!$authorized && is_string($cardToken) && $cardToken !== '') {
    try {
        $stCard = $pdo->prepare('SELECT 1 FROM order_access_tokens WHERE token = ? AND workspace_id = ?
                                 AND (upsell_order_id = ? OR external_order_id = ?) LIMIT 1');
        $stCard->execute([$cardToken, $workspace->id, (int)$order['id'], (string)($order['external_order_id'] ?? '')]);
        $authorized = (bool)$stCard->fetchColumn();
        $stCard->closeCursor();
    } catch (\PDOException $e) {
        $authorized = false;
    }
}

// Limite por IP: a página consulta a cada 3 s (20 por minuto por comprador). Consulta sem chave tem limite menor.
$limiter = new \App\Security\RateLimiter();
$limitKey = 'pix-status:' . ($authorized ? 'ok:' : 'anon:') . \App\Security\ClientIp::get();
$limitMax = $authorized ? (int)(getenv('PIX_STATUS_PER_MINUTE') ?: 300) : 40; // variável só para o teste de carga (todos saem do mesmo IP)
if ($limiter->isTooManyAttempts($limitKey, $limitMax, 60)) {
    header('Retry-After: ' . max(1, $limiter->availableIn($limitKey, 60)));
    JsonResponse::error('Muitas consultas. Tente de novo em instantes.', 429);
}
$limiter->hit($limitKey);

$currentStatus = $tx['status'];
$now = time();

// Pix de teste com confirmação automática: passado o tempo escolhido no painel, o Pix de demonstração
// é liquidado pelo mesmo caminho de um pagamento real (cotas, eventos e aviso à rifa).
// A troca de 'pending' para 'paid' é atômica: duas consultas ao mesmo tempo não liquidam duas vezes.
if ($currentStatus === 'pending' && \App\Support\PixTestMode::isTestTransaction($tx)) {
    $auto = \App\Support\PixTestMode::autoSeconds($pdo, $workspace->id);
    // Hora de criação tirada do vencimento (os dois saem do PHP, no mesmo fuso; o created_at vem do banco).
    $vence = !empty($tx['expires_at']) ? strtotime((string)$tx['expires_at']) : 0;
    $criado = $vence > 0 ? $vence - (int)($config['pix']['expiry_minutes'] ?? 15) * 60 : 0;
    if ($auto > 0 && $criado > 0 && $now - $criado >= $auto && ($vence === 0 || $now < $vence)) {
        // A troca para pago é atômica dentro do settle (só a primeira consulta liquida).
        \App\Support\PaymentSettlement::settle($pdo, $config, $order, $tx, 'pix_test', ['simulated' => true, 'auto' => true]);
        $tx = $txRepo->find($txId) ?: $tx;
        $currentStatus = $tx['status'];
    }
}

// Pagamento "em análise" (pago com valor menor que o cobrado): não libera nem vence; a equipe já foi avisada.
if (\App\Support\PaymentReview::isUnderReview($tx)) {
    JsonResponse::send([
        'status'             => 'success',
        'transaction_status' => 'review',
        'paid'               => false,
        'message'            => 'Recebemos seu pagamento, mas o valor ficou diferente do cobrado. Ele está em análise e a equipe vai falar com você.',
    ]);
}

// Pix real da FastSoft: se o aviso (webhook) ainda não chegou, a própria consulta da oferta pergunta
// à FastSoft — no máximo uma vez a cada 15 s por cobrança, para não estourar o limite da API (HTTP 429).
if (in_array($currentStatus, ['pending', 'expired'], true) && ($tx['gateway'] ?? '') === \App\Pix\FastSoftGateway::PROVIDER) {
    $creds = is_array($workspace->gatewayCredentials ?? null) ? $workspace->gatewayCredentials : [];
    // Só com vaga livre neste servidor (poucas consultas simultâneas, espera curta) e no máximo uma consulta
    // a cada 15 s por Pix entre todos os containers: com a FastSoft lenta, a tela responde com o banco.
    $slot = !empty($creds['secret_key']) ? \App\Pix\GatewayFactory::pollSlot() : null;
    if ($slot && !\App\Pix\GatewayFactory::pollDue($txId, 15)) {
        \App\Pix\GatewayFactory::releaseSlot($slot);
        $slot = null;
    }
    if ($slot) {
        try {
            \App\Pix\FastSoftSync::sync($pdo, $config, \App\Pix\GatewayFactory::quickFastSoft($creds), $tx, 'fastsoft_poll');
            $tx = $txRepo->find($txId) ?: $tx;
            $currentStatus = $tx['status'];
        } catch (\App\Pix\GatewayException $e) {
            // Sem resposta da FastSoft agora: segue como pendente; o aviso ou a próxima consulta resolvem.
        } finally {
            \App\Pix\GatewayFactory::releaseSlot($slot);
        }
    }
}

// 1. If already paid
if ($currentStatus === 'paid') {
    // Reserva das cotas extras para o card mostrar (quantidade e números que a rifa reservou).
    $offerRow = !empty($order['offer_id']) ? (new \App\Repositories\OfferRepository($pdo))->find((int)$order['offer_id'], $workspace->id) : null;
    $reserva = \App\Support\PaymentSettlement::reservation($pdo, $orderRepo->find((int)$order['id']) ?: $order, $offerRow);
    if (!$authorized) {
        JsonResponse::send(['status' => 'success', 'transaction_status' => 'paid', 'paid' => true]);
    }
    JsonResponse::send([
        'status'             => 'success',
        'transaction_status' => 'paid',
        'paid'               => true,
        'paid_at'            => $tx['paid_at'] ?? date('Y-m-d H:i:s'),
        'quotas'             => $reserva['quotas'] ?? null,
        'tickets'            => $reserva['tickets'] ?? [],
    ]);
}

// 2. Check if expired
$expiresTs = !empty($tx['expires_at']) ? strtotime($tx['expires_at']) : 0;
if ($expiresTs > 0 && $now >= $expiresTs) {
    $txRepo->markExpired($txId);
    JsonResponse::send([
        'status'             => 'success',
        'transaction_status' => 'expired',
        'paid'               => false,
        'message'            => 'Chave Pix expirada. Gere uma nova cobrança.'
    ]);
}

// 3. Still pending
$secondsRemaining = max(0, $expiresTs - $now);
JsonResponse::send([
    'status'             => 'success',
    'transaction_status' => 'pending',
    'paid'               => false,
    'expires_at'         => $tx['expires_at'],
    'seconds_remaining'  => $secondsRemaining
]);

