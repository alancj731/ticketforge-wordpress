<?php
/**
 * Cache invalidation for changes made outside the repository.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cache;

use Ticketforge\Contracts\Hookable;
use Ticketforge\PostType\LabelTaxonomy;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\TicketRepository;

/**
 * Cached ticket lists include data that lives in WordPress core tables (title and
 * description in wp_posts, labels in term tables). Edits there don't go through
 * TicketRepository, so we listen for WordPress's own "something changed" hooks.
 */
final class CacheInvalidation implements Hookable {

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'clean_post_cache', [ $this, 'post_changed' ], 10, 2 );
		add_action( 'set_object_terms', [ $this, 'terms_changed' ], 10, 4 );
		add_action( 'edited_' . LabelTaxonomy::TAXONOMY, [ TicketRepository::class, 'touch' ] );
		add_action( 'delete_' . LabelTaxonomy::TAXONOMY, [ TicketRepository::class, 'touch' ] );
		add_action( 'delete_' . ProjectTaxonomy::TAXONOMY, [ TicketRepository::class, 'touch' ] );
	}

	/**
	 * A post was saved, trashed or deleted.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function post_changed( int $post_id, \WP_Post $post ): void {
		if ( TicketPostType::POST_TYPE === $post->post_type ) {
			TicketRepository::touch();
		}
	}

	/**
	 * Terms were assigned to an object.
	 *
	 * @param int               $object_id Object ID.
	 * @param array<int|string> $terms     Terms.
	 * @param array<int|string> $tt_ids    Term taxonomy IDs.
	 * @param string            $taxonomy  Taxonomy.
	 */
	public function terms_changed( int $object_id, array $terms, array $tt_ids, string $taxonomy ): void {
		if ( in_array( $taxonomy, [ LabelTaxonomy::TAXONOMY, ProjectTaxonomy::TAXONOMY ], true ) ) {
			TicketRepository::touch();
		}
	}
}
