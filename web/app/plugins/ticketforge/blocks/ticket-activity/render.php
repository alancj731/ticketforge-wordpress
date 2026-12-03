<?php
/**
 * Server render of the "Ticket activity" block: a comment form plus the ticket's history,
 * newest first. Comments are part of the history (the activity log records a "commented"
 * entry pointing at the comment), so one list tells the whole story.
 *
 * @package Ticketforge
 *
 * @var WP_Block $block Block instance (context: postId).
 */

use Ticketforge\Blocks\Html;
use Ticketforge\Domain\ActivityEntry;
use Ticketforge\Frontend\FormHandler;
use Ticketforge\Frontend\FormState;
use Ticketforge\Plugin;
use Ticketforge\Rest\ActivityFormatter;
use Ticketforge\Security\Capabilities;
use Ticketforge\Service\CommentService;

$post_id = (int) ( $block->context['postId'] ?? get_the_ID() );
$plugin  = Plugin::instance();
if ( $post_id <= 0 || ! current_user_can( Capabilities::VIEW ) || ! $plugin->ticket_repository()->exists( $post_id ) ) {
	return;
}

$entries  = $plugin->activity_repository()->for_ticket( $post_id, 200 );
$comments = [];
foreach ( $plugin->comments()->for_ticket( $post_id ) as $comment ) {
	$comments[ (int) $comment->comment_ID ] = $comment;
}
$state = FormState::pull( 'comment', get_current_user_id() );
?>
<section <?php echo get_block_wrapper_attributes( [ 'class' => 'tf-activity' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?> id="activity">
	<h2><?php esc_html_e( 'Activity', 'ticketforge' ); ?></h2>

	<?php if ( current_user_can( Capabilities::COMMENT, $post_id ) ) : ?>
		<form class="tf-form tf-activity__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php echo Html::errors( $state['errors'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( FormHandler::COMMENT ); ?>">
			<input type="hidden" name="ticket_id" value="<?php echo (int) $post_id; ?>">
			<?php wp_nonce_field( FormHandler::COMMENT ); ?>
			<label for="tf-comment" class="screen-reader-text"><?php esc_html_e( 'Comment', 'ticketforge' ); ?></label>
			<textarea id="tf-comment" name="content" rows="3" required maxlength="<?php echo (int) CommentService::MAX_LENGTH; ?>" placeholder="<?php esc_attr_e( 'Add a comment…', 'ticketforge' ); ?>"><?php echo esc_textarea( (string) ( $state['old']['content'] ?? '' ) ); ?></textarea>
			<button type="submit" class="wp-element-button"><?php esc_html_e( 'Comment', 'ticketforge' ); ?></button>
		</form>
	<?php endif; ?>

	<ol class="tf-timeline">
		<?php foreach ( $entries as $entry ) : ?>
			<?php
			$comment = ActivityEntry::COMMENTED === $entry->action ? ( $comments[ (int) $entry->new_value ] ?? null ) : null;
			if ( ActivityEntry::COMMENTED === $entry->action && null === $comment ) {
				continue;
				// The comment was deleted.
			}
			?>
			<li class="tf-timeline__item tf-timeline__item--<?php echo esc_attr( $entry->action ); ?>">
				<p class="tf-timeline__line">
					<strong><?php echo Html::user( $entry->user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></strong>
					<?php echo esc_html( ActivityFormatter::summary( $entry, $plugin->users() ) ); ?>
					<span class="tf-muted">· <?php echo Html::ago( $entry->created_at ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></span>
				</p>
				<?php if ( null !== $comment ) : ?>
					<div class="tf-timeline__comment"><?php echo wp_kses_post( wpautop( $comment->comment_content ) ); ?></div>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
</section>
