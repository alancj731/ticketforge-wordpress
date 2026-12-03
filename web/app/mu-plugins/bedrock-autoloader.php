<?php
/**
 * Plugin Name:  Bedrock Autoloader
 * Plugin URI:   https://github.com/roots/bedrock-autoloader
 * Description:  Loads must-use plugins that live in their own sub-directories
 *               (WordPress only loads single PHP files from mu-plugins by default).
 * Version:      1.1.0
 * Author:       Roots
 * License:      MIT
 *
 * @package Ticketforge
 */

if ( is_blog_installed() && class_exists( \Roots\Bedrock\Autoloader::class ) ) {
	new \Roots\Bedrock\Autoloader();
}
