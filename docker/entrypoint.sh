#!/bin/sh
set -e

export PORT="${PORT:-10000}"

# Render memberi PORT (default 10000). Generate config nginx dari template.
envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

# Symlink storage publik (abaikan kalau sudah ada)
php artisan storage:link >/dev/null 2>&1 || true

# Migrasi database otomatis. Set RUN_MIGRATIONS=false untuk mematikan.
if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force || echo "WARN: migrate gagal, container tetap dijalankan"
fi

# Queue worker di background agar verifikasi email (VerifyEmailQueued) ikut diproses
# di container local maupun Render tanpa service worker terpisah.
if [ "${RUN_QUEUE_WORKER:-true}" = "true" ]; then
    (
        export HOME=/tmp
        while true; do
            if [ "$(id -u)" = "0" ]; then
                su -p -s /bin/sh www-data -c "php artisan queue:work --sleep=1 --tries=3 --timeout=90 --max-time=3600" || true
            else
                php artisan queue:work --sleep=1 --tries=3 --timeout=90 --max-time=3600 || true
            fi
            sleep 2
        done
    ) &
fi

# Scheduler di background: expire pending, rekonsiliasi pembayaran, pengingat
# pengembalian, dan settlement mingguan. Set RUN_SCHEDULER=false untuk mematikan.
if [ "${RUN_SCHEDULER:-true}" = "true" ]; then
    (
        export HOME=/tmp
        while true; do
            if [ "$(id -u)" = "0" ]; then
                su -p -s /bin/sh www-data -c "php artisan schedule:work" || true
            else
                php artisan schedule:work || true
            fi
            sleep 2
        done
    ) &
fi

# php-fpm di background, nginx di foreground (PID 1)
php-fpm -D
exec nginx -g 'daemon off;'
