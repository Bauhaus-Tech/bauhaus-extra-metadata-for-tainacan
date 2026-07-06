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
	/** @var int */
	public $lock_calls = 0;

	public function already_assigned( $item_id, $metadatum_id ) {
		return isset( $this->assigned[ $item_id ][ $metadatum_id ] );
	}
	public function used_numbers( $metadatum_id, Sequence_Options $options ) {
		return isset( $this->used[ $metadatum_id ] ) ? $this->used[ $metadatum_id ] : array();
	}
	public function read_high_water( $metadatum_id ) {
		return isset( $this->high_water[ $metadatum_id ] ) ? $this->high_water[ $metadatum_id ] : null;
	}
	public function write_high_water( $metadatum_id, $value ) {
		$this->high_water[ $metadatum_id ] = (int) $value;
	}
	public function assign( $item_id, $metadatum_id, $value ) {
		$this->assigned[ $item_id ][ $metadatum_id ] = $value;
	}
	public function run_locked( $key, callable $callback ) {
		++$this->lock_calls;
		return $callback();
	}
}

class NumberAssignerTest extends TestCase {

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

	public function test_gap_filling_assigns_first_hole() {
		$store          = new Fake_Sequence_Store();
		$store->used[55] = array( 1, 4 );
		$assigner = new Number_Assigner( $store );
		$opts     = $this->options( array( 'prefix' => 'AB', 'digits' => 4, 'start' => 1, 'strategy' => 'gap' ) );

		$this->assertSame( 2, $assigner->assign( 400, 55, $opts ) );
		$this->assertSame( 'AB0002', $store->assigned[400][55] );
		$this->assertArrayNotHasKey( 55, $store->high_water, 'gap-filling keeps no counter' );
	}

	public function test_idempotent_when_already_assigned() {
		$store                    = new Fake_Sequence_Store();
		$store->assigned[500][55] = 'AB0009';
		$assigner = new Number_Assigner( $store );

		$this->assertNull( $assigner->assign( 500, 55, $this->options() ) );
		$this->assertSame( 'AB0009', $store->assigned[500][55], 'existing value is untouched' );
	}

	public function test_assignment_runs_under_a_lock() {
		$store    = new Fake_Sequence_Store();
		$assigner = new Number_Assigner( $store );
		$assigner->assign( 600, 55, $this->options() );
		$this->assertSame( 1, $store->lock_calls );
	}

	public function test_preview_computes_without_assigning_or_persisting() {
		$store          = new Fake_Sequence_Store();
		$store->used[55] = array( 1, 4 );
		$assigner = new Number_Assigner( $store );

		$this->assertSame( 2, $assigner->preview( 55, $this->options( array( 'strategy' => 'gap' ) ) ) );
		$this->assertSame( array(), $store->assigned, 'preview must not assign' );

		$counter            = new Fake_Sequence_Store();
		$counter->high_water[55] = 7;
		$assigner2 = new Number_Assigner( $counter );

		$this->assertSame( 8, $assigner2->preview( 55, $this->options() ) );
		$this->assertSame( 7, $counter->high_water[55], 'preview must not advance the counter' );
	}
}
