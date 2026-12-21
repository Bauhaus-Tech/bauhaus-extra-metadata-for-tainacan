<?php
/**
 * Unit tests for Sequence_Options and Sequence_Format (compose/parse).
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Options;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Format;

class SequenceFormatTest extends TestCase {

	public function test_affixes_are_bounded_unicode_text() {
		foreach ( array( 'prefix', 'suffix' ) as $key ) {
			foreach ( array( '', '0', 'São Nº 中文', "a\u{0301}", '<b>&"\'/>', str_repeat( '📚', 64 ) ) as $text ) {
				$this->assertTrue( Sequence_Options::valid_affix( $key, $text ) );
			}
			foreach ( array( null, true, 1, array(), new stdClass(), "\xff", "\0", "a\tb", "a\nb", "\u{007f}", "\u{202e}", "\u{200b}", "\u{2028}", str_repeat( '📚', 65 ) ) as $text ) {
				$this->assertFalse( Sequence_Options::valid_affix( $key, $text ) );
			}
		}
		$this->assertTrue( Sequence_Options::valid_affix( 'prefix', 'Nº ' ) );
		$this->assertTrue( Sequence_Options::valid_affix( 'suffix', ' A' ) );
		$this->assertFalse( Sequence_Options::valid_affix( 'prefix', ' Nº' ) );
		$this->assertFalse( Sequence_Options::valid_affix( 'suffix', 'A ' ) );
	}

	public function test_format_pads_and_wraps() {
		$opts = new Sequence_Options( 'AB', 'XZ', 5, 1 );
		$this->assertSame( 'AB00001XZ', Sequence_Format::format( 1, $opts ) );
		$this->assertSame( 'AB00042XZ', Sequence_Format::format( 42, $opts ) );
	}

	public function test_format_variants() {
		$this->assertSame( '00001', Sequence_Format::format( 1, new Sequence_Options( '', '', 5, 1 ) ) );
		$this->assertSame( 'AB00001', Sequence_Format::format( 1, new Sequence_Options( 'AB', '', 5, 1 ) ) );
		$this->assertSame( '00001XZ', Sequence_Format::format( 1, new Sequence_Options( '', 'XZ', 5, 1 ) ) );
	}

	public function test_format_overflow_is_not_truncated() {
		$opts = new Sequence_Options( '', '', 3, 1 );
		$this->assertSame( '001', Sequence_Format::format( 1, $opts ) );
		$this->assertSame( '12345', Sequence_Format::format( 12345, $opts ), 'numbers wider than digits grow, not truncate' );
	}

	public function test_parse_roundtrip() {
		$opts = new Sequence_Options( 'AB', 'XZ', 5, 1 );
		foreach ( array( 1, 42, 99999, 100000 ) as $n ) {
			$this->assertSame( $n, Sequence_Format::parse( Sequence_Format::format( $n, $opts ), $opts ) );
		}
	}

	public function test_parse_variants() {
		$this->assertSame( 42, Sequence_Format::parse( '00042', new Sequence_Options( '', '', 5, 1 ) ) );
		$this->assertSame( 42, Sequence_Format::parse( 'AB00042', new Sequence_Options( 'AB', '', 5, 1 ) ) );
		$this->assertSame( 42, Sequence_Format::parse( '00042XZ', new Sequence_Options( '', 'XZ', 5, 1 ) ) );
	}

	public function test_parse_rejects_non_matching() {
		$opts = new Sequence_Options( 'AB', 'XZ', 5, 1 );
		$this->assertNull( Sequence_Format::parse( 'CD00042XZ', $opts ), 'wrong prefix' );
		$this->assertNull( Sequence_Format::parse( 'AB00042YY', $opts ), 'wrong suffix' );
		$this->assertNull( Sequence_Format::parse( 'ABXZ', $opts ), 'no number' );
		$this->assertNull( Sequence_Format::parse( 'AB12abXZ', $opts ), 'non-numeric middle' );
		$this->assertNull( Sequence_Format::parse( '', $opts ), 'empty' );
		$this->assertNull( Sequence_Format::parse( null, $opts ), 'null' );
	}

	public function test_options_defaults_and_coercion() {
		$opts = Sequence_Options::from_array( array() );
		$this->assertSame( 5, $opts->digits() );
		$this->assertSame( 1, $opts->start() );
		$this->assertSame( Sequence_Options::STRATEGY_INCREMENT, $opts->strategy() );
		$this->assertFalse( $opts->fills_gaps() );

		$gap = Sequence_Options::from_array( array( 'strategy' => 'gap', 'digits' => '0' ) );
		$this->assertTrue( $gap->fills_gaps() );
		$this->assertSame( 1, $gap->digits(), 'digits is coerced to a minimum of 1' );
	}

	public function test_legacy_settings_cannot_produce_negative_ids_or_unbounded_padding() {
		$options = Sequence_Options::from_array( array( 'start' => '-8', 'digits' => PHP_INT_MAX ) );
		$this->assertSame( 1, $options->start() );
		$this->assertSame( 64, $options->digits() );
		$this->assertSame( 1, Sequence_Format::parse( Sequence_Format::format( 1, $options ), $options ) );
		$this->assertSame( 1, ( new Sequence_Options( '', '', 5, PHP_INT_MAX . '0' ) )->start() );
	}

	public function test_parser_preserves_padded_integers_without_saturating_on_overflow() {
		$options = new Sequence_Options( 'A', 'Z' );
		$this->assertSame( 0, Sequence_Format::parse( 'A000Z', $options ) );
		$this->assertSame( PHP_INT_MAX, Sequence_Format::parse( 'A000' . PHP_INT_MAX . 'Z', $options ) );
		$this->assertNull( Sequence_Format::parse( 'A' . PHP_INT_MAX . '0Z', $options ) );
	}
}
