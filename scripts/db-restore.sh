#!/usr/bin/env bash
# Restaure une sauvegarde chiffrée produite par db-backup.sh ou le workflow GitHub.
#
#   TARGET_DB_URL='postgresql://…' BACKUP_PASSPHRASE='…' scripts/db-restore.sh fichier.dump.gpg
#
# À utiliser sur une base VIDE (nouveau projet Supabase) : aucune option --clean,
# rien n'est supprimé dans la base cible. Ensuite, déployer l'API : le démarrage
# lance `php artisan migrate --force` (migrations manquantes) et réactive RLS.
set -euo pipefail

file="${1:?chemin du fichier .dump.gpg requis}"
: "${TARGET_DB_URL:?TARGET_DB_URL requis}"
: "${BACKUP_PASSPHRASE:?BACKUP_PASSPHRASE requis}"

# Le schéma public existe déjà dans toute base neuve (Supabase compris) : son
# entrée CREATE SCHEMA / COMMENT est retirée de la liste de restauration.
gpg --batch --quiet --pinentry-mode loopback --passphrase-fd 3 --decrypt "$file" 3<<<"$BACKUP_PASSPHRASE" \
  | docker run --rm -i -e PGURL="$TARGET_DB_URL" postgres:17-alpine sh -c '
      set -e
      cat > /tmp/smartq.dump
      pg_restore --list /tmp/smartq.dump | grep -vE "SCHEMA - public|COMMENT - SCHEMA public" > /tmp/smartq.list
      pg_restore --dbname="$PGURL" --no-owner --no-privileges --single-transaction --exit-on-error \
                 --use-list=/tmp/smartq.list /tmp/smartq.dump'

echo "Restauration terminée dans la base cible."
