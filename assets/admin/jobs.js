/* global HLT */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;
	var paused = false;

	function el( id ) { return document.getElementById( id ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }

	var REASONS = {
		quota: { label: 'Out of quota / credit', cls: 'missing' },
		auth: { label: 'Invalid API key', cls: 'missing' },
		rate_limited: { label: 'Rate limited — will retry', cls: '' },
		server: { label: 'Provider error — will retry', cls: '' },
		network: { label: 'Network error — will retry', cls: '' },
		request: { label: 'Request rejected', cls: 'missing' },
		content: { label: 'Unusable AI output', cls: 'missing' },
		config: { label: 'Not configured', cls: 'missing' },
		stalled: { label: 'Stalled', cls: 'missing' }
	};

	function renderProgress( counts ) {
		var done = counts.done || 0;
		var total = ( counts.pending || 0 ) + ( counts.claimed || 0 ) + done + ( counts.failed || 0 );
		var box = el( 'hlt-progress' );
		if ( ! box ) { return; }
		if ( ! total ) { box.innerHTML = ''; return; }
		var pct = Math.round( ( done / total ) * 100 );
		box.innerHTML = '<div class="hlt-bar"><div class="hlt-bar-fill" style="width:' + pct + '%"></div></div>'
			+ '<span class="hlt-muted">' + done + ' of ' + total + ' complete'
			+ ( counts.failed ? ' · ' + counts.failed + ' failed' : '' )
			+ ( ( counts.pending || counts.claimed ) ? ' · ' + ( ( counts.pending || 0 ) + ( counts.claimed || 0 ) ) + ' remaining' : '' )
			+ '</span>';
	}

	function errorCell( j ) {
		var over = ( j.active && j.connection && j.active !== j.connection )
			? '<span class="hlt-badge" title="Switched provider after a transient error">→ ' + esc( j.active ) + '</span> '
			: '';
		if ( ! j.error && ! j.reason ) { return over; }
		var r = REASONS[ j.reason ];
		var badge = r ? '<span class="hlt-badge ' + r.cls + '">' + esc( r.label ) + '</span> ' : '';
		// Full provider message on hover; concise category in view.
		return over + '<span title="' + esc( j.error || '' ) + '">' + badge + '<span class="hlt-muted">' + esc( j.error || '' ) + '</span></span>';
	}

	function init() {
		el( 'hlt-refresh' ).addEventListener( 'click', refresh );
		el( 'hlt-pause' ).addEventListener( 'click', togglePause );
		el( 'hlt-run' ).addEventListener( 'click', runNow );
		loadSettings();
		refresh();
	}

	function runNow() {
		var btn = el( 'hlt-run' );
		btn.disabled = true;
		btn.textContent = 'Processing…';
		api( { path: '/hlt/v2/jobs/run', method: 'POST', data: { max: 50 } } ).then( function () {
			btn.disabled = false; btn.textContent = 'Process now'; refresh();
		} ).catch( function () {
			btn.disabled = false; btn.textContent = 'Process now'; refresh();
		} );
	}

	function loadSettings() {
		api( { path: '/hlt/v2/settings' } ).then( function ( s ) {
			paused = !! s.queue_paused;
			renderPauseButton();
		} ).catch( function () {} );
	}

	function renderPauseButton() {
		el( 'hlt-pause' ).textContent = paused ? 'Resume queue' : 'Pause queue';
	}

	function togglePause() {
		api( { path: '/hlt/v2/settings', method: 'POST', data: { queue_paused: ! paused } } ).then( function ( s ) {
			paused = !! s.queue_paused; renderPauseButton();
		} ).catch( function () {} );
	}

	function refresh() {
		api( { path: '/hlt/v2/jobs?per_page=50' } ).then( function ( r ) { render( r.jobs || [] ); } )
			.catch( function ( e ) { el( 'hlt-jobs-list' ).innerHTML = '<p class="hlt-error">' + esc( e.message || 'Error' ) + '</p>'; } );
	}

	function render( jobs ) {
		var counts = {};
		jobs.forEach( function ( j ) { counts[ j.status ] = ( counts[ j.status ] || 0 ) + 1; } );
		var health = '';
		[ 'pending', 'claimed', 'done', 'failed', 'cancelled' ].forEach( function ( s ) {
			health += '<div class="hlt-stat"><strong>' + ( counts[ s ] || 0 ) + '</strong>' + esc( s ) + '</div>';
		} );
		el( 'hlt-health' ).innerHTML = health;
		renderProgress( counts );

		if ( ! jobs.length ) { el( 'hlt-jobs-list' ).innerHTML = '<p>' + esc( 'No jobs yet.' ) + '</p>'; return; }
		var html = '<table class="widefat"><thead><tr><th>ID</th><th>Post</th><th>Lang</th><th>Status</th><th>Tries</th><th>Error</th><th></th></tr></thead><tbody>';
		jobs.forEach( function ( j ) {
			html += '<tr><td>' + j.id + '</td><td>' + j.post_id + '</td><td>' + esc( j.locale ) + '</td>'
				+ '<td>' + esc( j.status ) + '</td><td>' + j.attempts + '</td><td>' + errorCell( j ) + '</td><td>'
				+ ( j.status === 'failed' ? '<button class="button hlt-retry" data-id="' + j.id + '">Retry</button> ' : '' )
				+ ( j.status === 'pending' || j.status === 'claimed' ? '<button class="button hlt-cancel" data-id="' + j.id + '">Cancel</button>' : '' )
				+ '</td></tr>';
		} );
		html += '</tbody></table>';
		el( 'hlt-jobs-list' ).innerHTML = html;
		bind();
	}

	function bind() {
		Array.prototype.forEach.call( document.querySelectorAll( '.hlt-retry' ), function ( b ) {
			b.addEventListener( 'click', function () { act( b.dataset.id, 'retry' ); } );
		} );
		Array.prototype.forEach.call( document.querySelectorAll( '.hlt-cancel' ), function ( b ) {
			b.addEventListener( 'click', function () { act( b.dataset.id, 'cancel' ); } );
		} );
	}

	function act( id, action ) {
		api( { path: '/hlt/v2/jobs/' + id + '/' + action, method: 'POST' } ).then( refresh ).catch( refresh );
	}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', init ); }
}() );
