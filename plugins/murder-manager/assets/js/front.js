/* Murder Manager — front : vœux de personnages sans doublon. */
( function () {
	'use strict';
	document.querySelectorAll( '.mm-voeux' ).forEach( function ( box ) {
		const selects = Array.prototype.slice.call( box.querySelectorAll( 'select[data-voeu]' ) );
		const sync = function () {
			const used = selects.map( function ( s ) { return s.value; } ).filter( Boolean );
			selects.forEach( function ( s ) {
				Array.prototype.forEach.call( s.options, function ( o ) {
					o.disabled = !! o.value && o.value !== s.value && used.indexOf( o.value ) !== -1;
				} );
			} );
		};
		selects.forEach( function ( s ) { s.addEventListener( 'change', sync ); } );
		sync();
	} );
} )();
