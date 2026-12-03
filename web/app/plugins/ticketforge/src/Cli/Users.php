<?php
/**
 * CLI user lookup.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cli;

use WP_CLI;

/**
 * Resolve "--assignee=ada", "--assignee=3" or "--assignee=ada@example.com" to a user ID.
 */
final class Users {

	/**
	 * Find a user by ID, login or email, or stop with an error.
	 *
	 * @param string $identifier ID, login or email.
	 */
	public static function resolve( string $identifier ): int {
		$user = match ( true ) {
			ctype_digit( $identifier )        => get_user_by( 'id', (int) $identifier ),
			str_contains( $identifier, '@' ) => get_user_by( 'email', $identifier ),
			default                           => get_user_by( 'login', $identifier ),
		};

		if ( false === $user ) {
			WP_CLI::error( sprintf( 'User "%s" not found.', $identifier ) );
		}

		return $user->ID;
	}
}
