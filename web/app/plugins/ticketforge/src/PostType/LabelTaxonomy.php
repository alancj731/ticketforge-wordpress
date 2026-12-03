<?php
/**
 * Label taxonomy.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\PostType;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Security\Capabilities;

/**
 * Free-form labels ("frontend", "regression") that work like tags.
 */
final class LabelTaxonomy implements Hookable {

	public const TAXONOMY = 'tf_label';

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
	}

	/**
	 * Register the taxonomy.
	 */
	public function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			TicketPostType::POST_TYPE,
			[
				'labels'            => [
					'name'          => __( 'Labels', 'ticketforge' ),
					'singular_name' => __( 'Label', 'ticketforge' ),
					'add_new_item'  => __( 'Add label', 'ticketforge' ),
					'search_items'  => __( 'Search labels', 'ticketforge' ),
					'popular_items' => __( 'Popular labels', 'ticketforge' ),
				],
				'public'            => false,
				'show_ui'           => true,
				'hierarchical'      => false,
				'show_in_rest'      => false,
				'show_admin_column' => true,
				'rewrite'           => false,
				// Labels are edited in the "Ticket fields" box so every change is logged.
				'meta_box_cb'       => false,
				'capabilities'      => [
					'manage_terms' => Capabilities::TICKET_CAPS['edit'],
					'edit_terms'   => Capabilities::TICKET_CAPS['edit'],
					'delete_terms' => Capabilities::MANAGE_PROJECTS,
					'assign_terms' => Capabilities::TICKET_CAPS['edit'],
				],
			]
		);
	}
}
