# Inventário de autenticação das rotas

Gerado por `php scripts/routes-inventory.php` a partir do código (heurística, sem executar nada). Serve de base para a tarefa 2.2 do plano (um único guard por rota). Regere depois de mudar rotas.

Resumo: 80 rotas · 41 ok · 25 só AdminAuth · 14 públicas · 0 do admin sem autenticação.

Colunas: **Autenticação** = como a rota reconhece quem chama · **Permissão** = permissões do `Access` conferidas (papel = compara o papel direto no código) · **Escopo** = limita ao cliente de quem chama · **Local** = sem login quando `APP_ENV=local` · **Escreve** = aceita POST/corpo.

## Observações da revisão (12/12/2026)

1. `api/pix-status.php` era pública pelo número sequencial da transação. **Corrigido**: os detalhes (cotas, números, horário) só saem com a chave devolvida pelo `pix-upsell` ou com o token do card ligado ao pedido; sem eles, só pago/pendente/vencido, com limite de 40 consultas por minuto por IP.
2. As rotas marcadas "só AdminAuth" comparam o papel direto no código, sem a matriz de permissões do `Access` (gestor de contas, operador). É o alvo da tarefa 2.2.
3. 28 rotas dispensam login quando `APP_ENV=local`. Produção nunca pode subir com `APP_ENV=local`.
4. CORS: `api/admin/*` só aceita o próprio domínio e não abre em iframe (**corrigido**). As rotas do comprador e das integrações usam lista de origens (`src/Security/Cors.php`): o próprio domínio, o domínio base, os domínios dos clientes e `CORS_EXTRA_ORIGINS`. Em `CORS_MODE=report` (padrão) ainda liberam para todos e registram origens desconhecidas na Central de erros; `CORS_MODE=enforce` fecha para a lista.
5. `api/v1/offer.php` aceita `workspace_id` na URL e devolve a oferta ativa de qualquer cliente (dado público da oferta; risco baixo).

## Rotas

