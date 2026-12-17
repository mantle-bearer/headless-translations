/* global HLT */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;
	var cfg = window.HLT || {};
	var exportId = 0;
	var importId = 0;

	function el( id ) { return document.getElementById( id ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }

	function selectedLocales() {
		return Array.prototype.slice.call( document.querySelectorAll( '#hlt-io-locales input:checked' ) ).map( function ( c ) { return c.value; } );
	}

	function currentType() {
		var slug = el( 'hlt-io-type' ).value;
		return cfg.postTypes.filter( function ( t ) { return t.slug === slug; } )[ 0 ];
	}

	function statusList() {
		var s = el( 'hlt-io-status' ).value;
		return 'any' === s ? [ 'publish', 'draft', 'pending', 'future', 'private' ] : [ s ];
	}

	function init() {
		var typeSel = el( 'hlt-io-type' );
		cfg.postTypes.forEach( function ( t ) {
			var o = document.createElement( 'option' );
			o.value = t.slug; o.textContent = t.label;
			typeSel.appendChild( o );
		} );

		var loc = el( 'hlt-io-locales' );
		if ( ! cfg.locales.length ) { loc.innerHTML = '<em>' + esc( 'Add target languages in Settings first.' ) + '</em>'; }
		cfg.locales.forEach( function ( l ) {
			var lab = document.createElement( 'label' );
			lab.innerHTML = '<input type="checkbox" value="' + esc( l.code ) + '"> ' + esc( l.label + ' (' + l.code + ')' );
			loc.appendChild( lab );
		} );

		typeSel.addEventListener( 'change', onType );
		el( 'hlt-io-tax' ).addEventListener( 'change', loadTerms );
		el( 'hlt-io-preview' ).addEventListener( 'click', preview );
		el( 'hlt-io-create' ).addEventListener( 'click', createExport );
		el( 'hlt-io-upload' ).addEventListener( 'click', uploadImport );
		el( 'hlt-io-start' ).addEventListener( 'click', startImport );
		el( 'hlt-tab-export' ).addEventListener( 'click', tab( 'export' ) );
		el( 'hlt-tab-import' ).addEventListener( 'click', tab( 'import' ) );
		document.addEventListener( 'change', function () { el( 'hlt-io-create' ).disabled = ! selectedLocales().length; } );
		onType();
	}

	function tab( which ) {
		return function ( e ) {
			e.preventDefault();
			var isExport = 'export' === which;
			el( 'hlt-tab-export' ).classList.toggle( 'nav-tab-active', isExport );
			el( 'hlt-tab-import' ).classList.toggle( 'nav-tab-active', ! isExport );
			el( 'hlt-io-export' ).hidden = ! isExport;
			el( 'hlt-io-import' ).hidden = isExport;
		};
	}

	function onType() {
		var t = currentType(), tax = el( 'hlt-io-tax' );
		tax.innerHTML = '<option value="">' + esc( 'Any' ) + '</option>';
		( t && t.taxonomies || [] ).forEach( function ( x ) {
			var o = document.createElement( 'option' );
			o.value = x.rest_base; o.textContent = x.label;
			tax.appendChild( o );
		} );
		el( 'hlt-io-term' ).innerHTML = '<option value="">' + esc( 'Any' ) + '</option>';
	}

	function loadTerms() {
		var base = el( 'hlt-io-tax' ).value, term = el( 'hlt-io-term' );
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

	function exportBody() {
		var t = currentType();
		var body = {
			post_type: t ? t.slug : '',
			statuses: statusList(),
			all_matching: true,
			target_locales: selectedLocales(),
			scope: el( 'hlt-io-scope' ).value
		};
		var taxBase = el( 'hlt-io-tax' ).value, termId = el( 'hlt-io-term' ).value;
		if ( taxBase && termId ) {
			var tax = ( t.taxonomies || [] ).filter( function ( x ) { return x.rest_base === taxBase; } )[ 0 ];
			body.taxonomy = tax ? tax.slug : taxBase;
			body.term_id = parseInt( termId, 10 );
		}
		return body;
	}

	function preview() {
		el( 'hlt-io-summary' ).textContent = 'Checking…';
		api( { path: '/hlt/v2/io/exports/preview', method: 'POST', data: exportBody() } ).then( function ( s ) {
			var msg = s.items + ' item(s), ' + s.combinations + ' item-language combination(s), ~' + s.approx_chars + ' source characters.';
			if ( s.over_limit ) { msg += ' Only the first ' + s.limit + ' items will be exported; run again for the rest.'; }
			if ( s.included_draft_private ) { msg += ' Draft/private content is included.'; }
			if ( s.excluded_no_permission ) { msg += ' ' + s.excluded_no_permission + ' item(s) skipped (no permission).'; }
			el( 'hlt-io-summary' ).textContent = msg;
			el( 'hlt-io-create' ).disabled = ! s.items || ! selectedLocales().length;
		} ).catch( function ( e ) { el( 'hlt-io-summary' ).textContent = ( e && e.message ) || 'Error'; } );
	}

	function createExport() {
		el( 'hlt-io-create' ).disabled = true;
		el( 'hlt-io-export-result' ).innerHTML = esc( 'Creating export…' );
		api( { path: '/hlt/v2/io/exports', method: 'POST', data: exportBody() } ).then( function ( op ) {
			exportId = op.id;
			pollExport();
		} ).catch( function ( e ) {
			el( 'hlt-io-export-result' ).innerHTML = '<span class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</span>';
			el( 'hlt-io-create' ).disabled = false;
		} );
	}

	function pollExport() {
		api( { path: '/hlt/v2/io/exports/' + exportId } ).then( function ( op ) {
			if ( 'ready' === op.status || 'complete' === op.status ) {
				renderExportFiles( op );
			} else if ( 'failed' === op.status || 'cancelled' === op.status ) {
				el( 'hlt-io-export-result' ).innerHTML = '<span class="hlt-error">' + esc( op.error || op.status ) + '</span>';
			} else {
				el( 'hlt-io-export-result' ).innerHTML = esc( 'Building… ' + op.processed + ' / ' + op.total );
				window.setTimeout( pollExport, 1500 );
			}
		} ).catch( function ( e ) { el( 'hlt-io-export-result' ).innerHTML = '<span class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</span>'; } );
	}

	function downloadUrl( id, params ) {
		var root = cfg.root + 'hlt/v2/io/exports/' + id + '/download';
		var sep = root.indexOf( '?' ) === -1 ? '?' : '&';
		return root + sep + params + '&_wpnonce=' + encodeURIComponent( cfg.nonce );
	}

	function fileUrl( id, file ) {
		return downloadUrl( id, 'file=' + encodeURIComponent( file ) );
	}

	function bundleUrl( id, locale ) {
		return downloadUrl( id, 'bundle=' + encodeURIComponent( locale ) );
	}

	function renderExportFiles( op ) {
		var html = '<p class="hlt-ok">' + esc( 'Export ready. Download the files, translate them, then import them in the Import tab.' ) + '</p>';
		if ( ( op.bundles || [] ).length ) {
			html += '<ul class="hlt-files">';
			( op.bundles || [] ).forEach( function ( b ) {
				html += '<li><a href="' + esc( bundleUrl( op.id, b.locale ) ) + '">'
					+ esc( b.locale + ': ' + b.name + ' (all files for this language)' ) + '</a></li>';
			} );
			html += '</ul><p class="description">' + esc( 'A ZIP bundle holds that language’s JSON, its INSTRUCTIONS and the schema. Upload the same ZIP back after translating.' ) + '</p>';
		}
		html += '<ul class="hlt-files">';
		( op.files || [] ).forEach( function ( f ) {
			var label = f.locale ? ( f.locale + ': ' + f.file ) : f.file;
			html += '<li><a href="' + esc( fileUrl( op.id, f.file ) ) + '">' + esc( label ) + '</a></li>';
		} );
		html += '</ul><p class="description">' + esc( 'Or download the individual files. Each language has an INSTRUCTIONS file; give it to your AI tool or translator with the JSON.' ) + '</p>';
		el( 'hlt-io-export-result' ).innerHTML = html;
		el( 'hlt-io-create' ).disabled = false;
	}

	function uploadImport() {
		var input = el( 'hlt-io-file' );
		if ( ! input.files || ! input.files.length ) { return; }
		var fd = new FormData();
		fd.append( 'file', input.files[ 0 ] );
		el( 'hlt-io-preview' ).innerHTML = esc( 'Validating…' );
		el( 'hlt-io-import-actions' ).hidden = true;
		api( { path: '/hlt/v2/io/imports', method: 'POST', body: fd } ).then( function ( op ) {
			importId = op.id;
			renderImportPreview( op );
		} ).catch( function ( e ) {
			el( 'hlt-io-preview' ).innerHTML = '<span class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</span>';
		} );
	}

	function renderImportPreview( op ) {
		var html = '<p>' + esc( 'Target language: ' + op.target_locale ) + '</p>';
		html += '<p>' + summaryLine( op.summary ) + '</p>';
		html += '<table><thead><tr><th>' + esc( 'Item' ) + '</th><th>' + esc( 'Status' ) + '</th><th>' + esc( 'Segments' ) + '</th><th>' + esc( 'Message' ) + '</th></tr></thead><tbody>';
		( op.results || [] ).forEach( function ( r ) {
			html += '<tr><td>#' + esc( r.object_id ) + ' (' + esc( r.object_type ) + ')</td>'
				+ '<td><span class="hlt-badge ' + ( 'ready' === r.status ? 'ok' : 'missing' ) + '">' + esc( r.status ) + '</span></td>'
				+ '<td>' + esc( r.segments_filled + ' / ' + r.segments_total ) + '</td>'
				+ '<td>' + esc( r.message ) + '</td></tr>';
		} );
		html += '</tbody></table>';
		el( 'hlt-io-preview' ).innerHTML = html;
		var ready = ( op.summary && op.summary.ready ) || 0;
		el( 'hlt-io-import-actions' ).hidden = false;
		el( 'hlt-io-start' ).disabled = ! ready;
	}

	function summaryLine( summary ) {
		summary = summary || {};
		return esc( Object.keys( summary ).map( function ( k ) { return summary[ k ] + ' ' + k; } ).join( ', ' ) );
	}

	function startImport() {
		el( 'hlt-io-start' ).disabled = true;
		el( 'hlt-io-import-result' ).innerHTML = esc( 'Importing…' );
		api( {
			path: '/hlt/v2/io/imports/' + importId + '/start',
			method: 'POST',
			data: {
				replace: el( 'hlt-io-replace' ).checked,
				respect_manual: el( 'hlt-io-respect-manual' ).checked,
				protect: el( 'hlt-io-protect' ).checked
			}
		} ).then( pollImport ).catch( function ( e ) {
			el( 'hlt-io-import-result' ).innerHTML = '<span class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</span>';
		} );
	}

	function pollImport() {
		api( { path: '/hlt/v2/io/imports/' + importId } ).then( function ( op ) {
			if ( 'complete' === op.status ) {
				el( 'hlt-io-import-result' ).innerHTML = '<span class="hlt-ok">' + esc( 'Import complete. ' + summaryTextFromCommitted( op.committed ) ) + '</span>';
			} else if ( 'failed' === op.status || 'cancelled' === op.status ) {
				el( 'hlt-io-import-result' ).innerHTML = '<span class="hlt-error">' + esc( op.error || op.status ) + '</span>';
			} else {
				el( 'hlt-io-import-result' ).innerHTML = esc( 'Importing… ' + op.processed );
				window.setTimeout( pollImport, 1500 );
			}
		} ).catch( function ( e ) { el( 'hlt-io-import-result' ).innerHTML = '<span class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</span>'; } );
	}

	function summaryTextFromCommitted( committed ) {
		var counts = {};
		( committed || [] ).forEach( function ( r ) { counts[ r.status ] = ( counts[ r.status ] || 0 ) + 1; } );
		return Object.keys( counts ).map( function ( k ) { return counts[ k ] + ' ' + k; } ).join( ', ' );
	}

	function noop() {}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', init ); }
}() );
