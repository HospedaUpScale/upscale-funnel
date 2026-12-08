# Uso: python3 scripts/darkify_editor_css.py hub/elementor-builder.css hub/elementor-builder-dark.css  (pip install tinycss2)
# Gera a versão escura do editor de páginas a partir de elementor-builder.css.
# Mantém só as declarações com cor, troca as cores claras pelas do tema escuro e
# prefixa cada seletor com html[data-ui="novo"].
import re, sys, tinycss2
src, dst = sys.argv[1], sys.argv[2]
css = open(src).read()
BG = {'white':'#0b1846','#f1f4f9':'#071033','#eef2f7':'#08123a','#f5f7fb':'#08123a','#ffffff':'#0b1846','#fff':'#0b1846','#f8fafc':'#08123a','#f1f5f9':'#0e1c52','#f8faff':'#08123a','#eff6ff':'rgba(2,41,196,.30)',
      '#e2e8f0':'#14235e','#cbd5e1':'#1b2c6e','#f9fafb':'#08123a','#f3f4f6':'#0e1c52','#fafafa':'#08123a'}
TXT = {'#0f172a':'#F5F7FF','#111827':'#F5F7FF','#1e293b':'#E6EAFB','#334155':'#C9D1EE','#475569':'#B4BEDF','#64748b':'#A3AECF','#94a3b8':'#8290B8','#374151':'#C9D1EE','#6b7280':'#A3AECF'}
BORDER = {'white':'rgba(255,255,255,.10)','#e2e8f0':'rgba(255,255,255,.10)','#cbd5e1':'rgba(255,255,255,.16)','#f1f5f9':'rgba(255,255,255,.06)','#e5e7eb':'rgba(255,255,255,.10)','#ffffff':'rgba(255,255,255,.10)','#fff':'rgba(255,255,255,.10)','#eff6ff':'rgba(138,157,247,.25)'}
BLUE = {'#205bff':'#4A63E8','#175cff':'#4A63E8','#1764ff':'#4A63E8'}
hexre = re.compile(r'#[0-9a-fA-F]{3,6}\b|\bwhite\b')
def remap(prop, val):
    p = prop.lower()
    table = None
    if p.startswith('background') : table = {**BG, **BLUE}
    elif p in ('color','fill','caret-color'): table = {**TXT, **BLUE}
    elif 'border' in p or p.startswith('outline'): table = {**BORDER, **BLUE}
    elif p in ('stroke',): table = {**TXT, **BLUE}
    else: return None
    changed = [False]
    def f(m):
        k = m.group(0).lower()
        if k in table: changed[0] = True; return table[k]
        if k.startswith('#'):
            h = k[1:]
            if len(h) == 3: h = ''.join(c*2 for c in h)
            if len(h) == 6:
                r, g, b = (int(h[i:i+2], 16) / 255 for i in (0, 2, 4))
                lum = 0.2126*r + 0.7152*g + 0.0722*b
                kind = 'bg' if p.startswith('background') else ('txt' if p in ('color','fill','caret-color','stroke') else 'border')
                if kind == 'bg' and lum > 0.88: changed[0] = True; return '#08123a'
                if kind == 'txt' and lum < 0.25: changed[0] = True; return '#F5F7FF'
                if kind == 'border' and lum > 0.8: changed[0] = True; return 'rgba(255,255,255,.12)'
        return m.group(0)
    out = hexre.sub(f, val)
    return out if changed[0] else None
def prefix(sel):
    parts = [s.strip() for s in sel.split(',') if s.strip()]
    res = []
    for s in parts:
        if s.startswith('html'): s = 'html[data-ui="novo"]' + s[4:]
        elif s.startswith(':root'): continue
        else: s = 'html[data-ui="novo"] ' + s
        res.append(s)
    return ', '.join(res)
def rules(nodes, indent=''):
    out = []
    for r in nodes:
        if r.type == 'qualified-rule':
            sel = tinycss2.serialize(r.prelude).strip()
            decls = tinycss2.parse_blocks_contents(r.content, skip_whitespace=True, skip_comments=True)
            keep = []
            for d in decls:
                if d.type != 'declaration': continue
                v = tinycss2.serialize(d.value).strip()
                nv = remap(d.name, v)
                if nv: keep.append(f'{d.name}: {nv}{" !important" if d.important else ""};')
            if keep and prefix(sel): out.append(f'{indent}{prefix(sel)} {{ ' + ' '.join(keep) + ' }')
        elif r.type == 'at-rule' and r.lower_at_keyword == 'media' and r.content:
            inner = rules(tinycss2.parse_rule_list(r.content, skip_whitespace=True, skip_comments=True), indent + '  ')
            if inner: out.append('@media ' + tinycss2.serialize(r.prelude).strip() + ' {\n' + '\n'.join(inner) + '\n}')
    return out
body = rules(tinycss2.parse_stylesheet(css, skip_whitespace=True, skip_comments=True))
extra = '''
/* Campos do painel lateral: o navegador pinta de branco quando não há fundo */
html[data-ui="novo"] body.in-editor .insp-input-num, html[data-ui="novo"] body.in-editor .insp-hex-input,
html[data-ui="novo"] body.in-editor .elementor-panel input, html[data-ui="novo"] body.in-editor .elementor-panel select, html[data-ui="novo"] body.in-editor .elementor-panel textarea { background: #0a1438; color: #F5F7FF; border-color: rgba(255,255,255,.14); }
html[data-ui="novo"] body.in-editor .editor-panel-footer .btn-secondary { background: rgba(255,255,255,.06); color: #F5F7FF; border-color: rgba(255,255,255,.14); }
'''
body.append(extra)
open(dst,'w').write('/* GERADO por tools/darkify a partir de elementor-builder.css: editor de páginas no tema escuro.\n   Só cores; não editar à mão (rode de novo após mudar o CSS do editor). */\n' + '\n'.join(body) + '\n')
print(len(body), 'regras')
