<?php
/**
 * Avisos de cotas pagas que a rifa ainda não confirmou, e o botão "Reenviar cotas à rifa" (por pedido).
 *
 * GET  [?workspace_id=]          → { orders: [...] } pendentes, desistidos ou sem endereço de retorno
 * POST {order_id}                → { ok, result: delivered|pending|gave_up|no_url|sending|missing, message }
 *
 * Acesso: quem enxerga o workspace do pedido (super_admin vê todos). Checagem aqui no servidor.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Http\JsonResponse;
use App\Support\PaymentSettlement;
use App\Support\PostbackOutbox;

$auth = Access::requireAuth($wsRepo, $config);
$visible = Access::visibleWorkspaceIds($pdo, $auth);

if ($request->method() === 'GET') {
    $wsId = (int) ($request->get('workspace_id') ?? 0);
    $ids = $visible;
    if ($wsId > 0) {
        Access::requireWorkspace($pdo, $auth, $wsId);
        $ids = [$wsId];
    }
    $rows = [];
    try {
        $rows = PostbackOutbox::undelivered($pdo, $ids, 100);
    } catch (\PDOException $e) {
        // Banco sem a fila (migration 0061): nada a mostrar.
    }
    $label = ['pending' => 'Tentando de novo', 'sending' => 'Enviando agora', 'gave_up' => 'Sistema desistiu', 'no_url' => 'Sem endereço de retorno'];
    JsonResponse::send(['status' => 'success', 'give_up_hours' => PostbackOutbox::giveUpHours(), 'orders' => array_map(fn($r) => [
        'order_id'      => (int) $r['order_id'],
        'workspace_id'  => (int) $r['workspace_id'],
        'raffle_order'  => (string) ($r['external_order_id'] ?? ''),
        'amount'        => (float) ($r['total_amount'] ?? 0),
        'status'        => (string) $r['status'],
        'status_label'  => $label[$r['status']] ?? (string) $r['status'],
        'attempts'      => (int) $r['attempts'],
        'last_http'     => $r['last_status_code'] !== null ? (int) $r['last_status_code'] : null,
        'last_error'    => mb_substr((string) ($r['last_error'] ?? ''), 0, 160),
        'paid_at'       => (string) $r['created_at'],
        'next_attempt'  => $r['status'] === 'pending' ? (string) $r['next_attempt_at'] : null,
    ], $rows)]);
}

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed.', 405);
}

$orderId = (int) ($request->get('order_id') ?? 0);
$order = $orderId > 0 ? (new \App\Repositories\OrderRepository($pdo))->find($orderId) : null;
if (!$order) {
    JsonResponse::error('Pedido não encontrado.', 404);
}
Access::requireWorkspace($pdo, $auth, (int) $order['workspace_id']);

$r = PaymentSettlement::resendNow($pdo, $config, $orderId);
JsonResponse::send(['status' => $r['ok'] ? 'success' : 'warning', 'ok' => $r['ok'], 'result' => $r['status'], 'message' => $r['message']], $r['status'] === 'missing' ? 404 : 200);
