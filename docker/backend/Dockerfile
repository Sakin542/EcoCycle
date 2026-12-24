# EcoCycle Laravel API - development image.
FROM php:8.2-cli-bookworm

# gd (JPEG/PNG/WebP): image handling for profile photos and waste report photos, and fake images in tests.
# exif: reads the rotation flag of phone photos before they are re-encoded without metadata.
# pcntl: lets the Reverb WebSocket server (real-time notifications) stop cleanly on Linux.
# OPcache for the CLI: `php artisan serve` is CLI PHP, so without it every request recompiles
# the framework from the bind-mounted folder (slow on Windows). Files are re-checked every
# second, so code edits still apply straight away.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl libzip-dev libicu-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql zip intl bcmath opcache gd exif pcntl \
    && printf '%s\n' 'memory_limit=256M' \
        'upload_max_filesize=12M' 'post_max_size=48M' 'max_file_uploads=20' \
        'opcache.enable_cli=1' 'opcache.validate_timestamps=1' 'opcache.revalidate_freq=1' \
        'opcache.memory_consumption=192' 'opcache.max_accelerated_files=20000' \
        'realpath_cache_ttl=600' > /usr/local/etc/php/conf.d/ecocycle.ini \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY --chmod=755 entrypoint.sh /usr/local/bin/ecocycle-entrypoint

EXPOSE 8080
ENTRYPOINT ["ecocycle-entrypoint"]
