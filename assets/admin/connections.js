/* global HLT */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;
	var cfg = window.HLT || {};

	function el( id ) { return document.getElementById( id ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }

	var TEST_REASONS = {
		quota: 'Out of quota / credit',
		auth: 'Invalid API key',
		rate_limited: 'Rate limited',
		server: 'Provider server error',
		request: 'Request rejected',
		config: 'Not configured'
	};
	function testLabel( reason, error ) {
		return TEST_REASONS[ reason ] || error || 'Failed';
	}

	function init() {
		var typeSel = el( 'hlt-conn-type' );
		( cfg.providerTypes || [] ).forEach( function ( t ) {
			var o = document.createElement( 'option' ); o.value = t; o.textContent = t; typeSel.appendChild( o );
		} );
		el( 'hlt-conn-form' ).addEventListener( 'submit', save );
		list();
	}

	function list() {
		api( { path: '/hlt/v2/connections' } ).then( function ( r ) { render( r.connections || [], r.default ); } )
			.catch( function ( e ) { el( 'hlt-conn-list' ).innerHTML = '<p class="hlt-error">' + esc( e.message || 'Error' ) + '</p>'; } );
	}

	function render( conns, def ) {
		if ( ! conns.length ) { el( 'hlt-conn-list' ).innerHTML = '<p>' + esc( 'No connections yet. Add one below.' ) + '</p>'; return; }
		var html = '';
		conns.forEach( function ( c ) {
			html += '<div class="hlt-conn"><strong>' + esc( c.name || c.id ) + '</strong> <code>' + esc( c.id ) + '</code>'
				+ ( c.id === def ? ' <span class="hlt-badge ok">default</span>' : '' )
				+ ( c.enabled ? '' : ' <span class="hlt-badge missing">disabled</span>' )
				+ '<br><span class="hlt-muted">' + esc( c.type + ' · ' + ( c.model || 'no model' ) + ' · key: ' + ( c.has_key ? c.key_from : 'none' ) ) + '</span>'
				+ '<p><button class="button hlt-test" data-id="' + esc( c.id ) + '">Test</button> '
				+ '<button class="button hlt-del" data-id="' + esc( c.id ) + '">Delete</button> '
				+ '<span class="hlt-test-result" data-for="' + esc( c.id ) + '"></span></p></div>';
		} );
		el( 'hlt-conn-list' ).innerHTML = html;
		Array.prototype.forEach.call( document.querySelectorAll( '.hlt-test' ), function ( b ) {
			b.addEventListener( 'click', function () { test( b.dataset.id ); } );
		} );
		Array.prototype.forEach.call( document.querySelectorAll( '.hlt-del' ), function ( b ) {
			b.addEventListener( 'click', function () { del( b.dataset.id ); } );
		} );
	}

	function save( e ) {
		e.preventDefault();
		var f = e.target, data = {
			id: f.id.value, name: f.name.value, type: f.type.value, model: f.model.value,
			base_url: f.base_url.value, key: f.key.value,
			enabled: f.enabled.checked, local: f.local.checked, make_default: f.make_default.checked
		};
		el( 'hlt-conn-result' ).textContent = '';
		api( { path: '/hlt/v2/connections', method: 'POST', data: data } ).then( function () {
			el( 'hlt-conn-result' ).innerHTML = '<span class="hlt-ok">Saved.</span>';
			f.key.value = '';
			list();
		} ).catch( function ( err ) {
			el( 'hlt-conn-result' ).innerHTML = '<span class="hlt-error">' + esc( err.message || 'Error' ) + '</span>';
		} );
	}

	function test( id ) {
		var span = document.querySelector( '.hlt-test-result[data-for="' + CSS.escape( id ) + '"]' );
		if ( span ) { span.textContent = 'Testing…'; }
		api( { path: '/hlt/v2/connections/' + encodeURIComponent( id ) + '/test', method: 'POST' } ).then( function ( r ) {
			if ( ! span ) { return; }
			if ( r.ok ) { span.innerHTML = '<span class="hlt-ok">OK</span>'; return; }
			span.innerHTML = '<span class="hlt-error" title="' + esc( r.error || '' ) + '">' + esc( testLabel( r.reason, r.error ) ) + '</span>';
		} ).catch( function ( e ) { if ( span ) { span.innerHTML = '<span class="hlt-error">' + esc( e.message || 'Error' ) + '</span>'; } } );
	}

	function del( id ) {
		if ( ! window.confirm( 'Delete connection "' + id + '"? Stored translations are not affected.' ) ) { return; }
		api( { path: '/hlt/v2/connections/' + encodeURIComponent( id ), method: 'DELETE' } ).then( list ).catch( list );
	}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', init ); }
}() );
