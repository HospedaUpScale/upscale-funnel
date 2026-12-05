/* ══════════════════════════════════════════════════════════════════
   FLUXO DE OFERTAS (Hub → Fluxo de ofertas)
   Etapas em sequência: Upsell N ──comprou──▶ próxima etapa
                                 └─não quis─▶ Downsell N ──▶ próxima etapa
   Cada mudança é salva na hora (api/admin/offer-flow.php).
   ══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  var MODELOS = {
    vsl:        { nome: 'VSL em destaque', desc: 'Vídeo grande + números subindo', cor: '#C6FF3D', fundo: '#0b0d10', icone: 'play' },
    stories:    { nome: 'Stories', desc: 'Vídeo em tela cheia', cor: '#FF3D7F', fundo: '#120a10', icone: 'phone' },
    roleta:     { nome: 'Roleta com vídeo', desc: 'Vídeo vira bolinha e libera a roleta', cor: '#C6FF3D', fundo: '#160a2c', icone: 'wheel' },
    raspadinha: { nome: 'Raspadinha com vídeo', desc: 'Vídeo vira bolinha e libera a raspadinha', cor: '#FFB020', fundo: '#0a1230', icone: 'ticket' },
    downsell:   { nome: 'Downsell com anel do tempo', desc: 'Valor menor, tempo correndo', cor: '#FF3D7F', fundo: '#1c0610', icone: 'clock' },
    classico:   { nome: 'Clássico', desc: 'Visual antigo', cor: '#1764FF', fundo: '#06152d', icone: 'play' }
  };
  var ICONES = {
    play: '<path d="M8 5v14l11-7z"/>',
    phone: '<rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18h2"/>',
    wheel: '<circle cx="12" cy="12" r="9"/><path d="M12 3v18M3 12h18M5.6 5.6l12.8 12.8M18.4 5.6 5.6 18.4"/>',
    ticket: '<path d="M3 8a2 2 0 0 0 0 4v0a2 2 0 0 1 0 4v2h18v-2a2 2 0 0 1 0-4 2 2 0 0 0 0-4V6H3z"/><path d="M9 6v14" stroke-dasharray="2 2"/>',
    clock: '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l3 2M9 2h6"/>'
  };

  var st = { campanha: 0, flow: null, offers: [], max: 5, salvando: false, pendente: false, escolha: null };
  function $(id) { return document.getElementById(id); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function moeda(n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function oferta(id) { return st.offers.find(function (o) { return o.id === id; }) || null; }
  function ws() { return window.currentWsId || 1; }

  function popularCampanhas() {
    var sel = $('flow-campaign');
    if (!sel) return;
    var lista = window.allCampaignsData || [];
    var atual = st.campanha || window.selectedCampaignId || (lista[0] && lista[0].id) || 0;
    sel.innerHTML = lista.length ? '' : '<option value="">Nenhuma campanha</option>';
    lista.forEach(function (c) { var op = document.createElement('option'); op.value = c.id; op.textContent = c.title || ('Campanha ' + c.id); sel.appendChild(op); });
    if (atual) sel.value = String(atual);
    st.campanha = Number(sel.value) || 0;
  }

  function carregarFluxoOfertas() {
    var go = function () { popularCampanhas(); carregar(); };
    if ((window.allCampaignsData || []).length || typeof window.carregarCampanhas !== 'function') go();
    else window.carregarCampanhas().then(go);
  }
  window.carregarFluxoOfertas = carregarFluxoOfertas;
  window.trocarCampanhaFluxo = function (v) { st.campanha = Number(v) || 0; window.selectedCampaignId = st.campanha; carregar(); };

  function carregar() {
    var box = $('flow-canvas');
    if (!st.campanha) { box.innerHTML = '<p class="fx-empty">Crie uma campanha para montar o fluxo de ofertas.</p>'; return; }
    box.innerHTML = '<p class="fx-empty">Carregando…</p>';
    window.apiFetch('../api/admin/offer-flow.php?workspace_id=' + ws() + '&campaign_id=' + st.campanha).then(function (d) {
      if (d.status !== 'success') { box.innerHTML = '<p class="fx-empty">' + esc(d.message || 'Não foi possível carregar o fluxo.') + '</p>'; return; }
      st.flow = d.flow; st.offers = d.offers || []; st.max = d.max_steps || 5;
      $('flow-active').checked = !!st.flow.is_active;
      $('flow-norepeat').checked = st.flow.no_repeat !== false;
      render();
    }).catch(function () { box.innerHTML = '<p class="fx-empty">Erro de conexão.</p>'; });
  }

  function salvar(msg) {
    if (!st.flow) return;
    if (st.salvando) { st.pendente = true; return; }
    st.salvando = true;
    status('Salvando…');
    var body = { workspace_id: ws(), campaign_id: st.campanha, steps: st.flow.steps, no_repeat: $('flow-norepeat').checked, is_active: $('flow-active').checked };
    window.apiFetch('../api/admin/offer-flow.php?action=save', { method: 'POST', body: JSON.stringify(body) }).then(function (d) {
      st.salvando = false;
      if (d.status !== 'success') { status(''); window.showToast && window.showToast(d.message || 'Não foi possível salvar o fluxo.', 'error'); carregar(); return; }
      status('Salvo ✓');
      if (msg && window.showToast) window.showToast(msg, 'success');
      if (st.pendente) { st.pendente = false; salvar(); }
    }).catch(function () { st.salvando = false; status(''); window.showToast && window.showToast('Erro de conexão ao salvar o fluxo.', 'error'); });
  }
  function status(t) { var el = $('flow-save-status'); if (el) el.textContent = t; }
  window.salvarFluxoOfertas = function () { salvar($('flow-active').checked ? 'Fluxo ligado e salvo.' : 'Fluxo salvo (desligado).'); render(); };

  /* ── desenho ── */
  function thumb(o) {
    var m = MODELOS[o.layout] || MODELOS.classico;
    var cor = /^#[0-9a-f]{6}$/i.test(o.color) ? o.color : m.cor;
    return '<div class="fx-thumb" style="--fx-c:' + cor + ';--fx-bg:' + m.fundo + '">' +
      '<span class="fx-thumb-video"><svg viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONES[m.icone] + '</svg></span>' +
      '<span class="fx-thumb-bar"></span><span class="fx-thumb-btn"></span></div>';
  }
  function card(id, slot) {
    var o = oferta(id);
    if (!o) return vazio(slot);
    var m = MODELOS[o.layout] || MODELOS.classico;
    var aviso = !o.is_published ? '<span class="fx-pill fx-warn">Rascunho · publique para entrar no fluxo</span>' : '<span class="fx-pill fx-ok">Publicada</span>';
    var mec = o.layout === 'roleta' || o.layout === 'raspadinha' ? (o.has_video ? '' : '<span class="fx-pill fx-muted">Sem vídeo: a ' + (o.layout === 'roleta' ? 'roleta' : 'raspadinha') + ' abre direto</span>') : (o.has_video ? '' : '<span class="fx-pill fx-muted">Sem vídeo</span>');
    return '<div class="fx-card" data-slot="' + slot + '">' + thumb(o) +
      '<div class="fx-card-body"><p class="fx-model">' + esc(m.nome) + '</p><h4>' + esc(o.title) + '</h4>' +
      '<p class="fx-meta">+' + Number(o.quota_count || 0).toLocaleString('pt-BR') + ' números · ' + moeda(o.price) + '</p>' +
      '<div class="fx-pills">' + aviso + mec + '</div>' +
      '<div class="fx-actions"><button type="button" class="btn-primary fx-sm" data-act="editar" data-id="' + o.id + '">Editar oferta</button>' +
      (o.is_published ? '<a class="btn-secondary fx-sm" href="' + esc(o.public_url) + '" target="_blank" rel="noopener">Ver página</a>' : '') +
      '<button type="button" class="fx-link" data-act="trocar" data-slot="' + slot + '">Trocar</button>' +
      '<button type="button" class="fx-link fx-danger" data-act="remover" data-slot="' + slot + '">Remover</button></div></div></div>';
  }
  function vazio(slot) {
    var down = slot.split(':')[1] === 'downsell';
    return '<button type="button" class="fx-card fx-add" data-act="adicionar" data-slot="' + slot + '"><span class="fx-plus">+</span>' +
      '<b>' + (down ? 'Adicionar downsell' : 'Escolher a oferta') + '</b><span>' + (down ? 'Oferta mais barata para quem disse não' : 'Use uma oferta pronta ou crie a partir de um modelo') + '</span></button>';
  }
  function render() {
    var box = $('flow-canvas');
    var steps = st.flow.steps || [];
    var h = '<div class="fx-node fx-start"><span class="fx-dot"></span><div><b>Venda aprovada na rifa</b><span>O comprador recebe o link da oferta</span></div></div>';
    if (!steps.length) h += '<div class="fx-arrow"></div>';
    steps.forEach(function (s, i) {
      h += '<div class="fx-arrow"><span>' + (i === 0 ? 'abre a oferta' : 'comprou ou passou pelo downsell') + '</span></div>';
      h += '<div class="fx-step"><div class="fx-step-head"><span class="fx-step-n">Etapa ' + (i + 1) + '</span>' +
        (i > 0 ? '<button type="button" class="fx-link" data-act="subir" data-i="' + i + '">↑ Subir</button>' : '') +
        '<button type="button" class="fx-link fx-danger" data-act="remover-etapa" data-i="' + i + '">Remover etapa</button></div>' +
        '<div class="fx-row"><div class="fx-col"><p class="fx-col-t">Upsell ' + (i + 1) + '</p>' + card(s.upsell, i + ':upsell') + '</div>' +
        '<div class="fx-branch"><span class="fx-no">✕ não quis</span><i></i></div>' +
        '<div class="fx-col"><p class="fx-col-t">Downsell ' + (i + 1) + ' <em>(opcional)</em></p>' + card(s.downsell, i + ':downsell') + '</div></div></div>';
    });
    if (steps.length < st.max) h += '<div class="fx-arrow"></div><button type="button" class="fx-add-step" data-act="nova-etapa">+ Adicionar etapa ' + (steps.length + 1) + '</button>';
    h += '<div class="fx-arrow"></div><div class="fx-node fx-end"><span class="fx-dot"></span><div><b>Números do comprador</b><span>Fim do fluxo: confirmação e volta para a rifa</span></div></div>';
    box.innerHTML = h;
    var ativo = $('flow-active').checked;
    var semPub = steps.some(function (s) { var o = oferta(s.upsell); return o && !o.is_published; });
    $('flow-hint').textContent = !steps.length ? 'Comece escolhendo a oferta da etapa 1.'
      : !ativo ? 'O fluxo está desligado: as vendas seguem com a oferta principal da campanha. Ligue quando estiver pronto.'
      : semPub ? 'Atenção: ofertas em rascunho são puladas. Publique cada oferta no editor.'
      : 'Fluxo ligado. Novas vendas desta campanha seguem estas etapas.';
  }

  /* ── ações ── */
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#view-flows [data-act], #flow-picker [data-act]');
    if (!b) return;
    var act = b.getAttribute('data-act');
    var steps = st.flow ? st.flow.steps : [];
    if (act === 'editar') { window.editingOfferId = Number(b.getAttribute('data-id')); window.selectedCampaignId = st.campanha; window.navigate('offer-editor', { keepOffer: true }); return; }
    if (act === 'nova-etapa') { abrirEscolha(steps.length + ':upsell', true); return; }
    if (act === 'adicionar' || act === 'trocar') { abrirEscolha(b.getAttribute('data-slot'), false); return; }
    if (act === 'remover') {
      var p = b.getAttribute('data-slot').split(':'), i = Number(p[0]);
      if (p[1] === 'downsell') steps[i].downsell = null;
      else { if (!confirm('Remover o upsell desta etapa remove a etapa inteira. Continuar?')) return; steps.splice(i, 1); }
      render(); salvar(); return;
    }
    if (act === 'remover-etapa') { if (!confirm('Remover esta etapa do fluxo? As ofertas continuam salvas na campanha.')) return; steps.splice(Number(b.getAttribute('data-i')), 1); render(); salvar(); return; }
    if (act === 'subir') { var k = Number(b.getAttribute('data-i')); var t = steps[k - 1]; steps[k - 1] = steps[k]; steps[k] = t; render(); salvar(); return; }
    if (act === 'fechar-escolha') { fecharEscolha(); return; }
    if (act === 'usar') { colocar(Number(b.getAttribute('data-id'))); return; }
    if (act === 'criar') { criar(b.getAttribute('data-layout')); return; }
  });

  function idsNoFluxo() {
    var ids = [];
    (st.flow.steps || []).forEach(function (s) { ids.push(s.upsell); if (s.downsell) ids.push(s.downsell); });
    return ids;
  }
  function abrirEscolha(slot, novaEtapa) {
    st.escolha = { slot: slot, nova: novaEtapa };
    var down = slot.split(':')[1] === 'downsell';
    var usados = idsNoFluxo();
    var livres = st.offers.filter(function (o) { return usados.indexOf(o.id) === -1; });
    $('flow-picker-title').textContent = down ? 'Downsell da etapa ' + (Number(slot.split(':')[0]) + 1) : 'Upsell da etapa ' + (Number(slot.split(':')[0]) + 1);
    var modelos = (down ? ['downsell', 'vsl', 'stories'] : ['vsl', 'stories', 'roleta', 'raspadinha', 'downsell']).map(function (k) {
      var m = MODELOS[k];
      return '<button type="button" class="fx-model-tile" data-act="criar" data-layout="' + k + '">' + thumb({ layout: k, color: m.cor }) + '<b>' + esc(m.nome) + '</b><span>' + esc(m.desc) + '</span></button>';
    }).join('');
    var exist = livres.length ? livres.map(function (o) {
      var m = MODELOS[o.layout] || MODELOS.classico;
      return '<button type="button" class="fx-exist" data-act="usar" data-id="' + o.id + '"><b>' + esc(o.title) + '</b><span>' + esc(m.nome) + ' · +' + o.quota_count + ' números · ' + moeda(o.price) + (o.is_published ? '' : ' · rascunho') + '</span></button>';
    }).join('') : '<p class="fx-empty-sm">Todas as ofertas da campanha já estão no fluxo.</p>';
    $('flow-picker-body').innerHTML = '<p class="fx-sec">Criar nova a partir de um modelo</p><div class="fx-models">' + modelos + '</div><p class="fx-sec">Ou usar uma oferta que já existe</p><div class="fx-exists">' + exist + '</div>';
    $('flow-picker').showModal();
  }
  function fecharEscolha() { var d = $('flow-picker'); if (d && d.open) d.close(); st.escolha = null; }
  function colocar(id) {
    if (!st.escolha) return;
    var p = st.escolha.slot.split(':'), i = Number(p[0]);
    var steps = st.flow.steps;
    if (p[1] === 'upsell' && !steps[i]) steps.push({ upsell: id, downsell: null });
    else if (p[1] === 'upsell') steps[i].upsell = id;
    else if (steps[i]) steps[i].downsell = id;
    fecharEscolha(); render(); salvar();
  }
  function criar(layout) {
    if (!st.escolha) return;
    var role = st.escolha.slot.split(':')[1];
    $('flow-picker-body').innerHTML = '<p class="fx-empty">Criando a oferta…</p>';
    window.apiFetch('../api/admin/offer-flow.php?action=create_offer', { method: 'POST', body: JSON.stringify({ workspace_id: ws(), campaign_id: st.campanha, role: role, layout: layout }) }).then(function (d) {
      if (d.status !== 'success' || !d.offer) { window.showToast && window.showToast(d.message || 'Não foi possível criar a oferta.', 'error'); fecharEscolha(); return; }
      st.offers.push(d.offer);
      colocar(d.offer.id);
      window.showToast && window.showToast('Oferta criada. Clique em "Editar oferta" para colocar o vídeo, o preço e publicar.', 'success');
    }).catch(function () { fecharEscolha(); window.showToast && window.showToast('Erro de conexão.', 'error'); });
  }
})();
