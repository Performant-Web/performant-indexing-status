/* Check now, progress and Cancel for Tools → Indexing Status. Plain JS on wp-api-fetch (SPEC F8). */
( () => {
	const box = document.querySelector( '.perfindex-check' );
	if ( ! box || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	const apiFetch = window.wp.apiFetch;
	const text = window.perfindexScreen;
	const base = '/performant-indexing/v1';
	const start = box.querySelector( '.perfindex-check-now' );
	const cancel = box.querySelector( '.perfindex-cancel' );
	const bar = box.querySelector( '.perfindex-progress' );
	const label = box.querySelector( '.perfindex-progress-text' );
	const error = box.querySelector( '.perfindex-error' );
	let timer = null;
	let started = false;

	const show = ( status ) => {
		const running = !! status.running;
		start.hidden = running;
		cancel.hidden = ! running;
		bar.hidden = ! running;
		if ( ! running ) {
			label.textContent = '';
			return;
		}
		if ( 'local' !== status.phase ) {
			bar.removeAttribute( 'value' );
			label.textContent = text.listing;
			return;
		}
		const { done, total } = status.progress;
		bar.max = total || 1;
		bar.value = done;
		label.textContent = text.checked
			.replace( '%1$s', done )
			.replace( '%2$s', total );
	};

	const poll = async () => {
		try {
			const status = await apiFetch( { path: base + '/status' } );
			show( status );
			if ( status.running ) {
				timer = window.setTimeout( poll, 2000 );
			} else if ( started ) {
				window.location.reload();
			}
		} catch ( e ) {
			error.textContent = e.message || '';
		}
	};

	const begin = () => {
		started = true;
		window.clearTimeout( timer );
		poll();
	};

	start.addEventListener( 'click', async () => {
		error.textContent = '';
		start.disabled = true;
		try {
			await apiFetch( { path: base + '/check', method: 'POST' } );
			begin();
		} catch ( e ) {
			if ( e && e.data && 409 === e.data.status ) {
				error.textContent = text.busy;
				begin();
			} else {
				error.textContent = ( e && e.message ) || '';
			}
		}
		start.disabled = false;
	} );

	cancel.addEventListener( 'click', async () => {
		try {
			await apiFetch( { path: base + '/check/cancel', method: 'POST' } );
			window.location.reload();
		} catch ( e ) {
			error.textContent = ( e && e.message ) || '';
		}
	} );

	start.hidden = false;
	if ( '1' === box.dataset.running ) {
		begin();
	}
} )();
