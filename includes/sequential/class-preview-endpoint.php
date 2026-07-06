<?php
/**
 * REST endpoint that returns the number a Sequential ID metadatum would assign
 * next. Powers the read-only preview shown while editing a new item; it is
 * explicitly a best-effort suggestion (the authoritative number is assigned on
 * save and may differ).
 *
 * Route: GET /bauhaus-extra-metadata/v1/sequential-id/<metadatum_id>/preview
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Read-only next-number preview controller.
 */
class Preview_Endpoint {

	const REST_NAMESPACE = 'bauhaus-extra-metadata/v1';

	/**
	 * @var Number_Assigner
	 */
	private $assigner;

	/**
	 * @param Number_Assigner $assigner Assigner used for its lock-free preview().
	 */
	public function __construct( Number_Assigner $assigner ) {
		$this->assigner = $assigner;
	}

	/**
	 * Hooks route registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the preview route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/sequential-id/(?P<metadatum_id>[\d]+)/preview',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_preview' ),
				'permission_callback' => array( $this, 'permission_check' ),
				'args'                => array(
					'metadatum_id' => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_numeric( $param );
						},
					),
				),
			)
		);
	}

	/**
	 * Allows the preview only to users who can edit items in the metadatum's
	 * collection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function permission_check( $request ) {
		$metadatum = $this->fetch_sequential_metadatum( (int) $request['metadatum_id'] );
		if ( null === $metadatum ) {
			return false;
		}

		$collection_id = $metadatum->get_collection_id();
		if ( is_numeric( $collection_id ) ) {
			$collection = \Tainacan\Repositories\Collections::get_instance()->fetch( (int) $collection_id );
			if ( $collection instanceof \Tainacan\Entities\Collection ) {
				return $collection->user_can( 'edit_items' );
			}
		}

		return current_user_can( 'edit_posts' );
	}

	/**
	 * Returns the previewed next value.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_preview( $request ) {
		$metadatum = $this->fetch_sequential_metadatum( (int) $request['metadatum_id'] );
		if ( null === $metadatum ) {
			return new \WP_Error( 'bemft_not_sequential', __( 'Not a Sequential ID metadatum.', 'bauhaus-extra-metadata-for-tainacan' ), array( 'status' => 404 ) );
		}

		$options = Sequence_Options::from_array( $metadatum->get_metadata_type_options() );
		$next    = $this->assigner->preview( (int) $metadatum->get_id(), $options );

		return new \WP_REST_Response(
			array(
				'next_number' => $next,
				'next'        => Sequence_Format::format( $next, $options ),
			),
			200
		);
	}

	/**
	 * Fetches a metadatum only if it exists and is a Sequential ID.
	 *
	 * @param int $metadatum_id Metadatum ID.
	 * @return \Tainacan\Entities\Metadatum|null
	 */
	private function fetch_sequential_metadatum( $metadatum_id ) {
		$metadatum = \Tainacan\Repositories\Metadata::get_instance()->fetch( $metadatum_id );

		if ( ! ( $metadatum instanceof \Tainacan\Entities\Metadatum ) ) {
			return null;
		}
		if ( Number_Assigner::METADATA_TYPE !== $metadatum->get_metadata_type() ) {
			return null;
		}

		return $metadatum;
	}
}
