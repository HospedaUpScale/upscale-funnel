<?php
/**
 * Relatório do cliente + fatura + Pix (/r/{token}). Página pública, sem login, noindex.
 * O token (longo e aleatório, um por fatura) é a única chave: sem ele, 404.
 * /r/{token}?status=1 devolve só {paid, paid_at} em JSON (a página consulta enquanto espera o Pix).
 */
require_once __DIR__ . '/src/autoload.php';
$config = require __DIR__ . '/config/config.php';

use App\Billing\InvoiceReport;
use App\Database\Connection;

ini_set('display_errors', '0');

$token = (string)($_GET['report_token'] ?? '');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/r/([A-Za-z0-9_-]+)/?$#', $path, $m)) $token = $m[1];

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, private');

$notFound = function (): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>Link indisponível · upScale</title><link rel="stylesheet" href="/hub/v2/app.css"></head><body data-layout="bare">'
        . '<main class="v2-main" style="max-width:480px;margin:0 auto;min-height:100vh;justify-content:center"><div class="card empty"><b>Este link não está disponível</b>Peça um link novo ao seu gestor na upScale.</div></main></body></html>';
    exit;
};

try {
    $pdo = Connection::make();
    $invoice = InvoiceReport::invoiceByToken($pdo, $token);
} catch (\Throwable $e) {
    error_log('[report] ' . $e->getMessage());
    $invoice = null;
}
if (!$invoice) $notFound();

