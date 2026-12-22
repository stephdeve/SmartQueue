#!/usr/bin/env bash
# Sauvegarde chiffrée d'une base PostgreSQL (Supabase ou ancienne base Railway).
#
#   DB_URL='postgresql://…' BACKUP_PASSPHRASE='…' scripts/db-backup.sh [dossier]
#
# Produit <dossier>/smartq-AAAAMMJJ-HHMM.dump.gpg (format pg_dump « custom »,
# schéma public, chiffré en AES-256). Le dossier par défaut est ~/smartq-backups,
# hors du dépôt : ne jamais committer une sauvegarde.
set -euo pipefail

: "${DB_URL:?DB_URL requis (URL de connexion PostgreSQL)}"
: "${BACKUP_PASSPHRASE:?BACKUP_PASSPHRASE requis (32 caractères minimum)}"
if [ "${#BACKUP_PASSPHRASE}" -lt 32 ]; then
  echo "BACKUP_PASSPHRASE doit faire au moins 32 caractères" >&2; exit 1
fi

dir="${1:-$HOME/smartq-backups}"
mkdir -p "$dir"
umask 077
file="$dir/smartq-$(date -u +%Y%m%d-%H%M).dump.gpg"
# Un pg_dump en échec laisserait un fichier chiffré vide qui ressemble à une sauvegarde
trap 'rm -f "$file"; echo "Échec : aucune sauvegarde écrite" >&2' ERR

# pg_dump 17 via Docker : pas besoin d'installer le client PostgreSQL
docker run --rm -e PGURL="$DB_URL" postgres:17-alpine \
  sh -c 'pg_dump "$PGURL" --schema=public --format=custom --no-owner --no-privileges' \
  | gpg --batch --yes --pinentry-mode loopback --passphrase-fd 3 \
        --symmetric --cipher-algo AES256 --output "$file" 3<<<"$BACKUP_PASSPHRASE"

test -s "$file"
echo "Sauvegarde écrite : $file"
