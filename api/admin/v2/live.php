<?php

/**
 * upScale 2.0 — Live (sala de controle). Frente 12.
 *
 * GET  ?workspace_id=&campaign_id=          → estado ao vivo agregado (números, oferta no ar, fila, roteiro, feed)
 * GET  ?view=qr&campaign_id=                → QR Code (SVG) do link da sala
 * GET  ?view=history&campaign_id=           → lives anteriores
 * GET  ?view=report&campaign_id=&session_id= → relatório de uma live
 * POST {action, workspace_id, campaign_id, ...}
 *   save_room {title, video} · set_live {is_live} (desligar devolve o relatório em "report")
 *   save_offer {...mesmos campos do painel antigo} · delete_offer {offer_id} · duplicate_offer {offer_id}
 *   reorder {ids:[...]} · launch {offer_id, duration_min?} · end
 *   schedule_save {id?, offer_id, at_minute, duration_min?} · schedule_delete {id}
 *
 * As ações são as mesmas de api/admin/live.php (painel antigo), com a mesma regra em src/Live.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Campaigns\CampaignPage;
use App\Live\LiveRoom;
use App\Live\LiveSession;
use App\Live\LiveSchedule;
use App\Live\LiveStats;
use App\Live\LivePulse;
use App\Live\LiveQr;

header('Cache-Control: no-store');
$token = AdminAuth::extractBearerToken();
$adminAuth = new AdminAuth($wsRepo, $config['super_admin_token'] ?? '');
$auth = $adminAuth->authenticate($token);
if (!$auth && ($config['app_env'] ?? 'production') !== 'local') {
    JsonResponse::error('Sessão expirada. Entre de novo.', 401);
}

$input = $request->all();
$targetWsId = (int)($request->get('workspace_id') ?? ($input['workspace_id'] ?? ($request->get('ws') ?? ($auth['workspace']->id ?? 0))));
if ($targetWsId <= 0) $targetWsId = ($auth && $auth['workspace']) ? $auth['workspace']->id : 1;

// Acesso: dono do workspace (ou workspace filho), super admin vê tudo.
if ($auth && $auth['role'] !== 'super_admin' && $auth['workspace']->id !== $targetWsId) {
    $allowedIds = array_map(fn($w) => $w->id, $wsRepo->findDescendants($auth['workspace']->id));
    if (!in_array($targetWsId, $allowedIds, true)) JsonResponse::error('Você não tem acesso a este cliente.', 403);
}
// Permissão fina (frente 1, src/Auth/Access.php): editar páginas/live = "pages.edit".
// Enquanto a classe não existir (ou tiver outra assinatura), vale só a regra acima (AdminAuth).
if ($auth && class_exists('App\\Auth\\Access') && method_exists('App\\Auth\\Access', 'can')) {
    $allowed = true;
    try {
        $allowed = (bool)\App\Auth\Access::can($auth, 'pages.edit', $targetWsId);
    } catch (\ArgumentCountError | \TypeError $e) {
        $allowed = true;
    }
    if (!$allowed) JsonResponse::error('Seu usuário não pode mexer na live deste cliente.', 403);
}

// Campanhas do cliente (seletor no topo da tela)
$campaigns = [];
try {
    $st = $pdo->prepare("SELECT id, title, status FROM campaigns WHERE workspace_id = ? ORDER BY CASE WHEN status = 'published' THEN 0 ELSE 1 END, id DESC LIMIT 200");
    $st->execute([$targetWsId]);
    $campaigns = array_map(fn($c) => ['id' => (int)$c['id'], 'title' => (string)($c['title'] ?: 'Campanha ' . $c['id']), 'status' => (string)$c['status']], $st->fetchAll(PDO::FETCH_ASSOC));
} catch (\PDOException $e) {}

$campaignId = (int)($request->get('campaign_id') ?? ($input['campaign_id'] ?? 0));
if ($campaignId <= 0 && $campaigns) $campaignId = $campaigns[0]['id'];
if ($campaignId <= 0) {
    JsonResponse::success(['workspace_id' => $targetWsId, 'campaigns' => [], 'campaign_id' => null, 'room' => null, 'server_time' => LiveRoom::now()]);
}
$campaign = CampaignPage::campaign($pdo, $targetWsId, $campaignId);
// Campanha de outro cliente na URL (ex.: trocou de cliente no topo): cai na primeira deste cliente.
if (!$campaign && $campaigns && $request->method() === 'GET') { $campaignId = (int)$campaigns[0]['id']; $campaign = CampaignPage::campaign($pdo, $targetWsId, $campaignId); }
if (!$campaign) JsonResponse::error('Campanha não encontrada neste cliente.', 404);

$room = LiveRoom::forCampaign($pdo, $targetWsId, $campaignId, true);
if (!$room) JsonResponse::error('Faça o deploy para liberar a sala da live (migração 0040).', 503);

$publicBase = \App\Support\PublicUrl::base($pdo, $targetWsId);
$roomUrl = function (array $r) use ($publicBase): string { return $publicBase . '/l/' . $r['slug']; };

/** Estado ao vivo agregado (o que a tela consulta a cada 4 s). */
$snapshot = function () use ($pdo, $targetWsId, $campaignId, $campaigns, $config, $roomUrl): array {
    $room = LiveRoom::forCampaign($pdo, $targetWsId, $campaignId);
    $room = LiveSession::tick($pdo, $room);
    $now = LiveRoom::now();
    $pulse = LivePulse::refresh($pdo, $room, $now); // conta quem está na sala e atualiza o pico
    $session = LiveSession::current($pdo, (int)$room['id']);
    $live = LiveStats::live($pdo, $room, $session, (int)$pulse['viewers']);
    $state = LiveRoom::state($pdo, $room);

    $current = null;
    if ($state['offer']) {
        $open = null;
        try { $open = LiveSession::openLaunch($pdo, (int)$room['id']); } catch (\PDOException $e) {}
        $stats = ['sold_count' => 0, 'revenue' => 0.0, 'quotas' => 0, 'pix' => 0];
        if ($open && (int)$open['offer_id'] === (int)$state['offer']['id']) $stats = LiveStats::launch($pdo, $room, $open);
        $current = $state['offer'] + $stats + [
            'launched_at' => $open ? (int)$open['launched_at'] : null,
            'source' => $open ? (string)$open['source'] : 'manual',
        ];
    }

    // Vendas de cada oferta preparada (todas as lives) e quantas vezes foi lançada na live de agora
    $stats = [];
    try {
        $st = $pdo->prepare("SELECT o.offer_id, COUNT(*) AS pix, SUM(CASE WHEN o.status = 'paid' THEN 1 ELSE 0 END) AS pagos, SUM(CASE WHEN o.status = 'paid' THEN o.total_amount ELSE 0 END) AS valor FROM orders o JOIN upsell_offers u ON u.id = o.offer_id AND u.offer_role = 'live' WHERE o.workspace_id = ? AND u.campaign_id = ? GROUP BY o.offer_id");
        $st->execute([$targetWsId, $campaignId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $stats[(int)$s['offer_id']] = ['pix' => (int)$s['pix'], 'paid' => (int)$s['pagos'], 'revenue' => round((float)$s['valor'], 2)];
    } catch (\PDOException $e) {}
    $launched = [];
    if ($session) {
        foreach (LiveSession::launches($pdo, (int)$session['id']) as $l) $launched[(int)$l['offer_id']] = ($launched[(int)$l['offer_id']] ?? 0) + 1;
    }
    $offers = array_map(fn($o) => $o + ['stats' => $stats[$o['id']] ?? ['pix' => 0, 'paid' => 0, 'revenue' => 0.0], 'launched_now' => $launched[$o['id']] ?? 0], LiveRoom::offers($pdo, $room));

    $video = LiveRoom::video($room['video'] ?? '');
    return [
        'workspace_id' => $targetWsId,
        'campaigns' => $campaigns,
        'campaign_id' => $campaignId,
        'room' => [
            'id' => (int)$room['id'],
            'slug' => $room['slug'],
            'title' => $room['title'],
            'video' => (string)$room['video'],
            'video_type' => $video['type'],
            'is_live' => (bool)$room['is_live'],
            'url' => $roomUrl($room),
            'public_url' => \App\Support\PrivateAccess::previewUrl($config, $roomUrl($room)),
        ],
        'live' => $live,
        'current' => $current,
        'offers' => $offers,
        'schedule' => LiveSchedule::list($pdo, $room, $session),
        'feed' => LiveStats::feed($pdo, $room, $session, 15),
        'server_time' => $now,
    ];
};
$respond = function (?string $message = null, array $extra = []) use ($snapshot) {
    JsonResponse::success(['message' => $message] + $extra + $snapshot());
};

if ($request->method() === 'GET') {
    $view = (string)$request->get('view', 'state');
    if ($view === 'qr') {
        JsonResponse::success(['url' => $roomUrl($room), 'svg' => LiveQr::svg($roomUrl($room))]);
    }
    if ($view === 'history') {
        JsonResponse::success(['sessions' => LiveStats::history($pdo, $room, 50)]);
    }
    if ($view === 'report') {
        $session = null;
        try { $session = LiveSession::byId($pdo, (int)$room['id'], (int)$request->get('session_id', 0)); } catch (\PDOException $e) {}
        if (!$session) JsonResponse::error('Live não encontrada.', 404);
        JsonResponse::success(['report' => LiveStats::report($pdo, $room, $session)]);
    }
    $respond();
}

$action = (string)($input['action'] ?? $request->get('action', ''));
$fail = function (\InvalidArgumentException $e) {
    JsonResponse::error($e->getMessage(), str_contains($e->getMessage(), 'não encontrad') ? 404 : 422);
};

switch ($action) {
    case 'save_room':
        $title = mb_substr(trim(strip_tags((string)($input['title'] ?? 'Ao vivo'))), 0, 160) ?: 'Ao vivo';
        $video = trim((string)($input['video'] ?? ''));
        if (mb_strlen($video) > 32768) JsonResponse::error('O código do vídeo é grande demais.', 422);
        if ($video !== '' && LiveRoom::video($video)['type'] === 'none') {
            JsonResponse::error('Cole o link da live do YouTube, o código da VTurb, um link https do player ou envie um vídeo MP4.', 422);
        }
        $pdo->prepare('UPDATE live_rooms SET title = ?, video = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$title, $video, (int)$room['id']]);
        $respond('Sala salva.');

    case 'set_live':
        $on = filter_var($input['is_live'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $session = LiveSession::setLive($pdo, $room, $on);
        $report = null;
        if (!$on && $session) $report = LiveStats::report($pdo, LiveRoom::byId($pdo, (int)$room['id']) ?? $room, $session);
        $respond($on ? 'Você está ao vivo. Quem comprar cai na sala da live.' : 'Live encerrada. O relatório está pronto.', ['report' => $report]);

    case 'save_offer':
        try { LiveRoom::saveOffer($pdo, $targetWsId, $campaignId, $input); } catch (\InvalidArgumentException $e) { $fail($e); }
        $respond('Oferta salva.');

    case 'duplicate_offer':
        try {
            $newId = LiveRoom::duplicateOffer($pdo, $targetWsId, $campaignId, (int)($input['offer_id'] ?? 0));
        } catch (\InvalidArgumentException $e) { $fail($e); }
        // A cópia entra logo abaixo da original na fila
        $ids = array_column(LiveRoom::offers($pdo, LiveRoom::byId($pdo, (int)$room['id'])), 'id');
        $ids = array_values(array_diff($ids, [$newId]));
        $pos = array_search((int)($input['offer_id'] ?? 0), $ids, true);
        array_splice($ids, $pos === false ? count($ids) : $pos + 1, 0, [$newId]);
        try { LiveRoom::saveOrder($pdo, (int)$room['id'], $ids); } catch (\PDOException $e) {}
        $respond('Oferta duplicada.');

    case 'delete_offer':
        LiveRoom::deleteOffer($pdo, $room, (int)($input['offer_id'] ?? 0));
        $respond('Oferta removida.');

    case 'reorder':
        try { LiveRoom::saveOrder($pdo, (int)$room['id'], (array)($input['ids'] ?? [])); } catch (\PDOException $e) {
            JsonResponse::error('Faça o deploy para liberar a nova Live (migração 0054).', 503);
        }
        $respond();

    case 'launch':
        $offer = LiveRoom::offerRow($pdo, $targetWsId, $campaignId, (int)($input['offer_id'] ?? 0));
        if (!$offer) JsonResponse::error('Oferta não encontrada.', 404);
        $minutes = max(1, min(180, (int)($input['duration_min'] ?? 0) ?: LiveRoom::config($offer)['duration_min']));
        LiveSession::launch($pdo, $room, $offer, $minutes);
        $respond('No ar por ' . $minutes . ' min.');

    case 'end':
        LiveSession::endOffer($pdo, $room);
        $respond('Oferta encerrada.');

    case 'schedule_save':
        try {
            $r = LiveSchedule::save($pdo, $room, $input);
        } catch (\InvalidArgumentException $e) { $fail($e); }
        catch (\PDOException $e) { JsonResponse::error('Faça o deploy para liberar o roteiro (migração 0054).', 503); }
        $respond($r['late'] ? 'Salvo. Esse minuto já passou nesta live: vale a partir da próxima.' : 'Roteiro salvo.');

    case 'schedule_delete':
        try { LiveSchedule::delete($pdo, $room, (int)($input['id'] ?? 0)); } catch (\PDOException $e) {}
        $respond('Removido do roteiro.');
}

JsonResponse::error('Ação inválida.', 400);
