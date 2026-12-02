FROM debian:bookworm-slim

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates curl gnupg git unzip protobuf-compiler \
    && curl -fsSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg \
    && echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ bookworm main" > /etc/apt/sources.list.d/php.list \
    && apt-get update && apt-get install -y --no-install-recommends \
        apache2 libapache2-mod-php8.3 php8.3-cli php8.3-pgsql php8.3-sqlite3 php8.3-zip \
        php8.3-bcmath php8.3-mbstring php8.3-xml php8.3-curl php8.3-grpc php8.3-redis \
    && (a2dismod mpm_event || true) && a2enmod mpm_prefork php8.3 rewrite headers \
    && php -m | grep -i grpc \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
RUN rm -f index.html && composer create-project laravel/laravel:^12.0 . --no-interaction --prefer-dist \
    && composer require "tymon/jwt-auth:^2.1" "google/protobuf" "grpc/grpc:^1.57" \
                        "php-amqplib/php-amqplib:^3.7" "laravel/reverb:^1.4" "pusher/pusher-php-server:^7.2" \
                        --no-interaction

RUN rm -f app/Models/User.php database/migrations/* database/factories/* database/seeders/* \
          tests/Feature/ExampleTest.php tests/Unit/ExampleTest.php

COPY laravel-app/ /var/www/html/
COPY proto/ /tmp/proto/

RUN mkdir -p generated \
    && protoc -I/tmp/proto --php_out=generated /tmp/proto/warehouse.proto \
    && php -r '$j=json_decode(file_get_contents("composer.json"),true); $j["autoload"]["psr-4"]["Warehouse\\V1\\"]="generated/Warehouse/V1/"; file_put_contents("composer.json", json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));' \
    && composer dump-autoload --optimize

RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' -e 's!access\.log combined!access.log json_access!g' /etc/apache2/sites-available/*.conf \
    && cp docker/security.conf /etc/apache2/conf-available/security-extra.conf && a2enconf security-extra \
    && cp docker/php.ini /etc/php/8.3/apache2/conf.d/99-app.ini \
    && cp docker/php.ini /etc/php/8.3/cli/conf.d/99-app.ini \
    && ln -sf /dev/stdout /var/log/apache2/access.log && ln -sf /dev/stderr /var/log/apache2/error.log \
    && chmod +x docker/entrypoint.sh \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 80
ENTRYPOINT ["docker/entrypoint.sh"]
