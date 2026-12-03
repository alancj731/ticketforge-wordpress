<?php
/**
 * Server render of the "Ticket list" block: a plain GET form plus a table. No JavaScript:
 * filters live in the URL, so filtered views can be bookmarked and shared.
 *
 * @package Ticketforge
 *
 * @var array{project?: string, perPage?: int} $attributes Block attributes.
 */

use Ticketforge\Blocks\Html;
use Ticketforge\Blocks\ListFilters;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Plugin;
use Ticketforge\Security\Capabilities;

if ( ! current_user_can( Capabilities::VIEW ) ) {
	return;
}

$plugin  = Plugin::instance();
$fixed   = Html::current_project( (string) ( $attributes['project'] ?? '' ) );
$filters = ListFilters::from_request( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
if ( null !== $fixed ) {
	$filters = new ListFilters( $fixed->key, $filters->status, $filters->priority, $filters->assignee, $filters->search, $filters->sort, $filters->page );
}

$per_page = max( 5, min( 100, (int) ( $attributes['perPage'] ?? 25 ) ) );
$result   = $plugin->ticket_repository()->query( $filters->to_query( $plugin->projects(), $per_page ) );
Html::prime_posts( $result->items );

$base_url = (string) strtok( (string) get_pagenum_link( 1, false ), '?' );
$page_url = static fn ( int $page ): string => add_query_arg( ( new ListFilters( $filters->project, $filters->status, $filters->priority, $filters->assignee, $filters->search, $filters->sort, $page ) )->to_args(), $base_url );
$sorts    = [
	'priority' => __( 'Priority', 'ticketforge' ),
	'updated'  => __( 'Recently updated', 'ticketforge' ),
	'created'  => __( 'Newest', 'ticketforge' ),
	'due_date' => __( 'Due date', 'ticketforge' ),
];
?>
<div <?php echo get_block_wrapper_attributes( [ 'class' => 'tf-list' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<form class="tf-filters" method="get" action="<?php echo esc_url( $base_url ); ?>" role="search">
		<?php if ( null === $fixed ) : ?>
			<label><?php esc_html_e( 'Project', 'ticketforge' ); ?>
				<select name="project">
					<option value=""><?php esc_html_e( 'All projects', 'ticketforge' ); ?></option>
					<?php foreach ( $plugin->projects()->all() as $project ) : ?>
						<option value="<?php echo esc_attr( $project->key ); ?>" <?php selected( $filters->project, $project->key ); ?>><?php echo esc_html( $project->name ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		<?php endif; ?>
		<label><?php esc_html_e( 'Status', 'ticketforge' ); ?>
			<select name="status">
				<option value=""><?php esc_html_e( 'Any', 'ticketforge' ); ?></option>
				<?php foreach ( Status::ordered() as $status ) : ?>
					<option value="<?php echo esc_attr( $status->value ); ?>" <?php selected( $filters->status, $status->value ); ?>><?php echo esc_html( $status->label() ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label><?php esc_html_e( 'Priority', 'ticketforge' ); ?>
			<select name="priority">
				<option value=""><?php esc_html_e( 'Any', 'ticketforge' ); ?></option>
				<?php foreach ( Priority::cases() as $priority ) : ?>
					<option value="<?php echo esc_attr( $priority->value ); ?>" <?php selected( $filters->priority, $priority->value ); ?>><?php echo esc_html( $priority->label() ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label><?php esc_html_e( 'Assignee', 'ticketforge' ); ?>
			<select name="assignee">
				<option value=""><?php esc_html_e( 'Anyone', 'ticketforge' ); ?></option>
				<option value="me" <?php selected( $filters->assignee, 'me' ); ?>><?php esc_html_e( 'Me', 'ticketforge' ); ?></option>
				<option value="none" <?php selected( $filters->assignee, 'none' ); ?>><?php esc_html_e( 'Unassigned', 'ticketforge' ); ?></option>
				<?php foreach ( $plugin->users()->assignable() as $user ) : ?>
					<option value="<?php echo (int) $user->ID; ?>" <?php selected( $filters->assignee, (string) $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label class="tf-filters__search"><?php esc_html_e( 'Search', 'ticketforge' ); ?>
			<input type="search" name="q" value="<?php echo esc_attr( $filters->search ); ?>" placeholder="<?php esc_attr_e( 'Title or description', 'ticketforge' ); ?>">
		</label>
		<label><?php esc_html_e( 'Sort by', 'ticketforge' ); ?>
			<select name="sort">
				<?php foreach ( $sorts as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters->sort, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<div class="tf-filters__actions">
			<button type="submit" class="wp-element-button"><?php esc_html_e( 'Filter', 'ticketforge' ); ?></button>
			<a href="<?php echo esc_url( $base_url ); ?>"><?php esc_html_e( 'Reset', 'ticketforge' ); ?></a>
		</div>
	</form>

	<p class="tf-list__summary tf-muted" role="status">
		<?php
		/* translators: %d: number of tickets. */
		echo esc_html( sprintf( _n( '%d ticket', '%d tickets', $result->total, 'ticketforge' ), $result->total ) );
		?>
	</p>

	<?php if ( [] === $result->items ) : ?>
		<?php echo Html::notice( __( 'No tickets match these filters.', 'ticketforge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?>
	<?php else : ?>
		<div class="tf-table-wrap">
			<table class="tf-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Key', 'ticketforge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Title', 'ticketforge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'ticketforge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Priority', 'ticketforge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Assignee', 'ticketforge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Updated', 'ticketforge' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $result->items as $ticket ) : ?>
						<tr>
							<td class="tf-table__key"><a href="<?php echo esc_url( (string) get_permalink( $ticket->id ) ); ?>"><?php echo esc_html( (string) $ticket->key ); ?></a></td>
							<td>
								<a href="<?php echo esc_url( (string) get_permalink( $ticket->id ) ); ?>"><?php echo esc_html( $ticket->title ); ?></a>
								<?php foreach ( $ticket->labels as $label ) : ?>
									<span class="tf-chip"><?php echo esc_html( $label ); ?></span>
								<?php endforeach; ?>
							</td>
							<td><?php echo Html::status( $ticket->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></td>
							<td><?php echo Html::priority( $ticket->priority ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></td>
							<td><?php echo Html::user( $ticket->assignee_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></td>
							<td><?php echo Html::ago( $ticket->updated_at ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup. ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php if ( $result->total_pages() > 1 ) : ?>
			<nav class="tf-pagination" aria-label="<?php esc_attr_e( 'Ticket pages', 'ticketforge' ); ?>">
				<?php if ( $filters->page > 1 ) : ?>
					<a href="<?php echo esc_url( $page_url( $filters->page - 1 ) ); ?>" rel="prev"><?php esc_html_e( '← Previous', 'ticketforge' ); ?></a>
				<?php endif; ?>
				<span>
					<?php
					/* translators: 1: current page, 2: number of pages. */
					echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'ticketforge' ), $filters->page, $result->total_pages() ) );
					?>
				</span>
				<?php if ( $filters->page < $result->total_pages() ) : ?>
					<a href="<?php echo esc_url( $page_url( $filters->page + 1 ) ); ?>" rel="next"><?php esc_html_e( 'Next →', 'ticketforge' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</div>
