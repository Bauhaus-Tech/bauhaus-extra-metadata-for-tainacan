<?php
/**
 * The persisted state a numbering strategy needs to decide the next number.
 *
 * Abstracted behind an interface so the strategies stay pure and unit-testable:
 * the real implementation is backed by the database (used values + a high-water
 * counter), while tests use an in-memory array.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Read model of a sequence's current state.
 */
interface Sequence_State {

	/**
	 * Whether a number is currently assigned to some item.
	 *
	 * @param int $number Candidate number.
	 * @return bool
	 */
	public function is_used( $number );

	/**
	 * The highest number ever issued (high-water mark), regardless of whether the
	 * item that received it still exists. Used by the never-reuse strategy.
	 *
	 * @return int
	 */
	public function highest_issued();
}
