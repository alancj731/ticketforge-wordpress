<?php
/**
 * Project term screen fields.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\ProjectKey;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\Service\UserDirectory;
use WP_Error;
use WP_Term;

/**
 * Adds "Key" and "Lead" to the Projects screen (Tickets → Projects).
 *
 * The key can only be set when the project is created: changing it later would silently
 * change every ticket key (WEB-12 → SITE-12) and break links people have shared.
 */
final class ProjectFields implements Hookable {

	private const NONCE_ACTION = 'ticketforge_project_fields';
	private const NONCE_FIELD  = 'ticketforge_project_nonce';

	/**
	 * Create the module.
	 *
	 * @param UserDirectory $users User lookups.
	 */
	public function __construct( private readonly UserDirectory $users ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		$tax = ProjectTaxonomy::TAXONOMY;
		add_action( "{$tax}_add_form_fields", [ $this, 'add_fields' ] );
		add_action( "{$tax}_edit_form_fields", [ $this, 'edit_fields' ] );
		add_filter( 'pre_insert_term', [ $this, 'validate' ], 10, 2 );
		add_action( "created_{$tax}", [ $this, 'save_new' ] );
		add_action( "edited_{$tax}", [ $this, 'save_lead' ] );
		add_filter( "manage_edit-{$tax}_columns", [ $this, 'columns' ] );
		add_filter( "manage_{$tax}_custom_column", [ $this, 'column' ], 10, 3 );
	}

	/**
	 * Fields on the "Add project" form.
	 */
	public function add_fields(): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		?>
		<div class="form-field form-required">
			<label for="tf-project-key"><?php esc_html_e( 'Key', 'ticketforge' ); ?></label>
			<input type="text" id="tf-project-key" name="tf_project_key" maxlength="10" required pattern="[A-Za-z][A-Za-z0-9]{1,9}" style="text-transform:uppercase">
			<p><?php esc_html_e( '2–10 letters or digits, e.g. WEB. Used in ticket keys (WEB-12). Cannot be changed later.', 'ticketforge' ); ?></p>
		</div>
		<div class="form-field">
			<label for="tf-project-lead"><?php esc_html_e( 'Project lead', 'ticketforge' ); ?></label>
			<?php $this->lead_select( 0 ); ?>
		</div>
		<?php
	}

	/**
	 * Fields on the "Edit project" form.
	 *
	 * @param WP_Term $term Project term.
	 */
	public function edit_fields( WP_Term $term ): void {
		$key  = (string) get_term_meta( $term->term_id, ProjectTaxonomy::META_KEY, true );
		$lead = (int) get_term_meta( $term->term_id, ProjectTaxonomy::META_LEAD, true );
		?>
		<tr class="form-field">
			<th scope="row"><?php esc_html_e( 'Key', 'ticketforge' ); ?></th>
			<td><code><?php echo esc_html( $key ); ?></code><p class="description"><?php esc_html_e( 'Keys are permanent.', 'ticketforge' ); ?></p></td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="tf-project-lead"><?php esc_html_e( 'Project lead', 'ticketforge' ); ?></label></th>
			<td>
				<?php
				wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
				$this->lead_select( $lead );
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Reject invalid or duplicate keys before the term is created.
	 *
	 * @param string|WP_Error $term     Term name (or an earlier error).
	 * @param string          $taxonomy Taxonomy.
	 * @return string|WP_Error
	 */
	public function validate( string|WP_Error $term, string $taxonomy ): string|WP_Error {
		if ( ProjectTaxonomy::TAXONOMY !== $taxonomy || $term instanceof WP_Error || ! $this->has_valid_nonce() ) {
			return $term;
		}

		$key = $this->posted_key();
		if ( ! ProjectKey::is_valid( $key ) ) {
			return new WP_Error( 'tf_invalid_key', __( 'Project keys are 2–10 letters or digits and start with a letter.', 'ticketforge' ) );
		}
		if ( ! ProjectTaxonomy::key_is_available( $key ) ) {
			/* translators: %s: project key. */
			return new WP_Error( 'tf_duplicate_key', sprintf( __( 'The key %s is already used.', 'ticketforge' ), $key ) );
		}
		return $term;
	}

	/**
	 * Store key + lead for a project created in wp-admin, and make its slug the key.
	 *
	 * @param int $term_id Term ID.
	 */
	public function save_new( int $term_id ): void {
		if ( ! $this->has_valid_nonce() ) {
			return;
			// Created by code (ProjectRepository), which sets the meta itself.
		}
		$key = $this->posted_key();
		update_term_meta( $term_id, ProjectTaxonomy::META_KEY, $key );
		wp_update_term( $term_id, ProjectTaxonomy::TAXONOMY, [ 'slug' => strtolower( $key ) ] );
		$this->save_lead( $term_id );
	}

	/**
	 * Store the project lead.
	 *
	 * @param int $term_id Term ID.
	 */
	public function save_lead( int $term_id ): void {
		if ( ! $this->has_valid_nonce() || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		$lead = isset( $_POST['tf_project_lead'] ) ? absint( $_POST['tf_project_lead'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in has_valid_nonce().
		update_term_meta( $term_id, ProjectTaxonomy::META_LEAD, $lead );
	}

	/**
	 * Extra list columns.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function columns( array $columns ): array {
		unset( $columns['description'] );
		$columns['tf_key']  = __( 'Key', 'ticketforge' );
		$columns['tf_lead'] = __( 'Lead', 'ticketforge' );
		return $columns;
	}

	/**
	 * Column content.
	 *
	 * @param string $content Existing content.
	 * @param string $column  Column.
	 * @param int    $term_id Term ID.
	 */
	public function column( string $content, string $column, int $term_id ): string {
		return match ( $column ) {
			'tf_key'  => '<code>' . esc_html( (string) get_term_meta( $term_id, ProjectTaxonomy::META_KEY, true ) ) . '</code>',
			'tf_lead' => esc_html( $this->users->name( (int) get_term_meta( $term_id, ProjectTaxonomy::META_LEAD, true ) ) ),
			default   => $content,
		};
	}

	/**
	 * Print the lead dropdown.
	 *
	 * @param int $selected Selected user ID.
	 */
	private function lead_select( int $selected ): void {
		echo '<select id="tf-project-lead" name="tf_project_lead"><option value="0">' . esc_html__( '— None —', 'ticketforge' ) . '</option>';
		foreach ( $this->users->assignable() as $user ) {
			printf( '<option value="%d" %s>%s</option>', (int) $user->ID, selected( $user->ID, $selected, false ), esc_html( $user->display_name ) );
		}
		echo '</select>';
	}

	/**
	 * Whether the request carries our nonce.
	 */
	private function has_valid_nonce(): bool {
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, self::NONCE_ACTION );
	}

	/**
	 * The key from the form, normalised to uppercase.
	 */
	private function posted_key(): string {
		return isset( $_POST['tf_project_key'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['tf_project_key'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by callers.
	}
}
