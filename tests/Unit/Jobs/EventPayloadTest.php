<?php
/**
 * Tests for job payloads and webhook signatures.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use Ticketforge\Jobs\DeliverWebhook;
use Ticketforge\Jobs\EventPayload;

/**
 * Payloads survive the round trip through the queue's JSON storage.
 */
final class EventPayloadTest extends TestCase {

	public function test_round_trip_through_json(): void {
		$payload = new EventPayload( 'ticket.transitioned', 12, 'WEB-3', 4, [ 'to' => 'done' ], '2026-01-02T03:04:05+00:00', 'abc', 2 );

		// Unit tests run without WordPress, so wp_json_encode() is not available.
		$stored = json_decode( (string) json_encode( $payload->to_array() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$this->assertIsArray( $stored );
		$this->assertEquals( $payload, EventPayload::from_array( $stored ) );
	}

	public function test_garbage_input_becomes_safe_defaults(): void {
		$payload = EventPayload::from_array(
			[
				'event'     => [ 'not a string' ],
				'ticket_id' => 'abc',
				'data'      => [
					'ok' => 1,
					5    => 'numeric keys are dropped',
				],
				'attempt'   => -3,
			]
		);

		$this->assertSame( '', $payload->event );
		$this->assertSame( 0, $payload->ticket_id );
		$this->assertSame( [ 'ok' => 1 ], $payload->data );
		$this->assertSame( 1, $payload->attempt );
		$this->assertSame( 1, $payload->int( 'ok' ) );
		$this->assertSame( '', $payload->string( 'missing' ) );
	}

	public function test_next_attempt_keeps_the_delivery_id(): void {
		$next = ( new EventPayload( 'ticket.created', 1, 'WEB-1', 1, [], '', 'delivery-1' ) )->next_attempt();

		$this->assertSame( 2, $next->attempt );
		$this->assertSame( 'delivery-1', $next->delivery );
	}

	public function test_signature_covers_timestamp_and_body(): void {
		$signature = DeliverWebhook::sign( '{"a":1}', 1700000000, 'secret' );

		// Same value any receiver computes: HMAC-SHA256("1700000000.{"a":1}", "secret").
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', '1700000000.{"a":1}', 'secret' ), $signature );
		$this->assertNotSame( $signature, DeliverWebhook::sign( '{"a":1}', 1700000001, 'secret' ) );
		$this->assertNotSame( $signature, DeliverWebhook::sign( '{"a":2}', 1700000000, 'secret' ) );
	}
}
