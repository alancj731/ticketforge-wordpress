<?php
/**
 * Title: Header
 * Slug: ticketforge-theme/header
 * Categories: header
 * Block Types: core/template-part/header
 * Inserter: no
 *
 * Patterns are PHP so labels can be translated and URLs built with home_url().
 *
 * @package Ticketforge\Theme
 */

?>
<!-- wp:group {"tagName":"header","align":"full","className":"tf-header","style":{"spacing":{"padding":{"top":"var:preset|spacing|30","bottom":"var:preset|spacing|30"}}},"backgroundColor":"contrast","textColor":"base","layout":{"type":"constrained","contentSize":"1280px"}} -->
<header class="wp-block-group alignfull tf-header has-base-color has-contrast-background-color has-text-color has-background" style="padding-top:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30)">
	<!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between"}} -->
	<div class="wp-block-group">
		<!-- wp:site-title {"level":0} /-->

		<!-- wp:navigation {"overlayBackgroundColor":"contrast","overlayTextColor":"base","layout":{"type":"flex","justifyContent":"right"},"style":{"spacing":{"blockGap":"var:preset|spacing|40"}}} -->
			<!-- wp:navigation-link {"label":"<?php echo esc_attr__( 'Tickets', 'ticketforge-theme' ); ?>","url":"<?php echo esc_url( home_url( '/tickets/' ) ); ?>","kind":"custom","isTopLevelLink":true} /-->
			<!-- wp:loginout /-->
		<!-- /wp:navigation -->
	</div>
	<!-- /wp:group -->
</header>
<!-- /wp:group -->
