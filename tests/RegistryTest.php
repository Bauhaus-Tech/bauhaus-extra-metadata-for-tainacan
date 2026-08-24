<?php
/**
 * Tests for the type registry and its wiring: adding a Type_Registration must be
 * enough to register a type with Tainacan and enqueue its assets.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Type_Registration;
use Bauhaus\ExtraMetadataForTainacan\Metadata_Type_Registry;
use Bauhaus\ExtraMetadataForTainacan\Plugin;

/**
 * Captures the register_metadata_type() calls a Tainacan helper would receive.
 */
class Fake_Metadata_Type_Helper {
	public $calls = array();
	public function register_metadata_type( $handle, $class_name, $script_url, $args = array() ) {
		$this->calls[] = compact( 'handle', 'class_name', 'script_url' );
	}
}

class RegistryTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['_bemft_enqueued_styles'] = array();
		$GLOBALS['_bemft_editor_enqueued'] = false;
		$GLOBALS['_bemft_tainacan_admin']  = false;
	}

	public function test_registration_exposes_its_data() {
		$reg = new Type_Registration( 'Some\\Class', 'my-handle', 'http://x/y.js', 'http://x/y.css', true );

		$this->assertSame( 'Some\\Class', $reg->class_name() );
		$this->assertSame( 'my-handle', $reg->handle() );
		$this->assertSame( 'http://x/y.js', $reg->script_url() );
		$this->assertSame( 'http://x/y.css', $reg->style_url() );
		$this->assertTrue( $reg->requires_editor() );
	}

	public function test_registration_defaults() {
		$reg = new Type_Registration( 'C', 'h', 'http://x/y.js' );
		$this->assertNull( $reg->style_url() );
		$this->assertFalse( $reg->requires_editor() );
	}

	public function test_register_with_tainacan_forwards_each_type() {
		$registry = ( new Metadata_Type_Registry() )
			->add( new Type_Registration( 'A', 'a', 'http://x/a.js' ) )
			->add( new Type_Registration( 'B', 'b', 'http://x/b.js' ) );

		$helper = new Fake_Metadata_Type_Helper();
		$registry->register_with_tainacan( $helper );

		$this->assertCount( 2, $helper->calls );
		$this->assertSame( 'A', $helper->calls[0]['class_name'] );
		$this->assertSame( 'a', $helper->calls[0]['handle'] );
		$this->assertSame( 'http://x/b.js', $helper->calls[1]['script_url'] );
	}

	public function test_register_ignores_non_helper() {
		$registry = ( new Metadata_Type_Registry() )->add( new Type_Registration( 'A', 'a', 'js' ) );
		// Must not throw when Tainacan passes something unexpected.
		$registry->register_with_tainacan( null );
		$this->assertTrue( true );
	}

	public function test_assets_are_gated_to_tainacan_admin() {
		$registry = ( new Metadata_Type_Registry() )
			->add( new Type_Registration( 'A', 'a', 'js', 'http://x/a.css', true ) );

		$GLOBALS['_bemft_tainacan_admin'] = false;
		$registry->enqueue_admin_assets();
		$this->assertSame( array(), $GLOBALS['_bemft_enqueued_styles'] );
		$this->assertFalse( $GLOBALS['_bemft_editor_enqueued'] );

		$GLOBALS['_bemft_tainacan_admin'] = true;
		$registry->enqueue_admin_assets();
		$this->assertSame( array( 'a' ), $GLOBALS['_bemft_enqueued_styles'] );
		$this->assertTrue( $GLOBALS['_bemft_editor_enqueued'] );
	}

	public function test_editor_not_loaded_when_no_type_requires_it() {
		$registry = ( new Metadata_Type_Registry() )
			->add( new Type_Registration( 'A', 'a', 'js', null, false ) );

		$GLOBALS['_bemft_tainacan_admin'] = true;
		$registry->enqueue_admin_assets();

		$this->assertFalse( $GLOBALS['_bemft_editor_enqueued'] );
		$this->assertSame( array(), $GLOBALS['_bemft_enqueued_styles'], 'no style_url => no enqueue' );
	}

	public function test_plugin_registers_only_the_sequential_id_type() {
		$plugin = Plugin::get_instance();
		$types  = $plugin->registry()->all();

		$this->assertNotEmpty( $types );
		$handles = array_map( function ( $t ) {
			return $t->handle();
		}, $types );
		$this->assertSame( array( 'bauhaus-extra-metadata-sequential-id' ), $handles, 'Formatted Text was removed; Sequential ID is the only type' );
	}
}
