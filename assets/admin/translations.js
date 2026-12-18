/* global HLT */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;
	var cfg = window.HLT || {};
	var items = [];
	var page = 1;
	var selected = {};

	function el( id ) { return document.getElementById( id ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }

	function selectedLocales() {
		return Array.prototype.slice.call( document.querySelectorAll( '#hlt-locales input:checked' ) ).map( function ( c ) { return c.value; } );
	}
	function selectedPosts() {
		return Object.keys( selected ).map( function ( id ) { return parseInt( id, 10 ); } );
	}

	function init() {
		var typeSel = el( 'hlt-type' );
		cfg.postTypes.forEach( function ( t ) {
			var o = document.createElement( 'option' );
			o.value = t.slug; o.textContent = t.label;
			typeSel.appendChild( o );
		} );
		var loc = el( 'hlt-locales' );
		if ( ! cfg.locales.length ) { loc.innerHTML = '<em>' + esc( 'Add target languages in Settings first.' ) + '</em>'; }
		cfg.locales.forEach( function ( l ) {
			var lab = document.createElement( 'label' );
			lab.innerHTML = '<input type="checkbox" value="' + esc( l.code ) + '"> ' + esc( l.label + ' (' + l.code + ')' );
			loc.appendChild( lab );
		} );
		var conn = el( 'hlt-connection' );
		if ( ! cfg.connections.length ) { conn.innerHTML = '<option value="">' + esc( 'No connections configured' ) + '</option>'; }
		cfg.connections.forEach( function ( c ) {
			var o = document.createElement( 'option' );
			o.value = c.id; o.textContent = c.name + ( c.enabled ? '' : ' (disabled)' );
			conn.appendChild( o );
		} );

		typeSel.addEventListener( 'change', onType );
		el( 'hlt-tax' ).addEventListener( 'change', loadTerms );
		el( 'hlt-load' ).addEventListener( 'click', function () { page = 1; selected = {}; load(); } );
		el( 'hlt-start' ).addEventListener( 'click', start );
		document.addEventListener( 'change', updateCounts );
		onType();
	}

	function currentType() {
		var slug = el( 'hlt-type' ).value;
		return cfg.postTypes.filter( function ( t ) { return t.slug === slug; } )[ 0 ];
	}

	function onType() {
		var t = currentType(), tax = el( 'hlt-tax' );
		tax.innerHTML = '<option value="">' + esc( 'Any' ) + '</option>';
		( t && t.taxonomies || [] ).forEach( function ( x ) {
			var o = document.createElement( 'option' );
			o.value = x.rest_base; o.textContent = x.label;
			tax.appendChild( o );
		} );
		el( 'hlt-term' ).innerHTML = '<option value="">' + esc( 'Any' ) + '</option>';
	}

	function loadTerms() {
		var base = el( 'hlt-tax' ).value, term = el( 'hlt-term' );
		term.innerHTML = '<option value="">' + esc( 'Any' ) + '</option>';
		if ( ! base ) { return; }
		api( { path: '/wp/v2/' + base + '?per_page=100&_fields=id,name' } ).then( function ( terms ) {
			terms.forEach( function ( tm ) {
				var o = document.createElement( 'option' );
				o.value = tm.id; o.textContent = tm.name;
				term.appendChild( o );
			} );
		} ).catch( noop );
	}

	function load() {
		var t = currentType();
		if ( ! t ) { return; }
		var path = '/wp/v2/' + t.rest_base + '?per_page=100&page=' + page + '&_fields=id,title,translations&status=' + encodeURIComponent( el( 'hlt-status' ).value );
		var search = el( 'hlt-search' ).value;
		if ( search ) { path += '&search=' + encodeURIComponent( search ); }
		var taxBase = el( 'hlt-tax' ).value, termId = el( 'hlt-term' ).value;
		if ( taxBase && termId ) { path += '&' + encodeURIComponent( taxBase ) + '=' + encodeURIComponent( termId ); }

		el( 'hlt-list' ).innerHTML = esc( 'Loading…' );
		api( { path: path, parse: false } ).then( function ( res ) {
			var total = parseInt( res.headers.get( 'X-WP-TotalPages' ) || '1', 10 );
			return res.json().then( function ( rows ) { render( rows, total ); } );
		} ).catch( function ( e ) { el( 'hlt-list' ).innerHTML = '<p class="hlt-error">' + esc( e.message || 'Error' ) + '</p>'; } );
	}

	function render( rows, totalPages ) {
		items = rows;
		if ( ! rows.length ) { el( 'hlt-list' ).innerHTML = '<p>' + esc( 'No content found.' ) + '</p>'; return; }
		var html = '<table><thead><tr><th></th><th>' + esc( 'Title' ) + '</th><th>' + esc( 'Languages' ) + '</th></tr></thead><tbody>';
		rows.forEach( function ( p ) {
			var t = p.translations && typeof p.translations === 'object' ? p.translations : {};
			var badges = cfg.locales.map( function ( l ) {
				var has = Object.prototype.hasOwnProperty.call( t, l.code );
				return '<span class="hlt-badge ' + ( has ? 'ok' : 'missing' ) + '">' + esc( l.code ) + '</span>';
			} ).join( '' );
			html += '<tr><td><input type="checkbox" class="hlt-pick" value="' + p.id + '"' + ( selected[ p.id ] ? ' checked' : '' ) + '></td>'
				+ '<td>' + esc( p.title && p.title.rendered ? p.title.rendered : '(no title)' ) + '</td>'
				+ '<td>' + badges + '</td></tr>';
		} );
		html += '</tbody></table>';
		el( 'hlt-list' ).innerHTML = html;
		renderPager( totalPages );
		updateCounts();
	}

	function renderPager( totalPages ) {
		var p = el( 'hlt-pager' );
		p.innerHTML = '';
		if ( totalPages <= 1 ) { return; }
		var prev = document.createElement( 'button' ); prev.className = 'button'; prev.textContent = '‹'; prev.disabled = page <= 1;
		prev.addEventListener( 'click', function () { page--; load(); } );
		var next = document.createElement( 'button' ); next.className = 'button'; next.textContent = '›'; next.disabled = page >= totalPages;
		next.addEventListener( 'click', function () { page++; load(); } );
		var span = document.createElement( 'span' ); span.textContent = ' ' + page + ' / ' + totalPages + ' ';
		p.appendChild( prev ); p.appendChild( span ); p.appendChild( next );
	}

	function updateCounts() {
		Array.prototype.forEach.call( document.querySelectorAll( '#hlt-list input.hlt-pick' ), function ( checkbox ) {
			if ( checkbox.checked ) { selected[ checkbox.value ] = true; }
			else { delete selected[ checkbox.value ]; }
		} );
		var posts = selectedPosts(), locales = selectedLocales();
		var limit = cfg.batchLimit || 10;
		var note = el( 'hlt-counts' );
		var over = posts.length > limit;
		note.textContent = posts.length + ' item(s) × ' + locales.length + ' language(s)'
			+ ( over ? ' — too many items (max ' + limit + ')' : '' );
		el( 'hlt-start' ).disabled = ! posts.length || ! locales.length || over || ! el( 'hlt-connection' ).value;
	}

	function start() {
		var btn = el( 'hlt-start' );
		btn.disabled = true;
		el( 'hlt-result' ).textContent = '';
		api( {
			path: '/hlt/v2/batches',
			method: 'POST',
			data: {
				posts: selectedPosts(),
				locales: selectedLocales(),
				connection: el( 'hlt-connection' ).value,
				replace: el( 'hlt-replace' ).checked,
				protect_manual: el( 'hlt-protect' ).checked
			}
		} ).then( function ( r ) {
			el( 'hlt-result' ).innerHTML = '<span class="hlt-ok">' + esc( 'Started: ' + r.created + ' job(s) queued, ' + r.skipped + ' skipped, ' + r.duplicate + ' already queued.' ) + '</span> <a href="' + esc( 'admin.php?page=hlt-translations-jobs&batch=' + encodeURIComponent( r.batch ) ) + '">View batch progress</a>';
		} ).catch( function ( e ) {
			el( 'hlt-result' ).innerHTML = '<span class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</span>';
		} ).finally( function () { updateCounts(); } );
	}

	function noop() {}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', init ); }
}() );
