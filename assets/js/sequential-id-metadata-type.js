/**
 * Sequential ID metadata type — Vue components for Tainacan.
 *
 * Registers two components on window.tainacan_extra_components (picked up by the
 * Tainacan admin app before it boots):
 *
 *  - bauhaus-metadatum-sequential-id      : the read-only value input. Shows the
 *    assigned identifier, or, for a not-yet-assigned item, a preview fetched from
 *    the plugin's REST endpoint with a note that it may change on save. The
 *    component only displays values; assignment happens on the server.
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

	const { __, _n, sprintf } = window.wp.i18n;

	window.tainacan_extra_components = window.tainacan_extra_components || {};

	// The editor may navigate away after saving, so report failures at app level.
	window.tainacan_extra_plugins = window.tainacan_extra_plugins || {};
	window.tainacan_extra_plugins.bemftSequenceErrors = {
		install: function ( app ) {
			const globals = app.config.globalProperties;
			// Tainacan creates a child on drop, before there is a form to show errors in.
			globals.$store.subscribeAction( {
				error: function ( { type, payload }, state, response ) {
					if ( type !== 'metadata/sendMetadatum' || payload.metadatumType !== 'Bauhaus\\ExtraMetadataForTainacan\\Metadata_Types\\Sequential_Id' ) {
						return;
					}
					const reason = response?.data?.errors?.[0]?.metadata_type_options?.parent;
					if ( reason ) {
						globals.$claimApiError?.( response );
						const message = document.createElement( 'div' );
						message.textContent = reason;
						globals.$buefy.snackbar.open( { type: 'is-danger', message: message.innerHTML } );
					}
				}
			} );
			globals.$store.subscribe( function ( { type, payload } ) {
				if ( type !== 'item/setItem' || ! payload || ( ! payload.bemft_sequence_lock_errors && ! payload.bemft_sequence_exhausted && ! payload.bemft_sequence_invalid_format ) ) {
					return;
				}
				// Buefy renders the message as HTML. Keep field names and translations as text.
				const message = document.createElement( 'div' );
				const title = document.createElement( 'strong' );
				title.textContent = sprintf(
					/* translators: %d: Saved item ID. */
					__( 'Item #%d was saved, but some identifiers could not be generated.', 'bauhaus-extra-metadata-for-tainacan' ),
					Number( payload.id )
				);
				message.appendChild( title );
				function listFields( description, fields ) {
					const details = document.createElement( 'p' );
					details.textContent = description;
					const list = document.createElement( 'ul' );
					list.style.listStyle = 'disc inside';
					for ( const name of Object.values( fields ) ) {
						const field = document.createElement( 'li' );
						field.textContent = name;
						list.appendChild( field );
					}
					message.append( details, list );
				}
				if ( payload.bemft_sequence_invalid_format ) {
					listFields( __( 'Check the prefix and suffix for the following fields.', 'bauhaus-extra-metadata-for-tainacan' ), payload.bemft_sequence_invalid_format );
				}
				if ( payload.bemft_sequence_exhausted ) {
					listFields( __( 'No number is available. Check the counters for the following fields.', 'bauhaus-extra-metadata-for-tainacan' ), payload.bemft_sequence_exhausted );
				}
				if ( payload.bemft_sequence_lock_errors ) {
					listFields( __( 'Numbering was temporarily unavailable for the following fields.', 'bauhaus-extra-metadata-for-tainacan' ), payload.bemft_sequence_lock_errors );
					const retry = document.createElement( 'p' );
					retry.textContent = __( 'Save the item again to retry. Identifiers already assigned will be preserved.', 'bauhaus-extra-metadata-for-tainacan' );
					message.appendChild( retry );
				}
				globals.$buefy.snackbar.open( {
					type: 'is-danger',
					message: message.innerHTML,
					indefinite: true,
					queue: false
				} );
			} );
		}
	};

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
		inheritAttrs: false,
		props: {
			itemMetadatum: Object,
			inputId: String,
			value: [ String, Number, Array ],
			disabled: {
				type: Boolean,
				default: false
			}
		},
		data: function () {
			return {
				preview: '',
				previewError: '',
				loading: false,
				readOnlyNote: __( 'Read only. This ID is assigned automatically.', 'bauhaus-extra-metadata-for-tainacan' ),
				previewNote: __( 'Preview only. The final ID is assigned when you save.', 'bauhaus-extra-metadata-for-tainacan' ),
				duplicateWarnings: []
			};
		},
		computed: {
			identifiers: function () {
				const values = Array.isArray( this.value ) ? this.value : [ this.value ];
				return values.filter( value => value != null && value !== '' ).map( String );
			},
			isPreview: function () {
				return this.identifiers.length === 0;
			}
		},
		watch: {
			identifiers: {
				immediate: true,
				handler: function ( values ) {
					this.duplicateWarnings = [];
					if ( values.length ) {
						values.forEach( ( value, index ) => this.fetchDuplicateWarning( value, index, values ) );
					} else {
						this.fetchPreview();
					}
				}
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

				this.previewError = '';
				this.loading = true;
				window.fetch(
					restRoot() + 'bauhaus-extra-metadata/v1/sequential-id/' + metadatumId + '/preview',
					{ headers: this.fetchHeaders(), credentials: 'same-origin' }
				)
					.then( function ( response ) {
						return response.ok || response.status === 409 ? response.json() : null;
					} )
					.then( function ( data ) {
						if ( data && typeof data.next === 'string' ) {
							self.preview = data.next;
						} else if ( data?.code === 'bemft_sequence_exhausted' || data?.code === 'bemft_sequence_invalid_format' ) {
							self.preview = '';
							self.previewError = data.message;
						}
					} )
					.catch( function () { /* preview is best-effort */ } )
					.then( function () {
						self.loading = false;
					} );
			},
			fetchDuplicateWarning: function ( value, index, identifiers ) {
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
						if ( data && data.other_items > 0 && self.identifiers === identifiers ) {
							self.duplicateWarnings[index] = sprintf(
								/* translators: %d: Number of other items with this identifier. */
								_n( 'This identifier is also used by %d other item.', 'This identifier is also used by %d other items.', data.other_items, 'bauhaus-extra-metadata-for-tainacan' ),
								data.other_items
							);
						}
					} )
					.catch( function () { /* warning is best-effort */ } );
			}
		},
		template: `
			<div class="bauhaus-sequential-id-metadatum">
				<div v-for="(identifier, index) in isPreview ? [preview] : identifiers" :key="index" class="control is-clearfix">
					<input
						:id="index === 0 ? inputId : undefined"
						:aria-label="index > 0 ? itemMetadatum.metadatum.name : undefined"
							:aria-describedby="inputId + '-help' + (duplicateWarnings[index] ? ' ' + inputId + '-warning-' + index : '')"
						:disabled="disabled"
						:value="isPreview && loading ? '…' : identifier"
						class="input"
						type="text"
						readonly>
					<p v-if="duplicateWarnings[index]" :id="inputId + '-warning-' + index" class="help is-danger">{{ duplicateWarnings[index] }}</p>
				</div>
					<p :id="inputId + '-help'" class="help">{{ isPreview ? previewError || previewNote : readOnlyNote }}</p>
			</div>`
	};

	// ---- Options form ----

	window.tainacan_extra_components[ 'bauhaus-metadatum-form-sequential-id' ] = {
		props: {
			value: [ String, Object, Array ],
			errors: Object,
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
				start: options.start !== undefined && options.start !== '' ? options.start : 1,
				strategy: options.strategy === 'gap' ? 'gap' : 'increment',
				duplicatePolicy: ( options.duplicate_policy === 'reject' || options.duplicate_policy === 'reassign' ) ? options.duplicate_policy : 'allow',
				duplicateWarning: '',
				incrementOption: __( 'Always increment (never reuse)', 'bauhaus-extra-metadata-for-tainacan' ),
				gapOption: __( 'Fill gaps (reuse deleted numbers)', 'bauhaus-extra-metadata-for-tainacan' ),
				allowOption: __( 'Allow duplicates', 'bauhaus-extra-metadata-for-tainacan' ),
				rejectOption: __( 'Reject duplicate IDs', 'bauhaus-extra-metadata-for-tainacan' ),
				reassignOption: __( 'Replace on collision with the next number', 'bauhaus-extra-metadata-for-tainacan' )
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

				var url = restRoot() + 'bauhaus-extra-metadata/v1/sequential-id/' + this.metadatum.id + '/duplicates';
				window.fetch(
					url + ( url.includes( '?' ) ? '&' : '?' ) + 'count_only=1',
					{ headers: headers, credentials: 'same-origin' }
				)
					.then( function ( response ) {
						return response.ok ? response.json() : null;
					} )
					.then( function ( data ) {
						if ( data && data.count > 0 ) {
							self.duplicateWarning = sprintf(
								/* translators: %d: Number of identifiers that are used by multiple items. */
								_n( '%d identifier is used by multiple items.', '%d identifiers are used by multiple items.', data.count, 'bauhaus-extra-metadata-for-tainacan' ),
								data.count
							);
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
				'<p v-for="(error, key) in errors" :key="key" class="help is-danger">{{ error }}</p>' +
					'<p v-if="duplicateWarning" class="help is-danger">' +
						'{{ duplicateWarning }}' +
				'</p>' +
				'<b-field :label="label(\'prefix\')" :message="help(\'prefix\')">' +
					'<b-input v-model="prefix" name="prefix" pattern="(?! ).{0,64}"></b-input>' +
				'</b-field>' +
				'<b-field :label="label(\'suffix\')" :message="help(\'suffix\')">' +
					'<b-input v-model="suffix" name="suffix" pattern="(?!.* $).{0,64}"></b-input>' +
				'</b-field>' +
				'<b-field :label="label(\'digits\')" :message="help(\'digits\')">' +
					'<b-numberinput v-model="digits" name="digits" min="1" max="64" step="1" controls-position="compact"></b-numberinput>' +
				'</b-field>' +
				'<b-field :label="label(\'start\')" :message="help(\'start\')">' +
					'<b-input v-model="start" name="start" inputmode="numeric" pattern="[0-9]+" required></b-input>' +
				'</b-field>' +
				'<b-field :label="label(\'strategy\')" :message="help(\'strategy\')">' +
					'<b-select v-model="strategy" name="strategy" expanded>' +
						'<option value="increment">{{ incrementOption }}</option>' +
						'<option value="gap">{{ gapOption }}</option>' +
					'</b-select>' +
				'</b-field>' +
				'<b-field :label="label(\'duplicate_policy\')" :message="help(\'duplicate_policy\')">' +
					'<b-select v-model="duplicatePolicy" name="duplicate_policy" expanded>' +
						'<option value="allow">{{ allowOption }}</option>' +
						'<option value="reject">{{ rejectOption }}</option>' +
						'<option value="reassign">{{ reassignOption }}</option>' +
					'</b-select>' +
				'</b-field>' +
			'</section>'
	};
} )();
