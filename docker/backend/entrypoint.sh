#!/bin/sh
# Prepares the mounted Laravel app, then serves it on 0.0.0.0:8080.
set -e

if [ ! -f vendor/autoload.php ]; then
  echo "[ecocycle] Installing Composer dependencies..."
  composer install --no-interaction --prefer-dist
fi

if [ ! -f .env ]; then
  echo "[ecocycle] backend/.env is missing. Copy .env.example to .env and run 'php artisan key:generate'." >&2
  exit 1
fi

php artisan config:clear >/dev/null
echo "[ecocycle] Running migrations and idempotent seeders..."
php artisan migrate --force
php artisan db:seed --force

# Enough workers for a dashboard that loads many things at once (React dev mode doubles them).
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-8}"
echo "[ecocycle] API ready on http://127.0.0.1:8080/api/v1"
exec php artisan serve --host=0.0.0.0 --port=8080 --no-reload
