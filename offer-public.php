<?php

require_once __DIR__ . '/api/bootstrap.php';

use App\Support\OfferTheme;

$slug = strtolower(trim((string)($_GET['offer_slug'] ?? ($_GET['slug'] ?? '')), '/'));
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/o/([a-z0-9-]+)/?$#i', $requestPath, $route)) $slug = strtolower($route[1]);

// Domínio do cliente: só abre pelo link da compra (token) ou pela pré-visualização assinada do painel.
if ($slug !== '') \App\Support\PrivateAccess::guard($pdo, $config, '/o/' . $slug);


if (empty($slug)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Oferta não especificada</title></head><body><h1>Oferta não especificada</h1></body></html>';
    exit;
}

// Fim do fluxo de ofertas (o comprador já viu todas): confirmação da compra, sem oferta.
if ($slug === 'obrigado') {
    $backUrl = '';
    $tok = trim((string)($_GET['token'] ?? ''));
    if ($tok !== '' && preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $tok)) {
        try {
            $stb = $pdo->prepare('SELECT back_url FROM order_access_tokens WHERE token = ? LIMIT 1');
            $stb->execute([$tok]);
            $b = (string)($stb->fetchColumn() ?: '');
            if (preg_match('#^https?://#i', $b)) $backUrl = $b;
        } catch (\PDOException $e) {}
    }
    // Com a página do pedido na rifa, o comprador volta direto para lá (os números ficam no site da rifa).
    if ($backUrl !== '' && preg_match('#^https://#i', $backUrl)) {
        header('Location: ' . $backUrl, true, 302);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    $link = $backUrl !== '' ? '<a class="btn" href="' . htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') . '" target="_top" rel="noopener">Ver meus números</a>' : '';
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Compra confirmada</title>'
        . '<style>*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#07080b;color:#f4f6f8;font:16px/1.5 system-ui,-apple-system,sans-serif;text-align:center;padding:24px}'
        . '.c{max-width:380px}.ok{width:84px;height:84px;margin:0 auto 18px;border-radius:50%;background:#22c55e;display:grid;place-items:center}h1{font-size:24px;margin:0 0 8px}p{color:#9aa2ae;margin:0 0 22px}'
        . '.btn{display:block;padding:16px;border-radius:16px;background:#22c55e;color:#06140b;font-weight:800;text-decoration:none}</style></head><body><div class="c">'
        . '<div class="ok"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#06140b" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>'
        . '<h1>Compra confirmada!</h1><p>Seus números já estão concorrendo. Boa sorte!</p>' . $link . '</div></body></html>';
    exit;
}

// 1. Busca oferta publicada no banco
$stmt = $pdo->prepare("SELECT * FROM upsell_offers WHERE slug = ? AND is_published = 1 AND is_active = 1 LIMIT 1");
$stmt->execute([$slug]);
$offer = $stmt->fetch();

// 2. Se não encontrada ou não publicada -> 404 limpo e elegante
if (!$offer) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!doctype html>
    <html lang="pt-BR">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Oferta Indisponível</title>
      <link rel="preconnect" href="https://fonts.googleapis.com">
      <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
      <link href="https://fonts.googleapis.com/css2?family=Sora:wght@400;600;700;800&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
      <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
          font-family: 'Inter', -apple-system, sans-serif;
          background: #06152D;
          color: #FFFFFF;
          min-height: 100vh;
          display: flex;
          align-items: center;
          justify-content: center;
          padding: 24px;
          text-align: center;
          position: relative;
          overflow: hidden;
        }
        body::before {
          content: '';
          position: absolute;
          inset: 0;
          background: radial-gradient(circle at 50% 20%, rgba(23, 100, 255, 0.15), transparent 70%);
          pointer-events: none;
        }
        .error-card {
          position: relative;
          z-index: 1;
          max-width: 460px;
          width: 100%;
          background: #0C2247;
          border: 1px solid rgba(23, 100, 255, 0.25);
          border-radius: 16px;
          padding: 40px 28px;
          box-shadow: 0 20px 50px rgba(0, 0, 0, 0.5), 0 0 30px rgba(23, 100, 255, 0.15);
        }
        .icon-box {
          width: 64px;
          height: 64px;
          border-radius: 50%;
          background: rgba(23, 100, 255, 0.12);
          border: 1.5px solid rgba(23, 100, 255, 0.4);
          color: #60A5FA;
          display: flex;
          align-items: center;
          justify-content: center;
          margin: 0 auto 20px;
        }
        h1 {
          font-family: 'Sora', sans-serif;
          font-size: 22px;
          font-weight: 700;
          margin-bottom: 10px;
          color: #FFFFFF;
        }
        p {
          font-size: 14.5px;
          color: #B7C5DE;
          line-height: 1.6;
          margin-bottom: 24px;
        }
        .btn {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          padding: 12px 24px;
          border-radius: 8px;
          background: #1764FF;
          color: #FFFFFF;
          text-decoration: none;
          font-weight: 600;
          font-size: 14px;
          transition: background 0.2s, transform 0.15s;
        }
        .btn:hover {
          background: #0F52DB;
          transform: translateY(-1px);
        }
      </style>
    </head>
    <body>
      <div class="error-card">
        <div class="icon-box">
          <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"></circle>
            <line x1="12" y1="8" x2="12" y2="12"></line>
            <line x1="12" y1="16" x2="12.01" y2="16"></line>
          </svg>
        </div>
        <h1>Oferta Indisponível</h1>
        <p>A condição especial que você tentou acessar não está publicada ou já foi finalizada no momento.</p>
        <a href="/" class="btn">Voltar para a Página Principal</a>
      </div>
    </body>
    </html>
    <?php
    exit;
}

