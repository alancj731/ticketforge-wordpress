#!/usr/bin/env bash
# -----------------------------------------------------------------------------
# Database backup:   ./backup.sh            -> backups/db-20260101-120000.sql.gz
#                    ./backup.sh --uploads  -> also backups/uploads-....tar.gz
#
# Keeps the newest BACKUP_KEEP (default 14) of each kind. Backups on the same disk as
# the database protect against mistakes, not against losing the server: copy them off
# the machine too (e.g. a cron job running rclone or restic to object storage).
# -----------------------------------------------------------------------------
set -euo pipefail
cd "$(dirname "$0")"

COMPOSE=(docker compose -f compose.prod.yml --env-file .env)
KEEP="${BACKUP_KEEP:-14}"
STAMP="$(date -u +%Y%m%d-%H%M%S)"
mkdir -p backups
umask 077 # Backups contain password hashes and private data.

# --single-transaction: a consistent snapshot without locking the site.
# The password is read inside the container, so it never appears in this host's
# process list.
"${COMPOSE[@]}" exec -T db sh -c \
	'exec mariadb-dump --single-transaction --quick --routines --triggers -uroot -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE"' |
	gzip >"backups/db-$STAMP.sql.gz.part"
mv "backups/db-$STAMP.sql.gz.part" "backups/db-$STAMP.sql.gz"
echo "Saved backups/db-$STAMP.sql.gz ($(du -h "backups/db-$STAMP.sql.gz" | cut -f1))"

if [[ "${1:-}" == "--uploads" ]]; then
	"${COMPOSE[@]}" exec -T app tar -C web/app -czf - uploads >"backups/uploads-$STAMP.tar.gz"
	echo "Saved backups/uploads-$STAMP.tar.gz"
fi

# Rotate: delete everything but the newest $KEEP files of each kind.
for kind in db uploads; do
	find backups -maxdepth 1 -name "$kind-*" -type f | sort -r | tail -n +"$((KEEP + 1))" | xargs -r rm --
done
