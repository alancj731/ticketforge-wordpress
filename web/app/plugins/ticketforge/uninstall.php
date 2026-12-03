<?php
/**
 * Runs when the plugin is deleted from wp-admin (or `wp plugin uninstall ticketforge`).
 *
 * Deactivating keeps everything; uninstalling removes Ticketforge's data for good.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

// Only WordPress may run this file, and only during an uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/ticketforge.php';

$ticketforge = \Ticketforge\Plugin::instance();

// The plugin is inactive during uninstall, so register its content types to be able to query them.
( new \Ticketforge\PostType\TicketPostType() )->register();
( new \Ticketforge\PostType\ProjectTaxonomy() )->register();
( new \Ticketforge\PostType\LabelTaxonomy() )->register();

// 1. Ticket posts (and, through them, comments and term relationships).
$ticketforge_ids = get_posts(
	[
		'post_type'      => 'tf_ticket',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	]
);
foreach ( $ticketforge_ids as $ticketforge_id ) {
	wp_delete_post( (int) $ticketforge_id, true );
}

// 2. Projects and labels.
foreach ( [ 'tf_project', 'tf_label' ] as $ticketforge_taxonomy ) {
	$ticketforge_terms = get_terms(
		[
			'taxonomy'   => $ticketforge_taxonomy,
			'hide_empty' => false,
			'fields'     => 'ids',
		]
	);
	foreach ( is_array( $ticketforge_terms ) ? $ticketforge_terms : [] as $ticketforge_term ) {
		wp_delete_term( (int) $ticketforge_term, $ticketforge_taxonomy );
	}
}

// 3. Roles and capabilities.
( new \Ticketforge\Security\Roles() )->remove();

// 4. Custom tables and options.
$ticketforge->migrator()->drop_all();
