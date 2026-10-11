/**
 * VidCellar → Player settings screen: tabs, colour pickers, logo picker and
 * a live preview driven by the same CSS variables the front end uses.
 *
 * Copyright (C) 2026 Suhaib Siddiqi — GPLv2 or later.
 */
( function ( $ ) {
	'use strict';

	var $preview = $( '.vcp-preview' );
	var preview = $preview.get( 0 );
	var i18n = window.vidcellarPlayerAdmin || {};

	function field( key ) {
		return $( '#vcp-' + key );
	}

	function hexToRgba( hex, opacity ) {
		var h = String( hex || '#000000' ).replace( '#', '' );
		if ( h.length === 3 ) {
			h = h[ 0 ] + h[ 0 ] + h[ 1 ] + h[ 1 ] + h[ 2 ] + h[ 2 ];
		}
		var n = parseInt( h, 16 ) || 0;
		return 'rgba(' + ( ( n >> 16 ) & 255 ) + ',' + ( ( n >> 8 ) & 255 ) + ',' + ( n & 255 ) + ',' + ( opacity / 100 ) + ')';
	}

	function updatePreview() {
		if ( ! preview ) {
			return;
		}
		var sizes = { small: '1rem', medium: '1.25rem', large: '1.6rem', xlarge: '2rem' };
		var captionBg = $( 'input[name="vidcellar_player_settings[caption_bg]"]' ).is( ':checked' );
		var set = function ( name, value ) { preview.style.setProperty( name, value ); };
		set( '--vcp-primary', field( 'primary_color' ).val() );
		set( '--vcp-accent', field( 'accent_color' ).val() );
		set( '--vcp-bar-bg', hexToRgba( field( 'controls_bg' ).val(), Number( field( 'controls_bg_opacity' ).val() ) ) );
		set( '--vcp-bar-solid', field( 'controls_bg' ).val() );
		set( '--vcp-menu-bg', field( 'menu_bg' ).val() );
		set( '--vcp-radius', ( Number( field( 'radius' ).val() ) || 0 ) + 'px' );
		set( '--vcp-logo-width', ( Number( field( 'logo_width' ).val() ) || 96 ) + 'px' );
		set( '--vcp-logo-opacity', String( ( Number( field( 'logo_opacity' ).val() ) || 80 ) / 100 ) );
		set( '--vcp-caption-size', sizes[ field( 'caption_size' ).val() ] || '1.25rem' );
		set( '--vcp-caption-bg', captionBg ? 'rgba(0,0,0,.75)' : 'transparent' );
		set( '--vcp-caption-shadow', captionBg ? 'none' : '0 0 4px #000, 0 0 2px #000' );

		var $logo = $preview.find( '.vcp-logo' );
		$logo.attr( 'class', 'vcp-logo vcp-logo--' + field( 'logo_position' ).val() );
		$preview.find( '.vcp-big-play' ).toggle( $( 'input[name="vidcellar_player_settings[big_play]"]' ).is( ':checked' ) );
	}

	// Tabs (all panels live in one form so nothing is lost on save).
	$( '.vcp-admin-tabs' ).on( 'click', 'a', function ( event ) {
		event.preventDefault();
		var target = $( this ).attr( 'href' );
		$( '.vcp-admin-tabs a' ).removeClass( 'nav-tab-active' ).attr( 'aria-selected', 'false' );
		$( this ).addClass( 'nav-tab-active' ).attr( 'aria-selected', 'true' );
		$( '.vcp-admin-panel' ).attr( 'hidden', true );
		$( target ).removeAttr( 'hidden' );
		try { window.sessionStorage.setItem( 'vcpAdminTab', target ); } catch ( e ) {}
	} );
	try {
		var remembered = window.sessionStorage.getItem( 'vcpAdminTab' );
		if ( remembered && $( remembered ).length ) {
			$( '.vcp-admin-tabs a[href="' + remembered + '"]' ).trigger( 'click' );
		}
	} catch ( e ) {}

	$( '.vcp-color' ).wpColorPicker( {
		change: function ( event, ui ) {
			$( event.target ).val( ui.color.toString() );
			updatePreview();
		},
		clear: function () { setTimeout( updatePreview, 0 ); }
	} );

	$( '.vcp-admin input[type="range"]' ).on( 'input', function () {
		$( this ).siblings( 'output' ).text( this.value );
		updatePreview();
	} );
	$( '.vcp-admin-form' ).on( 'input change', 'input, select', updatePreview );

	// Logo picker.
	var frame = null;
	$( '#vcp-logo-choose' ).on( 'click', function ( event ) {
		event.preventDefault();
		if ( ! frame ) {
			frame = wp.media( {
				title: i18n.chooseLogo || 'Choose a logo',
				button: { text: i18n.useLogo || 'Use this logo' },
				library: { type: 'image' },
				multiple: false
			} );
			frame.on( 'select', function () {
				var a = frame.state().get( 'selection' ).first().toJSON();
				var url = ( a.sizes && a.sizes.medium ) ? a.sizes.medium.url : a.url;
				$( '#vcp-logo_id' ).val( a.id );
				$( '.vcp-logo-preview' ).html( $( '<img alt="">' ).attr( 'src', url ) );
				$preview.find( '.vcp-logo' ).removeAttr( 'hidden' ).find( 'img' ).attr( 'src', url );
				$( '#vcp-logo-remove' ).removeAttr( 'hidden' );
			} );
		}
		frame.open();
	} );
	$( '#vcp-logo-remove' ).on( 'click', function ( event ) {
		event.preventDefault();
		$( '#vcp-logo_id' ).val( '0' );
		$( '.vcp-logo-preview' ).empty();
		$preview.find( '.vcp-logo' ).attr( 'hidden', true );
		$( this ).attr( 'hidden', true );
	} );

	updatePreview();
} )( jQuery );
