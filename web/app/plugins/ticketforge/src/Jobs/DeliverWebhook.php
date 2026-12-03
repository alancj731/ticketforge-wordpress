<?php
/**
 * Outgoing webhooks.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use Ticketforge\Repository\TicketRepository;
use Ticketforge\Rest\TicketSerializer;
use Ticketforge\Settings\Settings;

use const Ticketforge\VERSION;

/**
 * Background job: POST a signed JSON event to the configured webhook URL.
 *
 * Receivers verify authenticity by recomputing the signature:
 *
 *     expected = "sha256=" + HMAC_SHA256(secret, timestamp + "." + raw_body)
 *
 * and comparing it to X-Ticketforge-Signature (constant-time compare), and reject old
 * timestamps (say, older than 5 minutes) so a captured request can't be replayed later.
 *
 * Failed deliveries are retried with exponential backoff (1, 2, 4, 8 minutes), honouring
 * the receiver's Retry-After header; after MAX_ATTEMPTS the job fails and Action
 * Scheduler logs why.
 */
final class DeliverWebhook {

	public const HOOK         = 'ticketforge/job/webhook';
	public const MAX_ATTEMPTS = 5;

	/**
	 * Create the job.
	 *
	 * @param TicketRepository $tickets    Tickets.
	 * @param TicketSerializer $serializer JSON shapes.
	 * @param Queue            $queue      For retries.
	 */
	public function __construct(
		private readonly TicketRepository $tickets,
		private readonly TicketSerializer $serializer,
		private readonly Queue $queue,
	) {
	}

	/**
	 * Run the job.
	 *
	 * @param EventPayload $payload Event.
	 * @throws \RuntimeException When the last attempt fails (Action Scheduler records it).
	 */
	public function handle( EventPayload $payload ): void {
		$settings = Settings::load();
		if ( ! $settings->webhooks_enabled() ) {
			return;
		}

		$body      = (string) wp_json_encode( $this->body( $payload ) );
		$timestamp = time();
		$response  = wp_safe_remote_post(
			$settings->webhook_url,
			[
				'timeout'     => 5,
				'redirection' => 0,
				'user-agent'  => 'Ticketforge-Webhook/' . VERSION,
				'headers'     => [
					'Content-Type'            => 'application/json',
					'X-Ticketforge-Event'     => $payload->event,
					'X-Ticketforge-Delivery'  => $payload->delivery,
					'X-Ticketforge-Timestamp' => (string) $timestamp,
					'X-Ticketforge-Signature' => self::sign( $body, $timestamp, $settings->webhook_secret ),
				],
				'body'        => $body,
			]
		);

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return;
		}

		$reason = is_wp_error( $response ) ? $response->get_error_message() : "HTTP {$status}";
		if ( $payload->attempt >= self::MAX_ATTEMPTS ) {
			throw new \RuntimeException( sprintf( 'Webhook delivery %s failed after %d attempts: %s', esc_html( $payload->delivery ), (int) $payload->attempt, esc_html( $reason ) ) );
		}

		$header      = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'retry-after' );
		$retry_after = is_string( $header ) ? $header : '';
		$this->queue->schedule( time() + self::retry_delay( $payload->attempt, $retry_after ), self::HOOK, $payload->next_attempt()->to_array() );
	}

	/**
	 * The signature header value.
	 *
	 * @param string $body      Raw JSON body.
	 * @param int    $timestamp Unix time sent in X-Ticketforge-Timestamp.
	 * @param string $secret    Shared secret.
	 */
	public static function sign( string $body, int $timestamp, string $secret ): string {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	/**
	 * Seconds to wait before the next attempt.
	 *
	 * @param int    $attempt     Attempt that just failed (1-based).
	 * @param string $retry_after Retry-After header ('' if none).
	 */
	public static function retry_delay( int $attempt, string $retry_after = '' ): int {
		if ( ctype_digit( $retry_after ) ) {
			return min( HOUR_IN_SECONDS, max( 1, (int) $retry_after ) );
		}
		return min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** ( $attempt - 1 ) ) );
	}

	/**
	 * The JSON document sent to the receiver.
	 *
	 * @param EventPayload $payload Event.
	 * @return array<string, mixed>
	 */
	public function body( EventPayload $payload ): array {
		$ticket = 'ticket.deleted' === $payload->event ? null : $this->tickets->find( $payload->ticket_id );

		return [
			'id'                     => $payload->delivery,
			'event'                  => $payload->event,
			'occurred_at'            => $payload->occurred_at,
			'actor'                  => $this->serializer->user( $payload->actor_id ),
			'data'                   => (object) $payload->data,
			// Always a JSON object, even when empty.
							'ticket' => null === $ticket
								? [
									'id'  => $payload->ticket_id,
									'key' => $payload->key,
								]
								: $this->serializer->summary( $ticket ),
		];
	}
}
