/**
 * Editor UI for the transcodely/video block.
 *
 * Plain ES5 with wp.element.createElement: no JSX, no build step, nothing
 * minified. The block is dynamic: the front end is rendered by PHP, so save()
 * returns null.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var registerBlockType = wp.blocks.registerBlockType;
	var blockEditor = wp.blockEditor;
	var components = wp.components;
	var apiFetch = wp.apiFetch;

	var ID_PATTERN = /^vid_[A-Za-z0-9_-]{1,40}$/;

	function formatDuration( seconds ) {
		if ( typeof seconds !== 'number' || ! isFinite( seconds ) || seconds <= 0 ) {
			return '';
		}
		var total = Math.round( seconds );
		var h = Math.floor( total / 3600 );
		var m = Math.floor( ( total % 3600 ) / 60 );
		var s = total % 60;
		var mm = h > 0 && m < 10 ? '0' + m : String( m );
		var ss = s < 10 ? '0' + s : String( s );
		return ( h > 0 ? h + ':' : '' ) + mm + ':' + ss;
	}

	/**
	 * Search box + list of the app's videos (thumbnail, title, duration).
	 */
	function VideoPicker( props ) {
		var searchState = useState( '' );
		var search = searchState[ 0 ];
		var setSearch = searchState[ 1 ];
		var resultState = useState( { loading: true, videos: [], error: '', truncated: false } );
		var result = resultState[ 0 ];
		var setResult = resultState[ 1 ];

		useEffect( function () {
			var cancelled = false;
			var timer = setTimeout( function () {
				setResult( { loading: true, videos: result.videos, error: '', truncated: false } );
				apiFetch( { path: '/transcodely/v1/videos?search=' + encodeURIComponent( search ) } )
					.then( function ( response ) {
						if ( ! cancelled ) {
							setResult( { loading: false, videos: response.videos || [], error: '', truncated: !! response.truncated } );
						}
					} )
					.catch( function ( error ) {
						if ( ! cancelled ) {
							setResult( { loading: false, videos: [], error: ( error && error.message ) || __( 'Could not load videos.', 'transcodely-video' ), truncated: false } );
						}
					} );
			}, 300 );
			return function () {
				cancelled = true;
				clearTimeout( timer );
			};
		}, [ search ] ); // eslint-disable-line react-hooks/exhaustive-deps

		var items = result.videos.map( function ( video ) {
			var selected = video.id === props.selectedId;
			return el(
				'li',
				{ key: video.id },
				el(
					components.Button,
					{
						className: 'transcodely-picker__item',
						isPressed: selected,
						onClick: function () {
							props.onSelect( video );
						},
						style: { display: 'flex', gap: '8px', width: '100%', height: 'auto', textAlign: 'left', padding: '4px' }
					},
					video.poster_url ? el( 'img', { src: video.poster_url, alt: '', width: 64, height: 36, style: { objectFit: 'cover', flex: '0 0 64px' } } ) : el( 'span', { style: { width: '64px', height: '36px', background: '#ddd', flex: '0 0 64px' } } ),
					el(
						'span',
						{ style: { display: 'flex', flexDirection: 'column', minWidth: 0 } },
						el( 'strong', { style: { overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, video.title || video.id ),
						el( 'small', null, [ formatDuration( video.duration_seconds ), video.visibility, video.status !== 'ready' ? video.status : '' ].filter( Boolean ).join( ' · ' ) )
					)
				)
			);
		} );

		return el(
			'div',
			{ className: 'transcodely-picker' },
			el( components.SearchControl || components.TextControl, {
				label: __( 'Search your Transcodely videos', 'transcodely-video' ),
				value: search,
				onChange: setSearch,
				__nextHasNoMarginBottom: true
			} ),
			result.loading ? el( components.Spinner, null ) : null,
			result.error ? el( components.Notice, { status: 'error', isDismissible: false }, result.error ) : null,
			! result.loading && ! result.error && items.length === 0 ? el( 'p', null, __( 'No videos found.', 'transcodely-video' ) ) : null,
			el( 'ul', { style: { maxHeight: '320px', overflowY: 'auto', margin: 0, padding: 0, listStyle: 'none' } }, items ),
			result.truncated ? el( 'p', null, el( 'small', null, __( 'Only your most recent videos are searched. Paste a video id to use an older one.', 'transcodely-video' ) ) ) : null
		);
	}

	/**
	 * Turn "12, 34" (or an array) into sorted unique positive integers, as the server does.
	 */
	function parseIds( value ) {
		var list = Array.isArray( value ) ? value : String( value || '' ).split( /[\s,]+/ );
		var seen = {};
		var out = [];
		list.forEach( function ( item ) {
			var text = String( item ).trim();
			if ( /^[0-9]{1,15}$/.test( text ) ) {
				var id = parseInt( text, 10 );
				if ( id > 0 && ! seen[ id ] ) {
					seen[ id ] = true;
					out.push( id );
				}
			}
		} );
		return out.sort( function ( a, b ) {
			return a - b;
		} );
	}

	/**
	 * A text field for a comma-separated id list (products or memberships).
	 */
	function IdsControl( props ) {
		var textState = useState( ( props.value || [] ).join( ', ' ) );
		var text = textState[ 0 ];
		var setText = textState[ 1 ];
		useEffect( function () {
			if ( parseIds( text ).join( ',' ) !== ( props.value || [] ).join( ',' ) ) {
				setText( ( props.value || [] ).join( ', ' ) );
			}
		}, [ ( props.value || [] ).join( ',' ) ] ); // eslint-disable-line react-hooks/exhaustive-deps
		return el( components.TextControl, {
			label: props.label,
			help: props.help,
			value: text,
			onChange: function ( value ) {
				setText( value );
				props.onChange( parseIds( value ) );
			}
		} );
	}

	/**
	 * WooCommerce product search (GET /transcodely/v1/products, edit_posts) with toggles.
	 */
	function ProductPicker( props ) {
		var searchState = useState( '' );
		var search = searchState[ 0 ];
		var setSearch = searchState[ 1 ];
		var resultState = useState( { loading: true, products: [], error: '', woocommerce: true } );
		var result = resultState[ 0 ];
		var setResult = resultState[ 1 ];
		var selected = props.value || [];

		useEffect( function () {
			var cancelled = false;
			var timer = setTimeout( function () {
				apiFetch( { path: '/transcodely/v1/products?search=' + encodeURIComponent( search ) } )
					.then( function ( response ) {
						if ( ! cancelled ) {
							setResult( { loading: false, products: response.products || [], error: '', woocommerce: response.woocommerce !== false } );
						}
					} )
					.catch( function ( error ) {
						if ( ! cancelled ) {
							setResult( { loading: false, products: [], error: ( error && error.message ) || __( 'Could not load products.', 'transcodely-video' ), woocommerce: true } );
						}
					} );
			}, 300 );
			return function () {
				cancelled = true;
				clearTimeout( timer );
			};
		}, [ search ] );

		function toggle( id ) {
			var next = selected.indexOf( id ) === -1 ? selected.concat( [ id ] ) : selected.filter( function ( other ) {
				return other !== id;
			} );
			props.onChange( parseIds( next ) );
		}

		return el(
			'div',
			{ className: 'transcodely-product-picker' },
			el( IdsControl, {
				label: __( 'Product ids', 'transcodely-video' ),
				help: __( 'Viewers who bought any of these products (or variations) can watch. Refunded orders stop new access.', 'transcodely-video' ),
				value: selected,
				onChange: props.onChange
			} ),
			! result.woocommerce ? el( components.Notice, { status: 'warning', isDismissible: false }, __( 'WooCommerce is not active, so nobody can watch this video until it is.', 'transcodely-video' ) ) : null,
			result.woocommerce ? el( components.SearchControl || components.TextControl, {
				label: __( 'Search products', 'transcodely-video' ),
				value: search,
				onChange: setSearch,
				__nextHasNoMarginBottom: true
			} ) : null,
			result.loading ? el( components.Spinner, null ) : null,
			result.error ? el( components.Notice, { status: 'error', isDismissible: false }, result.error ) : null,
			el(
				'ul',
				{ style: { maxHeight: '240px', overflowY: 'auto', margin: 0, padding: 0, listStyle: 'none' } },
				result.products.map( function ( product ) {
					return el(
						'li',
						{ key: product.id },
						el( components.CheckboxControl, {
							label: ( product.name || ( '#' + product.id ) ) + ' (#' + product.id + ')',
							checked: selected.indexOf( product.id ) !== -1,
							onChange: function () {
								toggle( product.id );
							}
						} )
					);
				} )
			)
		);
	}

	/**
	 * "Upload to Transcodely" button: browser-direct upload via window.transcodelyUpload.
	 */
	function UploadButton( props ) {
		var state = useState( { busy: false, text: '', percent: 0 } );
		var status = state[ 0 ];
		var setStatus = state[ 1 ];
		var inputId = 'transcodely-upload-' + props.clientId;

		function onFile( event ) {
			var file = event.target.files && event.target.files[ 0 ];
			event.target.value = '';
			if ( ! file || ! window.transcodelyUpload ) {
				return;
			}
			setStatus( { busy: true, text: __( 'Preparing the upload…', 'transcodely-video' ), percent: 0 } );
			window.transcodelyUpload.upload( file, {
				title: file.name.replace( /\.[^.]+$/, '' ),
				onProgress: function ( percent ) {
					setStatus( { busy: true, text: __( 'Uploading…', 'transcodely-video' ), percent: percent } );
				}
			} ).then( function ( uploaded ) {
				setStatus( { busy: false, text: __( 'Uploaded. The video plays once Transcodely has processed it.', 'transcodely-video' ), percent: 100 } );
				props.onUploaded( uploaded.videoId, file.name.replace( /\.[^.]+$/, '' ) );
			} ).catch( function ( error ) {
				setStatus( { busy: false, text: error.message, percent: 0 } );
			} );
		}

		return el(
			'div',
			{ className: 'transcodely-upload' },
			el( 'input', { id: inputId, type: 'file', accept: 'video/*', style: { display: 'none' }, onChange: onFile, disabled: status.busy } ),
			el(
				components.Button,
				{
					variant: 'secondary',
					disabled: status.busy,
					onClick: function () {
						document.getElementById( inputId ).click();
					}
				},
				__( 'Upload to Transcodely', 'transcodely-video' )
			),
			status.busy && status.percent > 0 ? el( 'progress', { max: 100, value: status.percent, style: { marginLeft: '8px' } } ) : null,
			status.text ? el( 'p', { role: 'status' }, status.text ) : null
		);
	}

	function accessOptions() {
		return [
			{ value: 'auto', label: __( 'Automatic (enrolled students on course lessons, everyone elsewhere)', 'transcodely-video' ) },
			{ value: 'everyone', label: __( 'Everyone', 'transcodely-video' ) },
			{ value: 'logged_in', label: __( 'Logged-in users', 'transcodely-video' ) },
			{ value: 'capability', label: __( 'Users with a capability', 'transcodely-video' ) },
			{ value: 'enrolled', label: __( 'Students enrolled in this course', 'transcodely-video' ) },
			{ value: 'purchased', label: __( 'Customers who bought a product (WooCommerce)', 'transcodely-video' ) },
			{ value: 'member', label: __( 'Members with an active membership (MemberPress)', 'transcodely-video' ) }
		];
	}

	function Edit( props ) {
		var attributes = props.attributes;
		var setAttributes = props.setAttributes;
		var idState = useState( attributes.videoId || '' );
		var typedId = idState[ 0 ];
		var setTypedId = idState[ 1 ];
		var blockProps = blockEditor.useBlockProps ? blockEditor.useBlockProps() : {};

		function selectVideo( video ) {
			setAttributes( { videoId: video.id, title: attributes.title || video.title || '', posterUrl: video.poster_url || '' } );
			setTypedId( video.id );
		}

		var inspector = el(
			blockEditor.InspectorControls,
			null,
			el(
				components.PanelBody,
				{ title: __( 'Video', 'transcodely-video' ), initialOpen: true },
				el( components.TextControl, {
					label: __( 'Video id', 'transcodely-video' ),
					value: typedId,
					help: typedId && ! ID_PATTERN.test( typedId ) ? __( 'A video id looks like vid_…', 'transcodely-video' ) : '',
					onChange: function ( value ) {
						setTypedId( value );
						if ( ID_PATTERN.test( value ) ) {
							setAttributes( { videoId: value } );
						}
					}
				} ),
				el( VideoPicker, { selectedId: attributes.videoId, onSelect: selectVideo } )
			),
			el(
				components.PanelBody,
				{ title: __( 'Who can watch', 'transcodely-video' ), initialOpen: true },
				el( components.SelectControl, {
					label: __( 'Access', 'transcodely-video' ),
					value: attributes.access,
					options: accessOptions(),
					onChange: function ( value ) {
						setAttributes( { access: value } );
					}
				} ),
				attributes.access === 'capability' ? el( components.TextControl, {
					label: __( 'Capability', 'transcodely-video' ),
					help: __( 'For example read, edit_posts, or a capability your membership plugin adds.', 'transcodely-video' ),
					value: attributes.capability,
					onChange: function ( value ) {
						setAttributes( { capability: value } );
					}
				} ) : null,
				attributes.access === 'purchased' ? el( ProductPicker, {
					value: attributes.products,
					onChange: function ( ids ) {
						setAttributes( { products: ids } );
					}
				} ) : null,
				attributes.access === 'member' ? el( IdsControl, {
					label: __( 'MemberPress membership ids', 'transcodely-video' ),
					help: __( 'Members with an active subscription to any of these memberships can watch.', 'transcodely-video' ),
					value: attributes.memberships,
					onChange: function ( ids ) {
						setAttributes( { memberships: ids } );
					}
				} ) : null
			),
			el(
				components.PanelBody,
				{ title: __( 'Details', 'transcodely-video' ), initialOpen: false },
				el( components.TextControl, {
					label: __( 'Title (for screen readers)', 'transcodely-video' ),
					value: attributes.title,
					onChange: function ( value ) {
						setAttributes( { title: value } );
					}
				} ),
				el( components.TextControl, {
					label: __( 'Complete at (share played, 0.1 to 1)', 'transcodely-video' ),
					help: __( 'Empty uses the player default of 0.9.', 'transcodely-video' ),
					type: 'number',
					step: 0.05,
					min: 0.1,
					max: 1,
					value: typeof attributes.completeAt === 'number' ? attributes.completeAt : '',
					onChange: function ( value ) {
						var number = parseFloat( value );
						setAttributes( { completeAt: isNaN( number ) ? undefined : number } );
					}
				} )
			)
		);

		var body;
		if ( ! attributes.videoId ) {
			body = el(
				components.Placeholder,
				{
					icon: 'video-alt3',
					label: __( 'Transcodely video', 'transcodely-video' ),
					instructions: __( 'Pick a video from your Transcodely account, paste its id, or upload a new one.', 'transcodely-video' )
				},
				el(
					'div',
					{ style: { width: '100%' } },
					el( VideoPicker, { selectedId: '', onSelect: selectVideo } ),
					el( UploadButton, {
						clientId: props.clientId,
						onUploaded: function ( videoId, title ) {
							setAttributes( { videoId: videoId, title: attributes.title || title } );
							setTypedId( videoId );
						}
					} )
				)
			);
		} else {
			body = el(
				'div',
				{ className: 'transcodely-block-preview', style: { position: 'relative', paddingTop: '56.25%', background: '#111', color: '#fff' } },
				attributes.posterUrl ? el( 'img', { src: attributes.posterUrl, alt: '', style: { position: 'absolute', top: 0, left: 0, width: '100%', height: '100%', objectFit: 'cover', opacity: 0.6 } } ) : null,
				el(
					'div',
					{ style: { position: 'absolute', left: '16px', bottom: '16px' } },
					el( 'strong', null, attributes.title || __( 'Transcodely video', 'transcodely-video' ) ),
					el( 'div', null, el( 'code', { style: { background: 'transparent', color: '#fff' } }, attributes.videoId ) ),
					el( 'small', null, __( 'Visitors see the player. Access:', 'transcodely-video' ) + ' ' + attributes.access )
				)
			);
		}

		return el( 'div', blockProps, inspector, body );
	}

	registerBlockType( 'transcodely/video', {
		edit: Edit,
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
