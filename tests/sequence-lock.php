<?php
/**
 * Run on a disposable site with wp --user=<admin> eval-file tests/sequence-lock.php [reject]
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use Bauhaus\ExtraMetadataForTainacan\Sequential\Number_Assigner;
use Tainacan\Entities\Collection;
use Tainacan\Entities\Metadatum;

defined( 'WP_CLI' ) && WP_CLI || exit;

global $wpdb;
$reject = 'reject' === ( $args[0] ?? '' );
$log     = wp_tempnam( 'bemft-lock' );
$old_log = ini_set( 'error_log', $log );
$other   = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$wpdb->query( 'START TRANSACTION' );
try {
	$post = static function ( $type, $meta = array(), $title = 'Sequence lock test' ) {
		return wp_insert_post( array(
			'post_title'  => $title,
			'post_status' => 'publish',
			'post_type'   => $type,
			'meta_input'  => wp_slash( $meta ),
		) );
	};
	$collection = new Collection( $post( Collection::get_post_type() ) );
	$collection->register_collection_item_post_type();
	$scope = array( 'collection_id' => $collection->get_id() );
	$field = static function ( $name ) use ( $post, $scope, $reject ) {
		return $post( Metadatum::get_post_type(), $scope + array(
			'metadata_type'         => Number_Assigner::METADATA_TYPE,
			'metadata_type_options' => array( 'duplicate_policy' => $reject ? 'reject' : 'allow' ),
		), $name );
	};
	$blocked = array(
		$field( 'Accession number' ) => 'Accession number',
		$field( 'Inventory "ID"' )   => 'Inventory "ID"',
	);
	$available = $field( 'Registration number' );
	$item = $post( $collection->get_db_identifier(), $scope );
	$save = static function () use ( &$item ) {
		$request = new WP_REST_Request( 'PUT', '/' . TAINACAN_REST_NAMESPACE . "/items/$item" );
		$request->set_param( 'context', 'edit' );
		$request->set_body( wp_json_encode( array( 'status' => 'publish' ) ) );
		$response = rest_do_request( $request );
		if ( 200 !== $response->get_status() ) {
			throw new RuntimeException( 'Expected a successful item save, got ' . $response->get_status() );
		}
		return $response->get_data()['bemft_sequence_lock_errors'] ?? array();
	};

	foreach ( $blocked as $id => $name ) {
		if ( 1 !== (int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', "bemft_seqid_$id" ) ) ) {
			throw new RuntimeException( 'Could not acquire test lock.' );
		}
	}
	if ( $reject ) {
		$empty_item = $item;
		$item = $post( $collection->get_db_identifier(), $scope );
		foreach ( array_merge( array_keys( $blocked ), array( $available ) ) as $id ) {
			update_post_meta( $item, $id, 'Existing' );
		}
		$start = microtime( true );
		if ( $save() || microtime( true ) - $start > 0.8 ) {
			throw new RuntimeException( 'Unchanged Sequential IDs blocked an item save.' );
		}
		$item = $empty_item;
	}
	$start = microtime( true );
	$errors = $save();
	$elapsed = microtime( true ) - $start;
	$other->close();
	if ( $elapsed < 0.9 || $elapsed > 1.8 ) {
		throw new RuntimeException( "Expected one shared second of waiting, got $elapsed seconds." );
	}
	if ( $errors != $blocked || '00001' !== get_post_meta( $item, $available, true ) ) {
		throw new RuntimeException( 'Expected both blocked names and an ID for the available field. Got ' . wp_json_encode( $errors ) );
	}
	foreach ( $blocked as $id => $name ) {
		if ( '' !== get_post_meta( $item, $id, true ) || false !== get_option( "bemft_seqid_hw_$id" ) ) {
			throw new RuntimeException( 'Issued a number without a lock.' );
		}
	}

	// A database error on one field must leave the other fields alone.
	$id = array_key_first( $blocked );
	$fail = static function ( $query ) use ( $id ) {
		return 0 === strpos( $query, "SELECT GET_LOCK('bemft_seqid_$id'" ) ? 'SELECT NULL' : $query;
	};
	add_filter( 'query', $fail );
	try {
		if ( $save() !== array( $id => $blocked[ $id ] ) ) {
			throw new RuntimeException( 'Expected only the failed field name.' );
		}
	} finally {
		remove_filter( 'query', $fail );
	}
	if ( $save() ) {
		throw new RuntimeException( 'Unexpected error on retry.' );
	}
	foreach ( array_merge( array_keys( $blocked ), array( $available ) ) as $field_id ) {
		if ( array( '00001' ) !== get_post_meta( $item, $field_id ) ) {
			throw new RuntimeException( 'Expected one ID per field after retry.' );
		}
	}

	$events = array();
	foreach ( file( $log ) as $line ) {
		$prefix = '[bauhaus-extra-metadata][sequential-id] ';
		$pos = strpos( $line, $prefix );
		if ( false !== $pos ) {
			$event = json_decode( substr( $line, $pos + strlen( $prefix ) ), true, 512, JSON_THROW_ON_ERROR );
			if ( $item !== $event['item_id'] || $blocked[ $event['metadatum_id'] ] !== $event['metadatum_name'] ) {
				throw new RuntimeException( 'Incorrect item or metadata name in log.' );
			}
			$events[] = $event['reason'];
		}
	}
	$expected = WP_DEBUG ? array( 'timeout', 'timeout', 'error' ) : array();
	if ( $events !== $expected ) {
		throw new RuntimeException( 'Unexpected log entries ' . wp_json_encode( $events ) );
	}
	if ( $reject ) {
		// Fail only the Reject lookup inside automatic assignment.
		$item = $post( $collection->get_db_identifier(), $scope );
		$fail_lookup = static function ( $query ) use ( $available ) {
			if ( false !== strpos( $query, "meta_key = '$available' AND meta_value =" ) && false !== strpos( $query, 'post_id !=' ) ) {
				throw new RuntimeException( 'Sensitive diagnostic' );
			}
			return $query;
		};
		add_filter( 'query', $fail_lookup );
		try {
			if ( $save() !== array( $available => 'Registration number' ) ) {
				throw new RuntimeException( 'Missing editor notification for a failed assignment.' );
			}
		} finally {
			remove_filter( 'query', $fail_lookup );
		}
		if ( '' !== get_post_meta( $item, $available, true ) || 1 !== (int) get_option( "bemft_seqid_hw_$available" ) ) {
			throw new RuntimeException( 'Failed assignment consumed a number.' );
		}
		$messages = file_get_contents( $log );
		if ( false !== strpos( $messages, 'Sensitive diagnostic' ) || substr_count( $messages, '"event":"assignment_failed"' ) !== ( WP_DEBUG ? 1 : 0 ) ) {
			throw new RuntimeException( 'Expected a single safe assignment diagnostic when debugging.' );
		}
		if ( $save() || '00002' !== get_post_meta( $item, $available, true ) ) {
			throw new RuntimeException( 'Failed assignment could not be retried.' );
		}

		// WordPress can decline the write after validation succeeds.
		$item = $post( $collection->get_db_identifier(), $scope );
		$deny = static function ( $check, $post_id, $key ) use ( $item, $available ) {
			return $item === $post_id && (int) $key === $available ? false : $check;
		};
		add_filter( 'update_post_metadata', $deny, 10, 3 );
		try {
			if ( $save() !== array( $available => 'Registration number' ) || 2 !== (int) get_option( "bemft_seqid_hw_$available" ) ) {
				throw new RuntimeException( 'A declined WordPress write was reported as successful.' );
			}
		} finally {
			remove_filter( 'update_post_metadata', $deny );
		}
		if ( $save() || '00003' !== get_post_meta( $item, $available, true ) ) {
			throw new RuntimeException( 'Could not retry a declined WordPress write.' );
		}
	}
} finally {
	$other->close();
	$wpdb->query( 'ROLLBACK' );
	ini_set( 'error_log', $old_log );
	wp_delete_file( $log );
}
WP_CLI::success( "Two blocked fields in $elapsed seconds. Reporting and retry passed." );
