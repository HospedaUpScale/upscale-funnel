# upScale 2.0 — contrato entre as equipes (painel novo em `hub/v2`)

Leia isto antes de escrever qualquer linha. Dez frentes trabalham ao mesmo tempo;
este contrato é o que evita conflito.

## Produto
upScale é a plataforma da agência: funis de upsell/downsell/live para clientes de rifa.
O painel novo dá à agência a visão de centenas de clientes: visão geral, CRM, ranking,
alertas, central de erros, estúdio de páginas, financeiro com fatura + Pix e o painel do parceiro.
Documento de arquitetura (fonte da verdade do escopo): https://claude.ai/artifact/RNvfbEzwqH31HkaDfGqmW1

## Identidade visual (obrigatória)
- Use SÓ `hub/v2/app.css` (variáveis + classes) e `hub/v2/shell.js` (moldura). Nada de cor solta, nada de CSS framework.
  Se faltar uma classe genérica, crie CSS da sua tela num `<style>` curto usando as variáveis `var(--…)`.
- Marca: azul `#0229C4`, lima `#9FE870` (sucesso/destaque, texto em cima sempre tinta), tinta `#05153F`.
  Fontes: Plus Jakarta Sans (interface), Space Grotesk (números, classe `.num`), Urbanist (títulos de página).
  Referência completa: `DESIGN/readme.md` e `DESIGN/tokens/`.
- Dois temas: claro (branco + menu azul-escuro) e escuro (fundo azul-escuro). Teste os dois (`v2.setTheme(true)`).
- Princípios: uma ação principal por tela (`.btn.pri`), 3–5 números no topo (`.card.kpis`), depois uma lista/tabela.
  Cor só para estado (`.st.ok/.att/.bad`, `.tag`). Sem emoji. Números formatados com `v2.brl`, `v2.pct`, `v2.int`.
  Estados vazios (`.empty`) e carregando (`.skel`) em toda tela. Funciona no celular (≥ 375 px).
- Textos em português do Brasil, simples, sem jargão.

## Esqueleto de uma tela
```html
<!doctype html><html lang="pt-BR"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Financeiro · upScale</title><link rel="stylesheet" href="/hub/v2/app.css"></head>
<body data-page="financeiro" data-title="Financeiro">
<main class="v2-main" id="page">
  <div class="page-head"><div><h1>Financeiro</h1><p>Dezembro de 2026</p></div><div class="actions"><button class="btn pri">…</button></div></div>
  <section class="card kpis">…</section>
</main>
<script src="/hub/v2/shell.js"></script>
<script>v2.ready(async (me) => { const d = await v2.api('/api/admin/v2/financeiro.php'); /* render */ });</script>
</body></html>
```
`data-page` precisa ser o id do menu em `shell.js` (visao, clientes, ranking, financeiro, parceiros, funil, live, alertas, erros, estudio, equipe, parceiro).
Telas da camada "Workspace do cliente" (funil, live, estúdio) usam também `data-scope="workspace"`: o topo mostra o seletor de cliente
e `await v2.ws()` devolve o id do workspace atual (vem de `?ws=`, senão o último usado).
Páginas públicas (relatório do cliente) e o portal do parceiro usam `data-layout="bare"` e montam o próprio topo, com as mesmas variáveis.

## Backend
- PHP 8.3 + PDO; MySQL em produção, SQLite local. Siga o padrão de `api/admin/*.php` (bootstrap, `AdminAuth`, `JsonResponse`).
- Endpoints novos em `api/admin/v2/<frente>.php`. Classes novas em `src/<Pasta>/`.
- Toda checagem de papel no servidor. super_admin vê tudo; `partner_admin` só o que é dele; `merchant_admin` só o próprio workspace.
- Migrations: SÓ o número da sua frente (tabela abaixo), sempre nos dois arquivos `NNNN_nome.mysql.sql` e `NNNN_nome.sqlite.sql`.
- Testes: adicione testes em `tests/` no padrão existente e rode `php scripts/test.php` (hoje há 1 falha conhecida: MasterUsersAndWorkspacesTest).
- Nunca coloque segredo em código. Chaves ficam no EasyPanel/config.

