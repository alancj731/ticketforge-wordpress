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

/*
 * -----------------------------------------------------------------------------
 * Public demo accounts (opt-in). Set DEMO_LOGINS in .env to shared logins, e.g.
 *   DEMO_LOGINS="developer:tryme,reporter:tryme"
 * and the site then:
 *   - shows those logins to logged-out visitors (banner on the front end, message on the login page);
 *   - locks those accounts: no profile page, no changes to their own user record (password, email,
 *     name…), no password resets or application passwords. Administrators can still edit them.
 * Unset (the default), nothing here does anything.
 * -----------------------------------------------------------------------------
 */

/**
 * Demo logins from DEMO_LOGINS, as login => password.
 *
 * @return array<string, string>
 */
function demo_logins(): array {
	static $logins = null;
	if ( null !== $logins ) {
		return $logins;
	}
	$logins = [];
	foreach ( explode( ',', (string) env( 'DEMO_LOGINS' ) ) as $item ) {
		$parts    = array_map( 'trim', explode( ':', $item, 2 ) );
		$login    = $parts[0];
		$password = $parts[1] ?? '';
		if ( '' !== $login && '' !== $password ) {
			$logins[ $login ] = $password;
		}
	}
	return $logins;
}

/**
 * Is this (or the current) user one of the shared demo accounts?
 *
 * @param \WP_User|null $user User, or null for the current user.
 */
function is_demo_user( ?\WP_User $user = null ): bool {
	$user ??= wp_get_current_user();
	return $user->exists() && array_key_exists( $user->user_login, demo_logins() );
}

/**
 * The "Try the demo" sentence with the logins, already escaped.
 */
function demo_notice_html(): string {
	$pairs = [];
	foreach ( demo_logins() as $login => $password ) {
		$pairs[] = '<code>' . esc_html( $login ) . '</code> / <code>' . esc_html( $password ) . '</code>';
	}
	if ( [] === $pairs ) {
		return '';
	}
	return sprintf(
		/* translators: %s: demo logins, e.g. "developer / tryme or reporter / tryme". */
		esc_html__( 'Try the demo: log in as %s. Demo data is reset every night.', 'ticketforge' ),
		implode( ' ' . esc_html__( 'or', 'ticketforge' ) . ' ', $pairs )
	);
}

// Banner at the top of every front-end page, for logged-out visitors.
add_action(
	'wp_body_open',
	static function (): void {
		$notice = demo_notice_html();
		if ( '' === $notice || is_user_logged_in() ) {
			return;
		}
		printf(
			'<style>.ticketforge-demo{margin:0;padding:.6rem 1rem;text-align:center;font-size:.95rem;'
			. 'background:var(--wp--preset--color--primary-soft,#e8ecfc);color:var(--wp--preset--color--contrast,#161a21);'
			. 'border-bottom:1px solid var(--wp--preset--color--line,#e2e5ea)}'
			. '.ticketforge-demo code{background:#fff;padding:.05em .35em;border-radius:3px}</style>'
			. '<p class="ticketforge-demo" role="note">%1$s <a href="%2$s">%3$s</a></p>',
			$notice, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in demo_notice_html().
			esc_url( wp_login_url() ),
			esc_html__( 'Log in', 'ticketforge' )
		);
	}
);

// The same logins above the login form.
add_filter(
	'login_message',
	static function ( string $message ): string {
		$notice = demo_notice_html();
		return '' === $notice ? $message : $message . '<p class="message">' . $notice . '</p>';
	}
);

// Demo accounts: no "Lost your password?" resets and no application passwords.
add_filter(
	'allow_password_reset',
	static function ( $allow, int $user_id ) {
		$user = get_userdata( $user_id );
		return $user instanceof \WP_User && is_demo_user( $user ) ? false : $allow;
	},
	10,
	2
);
add_filter(
	'wp_is_application_passwords_available_for_user',
	static fn ( bool $available, \WP_User $user ): bool => $available && ! is_demo_user( $user ),
	10,
	2
);

// Demo accounts: no profile page. Opening it sends them back to the site.
add_action(
	'admin_init',
	static function (): void {
		global $pagenow;
		$own_user_edit = 'user-edit.php' === $pagenow
			&& get_current_user_id() === absint( wp_unslash( $_GET['user_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check.
		if ( is_demo_user() && ( 'profile.php' === $pagenow || $own_user_edit ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
	}
);

// ...and no links to it, in the admin menu or the toolbar.
add_action(
	'admin_menu',
	static function (): void {
		if ( is_demo_user() ) {
			remove_menu_page( 'profile.php' );
		}
	},
	999
);
add_action(
	'admin_bar_menu',
	static function ( WP_Admin_Bar $bar ): void {
		if ( ! is_demo_user() ) {
			return;
		}
		$bar->remove_node( 'edit-profile' );
		$bar->remove_node( 'user-info' );
		// Keep the name in the toolbar, without the link to the profile.
		$account = $bar->get_node( 'my-account' );
		if ( null !== $account ) {
			$bar->add_node(
				[
					'id'   => 'my-account',
					'href' => '',
				]
			);
		}
	},
	999
);

/**
 * Is a demo account trying to change its own user record?
 *
 * @param int $user_id User being changed.
 */
function is_demo_self_edit( int $user_id ): bool {
	$user = get_userdata( $user_id );
	return $user instanceof \WP_User && get_current_user_id() === $user_id && is_demo_user( $user );
}

// Demo accounts can't change anything about themselves: refused even if the profile form is posted directly...
add_action(
	'user_profile_update_errors',
	static function ( \WP_Error $errors, bool $update, \stdClass $user ): void {
		if ( $update && is_demo_self_edit( (int) $user->ID ) ) {
			$errors->add( 'ticketforge_demo_locked', esc_html__( 'Demo accounts can\'t change their profile.', 'ticketforge' ) );
		}
	},
	10,
	3
);

// ...or sent through the REST API (/wp/v2/users/me and the rest of /wp/v2/users), refused before WordPress
// runs the update. (An error from rest_pre_insert_user is not enough: WordPress ignores it.)
add_filter(
	'rest_request_before_callbacks',
	static function ( $response, $handler, \WP_REST_Request $request ) {
		unset( $handler );
		if ( is_demo_user() && 'GET' !== $request->get_method() && str_starts_with( $request->get_route(), '/wp/v2/users' ) ) {
			return new \WP_Error( 'ticketforge_demo_locked', __( 'Demo accounts can\'t change their profile.', 'ticketforge' ), [ 'status' => 403 ] );
		}
		return $response;
	},
	10,
	3
);
