<?php
/**
 * upScale 2.0 — Estúdio de páginas (frente 7).
 *
 * GET  ?action=list&workspace_id=            páginas/ofertas do cliente + selo da última checagem
 * GET  ?action=checks&workspace_id=&offer_id= última checagem por aparelho (+ versão atual do rascunho)
 * GET  ?action=history&workspace_id=&offer_id= rodadas de checagem, publicação e (super admin) o que mudou
 * POST action=save_checks   {workspace_id, offer_id, results:[{device,status,reasons,metrics}]}
 * POST action=optimize      {workspace_id, offer_id, theme, results}   sugestões determinísticas (não grava)
 * POST action=preview_link  {workspace_id, offer_id}                   link de 24 h do rascunho para o celular
 * GET  ?action=page&t=TOKEN                                             página do rascunho (pública, sem login)
 *
 * GET  ?action=load&workspace_id=&offer_id=   dados do editor (oferta, tema do rascunho, versão no ar, última checagem)
 * POST action=save_draft | publish {workspace_id, offer_id, theme}    só as chaves do Estúdio (src/Studio/Draft.php)
 * Acesso: super_admin tudo; partner_admin só os clientes dele; merchant_admin só o próprio workspace.
 * Quando src/Auth/Access.php (frente 1) existir, a regra vem dele; senão, das regras do AdminAuth.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Studio\DeviceChecks;
use App\Studio\Draft;
use App\Studio\Devices;
use App\Studio\Optimizer;
use App\Studio\PreviewLinks;
use App\Support\OfferTheme;

header('Cache-Control: no-store');
$method = $request->method();
$action = (string)($request->get('action') ?? '');

// ── Página pública do rascunho (link do QR). Não exige login: vale só com o token de 24 h. ──
if ($action === 'page' && $method === 'GET') {
    $offer = (new PreviewLinks($pdo))->resolve((string)$request->get('t', ''));
    while (ob_get_level() > 0) ob_end_clean();
    header_remove('Access-Control-Allow-Origin');
    // A prévia com os tempos abre num iframe do próprio painel: libera o mesmo domínio (o resto do admin é DENY).
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    if (!$offer) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Prévia vencida</title>'
            . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#05153F;color:#F5F7FF;text-align:center;padding:24px">'
            . '<div><h1 style="font-size:20px">Este link de prévia venceu</h1><p style="color:#B4BEDB">Gere um novo QR no Estúdio de páginas.</p></div></body></html>';
        exit;
    }
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    echo PreviewLinks::render((string)file_get_contents(__DIR__ . '/../../../index.html'), PreviewLinks::payload($offer));
    exit;
}

// ── Daqui pra baixo, só com login ──
// Access (frente 1) aceita também Gestor de contas e Operador; sem ele, cai no AdminAuth.
$hasAccess = class_exists('App\\Auth\\Access') && method_exists('App\\Auth\\Access', 'canSeeWorkspace');
$auth = $hasAccess ? \App\Auth\Access::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Faça login para usar o Estúdio.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null];
}

/** Este acesso pode ver o workspace? */
$canWorkspace = function (int $wsId) use ($auth, $wsRepo, $pdo, $hasAccess): bool {
    if ($wsId <= 0 || !$wsRepo->findById($wsId)) return false;
    if ($hasAccess) {
        try { return \App\Auth\Access::canSeeWorkspace($pdo, $auth, $wsId); } catch (\Throwable $e) { /* fallback */ }
    }
    if (($auth['role'] ?? '') === 'super_admin') return true;
    $own = $auth['workspace'] ?? null;
    if (!$own) return false;
    if ((int)$own->id === $wsId) return true;
    if (($auth['role'] ?? '') === 'partner_admin') {
        foreach ($wsRepo->findDescendants($own->id) as $w) if ((int)$w->id === $wsId) return true;
    }
    return false;
};
/** Pode editar/publicar páginas? (permissão pages.edit do Access; no fallback, todo papel do AdminAuth pode) */
$canEdit = function () use ($auth, $hasAccess): bool {
    if (!$hasAccess) return true;
    return in_array('pages.edit', \App\Auth\Access::permissions($auth), true);
};

