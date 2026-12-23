# EcoCycle Laravel API - development image.
FROM php:8.2-cli-bookworm

# gd (JPEG/PNG/WebP): image handling for profile photos and waste report photos, and fake images in tests.
# exif: reads the rotation flag of phone photos before they are re-encoded without metadata.
# pcntl: lets the Reverb WebSocket server (real-time notifications) stop cleanly on Linux.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl libzip-dev libicu-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql zip intl bcmath opcache gd exif pcntl \
    && echo 'memory_limit=256M' > /usr/local/etc/php/conf.d/ecocycle.ini \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY --chmod=755 entrypoint.sh /usr/local/bin/ecocycle-entrypoint

EXPOSE 8080
ENTRYPOINT ["ecocycle-entrypoint"]
