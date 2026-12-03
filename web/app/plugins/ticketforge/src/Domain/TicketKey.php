<?php
/**
 * Ticket key value object.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

use Ticketforge\Domain\Exception\ValidationFailed;

/**
 * A human-friendly ticket identifier such as "WEB-42": project key + sequence number.
 *
 * A *value object*: immutable (readonly), always valid (checked in the constructor),
 * and compared by value rather than identity.
 */
final readonly class TicketKey implements \Stringable {

	/**
	 * Create a key.
	 *
	 * @param string $project_key Project key, e.g. "WEB".
	 * @param int    $number      Ticket number within the project, starting at 1.
	 * @throws ValidationFailed When either part is invalid.
	 */
	public function __construct( public string $project_key, public int $number ) {
		if ( ! ProjectKey::is_valid( $project_key ) ) {
			throw ValidationFailed::field( 'key', sprintf( 'Invalid project key "%s".', $project_key ) );
		}
		if ( $number < 1 ) {
			throw ValidationFailed::field( 'key', 'Ticket numbers start at 1.' );
		}
	}

	/**
	 * Parse "WEB-42" (case-insensitive) into a key.
	 *
	 * @param string $key Raw key, e.g. from a URL.
	 * @throws ValidationFailed When the string is not a ticket key.
	 */
	public static function parse( string $key ): self {
		if ( ! preg_match( '/^([A-Za-z][A-Za-z0-9]{1,9})-([1-9][0-9]{0,8})$/', trim( $key ), $matches ) ) {
			throw ValidationFailed::field( 'key', sprintf( '"%s" is not a ticket key like WEB-42.', $key ) );
		}
		return new self( strtoupper( $matches[1] ), (int) $matches[2] );
	}

	/**
	 * Parse, returning null instead of throwing.
	 *
	 * @param string $key Raw key.
	 */
	public static function try_parse( string $key ): ?self {
		try {
			return self::parse( $key );
		} catch ( ValidationFailed ) {
			return null;
		}
	}

	/**
	 * Value equality.
	 *
	 * @param TicketKey $other Key to compare with.
	 */
	public function equals( TicketKey $other ): bool {
		return $this->project_key === $other->project_key && $this->number === $other->number;
	}

	/**
	 * "WEB-42".
	 */
	public function __toString(): string {
		return $this->project_key . '-' . $this->number;
	}
}