$wsId = (int)($request->get('workspace_id') ?? $request->get('ws') ?? 0);
if ($wsId <= 0 && ($auth['workspace'] ?? null)) $wsId = (int)$auth['workspace']->id;
if (!$canWorkspace($wsId)) JsonResponse::error('Você não tem acesso a este cliente.', 403);

$findOffer = function (int $offerId) use ($pdo, $wsId): array {
    if ($offerId <= 0) JsonResponse::error('Escolha uma página.', 422);
    $st = $pdo->prepare('SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? LIMIT 1');
    $st->execute([$offerId, $wsId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) JsonResponse::error('Página não encontrada neste cliente.', 404);
    return $row;
};

$checks = new DeviceChecks($pdo);
$offerId = (int)($request->get('offer_id') ?? 0);

if ($method === 'GET') {
    if ($action === '' || $action === 'list') {
        $st = $pdo->prepare("SELECT o.id, o.title, o.slug, o.offer_role, o.is_published, o.published_at, o.updated_at, o.price,
                o.theme_config, o.draft_config, o.published_config, o.campaign_id, c.title AS campaign_title
            FROM upsell_offers o LEFT JOIN campaigns c ON c.id = o.campaign_id
            WHERE o.workspace_id = ? AND o.is_active = 1 ORDER BY o.updated_at DESC, o.id DESC LIMIT 300");
        $st->execute([$wsId]);
        $sum = $checks->summaries($wsId);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $draft = json_decode((string)($o['draft_config'] ?? ''), true);
            $theme = is_array($draft['theme'] ?? null) ? $draft['theme'] : (json_decode((string)($o['theme_config'] ?? ''), true) ?: []);
            $layout = OfferTheme::LEGACY_LAYOUTS[$theme['layout'] ?? ''] ?? ($theme['layout'] ?? '');
            if (!in_array($layout, OfferTheme::LAYOUTS, true)) $layout = OfferTheme::layoutForMechanic($theme['mechanic'] ?? null, (string)$o['offer_role']);
            $check = $sum[(int)$o['id']] ?? null;
            if ($check) $check['current'] = $check['version'] === DeviceChecks::versionOf($o);
            $items[] = [
                'id' => (int)$o['id'],
                'title' => (string)$o['title'],
                'slug' => (string)($o['slug'] ?? ''),
                'role' => (string)($o['offer_role'] ?? 'upsell'),
                'layout' => $layout,
                'campaign' => $o['campaign_title'] ?? null,
                'campaign_id' => $o['campaign_id'] ? (int)$o['campaign_id'] : null,
                'is_published' => (bool)$o['is_published'],
                'published_at' => DeviceChecks::iso($o['published_at'] ?? null),
                'updated_at' => DeviceChecks::iso($o['updated_at'] ?? null),
                'unpublished_changes' => !empty($o['draft_config']) && $o['draft_config'] !== ($o['published_config'] ?? null),
                'check' => $check,
            ];
        }
        $ws = $wsRepo->findById($wsId);
        JsonResponse::success(['workspace' => ['id' => $wsId, 'name' => $ws->name ?? ''], 'offers' => $items, 'devices' => Devices::list()]);
    }

    if ($action === 'load') {
        $offer = $findOffer($offerId);
        $pub = json_decode((string)($offer['published_config'] ?? ''), true);
        $campaign = null;
        if (!empty($offer['campaign_id'])) {
            $st = $pdo->prepare('SELECT title FROM campaigns WHERE id = ? AND workspace_id = ?');
            $st->execute([(int)$offer['campaign_id'], $wsId]);
            $campaign = $st->fetchColumn() ?: null;
        }
        $downsell = '';
        if (!empty($offer['campaign_id']) && ($offer['offer_role'] ?? 'upsell') === 'upsell') {
            $st = $pdo->prepare("SELECT slug FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = 'downsell' AND slug IS NOT NULL ORDER BY id LIMIT 1");
            $st->execute([$wsId, (int)$offer['campaign_id']]);
            if ($slug = $st->fetchColumn()) $downsell = '/o/' . rawurlencode($slug);
        }
        $ws = $wsRepo->findById($wsId);
        $latest = $checks->latest($wsId, $offerId);
        $version = DeviceChecks::versionOf($offer);
        JsonResponse::success([
            'workspace' => ['id' => $wsId, 'name' => $ws->name ?? ''],
            'offer' => [
                'id' => (int)$offer['id'], 'title' => (string)$offer['title'], 'subtitle' => (string)($offer['subtitle'] ?? ''),
                'price' => (float)$offer['price'], 'quota_count' => (int)$offer['quota_count'],
                'vturb_account_id' => (string)($offer['vturb_account_id'] ?? ''), 'vturb_player_id' => (string)($offer['vturb_player_id'] ?? ''),
                'checkout_mode' => (string)($offer['checkout_mode'] ?? 'pix_native'), 'offer_role' => (string)($offer['offer_role'] ?? 'upsell'),
                'slug' => (string)($offer['slug'] ?? ''), 'campaign_id' => $offer['campaign_id'] ? (int)$offer['campaign_id'] : null,
                'campaign' => $campaign, 'downsell_url' => $downsell, 'is_published' => (bool)$offer['is_published'],
                'published_at' => DeviceChecks::iso($offer['published_at'] ?? null),
                'theme' => OfferTheme::merge(Draft::storedTheme($offer)),
                'published_theme' => is_array($pub['theme'] ?? null) ? OfferTheme::merge($pub['theme']) : null,
            ],
            'keys' => array_values(array_filter(Draft::KEYS, fn($k) => array_key_exists($k, OfferTheme::defaults()))),
            'can_edit' => $canEdit(),
            'latest' => $latest, 'version' => $version, 'current' => $latest ? $latest['version'] === $version : false,
            'devices' => Devices::list(),
        ]);
    }

    if ($action === 'checks') {
        $offer = $findOffer($offerId);
        $latest = $checks->latest($wsId, $offerId);
        $version = DeviceChecks::versionOf($offer);
        JsonResponse::success(['latest' => $latest, 'version' => $version, 'current' => $latest ? $latest['version'] === $version : false,
            'devices' => Devices::list(), 'supports' => ['video_height' => array_key_exists(Optimizer::VIDEO_HEIGHT_KEY, OfferTheme::defaults())]]);
    }

    if ($action === 'history') {
        $offer = $findOffer($offerId);
        $events = [];
        foreach ($checks->runs($wsId, $offerId, 30) as $r) {
            $events[] = ['type' => 'check', 'at' => $r['checked_at'], 'status' => $r['status'], 'version' => $r['version'],
                'text' => $r['bad'] ? $r['bad'] . ' aparelho(s) com problema' : ($r['att'] ? $r['att'] . ' aparelho(s) pedem atenção' : 'Tudo certo nos ' . $r['ok'] . ' aparelhos')];
        }
        if (!empty($offer['published_at'])) {
            $events[] = ['type' => 'publish', 'at' => DeviceChecks::iso($offer['published_at']), 'text' => 'Versão no ar publicada'];
        }
        // O histórico de alterações do painel (audit_log) é visível só para o super admin, como no painel antigo.
        if (($auth['role'] ?? '') === 'super_admin') {
            try {
                $st = $pdo->prepare("SELECT created_at, updated_at, actor_name, summary, action, repeat_count FROM audit_log WHERE entity = 'offer' AND entity_id = ? AND (workspace_id = ? OR workspace_id IS NULL) ORDER BY id DESC LIMIT 30");
                $st->execute([(string)$offerId, $wsId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                    $events[] = ['type' => $a['action'] === 'publish' ? 'publish' : 'edit', 'at' => DeviceChecks::iso($a['updated_at'] ?: $a['created_at']),
                        'text' => trim(($a['actor_name'] ? $a['actor_name'] . ' ' : '') . ($a['summary'] ?? '')) . ((int)$a['repeat_count'] > 1 ? ' (' . (int)$a['repeat_count'] . ' vezes)' : '')];
                }
            } catch (\Throwable $e) {
                // sem histórico do painel: segue só com as checagens
            }
        }
        usort($events, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
        JsonResponse::success(['events' => array_slice($events, 0, 60), 'version' => DeviceChecks::versionOf($offer)]);
    }

    JsonResponse::error('Ação desconhecida.', 404);
}

if ($method === 'POST') {
    $input = $request->all();

    if ($action === 'save_draft' || $action === 'publish') {
        if (!$canEdit()) JsonResponse::error('Seu acesso não permite editar páginas.', 403);
        $offer = $findOffer($offerId);
        if ($action === 'publish' && trim((string)($offer['slug'] ?? '')) === '') {
            JsonResponse::error('Esta página ainda não tem endereço. Defina o endereço no painel antigo antes de publicar.', 422);
        }
        if ($action === 'publish' && !\App\Pix\GatewayFactory::checkoutReady($pdo, (int)$offer['workspace_id'], $offer['checkout_mode'] ?? 'pix_native')) {
            JsonResponse::error(\App\Pix\GatewayFactory::CHECKOUT_MISSING, 409, ['code' => 'checkout_missing']);
        }
        $row = (new Draft($pdo))->save($offer, is_array($input['theme'] ?? null) ? $input['theme'] : [], $action === 'publish');
        JsonResponse::success(['action' => $action, 'version' => DeviceChecks::versionOf($row), 'is_published' => (bool)$row['is_published'],
            'published_at' => DeviceChecks::iso($row['published_at'] ?? null), 'theme' => OfferTheme::merge(Draft::storedTheme($row)),
            'public_url' => $action === 'publish' ? \App\Support\PrivateAccess::previewUrl($config, \App\Support\PublicUrl::base($pdo, $wsId) . '/o/' . $row['slug']) : null]);
    }

    if ($action === 'save_checks') {
        $offer = $findOffer($offerId);
        try {
            $clean = DeviceChecks::clean($input['results'] ?? null);
        } catch (\InvalidArgumentException $e) {
            JsonResponse::error($e->getMessage(), 422);
        }
        $saved = $checks->save($wsId, $offerId, $clean, DeviceChecks::versionOf($offer), isset($auth['user_id']) ? (int)$auth['user_id'] : null);
        JsonResponse::success(['check' => $saved]);
    }

    if ($action === 'optimize') {
        $offer = $findOffer($offerId);
        $theme = is_array($input['theme'] ?? null) ? $input['theme'] : (json_decode((string)($offer['theme_config'] ?? ''), true) ?: []);
        $results = is_array($input['results'] ?? null) ? array_slice($input['results'], 0, count(Devices::ALL)) : [];
        JsonResponse::success(Optimizer::suggest($theme, (string)$offer['title'], $results));
    }

    if ($action === 'preview_link') {
        $findOffer($offerId);
        $link = (new PreviewLinks($pdo))->create($wsId, $offerId);
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $path = '/api/admin/v2/estudio.php?action=page&t=' . rawurlencode($link['token']);
        JsonResponse::success(['url' => ($https ? 'https' : 'http') . '://' . $host . $path, 'path' => $path, 'expires_at' => $link['expires_at']]);
    }

    JsonResponse::error('Ação desconhecida.', 404);
}

JsonResponse::error('Método não permitido.', 405);
