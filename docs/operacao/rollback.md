# Rollback: voltar a versão anterior em produção

Plano 3.3. Use este roteiro quando uma publicação na `main` quebrar algo que afeta comprador ou pagamento
e a correção não sair em poucos minutos.

> **Teste uma vez antes de precisar** (plano 3.3): fora do horário de pico, com autorização da Rita e do
> Lucas. Registre a data e o resultado no fim deste documento. Os nomes das telas do EasyPanel abaixo
> precisam ser conferidos nesse teste.

## 1. Decidir em 5 minutos

Volte a versão quando acontecer qualquer uma destas situações:

- **Pix:** o comprador não consegue gerar Pix, ou Pix pago não libera cotas.
- **Rifa:** a rifa não consegue registrar vendas (`/api/v1/webhook.php` com erro).
- **Painel:** o painel não abre para ninguém.
- **Saúde:** a tela Saúde ou a Central de erros mostra erro crítico novo, em volume.

Não volte por um problema visual ou de uma tela do painel que não afeta venda: corrija para frente.

## 2. Antes de voltar (2 minutos)

1. **Anote** o commit que está no ar (EasyPanel: Deployments, ou `git log origin/main -1`) e o horário.
2. **Não restaure o backup do banco.** As migrations novas só **acrescentam** tabelas, colunas e
   índices (conferido de 0061 a 0068). O código antigo ignora o que é novo.
   - Restaurar o banco apagaria as vendas e os pagamentos feitos depois do backup.
   - Só restaure se o banco foi corrompido, e com o Lucas.
3. **Não apague nenhuma variável de ambiente.**
   - `APP_KEY` precisa continuar: os tokens dos clientes estão cifrados com ela, e o código antigo
     lê a mesma chave (mesmo formato, conferido na `main` de 15/12).

## 3. Voltar

Pelo EasyPanel (mais rápido):

1. Abra o app do upScale e entre na lista de deploys (Deployments).
2. Escolha o deploy anterior que estava bom e use **Redeploy / Rollback**.
3. Espere o container subir. As migrations rodam e não acham nada para aplicar.

Se o EasyPanel não tiver o deploy anterior, volte pelo git (com a Rita, porque mexe na `main`):

```
git checkout main
git pull
git revert -m 1 <commit do merge que quebrou>
git push origin main
```

O EasyPanel publica de novo a partir da `main`.

**Se existir um container só de rotinas** (`APP_ROLE=jobs`, ver D-22), pare esse container antes.
- O código antigo não conhece `APP_ROLE` e não tem a posse única das rotinas.
- Com dois containers, as rotinas rodariam em dobro.
- O container do site, na versão antiga, já roda as rotinas sozinho.

## 4. Conferir depois de voltar (10 minutos)

- [ ] **Página e Pix:** a página de uma oferta abre e gera Pix. Use o Pix de teste de um cliente de teste, nunca de um cliente real.
- [ ] **Rifa:** uma venda de teste pelo `/api/v1/webhook.php` responde 200.
- [ ] **Painel:** o painel abre e o master entra. O login por e-mail e senha dos super admins
  cadastrados funciona também no código antigo.
- [ ] **Saúde e Central de erros:** sem erro crítico novo.

## 5. O que fica diferente enquanto a versão antiga estiver no ar

O código antigo não tem as proteções novas. Enquanto ele roda:

| Recurso novo | Na versão antiga | O que fazer |
|---|---|---|
| Pagamento "em análise" (valor menor, D-16) | Também não libera as cotas, mas deixa o Pix como pendente, sem marcar nem avisar a equipe | Depois de voltar para a versão nova, conferir na Central de erros os Pix pagos a menos nesse período |
| Fila de aviso à rifa (D-06) | Não reenvia avisos que falharam | Ao voltar para a versão nova, a fila retoma sozinha (desiste depois de 72 h) |
| Login em 2 etapas (D-09) | Não pede o código | Voltar para a versão nova assim que possível |
| Checkout obrigatório (D-14) | Oferta sem gateway pode ser publicada | Não publicar oferta nova nesse período |
| Conciliação diária e resumo de eventos | Não rodam | Nada; retomam na versão nova (a conciliação de um dia pode ser refeita com `--date`) |
| Limite de acessos no banco | Volta a contar em arquivo no container | Nada |

## 6. Depois

1. Abra um registro do incidente: horário, commit, sintoma e o que foi feito.
2. Corrija na `feature/mfmota` → `dev`, com teste que reproduza o problema.
3. Publique de novo seguindo o guia (madrugada, em partes, com a Saúde aberta).

## Registro de testes do rollback

| Data | Quem | De qual commit para qual | Tempo até voltar | Observações |
|---|---|---|---|---|
| (pendente) | | | | Precisa de autorização da Rita e do Lucas |
