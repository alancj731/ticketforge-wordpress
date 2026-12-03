<?php
/**
 * Plugin settings.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Settings;

/**
 * Typed access to the `ticketforge_settings` option.
 *
 * Settings are stored as one array option (one row, one query, autoloaded) and read through
 * this class, so the rest of the code never deals with raw, possibly-missing array keys.
 */
final readonly class Settings {

	public const OPTION = 'ticketforge_settings';

	public const DEFAULTS = [
		'notifications_enabled'   => true,
		'digest_enabled'          => true,
		'webhook_url'             => '',
		'webhook_secret'          => '',
		'activity_retention_days' => 365,
	];

	/**
	 * Create from values.
	 *
	 * @param bool   $notifications_enabled   Send emails on ticket changes.
	 * @param bool   $digest_enabled          Send the daily due/overdue digest.
	 * @param string $webhook_url             Endpoint for outgoing webhooks ('' = off).
	 * @param string $webhook_secret          Shared secret for HMAC signatures.
	 * @param int    $activity_retention_days Delete activity older than this.
	 */
	public function __construct(
		public bool $notifications_enabled = true,
		public bool $digest_enabled = true,
		public string $webhook_url = '',
		public string $webhook_secret = '',
		public int $activity_retention_days = 365,
	) {
	}

	/**
	 * Read the current settings from the database.
	 */
	public static function load(): self {
		$stored = get_option( self::OPTION, [] );
		return self::from_array( is_array( $stored ) ? $stored : [] );
	}

	/**
	 * Build from a (possibly incomplete) array.
	 *
	 * @param array<string, mixed> $values Stored values.
	 */
	public static function from_array( array $values ): self {
		$values += self::DEFAULTS;
		return new self(
			notifications_enabled: (bool) $values['notifications_enabled'],
			digest_enabled: (bool) $values['digest_enabled'],
			webhook_url: is_string( $values['webhook_url'] ) ? $values['webhook_url'] : '',
			webhook_secret: is_string( $values['webhook_secret'] ) ? $values['webhook_secret'] : '',
			activity_retention_days: is_numeric( $values['activity_retention_days'] ) ? max( 7, (int) $values['activity_retention_days'] ) : 365,
		);
	}

	/**
	 * Whether outgoing webhooks are configured.
	 */
	public function webhooks_enabled(): bool {
		return '' !== $this->webhook_url && '' !== $this->webhook_secret;
	}

	/**
	 * Plain array, for storage.
	 *
	 * @return array<string, bool|string|int>
	 */
	public function to_array(): array {
		return [
			'notifications_enabled'   => $this->notifications_enabled,
			'digest_enabled'          => $this->digest_enabled,
			'webhook_url'             => $this->webhook_url,
			'webhook_secret'          => $this->webhook_secret,
			'activity_retention_days' => $this->activity_retention_days,
		];
	}
}
