/* upScale 2.0 — Estúdio de páginas (frente 7).
   Sem offer_id: lista de páginas do cliente com o selo da última checagem.
   Com offer_id: controles essenciais · prévia real em moldura de celular · checagem automática por aparelho.
   A prévia é a própria página da oferta (/index.html?preview=1) recebendo o rascunho por postMessage. */
(function () {
  'use strict';
  var API = '/api/admin/v2/estudio.php';
  var PREVIEW_SRC = '/index.html?preview=1&estudio=1';
  var esc = function (s) { return v2.esc(s); };
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var STATUS_TXT = { ok: 'Tudo certo', att: 'Atenção', bad: 'Com problema' };
  var LAYOUTS = [['vsl', 'VSL (vídeo e oferta)'], ['stories', 'Stories'], ['roleta', 'Roleta'], ['raspadinha', 'Raspadinha'], ['downsell', 'Downsell (última chance)']];
  var LAYOUT_LABEL = { vsl: 'VSL', stories: 'Stories', roleta: 'Roleta', raspadinha: 'Raspadinha', downsell: 'Downsell' };
  var SHORT = { 'iphone-se': 'SE', 'iphone-11': '11', 'iphone-15': '15', 'iphone-pro-max': 'Pro Max', 'galaxy-a': 'Galaxy A', 'moto-g': 'Moto G' };
  var ICON = {
    back: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>',
    lock: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>',
    reload: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/></svg>',
    left: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>',
    right: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg>',
    share: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 8l5-5 5 5M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6"/></svg>',
    book: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/></svg>',
    tabs: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="7" width="13" height="13" rx="2"/><path d="M8 4h10a2 2 0 0 1 2 2v10"/></svg>',
    dots: '<svg viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg>',
    home: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-7 9 7v9H3z"/></svg>'
  };

  function page() { return document.getElementById('page'); }
  function q(name) { return new URLSearchParams(location.search).get(name); }
  function ago(iso) {
    if (!iso) return '';
    var d = new Date(iso); if (isNaN(d)) return '';
    var s = Math.round((Date.now() - d.getTime()) / 1000);
    if (s < 45) return 'agora';
    if (s < 3600) return 'há ' + Math.round(s / 60) + ' min';
    if (s < 86400) return 'há ' + Math.round(s / 3600) + ' h';
    return v2.date(iso, true);
  }
  function stTag(status, text) { return '<span class="st ' + (status || '') + '">' + esc(text || STATUS_TXT[status] || 'Sem checagem') + '</span>'; }
  function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  v2.ready(async function (me) {
    var ws = await v2.ws();
    if (!ws) {
      page().innerHTML = '<div class="page-head"><div><h1>Estúdio de páginas</h1></div></div><section class="card"><div class="empty"><b>Nenhum cliente por aqui</b>Escolha um cliente no topo para ver as páginas dele.</div></section>';
      return;
    }
    var offerId = +q('offer_id') || 0;
    if (offerId) editor(ws, offerId, me); else list(ws);
  });

  /* ═══════════════════════ LISTA DE PÁGINAS ═══════════════════════ */
  async function list(ws) {
    var d;
    try { d = await v2.api(API + '?action=list&workspace_id=' + ws); }
    catch (e) { page().innerHTML = errorBox(e); return; }
    var offers = d.offers || [], filter = 'all', term = '';
    var bad = offers.filter(function (o) { return o.check && o.check.status === 'bad'; }).length;
    var none = offers.filter(function (o) { return !o.check; }).length;
    var live = offers.filter(function (o) { return o.is_published; }).length;
    page().innerHTML =
      '<div class="page-head"><div><h1>Estúdio de páginas</h1><p>Páginas de oferta de ' + esc(d.workspace.name) + '. Confira em 6 celulares antes de publicar.</p></div></div>' +
      '<section class="card kpis">' +
        kpi('Páginas', v2.int(offers.length), 'ativas neste cliente') + kpi('No ar', v2.int(live), 'publicadas') +
        kpi('Com problema', v2.int(bad), 'na última checagem') + kpi('Sem checagem', v2.int(none), 'nunca conferidas') +
      '</section>' +
      '<section class="card"><div class="card-h"><h2>Páginas</h2></div>' +
        '<div class="es-filters"><button class="chip on" data-f="all">Todas</button><button class="chip" data-f="bad">Com problema</button><button class="chip" data-f="none">Sem checagem</button><button class="chip" data-f="draft">Mudanças não publicadas</button>' +
        '<input class="input" type="search" placeholder="Buscar página" aria-label="Buscar página" id="es-term"></div>' +
        '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Página</th><th>Modelo</th><th>Situação</th><th>Última checagem</th><th class="r"></th></tr></thead><tbody id="es-rows"></tbody></table></div>' +
      '</section>';
    function paint() {
      var rows = offers.filter(function (o) {
        if (filter === 'bad' && !(o.check && o.check.status === 'bad')) return false;
        if (filter === 'none' && o.check) return false;
        if (filter === 'draft' && !o.unpublished_changes) return false;
        if (term && (o.title + ' ' + o.slug + ' ' + (o.campaign || '')).toLowerCase().indexOf(term) < 0) return false;
        return true;
      });
      var tb = $('#es-rows');
      if (!offers.length) { tb.innerHTML = '<tr><td colspan="5"><div class="empty"><b>Nenhuma página ainda</b>Quando a primeira página de oferta deste cliente for criada, ela aparece aqui para conferir nos 6 celulares.</div></td></tr>'; return; }
      if (!rows.length) { tb.innerHTML = '<tr><td colspan="5"><div class="empty"><b>Nada encontrado</b>Mude o filtro ou a busca.</div></td></tr>'; return; }
      var groups = {}, order = [];
      rows.forEach(function (o) { var k = o.campaign || ''; if (!groups[k]) { groups[k] = []; order.push(k); } groups[k].push(o); });
      order.sort(function (a, b) { return (a === '') - (b === '') || groups[b].length - groups[a].length; });
      tb.innerHTML = order.map(function (k) {
        var g = groups[k].slice().sort(function (a, b) { return (b.is_published ? 1 : 0) - (a.is_published ? 1 : 0); }), open = OPEN[k] || term || filter !== 'all', lim = open ? g.length : 6;
        var liveN = g.filter(function (o) { return o.is_published; }).length;
        return '<tr class="es-grp"><td colspan="5"><b>' + (k ? esc(k) : 'Páginas sem campanha') + '</b><span>' + g.length + (g.length === 1 ? ' página' : ' páginas') + ' · ' + liveN + ' no ar</span></td></tr>' +
          g.slice(0, lim).map(row).join('') +
          (g.length > lim ? '<tr class="es-more"><td colspan="5"><button class="btn sm" type="button" data-open="' + esc(k) + '">Ver mais ' + (g.length - lim) + ' páginas</button></td></tr>' : '');
      }).join('');
      tb.querySelectorAll('[data-open]').forEach(function (b) { b.onclick = function () { OPEN[b.dataset.open] = true; paint(); }; });
    }
    var OPEN = {};
    function row(o) {
        var c = o.check;
        var chk = c ? stTag(c.status, c.status === 'ok' ? 'Tudo certo' : (c.bad ? c.bad + ' com problema' : c.att + ' pedem atenção')) +
          '<span class="es-when">' + esc(ago(c.checked_at)) + (c.current ? '' : ' · <span class="warn">rascunho mudou depois</span>') + '</span>' : '<span class="st">Sem checagem</span>';
        var sit = (o.is_published ? '<span class="tag ok">No ar</span>' : '<span class="tag info">Rascunho</span>') + (o.unpublished_changes && o.is_published ? ' <span class="tag att">Mudanças não publicadas</span>' : '');
        return '<tr><td><div class="who"><i>' + esc((o.title || '?').charAt(0).toUpperCase()) + '</i><div>' + esc(o.title) + '<small>' + (o.slug ? '/o/' + esc(o.slug) : 'sem endereço') + (o.role === 'downsell' ? ' · downsell' : '') + '</small></div></div></td>' +
          '<td><span class="es-layout">' + esc(LAYOUT_LABEL[o.layout] || o.layout) + '</span></td>' +
          '<td>' + sit + '</td><td>' + chk + '</td>' +
          '<td class="r"><a class="btn sm" href="/hub/v2/estudio.html?ws=' + ws + '&offer_id=' + o.id + '">Editar</a></td></tr>';
    }
    $$('.es-filters .chip').forEach(function (b) { b.addEventListener('click', function () { $$('.es-filters .chip').forEach(function (x) { x.classList.toggle('on', x === b); }); filter = b.dataset.f; paint(); }); });
    $('#es-term').addEventListener('input', function (e) { term = e.target.value.trim().toLowerCase(); paint(); });
    paint();
  }
  function kpi(l, v, s) { return '<div class="kpi"><div class="lbl">' + esc(l) + '</div><div class="val">' + v + '</div><div class="sub">' + esc(s) + '</div></div>'; }
  function errorBox(e) {
    return '<div class="page-head"><div><h1>Estúdio de páginas</h1></div></div><div class="banner bad"><b>Não foi possível carregar.</b><span>' + esc(e.message) + '</span><button class="btn sm" onclick="location.reload()">Tentar de novo</button></div>';
  }

  /* ═══════════════════════ EDITOR ═══════════════════════ */
  async function editor(ws, offerId, me) {
    var S = { ws: ws, offerId: offerId, devices: [], dev: null, side: false, draft: {}, offer: null, keys: [], dirty: false, saving: null,
      savedAt: null, latest: null, results: {}, checking: false, again: false, version: '', current: false, frames: [], timeline: false, previewUrl: null };
    var d;
    try { d = await v2.api(API + '?action=load&workspace_id=' + ws + '&offer_id=' + offerId); }
    catch (e) { page().innerHTML = errorBox(e); return; }
    S.offer = d.offer; S.devices = d.devices; S.keys = d.keys; S.canEdit = d.can_edit !== false;
    S.dev = S.devices.filter(function (x) { return x.id === (localStorage.getItem('upscale_v2_es_dev') || 'iphone-15'); })[0] || S.devices[0];
    S.keys.forEach(function (k) { S.draft[k] = d.offer.theme[k]; });
    S.latest = d.latest; S.version = d.version; S.current = d.current;
    if (d.latest) d.latest.devices.forEach(function (r) { S.results[r.device] = r; });
    S.savedAt = d.offer.published_at ? null : null;
    var o = S.offer;

    page().innerHTML =
      '<div class="page-head es-head"><div><a class="es-back" href="/hub/v2/estudio.html?ws=' + ws + '">' + ICON.back + 'Todas as páginas</a>' +
        '<h1>' + esc(o.title) + ' <span id="es-pubtag"></span></h1><p>' + esc(d.workspace.name) + ' / ' + esc(o.campaign || 'Sem campanha') + ' / ' + esc(o.slug ? '/o/' + o.slug : 'sem endereço') + '</p></div>' +
        '<div class="actions"><span class="st ok es-saved" id="es-saved" role="status">Rascunho · salvo</span>' +
        '<button class="btn" id="es-hist">Histórico</button><button class="btn" id="es-qr">Abrir no meu celular</button>' +
        '<button class="btn pri" id="es-pub"' + (S.canEdit ? '' : ' disabled title="Seu acesso não permite publicar"') + '>Publicar</button></div></div>' +
      (S.canEdit ? '' : '<div class="banner att">Você pode ver e checar esta página, mas seu acesso não permite editar.</div>') +
      '<div class="es-grid">' +
        '<section class="card es-ctrl"><div class="card-h"><h2>Ajustes essenciais</h2></div><div class="card-b" id="es-form"></div></section>' +
        '<section class="card es-prev"><div class="es-bar" id="es-bar"></div><div class="es-stage" id="es-stage"></div></section>' +
        '<section class="card es-chk"><div class="card-h"><h2>Checagem automática</h2><span class="muted" id="es-chk-when"></span><span class="more"><button class="btn sm" id="es-run">Checar agora</button></span></div>' +
          '<div class="es-prog" id="es-prog" hidden><i></i></div><div id="es-sum"></div><div class="es-devlist" id="es-devlist"></div>' +
          '<div class="es-chk-foot"><button class="btn" id="es-opt">Otimizar</button><span class="es-hint" style="align-self:center">Mudanças vão só para o rascunho.</span></div></section>' +
      '</div><div class="es-check-host" id="es-host" aria-hidden="true"></div>';

    buildForm(); buildBar(); renderStage(); renderChecks(); paintSaved(); paintPub();
    $('#es-run').addEventListener('click', function () { runChecks(); });
    $('#es-opt').addEventListener('click', openOptimize);
    $('#es-hist').addEventListener('click', openHistory);
    $('#es-qr').addEventListener('click', openQr);
    $('#es-pub').addEventListener('click', openPublish);
    window.addEventListener('resize', debounce(function () { renderStage(true); }, 120));
    setInterval(paintSaved, 30000);
    window.addEventListener('beforeunload', function (e) { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });
    // Checagem automática ao abrir quando a última não é da versão atual.
    if (!S.current) setTimeout(runChecks, 900);

    /* ── Formulário ─────────────────────────────────────────── */
    function has(k) { return S.keys.indexOf(k) >= 0; }
    function buildForm() {
      var t = S.draft, dis = S.canEdit ? '' : ' disabled';
      var mainColor = t.cta_bg || t.primary_color || '#1764FF';
      $('#es-form').innerHTML =
        '<label class="field">Modelo<select data-k="layout"' + dis + '>' + LAYOUTS.map(function (l) { return '<option value="' + l[0] + '"' + (t.layout === l[0] ? ' selected' : '') + '>' + l[1] + '</option>'; }).join('') + '</select></label>' +
        '<label class="field">Título do card<input data-k="lx_booster_title" maxlength="120" value="' + esc(t.lx_booster_title || '') + '" placeholder="' + esc(o.title) + '"' + dis + '><span class="es-hint">Vazio = nome da oferta. Curto cabe melhor (até 14 letras).</span></label>' +
        '<label class="field">Frase secundária<input data-k="lx_booster_chance" maxlength="120" value="' + esc(t.lx_booster_chance || '') + '" placeholder="Vazio = escondida"' + dis + '><span class="es-hint">Use {numeros} para a quantidade.</span></label>' +
        '<label class="field">Texto do botão<span class="es-inline"><input data-k="cta_label" maxlength="80" value="' + esc(t.cta_label || '') + '"' + dis + '><button type="button" class="btn sm" id="es-preco"' + dis + '>{preco}</button></span><span class="es-hint">{preco} vira o preço: ' + esc(v2.brl(o.price, o.price % 1 !== 0)) + '.</span></label>' +
        '<div class="es-two"><label class="field">Card aparece em<input type="number" min="0" max="600" step="0.5" data-k="lx_booster_at" value="' + esc(t.lx_booster_at) + '"' + dis + '><span class="es-hint">segundos</span></label>' +
        '<label class="field">Botão aparece em<input type="number" min="0" max="600" step="0.5" data-k="lx_cta_at" value="' + esc(t.lx_cta_at) + '"' + dis + '><span class="es-hint">nunca antes do card</span></label></div>' +
        '<div class="es-sep"></div>' +
        colorField('Cor principal', 'main', mainColor, dis) + colorField('Cor do card', 'lx_card_color', t.lx_card_color || '#121A33', dis) +
        '<div class="es-sep"></div>' +
        rangeField('Posição do vídeo', 'lx_video_pos', t.lx_video_pos, 0, 100, '%', ['Topo', 'Meio', 'Rodapé'], dis) +
        (has('lx_video_height') ? rangeField('Altura do vídeo', 'lx_video_height', t.lx_video_height, 40, 100, '%', ['Menor', '', 'Maior'], dis) : '') +
        rangeField('Altura do degradê', 'lx_gradient_height', t.lx_gradient_height, 10, 80, '%', ['Baixo', '', 'Alto'], dis) +
        (o.published_theme ? '<button type="button" class="btn sm" id="es-revert"' + dis + '>Voltar para a versão no ar</button>' : '');
      $$('[data-k]', $('#es-form')).forEach(function (el) {
        el.addEventListener('input', function () { onField(el); });
        el.addEventListener('change', function () { onField(el); });
      });
      var pb = $('#es-preco');
      if (pb) pb.addEventListener('click', function () { var inp = $('[data-k=cta_label]'); if (inp.value.indexOf('{preco}') < 0) { inp.value = (inp.value.trim() + ' {preco}').trim(); onField(inp); } inp.focus(); });
      var rv = $('#es-revert');
      if (rv) rv.addEventListener('click', function () {
        v2.modal({ title: 'Voltar para a versão no ar?', body: '<p class="muted">Os ajustes desta tela voltam a ser como estão publicados. Nada vai ao ar até você publicar.</p>', ok: 'Voltar', onOk: function () {
          var ch = {}; S.keys.forEach(function (k) { ch[k] = o.published_theme[k]; }); applyChanges(ch); return true; } });
      });
    }
    function colorField(label, key, val, dis) {
      return '<label class="field">' + label + '<span class="es-color"><input type="color" data-k="' + key + '" value="' + esc(hex(val)) + '" aria-label="' + label + '"' + dis + '><input type="text" data-k="' + key + '" value="' + esc(hex(val)) + '" maxlength="7" aria-label="' + label + ' em hexadecimal"' + dis + '></span></label>';
    }
    function rangeField(label, key, val, min, max, unit, ends, dis) {
      return '<div class="es-range field"><div class="es-range-top"><span>' + label + '</span><b data-v="' + key + '">' + esc(val) + unit + '</b></div>' +
        '<input type="range" min="' + min + '" max="' + max + '" data-k="' + key + '" value="' + esc(val) + '" aria-label="' + label + '"' + dis + '>' +
        '<div class="es-range-ends"><span>' + ends[0] + '</span><span>' + ends[1] + '</span><span>' + ends[2] + '</span></div></div>';
    }
    function hex(v) { v = String(v || ''); return /^#[0-9a-f]{6}$/i.test(v) ? v.toUpperCase() : '#1764FF'; }
    function onField(el) {
      var k = el.dataset.k, v = el.value, ch = {};
      if (k === 'main' || k === 'lx_card_color') {
        if (!/^#[0-9a-f]{6}$/i.test(v)) return;
        $$('[data-k="' + k + '"]').forEach(function (x) { if (x !== el) x.value = v.toUpperCase(); });
        if (k === 'main') { ch.cta_bg = v.toUpperCase(); ch.primary_color = v.toUpperCase(); } else ch[k] = v.toUpperCase();
      } else if (el.type === 'range' || el.type === 'number') {
        var n = parseFloat(v); if (!isFinite(n)) return;
        ch[k] = el.type === 'range' ? Math.round(n) : Math.round(n * 10) / 10;
        var lab = $('[data-v="' + k + '"]'); if (lab) lab.textContent = ch[k] + '%';
      } else ch[k] = v;
      applyChanges(ch, true);
    }
    function applyChanges(ch, fromForm) {
      Object.keys(ch).forEach(function (k) { if (has(k)) S.draft[k] = ch[k]; });
      if (!fromForm) buildForm();
      S.dirty = true; S.current = false; paintSaved(); paintPub(); pushPreview(); renderChecks();
      scheduleSave();
    }

    /* ── Salvar rascunho (automático) ───────────────────────── */
    var saveTimer = null, checkTimer = null;
    function scheduleSave() { clearTimeout(saveTimer); saveTimer = setTimeout(saveNow, 900); }
    function payload() { return { workspace_id: ws, offer_id: offerId, theme: Object.assign({}, S.draft) }; }
    async function saveNow() {
      clearTimeout(saveTimer);
      if (!S.dirty || !S.canEdit) return;
      if (S.saving) { await S.saving.catch(function () {}); if (!S.dirty) return; }
      S.dirty = false; paintSaved('saving');
      S.saving = v2.api(API + '?action=save_draft', { method: 'POST', body: Object.assign(payload(), { action: 'save_draft' }) });
      try {
        var r = await S.saving; S.version = r.version; S.savedAt = new Date().toISOString(); paintSaved();
        clearTimeout(checkTimer); checkTimer = setTimeout(runChecks, 1500); // checagem automática depois de salvar
      } catch (e) { S.dirty = true; paintSaved('error'); v2.toast('Não foi possível salvar o rascunho: ' + e.message); }
      finally { S.saving = null; }
    }
    async function flushSave() { if (S.dirty) await saveNow(); else if (S.saving) await S.saving.catch(function () {}); }
    function paintSaved(state) {
      var el = $('#es-saved'); if (!el) return;
      if (state === 'saving') { el.className = 'st info es-saved'; el.textContent = 'Salvando…'; return; }
      if (state === 'error' ) { el.className = 'st bad es-saved'; el.textContent = 'Rascunho não salvo'; return; }
      if (S.dirty) { el.className = 'st att es-saved'; el.textContent = 'Rascunho · alterado'; return; }
      el.className = 'st ok es-saved'; el.textContent = S.savedAt ? 'Rascunho · salvo ' + ago(S.savedAt) : 'Rascunho · salvo';
    }
    function differsFromLive() {
      if (!o.published_theme) return true;
      return S.keys.some(function (k) { return String(S.draft[k] == null ? '' : S.draft[k]) !== String(o.published_theme[k] == null ? '' : o.published_theme[k]); });
    }
    function paintPub() {
      var el = $('#es-pubtag'); if (!el) return;
      el.innerHTML = !o.is_published ? '<span class="tag info">Ainda não publicada</span>' : (differsFromLive() ? '<span class="tag att">Mudanças não publicadas</span>' : '<span class="tag ok">No ar</span>');
    }

    /* ── Prévia ─────────────────────────────────────────────── */
    function offerData(theme) {
      return { title: o.title, subtitle: o.subtitle, price: o.price, quota_count: o.quota_count, vturb_account_id: o.vturb_account_id, vturb_player_id: o.vturb_player_id,
        checkout_mode: o.checkout_mode, offer_role: o.offer_role, downsell_url: o.downsell_url || '', theme: Object.assign({}, o.theme, theme || S.draft) };
    }
    function send(frame, theme) {
      try {
        var w = frame.contentWindow; if (!w) return;
        w.postMessage({ tipo: 'upscale:preview-config', offer: offerData(theme) }, location.origin);
        w.postMessage({ tipo: 'upscale:preview-screen', screen: 'offer' }, location.origin);
      } catch (e) {}
    }
    function wire(frame, themeFn) {
      frame.addEventListener('load', function () { [0, 350, 1100].forEach(function (ms) { setTimeout(function () { send(frame, themeFn && themeFn()); var l = frame.parentNode && frame.parentNode.querySelector('.es-loading'); if (l && ms > 0) l.remove(); }, ms); }); });
    }
    function pushPreview() { S.frames.forEach(function (f) { if (f.isConnected && !S.timeline) send(f); }); }

    function buildBar() {
      var bar = $('#es-bar');
      bar.innerHTML = '<div class="seg" role="group" aria-label="Aparelho">' + S.devices.map(function (x) {
        return '<button type="button" data-dev="' + x.id + '" class="' + (x.id === S.dev.id ? 'on' : '') + '" title="' + esc(x.label + ' · ' + x.w + '×' + x.h) + '">' + esc(SHORT[x.id] || x.label) + '</button>';
      }).join('') + '</div><button type="button" class="chip es-only-wide" id="es-side" aria-pressed="false">Lado a lado</button><span class="grow"></span>' +
        '<button type="button" class="btn sm" id="es-tl" title="Abre o rascunho salvo com os tempos reais do card e do botão">Ver com os tempos</button>';
      $$('[data-dev]', bar).forEach(function (b) { b.addEventListener('click', function () {
        S.dev = S.devices.filter(function (x) { return x.id === b.dataset.dev; })[0]; try { localStorage.setItem('upscale_v2_es_dev', S.dev.id); } catch (e) {}
        $$('[data-dev]', bar).forEach(function (x) { x.classList.toggle('on', x === b); });
        if (S.side) { S.side = false; $('#es-side').classList.remove('on'); }
        renderStage(); renderChecks();
      }); });
      $('#es-side').addEventListener('click', function () { S.side = !S.side; this.classList.toggle('on', S.side); this.setAttribute('aria-pressed', S.side); S.timeline = false; renderStage(); });
      $('#es-tl').addEventListener('click', async function () {
        var b = this;
        if (S.timeline) { S.timeline = false; b.textContent = 'Ver com os tempos'; renderStage(); return; }
        b.disabled = true;
        try { await flushSave(); var url = await previewLink(); S.timeline = url; S.side = false; $('#es-side').classList.remove('on'); b.textContent = 'Voltar à prévia'; renderStage(); }
        catch (e) { v2.toast('Não foi possível abrir: ' + e.message); }
        b.disabled = false;
      });
    }
    function phone(dev, opt) {
      opt = opt || {};
      var vh = dev.viewport_h, ios = dev.os === 'ios', notch = ios && dev.status > 30;
      var top = '<div class="es-sbar" style="height:' + dev.status + 'px"><span>9:41</span><i></i></div>' +
        (ios ? (notch ? (dev.id === 'iphone-11' ? '<span class="es-notch"></span>' : '<span class="es-island"></span>') : '') : '<span class="es-cam"></span>') +
        (dev.top ? '<div class="es-url" style="height:' + dev.top + 'px">' + ICON.home + '<span class="es-pill">' + ICON.lock + 'sua-rifa.com.br</span>' + ICON.tabs + ICON.dots + '</div>' : '');
      var bottom = ios
        ? '<div class="es-bottom" style="height:' + dev.bottom + 'px"><span class="es-pill">' + ICON.lock + 'sua-rifa.com.br</span><div class="es-tools">' + ICON.left + ICON.right + ICON.share + ICON.book + ICON.tabs + '</div>' + (notch ? '<span class="es-home"></span>' : '') + '</div>'
        : '<div class="es-nav" style="height:' + dev.bottom + 'px"><span></span></div>';
      var src = opt.src || PREVIEW_SRC;
      var html = '<div class="es-phone ' + (ios ? 'ios' : 'android') + '" style="width:' + (dev.w + 20) + 'px"><div class="es-screen">' + top +
        '<div style="position:relative;width:' + dev.w + 'px;height:' + vh + 'px"><iframe title="Prévia no ' + esc(dev.label) + '" src="' + esc(src) + '" style="width:' + dev.w + 'px;height:' + vh + 'px" loading="lazy"></iframe><div class="es-loading"><span class="skel" style="width:60%;height:14px"></span></div></div>' +
        bottom + '</div></div>';
      return { html: html, w: dev.w + 20, h: dev.h + 20 };
    }
    function fitInto(box, dev, scale, opt) {
      var p = phone(dev, opt);
      box.style.width = Math.round(p.w * scale) + 'px'; box.style.height = Math.round(p.h * scale) + 'px';
      box.innerHTML = p.html;
      box.firstChild.style.transform = 'scale(' + scale + ')';
      var fr = box.querySelector('iframe');
      if (!opt || !opt.src) { wire(fr, opt && opt.themeFn); S.frames.push(fr); }
      else fr.addEventListener('load', function () { var l = box.querySelector('.es-loading'); if (l) l.remove(); });
      return fr;
    }
    var lastSize = '';
    function renderStage(onResize) {
      var stage = $('#es-stage'); if (!stage) return;
      var narrow = window.innerWidth < 1024;
      if (narrow && S.side) S.side = false;
      var avW = stage.clientWidth - 32, avH = Math.max(460, window.innerHeight - stage.getBoundingClientRect().top - 90);
      var size = [avW, avH, S.side, S.dev.id, S.timeline].join('|');
      if (onResize && size === lastSize) return;
      lastSize = size;
      S.frames = [];
      if (S.side) {
        var cols = avW > 1100 ? 6 : 3, rows = cols === 6 ? 1 : 2;
        var maxH = S.devices.reduce(function (m, x) { return Math.max(m, x.h + 20); }, 0);
        var cw = (avW - (cols - 1) * 14) / cols;
        var sc = Math.min(cw / 450, (rows === 1 ? avH : avH * 1.25) / maxH / (rows === 1 ? 1 : 1.1), 0.62);
        stage.innerHTML = '<div class="es-side" style="grid-template-columns:repeat(' + cols + ', auto)">' + S.devices.map(function (x) {
          var r = S.results[x.id];
          return '<figure><div class="es-fit" data-fit="' + x.id + '"></div><figcaption>' + esc(x.label) + (r ? stTag(r.status, firstReason(r) || STATUS_TXT[r.status]) : '<span class="st">Sem checagem</span>') + '</figcaption></figure>';
        }).join('') + '</div>';
        S.devices.forEach(function (x) { fitInto($('[data-fit="' + x.id + '"]', stage), x, sc); });
        return;
      }
      var dev = S.dev, scale = Math.min(1, avW / (dev.w + 20), avH / (dev.h + 20));
      var r = S.results[dev.id];
      stage.innerHTML = '<div class="es-devstate">' + (S.timeline ? '<span class="st info">Rascunho salvo com os tempos reais · o botão abre só uma demonstração do Pix</span>' :
        (r ? stTag(r.status, dev.label + ': ' + (firstReason(r) || 'tudo certo')) + (S.current ? '' : ' <span class="muted" style="font-size:12px">(da checagem anterior)</span>') : '<span class="st">' + esc(dev.label + ' · ' + dev.w + '×' + dev.h) + '</span>')) + '</div><div class="es-fit" id="es-fit"></div>';
      fitInto($('#es-fit'), dev, scale, S.timeline ? { src: S.timeline + '&_=' + Date.now() } : null);
      paintFold(scale);
    }
    function paintFold(scale) {
      var r = S.results[S.dev.id], fit = $('#es-fit'); if (!fit || !r || S.timeline) return;
      var px = 0; (r.reasons || []).forEach(function (x) { if (x.code === 'cta_below' || x.code === 'cta_cut') px = Math.max(px, x.px || 0); });
      if (!px) return;
      var y = 10 + S.dev.status + S.dev.top + S.dev.viewport_h; // borda de baixo da área visível
      var m = document.createElement('div'); m.className = 'es-fold'; m.style.top = Math.round(y * scale) + 'px';
      m.innerHTML = '<b>o botão começa ' + px + ' px abaixo daqui</b>';
      fit.appendChild(m);
    }
    function firstReason(r) {
      var x = (r.reasons || [])[0]; if (!x) return '';
      var t = String(x.text || ''); var i = t.indexOf(': '); return i > 0 && i < 20 ? t.slice(i + 2) : t;
    }

    /* ── Checagem automática (no próprio navegador) ─────────── */
    function renderChecks() {
      var when = $('#es-chk-when'), sum = $('#es-sum'), list = $('#es-devlist');
      if (!sum) return;
      var any = Object.keys(S.results).length;
      when.textContent = S.checking ? 'checando…' : (S.latest && S.latest.checked_at ? ago(S.latest.checked_at) : '');
      $('#es-run').disabled = S.checking;
      if (S.checking && !any) { sum.innerHTML = ''; list.innerHTML = S.devices.map(function () { return '<div><span class="skel" style="width:100%;height:30px"></span></div>'; }).join(''); return; }
      if (!any) { sum.innerHTML = ''; list.innerHTML = '<div class="empty" style="cursor:default"><b>Ainda não checada</b>Clique em "Checar agora" para medir a página nos 6 celulares.</div>'; $('#es-opt').disabled = true; return; }
      var arr = S.devices.map(function (x) { return S.results[x.id]; }).filter(Boolean);
      var bad = arr.filter(function (r) { return r.status === 'bad'; }), att = arr.filter(function (r) { return r.status === 'att'; });
      var stale = !S.current && !S.checking;
      sum.innerHTML = '<div class="banner es-sum ' + (bad.length ? 'bad' : att.length ? 'att' : '') + '">' +
        (bad.length ? '<b>' + bad.length + ' de ' + arr.length + ' aparelhos com problema.</b>' : att.length ? '<b>' + att.length + ' aparelho(s) pedem atenção.</b>' : '<b>Tudo certo nos ' + arr.length + ' aparelhos.</b>') +
        (stale ? '<span class="muted">O rascunho mudou depois desta checagem.</span>' : '') + '</div>';
      list.innerHTML = S.devices.map(function (x) {
        var r = S.results[x.id]; if (!r) return '';
        var reasons = (r.reasons || []).map(function (y) { var t = String(y.text || ''), i = t.indexOf(': '); return '<li class="' + esc(y.level) + '">' + esc(i > 0 && i < 20 ? t.slice(i + 2) : t) + '</li>'; }).join('');
        return '<div data-pick="' + x.id + '" class="' + (x.id === S.dev.id && !S.side ? 'on' : '') + '" tabindex="0" role="button" aria-label="Ver ' + esc(x.label) + '"><span class="st ' + r.status + '"></span><div><div class="t">' + esc(x.label) + ' <small>' + x.w + '×' + x.viewport_h + '</small></div>' +
          (reasons ? '<ul>' + reasons + '</ul>' : '<ul><li>Botão visível, textos dentro da caixa.</li></ul>') + '</div></div>';
      }).join('');
      $$('[data-pick]', list).forEach(function (el) {
        var go = function () { var b = $('[data-dev="' + el.dataset.pick + '"]'); if (b) b.click(); };
        el.addEventListener('click', go); el.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
      });
      $('#es-opt').disabled = !(bad.length || att.length) || !S.canEdit;
    }
    async function runChecks() {
      if (S.checking) { S.again = true; return; }
      S.checking = true; renderChecks();
      var prog = $('#es-prog'); prog.hidden = false; prog.firstChild.style.width = '4%';
      try {
        await flushSave();
        var done = 0, results = [];
        var queue = S.devices.slice();
        async function worker() {
          while (queue.length) {
            var dev = queue.shift();
            results.push(await measureDevice(dev));
            done++; prog.firstChild.style.width = Math.round(done / S.devices.length * 100) + '%';
          }
        }
        await Promise.all([worker(), worker(), worker()]);
        results.sort(function (a, b) { return S.devices.findIndex(function (x) { return x.id === a.device; }) - S.devices.findIndex(function (x) { return x.id === b.device; }); });
        S.metrics = {}; results.forEach(function (r) { S.metrics[r.device] = r.metrics; });
        var saved = await v2.api(API + '?action=save_checks', { method: 'POST', body: { action: 'save_checks', workspace_id: ws, offer_id: offerId, results: results } });
        S.latest = saved.check; S.results = {};
        saved.check.devices.forEach(function (r) { S.results[r.device] = r; });
        S.current = !S.dirty;
      } catch (e) {
        v2.toast('A checagem não terminou: ' + e.message);
      } finally {
        S.checking = false; prog.hidden = true; renderChecks();
        if (!S.timeline) { lastSize = ''; renderStage(); }
        if (S.again) { S.again = false; setTimeout(runChecks, 300); }
      }
    }
    function measureDevice(dev) {
      return new Promise(function (resolve) {
        var host = $('#es-host'), fr = document.createElement('iframe'), finished = false;
        fr.setAttribute('tabindex', '-1');
        fr.style.cssText = 'width:' + dev.w + 'px;height:' + dev.viewport_h + 'px;border:0;display:block;position:absolute;left:0;top:0';
        var timer = setTimeout(function () { end(fail(dev, 'não foi possível abrir a página para medir')); }, 15000);
        function end(r) { if (finished) return; finished = true; clearTimeout(timer); fr.remove(); resolve(r); }
        fr.addEventListener('load', async function () {
          try {
            send(fr); await wait(450); send(fr); await wait(650);
            var doc = fr.contentDocument;
            var st = doc.createElement('style');
            // Pula a linha do tempo: animações vão direto ao estado final.
            st.textContent = '*,*::before,*::after{animation-duration:0s!important;animation-delay:0s!important;animation-iteration-count:1!important;transition:none!important;scroll-behavior:auto!important}';
            doc.head.appendChild(st);
            if (doc.fonts && doc.fonts.ready) await Promise.race([doc.fonts.ready, wait(1500)]);
            await wait(120);
            end(measure(fr.contentWindow, dev));
          } catch (e) { end(fail(dev, 'erro ao medir (' + e.message + ')')); }
        });
        fr.src = PREVIEW_SRC + '&check=' + dev.id;
        host.appendChild(fr);
      });
    }
    function fail(dev, txt) { return { device: dev.id, status: 'att', reasons: [{ code: 'erro', level: 'att', text: dev.label + ': ' + txt }], metrics: {} }; }

    function measure(win, dev) {
      var doc = win.document, W = win.innerWidth, H = win.innerHeight, L = dev.label, reasons = [];
      var m = { cta_hidden_px: 0, title_overflow: false, title_lines: 0, cta_overflow: false, video_covers_card: false, card_video_overlap: 0, small_fonts: 0 };
      function add(code, level, text, px) { var x = { code: code, level: level, text: L + ': ' + text }; if (px != null) x.px = px; reasons.push(x); }
      function vis(el) {
        if (!el) return false;
        var r = el.getBoundingClientRect(); if (r.width < 1 || r.height < 1) return false;
        if (el.checkVisibility) return el.checkVisibility({ opacityProperty: true, visibilityProperty: true });
        var cs = win.getComputedStyle(el); return cs.visibility !== 'hidden' && cs.display !== 'none' && +cs.opacity > 0;
      }
      function textRects(el) { var rg = doc.createRange(); rg.selectNodeContents(el); return Array.prototype.slice.call(rg.getClientRects()).filter(function (r) { return r.width > 0 && r.height > 4; }); }
      function sticksOut(el, box) {
        var rs = textRects(el), b = box || { left: 0, right: W };
        return rs.some(function (r) { return r.right > b.right + 1.5 || r.left < b.left - 1.5; }) || (el.scrollWidth > el.clientWidth + 2 && win.getComputedStyle(el).overflowX !== 'visible');
      }
      // 1. Botão principal visível sem rolar
      var cta = doc.getElementById('btn-cta');
      if (!vis(cta)) add('cta_missing', 'bad', 'o botão principal não aparece na tela');
      else {
        var c = cta.getBoundingClientRect();
        if (c.top >= H - 1) { m.cta_hidden_px = Math.round(c.bottom - H); add('cta_below', 'bad', 'o botão fica ' + Math.round(c.top - H + c.height) + ' px abaixo da tela', Math.round(c.bottom - H)); }
        else if (c.bottom > H + 1) { m.cta_hidden_px = Math.round(c.bottom - H); add('cta_cut', 'bad', 'o botão fica atrás da barra do navegador (' + Math.round(c.bottom - H) + ' px escondidos)', Math.round(c.bottom - H)); }
        else if (c.bottom > H - 6) add('cta_tight', 'att', 'o botão encosta na barra do navegador (difícil de tocar)', 0);
        var lab = doc.getElementById('cta-label');
        if (lab && vis(lab) && sticksOut(lab, c)) { m.cta_overflow = true; add('cta_text', 'bad', 'o texto do botão sai da caixa'); }
      }
      // 2. Textos saindo da caixa
      var card = doc.getElementById('lx-booster'), cardOn = vis(card), cr = cardOn ? card.getBoundingClientRect() : null;
      var title = doc.getElementById('lx-bst-title');
      if (cardOn && vis(title)) {
        var tops = {}; textRects(title).forEach(function (r) { if (r.height > 12) tops[Math.round(r.top / 8)] = 1; });
        m.title_lines = Object.keys(tops).length;
        if (sticksOut(title, cr)) { m.title_overflow = true; add('title_text', 'att', 'o título do card sai da caixa'); }
        else if (m.title_lines > 1) add('title_lines', 'att', 'o título do card quebra em ' + m.title_lines + ' linhas');
      }
      if (cardOn) ['lx-bst-chance', 'lx-bst-txt', 'lx-bst-tag', 'lx-bst-save-val'].forEach(function (id) {
        var el = doc.getElementById(id); if (vis(el) && el.textContent.trim() && sticksOut(el, cr)) add('card_text', 'att', 'um texto do card sai da caixa (“' + el.textContent.trim().slice(0, 24) + '”)');
      });
      var head = doc.querySelector('.offer-headline');
      if (vis(head) && sticksOut(head)) add('head_text', 'att', 'o título do topo sai da tela');
      // 3. Letras menores que 12 px
      var rp = doc.getElementById('rp') || doc.body, tw = doc.createTreeWalker(rp, 4), node, small = {}, seen = 0;
      while ((node = tw.nextNode())) {
        var txt = node.nodeValue.replace(/\s+/g, ' ').trim(); if (txt.length < 2) continue;
        var el = node.parentElement; if (!vis(el)) continue;
        var r = el.getBoundingClientRect(); if (r.bottom < 0 || r.top > H) continue;
        var fs = parseFloat(win.getComputedStyle(el).fontSize);
        if (fs < 11.95 && !small[txt]) { small[txt] = fs; seen++; }
      }
      m.small_fonts = seen;
      if (seen) { var ex = Object.keys(small)[0]; add('small_font', 'att', seen + (seen === 1 ? ' texto' : ' textos') + ' com letra menor que 12 px (ex.: “' + ex.slice(0, 28) + '”, ' + String(small[ex]).replace('.', ',') + ' px)'); }
      // 4. Vídeo cobrindo o card
      var media = doc.getElementById('media-stage'), box = doc.getElementById('media-box');
      if (cardOn && vis(box)) {
        var pts = [[(cr.left + cr.right) / 2, (cr.top + cr.bottom) / 2], [cr.left + 14, cr.top + 14], [cr.right - 14, cr.top + 14], [cr.left + 14, cr.bottom - 14], [cr.right - 14, cr.bottom - 14]];
        var covered = pts.filter(function (p) {
          if (p[0] < 0 || p[1] < 0 || p[0] > W || p[1] > H) return false;
          var hit = doc.elementFromPoint(p[0], p[1]); return hit && !card.contains(hit) && media && media.contains(hit);
        }).length;
        if (covered >= 2) { m.video_covers_card = true; add('video_over', 'bad', 'o vídeo cobre o card do Booster'); }
        var vr = box.getBoundingClientRect(), vt = Math.max(0, vr.top), vb = Math.min(H, vr.bottom), area = Math.max(0, vb - vt) * Math.max(0, Math.min(W, vr.right) - Math.max(0, vr.left));
        var ix = Math.max(0, Math.min(vr.right, cr.right) - Math.max(vr.left, cr.left)), iy = Math.max(0, Math.min(vb, cr.bottom) - Math.max(vt, cr.top));
        m.card_video_overlap = area ? Math.round(ix * iy / area * 100) / 100 : 0;
        if (doc.documentElement.classList.contains('lx-horizontal') && m.card_video_overlap > 0.15) add('video_hidden', 'att', 'o card fica por cima de ' + Math.round(m.card_video_overlap * 100) + '% do vídeo');
      }
      var rank = { ok: 0, att: 1, bad: 2 }, status = 'ok';
      reasons.forEach(function (x) { if (rank[x.level] > rank[status]) status = x.level; });
      reasons.sort(function (a, b) { return rank[b.level] - rank[a.level]; });
      return { device: dev.id, status: status, reasons: reasons, metrics: m };
    }

    /* ── Otimizar ───────────────────────────────────────────── */
    async function openOptimize() {
      var btn = $('#es-opt'); btn.disabled = true;
      try {
        await flushSave();
        var results = S.devices.map(function (x) { var r = S.results[x.id]; return r ? { device: x.id, status: r.status, metrics: (S.metrics && S.metrics[x.id]) || metricsFromReasons(r) } : null; }).filter(Boolean);
        var opt = await v2.api(API + '?action=optimize', { method: 'POST', body: { action: 'optimize', workspace_id: ws, offer_id: offerId, theme: S.draft, results: results } });
        var ai = null; try { ai = await v2.api('/api/admin/ai-copy.php?workspace_id=' + ws); } catch (e) {}
        showOptimize(opt, ai && ai.configured);
      } catch (e) { v2.toast('Não foi possível otimizar: ' + e.message); }
      btn.disabled = false;
    }
    function metricsFromReasons(r) {
      var m = { cta_hidden_px: 0 };
      (r.reasons || []).forEach(function (x) {
        if (x.code === 'cta_below' || x.code === 'cta_cut') m.cta_hidden_px = Math.max(m.cta_hidden_px, x.px || 0);
        if (x.code === 'title_text') m.title_overflow = true;
        if (x.code === 'title_lines') m.title_lines = parseInt(String(x.text).replace(/\D+/g, ' ').trim().split(' ').pop(), 10) || 2;
        if (x.code === 'cta_text') m.cta_overflow = true;
        if (x.code === 'video_over') m.video_covers_card = true;
      });
      return m;
    }
    function showOptimize(opt, aiOn) {
      var sugs = (opt.suggestions || []).map(function (s) { return Object.assign({ on: true }, s); });
      var worst = S.devices.filter(function (x) { return x.id === (opt.summary && opt.summary.worst_device); })[0] || S.devices.filter(function (x) { var r = S.results[x.id]; return r && r.status === 'bad'; })[0] || S.dev;
      var body = '<p class="muted" style="margin:0">Regras fixas a partir da checagem. Escolha o que aplicar: vai só para o rascunho.</p>' +
        '<div class="es-opt"><div><div class="es-sugs" id="es-sugs"></div>' +
        (aiOn ? '<button type="button" class="btn sm" id="es-ai" style="margin-top:12px">Pedir à IA um título mais curto</button>' : '') +
        ((opt.notes || []).length ? '<p class="es-hint" style="margin-top:12px">' + opt.notes.map(esc).join('<br>') + '</p>' : '') + '</div>' +
        '<div class="es-ba"><figure><div class="es-fit" id="es-before"></div>Antes</figure><figure><div class="es-fit" id="es-after"></div>Depois</figure></div></div>';
      var md = v2.modal({ title: 'Otimizar para ' + worst.label, body: body, ok: 'Aplicar no rascunho', onOk: function () {
        var ch = {}; sugs.forEach(function (s) { if (s.on) s.changes.forEach(function (c) { ch[c.key] = c.after; }); });
        if (!Object.keys(ch).length) { v2.toast('Nada marcado para aplicar.'); return false; }
        applyChanges(ch); v2.toast('Aplicado no rascunho. Checando de novo…'); return true;
      } });
      md.el.querySelector('.modal').classList.add('es-wide');
      var afterTheme = function () { var t = Object.assign({}, S.draft); sugs.forEach(function (s) { if (s.on) s.changes.forEach(function (c) { t[c.key] = c.after; }); }); return t; };
      var sc = Math.min(0.42, 300 / (worst.h + 20));
      var beforeFr = fitInto(md.el.querySelector('#es-before'), worst, sc, { themeFn: function () { return S.draft; } });
      var afterFr = fitInto(md.el.querySelector('#es-after'), worst, sc, { themeFn: afterTheme });
      S.frames = S.frames.filter(function (f) { return f !== beforeFr && f !== afterFr; });
      function paintSugs() {
        var box = md.el.querySelector('#es-sugs');
        if (!sugs.length) { box.innerHTML = '<div class="empty" style="padding:24px 10px"><b>Nada para otimizar com as regras</b>Os problemas encontrados não se resolvem só com estes ajustes.</div>'; return; }
        box.innerHTML = sugs.map(function (s, i) {
          return '<label class="es-sug"><input type="checkbox" data-i="' + i + '"' + (s.on ? ' checked' : '') + '><div><b>' + esc(s.label) + (s.ai ? ' <span class="tag info">IA</span>' : '') + '</b><p>' + esc(s.why) + '</p><div class="es-diff">' +
            s.changes.map(function (c) { return '<span>' + esc(c.label) + '</span><div><s>' + esc(c.before === '' ? '(vazio)' : c.before) + '</s> → <em>' + esc(c.after === '' ? '(escondida)' : c.after) + '</em></div>'; }).join('') + '</div></div></label>';
        }).join('');
        $$('input[data-i]', box).forEach(function (cb) { cb.addEventListener('change', function () { sugs[+cb.dataset.i].on = cb.checked; send(afterFr, afterTheme()); }); });
      }
      paintSugs();
      var aiBtn = md.el.querySelector('#es-ai');
      if (aiBtn) aiBtn.addEventListener('click', async function () {
        aiBtn.disabled = true; aiBtn.textContent = 'Pensando…';
        var cur = S.draft.lx_booster_title || o.title;
        try {
          var r = await v2.api('/api/admin/ai-copy.php?workspace_id=' + ws + (o.campaign_id ? '&campaign_id=' + o.campaign_id : ''), { method: 'POST', body: {
            brief: 'Sugira no campo title um título bem curto (no máximo 14 caracteres) para o card do Booster desta oferta, mantendo o nome do produto. Os outros campos podem repetir os textos atuais.',
            context: { title: String(cur).slice(0, 160), subtitle: String(o.subtitle || '').slice(0, 240), offer_headline_start: String(o.theme.offer_headline_start || '').slice(0, 100),
              offer_headline_highlight: String(o.theme.offer_headline_highlight || '').slice(0, 100), cta_label: String(S.draft.cta_label || '').slice(0, 80), cta_subtext: String(o.theme.cta_subtext || '').slice(0, 160),
              price: o.price, quota_count: o.quota_count } } });
          var t = String((r.suggestion && r.suggestion.title) || '').replace(/\s+/g, ' ').trim();
          if (!t) throw new Error('a IA não devolveu um título');
          sugs = sugs.filter(function (s) { return s.id !== 'title'; });
          sugs.unshift({ id: 'title', ai: true, on: true, label: 'Título mais curto (sugestão da IA)', why: t.length > 18 ? 'Ainda passa de 18 letras: confira antes de aplicar.' : 'Confira antes de aplicar.', changes: [{ key: 'lx_booster_title', label: 'Título do card', before: cur, after: t.slice(0, 120) }] });
          paintSugs(); send(afterFr, afterTheme());
          aiBtn.textContent = 'Pedir outra sugestão';
        } catch (e) { v2.toast('IA indisponível: ' + e.message); aiBtn.textContent = 'Pedir à IA um título mais curto'; }
        aiBtn.disabled = false;
      });
    }

    /* ── Abrir no meu celular (QR) ──────────────────────────── */
    async function previewLink() {
      var r = await v2.api(API + '?action=preview_link', { method: 'POST', body: { action: 'preview_link', workspace_id: ws, offer_id: offerId } });
      S.previewUrl = r.url; return r.path;
    }
    async function openQr() {
      var b = $('#es-qr'); b.disabled = true;
      try {
        await flushSave(); await previewLink();
        var svg = window.estudioQR ? estudioQR.svg(S.previewUrl, { size: 196, label: 'QR da prévia no celular', dark: '#05153F', light: '#FFFFFF' }) : '';
        var md = v2.modal({ title: 'Abrir no meu celular', body:
          '<div class="es-qr"><div class="es-qr-tile">' + svg + '</div><div class="es-qr-txt"><span>Aponte a câmera do celular para o código. Abre o <b>rascunho salvo</b> com os tempos reais do card e do botão.</span>' +
          '<span class="es-hint">Vale por 24 horas. Sem Pix de verdade e sem contar visita.</span>' +
          '<span class="es-inline"><input class="input" readonly value="' + esc(S.previewUrl) + '" aria-label="Link da prévia"><button type="button" class="btn sm" id="es-copy">Copiar</button></span></div></div>' });
        md.el.querySelector('#es-copy').addEventListener('click', function () {
          var inp = md.el.querySelector('.es-qr-txt input'); inp.select();
          (navigator.clipboard ? navigator.clipboard.writeText(S.previewUrl) : Promise.reject()).then(function () { v2.toast('Link copiado.'); }).catch(function () { document.execCommand('copy'); v2.toast('Link copiado.'); });
        });
      } catch (e) { v2.toast('Não foi possível gerar o link: ' + e.message); }
      b.disabled = false;
    }

    /* ── Histórico ──────────────────────────────────────────── */
    async function openHistory() {
      var md = v2.modal({ title: 'Histórico', body: '<div class="es-hist" id="es-hist-list"><div><span class="skel" style="width:100%;height:16px"></span></div><div><span class="skel" style="width:100%;height:16px"></span></div></div>' });
      try {
        var h = await v2.api(API + '?action=history&workspace_id=' + ws + '&offer_id=' + offerId);
        var box = md.el.querySelector('#es-hist-list');
        if (!h.events.length) { box.innerHTML = '<div class="empty" style="border:0;display:block"><b>Sem histórico ainda</b>As checagens e publicações aparecem aqui.</div>'; return; }
        box.innerHTML = h.events.map(function (e) {
          var lead = e.type === 'check' ? stTag(e.status, 'Checagem') : e.type === 'publish' ? '<span class="tag ok">Publicação</span>' : '<span class="tag info">Edição</span>';
          return '<div>' + lead + '<span>' + esc(e.text) + (e.type === 'check' && e.version === h.version ? ' <span class="muted">· versão atual</span>' : '') + '</span><span class="when">' + esc(v2.date(e.at, true)) + '</span></div>';
        }).join('');
      } catch (e) { md.el.querySelector('#es-hist-list').innerHTML = '<div class="banner bad">' + esc(e.message) + '</div>'; }
    }

    /* ── Publicar ───────────────────────────────────────────── */
    function openPublish() {
      var arr = Object.keys(S.results).map(function (k) { return S.results[k]; });
      var bad = arr.filter(function (r) { return r.status === 'bad'; }).length;
      var warn = !arr.length ? '<div class="banner att" style="margin-top:12px">Esta versão ainda não foi checada nos celulares.</div>'
        : bad ? '<div class="banner bad" style="margin-top:12px">' + bad + ' aparelho(s) com problema na última checagem. Dá para publicar mesmo assim.</div>'
        : (!S.current ? '<div class="banner att" style="margin-top:12px">O rascunho mudou depois da última checagem.</div>' : '<div class="banner" style="margin-top:12px"><span class="st ok">Checagem em dia: tudo certo nos celulares.</span></div>');
      v2.modal({ title: 'Publicar esta versão?', body: '<p class="muted" style="margin:0">Quem abrir ' + esc(o.slug ? '/o/' + o.slug : 'a página') + ' passa a ver o rascunho atual na hora.</p>' + warn, ok: 'Publicar agora', onOk: async function () {
        await flushSave();
        var r = await v2.api(API + '?action=publish', { method: 'POST', body: Object.assign(payload(), { action: 'publish' }) });
        o.is_published = true; o.published_at = r.published_at; o.published_theme = Object.assign({}, r.theme); S.version = r.version; S.dirty = false;
        paintPub(); paintSaved(); buildForm();
        v2.toast('Publicado. A página já está no ar.');
        return true;
      } });
    }
  }

  function debounce(fn, ms) { var t; return function () { clearTimeout(t); var a = arguments; t = setTimeout(function () { fn.apply(null, a); }, ms); }; }
})();
