#!/bin/sh
# Démarrage du conteneur SmartQ (Render, plan gratuit : un seul service web).
#
# 1. Caches Laravel construits avec les vraies variables d'environnement.
# 2. Migrations sous verrou PostgreSQL (smartq:migrate), avant d'ouvrir le port :
#    si elles échouent, le conteneur s'arrête en erreur, Render annule le
#    déploiement et l'ancienne instance continue de servir.
# 3. supervisord (docker/supervisord.conf) lance et surveille Apache, le worker de
#    file, le planificateur et Reverb. SIGTERM / SIGINT lui sont transmis ; il
#    arrête proprement chaque programme.
#
# Tout tourne sous www-data (USER du Dockerfile), jamais en root.
set -eu

cd /var/www/html

export PORT="${PORT:-10000}"
export REVERB_SERVER_PORT="${REVERB_SERVER_PORT:-8081}"
export RUN_MIGRATIONS="${RUN_MIGRATIONS:-true}"
export RUN_QUEUE_WORKER="${RUN_QUEUE_WORKER:-true}"
export RUN_SCHEDULER="${RUN_SCHEDULER:-true}"
export RUN_REVERB="${RUN_REVERB:-true}"

log() { echo "[start] $*"; }

# PID 1 ignore les signaux sans gestionnaire : on en pose un dès le début
supervisor_pid=""
trap 'if [ -n "$supervisor_pid" ]; then kill -TERM "$supervisor_pid" 2>/dev/null || true; else log "Arrêt demandé pendant le démarrage"; exit 143; fi' TERM INT

check_flag() {
  case "$2" in
    true|false) ;;
    *) log "$1 doit valoir true ou false (reçu : $2)"; exit 1 ;;
  esac
}
check_flag RUN_MIGRATIONS "$RUN_MIGRATIONS"
check_flag RUN_QUEUE_WORKER "$RUN_QUEUE_WORKER"
check_flag RUN_SCHEDULER "$RUN_SCHEDULER"
check_flag RUN_REVERB "$RUN_REVERB"

if [ "$REVERB_SERVER_PORT" = "$PORT" ]; then
  log "REVERB_SERVER_PORT (${REVERB_SERVER_PORT}) doit être différent de PORT"
  exit 1
fi

log "SmartQ : démarrage (PORT=${PORT}, APP_ENV=${APP_ENV:-production})"

rm -f /tmp/smartq-fatal
# Cache OPcache des processus artisan (docker/php/smartq.ini) et dossiers d'écriture
mkdir -p /tmp/opcache storage/logs storage/app/public storage/framework/cache/data \
         storage/framework/sessions storage/framework/views bootstrap/cache

# ─── 1. Caches : configuration, routes, vues, événements ─────────────────────
# Pas d'optimize:clear : il viderait aussi le cache applicatif, stocké en base et
# partagé avec l'instance encore en service pendant un déploiement (verrous du
# planificateur, limites de débit).
php artisan optimize --no-interaction

# ─── 2. Migrations (jamais de migrate:fresh / db:wipe / seed ici) ────────────
if [ "$RUN_MIGRATIONS" = "true" ]; then
  log "Migrations…"
  php artisan smartq:migrate --no-interaction
fi

# ─── 3. Processus surveillés ─────────────────────────────────────────────────
log "Lancement d'Apache (port ${PORT}), worker=${RUN_QUEUE_WORKER}, planificateur=${RUN_SCHEDULER}, Reverb=${RUN_REVERB}"
supervisord -c /var/www/html/docker/supervisord.conf &
supervisor_pid=$!

set +e
wait "$supervisor_pid"
status=$?
# wait rend la main dès qu'un signal piégé arrive : attendre la fin réelle
while kill -0 "$supervisor_pid" 2>/dev/null; do
  wait "$supervisor_pid"
  status=$?
done

if [ -f /tmp/smartq-fatal ]; then
  log "Arrêt : un processus indispensable n'a pas pu démarrer (voir [supervisor] plus haut)"
  exit 1
fi

log "Arrêt (code ${status})"
exit "$status"
