
#!/bin/sh
# Start the application using Railway's assigned port.
set -e

export PORT="${PORT:-8080}"

cd /var/www/html

# Configure Apache to listen on the runtime port.
echo "[start] configuring Apache on port ${PORT}"

sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:8080>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/premier.conf

# Run database migrations before serving requests.
echo "[start] running database migrations"
php scripts/migrate.php

# Start Apache in the foreground.
echo "[start] starting Apache on port ${PORT}"
exec apache2-foreground
