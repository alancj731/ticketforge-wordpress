<?php
/**
 * Rate limiting.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Security;

/**
 * Fixed-window rate limiter: "at most N actions per user per window".
 *
 * With a persistent object cache (Redis), wp_cache_add() + wp_cache_incr() are atomic, so
 * concurrent requests can't slip past the limit. Without one, we fall back to transients,
 * which are good enough for a single small server.
 */
final class RateLimiter {

	private const GROUP = 'ticketforge_rate';

	/**
	 * Record an attempt and report whether it is allowed.
	 *
	 * @param string $action  What is being limited, e.g. "create_ticket".
	 * @param string $subject Who, e.g. "user:42" or "ip:203.0.113.9".
	 * @param int    $limit   Allowed attempts per window.
	 * @param int    $window  Window length in seconds.
	 */
	public function attempt( string $action, string $subject, int $limit, int $window ): bool {
		$bucket = (int) floor( time() / max( 1, $window ) );
		$key    = 'tf_rl_' . md5( $action . '|' . $subject . '|' . $bucket );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, $window );
			$count = wp_cache_incr( $key, 1, self::GROUP );
			return false !== $count && $count <= $limit;
		}

		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, $window );
		return $count <= $limit;
	}
}
