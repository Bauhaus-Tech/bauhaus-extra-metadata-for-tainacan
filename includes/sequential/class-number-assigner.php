<?php
/**
 * Assigns sequence numbers to items.
 *
 * Wiring: hooks Tainacan's universal `tainacan-insert` action (fired by the
 * repository after wp_insert_post on every save path — admin, REST and importer)
 * and, for each Sequential ID metadatum on the item's collection that has no
 * value yet, computes and stores the next number.
 *
 * Guarantees:
 * - Idempotent / sticky: assigns only when the item has no value, so re-saves
 *   and importer retries never renumber (respects the resumable background
 *   process invariant).
 * - Concurrency-safe: the read-compute-persist step runs under a per-sequence
 *   lock, so simultaneous item saves cannot receive the same number.
 * - Draft-aware: skips auto-draft/trash so abandoned auto-drafts do not consume
 *   numbers; the number is assigned on the first real save.
 *
 * The assignment orchestration (assign()) depends only on the Sequence_Store
 * seam and the pure strategies, so it is unit-tested directly. on_insert() is
 * the thin, WordPress/Tainacan-coupled glue.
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
				if ( $store->already_assigned( $item_id, $metadatum_id ) ) {
					return null;
				}

				$strategy = Numbering_Strategy_Factory::for_options( $options );

				if ( $options->fills_gaps() ) {
					$state = new Array_Sequence_State( $store->used_numbers( $metadatum_id, $options ), 0 );
				} else {
					$state = new Array_Sequence_State( array(), $this->high_water( $metadatum_id, $options ) );
				}

				$next = $strategy->next( $options, $state );
				$store->assign( $item_id, $metadatum_id, Sequence_Format::format( $next, $options ) );

				if ( ! $options->fills_gaps() ) {
					$store->write_high_water( $metadatum_id, $next );
				}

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
		$strategy = Numbering_Strategy_Factory::for_options( $options );

		if ( $options->fills_gaps() ) {
			$state = new Array_Sequence_State( $this->store->used_numbers( $metadatum_id, $options ), 0 );
		} else {
			$state = new Array_Sequence_State( array(), $this->high_water( $metadatum_id, $options ) );
		}

		return $strategy->next( $options, $state );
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
