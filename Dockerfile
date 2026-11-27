# The demo image: PHP 8.3 with pdo_pgsql, dependencies baked in at build time.
# `docker compose up` gives a working page with no local PHP at all.
FROM php:8.3-cli

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev unzip git \
    && docker-php-ext-install pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts

COPY . .

RUN composer dump-autoload --no-dev --optimize \
    && chmod +x docker/entrypoint.sh

EXPOSE 8000

CMD ["docker/entrypoint.sh", "php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
