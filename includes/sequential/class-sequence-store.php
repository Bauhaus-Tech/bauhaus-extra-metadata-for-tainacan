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
	 * Only used for one-time seeding of the high-water mark / free list; steady-
	 * state assignment for both strategies avoids this full scan.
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
	 * Both strategies use the high-water mark: never-reuse to pick the next
	 * number, fill-gaps as the fallback once its free list is exhausted.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @param int $value        New high-water value.
	 * @return void
	 */
	public function write_high_water( $metadatum_id, $value );

	/**
	 * The persisted free list for the fill-gaps strategy: numbers freed by item
	 * deletions, sorted ascending, deduplicated. Empty when nothing is freed or
	 * the list was never seeded.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return int[] Sorted ascending.
	 */
	public function read_freed_numbers( $metadatum_id );

	/**
	 * Persists the free list (sorted ascending, deduplicated, capped by the
	 * caller). Callers must keep every entry at or below the high-water mark.
	 *
	 * @param int   $metadatum_id Metadatum ID.
	 * @param int[] $numbers      Freed numbers, ascending.
	 * @return void
	 */
	public function write_freed_numbers( $metadatum_id, array $numbers );

	/**
	 * Whether a composed sequence value is currently stored on any item (any post
	 * status — trashed items still hold their number). Used to validate a popped
	 * free-list candidate before reuse, guarding against drift when values were
	 * written outside the assigner's bookkeeping.
	 *
	 * Implementations should back this with an exact-match lookup so it stays
	 * O(log n)-ish regardless of collection size.
	 *
	 * @param int    $metadatum_id Metadatum ID.
	 * @param string $value        Composed value (e.g. "AB00042XZ").
	 * @return bool
	 */
	public function number_in_use( $metadatum_id, $value );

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
	 * Whether any item *other than* the given one stores this composed value for
	 * the metadatum. Backs the duplicate policies: a "yes" means storing it here
	 * would create a duplicate identifier. Exact match, any post status.
	 *
	 * @param int    $metadatum_id    Metadatum ID.
	 * @param string $value           Composed value (e.g. "AB00042XZ").
	 * @param int    $exclude_item_id Item whose own row must not count.
	 * @return bool
	 */
	public function used_by_other( $metadatum_id, $value, $exclude_item_id );

	/**
	 * The composed value currently stored on the item's metadatum, or null when
	 * the item has none. Used by the reassign policy to inspect an existing
	 * value before replacing it.
	 *
	 * @param int $item_id      Item post ID.
	 * @param int $metadatum_id Metadatum ID.
	 * @return string|null
	 */
	public function stored_value( $item_id, $metadatum_id );

	/**
	 * Runs a callback while holding an exclusive lock named by $key.
	 *
	 * @param string   $key      Lock name (per sequence).
	 * @param callable $callback Critical section; its return value is returned.
	 * @return mixed
	 */
	public function run_locked( $key, callable $callback );
}
