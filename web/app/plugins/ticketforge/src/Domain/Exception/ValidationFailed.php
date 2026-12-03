<?php
/**
 * Validation failure.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain\Exception;

/**
 * Thrown when input data is invalid. Carries per-field messages for forms and APIs.
 */
final class ValidationFailed extends TicketforgeException {

	/**
	 * Create the exception.
	 *
	 * @param array<string, string> $errors Field name => message.
	 */
	public function __construct( public readonly array $errors ) {
		parent::__construct( implode( ' ', $errors ) );
	}

	/**
	 * Shortcut for a single invalid field.
	 *
	 * @param string $field   Field name.
	 * @param string $message Error message.
	 */
	public static function field( string $field, string $message ): self {
		return new self( [ $field => $message ] );
	}
}
