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

# Rotinas automáticas: ver deploy/jobs.sh (lista, horários e posse única entre containers).
# APP_ROLE=all (padrão): site + rotinas; web: só o site; jobs: só as rotinas, sem Nginx/PHP-FPM.
ROLE=${APP_ROLE:-all}
if [ "$ROLE" = "jobs" ]; then
    echo "APP_ROLE=jobs: só rotinas de fundo."
    exec /jobs.sh
fi
if [ "$ROLE" != "web" ]; then
    /jobs.sh &
fi

# Inicia PHP-FPM em background
echo "Starting PHP-FPM..."
php-fpm -D

# Inicia Nginx em foreground
echo "Starting Nginx..."
exec nginx -g "daemon off;"

