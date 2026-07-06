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
	 *
	 * @param Sequence_Options $options Configuration.
	 * @param Sequence_State   $state   Current state.
	 * @return int
	 */
	public function next( Sequence_Options $options, Sequence_State $state ) {
		return max( $options->start(), $state->highest_issued() + 1 );
	}
}
