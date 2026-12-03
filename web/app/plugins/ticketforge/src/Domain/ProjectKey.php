<?php
/**
 * Project key rules.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * Rules for project keys: 2–10 characters, uppercase letters and digits, starting with a letter.
 */
final class ProjectKey {

	public const PATTERN = '/^[A-Z][A-Z0-9]{1,9}$/';

	/**
	 * Whether a string is a valid project key.
	 *
	 * @param string $key Candidate key.
	 */
	public static function is_valid( string $key ): bool {
		return 1 === preg_match( self::PATTERN, $key );
	}

	/**
	 * Suggest a key from a project name: "Web Platform" → "WP", "Billing" → "BILL".
	 *
	 * @param string $name Project name.
	 */
	public static function suggest( string $name ): string {
		$words = preg_split( '/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY );
		$words = false === $words ? [] : $words;

		if ( count( $words ) >= 2 ) {
			$key = implode( '', array_map( static fn ( string $word ): string => $word[0], $words ) );
		} else {
			$key = substr( $words[0] ?? 'PRJ', 0, 4 );
		}

		$key = strtoupper( substr( $key, 0, 10 ) );

		// Keys must start with a letter and be at least two characters long.
		if ( ! ctype_alpha( $key[0] ?? '' ) ) {
			$key = 'P' . $key;
		}
		if ( strlen( $key ) < 2 ) {
			$key .= 'X';
		}

		return substr( $key, 0, 10 );
	}
}
