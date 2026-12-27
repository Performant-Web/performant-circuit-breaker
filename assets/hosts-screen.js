/**
 * Tools → Circuit Breaker: Try now and Reset on each row, the Settings form and the early loader (SPEC F5, F2, F6, F7).
 * Plain script, no build step; it talks to the plugin's REST routes with wp.apiFetch.
 */
( function () {
	const config = window.perfbreakerScreen;
	const apiFetch = window.wp.apiFetch;

	function el( tag, className, text ) {
		const node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	}

	function statusLabel( row ) {
		if ( row.status === 'paused' ) {
			const time = new Date( row.next_trial_at * 1000 ).toLocaleTimeString( [], { hour: 'numeric', minute: '2-digit' } );
			return config.labels.paused.replace( '%s', time );
		}
		return config.labels[ row.status ] || config.labels.watching;
	}

	function showRowError( tr, message ) {
		const cell = tr.querySelector( '.column-actions' );
		const old = cell.querySelector( '.notice-error' );
		if ( old ) {
			old.remove();
		}
		const notice = el( 'div', 'notice notice-error inline' );
		notice.appendChild( el( 'p', '', message ) );
		cell.appendChild( notice );
	}

	/** Replaces the cells that a trial or a reset can change. The calling plugin stays as it is. */
	function updateRow( tr, row ) {
		const pausing = row.status === 'paused' || row.status === 'would_pause';
		const status = tr.querySelector( '.column-status' );
		const cause = status.querySelector( '.perfbreaker-cause' );
		status.querySelector( '.perfbreaker-status' ).textContent = statusLabel( row );
		const note = status.querySelector( '.perfbreaker-shortened' );
		if ( row.shortened && ! note ) {
			status.insertBefore( el( 'span', 'perfbreaker-shortened description', config.timeoutShortened ), cause );
		} else if ( ! row.shortened && note ) {
			note.remove();
		}
		if ( cause && ! pausing ) {
			cause.remove();
		}

		const error = tr.querySelector( '.column-last_error' );
		error.textContent = row.last_error || config.none;
		if ( row.last_error && row.last_error_at * 1000 > Date.now() - 60000 ) {
			error.appendChild( el( 'br' ) );
			error.appendChild( el( 'span', 'description', config.justNow ) );
		}

		const reset = tr.querySelector( '[data-action="reset"]' );
		if ( reset && ! pausing ) {
			reset.remove();
		}
		const old = tr.querySelector( '.column-actions .notice-error' );
		if ( old ) {
			old.remove();
		}
	}

	function act( button ) {
		const tr = button.closest( 'tr' );
		const label = button.textContent;
		button.disabled = true;
		if ( button.dataset.action === 'try' ) {
			button.textContent = config.trying;
		}
		apiFetch( {
			path: `${ config.path }/hosts/${ encodeURIComponent( tr.dataset.host ) }/${ button.dataset.action }`,
			method: 'POST',
		} )
			.then( ( response ) => updateRow( tr, response.row ) )
			.catch( ( error ) => showRowError( tr, error.message || String( error ) ) )
			.finally( () => {
				button.disabled = false;
				button.textContent = label;
			} );
	}

	function lines( value ) {
		return value.split( '\n' ).map( ( line ) => line.trim() ).filter( Boolean );
	}

	function showSettingsNotice( type, message ) {
		const holder = document.getElementById( 'perfbreaker-settings-notice' );
		holder.textContent = '';
		const notice = el( 'div', `notice notice-${ type } inline` );
		notice.appendChild( el( 'p', '', message ) );
		holder.appendChild( notice );
	}

	function save( form ) {
		const data = {
			mode: form.querySelector( 'input[name="mode"]:checked' )?.value || 'off',
			chosen: lines( form.elements.chosen.value ),
			never_block: lines( form.elements.never_block.value ),
			unprotected: Array.from( form.querySelectorAll( 'input[name="protected"]' ) )
				.filter( ( box ) => ! box.checked )
				.map( ( box ) => box.value ),
			keep_data: form.elements.keep_data.checked,
		};
		const submit = form.querySelector( '[type="submit"]' );
		submit.disabled = true;
		apiFetch( { path: `${ config.path }/settings`, method: 'POST', data } )
			.then( () => showSettingsNotice( 'success', config.saved ) )
			.catch( ( error ) => showSettingsNotice( 'error', error.message || String( error ) ) )
			.finally( () => {
				submit.disabled = false;
			} );
	}

	function showRulesNotice( type, message ) {
		const holder = document.getElementById( 'perfbreaker-rules-notice' );
		holder.textContent = '';
		const notice = el( 'div', `notice notice-${ type } inline` );
		notice.appendChild( el( 'p', '', message ) );
		holder.appendChild( notice );
	}

	/**
	 * Saves the plugins that have a rule. "No rule" is left out: the server replaces the whole list,
	 * so a missing plugin ends with no rule, and a long list of "No rule" rows cannot hit the 200 limit.
	 * On an error the form keeps the owner's choices.
	 */
	function saveRules( rulesForm, removed ) {
		const data = { plugin_rules: {} };
		Array.from( rulesForm.querySelectorAll( 'select' ) ).forEach( ( select ) => {
			if ( select.value !== 'none' ) {
				data.plugin_rules[ select.name ] = select.value;
			}
		} );
		const submit = rulesForm.querySelector( '[type="submit"]' );
		submit.disabled = true;
		apiFetch( { path: `${ config.path }/settings`, method: 'POST', data } )
			.then( () => {
				if ( removed ) {
					removed.remove();
				}
				showRulesNotice( 'success', config.rulesSaved );
			} )
			.catch( ( error ) => showRulesNotice( 'error', error.message || String( error ) ) )
			.finally( () => {
				submit.disabled = false;
			} );
	}

	/** Saves the F13 setting; a refused value shows the route's message and saves nothing. */
	function saveTimeout( timeoutForm ) {
		const data = {
			shorten_timeout: timeoutForm.elements.shorten_timeout.checked,
			shortened_timeout: Number( timeoutForm.elements.shortened_timeout.value ),
		};
		const submit = timeoutForm.querySelector( '[type="submit"]' );
		const holder = document.getElementById( 'perfbreaker-timeout-notice' );
		submit.disabled = true;
		const show = ( type, message ) => {
			holder.textContent = '';
			const notice = el( 'div', `notice notice-${ type } inline` );
			notice.appendChild( el( 'p', '', message ) );
			holder.appendChild( notice );
		};
		apiFetch( { path: `${ config.path }/settings`, method: 'POST', data } )
			.then( () => show( 'success', config.timeoutSaved ) )
			.catch( ( error ) => show( 'error', error.message || String( error ) ) )
			.finally( () => {
				submit.disabled = false;
			} );
	}

	function toggleChosen( form ) {
		const chosen = form.querySelector( '.perfbreaker-chosen' );
		chosen.hidden = form.querySelector( 'input[name="mode"]:checked' )?.value !== 'chosen';
	}

	/** Redraws the early loader's status part after Install or Remove. */
	function drawLoader( status ) {
		const strings = config.loader;
		const body = document.getElementById( 'perfbreaker-loader-body' );
		body.textContent = '';
		document.getElementById( 'perfbreaker-loader' ).dataset.status = status;
		let action = 'install';
		if ( status === 'installed' ) {
			const [ before, after ] = strings.installed.split( '%s' );
			const line = el( 'p', '', before );
			line.appendChild( el( 'code', '', strings.path ) );
			line.appendChild( document.createTextNode( after || '' ) );
			body.appendChild( line );
			action = 'remove';
		}
		const button = el( 'button', 'button perfbreaker-loader-action', strings[ action ] );
		button.type = 'button';
		button.dataset.action = action;
		const holder = el( 'p' );
		holder.appendChild( button );
		body.appendChild( holder );
	}

	function loaderAct( button ) {
		const notice = document.getElementById( 'perfbreaker-loader-notice' );
		notice.textContent = '';
		button.disabled = true;
		apiFetch( { path: `${ config.path }/loader/${ button.dataset.action }`, method: 'POST' } )
			.then( ( response ) => drawLoader( response.status ) )
			.catch( ( error ) => {
				button.disabled = false;
				const box = el( 'div', 'notice notice-error inline' );
				box.appendChild( el( 'p', '', error.message || String( error ) ) );
				notice.appendChild( box );
			} );
	}

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '.perfbreaker-action' );
		if ( button ) {
			event.preventDefault();
			act( button );
			return;
		}
		const loaderButton = event.target.closest( '.perfbreaker-loader-action' );
		if ( loaderButton ) {
			event.preventDefault();
			loaderAct( loaderButton );
		}
	} );

	const copy = document.getElementById( 'perfbreaker-copy' );
	if ( copy ) {
		copy.addEventListener( 'click', () => {
			const box = document.getElementById( 'perfbreaker-diagnostics' );
			const done = () => window.wp.a11y.speak( config.copied );
			const fallback = () => {
				box.focus();
				box.select();
				if ( document.execCommand( 'copy' ) ) {
					done();
				}
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( box.value ).then( done, fallback );
			} else {
				fallback();
			}
		} );
	}

	const form = document.getElementById( 'perfbreaker-settings' );
	if ( form ) {
		toggleChosen( form );
		form.addEventListener( 'change', () => toggleChosen( form ) );
		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			save( form );
		} );
	}

	const timeoutForm = document.getElementById( 'perfbreaker-timeout' );
	if ( timeoutForm ) {
		timeoutForm.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			saveTimeout( timeoutForm );
		} );
	}

	const rulesForm = document.getElementById( 'perfbreaker-plugin-rules' );
	if ( rulesForm ) {
		rulesForm.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			saveRules( rulesForm );
		} );
		rulesForm.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '.perfbreaker-remove-rule' );
			if ( button ) {
				const row = button.closest( 'tr' );
				row.querySelector( 'select' ).value = 'none';
				saveRules( rulesForm, row );
			}
		} );
	}
}() );
