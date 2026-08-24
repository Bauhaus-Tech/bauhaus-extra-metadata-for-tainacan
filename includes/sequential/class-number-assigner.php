<?php
/**
 * Assigns sequence numbers to items.
 *
 * Wiring: hooks Tainacan's universal `tainacan-insert` action (fired by the
 * repository after wp_insert_post on every save path — admin, REST and importer)
 * and, for each Sequential ID metadatum on the item's collection that has no
 * value yet, computes and stores the next number. Also hooks
 * `before_delete_post` to feed the fill-gaps free list when an item is
 * permanently deleted.
 *
 * Guarantees:
 * - Idempotent / sticky: assigns only when the item has no value, so re-saves
 *   and importer retries never renumber (respects the resumable background
 *   process invariant). Exception: with the "reassign" duplicate policy, an
 *   item whose value collides with another item's is renumbered instead.
 * - Concurrency-safe: the read-compute-persist step runs under a per-sequence
 *   lock, so simultaneous item saves cannot receive the same number.
 * - Draft-aware: skips auto-draft/trash so abandoned auto-drafts do not consume
 *   numbers; the number is assigned on the first real save.
 *
 * Performance: assignment for both strategies is O(1) amortized. The increment
 * strategy reads a high-water counter; fill-gaps pops from a persisted free
 * list (fed by on_item_deleted) with an exact-match staleness probe per popped
 * candidate, falling back to high-water + 1 when the list is empty. The only
 * full scan of existing values is the one-time seeding of that state.
 *
 * The assignment orchestration (assign()) depends only on the Sequence_Store
 * seam and the pure strategies, so it is unit-tested directly. on_insert() and
 * on_item_deleted() are the thin, WordPress/Tainacan-coupled glue.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Computes and persists sequence numbers on item save.
 */
class Number_Assigner {

	/**
	 * Fully-qualified class name of the Sequential ID metadata type (stored as a
	 * metadatum's metadata_type). Kept as a string so this class does not require
	 * the type class to be loaded.
	 *
	 * @var string
	 */
	const METADATA_TYPE = 'Bauhaus\\ExtraMetadataForTainacan\\Metadata_Types\\Sequential_Id';

	/**
	 * Maximum entries kept in a sequence's free list. When exceeded, the largest
	 * freed numbers are dropped (they are simply not reused; correctness is
	 * unaffected because fresh numbers always remain available past the
	 * high-water mark). Bounds the option's size after mass deletions.
	 *
	 * @var int
	 */
	const GAP_POOL_LIMIT = 10000;

	/**
	 * Item statuses that receive a number. Auto-draft and trash are excluded so
	 * abandoned drafts do not consume sequence numbers.
	 *
	 * @var string[]
	 */
	const ASSIGNABLE_STATUSES = array( 'publish', 'draft', 'private', 'pending', 'future' );

	/**
	 * @var Sequence_Store
	 */
	private $store;

	/**
	 * Reentrancy guard so persisting a value can never recurse into assignment.
	 *
	 * @var bool
	 */
	private $assigning = false;

	/**
	 * Per-request cache of a collection's Sequential ID metadata, keyed by
	 * collection id. Avoids re-querying metadata definitions on every item save
	 * (e.g. once per row during a bulk import).
	 *
	 * @var array<string,\Tainacan\Entities\Metadatum[]>
	 */
	private $collection_cache = array();

	/**
	 * Per-request cache of metadatum id => Sequence_Options for gap-filling
	 * metadata (null = "not ours"), used by the delete hook. Caches negatives
	 * too so unrelated meta keys cost at most one lookup each.
	 *
	 * @var array<int,Sequence_Options|null>
	 */
	private $gap_options_cache = array();

	/**
	 * @param Sequence_Store $store Storage/locking gateway.
	 */
	public function __construct( Sequence_Store $store ) {
		$this->store = $store;
	}

