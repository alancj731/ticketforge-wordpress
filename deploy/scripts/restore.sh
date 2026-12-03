#!/usr/bin/env bash
# -----------------------------------------------------------------------------
# Restore a database backup:   ./restore.sh backups/db-20260101-120000.sql.gz
#
# Replaces the live database. A safety backup of the current state is taken first.
# Add --yes to skip the confirmation prompt (for scripted disaster-recovery drills).
# -----------------------------------------------------------------------------
set -euo pipefail
cd "$(dirname "$0")"

FILE="${1:?Usage: restore.sh <backup.sql.gz> [--yes]}"
[[ -f "$FILE" ]] || { echo "No such file: $FILE" >&2; exit 1; }
COMPOSE=(docker compose -f compose.prod.yml --env-file .env)

if [[ "${2:-}" != "--yes" ]]; then
	read -r -p "Replace the live database with $FILE? Type 'restore' to continue: " answer
	[[ "$answer" == restore ]] || { echo "Aborted."; exit 1; }
fi

echo "Safety backup of the current database first:"
./backup.sh

gunzip -c "$FILE" | "${COMPOSE[@]}" exec -T db sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE"'

# Cached objects describe the old data: drop them.
"${COMPOSE[@]}" exec -T app wp cache flush
echo "Restored $FILE."
