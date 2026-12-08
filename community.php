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
    ? ['workspace_id' => 0, 'campaign_title' => 'Campanha', 'config' => array_merge(Community::defaults(), ['enabled' => true, 'group_url' => 'https://chat.whatsapp.com/'])]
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
  :root { --wa: #25D366; --wa2: #7DFFB2; --wad: #0b8f61; --bg: #03140f; --ink: #F3FFF7; --soft: rgba(225, 255, 238, .7); }
  * { box-sizing: border-box; }
  html, body { margin: 0; height: 100%; }
  body { font-family: 'Manrope', system-ui, sans-serif; color: var(--ink); background: var(--bg); -webkit-font-smoothing: antialiased; }
  .vip {
    position: relative; max-width: 440px; height: 100dvh; min-height: 560px; margin: 0 auto; padding: calc(14px + env(safe-area-inset-top)) 16px calc(16px + env(safe-area-inset-bottom));
    display: flex; flex-direction: column; overflow: hidden; isolation: isolate;
    background: radial-gradient(90% 55% at 50% 38%, rgba(37, 211, 102, .32), transparent 70%), radial-gradient(130% 70% at 50% 0%, #0a3d2c, var(--bg) 62%);
  }
  .vip::before { content: ""; position: absolute; left: 50%; top: 38%; width: 760px; height: 760px; margin: -380px 0 0 -380px; z-index: -1; opacity: .16; pointer-events: none;
    background: repeating-conic-gradient(from var(--a), #fff 0 5deg, transparent 5deg 20deg); -webkit-mask: radial-gradient(circle, #000, transparent 58%); mask: radial-gradient(circle, #000, transparent 58%); animation: spin 18s linear infinite; }
  .top { display: flex; justify-content: center; }
  .pill { display: inline-flex; align-items: center; gap: 8px; height: 32px; padding: 0 13px 0 7px; border-radius: 99px; background: rgba(0, 0, 0, .35); -webkit-backdrop-filter: blur(12px); backdrop-filter: blur(12px); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .14); font-size: 12px; font-weight: 800; }
  .pill i { width: 20px; height: 20px; border-radius: 50%; display: grid; place-items: center; background: var(--wa); color: #04140a; font-style: normal; font-size: 11px; }
  h1 { margin: 16px 0 0; text-align: center; font: 900 clamp(22px, 6.6vw, 28px)/1.08 'Unbounded', system-ui, sans-serif; letter-spacing: -.04em; text-wrap: balance; animation: rise .6s both; }
  h1 em { font-style: normal; color: var(--wa2); }
  /* Prêmio grande no centro */
  .stage { position: relative; flex: 1 1 auto; min-height: 0; display: flex; align-items: center; justify-content: center; }
  .halo { position: absolute; width: 62%; aspect-ratio: 1; border-radius: 50%; background: radial-gradient(circle, rgba(125, 255, 178, .55), rgba(37, 211, 102, .12) 55%, transparent 70%); filter: blur(10px); animation: breathe 3.2s ease-in-out infinite; }
  .phone { position: relative; display: block; flex: none; height: min(46dvh, 330px); width: calc(min(46dvh, 330px) * .5); border-radius: 15% / 7.5%; padding: 2.4%; transform: rotate(-8deg); animation: float 4.5s ease-in-out infinite, pop .9s cubic-bezier(.2, .9, .3, 1.3) .1s both;
    background: linear-gradient(145deg, #d9dce1, #6e737c 38%, #f0f2f4 55%, #858a93); box-shadow: 0 40px 60px -20px rgba(0, 0, 0, .85), 0 0 80px -10px rgba(37, 211, 102, .5); }
  .phone i { position: relative; display: block; width: 100%; height: 100%; border-radius: 13% / 6.5%; overflow: hidden;
    background: radial-gradient(80% 45% at 30% 22%, #7DFFB2, transparent 60%), radial-gradient(70% 55% at 80% 85%, #2f7bff, transparent 60%), linear-gradient(160deg, #0f3d2e, #050c0a); }
  .phone i::before { content: ""; position: absolute; left: 50%; top: 3%; width: 32%; height: 4.2%; margin-left: -16%; border-radius: 99px; background: #000; }
  .phone i::after { content: ""; position: absolute; inset: -20%; background: linear-gradient(115deg, transparent 42%, rgba(255, 255, 255, .4) 50%, transparent 58%); animation: glare 3.4s ease-in-out infinite; }
  .prize-img { position: relative; max-height: min(46dvh, 330px); max-width: 80%; object-fit: contain; filter: drop-shadow(0 30px 40px rgba(0, 0, 0, .8)); animation: float 4.5s ease-in-out infinite, pop .9s cubic-bezier(.2, .9, .3, 1.3) .1s both; }
  .spark { position: absolute; width: 6px; height: 6px; border-radius: 50%; background: #fff; box-shadow: 0 0 10px #7DFFB2; animation: twinkle 2.4s ease-in-out infinite; }
  /* Cartão de vidro com o prêmio */
  .card { position: relative; margin-top: 10px; padding: 14px 16px 15px; border-radius: 22px; text-align: center; overflow: hidden; isolation: isolate;
    background: radial-gradient(120% 90% at 50% 0%, rgba(37, 211, 102, .28), transparent 60%), linear-gradient(165deg, rgba(255, 255, 255, .18), rgba(255, 255, 255, .05) 50%, rgba(0, 0, 0, .35));
    -webkit-backdrop-filter: blur(20px) saturate(1.5); backdrop-filter: blur(20px) saturate(1.5);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .26), inset 0 1px 0 rgba(255, 255, 255, .45), 0 24px 50px -18px rgba(0, 0, 0, .7); animation: rise .7s .25s both; }
  .card::before { content: ""; position: absolute; inset: 0; border-radius: inherit; padding: 1.6px; pointer-events: none;
    background: conic-gradient(from var(--a), transparent 0 55%, #7DFFB2 70%, #fff 78%, var(--wa) 85%, transparent 95%);
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0); -webkit-mask-composite: xor; mask-composite: exclude; animation: spin 3.6s linear infinite; }
  .tag { display: inline-block; padding: 4px 11px; border-radius: 99px; background: var(--wa); color: #04140a; font-size: 10.5px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
  .card b { display: block; margin: 7px 0 3px; font: 900 clamp(24px, 7.4vw, 31px)/1 'Unbounded', system-ui, sans-serif; letter-spacing: -.045em; text-transform: uppercase;
    background: linear-gradient(100deg, #fff 0%, #fff 34%, #b9ffd6 46%, #fff 58%, #fff 100%); background-size: 250% 100%; -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; animation: shine 3s linear 1s infinite; }
  .card p { margin: 0; font-size: 13px; font-weight: 700; color: var(--soft); }
  /* Botão */
  .cta { position: relative; display: flex; align-items: center; justify-content: space-between; gap: 10px; width: 100%; min-height: 66px; margin-top: 12px; padding: 9px 9px 9px 22px; border-radius: 20px; text-decoration: none; overflow: hidden; isolation: isolate;
    font: 800 16px/1.15 'Unbounded', system-ui, sans-serif; letter-spacing: -.02em; color: #04140a; background: linear-gradient(180deg, #6ff7a3, var(--wa) 60%);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 18px 40px -12px rgba(37, 211, 102, .75); animation: rise .7s .4s both, ring 1.8s 1.2s infinite; }
  .cta::after { content: ""; position: absolute; top: 0; bottom: 0; left: 0; width: 42%; z-index: -1; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .7), transparent); transform: translateX(-140%) skewX(-18deg); animation: sweep 2.6s ease-in-out infinite; }
  .cta > span { flex: 1; min-width: 0; text-align: left; }
  .cta small { display: block; margin-top: 3px; font: 800 11.5px/1.2 'Manrope', sans-serif; letter-spacing: 0; opacity: .7; }
  .cta svg { flex: none; width: 48px; height: 48px; padding: 13px; border-radius: 15px; background: rgba(0, 0, 0, .14); animation: nudge 1.3s ease-in-out infinite; }
  .cta:active { transform: scale(.985); }
  .proof { display: flex; align-items: center; justify-content: center; gap: 8px; margin-top: 10px; font-size: 12px; font-weight: 700; color: var(--soft); }
  .proof .av { display: flex; } .proof .av span { width: 20px; height: 20px; margin-left: -6px; border-radius: 50%; border: 2px solid var(--bg); background: linear-gradient(135deg, #7DFFB2, #128C7E); }
  .proof .av span:nth-child(2) { background: linear-gradient(135deg, #ffd166, #f77f00); } .proof .av span:nth-child(3) { background: linear-gradient(135deg, #a5b4fc, #4f46e5); }
  .proof b { color: #fff; font-variant-numeric: tabular-nums; }
  .cf { position: fixed; z-index: 50; top: -12px; width: 8px; height: 12px; border-radius: 2px; pointer-events: none; animation: fall linear forwards; }
  @property --a { syntax: '<angle>'; inherits: false; initial-value: 0deg; }
  @keyframes spin { to { --a: 360deg; } }
  @keyframes sweep { 55%, 100% { transform: translateX(340%) skewX(-18deg); } }
  @keyframes shine { from { background-position: 120% 0; } to { background-position: -130% 0; } }
  @keyframes rise { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
  @keyframes pop { from { opacity: 0; scale: .6; } to { opacity: 1; scale: 1; } }
  @keyframes float { 50% { translate: 0 -10px; } }
  @keyframes breathe { 50% { transform: scale(1.12); opacity: .8; } }
  @keyframes glare { 0%, 100% { transform: translateX(-55%); } 50% { transform: translateX(55%); } }
  @keyframes twinkle { 0%, 100% { opacity: 0; transform: scale(.4); } 50% { opacity: 1; transform: scale(1); } }
  @keyframes nudge { 50% { transform: translateX(4px); } }
  @keyframes ring { 0% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 18px 40px -12px rgba(37, 211, 102, .75), 0 0 0 0 rgba(37, 211, 102, .55); } 70%, 100% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 18px 40px -12px rgba(37, 211, 102, .75), 0 0 0 14px rgba(37, 211, 102, 0); } }
  @keyframes fall { to { transform: translateY(105vh) rotate(var(--r, 540deg)); opacity: .9; } }
  @media (max-height: 640px) { h1 { font-size: 20px; margin-top: 10px; } .phone { height: 34dvh; width: 17dvh; } .prize-img { max-height: 34dvh; } }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; } }
</style>
</head>
<body>
<div class="vip">
  <div class="top"><span class="pill"><i aria-hidden="true">✓</i><?= $e($c['group_name']) ?> · acesso liberado</span></div>
  <h1><?= $e($headline) ?></h1>

  <div class="stage" aria-hidden="true">
    <span class="halo"></span>
    <?php if ($c['image_url'] !== ''): ?><img class="prize-img" src="<?= $e($c['image_url']) ?>" alt=""><?php else: ?><span class="phone"><i></i></span><?php endif; ?>
    <span class="spark" style="left:18%;top:22%"></span><span class="spark" style="right:16%;top:30%;animation-delay:.8s"></span><span class="spark" style="left:24%;bottom:18%;animation-delay:1.5s"></span><span class="spark" style="right:22%;bottom:12%;animation-delay:.4s"></span>
  </div>

  <section class="card">
    <span class="tag"><?= $e($c['prize_label']) ?></span>
    <b><?= $e($c['prize']) ?></b>
    <p><?= $e($c['subtitle']) ?></p>
  </section>

  <a class="cta" id="cta" href="<?= $e($c['group_url']) ?>" target="_top" rel="noopener">
    <span><?= $e($c['button']) ?><small><?= (int)$c['timer_minutes'] > 0 ? 'Convite expira em <span id="exp">--:--</span>' : 'Grátis para quem comprou' ?></small></span>
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
  </a>
  <?php if ($members > 0): ?><div class="proof"><span class="av" aria-hidden="true"><span></span><span></span><span></span></span><span><b><?= number_format($members, 0, ',', '.') ?></b> membros já estão no grupo</span></div><?php endif; ?>
</div>
<script>
(function () {
  var B = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var reduz = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (!reduz) {
    var cores = ['#25D366', '#7DFFB2', '#ffffff', '#ffd166'];
    for (var i = 0; i < 60; i++) {
      var c = document.createElement('i'); c.className = 'cf';
      c.style.left = Math.random() * 100 + 'vw'; c.style.background = cores[i % cores.length];
      c.style.animationDuration = (2.2 + Math.random() * 2) + 's'; c.style.animationDelay = Math.random() * .8 + 's';
      c.style.setProperty('--r', (Math.random() * 900 - 450) + 'deg');
      document.body.appendChild(c); setTimeout(function (el) { el.remove(); }.bind(null, c), 5000);
    }
  }
  if (B.timer > 0) {
    var fim = Date.now() + B.timer * 60000, el = document.getElementById('exp');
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
