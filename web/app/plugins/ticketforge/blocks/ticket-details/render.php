<?php
/**
 * Server render of the "Ticket details" block (single ticket sidebar).
 *
 * @package Ticketforge
 *
 * @var WP_Block $block Block instance (context: postId).
 */

use Ticketforge\Blocks\Html;
use Ticketforge\Frontend\FormHandler;
use Ticketforge\Frontend\FormState;
use Ticketforge\Plugin;
use Ticketforge\Security\Capabilities;

$post_id = (int) ( $block->context['postId'] ?? get_the_ID() );
$plugin  = Plugin::instance();
$ticket  = $post_id > 0 ? $plugin->ticket_repository()->find( $post_id ) : null;
if ( null === $ticket || ! current_user_can( Capabilities::VIEW ) ) {
	return;
}

$project = $plugin->projects()->find( $ticket->project_id );
$parent  = null === $ticket->parent_id ? null : $plugin->ticket_repository()->find( $ticket->parent_id );
$state   = FormState::pull( 'transition', get_current_user_id() );
$overdue = $ticket->is_overdue( new DateTimeImmutable( 'today', wp_timezone() ) );
?>
<aside <?php echo get_block_wrapper_attributes( [ 'class' => 'tf-details' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<p class="tf-details__key"><?php echo esc_html( (string) $ticket->key ); ?></p>

	<?php echo Html::errors( $state['errors'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?>

	<dl class="tf-details__list">
		<dt><?php esc_html_e( 'Status', 'ticketforge' ); ?></dt>
		<dd><?php echo Html::status( $ticket->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></dd>

		<dt><?php esc_html_e( 'Type', 'ticketforge' ); ?></dt>
		<dd><?php echo esc_html( $ticket->type->label() ); ?></dd>

		<dt><?php esc_html_e( 'Priority', 'ticketforge' ); ?></dt>
		<dd><?php echo Html::priority( $ticket->priority ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></dd>

		<dt><?php esc_html_e( 'Assignee', 'ticketforge' ); ?></dt>
		<dd><?php echo Html::user( $ticket->assignee_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></dd>

		<dt><?php esc_html_e( 'Reporter', 'ticketforge' ); ?></dt>
		<dd><?php echo Html::user( $ticket->reporter_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></dd>

		<?php if ( null !== $project ) : ?>
			<dt><?php esc_html_e( 'Project', 'ticketforge' ); ?></dt>
			<?php $project_url = get_term_link( $project->id, 'tf_project' ); ?>
			<dd><a href="<?php echo esc_url( is_string( $project_url ) ? $project_url : '' ); ?>"><?php echo esc_html( $project->name ); ?></a></dd>
		<?php endif; ?>

		<?php if ( null !== $parent ) : ?>
			<dt><?php esc_html_e( 'Epic', 'ticketforge' ); ?></dt>
			<dd><a href="<?php echo esc_url( (string) get_permalink( $parent->id ) ); ?>"><?php echo esc_html( $parent->key . ' ' . $parent->title ); ?></a></dd>
		<?php endif; ?>

		<?php if ( null !== $ticket->points ) : ?>
			<dt><?php esc_html_e( 'Story points', 'ticketforge' ); ?></dt>
			<dd><?php echo (int) $ticket->points; ?></dd>
		<?php endif; ?>

		<?php if ( null !== $ticket->due_date ) : ?>
			<dt><?php esc_html_e( 'Due', 'ticketforge' ); ?></dt>
			<dd class="<?php echo $overdue ? 'tf-overdue' : ''; ?>">
				<?php echo Html::date( $ticket->due_date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?>
				<?php if ( $overdue ) : ?>
					<strong><?php esc_html_e( '(overdue)', 'ticketforge' ); ?></strong>
				<?php endif; ?>
			</dd>
		<?php endif; ?>

		<?php if ( [] !== $ticket->labels ) : ?>
			<dt><?php esc_html_e( 'Labels', 'ticketforge' ); ?></dt>
			<dd>
				<?php foreach ( $ticket->labels as $label ) : ?>
					<span class="tf-chip"><?php echo esc_html( $label ); ?></span>
				<?php endforeach; ?>
			</dd>
		<?php endif; ?>

		<dt><?php esc_html_e( 'Created', 'ticketforge' ); ?></dt>
		<dd><?php echo Html::ago( $ticket->created_at ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></dd>

		<dt><?php esc_html_e( 'Updated', 'ticketforge' ); ?></dt>
		<dd><?php echo Html::ago( $ticket->updated_at ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></dd>
	</dl>

	<?php if ( current_user_can( Capabilities::TRANSITION, $ticket->id ) ) : ?>
		<form class="tf-details__move" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( FormHandler::TRANSITION ); ?>">
			<input type="hidden" name="ticket_id" value="<?php echo (int) $ticket->id; ?>">
			<?php wp_nonce_field( FormHandler::TRANSITION ); ?>
			<p class="tf-muted"><?php esc_html_e( 'Move to', 'ticketforge' ); ?></p>
			<?php foreach ( $plugin->workflow()->allowed_from( $ticket->status ) as $target ) : ?>
				<button type="submit" name="status" value="<?php echo esc_attr( $target->value ); ?>" class="tf-button tf-button--secondary"><?php echo esc_html( $target->label() ); ?></button>
			<?php endforeach; ?>
		</form>
	<?php endif; ?>

	<?php $watching = $plugin->watching()->is_watching( $ticket->id, get_current_user_id() ); ?>
	<form class="tf-details__watch" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( FormHandler::WATCH ); ?>">
		<input type="hidden" name="ticket_id" value="<?php echo (int) $ticket->id; ?>">
		<?php wp_nonce_field( FormHandler::WATCH ); ?>
		<button type="submit" class="tf-button" aria-pressed="<?php echo $watching ? 'true' : 'false'; ?>">
			<?php $watching ? esc_html_e( 'Watching ✓ (stop)', 'ticketforge' ) : esc_html_e( 'Watch this ticket', 'ticketforge' ); ?>
		</button>
		<span class="tf-muted">
			<?php
			$count = count( $plugin->watching()->watchers( $ticket->id ) );
			/* translators: %d: number of watchers. */
			echo esc_html( sprintf( _n( '%d watcher', '%d watchers', $count, 'ticketforge' ), $count ) );
			?>
		</span>
	</form>

	<?php if ( current_user_can( 'edit_post', $ticket->id ) ) : ?>
		<p><a href="<?php echo esc_url( (string) get_edit_post_link( $ticket->id ) ); ?>"><?php esc_html_e( 'Edit all fields', 'ticketforge' ); ?></a></p>
	<?php endif; ?>
</aside>
