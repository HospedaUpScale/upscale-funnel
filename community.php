<?php
/**
 * Comunidade VIP (/g/{slug}?token=...): página verde, tema WhatsApp, que fecha o fluxo de ofertas.
 * O comprador vê que ganhou acesso ao grupo (com o prêmio do sorteio exclusivo) e entra pelo botão.
 * Prévia do painel: /community.php?modelo=1 (dados de exemplo, sem banco).
 */
require_once __DIR__ . '/api/bootstrap.php';

use App\Campaigns\Community;

$slug = strtolower(trim((string)($_GET['community_slug'] ?? '')));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/g/([a-z0-9-]+)/?$#i', $path, $m)) $slug = strtolower($m[1]);
$demo = $slug === '' && ($_GET['modelo'] ?? '') === '1';
if ($slug !== '') \App\Support\PrivateAccess::guard($pdo, $config, '/g/' . $slug);

$page = $demo
    ? ['workspace_id' => 0, 'campaign_title' => 'Campanha', 'config' => array_merge(Community::defaults(), ['enabled' => true, 'group_url' => 'https://chat.whatsapp.com/', 'image_url' => '/assets/grupo-vip-premio.jpg'])]
    : Community::bySlug($pdo, $slug);
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
if (!$page || (!$demo && (empty($page['config']['enabled']) || empty($page['config']['group_url'])))) {
    http_response_code(404);
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Página não encontrada</title></head><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0b141a;color:#cfd8dc;font:16px system-ui;text-align:center"><p>Esta página não está disponível.</p></body></html>';
    exit;
}
$c = $page['config'];

// Nome do comprador pelo token do pedido (ou ?nome= na prévia)
$buyer = '';
$token = trim((string)($_GET['token'] ?? ''));
if (!$demo && preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $token)) {
    $st = $pdo->prepare('SELECT customer_name FROM order_access_tokens WHERE token = ? AND workspace_id = ? LIMIT 1');
    $st->execute([$token, (int)$page['workspace_id']]);
    $buyer = (string)($st->fetchColumn() ?: '');
} elseif ($demo) {
    $buyer = (string)($_GET['nome'] ?? '');
}
$first = trim(explode(' ', trim($buyer))[0] ?? '');
if (preg_match('/^cliente$/i', $first)) $first = '';
$first = $first !== '' ? mb_convert_case(mb_strtolower($first, 'UTF-8'), MB_CASE_TITLE, 'UTF-8') : '';

