<?php
/**
 * Plugin Name:       Bauhaus Extra Metadata for Tainacan
 * Plugin URI:        https://github.com/Bauhaus-Tech/bauhaus-extra-metadata-for-tainacan
 * Description:       Adds a Sequential ID metadata type to Tainacan: automatic, concurrency-safe item numbering with increment or fill-gaps strategies, duplicate policies and duplicate auditing. Independent add-on, not affiliated with the Tainacan project.
 * Version:           1.0.0
 * Requires at least: 5.5
 * Tested up to:      7.1
 * Requires PHP:      8.2
 * Requires Plugins:  tainacan
 * Author:            Bauhaus Tech
 * Author URI:        https://bauhaustech.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bauhaus-extra-metadata-for-tainacan
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_VERSION', '1.0.0' );
define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_FILE', __FILE__ );
define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL', plugin_dir_url( __FILE__ ) );

require_once __DIR__ . '/includes/autoload.php';
register_autoloader( __DIR__ . '/includes' );

/**
 * Bootstraps the plugin once all plugins are loaded.
 *
 * Only activates when Tainacan is present, so the add-on is inert on sites
 * without Tainacan instead of registering metadata types that would fail to
 * instantiate (the type classes extend a Tainacan base class).
 *
 * @return void
 */
function bootstrap() {
	// Tainacan must be active. We check for its version constant (set in src/tainacan.php).
	if ( ! defined( 'TAINACAN_VERSION' ) && ! class_exists( '\Tainacan\Repositories\Metadata' ) ) {
		return;
	}

	Plugin::get_instance();
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap', 20 );
