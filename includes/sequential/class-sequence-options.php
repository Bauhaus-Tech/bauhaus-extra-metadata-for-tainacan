<?php
/**
 * Immutable, validated configuration for a Sequential ID metadatum.
 *
 * Wraps the metadata_type_options array (prefix, suffix, digits, start number,
 * numbering strategy) with sane defaults and coercion, so the rest of the code
 * never deals with raw/partial option arrays.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Value object for a sequence's configuration.
 */
class Sequence_Options {

	const STRATEGY_INCREMENT = 'increment';
	const STRATEGY_GAP       = 'gap';

	/**
	 * @var string
	 */
	private $prefix;

	/**
	 * @var string
	 */
	private $suffix;

	/**
	 * @var int
	 */
	private $digits;

	/**
	 * @var int
	 */
	private $start;

	/**
	 * @var string
	 */
	private $strategy;

	/**
	 * @param string $prefix   Literal text before the number.
	 * @param string $suffix   Literal text after the number.
	 * @param int    $digits   Minimum width of the zero-padded number (>= 1).
	 * @param int    $start    First number in the sequence.
	 * @param string $strategy One of STRATEGY_INCREMENT | STRATEGY_GAP.
	 */
	public function __construct( $prefix = '', $suffix = '', $digits = 5, $start = 1, $strategy = self::STRATEGY_INCREMENT ) {
		$this->prefix   = (string) $prefix;
		$this->suffix   = (string) $suffix;
		$this->digits   = max( 1, (int) $digits );
		$this->start    = (int) $start;
		$this->strategy = ( self::STRATEGY_GAP === $strategy ) ? self::STRATEGY_GAP : self::STRATEGY_INCREMENT;
	}

	/**
	 * Builds options from a metadata_type_options array.
	 *
	 * @param array $options Raw options.
	 * @return Sequence_Options
	 */
	public static function from_array( $options ) {
		$options = is_array( $options ) ? $options : array();

		return new self(
			isset( $options['prefix'] ) ? $options['prefix'] : '',
			isset( $options['suffix'] ) ? $options['suffix'] : '',
			isset( $options['digits'] ) && '' !== $options['digits'] ? $options['digits'] : 5,
			isset( $options['start'] ) && '' !== $options['start'] ? $options['start'] : 1,
			isset( $options['strategy'] ) ? $options['strategy'] : self::STRATEGY_INCREMENT
		);
	}

	/**
	 * @return string
	 */
	public function prefix() {
		return $this->prefix;
	}

	/**
	 * @return string
	 */
	public function suffix() {
		return $this->suffix;
	}

	/**
	 * @return int
	 */
	public function digits() {
		return $this->digits;
	}

	/**
	 * @return int
	 */
	public function start() {
		return $this->start;
	}

	/**
	 * @return string
	 */
	public function strategy() {
		return $this->strategy;
	}

	/**
	 * @return bool
	 */
	public function fills_gaps() {
		return self::STRATEGY_GAP === $this->strategy;
	}
}