	/**
	 * Registers the item-save hook.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'tainacan-insert', array( $this, 'on_insert' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_item_deleted' ), 10, 1 );
	}

	/**
	 * Handles a repository insert: assigns numbers for the item's Sequential ID
	 * metadata. Thin WordPress/Tainacan glue around assign().
	 *
	 * @param mixed $obj       The inserted entity (only Items are handled).
	 * @param mixed $diffs     Unused.
	 * @param bool  $is_update Unused (idempotency is handled by already_assigned).
	 * @return void
	 */
	public function on_insert( $obj, $diffs = array(), $is_update = false ) {
		if ( $this->assigning ) {
			return;
		}
		if ( ! ( $obj instanceof \Tainacan\Entities\Item ) ) {
			return;
		}
		if ( ! in_array( $obj->get_status(), self::ASSIGNABLE_STATUSES, true ) ) {
			return;
		}

		$item_id = (int) $obj->get_id();
		if ( $item_id <= 0 ) {
			return;
		}

		$collection = $obj->get_collection();
		if ( ! ( $collection instanceof \Tainacan\Entities\Collection ) ) {
			return;
		}

		$sequential = $this->sequential_metadata( $collection );
		if ( empty( $sequential ) ) {
			return;
		}

		$this->assigning = true;
		try {
			foreach ( $sequential as $metadatum ) {
				try {
					$options = Sequence_Options::from_array( $metadatum->get_metadata_type_options() );
					$this->assign( $item_id, (int) $metadatum->get_id(), $options );
				} catch ( \Throwable $e ) {
					// A sequence failure must never break the item save; the item
					// keeps no value and will be retried on its next save (the
					// idempotency check only skips items that already have one).
					$this->log( 'assignment failed for metadatum ' . $metadatum->get_id() . ': ' . $e->getMessage() );
				}
			}
		} finally {
			$this->assigning = false;
		}
	}

	/**
	 * The collection's Sequential ID metadata, cached per request.
	 *
	 * An explicit post_status is passed so fetch_by_collection() does not apply
	 * its capability-based private-status filtering — the metadatum must be found
	 * regardless of who (or what background process) is saving the item.
	 *
	 * @param \Tainacan\Entities\Collection $collection Collection.
	 * @return \Tainacan\Entities\Metadatum[]
	 */
	private function sequential_metadata( $collection ) {
		$key = (string) $collection->get_id();
		if ( isset( $this->collection_cache[ $key ] ) ) {
			return $this->collection_cache[ $key ];
		}

		$metadata = \Tainacan\Repositories\Metadata::get_instance()->fetch_by_collection(
			$collection,
			array(
				'posts_per_page' => -1,
				'post_status'    => array( 'publish', 'private' ),
			)
		);

		$sequential = array();
		if ( is_array( $metadata ) ) {
			foreach ( $metadata as $metadatum ) {
				if ( $metadatum instanceof \Tainacan\Entities\Metadatum && self::METADATA_TYPE === $metadatum->get_metadata_type() ) {
					$sequential[] = $metadatum;
				}
			}
		}

		$this->collection_cache[ $key ] = $sequential;
		return $sequential;
	}

	/**
	 * Logs a message when WP_DEBUG is on.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[bauhaus-extra-metadata][sequential-id] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Assigns the next number to an item's metadatum, if it has none yet.
	 *
	 * Runs under a per-sequence lock. Returns the assigned number, or null when
	 * the item already had a value (idempotent no-op).
	 *
	 * @param int              $item_id      Item post ID.
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Sequence configuration.
	 * @return int|null
	 */
	public function assign( $item_id, $metadatum_id, Sequence_Options $options ) {
		$store = $this->store;

		return $store->run_locked(
			'seqid_' . $metadatum_id,
			function () use ( $store, $item_id, $metadatum_id, $options ) {
				$existing = $store->stored_value( $item_id, $metadatum_id );

				if ( null !== $existing && '' !== $existing ) {
					if ( ! $options->reassigns_duplicates() ) {
						return null;
					}

					// Reassign policy: leave the item alone unless its value is
					// duplicated — i.e. some OTHER item holds the exact same value
					// (typically an import artifact). The colliding copy was never a
					// legitimate unique issue, so nothing goes back to the free list;
					// the item simply gets the next number instead.
					if ( ! $store->used_by_other( $metadatum_id, $existing, $item_id ) ) {
						return null;
					}
				}

				$strategy = Numbering_Strategy_Factory::for_options( $options );

				if ( $options->fills_gaps() ) {
					$next = $this->gap_next_number( $store, $metadatum_id, $options, true );
				} else {
					$next = $strategy->next( $options, new Array_Sequence_State( array(), $this->high_water( $metadatum_id, $options ) ) );

					// Safety net: a value written out-of-band (import, hand edit)
					// above the high-water mark is invisible to the counter until it
					// catches up. Probing keeps it from being reissued; each skip
					// permanently advances the mark, so this stays amortized O(1).
					$next = $this->advance_past_taken( $store, $metadatum_id, $options, $next );

					$store->write_high_water( $metadatum_id, $next );
				}

				$store->assign( $item_id, $metadatum_id, Sequence_Format::format( $next, $options ) );

				return $next;
			}
		);
	}

