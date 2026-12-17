<?php
/**
 * upScale 2.0 — Dados do cliente por ação e por página (painel do cliente).
 *
 * GET ?ws=&period=today|7d|30d|90d|month|custom&month=&from=&to=
 *   → ações (campanhas) do cliente no período, cada uma com:
 *       rifa: compras, faturamento, ticket médio
 *       páginas: visitas, Pix gerados, vendas, conversão (vendas ÷ visitas), Pix pago ÷ gerado,
 *                faturamento, ticket, R$ por visita, % das vendas das páginas, % sobre o faturamento da ação
 *       totais: vendas das páginas, aumento sobre a ação, compradores que compraram oferta, receita por comprador,
 *               comissão da agência
 * Pix simulado (teste) não conta.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Billing\Billing;
use App\Billing\SalesLedger;
use App\Campaigns\OfferFlow;
use App\Funnel\FunnelStats;
use App\Http\JsonResponse;

header('Cache-Control: no-store');
$auth = Access::requireAuth($wsRepo, $config);
$wsId = (int)($request->get('ws') ?? $request->get('client') ?? 0);
if ($wsId <= 0) JsonResponse::error('Informe o cliente.', 422);
Access::requireWorkspace($pdo, $auth, $wsId);

$P = \App\Support\Period::resolve(['period' => $request->get('period'), 'month' => $request->get('month'), 'from' => $request->get('from'), 'to' => $request->get('to')], '7d');
[$from, $to] = [$P['from'], $P['to']];
[$startUtc, $endUtc] = SalesLedger::utcBounds($from, $to);
$pct = fn(float $a, float $b): ?float => $b > 0 ? round($a / $b * 100, 1) : null;
$showAgency = Access::can($auth, 'finance.read');
$plan = Billing::account($pdo, $wsId);

$st = $pdo->prepare('SELECT * FROM campaigns WHERE workspace_id = ? ORDER BY id DESC');
$st->execute([$wsId]);
$campaigns = $st->fetchAll(PDO::FETCH_ASSOC);

$roleLabel = ['upsell' => 'Upsell', 'downsell' => 'Downsell'];
$out = [];
foreach ($campaigns as $c) {
    $cid = (int)$c['id'];
    // Compras da rifa desta ação (uma por pedido), pela referência que a rifa manda na venda.
    $refs = array_values(array_unique(array_filter([(string)$c['external_campaign_id'], (string)$cid], fn($v) => $v !== '')));
    $raffleN = 0; $raffleRev = 0.0;
    try {
        $in = implode(',', array_fill(0, count($refs), '?'));
        $q = $pdo->prepare("SELECT external_order_id, token, base_amount FROM order_access_tokens
            WHERE workspace_id = ? AND is_paid = 1 AND raffle_campaign_ref IN ($in) AND created_at >= ? AND created_at < ?");
        $q->execute(array_merge([$wsId], $refs, [$startUtc, $endUtc]));
        $seen = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)($r['external_order_id'] ?: $r['token']);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $raffleN++;
            $raffleRev += (float)$r['base_amount'];
        }
    } catch (\PDOException $e) {}

    // Páginas: as do funil na ordem dos passos, depois as outras ofertas da ação.
    $flow = OfferFlow::load($pdo, $wsId, $cid);
    $order = [];
    foreach ($flow['steps'] ?? [] as $i => $s) {
        $order[(int)$s['upsell']] = ['step' => $i + 1, 'in_funnel' => true];
        if ($s['downsell']) $order[(int)$s['downsell']] = ['step' => $i + 1, 'in_funnel' => true];
        foreach (OfferFlow::ROLES as $r) foreach (OfferFlow::alternatives($flow, $i, $r) as $alt) if (!isset($order[(int)$alt])) $order[(int)$alt] = ['step' => $i + 1, 'in_funnel' => true];
    }
    $q = $pdo->prepare('SELECT id, title, slug, price, quota_count, offer_role, is_published, is_active FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ?');
    $q->execute([$wsId, $cid]);
    $offers = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) $offers[(int)$o['id']] = $o;
    $stats = FunnelStats::offerStats($pdo, $wsId, array_keys($offers), $from, $to);

    $pages = [];
    $pagesRev = 0.0; $pagesSales = 0; $views = 0;
    foreach ($offers as $id => $o) {
        $s = $stats[$id] ?? ['views' => 0, 'pix' => 0, 'accepts' => 0, 'revenue' => 0.0];
        if (!isset($order[$id]) && !$s['views'] && !$s['accepts']) continue; // oferta fora do funil e sem movimento
        $pagesRev += $s['revenue'];
        $pagesSales += $s['accepts'];
        $views += $s['views'];
        $step = $order[$id]['step'] ?? null;
        $pages[] = [
            'offer_id' => $id, 'title' => (string)$o['title'], 'role' => (string)$o['offer_role'],
            'label' => ($roleLabel[$o['offer_role']] ?? 'Oferta') . ($step ? ' ' . $step : ''), 'step' => $step,
            'in_funnel' => isset($order[$id]), 'published' => (bool)$o['is_published'] && (bool)$o['is_active'],
            'price' => round((float)$o['price'], 2), 'quotas' => (int)$o['quota_count'], 'slug' => (string)$o['slug'],
            'views' => $s['views'], 'pix' => $s['pix'], 'sales' => $s['accepts'], 'revenue' => round($s['revenue'], 2),
            'conversion' => $pct($s['accepts'], $s['views']), 'pix_paid_rate' => $pct($s['accepts'], $s['pix']),
            'ticket' => $s['accepts'] ? round($s['revenue'] / $s['accepts'], 2) : null,
            'per_view' => $s['views'] ? round($s['revenue'] / $s['views'], 2) : null,
        ];
    }
    foreach ($pages as &$p) {
        $p['share_pages'] = $pct($p['revenue'], $pagesRev);
        $p['share_raffle'] = $pct($p['revenue'], $raffleRev);
        $p['share_total'] = $pct($p['revenue'], $raffleRev + $pagesRev); // parte do faturamento total da ação que veio desta página
    }
    unset($p);
    usort($pages, fn($a, $b) => [$a['in_funnel'] ? 0 : 1, $a['step'] ?? 99, $a['role'] === 'upsell' ? 0 : 1] <=> [$b['in_funnel'] ? 0 : 1, $b['step'] ?? 99, $b['role'] === 'upsell' ? 0 : 1]);

    if (!$flow && !$pagesSales && !$views) continue; // ação sem funil no upScale e sem movimento nas páginas
    $firstUp = null;
    foreach ($pages as $p) if ($p['in_funnel'] && $p['step'] === 1 && $p['role'] === 'upsell') { $firstUp = $p; break; }
    $out[] = [
        'id' => $cid, 'title' => (string)$c['title'], 'raffle_id' => (string)$c['external_campaign_id'],
        'status' => (string)$c['status'],
        'funnel' => $flow ? ['active' => (bool)$flow['is_active'], 'steps' => count($flow['steps']), 'per_purchase' => OfferFlow::perPurchase($flow)] : null,
        'raffle' => ['purchases' => $raffleN, 'revenue' => round($raffleRev, 2), 'ticket' => $raffleN ? round($raffleRev / $raffleN, 2) : null],
        'pages' => $pages,
        'totals' => [
            'views' => $views, 'sales' => $pagesSales, 'revenue' => round($pagesRev, 2),
            'reached_first' => $firstUp['views'] ?? 0,
            'reached_first_rate' => $pct((float)($firstUp['views'] ?? 0), (float)$raffleN),
            'buyer_conversion' => $pct((float)$pagesSales, (float)$raffleN),
            'uplift' => $pct($pagesRev, $raffleRev),
            'per_buyer' => $raffleN ? round($pagesRev / $raffleN, 2) : null,
            'total_revenue' => round($raffleRev + $pagesRev, 2),
            'share_of_total' => $pct($pagesRev, $raffleRev + $pagesRev), // quanto do faturamento total da ação veio das páginas
            'agency' => $showAgency ? Billing::estimate($plan, $pagesRev, $pagesSales, $raffleRev, $raffleN) : null,
        ],
    ];
}

JsonResponse::send(['status' => 'success', 'ws' => $wsId, 'period' => $P['key'], 'period_label' => $P['label'], 'from' => $from, 'to' => $to,
    'plan_label' => $showAgency ? $plan['plan_label'] : null, 'has_plan' => $showAgency ? $plan['configured'] : null, 'campaigns' => $out]);
