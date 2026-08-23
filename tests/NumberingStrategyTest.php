<?php
/**
 * Unit tests for the two numbering strategies — the seam between the plugin's
 * "always increment" and "fill gaps" requirements.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Options;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Array_Sequence_State;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequential_Strategy;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Gap_Filling_Strategy;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Numbering_Strategy_Factory;

class NumberingStrategyTest extends TestCase {

	public function test_sequential_uses_high_water_mark() {
		$opts     = new Sequence_Options( '', '', 5, 1 );
		$strategy = new Sequential_Strategy();

		// Nothing issued yet -> starts at the configured start.
		$this->assertSame( 1, $strategy->next( $opts, new Array_Sequence_State( array(), 0 ) ) );

		// Highest issued is 7 -> next is 8, even if 2..7 were since deleted (not reused).
		$this->assertSame( 8, $strategy->next( $opts, new Array_Sequence_State( array( 1 ), 7 ) ) );
	}

	public function test_sequential_respects_start_number() {
		$opts     = new Sequence_Options( '', '', 5, 1000 );
		$strategy = new Sequential_Strategy();
		$this->assertSame( 1000, $strategy->next( $opts, new Array_Sequence_State( array(), 0 ) ) );
	}

	public function test_gap_filling_pops_the_smallest_freed_number() {
		$opts     = new Sequence_Options( 'AB', '', 4, 1 );
		$strategy = new Gap_Filling_Strategy();

		// Free list [2, 5] -> pop 2, then 5, then fall back to fresh.
		$this->assertSame( 2, $strategy->next( $opts, new Array_Sequence_State( array(), 9, array( 2, 5 ) ) ) );
		$this->assertSame( 5, $strategy->next( $opts, new Array_Sequence_State( array(), 9, array( 5 ) ) ) );
		$this->assertSame( 10, $strategy->next( $opts, new Array_Sequence_State( array(), 9, array() ) ) );
	}

	public function test_gap_filling_ignores_freed_numbers_below_start() {
		$opts     = new Sequence_Options( '', '', 5, 10 );
		$strategy = new Gap_Filling_Strategy();

		// Freed entries below the configured start are never issued; skipped.
		$this->assertSame( 12, $strategy->next( $opts, new Array_Sequence_State( array(), 11, array( 1, 2, 12 ) ) ) );

		// Empty free list -> next fresh number past the high-water mark (or start).
		$this->assertSame( 12, $strategy->next( $opts, new Array_Sequence_State( array(), 11, array() ) ) );
		$this->assertSame( 10, $strategy->next( $opts, new Array_Sequence_State( array(), 0, array() ) ), 'start floors the first fresh number' );
	}

	public function test_factory_selects_strategy_from_options() {
		$this->assertInstanceOf(
			Sequential_Strategy::class,
			Numbering_Strategy_Factory::for_options( Sequence_Options::from_array( array( 'strategy' => 'increment' ) ) )
		);
		$this->assertInstanceOf(
			Gap_Filling_Strategy::class,
			Numbering_Strategy_Factory::for_options( Sequence_Options::from_array( array( 'strategy' => 'gap' ) ) )
		);
	}
}
