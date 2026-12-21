<?php
/**
 * Unit tests for Number_Assigner's assignment orchestration (idempotency,
 * seeding, never-reuse, gap-filling), using an in-memory Sequence_Store.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Store;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Options;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Number_Assigner;

/**
 * In-memory Sequence_Store for testing the assigner.
 */
class Fake_Sequence_Store implements Sequence_Store {

	/** @var array item_id => [metadatum_id => value] */
	public $assigned = array();
	/** @var array metadatum_id => int[] */
	public $used = array();
	/** @var array metadatum_id => int */
	public $high_water = array();
	/** @var array metadatum_id => int[] (sorted ascending) */
	public $freed = array();
	/** @var array metadatum_id => [formatted value => true] reported as in use */
	public $in_use_values = array();
	/** @var array metadatum_id => ["item_id|value" => true] values held by other items */
	public $used_by_other = array();
	/** @var int */
	public $lock_calls = 0;

	public function used_numbers( $metadatum_id, Sequence_Options $options ) {
		return isset( $this->used[ $metadatum_id ] ) ? $this->used[ $metadatum_id ] : array();
	}
	public function read_high_water( $metadatum_id ) {
		return isset( $this->high_water[ $metadatum_id ] ) ? $this->high_water[ $metadatum_id ] : null;
	}
	public function write_high_water( $metadatum_id, $value ) {
		$this->high_water[ $metadatum_id ] = (int) $value;
	}
	public function read_freed_numbers( $metadatum_id ) {
		return isset( $this->freed[ $metadatum_id ] ) ? $this->freed[ $metadatum_id ] : array();
	}
	public function write_freed_numbers( $metadatum_id, array $numbers ) {
		$this->freed[ $metadatum_id ] = array_values( array_map( 'intval', $numbers ) );
	}
	public function number_in_use( $metadatum_id, $value ) {
		return isset( $this->in_use_values[ $metadatum_id ][ $value ] );
	}
	public function used_by_other( $metadatum_id, $value, $exclude_item_id ) {
		return isset( $this->used_by_other[ $metadatum_id ][ $exclude_item_id . '|' . $value ] );
	}
	public function stored_value( $item_id, $metadatum_id ) {
		return isset( $this->assigned[ $item_id ][ $metadatum_id ] ) ? $this->assigned[ $item_id ][ $metadatum_id ] : null;
	}
	public function assign( $item_id, $metadatum_id, $value ) {
		$this->assigned[ $item_id ][ $metadatum_id ] = $value;
		return true;
	}
	public function run_locked( $key, callable $callback, &$wait_seconds = null ) {
		++$this->lock_calls;
		return $callback();
	}
}

class NumberAssignerTest extends TestCase {

	public function test_invalid_saved_affixes_cannot_issue_a_different_id_or_consume_a_number() {
		$store    = new Fake_Sequence_Store();
		$assigner = new Number_Assigner( $store );
		foreach ( array( array( 'prefix' => str_repeat( 'x', 65 ) ), array( 'suffix' => "Z\n" ), array( 'prefix' => array() ) ) as $settings ) {
			$options = $this->options( $settings );
			$this->assertNull( $assigner->preview( 55, $options ) );
			$this->assertNull( $assigner->assign( 101, 55, $options ) );
		}
		$this->assertSame( 0, $store->lock_calls );
		$this->assertSame( array(), $store->assigned );
		$this->assertSame( array(), $store->high_water );
	}

	public function test_failed_assignment_preserves_the_next_number_and_free_list() {
		$store = new class() extends Fake_Sequence_Store {
			public function assign( $item_id, $metadatum_id, $value ) {
				return new WP_Error( 'validation_failed', 'Rejected' );
			}
		};
		$store->high_water[55] = 7;
		$store->freed[55] = array( 3, 6 );
		$assigner = new Number_Assigner( $store );
		foreach ( array( 'increment', 'gap' ) as $strategy ) {
			$options = $this->options( array( 'strategy' => $strategy, 'duplicate_policy' => 'reject' ) );
			$this->assertNull( $assigner->assign( 101, 55, $options ) );
			$this->assertSame( 7, $store->high_water[55] );
			$this->assertSame( array( 3, 6 ), $store->freed[55] );
		}
	}

