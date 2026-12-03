<?php
/**
 * Server render of the "Create ticket" block: a disclosure ("New ticket") containing a
 * form that POSTs to admin-post.php. It works without JavaScript.
 *
 * @package Ticketforge
 *
 * @var array{project?: string} $attributes Block attributes.
 */

use Ticketforge\Blocks\Html;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\TicketType;
use Ticketforge\Frontend\FormHandler;
use Ticketforge\Frontend\FormState;
use Ticketforge\Plugin;
use Ticketforge\Security\Capabilities;

if ( ! current_user_can( Capabilities::TICKET_CAPS['create'] ) ) {
	return;
}

$plugin   = Plugin::instance();
$projects = $plugin->projects()->all();
if ( [] === $projects ) {
	return;
}

$state   = FormState::pull( 'create', get_current_user_id() );
$old     = $state['old'];
$fixed   = Html::current_project( (string) ( $attributes['project'] ?? '' ) );
$current = (string) ( $old['project'] ?? $fixed->key ?? '' );
$field   = static fn ( string $name, string $fallback = '' ): string => (string) ( $old[ $name ] ?? $fallback );
?>
<details <?php echo get_block_wrapper_attributes( [ 'class' => 'tf-create' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?> <?php echo [] !== $state['errors'] ? 'open' : ''; ?>>
	<summary class="wp-element-button"><?php esc_html_e( '+ New ticket', 'ticketforge' ); ?></summary>

	<form class="tf-form tf-create__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php echo Html::errors( $state['errors'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?>
		<input type="hidden" name="action" value="<?php echo esc_attr( FormHandler::CREATE ); ?>">
		<?php wp_nonce_field( FormHandler::CREATE ); ?>

		<div class="tf-form__row">
			<label><?php esc_html_e( 'Project', 'ticketforge' ); ?>
				<select name="project" required>
					<option value=""><?php esc_html_e( 'Choose…', 'ticketforge' ); ?></option>
					<?php foreach ( $projects as $project ) : ?>
						<option value="<?php echo esc_attr( $project->key ); ?>" <?php selected( $current, $project->key ); ?>><?php echo esc_html( $project->name . ' (' . $project->key . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Type', 'ticketforge' ); ?>
				<select name="type">
					<?php foreach ( TicketType::cases() as $type ) : ?>
						<option value="<?php echo esc_attr( $type->value ); ?>" <?php selected( $field( 'type', 'task' ), $type->value ); ?>><?php echo esc_html( $type->label() ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Priority', 'ticketforge' ); ?>
				<select name="priority">
					<?php foreach ( Priority::cases() as $priority ) : ?>
						<option value="<?php echo esc_attr( $priority->value ); ?>" <?php selected( $field( 'priority', 'medium' ), $priority->value ); ?>><?php echo esc_html( $priority->label() ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>

		<label><?php esc_html_e( 'Title', 'ticketforge' ); ?>
			<input type="text" name="title" required maxlength="200" value="<?php echo esc_attr( $field( 'title' ) ); ?>">
		</label>
		<label><?php esc_html_e( 'Description', 'ticketforge' ); ?>
			<textarea name="description" rows="5"><?php echo esc_textarea( $field( 'description' ) ); ?></textarea>
		</label>
		<label><?php esc_html_e( 'Labels', 'ticketforge' ); ?>
			<input type="text" name="labels" value="<?php echo esc_attr( $field( 'labels' ) ); ?>" placeholder="<?php esc_attr_e( 'frontend, bug-bash', 'ticketforge' ); ?>">
		</label>

		<button type="submit" class="wp-element-button"><?php esc_html_e( 'Create ticket', 'ticketforge' ); ?></button>
	</form>
</details>
