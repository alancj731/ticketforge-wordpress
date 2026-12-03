<?php
/**
 * Not-found exception.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain\Exception;

/**
 * Thrown when a ticket or project does not exist.
 */
final class NotFound extends TicketforgeException {

	/**
	 * Ticket not found.
	 *
	 * @param int|string $id Post ID or key.
	 */
	public static function ticket( int|string $id ): self {
		/* translators: %s: ticket ID or key. */
		return new self( sprintf( __( 'Ticket %s does not exist.', 'ticketforge' ), (string) $id ) );
	}

	/**
	 * Project not found.
	 *
	 * @param int|string $id Term ID or key.
	 */
	public static function project( int|string $id ): self {
		/* translators: %s: project ID or key. */
		return new self( sprintf( __( 'Project %s does not exist.', 'ticketforge' ), (string) $id ) );
	}
}
