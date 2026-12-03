<?php
/**
 * Project storage.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Repository;

use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Project;
use Ticketforge\Domain\ProjectKey;
use Ticketforge\PostType\ProjectTaxonomy;
use WP_Term;

/**
 * Reads and writes projects, which are stored as `tf_project` terms.
 *
 * Everything here goes through the WordPress term API, which caches for us.
 */
final class ProjectRepository {

	/**
	 * Create a project.
	 *
	 * @param string $name        Project name.
	 * @param string $key         Project key, e.g. "WEB".
	 * @param string $description Description.
	 * @param int    $lead_id     Lead user ID.
	 * @throws ValidationFailed When the name or key is invalid or taken.
	 * @throws \RuntimeException If the term can't be read back.
	 */
	public function create( string $name, string $key, string $description = '', int $lead_id = 0 ): Project {
		$key  = strtoupper( trim( $key ) );
		$name = trim( $name );

		if ( '' === $name ) {
			throw ValidationFailed::field( 'name', __( 'A project name is required.', 'ticketforge' ) );
		}
		if ( ! ProjectKey::is_valid( $key ) ) {
			throw ValidationFailed::field( 'key', __( 'Keys are 2–10 uppercase letters or digits and start with a letter.', 'ticketforge' ) );
		}
		if ( ! ProjectTaxonomy::key_is_available( $key ) ) {
			/* translators: %s: project key. */
			throw ValidationFailed::field( 'key', sprintf( __( 'The key %s is already used by another project.', 'ticketforge' ), $key ) );
		}

		$result = wp_insert_term(
			$name,
			ProjectTaxonomy::TAXONOMY,
			[
				'slug'        => strtolower( $key ),
				'description' => $description,
			]
		);
		if ( is_wp_error( $result ) ) {
			throw ValidationFailed::field( 'name', $result->get_error_message() );
		}

		$term_id = (int) $result['term_id'];
		update_term_meta( $term_id, ProjectTaxonomy::META_KEY, $key );
		if ( $lead_id > 0 ) {
			update_term_meta( $term_id, ProjectTaxonomy::META_LEAD, $lead_id );
		}

		$project = $this->find( $term_id );
		if ( null === $project ) {
			throw new \RuntimeException( 'Project vanished right after creation.' );
		}
		return $project;
	}

	/**
	 * Find by term ID.
	 *
	 * @param int $id Term ID.
	 */
	public function find( int $id ): ?Project {
		$term = get_term( $id, ProjectTaxonomy::TAXONOMY );
		return $term instanceof WP_Term ? $this->hydrate( $term ) : null;
	}

	/**
	 * Find by key ("WEB", case-insensitive).
	 *
	 * @param string $key Project key.
	 */
	public function find_by_key( string $key ): ?Project {
		$key = strtoupper( trim( $key ) );
		if ( ! ProjectKey::is_valid( $key ) ) {
			return null;
		}
		$terms = get_terms(
			[
				'taxonomy'   => ProjectTaxonomy::TAXONOMY,
				'hide_empty' => false,
				'number'     => 1,
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Few projects; WP caches term queries.
					[
						'key'   => ProjectTaxonomy::META_KEY,
						'value' => $key,
					],
				],
			]
		);
		return is_array( $terms ) && isset( $terms[0] ) ? $this->hydrate( $terms[0] ) : null;
	}

	/**
	 * Find by URL slug.
	 *
	 * @param string $slug Term slug.
	 */
	public function find_by_slug( string $slug ): ?Project {
		$term = get_term_by( 'slug', $slug, ProjectTaxonomy::TAXONOMY );
		return $term instanceof WP_Term ? $this->hydrate( $term ) : null;
	}

	/**
	 * Every project, sorted by name.
	 *
	 * @return list<Project>
	 */
	public function all(): array {
		$terms = get_terms(
			[
				'taxonomy'   => ProjectTaxonomy::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			]
		);
		if ( ! is_array( $terms ) ) {
			return [];
		}
		return array_values( array_map( [ $this, 'hydrate' ], $terms ) );
	}

	/**
	 * Build a Project from a term.
	 *
	 * @param WP_Term $term Term.
	 */
	private function hydrate( WP_Term $term ): Project {
		return new Project(
			id: $term->term_id,
			name: $term->name,
			slug: $term->slug,
			key: (string) get_term_meta( $term->term_id, ProjectTaxonomy::META_KEY, true ),
			description: $term->description,
			lead_id: (int) get_term_meta( $term->term_id, ProjectTaxonomy::META_LEAD, true ),
			ticket_count: $term->count,
		);
	}
}
