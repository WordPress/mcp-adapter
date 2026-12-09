( () => {
	'use strict';

	const status = document.querySelector( '[data-oauth-copy-status]' );

	document.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( '[data-oauth-copy-target]' );
		if ( ! button ) {
			return;
		}

		const field = document.getElementById( button.dataset.oauthCopyTarget );
		if ( ! field ) {
			return;
		}

		try {
			await navigator.clipboard.writeText( field.value );
		} catch ( error ) {
			field.select();
			document.execCommand( 'copy' );
			field.setSelectionRange( 0, 0 );
		}

		if ( status ) {
			status.textContent = button.dataset.oauthCopyMessage;
		}
	} );
} )();
