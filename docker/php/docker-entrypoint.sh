#!/bin/bash

set -e

cat > ./configs/db.json << EOF
{
    "host": "${DB_HOST}",
    "user": "${DB_USER}",
    "pwd": "${DB_PASSWORD}",
    "db": "${DB_NAME}",
    "port": "${DB_PORT}"
}
EOF

if [ "${COMPOSER_INSTALL_ON_START:-0}" = "1" ]; then
    if [ ! -f composer.json ] || [ ! -f composer.lock ]; then
        echo "Composer manifest or lockfile is missing from $(pwd)" >&2
        exit 1
    fi

    composer_fingerprint=$(cat composer.json composer.lock; php -r 'echo PHP_VERSION_ID;')
    composer_fingerprint=$(printf '%s' "$composer_fingerprint" | sha256sum | cut -d ' ' -f 1)
    composer_marker="vendor/.composer-fingerprint"

    if [ ! -f "$composer_marker" ] || [ "$(cat "$composer_marker")" != "$composer_fingerprint" ]; then
        COMPOSER_ALLOW_SUPERUSER=1 composer install --prefer-dist --no-interaction --no-progress
        printf '%s\n' "$composer_fingerprint" > "$composer_marker.tmp"
        mv "$composer_marker.tmp" "$composer_marker"
    fi
fi

exec $@
