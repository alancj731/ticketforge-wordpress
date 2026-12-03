<?php
/**
 * Concurrent modification.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain\Exception;

/**
 * Thrown when someone else changed a ticket between our read and our write
 * (optimistic concurrency control).
 */
final class ConcurrentModification extends TicketforgeException {

	/**
	 * Create the exception.
	 */
	public function __construct() {
		parent::__construct( __( 'This ticket was changed by someone else. Reload and try again.', 'ticketforge' ) );
	}
}
