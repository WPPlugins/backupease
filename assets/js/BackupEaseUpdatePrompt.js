/**
 * BackupEase: restore point before updates.
 *
 * Loaded only on Dashboard > Updates, Plugins, Themes and the plugin/theme upload
 * replace screen. It stops the click or form submit that starts an update, offers a
 * restore point, runs it through the normal backup actions, and then replays the
 * original click or submit. Skipping is a client side choice; the server has nothing
 * to bypass.
 *
 * Names of plugins and themes come from the page and are only ever written with
 * textContent.
 */
( function() {
	'use strict';

	const config = window.BackupEaseUpdatePromptObj;

	if ( ! config ) {
		return;
	}

	const i18n = config.i18n;

	// Clicked elements and forms that may go through once, because the visitor already answered.
	const passes = new WeakSet();

	let modal = null;
	let previousFocus = null;
	let pollTimer = null;
	let finished = false;
	let stepping = false;
	let runFullFailed = false;
	let lostCount = 0;
	let failedPolls = 0;
	let lastSignature = '';
	let stalledPolls = 0;
	let current = null;
	let logLine = null;
	let logShape = '';

	/**
	 * Send one POST to admin-ajax.php and return the decoded JSON.
	 *
	 * @param {string} action Ajax action.
	 * @param {string} nonce  Nonce for the action.
	 * @param {Object} extra  Extra fields. Arrays are sent as name[].
	 * @return {Promise<Object>}
	 */
	function post( action, nonce, extra ) {
		const body = new URLSearchParams();

		body.append( 'action', action );
		body.append( 'security', nonce );

		Object.keys( extra || {} ).forEach( function( key ) {
			const value = extra[ key ];

			if ( Array.isArray( value ) ) {
				value.forEach( function( item ) {
					body.append( key + '[]', item );
				} );
			} else {
				body.append( key, value );
			}
		} );

		return fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function( response ) {
			return response.json();
		} );
	}

	function isSnoozed() {
		return Number( config.snoozeUntil ) > Math.floor( Date.now() / 1000 );
	}

	function textOf( element ) {
		return element ? element.textContent.replace( /\s+/g, ' ' ).trim() : '';
	}

	/**
	 * Names of the plugins or themes ticked in an update table.
	 *
	 * @param {HTMLFormElement} form Form holding the checkboxes.
	 * @return {string[]}
	 */
	function checkedNames( form ) {
		const names = [];

		form.querySelectorAll( 'input[name="checked[]"]:checked' ).forEach( function( box ) {
			const row = box.closest( 'tr' );
			const name = row ? textOf( row.querySelector( '.plugin-title strong' ) ) : '';

			if ( '' !== name ) {
				names.push( name );
			}
		} );

		return names;
	}

	function pluginRow( element ) {
		let row = element.closest( 'tr' );

		if ( row && row.classList.contains( 'plugin-update-tr' ) && row.previousElementSibling ) {
			row = row.previousElementSibling;
		}

		return row;
	}

	function pluginRowName( element ) {
		const row = pluginRow( element );

		return row ? textOf( row.querySelector( '.plugin-title strong' ) ) : '';
	}

	/**
	 * Machine names of the ticked plugins or themes, for choosing what to save.
	 * The server checks each one against what is installed.
	 *
	 * @param {HTMLFormElement} form Form holding the checkboxes.
	 * @param {string}          kind 'plugin' or 'theme'.
	 * @return {string[]}
	 */
	function checkedTargets( form, kind ) {
		const targets = [];

		form.querySelectorAll( 'input[name="checked[]"]:checked' ).forEach( function( box ) {
			if ( box.value ) {
				targets.push( kind + ':' + box.value );
			}
		} );

		return targets;
	}

	/**
	 * What a click on an update control updates, by machine name.
	 *
	 * @param {Element} element The control that was clicked.
	 * @return {string[]} Empty when it cannot be told, so the server saves more.
	 */
	function targetsForClick( element ) {
		const href = element.getAttribute( 'href' ) || '';

		if ( /overwrite=(update|downgrade)-(plugin|theme)/.test( href ) ) {
			return [];
		}

		if ( /action=upgrade-(plugin|theme)/.test( href ) ) {
			try {
				const query = new URL( href, window.location.href ).searchParams;
				const kind = /action=upgrade-theme/.test( href ) ? 'theme' : 'plugin';
				const value = query.get( kind );

				return value ? [ kind + ':' + value ] : [];
			} catch ( error ) {
				return [];
			}
		}

		if ( element.closest( '.theme, .theme-overlay' ) ) {
			const holder = element.closest( '[data-slug]' );
			const slug = holder ? holder.getAttribute( 'data-slug' ) : '';

			return slug ? [ 'theme:' + slug ] : [];
		}

		const row = pluginRow( element );
		const file = row ? row.getAttribute( 'data-plugin' ) : '';

		return file ? [ 'plugin:' + file ] : [];
	}

	/**
	 * What a form submit updates, by machine name.
	 *
	 * @param {HTMLFormElement} form  The form being submitted.
	 * @param {number}          count How many names the page showed, to catch a tick we cannot name.
	 * @return {string[]} Empty when it cannot be told, so the server saves more.
	 */
	function targetsForForm( form, count ) {
		const action = form.getAttribute( 'action' ) || '';
		let targets = [];

		if ( /action=do-core-(upgrade|reinstall)/.test( action ) ) {
			return [ 'core' ];
		}

		if ( /action=do-theme-upgrade/.test( action ) ) {
			targets = checkedTargets( form, 'theme' );
		} else {
			targets = checkedTargets( form, 'plugin' );
		}

		return targets.length === count ? targets : [];
	}

	function themeName( element ) {
		const theme = element.closest( '.theme' );

		if ( theme && theme.getAttribute( 'aria-label' ) ) {
			return theme.getAttribute( 'aria-label' ).trim();
		}

		const heading = ( theme || element.closest( '.theme-overlay' ) || document ).querySelector( '.theme-name' );

		return textOf( heading ).replace( /^[^:]*:\s*/, '' );
	}

	/**
	 * Work out what a click on an update control is about to update.
	 *
	 * @param {Element} element The control that was clicked.
	 * @return {string[]}
	 */
	function namesForClick( element ) {
		const href = element.getAttribute( 'href' ) || '';
		let name = '';

		if ( /overwrite=(update|downgrade)-(plugin|theme)/.test( href ) ) {
			return [ i18n.uploadedItem ];
		}

		if ( element.closest( '.theme, .theme-overlay' ) ) {
			name = themeName( element );
		} else {
			name = pluginRowName( element );
		}

		return '' === name ? [] : [ name ];
	}

	/**
	 * The control to intercept for a click, or null when the click is not an update.
	 *
	 * @param {EventTarget} target Click target.
	 * @return {Element|null}
	 */
	function findClickTrigger( target ) {
		if ( ! ( target instanceof Element ) ) {
			return null;
		}

		const element = target.closest( '.update-link, .update-message button, .update-message a[href*="action=upgrade-"], a.update-from-upload-overwrite' );

		if ( ! element || element.matches( '.thickbox, .open-plugin-details-modal, .disabled, .updating-message, .updated-message' ) ) {
			return null;
		}

		if ( element.getAttribute( 'aria-disabled' ) === 'true' || element.disabled ) {
			return null;
		}

		return element;
	}

	/**
	 * The Apply button of the Plugins screen's bulk actions, when Update is chosen next to it.
	 *
	 * WordPress runs that update from a click on the button and never submits the form, so
	 * the submit listener below cannot see it.
	 *
	 * @param {EventTarget} target Click target.
	 * @return {HTMLElement|null}
	 */
	function findBulkButton( target ) {
		if ( ! ( target instanceof Element ) ) {
			return null;
		}

		const button = target.closest( '#bulk-action-form [type="submit"]' );

		if ( ! button || button.disabled || 'clear-recent-list' === button.getAttribute( 'name' ) ) {
			return null;
		}

		const select = button.parentElement ? button.parentElement.querySelector( 'select' ) : null;

		return select && 'update-selected' === select.value ? button : null;
	}

	function onBulkClick( event, button ) {
		if ( passes.has( button ) ) {
			passes.delete( button );
			return;
		}

		const form = button.form;
		const items = form ? checkedNames( form ) : [];

		// Nothing ticked: WordPress answers with its own message, no backup needed.
		if ( ! form || 0 === items.length || isSnoozed() ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		const targets = checkedTargets( form, 'plugin' );

		open( {
			items: items,
			targets: targets.length === items.length ? targets : [],
			proceed: function() {
				passes.add( button );
				button.click();
			}
		} );
	}

	function onClick( event ) {
		const bulk = findBulkButton( event.target );

		if ( bulk ) {
			onBulkClick( event, bulk );
			return;
		}

		const element = findClickTrigger( event.target );

		if ( ! element ) {
			return;
		}

		if ( passes.has( element ) ) {
			passes.delete( element );
			return;
		}

		if ( isSnoozed() ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		open( {
			items: namesForClick( element ),
			targets: targetsForClick( element ),
			proceed: function() {
				passes.add( element );
				element.click();
			}
		} );
	}

	/**
	 * Which update, if any, a form submit starts.
	 *
	 * @param {HTMLFormElement}   form      The form being submitted.
	 * @param {HTMLElement|null}  submitter The button that submitted it.
	 * @return {string[]|null} Names being updated, or null when this form is not an update.
	 */
	function namesForForm( form, submitter ) {
		const action = form.getAttribute( 'action' ) || '';

		if ( /action=do-(plugin|theme)-upgrade/.test( action ) ) {
			const names = checkedNames( form );

			// Nothing ticked: WordPress answers with its own message, no backup needed.
			return 0 === names.length ? null : names;
		}

		if ( /action=do-core-(upgrade|reinstall)/.test( action ) ) {
			return [ i18n.wordpress ];
		}

		if ( 'bulk-action-form' === form.id ) {
			const field = submitter && 'doaction2' === submitter.id ? 'action2' : 'action';
			const chosen = form.elements[ field ];

			if ( chosen && 'update-selected' === chosen.value ) {
				const names = checkedNames( form );

				return 0 === names.length ? null : names;
			}
		}

		return null;
	}

	function onSubmit( event ) {
		const form = event.target;

		if ( ! ( form instanceof HTMLFormElement ) ) {
			return;
		}

		if ( passes.has( form ) ) {
			passes.delete( form );
			return;
		}

		if ( isSnoozed() ) {
			return;
		}

		const submitter = event.submitter || null;
		const items = namesForForm( form, submitter );

		if ( null === items ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		open( {
			items: items,
			targets: targetsForForm( form, items.length ),
			proceed: function() {
				passes.add( form );

				if ( typeof form.requestSubmit === 'function' ) {
					form.requestSubmit( submitter || undefined );
				} else {
					form.submit();
				}
			}
		} );
	}

	/**
	 * Small element builder. Text always goes in through textContent.
	 */
	function el( tag, className, text ) {
		const node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( undefined !== text ) {
			node.textContent = text;
		}

		return node;
	}

	function button( label, primary, onActivate ) {
		const node = el( 'button', primary ? 'button button-primary' : 'button', label );

		node.type = 'button';
		node.addEventListener( 'click', onActivate );

		return node;
	}

	/**
	 * The dialog heading: the plugin logo beside the title.
	 */
	function header() {
		const row = el( 'div', 'backupease-up-header' );

		if ( config.logoUrl ) {
			const logo = el( 'img', 'backupease-up-logo' );

			logo.src = config.logoUrl;
			logo.alt = '';
			logo.width = 40;
			logo.height = 40;
			row.appendChild( logo );
		}

		row.appendChild( el( 'h2', 'backupease-up-title', i18n.title ) );

		return row;
	}

	/**
	 * Empty the dialog body and return it.
	 */
	function resetBody() {
		const body = modal.querySelector( '.backupease-up-body' );

		while ( body.firstChild ) {
			body.removeChild( body.firstChild );
		}

		return body;
	}

	function open( request ) {
		current = request;

		if ( modal ) {
			close();
		}

		previousFocus = document.activeElement;

		const overlay = el( 'div', 'backupease-up-overlay' );
		const dialog = el( 'div', 'backupease-up-dialog' );

		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );
		dialog.setAttribute( 'aria-label', i18n.dialogLabel );
		dialog.appendChild( el( 'div', 'backupease-up-body' ) );
		overlay.appendChild( dialog );
		document.body.appendChild( overlay );

		modal = overlay;

		document.addEventListener( 'keydown', onKeydown, true );

		showChoice();
	}

	function close() {
		stopPolling();

		if ( modal && modal.parentNode ) {
			modal.parentNode.removeChild( modal );
		}

		modal = null;
		document.removeEventListener( 'keydown', onKeydown, true );

		if ( previousFocus && typeof previousFocus.focus === 'function' ) {
			previousFocus.focus();
		}
	}

	function onKeydown( event ) {
		if ( 'Escape' === event.key && modal && ! modal.classList.contains( 'is-working' ) ) {
			event.preventDefault();
			close();
		}

		// Keep Tab inside the dialog.
		if ( 'Tab' === event.key && modal ) {
			const focusable = modal.querySelectorAll( 'button, a[href], input' );

			if ( 0 === focusable.length ) {
				return;
			}

			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];

			if ( event.shiftKey && document.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		}
	}

	/**
	 * Remember the "don't ask again" tick, then carry on with the update.
	 */
	function proceed( snooze ) {
		const go = function() {
			const request = current;

			close();

			if ( request ) {
				request.proceed();
			}
		};

		if ( ! snooze ) {
			go();
			return;
		}

		config.snoozeUntil = Math.floor( Date.now() / 1000 ) + 1800;

		post( 'backupease_snooze_update_prompt', config.security.snooze ).then( function( response ) {
			if ( response && response.success && response.data && response.data.until ) {
				config.snoozeUntil = Number( response.data.until );
			}
		} ).catch( function() {} ).then( go );
	}

	function showChoice() {
		modal.classList.remove( 'is-working' );

		const body = resetBody();
		const items = current.items.length > 0 ? current.items : [ i18n.anything ];
		const list = el( 'ul', 'backupease-up-list' );

		body.appendChild( header() );
		body.appendChild( el( 'p', '', i18n.intro ) );
		body.appendChild( el( 'p', 'backupease-up-label', i18n.updating ) );

		items.slice( 0, 8 ).forEach( function( name ) {
			list.appendChild( el( 'li', '', name ) );
		} );

		if ( items.length > 8 ) {
			list.appendChild( el( 'li', '', '+' + ( items.length - 8 ) ) );
		}

		body.appendChild( list );
		body.appendChild( el( 'p', 'backupease-up-note', '' !== config.lastBackup ? config.lastBackup : i18n.noBackups ) );

		// The size is worked out on the server, which can take a moment on a large site,
		// so the question is shown first and the line fills in when it arrives.
		const estimate = el( 'p', 'backupease-up-note' );

		body.appendChild( estimate );

		post( 'backupease_estimate_restore_point', config.security.estimate, { targets: current.targets } ).then( function( response ) {
			if ( estimate.isConnected && response && response.success && response.data && response.data.text ) {
				estimate.textContent = String( response.data.text );
			}
		} ).catch( function() {} );

		const snoozeLabel = el( 'label', 'backupease-up-snooze' );
		const snoozeBox = document.createElement( 'input' );

		snoozeBox.type = 'checkbox';
		snoozeLabel.appendChild( snoozeBox );
		snoozeLabel.appendChild( document.createTextNode( ' ' + i18n.snooze ) );
		body.appendChild( snoozeLabel );

		const hint = el( 'p', 'backupease-up-note' );
		const link = el( 'a', '', i18n.turnOff );

		link.href = config.settingsUrl;
		hint.appendChild( link );
		body.appendChild( hint );

		const actions = el( 'div', 'backupease-up-actions' );
		const primary = button( i18n.createAndGo, true, function() {
			startRestorePoint( snoozeBox.checked );
		} );

		actions.appendChild( primary );

		// A restore point made recently can stand in for a new one.
		if ( config.freshLabel ) {
			actions.appendChild( button( config.freshLabel, false, function() {
				proceed( snoozeBox.checked );
			} ) );
		}

		actions.appendChild( button( i18n.skip, false, function() {
			proceed( snoozeBox.checked );
		} ) );
		actions.appendChild( button( i18n.cancel, false, close ) );
		body.appendChild( actions );

		primary.focus();
	}

	function showProblem( message, retryable ) {
		modal.classList.remove( 'is-working' );
		stopPolling();

		const body = resetBody();

		body.appendChild( header() );

		const text = el( 'p', 'backupease-up-error', message );

		text.setAttribute( 'role', 'alert' );
		body.appendChild( text );

		const actions = el( 'div', 'backupease-up-actions' );
		const first = button( retryable ? i18n.tryAgain : i18n.skip, true, function() {
			if ( retryable ) {
				startRestorePoint( current.snooze );
			} else {
				proceed( current.snooze );
			}
		} );

		actions.appendChild( first );

		if ( retryable ) {
			actions.appendChild( button( i18n.skip, false, function() {
				proceed( current.snooze );
			} ) );
		}

		actions.appendChild( button( i18n.cancel, false, close ) );
		body.appendChild( actions );

		first.focus();
	}

	function showProgress() {
		modal.classList.add( 'is-working' );

		const body = resetBody();
		const track = el( 'div', 'backupease-up-track' );
		const bar = el( 'div', 'backupease-up-bar' );
		const phase = el( 'p', 'backupease-up-phase', i18n.working );

		body.appendChild( header() );
		body.appendChild( phase );
		track.appendChild( bar );
		body.appendChild( track );

		phase.id = 'backupease-up-phase';
		phase.setAttribute( 'aria-live', 'polite' );
		bar.id = 'backupease-up-bar';

		const log = el( 'div', 'backupease-up-log' );

		log.id = 'backupease-up-log';
		body.appendChild( log );

		logLine = null;
		logShape = '';
		addLogLine( i18n.working, '', 0 );

		const actions = el( 'div', 'backupease-up-actions' );
		const cancel = button( i18n.cancel, false, cancelRestorePoint );

		actions.appendChild( cancel );
		body.appendChild( actions );

		cancel.focus();
	}

	/**
	 * Add one line to the activity log under the progress bar.
	 *
	 * @param {string}  message Text of the line.
	 * @param {string}  kind    Optional modifier class: 'ok'.
	 * @param {number}  stamp   Unix time of the update, or 0 for now.
	 * @return {HTMLElement|null} The message element, so a counter line can be updated in place.
	 */
	function addLogLine( message, kind, stamp ) {
		const box = document.getElementById( 'backupease-up-log' );

		if ( ! box || ! message ) {
			return null;
		}

		const when = Number( stamp ) > 0 ? new Date( Number( stamp ) * 1000 ) : new Date();
		const line = el( 'div', kind ? 'backupease-up-log-line ' + kind : 'backupease-up-log-line' );
		const time = el( 'span', 'backupease-up-log-time', when.toLocaleTimeString( [], { hour12: false } ) );
		const text = el( 'span', 'backupease-up-log-msg', message );

		line.appendChild( time );
		line.appendChild( text );
		box.appendChild( line );
		box.scrollTop = box.scrollHeight;

		return text;
	}

	/**
	 * Log the backup's current phase. A phase that only differs by its numbers, such
	 * as "Archiving files: 120 / 900", updates its line in place so the log stays short.
	 *
	 * @param {Object} state Backup state from the server.
	 */
	function logPhase( state ) {
		if ( ! state || ! state.phase ) {
			return;
		}

		const text = String( state.phase );
		const shape = text.replace( /[\d.,]+/g, '#' );

		if ( logLine && shape === logShape ) {
			logLine.textContent = text;
			return;
		}

		logShape = shape;
		logLine = addLogLine( text, '', state.last_updated_at );
	}

	function updateProgress( state ) {
		const bar = document.getElementById( 'backupease-up-bar' );
		const phase = document.getElementById( 'backupease-up-phase' );

		if ( bar && state && state.progress ) {
			bar.style.width = Math.max( 0, Math.min( 100, Number( state.progress ) ) ) + '%';
		}

		if ( phase && state && state.phase ) {
			phase.textContent = String( state.phase );
		}

		logPhase( state );
	}

	function stopPolling() {
		if ( pollTimer ) {
			window.clearTimeout( pollTimer );
			pollTimer = null;
		}
	}

	function cancelRestorePoint() {
		finished = true;
		stopPolling();

		post( 'backupease_cancel_backup', config.security.cancelBackup ).catch( function() {} );
		close();
	}

	function startRestorePoint( snooze ) {
		current.snooze = snooze;
		finished = false;
		stepping = false;
		runFullFailed = false;
		lostCount = 0;
		failedPolls = 0;
		lastSignature = '';
		stalledPolls = 0;

		showProgress();

		post( 'backupease_start_restore_point', config.security.start, { items: current.items, targets: current.targets } ).then( function( response ) {
			if ( ! modal ) {
				return;
			}

			if ( ! response || ! response.success ) {
				const data = response && response.data ? response.data : {};
				const busy = 'backup_running' === data.code || 'restore_running' === data.code;

				showProblem( busy ? i18n.busy : ( data.message || i18n.failed ), true );
				return;
			}

			updateProgress( response.data.state );

			// Without WP-CLI the browser has to drive the backup, as it does on the
			// plugin's own page. With WP-CLI the backup runs by itself.
			if ( 'wpcli' !== response.data.method ) {
				runFullBackup();
			}

			schedulePoll();
		} ).catch( function() {
			if ( modal ) {
				showProblem( i18n.failed, true );
			}
		} );
	}

	function runFullBackup() {
		post( 'backupease_run_full_backup', config.security.runFullBackup ).then( function( response ) {
			if ( response && ! response.success && ! finished ) {
				runFullFailed = true;
			}
		} ).catch( function() {
			runFullFailed = true;
		} );
	}

	/**
	 * Fallback when the long request died (timeout, proxy limit) and the backup
	 * stopped moving: advance it a chunk at a time, like the plugin's own page does.
	 */
	function stepLoop() {
		post( 'backupease_process_step', config.security.processStep ).then( function( response ) {
			if ( finished || ! modal ) {
				return;
			}

			if ( ! response || ! response.success || ! response.data ) {
				return;
			}

			updateProgress( response.data );

			if ( 'complete' !== response.data.status && 'error' !== response.data.status ) {
				window.setTimeout( stepLoop, 300 );
			}
		} ).catch( function() {} );
	}

	function schedulePoll() {
		stopPolling();
		pollTimer = window.setTimeout( poll, 2000 );
	}

	function poll() {
		if ( finished || ! modal ) {
			return;
		}

		post( 'backupease_check_progress', config.security.checkProgress ).then( function( response ) {
			if ( finished || ! modal ) {
				return;
			}

			failedPolls = 0;

			if ( ! response || ! response.success ) {
				showProblem( ( response && response.data && response.data.message ) || i18n.failed, true );
				return;
			}

			const state = response.data;

			if ( ! state ) {
				lostCount++;

				if ( lostCount >= 3 ) {
					showProblem( i18n.lost, true );
					return;
				}

				schedulePoll();
				return;
			}

			lostCount = 0;
			updateProgress( state );

			if ( 'complete' === state.status ) {
				finishRestorePoint();
				return;
			}

			if ( 'error' === state.status ) {
				showProblem( state.error ? String( state.error ) : i18n.failed, true );
				return;
			}

			if ( runFullFailed && ! stepping ) {
				const signature = state.status + '|' + state.progress + '|' + ( state.last_updated_at || '' );

				stalledPolls = signature === lastSignature ? stalledPolls + 1 : 0;
				lastSignature = signature;

				if ( stalledPolls >= 3 ) {
					stepping = true;
					stepLoop();
				}
			}

			schedulePoll();
		} ).catch( function() {
			failedPolls++;

			if ( failedPolls >= 5 ) {
				showProblem( i18n.lost, true );
				return;
			}

			schedulePoll();
		} );
	}

	function finishRestorePoint() {
		finished = true;
		stopPolling();

		const phase = document.getElementById( 'backupease-up-phase' );
		const bar = document.getElementById( 'backupease-up-bar' );

		if ( phase ) {
			phase.textContent = i18n.done;
		}

		if ( bar ) {
			bar.style.width = '100%';
		}

		addLogLine( i18n.done, 'ok', 0 );

		// Update the "last backup" line shown if this page asks again later.
		config.lastBackup = '';
		config.freshLabel = '';

		window.setTimeout( function() {
			proceed( current.snooze );
		}, 700 );
	}

	document.addEventListener( 'click', onClick, true );
	document.addEventListener( 'submit', onSubmit, true );
}() );
