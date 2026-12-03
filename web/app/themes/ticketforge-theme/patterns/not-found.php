<?php
/**
 * Title: Not found
 * Slug: ticketforge-theme/not-found
 * Categories: ticketforge
 * Inserter: no
 *
 * @package Ticketforge\Theme
 */

?>
<!-- wp:heading {"level":1} -->
<h1 class="wp-block-heading"><?php esc_html_e( 'Page not found', 'ticketforge-theme' ); ?></h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"textColor":"muted"} -->
<p class="has-muted-color has-text-color"><?php esc_html_e( 'The page or ticket you were looking for does not exist, or it was deleted.', 'ticketforge-theme' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p><a href="<?php echo esc_url( home_url( '/tickets/' ) ); ?>"><?php esc_html_e( '← Back to all tickets', 'ticketforge-theme' ); ?></a></p>
<!-- /wp:paragraph -->
