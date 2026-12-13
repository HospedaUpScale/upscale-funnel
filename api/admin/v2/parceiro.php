<?php

// upScale 2.0 (frente 10): portal do parceiro. Somente os dados do próprio parceiro.
// partner_admin: sempre o parceiro do login. Super admin (partners.manage): ?partner_id=N para ver como o parceiro vê.
// GET ?month=AAAA-MM                    → {partner, summary, clients, payouts}
// GET ?view=extrato[&format=csv]        → {entries} ou arquivo CSV
// GET ?view=live                        → ganho de hoje e do período aberto, ao vivo (sem compradores)
// POST {action:'confirm', payout_id}    confirma o recebimento do lote pago
// POST {action:'contest', payout_id, reason}
// Nunca devolve compradores, páginas, custos da agência nem dados de outros parceiros.

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Partners\Audit;
use App\Partners\Ledger;
use App\Partners\Partners;
use App\Partners\Payouts;

if (class_exists(\App\Auth\Access::class)) {
    $auth = \App\Auth\Access::requireAuth($wsRepo, $config);
} else {
    $auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
    if (!$auth) JsonResponse::error('Não autenticado. Entre novamente.', 401);
}
Audit::setActor($auth);

$role = (string)($auth['role'] ?? '');
$in = $request->method() === 'POST' ? $request->all() : [];
if ($role === 'partner_admin') {
    $partnerId = (int)$auth['workspace']->id;
    $readOnly = false;
} elseif (Partners::canManage($auth)) {
    $partnerId = (int)($request->get('partner_id') ?? ($in['partner_id'] ?? 0));
    $readOnly = true; // agência vê como o parceiro vê, mas quem confirma/contesta é o parceiro
} else {
    JsonResponse::error('Este painel é só para parceiros.', 403, ['code' => 'forbidden']);
}

$partner = Partners::get($pdo, $partnerId);
if (!$partner) JsonResponse::error('Parceiro não encontrado.', 404);
Ledger::sync($pdo, $partnerId);

/** Só o que o parceiro pode ver do lote. */
$publicPayout = fn(array $p) => array_intersect_key($p, array_flip([
    'id', 'period_start', 'period_end', 'total', 'items_count', 'status', 'scheduled_for', 'paid_at', 'receipt_url',
    'paid_note', 'confirmed_at', 'contested_at', 'contest_reason', 'resolution_note', 'resolved_at', 'created_at',
]));
$publicEntry = fn(array $e) => array_intersect_key($e, array_flip([
    'id', 'workspace_id', 'client_name', 'invoice_id', 'kind', 'base', 'base_amount', 'pct', 'share_pct', 'amount', 'status',
    'payout_id', 'period_start', 'period_end', 'available_at', 'note', 'created_at',
]));

if ($request->method() === 'GET') {
    if ($request->get('view') === 'live') {
        header('Cache-Control: no-store');
        JsonResponse::send(['status' => 'success', 'live' => Partners::live($pdo, $partnerId)]);
    }
    if ($request->get('view') === 'extrato') {
        $f = [
            'status' => (string)$request->get('status', ''),
            'workspace_id' => (int)$request->get('client', 0),
            'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$request->get('from', '')) ? $request->get('from') : null,
            'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$request->get('to', '')) ? $request->get('to') : null,
            'limit' => 5000,
        ];
        $entries = array_map($publicEntry, Ledger::entries($pdo, $partnerId, $f));
        if ($request->get('format') === 'csv') {
            while (ob_get_level() > 0) ob_end_clean();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="extrato-parceiro-' . $partner['slug'] . '-' . Ledger::today() . '.csv"');
            header('Cache-Control: no-store');
            echo Ledger::csv($entries);
            exit;
        }
        JsonResponse::send(['status' => 'success', 'entries' => $entries, 'bases' => Ledger::BASES]);
    }
    $month = Partners::month($request->get('month'));
    $summary = Partners::summary($pdo, $partnerId, $month);
    $summary['awaiting_confirmation'] = array_map($publicPayout, $summary['awaiting_confirmation']);
    JsonResponse::send([
        'status' => 'success',
        'read_only' => $readOnly,
        'partner' => [
            'id' => $partner['id'], 'name' => $partner['name'], 'pct' => $partner['pct'], 'base' => $partner['base'],
            'base_label' => $partner['base_label'], 'payout_label' => $partner['payout_label'],
        ],
        'summary' => $summary,
        'clients' => array_map(fn($c) => array_intersect_key($c, array_flip([
            'workspace_id', 'name', 'share_pct', 'pct', 'base', 'exception', 'client_sales', 'upscale_invoice', 'invoices',
            'payment', 'your_share', 'forecast', 'available',
        ])), Partners::clients($pdo, $partnerId, $month)),
        'payouts' => array_map($publicPayout, Payouts::list($pdo, $partnerId, 50)),
        'bases' => Ledger::BASES,
    ]);
}

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed', 405);
}
if ($readOnly) {
    JsonResponse::error('Só o parceiro pode confirmar ou contestar um repasse.', 403);
}

$userId = !empty($auth['user_id']) ? (int)$auth['user_id'] : null;
$payoutId = (int)($in['payout_id'] ?? 0);
try {
    switch ((string)($in['action'] ?? '')) {
        case 'confirm':
            JsonResponse::send(['status' => 'success', 'message' => 'Recebimento confirmado. Obrigado!', 'payout' => $publicPayout(Payouts::confirm($pdo, $partnerId, $payoutId, $userId))]);
        case 'contest':
            JsonResponse::send(['status' => 'success', 'message' => 'Contestação enviada. A upScale vai analisar e responder.', 'payout' => $publicPayout(Payouts::contest($pdo, $partnerId, $payoutId, (string)($in['reason'] ?? ''), $userId))]);
        default:
            JsonResponse::error('Ação inválida.', 400);
    }
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
