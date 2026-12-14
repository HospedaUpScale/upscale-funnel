<?php
/**
 * upScale 2.0 — Funil de vendas (frente 11), camada Workspace do cliente.
 *
 * GET  ?ws=&campaign=&period=hoje|7d|30d   funil (rascunho ou publicado) + números por passo e por transição,
 *                                          teste A/B, selo de saúde, biblioteca de ofertas e de modelos
 * GET  ?action=history&ws=&campaign=       versões publicadas
 * POST action=save_draft   {ws, campaign, definition}
 * POST action=discard_draft {ws, campaign}
 * POST action=publish      {ws, campaign, definition?, note?}   publica (vale na hora) e grava a versão
 * POST action=restore      {ws, campaign, version}              volta para uma versão (vira versão nova)
 * POST action=toggle       {ws, campaign, is_active}            liga/desliga o funil
 * POST action=use_winner   {ws, campaign, step, role, period?}  a vencedora do A/B vira a oferta do passo (no rascunho)
 * POST action=quick_edit   {ws, campaign, offer_id, title, price, anchor_price, cta_label, publish}
 * POST action=create_offer {ws, campaign, role, layout}         oferta nova em rascunho a partir de um modelo
 * POST action=test_link    {ws, campaign, pix_test?, auto_seconds?}  pedido de teste + link da 1ª oferta do funil
 *
 * "definition" segue App\Funnel\FunnelDefinition. Aceita workspace_id/campaign_id no lugar de ws/campaign.
 * Acesso: App\Auth\Access (ver o cliente) e permissão pages.edit para qualquer escrita.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Campaigns\CampaignPage;
use App\Campaigns\Community;
use App\Campaigns\OfferFlow;
use App\Campaigns\OfferFlowOffers;
use App\Funnel\FlowVersions;
use App\Funnel\FunnelDefinition;
use App\Funnel\FunnelStats;
use App\Http\JsonResponse;
use App\Support\PixTestMode;
use App\Support\PrivateAccess;
use App\Support\PublicUrl;

header('Cache-Control: no-store');

$auth = Access::auth($wsRepo, $config);
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Faça login para ver o funil.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null];
}

$input = $request->all();
$method = $request->method();
$action = (string)($input['action'] ?? '');
$wsId = (int)($input['ws'] ?? ($input['workspace_id'] ?? 0));
if ($wsId <= 0 && !empty($auth['workspace'])) $wsId = (int)$auth['workspace']->id;
if ($wsId <= 0) JsonResponse::error('Escolha um cliente.', 422);
Access::requireWorkspace($pdo, $auth, $wsId);
if ($method === 'POST') Access::require($auth, 'pages.edit');

// Campanhas do cliente (seletor do cabeçalho). Sem campanha escolhida: a mais recente com fluxo, senão a mais recente.
$st = $pdo->prepare('SELECT id, title, status, external_campaign_id FROM campaigns WHERE workspace_id = ? ORDER BY id DESC');
$st->execute([$wsId]);
$campaigns = $st->fetchAll(PDO::FETCH_ASSOC);
$campaignId = (int)($input['campaign'] ?? ($input['campaign_id'] ?? 0));
if ($campaignId <= 0 && $campaigns) {
    $campaignId = (int)$campaigns[0]['id'];
    try {
        $f = $pdo->prepare('SELECT campaign_id FROM offer_flows WHERE workspace_id = ? ORDER BY is_active DESC, updated_at DESC LIMIT 1');
        $f->execute([$wsId]);
        $withFlow = (int)($f->fetchColumn() ?: 0);
        foreach ($campaigns as $c) if ((int)$c['id'] === $withFlow) $campaignId = $withFlow;
    } catch (\PDOException $e) {
    }
}
$campaignList = array_map(fn($c) => ['id' => (int)$c['id'], 'title' => (string)$c['title'], 'status' => (string)$c['status']], $campaigns);
if (!$campaigns && $method === 'GET' && $action === '') {
    JsonResponse::success(['campaigns' => [], 'campaign' => null]);
}
$campaign = $campaignId > 0 ? CampaignPage::campaign($pdo, $wsId, $campaignId) : null;
if (!$campaign) JsonResponse::error('Campanha não encontrada neste cliente.', 404);

$publicBase = PublicUrl::base($pdo, $wsId);
$offers = fn() => OfferFlowOffers::forCampaign($pdo, $config, $wsId, $campaignId, $publicBase);
$actor = function () use ($auth, $pdo): array {
    $name = null;
    if (!empty($auth['user_id'])) {
        $u = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $u->execute([(int)$auth['user_id']]);
        $name = $u->fetchColumn() ?: null;
    }
    if (!$name) $name = ($auth['role'] ?? '') === 'super_admin' ? 'upScale' : (!empty($auth['workspace']) ? $auth['workspace']->name : 'Painel');
    return ['user_id' => !empty($auth['user_id']) ? (int)$auth['user_id'] : null, 'name' => $name];
};
$needMigration = fn(\PDOException $e) => JsonResponse::error(FlowVersions::NEED_MIGRATION, 503, ['detail_code' => 'migration_0053']);
$validIds = fn() => array_map(fn($o) => $o['id'], $offers());
$P = \App\Support\Period::resolve(['period' => $input['period'] ?? null, 'month' => $input['month'] ?? null, 'from' => $input['from'] ?? null, 'to' => $input['to'] ?? null], '7d');
$period = $P['key'] === 'today' ? 'hoje' : $P['key'];

/* ───────────── Escritas ───────────── */