	/**
	 * Computes the number that would be assigned next, without assigning it.
	 *
	 * Read-only and lock-free — used for the UI preview, which is explicitly a
	 * best-effort suggestion that may change when the item is actually saved.
	 *
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Sequence configuration.
	 * @return int
	 */
	public function preview( $metadatum_id, Sequence_Options $options ) {
		if ( $options->fills_gaps() ) {
			return $this->gap_next_number( $this->store, $metadatum_id, $options, false );
		}

		$strategy = Numbering_Strategy_Factory::for_options( $options );
		$candidate = $strategy->next( $options, new Array_Sequence_State( array(), $this->high_water( $metadatum_id, $options ) ) );

		// Mirror assignment exactly: previews must never suggest a number that
		// assignment would skip.
		return $this->advance_past_taken( $this->store, $metadatum_id, $options, $candidate );
	}

	/**
	 * Computes the next fill-gaps number from the persisted free list + high-water
	 * mark — O(1) amortized, no scan of existing values.
	 *
	 * Every candidate — popped from the free list OR fresh past the high-water
	 * mark — is validated against the actual stored values (number_in_use)
	 * before it leaves the lock, so neither a drifted free list nor an out-of-band
	 * value above the mark (imports, hand edits) can be issued twice. Stale free-
	 * list entries are dropped; a skipped fresh number permanently advances the
	 * mark, keeping the cost amortized O(1).
	 *
	 * On first use (no high-water mark yet — fresh metadatum or migration from the
	 * scan-based implementation) the state is seeded once from existing values,
	 * including all holes below the mark so pre-existing gaps keep being reused.
	 *
	 * Must be called under the sequence lock. With $persist=false nothing is
	 * written (used by preview()).
	 *
	 * @param Sequence_Store   $store        Storage gateway.
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @param bool             $persist      Whether to advance the persisted state.
	 * @return int
	 */
	private function gap_next_number( Sequence_Store $store, $metadatum_id, Sequence_Options $options, $persist ) {
		$stored_high_water = $store->read_high_water( $metadatum_id );

		if ( null === $stored_high_water ) {
			list( $high_water, $pool ) = $this->seed_gap_state( $store, $metadatum_id, $options, $persist );
		} else {
			$high_water = (int) $stored_high_water;
			$pool       = $store->read_freed_numbers( $metadatum_id );
		}

		$strategy       = Numbering_Strategy_Factory::for_options( $options );
		$remaining      = $pool;
		$persisted_mark = $high_water;

		while ( true ) {
			$state     = new Array_Sequence_State( array(), $high_water, $remaining );
			$candidate = $strategy->next( $options, $state );

			if ( $candidate > $high_water ) {
				// Fresh number past the mark (free list exhausted or all entries
				// below start). Still probe it: an out-of-band value above the
				// mark must not be issued twice.
				if ( ! $store->number_in_use( $metadatum_id, Sequence_Format::format( $candidate, $options ) ) ) {
					break;
				}
				$high_water = $candidate;
				continue;
			}

			// Pooled candidate: pop it from the list either way — it is consumed
			// whether we hand it out or drop it as stale.
			$remaining = $this->remove_number( $remaining, $candidate );

			if ( ! $store->number_in_use( $metadatum_id, Sequence_Format::format( $candidate, $options ) ) ) {
				break;
			}
		}

		if ( $persist ) {
			if ( $remaining !== $pool ) {
				$store->write_freed_numbers( $metadatum_id, $remaining );
			}
			if ( $candidate > $persisted_mark ) {
				$store->write_high_water( $metadatum_id, $candidate );
			}
		}

		return $candidate;
	}

	/**
	 * Returns the smallest number at or above $candidate whose formatted value is
	 * not stored on any item. One exact-match lookup per step; each step past a
	 * taken number is permanent (the caller persists the advanced mark), so the
	 * total work across a sequence's lifetime is bounded by the values ever
	 * written — amortized O(1).
	 *
	 * @param Sequence_Store   $store        Storage gateway.
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @param int              $candidate    First candidate.
	 * @return int
	 */
	private function advance_past_taken( Sequence_Store $store, $metadatum_id, Sequence_Options $options, $candidate ) {
		while ( $store->number_in_use( $metadatum_id, Sequence_Format::format( $candidate, $options ) ) ) {
			++$candidate;
		}
		return $candidate;
	}

