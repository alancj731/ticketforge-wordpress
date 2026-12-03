<?php
/**
 * Title: Project list sidebar
 * Slug: ticketforge-theme/project-sidebar
 * Categories: ticketforge
 * Inserter: no
 *
 * @package Ticketforge\Theme
 */

?>
<!-- wp:group {"style":{"spacing":{"padding":{"top":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40","right":"var:preset|spacing|40"}},"border":{"radius":"10px"}},"backgroundColor":"surface","layout":{"type":"default"}} -->
<div class="wp-block-group has-surface-background-color has-background" style="border-radius:10px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
	<!-- wp:heading {"level":2,"fontSize":"large"} -->
	<h2 class="wp-block-heading has-large-font-size"><?php esc_html_e( 'Projects', 'ticketforge-theme' ); ?></h2>
	<!-- /wp:heading -->

	<!-- wp:categories {"taxonomy":"tf_project","showPostCounts":true,"showEmpty":true} /-->
</div>
<!-- /wp:group -->
