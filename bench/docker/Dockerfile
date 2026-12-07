FROM php:8.3-cli

RUN docker-php-ext-install opcache >/dev/null \
 && { echo 'opcache.enable_cli=1'; echo 'opcache.jit=tracing'; echo 'opcache.jit_buffer_size=64M'; } > /usr/local/etc/php/conf.d/opcache-jit.ini

WORKDIR /app
