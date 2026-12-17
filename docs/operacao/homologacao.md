# Homologação permanente

Ambiente igual à produção, com banco próprio, por onde toda publicação passa antes da `main` (D-29).
Status: **ainda não criada**. Precisa de acesso ao EasyPanel.

## Criar (uma vez)

1. **MySQL próprio:** no EasyPanel, novo serviço MySQL 8 só da homologação, com usuário e senha próprios.
   Nunca aponte a homologação para o banco da produção.
2. **App:** novo app a partir do mesmo repositório, branch `dev`, com o mesmo `Dockerfile`. Monte um volume
   próprio em `/var/www/html/uploads`.
3. **Domínio:** use um nome com `homolog` (ex.: `homolog.SEU-DOMINIO`). O teste de carga recusa host sem isso.
   Para os clientes de carga, um curinga `*.carga.homolog.SEU-DOMINIO` apontando para o mesmo app.
4. **Ambiente:** valores novos, nunca copiados da produção.

   | Variável | Valor na homologação |
   |---|---|
   | `APP_ENV` | `production` (para se comportar igual) |
   | `DB_DRIVER`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | os do MySQL da homologação |
   | `APP_KEY`, `BUYER_HASH_SECRET`, `ADMIN_TOTP_SECRET` | novos, só da homologação |
   | `APP_URL`, `PUBLIC_BASE_URL`, `CARD_BASE_URL`, `HUB_URL` | o domínio da homologação |
   | `EVENTS_RAW_KEEP_DAYS` | `90`, para testar a limpeza antes da produção |
   | SMTP, push, canal de alertas | vazio, ou um destino só de teste, para não avisar gente real |

5. **Dados:** comece com o banco vazio. Não copie o banco da produção, porque ele tem CPF, telefone e tokens reais.
6. **Pagamentos:** use o Pix de teste. Nenhuma credencial real da FastSoft entra na homologação.

## A cada publicação

1. A `dev` sobe na homologação e as migrations terminam ("Migrations completed!" no log).
2. `https://homolog.SEU-DOMINIO/api/health.php` responde 200.
3. Conferir à mão: entrar no painel, criar oferta, fazer uma venda de teste, pagar com o Pix de teste, ver as cotas.
4. Olhar a Saúde e a Central de erros por alguns minutos.
5. Mudança em pagamento, webhook ou banco: rodar o teste de carga `fumaca` e `normal` (`teste-de-carga.md`).
6. Só então pedir a decisão de publicar na `main`. Antes: backup do MySQL e do volume `uploads`.

## Plataforma de rifa nova

Antes de ligar cada plataforma, confirmar com ela que o aviso repetido com o mesmo `order_id` não gera cotas em
dobro (P-03). Sem essa confirmação, a plataforma não entra em produção.

## Limpeza das visitas na produção (D-36)

As telas já leem o resumo por hora. A limpeza só liga com `EVENTS_RAW_KEEP_DAYS=90`, e **apaga de vez** o detalhe com
mais de 90 dias. Na produção: publicar sem a variável, conferir que os números das telas não mudaram, fazer backup e
só depois cadastrar a variável.
