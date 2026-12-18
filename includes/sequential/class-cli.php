<?php
/**
 * WP-CLI command auditing Sequential ID metadata for duplicated values.
 *
 * Usage: wp bemft audit-sequential-ids [--format=table|json]
 *
 * Reports duplicates in existing Sequential ID values per metadatum.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Registers and implements the audit command. Thin WP-CLI glue around
 * Duplicate_Auditor (which is unit-tested directly).
 */
class Cli {

	/**
	 * Registers the command when WP-CLI is running.
	 *
	 * @return void
	 */
	public static function register() {
		if ( defined( 'WP_CLI' ) && \WP_CLI && class_exists( \WP_CLI::class ) ) {
			\WP_CLI::add_command( 'bemft audit-sequential-ids', array( __CLASS__, 'audit' ) );
		}
	}

	/**
	 * Reports duplicate Sequential IDs across the selected site.
	 *
	 * Displays the metadatum ID, duplicated value, and matching item post IDs
	 * for each result. This command reads the stored values for the audit.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Format for displaying the results.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp bemft audit-sequential-ids
	 *     wp bemft audit-sequential-ids --format=json
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args --format=table|json.
	 * @return void
	 */
	public static function audit( $args, $assoc_args = array() ) {
		global $wpdb;

		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';

		// Tainacan stores each metadatum's type class in the metadata_type
		// postmeta key of its metadatum post.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off CLI audit; must reflect the current database.
		$metadatum_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'metadata_type' AND meta_value = %s",
				Number_Assigner::METADATA_TYPE
			)
		);

		if ( ! is_array( $metadatum_ids ) || empty( $metadatum_ids ) ) {
			\WP_CLI::log( 'No Sequential ID metadata found.' );
			return;
		}

		$auditor    = new Duplicate_Auditor();
		$rows       = array();
		$total_dups = 0;
		$total_vals = 0;

		foreach ( $metadatum_ids as $metadatum_id ) {
			$duplicates = $auditor->find_duplicates( (int) $metadatum_id );
			if ( empty( $duplicates ) ) {
				continue;
			}

			$values_affected = 0;
			foreach ( $duplicates as $value => $item_ids ) {
				++$values_affected;
				$total_vals += count( $item_ids );
				$rows[]      = array(
					'metadatum' => (int) $metadatum_id,
					'value'     => $value,
					'items'     => implode( ', ', $item_ids ),
				);
			}
			$total_dups += $values_affected;

			\WP_CLI::warning(
				sprintf(
					'Metadatum %d: %d duplicated value(s).',
					(int) $metadatum_id,
					$values_affected
				)
			);
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $rows ) );
			return;
		}

		if ( empty( $rows ) ) {
			\WP_CLI::success( 'No duplicated Sequential ID values found.' );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'metadatum', 'value', 'items' ) );
		\WP_CLI::line(
			sprintf(
				'%d duplicated value(s) across %d item(s).',
				$total_dups,
				$total_vals
			)
		);
	}
}