	/**
	 * One-time derivation of the fill-gaps state from existing values: the
	 * high-water mark plus every hole below it as the initial free list. This
	 * keeps gaps created before the free list existed (or while the plugin was
	 * inactive) reusable, and preserves the behaviour of the previous scan-based
	 * implementation on upgrade.
	 *
	 * The resulting pool is capped (smallest kept), matching write-time capping.
	 *
	 * @param Sequence_Store   $store        Storage gateway.
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @param bool             $persist      Whether to persist the seeded state.
	 * @return array{0:int,1:int[]} [high_water, sorted free list].
	 */
	private function seed_gap_state( Sequence_Store $store, $metadatum_id, Sequence_Options $options, $persist ) {
		$used  = $store->used_numbers( $metadatum_id, $options );
		$floor = $options->start() - 1;
		$hwm   = empty( $used ) ? $floor : max( $floor, max( $used ) );

		$used_set = array_fill_keys( array_map( 'intval', $used ), true );
		$pool     = array();
		for ( $n = $options->start(); $n <= $hwm && count( $pool ) < self::GAP_POOL_LIMIT; ++$n ) {
			if ( ! isset( $used_set[ $n ] ) ) {
				$pool[] = $n;
			}
		}

		if ( $persist ) {
			$store->write_high_water( $metadatum_id, $hwm );
			$store->write_freed_numbers( $metadatum_id, $pool );
		}

		return array( $hwm, $pool );
	}

	/**
	 * Returns a sorted ascending copy of $numbers without the first occurrence
	 * of $number, or the original array if it is not present.
	 *
	 * @param int[] $numbers Sorted ascending.
	 * @param int   $number  Value to remove.
	 * @return int[] Sorted ascending.
	 */
	private function remove_number( array $numbers, $number ) {
		$out     = array();
		$removed = false;
		foreach ( $numbers as $n ) {
			if ( ! $removed && (int) $n === (int) $number ) {
				$removed = true;
				continue;
			}
			$out[] = (int) $n;
		}
		return $removed ? $out : $numbers;
	}

