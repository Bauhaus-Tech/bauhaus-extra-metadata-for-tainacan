<?php
/**
 * Test bootstrap: lightweight stubs for the WordPress + Tainacan surfaces the
 * plugin touches, so its logic can be unit-tested in pure PHP with no WordPress
 * install. DOMDocument is native to PHP and needs no stubbing.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

error_reporting( E_ALL & ~E_DEPRECATED );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/bemft-abspath/' );
}
if ( ! defined( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_VERSION' ) ) {
	define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_VERSION', 'test' );
}
if ( ! defined( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL' ) ) {
	define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL', 'http://example.org/wp-content/plugins/bauhaus-extra-metadata-for-tainacan/' );
}
if ( ! defined( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_DIR' ) ) {
	define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_DIR', sys_get_temp_dir() . '/bemft-abspath/wp-content/plugins/bauhaus-extra-metadata-for-tainacan/' );
}

require_once __DIR__ . '/stubs.php';

// Register the plugin's own autoloader against includes/.
require_once dirname( __DIR__ ) . '/includes/autoload.php';
\Bauhaus\ExtraMetadataForTainacan\register_autoloader( dirname( __DIR__ ) . '/includes' );
