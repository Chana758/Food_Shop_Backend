#!/bin/sh
# Starts the API on Render. Runs each time the free server wakes up, so every step is safe to repeat.
set -e
cd /var/www/html

sed -i "s/^Listen .*/Listen ${PORT:-80}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT:-80}>/" /etc/apache2/sites-available/000-default.conf

# Render's "generateValue" makes a 32-byte base64 key without Laravel's "base64:" prefix
case "$APP_KEY" in
  base64:* | "") ;;
  *=) export APP_KEY="base64:$APP_KEY" ;;
esac

php artisan config:cache
php artisan storage:link --force

# If the database is paused or down, start anyway: /api/ping then answers {"db":"down"}
timeout 90 php artisan migrate --force || echo "Migrations did not run: is the database paused?"
case "${DEMO_MODE:-false}" in
  true|1) timeout 90 php artisan db:seed --class=DemoSeeder --force || echo "Demo data was not added" ;;
esac

# The steps above ran as root, the web server does not
chown -R www-data:www-data storage bootstrap/cache

# Cancels KHQR orders that were never paid, every minute (Render's free plan has no cron)
su -s /bin/sh www-data -c "php artisan schedule:work" &

exec apache2-foreground
