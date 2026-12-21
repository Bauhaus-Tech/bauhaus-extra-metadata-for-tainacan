<?php
/**
 * "Always increment" numbering: the next number is always one past the highest
 * ever issued (never below the configured start). Deleted numbers are never
 * reused, so gaps are permanent.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Monotonic, never-reuse strategy.
 */
class Sequential_Strategy implements Numbering_Strategy {

	/**
	 * {@inheritDoc}
	 */
	public function next( Sequence_Options $options, $high_water, array $freed_candidates = array() ) {
		return $high_water >= PHP_INT_MAX ? null : max( $options->start(), $high_water + 1 );
	}
}
