<?php
/**
 * Tests for watchers, background jobs and caching.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use DateTimeImmutable;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Jobs\DeliverWebhook;
use Ticketforge\Jobs\EventPayload;
use Ticketforge\Jobs\EventRelay;
use Ticketforge\Jobs\PruneActivity;
use Ticketforge\Jobs\SendDigest;
use Ticketforge\Jobs\SendNotifications;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Settings\Settings;
use Ticketforge\Tests\Support\FakeQueue;
use WP_REST_Request;

/**
 * Stage 11: watchers, notification emails, webhooks, recurring jobs, caching.
 */
final class AsyncTest extends TestCase {

	/**
	 * Emails "sent" during the test.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $mails = [];

	/**
	 * HTTP requests made during the test.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = [];

	public function set_up(): void {
		parent::set_up();
		$this->mails    = [];
		$this->requests = [];

		// Capture email instead of sending it (pre_wp_mail short-circuits wp_mail()).
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, array $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		update_option( Settings::OPTION, [ 'notifications_enabled' => true ] );
	}

	/**
	 * Answer every outgoing HTTP request with this status (and record it).
	 *
	 * @param int                   $status  HTTP status.
	 * @param array<string, string> $headers Response headers.
	 */
	private function fake_http( int $status, array $headers = [] ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, array $args, string $url ) use ( $status, $headers ) {
				$this->requests[] = [
					'url'  => $url,
					'args' => $args,
				];
				return [
					'headers'  => $headers,
					'body'     => '',
					'response' => [
						'code'    => $status,
						'message' => '',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
	}

	/**
	 * Configure a webhook.
	 */
	private function enable_webhooks(): void {
		update_option(
			Settings::OPTION,
			[
				'notifications_enabled' => true,
				'webhook_url'           => 'https://hooks.example.com/ticketforge',
				'webhook_secret'        => 'test-secret',
			]
		);
	}

	public function test_reporter_assignee_and_commenters_watch_automatically(): void {
		$reporter  = $this->make_user();
		$assignee  = $this->make_user();
		$commenter = $this->make_user();
		$ticket    = $this->make_ticket( $this->make_project(), [ 'assignee_id' => $assignee ], $reporter );
		$this->plugin()->comments()->add( $ticket, 'Me too', $commenter );

		$watchers = $this->plugin()->watching()->watchers( $ticket->id );
		sort( $watchers );
		$this->assertSame( [ $reporter, $assignee, $commenter ], $watchers );
	}

	public function test_toggle_and_cleanup_on_delete(): void {
		$user   = $this->make_user();
		$ticket = $this->make_ticket( $this->make_project() );
		$watch  = $this->plugin()->watching();

		$this->assertTrue( $watch->toggle( $ticket->id, $user ) );
		$this->assertFalse( $watch->toggle( $ticket->id, $user ) );
		$watch->toggle( $ticket->id, $user );

		$this->plugin()->tickets()->delete( $ticket->id );
		$this->assertSame( [], $watch->watchers( $ticket->id ) );
	}

	public function test_rest_watch_endpoint(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( 'tf_developer' ) );
		$GLOBALS['wp_rest_server'] = null;

		$path     = '/ticketforge/v1/tickets/' . $ticket->key . '/watch';
		$response = rest_do_request( new WP_REST_Request( 'POST', $path ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['watching'] );

		$response = rest_do_request( new WP_REST_Request( 'DELETE', $path ) );
		$this->assertFalse( $response->get_data()['watching'] );
	}

	public function test_relay_queues_notification_and_webhook_jobs(): void {
		$this->enable_webhooks();
		$queue  = new FakeQueue();
		$relay  = new EventRelay( $queue );
		$ticket = $this->make_ticket( $this->make_project() );

		$relay->transitioned( $ticket, Status::Todo, Status::InProgress, 7 );

		$notify = $queue->for_hook( SendNotifications::HOOK );
		$hooks  = $queue->for_hook( DeliverWebhook::HOOK );
		$this->assertCount( 1, $notify );
		$this->assertCount( 1, $hooks );
		$this->assertSame( 'in_progress', $notify[0]['payload']['data']['to'] );
		$this->assertNotSame( '', $hooks[0]['payload']['delivery'] );
	}

	public function test_relay_respects_disabled_notifications(): void {
		update_option( Settings::OPTION, [ 'notifications_enabled' => false ] );
		$queue = new FakeQueue();

		( new EventRelay( $queue ) )->created( $this->make_ticket( $this->make_project() ), 1 );

		$this->assertSame( [], $queue->jobs );
	}

	public function test_real_queue_stores_jobs_in_action_scheduler(): void {
		$ticket = $this->make_ticket( $this->make_project() );

		$this->plugin()->tickets()->transition( $ticket->id, Status::InProgress, $ticket->reporter_id );

		$this->assertNotFalse( as_has_scheduled_action( SendNotifications::HOOK, null, 'ticketforge' ) );
	}

	public function test_notifications_go_to_watchers_but_not_the_actor(): void {
		$actor    = $this->make_user();
		$assignee = $this->make_user();
		$watcher  = $this->make_user();
		$ticket   = $this->make_ticket( $this->make_project(), [ 'assignee_id' => $assignee ], $actor );
		$this->plugin()->watching()->toggle( $ticket->id, $watcher );

		$sent = $this->plugin()->notification_job()->handle(
			new EventPayload( 'ticket.transitioned', $ticket->id, (string) $ticket->key, $actor, [ 'to' => 'in_review' ] )
		);

		$this->assertSame( 2, $sent );
		$to = array_column( $this->mails, 'to' );
		$this->assertContains( get_userdata( $assignee )->user_email, $to );
		$this->assertContains( get_userdata( $watcher )->user_email, $to );
		$this->assertNotContains( get_userdata( $actor )->user_email, $to );
		$this->assertStringContainsString( 'In Review', (string) $this->mails[0]['subject'] );
		$this->assertStringContainsString( (string) $ticket->key, (string) $this->mails[0]['message'] );
	}

	public function test_notifications_skip_users_who_lost_access(): void {
		$assignee = $this->make_user( 'tf_developer' );
		$ticket   = $this->make_ticket( $this->make_project(), [ 'assignee_id' => $assignee ] );
		( new \WP_User( $assignee ) )->set_role( 'subscriber' );

		$sent = $this->plugin()->notification_job()->handle( new EventPayload( 'ticket.assigned', $ticket->id, (string) $ticket->key, 0 ) );

		$this->assertSame( 0, $sent );
	}

	public function test_webhook_is_signed(): void {
		$this->enable_webhooks();
		$this->fake_http( 204 );
		$ticket = $this->make_ticket( $this->make_project() );

		$this->plugin()->webhook_job()->handle( new EventPayload( 'ticket.created', $ticket->id, (string) $ticket->key, 1, [], '2026-01-01T00:00:00+00:00', 'd-1' ) );

		$this->assertCount( 1, $this->requests );
		$args    = $this->requests[0]['args'];
		$headers = $args['headers'];
		$this->assertSame( 'https://hooks.example.com/ticketforge', $this->requests[0]['url'] );
		$this->assertSame( 'ticket.created', $headers['X-Ticketforge-Event'] );
		$this->assertSame(
			DeliverWebhook::sign( $args['body'], (int) $headers['X-Ticketforge-Timestamp'], 'test-secret' ),
			$headers['X-Ticketforge-Signature']
		);
		$body = json_decode( $args['body'], true );
		$this->assertSame( (string) $ticket->key, $body['ticket']['key'] );
	}

	public function test_failed_webhook_is_retried_with_backoff(): void {
		$this->enable_webhooks();
		$this->fake_http( 503, [ 'retry-after' => '120' ] );
		$queue = new FakeQueue();
		$job   = new DeliverWebhook( $this->plugin()->ticket_repository(), $this->plugin()->serializer(), $queue );

		$job->handle( new EventPayload( 'ticket.created', 1, 'WEB-1', 1, [], '', 'd-2' ) );

		$this->assertCount( 1, $queue->jobs );
		$this->assertSame( 2, $queue->jobs[0]['payload']['attempt'] );
		$this->assertEqualsWithDelta( time() + 120, $queue->jobs[0]['at'], 2 );
		$this->assertSame( 60, DeliverWebhook::retry_delay( 1 ) );
		$this->assertSame( 480, DeliverWebhook::retry_delay( 4 ) );
	}

	public function test_webhook_gives_up_after_max_attempts(): void {
		$this->enable_webhooks();
		$this->fake_http( 500 );
		$queue = new FakeQueue();
		$job   = new DeliverWebhook( $this->plugin()->ticket_repository(), $this->plugin()->serializer(), $queue );

		$this->expectException( \RuntimeException::class );
		$job->handle( new EventPayload( 'ticket.created', 1, 'WEB-1', 1, [], '', 'd-3', DeliverWebhook::MAX_ATTEMPTS ) );
	}

	public function test_digest_lists_overdue_and_soon_due_tickets_per_assignee(): void {
		$alex    = $this->make_user();
		$project = $this->make_project();
		$this->make_ticket(
			$project,
			[
				'assignee_id' => $alex,
				'due_date'    => '2026-03-01',
				'title'       => 'Overdue thing',
			]
		);
		$this->make_ticket(
			$project,
			[
				'assignee_id' => $alex,
				'due_date'    => '2026-03-11',
				'title'       => 'Due soon',
			]
		);
		$this->make_ticket(
			$project,
			[
				'assignee_id' => $alex,
				'due_date'    => '2026-04-30',
				'title'       => 'Far away',
			]
		);

		$sent = $this->plugin()->digest_job()->handle( new DateTimeImmutable( '2026-03-10', wp_timezone() ) );

		$this->assertSame( 1, $sent );
		$message = (string) $this->mails[0]['message'];
		$this->assertStringContainsString( 'Overdue thing', $message );
		$this->assertStringContainsString( 'Due soon', $message );
		$this->assertStringNotContainsString( 'Far away', $message );
		$this->assertStringContainsString( '2 tickets', (string) $this->mails[0]['subject'] );
	}

	public function test_prune_deletes_old_activity_only(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		$job    = new PruneActivity( $this->plugin()->activity_repository() );

		$this->assertSame( 0, $job->handle() );
		// A year and a day in the future, everything created now is past the 365-day default.
		$this->assertGreaterThan( 0, $job->handle( new DateTimeImmutable( '+366 days' ) ) );
		$this->assertSame( [], $this->plugin()->activity_repository()->for_ticket( $ticket->id ) );
	}

	public function test_counts_are_cached_and_invalidated_on_write(): void {
		$project = $this->make_project();
		$ticket  = $this->make_ticket( $project );
		$repo    = $this->plugin()->ticket_repository();

		$this->assertSame( 1, $repo->count_by_status( $project->id )['todo'] );
		$stamp = wp_cache_get_last_changed( TicketRepository::CACHE_GROUP );

		// A second call is served from the cache: no query runs.
		$queries = $GLOBALS['wpdb']->num_queries;
		$repo->count_by_status( $project->id );
		$this->assertSame( $queries, $GLOBALS['wpdb']->num_queries );

		$this->plugin()->tickets()->transition( $ticket->id, Status::InProgress, $ticket->reporter_id );

		$this->assertNotSame( $stamp, wp_cache_get_last_changed( TicketRepository::CACHE_GROUP ) );
		$counts = $repo->count_by_status( $project->id );
		$this->assertSame( 0, $counts['todo'] );
		$this->assertSame( 1, $counts['in_progress'] );
	}

	public function test_title_edits_in_wp_admin_invalidate_cached_lists(): void {
		$project = $this->make_project();
		$ticket  = $this->make_ticket( $project, [ 'title' => 'Old title' ] );
		$query   = new TicketQuery( project_id: $project->id );
		$this->assertSame( 'Old title', $this->plugin()->ticket_repository()->query( $query )->items[0]->title );

		wp_update_post(
			[
				'ID'         => $ticket->id,
				'post_title' => 'New title',
			]
		);

		$this->assertSame( 'New title', $this->plugin()->ticket_repository()->query( $query )->items[0]->title );
	}
}
