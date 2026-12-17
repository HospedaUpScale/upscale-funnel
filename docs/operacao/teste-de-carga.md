# Teste de carga do funil do comprador

Roteiro pronto para medir quanto o upScale aguenta antes de um pico (live, sorteio, campanha grande).
Script: `scripts/load/funil.k6.js` (ferramenta [k6](https://k6.io), roda em Docker, sem instalar nada).

> **Nunca rode em produção.** O teste cria vendas, pedidos e Pix. Ele recusa hosts que não tenham
> `homolog`, `staging`, `localhost` ou `127.0.0.1` no nome. Ele roda na homologação permanente
> (D-29), montada conforme `docs/operacao/homologacao.md`.

## O que o teste faz

Cada comprador virtual repete o caminho real:

1. A rifa avisa a venda (`POST /api/v1/webhook.php`) e recebe o link do card.
2. O comprador abre a página da oferta e registra a visita (`/api/track.php`).
3. 60% geram o Pix (`POST /api/pix-upsell.php`). Os outros 40% vão embora.
4. Quem gerou consulta o status a cada 3 s por até 45 s (`/api/pix-status.php`), como a página faz.

O Pix é o **Pix de teste** do cliente de carga: nenhuma cobrança chega à FastSoft.

Cada comprador é sorteado para um dos **clientes de carga**. Cada cliente tem token de API, ação com funil,
domínio de teste e plano com split próprios, para aparecer disputa entre clientes no banco e nas rotinas.

## Perfis (D-28, respostas do Lucas de 17/12/2026)

| Perfil | Clientes | Compradores ao mesmo tempo | Duração | Para quê |
|---|---|---|---|---|
| `fumaca` | 1 | até 5 | 1 min | Conferir que o fluxo funciona |
| `normal` | 5 | 50 | ~8 min | Um dia comum com vários clientes |
| `pico` | 10 | 300 | ~9 min | Sorteio ou live em vários clientes |
| `escala` | 20 | 1.500 | ~15 min | Meta de 6 meses |
| `stress` | 20 | sobe de 100 em 100 | até falhar | Descobrir o teto da VPS |

- **Escala:** a meta tem dois números juntos, 1.500 pessoas na oferta e 500 vendas por minuto. Para os dois
  valerem, cada pessoa fica cerca de 3 minutos na página (1.500 ÷ 500). Dá para mudar com `PERMANENCIA`.
- **Stress:** cada degrau dura 1 minuto. O teste para sozinho quando mais de 20% das chamadas do degrau
  dão erro, ou em 3.000 compradores (`STRESS_MAX`).

## Critérios de aprovação

Valem até o perfil Escala, e o k6 sai com erro se algum falhar. No stress, o resumo mostra em que número de
compradores cada medida passou do limite:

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

1. **Ambiente da homologação** (EasyPanel, só no app da homologação, só durante o teste):
   - `LOAD_TEST_ALLOWED=1`: libera o preparador.
   - `PIX_UPSELL_PER_MINUTE=1000000`, `PIX_STATUS_PER_MINUTE=1000000` e `TRACK_PER_MINUTE=0`: todos os
     compradores virtuais saem do mesmo IP. Sem isso, o limite por IP barra o próprio teste.
   - `APP_ROLE` no padrão (`all`): as rotinas (Saúde, conferência de Pix, métricas, live, split) rodam junto
     com as vendas, como em produção.
   - Banco **MySQL**, igual à produção. Com SQLite o teste falha por "database is locked": isso é
     limite do SQLite, não do sistema.
2. **Preparar os clientes de carga** (terminal do container da homologação):
   ```
   php scripts/load/preparar-homologacao.php --clientes=20 --dominio=carga.homolog.exemplo --saida=-
   ```
   A saída é um JSON com os tokens de teste. Salve em `scripts/load/clientes.json` na máquina que vai
   rodar o k6 (o git ignora esse arquivo). Não cole em chat nem em documento.
3. **Rodar** de uma máquina **fora da VPS**, com Docker (na mesma máquina, o k6 disputa CPU com o site):
   ```
   docker run --rm -v "$PWD/scripts/load:/s" grafana/k6 run -e BASE_URL=https://homolog.exemplo -e PERFIL=fumaca -e RESULTADO=/s/resultado-fumaca.json /s/funil.k6.js
   ```
   Se passar, siga com `normal`, `pico`, `escala` e por último `stress`.
   Com os domínios de teste apontando para o app, use também `-e USAR_DOMINIO=1`.
4. **Acompanhar durante o teste**:
   - a tela **Saúde** e a **Central de erros** da homologação;
   - o uso de CPU, memória e disco do app e do MySQL no EasyPanel.
   - No stress, anote o que falhou primeiro:

   | Suspeito | Onde olhar |
   |---|---|
   | PHP | log do container: `server reached pm.max_children` (hoje são 50 processos) |
   | MySQL | CPU do MySQL no máximo, `SHOW PROCESSLIST` com muitas consultas, erros "deadlock" ou "Too many connections" |
   | Memória | container reiniciado sozinho ou memória perto do limite |
   | Disco | escrita no máximo no gráfico da VPS, com CPU livre |
5. **Limpar**:
   ```
   php scripts/load/preparar-homologacao.php --apagar
   ```
   Depois tire do ambiente as variáveis do passo 1 e apague `clientes.json`.

## Como ler o resultado

- **Passou tudo:** anote os números do p95 e o pico de CPU e memória. Eles são a referência para o próximo teste.
- **Página ou status lentos:** o PHP-FPM está no limite. Com o estado compartilhado já no banco
  (D-22), dá para subir mais containers do site, mas antes as imagens precisam de armazenamento
  compartilhado (infra).
- **Gerar o Pix lento:** em produção o tempo depende do gateway. Aqui o gateway é de teste, então a
  lentidão vem do banco ou do PHP.
- **Erros 5xx:** procure na Central de erros e em `storage/logs/api-errors.log` da homologação.

## O que fazer com o teto encontrado

- **PHP no limite, com CPU livre:** subir `pm.max_children` (Dockerfile), olhando a memória.
- **CPU da VPS no limite:** VPS maior, ou um servidor só para o MySQL se for ele que consome.
- **PHP no limite mesmo assim:** mais containers do site. Antes, as imagens precisam ir para o armazenamento
  de objetos (D-30, `docs/operacao/armazenamento-de-imagens.md`).

## Conferido

17/12/2026, homologação local em Docker com MySQL e 20 clientes. O k6 rodou **na mesma máquina**, então os números
provam que o roteiro funciona, mas **não são o teto da VPS**.

- **Fumaça:** aprovada, sem erro.
- **Stress curto** (degraus de 40 s, até 400 compradores): sem erro em nenhum degrau. Até 200 compradores
  (465 vendas por minuto) tudo ficou dentro do limite. Com 300 (699 por minuto) os tempos passaram do limite e o log
  mostrou `server reached pm.max_children setting (50)`: o primeiro a faltar foi processo do PHP.
- Os perfis `normal`, `pico`, `escala` e o stress completo ainda não rodaram. A medida real é na homologação.
