<?php
/**
 * Integration tests for the wp-admin screens.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Admin\AdminNotices;
use Ticketforge\Admin\SettingsPage;
use Ticketforge\Admin\TicketFieldsMetaBox;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Security\Roles;

final class AdminTest extends TestCase {

	private function meta_box(): TicketFieldsMetaBox {
		$plugin = $this->plugin();
		return new TicketFieldsMetaBox( $plugin->tickets(), $plugin->ticket_repository(), $plugin->projects(), $plugin->users(), new AdminNotices() );
	}

	/**
	 * Simulate the edit form being submitted.
	 *
	 * @param array<string, string> $fields Ticket fields.
	 */
	private function submit( array $fields ): void {
		$_POST['ticketforge_fields_nonce'] = wp_create_nonce( 'ticketforge_save_fields' );
		$_POST['tf']                       = $fields;
	}

	public function tear_down(): void {
		unset( $_POST['ticketforge_fields_nonce'], $_POST['tf'] );
		parent::tear_down();
	}

	public function test_first_save_turns_a_post_into_a_numbered_ticket(): void {
		wp_set_current_user( $this->make_user() );
		$project = $this->make_project( 'ADM' );
		$post_id = self::factory()->post->create(
			[
				'post_type'  => 'tf_ticket',
				'post_title' => 'Created in wp-admin',
			]
		);

		$this->submit(
			[
				'project_id' => (string) $project->id,
				'priority'   => 'high',
				'labels'     => 'admin',
			]
		);
		$this->meta_box()->save( $post_id, get_post( $post_id ) );

		$ticket = $this->plugin()->tickets()->get( $post_id );
		$this->assertSame( 'ADM-1', (string) $ticket->key );
		$this->assertSame( Priority::High, $ticket->priority );
		$this->assertSame( [ 'admin' ], $ticket->labels );
	}

	public function test_invalid_first_save_keeps_the_post_as_a_draft(): void {
		wp_set_current_user( $this->make_user() );
		$post_id = self::factory()->post->create(
			[
				'post_type'  => 'tf_ticket',
				'post_title' => 'No project chosen',
			]
		);

		$this->submit( [ 'project_id' => '' ] );
		$this->meta_box()->save( $post_id, get_post( $post_id ) );

		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertFalse( $this->plugin()->ticket_repository()->exists( $post_id ) );
		$this->assertNotEmpty( get_transient( 'ticketforge_notices_' . get_current_user_id() ) );
	}

	public function test_saves_without_a_valid_nonce_are_ignored(): void {
		wp_set_current_user( $this->make_user() );
		$ticket = $this->make_ticket( $this->make_project(), [ 'priority' => 'low' ] );

		$_POST['ticketforge_fields_nonce'] = 'forged';
		$_POST['tf']                       = [ 'priority' => 'highest' ];
		$this->meta_box()->save( $ticket->id, get_post( $ticket->id ) );

		$this->assertSame( Priority::Low, $this->plugin()->tickets()->get( $ticket->id )->priority );
	}

	public function test_later_saves_update_fields_and_transition(): void {
		$developer = $this->make_user( Roles::DEVELOPER );
		wp_set_current_user( $developer );
		$ticket = $this->make_ticket( $this->make_project() );

		$this->submit(
			[
				'status'      => 'in_progress',
				'priority'    => 'lowest',
				'assignee_id' => (string) $developer,
			]
		);
		$this->meta_box()->save( $ticket->id, get_post( $ticket->id ) );

		$updated = $this->plugin()->tickets()->get( $ticket->id );
		$this->assertSame( Status::InProgress, $updated->status );
		$this->assertSame( Priority::Lowest, $updated->priority );
		$this->assertSame( $developer, $updated->assignee_id );
	}

	public function test_reporters_cannot_assign_or_transition_through_the_form(): void {
		$reporter = $this->make_user( Roles::REPORTER );
		wp_set_current_user( $reporter );
		$ticket = $this->make_ticket( $this->make_project(), [], $reporter );

		$this->submit(
			[
				'status'      => 'in_progress',
				'assignee_id' => (string) $reporter,
				'priority'    => 'high',
			]
		);
		$this->meta_box()->save( $ticket->id, get_post( $ticket->id ) );

		$updated = $this->plugin()->tickets()->get( $ticket->id );
		$this->assertSame( Status::Todo, $updated->status );
		$this->assertNull( $updated->assignee_id );
		$this->assertSame( Priority::High, $updated->priority, 'Other fields still save.' );
	}

	public function test_settings_are_sanitised(): void {
		$clean = ( new SettingsPage() )->sanitize(
			[
				'notifications_enabled'   => '1',
				'webhook_url'             => 'https://hooks.example.com/tf',
				'webhook_secret'          => '',
				'activity_retention_days' => '99999',
			]
		);

		$this->assertTrue( $clean['notifications_enabled'] );
		$this->assertFalse( $clean['digest_enabled'], 'Unchecked boxes are not submitted at all.' );
		$this->assertSame( 'https://hooks.example.com/tf', $clean['webhook_url'] );
		$this->assertSame( 40, strlen( (string) $clean['webhook_secret'] ), 'A secret is generated for new webhooks.' );
		$this->assertSame( 3650, $clean['activity_retention_days'] );
	}
}
