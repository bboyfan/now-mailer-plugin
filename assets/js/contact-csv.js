/**
 * Auto-submit the next CSV import batch form when rendered.
 */
( function () {
	'use strict';

	function submitBatch() {
		var form = document.getElementById( 'nowcrm-csv-batch' );

		if ( form ) {
			form.submit();
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', submitBatch );
	} else {
		submitBatch();
	}
}() );