## Frentes, arquivos e migration de cada uma
| # | Frente | Branch | Migration | Arquivos principais |
|---|---|---|---|---|
| 1 | Fundação, equipe e busca | feat/v2-fundacao | 0044 | equipe.html, api/admin/v2/equipe.php, badges.php, search.php |
| 2 | Métricas e visão geral | feat/v2-visao | 0045 | index.html, api/admin/v2/visao.php, src/Metrics/, scripts/metrics-run.php |
| 3 | Clientes (CRM) e ficha | feat/v2-clientes | 0046 | clientes.html, cliente.html, api/admin/v2/clientes.php, src/Crm/ |
| 4 | Ranking e benchmark | feat/v2-ranking | — | ranking.html, api/admin/v2/ranking.php |
| 5 | Alertas | feat/v2-alertas | 0047 | alertas.html, api/admin/v2/alertas.php, src/Alerts/, scripts/alerts-run.php |
| 6 | Central de erros | feat/v2-erros | 0048 | erros.html, api/admin/v2/erros.php, api/events.php, src/Errors/ |
| 7 | Estúdio de páginas | feat/v2-estudio | 0049 | estudio.html, api/admin/v2/estudio.php |
| 8 | Financeiro (super admin) | feat/v2-financeiro | 0050 | financeiro.html, api/admin/v2/financeiro.php, src/Billing/ (planos, linhas, custos) |
| 9 | Relatório + Pix da fatura | feat/v2-relatorio | 0051 | relatorio do cliente em /r/{token}, src/Billing/InvoiceReport.php, src/Billing/InvoicePix.php |
| 10 | Parceiros | feat/v2-parceiros | 0052 | parceiros.html, parceiro.html (portal), api/admin/v2/parceiros.php, src/Partners/ |
| 11 | Funil de vendas | feat/v2-funil | 0053 | funil.html, api/admin/v2/funil.php, src/Funnel/ (estatísticas por etapa, versões, teste A/B) |
| 12 | Live | feat/v2-live | 0054 | live.html, api/admin/v2/live.php, src/Live/ (sessões, roteiro, relatório), live.php (sala do comprador) |

Arquivos compartilhados: mexa no mínimo possível e descreva no PR.
`shell.js`/`app.css`: não edite; peça a mudança no PR. `src/Billing/Billing.php`: dono é a frente 8
(a frente 10 pode acrescentar UMA chamada em `markPaid`). `router.php`/`deploy/nginx.conf`: só a frente 9 (rota `/r/`).
`index.html` (página da oferta): só a frente 6 (captura de erros). `live.php` e `src/Live/LiveRoom.php`: só a frente 12.
`src/Campaigns/OfferFlow*` e `api/admin/offer-flow.php`: só a frente 11.

Regra de negócio do parceiro: a porcentagem é definida pelo super admin ao criar o parceiro (campo obrigatório no cadastro),
com exceção opcional por cliente.

## Entrega
Todas as frentes trabalham ao mesmo tempo na MESMA cópia do repositório (branch `feat/v2-base`).
Por isso: NÃO rode nenhum comando git que mude estado (add, commit, checkout, switch, stash, reset, restore, merge, rebase, pull, push, clean).
`git status`/`git diff` pode. Edite só os seus arquivos; quem integra e faz os commits é o coordenador.
Rodar `php scripts/test.php` é permitido (os testes de outras frentes podem estar pela metade: olhe só os seus).
Ao terminar, responda com: lista exata de arquivos criados/alterados, o que fez, como testar e o que ficou de fora.
NÃO mexa em `main`, NÃO faça deploy.
