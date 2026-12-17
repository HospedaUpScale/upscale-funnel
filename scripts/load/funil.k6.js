// upScale — teste de carga do funil do comprador (k6: https://k6.io). Decisão D-28 (respostas do CTO, 17/12/2026).
// NUNCA rodar contra produção: cria vendas, pedidos e Pix. Use a homologação, com o Pix de teste dos clientes de
// carga. Passo a passo e leitura do resultado: docs/operacao/teste-de-carga.md.
//
// Cada comprador virtual é sorteado para um dos clientes de carga e faz o caminho da página real:
//   1. a rifa avisa a venda (POST /api/v1/webhook.php) e recebe o link do card;
//   2. o comprador abre a página da oferta no domínio do cliente e registra a visita (/api/track.php);
//   3. 60% gera o Pix (POST /api/pix-upsell.php);
//   4. quem gerou consulta o status a cada 3 s enquanto a janela do Pix fica aberta (/api/pix-status.php).
//
// Variáveis:
//   BASE_URL      obrigatória
//   CLIENTES      arquivo gerado por preparar-homologacao.php (padrão ./clientes.json, relativo a este script)
//   PERFIL        fumaca | normal | pico | escala | stress (padrão fumaca)
//   USAR_DOMINIO  1 = manda o domínio de cada cliente no cabeçalho Host (precisa apontar para o app)
//   PERMANENCIA   segundos que cada comprador fica (0 = sai assim que termina); padrão de cada perfil
//   STRESS_MAX / STRESS_DEGRAU  teto de compradores (3000) e segundos por degrau (60) do stress
//   ALLOW_HOST=1  aceita host sem "homolog/staging/localhost"

import http from 'k6/http';
import exec from 'k6/execution';
import { check, sleep } from 'k6';
import { Trend, Rate, Counter } from 'k6/metrics';

