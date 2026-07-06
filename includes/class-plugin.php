<?php
/**
 * Plugin composition root: builds the metadata type registry and connects it to
 * the WordPress/Tainacan hooks. This is the only file to touch when adding a new
 * metadata type — declare it in build_registry().
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

use Bauhaus\ExtraMetadataForTainacan\Metadata_Types\Formatted_Text;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Wires the add-on into Tainacan.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * The metadata type registry.
	 *
	 * @var Metadata_Type_Registry
	 */
	private $registry;

	/**
	 * Returns the singleton instance, registering hooks on first call.
	 *
	 * @return Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self( self::build_registry() );
		}
		return self::$instance;
	}

	/**
	 * @param Metadata_Type_Registry $registry Prepared registry (injectable for tests).
	 */
	public function __construct( Metadata_Type_Registry $registry ) {
		$this->registry = $registry;

		// Register our types with Tainacan's metadata type helper.
		//
		// We do NOT use the 'tainacan-register-metadata-type' action: Tainacan
		// fires it while instantiating the helper at plugin *include* time
		// (tainacan-creator.php), which is before 'plugins_loaded', so a listener
		// added here would be too late. Instead we call the already-created helper
		// singleton directly. This runs on every request (admin, front-end and the
		// REST call that builds the metadata type picker), and is independent of
		// plugin load order.
		$this->register_types_with_tainacan();

		// Load type stylesheets and the editor on Tainacan admin pages only.
		add_action( 'admin_enqueue_scripts', array( $this->registry, 'enqueue_admin_assets' ), 100 );

		// Safety net so any leaked link token still renders as a real link.
		Link_Encoder::register_shortcode();
	}

	/**
	 * Hands the registry to Tainacan's metadata type helper singleton.
	 *
	 * Guarded by class_exists so the plugin (and its unit tests) do not fatal
	 * when Tainacan's helper is unavailable.
	 *
	 * @return void
	 */
	private function register_types_with_tainacan() {
		$helper_class = '\Tainacan\Metadata_Types\Metadata_Type_Helper';

		if ( ! class_exists( $helper_class ) ) {
			return;
		}

		$this->registry->register_with_tainacan( $helper_class::get_instance() );
	}

	/**
	 * Declares the metadata types this plugin provides.
	 *
	 * To add a new type: create its Metadata_Type subclass and its admin JS, then
	 * add one Type_Registration here.
	 *
	 * @return Metadata_Type_Registry
	 */
	private static function build_registry() {
		$registry = new Metadata_Type_Registry();

		$registry->add(
			new Type_Registration(
				Formatted_Text::class,
				'bauhaus-extra-metadata-formatted-text',
				BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL . 'assets/js/formatted-text-metadata-type.js',
				BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL . 'assets/css/formatted-text-metadata-type.css',
				true
			)
		);

		return $registry;
	}

	/**
	 * Exposes the registry (used by tests and potential extenders).
	 *
	 * @return Metadata_Type_Registry
	 */
	public function registry() {
		return $this->registry;
	}
}
