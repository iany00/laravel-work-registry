#!/bin/sh
set -e

# Run as the owner of the mounted project, so files written by the container
# (caches, composer.lock) belong to you on the host, whatever your uid is.
owner_uid=$(stat -c %u /app)
owner_gid=$(stat -c %g /app)

if [ "$(id -u)" = "0" ] && [ "$owner_uid" != "0" ]; then
    chown "$owner_uid:$owner_gid" /app/vendor /tmp/composer /tmp/composer/cache
    exec su-exec "$owner_uid:$owner_gid" "$0" "$@"
fi

# Dependencies live in a Docker volume (one per PHP version), never in your ./vendor.
if [ ! -f vendor/autoload.php ]; then
    echo "Installing dependencies for PHP $(php -r 'echo PHP_VERSION;')..."
    composer install --no-interaction --prefer-dist --no-progress \
        || composer update --no-interaction --prefer-dist --no-progress
fi

exec "$@"
