<?php
/**
 * Shared lookup of Sequential ID metadata, cached per request.
 *
 * Both REST controllers (next-number preview, duplicates audit) need the same
 * two-step resolution: fetch the metadatum and confirm it belongs to this
 * plugin's Sequential ID type. Keeping it here means authorization-relevant
 * logic exists in exactly one place.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Per-request cached resolver for Sequential ID metadata.
 */
class Sequential_Metadatum_Lookup {

	/**
	 * @var array<int,\Tainacan\Entities\Metadatum|null>
	 */
	private static $cache = array();

	/**
	 * Shared REST authorization for previews and duplicate reports.
	 */
	public static function can_access( $metadatum_id ) {
		$metadatum = self::fetch_sequential( $metadatum_id );
		if ( ! $metadatum || ! $metadatum->can_read() ) {
			return false;
		}

		if ( $metadatum->is_repository_level() ) {
			return current_user_can( 'tnc_rep_edit_metadata' );
		}

		$collection_id = $metadatum->get_collection_id();
		if ( ! is_numeric( $collection_id ) || (int) $collection_id < 1 ) {
			return false;
		}

		$collection = \Tainacan\Repositories\Collections::get_instance()->fetch( (int) $collection_id );
		return $collection instanceof \Tainacan\Entities\Collection
			&& $collection->user_can( 'edit_items' )
			&& self::visible_in_collection( $metadatum_id, $collection );
	}

	/**
	 * Check each item with Tainacan, resolving field visibility once per
	 * collection within this audit.
	 *
	 * @return callable
	 */
	public static function item_read_check( $metadatum_id ) {
		$visible = array();
		return static function ( $id ) use ( $metadatum_id, &$visible ) {
			$item = \Tainacan\Repositories\Items::get_instance()->fetch( (int) $id );
			if ( ! ( $item instanceof \Tainacan\Entities\Item ) || ! $item->can_read() ) {
				return false;
			}

			$collection_id = $item->get_collection_id();
			if ( ! isset( $visible[ $collection_id ] ) ) {
				$visible[ $collection_id ] = self::visible_in_collection( $metadatum_id, $item->get_collection() );
			}
			return $visible[ $collection_id ];
		};
	}

	/**
	 * Respect inheritance, disabled fields and private metadata sections.
	 */
	private static function visible_in_collection( $metadatum_id, $collection ) {
		$fields = \Tainacan\Repositories\Metadata::get_instance()->fetch_by_collection(
			$collection,
			array( 'post__in' => array( $metadatum_id ) )
		);
		return ! empty( $fields );
	}

	/**
	 * Fetches a metadatum only if it exists and is a Sequential ID; null
	 * otherwise. Results are memoized per request so a controller's permission
	 * check and handler share one query.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return \Tainacan\Entities\Metadatum|null
	 */
	public static function fetch_sequential( $metadatum_id ) {
		$key = (int) $metadatum_id;

		if ( array_key_exists( $key, self::$cache ) ) {
			return self::$cache[ $key ];
		}

		$metadatum = \Tainacan\Repositories\Metadata::get_instance()->fetch( $key );

		if ( ! ( $metadatum instanceof \Tainacan\Entities\Metadatum )
			|| Number_Assigner::METADATA_TYPE !== $metadatum->get_metadata_type() ) {
			$metadatum = null;
		}

		self::$cache[ $key ] = $metadatum;
		return $metadatum;
	}
}
