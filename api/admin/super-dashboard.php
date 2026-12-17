<?php
/**
 * Painel do superadmin: faturamento somado de todos os clientes, ranking, meta da
 * upScale e resumo do financeiro. Filtros: from, to (YYYY-MM-DD, dia de Brasília),
 * workspace_id (0 = todos) e include_test (1 = soma Pix simulado).
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Billing\Billing;
use App\Billing\SalesLedger;
use App\Http\JsonResponse;

$auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth && ($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Unauthorized. Admin token required.', 401);
if ($auth && $auth['role'] !== 'super_admin') JsonResponse::error('Só o superadmin acessa este painel.', 403);

[$from, $to] = SalesLedger::rangeFromRequest($request->get('from'), $request->get('to'), 30);
$filterWs = (int)($request->get('workspace_id') ?? 0);
$includeTest = filter_var($request->get('include_test') ?? false, FILTER_VALIDATE_BOOLEAN);

// Clientes = todos os workspaces menos o administrativo.
$clients = [];
foreach ($wsRepo->all() as $w) {
    if ($w->type === 'super_admin') continue;
    $clients[$w->id] = ['id' => $w->id, 'name' => $w->name, 'status' => $w->status, 'type' => $w->type];
}
$wsIds = $filterWs > 0 ? [$filterWs] : array_keys($clients);

$accounts = [];
try { $accounts = Billing::accounts($pdo); } catch (\PDOException $e) { JsonResponse::error('Faça o deploy para criar as tabelas do financeiro (migração 0041).', 503); }

$ledger = SalesLedger::load($pdo, $wsIds, $from, $to, $includeTest);
[$pFrom, $pTo] = SalesLedger::previousRange($from, $to);
$prevLedger = SalesLedger::load($pdo, $wsIds, $pFrom, $pTo, $includeTest);

$now = SalesLedger::byWorkspace($ledger);
$prev = SalesLedger::byWorkspace($prevLedger);

$commissionOf = function (array $byWs) use ($accounts): float {
    $sum = 0.0;
    foreach ($byWs as $wsId => $w) {
        $sum += Billing::estimate($accounts[$wsId] ?? null, (float)$w['upsell'], (int)$w['upsell_count'], (float)$w['raffle'], (int)$w['raffle_count']) ?? 0.0; // mesma conta da fatura (D-31)
    }
    return round($sum, 2);
};

$totals = ['raffle' => 0.0, 'upsell' => 0.0, 'total' => 0.0, 'upsell_count' => 0, 'raffle_count' => 0];
foreach ($now as $w) {
    foreach (['raffle', 'upsell', 'total', 'upsell_count', 'raffle_count'] as $k) $totals[$k] += $w[$k];
}
$totals = array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $totals);
$totals['commission'] = $commissionOf($now);
$totals['upsell_share'] = SalesLedger::pct($totals['upsell'], $totals['total']);
$totals['ticket'] = $totals['upsell_count'] ? round($totals['upsell'] / $totals['upsell_count'], 2) : 0;

$prevTotals = ['upsell' => 0.0, 'total' => 0.0];
foreach ($prev as $w) { $prevTotals['upsell'] += $w['upsell']; $prevTotals['total'] += $w['total']; }
$prevTotals['commission'] = $commissionOf($prev);
$trend = fn(float $a, float $b) => $b > 0 ? round(($a - $b) / $b * 100, 1) : ($a > 0 ? 100.0 : 0.0);

// Ranking por faturamento das nossas páginas (o que gera comissão).
$ranking = [];
foreach ($wsIds as $id) {
    if (!isset($clients[$id])) continue;
    $w = $now[$id] ?? ['raffle' => 0, 'upsell' => 0, 'total' => 0, 'upsell_count' => 0, 'raffle_count' => 0, 'upsell_share' => 0];
    $ranking[] = [
        'workspace_id'  => $id,
        'name'          => $clients[$id]['name'],
        'raffle'        => $w['raffle'],
        'upsell'        => $w['upsell'],
        'total'         => $w['total'],
        'sales'         => $w['upsell_count'],
        'upsell_share'  => $w['upsell_share'],
        'commission_pct'=> $accounts[$id]['commission_pct'] ?? null,
        'commission'    => Billing::estimate($accounts[$id] ?? null, (float)$w['upsell'], (int)$w['upsell_count'], (float)$w['raffle'], (int)$w['raffle_count']),
        'trend'         => $trend((float)$w['upsell'], (float)($prev[$id]['upsell'] ?? 0)),
        'configured'    => isset($accounts[$id]),
    ];
}
usort($ranking, fn($a, $b) => [$b['upsell'], $b['total']] <=> [$a['upsell'], $a['total']]);
foreach ($ranking as $i => &$r) $r['position'] = $i + 1;
unset($r);

// Série diária somada.
$daily = array_map(fn($d) => ['day' => $d['day'], 'raffle' => $d['raffle'], 'upsell' => $d['upsell'], 'total' => $d['total'], 'upsell_share' => $d['upsell_share']],
    SalesLedger::daily($ledger, $from, $to));

// Meta da upScale no mês da data final (soma das vendas das páginas de todos os clientes no mês).
$month = substr($to, 0, 7);
$goalTarget = Billing::goal($pdo, $month);
$monthTo = min((new DateTimeImmutable($month . '-01'))->modify('last day of this month')->format('Y-m-d'), (new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->format('Y-m-d'));
$monthLedger = SalesLedger::load($pdo, array_keys($clients), $month . '-01', max($month . '-01', $monthTo), $includeTest);
$monthByWs = SalesLedger::byWorkspace($monthLedger);
$monthUpsell = round(array_sum(array_column($monthByWs, 'upsell')), 2);
$daysInMonth = (int)(new DateTimeImmutable($month . '-01'))->format('t');
$dayOfMonth = (int)(new DateTimeImmutable(max($month . '-01', $monthTo)))->format('j');
$goal = [
    'period'     => $month,
    'target'     => $goalTarget,
    'achieved'   => $monthUpsell,
    'commission' => $commissionOf($monthByWs),
    'pct'        => $goalTarget > 0 ? round($monthUpsell / $goalTarget * 100, 1) : 0,
    // Projeção pelo ritmo do mês até agora.
    'projection' => $dayOfMonth > 0 ? round($monthUpsell / $dayOfMonth * $daysInMonth, 2) : 0,
    'days_left'  => max(0, $daysInMonth - $dayOfMonth),
];

// Resumo do financeiro (faturas de todos os tempos, filtradas pelo cliente quando houver).
$fin = ['open' => 0.0, 'overdue' => 0.0, 'paid_period' => 0.0, 'open_count' => 0, 'overdue_count' => 0];
foreach (Billing::invoices($pdo, $filterWs ?: null, 1000) as $inv) {
    if (in_array($inv['status'], ['open', 'sent'], true)) {
        $fin['open'] += $inv['amount']; $fin['open_count']++;
        if ($inv['overdue']) { $fin['overdue'] += $inv['amount']; $fin['overdue_count']++; }
    }
    if ($inv['status'] === 'paid' && $inv['paid_at'] && SalesLedger::localDay($inv['paid_at']) >= $from && SalesLedger::localDay($inv['paid_at']) <= $to) {
        $fin['paid_period'] += $inv['amount'];
    }
}
$fin = array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $fin);

// Selos da gamificação.
$badges = [];
$top = $ranking[0] ?? null;
if ($top && $top['upsell'] > 0) $badges[] = ['icon' => '🏆', 'label' => 'Campeão do período', 'who' => $top['name']];
$best = null;
foreach ($ranking as $r) if ($r['sales'] >= 5 && (!$best || $r['upsell_share'] > $best['upsell_share'])) $best = $r;
if ($best) $badges[] = ['icon' => '🎯', 'label' => 'Maior % de upsell', 'who' => $best['name'], 'value' => $best['upsell_share'] . '%'];
$rocket = null;
foreach ($ranking as $r) if ($r['upsell'] > 0 && (!$rocket || $r['trend'] > $rocket['trend'])) $rocket = $r;
if ($rocket && $rocket['trend'] > 0) $badges[] = ['icon' => '🚀', 'label' => 'Maior crescimento', 'who' => $rocket['name'], 'value' => '+' . $rocket['trend'] . '%'];
$bestDay = null;
foreach ($daily as $d) if (!$bestDay || $d['upsell'] > $bestDay['upsell']) $bestDay = $d;
if ($bestDay && $bestDay['upsell'] > 0) $badges[] = ['icon' => '🔥', 'label' => 'Melhor dia', 'who' => implode('/', array_reverse(explode('-', $bestDay['day']))), 'value' => $bestDay['upsell']];

JsonResponse::success([
    'from'        => $from,
    'to'          => $to,
    'previous'    => ['from' => $pFrom, 'to' => $pTo],
    'include_test'=> $includeTest,
    'clients'     => array_values($clients),
    'totals'      => $totals,
    'trends'      => [
        'upsell'     => $trend($totals['upsell'], $prevTotals['upsell']),
        'total'      => $trend($totals['total'], $prevTotals['total']),
        'commission' => $trend($totals['commission'], $prevTotals['commission']),
    ],
    'ranking'     => $ranking,
    'daily'       => $daily,
    'pages'       => array_slice(array_map(function ($p) use ($clients) { $p['workspace_name'] = $clients[$p['workspace_id']]['name'] ?? ''; return $p; }, SalesLedger::byPage($ledger)), 0, 10),
    'goal'        => $goal,
    'finance'     => $fin,
    'badges'      => $badges,
]);
