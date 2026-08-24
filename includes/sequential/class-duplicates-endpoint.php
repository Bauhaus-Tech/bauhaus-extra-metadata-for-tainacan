<?php
/**
 * REST endpoints exposing duplicate Sequential ID values for a metadatum.
 *
 * Routes (namespace bauhaus-extra-metadata/v1):
 *
 * - GET /sequential-id/<metadatum_id>/duplicates
 *     Aggregate audit: every value held by more than one item, with the item
 *     IDs. Powers the warning badge in the metadatum editor.
 *
 * - GET /sequential-id/<metadatum_id>/duplicates?value=AB0001&exclude_item=12
 *     Per-item check: how many other items hold exactly this value. Powers the
 *     warning shown on the item edit form when an identifier is duplicated.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Duplicate-audit REST controller.
 */
class Duplicates_Endpoint {

	const REST_NAMESPACE = 'bauhaus-extra-metadata/v1';

	/**
	 * Route pattern shared by both query modes.
	 *
	 * @var string
	 */
	const ROUTE_BASE = '/sequential-id/(?P<metadatum_id>[\d]+)/duplicates';

	/**
	 * Hooks route registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the duplicates route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE_BASE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_duplicates' ),
				'permission_callback' => array( $this, 'permission_check' ),
				'args'                => array(
					'metadatum_id' => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_numeric( $param );
						},
					),
					'value'        => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'exclude_item' => array(
						'required'          => false,
						'validate_callback' => static function ( $param ) {
							return is_numeric( $param );
						},
					),
				),
			)
		);
	}

	/**
	 * Allows the audit only to users who can edit items in the metadatum's
	 * collection (same bar as the next-number preview).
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
	 * Returns the duplicate report: aggregate by default, per-value check when
	 * `value` is passed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_duplicates( $request ) {
		$metadatum_id = (int) $request['metadatum_id'];
		if ( null === $this->fetch_sequential_metadatum( $metadatum_id ) ) {
			return new \WP_Error( 'bemft_not_sequential', __( 'Not a Sequential ID metadatum.', 'bauhaus-extra-metadata-for-tainacan' ), array( 'status' => 404 ) );
		}

		$auditor = new Duplicate_Auditor();

		if ( isset( $request['value'] ) && '' !== $request['value'] ) {
			$others = $auditor->others_with_value(
				$metadatum_id,
				(string) $request['value'],
				isset( $request['exclude_item'] ) ? (int) $request['exclude_item'] : 0
			);
			return new \WP_REST_Response(
				array(
					'value'       => (string) $request['value'],
					'other_items' => $others,
				),
				200
			);
		}

		$duplicates = $auditor->find_duplicates( $metadatum_id );

		return new \WP_REST_Response(
			array(
				'count'      => count( $duplicates ),
				'duplicates' => $duplicates,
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
