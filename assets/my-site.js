// Shows the extra fields only for the chosen option. Without JS all fields stay visible.
document.querySelectorAll( '.avsn form' ).forEach( ( form ) => {
	const update = () => form.querySelectorAll( '.avsn-choice' ).forEach( ( box ) => {
		const more = box.querySelector( '.avsn-more' );
		if ( more ) {
			more.hidden = ! box.querySelector( 'input[type=radio]' ).checked;
		}
	} );
	form.addEventListener( 'change', update );
	update();
} );