$withName = function (string $t) use ($first): string {
    if ($first !== '') return str_ireplace('{nome}', $first, $t);
    $t = preg_replace('/\s*,?\s*\{nome\}\s*[,!:]?\s*/iu', ' ', $t) ?? $t;
    $t = trim($t);
    return mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
};
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$headline = $withName($c['headline']);
// Headline: o nome do grupo ganha destaque verde-limão ("...acesso ao **Grupo VIP!**")
$hl = $e($headline);
$gn = trim((string)$c['group_name']);
if ($gn !== '' && mb_stripos($headline, $gn) !== false) {
    $pos = mb_stripos($headline, $gn);
    $tail = mb_substr($headline, $pos + mb_strlen($gn));
    $bang = preg_match('/^[!.]/u', $tail) ? mb_substr($tail, 0, 1) : '';
    $hl = $e(mb_substr($headline, 0, $pos)) . '<em>' . $e(mb_substr($headline, $pos, mb_strlen($gn)) . $bang) . '</em>' . $e(mb_substr($tail, mb_strlen($bang)));
}
$messages = array_values(array_filter(explode("\n", (string)$c['messages'])));
$members = (int)$c['members'];
$boot = ['group_url' => $c['group_url'], 'timer' => (int)$c['timer_minutes'], 'auto' => (int)$c['auto_seconds'], 'messages' => $messages, 'demo' => $demo];
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#075E54">
<title><?= $e($c['group_name']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@500;700;800&family=Unbounded:wght@700;900&display=swap" rel="stylesheet">
<style>
  :root { --lime: #C6FF3D; --lime2: #E6FF8F; --g1: #0E6B34; --g2: #063D1F; --g3: #021A0D; --ink: #F4FFF6; --soft: rgba(235, 255, 240, .82); }
  * { box-sizing: border-box; }
  html, body { margin: 0; min-height: 100%; }
  body { font-family: 'Manrope', system-ui, sans-serif; color: var(--ink); background: var(--g3); -webkit-font-smoothing: antialiased; }
  .vip {
    position: relative; max-width: 440px; height: 100vh; height: 100dvh; min-height: 520px; margin: 0 auto; padding: calc(14px + env(safe-area-inset-top)) 20px calc(14px + env(safe-area-inset-bottom));
    display: flex; flex-direction: column; align-items: center; text-align: center; overflow: hidden; isolation: isolate;
    background: radial-gradient(80% 40% at 50% 46%, rgba(66, 230, 120, .35), transparent 70%), linear-gradient(170deg, var(--g1) 0%, var(--g2) 45%, var(--g3) 100%);
  }
  .vip::before { content: ""; position: absolute; left: -30%; top: -10%; width: 90%; height: 60%; z-index: -1; transform: rotate(-24deg); background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .07), transparent); pointer-events: none; animation: beam 7s ease-in-out infinite; }
  .vip > *:not(.stage) { flex: none; }
  .brand { display: inline-flex; align-items: center; gap: 12px; font: 800 20px/1 'Manrope', sans-serif; letter-spacing: .14em; text-transform: uppercase; animation: rise .5s both; }
  .brand svg { color: var(--lime); filter: drop-shadow(0 0 10px rgba(198, 255, 61, .5)); }
  .pill { display: inline-flex; align-items: center; gap: 10px; margin-top: 18px; padding: 8px 18px 8px 9px; border-radius: 99px; background: rgba(0, 0, 0, .22); box-shadow: inset 0 0 0 1.5px rgba(198, 255, 61, .55), 0 0 24px -6px rgba(198, 255, 61, .5); font-size: 13px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; animation: rise .5s .1s both; }
  .pill i { width: 24px; height: 24px; border-radius: 50%; display: grid; place-items: center; background: var(--lime); color: #0b1a00; font-style: normal; }
  .pill i svg path { stroke-dasharray: 20; stroke-dashoffset: 20; animation: draw .4s .6s ease-out forwards; }
  h1 { margin: 14px 0 0; font: 900 min(clamp(25px, 7.6vw, 36px), 4.4dvh)/1.06 'Unbounded', system-ui, sans-serif; letter-spacing: -.045em; text-wrap: balance; animation: rise .6s .2s both; }
  h1 em { font-style: normal; color: var(--lime); text-shadow: 0 0 26px rgba(198, 255, 61, .45); }
  .intro { margin: 10px 0 0; font-size: 15px; font-weight: 600; color: var(--soft); animation: rise .6s .3s both; }
  /* Prêmio */
  .stage { position: relative; width: 100%; flex: 1 1 0; min-height: 0; max-height: 340px; margin-top: 8px; display: grid; place-items: center; }
  .arc { position: absolute; width: 92%; aspect-ratio: 1; border-radius: 50%; border: 2px solid transparent; border-top-color: rgba(150, 255, 150, .9); border-right-color: rgba(150, 255, 150, .35); filter: drop-shadow(0 0 10px #4dff7a); animation: spin 6s linear infinite; opacity: .8; }
  .arc.b { width: 76%; animation-duration: 9s; animation-direction: reverse; opacity: .45; }
  .glow { position: absolute; width: 70%; aspect-ratio: 1; border-radius: 50%; background: radial-gradient(circle, rgba(80, 255, 130, .55), transparent 65%); filter: blur(8px); animation: breathe 3.4s ease-in-out infinite; }
  .prize-img { position: relative; width: 100%; max-height: 100%; height: 100%; object-fit: contain; -webkit-mask-image: radial-gradient(70% 70% at 50% 50%, #000 55%, transparent 78%); mask-image: radial-gradient(70% 70% at 50% 50%, #000 55%, transparent 78%); animation: pop .9s cubic-bezier(.2, .9, .3, 1.25) .35s both, float 5s ease-in-out 1.3s infinite; }
  .phone { position: relative; display: block; height: 82%; aspect-ratio: .5; border-radius: 15% / 7.5%; padding: 2.4%; transform: rotate(-8deg); background: linear-gradient(145deg, #d9dce1, #6e737c 38%, #f0f2f4 55%, #858a93); box-shadow: 0 40px 60px -20px rgba(0, 0, 0, .85); animation: pop .9s cubic-bezier(.2, .9, .3, 1.25) .35s both, float 5s ease-in-out 1.3s infinite; }
  .phone i { display: block; width: 100%; height: 100%; border-radius: 13% / 6.5%; background: radial-gradient(80% 45% at 30% 22%, #7DFFB2, transparent 60%), linear-gradient(160deg, #0f3d2e, #050c0a); }
  .note { position: absolute; bottom: 2px; left: 0; right: 0; font-size: 11.5px; font-style: italic; color: rgba(235, 255, 240, .7); }
  .label { margin: 14px 0 0; font-size: 14px; font-weight: 800; letter-spacing: .2em; text-transform: uppercase; color: var(--lime); animation: rise .5s .9s both; }
  .prize { margin: 4px 0 0; font: 900 min(clamp(28px, 9vw, 40px), 4.8dvh)/1.02 'Manrope', system-ui, sans-serif; letter-spacing: -.035em; animation: rise .6s 1s both; }
  .badge { display: inline-block; margin-top: 12px; padding: 9px 20px; border-radius: 99px; background: linear-gradient(180deg, var(--lime2), var(--lime)); color: #0b1a00; font-size: 15px; font-weight: 900; letter-spacing: .02em; text-transform: uppercase; box-shadow: 0 10px 24px -8px rgba(198, 255, 61, .6); animation: pop .55s cubic-bezier(.2, .9, .3, 1.6) 1.2s both; }
  .sub { margin: 12px 0 0; font-size: 15.5px; font-weight: 600; color: var(--ink); animation: rise .5s 1.3s both; }
  /* Botão */
  .cta { position: relative; display: flex; align-items: center; justify-content: center; gap: 14px; width: 100%; min-height: 68px; margin-top: 18px; padding: 0 22px; border-radius: 18px; text-decoration: none; overflow: hidden; isolation: isolate;
    font: 900 clamp(15px, 4.6vw, 18px)/1 'Manrope', system-ui, sans-serif; letter-spacing: .01em; text-transform: uppercase; white-space: nowrap; color: #0b1a00; background: linear-gradient(180deg, #EFFFA6, var(--lime) 55%, #A8E81E);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .8), 0 18px 40px -12px rgba(198, 255, 61, .7); opacity: 0; animation: cta .7s cubic-bezier(.2, .9, .3, 1.35) 1.45s forwards, ring 1.8s 2.4s infinite; }
  .cta::after { content: ""; position: absolute; top: 0; bottom: 0; left: 0; width: 40%; z-index: -1; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .85), transparent); transform: translateX(-160%) skewX(-18deg); animation: sweep 2.6s ease-in-out 2.2s infinite; }
  .cta svg { flex: none; }
  .cta .arrow { animation: nudge 1.2s ease-in-out infinite; }
  .cta:active { transform: scale(.985); }
  .cta-note { margin: 12px 0 0; font-size: 14px; font-weight: 700; color: #B9F07A; animation: rise .5s 1.7s both; }
  .exp b { color: #fff; font-variant-numeric: tabular-nums; }
  .line { width: 70%; height: 1px; margin: 18px auto 0; background: linear-gradient(90deg, transparent, rgba(150, 255, 150, .8), transparent); box-shadow: 0 0 10px rgba(120, 255, 150, .6); transform: scaleX(0); animation: grow .7s 1.9s forwards; }
  .foot { margin: 14px 0 0; font-size: 13.5px; font-weight: 600; color: var(--soft); animation: rise .5s 2s both; }
  .cf { position: fixed; z-index: 50; top: -12px; width: 8px; height: 12px; border-radius: 2px; pointer-events: none; animation: fall linear forwards; }
  @keyframes spin { to { transform: rotate(360deg); } }
  @keyframes beam { 50% { transform: rotate(-24deg) translateX(40%); } }
  @keyframes sweep { 55%, 100% { transform: translateX(340%) skewX(-18deg); } }
  @keyframes rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
  @keyframes pop { from { opacity: 0; scale: .7; } to { opacity: 1; scale: 1; } }
  @keyframes float { 50% { translate: 0 -8px; } }
  @keyframes breathe { 50% { transform: scale(1.12); opacity: .75; } }
  @keyframes draw { to { stroke-dashoffset: 0; } }
  @keyframes grow { to { transform: scaleX(1); } }
  @keyframes nudge { 50% { transform: translateX(5px); } }
  @keyframes cta { 0% { opacity: 0; transform: translateY(30px) scale(.92); } 60% { opacity: 1; transform: translateY(-4px) scale(1.03); } 100% { opacity: 1; transform: none; } }
  @keyframes ring { 0% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .8), 0 18px 40px -12px rgba(198, 255, 61, .7), 0 0 0 0 rgba(198, 255, 61, .6); } 70%, 100% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .8), 0 18px 40px -12px rgba(198, 255, 61, .7), 0 0 0 16px rgba(198, 255, 61, 0); } }
  @keyframes fall { to { transform: translateY(105vh) rotate(var(--r, 540deg)); opacity: .9; } }
  @media (max-height: 680px) { .vip { padding-top: 12px; } .brand { font-size: 15px; } .brand svg { width: 26px; height: 26px; } .pill { margin-top: 8px; padding: 5px 14px 5px 6px; font-size: 11.5px; } h1 { font-size: 23px !important; margin-top: 8px !important; } .intro { margin-top: 6px; font-size: 13px !important; } .stage { min-height: 120px !important; margin-top: 4px; } .note { display: none; } .label { margin-top: 6px; font-size: 12px; } .prize { font-size: 26px !important; } .badge { margin-top: 6px !important; } .sub { display: none; } .cta { min-height: 56px !important; margin-top: 10px !important; } .cta-note { margin-top: 8px; font-size: 12.5px; } }
  @media (max-height: 820px) { .line, .foot { display: none; } }
  @media (max-height: 760px) { .brand { font-size: 17px; } .pill { margin-top: 12px; } h1 { font-size: 26px; margin-top: 12px; } .intro { font-size: 14px; } .stage { min-height: 160px; } .prize { font-size: 30px; } .badge { margin-top: 8px; padding: 7px 16px; font-size: 13px; } .sub { margin-top: 8px; font-size: 14px; } .cta { min-height: 60px; margin-top: 14px; font-size: 17px; } .line, .foot { display: none; } }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; animation-delay: 0s !important; animation-iteration-count: 1 !important; } }
</style>
</head>
<body>
<div class="vip">
  <div class="brand"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.5 8.5 0 1 1 21 11.5z"/><circle cx="8.5" cy="11.5" r=".6" fill="currentColor"/><circle cx="12" cy="11.5" r=".6" fill="currentColor"/><circle cx="15.5" cy="11.5" r=".6" fill="currentColor"/></svg><span><?= $e($c['group_name']) ?></span></div>
  <span class="pill"><i aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></i>Acesso liberado</span>
  <h1><?= $hl ?></h1>
  <?php if ($c['intro'] !== ''): ?><p class="intro"><?= $e($c['intro']) ?></p><?php endif; ?>

  <div class="stage" aria-hidden="true">
    <span class="glow"></span><span class="arc"></span><span class="arc b"></span>
    <?php if ($c['image_url'] !== ''): ?><img class="prize-img" src="<?= $e($c['image_url']) ?>" alt=""><?php else: ?><span class="phone"><i></i></span><?php endif; ?>
    <?php if ($c['image_note'] !== '' && $c['image_url'] !== ''): ?><span class="note"><?= $e($c['image_note']) ?></span><?php endif; ?>
  </div>

  <p class="label"><?= $e($c['prize_label']) ?></p>
  <p class="prize"><?= $e($c['prize']) ?></p>
  <?php if ($c['badge'] !== ''): ?><span class="badge"><?= $e($c['badge']) ?></span><?php endif; ?>
  <?php if ($c['subtitle'] !== ''): ?><p class="sub"><?= $e($c['subtitle']) ?></p><?php endif; ?>

  <a class="cta" id="cta" href="<?= $e($c['group_url']) ?>" target="_top" rel="noopener">
    <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.5 8.5 0 1 1 21 11.5z"/><path d="M8.5 11.5h7M8.5 8.5h4"/></svg>
    <span><?= $e($c['button']) ?></span>
    <svg class="arrow" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
  </a>
  <?php if ((int)$c['timer_minutes'] > 0): ?><p class="cta-note exp">Convite expira em <b id="exp">--:--</b></p><?php elseif ($c['cta_note'] !== ''): ?><p class="cta-note"><?= $e($c['cta_note']) ?></p><?php endif; ?>
  <?php if ($c['footer'] !== ''): ?><span class="line" aria-hidden="true"></span><p class="foot"><?= $e($c['footer']) ?></p><?php endif; ?>
</div>
<script>
(function () {
  var B = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var reduz = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (!reduz) {
    var cores = ['#C6FF3D', '#7DFFB2', '#ffffff', '#3BE07A'];
    for (var i = 0; i < 55; i++) {
      var c = document.createElement('i'); c.className = 'cf';
      c.style.left = Math.random() * 100 + 'vw'; c.style.background = cores[i % cores.length];
      c.style.animationDuration = (2.4 + Math.random() * 2) + 's'; c.style.animationDelay = (.2 + Math.random() * .8) + 's';
      c.style.setProperty('--r', (Math.random() * 900 - 450) + 'deg');
      document.body.appendChild(c); setTimeout(function (el) { el.remove(); }.bind(null, c), 6000);
    }
  }
  var el = document.getElementById('exp');
  if (el && B.timer > 0) {
    var fim = Date.now() + B.timer * 60000;
    (function tick() { var s = Math.max(0, Math.round((fim - Date.now()) / 1000)); el.textContent = ('0' + Math.floor(s / 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2); if (s > 0) setTimeout(tick, 1000); })();
  }
  function ir() { try { window.top.location.href = B.group_url; } catch (e) { location.href = B.group_url; } }
  document.getElementById('cta').addEventListener('click', function (ev) {
    if (B.demo) return;
    ev.preventDefault();
    try { if (navigator.vibrate) navigator.vibrate(15); } catch (e) {}
    ir();
  });
  if (B.auto > 0 && !B.demo) setTimeout(ir, B.auto * 1000);
})();
</script>
</body>
</html>
