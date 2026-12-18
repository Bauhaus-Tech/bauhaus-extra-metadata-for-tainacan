<?php
/**
 * Collects the plugin's metadata types and performs the two wiring jobs they all
 * share: registering them with Tainacan and enqueuing their admin assets.
 *
 * This is the single place that knows *how* a type is wired in, so individual
 * types stay ignorant of Tainacan's helper API and of WordPress' asset queue
 * (open for extension — add a Type_Registration — closed for modification).
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Registry of Type_Registration objects.
 */
class Metadata_Type_Registry {

	/**
	 * Handle of the Tainacan admin bundle. Used to gate asset loading so we only
	 * enqueue where our inputs can appear.
	 *
	 * @var string
	 */
	const TAINACAN_ADMIN_HANDLE = 'tainacan-pages-common-scripts';

	/**
	 * Registered types.
	 *
	 * @var Type_Registration[]
	 */
	private $registrations = array();

	/**
	 * Adds a type to the registry.
	 *
	 * @param Type_Registration $registration The type to register.
	 * @return Metadata_Type_Registry This registry, for chaining.
	 */
	public function add( Type_Registration $registration ) {
		$this->registrations[] = $registration;
		return $this;
	}

	/**
	 * @return Type_Registration[]
	 */
	public function all() {
		return $this->registrations;
	}

	/**
	 * Registers every type with Tainacan's metadata type helper.
	 *
	 * The helper registers the PHP class with the metadata repository and enqueues
	 * the type's script as a dependency of the Tainacan admin bundle.
	 *
	 * @param object $helper Tainacan's Metadata_Type_Helper (passed to the
	 *                       'tainacan-register-metadata-type' action).
	 * @return void
	 */
	public function register_with_tainacan( $helper ) {
		if ( ! is_object( $helper ) || ! method_exists( $helper, 'register_metadata_type' ) ) {
			return;
		}

		foreach ( $this->registrations as $registration ) {
			$helper->register_metadata_type(
				$registration->handle(),
				$registration->class_name(),
				$registration->script_url()
			);
		}
	}

	/**
	 * Registers the component scripts before Tainacan enqueues them.
	 *
	 * @return void
	 */
	public function register_admin_scripts() {
		foreach ( $this->registrations as $registration ) {
			wp_register_script(
				$registration->handle(),
				$registration->script_url(),
				array( 'wp-i18n' ),
				self::asset_version( $registration->script_url() ),
				true
			);
			wp_set_script_translations( $registration->handle(), 'bauhaus-extra-metadata-for-tainacan' );
		}
	}

	/**
	 * Enqueues the type stylesheets and any editor the types need.
	 *
	 * Styles and the editor load when the Tainacan admin bundle is present.
	 *
	 * @return void
	 */
	public function enqueue_admin_assets() {
		if ( ! $this->is_tainacan_admin() ) {
			return;
		}

		$needs_editor = false;

		foreach ( $this->registrations as $registration ) {
			if ( null !== $registration->style_url() ) {
				wp_enqueue_style(
					$registration->handle(),
					$registration->style_url(),
					array(),
					self::asset_version( $registration->style_url() )
				);
			}
			if ( $registration->requires_editor() ) {
				$needs_editor = true;
			}
		}

		if ( $needs_editor && function_exists( 'wp_enqueue_editor' ) ) {
			wp_enqueue_editor();
		}
	}

	/**
	 * Whether the current admin page is a Tainacan page (its bundle is queued).
	 *
	 * @return bool
	 */
	private function is_tainacan_admin() {
		if ( ! function_exists( 'wp_script_is' ) ) {
			return false;
		}
		return wp_script_is( self::TAINACAN_ADMIN_HANDLE, 'enqueued' )
			|| wp_script_is( self::TAINACAN_ADMIN_HANDLE, 'registered' );
	}

	/**
	 * Cache-busting version for an asset URL: plugin version plus the file's
	 * modification time, so edited scripts and styles reach editors without needing a
	 * plugin version bump. Falls back to the plugin version if the file cannot
	 * be located.
	 *
	 * @param string $url Asset URL.
	 * @return string
	 */
	private static function asset_version( $url ) {
		$file = str_replace(
			BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_URL,
			BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_DIR,
			(string) $url
		);
		$mtime = is_readable( $file ) ? filemtime( $file ) : false;

		return BAUHAUS_EXTRA_METADATA_FOR_TAINACAN_VERSION . ( $mtime ? '.' . $mtime : '' );
	}
}
