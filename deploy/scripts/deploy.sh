#!/usr/bin/env bash
# -----------------------------------------------------------------------------
# Deploy a release on this server:   ./deploy.sh sha-1a2b3c4
#
#   1. back up the database
#   2. pull the release images
#   3. start them (waits for container healthchecks)
#   4. install WordPress on the very first deploy; activate plugins; run migrations
#   5. check /wp-json/ticketforge/v1/health through the real web server
#   6. on failure, start the previous release again (automatic rollback)
#
# Run from the directory holding compose.prod.yml and .env (CI uploads both scripts
# and compose file there on every deploy). Rolling back by hand is just deploying an
# older tag:  ./deploy.sh sha-<previous>
#
# Environment knobs:
#   DEPLOY_PULL=0        use images already on this machine (local testing)
#   HEALTH_TIMEOUT=60    seconds to wait for a healthy release
# -----------------------------------------------------------------------------
set -euo pipefail

TAG="${1:?Usage: deploy.sh <image-tag>}"
cd "$(dirname "$0")"

COMPOSE=(docker compose -f compose.prod.yml --env-file .env)
STATE_FILE=.current-tag
PREVIOUS="$(cat "$STATE_FILE" 2>/dev/null || true)"
HEALTH_TIMEOUT="${HEALTH_TIMEOUT:-60}"

log() { printf '\033[1m[deploy %s]\033[0m %s\n' "$(date -u +%H:%M:%S)" "$*"; }
wp() { "${COMPOSE[@]}" exec -T app wp "$@"; }

# Values from .env (WP_HOME for the health check). Parsed, not sourced: .env is data.
env_value() { grep -E "^$1=" .env | tail -n1 | cut -d= -f2- | sed -e "s/^['\"]//" -e "s/['\"]$//"; }
WP_HOME="$(env_value WP_HOME)"

start_release() {
	# The shell variable wins over IMAGE_TAG in .env, so .env never needs editing.
	IMAGE_TAG="$1" "${COMPOSE[@]}" up -d --wait --wait-timeout "$HEALTH_TIMEOUT" --remove-orphans
}

healthy() {
	# Ask through Caddy, exactly like a visitor, but resolve the site's name to this
	# machine so DNS or a CDN in front can't hide a broken release.
	local host port scheme url
	scheme="${WP_HOME%%://*}"
	host="${WP_HOME#*://}"; host="${host%%/*}"
	port="${host##*:}"; [[ "$port" == "$host" ]] && port=$([[ "$scheme" == https ]] && echo 443 || echo 80)
	host="${host%%:*}"
	url="${WP_HOME%/}/wp-json/ticketforge/v1/health"

	local deadline=$((SECONDS + HEALTH_TIMEOUT))
	while ((SECONDS < deadline)); do
		if curl --fail --silent --show-error --max-time 5 --resolve "$host:$port:127.0.0.1" "$url" >/dev/null 2>&1; then
			return 0
		fi
		sleep 2
	done
	curl --silent --max-time 5 --resolve "$host:$port:127.0.0.1" "$url" || true
	echo
	return 1
}

rollback() {
	if [[ -z "$PREVIOUS" || "$PREVIOUS" == "$TAG" ]]; then
		log "No previous release to roll back to. Investigate with: docker compose -f compose.prod.yml logs app"
		exit 1
	fi
	log "Rolling back to $PREVIOUS"
	start_release "$PREVIOUS"
	# Database migrations are NOT undone. Migrations must therefore be backwards compatible
	# (add columns/tables; remove old ones only a release later), so the previous code
	# still works with the new schema. For anything worse: ./restore.sh <backup>.
	if healthy; then
		log "Rolled back to $PREVIOUS. Release $TAG is NOT live."
	else
		log "Rollback is unhealthy too: manual intervention needed."
	fi
	exit 1
}

log "Deploying $TAG (current: ${PREVIOUS:-none})"

if [[ -n "$PREVIOUS" ]]; then
	log "Backing up the database"
	./backup.sh
fi

if [[ "${DEPLOY_PULL:-1}" != 0 ]]; then
	log "Pulling images"
	IMAGE_TAG="$TAG" "${COMPOSE[@]}" pull --quiet app web
fi

log "Starting containers"
start_release "$TAG" || rollback

if ! wp core is-installed >/dev/null 2>&1; then
	log "First deploy: installing WordPress"
	ADMIN_EMAIL="$(env_value ADMIN_EMAIL)"
	: "${ADMIN_EMAIL:?Set ADMIN_EMAIL in .env for the first deploy}"
	wp core install --url="$WP_HOME" --title="Ticketforge" --admin_user=admin \
		--admin_email="$ADMIN_EMAIL" --skip-email
	wp rewrite structure '/%postname%/'
	log "Admin user 'admin' created. Set its password with: docker compose -f compose.prod.yml exec app wp user reset-password admin"
fi

log "Activating plugins and theme, running migrations"
wp plugin activate action-scheduler redis-cache ticketforge --quiet || rollback
wp theme activate ticketforge-theme --quiet || rollback
wp ticketforge migrate || rollback
wp cache flush --quiet

log "Health check"
healthy || rollback

echo "$TAG" >"$STATE_FILE"
[[ -n "$PREVIOUS" && "$PREVIOUS" != "$TAG" ]] && echo "$PREVIOUS" >.previous-tag

# Free disk: remove dangling image layers older than a week. Tagged releases stay, so
# older tags remain available for `./deploy.sh <old-tag>` without pulling again.
docker image prune --force --filter "until=168h" >/dev/null || true

log "Release $TAG is live at $WP_HOME"
