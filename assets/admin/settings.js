/* global HLT */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;
	var cfg = window.HLT || {};
	var current = {};

	function el( id ) { return document.getElementById( id ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }

	function checkboxes( name, options, selected ) {
		return options.map( function ( o ) {
			var on = selected.indexOf( o.value ) !== -1 ? ' checked' : '';
			return '<label style="margin-right:12px"><input type="checkbox" data-group="' + name + '" value="' + esc( o.value ) + '"' + on + '> ' + esc( o.label ) + '</label>';
		} ).join( '' );
	}

	function init() {
		el( 'hlt-settings-save' ).addEventListener( 'click', save );
		api( { path: '/hlt/v2/settings' } ).then( function ( s ) { current = s; build( s ); } )
			.catch( function ( e ) { el( 'hlt-settings-form' ).innerHTML = '<p class="hlt-error">' + esc( e.message || 'Error' ) + '</p>'; } );
	}

	function build( s ) {
		var a = s.automation || {};
		var typeOpts = cfg.postTypes.map( function ( t ) { return { value: t.slug, label: t.label }; } );
		var locOpts = cfg.locales.map( function ( l ) { return { value: l.code, label: l.code }; } );
		var connOpts = '<option value="">' + esc( '— none —' ) + '</option>' + cfg.connections.map( function ( c ) {
			return '<option value="' + esc( c.id ) + '"' + ( a.connection === c.id ? ' selected' : '' ) + '>' + esc( c.name ) + '</option>';
		} ).join( '' );
		var connFbOpts = cfg.connections.map( function ( c ) { return { value: c.id, label: c.name }; } );

		el( 'hlt-settings-form' ).innerHTML =
			'<h2>Languages</h2>'
			+ '<p><label>Target locales (comma-separated)<br><input type="text" id="s-locales" value="' + esc( ( s.locales || [] ).join( ',' ) ) + '"></label></p>'
			+ '<p><label>Source locale (blank = site language)<br><input type="text" id="s-source" value="' + esc( s.source_locale || '' ) + '"></label></p>'
			+ '<p><label><input type="checkbox" id="s-alt"' + ( s.translate_alt ? ' checked' : '' ) + '> Translate image alt text</label></p>'

			+ '<h2>Automatic translation</h2>'
			+ '<p><label><input type="checkbox" id="s-auto"' + ( a.enabled ? ' checked' : '' ) + '> Enable automatic translation on publish</label></p>'
			+ '<p>Eligible content types:<br>' + checkboxes( 'auto_types', typeOpts, a.post_types || [] ) + '</p>'
			+ '<p>Target languages (blank = all):<br>' + checkboxes( 'auto_locales', locOpts, a.locales || [] ) + '</p>'
			+ '<p><label>Connection<br><select id="s-auto-conn">' + connOpts + '</select></label></p>'
			+ '<p><label><input type="checkbox" id="s-retrans"' + ( a.retranslate ? ' checked' : '' ) + '> Retranslate when published source text changes</label></p>'
			+ '<p><label><input type="checkbox" id="s-protect"' + ( a.protect_manual !== false ? ' checked' : '' ) + '> Protect manually edited translations</label></p>'

			+ '<h2>Queue</h2>'
			+ '<p><label>Maximum posts per translation batch (1–200)<br><input type="number" id="s-batch-limit" min="1" max="200" value="' + esc( s.batch_limit || 10 ) + '"></label>'
			+ ' <span class="hlt-muted">Maximum number of posts you can select and start translating at once.</span></p>'
			+ '<p><label><input type="checkbox" id="s-paused"' + ( s.queue_paused ? ' checked' : '' ) + '> Pause the queue</label></p>'
			+ '<p><label>Jobs per run (1–200)<br><input type="number" id="s-per-run" min="1" max="200" value="' + esc( s.batch_per_run || 10 ) + '"></label>'
			+ ' <span class="hlt-muted">Jobs per cron tick; "Process now" uses up to 50 per click. Web runs stop claiming new jobs after 20 seconds.</span></p>'
			+ '<p>Fallback connections (tried in order after a transient failure):<br>' + checkboxes( 'fallbacks', connFbOpts, s.fallbacks || [] ) + '</p>'

			+ '<h2>Custom fields (ACF)</h2>'
			+ '<p class="hlt-muted">Advanced: a JSON map of post type → array of ACF field keys. Translatable fields:</p>'
			+ '<p><label>Fields to translate<br><textarea id="s-acf" rows="3" style="width:480px">' + esc( JSON.stringify( s.acf_fields || {} ) ) + '</textarea></label></p>'
			+ '<p><label>Fields exposed publicly over REST<br><textarea id="s-acf-public" rows="3" style="width:480px">' + esc( JSON.stringify( s.acf_public || {} ) ) + '</textarea></label></p>'

			+ '<h2>Maintenance</h2>'
			+ '<p><label><input type="checkbox" id="s-del"' + ( s.delete_data_on_uninstall ? ' checked' : '' ) + '> Delete all plugin data on uninstall (off by default)</label></p>';
	}

	function group( name ) {
		return Array.prototype.slice.call( document.querySelectorAll( 'input[data-group="' + name + '"]:checked' ) ).map( function ( c ) { return c.value; } );
	}
	function parseJSON( id ) {
		try { var v = JSON.parse( el( id ).value || '{}' ); return ( v && typeof v === 'object' ) ? v : {}; } catch ( e ) { return null; }
	}

	function save() {
		var acf = parseJSON( 's-acf' ), acfPub = parseJSON( 's-acf-public' );
		if ( acf === null || acfPub === null ) {
			el( 'hlt-settings-result' ).innerHTML = '<span class="hlt-error">Custom-field JSON is invalid.</span>';
			return;
		}
		var payload = {
			locales: ( el( 's-locales' ).value || '' ).split( ',' ).map( function ( x ) { return x.trim(); } ).filter( Boolean ),
			source_locale: el( 's-source' ).value.trim(),
			translate_alt: el( 's-alt' ).checked,
			queue_paused: el( 's-paused' ).checked,
			batch_per_run: parseInt( el( 's-per-run' ).value, 10 ) || 10,
			batch_limit: parseInt( el( 's-batch-limit' ).value, 10 ) || 10,
			fallbacks: group( 'fallbacks' ),
			delete_data_on_uninstall: el( 's-del' ).checked,
			automation: {
				enabled: el( 's-auto' ).checked,
				post_types: group( 'auto_types' ),
				locales: group( 'auto_locales' ),
				connection: el( 's-auto-conn' ).value,
				retranslate: el( 's-retrans' ).checked,
				protect_manual: el( 's-protect' ).checked
			},
			acf_fields: acf,
			acf_public: acfPub
		};
		el( 'hlt-settings-result' ).textContent = '';
		api( { path: '/hlt/v2/settings', method: 'POST', data: payload } ).then( function ( s ) {
			current = s;
			el( 'hlt-settings-result' ).innerHTML = '<span class="hlt-ok">Saved.</span>';
		} ).catch( function ( e ) {
			el( 'hlt-settings-result' ).innerHTML = '<span class="hlt-error">' + esc( e.message || 'Error' ) + '</span>';
		} );
	}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', init ); }
}() );
