<?php
/**
 * Immutable description of one metadata type this plugin contributes to Tainacan.
 *
 * Separates the *registration data* (what Tainacan and WordPress need to wire the
 * type up) from the *type behaviour* (the Metadata_Type subclass). Adding a new
 * type is then a matter of constructing one of these and handing it to the
 * registry — no changes to the wiring code.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Value object holding everything needed to register a metadata type.
 */
class Type_Registration {

	/**
	 * Fully-qualified Metadata_Type subclass name (stored by Tainacan per metadatum).
	 *
	 * @var string
	 */
	private $class_name;

	/**
	 * Unique script/style handle.
	 *
	 * @var string
	 */
	private $handle;

	/**
	 * Absolute URL of the type's admin JavaScript (registers the Vue component).
	 *
	 * @var string
	 */
	private $script_url;

	/**
	 * Absolute URL of the type's admin stylesheet, or null.
	 *
	 * @var string|null
	 */
	private $style_url;

	/**
	 * Whether this type needs the WordPress rich-text editor (TinyMCE) loaded.
	 *
	 * @var bool
	 */
	private $requires_editor;

	/**
	 * @param string      $class_name      Metadata_Type subclass FQCN.
	 * @param string      $handle          Unique script/style handle.
	 * @param string      $script_url      Absolute URL to the admin JS.
	 * @param string|null $style_url       Absolute URL to the admin CSS, or null.
	 * @param bool        $requires_editor Whether the type needs TinyMCE.
	 */
	public function __construct( $class_name, $handle, $script_url, $style_url = null, $requires_editor = false ) {
		$this->class_name      = $class_name;
		$this->handle          = $handle;
		$this->script_url      = $script_url;
		$this->style_url       = $style_url;
		$this->requires_editor = (bool) $requires_editor;
	}

	/**
	 * @return string
	 */
	public function class_name() {
		return $this->class_name;
	}

	/**
	 * @return string
	 */
	public function handle() {
		return $this->handle;
	}

	/**
	 * @return string
	 */
	public function script_url() {
		return $this->script_url;
	}

	/**
	 * @return string|null
	 */
	public function style_url() {
		return $this->style_url;
	}

	/**
	 * @return bool
	 */
	public function requires_editor() {
		return $this->requires_editor;
	}
}
