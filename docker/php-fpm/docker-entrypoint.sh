#!/bin/bash
set -e

echo "Starting application..."

if [ ! -f vendor/autoload.php ]; then
  echo "vendor/ is missing: run 'make composer-install' or 'docker compose run --rm composer'" >&2
  exit 1
fi

# var/ is bind-mounted from the host: make it writable for php-fpm workers (www-data)
mkdir -p var/cache var/log
chown -R www-data:www-data var

# Let the host user (IDE, file manager) manage var/ too, including files created later.
# Not fatal: some filesystems (e.g. Docker Desktop on macOS) do not support ACLs.
setfacl -R -m u:"${HOST_UID:-1000}":rwX -m d:u:"${HOST_UID:-1000}":rwX var \
  || echo "warning: could not set ACL on var/ (not supported by this filesystem), continuing" >&2

# Clear cache as www-data so no root-owned files appear in var/
su www-data -s /bin/sh -c 'php bin/console cache:clear --no-interaction'

echo "Application is ready!"

exec "$@"
