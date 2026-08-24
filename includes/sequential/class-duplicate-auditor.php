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

	/**
	 * Every value assigned to more than one item, mapped to the item IDs holding it.
	 *
	 * One indexed-ish query over the metadatum's rows; grouping happens in PHP so
	 * cost is linear in the number of stored values.
	 *
	 * @param int $metadatum_id Metadatum ID (the meta key).
	 * @return array<string,int[]> Value => sorted list of item post IDs (>1 each).
	 */
	public function find_duplicates( $metadatum_id ) {
		$grouped = $this->values_by_item( $metadatum_id );

		$duplicates = array();
		foreach ( $grouped as $value => $item_ids ) {
			if ( count( $item_ids ) > 1 ) {
				$duplicates[ $value ] = $item_ids;
			}
		}
		return $duplicates;
	}

	/**
	 * How many distinct values are duplicated for this metadatum.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return int
	 */
	public function count_duplicates( $metadatum_id ) {
		return count( $this->find_duplicates( $metadatum_id ) );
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
				$value = (string) $row['meta_value'];
				if ( '' === $value || ! isset( $row['post_id'] ) ) {
					continue;
				}
				$grouped[ $value ][] = (int) $row['post_id'];
			}
		}
		return $grouped;
	}
}
