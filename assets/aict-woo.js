/* AI Central Tools – Product Descriptions: the product screen (generate, preview, apply, undo, restore, translate). */
( function () {
	'use strict';
	var C = window.AICT_WOO;
	var btn = document.getElementById( 'aict-woo-generate' );
	if ( ! C || ! btn ) {
		return;
	}
	var status = document.getElementById( 'aict-woo-status' );
	var metaBox = document.getElementById( 'aict-woo-meta' );
	var dialog = document.getElementById( 'aict-woo-dialog' );
	var flag = document.getElementById( 'aict-woo-applied' );
	var pending = null; // the last generated reply, shown in the dialog
	var before = null; // the editor text before Apply, for Undo

	function val( id ) {
		var el = document.getElementById( id );
		return el ? el.value : '';
	}
	/* The block editor (when a site enables it for products) keeps the text in the core/editor store. */
	function blockEditor() {
		var d = window.wp && window.wp.data;
		return d && d.select && d.select( 'core/editor' ) && typeof d.select( 'core/editor' ).getEditedPostContent === 'function' ? d : null;
	}
	function currentDescription() {
		var be = blockEditor();
		if ( be && ! document.getElementById( 'content' ) ) {
			return be.select( 'core/editor' ).getEditedPostContent() || '';
		}
		if ( window.tinymce && window.tinymce.get( 'content' ) && ! window.tinymce.get( 'content' ).isHidden() ) {
			return window.tinymce.get( 'content' ).getContent();
		}
		return val( 'content' );
	}
	function setDescription( html ) {
		var be = blockEditor();
		if ( be && ! document.getElementById( 'content' ) ) {
			be.dispatch( 'core/editor' ).editPost( { content: html } );
			if ( window.wp.blocks && window.wp.blocks.parse ) {
				be.dispatch( 'core/block-editor' ).resetBlocks( window.wp.blocks.parse( html ) );
			}
			return;
		}
		var ed = window.tinymce && window.tinymce.get( 'content' );
		if ( ed && ! ed.isHidden() ) {
			ed.setContent( html );
			ed.fire( 'change' );
		}
		var ta = document.getElementById( 'content' );
		if ( ta ) {
			ta.value = html;
			ta.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}
	}
	function setMeta( text ) {
		if ( metaBox ) {
			metaBox.value = text;
		}
		var yoast = document.getElementById( 'yoast_wpseo_metadesc' );
		if ( yoast ) {
			yoast.value = text;
		}
	}
	function shortDescription() {
		var ed = window.tinymce && window.tinymce.get( 'excerpt' );
		return ed && ! ed.isHidden() ? ed.getContent( { format: 'text' } ) : val( 'excerpt' );
	}
	/* The current text shown as plain text: it may hold markup nobody checked, so it is never parsed as HTML here. */
	function plain( html ) {
		var doc = new DOMParser().parseFromString( '<body>' + html + '</body>', 'text/html' );
		return ( doc.body.textContent || '' ).replace( /\n{3,}/g, '\n\n' ).trim();
	}
	function post( fields ) {
		var body = new URLSearchParams();
		body.set( 'nonce', C.nonce );
		body.set( 'post_id', val( 'post_ID' ) );
		Object.keys( fields ).forEach( function ( k ) {
			if ( Array.isArray( fields[ k ] ) ) {
				fields[ k ].forEach( function ( v ) { body.append( k + '[]', v ); } );
			} else {
				body.set( k, fields[ k ] );
			}
		} );
		return fetch( C.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } );
	}
	function leftText( d ) {
		if ( d.rows !== null && d.rows !== undefined ) {
			return ' ' + C.str.rows.replace( '%d', d.rows );
		}
		if ( d.credits !== null && d.credits !== undefined ) {
			return ' ' + C.str.left.replace( '%d', d.credits );
		}
		return '';
	}
	function openDialog( d ) {
		var now = plain( currentDescription() );
		var b = document.getElementById( 'aict-woo-before' );
		b.textContent = now !== '' ? now : C.str.empty;
		b.style.whiteSpace = 'pre-wrap';
		document.getElementById( 'aict-woo-after' ).innerHTML = d.html; // built from escaped markdown and passed through wp_kses_post on the server
		document.getElementById( 'aict-woo-dialog-meta' ).textContent = d.meta || '';
		document.getElementById( 'aict-woo-dialog-missing' ).textContent = d.missing ? '[' + d.missing + ']' : '';
		var q = document.getElementById( 'aict-woo-dialog-score' ); // [2.0.1] quality score + up to 3 hints
		if ( q ) {
			q.textContent = '';
			if ( d.quality && d.quality.label ) {
				var qs = document.createElement( 'strong' ), ul = document.createElement( 'ul' );
				qs.textContent = d.quality.label;
				q.appendChild( qs );
				( d.quality.hints || [] ).forEach( function ( h ) {
					var li = document.createElement( 'li' );
					li.textContent = h;
					ul.appendChild( li );
				} );
				q.appendChild( ul );
			}
		}
		if ( dialog.showModal ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
		document.getElementById( 'aict-woo-apply' ).focus();
	}
	function closeDialog() {
		if ( dialog.close ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
		btn.focus();
	}

	btn.addEventListener( 'click', function () {
		btn.disabled = true;
		status.textContent = C.str.working;
		post( { action: 'aict_woo_generate', name: val( 'title' ), short: shortDescription() } )
			.then( function ( j ) {
				btn.disabled = false;
				if ( ! j || ! j.success ) {
					status.textContent = ( j && j.data && j.data.message ) || C.str.failed;
					return;
				}
				pending = j.data;
				status.textContent = C.str.done + leftText( j.data );
				openDialog( j.data );
			} )
			.catch( function () {
				btn.disabled = false;
				status.textContent = C.str.failed;
			} );
	} );

	document.getElementById( 'aict-woo-apply' ).addEventListener( 'click', function () {
		if ( ! pending ) {
			return;
		}
		before = currentDescription();
		setDescription( pending.html );
		if ( pending.meta ) {
			setMeta( pending.meta );
		}
		if ( flag ) {
			flag.value = '1';
		}
		closeDialog();
		status.textContent = C.str.applied + ' ';
		var u = document.createElement( 'button' );
		u.type = 'button';
		u.className = 'button-link';
		u.textContent = C.str.undo;
		u.addEventListener( 'click', function () {
			setDescription( before );
			if ( flag ) {
				flag.value = '';
			}
			status.textContent = C.str.undone;
		} );
		status.appendChild( u );
		pending = null;
	} );
	document.getElementById( 'aict-woo-cancel' ).addEventListener( 'click', function () {
		pending = null;
		closeDialog();
		status.textContent = C.str.discarded;
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '.aict-woo-restore' ), function ( b ) {
		b.addEventListener( 'click', function () {
			if ( ! window.confirm( C.str.restore ) ) {
				return;
			}
			b.disabled = true;
			post( { action: 'aict_woo_restore', index: b.getAttribute( 'data-index' ) } )
				.then( function ( j ) {
					if ( ! j || ! j.success ) {
						b.disabled = false;
						status.textContent = ( j && j.data && j.data.message ) || C.str.failed;
						return;
					}
					setDescription( j.data.html );
					status.textContent = C.str.restored;
					window.location.reload();
				} )
				.catch( function () {
					b.disabled = false;
					status.textContent = C.str.failed;
				} );
		} );
	} );

	var tr = document.getElementById( 'aict-woo-translate' );
	if ( tr ) {
		var trStatus = document.getElementById( 'aict-woo-translate-status' );
		tr.addEventListener( 'click', function () {
			var langs = Array.prototype.filter.call( document.querySelectorAll( '.aict-woo-lang' ), function ( c ) {
				return c.checked && ! c.disabled;
			} ).map( function ( c ) { return c.value; } );
			if ( ! langs.length ) {
				trStatus.textContent = C.str.nolang;
				return;
			}
			tr.disabled = true;
			post( { action: 'aict_woo_translate', langs: langs } )
				.then( function ( j ) {
					tr.disabled = false;
					trStatus.textContent = j && j.success ? C.str.queued : ( ( j && j.data && j.data.message ) || C.str.failed );
				} )
				.catch( function () {
					tr.disabled = false;
					trStatus.textContent = C.str.failed;
				} );
		} );
	}
}() );
