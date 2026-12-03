<?php
/**
 * Server render of the "Ticket board" block.
 *
 * The HTML is complete without JavaScript: columns, cards, links and a "Move to" menu that
 * submits a normal form. The data-wp-* attributes are Interactivity API directives that
 * view.js uses to add drag-and-drop and in-place moves.
 *
 * @package Ticketforge
 *
 * @var array{project?: string} $attributes Block attributes.
 */

use Ticketforge\Blocks\Html;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Frontend\FormHandler;
use Ticketforge\Plugin;
use Ticketforge\Rest\ProjectsController;
use Ticketforge\Security\Capabilities;

if ( ! current_user_can( Capabilities::VIEW ) ) {
	return;
}

$plugin  = Plugin::instance();
$project = Html::current_project( (string) ( $attributes['project'] ?? '' ) );
if ( null === $project ) {
	echo Html::notice( __( 'Choose a project for this board in the block settings.', 'ticketforge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Html returns escaped markup.
	return;
}

$workflow = $plugin->workflow();
$columns  = [];
$cards    = [];
foreach ( Status::ordered() as $status ) {
	$page      = $plugin->ticket_repository()->query(
		new TicketQuery(
			project_id: $project->id,
			statuses: [ $status ],
			order_by: 'priority',
			per_page: ProjectsController::BOARD_COLUMN_LIMIT
		)
	);
	$columns[] = [ $status, $page ];
	array_push( $cards, ...$page->items );
}
Html::prime_posts( $cards );

// Global state for view.js. Strings shown by JavaScript are translated here, in PHP.
wp_interactivity_state(
	'ticketforge/board',
	[
		'restRoot'     => esc_url_raw( rest_url( 'ticketforge/v1/' ) ),
		'nonce'        => wp_create_nonce( 'wp_rest' ),
		'transitions'  => $workflow->to_array(),
		'dragging'     => null,
		'movingKey'    => '',
		'error'        => '',
		'genericError' => __( 'Could not move the ticket. Please try again.', 'ticketforge' ),
	]
);

$list_url = add_query_arg( 'project', $project->key, home_url( '/tickets/' ) );
?>
<div
	<?php echo get_block_wrapper_attributes( [ 'class' => 'tf-board' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>
	data-wp-interactive="ticketforge/board"
	data-wp-class--is-hydrated="state.isHydrated"
	data-wp-router-region="ticketforge-board-<?php echo esc_attr( strtolower( $project->key ) ); ?>"
>
	<div class="tf-board__toolbar">
		<p class="tf-muted"><?php esc_html_e( 'Drag a card to another column, or use its "Move to" menu.', 'ticketforge' ); ?></p>
		<a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'List view', 'ticketforge' ); ?></a>
	</div>

	<p class="tf-notice tf-notice--error" role="alert" hidden data-wp-bind--hidden="!state.error" data-wp-text="state.error"></p>

	<div class="tf-board__columns">
		<?php foreach ( $columns as [ $status, $page ] ) : ?>
			<section
				class="tf-board__column tf-board__column--<?php echo esc_attr( $status->value ); ?>"
				aria-labelledby="tf-col-<?php echo esc_attr( $status->value ); ?>"
				<?php echo wp_interactivity_data_wp_context( [ 'status' => $status->value ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>
				data-wp-on--dragover="actions.dragOver"
				data-wp-on--drop="actions.drop"
				data-wp-class--is-drop-target="state.isDropTarget"
			>
				<h2 class="tf-board__heading" id="tf-col-<?php echo esc_attr( $status->value ); ?>">
					<?php echo esc_html( $status->label() ); ?>
					<span class="tf-board__count"><?php echo (int) $page->total; ?></span>
				</h2>

				<ol class="tf-board__cards">
					<?php foreach ( $page->items as $ticket ) : ?>
						<?php
						$can_move = current_user_can( Capabilities::TRANSITION, $ticket->id );
						$url      = (string) get_permalink( $ticket->id );
						?>
						<?php
						// data-wp-key gives each card a stable identity. Without it, when the board is
						// re-rendered after a move, cards are matched by position and a card could
						// end up with its neighbour's context.
						?>
						<li
							data-wp-key="<?php echo esc_attr( (string) $ticket->key ); ?>"
							class="tf-card tf-card--<?php echo esc_attr( $ticket->type->value ); ?>"
							draggable="<?php echo $can_move ? 'true' : 'false'; ?>"
							<?php
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core.
							echo wp_interactivity_data_wp_context(
								[
									'key'    => (string) $ticket->key,
									'status' => $status->value,
								]
							);
							?>
							data-wp-on--dragstart="actions.dragStart"
							data-wp-on--dragend="actions.dragEnd"
							data-wp-class--is-moving="state.isMoving"
						>
							<div class="tf-card__top">
								<a class="tf-card__key" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( (string) $ticket->key ); ?></a>
								<?php echo Html::priority( $ticket->priority ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?>
							</div>
							<p class="tf-card__title"><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $ticket->title ); ?></a></p>
							<p class="tf-card__meta">
								<span><?php echo esc_html( $ticket->type->label() ); ?></span>
								<span><?php echo Html::user( $ticket->assignee_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></span>
								<?php if ( null !== $ticket->points ) : ?>
									<span class="tf-card__points" title="<?php esc_attr_e( 'Story points', 'ticketforge' ); ?>"><?php echo (int) $ticket->points; ?></span>
								<?php endif; ?>
							</p>
							<?php if ( $can_move ) : ?>
								<form class="tf-card__move" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-wp-on--submit="actions.moveWithForm">
									<input type="hidden" name="action" value="<?php echo esc_attr( FormHandler::TRANSITION ); ?>">
									<input type="hidden" name="ticket_id" value="<?php echo (int) $ticket->id; ?>">
									<?php wp_nonce_field( FormHandler::TRANSITION ); ?>
									<label>
										<span class="screen-reader-text">
											<?php
											/* translators: %s: ticket key. */
											echo esc_html( sprintf( __( 'Move %s to', 'ticketforge' ), $ticket->key ) );
											?>
										</span>
										<select name="status" required data-wp-on--change="actions.moveWithSelect">
											<option value=""><?php esc_html_e( 'Move to…', 'ticketforge' ); ?></option>
											<?php foreach ( $workflow->allowed_from( $status ) as $target ) : ?>
												<option value="<?php echo esc_attr( $target->value ); ?>"><?php echo esc_html( $target->label() ); ?></option>
											<?php endforeach; ?>
										</select>
									</label>
									<noscript><button type="submit"><?php esc_html_e( 'Move', 'ticketforge' ); ?></button></noscript>
								</form>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>

				<?php if ( $page->total > count( $page->items ) ) : ?>
					<a class="tf-board__more" href="<?php echo esc_url( add_query_arg( 'status', $status->value, $list_url ) ); ?>">
						<?php
						/* translators: %d: number of tickets not shown. */
						echo esc_html( sprintf( __( '+ %d more', 'ticketforge' ), $page->total - count( $page->items ) ) );
						?>
					</a>
				<?php elseif ( 0 === $page->total ) : ?>
					<p class="tf-board__empty tf-muted"><?php esc_html_e( 'No tickets', 'ticketforge' ); ?></p>
				<?php endif; ?>
			</section>
		<?php endforeach; ?>
	</div>
</div>
