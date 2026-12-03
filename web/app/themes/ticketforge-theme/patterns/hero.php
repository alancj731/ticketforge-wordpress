<?php
/**
 * Title: Landing hero
 * Slug: ticketforge-theme/hero
 * Categories: ticketforge
 * Inserter: no
 *
 * @package Ticketforge\Theme
 */

?>
<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"backgroundColor":"surface","layout":{"type":"constrained","contentSize":"880px"}} -->
<div class="wp-block-group alignfull has-surface-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
	<!-- wp:paragraph {"align":"center","className":"tf-eyebrow","textColor":"primary","fontSize":"small"} -->
	<p class="has-text-align-center tf-eyebrow has-primary-color has-text-color has-small-font-size"><?php esc_html_e( 'Issue tracking for small teams', 'ticketforge-theme' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:heading {"textAlign":"center","level":1} -->
	<h1 class="wp-block-heading has-text-align-center"><?php esc_html_e( 'Plan, track and ship your work.', 'ticketforge-theme' ); ?></h1>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"align":"center","textColor":"muted","fontSize":"large"} -->
	<p class="has-text-align-center has-muted-color has-text-color has-large-font-size"><?php esc_html_e( 'Projects, Kanban boards, enforced workflows, notifications and a REST API, all running on the WordPress you already know.', 'ticketforge-theme' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->
	<div class="wp-block-buttons">
		<!-- wp:button -->
		<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( home_url( '/tickets/' ) ); ?>"><?php esc_html_e( 'Open the workspace', 'ticketforge-theme' ); ?></a></div>
		<!-- /wp:button -->

		<!-- wp:button {"className":"is-style-outline"} -->
		<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( wp_login_url( home_url( '/tickets/' ) ) ); ?>"><?php esc_html_e( 'Log in', 'ticketforge-theme' ); ?></a></div>
		<!-- /wp:button -->
	</div>
	<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
