<?php
/**
 * Minimal WordPress + Tainacan stand-ins used by the unit tests.
 *
 * These emulate just enough behaviour for the plugin's logic under test; they
 * are not faithful reimplementations. Bracketed namespace syntax lets one file
 * declare both global-namespace WordPress functions and namespaced Tainacan
 * classes.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace {

	// ---- Database (minimal $wpdb fake; tests preset canned results) ----

	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' ); // Real wpdb defines this global constant.
	}

	if ( ! class_exists( 'Bemft_Fake_Wpdb' ) ) {
		/**
		 * Just enough wpdb surface for the plugin's queries: prepare() does
		 * placeholder substitution and the fetch methods return whatever the test
		 * staged in $results (keyed by method name).
		 */
		class Bemft_Fake_Wpdb {

			const ARRAY_A = 'ARRAY_A';

			/** @var string */
			public $postmeta = 'wp_postmeta';

			/** @var array method name => canned return value */
			public $results = array();

			public function prepare( $query, ...$args ) {
				foreach ( $args as $arg ) {
					$query = preg_replace(
						'/%[sd]/',
						is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'",
						$query,
						1
					);
				}
				return $query;
			}
			public function get_results( $query, $mode = null ) {
				unset( $query );
				return isset( $this->results['get_results'] ) ? $this->results['get_results'] : array();
			}
			public function get_var( $query = null ) {
				unset( $query );
				return isset( $this->results['get_var'] ) ? $this->results['get_var'] : null;
			}
			public function get_col( $query = null ) {
				unset( $query );
				return isset( $this->results['get_col'] ) ? $this->results['get_col'] : array();
			}
		}
	}

	// ---- Hooks / assets ----

	if ( ! function_exists( 'add_action' ) ) {
		function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
	}
	if ( ! function_exists( 'wp_enqueue_style' ) ) {
		function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
			$GLOBALS['_bemft_enqueued_styles'][] = $handle;
		}
	}
	if ( ! function_exists( 'wp_script_is' ) ) {
		function wp_script_is( $handle, $status = 'enqueued' ) {
			return ! empty( $GLOBALS['_bemft_tainacan_admin'] );
		}
	}
	if ( ! function_exists( 'wp_enqueue_editor' ) ) {
		function wp_enqueue_editor() {
			$GLOBALS['_bemft_editor_enqueued'] = true;
		}
	}

	// ---- Shortcode API ----

	if ( ! function_exists( 'add_shortcode' ) ) {
		function add_shortcode( $tag, $callback ) {}
	}
	if ( ! function_exists( 'shortcode_atts' ) ) {
		function shortcode_atts( $defaults, $atts, $shortcode = '' ) {
			$atts = (array) $atts;
			$out  = array();
			foreach ( $defaults as $name => $default ) {
				$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
			}
			return $out;
		}
	}

	// ---- Escaping / i18n ----

	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url, $protocols = null, $_context = 'display' ) {
			return trim( (string) $url );
		}
	}
	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return htmlspecialchars( (string) $text, ENT_NOQUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = 'default' ) {
			return $text;
		}
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = 'default' ) {
			return htmlspecialchars( (string) $text, ENT_NOQUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $tag, $value ) {
			return $value;
		}
	}

	// ---- Protocol handling ----

	if ( ! function_exists( 'wp_allowed_protocols' ) ) {
		function wp_allowed_protocols() {
			return array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' );
		}
	}
	if ( ! function_exists( 'wp_kses_bad_protocol' ) ) {
		function wp_kses_bad_protocol( $string, $allowed ) {
			$string = trim( (string) $string );
			if ( preg_match( '/^([a-z][a-z0-9+.\-]*)\s*:/i', $string, $matches ) ) {
				$scheme = strtolower( $matches[1] );
				if ( ! in_array( $scheme, $allowed, true ) ) {
					return preg_replace( '/^[a-z][a-z0-9+.\-]*\s*:/i', '', $string );
				}
			}
			return $string;
		}
	}

	// ---- wp_kses (simplified: keep only allowlisted tags) ----

	if ( ! function_exists( 'wp_kses' ) ) {
		function wp_kses( $string, $allowed_html, $allowed_protocols = array() ) {
			$tags    = array_keys( (array) $allowed_html );
			$allowed = '<' . implode( '><', $tags ) . '>';
			return strip_tags( (string) $string, $allowed );
		}
	}
}

namespace Tainacan\Metadata_Types {

	if ( ! class_exists( 'Tainacan\\Metadata_Types\\Metadata_Type' ) ) {
		/**
		 * Minimal Metadata_Type base: records the properties a type sets so tests
		 * can assert them.
		 */
		abstract class Metadata_Type {
			public $primitive_type;
			public $component;
			public $form_component = false;
			public $name;
			public $description;
			public $sortable = true;
			public $preview_template;
			public $default_options = array();

			public function __construct() {}
			public function set_primitive_type( $v ) {
				$this->primitive_type = $v; }
			public function set_component( $v ) {
				$this->component = $v; }
			public function set_form_component( $v ) {
				$this->form_component = $v; }
			public function set_manage_multiple_input( $v ) {}
			public function set_name( $v ) {
				$this->name = $v; }
			public function set_description( $v ) {
				$this->description = $v; }
			public function set_sortable( $v ) {
				$this->sortable = $v; }
			public function set_preview_template( $v ) {
				$this->preview_template = $v; }
			public function set_default_options( array $options ) {
				$this->default_options = $options; }
			public function get_component() {
				return $this->component; }
			public function get_name() {
				return $this->name; }
		}
	}
}

namespace Tainacan\Entities {

	if ( ! class_exists( 'Tainacan\\Entities\\Item_Metadata_Entity' ) ) {
		/**
		 * Minimal Item_Metadata_Entity for exercising a type's validate() and
		 * get_value_as_html().
		 */
		class Item_Metadata_Entity {
			private $value;
			private $multiple;
			private $metadatum;
			private $item;

			public function __construct( $value = '', $multiple = false, $metadatum = null, $item = null ) {
				$this->value     = $value;
				$this->multiple  = $multiple;
				$this->metadatum = $metadatum;
				$this->item      = $item;
			}
			public function get_value() {
				return $this->value; }
			public function set_value( $value ) {
				$this->value = $value; }
			public function is_multiple() {
				return $this->multiple; }
			public function get_metadatum() {
				return $this->metadatum; }
			public function get_item() {
				return $this->item; }
			public function get_multivalue_prefix() {
				return ''; }
			public function get_multivalue_suffix() {
				return ''; }
			public function get_multivalue_separator() {
				return ', '; }
		}
	}

	if ( ! class_exists( 'Tainacan\\Entities\\Stub_Metadatum' ) ) {
		/**
		 * Tiny metadatum stub for the multiple-value rendering path.
		 */
		class Stub_Metadatum {
			private $html_formatting;
			public function __construct( $html_formatting = '' ) {
				$this->html_formatting = $html_formatting;
			}
			public function get_html_formatting() {
				return $this->html_formatting;
			}
		}
	}
}
