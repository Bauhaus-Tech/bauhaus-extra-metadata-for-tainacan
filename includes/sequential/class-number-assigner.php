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

		// fetch_by_collection() returns an array of Metadatum objects (mirrors
		// Item_Metadata::fetch()). posts_per_page => -1 ensures all metadata.
		$metadata = \Tainacan\Repositories\Metadata::get_instance()->fetch_by_collection(
			$collection,
			array( 'posts_per_page' => -1 )
		);
		if ( ! is_array( $metadata ) ) {
			return;
		}

		$this->assigning = true;
		try {
			foreach ( $metadata as $metadatum ) {
				if ( ! ( $metadatum instanceof \Tainacan\Entities\Metadatum ) ) {
					continue;
				}
				if ( self::METADATA_TYPE !== $metadatum->get_metadata_type() ) {
					continue;
				}
				$options = Sequence_Options::from_array( $metadatum->get_metadata_type_options() );
				$this->assign( $item_id, (int) $metadatum->get_id(), $options );
			}
		} finally {
			$this->assigning = false;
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
