/**
 * Automation creation drawer on the automations list screen.
 */
( function () {
	'use strict';

	var dialog = document.getElementById( 'nowcrm-automation-drawer' );

	if ( ! dialog ) {
		return;
	}

	var config       = window.nowcrmAutomationListConfig || {};
	var nameField    = dialog.querySelector( '[data-nowcrm-automation-name]' );
	var trigger      = dialog.querySelector( '[data-nowcrm-automation-trigger]' );
	var help         = dialog.querySelector( '[data-nowcrm-trigger-help]' );
	var descriptions = config.descriptions || {};
	var pageSlug     = config.pageSlug || '';
	var listUrl      = dialog.getAttribute( 'data-nowcrm-list-url' ) || config.listUrl || '';
	var opener       = null;

	function syncHelp() {
		if ( ! help ) {
			return;
		}

		var key = trigger ? trigger.value : '';
		help.textContent = key && descriptions[ key ] ? descriptions[ key ] : ( help.getAttribute( 'data-empty' ) || '' );
	}

	function open( link ) {
		opener = link || document.activeElement;

		if ( typeof dialog.showModal === 'function' ) {
			if ( dialog.open ) {
				dialog.close();
			}

			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}

		if ( nameField && typeof nameField.focus === 'function' ) {
			nameField.focus();
		}
	}

	function close() {
		var direct = '1' === new URL( window.location.href ).searchParams.get( 'new' );

		if ( typeof dialog.close === 'function' && dialog.open ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}

		if ( direct && listUrl ) {
			window.location.assign( listUrl );

			return;
		}

		if ( opener && typeof opener.focus === 'function' ) {
			opener.focus();
		}
	}

	document.addEventListener( 'click', function ( event ) {
		if ( event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}

		var link = event.target && event.target.closest ? event.target.closest( 'a[href]' ) : null;

		if ( ! link || ( link.target && '_self' !== link.target ) ) {
			return;
		}

		var url;

		try {
			url = new URL( link.href, window.location.href );
		} catch ( error ) {
			return;
		}

		if ( pageSlug !== url.searchParams.get( 'page' ) || '1' !== url.searchParams.get( 'new' ) ) {
			return;
		}

		event.preventDefault();
		open( link );
	} );

	dialog.querySelectorAll( '[data-nowcrm-close-automation]' ).forEach( function ( control ) {
		control.addEventListener( 'click', function ( event ) {
			if ( 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}

			event.preventDefault();
			close();
		} );
	} );

	dialog.addEventListener( 'click', function ( event ) {
		if ( event.target === dialog ) {
			close();
		}
	} );

	dialog.addEventListener( 'cancel', function ( event ) {
		event.preventDefault();
		close();
	} );

	if ( trigger ) {
		trigger.addEventListener( 'change', syncHelp );
	}

	syncHelp();

	if ( dialog.hasAttribute( 'open' ) ) {
		if ( typeof dialog.showModal === 'function' ) {
			dialog.close();
			dialog.showModal();
		}

		if ( nameField && typeof nameField.focus === 'function' ) {
			nameField.focus();
		}
	}
}() );
