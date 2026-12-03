<?php
/**
 * Ticket field validation rules.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * Turns raw input (from forms, the REST API or WP-CLI) into typed, validated values.
 *
 * Each method either returns a clean value or records an error for the field. Errors are
 * collected, not thrown one by one, so a form can show every problem at once.
 *
 * Pure PHP: no WordPress, no database. Checks that need the database (does this user
 * exist?) belong to TicketService.
 */
final class TicketFields {

	public const TITLE_MAX  = 200;
	public const LABEL_MAX  = 50;
	public const LABELS_MAX = 10;
	public const POINTS_MAX = 100;

	/**
	 * Errors collected so far: field => message.
	 *
	 * @var array<string, string>
	 */
	private array $errors = [];

	/**
	 * Errors collected so far.
	 *
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Required one-line title.
	 *
	 * @param mixed $value Raw value.
	 */
	public function title( mixed $value ): string {
		$title = is_scalar( $value ) ? trim( preg_replace( '/\s+/', ' ', (string) $value ) ?? '' ) : '';
		if ( '' === $title ) {
			$this->errors['title'] = __( 'A title is required.', 'ticketforge' );
		} elseif ( mb_strlen( $title ) > self::TITLE_MAX ) {
			/* translators: %d: maximum number of characters. */
			$this->errors['title'] = sprintf( __( 'The title must be %d characters or fewer.', 'ticketforge' ), self::TITLE_MAX );
		}
		return $title;
	}

	/**
	 * Optional description.
	 *
	 * @param mixed $value Raw value.
	 */
	public function description( mixed $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Positive integer ID (required).
	 *
	 * @param string $field Field name for error messages.
	 * @param mixed  $value Raw value.
	 */
	public function required_id( string $field, mixed $value ): int {
		$id = $this->optional_id( $field, $value );
		if ( null === $id && ! isset( $this->errors[ $field ] ) ) {
			$this->errors[ $field ] = __( 'This field is required.', 'ticketforge' );
		}
		return $id ?? 0;
	}

	/**
	 * Positive integer ID, or null for "none". Empty strings and 0 mean "none".
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Raw value.
	 */
	public function optional_id( string $field, mixed $value ): ?int {
		if ( null === $value || '' === $value || 0 === $value || '0' === $value ) {
			return null;
		}
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return (int) $value;
		}
		$this->errors[ $field ] = __( 'Must be a positive whole number.', 'ticketforge' );
		return null;
	}

	/**
	 * Ticket type.
	 *
	 * @param mixed $value Raw value.
	 */
	public function type( mixed $value ): TicketType {
		$type = is_string( $value ) ? TicketType::tryFrom( $value ) : null;
		if ( null === $type ) {
			$this->errors['type'] = __( 'Unknown ticket type.', 'ticketforge' );
			return TicketType::Task;
		}
		return $type;
	}

	/**
	 * Priority.
	 *
	 * @param mixed $value Raw value.
	 */
	public function priority( mixed $value ): Priority {
		$priority = is_string( $value ) ? Priority::tryFrom( $value ) : null;
		if ( null === $priority ) {
			$this->errors['priority'] = __( 'Unknown priority.', 'ticketforge' );
			return Priority::Medium;
		}
		return $priority;
	}

	/**
	 * Story points: 0..POINTS_MAX, or null.
	 *
	 * @param mixed $value Raw value.
	 */
	public function points( mixed $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$points = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false === $points || $points < 0 || $points > self::POINTS_MAX ) {
			/* translators: %d: maximum story points. */
			$this->errors['points'] = sprintf( __( 'Story points must be between 0 and %d.', 'ticketforge' ), self::POINTS_MAX );
			return null;
		}
		return $points;
	}

	/**
	 * Due date in Y-m-d format, or null.
	 *
	 * @param mixed $value Raw value.
	 */
	public function due_date( mixed $value ): ?\DateTimeImmutable {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$date = is_string( $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) ) : false;
		// createFromFormat accepts "2026-02-31" and rolls it over to March; reject that.
		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			$this->errors['due_date'] = __( 'Use a valid date in YYYY-MM-DD format.', 'ticketforge' );
			return null;
		}
		return $date;
	}

	/**
	 * Labels: list of short strings, or a comma-separated string.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	public function labels( mixed $value ): array {
		if ( null === $value || '' === $value ) {
			return [];
		}
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			$this->errors['labels'] = __( 'Labels must be a list.', 'ticketforge' );
			return [];
		}

		$labels = [];
		foreach ( $value as $label ) {
			$label = is_scalar( $label ) ? strtolower( trim( (string) $label ) ) : '';
			if ( '' === $label ) {
				continue;
			}
			if ( mb_strlen( $label ) > self::LABEL_MAX ) {
				/* translators: %d: maximum label length. */
				$this->errors['labels'] = sprintf( __( 'Labels must be %d characters or fewer.', 'ticketforge' ), self::LABEL_MAX );
				return [];
			}
			$labels[ $label ] = $label;
		}

		if ( count( $labels ) > self::LABELS_MAX ) {
			/* translators: %d: maximum number of labels. */
			$this->errors['labels'] = sprintf( __( 'A ticket can have at most %d labels.', 'ticketforge' ), self::LABELS_MAX );
			return [];
		}

		return array_values( $labels );
	}
}
