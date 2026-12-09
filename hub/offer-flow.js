/* ══════════════════════════════════════════════════════════════════
   CONSTRUTOR DO FLUXO DE OFERTAS (Hub → Fluxo de ofertas)
   Canvas com arrastar e soltar:
     Venda aprovada → Upsell 1 ──comprou──▶ Upsell 2 … ──▶ Números do comprador
                         └─não quis─▶ Downsell 1 ──segue──▶ próxima etapa
   • Arraste ofertas ou modelos da biblioteca para o canvas (ou clique numa vaga
     e depois na oferta). Arraste os blocos para reordenar; solte na biblioteca
     para tirar do fluxo.
   • Clique num bloco para editar nome, preço, números, modelo e cor na hora.
   Tudo é salvo sozinho (api/admin/offer-flow.php).
   ══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  var MODELOS = {
    vsl:        { nome: 'VSL em destaque', curto: 'VSL', cor: '#C6FF3D', fundo: '#0b0d10', icone: 'play' },
    stories:    { nome: 'Stories', curto: 'Stories', cor: '#FF3D7F', fundo: '#120a10', icone: 'phone' },
    roleta:     { nome: 'Roleta com vídeo', curto: 'Roleta', cor: '#C6FF3D', fundo: '#160a2c', icone: 'wheel' },
    raspadinha: { nome: 'Raspadinha com vídeo', curto: 'Raspadinha', cor: '#FFB020', fundo: '#0a1230', icone: 'ticket' },
    downsell:   { nome: 'Downsell com anel do tempo', curto: 'Downsell', cor: '#FF3D7F', fundo: '#1c0610', icone: 'clock' }
  };
  var ORDEM = ['vsl', 'stories', 'roleta', 'raspadinha', 'downsell'];
  var ICONES = {
    play: '<path d="M8 5v14l11-7z" fill="currentColor"/>',
    phone: '<rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18h2"/>',
    wheel: '<circle cx="12" cy="12" r="9"/><path d="M12 3v18M3 12h18M5.6 5.6l12.8 12.8M18.4 5.6 5.6 18.4"/>',
    ticket: '<path d="M3 8a2 2 0 0 0 0 4 2 2 0 0 1 0 4v2h18v-2a2 2 0 0 1 0-4 2 2 0 0 0 0-4V6H3z"/><path d="M9 6v14" stroke-dasharray="2 2"/>',
    clock: '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l3 2M9 2h6"/>'
  };
  var CORES = ['#C6FF3D', '#3DDC97', '#1764FF', '#8B5CF6', '#FF3D7F', '#FFB020', '#FF5C2B', '#EDEFF7'];

  // Geometria do canvas
  var W = 240, H = 168, X0 = 300, COL = 330, YU = 60, YD = 330, CAPW = 180, SX = 20;
  var CY = YU + H / 2;

  var st = {
    campanha: 0, flow: null, offers: [], max: 5, stats: {},
    sel: null, alvo: null, zoom: 1, px: 0, py: 0, salvando: false, pendente: false,
    undo: null, undoTimer: 0, arrastou: false, edit: null
  };

  function $(id) { return document.getElementById(id); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function moeda(n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function curto(n) { n = Number(n || 0); return n >= 10000 ? 'R$ ' + (n / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' mil' : moeda(n); }
  function oferta(id) { for (var i = 0; i < st.offers.length; i++) if (st.offers[i].id === id) return st.offers[i]; return null; }
  function ws() { return window.currentWsId || 1; }
  function toast(m, t) { if (window.showToast) window.showToast(m, t || 'success'); }
  function steps() { return st.flow ? st.flow.steps : []; }
  function usados() { var ids = []; steps().forEach(function (s) { ids.push(s.upsell); if (s.downsell) ids.push(s.downsell); }); return ids; }
  function nomeAlvo(a) {
    var p = a.split(':'), i = Number(p[1]);
    if (p[0] === 'ins') return i >= steps().length ? 'nova etapa ' + (i + 1) : 'nova etapa na posição ' + (i + 1);
    return (p[0] === 'up' ? 'Upsell ' : 'Downsell ') + (i + 1);
  }

  function thumb(layout, cor, grande) {
    var m = MODELOS[layout] || MODELOS.vsl;
    var c = /^#[0-9a-f]{6}$/i.test(cor || '') ? cor : m.cor;
    return '<span class="ofb-th' + (grande ? ' lg' : '') + '" style="--th-c:' + c + ';--th-bg:' + m.fundo + '"><span class="v"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' + ICONES[m.icone] + '</svg></span><span class="bar"></span><span class="bt"></span></span>';
  }

  /* ═════════════ Montagem da tela ═════════════ */
  function esqueleto() {
    var v = $('view-flows');
    if (!v || v.dataset.ofb) return;
    v.dataset.ofb = '1';
    v.innerHTML =
      '<div class="ofb-top"><div><h1>Fluxo de ofertas</h1><p>Arraste as ofertas para montar o caminho do comprador depois da compra.</p></div></div>' +
      '<div class="ofb-bar">' +
        '<select id="flow-campaign" aria-label="Campanha"></select>' +
        '<span class="ofb-switch live" id="ofb-ativo" role="switch" tabindex="0"><i></i><b>Fluxo no ar</b></span>' +
        '<span class="ofb-switch" id="ofb-norepeat" role="switch" tabindex="0" title="Reconhece o comprador pelo CPF (ou telefone)"><i></i><b>Nunca repetir oferta</b></span>' +
        '<span class="ofb-status" id="flow-save-status" role="status"></span><span class="ofb-sp"></span>' +
        '<button class="ofb-btn" id="ofb-testar" type="button">▶ Testar como comprador</button>' +
      '</div>' +
      '<div class="ofb-work" id="ofb-work">' +
        '<aside class="ofb-lib" id="ofb-lib"><div class="ofb-lib-h" id="ofb-lib-h"></div><div class="ofb-lib-body" id="ofb-lib-body"></div>' +
          '<div class="ofb-lib-foot" id="ofb-lib-foot">Arraste para o canvas. Para tirar um bloco do fluxo, arraste-o de volta para cá.</div></aside>' +
        '<div class="ofb-canvas" id="ofb-canvas"><div class="ofb-stage" id="ofb-stage"></div>' +
          '<div class="ofb-banner" id="ofb-banner"></div>' +
          '<div class="ofb-zoom"><button type="button" data-z="-" title="Diminuir">−</button><button type="button" data-z="fit" id="ofb-zl" title="Encaixar na tela">100%</button><button type="button" data-z="+" title="Aumentar">+</button></div>' +
          '<div class="ofb-help">Arraste o fundo para mover · Ctrl + rolagem para zoom</div>' +
        '</div>' +
        '<aside class="ofb-insp" id="ofb-insp"></aside>' +
        '<div class="ofb-undo" id="ofb-undo"><span id="ofb-undo-t"></span><button type="button" id="ofb-undo-b">Desfazer</button></div>' +
      '</div>';
    ligarEventos();
  }

  function popularCampanhas() {
    var sel = $('flow-campaign');
    var lista = window.allCampaignsData || [];
    var atual = st.campanha || window.selectedCampaignId || (lista[0] && lista[0].id) || 0;
    sel.innerHTML = lista.length ? '' : '<option value="">Nenhuma campanha</option>';
    lista.forEach(function (c) { var op = document.createElement('option'); op.value = c.id; op.textContent = c.title || ('Campanha ' + c.id); sel.appendChild(op); });
    if (atual) sel.value = String(atual);
    st.campanha = Number(sel.value) || 0;
  }

  window.carregarFluxoOfertas = function () {
    esqueleto();
    var go = function () { popularCampanhas(); carregar(true); };
    if ((window.allCampaignsData || []).length || typeof window.carregarCampanhas !== 'function') go();
    else window.carregarCampanhas().then(go);
  };
  window.trocarCampanhaFluxo = function (v) { st.campanha = Number(v) || 0; window.selectedCampaignId = st.campanha; fecharInsp(); carregar(true); };

  function carregar(encaixar) {
    var stage = $('ofb-stage');
    if (!st.campanha) { stage.innerHTML = ''; banner('Crie uma campanha para montar o fluxo de ofertas.', 'warn'); $('ofb-lib-body').innerHTML = ''; return; }
    banner('Carregando…');
    window.apiFetch('../api/admin/offer-flow.php?workspace_id=' + ws() + '&campaign_id=' + st.campanha).then(function (d) {
      if (d.status !== 'success') { banner(d.message || 'Não foi possível carregar o fluxo.', 'warn'); return; }
      st.flow = d.flow; st.offers = d.offers || []; st.max = d.max_steps || 5; st.comUrl = d.community_url || '';
      render(); if (encaixar) encaixarTela();
      carregarStats();
    }).catch(function () { banner('Erro de conexão.', 'warn'); });
  }

  function carregarStats() {
    var hoje = new Date(Date.now() - 3 * 3600e3).toISOString().slice(0, 10);
    var ini = new Date(Date.now() - 3 * 3600e3 - 29 * 864e5).toISOString().slice(0, 10);
    window.apiFetch('../api/admin/revenue.php?workspace_id=' + ws() + '&from=' + ini + '&to=' + hoje).then(function (d) {
      st.stats = {};
      if (d && d.status === 'success') (d.pages || []).forEach(function (p) { st.stats[p.offer_id] = p; });
      render();
    }).catch(function () {});
  }

  /* ═════════════ Salvar ═════════════ */
  function salvar() {
    if (!st.flow) return;
    if (st.salvando) { st.pendente = true; return; }
    st.salvando = true; status('Salvando…');
    var body = { workspace_id: ws(), campaign_id: st.campanha, steps: st.flow.steps, no_repeat: st.flow.no_repeat !== false, is_active: !!st.flow.is_active };
    window.apiFetch('../api/admin/offer-flow.php?action=save', { method: 'POST', body: JSON.stringify(body) }).then(function (d) {
      st.salvando = false;
      if (d.status !== 'success') { status(''); toast(d.message || 'Não foi possível salvar o fluxo.', 'error'); carregar(); return; }
      status('Salvo ✓');
      if (st.pendente) { st.pendente = false; salvar(); }
    }).catch(function () { st.salvando = false; status(''); toast('Erro de conexão ao salvar o fluxo.', 'error'); });
  }
  function status(t) { var el = $('flow-save-status'); if (el) el.textContent = t; }
  window.salvarFluxoOfertas = function () { salvar(); render(); };

  function mudar(fn, msgDesfazer) {
    var antes = JSON.stringify(st.flow.steps);
    fn(st.flow.steps);
    st.flow.steps = st.flow.steps.filter(function (s) { return s && s.upsell; });
    render(); salvar();
    if (msgDesfazer) mostrarDesfazer(msgDesfazer, antes);
  }
  function mostrarDesfazer(msg, antes) {
    st.undo = antes;
    $('ofb-undo-t').textContent = msg;
    $('ofb-undo').classList.add('show');
    clearTimeout(st.undoTimer);
    st.undoTimer = setTimeout(function () { $('ofb-undo').classList.remove('show'); st.undo = null; }, 6000);
  }

  /* ═════════════ Desenho ═════════════ */
  function banner(t, tipo) { var b = $('ofb-banner'); if (!b) return; b.textContent = t; b.className = 'ofb-banner' + (tipo ? ' ' + tipo : ''); b.style.display = t ? '' : 'none'; }

  function render() {
    if (!st.flow) return;
    renderBiblioteca();
    var s = steps(), n = s.length, h = '', lbl = '', paths = '';
    var endX = X0 + Math.max(n, 1) * COL;
    var stageW = endX + CAPW + 30, stageH = YD + H + 30;

    // Início
    h += '<div class="ofb-node cap start" style="left:' + SX + 'px;top:' + (CY - 36) + 'px"><span class="dot">✅</span><div><b>Venda aprovada</b><span>O comprador recebe o link</span></div></div>';
    var linha = function (d, cls, anim) { paths += '<path class="' + cls + '" d="' + d + '"/>' + (anim ? '<path class="' + cls + ' flow" d="' + d + '"/>' : ''); };
    var rotulo = function (x, y, t, cls) { lbl += '<span class="ofb-lbl ' + cls + '" style="left:' + x + 'px;top:' + y + 'px">' + t + '</span>'; };
    var mais = function (x, k, titulo) { if (n < st.max) h += '<button type="button" class="ofb-ins' + (st.alvo === 'ins:' + k ? ' alvo' : '') + '" data-drop="ins:' + k + '" style="left:' + x + 'px;top:' + CY + 'px" title="' + titulo + '">+</button>'; };

    linha('M' + (SX + CAPW) + ',' + CY + ' L' + X0 + ',' + CY, 'yes', !!st.flow.is_active);
    if (n) { rotulo((SX + CAPW + X0) / 2, CY - 24, 'abre', 'yes'); mais((SX + CAPW + X0) / 2, 0, 'Inserir etapa no início'); }

    if (!n) {
      h += '<div class="ofb-slot first' + (st.alvo === 'ins:0' ? ' alvo' : '') + '" data-drop="ins:0" style="left:' + X0 + 'px;top:' + YU + 'px"><span class="plus">+</span><b>Arraste a primeira oferta aqui</b><span>ou clique e escolha na biblioteca ao lado</span></div>';
      linha('M' + (X0 + W) + ',' + CY + ' L' + endX + ',' + CY, 'next', false);
    }

    s.forEach(function (etapa, i) {
      var x = X0 + i * COL, prox = i + 1 < n ? X0 + (i + 1) * COL : endX;
      h += noOferta(etapa.upsell, 'up:' + i, x, YU, 'Etapa ' + (i + 1));
      // comprou → próxima
      linha('M' + (x + W) + ',' + CY + ' L' + prox + ',' + CY, 'yes', !!st.flow.is_active);
      rotulo((x + W + prox) / 2, CY - 24, 'comprou', 'yes');
      mais((x + W + prox) / 2, i + 1, i + 1 < n ? 'Inserir etapa aqui' : 'Adicionar a etapa ' + (i + 2));
      // não quis → downsell
      var temDown = !!etapa.downsell;
      linha('M' + (x + W / 2) + ',' + (YU + H) + ' L' + (x + W / 2) + ',' + YD, 'no' + (temDown ? '' : ' off'), false);
      rotulo(x + W / 2, (YU + H + YD) / 2, 'não quis', 'no');
      if (temDown) {
        h += noOferta(etapa.downsell, 'down:' + i, x, YD, 'Downsell ' + (i + 1));
        var y1 = YD + H / 2, y2 = CY + 34;
        linha('M' + (x + W) + ',' + y1 + ' C' + (x + W + 70) + ',' + y1 + ' ' + (prox - 70) + ',' + y2 + ' ' + prox + ',' + y2, 'next', false);
        rotulo(x + W + 52, y1 - 14, 'segue', 'next');
      } else {
        h += '<div class="ofb-slot down' + (st.alvo === 'down:' + i ? ' alvo' : '') + '" data-drop="down:' + i + '" style="left:' + x + 'px;top:' + YD + 'px"><span class="plus">+</span><b>Downsell (opcional)</b><span>Oferta mais barata para quem disse não. Sem downsell, segue para a próxima etapa.</span></div>';
      }
    });

    // Fim: Comunidade VIP (página verde do grupo) ou os números do comprador
    var com = st.flow.community || {};
    if (com.enabled) h += '<div class="ofb-node cap end vip" data-com="1" style="left:' + endX + 'px;top:' + (CY - 36) + 'px"><span class="dot">👑</span><div><b>Comunidade VIP</b><span>' + (com.group_url ? 'Grupo do WhatsApp · editar' : 'Falta o link do grupo') + '</span></div></div>';
    else h += '<div class="ofb-node cap end" data-com="1" style="left:' + endX + 'px;top:' + (CY - 36) + 'px"><span class="dot">🎟️</span><div><b>Números do comprador</b><span>+ Comunidade VIP no final</span></div></div>';

    $('ofb-stage').style.width = stageW + 'px';
    $('ofb-stage').style.height = stageH + 'px';
    $('ofb-stage').innerHTML = '<svg class="ofb-lines" width="' + stageW + '" height="' + stageH + '">' + paths + '</svg>' + lbl + h;
    aplicarZoom();

    // Interruptores e aviso
    $('ofb-ativo').classList.toggle('on', !!st.flow.is_active);
    $('ofb-norepeat').classList.toggle('on', st.flow.no_repeat !== false);
    var rasc = s.some(function (e) { var o = oferta(e.upsell); return o && !o.is_published; });
    if (!n) banner('Comece arrastando uma oferta ou um modelo para o canvas.');
    else if (!st.flow.is_active) banner('Fluxo fora do ar: as vendas seguem com a oferta principal. Ligue "Fluxo no ar" quando estiver pronto.', 'warn');
    else if (rasc) banner('Atenção: ofertas em rascunho são puladas. Publique pelo painel do bloco.', 'warn');
    else banner('Fluxo no ar: novas vendas desta campanha seguem este caminho.', 'on');
    if (st.sel && usados().indexOf(st.sel) === -1) fecharInsp();
  }

  function noOferta(id, slot, x, y, tag) {
    var o = oferta(id);
    if (!o) return '<div class="ofb-slot" data-drop="' + slot + '" style="left:' + x + 'px;top:' + y + 'px"><b>Oferta removida</b><span>Solte outra oferta aqui</span></div>';
    var m = MODELOS[o.layout] || MODELOS.vsl;
    var chip = !o.is_published ? '<span class="ofb-chip warn">Rascunho</span>' : (o.pending ? '<span class="ofb-chip warn">Alterações não publicadas</span>' : '<span class="ofb-chip ok">No ar</span>');
    var sx = st.stats[o.id];
    var stat = sx ? '<span class="ofb-stat"><b>' + sx.sales + '</b> vendas · <b>' + curto(sx.revenue) + '</b></span>' : '<span class="ofb-stat">sem vendas em 30 dias</span>';
    return '<div class="ofb-node offer' + (slot[0] === 'd' ? ' down' : '') + (st.sel === o.id ? ' sel' : '') + '" data-drop="' + slot + '" data-drag="node" data-slot="' + slot + '" data-id="' + o.id + '" style="left:' + x + 'px;top:' + y + 'px">' +
      '<span class="tag">' + esc(tag) + '</span>' +
      '<div class="tools"><button type="button" data-t="editar" title="Editar">✎</button>' + (o.is_published ? '<button type="button" data-t="ver" title="Ver página">↗</button>' : '') + '<button type="button" data-t="tirar" title="Tirar do fluxo">✕</button></div>' +
      '<div class="row">' + thumb(o.layout, o.color, true) + '<div style="min-width:0;flex:1;padding-top:10px"><div class="mdl">' + esc(m.nome) + '</div><h4>' + esc(o.title) + '</h4>' +
      '<div class="pr">' + moeda(o.price) + ' <small>· +' + Number(o.quota_count || 0).toLocaleString('pt-BR') + ' números</small></div></div></div>' +
      '<div class="ft">' + chip + stat + '</div></div>';
  }

  function renderBiblioteca() {
    var h = $('ofb-lib-h');
    if (st.alvo) {
      h.className = 'ofb-lib-h alvo';
      h.innerHTML = '<b>Escolha para: ' + esc(nomeAlvo(st.alvo)) + '</b><span>Clique numa oferta ou num modelo · <a href="#" data-cancelar-alvo style="color:inherit">cancelar</a></span>';
    } else {
      h.className = 'ofb-lib-h';
      h.innerHTML = '<b>Biblioteca</b><span>Arraste para o canvas ou clique numa vaga</span>';
    }
    var em = usados();
    var mods = ORDEM.map(function (k) {
      var m = MODELOS[k];
      return '<div class="ofb-model" data-drag="model" data-layout="' + k + '" title="Criar oferta nova: ' + esc(m.nome) + '">' + thumb(k, m.cor) + '<b>' + esc(m.curto) + '</b></div>';
    }).join('');
    var lista = st.offers.slice().sort(function (a, b) { return (em.indexOf(a.id) > -1) - (em.indexOf(b.id) > -1); }).map(function (o) {
      var no = em.indexOf(o.id) > -1;
      return '<div class="ofb-item' + (no ? ' usado' : '') + '"' + (no ? '' : ' data-drag="offer"') + ' data-id="' + o.id + '">' + thumb(o.layout, o.color) +
        '<div style="min-width:0"><b>' + esc(o.title) + '</b><span>' + moeda(o.price) + ' · ' + (o.role === 'downsell' ? 'downsell' : 'upsell') + (o.is_published ? '' : ' · rascunho') + '</span>' + (no ? '<em>no fluxo</em>' : '') + '</div></div>';
    }).join('');
    $('ofb-lib-body').innerHTML = '<div class="ofb-sec"><span>Criar do modelo</span></div><div class="ofb-models">' + mods + '</div>' +
      '<div class="ofb-sec"><span>Ofertas da campanha</span><span>' + st.offers.length + '</span></div><div class="ofb-items">' + (lista || '<p class="ofb-note">Nenhuma oferta ainda. Arraste um modelo para criar.</p>') + '</div>';
  }

  /* ═════════════ Zoom e movimento ═════════════ */
  function aplicarZoom() {
    var s = $('ofb-stage'); if (!s) return;
    s.style.transform = 'translate(' + st.px + 'px,' + st.py + 'px) scale(' + st.zoom + ')';
    $('ofb-zl').textContent = Math.round(st.zoom * 100) + '%';
  }
  function encaixarTela() {
    var c = $('ofb-canvas'), s = $('ofb-stage'); if (!c || !s) return;
    var cw = c.clientWidth, ch = c.clientHeight, sw = s.offsetWidth, sh = s.offsetHeight;
    if (!cw || !sw) return;
    st.zoom = Math.max(0.72, Math.min(1, (cw - 40) / sw, (ch - 70) / sh));
    st.px = Math.max(16, (cw - sw * st.zoom) / 2);
    st.py = Math.max(60, (ch - sh * st.zoom) / 2 + 14);
    aplicarZoom();
  }
  function zoomEm(f, cx, cy) {
    var c = $('ofb-canvas').getBoundingClientRect();
    cx = cx == null ? c.width / 2 : cx - c.left; cy = cy == null ? c.height / 2 : cy - c.top;
    var nz = Math.max(0.35, Math.min(1.6, st.zoom * f));
    st.px = cx - (cx - st.px) * (nz / st.zoom); st.py = cy - (cy - st.py) * (nz / st.zoom); st.zoom = nz;
    aplicarZoom();
  }

  /* ═════════════ Ações no fluxo ═════════════ */
  function colocar(id, alvo) {
    var p = alvo.split(':'), i = Number(p[1]), tipo = p[0];
    if (usados().indexOf(id) > -1) { toast('Essa oferta já está no fluxo.', 'error'); return; }
    if (tipo === 'ins' && steps().length >= st.max) { toast('O fluxo vai até ' + st.max + ' etapas.', 'error'); return; }
    var antiga = tipo === 'up' ? (steps()[i] || {}).upsell : tipo === 'down' ? (steps()[i] || {}).downsell : null;
    mudar(function (s) {
      if (tipo === 'ins') s.splice(i, 0, { upsell: id, downsell: null });
      else if (tipo === 'up' && s[i]) s[i].upsell = id;
      else if (tipo === 'down' && s[i]) s[i].downsell = id;
    }, antiga ? 'Oferta trocada' : null);
    st.alvo = null; selecionar(id);
  }

  function mover(origem, alvo) {
    if (origem === alvo) return;
    var o = origem.split(':'), a = alvo.split(':'), j = Number(o[1]), i = Number(a[1]);
    var msg = null, antes = JSON.stringify(st.flow.steps);
    mudar(function (s) {
      if (alvo === 'lib') {
        if (o[0] === 'up') { s.splice(j, 1); msg = 'Etapa ' + (j + 1) + ' tirada do fluxo'; }
        else { s[j].downsell = null; msg = 'Downsell tirado do fluxo'; }
        return;
      }
      if (o[0] === 'up') {
        if (a[0] === 'ins') { if (i === j || i === j + 1) return; var e = s.splice(j, 1)[0]; s.splice(i > j ? i - 1 : i, 0, e); return; }
        if (a[0] === 'up') { var t = s[i]; s[i] = s[j]; s[j] = t; return; }
        if (a[0] === 'down') {
          if (i === j) { if (s[j].downsell) { var tt = s[j].upsell; s[j].upsell = s[j].downsell; s[j].downsell = tt; } return; }
          var up = s[j].upsell, alvoDown = s[i].downsell;
          s[i].downsell = up;
          if (alvoDown) s[j].upsell = alvoDown;
          else if (s[j].downsell) { s[j].upsell = s[j].downsell; s[j].downsell = null; }
          else { s[j] = null; msg = 'A etapa ' + (j + 1) + ' ficou vazia e saiu do fluxo'; }
          return;
        }
      } else {
        var down = s[j].downsell;
        if (a[0] === 'down') { var t2 = s[i].downsell; s[i].downsell = down; s[j].downsell = t2 || null; return; }
        if (a[0] === 'up') { var u = s[i].upsell; s[i].upsell = down; s[j].downsell = u; return; }
        if (a[0] === 'ins') { s[j].downsell = null; s.splice(i, 0, { upsell: down, downsell: null }); return; }
      }
    }, null);
    if (msg) mostrarDesfazer(msg, antes);
  }

  function criarDeModelo(layout, alvo) {
    var role = alvo.indexOf('down:') === 0 ? 'downsell' : 'upsell';
    if (alvo.indexOf('ins:') === 0 && steps().length >= st.max) { toast('O fluxo vai até ' + st.max + ' etapas.', 'error'); return; }
    status('Criando oferta…');
    window.apiFetch('../api/admin/offer-flow.php?action=create_offer', { method: 'POST', body: JSON.stringify({ workspace_id: ws(), campaign_id: st.campanha, role: role, layout: layout }) }).then(function (d) {
      status('');
      if (d.status !== 'success' || !d.offer) { toast(d.message || 'Não foi possível criar a oferta.', 'error'); return; }
      st.offers.push(d.offer);
      colocar(d.offer.id, alvo);
      abrirInsp(d.offer.id);
      toast('Oferta criada. Ajuste nome e preço e publique.');
    }).catch(function () { status(''); toast('Erro de conexão.', 'error'); });
  }

  /* ═════════════ Painel de edição ═════════════ */
  function selecionar(id) { st.sel = id; document.querySelectorAll('#ofb-stage .ofb-node.offer').forEach(function (n) { n.classList.toggle('sel', Number(n.dataset.id) === id); }); }
  function fecharInsp() { st.sel = null; st.edit = null; var p = $('ofb-insp'); if (p) p.classList.remove('open'); selecionar(null); }

  function abrirInsp(id) {
    var o = oferta(id); if (!o) return;
    selecionar(id);
    st.edit = { id: id, title: o.title, price: o.price, quota_count: o.quota_count, layout: o.layout, cta_bg: /^#[0-9a-f]{6}$/i.test(o.color || '') ? o.color : MODELOS[o.layout].cor };
    var onde = '';
    steps().forEach(function (s, i) { if (s.upsell === id) onde = 'Upsell da etapa ' + (i + 1); if (s.downsell === id) onde = 'Downsell da etapa ' + (i + 1); });
    var semVideo = !o.has_video && (o.layout === 'roleta' || o.layout === 'raspadinha');
    $('ofb-insp').innerHTML =
      '<div class="ofb-insp-h"><div><small>' + esc(onde || 'Oferta') + '</small><b>Editar oferta</b></div><button class="ofb-btn ghost" type="button" data-i="fechar">✕</button></div>' +
      '<div class="ofb-insp-b">' +
        (!o.is_published ? '<div class="ofb-note warn">Rascunho: o fluxo pula esta oferta até você publicar.</div>' : o.pending ? '<div class="ofb-note warn">Há alterações salvas que ainda não estão na página. Clique em Publicar.</div>' : '') +
        '<label>Nome da oferta<input type="text" id="ofb-e-title" maxlength="120" value="' + esc(st.edit.title) + '"></label>' +
        '<div class="ofb-g2"><label>Preço (R$)<input type="number" id="ofb-e-price" min="1" step="0.01" value="' + st.edit.price + '"></label>' +
        '<label>Números extras<input type="number" id="ofb-e-q" min="1" step="1" value="' + st.edit.quota_count + '"></label></div>' +
        '<label>Modelo da página<div class="ofb-pick" id="ofb-e-layout">' + ORDEM.map(function (k) {
          return '<button type="button" data-l="' + k + '" class="' + (st.edit.layout === k ? 'on' : '') + '">' + thumb(k, st.edit.cta_bg) + MODELOS[k].curto + '</button>';
        }).join('') + '</div></label>' +
        '<label>Cor do botão<div class="ofb-colors" id="ofb-e-cor">' + CORES.map(function (c) {
          return '<button type="button" data-c="' + c + '" class="' + (st.edit.cta_bg.toUpperCase() === c ? 'on' : '') + '" style="background:' + c + '" title="' + c + '"></button>';
        }).join('') + '<input type="color" id="ofb-e-cor-livre" value="' + st.edit.cta_bg + '" title="Outra cor"></div></label>' +
        (semVideo ? '<div class="ofb-note">Sem vídeo: a ' + (o.layout === 'roleta' ? 'roleta' : 'raspadinha') + ' abre direto. Coloque o vídeo da VTurb no editor completo.</div>' : '') +
        '<div class="ofb-note">Vídeo, textos, tempo e detalhes visuais ficam no editor completo.</div>' +
      '</div>' +
      '<div class="ofb-insp-f">' +
        '<button class="ofb-btn pri" type="button" data-i="publicar">' + (o.is_published ? 'Publicar alterações' : 'Publicar oferta') + '</button>' +
        '<div class="ofb-g2"><button class="ofb-btn" type="button" data-i="rascunho">Salvar rascunho</button><button class="ofb-btn" type="button" data-i="editor">Editor completo</button></div>' +
        '<div class="ofb-g2">' + (o.is_published ? '<a class="ofb-btn" href="' + esc(o.public_url) + '" target="_blank" rel="noopener">Ver página ↗</a>' : '<span></span>') + '<button class="ofb-btn danger" type="button" data-i="tirar">Tirar do fluxo</button></div>' +
      '</div>';
    $('ofb-insp').classList.add('open');
    mostrarNo(id);
  }

  // Move o canvas para o bloco não ficar escondido atrás do painel de edição.
  function mostrarNo(id) {
    var no = document.querySelector('#ofb-stage .ofb-node.offer[data-id="' + id + '"]'), c = $('ofb-canvas');
    if (!no || !c) return;
    var livre = c.clientWidth - ($('ofb-insp').offsetWidth || 340) - 24;
    var dir = st.px + (no.offsetLeft + W) * st.zoom, esq = st.px + no.offsetLeft * st.zoom;
    if (dir > livre) st.px -= dir - livre;
    else if (esq < 16) st.px += 16 - esq;
    $('ofb-stage').style.transition = 'transform .25s';
    aplicarZoom();
    setTimeout(function () { $('ofb-stage').style.transition = ''; }, 300);
  }

  function salvarEdicao(publicar) {
    var e = st.edit; if (!e) return;
    e.title = $('ofb-e-title').value; e.price = $('ofb-e-price').value; e.quota_count = $('ofb-e-q').value;
    var btn = document.querySelector('#ofb-insp [data-i="' + (publicar ? 'publicar' : 'rascunho') + '"]');
    if (btn) { btn.disabled = true; btn.textContent = publicar ? 'Publicando…' : 'Salvando…'; }
    var body = { workspace_id: ws(), campaign_id: st.campanha, offer_id: e.id, title: e.title, price: e.price, quota_count: e.quota_count, layout: e.layout, cta_bg: e.cta_bg, publish: !!publicar };
    window.apiFetch('../api/admin/offer-flow.php?action=quick_edit', { method: 'POST', body: JSON.stringify(body) }).then(function (d) {
      if (d.status !== 'success' || !d.offer) { toast(d.message || 'Não foi possível salvar.', 'error'); abrirInsp(e.id); return; }
      for (var i = 0; i < st.offers.length; i++) if (st.offers[i].id === d.offer.id) st.offers[i] = d.offer;
      toast(d.message || 'Salvo.');
      render(); abrirInsp(d.offer.id);
    }).catch(function () { toast('Erro de conexão.', 'error'); abrirInsp(e.id); });
  }

  /* ═════════════ Comunidade VIP (fim do fluxo) ═════════════ */
  function abrirComunidade() {
    selecionar(null); st.sel = null; st.edit = null;
    var c = Object.assign({ enabled: false, group_url: '', group_name: 'Grupo VIP', headline: '{nome}, você ganhou acesso ao Grupo VIP!', intro: 'Entre grátis e participe de um sorteio especial.',
      prize_label: 'Sorteio gratuito', prize: 'iPhone 18 Pro Max', badge: 'Participação grátis', subtitle: 'Basta entrar no grupo para participar.', button: 'Entrar no grupo VIP',
      cta_note: 'Entrada gratuita. Sem compra adicional.', footer: 'Acompanhe as informações do sorteio no grupo.', image_note: 'Imagem ilustrativa', members: 0, timer_minutes: 0, image_url: '/assets/grupo-vip-premio.jpg', auto_seconds: 0 }, st.flow.community || {});
    var campo = function (id, rot, v, extra) { return '<label>' + rot + '<input type="text" id="ofb-c-' + id + '" value="' + esc(v) + '"' + (extra || '') + '></label>'; };
    $('ofb-insp').innerHTML =
      '<div class="ofb-insp-h"><div><small>Depois da última oferta</small><b>Comunidade VIP</b></div><button class="ofb-btn ghost" type="button" data-c-act="fechar">✕</button></div>' +
      '<div class="ofb-insp-b">' +
        '<label class="ofb-check"><input type="checkbox" id="ofb-c-enabled"' + (c.enabled ? ' checked' : '') + '> <span><b>Ligar a página da Comunidade VIP</b><br>Pagou ou recusou a última oferta: o comprador cai na página verde e entra no grupo.</span></label>' +
        campo('group_url', 'Link do grupo (WhatsApp)', c.group_url, ' placeholder="https://chat.whatsapp.com/..."') +
        campo('group_name', 'Nome do grupo (aparece no topo e em destaque no título)', c.group_name, ' maxlength="80"') +
        campo('headline', 'Título ({nome} = nome do comprador)', c.headline, ' maxlength="160"') +
        campo('intro', 'Frase abaixo do título', c.intro, ' maxlength="160"') +
        '<div class="ofb-g2">' + campo('prize_label', 'Selo acima do prêmio', c.prize_label, ' maxlength="80"') + campo('prize', 'Prêmio', c.prize, ' maxlength="80"') + '</div>' +
        '<div class="ofb-g2">' + campo('badge', 'Etiqueta verde', c.badge, ' maxlength="60"') + campo('button', 'Texto do botão', c.button, ' maxlength="60"') + '</div>' +
        campo('subtitle', 'Frase acima do botão', c.subtitle, ' maxlength="220"') +
        campo('cta_note', 'Frase abaixo do botão', c.cta_note, ' maxlength="120"') +
        campo('footer', 'Rodapé', c.footer, ' maxlength="160"') +
        '<label>Convite expira em (min, 0 = sem contagem)<input type="number" id="ofb-c-timer_minutes" min="0" max="120" value="' + Number(c.timer_minutes || 0) + '"></label>' +
        '<div class="ofb-g2">' + campo('image_url', 'Foto do prêmio (link da Mídia)', c.image_url, ' placeholder="/uploads/... ou https://..."') + campo('image_note', 'Texto sob a foto', c.image_note, ' maxlength="60"') + '</div>' +
        '<label>Ir para o grupo sozinho depois de (s, 0 = só pelo botão)<input type="number" id="ofb-c-auto_seconds" min="0" max="60" value="' + Number(c.auto_seconds || 0) + '"></label>' +
      '</div>' +
      '<div class="ofb-insp-f"><button class="ofb-btn pri" type="button" data-c-act="salvar">Salvar Comunidade VIP</button>' +
        '<div class="ofb-g2"><a class="ofb-btn" target="_blank" rel="noopener" href="' + esc(st.comUrl || '../community.php?modelo=1') + '">Ver página ↗</a><a class="ofb-btn" target="_blank" rel="noopener" href="../community.php?modelo=1&nome=Maria">Ver modelo ↗</a></div></div>';
    $('ofb-insp').classList.add('open');
  }
  function salvarComunidade() {
    var v = function (k) { var el = $('ofb-c-' + k); return el ? (el.type === 'checkbox' ? el.checked : el.value) : ''; };
    var com = {}; ['enabled', 'group_url', 'group_name', 'headline', 'intro', 'prize_label', 'prize', 'badge', 'subtitle', 'button', 'cta_note', 'footer', 'image_note', 'timer_minutes', 'image_url', 'auto_seconds'].forEach(function (k) { com[k] = v(k); });
    if (com.enabled && !/^https:\/\//i.test(String(com.group_url).trim())) { toast('Coloque o link do grupo (começa com https://).', 'error'); return; }
    var btn = document.querySelector('#ofb-insp [data-c-act="salvar"]'); if (btn) { btn.disabled = true; btn.textContent = 'Salvando…'; }
    var body = { workspace_id: ws(), campaign_id: st.campanha, steps: st.flow.steps, no_repeat: st.flow.no_repeat !== false, is_active: !!st.flow.is_active, community: com };
    window.apiFetch('../api/admin/offer-flow.php?action=save', { method: 'POST', body: JSON.stringify(body) }).then(function (d) {
      if (d.status !== 'success') { toast(d.message || 'Não foi possível salvar.', 'error'); abrirComunidade(); return; }
      st.flow.community = (d.flow && d.flow.community) || com; st.flow.community_slug = d.flow && d.flow.community_slug; st.comUrl = d.community_url || st.comUrl;
      toast(com.enabled ? 'Grupo VIP salvo e ligado no fim do fluxo.' : 'Grupo VIP salvo (desligado).');
      render(); abrirComunidade();
    }).catch(function () { toast('Erro de conexão.', 'error'); abrirComunidade(); });
  }

  function slotDe(id) {
    var r = null;
    steps().forEach(function (s, i) { if (s.upsell === id) r = 'up:' + i; if (s.downsell === id) r = 'down:' + i; });
    return r;
  }

  /* ═════════════ Eventos ═════════════ */
  function ligarEventos() {
    var work = $('ofb-work'), canvas = $('ofb-canvas');
    $('flow-campaign').onchange = function () { window.trocarCampanhaFluxo(this.value); };
    var alternar = function (id, chave) {
      var el = $(id);
      var fn = function () {
        if (!st.flow) return;
        if (chave === 'is_active') st.flow.is_active = !st.flow.is_active;
        else st.flow.no_repeat = st.flow.no_repeat === false;
        render(); salvar();
        if (chave === 'is_active') toast(st.flow.is_active ? 'Fluxo no ar.' : 'Fluxo fora do ar.');
      };
      el.onclick = fn;
      el.onkeydown = function (ev) { if (ev.key === ' ' || ev.key === 'Enter') { ev.preventDefault(); fn(); } };
    };
    alternar('ofb-ativo', 'is_active');
    alternar('ofb-norepeat', 'no_repeat');
    $('ofb-testar').onclick = function () {
      var s = steps()[0], o = s && oferta(s.upsell);
      if (!o) return toast('Coloque uma oferta na etapa 1 primeiro.', 'error');
      if (!o.is_published) return toast('Publique a oferta da etapa 1 para testar.', 'error');
      window.open(o.public_url, '_blank', 'noopener');
    };
    $('ofb-undo-b').onclick = function () {
      if (!st.undo) return;
      st.flow.steps = JSON.parse(st.undo); st.undo = null;
      $('ofb-undo').classList.remove('show');
      render(); salvar();
    };

    // Zoom
    work.querySelector('.ofb-zoom').addEventListener('click', function (e) {
      var b = e.target.closest('[data-z]'); if (!b) return;
      if (b.dataset.z === 'fit') encaixarTela(); else zoomEm(b.dataset.z === '+' ? 1.15 : 1 / 1.15);
    });
    canvas.addEventListener('wheel', function (e) {
      e.preventDefault();
      if (e.ctrlKey || e.metaKey) zoomEm(e.deltaY < 0 ? 1.08 : 1 / 1.08, e.clientX, e.clientY);
      else { st.px -= e.deltaX; st.py -= e.deltaY; aplicarZoom(); }
    }, { passive: false });
    window.addEventListener('resize', function () { if ($('view-flows') && $('view-flows').classList.contains('active')) encaixarTela(); });

    // Cliques
    work.addEventListener('click', function (e) {
      if (st.arrastou) { st.arrastou = false; return; }
      var t = e.target;
      if (t.closest('[data-cancelar-alvo]')) { e.preventDefault(); st.alvo = null; render(); return; }
      var tool = t.closest('.ofb-node [data-t]');
      if (tool) {
        var id = Number(tool.closest('.ofb-node').dataset.id), acao = tool.dataset.t;
        if (acao === 'editar') abrirInsp(id);
        if (acao === 'ver') window.open(oferta(id).public_url, '_blank', 'noopener');
        if (acao === 'tirar') mover(tool.closest('.ofb-node').dataset.slot, 'lib');
        return;
      }
      if (t.closest('[data-com]')) { abrirComunidade(); return; }
      var cb = t.closest('#ofb-insp [data-c-act]');
      if (cb) { if (cb.dataset.cAct === 'salvar') salvarComunidade(); if (cb.dataset.cAct === 'fechar') fecharInsp(); return; }
      var node = t.closest('.ofb-node.offer');
      if (node) { abrirInsp(Number(node.dataset.id)); return; }
      var vaga = t.closest('.ofb-slot[data-drop], .ofb-ins[data-drop]');
      if (vaga) { st.alvo = st.alvo === vaga.dataset.drop ? null : vaga.dataset.drop; render(); return; }
      var item = t.closest('.ofb-item[data-drag]');
      if (item) { colocar(Number(item.dataset.id), st.alvo || 'ins:' + steps().length); return; }
      var mod = t.closest('.ofb-model');
      if (mod) { criarDeModelo(mod.dataset.layout, st.alvo || 'ins:' + steps().length); return; }
      var ip = t.closest('#ofb-insp [data-i]');
      if (ip) {
        var a = ip.dataset.i;
        if (a === 'fechar') fecharInsp();
        if (a === 'publicar') salvarEdicao(true);
        if (a === 'rascunho') salvarEdicao(false);
        if (a === 'editor') { window.editingOfferId = st.edit.id; window.selectedCampaignId = st.campanha; window.navigate('offer-editor', { keepOffer: true }); }
        if (a === 'tirar') { var sl = slotDe(st.edit.id); if (sl) mover(sl, 'lib'); fecharInsp(); }
        return;
      }
      var lay = t.closest('#ofb-e-layout [data-l]');
      if (lay) { st.edit.layout = lay.dataset.l; document.querySelectorAll('#ofb-e-layout button').forEach(function (b) { b.classList.toggle('on', b === lay); }); return; }
      var cor = t.closest('#ofb-e-cor [data-c]');
      if (cor) { definirCor(cor.dataset.c); return; }
      if (t === canvas || t.id === 'ofb-stage' || t.closest('svg.ofb-lines')) { if (st.alvo) { st.alvo = null; render(); } fecharInsp(); }
    });
    work.addEventListener('input', function (e) { if (e.target.id === 'ofb-e-cor-livre') definirCor(e.target.value); });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape' || !$('view-flows') || !$('view-flows').classList.contains('active')) return;
      if (st.alvo) { st.alvo = null; render(); } else fecharInsp();
    });

    // Arrastar (mouse e toque) e mover o canvas
    var drag = null;
    work.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || e.target.closest('button, input, a, select, .ofb-insp')) return;
      var src = e.target.closest('[data-drag]');
      if (src) {
        drag = { el: src, tipo: src.dataset.drag, x: e.clientX, y: e.clientY, on: false, alvo: null, pid: e.pointerId };
        return;
      }
      if (e.target === canvas || e.target.id === 'ofb-stage' || e.target.closest('svg.ofb-lines')) {
        drag = { pan: true, x: e.clientX, y: e.clientY, px: st.px, py: st.py, on: false, pid: e.pointerId };
      }
    });
    window.addEventListener('pointermove', function (e) {
      if (!drag || e.pointerId !== drag.pid) return;
      var dx = e.clientX - drag.x, dy = e.clientY - drag.y;
      if (drag.pan) {
        if (!drag.on && Math.abs(dx) + Math.abs(dy) > 4) { drag.on = true; canvas.classList.add('panning'); }
        if (drag.on) { st.px = drag.px + dx; st.py = drag.py + dy; aplicarZoom(); }
        return;
      }
      if (!drag.on) {
        if (Math.abs(dx) + Math.abs(dy) < 7) return;
        drag.on = true;
        work.classList.add('dragging');
        if (drag.tipo === 'node') { drag.el.classList.add('lift'); $('ofb-lib').classList.add('drop-out'); $('ofb-lib-foot').textContent = 'Solte aqui para tirar do fluxo'; }
        drag.ghost = fantasma(drag);
        document.body.appendChild(drag.ghost);
      }
      drag.ghost.style.left = (e.clientX + 12) + 'px';
      drag.ghost.style.top = (e.clientY + 8) + 'px';
      var sob = document.elementFromPoint(e.clientX, e.clientY);
      var alvo = null, el = null;
      if (sob) {
        el = sob.closest('#ofb-work [data-drop]');
        if (el && !(drag.tipo === 'node' && el === drag.el)) alvo = el.dataset.drop;
        else if (drag.tipo === 'node' && sob.closest('#ofb-lib')) alvo = 'lib';
        // Modelos e ofertas novas só entram em vagas, na posição de inserir ou trocando um bloco.
      }
      document.querySelectorAll('#ofb-work .hot').forEach(function (h) { h.classList.remove('hot'); });
      if (alvo && alvo !== 'lib' && el) el.classList.add('hot');
      drag.alvo = alvo;
    });
    window.addEventListener('pointerup', function (e) {
      if (!drag || e.pointerId !== drag.pid) return;
      var d = drag; drag = null;
      canvas.classList.remove('panning');
      if (!d.on) return;
      st.arrastou = true; setTimeout(function () { st.arrastou = false; }, 50);
      if (d.pan) return;
      work.classList.remove('dragging');
      if (d.ghost) d.ghost.remove();
      $('ofb-lib').classList.remove('drop-out');
      $('ofb-lib-foot').textContent = 'Arraste para o canvas. Para tirar um bloco do fluxo, arraste-o de volta para cá.';
      document.querySelectorAll('#ofb-work .hot, #ofb-work .lift').forEach(function (h) { h.classList.remove('hot', 'lift'); });
      if (!d.alvo) return;
      if (d.tipo === 'node') mover(d.el.dataset.slot, d.alvo);
      else if (d.alvo !== 'lib' && d.tipo === 'offer') colocar(Number(d.el.dataset.id), d.alvo);
      else if (d.alvo !== 'lib' && d.tipo === 'model') criarDeModelo(d.el.dataset.layout, d.alvo);
    });
  }

  function definirCor(c) {
    if (!st.edit || !/^#[0-9a-f]{6}$/i.test(c)) return;
    st.edit.cta_bg = c;
    document.querySelectorAll('#ofb-e-cor [data-c]').forEach(function (b) { b.classList.toggle('on', b.dataset.c.toUpperCase() === c.toUpperCase()); });
    document.querySelectorAll('#ofb-e-layout .ofb-th').forEach(function (t) { t.style.setProperty('--th-c', c); });
  }

  function fantasma(d) {
    var g = document.createElement('div');
    g.className = 'ofb-ghost';
    if (d.tipo === 'model') { var k = d.el.dataset.layout; g.innerHTML = thumb(k, MODELOS[k].cor) + '<span>Nova: ' + esc(MODELOS[k].nome) + '</span>'; }
    else { var o = oferta(Number(d.el.dataset.id)) || {}; g.innerHTML = thumb(o.layout, o.color) + '<span>' + esc(o.title || 'Oferta') + '</span>'; }
    return g;
  }
})();
