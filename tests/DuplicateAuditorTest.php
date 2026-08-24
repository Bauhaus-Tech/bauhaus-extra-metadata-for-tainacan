<?php
/**
 * Unit tests for Duplicate_Auditor: grouping of stored values into duplicates
 * and the per-value "taken by another item" probe, using a canned $wpdb fake.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Duplicate_Auditor;

class DuplicateAuditorTest extends TestCase {

	/** @var Bemft_Fake_Wpdb */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb          = new Bemft_Fake_Wpdb();
		$GLOBALS['wpdb']     = $this->wpdb;
	}

	public function test_no_rows_means_no_duplicates() {
		$this->wpdb->results['get_results'] = array();

		$auditor = new Duplicate_Auditor();

		$this->assertSame( array(), $auditor->find_duplicates( 55 ) );
		$this->assertSame( 0, $auditor->count_duplicates( 55 ) );
	}

	public function test_groups_values_held_by_more_than_one_item() {
		// Rows as the DB returns them: value + post id.
		$this->wpdb->results['get_results'] = array(
			array( 'meta_value' => 'AB0001', 'post_id' => 10 ),
			array( 'meta_value' => 'AB0001', 'post_id' => 20 ),
			array( 'meta_value' => 'AB0001', 'post_id' => 30 ),
			array( 'meta_value' => 'AB0002', 'post_id' => 40 ),
			array( 'meta_value' => 'AB0004', 'post_id' => 50 ),
			array( 'meta_value' => 'AB0004', 'post_id' => 60 ),
		);

		$auditor = new Duplicate_Auditor();

		$this->assertSame(
			array(
				'AB0001' => array( 10, 20, 30 ),
				'AB0004' => array( 50, 60 ),
			),
			$auditor->find_duplicates( 55 ),
			'single-holder values are not reported; item IDs keep row order'
		);
		$this->assertSame( 2, $auditor->count_duplicates( 55 ) );
	}

	public function test_ignores_empty_values() {
		$this->wpdb->results['get_results'] = array(
			array( 'meta_value' => '', 'post_id' => 10 ),
			array( 'meta_value' => '', 'post_id' => 20 ),
		);

		$auditor = new Duplicate_Auditor();

		$this->assertSame( array(), $auditor->find_duplicates( 55 ), 'empty strings are unassigned items, not duplicates' );
	}

	public function test_others_with_value_counts_other_items_only() {
		$auditor = new Duplicate_Auditor();

		$this->wpdb->results['get_var'] = '2';
		$this->assertSame( 2, $auditor->others_with_value( 55, 'AB0001', 10 ) );

		$this->wpdb->results['get_var'] = null;
		$this->assertSame( 0, $auditor->others_with_value( 55, 'AB0001', 10 ), 'missing count is treated as none' );
	}
}
