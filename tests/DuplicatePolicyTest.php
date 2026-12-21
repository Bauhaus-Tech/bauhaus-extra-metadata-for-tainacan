<?php
/**
 * Unit tests for the duplicate policy: Sequence_Options parsing/sanitizing and
 * Sequential_Id::validate()'s "reject" enforcement.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

use PHPUnit\Framework\TestCase;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Options;
use Bauhaus\ExtraMetadataForTainacan\Metadata_Types\Sequential_Id;
use Tainacan\Entities\Item_Metadata_Entity;

/**
 * Duck-typed metadatum double carrying metadata_type_options.
 */
class Policy_Test_Metadatum {
	private $id;
	private $options;
	public function __construct( $id, array $options ) {
		$this->id      = $id;
		$this->options = $options;
	}
	public function get_id() {
		return $this->id; }
	public function get_name() {
		return 'Accession'; }
	public function get_metadata_type_options() {
		return $this->options; }
}

/**
 * Duck-typed item double.
 */
class Policy_Test_Item {
	private $id;
	public function __construct( $id ) {
		$this->id = $id; }
	public function get_id() {
		return $this->id; }
}

class DuplicatePolicyTest extends TestCase {

	/** @var Bemft_Fake_Wpdb|null */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb      = new class() extends Bemft_Fake_Wpdb {
			public $lock_result = '1';
			public $lookups = array();
			public $queries = array();
			public $last_error = '';

			public function get_var( $query = null ) {
				$this->queries[] = $query;
				if ( 0 === strpos( $query, 'SELECT GET_LOCK' ) ) {
					return $this->lock_result;
				}
				if ( 0 === strpos( $query, 'SELECT 1 FROM' ) ) {
					$this->lookups[] = $query;
					if ( isset( $this->results['collisions'] ) ) {
						return array_shift( $this->results['collisions'] );
					}
				}
				return parent::get_var( $query );
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function entity( $value, array $metadatum_options, $item_id = 7 ) {
		return new Item_Metadata_Entity(
			$value,
			false,
			new Policy_Test_Metadatum( 55, $metadatum_options ),
			new Policy_Test_Item( $item_id )
		);
	}

	// ---- Sequence_Options ----

	public function test_default_policy_is_allow() {
		$options = new Sequence_Options();
		$this->assertSame( 'allow', $options->duplicate_policy() );
		$this->assertFalse( $options->rejects_duplicates() );
		$this->assertFalse( $options->reassigns_duplicates() );
	}

	public function test_policy_is_parsed_from_options_array() {
		$reject   = Sequence_Options::from_array( array( 'duplicate_policy' => 'reject' ) );
		$reassign = Sequence_Options::from_array( array( 'duplicate_policy' => 'reassign' ) );

		$this->assertTrue( $reject->rejects_duplicates() );
		$this->assertTrue( $reassign->reassigns_duplicates() );
	}

	public function test_unknown_policies_fall_back_to_allow() {
		foreach ( array( 'bogus', '', null, 'ALLOW' ) as $bogus ) {
			$options = Sequence_Options::from_array( array( 'duplicate_policy' => $bogus ) );
			$this->assertSame( 'allow', $options->duplicate_policy(), "'$bogus' must sanitize to allow" );
		}
	}

	// ---- validate() with the default allow policy ----

	public function test_allow_accepts_any_value_without_touching_the_db() {
		// No results staged: any probe would find nothing anyway, but allow
		// must not even need the lookup to succeed.
		unset( $this->wpdb->results['get_var'] );

		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'allow' );

		$this->assertTrue( $type->validate( $this->entity( 'AB0001', $options, 7 ) ) );
		$this->assertSame( array(), $this->wpdb->queries );
	}

	// ---- validate() with the reject policy ----

	public function test_reject_fails_when_another_item_holds_the_value() {
		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject', 'prefix' => 'AB', 'digits' => 4 );

		$this->wpdb->results['get_var'] = '1'; // collision found
		$this->assertFalse( $type->validate( $this->entity( 'AB0001', $options, 7 ) ), 'colliding value must fail validation' );
		$this->assertSame( array( 'This Sequential ID is unavailable.' ), $type->get_errors() );
	}

	public function test_reject_passes_when_the_value_is_unique() {
		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject', 'prefix' => 'AB', 'digits' => 4 );

		$this->wpdb->results['get_var'] = null;
		$this->assertTrue( $type->validate( $this->entity( 'AB0002', $options, 7 ) ) );
	}

	public function test_reject_passes_when_only_this_item_holds_it() {
		// used_by_other excludes the saving item itself: re-saving an unchanged,
		// already-assigned item must not be blocked.
		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject' );

		$this->wpdb->results['get_var'] = null;
		$this->assertTrue( $type->validate( $this->entity( 'AB0001', $options, 7 ) ) );
		$this->assertStringContainsString( 'post_id != 7', $this->wpdb->lookups[0] );
	}

	public function test_reject_ignores_empty_values() {
		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject' );

		$this->wpdb->results['get_var'] = '1'; // would collide if probed
		$this->assertTrue( $type->validate( $this->entity( '', $options, 7 ) ), 'unassigned items submit empty and must pass' );
	}

	public function test_reject_checks_every_value_of_a_multivalue_entity() {
		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject' );

		$this->wpdb->results['collisions'] = array( null, '1' );
		$this->assertFalse( $type->validate( $this->entity( array( 'unique', 'AB0001' ), $options, 7 ) ), 'one colliding element fails the whole save' );
		$this->assertCount( 2, $this->wpdb->lookups );
	}

	public function test_validation_alone_does_not_reserve_the_field() {
		$type = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject' );
		$first = $this->entity( 'AB0001', $options, 7 );
		$second = $this->entity( 'AB0002', $options, 8 );
		$this->assertTrue( $type->validate( $first ) );
		$this->assertTrue( $type->validate( $second ) );
		$this->assertSame( $this->wpdb->lookups, $this->wpdb->queries );
	}

	public function test_reject_fails_when_the_collision_lookup_fails() {
		$type = new Sequential_Id();
		$this->wpdb->last_error = 'Database error';

		$this->assertFalse( $type->validate( $this->entity( 'AB0001', array( 'duplicate_policy' => 'reject' ) ) ) );
		$this->assertCount( 1, $this->wpdb->lookups );
	}

	public function test_reject_fails_when_the_db_is_unavailable() {
		$type    = new Sequential_Id();
		$options = array( 'duplicate_policy' => 'reject' );

		unset( $GLOBALS['wpdb'] );
		$this->assertFalse( $type->validate( $this->entity( 'AB0001', $options, 7 ) ) );
	}
}
