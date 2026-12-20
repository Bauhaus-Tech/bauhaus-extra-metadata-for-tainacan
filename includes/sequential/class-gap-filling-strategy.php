<?php
/**
 * Selects the smallest eligible number from the persisted free list or
 * continues from the high-water mark after the list is exhausted.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * First-freed-number strategy.
 */
class Gap_Filling_Strategy implements Numbering_Strategy {

	/**
	 * {@inheritDoc}
	 *
	 * Returns the smallest freed number that is at or above the configured start,
	 * or the next fresh number past the high-water mark once the free list is
	 * exhausted. The caller validates a popped candidate against the database
	 * (Sequence_Store::number_in_use()) and drops it if it turned out stale.
	 */
	public function next( Sequence_Options $options, $high_water, array $freed_candidates = array() ) {
		foreach ( $freed_candidates as $candidate ) {
			if ( $candidate >= $options->start() ) {
				return $candidate;
			}
		}
		return max( $options->start(), $high_water + 1 );
	}
}
