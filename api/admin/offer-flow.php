<?php

/**
 * Fluxo de ofertas da campanha (Hub → Fluxo de ofertas).
 *
 * GET  ?campaign_id=          → fluxo salvo + ofertas da campanha
 * POST action=save            → { campaign_id, steps:[{upsell, downsell}], no_repeat, is_active }
 * POST action=create_offer    → { campaign_id, role: upsell|downsell, layout } cria uma oferta em rascunho
 *                               já com o modelo visual escolhido
 * POST action=quick_edit      → { campaign_id, offer_id, title, price, quota_count, layout, cta_bg, anchor_price?, cta_label?, publish }
 * A lógica das ofertas mora em src/Campaigns/OfferFlowOffers.php (também usada pelo Funil de vendas novo).
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Campaigns\CampaignPage;
use App\Campaigns\OfferFlow;
use App\Campaigns\OfferFlowOffers;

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
    return OfferFlowOffers::forCampaign($pdo, $config, $targetWsId, $campaignId, $publicBase);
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
    $newId = OfferFlowOffers::create($pdo, $targetWsId, $campaign, (string)($input['role'] ?? 'upsell'), (string)($input['layout'] ?? 'vsl'));
    $created = null;
    foreach ($offersOf() as $o) if ($o['id'] === $newId) $created = $o;
    JsonResponse::send(['status' => 'success', 'message' => 'Oferta criada em rascunho.', 'offer' => $created]);
}

if ($action === 'quick_edit') {
    // Edição rápida pelo construtor do fluxo: nome, preço, números, modelo e cor do botão.
    // Salva no rascunho; com publish=true também publica (o que o comprador vê).
    $offerId = (int)($input['offer_id'] ?? 0);
    $publish = filter_var($input['publish'] ?? false, FILTER_VALIDATE_BOOLEAN);
    try {
        OfferFlowOffers::quickEdit($pdo, $targetWsId, $campaignId, $offerId, $input, $publish);
    } catch (\InvalidArgumentException $e) {
        JsonResponse::error($e->getMessage(), $e->getCode() ?: 422);
    }
    $updated = null;
    foreach ($offersOf() as $o) if ($o['id'] === $offerId) $updated = $o;
    JsonResponse::send(['status' => 'success', 'message' => $publish ? 'Oferta publicada.' : 'Rascunho salvo. Publique para valer na página.', 'offer' => $updated]);
}

JsonResponse::error('Ação inválida.', 400);
