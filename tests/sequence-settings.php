<?php
/**
 * Run on a disposable site with wp --user=<admin> eval-file tests/sequence-settings.php
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use Bauhaus\ExtraMetadataForTainacan\Sequential\Number_Assigner;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Wpdb_Sequence_Store;
use Tainacan\Entities\Collection;

defined( 'WP_CLI' ) && WP_CLI || exit;

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	$collection = wp_insert_post( array(
		'post_type'   => Collection::get_post_type(),
		'post_title'  => 'Sequence settings',
		'post_status' => 'publish',
	) );
	$route = '/' . TAINACAN_REST_NAMESPACE . "/collection/$collection/metadata";
	$request = static function ( $body, $id = null ) use ( $route ) {
		$request = new WP_REST_Request( $id ? 'PUT' : 'POST', $id ? "$route/$id" : $route );
		$request->set_body( wp_json_encode( $body ) );
		return rest_do_request( $request );
	};
	$create = static function ( $type, $options = array() ) use ( $request ) {
		$response = $request( array(
			'name'                  => 'Test ' . $type,
			'status'                => 'publish',
			'metadata_type'         => $type,
			'metadata_type_options' => $options,
		) );
		if ( 201 !== $response->get_status() ) {
			throw new RuntimeException( wp_json_encode( $response->get_data() ) );
		}
		return $response->get_data()['id'];
	};
	$parent = $create( Tainacan\Metadata_Types\Compound::class );
	$field  = $create( Number_Assigner::METADATA_TYPE, array( 'digits' => '64', 'start' => '0' ) );

	$failures = array();
	$reject = static function ( $response, $key ) use ( &$failures ) {
		if ( 400 !== $response->get_status() || empty( $response->get_data()['errors'][0]['metadata_type_options'][ $key ] ) ) {
			$failures[] = "Expected a $key validation error, got " . $response->get_status();
		}
	};
	$reject( $request( array(
		'name'          => 'Sequential ID',
		'metadata_type' => Number_Assigner::METADATA_TYPE,
		'status'        => 'auto-draft',
		'parent'        => $parent,
	) ), 'parent' );
	$reject( $request( array( 'parent' => $parent ), $field ), 'parent' );
	$invalid = array(
		'digits' => array( 0, 65, '1e3', array() ),
		'start'  => array( -1, 1.5, 'abc', true, PHP_INT_MAX . '0' ),
		'prefix' => array( ' A', "A\nB", array(), false, str_repeat( '界', 65 ) ),
		'suffix' => array( 'Z ', "\u{202e}", true, null, str_repeat( '📚', 65 ) ),
	);
	foreach ( $invalid as $key => $values ) {
		foreach ( $values as $value ) {
			$reject( $request( array( 'metadata_type_options' => array( $key => $value ) ), $field ), $key );
		}
	}

	$limited = $create( Number_Assigner::METADATA_TYPE, array( 'start' => (string) PHP_INT_MAX ) );
	$store   = new Wpdb_Sequence_Store();
	$preview = static function () use ( $limited ) {
		return rest_do_request( "/bauhaus-extra-metadata/v1/sequential-id/$limited/preview" );
	};
	if ( (string) PHP_INT_MAX !== ( $preview()->get_data()['next'] ?? null ) ) {
		$failures[] = 'The last integer should be available.';
	}
	foreach ( array( PHP_INT_MAX, PHP_INT_MAX . '0', 'broken', -1 ) as $counter ) {
		update_option( "bemft_seqid_hw_$limited", $counter );
		if ( 409 !== $preview()->get_status() ) {
			$failures[] = "Unexpected preview with counter $counter.";
		}
	}
	update_option( "bemft_seqid_pool_$limited", array( '0', '00004', PHP_INT_MAX . '0', -1, 'invalid' ) );
	if ( array( 0, 4 ) !== $store->read_freed_numbers( $limited ) ) {
		$failures[] = 'Invalid pool entries must be ignored.';
	}

	$legacy = $create( Number_Assigner::METADATA_TYPE );
	update_post_meta( $legacy, 'metadata_type_options', array( 'prefix' => str_repeat( 'x', 65 ) ) );
	if ( 'bemft_sequence_invalid_format' !== ( rest_do_request( "/bauhaus-extra-metadata/v1/sequential-id/$legacy/preview" )->get_data()['code'] ?? null ) ) {
		$failures[] = 'Invalid legacy format should block the preview.';
	}

	$prefix = 'Nº A&B %20 <b>\\';
	$suffix = '</b> &lt;';
	$text = $create( Number_Assigner::METADATA_TYPE, array( 'prefix' => $prefix, 'suffix' => $suffix, 'strategy' => 'gap' ) );
	$get = new WP_REST_Request( 'GET', "$route/$text" );
	$get->set_query_params( array( 'context' => 'edit', 'include_options_as_html' => 'yes' ) );
	$summary = rest_do_request( $get )->get_data()['options_as_html'];
	if ( false === strpos( $summary, 'Nº A&amp;B %20 &lt;b&gt;' ) || false === strpos( $summary, '&lt;/b&gt; &amp;lt;' ) ) {
		$failures[] = "Unexpected options HTML: $summary";
	}
	$base = "/bauhaus-extra-metadata/v1/sequential-id/$text";
	$literal = $prefix . '00001' . $suffix;
	if ( $literal !== rest_do_request( "$base/preview" )->get_data()['next'] ) {
		$failures[] = 'Preview changed the literal ID.';
	}

	// A blocked sequence must not interrupt assignment to a healthy one.
	$entity = new Collection( $collection );
	$entity->register_collection_item_post_type();
	$item = wp_insert_post( array(
		'post_type'   => $entity->get_db_identifier(),
		'post_title'  => 'Exhaustion test',
		'post_status' => 'publish',
		'meta_input'  => array( 'collection_id' => $collection ),
	) );
	$save = new WP_REST_Request( 'PUT', '/' . TAINACAN_REST_NAMESPACE . "/items/$item" );
	$save->set_param( 'context', 'edit' );
	$save->set_body( wp_json_encode( array( 'status' => 'publish' ) ) );
	$result = rest_do_request( $save );
	if ( 200 !== $result->get_status() || ! isset( $result->get_data()['bemft_sequence_exhausted'][ $limited ] ) ) {
		$failures[] = 'Missing exhaustion notice on item save.';
	}
	if ( ! isset( $result->get_data()['bemft_sequence_invalid_format'][ $legacy ] ) || '' !== get_post_meta( $item, $legacy, true ) ) {
		$failures[] = 'Invalid legacy settings should be reported without assigning an ID.';
	}
	if ( '' !== get_post_meta( $item, $limited, true ) || '-1' !== (string) get_option( "bemft_seqid_hw_$limited" ) ) {
		$failures[] = 'Invalid counter or item was overwritten.';
	}
	if ( str_repeat( '0', 64 ) !== get_post_meta( $item, $field, true ) ) {
		$failures[] = 'Expected zero in the healthy field.';
	}

	$path = '/' . TAINACAN_REST_NAMESPACE . "/item/$item/metadata/$text";
	$data = rest_do_request( $path )->get_data();
	if ( $literal !== $data['value'] || $literal !== $data['value_as_string'] || 'Nº A&amp;B %20 &lt;b&gt;\\00001&lt;/b&gt; &amp;lt;' !== $data['value_as_html'] ) {
		$failures[] = 'Unexpected item representation: ' . wp_json_encode( array_intersect_key( $data, array_flip( array( 'value', 'value_as_string', 'value_as_html' ) ) ) );
	}
	$check = new WP_REST_Request( 'GET', "$base/duplicates" );
	$check->set_query_params( array( 'value' => $literal ) );
	if ( 1 !== rest_do_request( $check )->get_data()['other_items'] ) {
		$failures[] = 'Could not find a literal ID.';
	}
	$put = new WP_REST_Request( 'PUT', $path );
	$put->set_body( wp_json_encode( array( 'values' => array( $literal ) ) ) );
	if ( $literal !== rest_do_request( $put )->get_data()['value'] ) {
		$failures[] = 'Saving a literal ID changed its value.';
	}
	foreach ( array( 0, false ) as $high_water ) {
		if ( false === $high_water ) {
			delete_option( "bemft_seqid_hw_$text" );
		} else {
			update_option( "bemft_seqid_hw_$text", $high_water );
		}
		if ( $prefix . '00002' . $suffix !== rest_do_request( "$base/preview" )->get_data()['next'] ) {
			$failures[] = 'Collision detection or seeding missed a literal ID.';
		}
	}
	update_option( "bemft_seqid_hw_$text", 1 );
	wp_delete_post( $item, true );
	if ( array( 1 ) !== $store->read_freed_numbers( $text ) ) {
		$failures[] = 'Deleting a literal ID did not free its number.';
	}
	if ( $failures ) {
		throw new RuntimeException( implode( "\n", $failures ) );
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
}
WP_CLI::success( 'Sequential ID settings checks passed.' );
