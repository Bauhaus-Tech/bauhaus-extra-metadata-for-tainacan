<?php
/**
 * Database-backed Sequence_Store: item-metadata values live in postmeta (keyed
 * by the metadatum id), the high-water counter and the fill-gaps free list live
 * in options, and mutual exclusion uses MySQL advisory locks (GET_LOCK /
 * RELEASE_LOCK).
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Real Sequence_Store implementation.
 */
class Wpdb_Sequence_Store implements Sequence_Store {

	/**
	 * Default wait for standalone operations such as deletion bookkeeping.
	 *
	 * @var int
	 */
	const LOCK_TIMEOUT = 10;

	/** @var \wpdb|null Autocommit reader for checks inside an import transaction. */
	private $committed_reader;

	/**
	 * {@inheritDoc}
	 *
	 * Includes values from trashed items (their postmeta survives), so a trashed
	 * item's number is treated as in use and not reused — only permanent deletion
	 * frees it.
	 *
	 * This full scan is only used for one-time seeding of the sequence state (the
	 * first assignment after the metadatum is created or migrated). Steady-state
	 * assignment for both strategies is O(1): never-reuse reads the high-water
	 * counter; fill-gaps pops from the persisted free list and validates with
	 * number_in_use().
	 *
	 * @param int              $metadatum_id Metadatum ID.
	 * @param Sequence_Options $options      Configuration.
	 * @return int[]
	 */
	public function used_numbers( $metadatum_id, Sequence_Options $options ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time seeding scan; must reflect the current database.
		$values = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s",
				(string) $metadatum_id
			)
		);

		$numbers = array();
		foreach ( $values as $value ) {
			$number = Sequence_Format::parse( Sequence_Format::from_storage( $value ), $options );
			if ( null !== $number ) {
				$numbers[ $number ] = true;
			}
		}
		return array_keys( $numbers );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $metadatum_id    Metadatum ID.
	 * @param string $value           Composed value.
	 * @param int    $exclude_item_id Item whose own row must not count.
	 * @return bool
	 */
	public function used_by_other( $metadatum_id, $value, $exclude_item_id ) {
		return true === $this->check_collision( $metadatum_id, $value, $exclude_item_id );
	}

	/**
	 * Checks for a collision without treating a failed query as a free value.
	 *
	 * @param int    $metadatum_id    Metadatum ID.
	 * @param string $value           Composed value.
	 * @param int    $exclude_item_id Item whose own row must not count.
	 * @param bool   $committed       Read outside the writer's transaction snapshot.
	 * @return bool|null Null when the collision cannot be checked.
	 */
	public function check_collision( $metadatum_id, $value, $exclude_item_id, $committed = false ) {
		global $wpdb;
		$db = $committed ? $this->committed_reader() : $wpdb;
		if ( $committed && ! $db->ready ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- collision checks must see live data.
		$found = $db->get_var(
			$db->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id != %d LIMIT 1",
				(string) $metadatum_id,
				(string) $value,
				(int) $exclude_item_id
			)
		);
		return empty( $db->last_error ) ? null !== $found && '0' !== $found : null;
	}

	/** Read committed rows without locking postmeta or changing the import transaction. */
	private function committed_reader() {
		if ( null === $this->committed_reader ) {
			$this->committed_reader = new class( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) extends \wpdb {
				public function db_connect( $allow_bail = true ) {
					$this->hide_errors();
					$this->suppress_errors();
					return parent::db_connect( false );
				}
			};
		}
		return $this->committed_reader;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $item_id      Item post ID.
	 * @param int $metadatum_id Metadatum ID (the meta key).
	 * @return string|null
	 */
	public function stored_value( $item_id, $metadatum_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- idempotency and collision checks must see live data.
		$value = $wpdb->get_var(
			$wpdb->prepare(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching --
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
				(int) $item_id,
				(string) $metadatum_id
			)
		);
		return null === $value || '' === $value ? null : (string) $value;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return int|null
	 */
	public function read_high_water( $metadatum_id ) {
		$value = get_option( $this->high_water_key( $metadatum_id ), false );
		if ( false === $value || '' === $value ) {
			return null;
		}
		// A corrupt counter cannot safely restart a never-reuse sequence.
		return Sequence_Options::parse_number( $value ) ?? PHP_INT_MAX;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @param int $value        High-water value.
	 * @return void
	 */
	public function write_high_water( $metadatum_id, $value ) {
		update_option( $this->high_water_key( $metadatum_id ), (int) $value, false );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Persists through Tainacan's Item_Metadata repository so the value is stored
	 * and validated the same way as any other metadata value.
	 *
	 * @param int    $item_id      Item post ID.
	 * @param int    $metadatum_id Metadatum ID.
	 * @param string $value        Composed value.
	 * @return true|\WP_Error
	 */
	public function assign( $item_id, $metadatum_id, $value ) {
		$item      = \Tainacan\Repositories\Items::get_instance()->fetch( (int) $item_id );
		$metadatum = \Tainacan\Repositories\Metadata::get_instance()->fetch( (int) $metadatum_id );

		if ( ! ( $item instanceof \Tainacan\Entities\Item ) || ! ( $metadatum instanceof \Tainacan\Entities\Metadatum ) ) {
			return new \WP_Error( 'missing_entity' );
		}

		$item_metadata = new \Tainacan\Entities\Item_Metadata_Entity( $item, $metadatum );
		$value = Sequence_Format::to_storage( $value );
		if ( $item_metadata->is_multiple() ) {
			$values    = $item_metadata->get_value_as_array();
			$values[0] = $value;
			$value     = $values;
		}
		$item_metadata->set_value( $value );

		return Reject_Guard::get_instance()->assign( $item_metadata );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string     $key          Lock name.
	 * @param callable   $callback     Critical section.
	 * @param float|null $wait_seconds Remaining acquisition time in seconds, updated by reference.
	 * @return mixed Callback result, or WP_Error if the lock was unavailable.
	 */
	public function run_locked( $key, callable $callback, &$wait_seconds = null ) {
		$result = $this->acquire_lock( $key, $wait_seconds );
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		try {
			return $callback();
		} finally {
			$this->release_lock( $key );
		}
	}

	/**
	 * Acquire a lock that must span separate validation and write hooks.
	 *
	 * @param string     $key          Lock name.
	 * @param float|null $wait_seconds Remaining acquisition time, updated by reference.
	 * @return true|\WP_Error The caller must release an acquired lock.
	 */
	public function acquire_lock( $key, &$wait_seconds = null ) {
		global $wpdb;
		$name = substr( 'bemft_' . $key, 0, 64 );

		// MySQL accepts whole seconds. For a fractional remainder, retry only
		// busy locks with short pauses. Always try once, even with no wait left.
		$remaining = max( 0, $wait_seconds ?? self::LOCK_TIMEOUT );
		$deadline  = hrtime( true ) + $remaining * 1e9;
		do {
			$timeout = (int) $remaining;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; nothing to cache.
			$acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) );
			$remaining = max( 0, ( $deadline - hrtime( true ) ) / 1e9 );
			if ( '0' !== $acquired && 0 !== $acquired ) {
				break;
			}
			if ( $timeout > 0 || $remaining <= 0 ) {
				$wait_seconds = 0;
				return new \WP_Error( 'timeout', 'Sequence lock unavailable within the wait budget.' );
			}
			usleep( (int) min( 50000, $remaining * 1e6 ) );
		} while ( true );

		$wait_seconds = $remaining;
		if ( '1' !== $acquired && 1 !== $acquired ) {
			return new \WP_Error( 'error', 'Database error acquiring the sequence lock.' );
		}

		return true;
	}

	/** Release one acquisition of the sequence lock on the current connection. */
	public function release_lock( $key ) {
		global $wpdb;
		$name = substr( 'bemft_' . $key, 0, 64 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; nothing to cache.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * Option name for a metadatum's free list (fill-gaps strategy).
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return string
	 */
	private function freed_numbers_key( $metadatum_id ) {
		return 'bemft_seqid_pool_' . (int) $metadatum_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return int[] Sorted ascending.
	 */
	public function read_freed_numbers( $metadatum_id ) {
		$value = get_option( $this->freed_numbers_key( $metadatum_id ), false );
		if ( false === $value || ! is_array( $value ) ) {
			return array();
		}

		$numbers = array();
		foreach ( $value as $entry ) {
			$number = Sequence_Options::parse_number( $entry );
			if ( null !== $number ) {
				$numbers[ $number ] = true;
			}
		}
		$numbers = array_keys( $numbers );
		sort( $numbers );
		return $numbers;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int   $metadatum_id Metadatum ID.
	 * @param int[] $numbers      Freed numbers.
	 * @return void
	 */
	public function write_freed_numbers( $metadatum_id, array $numbers ) {
		update_option( $this->freed_numbers_key( $metadatum_id ), array_map( 'intval', $numbers ), false );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Checks the candidate against stored metadata using the field key and value.
	 *
	 * @param int    $metadatum_id Metadatum ID.
	 * @param string $value        Composed value.
	 * @return bool
	 */
	public function number_in_use( $metadatum_id, $value ) {
		global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- collision checks must see live data.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- staleness probe must see live data.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				(string) $metadatum_id,
				Sequence_Format::to_storage( $value )
			)
		);
		return null !== $found && '0' !== $found;
	}

	/**
	 * Option name for a metadatum's high-water counter.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return string
	 */
	private function high_water_key( $metadatum_id ) {
		return 'bemft_seqid_hw_' . (int) $metadatum_id;
	}
}
