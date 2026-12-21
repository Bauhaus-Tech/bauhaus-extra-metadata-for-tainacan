<?php
/**
 * Plugin composition root: builds the metadata type registry and connects it to
 * the WordPress/Tainacan hooks. This is the only file to touch when adding a new
 * metadata type — declare it in build_registry().
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

use Bauhaus\ExtraMetadataForTainacan\Metadata_Types\Sequential_Id;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Number_Assigner;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Reject_Guard;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Wpdb_Sequence_Store;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Preview_Endpoint;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Duplicates_Endpoint;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Cli;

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

		// Register our script version before Tainacan enqueues the handle.
		add_action( 'admin_enqueue_scripts', array( $this->registry, 'register_admin_scripts' ) );

		// Load type stylesheets on Tainacan admin pages.
		add_action( 'admin_enqueue_scripts', array( $this->registry, 'enqueue_admin_assets' ), 100 );

		// Sequential ID: assign numbers on item save and expose the preview endpoint.
		$this->register_sequential_id();
	}

	/**
	 * Wires the Sequential ID runtime: the number assigner (item-save hook) and
	 * the next-number preview REST endpoint.
	 *
	 * @return void
	 */
	private function register_sequential_id() {
		Reject_Guard::get_instance()->register();
		add_action( 'tainacan-pre-insert-tainacan-metadatum', array( Sequential_Id::class, 'preserve_backslashes' ) );
		add_filter( 'tainacan-item-metadata-get-value-as-string', array( Sequential_Id::class, 'plain_value' ), 10, 2 );
		add_filter( 'tainacan-item-metadata-to-array', array( Sequential_Id::class, 'plain_item_value' ), 10, 2 );

		$assigner = new Number_Assigner( new Wpdb_Sequence_Store() );
		$assigner->register();

		$preview = new Preview_Endpoint( $assigner );
		$preview->register();

		$duplicates = new Duplicates_Endpoint();
		$duplicates->register();

		Cli::register();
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
				Sequential_Id::class,
				'bauhaus-extra-metadata-sequential-id',
				BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL . 'assets/js/sequential-id-metadata-type.js',
				BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL . 'assets/css/sequential-id-metadata-type.css'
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
