<?php
/**
 * Plugin Name: Ticketforge Login Limit
 * Description: Slows down password guessing. After 5 failed logins from one address within 15 minutes, that address can't log in for 15 minutes.
 * Version:     1.0.0
 * Author:      Ticketforge
 * License:     MIT
 *
 * Covers the login form (wp-login.php) and application passwords (REST API with Basic auth).
 * XML-RPC is already blocked by Caddy.
 *
 * How it decides:
 *   - The address is REMOTE_ADDR, the visitor as Caddy saw them. X-Forwarded-For is ignored:
 *     anyone can send that header. IPv6 addresses are grouped by /64, since one machine
 *     usually has a whole /64 to rotate through.
 *   - Failures are counted per address, in a 15-minute window that starts at the first failure.
 *   - A successful login does not reset the count. The demo accounts' password is public, so a
 *     reset would let anyone mix in a good demo login to keep guessing the admin password forever.
 *   - While an address is locked, even the correct password is refused, so guessing reveals
 *     nothing. The message does not say whether the username exists.
 *   - No address (WP-CLI, cron): never limited.
 *
 * Storage: with a persistent object cache (Redis) the count is incremented atomically, so a burst
 * of parallel guesses can't slip past the limit (same approach as Ticketforge\Security\RateLimiter).
 * Without one, transients: good enough for a single small server.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Site\LoginLimit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Failed logins allowed from one address before it is locked. */
const MAX_FAILURES = 5;

/** Seconds a failure is remembered (counted from the latest failure). */
const WINDOW = 900;

/** Seconds an address stays locked. */
const LOCKOUT = 900;

/** Error code of the "locked" error. */
const ERROR_CODE = 'ticketforge_login_locked';

/** Object cache group. */
const GROUP = 'ticketforge_login';

/**
 * Read a stored number.
 *
 * @param string $key Key.
 */
function stored( string $key ): int {
	return (int) ( wp_using_ext_object_cache() ? wp_cache_get( $key, GROUP ) : get_transient( $key ) );
}

/**
 * Store a number for $ttl seconds.
 *
 * @param string $key   Key.
 * @param int    $value Value.
 * @param int    $ttl   Lifetime in seconds.
 */
function store( string $key, int $value, int $ttl ): void {
	if ( wp_using_ext_object_cache() ) {
		wp_cache_set( $key, $value, GROUP, $ttl );
	} else {
		set_transient( $key, $value, $ttl );
	}
}

/**
 * Forget a stored number.
 *
 * @param string $key Key.
 */
function forget( string $key ): void {
	if ( wp_using_ext_object_cache() ) {
		wp_cache_delete( $key, GROUP );
	} else {
		delete_transient( $key );
	}
}

/**
 * Add one and return the new value. The key lives $ttl seconds from its first increment.
 *
 * @param string $key Key.
 * @param int    $ttl Lifetime in seconds.
 */
function increment( string $key, int $ttl ): int {
	if ( wp_using_ext_object_cache() ) {
		wp_cache_add( $key, 0, GROUP, $ttl );
		return (int) wp_cache_incr( $key, 1, GROUP );
	}
	$count = (int) get_transient( $key ) + 1;
	set_transient( $key, $count, $ttl );
	return $count;
}

/**
 * Transient key for the current visitor's address, or null when there is no usable address.
 */
function address_key(): ?string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as an IP address.
	if ( '' === $ip ) {
		return null;
	}

	if ( str_contains( $ip, ':' ) ) {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return null;
		}
		// Keep the first 64 bits (the network), zero the rest.
		$ip = (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	return 'tf_login_' . md5( $ip );
}

/**
 * Seconds until the current address is unlocked; 0 when it is not locked.
 */
function seconds_locked(): int {
	$key = address_key();
	if ( null === $key ) {
		return 0;
	}
	$until = stored( $key . '_locked' );
	return max( 0, $until - time() );
}

/**
 * The error shown while locked.
 *
 * @param int $seconds Seconds left.
 */
function locked_error( int $seconds ): WP_Error {
	$minutes = max( 1, (int) ceil( $seconds / 60 ) );
	return new WP_Error(
		ERROR_CODE,
		sprintf(
			/* translators: %d: minutes. */
			_n(
				'Too many failed login attempts. Try again in %d minute.',
				'Too many failed login attempts. Try again in %d minutes.',
				$minutes,
				'ticketforge'
			),
			$minutes
		),
		[ 'status' => 429 ]
	);
}

/**
 * Record one failed login for the current address, and lock it when the limit is reached.
 */
function record_failure(): void {
	$key = address_key();
	if ( null === $key || seconds_locked() > 0 ) {
		return;
	}

	if ( increment( $key, WINDOW ) >= MAX_FAILURES ) {
		store( $key . '_locked', time() + LOCKOUT, LOCKOUT );
		forget( $key );
	}
}

/**
 * Filter for `authenticate`: refuse while locked. Runs after WordPress has checked the password
 * (priority 20) and its spam check (99), so it overrides a correct password too.
 *
 * @param mixed $user WP_User, WP_Error or null from the earlier filters.
 * @return mixed
 */
function refuse_while_locked( $user ) {
	$seconds = seconds_locked();
	return $seconds > 0 ? locked_error( $seconds ) : $user;
}

/**
 * Action for `wp_login_failed`: count the failure, unless it was our own "locked" refusal.
 *
 * @param string        $username Username tried.
 * @param WP_Error|null $error    Why it failed.
 */
function on_login_failed( string $username, ?WP_Error $error = null ): void {
	unset( $username );
	if ( null === $error || ERROR_CODE !== $error->get_error_code() ) {
		record_failure();
	}
}

/**
 * Filter for `wp_is_application_passwords_available`: off for a locked address.
 *
 * @param bool $available Available so far.
 */
function application_passwords_available( bool $available ): bool {
	return $available && 0 === seconds_locked();
}

/**
 * Attach the hooks. Named functions, so calling this twice adds nothing twice.
 */
function register(): void {
	add_filter( 'authenticate', __NAMESPACE__ . '\\refuse_while_locked', 100 );
	add_action( 'wp_login_failed', __NAMESPACE__ . '\\on_login_failed', 10, 2 );
	add_action( 'application_password_failed_authentication', __NAMESPACE__ . '\\record_failure', 10, 0 );
	add_filter( 'wp_is_application_passwords_available', __NAMESPACE__ . '\\application_passwords_available' );
}

/**
 * For tests: forget the current address's failures and lock.
 *
 * @internal
 */
function reset(): void {
	$key = address_key();
	if ( null !== $key ) {
		forget( $key );
		forget( $key . '_locked' );
	}
}

register();
