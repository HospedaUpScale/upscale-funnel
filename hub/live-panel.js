/* ══════════════════════════════════════════════════════════════════
   LIVE (Hub → Live) — painel para usar no celular durante a live.
   Ofertas preparadas antes; "Lançar agora" aparece para quem está na sala em ~3 s.
   API: api/admin/live.php
   ══════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  var st = { campanha: 0, dados: null, timer: null, relogio: null, editando: 0 };
  function $(id) { return document.getElementById(id); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function moeda(n) { return 'R$ ' + Number(n || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function ws() { return window.currentWsId || 1; }
  function toast(m, t) { if (window.showToast) window.showToast(m, t || 'success'); }

  function popularCampanhas() {
    var sel = $('live-campaign'), lista = window.allCampaignsData || [];
    var atual = st.campanha || window.selectedCampaignId || (lista[0] && lista[0].id) || 0;
    sel.innerHTML = lista.length ? '' : '<option value="">Nenhuma campanha</option>';
    lista.forEach(function (c) { var o = document.createElement('option'); o.value = c.id; o.textContent = c.title || ('Campanha ' + c.id); sel.appendChild(o); });
    if (atual) sel.value = String(atual);
    st.campanha = Number(sel.value) || 0;
  }
  window.carregarPainelLive = function () {
    var go = function () { popularCampanhas(); carregar(); };
    if ((window.allCampaignsData || []).length || typeof window.carregarCampanhas !== 'function') go(); else window.carregarCampanhas().then(go);
    clearInterval(st.timer);
    st.timer = setInterval(function () { if ($('view-live') && $('view-live').classList.contains('active') && !document.hidden) carregar(true); else clearInterval(st.timer); }, 5000);
  };
  window.trocarCampanhaLive = function (v) { st.campanha = Number(v) || 0; window.selectedCampaignId = st.campanha; carregar(); };

  function api(acao, corpo) {
    var url = '../api/admin/live.php' + (acao ? '?action=' + acao : '?workspace_id=' + ws() + '&campaign_id=' + st.campanha);
    var op = acao ? { method: 'POST', body: JSON.stringify(Object.assign({ workspace_id: ws(), campaign_id: st.campanha }, corpo || {})) } : {};
    return window.apiFetch(url, op).then(function (d) {
      if (d.status !== 'success') { toast(d.message || 'Não foi possível concluir.', 'error'); return null; }
      st.dados = d; render(); if (d.message) toast(d.message); return d;
    }).catch(function () { toast('Erro de conexão.', 'error'); return null; });
  }
  function carregar(silencioso) {
    if (!st.campanha) { $('live-root').innerHTML = '<p class="lv-empty">Crie uma campanha para usar a live.</p>'; return; }
    window.apiFetch('../api/admin/live.php?workspace_id=' + ws() + '&campaign_id=' + st.campanha).then(function (d) {
      if (d.status !== 'success') { if (!silencioso) $('live-root').innerHTML = '<p class="lv-empty">' + esc(d.message) + '</p>'; return; }
      st.dados = d; render();
    }).catch(function () {});
  }

  function resumo(o) {
    return o.mode === 'qty'
      ? moeda(o.unit_price) + ' por número · ' + o.min + ' a ' + o.max + (o.packages.length ? ' · pacotes ' + o.packages.join(', ') : '')
      : '+' + o.quotas + ' números · ' + moeda(o.price);
  }
  function render() {
    var d = st.dados; if (!d) return;
    var r = d.room, s = d.state, no = s.offer, stats = d.stats || {};
    var h = '';
    h += '<div class="lv-card lv-status ' + (r.is_live ? 'on' : '') + '"><div><b>' + (r.is_live ? '🔴 Você está AO VIVO' : 'Live desligada') + '</b><span>' +
      (r.is_live ? 'Quem pagar o Pix cai na sala da live.' : 'Ligue quando começar a live. Desligada, as vendas seguem o fluxo normal.') + '</span></div>' +
      '<label class="lv-switch"><input type="checkbox" id="lv-on" ' + (r.is_live ? 'checked' : '') + '><i></i></label></div>';
    if (no) {
      var st0 = stats[no.id] || { pix: 0, pagos: 0, valor: 0 };
      h += '<div class="lv-card lv-now"><p class="lv-k">No ar agora</p><div class="lv-now-row"><div><span class="lv-badge">' + esc(no.badge) + '</span><h3>' + esc(no.title) + '</h3><p>' + esc(resumo(no)) + '</p></div><div class="lv-clock" id="lv-clock" data-end="' + no.ends_at + '" data-skew="' + (s.server_time - Date.now() / 1000) + '">--:--</div></div>' +
        '<div class="lv-stats"><span><b>' + st0.pix + '</b> Pix gerados</span><span><b>' + st0.pagos + '</b> pagos</span><span><b>' + moeda(st0.valor) + '</b></span></div>' +
        '<div class="lv-row"><button type="button" class="btn-secondary" data-lv="mais" data-id="' + no.id + '">+5 min</button><button type="button" class="lv-stop" data-lv="encerrar">Encerrar oferta</button></div></div>';
    }
    h += '<div class="lv-head"><h2>Ofertas prontas</h2><button type="button" class="btn-primary" data-lv="nova">+ Nova oferta</button></div>';
    if (!d.offers.length) h += '<p class="lv-empty">Prepare as ofertas antes da live: ex. "Horário premiado" com 100 números por R$ 20, ou pacotes de 10, 50 e 100 números.</p>';
    d.offers.forEach(function (o) {
      var ss = stats[o.id] || { pix: 0, pagos: 0, valor: 0 }, ativa = no && no.id === o.id;
      h += '<div class="lv-card lv-offer ' + (ativa ? 'ativa' : '') + '"><div class="lv-offer-top"><div><span class="lv-badge" style="--c:' + esc(o.color) + '">' + esc(o.badge) + '</span><h3>' + esc(o.title) + '</h3><p>' + esc(resumo(o)) + ' · ' + o.duration_min + ' min</p>' +
        '<p class="lv-mini">' + ss.pagos + ' pagos · ' + moeda(ss.valor) + '</p></div>' +
        '<div class="lv-actions-s"><button type="button" class="fx-link" data-lv="editar" data-id="' + o.id + '">Editar</button><button type="button" class="fx-link fx-danger" data-lv="remover" data-id="' + o.id + '">Remover</button></div></div>' +
        '<button type="button" class="lv-launch" data-lv="lancar" data-id="' + o.id + '" ' + (ativa ? 'disabled' : '') + '>' + (ativa ? 'No ar agora' : '🚀 Lançar agora') + '</button></div>';
    });
    h += '<details class="lv-card lv-room"' + (r.video ? '' : ' open') + '><summary>Sala da live: vídeo e nome</summary>' +
      '<label class="form-label">Nome da live<input id="lv-title" class="form-input" maxlength="160" value="' + esc(r.title) + '"></label>' +
      '<label class="form-label">Link da live do YouTube, código da VTurb ou link do player<textarea id="lv-video" class="form-input" rows="3" placeholder="https://www.youtube.com/live/...">' + esc(r.video) + '</textarea></label>' +
      '<div class="lv-row"><button type="button" class="btn-primary" data-lv="sala">Salvar sala</button><a class="btn-secondary" target="_blank" rel="noopener" href="' + esc(r.public_url) + '">Ver a sala</a></div>' +
      '<p class="lv-mini">Quem compra entra sozinho na sala depois do Pix (com o link da compra). A live do Instagram não pode ser colocada dentro de outro site; use a do YouTube.</p></details>';
    $('live-root').innerHTML = h;
    clearInterval(st.relogio); st.relogio = setInterval(relogio, 500); relogio();
  }
  function relogio() {
    var el = $('lv-clock'); if (!el) return;
    var falta = Math.max(0, Math.round(Number(el.dataset.end) - (Date.now() / 1000 + Number(el.dataset.skew))));
    el.textContent = ('0' + Math.floor(falta / 60)).slice(-2) + ':' + ('0' + falta % 60).slice(-2);
    el.classList.toggle('urg', falta <= 60);
    if (falta <= 0) { clearInterval(st.relogio); carregar(true); }
  }

  /* ── formulário da oferta ── */
  function abrirForm(o) {
    st.editando = o ? o.id : 0;
    o = o || { title: 'Horário premiado', badge: 'Horário premiado', mode: 'fixed', price: 20, quotas: 100, unit_price: 0.5, min: 10, max: 1000, packages: [10, 50, 100, 200], highlight: 50, duration_min: 10, cta: 'Comprar no Pix', color: '#C6FF3D', subtitle: '' };
    $('lvf-title').value = o.title; $('lvf-badge').value = o.badge; $('lvf-sub').value = o.subtitle || '';
    $('lvf-mode').value = o.mode; $('lvf-price').value = o.price; $('lvf-quotas').value = o.quotas;
    $('lvf-unit').value = o.unit_price; $('lvf-min').value = o.min; $('lvf-max').value = o.max;
    $('lvf-packages').value = (o.packages || []).join(', '); $('lvf-highlight').value = o.highlight || '';
    $('lvf-duration').value = o.duration_min; $('lvf-cta').value = o.cta; $('lvf-color').value = /^#[0-9a-f]{6}$/i.test(o.color) ? o.color : '#C6FF3D';
    $('lvf-titulo').textContent = st.editando ? 'Editar oferta da live' : 'Nova oferta da live';
    modoForm(); $('live-form').showModal();
  }
  function modoForm() { var q = $('lvf-mode').value === 'qty'; $('lvf-fixed').hidden = q; $('lvf-qty').hidden = !q; }
  window.modoFormLive = modoForm;
  window.salvarOfertaLive = function () {
    var corpo = {
      offer_id: st.editando || undefined, title: $('lvf-title').value, badge: $('lvf-badge').value, subtitle: $('lvf-sub').value,
      mode: $('lvf-mode').value, price: Number($('lvf-price').value), quotas: Number($('lvf-quotas').value),
      unit_price: Number($('lvf-unit').value), min: Number($('lvf-min').value), max: Number($('lvf-max').value),
      packages: $('lvf-packages').value.split(/[^0-9]+/).filter(Boolean).map(Number), highlight: Number($('lvf-highlight').value) || 0,
      duration_min: Number($('lvf-duration').value), cta: $('lvf-cta').value, color: $('lvf-color').value
    };
    api('save_offer', corpo).then(function (d) { if (d) $('live-form').close(); });
  };

  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#view-live [data-lv]');
    if (!b) return;
    var a = b.getAttribute('data-lv'), id = Number(b.getAttribute('data-id')) || 0;
    if (a === 'nova') abrirForm(null);
    if (a === 'editar') abrirForm(st.dados.offers.find(function (o) { return o.id === id; }));
    if (a === 'remover' && confirm('Remover esta oferta da live?')) api('delete_offer', { offer_id: id });
    if (a === 'lancar') { b.disabled = true; b.textContent = 'Lançando…'; api('launch', { offer_id: id }); }
    if (a === 'mais') { var el = $('lv-clock'); var falta = el ? Math.max(0, Number(el.dataset.end) - (Date.now() / 1000 + Number(el.dataset.skew))) : 0; api('launch', { offer_id: id, duration_min: Math.ceil(falta / 60) + 5 }); }
    if (a === 'encerrar' && confirm('Encerrar a oferta que está no ar?')) api('end');
    if (a === 'sala') api('save_room', { title: $('lv-title').value, video: $('lv-video').value });
    if (a === 'fechar-form') $('live-form').close();
  });
  document.addEventListener('change', function (e) {
    if (e.target && e.target.id === 'lv-on') api('set_live', { is_live: e.target.checked });
  });
})();