	private function options( array $overrides = array() ) {
		return Sequence_Options::from_array( $overrides );
	}

	public function test_sequential_assigns_and_increments_across_items() {
		$store    = new Fake_Sequence_Store();
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'start' => 1 ) );

		$this->assertSame( 1, $assigner->assign( 101, 55, $opts ) );
		$this->assertSame( 'AB0001', $store->assigned[101][55] );

		$this->assertSame( 2, $assigner->assign( 102, 55, $opts ) );
		$this->assertSame( 'AB0002', $store->assigned[102][55] );

		$this->assertSame( 2, $store->high_water[55] );
	}

	public function test_sequential_never_reuses_after_deletion() {
		$store            = new Fake_Sequence_Store();
		$store->high_water[55] = 7;      // seven issued
		$store->used[55]       = array( 1 ); // but only #1 still exists
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 8, $assigner->assign( 200, 55, $this->options() ), 'must not reuse a deleted number' );
	}

	public function test_sequential_seeds_high_water_from_existing_values() {
		$store          = new Fake_Sequence_Store();
		$store->used[55] = array( 3, 5 ); // pre-existing values, no counter yet
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 6, $assigner->assign( 300, 55, $this->options( array( 'start' => 1 ) ) ) );
		$this->assertSame( 6, $store->high_water[55] );
	}

	public function test_gap_filling_seeds_state_from_existing_values_then_pops_holes() {
		$store          = new Fake_Sequence_Store();
		$store->used[55] = array( 1, 4 ); // pre-existing values: #2 and #3 are holes.
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'start' => 1, 'strategy' => 'gap' ) );

		// One-time seeding derives high-water 4 and free list [2, 3], then pops 2.
		$this->assertSame( 2, $assigner->assign( 400, 55, $opts ) );
		$this->assertSame( 'AB0002', $store->assigned[400][55] );
		$this->assertSame( 4, $store->high_water[55], 'seeding records the high-water mark' );
		$this->assertSame( array( 3 ), $store->freed[55], 'the next hole stays in the free list' );

		// Next assignment pops the remaining hole without any scan.
		$this->assertSame( 3, $assigner->assign( 401, 55, $opts ) );
		$this->assertSame( array(), $store->freed[55] );

		// List exhausted -> fresh number past the high-water mark.
		$this->assertSame( 5, $assigner->assign( 402, 55, $opts ) );
		$this->assertSame( 5, $store->high_water[55] );
	}

	public function test_gap_filling_prefers_the_free_list_over_fresh_numbers() {
		$store             = new Fake_Sequence_Store();
		$store->high_water[55] = 9;   // numbers 1..9 issued at some point.
		$store->freed[55]      = array( 3, 7 ); // two of them were since deleted.
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'start' => 1, 'strategy' => 'gap' ) );

		$this->assertSame( 3, $assigner->assign( 410, 55, $opts ) );
		$this->assertSame( array( 7 ), $store->freed[55], 'only the popped entry leaves the list' );
		$this->assertSame( 9, $store->high_water[55], 'reusing a freed number must not advance the mark' );

		$this->assertSame( 7, $assigner->assign( 411, 55, $opts ) );
		$this->assertSame( 10, $assigner->assign( 412, 55, $opts ), 'empty list falls back to high-water + 1' );
	}

	public function test_gap_filling_drops_stale_free_list_entries() {
		$store             = new Fake_Sequence_Store();
		$store->high_water[55] = 4;
		$store->freed[55]      = array( 2, 3 );
		// Drift: #2 is actually still stored on some item (e.g. written outside
		// the assigner's bookkeeping).
		$store->in_use_values[55]['00002'] = true;
		$store->used[55]       = array( 1, 2, 4 );
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'digits' => 5, 'start' => 1, 'strategy' => 'gap' ) );

		$this->assertSame( 3, $assigner->assign( 420, 55, $opts ), 'stale candidate is skipped, next one used' );
		$this->assertSame( array(), $store->freed[55], 'stale candidate is removed from the list' );
	}

	public function test_delete_bookkeeping_recognizes_tainacan_per_collection_item_post_types() {
		// Real Tainacan items are registered as one post type PER COLLECTION:
		// tnc_col_{collection_id}_item. The assigner must recognize them all.
		$assigner = new Number_Assigner( new Fake_Sequence_Store() );

		$this->assertTrue( $assigner->is_tainacan_item_post_type( 'tnc_col_117200_item' ), 'per-collection item type must be recognized' );
		$this->assertTrue( $assigner->is_tainacan_item_post_type( 'tainacan-item' ), 'canonical slug must stay recognized' );
		$this->assertFalse( $assigner->is_tainacan_item_post_type( 'post' ) );
		$this->assertFalse( $assigner->is_tainacan_item_post_type( 'tnc_col_abc_item' ), 'collection id must be numeric' );
		$this->assertFalse( $assigner->is_tainacan_item_post_type( 'tnc_col_1_revision' ) );
	}

	public function test_free_numbers_merges_deleted_items_into_the_free_list() {
		$store             = new Fake_Sequence_Store();
		$store->high_water[55] = 6;
		$store->freed[55]      = array( 2 );
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'start' => 1, 'strategy' => 'gap' ) );

		// Deleted items held AB0005 twice (multi-value), plus junk that must not parse.
		$assigner->free_numbers( 55, $opts, array( 'AB0005', 'AB0005', 'not-a-number', 'XZ0005' ) );

		$this->assertSame( array( 2, 5 ), $store->freed[55], 'deduplicated, sorted, parsed values only' );
	}

	public function test_free_numbers_ignores_non_scalar_meta_values() {
		$store             = new Fake_Sequence_Store();
		$store->high_water[55] = 6;
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'start' => 1, 'strategy' => 'gap' ) );

		// Serialized/nested meta values can surface as arrays; they must be
		// skipped without warnings and never parsed as "Array".
		set_error_handler( static function ( $errno, $errstr ) {
			throw new \ErrorException( $errstr );
		} );

		try {
			$assigner->free_numbers( 55, $opts, array( array( 'nested' => 'AB0003' ), 'AB0004' ) );
			$this->assertSame( array( 4 ), $store->freed[55], 'scalar value pooled, nested array ignored' );
		} finally {
			restore_error_handler();
		}
	}

	public function test_free_numbers_ignores_unknown_sequences_and_below_start() {
		$store    = new Fake_Sequence_Store();
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'start' => 10, 'strategy' => 'gap' ) );

		// No high-water mark yet: nothing to bookkeep, seeding will derive reality.
		$assigner->free_numbers( 77, $opts, array( '00012' ) );
		$this->assertArrayNotHasKey( 77, $store->freed );

		// Numbers below start are never issued, so freeing them is a no-op too.
		$store->high_water[78] = 15;
		$assigner->free_numbers( 78, $opts, array( '00003' ) );
		$this->assertSame( array(), $store->read_freed_numbers( 78 ) );
	}

	public function test_free_numbers_caps_the_free_list_size() {
		$store             = new Fake_Sequence_Store();
		$store->high_water[55] = 100000;
		$store->freed[55]      = range( 1, 50 );
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'start' => 1, 'strategy' => 'gap' ) );

		// A mass deletion pushes the list past the cap; smallest are kept.
		$deleted = range( 51, 51 + Number_Assigner::GAP_POOL_LIMIT );
		$assigner->free_numbers( 55, $opts, array_map( 'strval', $deleted ) );

		$this->assertCount( Number_Assigner::GAP_POOL_LIMIT, $store->freed[55] );
		$this->assertSame( 1, $store->freed[55][0], 'smallest freed numbers survive the cap' );
		$this->assertNotContains( 51 + Number_Assigner::GAP_POOL_LIMIT, $store->freed[55] );
	}

	public function test_increment_skips_out_of_band_values_above_the_mark() {
		$store               = new Fake_Sequence_Store();
		$store->high_water[55] = 9;
		// An import stored AB0010 directly; the counter knows nothing about it.
		$store->in_use_values[55]['AB0010'] = true;
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 11, $assigner->assign( 700, 55, $this->options( array( 'prefix' => 'AB', 'digits' => 4 ) ) ), 'the imported number must not be reissued' );
		$this->assertSame( 'AB0011', $store->assigned[700][55] );
		$this->assertSame( 11, $store->high_water[55], 'skipping permanently advances the mark (self-healing)' );
	}

	public function test_gap_filling_skips_taken_fresh_numbers_and_advances_the_mark() {
		$store               = new Fake_Sequence_Store();
		$store->high_water[55] = 4;
		$store->freed[55]      = array();
		$store->in_use_values[55]['AB0005'] = true;
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'strategy' => 'gap' ) );

		$this->assertSame( 6, $assigner->assign( 710, 55, $opts ) );
		$this->assertSame( 'AB0006', $store->assigned[710][55] );
		$this->assertSame( 6, $store->high_water[55] );
	}

	public function test_increment_preview_mirrors_the_skip_without_persisting() {
		$store               = new Fake_Sequence_Store();
		$store->high_water[55] = 7;
		$store->in_use_values[55]['AB0008'] = true;
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 9, $assigner->preview( 55, $this->options( array( 'prefix' => 'AB', 'digits' => 4 ) ) ), 'previews must never suggest a number assignment would skip' );
		$this->assertSame( 7, $store->high_water[55], 'preview must not advance the counter' );
	}

	public function test_idempotent_when_an_id_is_already_stored() {
		$store                    = new Fake_Sequence_Store();
		$store->assigned[500][55] = 'AB0009';
		$assigner = new Number_Assigner( $store );

		$this->assertNull( $assigner->assign( 500, 55, $this->options() ) );
		$this->assertSame( 'AB0009', $store->assigned[500][55], 'existing value is untouched' );
		$this->assertSame( 0, $store->lock_calls, 'An unchanged ID must not consume another field’s wait budget.' );
	}

	public function test_reassign_replaces_a_colliding_value_with_the_next_number() {
		$store = new Fake_Sequence_Store();
		// The item already holds AB0009 — but so does another item (import artifact).
		$store->assigned[500][55]   = 'AB0009';
		$store->high_water[55]      = 9;
		$store->used_by_other[55]['500|AB0009'] = true;
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'duplicate_policy' => 'reassign' ) );

		$this->assertSame( 10, $assigner->assign( 500, 55, $opts ), 'colliding value is replaced by the next fresh number' );
		$this->assertSame( 'AB0010', $store->assigned[500][55] );
		$this->assertSame( 10, $store->high_water[55] );
	}

	public function test_reassign_keeps_a_unique_existing_value() {
		$store                    = new Fake_Sequence_Store();
		$store->assigned[500][55] = 'AB0009'; // no other item holds it
		$store->high_water[55]    = 9;
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'duplicate_policy' => 'reassign' ) );

		$this->assertNull( $assigner->assign( 500, 55, $opts ), 'reassign must not renumber legitimately unique values' );
		$this->assertSame( 0, $store->lock_calls );
		$this->assertSame( 'AB0009', $store->assigned[500][55] );
		$this->assertSame( 9, $store->high_water[55] );
	}

	public function test_reassign_works_with_gap_filling_and_pops_the_free_list() {
		$store                    = new Fake_Sequence_Store();
		$store->assigned[500][55] = 'AB0002';
		$store->used_by_other[55]['500|AB0002'] = true;
		$store->high_water[55]    = 5;
		$store->freed[55]         = array( 4 );
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'strategy' => 'gap', 'duplicate_policy' => 'reassign' ) );

		$this->assertSame( 4, $assigner->assign( 500, 55, $opts ) );
		$this->assertSame( 'AB0004', $store->assigned[500][55] );
		$this->assertSame( array(), $store->freed[55] );
	}

	public function test_reject_policy_still_never_touches_assigned_items() {
		$store                    = new Fake_Sequence_Store();
		$store->assigned[500][55] = 'AB0009';
		$store->used_by_other[55]['500|AB0009'] = true; // even a real collision...
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'duplicate_policy' => 'reject' ) );

		// ...is handled by validate() refusing the save, not by the assigner.
		$this->assertNull( $assigner->assign( 500, 55, $opts ) );
	}

	public function test_assignment_runs_under_a_lock() {
		$store    = new Fake_Sequence_Store();
		$assigner = new Number_Assigner( $store );
		$assigner->assign( 600, 55, $this->options() );
		$this->assertSame( 1, $store->lock_calls );
	}

	public function test_preview_computes_without_assigning_or_persisting() {
		$store             = new Fake_Sequence_Store();
		$store->high_water[55] = 4;
		$store->freed[55]      = array( 2 );
		$store->used[55]       = array( 1, 3, 4 );
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 2, $assigner->preview( 55, $this->options( array( 'strategy' => 'gap' ) ) ) );
		$this->assertSame( array(), $store->assigned, 'preview must not assign' );
		$this->assertSame( array( 2 ), $store->freed[55], 'preview must not pop from the free list' );
		$this->assertSame( 4, $store->high_water[55], 'preview must not advance the counter' );

		$counter               = new Fake_Sequence_Store();
		$counter->high_water[55] = 7;
		$assigner2 = new Number_Assigner( $counter );

		$this->assertSame( 8, $assigner2->preview( 55, $this->options() ) );
		$this->assertSame( 7, $counter->high_water[55], 'preview must not advance the counter' );
	}

	public function test_preview_seeds_gap_state_without_persisting_it() {
		$store          = new Fake_Sequence_Store();
		$store->used[55] = array( 1, 4 ); // no high-water yet -> seeding path.
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 2, $assigner->preview( 55, $this->options( array( 'strategy' => 'gap' ) ) ) );
		$this->assertArrayNotHasKey( 55, $store->high_water, 'preview must not persist seeded state' );
		$this->assertArrayNotHasKey( 55, $store->freed, 'preview must not persist seeded state' );
	}

	public function test_last_integer_is_issued_once_and_exhaustion_preserves_state() {
		foreach ( array( 'increment', 'gap' ) as $strategy ) {
			$options  = $this->options( array( 'strategy' => $strategy ) );
			$store    = new Fake_Sequence_Store();
			$assigner = new Number_Assigner( $store );
			$store->high_water[55] = PHP_INT_MAX - 1;
			$this->assertSame( PHP_INT_MAX, $assigner->assign( 1, 55, $options ) );
			$this->assertNull( $assigner->preview( 55, $options ) );
			$this->assertNull( $assigner->assign( 2, 55, $options ) );
			$this->assertArrayNotHasKey( 2, $store->assigned );
			$this->assertSame( PHP_INT_MAX, $store->high_water[55] );
		}
	}

	public function test_occupied_last_candidate_ends_the_search() {
		foreach ( array( 'increment', 'gap' ) as $strategy ) {
			$options  = $this->options( array( 'strategy' => $strategy ) );
			$store    = new Fake_Sequence_Store();
			$assigner = new Number_Assigner( $store );
			$store->high_water[55] = PHP_INT_MAX - 1;
			$store->in_use_values[55][ PHP_INT_MAX ] = true;
			$this->assertNull( $assigner->assign( 1, 55, $options ) );
			$this->assertSame( PHP_INT_MAX - 1, $store->high_water[55] );
			$this->assertSame( array(), $store->assigned );
		}
	}

	public function test_gap_seeding_at_the_limit_only_issues_real_holes() {
		$options  = $this->options( array( 'strategy' => 'gap', 'start' => PHP_INT_MAX - 1 ) );
		$store    = new Fake_Sequence_Store();
		$assigner = new Number_Assigner( $store );
		$store->used[55] = array( PHP_INT_MAX );
		$this->assertSame( PHP_INT_MAX - 1, $assigner->assign( 1, 55, $options ) );
		$this->assertSame( array(), $store->freed[55] );
		$this->assertNull( $assigner->preview( 55, $options ) );
		$assigner->free_numbers( 55, $options, array( (string) PHP_INT_MAX ) );
		$this->assertSame( PHP_INT_MAX, $assigner->assign( 2, 55, $options ) );
	}
}
