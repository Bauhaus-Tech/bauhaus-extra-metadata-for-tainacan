<?php
/**
 * Formats a number into a sequence value and parses it back out.
 *
 * A value is composed as: prefix + zero-padded(number, digits) + suffix
 * (e.g. "AB" + "00042" + "XZ" = "AB00042XZ"). Parsing strips the (known) prefix
 * and suffix and reads the numeric middle, returning null if the string does not
 * match this metadatum's configured shape.
 *
 * Pure and side-effect free (no WordPress dependency), so it is unit-tested
 * directly.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Composes and decomposes sequence values.
 */
class Sequence_Format {

	/** Protect literal text from Tainacan's HTML filtering, including literal entity names. */
	public static function to_storage( $value ) {
		return strtr( $value, array( '&' => '&amp;', '<' => '&lt;', '>' => '&gt;' ) );
	}

	/** Undo exactly one layer, leaving other entities and literal markup alone. */
	public static function from_storage( $value ) {
		return is_string( $value ) ? strtr( $value, array( '&amp;' => '&', '&lt;' => '<', '&gt;' => '>' ) ) : $value;
	}

	/**
	 * Composes a number into its display value.
	 *
	 * Numbers wider than the configured digit count are not truncated — the value
	 * simply grows (graceful overflow).
	 *
	 * @param int              $number  The numeric part.
	 * @param Sequence_Options $options Configuration.
	 * @return string
	 */
	public static function format( $number, Sequence_Options $options ) {
		$padded = str_pad( (string) (int) $number, $options->digits(), '0', STR_PAD_LEFT );
		return $options->prefix() . $padded . $options->suffix();
	}

	/**
	 * Extracts the numeric part from a value, or null if it does not match.
	 *
	 * @param string           $value   Stored value.
	 * @param Sequence_Options $options Configuration.
	 * @return int|null
	 */
	public static function parse( $value, Sequence_Options $options ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}

		$prefix = $options->prefix();
		$suffix = $options->suffix();

		if ( '' !== $prefix ) {
			if ( 0 !== strncmp( $value, $prefix, strlen( $prefix ) ) ) {
				return null;
			}
			$value = substr( $value, strlen( $prefix ) );
		}

		if ( '' !== $suffix ) {
			$suffix_len = strlen( $suffix );
			if ( strlen( $value ) < $suffix_len || substr( $value, -$suffix_len ) !== $suffix ) {
				return null;
			}
			$value = substr( $value, 0, strlen( $value ) - $suffix_len );
		}

		return Sequence_Options::parse_number( $value );
	}
}
