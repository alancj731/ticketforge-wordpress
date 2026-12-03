<?php
/**
 * Ticket priority.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * How urgent a ticket is.
 */
enum Priority: string {

	case Lowest  = 'lowest';
	case Low     = 'low';
	case Medium  = 'medium';
	case High    = 'high';
	case Highest = 'highest';

	/**
	 * Translatable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Lowest  => __( 'Lowest', 'ticketforge' ),
			self::Low     => __( 'Low', 'ticketforge' ),
			self::Medium  => __( 'Medium', 'ticketforge' ),
			self::High    => __( 'High', 'ticketforge' ),
			self::Highest => __( 'Highest', 'ticketforge' ),
		};
	}

	/**
	 * Numeric weight used for sorting (stored in the database so SQL can ORDER BY it).
	 */
	public function weight(): int {
		return match ( $this ) {
			self::Lowest  => 1,
			self::Low     => 2,
			self::Medium  => 3,
			self::High    => 4,
			self::Highest => 5,
		};
	}

	/**
	 * Find the priority for a stored weight.
	 *
	 * @param int $weight Weight between 1 and 5.
	 * @throws \ValueError When the weight is out of range.
	 */
	public static function from_weight( int $weight ): self {
		foreach ( self::cases() as $priority ) {
			if ( $priority->weight() === $weight ) {
				return $priority;
			}
		}
		throw new \ValueError( sprintf( 'Invalid priority weight %d.', $weight ) );
	}

	/**
	 * Value => label map.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		$options = [];
		foreach ( array_reverse( self::cases() ) as $priority ) {
			$options[ $priority->value ] = $priority->label();
		}
		return $options;
	}
}
