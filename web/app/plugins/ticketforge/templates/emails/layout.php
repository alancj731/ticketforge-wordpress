<?php
/**
 * Email layout. Inline styles and tables: many email clients ignore <style> blocks and
 * modern CSS layout, so emails are built like it's 2005, on purpose.
 *
 * @package Ticketforge
 *
 * @var array{subject: string, heading: string, paragraphs: list<string>, button_url: string, button_label: string} $args Passed by load_template().
 */

?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width">
	<title><?php echo esc_html( $args['subject'] ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f5f6f8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#161a21;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f6f8;padding:24px 0;">
		<tr>
			<td align="center">
				<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border:1px solid #e2e5ea;border-radius:10px;">
					<tr>
						<td style="padding:16px 24px;background:#161a21;border-radius:10px 10px 0 0;color:#ffffff;font-weight:800;font-size:18px;">
							<?php echo esc_html( get_bloginfo( 'name' ) ); ?>
						</td>
					</tr>
					<tr>
						<td style="padding:24px;">
							<h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;"><?php echo esc_html( $args['heading'] ); ?></h1>
							<?php foreach ( $args['paragraphs'] as $paragraph ) : ?>
								<p style="margin:0 0 12px;font-size:15px;line-height:1.5;"><?php echo wp_kses_post( $paragraph ); ?></p>
							<?php endforeach; ?>
							<?php if ( '' !== $args['button_url'] ) : ?>
								<p style="margin:20px 0 0;">
									<a href="<?php echo esc_url( $args['button_url'] ); ?>" style="display:inline-block;padding:10px 18px;background:#3451d1;color:#ffffff;border-radius:6px;font-weight:600;text-decoration:none;"><?php echo esc_html( $args['button_label'] ); ?></a>
								</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<p style="margin:16px 0 0;font-size:12px;color:#5c6573;">
					<?php esc_html_e( 'You get this email because of your role on these tickets. Unwatch a ticket on its page to stop updates about it.', 'ticketforge' ); ?>
				</p>
			</td>
		</tr>
	</table>
</body>
</html>
