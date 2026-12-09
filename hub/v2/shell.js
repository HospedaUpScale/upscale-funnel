/* upScale 2.0 — moldura do painel novo (menu, topo, tema) e utilitários.
   Uso em cada tela:
     <html lang="pt-BR"> ... <link rel="stylesheet" href="/hub/v2/app.css">
     <body data-page="financeiro" data-title="Financeiro">
       <main class="v2-main" id="page"> ...conteúdo da tela... </main>
       <script src="/hub/v2/shell.js"></script>
       <script> v2.ready(async (me) => { ... }); </script>
   O shell embrulha o <main> com menu lateral e topo, aplica o tema salvo e
   expõe window.v2: api, me, brl, pct, int, date, esc, toast, modal, theme. */
(function () {
  'use strict';
  var THEME_KEY = 'upscale_v2_theme';
  var saved = null;
  try { saved = localStorage.getItem(THEME_KEY); } catch (e) {}
  var dark = saved ? saved === 'dark' : (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.classList.toggle('dark', !!dark);

  var I = {
    home: '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
    users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.4 3.4-5.5 6.5-5.5s5.7 2.1 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.8c1.8.8 3 2.6 3.5 5.2"/>',
    trophy: '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 6H4.5a3 3 0 0 0 3.5 4M16 6h3.5a3 3 0 0 1-3.5 4M12 13v4M8.5 20h7"/>',
    wallet: '<rect x="3" y="5.5" width="18" height="13" rx="2.5"/><path d="M3 10h18M15.5 14.5h2.5"/>',
    link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
    bell: '<path d="M6 9a6 6 0 0 1 12 0c0 6 2.5 7.5 2.5 7.5h-17S6 15 6 9"/><path d="M10 20a2 2 0 0 0 4 0"/>',
    alert: '<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.2v.3"/>',
    phone: '<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/>',
    team: '<circle cx="12" cy="8" r="4"/><path d="M4.5 21c1-4 4-6 7.5-6s6.5 2 7.5 6"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M5.3 18.7l1.4-1.4M17.3 6.7l1.4-1.4"/>',
    moon: '<path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/>',
    old: '<path d="M9 14 4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 0 12h-3"/>',
    flow: '<rect x="3" y="4" width="6" height="5" rx="1.5"/><rect x="15" y="4" width="6" height="5" rx="1.5"/><rect x="9" y="15" width="6" height="5" rx="1.5"/><path d="M9 6.5h6M18 9v2.5a1.5 1.5 0 0 1-1.5 1.5H12v2"/>',
    live: '<circle cx="12" cy="12" r="2.5"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14"/>'
  };
  function svg(n) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (I[n] || '') + '</svg>'; }

  /* Menu: todas as telas já estão aqui, cada equipe só cria o arquivo da sua. */
  var NAV = [
    { sec: 'Agência', items: [
      { id: 'visao', label: 'Visão geral', href: '/hub/v2/index.html', icon: 'home' },
      { id: 'clientes', label: 'Clientes', href: '/hub/v2/clientes.html', icon: 'users' },
      { id: 'ranking', label: 'Ranking', href: '/hub/v2/ranking.html', icon: 'trophy' },
      { id: 'financeiro', label: 'Financeiro', href: '/hub/v2/financeiro.html', icon: 'wallet', roles: ['super_admin'] },
      { id: 'parceiros', label: 'Parceiros', href: '/hub/v2/parceiros.html', icon: 'link', roles: ['super_admin'] }
    ]},
    { sec: 'Workspace do cliente', items: [
      { id: 'funil', label: 'Funil de vendas', href: '/hub/v2/funil.html', icon: 'flow', ws: true },
      { id: 'live', label: 'Live', href: '/hub/v2/live.html', icon: 'live', ws: true },
      { id: 'estudio', label: 'Estúdio de páginas', href: '/hub/v2/estudio.html', icon: 'phone', ws: true }
    ]},
    { sec: 'Operação', items: [
      { id: 'alertas', label: 'Alertas', href: '/hub/v2/alertas.html', icon: 'bell', badge: 'alerts' },
      { id: 'erros', label: 'Central de erros', href: '/hub/v2/erros.html', icon: 'alert', badge: 'errors' },
      { id: 'equipe', label: 'Equipe', href: '/hub/v2/equipe.html', icon: 'team', roles: ['super_admin'] }
    ]}
  ];
  var ROLE_LABEL = { super_admin: 'Super admin', account_manager: 'Gestor de contas', operator: 'Operador', partner_admin: 'Parceiro', merchant_admin: 'Cliente' };

  function token() { try { return localStorage.getItem('upscale_admin_token') || ''; } catch (e) { return ''; } }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  function api(url, opt) {
    opt = opt || {};
    var h = Object.assign({}, opt.headers || {});
    var t = token();
    if (t) { h.Authorization = 'Bearer ' + t; h['X-Admin-Token'] = t; }
    var body = opt.body;
    if (body && typeof body === 'object' && !(body instanceof FormData)) { body = JSON.stringify(body); h['Content-Type'] = 'application/json'; }
    return fetch(url, Object.assign({}, opt, { headers: h, body: body, cache: 'no-store' })).then(function (r) {
      return r.text().then(function (txt) {
        var d = null; try { d = txt ? JSON.parse(txt) : null; } catch (e) {}
        if (r.status === 401) { location.href = '/hub/?next=' + encodeURIComponent(location.pathname); throw new Error('Sessão expirada'); }
        if (!r.ok || !d) { var err = new Error((d && (d.error || d.message)) || ('HTTP ' + r.status)); err.status = r.status; err.data = d; throw err; }
        return d;
      });
    });
  }

  var nf = function (o) { return new Intl.NumberFormat('pt-BR', o); };
  function brl(v, cents) { return nf({ style: 'currency', currency: 'BRL', minimumFractionDigits: cents ? 2 : 0, maximumFractionDigits: cents ? 2 : 0 }).format(+v || 0); }
  function pct(v, d) { return nf({ maximumFractionDigits: d == null ? 1 : d }).format(+v || 0) + '%'; }
  function int(v) { return nf({ maximumFractionDigits: 0 }).format(+v || 0); }
  function date(v, withTime) { if (!v) return '—'; var sv = String(v); if (/^\d{4}-\d{2}-\d{2}$/.test(sv)) sv += 'T00:00'; var d = new Date(sv.replace(' ', 'T')); if (isNaN(d)) return esc(v); return d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' }) + (withTime ? ' ' + d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : ''); }
  function signed(v, fmt) { v = +v || 0; return (v > 0 ? '+' : v < 0 ? '−' : '') + (fmt || pct)(Math.abs(v)); }

  function toast(msg) {
    var el = document.createElement('div'); el.className = 'toast'; el.setAttribute('role', 'status'); el.textContent = msg;
    document.body.appendChild(el); setTimeout(function () { el.remove(); }, 3200);
  }
  /* modal({ title, body (html), ok: 'Salvar', onOk: async () => true }) */
  function modal(o) {
    var s = document.createElement('div'); s.className = 'scrim';
    s.innerHTML = '<div class="modal" role="dialog" aria-modal="true"><h3>' + esc(o.title) + '</h3><div class="mb">' + (o.body || '') + '</div><div class="foot"><button class="btn" data-x>' + esc(o.cancel || (o.ok ? 'Cancelar' : 'Fechar')) + '</button>' + (o.ok ? '<button class="btn pri" data-ok>' + esc(o.ok) + '</button>' : '') + '</div></div>';
    function close() { s.remove(); }
    s.addEventListener('click', function (e) { if (e.target === s || e.target.hasAttribute('data-x')) close(); });
    var ok = s.querySelector('[data-ok]');
    if (ok) ok.addEventListener('click', function () { ok.disabled = true; Promise.resolve(o.onOk ? o.onOk(s) : true).then(function (r) { if (r !== false) close(); else ok.disabled = false; }).catch(function (e) { ok.disabled = false; toast(e.message); }); });
    document.body.appendChild(s); var f = s.querySelector('input,select,textarea'); if (f) f.focus();
    return { el: s, close: close };
  }
  function setTheme(d) { document.documentElement.classList.toggle('dark', d); try { localStorage.setItem(THEME_KEY, d ? 'dark' : 'light'); } catch (e) {} paintThemeBtn(); }
  function paintThemeBtn() { var b = document.getElementById('v2-theme'); if (b) { var d = document.documentElement.classList.contains('dark'); b.innerHTML = svg(d ? 'sun' : 'moon'); b.setAttribute('aria-label', d ? 'Usar tema claro' : 'Usar tema escuro'); } }

  function frame(me) {
    var body = document.body, page = body.dataset.page || '', main = document.getElementById('page');
    if (body.dataset.layout === 'bare' || !main) return; // páginas públicas e portal do parceiro montam a própria moldura
    var role = me.role || 'super_admin';
    var nav = NAV.map(function (s) {
      var items = s.items.filter(function (i) { return !i.roles || i.roles.indexOf(role) >= 0; });
      if (!items.length) return '';
      return '<div class="v2-sec"><h6>' + s.sec + '</h6>' + items.map(function (i) {
        var n = i.badge && me.badges ? me.badges[i.badge] : 0;
        return '<a class="v2-nav' + (i.id === page ? ' on' : '') + '" href="' + i.href + '"' + (i.id === page ? ' aria-current="page"' : '') + '>' + svg(i.icon) + esc(i.label) + (n ? '<span class="cnt alert">' + n + '</span>' : '') + '</a>';
      }).join('') + '</div>';
    }).join('');
    var name = me.name || 'upScale';
    var ini = name.split(/\s+/).map(function (w) { return w[0]; }).slice(0, 2).join('').toUpperCase();
    var wrap = document.createElement('div'); wrap.className = 'v2';
    wrap.innerHTML =
      '<aside class="v2-side"><div class="v2-brand"><img src="/hub/v2/img/logo-upscale-white.svg" alt="upScale"></div>' +
      '<div style="font-size:11.5px;color:var(--side-muted);padding:0 8px;margin-top:-14px">Agência' + (me.client_count ? ' · ' + me.client_count + ' clientes' : '') + '</div>' + nav +
      '<a class="v2-nav" href="/hub/?ui=novo">' + svg('old') + 'Painel antigo</a>' +
      '<div class="v2-user"><span class="avatar">' + esc(ini) + '</span><div><b>' + esc(name) + '</b><span>' + esc(ROLE_LABEL[role] || role) + '</span></div></div></aside>' +
      '<div class="v2-body"><header class="v2-top"><div class="v2-crumb">' + esc(body.dataset.crumb || 'Agência') + ' / <b>' + esc(body.dataset.title || document.title) + '</b></div>' +
      (body.dataset.scope === 'workspace' ? wsPicker(me) : '') + '<button class="v2-search" type="button" id="v2-search">' + svg('search') + 'Buscar cliente, fatura, erro<kbd>Ctrl K</kbd></button>' +
      '<button class="icon-btn" type="button" id="v2-theme"></button></header></div>';
    body.insertBefore(wrap, main);
    wrap.querySelector('.v2-body').appendChild(main);
    paintThemeBtn();
    var pk = document.getElementById('v2-ws');
    if (pk) pk.addEventListener('change', function () { try { localStorage.setItem(WS_KEY, pk.value); } catch (e) {} var u = new URL(location.href); u.searchParams.set('ws', pk.value); location.href = u.toString(); });
    document.getElementById('v2-theme').addEventListener('click', function () { setTheme(!document.documentElement.classList.contains('dark')); });
    var openSearch = function () { document.dispatchEvent(new CustomEvent('v2:search')); };
    document.getElementById('v2-search').addEventListener('click', openSearch);
    document.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); openSearch(); } });
    if (!window.__v2SearchLoaded && !document.querySelector('script[src$="/hub/v2/search.js"]')) { var ss = document.createElement('script'); ss.src = '/hub/v2/search.js'; document.head.appendChild(ss); }
  }

  /* Workspace atual (telas da camada "Workspace do cliente"): ?ws= na URL, senão o último usado, senão o primeiro cliente. */
  var WS_KEY = 'upscale_v2_ws';
  function clients(m) { return (m.workspaces || m.accessible_workspaces || []).filter(function (w) { return w.type !== 'super_admin' && w.type !== 'partner_whitelabel'; }); }
  function wsId(m) {
    var q = +new URLSearchParams(location.search).get('ws') || 0, s = 0;
    try { s = +localStorage.getItem(WS_KEY) || 0; } catch (e) {}
    var list = m ? clients(m) : [], ok = function (id) { return !list.length || list.some(function (w) { return +w.id === id; }); };
    var id = (q && ok(q)) ? q : (s && ok(s)) ? s : (list[0] ? +list[0].id : (q || s || 0));
    try { if (id) localStorage.setItem(WS_KEY, id); } catch (e) {}
    return id;
  }
  function wsPicker(m) {
    var list = clients(m); if (!list.length) return '';
    var cur = wsId(m);
    return '<label class="v2-ws"><span class="muted" style="font-size:12px">Cliente</span><select id="v2-ws" class="input" style="height:34px;border-radius:999px;min-width:200px">' + list.map(function (w) { return '<option value="' + w.id + '"' + (+w.id === cur ? ' selected' : '') + '>' + esc(w.name) + '</option>'; }).join('') + '</select></label>';
  }

  var meP = null;
  function me() {
    if (!meP) meP = api('/api/admin/auth-status.php').then(function (d) {
      var ws = d.workspaces || d.accessible_workspaces || [];
      return Object.assign({}, d, { role: d.role, name: d.user_name || d.name || (d.user && d.user.name) || 'Lucas', client_count: ws.filter ? ws.filter(function (w) { return w.type !== 'super_admin' && w.type !== 'partner_whitelabel'; }).length : 0, badges: d.badges || {} });
    });
    return meP;
  }
  function ready(fn) {
    var go = function () {
      if (!token()) { location.href = '/hub/?next=' + encodeURIComponent(location.pathname); return; }
      me().then(function (m) {
        if (m.role === 'partner_admin' && document.body.dataset.page !== 'parceiro') { location.href = '/hub/v2/parceiro.html'; return; }
        frame(m); if (fn) fn(m);
      }).catch(function (e) { frame({}); toast('Não foi possível carregar: ' + e.message); });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
  }

  window.v2 = { api: api, me: me, ws: function () { return meP ? meP.then(wsId) : Promise.resolve(wsId(null)); }, clients: function () { return me().then(clients); }, ready: ready, brl: brl, pct: pct, int: int, date: date, signed: signed, esc: esc, toast: toast, modal: modal, svg: svg, setTheme: setTheme };
})();