if ($method === 'POST') {
    $def = FunnelDefinition::sanitize($input['definition'] ?? []);

    if ($action === 'save_draft') {
        if ($err = FunnelDefinition::validate($def, $validIds())) JsonResponse::error($err, 422);
        try {
            FlowVersions::saveDraft($pdo, $wsId, $campaignId, $def);
        } catch (\PDOException $e) {
            $needMigration($e);
        }
        JsonResponse::success(['message' => 'Rascunho salvo.']);
    }

    if ($action === 'discard_draft') {
        try {
            FlowVersions::discardDraft($pdo, $wsId, $campaignId);
        } catch (\PDOException $e) {
            $needMigration($e);
        }
        JsonResponse::success(['message' => 'Rascunho descartado. Voltou para o que está publicado.']);
    }

    if (in_array($action, ['publish', 'toggle'], true) && ($action === 'publish' || filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN))
        && !\App\Pix\GatewayFactory::checkoutReady($pdo, $wsId)) {
        JsonResponse::error(\App\Pix\GatewayFactory::CHECKOUT_MISSING, 409, ['code' => 'checkout_missing']);
    }

    if ($action === 'publish') {
        if (!isset($input['definition'])) {
            try {
                $def = FlowVersions::draft($pdo, $wsId, $campaignId) ?? FunnelDefinition::fromFlow(OfferFlow::load($pdo, $wsId, $campaignId));
            } catch (\PDOException $e) {
                $needMigration($e);
            }
        }
        if ($err = FunnelDefinition::validate($def, $validIds(), true)) JsonResponse::error($err, 422);
        $note = mb_substr(trim(strip_tags((string)($input['note'] ?? ''))), 0, 160) ?: 'Publicado';
        try {
            $no = FlowVersions::publish($pdo, $wsId, $campaignId, $def, $actor(), $note);
        } catch (\PDOException $e) {
            $needMigration($e);
        }
        $flow = OfferFlow::load($pdo, $wsId, $campaignId);
        $msg = 'Funil publicado (versão ' . $no . ').' . ($flow && !$flow['is_active'] ? ' Ele está desligado: ligue para valer para os compradores.' : ' Já vale para os próximos compradores.');
        JsonResponse::success(['message' => $msg, 'version' => $no]);
    }

    if ($action === 'restore') {
        $v = (int)($input['version'] ?? 0);
        try {
            $old = FlowVersions::version($pdo, $wsId, $campaignId, $v);
            if ($old === null) JsonResponse::error('Versão não encontrada.', 404);
            if ($err = FunnelDefinition::validate($old, $validIds(), true)) JsonResponse::error('Não dá para voltar para a versão ' . $v . ': ' . $err, 422);
            $no = FlowVersions::restore($pdo, $wsId, $campaignId, $v, $actor());
        } catch (\PDOException $e) {
            $needMigration($e);
        }
        JsonResponse::success(['message' => 'Pronto: o funil voltou para a versão ' . $v . ' (salva como versão ' . $no . ').', 'version' => $no]);
    }

    if ($action === 'toggle') {
        $on = filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $flow = OfferFlow::load($pdo, $wsId, $campaignId);
        if ($on && (!$flow || !$flow['steps'])) JsonResponse::error('Publique o funil antes de ligar.', 422);
        if ($flow) FlowVersions::setActive($pdo, $wsId, $campaignId, $on);
        JsonResponse::success(['message' => $on ? 'Funil ligado. Os próximos compradores já passam por ele.' : 'Funil desligado. Os compradores voltam para a oferta única da campanha, como antes do funil.', 'is_active' => $on]);
    }

    if ($action === 'use_winner') {
        $step = (int)($input['step'] ?? -1);
        $role = (string)($input['role'] ?? 'upsell');
        try {
            $cur = FlowVersions::draft($pdo, $wsId, $campaignId) ?? FunnelDefinition::fromFlow(OfferFlow::load($pdo, $wsId, $campaignId));
        } catch (\PDOException $e) {
            $needMigration($e);
        }
        $s = $cur['steps'][$step] ?? null;
        $b = $s['ab'][$role]['offer_id'] ?? null;
        if (!$s || !$b) JsonResponse::error('Este passo não tem teste A/B.', 422);
        [$from, $to] = [$P['from'], $P['to']];
        $stats = FunnelStats::offerStats($pdo, $wsId, [$s[$role], $b], $from, $to);
        $res = FunnelStats::abWinner(['offer_id' => (int)$s[$role]] + $stats[(int)$s[$role]], ['offer_id' => (int)$b] + $stats[(int)$b]);
        $winner = (int)($input['offer_id'] ?? 0) ?: $res['winner'];
        if (!$winner) JsonResponse::error('Ainda não há vencedora: ' . $res['message'], 422);
        $new = FunnelDefinition::useWinner($cur, $step, $role, $winner);
        try {
            FlowVersions::saveDraft($pdo, $wsId, $campaignId, $new);
        } catch (\PDOException $e) {
            $needMigration($e);
        }
        JsonResponse::success(['message' => 'A vencedora ficou no passo. Publique para valer.', 'definition' => $new]);
    }

    if ($action === 'quick_edit') {
        $offerId = (int)($input['offer_id'] ?? 0);
        $publish = filter_var($input['publish'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $edit = array_intersect_key($input, array_flip(['title', 'price', 'anchor_price', 'cta_label', 'layout', 'cta_bg', 'quota_count']));
        try {
            OfferFlowOffers::quickEdit($pdo, $wsId, $campaignId, $offerId, $edit, $publish);
        } catch (\InvalidArgumentException $e) {
            JsonResponse::error($e->getMessage(), $e->getCode() ?: 422);
        }
        $updated = null;
        foreach ($offers() as $o) if ($o['id'] === $offerId) $updated = $o;
        JsonResponse::success(['message' => $publish ? 'Oferta salva e publicada.' : 'Oferta salva em rascunho. Publique a oferta para valer na página.', 'offer' => $updated]);
    }

    if ($action === 'create_offer') {
        $newId = OfferFlowOffers::create($pdo, $wsId, $campaign, (string)($input['role'] ?? 'upsell'), (string)($input['layout'] ?? 'vsl'));
        $created = null;
        foreach ($offers() as $o) if ($o['id'] === $newId) $created = $o;
        JsonResponse::success(['message' => 'Oferta criada em rascunho. Ajuste no Estúdio e publique.', 'offer' => $created]);
    }

    if ($action === 'test_link') {
        // Jornada de teste: um pedido de teste (não conta como venda) e o link da 1ª oferta do funil publicado.
        $flow = OfferFlow::load($pdo, $wsId, $campaignId);
        if (!$flow || !$flow['steps']) JsonResponse::error('Publique o funil antes de testar.', 422);
        $ext = 'teste-funil-' . bin2hex(random_bytes(4));
        $token = 'tk_' . bin2hex(random_bytes(16));
        $resolved = OfferFlow::resolve($flow, OfferFlow::buyerSeed($ext, $token));
        $resolved['rules'] = null; // o teste ignora horário e ticket mínimo
        $servable = OfferFlow::servableIds($pdo, $wsId, $campaignId);
        $entryId = OfferFlow::entry($resolved, $servable, []);
        if (!$entryId) JsonResponse::error('Nenhuma oferta do funil está publicada. Publique as ofertas no Estúdio e tente de novo.', 422);
        $slug = $pdo->prepare('SELECT slug FROM upsell_offers WHERE id = ? AND workspace_id = ?');
        $slug->execute([$entryId, $wsId]);
        $slug = (string)$slug->fetchColumn();
        $pdo->prepare("INSERT INTO order_access_tokens (token, workspace_id, external_order_id, customer_name, base_amount, is_paid, bonus_entitled, expires_at)
            VALUES (?, ?, ?, 'Teste do funil', 0, 0, 0, ?)")->execute([$token, $wsId, $ext, date('Y-m-d H:i:s', time() + 2 * 3600)]);

        $notes = [];
        if (!$flow['is_active']) $notes[] = 'O funil está desligado: a página abre, mas os botões ainda não seguem para o próximo passo. Ligue o funil para testar o caminho inteiro.';
        try {
            if (FlowVersions::draft($pdo, $wsId, $campaignId)) $notes[] = 'Você tem mudanças no rascunho: o teste mostra o que está publicado.';
        } catch (\PDOException $e) {
        }
        $unpub = [];
        foreach ($offers() as $o) if (!$o['is_published'] && in_array($o['id'], FunnelDefinition::offerIds(FunnelDefinition::fromFlow($flow)), true)) $unpub[] = $o['title'];
        if ($unpub) $notes[] = 'Estas ofertas estão em rascunho e serão puladas: ' . implode(', ', $unpub) . '.';
        $pix = null;
        if (filter_var($input['pix_test'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            try {
                PixTestMode::enable($pdo, $wsId);
                try {
                    PixTestMode::setAuto($pdo, $wsId, (int)($input['auto_seconds'] ?? 0));
                } catch (\PDOException $e) {
                }
                $pix = ['until' => PixTestMode::untilIso($pdo, $wsId), 'auto_seconds' => PixTestMode::autoSeconds($pdo, $wsId)];
            } catch (\PDOException $e) {
                $notes[] = 'Não deu para ligar o Pix de teste neste servidor (migração 0032).';
            }
        }
        JsonResponse::success(['url' => $publicBase . '/o/' . rawurlencode($slug) . '?token=' . urlencode($token), 'notes' => $notes, 'pix_test' => $pix,
            'message' => 'Abrimos a jornada de teste numa aba nova.']);
    }

    JsonResponse::error('Ação inválida.', 400);
}

/* ───────────── Leituras ───────────── */

if ($action === 'history') {
    try {
        $list = FlowVersions::history($pdo, $wsId, $campaignId);
    } catch (\PDOException $e) {
        $list = [];
    }
    JsonResponse::success(['versions' => $list]);
}

$flow = OfferFlow::load($pdo, $wsId, $campaignId);
$published = FunnelDefinition::fromFlow($flow);
$draft = null;
$migrated = true;
try {
    $draft = FlowVersions::draft($pdo, $wsId, $campaignId);
} catch (\PDOException $e) {
    $migrated = false;
}
$offerList = $offers();
$byId = [];
foreach ($offerList as $o) $byId[$o['id']] = $o;

$shown = $draft ?? $published;
if (!$flow && !$draft) {
    // Ainda sem funil: sugere o passo 1 com o upsell e o downsell que a campanha já tem.
    $up = null; $down = null;
    foreach ($offerList as $o) {
        if ($o['role'] === 'upsell' && !$up) $up = $o['id'];
        if ($o['role'] === 'downsell' && !$down) $down = $o['id'];
    }
    if ($up) $shown['steps'] = [['upsell' => $up, 'downsell' => $down, 'ab' => ['upsell' => null, 'downsell' => null]]];
}
// Ofertas que sumiram (apagadas/desativadas) saem da tela para não quebrar o desenho.
foreach ($shown['steps'] as $i => &$s) {
    if ($s['downsell'] && !isset($byId[$s['downsell']])) $s['downsell'] = null;
    foreach (OfferFlow::ROLES as $r) if ($s['ab'][$r] && !isset($byId[$s['ab'][$r]['offer_id']])) $s['ab'][$r] = null;
}
unset($s);
$shown['steps'] = array_values(array_filter($shown['steps'], fn($s) => isset($byId[$s['upsell']])));

[$from, $to] = [$P['from'], $P['to']];
$stats = FunnelStats::offerStats($pdo, $wsId, array_keys($byId), $from, $to);
$health = FunnelStats::health($pdo, $wsId, array_keys($byId));

// Colunas do canvas (um passo = upsell + downsell, somando as variantes do A/B) e o teste de cada passo.
$columns = [];
$ab = [];
foreach ($shown['steps'] as $i => $s) {
    $col = ['views' => 0, 'accepts' => 0, 'revenue' => 0.0, 'down' => null];
    foreach (array_filter([$s['upsell'], $s['ab']['upsell']['offer_id'] ?? null]) as $id) {
        $col['views'] += $stats[$id]['views'] ?? 0;
        $col['accepts'] += $stats[$id]['accepts'] ?? 0;
        $col['revenue'] += $stats[$id]['revenue'] ?? 0;
    }
    if ($s['downsell']) {
        $col['down'] = ['views' => 0, 'accepts' => 0];
        foreach (array_filter([$s['downsell'], $s['ab']['downsell']['offer_id'] ?? null]) as $id) {
            $col['down']['views'] += $stats[$id]['views'] ?? 0;
            $col['down']['accepts'] += $stats[$id]['accepts'] ?? 0;
        }
    }
    $columns[] = $col;
    foreach (OfferFlow::ROLES as $r) {
        $b = $s['ab'][$r]['offer_id'] ?? null;
        if (!$b || !$s[$r]) continue;
        $ab[] = ['step' => $i, 'role' => $r, 'a' => (int)$s[$r], 'b' => (int)$b, 'share_b' => $s['ab'][$r]['share']]
            + FunnelStats::abWinner(['offer_id' => (int)$s[$r]] + ($stats[$s[$r]] ?? ['views' => 0, 'accepts' => 0]), ['offer_id' => (int)$b] + ($stats[$b] ?? ['views' => 0, 'accepts' => 0]));
    }
}
$entry = FunnelStats::entryCount($pdo, $wsId, $campaign, $from, $to);
$trans = FunnelStats::transitions($columns, $entry);

// Fim do funil: a live (quando está no ar), senão o Grupo VIP (quando ligado), senão os números do comprador.
$end = ['type' => 'numbers', 'title' => 'Números do comprador', 'detail' => 'Confirmação da compra e os números da rifa.', 'url' => ''];
$room = \App\Live\LiveRoom::forCampaign($pdo, $wsId, $campaignId);
$community = $flow['community'] ?? Community::defaults();
if ($room && !empty($room['is_live'])) {
    $end = ['type' => 'live', 'title' => 'Live no ar', 'detail' => 'Enquanto a live está no ar, o comprador termina o funil na sala da live.',
        'url' => PrivateAccess::previewUrl($config, $publicBase . '/l/' . $room['slug'])];
} elseif (!empty($community['enabled']) && !empty($community['group_url']) && !empty($flow['community_slug'])) {
    $end = ['type' => 'community', 'title' => (string)($community['group_name'] ?: 'Grupo VIP'), 'detail' => 'Página do grupo no WhatsApp no fim do funil.',
        'url' => PrivateAccess::previewUrl($config, $publicBase . '/g/' . $flow['community_slug'])];
}

$totals = ['views' => 0, 'accepts' => 0, 'revenue' => 0.0];
foreach (FunnelDefinition::offerIds($shown) as $id) {
    $totals['accepts'] += $stats[$id]['accepts'] ?? 0;
    $totals['revenue'] += $stats[$id]['revenue'] ?? 0;
}
$totals['revenue'] = round($totals['revenue'], 2);
$firstViews = $columns[0]['views'] ?? 0;

$studio = fn(int $id) => '/hub/v2/estudio.html?ws=' . $wsId . '&offer_id=' . $id;
foreach ($offerList as &$o) {
    $o['stats'] = $stats[$o['id']] + ['accept_rate' => FunnelStats::rate($stats[$o['id']]['accepts'], $stats[$o['id']]['views'])];
    $o['health'] = $health[$o['id']] ?? ['devices' => null, 'errors' => null];
    $o['studio_url'] = $studio($o['id']);
}
unset($o);

JsonResponse::success([
    'campaigns' => $campaignList,
    'campaign' => ['id' => (int)$campaign['id'], 'title' => (string)$campaign['title']],
    'period' => ['key' => $period, 'from' => $from, 'to' => $to, 'label' => $P['label']],
    'status' => [
        'has_flow' => (bool)$flow,
        'is_active' => (bool)($flow['is_active'] ?? false),
        'published_steps' => count($flow['steps'] ?? []),
        'has_draft' => $draft !== null && !FunnelDefinition::same($draft, $published),
        'version' => $flow ? FlowVersions::lastVersion($pdo, $flow['id']) : 0,
        'migrated' => $migrated,
    ],
    'definition' => $shown,
    'published' => $published,
    'offers' => $offerList,
    'models' => OfferFlowOffers::MODELS,
    'columns' => $columns,
    'transitions' => $trans,
    'ab' => $ab,
    'entry' => ['count' => $entry, 'estimated' => $entry === null],
    'end' => $end,
    'kpis' => [
        'buyers' => $entry,
        'reached_first' => $firstViews,
        'reached_first_pct' => $entry ? FunnelStats::rate(min($firstViews, $entry), $entry) : null,
        'accepts' => $totals['accepts'],
        'revenue' => $totals['revenue'],
        'per_buyer' => $entry ? round($totals['revenue'] / $entry, 2) : null,
    ],
    'max_steps' => OfferFlow::MAX_STEPS,
    'ab_min_views' => FunnelStats::AB_MIN_VIEWS,
    'can_edit' => Access::can($auth, 'pages.edit'),
]);
