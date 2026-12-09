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
use App\Live\LiveSession;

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
    return LiveRoom::offers($pdo, LiveRoom::forCampaign($pdo, $targetWsId, $campaignId) ?? []);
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

if ($request->method() === 'GET') {
    LiveSession::tick($pdo, $room); // fecha oferta que acabou e roda o roteiro (frente 12)
    $respond();
}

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
    LiveSession::setLive($pdo, $room, $on); // abre/fecha a sessão (relatório da live)
    $respond($on ? 'Você está ao vivo. Quem comprar cai na sala da live.' : 'Live encerrada. As vendas voltam ao fluxo normal.');
}

if ($action === 'save_offer') {
    try {
        LiveRoom::saveOffer($pdo, $targetWsId, $campaignId, $input);
    } catch (\InvalidArgumentException $e) {
        JsonResponse::error($e->getMessage(), str_contains($e->getMessage(), 'não encontrada') ? 404 : 422);
    }
    $respond('Oferta da live salva.');
}

if ($action === 'delete_offer') {
    LiveRoom::deleteOffer($pdo, $room, (int)($input['offer_id'] ?? 0));
    $respond('Oferta removida.');
}

if ($action === 'launch') {
    $offerId = (int)($input['offer_id'] ?? 0);
    $offer = LiveRoom::offerRow($pdo, $targetWsId, $campaignId, $offerId);
    if (!$offer) JsonResponse::error('Oferta da live não encontrada.', 404);
    $minutes = (int)($input['duration_min'] ?? 0) ?: LiveRoom::config($offer)['duration_min'];
    $minutes = max(1, min(180, $minutes));
    // Lançar já liga o "ao vivo" (não dá para lançar oferta numa sala desligada).
    LiveSession::launch($pdo, $room, $offer, $minutes);
    $respond('Oferta no ar por ' . $minutes . ' min.');
}

if ($action === 'end') {
    LiveSession::endOffer($pdo, $room);
    $respond('Oferta encerrada.');
}

JsonResponse::error('Ação inválida.', 400);
