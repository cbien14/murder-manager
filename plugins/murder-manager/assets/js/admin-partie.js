/* Écran d'édition d'une partie : ajout / suppression de dates proposées. */
( function () {
	'use strict';
	const rows = document.getElementById( 'mm-dates-rows' );
	const tpl = document.getElementById( 'mm-date-template' );
	const add = document.getElementById( 'mm-add-date' );
	if ( ! rows || ! tpl || ! add ) {
		return;
	}
	let counter = rows.children.length + 1000;

	add.addEventListener( 'click', function () {
		const html = tpl.innerHTML.replace( /__i__/g, String( counter++ ) );
		const tbody = document.createElement( 'tbody' );
		tbody.innerHTML = html;
		const row = tbody.firstElementChild;
		rows.appendChild( row );
		const input = row.querySelector( 'input[type="datetime-local"]' );
		if ( input ) {
			input.focus();
		}
	} );

	rows.addEventListener( 'click', function ( e ) {
		const btn = e.target.closest( '.mm-remove-date' );
		if ( btn ) {
			btn.closest( 'tr' ).remove();
		}
	} );

	if ( rows.children.length === 0 ) {
		add.click();
	}

	// Pré-remplit le nombre de places avec le max du scénario choisi.
	const scenario = document.getElementById( 'mm_scenario_id' );
	const places = document.getElementById( 'mm_places_max' );
	if ( scenario && places ) {
		const sync = function () {
			const opt = scenario.options[ scenario.selectedIndex ];
			places.placeholder = opt && opt.dataset.max ? opt.dataset.max : '';
		};
		scenario.addEventListener( 'change', sync );
		sync();
	}
} )();
