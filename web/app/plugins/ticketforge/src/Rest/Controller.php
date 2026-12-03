<?php
/**
 * Base REST controller.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Domain\Exception\ConcurrentModification;
use Ticketforge\Domain\Exception\InvalidTransition;
use Ticketforge\Domain\Exception\NotFound;
use Ticketforge\Domain\Exception\TicketforgeException;
use Ticketforge\Domain\Exception\ValidationFailed;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Response;

/**
 * Shared plumbing for Ticketforge endpoints.
 *
 * The important idea: domain exceptions become HTTP status codes in exactly one place.
 *
 *   ValidationFailed        → 400 Bad Request (with per-field messages)
 *   NotFound                → 404 Not Found
 *   ConcurrentModification  → 409 Conflict
 *   InvalidTransition       → 422 Unprocessable Content
 */
abstract class Controller extends WP_REST_Controller {

	public const NAMESPACE = 'ticketforge/v1';

	/**
	 * Route namespace.
	 *
	 * @var string
	 */
	protected $namespace = self::NAMESPACE;

	/**
	 * Run a handler and translate exceptions into proper REST errors.
	 *
	 * @param callable(): (WP_REST_Response|WP_Error) $handler The endpoint logic.
	 */
	protected function respond( callable $handler ): WP_REST_Response|WP_Error {
		try {
			return $handler();
		} catch ( ValidationFailed $e ) {
			return new WP_Error(
				'tf_validation_failed',
				__( 'Some fields are invalid.', 'ticketforge' ),
				[
					'status' => 400,
					'params' => $e->errors,
				]
			);
		} catch ( NotFound $e ) {
			return new WP_Error( 'tf_not_found', $e->getMessage(), [ 'status' => 404 ] );
		} catch ( ConcurrentModification $e ) {
			return new WP_Error( 'tf_conflict', $e->getMessage(), [ 'status' => 409 ] );
		} catch ( InvalidTransition $e ) {
			return new WP_Error(
				'tf_invalid_transition',
				$e->getMessage(),
				[
					'status' => 422,
					'from'   => $e->from->value,
					'to'     => $e->to->value,
				]
			);
		} catch ( TicketforgeException $e ) {
			return new WP_Error( 'tf_error', $e->getMessage(), [ 'status' => 400 ] );
		}
	}

	/**
	 * Permission result for "you may not": 401 when logged out, 403 when logged in.
	 *
	 * @param string $message Explanation.
	 */
	protected function forbidden( string $message = '' ): WP_Error {
		return new WP_Error(
			'rest_forbidden',
			'' !== $message ? $message : __( 'Sorry, you are not allowed to do that.', 'ticketforge' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Too many requests.
	 */
	protected function rate_limited(): WP_Error {
		return new WP_Error( 'tf_rate_limited', __( 'Too many requests. Please slow down.', 'ticketforge' ), [ 'status' => 429 ] );
	}

	/**
	 * Route regex for a ticket key such as WEB-12.
	 */
	protected static function key_pattern(): string {
		return '(?P<key>[A-Za-z][A-Za-z0-9]{1,9}-[1-9][0-9]{0,8})';
	}
}
