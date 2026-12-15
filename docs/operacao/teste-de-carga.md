# Teste de carga do funil do comprador

Roteiro pronto para medir quanto o upScale aguenta antes de um pico (live, sorteio, campanha grande).
Script: `scripts/load/funil.k6.js` (ferramenta [k6](https://k6.io), roda em Docker, sem instalar nada).

> **Nunca rode em produção.** O teste cria vendas, pedidos e Pix. Ele recusa hosts que não tenham
> `homolog`, `staging`, `localhost` ou `127.0.0.1` no nome. A homologação ainda depende de decisão
> (registro de decisões, P-10).

## O que o teste faz

Cada comprador virtual repete o caminho real:

1. A rifa avisa a venda (`POST /api/v1/webhook.php`) e recebe o link do card.
2. O comprador abre a página da oferta e registra a visita (`/api/track.php`).
3. 60% geram o Pix (`POST /api/pix-upsell.php`). Os outros 40% vão embora.
4. Quem gerou consulta o status a cada 3 s por até 45 s (`/api/pix-status.php`), como a página faz.

O Pix é o **Pix de teste** do cliente de carga: nenhuma cobrança chega à FastSoft.

## Perfis

| Perfil | Compradores ao mesmo tempo | Duração | Para quê |
|---|---|---|---|
| `fumaca` | até 5 | 1 min | Conferir que o fluxo funciona antes de subir a carga |
| `normal` | 50 | ~8 min | Um dia comum |
| `pico` | 300 | ~9 min | Live ou sorteio |

## Critérios de aprovação

O k6 sai com erro se algum falhar:

| Medida | Limite |
|---|---|
| Requisições com erro | menos de 1% |
| Aviso de venda da rifa (p95) | até 1,5 s |
| Abrir a página da oferta (p95) | até 1 s |
| Gerar o Pix (p95) | até 3 s |
| Consultar o status (p95) | até 0,5 s |
| Pix gerados com sucesso | mais de 99% |

p95 quer dizer que 95% das chamadas foram mais rápidas que o limite.

## Passo a passo (na homologação)

1. **Ambiente da homologação** (EasyPanel, só no app da homologação):
   - `LOAD_TEST_ALLOWED=1`: libera o preparador.
   - `PIX_UPSELL_PER_MINUTE=100000` e `TRACK_PER_MINUTE=0`: todos os compradores virtuais saem do
     mesmo IP. Sem isso, o limite por IP barra o próprio teste.
   - Banco **MySQL**, igual à produção. Com SQLite o teste falha por "database is locked": isso é
     limite do SQLite, não do sistema.
2. **Preparar o cliente de carga** (terminal do container da homologação):
   ```
   php scripts/load/preparar-homologacao.php
   ```
   O preparador mostra `API_TOKEN` e `OFFER_ID`. O token é de teste e só aparece nesse terminal.
   Não cole o token em chat nem em documento.
3. **Rodar** (de qualquer máquina com Docker, começando pelo perfil `fumaca`):
   ```
   docker run --rm -v "$PWD/scripts/load:/s" grafana/k6 run -e BASE_URL=https://homolog.exemplo -e API_TOKEN=... -e OFFER_ID=... -e PERFIL=fumaca /s/funil.k6.js
   ```
   Se passar, repita com `PERFIL=normal` e depois `PERFIL=pico`.
4. **Acompanhar durante o teste**:
   - a tela **Saúde** e a **Central de erros** da homologação;
   - o uso de CPU e memória do app e do MySQL no EasyPanel.
5. **Limpar**:
   ```
   php scripts/load/preparar-homologacao.php --apagar
   ```
   Depois tire `LOAD_TEST_ALLOWED` do ambiente.

## Como ler o resultado

- **Passou tudo:** anote os números do p95 e o pico de CPU e memória. Eles são a referência para o próximo teste.
- **Página ou status lentos:** o PHP-FPM está no limite. Com o estado compartilhado já no banco
  (D-22), dá para subir mais containers do site, mas antes as imagens precisam de armazenamento
  compartilhado (infra).
- **Gerar o Pix lento:** em produção o tempo depende do gateway. Aqui o gateway é de teste, então a
  lentidão vem do banco ou do PHP.
- **Erros 5xx:** procure na Central de erros e em `storage/logs/api-errors.log` da homologação.

## Conferido

Teste de fumaça em 15/12/2026, numa homologação local em Docker com MySQL:

- 0% de erro;
- página p95 de 17 ms;
- Pix p95 de 95 ms;
- status p95 de 37 ms;
- aviso de venda p95 de 57 ms.

Os números servem só para provar que o roteiro funciona. A medida real é na homologação.
