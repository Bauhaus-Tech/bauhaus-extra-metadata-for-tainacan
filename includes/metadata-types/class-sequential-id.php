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

use Bauhaus\ExtraMetadataForTainacan\Sequential\Reject_Guard;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Format;
use Bauhaus\ExtraMetadataForTainacan\Sequential\Sequence_Options;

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
				/* translators: %d: Maximum prefix length. */
				'description' => sprintf( __( 'Use up to %d printable characters for the prefix, with no leading space.', 'bauhaus-extra-metadata-for-tainacan' ), Sequence_Options::MAX_AFFIX_LENGTH ),
			),
			'suffix'   => array(
				'title'       => __( 'Suffix', 'bauhaus-extra-metadata-for-tainacan' ),
				/* translators: %d: Maximum suffix length. */
				'description' => sprintf( __( 'Use up to %d printable characters for the suffix, with no trailing space.', 'bauhaus-extra-metadata-for-tainacan' ), Sequence_Options::MAX_AFFIX_LENGTH ),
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

	/** Tainacan passes option arrays directly to update_post_meta(), which unslashes them. */
	public static function preserve_backslashes( $field ) {
		if ( self::class !== $field->get_metadata_type() ) {
			return;
		}
		$options = $field->get_mapped_property( 'metadata_type_options' );
		foreach ( array( 'prefix', 'suffix' ) as $key ) {
			if ( is_string( $options[ $key ] ?? null ) && false !== strpos( $options[ $key ], '\\' ) ) {
				$field->set_metadata_type_options( wp_slash( $options ) );
				return;
			}
		}
	}

	/** The details panel inserts this summary as HTML. Render only known options as text. */
	public function get_options_as_html() {
		$html    = '';
		$options = $this->get_options();
		foreach ( $this->get_form_labels() as $key => $label ) {
			$value = $options[ $key ] ?? '';
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$html .= '<div class="field"><div class="label">' . esc_html( $label['title'] ) . '</div>';
				$html .= '<div class="value">' . esc_html( Sequence_Format::to_storage( (string) $value ) ) . '</div></div>';
			}
		}
		return $html;
	}

	/** Validate field definitions, including the auto-draft created on drop. */
	public function validate_options( \Tainacan\Entities\Metadatum $metadatum ) {
		if ( $metadatum->get_parent() > 0 ) {
			return array( 'parent' => __( 'Add Sequential ID as a top-level field. It cannot be used inside Compound metadata.', 'bauhaus-extra-metadata-for-tainacan' ) );
		}

		$options = $this->get_options();
		$digits  = Sequence_Options::parse_number( $options['digits'] );
		$errors  = array();
		foreach ( array( 'prefix', 'suffix' ) as $key ) {
			if ( ! Sequence_Options::valid_affix( $key, $options[ $key ] ) ) {
				$errors[ $key ] = $this->get_form_labels()[ $key ]['description'];
			}
		}
		if ( null === $digits || $digits < 1 || $digits > Sequence_Options::MAX_DIGITS ) {
			/* translators: %d: Maximum padding width. */
			$errors['digits'] = sprintf( __( 'Enter a whole number from 1 to %d.', 'bauhaus-extra-metadata-for-tainacan' ), Sequence_Options::MAX_DIGITS );
		}
		if ( null === Sequence_Options::parse_number( $options['start'] ) ) {
			/* translators: %d: Largest supported integer. */
			$errors['start'] = sprintf( __( 'Enter a whole number from 0 to %d.', 'bauhaus-extra-metadata-for-tainacan' ), PHP_INT_MAX );
		}
		return $errors ?: true;
	}

	/**
	 * Applies Reject before Tainacan writes the value, holding the same lock
	 * used by generated IDs until the write is visible to other requests.
	 *
	 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata Value being saved.
	 * @return bool
	 */
	public function validate( \Tainacan\Entities\Item_Metadata_Entity $item_metadata ) {
		$result = Reject_Guard::get_instance()->validate( $item_metadata );
		if ( true === $result ) {
			return true;
		}

		$reason = $result->get_error_code();
		if ( 'duplicate' === $reason ) {
			$this->add_error( __( 'This Sequential ID is unavailable.', 'bauhaus-extra-metadata-for-tainacan' ) );
		} elseif ( in_array( $reason, array( 'timeout', 'busy' ), true ) ) {
			$this->add_error( __( 'Numbering is busy. Please retry this update shortly.', 'bauhaus-extra-metadata-for-tainacan' ) );
		} else {
			$this->add_error( __( 'The Sequential ID could not be verified. Please try again.', 'bauhaus-extra-metadata-for-tainacan' ) );
		}
		return false;
	}

	/** Keep plain-text exports and the editor consistent with the preview. */
	public static function plain_value( $value, $entity ) {
		if ( is_string( $value ) && false === strpos( $value, '&' ) ) {
			return $value;
		}
		$field = $entity->get_metadatum();
		if ( ! $field || self::class !== $field->get_metadata_type() ) {
			return $value;
		}
		return is_array( $value ) ? array_map( array( Sequence_Format::class, 'from_storage' ), $value ) : Sequence_Format::from_storage( $value );
	}

	/** Leave Tainacan's separate HTML representation escaped. */
	public static function plain_item_value( $data, $entity ) {
		if ( isset( $data['value'] ) ) {
			$data['value'] = self::plain_value( $data['value'], $entity );
		}
		return $data;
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
