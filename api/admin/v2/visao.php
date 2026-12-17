<?php
/**
 * upScale 2.0 — Visão geral da carteira (frente 2).
 * GET ?period=today|7d|30d
 *
 * Lê só metrics_daily / metrics_hourly / metrics_runs (preenchidas pelo scripts/metrics-run.php).
 * Nunca varre pedidos na requisição.
 *
 * Acesso: Access (frente 1) define os clientes visíveis (super_admin = todos; gestor/operador =
 * os atribuídos; parceiro = os dele; cliente = o próprio). Sem a permissão finance.read a
 * receita da agência não é enviada.
 *
 * Saúde de cada cliente:
 *   crítico  = faturamento mais de 40% abaixo da média do próprio cliente, ou menos de 45% dos Pix pagos
 *              (com pelo menos 10 Pix gerados no período, para não alarmar com pouca amostra)
 *   atenção  = faturamento mais de 20% abaixo da média
 * Queda só é avaliada quando o cliente costuma fazer pelo menos 3 vendas nas páginas no mesmo intervalo.
 * Média do cliente: hoje = média dos 7 dias anteriores até a mesma hora; 7 dias = média diária
 * dos 28 dias anteriores; 30 dias = média diária dos 30 dias anteriores.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Billing\SalesLedger;
use App\Http\JsonResponse;
use App\Metrics\Metrics;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') JsonResponse::error('Use GET.', 405);

$accessClass = 'App\\Auth\\Access';
$hasAccess = class_exists($accessClass) && method_exists($accessClass, 'visibleWorkspaceIds');

$auth = $hasAccess ? $accessClass::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Faça login para ver a visão geral.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null];
}

// Clientes visíveis (workspaces de cliente: sem o administrativo e sem o workspace do parceiro).
$visible = null;
if ($hasAccess) {
    $visible = $accessClass::visibleWorkspaceIds($pdo, $auth);
} elseif (($auth['role'] ?? '') !== 'super_admin' && !empty($auth['workspace'])) {
    $visible = [(int)$auth['workspace']->id];
    foreach ($wsRepo->findDescendants((int)$auth['workspace']->id) as $d) $visible[] = (int)$d->id;
}
$clients = [];
foreach ($wsRepo->all() as $w) {
    if ($w->type === 'super_admin' || $w->type === 'partner_whitelabel') continue;
    if ($visible !== null && !in_array((int)$w->id, $visible, true)) continue;
    $clients[(int)$w->id] = ['id' => (int)$w->id, 'name' => $w->name, 'status' => $w->status];
}
$ids = array_keys($clients);
$showAgency = $hasAccess ? $accessClass::can($auth, 'finance.read') : true;

// Período (filtro padrão: hoje, 7d, 30d, 90d, mês ou datas livres) e cliente (?client=).
$P = \App\Support\Period::resolve(['period' => $request->get('period'), 'month' => $request->get('month'), 'from' => $request->get('from'), 'to' => $request->get('to')], 'today');
$period = $P['key'];
$clientFilter = (int)($request->get('client') ?? 0);
if ($clientFilter && isset($clients[$clientFilter])) { $clients = [$clientFilter => $clients[$clientFilter]]; $ids = [$clientFilter]; }
$tz = new DateTimeZone(SalesLedger::TZ);
$now = new DateTimeImmutable('now', $tz);
$today = $now->format('Y-m-d');
$hour = (int)$now->format('G');
$day = fn(int $offset) => (new DateTimeImmutable($today))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
$n = $P['days'];
$from = $P['from'];
$end = $P['to'];                 // último dia do período (hoje nos atalhos)
$endsToday = $P['ends_today'];
[$cmpFrom, $cmpTo] = \App\Support\Period::previous($P);
$baseDays = $period === 'today' ? 7 : max(28, min($n, 90));
$baseTo = $cmpTo;
$baseFrom = (new DateTimeImmutable($from))->modify('-' . $baseDays . ' days')->format('Y-m-d');
$sparkFrom = $day(-14);   // minigráficos: 14 dias completos, até ontem (hoje ainda está pela metade)
$sparkTo = $day(-1);

// Comissão em três rótulos (D-31): estimado (mesma conta da fatura), faturado e recebido.
$plans = [];
$money = [];
if ($showAgency && $ids) {
    try {
        $plans = \App\Billing\Billing::accounts($pdo);
        $money = \App\Billing\Billing::billedAndReceived($pdo, $ids, $from, $end);
    } catch (\PDOException $e) { } // banco sem o financeiro
}

$trend = fn(float $a, float $b) => $b > 0 ? round(($a - $b) / $b * 100, 1) : ($a > 0 ? 100.0 : 0.0);

// Uma leitura de metrics_daily cobre tudo: período, comparação, média e minigráficos.
$loadFrom = min($baseFrom, $cmpFrom, $sparkFrom);
$daily = $ids ? Metrics::dailyByWorkspace($pdo, $ids, $loadFrom, $today) : [];
$portfolioDays = function (string $a, string $b) use ($daily): array {
    $out = [];
    foreach (SalesLedger::dayRange($a, $b) as $d) {
        $s = Metrics::empty();
        foreach ($daily as $days) {
            if (!isset($days[$d])) continue;
            foreach (Metrics::FIELDS as $f) $s[$f] += $days[$d][$f];
        }
        $out[] = ['day' => $d] + Metrics::finish($s);
    }
    return $out;
};
$sumRows = function (array $rows): array {
    $s = Metrics::empty();
    foreach ($rows as $r) foreach (Metrics::FIELDS as $f) $s[$f] += $r[$f];
    return Metrics::finish($s);
};

$curDays = $portfolioDays($from, $end);
$cur = $sumRows($curDays);
$spark = $portfolioDays($sparkFrom, $sparkTo);

// Comparação e gráfico.
$byWsNow = [];
if ($period === 'today') {
    $hToday = $ids ? Metrics::hourly($pdo, $ids, $today, true) : ['hours' => array_map(fn($h) => ['hour' => $h] + Metrics::empty(), range(0, 23)), 'by_workspace' => []];
    $hYest = $ids ? Metrics::hourly($pdo, $ids, $day(-1)) : $hToday;
    $prev = $sumRows(array_slice($hYest['hours'], 0, $hour + 1)); // ontem até esta hora
    $prevFull = $sumRows($hYest['hours']);
    $cumul = function (array $hours, int $until): array {
        $acc = 0.0; $out = [];
        foreach ($hours as $i => $h) { if ($i > $until) break; $acc += $h['pages_revenue']; $out[] = round($acc, 2); }
        return $out;
    };
    $chart = [
        'mode'           => 'hour',
        'cumulative'     => true,
        'labels'         => array_map(fn($h) => sprintf('%02dh', $h), range(0, 23)),
        'current'        => $cumul($hToday['hours'], $hour),
        'previous'       => $cumul($hYest['hours'], 23),
        'current_label'  => 'Hoje',
        'previous_label' => 'Ontem',
        'previous_total' => $prevFull['pages_revenue'],
    ];
    // Vendendo agora: alguma venda (rifa ou páginas) nesta hora ou na anterior.
    $selling = 0;
    foreach ($hToday['by_workspace'] as $ws => $hrs) {
        if (!isset($clients[$ws])) continue;
        foreach ([$hour, $hour - 1] as $h) {
            if ($h >= 0 && isset($hrs[$h]) && ($hrs[$h]['pix_paid'] > 0 || $hrs[$h]['raffle_sales'] > 0)) { $selling++; break; }
        }
    }
    // Média do próprio cliente: 7 dias anteriores até a mesma hora.
    $baseline = $ids ? Metrics::hoursUntil($pdo, $ids, $baseFrom, $baseTo, $hour) : [];
    $sellingLabel = 'vendendo na última hora';
} else {
    $prevDays = $portfolioDays($cmpFrom, $cmpTo);
    // Hoje ainda está pela metade: o último dia do período anterior entra só até esta mesma hora.
    $prevSameHour = ($ids && $endsToday) ? Metrics::hoursUntil($pdo, $ids, $cmpTo, $cmpTo, $hour) : [];
    $prev = $endsToday ? $sumRows(array_merge(array_slice($prevDays, 0, -1), array_values($prevSameHour))) : $sumRows($prevDays);
    $cumulDays = function (array $days): array {
        $acc = 0.0; $out = [];
        foreach ($days as $d) { $acc += $d['pages_revenue']; $out[] = round($acc, 2); }
        return $out;
    };
    $chart = [
        'mode'           => 'day',
        'cumulative'     => true,
        'labels'         => array_map(fn($d) => implode('/', array_reverse(explode('-', substr($d['day'], 5)))), $curDays),
        'current'        => $cumulDays($curDays),
        'previous'       => $cumulDays($prevDays),
        'current_label'  => $P['label'],
        'previous_label' => 'Período anterior',
        'previous_total' => $prev['pages_revenue'],
    ];
    $selling = 0;
    foreach ($daily as $ws => $days) {
        $s = Metrics::sum($days, $from, $end);
        if (isset($clients[$ws]) && ($s['pix_paid'] > 0 || $s['raffle_sales'] > 0)) $selling++;
    }
    $baseline = [];
    foreach ($daily as $ws => $days) $baseline[$ws] = Metrics::sum($days, $baseFrom, $baseTo);
    // Para a média esperada de hoje (parcial): 7 dias anteriores até esta hora.
    $todayBase = $ids ? Metrics::hoursUntil($pdo, $ids, $day(-7), $day(-1), $hour) : [];
    $sellingLabel = 'com vendas no período';
}

// Lista de clientes.
$rows = [];
$critical = [];
foreach ($clients as $id => $c) {
    $days = $daily[$id] ?? [];
    $s = Metrics::sum($days, $from, $end);
    $baseTotal = (float)($baseline[$id]['pages_revenue'] ?? 0);
    $baseAvg = $baseDays > 0 ? $baseTotal / $baseDays : 0.0;   // média por dia (ou até esta hora, em "hoje")
    // Esperado no período: dias completos pela média diária + hoje só até esta hora.
    $expected = $period === 'today' ? $baseAvg
        : ($endsToday ? $baseAvg * ($n - 1) + (float)($todayBase[$id]['pages_revenue'] ?? 0) / 7 : $baseAvg * $n);
    $variation = $expected > 0 ? round(($s['pages_revenue'] - $expected) / $expected * 100, 1) : null;
    $reasons = [];
    $health = 'ok';
    // Queda só conta quando o cliente costuma fazer pelo menos 3 vendas nesse intervalo (evita alarme de madrugada).
    $expectedSales = $baseDays > 0 ? (float)($baseline[$id]['pix_paid'] ?? 0) / $baseDays * ($period === 'today' ? 1 : $n) : 0.0;
    if ($expectedSales < 3) $variationForHealth = null; else $variationForHealth = $variation;
    if ($variationForHealth !== null && $variationForHealth < -40) { $health = 'bad'; $reasons[] = 'Faturamento ' . abs((int)round($variation)) . '% abaixo da média'; }
    elseif ($variationForHealth !== null && $variationForHealth < -20) { $health = 'att'; $reasons[] = 'Faturamento ' . abs((int)round($variation)) . '% abaixo da média'; }
    if ($s['pix_generated'] >= 10 && $s['pix_rate'] < 45) { $health = 'bad'; $reasons[] = 'Só ' . (int)round($s['pix_rate']) . '% dos Pix foram pagos'; }
    if ($health === 'ok' && $s['pages_revenue'] <= 0 && $expected <= 0 && $s['raffle_sales'] === 0) $health = 'idle';
    $sp = [];
    foreach (SalesLedger::dayRange($sparkFrom, $sparkTo) as $d) $sp[] = (float)($days[$d]['pages_revenue'] ?? 0);
    $row = [
        'id'             => $id,
        'name'           => $c['name'],
        'status'         => $c['status'],
        'revenue'        => $s['pages_revenue'],
        'agency_revenue' => $showAgency && isset($plans[$id]) ? $s['agency_revenue'] : null,
        'plan_label'     => $showAgency ? ($plans[$id]['plan_label'] ?? null) : null,
        'invoiced'       => $showAgency ? ($money[$id]['invoiced'] ?? 0.0) : null,
        'received'       => $showAgency ? ($money[$id]['received'] ?? 0.0) : null,
        'raffle_revenue' => $s['raffle_revenue'],
        'raffle_sales'   => $s['raffle_sales'],
        'offer_views'    => $s['offer_views'],
        'pix_paid'       => $s['pix_paid'],
        'pix_generated'  => $s['pix_generated'],
        'pix_rate'       => $s['pix_rate'],
        'accept_rate'    => $s['accept_rate'],
        'expected'       => round($expected, 2),
        'variation'      => $variation,
        'spark'          => $sp,
        'health'         => $health,
        'reasons'        => $reasons,
    ];
    $rows[] = $row;
    if ($health === 'bad') $critical[] = $row;
}
usort($rows, fn($a, $b) => [$b['revenue'], $b['raffle_revenue']] <=> [$a['revenue'], $a['raffle_revenue']]);
usort($critical, fn($a, $b) => ($a['variation'] ?? 0) <=> ($b['variation'] ?? 0));
$activeTotal = count(array_filter($clients, fn($c) => $c['status'] === 'active')) ?: count($clients);

// Saúde do sistema (última execução do agregador).
$run = Metrics::lastRun($pdo);
$minutesAgo = function (?string $utc) use ($now): ?int {
    if (!$utc) return null;
    try { return max(0, (int)floor(($now->getTimestamp() - (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp()) / 60)); }
    catch (\Exception $e) { return null; }
};
$system = null;
if ($run) {
    $age = $minutesAgo($run['ok_at']);
    $system = $run + [
        'minutes_ago'        => $age,
        'raffle_minutes_ago' => $minutesAgo($run['last_raffle_at']),
        'sale_minutes_ago'   => $minutesAgo($run['last_page_sale_at']),
        'status'             => ($age === null || $age > 60 || $run['error']) ? 'bad' : ($age > 15 ? 'att' : 'ok'),
    ];
}

$kpi = fn(string $f) => [
    'value'    => $cur[$f],
    'previous' => $prev[$f],
    'delta'    => $trend((float)$cur[$f], (float)$prev[$f]),
    'spark'    => array_map(fn($d) => $d[$f], $spark),
];

JsonResponse::success([
    'period'       => $period,
    'period_label' => $P['label'],
    'client'       => $clientFilter ?: null,
    'from'         => $from,
    'to'           => $end,
    'now'          => $now->format('Y-m-d H:i'),
    'hour'         => $hour,
    'compare_label'=> $period === 'today' ? 'vs ontem até esta hora' : 'vs ' . $n . ' dias anteriores', // mesmo trecho do dia no último dia
    'updated'      => ['at' => $run['ok_at'] ?? null, 'minutes_ago' => $system['minutes_ago'] ?? null],
    'has_data'     => (bool)$run,
    'show_agency'  => $showAgency,
    'kpis'         => [
        'pages_revenue'  => $kpi('pages_revenue'),
        'agency_revenue' => $showAgency ? $kpi('agency_revenue') + [
            'invoiced' => round(array_sum(array_column($money, 'invoiced')), 2),
            'received' => round(array_sum(array_column($money, 'received')), 2),
            'no_plan'  => count(array_filter($rows, fn($r) => $r['plan_label'] === null && $r['revenue'] > 0)),
        ] : null,
        'pix'            => [
            'paid'          => $cur['pix_paid'],
            'generated'     => $cur['pix_generated'],
            'rate'          => $cur['pix_rate'],
            'previous_rate' => $prev['pix_rate'],
            'delta_pp'      => round($cur['pix_rate'] - $prev['pix_rate'], 1),
            'spark'         => array_map(fn($d) => $d['pix_rate'], $spark),
        ],
        'clients'        => [
            'selling' => $selling,
            'total'   => $activeTotal,
            'label'   => $sellingLabel,
            'spark'   => array_map(function ($d) use ($daily) {
                $c = 0;
                foreach ($daily as $days) if (isset($days[$d['day']]) && ($days[$d['day']]['pix_paid'] > 0 || $days[$d['day']]['raffle_sales'] > 0)) $c++;
                return $c;
            }, $spark),
        ],
        'raffle_revenue' => $kpi('raffle_revenue'),
        'accept_rate'    => ['value' => $cur['accept_rate'], 'previous' => $prev['accept_rate']],
    ],
    'chart'        => $chart,
    'clients'      => $rows,
    'critical'     => array_slice($critical, 0, 8),
    'system'       => $system,
]);
