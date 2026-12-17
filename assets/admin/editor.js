/* global HLT_EDITOR */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;
	var cfg = window.HLT_EDITOR || {};
	var postId = document.getElementById( 'post_ID' );

	function id() { return postId ? parseInt( postId.value, 10 ) : 0; }
	function field( code, name ) { return document.querySelector( '[name="hlt[' + code + '][' + name + ']"]' ); }
	function status( code ) { return document.querySelector( '[data-hlt-status="' + code + '"]' ); }

	function translateOne( code ) {
		var note = status( code );
		if ( note ) { note.textContent = cfg.strings.busy; }
		return api( {
			path: '/' + cfg.path,
			method: 'POST',
			data: { post_id: id(), locale: code }
		} ).then( function ( data ) {
			[ 'title', 'excerpt', 'content' ].forEach( function ( f ) {
				var input = field( code, f );
				if ( input && typeof data[ f ] !== 'undefined' ) { input.value = data[ f ]; }
			} );
			if ( note ) { note.textContent = cfg.strings.done; }
		} ).catch( function ( e ) {
			if ( note ) { note.textContent = ( e && e.message ) || 'Error'; note.className = 'hlt-error'; }
			throw e;
		} );
	}

	function bind() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-hlt-translate]' ), function ( btn ) {
			btn.addEventListener( 'click', function () {
				btn.disabled = true;
				translateOne( btn.getAttribute( 'data-hlt-translate' ) ).catch( function () {} ).then( function () { btn.disabled = false; } );
			} );
		} );

		var all = document.querySelector( '[data-hlt-translate-all]' );
		if ( all ) {
			all.addEventListener( 'click', function () {
				var allStatus = document.querySelector( '[data-hlt-all-status]' );
				all.disabled = true;
				if ( allStatus ) { allStatus.textContent = cfg.strings.all; }
				var codes = ( cfg.locales || [] ).map( function ( l ) { return l.code; } );
				// Sequential, so progress is visible and one failure doesn't stop the rest.
				var chain = Promise.resolve();
				codes.forEach( function ( code ) {
					chain = chain.then( function () { return translateOne( code ).catch( function () {} ); } );
				} );
				chain.then( function () {
					all.disabled = false;
					if ( allStatus ) { allStatus.textContent = cfg.strings.done; }
				} );
			} );
		}
	}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', bind ); }
}() );
