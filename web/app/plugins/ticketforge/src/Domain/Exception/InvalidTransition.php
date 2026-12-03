<?php
/**
 * Invalid workflow transition.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain\Exception;

use Ticketforge\Domain\Status;

/**
 * Thrown when a ticket is moved to a status the workflow does not allow.
 */
final class InvalidTransition extends TicketforgeException {

	/**
	 * Build the exception with a readable message.
	 *
	 * @param Status $from Current status.
	 * @param Status $to   Requested status.
	 */
	public function __construct( public readonly Status $from, public readonly Status $to ) {
		parent::__construct(
			sprintf(
				/* translators: 1: current status, 2: requested status. */
				__( 'A ticket cannot move from "%1$s" to "%2$s".', 'ticketforge' ),
				$from->label(),
				$to->label()
			)
		);
	}
}
