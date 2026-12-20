/* Casting : signale un personnage attribué deux fois. */
( function () {
	'use strict';
	const selects = document.querySelectorAll( '.mm-cast-select' );
	const check = function () {
		const counts = {};
		selects.forEach( function ( s ) {
			if ( s.value !== '0' ) {
				counts[ s.value ] = ( counts[ s.value ] || 0 ) + 1;
			}
		} );
		selects.forEach( function ( s ) {
			s.classList.toggle( 'mm-dup', counts[ s.value ] > 1 );
		} );
	};
	selects.forEach( function ( s ) {
		s.addEventListener( 'change', check );
	} );
	check();
} )();
