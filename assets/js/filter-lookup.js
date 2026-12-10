/**
 * Remote option picker for advanced filter selects.
 *
 * Markup contract:
 *   [data-nowcrm-lookup][data-field="provider.field"]
 *     select[data-nowcrm-lookup-select][multiple]
 *     input[data-nowcrm-lookup-search]
 *     [data-nowcrm-lookup-status]
 *
 * Selected options are never removed by a search. New hits are appended, so
 * the native multi-select remains the form control and keeps its submitted
 * values when the user searches again.
 */
( function () {
	'use strict';

	var config = window.nowcrmFilterLookupConfig || {};
	var strings = config.strings || {};

	if ( ! config.restUrl ) {
		return;
	}

	function label( key, fallback ) {
		return strings[ key ] || fallback;
	}

	function selectedValues( select ) {
		return Array.prototype.slice.call( select.options )
			.filter( function ( option ) { return option.selected; } )
			.map( function ( option ) { return option.value; } );
	}

	function appendRows( select, rows ) {
		rows.forEach( function ( row ) {
			if ( ! row || row.value === undefined || row.value === null ) {
				return;
			}

			var value = String( row.value );
			var text = String( row.label === undefined || row.label === null ? value : row.label );
			var existing = null;

			Array.prototype.some.call( select.options, function ( option ) {
				if ( option.value === value ) {
					existing = option;
					return true;
				}

				return false;
			} );

			if ( existing ) {
				if ( existing.textContent !== text ) {
					existing.textContent = text;
				}

				return;
			}

			select.appendChild( new Option( text, value, false, false ) );
		} );
	}

	function enhance( root ) {
		if ( ! root || root.getAttribute( 'data-nowcrm-lookup-ready' ) === '1' ) {
			return;
		}

		var select = root.querySelector( '[data-nowcrm-lookup-select]' );
		var search = root.querySelector( '[data-nowcrm-lookup-search]' );
		var status = root.querySelector( '[data-nowcrm-lookup-status]' );
		var field = root.getAttribute( 'data-field' ) || '';

		if ( ! select || ! search || ! field ) {
			return;
		}

		root.setAttribute( 'data-nowcrm-lookup-ready', '1' );

		var timer = null;
		var sequence = 0;

		function setStatus( message ) {
			if ( status ) {
				status.textContent = message;
			}
		}

		function load( term ) {
			var run = ++sequence;
			var keep = selectedValues( select );
			var url = config.restUrl
				+ '?field=' + encodeURIComponent( field )
				+ '&search=' + encodeURIComponent( term || '' )
				+ '&selected=' + encodeURIComponent( keep.join( ',' ) );

			setStatus( label( 'searching', 'Searching…' ) );

			window.fetch( url, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce || '' }
			} ).then( function ( response ) {
				return response.json().then( function ( body ) {
					return { ok: response.ok, body: body };
				} );
			} ).then( function ( result ) {
				if ( run !== sequence ) {
					return;
				}

				if ( ! result.ok || ! result.body || ! Array.isArray( result.body.options ) ) {
					throw new Error( 'invalid response' );
				}

				appendRows( select, result.body.options );
				setStatus( result.body.options.length ? '' : label( 'empty', 'No results.' ) );
			} ).catch( function () {
				if ( run === sequence ) {
					setStatus( label( 'failed', 'Could not load options.' ) );
				}
			} );
		}

		search.addEventListener( 'input', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				load( search.value );
			}, 250 );
		} );

		search.addEventListener( 'focus', function () {
			if ( select.options.length === 0 ) {
				load( '' );
			}
		} );

		// Resolve labels for values restored from a saved filter, and offer a
		// small initial set instead of an empty control.
		load( '' );
	}

	function enhanceAll( root ) {
		if ( ! root || ! root.querySelectorAll ) {
			return;
		}

		root.querySelectorAll( '[data-nowcrm-lookup]' ).forEach( enhance );

		if ( root.matches && root.matches( '[data-nowcrm-lookup]' ) ) {
			enhance( root );
		}
	}

	window.nowcrmFilterLookup = {
		enhance: enhance,
		enhanceAll: enhanceAll
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			enhanceAll( document );
		} );
	} else {
		enhanceAll( document );
	}
}() );
