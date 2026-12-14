/* Commission Radar admin: small conveniences only. Every screen works without this file. */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-alcheck-fill]' );
		if ( ! button ) {
			return;
		}
		var input = document.getElementById( button.getAttribute( 'data-alcheck-fill' ) );
		if ( input ) {
			input.value = button.getAttribute( 'data-alcheck-value' ) || '';
			input.focus();
		}
		event.preventDefault();
	} );

	// Keep one Fix panel open at a time and put the cursor in its address field.
	document.addEventListener(
		'toggle',
		function ( event ) {
			var details = event.target;
			if ( ! details.classList || ! details.classList.contains( 'alcheck-fix' ) || ! details.open ) {
				return;
			}
			document.querySelectorAll( '.alcheck-fix[open]' ).forEach( function ( other ) {
				if ( other !== details ) {
					other.open = false;
				}
			} );
			var field = details.querySelector( 'input[type="url"]' );
			if ( field ) {
				field.focus();
			}
		},
		true
	);
} )();
