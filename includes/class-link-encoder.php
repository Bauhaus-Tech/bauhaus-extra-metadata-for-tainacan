<?php
/**
 * Encodes and decodes links so they survive Tainacan's metadata sanitization.
 *
 * Tainacan's repository strips every <a> tag from metadata values on save
 * (Repository::sanitize_value() calls wp_kses() with the 'post' allowlist minus
 * "a"). To let the HTML metadata type keep links, we convert each <a> into a
 * bracket token before Tainacan sanitizes it, and convert it back to a real <a>
 * on output. The token survives wp_kses() because it contains no HTML tags.
 *
 * Token format: [bauhaus_tnc_link h="<base64url(href)>"]<inner html>[/bauhaus_tnc_link]
 *
 * The href is base64url-encoded so it can only ever contain [A-Za-z0-9_-]. That
 * guarantees no URL — however exotic its query string, quotes, brackets, spaces
 * or unicode — can break the token or leak special characters, and it makes the
 * decode regex unambiguous.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */

namespace Bauhaus\ExtraMetadataForTainacan;

defined( 'ABSPATH' ) || die( 'No script kiddies please!' );

/**
 * Converts <a> tags to/from a kses-safe bracket token.
 */
class Link_Encoder {

	/**
	 * Shortcode / token tag name.
	 *
	 * @var string
	 */
	const TAG = 'bauhaus_tnc_link';

	/**
	 * Registers the token as a real shortcode.
	 *
	 * This is only a safety net: if a token ever leaks into a context that runs
	 * do_shortcode()/the_content (it should not, because every Tainacan-native
	 * read path decodes it), it renders as a real link instead of showing raw
	 * brackets to visitors.
	 *
	 * @return void
	 */
	public static function register_shortcode() {
		add_shortcode( self::TAG, array( __CLASS__, 'render_shortcode' ) );
	}

	/**
	 * Renders the shortcode form of a link.
	 *
	 * @param array       $atts    Shortcode attributes (expects 'h' = base64url href).
	 * @param string|null $content Inner HTML.
	 * @return string
	 */
	public static function render_shortcode( $atts, $content = null ) {
		$atts = shortcode_atts( array( 'h' => '' ), $atts, self::TAG );
		$href = self::b64url_decode( (string) $atts['h'] );

		return self::build_anchor( $href, (string) $content );
	}

	/**
	 * Replaces every <a> element in an HTML string with a bracket token.
	 *
	 * Idempotent: a string that contains only tokens (no <a>) is returned
	 * unchanged, so re-saving already-encoded content does not double-encode.
	 * Links with a disallowed protocol are unwrapped (the visible text is kept,
	 * the link dropped).
	 *
	 * @param string $html Raw HTML that may contain <a> tags.
	 * @return string HTML with <a> tags replaced by tokens.
	 */
	public static function encode( $html ) {
		if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$dom = self::load_dom( $html );
		if ( null === $dom ) {
			return $html;
		}

		$anchors = iterator_to_array( $dom->getElementsByTagName( 'a' ) );
		if ( empty( $anchors ) ) {
			return $html;
		}

		$map   = array();
		$index = 0;

		foreach ( $anchors as $anchor ) {
			$parent = $anchor->parentNode;
			if ( null === $parent ) {
				continue;
			}

			$href     = $anchor->getAttribute( 'href' );
			$safe_url = self::sanitize_href( $href );

			if ( '' !== $safe_url ) {
				$open_marker  = '{{TNC_OPEN_' . $index . '}}';
				$close_marker = '{{TNC_CLOSE_' . $index . '}}';

				$map[ $open_marker ]  = '[' . self::TAG . ' h="' . self::b64url_encode( $safe_url ) . '"]';
				$map[ $close_marker ] = '[/' . self::TAG . ']';

				$parent->insertBefore( $dom->createTextNode( $open_marker ), $anchor );
				// Move the link's children out so their formatting (e.g. <strong>) is preserved verbatim.
				while ( $anchor->firstChild ) {
					$parent->insertBefore( $anchor->firstChild, $anchor );
				}
				$parent->insertBefore( $dom->createTextNode( $close_marker ), $anchor );

				++$index;
			} else {
				// Disallowed/empty href: unwrap, keeping the visible text.
				while ( $anchor->firstChild ) {
					$parent->insertBefore( $anchor->firstChild, $anchor );
				}
			}

			$parent->removeChild( $anchor );
		}

		$out = self::serialize_dom( $dom );

		// Swap markers for the real bracket tokens. Markers are plain text nodes,
		// so DOM serialization leaves them intact; str_replace injects the tokens
		// (which carry raw inner HTML boundaries) verbatim.
		return strtr( $out, $map );
	}

