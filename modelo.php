<?php
/**
 * Prévia de um modelo de página (/modelo.php?layout=vsl), usada no celular da tela "Nova página".
 * Mostra a página real (index.html) com o tema do modelo e dados de exemplo. Não grava nada,
 * não gera Pix e não aparece em buscadores.
 */
require_once __DIR__ . '/api/bootstrap.php';

use App\Support\OfferTheme;

$layout = (string)($_GET['layout'] ?? 'vsl');
if (!in_array($layout, OfferTheme::LAYOUTS, true)) $layout = 'vsl';

$presets = json_decode((string)@file_get_contents(__DIR__ . '/assets/experience-presets.json'), true) ?: [];
$presetTheme = $presets[$layout]['theme'] ?? ['layout' => $layout];
$isDown = $layout === 'downsell';
$title = $isDown ? 'Última chance' : 'Turbine seus números';
$price = $isDown ? 45.0 : 90.0;
$quotas = $isDown ? 50 : 110;
$presetTheme['lx_booster_title'] = $isDown ? 'Booster 50X' : 'Booster 110X'; // prévia: cartão com um nome de exemplo
if (empty($presetTheme['anchor_price'])) $presetTheme['anchor_price'] = $isDown ? 90 : 180; // prévia: mostra a economia
$theme = OfferTheme::fromInput(['theme' => $presetTheme], [], $title, $price);

$payload = [
    'offer_role' => $isDown ? 'downsell' : 'upsell',
    'live_url' => '', 'next_url' => '',
    // O "não quero" leva à prévia do downsell, como no fluxo real.
    'downsell_url' => $isDown ? '' : '/o/modelo-downsell',
    'id' => 0,
    'workspace_id' => 0,
    'title' => $title,
    'subtitle' => 'Sua campanha',
    'price' => $price,
    'quota_count' => $quotas,
    'vturb_account_id' => '', 'vturb_player_id' => '', 'legacy_checkout_url' => '',
    'checkout_mode' => 'pix_native',
    'slug' => 'modelo-' . $layout,
    'theme' => $theme,
    'modelo' => true,
];

$html = (string)file_get_contents(__DIR__ . '/index.html');
$inject = '<script>window.__INITIAL_OFFER_DATA__ = ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n" . '</head>';

header_remove('Access-Control-Allow-Origin');
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: public, max-age=300');
echo str_replace('</head>', $inject, $html);
