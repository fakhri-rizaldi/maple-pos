#!/bin/sh
set -e
cd /var/www/html
# Processes run as www-data but would keep root's HOME; libpq then fails over SSL (Neon) on /root/.postgresql. One HOME for all.
export HOME=/var/www
role="${1:-web}"; [ $# -gt 0 ] && shift
echo "$role" > /tmp/role # read by the image HEALTHCHECK
chown -R www-data:www-data storage bootstrap/cache # volumes mount as root
art() { su-exec www-data php artisan "$@"; }

case "$role" in
  web)
    # Render sets $PORT; Dokploy and local use 8080.
    sed -i "s/listen [0-9]*;/listen ${PORT:-8080};/" /etc/nginx/nginx.conf
    # Dokploy: this single replica migrates on start. Render migrates in its pre-deploy command (role "migrate") and sets SKIP_MIGRATE=1.
    [ "${SKIP_MIGRATE:-0}" = 1 ] || art migrate --force
    art config:cache; art route:cache; art view:cache
    php-fpm -D
    exec nginx -g 'daemon off;'
    ;;
  all)
    # One container for everything (Render single web service): nginx on $PORT, PHP-FPM, Reverb behind /app, queue, scheduler.
    sed -i "s/listen [0-9]*;/listen ${PORT:-8080};/" /etc/nginx/nginx.conf
    [ "${SKIP_MIGRATE:-0}" = 1 ] || art migrate --force
    art config:cache; art route:cache; art view:cache
    echo web > /tmp/role # the image HEALTHCHECK probes HTTP for this role too
    exec /usr/bin/supervisord -c /etc/supervisord.conf
    ;;
  reverb)    art config:cache; exec su-exec www-data php artisan reverb:start --host=0.0.0.0 --port="${PORT:-8081}" ;;
  migrate)   exec su-exec www-data php artisan migrate --force ;;
  queue)     art config:cache; exec su-exec www-data php artisan queue:work --tries=3 ;;
  scheduler) art config:cache; exec su-exec www-data php artisan schedule:work ;;
  *)         exec "$role" "$@" ;;
esac
