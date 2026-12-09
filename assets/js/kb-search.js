/**
 * Support Captain – live search of the knowledge base.
 *
 * 1. [data-sc-kb-search] forms: results list below the search field (combobox pattern,
 *    arrow keys, Enter opens, Escape closes).
 * 2. [data-sc-kb-suggest] inputs (subject of the ticket form): suggests matching articles
 *    before the ticket is sent.
 *
 * No dependencies. Settings: window.supportCaptainSearch.
 */
( function () {
	'use strict';

	var cfg = window.supportCaptainSearch;
	if ( ! cfg || ! window.fetch ) {
		return;
	}

	function debounce( fn, wait ) {
		var t;
		return function () {
			var args = arguments;
			clearTimeout( t );
			t = setTimeout( function () {
				fn.apply( null, args );
			}, wait );
		};
	}

	var controllers = new WeakMap();

	function query( input, term, origin ) {
		var previous = controllers.get( input );
		if ( previous ) {
			previous.abort();
		}
		var controller = new AbortController();
		controllers.set( input, controller );
		var url = cfg.endpoint + ( cfg.endpoint.indexOf( '?' ) === -1 ? '?' : '&' ) + 'q=' + encodeURIComponent( term ) + '&origin=' + origin;
		return fetch( url, { signal: controller.signal, credentials: 'same-origin' } ).then( function ( r ) {
			return r.ok ? r.json() : { results: [] };
		} );
	}

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	// 1. Search boxes -------------------------------------------------------
	function initSearch( form ) {
		var input = form.querySelector( 'input[type="search"]' );
		var list = form.querySelector( '.sc-kb-search__results' );
		var status = form.querySelector( '.sc-kb-search__status' );
		if ( ! input || ! list ) {
			return;
		}
		var active = -1;

		function close() {
			list.hidden = true;
			list.innerHTML = '';
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
			active = -1;
		}

		function setActive( index ) {
			var items = list.querySelectorAll( '[role="option"]' );
			if ( ! items.length ) {
				return;
			}
			active = ( index + items.length ) % items.length;
			items.forEach( function ( item, i ) {
				item.setAttribute( 'aria-selected', i === active ? 'true' : 'false' );
			} );
			input.setAttribute( 'aria-activedescendant', items[ active ].id );
		}

		function render( data ) {
			list.innerHTML = '';
			var results = ( data && data.results ) || [];
			if ( ! results.length ) {
				list.appendChild( el( 'li', 'sc-kb-search__empty', cfg.i18n.noResults ) );
			}
			results.forEach( function ( r, i ) {
				var li = el( 'li', 'sc-kb-search__item' );
				li.id = input.id + '-opt-' + i;
				li.setAttribute( 'role', 'option' );
				li.setAttribute( 'aria-selected', 'false' );
				var a = el( 'a', '', '' );
				a.href = r.url;
				a.appendChild( el( 'span', 'sc-kb-search__title', r.title ) );
				if ( r.category ) {
					a.appendChild( el( 'span', 'sc-kb-search__cat', r.category ) );
				}
				if ( r.excerpt ) {
					a.appendChild( el( 'span', 'sc-kb-search__excerpt', r.excerpt ) );
				}
				li.appendChild( a );
				list.appendChild( li );
			} );
			if ( results.length && data.more_url ) {
				var more = el( 'li', 'sc-kb-search__more' );
				var link = el( 'a', '', cfg.i18n.viewAll );
				link.href = data.more_url;
				more.appendChild( link );
				list.appendChild( more );
			}
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			if ( status ) {
				status.textContent = results.length ? cfg.i18n.results.replace( '%d', results.length ) : cfg.i18n.noResults;
			}
		}

		var run = debounce( function () {
			var term = input.value.trim();
			if ( term.length < cfg.minLength ) {
				close();
				return;
			}
			query( input, term, 'search' ).then( render ).catch( function () {} );
		}, 250 );

		input.addEventListener( 'input', run );
		input.addEventListener( 'keydown', function ( e ) {
			if ( list.hidden ) {
				return;
			}
			if ( 'ArrowDown' === e.key ) {
				e.preventDefault();
				setActive( active + 1 );
			} else if ( 'ArrowUp' === e.key ) {
				e.preventDefault();
				setActive( active - 1 );
			} else if ( 'Enter' === e.key && active >= 0 ) {
				var link = list.querySelectorAll( '[role="option"] a' )[ active ];
				if ( link ) {
					e.preventDefault();
					window.location.href = link.href;
				}
			} else if ( 'Escape' === e.key ) {
				// Only close the list; the browser would also clear the search field.
				e.preventDefault();
				close();
			}
		} );
		document.addEventListener( 'click', function ( e ) {
			if ( ! form.contains( e.target ) ) {
				close();
			}
		} );
	}

	// 2. Suggestions in the ticket form -------------------------------------
	function initSuggest( input ) {
		var box = document.getElementById( input.getAttribute( 'aria-describedby' ) || '' );
		if ( ! box ) {
			return;
		}
		var run = debounce( function () {
			var term = input.value.trim();
			if ( term.length < 4 ) {
				box.hidden = true;
				return;
			}
			query( input, term, 'deflection' ).then( function ( data ) {
				var results = ( data && data.results ) || [];
				box.innerHTML = '';
				if ( ! results.length ) {
					box.hidden = true;
					return;
				}
				box.appendChild( el( 'p', 'sc-kb-suggest__title', box.getAttribute( 'data-title' ) || '' ) );
				var ul = el( 'ul' );
				results.slice( 0, 4 ).forEach( function ( r ) {
					var li = el( 'li' );
					var a = el( 'a', '', r.title );
					a.href = r.url;
					a.target = '_blank';
					a.rel = 'noopener';
					li.appendChild( a );
					ul.appendChild( li );
				} );
				box.appendChild( ul );
				box.hidden = false;
			} ).catch( function () {} );
		}, 400 );
		input.addEventListener( 'input', run );
	}

	function init() {
		document.querySelectorAll( '[data-sc-kb-search]' ).forEach( initSearch );
		document.querySelectorAll( '[data-sc-kb-suggest]' ).forEach( initSuggest );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
