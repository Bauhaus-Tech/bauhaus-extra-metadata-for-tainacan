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

	const MAX_DIGITS       = 64;
	const MAX_AFFIX_LENGTH = 64;

	const STRATEGY_INCREMENT = 'increment';
	const STRATEGY_GAP       = 'gap';

	const POLICY_ALLOW    = 'allow';
	const POLICY_REJECT   = 'reject';
	const POLICY_REASSIGN = 'reassign';

	/**
	 * @var string
	 */
	private $prefix;

	/**
	 * @var string
	 */
	private $suffix;

	/** @var bool Older definitions may predate validation. */
	private $valid_format;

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
	 * What happens when a stored/imported value collides with one another item
	 * already holds.
	 *
	 * @var string
	 */
	private $duplicate_policy;

	/**
	 * @param string $prefix           Literal text before the number.
	 * @param string $suffix           Literal text after the number.
	 * @param int    $digits           Minimum width of the zero-padded number (>= 1).
	 * @param int    $start            First number in the sequence.
	 * @param string $strategy         One of STRATEGY_INCREMENT | STRATEGY_GAP.
	 * @param string $duplicate_policy One of POLICY_ALLOW | POLICY_REJECT | POLICY_REASSIGN.
	 */
	public function __construct( $prefix = '', $suffix = '', $digits = 5, $start = 1, $strategy = self::STRATEGY_INCREMENT, $duplicate_policy = self::POLICY_ALLOW ) {
		$this->valid_format     = self::valid_affix( 'prefix', $prefix ) && self::valid_affix( 'suffix', $suffix );
		$this->prefix           = is_string( $prefix ) ? $prefix : '';
		$this->suffix           = is_string( $suffix ) ? $suffix : '';
		$this->digits           = min( self::MAX_DIGITS, max( 1, (int) $digits ) );
		$this->start            = self::parse_number( $start ) ?? 1;
		$this->strategy         = ( self::STRATEGY_GAP === $strategy ) ? self::STRATEGY_GAP : self::STRATEGY_INCREMENT;
		$this->duplicate_policy = self::sanitize_duplicate_policy( $duplicate_policy );
	}

	public function has_valid_format() {
		return $this->valid_format;
	}

	/** Tainacan trims the complete ID. Spaces next to the number are safe. */
	public static function valid_affix( $key, $value ) {
		return is_string( $value )
			&& strlen( $value ) <= 4 * self::MAX_AFFIX_LENGTH
			&& ( 'prefix' === $key ? ' ' !== substr( $value, 0, 1 ) : ' ' !== substr( $value, -1 ) )
			&& 1 === preg_match( '/\A[\p{L}\p{M}\p{N}\p{P}\p{S} ]{0,' . self::MAX_AFFIX_LENGTH . '}\z/u', $value );
	}

	/** Read a nonnegative decimal integer without rounding or saturating at PHP_INT_MAX. */
	public static function parse_number( $value ) {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || ! ctype_digit( $value ) ) {
			return null;
		}

		$digits = ltrim( $value, '0' );
		$number = (int) $digits;
		return '' === $digits || (string) $number === $digits ? $number : null;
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
			array_key_exists( 'prefix', $options ) ? $options['prefix'] : '',
			array_key_exists( 'suffix', $options ) ? $options['suffix'] : '',
			isset( $options['digits'] ) && '' !== $options['digits'] ? $options['digits'] : 5,
			isset( $options['start'] ) && '' !== $options['start'] ? $options['start'] : 1,
			isset( $options['strategy'] ) ? $options['strategy'] : self::STRATEGY_INCREMENT,
			isset( $options['duplicate_policy'] ) ? $options['duplicate_policy'] : self::POLICY_ALLOW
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

	/**
	 * @return string One of POLICY_ALLOW | POLICY_REJECT | POLICY_REASSIGN.
	 */
	public function duplicate_policy() {
		return $this->duplicate_policy;
	}

	/**
	 * Whether saving/importing a colliding value must be refused.
	 *
	 * @return bool
	 */
	public function rejects_duplicates() {
		return self::POLICY_REJECT === $this->duplicate_policy;
	}

	/**
	 * Whether a colliding value must be replaced by the next number.
	 *
	 * @return bool
	 */
	public function reassigns_duplicates() {
		return self::POLICY_REASSIGN === $this->duplicate_policy;
	}

	/**
	 * Maps unknown policies to the safe default.
	 *
	 * @param string $policy Raw policy.
	 * @return string
	 */
	public static function sanitize_duplicate_policy( $policy ) {
		switch ( $policy ) {
			case self::POLICY_REJECT:
			case self::POLICY_REASSIGN:
				return $policy;
			default:
				return self::POLICY_ALLOW;
		}
	}
}
