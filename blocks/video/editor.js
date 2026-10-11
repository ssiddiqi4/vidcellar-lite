/**
 * VidCellar Video block — editor UI. Plain ES5 + wp.* globals, no build step.
 * The front end is rendered in PHP (VidCellar_Player::render_block), so the
 * saved post contains only the block comment: no stale markup to migrate.
 *
 * Copyright (C) 2026 Suhaib Siddiqi — GPLv2 or later.
 */
( function ( wp ) {
	'use strict';
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var be = wp.blockEditor;
	var c = wp.components;
	var ServerSideRender = wp.serverSideRender;

	wp.blocks.registerBlockType( 'vidcellar/video', {
		edit: function ( props ) {
			var attrs = props.attributes;
			var blockProps = be.useBlockProps();
			var state = useState( null );
			var videos = state[ 0 ];
			var setVideos = state[ 1 ];

			useEffect( function () {
				wp.apiFetch( { path: '/vidcellar/v1/videos' } )
					.then( setVideos )
					.catch( function () { setVideos( [] ); } );
			}, [] );

			var options = [ { label: videos ? '— Select a video —' : 'Loading…', value: 0 } ].concat(
				( videos || [] ).map( function ( v ) { return { label: v.title + ' (#' + v.id + ')', value: v.id }; } )
			);

			var picker = el( c.SelectControl, {
				label: 'Video',
				value: attrs.videoId,
				options: options,
				onChange: function ( value ) { props.setAttributes( { videoId: parseInt( value, 10 ) || 0 } ); },
				__nextHasNoMarginBottom: true
			} );

			return el( 'div', blockProps,
				el( be.InspectorControls, null,
					el( c.PanelBody, { title: 'Video settings' },
						picker,
						el( c.ToggleControl, {
							label: 'Show title above player',
							checked: !! attrs.showTitle,
							onChange: function ( v ) { props.setAttributes( { showTitle: v } ); },
							__nextHasNoMarginBottom: true
						} ),
						el( c.SelectControl, {
							label: 'Poster loading',
							help: 'Auto: the first player on the page loads eagerly (it is likely the LCP element); others load when scrolled near.',
							value: attrs.loading,
							options: [
								{ label: 'Auto (recommended)', value: 'auto' },
								{ label: 'Eager — above the fold', value: 'eager' },
								{ label: 'Lazy — below the fold', value: 'lazy' }
							],
							onChange: function ( v ) { props.setAttributes( { loading: v } ); },
							__nextHasNoMarginBottom: true
						} ),
						el( c.SelectControl, {
							label: 'Sticky mini-player',
							help: 'Dock the player to a screen corner when it scrolls out of view. Default follows VidCellar → Player.',
							value: attrs.sticky || 'default',
							options: [
								{ label: 'Default (site setting)', value: 'default' },
								{ label: 'On', value: 'yes' },
								{ label: 'Off', value: 'no' }
							],
							onChange: function ( v ) { props.setAttributes( { sticky: v } ); },
							__nextHasNoMarginBottom: true
						} ),
						el( c.SelectControl, {
							label: 'Transcript',
							help: 'Needs a subtitle file (VidCellar → Captions & Chapters).',
							value: attrs.transcript || 'default',
							options: [
								{ label: 'Default (site setting)', value: 'default' },
								{ label: 'Show (closed)', value: 'yes' },
								{ label: 'Show (open)', value: 'open' },
								{ label: 'Hide', value: 'no' }
							],
							onChange: function ( v ) { props.setAttributes( { transcript: v } ); },
							__nextHasNoMarginBottom: true
						} )
					)
				),
				attrs.videoId
					? el( ServerSideRender, { block: 'vidcellar/video', attributes: attrs } )
					: el( c.Placeholder, { icon: 'video-alt3', label: 'VidCellar Video', instructions: 'Choose a video from your VidCellar library.' }, picker )
			);
		},
		save: function () { return null; }
	} );
} )( window.wp );
