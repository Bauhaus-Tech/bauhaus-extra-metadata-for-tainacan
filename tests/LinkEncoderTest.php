<?php
/**
 * Unit tests for Link_Encoder: the encode/decode round-trip that lets links
 * survive Tainacan's <a>-stripping sanitizer.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Link_Encoder;

/**
 * @covers \Bauhaus\ExtraMetadataForTainacan\Link_Encoder
 */
class LinkEncoderTest extends TestCase {

	public function test_base64url_roundtrip_for_awkward_urls() {
		$urls = array(
			'https://example.com/?a=1&b=2&c=[x]',
			'https://例え.テスト/パス?q=日本語',
			'mailto:foo+bar@example.com?subject=Hi there',
			'https://example.com/a b/"quoted"',
			'/relative/path?x=1#frag',
		);
		foreach ( $urls as $url ) {
			$encoded = Link_Encoder::b64url_encode( $url );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_\-]*$/', $encoded, 'base64url must be token-safe' );
			$this->assertSame( $url, Link_Encoder::b64url_decode( $encoded ) );
		}
	}

	public function test_simple_link_roundtrips() {
		$html    = '<p><a href="https://example.com/page">Example</a></p>';
		$encoded = Link_Encoder::encode( $html );

		$this->assertStringNotContainsString( '<a', $encoded, 'encoded form must not contain an anchor tag' );
		$this->assertStringContainsString( '[bauhaus_tnc_link h="', $encoded );

		$decoded = Link_Encoder::decode( $encoded );
		$this->assertStringContainsString( '<a href="https://example.com/page"', $decoded );
		$this->assertStringContainsString( '>Example</a>', $decoded );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $decoded );
	}

	public function test_encode_survives_wp_kses_style_stripping() {
		// Simulate Tainacan's sanitize_value(): strip <a> but keep other tags.
		$encoded  = Link_Encoder::encode( '<p><a href="https://example.com/?x=1&y=2">Link</a> and <strong>bold</strong></p>' );
		$stripped = strip_tags( $encoded, '<p><strong><em><ul><ol><li><b><i>' );

		// The token (plain brackets) must survive the strip untouched.
		$this->assertStringContainsString( '[bauhaus_tnc_link h="', $stripped );

		$decoded = Link_Encoder::decode( $stripped );
		$this->assertStringContainsString( 'href="https://example.com/?x=1&y=2"', $decoded );
		$this->assertStringContainsString( '<strong>bold</strong>', $decoded );
	}

	public function test_awkward_href_roundtrips_through_full_cycle() {
		$href    = 'https://example.com/search?q=a+b&tags=[x,y]&name="q"';
		$encoded = Link_Encoder::encode( '<a href="' . htmlspecialchars( $href, ENT_QUOTES ) . '">click</a>' );
		$decoded = Link_Encoder::decode( $encoded );

		$this->assertStringContainsString( 'click</a>', $decoded );
		$this->assertStringContainsString( $href, $decoded, 'the exact URL must be reconstructed' );
	}

	public function test_nested_formatting_inside_link_is_preserved() {
		$encoded = Link_Encoder::encode( '<a href="https://example.com"><strong>bold link</strong></a>' );
		$decoded = Link_Encoder::decode( $encoded );

		$this->assertStringContainsString( '<strong>bold link</strong>', $decoded );
		$this->assertStringContainsString( '<a href="https://example.com"', $decoded );
	}

	public function test_multiple_links_are_all_encoded() {
		$encoded = Link_Encoder::encode( '<a href="https://a.test">A</a><a href="https://b.test">B</a>' );
		$this->assertSame( 2, substr_count( $encoded, '[bauhaus_tnc_link h="' ) );

		$decoded = Link_Encoder::decode( $encoded );
		$this->assertStringContainsString( 'https://a.test', $decoded );
		$this->assertStringContainsString( 'https://b.test', $decoded );
		$this->assertStringContainsString( '>A</a>', $decoded );
		$this->assertStringContainsString( '>B</a>', $decoded );
	}

	public function test_disallowed_protocol_is_dropped_but_text_kept_on_encode() {
		$encoded = Link_Encoder::encode( '<a href="javascript:alert(1)">click me</a>' );

		$this->assertStringNotContainsString( 'javascript', $encoded );
		$this->assertStringNotContainsString( '[bauhaus_tnc_link', $encoded );
		$this->assertStringContainsString( 'click me', $encoded );
	}

	public function test_disallowed_protocol_is_dropped_on_decode() {
		// A token whose href decodes to a dangerous scheme must not become a link.
		$token   = '[bauhaus_tnc_link h="' . Link_Encoder::b64url_encode( 'javascript:alert(1)' ) . '"]click me[/bauhaus_tnc_link]';
		$decoded = Link_Encoder::decode( $token );

		$this->assertStringNotContainsString( '<a', $decoded );
		$this->assertStringNotContainsString( 'javascript', $decoded );
		$this->assertSame( 'click me', $decoded );
	}

	public function test_encode_is_idempotent() {
		$once  = Link_Encoder::encode( '<p><a href="https://example.com">x</a></p>' );
		$twice = Link_Encoder::encode( $once );
		$this->assertSame( $once, $twice, 're-encoding already-tokenized content must be a no-op' );
	}

	public function test_content_without_links_is_untouched() {
		$html = '<p><strong>bold</strong> and <em>italic</em></p><ul><li>one</li><li>two</li></ul>';
		$this->assertSame( $html, Link_Encoder::encode( $html ) );
		$this->assertSame( $html, Link_Encoder::decode( $html ) );
	}

	public function test_non_string_values_pass_through() {
		$this->assertSame( 123, Link_Encoder::encode( 123 ) );
		$this->assertSame( '', Link_Encoder::encode( '' ) );
	}

	public function test_unicode_href_and_text_roundtrip() {
		$encoded = Link_Encoder::encode( '<a href="https://example.com/日本語?q=1">日本語のリンク</a>' );
		$decoded = Link_Encoder::decode( $encoded );

		$this->assertStringContainsString( 'https://example.com/日本語?q=1', $decoded );
		$this->assertStringContainsString( '日本語のリンク', $decoded );
	}
}
