/**
 * Sequential ID metadata type — Vue components for Tainacan.
 *
 * Registers two components on window.tainacan_extra_components (picked up by the
 * Tainacan admin app before it boots):
 *
 *  - bauhaus-metadatum-sequential-id      : the read-only value input. Shows the
 *    assigned identifier, or, for a not-yet-assigned item, a preview fetched from
 *    the plugin's REST endpoint with a note that it may change on save. It emits
 *    the empty string for unassigned items so the server assigns the authoritative
 *    number, and re-emits an existing value unchanged (sticky).
 *  - bauhaus-metadatum-form-sequential-id : the options form (prefix, suffix,
 *    digits, start number, numbering strategy).
 *
 * No build step: hand-written JS using Vue template strings (Tainacan ships the
 * Vue runtime compiler) and the globally-registered Buefy inputs.
 *
 * @package Bauhaus\ExtraMetadataForTainacan
 */
( function () {
	'use strict';

	window.tainacan_extra_components = window.tainacan_extra_components || {};

	/**
	 * Base URL of the WordPress REST API (…/wp-json/), derived from Tainacan's
	 * localized wp_api_url (…/wp-json/wp/v2/).
	 *
	 * @return {string}
	 */
	function restRoot() {
		if ( window.tainacan_plugin && window.tainacan_plugin.wp_api_url ) {
			return window.tainacan_plugin.wp_api_url.replace( /wp\/v2\/?$/, '' );
		}
		return '/wp-json/';
	}

	// ---- Value input (read-only) ----

	window.tainacan_extra_components[ 'bauhaus-metadatum-sequential-id' ] = {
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
			return {
				display: '',
				isPreview: false,
				loading: false,
				previewNote: 'Preview — the final number is assigned when you save and may change.',
				duplicateWarning: ''
			};
		},
		created: function () {
			var current = ( this.value === null || this.value === undefined ) ? '' : String( this.value );

			if ( current !== '' ) {
				// Already assigned: show it and keep it (sticky across re-saves).
				this.display = current;
				this.isPreview = false;
				this.$emit( 'update:value', current );
				this.fetchDuplicateWarning( current );
			} else {
				// Not assigned yet: the server will assign on save. Submit empty so
				// the preview is never mistaken for the authoritative value.
				this.isPreview = true;
				this.$emit( 'update:value', '' );
				this.fetchPreview();
			}
		},
		methods: {
			metadatumId: function () {
				return this.itemMetadatum && this.itemMetadatum.metadatum ? this.itemMetadatum.metadatum.id : null;
			},
			itemId: function () {
				return this.itemMetadatum && this.itemMetadatum.item ? this.itemMetadatum.item.id : null;
			},
			fetchHeaders: function () {
				var headers = { Accept: 'application/json' };
				if ( window.tainacan_user && window.tainacan_user.nonce ) {
					headers['X-WP-Nonce'] = window.tainacan_user.nonce;
				}
				return headers;
			},
			fetchPreview: function () {
				var self = this;
				var metadatumId = this.metadatumId();
				if ( ! metadatumId ) {
					return;
				}

				this.loading = true;
				window.fetch(
					restRoot() + 'bauhaus-extra-metadata/v1/sequential-id/' + metadatumId + '/preview',
					{ headers: this.fetchHeaders(), credentials: 'same-origin' }
				)
					.then( function ( response ) {
						return response.ok ? response.json() : null;
					} )
					.then( function ( data ) {
						if ( data && typeof data.next === 'string' ) {
							self.display = data.next;
						}
					} )
					.catch( function () { /* preview is best-effort */ } )
					.then( function () {
						self.loading = false;
					} );
			},
			fetchDuplicateWarning: function ( value ) {
				var self = this;
				var metadatumId = this.metadatumId();
				if ( ! metadatumId || ! value ) {
					return;
				}

				var query = '?value=' + encodeURIComponent( value );
				var itemId = this.itemId();
				if ( itemId ) {
					query += '&exclude_item=' + encodeURIComponent( itemId );
				}

				window.fetch(
					restRoot() + 'bauhaus-extra-metadata/v1/sequential-id/' + metadatumId + '/duplicates' + query,
					{ headers: this.fetchHeaders(), credentials: 'same-origin' }
				)
					.then( function ( response ) {
						return response.ok ? response.json() : null;
					} )
					.then( function ( data ) {
						if ( data && data.other_items > 0 ) {
							self.duplicateWarning = 'Warning: this identifier is also used by ' + data.other_items +
								( data.other_items === 1 ? ' other item.' : ' other items.' );
						}
					} )
					.catch( function () { /* warning is best-effort */ } );
			}
		},
		template:
			'<div class="bauhaus-sequential-id-metadatum">' +
				'<input' +
					' type="text"' +
					' class="input bauhaus-sequential-id-metadatum__input"' +
					' readonly' +
					' :disabled="disabled"' +
					' :value="loading ? \'…\' : display"' +
					' :aria-label="isPreview ? previewNote : \'\'">' +
				'<p v-if="isPreview" class="help bauhaus-sequential-id-metadatum__note">{{ previewNote }}</p>' +
				'<p v-if="duplicateWarning" class="help is-danger has-text-danger bauhaus-sequential-id-metadatum__warning">{{ duplicateWarning }}</p>' +
			'</div>'
	};

	// ---- Options form ----

	window.tainacan_extra_components[ 'bauhaus-metadatum-form-sequential-id' ] = {
		props: {
			value: [ String, Object, Array ],
			metadatum: {
				type: Object,
				default: null
			}
		},
		emits: [
			'update:value',
			'close'
		],
		data: function () {
			var options = ( this.value && typeof this.value === 'object' ) ? this.value : {};
			return {
				prefix: options.prefix !== undefined ? options.prefix : '',
				suffix: options.suffix !== undefined ? options.suffix : '',
				digits: options.digits !== undefined && options.digits !== '' ? Number( options.digits ) : 5,
				start: options.start !== undefined && options.start !== '' ? Number( options.start ) : 1,
				strategy: options.strategy === 'gap' ? 'gap' : 'increment',
				duplicatePolicy: ( options.duplicate_policy === 'reject' || options.duplicate_policy === 'reassign' ) ? options.duplicate_policy : 'allow',
				duplicateCount: null
			};
		},
		created: function () {
			this.fetchDuplicateCount();
		},
		watch: {
			prefix: function () { this.emitOptions(); },
			suffix: function () { this.emitOptions(); },
			digits: function () { this.emitOptions(); },
			start: function () { this.emitOptions(); },
			strategy: function () { this.emitOptions(); },
			duplicatePolicy: function () { this.emitOptions(); }
		},
		methods: {
			fetchDuplicateCount: function () {
				var self = this;

				// The metadatum id is only available when editing an existing
				// metadatum; Tainacan versions that do not pass the prop simply get
				// no badge (best-effort).
				if ( ! this.metadatum || ! this.metadatum.id ) {
					return;
				}

				var headers = { Accept: 'application/json' };
				if ( window.tainacan_user && window.tainacan_user.nonce ) {
					headers['X-WP-Nonce'] = window.tainacan_user.nonce;
				}

				window.fetch(
					restRoot() + 'bauhaus-extra-metadata/v1/sequential-id/' + this.metadatum.id + '/duplicates',
					{ headers: headers, credentials: 'same-origin' }
				)
					.then( function ( response ) {
						return response.ok ? response.json() : null;
					} )
					.then( function ( data ) {
						if ( data && data.count > 0 ) {
							self.duplicateCount = data.count;
						}
					} )
					.catch( function () { /* badge is best-effort */ } );
			},
			label: function ( key ) {
				return this.$i18n.getHelperTitle( 'bauhaus-metadatum-sequential-id', key );
			},
			help: function ( key ) {
				return this.$i18n.getHelperMessage( 'bauhaus-metadatum-sequential-id', key );
			},
			emitOptions: function () {
				this.$emit( 'update:value', {
					prefix: this.prefix,
					suffix: this.suffix,
					digits: this.digits,
					start: this.start,
					strategy: this.strategy,
					duplicate_policy: this.duplicatePolicy
				} );
			}
		},
		template:
			'<section class="bauhaus-sequential-id-form">' +
				'<p v-if="duplicateCount" class="help is-danger has-text-danger bauhaus-sequential-id-form__warning">' +
					'Warning: {{ duplicateCount }} duplicated identifier value(s) exist among items already using this field.' +
				'</p>' +
				'<b-field :label="label(\'prefix\')">' +
					'<b-input v-model="prefix" name="prefix"></b-input>' +
				'</b-field>' +
				'<b-field :label="label(\'suffix\')">' +
					'<b-input v-model="suffix" name="suffix"></b-input>' +
				'</b-field>' +
				'<b-field :label="label(\'digits\')" :message="help(\'digits\')">' +
					'<b-numberinput v-model="digits" name="digits" min="1" step="1" controls-position="compact"></b-numberinput>' +
				'</b-field>' +
				'<b-field :label="label(\'start\')" :message="help(\'start\')">' +
					'<b-numberinput v-model="start" name="start" step="1" controls-position="compact"></b-numberinput>' +
				'</b-field>' +
				'<b-field :label="label(\'strategy\')" :message="help(\'strategy\')">' +
					'<b-select v-model="strategy" name="strategy" expanded>' +
						'<option value="increment">Always increment (never reuse)</option>' +
						'<option value="gap">Fill gaps (reuse deleted numbers)</option>' +
					'</b-select>' +
				'</b-field>' +
				'<b-field :label="label(\'duplicate_policy\')" :message="help(\'duplicate_policy\')">' +
					'<b-select v-model="duplicatePolicy" name="duplicate_policy" expanded>' +
						'<option value="allow">Allow duplicates (accept values as typed)</option>' +
						'<option value="reject">Reject saves/imports that collide</option>' +
						'<option value="reassign">Replace on collision with the next number</option>' +
					'</b-select>' +
				'</b-field>' +
			'</section>'
	};
} )();