	/**
	 * Adds permanently-deleted items' numbers back into a sequence's free list
	 * (fill-gaps bookkeeping). Deduplicated, sorted, capped at GAP_POOL_LIMIT.
	 *
	 * Runs under the sequence lock so it cannot interleave with a concurrent
	 * assignment. Numbers are ignored when the sequence was never initialized
	 * (no high-water mark): seeding derives reality from stored values anyway.
	 *
	 * Public because it is the unit-tested core of the delete hook.
	 *
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @param mixed[]          $values       Raw meta values found on the deleted item.
	 * @return void
	 */
	public function free_numbers( $metadatum_id, Sequence_Options $options, array $values ) {
		$frees = array();
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) ) {
				continue; // Serialized/nested meta values are not sequence values.
			}
			$number = Sequence_Format::parse( $value, $options );
			if ( null !== $number && $number >= $options->start() ) {
				$frees[ $number ] = true;
			}
		}
		if ( empty( $frees ) ) {
			return;
		}

		$store = $this->store;
		$store->run_locked(
			'seqid_' . $metadatum_id,
			function () use ( $store, $metadatum_id, $frees ) {
				if ( null === $store->read_high_water( $metadatum_id ) ) {
					return;
				}

				$pool = $store->read_freed_numbers( $metadatum_id );
				foreach ( array_keys( $frees ) as $number ) {
					$pool[] = (int) $number;
				}

				$pool = array_values( array_unique( array_map( 'intval', $pool ) ) );
				sort( $pool );

				// Invariant: freed numbers are at or below the high-water mark.
				$hwm = (int) $store->read_high_water( $metadatum_id );
				foreach ( $pool as $i => $number ) {
					if ( $number > $hwm ) {
						$pool = array_slice( $pool, 0, $i );
						break;
					}
				}

				if ( count( $pool ) > self::GAP_POOL_LIMIT ) {
					$pool = array_slice( $pool, 0, self::GAP_POOL_LIMIT );
				}

				$store->write_freed_numbers( $metadatum_id, $pool );
			}
		);
	}

	/**
	 * Delete-hook glue: when a Tainacan item is permanently deleted, hands its
	 * Sequential ID values to free_numbers(). Runs on before_delete_post because
	 * postmeta is already gone by deleted_post.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function on_item_deleted( $post_id ) {
		try {
			$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
			if ( ! $post instanceof \WP_Post || ! $this->is_tainacan_item_post_type( $post->post_type ) ) {
				return;
			}

			$all_meta = get_post_meta( (int) $post_id );
			if ( ! is_array( $all_meta ) ) {
				return;
			}

			foreach ( $all_meta as $meta_key => $values ) {
				$metadatum_id = (int) $meta_key;
				if ( $metadatum_id <= 0 || (string) $metadatum_id !== (string) $meta_key ) {
					continue; // Only numeric meta keys can be metadata.
				}

				$options = $this->gap_options_for( $metadatum_id );
				if ( null === $options ) {
					continue;
				}

				$this->free_numbers( $metadatum_id, $options, (array) $values );
			}
		} catch ( \Throwable $e ) {
			$this->log( 'delete bookkeeping failed for post ' . $post_id . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Whether a post type is a Tainacan item post type.
	 *
	 * Tainacan registers one item post type per collection —
	 * `tnc_col_{collection_id}_item` (Entities\Collection::$db_identifier_prefix
	 * + sufix) — plus the legacy canonical slug `tainacan-item`.
	 *
	 * @param mixed $post_type Post type to check.
	 * @return bool
	 */
	public function is_tainacan_item_post_type( $post_type ) {
		if ( ! is_string( $post_type ) || '' === $post_type ) {
			return false;
		}

		if ( class_exists( '\Tainacan\Entities\Collection' ) ) {
			$prefix = \Tainacan\Entities\Collection::$db_identifier_prefix;
			$suffix = \Tainacan\Entities\Collection::$db_identifier_sufix;
		} else {
			$prefix = 'tnc_col_';
			$suffix = '_item';
		}

		$prefix_len = strlen( $prefix );
		$suffix_len = strlen( $suffix );

		if ( strlen( $post_type ) > $prefix_len + $suffix_len
			&& 0 === strncmp( $post_type, $prefix, $prefix_len )
			&& 0 === substr_compare( $post_type, $suffix, -$suffix_len )
			&& ctype_digit( substr( $post_type, $prefix_len, -$suffix_len ) ) ) {
			return true;
		}

		if ( class_exists( '\Tainacan\Entities\Item' )
			&& is_callable( array( '\Tainacan\Entities\Item', 'get_post_type' ) ) ) {
			$post_type_obj = call_user_func( array( '\Tainacan\Entities\Item', 'get_post_type' ) );
			if ( is_string( $post_type_obj ) && '' !== $post_type_obj && $post_type === $post_type_obj ) {
				return true;
			}
		}

		return 'tainacan-item' === $post_type;
	}

	/**
	 * This metadatum's options if (and only if) it is a Sequential ID configured
	 * for gap filling; null otherwise. Cached per request, including negatives.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return Sequence_Options|null
	 */
	private function gap_options_for( $metadatum_id ) {
		$key = (int) $metadatum_id;
		if ( array_key_exists( $key, $this->gap_options_cache ) ) {
			return $this->gap_options_cache[ $key ];
		}

		$options = null;
		if ( class_exists( '\Tainacan\Repositories\Metadata' ) ) {
			$metadatum = \Tainacan\Repositories\Metadata::get_instance()->fetch( $key );
			if ( $metadatum instanceof \Tainacan\Entities\Metadatum
				&& self::METADATA_TYPE === $metadatum->get_metadata_type() ) {
				$candidate = Sequence_Options::from_array( $metadatum->get_metadata_type_options() );
				if ( $candidate->fills_gaps() ) {
					$options = $candidate;
				}
			}
		}

		$this->gap_options_cache[ $key ] = $options;
		return $options;
	}

	/**
	 * Reads the high-water mark, seeding it from existing values the first time
	 * (so switching a metadatum to Sequential ID after values exist, or a lost
	 * counter, does not collide with numbers already in use).
	 *
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @return int
	 */
	private function high_water( $metadatum_id, Sequence_Options $options ) {
		$stored = $this->store->read_high_water( $metadatum_id );
		if ( null !== $stored ) {
			return (int) $stored;
		}

		$floor = $options->start() - 1;
		$used  = $this->store->used_numbers( $metadatum_id, $options );

		return empty( $used ) ? $floor : max( $floor, max( $used ) );
	}
}
