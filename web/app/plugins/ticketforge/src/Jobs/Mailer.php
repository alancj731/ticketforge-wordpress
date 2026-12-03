<?php
/**
 * HTML email.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use const Ticketforge\PLUGIN_FILE;

/**
 * Sends Ticketforge emails through wp_mail(), wrapped in templates/emails/layout.php.
 *
 * The wp_mail() function is pluggable (SMTP via our mu-plugin, Mailpit in development, a provider
 * plugin in production), so we never talk to a mail server directly.
 */
final class Mailer {

	/**
	 * Send an email.
	 *
	 * @param string       $to           Recipient address.
	 * @param string       $subject      Subject line.
	 * @param string       $heading      Heading inside the email.
	 * @param list<string> $paragraphs   Body paragraphs (HTML, already escaped).
	 * @param string       $button_url   Call-to-action link ('' for none).
	 * @param string       $button_label Call-to-action text.
	 */
	public function send( string $to, string $subject, string $heading, array $paragraphs, string $button_url = '', string $button_label = '' ): bool {
		$html = $this->render(
			[
				'subject'      => $subject,
				'heading'      => $heading,
				'paragraphs'   => $paragraphs,
				'button_url'   => $button_url,
				'button_label' => $button_label,
			]
		);
		return wp_mail( $to, $subject, $html, [ 'Content-Type: text/html; charset=UTF-8' ] );
	}

	/**
	 * Render the layout template. The load_template() function includes the file inside a
	 * function and hands it the array as $args, the same way get_template_part() does.
	 *
	 * @param array<string, mixed> $args Template variables.
	 */
	private function render( array $args ): string {
		ob_start();
		load_template( plugin_dir_path( PLUGIN_FILE ) . 'templates/emails/layout.php', false, $args );
		return (string) ob_get_clean();
	}
}
