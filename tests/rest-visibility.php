<?php
/**
 * Integration test on a disposable site with Tainacan and this plugin active.
 * Run with wp --user=<admin> eval-file tests/rest-visibility.php
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use Bauhaus\ExtraMetadataForTainacan\Sequential\Number_Assigner;
use Tainacan\Entities\Collection;
use Tainacan\Entities\Metadatum;
use Tainacan\Entities\Metadata_Section;

defined( 'WP_CLI' ) && WP_CLI || exit;

global $wpdb;
$admin = get_current_user_id();
$failures = array();
$check = static function ( $label, $expected, $actual ) use ( &$failures ) {
	if ( $expected !== $actual ) {
		$failures[] = $label . ' expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual );
	}
};
$request = static function ( $field, $route, $params = array() ) {
	$get = new WP_REST_Request( 'GET', "/bauhaus-extra-metadata/v1/sequential-id/$field/$route" );
	$get->set_query_params( $params );
	return rest_do_request( $get );
};
$post = static function ( $type, $status, $meta = array() ) {
	return wp_insert_post( array(
		'post_title'  => 'Sequential ID visibility test',
		'post_type'   => $type,
		'post_status' => $status,
		'meta_input'  => wp_slash( $meta ),
	) );
};
$field = static function ( $scope, $status = 'publish' ) use ( $post ) {
	return $post( Metadatum::get_post_type(), $status, array(
		'collection_id' => $scope,
		'metadata_type' => Number_Assigner::METADATA_TYPE,
	) );
};

$wpdb->query( 'START TRANSACTION' );
try {
	$public = new Collection( $post( Collection::get_post_type(), 'publish' ) );
	$private = new Collection( $post( Collection::get_post_type(), 'private' ) );
	$public->register_collection_item_post_type();
	$private->register_collection_item_post_type();
	$local = $field( $public->get_id() );
	$hidden = $field( $private->get_id() );
	$unscoped = $field( 'unknown' );
	$restricted = $field( $public->get_id(), 'private' );
	$section = $post( Metadata_Section::get_post_type(), 'private', array( 'collection_id' => $public->get_id() ) );
	$section_field = $field( $public->get_id() );
	update_post_meta( $section_field, 'metadata_section_id', $section );
	$repository = $field( 'default' );
	$private_repository = $field( 'default', 'private' );

	$item = static function ( $collection, $status, $value ) use ( $post, $local, $repository ) {
		return $post( $collection->get_db_identifier(), $status, array(
			'collection_id' => $collection->get_id(),
			$local          => $value,
			$repository     => $value,
		) );
	};
	$one = $item( $public, 'publish', 'A' );
	$secret = $item( $public, 'private', 'A' );
	$two = $item( $public, 'publish', 'A' );
	$single = $item( $public, 'publish', 'B' );
	$item( $public, 'private', 'B' );
	$private_item = $item( $private, 'publish', 'A' );

	$user = wp_set_current_user( wp_create_user( 'bemft-' . wp_generate_uuid4(), wp_generate_password() ) );
	$user->set_role( 'subscriber' );
	$user->add_cap( 'edit_posts' );
	foreach ( array( 'preview', 'duplicates' ) as $route ) {
		foreach ( array( $local, $hidden, $repository ) as $id ) {
			$check( "WordPress edit_posts only, $route/$id", 403, $request( $id, $route )->get_status() );
		}
	}

	$user->remove_cap( 'edit_posts' );
	$user->add_cap( 'tnc_col_' . $public->get_id() . '_edit_items' );
	$user->add_cap( 'tnc_col_' . $private->get_id() . '_edit_items' );
	$user->add_cap( 'tnc_rep_edit_metadata' );
	foreach ( array( 'preview', 'duplicates' ) as $route ) {
		foreach ( array( $hidden, $unscoped, $restricted, $section_field, $private_repository ) as $id ) {
			$check( "Unreadable field or collection, $route/$id", 403, $request( $id, $route )->get_status() );
		}
		foreach ( array( $local, $repository ) as $id ) {
			$check( "Tainacan editor, $route/$id", 200, $request( $id, $route )->get_status() );
		}
	}
	foreach ( array( $local, $repository ) as $id ) {
		$report = $request( $id, 'duplicates' )->get_data();
		$check( "Readable groups for $id", array( 'count' => 1, 'duplicates' => array( 'A' => array( $one, $two ) ) ), $report );
		$probe = $request( $id, 'duplicates', array( 'value' => 'A', 'exclude_item' => $one ) )->get_data();
		$check( "Readable matches for $id", 1, $probe['other_items'] ?? null );
		$probe = $request( $id, 'duplicates', array( 'value' => 'B', 'exclude_item' => $single ) )->get_data();
		$check( "Only hidden matches for $id", 0, $probe['other_items'] ?? null );
	}
	$user->add_cap( 'tnc_col_' . $public->get_id() . '_read_private_items' );
	$report = $request( $local, 'duplicates' )->get_data();
	$check( 'Authorized private item', array( $one, $secret, $two ), $report['duplicates']['A'] ?? null );

	// The repository field spans collections. A stray local key in another collection does not.
	$user->add_cap( 'tnc_rep_read_private_collections' );
	foreach ( array( 'preview', 'duplicates' ) as $route ) {
		$check( "Authorized private collection, $route", 200, $request( $hidden, $route )->get_status() );
	}
	$report = $request( $repository, 'duplicates' )->get_data();
	$check( 'Readable second collection', array( $one, $secret, $two, $private_item ), $report['duplicates']['A'] ?? null );
	$report = $request( $local, 'duplicates' )->get_data();
	$check( 'Field outside its collection', array( $one, $secret, $two ), $report['duplicates']['A'] ?? null );
} finally {
	wp_set_current_user( $admin );
	$wpdb->query( 'ROLLBACK' );
}
if ( $failures ) {
	WP_CLI::error( implode( "\n", $failures ) );
}
WP_CLI::success( 'Sequential ID REST visibility checks passed.' );
