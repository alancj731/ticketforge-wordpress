<?php
/**
 * Front controller: every front-end request that is not a real file ends up here.
 *
 * WordPress core lives in /web/wp (installed by Composer), so we point at it explicitly.
 *
 * @package Ticketforge
 */

define( 'WP_USE_THEMES', true );
require __DIR__ . '/wp/wp-blog-header.php';
