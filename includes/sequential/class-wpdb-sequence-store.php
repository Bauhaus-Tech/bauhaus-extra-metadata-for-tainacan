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
	 * Seconds to wait for the advisory lock before proceeding best-effort.
	 *
	 * @var int
	 */
	const LOCK_TIMEOUT = 10;

	/**
	 * {@inheritDoc}
	 *
	 * @param int $item_id      Item post ID.
	 * @param int $metadatum_id Metadatum ID.
	 * @return bool
	 */
	public function already_assigned( $item_id, $metadatum_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- idempotency and collision checks must see live data.
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
				(int) $item_id,
				(string) $metadatum_id
			)
		);
		return null !== $value && '' !== $value;
	}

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
			$number = Sequence_Format::parse( $value, $options );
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
		global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- collision checks must see live data.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id != %d LIMIT 1",
				(string) $metadatum_id,
				(string) $value,
				(int) $exclude_item_id
			)
		);
		return null !== $found && '0' !== $found;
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
		return false === $value || '' === $value ? null : (int) $value;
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
	 * @return void
	 */
	public function assign( $item_id, $metadatum_id, $value ) {
		$item      = \Tainacan\Repositories\Items::get_instance()->fetch( (int) $item_id );
		$metadatum = \Tainacan\Repositories\Metadata::get_instance()->fetch( (int) $metadatum_id );

		if ( ! ( $item instanceof \Tainacan\Entities\Item ) || ! ( $metadatum instanceof \Tainacan\Entities\Metadatum ) ) {
			return;
		}

		$item_metadata = new \Tainacan\Entities\Item_Metadata_Entity( $item, $metadatum );
		if ( $item_metadata->is_multiple() ) {
			$values    = $item_metadata->get_value_as_array();
			$values[0] = $value;
			$value     = $values;
		}
		$item_metadata->set_value( $value );

		if ( $item_metadata->validate() ) {
			\Tainacan\Repositories\Item_Metadata::get_instance()->insert( $item_metadata );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * Uses a MySQL advisory lock. If the lock cannot be acquired within the
	 * timeout the callback still runs (best-effort) rather than failing the item
	 * save; collisions under such contention are made unlikely by the idempotency
	 * check inside the callback.
	 *
	 * @param string   $key      Lock name.
	 * @param callable $callback Critical section.
	 * @return mixed
	 */
	public function run_locked( $key, callable $callback ) {
		global $wpdb;
		$name = substr( 'bemft_' . $key, 0, 64 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; nothing to cache.
				$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT ) );
		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; nothing to cache.
						$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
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

		$numbers = array_values( array_unique( array_map( 'intval', $value ) ) );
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
	 * Exact match on meta_key + meta_value, backed by WordPress's meta lookup,
	 * so cost does not grow with how many numbers were ever issued beyond one
	 * index seek.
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
				(string) $value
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
