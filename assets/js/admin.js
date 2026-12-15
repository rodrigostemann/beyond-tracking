/**
 * Beyond Tracking: settings screen.
 *
 * Tabs, collapsible cards, switches, connection tests, the homepage check and the log.
 * Server answers are always written with textContent, never as HTML.
 */
( function () {
	'use strict';

	var cfg = window.BeyondTracking || { strings: {} };
	var S = cfg.strings || {};
	var form = document.getElementById( 'bt-form' );
	var dirty = false;

	function $( id ) {
		return document.getElementById( id );
	}

	function each( selector, fn, root ) {
		Array.prototype.forEach.call( ( root || document ).querySelectorAll( selector ), fn );
	}

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( '_ajax_nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	function busy( button, on, label ) {
		if ( on ) {
			button.dataset.label = button.textContent;
			button.disabled = true;
			button.classList.add( 'is-loading' );
			if ( label ) {
				button.lastChild.textContent = label;
			}
		} else {
			button.disabled = false;
			button.classList.remove( 'is-loading' );
			if ( label && button.dataset.label ) {
				button.lastChild.textContent = button.dataset.label.trim();
			}
		}
	}

	/* Tabs ------------------------------------------------------------ */

	var tabs = document.querySelectorAll( '.bt-tab' );
	var current = 'general';

	function openTab( id ) {
		if ( ! $( 'bt-panel-' + id ) ) {
			id = 'general';
		}
		current = id;
		each( '.bt-tab', function ( tab ) {
			var on = tab.getAttribute( 'data-tab' ) === id;
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			tab.tabIndex = on ? 0 : -1;
			$( 'bt-panel-' + tab.getAttribute( 'data-tab' ) ).hidden = ! on;
		} );
		var savebar = $( 'bt-savebar' );
		if ( savebar ) {
			savebar.hidden = 'health' === id;
		}
	}

	each( '.bt-tab', function ( tab, index ) {
		tab.addEventListener( 'click', function () {
			openTab( tab.getAttribute( 'data-tab' ) );
			if ( window.history.replaceState ) {
				window.history.replaceState( null, '', '#' + tab.getAttribute( 'data-tab' ) );
			}
		} );
		tab.addEventListener( 'keydown', function ( e ) {
			if ( 'ArrowRight' !== e.key && 'ArrowLeft' !== e.key ) {
				return;
			}
			e.preventDefault();
			var next = ( index + ( 'ArrowRight' === e.key ? 1 : -1 ) + tabs.length ) % tabs.length;
			tabs[ next ].focus();
			tabs[ next ].click();
		} );
	} );

	var fromQuery = ( window.location.search.match( /[?&]tab=([a-z]+)/ ) || [] )[ 1 ];
	openTab( window.location.hash.replace( '#', '' ) || fromQuery || 'general' );
	window.addEventListener( 'hashchange', function () {
		var id = window.location.hash.replace( '#', '' );
		if ( id && $( 'bt-panel-' + id ) ) {
			openTab( id );
		}
	} );

	each( '[data-goto]', function ( button ) {
		button.addEventListener( 'click', function () {
			var tab = document.querySelector( '.bt-tab[data-tab="' + button.getAttribute( 'data-goto' ) + '"]' );
			if ( tab ) {
				tab.click();
				tab.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		} );
	} );

	/* Cards ----------------------------------------------------------- */

	function setFold( fold, open ) {
		fold.classList.toggle( 'is-open', open );
		var toggle = fold.querySelector( '.bt-fold-toggle' );
		if ( toggle ) {
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}
	}

	each( '.bt-fold', function ( fold ) {
		var flip = function () {
			setFold( fold, ! fold.classList.contains( 'is-open' ) );
		};
		fold.querySelector( '.bt-fold-toggle' ).addEventListener( 'click', flip );
		fold.querySelector( '.bt-chevron' ).addEventListener( 'click', flip );

		var box = fold.querySelector( '.bt-fold-head input[type="checkbox"]' );
		if ( box ) {
			box.addEventListener( 'change', function () {
				fold.classList.toggle( 'is-on', box.checked );
				if ( box.checked ) {
					setFold( fold, true );
				}
			} );
		}
	} );

	each( '.bt-setting input[type="checkbox"]', function ( box ) {
		box.addEventListener( 'change', function () {
			box.closest( '.bt-setting' ).classList.toggle( 'is-on', box.checked );
		} );
	} );

	each( '[data-fill]', function ( button ) {
		button.addEventListener( 'click', function () {
			var field = $( button.getAttribute( 'data-fill' ) );
			if ( field ) {
				field.value = button.getAttribute( 'data-value' );
				field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				field.focus();
				button.hidden = true;
			}
		} );
	} );

	each( '.bt-clear-secret', function ( button ) {
		button.addEventListener( 'click', function () {
			var field = button.closest( '.bt-field' );
			field.querySelector( '.bt-clear-flag' ).value = '1';
			field.querySelector( 'input[type="password"]' ).value = '';
			field.querySelector( 'input[type="password"]' ).placeholder = '';
			field.classList.add( 'is-clearing' );
			button.textContent = S.clear_soon || '';
			button.disabled = true;
			dirty = true;
		} );
	} );

	/* Save ------------------------------------------------------------ */

	if ( form ) {
		form.addEventListener( 'input', function () {
			dirty = true;
		} );
		form.addEventListener( 'change', function () {
			dirty = true;
		} );
		form.addEventListener( 'submit', function () {
			// Come back to the same tab after saving.
			var referer = form.querySelector( 'input[name="_wp_http_referer"]' );
			if ( referer ) {
				referer.value = referer.value.replace( /([?&])tab=[a-z]+&?/, '$1' ).replace( /[?&]$/, '' ) + '&tab=' + current;
			}
			var save = $( 'bt-save' );
			window.setTimeout( function () {
				busy( save, true, S.saving );
			}, 0 );
		} );
		window.addEventListener( 'pageshow', function () {
			var save = $( 'bt-save' );
			if ( save && save.classList.contains( 'is-loading' ) ) {
				busy( save, false, S.saving );
			}
		} );
	}

	/* Connection tests ------------------------------------------------ */

	each( '.bt-test-btn', function ( button ) {
		button.addEventListener( 'click', function () {
			var out = button.parentNode.querySelector( '.bt-test-result' );
			out.className = 'bt-test-result';
			if ( dirty ) {
				out.textContent = S.unsaved;
				out.classList.add( 'is-bad' );
				return;
			}
			busy( button, true, S.testing );
			out.textContent = '';
			post( 'beyond_tracking_test', { which: button.getAttribute( 'data-which' ) } )
				.then( function ( res ) {
					var data = res && res.data ? res.data : {};
					out.textContent = data.message || S.error;
					out.classList.add( res && res.success && data.ok ? 'is-ok' : 'is-bad' );
				} )
				.catch( function () {
					out.textContent = S.error;
					out.classList.add( 'is-bad' );
				} )
				.then( function () {
					busy( button, false, S.testing );
				} );
		} );
	} );

	/* Homepage check -------------------------------------------------- */

	var scan = $( 'bt-scan' );
	if ( scan ) {
		scan.addEventListener( 'click', function () {
			var status = $( 'bt-scan-status' );
			var list = $( 'bt-scan-rows' );
			busy( scan, true );
			status.textContent = S.scanning;
			list.textContent = '';
			post( 'beyond_tracking_scan' )
				.then( function ( res ) {
					var data = res && res.data ? res.data : {};
					status.textContent = data.message || S.error;
					( data.rows || [] ).forEach( function ( row ) {
						var li = document.createElement( 'li' );
						li.className = 'is-' + String( row.status ).replace( /[^a-z]/g, '' );
						var dot = document.createElement( 'span' );
						dot.className = 'bt-dot';
						var main = document.createElement( 'span' );
						main.className = 'bt-check-main';
						var title = document.createElement( 'strong' );
						title.textContent = row.label;
						var text = document.createElement( 'small' );
						text.textContent = row.text;
						main.appendChild( title );
						main.appendChild( text );
						li.appendChild( dot );
						li.appendChild( main );
						list.appendChild( li );
					} );
				} )
				.catch( function () {
					status.textContent = S.error;
				} )
				.then( function () {
					busy( scan, false );
				} );
		} );
	}

	/* Log ------------------------------------------------------------- */

	var clear = $( 'bt-clear-log' );
	if ( clear ) {
		clear.addEventListener( 'click', function () {
			if ( ! window.confirm( S.confirm_log ) ) {
				return;
			}
			busy( clear, true );
			post( 'beyond_tracking_clear_log' ).then( function () {
				window.location.hash = 'health';
				window.location.reload();
			} );
		} );
	}
}() );
