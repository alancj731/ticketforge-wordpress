<?php
/**
 * Project taxonomy.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\PostType;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\ProjectKey;
use Ticketforge\Security\Capabilities;

/**
 * Projects are terms of the `tf_project` taxonomy. Each ticket belongs to exactly one.
 *
 * Term meta stores the project key ("WEB") and the project lead's user ID.
 */
final class ProjectTaxonomy implements Hookable {

	public const TAXONOMY  = 'tf_project';
	public const META_KEY  = 'tf_key';
	public const META_LEAD = 'tf_lead';

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
	}

	/**
	 * Register the taxonomy and its term meta.
	 */
	public function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			TicketPostType::POST_TYPE,
			[
				'labels'            => [
					'name'          => __( 'Projects', 'ticketforge' ),
					'singular_name' => __( 'Project', 'ticketforge' ),
					'add_new_item'  => __( 'Add project', 'ticketforge' ),
					'edit_item'     => __( 'Edit project', 'ticketforge' ),
					'search_items'  => __( 'Search projects', 'ticketforge' ),
					'not_found'     => __( 'No projects found.', 'ticketforge' ),
				],
				'public'            => true,
				'hierarchical'      => false,
				'show_in_rest'      => false,
				'show_admin_column' => true,
				// The project is chosen in our own ticket fields box, not the default term box.
				'meta_box_cb'       => false,
				'capabilities'      => [
					'manage_terms' => Capabilities::MANAGE_PROJECTS,
					'edit_terms'   => Capabilities::MANAGE_PROJECTS,
					'delete_terms' => Capabilities::MANAGE_PROJECTS,
					'assign_terms' => Capabilities::TICKET_CAPS['edit'],
				],
				'rewrite'           => [
					'slug'       => 'projects',
					'with_front' => false,
				],
			]
		);

		register_term_meta(
			self::TAXONOMY,
			self::META_KEY,
			[
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => static fn ( mixed $value ): string => strtoupper( trim( (string) $value ) ),
				'auth_callback'     => static fn (): bool => current_user_can( Capabilities::MANAGE_PROJECTS ),
				'description'       => __( 'Short uppercase project key used in ticket keys, e.g. WEB.', 'ticketforge' ),
			]
		);

		register_term_meta(
			self::TAXONOMY,
			self::META_LEAD,
			[
				'type'              => 'integer',
				'single'            => true,
				'sanitize_callback' => 'absint',
				'auth_callback'     => static fn (): bool => current_user_can( Capabilities::MANAGE_PROJECTS ),
			]
		);
	}

	/**
	 * Whether a key is valid and not used by another project.
	 *
	 * @param string $key        Candidate key.
	 * @param int    $exclude_id Project to ignore (when editing it).
	 */
	public static function key_is_available( string $key, int $exclude_id = 0 ): bool {
		if ( ! ProjectKey::is_valid( $key ) ) {
			return false;
		}
		$existing = get_terms(
			[
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
				'exclude'    => $exclude_id > 0 ? [ $exclude_id ] : [],
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small table, admin-only.
					[
						'key'   => self::META_KEY,
						'value' => $key,
					],
				],
			]
		);
		return is_array( $existing ) && [] === $existing;
	}
}
