<?php
/**
 * Persistence and locking a Number_Assigner needs, abstracted so the assignment
 * orchestration (idempotency, seeding, compute, persist) can be unit-tested with
 * an in-memory fake while the real implementation talks to the database.
 *
 * All identifiers are plain ints (item id, metadatum id) to keep the seam free
 * of WordPress/Tainacan entity types.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Storage + mutual-exclusion gateway for sequences.
 */
interface Sequence_Store {

	/**
	 * Whether the item already has a (non-empty) value for the metadatum.
	 *
	 * @param int $item_id      Item post ID.
	 * @param int $metadatum_id Metadatum ID (the meta key).
	 * @return bool
	 */
	public function already_assigned( $item_id, $metadatum_id );

	/**
	 * The numbers currently assigned to items for this metadatum.
	 *
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration (to parse stored values).
	 * @return int[]
	 */
	public function used_numbers( $metadatum_id, Sequence_Options $options );

	/**
	 * The persisted high-water mark for the never-reuse strategy, or null if unset.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return int|null
	 */
	public function read_high_water( $metadatum_id );

	/**
	 * Persists the high-water mark.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @param int $value        New high-water value.
	 * @return void
	 */
	public function write_high_water( $metadatum_id, $value );

	/**
	 * Stores the composed value on the item's metadatum.
	 *
	 * @param int    $item_id      Item post ID.
	 * @param int    $metadatum_id Metadatum ID.
	 * @param string $value        Composed value (e.g. "AB00042XZ").
	 * @return void
	 */
	public function assign( $item_id, $metadatum_id, $value );

	/**
	 * Runs a callback while holding an exclusive lock named by $key.
	 *
	 * @param string   $key      Lock name (per sequence).
	 * @param callable $callback Critical section; its return value is returned.
	 * @return mixed
	 */
	public function run_locked( $key, callable $callback );
}
