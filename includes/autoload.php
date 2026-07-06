<?php
/**
 * PSR-4-ish autoloader for the plugin's namespace.
 *
 * Maps Bauhaus\ExtraMetadataForTainacan\Foo_Bar to
 * <base>/class-foo-bar.php and sub-namespaces to sub-directories, following the
 * WordPress class-file naming convention. Kept as a standalone, reusable
 * function so the test bootstrap can register the same rules.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Registers the plugin autoloader.
 *
 * @param string $base_dir Absolute path to the includes/ directory.
 * @return void
 */
function register_autoloader( $base_dir ) {
	$prefix   = __NAMESPACE__ . '\\';
	$base_dir = rtrim( $base_dir, '/\\' );

	spl_autoload_register(
		function ( $class ) use ( $prefix, $base_dir ) {
			if ( 0 !== strpos( $class, $prefix ) ) {
				return;
			}

			$relative = substr( $class, strlen( $prefix ) );
			$parts    = explode( '\\', $relative );
			$class_id = array_pop( $parts );

			$path = $base_dir;
			foreach ( $parts as $segment ) {
				$path .= '/' . strtolower( str_replace( '_', '-', $segment ) );
			}
			$path .= '/class-' . strtolower( str_replace( '_', '-', $class_id ) ) . '.php';

			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	);
}
