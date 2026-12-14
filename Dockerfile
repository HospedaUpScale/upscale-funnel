FROM php:8.3-fpm-alpine

# Extensões PHP necessárias (MySQL, SQLite e OPcache)
RUN apk add --no-cache sqlite-dev nginx \
    && docker-php-ext-install pdo pdo_mysql pdo_sqlite opcache

# Configuração OPcache para alta performance
RUN echo "opcache.enable=1" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.memory_consumption=128" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.interned_strings_buffer=16" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.max_accelerated_files=10000" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.validate_timestamps=0" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.jit=1255" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.jit_buffer_size=64M" >> /usr/local/etc/php/conf.d/opcache.ini

# Limites de upload do PHP alinhados ao api/admin/upload.php (imagens até 15 MB).
# O padrão do PHP é 2 MB, o que barraria a maioria das fotos de capa.
RUN echo "upload_max_filesize=15M" > /usr/local/etc/php/conf.d/uploads.ini \
    && echo "post_max_size=16M" >> /usr/local/etc/php/conf.d/uploads.ini

# PHP-FPM tuning para 50k+ acessos
RUN echo "pm = dynamic" > /usr/local/etc/php-fpm.d/zz-performance.conf \
    && echo "pm.max_children = 50" >> /usr/local/etc/php-fpm.d/zz-performance.conf \
    && echo "pm.start_servers = 10" >> /usr/local/etc/php-fpm.d/zz-performance.conf \
    && echo "pm.min_spare_servers = 5" >> /usr/local/etc/php-fpm.d/zz-performance.conf \
    && echo "pm.max_spare_servers = 20" >> /usr/local/etc/php-fpm.d/zz-performance.conf \
    && echo "pm.max_requests = 1000" >> /usr/local/etc/php-fpm.d/zz-performance.conf

# Copia configuração do Nginx
COPY deploy/nginx.conf /etc/nginx/http.d/default.conf

# Instala as dependências de envio de notificações usando a versão travada.
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock /var/www/html/
RUN cd /var/www/html && composer install --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --optimize-autoloader

# Copia código do projeto
COPY . /var/www/html
WORKDIR /var/www/html

# Permissões
# uploads/ recebe as imagens enviadas pelo painel (api/admin/upload.php).
# Monte um volume persistente nesse caminho no painel de deploy, senão as imagens somem a cada novo deploy.
# Logs ficam em storage/logs (o Nginx nunca entrega storage/).
RUN mkdir -p /var/www/html/storage/logs /var/www/html/uploads \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/uploads \
    && chmod -R 775 /var/www/html/storage /var/www/html/uploads

# Script de inicialização (limpa quebras de linha CRLF do Windows)
COPY deploy/start.sh /start.sh
COPY deploy/jobs.sh /jobs.sh
RUN sed -i 's/\r$//' /start.sh /jobs.sh && chmod +x /start.sh /jobs.sh

EXPOSE 80

CMD ["/start.sh"]

