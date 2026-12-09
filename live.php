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
// Domínio do cliente: só abre pelo link da compra (token) ou pela pré-visualização assinada do painel.
if ($slug !== '') \App\Support\PrivateAccess::guard($pdo, $config, '/l/' . $slug);
// Prévia do modelo na tela "Nova página" (/live.php?modelo=1): sala de exemplo, sem banco e sem Pix.
$demo = $slug === '' && ($_GET['modelo'] ?? '') === '1';
$room = $demo
    ? ['slug' => 'modelo', 'title' => 'Horário premiado', 'workspace_id' => 0, 'video' => '', 'is_live' => 1]
    : LiveRoom::bySlug($pdo, $slug);
if ($demo) header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=utf-8');
if (!$room) {
    http_response_code(404);
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Live não encontrada</title></head><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#07080b;color:#f4f6f8;font:16px system-ui;text-align:center"><p>Esta live não está disponível.</p></body></html>';
    exit;
}
$video = LiveRoom::video($room['video']);
$state = $demo
    ? ['is_live' => true, 'title' => 'Horário premiado', 'server_time' => time(), 'offer' => [
        'id' => 0, 'ends_at' => time() + 600, 'mode' => 'qty', 'badge' => 'Oferta ao vivo', 'title' => 'Números em dobro',
        'subtitle' => 'Só enquanto a live estiver no ar', 'price' => 0, 'quotas' => 0, 'unit_price' => 0.5, 'min' => 10, 'max' => 1000,
        'packages' => [10, 50, 100, 200], 'highlight' => 50, 'duration_min' => 10, 'cta' => 'Comprar no Pix', 'color' => '#C6FF3D']]
    : LiveRoom::state($pdo, $room);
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
    'demo' => $demo,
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
@property --sx{syntax:'<percentage>';inherits:false;initial-value:20%}
@keyframes ang{to{--ang:360deg}}
:root{--ac:#C6FF3D;--ach:#DDFF8A;--acd:#739424;--ac2:hsl(118,100%,56%);--on:#0B0C0E;--glow:rgba(198,255,61,.34);--glows:rgba(198,255,61,.16);
  --bg:#050607;--bgt:#16191F;--sheet:rgba(20,22,27,.80);--ink:#F4F6F8;--soft:#9AA2AE;--line:rgba(255,255,255,.10);--track:rgba(255,255,255,.09)}
*{box-sizing:border-box}[hidden]{display:none!important}
html,body{margin:0;height:100%;color:var(--ink);font-family:Manrope,system-ui,sans-serif;-webkit-tap-highlight-color:transparent;
  background:radial-gradient(80% 40% at 50% 100%,var(--glows),transparent 70%),radial-gradient(130% 70% at 50% 0%,var(--bgt),var(--bg) 62%) fixed;background-color:var(--bg)}
.disp{font-family:Unbounded,system-ui,sans-serif;letter-spacing:-.045em}
#app{position:relative;max-width:440px;height:100vh;height:100dvh;min-height:560px;margin:0 auto;padding:0 14px calc(18px + env(safe-area-inset-bottom));display:flex;flex-direction:column;overflow:hidden}
/* palco */
#stage{position:relative;flex:1 1 auto;min-height:0;margin:0 -14px;border-radius:0 0 30px 30px;overflow:hidden;background:#06070a;isolation:isolate}
#stage::before{content:"";position:absolute;inset:-20%;z-index:0;pointer-events:none;background:radial-gradient(45% 35% at 28% 30%,var(--glow),transparent 70%),radial-gradient(40% 35% at 75% 62%,color-mix(in srgb,var(--ac2) 45%,transparent),transparent 70%);filter:blur(24px);animation:drift 9s ease-in-out infinite alternate}
@keyframes drift{to{transform:translate(6%,4%) scale(1.15)}}
#player{position:absolute;inset:0;z-index:1}
#player iframe,#player vturb-smartplayer,#player>div{position:absolute;inset:0;width:100%;height:100%;border:0}
.live-som{position:absolute;left:50%;top:42%;transform:translate(-50%,-50%);z-index:4;display:flex;flex-direction:column;align-items:center;gap:4px;padding:16px 22px 14px;border:0;border-radius:20px;background:rgba(6,10,24,.78);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);color:#fff;font:inherit;box-shadow:0 0 0 1px rgba(255,255,255,.18),0 20px 40px -10px rgba(0,0,0,.7);white-space:nowrap;cursor:pointer}
.live-som i{width:46px;height:46px;border-radius:50%;background:#FF3B4E url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M11 5 6 9H2v6h4l5 4z'/%3E%3Cpath d='M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14'/%3E%3C/svg%3E") center/24px no-repeat}
.live-som b{margin-top:6px;font-size:15px;font-weight:800}.live-som span{font-size:13px;font-weight:700;opacity:.78}
.novideo{position:absolute;inset:0;display:grid;place-items:center;text-align:center;padding:24px;color:var(--soft);font-weight:700}
#stage::after{content:"";position:absolute;inset:0;z-index:2;pointer-events:none;background:linear-gradient(180deg,rgba(0,0,0,.5),transparent 20%,transparent 70%,rgba(0,0,0,.55))}
.top{position:absolute;z-index:7;left:14px;right:14px;top:calc(14px + env(safe-area-inset-top));display:flex;justify-content:space-between;gap:8px;pointer-events:none}
.pill{display:inline-flex;align-items:center;gap:7px;height:32px;padding:0 12px;border-radius:99px;background:rgba(8,9,12,.55);-webkit-backdrop-filter:blur(14px);backdrop-filter:blur(14px);box-shadow:inset 0 0 0 1px rgba(255,255,255,.14);font:800 12px/1 Manrope,sans-serif;color:#fff;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}
.live{background:rgba(255,46,46,.92);box-shadow:none}
.live i{width:7px;height:7px;border-radius:50%;background:#fff;animation:lv 1.4s infinite}
@keyframes lv{0%{box-shadow:0 0 0 0 rgba(255,255,255,.7)}70%{box-shadow:0 0 0 7px rgba(255,255,255,0)}100%{box-shadow:0 0 0 0 rgba(255,255,255,0)}}
.ok{flex:none;width:20px;height:20px;margin-left:-6px;border-radius:50%;background:var(--ac);color:var(--on);display:grid;place-items:center}
/* cartão de vidro */
.glass{position:relative;z-index:3;margin-top:-42px;padding:16px;border-radius:26px;overflow:hidden;background:var(--sheet);-webkit-backdrop-filter:blur(22px) saturate(1.4);backdrop-filter:blur(22px) saturate(1.4);box-shadow:inset 0 0 0 1px var(--line),inset 0 1px 0 rgba(255,255,255,.12),0 30px 60px -20px rgba(0,0,0,.6)}
.glass::before{content:"";position:absolute;inset:0;border-radius:inherit;pointer-events:none;background:radial-gradient(60% 80% at var(--sx) 0%,var(--glows),transparent 70%);animation:spot 6s ease-in-out infinite alternate}
@keyframes spot{from{--sx:15%}to{--sx:85%}}
.beam{position:absolute;inset:0;border-radius:inherit;padding:1.6px;pointer-events:none;background:conic-gradient(from var(--ang),transparent 0 60%,var(--ac2) 72%,var(--ac) 80%,#fff 83%,var(--ac) 86%,transparent 94%);-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask-composite:exclude;animation:ang 4.5s linear infinite}
.glass>*:not(.beam){position:relative}
.anim{animation:rise .6s cubic-bezier(.2,.8,.2,1) both}
@keyframes rise{from{opacity:0;transform:translateY(16px) scale(.98)}to{opacity:1;transform:none}}
/* espera */
.wait{display:flex;align-items:center;gap:14px}
.radar{position:relative;flex:none;width:46px;height:46px;border-radius:15px;background:var(--glows);color:var(--ac);display:grid;place-items:center}
.radar::before,.radar::after{content:"";position:absolute;inset:0;border-radius:15px;border:2px solid var(--ac);animation:rp 2s ease-out infinite}
.radar::after{animation-delay:1s}@keyframes rp{from{transform:scale(1);opacity:.8}to{transform:scale(1.7);opacity:0}}
.wait b{display:block;font:800 15px/1.2 Unbounded,sans-serif;letter-spacing:-.02em}
.wait span{font-size:13px;font-weight:600;color:var(--soft)}
/* oferta */
.hd{display:flex;align-items:center;justify-content:space-between;gap:10px}
.badge{position:relative;overflow:hidden;display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border-radius:99px;background:var(--ac);color:var(--on);font:800 11px/1 Unbounded,sans-serif;letter-spacing:0;text-transform:uppercase}
.badge::after{content:"";position:absolute;top:0;bottom:0;left:0;width:40%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.7),transparent);transform:translateX(-150%) skewX(-18deg);animation:sw 2.4s ease-in-out infinite}
@keyframes sw{55%,100%{transform:translateX(330%) skewX(-18deg)}}
.clock{display:inline-flex;align-items:center;gap:7px;height:32px;padding:0 12px;border-radius:99px;background:rgba(255,255,255,.06);box-shadow:inset 0 0 0 1px var(--line);font:800 14px/1 Unbounded,sans-serif;font-variant-numeric:tabular-nums;letter-spacing:0}
.clock i{width:7px;height:7px;border-radius:50%;background:#FF4D4D;animation:lv2 1.4s infinite}
@keyframes lv2{70%{box-shadow:0 0 0 7px rgba(255,77,77,0)}0%{box-shadow:0 0 0 0 rgba(255,77,77,.6)}}
.clock.urg{color:#FF6B6B}
#o-title{margin:12px 0 0;font-size:24px;font-weight:900;line-height:1.02}
#o-sub{margin:5px 0 0;font-size:13px;font-weight:600;line-height:1.35;color:var(--soft)}
.bar{position:relative;height:6px;margin:12px 0 2px;border-radius:9px;background:var(--track);overflow:hidden}
.bar i{position:absolute;inset:0;transform-origin:left;border-radius:9px;background:linear-gradient(90deg,var(--ac2),var(--ac));transition:transform 1s linear}
.lbl{margin:12px 0 4px;font-size:11px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--soft)}
.fixed{display:flex;align-items:flex-end;justify-content:space-between;gap:10px;margin-top:12px}
.num{display:flex;align-items:baseline;gap:8px}
.num b{font:900 44px/.9 Unbounded,sans-serif;letter-spacing:-.04em;font-variant-numeric:tabular-nums}
.num span{font-size:13px;font-weight:700;color:var(--soft)}
.price{text-align:right}.price span{display:block;font-size:11px;font-weight:700;color:var(--soft)}
.price b{display:block;margin-top:2px;font:800 26px/1 Unbounded,sans-serif;letter-spacing:-.03em;white-space:nowrap}
.pk{display:grid;grid-template-columns:repeat(4,1fr);gap:7px;margin-top:4px}
.pk button{position:relative;padding:11px 4px 9px;border-radius:16px;border:0;background:rgba(255,255,255,.05);box-shadow:inset 0 0 0 1px var(--line);color:var(--ink);font:800 16px/1 Unbounded,sans-serif;letter-spacing:-.03em;cursor:pointer;transition:transform .2s cubic-bezier(.2,.8,.2,1.4),box-shadow .2s,background .2s}
.pk button small{display:block;margin-top:5px;font:700 10px Manrope,sans-serif;letter-spacing:0;color:var(--soft)}
.pk button.sel{background:color-mix(in srgb,var(--ac) 14%,transparent);box-shadow:inset 0 0 0 2px var(--ac),0 10px 24px -12px var(--glow);transform:translateY(-2px)}
.pk button em{position:absolute;left:50%;top:-8px;transform:translateX(-50%);padding:2px 7px;border-radius:99px;background:var(--ac);color:var(--on);font:800 8.5px Manrope,sans-serif;font-style:normal;letter-spacing:.02em;white-space:nowrap;text-transform:uppercase}
.qty{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px}
.step{display:flex;align-items:center;gap:4px;padding:4px;border-radius:16px;background:rgba(255,255,255,.05);box-shadow:inset 0 0 0 1px var(--line)}
.step button{width:40px;height:40px;border-radius:12px;border:0;background:rgba(255,255,255,.08);color:var(--ink);font:800 20px/1 Manrope,sans-serif;cursor:pointer}
.step button:active{transform:scale(.9)}
.step output{min-width:64px;text-align:center;font:900 20px/1 Unbounded,sans-serif;font-variant-numeric:tabular-nums;letter-spacing:-.03em}
/* botão */
.cta{position:relative;isolation:isolate;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:10px;width:100%;min-height:66px;margin-top:14px;padding:9px 9px 9px 22px;border:0;border-radius:20px;background:linear-gradient(180deg,var(--ach),var(--ac) 60%);color:var(--on);font:800 16px/1.15 Unbounded,sans-serif;letter-spacing:-.02em;text-align:left;cursor:pointer;box-shadow:inset 0 1px 0 rgba(255,255,255,.55),0 18px 40px -12px var(--glow)}
.cta::after{content:"";position:absolute;top:0;bottom:0;left:0;width:45%;z-index:-1;background:linear-gradient(100deg,transparent,rgba(255,255,255,.65),transparent);transform:translateX(-130%) skewX(-18deg);animation:sw 2.6s ease-in-out infinite}
.cta::before{content:"";position:absolute;inset:0;border-radius:inherit;padding:1.5px;background:conic-gradient(from var(--ang),transparent 0 70%,#fff 85%,transparent 95%);-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask-composite:exclude;animation:ang 2.2s linear infinite}
.cta small{display:block;margin-top:3px;font:800 11.5px/1.2 Manrope,sans-serif;letter-spacing:0;opacity:.72}
.cta .ar{flex:none;width:48px;height:48px;border-radius:15px;background:rgba(0,0,0,.16);display:grid;place-items:center}
.cta .ar svg{animation:nd 1.3s ease-in-out infinite}@keyframes nd{50%{transform:translateX(4px)}}
.cta:disabled{opacity:.55}.cta:active{transform:scale(.985)}
.note{margin:10px 0 0;text-align:center;font-size:12px;font-weight:700;color:var(--soft)}
/* Pix */
#pix{position:fixed;inset:0;z-index:20;display:none;align-items:flex-end;justify-content:center;background:rgba(0,0,0,.5);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}
#pix.on{display:flex;animation:fd .3s}@keyframes fd{from{opacity:0}}
.pixbox{position:relative;width:100%;max-width:440px;padding:20px 16px calc(18px + env(safe-area-inset-bottom));border-radius:28px 28px 0 0;overflow:hidden;background:var(--sheet);-webkit-backdrop-filter:blur(26px) saturate(1.4);backdrop-filter:blur(26px) saturate(1.4);box-shadow:inset 0 0 0 1px var(--line),inset 0 1px 0 rgba(255,255,255,.12);animation:up .5s cubic-bezier(.16,1.1,.3,1)}
.pixbox>*:not(.beam){position:relative}
@keyframes up{from{transform:translateY(100%)}}
.pixbox h3{margin:0 0 4px;font-size:20px;font-weight:900}.pixbox p{margin:0 0 14px;font-size:13px;font-weight:600;color:var(--soft)}
.qr{display:block;width:176px;height:176px;margin:0 auto 14px;padding:10px;border-radius:20px;background:#fff;box-shadow:0 20px 40px -18px var(--glow)}
.code{display:flex;gap:8px}.code input{flex:1;min-width:0;padding:0 12px;height:48px;border-radius:14px;border:0;background:rgba(255,255,255,.06);box-shadow:inset 0 0 0 1px var(--line);color:var(--ink);font:600 12px monospace}
.code button{flex:none;padding:0 18px;height:48px;border-radius:14px;border:0;background:var(--ac);color:var(--on);font:800 13px Manrope,sans-serif;cursor:pointer}
.wt{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:14px;font-size:12.5px;font-weight:700;color:var(--soft)}
.sp{width:14px;height:14px;border-radius:50%;border:2px solid var(--track);border-top-color:var(--ac);animation:rt .8s linear infinite}@keyframes rt{to{transform:rotate(360deg)}}
.teste{margin-top:12px;padding:12px;border-radius:16px;background:rgba(255,176,32,.10);box-shadow:inset 0 0 0 1px rgba(255,176,32,.25);color:#FFD27A;font-size:12px;font-weight:600}
.teste button{display:block;width:100%;margin-top:8px;min-height:42px;border-radius:12px;border:0;background:#FFB020;color:#111;font:800 13px Manrope,sans-serif}
.btn2{display:block;width:100%;margin-top:10px;min-height:46px;border-radius:14px;border:0;background:transparent;box-shadow:inset 0 0 0 1px var(--line);color:var(--ink);font:800 13px Manrope,sans-serif;cursor:pointer}
/* aprovado */
#ok{position:fixed;inset:0;z-index:30;display:grid;place-items:center;pointer-events:none;opacity:0;transition:opacity .3s;background:rgba(5,6,7,.62);-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px)}
#ok.on{opacity:1}
#ok .c{text-align:center;transform:scale(.7);transition:transform .6s cubic-bezier(.2,.8,.2,1.4)}#ok.on .c{transform:none}
#ok .ck{position:relative;width:116px;height:116px;margin:0 auto 16px;border-radius:50%;display:grid;place-items:center;background:radial-gradient(circle at 35% 30%,var(--ach),var(--ac) 60%,var(--acd));color:var(--on);box-shadow:inset 0 3px 0 rgba(255,255,255,.5),0 20px 40px -10px var(--glow)}
#ok .ck::before{content:"";position:absolute;inset:-18px;z-index:-1;border-radius:50%;opacity:.7;filter:blur(14px);background:conic-gradient(from var(--ang),transparent,var(--ac),transparent 40%,var(--ac2),transparent 80%);animation:ang 3s linear infinite}
#ok b{display:block;font:900 24px/1.1 Unbounded,sans-serif;letter-spacing:-.04em;text-shadow:0 4px 24px #000}
#ok span{display:block;margin-top:6px;font-weight:700;color:var(--soft);text-shadow:0 2px 12px #000}
.cf{position:fixed;z-index:29;top:-12px;width:8px;height:12px;border-radius:2px;pointer-events:none;animation:fall linear forwards}
@keyframes fall{to{transform:translateY(110vh) rotate(var(--r))}}
.end{position:fixed;inset:0;z-index:15;display:none;place-items:center;padding:24px;background:rgba(5,6,7,.82);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px)}
.end.on{display:grid}
.end .glass{margin:0;max-width:380px;text-align:center}
.end a{display:block;margin-top:16px;padding:16px;border-radius:16px;background:var(--ac);color:var(--on);font:800 14px Unbounded,sans-serif;text-decoration:none}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}}
</style>
</head>
<body>
<div id="app">
  <div id="stage"><div id="player"></div></div>
  <div class="top">
    <span class="pill live"><i></i>AO VIVO</span>
    <span class="pill"><?php if ($buyer !== ''): ?><span class="ok"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></span><?php endif; ?><span><?= $e($buyer !== '' ? 'Compra aprovada · ' . $buyer : $room['title']) ?></span></span>
  </div>

  <section class="glass" id="card" aria-live="polite">
    <span class="beam" aria-hidden="true"></span>
    <div class="wait" id="wait">
      <span class="radar"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="2"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4"/></svg></span>
      <div><b><?= $buyer !== '' ? $e($buyer) . ', fique ligado!' : 'Fique ligado!' ?></b><span>As ofertas da live aparecem aqui na hora. Não feche esta tela.</span></div>
    </div>
    <div id="offer" hidden>
      <div class="hd"><span class="badge" id="o-badge">Oferta ao vivo</span><span class="clock" id="o-clock-box"><i></i><b id="o-clock">00:00</b></span></div>
      <h2 class="disp" id="o-title"></h2>
      <p id="o-sub"></p>
      <div class="bar"><i id="o-bar"></i></div>
      <div id="o-fixed" class="fixed"><div><p class="lbl" style="margin-top:0">Você recebe</p><div class="num"><b id="o-q"></b><span>números</span></div></div><div class="price"><span>valor único</span><b id="o-p"></b></div></div>
      <div id="o-qty" hidden>
        <p class="lbl">Escolha seus números</p>
        <div class="pk" id="o-pk"></div>
        <div class="qty"><div class="step"><button type="button" id="q-menos" aria-label="Menos números">–</button><output id="q-n">0</output><button type="button" id="q-mais" aria-label="Mais números">+</button></div><div class="price"><span>total no Pix</span><b id="q-tot">R$ 0</b></div></div>
      </div>
    </div>
  </section>
  <button class="cta" id="cta" type="button" hidden><span><span id="cta-t">Comprar no Pix</span><small id="cta-s">Pix na hora · você continua na live</small></span><span class="ar"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></button>
  <p class="note" id="note" hidden></p>

  <div id="pix" role="dialog" aria-modal="true" aria-labelledby="pix-t">
    <div class="pixbox">
      <span class="beam" aria-hidden="true"></span>
      <h3 id="pix-t" class="disp">Pague no Pix</h3>
      <p>Copie o código, pague no app do banco e volte: a live continua aqui.</p>
      <img class="qr" id="pix-qr" alt="QR Code do Pix">
      <div class="code"><input id="pix-code" readonly aria-label="Código Pix copia e cola"><button type="button" id="pix-copy">Copiar</button></div>
      <div class="wt"><span class="sp"></span><span id="pix-st">Aguardando o pagamento…</span></div>
      <div class="teste" id="pix-teste" hidden><b>PIX DE TESTE.</b> Não pague este código.<button type="button" id="pix-sim">Simular pagamento aprovado</button><div id="pix-sim-msg" role="status"></div></div>
      <button type="button" class="btn2" id="pix-x">Voltar para a live</button>
    </div>
  </div>

  <div id="ok" role="status"><div class="c"><div class="ck"><svg width="54" height="54" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></div><b id="ok-t">Pagamento aprovado!</b><span>Seus números já estão concorrendo.</span></div></div>
  <div class="end" id="end"><div class="glass"><span class="beam" aria-hidden="true"></span><p class="disp" style="font-size:22px;font-weight:900;margin:0 0 6px">A live terminou</p><p style="color:var(--soft);margin:0;font-weight:600">Obrigado por assistir! Seus números estão na sua conta da rifa.</p><?php if ($backUrl !== ''): ?><a href="<?= $e($backUrl) ?>" target="_top" rel="noopener">Ver meus números</a><?php endif; ?></div></div>
</div>
<script>window.__LIVE__ = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script>
(function () {
  'use strict';
  var B = window.__LIVE__, $ = function (id) { return document.getElementById(id); };
  var oferta = null, qtd = 0, skew = 0, txAtual = null, poll = null, tick = null;
  function moeda(n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).replace(',00', ''); }
  function int(n) { return Number(n || 0).toLocaleString('pt-BR'); }
  function agora() { return Date.now() / 1000 + skew; }

  (function () {
    var v = B.video || {}, st = $('player');
    if (v.type === 'youtube') {
      var f = document.createElement('iframe');
      f.src = 'https://www.youtube.com/embed/' + v.id + '?autoplay=1&mute=1&playsinline=1&rel=0&modestbranding=1';
      f.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen'; f.title = 'Live'; st.appendChild(f);
    } else if (v.type === 'vturb') {
      var el = document.createElement(v.smart ? 'vturb-smartplayer' : 'div'); el.id = 'vid-' + v.player; st.appendChild(el);
      var s = document.createElement('script'); s.async = true; s.src = v.script; document.head.appendChild(s);
    } else if (v.type === 'file') {
      // Vídeo enviado (mp4): começa sozinho sem som (regra dos navegadores) e o primeiro toque liga o som.
      var vd = document.createElement('video'); vd.src = v.url; vd.autoplay = true; vd.muted = true; vd.loop = true; vd.playsInline = true;
      vd.setAttribute('playsinline', ''); vd.setAttribute('webkit-playsinline', ''); vd.preload = 'auto';
      vd.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;object-fit:cover;background:#000';
      st.appendChild(vd);
      var p0 = vd.play(); if (p0 && p0.catch) p0.catch(function () {});
      var aviso = document.createElement('button'); aviso.type = 'button'; aviso.className = 'live-som';
      aviso.innerHTML = '<i aria-hidden="true"></i><b>Você está na live</b><span>Toque para ouvir</span>';
      st.appendChild(aviso);
      var liga = function () { vd.muted = false; vd.volume = 1; var p1 = vd.play(); if (p1 && p1.catch) p1.catch(function () {}); if (aviso.parentNode) aviso.remove(); };
      ['pointerdown', 'touchstart', 'keydown'].forEach(function (ev) { document.addEventListener(ev, liga, { once: true, passive: true, capture: true }); });
    } else if (v.type === 'iframe') {
      var g = document.createElement('iframe'); g.src = v.url; g.allow = 'autoplay; fullscreen; picture-in-picture'; g.title = 'Live'; st.appendChild(g);
    } else {
      var n = document.createElement('div'); n.className = 'novideo'; n.textContent = 'A transmissão começa em instantes…'; st.appendChild(n);
    }
  })();

  // Cor da oferta: mesma lógica dos modelos (variações, segunda cor e texto legível)
  function cor(c) {
    if (!/^#[0-9a-f]{6}$/i.test(c || '')) c = '#C6FF3D';
    var r = parseInt(c.slice(1, 3), 16), g = parseInt(c.slice(3, 5), 16), b = parseInt(c.slice(5, 7), 16);
    var mix = function (t, to) { return 'rgb(' + [r, g, b].map(function (x) { return Math.round(x + (to - x) * t); }).join(',') + ')'; };
    var rr = r / 255, gg = g / 255, bb = b / 255, mx = Math.max(rr, gg, bb), mn = Math.min(rr, gg, bb), d = mx - mn, l = (mx + mn) / 2, h = 0, s = d === 0 ? 0 : d / (1 - Math.abs(2 * l - 1));
    if (d) { h = mx === rr ? ((gg - bb) / d) % 6 : mx === gg ? (bb - rr) / d + 2 : (rr - gg) / d + 4; h *= 60; }
    var st = document.documentElement.style;
    st.setProperty('--ac', c); st.setProperty('--ach', mix(.38, 255)); st.setProperty('--acd', mix(.42, 0));
    st.setProperty('--ac2', 'hsl(' + Math.round((h + 38 + 360) % 360) + ',' + Math.round(Math.min(1, s + .1) * 100) + '%,' + Math.round(Math.max(.45, Math.min(.65, l)) * 100) + '%)');
    st.setProperty('--glow', 'rgba(' + r + ',' + g + ',' + b + ',.34)'); st.setProperty('--glows', 'rgba(' + r + ',' + g + ',' + b + ',.16)');
    st.setProperty('--on', (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6 ? '#0B0C0E' : '#FFFFFF');
  }

  function aplicarEstado(s) {
    if (!s) return;
    skew = (s.server_time || Date.now() / 1000) - Date.now() / 1000;
    $('end').classList.toggle('on', !s.is_live);
    var o = s.offer;
    if (!o || o.ends_at <= agora()) { if (oferta) esconder(); return; }
    if (!oferta || oferta.id !== o.id || oferta.ends_at !== o.ends_at) mostrar(o);
  }
  function reanimar(el) { el.classList.remove('anim'); void el.offsetWidth; el.classList.add('anim'); }
  function mostrar(o) {
    var nova = !oferta || oferta.id !== o.id;
    oferta = o; cor(o.color);
    $('o-badge').textContent = o.badge; $('o-title').textContent = o.title;
    $('o-sub').textContent = o.subtitle || ''; $('o-sub').hidden = !o.subtitle;
    var livre = o.mode === 'qty';
    $('o-fixed').hidden = livre; $('o-qty').hidden = !livre;
    if (livre) {
      var pk = $('o-pk'); pk.replaceChildren();
      var lista = o.packages && o.packages.length ? o.packages : [o.min];
      lista.forEach(function (q) {
        var b = document.createElement('button'); b.type = 'button'; b.dataset.q = q;
        b.appendChild(document.createTextNode(int(q)));
        var sm = document.createElement('small'); sm.textContent = moeda(q * o.unit_price); b.appendChild(sm);
        if (q === o.highlight) { var em = document.createElement('em'); em.textContent = 'Mais vendido'; b.appendChild(em); }
        b.addEventListener('click', function () { definirQtd(q); });
        pk.appendChild(b);
      });
      definirQtd(nova ? (o.highlight && lista.indexOf(o.highlight) !== -1 ? o.highlight : lista[0]) : (qtd || lista[0]));
    } else {
      $('o-q').textContent = '+' + int(o.quotas); $('o-p').textContent = moeda(o.price);
      $('cta-t').textContent = o.cta;
    }
    $('wait').hidden = true; $('offer').hidden = false;
    $('cta').hidden = false; $('cta').disabled = !B.token;
    $('note').hidden = !!B.token; $('note').textContent = B.demo ? 'Prévia do modelo: o comprador vê esta sala depois do Pix.' : 'Para comprar, entre pela página da sua compra na rifa.';
    if (nova) { reanimar($('card')); reanimar($('cta')); if (navigator.vibrate) navigator.vibrate([60, 40, 60]); }
    clearInterval(tick); tick = setInterval(relogio, 500); relogio();
  }
  function esconder() {
    oferta = null; clearInterval(tick);
    $('offer').hidden = true; $('wait').hidden = false; $('cta').hidden = true; $('note').hidden = true;
    reanimar($('card'));
  }
  function relogio() {
    if (!oferta) return;
    var falta = Math.max(0, Math.round(oferta.ends_at - agora()));
    $('o-clock').textContent = ('0' + Math.floor(falta / 60)).slice(-2) + ':' + ('0' + falta % 60).slice(-2);
    $('o-bar').style.transform = 'scaleX(' + Math.min(1, falta / Math.max(60, (oferta.duration_min || 10) * 60)) + ')';
    $('o-clock-box').classList.toggle('urg', falta <= 60);
    if (falta <= 0) esconder();
  }
  function definirQtd(q) {
    if (!oferta) return;
    qtd = Math.max(oferta.min, Math.min(oferta.max, Math.round(q)));
    $('q-n').textContent = int(qtd);
    $('q-tot').textContent = moeda(qtd * oferta.unit_price);
    $('cta-t').textContent = 'Comprar ' + int(qtd) + ' números';
    document.querySelectorAll('#o-pk button').forEach(function (b) { b.classList.toggle('sel', Number(b.dataset.q) === qtd); });
  }
  function passo() { return qtd >= 100 ? 10 : (qtd >= 20 ? 5 : 1); }
  $('q-mais').addEventListener('click', function () { definirQtd(qtd + passo()); });
  $('q-menos').addEventListener('click', function () { definirQtd(qtd - passo()); });

  function consultar() {
    fetch('/api/v1/live-state.php?sala=' + encodeURIComponent(B.sala), { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d && d.status === 'success') aplicarEstado(d); })
      .catch(function () {});
  }
  aplicarEstado(B.state);
  if (!B.demo) setInterval(consultar, 3000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { consultar(); if (txAtual) verificar(); } });

  $('cta').addEventListener('click', function () {
    if (!oferta || !B.token) return;
    var btn = this, txt = $('cta-t').textContent;
    btn.disabled = true; $('cta-t').textContent = 'Gerando seu Pix…';
    fetch('/api/pix-upsell.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ offer_id: oferta.id, token: B.token, quantity: oferta.mode === 'qty' ? qtd : undefined, source: 'card_link', source_ref: 'live:' + B.sala }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false; $('cta-t').textContent = txt;
        if (d.status !== 'success' || !d.pix) { $('note').hidden = false; $('note').textContent = d.message || 'Não foi possível gerar o Pix. Tente de novo.'; return; }
        txAtual = d.transaction_id;
        $('pix-qr').src = d.pix.qr_base64; $('pix-code').value = d.pix.copy_paste;
        $('pix-t').textContent = 'Pague ' + moeda(d.pix.amount) + ' no Pix';
        $('pix-teste').hidden = !d.test_mode; $('pix-sim').disabled = false; $('pix-sim-msg').textContent = '';
        $('pix').classList.add('on');
        clearInterval(poll); poll = setInterval(verificar, 3000);
      })
      .catch(function () { btn.disabled = false; $('cta-t').textContent = txt; $('note').hidden = false; $('note').textContent = 'Sem conexão. Tente de novo.'; });
  });
  function verificar() {
    if (!txAtual) return;
    var tx = txAtual;
    fetch('/api/pix-status.php?tx_id=' + tx + '&token=' + encodeURIComponent(B.token))
      .then(function (r) { return r.json(); })
      .then(function (res) { if (res.status === 'success' && res.paid && tx === txAtual) { txAtual = null; clearInterval(poll); aprovado(res.quotas); } })
      .catch(function () {});
  }
  function aprovado(q) {
    $('pix').classList.remove('on');
    $('ok-t').textContent = q ? '+' + int(q) + ' números confirmados!' : 'Pagamento aprovado!';
    $('ok').classList.add('on'); confete();
    if (navigator.vibrate) navigator.vibrate([80, 60, 160]);
    setTimeout(function () { $('ok').classList.remove('on'); }, 3400);
  }
  function confete() {
    var cs = getComputedStyle(document.documentElement), cores = [cs.getPropertyValue('--ac'), cs.getPropertyValue('--ac2'), '#FFFFFF', '#FFD54A'];
    for (var i = 0; i < 60; i++) {
      var s = document.createElement('i'); s.className = 'cf';
      s.style.left = Math.random() * 100 + 'vw'; s.style.background = cores[i % cores.length];
      s.style.setProperty('--r', (Math.random() * 720 - 360) + 'deg');
      s.style.animationDuration = (1.6 + Math.random() * 1.6) + 's'; s.style.animationDelay = Math.random() * .3 + 's';
      document.body.appendChild(s); setTimeout(function (el) { el.remove(); }, 3800, s);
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