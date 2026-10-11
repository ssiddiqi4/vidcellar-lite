/**
 * VidCellar → Captions & Chapters: repeatable rows + Media Library pickers.
 *
 * Copyright (C) 2026 Suhaib Siddiqi — GPLv2 or later.
 */
( function ( $ ) {
	'use strict';

	var i18n = window.vidcellarTracksAdmin || {};
	var counter = Date.now() % 100000;

	$( '.vcp-add-row' ).on( 'click', function () {
		var kind = $( this ).data( 'kind' );
		var tpl = $( 'template.vcp-row-template[data-kind="' + kind + '"]' ).html();
		counter++;
		var $row = $( tpl.replace( /__i__/g, String( counter ) ) );
		$( '.vcp-tracks-table[data-kind="' + kind + '"] tbody' ).append( $row );
		// The first subtitle language becomes the default automatically.
		if ( kind === 'subtitles' && ! $( 'input[name="vcp_tracks[subtitle_default]"]:checked' ).length ) {
			$row.find( 'input[type="radio"]' ).prop( 'checked', true );
		}
		$row.find( 'input[type="text"]' ).first().trigger( 'focus' );
	} );

	$( document ).on( 'click', '.vcp-remove-row', function () {
		$( this ).closest( 'tr' ).remove();
	} );

	$( document ).on( 'click', '.vcp-pick', function ( event ) {
		event.preventDefault();
		var $cell = $( this ).closest( '.vcp-file-cell' );
		var type = $( this ).data( 'type' );
		var frame = wp.media( {
			title: type === 'audio' ? ( i18n.chooseAudio || 'Choose an audio file' ) : ( i18n.chooseVtt || 'Choose a .vtt file' ),
			button: { text: i18n.use || 'Use this file' },
			library: type === 'audio' ? { type: 'audio' } : { type: 'text/vtt' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var a = frame.state().get( 'selection' ).first().toJSON();
			$cell.find( '.vcp-file-id' ).val( a.id );
			$cell.find( '.vcp-file-name' ).text( a.filename || a.title || ( '#' + a.id ) );
		} );
		frame.open();
	} );

	function syncChapterPanels() {
		var mode = $( 'input[name="vcp_tracks[chapters_mode]"]:checked' ).val() || 'none';
		$( '.vcp-chapter-panel' ).each( function () {
			$( this ).toggle( $( this ).data( 'mode' ) === mode );
		} );
	}
	$( 'input[name="vcp_tracks[chapters_mode]"]' ).on( 'change', syncChapterPanels );
	syncChapterPanels();
} )( jQuery );
