/* Forms with data-confirm ask first: the same in every HONeill plugin that has no dialog of its own. "asked" tells the server that it needn't. */
document.addEventListener( 'submit', function ( e ) {
	var question = e.target.getAttribute && e.target.getAttribute( 'data-confirm' );
	if ( question && ! window.confirm( question ) ) {
		e.preventDefault();
	} else if ( question ) {
		e.target.insertAdjacentHTML( 'beforeend', '<input type="hidden" name="asked" value="1">' );
	}
} );
/* HONeill Visitor Country Detection: the settings screen. Add-on tabs on the same screen can use these too. */
( function () {
	// Forms with data-busy say what is happening and can only be sent once.
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		var message = form.getAttribute && form.getAttribute( 'data-busy' );
		if ( ! message || e.defaultPrevented ) {
			return;
		}
		if ( form.getAttribute( 'data-sent' ) ) {
			e.preventDefault();
			return;
		}
		form.setAttribute( 'data-sent', '1' );
		var status = document.getElementById( 'honeill-vcd-busy' );
		if ( status ) {
			status.textContent = message;
		}
		var button = form.querySelector( '[type=submit]' );
		if ( button ) {
			button.setAttribute( 'aria-disabled', 'true' );
			button.classList.add( 'disabled' );
		}
	} );

	// Coming back with the browser's Back button: the forms can be sent again.
	window.addEventListener( 'pageshow', function ( e ) {
		if ( ! e.persisted ) {
			return;
		}
		document.querySelectorAll( 'form[data-sent]' ).forEach( function ( form ) {
			form.removeAttribute( 'data-sent' );
			var button = form.querySelector( '[type=submit]' );
			if ( button ) {
				button.removeAttribute( 'aria-disabled' );
				button.classList.remove( 'disabled' );
			}
		} );
		var status = document.getElementById( 'honeill-vcd-busy' );
		if ( status ) {
			status.textContent = '';
		}
	} );

	// Buttons with data-copy copy the field with that id, and say so in the status next to them. Only HONeill Visitor
	// City Detection before 0.2.2 has one: the log brings its own script since then.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest && e.target.closest( '[data-copy]' );
		if ( ! button ) {
			return;
		}
		var field = document.getElementById( button.getAttribute( 'data-copy' ) );
		var status = button.parentNode.querySelector( '.honeill-vcd-copied' );
		var done = function () {
			if ( status ) {
				status.textContent = window.honeillVcd ? window.honeillVcd.copied : '';
			}
		};
		if ( navigator.clipboard ) {
			navigator.clipboard.writeText( field.value ).then( done );
		} else {
			field.select();
			document.execCommand( 'copy' );
			done();
		}
	} );
} )();
