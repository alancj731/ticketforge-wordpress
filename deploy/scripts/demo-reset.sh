#!/usr/bin/env bash
# Public demo accounts and demo data for Ticketforge.
#
#   ./demo-reset.sh users   restore the demo logins (cron: every 15 minutes)
#   ./demo-reset.sh all     also rebuild the DEMO project's tickets (cron: nightly)
#
# Demo logins: developer / tryme (Developer role), reporter / tryme (Reporter role).
# Both are denied upload_files. A password or profile change by a visitor is undone on the next run;
# the password is only rewritten when it no longer matches, so normal demo sessions are not logged out.
set -euo pipefail
cd "$(dirname "$0")"

MODE="${1:-users}"
COMPOSE=(docker compose -f compose.prod.yml --env-file .env)
wp() { "${COMPOSE[@]}" exec -T app wp "$@"; }
log() { printf '[demo %s] %s\n' "$(date -u +%FT%TZ)" "$*"; }

restore_users() {
	wp eval-file - <<'PHP'
<?php
add_filter( 'send_email_change_email', '__return_false' );
add_filter( 'send_password_change_email', '__return_false' );
$demo = [
	'developer' => [ 'tf_developer', 'Demo Developer' ],
	'reporter'  => [ 'tf_reporter', 'Demo Reporter' ],
];
foreach ( $demo as $login => [ $role, $name ] ) {
	$email = $login . '@ticketforge.invalid';
	$user  = get_user_by( 'login', $login );
	if ( ! $user ) {
		$id = wp_insert_user( [ 'user_login' => $login, 'user_pass' => 'tryme', 'user_email' => $email, 'display_name' => $name, 'role' => $role ] );
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id );
		}
		$user = get_user_by( 'id', $id );
		WP_CLI::log( "created $login" );
	}
	if ( ! wp_check_password( 'tryme', $user->user_pass, $user->ID ) ) {
		wp_set_password( 'tryme', $user->ID );
		WP_CLI::log( "reset password: $login" );
	}
	$changes = [];
	if ( $user->user_email !== $email ) {
		$changes['user_email'] = $email;
	}
	if ( $user->display_name !== $name ) {
		$changes['display_name'] = $name;
	}
	if ( $changes ) {
		wp_update_user( [ 'ID' => $user->ID ] + $changes );
		WP_CLI::log( "restored profile: $login" );
	}
	$user = get_user_by( 'id', $user->ID );
	if ( [ $role ] !== array_values( $user->roles ) ) {
		$user->set_role( $role );
		WP_CLI::log( "restored role: $login" );
	}
	if ( false !== ( $user->caps['upload_files'] ?? null ) ) {
		$user->add_cap( 'upload_files', false );
		WP_CLI::log( "uploads blocked: $login" );
	}
}
PHP
}

rebuild_demo_project() {
	if ! wp ticketforge project list --format=json | grep -q '"key":"DEMO"'; then
		wp ticketforge project create "Demo" --key=DEMO --lead=admin \
			--description="A sandbox for trying Ticketforge. Everything here is reset every night." --porcelain >/dev/null
		log "created project DEMO"
	fi

	# Delete only the DEMO project's tickets, through Ticketforge's own query and service (which also
	# removes their custom-table rows, activity and comments). Stops if the project can't be found.
	wp eval-file - <<'PHP'
<?php
$plugin  = \Ticketforge\Plugin::instance();
$project = $plugin->projects()->find_by_key( 'DEMO' );
if ( null === $project ) {
	WP_CLI::error( 'Project DEMO not found; nothing deleted.' );
}
$deleted = 0;
for ( $round = 0; $round < 50; $round++ ) {
	$page = $plugin->ticket_repository()->query( new \Ticketforge\Domain\TicketQuery( project_id: $project->id, per_page: 100 ) );
	if ( [] === $page->items ) {
		break;
	}
	foreach ( $page->items as $ticket ) {
		if ( $ticket->project_id !== $project->id ) {
			WP_CLI::error( 'Refusing to delete a ticket outside DEMO.' );
		}
		$plugin->tickets()->delete( $ticket->id );
		++$deleted;
	}
}
WP_CLI::log( "deleted $deleted demo tickets" );
PHP

	# title | type | priority | assignee | reporter | final status
	local samples=(
		"Login page shows a blank screen on Safari|bug|high|developer|reporter|in_progress"
		"Add CSV export to the ticket list|story|medium|developer|reporter|todo"
		"Password reset email never arrives|bug|highest|developer|reporter|in_review"
		"Write onboarding guide for new teammates|task|low||reporter|todo"
		"Dark mode for the Kanban board|story|low|developer|developer|todo"
		"Upgrade MariaDB to the next LTS|task|medium|developer|developer|done"
		"Board drag and drop is slow with 200 cards|bug|medium||reporter|todo"
		"Mobile layout for ticket details|epic|high|developer|reporter|in_progress"
	)
	local s title type prio assignee reporter status key path step
	for s in "${samples[@]}"; do
		IFS='|' read -r title type prio assignee reporter status <<<"$s"
		key="$(wp ticketforge ticket create --project=DEMO --title="$title" --type="$type" --priority="$prio" \
			${assignee:+--assignee="$assignee"} --reporter="$reporter" --user="$reporter" --porcelain)"
		case "$status" in
			in_progress) path="in_progress" ;;
			in_review) path="in_progress in_review" ;;
			done) path="in_progress in_review done" ;;
			*) path="" ;;
		esac
		for step in $path; do
			wp ticketforge ticket transition "$key" "$step" --user=developer >/dev/null
		done
	done
	log "created ${#samples[@]} demo tickets"
}

case "$MODE" in
	users) restore_users ;;
	all) restore_users; rebuild_demo_project ;;
	*) echo "Usage: $0 users|all" >&2; exit 2 ;;
esac
