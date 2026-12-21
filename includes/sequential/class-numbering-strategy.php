<?php
/**
 * Strategy that decides the next number to assign in a sequence.
 *
 * This interface is the single seam between the plugin's two requirements:
 * "always increment" (never reuse) and "fill gaps" (reuse freed numbers).
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Picks the next number for a sequence.
 */
interface Numbering_Strategy {

	/**
	 * Returns the next number to assign.
	 *
	 * @param Sequence_Options $options          Configuration including the start number.
	 * @param int              $high_water       Largest number reached by the sequence.
	 * @param int[]            $freed_candidates Reusable numbers in ascending order.
	 * @return int|null Null when no representable number remains.
	 */
	public function next( Sequence_Options $options, $high_water, array $freed_candidates = array() );
}
