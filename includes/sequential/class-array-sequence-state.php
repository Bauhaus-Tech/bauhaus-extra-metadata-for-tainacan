<?php
/**
 * In-memory Sequence_State, built from a set of used numbers and a high-water
 * mark. Used both by the assigner (which loads these from the database under a
 * lock) and by the unit tests.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Array-backed sequence state.
 */
class Array_Sequence_State implements Sequence_State {

	/**
	 * Used numbers as a lookup set (number => true).
	 *
	 * @var array
	 */
	private $used;

	/**
	 * @var int
	 */
	private $highest_issued;

	/**
	 * @param int[] $used_numbers   Numbers currently assigned to items.
	 * @param int   $highest_issued Highest number ever issued.
	 */
	public function __construct( array $used_numbers, $highest_issued = 0 ) {
		$this->used           = array_fill_keys( array_map( 'intval', $used_numbers ), true );
		$this->highest_issued = (int) $highest_issued;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $number Candidate.
	 * @return bool
	 */
	public function is_used( $number ) {
		return isset( $this->used[ (int) $number ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return int
	 */
	public function highest_issued() {
		return $this->highest_issued;
	}
}