const BASE = (__ENV.BASE_URL || '').replace(/\/$/, '');
if (!BASE) throw new Error('Defina BASE_URL.');
const host = BASE.replace(/^https?:\/\//, '').split('/')[0];
if (!/homolog|staging|localhost|127\.0\.0\.1|\.test(:\d+)?$/.test(host) && __ENV.ALLOW_HOST !== '1') {
  throw new Error('Host ' + host + ' não parece homologação. Este teste cria vendas e Pix: nunca rode em produção.');
}

const PASSO = 100;
const MAX = parseInt(__ENV.STRESS_MAX || '3000', 10);
const DEGRAU = parseInt(__ENV.STRESS_DEGRAU || '60', 10);
const DEGRAUS = Math.ceil(MAX / PASSO);

const PERFIS = {
  // Confere se o fluxo funciona antes de subir a carga.
  fumaca: { clientes: 1, permanencia: 0, stages: [{ duration: '1m', target: 5 }] },
  // Dia comum com vários clientes.
  normal: { clientes: 5, permanencia: 0, stages: [{ duration: '2m', target: 50 }, { duration: '5m', target: 50 }, { duration: '1m', target: 0 }] },
  // Sorteio ou live em vários clientes: cerca de 500 vendas por minuto somadas (meta do CTO).
  pico: { clientes: 10, permanencia: 0, stages: [{ duration: '2m', target: 300 }, { duration: '5m', target: 300 }, { duration: '2m', target: 0 }] },
  // Meta de 6 meses: 1.500 pessoas na oferta E 500 vendas por minuto. Para as duas valerem juntas, cada
  // pessoa fica cerca de 3 minutos (1.500 ÷ 500). Sem a permanência seriam ~2.900 vendas por minuto.
  escala: { clientes: 20, permanencia: 180, stages: [{ duration: '3m', target: 1500 }, { duration: '10m', target: 1500 }, { duration: '2m', target: 0 }] },
  // Descobre o teto: +100 compradores por degrau, até falhar (mais de 20% de erro no degrau) ou chegar ao máximo.
  stress: { clientes: 20, permanencia: 0, stages: [] },
};
for (let i = 1; i <= DEGRAUS; i++) {
  PERFIS.stress.stages.push({ duration: Math.min(10, DEGRAU / 4) + 's', target: i * PASSO });
  PERFIS.stress.stages.push({ duration: (DEGRAU - Math.min(10, DEGRAU / 4)) + 's', target: i * PASSO });
}

const NOME = __ENV.PERFIL || 'fumaca';
const PERFIL = PERFIS[NOME];
if (!PERFIL) throw new Error('PERFIL inválido: use ' + Object.keys(PERFIS).join(', ') + '.');
const PERMANENCIA = __ENV.PERMANENCIA !== undefined ? parseInt(__ENV.PERMANENCIA, 10) : PERFIL.permanencia;
const STRESS = NOME === 'stress';

const todos = JSON.parse(open(__ENV.CLIENTES || './clientes.json'));
if (todos.length < PERFIL.clientes) {
  throw new Error('O perfil ' + NOME + ' usa ' + PERFIL.clientes + ' cliente(s) de carga e o arquivo tem ' + todos.length + '. Rode o preparador com --clientes=' + PERFIL.clientes + '.');
}
const CLIENTES = todos.slice(0, PERFIL.clientes);

// Critérios de aprovação (os mesmos da doc), valendo até o perfil Escala. No stress servem de régua por degrau.
const LIMITES = {
  http_req_failed: { regra: 'rate<0.01', stat: 'rate', max: 0.01, nome: 'Erro' },
  tempo_webhook: { regra: 'p(95)<1500', stat: 'p(95)', max: 1500, nome: 'Aviso de venda' },
  tempo_pagina: { regra: 'p(95)<1000', stat: 'p(95)', max: 1000, nome: 'Página' },
  tempo_pix: { regra: 'p(95)<3000', stat: 'p(95)', max: 3000, nome: 'Gerar Pix' },
  tempo_status: { regra: 'p(95)<500', stat: 'p(95)', max: 500, nome: 'Status' },
  pix_gerado_ok: { regra: 'rate>0.99', stat: 'rate', min: 0.99, nome: 'Pix gerados' },
};
const thresholds = {};
if (STRESS) {
  for (let i = 1; i <= DEGRAUS; i++) {
    const d = '{degrau:' + i * PASSO + '}';
    for (const m in LIMITES) thresholds[m + d] = [LIMITES[m].regra];
    thresholds['vendas' + d] = ['count>=0'];
    // Falhou: mais de 20% de erro no degrau. Para o teste em vez de derrubar a homologação por mais tempo.
    thresholds['http_req_failed' + d].push({ threshold: 'rate<0.20', abortOnFail: true, delayAbortEval: '20s' });
  }
} else {
  for (const m in LIMITES) thresholds[m] = [LIMITES[m].regra];
  // Por cliente: mostra se algum cliente fica mais lento que os outros (disputa no banco).
  CLIENTES.forEach((c) => { thresholds['tempo_webhook{cliente:' + c.nome + '}'] = [LIMITES.tempo_webhook.regra]; });
}

export const options = { stages: PERFIL.stages, thresholds };

const tWebhook = new Trend('tempo_webhook', true);
const tPagina = new Trend('tempo_pagina', true);
const tPix = new Trend('tempo_pix', true);
const tStatus = new Trend('tempo_status', true);
const pixOk = new Rate('pix_gerado_ok');
const vendas = new Counter('vendas');

function marcar(cliente) {
  const tags = exec.vu.metrics.tags;
  tags.cliente = cliente.nome;
  if (STRESS) tags.degrau = String(Math.min(DEGRAUS, Math.floor(exec.instance.currentTestRunDuration / 1000 / DEGRAU) + 1) * PASSO);
}

export default function () {
  const c = CLIENTES[(__VU + __ITER) % CLIENTES.length];
  const inicio = Date.now();
  comprar(c, inicio);
  const falta = PERMANENCIA - (Date.now() - inicio) / 1000;
  if (falta > 0) sleep(falta); // continua com a página aberta
}

function comprar(c, inicio) {
  const h = __ENV.USAR_DOMINIO === '1' ? { Host: c.dominio } : {};
  const json = Object.assign({ 'Content-Type': 'application/json' }, h);
  // Com permanência, as chegadas se espalham: sem isso todos comprariam no mesmo segundo.
  if (PERMANENCIA > 0 && __ITER === 0) sleep(Math.random() * Math.min(60, PERMANENCIA));

  marcar(c);
  const sale = http.post(BASE + '/api/v1/webhook.php', JSON.stringify({
    order_id: 'carga_' + __VU + '_' + __ITER + '_' + Date.now(), amount: 20, status: 'paid', campaign_id: c.acao,
    customer: { name: 'Comprador Carga ' + __VU },
  }), { headers: Object.assign({ Authorization: 'Bearer ' + c.token }, json), tags: { name: 'webhook' } });
  tWebhook.add(sale.timings.duration);
  if (!check(sale, { 'venda registrada': (r) => r.status === 200 && !!corpo(r).token })) { sleep(1); return; }
  vendas.add(1);
  const card = corpo(sale).token;

  // Abre o link do card que a rifa recebeu, no endereço da homologação.
  const cardPath = String(corpo(sale).card_url || '').replace(/^https?:\/\/[^/]+/, '') || ('/?token=' + encodeURIComponent(card));
  const page = http.get(BASE + cardPath, { headers: h, tags: { name: 'pagina' } });
  tPagina.add(page.timings.duration);
  check(page, { 'página abriu': (r) => r.status === 200 });
  http.get(BASE + '/api/track.php?offer_id=' + c.oferta + '&event=view&token=' + encodeURIComponent(card), { headers: h, tags: { name: 'track' } });
  sleep(2 + Math.random() * 4); // o comprador lê a oferta

  if (Math.random() > 0.6) return; // 40% não gera Pix

  marcar(c);
  const pix = http.post(BASE + '/api/pix-upsell.php', JSON.stringify({ offer_id: c.oferta, token: card }), { headers: json, tags: { name: 'pix' } });
  tPix.add(pix.timings.duration);
  const ok = check(pix, { 'Pix gerado': (r) => (r.status === 200 || r.status === 201) && !!corpo(r).transaction_id });
  pixOk.add(ok);
  if (!ok) return;

  // A página consulta a cada 3 s enquanto a janela do Pix está aberta.
  const fim = inicio + Math.max(PERMANENCIA, (Date.now() - inicio) / 1000 + 45) * 1000;
  while (Date.now() < fim) {
    sleep(3);
    marcar(c);
    const st = http.get(BASE + '/api/pix-status.php?tx_id=' + corpo(pix).transaction_id + '&key=' + encodeURIComponent(corpo(pix).status_key) + '&token=' + encodeURIComponent(card),
      { headers: h, tags: { name: 'status' } });
    tStatus.add(st.timings.duration);
    const s = st.status === 200 ? corpo(st).transaction_status : null;
    if (s === 'paid' || s === 'expired' || s === 'review') break;
  }
}

/** JSON da resposta, ou {} quando veio erro em HTML ou a conexão caiu. */
function corpo(r) {
  try { return r.json() || {}; } catch (e) { return {}; }
}

// ── Resumo em português ─────────────────────────────────────────────────
export function handleSummary(data) {
  const M = data.metrics;
  const valor = (m, sufixo) => { const x = M[m + (sufixo || '')]; return x && x.values[LIMITES[m].stat] !== undefined ? x.values[LIMITES[m].stat] : null; };
  const texto = (m, v) => v === null ? '-' : LIMITES[m].stat === 'rate' ? (v * 100).toFixed(1) + '%' : Math.round(v) + ' ms';
  const passa = (m, v) => v === null || (LIMITES[m].min !== undefined ? v > LIMITES[m].min : v < LIMITES[m].max);
  const col = (s, n) => String(s).padEnd(n);
  const nomes = Object.keys(LIMITES);
  const seg = data.state.testRunDurationMs / 1000;
  const out = ['', 'PERFIL ' + NOME.toUpperCase() + ' · ' + CLIENTES.length + ' cliente(s) · ' + Math.round(seg) + ' s', ''];
  const resultado = { perfil: NOME, clientes: CLIENTES.length, duracao_s: Math.round(seg) };

  if (STRESS) {
    out.push(col('Compradores', 13) + col('Vendas/min', 12) + nomes.map((m) => col(LIMITES[m].nome, 16)).join(''));
    const primeiro = {};
    resultado.degraus = [];
    for (let i = 1; i <= DEGRAUS; i++) {
      const alvo = i * PASSO, d = '{degrau:' + alvo + '}';
      const v = M['vendas' + d] ? M['vendas' + d].values.count : 0;
      const dur = Math.min(DEGRAU, seg - (i - 1) * DEGRAU);
      if (dur <= 0 || !v && valor('http_req_failed', d) === null) break;
      const porMin = Math.round(v / dur * 60), linha = { compradores: alvo, vendas_min: porMin };
      out.push(col(alvo, 13) + col(porMin, 12) + nomes.map((m) => {
        const x = valor(m, d);
        linha[m] = x;
        // Sem nenhuma amostra o k6 devolve 0: só conta como falha quando houve venda no degrau.
        const semDado = !v && m === 'pix_gerado_ok';
        if (!semDado && !passa(m, x) && !primeiro[m]) primeiro[m] = { compradores: alvo, vendas_min: porMin };
        return col(texto(m, x) + (semDado || passa(m, x) ? '' : ' (!)'), 16);
      }).join(''));
      resultado.degraus.push(linha);
    }
    out.push('', 'Quando cada medida passou do limite:');
    nomes.forEach((m) => out.push('  ' + col(LIMITES[m].nome, 16) + (primeiro[m] ? primeiro[m].compradores + ' compradores (' + primeiro[m].vendas_min + ' vendas/min)' : 'não passou')));
    out.push('', 'Anote também o que falhou primeiro no servidor: PHP, MySQL, memória ou disco (a doc diz onde olhar).');
    resultado.primeiro_acima_do_limite = primeiro;
  } else {
    const total = M.vendas ? M.vendas.values.count : 0;
    out.push('Vendas: ' + total + ' (' + Math.round(total / seg * 60) + ' por minuto, em média)', '');
    resultado.vendas = total;
    let aprovado = true;
    nomes.forEach((m) => {
      const v = valor(m), ok = passa(m, v);
      aprovado = aprovado && ok;
      resultado[m] = v;
      out.push('  ' + (ok ? 'ok    ' : 'FALHOU') + ' ' + col(LIMITES[m].nome, 16) + col(texto(m, v), 12) + 'limite ' + (LIMITES[m].min !== undefined ? 'acima de ' : 'abaixo de ') + texto(m, LIMITES[m].min !== undefined ? LIMITES[m].min : LIMITES[m].max));
    });
    const porCliente = CLIENTES.map((c) => ({ nome: c.nome, v: (M['tempo_webhook{cliente:' + c.nome + '}'] || { values: {} }).values['p(95)'] })).filter((x) => x.v !== undefined).sort((a, b) => b.v - a.v);
    if (porCliente.length > 1) {
      out.push('', 'Aviso de venda por cliente (p95): mais lento ' + porCliente[0].nome + ' ' + Math.round(porCliente[0].v) + ' ms, mais rápido ' + porCliente[porCliente.length - 1].nome + ' ' + Math.round(porCliente[porCliente.length - 1].v) + ' ms');
    }
    out.push('', aprovado ? 'APROVADO' : 'REPROVADO');
    resultado.aprovado = aprovado;
  }
  const r = { stdout: out.join('\n') + '\n' };
  if (__ENV.RESULTADO) r[__ENV.RESULTADO] = JSON.stringify(resultado, null, 2);
  return r;
}
