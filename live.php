<?php
/**
 * Sala da live (/l/{slug}?token=...): a live tocando em tela cheia e as ofertas que o dono da rifa
 * lança na hora, compradas sem sair da tela (o Pix abre por cima da live).
 */
require_once __DIR__ . '/api/bootstrap.php';

use App\Live\LiveRoom;

$slug = strtolower(trim((string)($_GET['live_slug'] ?? '')));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/l/([a-z0-9-]+)/?$#i', $path, $m)) $slug = strtolower($m[1]);
$room = LiveRoom::bySlug($pdo, $slug);
header('Content-Type: text/html; charset=utf-8');
if (!$room) {
    http_response_code(404);
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Live não encontrada</title></head><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#07080b;color:#f4f6f8;font:16px system-ui;text-align:center"><p>Esta live não está disponível.</p></body></html>';
    exit;
}
$video = LiveRoom::video($room['video']);
$state = LiveRoom::state($pdo, $room);
$token = trim((string)($_GET['token'] ?? ''));
if (!preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $token)) $token = '';
$buyer = '';
$backUrl = '';
if ($token !== '') {
    $st = $pdo->prepare('SELECT customer_name, back_url FROM order_access_tokens WHERE token = ? AND workspace_id = ? LIMIT 1');
    $st->execute([$token, (int)$room['workspace_id']]);
    if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $buyer = ucfirst(mb_strtolower(explode(' ', trim((string)$row['customer_name']))[0] ?? '', 'UTF-8'));
        if (preg_match('#^https?://#i', (string)$row['back_url'])) $backUrl = (string)$row['back_url'];
    } else {
        $token = '';
    }
}
$boot = [
    'sala' => $room['slug'],
    'token' => $token,
    'buyer' => $buyer,
    'back_url' => $backUrl,
    'video' => $video,
    'state' => $state,
];
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#000000">
<title><?= $e($room['title']) ?> · Ao vivo</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Unbounded:wght@600..900&family=Manrope:wght@500..800&display=swap" rel="stylesheet">
<style>
@property --ang{syntax:'<angle>';inherits:false;initial-value:0deg}
@keyframes ang{to{--ang:360deg}}
:root{--ac:#FF3D3D;--ac2:#FFB020;--on:#fff;--glow:rgba(255,61,61,.35);--sheet:rgba(14,15,19,.86);--ink:#F4F6F8;--soft:rgba(244,246,248,.66);--line:rgba(255,255,255,.12)}
*{box-sizing:border-box}[hidden]{display:none!important}html,body{margin:0;height:100%;background:#000;color:var(--ink);font-family:Manrope,system-ui,sans-serif;-webkit-tap-highlight-color:transparent}
.disp{font-family:Unbounded,system-ui,sans-serif;letter-spacing:-.04em}
#app{position:relative;max-width:480px;height:100vh;height:100dvh;margin:0 auto;overflow:hidden;background:#000}
#stage{position:absolute;inset:0;background:#000}
#stage iframe,#stage vturb-smartplayer,#stage>div{position:absolute;inset:0;width:100%;height:100%;border:0}
.novideo{position:absolute;inset:0;display:grid;place-items:center;text-align:center;padding:24px;background:radial-gradient(60% 40% at 50% 40%,var(--glow),transparent 70%),#07080b;color:var(--soft);font-weight:700}
.shade{position:absolute;inset:0;pointer-events:none;background:linear-gradient(180deg,rgba(0,0,0,.55),transparent 18%,transparent 52%,rgba(0,0,0,.85))}
.top{position:absolute;z-index:5;left:12px;right:12px;top:calc(12px + env(safe-area-inset-top));display:flex;align-items:center;gap:8px}
.pill{display:inline-flex;align-items:center;gap:7px;height:30px;padding:0 11px;border-radius:99px;background:rgba(8,9,12,.55);-webkit-backdrop-filter:blur(14px);backdrop-filter:blur(14px);box-shadow:inset 0 0 0 1px rgba(255,255,255,.14);font:800 12px/1 Manrope,sans-serif;color:#fff;white-space:nowrap}
.live{background:#FF2E2E;box-shadow:0 0 0 0 rgba(255,46,46,.6);animation:lv 1.6s infinite}
.live i{width:7px;height:7px;border-radius:50%;background:#fff;animation:bl 1s steps(2) infinite}
@keyframes lv{70%{box-shadow:0 0 0 10px rgba(255,46,46,0)}}@keyframes bl{50%{opacity:.3}}
.ttl{overflow:hidden;text-overflow:ellipsis;max-width:46vw}
.wait{position:absolute;z-index:4;left:12px;right:12px;bottom:calc(14px + env(safe-area-inset-bottom));display:flex;align-items:center;gap:10px;padding:12px 14px;border-radius:18px;background:var(--sheet);-webkit-backdrop-filter:blur(18px);backdrop-filter:blur(18px);box-shadow:inset 0 0 0 1px var(--line);font-size:13px;font-weight:700;color:var(--soft);transition:transform .5s cubic-bezier(.2,.8,.2,1),opacity .4s}
.wait b{color:var(--ink)}.wait .rd{flex:none;width:34px;height:34px;border-radius:12px;display:grid;place-items:center;background:rgba(255,61,61,.16);color:#FF5A5A}
.wait.hide{transform:translateY(140%);opacity:0}
/* Oferta */
#sheet{position:absolute;z-index:8;left:8px;right:8px;bottom:calc(8px + env(safe-area-inset-bottom));padding:14px 14px 14px;border-radius:26px;background:var(--sheet);-webkit-backdrop-filter:blur(22px) saturate(1.4);backdrop-filter:blur(22px) saturate(1.4);box-shadow:inset 0 1px 0 rgba(255,255,255,.12),0 -20px 60px -10px rgba(0,0,0,.7);transform:translateY(120%);transition:transform .7s cubic-bezier(.16,1.1,.3,1)}
#sheet.on{transform:none}
#sheet.min{transform:translateY(calc(100% - 64px))}
#sheet .beam{position:absolute;inset:0;border-radius:inherit;padding:1.8px;pointer-events:none;background:conic-gradient(from var(--ang),transparent 0 55%,var(--ac2) 70%,var(--ac) 80%,#fff 83%,var(--ac) 86%,transparent 95%);-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask-composite:exclude;animation:ang 3.5s linear infinite}
.handle{display:block;width:44px;height:5px;border-radius:5px;margin:-4px auto 10px;background:rgba(255,255,255,.25);border:0;padding:0;cursor:pointer}
.hd{display:flex;align-items:center;justify-content:space-between;gap:10px}
.badge{position:relative;overflow:hidden;display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border-radius:99px;background:linear-gradient(90deg,var(--ac),var(--ac2));color:var(--on);font:800 11px/1 Unbounded,sans-serif;letter-spacing:.02em;text-transform:uppercase}
.badge::after{content:"";position:absolute;top:0;bottom:0;width:40%;left:0;background:linear-gradient(100deg,transparent,rgba(255,255,255,.7),transparent);transform:translateX(-150%) skewX(-18deg);animation:sw 2.2s ease-in-out infinite}
@keyframes sw{60%,100%{transform:translateX(330%) skewX(-18deg)}}
.clock{display:flex;align-items:center;gap:8px;font:800 22px/1 Unbounded,sans-serif;font-variant-numeric:tabular-nums;letter-spacing:-.02em}
.clock small{font:700 11px Manrope;color:var(--soft);letter-spacing:0}
.clock.urg{color:#FF5A5A;animation:pz .8s ease-in-out infinite}@keyframes pz{50%{transform:scale(1.06)}}
.timebar{position:relative;height:5px;margin:10px 0 12px;border-radius:5px;background:rgba(255,255,255,.12);overflow:hidden}
.timebar i{position:absolute;inset:0;transform-origin:left;background:linear-gradient(90deg,var(--ac2),var(--ac));transition:transform 1s linear}
#o-title{margin:0;font-size:22px;font-weight:900;line-height:1.05}
#o-sub{margin:4px 0 0;font-size:13px;font-weight:600;color:var(--soft)}
.fixed{display:flex;align-items:flex-end;justify-content:space-between;margin:12px 0 2px}
.fixed b{font:900 34px/1 Unbounded;letter-spacing:-.04em}.fixed span{font-size:12px;color:var(--soft);font-weight:700}
.pk{display:grid;grid-template-columns:repeat(4,1fr);gap:7px;margin:12px 0 10px}
.pk button{position:relative;padding:10px 4px 9px;border-radius:14px;border:0;background:rgba(255,255,255,.07);box-shadow:inset 0 0 0 1px var(--line);color:var(--ink);font:800 15px/1 Unbounded;cursor:pointer;transition:transform .15s,background .2s}
.pk button small{display:block;margin-top:4px;font:700 10px Manrope;color:var(--soft)}
.pk button.sel{background:linear-gradient(180deg,rgba(255,255,255,.18),rgba(255,255,255,.06));box-shadow:inset 0 0 0 2px var(--ac),0 8px 20px -8px var(--glow);transform:translateY(-2px)}
.pk button em{position:absolute;left:50%;top:-8px;transform:translateX(-50%);padding:2px 6px;border-radius:99px;background:var(--ac2);color:#111;font:800 8.5px Manrope;font-style:normal;white-space:nowrap;text-transform:uppercase}
.qty{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px}
.step{display:flex;align-items:center;gap:6px;padding:4px;border-radius:16px;background:rgba(255,255,255,.07);box-shadow:inset 0 0 0 1px var(--line)}
.step button{width:42px;height:42px;border-radius:12px;border:0;background:rgba(255,255,255,.1);color:var(--ink);font:800 22px/1 Manrope;cursor:pointer}
.step button:active{transform:scale(.92)}
.step output{min-width:70px;text-align:center;font:900 22px/1 Unbounded;font-variant-numeric:tabular-nums}
.tot{text-align:right}.tot span{display:block;font-size:11px;font-weight:700;color:var(--soft)}.tot b{font:900 24px/1.1 Unbounded;letter-spacing:-.03em}
.cta{position:relative;isolation:isolate;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:10px;width:100%;min-height:62px;padding:8px 8px 8px 20px;border:0;border-radius:19px;background:linear-gradient(180deg,color-mix(in srgb,var(--ac) 70%,#fff),var(--ac) 60%);color:var(--on);font:800 15.5px/1.15 Unbounded;letter-spacing:-.02em;text-align:left;cursor:pointer;box-shadow:inset 0 1px 0 rgba(255,255,255,.5),0 16px 36px -12px var(--glow);animation:pul 1.8s ease-in-out infinite}
.cta::after{content:"";position:absolute;top:0;bottom:0;left:0;width:45%;z-index:-1;background:linear-gradient(100deg,transparent,rgba(255,255,255,.6),transparent);transform:translateX(-130%) skewX(-18deg);animation:sw 2.6s ease-in-out infinite}
.cta .ar{flex:none;width:46px;height:46px;border-radius:14px;background:rgba(0,0,0,.18);display:grid;place-items:center}
.cta:disabled{opacity:.6;animation:none}
@keyframes pul{50%{transform:scale(1.02)}}
.note{margin:8px 0 0;text-align:center;font-size:11.5px;font-weight:700;color:var(--soft)}
.mini{display:none;align-items:center;justify-content:space-between;gap:10px;height:36px;margin-top:-4px;font-weight:800;font-size:13px}
#sheet.min .mini{display:flex}#sheet.min .full{visibility:hidden}
/* Pix */
#pix{position:absolute;inset:0;z-index:20;display:none;align-items:flex-end;background:rgba(0,0,0,.55)}
#pix.on{display:flex;animation:fd .3s}@keyframes fd{from{opacity:0}}
.pixbox{width:100%;padding:18px 16px calc(18px + env(safe-area-inset-bottom));border-radius:26px 26px 0 0;background:#111318;box-shadow:0 -10px 40px rgba(0,0,0,.6);animation:up .45s cubic-bezier(.16,1.1,.3,1)}
@keyframes up{from{transform:translateY(100%)}}
.pixbox h3{margin:0 0 4px;font-size:18px}.pixbox p{margin:0 0 12px;font-size:13px;color:var(--soft)}
.qr{display:block;width:170px;height:170px;margin:0 auto 12px;padding:8px;border-radius:14px;background:#fff}
.code{display:flex;gap:8px}.code input{flex:1;min-width:0;padding:12px;border-radius:12px;border:1px solid var(--line);background:#0b0c10;color:var(--ink);font:600 12px monospace}
.code button,.btn2{padding:0 16px;border-radius:12px;border:0;background:var(--ac);color:var(--on);font:800 13px Manrope;cursor:pointer;min-height:44px}
.btn2{width:100%;margin-top:10px;background:rgba(255,255,255,.08);color:var(--ink)}
.wt{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:12px;font-size:12.5px;font-weight:700;color:var(--soft)}
.sp{width:14px;height:14px;border-radius:50%;border:2px solid rgba(255,255,255,.2);border-top-color:var(--ac);animation:rt .8s linear infinite}@keyframes rt{to{transform:rotate(360deg)}}
.teste{margin-top:12px;padding:10px;border-radius:12px;background:rgba(255,176,32,.12);color:#FFD27A;font-size:12px}
.teste button{margin-top:8px;width:100%;min-height:40px;border-radius:10px;border:0;background:#FFB020;color:#111;font:800 13px Manrope}
/* Sucesso */
#ok{position:absolute;z-index:30;left:50%;top:42%;transform:translate(-50%,-50%) scale(.6);opacity:0;pointer-events:none;text-align:center;transition:all .5s cubic-bezier(.2,.8,.2,1.4)}
#ok.on{transform:translate(-50%,-50%) scale(1);opacity:1}
#ok .ck{width:96px;height:96px;margin:0 auto 12px;border-radius:50%;display:grid;place-items:center;background:radial-gradient(circle at 35% 30%,#7CF7A9,#22C55E 60%,#118a3f);box-shadow:0 20px 50px -10px rgba(34,197,94,.6)}
#ok b{display:block;font:900 22px Unbounded;letter-spacing:-.03em;text-shadow:0 4px 20px #000}
#ok span{font-weight:700;color:var(--soft);text-shadow:0 2px 10px #000}
.cf{position:absolute;z-index:29;top:-12px;width:8px;height:12px;border-radius:2px;pointer-events:none;animation:fall linear forwards}
@keyframes fall{to{transform:translateY(110vh) rotate(var(--r));opacity:.9}}
.end{position:absolute;inset:0;z-index:15;display:none;place-items:center;text-align:center;padding:24px;background:rgba(0,0,0,.78)}
.end.on{display:grid}.end a{display:inline-block;margin-top:14px;padding:14px 20px;border-radius:14px;background:#fff;color:#111;font-weight:800;text-decoration:none}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style>
</head>
<body>
<div id="app">
  <div id="stage"></div>
  <div class="shade"></div>
  <div class="top">
    <span class="pill live"><i></i>AO VIVO</span>
    <span class="pill ttl" id="ttl"><?= $e($room['title']) ?></span>
  </div>
  <div class="wait" id="wait"><span class="rd"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7v4l-2 3h18l-2-3V9a7 7 0 0 0-7-7zm0 20a3 3 0 0 0 3-3H9a3 3 0 0 0 3 3z"/></svg></span><span><b id="wait-t"><?= $buyer !== '' ? $e($buyer) . ', fique' : 'Fique' ?> ligado!</b> As ofertas da live aparecem aqui na hora.</span></div>

  <section id="sheet" aria-live="polite">
    <span class="beam" aria-hidden="true"></span>
    <button class="handle" id="handle" type="button" aria-label="Minimizar ou abrir a oferta"></button>
    <div class="mini"><span class="badge" id="m-badge">Oferta</span><span class="clock" id="m-clock">00:00</span></div>
    <div class="full">
      <div class="hd"><span class="badge" id="o-badge">Oferta ao vivo</span><span class="clock" id="o-clock">00:00<small>restam</small></span></div>
      <div class="timebar"><i id="o-bar"></i></div>
      <h2 class="disp" id="o-title"></h2>
      <p id="o-sub"></p>
      <div id="o-fixed" class="fixed"><div><b id="o-q"></b> <span>números</span></div><div style="text-align:right"><span>valor único</span><br><b id="o-p" style="font-size:26px"></b></div></div>
      <div id="o-qty" hidden>
        <div class="pk" id="o-pk"></div>
        <div class="qty"><div class="step"><button type="button" id="q-menos" aria-label="Menos números">–</button><output id="q-n">0</output><button type="button" id="q-mais" aria-label="Mais números">+</button></div><div class="tot"><span>total no Pix</span><b id="q-tot">R$ 0</b></div></div>
      </div>
      <button class="cta" id="cta" type="button"><span id="cta-t">Comprar no Pix</span><span class="ar"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></button>
      <p class="note" id="note">Pix na hora · os números entram na sua compra · você continua na live</p>
    </div>
  </section>

  <div id="pix" role="dialog" aria-modal="true" aria-labelledby="pix-t">
    <div class="pixbox">
      <h3 id="pix-t" class="disp">Pague no Pix</h3>
      <p id="pix-d">Copie o código, pague no app do banco e volte: a live continua aqui.</p>
      <img class="qr" id="pix-qr" alt="QR Code do Pix">
      <div class="code"><input id="pix-code" readonly aria-label="Código Pix copia e cola"><button type="button" id="pix-copy">Copiar</button></div>
      <div class="wt"><span class="sp"></span><span id="pix-st">Aguardando o pagamento…</span></div>
      <div class="teste" id="pix-teste" hidden><b>PIX DE TESTE.</b> Não pague este código.<button type="button" id="pix-sim">Simular pagamento aprovado</button><div id="pix-sim-msg" role="status"></div></div>
      <button type="button" class="btn2" id="pix-x">Voltar para a live</button>
    </div>
  </div>

  <div id="ok" role="status"><div class="ck"><svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="#06140b" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></div><b id="ok-t">Pagamento aprovado!</b><span>Seus números já estão concorrendo.</span></div>
  <div class="end" id="end"><div><p class="disp" style="font-size:22px;margin:0 0 6px">A live terminou</p><p style="color:var(--soft);margin:0">Obrigado por assistir! Seus números estão na sua conta da rifa.</p><?php if ($backUrl !== ''): ?><a href="<?= $e($backUrl) ?>" target="_top" rel="noopener">Ver meus números</a><?php endif; ?></div></div>
</div>
<script>window.__LIVE__ = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script>
(function () {
  'use strict';
  var B = window.__LIVE__, $ = function (id) { return document.getElementById(id); };
  var oferta = null, qtd = 0, skew = 0, txAtual = null, poll = null, tick = null, fechouEm = 0;
  function moeda(n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function int(n) { return Number(n || 0).toLocaleString('pt-BR'); }
  function agora() { return Date.now() / 1000 + skew; }

  // Vídeo da live
  (function () {
    var v = B.video || {}, st = $('stage');
    if (v.type === 'youtube') {
      var f = document.createElement('iframe');
      f.src = 'https://www.youtube.com/embed/' + v.id + '?autoplay=1&mute=1&playsinline=1&rel=0&modestbranding=1';
      f.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen'; f.title = 'Live';
      st.appendChild(f);
    } else if (v.type === 'vturb') {
      var el = document.createElement(v.smart ? 'vturb-smartplayer' : 'div'); el.id = 'vid-' + v.player;
      st.appendChild(el);
      var s = document.createElement('script'); s.async = true; s.src = v.script; document.head.appendChild(s);
    } else if (v.type === 'iframe') {
      var g = document.createElement('iframe'); g.src = v.url; g.allow = 'autoplay; fullscreen; picture-in-picture'; g.title = 'Live'; st.appendChild(g);
    } else {
      var n = document.createElement('div'); n.className = 'novideo'; n.textContent = 'A transmissão começa em instantes…'; st.appendChild(n);
    }
  })();

  function cor(c) {
    if (!/^#[0-9a-f]{6}$/i.test(c || '')) c = '#FF3D3D';
    var r = parseInt(c.slice(1, 3), 16), g = parseInt(c.slice(3, 5), 16), b = parseInt(c.slice(5, 7), 16);
    var s = document.documentElement.style;
    s.setProperty('--ac', c); s.setProperty('--glow', 'rgba(' + r + ',' + g + ',' + b + ',.38)');
    s.setProperty('--on', (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6 ? '#0B0C0E' : '#FFFFFF');
  }

  function aplicarEstado(s) {
    if (!s) return;
    skew = (s.server_time || Date.now() / 1000) - Date.now() / 1000;
    $('end').classList.toggle('on', !s.is_live);
    var o = s.offer;
    if (!o || o.ends_at <= agora()) { if (oferta) esconder(); return; }
    if (!oferta || oferta.id !== o.id || oferta.ends_at !== o.ends_at) mostrar(o);
  }

  function mostrar(o) {
    var nova = !oferta || oferta.id !== o.id;
    oferta = o; cor(o.color);
    $('o-badge').textContent = o.badge; $('m-badge').textContent = o.badge;
    $('o-title').textContent = o.title; $('o-sub').textContent = o.subtitle || '';
    $('o-sub').hidden = !o.subtitle;
    var livre = o.mode === 'qty';
    $('o-fixed').hidden = livre; $('o-qty').hidden = !livre;
    if (livre) {
      var pk = $('o-pk'); pk.replaceChildren();
      var lista = o.packages && o.packages.length ? o.packages : [o.min];
      lista.forEach(function (q) {
        var b = document.createElement('button'); b.type = 'button'; b.dataset.q = q;
        b.innerHTML = '';
        b.appendChild(document.createTextNode(int(q)));
        var sm = document.createElement('small'); sm.textContent = moeda(q * o.unit_price); b.appendChild(sm);
        if (q === o.highlight) { var em = document.createElement('em'); em.textContent = 'Mais vendido'; b.appendChild(em); }
        b.addEventListener('click', function () { definirQtd(q); });
        pk.appendChild(b);
      });
      if (nova) definirQtd(o.highlight && lista.indexOf(o.highlight) !== -1 ? o.highlight : lista[0]);
      else definirQtd(qtd || lista[0]);
    } else {
      $('o-q').textContent = '+' + int(o.quotas); $('o-p').textContent = moeda(o.price);
      $('cta-t').textContent = o.cta;
    }
    $('cta').disabled = !B.token;
    $('note').textContent = B.token ? 'Pix na hora · os números entram na sua compra · você continua na live' : 'Para comprar, entre pela página da sua compra na rifa.';
    $('wait').classList.add('hide');
    var sh = $('sheet');
    if (nova) { sh.classList.remove('min'); sh.classList.remove('on'); void sh.offsetWidth; if (navigator.vibrate) navigator.vibrate([60, 40, 60]); }
    sh.classList.add('on');
    clearInterval(tick); tick = setInterval(relogio, 500); relogio();
  }
  function esconder() {
    oferta = null; clearInterval(tick);
    $('sheet').classList.remove('on');
    $('wait').classList.remove('hide');
  }
  function relogio() {
    if (!oferta) return;
    var falta = Math.max(0, Math.round(oferta.ends_at - agora()));
    var txt = ('0' + Math.floor(falta / 60)).slice(-2) + ':' + ('0' + falta % 60).slice(-2);
    $('o-clock').firstChild.nodeValue = txt; $('m-clock').textContent = txt;
    var total = Math.max(60, (oferta.duration_min || 10) * 60);
    $('o-bar').style.transform = 'scaleX(' + Math.min(1, falta / total) + ')';
    $('o-clock').classList.toggle('urg', falta <= 60);
    if (falta <= 0) esconder();
  }
  function definirQtd(q) {
    if (!oferta) return;
    q = Math.max(oferta.min, Math.min(oferta.max, Math.round(q)));
    qtd = q;
    $('q-n').textContent = int(q);
    $('q-tot').textContent = moeda(q * oferta.unit_price);
    $('cta-t').textContent = 'Comprar ' + int(q) + ' números';
    document.querySelectorAll('#o-pk button').forEach(function (b) { b.classList.toggle('sel', Number(b.dataset.q) === q); });
  }
  function passo() { if (!oferta) return 1; var p = oferta.packages || []; return qtd >= 100 ? 10 : (qtd >= 20 ? 5 : 1); }
  $('q-mais').addEventListener('click', function () { definirQtd(qtd + passo()); });
  $('q-menos').addEventListener('click', function () { definirQtd(qtd - passo()); });
  $('handle').addEventListener('click', function () { $('sheet').classList.toggle('min'); });
  document.querySelector('#sheet .mini').addEventListener('click', function () { $('sheet').classList.remove('min'); });

  // Consulta o estado da sala
  function consultar() {
    fetch('/api/v1/live-state.php?sala=' + encodeURIComponent(B.sala), { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d && d.status === 'success') aplicarEstado(d); })
      .catch(function () {});
  }
  aplicarEstado(B.state);
  setInterval(consultar, 3000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { consultar(); if (txAtual && poll) verificar(); } });

  // Compra: o Pix abre por cima da live
  $('cta').addEventListener('click', function () {
    if (!oferta || !B.token) return;
    var btn = this, txt = $('cta-t').textContent;
    btn.disabled = true; $('cta-t').textContent = 'Gerando seu Pix…';
    fetch('/api/pix-upsell.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ offer_id: oferta.id, token: B.token, quantity: oferta.mode === 'qty' ? qtd : undefined, source: 'card_link', source_ref: 'live:' + B.sala }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false; $('cta-t').textContent = txt;
        if (d.status !== 'success' || !d.pix) { $('note').textContent = d.message || 'Não foi possível gerar o Pix. Tente de novo.'; return; }
        txAtual = d.transaction_id;
        $('pix-qr').src = d.pix.qr_base64; $('pix-code').value = d.pix.copy_paste;
        $('pix-t').textContent = 'Pague ' + moeda(d.pix.amount) + ' no Pix';
        $('pix-teste').hidden = !d.test_mode; $('pix-sim').disabled = false; $('pix-sim-msg').textContent = '';
        $('pix-st').textContent = 'Aguardando o pagamento…';
        $('pix').classList.add('on');
        clearInterval(poll); poll = setInterval(verificar, 3000);
      })
      .catch(function () { btn.disabled = false; $('cta-t').textContent = txt; $('note').textContent = 'Sem conexão. Tente de novo.'; });
  });
  function verificar() {
    if (!txAtual) return;
    var tx = txAtual;
    fetch('/api/pix-status.php?tx_id=' + tx + '&token=' + encodeURIComponent(B.token))
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res.status === 'success' && res.paid && tx === txAtual) { txAtual = null; clearInterval(poll); aprovado(res.quotas); }
      }).catch(function () {});
  }
  function aprovado(q) {
    $('pix').classList.remove('on');
    $('ok-t').textContent = q ? '+' + int(q) + ' números confirmados!' : 'Pagamento aprovado!';
    $('ok').classList.add('on');
    confete();
    if (navigator.vibrate) navigator.vibrate([80, 60, 160]);
    $('sheet').classList.add('min');
    setTimeout(function () { $('ok').classList.remove('on'); }, 3200);
  }
  function confete() {
    var cores = [getComputedStyle(document.documentElement).getPropertyValue('--ac'), '#FFB020', '#FFFFFF', '#22C55E'];
    for (var i = 0; i < 60; i++) {
      var s = document.createElement('i'); s.className = 'cf';
      s.style.left = Math.random() * 100 + '%'; s.style.background = cores[i % cores.length];
      s.style.setProperty('--r', (Math.random() * 720 - 360) + 'deg');
      s.style.animationDuration = (1.6 + Math.random() * 1.6) + 's'; s.style.animationDelay = Math.random() * .3 + 's';
      $('app').appendChild(s); setTimeout(function (el) { el.remove(); }, 3800, s);
    }
  }
  $('pix-x').addEventListener('click', function () { $('pix').classList.remove('on'); });
  $('pix-copy').addEventListener('click', function () {
    var inp = $('pix-code'), b = this;
    function ok(t) { b.textContent = t; setTimeout(function () { b.textContent = 'Copiar'; }, 2200); }
    inp.select(); try { inp.setSelectionRange(0, inp.value.length); } catch (e) {}
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(inp.value).then(function () { ok('Copiado!'); }, function () { ok(document.execCommand('copy') ? 'Copiado!' : 'Selecionado'); });
    else ok(document.execCommand('copy') ? 'Copiado!' : 'Selecionado');
  });
  $('pix-sim').addEventListener('click', function () {
    var b = this; if (!txAtual) return; b.disabled = true; $('pix-sim-msg').textContent = 'Simulando…';
    fetch('/api/pix-test-pay.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ transaction_id: txAtual, token: B.token }) })
      .then(function (r) { return r.json(); })
      .then(function (d) { $('pix-sim-msg').textContent = d.message || ''; if (d.status === 'success') verificar(); else b.disabled = false; })
      .catch(function () { b.disabled = false; $('pix-sim-msg').textContent = 'Erro de conexão.'; });
  });
})();
</script>
</body>
</html>
