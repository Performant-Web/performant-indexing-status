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

	const notice = box.querySelector( '.perfindex-notice' );
	const NOTICE_KEY = 'perfindexNotice';

	// Queue rows for IndexNow through POST /urls/ping, then reload so the cells show the new state.
	const send = async ( ids, data = { ids } ) => {
		error.textContent = '';
		if ( ! data.failed && ! ids.length ) {
			error.textContent = text.none;
			return;
		}
		try {
			const out = await apiFetch( {
				path: base + '/urls/ping',
				method: 'POST',
				data,
			} );
			window.sessionStorage.setItem(
				NOTICE_KEY,
				1 === out.queued
					? text.queued1
					: text.queued.replace( '%s', out.queued )
			);
			window.location.reload();
		} catch ( e ) {
			error.textContent = ( e && e.message ) || '';
		}
	};

	const message = window.sessionStorage.getItem( NOTICE_KEY );
	if ( message ) {
		window.sessionStorage.removeItem( NOTICE_KEY );
		notice.textContent = message;
		notice.hidden = false;
	}

	document
		.querySelectorAll( '.perfindex-actions, .perfindex-bulk' )
		.forEach( ( el ) => {
			el.hidden = false;
		} );
	document.querySelectorAll( '.perfindex-send' ).forEach( ( button ) => {
		button.addEventListener( 'click', () =>
			send( [ parseInt( button.dataset.id, 10 ) ] )
		);
	} );
	const pageField = document.querySelector(
		'form input[name="page"][value="performant-indexing-status"]'
	);
	if ( pageField && pageField.form ) {
		pageField.form.addEventListener( 'submit', ( event ) => {
			const data = new window.FormData( pageField.form );
			if (
				'perfindex_send' !== data.get( 'action' ) &&
				'perfindex_send' !== data.get( 'action2' )
			) {
				return;
			}
			event.preventDefault();
			send(
				data
					.getAll( 'perfindex_ids[]' )
					.map( ( id ) => parseInt( id, 10 ) )
			);
		} );
	}

	// The IndexNow tab: the switch, New key and Retry all failed.
	const post = async ( path, data ) => {
		error.textContent = '';
		try {
			await apiFetch( { path: base + path, method: 'POST', data } );
			window.location.reload();
		} catch ( e ) {
			error.textContent = ( e && e.message ) || '';
		}
	};
	const toggle = document.querySelector( '.perfindex-switch' );
	if ( toggle ) {
		toggle.disabled = false;
		toggle.addEventListener( 'change', () =>
			post( '/indexnow', { on: toggle.checked } )
		);
	}
	const newKey = document.querySelector( '.perfindex-new-key' );
	if ( newKey ) {
		newKey.disabled = false;
		newKey.addEventListener( 'click', () => {
			// WordPress's own pattern for a destructive admin action.
			// eslint-disable-next-line no-alert
			if ( window.confirm( newKey.dataset.confirm ) ) {
				post( '/indexnow', { new_key: true } );
			}
		} );
	}
	const retryAll = document.querySelector( '.perfindex-retry-all' );
	if ( retryAll ) {
		retryAll.disabled = false;
		retryAll.addEventListener( 'click', () =>
			send( [], { failed: true } )
		);
	}

	start.hidden = false;
	if ( '1' === box.dataset.running ) {
		begin();
	}
} )();
