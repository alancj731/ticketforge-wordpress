<?php
/**
 * Ticket type.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * The kind of work a ticket represents.
 */
enum TicketType: string {

	case Bug   = 'bug';
	case Task  = 'task';
	case Story = 'story';
	case Epic  = 'epic';

	/**
	 * Translatable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Bug   => __( 'Bug', 'ticketforge' ),
			self::Task  => __( 'Task', 'ticketforge' ),
			self::Story => __( 'Story', 'ticketforge' ),
			self::Epic  => __( 'Epic', 'ticketforge' ),
		};
	}

	/**
	 * Only epics can be parents of other tickets.
	 */
	public function can_have_children(): bool {
		return self::Epic === $this;
	}

	/**
	 * Value => label map.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		$options = [];
		foreach ( self::cases() as $type ) {
			$options[ $type->value ] = $type->label();
		}
		return $options;
	}
}
