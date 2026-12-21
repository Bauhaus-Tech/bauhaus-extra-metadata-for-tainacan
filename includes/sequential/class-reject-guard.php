<?php
/**
 * Serializes Reject validation and persistence through Tainacan's repository.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Sequential;

use Tainacan\Entities\Item_Metadata_Entity;

defined( 'ABSPATH' ) || exit;

class Reject_Guard {

	private static $instance;

	/** @var array<string,\WeakReference> Validated entities awaiting persistence. */
	private $pending = array();

	/** @var array<string,bool> Locks covering writes in an open transaction. */
	private $written = array();

	/** @var Item_Metadata_Entity|null The assigner already owns this sequence lock. */
	private $generated;
	private $generation_error;
	private $rest_writes = array();
	private $wait_item;
	private $importing = false;
	private $wait_seconds;

	private $autocommit = true;
	private $transaction = false;

	/** @var Wpdb_Sequence_Store */
	private $store;

	public function __construct( Wpdb_Sequence_Store $store ) {
		$this->store = $store;
	}

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self( new Wpdb_Sequence_Store() );
		}
		return self::$instance;
	}

	public function register() {
		add_filter( 'rest_request_before_callbacks', array( $this, 'begin_request' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'end_request' ), 10, 3 );
		add_action( 'tainacan-pre-insert-Item_Metadata_Entity', array( $this, 'before_write' ), 0 );
		add_filter( 'query', array( $this, 'observe_transaction' ) );
		add_action( 'tainacan-insert-Item_Metadata_Entity', array( $this, 'after_write' ), 0 );
	}

	/** Tainacan immediately persists validated metadata on these REST paths. */
	public function begin_request( $response, $handler, $request ) {
		$callback = $handler['callback'] ?? null;
		if ( is_array( $callback ) && (
			( $callback[0] instanceof \Tainacan\API\EndPoints\REST_Item_Metadata_Controller && 'update_item' === $callback[1] ) ||
			( $callback[0] instanceof \Tainacan\API\EndPoints\REST_Items_Controller && 'submission_item' === $callback[1] )
		) ) {
			$this->rest_writes[ spl_object_id( $request ) ] = true;
		}
		return $response;
	}

	public function end_request( $response, $handler, $request ) {
		unset( $this->rest_writes[ spl_object_id( $request ) ] );
		return $response;
	}

	/** Share a single wait across generation, metadata writes and publication of an imported item. */
	public function &item_wait( $item_id, $importing = false ) {
		if ( $item_id !== $this->wait_item || ( ! $importing && ! $this->importing ) ) {
			$this->wait_item    = $item_id;
			$this->wait_seconds = Number_Assigner::LOCK_WAIT_SECONDS;
		}
		$this->importing = $importing;
		return $this->wait_seconds;
	}

	/** The caller holds the field lock for the entire assignment. */
	public function assign( Item_Metadata_Entity $entity ) {
		$this->generated = $entity;
		try {
			if ( ! $entity->validate() ) {
				return $this->generation_error ?? new \WP_Error( 'validation_failed' );
			}
			\Tainacan\Repositories\Item_Metadata::get_instance()->insert( $entity );
			return true;
		} finally {
			$this->generated        = null;
			$this->generation_error = null;
		}
	}

	/**
	 * Item validation also reads existing metadata. Only reserve a lock here
	 * when a writer needs a validation error before calling the repository.
	 */
	public function validate( Item_Metadata_Entity $entity, $before_write = false ) {
		$field = $entity->get_metadatum();
		if ( ! $field ) {
			return true;
		}
		try {
			$options = Sequence_Options::from_array( $field->get_metadata_type_options() );
			if ( ! $options->rejects_duplicates() ) {
				return true;
			}
			$value = $entity->get_value();
			if ( ! $before_write && $entity !== $this->generated ) {
				$value = self::prepare_input( $value, $options );
			}
			$values = array_filter( array_map( 'strval', (array) $value ), 'strlen' );
			if ( ! $values ) {
				return true;
			}

			$this->sync_transaction();
			$writing = $before_write || $this->needs_reservation( $entity, $values );
			$result  = $writing ? $this->reserve( $entity, $values ) : $this->check( $entity, $values );
		} catch ( \Throwable $exception ) {
			$result = new \WP_Error( 'exception' );
		}
		if ( $result instanceof \WP_Error ) {
			if ( $this->generated === $entity ) {
				$this->generation_error = $result;
			} else {
				$reason = $result->get_error_code();
				$retry  = 'duplicate' === $reason ? 'change_value' : 'retry_write';
				Number_Assigner::log_failure( 'sequence_rejected', $entity->get_item()->get_id(), $field, $reason, $retry );
			}
		}
		return $result;
	}

	private function needs_reservation( $entity, $values ) {
		if ( $this->generated === $entity ) {
			// In a transaction the lock must outlive the assigner's callback.
			return $this->transaction || ! $this->autocommit;
		}
		if ( ! $this->autocommit || $this->rest_writes ) {
			return true;
		}
		if ( defined( 'TAINACAN_DOING_IMPORT' ) && TAINACAN_DOING_IMPORT ) {
			$stored = get_post_meta( $entity->get_item()->get_id(), $entity->get_metadatum()->get_id() );
			return $stored !== array_values( $values );
		}
		return false;
	}

	/** Match generated storage for REST and imports without changing unrelated imported values. */
	private static function prepare_input( $value, Sequence_Options $options ) {
		$prepare = static function ( $part ) use ( $options ) {
			return null !== Sequence_Format::parse( $part, $options ) ? Sequence_Format::to_storage( $part ) : $part;
		};
		return is_array( $value ) ? array_map( $prepare, $value ) : $prepare( $value );
	}

	/**
	 * Direct repository callers may validate several entities before saving.
	 * Recheck at the write boundary, before Tainacan deletes any old values.
	 */
	public function before_write( Item_Metadata_Entity $entity ) {
		if ( $entity === $this->generated ) {
			return;
		}
		$field = $entity->get_metadatum();
		if ( Number_Assigner::METADATA_TYPE !== $field->get_metadata_type() ) {
			return;
		}
		$options = Sequence_Options::from_array( $field->get_metadata_type_options() );
		$entity->set_value( self::prepare_input( $entity->get_value(), $options ) );
		$key = 'seqid_' . (int) $field->get_id();
		if ( isset( $this->pending[ $key ] ) && $entity === $this->pending[ $key ]->get() ) {
			return;
		}
		if ( $this->validate( $entity, true ) instanceof \WP_Error ) {
			// The repository has no cancellation filter and throws on invalid input.
			throw new \RuntimeException( esc_html__( 'The Sequential ID could not be saved. Please validate it again.', 'bauhaus-extra-metadata-for-tainacan' ) );
		}
	}

	private function reserve( $entity, $values ) {
		$key   = 'seqid_' . (int) $entity->get_metadatum()->get_id();
		$owner = isset( $this->pending[ $key ] ) ? $this->pending[ $key ]->get() : null;
		if ( null !== $owner && $entity !== $owner ) {
			return new \WP_Error( 'busy' );
		}

		if ( ! isset( $this->pending[ $key ] ) && ! isset( $this->written[ $key ] ) ) {
			$wait = Number_Assigner::LOCK_WAIT_SECONDS;
			if ( ! $this->autocommit || ( defined( 'TAINACAN_DOING_IMPORT' ) && TAINACAN_DOING_IMPORT ) ) {
				$wait = &$this->item_wait( (int) $entity->get_item()->get_id(), true );
			}
			$result = $this->store->acquire_lock( $key, $wait );
			if ( $result instanceof \WP_Error ) {
				return $result;
			}
		}

		$valid = false;
		try {
			$result = $this->check( $entity, $values );
			if ( $result instanceof \WP_Error ) {
				return $result;
			}
			$this->pending[ $key ] = \WeakReference::create( $entity );
			$valid                 = true;
			return true;
		} finally {
			if ( ! $valid ) {
				unset( $this->pending[ $key ] );
				if ( ! isset( $this->written[ $key ] ) ) {
					$this->store->release_lock( $key );
				}
			}
		}
	}

	private function check( $entity, $values ) {
		$field = (int) $entity->get_metadatum()->get_id();
		$item  = (int) $entity->get_item()->get_id();
		$key   = 'seqid_' . $field;
		foreach ( $values as $value ) {
			$duplicate = $this->store->check_collision( $field, $value, $item, $this->transaction || ! $this->autocommit );
			if ( false === $duplicate && isset( $this->written[ $key ] ) ) {
				// Also see any earlier writes in this transaction.
				$duplicate = $this->store->check_collision( $field, $value, $item );
			}
			if ( null === $duplicate ) {
				return new \WP_Error( 'lookup_failed' );
			}
			if ( $duplicate ) {
				return new \WP_Error( 'duplicate' );
			}
		}

		return true;
	}

	/** Release after persistence, or keep the lock until the transaction commits. */
	public function after_write( Item_Metadata_Entity $entity ) {
		if ( ! $this->pending ) {
			return;
		}

		$key = 'seqid_' . (int) $entity->get_metadatum()->get_id();
		if ( isset( $this->pending[ $key ] ) && $entity === $this->pending[ $key ]->get() ) {
			unset( $this->pending[ $key ] );
			if ( $this->transaction || ! $this->autocommit ) {
				$this->written[ $key ] = true;
			} else {
				$this->store->release_lock( $key );
			}
		}
	}

	/**
	 * The query filter runs before SQL executes. Observe the previous successful
	 * statement so a CSV lock survives COMMIT itself, until the write is visible.
	 */
	public function observe_transaction( $query ) {
		$this->sync_transaction();
		return $query;
	}

	private function sync_transaction() {
		global $wpdb;
		if ( empty( $wpdb->last_error ) ) {
			$last = $wpdb->last_query ?? '';
			if ( preg_match( '/^\s*SET\s+autocommit\s*=\s*([01])\s*;?\s*$/i', $last, $match ) ) {
				$this->autocommit = '1' === $match[1];
				if ( $this->autocommit ) {
					$this->finish_transaction();
				}
			} elseif ( preg_match( '/^\s*(?:START\s+TRANSACTION|BEGIN)\b/i', $last ) ) {
				$this->transaction = true;
			} elseif ( preg_match( '/^\s*(?:COMMIT|ROLLBACK)\s*;?\s*$/i', $last ) ) {
				$this->finish_transaction();
			}
		}

		$abandoned = array();
		foreach ( $this->pending as $key => $owner ) {
			if ( null === $owner->get() ) {
				unset( $this->pending[ $key ] );
				if ( ! isset( $this->written[ $key ] ) ) {
					$abandoned[] = $key;
				}
			}
		}
		foreach ( $abandoned as $key ) {
			$this->store->release_lock( $key );
		}
	}

	private function finish_transaction() {
		$this->transaction = false;
		$written           = array_keys( $this->written );
		$this->written     = array();
		foreach ( $written as $key ) {
			if ( ! isset( $this->pending[ $key ] ) ) {
				$this->store->release_lock( $key );
			}
		}
	}
}
