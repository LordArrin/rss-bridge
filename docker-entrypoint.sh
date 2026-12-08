#!/bin/sh

set -e

# Load environment variables and generate service configs.
#    Persist the normalized env for s6 services (they source this file).
php /app/bin/load-env > /run/rssbridge.env
. /run/rssbridge.env

# Import custom bridges config (Fixes host permission issues for PHP-FPM)
if [ -f /config/.bridges ]; then
    cp /config/.bridges /app/.bridges
    chown nginx:nginx /app/.bridges
    chmod 644 /app/.bridges
    echo "Bridges config: imported from /config/.bridges"
else
    echo "Bridges config: using default (.bridges.default)"
fi

# Import custom bridges (PHP files)
BRIDGE_COUNT=0
if [ -d /config/bridges-v2 ]; then
    for f in /config/bridges-v2/*.php; do
        [ -f "$f" ] || continue
        name=$(basename "$f")
        case "$name" in
            *" "*) continue ;;
        esac
        mkdir -p /app/bridges-v2
        cp "$f" "/app/bridges-v2/$name"
        chown nginx:nginx "/app/bridges-v2/$name"
        BRIDGE_COUNT=$((BRIDGE_COUNT + 1))
    done
fi

if [ "$BRIDGE_COUNT" -eq 0 ]; then
    echo "Bridges code: no custom bridges"
else
    echo "Bridges code: imported ${BRIDGE_COUNT} custom bridges"
fi

# Ensure cache directories are writable
chown -R nginx:nginx /app/cache
chmod 750 /app/cache/opcache
rm -rf /app/cache/opcache/* 2>/dev/null || true

if [ "${CACHE_TYPE:-memcached}" = "file" ]; then
    find "${CACHE_FILE_PATH:-/app/cache}" -maxdepth 1 -name '*.lock' -type f -delete 2>/dev/null || true
fi

# Vendor must be baked into the image (composer is not shipped)
if [ ! -f /app/vendor/autoload.php ]; then
    echo "ERROR: /app/vendor/autoload.php is missing; the image ships a baked vendor directory." >&2
    echo "Rebuild the image instead of mounting over /app without vendor." >&2
    exit 1
fi

# Read memcached configuration and persist it for the memcached service
php /app/config/memcached-config.php >> /run/rssbridge.env
. /run/rssbridge.env

if [ "$MEMCACHED_TYPE" = "none" ]; then
    echo "Cache: backend ${CACHE_TYPE} (memcached skipped)"
elif [ "$MEMCACHED_TYPE" = "external" ]; then
    echo "Cache: external (${MEMCACHED_HOST}:${MEMCACHED_PORT})"
    for i in $(seq 1 10); do
        if nc -z "$MEMCACHED_HOST" "$MEMCACHED_PORT" 2>/dev/null; then
            break
        fi
        if [ "$i" = "10" ]; then
            echo "ERROR: External memcached unavailable"
            exit 1
        fi
        sleep 1
    done
else
    echo "Cache: internal (${MEMCACHED_SOCKET_PATH})"

    mkdir -p "$(dirname "$MEMCACHED_SOCKET_PATH")"
    chown memcached:nginx "$(dirname "$MEMCACHED_SOCKET_PATH")"
    chmod 770 "$(dirname "$MEMCACHED_SOCKET_PATH")"
    rm -f "$MEMCACHED_SOCKET_PATH" 2>/dev/null || true
fi

exit 0
