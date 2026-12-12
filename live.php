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
// Consulta da página a cada 3 s: estado + pessoas na sala + feed (com cache de 5 s, ver LivePulse).
if (!$demo && ($_GET['pulse'] ?? '') === '1') {
    header('Cache-Control: no-store');
    $v = (string)($_GET['v'] ?? '');
    \App\Http\JsonResponse::success(\App\Live\LivePulse::state($pdo, $room, \App\Live\LivePresence::validVisitor($v) ? $v : ''));
}
$video = LiveRoom::video($room['video']);
$state = $demo
    ? ['is_live' => true, 'title' => 'Horário premiado', 'server_time' => time(), 'offer' => [
        'id' => 0, 'ends_at' => time() + 600, 'mode' => 'qty', 'badge' => 'Oferta ao vivo', 'title' => 'Números em dobro',
        'subtitle' => 'Só enquanto a live estiver no ar', 'price' => 0, 'quotas' => 0, 'unit_price' => 0.5, 'min' => 10, 'max' => 1000,
        'packages' => [10, 50, 100, 200], 'highlight' => 50, 'duration_min' => 10, 'cta' => 'Comprar no Pix', 'color' => '#9FE870', 'sold' => 38],
        'viewers' => 1240, 'feed' => [['name' => 'M***a', 'quotas' => 100, 'amount' => 50, 'at' => time() - 20], ['name' => 'J***o', 'quotas' => 50, 'amount' => 25, 'at' => time() - 70]]]
    : \App\Live\LivePulse::state($pdo, $room);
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
    'preview' => preg_match('/^[a-f0-9]{24}$/', (string)($_GET['preview'] ?? '')) ? (string)$_GET['preview'] : '',
];
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#020817">
<title><?= $e($room['title']) ?> · Ao vivo</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Space+Grotesk:wght@500;600;700&family=Urbanist:wght@700;800;900&display=swap" rel="stylesheet">
<style>
/* Identidade upScale no escuro (fundo #020817, azul #0229C4, lima #9FE870). --ac = cor da oferta escolhida no painel. */
:root{--bg:#020817;--bg2:#05153F;--brand:#3456F0;--ac:#9FE870;--ach:#C4F5A3;--glow:rgba(159,232,112,.34);--glows:rgba(159,232,112,.14);--on:#05153F;
  --ink:#F5F7FF;--soft:#A9B5D6;--line:rgba(255,255,255,.10);--sheet:rgba(7,18,51,.86);--red:#FF3B47;
  --f-ui:'Plus Jakarta Sans',system-ui,sans-serif;--f-num:'Space Grotesk','Plus Jakarta Sans',sans-serif;--f-disp:'Urbanist','Plus Jakarta Sans',sans-serif;
  --safe:env(safe-area-inset-bottom,0px);--ease:cubic-bezier(.32,.72,0,1)}
