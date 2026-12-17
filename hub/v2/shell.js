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
    check: '<path d="M12 3l7.5 3v5.5c0 4.6-3.1 8-7.5 9.5-4.4-1.5-7.5-4.9-7.5-9.5V6z"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
    menu: '<path d="M4 7h16M4 12h16M4 17h16"/>',
    close: '<path d="M6 6l12 12M18 6 6 18"/>',
    pulse: '<path d="M3 12h4l2.5-6 4 12 2.5-6H21"/>',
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
      { id: 'saude', label: 'Saúde', href: '/hub/v2/saude.html', icon: 'pulse', badge: 'health' },
      { id: 'alertas', label: 'Alertas', href: '/hub/v2/alertas.html', icon: 'bell', badge: 'alerts' },
      { id: 'erros', label: 'Central de erros', href: '/hub/v2/erros.html', icon: 'alert', badge: 'errors' },
      { id: 'aprovacoes', label: 'Aprovações', href: '/hub/v2/aprovacoes.html', icon: 'check', badge: 'approvals', roles: ['super_admin'] },
      { id: 'equipe', label: 'Equipe', href: '/hub/v2/equipe.html', icon: 'team', roles: ['super_admin'] }
    ]}
  ];
  var ROLE_LABEL = { super_admin: 'Super admin', account_manager: 'Gestor de contas', operator: 'Operador', partner_admin: 'Parceiro', merchant_admin: 'Cliente' };

  // Sessão: o token fica num cookie HttpOnly (o JavaScript não lê). 'upscale_admin_session' só marca que há login.
  // token() é a cópia antiga em localStorage (logins de antes da mudança); some quando a sessão passa para o cookie.
  function token() { try { return localStorage.getItem('upscale_admin_token') || ''; } catch (e) { return ''; } }
  function logged() { try { return !!token() || localStorage.getItem('upscale_admin_session') === '1'; } catch (e) { return false; } }
  function forget() { try { localStorage.removeItem('upscale_admin_token'); localStorage.removeItem('upscale_admin_session'); sessionStorage.removeItem('upscale_v2_me'); } catch (e) {} }
  function logout(all) {
    var p = all ? api('/api/admin/sessions.php', { method: 'POST', body: { action: 'revoke_all' } }) : api('/api/admin/logout.php', { method: 'POST', body: {} });
    return p.catch(function () {}).then(function () { forget(); location.href = '/hub/v2/login.html'; });
  }
  // Verificação em duas etapas (app autenticador) do próprio usuário.
  function twoFactor() {
    var A = '/api/admin/two-factor.php';
    var codeField = '<label class="field" style="margin-top:12px">Código de 6 dígitos do app<input id="tf-code" inputmode="numeric" autocomplete="one-time-code" maxlength="12"></label>';
    api(A).then(function (st) {
      if (st.enabled) {
        modal({ title: 'Verificação em duas etapas: ativa', ok: 'Desativar',
          body: '<p class="muted" style="margin:0">O login pede o código do app autenticador. Códigos de recuperação restantes: <b>' + st.recovery_left + '</b>.</p>' +
            '<p class="muted" style="font-size:13px">Para desativar, digite um código do app (ou um de recuperação).</p>' + codeField,
          onOk: function (m) { return api(A, { method: 'POST', body: { action: 'disable', code: m.querySelector('#tf-code').value } }).then(function () { toast('Verificação em duas etapas desativada.'); }); } });
        return;
      }
      api(A, { method: 'POST', body: { action: 'start' } }).then(function (r) {
        modal({ title: 'Ativar verificação em duas etapas', ok: 'Ativar',
          body: '<p class="muted" style="margin:0 0 10px">1. No app autenticador (Google Authenticator, Authy, 1Password…), leia o QR ou digite a chave.</p>' +
            '<div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap"><img src="' + esc(r.qr_svg) + '" alt="QR da verificação em duas etapas" width="160" height="160" style="background:#fff;border-radius:8px">' +
            '<code style="word-break:break-all;font-size:12.5px;max-width:220px">' + esc(r.secret.replace(/(.{4})/g, '$1 ').trim()) + '</code></div>' +
            '<p class="muted" style="margin:12px 0 0">2. Digite o código que o app mostra agora.</p>' + codeField,
          onOk: function (m) {
            return api(A, { method: 'POST', body: { action: 'confirm', code: m.querySelector('#tf-code').value } }).then(function (c) {
              modal({ title: 'Guarde seus códigos de recuperação',
                body: '<p class="muted" style="margin:0 0 10px">Cada um entra uma vez, se você perder o celular. Eles não aparecem de novo: copie para um lugar seguro.</p>' +
                  '<pre style="font-size:14px;line-height:1.7;margin:0">' + esc(c.recovery_codes.join('\n')) + '</pre>' });
            });
          } });
      });
    }).catch(function (e) { toast(e.message); });
  }

  // Login antigo (token legível em localStorage): passa a sessão para o cookie e apaga a cópia.
  function adopt() {
    if (!token()) return Promise.resolve();
    return api('/api/admin/sessions.php', { method: 'POST', body: { action: 'adopt' } }).then(function () {
      try { localStorage.setItem('upscale_admin_session', '1'); localStorage.removeItem('upscale_admin_token'); } catch (e) {}
    }).catch(function () {});
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  function api(url, opt) {
    opt = opt || {};
    var h = Object.assign({}, opt.headers || {});
    var t = token();
    if (t) { h.Authorization = 'Bearer ' + t; h['X-Admin-Token'] = t; }
    h['X-Requested-With'] = 'upscale-hub'; // com a sessão em cookie, a API só aceita escrita com este cabeçalho
    var body = opt.body;
    if (body && typeof body === 'object' && !(body instanceof FormData)) { body = JSON.stringify(body); h['Content-Type'] = 'application/json'; }
    return fetch(url, Object.assign({}, opt, { headers: h, body: body, cache: 'no-store' })).then(function (r) {
      return r.text().then(function (txt) {
        var d = null; try { d = txt ? JSON.parse(txt) : null; } catch (e) {}
        if (r.status === 401) { forget(); location.href = '/hub/v2/login.html?next=' + encodeURIComponent(location.pathname); throw new Error('Sessão expirada'); }
        // Operação sem volta (apagar cliente, estorno ou repasse alto): pede o código das 2 etapas e repete o pedido.
        if (r.status === 409 && d && d.code === 'second_factor_required' && opt.body && typeof opt.body === 'object') return askCode(d).then(function (c) { return api(url, Object.assign({}, opt, { body: Object.assign({}, opt.body, { approval_secret: c }) })); });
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
  function askCode(d) {
    return new Promise(function (ok, no) {
      var sent = false;
      modal({ title: 'Confirme com as 2 etapas', ok: 'Confirmar', onClose: function () { if (!sent) no(new Error('Operação não confirmada. Nada foi alterado.')); },
        body: '<p style="margin:4px 0 12px">' + esc(d.wrong ? d.message : 'Esta operação não tem volta. Digite o código do aplicativo autenticador.') + '</p><label class="field">Código<input id="ap-code" inputmode="numeric" autocomplete="one-time-code" maxlength="20"></label>',
        onOk: function (s) { var c = s.querySelector('#ap-code').value.trim(); if (!c) { toast('Digite o código.'); return false; } sent = true; ok(c); } });
    });
  }
  /* modal({ title, body (html), ok: 'Salvar', onOk: async () => true }) */
  function modal(o) {
    var s = document.createElement('div'); s.className = 'scrim';
    s.innerHTML = '<div class="modal" role="dialog" aria-modal="true"><h3>' + esc(o.title) + '</h3><div class="mb">' + (o.body || '') + '</div><div class="foot"><button class="btn" data-x>' + esc(o.cancel || (o.ok ? 'Cancelar' : 'Fechar')) + '</button>' + (o.ok ? '<button class="btn pri" data-ok>' + esc(o.ok) + '</button>' : '') + '</div></div>';
    function close() { s.remove(); if (o.onClose) o.onClose(); }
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
      '<div class="v2-user"><span class="avatar">' + esc(ini) + '</span><div><b>' + esc(name) + '</b><span>' + esc(ROLE_LABEL[role] || role) + '</span>' +
      '<span class="v2-out"><button type="button" data-out="1">Sair</button> · <button type="button" data-out="all" title="Encerra o login em todos os navegadores e aparelhos">Sair de todos</button> · <button type="button" data-out="2fa" title="Verificação em duas etapas">2 etapas</button></span></div></div></aside>' +
      '<div class="v2-body"><header class="v2-top"><img class="m-logo" src="/hub/v2/img/logo-upscale.svg" alt="upScale"><b class="m-title">' + esc(body.dataset.title || document.title) + '</b>' + cliSwitch(me) + '<div class="v2-crumb">' + esc(body.dataset.crumb || 'Agência') + ' / <b>' + esc(body.dataset.title || document.title) + '</b></div>' +
      '<button class="v2-search" type="button" id="v2-search">' + svg('search') + 'Buscar cliente, fatura, erro<kbd>Ctrl K</kbd></button>' +
      '<button class="icon-btn" type="button" id="v2-theme"></button></header></div>';
    // Celular: barra de abas embaixo (4 telas principais + Mais) e folha com o menu completo.
    var flat = []; NAV.forEach(function (s) { s.items.forEach(function (i) { if (!i.roles || i.roles.indexOf(role) >= 0) flat.push(i); }); });
    var TAB_IDS = ['visao', 'clientes', 'funil', 'saude'];
    var tabs = TAB_IDS.map(function (id) { return flat.filter(function (i) { return i.id === id; })[0]; }).filter(Boolean);
    var shortLabel = { visao: 'Início', clientes: 'Clientes', funil: 'Funil', saude: 'Saúde' };
    var badgeOf = function (i) { return i.badge && me.badges ? (me.badges[i.badge] || 0) : 0; };
    var moreBadge = flat.filter(function (i) { return TAB_IDS.indexOf(i.id) < 0; }).reduce(function (a, i) { return a + badgeOf(i); }, 0);
    var inTabs = TAB_IDS.indexOf(page) >= 0;
    var tabbar = document.createElement('nav'); tabbar.className = 'm-tabs'; tabbar.setAttribute('aria-label', 'Menu principal');
    tabbar.innerHTML = tabs.map(function (i) {
      var n = badgeOf(i);
      return '<a href="' + i.href + '"' + (i.id === page ? ' class="on" aria-current="page"' : '') + '>' + svg(i.icon) + '<span>' + esc(shortLabel[i.id] || i.label) + '</span>' + (n ? '<i>' + n + '</i>' : '') + '</a>';
    }).join('') + '<button type="button" id="m-more"' + (!inTabs ? ' class="on"' : '') + '>' + svg('menu') + '<span>Mais</span>' + (moreBadge ? '<i>' + moreBadge + '</i>' : '') + '</button>';
    var sheet = document.createElement('div'); sheet.className = 'm-sheet'; sheet.hidden = true;
    sheet.innerHTML = '<div class="m-sheet-in" role="dialog" aria-modal="true" aria-label="Menu"><div class="m-sheet-h"><span class="avatar">' + esc(ini) + '</span><div><b>' + esc(name) + '</b><span>' + esc(ROLE_LABEL[role] || role) + '</span></div><button type="button" class="icon-btn" data-close aria-label="Fechar">' + svg('close') + '</button></div>' +
      NAV.map(function (s) {
        var items = s.items.filter(function (i) { return !i.roles || i.roles.indexOf(role) >= 0; });
        if (!items.length) return '';
        return '<h6>' + s.sec + '</h6><div class="m-grid">' + items.map(function (i) {
          var n = badgeOf(i);
          return '<a href="' + i.href + '"' + (i.id === page ? ' class="on"' : '') + '>' + svg(i.icon) + '<span>' + esc(i.label) + '</span>' + (n ? '<i>' + n + '</i>' : '') + '</a>';
        }).join('') + '</div>';
      }).join('') + '<div class="v2-out m-out"><button type="button" data-out="1">Sair</button> · <button type="button" data-out="all">Sair de todos os aparelhos</button> · <button type="button" data-out="2fa">Verificação em 2 etapas</button></div></div>';
    var openSheet = function () { sheet.hidden = false; requestAnimationFrame(function () { sheet.classList.add('open'); }); document.documentElement.classList.add('m-lock'); };
    var closeSheet = function () { sheet.classList.remove('open'); document.documentElement.classList.remove('m-lock'); setTimeout(function () { sheet.hidden = true; }, 220); };
    tabbar.querySelector('#m-more').addEventListener('click', openSheet);
    sheet.addEventListener('click', function (e) { if (e.target === sheet || e.target.closest('[data-close]')) closeSheet(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !sheet.hidden) closeSheet(); });
    [wrap, sheet].forEach(function (el) {
      el.addEventListener('click', function (e) {
        var b = e.target.closest('[data-out]'); if (!b) return;
        if (b.dataset.out === '2fa') { twoFactor(); return; }
        var all = b.dataset.out === 'all';
        if (all && !confirm('Encerrar o login em todos os navegadores e aparelhos (inclusive este)?')) return;
        logout(all);
      });
    });
    body.appendChild(tabbar); body.appendChild(sheet);
    body.insertBefore(wrap, main);
    if (body.dataset.scope === 'workspace') { var band = wsBand(me, page); if (band) wrap.querySelector('.v2-body').appendChild(band); }
    wrap.querySelector('.v2-body').appendChild(main);
    paintThemeBtn();
    bindCliSwitch(me);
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
  /* ── Seletor de clientes no topo (como os workspaces do ClickUp) ───────────
     Mostra o cliente atual (da URL ou o último aberto); abre uma lista com busca, recentes primeiro,
     e atalhos para a ficha, o funil, a live e o estúdio de cada cliente. */
  var RECENT_KEY = 'upscale_v2_recent_clients';
  var AV_COLORS = ['#0229C4', '#12307F', '#2E7A12', '#A1520A', '#7A2AC4', '#C8262B', '#0E7C86', '#5F6B88'];
  function avColor(id) { return AV_COLORS[(+id || 0) % AV_COLORS.length]; }
  function recentIds() { try { return JSON.parse(localStorage.getItem(RECENT_KEY) || '[]').map(Number).filter(Boolean); } catch (e) { return []; } }
  function pushRecent(id) { if (!id) return; var r = recentIds().filter(function (x) { return x !== +id; }); r.unshift(+id); try { localStorage.setItem(RECENT_KEY, JSON.stringify(r.slice(0, 6))); } catch (e) {} }
  function currentClientId(m) {
    var q = new URLSearchParams(location.search);
    var id = /\/cliente\.html$/.test(location.pathname) ? +q.get('id') : +q.get('ws');
    if (!id) { try { id = +localStorage.getItem(WS_KEY) || 0; } catch (e) {} }
    var list = clients(m);
    return list.some(function (w) { return +w.id === id; }) ? id : 0;
  }
  function cliSwitch(m) {
    var list = clients(m); if (!list.length) return '';
    var id = currentClientId(m), w = list.filter(function (x) { return +x.id === id; })[0];
    if (id) pushRecent(id);
    return '<div class="cs"><button type="button" class="cs-btn" id="cs-btn" aria-haspopup="dialog" aria-expanded="false" title="Trocar de cliente">' +
      (w ? '<span class="cs-av" style="background:' + avColor(w.id) + '">' + esc(initials(w.name)) + '</span><span class="cs-name">' + esc(w.name) + '</span>'
         : '<span class="cs-av cs-all">' + svg('users') + '</span><span class="cs-name">Clientes</span>') +
      '<svg class="cs-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m7 10 5 5 5-5"/></svg></button></div>';
  }
  function bindCliSwitch(m) {
    var btn = document.getElementById('cs-btn'); if (!btn) return;
    var list = clients(m).slice().sort(function (a, b) { return String(a.name).localeCompare(String(b.name), 'pt-BR'); });
    var cur = currentClientId(m), wrap = btn.parentNode, pop = null;
    function close() { if (pop) { pop.remove(); pop = null; } btn.setAttribute('aria-expanded', 'false'); document.documentElement.classList.remove('m-lock'); document.removeEventListener('click', outside); document.removeEventListener('keydown', keys); }
    function outside(e) { if (pop && !pop.contains(e.target) && e.target !== btn && !btn.contains(e.target)) close(); }
    function row(w) {
      var ok = (w.status || 'active') === 'active';
      return '<div class="cs-row' + (+w.id === cur ? ' on' : '') + '" data-id="' + w.id + '" tabindex="-1">' +
        '<a class="cs-main" href="/hub/v2/cliente.html?id=' + w.id + '"><span class="cs-av" style="background:' + avColor(w.id) + '">' + esc(initials(w.name)) + '</span>' +
        '<span class="cs-txt"><b>' + esc(w.name) + '</b><small><i class="' + (ok ? 'ok' : 'att') + '"></i>' + esc(w.custom_domain || w.slug || (ok ? 'Ativo' : w.status)) + '</small></span></a>' +
        '<span class="cs-acts"><a href="/hub/v2/funil.html?ws=' + w.id + '" title="Funil de vendas" aria-label="Funil de ' + esc(w.name) + '">' + svg('flow') + '</a>' +
        '<a href="/hub/v2/live.html?ws=' + w.id + '" title="Live" aria-label="Live de ' + esc(w.name) + '">' + svg('live') + '</a>' +
        '<a href="/hub/v2/estudio.html?ws=' + w.id + '" title="Estúdio de páginas" aria-label="Estúdio de ' + esc(w.name) + '">' + svg('phone') + '</a></span></div>';
    }
    function paint(t) {
      t = (t || '').toLowerCase().trim();
      var box = pop.querySelector('.cs-list'), h = '';
      if (!t) {
        var rec = recentIds().map(function (id) { return list.filter(function (w) { return +w.id === id; })[0]; }).filter(Boolean).slice(0, 4);
        if (rec.length) h += '<h6>Recentes</h6>' + rec.map(row).join('');
        h += '<h6>Todos os clientes · ' + list.length + '</h6>' + list.map(row).join('');
      } else {
        var r = list.filter(function (w) { return (w.name + ' ' + (w.custom_domain || '') + ' ' + (w.slug || '')).toLowerCase().indexOf(t) >= 0; });
        h = r.length ? r.map(row).join('') : '<div class="cs-empty">Nenhum cliente com “' + esc(t) + '”</div>';
      }
      box.innerHTML = h;
    }
    function keys(e) {
      if (!pop) return;
      if (e.key === 'Escape') { close(); btn.focus(); return; }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        var rows = [].slice.call(pop.querySelectorAll('.cs-row')), i = rows.indexOf(document.activeElement.closest ? document.activeElement.closest('.cs-row') : null);
        var n = rows[Math.max(0, Math.min(rows.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))]; if (n) n.querySelector('.cs-main').focus();
      }
      if (e.key === 'Enter' && document.activeElement && document.activeElement.classList.contains('input')) {
        var first = pop.querySelector('.cs-main'); if (first) location.href = first.getAttribute('href');
      }
    }
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      if (pop) { close(); return; }
      pop = document.createElement('div'); pop.className = 'cs-pop'; pop.setAttribute('role', 'dialog'); pop.setAttribute('aria-label', 'Clientes');
      pop.innerHTML = '<div class="cs-in"><div class="cs-head"><input class="input" type="search" placeholder="Buscar cliente…" aria-label="Buscar cliente"><button type="button" class="icon-btn cs-x" aria-label="Fechar">' + svg('close') + '</button></div>' +
        '<div class="cs-list"></div><div class="cs-foot"><a href="/hub/v2/clientes.html">' + svg('users') + 'Ver todos os clientes</a>' +
        (newClient ? '<button type="button" class="btn sm pri" data-new>+ Novo cliente</button>' : '') + '</div></div>';
      // No celular a lista abre como folha de baixo: fica no <body> (a barra de cima tem desfoque e prenderia o fixed).
      (window.matchMedia('(max-width: 760px)').matches ? document.body : wrap).appendChild(pop); paint('');
      btn.setAttribute('aria-expanded', 'true');
      if (window.matchMedia('(max-width: 760px)').matches) document.documentElement.classList.add('m-lock');
      var inp = pop.querySelector('input'); inp.addEventListener('input', function () { paint(this.value); });
      if (!window.matchMedia('(max-width: 760px)').matches) inp.focus();
      pop.querySelector('.cs-x').onclick = close;
      pop.addEventListener('click', function (ev) { if (ev.target === pop) close(); var n = ev.target.closest('[data-new]'); if (n) { close(); newClient(); } });
      setTimeout(function () { document.addEventListener('click', outside); }, 0);
      document.addEventListener('keydown', keys);
    });
    // Atalho: Ctrl/Cmd + J abre o seletor
    document.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'j') { e.preventDefault(); btn.click(); } });
  }

  /* Faixa do cliente: identidade do workspace + troca de cliente + abas da camada. */
  var WS_TABS = [{ id: 'funil', label: 'Funil de vendas', href: '/hub/v2/funil.html', icon: 'flow' }, { id: 'live', label: 'Live', href: '/hub/v2/live.html', icon: 'live' }, { id: 'estudio', label: 'Estúdio de páginas', href: '/hub/v2/estudio.html', icon: 'phone' }];
  function initials(n) { return String(n || '?').split(/\s+/).filter(Boolean).map(function (w) { return w[0]; }).slice(0, 2).join('').toUpperCase(); }
  function wsBand(m, page) {
    var list = clients(m); if (!list.length) return null;
    var cur = wsId(m), w = list.filter(function (x) { return +x.id === cur; })[0] || list[0];
    var el = document.createElement('section'); el.className = 'ws-band'; el.setAttribute('aria-label', 'Cliente atual');
    var stOk = (w.status || 'active') === 'active';
    el.innerHTML = '<div class="ws-band-in"><div class="ws-id"><span class="ws-av">' + esc(initials(w.name)) + '</span><div class="ws-meta">' +
      '<button type="button" class="ws-switch" aria-haspopup="listbox" aria-expanded="false"><span>' + esc(w.name) + '</span>' + (list.length > 1 ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m7 10 5 5 5-5"/></svg>' : '') + '</button>' +
      '<div class="ws-sub">' + (w.custom_domain ? '<span class="num">' + esc(w.custom_domain) + '</span><i></i>' : '') + '<span class="st ' + (stOk ? 'ok' : 'att') + '">' + (stOk ? 'Ativo' : esc(w.status)) + '</span></div></div></div>' +
      '<nav class="ws-tabs">' + WS_TABS.map(function (t) { return '<a href="' + t.href + '?ws=' + w.id + '"' + (t.id === page ? ' class="on" aria-current="page"' : '') + '>' + svg(t.icon) + esc(t.label) + '</a>'; }).join('') +
      '<a class="ws-file" href="/hub/v2/cliente.html?id=' + w.id + '">Ficha do cliente<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17 17 7M9 7h8v8"/></svg></a></nav></div>';
    var btn = el.querySelector('.ws-switch');
    if (list.length > 1) btn.addEventListener('click', function (e) {
      e.stopPropagation();
      var open = el.querySelector('.ws-pop'); if (open) { open.remove(); btn.setAttribute('aria-expanded', 'false'); return; }
      var pop = document.createElement('div'); pop.className = 'ws-pop';
      pop.innerHTML = '<input class="input" type="search" placeholder="Buscar cliente" aria-label="Buscar cliente"><div class="ws-opts" role="listbox"></div>';
      var box = pop.querySelector('.ws-opts');
      var paint = function (t) { t = (t || '').toLowerCase(); var r = list.filter(function (x) { return !t || (x.name + ' ' + (x.custom_domain || '')).toLowerCase().indexOf(t) >= 0; });
        box.innerHTML = r.length ? r.map(function (x) { return '<button type="button" role="option" data-id="' + x.id + '"' + (+x.id === cur ? ' class="on" aria-selected="true"' : '') + '><span class="ws-av sm">' + esc(initials(x.name)) + '</span><span><b>' + esc(x.name) + '</b><small>' + esc(x.custom_domain || x.slug || '') + '</small></span></button>'; }).join('') : '<div class="muted" style="padding:12px">Nenhum cliente</div>'; };
      paint(''); pop.querySelector('input').addEventListener('input', function () { paint(this.value); });
      box.addEventListener('click', function (ev) { var b = ev.target.closest('[data-id]'); if (!b) return; try { localStorage.setItem(WS_KEY, b.dataset.id); } catch (er) {} var u = new URL(location.href); u.searchParams.set('ws', b.dataset.id); ['campaign', 'offer_id', 'session_id'].forEach(function (k) { u.searchParams.delete(k); }); location.href = u.toString(); });
      pop.addEventListener('click', function (ev) { ev.stopPropagation(); });
      el.querySelector('.ws-meta').appendChild(pop); btn.setAttribute('aria-expanded', 'true'); pop.querySelector('input').focus();
      var off = function () { pop.remove(); btn.setAttribute('aria-expanded', 'false'); document.removeEventListener('click', off); };
      document.addEventListener('click', off);
    });
    return el;
  }
  function wsPicker(m) {
    var list = clients(m); if (!list.length) return '';
    var cur = wsId(m);
    return '<label class="v2-ws"><span class="muted" style="font-size:12px">Cliente</span><select id="v2-ws" class="input" style="height:34px;border-radius:999px;min-width:200px">' + list.map(function (w) { return '<option value="' + w.id + '"' + (+w.id === cur ? ' selected' : '') + '>' + esc(w.name) + '</option>'; }).join('') + '</select></label>';
  }


  /* ── Filtro padrão de período e cliente ─────────────────────────────
     v2.filter(container, { presets: ['today','7d','30d','90d'], def: '7d', month: true, custom: true,
                            clients: true, todayKey: 'today', onChange: function (st) {} })
     Estado na URL: period, month (YYYY-MM), from/to (YYYY-MM-DD), client. v2.fq(st) monta a query. */
  var P_LABEL = { today: 'Hoje', hoje: 'Hoje', '7d': '7 dias', '30d': '30 dias', '90d': '90 dias' };
  var MES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
  var MES_L = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
  function ymd(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function fq(st) {
    var q = '&period=' + encodeURIComponent(st.period);
    if (st.period === 'month') q += '&month=' + st.month;
    if (st.period === 'custom') q += '&from=' + st.from + '&to=' + st.to;
    if (st.client) q += '&client=' + st.client + '&workspace_id=' + st.client;
    return q;
  }
  /* "hoje", "nos últimos 7 dias", "em novembro de 2026", "de 10/11 a 20/11" */
  function ptxt(period, label) {
    if (period === 'today' || period === 'hoje') return 'hoje';
    label = String(label || '');
    if (/^Últimos/.test(label)) return 'nos ' + label.toLowerCase();
    if (period === 'custom' || /\d{2}\/\d{2}/.test(label)) return 'de ' + label;
    return 'em ' + label.toLowerCase();
  }
  function fLabel(st) {
    if (st.period === 'month') { var p = st.month.split('-'); return MES_L[+p[1] - 1] + ' de ' + p[0]; }
    if (st.period === 'custom') return date(st.from) + ' a ' + date(st.to);
    return P_LABEL[st.period] || st.period;
  }
  function filter(box, o) {
    o = o || {};
    var presets = o.presets || ['today', '7d', '30d', '90d'], q = new URLSearchParams(location.search), now = new Date();
    var st = { period: o.def || presets[1] || presets[0] || 'month', month: ymd(now).slice(0, 7), from: '', to: '', client: 0 };
    var qp = q.get('period'); if (qp === 'hoje' || qp === 'today') qp = presets.indexOf('hoje') >= 0 ? 'hoje' : 'today';
    if (qp && (presets.indexOf(qp) >= 0 || (qp === 'month' && o.month !== false) || (qp === 'custom' && o.custom !== false))) st.period = qp;
    if (/^\d{4}-\d{2}$/.test(q.get('month') || '')) st.month = q.get('month');
    if (/^\d{4}-\d{2}-\d{2}$/.test(q.get('from') || '') && /^\d{4}-\d{2}-\d{2}$/.test(q.get('to') || '')) { st.from = q.get('from'); st.to = q.get('to'); } else if (st.period === 'custom') st.period = o.def || presets[1];
    st.client = +q.get('client') || 0;
    var el = document.createElement('div'); el.className = 'pf';
    function sync() {
      try { var u = new URL(location.href); ['period', 'month', 'from', 'to', 'client'].forEach(function (k) { u.searchParams.delete(k); });
        u.searchParams.set('period', st.period); if (st.period === 'month') u.searchParams.set('month', st.month);
        if (st.period === 'custom') { u.searchParams.set('from', st.from); u.searchParams.set('to', st.to); }
        if (st.client) u.searchParams.set('client', st.client); history.replaceState(null, '', u); } catch (e) {}
    }
    function fire() { sync(); paint(); if (o.onChange) o.onChange(st); }
    function pop(anchor, html, bind) {
      closePops(); var p = document.createElement('div'); p.className = 'pf-pop'; p.innerHTML = html;
      anchor.parentNode.appendChild(p); anchor.setAttribute('aria-expanded', 'true'); p.addEventListener('click', function (e) { e.stopPropagation(); });
      setTimeout(function () { document.addEventListener('click', closePops, { once: true }); }, 0); bind(p); return p;
    }
    function closePops() { el.querySelectorAll('.pf-pop').forEach(function (x) { x.remove(); }); el.querySelectorAll('[aria-expanded]').forEach(function (x) { x.setAttribute('aria-expanded', 'false'); }); }
    function monthPop(btn) {
      var y = +st.month.slice(0, 4), cy = now.getFullYear(), cm = now.getMonth();
      var draw = function (p) {
        p.innerHTML = '<div class="pf-yh"><button type="button" class="icon-btn sm" data-y="-1" aria-label="Ano anterior">‹</button><b class="num">' + y + '</b><button type="button" class="icon-btn sm" data-y="1" aria-label="Próximo ano"' + (y >= cy ? ' disabled' : '') + '>›</button></div><div class="pf-months">' +
          MES.map(function (m, i) { var v = y + '-' + String(i + 1).padStart(2, '0'), fut = y > cy || (y === cy && i > cm); return '<button type="button" data-m="' + v + '"' + (fut ? ' disabled' : '') + (st.period === 'month' && st.month === v ? ' class="on"' : '') + '>' + m + '</button>'; }).join('') + '</div>';
      };
      pop(btn, '', function (p) { draw(p); p.addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b || b.disabled) return; if (b.dataset.y) { y += +b.dataset.y; draw(p); return; } st.period = 'month'; st.month = b.dataset.m; closePops(); fire(); }); });
    }
    function customPop(btn) {
      var t = ymd(now), f = st.from || ymd(new Date(now.getTime() - 6 * 864e5)), to = st.to || t;
      pop(btn, '<div class="pf-cust"><label class="field">De<input type="date" max="' + t + '" value="' + f + '" data-f></label><label class="field">Até<input type="date" max="' + t + '" value="' + to + '" data-t></label></div><div class="pf-ft"><button type="button" class="btn sm" data-x>Cancelar</button><button type="button" class="btn sm pri" data-ok>Aplicar</button></div>', function (p) {
        p.querySelector('[data-x]').onclick = closePops;
        p.querySelector('[data-ok]').onclick = function () { var a = p.querySelector('[data-f]').value, b = p.querySelector('[data-t]').value; if (!a || !b) { toast('Escolha as duas datas.'); return; } if (a > b) { var x = a; a = b; b = x; } st.period = 'custom'; st.from = a; st.to = b; closePops(); fire(); };
      });
    }
    function clientPop(btn, list) {
      pop(btn, '<input class="input" type="search" placeholder="Buscar cliente" aria-label="Buscar cliente"><div class="ws-opts"></div>', function (p) {
        var box = p.querySelector('.ws-opts');
        var draw = function (t) { t = (t || '').toLowerCase(); box.innerHTML = '<button type="button" data-c="0"' + (!st.client ? ' class="on"' : '') + '><span class="ws-av sm">∗</span><span><b>Todos os clientes</b><small>' + list.length + ' clientes</small></span></button>' + list.filter(function (w) { return !t || w.name.toLowerCase().indexOf(t) >= 0; }).map(function (w) { return '<button type="button" data-c="' + w.id + '"' + (+w.id === st.client ? ' class="on"' : '') + '><span class="ws-av sm">' + esc(initials(w.name)) + '</span><span><b>' + esc(w.name) + '</b><small>' + esc(w.custom_domain || w.slug || '') + '</small></span></button>'; }).join(''); };
        draw(''); p.querySelector('input').addEventListener('input', function () { draw(this.value); }); p.querySelector('input').focus();
        box.addEventListener('click', function (e) { var b = e.target.closest('[data-c]'); if (!b) return; st.client = +b.dataset.c; closePops(); fire(); });
      });
    }
    var cal = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>';
    var chev = '<svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m7 10 5 5 5-5"/></svg>';
    var clientList = [];
    function paint() {
      var custom = st.period === 'custom', month = st.period === 'month';
      var cName = 'Todos os clientes'; clientList.forEach(function (w) { if (+w.id === st.client) cName = w.name; });
      el.innerHTML = (presets.length ? '<div class="seg pf-seg" role="group" aria-label="Período">' : '<div hidden>') + presets.map(function (k) { return '<button type="button" data-p="' + k + '"' + (st.period === k ? ' class="on" aria-pressed="true"' : '') + '>' + P_LABEL[k] + '</button>'; }).join('') + '</div>' +
        (o.month !== false ? '<div class="pf-wrap"><button type="button" class="pf-btn' + (month ? ' on' : '') + '" data-mon aria-haspopup="dialog" aria-expanded="false">' + cal + (month ? fLabel(st) : 'Mês') + chev + '</button></div>' : '') +
        (o.custom !== false ? '<div class="pf-wrap"><button type="button" class="pf-btn' + (custom ? ' on' : '') + '" data-cus aria-haspopup="dialog" aria-expanded="false">' + (custom ? fLabel(st) : 'Datas') + chev + '</button></div>' : '') +
        (o.clients && clientList.length > 1 ? '<div class="pf-wrap"><button type="button" class="pf-btn' + (st.client ? ' on' : '') + '" data-cli aria-haspopup="listbox" aria-expanded="false">' + svg('users') + esc(cName) + chev + '</button></div>' : '');
    }
    el.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || b.closest('.pf-pop')) return; e.stopPropagation();
      if (b.dataset.p) { if (st.period === b.dataset.p) return; st.period = b.dataset.p; fire(); }
      else if (b.hasAttribute('data-mon')) monthPop(b); else if (b.hasAttribute('data-cus')) customPop(b); else if (b.hasAttribute('data-cli')) clientPop(b, clientList);
    });
    paint(); box.innerHTML = ''; box.appendChild(el);
    if (o.clients) me().then(function (m) { clientList = clients(m); if (st.client && !clientList.some(function (w) { return +w.id === st.client; })) st.client = 0; paint(); }).catch(function () {});
    st.query = function () { return fq(st); }; st.label = function () { return fLabel(st); };
    return st;
  }


  /* Cadastro de cliente (substitui o do painel antigo). */
  function newClient() {
    // Implantação completa em uma tela (cliente, domínio, cobrança, parceiro e mensagem para a rifa).
    if (!newClient.legacy) { location.href = '/hub/v2/implantar.html'; return null; }
    var m = modal({ title: 'Novo cliente', ok: 'Criar cliente', body:
      '<div style="display:grid;gap:14px">' +
      '<label class="field">Nome do cliente<input name="name" placeholder="Ex.: Garagem do Sonho" required></label>' +
      '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px"><label class="field">Plataforma da rifa<select name="platform"><option value="sorteime">SorteiMe</option><option value="play55">Play55</option><option value="sorteamos">Sorteamos</option><option value="incrivel">Incrível Tech</option><option value="custom">Outra</option></select></label>' +
      '<label class="field">Domínio (opcional)<input name="domain" placeholder="oferta.cliente.com.br"></label></div>' +
      '<label class="field">E-mail de acesso do cliente (opcional)<input name="email" type="email" placeholder="cliente@empresa.com"></label>' +
      '<p class="muted" style="margin:0;font-size:12.5px">Com e-mail, o cliente recebe um convite para criar a senha e entra pelo painel novo.</p></div>',
      onOk: function (el) {
        var v = function (n) { return (el.querySelector('[name=' + n + ']').value || '').trim(); };
        if (!v('name')) { toast('Dê um nome ao cliente.'); return false; }
        return api('/api/admin/workspaces.php', { method: 'POST', body: { action: 'create', name: v('name'), type: 'merchant', external_platform: v('platform'), domain: v('domain'), initial_user_email: v('email') } }).then(function (d) {
          if (d.status !== 'success') throw new Error(d.message || 'Não foi possível criar.');
          var w = d.workspace || {}, a = d.access;
          modal({ title: 'Cliente criado', body: '<p style="margin:0 0 12px"><b>' + esc(w.name || v('name')) + '</b> já está no painel.</p>' +
            (a && a.password ? '<div class="card" style="padding:14px;display:grid;gap:6px"><span class="muted" style="font-size:12px">Acesso do cliente (guarde agora, a senha não aparece de novo)</span><b class="num">' + esc(a.email) + '</b><code class="num" style="font-size:15px">' + esc(a.password) + '</code></div>' : a ? '<p class="muted" style="margin:0">Convite enviado para ' + esc(a.email) + '.</p>' : '') +
            '<p style="margin:14px 0 0"><a class="btn pri" href="/hub/v2/cliente.html?id=' + (w.id || '') + '">Abrir ficha do cliente</a></p>' });
          meP = null; try { sessionStorage.removeItem(ME_KEY); } catch (e) {} return true;
        });
      } });
    return m;
  }

  var meP = null, ME_KEY = 'upscale_v2_me';
  function meShape(d) {
    var ws = d.workspaces || d.accessible_workspaces || [];
    return Object.assign({}, d, { role: d.role, name: d.user_name || d.name || (d.user && d.user.name) || 'Lucas', client_count: ws.filter ? ws.filter(function (w) { return w.type !== 'super_admin' && w.type !== 'partner_whitelabel'; }).length : 0, badges: d.badges || {} });
  }
  function me() {
    if (meP) return meP;
    var fresh = api('/api/admin/auth-status.php').then(function (d) {
      try { sessionStorage.setItem(ME_KEY, JSON.stringify({ t: String(token() || 'cookie').slice(-12), at: Date.now(), d: d })); } catch (e) {}
      return meShape(d);
    });
    // Navegação entre telas: usa a sessão guardada (até 10 min) para montar o menu na hora; a resposta nova chega em segundo plano.
    try {
      var c = JSON.parse(sessionStorage.getItem(ME_KEY) || 'null');
      if (c && c.t === String(token() || 'cookie').slice(-12) && Date.now() - c.at < 600000) { fresh.catch(function () { try { sessionStorage.removeItem(ME_KEY); } catch (e) {} }); meP = Promise.resolve(meShape(c.d)); return meP; }
    } catch (e) {}
    meP = fresh; return meP;
  }
  function ready(fn) {
    var go = function () {
      if (!logged()) { location.href = '/hub/v2/login.html?next=' + encodeURIComponent(location.pathname); return; }
      adopt().then(me).then(function (m) {
        if (m.role === 'partner_admin' && document.body.dataset.page !== 'parceiro') { location.href = '/hub/v2/parceiro.html'; return; }
        frame(m); if (fn) fn(m);
      }).catch(function (e) { frame({}); toast('Não foi possível carregar: ' + e.message); });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
  }

  window.v2 = { api: api, me: me, logout: logout, forget: forget, ws: function () { return meP ? meP.then(wsId) : Promise.resolve(wsId(null)); }, clients: function () { return me().then(clients); }, ready: ready, brl: brl, pct: pct, int: int, date: date, signed: signed, esc: esc, toast: toast, modal: modal, svg: svg, setTheme: setTheme, filter: filter, fq: fq, ptxt: ptxt, newClient: newClient };
})();
