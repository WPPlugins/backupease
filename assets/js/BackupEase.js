/**
 * BackupEase Admin JavaScript
 * Handles tab switching, AJAX requests, and progress polling
 */

( function( $ ) {
	'use strict';

	const SVG_OPEN = '<svg class="be-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">';
	const ICON_ARCHIVE  = SVG_OPEN + '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5" rx="1"/><line x1="10" y1="12" x2="14" y2="12"/></svg>';
	const ICON_FILES    = SVG_OPEN + '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><polyline points="14 3 14 8 19 8"/></svg>';
	const ICON_DATABASE = SVG_OPEN + '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v6c0 1.7 4 3 9 3s9-1.3 9-3V5"/><path d="M3 11v6c0 1.7 4 3 9 3s9-1.3 9-3v-6"/></svg>';

	const BackupEase = {
		progressEventSource: null,
		timerInterval: null,
		startTime: null,
		progressContainer: '#backup-progress',
		activeTimerId: 'progress-timer',
		activeStartButton: null,
		currentBackupsPage: 1,
		currentBackupsPerPage: 10,
		// Tracks whether the file-tree has been loaded into the schedule-form picker yet.
		// Used to lazy-mount on first open to avoid duplicate AJAX calls.
		_scheduleTreeLoaded: false,
		
		/**
		 * Look up a translated string and fill in %1$s / %1$d style placeholders in order.
		 *
		 * @param {string} key      Key in BackupEaseAjaxObj.i18n.
		 * @param {string} fallback English text used when the key is missing.
		 * @return {string} The text with placeholders replaced.
		 */
		t: function( key, fallback ) {
			const args = Array.prototype.slice.call( arguments, 2 );
			const text = ( BackupEaseAjaxObj.i18n && BackupEaseAjaxObj.i18n[ key ] ) || fallback;

			return text.replace( /%(\d+)\$[sd]/g, function( match, index ) {
				return undefined === args[ index - 1 ] ? match : String( args[ index - 1 ] );
			} );
		},

		/**
		 * Ask the user to confirm an action with an in-page dialog instead of the
		 * browser's confirm box, which blocks the page and automated browsers.
		 *
		 * Only one dialog is open at a time: a second call while one is open
		 * resolves false straight away.
		 *
		 * @param {string} message Question to show (plain text).
		 * @return {Promise<boolean>} Resolves true on "Yes", false on Cancel or Esc.
		 */
		confirmAction: function( message ) {
			if ( $( '.backupease-confirm-overlay' ).length ) {
				return Promise.resolve( false );
			}

			const opener = document.activeElement;

			return new Promise( function( resolve ) {
				const $overlay = $( '<div class="backupease-confirm-overlay"></div>' );
				const $dialog  = $( '<div class="backupease-confirm" role="alertdialog" aria-modal="true" aria-labelledby="backupease-confirm-message"></div>' );
				const $message = $( '<p id="backupease-confirm-message" class="backupease-confirm-message"></p>' ).text( message );
				const $actions = $( '<div class="backupease-confirm-actions"></div>' );
				const $no      = $( '<button type="button" class="pwp-btn pwp-btn-ghost backupease-confirm-no"></button>' ).text( BackupEase.t( 'confirmNo', 'Cancel' ) );
				const $yes     = $( '<button type="button" class="pwp-btn pwp-btn-primary backupease-confirm-yes"></button>' ).text( BackupEase.t( 'confirmYes', 'Yes, continue' ) );

				const close = function( answer ) {
					$overlay.remove();
					if ( opener && document.body.contains( opener ) && 'function' === typeof opener.focus ) {
						opener.focus();
					}
					resolve( answer );
				};

				$actions.append( $no, $yes );
				$dialog.append( $message, $actions );
				$overlay.append( $dialog );

				// Inside the themed wrapper so the dark/light tokens apply.
				const $host = $( 'div.backupease-admin-page' ).first();
				( $host.length ? $host : $( document.body ) ).append( $overlay );

				$no.on( 'click', function() {
					close( false );
				} );
				$yes.on( 'click', function() {
					close( true );
				} );
				$overlay.on( 'click', function( evt ) {
					if ( evt.target === $overlay[ 0 ] ) {
						close( false );
					}
				} );
				$dialog.on( 'keydown', function( evt ) {
					if ( 'Escape' === evt.key ) {
						evt.preventDefault();
						evt.stopPropagation();
						close( false );
						return;
					}
					// Keep Tab inside the two buttons.
					if ( 'Tab' === evt.key ) {
						evt.preventDefault();
						( document.activeElement === $no[ 0 ] ? $yes : $no ).trigger( 'focus' );
					}
				} );

				$no.trigger( 'focus' );
			} );
		},

		/**
		 * Initialize
		 */
		init: function() {
			this.bindEvents();

			// Bind pagination and action handlers for the Recent Backups table
			const $backupsContainer = $( '#backupease-recent-backups-container' );
			if ( $backupsContainer.length ) {
				BackupEase.bindRecentBackupsEvents( $backupsContainer );
			}
			
			// Use cached sizes from server if available, otherwise fetch via AJAX
			if ( BackupEaseAjaxObj.initialSizes ) {
				$( '#database-size' ).text( BackupEaseAjaxObj.initialSizes.database_size );
				$( '#files-size' ).text( BackupEaseAjaxObj.initialSizes.files_size );
				this.applySizesToSummary( BackupEaseAjaxObj.initialSizes.database_size, BackupEaseAjaxObj.initialSizes.files_size );
			}
			else {
				this.loadDashboardSizes();
			}

			// Initialize summary sidebar (seeds destination from default-checked cards).
			this.updateBackupSummary();

			// Ensure tables pane is hidden on load (belt-and-suspenders with the inline style in HTML).
			$( '#exclusions-tables-section' ).hide();
			$( '.excl-tab[data-excl-tab="files"]' ).addClass( 'active' );

			this.checkForRunningBackup();
			this.initSettingsSidebar();
			this.initThemeToggle();
			this.initTabs();
			this.initRestore();
			this.initGdFolderPicker();
		},

		/**
		 * Light / dark theme toggle.
		 *
		 * The server renders data-theme on the app root for an explicit saved
		 * preference (no flash). When it is empty ('auto'), resolve it here from
		 * localStorage, then the OS prefers-color-scheme, falling back to dark.
		 * The toggle flips the attribute, mirrors to localStorage for an instant
		 * next-load paint, and persists to user meta server-side.
		 */
		initThemeToggle: function() {
			const root = document.querySelector( '.backupease-admin-page.plugin-wrap' );
			if ( ! root ) {
				return;
			}

			// Resolve 'auto': server left data-theme empty because no explicit
			// preference is stored. Pick up localStorage / OS preference.
			if ( ! root.getAttribute( 'data-theme' ) ) {
				let resolved = null;
				try {
					const stored = localStorage.getItem( 'backupease_admin_theme' );
					if ( stored === 'light' || stored === 'dark' ) {
						resolved = stored;
					}
				} catch( e ) {}

				if ( ! resolved ) {
					resolved = ( window.matchMedia && window.matchMedia( '(prefers-color-scheme: light)' ).matches ) ? 'light' : 'dark';
				}

				// Apply without persisting - the user has not made an explicit choice yet.
				BackupEase.applyTheme( resolved, false );
			}

			$( '#backupease-theme-toggle' ).on( 'click', function() {
				const current = root.getAttribute( 'data-theme' ) === 'light' ? 'light' : 'dark';
				const next    = current === 'light' ? 'dark' : 'light';
				BackupEase.applyTheme( next, true );
			} );
		},

		/**
		 * Apply a theme to the app root and (optionally) persist it.
		 *
		 * @param {string}  theme   'light' or 'dark'.
		 * @param {boolean} persist Whether to save the choice to user meta.
		 */
		applyTheme: function( theme, persist ) {
			const value = theme === 'light' ? 'light' : 'dark';
			const root  = document.querySelector( '.backupease-admin-page.plugin-wrap' );

			if ( root ) {
				root.setAttribute( 'data-theme', value );
			}

			// Flip the wp-admin chrome behind the app (see admin_body_class()).
			document.body.classList.toggle( 'backupease-theme-light', value === 'light' );
			document.body.classList.toggle( 'backupease-theme-dark', value === 'dark' );
			// Mirrors Plugin::admin_body_class() - PrecisionWP.css keys its body-level
			// token fallback (content rendered before the data-theme'd wrapper, e.g. an
			// admin_notices notice) off .pwp-theme-light/.pwp-theme-dark, not the
			// backupease-theme-* classes above. Without this the notice area keeps the
			// server-rendered theme's colours until the next full page load.
			document.body.classList.toggle( 'pwp-theme-light', value === 'light' );
			document.body.classList.toggle( 'pwp-theme-dark', value === 'dark' );

			try {
				localStorage.setItem( 'backupease_admin_theme', value );
			} catch( e ) {}

			if ( persist ) {
				$.post( BackupEaseAjaxObj.ajaxUrl, {
					action: 'backupease_save_theme',
					security: BackupEaseAjaxObj.security.saveTheme,
					theme: value,
				} );
			}
		},
		
		/**
		 * Turn a backup's label badge into a text box. Enter saves, Escape cancels.
		 *
		 * @param {Event} e Click event.
		 */
		startLabelEdit: function( e ) {
			e.preventDefault();
			const $wrap = $( e.currentTarget ).closest( '.backup-label-edit' );

			if ( $wrap.find( 'input' ).length ) {
				return;
			}

			const original = String( $wrap.attr( 'data-label' ) || '' );
			const $input = $( '<input type="text" class="backup-label-input" maxlength="255" autocomplete="off" />' ).attr( 'aria-label', BackupEase.t( 'editLabel', 'Edit label' ) ).val( original );
			// Own small form so the browser does not link this box to the password fields on the page.
			const $form = $( '<form class="backup-label-form" autocomplete="off"></form>' ).on( 'submit', function( ev ) {
				ev.preventDefault();
			} ).append( $input );
			let finished = false;

			const restore = function( label ) {
				finished = true;
				$wrap.attr( 'data-label', label );
				$wrap.find( '.backup-label-badge, .backupease-point-source' ).remove();
				$form.remove();
				if ( label ) {
					// Imported backups keep their label as a plain line, as on the Restore tab.
					const labelClass = '1' === String( $wrap.attr( 'data-imported' ) ) ? 'backupease-point-source' : 'backup-label-badge';
					$wrap.prepend( $( '<div></div>' ).addClass( labelClass ).text( label ) );
				}
				$wrap.children().show();
				$wrap.find( '.backup-label-edit-btn' ).trigger( 'focus' );
			};

			const save = function() {
				if ( finished ) {
					return;
				}
				const label = $input.val().trim();
				if ( label === original ) {
					restore( original );
					return;
				}
				finished = true;
				$input.prop( 'disabled', true );
				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_edit_backup_label',
						security: BackupEaseAjaxObj.security.editBackupLabel,
						backup_id: $wrap.attr( 'data-backup-id' ),
						label: label
					},
					success: function( response ) {
						if ( response.success ) {
							restore( response.data.label );
							if ( $( '#backupease-restore-list' ).length ) {
								BackupEase.loadRestorePoints( true );
							}
						}
						else {
							restore( original );
							BackupEase.showNotice( 'error', ( response.data && response.data.message ) || BackupEase.t( 'labelSaveFailed', 'Could not save the label.' ) );
						}
					},
					error: function() {
						restore( original );
						BackupEase.showNotice( 'error', BackupEase.t( 'labelSaveFailed', 'Could not save the label.' ) );
					}
				} );
			};

			$wrap.children().hide();
			$wrap.append( $form );
			$input.on( 'keydown', function( ev ) {
				if ( 'Enter' === ev.key ) {
					ev.preventDefault();
					save();
				}
				else if ( 'Escape' === ev.key ) {
					ev.preventDefault();
					restore( original );
				}
			} ).on( 'blur', save ).trigger( 'focus' );
		},

		/**
		 * Bind event listeners
		 */
		bindEvents: function() {
			// Tab switching
			$( '.backupease-tab-link' ).on( 'click', this.handleTabSwitch.bind( this ) );
			
			// Settings form submission
			$( '#backupease-settings-form' ).on( 'submit', this.handleSettingsSave.bind( this ) );
			
			// Start backup button
			$( '#start-backup-btn' ).on( 'click', this.handleStartBackup.bind( this ) );
			
			// Toggle exclusions panel
			$( '#toggle-exclusions' ).on( 'click', function() {
				$( '#exclusions-panel' ).slideToggle( function() {
					if ( $( this ).is( ':visible' ) && $( '#file-tree-browser ul' ).length === 0 ) {
						BackupEase.loadFileTree();
					}
				} );
			} );
			
			// Tab bar inside the schedule-form exclusions sub-panel (Files / Tables).
			$( document ).on( 'click', '#backupease-schedule-exclusions-section .excl-tab', function() {
				const tab    = $( this ).attr( 'data-excl-tab' );
				const $scope = $( '#backupease-schedule-exclusions-section' );
				$scope.find( '.excl-tab' ).removeClass( 'active' );
				$( this ).addClass( 'active' );
				$scope.find( '.excl-pane' ).removeClass( 'active' ).hide();
				if ( 'files-schedule' === tab ) {
					$scope.find( '#exclusions-files-section-schedule' ).addClass( 'active' ).show();
				} else if ( 'tables-schedule' === tab ) {
					$scope.find( '#exclusions-tables-section-schedule' ).addClass( 'active' ).show();
				}
			} );
			
			// Exclude selected folders
			$( '#move-files-right-btn' ).on( 'click', this.moveFilesRight.bind( this ) );
			$( '#move-files-right-btn-schedule' ).on( 'click', this.moveFilesRightScheduled.bind( this ) );
			$( document ).on( 'click', '.backupease-suggest-exclusions-btn', this.addSuggestedExclusions.bind( this ) );
			$( document ).on( 'click', '.backupease-add-pattern-btn', this.addPatternExclusion.bind( this ) );
			$( document ).on( 'keydown', '.backupease-pattern-input', function( e ) {
				// Enter adds the name instead of submitting the schedule form.
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					$( this ).siblings( '.backupease-add-pattern-btn' ).trigger( 'click' );
				}
			} );
			
			// Remove exclusion
			
			// Save exclusions
			$( '#move-files-left-btn' ).on( 'click', this.moveFilesLeft.bind( this ) );
			$( '#move-files-left-btn-schedule' ).on( 'click', this.moveFilesLeftScheduled.bind( this ) );
			
			// Save table exclusions
			$( '#move-tables-right-btn' ).on( 'click', this.moveTablesRight.bind( this ) );
			$( '#move-tables-right-btn-schedule' ).on( 'click', this.moveTablesRightScheduled.bind( this ) );
			$( '#move-tables-left-btn' ).on( 'click', this.moveTablesLeft.bind( this ) );
			$( '#move-tables-left-btn-schedule' ).on( 'click', this.moveTablesLeftScheduled.bind( this ) );
			
			// Show/hide exclusion sub-sections based on backup content checkboxes
			$( '#backup-database' ).on( 'change', this.handleBackupDatabaseChange.bind( this ) );
			$( '#backup-files' ).on( 'change', this.handleBackupFilesChange.bind( this ) );
			$( '#schedule-backup-database' ).on( 'change', this.handleScheduleDatabaseChange.bind( this ) );
			$( '#schedule-backup-files' ).on( 'change', this.handleScheduleFilesChange.bind( this ) );
			$( '#schedule-frequency' ).on( 'change', this.handleFrequencyChange.bind( this ) );
			
			// File tree expand/collapse
			$( document ).on( 'click', '.backupease-tree-item', this.toggleTreeItem.bind( this ) );
			
			// Multi-schedule UI bindings
			$( '#backupease-new-schedule-btn' ).on( 'click', this.newSchedule.bind( this ) );
			$( '#backupease-schedule-cancel' ).on( 'click', this.cancelScheduleForm.bind( this ) );
			$( '#backupease-schedule-form' ).on( 'submit', this.submitScheduleForm.bind( this ) );
			$( '#backupease-schedule-frequency' ).on( 'change', this.handleScheduleFormFrequencyChange.bind( this ) );
			$( '#backupease-schedule-local-retention-policy' ).on( 'change', this.handleScheduleLocalRetentionChange.bind( this ) );
			$( document ).on( 'click', '.backupease-schedule-run', this.runScheduleNow.bind( this ) );
			$( document ).on( 'click', '.backupease-schedule-edit', this.editSchedule.bind( this ) );
			$( document ).on( 'click', '.backupease-schedule-delete', this.deleteSchedule.bind( this ) );
			$( document ).on( 'click keydown', '.backupease-schedule-toggle', this.toggleSchedule.bind( this ) );

			// Coming back to the page re-reads the schedule cards, so a rename or delete made elsewhere shows.
			$( document ).on( 'visibilitychange', function() {
				if ( ! document.hidden && $( '#scheduled-backups' ).hasClass( 'active' ) ) {
					BackupEase.refreshScheduleCards();
				}
			} );

			// Per-page dropdown for recent backups
			$( '#backups-per-page-select' ).on( 'change', this.handleBackupsPerPageChange.bind( this ) );
			
			// Show the notification options (failure only, email, appearance) only while notifications are on
			$( '#schedule-notifications' ).on( 'change', function() {
				$( '#schedule-notifications-children' ).toggleClass( 'is-off', ! $( this ).is( ':checked' ) );
			} ).trigger( 'change' );
			
			// Recalculate sizes
			$( '#recalculate-sizes-btn' ).on( 'click', this.recalculateSizes.bind( this ) );
			
			// Re-detect WP-CLI
			$( '#redetect-wpcli-btn' ).on( 'click', this.redetectWpcli.bind( this ) );
			
			// WP-CLI path browse
			$( document ).on( 'click', '.backupease-wpcli-browse', this.handleWpcliPathBrowse.bind( this ) );
			$( document ).on( 'click', '.backupease-wpcli-path-nav', this.handleWpcliPathNav.bind( this ) );
			$( document ).on( 'click', '.backupease-wpcli-use-path', this.handleWpcliUsePath.bind( this ) );
			$( document ).on( 'click', '.backupease-wpcli-select-file', this.handleWpcliUsePath.bind( this ) );
			
			// Cancel backup
			$( '#cancel-backup-btn' ).on( 'click', this.cancelBackup.bind( this ) );
			$( '#dashboard-progress-cancel-btn' ).on( 'click', this.cancelBackup.bind( this ) );

			// Jump to the relevant tab from the Dashboard progress indicator
			$( '#dashboard-progress-view-btn' ).on( 'click', function() {
				BackupEase.switchTab( $( this ).data( 'tab' ) );
			} );
			
			// Drop-down menus (.pwp-menu). Delegated, so a table refresh keeps working.
			$( document ).on( 'click', '.pwp-menu-toggle', this.toggleMenu.bind( this ) );
			$( document ).on( 'click', this.onDocumentClick.bind( this ) );
			$( document ).on( 'keydown', this.onMenuKeydown.bind( this ) );
			$( window ).on( 'scroll resize', this.closeMenus.bind( this ) );

			// Delete from specific provider
			$( document ).on( 'click', '.backupease-delete-from-provider', this.deleteFromProvider.bind( this ) );
			$( document ).on( 'change', '.backupease-select-all', this.toggleSelectAllBackups.bind( this ) );
			$( document ).on( 'change', '.backupease-select-row', this.updateBulkSelection.bind( this ) );
			$( document ).on( 'click', '.backupease-delete-selected', this.deleteSelectedBackups.bind( this ) );

			// Edit the label of an existing backup
			$( document ).on( 'click', '.backup-label-edit-btn, .backup-label-edit .backup-label-badge, .backup-label-edit .backupease-point-source', this.startLabelEdit.bind( this ) );
			
			// Retry upload to failed destination
			$( document ).on( 'click', '.backupease-retry-upload', this.retryUpload.bind( this ) );
			
			// Delete from all providers
			$( document ).on( 'click', '.backupease-delete-from-all', this.deleteFromAll.bind( this ) );
			
			// Copy file path for FTP/File Manager download
			$( document ).on( 'click', '.backupease-copy-path', this.copyPath.bind( this ) );

			// Restore
			$( document ).on( 'click', '.backupease-restore-backup', this.showRestoreConfirm.bind( this ) );
			$( document ).on( 'click', '.backupease-verify-backup', this.verifyBackup.bind( this ) );
			$( '#backupease-restore-go' ).on( 'click', this.startRestore.bind( this ) );
			$( '#backupease-restore-abort' ).on( 'click', function() {
				$( '#backupease-restore-confirm' ).hide();
			} );
			$( '#backupease-restore-cancel' ).on( 'click', this.cancelRestore.bind( this ) );
			$( '#backupease-restore-keep' ).on( 'click', this.keepRestore.bind( this ) );
			$( '#backupease-restore-undo' ).on( 'click', this.undoRestore.bind( this ) );
			$( '#backupease-restore-dismiss' ).on( 'click', function() {
				$( '#backupease-restore-result' ).hide();

				// Told to the server too, or the panel comes back on the next page load.
				$.post( BackupEaseAjaxObj.ajaxUrl, {
					action: 'backupease_dismiss_restore',
					security: BackupEaseAjaxObj.security.dismissRestore
				} );
			} );

			// Copy per-schedule crontab snippet
			$( document ).on( 'click', '.backupease-copy-cron', this.copyCronSnippet.bind( this ) );
			
			// Backup Log tab - activity log buttons (textarea section)
			$( '#refresh-log-btn' ).on( 'click', this.loadActivityLog.bind( this ) );
			$( '#copy-log-btn' ).on( 'click', this.copyLog.bind( this ) );
			$( '#copy-system-info-btn' ).on( 'click', this.copySystemInfo.bind( this ) );
			// Fetch the text ahead of the click so the copy itself runs inside the
			// click (browsers refuse clipboard writes made after an AJAX round trip).
			$( '#copy-system-info-btn' ).on( 'mouseenter focus touchstart', this.loadSystemInfo.bind( this, null, true ) );
			$( document ).on( 'click', '.backupease-tab-link[data-tab="backup-log"]', this.loadSystemInfo.bind( this, null, true ) );
			$( '#download-log-btn' ).on( 'click', this.downloadLog.bind( this ) );
			$( '#clear-log-btn' ).on( 'click', this.clearLog.bind( this ) );
			$( '#send-test-email-btn' ).on( 'click', this.sendTestEmail.bind( this ) );

			// Backup Log tab - history table filter dropdowns
			$( document ).on( 'change', '#backuplog-filter-type, #backuplog-filter-status, #backuplog-filter-storage', this.handleBackupLogFilter.bind( this ) );

			// Backup Log tab - history table pagination
			$( document ).on( 'click', '#backupease-log-table-container .backupease-log-page-btn', this.handleBackupLogPaginate.bind( this ) );

			// Backup Log tab - delete individual backup from the log table
			$( document ).on( 'click', '.backupease-log-delete', this.deleteFromLogTable.bind( this ) );

			// Backup Log tab - check a backup's copies against their checksums
			$( document ).on( 'click', '.backupease-log-verify', this.verifyChecksums.bind( this ) );
			
			// Manual cleanup
			$( '#run-cleanup-btn' ).on( 'click', this.runCleanup.bind( this ) );

			// Emergency restore link
			$( '#create-emergency-link-btn' ).on( 'click', this.createEmergencyLink.bind( this ) );
			$( '#copy-emergency-link-btn' ).on( 'click', this.copyEmergencyLink.bind( this ) );
			$( '#emergency-link-password' ).on( 'keydown', function( e ) {
				// The field sits inside the settings form: Enter makes the link instead of saving settings.
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					$( '#create-emergency-link-btn' ).trigger( 'click' );
				}
			} );
			
			// Retention policy change - Local
			$( '#retention-local-policy' ).on( 'change', this.handleRetentionLocalPolicyChange.bind( this ) );
			
			// Retention enabled checkbox - Local
			$( '#retention-local-enabled' ).on( 'change', this.handleRetentionLocalEnabledChange.bind( this ) );
			
			// Retention policy change - Google Drive
			$( '#retention-googledrive-policy' ).on( 'change', this.handleRetentionGoogleDrivePolicyChange.bind( this ) );
			
			// Retention enabled checkbox - Google Drive
			$( '#retention-googledrive-enabled' ).on( 'change', this.handleRetentionGoogleDriveEnabledChange.bind( this ) );
			
			// Storage provider checkboxes
			$( '#storage-local, #storage-googledrive' ).on( 'change', this.handleStorageProviderChange.bind( this ) );
			
			// Generic show/hide section handler for Pro storage providers
			$( document ).on( 'change', '[data-show-section]', this.handleShowSection.bind( this ) );

			// S3 Compatible: Test connection with the values in the form
			$( document ).on( 'click', '#backupease-s3-test', this.testS3Connection.bind( this ) );

			// Google Drive connect/disconnect
			$( '#connect-googledrive-btn' ).on( 'click', this.connectGoogleDrive.bind( this ) );
			$( '#disconnect-googledrive-btn' ).on( 'click', this.disconnectGoogleDrive.bind( this ) );
			
			// Enable connect button after client ID and secret are filled
			$( '#google-drive-client-id, #google-drive-client-secret' ).on( 'input', this.validateGoogleDriveCredentials.bind( this ) );

			// Google Drive setup wizard - step navigation, mode toggle, test button
			$( document ).on( 'click', '.gd-step-next', this.gdWizardStepNext.bind( this ) );
			$( document ).on( 'click', '.gd-step-back', this.gdWizardStepBack.bind( this ) );
			$( document ).on( 'click', '.gd-mode-toggle', this.gdWizardModeToggle.bind( this ) );
			$( document ).on( 'click', '.gd-settings-toggle', this.gdSettingsToggle.bind( this ) );
			$( document ).on( 'click', '.gd-test-creds-btn', this.testGoogleCredentials.bind( this ) );

			// Generic copy-value button - reads the value of the input pointed to
			// by data-target, or falls back to the button's own data-copy string.
			// Reuses the clipboard + fallback plumbing from copyPath but for
			// arbitrary readonly-input pairs (redirect URI, consent screen defaults).
			$( document ).on( 'click', '.backupease-copy-value', this.copyValue.bind( this ) );

			// Manual Backup tab: type card click
			$( document ).on( 'click', '.type-card[data-type]', this.handleTypeCardClick.bind( this ) );

			// Manual Backup tab: storage card click
			$( document ).on( 'click', '.storage-card', this.handleStorageCardClick.bind( this ) );

			// Manual Backup tab: exclusions tab switch
			$( document ).on( 'click', '.excl-tab', this.handleExclTabClick.bind( this ) );

			// Manual Backup tab: live summary update on label change
			$( document ).on( 'input', '#backup-label-input', this.updateBackupSummary.bind( this ) );

			// Mount the per-schedule file tree once on page-init so the always-visible
			// scheduled-exclusions picker has its file browser populated without needing
			// a toggle click. Mirrors the Manual Backup tab's behavior.
			if ( $( '#file-tree-browser-schedule' ).length && ! BackupEase._scheduleTreeLoaded ) {
				BackupEase.loadFileTree( null, $( '#file-tree-browser-schedule' ) );
				BackupEase._scheduleTreeLoaded = true;
			}
		},
		
		/**
		 * Initialize settings sidebar panel navigation.
		 */
		initSettingsSidebar: function() {
			$( document ).on( 'click', '.pwp-settings-nav-btn', function() {
				const panel = $( this ).data( 'settingsPanel' );
				const tabName = $( this ).closest( '.pwp-tab-content' ).attr( 'id' );
				$( '.pwp-settings-nav-btn' ).removeClass( 'active' );
				$( this ).addClass( 'active' );
				$( '.pwp-settings-panel' ).hide();
				$( '#settings-panel-' + panel ).show();

				if ( tabName && history.replaceState ) {
					history.replaceState( null, null, '#' + tabName + ':' + panel );
				}
			} );

			$( document ).on( 'click', '.gd-credentials-toggle', function( e ) {
				e.preventDefault();
				$( this ).next( '.gd-credentials-guide' ).slideToggle( 200 );
			} );

			// Sync toggle-track visual state when the hidden checkbox changes. The
			// checkbox is the source of truth: it is inside a <label>, so the browser
			// flips it on any click or on Space, and this only repaints the switch.
			$( document ).on( 'change', '.toggle-wrap input[type="checkbox"]', function() {
				$( this ).closest( '.toggle-wrap' ).find( '.toggle-track' ).toggleClass( 'on', $( this ).is( ':checked' ) );
			} );

			// The restore point choices belong to the "offer a restore point" toggle and are
			// hidden when it is off. Hidden, not disabled: a disabled field would not be saved.
			$( document ).on( 'change', '#update-prompt', function() {
				$( '#update-prompt-children' ).toggleClass( 'is-off', ! $( this ).is( ':checked' ) );
			} );

			// Compression format type-card selection.
			$( document ).on( 'click', '#settings-panel-compression .type-card', function() {
				const $card = $( this );
				const $radio = $card.find( 'input[type="radio"]' );
				if ( ! $radio.length || $radio.prop( 'disabled' ) ) {
					return;
				}
				$card.closest( '.pwp-field-group' ).find( '.type-card' ).removeClass( 'selected' );
				$card.addClass( 'selected' );
				$radio.prop( 'checked', true );
			} );

			$( document ).on( 'click', '#backupease-redetect-wpcli-btn', function() {
				const $btn = $( this );
				const $result = $( '#backupease-redetect-result' );
				$btn.prop( 'disabled', true );
				$.post( BackupEaseAjaxObj.ajaxUrl, {
					action: 'backupease_redetect_wpcli',
					security: BackupEaseAjaxObj.security.redetectWpcli,
				}, function( response ) {
					$btn.prop( 'disabled', false );
					if ( response.success && response.data && response.data.available ) {
						$result
							.removeClass( 'field-status-err' )
							.addClass( 'field-status-ok' )
							.html(
								'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"></path></svg> WP-CLI detected at ' + response.data.path
							)
							.show();
						BackupEase.showNotice( 'success', BackupEase.t( 'backupPath', '%1$s Path: %2$s', response.data.message, response.data.path ) );
					} else {
						const reason = ( response.data && response.data.reason ) ? response.data.reason : 'WP-CLI not found.';
						const message = ( response.data && response.data.message ) ? response.data.message : 'WP-CLI not detected.';
						$result
							.removeClass( 'field-status-ok' )
							.addClass( 'field-status-err' )
							.text( reason )
							.show();
						BackupEase.showNotice( 'info', message + ' ' + reason );
					}
				} );
			} );
		},

		/**
		 * Initialize tabs
		 */
		initTabs: function() {
			this.addMissingSubmenuItems();

			// The admin menu submenu links only change the hash, so follow it.
			$( window ).on( 'hashchange', function() {
				BackupEase.openTabFromHash();
			} );

			this.openTabFromHash();
		},

		/**
		 * Add a submenu item for every tab on the page that the menu does not list yet,
		 * such as a tab added by BackupEase Pro. Each goes in the tab order, before the next listed tab.
		 */
		addMissingSubmenuItems: function() {
			const $submenu = $( '#toplevel_page_backupease .wp-submenu' );
			if ( ! $submenu.length ) {
				return;
			}
			const listed = {};
			$submenu.find( 'li > a' ).each( function() {
				listed[ ( $( this ).attr( 'href' ).split( '#' )[ 1 ] || 'dashboard' ).split( ':' )[ 0 ] ] = $( this ).parent();
			} );
			const $tabs = $( '.backupease-tab-link' );
			$tabs.each( function( index ) {
				const tabName = $( this ).data( 'tab' );
				if ( listed[ tabName ] ) {
					return;
				}
				const $item = $( '<li><a></a></li>' );
				$item.find( 'a' )
					.attr( 'href', 'admin.php?page=backupease#' + tabName )
					.text( $.trim( $( this ).text() ) );
				let $before = null;
				$tabs.slice( index + 1 ).each( function() {
					$before = listed[ $( this ).data( 'tab' ) ] || null;
					return ! $before;
				} );
				if ( $before ) {
					$item.insertBefore( $before );
				}
				else {
					$submenu.append( $item );
				}
				listed[ tabName ] = $item;
			} );
		},

		/**
		 * Open the tab named in the URL hash. Format: "#tab" or "#tab:subtab" (e.g. "#settings:cleanup").
		 */
		openTabFromHash: function() {
			const hash = window.location.hash;
			if ( hash ) {
				const parts = hash.substring( 1 ).split( ':' );
				const tabName = parts[ 0 ];
				const panelName = parts[ 1 ] || '';
				if ( ! /^[a-z-]+$/.test( tabName ) || ! $( '#' + tabName ).hasClass( 'pwp-tab-content' ) ) {
					return;
				}
				this.switchTab( tabName );

				if ( 'restore' === tabName && $( '#backupease-restore-list' ).length ) {
					this.loadRestorePoints( true );
				}

				if ( panelName ) {
					$( '.pwp-settings-nav-btn[data-settings-panel="' + panelName + '"]' ).trigger( 'click' );
				}
			}
		},
		
		/**
		 * Handle tab switch
		 */
		handleTabSwitch: function( e ) {
			e.preventDefault();
			const tab = $( e.currentTarget ).data( 'tab' );
			this.switchTab( tab );

			// Redraw the restorable-backup list on the way in, so a backup made since the
			// page loaded shows up.
			if ( 'restore' === tab && $( '#backupease-restore-list' ).length ) {
				this.loadRestorePoints( true );
			}

			// Update URL hash without scrolling
			if ( history.pushState ) {
				history.pushState( null, null, '#' + tab );
			}
			else {
				window.location.hash = tab;
			}
		},
		
		/**
		 * Switch to specific tab
		 */
		switchTab: function( tabName ) {
			// Remove active class from all tabs
			$( '.backupease-tab-link' ).removeClass( 'active' );
			$( '.pwp-tab-content' ).removeClass( 'active' );
			
			// Add active class to selected tab
			$( '.backupease-tab-link[data-tab="' + tabName + '"]' ).addClass( 'active' );
			$( '#' + tabName ).addClass( 'active' );

			// Keep the admin menu submenu highlight in step with the tab.
			$( '#toplevel_page_backupease .wp-submenu a' ).each( function() {
				const $item = $( this );
				const itemTab = ( $item.attr( 'href' ).split( '#' )[ 1 ] || 'dashboard' ).split( ':' )[ 0 ];
				const isCurrent = itemTab === tabName;
				$item.toggleClass( 'current', isCurrent ).parent().toggleClass( 'current', isCurrent );
				if ( isCurrent ) {
					$item.attr( 'aria-current', 'page' );
				}
				else {
					$item.removeAttr( 'aria-current' );
				}
			} );
			
			// Auto-load backup log when that tab becomes active
			if ( 'backup-log' === tabName ) {
				this.loadBackupLog();
			}

			// Load cleanup preview when settings tab becomes active
			if ( 'settings' === tabName ) {
				this.loadCleanupPreview();
			}

			// Lazy-load file tree when switching to manual-backup tab.
			if ( 'manual-backup' === tabName && $( '#file-tree-browser ul' ).length === 0 ) {
				BackupEase.loadFileTree();
			}

			// Re-read the schedule cards, so a rename or delete made elsewhere shows.
			if ( 'scheduled-backups' === tabName ) {
				BackupEase.refreshScheduleCards();
			}

		},
		
		/**
		 * Handle settings save
		 */
		handleSettingsSave: function( e ) {
			e.preventDefault();
			
			const $form = $( e.currentTarget );
			const $button = $form.find( 'button[type="submit"]' );
			const originalText = $button.html();
			
			// Disable button
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> ' + BackupEase.t( 'saving', 'Saving...' ) );

			// $.serialize() omits unchecked checkboxes entirely, and ajax_save_settings()
			// array_merge()s the payload over the stored settings - so an omitted key keeps
			// its old value and unchecking never persists. Emit an explicit 0 for every
			// enabled, named, unchecked box so the payload describes the whole form. Pro
			// storage cards render into this same form, so they are covered too.
			const payload = [ $form.serialize() ];

			$form.find( 'input[type="checkbox"][name]' ).not( ':checked' ).not( ':disabled' ).each( function() {
				payload.push( encodeURIComponent( this.name ) + '=0' );
			} );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_settings',
					security: BackupEaseAjaxObj.security.saveSettings,
					data: payload.filter( Boolean ).join( '&' )
				},
				success: function( response ) {
					if ( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || BackupEaseAjaxObj.i18n.settingsSaved );
						$( document ).trigger( 'backupease:settings_saved' );
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
						$( document ).trigger( 'backupease:settings_save_error' );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					$( document ).trigger( 'backupease:settings_save_error' );
				},
				complete: function() {
					$button.prop( 'disabled', false ).html( originalText );
				}
			} );
		},
		
		/**
		 * Handle start backup
		 */
		handleStartBackup: function( e ) {
			e.preventDefault();
			
			const $button = $( e.currentTarget );
			const includeDB = $( '#backup-database' ).is( ':checked' );
			const includeFiles = $( '#backup-files' ).is( ':checked' );
			
			const storageData = {};
			$( '#manual-backup input[type="checkbox"][id^="backup-storage-"]' ).each( function() {
				const id = $( this ).attr( 'id' );
				if ( id && 0 === id.indexOf( 'backup-storage-' ) ) {
					storageData[ 'storage_' + id.slice( 'backup-storage-'.length ) ] = $( this ).is( ':checked' );
				}
			} );

			const backupLabel = $( '#backup-label-input' ).val() || '';
			const anyStorage = Object.keys( storageData ).some( function( k ) {
				return storageData[ k ];
			} );
			
			if ( ! includeDB && ! includeFiles ) {
				BackupEase.showNotice( 'error', BackupEase.t( 'selectBackupOption', 'Please select at least one backup option' ) );
				return;
			}
			
			if ( ! anyStorage ) {
				BackupEase.showNotice( 'error', BackupEase.t( 'selectStorage', 'Please select at least one storage destination' ) );
				return;
			}
			
			// Disable button and update label
			$button.prop( 'disabled', true );
			$button.find( '.be-btn-label' ).text( BackupEaseAjaxObj.i18n.running || 'Running\u2026' );
			BackupEase.activeStartButton = $button;

			// Show progress bar, cancel button, and start timer
			BackupEase.progressContainer = '#backup-progress';
			BackupEase.activeTimerId = 'progress-timer';
			BackupEase.resetProgressBar( '#backup-progress' );
			$( '#backup-progress' ).fadeIn();
			$( '#cancel-backup-btn' ).show();
			BackupEase.startTimer( 'progress-timer' );
			BackupEase._appendLogLine( BackupEaseAjaxObj.i18n.initializingBackup || 'Initializing backup process\u2026', '' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: $.extend( {
					action: 'backupease_start_backup',
					security: BackupEaseAjaxObj.security.startBackup,
					include_db: includeDB,
					include_files: includeFiles,
					label: backupLabel,
					// Per-run file exclusions chosen in the Manual Backup UI. Read
					// live from the list so they apply to THIS backup only and are
					// never saved to global settings.
					exclusions: $( '#excluded-paths-list .backupease-excluded-item' ).map( function() {
						return $( this ).attr( 'data-path' );
					} ).get(),
				}, storageData ),
				success: function( response ) {
					if ( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || BackupEaseAjaxObj.i18n.backupStarted );

						// The label belongs to this run only: clear it so it is not sent again.
						$( '#backup-label-input' ).val( '' ).trigger( 'input' );

						// Log the initial state phase immediately so the progress log
						// is never blank while waiting for the first SSE message.
						if ( response.data.state ) {
							BackupEase.updateProgress( response.data.state );
						}

						// Check if using WP-CLI or PHP fallback
						const method = response.data.method || 'php';

						if ( method === 'wpcli' ) {
							// WP-CLI mode: Only stream progress (WP-CLI runs in background)
							BackupEase.startProgressStream();
						}
						else {
							// PHP mode: Use long-running request with SSE progress stream
							BackupEase.runFullBackup();
						}
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase._appendLogLine( message, 'err' );
						BackupEase.stopTimer();
						$( BackupEase.progressContainer ).addClass( 'backupease-progress-error' );
						$( '#cancel-backup-btn' ).hide();
						$button.prop( 'disabled', false );
						$button.find( '.be-btn-label' ).text( BackupEaseAjaxObj.i18n.startBackup || 'Start Backup' );
					}
				},
				error: function() {
					BackupEase._appendLogLine( BackupEaseAjaxObj.i18n.unknownError, 'err' );
					BackupEase.stopTimer();
					$( BackupEase.progressContainer ).addClass( 'backupease-progress-error' );
					$( '#cancel-backup-btn' ).hide();
					$button.prop( 'disabled', false );
					$button.find( '.be-btn-label' ).text( BackupEaseAjaxObj.i18n.startBackup || 'Start Backup' );
				}
			} );
		},
		
		/**
		 * Open a persistent SSE connection to stream backup progress.
		 *
		 * Replaces the old setInterval polling. The server pushes a status event
		 * every 2 seconds and closes the stream on completion or error.
		 *
		 * Resilient against Cloudflare / proxy 100s timeouts: EventSource reconnects
		 * automatically; we only fall back to processBackupStep after 3 consecutive
		 * reconnects that each receive no message.
		 */
		startProgressStream: function() {
			const url = BackupEaseAjaxObj.ajaxUrl
				+ '?action=backupease_stream_progress'
				+ '&security=' + encodeURIComponent( BackupEaseAjaxObj.security.checkProgress );
			
			let consecutiveErrors = 0;
			const MAX_ERRORS = 3;
			
			BackupEase.progressEventSource = new EventSource( url );
			
			BackupEase.progressEventSource.onmessage = function( event ) {
				consecutiveErrors = 0; // Clean message - reset error counter.

				// A malformed frame is not a transport error, so onerror never fires
				// for it: an uncaught throw here left the stream open, the fallback
				// unreachable, and the bar frozen at its last percentage forever.
				let data;
				try {
					data = JSON.parse( event.data );
				}
				catch ( parseError ) {
					BackupEase.stopProgressStream();
					BackupEase.processBackupStep();
					return;
				}

				BackupEase.updateProgress( data );

				if ( data.status === 'complete' || data.status === 'error' ) {
					BackupEase.stopProgressStream();
				}
			};
			
			BackupEase.progressEventSource.onerror = function() {
				consecutiveErrors++;
				
				// EventSource auto-reconnects on transient drops (Cloudflare 524,
				// server restart, etc.). Only give up after MAX_ERRORS consecutive
				// failures with no message received between them.
				if ( consecutiveErrors >= MAX_ERRORS ) {
					BackupEase.stopProgressStream();
					BackupEase.processBackupStep(); // Chunked fallback.
				}
			};
		},
		
		/**
		 * Close the SSE progress stream.
		 */
		stopProgressStream: function() {
			if ( BackupEase.progressEventSource ) {
				BackupEase.progressEventSource.close();
				BackupEase.progressEventSource = null;
			}
		},

		/**
		 * Resolve a schedule id to its display name.
		 *
		 * Reads it straight from the Scheduled Backups tab markup (always rendered
		 * in the DOM, only CSS-hidden while that tab is inactive), so labelling a
		 * running scheduled backup needs no extra AJAX round trip.
		 */
		getScheduleName: function( scheduleId ) {
			if ( ! scheduleId ) {
				return '';
			}
			// .schedule-name also contains a nested Active/Paused pill; clone and
			// strip it so only the schedule's own name text remains.
			const $name = $( '.schedule-card[data-id="' + scheduleId + '"] .schedule-name' ).first().clone();
			$name.find( '.pwp-pill' ).remove();
			return $name.text().trim();
		},

		/**
		 * Update progress UI
		 */
		updateProgress: function( state ) {
			if ( ! state ) {
				return;
			}

			const $container = $( BackupEase.progressContainer );

			// Update percentage and progress bar fill.
			const progress = Math.round( state.progress || 0 );
			$container.find( '.pct' ).text( progress + '%' );
			$container.find( '.progress-bar-fill' ).css( 'width', progress + '%' );

			// Keep the Dashboard tab's lightweight indicator in sync too, regardless
			// of which tab-specific progress bar ($container) is currently active.
			BackupEase.updateDashboardProgress( state );

			// A run just ended in this page: refresh the "Copy system info" text now, so
			// it is fresh before the user reaches the button (hover refresh is a fallback).
			if ( 'complete' === state.status || 'error' === state.status ) {
				BackupEase.loadSystemInfo( null, true );
			}

			// Database export manifest - emit once when the table list first arrives.
			// This is the deterministic exclusion-verification view: it names the excluded
			// tables and the total count up front, before individual tables stream in.
			if ( state.db_tables_total && ! BackupEase._dbManifestLogged ) {
				const excluded = Array.isArray( state.db_tables_excluded ) ? state.db_tables_excluded : [];
				if ( excluded.length ) {
					BackupEase._appendLogLine(
						( BackupEaseAjaxObj.i18n.excluding || 'Excluding' ) + ' ' + excluded.length + ' '
							+ ( BackupEaseAjaxObj.i18n.tables || 'tables' ) + ': ' + excluded.join( ', ' ),
						'warn',
						state.last_updated_at || null
					);
				}
				BackupEase._appendLogLine(
					( BackupEaseAjaxObj.i18n.exportingDatabase || 'Exporting database' ) + ': '
						+ state.db_tables_total + ' ' + ( BackupEaseAjaxObj.i18n.tables || 'tables' ),
					'',
					state.last_updated_at || null
				);
				BackupEase._dbManifestLogged = true;
			}

			// Database export completion - emit once when the dump size is recorded.
			// Driven by the persistent db_bytes field so it survives a fast DB where the
			// transient phase would be missed by the 2-second SSE poll.
			if ( state.db_bytes && ! BackupEase._dbDoneLogged ) {
				let doneMsg = ( BackupEaseAjaxObj.i18n.databaseExported || 'Database exported' ) + ' (';
				if ( state.db_tables_total ) {
					doneMsg += state.db_tables_total + ' ' + ( BackupEaseAjaxObj.i18n.tables || 'tables' ) + ', ';
				}
				doneMsg += BackupEase.formatBytes( state.db_bytes ) + ')';
				BackupEase._appendLogLine( doneMsg, 'ok', state.last_updated_at || null );
				BackupEase._dbDoneLogged = true;
			}

			// Upload outcome per destination - emit once each. Driven by the persistent
			// uploads_complete array rather than the phase string, because a small file
			// sent over FTP or SFTP goes out in a single blocking call that starts and
			// finishes between two polls, leaving no phase for the stream to catch.
			BackupEase._logUploadOutcomes( state );

			// Append a log line for every state update that has a phase message.
			if ( state.phase ) {
				let msg = state.phase;

				// Append file/byte context when available.
				// Only show the file count once files are actually being processed or the backup is complete.
				// Skip if the phase string already contains the file count (e.g. "Archiving files: X / Y").
				if ( state.files_total > 0 && ( state.files_done > 0 || 'complete' === state.status ) && ! ( 'complete' === state.status && Array.isArray( state.failed_destinations ) && state.failed_destinations.length ) && msg.indexOf( state.files_done + ' / ' + state.files_total ) === -1 ) {
					msg += ' ' + BackupEase.t( 'filesProgress', '(%1$d/%2$d files)', state.files_done, state.files_total );
				} else if ( state.bytes_processed && state.total_bytes ) {
					msg += ' (' + BackupEase.formatBytes( state.bytes_processed ) + ' / ' + BackupEase.formatBytes( state.total_bytes ) + ')';
				}

				let lineCls = '';
				if ( 'complete' === state.status ) {
					lineCls = Array.isArray( state.failed_destinations ) && state.failed_destinations.length ? 'warn' : 'ok';
				} else if ( 'error' === state.status ) {
					lineCls = 'err';
				}

				// Skip consecutive duplicate phase lines. The initial AJAX response
				// and the first SSE message both report the same phase (e.g.
				// "Starting WP-CLI background process..."), which would otherwise log
				// the same line twice. Counter-bearing phases differ each tick, so
				// they are never suppressed.
				// The generic "Exporting database…" phase alternates with the per-table
				// phases during the export. The manifest line and the table counters
				// already cover it, so it is not logged again.
				if ( msg !== BackupEase._lastProgressMsg && ! BackupEase._isLoggedUploadOutcome( msg ) && ! BackupEase._isFailedUploadPhase( msg ) && ! BackupEase._isGenericDbPhase( msg ) ) {
					BackupEase._appendLogLine( msg, lineCls, state.last_updated_at || null );
					BackupEase._lastProgressMsg = msg;
				}
			}

			// Failed destinations come after the phase line, so the queue reads in order.
			BackupEase._logUploadFailures( state );

			// Check if complete.
			if ( 'complete' === state.status ) {
				BackupEase.stopProgressStream();
				BackupEase.stopTimer();
				const hadFailures = Array.isArray( state.failed_destinations ) && state.failed_destinations.length > 0;
				const doneText    = hadFailures
					? ( BackupEaseAjaxObj.i18n.backupCompleteErrors || 'Backup completed with errors' )
					: BackupEaseAjaxObj.i18n.backupComplete;
				BackupEase.showNotice( hadFailures ? 'warning' : 'success', doneText );
				$container.find( '.progress-label > span:first-child' ).text( doneText || 'Backup complete' );
				$container.addClass( 'backupease-progress-complete' );
				$container.find( '.be-cancel-btn' ).hide();
				if ( BackupEase.activeStartButton ) {
					BackupEase.activeStartButton.prop( 'disabled', false );
					if ( '#backup-progress' === BackupEase.progressContainer ) {
						BackupEase.activeStartButton.find( '.be-btn-label' ).text( BackupEaseAjaxObj.i18n.runAgain || 'Run Again' );
					}
				}

				// Refresh the Recent Backups table without a full page reload.
				BackupEase.refreshRecentBackups();
			}

			// Check if error.
			if ( 'error' === state.status ) {
				BackupEase.stopProgressStream();
				BackupEase.stopTimer();
				BackupEase.showNotice( 'error', state.error || BackupEaseAjaxObj.i18n.backupFailed );
				$container.addClass( 'backupease-progress-error' );
				$container.find( '.be-cancel-btn' ).hide();
				if ( BackupEase.activeStartButton ) {
					BackupEase.activeStartButton.prop( 'disabled', false );
					if ( '#backup-progress' === BackupEase.progressContainer ) {
						BackupEase.activeStartButton.find( '.be-btn-label' ).text( BackupEaseAjaxObj.i18n.startBackup || 'Start Backup' );
					}
				}
			}
		},

		/**
		 * Update the Dashboard tab's lightweight "backup in progress" indicator.
		 *
		 * Independent of BackupEase.progressContainer so it stays in sync no
		 * matter which tab-specific bar (manual or scheduled) is actually
		 * driving the current update.
		 */
		updateDashboardProgress: function( state ) {
			const $dashboard = $( '#dashboard-progress' );
			if ( ! $dashboard.length ) {
				return;
			}

			if ( 'complete' === state.status || 'error' === state.status ) {
				$dashboard.hide();
				return;
			}

			const isScheduled  = 'scheduled' === state.trigger;
			const scheduleName = isScheduled ? BackupEase.getScheduleName( state.schedule_id ) : '';
			const progress     = Math.round( state.progress || 0 );

			$dashboard.find( '.pct' ).text( progress + '%' );
			$dashboard.find( '.progress-bar-fill' ).css( 'width', progress + '%' );

			$( '#dashboard-progress-status' ).text( scheduleName
				? ( BackupEaseAjaxObj.i18n.runningSchedule || 'Running:' ) + ' ' + scheduleName
				: ( BackupEaseAjaxObj.i18n.runningBackup || 'Running backup...' )
			);

			$( '#dashboard-progress-badge-scheduled' ).toggle( isScheduled );
			$( '#dashboard-progress-badge-manual' ).toggle( ! isScheduled );
			$( '#dashboard-progress-view-btn' ).data( 'tab', isScheduled ? 'scheduled-backups' : 'manual-backup' );

			$dashboard.show();
		},

		/**
		 * Reset a progress bar container back to its initial empty state.
		 *
		 * @param {string} containerId CSS selector for the progress-wrap element.
		 * @return {void}
		 */
		resetProgressBar: function( containerId ) {
			const $c = $( containerId );
			$c.removeClass( 'backupease-progress-complete backupease-progress-error' );
			$c.find( '.pct' ).text( '0%' );
			$c.find( '.progress-bar-fill' ).css( 'width', '0%' );
			$c.find( '.progress-log' ).empty();
			$( '#dashboard-progress-log' ).empty();
			// Clear the duplicate-phase guard so a new run logs its first phase.
			BackupEase._lastProgressMsg = null;
			// Clear the emit-once guards for the database manifest/completion log lines.
			BackupEase._dbManifestLogged = false;
			BackupEase._dbDoneLogged     = false;
			// Clear the per-destination upload guards.
			BackupEase._uploadsLogged = {};
			BackupEase._failuresLogged = {};
		},

		_logUploadFailures: function( state ) {
			if ( ! BackupEase._failuresLogged ) {
				BackupEase._failuresLogged = {};
			}

			if ( ! Array.isArray( state.failed_destinations ) ) {
				return;
			}

			// Destinations the pre-flight dropped are in this list from the very start, but
			// their turn comes with the upload queue, after the backup itself is built. Show
			// them then, in queue order, not before the export has even begun.
			const uploadStage = !! state.upload_started || 'complete' === state.status;

			if ( ! uploadStage ) {
				return;
			}

			state.failed_destinations.forEach( function( slug ) {
				if ( 'local' === slug || BackupEase._failuresLogged[ slug ] ) {
					return;
				}

				// Some reasons arrive HTML-escaped (esc_html__), and .text() would show the entities.
				const raw   = state[ slug + '_error' ] ? String( state[ slug + '_error' ] ) : '';
				const label = BackupEase.providerLabel( slug );
				const why   = raw ? ': ' + $( '<textarea>' ).html( raw ).val() : '';

				BackupEase._failuresLogged[ slug ] = true;

				// Every enabled destination appears in the log, even one that failed before
				// any poll saw its "Uploading to" phase.
				const starting = ( BackupEaseAjaxObj.i18n.uploadingTo || 'Uploading to' ) + ' ' + label + '...';
				const seen     = $( BackupEase.progressContainer ).find( '.progress-log .msg' ).filter( function() {
					return 0 === $( this ).text().indexOf( starting );
				} ).length > 0;

				if ( ! seen ) {
					BackupEase._appendLogLine( starting, '', state.last_updated_at || null );
				}
				BackupEase._appendLogLine( BackupEase.t( 'uploadToFailed', 'Upload to %1$s failed', label ) + why, 'err', state.last_updated_at || null );
			} );
		},


		/**
		 * Emit one log line per completed upload destination, at most once each.
		 *
		 * The phase string cannot be relied on here: FTP and SFTP send a file in a
		 * single blocking call, so a small backup can start and finish its transfer
		 * between two progress polls and the client never sees the phase at all. The
		 * uploads_complete array persists in the state file for the rest of the run,
		 * so whichever poll arrives first still finds it.
		 *
		 * Failures are logged by _logUploadFailures(). Local
		 * storage is skipped - it is not a transfer, and the engine already describes
		 * it in its own phase.
		 *
		 * @param {Object} state Current backup state.
		 * @return {void}
		 */
		_logUploadOutcomes: function( state ) {
			if ( ! BackupEase._uploadsLogged ) {
				BackupEase._uploadsLogged = {};
			}

			if ( ! Array.isArray( state.uploads_complete ) ) {
				return;
			}

			state.uploads_complete.forEach( function( slug ) {
				if ( 'local' === slug || BackupEase._uploadsLogged[ slug ] ) {
					return;
				}

				const msg = ( BackupEaseAjaxObj.i18n.uploadedTo || 'Uploaded to' ) + ' ' + BackupEase.providerLabel( slug );
				BackupEase._uploadsLogged[ slug ] = msg;
				BackupEase._appendLogLine( msg, 'ok', state.last_updated_at || null );
			} );
		},

		/**
		 * Is this phase the bare generic "Exporting database" label?
		 *
		 * @param {string} msg Candidate log message.
		 * @return {boolean} True for the generic label, with or without an ellipsis.
		 */
		_isGenericDbPhase: function( msg ) {
			const label = BackupEaseAjaxObj.i18n.exportingDatabase || 'Exporting database';

			// Only the bare label (with or without a trailing ellipsis) is generic.
			return msg.replace( /(\u2026|\.\.\.)\s*$/, '' ).trim() === label;
		},

		/**
		 * Whether a phase line only restates an upload to a destination already logged as failed.
		 *
		 * A poll can see the "Uploading to X..." phase after the failure was saved, and the
		 * red line already covers it.
		 *
		 * @param {string} msg Phase text.
		 * @return {boolean}
		 */
		_isFailedUploadPhase: function( msg ) {
			const failed = BackupEase._failuresLogged || {};

			return Object.keys( failed ).some( function( slug ) {
				return 0 === msg.indexOf( ( BackupEaseAjaxObj.i18n.uploadingTo || 'Uploading to' ) + ' ' + BackupEase.providerLabel( slug ) );
			} );
		},

		/**
		 * Has this phase already been logged as an upload outcome?
		 *
		 * The engine writes the same wording into the phase as _logUploadOutcomes()
		 * emits, so without this the destination would be logged twice - once from
		 * the durable array and once from the phase, the second copy carrying a file
		 * counter that makes it look like a separate event.
		 *
		 * @param {string} msg Candidate log message.
		 * @return {boolean} True when an equivalent line is already on screen.
		 */
		_isLoggedUploadOutcome: function( msg ) {
			const logged = BackupEase._uploadsLogged || {};

			return Object.keys( logged ).some( function( slug ) {
				return 0 === msg.indexOf( logged[ slug ] );
			} );
		},

		/**
		 * Append a single log line to the active progress container.
		 *
		 * @param {string} msg Message text.
		 * @param {string} cls Optional modifier class: 'ok', 'warn', 'err'.
		 * @return {void}
		 */
		_appendLogLine: function( msg, cls, serverTs ) {
			const ts = serverTs
				? new Date( serverTs * 1000 ).toLocaleTimeString( 'en-US', { hour12: false } )
				: new Date().toLocaleTimeString( 'en-US', { hour12: false } );

			const buildLine = function() {
				const $line = $( '<div class="log-line">' )
					.append( $( '<span class="ts">' ).text( ts ) )
					.append( $( '<span class="msg">' ).text( msg ) );
				if ( cls ) {
					$line.addClass( cls );
				}
				return $line;
			};

			const appendTo = function( $log ) {
				if ( ! $log.length ) {
					return;
				}
				$log.append( buildLine() );
				$log[ 0 ].scrollTop = $log[ 0 ].scrollHeight;
			};

			appendTo( $( BackupEase.progressContainer ).find( '.progress-log' ) );

			// Mirror every line into the Dashboard indicator's own log too, so it
			// reads the same as the tab-specific card regardless of which one is
			// actually driving the update (BackupEase.progressContainer) - unless
			// the dashboard indicator *is* the active container, which would
			// double-append the same line into the same element.
			if ( '#dashboard-progress' !== BackupEase.progressContainer ) {
				appendTo( $( '#dashboard-progress-log' ) );
			}
		},
		
		/**
		 * Format bytes to human-readable size
		 */
		formatBytes: function( bytes ) {
			if ( bytes === 0 ) {
				return '0 B';
			}
			const k = 1024;
			const sizes = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
			const i = Math.floor( Math.log( bytes ) / Math.log( k ) );
			return Math.round( ( bytes / Math.pow( k, i ) ) * 100 ) / 100 + ' ' + sizes[ i ];
		},
		
		/**
		 * Bind event handlers for recent backups table
		 */
		bindRecentBackupsEvents: function( $section ) {
			// .backupease-delete-from-provider and .backupease-retry-upload are bound
			// once, delegated on document, in bindEvents(). Re-binding them here as
			// well made every click after a table refresh fire twice - two loopback
			// workers for one upload.
			$section.find( '.backupease-page-btn' ).off( 'click' ).on( 'click', function() {
				const page = parseInt( $( this ).data( 'page' ), 10 );
				if ( ! isNaN( page ) ) {
					BackupEase.refreshRecentBackups( page );
				}
			} );
		},
		
		/**
		 * Handle per-page dropdown change
		 */
		handleBackupsPerPageChange: function() {
			const perPage = parseInt( $( '#backups-per-page-select' ).val(), 10 );
			if ( ! isNaN( perPage ) ) {
				BackupEase.currentBackupsPerPage = perPage;
				// Reset to page 1 when changing per_page
				BackupEase.currentBackupsPage = 1;
				BackupEase.refreshRecentBackups( 1 );
			}
		},
		
		/**
		 * Tick or untick every backup row on the page.
		 */
		toggleSelectAllBackups: function( e ) {
			const $table = $( e.currentTarget ).closest( 'table' );
			$table.find( '.backupease-select-row' ).prop( 'checked', e.currentTarget.checked );
			BackupEase.updateBulkSelection( { currentTarget: e.currentTarget } );
		},

		/**
		 * Keep the Delete selected button and the select all box in step with the ticks.
		 */
		updateBulkSelection: function( e ) {
			const $container = $( e.currentTarget ).closest( '#backupease-recent-backups-container' );
			const $rows      = $container.find( '.backupease-select-row' );
			const count      = $rows.filter( ':checked' ).length;
			$container.find( '.backupease-select-all' ).prop( { checked: count > 0 && count === $rows.length, indeterminate: count > 0 && count < $rows.length } );
			$container.find( '.backupease-delete-selected' ).prop( 'disabled', 0 === count );
			$container.find( '.backupease-selected-count' ).text( count ? '(' + count + ')' : '' );
		},

		/**
		 * Delete the ticked backups after one confirmation.
		 */
		deleteSelectedBackups: function( e ) {
			e.preventDefault();
			const $container = $( e.currentTarget ).closest( '#backupease-recent-backups-container' );
			const ids        = $container.find( '.backupease-select-row:checked' ).map( function() {
				return this.value;
			} ).get();

			if ( ! ids.length ) {
				return;
			}

			const confirmText = BackupEase.t( 'confirmDeleteSelected', 'Delete %d selected backups from all storage locations? This action cannot be undone.' ).replace( '%d', ids.length );

			// Send the ids in small groups so one request never runs out of time.
			let deleted = 0;
			let failed  = 0;
			const finish = function( errorMsg ) {
				if ( errorMsg ) {
					BackupEase.showNotice( 'error', errorMsg );
				}
				if ( deleted || failed ) {
					const msg = BackupEase.t( 'bulkDeleteDone', '%1$d backups deleted, %2$d failed.' ).replace( '%1$d', deleted ).replace( '%2$d', failed );
					BackupEase.showNotice( failed ? 'error' : 'success', msg );
				}
				BackupEase.refreshRecentBackups();
			};
			const sendNext = function() {
				const chunk = ids.splice( 0, 10 );
				if ( ! chunk.length ) {
					finish();
					return;
				}
				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action:     'backupease_delete_backups_bulk',
						security:   BackupEaseAjaxObj.security.deleteBackup,
						backup_ids: chunk,
					},
					success: function( response ) {
						if ( response.success ) {
							deleted += response.data.deleted;
							failed  += response.data.failed;
							sendNext();
						} else {
							finish( response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError );
						}
					},
					error: function() {
						finish( BackupEaseAjaxObj.i18n.unknownError );
					},
				} );
			};

			BackupEase.confirmAction( confirmText ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}
				$container.find( '.backupease-delete-selected' ).prop( 'disabled', true );
				sendNext();
			} );
		},

		/**
		 * Refresh the Recent Backups table via AJAX after a backup completes.
		 * @param {number} page - Optional page number (defaults to 1)
		 */
		refreshRecentBackups: function( page ) {
			page = page || BackupEase.currentBackupsPage;
			const $section = $( '#backupease-recent-backups-container' );
			if ( ! $section.length ) {
				return;
			}

			// Do not throw away a label being typed: try again shortly.
			if ( $section.find( '.backup-label-input' ).length ) {
				setTimeout( function() {
					BackupEase.refreshRecentBackups( page );
				}, 1500 );
				return;
			}
			
			// Show loading overlay with spinner
			const $loadingOverlay = $( '<div class="backupease-table-loading-overlay">' +
				'<div class="backupease-loading-spinner">' +
				'<span class="spinner is-active"></span>' +
				'</div>' +
				'</div>' );
			$section.append( $loadingOverlay );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_recent_backups',
					security: BackupEaseAjaxObj.security.getRecentBackups,
					page: page,
					per_page: BackupEase.currentBackupsPerPage
				},
				success: function( response ) {
					if ( ! response.success ) {
						$loadingOverlay.remove();
						return;
					}
					if ( response.data.current_page ) {
						BackupEase.currentBackupsPage = response.data.current_page;
					}
					if ( response.data.per_page ) {
						BackupEase.currentBackupsPerPage = response.data.per_page;
					}
					$section.html( response.data.html );
					// Re-bind handlers on the freshly inserted rows
					BackupEase.bindRecentBackupsEvents( $section );

					// The set of backups just changed, so keep the restore tab in step.
					if ( $( '#backupease-restore-list' ).length ) {
						BackupEase.loadRestorePoints( true );
					}
				},
				error: function() {
					$loadingOverlay.remove();
				},
				complete: function() {
					$loadingOverlay.remove();
				}
			} );
		},
		
		/**
		 * Load database and files sizes
		 */
		loadDashboardSizes: function() {
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_sizes',
					security: BackupEaseAjaxObj.security.getSizes
				},
				success: function( response ) {
					if ( response.success && response.data ) {
						$( '#database-size' ).html( response.data.database_size );
						$( '#files-size' ).html( response.data.files_size );
						BackupEase.applySizesToSummary( response.data.database_size, response.data.files_size );
					}
					else {
						$( '#database-size' ).html( BackupEaseAjaxObj.i18n.unknownError );
						$( '#files-size' ).html( BackupEaseAjaxObj.i18n.unknownError );
					}
				},
				error: function() {
					$( '#database-size' ).html( BackupEase.t( 'error', 'Error' ) );
					$( '#files-size' ).html( BackupEase.t( 'error', 'Error' ) );
				}
			} );
		},

		/**
		 * Parse a formatted size string like "74.26 MB" into MB.
		 *
		 * @param {string} formatted The human-readable size string.
		 * @return {number} Size in megabytes.
		 */
		parseSizeToMB: function( formatted ) {
			if ( ! formatted ) {
				return 0;
			}
			const match = String( formatted ).match( /([\d.]+)\s*(KB|MB|GB|TB|B)/i );
			if ( ! match ) {
				return 0;
			}
			const value = parseFloat( match[ 1 ] );
			const unit = match[ 2 ].toUpperCase();
			if ( 'GB' === unit ) {
				return value * 1024;
			}
			if ( 'TB' === unit ) {
				return value * 1024 * 1024;
			}
			if ( 'KB' === unit ) {
				return value / 1024;
			}
			if ( 'B' === unit ) {
				return value / ( 1024 * 1024 );
			}
			return value;
		},

		/**
		 * Apply size strings to the Backup Summary card and refresh the estimate.
		 *
		 * @param {string} dbFormatted    Database size string (e.g. "74.26 MB").
		 * @param {string} filesFormatted Files size string.
		 * @return {void}
		 */
		applySizesToSummary: function( dbFormatted, filesFormatted ) {
			const $dbSummary = $( '#summary-db-size' );
			const $filesSummary = $( '#summary-files-size' );
			if ( $dbSummary.length ) {
				$dbSummary.text( dbFormatted ).attr( 'data-mb', BackupEase.parseSizeToMB( dbFormatted ) );
			}
			if ( $filesSummary.length ) {
				$filesSummary.text( filesFormatted ).attr( 'data-mb', BackupEase.parseSizeToMB( filesFormatted ) );
			}
			BackupEase.updateBackupSummary();
		},

		/**
		 * Handle Backup Type card click. Maps card type to hidden DB/Files checkboxes.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		handleTypeCardClick: function( e ) {
			const $card = $( e.currentTarget );
			const type = $card.data( 'type' );
			$( '.type-card[data-type]' ).removeClass( 'selected' );
			$card.addClass( 'selected' );
			const wantDB = ( 'full' === type || 'db' === type );
			const wantFiles = ( 'full' === type || 'files' === type );
			$( '#backup-database' ).prop( 'checked', wantDB ).trigger( 'change' );
			$( '#backup-files' ).prop( 'checked', wantFiles ).trigger( 'change' );
			BackupEase.updateBackupSummary();
			BackupEase.toggleExclTabsForType( type );
		},

		/**
		 * Show/hide exclusion tabs based on selected backup type and switch
		 * to the remaining tab when the active one is hidden.
		 *
		 * @param {string} type Backup type ('full', 'db', or 'files').
		 * @return {void}
		 */
		toggleExclTabsForType: function( type ) {
			const $filesTab  = $( '.excl-tab[data-excl-tab="files"]' );
			const $tablesTab = $( '.excl-tab[data-excl-tab="tables"]' );

			if ( 'db' === type ) {
				$filesTab.hide();
				$tablesTab.show().trigger( 'click' );
			}
			else if ( 'files' === type ) {
				$tablesTab.hide();
				$filesTab.show().trigger( 'click' );
			}
			else {
				$filesTab.show();
				$tablesTab.show();
				$filesTab.trigger( 'click' );
			}
		},

		/**
		 * Handle Storage Destination card click. Toggles hidden checkbox + selected class.
		 * Special-cases the Google Drive "needs-setup" state (shows a "not connected" notice).
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		handleStorageCardClick: function( e ) {
			// Ignore clicks coming from inputs or buttons inside the card.
			if ( $( e.target ).closest( 'input, button' ).length ) {
				return;
			}
			const $card = $( e.currentTarget );

			// Schedule-form storage cards: simple toggle, no manual-backup side-effects.
			if ( $card.closest( '.new-schedule-panel' ).length ) {
				const $cbSched = $card.find( 'input[type="checkbox"]' );
				if ( ! $cbSched.length || $cbSched.prop( 'disabled' ) ) {
					return;
				}
				const nextSched = ! $cbSched.prop( 'checked' );
				$cbSched.prop( 'checked', nextSched ).trigger( 'change' );
				$card.toggleClass( 'selected', nextSched );
				return;
			}

			// Settings panel storage cards: simple toggle, no manual-backup side-effects.
			if ( $card.closest( '#settings-panel-storage' ).length ) {
				const $cbSettings = $card.find( 'input[type="checkbox"]' );
				if ( ! $cbSettings.length || $cbSettings.prop( 'disabled' ) ) {
					return;
				}
				const nextSettings = ! $cbSettings.prop( 'checked' );
				$cbSettings.prop( 'checked', nextSettings ).trigger( 'change' );
				$card.toggleClass( 'selected', nextSettings );
				return;
			}

			const storage = $card.data( 'storage' );
			if ( 'googledrive' === storage && $card.hasClass( 'needs-setup' ) ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'gdNotConnected', 'Google Drive is not connected yet. Set it up in Settings, Storage, then come back.' ) );
				return;
			}
			const $cb = $card.find( 'input[type="checkbox"]' );
			if ( ! $cb.length || $cb.prop( 'disabled' ) ) {
				return;
			}
			const next = ! $cb.prop( 'checked' );
			$cb.prop( 'checked', next ).trigger( 'change' );
			$card.toggleClass( 'selected', next );
			BackupEase.updateBackupSummary();
		},

		/**
		 * Handle Exclusions tab switch (Files & Folders / Database Tables).
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		handleExclTabClick: function( e ) {
			const $tab = $( e.currentTarget );
			// The per-schedule exclusions picker (#backupease-schedule-exclusions-section)
			// has its own scoped click handler. Bail here so this manual-tab handler does
			// not clobber the schedule picker's pane visibility via global selectors.
			if ( $tab.closest( '#backupease-schedule-exclusions-section' ).length ) {
				return;
			}
			const target = $tab.data( 'exclTab' );
			// Scope all DOM mutations to the manual exclusions card so they cannot leak
			// into the schedule picker (which lives in a different .form-card).
			const $scope = $tab.closest( '.pwp-form-card' );
			$scope.find( '.excl-tab' ).removeClass( 'active' );
			$tab.addClass( 'active' );
			$scope.find( '.excl-pane' ).removeClass( 'active' ).hide();
			$scope.find( '#exclusions-' + target + '-section' ).addClass( 'active' ).show();
			// Lazy-load file tree on first reveal.
			if ( 'files' === target && $( '#file-tree-browser ul' ).length === 0 ) {
				BackupEase.loadFileTree();
			}
		},

		/**
		 * Update the Backup Summary sidebar based on current selections.
		 *
		 * @return {void}
		 */
		updateBackupSummary: function() {
			const type = $( '.type-card[data-type].selected' ).data( 'type' ) || 'full';
			const typeLabels = { full: BackupEase.t( 'typeFull', 'Full Backup' ), db: BackupEase.t( 'typeDb', 'Database Only' ), files: BackupEase.t( 'typeFiles', 'Files Only' ) };
			$( '#summary-type' ).text( typeLabels[ type ] || BackupEase.t( 'typeFull', 'Full Backup' ) );

			const dbMB = parseFloat( $( '#summary-db-size' ).attr( 'data-mb' ) ) || 0;
			const filesMB = parseFloat( $( '#summary-files-size' ).attr( 'data-mb' ) ) || 0;
			let est = 0;
			if ( 'full' === type ) {
				est = dbMB + filesMB;
			}
			else if ( 'db' === type ) {
				est = dbMB;
			}
			else {
				est = filesMB;
			}
			$( '#summary-estimated' ).text( est > 0 ? '~' + est.toFixed( est < 10 ? 2 : 0 ) + ' MB' : '\u2014' );

			// Scope to the Manual Backup storage grid only. The Schedule and Settings
			// tabs render their own .storage-card.selected "Local Server" cards in the
			// same DOM, so an unscoped selector would list the destination 3 times.
			const dests = $( '#backupease-manual-storage-grid .storage-card.selected .storage-card-label' ).map( function() {
				return $( this ).text().trim();
			} ).get();
			$( '#summary-destination' ).text( dests.length ? dests.join( ', ' ) : '\u2014' );
		},
		
		/**
		 * Show admin notice
		 */
		showNotice: function( type, message, persistent ) {
			const $notice = $( '<div class="notice notice-' + type + ' is-dismissible"><p></p></div>' );
			$notice.find( 'p' ).text( message );

			// Remove existing notices from bottom container (except persistent errors)
			$( '#backupease-notices-container .notice:not(.persistent-error)' ).remove();

			// Mark as persistent if it's an error
			if ( type === 'error' && persistent !== false ) {
				$notice.addClass( 'persistent-error' );
			}

			// Add new notice to bottom container
			const $container = $( '#backupease-notices-container' );
			if ( $container.length ) {
				$notice.appendTo( $container );
			}
			else {
				$( '.backupease-dashboard' ).append( $notice );
			}

			// Auto-dismiss based on type and persistence
			let dismissDelay = 5000; // Default 5 seconds

			if ( type === 'error' ) {
				if ( persistent !== false ) {
					dismissDelay = 30000; // Errors stay for 30 seconds
				}
				else {
					dismissDelay = 15000; // Non-persistent errors stay for 15 seconds
				}
			}
			else if ( type === 'warning' ) {
				dismissDelay = 10000; // Warnings stay for 10 seconds
			}

			setTimeout( function() {
				$notice.fadeOut( function() {
					$( this ).remove();
				} );
			}, dismissDelay );

			// Make dismissible
			$( document ).trigger( 'wp-updates-notice-added' );
		},
		
		/**
		 * Load file tree from server
		 */
		loadFileTree: function( path, $container ) {
			const targetPath = path || BackupEaseAjaxObj.abspath;
			const $target = $container || $( '#file-tree-browser' );
			
			// Find the parent tree item (for spinner removal and icon change)
			const $parentItem = $target.parent().find( '> .backupease-tree-item' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_file_tree',
					security: BackupEaseAjaxObj.security.getFileTree,
					path: targetPath
				},
				success: function( response ) {
					// Remove spinner
					$parentItem.find( '.spinner' ).remove();
					
					if ( response.success && response.data ) {
						BackupEase.renderTree( response.data, $target );
						
						// Change folder icon to open if there are children
						if ( response.data && response.data.length > 0 ) {
							$parentItem.addClass( 'is-open' );
						}
					}
					else {
						$target.html( '<p class="backupease-empty-state">' + BackupEase.t( 'loadTreeFailed', 'Failed to load directory tree' ) + '</p>' );
					}
				},
				error: function() {
					// Remove spinner
					$parentItem.find( '.spinner' ).remove();
					$target.html( '<p class="backupease-empty-state">' + BackupEase.t( 'loadTreeFailed', 'Failed to load directory tree' ) + '</p>' );
				}
			} );
		},
		
		/**
		 * Render tree structure
		 */
		renderTree: function( items, $container ) {
			if ( ! items || items.length === 0 ) {
				$container.html( '<p class="backupease-empty-state">' + BackupEase.t( 'noItems', 'No items found' ) + '</p>' );
				return;
			}
			
			const $ul = $( '<ul></ul>' );
			
			items.forEach( function( item ) {
				const $li = $( '<li></li>' );
				const $item = $( '<div class="backupease-tree-item"></div>' );
				const isFolder = item.type === 'folder';
				
				// Add expand/collapse icon (only for folders)
				if ( isFolder ) {
					$item.append( '<span class="dashicons dashicons-arrow-right"></span>' );
				}
				else {
					// Add spacer for files to align with folders
					$item.append( '<span class="dashicons" style="visibility: hidden;"></span>' );
				}
				
				// Add checkbox for both folders and files
				const $checkbox = $( '<input type="checkbox" />' );
				$checkbox.attr( 'data-path', item.path );
				$item.append( $checkbox );
				
				// Add icon based on type
				if ( isFolder ) {
					$item.append( ICON_ARCHIVE );
				}
				else {
					$item.append( ICON_FILES );
				}
				
				// Add item name
				$item.append( $( '<span class="folder-name"></span>' ).text( item.text ) );
				
				// Store path data
				$item.attr( 'data-path', item.path );
				$item.attr( 'data-type', item.type );
				$item.attr( 'data-expanded', 'false' );
				
				// Add class for files (non-clickable)
				if ( ! isFolder ) {
					$item.addClass( 'backupease-tree-file' );
				}
				
				$li.append( $item );
				$ul.append( $li );
			} );
			
			$container.html( $ul );
		},
		
		/**
		 * Toggle tree item (expand/collapse)
		 */
		toggleTreeItem: function( e ) {
			const $item = $( e.currentTarget );
			const $target = $( e.target );
			
			// Don't toggle if clicking checkbox
			if ( $target.is( 'input[type="checkbox"]' ) ) {
				return;
			}
			
			// Don't toggle if it's a file (only folders are expandable)
			const itemType = $item.attr( 'data-type' );
			if ( itemType === 'file' ) {
				return;
			}
			
			const path = $item.attr( 'data-path' );
			const isExpanded = $item.attr( 'data-expanded' ) === 'true';
			
			if ( isExpanded ) {
				// Collapse
				$item.removeClass( 'is-expanded' );
				$item.attr( 'data-expanded', 'false' );
				$item.parent().find( '> .backupease-tree-children' ).remove();
				$item.removeClass( 'is-open' );
				$item.find( '.dashicons' ).first().removeClass( 'dashicons-arrow-down' ).addClass( 'dashicons-arrow-right' );
			}
			else {
				// Expand
				$item.addClass( 'is-expanded' );
				$item.attr( 'data-expanded', 'true' );
				$item.find( '.dashicons' ).first().removeClass( 'dashicons-arrow-right' ).addClass( 'dashicons-arrow-down' );
				
				// Show spinner next to folder name
				const $spinner = $( '<span class="spinner is-active" style="float: none; margin: 0 0 0 8px;"></span>' );
				$item.find( '.folder-name' ).after( $spinner );
				
				// Load children
				const $childContainer = $( '<div class="backupease-tree-children"></div>' );
				$item.parent().append( $childContainer );
				
				BackupEase.loadFileTree( path, $childContainer );
			}
		},
		
		/**
		 * Add the suggested cache / log / temp paths to an exclusions list.
		 * Which list is named by the button's data-target; the paths come from
		 * the server (only folders this site has). Nothing is saved here: the
		 * list is read when the backup or schedule is saved, like any other
		 * exclusion.
		 */
		addSuggestedExclusions: function( e ) {
			e.preventDefault();

			const $btn = $( e.currentTarget );
			const $excludedList = $( $btn.attr( 'data-target' ) );
			let paths = [];
			try {
				paths = JSON.parse( $btn.attr( 'data-paths' ) || '[]' );
			} catch ( err ) {
				paths = [];
			}
			if ( ! $excludedList.length || ! Array.isArray( paths ) ) {
				return;
			}

			$excludedList.find( '.backupease-empty-state' ).remove();

			let added = 0;
			paths.forEach( function( path ) {
				if ( 'string' !== typeof path || BackupEase._hasDataValue( $excludedList, 'data-path', path ) ) {
					return;
				}
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-path', path );
				$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
				$item.append( ICON_ARCHIVE );
				$item.append( $( '<span class="exclusion-path"></span>' ).text( path ) );
				$excludedList.append( $item );
				added++;
			} );

			if ( 0 === added ) {
				BackupEase.showNotice( 'info', BackupEase.t( 'suggestedAlreadyAdded', 'The suggested exclusions are already in the list.' ) );
				return;
			}
			BackupEase.showNotice( 'success', BackupEase.t( 'foldersMoved', '%1$d folder(s) moved to excluded paths.', added ) );
		},

		/**
		 * Add a name pattern (*.log, node_modules) to an exclusions list.
		 * A name without * is stored under a leading ** folder so the server
		 * matches it at any depth; a single name without * would otherwise be
		 * a site-root path, as tree picks of top-level folders are. Nothing is
		 * saved here.
		 */
		addPatternExclusion: function( e ) {
			e.preventDefault();

			const $btn = $( e.currentTarget );
			const $input = $btn.siblings( '.backupease-pattern-input' );
			const $excludedList = $( $btn.attr( 'data-target' ) );
			const name = String( $input.val() || '' ).trim().replace( /^[\/\\]+|[\/\\]+$/g, '' ).replace( /^\*\*\//, '' );

			if ( ! $excludedList.length || '' === name ) {
				return;
			}
			if ( /[\/\\]/.test( name ) || -1 !== name.indexOf( '..' ) || '' === name.replace( /\*/g, '' ) ) {
				BackupEase.showNotice( 'error', $btn.attr( 'data-error' ) );
				return;
			}

			const path = -1 === name.indexOf( '*' ) ? '**/' + name : name;
			$input.val( '' );
			if ( BackupEase._hasDataValue( $excludedList, 'data-path', path ) ) {
				return;
			}

			$excludedList.find( '.backupease-empty-state' ).remove();
			const $item = $( '<div class="backupease-excluded-item"></div>' );
			$item.attr( 'data-path', path );
			$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
			$item.append( ICON_ARCHIVE );
			$item.append( $( '<span class="exclusion-path"></span>' ).text( path ) );
			$excludedList.append( $item );
		},

		/**
		 * Exclude selected folders
		 */
		moveFilesRight: function( e ) {
			e.preventDefault();
			
			const $checkedBoxes = $( '#file-tree-browser input[type="checkbox"]:checked' );
			
			if ( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectFolderExclude', 'Please select at least one folder to exclude' ) );
				return;
			}
			
			const $excludedList = $( '#excluded-paths-list' );
			
			// Remove empty state if exists
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const path = $( this ).attr( 'data-path' );
				const relativePath = BackupEase._toRelativePath( path );
				
				// Check if already excluded
				if ( BackupEase._hasDataValue( $excludedList, 'data-path', relativePath ) ) {
					return;
				}
				
				// Add to excluded list
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-path', relativePath );
				$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
				$item.append( ICON_ARCHIVE );
				$item.append( $( '<span class="exclusion-path"></span>' ).text( relativePath ) );
				
				$excludedList.append( $item );
				
				// Uncheck the checkbox
				$( this ).prop( 'checked', false );
			} );
			
			// Manual exclusions are per-run only - NOT saved to global settings.
			// They are collected from this list and sent with the Start Backup
			// request; the list resets to defaults on the next page load.
			BackupEase.showNotice( 'success', BackupEase.t( 'foldersMoved', '%1$d folder(s) moved to excluded paths.', $checkedBoxes.length ) );
		},
		
		/**
		 * Save exclusions
		 */
		moveFilesLeft: function( e ) {
			e.preventDefault();
			
			const $checkedItems = $( '#excluded-paths-list input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );
			
			if ( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectItemRemove', 'Please select at least one item to remove' ) );
				return;
			}
			
			$checkedItems.remove();
			
			if ( $( '#excluded-paths-list .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-paths-list' ).html( '<p class="backupease-empty-state">' + BackupEase.t( 'noExclusions', 'No exclusions configured' ) + '</p>' );
			}

			// Per-run only: nothing is persisted. The remaining items are read
			// from this list when Start Backup is clicked.
		},

		/**
		 * Exclude selected folders (scheduled panel)
		 */
		moveFilesRightScheduled: function( e ) {
			e.preventDefault();
			
			const $checkedBoxes = $( '#file-tree-browser-schedule input[type="checkbox"]:checked' );
			
			if ( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectFolderExclude', 'Please select at least one folder to exclude' ) );
				return;
			}
			
			const $excludedList = $( '#excluded-paths-list-schedule' );
			
			// Remove empty state if exists
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const path = $( this ).attr( 'data-path' );
				const relativePath = BackupEase._toRelativePath( path );
				
				// Check if already excluded
				if ( BackupEase._hasDataValue( $excludedList, 'data-path', relativePath ) ) {
					return;
				}
				
				// Add to excluded list
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-path', relativePath );
				$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
				$item.append( ICON_ARCHIVE );
				$item.append( $( '<span class="exclusion-path"></span>' ).text( relativePath ) );
				
				$excludedList.append( $item );
				
				// Uncheck the checkbox
				$( this ).prop( 'checked', false );
			} );
			
			// Picker holds state in the DOM until the schedule form is submitted -
			// no auto-save here (mirrors the form-submit semantics rather than the
			// global-settings auto-save on the Manual tab).
			BackupEase.showNotice( 'success', BackupEase.t( 'foldersMoved', '%1$d folder(s) moved to excluded paths.', $checkedBoxes.length ) );
		},

		/**
		 * Schedule-form file exclusions: remove selected paths.
		 *
		 * Picker holds state in the DOM until the schedule form is submitted; no auto-save.
		 */
		moveFilesLeftScheduled: function( e ) {
			e.preventDefault();

			const $checkedItems = $( '#excluded-paths-list-schedule input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );

			if ( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectItemRemove', 'Please select at least one item to remove' ) );
				return;
			}

			$checkedItems.remove();

			if ( $( '#excluded-paths-list-schedule .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-paths-list-schedule' ).html( '<p class="backupease-empty-state">' + BackupEase.t( 'noExclusions', 'No exclusions configured' ) + '</p>' );
			}
		},
		
		/**
		 * Schedule backup
		 */
		/**
		 * Open the form for creating a new schedule.
		 */
		newSchedule: function( e ) {
			e.preventDefault();

			const $btn = $( '#backupease-new-schedule-btn' );
			if ( $btn.is( ':disabled' ) ) {
				return;
			}

			BackupEase._resetScheduleForm();
			$( '#backupease-schedule-form-title' ).text( BackupEase.t( 'addSchedule', 'Add New Schedule' ) );
			$( '.be-submit-label' ).text( BackupEase.t( 'saveSchedule', 'Save Schedule' ) );
			BackupEase._showScheduleForm();
		},

		/**
		 * Cancel the form and hide it.
		 */
		cancelScheduleForm: function( e ) {
			if ( e ) {
				e.preventDefault();
			}
			$( '#backupease-schedule-form-section' ).attr( 'hidden', 'hidden' ).hide();
			BackupEase._resetScheduleForm();
		},

		/**
		 * Frequency dropdown inside the schedule form. Day of Week is disabled
		 * when frequency is daily, since it only applies to weekly/monthly runs.
		 */
		handleScheduleFormFrequencyChange: function() {
			const frequency = $( '#backupease-schedule-frequency' ).val();
			const isDaily = 'daily' === frequency || 'twicedaily' === frequency || 'every_12_hours' === frequency;
			const isMonthly = 'monthly' === frequency;
			$( '#backupease-schedule-day-of-week' ).prop( 'disabled', isDaily );
			$( '#backupease-schedule-day-row' ).toggleClass( 'is-disabled', isDaily ).toggle( ! isMonthly );
			$( '#backupease-schedule-day-of-month-row' ).toggle( isMonthly );
			BackupEase._dedupeTwelveHourOption();
		},

		/**
		 * Value of Pro's own "Every 12 hours" option, remembered once it is removed.
		 *
		 * @type {string}
		 */
		_twelveHourProValue: '',

		/**
		 * Pro adds its own "Every 12 hours" option. Keep one option in the dropdown:
		 * the free 'twicedaily' one, with Pro's copy removed. When a frequency is
		 * given (form reset or edit), the kept option takes the saved value if it is
		 * either 12-hour value, otherwise Pro's value when Pro is active, so new Pro
		 * schedules save as before and saved schedules are not changed.
		 *
		 * @param {string} [frequency] Saved frequency, '' for a new schedule. Omit to only remove duplicates.
		 */
		_dedupeTwelveHourOption: function( frequency ) {
			const $select = $( '#backupease-schedule-frequency' );
			let $kept = $select.find( 'option[data-be-twelve-hours]' ).first();
			if ( ! $kept.length ) {
				$kept = $select.find( 'option[value="twicedaily"]' ).first().attr( 'data-be-twelve-hours', '1' );
			}
			if ( ! $kept.length ) {
				return;
			}
			const label = $.trim( $kept.text() );
			$select.find( 'option' ).not( $kept ).filter( function() {
				return 'every_12_hours' === this.value || 'twicedaily' === this.value || ( '' !== label && $.trim( $( this ).text() ) === label );
			} ).each( function() {
				if ( 'twicedaily' !== this.value ) {
					BackupEase._twelveHourProValue = this.value;
				}
			} ).remove();
			if ( undefined === frequency ) {
				return;
			}
			const proValue = BackupEase._twelveHourProValue;
			const isSaved = 'twicedaily' === frequency || ( '' !== proValue && proValue === frequency );
			$kept.val( isSaved ? frequency : ( proValue || 'twicedaily' ) );
		},

		/**
		 * Show the local count / age inputs that the schedule's local retention policy uses.
		 */
		handleScheduleLocalRetentionChange: function() {
			const policy = $( '#backupease-schedule-local-retention-policy' ).val();
			const useCount = 'count' === policy || 'both' === policy;
			const useDays = 'days' === policy || 'both' === policy;

			$( '#backupease-schedule-local-count-row' ).toggle( useCount );
			$( '#backupease-schedule-local-days-row' ).toggle( useDays );
			$( '#backupease-schedule-local-retention-values' ).toggle( useCount || useDays );
		},

		/**
		 * Edit an existing schedule by id (delegated click handler).
		 */
		editSchedule: function( e ) {
			e.preventDefault();
			const id = $( e.currentTarget ).data( 'id' );
			if ( ! id ) {
				return;
			}

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_schedule',
					security: BackupEaseAjaxObj.security.getSchedule,
					id: id
				},
				success: function( response ) {
					if ( response.success && response.data && response.data.schedule ) {
						BackupEase._syncScheduleCard( response.data.schedule );
						BackupEase._populateScheduleForm( response.data.schedule );
						$( '#backupease-schedule-form-title' ).text( BackupEase.t( 'editSchedule', 'Edit Schedule' ) );
						$( '.be-submit-label' ).text( BackupEase.t( 'updateSchedule', 'Update Schedule' ) );
						BackupEase._showScheduleForm();
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
						if ( BackupEase._isScheduleGone( response ) ) {
							BackupEase._removeScheduleCard( id );
						}
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
				}
			} );
		},

		/**
		 * Delete a schedule (delegated click handler).
		 */
		deleteSchedule: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const id = $btn.data( 'id' );
			if ( ! id ) {
				return;
			}

			BackupEase.confirmAction( BackupEase.t( 'confirmDeleteSchedule', 'Are you sure you want to delete this schedule?' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				$btn.prop( 'disabled', true );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_delete_schedule',
						security: BackupEaseAjaxObj.security.deleteSchedule,
						id: id
					},
					success: function( response ) {
						if ( response.success ) {
							BackupEase.showNotice( 'success', response.data.message );
							$( '.schedule-card[data-id="' + id + '"]' ).remove();
							BackupEase._refreshScheduleListState();
						}
						else {
							const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
							BackupEase.showNotice( 'error', message );
							$btn.prop( 'disabled', false );
						}
					},
					error: function() {
						BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
						$btn.prop( 'disabled', false );
					}
				} );
			} );
		},

		/**
		 * Toggle a schedule on/off (delegated click/keydown handler).
		 */
		toggleSchedule: function( e ) {
			// Keyboard guard: only Space (32) or Enter (13) activate the switch.
			if ( 'keydown' === e.type && 13 !== e.which && 32 !== e.which ) {
				return;
			}
			if ( 'keydown' === e.type ) {
				e.preventDefault();
			}

			const $wrap = $( e.currentTarget );
			const $track = $wrap.find( '.toggle-track' );
			const $card = $wrap.closest( '.schedule-card' );
			const id = $wrap.data( 'id' );
			const enabled = ! $track.hasClass( 'on' ); // desired new state

			if ( ! id ) {
				return;
			}

			// Optimistic UI update.
			$track.toggleClass( 'on', enabled );
			$wrap.attr( 'aria-checked', enabled ? 'true' : 'false' );
			$card.toggleClass( 'disabled', ! enabled );

			// Update pill status.
			const $pill = $card.find( '.schedule-name .pwp-pill' );
			const updatePill = function( isEnabled ) {
				$pill
					.removeClass( 'pwp-pill-moss pwp-pill-muted' )
					.addClass( isEnabled ? 'pwp-pill-moss' : 'pwp-pill-muted' )
					.text( isEnabled ? BackupEaseAjaxObj.i18n.scheduleActive : BackupEaseAjaxObj.i18n.schedulePaused );
			};
			updatePill( enabled );

			// Paused at once reads "Next: Not scheduled"; a resumed date waits for the server.
			const $next = $card.find( '.schedule-next-run' );
			const nextHtml = $next.html();
			if ( ! enabled ) {
				BackupEase._setScheduleNextRunText( $next, $next.attr( 'data-paused-label' ) );
			}
			const revertNext = function() {
				$next.html( nextHtml );
			};

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_toggle_schedule',
					security: BackupEaseAjaxObj.security.toggleSchedule,
					id: id,
					enabled: enabled ? '1' : '0'
				},
				success: function( response ) {
					if ( response.success && response.data && response.data.schedule ) {
						BackupEase._syncScheduleCard( response.data.schedule );
						BackupEase.showNotice( 'success', response.data.message || BackupEaseAjaxObj.i18n.unknownError );
					} else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
						if ( BackupEase._isScheduleGone( response ) ) {
							BackupEase._removeScheduleCard( id );
							return;
						}
						// Revert.
						$track.toggleClass( 'on', ! enabled );
						$wrap.attr( 'aria-checked', ! enabled ? 'true' : 'false' );
						$card.toggleClass( 'disabled', enabled );
						updatePill( ! enabled );
						revertNext();
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					// Revert.
					$track.toggleClass( 'on', ! enabled );
					$wrap.attr( 'aria-checked', ! enabled ? 'true' : 'false' );
					$card.toggleClass( 'disabled', enabled );
					updatePill( ! enabled );
					revertNext();
				}
			} );
		},

		/**
		 * Submit handler for the schedule form (create or update).
		 */
		submitScheduleForm: function( e ) {
			e.preventDefault();

			const $form = $( '#backupease-schedule-form' );
			const $button = $( '#backupease-schedule-submit' );
			const originalText = $button.html();

			const id = $( '#backupease-schedule-id' ).val();
			const name = $.trim( $( '#backupease-schedule-name' ).val() || '' );
			const frequency = $( '#backupease-schedule-frequency' ).val();
			const time = $( '#backupease-schedule-time' ).val();
			const dayOfWeek = $( '#backupease-schedule-day-of-week' ).val();
			const dayOfMonth = $( '#backupease-schedule-day-of-month' ).val();
			const backupType = $( '#backupease-schedule-backup-type' ).val() || 'full';
			const includeDb = ( 'full' === backupType ) || ( 'database' === backupType );
			const includeFiles = ( 'full' === backupType ) || ( 'files' === backupType );
			const localPolicy = $( '#backupease-schedule-local-retention-policy' ).val() || 'global';
			const localCountRaw = parseInt( $( '#backupease-schedule-local-retention-count' ).val(), 10 );
			const localCount = isNaN( localCountRaw ) ? 5 : Math.max( 1, Math.min( 100, localCountRaw ) );
			const localDaysRaw = parseInt( $( '#backupease-schedule-local-retention-days' ).val(), 10 );
			const localDays = isNaN( localDaysRaw ) ? 30 : Math.max( 1, Math.min( 365, localDaysRaw ) );

			$( '#backupease-schedule-include-db' ).val( includeDb ? '1' : '0' );
			$( '#backupease-schedule-include-files' ).val( includeFiles ? '1' : '0' );

			const storage = [];
			$form.find( '.backupease-schedule-storage:checked' ).each( function() {
				storage.push( $( this ).val() );
			} );

			if ( ! name ) {
				BackupEase.showNotice( 'error', BackupEase.t( 'scheduleNameRequired', 'Please enter a schedule name' ) );
				return;
			}

			if ( ! time ) {
				BackupEase.showNotice( 'error', BackupEase.t( 'scheduleTimeRequired', 'Please select a time for the backup' ) );
				return;
			}

			if ( ! includeDb && ! includeFiles ) {
				BackupEase.showNotice( 'error', BackupEase.t( 'scheduleOptionRequired', 'Please select at least one backup option (Database or Files)' ) );
				return;
			}

			if ( 0 === storage.length ) {
				BackupEase.showNotice( 'error', BackupEase.t( 'selectStorage', 'Please select at least one storage destination' ) );
				return;
			}

			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> ' + BackupEase.t( 'saving', 'Saving...' ) );

			// Per-schedule exclusions are held in the DOM by the shuttle picker.
			// Serialise them into the payload as arrays - jQuery $.ajax with
			// traditional:false sends them as excluded_files[]=… for the PHP (array) reader.
			const excludedFiles = $( '#excluded-paths-list-schedule .backupease-excluded-item' )
				.map( function() { return $( this ).attr( 'data-path' ); } )
				.get()
				.filter( Boolean );
			const excludedTables = $( '#excluded-tables-list-schedule .backupease-excluded-item' )
				.map( function() { return $( this ).attr( 'data-table' ); } )
				.get()
				.filter( Boolean );

			const isUpdate = !! id;
			const payload = {
				action: isUpdate ? 'backupease_update_schedule' : 'backupease_create_schedule',
				security: isUpdate ? BackupEaseAjaxObj.security.updateSchedule : BackupEaseAjaxObj.security.createSchedule,
				name: name,
				frequency: frequency,
				time: time,
				day_of_week: dayOfWeek,
				day_of_month: dayOfMonth,
				include_db: includeDb ? '1' : '0',
				include_files: includeFiles ? '1' : '0',
				enabled: '1',
				local_retention_policy: localPolicy,
				local_retention_count: String( localCount ),
				local_retention_days: String( localDays ),
				storage_destinations: storage,
				excluded_files: excludedFiles,
				excluded_tables: excludedTables
			};
			if ( isUpdate ) {
				payload.id = id;
			}

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: payload,
				traditional: false,
				success: function( response ) {
					if ( response.success ) {
						BackupEase.showNotice( 'success', response.data.message );
						// Reload to repaint the table from server-rendered markup.
						setTimeout( function() {
							location.reload();
						}, 800 );
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
						$button.prop( 'disabled', false ).html( originalText );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					$button.prop( 'disabled', false ).html( originalText );
				}
			} );
		},

		// ─────────────────────────────────────────────
		// Schedule form internals
		// ─────────────────────────────────────────────

		_showScheduleForm: function() {
			const $section = $( '#backupease-schedule-form-section' );
			$section.removeAttr( 'hidden' ).show();
			BackupEase.handleScheduleFormFrequencyChange();

			// Lazy-mount the file tree the first time the schedule form is shown so
			// the user can use the picker without manually clicking the toggle first.
			// The toggle's own click handler also guards on the same flag.
			if ( ! BackupEase._scheduleTreeLoaded ) {
				BackupEase.loadFileTree( null, $( '#file-tree-browser-schedule' ) );
				BackupEase._scheduleTreeLoaded = true;
			}

			$( 'html, body' ).animate( { scrollTop: $section.offset().top - 40 }, 300 );
		},

		/**
		 * Cached parsed list of all DB tables (from data-all-tables JSON on the section root).
		 * Used by _resetScheduleExclusions() to deterministically rebuild the available pane.
		 */
		_getScheduleAllTables: function() {
			const raw = $( '#backupease-schedule-exclusions-section' ).attr( 'data-all-tables' ) || '[]';
			try {
				const parsed = JSON.parse( raw );
				return Array.isArray( parsed ) ? parsed : [];
			} catch ( err ) {
				return [];
			}
		},

		/**
		 * Wipe the schedule-form exclusions picker back to its empty initial state:
		 * empty paths list, all tables in available column, none excluded.
		 *
		 * @param {boolean} seedDefaults  When true, pre-populates the excluded-paths
		 *                                list with the plugin's default safety paths
		 *                                (wp-content/cache, staging dir, plugin backup
		 *                                folder). Used for the New Schedule flow.
		 */
		_resetScheduleExclusions: function( seedDefaults ) {
			// Defensive: clear any inline display:none / wrong active state on the panes
			// (could have been set by stale state or other handlers) and put the Files
			// pane in front by default. CSS handles the actual show/hide via .active.
			const $section = $( '#backupease-schedule-exclusions-section' );
			$section.find( '.excl-tab' ).removeClass( 'active' );
			$section.find( '.excl-tab[data-excl-tab="files-schedule"]' ).addClass( 'active' );
			$section.find( '.excl-pane' ).removeClass( 'active' ).removeAttr( 'style' );
			$section.find( '#exclusions-files-section-schedule' ).addClass( 'active' );

			$( '#excluded-paths-list-schedule' ).html(
				'<p class="backupease-empty-state">' + BackupEase.t( 'noExclusions', 'No exclusions configured' ) + '</p>'
			);

			const allTables   = BackupEase._getScheduleAllTables();
			const $available  = $( '#available-tables-list-schedule' ).empty();
			$.each( allTables, function( _, tableName ) {
				const $label = $( '<label class="backupease-checkbox-label pwp-checkbox-label"></label>' );
				$label.append( $( '<input type="checkbox" class="exclude-table-checkbox-schedule" />' ).val( tableName ) );
				$label.append( ICON_DATABASE );
				$label.append( $( '<span class="exclusion-path"></span>' ).text( tableName ) );
				$available.append( $label );
			} );
			$( '#excluded-tables-list-schedule' ).html(
				'<p class="backupease-empty-state">' + BackupEase.t( 'noTablesExcluded', 'No tables excluded' ) + '</p>'
			);

			if ( ! seedDefaults ) {
				return;
			}

			const defaults = ( window.BackupEaseAjaxObj && BackupEaseAjaxObj.defaultExclusions ) || [];
			if ( defaults.length > 0 ) {
				const $excludedPaths = $( '#excluded-paths-list-schedule' ).empty();
				$.each( defaults, function( _, relativePath ) {
					const $item = $( '<div class="backupease-excluded-item"></div>' );
					$item.attr( 'data-path', relativePath );
					$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
					$item.append( ICON_ARCHIVE );
					$item.append( $( '<span class="exclusion-path"></span>' ).text( relativePath ) );
					$excludedPaths.append( $item );
				} );
			}
		},

		_resetScheduleForm: function() {
			$( '#backupease-schedule-id' ).val( '' );
			$( '#backupease-schedule-name' ).val( '' );
			BackupEase._dedupeTwelveHourOption( '' );
			$( '#backupease-schedule-frequency' ).val( 'daily' );
			$( '#backupease-schedule-day-of-week' ).val( '1' );
			$( '#backupease-schedule-day-of-month' ).val( '1' );
			$( '#backupease-schedule-time' ).val( '02:00' );
			$( '#backupease-schedule-backup-type' ).val( 'full' );
			$( '#backupease-schedule-include-db' ).val( '1' );
			$( '#backupease-schedule-include-files' ).val( '1' );
			$( '#backupease-schedule-local-retention-policy' ).val( 'global' );
			$( '#backupease-schedule-local-retention-count, #backupease-schedule-local-retention-days' ).each( function() {
				$( this ).val( $( this ).data( 'default' ) );
			} );
			BackupEase.handleScheduleLocalRetentionChange();
			$( '#backupease-schedule-storage-grid .backupease-schedule-storage' ).each( function() {
				const isLocal = ( 'local' === $( this ).val() );
				$( this ).prop( 'checked', isLocal );
				$( this ).closest( '.storage-card' ).toggleClass( 'selected', isLocal );
			} );
			// New schedule: seed the picker with the plugin's default safety exclusions
			// so the user sees up-front which paths will be excluded by default.
			BackupEase._resetScheduleExclusions( true );
			BackupEase.handleScheduleFormFrequencyChange();
		},

		_populateScheduleForm: function( schedule ) {
			// Reset the exclusions picker first so leftover items from a previous edit
			// (or an open Add-Schedule form) cannot leak into the hydrated state. Do NOT
			// seed defaults here - we want to faithfully reflect what was saved for this
			// schedule. The runtime engine still merges defaults in for safety.
			BackupEase._resetScheduleExclusions( false );

			$( '#backupease-schedule-id' ).val( schedule.id || '' );
			$( '#backupease-schedule-name' ).val( schedule.name || '' );
			BackupEase._dedupeTwelveHourOption( schedule.frequency || '' );
			$( '#backupease-schedule-frequency' ).val( schedule.frequency || 'daily' );
			$( '#backupease-schedule-day-of-week' ).val( null !== schedule.day_of_week && undefined !== schedule.day_of_week ? schedule.day_of_week : 1 );
			$( '#backupease-schedule-day-of-month' ).val( schedule.day_of_month || 1 );
			$( '#backupease-schedule-time' ).val( schedule.time || '02:00' );

			const includeDb = !! schedule.include_db;
			const includeFiles = !! schedule.include_files;
			let backupType = 'full';
			if ( includeDb && ! includeFiles ) {
				backupType = 'database';
			} else if ( ! includeDb && includeFiles ) {
				backupType = 'files';
			}
			$( '#backupease-schedule-backup-type' ).val( backupType );
			$( '#backupease-schedule-include-db' ).val( includeDb ? '1' : '0' );
			$( '#backupease-schedule-include-files' ).val( includeFiles ? '1' : '0' );

			$( '#backupease-schedule-local-retention-policy' ).val( schedule.local_retention_policy || 'global' );
			$( '#backupease-schedule-local-retention-count' ).val( schedule.local_retention_count || $( '#backupease-schedule-local-retention-count' ).data( 'default' ) );
			$( '#backupease-schedule-local-retention-days' ).val( schedule.local_retention_days || $( '#backupease-schedule-local-retention-days' ).data( 'default' ) );
			BackupEase.handleScheduleLocalRetentionChange();

			const storage = schedule.storage_destinations || [];
			$( '#backupease-schedule-storage-grid .backupease-schedule-storage' ).each( function() {
				const inList = -1 !== storage.indexOf( $( this ).val() );
				$( this ).prop( 'checked', inList );
				$( this ).closest( '.storage-card' ).toggleClass( 'selected', inList );
			} );

			// Hydrate per-schedule exclusions picker. Reset was performed at the top of
			// this function, so we can append directly.
			const excludedFiles  = ( schedule.excluded_files || [] ).filter( Boolean );
			const excludedTables = ( schedule.excluded_tables || [] ).filter( Boolean );

			if ( excludedFiles.length > 0 ) {
				const $excludedPaths = $( '#excluded-paths-list-schedule' ).empty();
				$.each( excludedFiles, function( _, relativePath ) {
					const $item = $( '<div class="backupease-excluded-item"></div>' );
					$item.attr( 'data-path', relativePath );
					$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
					$item.append( ICON_ARCHIVE );
					$item.append( $( '<span class="exclusion-path"></span>' ).text( relativePath ) );
					$excludedPaths.append( $item );
				} );
			}

			if ( excludedTables.length > 0 ) {
				const $excludedTablesList = $( '#excluded-tables-list-schedule' ).empty();
				const $available          = $( '#available-tables-list-schedule' );

				$.each( excludedTables, function( _, tableName ) {
					// Move matching label from available → excluded (mirrors moveTablesRightScheduled DOM template).
					$available.find( 'input' ).filter( function() {
						return $( this ).val() === tableName;
					} ).closest( 'label' ).remove();

					const $item = $( '<div class="backupease-excluded-item"></div>' );
					$item.attr( 'data-table', tableName );
					$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
					$item.append( ICON_DATABASE );
					$item.append( $( '<span class="exclusion-path"></span>' ).text( tableName ) );
					$excludedTablesList.append( $item );
				} );
			}

			// Ensure the file tree is mounted (covers the case where the picker is
			// opened before page-init finished, or after a tab swap reset the DOM).
			if ( ! BackupEase._scheduleTreeLoaded ) {
				BackupEase.loadFileTree( null, $( '#file-tree-browser-schedule' ) );
				BackupEase._scheduleTreeLoaded = true;
			}
		},


		/**
		 * Run a schedule immediately (delegated click handler).
		 */
		runScheduleNow: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const id   = $btn.data( 'id' );
			$btn.prop( 'disabled', true );

			// Show progress bar immediately - before the AJAX call - so the user
			// gets instant feedback (mirrors the handleStartBackup pattern). The
			// Scheduled Backups tab has no progress bar of its own; scheduled
			// runs surface in the Dashboard tab's indicator instead, same as a
			// cron-triggered run does. #dashboard-progress lives inside the
			// Dashboard tab panel, so revealing it while the user is standing on
			// the Scheduled Backups tab shows them nothing - switch tabs too.
			BackupEase.progressContainer = '#dashboard-progress';
			BackupEase.activeTimerId     = 'dashboard-progress-timer';
			BackupEase.activeStartButton = $btn;
			BackupEase.resetProgressBar( '#dashboard-progress' );
			BackupEase.switchTab( 'dashboard' );
			$( '#dashboard-progress' ).fadeIn();
			BackupEase.startTimer( 'dashboard-progress-timer' );
			BackupEase._appendLogLine( BackupEaseAjaxObj.i18n.initializingBackup || 'Initializing backup process\u2026', '' );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action:   'backupease_run_schedule_now',
					security: BackupEaseAjaxObj.security.runScheduleNow,
					id:       id
				},
				success: function( response ) {
					if ( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || BackupEaseAjaxObj.i18n.backupStarted );

						// Echo the initial server state into the log.
						if ( response.data.state ) {
							BackupEase.updateProgress( response.data.state );
						}

						const method = response.data.method || 'wpcli';
						if ( method === 'wpcli' ) {
							BackupEase.startProgressStream();
						} else {
							BackupEase.runFullBackup();
						}
					} else {
						const msg = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', msg );
						BackupEase.stopTimer();
						$( '#dashboard-progress' ).hide();
						$btn.prop( 'disabled', false );
						// The schedule may have been deleted elsewhere: re-check its card.
						BackupEase._refreshScheduleCard( id );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					BackupEase.stopTimer();
					$( '#dashboard-progress' ).hide();
					$btn.prop( 'disabled', false );
				}
			} );
		},
		_updateScheduleRowNextRun: function( schedule ) {
			const $card = $( '.schedule-card[data-id="' + schedule.id + '"]' );
			if ( ! $card.length ) {
				return;
			}
			const $next = $card.find( '.schedule-next-run' );

			if ( schedule.enabled && schedule.next_run_display ) {
				const format = $next.attr( 'data-next-format' ) || 'Next: %s';
				BackupEase._setScheduleNextRunText( $next, format.replace( '%s', schedule.next_run_display ) );
			}
			else {
				BackupEase._setScheduleNextRunText( $next, $next.attr( 'data-paused-label' ) );
			}

			$card.toggleClass( 'disabled', ! schedule.enabled );
		},

		/**
		 * Replace the text of a schedule card's "Next" line, keeping its icon.
		 *
		 * @param {jQuery} $next The `.schedule-next-run` element.
		 * @param {string} text  Translated text to show.
		 */
		_setScheduleNextRunText: function( $next, text ) {
			if ( ! $next.length || ! text ) {
				return;
			}
			const $svg = $next.find( 'svg' ).first().clone();
			$next.empty().append( $svg ).append( document.createTextNode( ' ' + text ) );
		},

		_refreshScheduleListState: function() {
			const $grid = $( '#backupease-schedule-list-body' );
			const remaining = $grid.find( '.schedule-card' ).length;
			const max = ( BackupEaseAjaxObj.schedules && BackupEaseAjaxObj.schedules.maxAllowed ) || 1;
			const isPro = !! ( BackupEaseAjaxObj.schedules && BackupEaseAjaxObj.schedules.isPro );

			$( '#backupease-new-schedule-btn' ).prop( 'disabled', remaining >= max );

			if ( ! isPro && remaining >= max ) {
				$( '#backupease-schedule-upsell' ).show();
			}
			else {
				$( '#backupease-schedule-upsell' ).hide();
			}

			if ( 0 === remaining ) {
				$grid.html( '<div class="schedules-empty-state"><p>No backup schedules configured yet.</p><p class="description">Click &ldquo;New Schedule&rdquo; below to create your first automated backup.</p></div>' );
			}
		},

		/**
		 * Bring a schedule card's name, Active/Paused state and next run in line with the server.
		 *
		 * The cards are drawn once in PHP, so a rename or toggle made elsewhere
		 * (WP-CLI, another tab) would otherwise show until the page is reloaded.
		 *
		 * @param {Object} schedule Schedule as returned by the schedule AJAX handlers.
		 */
		_syncScheduleCard: function( schedule ) {
			if ( ! schedule || ! schedule.id ) {
				return;
			}
			const $card = $( '.schedule-card[data-id="' + schedule.id + '"]' );
			if ( ! $card.length ) {
				return;
			}
			const enabled = !! schedule.enabled;
			const $name = $card.find( '.schedule-name' ).first();
			const $pill = $name.find( '.pwp-pill' ).first().detach();

			// .text() escapes the name; the pill is put back after it.
			$name.text( ( schedule.name || '' ) + ' ' ).append( $pill );
			$pill
				.removeClass( 'pwp-pill-moss pwp-pill-muted' )
				.addClass( enabled ? 'pwp-pill-moss' : 'pwp-pill-muted' )
				.text( enabled ? BackupEaseAjaxObj.i18n.scheduleActive : BackupEaseAjaxObj.i18n.schedulePaused );
			$card.find( '.backupease-schedule-toggle' ).attr( 'aria-checked', enabled ? 'true' : 'false' )
				.find( '.toggle-track' ).toggleClass( 'on', enabled );

			BackupEase._updateScheduleRowNextRun( schedule );
		},

		/**
		 * Remove the card of a schedule that no longer exists.
		 *
		 * @param {string} id Schedule id.
		 */
		_removeScheduleCard: function( id ) {
			$( '.schedule-card[data-id="' + id + '"]' ).remove();
			BackupEase._refreshScheduleListState();
		},

		/**
		 * Whether an AJAX reply says the schedule was deleted.
		 *
		 * @param {Object} response AJAX reply.
		 * @return {boolean} True when the code is schedule_not_found.
		 */
		_isScheduleGone: function( response ) {
			return !! ( response && ! response.success && response.data && 'schedule_not_found' === response.data.code );
		},

		/**
		 * Re-read one schedule and sync or remove its card. Quiet: no notices.
		 *
		 * @param {string} id Schedule id.
		 */
		_refreshScheduleCard: function( id ) {
			if ( ! id ) {
				return;
			}
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_schedule',
					security: BackupEaseAjaxObj.security.getSchedule,
					id: id
				},
				success: function( response ) {
					if ( response && response.success && response.data && response.data.schedule ) {
						BackupEase._syncScheduleCard( response.data.schedule );
					}
					else if ( BackupEase._isScheduleGone( response ) ) {
						BackupEase._removeScheduleCard( id );
					}
				}
			} );
		},

		/**
		 * Re-read every schedule card on the Scheduled Backups tab.
		 */
		refreshScheduleCards: function() {
			$( '#backupease-schedule-list-body .schedule-card' ).each( function() {
				BackupEase._refreshScheduleCard( $( this ).attr( 'data-id' ) );
			} );
		},
		
		/**
		 * Recalculate sizes
		 */
		recalculateSizes: function( e ) {
			e.preventDefault();
			
			const $button = $( e.currentTarget );
			const originalText = $button.html();
			
			// Disable button
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Calculating...' );
			
			// Show spinner in the cards
			$( '#database-size' ).html( '<span class="spinner is-active" style="float: none; margin: 0;"></span> Calculating...' );
			$( '#files-size' ).html( '<span class="spinner is-active" style="float: none; margin: 0;"></span> Calculating...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_recalculate_sizes',
					security: BackupEaseAjaxObj.security.recalculateSizes
				},
				success: function( response ) {
					if ( response.success && response.data ) {
						$( '#database-size' ).html( response.data.database_size );
						$( '#files-size' ).html( response.data.files_size );
						BackupEase.applySizesToSummary( response.data.database_size, response.data.files_size );

						// Update timestamp
						if ( response.data.timestamp ) {
							$( '#size-timestamp small' ).text( BackupEase.t( 'lastCalculatedNow', 'Last calculated: just now' ) );
						}

						BackupEase.showNotice( 'success', BackupEase.t( 'sizeCalcDone', 'Size calculation complete!' ) );
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
						$( '#database-size' ).html( BackupEaseAjaxObj.i18n.unknownError );
						$( '#files-size' ).html( BackupEaseAjaxObj.i18n.unknownError );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					$( '#database-size' ).html( BackupEase.t( 'error', 'Error' ) );
					$( '#files-size' ).html( BackupEase.t( 'error', 'Error' ) );
				},
				complete: function() {
					$button.prop( 'disabled', false ).html( originalText );
				}
			} );
		},
		
		/**
		 * Load cleanup preview: show count + size of orphaned files below the button
		 */
		loadCleanupPreview: function() {
			const $preview = $( '#cleanup-preview' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_cleanup_preview',
					security: BackupEaseAjaxObj.security.getCleanupPreview
				},
				success: function( response ) {
					if ( response.success ) {
						const count = response.data.count;
						const size = response.data.size_formatted;
						
						if ( count > 0 ) {
							$preview
								.removeClass( 'field-status-ok' )
								.addClass( 'field-status-err' )
								.html(
									'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>' +
									BackupEase.t( 'orphansFound', '%1$s orphaned file(s) using <strong>%2$s</strong> found. Click <em>Run Cleanup Now</em> to remove them.', count, size )
								)
								.show();
						}
						else {
							$preview
								.removeClass( 'field-status-err' )
								.addClass( 'field-status-ok' )
								.html(
									'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"></path></svg>' +
									BackupEase.t( 'noOrphans', 'No orphaned files found. Your backup folder is clean.' )
								)
								.show();
						}
					}
					else {
						$preview.hide();
					}
				},
				error: function() {
					$preview.hide();
				}
			} );
		},
		
		/**
		 * Run manual backup retention cleanup
		 */
		runCleanup: function( e ) {
			e.preventDefault();
			
			const self = this;
			const $button = $( e.currentTarget );
			const $result = $( '#run-cleanup-result' );
			const originalText = $button.html();
			
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Running...' );
			$result.hide();
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_run_cleanup',
					security: BackupEaseAjaxObj.security.runCleanup
				},
				success: function( response ) {
					if ( response.success ) {
						$result.removeClass( 'notice-error' ).addClass( 'notice notice-success' )
							.text( response.data.message ).show();
						self.loadCleanupPreview();
						self.refreshRecentBackups();
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						$result.removeClass( 'notice-success' ).addClass( 'notice notice-error' )
							.text( message ).show();
					}
				},
				error: function() {
					$result.removeClass( 'notice-success' ).addClass( 'notice notice-error' )
						.text( BackupEaseAjaxObj.i18n.unknownError ).show();
				},
				complete: function() {
					$button.prop( 'disabled', false ).html( originalText );
				}
			} );
		},
		
		/**
		 * Make a link to the emergency restore page.
		 *
		 * @param {Event} e Click event.
		 */
		createEmergencyLink: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );
			const $password = $( '#emergency-link-password' );
			const $result = $( '#emergency-link-result' );
			const $message = $( '#emergency-link-message' );
			const i18n = BackupEaseAjaxObj.i18n;

			$message.hide();

			if ( '' === $password.val() ) {
				$message.removeClass( 'notice-success notice-warning' ).addClass( 'notice notice-error' )
					.text( i18n.emergencyPasswordNeeded ).show();
				$password.trigger( 'focus' );
				return;
			}

			$button.prop( 'disabled', true );
			$result.hide();

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_create_emergency_link',
					security: BackupEaseAjaxObj.security.createEmergencyLink,
					password: $password.val(),
				},
				success: function( response ) {
					if ( response.success ) {
						$( '#emergency-link-url' ).val( response.data.url );
						$( '#emergency-link-expires' ).text( i18n.emergencyExpires + ' ' + response.data.expires );
						$result.show();

						if ( response.data.problem ) {
							$message.removeClass( 'notice-success notice-error' ).addClass( 'notice notice-warning' )
								.text( response.data.problem ).show();
						}

						return;
					}

					const message = response.data && response.data.message ? response.data.message : i18n.unknownError;
					$message.removeClass( 'notice-success notice-warning' ).addClass( 'notice notice-error' )
						.text( message ).show();
				},
				error: function() {
					$message.removeClass( 'notice-success notice-warning' ).addClass( 'notice notice-error' )
						.text( i18n.unknownError ).show();
				},
				complete: function() {
					$password.val( '' );
					$button.prop( 'disabled', false );
				}
			} );
		},

		/**
		 * Copy the emergency link to the clipboard.
		 *
		 * @param {Event} e Click event.
		 */
		copyEmergencyLink: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );
			const $url = $( '#emergency-link-url' );
			const original = $button.text();
			const done = function() {
				$button.text( BackupEaseAjaxObj.i18n.gdCopied );
				setTimeout( function() {
					$button.text( original );
				}, 2000 );
			};

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( $url.val() ).then( done );
				return;
			}

			$url.trigger( 'select' );
			document.execCommand( 'copy' );
			done();
		},

		/**
		 * Re-detect WP-CLI
		 */
		redetectWpcli: function( e ) {
			e.preventDefault();
			
			const $button = $( e.currentTarget );
			const originalText = $button.html();
			
			// Disable button
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Detecting...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_redetect_wpcli',
					security: BackupEaseAjaxObj.security.redetectWpcli
				},
				success: function( response ) {
					if ( response.success && response.data ) {
						if ( response.data.available ) {
							BackupEase.showNotice( 'success', BackupEase.t( 'backupPath', '%1$s Path: %2$s', response.data.message, response.data.path ) );
							// Reload page to update UI
							setTimeout( function() {
								location.reload();
							}, 1500 );
						}
						else {
							BackupEase.showNotice( 'info', response.data.message + ' ' + response.data.reason );
						}
					}
					else {
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
				},
				complete: function() {
					$button.prop( 'disabled', false ).html( originalText );
				}
			} );
		},
		
		/**
		 * WP-CLI path browse - triggered by .backupease-wpcli-browse button
		 */
		handleWpcliPathBrowse: function() {
			var val = $( '#wpcli-path' ).val();
			var last = val ? val.slice( -1 ) : '';
			var path;

			if ( ! val || '/' === val ) {
				// Send nothing and let the server pick the starting directory. It knows
				// the platform and where WP-CLI actually turned up; the client cannot,
				// and a hard-coded '/usr/local/bin' is wrong on Windows and fails on
				// servers with open_basedir restrictions.
				path = '';
			}
			else if ( '/' === last || '\\' === last ) {
				// Already a directory path (e.g. set via "Use This Path") - browse from it directly
				path = val;
			}
			else {
				// Looks like a file path - browse its parent directory. Windows paths
				// typed by hand use backslashes, so both separators have to be matched.
				path = val.replace( /[\\/][^\\/]+$/, '' );
			}
			this.loadLocalPathBrowser( path );
		},
		
		/**
		 * Load the local server directory browser panel
		 *
		 * @param {string} path Absolute server path to list
		 */
		loadLocalPathBrowser: function( path ) {
			var self = this;
			var $browser = $( '#backupease-wpcli-browser' );
			$browser.show().html( '<em>Loading\u2026</em>' );
			
			$.post(
				BackupEaseAjaxObj.ajaxUrl,
				{
					action: 'backupease_browse_local_path',
					security: BackupEaseAjaxObj.security.browseLocalPath,
					path: path,
				}
			).done( function( res ) {
				if ( ! res.success ) {
					// wp_send_json_error( WP_Error ) produces data as [{code, message}, ...]
					var msg = BackupEaseAjaxObj.i18n.unknownError;
					if ( Array.isArray( res.data ) && res.data[ 0 ] && res.data[ 0 ].message ) {
						msg = res.data[ 0 ].message;
					}
					else if ( res.data && res.data.message ) {
						msg = res.data.message;
					}
					$browser.empty().append(
						$( '<span style="color:#d63638;word-break:break-all;"></span>' ).text( msg )
					);
					return;
				}
				
				// When the requested path is outside open_basedir, the server returns
				// accessible roots instead - render them as a location picker.
				if ( res.data.roots && res.data.roots.length ) {
					var $rootWrap = $( '<div></div>' );
					$rootWrap.append( $( '<strong>Accessible locations:</strong><br/>' ) );
					$.each( res.data.roots, function( i, r ) {
						$rootWrap.append(
							$( '<a href="#" class="backupease-wpcli-path-nav"></a>' )
								.attr( 'data-path', r )
								.text( '\uD83D\uDCC1 ' + r )
						);
						$rootWrap.append( '<br/>' );
					} );
					$browser.html( $rootWrap.html() );
					return;
				}
				
				var currentPath = res.data.path;
				var dirs = res.data.dirs || [];
				var files = res.data.files || [];
				var parentAccessible = res.data.parent_accessible || false;
				var $wrap = $( '<div></div>' );
				
				$wrap.append( $( '<strong></strong>' ).text( currentPath ) );
				$wrap.append( '<br/>' );
				
				if ( parentAccessible ) {
					var parent = currentPath.replace( /\/[^/]+\/?$/, '' ) || '/';
					$wrap.append(
						$( '<a href="#" class="backupease-wpcli-path-nav"></a>' )
							.attr( 'data-path', parent )
							.text( '\u2191 Parent Directory' )
					);
					$wrap.append( '<br/>' );
				}
				
				if ( dirs.length ) {
					$.each( dirs, function( i, d ) {
						var sub = currentPath.replace( /\/$/, '' ) + '/' + d + '/';
						$wrap.append(
							$( '<a href="#" class="backupease-wpcli-path-nav"></a>' )
								.attr( 'data-path', sub )
								.text( '\uD83D\uDCC1 ' + d )
						);
						$wrap.append( '<br/>' );
					} );
				}
				
				if ( files.length ) {
					$.each( files, function( i, f ) {
						var filePath = currentPath.replace( /\/$/, '' ) + '/' + f;
						$wrap.append(
							$( '<a href="#" class="backupease-wpcli-select-file"></a>' )
								.attr( 'data-path', filePath )
								.text( '\u2699\uFE0F ' + f )
						);
						$wrap.append( '<br/>' );
					} );
				}
				
				if ( ! dirs.length && ! files.length ) {
					$wrap.append( '<em>(empty)</em>' );
				}
				
				$browser.html( $wrap.html() );
			} ).fail( function() {
				$browser.html( '<span style="color:#d63638;word-break:break-all;">' + BackupEaseAjaxObj.i18n.unknownError + '</span>' );
			} );
		},
		
		/**
		 * Navigate to a different directory in the WP-CLI path browser
		 */
		handleWpcliPathNav: function( e ) {
			e.preventDefault();
			this.loadLocalPathBrowser( $( e.currentTarget ).data( 'path' ) );
		},
		
		/**
		 * Select an executable file from the browser and set it as the WP-CLI path
		 */
		handleWpcliUsePath: function( e ) {
			e.preventDefault();
			$( '#wpcli-path' ).val( $( e.currentTarget ).data( 'path' ) );
			$( '#backupease-wpcli-browser' ).hide();
		},
		
		/**
		 * Check for running backup on page load
		 */
		checkForRunningBackup: function() {
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_check_progress',
					security: BackupEaseAjaxObj.security.checkProgress
				},
				success: function( response ) {
					if ( response.success && response.data ) {
						const status = response.data.status;
						const useWpCli = response.data.use_wpcli || false;

						// Check if backup is in progress
						if ( status === 'initializing' || status === 'dumping_database' || status === 'zipping_files' || status === 'uploading' ) {
							// Route to the progress bar matching how this backup was triggered.
							// Scheduled/WP-CLI runs have no tab-specific bar, so they resume in
							// the Dashboard tab's indicator instead (visible regardless of tab).
							const isScheduled = 'scheduled' === response.data.trigger;
							BackupEase.progressContainer = isScheduled ? '#dashboard-progress' : '#backup-progress';
							BackupEase.activeTimerId     = isScheduled ? 'dashboard-progress-timer' : 'progress-timer';
							$( BackupEase.progressContainer ).fadeIn();
							BackupEase.updateProgress( response.data );

							// Resume the timer from the backup's actual start time.
							const startedAt = response.data.started_at_ts
								? Number( response.data.started_at_ts ) * 1000
								: Date.now();
							BackupEase.startTimer( BackupEase.activeTimerId, startedAt );

							if ( useWpCli ) {
								// WP-CLI mode: Only stream progress
								BackupEase.startProgressStream();
							}
							else {
								// PHP mode: resume with long-running request + SSE stream
								BackupEase.runFullBackup();
							}
						}
					}
				}
			} );
		},
		
		/**
		 * Run the full backup in a single long-running AJAX request.
		 * Progress is tracked via polling (same as WP-CLI mode).
		 * If the long-running request fails, falls back to chunked mode.
		 */
		runFullBackup: function() {
			// Open SSE stream for live progress updates immediately.
			BackupEase.startProgressStream();
			
			// Fire long-running request - response comes when backup is done.
			// The SSE stream handles all progress UI independently; this request
			// is purely the execution trigger. If it times out or fails, the SSE
			// stream's own onerror/consecutive-error logic handles fallback to
			// processBackupStep automatically.
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				timeout: 960000, // 16 minutes (slightly longer than server's 900s)
				data: {
					action: 'backupease_run_full_backup',
					security: BackupEaseAjaxObj.security.runFullBackup
				},
				success: function() {
					// Backup completed - SSE stream will deliver the final state event.
				},
				error: function() {
					// Long-running request failed (timeout, Cloudflare 524, etc.).
					// The SSE stream is still alive and will auto-reconnect;
					// its consecutive-error counter handles fallback if needed.
				}
			} );
		},
		
		/**
		 * Process a single backup step (chunked fallback mode)
		 */
		processBackupStep: function() {
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_process_step',
					security: BackupEaseAjaxObj.security.processStep
				},
				success: function( response ) {
					if ( response.success && response.data ) {
						const state = response.data;
						
						// Update progress display
						BackupEase.updateProgress( state );
						
						// If not complete and not error, continue processing
						if ( state.status !== 'complete' && state.status !== 'error' ) {
							// Continue to next step (300ms delay for fast chunked fallback)
							setTimeout( function() {
								BackupEase.processBackupStep();
							}, 300 );
						}
					}
					else {
						// Error occurred
						BackupEase.stopProgressStream();
						const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						BackupEase.showNotice( 'error', message );
					}
				},
				error: function() {
					BackupEase.stopProgressStream();
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
				}
			} );
		},
		
		/**
		 * Cancel backup
		 */
		cancelBackup: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );

			BackupEase.confirmAction( BackupEase.t( 'confirmCancelBackup', 'Are you sure you want to cancel the backup? All progress will be lost.' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				const originalText = $button.html();

				$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> ' + BackupEase.t( 'canceling', 'Canceling...' ) );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_cancel_backup',
						security: BackupEaseAjaxObj.security.cancelBackup
					},
					success: function( response ) {
						if ( response.success ) {
							const message = response.data.message || BackupEase.t( 'backupCanceled', 'Backup canceled' );

							BackupEase.stopProgressStream();
							BackupEase.stopTimer();

							BackupEase._appendLogLine( message, 'warn' );
							$( BackupEase.progressContainer ).addClass( 'backupease-progress-error' );
							$( BackupEase.progressContainer ).find( '.be-cancel-btn' ).hide();
							$( '#dashboard-progress' ).hide();
							if ( BackupEase.activeStartButton ) {
								BackupEase.activeStartButton.prop( 'disabled', false );
								if ( '#backup-progress' === BackupEase.progressContainer ) {
									BackupEase.activeStartButton.find( '.be-btn-label' ).text( BackupEaseAjaxObj.i18n.startBackup || 'Start Backup' );
								}
							}
						}
						else {
							const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
							BackupEase.showNotice( 'error', message );
						}
					},
					error: function() {
						BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					},
					complete: function() {
						$button.prop( 'disabled', false ).html( originalText );
					}
				} );
			} );
		},
		
		restorePollTimer: null,
		restoreLastProgress: -1,
		restoreStallCount: 0,
		restoreUndoing: false,

		/**
		 * Set the Restore tab up and pick up a run that is already going.
		 */
		initRestore: function() {
			if ( ! $( '#backupease-restore-list' ).length ) {
				return;
			}

			this.loadRestorePoints();
			this.initForeignImport();
		},

		/**
		 * Wire the "Import from another plugin" box, when it is on the page.
		 */
		initForeignImport: function() {
			const $box = $( '#backupease-foreign-import' );

			if ( ! $box.length ) {
				return;
			}

			$( '#backupease-foreign-scan' ).on( 'click', function() {
				BackupEase.scanForeignBackups();
			} );

			$( document ).on( 'click', '.backupease-foreign-import-set', function() {
				const $button = $( this );

				$( '.backupease-foreign-import-set, #backupease-foreign-scan' ).prop( 'disabled', true );
				BackupEase.runForeignImportStep( $button.attr( 'data-set' ) );
			} );
		},

		/**
		 * Ask the server which backup sets it found and list them.
		 */
		scanForeignBackups: function() {
			const $box    = $( '#backupease-foreign-import' );
			const $list   = $( '#backupease-foreign-list' ).empty();
			const $status = $( '#backupease-foreign-status' ).text( '' );
			const $scan   = $( '#backupease-foreign-scan' ).prop( 'disabled', true );

			$.post( BackupEaseAjaxObj.ajaxUrl, {
				action: 'backupease_scan_foreign',
				security: $box.data( 'nonce' )
			} ).done( function( response ) {
				if ( ! response.success ) {
					$status.text( ( response.data && response.data.message ) || $box.data( 'failed-label' ) );
					return;
				}

				const sets = response.data.sets || [];

				if ( ! sets.length ) {
					$status.text( $box.data( 'none-label' ) );
				}

				if ( sets.length ) {
					const $table = $( '<table class="pwp-data-table"></table>' );
					const $body  = $( '<tbody></tbody>' );

					sets.forEach( function( set ) {
						const $info = $( '<td></td>' )
							.append( $( '<div></div>' ).text( 'UpdraftPlus: ' + set.date ) )
							.append( $( '<div></div>' ).text( set.found ) );

						if ( set.skipped ) {
							$info.append( $( '<div class="backupease-restore-note"></div>' ).text( set.skipped ) );
						}

						if ( set.note ) {
							$info.append( $( '<div class="backupease-restore-note"></div>' ).text( set.note ) );
						}

						const $action = $( '<td></td>' );

						if ( set.importable ) {
							$action.append(
								$( '<button type="button" class="pwp-act-btn backupease-foreign-import-set"></button>' )
									.attr( 'data-set', set.nonce )
									.text( $box.data( 'import-label' ) )
							);
						}

						$body.append( $( '<tr></tr>' ).append( $info ).append( $action ) );
					} );

					$list.append( $table.append( $body ) );
				}

				if ( response.data.other && response.data.other.length ) {
					const $other = $( '<ul></ul>' );

					response.data.other.forEach( function( name ) {
						$other.append( $( '<li></li>' ).text( name ) );
					} );

					$list.append( $( '<p></p>' ).text( $box.data( 'other-label' ) ) ).append( $other );
				}
			} ).fail( function( xhr ) {
				$status.text( ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || $box.data( 'failed-label' ) );
			} ).always( function() {
				$scan.prop( 'disabled', false );
			} );
		},

		/**
		 * Run one step of an import and keep going until it is done or fails.
		 *
		 * @param {string} set UpdraftPlus set nonce.
		 */
		runForeignImportStep: function( set ) {
			const $box    = $( '#backupease-foreign-import' );
			const $status = $( '#backupease-foreign-status' );
			const stop    = function( message ) {
				$status.text( message );
				$( '.backupease-foreign-import-set, #backupease-foreign-scan' ).prop( 'disabled', false );
			};

			$.post( BackupEaseAjaxObj.ajaxUrl, {
				action: 'backupease_import_foreign',
				security: $box.data( 'nonce' ),
				set: set
			} ).done( function( response ) {
				if ( ! response.success ) {
					stop( ( response.data && response.data.message ) || $box.data( 'failed-label' ) );
					return;
				}

				if ( response.data.done ) {
					stop( response.data.message );
					BackupEase.loadRestorePoints( true );
					return;
				}

				$status.text( response.data.message + ' (' + response.data.percent + '%)' );
				BackupEase.runForeignImportStep( set );
			} ).fail( function( xhr ) {
				stop( ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || $box.data( 'failed-label' ) );
			} );
		},

		/**
		 * Load the list of backups that can be restored.
		 *
		 * @param {boolean} listOnly Redraw the list only, leaving any restore run on screen alone.
		 */
		loadRestorePoints: function( listOnly ) {
			const $list = $( '#backupease-restore-list' );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_restore_points',
					security: BackupEaseAjaxObj.security.getRestorePoints
				},
				success: function( response ) {
					if ( ! response.success ) {
						if ( ! listOnly ) {
							$list.text( BackupEase.t( 'restoreListFailed', 'The list of backups could not be loaded.' ) );
						}
						return;
					}

					BackupEase.renderRestorePoints( response.data.points || [] );

					if ( listOnly === true ) {
						return;
					}

					const state = response.data.state;
					if ( state && state.status !== 'idle' ) {
						BackupEase.applyRestoreState( state );

						if ( state.status !== 'complete' && state.status !== 'error' ) {
							BackupEase.startRestorePolling();
						}
					}
				},
				error: function() {
					if ( ! listOnly ) {
						$list.text( BackupEase.t( 'restoreListFailed', 'The list of backups could not be loaded.' ) );
					}
				}
			} );
		},

		/**
		 * Draw the list of restore points.
		 *
		 * @param {Array} points Restore points from the server.
		 */
		renderRestorePoints: function( points ) {
			const $list = $( '#backupease-restore-list' ).empty();

			if ( ! points.length ) {
				$list.append( $( '<p></p>' ).text( BackupEase.t( 'restoreNone', 'There are no backups to restore yet. Create one from the Manual Backup tab.' ) ) );
				return;
			}

			const $table = $( '<table class="pwp-data-table"></table>' );
			const $head  = $( '<thead><tr></tr></thead>' );

			$head.find( 'tr' )
				.append( $( '<th></th>' ).text( BackupEase.t( 'colBackup', 'Backup' ) ) )
				.append( $( '<th></th>' ).text( BackupEase.t( 'colContains', 'Contains' ) ) )
				.append( $( '<th></th>' ).text( BackupEase.t( 'colStored', 'Stored' ) ) )
				.append( $( '<th></th>' ).text( BackupEase.t( 'colActions', 'Actions' ) ) );

			const $body = $( '<tbody></tbody>' );

			points.forEach( function( point ) {
				const $row = $( '<tr></tr>' );
				const $name = $( '<td></td>' );

				$name.append( $( '<div></div>' ).text( point.date || '' ) );

				if ( point.label && point.imported ) {
					// Imported labels are long sentences, so they get a plain line instead of the short-tag badge.
					$name.append( $( '<div class="backupease-point-source"></div>' ).text( point.label ) );
				} else if ( point.label ) {
					$name.append( $( '<div class="backup-label-badge"></div>' ).text( point.label ) );
				}

				const contains = [];
				if ( point.has_db ) {
					contains.push( BackupEase.t( 'containsDb', 'Database (%1$s)', point.db_size ) );
				}
				if ( point.has_zip ) {
					contains.push( BackupEase.t( 'containsFiles', 'Files (%1$s)', point.zip_size ) );
				}

				const $restore = $( '<button type="button" class="pwp-act-btn backupease-restore-backup"></button>' )
					.attr( 'data-backup-id', point.id )
					.attr( 'data-has-db', point.has_db ? '1' : '0' )
					.attr( 'data-has-zip', point.has_zip ? '1' : '0' )
					.attr( 'data-label', point.label || point.date || '' )
					.text( BackupEase.t( 'restore', 'Restore' ) );

				const $actions = $( '<td></td>' ).append( $( '<div class="pwp-action-group"></div>' ).append( $restore ) );

				if ( point.has_db || point.has_zip ) {
					$actions.find( '.pwp-action-group' ).append(
						$( '<button type="button" class="pwp-act-btn backupease-verify-backup"></button>' )
							.attr( 'data-backup-id', point.id )
							.text( BackupEase.t( 'verify', 'Test' ) )
					);
				}

				const locations = $.map( point.locations || [], function( location ) {
					return location;
				} );

				$row.append( $name )
					.append( $( '<td></td>' ).text( contains.join( ', ' ) ) )
					.append( $( '<td></td>' ).text( locations.join( ', ' ) ) )
					.append( $actions );

				$body.append( $row );
			} );

			$list.append( $table.append( $head ).append( $body ) );
		},

		/**
		 * Show the confirmation panel for a backup the user wants to restore.
		 */
		showRestoreConfirm: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );
			const hasDb   = $button.data( 'has-db' ) === 1 || $button.data( 'has-db' ) === '1';
			const hasZip  = $button.data( 'has-zip' ) === 1 || $button.data( 'has-zip' ) === '1';

			this.switchTab( 'restore' );

			$( '#backupease-restore-result' ).hide();
			$( '#backupease-restore-go' ).data( 'backup-id', $button.data( 'backup-id' ) );
			$( '#backupease-restore-confirm-target' ).text(
				BackupEase.t( 'restoreConfirmTarget', 'You are about to restore the backup from %1$s. Your current site will be replaced.', $button.data( 'label' ) || BackupEase.t( 'thisBackup', 'this backup' ) )
			);

			$( '#backupease-restore-include-db' ).prop( 'checked', hasDb ).prop( 'disabled', ! hasDb ).closest( 'label' ).toggleClass( 'is-disabled', ! hasDb );
			$( '#backupease-restore-include-files' ).prop( 'checked', hasZip ).prop( 'disabled', ! hasZip ).closest( 'label' ).toggleClass( 'is-disabled', ! hasZip );
			$( '#backupease-restore-confirm' ).show();
		},

		/**
		 * Kick off a restore.
		 */
		startRestore: function( e ) {
			e.preventDefault();

			const backupId = $( '#backupease-restore-go' ).data( 'backup-id' );

			if ( ! backupId ) {
				return;
			}

			const $button = $( e.currentTarget );

			BackupEase.confirmAction( BackupEase.t( 'confirmRestore', 'This replaces your site with the contents of this backup. Continue?' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				$button.prop( 'disabled', true );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_start_restore',
						security: BackupEaseAjaxObj.security.startRestore,
						backup_id: backupId,
						include_db: $( '#backupease-restore-include-db' ).is( ':checked' ) ? 'true' : 'false',
						include_files: $( '#backupease-restore-include-files' ).is( ':checked' ) ? 'true' : 'false'
					},
					success: function( response ) {
						if ( ! response.success ) {
							BackupEase.showNotice( 'error', response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError );
							return;
						}

						$( '#backupease-restore-confirm' ).hide();
						BackupEase.applyRestoreState( response.data.state );
						BackupEase.startRestorePolling();
					},
					error: function() {
						BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					},
					complete: function() {
						$button.prop( 'disabled', false );
					}
				} );
			} );
		},

		/**
		 * Check a backup without changing anything.
		 */
		verifyBackup: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );
			const idleHtml = $button.html();

			this.switchTab( 'restore' );
			$( '#backupease-restore-result' ).hide();
			$button.prop( 'disabled', true ).addClass( 'pwp-loading' ).text( BackupEase.t( 'gdTesting', 'Testing…' ) );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_verify_backup',
					security: BackupEaseAjaxObj.security.verifyBackup,
					backup_id: $button.data( 'backup-id' )
				},
				success: function( response ) {
					if ( ! response.success ) {
						BackupEase.showNotice( 'error', response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError );
						return;
					}

					BackupEase.applyRestoreState( response.data.state );
					BackupEase.startRestorePolling();
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
				},
				complete: function() {
					$button.prop( 'disabled', false ).removeClass( 'pwp-loading' ).html( idleHtml );
				}
			} );
		},

		/**
		 * Watch a running restore.
		 */
		startRestorePolling: function() {
			this.stopRestorePolling();
			this.restoreLastProgress = -1;
			this.restoreStallCount   = 0;

			this.restorePollTimer = setInterval( function() {
				BackupEase.pollRestore();
			}, 2500 );
		},

		/**
		 * Stop watching a restore.
		 */
		stopRestorePolling: function() {
			if ( this.restorePollTimer ) {
				clearInterval( this.restorePollTimer );
				this.restorePollTimer = null;
			}
		},

		/**
		 * Ask the server how the restore is getting on.
		 *
		 * If the run has not moved for several polls, neither the loopback request nor
		 * WP-Cron is getting through, so the browser advances it a step itself. The
		 * server side takes a lock, so this can never collide with a driver that is
		 * running after all.
		 *
		 * Polling continues through a failed request rather than giving up, because a
		 * restore that is rewriting plugin files can knock out an unrelated plugin for a
		 * request or two. The stall counter is reset instead of advanced so a run of
		 * failures cannot trigger a nudge on its own.
		 */
		pollRestore: function() {
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_restore_status',
					security: BackupEaseAjaxObj.security.restoreStatus
				},
				success: function( response ) {
					if ( ! response.success ) {
						return;
					}

					const state = response.data;
					BackupEase.applyRestoreState( state );

					if ( state.status === 'complete' || state.status === 'error' || state.status === 'idle' ) {
						BackupEase.stopRestorePolling();
						BackupEase.finishUndo( state );
						return;
					}

					if ( state.progress === BackupEase.restoreLastProgress ) {
						BackupEase.restoreStallCount++;
					}
					else {
						BackupEase.restoreStallCount   = 0;
						BackupEase.restoreLastProgress = state.progress;
					}

					if ( BackupEase.restoreStallCount >= 4 ) {
						BackupEase.restoreStallCount = 0;
						BackupEase.nudgeRestore();
					}
				},
				error: function() {
					BackupEase.restoreStallCount = 0;
				}
			} );
		},

		/**
		 * Advance the restore by one step from the browser.
		 */
		nudgeRestore: function() {
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_process_restore_step',
					security: BackupEaseAjaxObj.security.processRestoreStep
				},
				success: function( response ) {
					if ( response.success ) {
						BackupEase.applyRestoreState( response.data );
					}
				}
			} );
		},

		/**
		 * Show the current restore state on screen.
		 *
		 * @param {Object} state Public restore state from the server.
		 */
		applyRestoreState: function( state ) {
			if ( ! state ) {
				return;
			}

			const running = state.status !== 'complete' && state.status !== 'error' && state.status !== 'idle';

			if ( state.status === 'undoing' ) {
				BackupEase.restoreUndoing = true;
				$( '#backupease-restore-result' ).hide();
			}

			$( '#backupease-restore-progress' ).toggle( running );
			$( '#backupease-restore-cancel' ).toggle( running && state.status !== 'undoing' );
			$( '#backupease-restore-phase' ).text( state.phase || '' );
			$( '#backupease-restore-percent' ).text( ( state.progress || 0 ) + '%' );
			$( '#backupease-restore-bar' ).css( 'width', ( state.progress || 0 ) + '%' );

			if ( state.files_total ) {
				$( '#backupease-restore-detail' ).text( BackupEase.t( 'restoreFilesProgress', '%1$d of %2$d files', state.files_done, state.files_total ) );
			}
			else {
				$( '#backupease-restore-detail' ).text( '' );
			}

			if ( running ) {
				return;
			}

			if ( state.status === 'idle' ) {
				$( '#backupease-restore-result' ).hide();
				return;
			}

			this.showRestoreResult( state );
		},

		/**
		 * Show what happened once a restore or a check has finished.
		 *
		 * @param {Object} state Public restore state from the server.
		 */
		showRestoreResult: function( state ) {
			const $result = $( '#backupease-restore-result' );

			if ( state.status === 'error' ) {
				$( '#backupease-restore-result-title' ).text( BackupEase.t( 'restoreStopped', 'Restore stopped' ) );
				$( '#backupease-restore-result-message' ).text( state.error || BackupEase.t( 'restoreFailedDefault', 'The restore could not be completed.' ) );
				$( '#backupease-restore-result-actions' ).hide();
				$( '#backupease-restore-dismiss' ).show();
				$result.show();
				return;
			}

			if ( state.mode === 'verify' ) {
				const report = state.report || {};
				$( '#backupease-restore-result-title' ).text( BackupEase.t( 'verifyOk', 'This backup can be restored' ) );
				$( '#backupease-restore-result-message' ).text(
					report.files
						? BackupEase.t( 'verifyFiles', 'Checked %1$d files. The archive is readable and complete.', report.files )
						: report.partial
						? BackupEase.t( 'verifyPartial', 'Checked %1$d database tables. This backup holds part of a database rather than a whole site, so restoring it replaces those tables and leaves the rest of your database alone.', ( report.tables || 0 ) )
						: BackupEase.t( 'verifyDb', 'Checked %1$d database tables and %2$d settings. The backup is readable and complete.', ( report.tables || 0 ), ( report.options || 0 ) )
				);
				$( '#backupease-restore-result-actions' ).hide();
				$( '#backupease-restore-dismiss' ).show();
				$result.show();
				return;
			}

			const restored = state.report || {};
			let message    = BackupEase.t( 'restoreDone', 'Your site has been restored. Check that everything looks right, then keep the restore. The old copy is cleared away automatically after a day.' );

			if ( restored.urls_changed ) {
				message += ' ' + BackupEase.t( 'restoreUrlsChanged', 'This backup came from a different web address, so %1$d saved addresses were updated to this one.', restored.urls_changed );
			}

			$( '#backupease-restore-result-title' ).text( BackupEase.t( 'restoreFinished', 'Restore finished' ) );
			$( '#backupease-restore-result-message' ).text( message );
			$( '#backupease-restore-result-actions' ).toggle( !! state.can_undo );
			$( '#backupease-restore-dismiss' ).toggle( ! state.can_undo );
			$result.show();
		},

		/**
		 * Stop a running restore and put the site back.
		 */
		cancelRestore: function( e ) {
			e.preventDefault();

			BackupEase.confirmAction( BackupEase.t( 'confirmStopRestore', 'Stop the restore and put your site back the way it was?' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_cancel_restore',
						security: BackupEaseAjaxObj.security.cancelRestore
					},
					success: function( response ) {
						if ( response.success ) {
							BackupEase.showNotice( 'warning', response.data.message );
						}
					}
				} );
			} );
		},

		/**
		 * Keep a finished restore and clear the undo copy.
		 */
		keepRestore: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget ).prop( 'disabled', true );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_confirm_restore',
					security: BackupEaseAjaxObj.security.confirmRestore
				},
				success: function( response ) {
					if ( response.success ) {
						BackupEase.showNotice( 'success', response.data.message );
						$( '#backupease-restore-result' ).hide();
					}
				},
				complete: function() {
					$button.prop( 'disabled', false );
				}
			} );
		},

		/**
		 * Start putting the site back to how it was before the restore.
		 *
		 * The undo runs in the background the same way a restore does, so this only
		 * kicks it off and then follows it with the restore progress poll.
		 */
		undoRestore: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );

			BackupEase.confirmAction( BackupEase.t( 'confirmUndoRestore', 'Undo the restore and go back to how your site was before it?' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				$button.prop( 'disabled', true );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_undo_restore',
						security: BackupEaseAjaxObj.security.undoRestore
					},
					success: function( response ) {
						if ( response.success ) {
							BackupEase.showNotice( 'warning', response.data.message );
							BackupEase.applyRestoreState( response.data.state );
							BackupEase.startRestorePolling();
						}
						else {
							BackupEase.showNotice( 'error', response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError );
						}
					},
					complete: function() {
						$button.prop( 'disabled', false );
					}
				} );
			} );
		},

		/**
		 * Report the outcome of an undo once the run it was driven by has ended.
		 *
		 * @param {Object} state Public restore state from the server.
		 */
		finishUndo: function( state ) {
			if ( ! BackupEase.restoreUndoing ) {
				return;
			}

			BackupEase.restoreUndoing = false;

			if ( state.undo_error ) {
				BackupEase.showNotice( 'error', state.undo_error );
				return;
			}

			window.location.reload();
		},

		/**
		 * Start timer
		 *
		 * @param {string} timerId        Element id (without '#') to write the elapsed time into.
		 * @param {number} [startTimestamp] Epoch ms to count up from; defaults to now (fresh start).
		 *                                   Pass the backup's actual start time to resume an
		 *                                   in-progress timer with the correct elapsed time.
		 */
		startTimer: function( timerId, startTimestamp ) {
			BackupEase.activeTimerId = timerId || 'progress-timer';
			BackupEase.startTime = startTimestamp || Date.now();

			const renderElapsed = function() {
				const elapsed   = Math.floor( ( Date.now() - BackupEase.startTime ) / 1000 );
				const minutes   = Math.floor( elapsed / 60 );
				const seconds   = elapsed % 60;
				const formatted = String( minutes ).padStart( 2, '0' ) + ':' + String( seconds ).padStart( 2, '0' );
				$( '#' + BackupEase.activeTimerId ).text( formatted );
			};

			renderElapsed();
			BackupEase.timerInterval = setInterval( renderElapsed, 1000 );
		},
		
		/**
		 * Stop timer
		 */
		stopTimer: function() {
			if ( BackupEase.timerInterval ) {
				clearInterval( BackupEase.timerInterval );
				BackupEase.timerInterval = null;
			}
		},
		
		/**
		 * Open or close the menu belonging to the clicked .pwp-menu-toggle.
		 *
		 * Propagation stops here so the document-level closer does not undo the
		 * open in the same click.
		 */
		toggleMenu: function( e ) {
			e.preventDefault();
			e.stopPropagation();

			const $toggle = $( e.currentTarget );
			const $menu   = $toggle.closest( '.pwp-menu' );
			const $panel  = $menu.children( '.pwp-menu-panel' );
			const wasOpen = 'true' === $toggle.attr( 'aria-expanded' );

			BackupEase.closeMenus();

			if ( wasOpen || 0 === $panel.length ) {
				return;
			}

			$toggle.attr( 'aria-expanded', 'true' );
			$panel
				.data( 'pwpHome', $menu[ 0 ] )
				.appendTo( $toggle.closest( '.pwp-app' ) )
				.prop( 'hidden', false );
			BackupEase.positionMenu( $toggle, $panel );
		},

		/**
		 * Place an open menu panel under its toggle, flipping it up or pulling
		 * it inwards when it would fall outside the viewport.
		 *
		 * The panel is position:fixed and moved to the app root while open,
		 * precisely so it can escape the Recent Backups table's horizontally
		 * scrolling wrapper, which would otherwise clip it. That means it does
		 * not travel with the page, so it is measured and placed on every open
		 * and closed on scroll. When there is not enough room on the chosen
		 * side its height is capped, never its position - a clamped top would
		 * leave the panel floating hundreds of pixels away from its button.
		 *
		 * @param {jQuery} $toggle The toggle button.
		 * @param {jQuery} $panel  The panel, already visible so it can be measured.
		 */
		positionMenu: function( $toggle, $panel ) {
			const rect   = $toggle[ 0 ].getBoundingClientRect();
			const margin = 8;
			const gap    = 4;
			const width  = $panel.outerWidth();
			const height = $panel.outerHeight();
			const below  = window.innerHeight - rect.bottom - gap - margin;
			const above  = rect.top - gap - margin;

			let left = rect.left;
			let top  = rect.bottom + gap;

			if ( left + width > window.innerWidth - margin ) {
				left = Math.max( margin, window.innerWidth - width - margin );
			}

			if ( height > below && above > below ) {
				$panel.css( 'max-height', above + 'px' );
				top = rect.top - Math.min( height, above ) - gap;
			} else if ( height > below ) {
				$panel.css( 'max-height', below + 'px' );
			}

			$panel.css( { top: top + 'px', left: left + 'px' } );
		},

		/**
		 * Close the open menu and return its panel to the .pwp-menu it came
		 * from, so the next open finds it as a child again.
		 */
		closeMenus: function() {
			const $panels = $( '.pwp-app > .pwp-menu-panel' );

			if ( 0 === $panels.length ) {
				return;
			}

			$( '.pwp-menu-toggle[aria-expanded="true"]' ).attr( 'aria-expanded', 'false' );

			$panels.each( function() {
				const $panel = $( this );

				$panel.prop( 'hidden', true ).css( { top: '', left: '', 'max-height': '' } );
				$panel.appendTo( $panel.data( 'pwpHome' ) ).removeData( 'pwpHome' );
			} );
		},

		/**
		 * Close open menus on any click outside them, and on a menu item, but
		 * not on a click inside a panel that missed an item - scrolling a long
		 * provider list must not dismiss it.
		 *
		 * The close is deferred because closing moves the panel back into its
		 * .pwp-menu, and relocating a download link mid-click can cancel the
		 * navigation it was about to start.
		 */
		onDocumentClick: function( e ) {
			const $target = $( e.target );

			if ( $target.closest( '.pwp-menu-panel' ).length && ! $target.closest( '.pwp-menu-item' ).length ) {
				return;
			}

			window.setTimeout( BackupEase.closeMenus, 0 );
		},

		/**
		 * Close the open menu on Escape and hand focus back to its toggle.
		 */
		onMenuKeydown: function( e ) {
			if ( 'Escape' !== e.key ) {
				return;
			}

			const $open = $( '.pwp-menu-toggle[aria-expanded="true"]' );

			if ( 0 === $open.length ) {
				return;
			}

			BackupEase.closeMenus();
			$open.first().trigger( 'focus' );
		},

		/**
		 * Delete from specific provider
		 */
		deleteFromProvider: function( e ) {
			e.preventDefault();
			
			const $link = $( e.currentTarget );
			const backupId = $link.data( 'backup-id' );
			const provider = $link.data( 'provider' );
			const providerLabel = $link.data( 'label' ) || ( provider === 'local' ? 'Local' : provider.charAt( 0 ).toUpperCase() + provider.slice( 1 ) );
			
			BackupEase.confirmAction( BackupEase.t( 'confirmDeleteFromProvider', 'Are you sure you want to delete this backup from %1$s? This action cannot be undone.', providerLabel ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				// Close dropdown
				$link.closest( '.backupease-delete-dropdown' ).removeClass( 'active' );

				const $row = $link.closest( 'tr' );
				const $actionsCell = $row.find( 'td.backupease-backup-actions' );
				const $allDeleteBtns = $row.find( '.backupease-delete-from-provider' );
				const originalHtml = $link.html();

				// Disable all delete buttons in this row and show spinner on clicked button
				$allDeleteBtns.prop( 'disabled', true );
				$link.html( '<span class="dashicons dashicons-update spin"></span>' );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_delete_backup',
						security: BackupEaseAjaxObj.security.deleteBackup,
						backup_id: backupId,
						provider: provider
					},
					success: function( response ) {
						if ( response.success ) {
							BackupEase.showNotice( 'success', response.data.message || BackupEase.t( 'deletedFromProvider', 'Backup deleted from %1$s', providerLabel ) );

							if ( response.data.removed_completely ) {
								// Backup was removed from all storage - remove the row
								$row.fadeOut( function() {
									$( this ).remove();
									// Reload the table like the bulk delete does.
									BackupEase.refreshRecentBackups();
								} );
							}
							else {
								// Backup still exists in other storage - refresh the table to update badges
								setTimeout( function() {
									BackupEase.refreshRecentBackups();
								}, 800 );
							}
						}
						else {
							const message = response.data && response.data.message ? response.data.message : BackupEase.t( 'deleteFailed', 'Failed to delete backup' );
							const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"></p>' ).append( '<span class="dashicons dashicons-warning"></span> ' ).append( document.createTextNode( message ) );
							$actionsCell.append( $err );
							setTimeout( function() {
								$err.fadeOut( function() {
									$( this ).remove();
								} );
							}, 15000 );
							$link.html( originalHtml );
						}
					},
					error: function() {
						const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"></p>' ).append( '<span class="dashicons dashicons-warning"></span> ' ).append( document.createTextNode( BackupEaseAjaxObj.i18n.unknownError ) );
						$actionsCell.append( $err );
						setTimeout( function() {
							$err.fadeOut( function() {
								$( this ).remove();
							} );
						}, 15000 );
						$link.html( originalHtml );
					},
					complete: function() {
						$allDeleteBtns.prop( 'disabled', false );
					}
				} );
			} );
		},

		/**
		 * In-flight uploads, keyed '{backupId}:{provider}'.
		 *
		 * Every upload owns its own card, poll interval, timer and log. None of this
		 * may live on BackupEase.progressContainer / activeTimerId: those are single
		 * -valued globals shared with the backup progress bar, so a second upload
		 * used to hijack the first one's card and reset it.
		 *
		 * @type {Object.<string, Object>}
		 */
		activeUploads: {},

		/**
		 * Number of consecutive 'not_found' polls before an upload is given up on.
		 *
		 * The worker seeds its transient before doing anything, so a run of misses
		 * means it died before writing - without this the card would poll forever.
		 */
		UPLOAD_MISS_LIMIT: 3,

		/**
		 * Human-readable label for a storage provider slug.
		 *
		 * @param {string} provider Provider slug.
		 * @return {string} Display label.
		 */
		providerLabel: function( provider ) {
			const labels = BackupEaseAjaxObj.storageLabels || {};
			if ( labels[ provider ] ) {
				return labels[ provider ];
			}
			return provider.charAt( 0 ).toUpperCase() + provider.slice( 1 ).replace( /drive/i, 'Drive' );
		},

		/**
		 * Build (or return the existing) progress card for one upload.
		 *
		 * @param {string} key      Upload key, '{backupId}:{provider}'.
		 * @param {string} provider Provider slug.
		 * @return {jQuery} The card element.
		 */
		_buildUploadCard: function( key, provider ) {
			const existing = BackupEase.activeUploads[ key ];
			if ( existing && existing.$card && existing.$card.length ) {
				return existing.$card;
			}

			const template = document.getElementById( 'backupease-upload-card-template' );
			const $card    = $( template.content.cloneNode( true ) ).children().first();

			$card.attr( 'data-upload-key', key );
			$card.find( '.be-upload-card-title' ).text(
				( BackupEaseAjaxObj.i18n.uploadingTo || 'Uploading to' ) + ' ' + BackupEase.providerLabel( provider )
			);

			$( '#backupease-upload-progress-stack' ).append( $card );

			return $card;
		},

		/**
		 * Append a log line to one upload's own card.
		 *
		 * Deliberately not BackupEase._appendLogLine(), which writes to the shared
		 * global container and mirrors into #dashboard-progress-log - an upload has
		 * nothing to do with the Dashboard backup indicator.
		 *
		 * @param {jQuery} $card Card element.
		 * @param {string} msg   Message text.
		 * @param {string} cls   Optional modifier class: 'ok', 'warn', 'err'.
		 * @return {void}
		 */
		_appendUploadLog: function( $card, msg, cls ) {
			const $log = $card.find( '.progress-log' );
			if ( ! $log.length ) {
				return;
			}

			const $line = $( '<div class="log-line">' )
				.append( $( '<span class="ts">' ).text( new Date().toLocaleTimeString( 'en-US', { hour12: false } ) ) )
				.append( $( '<span class="msg">' ).text( msg ) );

			if ( cls ) {
				$line.addClass( cls );
			}

			$log.append( $line );
			$log[ 0 ].scrollTop = $log[ 0 ].scrollHeight;
		},

		/**
		 * Tear down one upload: stop its interval, forget it, restore its button.
		 *
		 * @param {string}  key          Upload key.
		 * @param {boolean} restoreButton Whether to re-enable the originating button.
		 * @return {void}
		 */
		_teardownUpload: function( key, restoreButton ) {
			const upload = BackupEase.activeUploads[ key ];
			if ( ! upload ) {
				return;
			}

			if ( upload.pollInterval ) {
				clearInterval( upload.pollInterval );
			}
			if ( upload.timerInterval ) {
				clearInterval( upload.timerInterval );
			}

			if ( restoreButton && upload.$btn && upload.$btn.length ) {
				upload.$btn.html( upload.originalHtml ).prop( 'disabled', false );
			}

			delete BackupEase.activeUploads[ key ];
		},

		/**
		 * True when no upload for this backup is still running.
		 *
		 * @param {number|string} backupId Backup post ID.
		 * @return {boolean} Whether the row is now idle.
		 */
		_isBackupRowIdle: function( backupId ) {
			const prefix = String( backupId ) + ':';
			return ! Object.keys( BackupEase.activeUploads ).some( function( key ) {
				return 0 === key.indexOf( prefix );
			} );
		},

		/**
		 * Retry / on-demand upload to a storage provider.
		 *
		 * Each click gets its own card in #backupease-upload-progress-stack, its own
		 * poll loop against a per-provider transient, and its own Cancel button, so
		 * any number of destinations can upload in parallel without interfering.
		 * The server caps how many actually run at once (see aggressiveness); anything
		 * over the cap reports 'queued' and starts on its own when a slot frees up.
		 *
		 * Flow:
		 *   1. Create the card and start polling backupease_get_upload_progress.
		 *   2. Fire one POST to backupease_retry_upload (returns immediately, either
		 *      dispatched or queued).
		 *   3. Background worker runs the upload server-to-server.
		 *   4. Polling drives the card to 'complete' or 'error'.
		 */
		retryUpload: function( e ) {
			e.preventDefault();

			const $btn     = $( e.currentTarget );
			const backupId = $btn.data( 'backup-id' );
			const provider = $btn.data( 'provider' );
			const key      = String( backupId ) + ':' + provider;

			// Guard against a double-click while this destination is already running.
			if ( BackupEase.activeUploads[ key ] ) {
				return;
			}

			const $card = BackupEase._buildUploadCard( key, provider );

			const upload = {
				$card:         $card,
				$btn:          $btn,
				originalHtml:  $btn.html(),
				backupId:      backupId,
				provider:      provider,
				startedAt:     Date.now(),
				lastPhase:     '',
				misses:        0,
				cancelling:    false,
				pollInterval:  null,
				timerInterval: null,
			};
			BackupEase.activeUploads[ key ] = upload;

			$card.show();
			$btn.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span>' );

			BackupEase._appendUploadLog(
				$card,
				( BackupEaseAjaxObj.i18n.startingUploadTo || 'Starting upload to' ) + ' ' + BackupEase.providerLabel( provider ) + '\u2026',
				''
			);

			$( 'html, body' ).animate( { scrollTop: $card.offset().top - 40 }, 300 );

			// Per-card elapsed timer. The shared startTimer()/stopTimer() pair tracks a
			// single activeTimerId, so concurrent cards would fight over it.
			upload.timerInterval = setInterval( function() {
				const elapsed = Math.floor( ( Date.now() - upload.startedAt ) / 1000 );
				const mm      = String( Math.floor( elapsed / 60 ) ).padStart( 2, '0' );
				const ss      = String( elapsed % 60 ).padStart( 2, '0' );
				$card.find( '.be-upload-card-timer' ).text( mm + ':' + ss );
			}, 1000 );

			// --- Terminal states -------------------------------------------------
			const finish = function( cssClass, hideAfterMs ) {
				$card.addClass( cssClass );
				$card.find( '.backupease-upload-cancel' ).hide();
				setTimeout( function() {
					$card.fadeOut( function() {
						$card.remove();
					} );
				}, hideAfterMs );
			};

			// hint: set when the upload kept stopping after every automatic restart
			// and a lower Server Resource Aggressiveness may help. The card stays up
			// longer so it can be read.
			const onUploadError = function( message, hint ) {
				const text = message || BackupEaseAjaxObj.i18n.uploadFailed || 'Upload failed';

				// Already finished (a late poll or the dispatch callback fired too): one notice only.
				if ( ! BackupEase.activeUploads[ key ] ) {
					return;
				}

				BackupEase._teardownUpload( key, true );
				BackupEase._appendUploadLog( $card, text, 'err' );

				// A sibling upload for this backup may have succeeded; pull in its row,
				// but only once nothing for this backup is still running.
				if ( BackupEase._isBackupRowIdle( backupId ) ) {
					BackupEase.refreshRecentBackups();
				}

				if ( hint ) {
					BackupEase._appendUploadLog( $card, hint, 'warn' );
					BackupEase.showNotice( 'error', text + ' ' + hint );
					finish( 'backupease-progress-error', 30000 );
					return;
				}

				finish( 'backupease-progress-error', 5000 );
			};

			const onUploadCancelled = function() {
				if ( ! BackupEase.activeUploads[ key ] ) {
					return;
				}

				BackupEase._teardownUpload( key, true );
				BackupEase._appendUploadLog( $card, BackupEaseAjaxObj.i18n.uploadCancelled || 'Upload cancelled', 'warn' );
				finish( 'backupease-progress-error', 3000 );

				if ( BackupEase._isBackupRowIdle( backupId ) ) {
					BackupEase.refreshRecentBackups();
				}
			};

			const onUploadComplete = function( state ) {
				BackupEase._teardownUpload( key, false );

				$card.find( '.pct' ).text( '100%' );
				$card.find( '.progress-bar-fill' ).css( 'width', '100%' );
				BackupEase._appendUploadLog( $card, state.phase || BackupEaseAjaxObj.i18n.uploadComplete || 'Upload complete', 'ok' );
				finish( 'backupease-progress-complete', 3000 );

				BackupEase.showNotice( 'success', state.message || BackupEaseAjaxObj.i18n.uploadComplete || 'Upload complete' );

				// Re-fetch the server-rendered row, but only once this backup has no
				// other upload still running - refreshing mid-flight would replace a
				// sibling upload's button while it is still transferring.
				if ( BackupEase._isBackupRowIdle( backupId ) ) {
					BackupEase.refreshRecentBackups();
				}
			};

			// --- Cancel: ask the server to stop the transfer ----------------------
			// A running worker only notices between chunks, so the card stays up and
			// polling reports the stop when it gets there. An upload still waiting in
			// the queue is dropped immediately and answers 'cancelled', which is
			// terminal right here.
			$card.find( '.backupease-upload-cancel' ).on( 'click', function( evt ) {
				evt.preventDefault();

				const $cancelBtn = $( this );

				BackupEase.confirmAction( BackupEaseAjaxObj.i18n.confirmCancelUpload || 'Stop this upload?' ).then( function( ok ) {
					if ( ! ok ) {
						return;
					}

					// The upload may have ended while the question was open.
					if ( BackupEase.activeUploads[ key ] !== upload || upload.cancelling ) {
						return;
					}

					const restoreCancelBtn = function() {
						upload.cancelling = false;
						$cancelBtn.prop( 'disabled', false )
							.find( '.be-upload-cancel-label' )
							.text( BackupEaseAjaxObj.i18n.cancelUpload || 'Cancel' );
						BackupEase.showNotice(
							'error',
							BackupEaseAjaxObj.i18n.uploadCancelFailed || 'Could not cancel the upload. Please try again.'
						);
					};

					upload.cancelling = true;
					$cancelBtn.prop( 'disabled', true )
						.find( '.be-upload-cancel-label' )
						.text( BackupEaseAjaxObj.i18n.cancellingUpload || 'Cancelling…' );

					$.ajax( {
						url: BackupEaseAjaxObj.ajaxUrl,
						type: 'POST',
						data: {
							action:    'backupease_cancel_upload',
							security:  BackupEaseAjaxObj.security.cancelUpload,
							backup_id: backupId,
							provider:  provider,
						},
						success: function( response ) {
							if ( ! response.success ) {
								restoreCancelBtn();
								return;
							}

							if ( 'cancelling' === ( response.data && response.data.status ) ) {
								BackupEase._appendUploadLog(
									$card,
									BackupEaseAjaxObj.i18n.cancellingUpload || 'Cancelling…',
									'warn'
								);
								return;
							}

							onUploadCancelled();
						},
						error: function() {
							restoreCancelBtn();
						}
					} );
				} );
			} );

			// --- Poll progress (short-lived requests, no proxy timeout) -----------
			const pollProgress = function() {
				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action:    'backupease_get_upload_progress',
						security:  BackupEaseAjaxObj.security.getUploadProgress,
						backup_id: backupId,
						provider:  provider,
					},
					success: function( response ) {
						if ( ! response.success ) {
							return; // Transient read error - keep polling.
						}

						const state = response.data;

						if ( 'not_found' === state.status ) {
							upload.misses++;
							if ( upload.misses >= BackupEase.UPLOAD_MISS_LIMIT ) {
								// A cancel that took the worker down before it could write
								// its closing state is a cancel, not a failure.
								if ( upload.cancelling ) {
									onUploadCancelled();
								} else {
									onUploadError( BackupEaseAjaxObj.i18n.uploadFailed || 'Upload failed' );
								}
							}
							return;
						}
						upload.misses = 0;

						const pct = Math.round( state.progress || 0 );
						$card.find( '.pct' ).text( pct + '%' );
						$card.find( '.progress-bar-fill' ).css( 'width', pct + '%' );

						// Log each distinct phase change; append byte context when available.
						if ( state.phase && state.phase !== upload.lastPhase && 'error' !== state.status ) {
							let msg = state.phase;
							if ( state.uploaded && state.total && state.total > 0 ) {
								msg += ' (' + BackupEase.formatBytes( state.uploaded ) + ' / ' + BackupEase.formatBytes( state.total ) + ')';
							}
							BackupEase._appendUploadLog( $card, msg, '' );
							upload.lastPhase = state.phase;
						}

						if ( 'complete' === state.status ) {
							onUploadComplete( state );
						} else if ( 'cancelled' === state.status ) {
							onUploadCancelled();
						} else if ( 'error' === state.status ) {
							onUploadError( state.phase || BackupEaseAjaxObj.i18n.uploadFailed || 'Upload failed', state.hint || '' );
						}
					},
					error: function() {
						// Transient network error - keep polling.
					}
				} );
			};

			pollProgress();
			upload.pollInterval = setInterval( pollProgress, 5000 );

			// --- Fire the dispatch request - returns immediately, started or queued ---
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action:    'backupease_retry_upload',
					security:  BackupEaseAjaxObj.security.retryUpload,
					backup_id: backupId,
					provider:  provider,
				},
				success: function( response ) {
					if ( ! response.success ) {
						const msg = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						onUploadError( msg );
						return;
					}
					if ( 'queued' === ( response.data && response.data.status ) ) {
						BackupEase._appendUploadLog(
							$card,
							BackupEaseAjaxObj.i18n.uploadQueued || 'Queued - waiting for a free upload slot\u2026',
							'warn'
						);
					}
					// Polling drives the UI from here.
				},
				error: function() {
					onUploadError( BackupEaseAjaxObj.i18n.unknownError || 'Failed to start upload' );
				}
			} );
		},
		
		/**
		 * Delete from all providers
		 */
		deleteFromAll: function( e ) {
			e.preventDefault();
			
			const $link = $( e.currentTarget );
			const backupId = $link.data( 'backup-id' );
			
			BackupEase.confirmAction( BackupEase.t( 'confirmDeleteAll', BackupEase.t( 'confirmDeleteAll', 'Are you sure you want to delete this backup from all storage locations? This action cannot be undone.' ) ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				// Close dropdown
				$link.closest( '.backupease-delete-dropdown' ).removeClass( 'active' );

				const $row = $link.closest( 'tr' );
				const $actionsCell = $row.find( 'td.backupease-backup-actions' );
				const $allDeleteBtns = $row.find( '.backupease-delete-from-provider' );
				const originalHtml = $link.html();

				// Disable all delete buttons in this row and show spinner on clicked button
				$allDeleteBtns.prop( 'disabled', true );
				$link.html( '<span class="dashicons dashicons-update spin"></span>' );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_delete_backup',
						security: BackupEaseAjaxObj.security.deleteBackup,
						backup_id: backupId,
						provider: 'all'
					},
					success: function( response ) {
						if ( response.success ) {
							BackupEase.showNotice( 'success', response.data.message || BackupEase.t( 'deletedAll', 'Backup deleted from all storage locations' ) );
							$row.fadeOut( function() {
								$( this ).remove();
								// Reload the table like the bulk delete does, so the page, the
								// pagination and the Delete selected count stay right.
								BackupEase.refreshRecentBackups();
							} );
						}
						else {
							const message = response.data && response.data.message ? response.data.message : BackupEase.t( 'deleteFailed', 'Failed to delete backup' );
							const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"></p>' ).append( '<span class="dashicons dashicons-warning"></span> ' ).append( document.createTextNode( message ) );
							$actionsCell.append( $err );
							setTimeout( function() {
								$err.fadeOut( function() {
									$( this ).remove();
								} );
							}, 15000 );
							$link.html( originalHtml );
						}
					},
					error: function() {
						const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"></p>' ).append( '<span class="dashicons dashicons-warning"></span> ' ).append( document.createTextNode( BackupEaseAjaxObj.i18n.unknownError ) );
						$actionsCell.append( $err );
						setTimeout( function() {
							$err.fadeOut( function() {
								$( this ).remove();
							} );
						}, 15000 );
						$link.html( originalHtml );
					},
					complete: function() {
						$allDeleteBtns.prop( 'disabled', false );
					}
				} );
			} );
		},
		
		/**
		 * Handle Local retention policy change
		 */
		handleRetentionLocalPolicyChange: function() {
			const policy = $( '#retention-local-policy' ).val();
			const $countRow = $( '#retention-local-count-row' );
			const $daysRow = $( '#retention-local-days-row' );
			
			// Show/hide fields based on policy
			if ( 'count' === policy ) {
				$countRow.show();
				$daysRow.hide();
			}
			else if ( 'days' === policy ) {
				$countRow.hide();
				$daysRow.show();
			}
			else if ( 'both' === policy ) {
				$countRow.show();
				$daysRow.show();
			}
		},
		
		/**
		 * Handle Local retention enabled change
		 */
		handleRetentionLocalEnabledChange: function() {
			const isEnabled = $( '#retention-local-enabled' ).is( ':checked' );
			const $policyRow = $( '#retention-local-policy-row' );
			const $countRow = $( '#retention-local-count-row' );
			const $daysRow = $( '#retention-local-days-row' );
			
			if ( isEnabled ) {
				$policyRow.show();
				// Trigger policy change to show correct fields
				BackupEase.handleRetentionLocalPolicyChange();
			}
			else {
				$policyRow.hide();
				$countRow.hide();
				$daysRow.hide();
			}
		},
		
		/**
		 * Handle Google Drive retention policy change
		 */
		handleRetentionGoogleDrivePolicyChange: function() {
			const policy = $( '#retention-googledrive-policy' ).val();
			const $countRow = $( '#retention-googledrive-count-row' );
			const $daysRow = $( '#retention-googledrive-days-row' );
			
			// Show/hide fields based on policy
			if ( 'count' === policy ) {
				$countRow.show();
				$daysRow.hide();
			}
			else if ( 'days' === policy ) {
				$countRow.hide();
				$daysRow.show();
			}
			else if ( 'both' === policy ) {
				$countRow.show();
				$daysRow.show();
			}
		},
		
		/**
		 * Handle Google Drive retention enabled change
		 */
		handleRetentionGoogleDriveEnabledChange: function() {
			const isEnabled = $( '#retention-googledrive-enabled' ).is( ':checked' );
			const $policyRow = $( '#retention-googledrive-policy-row' );
			const $countRow = $( '#retention-googledrive-count-row' );
			const $daysRow = $( '#retention-googledrive-days-row' );
			
			if ( isEnabled ) {
				$policyRow.show();
				// Trigger policy change to show correct fields
				BackupEase.handleRetentionGoogleDrivePolicyChange();
			}
			else {
				$policyRow.hide();
				$countRow.hide();
				$daysRow.hide();
			}
		},
		
		/**
		 * Handle storage provider change
		 */
		handleStorageProviderChange: function() {
			const isGoogleDriveChecked = $( '#storage-googledrive' ).is( ':checked' );
			const $googleDriveSettings = $( '#googledrive-settings' );
			
			if ( isGoogleDriveChecked ) {
				$googleDriveSettings.slideDown();
			}
			else {
				$googleDriveSettings.slideUp();
			}
		},
		
		/**
		 * Generic handler: show/hide a section based on a checkbox with data-show-section attribute
		 */
		handleShowSection: function( e ) {
			const sectionId = $( e.currentTarget ).data( 'show-section' );
			if ( $( e.currentTarget ).is( ':checked' ) ) {
				$( sectionId ).slideDown();
			}
			else {
				$( sectionId ).slideUp();
			}
		},

		/**
		 * Test the S3 settings in the form. A blank secret means the saved one.
		 * The verdict is shown on the S3 card only.
		 */
		testS3Connection: function( e ) {
			e.preventDefault();

			const $button = $( e.currentTarget );
			const $result = $( '#backupease-s3-test-result' );
			const data = {
				action: 'backupease_test_storage',
				security: BackupEaseAjaxObj.security.testStorage,
				provider: 's3compatible'
			};

			$( '#s3compatible-settings [data-s3-field]' ).each( function() {
				data[ $( this ).data( 's3-field' ) ] = $( this ).val();
			} );

			$button.prop( 'disabled', true );
			$result.removeClass( 'pwp-alert-success pwp-alert-fail' ).text( $button.data( 'testing-label' ) ).prop( 'hidden', false );

			$.post( BackupEaseAjaxObj.ajaxUrl, data )
				.done( function( response ) {
					const ok = !! ( response && response.success );
					const message = response && response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
					$result.text( message ).addClass( ok ? 'pwp-alert-success' : 'pwp-alert-fail' );
				} )
				.fail( function() {
					$result.text( BackupEaseAjaxObj.i18n.unknownError ).addClass( 'pwp-alert-fail' );
				} )
				.always( function() {
					$button.prop( 'disabled', false );
				} );
		},

		/**
		 * Validate Google Drive credentials
		 *
		 * The credential inputs only render in the setup wizard - once Google
		 * Drive is connected, or the connection is in an error state, they are
		 * absent from the DOM. Bail before touching the connect button so the
		 * error state's "Reconnect" button is left enabled.
		 */
		validateGoogleDriveCredentials: function() {
			const $clientId     = $( '#google-drive-client-id' );
			const $clientSecret = $( '#google-drive-client-secret' );
			const $connectBtn   = $( '#connect-googledrive-btn' );

			if ( ! $clientId.length || ! $clientSecret.length || ! $connectBtn.length ) {
				return;
			}

			if ( $clientId.val().trim() && ( $clientSecret.val().trim() || '1' === $clientSecret.attr( 'data-saved' ) ) ) {
				$connectBtn.prop( 'disabled', false );
			}
			else {
				$connectBtn.prop( 'disabled', true );
			}
		},

		/**
		 * Show a specific step of a setup wizard card.
		 *
		 * Wizard visibility is CSS-driven (only the .is-active step is visible
		 * in wizard mode), so this just flips classes and updates the rail
		 * label. Advanced mode ignores the step index - it shows the steps
		 * marked as advanced unconditionally.
		 *
		 * Scoped to a single card rather than every .gd-wizard-card on the
		 * page: Pro adds a second wizard for Dropbox, and a global selector
		 * would step both of them in lockstep. The step count comes from the
		 * card's own rail so wizards of different lengths can coexist.
		 *
		 * @param {number} step  Target step number (1-based)
		 * @param {jQuery} $card Wizard card to act on; defaults to the first one on the page
		 */
		gdWizardShowStep: function( step, $card ) {
			$card = ( $card && $card.length ) ? $card : $( '.gd-wizard-card' ).first();
			if ( ! $card.length ) {
				return;
			}

			const maxStep = $card.find( '.gd-rail-pill' ).length || 1;
			const stepNum = Math.min( maxStep, Math.max( 1, parseInt( step, 10 ) || 1 ) );
			$card.attr( 'data-current-step', String( stepNum ) );

			$card.find( '.gd-step' ).removeClass( 'is-active' );
			$card.find( '.gd-step[data-step="' + stepNum + '"]' ).addClass( 'is-active' );

			// Rail: mark current + past pills.
			$card.find( '.gd-rail-pill' ).each( function() {
				const $pill = $( this );
				const pillStep = parseInt( $pill.attr( 'data-step' ), 10 );
				$pill.removeClass( 'is-active is-past' );
				if ( pillStep === stepNum ) {
					$pill.addClass( 'is-active' );
				}
				else if ( pillStep < stepNum ) {
					$pill.addClass( 'is-past' );
				}
			} );

			$card.find( '.gd-rail-current' ).text( String( stepNum ) );

			// Scroll the card into view when advancing to keep the active step
			// above the fold; skip on initial page-load (which fires no click).
			const cardEl = $card.get( 0 );
			if ( cardEl && cardEl.scrollIntoView ) {
				cardEl.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
			}
		},

		/**
		 * Advance the wizard by one step (or to the data-next target).
		 *
		 * @param {Event} e Click event
		 */
		gdWizardStepNext: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const next = parseInt( $btn.data( 'next' ), 10 );
			if ( next ) {
				this.gdWizardShowStep( next, $btn.closest( '.gd-wizard-card' ) );
			}
		},

		/**
		 * Move the wizard back one step (or to the data-prev target).
		 *
		 * @param {Event} e Click event
		 */
		gdWizardStepBack: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const prev = parseInt( $btn.data( 'prev' ), 10 );
			if ( prev ) {
				this.gdWizardShowStep( prev, $btn.closest( '.gd-wizard-card' ) );
			}
		},

		/**
		 * Toggle between guided wizard and flat advanced form.
		 *
		 * Only the card the button belongs to changes mode, so switching the
		 * Dropbox card to the advanced form leaves the Google Drive card alone.
		 *
		 * @param {Event} e Click event
		 */
		gdWizardModeToggle: function( e ) {
			e.preventDefault();
			const $btn   = $( e.currentTarget );
			const target = $btn.data( 'target' );
			if ( 'wizard' === target || 'advanced' === target ) {
				$btn.closest( '.gd-wizard-card' ).attr( 'data-mode', target );
			}
		},

		/**
		 * Toggle the connected-state settings panel opened by a provider's
		 * "Settings" button (e.g. Google Drive's Folder ID field, hidden
		 * behind the setup wizard once the provider is connected).
		 *
		 * @param {Event} e Click event
		 */
		gdSettingsToggle: function( e ) {
			e.preventDefault();
			const $btn   = $( e.currentTarget );
			const $panel = $( '#' + $btn.attr( 'aria-controls' ) );
			if ( ! $panel.length ) {
				return;
			}
			const isOpen = ! $panel.prop( 'hidden' );
			$panel.prop( 'hidden', isOpen );
			$btn.attr( 'aria-expanded', isOpen ? 'false' : 'true' );
		},

		/**
		 * Add "Choose folder" under the connected Google Drive Folder ID box.
		 *
		 * The box only exists once Drive is connected, so the picker always has
		 * a token to list and create folders with. Choosing a folder fills the
		 * box; Save Settings still saves it, as before.
		 */
		initGdFolderPicker: function() {
			const $input = $( '#google-drive-folder-id-connected' );
			if ( ! $input.length ) {
				return;
			}
			// IDs are Latin text; in RTL a trailing dash would otherwise jump to the left.
			$input.attr( 'dir', 'ltr' );

			const $btn = $( '<button type="button" class="pwp-btn-sm gd-folder-pick-btn" aria-expanded="false" aria-controls="gd-folder-picker"></button>' )
				.text( BackupEase.t( 'gdChooseFolder', 'Choose folder' ) );
			const $panel = $( '<div id="gd-folder-picker" class="gd-folder-picker" hidden></div>' );
			const $fieldset = $( '<fieldset class="gd-folder-fieldset"></fieldset>' )
				.append( $( '<legend class="pwp-field-label"></legend>' ).text( BackupEase.t( 'gdFolderListLabel', 'Google Drive folders' ) ) )
				.append( '<div class="gd-folder-list"></div>' );
			const $create = $( '<div class="gd-folder-create"></div>' )
				.append( $( '<label for="gd-new-folder-name" class="pwp-field-label"></label>' ).text( BackupEase.t( 'gdNewFolderLabel', 'New folder name' ) ) )
				.append( '<input type="text" id="gd-new-folder-name" class="pwp-field-input" maxlength="255" autocomplete="off"/>' )
				.append( $( '<button type="button" class="pwp-btn-sm gd-folder-create-btn"></button>' ).text( BackupEase.t( 'gdCreateFolder', 'Create folder' ) ) );

			$panel
				.append( $fieldset )
				.append( $( '<p class="description"></p>' ).text( BackupEase.t( 'gdFolderHelp', 'Only folders made by BackupEase are listed. Google does not let BackupEase use a folder you made yourself in Drive, so create the folder here.' ) ) )
				.append( $create )
				.append( '<div class="gd-folder-status description" role="status" aria-live="polite"></div>' );

			// Same markup as the wizard's "Test credentials" block, so it looks the same.
			const $testBtn = $( '<button type="button" class="pwp-btn-sm gd-test-storage-btn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 2 4 5v6c0 5 3.4 9.5 8 11 4.6-1.5 8-6 8-11V5z"/></svg><span class="gd-test-label"></span></button>' );
			$testBtn.find( '.gd-test-label' ).text( BackupEase.t( 'gdTestConnection', 'Test connection' ) );
			const $testBlock = $( '<div class="gd-test-block"></div>' )
				.append( $testBtn )
				.append( '<div class="gd-test-verdict" role="status" aria-live="polite"></div>' );

			// After the Folder ID help text, so the panel does not split the box from its help.
			const $help = $input.siblings( '.description' ).first();
			( $help.length ? $help : $input ).after( $btn, $panel );
			// Under the status banner, outside the closed Settings panel, so it shows once Drive is connected.
			$( '#googledrive-connected-settings-panel' ).before( $testBlock );

			$btn.on( 'click', this.gdFolderPickerToggle.bind( this ) );
			$testBtn.on( 'click', this.gdTestStorage.bind( this ) );
			// Settings save by AJAX without a reload, so the saved value moves here.
			$( document ).on( 'backupease:settings_saved', function() {
				$input.prop( 'defaultValue', $input.val() );
			} );
			$panel.on( 'change', 'input[name="backupease_gd_folder_choice"]', function() {
				$input.val( $( this ).val() ).trigger( 'input' ).trigger( 'change' );
				$panel.find( '.gd-folder-status' ).text( BackupEase.t( 'gdFolderChosen', 'Folder chosen. Click Save Settings to use it.' ) );
			} );
			$panel.on( 'click', '.gd-folder-create-btn', this.gdFolderCreate.bind( this ) );
			// Enter in the name box creates the folder instead of submitting the settings form.
			$panel.on( 'keydown', '#gd-new-folder-name', function( e ) {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					$panel.find( '.gd-folder-create-btn' ).trigger( 'click' );
				}
			} );
		},

		/**
		 * Open or close the folder picker, loading the folder list on open.
		 *
		 * @param {Event} e Click event
		 */
		gdFolderPickerToggle: function( e ) {
			e.preventDefault();
			const $btn   = $( e.currentTarget );
			const $panel = $( '#gd-folder-picker' );
			const isOpen = ! $panel.prop( 'hidden' );

			$panel.prop( 'hidden', isOpen );
			$btn.attr( 'aria-expanded', isOpen ? 'false' : 'true' );

			if ( ! isOpen ) {
				this.gdFolderLoad();
			}
		},

		/**
		 * Load the folders BackupEase can use and show them as radio buttons.
		 *
		 * @param {string} [selectId] Folder ID to select, e.g. one just created.
		 */
		gdFolderLoad: function( selectId ) {
			const $panel  = $( '#gd-folder-picker' );
			const $list   = $panel.find( '.gd-folder-list' );
			const $status = $panel.find( '.gd-folder-status' );
			const current = undefined !== selectId ? selectId : String( $( '#google-drive-folder-id-connected' ).val() || '' ).trim();

			$list.empty().append( $( '<p class="description"></p>' ).text( BackupEase.t( 'gdFolderLoading', 'Loading folders…' ) ) );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_list_google_drive_folders',
					security: BackupEaseAjaxObj.security.saveSettings,
					// Listed even when it is not among the folders Google returns.
					current: current
				}
			} ).done( function( response ) {
				$list.empty();

				if ( ! response || ! response.success ) {
					const message = response && response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
					// Shown once, in the list area; the status line below is for folder actions.
					$list.append( $( '<div class="pwp-alert pwp-alert-fail" role="alert"></div>' ).text( message ) );
					$status.text( '' );
					return;
				}

				const folders = [ { id: '', name: BackupEase.t( 'gdFolderRoot', 'My Drive (root)' ) } ].concat( response.data.folders || [] );
				const rows    = [];

				// A filter box only when the list is long.
				if ( folders.length - 1 > 20 ) {
					const $filter = $( '<input type="text" id="gd-folder-filter" class="pwp-field-input" autocomplete="off" spellcheck="false"/>' );
					$list.append(
						$( '<div class="gd-folder-filter"></div>' )
							.append( $( '<label for="gd-folder-filter" class="pwp-field-label"></label>' ).text( BackupEase.t( 'gdFolderFilter', 'Filter folders' ) ) )
							.append( $filter )
					);
					$filter.on( 'input', function() {
						const query = String( $filter.val() || '' ).trim().toLowerCase();
						// The root and the chosen folder always stay visible.
						rows.forEach( function( row ) {
							row.$row.prop( 'hidden', '' !== query && '' !== row.id && ! row.$radio.prop( 'checked' ) && -1 === row.name.indexOf( query ) );
						} );
					} );
					// Enter filters instead of submitting the settings form.
					$filter.on( 'keydown', function( e ) {
						if ( 'Enter' === e.key ) {
							e.preventDefault();
						}
					} );
				}

				folders.forEach( function( folder, index ) {
					const id     = 'gd-folder-choice-' + index;
					const $radio = $( '<input type="radio" name="backupease_gd_folder_choice"/>' )
						.attr( 'id', id )
						.val( folder.id )
						.prop( 'checked', folder.id === current || ( '' !== folder.id && -1 !== current.indexOf( folder.id ) ) );
					const $label = $( '<label></label>' ).attr( 'for', id );
					const name   = String( folder.name );
					const at     = '' !== folder.id ? name.indexOf( folder.id ) : -1;
					if ( -1 === at ) {
						$label.text( name );
					} else {
						// Keep the folder ID left to right inside a right-to-left label.
						$label
							.append( $( '<span></span>' ).text( name.slice( 0, at ) ) )
							.append( $( '<bdi dir="ltr"></bdi>' ).text( folder.id ) )
							.append( $( '<span></span>' ).text( name.slice( at + folder.id.length ) ) );
					}
					const $row   = $( '<div class="gd-folder-option"></div>' )
						.append( $radio )
						.append( $label );
					rows.push( { id: folder.id, name: String( folder.name ).toLowerCase(), $row: $row, $radio: $radio } );
					$list.append( $row );
				} );

				if ( 1 === folders.length ) {
					$list.append( $( '<p class="description"></p>' ).text( BackupEase.t( 'gdFolderNone', 'No folders yet. Create one below.' ) ) );
				}

				if ( response.data.more ) {
					$list.append( $( '<p class="description"></p>' ).text( BackupEase.t( 'gdFolderMore', 'Only the newest 1,000 folders are listed.' ) ) );
				}
			} ).fail( function() {
				$list.empty().append( $( '<div class="pwp-alert pwp-alert-fail" role="alert"></div>' ).text( BackupEaseAjaxObj.i18n.unknownError ) );
				$status.text( '' );
			} );
		},

		/**
		 * Create a Drive folder from the typed name, fill the Folder ID box and select it.
		 *
		 * @param {Event} e Click event
		 */
		gdFolderCreate: function( e ) {
			e.preventDefault();
			const $btn    = $( e.currentTarget );
			const $panel  = $( '#gd-folder-picker' );
			const $name   = $panel.find( '#gd-new-folder-name' );
			const $status = $panel.find( '.gd-folder-status' );
			const name    = String( $name.val() || '' ).trim();

			if ( '' === name ) {
				$status.text( BackupEase.t( 'gdFolderNameNeeded', 'Enter a folder name.' ) );
				$name.trigger( 'focus' );
				return;
			}

			// Disabled while the request runs, so a double click makes one folder.
			$btn.prop( 'disabled', true );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_create_google_drive_folder',
					security: BackupEaseAjaxObj.security.saveSettings,
					name: name
				}
			} ).done( function( response ) {
				if ( ! response || ! response.success || ! response.data || ! response.data.folder ) {
					$status.text( response && response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError );
					return;
				}

				const folderId = response.data.folder.id;
				$( '#google-drive-folder-id-connected' ).val( folderId ).trigger( 'input' ).trigger( 'change' );
				$name.val( '' );
				$status.text( BackupEase.t( 'gdFolderCreated', 'Folder created. Click Save Settings to use it.' ) );
				BackupEase.gdFolderLoad( folderId );
			} ).fail( function() {
				$status.text( BackupEaseAjaxObj.i18n.unknownError );
			} ).always( function() {
				$btn.prop( 'disabled', false );
			} );
		},

		/**
		 * Test the saved Google Drive connection from the connected Settings panel.
		 *
		 * The server tests the saved Folder ID, so an unsaved change asks for
		 * Save Settings first instead of testing the old folder.
		 *
		 * @param {Event} e Click event
		 */
		gdTestStorage: function( e ) {
			e.preventDefault();
			const $btn     = $( e.currentTarget );
			const $verdict = $btn.closest( '.gd-test-block' ).find( '.gd-test-verdict' );
			const $label   = $btn.find( '.gd-test-label' );
			const $input   = $( '#google-drive-folder-id-connected' );
			const i18n     = BackupEaseAjaxObj.i18n || {};
			const original = $label.text();

			$verdict.removeClass( 'is-visible is-ok is-warn is-error is-unknown is-loading' );

			if ( String( $input.val() || '' ) !== String( $input.prop( 'defaultValue' ) || '' ) ) {
				$verdict.addClass( 'is-visible is-warn' ).text( BackupEase.t( 'gdTestSaveFirst', 'Save Settings first, then test.' ) );
				return;
			}

			// Disabled while Drive uploads and deletes the test file, so a double click runs one test.
			$btn.prop( 'disabled', true );
			$label.text( i18n.gdTesting || 'Testing…' );
			$verdict.addClass( 'is-visible is-loading' ).text( i18n.gdTesting || 'Testing…' );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_test_storage',
					provider: 'googledrive',
					security: BackupEaseAjaxObj.security.testStorage
				}
			} ).done( function( response ) {
				const ok      = !! ( response && response.success );
				const message = response && response.data && response.data.message ? response.data.message : ( i18n.unknownError || '' );
				// The server escapes its messages; decode so .text() shows " and ' instead of &quot; and &#039;.
				$verdict.removeClass( 'is-loading' ).addClass( ok ? 'is-ok' : 'is-error' ).text( BackupEase.gdPlainText( message ) );
			} ).fail( function() {
				$verdict.removeClass( 'is-loading' ).addClass( 'is-error' ).text( i18n.gdTestNetworkError || 'Could not reach the server. Try again in a moment.' );
			} ).always( function() {
				$btn.prop( 'disabled', false );
				$label.text( original );
			} );
		},

		/**
		 * Turn an HTML-escaped server message back into plain text.
		 *
		 * A textarea parses its content as text only, so no markup is created.
		 *
		 * @param {string} message Escaped message.
		 * @return {string} Plain text.
		 */
		gdPlainText: function( message ) {
			const area = document.createElement( 'textarea' );
			area.innerHTML = String( message );
			return area.value;
		},

		/**
		 * Copy the value of a readonly input into the clipboard.
		 *
		 * The button carries either data-target (a jQuery selector for the
		 * source input) or data-copy (a literal string). On success the
		 * button briefly swaps its label to a "Copied!" state.
		 *
		 * @param {Event} e Click event
		 */
		copyValue: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const target = $btn.data( 'target' );
			const literal = $btn.data( 'copy' );

			let text = '';
			if ( target ) {
				const $src = $( target );
				if ( $src.length ) {
					text = String( $src.val() != null ? $src.val() : $src.text() );
				}
			}
			if ( ! text && literal != null ) {
				text = String( literal );
			}
			if ( ! text ) {
				return;
			}

			const $label = $btn.find( '.gd-copy-btn-label' );
			const originalLabel = $label.length ? $label.text() : $btn.html();
			const copiedLabel = ( BackupEaseAjaxObj.i18n && BackupEaseAjaxObj.i18n.gdCopied ) || 'Copied!';

			const done = function() {
				$btn.addClass( 'is-copied' );
				if ( $label.length ) {
					$label.text( copiedLabel );
				}
				else {
					$btn.text( copiedLabel );
				}
				setTimeout( function() {
					$btn.removeClass( 'is-copied' );
					if ( $label.length ) {
						$label.text( originalLabel );
					}
					else {
						$btn.html( originalLabel );
					}
				}, 1600 );
			};

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( done ).catch( function() {
					BackupEase.copyLogFallback( text, done );
				} );
			}
			else {
				BackupEase.copyLogFallback( text, done );
			}
		},

		/**
		 * Pre-flight the pasted Google Drive credentials via AJAX probe.
		 *
		 * The server posts a deliberately invalid auth code to Google's token
		 * endpoint; Google's error response tells us exactly what is wrong
		 * (bad creds vs unregistered redirect URI vs everything ok).
		 *
		 * @param {Event} e Click event
		 */
		testGoogleCredentials: function( e ) {
			e.preventDefault();

			const $btn = $( e.currentTarget );

			// Scoped to this button's own test block. Every storage provider now
			// renders a .gd-test-verdict, so a page-wide selector here would write
			// the Google Drive result into all of them at once.
			const $verdict = $btn.closest( '.gd-test-block' ).find( '.gd-test-verdict' );
			const i18n = BackupEaseAjaxObj.i18n || {};

			const clientId = $( '#google-drive-client-id' ).val().trim();
			const $secretField = $( '#google-drive-client-secret' );
			const clientSecret = $secretField.val().trim();

			$verdict.removeClass( 'is-visible is-ok is-warn is-error is-unknown is-loading' );

			if ( ! clientId || ( ! clientSecret && '1' !== $secretField.attr( 'data-saved' ) ) ) {
				$verdict
					.addClass( 'is-visible is-warn' )
					.text( i18n.gdTestMissingCreds || 'Enter both a Client ID and a Client Secret before testing.' );
				return;
			}

			const $label = $btn.find( '.gd-test-label' );
			const originalLabel = $label.length ? $label.text() : $btn.text();
			const testingLabel = i18n.gdTesting || 'Testing…';

			$btn.prop( 'disabled', true );
			if ( $label.length ) {
				$label.text( testingLabel );
			}
			$verdict.addClass( 'is-visible is-loading' ).text( testingLabel );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_test_google_credentials',
					security: BackupEaseAjaxObj.security.testGoogleCredentials,
					client_id: clientId,
					client_secret: clientSecret
				}
			} ).done( function( response ) {
				$verdict.removeClass( 'is-loading' );

				if ( ! response || ! response.success || ! response.data ) {
					const errMsg = response && response.data && response.data.message
						? response.data.message
						: ( i18n.gdTestUnknown || 'Google returned an unexpected response.' );
					$verdict.addClass( 'is-error' ).text( errMsg );
					return;
				}

				const verdict = response.data.verdict || 'unknown';
				const message = response.data.message || '';

				let verdictClass = 'is-unknown';
				if ( 'ok' === verdict )    { verdictClass = 'is-ok'; }
				if ( 'warn' === verdict )  { verdictClass = 'is-warn'; }
				if ( 'error' === verdict ) { verdictClass = 'is-error'; }

				$verdict.addClass( verdictClass ).text( message );
			} ).fail( function() {
				$verdict
					.removeClass( 'is-loading' )
					.addClass( 'is-error' )
					.text( i18n.gdTestNetworkError || 'Could not reach the server. Try again in a moment.' );
			} ).always( function() {
				$btn.prop( 'disabled', false );
				if ( $label.length ) {
					$label.text( originalLabel );
				}
			} );
		},

		/**
		 * Connect to Google Drive
		 */
		connectGoogleDrive: function( e ) {
			e.preventDefault();

			const $connectBtn   = $( '#connect-googledrive-btn' );
			const $clientId     = $( '#google-drive-client-id' );
			const $clientSecret = $( '#google-drive-client-secret' );

			// The wizard renders the credential inputs; the auth-error "Reconnect"
			// state does not, because the credentials are already saved. Fall back to
			// the client ID printed on the button - there is no form to validate, and
			// the secret is never needed client-side.
			let clientId;

			if ( $clientId.length && $clientSecret.length ) {
				clientId = $clientId.val().trim();

				if ( ! clientId || ( ! $clientSecret.val().trim() && '1' !== $clientSecret.attr( 'data-saved' ) ) ) {
					BackupEase.showNotice( 'error', BackupEase.t( 'fillClientCreds', 'Please fill in both Client ID and Client Secret before connecting.' ) );
					return;
				}
			}
			else {
				clientId = ( $connectBtn.attr( 'data-gd-client-id' ) || '' ).trim();

				if ( ! clientId ) {
					BackupEase.showNotice( 'error', BackupEase.t( 'noSavedGdCreds', 'No saved Google Drive credentials were found. Run the guided setup again.' ) );
					return;
				}
			}

			// Disable connect button and show loading state
			const originalHtml = $connectBtn.html();
			$connectBtn.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> ' + BackupEase.t( 'saving', 'Saving...' ) );

			// Listen for successful settings save → redirect to Google OAuth
			$( document ).one( 'backupease:settings_saved', function() {
				const redirectUri = BackupEaseAjaxObj.oauthRedirectUri;
				const scope = 'https://www.googleapis.com/auth/drive.file';
				const authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' +
					'client_id=' + encodeURIComponent( clientId ) +
					'&redirect_uri=' + encodeURIComponent( redirectUri ) +
					'&response_type=code' +
					'&scope=' + encodeURIComponent( scope ) +
					'&access_type=offline' +
					'&prompt=consent' +
					'&state=' + encodeURIComponent( BackupEaseAjaxObj.oauthNonce );

				window.location.href = authUrl;
			} );

			// Listen for settings save error → restore button
			$( document ).one( 'backupease:settings_save_error', function() {
				$connectBtn.prop( 'disabled', false ).html( originalHtml );
			} );

			// Trigger the settings save (reuses existing handleSettingsSave flow)
			$( '#backupease-settings-form' ).trigger( 'submit' );
		},
		
		/**
		 * Disconnect from Google Drive
		 */
		disconnectGoogleDrive: function( e ) {
			e.preventDefault();
			
			const $button = $( e.currentTarget );

			BackupEase.confirmAction( BackupEase.t( 'confirmDisconnectGd', 'Are you sure you want to disconnect from Google Drive? You will need to reconnect to upload backups.' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				const originalText = $button.html();

				$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> ' + BackupEase.t( 'disconnecting', 'Disconnecting...' ) );

				// Tell Google to drop the token first. Whatever it answers, the disconnect goes on.
				let revokeHint = '';

				const saveDisconnect = function() {
					$.ajax( {
						url: BackupEaseAjaxObj.ajaxUrl,
						type: 'POST',
						data: {
							action: 'backupease_save_settings',
							security: BackupEaseAjaxObj.security.saveSettings,
							data: 'backupease[google_drive_token]=&backupease[google_drive_refresh]=&backupease[google_drive_account]='
						},
						success: function( response ) {
							if ( response.success ) {
								if ( revokeHint ) {
									BackupEase.showNotice( 'warning', revokeHint );
								}
								else {
									BackupEase.showNotice( 'success', BackupEase.t( 'disconnectedGd', 'Disconnected from Google Drive successfully' ) );
								}
								setTimeout( function() {
									location.reload();
								}, revokeHint ? 5000 : 1500 );
							}
							else {
								const message = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
								BackupEase.showNotice( 'error', message );
							}
						},
						error: function() {
							BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
						},
						complete: function() {
							$button.prop( 'disabled', false ).html( originalText );
						}
					} );
				};

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_revoke_google_drive',
						security: BackupEaseAjaxObj.security.saveSettings
					}
				} ).done( function( response ) {
					if ( response && response.success && response.data && false === response.data.revoked && response.data.message ) {
						revokeHint = response.data.message;
					}
				} ).fail( function() {
					revokeHint = BackupEase.t( 'revokeFailedGd', 'Disconnected here, but could not tell Google. You can remove access in your Google account.' );
				} ).always( saveDisconnect );
			} );
		},
		
		/**
		 * Load the Backup Log tab: history table + activity log textarea.
		 * Called automatically when the tab becomes active.
		 */
		loadBackupLog: function() {
			this.loadBackupLogHistory();
			this.loadActivityLog();
		},

		/**
		 * Load (or reload) the backup history table.
		 *
		 * @param {number} [page] Page number to load (defaults to 1).
		 */
		loadBackupLogHistory: function( page ) {
			page = page || 1;

			const $tbody = $( '#backupease-log-tbody' );

			// Show loading row.
			$tbody.html(
				'<tr><td colspan="8" style="text-align:center;padding:40px 16px;">' +
				'<span class="spinner is-active" style="float:none;margin:0 8px 0 0;"></span>' +
				( BackupEaseAjaxObj.i18n.loading || 'Loading\u2026' ) +
				'</td></tr>'
			);

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action:          'backupease_get_backup_log_history',
					security:        BackupEaseAjaxObj.security.getBackupLogHistory,
					filter_type:     $( '#backuplog-filter-type' ).val() || 'all',
					filter_status:   $( '#backuplog-filter-status' ).val() || 'all',
					filter_storage:  $( '#backuplog-filter-storage' ).val() || 'all',
					page:            page,
					per_page:        20,
				},
				success: function( response ) {
					if ( ! response.success ) {
						$tbody.html( '<tr><td colspan="8" style="text-align:center;padding:40px 16px;color:var(--be-danger);">' + ( BackupEaseAjaxObj.i18n.unknownError || 'An error occurred.' ) + '</td></tr>' );
						return;
					}

					const d = response.data;

					// Update stats cards.
					$( '#log-stat-total' ).text( d.stats.total );
					$( '#log-stat-successful' ).text( d.stats.successful );
					$( '#log-stat-warnings' ).text( d.stats.warnings );
					$( '#log-stat-failed' ).text( d.stats.failed );

					// Populate storage filter dropdown (only on first load - when it has just the "All Storage" option).
					if ( d.storage_options && d.storage_options.length && $( '#backuplog-filter-storage option' ).length <= 1 ) {
						const $storageSelect = $( '#backuplog-filter-storage' );
						$.each( d.storage_options, function( i, opt ) {
							$storageSelect.append( $( '<option>' ).val( opt.slug ).text( opt.label ) );
						} );
					}

					// Inject table rows.
					$tbody.html( d.html );
				},
				error: function() {
					$tbody.html( '<tr><td colspan="8" style="text-align:center;padding:40px 16px;color:var(--be-danger);">' + ( BackupEaseAjaxObj.i18n.unknownError || 'An error occurred.' ) + '</td></tr>' );
				},
			} );
		},

		/**
		 * Handle filter dropdown change on the backup log tab.
		 */
		handleBackupLogFilter: function() {
			BackupEase.loadBackupLogHistory( 1 );
		},

		/**
		 * Handle pagination button click on the backup log table.
		 *
		 * @param {Event} e Click event.
		 */
		handleBackupLogPaginate: function( e ) {
			const page = parseInt( $( e.currentTarget ).data( 'page' ), 10 );
			if ( ! isNaN( page ) && page > 0 ) {
				BackupEase.loadBackupLogHistory( page );
			}
		},

		/**
		 * Delete a backup from the log table (all storage locations).
		 *
		 * @param {Event} e Click event.
		 */
		deleteFromLogTable: function( e ) {
			e.preventDefault();

			const $btn    = $( e.currentTarget );
			const id      = $btn.data( 'backup-id' );
			const $row    = $btn.closest( 'tr' );

			if ( ! id ) {
				return;
			}

			BackupEase.confirmAction( BackupEase.t( 'confirmDeleteAll', 'Are you sure you want to delete this backup from all storage locations? This action cannot be undone.' ) ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				$btn.prop( 'disabled', true );
				$btn.html( '<span class="dashicons dashicons-update spin"></span>' );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action:    'backupease_delete_backup',
						security:  BackupEaseAjaxObj.security.deleteBackup,
						backup_id: id,
						provider:  'all',
					},
					success: function( response ) {
						if ( response.success ) {
							BackupEase.showNotice( 'success', response.data.message || BackupEase.t( 'backupDeleted', 'Backup deleted.' ) );
							$row.fadeOut( function() {
								$( this ).remove();
								// Reload to refresh stats and reflow pagination.
								BackupEase.loadBackupLogHistory();
							} );
						}
						else {
							const msg = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
							BackupEase.showNotice( 'error', msg );
							$btn.prop( 'disabled', false );
							$btn.html( '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/></svg>' );
						}
					},
					error: function() {
						BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
						$btn.prop( 'disabled', false );
						$btn.html( '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/></svg>' );
					},
				} );
			} );
		},

		/**
		 * Check a backup's copies against their recorded checksums, from the log table.
		 *
		 * @param {Event} e Click event.
		 */
		verifyChecksums: function( e ) {
			e.preventDefault();

			const $btn     = $( e.currentTarget );
			const idleHtml = $btn.html();

			$btn.prop( 'disabled', true ).text( $btn.data( 'busy' ) );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action:    'backupease_verify_checksums',
					security:  $btn.attr( 'data-nonce' ),
					backup_id: $btn.data( 'backup-id' ),
				},
				success: function( response ) {
					if ( ! response.success ) {
						BackupEase.showNotice( 'error', response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError );
						$btn.prop( 'disabled', false ).html( idleHtml );
						return;
					}

					const kind = 'failed' === response.data.status ? 'error' : ( 'passed' === response.data.status ? 'success' : 'warning' );
					BackupEase.showNotice( kind, response.data.message );

					// Reload the page the user is on so the result pill shows.
					BackupEase.loadBackupLogHistory( parseInt( $( '#backupease-log-table-container .backupease-log-page-btn.active' ).data( 'page' ), 10 ) || 1 );
				},
				error: function() {
					// A very large file can outlast the request. That is not a failed check.
					BackupEase.showNotice( 'warning', $btn.data( 'timeout' ) );
					$btn.prop( 'disabled', false ).html( idleHtml );
				},
			} );
		},

		/**
		 * Load the activity log textarea (the raw plugin log file).
		 * Previously the body of loadBackupLog.
		 */
		loadActivityLog: function() {
			const $loading = $( '#backupease-log-loading' );
			const $textarea = $( '#backupease-log-textarea' );
			const $refresh = $( '#refresh-log-btn' );

			$loading.show();
			$textarea.hide();
			$refresh.prop( 'disabled', true );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_get_backup_log',
					security: BackupEaseAjaxObj.security.getBackupLog,
				},
				success: function( response ) {
					if ( response.success ) {
						const log = response.data.log || '';
						$textarea.val( log.length ? log : '(No log entries yet)' );
						$textarea.show();
						// Scroll to bottom
						$textarea[ 0 ].scrollTop = $textarea[ 0 ].scrollHeight;
					}
					else {
						$textarea.val( BackupEase.t( 'logLoadFailed', '(Failed to load log)' ) );
						$textarea.show();
					}
				},
				error: function() {
					$textarea.val( '(Error loading log)' );
					$textarea.show();
				},
				complete: function() {
					$loading.hide();
					$refresh.prop( 'disabled', false );
				}
			} );
		},
		
		/**
		 * Copy log content to clipboard
		 */
		copyLog: function() {
			const $btn = $( '#copy-log-btn' );
			const text = $( '#backupease-log-textarea' ).val();
			
			if ( ! text ) {
				return;
			}
			
			// Remember the real label once: a second click during the "Copied!"
			// flash must not save the flash text as the button label.
			if ( undefined === $btn.data( 'label' ) ) {
				$btn.data( 'label', $btn.html() );
			}
			
			const done = function() {
				$btn.html( '<span class="dashicons dashicons-yes"></span> ' + BackupEase.t( 'gdCopied', 'Copied!' ) );
				clearTimeout( $btn.data( 'timer' ) );
				$btn.data( 'timer', setTimeout( function() {
					$btn.html( $btn.data( 'label' ) );
				}, 2000 ) );
			};
			
			// Same synchronous copy as the system info button, so two quick clicks on
			// the two buttons cannot leave the earlier, slower async write as the
			// final clipboard content. The async API is only the fallback.
			BackupEase.copyLogFallback( text, done, function() {
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( text ).then( done );
				}
			} );
		},

		/**
		 * Load the system info text from the server once and keep it in memory.
		 * Called ahead of the click (hover, focus, opening the Backup Log tab) and,
		 * if the click came first, from the click itself.
		 *
		 * @param {Function|null} callback Called with the text, or '' on failure.
		 * @param {boolean}       refresh  When true, ask the server again even if text is kept, so a backup that finished since the last load is reported. The old text stays until the new one arrives.
		 */
		loadSystemInfo: function( callback, refresh ) {
			const cb = 'function' === typeof callback ? callback : null;

			if ( BackupEase._systemInfoText && true !== refresh ) {
				if ( cb ) {
					cb( BackupEase._systemInfoText );
				}
				return;
			}
			if ( cb ) {
				BackupEase._systemInfoWaiting = ( BackupEase._systemInfoWaiting || [] ).concat( cb );
			}
			if ( BackupEase._systemInfoLoading ) {
				return;
			}
			BackupEase._systemInfoLoading = true;

			$.post( BackupEaseAjaxObj.ajaxUrl, {
				action: 'backupease_system_info',
				security: BackupEaseAjaxObj.security.systemInfo,
			} ).done( function( response ) {
				if ( response && response.success && response.data && response.data.text ) {
					BackupEase._systemInfoText = response.data.text;
				}
			} ).always( function() {
				BackupEase._systemInfoLoading = false;
				const waiting = BackupEase._systemInfoWaiting || [];
				BackupEase._systemInfoWaiting = [];
				waiting.forEach( function( fn ) {
					fn( BackupEase._systemInfoText || '' );
				} );
			} );
		},

		/**
		 * Copy the system info to the clipboard. The text is normally already
		 * loaded, so the copy runs synchronously inside the click. If copying
		 * fails the text is shown in a box to copy by hand, and the button never
		 * claims "Copied!" for a copy that did not happen.
		 */
		copySystemInfo: function() {
			const $btn = $( '#copy-system-info-btn' );
			const $box = $( '#backupease-system-info-text' );

			if ( ! $btn.data( 'label' ) ) {
				$btn.data( 'label', $btn.html() );
			}

			const done = function() {
				$box.hide();
				$btn.html( '<span class="dashicons dashicons-yes"></span> ' + BackupEase.t( 'gdCopied', 'Copied!' ) );
				clearTimeout( BackupEase._systemInfoTimer );
				BackupEase._systemInfoTimer = setTimeout( function() {
					$btn.html( $btn.data( 'label' ) );
				}, 2000 );
			};

			const copy = function( text ) {
				if ( ! text ) {
					BackupEase.showNotice( 'error', BackupEase.t( 'requestFailed', 'Request failed. Please try again.' ) );
					return;
				}
				const manual = function() {
					$box.val( text ).show();
					$box[ 0 ].focus();
					$box[ 0 ].select();
					BackupEase.showNotice( 'warning', BackupEase.t( 'copyManually', 'Could not copy automatically. The text is selected below, press Ctrl+C (Cmd+C on Mac).' ) );
				};

				// Synchronous copy first: it needs no promise and works on plain http.
				if ( BackupEase.copyLogFallback( text, done, manual ) ) {
					return;
				}
			};

			if ( BackupEase._systemInfoText ) {
				copy( BackupEase._systemInfoText );
			}
			else {
				BackupEase.loadSystemInfo( copy );
			}
		},

		/**
		 * Fallback copy via execCommand
		 *
		 * @param {string}   text Text to copy
		 * @param {Function} done Callback on success
		 * @param {Function} [fail] Called when the copy failed; without it done() always runs
		 */
		copyLogFallback: function( text, done, fail ) {
			const $temp = $( '<textarea readonly>' ).css( { position: 'fixed', top: 0, left: 0, opacity: 0 } ).val( text );
			$( 'body' ).append( $temp );
			$temp[ 0 ].focus();
			$temp[ 0 ].select();
			$temp[ 0 ].setSelectionRange( 0, text.length );
			let ok = false;
			try {
				ok = document.execCommand( 'copy' );
			}
			catch ( err ) {
				ok = false;
			}
			$temp.remove();
			if ( ok || 'function' !== typeof fail ) {
				done();
				return true;
			}
			fail();
			return false;
		},
		
		/**
		 * Copy backup file path to clipboard for FTP/File Manager download
		 *
		 * @param {Event} e Click event
		 */
		copyPath: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const zipPath = $btn.data( 'zip-path' ) || '';
			const dbPath = $btn.data( 'db-path' ) || '';
			const label = $btn.html();
			
			// Build the path string to copy
			let pathText = '';
			if ( zipPath ) {
				pathText += BackupEase.t( 'filesBackupPath', 'Files backup: %1$s', zipPath );
			}
			if ( dbPath ) {
				if ( pathText ) {
					pathText += '\n';
				}
				pathText += BackupEase.t( 'dbBackupPath', 'Database backup: %1$s', dbPath );
			}
			
			if ( ! pathText ) {
				return;
			}
			
			const done = function() {
				$btn.html( '<span class="dashicons dashicons-yes"></span> ' + BackupEase.t( 'gdCopied', 'Copied!' ) );
				$btn.attr( 'title', BackupEase.t( 'pathCopied', 'Path copied! Download via FTP or File Manager' ) );
				setTimeout( function() {
					$btn.html( label );
					$btn.attr( 'title', $btn.data( 'original-title' ) || BackupEase.t( 'copyPathTitle', 'Copy file path for FTP/File Manager download' ) );
				}, 3000 );
			};
			
			// Store original title
			if ( ! $btn.data( 'original-title' ) ) {
				$btn.data( 'original-title', $btn.attr( 'title' ) );
			}
			
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( pathText ).then( done ).catch( function() {
					BackupEase.copyLogFallback( pathText, done );
				} );
			}
			else {
				BackupEase.copyLogFallback( pathText, done );
			}
		},

		/**
		 * Copy a per-schedule crontab line to the clipboard.
		 *
		 * @param {Event} e Click event
		 */
		copyCronSnippet: function( e ) {
			e.preventDefault();
			const $btn = $( e.currentTarget );
			const cronLine = $btn.data( 'cron-line' ) || '';

			if ( ! cronLine ) {
				return;
			}

			const labelHtml = $btn.html();
			const done = function() {
				$btn.html( '<span class="dashicons dashicons-yes"></span> ' + BackupEase.t( 'gdCopied', 'Copied!' ) );
				setTimeout( function() {
					$btn.html( labelHtml );
				}, 3000 );
			};

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( cronLine ).then( done ).catch( function() {
					BackupEase.copyLogFallback( cronLine, done );
				} );
			}
			else {
				BackupEase.copyLogFallback( cronLine, done );
			}
		},

		/**
		 * Download the log file
		 */
		downloadLog: function( e ) {
			e.preventDefault();
			const url = BackupEaseAjaxObj.ajaxUrl
				+ '?action=backupease_download_backup_log'
				+ '&security=' + encodeURIComponent( BackupEaseAjaxObj.security.downloadBackupLog );
			window.location.href = url;
		},
		
		/**
		 * Send a test notification email to the address in the Notification Email field.
		 */
		sendTestEmail: function( e ) {
			e.preventDefault();

			const $btn = $( '#send-test-email-btn' );
			const $result = $( '#send-test-email-result' );

			$btn.prop( 'disabled', true );
			$result.text( '' );

			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_send_test_email',
					security: $btn.data( 'nonce' ),
					email: $( '#schedule-email' ).val(),
				},
				success: function( response ) {
					$result.text( response && response.data && response.data.message ? response.data.message : '' );
				},
				error: function() {
					$result.text( BackupEaseAjaxObj.i18n.unknownError );
				},
				complete: function() {
					$btn.prop( 'disabled', false );
				}
			} );
		},

		/**
		 * Clear the log file
		 */
		clearLog: function( e ) {
			e.preventDefault();
			
			BackupEase.confirmAction( BackupEaseAjaxObj.i18n.confirmClearLog ).then( function( ok ) {
				if ( ! ok ) {
					return;
				}

				const $link = $( '#clear-log-btn' );
				const $textarea = $( '#backupease-log-textarea' );

				$link.addClass( 'disabled' );

				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_clear_backup_log',
						security: BackupEaseAjaxObj.security.clearBackupLog,
					},
					success: function( response ) {
						if ( response.success ) {
							$textarea.val( '(No log entries yet)' );
						}
					},
					complete: function() {
						$link.removeClass( 'disabled' );
					}
				} );
			} );
		},
		
		/**
		 * Toggle files exclusion section visibility based on Include Files checkbox (manual backup)
		 */
		handleBackupFilesChange: function() {
			const $filesTab = $( '.excl-tab[data-excl-tab="files"]' );
			if ( $( '#backup-files' ).is( ':checked' ) ) {
				$filesTab.show();
			} else {
				$filesTab.hide();
				// If the files pane is currently active, switch to tables tab.
				if ( $( '#exclusions-files-section' ).is( ':visible' ) ) {
					$( '.excl-tab[data-excl-tab="tables"]' ).trigger( 'click' );
				}
			}
		},

		/**
		 * Toggle tables exclusion tab visibility based on Include Database checkbox (manual backup)
		 */
		handleBackupDatabaseChange: function() {
			const $tablesTab = $( '.excl-tab[data-excl-tab="tables"]' );
			if ( $( '#backup-database' ).is( ':checked' ) ) {
				$tablesTab.show();
			} else {
				$tablesTab.hide();
				// If the tables pane is currently active, switch to files tab.
				if ( $( '#exclusions-tables-section' ).is( ':visible' ) ) {
					$( '.excl-tab[data-excl-tab="files"]' ).trigger( 'click' );
				}
			}
		},
		
		/**
		 * Toggle files exclusion section visibility based on Include Files checkbox (scheduled backup)
		 */
		handleScheduleFilesChange: function() {
			if ( $( '#schedule-backup-files' ).is( ':checked' ) ) {
				$( '#exclusions-files-section-schedule' ).slideDown();
			}
			else {
				$( '#exclusions-files-section-schedule' ).slideUp();
			}
		},
		
		/**
		 * Toggle tables exclusion section visibility based on Include Database checkbox (scheduled backup)
		 */
		handleScheduleDatabaseChange: function() {
			if ( $( '#schedule-backup-database' ).is( ':checked' ) ) {
				$( '#exclusions-tables-section-schedule' ).slideDown();
			}
			else {
				$( '#exclusions-tables-section-schedule' ).slideUp();
			}
		},
		
		/**
		 * Show/hide the day selector row based on the selected backup frequency
		 */
		handleFrequencyChange: function() {
			const freq = $( '#schedule-frequency' ).val();
			if ( 'weekly' === freq || 'monthly' === freq ) {
				$( '#schedule-day-row' ).show();
			}
			else {
				$( '#schedule-day-row' ).hide();
			}
		},
		
		/**
		 * Save table exclusions (manual backup panel)
		 */
		moveTablesRight: function( e ) {
			e.preventDefault();
			
			const $checkedBoxes = $( '#available-tables-list input[type="checkbox"]:checked' );
			
			if ( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectTableExclude', 'Please select at least one table to exclude' ) );
				return;
			}
			
			const $excludedList = $( '#excluded-tables-list' );
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const $checkbox = $( this );
				const tableName = $checkbox.val();
				
				if ( BackupEase._hasDataValue( $excludedList, 'data-table', tableName ) ) {
					return;
				}
				
				$checkbox.closest( 'label' ).remove();
				
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-table', tableName );
				$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
				$item.append( ICON_DATABASE );
				$item.append( $( '<span class="exclusion-path"></span>' ).text( tableName ) );
				$excludedList.append( $item );
			} );
			
			BackupEase._saveTableExclusions( false );
		},
		
		/**
		 * Schedule-form table exclusions: move selected tables to the excluded list.
		 *
		 * Picker holds state in the DOM until the schedule form is submitted; no auto-save.
		 */
		moveTablesRightScheduled: function( e ) {
			e.preventDefault();

			const $checkedBoxes = $( '#available-tables-list-schedule input[type="checkbox"]:checked' );

			if ( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectTableExclude', 'Please select at least one table to exclude' ) );
				return;
			}

			const $excludedList = $( '#excluded-tables-list-schedule' );
			$excludedList.find( '.backupease-empty-state' ).remove();

			$checkedBoxes.each( function() {
				const $checkbox = $( this );
				const tableName = $checkbox.val();

				if ( BackupEase._hasDataValue( $excludedList, 'data-table', tableName ) ) {
					return;
				}

				$checkbox.closest( 'label' ).remove();

				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-table', tableName );
				$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
				$item.append( ICON_DATABASE );
				$item.append( $( '<span class="exclusion-path"></span>' ).text( tableName ) );
				$excludedList.append( $item );
			} );
		},
		
		/**
		 * Move tables left (remove from exclusions)
		 */
		moveTablesLeft: function( e ) {
			e.preventDefault();
			
			const $checkedItems = $( '#excluded-tables-list input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );
			
			if ( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectTableRemove', 'Please select at least one table to remove' ) );
				return;
			}
			
			const $availableList = $( '#available-tables-list' );
			
			$checkedItems.each( function() {
				const tableName = $( this ).attr( 'data-table' );
				const $label = $( '<label class="backupease-checkbox-label pwp-checkbox-label"></label>' );
				$label.append( $( '<input type="checkbox" class="exclude-table-checkbox" />' ).val( tableName ) );
				$label.append( ICON_DATABASE );
				$label.append( $( '<span class="exclusion-path"></span>' ).text( tableName ) );
				$availableList.append( $label );
				$( this ).remove();
			} );

			if ( $( '#excluded-tables-list .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-tables-list' ).html( '<p class="backupease-empty-state">' + BackupEase.t( 'noTablesExcluded', 'No tables excluded' ) + '</p>' );
			}
			
			BackupEase._saveTableExclusions( false );
		},
		
		/**
		 * Schedule-form table exclusions: remove selected tables from the excluded list.
		 *
		 * Picker holds state in the DOM until the schedule form is submitted; no auto-save.
		 */
		moveTablesLeftScheduled: function( e ) {
			e.preventDefault();

			const $checkedItems = $( '#excluded-tables-list-schedule input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );

			if ( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', BackupEase.t( 'selectTableRemove', 'Please select at least one table to remove' ) );
				return;
			}

			const $availableList = $( '#available-tables-list-schedule' );

			$checkedItems.each( function() {
				const tableName = $( this ).attr( 'data-table' );
				const $label = $( '<label class="backupease-checkbox-label pwp-checkbox-label"></label>' );
				$label.append( $( '<input type="checkbox" class="exclude-table-checkbox-schedule" />' ).val( tableName ) );
				$label.append( ICON_DATABASE );
				$label.append( $( '<span class="exclusion-path"></span>' ).text( tableName ) );
				$availableList.append( $label );
				$( this ).remove();
			} );

			if ( $( '#excluded-tables-list-schedule .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-tables-list-schedule' ).html( '<p class="backupease-empty-state">' + BackupEase.t( 'noTablesExcluded', 'No tables excluded' ) + '</p>' );
			}
		},
		
		/**
		 * Test whether a list already holds an item carrying the given attribute
		 * value.
		 *
		 * Replaces interpolating the value straight into a jQuery attribute
		 * selector. File names and database table names may legally contain a
		 * double quote, which produced a selector syntax error and broke the
		 * whole shuttle.
		 *
		 * @param {jQuery} $list     Container to search.
		 * @param {string} attribute Attribute name to compare.
		 * @param {string} value     Value to look for.
		 *
		 * @return {boolean} True when an item already carries the value.
		 */
		_hasDataValue: function( $list, attribute, value ) {
			return $list.find( '[' + attribute + ']' ).filter( function() {
				return $( this ).attr( attribute ) === value;
			} ).length > 0;
		},

		/**
		 * Convert an absolute file-tree path to one relative to the WordPress
		 * site root, for display in the excluded-paths list.
		 *
		 * Mirrors the server-side Paths::relative_to_site_root(): strip the known
		 * site-root prefix when it matches, otherwise fall back to collapsing the
		 * path at wp-content/. The fallback covers symlinked docroots where the
		 * localized abspath is not a literal prefix of the realpath-based tree
		 * paths (which is what produced the absolute paths users were seeing).
		 */
		_toRelativePath: function( absolutePath ) {
			if ( ! absolutePath ) {
				return '';
			}

			// Normalize separators so prefix checks behave the same on every host.
			const path = String( absolutePath ).replace( /\\/g, '/' );
			const root = ( BackupEaseAjaxObj.abspath || '' ).replace( /\\/g, '/' );

			if ( root && 0 === path.indexOf( root ) ) {
				return path.slice( root.length ).replace( /^\/+/, '' );
			}

			// Fallback: collapse to a wp-content-relative path.
			const pos = path.indexOf( '/wp-content/' );
			if ( -1 !== pos ) {
				return path.slice( pos + 1 );
			}

			return path.replace( /^\/+/, '' );
		},

		/**
		 * Save table exclusions and sync both panels
		 */
		_saveTableExclusions: function( isScheduled ) {
			const listSelector = isScheduled ? '#excluded-tables-list-schedule' : '#excluded-tables-list';
			const excludedTables = [];
			
			$( listSelector + ' .backupease-excluded-item' ).each( function() {
				const table = $( this ).attr( 'data-table' );
				if ( table ) {
					excludedTables.push( table );
				}
			} );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_excluded_tables',
					security: BackupEaseAjaxObj.security.saveExcludedTables,
					excluded_tables: excludedTables
				},
				success: function( response ) {
					if ( response.success ) {
						BackupEase._syncTablePanel( excludedTables, !isScheduled );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
				}
			} );
		},
		
		/**
		 * Sync the other table panel after a save
		 */
		_syncTablePanel: function( excludedTables, isScheduled ) {
			const availableSelector = isScheduled ? '#available-tables-list' : '#available-tables-list-schedule';
			const excludedSelector = isScheduled ? '#excluded-tables-list' : '#excluded-tables-list-schedule';
			const checkboxClass = isScheduled ? 'exclude-table-checkbox' : 'exclude-table-checkbox-schedule';
			const allTables = [];
			
			$( availableSelector + ' input[type="checkbox"]' ).each( function() {
				allTables.push( $( this ).val() );
			} );
			$( excludedSelector + ' .backupease-excluded-item' ).each( function() {
				allTables.push( $( this ).attr( 'data-table' ) );
			} );
			
			$( availableSelector ).empty();
			$( excludedSelector ).empty();
			
			allTables.forEach( function( table ) {
				if ( excludedTables.indexOf( table ) !== -1 ) {
					const $item = $( '<div class="backupease-excluded-item"></div>' );
					$item.attr( 'data-table', table );
					$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
					$item.append( ICON_DATABASE );
					$item.append( $( '<span class="exclusion-path"></span>' ).text( table ) );
					$( excludedSelector ).append( $item );
				}
				else {
					const $label = $( '<label class="backupease-checkbox-label pwp-checkbox-label"></label>' );
					$label.append( $( '<input type="checkbox" />' ).addClass( checkboxClass ).val( table ) );
					$label.append( ICON_DATABASE );
					$label.append( $( '<span class="exclusion-path"></span>' ).text( table ) );
					$( availableSelector ).append( $label );
				}
			} );
			
			if ( $( excludedSelector + ' .backupease-excluded-item' ).length === 0 ) {
				$( excludedSelector ).html( '<p class="backupease-empty-state">' + BackupEase.t( 'noTablesExcluded', 'No tables excluded' ) + '</p>' );
			}
		}
	};
	
	// Initialize on document ready
	$( document ).ready( function() {
		BackupEase.init();
		
		// Initialize Local retention policy visibility
		BackupEase.handleRetentionLocalEnabledChange();
		BackupEase.handleRetentionLocalPolicyChange();
		
		// Initialize Google Drive retention policy visibility
		BackupEase.handleRetentionGoogleDriveEnabledChange();
		BackupEase.handleRetentionGoogleDrivePolicyChange();
		
		// Initialize storage provider visibility
		BackupEase.handleStorageProviderChange();
		
		// Initialize Pro provider section visibility for already-checked providers
		$( '[data-show-section]' ).each( function() {
			if ( $( this ).is( ':checked' ) ) {
				$( $( this ).data( 'show-section' ) ).show();
			}
		} );
		
		// Initialize Google Drive credentials validation
		BackupEase.validateGoogleDriveCredentials();
		
		// Initialize exclusion sub-section visibility based on current checkbox state
		BackupEase.handleBackupDatabaseChange();
		BackupEase.handleBackupFilesChange();
		BackupEase.handleScheduleDatabaseChange();
		BackupEase.handleScheduleFilesChange();
	} );
	
	// Expose globally so the Pro plugin and other extensions can call BackupEase.loadFileTree, renderTree, showNotice, etc.
	window.BackupEase = BackupEase;
	
} )( jQuery );