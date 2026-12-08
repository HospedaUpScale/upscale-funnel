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
// Headline protagonista: "Concorra a um" + prêmio em destaque, palavra por palavra.
$headlineHtml = '';
$i = 0;
foreach (preg_split('/\s+/u', trim($c['prize_label'])) ?: [] as $w) { if ($w === '') continue; $headlineHtml .= '<span class="w" style="--i:' . $i++ . '">' . $e($w) . '</span> '; }
$prizeWords = preg_split('/\s+/u', trim($c['prize'])) ?: [];
$headlineHtml .= '<span class="pz">';
foreach ($prizeWords as $w) { if ($w === '') continue; $headlineHtml .= '<span class="w nm" style="--i:' . $i++ . '">' . $e($w) . '</span> '; }
$headlineHtml .= '</span>';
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
  :root { --wa: #25D366; --wa2: #7DFFB2; --bg: #03140f; --ink: #F3FFF7; --soft: rgba(225, 255, 238, .72); }
  * { box-sizing: border-box; }
  html, body { margin: 0; height: 100%; }
  body { font-family: 'Manrope', system-ui, sans-serif; color: var(--ink); background: var(--bg); -webkit-font-smoothing: antialiased; }
  .vip {
    position: relative; max-width: 440px; height: 100dvh; min-height: 560px; margin: 0 auto; padding: calc(16px + env(safe-area-inset-top)) 20px calc(18px + env(safe-area-inset-bottom));
    display: flex; flex-direction: column; overflow: hidden; isolation: isolate;
    background: radial-gradient(90% 50% at 50% 42%, rgba(37, 211, 102, .30), transparent 70%), radial-gradient(130% 70% at 50% 0%, #0a3d2c, var(--bg) 62%);
  }
  .vip::before { content: ""; position: absolute; left: 50%; top: 40%; width: 820px; height: 820px; margin: -410px 0 0 -410px; z-index: -1; opacity: .13; pointer-events: none;
    background: repeating-conic-gradient(from var(--a), #fff 0 5deg, transparent 5deg 20deg); -webkit-mask: radial-gradient(circle, #000, transparent 60%); mask: radial-gradient(circle, #000, transparent 60%); animation: spin 20s linear infinite; }
  .hero { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; }
  /* Selo animado: check desenhando + ondas */
  .badge { position: relative; width: 84px; height: 84px; display: grid; place-items: center; margin-bottom: 22px; animation: pop .7s cubic-bezier(.2, .9, .3, 1.4) both; }
  .badge::before, .badge::after { content: ""; position: absolute; inset: 0; border-radius: 50%; border: 2px solid var(--wa); animation: wave 2.2s ease-out .5s infinite; }
  .badge::after { animation-delay: 1.6s; }
  .badge span { width: 84px; height: 84px; border-radius: 50%; display: grid; place-items: center; background: radial-gradient(circle at 35% 30%, #9dffc4, var(--wa) 55%, #0b8f61); box-shadow: inset 0 3px 0 rgba(255, 255, 255, .5), 0 18px 40px -8px rgba(37, 211, 102, .7); }
  .badge path { stroke-dasharray: 30; stroke-dashoffset: 30; animation: draw .5s .45s ease-out forwards; }
  .eyebrow { margin: 0 0 14px; max-width: 30ch; font-size: 15px; font-weight: 800; line-height: 1.35; color: var(--wa2); animation: rise .5s .3s both; }
  .sub { margin: 18px 0 0; display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 99px; background: rgba(255, 255, 255, .08); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .14); font-size: 13.5px; font-weight: 700; color: var(--soft); animation: rise .6s 1.6s both; }
  .sub::before { content: "🎁"; }
  .pimg { width: 120px; height: 120px; object-fit: contain; margin-top: 16px; filter: drop-shadow(0 18px 24px rgba(0, 0, 0, .7)); animation: rise .6s 1.4s both; }
  h1 .pz { display: inline; }
  /* Headline protagonista */
  h1 { margin: 0; font: 900 clamp(34px, 10.4vw, 46px)/1.02 'Unbounded', system-ui, sans-serif; text-transform: uppercase; letter-spacing: -.05em; text-wrap: balance; }
  h1 .w { display: inline-block; opacity: 0; transform: translateY(26px) scale(.9); filter: blur(6px); animation: word .55s cubic-bezier(.2, .9, .3, 1.2) forwards; animation-delay: calc(.55s + var(--i) * .09s); }
  h1 .nm { background: linear-gradient(100deg, var(--wa2), #fff 45%, var(--wa) 60%, var(--wa2)); background-size: 220% 100%; -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent;
    filter: drop-shadow(0 0 18px rgba(37, 211, 102, .6)); animation: word .55s cubic-bezier(.2, .9, .3, 1.2) forwards, shine 3s linear 2s infinite; animation-delay: calc(.55s + var(--i) * .09s), 2s; }
  /* Linha do prêmio */
  .prize { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 6px 8px; margin: 20px 0 0; animation: rise .6s 1.5s both; }
  .prize .tag { padding: 5px 11px; border-radius: 99px; background: rgba(37, 211, 102, .16); box-shadow: inset 0 0 0 1px rgba(125, 255, 178, .45); font-size: 11px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: var(--wa2); }
  .prize b { font-size: 17px; font-weight: 800; color: #fff; }
  .prize img { width: 34px; height: 34px; object-fit: contain; }
  .prize small { flex-basis: 100%; font-size: 13.5px; font-weight: 700; color: var(--soft); }
  /* Botão protagonista */
  .cta { position: relative; display: flex; align-items: center; justify-content: space-between; gap: 10px; width: 100%; min-height: 72px; padding: 10px 10px 10px 24px; border-radius: 22px; text-decoration: none; overflow: hidden; isolation: isolate;
    font: 800 18px/1.15 'Unbounded', system-ui, sans-serif; letter-spacing: -.02em; color: #04140a; background: linear-gradient(180deg, #74f8a7, var(--wa) 60%);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 20px 44px -12px rgba(37, 211, 102, .8);
    opacity: 0; animation: cta .8s cubic-bezier(.2, .9, .3, 1.35) 1.9s forwards, ring 1.8s 2.8s infinite; }
  .cta::after { content: ""; position: absolute; top: 0; bottom: 0; left: 0; width: 42%; z-index: -1; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .75), transparent); transform: translateX(-140%) skewX(-18deg); animation: sweep 2.6s ease-in-out 2.6s infinite; }
  .cta > span { flex: 1; min-width: 0; text-align: left; }
  .cta small { display: block; margin-top: 4px; font: 800 12px/1.2 'Manrope', sans-serif; letter-spacing: 0; opacity: .72; }
  .cta svg { flex: none; width: 52px; height: 52px; padding: 14px; border-radius: 16px; background: rgba(0, 0, 0, .14); animation: nudge 1.3s ease-in-out infinite; }
  .cta:active { transform: scale(.985); }
  .proof { display: flex; align-items: center; justify-content: center; gap: 8px; margin-top: 12px; font-size: 12px; font-weight: 700; color: var(--soft); opacity: 0; animation: rise .5s 2.4s forwards; }
  .proof .av { display: flex; } .proof .av span { width: 20px; height: 20px; margin-left: -6px; border-radius: 50%; border: 2px solid var(--bg); background: linear-gradient(135deg, #7DFFB2, #128C7E); }
  .proof .av span:nth-child(2) { background: linear-gradient(135deg, #ffd166, #f77f00); } .proof .av span:nth-child(3) { background: linear-gradient(135deg, #a5b4fc, #4f46e5); }
  .proof b { color: #fff; font-variant-numeric: tabular-nums; }
  .cf { position: fixed; z-index: 50; top: -12px; width: 8px; height: 12px; border-radius: 2px; pointer-events: none; animation: fall linear forwards; }
  @property --a { syntax: '<angle>'; inherits: false; initial-value: 0deg; }
  @keyframes spin { to { --a: 360deg; } }
  @keyframes sweep { 55%, 100% { transform: translateX(340%) skewX(-18deg); } }
  @keyframes shine { from { background-position: 120% 0; } to { background-position: -120% 0; } }
  @keyframes rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
  @keyframes pop { from { opacity: 0; transform: scale(.3) rotate(-30deg); } to { opacity: 1; transform: none; } }
  @keyframes wave { from { transform: scale(1); opacity: .8; } to { transform: scale(2.1); opacity: 0; } }
  @keyframes draw { to { stroke-dashoffset: 0; } }
  @keyframes word { to { opacity: 1; transform: none; filter: none; } }
  @keyframes cta { 0% { opacity: 0; transform: translateY(50px) scale(.9); } 60% { opacity: 1; transform: translateY(-6px) scale(1.03); } 100% { opacity: 1; transform: none; } }
  @keyframes nudge { 50% { transform: translateX(4px); } }
  @keyframes ring { 0% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 20px 44px -12px rgba(37, 211, 102, .8), 0 0 0 0 rgba(37, 211, 102, .6); } 70%, 100% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 20px 44px -12px rgba(37, 211, 102, .8), 0 0 0 16px rgba(37, 211, 102, 0); } }
  @keyframes fall { to { transform: translateY(105vh) rotate(var(--r, 540deg)); opacity: .9; } }
  @media (max-height: 640px) { .badge { width: 64px; height: 64px; margin-bottom: 14px; } .badge span { width: 64px; height: 64px; } h1 { font-size: 27px; } }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; animation-delay: 0s !important; animation-iteration-count: 1 !important; } }
</style>
</head>
<body>
<div class="vip">
  <div class="hero">
    <div class="badge" aria-hidden="true"><span><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#04140a" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span></div>
    <p class="eyebrow"><?= $e($headline) ?></p>
    <h1><?= $headlineHtml ?></h1>
    <?php if ($c['image_url'] !== ''): ?><img class="pimg" src="<?= $e($c['image_url']) ?>" alt=""><?php endif; ?>
    <?php if ($c['subtitle'] !== ''): ?><p class="sub"><?= $e($c['subtitle']) ?></p><?php endif; ?>
  </div>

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
  function confete(n, atraso) {
    if (reduz) return;
    var cores = ['#25D366', '#7DFFB2', '#ffffff', '#ffd166'];
    for (var i = 0; i < n; i++) {
      var c = document.createElement('i'); c.className = 'cf';
      c.style.left = Math.random() * 100 + 'vw'; c.style.background = cores[i % cores.length];
      c.style.animationDuration = (2.2 + Math.random() * 2) + 's'; c.style.animationDelay = (atraso + Math.random() * .8) + 's';
      c.style.setProperty('--r', (Math.random() * 900 - 450) + 'deg');
      document.body.appendChild(c); setTimeout(function (el) { el.remove(); }.bind(null, c), 6000);
    }
  }
  confete(60, .3);
  setTimeout(function () { try { if (navigator.vibrate) navigator.vibrate([20, 40, 30]); } catch (e) {} }, 500);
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
