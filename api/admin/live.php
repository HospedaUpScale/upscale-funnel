<?php

/**
 * Sala da live (Hub → Live).
 *
 * GET  ?campaign_id=                     → sala + ofertas da live + estado atual
 * POST action=save_room   {title, video} → dados da sala
 * POST action=set_live    {is_live}      → liga/desliga "estou ao vivo"
 * POST action=save_offer  {offer_id?, title, badge, mode, price, quotas, unit_price, min, max, packages[], highlight, duration_min, cta, color}
 * POST action=delete_offer {offer_id}
 * POST action=launch      {offer_id, duration_min?} → oferta aparece para quem está na sala
 * POST action=end                         → encerra a oferta no ar
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Campaigns\CampaignPage;
use App\Live\LiveRoom;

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

$room = LiveRoom::forCampaign($pdo, $targetWsId, $campaignId, true);
if (!$room) JsonResponse::error('Faça o deploy para liberar a sala da live (migração 0040).', 503);
$publicBase = \App\Support\PublicUrl::base($pdo, $targetWsId);

$liveOffers = function () use ($pdo, $targetWsId, $campaignId): array {
    $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = 'live' AND is_active = 1 ORDER BY id ASC");
    $st->execute([$targetWsId, $campaignId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[] = LiveRoom::config($o) + ['id' => (int)$o['id']];
    }
    return $out;
};
$reload = function () use ($pdo, $targetWsId, $campaignId) { return LiveRoom::forCampaign($pdo, $targetWsId, $campaignId); };
$respond = function (?string $message = null) use ($reload, $liveOffers, $pdo, $publicBase, $targetWsId, $config) {
    $r = $reload();
    // Vendas de cada oferta da live (Pix gerados e pagos)
    $stats = [];
    try {
        $st = $pdo->prepare("SELECT o.offer_id, COUNT(*) AS pix, SUM(CASE WHEN o.status = 'paid' THEN 1 ELSE 0 END) AS pagos, SUM(CASE WHEN o.status = 'paid' THEN o.total_amount ELSE 0 END) AS valor FROM orders o JOIN upsell_offers u ON u.id = o.offer_id AND u.offer_role = 'live' WHERE o.workspace_id = ? AND u.campaign_id = ? GROUP BY o.offer_id");
        $st->execute([$targetWsId, (int)$r['campaign_id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $stats[(int)$s['offer_id']] = ['pix' => (int)$s['pix'], 'pagos' => (int)$s['pagos'], 'valor' => (float)$s['valor']];
    } catch (\PDOException $e) {}
    JsonResponse::send([
        'status' => 'success',
        'message' => $message,
        'room' => ['slug' => $r['slug'], 'title' => $r['title'], 'video' => (string)$r['video'], 'is_live' => (bool)$r['is_live'],
            'public_url' => \App\Support\PrivateAccess::previewUrl($config, $publicBase . '/l/' . $r['slug'])],
        'state' => LiveRoom::state($pdo, $r),
        'offers' => $liveOffers(),
        'stats' => $stats,
    ]);
};

if ($request->method() === 'GET') $respond();

$action = (string)($request->get('action') ?? ($input['action'] ?? ''));
$roomId = (int)$room['id'];

if ($action === 'save_room') {
    $title = mb_substr(trim(strip_tags((string)($input['title'] ?? 'Ao vivo'))), 0, 160) ?: 'Ao vivo';
    $video = trim((string)($input['video'] ?? ''));
    if (mb_strlen($video) > 32768) JsonResponse::error('O código do vídeo é grande demais.', 422);
    if ($video !== '' && LiveRoom::video($video)['type'] === 'none') {
        JsonResponse::error('Cole o link da live do YouTube, o código da VTurb ou um link https do player.', 422);
    }
    $pdo->prepare('UPDATE live_rooms SET title = ?, video = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$title, $video, $roomId]);
    $respond('Sala salva.');
}

if ($action === 'set_live') {
    $on = filter_var($input['is_live'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $pdo->prepare('UPDATE live_rooms SET is_live = ?, current_offer_id = CASE WHEN ? = 1 THEN current_offer_id ELSE NULL END, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
        ->execute([$on ? 1 : 0, $on ? 1 : 0, $roomId]);
    $respond($on ? 'Você está ao vivo. Quem comprar cai na sala da live.' : 'Live encerrada. As vendas voltam ao fluxo normal.');
}

if ($action === 'save_offer') {
    $offerId = (int)($input['offer_id'] ?? 0);
    $mode = ($input['mode'] ?? 'fixed') === 'qty' ? 'qty' : 'fixed';
    $title = mb_substr(trim(strip_tags((string)($input['title'] ?? ''))), 0, 150);
    if ($title === '') JsonResponse::error('Dê um nome para a oferta (ex.: Horário premiado).', 422);
    $price = round((float)($input['price'] ?? 0), 2);
    $quotas = (int)($input['quotas'] ?? 0);
    $unit = round((float)($input['unit_price'] ?? 0), 2);
    $min = max(1, (int)($input['min'] ?? 1));
    $max = max($min, min(LiveRoom::MAX_QTY, (int)($input['max'] ?? 1000)));
    if ($mode === 'fixed' && ($price < 0.01 || $quotas < 1)) JsonResponse::error('Informe o preço e quantos números a oferta dá.', 422);
    if ($mode === 'qty' && $unit < 0.01) JsonResponse::error('Informe o preço por número.', 422);
    $packages = array_values(array_filter(array_map('intval', (array)($input['packages'] ?? [])), fn($q) => $q >= $min && $q <= $max));
    $theme = [
        'live_mode' => $mode,
        'live_badge' => mb_substr(trim(strip_tags((string)($input['badge'] ?? 'Oferta ao vivo'))), 0, 40) ?: 'Oferta ao vivo',
        'live_unit_price' => $unit,
        'live_min' => $min,
        'live_max' => $max,
        'live_packages' => array_slice($packages, 0, 6),
        'live_highlight' => (int)($input['highlight'] ?? 0),
        'live_duration_min' => max(1, min(180, (int)($input['duration_min'] ?? 10))),
        'cta_label' => mb_substr(trim(strip_tags((string)($input['cta'] ?? 'Comprar no Pix'))), 0, 40) ?: 'Comprar no Pix',
        'cta_bg' => \App\Support\OfferTheme::color($input['color'] ?? '', '#C6FF3D', false),
        'mechanic' => 'direct',
    ];
    $subtitle = mb_substr(trim(strip_tags((string)($input['subtitle'] ?? ''))), 0, 200);
    $priceCol = $mode === 'fixed' ? $price : $unit;
    $quotaCol = $mode === 'fixed' ? $quotas : $min;
    $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($offerId > 0) {
        $st = $pdo->prepare("SELECT slug FROM upsell_offers WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND offer_role = 'live'");
        $st->execute([$offerId, $targetWsId, $campaignId]);
        $slug = $st->fetchColumn();
        if (!$slug) JsonResponse::error('Oferta da live não encontrada.', 404);
    } else {
        $slug = 'live-oferta-' . $campaignId . '-' . bin2hex(random_bytes(3));
    }
    $pub = json_encode(['title' => $title, 'subtitle' => $subtitle, 'price' => $priceCol, 'quota_count' => $quotaCol, 'checkout_mode' => 'pix_native',
        'vturb_account_id' => '', 'vturb_player_id' => '', 'legacy_checkout_url' => '', 'slug' => $slug, 'theme' => $theme], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($offerId > 0) {
        $pdo->prepare('UPDATE upsell_offers SET title = ?, subtitle = ?, price = ?, quota_count = ?, theme_config = ?, draft_config = ?, published_config = ?, is_published = 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$title, $subtitle, $priceCol, $quotaCol, $themeJson, $pub, $pub, $offerId]);
    } else {
        // Publicada desde já: só aparece para o comprador quando for lançada na sala.
        $pdo->prepare("INSERT INTO upsell_offers (workspace_id, campaign_id, title, subtitle, price, quota_count, slug, is_published, published_at, is_active, offer_role, theme_config, draft_config, published_config, checkout_mode) VALUES (?, ?, ?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP, 1, 'live', ?, ?, ?, 'pix_native')")
            ->execute([$targetWsId, $campaignId, $title, $subtitle, $priceCol, $quotaCol, $slug, $themeJson, $pub, $pub]);
    }
    $respond('Oferta da live salva.');
}

if ($action === 'delete_offer') {
    $offerId = (int)($input['offer_id'] ?? 0);
    $pdo->prepare("UPDATE upsell_offers SET is_active = 0, is_published = 0 WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND offer_role = 'live'")->execute([$offerId, $targetWsId, $campaignId]);
    $pdo->prepare('UPDATE live_rooms SET current_offer_id = NULL WHERE id = ? AND current_offer_id = ?')->execute([$roomId, $offerId]);
    $respond('Oferta removida.');
}

if ($action === 'launch') {
    $offerId = (int)($input['offer_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND offer_role = 'live' AND is_active = 1");
    $st->execute([$offerId, $targetWsId, $campaignId]);
    $offer = $st->fetch(PDO::FETCH_ASSOC);
    if (!$offer) JsonResponse::error('Oferta da live não encontrada.', 404);
    $minutes = (int)($input['duration_min'] ?? 0) ?: LiveRoom::config($offer)['duration_min'];
    $minutes = max(1, min(180, $minutes));
    // Lançar já liga o "ao vivo" (não dá para lançar oferta numa sala desligada).
    $pdo->prepare('UPDATE live_rooms SET is_live = 1, current_offer_id = ?, current_ends_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
        ->execute([$offerId, time() + $minutes * 60, $roomId]);
    $respond('Oferta no ar por ' . $minutes . ' min.');
}

if ($action === 'end') {
    $pdo->prepare('UPDATE live_rooms SET current_offer_id = NULL, current_ends_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$roomId]);
    $respond('Oferta encerrada.');
}

JsonResponse::error('Ação inválida.', 400);
