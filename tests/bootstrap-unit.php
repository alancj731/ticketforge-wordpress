<?php
/**
 * Bootstrap for unit tests: the Composer autoloader and nothing else. No WordPress, no database.
 *
 * Domain classes call WordPress's translation functions (__() etc.). Instead of loading
 * WordPress, we define tiny stand-ins that return the original English string.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! function_exists( '__' ) ) {
	/**
	 * Test double for __().
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 */
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test double of a core function.
		unset( $domain );
		return $text;
	}
}
