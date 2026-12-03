<?php
/**
 * Front-end routing and access tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Frontend\AccessGate;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Security\Roles;

final class FrontendTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );

		// Post types and taxonomies only add their rewrite rules if pretty permalinks are on
		// when they are registered. In the test bootstrap they were off: register them again.
		( new TicketPostType() )->register();
		( new ProjectTaxonomy() )->register();
		flush_rewrite_rules( false );
	}

	public function test_tickets_have_key_permalinks(): void {
		$ticket = $this->make_ticket( $this->make_project() );

		$this->assertSame( home_url( '/tickets/WEB-1/' ), get_permalink( $ticket->id ) );
	}

	public function test_key_urls_resolve_to_the_ticket_in_any_case(): void {
		$this->make_ticket( $this->make_project() );
		$ticket = $this->make_ticket( $this->make_project( 'OPS', 'Operations' ) );

		foreach ( [ '/tickets/OPS-1/', '/tickets/ops-1/' ] as $path ) {
			$this->go_to( home_url( $path ) );
			$this->assertTrue( is_singular( 'tf_ticket' ), $path );
			$this->assertSame( $ticket->id, get_queried_object_id(), $path );
		}
	}

	public function test_unknown_keys_are_404(): void {
		$this->make_project();

		$this->go_to( home_url( '/tickets/WEB-404/' ) );

		$this->assertTrue( is_404() );
	}

	public function test_logged_out_visitors_are_sent_to_login_whether_or_not_the_ticket_exists(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( 0 );
		$gate = new AccessGate();

		$this->go_to( get_permalink( $ticket->id ) );
		$this->assertSame( AccessGate::LOGIN, $gate->decide() );

		$this->go_to( home_url( '/tickets/WEB-999/' ) );
		$this->assertSame( AccessGate::LOGIN, $gate->decide(), 'Same answer, so ticket keys cannot be probed.' );

		$this->go_to( home_url( '/projects/web/' ) );
		$this->assertSame( AccessGate::LOGIN, $gate->decide() );
	}

	public function test_accounts_without_a_ticketforge_role_are_forbidden(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->go_to( get_permalink( $ticket->id ) );

		$this->assertSame( AccessGate::FORBIDDEN, ( new AccessGate() )->decide() );
	}

	public function test_team_members_and_public_pages_are_allowed(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		$gate   = new AccessGate();

		wp_set_current_user( 0 );
		$this->go_to( home_url( '/' ) );
		$this->assertSame( AccessGate::ALLOW, $gate->decide(), 'The landing page is public.' );

		wp_set_current_user( $this->make_user( Roles::REPORTER ) );
		$this->go_to( get_permalink( $ticket->id ) );
		$this->assertSame( AccessGate::ALLOW, $gate->decide() );
	}

	public function test_tickets_never_appear_in_sitemaps_or_embeds(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( 0 );

		$post_types = apply_filters( 'wp_sitemaps_post_types', get_post_types( [ 'public' => true ], 'objects' ) );
		$taxonomies = apply_filters( 'wp_sitemaps_taxonomies', get_taxonomies( [ 'public' => true ], 'objects' ) );

		$this->assertArrayNotHasKey( 'tf_ticket', $post_types );
		$this->assertArrayNotHasKey( 'tf_project', $taxonomies );
		$this->assertSame( 0, apply_filters( 'oembed_request_post_id', $ticket->id, get_permalink( $ticket->id ) ) );
	}
}