// O mesmo link da oferta passa a servir a página publicada da campanha.
// native=1 é usado somente no bloco de checkout, evitando recursão do funil.
$offerFlow = !empty($offer['campaign_id']) ? \App\Campaigns\OfferFlow::active($pdo, (int)$offer['workspace_id'], (int)$offer['campaign_id']) : null;
// Com fluxo de ofertas, cada oferta abre na própria página (modelo visual da oferta).
if (!$offerFlow && ($offer['offer_role'] ?? 'upsell') !== 'downsell' && !empty($offer['campaign_id']) && ($request->get('native') !== '1')) {
    // Pressel nunca responde pelo link do upsell, mesmo se tiver ficado marcada como principal.
    $pageStmt = $pdo->prepare("SELECT f.* FROM funnels f JOIN campaigns c ON c.primary_funnel_id = f.id AND c.id = f.campaign_id AND c.workspace_id = f.workspace_id WHERE f.workspace_id = ? AND f.campaign_id = ? AND f.status = 'published' AND f.template_slug <> 'pressel-premium' AND f.template_slug NOT LIKE 'landing-enxuta%' LIMIT 1");
    $pageStmt->execute([(int)$offer['workspace_id'], (int)$offer['campaign_id']]);
    if ($campaignPageOverride = $pageStmt->fetch(PDO::FETCH_ASSOC)) {
        $_GET['slug'] = $campaignPageOverride['slug'];
        require __DIR__ . '/funnel.php';
        exit;
    }
}

// 3. Montar dados a partir de published_config (congelado) com fallback
$pubConfig = [];
if (!empty($offer['published_config'])) {
    $dec = is_string($offer['published_config']) ? json_decode($offer['published_config'], true) : $offer['published_config'];
    if (is_array($dec)) {
        $pubConfig = $dec;
    }
}

$title = $pubConfig['title'] ?? ($offer['title'] ?? 'Booster 200X Ouro');
$subtitle = $pubConfig['subtitle'] ?? ($offer['subtitle'] ?? 'Kit Bobzão Bitruck + Ford F250');
$price = (float)($pubConfig['price'] ?? ($offer['price'] ?? 90.00));
$quotaCount = (int)($pubConfig['quota_count'] ?? ($offer['quota_count'] ?? 200));
$vturbAccountId = $pubConfig['vturb_account_id'] ?? ($offer['vturb_account_id'] ?? '');
$vturbPlayerId = $pubConfig['vturb_player_id'] ?? ($offer['vturb_player_id'] ?? '');
$legacyCheckoutUrl = $pubConfig['legacy_checkout_url'] ?? ($offer['legacy_checkout_url'] ?? '');
$checkoutMode = $pubConfig['checkout_mode'] ?? ($offer['checkout_mode'] ?? 'pix_native');

$themeData = $pubConfig['theme'] ?? [];
if (empty($themeData) && !empty($offer['theme_config'])) {
    $decTheme = is_string($offer['theme_config']) ? json_decode($offer['theme_config'], true) : $offer['theme_config'];
    if (is_array($decTheme)) {
        $themeData = $decTheme;
    }
}

$theme = OfferTheme::merge($themeData);
if ($request->get('native') === '1') {
    $experience = (string)$request->get('experience', 'direct');
    if (in_array($experience, ['scratch', 'wheel', 'direct'], true)) $theme['mechanic'] = $experience;
    elseif ($experience !== 'campaign') $theme['mechanic'] = 'direct';
}

$downsellUrl = '';
if (($offer['offer_role'] ?? 'upsell') === 'upsell' && !empty($offer['campaign_id'])) {
    $alternative = $pdo->prepare("SELECT slug FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = 'downsell' AND is_published = 1 AND is_active = 1 ORDER BY id ASC LIMIT 1");
    $alternative->execute([(int)$offer['workspace_id'], (int)$offer['campaign_id']]);
    if ($alternativeSlug = $alternative->fetchColumn()) $downsellUrl = '/o/' . rawurlencode($alternativeSlug) . '?native=1&experience=direct';
}