	/**
	 * Replaces every link token with a real, sanitized <a> tag.
	 *
	 * @param string $content Stored value that may contain tokens.
	 * @return string HTML with tokens expanded to <a> tags.
	 */
	public static function decode( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, '[' . self::TAG ) ) {
			return $content;
		}

		$pattern = '/\[' . self::TAG . ' h="([A-Za-z0-9_\-]*)"\]([\s\S]*?)\[\/' . self::TAG . '\]/';

		return preg_replace_callback(
			$pattern,
			static function ( $matches ) {
				$href = self::b64url_decode( $matches[1] );
				return self::build_anchor( $href, $matches[2] );
			},
			$content
		);
	}

	/**
	 * Builds a safe anchor, or returns just the inner content if the href is invalid.
	 *
	 * @param string $href  Decoded, not-yet-escaped URL.
	 * @param string $inner Inner HTML (already limited to safe tags upstream).
	 * @return string
	 */
	private static function build_anchor( $href, $inner ) {
		$safe_url = self::sanitize_href( $href );
		if ( '' === $safe_url ) {
			return $inner;
		}

		return '<a href="' . esc_url( $safe_url ) . '" target="_blank" rel="noopener noreferrer">' . $inner . '</a>';
	}

	/**
	 * Validates an href against WordPress' allowed protocols (plus root-relative URLs).
	 *
	 * @param string $href Raw href.
	 * @return string The href if allowed, or '' if it must be dropped.
	 */
	private static function sanitize_href( $href ) {
		$href = trim( (string) $href );
		if ( '' === $href ) {
			return '';
		}

		// Allow root-relative and anchor/query-only links.
		if ( '/' === $href[0] || '#' === $href[0] || '?' === $href[0] ) {
			return $href;
		}

		$clean = wp_kses_bad_protocol( $href, wp_allowed_protocols() );

		// wp_kses_bad_protocol strips a disallowed scheme, which would silently
		// change the target; treat any such change as "drop the link".
		return ( $clean === $href ) ? $href : '';
	}

	/**
	 * Loads an HTML fragment into a DOMDocument wrapped in a UTF-8 container.
	 *
	 * @param string $html HTML fragment.
	 * @return \DOMDocument|null
	 */
	private static function load_dom( $html ) {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null;
		}

		$dom      = new \DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );

		// The XML encoding hint keeps multibyte characters intact; the wrapper
		// <div> gives us a single root to serialize back from.
		$loaded = $dom->loadHTML(
			'<?xml encoding="utf-8"?><div>' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		);

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $loaded ? $dom : null;
	}

	/**
	 * Serializes the inner HTML of the wrapper node back to a string.
	 *
	 * @param \DOMDocument $dom Document previously produced by load_dom().
	 * @return string
	 */
	private static function serialize_dom( $dom ) {
		// The wrapper is the first element node (getElementById is unreliable
		// without a DTD). Skip the XML-encoding processing instruction.
		$root = null;
		foreach ( $dom->childNodes as $node ) {
			if ( XML_ELEMENT_NODE === $node->nodeType ) {
				$root = $node;
				break;
			}
		}

		if ( null === $root ) {
			return $dom->saveHTML();
		}

		$out = '';
		foreach ( $root->childNodes as $child ) {
			$out .= $dom->saveHTML( $child );
		}

		return $out;
	}

	/**
	 * Base64url-encodes a string (no padding).
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function b64url_encode( $value ) {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	/**
	 * Decodes a base64url string produced by b64url_encode().
	 *
	 * @param string $value Base64url value.
	 * @return string
	 */
	public static function b64url_decode( $value ) {
		$decoded = base64_decode( strtr( $value, '-_', '+/' ), true );
		return false === $decoded ? '' : $decoded;
	}
}
