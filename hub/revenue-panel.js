/* ══════════════════════════════════════════════════════════════════
   FATURAMENTO DO CLIENTE (Visão geral do workspace)
   Por dia: rifa + cada página + páginas juntas + % das páginas no dia.
   API: api/admin/revenue.php · Relatório: hub/relatorio.html
   ══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  var U = window.fxUtil;
  if (!U) return;
  var $ = U.$, esc = U.esc, brl = U.brl;
  var st = { per: '7d', from: U.menosDias(U.hoje(), 6), to: U.hoje(), teste: false, pedido: 0 };

  function wsAtual() { return Number(window.currentWsId || 0); }
  function wsAdmin() {
    var l = window.allWorkspacesList || [];
    for (var i = 0; i < l.length; i++) if (l[i].type === 'super_admin') return l[i].id;
    return -1;
  }

  window.carregarFaturamentoCliente = function () {
    var root = $('rev-root');
    if (!root) return;
    var ws = wsAtual();
    if (!ws || ws === wsAdmin()) {
      root.innerHTML = window.currentRole === 'super_admin'
        ? '<div class="uf-card" style="margin-bottom:24px"><div class="uf-head" style="margin:0;align-items:center"><div><h3>Faturamento por cliente</h3><p class="uf-sub">Escolha um cliente no seletor de workspace para ver o faturamento dele, ou abra o Comando para ver todos juntos.</p></div><button class="uf-btn pri" onclick="navigate(\'super\')">Abrir Comando</button></div></div>'
        : '';
      return;
    }
    var pedido = ++st.pedido;
    if (!root.dataset.ok) root.innerHTML = '<div class="uf-card" style="margin-bottom:24px"><div class="uf-empty">Carregando faturamento…</div></div>';
    var q = '?workspace_id=' + ws + '&from=' + st.from + '&to=' + st.to + (st.teste ? '&include_test=1' : '');
    window.apiFetch('../api/admin/revenue.php' + q).then(function (d) {
      if (pedido !== st.pedido) return;
      if (d.status !== 'success') { root.innerHTML = '<div class="uf-card" style="margin-bottom:24px"><div class="uf-empty">' + esc(d.message || 'Não foi possível carregar o faturamento.') + '</div></div>'; return; }
      root.dataset.ok = '1';
      render(d);
    }).catch(function () {});
  };

  function render(d) {
    var t = d.totals, pages = d.pages;
    var extra = '<label class="uf-check"><input type="checkbox" data-rteste' + (st.teste ? ' checked' : '') + '> Incluir Pix de teste</label>' +
      '<button class="uf-btn" data-relatorio style="margin-left:auto">📄 Relatório para o cliente</button>';

    var kpi = function (rotulo, valor, foot) {
      return '<div class="uf-card uf-kpi"><div class="uf-label">' + rotulo + '</div><div class="uf-value uf-num">' + valor + '</div><div class="uf-foot">' + (foot || '') + '</div></div>';
    };
    var kpis = '<div class="uf-kpis k4">' +
      kpi('Faturamento total', brl(t.total), U.trend(t.trend_total) + '<span>rifa + páginas</span>') +
      kpi('<i class="uf-dot" style="background:var(--uf-raffle)"></i>Vendas da rifa', brl(t.raffle), '<span>' + t.raffle_count + ' compras</span>') +
      kpi('<i class="uf-dot" style="background:var(--uf-pages)"></i>Vendas das páginas', brl(t.upsell), U.trend(t.trend_upsell) + '<span>' + U.pct(t.upsell_share) + ' do faturamento</span>') +
      kpi('Compradores que levaram oferta', U.pct(t.buyers_converted_pct), '<span>' + t.upsell_count + ' vendas · ticket ' + brl(t.ticket) + '</span>') +
      '</div>';

    var cards = pages.length ? '<div class="uf-pages">' +
      '<div class="uf-page" style="border-color:color-mix(in srgb,var(--uf-pages) 50%,transparent)"><div class="t"><strong>Todas as páginas juntas</strong></div><div class="v uf-num">' + brl(t.upsell) + '</div>' +
      '<div class="s">' + t.upsell_count + ' vendas · <b>' + U.pct(t.upsell_share) + '</b> do faturamento total</div></div>' +
      pages.map(function (p) {
        return '<div class="uf-page"><div class="t"><strong title="' + esc(p.title) + '">' + esc(p.title) + '</strong><span class="uf-role">' + U.papel(p.role) + '</span></div>' +
          '<div class="v uf-num">' + brl(p.revenue) + '</div><div class="s">' + p.sales + ' vendas · ticket ' + brl(p.ticket) + '</div>' +
          '<div class="s" style="margin-top:6px"><span class="uf-share"><i><b style="width:' + p.share_of_pages + '%"></b></i>' + U.pct(p.share_of_pages) + ' das páginas · ' + U.pct(p.share_of_total) + ' do total</span></div></div>';
      }).join('') + '</div>' : '<div class="uf-empty">Nenhuma venda das páginas neste período.</div>';

    var cols = pages.map(function (p) { return '<th class="r" title="' + esc(p.title) + '">' + esc(p.title.length > 18 ? p.title.slice(0, 17) + '…' : p.title) + '</th>'; }).join('');
    var linhas = d.daily.slice().reverse().map(function (dia) {
      return '<tr><td><b>' + U.data(dia.day) + '</b></td><td class="r">' + brl(dia.raffle) + '</td>' +
        pages.map(function (p) { var v = dia.pages[p.offer_id] || 0; return '<td class="r' + (v ? '' : ' uf-muted') + '">' + (v ? brl(v) : '—') + '</td>'; }).join('') +
        '<td class="r"><b>' + brl(dia.upsell) + '</b></td><td class="r">' + U.pct(dia.upsell_share) + '</td><td class="r"><b>' + brl(dia.total) + '</b></td></tr>';
    }).join('');
    var rodape = '<tr><td>Total</td><td class="r">' + brl(t.raffle) + '</td>' + pages.map(function (p) { return '<td class="r">' + brl(p.revenue) + '</td>'; }).join('') +
      '<td class="r">' + brl(t.upsell) + '</td><td class="r">' + U.pct(t.upsell_share) + '</td><td class="r">' + brl(t.total) + '</td></tr>';
    var tabela = '<div class="uf-table-wrap"><table class="uf-table"><thead><tr><th>Dia</th><th class="r">Rifa</th>' + cols + '<th class="r">Páginas juntas</th><th class="r">% páginas no dia</th><th class="r">Total do dia</th></tr></thead><tbody>' +
      linhas + '</tbody><tfoot>' + rodape + '</tfoot></table></div>';

    $('rev-root').innerHTML = '<div class="uf-wrap" style="margin-bottom:24px">' +
      '<div class="uf-head" style="margin-bottom:10px"><div><h2 style="margin:0;font-size:18px">Faturamento</h2><p class="uf-sub">Rifa + páginas upScale, por dia e por página' + (d.best_day ? ' · melhor dia: <b>' + U.data(d.best_day.day) + '</b> (' + brl(d.best_day.total) + ')' : '') + '</p></div></div>' +
      U.filtros('rev-filtros', st, extra) + kpis +
      '<div class="uf-card" style="margin-bottom:14px"><div class="uf-head"><div><h3>Faturamento por dia</h3><p class="uf-sub">' + U.data(d.from) + ' a ' + U.data(d.to) + '</p></div>' + U.legenda + '</div>' + U.grafico(d.daily) + '</div>' +
      '<div class="uf-card" style="margin-bottom:14px"><div class="uf-head"><div><h3>Quanto cada página vendeu</h3><p class="uf-sub">Separado e somado, com o peso no faturamento</p></div></div>' + cards + '</div>' +
      '<div class="uf-card"><div class="uf-head"><div><h3>Dia a dia</h3><p class="uf-sub">Quanto cada página vendeu em cada dia e quanto as páginas representam do faturamento do dia</p></div></div>' + tabela + '</div>' +
      '</div>';

    U.ligarFiltros('rev-filtros', st, window.carregarFaturamentoCliente);
    var root = $('rev-root');
    root.querySelector('[data-rteste]').onchange = function () { st.teste = this.checked; window.carregarFaturamentoCliente(); };
    root.querySelector('[data-relatorio]').onclick = function () {
      window.open('relatorio.html?workspace_id=' + wsAtual() + '&from=' + st.from + '&to=' + st.to + (st.teste ? '&include_test=1' : ''), '_blank', 'noopener');
    };
  }

  // A Visão geral recarrega junto com as métricas (troca de workspace, botão Atualizar, abrir a tela).
  var original = window.carregarMetricas;
  if (typeof original === 'function') {
    window.carregarMetricas = function () {
      var r = original.apply(this, arguments);
      var dash = $('view-dash');
      if (dash && dash.classList.contains('active')) window.carregarFaturamentoCliente();
      return r;
    };
  }
})();
