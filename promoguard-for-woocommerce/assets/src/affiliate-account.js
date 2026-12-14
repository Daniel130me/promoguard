/** Affiliate Area progressive enhancement. */
( function () {
	'use strict';
	const root = document.getElementById( 'promoguard-affiliate-area' );
	if ( ! root ) return;
	root.addEventListener( 'click', async ( event ) => {
		const button = event.target instanceof Element ? event.target.closest( '[data-promoguard-copy]' ) : null;
		if ( ! button ) return;
		const input = document.getElementById( button.dataset.promoguardCopy );
		const feedback = root.querySelector( '.promoguard-affiliate__feedback' );
		if ( ! input ) return;
		try {
			await navigator.clipboard.writeText( input.value );
			if ( feedback ) feedback.textContent = 'Referral link copied.';
		} catch ( error ) {
			input.select();
			document.execCommand( 'copy' );
			if ( feedback ) feedback.textContent = 'Referral link selected. Copy it if your browser blocked automatic copying.';
		}
	} );
}() );
