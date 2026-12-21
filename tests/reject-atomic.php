<?php
/**
 * Run on a disposable site with wp --user=<admin> eval-file tests/reject-atomic.php.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use Bauhaus\ExtraMetadataForTainacan\Sequential\Number_Assigner;
use Tainacan\Entities\Collection;
use Tainacan\Entities\Item;
use Tainacan\Entities\Item_Metadata_Entity;
use Tainacan\Entities\Metadatum;
use Tainacan\Importer\CSV;
use Tainacan\Repositories\Item_Metadata;

defined( 'WP_CLI' ) && WP_CLI || exit;

$save = static function ( $item, $field, $value ) {
	$request = new WP_REST_Request( 'PUT', '/' . TAINACAN_REST_NAMESPACE . "/item/$item/metadata/$field" );
	$request->set_body( wp_json_encode( array( 'values' => array( $value ) ) ) );
	return rest_do_request( $request )->get_status();
};

global $wpdb;
if ( count( $args ) === 3 ) {
	$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
	$wpdb->suppress_errors();
	echo $save( ...$args );
	return;
}

$posts    = array();
$failures = array();
$field    = 0;

$post = static function ( $type, $meta = array() ) use ( &$posts ) {
	$id = wp_insert_post( array(
		'post_title'  => 'Atomic Reject test',
		'post_status' => 'publish',
		'post_type'   => $type,
		'meta_input'  => wp_slash( $meta ),
	), true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$posts[] = $id;
	return $id;
};

try {
	$collection = new Collection( $post( Collection::get_post_type() ) );
	$collection->register_collection_item_post_type();
	$scope = array( 'collection_id' => $collection->get_id() );
	$field = $post( Metadatum::get_post_type(), $scope + array(
		'metadata_type'         => Number_Assigner::METADATA_TYPE,
		'metadata_type_options' => array( 'duplicate_policy' => 'reject', 'prefix' => '<N&>', 'suffix' => '&lt;' ),
	) );
	$first  = $post( $collection->get_db_identifier(), $scope );
	$second = $post( $collection->get_db_identifier(), $scope );

	$competing_save = static function ( $value ) use ( $second, $field ) {
		$command = array( PHP_BINARY, $_SERVER['argv'][0], '--allow-root', '--path=' . ABSPATH, '--user=' . get_current_user_id(), 'eval-file', __FILE__, (string) $second, (string) $field, $value );
		$worker = proc_open( $command, array( 1 => array( 'pipe', 'w' ) ), $pipes );
		$status = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		if ( 0 !== proc_close( $worker ) || ! ctype_digit( $status ) ) {
			throw new RuntimeException( 'REST worker failed.' );
		}
		wp_cache_delete( $second, 'post_meta' );
		return (int) $status;
	};
	$stored = static function ( $item ) use ( $field ) {
		return get_post_meta( $item, $field, true );
	};

	// Pause the first REST write after validation, while the other DB session tries the same ID.
	$competing_status = null;
	$before_write = static function ( $entity ) use ( $first, $field, $competing_save, &$competing_status ) {
		if ( $first === (int) $entity->get_item()->get_id() && $field === (int) $entity->get_metadatum()->get_id() ) {
			$competing_status = $competing_save( 'REST-1' );
		}
	};
	add_action( 'tainacan-pre-insert-Item_Metadata_Entity', $before_write );
	try {
		$status = $save( $first, $field, 'REST-1' );
	} finally {
		remove_action( 'tainacan-pre-insert-Item_Metadata_Entity', $before_write );
	}
	if ( 200 !== $status || 400 !== $competing_status || 'REST-1' !== $stored( $first ) || '' !== $stored( $second ) ) {
		$failures[] = "REST vs. REST returned $status and $competing_status (expected 200 and 400).";
	}

	$csv = new CSV();
	$csv->set_collections( array( array( 'id' => $collection->get_id(), 'mapping' => array( $field => 'ID' ) ) ) );
	$import = static function ( $value ) use ( $csv, &$posts ) {
		$item = $csv->insert( array( 'ID' => $value ), 0 );
		if ( ! $item ) {
			throw new RuntimeException( 'CSV failed to return the imported item.' );
		}
		$posts[] = (int) $item->get_id();
		return $item->get_id();
	};

	// The repository has finished writing, but the CSV row is still uncommitted.
	$competing_status = null;
	$before_commit = static function ( $sql ) use ( $competing_save, &$competing_status ) {
		if ( 'COMMIT;' === $sql && null === $competing_status ) {
			$competing_status = $competing_save( 'CSV-1' );
		}
		return $sql;
	};
	add_filter( 'query', $before_commit );
	try {
		$imported = $import( 'CSV-1' );
	} finally {
		remove_filter( 'query', $before_commit );
	}
	if ( 'CSV-1' !== $stored( $imported ) || 400 !== $competing_status || 'CSV-1' === $stored( $second ) ) {
		$failures[] = "CSV vs. REST before commit returned REST $competing_status (expected 400 and one stored ID).";
	}

	// Establish a CSV snapshot before another session commits the candidate.
	$competing_status = null;
	$in_row = false;
	$before_check = static function ( $sql ) use ( $field, $competing_save, &$in_row, &$competing_status ) {
		global $wpdb;
		if ( 'SET autocommit = 0;' === $sql ) {
			$in_row = true;
		}
		if ( $in_row && null === $competing_status && 0 === strpos( $sql, "SELECT GET_LOCK('bemft_seqid_$field'" ) ) {
			$in_row = false;
			$wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", (string) $field ) );
			$competing_status = $competing_save( 'CSV-2' );
		}
		return $sql;
	};
	add_filter( 'query', $before_check );
	try {
		$imported = $import( 'CSV-2' );
	} finally {
		remove_filter( 'query', $before_check );
	}
	$duplicate_error = __( 'This Sequential ID is unavailable.', 'bauhaus-extra-metadata-for-tainacan' );
	if ( 200 !== $competing_status || 'CSV-2' !== $stored( $second ) || 'CSV-2' === $stored( $imported )
		|| false === strpos( wp_json_encode( $csv->get_error_log() ), $duplicate_error ) ) {
		$failures[] = 'The CSV importer must reject IDs committed after its transaction snapshot.';
	}
	if ( 200 !== $save( $first, $field, 'REST-1' ) || 400 !== $save( $first, $field, 'CSV-2' ) || 'REST-1' !== $stored( $first ) ) {
		$failures[] = 'Saving the same ID again must succeed and a rejected update must preserve it.';
	}

	// A repository caller may validate ahead of time. The intervening write must win.
	$pending = new Item_Metadata_Entity( new Item( $first ), new Metadatum( $field ) );
	$pending->set_value( 'Pending' );
	if ( ! $pending->validate() || 200 !== $competing_save( 'Pending' ) ) {
		$failures[] = 'Validation alone reserved the field.';
	} else {
		try {
			Item_Metadata::get_instance()->insert( $pending );
			$failures[] = 'A stale validation was accepted.';
		} catch ( RuntimeException $error ) {
			if ( 'REST-1' !== $stored( $first ) ) {
				$failures[] = 'A stale write changed the stored value.';
			}
		}
	}

	$literal = '<N&>00042&lt;';
	$imported = $import( $literal );
	if ( '&lt;N&amp;&gt;00042&amp;lt;' !== $stored( $imported ) || 400 !== $save( $second, $field, $literal ) ) {
		$failures[] = 'REST must reject the same literal ID that CSV stored.';
	}

	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	try {
		if ( 1 !== (int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', "bemft_seqid_$field" ) ) ) {
			throw new RuntimeException( 'A rejected write retained its lock.' );
		}
		$start = microtime( true );
		$blocked = $import( 'Busy' );
		$elapsed = microtime( true ) - $start;
		if ( $elapsed > 1.8 || 'Busy' === $stored( $blocked ) || false === strpos( wp_json_encode( $csv->get_error_log() ), __( 'Numbering is busy. Please retry this update shortly.', 'bauhaus-extra-metadata-for-tainacan' ) ) ) {
			$failures[] = "Expected one shared CSV wait and retry instructions, got $elapsed seconds.";
		}
	} finally {
		$other->close();
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	$wpdb->query( 'SET autocommit = 1' );
	foreach ( array_reverse( $posts ) as $id ) {
		wp_delete_post( $id, true );
	}
	if ( $field ) {
		delete_option( "bemft_seqid_hw_$field" );
	}
}

if ( $failures ) {
	WP_CLI::error( implode( "\n", $failures ) );
}
WP_CLI::success( 'Reject protected the REST write, CSV commit and CSV snapshot.' );
