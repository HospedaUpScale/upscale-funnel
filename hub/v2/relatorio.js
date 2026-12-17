/* Relatório do cliente: texto pronto para WhatsApp e PDF com a marca upScale.
   Usa os mesmos números da seção "Ações e páginas" (api/admin/v2/dados.php). */
(function () {
  'use strict';
  var brl = function (n) { return 'R$ ' + (Number(n) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  var int = function (n) { return (Number(n) || 0).toLocaleString('pt-BR'); };
  var pct = function (n) { return (Number(n) || 0).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + '%'; };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var ymd = function (d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
  var br = function (s) { var p = String(s).split('-'); return p[2] + '/' + p[1] + '/' + p[0]; };

  // Relatório de um dia: hoje, ontem ou outro dia escolhido.
  var PERIODS = [['today', 'Hoje'], ['yesterday', 'Ontem'], ['day', 'Outro dia']];

  function query(sel, day) {
    if (sel === 'yesterday') { var y = new Date(); y.setDate(y.getDate() - 1); return '&period=custom&from=' + ymd(y) + '&to=' + ymd(y); }
    if (sel === 'day') return '&period=custom&from=' + day + '&to=' + day;
    return '&period=today';
  }

  function periodText(d, sel) {
    var now = new Date();
    var hora = now.getHours() + 'h' + (now.getMinutes() ? String(now.getMinutes()).padStart(2, '0') : '');
    if (sel === 'today') return 'hoje, ' + br(d.from) + ' (até ' + hora + ')';
    var w = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'][new Date(d.from + 'T12:00:00').getDay()];
    if (d.from === d.to) return w + ', ' + br(d.from);
    return br(d.from) + ' a ' + br(d.to);
  }

  function pagesOf(c) { return (c.pages || []).filter(function (p) { return p.published || p.sales > 0; }); }

  function text(name, d, sel, opt) {
    var out = ['📊 *Relatório upScale — ' + name + '*', '_' + periodText(d, sel) + '_'];
    (d.campaigns || []).forEach(function (c) {
      var t = c.totals || {}, r = c.raffle || {};
      out.push('', '*' + c.title + '*');
      if (r.purchases) out.push('🎟️ Rifa: ' + int(r.purchases) + ' compras · ' + brl(r.revenue));
      out.push('💰 *Ofertas upScale: ' + brl(t.revenue) + '* em ' + int(t.sales) + (t.sales === 1 ? ' venda' : ' vendas'));
      if (r.revenue > 0) {
        out.push('📈 +' + pct(t.uplift) + ' em cima do faturamento da ação');
        out.push('🧾 ' + pct(t.share_of_total) + ' do faturamento total (' + brl(t.total_revenue) + ')');
      }
      if (opt.agency && t.agency) out.push('🤝 Comissão upScale (estimada): ' + brl(t.agency));
      var ps = pagesOf(c);
      if (ps.length) {
        out.push('', '*Por página*');
        ps.forEach(function (p) {
          out.push('• ' + p.title + ' (' + brl(p.price) + '): ' + (p.sales ? int(p.sales) + (p.sales === 1 ? ' venda' : ' vendas') + ' · ' + brl(p.revenue) + ' · ' + pct(p.conversion) : 'ainda sem venda'));
        });
      }
      if (t.reached_first) out.push('', '👉 ' + pct(t.reached_first_rate) + ' dos compradores viram a oferta e ' + pct(t.buyer_conversion) + ' compraram.');
    });
    if (!(d.campaigns || []).length) out.push('', 'Sem ação com vendas no período.');
    return out.join('\n');
  }

  function pdfHtml(name, d, sel, opt) {
    var blocks = (d.campaigns || []).map(function (c) {
      var t = c.totals || {}, r = c.raffle || {};
      var kpi = [
        ['Ofertas upScale', brl(t.revenue), int(t.sales) + ' vendas'],
        r.revenue > 0 ? ['Aumento no faturamento', '+' + pct(t.uplift), 'em cima da ação'] : null,
        r.revenue > 0 ? ['Participação', pct(t.share_of_total), 'de ' + brl(t.total_revenue)] : null,
        t.reached_first ? ['Compradores que compraram', pct(t.buyer_conversion), pct(t.reached_first_rate) + ' viram a oferta'] : null,
      ].filter(Boolean);
      return '<section><h2>' + esc(c.title) + '</h2>' +
        (r.purchases ? '<p class="sub">Rifa: ' + int(r.purchases) + ' compras · ' + brl(r.revenue) + '</p>' : '') +
        '<div class="kpis">' + kpi.map(function (k) { return '<div><small>' + k[0] + '</small><b>' + k[1] + '</b><span>' + k[2] + '</span></div>'; }).join('') + '</div>' +
        (opt.agency && t.agency ? '<p class="sub">Comissão upScale estimada no período: <b>' + brl(t.agency) + '</b></p>' : '') +
        '<table><thead><tr><th>Página</th><th class="r">Preço</th><th class="r">Visitas</th><th class="r">Vendas</th><th class="r">Faturamento</th><th class="r">Conversão</th></tr></thead><tbody>' +
        pagesOf(c).map(function (p) {
          return '<tr><td>' + esc(p.title) + '<small>' + esc(p.label || '') + '</small></td><td class="r">' + brl(p.price) + '</td><td class="r">' + int(p.views) + '</td><td class="r">' + int(p.sales) + '</td><td class="r"><b>' + brl(p.revenue) + '</b></td><td class="r">' + pct(p.conversion) + '</td></tr>';
        }).join('') + '</tbody></table></section>';
    }).join('') || '<p>Sem ação com vendas no período.</p>';
    return '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Relatório upScale · ' + esc(name) + '</title>' +
      '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700&family=Urbanist:wght@800&display=swap">' +
      '<style>@page{size:A4;margin:16mm}*{box-sizing:border-box}html{-webkit-print-color-adjust:exact;print-color-adjust:exact}body{margin:0;font:10.5pt/1.5 "Plus Jakarta Sans",sans-serif;color:#0A1633}' +
      'header{background:#030B26;color:#fff;border-radius:12px;padding:22px 26px;display:flex;justify-content:space-between;align-items:flex-end;margin-bottom:18px}' +
      'header img{height:26px;display:block;margin-bottom:14px}header h1{font:800 22pt/1.1 Urbanist,sans-serif;margin:0}header p{margin:4px 0 0;color:#B7C3E3}header .when{text-align:right;color:#9FE870;font-weight:700;font-size:10pt}' +
      'h2{font:800 15pt Urbanist,sans-serif;margin:18px 0 2px}.sub{color:#3B4868;margin:2px 0 10px}' +
      '.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:10px 0 14px}.kpis div{border:1px solid #E2E7F1;border-radius:10px;padding:10px 12px}.kpis div:first-child{background:#0229C4;border-color:#0229C4;color:#fff}' +
      '.kpis small{display:block;font-size:8pt;text-transform:uppercase;letter-spacing:.05em;opacity:.75}.kpis b{display:block;font-size:15pt;margin:2px 0}.kpis span{font-size:8.5pt;opacity:.8}' +
      'table{width:100%;border-collapse:collapse;font-size:9.5pt}th{text-align:left;font-size:7.5pt;text-transform:uppercase;letter-spacing:.05em;color:#6B7796;border-bottom:1.5px solid #0A1633;padding:6px}td{padding:7px 6px;border-bottom:1px solid #E2E7F1}td small{display:block;color:#6B7796;font-size:8pt}.r{text-align:right}' +
      'footer{margin-top:22px;color:#6B7796;font-size:8pt;border-top:1px solid #E2E7F1;padding-top:8px}section{break-inside:avoid}</style></head><body>' +
      '<header><div><img src="' + location.origin + '/hub/v2/img/logo-upscale-white.svg" alt="upScale"><h1>' + esc(name) + '</h1><p>Relatório das páginas de oferta</p></div><div class="when">' + esc(periodText(d, sel)) + '</div></header>' +
      blocks + '<footer>upScale · gerado em ' + new Date().toLocaleString('pt-BR') + '</footer>' +
      '<script>document.fonts.ready.then(function(){setTimeout(function(){window.print()},300)})<\/script></body></html>';
  }

  window.upReport = function (wsId, name) {
    var sel = 'today', data = null;
    var y = new Date(); y.setDate(y.getDate() - 1);
    var m = v2.modal({
      title: 'Relatório · ' + name, ok: 'Copiar para WhatsApp',
      body: '<div style="display:grid;gap:12px">' +
        '<div class="seg" id="rp-per" style="display:flex;flex-wrap:wrap;gap:6px">' + PERIODS.map(function (p) { return '<button type="button" class="btn sm' + (p[0] === sel ? ' pri' : '') + '" data-p="' + p[0] + '">' + p[1] + '</button>'; }).join('') + '</div>' +
        '<label class="field" id="rp-dates" style="display:none">Dia<input type="date" id="rp-day" value="' + ymd(y) + '" max="' + ymd(new Date()) + '"></label>' +
        '<label style="display:flex;gap:8px;align-items:center;font-size:13px"><input type="checkbox" id="rp-ag"> Mostrar a comissão da upScale</label>' +
        '<pre id="rp-txt" style="margin:0;white-space:pre-wrap;font:13px/1.55 var(--mono,ui-monospace,monospace);background:var(--surf-2);border-radius:10px;padding:12px 14px;max-height:46vh;overflow:auto">Carregando…</pre>' +
        '<div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn" id="rp-wa" target="_blank" rel="noopener">Abrir no WhatsApp</a><button class="btn" type="button" id="rp-pdf">Baixar PDF</button></div></div>',
      onOk: function () {
        if (!data) return false;
        try { navigator.clipboard.writeText(cur()); v2.toast('Relatório copiado. Cole no WhatsApp.'); } catch (e) { v2.toast('Selecione e copie o texto.'); }
        return false;
      }
    });
    var el = m.el;
    var opt = function () { return { agency: el.querySelector('#rp-ag').checked }; };
    var cur = function () { return text(name, data, sel, opt()); };
    function paint() {
      el.querySelector('#rp-txt').textContent = cur();
      el.querySelector('#rp-wa').href = 'https://wa.me/?text=' + encodeURIComponent(cur());
    }
    async function load() {
      data = null; el.querySelector('#rp-txt').textContent = 'Carregando…';
      try {
        data = await v2.api('/api/admin/v2/dados.php?ws=' + wsId + query(sel, el.querySelector('#rp-day').value));
        paint();
      } catch (e) { el.querySelector('#rp-txt').textContent = e.message; }
    }
    el.querySelectorAll('[data-p]').forEach(function (b) {
      b.onclick = function () {
        sel = b.dataset.p;
        el.querySelectorAll('[data-p]').forEach(function (x) { x.classList.toggle('pri', x === b); });
        el.querySelector('#rp-dates').style.display = sel === 'day' ? '' : 'none';
        load();
      };
    });
    el.querySelector('#rp-day').onchange = function () { if (sel === 'day') load(); };
    el.querySelector('#rp-ag').onchange = function () { if (data) paint(); };
    el.querySelector('#rp-pdf').onclick = function () {
      if (!data) return;
      var w = window.open('', '_blank');
      if (!w) return v2.toast('Libere pop-ups para baixar o PDF.');
      w.document.open(); w.document.write(pdfHtml(name, data, sel, opt())); w.document.close();
    };
    load();
  };
})();
