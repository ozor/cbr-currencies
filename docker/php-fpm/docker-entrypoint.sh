#!/bin/bash
set -e

echo "Starting application..."

if [ ! -f vendor/autoload.php ]; then
  echo "vendor/ is missing: run 'make composer-install' or 'docker compose run --rm composer'" >&2
  exit 1
fi

# Очистка кеша Symfony
php bin/console cache:clear --no-interaction

echo "Application is ready!"

# Выполнить переданную команду
exec "$@"
