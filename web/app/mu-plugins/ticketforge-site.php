<?php
/**
 * Plugin Name: Ticketforge Site
 * Description: Site-wide behaviour that must never be switched off: outgoing mail, hardening, environment badge.
 * Version:     1.0.0
 * Author:      Ticketforge
 * License:     MIT
 *
 * Must-use plugins load before regular plugins and cannot be deactivated from wp-admin,
 * which makes them the right place for infrastructure concerns.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Site;

use PHPMailer\PHPMailer\PHPMailer;
use WP_Admin_Bar;

use function Env\env;

defined( 'ABSPATH' ) || exit;

/*
 * -----------------------------------------------------------------------------
 * Outgoing mail: send through SMTP when SMTP_HOST is configured.
 * Locally that is Mailpit (http://localhost:8025); in production, a real provider.
 * -----------------------------------------------------------------------------
 */
add_action(
	'phpmailer_init',
	static function ( PHPMailer $mailer ): void {
		$host = env( 'SMTP_HOST' );
		// Without SMTP_HOST, WordPress falls back to PHP's mail().
		if ( empty( $host ) ) {
			return;
		}

		$mailer->isSMTP();
		$mailer->Host = (string) $host; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer API.
		$mailer->Port = (int) ( env( 'SMTP_PORT' ) ?? 587 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$user = env( 'SMTP_USER' );
		if ( ! empty( $user ) ) {
			$mailer->SMTPAuth = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$mailer->Username = (string) $user; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$mailer->Password = (string) env( 'SMTP_PASSWORD' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		// SMTP_SECURE is empty, "tls" or "ssl".
		$secure              = (string) env( 'SMTP_SECURE' );
		$mailer->SMTPSecure  = $secure; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$mailer->SMTPAutoTLS = '' !== $secure; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
);

add_filter(
	'wp_mail_from',
	static function ( string $from ): string {
		$configured = (string) env( 'MAIL_FROM' );
		return '' !== $configured ? $configured : $from;
	}
);

add_filter(
	'wp_mail_from_name',
	static function ( string $name ): string {
		$configured = (string) env( 'MAIL_FROM_NAME' );
		return '' !== $configured ? $configured : $name;
	}
);

/*
 * -----------------------------------------------------------------------------
 * Hardening.
 * -----------------------------------------------------------------------------
 */

// XML-RPC is a legacy API and a common brute-force target. Caddy also blocks the URL.
add_filter( 'xmlrpc_enabled', '__return_false' );

// Application Passwords (REST API logins for scripts) normally require HTTPS. Allow them on
// the plain-HTTP dev stack so you can try the API with curl; production always uses HTTPS.
if ( 'development' === wp_get_environment_type() ) {
	add_filter( 'wp_is_application_passwords_available', '__return_true' );

	// wp_safe_remote_post() refuses private/internal hosts (protection against SSRF: a
	// webhook URL must not be able to reach your database or cloud metadata service).
	// In development only, allow the `webhook-echo` container so you can watch deliveries.
	add_filter(
		'http_request_host_is_external',
		static fn ( bool $external, string $host ): bool => $external || 'webhook-echo' === $host,
		10,
		2
	);
}

// Don't advertise the WordPress version.
remove_action( 'wp_head', 'wp_generator' );
add_filter( 'the_generator', '__return_empty_string' );

// Anonymous visitors must not be able to list user accounts through the REST API.
add_filter(
	'rest_endpoints',
	static function ( array $endpoints ): array {
		if ( ! is_user_logged_in() ) {
			unset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
		}
		return $endpoints;
	}
);

// Block ?author=N user enumeration for anonymous visitors.
add_action(
	'template_redirect',
	static function (): void {
		if ( ! is_user_logged_in() && is_author() ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}
);

/*
 * -----------------------------------------------------------------------------
 * Environment badge: a coloured label in the admin bar, so nobody mistakes
 * staging (or their laptop) for production.
 * -----------------------------------------------------------------------------
 */
add_action(
	'admin_bar_menu',
	static function ( WP_Admin_Bar $bar ): void {
		$environment = wp_get_environment_type();
		if ( 'production' === $environment || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$bar->add_node(
			[
				'id'    => 'ticketforge-env',
				'title' => strtoupper( $environment ),
				'meta'  => [ 'class' => 'ticketforge-env ticketforge-env--' . $environment ],
			]
		);
	},
	1
);

add_action(
	'wp_after_admin_bar_render',
	static function (): void {
		echo '<style>#wpadminbar .ticketforge-env > .ab-item{background:#b45309;color:#fff;font-weight:600}'
			. '#wpadminbar .ticketforge-env--development > .ab-item{background:#047857}</style>';
	}
);
