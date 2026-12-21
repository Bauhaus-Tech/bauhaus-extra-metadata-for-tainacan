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
 * - An acquired per-sequence advisory lock serializes read, compute and persist.
 * - Draft-aware: skips auto-draft/trash so abandoned auto-drafts do not consume
 *   numbers; the number is assigned on the first real save.
 *
 * Both strategies read a persisted high-water counter and check candidate IDs
 * against stored values. Fill gaps checks a capped free list before issuing a
 * fresh number. Initialization scans existing values to seed the state.
 *
 * The assignment orchestration (try_assign()) depends only on the Sequence_Store
 * seam and the pure strategies, so it is unit-tested directly. on_insert() and
 * on_item_deleted() are the WordPress/Tainacan integration points.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Computes and persists sequence numbers on item save.
 */
class Number_Assigner {

	/** Total seconds available for lock acquisition across one item save. */
	const LOCK_WAIT_SECONDS = 1;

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
	 * freed numbers are dropped to bound the option's size after mass deletions.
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

	/** @var array Pending REST save errors by item and metadatum ID. */
	private $lock_errors = array();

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
		add_action( 'tainacan-insert', array( $this, 'on_insert' ) );
		add_action( 'before_delete_post', array( $this, 'on_item_deleted' ), 10, 1 );
	}

	/**
	 * Report assignment failures only to the saving editor and only for readable fields.
	 */
	public function add_lock_errors( $data, $item, $request ) {
		$item_id = (int) $item->get_id();
		if ( empty( $this->lock_errors[ $item_id ] ) || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) || ! $item->can_edit() ) {
			return $data;
		}

		foreach ( $this->lock_errors[ $item_id ] as $field_id => list( $name, $key ) ) {
			$can_read = Sequential_Metadatum_Lookup::item_read_check( $field_id );
			if ( $can_read( $item_id ) ) {
				$data[ $key ][ $field_id ] = $name;
			}
		}
		unset( $this->lock_errors[ $item_id ] );
		return $data;
	}

	/**
	 * Handles a repository insert: assigns numbers for the item's Sequential ID
	 * metadata. Thin WordPress/Tainacan glue around assign().
	 *
	 * @param mixed $obj The inserted entity (only Items are handled).
	 * @return void
	 */
	public function on_insert( $obj ) {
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
		$wait_seconds    = &Reject_Guard::get_instance()->item_wait( $item_id );
		unset( $this->lock_errors[ $item_id ] );
		try {
			foreach ( $sequential as $metadatum ) {
				try {
					$options = Sequence_Options::from_array( $metadatum->get_metadata_type_options() );
					$result  = $this->try_assign( $item_id, (int) $metadatum->get_id(), $options, $wait_seconds );
					if ( ! ( $result instanceof \WP_Error ) ) {
						continue;
					}
				} catch ( \Throwable $e ) {
					// A sequence failure must never break the item save.
					$result = new \WP_Error( 'exception' );
				}

				$reason      = $result->get_error_code();
				$lock_failed = in_array( $reason, array( 'timeout', 'error' ), true );
				$event       = $lock_failed ? 'sequence_lock_failed' : 'assignment_failed';
				$retry = array( 'sequence_exhausted' => 'check_counter', 'sequence_invalid_format' => 'check_format' );
				self::log_failure( $event, $item_id, $metadatum, $reason, $retry[ $reason ] ?? 'next_save' );
				if ( wp_is_rest_endpoint() ) {
					$key = isset( $retry[ $reason ] ) ? 'bemft_' . $reason : 'bemft_sequence_lock_errors';
					$this->lock_errors[ $item_id ][ (int) $metadatum->get_id() ] = array( $metadatum->get_name(), $key );
					add_filter( 'tainacan-api-items-prepare-for-response', array( $this, 'add_lock_errors' ), 10, 3 );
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

	/** Use stable reason codes so logs never need the submitted ID or database error text. */
	public static function log_failure( $event, $item_id, $field, $reason, $retry ) {
		self::log( array(
			'event'          => $event,
			'item_id'        => (int) $item_id,
			'metadatum_id'   => (int) $field->get_id(),
			'metadatum_name' => $field->get_name(),
			'reason'         => $reason,
			'retry'          => $retry,
		) );
	}

	/**
	 * Log one JSON record using the destination configured by WordPress or PHP.
	 *
	 * @param array $message Event details.
	 * @return void
	 */
	private static function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[bauhaus-extra-metadata][sequential-id] ' . wp_json_encode( $message, JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Assigns the next number to an item's metadatum, if it has none yet.
	 *
	 * Runs under a per-sequence lock. Returns the assigned number, or null when
	 * assignment fails, the sequence is exhausted or the item already has an ID it can keep.
	 *
	 * @param int              $item_id      Item post ID.
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Sequence configuration.
	 * @return int|null
	 */
	public function assign( $item_id, $metadatum_id, Sequence_Options $options ) {
		$wait_seconds = self::LOCK_WAIT_SECONDS;
		$result       = $this->try_assign( $item_id, $metadatum_id, $options, $wait_seconds );
		return $result instanceof \WP_Error ? null : $result;
	}

	/** Existing IDs are sticky unless the replacement policy detects a collision. */
	private function needs_assignment( $item_id, $metadatum_id, Sequence_Options $options ) {
		$existing = $this->store->stored_value( $item_id, $metadatum_id );
		return null === $existing || '' === $existing ||
			( $options->reassigns_duplicates() && $this->store->used_by_other( $metadatum_id, $existing, $item_id ) );
	}

	/** Skip unchanged IDs before waiting, then recheck under the lock before writing. */
	private function try_assign( $item_id, $metadatum_id, Sequence_Options $options, &$wait_seconds ) {
		if ( ! $this->needs_assignment( $item_id, $metadatum_id, $options ) ) {
			return null;
		}
		if ( ! $options->has_valid_format() ) {
			return new \WP_Error( 'sequence_invalid_format' );
		}

		$store = $this->store;
		return $store->run_locked(
			'seqid_' . $metadatum_id,
			function () use ( $store, $item_id, $metadatum_id, $options ) {
				if ( ! $this->needs_assignment( $item_id, $metadatum_id, $options ) ) {
					return null;
				}

				if ( $options->fills_gaps() ) {
					list( $next, $remaining, $high_water ) = $this->gap_candidate( $store, $metadatum_id, $options );
				} else {
					$next       = $this->increment_next_number( $metadatum_id, $options );
					$remaining  = null;
					$high_water = $next;
				}

				if ( null === $next ) {
					return new \WP_Error( 'sequence_exhausted' );
				}

				$result = $store->assign( $item_id, $metadatum_id, Sequence_Format::format( $next, $options ) );
				if ( $result instanceof \WP_Error ) {
					return $result;
				}

				// Under Reject we started with an empty field. Tainacan can return
				// an entity even when WordPress declined the metadata write.
				if ( $options->rejects_duplicates() && null === $store->stored_value( $item_id, $metadatum_id ) ) {
					return new \WP_Error( 'write_failed' );
				}

				// Only consume a candidate after Tainacan accepts the assignment.
				if ( null !== $remaining ) {
					$store->write_freed_numbers( $metadatum_id, $remaining );
				}
				if ( null !== $high_water ) {
					$store->write_high_water( $metadatum_id, $high_water );
				}

				return $next;
			},
			$wait_seconds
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
	 * @return int|null Null when the sequence is exhausted or its format is invalid.
	 */
	public function preview( $metadatum_id, Sequence_Options $options ) {
		if ( ! $options->has_valid_format() ) {
			return null;
		}
		if ( $options->fills_gaps() ) {
			return $this->gap_candidate( $this->store, $metadatum_id, $options )[0];
		}

		return $this->increment_next_number( $metadatum_id, $options );
	}

	/**
	 * Finds the next unused number for fill-gaps assignment or preview.
	 *
	 * Seeds the free list from existing values when the sequence is uninitialized.
	 * Checks each pooled or fresh candidate against stored IDs. Assignment updates
	 * the free list and counter under the sequence lock. Preview computes in memory.
	 *
	 * @param Sequence_Store   $store        Storage gateway.
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @return array Candidate, changed free list and changed high-water mark.
	 *               A null change means the existing state can be kept.
	 */
	private function gap_candidate( Sequence_Store $store, $metadatum_id, Sequence_Options $options ) {
		$stored_high_water = $store->read_high_water( $metadatum_id );

		if ( null === $stored_high_water ) {
			list( $high_water, $pool ) = $this->seed_gap_state( $store, $metadatum_id, $options );
		} else {
			$high_water = (int) $stored_high_water;
			$pool       = $store->read_freed_numbers( $metadatum_id );
		}

		$strategy       = Numbering_Strategy_Factory::for_options( $options );
		$remaining      = $pool;
		$persisted_mark = $high_water;

		while ( true ) {
			$candidate = $strategy->next( $options, $high_water, $remaining );
			if ( null === $candidate ) {
				return array( null, null, null );
			}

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

		$mark = max( $candidate, $persisted_mark );
		return array(
			$candidate,
			null === $stored_high_water || $remaining !== $pool ? $remaining : null,
			$mark !== $stored_high_water ? $mark : null,
		);
	}

	/**
	 * Finds the next unused number for always-increment assignment or preview.
	 *
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @return int|null Null when the sequence is exhausted.
	 */
	private function increment_next_number( $metadatum_id, Sequence_Options $options ) {
		$strategy  = Numbering_Strategy_Factory::for_options( $options );
		$candidate = $strategy->next( $options, $this->high_water( $metadatum_id, $options ) );

		while ( null !== $candidate && $this->store->number_in_use( $metadatum_id, Sequence_Format::format( $candidate, $options ) ) ) {
			$candidate = $strategy->next( $options, $candidate );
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
	 * @return array{0:int,1:int[]} [high_water, sorted free list].
	 */
	private function seed_gap_state( Sequence_Store $store, $metadatum_id, Sequence_Options $options ) {
		$used  = $store->used_numbers( $metadatum_id, $options );
		$floor = $options->start() - 1;
		$hwm   = empty( $used ) ? $floor : max( $floor, max( $used ) );

		$used_set = array_fill_keys( array_map( 'intval', $used ), true );
		$pool     = array();
		// The highest used number cannot be a hole. Never increment PHP_INT_MAX.
		for ( $n = $options->start(); $n < $hwm && count( $pool ) < self::GAP_POOL_LIMIT; ++$n ) {
			if ( ! isset( $used_set[ $n ] ) ) {
				$pool[] = $n;
			}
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
			$number = Sequence_Format::parse( Sequence_Format::from_storage( $value ), $options );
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
			self::log( array( 'event' => 'delete_bookkeeping_failed', 'item_id' => $post_id, 'reason' => $e->getMessage() ) );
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
