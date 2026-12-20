/* Constructeur de formulaire de casting (admin). L'état est un tableau de champs sérialisé dans un input caché. */
( function () {
	'use strict';
	const TYPES = ( window.mmFormBuilder && window.mmFormBuilder.types ) || {};

	document.querySelectorAll( '.mm-form-builder' ).forEach( function ( root ) {
		const input = root.parentNode.querySelector( '.mm-fb-input' );
		const list = root.querySelector( '.mm-fb-fields' );
		const addBar = root.querySelector( '.mm-fb-add' );
		let fields;
		try {
			fields = JSON.parse( root.dataset.schema || '[]' );
		} catch ( e ) {
			fields = [];
		}

		const el = function ( tag, attrs, children ) {
			const node = document.createElement( tag );
			Object.keys( attrs || {} ).forEach( function ( k ) {
				if ( k === 'text' ) {
					node.textContent = attrs[ k ];
				} else if ( k === 'className' ) {
					node.className = attrs[ k ];
				} else if ( k in node && typeof attrs[ k ] !== 'string' ) {
					node[ k ] = attrs[ k ];
				} else {
					node.setAttribute( k, attrs[ k ] );
				}
			} );
			( children || [] ).forEach( function ( c ) { node.appendChild( c ); } );
			return node;
		};

		// Passer en "formulaire spécifique" dès qu'on modifie quelque chose.
		const markCustom = function () {
			const custom = document.querySelector( 'input[name="mm_form_mode"][value="custom"]' );
			if ( custom ) {
				custom.checked = true;
			}
		};

		const save = function () {
			input.value = JSON.stringify( fields );
		};

		const move = function ( i, delta ) {
			const j = i + delta;
			if ( j < 0 || j >= fields.length ) {
				return;
			}
			const tmp = fields[ i ];
			fields[ i ] = fields[ j ];
			fields[ j ] = tmp;
			markCustom();
			render();
		};

		const render = function () {
			list.innerHTML = '';
			fields.forEach( function ( f, i ) {
				const update = function ( key, value ) {
					f[ key ] = value;
					markCustom();
					save();
				};
				const label = el( 'input', { type: 'text', value: f.label || '', placeholder: 'Question', 'aria-label': 'Libellé de la question' } );
				label.addEventListener( 'input', function () { update( 'label', label.value ); } );

				const type = el( 'select', { 'aria-label': 'Type de champ' } );
				Object.keys( TYPES ).forEach( function ( t ) {
					type.appendChild( el( 'option', { value: t, text: TYPES[ t ], selected: t === f.type } ) );
				} );
				type.addEventListener( 'change', function () { update( 'type', type.value ); render(); } );

				const req = el( 'input', { type: 'checkbox', checked: !! f.required } );
				req.addEventListener( 'change', function () { update( 'required', req.checked ); } );

				const up = el( 'button', { type: 'button', className: 'button button-small', text: '↑', title: 'Monter' } );
				up.addEventListener( 'click', function () { move( i, -1 ); } );
				const down = el( 'button', { type: 'button', className: 'button button-small', text: '↓', title: 'Descendre' } );
				down.addEventListener( 'click', function () { move( i, 1 ); } );
				const del = el( 'button', { type: 'button', className: 'button button-small button-link-delete', text: 'Supprimer' } );
				del.addEventListener( 'click', function () { fields.splice( i, 1 ); markCustom(); render(); } );

				const head = el( 'div', { className: 'mm-fb-field-head' }, [
					label, type,
					el( 'label', {}, [ req, document.createTextNode( ' obligatoire' ) ] ),
					el( 'span', { className: 'mm-fb-actions' }, [ up, down, del ] ),
				] );

				const help = el( 'input', { type: 'text', value: f.help || '', placeholder: 'Aide (optionnel)', className: 'widefat', style: 'margin-top:6px' } );
				help.addEventListener( 'input', function () { update( 'help', help.value ); } );

				const box = el( 'div', { className: 'mm-fb-field' }, [ head, help ] );

				if ( f.type === 'choice' || f.type === 'multi' ) {
					const opts = el( 'textarea', { rows: 3, placeholder: 'Une option par ligne' } );
					opts.value = ( f.options || [] ).join( '\n' );
					opts.addEventListener( 'input', function () {
						update( 'options', opts.value.split( '\n' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ) );
					} );
					box.appendChild( opts );
				}
				if ( f.type === 'voeux' ) {
					const nb = el( 'input', { type: 'number', min: 1, max: 10, value: f.nb_choix || 3, className: 'small-text' } );
					nb.addEventListener( 'input', function () { update( 'nb_choix', parseInt( nb.value, 10 ) || 3 ); } );
					box.appendChild( el( 'p', {}, [ document.createTextNode( 'Nombre de vœux classés : ' ), nb ] ) );
				}
				list.appendChild( box );
			} );
			save();
		};

		Object.keys( TYPES ).forEach( function ( t ) {
			const b = el( 'button', { type: 'button', className: 'button', text: '+ ' + TYPES[ t ] } );
			b.addEventListener( 'click', function () {
				const f = { id: '', type: t, label: '', help: '', required: false };
				if ( t === 'choice' || t === 'multi' ) {
					f.options = [ 'Option 1', 'Option 2' ];
				}
				if ( t === 'voeux' ) {
					f.label = 'Tes personnages préférés';
					f.nb_choix = 3;
				}
				fields.push( f );
				markCustom();
				render();
				const inputs = list.querySelectorAll( '.mm-fb-field-head input[type="text"]' );
				if ( inputs.length ) {
					inputs[ inputs.length - 1 ].focus();
				}
			} );
			addBar.appendChild( b );
		} );

		render();
	} );
} )();
