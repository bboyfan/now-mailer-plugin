/**
 * Dynamic field row cloning in the form editor.
 */
( function () {
	'use strict';

	var template = document.getElementById( 'nowcrm-form-field-template' );
	var body = document.getElementById( 'nowcrm-form-fields' );
	var button = document.getElementById( 'nowcrm-add-field' );

	if ( ! template || ! body || ! button || ! template.content ) {
		return;
	}

	var next = parseInt( body.getAttribute( 'data-next' ) || '0', 10 ) || 0;

	button.addEventListener( 'click', function () {
		var row = template.content.firstElementChild.cloneNode( true );

		row.querySelectorAll( '[name]' ).forEach( function ( node ) {
			node.name = node.name.replace( '__index__', String( next ) );
		} );
		row.querySelectorAll( '[id]' ).forEach( function ( node ) {
			node.id = node.id.replace( '__index__', String( next ) );
		} );
		row.querySelectorAll( 'label[for]' ).forEach( function ( node ) {
			node.htmlFor = node.htmlFor.replace( '__index__', String( next ) );
		} );

		body.appendChild( row );

		var order = row.querySelector( '.nowcrm-form-order' );

		if ( order ) {
			order.textContent = String( body.children.length );
		}

		next += 1;
		body.setAttribute( 'data-next', String( next ) );
	} );
}() );
