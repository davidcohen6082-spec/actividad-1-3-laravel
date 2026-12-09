#!/bin/sh
# Arranque en la nube: cachea la configuración, migra la base y levanta el servidor en el puerto que asigna la plataforma.
set -e
cd /app
php artisan config:clear
php artisan storage:link >/dev/null 2>&1 || true
php artisan migrate --force
# SOLO en el primer despliegue: define RUN_SEED=true, y quítala después (los seeders cargan los datos de demostración).
if [ "$RUN_SEED" = "true" ]; then php artisan db:seed --force || echo "AVISO: el sembrado fallo"; fi
php artisan config:cache
php artisan route:cache
exec php artisan serve --host=0.0.0.0 --port="${PORT:-8000}"
