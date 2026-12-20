<?php
/**
 * Sequence lock regression tests.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use Bauhaus\ExtraMetadataForTainacan\Sequential\Wpdb_Sequence_Store;
use PHPUnit\Framework\TestCase;

/**
 * @backupGlobals enabled
 */
class WpdbSequenceStoreTest extends TestCase {

	public static function lock_results() {
		return array(
			'timeout'         => array( '0', 'timeout' ),
			'database error'  => array( null, 'error' ),
			'string success'  => array( '1', null ),
			'integer success' => array( 1, null ),
		);
	}

	/**
	 * @dataProvider lock_results
	 */
	public function test_only_an_acquired_lock_allows_writes_and_release( $result, $error ) {
		global $wpdb;
		$wpdb = new class() extends Bemft_Fake_Wpdb {
			public $queries = array();

			public function get_var( $query = null ) {
				$this->queries[] = $query;
				return parent::get_var( $query );
			}
		};
		$wpdb->results['get_var'] = $result;
		$writes = 0;
		$value  = ( new Wpdb_Sequence_Store() )->run_locked(
			'seqid_55',
			static function () use ( &$writes ) {
				return ++$writes;
			}
		);

		$this->assertStringContainsString( 'GET_LOCK', $wpdb->queries[0] );
		if ( null !== $error ) {
			$this->assertSame( 0, $writes );
			$this->assertCount( 1, $wpdb->queries );
			$this->assertInstanceOf( WP_Error::class, $value );
			$this->assertSame( $error, $value->get_error_code() );
			return;
		}
		$this->assertSame( 1, $writes );
		$this->assertSame( 1, $value );
		$this->assertCount( 2, $wpdb->queries );
		$this->assertStringContainsString( 'RELEASE_LOCK', $wpdb->queries[1] );
	}
}
