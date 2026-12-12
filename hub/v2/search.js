/* upScale 2.0 — paleta de busca (Ctrl K). Frente 1.
   Abre no evento 'v2:search' que o shell.js dispara (botão do topo e Ctrl/Cmd K).
   Busca em /api/admin/v2/search.php?q= (clientes, páginas/ofertas, pedidos; já vem no escopo de quem busca).
   Teclado: setas sobem/descem, Enter abre, Esc fecha. Usa as variáveis do app.css. */
(function () {
  'use strict';
  if (window.__v2SearchLoaded) return;
  window.__v2SearchLoaded = true;

  var css = '' +
    '.v2-pal-scrim{align-items:start;padding-top:10vh}' +
    '.v2-pal{width:min(640px,100%);background:var(--surf);border:1px solid var(--line);border-radius:20px;box-shadow:0 24px 64px -24px rgba(5,21,63,.5);overflow:hidden;animation:toastin .18s var(--ease)}' +
    '.v2-pal-in{display:flex;align-items:center;gap:10px;padding:0 18px;height:58px;border-bottom:1px solid var(--line)}' +
    '.v2-pal-in svg{width:18px;height:18px;color:var(--ink-3);flex:none}' +
    '.v2-pal-in input{flex:1;border:0;background:transparent;font-size:15.5px;color:var(--ink);outline:none;min-width:0}' +
    '.v2-pal-in input:focus,.v2-pal-in input:focus-visible{box-shadow:none;outline:none}' +
    '.v2-pal-in input::placeholder{color:var(--ink-3)}' +
    '.v2-pal-in kbd,.v2-pal-ft kbd{font-family:var(--f-num);font-size:11px;border:1px solid var(--line);border-radius:6px;padding:0 6px;background:var(--surf-2);color:var(--ink-3)}' +
    '.v2-pal-res{max-height:min(60vh,460px);overflow-y:auto;padding:6px 0}' +
    '.v2-pal-g{padding:10px 18px 4px;font-size:10.5px;font-weight:600;letter-spacing:.09em;text-transform:uppercase;color:var(--ink-3)}' +
    '.v2-pal-it{display:flex;align-items:center;gap:12px;margin:0 8px;padding:9px 10px;border-radius:var(--r-in);color:var(--ink);cursor:pointer}' +
    '.v2-pal-it:hover{text-decoration:none}' +
    '.v2-pal-it.on{background:var(--brand-soft)}' +
    '.v2-pal-it i{width:30px;height:30px;flex:none;border-radius:8px;display:grid;place-items:center;font-style:normal;font-size:11px;font-weight:700;background:var(--chip);color:var(--ink-2)}' +
    '.v2-pal-it.on i{background:var(--brand);color:#fff}' +
    '.v2-pal-it b{display:block;font-size:13.5px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '.v2-pal-it small{display:block;font-size:12px;color:var(--ink-3);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '.v2-pal-it .tx{min-width:0;flex:1}' +
    '.v2-pal-it .go{flex:none;font-size:12px;color:var(--ink-3);opacity:0}' +
    '.v2-pal-it.on .go{opacity:1}' +
    '.v2-pal-ft{display:flex;flex-wrap:wrap;gap:14px;padding:10px 18px;border-top:1px solid var(--line);font-size:12px;color:var(--ink-3)}' +
    '.v2-pal-sk{display:flex;gap:12px;align-items:center;margin:0 18px;padding:10px 0}' +
    '@media (max-width:600px){.v2-pal-scrim{padding:12px;padding-top:12px}.v2-pal-ft{display:none}}';

  var GROUPS = [
    { key: 'clientes', label: 'Clientes', ic: 'CL' },
    { key: 'paginas', label: 'Páginas e ofertas', ic: 'PG' },
    { key: 'pedidos', label: 'Pedidos', ic: 'PD' }
  ];
  var ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';

  var root = null, input = null, box = null, items = [], idx = 0, timer = null, seq = 0, lastFocus = null;

  function esc(s) { return (window.v2 && v2.esc) ? v2.esc(s) : String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function api(url) {
    if (window.v2 && v2.api) return v2.api(url);
    var t = ''; try { t = localStorage.getItem('upscale_admin_token') || ''; } catch (e) {}
    return fetch(url, { headers: t ? { Authorization: 'Bearer ' + t } : {}, credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); });
  }
  function initials(g, it) {
    var w = String(it.title || '').replace(/^Pedido\s+/, '').trim();
    if (g.key === 'clientes' && w) return esc(w.split(/\s+/).map(function (p) { return p[0]; }).slice(0, 2).join('').toUpperCase());
    return g.ic;
  }

  function build() {
    if (!document.getElementById('v2-pal-css')) {
      var st = document.createElement('style'); st.id = 'v2-pal-css'; st.textContent = css; document.head.appendChild(st);
    }
    root = document.createElement('div');
    root.className = 'scrim v2-pal-scrim';
    root.innerHTML = '<div class="v2-pal" role="dialog" aria-modal="true" aria-label="Buscar">' +
      '<div class="v2-pal-in">' + ICON + '<input type="text" autocomplete="off" spellcheck="false" placeholder="Buscar cliente, página, pedido ou telefone" aria-label="Buscar" role="combobox" aria-expanded="true" aria-controls="v2-pal-res" aria-autocomplete="list"><kbd>Esc</kbd></div>' +
      '<div class="v2-pal-res" id="v2-pal-res" role="listbox"></div>' +
      '<div class="v2-pal-ft"><span><kbd>↑</kbd> <kbd>↓</kbd> navegar</span><span><kbd>Enter</kbd> abrir</span><span><kbd>Esc</kbd> fechar</span></div></div>';
    input = root.querySelector('input');
    box = root.querySelector('.v2-pal-res');
    root.addEventListener('mousedown', function (e) { if (e.target === root) close(); });
    input.addEventListener('input', function () { schedule(input.value); });
    input.addEventListener('keydown', onKey);
    box.addEventListener('mousemove', function (e) { var a = e.target.closest('.v2-pal-it'); if (a) select(+a.dataset.i, false); });
  }

  function hint(title, text) { box.innerHTML = '<div class="empty"><b>' + esc(title) + '</b>' + esc(text) + '</div>'; items = []; }
  function loading() {
    var row = '<div class="v2-pal-sk"><div class="skel" style="width:30px;height:30px;border-radius:8px"></div><div style="flex:1"><div class="skel" style="width:46%;margin-bottom:6px"></div><div class="skel" style="width:28%;min-height:10px"></div></div></div>';
    box.innerHTML = row + row + row; items = [];
  }

  function schedule(q) {
    clearTimeout(timer);
    q = q.trim();
    if (q.length < 2) { hint('Digite pelo menos 2 letras', 'Nome do cliente, domínio, página, número do pedido ou telefone do comprador.'); return; }
    loading();
    timer = setTimeout(function () { run(q); }, 180);
  }

  function run(q) {
    var my = ++seq;
    api('/api/admin/v2/search.php?q=' + encodeURIComponent(q)).then(function (d) {
      if (my !== seq || !root || !root.isConnected) return;
      render(d || {});
    }).catch(function (e) {
      if (my !== seq) return;
      hint('Não deu para buscar agora', e && e.status === 429 ? 'Muitas buscas seguidas. Espere alguns segundos.' : 'Tente de novo em instantes.');
    });
  }

  function render(d) {
    var html = '', n = 0; items = [];
    GROUPS.forEach(function (g) {
      var list = d[g.key] || [];
      if (!list.length) return;
      html += '<div class="v2-pal-g">' + g.label + '</div>';
      list.forEach(function (it) {
        items.push(it);
        html += '<a class="v2-pal-it" role="option" id="v2-pal-o' + n + '" data-i="' + n + '" href="' + esc(it.url || '#') + '">' +
          '<i>' + initials(g, it) + '</i><span class="tx"><b>' + esc(it.title) + '</b>' + (it.sub ? '<small>' + esc(it.sub) + '</small>' : '') + '</span><span class="go">Abrir ↵</span></a>';
        n++;
      });
    });
    if (!n) { hint('Nada encontrado', 'Confira a grafia ou busque pelo domínio, pelo número do pedido ou pelo telefone completo.'); return; }
    box.innerHTML = html;
    select(0, false);
  }

  function select(i, scroll) {
    if (!items.length) return;
    idx = (i + items.length) % items.length;
    var all = box.querySelectorAll('.v2-pal-it');
    for (var k = 0; k < all.length; k++) { all[k].classList.toggle('on', k === idx); all[k].setAttribute('aria-selected', k === idx ? 'true' : 'false'); }
    input.setAttribute('aria-activedescendant', 'v2-pal-o' + idx);
    if (scroll !== false && all[idx]) all[idx].scrollIntoView({ block: 'nearest' });
  }

  function onKey(e) {
    if (e.key === 'ArrowDown') { e.preventDefault(); select(idx + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); select(idx - 1); }
    else if (e.key === 'Enter') {
      e.preventDefault();
      var it = items[idx];
      if (it && it.url) { if (e.ctrlKey || e.metaKey) window.open(it.url, '_blank'); else location.href = it.url; }
    }
    else if (e.key === 'Escape') { e.preventDefault(); close(); }
    else if (e.key === 'Tab') { e.preventDefault(); select(idx + (e.shiftKey ? -1 : 1)); }
  }

  function open() {
    if (!root) build();
    if (root.isConnected) { input.focus(); input.select(); return; }
    lastFocus = document.activeElement;
    document.body.appendChild(root);
    input.value = '';
    hint('Busque em todos os seus clientes', 'Nome do cliente, domínio, página, número do pedido ou telefone do comprador.');
    setTimeout(function () { input.focus(); }, 0);
  }
  function close() {
    clearTimeout(timer); seq++;
    if (root && root.isConnected) root.remove();
    if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
  }

  document.addEventListener('v2:search', open);
  window.v2Search = { open: open, close: close };
})();
