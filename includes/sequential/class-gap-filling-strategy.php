<?php
/**
 * "Fill gaps" numbering: reuse numbers freed by deleted items before issuing a
 * fresh one. Numbers freed by deleting items are reused.
 *
 * The candidate list is maintained by the assigner as a persisted free list,
 * fed on item deletion and seeded once from existing values. That turns this
 * decision into a constant-time pick: pop the smallest freed number at or above
 * the configured start, or fall back to high-water + 1 when the free list is
 * empty. (The previous implementation probed every used number from start —
 * O(n) per assignment, O(n^2) across a bulk import.)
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
	 *
	 * @param Sequence_Options $options Configuration.
	 * @param Sequence_State   $state   Current state.
	 * @return int
	 */
	public function next( Sequence_Options $options, Sequence_State $state ) {
		foreach ( $state->freed_candidates() as $candidate ) {
			if ( $candidate >= $options->start() ) {
				return $candidate;
			}
		}
		return max( $options->start(), $state->highest_issued() + 1 );
	}
}
