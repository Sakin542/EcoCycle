# EcoCycle Laravel API - development image.
FROM php:8.2-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl libzip-dev libicu-dev \
    && docker-php-ext-install pdo_mysql zip intl bcmath opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY --chmod=755 entrypoint.sh /usr/local/bin/ecocycle-entrypoint

EXPOSE 8080
ENTRYPOINT ["ecocycle-entrypoint"]
