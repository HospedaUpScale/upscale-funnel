<?php

/**
 * Fluxo de ofertas da campanha (Hub → Fluxo de ofertas).
 *
 * GET  ?campaign_id=          → fluxo salvo + ofertas da campanha
 * POST action=save            → { campaign_id, steps:[{upsell, downsell}], no_repeat, is_active }
 * POST action=create_offer    → { campaign_id, role: upsell|downsell, layout } cria uma oferta em rascunho
 *                               já com o modelo visual escolhido
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Campaigns\CampaignPage;
use App\Campaigns\OfferFlow;
use App\Support\OfferTheme;

$token = AdminAuth::extractBearerToken();
$adminAuth = new AdminAuth($wsRepo, $config['super_admin_token'] ?? '');
$auth = $adminAuth->authenticate($token);
if (!$auth && ($config['app_env'] ?? 'production') !== 'local') {
    JsonResponse::error('Unauthorized. Admin token required.', 401);
}

$input = $request->all();
$targetWsId = (int)($request->get('workspace_id') ?? ($input['workspace_id'] ?? ($auth['workspace']->id ?? 1)));
if ($targetWsId === 0) $targetWsId = ($auth && $auth['workspace']) ? $auth['workspace']->id : 1;
if ($auth && $auth['role'] !== 'super_admin' && $auth['workspace']->id !== $targetWsId) {
    $allowedIds = array_map(fn($w) => $w->id, $wsRepo->findDescendants($auth['workspace']->id));
    if (!in_array($targetWsId, $allowedIds, true)) JsonResponse::error('Acesso negado para esta campanha.', 403);
}

$campaignId = (int)($request->get('campaign_id') ?? ($input['campaign_id'] ?? 0));
$campaign = $campaignId > 0 ? CampaignPage::campaign($pdo, $targetWsId, $campaignId) : null;
if (!$campaign) JsonResponse::error('Selecione uma campanha deste workspace.', 422);

$publicBase = \App\Support\PublicUrl::base($pdo, $targetWsId);

$offersOf = function () use ($pdo, $targetWsId, $campaignId, $publicBase): array {
    $st = $pdo->prepare("SELECT id, title, price, quota_count, slug, offer_role, is_published, is_active, theme_config, draft_config FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND is_active = 1 AND offer_role IN ('upsell', 'downsell') ORDER BY id ASC");
    $st->execute([$targetWsId, $campaignId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $theme = json_decode((string)($o['theme_config'] ?? ''), true) ?: [];
        $draft = json_decode((string)($o['draft_config'] ?? ''), true) ?: [];
        $t = array_merge($theme, is_array($draft['theme'] ?? null) ? $draft['theme'] : []);
        $layout = OfferTheme::LEGACY_LAYOUTS[$t['layout'] ?? ''] ?? ($t['layout'] ?? '');
        if (!in_array($layout, OfferTheme::LAYOUTS, true)) $layout = OfferTheme::layoutForMechanic($t['mechanic'] ?? null, (string)$o['offer_role']);
        $out[] = [
            'id' => (int)$o['id'],
            'title' => (string)($draft['title'] ?? $o['title']),
            'price' => (float)($draft['price'] ?? $o['price']),
            'quota_count' => (int)($draft['quota_count'] ?? $o['quota_count']),
            'role' => (string)$o['offer_role'],
            'is_published' => (bool)$o['is_published'],
            'layout' => $layout,
            'mechanic' => (string)($t['mechanic'] ?? 'scratch'),
            'color' => (string)($t['cta_bg'] ?? ($t['primary_color'] ?? '#1764FF')),
            'has_video' => !empty($t['vturb_embed']) || !empty($t['video_src']),
            'public_url' => $publicBase . '/o/' . $o['slug'],
        ];
    }
    return $out;
};

if ($request->method() === 'GET') {
    $flow = OfferFlow::load($pdo, $targetWsId, $campaignId);
    $offers = $offersOf();
    if (!$flow) {
        // Ainda sem fluxo: sugere a etapa 1 com o upsell e o downsell que a campanha já tem.
        $up = null; $down = null;
        foreach ($offers as $o) {
            if ($o['role'] === 'upsell' && !$up) $up = $o['id'];
            if ($o['role'] === 'downsell' && !$down) $down = $o['id'];
        }
        $flow = ['id' => 0, 'campaign_id' => $campaignId, 'steps' => $up ? [['upsell' => $up, 'downsell' => $down]] : [], 'no_repeat' => true, 'is_active' => false];
    }
    JsonResponse::send(['status' => 'success', 'flow' => $flow, 'offers' => $offers, 'max_steps' => OfferFlow::MAX_STEPS,
        'campaign' => ['id' => (int)$campaign['id'], 'title' => (string)$campaign['title']]]);
}

$action = (string)($request->get('action') ?? ($input['action'] ?? ''));

if ($action === 'save') {
    $steps = OfferFlow::normalizeSteps(is_array($input['steps'] ?? null) ? $input['steps'] : []);
    $valid = array_column($offersOf(), 'id');
    $used = [];
    foreach ($steps as $s) {
        foreach ([$s['upsell'], $s['downsell']] as $id) {
            if ($id === null) continue;
            if (!in_array($id, $valid, true)) JsonResponse::error('Uma das ofertas do fluxo não pertence a esta campanha.', 422);
            if (in_array($id, $used, true)) JsonResponse::error('A mesma oferta aparece duas vezes no fluxo. Cada etapa precisa de uma oferta diferente.', 422);
            $used[] = $id;
        }
    }
    $noRepeat = filter_var($input['no_repeat'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    $isActive = filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    $json = json_encode($steps);
    $exists = OfferFlow::load($pdo, $targetWsId, $campaignId);
    if ($exists) {
        $pdo->prepare('UPDATE offer_flows SET steps = ?, no_repeat = ?, is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE workspace_id = ? AND campaign_id = ?')
            ->execute([$json, $noRepeat, $isActive, $targetWsId, $campaignId]);
    } else {
        $pdo->prepare('INSERT INTO offer_flows (workspace_id, campaign_id, steps, no_repeat, is_active) VALUES (?, ?, ?, ?, ?)')
            ->execute([$targetWsId, $campaignId, $json, $noRepeat, $isActive]);
    }
    JsonResponse::send(['status' => 'success', 'message' => 'Fluxo salvo.', 'flow' => OfferFlow::load($pdo, $targetWsId, $campaignId)]);
}

if ($action === 'create_offer') {
    $role = ($input['role'] ?? 'upsell') === 'downsell' ? 'downsell' : 'upsell';
    $layout = (string)($input['layout'] ?? 'vsl');
    if (!in_array($layout, OfferTheme::LAYOUTS, true)) $layout = 'vsl';
    $presets = json_decode((string)@file_get_contents(dirname(__DIR__, 2) . '/assets/experience-presets.json'), true) ?: [];
    $presetTheme = $presets[$layout]['theme'] ?? ['layout' => $layout];

    // Preço e números sugeridos a partir do upsell que a campanha já tem (o downsell sugere a metade).
    $st = $pdo->prepare("SELECT price, quota_count FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = 'upsell' AND is_active = 1 ORDER BY id ASC LIMIT 1");
    $st->execute([$targetWsId, $campaignId]);
    $base = $st->fetch(PDO::FETCH_ASSOC) ?: ['price' => (float)$campaign['ticket_price'] ?: 90, 'quota_count' => 100];
    $price = $role === 'downsell' ? max(1, round((float)$base['price'] / 2)) : (float)$base['price'];
    $quotas = $role === 'downsell' ? max(1, (int)floor((int)$base['quota_count'] / 2)) : (int)$base['quota_count'];
    $count = (int)$pdo->query('SELECT COUNT(*) FROM upsell_offers WHERE campaign_id = ' . (int)$campaignId)->fetchColumn();
    $title = ($role === 'downsell' ? 'Downsell ' : 'Upsell ') . ($count + 1);
    $theme = OfferTheme::fromInput(['theme' => $presetTheme], [], $title, $price);
    $slug = ($role === 'downsell' ? 'downsell-' : 'oferta-') . $campaignId . '-' . bin2hex(random_bytes(3));
    $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $draft = json_encode(['title' => $title, 'subtitle' => (string)$campaign['title'], 'price' => $price, 'quota_count' => $quotas,
        'vturb_account_id' => '', 'vturb_player_id' => '', 'legacy_checkout_url' => '', 'checkout_mode' => 'pix_native',
        'slug' => $slug, 'theme' => $theme], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare("INSERT INTO upsell_offers (workspace_id, campaign_id, title, subtitle, price, quota_count, slug, is_published, is_active, offer_role, theme_config, draft_config, checkout_mode) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1, ?, ?, ?, 'pix_native')")
        ->execute([$targetWsId, $campaignId, $title, (string)$campaign['title'], $price, $quotas, $slug, $role, $themeJson, $draft]);
    $newId = (int)$pdo->lastInsertId();
    $created = null;
    foreach ($offersOf() as $o) if ($o['id'] === $newId) $created = $o;
    JsonResponse::send(['status' => 'success', 'message' => 'Oferta criada em rascunho.', 'offer' => $created]);
}

JsonResponse::error('Ação inválida.', 400);
