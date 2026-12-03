#!/bin/sh
# -----------------------------------------------------------------------------
# Runs due WP-Cron events every minute, forever. Action Scheduler (our job queue)
# is itself triggered from WP-Cron, so this also processes queued emails and webhooks.
#
# Why not a crontab? Containers usually run one foreground process; a shell loop is
# simpler than cron daemons in Alpine images and logs straight to `docker compose logs`.
# -----------------------------------------------------------------------------
set -u

INTERVAL="${CRON_INTERVAL:-60}"

echo "cron: running due events every ${INTERVAL}s"
while true; do
	started=$(date +%s)

	# Never let one failing run kill the loop; the error is printed to the logs.
	wp cron event run --due-now --quiet || echo "cron: wp cron exited with $?" >&2

	elapsed=$(( $(date +%s) - started ))
	[ "$elapsed" -lt "$INTERVAL" ] && sleep $(( INTERVAL - elapsed ))
done
