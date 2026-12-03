<?php
/**
 * Pretty ticket URLs.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Frontend;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\TicketKey;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use WP_Post;

/**
 * Makes /tickets/WEB-42/ the address of ticket WEB-42.
 *
 * How a WordPress URL becomes a page:
 *   1. Rewrite rules (regex → query string) turn /tickets/WEB-42/ into ?tf_ticket_key=WEB-42
 *   2. The `request` filter lets us translate that into a query WordPress understands
 *      (post_type=tf_ticket&p=123)
 *   3. WP_Query runs, and the template hierarchy picks single-tf_ticket.html
 *
 * And the reverse: `post_type_link` makes get_permalink() produce the same pretty URL.
 */
final class Router implements Hookable {

	public const QUERY_VAR = 'tf_ticket_key';

	/**
	 * Bump this whenever the rewrite rules change: the next request flushes them once.
	 */
	public const RULES_VERSION = 1;
	private const RULES_OPTION = 'ticketforge_rewrite_version';

	/**
	 * Object-cache group for post ID → key. Keys never change once given out, so the
	 * cache never needs invalidating (a deleted ticket's ID is never reused).
	 */
	private const CACHE_GROUP = 'ticketforge_keys';

	/**
	 * Create the router.
	 *
	 * @param TicketRepository  $tickets  Tickets.
	 * @param ProjectRepository $projects Projects.
	 */
	public function __construct(
		private readonly TicketRepository $tickets,
		private readonly ProjectRepository $projects,
	) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'add_rules' ] );
		add_action( 'init', [ $this, 'maybe_flush' ], 99 );
		add_filter( 'query_vars', [ $this, 'query_vars' ] );
		add_filter( 'request', [ $this, 'resolve' ] );
		add_filter( 'post_type_link', [ $this, 'permalink' ], 10, 2 );
		add_filter( 'the_posts', [ $this, 'preload_keys' ] );
		add_action( 'template_redirect', [ $this, 'canonical_redirect' ] );
		add_action( 'pre_get_posts', [ $this, 'slim_listing_queries' ] );
	}

	/**
	 * On /tickets/ and /projects/web/ our blocks query the tickets themselves, so the
	 * main query WordPress runs for those URLs only needs to establish "this page exists".
	 *
	 * @param \WP_Query $query Query being prepared.
	 */
	public function slim_listing_queries( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! ( $query->is_post_type_archive( TicketPostType::POST_TYPE ) || $query->is_tax( 'tf_project' ) ) ) {
			return;
		}
		$query->set( 'posts_per_page', 1 );
		$query->set( 'no_found_rows', true );
		$query->set( 'update_post_meta_cache', false );
	}

	/**
	 * Register the rewrite rule. 'top' puts it before the post type's own
	 * tickets/{slug}/ rule, which would otherwise match first.
	 */
	public function add_rules(): void {
		add_rewrite_rule(
			'^tickets/([A-Za-z][A-Za-z0-9]{1,9}-[1-9][0-9]{0,8})/?$',
			'index.php?' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);
	}

	/**
	 * Rewrite rules are cached in the database, so new rules do nothing until they are
	 * "flushed". Flushing is slow, so do it once per rules version, never on every request.
	 */
	public function maybe_flush(): void {
		if ( (int) get_option( self::RULES_OPTION ) !== self::RULES_VERSION ) {
			flush_rewrite_rules( false );
			update_option( self::RULES_OPTION, self::RULES_VERSION, true );
		}
	}

	/**
	 * Allow our query variable (WordPress drops unknown ones).
	 *
	 * @param list<string> $vars Public query vars.
	 * @return list<string>
	 */
	public function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Turn ?tf_ticket_key=WEB-42 into a query for that ticket's post.
	 *
	 * The key stays in the query so the AccessGate knows this was a ticket URL even when
	 * the ticket doesn't exist (otherwise logged-out visitors could probe which keys exist
	 * by comparing "login" responses with "404" ones).
	 *
	 * @param array<string, mixed> $query_vars Parsed query.
	 * @return array<string, mixed>
	 */
	public function resolve( array $query_vars ): array {
		if ( ! isset( $query_vars[ self::QUERY_VAR ] ) ) {
			return $query_vars;
		}

		$raw     = (string) $query_vars[ self::QUERY_VAR ];
		$post_id = $this->post_id_for( $raw );

		if ( null === $post_id ) {
			return [
				self::QUERY_VAR => $raw,
				'error'         => '404',
			];
		}

		return [
			self::QUERY_VAR => $raw,
			'post_type'     => TicketPostType::POST_TYPE,
			'p'             => $post_id,
		];
	}

	/**
	 * Pretty permalink for tickets.
	 *
	 * @param string  $url  Default URL.
	 * @param WP_Post $post Post.
	 */
	public function permalink( string $url, WP_Post $post ): string {
		if ( TicketPostType::POST_TYPE !== $post->post_type || '' === (string) get_option( 'permalink_structure' ) ) {
			return $url;
		}
		$key = $this->key_for( $post->ID );
		return null === $key ? $url : home_url( user_trailingslashit( 'tickets/' . $key ) );
	}

	/**
	 * When a list of tickets is loaded, fetch all their keys in one query (instead of one
	 * query per get_permalink() call later).
	 *
	 * @param array<int, WP_Post|int> $posts Posts.
	 * @return array<int, WP_Post|int>
	 */
	public function preload_keys( array $posts ): array {
		$ids = [];
		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && TicketPostType::POST_TYPE === $post->post_type ) {
				$ids[] = $post->ID;
			}
		}
		if ( [] === $ids ) {
			return $posts;
		}

		$cached  = wp_cache_get_multiple( $ids, self::CACHE_GROUP );
		$missing = array_keys( array_filter( $cached, static fn ( $key ): bool => false === $key ) );
		if ( [] !== $missing ) {
			$keys = [];
			foreach ( $this->tickets->find_many( $missing ) as $post_id => $ticket ) {
				$keys[ $post_id ] = (string) $ticket->key;
			}
			wp_cache_set_multiple( $keys, self::CACHE_GROUP );
		}
		return $posts;
	}

	/**
	 * Every other address of a ticket (/tickets/some-slug/, ?p=123, /tickets/web-42/)
	 * redirects permanently to the canonical /tickets/WEB-42/, so each ticket has exactly
	 * one URL: links stay consistent and browser history and analytics aren't split.
	 */
	public function canonical_redirect(): void {
		if ( ! is_singular( TicketPostType::POST_TYPE ) || is_preview() || '' === (string) get_option( 'permalink_structure' ) ) {
			return;
		}
		$key = $this->key_for( (int) get_queried_object_id() );
		if ( null === $key || get_query_var( self::QUERY_VAR ) === $key ) {
			return;
		}
		$url = get_permalink();
		if ( false !== $url ) {
			wp_safe_redirect( $url, 301 );
			exit;
		}
	}

	/**
	 * The ticket key of a post, cached.
	 *
	 * @param int $post_id Post ID.
	 */
	public function key_for( int $post_id ): ?string {
		$key = wp_cache_get( $post_id, self::CACHE_GROUP );
		if ( is_string( $key ) && '' !== $key ) {
			return $key;
		}
		$ticket = $this->tickets->find( $post_id );
		if ( null === $ticket ) {
			return null;
		}
		wp_cache_set( $post_id, (string) $ticket->key, self::CACHE_GROUP );
		return (string) $ticket->key;
	}

	/**
	 * Post ID for a key string, or null.
	 *
	 * @param string $raw Key from the URL.
	 */
	private function post_id_for( string $raw ): ?int {
		$key     = TicketKey::try_parse( $raw );
		$project = null === $key ? null : $this->projects->find_by_key( $key->project_key );
		if ( null === $key || null === $project ) {
			return null;
		}
		return $this->tickets->find_by_number( $project->id, $key->number )?->id;
	}
}