if (($_GET['status'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['paid' => $invoice['status'] === 'paid', 'paid_at' => $invoice['status'] === 'paid' ? InvoiceReport::localDm($invoice['paid_at'] ?? null) : null]);
    exit;
}

try {
    $v = InvoiceReport::view($pdo, $invoice, $config);
    InvoiceReport::recordView($pdo, (int)$invoice['id'], (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
} catch (\Throwable $e) {
    error_log('[report] fatura #' . $invoice['id'] . ': ' . $e->getMessage());
    $notFound();
}

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$brl = fn(float $x, int $d = 2) => 'R$ ' . number_format($x, $d, ',', '.');
$int = fn($x) => number_format((float)$x, 0, ',', '.');
$pct = fn($x) => InvoiceReport::num((float)$x) . '%';
$dm = function (string $d): string { $p = explode('-', $d); return $p[2] . '/' . $p[1]; };
$weekday = function (string $d, bool $short = false): string {
    $n = (int)(new DateTimeImmutable($d))->format('w');
    $full = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
    return $short ? mb_strtoupper(mb_substr($full[$n], 0, 1)) : $full[$n];
};

$inv = $v['invoice'];
$r = $v['report'];
$paid = $inv['status'] === 'paid';
$cycle = $inv['cycle'];
$single = $inv['period_start'] === $inv['period_end'];
$kinds = ['daily' => ['diário', 'no dia'], 'weekly' => ['semanal', 'na semana'], 'biweekly' => ['quinzenal', 'na quinzena'], 'monthly' => ['mensal', 'no mês'], 'end_of_action' => ['da ação', 'na ação']];
[$kind, $soldWhen] = $single ? $kinds['daily'] : ($kinds[$cycle] ?? ['do período', 'no período']);
$soldLabel = 'Você vendeu ' . $soldWhen;
$periodTxt = InvoiceReport::periodLabel($inv['period_start'], $inv['period_end']);
$revenue = (float)($r['revenue'] ?? 0);
$delta = $r['delta_pct'] ?? null;
$daily = is_array($r['daily'] ?? null) ? $r['daily'] : [];
$maxDay = max(array_merge([0.01], array_map(fn($d) => (float)$d['amount'], $daily)));
$best = $r['best_day'] ?? null;
$booster = $r['booster_rate'] ?? null;
$boosterAvg = $r['booster_avg'] ?? null;
$pix = $r['pix'] ?? ['generated' => 0, 'paid' => 0, 'rate' => null];
$byRole = $r['by_role'] ?? [];
$vip = $r['vip_joins'] ?? null;
$manager = $v['manager_whatsapp'];
$paidDm = $paid ? InvoiceReport::localDm($inv['paid_at']) : '';
$title = 'Fatura ' . $inv['number'] . ' · ' . $v['client']['name'];
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="referrer" content="no-referrer">
<title><?= $e($title) ?> · upScale</title>
<link rel="icon" href="/hub/upscale-blue-192.png">
<link rel="stylesheet" href="/hub/v2/app.css">
<style>
  body { background: var(--bg); -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .rp { max-width: 560px; margin: 0 auto; padding: 20px 16px 40px; display: flex; flex-direction: column; gap: 14px; }
  .rp-top { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 4px 2px 6px; }
  .rp-top img { height: 24px; display: block; }
  .rp-top .nr { font-size: 12px; font-weight: 600; color: var(--ink-3); text-align: right; }
  .rp-top .nr b { display: block; font-family: var(--f-num); font-size: 14px; color: var(--ink); letter-spacing: -.01em; }
  .rp-head h1 { margin: 0; font-family: var(--f-display); font-size: 24px; font-weight: 700; letter-spacing: -0.02em; line-height: 1.15; }
  .rp-head p { margin: 4px 0 0; font-size: 13px; color: var(--ink-3); }
  .hero { background: var(--side); color: #fff; border-radius: 20px; padding: 20px 20px 16px; box-shadow: 0 18px 40px -24px rgba(5,21,63,.6); }
  .hero .lbl { font-size: 13px; color: var(--side-text); font-weight: 500; }
  .hero .big { font-family: var(--f-num); font-size: 40px; font-weight: 600; letter-spacing: -0.03em; line-height: 1.05; margin-top: 6px; font-variant-numeric: tabular-nums; }
  .hero .vs { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 10px; font-size: 12.5px; color: var(--side-text); }
  .chg { display: inline-flex; align-items: center; height: 24px; padding: 0 9px; border-radius: 999px; font-weight: 700; font-size: 12px; background: var(--accent); color: var(--ink); }
  .chg.down { background: rgba(255,255,255,.14); color: #fff; }
  .spark { display: flex; align-items: flex-end; gap: 6px; height: 74px; margin-top: 18px; }
  .spark div { flex: 1; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; height: 100%; gap: 6px; }
  .spark i { display: block; width: 100%; max-width: 34px; min-height: 3px; border-radius: 6px 6px 3px 3px; background: var(--side-act); }
  .spark i.on { background: var(--accent); }
  .spark span { font-size: 10.5px; color: var(--side-muted); font-weight: 600; }
  .grid4 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  .tile { background: var(--surf); border: 1px solid var(--line); border-radius: var(--r-card); box-shadow: var(--shadow); padding: 14px 14px 13px; min-width: 0; }
  .tile .lbl { font-size: 12px; color: var(--ink-3); font-weight: 500; }
  .tile .val { font-family: var(--f-num); font-size: 24px; font-weight: 600; letter-spacing: -0.02em; margin-top: 6px; line-height: 1.1; font-variant-numeric: tabular-nums; }
  .tile .sub { font-size: 12px; color: var(--ink-3); margin-top: 6px; }
  .sec { background: var(--surf); border: 1px solid var(--line); border-radius: var(--r-card); box-shadow: var(--shadow); }
  .sec h2 { margin: 0; padding: 16px 18px 6px; font-size: 15px; font-weight: 600; }
  .hl { display: flex; gap: 12px; align-items: center; padding: 11px 18px; border-top: 1px solid var(--line-2); }
  .hl:first-of-type { border-top: 0; }
  .hl .dot { width: 34px; height: 34px; flex: none; border-radius: 50%; display: grid; place-items: center; background: var(--brand-soft); color: var(--brand-text); }
  .hl .dot svg { width: 17px; height: 17px; }
  .hl .t { font-size: 13.5px; font-weight: 600; }
  .hl .d { font-size: 12.5px; color: var(--ink-3); margin-top: 1px; }
  .hl .amt { margin-left: auto; font-family: var(--f-num); font-weight: 600; font-size: 15px; white-space: nowrap; }
  .lines { padding: 4px 18px 0; }
  .line { display: flex; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--line-2); font-size: 13.5px; }
  .line .d { font-size: 12px; color: var(--ink-3); margin-top: 2px; }
  .line .a { margin-left: auto; font-family: var(--f-num); font-weight: 600; white-space: nowrap; }
  .total { display: flex; align-items: flex-end; gap: 12px; padding: 14px 18px 18px; }
  .total .lbl { font-size: 12.5px; color: var(--ink-3); }
  .total .lbl b { display: block; font-size: 14px; color: var(--ink); margin-bottom: 2px; }
  .total .v { margin-left: auto; font-family: var(--f-num); font-size: 26px; font-weight: 600; letter-spacing: -0.02em; }
  .pay { padding: 6px 18px 18px; display: flex; flex-direction: column; align-items: center; gap: 12px; }
  .qr { width: 232px; max-width: 100%; aspect-ratio: 1; padding: 6px; border-radius: 14px; border: 1px solid var(--line); background: #fff; }
  .qr svg { width: 100%; height: 100%; display: block; }
  .code { width: 100%; font-family: var(--f-num); font-size: 11.5px; line-height: 1.45; color: var(--ink-2); background: var(--surf-2); border: 1px solid var(--line); border-radius: var(--r-in); padding: 10px 12px; word-break: break-all; max-height: 76px; overflow: auto; user-select: all; }
  .pay .btn { width: 100%; height: 46px; font-size: 15px; }
  .pay .hint { font-size: 12px; color: var(--ink-3); text-align: center; }
  .paid { display: flex; align-items: center; gap: 12px; margin: 0 18px; padding: 14px 16px; border-radius: 14px; background: var(--pos-soft); color: var(--pos); font-weight: 600; }
  .paid .ck { width: 34px; height: 34px; border-radius: 50%; flex: none; display: grid; place-items: center; background: var(--accent); color: var(--ink); }
  .paid .ck svg { width: 18px; height: 18px; }
  .paid b { display: block; font-size: 16px; color: var(--ink); }
  .receipt { margin: 12px 18px 18px; border: 1px dashed var(--line); border-radius: 12px; padding: 4px 14px; }
  .receipt div { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; font-size: 13px; border-bottom: 1px solid var(--line-2); }
  .receipt div:last-child { border-bottom: 0; }
  .receipt span { color: var(--ink-3); }
  .receipt b { font-family: var(--f-num); font-weight: 600; text-align: right; word-break: break-all; }
  .acts { display: flex; flex-direction: column; gap: 10px; }
  .acts .btn { height: 44px; }
  .foot { text-align: center; font-size: 11.5px; color: var(--ink-3); padding-top: 4px; }
  .over { margin: 0 18px 4px; }
  @media (min-width: 520px) { .hero .big { font-size: 46px; } .rp { padding-top: 28px; } }
  @media print {
    @page { size: A4; margin: 12mm; }
    body { background: #fff; }
    .rp { max-width: none; padding: 0; gap: 10px; }
    .noprint, .pay .btn, .pay .hint, .acts { display: none !important; }
    .sec, .tile, .hero { box-shadow: none; break-inside: avoid; }
    .code { max-height: none; overflow: visible; }
  }
</style>
</head>
<body data-layout="bare" data-page="relatorio">
<main class="rp" id="page">
  <header class="rp-top">
    <img src="/hub/v2/img/logo-upscale.svg" alt="upScale">
    <div class="nr">Fatura<b>nº <?= $e($inv['number']) ?></b></div>
  </header>

  <div class="rp-head">
    <p style="margin:0 0 4px">Relatório <?= $e($kind) ?> · <?= $e($periodTxt) ?></p>
    <h1><?= $e($v['client']['name']) ?></h1>
  </div>

  <section class="hero" aria-label="Vendas do período">
    <div class="lbl"><?= $e($soldLabel) ?> com as páginas upScale</div>
    <div class="big"><?= $e($brl($revenue)) ?></div>
    <div class="vs">
      <?php if ($delta !== null): ?>
        <span class="chg<?= $delta < 0 ? ' down' : '' ?>"><?= $delta >= 0 ? '↑ +' : '↓ −' ?><?= $e($pct(abs($delta))) ?></span>
        <span>vs <?= $e(InvoiceReport::periodLabel($r['previous_period']['from'], $r['previous_period']['to'])) ?> (<?= $e($brl((float)$r['previous_revenue'])) ?>)</span>
      <?php elseif (($r['previous_revenue'] ?? 0) <= 0): ?>
        <span>Primeiro período com vendas nas páginas</span>
      <?php endif; ?>
    </div>
    <?php if (count($daily) > 1 && count($daily) <= 31): ?>
    <div class="spark" role="img" aria-label="Vendas por dia">
      <?php foreach ($daily as $d): $h = max(4, round((float)$d['amount'] / $maxDay * 100)); ?>
        <div title="<?= $e($dm($d['day']) . ': ' . $brl((float)$d['amount'])) ?>"><i class="<?= $best && $best['day'] === $d['day'] ? 'on' : '' ?>" style="height:<?= $h ?>%"></i><span><?= $e(count($daily) <= 8 ? $weekday($d['day'], true) : substr($d['day'], 8, 2)) ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>

  <section class="grid4" aria-label="Números do período">
    <div class="tile"><div class="lbl">Vendas</div><div class="val"><?= $e($int($r['sales_count'] ?? 0)) ?></div><div class="sub">nas páginas upScale</div></div>
    <div class="tile"><div class="lbl">Pix pago</div><div class="val"><?= $pix['rate'] !== null ? $e($pct($pix['rate'])) : '—' ?></div><div class="sub"><?= $pix['generated'] ? $e($int($pix['paid']) . ' de ' . $int($pix['generated']) . ' Pix gerados') : 'sem Pix gerado' ?></div></div>
    <div class="tile"><div class="lbl">Aceite do Booster</div><div class="val"><?= $booster !== null ? $e($pct($booster)) : '—' ?></div><div class="sub"><?= $boosterAvg !== null ? 'média da carteira ' . $e($pct($boosterAvg)) : 'dos compradores da rifa' ?></div></div>
    <div class="tile"><div class="lbl">Ticket médio</div><div class="val"><?= $e($brl((float)($r['ticket'] ?? 0))) ?></div><div class="sub">por venda nas páginas</div></div>
  </section>

  <?php
  $highlights = [];
  if ($best) $highlights[] = ['icon' => '<path d="M4 20h16M7 16V10M12 16V5M17 16v-4"/>', 't' => 'Melhor dia: ' . $weekday($best['day']) . ', ' . $dm($best['day']), 'd' => $int($best['count']) . ' venda' . ($best['count'] == 1 ? '' : 's'), 'amt' => $brl((float)$best['amount'])];
  if (($byRole['upsell'] ?? 0) > 0) $highlights[] = ['icon' => '<path d="M12 19V5M5 12l7-7 7 7"/>', 't' => 'O upsell rendeu', 'd' => $int($r['by_role_count']['upsell'] ?? 0) . ' Booster' . (($r['by_role_count']['upsell'] ?? 0) == 1 ? '' : 's') . ' vendido' . (($r['by_role_count']['upsell'] ?? 0) == 1 ? '' : 's'), 'amt' => $brl((float)$byRole['upsell'])];
  if (($byRole['downsell'] ?? 0) > 0) $highlights[] = ['icon' => '<path d="M12 5v14M5 12l7 7 7-7"/>', 't' => 'O downsell somou', 'd' => 'para quem recusou a primeira oferta', 'amt' => $brl((float)$byRole['downsell'])];
  if (($byRole['live'] ?? 0) > 0) $highlights[] = ['icon' => '<circle cx="12" cy="12" r="2.5"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4"/>', 't' => 'Vendas na live', 'd' => 'ofertas lançadas ao vivo', 'amt' => $brl((float)$byRole['live'])];
  if ($vip) $highlights[] = ['icon' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.4 3.4-5.5 6.5-5.5s5.7 2.1 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.8c1.8.8 3 2.6 3.5 5.2"/>', 't' => 'Entraram no Grupo VIP', 'd' => 'compradores que seguiram até o grupo', 'amt' => $int($vip)];
  ?>
  <?php if ($highlights): ?>
  <section class="sec" aria-label="Destaques">
    <h2>Destaques</h2>
    <?php foreach ($highlights as $h): ?>
      <div class="hl"><span class="dot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $h['icon'] ?></svg></span>
        <div><div class="t"><?= $e($h['t']) ?></div><div class="d"><?= $e($h['d']) ?></div></div><div class="amt"><?= $e($h['amt']) ?></div></div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <section class="sec" aria-label="Sua fatura">
    <h2>Sua fatura</h2>
    <div class="lines">
      <?php foreach ($v['lines'] as $l): ?>
        <div class="line"><div><?= $e($l['label']) ?><?php if (!empty($l['detail'])): ?><div class="d"><?= $e($l['detail']) ?></div><?php endif; ?></div><div class="a"><?= $e($brl((float)$l['amount'])) ?></div></div>
      <?php endforeach; ?>
    </div>
    <div class="total">
      <div class="lbl"><b>Total</b><?php if ($paid): ?>Paga em <?= $e($paidDm) ?><?php elseif (!empty($inv['due_date'])): ?>Vence em <?= $e(InvoiceReport::dmy($inv['due_date'])) ?><?php endif; ?></div>
      <div class="v"><?= $e($brl((float)$inv['amount'])) ?></div>
    </div>
    <?php if (!$paid && $inv['overdue']): ?><div class="banner att over">Esta fatura venceu em <?= $e(InvoiceReport::dmy((string)$inv['due_date'])) ?>. Pague pelo Pix abaixo para manter tudo em dia.</div><div style="height:14px"></div><?php endif; ?>
  </section>

  <section class="sec" id="pagar" aria-label="<?= $paid ? 'Pagamento' : 'Pague com Pix' ?>">
    <?php if ($paid): ?>
      <h2>Pagamento</h2>
      <div class="paid"><span class="ck"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg></span><div><b>Paga em <?= $e($paidDm) ?></b>Obrigado! Recebemos o seu pagamento.</div></div>
      <div class="receipt" aria-label="Recibo">
        <div><span>Recibo da fatura</span><b>nº <?= $e($inv['number']) ?></b></div>
        <div><span>Cliente</span><b><?= $e($v['client']['name']) ?></b></div>
        <div><span>Período</span><b><?= $e($periodTxt) ?></b></div>
        <div><span>Valor pago</span><b><?= $e($brl((float)$inv['amount'])) ?></b></div>
        <div><span>Data do pagamento</span><b><?= $e($paidDm) ?></b></div>
        <div><span>Forma</span><b>Pix</b></div>
      </div>
    <?php elseif ($v['pix']): ?>
      <h2>Pague com Pix</h2>
      <div class="pay">
        <div class="qr"><?= $v['pix']['qr_svg'] /* SVG gerado no servidor a partir do código Pix */ ?></div>
        <div class="code" id="pixcode" aria-label="Código Pix copia e cola"><?= $e($v['pix']['copy_paste']) ?></div>
        <button class="btn pri" type="button" id="copy">Copiar código Pix</button>
        <div class="hint">Abra o app do seu banco, escolha Pix copia e cola e cole o código.<?= $v['pix']['dynamic'] ? ' A baixa é automática.' : '' ?></div>
      </div>
    <?php else: ?>
      <h2>Pague com Pix</h2>
      <div class="empty" style="padding:18px 18px 22px"><b>O Pix desta fatura ainda não está pronto</b>Fale com seu gestor para receber o código.</div>
    <?php endif; ?>
  </section>

  <div class="acts noprint">
    <?php if ($manager !== ''): ?>
      <a class="btn" href="<?= $e('https://wa.me/' . (strlen($manager) <= 11 ? '55' : '') . $manager . '?text=' . rawurlencode('Olá! Tenho uma dúvida sobre a fatura nº ' . $inv['number'] . '.')) ?>" target="_blank" rel="noopener noreferrer">Falar com seu gestor</a>
    <?php endif; ?>
    <button class="btn" type="button" onclick="window.print()"><?= $paid ? 'Baixar recibo' : 'Baixar relatório' ?></button>
  </div>

  <div class="foot">upScale · páginas de oferta pós-compra</div>
</main>
<script>
(function () {
  var b = document.getElementById('copy');
  if (b) b.addEventListener('click', function () {
    var code = document.getElementById('pixcode').textContent.trim();
    var done = function () { b.textContent = 'Código copiado'; setTimeout(function () { b.textContent = 'Copiar código Pix'; }, 2500); };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(code).then(done, fallback); else fallback();
    function fallback() {
      var t = document.createElement('textarea'); t.value = code; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (e) {} t.remove();
    }
  });
  <?php if (!$paid && $v['pix']): ?>
  // Enquanto a página está aberta, confere a baixa (para o Pix com baixa automática virar "Paga").
  var tries = 0, timer = setInterval(function () {
    if (++tries > 90 || document.hidden) { if (tries > 90) clearInterval(timer); return; }
    fetch(location.pathname + '?status=1', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.paid) { clearInterval(timer); location.reload(); }
    }).catch(function () {});
  }, 10000);
  <?php endif; ?>
})();
</script>
</body>
</html>
