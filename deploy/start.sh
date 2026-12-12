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

# Monitor de saúde (Saúde no painel): confere funil, páginas, vídeo, Pix e entrega das cotas
# a cada 2 minutos. Começa 60 s depois do start para o PHP-FPM e o Nginx já estarem no ar.
(
    sleep 60
    while true; do
        php /var/www/html/scripts/monitor.php >> /var/www/html/storage/logs/monitor.log 2>&1
        # O log não cresce sem limite: guarda só as últimas 2000 linhas.
        tail -n 2000 /var/www/html/storage/logs/monitor.log > /tmp/monitor.log.tmp 2>/dev/null && mv /tmp/monitor.log.tmp /var/www/html/storage/logs/monitor.log
        sleep 120
    done
) &

# Inicia PHP-FPM em background
echo "Starting PHP-FPM..."
php-fpm -D

# Inicia Nginx em foreground
echo "Starting Nginx..."
exec nginx -g "daemon off;"