*{box-sizing:border-box}[hidden]{display:none!important}
html,body{margin:0;height:100%;background:var(--bg);color:var(--ink);font-family:var(--f-ui);-webkit-font-smoothing:antialiased;-webkit-tap-highlight-color:transparent;overscroll-behavior:none}
button{font:inherit;color:inherit}
.num{font-family:var(--f-num);font-variant-numeric:tabular-nums}
#app{position:relative;width:100%;max-width:520px;height:100vh;height:100dvh;margin:0 auto;overflow:hidden;background:radial-gradient(120% 60% at 50% 0%,var(--bg2),var(--bg) 70%)}
@media (min-width:700px){#app{border-left:1px solid var(--line);border-right:1px solid var(--line)}}
/* palco: o vídeo ocupa a tela */
#stage{position:absolute;inset:0;background:#000}
#player{position:absolute;inset:0}
#player iframe,#player video,#player vturb-smartplayer,#player>div{position:absolute;inset:0;width:100%;height:100%;border:0;object-fit:contain;background:#000}
.novideo{display:grid;place-items:center;text-align:center;padding:24px;color:var(--soft);font-weight:700}
#stage::after{content:"";position:absolute;inset:0;pointer-events:none;background:linear-gradient(180deg,rgba(2,8,23,.7),transparent 18%,transparent 55%,rgba(2,8,23,.85))}
/* topo */
.top{position:absolute;z-index:6;left:12px;right:12px;top:calc(12px + env(safe-area-inset-top,0px));display:flex;align-items:center;gap:8px;pointer-events:none}
.pill{display:inline-flex;align-items:center;gap:7px;height:30px;padding:0 11px;border-radius:999px;background:rgba(2,8,23,.55);-webkit-backdrop-filter:blur(14px);backdrop-filter:blur(14px);box-shadow:inset 0 0 0 1px var(--line);font-size:12px;font-weight:700;white-space:nowrap;min-width:0;overflow:hidden;text-overflow:ellipsis}
.pill.live{background:var(--red);box-shadow:none;letter-spacing:.04em;font-weight:800}
.pill.live i{width:7px;height:7px;border-radius:50%;background:#fff;animation:lv 1.4s infinite}
@keyframes lv{0%{box-shadow:0 0 0 0 rgba(255,255,255,.7)}70%{box-shadow:0 0 0 7px rgba(255,255,255,0)}100%{box-shadow:0 0 0 0 rgba(255,255,255,0)}}
.pill svg{flex:none}
.pill.who{margin-left:auto;max-width:48%}
.okdot{flex:none;width:18px;height:18px;border-radius:50%;background:var(--ac);color:var(--on);display:grid;place-items:center}
#sound{position:absolute;z-index:6;left:50%;top:calc(56px + env(safe-area-inset-top,0px));transform:translateX(-50%);display:inline-flex;align-items:center;gap:8px;height:36px;padding:0 14px;border:0;border-radius:999px;background:rgba(255,255,255,.92);color:#05153F;font-size:13px;font-weight:800;cursor:pointer;box-shadow:0 10px 30px -10px rgba(0,0,0,.6);animation:bob 2s ease-in-out infinite}
@keyframes bob{50%{transform:translate(-50%,3px)}}
/* feed de compras flutuante */
#feed{position:absolute;z-index:4;left:12px;right:80px;bottom:calc(140px + var(--safe));display:flex;flex-direction:column;gap:6px;pointer-events:none;transition:bottom .45s var(--ease)}
body.has-offer #feed{bottom:calc(var(--sheet-h,420px) + 10px)}
.buy{align-self:flex-start;display:flex;align-items:center;gap:8px;max-width:100%;padding:7px 12px 7px 7px;border-radius:999px;background:rgba(2,8,23,.6);-webkit-backdrop-filter:blur(12px);backdrop-filter:blur(12px);box-shadow:inset 0 0 0 1px var(--line);font-size:12.5px;font-weight:600;animation:fin .5s var(--ease) both}
.buy b{font-weight:800}
.buy i{flex:none;width:22px;height:22px;border-radius:50%;background:var(--ac);color:var(--on);display:grid;place-items:center;font-style:normal;font-size:11px;font-weight:800}
.buy.out{animation:fout .4s var(--ease) forwards}
@keyframes fin{from{opacity:0;transform:translateY(10px) scale(.96)}}
@keyframes fout{to{opacity:0;transform:translateY(-8px)}}
/* espera (sem oferta no ar) */
#wait{position:absolute;z-index:5;left:12px;right:12px;bottom:calc(14px + var(--safe));display:flex;align-items:center;gap:12px;padding:14px 16px;border-radius:20px;background:var(--sheet);-webkit-backdrop-filter:blur(20px) saturate(1.3);backdrop-filter:blur(20px) saturate(1.3);box-shadow:inset 0 0 0 1px var(--line)}
.radar{position:relative;flex:none;width:42px;height:42px;border-radius:14px;background:var(--glows);color:var(--ac);display:grid;place-items:center}
.radar::before{content:"";position:absolute;inset:0;border-radius:14px;border:2px solid var(--ac);animation:rp 2s ease-out infinite}
@keyframes rp{to{transform:scale(1.6);opacity:0}}
#wait b{display:block;font:800 15px/1.2 var(--f-disp)}
#wait span{font-size:12.5px;color:var(--soft);font-weight:600}
/* oferta: bottom sheet */
#sheet{position:absolute;z-index:8;left:0;right:0;bottom:0;padding:8px 16px calc(16px + var(--safe));border-radius:26px 26px 0 0;background:var(--sheet);-webkit-backdrop-filter:blur(24px) saturate(1.4);backdrop-filter:blur(24px) saturate(1.4);box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 -20px 60px -20px rgba(0,0,0,.7);transform:translateY(110%);transition:transform .5s var(--ease)}
#sheet::before{content:"";position:absolute;inset:0 0 auto 0;height:120px;border-radius:inherit;pointer-events:none;background:radial-gradient(60% 100% at 50% 0%,var(--glows),transparent 70%)}
body.has-offer #sheet{transform:none}
body.has-offer.mini #sheet{transform:translateY(calc(100% - 74px - var(--safe)))}
#sheet>*{position:relative}
.grab{display:block;width:100%;height:22px;margin:0 0 2px;border:0;background:none;cursor:pointer}
.grab::before{content:"";display:block;width:42px;height:5px;margin:0 auto;border-radius:9px;background:rgba(255,255,255,.28)}
.hd{display:flex;align-items:center;gap:8px}
.badge{display:inline-flex;align-items:center;height:26px;padding:0 10px;border-radius:999px;background:var(--ac);color:var(--on);font-size:11px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;max-width:60%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.clock{margin-left:auto;display:inline-flex;align-items:center;gap:7px;height:30px;padding:0 12px;border-radius:999px;background:rgba(255,255,255,.07);box-shadow:inset 0 0 0 1px var(--line);font:700 15px/1 var(--f-num);font-variant-numeric:tabular-nums}
.clock i{width:7px;height:7px;border-radius:50%;background:var(--red);animation:lv 1.4s infinite}
.clock.urg{color:#FF8A92;box-shadow:inset 0 0 0 1px rgba(255,59,71,.5)}
#o-title{margin:10px 0 0;font:800 26px/1.05 var(--f-disp);letter-spacing:-.02em}
#o-sub{margin:4px 0 0;font-size:13px;font-weight:600;color:var(--soft)}
.bar{height:5px;margin:12px 0 0;border-radius:9px;background:rgba(255,255,255,.09);overflow:hidden}
.bar i{display:block;height:100%;border-radius:9px;background:linear-gradient(90deg,var(--brand),var(--ac));transform-origin:left;transition:transform 1s linear}
.proof{display:flex;align-items:center;gap:8px;margin-top:10px;font-size:12.5px;font-weight:700;color:var(--ach)}
.proof .dots{display:flex}.proof .dots span{width:18px;height:18px;margin-left:-5px;border-radius:50%;border:2px solid var(--bg2);background:linear-gradient(135deg,var(--brand),var(--ac))}
.proof .dots span:first-child{margin-left:0}
.lbl{margin:12px 0 6px;font-size:11px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--soft)}
.fixed{display:flex;align-items:flex-end;justify-content:space-between;gap:10px;margin-top:12px}
.big{display:flex;align-items:baseline;gap:6px}.big b{font:700 42px/.95 var(--f-num);letter-spacing:-.03em}.big span{font-size:13px;font-weight:700;color:var(--soft)}
.price{text-align:right}.price span{display:block;font-size:11px;font-weight:700;color:var(--soft)}.price b{display:block;margin-top:2px;font:700 26px/1 var(--f-num);white-space:nowrap}
.pk{display:grid;grid-template-columns:repeat(4,1fr);gap:7px;margin-top:14px}
.pk button{position:relative;padding:11px 4px 9px;border:0;border-radius:14px;background:rgba(255,255,255,.06);box-shadow:inset 0 0 0 1px var(--line);font:700 17px/1 var(--f-num);cursor:pointer;transition:transform .2s var(--ease),box-shadow .2s,background .2s}
.pk button small{display:block;margin-top:5px;font:700 10.5px var(--f-ui);color:var(--soft)}
.pk button.sel{background:color-mix(in srgb,var(--ac) 16%,transparent);box-shadow:inset 0 0 0 2px var(--ac);transform:translateY(-2px)}
.pk button em{position:absolute;left:50%;top:-8px;transform:translateX(-50%);padding:2px 7px;border-radius:99px;background:var(--ac);color:var(--on);font:800 8.5px var(--f-ui);font-style:normal;white-space:nowrap;text-transform:uppercase}
.qty{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:10px}
.step{display:flex;align-items:center;gap:4px;padding:4px;border-radius:14px;background:rgba(255,255,255,.06);box-shadow:inset 0 0 0 1px var(--line)}
.step button{width:42px;height:42px;border:0;border-radius:11px;background:rgba(255,255,255,.09);font:800 20px/1 var(--f-ui);cursor:pointer}
.step button:active{transform:scale(.92)}
.step output{min-width:64px;text-align:center;font:700 20px/1 var(--f-num)}
.cta{position:relative;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:10px;width:100%;min-height:64px;margin-top:14px;padding:8px 8px 8px 20px;border:0;border-radius:18px;background:linear-gradient(180deg,var(--ach),var(--ac) 65%);color:var(--on);font:800 17px/1.15 var(--f-ui);text-align:left;cursor:pointer;box-shadow:inset 0 1px 0 rgba(255,255,255,.5),0 16px 36px -12px var(--glow)}
.cta::after{content:"";position:absolute;top:0;bottom:0;left:0;width:40%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.6),transparent);transform:translateX(-130%) skewX(-18deg);animation:sw 2.6s ease-in-out infinite}
@keyframes sw{55%,100%{transform:translateX(330%) skewX(-18deg)}}
.cta small{display:block;margin-top:2px;font-size:11.5px;font-weight:700;opacity:.72}
.cta .ar{flex:none;width:48px;height:48px;border-radius:14px;background:rgba(5,21,63,.14);display:grid;place-items:center}
.cta:disabled{opacity:.55}.cta:active{transform:scale(.985)}
.note{margin:10px 0 0;text-align:center;font-size:12px;font-weight:700;color:var(--soft)}
.minirow{display:none}
body.mini .minirow{display:flex;align-items:center;gap:10px;margin-top:-2px;cursor:pointer}
body.mini .full{visibility:hidden}
.minirow b{flex:1;min-width:0;font:800 15px var(--f-disp);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.minirow span{flex:none;padding:8px 14px;border-radius:999px;background:var(--ac);color:var(--on);font-size:13px;font-weight:800}
/* Pix */
#pix{position:fixed;inset:0;z-index:20;display:none;align-items:flex-end;justify-content:center;background:rgba(2,8,23,.55);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}
#pix.on{display:flex;animation:fd .3s}@keyframes fd{from{opacity:0}}
.pixbox{width:100%;max-width:520px;padding:20px 16px calc(18px + var(--safe));border-radius:26px 26px 0 0;background:#071233;box-shadow:inset 0 1px 0 rgba(255,255,255,.08);animation:up .5s var(--ease)}
@keyframes up{from{transform:translateY(100%)}}
.pixbox h3{margin:0 0 4px;font:800 21px var(--f-disp)}.pixbox p{margin:0 0 14px;font-size:13px;font-weight:600;color:var(--soft)}
.qr{display:block;width:180px;height:180px;margin:0 auto 14px;padding:10px;border-radius:18px;background:#fff}
.code{display:flex;gap:8px}.code input{flex:1;min-width:0;height:48px;padding:0 12px;border:0;border-radius:14px;background:rgba(255,255,255,.06);box-shadow:inset 0 0 0 1px var(--line);color:var(--ink);font:600 12px monospace}
.code button{flex:none;height:48px;padding:0 18px;border:0;border-radius:14px;background:var(--ac);color:var(--on);font-weight:800;cursor:pointer}
.wt{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:14px;font-size:12.5px;font-weight:700;color:var(--soft)}
.sp{width:14px;height:14px;border-radius:50%;border:2px solid rgba(255,255,255,.12);border-top-color:var(--ac);animation:rt .8s linear infinite}@keyframes rt{to{transform:rotate(360deg)}}
.teste{margin-top:12px;padding:12px;border-radius:14px;background:rgba(251,191,36,.1);box-shadow:inset 0 0 0 1px rgba(251,191,36,.3);color:#FCD34D;font-size:12px;font-weight:600}
.teste button{display:block;width:100%;margin-top:8px;min-height:42px;border:0;border-radius:12px;background:#FBBF24;color:#05153F;font-weight:800}
.btn2{display:block;width:100%;margin-top:10px;min-height:48px;border:0;border-radius:14px;background:transparent;box-shadow:inset 0 0 0 1px var(--line);font-weight:800;cursor:pointer}
/* aprovado / fim */
#ok{position:fixed;inset:0;z-index:30;display:grid;place-items:center;pointer-events:none;opacity:0;transition:opacity .3s;background:rgba(2,8,23,.66);-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px)}
#ok.on{opacity:1}
#ok .c{text-align:center;transform:scale(.7);transition:transform .6s cubic-bezier(.2,.8,.2,1.4)}#ok.on .c{transform:none}
#ok .ck{width:112px;height:112px;margin:0 auto 16px;border-radius:50%;display:grid;place-items:center;background:radial-gradient(circle at 35% 30%,var(--ach),var(--ac));color:var(--on);box-shadow:0 20px 50px -10px var(--glow)}
#ok b{display:block;font:800 25px/1.1 var(--f-disp)}#ok span{display:block;margin-top:6px;font-weight:700;color:var(--soft)}
.cf{position:fixed;z-index:29;top:-12px;width:8px;height:12px;border-radius:2px;pointer-events:none;animation:fall linear forwards}
@keyframes fall{to{transform:translateY(110vh) rotate(var(--r))}}
.end{position:fixed;inset:0;z-index:15;display:none;place-items:center;padding:24px;background:rgba(2,8,23,.86);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px)}
.end.on{display:grid}
.end .box{max-width:380px;padding:24px;border-radius:24px;background:#071233;box-shadow:inset 0 0 0 1px var(--line);text-align:center}
.end a{display:block;margin-top:16px;padding:16px;border-radius:16px;background:var(--ac);color:var(--on);font-weight:800;text-decoration:none}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}}
</style>
</head>
<body>
<div id="app">
  <div id="stage"><div id="player"></div></div>
  <div class="top">
    <span class="pill live"><i></i>AO VIVO</span>
    <span class="pill" id="viewers-pill" hidden><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg><span class="num" id="viewers">0</span></span>
    <span class="pill who"><?php if ($buyer !== ''): ?><span class="okdot"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></span><?php endif; ?><span><?= $e($buyer !== '' ? 'Compra aprovada · ' . $buyer : $room['title']) ?></span></span>
  </div>
  <button type="button" id="sound" hidden><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6 9H3v6h3l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/></svg>Toque para ouvir</button>

  <div id="feed" aria-live="polite"></div>

  <div id="wait">
    <span class="radar"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="2"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4"/></svg></span>
    <div><b><?= $buyer !== '' ? $e($buyer) . ', fique ligado!' : 'Fique ligado!' ?></b><span>As ofertas da live aparecem aqui na hora. Não feche esta tela.</span></div>
  </div>

  <section id="sheet" aria-live="polite" aria-label="Oferta ao vivo">
    <button type="button" class="grab" id="grab" aria-label="Recolher ou abrir a oferta"></button>
    <div class="minirow" id="minirow"><b id="m-title"></b><span class="num" id="m-clock">00:00</span></div>
    <div class="full">
      <div class="hd"><span class="badge" id="o-badge">Oferta ao vivo</span><span class="clock" id="o-clock-box"><i></i><b id="o-clock">00:00</b></span></div>
      <h2 id="o-title"></h2>
      <p id="o-sub"></p>
      <div class="bar"><i id="o-bar"></i></div>
      <div class="proof" id="o-proof" hidden><span class="dots"><span></span><span></span><span></span></span><span id="o-proof-t"></span></div>
      <div id="o-fixed" class="fixed"><div><p class="lbl" style="margin-top:0">Você recebe</p><div class="big"><b id="o-q"></b><span>números</span></div></div><div class="price"><span>valor único</span><b id="o-p"></b></div></div>
      <div id="o-qty" hidden>
        <p class="lbl">Escolha seus números</p>
        <div class="pk" id="o-pk"></div>
        <div class="qty"><div class="step"><button type="button" id="q-menos" aria-label="Menos números">–</button><output id="q-n" class="num">0</output><button type="button" id="q-mais" aria-label="Mais números">+</button></div><div class="price"><span>total no Pix</span><b id="q-tot">R$ 0</b></div></div>
      </div>
      <button class="cta" id="cta" type="button"><span><span id="cta-t">Comprar no Pix</span><small>Pix na hora · você continua na live</small></span><span class="ar"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></button>
      <p class="note" id="note" hidden></p>
    </div>
  </section>

  <div id="pix" role="dialog" aria-modal="true" aria-labelledby="pix-t">
    <div class="pixbox">
      <h3 id="pix-t">Pague no Pix</h3>
      <p>Copie o código, pague no app do banco e volte: a live continua aqui.</p>
      <img class="qr" id="pix-qr" alt="QR Code do Pix">
      <div class="code"><input id="pix-code" readonly aria-label="Código Pix copia e cola"><button type="button" id="pix-copy">Copiar</button></div>
      <div class="wt"><span class="sp"></span><span id="pix-st">Aguardando o pagamento…</span></div>
      <div class="teste" id="pix-teste" hidden><b>PIX DE TESTE.</b> Não pague este código.<button type="button" id="pix-sim">Simular pagamento aprovado</button><div id="pix-sim-msg" role="status"></div></div>
      <button type="button" class="btn2" id="pix-x">Voltar para a live</button>
    </div>
  </div>

  <div id="ok" role="status"><div class="c"><div class="ck"><svg width="52" height="52" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></div><b id="ok-t">Pagamento aprovado!</b><span>Seus números já estão concorrendo.</span></div></div>
  <div class="end" id="end"><div class="box"><p style="font:800 22px var(--f-disp);margin:0 0 6px" id="end-t">Tudo certo!</p><p style="color:var(--soft);margin:0;font-weight:600" id="end-x">Seus números estão na sua conta da rifa.</p><?php if ($backUrl !== ''): ?><a href="<?= $e($backUrl) ?>" target="_top" rel="noopener">Ver meus números</a><?php endif; ?></div></div>
</div>
<script>window.__LIVE__ = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script>
(function () {
  'use strict';
  var B = window.__LIVE__, $ = function (id) { return document.getElementById(id); };
  var oferta = null, qtd = 0, skew = 0, txAtual = null, txKey = '', poll = null, tick = null, ytFrame = null, videoEl = null, beats = 0, vistos = {};
  var body = document.body;
  function moeda(n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).replace(',00', ''); }
  function int(n) { return Number(n || 0).toLocaleString('pt-BR'); }
  function agora() { return Date.now() / 1000 + skew; }
  // id anônimo do aparelho (só para contar quem está na sala)
  var visitante = '';
  try { visitante = localStorage.getItem('upscale_live_v') || ''; } catch (e) {}
  if (!/^[A-Za-z0-9]{8,32}$/.test(visitante)) {
    visitante = ''; var abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    for (var i = 0; i < 20; i++) visitante += abc[Math.floor(Math.random() * abc.length)];
    try { localStorage.setItem('upscale_live_v', visitante); } catch (e) {}
  }

  /* vídeo */
  (function () {
    var v = B.video || {}, st = $('player');
    if (v.type === 'youtube') {
      var f = document.createElement('iframe');
      f.src = 'https://www.youtube.com/embed/' + v.id + '?autoplay=1&mute=1&playsinline=1&rel=0&modestbranding=1&enablejsapi=1';
      f.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen'; f.title = 'Live'; st.appendChild(f); ytFrame = f;
      $('sound').hidden = false;
    } else if (v.type === 'mp4') {
      var vd = document.createElement('video');
      vd.src = v.url; vd.autoplay = true; vd.muted = true; vd.playsInline = true; vd.setAttribute('playsinline', ''); vd.setAttribute('webkit-playsinline', ''); vd.preload = 'auto';
      st.appendChild(vd); videoEl = vd; vd.play().catch(function () {});
      $('sound').hidden = false;
    } else if (v.type === 'vturb') {
      var el = document.createElement(v.smart ? 'vturb-smartplayer' : 'div'); el.id = 'vid-' + v.player; st.appendChild(el);
      var s = document.createElement('script'); s.async = true; s.src = v.script; document.head.appendChild(s);
    } else if (v.type === 'iframe') {
      var g = document.createElement('iframe'); g.src = v.url; g.allow = 'autoplay; fullscreen; picture-in-picture'; g.title = 'Live'; st.appendChild(g);
    } else {
      var n = document.createElement('div'); n.className = 'novideo'; n.textContent = 'A transmissão começa em instantes…'; st.appendChild(n);
    }
  })();

  /* som: o primeiro toque liga o áudio do vídeo e libera o aviso sonoro das ofertas */
  var ctx = null;
  function liberarSom() {
    try { if (!ctx) { var C = window.AudioContext || window.webkitAudioContext; if (C) ctx = new C(); } if (ctx && ctx.state === 'suspended') ctx.resume(); } catch (e) {}
    if (videoEl) { videoEl.muted = false; videoEl.play().catch(function () {}); }
    if (ytFrame) { try { ytFrame.contentWindow.postMessage(JSON.stringify({ event: 'command', func: 'unMute', args: [] }), '*'); ytFrame.contentWindow.postMessage(JSON.stringify({ event: 'command', func: 'playVideo', args: [] }), '*'); } catch (e) {} }
    $('sound').hidden = true;
  }
  document.addEventListener('pointerdown', liberarSom, { once: true });
  $('sound').addEventListener('click', liberarSom);
  function plim() {
    if (!ctx || ctx.state !== 'running' || document.hidden) return;
    var t = ctx.currentTime;
    [[880, 0], [1318.5, .09]].forEach(function (n) {
      var o = ctx.createOscillator(), g = ctx.createGain();
      o.type = 'sine'; o.frequency.value = n[0]; o.connect(g); g.connect(ctx.destination);
      g.gain.setValueAtTime(0, t + n[1]); g.gain.linearRampToValueAtTime(.16, t + n[1] + .02); g.gain.exponentialRampToValueAtTime(.001, t + n[1] + .45);
      o.start(t + n[1]); o.stop(t + n[1] + .5);
    });
  }

  // Cor da oferta (escolhida no painel): variações e texto legível em cima
  function cor(c) {
    if (!/^#[0-9a-f]{6}$/i.test(c || '')) c = '#9FE870';
    var r = parseInt(c.slice(1, 3), 16), g = parseInt(c.slice(3, 5), 16), b = parseInt(c.slice(5, 7), 16);
    var mix = function (t) { return 'rgb(' + [r, g, b].map(function (x) { return Math.round(x + (255 - x) * t); }).join(',') + ')'; };
    var st = document.documentElement.style;
    st.setProperty('--ac', c); st.setProperty('--ach', mix(.4));
    st.setProperty('--glow', 'rgba(' + r + ',' + g + ',' + b + ',.34)'); st.setProperty('--glows', 'rgba(' + r + ',' + g + ',' + b + ',.14)');
    st.setProperty('--on', (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6 ? '#05153F' : '#FFFFFF');
  }

  var viuAoVivo = false, voltando = false;
  function aplicarEstado(s) {
    if (!s) return;
    skew = (s.server_time || Date.now() / 1000) - Date.now() / 1000;
    // "A live terminou" só para quem assistiu a live no ar; quem chegou com a live fora do ar volta para a rifa.
    if (s.is_live) viuAoVivo = true;
    $('end-t').textContent = viuAoVivo ? 'A live terminou' : 'Tudo certo!';
    $('end-x').textContent = viuAoVivo ? 'Obrigado por assistir! Seus números estão na sua conta da rifa.' : 'Seus números estão na sua conta da rifa.';
    $('end').classList.toggle('on', !s.is_live);
    if (!s.is_live && !viuAoVivo && !voltando) { var vb = document.querySelector('#end a[href]'); if (vb) { voltando = true; setTimeout(function () { try { window.top.location.href = vb.href; } catch (e) { location.href = vb.href; } }, 2500); } }
    if (typeof s.viewers === 'number') { $('viewers-pill').hidden = s.viewers < 2; $('viewers').textContent = int(s.viewers); }
    mostrarFeed(s.feed || []);
    var o = s.offer;
    if (!o || o.ends_at <= agora()) { if (oferta) esconder(); return; }
    if (!oferta || oferta.id !== o.id || oferta.ends_at !== o.ends_at) mostrar(o);
    prova(o.sold || 0);
  }
  function prova(n) {
    $('o-proof').hidden = n < 3;
    $('o-proof-t').textContent = '+' + int(n) + ' pessoas compraram nesta oferta';
  }
  /* feed de compras: mostra só as novas, uma de cada vez, no máximo 3 na tela */
  var fila = [], primeiraVez = true;
  function mostrarFeed(lista) {
    lista.slice().reverse().forEach(function (f) {
      var k = f.name + '|' + f.at + '|' + f.amount;
      if (vistos[k]) return; vistos[k] = 1;
      if (!primeiraVez || agora() - f.at < 120) fila.push(f);
    });
    primeiraVez = false;
  }
  setInterval(function () {
    var f = fila.shift(); if (!f) return;
    var box = $('feed'), el = document.createElement('div'); el.className = 'buy';
    var i = document.createElement('i'); i.textContent = (f.name || 'A').charAt(0);
    var t = document.createElement('span'); var b = document.createElement('b'); b.textContent = f.name;
    t.appendChild(b); t.appendChild(document.createTextNode(' comprou ' + (f.quotas ? int(f.quotas) + ' números' : moeda(f.amount))));
    el.appendChild(i); el.appendChild(t); box.appendChild(el);
    while (box.children.length > 3) box.firstChild.remove();
    setTimeout(function () { el.classList.add('out'); setTimeout(function () { el.remove(); }, 420); }, 5200);
  }, 1300);

  function medirSheet() { document.documentElement.style.setProperty('--sheet-h', $('sheet').offsetHeight + 'px'); }
  function mostrar(o) {
    var nova = !oferta || oferta.id !== o.id;
    oferta = o; cor(o.color);
    $('o-badge').textContent = o.badge; $('o-title').textContent = o.title; $('m-title').textContent = o.title;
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
    $('wait').hidden = true;
    $('cta').disabled = !B.token;
    $('note').hidden = !!B.token; $('note').textContent = B.demo ? 'Prévia do modelo: o comprador vê esta sala depois do Pix.' : 'Para comprar, entre pela página da sua compra na rifa.';
    body.classList.add('has-offer');
    if (nova) { body.classList.remove('mini'); plim(); if (navigator.vibrate) navigator.vibrate([60, 40, 60]); }
    requestAnimationFrame(medirSheet);
    clearInterval(tick); tick = setInterval(relogio, 500); relogio();
  }
  function esconder() {
    oferta = null; clearInterval(tick);
    body.classList.remove('has-offer', 'mini'); $('wait').hidden = false;
  }
  function relogio() {
    if (!oferta) return;
    var falta = Math.max(0, Math.round(oferta.ends_at - agora()));
    var txt = ('0' + Math.floor(falta / 60)).slice(-2) + ':' + ('0' + falta % 60).slice(-2);
    $('o-clock').textContent = txt; $('m-clock').textContent = txt;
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
  $('grab').addEventListener('click', function () { body.classList.toggle('mini'); });
  $('minirow').addEventListener('click', function () { body.classList.remove('mini'); });
  window.addEventListener('resize', function () { if (oferta) medirSheet(); });

  function consultar() {
    var q = '?pulse=1' + (beats++ % 5 === 0 ? '&v=' + visitante : '') + (B.token ? '&token=' + encodeURIComponent(B.token) : '') + (B.preview ? '&preview=' + B.preview : '');
    fetch('/l/' + encodeURIComponent(B.sala) + q, { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d && d.status === 'success') aplicarEstado(d); })
      .catch(function () {});
  }
  aplicarEstado(B.state);
  if (!B.demo) { consultar(); setInterval(function () { if (!document.hidden) consultar(); }, 3000); }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { beats = 0; consultar(); if (txAtual) verificar(); } });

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
        txAtual = d.transaction_id; txKey = d.status_key || '';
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
    fetch('/api/pix-status.php?tx_id=' + tx + '&token=' + encodeURIComponent(B.token) + (txKey ? '&key=' + encodeURIComponent(txKey) : ''))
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