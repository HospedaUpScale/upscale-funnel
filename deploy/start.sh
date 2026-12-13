#!/bin/sh

# Cria diretórios necessários (uploads/ = imagens enviadas pelo painel; monte um volume nele)
# Logs ficam em storage/logs. Cópias antigas em api/logs não são apagadas aqui (podem servir de
# evidência); o Nginx bloqueia esse caminho.
mkdir -p /var/www/html/storage/logs /var/www/html/uploads
chown -R www-data:www-data /var/www/html/storage /var/www/html/uploads
chmod -R 775 /var/www/html/storage /var/www/html/uploads

# Roda migrations a cada start.
# IMPORTANTE: NÃO esconder o erro. Em deploys anteriores o `|| echo ...` mascarava
# falhas de conexão com o banco e ainda criava /storage/.migrated, deixando o
# sistema travado sem tabelas (ex.: "Table 'workspaces' doesn't exist").
# O migrator é idempotente (só aplica o que falta), então rodar a cada start é seguro.
echo "Running migrations..."
if php /var/www/html/scripts/migrate.php; then
    touch /var/www/html/storage/.migrated
    echo "Migrations completed!"

else
    echo "ERRO: migrations falharam. Verifique DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD no Ambiente."
    echo "O container vai subir mesmo assim, mas o site não funcionará ate as migrations rodarem."
fi

# O banco SQLite e a pasta storage/ precisam ser gravaveis pelo PHP-FPM (www-data).
# As migrations rodam como root e criam o arquivo com dono root; sem este chown as leituras
# funcionam mas criar/publicar/salvar falha com "attempt to write a readonly database".
chown -R www-data:www-data /var/www/html/storage
chmod -R 775 /var/www/html/storage
find /var/www/html/storage -type f -exec chmod 664 {} \;

# Rotinas automáticas (antes dependiam de cron no EasyPanel, que nunca foi criado: a Visão geral,
# o Ranking e o Financeiro ficavam zerados). Agora rodam aqui mesmo, em segundo plano:
#   a cada minuto ......... live-tick (roteiro da live)
#   a cada minuto ......... pix-reconcile (Pix da FastSoft pagos sem aviso: libera as cotas)
#   a cada 2 minutos ...... metrics-run (números do painel), alerts-run (alertas), monitor (Saúde)
#   1x por dia (07:30 UTC)  errors-cleanup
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
        run pix-reconcile.php   # Pix pagos cujo aviso da FastSoft se perdeu: libera as cotas em até 1 min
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

