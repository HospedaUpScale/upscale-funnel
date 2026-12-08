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

$offersOf = function () use ($pdo, $targetWsId, $campaignId, $publicBase, $config): array {
    $st = $pdo->prepare("SELECT id, title, price, quota_count, slug, offer_role, is_published, is_active, theme_config, draft_config, published_config FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND is_active = 1 AND offer_role IN ('upsell', 'downsell') ORDER BY id ASC");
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
            'public_url' => \App\Support\PrivateAccess::previewUrl($config, $publicBase . '/o/' . $o['slug']),
            'pending' => (function () use ($o, $draft) {
                // Rascunho com mudanças que ainda não estão na página publicada.
                if (empty($o['is_published']) || !$draft) return false;
                $pub = json_decode((string)($o['published_config'] ?? ''), true) ?: [];
                $k = fn($c) => [(string)($c['title'] ?? ''), round((float)($c['price'] ?? 0), 2), (int)($c['quota_count'] ?? 0), (string)($c['theme']['layout'] ?? ''), (string)($c['theme']['cta_bg'] ?? '')];
                return $pub ? $k($pub) !== $k($draft) : false;
            })(),
        ];
    }
    return $out;
};

// Link de prévia da Comunidade VIP (abre no domínio do cliente sem precisar de compra)
$communityUrlOf = function (?array $flow) use ($config, $publicBase): string {
    if (!$flow || empty($flow['community_slug'])) return '';
    return \App\Support\PrivateAccess::previewUrl($config, $publicBase . '/g/' . $flow['community_slug']);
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
        $flow = ['id' => 0, 'campaign_id' => $campaignId, 'steps' => $up ? [['upsell' => $up, 'downsell' => $down]] : [], 'no_repeat' => true, 'is_active' => false,
            'community' => \App\Campaigns\Community::defaults(), 'community_slug' => ''];
    }
    JsonResponse::send(['status' => 'success', 'flow' => $flow, 'offers' => $offers, 'max_steps' => OfferFlow::MAX_STEPS, 'community_url' => $communityUrlOf($flow),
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
    // Comunidade VIP no fim do fluxo (página verde com o link do grupo)
    if (is_array($input['community'] ?? null)) {
        $current = OfferFlow::load($pdo, $targetWsId, $campaignId);
        $community = \App\Campaigns\Community::sanitize($input['community'], $current['community'] ?? []);
        $cslug = (string)($current['community_slug'] ?? '');
        if ($cslug === '') $cslug = 'vip-' . bin2hex(random_bytes(5));
        try {
            $pdo->prepare('UPDATE offer_flows SET community = ?, community_slug = ? WHERE workspace_id = ? AND campaign_id = ?')
                ->execute([json_encode($community, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $cslug, $targetWsId, $campaignId]);
        } catch (\PDOException $e) {
            JsonResponse::error('O servidor ainda não tem a atualização da Comunidade VIP. Faça a implantação e tente de novo.', 500);
        }
    }
    $saved = OfferFlow::load($pdo, $targetWsId, $campaignId);
    JsonResponse::send(['status' => 'success', 'message' => 'Fluxo salvo.', 'flow' => $saved, 'community_url' => $communityUrlOf($saved)]);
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

if ($action === 'quick_edit') {
    // Edição rápida pelo construtor do fluxo: nome, preço, números, modelo e cor do botão.
    // Salva no rascunho; com publish=true também publica (o que o comprador vê).
    $offerId = (int)($input['offer_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND is_active = 1");
    $st->execute([$offerId, $targetWsId, $campaignId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) JsonResponse::error('Oferta não encontrada nesta campanha.', 404);

    $stored = json_decode((string)($row['theme_config'] ?? ''), true) ?: [];
    $draft = json_decode((string)($row['draft_config'] ?? ''), true) ?: [];
    $theme = array_merge($stored, is_array($draft['theme'] ?? null) ? $draft['theme'] : []);

    $title = mb_substr(trim(strip_tags((string)($input['title'] ?? ($draft['title'] ?? $row['title'])))), 0, 120);
    if ($title === '') JsonResponse::error('Dê um nome para a oferta.', 422);
    $price = round((float)str_replace(',', '.', (string)($input['price'] ?? ($draft['price'] ?? $row['price']))), 2);
    if ($price <= 0 || $price > 100000) JsonResponse::error('Preço inválido.', 422);
    $quotas = (int)($input['quota_count'] ?? ($draft['quota_count'] ?? $row['quota_count']));
    if ($quotas < 1 || $quotas > 1000000) JsonResponse::error('Quantidade de números inválida.', 422);

    $patch = [];
    if (isset($input['layout']) && in_array($input['layout'], OfferTheme::LAYOUTS, true)) {
        $patch['layout'] = $input['layout'];
        $patch['mechanic'] = ['roleta' => 'wheel', 'raspadinha' => 'scratch'][$input['layout']] ?? 'direct';
    }
    if (isset($input['cta_bg']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$input['cta_bg'])) {
        $patch['cta_bg'] = $input['cta_bg'];
        $patch['accent_color'] = $input['cta_bg'];
    }
    $theme = OfferTheme::fromInput(['theme' => $patch], $theme, $title, $price);

    $slug = (string)($draft['slug'] ?? '') ?: (string)$row['slug'];
    if ($slug === '') $slug = ($row['offer_role'] === 'downsell' ? 'downsell-' : 'oferta-') . $campaignId . '-' . bin2hex(random_bytes(3));
    $full = array_merge([
        'subtitle' => (string)$row['subtitle'], 'vturb_account_id' => (string)$row['vturb_account_id'], 'vturb_player_id' => (string)$row['vturb_player_id'],
        'legacy_checkout_url' => (string)$row['legacy_checkout_url'], 'checkout_mode' => (string)($row['checkout_mode'] ?: 'pix_native'),
    ], $draft, ['title' => $title, 'price' => $price, 'quota_count' => $quotas, 'slug' => $slug, 'theme' => $theme, 'updated_at' => date('Y-m-d H:i:s')]);
    $fullJson = json_encode($full, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $publish = filter_var($input['publish'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($publish) {
        $dup = $pdo->prepare('SELECT id FROM upsell_offers WHERE slug = ? AND id <> ? LIMIT 1');
        $dup->execute([$slug, $offerId]);
        if ($dup->fetch()) {
            $slug .= '-' . bin2hex(random_bytes(2));
            $full['slug'] = $slug;
            $fullJson = json_encode($full, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $pdo->prepare('UPDATE upsell_offers SET title = ?, price = ?, quota_count = ?, slug = ?, theme_config = ?, draft_config = ?, published_config = ?,
            is_published = 1, published_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$title, $price, $quotas, $slug, $themeJson, $fullJson, $fullJson, $offerId]);
    } else {
        $pdo->prepare('UPDATE upsell_offers SET draft_config = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$fullJson, $offerId]);
    }
    $updated = null;
    foreach ($offersOf() as $o) if ($o['id'] === $offerId) $updated = $o;
    JsonResponse::send(['status' => 'success', 'message' => $publish ? 'Oferta publicada.' : 'Rascunho salvo. Publique para valer na página.', 'offer' => $updated]);
}

JsonResponse::error('Ação inválida.', 400);
