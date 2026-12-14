#!/bin/sh

# Cria diretórios necessários (uploads/ = imagens enviadas pelo painel; monte um volume nele)
# Logs ficam em storage/logs. Cópias antigas em api/logs não são apagadas aqui (podem servir de
# evidência); o Nginx bloqueia esse caminho.
mkdir -p /var/www/html/storage/logs /var/www/html/uploads
chown -R www-data:www-data /var/www/html/storage /var/www/html/uploads
chmod -R 775 /var/www/html/storage /var/www/html/uploads

# Roda migrations a cada start (o migrator só aplica o que falta e usa uma trava no MySQL, então
# duas subidas ao mesmo tempo não aplicam a mesma migração duas vezes).
# IMPORTANTE: NÃO esconder o erro. Antes, o container subia mesmo com migração falhando e o código
# novo rodava sem as tabelas de que precisa. Agora:
#   - tenta MIGRATE_RETRIES vezes (padrão 10, a cada 6 s): cobre o banco ainda subindo junto;
#   - se continuar falhando, o container NÃO sobe (sai com erro e o deploy aparece como falho).
# Emergência: MIGRATIONS_ALLOW_FAILURE=1 no Ambiente volta ao comportamento antigo (sobe assim mesmo).
echo "Running migrations..."
tries=${MIGRATE_RETRIES:-10}
n=1
migrated=1
until php /var/www/html/scripts/migrate.php; do
    if [ "$n" -ge "$tries" ]; then
        echo "ERRO: migrations falharam $n vezes. Verifique DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD no Ambiente e o log acima."
        if [ "${MIGRATIONS_ALLOW_FAILURE:-0}" = "1" ]; then
            echo "MIGRATIONS_ALLOW_FAILURE=1: subindo assim mesmo (o /api/health.php vai responder 503)."
            migrated=0
            break
        fi
        exit 1
    fi
    echo "Migrations falharam (tentativa $n de $tries). Nova tentativa em 6 s..."
    n=$((n + 1))
    sleep 6
done
if [ "$migrated" = "1" ]; then
    touch /var/www/html/storage/.migrated
    echo "Migrations completed!"
fi

# Tokens de API dos clientes guardados com uma chave antiga passam para a chave atual (APP_KEY).
# Necessário antes de desligar o SUPER_ADMIN_TOKEN: o log mostra quantos ficaram ilegíveis (deve ser 0).
php /var/www/html/scripts/reseal-tokens.php || true

# O banco SQLite e a pasta storage/ precisam ser gravaveis pelo PHP-FPM (www-data).
# As migrations rodam como root e criam o arquivo com dono root; sem este chown as leituras
# funcionam mas criar/publicar/salvar falha com "attempt to write a readonly database".
chown -R www-data:www-data /var/www/html/storage
chmod -R 775 /var/www/html/storage
find /var/www/html/storage -type f -exec chmod 664 {} \;

# Rotinas automáticas (antes dependiam de cron no EasyPanel, que nunca foi criado: a Visão geral,
# o Ranking e o Financeiro ficavam zerados). Agora rodam aqui mesmo, em segundo plano:
#   a cada minuto ......... live-tick (roteiro da live), postback-run (reenvio do aviso à rifa)
#   a cada minuto ......... pix-reconcile (Pix da FastSoft pagos sem aviso nas últimas 2 h: libera as cotas)
#   a cada 30 minutos ..... reconcile-run (mesma conferência para as últimas 48 h, a cauda longa)
#   a cada 2 minutos ...... metrics-run (números do painel), alerts-run (alertas), monitor (Saúde)
#   1x por dia (07:30 UTC)  errors-cleanup
#   1x por dia (04:00 UTC = 01:00 Brasília)  reconcile-daily (pago × entregue × comissão do dia anterior)
#   1x por dia (03:00 UTC = 00:00 Brasília)  split-run (fecha como pago o período dos clientes com split; alimenta os parceiros)
# Cobrança (billing-run, billing-reminders) e repasse de parceiros (partners-run) NÃO rodam
# sozinhos: mandam mensagem/cobrança para clientes e ficam para ligar quando forem decididos.
# Cada script tem trava própria; o log de cada um guarda só as últimas 2000 linhas.
(
    L=/var/www/html/storage/logs
    run() { php /var/www/html/scripts/$1 $2 >> $L/${1%.php}.log 2>&1; tail -n 2000 $L/${1%.php}.log > /tmp/r.tmp 2>/dev/null && mv /tmp/r.tmp $L/${1%.php}.log; }
    sleep 30
    run metrics-run.php --backfill=30   # recompõe o histórico recente uma vez a cada start
    i=0
    while true; do
        run live-tick.php
        run postback-run.php
        run pix-reconcile.php   # Pix pagos cujo aviso da FastSoft se perdeu: libera as cotas em até 1 min
        if [ $((i % 30)) -eq 0 ]; then
            run reconcile-run.php   # cauda longa (48 h), pouco frequente para não pressionar a API da FastSoft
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
) &

# Inicia PHP-FPM em background
echo "Starting PHP-FPM..."
php-fpm -D

# Inicia Nginx em foreground
echo "Starting Nginx..."
exec nginx -g "daemon off;"

