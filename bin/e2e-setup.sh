#!/bin/sh
# -----------------------------------------------------------------------------
# Prepare the site for end-to-end tests (runs inside the app container):
# a dedicated E2E project, emptied before every run, so tests never touch the
# demo data and every run starts from the same state.
# -----------------------------------------------------------------------------
set -eu

if ! wp term get tf_project e2e --by=slug --field=term_id >/dev/null 2>&1; then
	wp ticketforge project create "End-to-end tests" --key=E2E --lead=alex \
		--description="Scratch project for automated browser tests. Emptied before every run."
fi

# Deleting the posts also removes their ticket rows, activity and watchers (deleted_post hook).
ids=$(wp post list --post_type=tf_ticket --post_status=any --tf_project=e2e --format=ids)
if [ -n "$ids" ]; then
	# shellcheck disable=SC2086 # Word splitting is intended: one argument per ID.
	wp post delete $ids --force --quiet
fi
echo "E2E project ready."
