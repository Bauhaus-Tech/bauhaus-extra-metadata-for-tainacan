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
