<?php
/**
 * Faturamento do cliente (workspace): por dia, por página e o peso das páginas no
 * faturamento do dia. Filtros: workspace_id, from, to, include_test.
 * Usado no dashboard do workspace e no relatório para o cliente.
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Billing\SalesLedger;
use App\Http\JsonResponse;

$auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth && ($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Unauthorized. Admin token required.', 401);

$targetWsId = (int)($request->get('workspace_id') ?? $workspace->id);
if ($auth && $auth['role'] !== 'super_admin' && $auth['workspace']->id !== $targetWsId) {
    $allowed = array_map(fn($w) => $w->id, $wsRepo->findDescendants($auth['workspace']->id));
    if (!in_array($targetWsId, $allowed, true)) JsonResponse::error('Forbidden for this workspace', 403);
}
$ws = $wsRepo->findById($targetWsId);
if (!$ws) JsonResponse::error('Workspace não encontrado.', 404);

[$from, $to] = SalesLedger::rangeFromRequest($request->get('from'), $request->get('to'), 7);
$includeTest = filter_var($request->get('include_test') ?? false, FILTER_VALIDATE_BOOLEAN);

$ledger = SalesLedger::load($pdo, [$targetWsId], $from, $to, $includeTest);
$byWs = SalesLedger::byWorkspace($ledger)[$targetWsId] ?? ['raffle' => 0.0, 'raffle_count' => 0, 'upsell' => 0.0, 'upsell_count' => 0, 'total' => 0.0, 'upsell_share' => 0.0];
[$pFrom, $pTo] = SalesLedger::previousRange($from, $to);
$prev = SalesLedger::byWorkspace(SalesLedger::load($pdo, [$targetWsId], $pFrom, $pTo, $includeTest))[$targetWsId] ?? ['upsell' => 0.0, 'total' => 0.0];
$trend = fn(float $a, float $b) => $b > 0 ? round(($a - $b) / $b * 100, 1) : ($a > 0 ? 100.0 : 0.0);

$pages = SalesLedger::byPage($ledger);
$daily = SalesLedger::daily($ledger, $from, $to);
$best = null;
foreach ($daily as $d) if (!$best || $d['total'] > $best['total']) $best = $d;

JsonResponse::success([
    'workspace'    => ['id' => $ws->id, 'name' => $ws->name],
    'from'         => $from,
    'to'           => $to,
    'include_test' => $includeTest,
    'totals'       => $byWs + [
        'ticket'       => $byWs['upsell_count'] ? round($byWs['upsell'] / $byWs['upsell_count'], 2) : 0,
        'trend_upsell' => $trend((float)$byWs['upsell'], (float)$prev['upsell']),
        'trend_total'  => $trend((float)$byWs['total'], (float)$prev['total']),
        'buyers_converted_pct' => SalesLedger::pct((float)$byWs['upsell_count'], (float)$byWs['raffle_count']),
    ],
    'pages'        => $pages,
    'page_index'   => array_values(array_map(fn($p) => ['offer_id' => $p['offer_id'], 'title' => $p['title'], 'role' => $p['role']], $pages)),
    'daily'        => $daily,
    'best_day'     => $best && $best['total'] > 0 ? $best : null,
]);
