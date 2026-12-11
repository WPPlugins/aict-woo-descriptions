/* AI Central Tools – Product Descriptions: the drafts screen's progress bar (refreshes while a run is going). */
( function () {
	'use strict';
	var C = window.AICT_WOO_DRAFTS;
	var bar = document.getElementById( 'aict-woo-bar' );
	var text = document.getElementById( 'aict-woo-progress-text' );
	if ( ! C || ! bar || ! text ) {
		return;
	}
	var lastDone = -1;
	function tick() {
		fetch( C.ajax + '?action=aict_woo_bulk_status&nonce=' + encodeURIComponent( C.nonce ), { credentials: 'same-origin' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					return;
				}
				var d = j.data;
				bar.value = d.percent;
				bar.textContent = d.percent + ' %';
				text.textContent = d.text;
				if ( d.queued > 0 ) {
					lastDone = d.done;
					window.setTimeout( tick, 5000 );
				} else if ( lastDone !== -1 && lastDone !== d.done ) {
					window.location.reload(); // the run just finished: show the new drafts
				}
			} )
			.catch( function () {} );
	}
	tick();
}() );
