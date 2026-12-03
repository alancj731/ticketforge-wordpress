<?php
/**
 * REST API registration.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Plugin;

/**
 * Registers the ticketforge/v1 routes.
 *
 * Controllers are only created inside `rest_api_init`, which fires on REST requests
 * (and when something asks for the route list), not on normal page views.
 */
final class RestModule implements Hookable {

	/**
	 * Create the module.
	 *
	 * @param Plugin $plugin Service container.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'rest_pre_serve_request', [ $this, 'no_cache_headers' ], 10, 3 );
	}

	/**
	 * Register every controller's routes.
	 */
	public function register_routes(): void {
		$p          = $this->plugin;
		$serializer = $p->serializer();

		$controllers = [
			new TicketsController( $p->tickets(), $p->ticket_repository(), $p->projects(), $p->activity_repository(), $serializer, $p->rate_limiter(), $p->watching() ),
			new CommentsController( $p->tickets(), $p->comments(), $serializer, $p->rate_limiter() ),
			new ProjectsController( $p->projects(), $p->ticket_repository(), $serializer ),
			new HealthController( $p->wpdb(), $p->migrator() ),
		];

		foreach ( $controllers as $controller ) {
			$controller->register_routes();
		}
	}

	/**
	 * Ticket data is private: make sure no proxy or CDN caches our responses.
	 *
	 * @param bool              $served  Whether the request was already served.
	 * @param \WP_HTTP_Response $result  Response.
	 * @param \WP_REST_Request  $request Request.
	 */
	public function no_cache_headers( bool $served, \WP_HTTP_Response $result, \WP_REST_Request $request ): bool {
		if ( str_starts_with( $request->get_route(), '/' . Controller::NAMESPACE . '/' ) && ! headers_sent() ) {
			header( 'Cache-Control: private, no-store' );
		}
		return $served;
	}
}
