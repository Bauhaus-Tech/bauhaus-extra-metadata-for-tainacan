<?php
/**
 * Finds duplicated Sequential ID values for a metadatum.
 *
 * Imports and hand-edited values are accepted verbatim by the metadata type
 * (the assigner is the authority for *issuing* numbers, not for imported ones),
 * so two items can end up holding the same identifier. This auditor makes that
 * visible: it scans a metadatum's stored values and reports every value held by
 * more than one item.
 *
 * Values are compared as exact strings — no parsing — so anything stored under
 * the metadatum's key participates, regardless of format.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Duplicate-value scanner for sequence metadata.
 */
class Duplicate_Auditor {

	/** @var callable|null Item visibility check for REST. CLI audits all stored rows. */
	private $can_read_item;

	public function __construct( ?callable $can_read_item = null ) {
		$this->can_read_item = $can_read_item;
	}

	/**
	 * Every value assigned to more than one item, mapped to the item IDs holding it.
	 *
	 * @param int $metadatum_id Metadatum ID (the meta key).
	 * @return array<string,int[]> Value => sorted list of item post IDs (>1 each).
	 */
	public function find_duplicates( $metadatum_id ) {
		$multiple = static function ( $ids ) {
			return count( $ids ) > 1;
		};
		$duplicates = array_filter( $this->values_by_item( $metadatum_id ), $multiple );
		if ( ! $this->can_read_item || ! $duplicates ) {
			return $duplicates;
		}

		// Tainacan resolves item permissions from post metadata. Batch only candidate matches.
		_prime_post_caches( array_merge( ...array_values( $duplicates ) ), false, true );
		foreach ( $duplicates as $value => $ids ) {
			$duplicates[ $value ] = array_values( array_filter( $ids, $this->can_read_item ) );
		}
		return array_filter( $duplicates, $multiple );
	}

	/**
	 * Count repeated values visible to the caller without building an item ID report.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return int
	 */
	public function count_duplicates( $metadatum_id ) {
		global $wpdb;

		// Group on a fixed-size key to skip singletons without sorting LONGTEXT.
		// CRC32 is only a prefilter. Compare the original strings exactly below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check visibility against live candidates.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value, pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN (
					SELECT CRC32(meta_value) AS bucket FROM {$wpdb->postmeta}
					WHERE meta_key = %s AND LENGTH(meta_value) > 0
					GROUP BY bucket HAVING COUNT(*) > 1
				) repeated ON CRC32(pm.meta_value) = repeated.bucket
				WHERE pm.meta_key = %s AND LENGTH(pm.meta_value) > 0",
				(string) $metadatum_id,
				(string) $metadatum_id
			)
		);

		$can_read = $this->can_read_item;
		$matches  = array();
		$count    = 0;
		// Stop loading posts for a value once two readable matches establish the duplicate.
		foreach ( array_chunk( $rows, 500 ) as $batch ) {
			$primed = false;
			foreach ( $batch as $row ) {
				$value = $row->meta_value;
				$seen  = $matches[ $value ] ?? 0;
				if ( 2 === $seen ) {
					continue;
				}
				if ( $can_read && ! $primed ) {
					_prime_post_caches( array_column( $batch, 'post_id' ), false, true );
					$primed = true;
				}
				if ( $can_read && ! $can_read( (int) $row->post_id ) ) {
					continue;
				}
				$matches[ $value ] = $seen + 1;
				if ( 2 === $matches[ $value ] ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * How many *other* items hold the given value (excluding one item).
	 *
	 * Backs the per-item warning badge and the duplicate policies: a value held
	 * by any other item means assigning/storing it here creates a duplicate.
	 *
	 * @param int    $metadatum_id     Metadatum ID.
	 * @param string $value            Composed value.
	 * @param int    $exclude_item_id  Item whose own row must not count.
	 * @return int Number of other items holding exactly this value.
	 */
	public function others_with_value( $metadatum_id, $value, $exclude_item_id ) {
		global $wpdb;
		$value = Sequence_Format::to_storage( $value );
		if ( $this->can_read_item ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check visibility against live matches.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id != %d",
					(string) $metadatum_id,
					(string) $value,
					(int) $exclude_item_id
				)
			);
			_prime_post_caches( $ids, false, true );
			return count( array_filter( $ids, $this->can_read_item ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit must reflect live values; caching a duplicate report would be wrong.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id != %d",
				(string) $metadatum_id,
				(string) $value,
				(int) $exclude_item_id
			)
		);
		return is_null( $count ) ? 0 : (int) $count;
	}

	/**
	 * Groups every stored value of a metadatum by the items holding it.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return array<string,int[]> Value => ascending item post IDs.
	 */
	private function values_by_item( $metadatum_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off administrative scan; must reflect the current database.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_value, post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_value ASC, post_id ASC",
				(string) $metadatum_id
			),
			\ARRAY_A
		);

		$grouped = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$value = Sequence_Format::from_storage( (string) $row['meta_value'] );
				if ( '' === $value || ! isset( $row['post_id'] ) ) {
					continue;
				}
				$grouped[ $value ][] = (int) $row['post_id'];
			}
		}
		return $grouped;
	}
}
