/**
 * "Ofertas" section of the bridge page: the switch of each offer and the search boxes of its form.
 * The look and the calls are the ones of the 22MW Admin Kit (vfKit).
 */
( function () {
	'use strict';

	// Switch of the list.
	document.addEventListener( 'change', function ( event ) {
		var box = event.target;
		if ( ! box.matches( '[data-offer-switch]' ) ) {
			return;
		}
		box.disabled = true;
		window.vfKit.ajax( box.dataset.offerSwitch, { offer_id: box.dataset.offerId, active: box.checked ? '1' : '0' }, { nonce: box.dataset.nonce } ).then(
			function ( data ) {
				// Painted and escaped by the server.
				box.closest( 'tr' ).querySelector( '.vf-badge' ).outerHTML = data.status;
			},
			function () {
				box.checked = ! box.checked;
			}
		).then( function () {
			box.disabled = false;
		} );
	} );

	function setup( picker ) {
		var field  = picker.dataset.vfPicker;
		var group  = picker.parentNode;
		var input  = picker.querySelector( '.vf-picker__input' );
		var list   = picker.querySelector( '.vf-picker__list' );
		var chip   = group.querySelector( 'template[data-offer-chip]' ).content.querySelector( '[data-vf-chip]' );
		var least  = 'products' === field ? 2 : 0;
		var asked  = 0;
		var timer  = 0;

		function hidden( id ) {
			return group.querySelector( 'input[type="hidden"][value="' + id + '"]' );
		}

		function close() {
			clearTimeout( timer );
			asked++;
			list.hidden = true;
		}

		function choose( id, name ) {
			var copy  = chip.cloneNode( true );
			var value = document.createElement( 'input' );
			value.type  = 'hidden';
			value.name  = field + '[]';
			value.value = id;
			group.insertBefore( value, picker );
			copy.dataset.vfChip = id;
			copy.insertBefore( document.createTextNode( name ), copy.firstChild );
			input.parentNode.insertBefore( copy, input );
			input.value = '';
			close();
			input.focus();
		}

		// A line that only informs.
		function tell( text ) {
			list.appendChild( document.createElement( 'li' ) ).textContent = text;
		}

		function show( found, more ) {
			list.textContent = '';
			found = found.filter( function ( row ) {
				return ! hidden( row.id );
			} );
			found.forEach( function ( row ) {
				var item = document.createElement( 'li' );
				item.tabIndex    = -1;
				item.textContent = row.name;
				item.addEventListener( 'click', function () {
					choose( row.id, row.name );
				} );
				list.appendChild( item );
			} );
			if ( ! found.length ) {
				tell( picker.dataset.none );
			}
			if ( more ) {
				tell( picker.dataset.more );
			}
			list.hidden = false;
		}

		function search() {
			var term = input.value.trim();
			close();
			if ( term.length < least ) {
				return;
			}
			var turn = asked;
			timer = setTimeout( function () {
				window.vfKit.ajax( picker.dataset.action, { field: field, term: term }, { nonce: picker.dataset.nonce } ).then( function ( data ) {
					// Only the last search counts.
					if ( turn === asked ) {
						show( data.found, data.more );
					}
				}, function () {} );
			}, 300 );
		}

		input.addEventListener( 'input', search );
		// The first categories, without typing.
		input.addEventListener( 'click', function () {
			if ( list.hidden ) {
				search();
			}
		} );
		picker.addEventListener( 'focusout', function ( event ) {
			if ( ! picker.contains( event.relatedTarget ) ) {
				close();
			}
		} );
		picker.addEventListener( 'keydown', function ( event ) {
			var item = event.target.closest( '.vf-picker__list li' );
			if ( 'Enter' === event.key && ( item || event.target === input ) ) {
				// Choosing never sends the form.
				event.preventDefault();
				item = item || ( list.hidden ? null : list.querySelector( 'li[tabindex]' ) );
				if ( item ) {
					item.click();
				}
			} else if ( 'Escape' === event.key && ! list.hidden ) {
				input.focus();
				close();
			} else if ( 'ArrowDown' === event.key && list.hidden ) {
				search();
			} else if ( ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) && ! list.hidden ) {
				event.preventDefault();
				var next = 'ArrowDown' === event.key
					? ( item ? list.querySelector( 'li:focus + li[tabindex]' ) : list.querySelector( 'li[tabindex]' ) )
					: ( item ? item.previousElementSibling || input : null );
				if ( next ) {
					next.focus();
				}
			}
		} );
		picker.addEventListener( 'click', function ( event ) {
			var remove = event.target.closest( '[data-vf-chip-remove]' );
			if ( remove ) {
				var gone  = remove.closest( '[data-vf-chip]' );
				var value = hidden( gone.dataset.vfChip );
				if ( value ) {
					value.remove();
				}
				gone.remove();
				input.focus();
			}
		} );
	}

	document.querySelectorAll( '[data-vf-picker][data-action]' ).forEach( setup );
}() );
