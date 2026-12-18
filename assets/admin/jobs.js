/* global HLT */
( function () {
	'use strict';

	var api = window.wp && window.wp.apiFetch;

	var state = { status: '', batch: new URLSearchParams( window.location.search ).get( 'batch' ) || '', page: 1, perPage: 20, paused: false, total: 0, counts: {}, timer: null, perRun: 10 };

	var STATUS = {
		pending: { label: 'Pending', cls: 'pending' },
		claimed: { label: 'Running', cls: 'running' },
		done: { label: 'Done', cls: 'done' },
		failed: { label: 'Failed', cls: 'failed' },
		cancelled: { label: 'Cancelled', cls: 'cancelled' }
	};

	var REASONS = {
		quota: { label: 'Out of quota / credit', cls: 'bad' },
		auth: { label: 'Invalid API key', cls: 'bad' },
		rate_limited: { label: 'Rate limited — will retry', cls: 'warn' },
		server: { label: 'Provider error — will retry', cls: 'warn' },
		network: { label: 'Network error — will retry', cls: 'warn' },
		request: { label: 'Request rejected', cls: 'bad' },
		content: { label: 'Unusable AI output', cls: 'bad' },
		config: { label: 'Not configured', cls: 'bad' },
		stalled: { label: 'Stalled', cls: 'bad' }
	};

	function el( id ) { return document.getElementById( id ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }

	function ago( iso ) {
		if ( ! iso ) { return '—'; }
		var t = Date.parse( String( iso ).replace( ' ', 'T' ) + 'Z' );
		if ( isNaN( t ) ) { return esc( iso ); }
		var s = Math.max( 0, Math.round( ( Date.now() - t ) / 1000 ) );
		if ( s < 60 ) { return s + 's ago'; }
		var m = Math.round( s / 60 );
		if ( m < 60 ) { return m + 'm ago'; }
		var h = Math.round( m / 60 );
		if ( h < 24 ) { return h + 'h ago'; }
		return Math.round( h / 24 ) + 'd ago';
	}

	function init() {
		el( 'hlt-run' ).addEventListener( 'click', function () { kick( 'hlt-run', '/hlt/v2/jobs/run', { max: state.perRun }, 'Process now' ); } );
		el( 'hlt-retry-all' ).addEventListener( 'click', function () { kick( 'hlt-retry-all', '/hlt/v2/jobs/retry-all', {}, 'Retry all failed' ); } );
		el( 'hlt-clear' ).addEventListener( 'click', function () {
			if ( window.confirm( 'Remove finished jobs (done and cancelled) from the list?' ) ) {
				kick( 'hlt-clear', '/hlt/v2/jobs/clear', { statuses: [ 'done', 'cancelled' ] }, 'Clear finished' );
			}
		} );
		el( 'hlt-refresh' ).addEventListener( 'click', function () { refresh(); } );
		el( 'hlt-pause' ).addEventListener( 'click', togglePause );
		el( 'hlt-auto' ).addEventListener( 'change', toggleAuto );
		loadSettings();
		refresh();
	}

	function kick( btnId, path, data, label ) {
		var btn = el( btnId );
		btn.disabled = true;
		var prev = btn.textContent;
		btn.textContent = '…';
		api( { path: path, method: 'POST', data: data } ).then( function () {
			btn.disabled = false; btn.textContent = label || prev; refresh();
		} ).catch( function () {
			btn.disabled = false; btn.textContent = label || prev; refresh();
		} );
	}

	function loadSettings() {
		api( { path: '/hlt/v2/settings' } ).then( function ( s ) {
			state.paused = !! s.queue_paused;
			state.perRun = Math.min( 50, s.batch_per_run || 10 );
			renderPause();
		} ).catch( function () {} );
	}

	function renderPause() {
		el( 'hlt-pause' ).textContent = state.paused ? 'Resume queue' : 'Pause queue';
	}

	function togglePause() {
		api( { path: '/hlt/v2/settings', method: 'POST', data: { queue_paused: ! state.paused } } ).then( function ( s ) {
			state.paused = !! s.queue_paused; renderPause();
		} ).catch( function () {} );
	}

	function toggleAuto() {
		if ( state.timer ) { window.clearInterval( state.timer ); state.timer = null; }
		if ( el( 'hlt-auto' ).checked ) {
			state.timer = window.setInterval( function () { refresh(); }, 5000 );
		}
	}

	function setStatus( status ) {
		state.status = status === state.status ? state.status : status;
		state.page = 1;
		refresh();
	}

	function refresh() {
		var q = '/hlt/v2/jobs?per_page=' + state.perPage + '&page=' + state.page;
		if ( state.status ) { q += '&status=' + encodeURIComponent( state.status ); }
		if ( state.batch ) { q += '&batch=' + encodeURIComponent( state.batch ); }
		api( { path: q } ).then( function ( r ) {
			state.total = r.total || 0;
			state.counts = r.counts || {};
			renderStats( r.counts || {}, r.stalled || 0 );
			renderProgress( r.counts || {} );
			renderTable( r.jobs || [] );
			renderPager();
		} ).catch( function ( e ) {
			el( 'hlt-jobs-list' ).innerHTML = '<p class="hlt-error">' + esc( ( e && e.message ) || 'Error' ) + '</p>';
		} );
	}

	function renderStats( counts, stalled ) {
		var total = ( counts.pending || 0 ) + ( counts.claimed || 0 ) + ( counts.done || 0 ) + ( counts.failed || 0 ) + ( counts.cancelled || 0 );
		var cards = [
			{ key: '', label: 'All', n: total },
			{ key: 'pending', label: 'Pending', n: counts.pending || 0 },
			{ key: 'claimed', label: 'Running', n: counts.claimed || 0 },
			{ key: 'done', label: 'Done', n: counts.done || 0 },
			{ key: 'failed', label: 'Failed', n: counts.failed || 0 },
			{ key: 'cancelled', label: 'Cancelled', n: counts.cancelled || 0 }
		];
		var html = '';
		cards.forEach( function ( c ) {
			var on = c.key === state.status ? ' is-active' : '';
			var tone = c.key ? ' tone-' + ( STATUS[ c.key ] ? STATUS[ c.key ].cls : '' ) : '';
			html += '<button type="button" class="hlt-card' + on + tone + '" data-status="' + esc( c.key ) + '">'
				+ '<span class="hlt-card-n">' + c.n + '</span><span class="hlt-card-l">' + esc( c.label ) + '</span></button>';
		} );
		if ( stalled ) {
			html += '<span class="hlt-stalled" title="Jobs whose lease expired; they are reclaimed automatically">' + stalled + ' stalled</span>';
		}
		var box = el( 'hlt-stats' );
		box.innerHTML = html;
		Array.prototype.forEach.call( box.querySelectorAll( '.hlt-card' ), function ( b ) {
			b.addEventListener( 'click', function () { setStatus( b.dataset.status ); } );
		} );
	}

	function renderProgress( counts ) {
		var done = counts.done || 0;
		var total = ( counts.pending || 0 ) + ( counts.claimed || 0 ) + done + ( counts.failed || 0 );
		var box = el( 'hlt-progress' );
		if ( ! total ) { box.innerHTML = state.batch ? '<a href="admin.php?page=hlt-translations-jobs">Show all jobs</a>' : ''; return; }
		var pct = Math.round( ( done / total ) * 100 );
		box.innerHTML = ( state.batch ? '<strong>Selected batch</strong> · <a href="admin.php?page=hlt-translations-jobs">Show all jobs</a> ' : '' )
			+ '<div class="hlt-bar"><div class="hlt-bar-fill" style="width:' + pct + '%"></div></div>'
			+ '<span class="hlt-muted">' + done + ' of ' + total + ' complete'
			+ ( counts.failed ? ' · ' + counts.failed + ' failed' : '' )
			+ ( ( counts.pending || counts.claimed ) ? ' · ' + ( ( counts.pending || 0 ) + ( counts.claimed || 0 ) ) + ' remaining' : '' )
			+ '</span>';
	}

	function statusPill( s ) {
		var def = STATUS[ s ] || { label: s, cls: '' };
		return '<span class="hlt-pill ' + def.cls + '">' + esc( def.label ) + '</span>';
	}

	function postCell( j ) {
		if ( ! j.post_exists ) { return '<span class="hlt-muted">#' + j.post_id + ' (deleted)</span>'; }
		var title = j.post_title || ( '#' + j.post_id );
		var inner = j.edit_link
			? '<a href="' + esc( j.edit_link ) + '" target="_blank" rel="noopener">' + esc( title ) + '</a>'
			: esc( title );
		return inner + ( j.post_type ? '<br><span class="hlt-muted">' + esc( j.post_type ) + ' · #' + j.post_id + '</span>' : '<br><span class="hlt-muted">#' + j.post_id + '</span>' );
	}

	function providerCell( j ) {
		var over = ( j.active && j.connection && j.active !== j.connection );
		if ( over ) {
			return '<span class="hlt-muted">' + esc( j.connection || 'default' ) + '</span> <span class="hlt-pill warn" title="Switched provider after a transient error">→ ' + esc( j.active ) + '</span>';
		}
		return '<span class="hlt-muted">' + esc( j.active || j.connection || 'default' ) + '</span>';
	}

	function errorCell( j ) {
		if ( ! j.error && ! j.reason ) { return ''; }
		var r = REASONS[ j.reason ];
		var badge = r ? '<span class="hlt-pill ' + r.cls + '">' + esc( r.label ) + '</span><br>' : '';
		return '<div class="hlt-errcell" title="' + esc( j.error || '' ) + '">' + badge + '<span class="hlt-muted">' + esc( j.error || '' ) + '</span></div>';
	}

	function renderTable( jobs ) {
		if ( ! jobs.length ) {
			el( 'hlt-jobs-list' ).innerHTML = '<p class="hlt-empty">' + esc( state.status ? 'No ' + state.status + ' jobs.' : 'No jobs yet. Start a translation from the Translate screen.' ) + '</p>';
			return;
		}
		var html = '<table class="widefat striped hlt-jobs-table"><thead><tr>'
			+ '<th>ID</th><th>Post</th><th>Language</th><th>Status</th><th>Tries</th><th>Provider</th><th>Updated</th><th>Details</th><th></th>'
			+ '</tr></thead><tbody>';
		jobs.forEach( function ( j ) {
			html += '<tr>'
				+ '<td class="hlt-id">' + j.id + '</td>'
				+ '<td>' + postCell( j ) + '</td>'
				+ '<td>' + esc( j.label || j.locale ) + '<br><span class="hlt-muted">' + esc( j.locale ) + '</span></td>'
				+ '<td>' + statusPill( j.status ) + '</td>'
				+ '<td>' + j.attempts + '</td>'
				+ '<td>' + providerCell( j ) + '</td>'
				+ '<td class="hlt-muted" title="' + esc( j.updated ) + '">' + ago( j.updated ) + '</td>'
				+ '<td>' + errorCell( j ) + '</td>'
				+ '<td class="hlt-row-actions">'
				+ ( j.status === 'failed' ? '<button class="button button-small hlt-retry" data-id="' + j.id + '">Retry</button> ' : '' )
				+ ( ( j.status === 'pending' || j.status === 'claimed' ) ? '<button class="button button-small hlt-cancel" data-id="' + j.id + '">Cancel</button>' : '' )
				+ '</td></tr>';
		} );
		html += '</tbody></table>';
		el( 'hlt-jobs-list' ).innerHTML = html;
		bind();
	}

	function renderPager() {
		var box = el( 'hlt-pager' );
		var pages = Math.max( 1, Math.ceil( state.total / state.perPage ) );
		if ( state.total <= state.perPage ) { box.innerHTML = ''; return; }
		var from = ( ( state.page - 1 ) * state.perPage ) + 1;
		var to = Math.min( state.total, state.page * state.perPage );
		box.innerHTML = '<button class="button button-small" id="hlt-prev"' + ( state.page <= 1 ? ' disabled' : '' ) + '>‹ Prev</button> '
			+ '<span class="hlt-muted">' + from + '–' + to + ' of ' + state.total + '</span> '
			+ '<button class="button button-small" id="hlt-next"' + ( state.page >= pages ? ' disabled' : '' ) + '>Next ›</button>';
		if ( el( 'hlt-prev' ) ) { el( 'hlt-prev' ).addEventListener( 'click', function () { if ( state.page > 1 ) { state.page--; refresh(); } } ); }
		if ( el( 'hlt-next' ) ) { el( 'hlt-next' ).addEventListener( 'click', function () { if ( state.page < pages ) { state.page++; refresh(); } } ); }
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
		api( { path: '/hlt/v2/jobs/' + id + '/' + action, method: 'POST' } ).then( function () { refresh(); } ).catch( function () { refresh(); } );
	}

	if ( api ) { document.addEventListener( 'DOMContentLoaded', init ); }
}() );
