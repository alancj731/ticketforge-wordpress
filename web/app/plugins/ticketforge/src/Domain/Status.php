<?php
/**
 * Ticket status.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * Where a ticket is in its lifecycle.
 *
 * A *backed enum* (PHP 8.1+): each case has a string value that is stored in the
 * database, while PHP code works with type-safe cases such as Status::InProgress.
 */
enum Status: string {

	case Todo       = 'todo';
	case InProgress = 'in_progress';
	case InReview   = 'in_review';
	case Done       = 'done';

	/**
	 * Human-readable, translatable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Todo       => __( 'To Do', 'ticketforge' ),
			self::InProgress => __( 'In Progress', 'ticketforge' ),
			self::InReview   => __( 'In Review', 'ticketforge' ),
			self::Done       => __( 'Done', 'ticketforge' ),
		};
	}

	/**
	 * Whether work on the ticket is finished.
	 */
	public function is_closed(): bool {
		return self::Done === $this;
	}

	/**
	 * Board column order, left to right.
	 *
	 * @return list<self>
	 */
	public static function ordered(): array {
		return [ self::Todo, self::InProgress, self::InReview, self::Done ];
	}

	/**
	 * Status values as a value => label map, handy for <select> fields.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		$options = [];
		foreach ( self::ordered() as $status ) {
			$options[ $status->value ] = $status->label();
		}
		return $options;
	}
}
