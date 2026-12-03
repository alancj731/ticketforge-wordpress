<?php
/**
 * Roles and capabilities integration tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Security\Capabilities;
use Ticketforge\Security\RateLimiter;
use Ticketforge\Security\Roles;

final class CapabilitiesTest extends TestCase {

	public function test_roles_exist_with_expected_capabilities(): void {
		foreach ( [ Roles::MANAGER, Roles::DEVELOPER, Roles::REPORTER ] as $role ) {
			$this->assertNotNull( get_role( $role ), "Role {$role} is missing" );
		}

		$this->assertTrue( get_role( Roles::MANAGER )->has_cap( Capabilities::MANAGE_PROJECTS ) );
		$this->assertFalse( get_role( Roles::DEVELOPER )->has_cap( Capabilities::MANAGE_PROJECTS ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE_SETTINGS ) );
	}

	public function test_reporters_edit_only_their_own_tickets(): void {
		$project  = $this->make_project();
		$reporter = $this->make_user( Roles::REPORTER );
		$own      = $this->make_ticket( $project, [], $reporter );
		$other    = $this->make_ticket( $project );

		wp_set_current_user( $reporter );

		$this->assertTrue( current_user_can( 'create_tf_tickets' ) );
		$this->assertTrue( current_user_can( 'edit_post', $own->id ) );
		$this->assertFalse( current_user_can( 'edit_post', $other->id ) );
		$this->assertFalse( current_user_can( 'delete_post', $own->id ) );
	}

	public function test_reporters_cannot_write_blog_posts(): void {
		wp_set_current_user( $this->make_user( Roles::REPORTER ) );

		$this->assertFalse( current_user_can( 'edit_posts' ) );
	}

	public function test_transition_rules(): void {
		$project   = $this->make_project();
		$developer = $this->make_user( Roles::DEVELOPER );
		$reporter  = $this->make_user( Roles::REPORTER );
		$assigned  = $this->make_ticket( $project, [ 'assignee_id' => $reporter ] );
		$other     = $this->make_ticket( $project );

		$this->assertTrue( user_can( $developer, Capabilities::TRANSITION, $other->id ), 'Developers move any ticket.' );
		$this->assertFalse( user_can( $reporter, Capabilities::TRANSITION, $other->id ), 'Reporters cannot move tickets...' );
		$this->assertTrue( user_can( $reporter, Capabilities::TRANSITION, $assigned->id ), '...unless they are the assignee.' );
	}

	public function test_meta_caps_deny_non_tickets(): void {
		$post_id = self::factory()->post->create();

		$this->assertFalse( user_can( $this->make_user(), Capabilities::TRANSITION, $post_id ) );
		$this->assertFalse( user_can( $this->make_user(), Capabilities::COMMENT, 0 ) );
	}

	public function test_subscribers_cannot_see_the_workspace(): void {
		$this->assertFalse( user_can( $this->make_user( 'subscriber' ), Capabilities::VIEW ) );
	}

	public function test_project_management_is_limited_to_managers(): void {
		$taxonomy = get_taxonomy( 'tf_project' );
		$this->assertNotFalse( $taxonomy );
		$this->assertSame( Capabilities::MANAGE_PROJECTS, $taxonomy->cap->manage_terms );

		$this->assertTrue( user_can( $this->make_user( Roles::MANAGER ), $taxonomy->cap->edit_terms ) );
		$this->assertFalse( user_can( $this->make_user( Roles::DEVELOPER ), $taxonomy->cap->edit_terms ) );
	}

	public function test_rate_limiter_blocks_after_the_limit(): void {
		$limiter = new RateLimiter();

		$this->assertTrue( $limiter->attempt( 'test', 'user:1', 2, 60 ) );
		$this->assertTrue( $limiter->attempt( 'test', 'user:1', 2, 60 ) );
		$this->assertFalse( $limiter->attempt( 'test', 'user:1', 2, 60 ) );
		$this->assertTrue( $limiter->attempt( 'test', 'user:2', 2, 60 ), 'Limits are per subject.' );
	}
}
