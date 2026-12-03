<?php
/**
 * /ticketforge/v1/health endpoint.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Database\Migrator;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Health check for load balancers, Docker healthchecks and the deploy script.
 *
 * Public on purpose (monitoring has no login), so it reveals nothing beyond "ok" or
 * "fail" per check: no versions, hostnames or error messages an attacker could use.
 * Returns 200 when healthy and 503 when not, so tools can rely on the status code alone.
 */
final class HealthController extends Controller {

	/**
	 * Create the controller.
	 *
	 * @param \wpdb    $db       Database.
	 * @param Migrator $migrator Schema migrator.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Migrator $migrator ) {
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/health',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'check' ],
				'permission_callback' => '__return_true',
			// Deliberately public; see class docblock.
			]
		);
	}

	/**
	 * Run the checks.
	 */
	public function check(): WP_REST_Response {
		$checks = [
			'database'     => $this->database(),
			'schema'       => ! $this->migrator->needs_migration(),
			'object_cache' => $this->object_cache(),
		];

		$healthy  = ! in_array( false, $checks, true );
		$response = new WP_REST_Response(
			[
				'status' => $healthy ? 'ok' : 'fail',
				'checks' => array_map( static fn ( bool $ok ): string => $ok ? 'ok' : 'fail', $checks ),
			],
			$healthy ? 200 : 503
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Can we run a trivial query?
	 */
	private function database(): bool {
		$this->db->suppress_errors( true );
		$ok = '1' === (string) $this->db->get_var( 'SELECT 1' );
		$this->db->suppress_errors( false );
		return $ok;
	}

	/**
	 * If a persistent object cache (Redis) is configured, does a write/read round-trip work?
	 * Without one, WordPress uses a per-request in-memory cache, which always "works".
	 */
	private function object_cache(): bool {
		if ( ! wp_using_ext_object_cache() ) {
			return true;
		}
		$token = wp_generate_password( 12, false );
		wp_cache_set( 'health', $token, 'ticketforge', 30 );
		return wp_cache_get( 'health', 'ticketforge', true ) === $token;
	}
}
