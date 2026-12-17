#!/bin/sh
# upScale — rotinas de fundo (laço). Chamado por deploy/start.sh conforme APP_ROLE:
#   APP_ROLE=all  (padrão) site + rotinas no mesmo container, como sempre foi;
#   APP_ROLE=web  só o site (para ter vários containers do site);
#   APP_ROLE=jobs só as rotinas (um container separado, sem Nginx/PHP-FPM).
# Mesmo com mais de um container rodando rotinas, só um executa por vez: scripts/jobs-leader.php pega a
# posse no banco a cada volta; se esse container parar, outro assume em até 3 minutos.
#
# Rotinas automáticas (antes dependiam de cron no EasyPanel, que nunca foi criado: a Visão geral,
# o Ranking e o Financeiro ficavam zerados). Agora rodam aqui mesmo, em segundo plano:
#   a cada minuto ......... live-tick (roteiro da live), postback-run (reenvio do aviso à rifa)
#   a cada minuto ......... pix-reconcile (Pix da FastSoft pagos sem aviso nas últimas 2 h: libera as cotas)
#   a cada 30 minutos ..... reconcile-run (mesma conferência para as últimas 48 h, a cauda longa)
#   a cada 2 minutos ...... metrics-run (números do painel), alerts-run (alertas), monitor (Saúde)
#   a cada 10 minutos ..... events-rollup (resumo por hora das visitas; limpeza do bruto só com EVENTS_RAW_KEEP_DAYS=90, D-36)
#   1x por dia (07:30 UTC)  errors-cleanup
#   1x por dia (04:00 UTC = 01:00 Brasília)  reconcile-daily (pago × entregue × comissão do dia anterior)
#   1x por dia (03:00 UTC = 00:00 Brasília)  split-run (fecha como pago o período dos clientes com split; alimenta os parceiros)
# Cobrança (billing-run, billing-reminders) e repasse de parceiros (partners-run) NÃO rodam
# sozinhos: mandam mensagem/cobrança para clientes e ficam para ligar quando forem decididos.
# Cada script tem trava própria; o log de cada um guarda só as últimas 2000 linhas.

L=/var/www/html/storage/logs
run() { php /var/www/html/scripts/$1 $2 >> $L/${1%.php}.log 2>&1; tail -n 2000 $L/${1%.php}.log > /tmp/r.tmp 2>/dev/null && mv /tmp/r.tmp $L/${1%.php}.log; }
sleep 30
php /var/www/html/scripts/jobs-leader.php && run metrics-run.php --backfill=30   # recompõe o histórico recente uma vez a cada start
i=0
while true; do
    if ! php /var/www/html/scripts/jobs-leader.php; then
        sleep 60
        continue
    fi
    run live-tick.php
    run postback-run.php
    run pix-reconcile.php   # Pix pagos cujo aviso da FastSoft se perdeu: libera as cotas em até 1 min
    if [ $((i % 30)) -eq 0 ]; then
        run reconcile-run.php   # cauda longa (48 h), pouco frequente para não pressionar a API da FastSoft
    fi
    if [ $((i % 10)) -eq 0 ]; then
        run events-rollup.php --cleanup   # --cleanup só apaga algo com EVENTS_RAW_KEEP_DAYS definido
    fi
    if [ $((i % 2)) -eq 0 ]; then
        run metrics-run.php --quiet
        run alerts-run.php
        run monitor.php
    fi
    TODAY=$(date -u +%Y-%m-%d)
    if [ "$(date -u +%H%M)" \> "0729" ] && [ "$(cat $L/.errors-cleanup 2>/dev/null)" != "$TODAY" ]; then
        run errors-cleanup.php && echo "$TODAY" > $L/.errors-cleanup
    fi
    # Fechamento dos clientes com split à meia-noite de Brasília (03:00 UTC): fecha o dia que acabou; só registra como pago.
    if [ "$(date -u +%H%M)" \> "0259" ] && [ "$(cat $L/.split-run 2>/dev/null)" != "$TODAY" ]; then
        run split-run.php && echo "$TODAY" > $L/.split-run
    fi
    # Conciliação diária do dia anterior (Brasília): divergências vão para a Central de erros.
    if [ "$(date -u +%H%M)" \> "0359" ] && [ "$(cat $L/.reconcile-daily 2>/dev/null)" != "$TODAY" ]; then
        run reconcile-daily.php && echo "$TODAY" > $L/.reconcile-daily
    fi
    i=$((i + 1))
    sleep 60
done
