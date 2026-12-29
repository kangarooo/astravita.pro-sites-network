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

// After saving, move to the result so screen readers read it out.
document.getElementById( 'avsn-msg' )?.focus();

document.querySelectorAll( '[data-avsn-copy]' ).forEach( ( button ) => {
	if ( ! navigator.clipboard ) {
		return;
	}
	button.hidden = false;
	button.addEventListener( 'click', async () => {
		await navigator.clipboard.writeText( button.dataset.avsnCopy );
		button.textContent = button.dataset.avsnDone;
	} );
} );

// One click, one change.
document.querySelectorAll( '.avsn form' ).forEach( ( form ) => form.addEventListener( 'submit', () => {
	const button = form.querySelector( '[type=submit]' );
	button.setAttribute( 'aria-busy', 'true' );
	setTimeout( () => { button.disabled = true; } );
} ) );
window.addEventListener( 'pageshow', () => document.querySelectorAll( '.avsn [type=submit]' ).forEach( ( b ) => { b.disabled = false; } ) );
