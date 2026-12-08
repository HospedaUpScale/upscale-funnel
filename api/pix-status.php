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
        $claim = $pdo->prepare("UPDATE transactions SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'pending'");
        $claim->execute([$txId]);
        if ($claim->rowCount() === 1) {
            \App\Support\PaymentSettlement::settle($pdo, $config, $order, $tx, 'pix_test', ['simulated' => true, 'auto' => true]);
            $tx = $txRepo->find($txId) ?: $tx;
            $currentStatus = $tx['status'];
        }
    }
}

// 1. If already paid
if ($currentStatus === 'paid') {
    // Reserva das cotas extras para o card mostrar (quantidade e números que a rifa reservou).
    $offerRow = !empty($order['offer_id']) ? (new \App\Repositories\OfferRepository($pdo))->find((int)$order['offer_id'], $workspace->id) : null;
    $reserva = \App\Support\PaymentSettlement::reservation($pdo, $orderRepo->find((int)$order['id']) ?: $order, $offerRow);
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

