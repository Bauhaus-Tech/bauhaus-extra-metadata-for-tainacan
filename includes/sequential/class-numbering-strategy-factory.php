<?php
/**
 * Selects the numbering strategy for a metadatum from its options.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Maps a Sequence_Options strategy to its implementation.
 */
class Numbering_Strategy_Factory {

	/**
	 * Returns the strategy configured on the given options.
	 *
	 * @param Sequence_Options $options Configuration.
	 * @return Numbering_Strategy
	 */
	public static function for_options( Sequence_Options $options ) {
		if ( $options->fills_gaps() ) {
			return new Gap_Filling_Strategy();
		}
		return new Sequential_Strategy();
	}
}
