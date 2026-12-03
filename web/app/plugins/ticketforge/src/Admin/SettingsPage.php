<?php
/**
 * Settings page.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Security\Capabilities;
use Ticketforge\Settings\Settings;

/**
 * Tickets → Settings, built with the WordPress Settings API.
 *
 * The Settings API handles the form submission, nonce and redirect for us (the form posts
 * to options.php). We provide: which option to store, how to sanitise it, and the fields.
 */
final class SettingsPage implements Hookable {

	private const PAGE  = 'ticketforge-settings';
	private const GROUP = 'ticketforge';

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_init', [ $this, 'register' ] );
		// options.php requires `manage_options` by default; let project managers save too.
		add_filter( 'option_page_capability_' . self::GROUP, static fn (): string => Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Add the submenu page.
	 */
	public function menu(): void {
		add_submenu_page(
			'edit.php?post_type=' . TicketPostType::POST_TYPE,
			__( 'Ticketforge settings', 'ticketforge' ),
			__( 'Settings', 'ticketforge' ),
			Capabilities::MANAGE_SETTINGS,
			self::PAGE,
			[ $this, 'render' ]
		);
	}

	/**
	 * Register the option, sections and fields.
	 */
	public function register(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize' ],
				'default'           => Settings::DEFAULTS,
			]
		);

		add_settings_section( 'tf_notifications', __( 'Notifications', 'ticketforge' ), '__return_false', self::PAGE );
		add_settings_field(
			'notifications_enabled',
			__( 'Email notifications', 'ticketforge' ),
			[ $this, 'checkbox' ],
			self::PAGE,
			'tf_notifications',
			[
				'key'   => 'notifications_enabled',
				'label' => __( 'Email assignees and watchers when a ticket changes', 'ticketforge' ),
			]
		);
		add_settings_field(
			'digest_enabled',
			__( 'Daily digest', 'ticketforge' ),
			[ $this, 'checkbox' ],
			self::PAGE,
			'tf_notifications',
			[
				'key'   => 'digest_enabled',
				'label' => __( 'Email each assignee their overdue and due-soon tickets every morning', 'ticketforge' ),
			]
		);

		add_settings_section( 'tf_webhooks', __( 'Outgoing webhook', 'ticketforge' ), [ $this, 'webhook_intro' ], self::PAGE );
		add_settings_field(
			'webhook_url',
			__( 'Endpoint URL', 'ticketforge' ),
			[ $this, 'text' ],
			self::PAGE,
			'tf_webhooks',
			[
				'key'         => 'webhook_url',
				'type'        => 'url',
				'placeholder' => 'https://hooks.example.com/ticketforge',
			]
		);
		add_settings_field(
			'webhook_secret',
			__( 'Signing secret', 'ticketforge' ),
			[ $this, 'text' ],
			self::PAGE,
			'tf_webhooks',
			[
				'key'         => 'webhook_secret',
				'type'        => 'text',
				'placeholder' => __( 'Generated automatically', 'ticketforge' ),
			]
		);

		add_settings_section( 'tf_housekeeping', __( 'Housekeeping', 'ticketforge' ), '__return_false', self::PAGE );
		add_settings_field(
			'activity_retention_days',
			__( 'Keep activity for (days)', 'ticketforge' ),
			[ $this, 'text' ],
			self::PAGE,
			'tf_housekeeping',
			[
				'key'  => 'activity_retention_days',
				'type' => 'number',
			]
		);
	}

	/**
	 * Clean the submitted values. Whatever this returns is what gets stored.
	 *
	 * @param mixed $input Raw submitted array.
	 * @return array<string, bool|string|int>
	 */
	public function sanitize( mixed $input ): array {
		$input   = is_array( $input ) ? $input : [];
		$current = Settings::load();

		$url = isset( $input['webhook_url'] ) ? esc_url_raw( trim( (string) $input['webhook_url'] ), [ 'https', 'http' ] ) : '';
		if ( '' !== $url && 'production' === wp_get_environment_type() && ! str_starts_with( $url, 'https://' ) ) {
			add_settings_error( Settings::OPTION, 'tf_webhook_https', __( 'Webhook URLs must use HTTPS in production.', 'ticketforge' ) );
			$url = $current->webhook_url;
		}

		$secret = isset( $input['webhook_secret'] ) ? sanitize_text_field( (string) $input['webhook_secret'] ) : '';
		if ( '' !== $url && '' === $secret ) {
			$secret = wp_generate_password( 40, false );
		}

		$days = isset( $input['activity_retention_days'] ) ? absint( $input['activity_retention_days'] ) : 365;

		return Settings::from_array(
			[
				'notifications_enabled'   => ! empty( $input['notifications_enabled'] ),
				'digest_enabled'          => ! empty( $input['digest_enabled'] ),
				'webhook_url'             => $url,
				'webhook_secret'          => $secret,
				'activity_retention_days' => min( 3650, max( 7, $days ) ),
			]
		)->to_array();
	}

	/**
	 * Print the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<form action="options.php" method="post">
				<?php
				settings_fields( self::GROUP );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Explain webhooks.
	 */
	public function webhook_intro(): void {
		echo '<p>' . esc_html__( 'Ticketforge POSTs a JSON event to this URL whenever a ticket is created, updated, moved or commented on. Verify each request by computing the HMAC-SHA256 of the X-Ticketforge-Timestamp header, a dot and the raw body, keyed with the secret below, and comparing it with the X-Ticketforge-Signature header (\"sha256=\" + hex). Reject timestamps older than five minutes.', 'ticketforge' ) . '</p>';
	}

	/**
	 * Checkbox field.
	 *
	 * @param array{key: string, label: string} $args Field arguments.
	 */
	public function checkbox( array $args ): void {
		$values = Settings::load()->to_array();
		printf(
			'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>',
			esc_attr( Settings::OPTION ),
			esc_attr( $args['key'] ),
			checked( (bool) $values[ $args['key'] ], true, false ),
			esc_html( $args['label'] )
		);
	}

	/**
	 * Text-like field.
	 *
	 * @param array{key: string, type: string, placeholder?: string} $args Field arguments.
	 */
	public function text( array $args ): void {
		$values = Settings::load()->to_array();
		printf(
			'<input type="%1$s" class="regular-text" name="%2$s[%3$s]" value="%4$s" placeholder="%5$s">',
			esc_attr( $args['type'] ),
			esc_attr( Settings::OPTION ),
			esc_attr( $args['key'] ),
			esc_attr( (string) $values[ $args['key'] ] ),
			esc_attr( $args['placeholder'] ?? '' )
		);
	}
}
