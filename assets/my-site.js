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

// The address follows the title until somebody types their own, and we say whether it is free.
( () => {
	const name = document.querySelector( '[data-avsn-check]' );
	if ( ! name ) {
		return;
	}
	const title = document.getElementById( 'avsn-title' );
	const free = document.querySelector( '.avsn-free' );
	const form = name.form;
	const tidy = ( t ) => t.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-+/, '' ).slice( 0, 30 );
	let own = '' !== name.value;
	let wait;
	let asked = 0;
	const check = () => {
		clearTimeout( wait );
		free.textContent = '';
		if ( name.value.length < 3 ) {
			return;
		}
		wait = setTimeout( async () => {
			const mine = ++asked;
			const body = new URLSearchParams( { action: 'avsn_name', handle: name.value, _ajax_nonce: form.elements._wpnonce.value } );
			try {
				const answer = await ( await fetch( name.dataset.avsnCheck, { method: 'POST', body, credentials: 'same-origin' } ) ).json();
				if ( mine === asked ) {
					free.textContent = answer.bad || free.dataset.free;
					free.classList.toggle( 'is-bad', !! answer.bad );
				}
			} catch ( e ) {} // The server checks again on saving.
		}, 400 );
	};
	title.addEventListener( 'input', () => {
		if ( ! own ) {
			name.value = tidy( title.value ).replace( /-+$/, '' );
			check();
		}
	} );
	name.addEventListener( 'input', () => {
		own = '' !== name.value;
		const typed = tidy( name.value );
		if ( typed !== name.value ) {
			name.value = typed;
		}
		check();
	} );
	if ( name.value || title.value ) {
		name.value = name.value || tidy( title.value ).replace( /-+$/, '' );
		check();
	}
} )();
