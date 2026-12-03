<?php
/**
 * Job payload.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

/**
 * The data a ticket-event job carries.
 *
 * The queue stores job arguments as JSON in the database, so a handler gets back a plain,
 * untyped array. from_array() turns it into a typed object once, at the boundary, so the
 * handlers never have to guess what a key contains.
 */
final class EventPayload {

	/**
	 * Create a payload.
	 *
	 * @param string               $event       Event name, e.g. "ticket.transitioned".
	 * @param int                  $ticket_id   Ticket post ID.
	 * @param string               $key         Ticket key (kept for deleted tickets).
	 * @param int                  $actor_id    Who caused the event.
	 * @param array<string, mixed> $data        Event details.
	 * @param string               $occurred_at ISO 8601 time.
	 * @param string               $delivery    Webhook delivery ID ('' for other jobs).
	 * @param int                  $attempt     Webhook attempt number (1-based).
	 */
	public function __construct(
		public readonly string $event,
		public readonly int $ticket_id,
		public readonly string $key,
		public readonly int $actor_id,
		public readonly array $data = [],
		public readonly string $occurred_at = '',
		public readonly string $delivery = '',
		public readonly int $attempt = 1,
	) {
	}

	/**
	 * Rebuild a payload from what the queue stored.
	 *
	 * @param array<mixed> $raw Stored job argument.
	 */
	public static function from_array( array $raw ): self {
		$data = $raw['data'] ?? [];
		return new self(
			event: is_string( $raw['event'] ?? null ) ? $raw['event'] : '',
			ticket_id: is_numeric( $raw['ticket_id'] ?? null ) ? (int) $raw['ticket_id'] : 0,
			key: is_string( $raw['key'] ?? null ) ? $raw['key'] : '',
			actor_id: is_numeric( $raw['actor_id'] ?? null ) ? (int) $raw['actor_id'] : 0,
			data: is_array( $data ) ? self::string_keys( $data ) : [],
			occurred_at: is_string( $raw['occurred_at'] ?? null ) ? $raw['occurred_at'] : '',
			delivery: is_string( $raw['delivery'] ?? null ) ? $raw['delivery'] : '',
			attempt: is_numeric( $raw['attempt'] ?? null ) ? max( 1, (int) $raw['attempt'] ) : 1,
		);
	}

	/**
	 * The array the queue stores.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * The same payload for the next delivery attempt.
	 */
	public function next_attempt(): self {
		return new self( $this->event, $this->ticket_id, $this->key, $this->actor_id, $this->data, $this->occurred_at, $this->delivery, $this->attempt + 1 );
	}

	/**
	 * A detail as a string ('' if missing).
	 *
	 * @param string $name Detail key.
	 */
	public function string( string $name ): string {
		$value = $this->data[ $name ] ?? '';
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A detail as an integer (0 if missing).
	 *
	 * @param string $name Detail key.
	 */
	public function int( string $name ): int {
		$value = $this->data[ $name ] ?? 0;
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Keep only string keys.
	 *
	 * @param array<mixed> $values Values.
	 * @return array<string, mixed>
	 */
	private static function string_keys( array $values ): array {
		return array_filter( $values, 'is_string', ARRAY_FILTER_USE_KEY );
	}
}
