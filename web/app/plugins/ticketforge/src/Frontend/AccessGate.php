<?php
/**
 * Login gate for the workspace.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Frontend;

use Ticketforge\Contracts\Hookable;
use Ticketforge\PostType\LabelTaxonomy;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Security\Capabilities;

/**
 * Tickets are internal: only people with `tf_view_tickets` may see them.
 *
 * The post type has to be "public" for the theme to show tickets at all, which also
 * switches on several ways WordPress publishes content. Each one is closed here:
 *
 *   ticket pages, lists, project boards, feeds → login redirect / 403   (template_redirect)
 *   XML sitemaps                               → tickets and projects left out
 *   oEmbed (pasting a ticket link elsewhere)   → no preview card
 *   search engines                             → noindex on every workspace page
 *
 * (Site search, wp/v2 and comment widgets are handled where those features are configured.)
 */
final class AccessGate implements Hookable {

	public const ALLOW     = 'allow';
	public const LOGIN     = 'login';
	public const FORBIDDEN = 'forbidden';

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'template_redirect', [ $this, 'enforce' ], 1 );
		add_filter( 'wp_sitemaps_post_types', [ $this, 'sitemap_post_types' ] );
		add_filter( 'wp_sitemaps_taxonomies', [ $this, 'sitemap_taxonomies' ] );
		add_filter( 'oembed_request_post_id', [ $this, 'oembed' ] );
		add_filter( 'wp_robots', [ $this, 'robots' ] );
	}

	/**
	 * Is the current request for workspace content?
	 */
	public function is_workspace_request(): bool {
		return '' !== (string) get_query_var( Router::QUERY_VAR )
			|| is_singular( TicketPostType::POST_TYPE )
			|| is_post_type_archive( TicketPostType::POST_TYPE )
			|| is_tax( [ ProjectTaxonomy::TAXONOMY, LabelTaxonomy::TAXONOMY ] );
	}

	/**
	 * What should happen to this request? Separate from enforce() so it can be tested
	 * without redirects and exit().
	 */
	public function decide(): string {
		if ( ! $this->is_workspace_request() || current_user_can( Capabilities::VIEW ) ) {
			return self::ALLOW;
		}
		return is_user_logged_in() ? self::FORBIDDEN : self::LOGIN;
	}

	/**
	 * Apply the decision.
	 */
	public function enforce(): void {
		switch ( $this->decide() ) {
			case self::LOGIN:
				// Sends the visitor to wp-login.php and back here afterwards.
				auth_redirect();
				// auth_redirect() exits itself; this line documents that it never returns.
				exit;
			case self::FORBIDDEN:
				wp_die(
					esc_html__( 'Your account does not have access to the Ticketforge workspace. Ask a project manager to give you a Ticketforge role.', 'ticketforge' ),
					esc_html__( 'No access', 'ticketforge' ),
					[ 'response' => 403 ]
				);
		}
	}

	/**
	 * Keep tickets out of wp-sitemap.xml.
	 *
	 * @param array<string, \WP_Post_Type> $post_types Post types.
	 * @return array<string, \WP_Post_Type>
	 */
	public function sitemap_post_types( array $post_types ): array {
		unset( $post_types[ TicketPostType::POST_TYPE ] );
		return $post_types;
	}

	/**
	 * Keep projects and labels out of wp-sitemap.xml.
	 *
	 * @param array<string, \WP_Taxonomy> $taxonomies Taxonomies.
	 * @return array<string, \WP_Taxonomy>
	 */
	public function sitemap_taxonomies( array $taxonomies ): array {
		unset( $taxonomies[ ProjectTaxonomy::TAXONOMY ], $taxonomies[ LabelTaxonomy::TAXONOMY ] );
		return $taxonomies;
	}

	/**
	 * No oEmbed preview of a ticket for people who can't see it.
	 *
	 * @param int $post_id Post being embedded.
	 */
	public function oembed( int $post_id ): int {
		return TicketPostType::POST_TYPE === get_post_type( $post_id ) && ! current_user_can( Capabilities::VIEW ) ? 0 : $post_id;
	}

	/**
	 * Ask search engines not to index workspace pages, should one ever be reachable.
	 *
	 * @param array<string, bool|string> $robots Robots directives.
	 * @return array<string, bool|string>
	 */
	public function robots( array $robots ): array {
		if ( $this->is_workspace_request() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}
}
