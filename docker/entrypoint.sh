#!/bin/sh
set -e
cd /var/www/html
role="${1:-web}"; [ $# -gt 0 ] && shift
echo "$role" > /tmp/role # read by the image HEALTHCHECK
chown -R www-data:www-data storage bootstrap/cache # volumes mount as root
art() { su-exec www-data php artisan "$@"; }

case "$role" in
  web)
    # Only this role migrates; run it as a single replica so two never migrate at once.
    art migrate --force
    art config:cache; art route:cache; art view:cache
    php-fpm -D
    exec nginx -g 'daemon off;'
    ;;
  reverb)    art config:cache; exec su-exec www-data php artisan reverb:start --host=0.0.0.0 --port=8081 ;;
  queue)     art config:cache; exec su-exec www-data php artisan queue:work --tries=3 ;;
  scheduler) art config:cache; exec su-exec www-data php artisan schedule:work ;;
  *)         exec "$role" "$@" ;;
esac
