/**
 * Formatted Text metadata type — value input component for Tainacan.
 *
 * Registers a Vue 3 component on window.tainacan_extra_components, which the
 * Tainacan admin app picks up and registers before it boots. The component wraps
 * a constrained WordPress TinyMCE editor (bold, italic, lists, links).
 *
 * Links are stored as [bauhaus_tnc_link h="base64url"]…[/bauhaus_tnc_link] tokens so they survive
 * Tainacan's server-side sanitizer (which strips <a>). The PHP side encodes on
 * save and decodes on output; here we only decode incoming tokens so the editor
 * shows real links, and emit plain HTML — the server re-encodes it.
 *
 * No build step: this is hand-written ES5-compatible JS using a Vue template
 * string (Tainacan ships the Vue runtime compiler).
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */
( function () {
	'use strict';

	window.tainacan_extra_components = window.tainacan_extra_components || {};

	var instanceCounter = 0;

	/**
	 * Minimal debounce (avoids depending on a global lodash being present).
	 *
	 * @param {Function} fn    Callback.
	 * @param {number}   delay Milliseconds.
	 * @return {Function}
	 */
	function debounce( fn, delay ) {
		var timer = null;
		return function () {
			var context = this;
			var args = arguments;
			if ( timer ) {
				clearTimeout( timer );
			}
			timer = setTimeout( function () {
				fn.apply( context, args );
			}, delay );
		};
	}

	/**
	 * Decodes a base64url string to a UTF-8 string.
	 *
	 * @param {string} value Base64url value.
	 * @return {string}
	 */
	function base64UrlDecode( value ) {
		var normalized = String( value ).replace( /-/g, '+' ).replace( /_/g, '/' );
		while ( normalized.length % 4 ) {
			normalized += '=';
		}
		try {
			var binary = window.atob( normalized );
			var bytes = new Uint8Array( binary.length );
			for ( var i = 0; i < binary.length; i++ ) {
				bytes[ i ] = binary.charCodeAt( i );
			}
			if ( window.TextDecoder ) {
				return new TextDecoder( 'utf-8' ).decode( bytes );
			}
			return decodeURIComponent( escape( binary ) );
		} catch ( e ) {
			return '';
		}
	}

	/**
	 * Escapes a string for use in a double-quoted HTML attribute.
	 *
	 * @param {string} value Raw value.
	 * @return {string}
	 */
	function escapeAttribute( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	/**
	 * Converts stored link tokens back into real <a> tags for editing/display.
	 *
	 * @param {string} html Stored HTML that may contain tokens.
	 * @return {string}
	 */
	function decodeLinks( html ) {
		if ( ! html || html.indexOf( '[bauhaus_tnc_link' ) === -1 ) {
			return html || '';
		}
		return String( html ).replace(
			/\[bauhaus_tnc_link h="([A-Za-z0-9_-]*)"\]([\s\S]*?)\[\/bauhaus_tnc_link\]/g,
			function ( match, encodedHref, inner ) {
				var href = base64UrlDecode( encodedHref );
				if ( ! href ) {
					return inner;
				}
				return '<a href="' + escapeAttribute( href ) + '" target="_blank" rel="noopener noreferrer">' + inner + '</a>';
			}
		);
	}

	/**
	 * Whether the WordPress TinyMCE editor API is available.
	 *
	 * @return {boolean}
	 */
	function hasWpEditor() {
		return !! ( window.wp && window.wp.editor && typeof window.wp.editor.initialize === 'function' );
	}

	window.tainacan_extra_components[ 'bauhaus-metadatum-formatted-text' ] = {
		props: {
			itemMetadatum: Object,
			value: [ String, Number, Array ],
			disabled: {
				type: Boolean,
				default: false
			}
		},
		emits: [
			'update:value',
			'blur',
			'mobile-special-focus'
		],
		data: function () {
			instanceCounter++;
			return {
				editorId: 'bauhaus-formatted-text-metadatum-' + instanceCounter,
				localValue: '',
				useRichEditor: hasWpEditor(),
				editorReady: false
			};
		},
		created: function () {
			var initial = ( typeof this.value === 'string' ) ? this.value : '';
			// Show real links in the editor; the server re-encodes them on save.
			this.localValue = decodeLinks( initial );
		},
		mounted: function () {
			var self = this;
			if ( this.useRichEditor ) {
				this.$nextTick( function () {
					self.initEditor();
				} );
			}
		},
		beforeUnmount: function () {
			this.destroyEditor();
		},
		methods: {
			initEditor: function () {
				var self = this;

				if ( ! hasWpEditor() ) {
					this.useRichEditor = false;
					return;
				}

				window.wp.editor.initialize( this.editorId, {
					mediaButtons: false,
					quicktags: false,
					tinymce: {
						menubar: false,
						statusbar: false,
						branding: false,
						toolbar1: 'bold italic bullist numlist link unlink',
						plugins: 'lists link paste',
						paste_as_text: false,
						// Constrain what the editor keeps to the allowlist the server enforces.
						valid_elements: 'p,br,strong/b,em/i,ul,ol,li,a[href|target|rel|title]',
						default_link_target: '_blank',
						target_list: false,
						link_title: false,
						link_context_toolbar: true,
						readonly: self.disabled ? 1 : 0,
						setup: function ( editor ) {
							editor.on( 'init', function () {
								editor.setContent( self.localValue || '' );
								self.editorReady = true;
							} );

							var emit = debounce( function () {
								self.onEditorChange( editor.getContent() );
							}, 500 );

							editor.on( 'input change keyup undo redo SetContent NodeChange ExecCommand', function () {
								if ( self.editorReady ) {
									emit();
								}
							} );

							editor.on( 'blur', function () {
								// Flush pending changes immediately on blur, then notify.
								if ( self.editorReady ) {
									self.onEditorChange( editor.getContent() );
								}
								self.$emit( 'blur' );
							} );

							editor.on( 'focus', function () {
								self.$emit( 'mobile-special-focus' );
							} );
						}
					}
				} );
			},
			destroyEditor: function () {
				if ( this.useRichEditor && hasWpEditor() ) {
					try {
						window.wp.editor.remove( this.editorId );
					} catch ( e ) {
						// Editor may already be gone; ignore.
					}
				}
				this.editorReady = false;
			},
			onEditorChange: function ( html ) {
				this.localValue = html;
				// Emit plain HTML; the PHP validate() step tokenizes links before storage.
				this.$emit( 'update:value', html );
			},
			onFallbackInput: function ( event ) {
				this.onEditorChange( event.target.value );
			},
			onFallbackBlur: function () {
				this.$emit( 'blur' );
			}
		},
		template:
			'<div class="bauhaus-formatted-text-metadatum">' +
				'<textarea' +
					' :id="editorId"' +
					' class="bauhaus-formatted-text-metadatum__textarea"' +
					' :class="{ \'bauhaus-formatted-text-metadatum__textarea--fallback\': !useRichEditor }"' +
					' :disabled="disabled"' +
					' :value="localValue"' +
					' @input="!useRichEditor ? onFallbackInput($event) : null"' +
					' @blur="!useRichEditor ? onFallbackBlur() : null"' +
					' :placeholder="itemMetadatum && itemMetadatum.metadatum && itemMetadatum.metadatum.placeholder ? itemMetadatum.metadatum.placeholder : \'\'"' +
				'></textarea>' +
			'</div>'
	};
} )();
