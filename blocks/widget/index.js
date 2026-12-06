/**
 * The "myNaturevista Widget" block in the editor: choose one of the account's
 * widgets and see it as it really is. Plain JavaScript on purpose: nothing to
 * compile, the file shipped is the file written.
 *
 * The preview loads with a short-lived token (asked for through this site's
 * own REST route, so the account's access never reaches the browser): it is
 * not counted as a view of the site.
 */
( function ( wp ) {
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var TextControl = wp.components.TextControl;
	var Placeholder = wp.components.Placeholder;
	var Button = wp.components.Button;
	var Spinner = wp.components.Spinner;
	var apiFetch = wp.apiFetch;

	function Edit( props ) {
		var instanceId = props.attributes.instanceId;
		var height = props.attributes.height;
		var blockProps = useBlockProps();

		var listState = useState( null );
		var list = listState[ 0 ];
		var setList = listState[ 1 ];

		var previewState = useState( { url: '', error: '', loading: false } );
		var preview = previewState[ 0 ];
		var setPreview = previewState[ 1 ];

		var frameHeightState = useState( 0 );
		var frameHeight = frameHeightState[ 0 ];
		var setFrameHeight = frameHeightState[ 1 ];
		var frame = useRef( null );

		function load( refresh ) {
			apiFetch( { path: '/mynaturevista/v1/widgets' + ( refresh ? '?refresh=1' : '' ) } )
				.then( setList )
				.catch( function () {
					setList( { connected: false, widgets: [], settingsUrl: '' } );
				} );
		}
		useEffect( function () {
			load( false );
		}, [] );

		useEffect( function () {
			if ( ! instanceId ) {
				setPreview( { url: '', error: '', loading: false } );
				return;
			}
			var cancelled = false;
			setFrameHeight( 0 );
			setPreview( { url: '', error: '', loading: true } );
			apiFetch( { path: '/mynaturevista/v1/preview/' + instanceId } )
				.then( function ( data ) {
					if ( ! cancelled ) {
						setPreview( { url: data.url || '', error: '', loading: false } );
					}
				} )
				.catch( function ( error ) {
					if ( ! cancelled ) {
						setPreview( { url: '', error: ( error && error.message ) || __( 'The preview could not be loaded.', 'mynaturevista-site-tools' ), loading: false } );
					}
				} );
			return function () {
				cancelled = true;
			};
		}, [ instanceId ] );

		// The widget reports its height, as it does to the loader on the public page.
		useEffect( function () {
			function onMessage( event ) {
				if ( ! frame.current || event.source !== frame.current.contentWindow || ! event.data ) {
					return;
				}
				if ( event.data.type === 'menv-resize' && typeof event.data.height === 'number' ) {
					setFrameHeight( Math.max( 40, Math.ceil( event.data.height ) ) );
				}
			}
			var view = ( frame.current && frame.current.ownerDocument.defaultView ) || window;
			view.addEventListener( 'message', onMessage );
			return function () {
				view.removeEventListener( 'message', onMessage );
			};
		}, [ preview.url ] );

		var widgets = ( list && list.widgets ) || [];
		var options = [ { value: 0, label: __( 'Choose a widget…', 'mynaturevista-site-tools' ) } ].concat(
			widgets.map( function ( w ) {
				return { value: w.id, label: w.label };
			} )
		);
		var current = widgets.filter( function ( w ) {
			return w.id === instanceId;
		} )[ 0 ];

		var controls = el(
			InspectorControls,
			null,
			el(
				PanelBody,
				{ title: __( 'Widget', 'mynaturevista-site-tools' ) },
				el( SelectControl, {
					label: __( 'Widget to show', 'mynaturevista-site-tools' ),
					value: instanceId,
					options: options,
					onChange: function ( value ) {
						props.setAttributes( { instanceId: parseInt( value, 10 ) || 0 } );
					}
				} ),
				el( TextControl, {
					label: __( 'Minimum height (px)', 'mynaturevista-site-tools' ),
					help: __( 'Leave empty: the widget sets its own height.', 'mynaturevista-site-tools' ),
					type: 'number',
					min: 0,
					value: height || '',
					onChange: function ( value ) {
						props.setAttributes( { height: Math.max( 0, parseInt( value, 10 ) || 0 ) } );
					}
				} ),
				el( Button, { variant: 'secondary', onClick: function () { load( true ); } }, __( 'Refresh the list', 'mynaturevista-site-tools' ) ),
				list && list.settingsUrl
					? el( 'p', null, el( 'a', { href: list.settingsUrl, target: '_blank', rel: 'noopener' }, __( 'Add or edit widgets', 'mynaturevista-site-tools' ) ) )
					: null
			)
		);

		var body;
		if ( ! list ) {
			body = el( Placeholder, { icon: 'screenoptions', label: 'myNaturevista' }, el( Spinner ) );
		} else if ( ! list.connected ) {
			body = el(
				Placeholder,
				{ icon: 'screenoptions', label: 'myNaturevista', instructions: __( 'Connect your myNaturevista account to show a widget here.', 'mynaturevista-site-tools' ) },
				list.settingsUrl ? el( Button, { variant: 'primary', href: list.settingsUrl, target: '_blank' }, __( 'Connect account', 'mynaturevista-site-tools' ) ) : null
			);
		} else if ( ! instanceId || ! current ) {
			body = el(
				Placeholder,
				{
					icon: 'screenoptions',
					label: 'myNaturevista',
					instructions: widgets.length
						? __( 'Choose the widget to show.', 'mynaturevista-site-tools' )
						: __( 'Your account has no widgets on this site yet.', 'mynaturevista-site-tools' )
				},
				widgets.length
					? el( SelectControl, {
						value: instanceId,
						options: options,
						onChange: function ( value ) {
							props.setAttributes( { instanceId: parseInt( value, 10 ) || 0 } );
						}
					} )
					: el( Button, { variant: 'primary', href: list.settingsUrl, target: '_blank' }, __( 'Add a widget', 'mynaturevista-site-tools' ) )
			);
		} else if ( preview.loading ) {
			body = el( Placeholder, { icon: 'screenoptions', label: current.label }, el( Spinner ) );
		} else if ( preview.error ) {
			body = el( Placeholder, { icon: 'screenoptions', label: current.label, instructions: preview.error } );
		} else if ( ! preview.url ) {
			// Nature Explorer opens over the page from a button: nothing to frame.
			body = el( Placeholder, {
				icon: 'screenoptions',
				label: current.label,
				instructions: __( 'This widget opens over the page from a button. It shows on the published page.', 'mynaturevista-site-tools' )
			} );
		} else {
			body = el(
				'div',
				{ style: { position: 'relative' } },
				el( 'iframe', {
					ref: frame,
					src: preview.url,
					title: current.label,
					scrolling: 'no',
					style: {
						border: 0,
						width: '100%',
						display: 'block',
						height: Math.max( frameHeight, height || 0, 120 ) + 'px'
					}
				} ),
				// Clicks select the block instead of acting on the widget.
				el( 'div', { style: { position: 'absolute', top: 0, right: 0, bottom: 0, left: 0 } } )
			);
		}

		return el( 'div', blockProps, controls, body );
	}

	wp.blocks.registerBlockType( 'mynaturevista/widget', {
		edit: Edit,
		// Rendered by the server, so the page always shows the widget as the account has it now.
		save: function () {
			return null;
		}
	} );
} )( window.wp );
