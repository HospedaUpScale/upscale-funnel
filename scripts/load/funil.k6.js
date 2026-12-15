// upScale — teste de carga do funil do comprador (k6: https://k6.io). Plano 3.4 / fase 7.
// NUNCA rodar contra produção: cria vendas, pedidos e Pix. Use a homologação (P-10), com o Pix de teste
// ou o gateway de teste do cliente de teste. Passo a passo e leitura do resultado: docs/operacao/teste-de-carga.md.
//
// Fluxo de cada comprador virtual (igual à página real):
//   1. a rifa avisa a venda (POST /api/v1/webhook.php) e recebe o link do card;
//   2. o comprador abre a página da oferta e registra a visita (/api/track.php);
//   3. 60% gera o Pix (POST /api/pix-upsell.php);
//   4. quem gerou consulta o status a cada 3 s por até 45 s (/api/pix-status.php), como a página faz.
//
// Variáveis: BASE_URL (obrigatória), API_TOKEN (token de API do cliente de teste), OFFER_ID (oferta ativa),
// PERFIL = fumaca | normal | pico (padrão fumaca), ALLOW_HOST=1 para aceitar host sem "homolog/staging/localhost".

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Trend, Rate } from 'k6/metrics';

const BASE = (__ENV.BASE_URL || '').replace(/\/$/, '');
const TOKEN = __ENV.API_TOKEN || '';
const OFFER = parseInt(__ENV.OFFER_ID || '0', 10);

if (!BASE || !TOKEN || !OFFER) throw new Error('Defina BASE_URL, API_TOKEN e OFFER_ID.');
const host = BASE.replace(/^https?:\/\//, '').split('/')[0];
if (!/homolog|staging|localhost|127\.0\.0\.1|\.test$/.test(host) && __ENV.ALLOW_HOST !== '1') {
  throw new Error('Host ' + host + ' não parece homologação. Este teste cria vendas e Pix: nunca rode em produção.');
}

const PERFIS = {
  // 1 minuto, poucos compradores: confere se o fluxo funciona antes de subir a carga.
  fumaca: { stages: [{ duration: '1m', target: 5 }] },
  // Dia normal: sobe até 50 compradores simultâneos e mantém por 5 minutos.
  normal: { stages: [{ duration: '2m', target: 50 }, { duration: '5m', target: 50 }, { duration: '1m', target: 0 }] },
  // Pico de live/sorteio: 300 compradores simultâneos por 5 minutos.
  pico: { stages: [{ duration: '2m', target: 300 }, { duration: '5m', target: 300 }, { duration: '2m', target: 0 }] },
};

export const options = Object.assign({}, PERFIS[__ENV.PERFIL || 'fumaca'], {
  // Critérios de aprovação (os mesmos da doc). Se algum falhar, o k6 sai com erro.
  thresholds: {
    http_req_failed: ['rate<0.01'],             // menos de 1% de erro
    'tempo_webhook': ['p(95)<1500'],            // aviso de venda da rifa
    'tempo_pagina': ['p(95)<1000'],             // abrir a página da oferta
    'tempo_pix': ['p(95)<3000'],                // gerar o Pix (inclui o gateway de teste)
    'tempo_status': ['p(95)<500'],              // consulta de status (sem esperar o gateway)
    'pix_gerado_ok': ['rate>0.99'],
  },
});

const tWebhook = new Trend('tempo_webhook', true);
const tPagina = new Trend('tempo_pagina', true);
const tPix = new Trend('tempo_pix', true);
const tStatus = new Trend('tempo_status', true);
const pixOk = new Rate('pix_gerado_ok');

export default function () {
  const orderId = 'carga_' + __VU + '_' + __ITER + '_' + Date.now();
  const sale = http.post(BASE + '/api/v1/webhook.php', JSON.stringify({
    order_id: orderId, amount: 20, status: 'paid',
    customer: { name: 'Comprador Carga ' + __VU },
  }), { headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + TOKEN }, tags: { etapa: 'webhook' } });
  tWebhook.add(sale.timings.duration);
  if (!check(sale, { 'venda registrada': (r) => r.status === 200 && !!(r.json('token')) })) { sleep(1); return; }
  const card = sale.json('token');

  // Abre o link do card que a rifa recebeu, trocando o domínio pelo da homologação.
  const cardPath = String(sale.json('card_url') || '').replace(/^https?:\/\/[^/]+/, '') || ('/?token=' + encodeURIComponent(card));
  const page = http.get(BASE + cardPath, { tags: { etapa: 'pagina' } });
  tPagina.add(page.timings.duration);
  check(page, { 'página abriu': (r) => r.status === 200 });
  http.get(BASE + '/api/track.php?offer_id=' + OFFER + '&event=view', { tags: { etapa: 'track' } });
  sleep(2 + Math.random() * 4); // o comprador lê a oferta

  if (Math.random() > 0.6) return; // 40% vai embora sem gerar Pix

  const pix = http.post(BASE + '/api/pix-upsell.php', JSON.stringify({ offer_id: OFFER, token: card }),
    { headers: { 'Content-Type': 'application/json' }, tags: { etapa: 'pix' } });
  tPix.add(pix.timings.duration);
  const ok = check(pix, { 'Pix gerado': (r) => (r.status === 200 || r.status === 201) && !!r.json('transaction_id') });
  pixOk.add(ok);
  if (!ok) return;

  const tx = pix.json('transaction_id');
  const key = pix.json('status_key');
  for (let i = 0; i < 15; i++) {
    sleep(3);
    const st = http.get(BASE + '/api/pix-status.php?tx_id=' + tx + '&key=' + encodeURIComponent(key) + '&token=' + encodeURIComponent(card),
      { tags: { etapa: 'status' } });
    tStatus.add(st.timings.duration);
    const s = st.status === 200 ? st.json('transaction_status') : null;
    if (s === 'paid' || s === 'expired' || s === 'review') break;
  }
}
