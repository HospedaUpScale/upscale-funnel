/* ══════════════════════════════════════════════════════════════════
   Páginas pós-compra — tela "Nova página" e lista de páginas
   Modelos: VSL, Stories, Roleta, Raspadinha, Downsell (ofertas),
   Sala da Live e Página em branco (HTML).
   As ofertas são criadas por api/admin/offer-flow.php?action=create_offer
   e abertas no Editor da oferta. Pressel e landing ficam fora do painel
   (os registros continuam no banco).
   ══════════════════════════════════════════════════════════════════ */
(function (window, document) {
  'use strict';

  var MODELOS = [
    { id: 'vsl', nome: 'VSL em destaque', tipo: 'Oferta', desc: 'Vídeo grande no topo e o botão do Pix logo abaixo.',
      itens: ['Vídeo do VTurb, em pé ou deitado', 'Botão aparece depois de alguns segundos', 'Pix gerado na própria página'] },
    { id: 'stories', nome: 'Stories', tipo: 'Oferta', desc: 'O vídeo ocupa a tela toda, como um story, com a oferta por cima.',
      itens: ['Vídeo do VTurb em tela cheia', 'Oferta por cima do vídeo', 'Pix sem sair da tela'] },
    { id: 'roleta', nome: 'Roleta com vídeo', tipo: 'Oferta', desc: 'O comprador assiste, gira a roleta e destrava a oferta.',
      itens: ['Vídeo do VTurb antes da roleta', 'Giro com som e animação', 'Oferta revelada no fim'] },
    { id: 'raspadinha', nome: 'Raspadinha com vídeo', tipo: 'Oferta', desc: 'Depois do vídeo, a raspadinha revela a oferta.',
      itens: ['Vídeo do VTurb antes da raspadinha', 'Raspa com o dedo', 'Oferta revelada no fim'] },
    { id: 'downsell', nome: 'Downsell com anel do tempo', tipo: 'Downsell', desc: 'Oferta menor para quem recusou, com contagem regressiva.',
      itens: ['Vídeo do VTurb dentro do anel do tempo', 'Anel com o tempo acabando', 'Preço e números menores'] },
    { id: 'live', nome: 'Sala da Live', tipo: 'Ao vivo', desc: 'Horário premiado: você lança ofertas ao vivo e o comprador compra sem sair.',
      itens: ['YouTube ou VTurb ao vivo', 'Ofertas lançadas na hora', 'Pacotes com + e −'] },
    { id: 'blank', nome: 'Página em branco', tipo: 'HTML', desc: 'Comece do zero no editor de código.',
      itens: ['HTML livre', 'Publica no domínio do cliente', 'Para usos fora do fluxo'] }
  ];
  var ROTULO_PAPEL = { upsell: 'Upsell', downsell: 'Downsell' };
  var NOME_LAYOUT = { vsl: 'VSL', stories: 'Stories', roleta: 'Roleta', raspadinha: 'Raspadinha', downsell: 'Downsell' };

  var st = { origem: 'pages', campanha: null, sel: 'vsl', campanhas: [], ocupado: false, geracao: 0 };

  function ws() { return window.currentWsId || 1; }
  function $(id) { return document.getElementById(id); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function brl(v) { return (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }); }
  function toast(m, t) { if (window.showToast) window.showToast(m, t || 'success'); }
  function isPressel(p) { var s = String(p && p.template_slug || ''); return s === 'pressel-premium' || s.indexOf('landing-enxuta') === 0; }

  /* ─── Miniatura de cada modelo (só CSS, sem imagem) ─── */
  function mini(layout) {
    var cta = '<i class="pm-m-cta"></i>';
    var linhas = '<i class="pm-m-l w80"></i><i class="pm-m-l w60"></i>';
    var corpo = {
      vsl: '<i class="pm-m-video"><b class="pm-m-play"></b></i>' + linhas + '<i class="pm-m-price"></i>' + cta,
      stories: '<i class="pm-m-bars"><b></b><b></b><b class="on"></b><b></b></i><i class="pm-m-l big w70"></i><i class="pm-m-l w50"></i><i class="pm-m-sp"></i>' + cta,
      roleta: '<i class="pm-m-l w60 c"></i><i class="pm-m-wheel"><b></b></i>' + cta,
      raspadinha: '<i class="pm-m-l w60 c"></i><i class="pm-m-ticket"><b></b></i><i class="pm-m-l w50 c"></i>' + cta,
      downsell: '<i class="pm-m-l w70 c"></i><i class="pm-m-ring"><b>04:59</b></i><i class="pm-m-price c"></i>' + cta,
      live: '<i class="pm-m-video live"><b class="pm-m-badge">AO VIVO</b></i><i class="pm-m-card"><i class="pm-m-l w60"></i><i class="pm-m-step"><b>−</b><b>10</b><b>+</b></i></i>' + cta,
      blank: '<i class="pm-m-code">&lt;/&gt;</i><i class="pm-m-l w60 c dash"></i><i class="pm-m-l w40 c dash"></i>'
    }[layout] || '';
    return '<div class="pm-phone pm-phone-' + esc(layout) + '" aria-hidden="true"><div class="pm-phone-in">' + corpo + '</div></div>';
  }

  /* ─── Celular com a página real do modelo escolhido ─── */
  function previa() {
    return '<aside class="pm-preview" aria-label="Prévia no celular"><div class="pm-preview-head"><strong>Como fica no celular</strong>' +
      '<a id="pm-prev-open" href="#" target="_blank" rel="noopener">Abrir em tela cheia ↗</a></div>' +
      '<div class="pm-device"><div class="pm-device-notch"></div><div class="pm-device-screen"><iframe id="pm-prev-frame" title="Prévia do modelo no celular" loading="lazy"></iframe>' +
      '<div class="pm-device-blank" id="pm-prev-blank" hidden><span>&lt;/&gt;</span><strong>Página em HTML</strong><small>Você monta do zero no editor de código.</small></div>' +
      '<div class="pm-device-load" id="pm-prev-load">Carregando prévia…</div></div></div>' +
      '<p class="pm-preview-note">Página real do modelo com dados de exemplo. Pode tocar: girar, raspar e avançar.</p></aside>';
  }
  function urlPrevia(id) {
    if (id === 'live') return '../live.php?modelo=1';
    if (id === 'blank') return '';
    return '../modelo.php?layout=' + encodeURIComponent(id);
  }
  function atualizarPrevia() {
    var f = $('pm-prev-frame'), url = urlPrevia(st.sel), blank = $('pm-prev-blank'), load = $('pm-prev-load'), open = $('pm-prev-open');
    if (!f) return;
    blank.hidden = !!url; f.hidden = !url; open.hidden = !url;
    if (!url) { load.hidden = true; return; }
    open.href = url;
    if (f.dataset.src === url) return;
    load.hidden = false; f.dataset.src = url;
    f.onload = function () { load.hidden = true; };
    f.src = url;
  }

  /* ═════════════ Tela "Nova página" ═════════════ */
  function montarTela() {
    var pane = $('view-new-page');
    if (!pane) return null;
    if (pane.dataset.ok) return pane;
    pane.dataset.ok = '1';
    var grupos = [
      { titulo: 'Ofertas pós-compra', sub: 'Entram no Fluxo de ofertas: upsell, downsell e próximas etapas, sem repetir para o mesmo comprador.', ids: ['vsl', 'stories', 'roleta', 'raspadinha', 'downsell'] },
      { titulo: 'Ao vivo', sub: 'Quem compra cai na sua live depois do Pix.', ids: ['live'] },
      { titulo: 'Livre', sub: 'Página em HTML para qualquer outro uso.', ids: ['blank'] }
    ];
    var html = '<div class="pm-wrap pm-body"><div class="pm-models">' +
      '<button type="button" class="pm-back" onclick="voltarNovaPagina()"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>Voltar</button>' +
      '<div class="pm-head"><div><span class="pm-eyebrow">Nova página</span><h1>Escolha o modelo</h1>' +
      '<p>Páginas que o comprador vê depois de pagar as cotas. Saem no domínio do cliente e só abrem pelo link da compra.</p></div>' +
      '<label class="pm-camp"><span>Campanha</span><select id="pm-campanha" class="form-select" onchange="pmTrocarCampanha(this.value)"><option value="">Carregando…</option></select></label></div>' +
      '';
    grupos.forEach(function (g) {
      html += '<section class="pm-group"><h2>' + esc(g.titulo) + '</h2><p>' + esc(g.sub) + '</p><div class="pm-grid">';
      g.ids.forEach(function (id) {
        var m = MODELOS.filter(function (x) { return x.id === id; })[0];
        html += '<button type="button" class="pm-card" data-modelo="' + m.id + '" onclick="pmSelecionar(\'' + m.id + '\')" aria-pressed="false">' +
          '<div class="pm-card-prev">' + mini(m.id) + '</div>' +
          '<div class="pm-card-body"><span class="pm-tag">' + esc(m.tipo) + '</span><strong>' + esc(m.nome) + '</strong><span class="pm-desc">' + esc(m.desc) + '</span>' +
          '<ul>' + m.itens.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') + '</ul></div>' +
          '<span class="pm-check" aria-hidden="true"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="3"><path d="M5 12l5 5L20 7"/></svg></span></button>';
      });
      html += '</div></section>';
    });
    html += '</div>' + previa() + '</div><div class="pm-foot"><div><span>Modelo escolhido</span><strong id="pm-sel-nome">—</strong><small id="pm-aviso" role="status"></small></div>' +
      '<div class="pm-foot-act"><button type="button" class="btn-secondary" onclick="voltarNovaPagina()">Cancelar</button>' +
      '<button type="button" class="btn-primary" id="pm-criar" onclick="pmCriar()">Criar página</button></div></div>';
    pane.innerHTML = html;
    return pane;
  }

  function marcar() {
    document.querySelectorAll('#view-new-page .pm-card').forEach(function (c) {
      var on = c.dataset.modelo === st.sel; c.classList.toggle('sel', on); c.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    var m = MODELOS.filter(function (x) { return x.id === st.sel; })[0];
    $('pm-sel-nome').textContent = m ? m.nome : '—';
    $('pm-criar').textContent = st.sel === 'live' ? 'Abrir a Live' : 'Criar página';
    $('pm-aviso').textContent = '';
    atualizarPrevia();
  }

  function carregarCampanhas() {
    var sel = $('pm-campanha'), g = ++st.geracao, w = ws();
    window.apiFetch('../api/admin/campaigns.php?workspace_id=' + w).then(function (d) {
      if (g !== st.geracao || w !== ws()) return;
      st.campanhas = (d && d.campaigns) || [];
      sel.innerHTML = st.campanhas.length ? '' : '<option value="">Nenhuma campanha</option>';
      st.campanhas.forEach(function (c) { sel.add(new Option(c.title || ('Campanha ' + c.id), String(c.id))); });
      var alvo = st.campanha || window.selectedCampaignId || (st.campanhas[0] && st.campanhas[0].id) || '';
      if (st.campanhas.some(function (c) { return String(c.id) === String(alvo); })) sel.value = String(alvo);
      st.campanha = Number(sel.value) || null;
    }).catch(function () { sel.innerHTML = '<option value="">Erro ao carregar</option>'; });
  }

  function abrir(origem, campaignId) {
    var pane = montarTela();
    if (!pane) return;
    st.origem = origem || 'pages';
    st.campanha = parseInt(campaignId, 10) || null;
    st.sel = 'vsl';
    window.navigate('new-page');
    var nb = $('nav-btn-pages'); if (nb) nb.classList.add('active');
    marcar();
    carregarCampanhas();
    window.scrollTo({ top: 0 });
  }

  function voltar() {
    if (st.origem === 'campaign' && st.campanha && window.abrirDetalhesCampanha) { window.abrirDetalhesCampanha(st.campanha); return; }
    if (st.origem === 'editor' || st.origem === 'drawer') { window.navigate('page-editor'); return; }
    window.navigate('pages');
  }

  function criar() {
    if (st.ocupado) return;
    var aviso = $('pm-aviso'), btn = $('pm-criar');
    if (st.sel === 'blank') {
      // Página em HTML: usa a criação do editor de páginas.
      if (window.selecionarModeloPicker && window.confirmarUsoModelo) { window.selecionarModeloPicker('pagina-em-branco'); window.confirmarUsoModelo(); }
      return;
    }
    if (!st.campanha) { aviso.textContent = 'Escolha a campanha antes de criar.'; $('pm-campanha').focus(); return; }
    if (st.sel === 'live') {
      window.selectedCampaignId = st.campanha;
      window.navigate('live');
      var s = $('live-campaign');
      if (s) s.value = String(st.campanha);
      if (window.trocarCampanhaLive) window.trocarCampanhaLive(st.campanha);
      return;
    }
    st.ocupado = true; btn.disabled = true; btn.textContent = 'Criando…';
    window.apiFetch('../api/admin/offer-flow.php?action=create_offer', {
      method: 'POST',
      body: JSON.stringify({ workspace_id: ws(), campaign_id: st.campanha, role: st.sel === 'downsell' ? 'downsell' : 'upsell', layout: st.sel })
    }).then(function (d) {
      st.ocupado = false; btn.disabled = false; btn.textContent = 'Criar página';
      if (!d || d.status !== 'success' || !d.offer) { aviso.textContent = (d && d.message) || 'Não foi possível criar a página.'; return; }
      window.selectedCampaignId = st.campanha;
      window.editingOfferId = d.offer.id;
      window.navigate('offer-editor', { keepOffer: true });
      toast('Página criada em rascunho. Personalize e publique; depois coloque no Fluxo de ofertas.');
    }).catch(function () { st.ocupado = false; btn.disabled = false; btn.textContent = 'Criar página'; aviso.textContent = 'Erro de conexão. Tente de novo.'; });
  }

  /* ═════════════ Lista de páginas ═════════════ */
  function statusOferta(o) {
    if (!o.is_published) return '<span class="pm-pill draft">Rascunho</span>';
    if (o.pending) return '<span class="pm-pill warn">Alterações não publicadas</span>';
    return '<span class="pm-pill live">No ar</span>';
  }

  function cardOferta(o) {
    return '<article class="pm-item">' +
      '<div class="pm-item-prev">' + mini(o.layout) + '</div>' +
      '<div class="pm-item-body"><div class="pm-item-top">' + statusOferta(o) + '<span class="pm-tag">' + esc(o.role === 'downsell' && o.layout === 'downsell' ? 'Downsell' : (ROTULO_PAPEL[o.role] || o.role) + ' · ' + (NOME_LAYOUT[o.layout] || o.layout)) + '</span></div>' +
      '<strong>' + esc(o.title) + '</strong><span class="pm-item-camp">' + esc(o.campaign_title || '') + '</span>' +
      '<span class="pm-item-num">' + brl(o.price) + ' · ' + (Number(o.quota_count) || 0).toLocaleString('pt-BR') + ' números</span>' +
      '<div class="pm-item-act"><button type="button" class="btn-primary pm-sm" onclick="pmEditarOferta(' + o.id + ',' + o.campaign_id + ')">Editar</button>' +
      '<a class="btn-secondary pm-sm" href="' + esc(o.public_url) + '" target="_blank" rel="noopener">Ver ↗</a>' +
      '<button type="button" class="btn-secondary pm-sm" onclick="pmAbrirFluxo(' + o.campaign_id + ')">Fluxo</button></div></div></article>';
  }

  function linhaHtml(p) {
    var pub = !!p.is_published;
    var end = pub ? '<a href="' + esc(p.public_url) + '" target="_blank" rel="noopener">/f/' + esc(p.slug) + ' ↗</a>' : '/f/' + esc(p.slug);
    return '<div class="pm-row" data-id="' + p.id + '"><div class="pm-row-main"><strong>' + esc(p.name) + (p.is_primary ? ' <span class="pm-tag">Principal</span>' : '') + '</strong>' +
      '<span>' + esc(p.campaign_name || 'Sem campanha') + ' · ' + end + '</span></div>' +
      '<span class="pm-pill ' + (pub ? 'live' : 'draft') + '">' + (pub ? 'Publicada' : 'Rascunho') + '</span>' +
      '<div class="pm-row-act"><button type="button" class="btn-secondary pm-sm" data-a="edit">Editar</button>' +
      (pub ? '<button type="button" class="btn-secondary pm-sm" data-a="copy">Copiar link</button><button type="button" class="btn-secondary pm-sm" data-a="unpublish">Despublicar</button>' : '') +
      '<button type="button" class="btn-secondary pm-sm pm-danger" data-a="delete">Excluir</button></div></div>';
  }

  // Busca as ofertas (upsell/downsell) de cada campanha.
  function carregarOfertas(campanhas) {
    return Promise.all(campanhas.map(function (c) {
      return window.apiFetch('../api/admin/offer-flow.php?workspace_id=' + ws() + '&campaign_id=' + c.id).then(function (d) {
        return ((d && d.status === 'success' && d.offers) || []).map(function (o) { o.campaign_id = c.id; o.campaign_title = c.title; return o; });
      }).catch(function () { return []; });
    })).then(function (listas) { return [].concat.apply([], listas); });
  }

  var lista = { ofertas: [], html: [], campanhas: [], geracao: 0 };

  function renderLista() {
    var q = ($('pages-search') && $('pages-search').value || '').toLowerCase();
    var camp = $('pages-campaign-filter') ? $('pages-campaign-filter').value : '';
    var stat = $('pages-status-filter') ? $('pages-status-filter').value : '';
    var ofertas = lista.ofertas.filter(function (o) {
      return (!q || (o.title + ' ' + (o.campaign_title || '')).toLowerCase().indexOf(q) >= 0) &&
        (!camp || (camp === 'none' ? false : String(o.campaign_id) === camp)) &&
        (!stat || (stat === 'published' ? o.is_published : !o.is_published));
    });
    var html = lista.html.filter(function (p) {
      return (!q || (p.name + ' ' + p.slug).toLowerCase().indexOf(q) >= 0) &&
        (!camp || (camp === 'none' ? !p.campaign_id : String(p.campaign_id) === camp)) &&
        (!stat || p.status === stat);
    });
    $('pages-manager-status').textContent = (ofertas.length + html.length) + ' página(s)';
    $('pm-ofertas').innerHTML = ofertas.length ? ofertas.map(cardOferta).join('') :
      '<div class="pm-empty">Nenhuma página pós-compra ainda. <button type="button" class="btn-primary pm-sm" onclick="abrirTelaSelecaoModelos(\'pages\')">+ Nova página</button></div>';
    var boxHtml = $('pm-html');
    boxHtml.innerHTML = html.length ? html.map(linhaHtml).join('') : '<div class="pm-empty">Nenhuma página em HTML.</div>';
    boxHtml.querySelectorAll('.pm-row').forEach(function (row) {
      var p = html.filter(function (x) { return String(x.id) === row.dataset.id; })[0];
      row.querySelectorAll('button[data-a]').forEach(function (b) { b.onclick = function () { acaoHtml(p, b.dataset.a); }; });
    });
    $('pm-html-sec').hidden = !lista.html.length;
  }

  function acaoHtml(p, a) {
    if (a === 'edit') { window.abrirPaginaElementor(p.id); return; }
    if (a === 'copy') { window.copiarValor(p.public_url); return; }
    if (a === 'delete' && !window.confirm('Excluir a página “' + p.name + '”? Esta ação não pode ser desfeita.')) return;
    if (a === 'unpublish' && !window.confirm('Retirar esta página do ar? O link dela fica indisponível.')) return;
    var url = '../api/admin/funnels.php?workspace_id=' + ws() + (a === 'delete' ? '&id=' + p.id : '');
    window.apiFetch(url, { method: a === 'delete' ? 'DELETE' : 'POST', body: a === 'delete' ? undefined : JSON.stringify({ workspace_id: ws(), id: p.id, action: a }) })
      .then(function (r) { if (r.status !== 'success') throw new Error(r.message || 'Não foi possível concluir.'); toast(r.message || 'Página atualizada.'); carregarLista(); })
      .catch(function (e) { toast(e.message, 'error'); });
  }

  function carregarLista() {
    var g = ++lista.geracao, w = ws(), status = $('pages-manager-status');
    if (!$('pm-ofertas')) return;
    status.textContent = 'Carregando páginas…';
    Promise.all([
      window.apiFetch('../api/admin/campaigns.php?workspace_id=' + w),
      window.apiFetch('../api/admin/funnels.php?summary=1&workspace_id=' + w)
    ]).then(function (r) {
      if (g !== lista.geracao || w !== ws()) return;
      if (!r[0] || r[0].status !== 'success') throw new Error('Não foi possível carregar as campanhas.');
      lista.campanhas = r[0].campaigns || [];
      lista.html = ((r[1] && r[1].funnels) || []).filter(function (p) { return !isPressel(p); });
      var sel = $('pages-campaign-filter'), antes = sel.value;
      sel.replaceChildren(new Option('Todas as campanhas', ''), new Option('Sem campanha', 'none'));
      lista.campanhas.forEach(function (c) { sel.add(new Option(c.title, String(c.id))); });
      sel.value = antes;
      return carregarOfertas(lista.campanhas).then(function (of) { if (g !== lista.geracao) return; lista.ofertas = of; renderLista(); });
    }).catch(function (e) { if (g === lista.geracao) status.textContent = e.message; });
  }

  /* ─── Páginas da campanha (aba Publicação) ─── */
  function carregarPaginasCampanha(id) {
    var box = $('campaign-pages-list'), w = ws();
    if (!box) return;
    box.innerHTML = '<p class="pm-muted">Carregando páginas…</p>';
    var c = { id: id, title: '' };
    var camp = (window.allCampaignsData || []).filter(function (x) { return x.id === id; })[0];
    if (camp) c.title = camp.title;
    carregarOfertas([c]).then(function (of) {
      if (window.selectedCampaignId !== id || ws() !== w) return;
      box.innerHTML = of.length ? '<div class="pm-items">' + of.map(cardOferta).join('') + '</div>' :
        '<div class="pm-empty">Nenhuma página nesta campanha ainda.</div>';
    });
  }


  /* ─── Resumo da campanha: lista curta das ofertas ─── */
  function renderCompacto(box, id) {
    var w = ws(), camp = (window.allCampaignsData || []).filter(function (x) { return x.id === id; })[0];
    carregarOfertas([{ id: id, title: camp ? camp.title : '' }]).then(function (of) {
      if (window.selectedCampaignId !== id || ws() !== w) return;
      if (!of.length) { box.innerHTML = '<div class="chart-empty-state">Nenhuma página nesta campanha ainda.</div>'; return; }
      box.innerHTML = of.map(function (o) {
        return '<div class="camp-page-row"><span class="pm-compact-prev">' + mini(o.layout) + '</span>' +
          '<span class="camp-page-name"><strong>' + esc(o.title) + '</strong><small>' + esc((ROTULO_PAPEL[o.role] || o.role) + ' · ' + (NOME_LAYOUT[o.layout] || o.layout) + ' · ' + brl(o.price)) + '</small></span>' +
          statusOferta(o) +
          '<button type="button" class="camp-page-edit" title="Editar" onclick="pmEditarOferta(' + o.id + ',' + id + ')"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg></button></div>';
      }).join('');
    });
  }
  window.pmRenderCompacto = renderCompacto;

  window.abrirTelaSelecaoModelos = abrir;
  window.voltarNovaPagina = voltar;
  window.pmSelecionar = function (id) { st.sel = id; marcar(); };
  window.pmTrocarCampanha = function (v) { st.campanha = Number(v) || null; $('pm-aviso').textContent = ''; };
  window.pmCriar = criar;
  window.pmEditarOferta = function (id, camp) { window.selectedCampaignId = camp; window.editingOfferId = id; window.navigate('offer-editor', { keepOffer: true }); };
  window.pmAbrirFluxo = function (camp) { window.selectedCampaignId = camp; window.navigate('flows'); if (window.trocarCampanhaFluxo) { var s = $('flow-campaign'); if (s) s.value = String(camp); window.trocarCampanhaFluxo(camp); } };
  window.carregarGerenciadorPaginas = carregarLista;
  window.filtrarPaginasGerenciador = renderLista;
  window.carregarPaginasCampanha = carregarPaginasCampanha;
  window.criarPaginaDaCampanha = function (id) { if (id) abrir('campaign', id); };
})(window, document);
