/**
 * Advanced filter builder for contacts, sequences, and segments.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'nowcrm-adv-filters' );

	if ( ! root ) {
		return;
	}

	var config = window.nowcrmAdvancedFiltersConfig || {};
	var fieldOps = {};
	var allOps   = [];
	var schema   = {};

	try {
		fieldOps = JSON.parse( root.getAttribute( 'data-nowcrm-ops' ) || '{}' );
		allOps   = JSON.parse( root.getAttribute( 'data-nowcrm-ops-all' ) || '[]' );
		schema   = JSON.parse( root.getAttribute( 'data-nowcrm-schema' ) || '{}' );
	} catch ( e ) {
		fieldOps = {};
		allOps   = [];
		schema   = {};
	}

	var orLabel = config.orLabel || '';
	var valuePlaceholder = config.valuePlaceholder || '';
	var groupLabel = config.groupLabel || '';
	var maxConditions = parseInt( config.maxConditions, 10 ) || 10;
	var maxGroups = parseInt( config.maxGroups, 10 ) || 5;

	function reindex() {
		root.querySelectorAll( '[data-nowcrm-group]' ).forEach( function ( group, g ) {
			group.setAttribute( 'data-nowcrm-group', String( g ) );
			var legend = group.querySelector( 'legend' );

			if ( legend ) {
				legend.textContent = groupLabel.replace( '%d', String( g + 1 ) );
			}

			var addRow = group.querySelector( '.nowcrm-adv-add-row' );

			if ( addRow ) {
				addRow.setAttribute( 'data-group', String( g ) );
			}

			group.querySelectorAll( '[data-nowcrm-row]' ).forEach( function ( row, r ) {
				row.setAttribute( 'data-nowcrm-row', String( r ) );
				row.querySelectorAll( '[name]' ).forEach( function ( el ) {
					el.name = el.name.replace( /^nowcrm_adv\[\d+\]\[\d+\]/, 'nowcrm_adv[' + g + '][' + r + ']' );
				} );
				var remove = row.querySelector( 'button[name="nowcrm_adv_remove"]' );

				if ( remove ) {
					remove.value = g + ':' + r;
				}
			} );
		} );
	}

	function clear( node ) {
		node.querySelectorAll( 'input' ).forEach( function ( input ) {
			if ( 'button' !== input.type && 'submit' !== input.type ) {
				input.value = '';
				if ( 'checkbox' === input.type || 'radio' === input.type ) {
					input.checked = false;
				}
			}
		} );
		node.querySelectorAll( '[data-nowcrm-lookup]' ).forEach( function ( lookup ) {
			lookup.removeAttribute( 'data-nowcrm-lookup-ready' );
		} );
		node.querySelectorAll( 'select' ).forEach( function ( select ) {
			if ( select.multiple ) {
				Array.prototype.forEach.call( select.options, function ( option ) {
					option.selected = false;
				} );
			} else {
				select.selectedIndex = 0;
			}
		} );
	}

	function valueName( row, multiple ) {
		var property = row.querySelector( 'select[name$="[property]"]' );
		var base = property && property.name
			? property.name.replace( /\[property\]$/, '' )
			: 'nowcrm_adv[0][0]';

		return base + ( multiple ? '[value][]' : '[value]' );
	}

	function buildValue( row, key ) {
		var holder = row.querySelector( '.nowcrm-advanced-value' );

		if ( ! holder ) {
			return;
		}

		var definition = key && schema[ key ] ? schema[ key ] : null;
		var type = definition ? definition.type : 'text';
		var control;

		if ( definition && definition.lookup ) {
			var wrap = document.createElement( 'div' );
			wrap.className = 'nowcrm-lookup';
			wrap.setAttribute( 'data-nowcrm-lookup', '' );
			wrap.setAttribute( 'data-field', key );

			var lookupSelect = document.createElement( 'select' );
			lookupSelect.multiple = true;
			lookupSelect.size = 6;
			lookupSelect.name = valueName( row, true );
			lookupSelect.setAttribute( 'data-nowcrm-lookup-select', '' );

			var lookupSearch = document.createElement( 'input' );
			lookupSearch.type = 'search';
			lookupSearch.className = 'regular-text';
			lookupSearch.setAttribute( 'data-nowcrm-lookup-search', '' );
			lookupSearch.placeholder = config.lookupSearch || '';

			var lookupStatus = document.createElement( 'p' );
			lookupStatus.className = 'description';
			lookupStatus.setAttribute( 'data-nowcrm-lookup-status', '' );
			lookupStatus.setAttribute( 'role', 'status' );

			wrap.appendChild( lookupSelect );
			wrap.appendChild( lookupSearch );
			wrap.appendChild( lookupStatus );
			holder.innerHTML = '';
			holder.appendChild( wrap );

			if ( window.nowcrmFilterLookup ) {
				window.nowcrmFilterLookup.enhance( wrap );
			}

			row.setAttribute( 'data-nowcrm-value-key', key || '' );
			return;
		}

		if ( 'number' === type || 'custom_number' === type ) {
			control = document.createElement( 'input' );
			control.type = 'number';
			control.step = 'any';
			control.name = valueName( row, false );
		} else if ( 'date' === type || 'custom_date' === type ) {
			control = document.createElement( 'input' );
			control.type = 'text';
			control.name = valueName( row, false );
			control.placeholder = valuePlaceholder;
		} else if ( ! definition || 'text' === type || 'custom_text' === type ) {
			control = document.createElement( 'input' );
			control.type = 'text';
			control.name = valueName( row, false );
		} else {
			control = document.createElement( 'select' );
			control.multiple = true;
			control.size = 6;
			control.name = valueName( row, true );

			var options = definition.options || {};

			Object.keys( options ).forEach( function ( value ) {
				var option = document.createElement( 'option' );
				option.value = value;
				option.textContent = options[ value ];
				control.appendChild( option );
			} );
		}

		holder.innerHTML = '';
		holder.appendChild( control );
		row.setAttribute( 'data-nowcrm-value-key', key || '' );
	}

	function syncValue( row ) {
		var property = row.querySelector( 'select[name$="[property]"]' );
		var operator = row.querySelector( 'select[name$="[operator]"]' );
		var key = property ? property.value : '';

		if ( row.getAttribute( 'data-nowcrm-value-key' ) !== key ) {
			buildValue( row, key );
		}

		var valueless = operator && ( 'is_null' === operator.value || 'not_null' === operator.value );
		var multi = ! operator || '' === operator.value || [ 'in', 'not_in', 'in_all', 'not_in_all' ].indexOf( operator.value ) >= 0;

		row.querySelectorAll( '[name*="[value]"]' ).forEach( function ( control ) {
			control.disabled = !! valueless;

			if ( 'SELECT' === control.tagName ) {
				if ( multi && ! control.multiple ) {
					control.multiple = true;
					control.size = 6;
				} else if ( ! multi && control.multiple ) {
					control.multiple = false;
					control.size = 1;

					var first = null;

					Array.prototype.forEach.call( control.options, function ( option ) {
						if ( option.selected && null === first ) {
							first = option;
						}
					} );

					Array.prototype.forEach.call( control.options, function ( option ) {
						option.selected = option === first;
					} );
				}
			}
		} );
	}

	function syncRow( row ) {
		var property = row.querySelector( 'select[name$="[property]"]' );
		var operator = row.querySelector( 'select[name$="[operator]"]' );
		var allowed  = property && property.value ? fieldOps[ property.value ] : null;

		if ( operator && allowed ) {
			var current = operator.value;
			operator.innerHTML = '<option value=""></option>';

			allOps.forEach( function ( pair ) {
				if ( -1 === allowed.indexOf( pair[0] ) ) {
					return;
				}

				var option = document.createElement( 'option' );
				option.value = pair[0];
				option.textContent = pair[1];
				operator.appendChild( option );
			} );

			if ( allowed.indexOf( current ) !== -1 ) {
				operator.value = current;
			}
		} else if ( operator && ! allowed ) {
			operator.innerHTML = '<option value=""></option>';
		}

		syncValue( row );
	}

	root.addEventListener( 'change', function ( event ) {
		var row = event.target.closest( '[data-nowcrm-row]' );

		if ( row ) {
			syncRow( row );
		}
	} );

	root.addEventListener( 'click', function ( event ) {
		var addRow = event.target.closest( '.nowcrm-adv-add-row' );

		if ( addRow ) {
			var group = addRow.closest( '[data-nowcrm-group]' );
			var rows  = group.querySelectorAll( '[data-nowcrm-row]' );

			if ( rows.length >= maxConditions ) {
				return;
			}

			var clone = rows[ rows.length - 1 ].cloneNode( true );
			clear( clone );
			group.insertBefore( clone, addRow );
			reindex();
			syncRow( clone );

			return;
		}

		var addGroup = event.target.closest( '.nowcrm-adv-add-group' );

		if ( addGroup ) {
			var groups = root.querySelectorAll( '[data-nowcrm-group]' );

			if ( groups.length >= maxGroups ) {
				return;
			}

			var copy = groups[ groups.length - 1 ].cloneNode( true );
			clear( copy );

			var or = document.createElement( 'div' );
			or.className = 'nowcrm-advanced-or';
			or.setAttribute( 'aria-hidden', 'true' );
			or.textContent = orLabel;
			root.insertBefore( or, addGroup );
			root.insertBefore( copy, addGroup );
			reindex();

			copy.querySelectorAll( '[data-nowcrm-row]' ).forEach( syncRow );
		}
	} );

	root.querySelectorAll( '[data-nowcrm-row]' ).forEach( syncRow );
}() );
