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
  :root { --wa: #25D366; --wa-d: #128C7E; --wa-dd: #075E54; --ink: #F3FFF7; --soft: rgba(233, 255, 243, .72); --bubble: #FFFFFF; --bubble-ink: #111B21; }
  * { box-sizing: border-box; }
  html, body { margin: 0; height: 100%; }
  body {
    font-family: 'Manrope', system-ui, sans-serif; color: var(--ink); background: #04271f; -webkit-font-smoothing: antialiased;
    background-image: radial-gradient(120% 60% at 50% 0%, #0d8a5f 0%, #075E54 42%, #04271f 100%);
  }
  .vip { position: relative; max-width: 440px; min-height: 100dvh; margin: 0 auto; display: flex; flex-direction: column; overflow-x: clip; }
  /* papel de parede com desenhos, como o do WhatsApp */
  .vip::before {
    content: ""; position: absolute; inset: 0; z-index: 0; opacity: .09; pointer-events: none;
    background-image:
      radial-gradient(circle at 20% 20%, #fff 1.6px, transparent 2px), radial-gradient(circle at 70% 60%, #fff 1.2px, transparent 1.6px),
      radial-gradient(circle at 40% 85%, #fff 1px, transparent 1.4px);
    background-size: 46px 46px, 62px 62px, 38px 38px;
  }
  .vip > * { position: relative; z-index: 1; }

  /* Cabeçalho de conversa */
  .wa-bar { display: flex; align-items: center; gap: 10px; padding: calc(10px + env(safe-area-inset-top)) 12px 10px; background: rgba(4, 39, 31, .55); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); border-bottom: 1px solid rgba(255, 255, 255, .08); }
  .wa-av { position: relative; flex: none; width: 42px; height: 42px; border-radius: 50%; display: grid; place-items: center; font-size: 20px; background: linear-gradient(145deg, #2fe07a, #0b8f61); box-shadow: 0 0 0 2px rgba(255, 255, 255, .15); }
  .wa-av::after { content: ""; position: absolute; right: 0; bottom: 1px; width: 11px; height: 11px; border-radius: 50%; background: var(--wa); box-shadow: 0 0 0 2px #06352a; }
  .wa-who { min-width: 0; flex: 1; }
  .wa-who b { display: block; font-size: 16px; font-weight: 800; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .wa-who span { font-size: 12.5px; color: var(--soft); }
  .wa-who span i { font-style: normal; color: #7dffb2; }
  .wa-ico { display: flex; gap: 16px; opacity: .85; }

  .main { flex: 1; padding: 18px 16px 0; display: flex; flex-direction: column; }
  .chip { align-self: center; display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 99px; background: rgba(255, 255, 255, .12); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .2); font-size: 11.5px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; animation: rise .5s both; }
  h1 { margin: 12px 0 0; text-align: center; font: 900 clamp(23px, 6.8vw, 29px)/1.08 'Unbounded', system-ui, sans-serif; letter-spacing: -.035em; text-wrap: balance; animation: rise .6s .08s both; }
  h1 em { font-style: normal; color: #7dffb2; }

  /* Prêmio */
  .prize { position: relative; margin: 18px 0 0; padding: 16px 16px 16px 128px; min-height: 150px; border-radius: 26px; overflow: hidden; isolation: isolate;
    background: linear-gradient(150deg, #0e1f1a, #050b09 70%); box-shadow: 0 0 0 1px rgba(255, 255, 255, .1), 0 30px 60px -24px rgba(0, 0, 0, .7), 0 0 60px -20px rgba(37, 211, 102, .55);
    display: flex; flex-direction: column; justify-content: center; animation: pop .8s .2s cubic-bezier(.2, .9, .3, 1.3) both; }
  .prize::before { content: ""; position: absolute; inset: 0; z-index: 2; border-radius: inherit; padding: 1.5px; pointer-events: none;
    background: conic-gradient(from var(--a), transparent 0 55%, #7dffb2 72%, #fff 80%, var(--wa) 86%, transparent 95%);
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0); -webkit-mask-composite: xor; mask-composite: exclude; animation: spin 3.6s linear infinite; }
  .prize::after { content: ""; position: absolute; top: 0; bottom: 0; left: 0; width: 40%; z-index: 1; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .14), transparent); transform: translateX(-140%) skewX(-18deg); animation: sweep 3.4s 1.2s ease-in-out infinite; }
  .prize small { font-size: 11px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #7dffb2; }
  .prize b { display: block; margin-top: 4px; font: 900 clamp(22px, 6.6vw, 28px)/1.02 'Unbounded', system-ui, sans-serif; letter-spacing: -.04em; }
  .prize p { margin: 8px 0 0; font-size: 12.5px; font-weight: 700; color: var(--soft); }
  /* celular desenhado (genérico) ou foto do prêmio */
  .phone { position: absolute; left: 18px; top: 50%; width: 92px; height: 176px; transform: translateY(-50%) rotate(-10deg); border-radius: 22px; padding: 5px;
    background: linear-gradient(145deg, #c9ccd2, #6b6f78 40%, #e6e8eb 60%, #8a8e96); box-shadow: 0 20px 30px -10px rgba(0, 0, 0, .8); animation: float 4s ease-in-out infinite; }
  .phone i { display: block; width: 100%; height: 100%; border-radius: 18px; background: radial-gradient(80% 50% at 30% 20%, #7dffb2, transparent 60%), radial-gradient(70% 60% at 80% 80%, #3b82f6, transparent 60%), linear-gradient(160deg, #0f3d2e, #08120f); position: relative; overflow: hidden; }
  .phone i::before { content: ""; position: absolute; left: 50%; top: 7px; width: 30px; height: 9px; margin-left: -15px; border-radius: 9px; background: #000; }
  .phone i::after { content: ""; position: absolute; inset: 0; background: linear-gradient(120deg, transparent 40%, rgba(255, 255, 255, .35) 50%, transparent 60%); animation: glare 3s ease-in-out infinite; }
  .prize-img { position: absolute; left: 10px; top: 50%; width: 112px; height: 132px; transform: translateY(-50%); object-fit: contain; filter: drop-shadow(0 16px 24px rgba(0, 0, 0, .7)); animation: float 4s ease-in-out infinite; }

  /* Conversa */
  .chat { margin: 18px 0 0; display: flex; flex-direction: column; gap: 6px; min-height: 120px; }
  .msg { align-self: flex-start; position: relative; max-width: 86%; padding: 8px 10px 6px; border-radius: 0 12px 12px 12px; background: var(--bubble); color: var(--bubble-ink); font-size: 14px; line-height: 1.35; box-shadow: 0 1px 1px rgba(0, 0, 0, .18); animation: msg .35s cubic-bezier(.2, .9, .3, 1.2) both; }
  .msg::before { content: ""; position: absolute; left: -7px; top: 0; border-top: 8px solid var(--bubble); border-left: 8px solid transparent; }
  .msg + .msg { border-radius: 12px; } .msg + .msg::before { display: none; }
  .msg .who { display: block; font-size: 12px; font-weight: 800; color: #128C7E; margin-bottom: 1px; }
  .msg time { float: right; margin: 6px 0 -2px 10px; font-size: 10.5px; color: #667781; }
  .typing { align-self: flex-start; display: inline-flex; gap: 4px; padding: 11px 13px; border-radius: 0 12px 12px 12px; background: var(--bubble); }
  .typing i { width: 7px; height: 7px; border-radius: 50%; background: #8696a0; animation: dot 1.2s infinite; }
  .typing i:nth-child(2) { animation-delay: .15s; } .typing i:nth-child(3) { animation-delay: .3s; }

  .perks { list-style: none; margin: 16px 0 0; padding: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
  .perks li { padding: 10px 11px; border-radius: 14px; background: rgba(255, 255, 255, .08); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .1); font-size: 12.5px; font-weight: 700; line-height: 1.3; }
  .perks li b { display: block; font-size: 16px; margin-bottom: 2px; }

  /* Rodapé fixo com o botão */
  .foot { position: sticky; bottom: 0; margin-top: auto; padding: 14px 16px calc(14px + env(safe-area-inset-bottom)); background: linear-gradient(180deg, transparent, rgba(3, 30, 23, .92) 26%); }
  .cta { position: relative; display: flex; align-items: center; justify-content: center; gap: 10px; width: 100%; min-height: 64px; padding: 0 18px; border: 0; border-radius: 20px; text-decoration: none; cursor: pointer; overflow: hidden; isolation: isolate;
    font: 900 16px/1.15 'Unbounded', system-ui, sans-serif; letter-spacing: -.01em; color: #04140A; background: linear-gradient(180deg, #5cf596, var(--wa) 60%, #1eb257);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 0 0 0 rgba(37, 211, 102, .6), 0 18px 36px -12px rgba(37, 211, 102, .7); animation: ring 1.8s infinite; }
  .cta::after { content: ""; position: absolute; top: 0; bottom: 0; left: 0; width: 40%; z-index: -1; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .7), transparent); transform: translateX(-140%) skewX(-18deg); animation: sweep 2.6s ease-in-out infinite; }
  .cta svg { flex: none; }
  .cta:active { transform: scale(.98); }
  .meta { display: flex; justify-content: space-between; gap: 10px; margin-top: 10px; font-size: 12px; font-weight: 700; color: var(--soft); }
  .meta b { color: #fff; font-variant-numeric: tabular-nums; }
  .meta .low b { color: #ffd166; }

  .cf { position: fixed; z-index: 50; top: -12px; width: 8px; height: 12px; border-radius: 2px; pointer-events: none; animation: fall linear forwards; }
  @property --a { syntax: '<angle>'; inherits: false; initial-value: 0deg; }
  @keyframes spin { to { --a: 360deg; } }
  @keyframes sweep { 55%, 100% { transform: translateX(340%) skewX(-18deg); } }
  @keyframes rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
  @keyframes pop { from { opacity: 0; transform: scale(.85) translateY(20px); } to { opacity: 1; transform: none; } }
  @keyframes float { 50% { transform: translateY(calc(-50% - 6px)) rotate(-7deg); } }
  @keyframes glare { 0%, 100% { transform: translateX(-60%); } 50% { transform: translateX(60%); } }
  @keyframes msg { from { opacity: 0; transform: translateY(10px) scale(.96); } to { opacity: 1; transform: none; } }
  @keyframes dot { 0%, 60%, 100% { transform: none; opacity: .5; } 30% { transform: translateY(-4px); opacity: 1; } }
  @keyframes ring { 70% { box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 0 0 14px rgba(37, 211, 102, 0), 0 18px 36px -12px rgba(37, 211, 102, .7); } }
  @keyframes fall { to { transform: translateY(105vh) rotate(var(--r, 540deg)); opacity: .9; } }
  .prize-img + .phone { display: none; }
  @media (max-height: 720px) {
    .perks { display: none; } .chat { min-height: 0; margin-top: 12px; } .msg:nth-of-type(n+3) { display: none; }
    .main { padding-top: 12px; } h1 { font-size: clamp(20px, 6vw, 24px); } .prize { min-height: 128px; margin-top: 12px; padding-left: 112px; } .phone { width: 78px; height: 150px; }
  }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; } }
</style>
</head>
<body>
<div class="vip">
  <header class="wa-bar">
    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
    <span class="wa-av" aria-hidden="true">👑</span>
    <div class="wa-who"><b><?= $e($c['group_name']) ?></b><span><?= $members > 0 ? number_format($members, 0, ',', '.') . ' membros · ' : '' ?><i>online agora</i></span></div>
    <div class="wa-ico" aria-hidden="true">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="14" height="12" rx="2"/><path d="m16 10 6-3v10l-6-3"/></svg>
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
    </div>
  </header>

  <main class="main">
    <span class="chip">🎉 Acesso liberado</span>
    <h1><?= $e($headline) ?></h1>

    <section class="prize" aria-label="Prêmio do sorteio exclusivo">
      <?php if ($c['image_url'] !== ''): ?><img class="prize-img" src="<?= $e($c['image_url']) ?>" alt=""><?php endif; ?>
      <span class="phone" aria-hidden="true"><i></i></span>
      <small><?= $e($c['prize_label']) ?></small>
      <b><?= $e($c['prize']) ?></b>
      <p><?= $e($c['subtitle']) ?></p>
    </section>

    <div class="chat" id="chat" aria-live="polite"></div>

    <ul class="perks">
      <li><b>🎁</b>Sorteios só para membros</li>
      <li><b>⚡</b>Avisos antes de todo mundo</li>
    </ul>
  </main>

  <footer class="foot">
    <a class="cta" id="cta" href="<?= $e($c['group_url']) ?>" target="_top" rel="noopener">
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.5 8.5 0 1 1 21 11.5z"/><path d="M8.5 11.5h7M8.5 8.5h4"/></svg>
      <span><?= $e($c['button']) ?></span>
    </a>
    <div class="meta">
      <span id="exp-box"><?= (int)$c['timer_minutes'] > 0 ? 'Seu convite expira em <b id="exp">--:--</b>' : '🔒 Grupo oficial e gratuito' ?></span>
      <span>🔒 Grátis para compradores</span>
    </div>
  </footer>
</div>
<script>
(function () {
  var B = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var reduz = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  // Confete verde na chegada
  if (!reduz) {
    var cores = ['#25D366', '#7dffb2', '#ffffff', '#ffd166', '#128C7E'];
    for (var i = 0; i < 70; i++) {
      var c = document.createElement('i'); c.className = 'cf';
      c.style.left = Math.random() * 100 + 'vw'; c.style.background = cores[i % cores.length];
      c.style.animationDuration = (2.2 + Math.random() * 2) + 's'; c.style.animationDelay = Math.random() * .8 + 's';
      c.style.setProperty('--r', (Math.random() * 900 - 450) + 'deg');
      document.body.appendChild(c); setTimeout(function (el) { el.remove(); }.bind(null, c), 5000);
    }
  }
  // Mensagens chegando no grupo, com "digitando..."
  var chat = document.getElementById('chat'), msgs = (B.messages || []).slice(0, 4);
  var agora = new Date(), hora = ('0' + agora.getHours()).slice(-2) + ':' + ('0' + agora.getMinutes()).slice(-2);
  var i2 = 0;
  function proxima() {
    if (i2 >= msgs.length) return;
    var t = document.createElement('div'); t.className = 'typing'; t.innerHTML = '<i></i><i></i><i></i>';
    chat.appendChild(t);
    setTimeout(function () {
      t.remove();
      var m = document.createElement('div'); m.className = 'msg';
      if (i2 === 0) { var w = document.createElement('span'); w.className = 'who'; w.textContent = 'Admin'; m.appendChild(w); }
      m.appendChild(document.createTextNode(msgs[i2]));
      var tm = document.createElement('time'); tm.textContent = hora; m.appendChild(tm);
      chat.appendChild(m);
      i2++;
      setTimeout(proxima, 650);
    }, reduz ? 0 : 900);
  }
  setTimeout(proxima, reduz ? 0 : 700);
  // Contagem do convite
  if (B.timer > 0) {
    var fim = Date.now() + B.timer * 60000, el = document.getElementById('exp');
    var tick = function () {
      var s = Math.max(0, Math.round((fim - Date.now()) / 1000));
      el.textContent = ('0' + Math.floor(s / 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2);
      document.getElementById('exp-box').classList.toggle('low', s <= 120);
      if (s > 0) setTimeout(tick, 1000);
    };
    tick();
  }
  // Abre o grupo na janela de cima (dentro da página da rifa também)
  var cta = document.getElementById('cta');
  cta.addEventListener('click', function (ev) {
    if (B.demo) return;
    ev.preventDefault();
    try { if (navigator.vibrate) navigator.vibrate(15); } catch (e) {}
    try { window.top.location.href = B.group_url; } catch (e) { location.href = B.group_url; }
  });
  if (B.auto > 0 && !B.demo) setTimeout(function () { try { window.top.location.href = B.group_url; } catch (e) { location.href = B.group_url; } }, B.auto * 1000);
})();
</script>
</body>
</html>
