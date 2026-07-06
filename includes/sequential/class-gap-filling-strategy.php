<?php
/**
 * "Fill gaps" numbering: the next number is the first one, at or above the
 * configured start, that is not currently assigned to any item. Numbers freed by
 * deleting items are reused.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * First-unused-number strategy.
 */
class Gap_Filling_Strategy implements Numbering_Strategy {

	/**
	 * {@inheritDoc}
	 *
	 * @param Sequence_Options $options Configuration.
	 * @param Sequence_State   $state   Current state.
	 * @return int
	 */
	public function next( Sequence_Options $options, Sequence_State $state ) {
		$candidate = $options->start();
		while ( $state->is_used( $candidate ) ) {
			++$candidate;
		}
		return $candidate;
	}
}
