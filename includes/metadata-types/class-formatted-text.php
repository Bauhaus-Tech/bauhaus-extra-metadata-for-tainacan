<?php
/**
 * Formatted Text metadata type.
 *
 * A metadata type that stores a constrained set of formatted text (bold, italic,
 * ordered/unordered lists and links). Links are the key differentiator: Tainacan's
 * built-in text metadata strips <a> tags on save, so this type tokenizes links
 * before Tainacan sanitizes the value (see Link_Encoder) and restores them on output.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan\Metadata_Types;

use Bauhaus\ExtraMetadataForTainacan\Link_Encoder;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Class Formatted_Text
 *
 * Extends Tainacan's Metadata_Type base class. Instantiated by Tainacan via
 * `new $class_name()` once the class is registered; it is loaded manually by the
 * plugin (Tainacan's autoloader does not resolve classes outside its own tree).
 */
class Formatted_Text extends \Tainacan\Metadata_Types\Metadata_Type {

	/**
	 * Sets up the metadata type: component names, labels and preview.
	 */
	public function __construct() {
		parent::__construct();
		$this->set_primitive_type( 'string' );
		$this->set_component( 'bauhaus-metadatum-formatted-text' );
		// No extra options for this type, so no form component.
		$this->set_name( __( 'Formatted Text', 'bauhaus-extra-metadata-for-tainacan' ) );
		$this->set_description( __( 'A text field with basic formatting: bold, italic, lists and links.', 'bauhaus-extra-metadata-for-tainacan' ) );
		// Sorting items by a formatted-text blob is meaningless, so keep it out of the sort options.
		$this->set_sortable( false );
		$this->set_preview_template(
			'
			<div>
				<div class="control is-clearfix">
					<p><strong>' . esc_html__( 'Lorem ipsum', 'bauhaus-extra-metadata-for-tainacan' ) . '</strong> ' . esc_html__( 'dolor sit amet', 'bauhaus-extra-metadata-for-tainacan' ) . '</p>
					<ul>
						<li>' . esc_html__( 'Formatted list item', 'bauhaus-extra-metadata-for-tainacan' ) . '</li>
					</ul>
				</div>
			</div>
			'
		);
	}

	/**
	 * Validates and normalizes the value before it is saved.
	 *
	 * Tainacan calls this on the Item_Metadata_Entity right before the repository
	 * persists it, and mutating the value here sticks (the same object is inserted).
	 * We tokenize links so they survive Tainacan's sanitize_value(), which strips
	 * <a>. Formatting tags (b/strong, i/em, ul/ol/li) need no handling — they are
	 * already allowed by Tainacan's sanitizer.
	 *
	 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata The value being saved.
	 * @return bool Always true; the content is free-form.
	 */
	public function validate( \Tainacan\Entities\Item_Metadata_Entity $item_metadata ) {
		$value = $item_metadata->get_value();

		if ( is_array( $value ) ) {
			$value = array_map( array( Link_Encoder::class, 'encode' ), $value );
		} elseif ( is_string( $value ) ) {
			$value = Link_Encoder::encode( $value );
		}

		$item_metadata->set_value( $value );

		return true;
	}

	/**
	 * Renders the stored value as safe HTML for display.
	 *
	 * Decodes link tokens back to <a> tags and runs the result through wp_kses()
	 * with an allowlist that includes links, so the output is always safe
	 * regardless of what is stored.
	 *
	 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata The value to render.
	 * @return string
	 */
	public function get_value_as_html( \Tainacan\Entities\Item_Metadata_Entity $item_metadata ) {
		$value  = $item_metadata->get_value();
		$return = '';

		if ( is_array( $value ) && $item_metadata->is_multiple() ) {
			$html_formatting = $item_metadata->get_metadatum()->get_html_formatting();

			if ( 'list' === $html_formatting ) {
				$total = count( $value );
				if ( 1 === $total ) {
					$return .= $this->to_safe_html( reset( $value ) );
				} elseif ( $total > 1 ) {
					$return .= '<ul>';
					foreach ( $value as $element ) {
						$return .= '<li>' . $this->to_safe_html( $element ) . '</li>';
					}
					$return .= '</ul>';
				}
			} else {
				$total     = count( $value );
				$count     = 0;
				$prefix    = $item_metadata->get_multivalue_prefix();
				$suffix    = $item_metadata->get_multivalue_suffix();
				$separator = $item_metadata->get_multivalue_separator();

				foreach ( $value as $element ) {
					$return .= $prefix;
					$return .= $this->to_safe_html( $element );
					$return .= $suffix;
					++$count;
					if ( $count < $total ) {
						$return .= $separator;
					}
				}
			}
		} else {
			$return = $this->to_safe_html( $value );
		}

		/**
		 * Filters the HTML representation of a Formatted Text metadatum value.
		 *
		 * @param string                                   $return        The sanitized HTML.
		 * @param \Tainacan\Entities\Item_Metadata_Entity $item_metadata The item metadata entity.
		 */
		return apply_filters( 'bauhaus-extra-metadata-formatted-text-value-as-html', $return, $item_metadata );
	}

	/**
	 * Decodes link tokens and sanitizes a single value for output.
	 *
	 * @param mixed $value Stored value (expected string).
	 * @return string
	 */
	private function to_safe_html( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		return wp_kses( Link_Encoder::decode( $value ), self::allowed_html() );
	}

	/**
	 * The HTML tags/attributes allowed in a rendered value.
	 *
	 * Intentionally narrow: basic inline formatting, lists and links only.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
				'title'  => true,
			),
			'p'      => array(),
			'br'     => array(),
			'b'      => array(),
			'strong' => array(),
			'i'      => array(),
			'em'     => array(),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
		);
	}
}