| Rota | Autenticação | Permissão | Escopo | Local | Escreve | Situação |
|---|---|---|---|---|---|---|
| `api/admin/ai-copy.php` | token admin (AdminAuth) | papel | — | — | — | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/audit-log.php` | token admin (AdminAuth) | — | — | sim | — | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/auth-status.php` | token admin (AdminAuth) | — | — | — | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/billing.php` | token admin (AdminAuth) | papel | — | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/campaign-identity.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/campaigns.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/domains.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/force-payment.php` | token admin (AdminAuth) | papel | — | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/funnels.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/live.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/login.php` | token admin (AdminAuth) | papel | — | — | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/logout.php` | nenhuma | — | — | — | sim | pública (conferir se é de propósito) |
| `api/admin/logs.php` | token admin (AdminAuth) | papel | — | sim | — | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/metrics.php` | token admin (AdminAuth) | papel | — | sim | — | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/offer-flow.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/offer.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/partner-metrics.php` | token admin (AdminAuth) | papel | — | sim | — | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/password.php` | nenhuma | — | — | — | sim | pública (conferir se é de propósito) |
| `api/admin/revenue.php` | token admin (AdminAuth) | papel | — | sim | — | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/sale-push.php` | token admin (AdminAuth) | — | — | — | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/sessions.php` | login do painel (Access) | — | — | — | sim | ok |
| `api/admin/super-dashboard.php` | token admin (AdminAuth) | papel | — | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/two-factor.php` | login do painel (Access) | — | — | — | sim | ok |
| `api/admin/upload.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/users.php` | token admin (AdminAuth) | papel | sim | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/v2/alertas.php` | login do painel (Access), token admin (AdminAuth) | `alerts.manage` | sim | sim | sim | ok |
| `api/admin/v2/badges.php` | login do painel (Access) | — | — | — | — | ok |
| `api/admin/v2/clientes.php` | login do painel (Access), token admin (AdminAuth) | papel | sim | — | sim | ok |
| `api/admin/v2/dados.php` | login do painel (Access), token do card do comprador | `finance.read` | sim | — | — | ok |
| `api/admin/v2/equipe.php` | login do painel (Access) | `team.manage` | — | — | sim | ok |
| `api/admin/v2/erros.php` | login do painel (Access), token admin (AdminAuth) | papel | sim | — | sim | ok |
| `api/admin/v2/estudio.php` | login do painel (Access), token admin (AdminAuth) | papel | sim | sim | sim | ok |
| `api/admin/v2/financeiro.php` | login do painel (Access), token admin (AdminAuth) | — | — | sim | sim | ok |
| `api/admin/v2/funil.php` | login do painel (Access), token do card do comprador | `pages.edit` | sim | sim | sim | ok |
| `api/admin/v2/gateway.php` | token admin (AdminAuth) | `gateway.edit` | — | — | sim | ok |
| `api/admin/v2/implantacao.php` | login do painel (Access), token admin (AdminAuth) | papel | — | — | sim | ok |
| `api/admin/v2/live.php` | token admin (AdminAuth) | `pages.edit` | — | sim | sim | ok |
| `api/admin/v2/manutencao.php` | token admin (AdminAuth) | papel | — | — | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/v2/parceiro.php` | login do painel (Access), token admin (AdminAuth) | — | sim | — | sim | ok |
| `api/admin/v2/parceiros.php` | login do painel (Access), token admin (AdminAuth) | — | sim | — | sim | ok |
| `api/admin/v2/ranking.php` | login do painel (Access), token admin (AdminAuth) | — | sim | sim | sim | ok |
| `api/admin/v2/relatorio.php` | login do painel (Access), token admin (AdminAuth) | — | — | sim | sim | ok |
| `api/admin/v2/rifa-avisos.php` | login do painel (Access) | — | sim | — | sim | ok |
| `api/admin/v2/saude.php` | login do painel (Access) | — | sim | — | sim | ok |
| `api/admin/v2/search.php` | login do painel (Access) | — | — | — | — | ok |
| `api/admin/v2/visao.php` | login do painel (Access), token admin (AdminAuth) | papel | — | sim | sim | ok |
| `api/admin/visual-editor.php` | token admin (AdminAuth) | papel | — | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/webhook-info.php` | token admin (AdminAuth) | papel | — | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/admin/workspaces.php` | token admin (AdminAuth), token de API do cliente | papel | — | sim | sim | só AdminAuth: sem a matriz de permissões do Access |
| `api/events.php` | nenhuma | — | — | — | sim | pública (conferir se é de propósito) |
| `api/health.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `api/index.php` | token de API do cliente | — | — | — | sim | ok |
| `api/order-context.php` | token do card do comprador | — | — | — | sim | ok |
| `api/pix-status.php` | token do card do comprador | — | — | — | — | ok |
| `api/pix-test-pay.php` | token admin (AdminAuth), token do card do comprador | papel | — | — | sim | ok |
| `api/pix-upsell.php` | token do card do comprador | — | — | — | sim | ok |
| `api/track.php` | nenhuma | — | — | — | sim | pública (conferir se é de propósito) |
| `api/v1/card-offer.php` | token do card do comprador | — | — | — | — | ok |
| `api/v1/live-state.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `api/v1/offer.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `api/v1/parceiro-cadastro.php` | nenhuma | — | — | — | sim | pública (conferir se é de propósito) |
| `api/v1/raffle-events.php` | token de API do cliente | — | — | — | sim | ok |
| `api/v1/sorteamos-events.php` | token de API do cliente | — | — | — | sim | ok |
| `api/v1/webhook.php` | token de API do cliente, token do card do comprador | — | — | — | sim | ok |
| `api/v1/winner.php` | token admin (AdminAuth), token de API do cliente, token do card do comprador | papel | — | — | — | ok |
| `api/view.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `api/webhook.php` | token de API do cliente | — | — | — | sim | ok |
| `api/webhook/fastsoft.php` | chave do aviso do gateway | — | — | — | sim | ok |
| `api/webhook/fatura.php` | assinatura HMAC | — | — | — | sim | ok |
| `api/webhook/index.php` | token de API do cliente | — | — | — | sim | ok |
| `api/webhook/pix.php` | token de API do cliente | — | — | — | sim | ok |
| `community.php` | token do card do comprador | — | — | — | — | ok |
| `entry.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `funnel.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `gate.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `live.php` | token do card do comprador | — | — | — | — | ok |
| `modelo.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `offer-public.php` | token do card do comprador | — | — | — | — | ok |
| `report.php` | nenhuma | — | — | — | — | pública (conferir se é de propósito) |
| `router.php` | token de API do cliente | — | — | — | sim | ok |
