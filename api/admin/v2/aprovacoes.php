<?php

// Segunda aprovação de operações sem volta (D-35). Só super admin. Ver App\Approvals\SecondApproval.
// GET                                 → {approvals:[...]}
// POST {action:'approve', id}         → aprova e executa (só quem não pediu)
// POST {action:'reject', id, note?}   → recusa; quem pediu pode desistir

require_once __DIR__ . '/../../bootstrap.php';

use App\Approvals\SecondApproval;
use App\Auth\Access;
use App\Http\JsonResponse;

header('Cache-Control: no-store');
$auth = Access::requireAuth($wsRepo, $config);
if (($auth['role'] ?? '') !== 'super_admin') JsonResponse::error('Só o super admin vê as aprovações.', 403, ['code' => 'forbidden']);
$me = array_key_exists('user_id', $auth) ? (int)$auth['user_id'] : -1;

if ($request->method() === 'GET') {
    JsonResponse::send(['status' => 'success', 'approvals' => SecondApproval::list($pdo, $me), 'limit' => SecondApproval::LIMIT]);
}
if ($request->method() !== 'POST') JsonResponse::error('Method not allowed', 405);

$in = $request->all();
$id = (int)($in['id'] ?? 0);
try {
    switch ((string)($in['action'] ?? '')) {
        case 'approve':
            $r = SecondApproval::approve($pdo, $auth, $id);
            JsonResponse::send(['status' => 'success', 'message' => 'Aprovado. ' . $r['message'], 'approvals' => SecondApproval::list($pdo, $me)]);
        case 'reject':
            SecondApproval::reject($pdo, $auth, $id, (string)($in['note'] ?? ''));
            JsonResponse::send(['status' => 'success', 'message' => 'Pedido encerrado. Nada foi executado.', 'approvals' => SecondApproval::list($pdo, $me)]);
        default:
            JsonResponse::error('Ação inválida.', 400);
    }
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
