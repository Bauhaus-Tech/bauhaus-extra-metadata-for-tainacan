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
	foreach ( array( 'digits' => array( 0, 65, '1e3', array() ), 'start' => array( -1, 1.5, 'abc', true, PHP_INT_MAX . '0' ) ) as $key => $values ) {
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
	if ( '' !== get_post_meta( $item, $limited, true ) || '-1' !== (string) get_option( "bemft_seqid_hw_$limited" ) ) {
		$failures[] = 'Invalid counter or item was overwritten.';
	}
	if ( str_repeat( '0', 64 ) !== get_post_meta( $item, $field, true ) ) {
		$failures[] = 'Expected zero in the healthy field.';
	}
	if ( $failures ) {
		throw new RuntimeException( implode( "\n", $failures ) );
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
}
WP_CLI::success( 'Sequential ID settings checks passed.' );