// Fluxo de ofertas: registra que o comprador viu esta oferta e calcula as próximas
// ("não quero" → downsell da etapa ou próxima etapa; pagou → próxima etapa).
$nextUrl = '';
if ($offerFlow) {
    $downsellUrl = '';
    $flowToken = trim((string)$request->get('token', ''));
    $flowCard = null;
    if ($flowToken !== '' && preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $flowToken)) {
        $stCard = $pdo->prepare('SELECT * FROM order_access_tokens WHERE token = ? AND workspace_id = ? LIMIT 1');
        $stCard->execute([$flowToken, (int)$offer['workspace_id']]);
        $flowCard = $stCard->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $flowKey = $flowCard ? \App\Campaigns\OfferFlow::customerKey($flowCard) : null;
    $flowSeen = \App\Campaigns\OfferFlow::seen($pdo, (int)$offer['workspace_id'], $flowKey,
        $flowCard ? \App\Campaigns\OfferFlow::legacyCustomerKey($flowCard) : null);
    if ($flowKey && $request->get('preview') !== '1') {
        \App\Campaigns\OfferFlow::markSeen($pdo, (int)$offer['workspace_id'], $flowKey, (int)$offer['id']);
    }
    $flowSeen[] = (int)$offer['id'];
    $servable = \App\Campaigns\OfferFlow::servableIds($pdo, (int)$offer['workspace_id'], (int)$offer['campaign_id']);
    $slugOf = function (?int $id) use ($pdo, $offer): string {
        if (!$id) return '';
        $st = $pdo->prepare('SELECT slug FROM upsell_offers WHERE id = ? AND workspace_id = ?');
        $st->execute([$id, (int)$offer['workspace_id']]);
        return (string)($st->fetchColumn() ?: '');
    };
    $declineSlug = $slugOf(\App\Campaigns\OfferFlow::next($offerFlow, (int)$offer['id'], 'declined', $servable, $flowSeen));
    $acceptSlug = $slugOf(\App\Campaigns\OfferFlow::next($offerFlow, (int)$offer['id'], 'accepted', $servable, $flowSeen));
    if ($declineSlug !== '') $downsellUrl = '/o/' . rawurlencode($declineSlug);
    if ($acceptSlug !== '') $nextUrl = '/o/' . rawurlencode($acceptSlug) . ($flowCard ? '?token=' . urlencode($flowToken) : '');
}

// Sala da live no ar: depois do Pix (e no fim do fluxo) o comprador vai para a live.
$liveUrl = \App\Live\LiveRoom::urlIfLive($pdo, (int)$offer['workspace_id'], !empty($offer['campaign_id']) ? (int)$offer['campaign_id'] : null, trim((string)$request->get('token', '')));
if ($liveUrl !== '' && $downsellUrl === '' && ($offerFlow || ($offer['offer_role'] ?? 'upsell') === 'downsell')) $downsellUrl = $liveUrl;
// Fim do fluxo com a Comunidade VIP ligada: pagou ou recusou a última oferta → página do grupo.
if ($offerFlow) {
    $communityUrl = \App\Campaigns\Community::urlFor($offerFlow, isset($flowCard) && $flowCard ? $flowToken : '');
    if ($communityUrl !== '') {
        if ($nextUrl === '') $nextUrl = $communityUrl;
        if ($downsellUrl === '') $downsellUrl = $communityUrl;
    }
}

$payloadForHtml = [
    // Funil "um passo por compra": depois do Pix o comprador volta para os números no site da rifa.
    'return_to_raffle'    => $offerFlow ? \App\Campaigns\OfferFlow::perPurchase($offerFlow) : false,
    'offer_role'          => (string)($offer['offer_role'] ?? 'upsell'),
    'live_url'            => $liveUrl,
    'next_url'            => $nextUrl,
    'downsell_url'        => $downsellUrl,
    'id'                  => (int)$offer['id'],
    'workspace_id'        => (int)$offer['workspace_id'],
    'title'               => $title,
    'subtitle'            => $subtitle,
    'price'               => $price,
    'quota_count'         => $quotaCount,
    'vturb_account_id'    => $vturbAccountId,
    'vturb_player_id'     => $vturbPlayerId,
    'legacy_checkout_url' => $legacyCheckoutUrl,
    'checkout_mode'       => $checkoutMode,
    'slug'                => $slug,
    'theme'               => $theme,
];

// Serve o HTML da raspadinha com os dados publicados pré-injetados
$htmlTemplate = file_get_contents(__DIR__ . '/index.html');

// Injetar script com window.__INITIAL_OFFER_DATA__ antes do fechamento do head
$injectedScript = '<script>window.__INITIAL_OFFER_DATA__ = ' . json_encode($payloadForHtml, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n" . '</head>';
$htmlRendered = str_replace('</head>', $injectedScript, $htmlTemplate);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=60');
echo $htmlRendered;
