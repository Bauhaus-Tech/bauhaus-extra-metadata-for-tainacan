<?php
/**
 * Sequential ID metadata type.
 *
 * A system-managed, read-only identifier composed as prefix + zero-padded number
 * + suffix (e.g. AB00042XZ). The number is assigned automatically on item save by
 * Number_Assigner; catalogers never type it. Two numbering strategies are offered
 * via options: "always increment" (never reuse) and "fill gaps" (reuse freed
 * numbers).
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Metadata_Types;

use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Options;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Wpdb_Sequence_Store;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Class Sequential_Id
 *
 * Extends Tainacan's Metadata_Type base class.
 */
class Sequential_Id extends \Tainacan\Metadata_Types\Metadata_Type {

	/**
	 * Sets up the metadata type: components, labels, defaults and preview.
	 */
	public function __construct() {
		parent::__construct();
		$this->set_primitive_type( 'string' );
		$this->set_component( 'bauhaus-metadatum-sequential-id' );
		$this->set_form_component( 'bauhaus-metadatum-form-sequential-id' );
		$this->set_manage_multiple_input( true );
		$this->set_name( __( 'Sequential ID', 'bauhaus-extra-metadata-for-tainacan' ) );
		$this->set_description( __( 'An automatic, read-only identifier that counts up for each item, with an optional prefix/suffix and fixed number of digits.', 'bauhaus-extra-metadata-for-tainacan' ) );
		$this->set_default_options(
			array(
				'prefix'   => '',
				'suffix'   => '',
				'digits'   => 5,
				'start'    => 1,
				'strategy' => 'increment',
			)
		);
		$this->set_preview_template(
			'
			<div>
				<div class="control is-clearfix">
					<input type="text" value="AB00001XZ" class="input" readonly>
				</div>
			</div>
			'
		);
	}

	/**
	 * The type's options form labels, consumed by the Vue options form.
	 *
	 * @return array
	 */
	public function get_form_labels() {
		return array(
			'prefix'   => array(
				'title'       => __( 'Prefix', 'bauhaus-extra-metadata-for-tainacan' ),
				'description' => __( 'Text placed before the number, e.g. "AB".', 'bauhaus-extra-metadata-for-tainacan' ),
			),
			'suffix'   => array(
				'title'       => __( 'Suffix', 'bauhaus-extra-metadata-for-tainacan' ),
				'description' => __( 'Text placed after the number, e.g. "XZ".', 'bauhaus-extra-metadata-for-tainacan' ),
			),
			'digits'   => array(
				'title'       => __( 'Number of digits', 'bauhaus-extra-metadata-for-tainacan' ),
				'description' => __( 'The number is zero-padded to this width (5 → 00001). Numbers larger than this are not truncated.', 'bauhaus-extra-metadata-for-tainacan' ),
			),
			'start'    => array(
				'title'       => __( 'Start number', 'bauhaus-extra-metadata-for-tainacan' ),
				'description' => __( 'The first number in the sequence.', 'bauhaus-extra-metadata-for-tainacan' ),
			),
			'strategy' => array(
				'title'       => __( 'Numbering', 'bauhaus-extra-metadata-for-tainacan' ),
				'description' => __( 'Always increment never reuses a number, even after items are deleted. Fill gaps reuses the numbers of deleted items.', 'bauhaus-extra-metadata-for-tainacan' ),
			),
			'duplicate_policy' => array(
				'title'       => __( 'Duplicates', 'bauhaus-extra-metadata-for-tainacan' ),
				'description' => __( 'What to do when a saved or imported value is already held by another item: accept it as typed (Allow), refuse the save/import (Reject), or replace it with the next free number (Replace on collision).', 'bauhaus-extra-metadata-for-tainacan' ),
			),
		);
	}

	/**
	 * Enforces the duplicate policy on every write path (item form, REST, CSV
	 * import — Tainacan validates before persisting).
	 *
	 * The value itself is always syntactically accepted: this type is
	 * system-managed, and with the default "allow" policy any value passes.
	 * With "reject", a value that another item already holds fails validation,
	 * surfacing as a normal per-row error in the importer.
	 *
	 * Fail-open: if the collision lookup cannot run (e.g. DB unavailable), the
	 * value is accepted rather than blocking item saves.
	 *
	 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata Value being saved.
	 * @return bool
	 */
	public function validate( \Tainacan\Entities\Item_Metadata_Entity $item_metadata ) {
		try {
			$metadatum = $item_metadata->get_metadatum();
			$options   = Sequence_Options::from_array(
				( is_object( $metadatum ) && method_exists( $metadatum, 'get_metadata_type_options' ) )
					? $metadatum->get_metadata_type_options()
					: array()
			);

			if ( ! $options->rejects_duplicates() ) {
				return true;
			}

			$metadatum_id = ( is_object( $metadatum ) && method_exists( $metadatum, 'get_id' ) ) ? (int) $metadatum->get_id() : 0;
			$item         = $item_metadata->get_item();
			$item_id      = ( is_object( $item ) && method_exists( $item, 'get_id' ) ) ? (int) $item->get_id() : 0;

			$value  = $item_metadata->get_value();
			$values = is_array( $value ) ? $value : array( $value );

			$store = new Wpdb_Sequence_Store();
			foreach ( $values as $single ) {
				$single = (string) $single;
				if ( '' === $single ) {
					continue; // Unassigned items submit empty values.
				}
				if ( $store->used_by_other( $metadatum_id, $single, $item_id ) ) {
					return false;
				}
			}
		} catch ( \Throwable $e ) {
			return true;
		}
		return true;
	}

	/**
	 * Renders the stored identifier as escaped text.
	 *
	 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata Value to render.
	 * @return string
	 */
	public function get_value_as_html( \Tainacan\Entities\Item_Metadata_Entity $item_metadata ) {
		$value = $item_metadata->get_value();

		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}

		$return = esc_html( (string) $value );

		/**
		 * Filters the HTML representation of a Sequential ID value.
		 *
		 * @param string                                   $return        Escaped value.
		 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata The item metadata entity.
		 */
		return apply_filters( 'bauhaus-extra-metadata-sequential-id-value-as-html', $return, $item_metadata );
	}
}
