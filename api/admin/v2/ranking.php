<?php
/**
 * upScale 2.0 — Ranking e benchmark da carteira (frente 4).
 * GET ?period=today|7d|30d&metric=faturamento|aceite|receita_por_comprador|crescimento&porte=pequeno|medio|grande
 *
 * Acesso: super_admin vê todos os clientes; partner_admin só os clientes dele;
 * equipe (account_manager/operator) só os clientes atribuídos; merchant_admin só o próprio workspace.
 * Escopo vem de src/Auth/Access.php (frente 1); sem ele, das regras do AdminAuth.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Ranking\Benchmark;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') JsonResponse::error('Use GET.', 405);

$hasAccess = class_exists('App\\Auth\\Access');
$auth = $hasAccess
    ? \App\Auth\Access::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Faça login para ver o ranking.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null];
}

/** Workspaces de cliente que este acesso pode ver: [id => nome]. */
$scope = function (array $auth) use ($wsRepo, $pdo, $hasAccess): array {
    $isClient = fn($w) => $w->type !== 'super_admin' && $w->type !== 'partner_whitelabel';
    $out = [];

    // 1. Regra central de papéis (frente 1): null = todos; lista = só esses (equipe, parceiro, cliente).
    if ($hasAccess) {
        $ids = \App\Auth\Access::visibleWorkspaceIds($pdo, $auth);
        if ($ids === null) {
            foreach ($wsRepo->all() as $w) if ($isClient($w)) $out[$w->id] = $w->name;
        } else {
            foreach ($ids as $id) {
                $w = $wsRepo->findById((int)$id);
                if ($w && $isClient($w)) $out[$w->id] = $w->name;
            }
        }
        return $out;
    }

    // 2. Fallback: mesmas regras do AdminAuth / auth-status.
    $role = $auth['role'] ?? '';
    if ($role === 'super_admin') {
        foreach ($wsRepo->all() as $w) if ($isClient($w)) $out[$w->id] = $w->name;
    } elseif ($role === 'partner_admin' && $auth['workspace']) {
        foreach ($wsRepo->findDescendants($auth['workspace']->id) as $w) if ($isClient($w)) $out[$w->id] = $w->name;
    } elseif ($auth['workspace'] ?? null) {
        $w = $auth['workspace'];
        $out[$w->id] = $w->name;
    }
    return $out;
};

$clients = $scope($auth);

$P = \App\Support\Period::resolve(['period' => $request->get('period'), 'month' => $request->get('month'), 'from' => $request->get('from'), 'to' => $request->get('to')], '7d');
$period = $P['key'];
$metric = (string)($request->get('metric') ?? 'faturamento');
if (!isset(Benchmark::METRICS[$metric])) $metric = 'faturamento';
$porte = (string)($request->get('porte') ?? '');
$porte = isset(Benchmark::TIERS[$porte]) ? $porte : null;

$r = Benchmark::ranges($period, null, $P['from'], $P['to']);
$hit = false;
// Fonte: métricas já somadas da frente 2 (metrics_daily) quando o cron já rodou; senão o livro de vendas com cache de 5 min.
$data = Benchmark::loadFromMetrics($pdo, array_keys($clients), $r['load_from'], $r['to']);
$source = 'metrics';
if ($data === null) {
    $source = 'ledger';
    $data = Benchmark::loadCached($pdo, array_keys($clients), $r['load_from'], $r['to'], null, $hit);
}
$result = Benchmark::build($clients, $data, $r, $metric, $porte);

JsonResponse::success($result + [
    'period'       => $period,
    'period_label' => $P['label'],
    'periods'      => array_keys(Benchmark::PERIODS),
    'metrics'      => Benchmark::METRICS,
    'tier_labels'  => Benchmark::TIERS,
    'role'         => $auth['role'] ?? null,
    'source'       => $source,
    'cached'       => $hit,
    'generated_at' => gmdate('c'),
]);
