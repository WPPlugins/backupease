/**
 * BackupEase emergency restore page.
 *
 * Asks before a restore or an undo starts, and moves the progress screen along by
 * posting one step after another. Without this script, the Continue button on the
 * progress screen does the same one click at a time.
 */
( function () {
	'use strict';

	const AT_REST = [ 'idle', 'complete', 'error' ];
	const RETRY_DELAY = 3000;
	const BUSY_DELAY = 2000;
	const MAX_FAILURES = 20;

	/**
	 * Ask before forms that change the site, with a question shown inside the form
	 * instead of the browser's confirm box. "Yes" posts the form.
	 *
	 * @return {void}
	 */
	function bindConfirms() {
		document.querySelectorAll( 'form[data-confirm]' ).forEach( function ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();

				if ( form.querySelector( '.be-confirm' ) ) {
					return;
				}

				const opener = document.activeElement;
				const box = document.createElement( 'div' );
				const text = document.createElement( 'p' );
				const yes = document.createElement( 'button' );
				const no = document.createElement( 'button' );

				box.className = 'be-confirm pwp-alert pwp-alert-warn';
				box.setAttribute( 'role', 'alertdialog' );
				box.id = form.id + '-confirm';
				text.id = box.id + '-text';
				box.setAttribute( 'aria-labelledby', text.id );
				text.textContent = form.getAttribute( 'data-confirm' );
				yes.type = 'button';
				yes.className = 'pwp-btn pwp-btn-primary';
				yes.textContent = form.getAttribute( 'data-confirm-yes' ) || 'Yes, continue';
				no.type = 'button';
				no.className = 'pwp-btn pwp-btn-ghost';
				no.textContent = form.getAttribute( 'data-confirm-no' ) || 'Cancel';

				function close() {
					box.remove();
					if ( opener && 'function' === typeof opener.focus ) {
						opener.focus();
					}
				}

				yes.addEventListener( 'click', function () {
					box.remove();
					form.submit();
				} );
				no.addEventListener( 'click', close );
				box.addEventListener( 'keydown', function ( keyEvent ) {
					if ( 'Escape' === keyEvent.key ) {
						keyEvent.preventDefault();
						close();
					}
				} );

				box.appendChild( text );
				box.appendChild( no );
				box.appendChild( yes );
				form.appendChild( box );
				no.focus();
			} );
		} );
	}

	/**
	 * Show a percentage on the progress bar.
	 *
	 * @param {number} progress Percentage.
	 * @return {void}
	 */
	function setProgress( progress ) {
		const bar = document.getElementById( 'be-bar' );
		const value = Math.max( 0, Math.min( 100, parseInt( progress, 10 ) || 0 ) );

		if ( ! bar ) {
			return;
		}

		bar.style.width = value + '%';
		bar.parentNode.setAttribute( 'aria-valuenow', String( value ) );
	}

	/**
	 * The activity log under the progress bar.
	 *
	 * A line is added when the phase changes, and one counter line per phase is
	 * updated in place as files are restored, so the log stays short.
	 *
	 * @param {HTMLElement|null} box The log element.
	 * @return {Object} Methods to add lines and follow the run's state.
	 */
	function createLog( box ) {
		const filesLabel = box ? box.getAttribute( 'data-files-label' ) || '' : '';
		let lastPhase = '';
		let lastWarnings = 0;
		let counter = null;

		function add( message, kind ) {
			const line = document.createElement( 'div' );
			const time = document.createElement( 'span' );
			const text = document.createElement( 'span' );

			line.className = 'be-log-line' + ( kind ? ' ' + kind : '' );
			time.className = 'be-log-time';
			time.textContent = new Date().toLocaleTimeString( [], { hour12: false } );
			text.className = 'be-log-msg';
			text.textContent = message;
			line.appendChild( time );
			line.appendChild( text );
			box.appendChild( line );
			box.scrollTop = box.scrollHeight;

			return text;
		}

		return {
			add: function ( message, kind ) {
				if ( box && message ) {
					add( message, kind );
				}
			},

			follow: function ( state ) {
				if ( ! box ) {
					return;
				}

				if ( state.phase && state.phase !== lastPhase ) {
					lastPhase = state.phase;
					counter = null;
					add( state.phase, '' );
				}

				if ( state.files_total > 0 && filesLabel ) {
					const text = filesLabel
						.replace( '%1$s', Number( state.files_done ).toLocaleString() )
						.replace( '%2$s', Number( state.files_total ).toLocaleString() );

					if ( ! counter ) {
						counter = add( text, 'count' );
					} else {
						counter.textContent = text;
					}
				}

				if ( Array.isArray( state.warnings ) ) {
					state.warnings.slice( lastWarnings ).forEach( function ( warning ) {
						add( warning, 'warn' );
					} );
					lastWarnings = state.warnings.length;
				}
			},
		};
	}

	/**
	 * Post steps until the run comes to rest, then reload the page to show the result.
	 *
	 * @param {HTMLFormElement} form The Continue form.
	 * @return {void}
	 */
	function drive( form ) {
		const phase = document.getElementById( 'be-phase' );
		const netError = document.getElementById( 'be-net-error' );
		const logBox = document.getElementById( 'be-log' );
		const log = createLog( logBox );
		const target = form.getAttribute( 'action' );
		let failures = 0;

		if ( logBox ) {
			logBox.hidden = false;
		}

		if ( phase ) {
			log.follow( { phase: phase.textContent } );
		}

		function next( delay ) {
			window.setTimeout( step, delay );
		}

		function step() {
			const data = new FormData( form );

			data.append( 'ajax', '1' );

			window.fetch( target, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
				cache: 'no-store',
			} )
				.then( function ( response ) {
					if ( ! response.ok ) {
						throw new Error( String( response.status ) );
					}

					return response.json();
				} )
				.then( function ( state ) {
					failures = 0;
					netError.hidden = true;

					if ( state.undone ) {
						window.location.href = target + '?notice=undone';
						return;
					}

					if ( -1 !== AT_REST.indexOf( state.status ) ) {
						window.location.href = target;
						return;
					}

					setProgress( state.progress );

					if ( phase && state.phase ) {
						phase.textContent = state.phase;
					}

					log.follow( state );

					next( state.busy ? BUSY_DELAY : 0 );
				} )
				.catch( function () {
					failures++;

					if ( 1 === failures ) {
						log.add( netError.textContent, 'warn' );
					}

					netError.hidden = false;

					if ( failures >= MAX_FAILURES ) {
						document.documentElement.classList.remove( 'be-js' );
						return;
					}

					next( RETRY_DELAY );
				} );
		}

		step();
	}

	/**
	 * Start.
	 *
	 * @return {void}
	 */
	function init() {
		const stepForm = document.getElementById( 'be-step' );
		const bar = document.getElementById( 'be-bar' );

		bindConfirms();

		if ( bar ) {
			setProgress( bar.getAttribute( 'data-progress' ) );
		}

		if ( stepForm && window.fetch && window.FormData ) {
			document.documentElement.classList.add( 'be-js' );
			drive( stepForm );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
