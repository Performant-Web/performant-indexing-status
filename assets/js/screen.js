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
	const googleStart = box.querySelector( '.perfindex-check-google' );
	const bar = box.querySelector( '.perfindex-progress' );
	const label = box.querySelector( '.perfindex-progress-text' );
	const error = box.querySelector( '.perfindex-error' );
	let timer = null;
	let started = false;

	const show = ( status ) => {
		const running = !! status.running;
		start.hidden = running;
		if ( googleStart ) {
			googleStart.hidden = running;
		}
		cancel.hidden = ! running;
		bar.hidden = ! running;
		if ( ! running ) {
			label.textContent = '';
			return;
		}
		if ( 'local' !== status.phase && 'google' !== status.phase ) {
			bar.removeAttribute( 'value' );
			label.textContent = text.listing;
			return;
		}
		const { done, total } = status.progress;
		bar.max = total || 1;
		bar.value = done;
		const template =
			'google' === status.phase ? text.googleChecked : text.checked;
		label.textContent = template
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

	// Start a Google run (all ranked rows, or one row) and follow it like Check now.
	const startGoogle = async ( path, data ) => {
		error.textContent = '';
		try {
			await apiFetch( { path: base + path, method: 'POST', data } );
			begin();
		} catch ( e ) {
			error.textContent = ( e && e.message ) || '';
		}
	};
	if ( googleStart ) {
		googleStart.addEventListener( 'click', () =>
			startGoogle( '/check/google' )
		);
	}
	document.querySelectorAll( '.perfindex-inspect' ).forEach( ( button ) => {
		button.addEventListener( 'click', () =>
			startGoogle( '/urls/inspect', {
				id: parseInt( button.dataset.id, 10 ),
			} )
		);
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

	// The Google tab: save the key, Retry, pick a property, Disconnect. The key is only ever sent, never shown.
	const googleTab = () => {
		const root = document.querySelector( '.perfindex-google' );
		if ( ! root ) {
			return;
		}
		const fail = ( e ) => {
			const out = root.querySelector( '.perfindex-google-error' );
			out.textContent = ( e && e.message ) || '';
			out.hidden = ! out.textContent;
		};
		const call = async ( path, method, data ) => {
			root.querySelector( '.perfindex-google-error' ).hidden = true;
			try {
				return await apiFetch( { path: base + path, method, data } );
			} catch ( e ) {
				fail( e );
				return null;
			}
		};
		root.querySelectorAll( 'button, textarea, input' ).forEach( ( el ) => {
			el.disabled = false;
		} );
		const showChoices = ( out ) => {
			// The first save renders no pick box (GoogleTab draws one only once a key is stored): make it here.
			let pick = root.querySelector( '.perfindex-google-pick' );
			if ( ! pick ) {
				pick = document.createElement( 'div' );
				pick.className = 'perfindex-google-pick';
				root.appendChild( pick );
			}
			const form = document.createElement( 'div' );
			const legend = document.createElement( 'p' );
			legend.textContent = text.pick;
			form.appendChild( legend );
			out.choices.forEach( ( site, i ) => {
				const row = document.createElement( 'label' );
				const radio = document.createElement( 'input' );
				radio.type = 'radio';
				radio.name = 'perfindex-property';
				radio.value = site;
				radio.checked = 0 === i;
				row.append( radio, ' ' + site );
				form.append( row, document.createElement( 'br' ) );
			} );
			const use = document.createElement( 'button' );
			use.type = 'button';
			use.className = 'button button-primary';
			use.textContent = text.usePick;
			use.addEventListener( 'click', async () => {
				const chosen = form.querySelector( 'input:checked' );
				if (
					chosen &&
					( await call( '/google/property', 'POST', {
						siteUrl: chosen.value,
					} ) )
				) {
					window.location.reload();
				}
			} );
			form.appendChild( use );
			pick.prepend( form );
		};
		const afterKey = ( out ) => {
			if ( ! out ) {
				return;
			}
			if ( out.choices && out.choices.length ) {
				if (
					! root.querySelector( 'input[name="perfindex-property"]' )
				) {
					showChoices( out );
				}
				return;
			}
			if ( 'connected' !== out.state && out.message ) {
				window.sessionStorage.setItem(
					'perfindexGoogleMessage',
					out.message
				);
			}
			window.location.reload();
		};
		const saved = window.sessionStorage.getItem( 'perfindexGoogleMessage' );
		const messageBox = root.querySelector( '.perfindex-google-message' );
		if ( saved && messageBox ) {
			messageBox.textContent = saved;
		}
		window.sessionStorage.removeItem( 'perfindexGoogleMessage' );

		const keyBox = root.querySelector( '.perfindex-google-text' );
		const file = root.querySelector( '.perfindex-google-file' );
		const save = root.querySelector( '.perfindex-google-save' );
		if ( file ) {
			file.addEventListener( 'change', () => {
				if ( file.files[ 0 ] ) {
					const reader = new window.FileReader();
					reader.onload = () => {
						keyBox.value = String( reader.result );
					};
					reader.readAsText( file.files[ 0 ] );
				}
			} );
		}
		if ( save ) {
			save.addEventListener( 'click', async () => {
				if ( keyBox.value.length > parseInt( save.dataset.max, 10 ) ) {
					fail( { message: text.tooBig } );
					return;
				}
				save.disabled = true;
				afterKey(
					await call( '/google/key', 'POST', { key: keyBox.value } )
				);
				save.disabled = false;
			} );
		}
		const retry = root.querySelector( '.perfindex-google-retry' );
		if ( retry ) {
			retry.addEventListener( 'click', async () =>
				afterKey( await call( '/google/properties', 'GET' ) )
			);
		}
		const disconnect = root.querySelector( '.perfindex-google-disconnect' );
		if ( disconnect ) {
			disconnect.addEventListener( 'click', async () => {
				// WordPress's own pattern for a destructive admin action.
				// eslint-disable-next-line no-alert
				if ( window.confirm( disconnect.dataset.confirm ) ) {
					if ( await call( '/google/key', 'DELETE' ) ) {
						window.location.reload();
					}
				}
			} );
		}
	};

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

	googleTab();

	start.hidden = false;
	if ( googleStart ) {
		googleStart.hidden = false;
	}
	if ( '1' === box.dataset.running ) {
		begin();
	}
} )();

/* The foot of every tab: the Keep data box and Copy diagnostics (SPEC F8). */
( () => {
	const foot = document.querySelector( '.perfindex-foot' );
	if ( ! foot || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	const text = window.perfindexScreen;
	const box = foot.querySelector( '.perfindex-keep-data' );
	const saved = foot.querySelector( '.perfindex-keep-saved' );
	const error = foot.querySelector( '.perfindex-error' );
	box.disabled = false;
	box.addEventListener( 'change', () => {
		const wanted = box.checked;
		saved.textContent = '';
		error.textContent = '';
		window.wp
			.apiFetch( {
				path: '/performant-indexing/v1/settings',
				method: 'POST',
				data: { keep_data: wanted },
			} )
			.then( () => {
				saved.textContent = text.saved;
			} )
			.catch( ( e ) => {
				box.checked = ! wanted;
				error.textContent = ( e && e.message ) || '';
			} );
	} );

	const skipArea = foot.querySelector( '#perfindex-skip-text' );
	const skipSave = foot.querySelector( '.perfindex-skip-save' );
	const skipResult = foot.querySelector( '.perfindex-skip-result' );
	skipArea.readOnly = false;
	skipSave.disabled = false;
	skipSave.addEventListener( 'click', () => {
		skipResult.textContent = '';
		window.wp
			.apiFetch( {
				path: '/performant-indexing/v1/settings',
				method: 'POST',
				data: { skip_patterns: skipArea.value },
			} )
			.then( ( answer ) => {
				skipResult.textContent =
					( answer && answer.message ) || text.saved;
			} )
			.catch( ( e ) => {
				skipResult.textContent = ( e && e.message ) || '';
			} );
	} );

	const copy = foot.querySelector( '.perfindex-copy' );
	const area = foot.querySelector( '.perfindex-diagnostics textarea' );
	const copied = foot.querySelector( '.perfindex-copied' );
	// Built on first open, so the screen itself stays within its query budget.
	const diagnostics = foot.querySelector( '.perfindex-diagnostics' );
	diagnostics.addEventListener( 'toggle', ( event ) => {
		if ( ! event.target.open || area.value ) {
			return;
		}
		window.wp
			.apiFetch( { path: '/performant-indexing/v1/diagnostics' } )
			.then( ( answer ) => {
				area.value = answer.text;
			} )
			.catch( ( e ) => {
				error.textContent = ( e && e.message ) || '';
			} );
	} );
	if ( copy && area && navigator.clipboard ) {
		copy.hidden = false;
		copy.addEventListener( 'click', () => {
			navigator.clipboard.writeText( area.value ).then( () => {
				copied.textContent = text.copied;
			} );
		} );
	}
} )();
