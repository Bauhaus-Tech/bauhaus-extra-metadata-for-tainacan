<?php
/**
 * Behaviour tests for the Formatted Text metadata type: it must tokenize links on
 * save (so they survive Tainacan's sanitizer) and produce safe, decoded HTML on
 * output.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Metadata_Types\Formatted_Text;
use Tainacan\Entities\Item_Metadata_Entity;
use Tainacan\Entities\Stub_Metadatum;

class FormattedTextTypeTest extends TestCase {

	private function type() {
		return new Formatted_Text();
	}

	public function test_type_metadata() {
		$type = $this->type();
		$this->assertSame( 'bauhaus-metadatum-formatted-text', $type->get_component() );
		$this->assertSame( 'string', $type->primitive_type );
		$this->assertFalse( $type->sortable, 'Formatted-text content should not be a sort option' );
		$this->assertSame( 'Formatted Text', $type->get_name() );
	}

	public function test_validate_tokenizes_links_before_save() {
		$entity = new Item_Metadata_Entity( '<p><a href="https://example.com">site</a></p>' );

		$this->assertTrue( $this->type()->validate( $entity ) );

		$stored = $entity->get_value();
		$this->assertStringContainsString( '[bauhaus_tnc_link h="', $stored );
		$this->assertStringNotContainsString( '<a', $stored );
	}

	public function test_validate_handles_multiple_values() {
		$entity = new Item_Metadata_Entity(
			array(
				'<a href="https://a.test">A</a>',
				'plain text',
			),
			true
		);

		$this->type()->validate( $entity );
		$stored = $entity->get_value();

		$this->assertIsArray( $stored );
		$this->assertStringContainsString( '[bauhaus_tnc_link h="', $stored[0] );
		$this->assertSame( 'plain text', $stored[1] );
	}

	public function test_get_value_as_html_decodes_and_sanitizes() {
		// Value as it would be stored: link tokenized, plus a disallowed tag.
		$tokenized = \Bauhaus\ExtraMetadataForTainacan\Link_Encoder::encode(
			'<p><a href="https://example.com">site</a><script>alert(1)</script></p>'
		);

		$entity = new Item_Metadata_Entity( $tokenized );
		$html   = $this->type()->get_value_as_html( $entity );

		$this->assertStringContainsString( '<a href="https://example.com"', $html );
		$this->assertStringContainsString( '>site</a>', $html );
		$this->assertStringNotContainsString( '[bauhaus_tnc_link', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_get_value_as_html_multiple_as_list() {
		$entity = new Item_Metadata_Entity(
			array( '<strong>one</strong>', '<em>two</em>' ),
			true,
			new Stub_Metadatum( 'list' )
		);

		$html = $this->type()->get_value_as_html( $entity );

		$this->assertStringContainsString( '<ul>', $html );
		$this->assertStringContainsString( '<li><strong>one</strong></li>', $html );
		$this->assertStringContainsString( '<li><em>two</em></li>', $html );
	}

	public function test_empty_value_renders_empty() {
		$entity = new Item_Metadata_Entity( '' );
		$this->assertSame( '', $this->type()->get_value_as_html( $entity ) );
	}
}
