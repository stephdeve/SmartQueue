#!/bin/sh
# Démarrage du conteneur SmartQ (Render, plan gratuit : un seul service).
#
# Un seul processus au premier plan (Apache) ; en arrière-plan, sous www-data,
# chacun relancé en boucle s'il s'arrête :
#   - queue:work    : notifications push / in-app, jobs de la file intelligente
#   - schedule:work : expirations d'appel, tickets reportés, clôture de journée
#   - reverb:start  : WebSocket (temps réel), joint par Apache sur /app/
set -eu

cd /var/www/html

# Cache OPcache des processus artisan (voir docker/php/smartq.ini)
mkdir -p /tmp/opcache

export PORT="${PORT:-10000}"
export REVERB_SERVER_PORT="${REVERB_SERVER_PORT:-8081}"

log() { echo "[start.sh] $*"; }

log "SmartQ : démarrage (PORT=${PORT}, APP_ENV=${APP_ENV:-production})"

# ─── 1. Caches construits avec les vraies variables d'environnement ──────────
php artisan optimize:clear >/dev/null 2>&1 || true
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# Disque « public » local (développement) ; en production les fichiers sont sur S3
php artisan storage:link >/dev/null 2>&1 || true

# ─── 2. Migrations (jamais de migrate:fresh / db:wipe / seed ici) ────────────
if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
  log "Migrations…"
  php artisan migrate --force --no-interaction
fi

# Les commandes ci-dessus tournent en root : rendre storage/ et le cache
# accessibles à Apache et aux workers (www-data).
mkdir -p storage/logs storage/app/public storage/framework/cache/data \
         storage/framework/sessions storage/framework/views bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache /tmp/opcache

# ─── 3. Processus d'arrière-plan, relancés en boucle ─────────────────────────
forever() {
  name="$1"; shift
  (
    while true; do
      runuser -u www-data -- "$@" || log "${name} arrêté (code $?)"
      log "${name} : redémarrage dans 3 s"
      sleep 3
    done
  ) &
  log "${name} lancé"
}

if [ "${RUN_QUEUE_WORKER:-true}" = "true" ]; then
  # QUEUE_CONNECTION=database : jamais sync, sinon les envois bloquent les requêtes
  forever queue php artisan queue:work --sleep=3 --tries=3 --timeout=90 --max-time=3600 --memory=96
fi

if [ "${RUN_SCHEDULER:-true}" = "true" ]; then
  forever scheduler php artisan schedule:work
fi

if [ "${RUN_REVERB:-true}" = "true" ]; then
  # Écoute en local uniquement : seul Apache (/app/) est exposé à Internet
  forever reverb php artisan reverb:start --host=127.0.0.1 --port="${REVERB_SERVER_PORT}" --no-interaction
fi

# ─── 4. Apache au premier plan ───────────────────────────────────────────────
log "Apache sur le port ${PORT}"
exec apache2-foreground
