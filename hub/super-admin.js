/* ══════════════════════════════════════════════════════════════════
   COMANDO (superadmin) e FINANCEIRO.
   Comando: faturamento de todos os clientes, ranking, meta da upScale, conquistas.
   Financeiro: cadastro de cobrança, faturas (Pix + WhatsApp), configurações.
   APIs: api/admin/super-dashboard.php, api/admin/billing.php
   ══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  // ── Utilidades compartilhadas (também usadas por revenue-panel.js) ──
  var U = window.fxUtil = {
    $: function (id) { return document.getElementById(id); },
    esc: function (t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; },
    brl: function (n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
    brlShort: function (n) {
      n = Number(n || 0);
      if (Math.abs(n) >= 1e6) return 'R$ ' + (n / 1e6).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' mi';
      if (Math.abs(n) >= 1e4) return 'R$ ' + (n / 1e3).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' mil';
      return U.brl(n);
    },
    pct: function (n) { return Number(n || 0).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + '%'; },
    dia: function (d) { var p = String(d || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] : d; },
    data: function (d) { var p = String(d || '').slice(0, 10).split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : (d || '—'); },
    hoje: function () { return new Date(Date.now() - 3 * 3600e3).toISOString().slice(0, 10); },
    menosDias: function (iso, n) { var d = new Date(iso + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() - n); return d.toISOString().slice(0, 10); },
    toast: function (m, t) { if (window.showToast) window.showToast(m, t || 'success'); },
    trend: function (v) {
      v = Number(v || 0);
      var c = v > 0.05 ? 'up' : (v < -0.05 ? 'down' : 'flat');
      return '<span class="uf-trend ' + c + '">' + (c === 'up' ? '▲' : c === 'down' ? '▼' : '•') + ' ' + U.pct(Math.abs(v)) + '</span>';
    },
    // Períodos rápidos → {from, to}
    periodo: function (chave, custom) {
      var h = U.hoje();
      if (chave === 'hoje') return { from: h, to: h };
      if (chave === 'ontem') { var o = U.menosDias(h, 1); return { from: o, to: o }; }
      if (chave === '7d') return { from: U.menosDias(h, 6), to: h };
      if (chave === '30d') return { from: U.menosDias(h, 29), to: h };
      if (chave === 'mes') return { from: h.slice(0, 8) + '01', to: h };
      return custom || { from: U.menosDias(h, 6), to: h };
    },
    filtros: function (id, st, extra) {
      var botoes = [['hoje', 'Hoje'], ['ontem', 'Ontem'], ['7d', '7 dias'], ['30d', '30 dias'], ['mes', 'Este mês']].map(function (b) {
        return '<button type="button" data-per="' + b[0] + '" class="' + (st.per === b[0] ? 'on' : '') + '">' + b[1] + '</button>';
      }).join('');
      return '<div class="uf-filters" id="' + id + '">' +
        '<div class="uf-seg">' + botoes + '</div>' +
        '<span class="uf-dates"><input type="date" data-f="from" value="' + st.from + '"> até <input type="date" data-f="to" value="' + st.to + '"></span>' +
        (extra || '') + '</div>';
    },
    ligarFiltros: function (id, st, recarregar) {
      var box = U.$(id); if (!box) return;
      box.querySelectorAll('[data-per]').forEach(function (b) {
        b.onclick = function () { st.per = b.dataset.per; var p = U.periodo(st.per); st.from = p.from; st.to = p.to; recarregar(); };
      });
      box.querySelectorAll('[data-f]').forEach(function (i) {
        i.onchange = function () { st[i.dataset.f] = i.value; st.per = 'custom'; recarregar(); };
      });
    },
    // Barras empilhadas: rifa (embaixo) + páginas (em cima), uma por dia.
    grafico: function (dias) {
      var max = Math.max.apply(null, dias.map(function (d) { return d.total; }).concat([1]));
      var passo = Math.ceil(dias.length / 12);
      var cols = dias.map(function (d) {
        var hr = d.raffle / max * 100, hp = d.upsell / max * 100;
        return '<div class="uf-col"><div class="tip"><b>' + U.data(d.day) + '</b><br>Rifa: ' + U.brl(d.raffle) + '<br>Páginas: ' + U.brl(d.upsell) +
          ' (' + U.pct(d.upsell_share) + ')<br>Total: ' + U.brl(d.total) + '</div>' +
          '<div class="p" style="height:' + hp + '%"></div><div class="r" style="height:' + hr + '%"></div></div>';
      }).join('');
      var eixo = dias.map(function (d, i) { return '<span>' + (i % passo === 0 ? U.dia(d.day) : '') + '</span>'; }).join('');
      return '<div class="uf-chart">' + cols + '</div><div class="uf-axis">' + eixo + '</div>';
    },
    legenda: '<div class="uf-legend"><span><i class="uf-dot" style="background:var(--uf-raffle);opacity:.7"></i>Rifa</span><span><i class="uf-dot" style="background:var(--uf-pages)"></i>Páginas upScale</span></div>',
    papel: function (r) { return { upsell: 'Upsell', downsell: 'Downsell', live: 'Live' }[r] || r; }
  };
  var $ = U.$, esc = U.esc, brl = U.brl;

  function isSuper() { return window.currentRole === 'super_admin'; }

  /* ═══════════════════════ COMANDO ═══════════════════════ */
  var sc = { per: '30d', from: U.menosDias(U.hoje(), 29), to: U.hoje(), ws: 0, teste: false, dados: null };

  window.carregarComando = function () {
    if (!isSuper()) { $('super-root').innerHTML = '<div class="uf-empty">Área exclusiva do superadmin.</div>'; return; }
    if (!sc.dados) $('super-root').innerHTML = '<div class="uf-empty">Carregando o comando…</div>';
    var q = '?from=' + sc.from + '&to=' + sc.to + '&workspace_id=' + sc.ws + (sc.teste ? '&include_test=1' : '');
    window.apiFetch('../api/admin/super-dashboard.php' + q).then(function (d) {
      if (d.status !== 'success') { $('super-root').innerHTML = '<div class="uf-empty">' + esc(d.message || 'Não foi possível carregar.') + '</div>'; return; }
      sc.dados = d; renderComando();
    }).catch(function () { $('super-root').innerHTML = '<div class="uf-empty">Erro de conexão.</div>'; });
  };

  function renderComando() {
    var d = sc.dados, t = d.totals, g = d.goal;
    var clientes = '<select data-ws><option value="0">Todos os clientes</option>' + d.clients.map(function (c) {
      return '<option value="' + c.id + '"' + (sc.ws === c.id ? ' selected' : '') + '>' + esc(c.name) + '</option>';
    }).join('') + '</select>';
    var extra = clientes + '<label class="uf-check"><input type="checkbox" data-teste' + (sc.teste ? ' checked' : '') + '> Incluir Pix de teste</label>';

    var mesNome = new Date(g.period + '-15T12:00:00Z').toLocaleDateString('pt-BR', { month: 'long' });
    var metaPct = Math.min(100, g.pct || 0);
    var projPct = g.target > 0 ? Math.min(100, g.projection / g.target * 100) : 0;
    var meta = '<div class="uf-card uf-goal">' +
      '<div class="uf-head" style="margin:0"><div><h3>🏁 Meta de ' + esc(mesNome) + '</h3><p class="uf-sub">Vendas das páginas de todos os clientes</p></div>' +
      '<button class="uf-btn sm" data-meta>' + (g.target > 0 ? 'Editar' : 'Definir meta') + '</button></div>' +
      '<div><div class="uf-big uf-num">' + brl(g.achieved) + '</div>' +
      (g.target > 0
        ? '<div class="uf-of">de ' + brl(g.target) + ' · <b style="color:var(--uf-gold)">' + U.pct(g.pct) + '</b></div>' +
          '<div class="uf-bar"><i style="width:' + metaPct + '%"></i><b style="left:' + projPct + '%" title="Projeção"></b></div>' +
          '<div class="uf-goal-meta"><span>Projeção: <strong>' + brl(g.projection) + '</strong></span><span>Comissão no mês: <strong>' + brl(g.commission) + '</strong></span><span><strong>' + g.days_left + '</strong> dias restantes</span></div>'
        : '<p class="uf-goal-empty">Defina a meta do mês para acompanhar o progresso. Comissão no mês: <b>' + brl(g.commission) + '</b>.</p>') +
      '</div></div>';

    var kpi = function (rotulo, valor, trend, foot) {
      return '<div class="uf-card uf-kpi"><div class="uf-label">' + rotulo + '</div><div class="uf-value uf-num">' + valor + '</div><div class="uf-foot">' + (trend != null ? U.trend(trend) : '') + (foot || '') + '</div></div>';
    };
    var kpis = '<div class="uf-kpis">' +
      kpi('Faturamento total (rifa + páginas)', U.brlShort(t.total), d.trends.total, '<span>' + t.raffle_count + ' compras na rifa</span>') +
      kpi('<i class="uf-dot" style="background:var(--uf-pages)"></i>Vendas das páginas', U.brlShort(t.upsell), d.trends.upsell, '<span>' + t.upsell_count + ' vendas · ' + U.pct(t.upsell_share) + ' do total</span>') +
      kpi('💰 Comissão estimada', U.brlShort(t.commission), d.trends.commission, '<span>pelo plano de cada cliente</span>') +
      kpi('Ticket médio das páginas', brl(t.ticket), null, '<span>' + U.pct(t.raffle_count ? t.upsell_count / t.raffle_count * 100 : 0) + ' dos compradores levaram oferta</span>') +
      '</div>';

    var badges = d.badges.length ? '<div class="uf-badges">' + d.badges.map(function (b) {
      var val = b.value == null ? '' : (typeof b.value === 'number' ? brl(b.value) : esc(b.value));
      return '<div class="uf-badge"><div class="uf-ico">' + b.icon + '</div><div style="min-width:0"><small>' + esc(b.label) + '</small><strong>' + esc(b.who) + '</strong>' + (val ? '<span>' + val + '</span>' : '') + '</div></div>';
    }).join('') + '</div>' : '';

    var rk = d.ranking, lider = rk[0] && rk[0].upsell > 0 ? rk[0].upsell : 1;
    var pod = function (r, cls, n) {
      if (!r) return '<div></div>';
      return '<div class="uf-pod ' + cls + '" data-cliente="' + r.workspace_id + '"><div class="uf-medal">' + n + '</div><div class="uf-n">' + esc(r.name) + '</div><div class="uf-v uf-num">' + U.brlShort(r.upsell) + '</div><div class="uf-c">' + (r.configured ? brl(r.commission) + ' de comissão' : 'sem plano') + '</div></div>';
    };
    var podio = rk.length >= 2 && rk[0].upsell > 0 ? '<div class="uf-podium">' + pod(rk[1], 'p2', 2) + pod(rk[0], 'p1', 1) + pod(rk[2], 'p3', 3) + '</div>' : '';
    var lista = rk.length ? '<ol class="uf-rank">' + rk.map(function (r) {
      return '<li data-cliente="' + r.workspace_id + '" title="Ver só este cliente"><span class="uf-pos">' + r.position + 'º</span><div style="min-width:0"><div class="uf-nm">' + esc(r.name) +
        (r.configured ? '' : ' <span class="uf-warn">· sem plano</span>') + '</div><div class="uf-track"><i style="width:' + Math.max(2, r.upsell / lider * 100) + '%"></i></div></div>' +
        '<div class="uf-rv uf-num">' + brl(r.upsell) + '<small>' + U.pct(r.upsell_share) + ' do fat. · ' + U.trend(r.trend) + '</small></div></li>';
    }).join('') + '</ol>' : '<div class="uf-empty">Nenhum cliente ainda.</div>';
    var ranking = '<div class="uf-card"><div class="uf-head"><div><h3>🏆 Ranking de clientes</h3><p class="uf-sub">Por vendas das páginas no período (o que gera comissão)</p></div></div>' + podio + lista + '</div>';

    var fin = d.finance;
    var financeiro = '<div class="uf-card"><div class="uf-head"><div><h3>Financeiro</h3><p class="uf-sub">Cobranças da upScale aos clientes</p></div><button class="uf-btn sm" onclick="navigate(\'billing\')">Abrir</button></div>' +
      '<div class="uf-kpis" style="grid-template-columns:1fr 1fr 1fr;gap:10px">' +
      '<div class="uf-kpi"><div class="uf-label">A receber</div><div class="uf-value uf-num" style="font-size:20px">' + U.brlShort(fin.open) + '</div><div class="uf-foot">' + fin.open_count + ' fatura(s)</div></div>' +
      '<div class="uf-kpi"><div class="uf-label" style="color:var(--uf-down)">Vencido</div><div class="uf-value uf-num" style="font-size:20px">' + U.brlShort(fin.overdue) + '</div><div class="uf-foot">' + fin.overdue_count + ' fatura(s)</div></div>' +
      '<div class="uf-kpi"><div class="uf-label" style="color:var(--uf-up)">Recebido no período</div><div class="uf-value uf-num" style="font-size:20px">' + U.brlShort(fin.paid_period) + '</div></div>' +
      '</div></div>';

    var paginas = '<div class="uf-card"><div class="uf-head"><div><h3>Páginas que mais venderam</h3><p class="uf-sub">Todas as campanhas no período</p></div></div>' +
      (d.pages.length ? '<div class="uf-table-wrap"><table class="uf-table"><thead><tr><th>Página</th><th class="r">Vendas</th><th class="r">Faturamento</th></tr></thead><tbody>' +
        d.pages.map(function (p) { return '<tr><td><span class="uf-role">' + U.papel(p.role) + '</span> ' + esc(p.title) + '<div class="uf-muted" style="font-size:12px">' + esc(p.workspace_name) + '</div></td><td class="r">' + p.sales + '</td><td class="r">' + brl(p.revenue) + '</td></tr>'; }).join('') +
        '</tbody></table></div>' : '<div class="uf-empty">Sem vendas no período.</div>') + '</div>';

    var grafico = '<div class="uf-card" style="margin-bottom:14px"><div class="uf-head"><div><h3>Faturamento por dia</h3><p class="uf-sub">' + U.data(d.from) + ' a ' + U.data(d.to) + '</p></div>' + U.legenda + '</div>' + U.grafico(d.daily) + '</div>';

    $('super-root').innerHTML = U.filtros('sc-filtros', sc, extra) + '<div class="uf-hero">' + meta + kpis + '</div>' + badges +
      '<div class="uf-two">' + ranking + '<div style="display:grid;gap:14px;align-content:start">' + financeiro + paginas + '</div></div>' + grafico +
      dialogoMeta(g);

    U.ligarFiltros('sc-filtros', sc, window.carregarComando);
    var root = $('super-root');
    root.querySelector('[data-ws]').onchange = function () { sc.ws = Number(this.value) || 0; window.carregarComando(); };
    root.querySelector('[data-teste]').onchange = function () { sc.teste = this.checked; window.carregarComando(); };
    root.querySelectorAll('[data-cliente]').forEach(function (el) { el.onclick = function () { sc.ws = Number(el.dataset.cliente); window.carregarComando(); }; });
    root.querySelector('[data-meta]').onclick = function () { $('uf-meta-dlg').showModal(); };
    $('uf-meta-salvar').onclick = function () {
      var v = $('uf-meta-valor').value;
      window.apiFetch('../api/admin/billing.php', { method: 'POST', body: JSON.stringify({ action: 'save_goal', period: g.period, target: v }) }).then(function (r) {
        if (r.status !== 'success') return U.toast(r.message || 'Não foi possível salvar.', 'error');
        $('uf-meta-dlg').close(); U.toast('Meta salva.'); window.carregarComando();
      });
    };
  }

  function dialogoMeta(g) {
    return '<dialog class="uf-dialog" id="uf-meta-dlg"><div class="h"><h3>Meta do mês (' + esc(g.period) + ')</h3><button class="uf-btn sm" onclick="this.closest(\'dialog\').close()">Fechar</button></div>' +
      '<div class="b"><label>Vendas das páginas somando todos os clientes (R$)<input id="uf-meta-valor" type="number" min="0" step="100" value="' + (g.target || '') + '"></label>' +
      '<p class="uf-hint">Ritmo atual projeta ' + brl(g.projection) + ' até o fim do mês.</p><button class="uf-btn pri" id="uf-meta-salvar" style="min-height:44px">Salvar meta</button></div></dialog>';
  }

  /* ═══════════════════════ FINANCEIRO ═══════════════════════ */
  var fn = { aba: 'faturas', dados: null, ws: 0 };
  var STATUS = { open: 'Em aberto', sent: 'Enviada', paid: 'Paga', cancelled: 'Cancelada' };

  window.carregarFinanceiro = function () {
    if (!isSuper()) { $('billing-root').innerHTML = '<div class="uf-empty">Área exclusiva do superadmin.</div>'; return; }
    if (!fn.dados) $('billing-root').innerHTML = '<div class="uf-empty">Carregando o financeiro…</div>';
    window.apiFetch('../api/admin/billing.php' + (fn.ws ? '?workspace_id=' + fn.ws : '')).then(function (d) {
      if (d.status !== 'success') { $('billing-root').innerHTML = '<div class="uf-empty">' + esc(d.message || 'Não foi possível carregar.') + '</div>'; return; }
      fn.dados = d; renderFinanceiro();
    }).catch(function () { $('billing-root').innerHTML = '<div class="uf-empty">Erro de conexão.</div>'; });
  };

  function post(corpo, ok) {
    return window.apiFetch('../api/admin/billing.php', { method: 'POST', body: JSON.stringify(corpo) }).then(function (r) {
      if (r.code === 'second_factor_required') { // estorno acima do limite: código das 2 etapas
        var c = window.prompt(r.wrong ? r.message : 'Operação sem volta. Digite o código das 2 etapas:');
        return c ? post(Object.assign({}, corpo, { approval_secret: c.trim() }), ok) : null;
      }
      if (r.status !== 'success') { U.toast(r.message || 'Não foi possível concluir.', 'error'); return null; }
      if (r.message) U.toast(r.message);
      if (ok) ok(r);
      return r;
    }).catch(function () { U.toast('Erro de conexão.', 'error'); });
  }

  function renderFinanceiro() {
    var d = fn.dados;
    var abas = [['faturas', 'Faturas'], ['clientes', 'Clientes e %'], ['config', 'Configurações']].map(function (a) {
      return '<button data-aba="' + a[0] + '" class="' + (fn.aba === a[0] ? 'on' : '') + '">' + a[1] + '</button>';
    }).join('');
    var corpo = fn.aba === 'clientes' ? abaClientes(d) : fn.aba === 'config' ? abaConfig(d) : abaFaturas(d);
    $('billing-root').innerHTML = '<div class="uf-tabs">' + abas + '</div>' + corpo + dialogoConta() + dialogoFatura();
    var root = $('billing-root');
    root.querySelectorAll('[data-aba]').forEach(function (b) { b.onclick = function () { fn.aba = b.dataset.aba; renderFinanceiro(); }; });
    ligarFinanceiro(root);
  }

  function abaFaturas(d) {
    var inv = d.invoices, soma = { open: 0, overdue: 0, paid: 0 };
    inv.forEach(function (i) {
      if (i.status === 'open' || i.status === 'sent') { soma.open += i.amount; if (i.overdue) soma.overdue += i.amount; }
      if (i.status === 'paid') soma.paid += i.amount;
    });
    var filtro = '<select data-fws><option value="0">Todos os clientes</option>' + d.clients.map(function (c) {
      return '<option value="' + c.workspace.id + '"' + (fn.ws === c.workspace.id ? ' selected' : '') + '>' + esc(c.workspace.name) + '</option>';
    }).join('') + '</select>';
    var linhas = inv.map(function (i) {
      var st = i.overdue ? 'overdue' : i.status;
      var rot = i.overdue ? 'Vencida' : STATUS[i.status];
      var periodo = i.period_start === i.period_end ? U.data(i.period_start) : U.data(i.period_start) + ' – ' + U.data(i.period_end);
      var acoes = '';
      if (i.status !== 'paid' && i.status !== 'cancelled') {
        acoes += i.whatsapp_url ? '<a class="uf-btn sm wa" href="' + esc(i.whatsapp_url) + '" target="_blank" rel="noopener" data-enviar="' + i.id + '">WhatsApp</a>' : '<button class="uf-btn sm" disabled title="Cadastre o WhatsApp do cliente">Sem WhatsApp</button>';
        if (i.pix_copy_paste) acoes += '<button class="uf-btn sm" data-copiar="' + i.id + '" title="Copiar Pix copia e cola">Pix</button>';
        acoes += '<button class="uf-btn sm" data-pago="' + i.id + '" title="Marcar como paga">✓ Paga</button><button class="uf-btn sm" data-cancelar="' + i.id + '" title="Cancelar fatura">✕</button>';
      } else {
        acoes += '<button class="uf-btn sm" data-msg="' + i.id + '">Copiar mensagem</button>';
      }
      return '<tr><td class="uf-muted">#' + i.id + '</td><td><b>' + esc(i.workspace_name) + '</b></td><td>' + periodo + '</td><td class="r">' + brl(i.upsell_revenue) + '<div class="uf-muted" style="font-size:11.5px">' + i.sales_count + ' vendas</div></td>' +
        '<td class="r"><b>' + brl(i.amount) + '</b><div class="uf-muted" style="font-size:11.5px">' + U.pct(i.commission_pct) + '</div></td><td>' + U.data(i.due_date) + '</td><td><span class="uf-pill ' + st + '">' + rot + '</span></td><td><div class="uf-actions">' + acoes + '</div></td></tr>';
    }).join('');
    return '<div class="uf-sum">' +
      '<div class="uf-card uf-kpi"><div class="uf-label">A receber</div><div class="uf-value uf-num">' + brl(soma.open) + '</div></div>' +
      '<div class="uf-card uf-kpi"><div class="uf-label" style="color:var(--uf-down)">Vencido</div><div class="uf-value uf-num">' + brl(soma.overdue) + '</div></div>' +
      '<div class="uf-card uf-kpi"><div class="uf-label" style="color:var(--uf-up)">Recebido</div><div class="uf-value uf-num">' + brl(soma.paid) + '</div></div></div>' +
      '<div class="uf-card"><div class="uf-head"><div><h3>Faturas</h3><p class="uf-sub">O WhatsApp abre com a mensagem e o Pix prontos; ao clicar, a fatura fica como enviada.</p></div>' +
      '<div class="uf-filters" style="margin:0">' + filtro + '<button class="uf-btn" data-gerar>Gerar cobranças do ciclo</button><button class="uf-btn pri" data-nova>+ Nova fatura</button></div></div>' +
      (inv.length ? '<div class="uf-table-wrap"><table class="uf-table"><thead><tr><th>#</th><th>Cliente</th><th>Período</th><th class="r">Vendas das páginas</th><th class="r">Comissão</th><th>Vencimento</th><th>Status</th><th></th></tr></thead><tbody>' + linhas + '</tbody></table></div>'
        : '<div class="uf-empty">Nenhuma fatura ainda. Cadastre a % dos clientes e clique em "Gerar cobranças do ciclo".</div>') + '</div>';
  }

  function abaClientes(d) {
    var linhas = d.clients.map(function (c) {
      var a = c.account, pv = c.preview;
      return '<tr><td><b>' + esc(c.workspace.name) + '</b>' + (a.configured ? '' : ' <span class="uf-warn">· sem cadastro</span>') + '<div class="uf-muted" style="font-size:12px">' + esc(a.legal_name || '') + '</div></td>' +
        '<td class="r"><b>' + (a.configured ? U.pct(a.commission_pct) : 'sem plano') + '</b></td><td>' + esc(d.cycles[a.billing_cycle] || a.billing_cycle) + '</td><td>' + (a.whatsapp ? esc(zap(a.whatsapp)) : '<span class="uf-muted">—</span>') + '</td>' +
        '<td>' + (pv ? U.data(pv.period_start) + (pv.period_start !== pv.period_end ? ' – ' + U.data(pv.period_end) : '') + '<div class="uf-muted" style="font-size:12px">' + brl(pv.upsell_revenue) + ' em vendas → <b>' + brl(pv.amount) + '</b></div>' : '<span class="uf-muted">Cobra ao fim de cada ação</span>') + '</td>' +
        '<td><div class="uf-actions"><button class="uf-btn sm" data-editar="' + c.workspace.id + '">Editar</button><button class="uf-btn sm" data-cobrar="' + c.workspace.id + '">Cobrar</button></div></td></tr>';
    }).join('');
    return '<div class="uf-card"><div class="uf-head"><div><h3>Clientes e cobrança</h3><p class="uf-sub">A % incide só sobre as vendas das páginas upScale (upsell, downsell e live). Pix de teste não entra.</p></div></div>' +
      '<div class="uf-table-wrap"><table class="uf-table"><thead><tr><th>Cliente</th><th class="r">Comissão</th><th>Ciclo</th><th>WhatsApp</th><th>Próxima cobrança</th><th></th></tr></thead><tbody>' + linhas + '</tbody></table></div></div>';
  }

  function abaConfig(d) {
    var s = d.settings;
    return '<div class="uf-card" style="max-width:620px"><div class="uf-head"><div><h3>Dados da cobrança</h3><p class="uf-sub">A chave Pix da upScale entra no Pix copia e cola de cada fatura. Quando o gateway estiver ligado, a fatura passa a ter baixa automática.</p></div></div>' +
      '<div class="uf-dialog" style="box-shadow:none;width:auto;background:none"><div class="b" style="padding:0">' +
      '<label>Chave Pix da upScale<input id="fxs-pix" value="' + esc(s.pix_key) + '" placeholder="CNPJ, e-mail, celular ou chave aleatória"></label>' +
      '<div class="g2"><label>Nome no Pix<input id="fxs-nome" maxlength="25" value="' + esc(s.merchant_name) + '"></label><label>Cidade<input id="fxs-cidade" maxlength="15" value="' + esc(s.merchant_city) + '"></label></div>' +
      '<label>Prazo para pagar (dias)<input id="fxs-prazo" type="number" min="0" max="30" value="' + esc(s.due_days) + '"></label>' +
      '<label>Frase extra na mensagem do WhatsApp (opcional)<textarea id="fxs-intro" maxlength="400" placeholder="Segue o fechamento da semana das suas páginas upScale.">' + esc(s.message_intro) + '</textarea></label>' +
      '<button class="uf-btn pri" data-salvar-config style="min-height:44px">Salvar</button></div></div></div>';
  }

  function dialogoConta() {
    return '<dialog class="uf-dialog" id="uf-conta"><div class="h"><h3 id="fxc-titulo">Cobrança do cliente</h3><button class="uf-btn sm" onclick="this.closest(\'dialog\').close()">Fechar</button></div><div class="b">' +
      '<div class="g2"><label>Comissão sobre as páginas (%)<input id="fxc-pct" type="number" min="0" max="100" step="0.5"></label>' +
      '<label>Ciclo de cobrança<select id="fxc-ciclo"><option value="daily">Diário (dia anterior)</option><option value="weekly">Semanal (seg a dom)</option><option value="end_of_action">Fim da ação</option></select></label></div>' +
      '<label>Razão social / nome<input id="fxc-razao" maxlength="160"></label>' +
      '<div class="g2"><label>CPF ou CNPJ<input id="fxc-doc" maxlength="20"></label><label>Responsável<input id="fxc-contato" maxlength="120"></label></div>' +
      '<div class="g2"><label>WhatsApp de cobrança<input id="fxc-zap" placeholder="(11) 98765-4321"></label><label>E-mail<input id="fxc-email" type="email"></label></div>' +
      '<label>Observações<textarea id="fxc-obs" maxlength="1000"></textarea></label>' +
      '<button class="uf-btn pri" id="fxc-salvar" style="min-height:44px">Salvar cadastro</button></div></dialog>';
  }

  function dialogoFatura() {
    return '<dialog class="uf-dialog" id="uf-fatura"><div class="h"><h3>Nova fatura</h3><button class="uf-btn sm" onclick="this.closest(\'dialog\').close()">Fechar</button></div><div class="b">' +
      '<label>Cliente<select id="fxf-ws"></select></label>' +
      '<label>Campanha (para cobrar no fim da ação)<select id="fxf-camp"><option value="">Todas as campanhas</option></select></label>' +
      '<div class="g2"><label>De<input id="fxf-from" type="date"></label><label>Até<input id="fxf-to" type="date"></label></div>' +
      '<div class="uf-preview" id="fxf-prev">Escolha o período para ver o valor.</div>' +
      '<button class="uf-btn pri" id="fxf-criar" style="min-height:44px">Criar fatura</button></div></dialog>';
  }

  function ligarFinanceiro(root) {
    var d = fn.dados, porId = {};
    d.invoices.forEach(function (i) { porId[i.id] = i; });
    var fws = root.querySelector('[data-fws]');
    if (fws) fws.onchange = function () { fn.ws = Number(this.value) || 0; window.carregarFinanceiro(); };
    var gerar = root.querySelector('[data-gerar]');
    if (gerar) gerar.onclick = function () { gerar.disabled = true; post({ action: 'generate_due' }, window.carregarFinanceiro).then(function () { gerar.disabled = false; }); };
    var nova = root.querySelector('[data-nova]');
    if (nova) nova.onclick = function () { abrirFatura(fn.ws || (d.clients[0] && d.clients[0].workspace.id)); };
    root.querySelectorAll('[data-enviar]').forEach(function (a) { a.addEventListener('click', function () { post({ action: 'set_status', invoice_id: Number(a.dataset.enviar), status: 'sent' }, function () { setTimeout(window.carregarFinanceiro, 400); }); }); });
    root.querySelectorAll('[data-copiar]').forEach(function (b) { b.onclick = function () { copiar(porId[b.dataset.copiar].pix_copy_paste, 'Pix copiado.'); }; });
    root.querySelectorAll('[data-msg]').forEach(function (b) { b.onclick = function () { copiar(porId[b.dataset.msg].message, 'Mensagem copiada.'); }; });
    root.querySelectorAll('[data-pago]').forEach(function (b) { b.onclick = function () { post({ action: 'set_status', invoice_id: Number(b.dataset.pago), status: 'paid' }, window.carregarFinanceiro); }; });
    root.querySelectorAll('[data-cancelar]').forEach(function (b) {
      b.onclick = function () {
        if (b.dataset.confirm) return post({ action: 'set_status', invoice_id: Number(b.dataset.cancelar), status: 'cancelled' }, window.carregarFinanceiro);
        b.dataset.confirm = '1'; b.textContent = 'Cancelar?'; setTimeout(function () { delete b.dataset.confirm; b.textContent = '✕'; }, 3000);
      };
    });
    root.querySelectorAll('[data-editar]').forEach(function (b) { b.onclick = function () { abrirConta(Number(b.dataset.editar)); }; });
    root.querySelectorAll('[data-cobrar]').forEach(function (b) { b.onclick = function () { abrirFatura(Number(b.dataset.cobrar)); }; });
    var cfg = root.querySelector('[data-salvar-config]');
    if (cfg) cfg.onclick = function () {
      post({ action: 'save_settings', pix_key: $('fxs-pix').value, merchant_name: $('fxs-nome').value, merchant_city: $('fxs-cidade').value, due_days: $('fxs-prazo').value, message_intro: $('fxs-intro').value }, window.carregarFinanceiro);
    };
  }

  function zap(n) {
    n = String(n || '').replace(/\D/g, '');
    return n.length === 11 ? '(' + n.slice(0, 2) + ') ' + n.slice(2, 7) + '-' + n.slice(7) : n.length === 10 ? '(' + n.slice(0, 2) + ') ' + n.slice(2, 6) + '-' + n.slice(6) : n;
  }

  function copiar(txt, msg) {
    if (navigator.clipboard) navigator.clipboard.writeText(txt).then(function () { U.toast(msg); }, function () { U.toast('Não foi possível copiar.', 'error'); });
  }

  function cliente(id) { return (fn.dados.clients || []).filter(function (c) { return c.workspace.id === id; })[0]; }

  function abrirConta(id) {
    var c = cliente(id); if (!c) return;
    var a = c.account;
    $('fxc-titulo').textContent = 'Cobrança — ' + c.workspace.name;
    $('fxc-pct').value = a.commission_pct; $('fxc-ciclo').value = a.billing_cycle; $('fxc-razao').value = a.legal_name || '';
    $('fxc-doc').value = a.document || ''; $('fxc-contato').value = a.contact_name || ''; $('fxc-zap').value = a.whatsapp || '';
    $('fxc-email').value = a.email || ''; $('fxc-obs').value = a.notes || '';
    $('fxc-salvar').onclick = function () {
      post({ action: 'save_account', workspace_id: id, commission_pct: $('fxc-pct').value, billing_cycle: $('fxc-ciclo').value, legal_name: $('fxc-razao').value,
        document: $('fxc-doc').value, contact_name: $('fxc-contato').value, whatsapp: $('fxc-zap').value, email: $('fxc-email').value, notes: $('fxc-obs').value },
        function () { $('uf-conta').close(); window.carregarFinanceiro(); });
    };
    $('uf-conta').showModal();
  }

  function abrirFatura(id) {
    var d = fn.dados, selWs = $('fxf-ws');
    selWs.innerHTML = d.clients.map(function (c) { return '<option value="' + c.workspace.id + '">' + esc(c.workspace.name) + '</option>'; }).join('');
    if (id) selWs.value = String(id);
    var preencher = function () {
      var c = cliente(Number(selWs.value));
      $('fxf-camp').innerHTML = '<option value="">Todas as campanhas</option>' + (c ? c.campaigns : []).map(function (k) { return '<option value="' + k.id + '">' + esc(k.name) + (k.ended ? ' (encerrada)' : '') + '</option>'; }).join('');
      var np = c && c.next_period;
      $('fxf-from').value = np ? np.from : U.menosDias(U.hoje(), 6);
      $('fxf-to').value = np ? np.to : U.hoje();
      previa();
    };
    var previa = function () {
      $('fxf-prev').textContent = 'Calculando…';
      window.apiFetch('../api/admin/billing.php', { method: 'POST', body: JSON.stringify({ action: 'preview', workspace_id: Number(selWs.value), from: $('fxf-from').value, to: $('fxf-to').value, campaign_id: $('fxf-camp').value || null }) }).then(function (r) {
        if (r.status !== 'success') { $('fxf-prev').textContent = r.message || 'Erro.'; return; }
        var p = r.preview;
        $('fxf-prev').innerHTML = '<span>' + brl(p.upsell_revenue) + ' em ' + p.sales_count + ' vendas das páginas × ' + U.pct(p.commission_pct) + '</span><strong>' + brl(p.amount) + '</strong>';
      });
    };
    selWs.onchange = preencher;
    $('fxf-camp').onchange = previa; $('fxf-from').onchange = previa; $('fxf-to').onchange = previa;
    $('fxf-criar').onclick = function () {
      post({ action: 'create_invoice', workspace_id: Number(selWs.value), from: $('fxf-from').value, to: $('fxf-to').value, campaign_id: $('fxf-camp').value || null },
        function () { $('uf-fatura').close(); fn.aba = 'faturas'; window.carregarFinanceiro(); });
    };
    preencher();
    $('uf-fatura').showModal();
  }
})();
