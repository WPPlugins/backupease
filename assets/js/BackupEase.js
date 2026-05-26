/**
 * BackupEase Admin JavaScript
 * Handles tab switching, AJAX requests, and progress polling
 */

( function( $ ) {
	'use strict';
	
	const BackupEase = {
		progressEventSource: null,
		timerInterval: null,
		startTime: null,
		currentBackupsPage: 1,
		currentBackupsPerPage: 10,
		
		/**
		 * Initialize
		 */
		init: function() {
			this.bindEvents();
			this.initTabs();
			
			// Bind pagination and action handlers for the Recent Backups table
			const $backupsContainer = $( '#backupease-recent-backups-container' );
			if( $backupsContainer.length ) {
				BackupEase.bindRecentBackupsEvents( $backupsContainer );
			}
			
			// Use cached sizes from server if available, otherwise fetch via AJAX
			if( BackupEaseAjaxObj.initialSizes ) {
				$( '#database-size' ).text( BackupEaseAjaxObj.initialSizes.database_size );
				$( '#files-size' ).text( BackupEaseAjaxObj.initialSizes.files_size );
			}
			else {
				this.loadDashboardSizes();
			}
			
			this.checkForRunningBackup();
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
			
			// Toggle WP-CLI instructions
			$( '#toggle-wpcli-instructions' ).on( 'click', function() {
				$( '#wpcli-instructions' ).slideToggle();
			} );
			
			// Toggle exclusions panel
			$( '#toggle-exclusions' ).on( 'click', function() {
				$( '#exclusions-panel' ).slideToggle( function() {
					if( $( this ).is( ':visible' ) && $( '#file-tree-browser ul' ).length === 0 ) {
						BackupEase.loadFileTree();
					}
				} );
			} );
			
			// Toggle scheduled exclusions panel
			$( '#toggle-exclusions-scheduled' ).on( 'click', function() {
				$( '#exclusions-panel-scheduled' ).slideToggle( function() {
					if( $( this ).is( ':visible' ) && $( '#file-tree-browser-scheduled ul' ).length === 0 ) {
						BackupEase.loadFileTree( null, $( '#file-tree-browser-scheduled' ) );
					}
				} );
			} );
			
			// Exclude selected folders
			$( '#move-files-right-btn' ).on( 'click', this.moveFilesRight.bind( this ) );
			$( '#move-files-right-btn-scheduled' ).on( 'click', this.moveFilesRightScheduled.bind( this ) );
			
			// Remove exclusion
			
			// Save exclusions
			$( '#move-files-left-btn' ).on( 'click', this.moveFilesLeft.bind( this ) );
			$( '#move-files-left-btn-scheduled' ).on( 'click', this.moveFilesLeftScheduled.bind( this ) );
			
			// Save table exclusions
			$( '#move-tables-right-btn' ).on( 'click', this.moveTablesRight.bind( this ) );
			$( '#move-tables-right-btn-scheduled' ).on( 'click', this.moveTablesRightScheduled.bind( this ) );
			$( '#move-tables-left-btn' ).on( 'click', this.moveTablesLeft.bind( this ) );
			$( '#move-tables-left-btn-scheduled' ).on( 'click', this.moveTablesLeftScheduled.bind( this ) );
			
			// Show/hide exclusion sub-sections based on backup content checkboxes
			$( '#backup-database' ).on( 'change', this.handleBackupDatabaseChange.bind( this ) );
			$( '#backup-files' ).on( 'change', this.handleBackupFilesChange.bind( this ) );
			$( '#schedule-backup-database' ).on( 'change', this.handleScheduleDatabaseChange.bind( this ) );
			$( '#schedule-backup-files' ).on( 'change', this.handleScheduleFilesChange.bind( this ) );
			$( '#schedule-frequency' ).on( 'change', this.handleFrequencyChange.bind( this ) );
			
			// File tree expand/collapse
			$( document ).on( 'click', '.backupease-tree-item', this.toggleTreeItem.bind( this ) );
			
			// Schedule backup form
			$( '#schedule-backup-form' ).on( 'submit', this.scheduleBackup.bind( this ) );
			
			// Unschedule backup
			$( '#unschedule-backup-btn' ).on( 'click', this.unscheduleBackup.bind( this ) );
			
			// Per-page dropdown for recent backups
			$( '#backups-per-page-select' ).on( 'change', this.handleBackupsPerPageChange.bind( this ) );
			
			// Save schedule settings
			$( '#save-schedule-settings-btn' ).on( 'click', this.saveScheduleSettings.bind( this ) );
			
			// Toggle failure-only row visibility based on notifications checkbox
			$( '#schedule-notifications' ).on( 'change', function() {
				$( '#schedule-notifications-failure-only-row' ).toggle( $( this ).is( ':checked' ) );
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
			
			// Delete from specific provider
			$( document ).on( 'click', '.backupease-delete-from-provider', this.deleteFromProvider.bind( this ) );
			
			// Retry upload to failed destination
			$( document ).on( 'click', '.backupease-retry-upload', this.retryUpload.bind( this ) );
			
			// Delete from all providers
			$( document ).on( 'click', '.backupease-delete-from-all', this.deleteFromAll.bind( this ) );
			
			// Copy file path for FTP/File Manager download
			$( document ).on( 'click', '.backupease-copy-path', this.copyPath.bind( this ) );
			
			// Backup Log tab
			$( '#refresh-log-btn' ).on( 'click', this.loadBackupLog.bind( this ) );
			$( '#copy-log-btn' ).on( 'click', this.copyLog.bind( this ) );
			$( '#download-log-btn' ).on( 'click', this.downloadLog.bind( this ) );
			$( '#clear-log-btn' ).on( 'click', this.clearLog.bind( this ) );
			
			// Manual cleanup
			$( '#run-cleanup-btn' ).on( 'click', this.runCleanup.bind( this ) );
			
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
			
			// Google Drive connect/disconnect
			$( '#connect-googledrive-btn' ).on( 'click', this.connectGoogleDrive.bind( this ) );
			$( '#disconnect-googledrive-btn' ).on( 'click', this.disconnectGoogleDrive.bind( this ) );
			
			// Enable connect button after client ID and secret are filled
			$( '#google-drive-client-id, #google-drive-client-secret' ).on( 'input', this.validateGoogleDriveCredentials.bind( this ) );
		},
		
		/**
		 * Initialize tabs
		 */
		initTabs: function() {
			// Check for hash in URL
			const hash = window.location.hash;
			if( hash ) {
				const tabName = hash.substring( 1 );
				this.switchTab( tabName );
			}
		},
		
		/**
		 * Handle tab switch
		 */
		handleTabSwitch: function( e ) {
			e.preventDefault();
			const tab = $( e.currentTarget ).data( 'tab' );
			this.switchTab( tab );
			
			// Update URL hash without scrolling
			if( history.pushState ) {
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
			$( '.backupease-tab-content' ).removeClass( 'active' );
			
			// Add active class to selected tab
			$( '.backupease-tab-link[data-tab="' + tabName + '"]' ).addClass( 'active' );
			$( '#' + tabName ).addClass( 'active' );
			
			// Auto-load backup log when that tab becomes active
			if( 'backup-log' === tabName ) {
				this.loadBackupLog();
			}
			
			// Load cleanup preview when settings tab becomes active
			if( 'settings' === tabName ) {
				this.loadCleanupPreview();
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
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Saving...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_settings',
					security: BackupEaseAjaxObj.security.saveSettings,
					data: $form.serialize()
				},
				success: function( response ) {
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || BackupEaseAjaxObj.i18n.settingsSaved );
						$( document ).trigger( 'backupease:settings_saved' );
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
		 * Handle start backup
		 */
		handleStartBackup: function( e ) {
			e.preventDefault();
			
			const $button = $( e.currentTarget );
			const includeDB = $( '#backup-database' ).is( ':checked' );
			const includeFiles = $( '#backup-files' ).is( ':checked' );
			
			const storageData = {};
			$( '#manual-backup .backupease-storage-selection input[type="checkbox"]' ).each( function() {
				const id = $( this ).attr( 'id' );
				if( id && 0 === id.indexOf( 'backup-storage-' ) ) {
					storageData[ 'storage_' + id.slice( 'backup-storage-'.length ) ] = $( this ).is( ':checked' );
				}
			} );
			const anyStorage = Object.keys( storageData ).some( function( k ) {
				return storageData[ k ];
			} );
			
			if( !includeDB && !includeFiles ) {
				BackupEase.showNotice( 'error', 'Please select at least one backup option' );
				return;
			}
			
			if( !anyStorage ) {
				BackupEase.showNotice( 'error', 'Please select at least one storage destination' );
				return;
			}
			
			// Disable button
			$button.prop( 'disabled', true );
			
			// Show progress bar, cancel button, and start timer
			$( '#backup-progress' ).removeClass( 'backupease-progress-complete backupease-progress-error' ).fadeIn();
			$( '#cancel-backup-btn' ).show();
			BackupEase.startTimer();
			
			// Scroll to top to show progress bar
			$( 'html, body' ).animate( {
				scrollTop: $( '.backupease-dashboard' ).offset().top - 50
			}, 500 );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: $.extend( {
					action: 'backupease_start_backup',
					security: BackupEaseAjaxObj.security.startBackup,
					include_db: includeDB,
					include_files: includeFiles,
				}, storageData ),
				success: function( response ) {
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || BackupEaseAjaxObj.i18n.backupStarted );
						
						// Check if using WP-CLI or PHP fallback
						const method = response.data.method || 'php';
						
						if( method === 'wpcli' ) {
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
						BackupEase.showNotice( 'error', message );
						$( '#backup-progress' ).fadeOut();
						$button.prop( 'disabled', false );
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
					$( '#backup-progress' ).fadeOut();
					$button.prop( 'disabled', false );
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
			// Reset progress bar
			$( '#backup-progress' ).removeClass( 'backupease-progress-complete backupease-progress-error' );
			$( '#progress-percentage' ).text( '0%' );
			$( '#progress-fill' ).css( 'width', '0%' );
			$( '#progress-status' ).text( 'Initializing...' );
			$( '#progress-details' ).text( '' );
			
			const url = BackupEaseAjaxObj.ajaxUrl
				+ '?action=backupease_stream_progress'
				+ '&security=' + encodeURIComponent( BackupEaseAjaxObj.security.checkProgress );
			
			let consecutiveErrors = 0;
			const MAX_ERRORS = 3;
			
			BackupEase.progressEventSource = new EventSource( url );
			
			BackupEase.progressEventSource.onmessage = function( event ) {
				consecutiveErrors = 0; // Clean message — reset error counter.
				
				const data = JSON.parse( event.data );
				BackupEase.updateProgress( data );
				
				if( data.status === 'complete' || data.status === 'error' ) {
					BackupEase.stopProgressStream();
				}
			};
			
			BackupEase.progressEventSource.onerror = function() {
				consecutiveErrors++;
				
				// EventSource auto-reconnects on transient drops (Cloudflare 524,
				// server restart, etc.). Only give up after MAX_ERRORS consecutive
				// failures with no message received between them.
				if( consecutiveErrors >= MAX_ERRORS ) {
					BackupEase.stopProgressStream();
					BackupEase.processBackupStep(); // Chunked fallback.
				}
			};
		},
		
		/**
		 * Close the SSE progress stream.
		 */
		stopProgressStream: function() {
			if( BackupEase.progressEventSource ) {
				BackupEase.progressEventSource.close();
				BackupEase.progressEventSource = null;
			}
		},
		
		/**
		 * Update progress UI
		 */
		updateProgress: function( state ) {
			if( !state ) {
				return;
			}
			
			// Update status text
			$( '#progress-status' ).text( state.phase || 'Processing...' );
			
			// Update percentage with smooth transition
			const progress = Math.round( state.progress || 0 );
			$( '#progress-percentage' ).text( progress + '%' );
			
			// Add CSS transition for smooth progress bar movement
			const $progressFill = $( '#progress-fill' );
			if( !$progressFill.css( 'transition' ) || $progressFill.css( 'transition' ) === 'none' ) {
				$progressFill.css( 'transition', 'width 0.5s ease-in-out' );
			}
			$progressFill.css( 'width', progress + '%' );
			
			// Update details with more information
			let details = '';
			if( state.files_total > 0 ) {
				details = 'Files: ' + state.files_done + ' / ' + state.files_total;
			}
			
			// Add bytes processed information if available
			if( state.bytes_processed && state.total_bytes ) {
				if( details ) {
					details += ' | ';
				}
				details += 'Processed: ' + this.formatBytes( state.bytes_processed ) + ' / ' + this.formatBytes( state.total_bytes );
			}
			
			$( '#progress-details' ).text( details );
			
			// Check if complete
			if( state.status === 'complete' ) {
				BackupEase.stopProgressStream();
				BackupEase.stopTimer();
				BackupEase.showNotice( 'success', BackupEaseAjaxObj.i18n.backupComplete );
				$( '#start-backup-btn' ).prop( 'disabled', false );
				
				// Add success class to turn progress bar green
				$( '#backup-progress' ).addClass( 'backupease-progress-complete' );
				$( '#cancel-backup-btn' ).hide();
				
				// Refresh the Recent Backups table without a full page reload
				BackupEase.refreshRecentBackups();
			}
			
			// Check if error
			if( state.status === 'error' ) {
				BackupEase.stopProgressStream();
				BackupEase.stopTimer();
				BackupEase.showNotice( 'error', state.error || BackupEaseAjaxObj.i18n.backupFailed );
				$( '#start-backup-btn' ).prop( 'disabled', false );
				
				// Add error class to turn progress bar red
				$( '#backup-progress' ).addClass( 'backupease-progress-error' );
				$( '#cancel-backup-btn' ).hide();
			}
		},
		
		/**
		 * Format bytes to human-readable size
		 */
		formatBytes: function( bytes ) {
			if( bytes === 0 ) {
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
			$section.find( '.backupease-delete-from-provider' ).off( 'click' ).on( 'click', BackupEase.deleteFromProvider );
			$section.find( '.backupease-retry-upload' ).off( 'click' ).on( 'click', BackupEase.retryUpload );
			$section.find( '.backupease-page-btn' ).off( 'click' ).on( 'click', function() {
				const page = parseInt( $( this ).data( 'page' ), 10 );
				if( !isNaN( page ) ) {
					BackupEase.refreshRecentBackups( page );
				}
			} );
		},
		
		/**
		 * Handle per-page dropdown change
		 */
		handleBackupsPerPageChange: function() {
			const perPage = parseInt( $( '#backups-per-page-select' ).val(), 10 );
			if( !isNaN( perPage ) ) {
				BackupEase.currentBackupsPerPage = perPage;
				// Reset to page 1 when changing per_page
				BackupEase.currentBackupsPage = 1;
				BackupEase.refreshRecentBackups( 1 );
			}
		},
		
		/**
		 * Refresh the Recent Backups table via AJAX after a backup completes.
		 * @param {number} page - Optional page number (defaults to 1)
		 */
		refreshRecentBackups: function( page ) {
			page = page || BackupEase.currentBackupsPage;
			const $section = $( '#backupease-recent-backups-container' );
			if( !$section.length ) {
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
					if( !response.success ) {
						$loadingOverlay.remove();
						return;
					}
					if( response.data.current_page ) {
						BackupEase.currentBackupsPage = response.data.current_page;
					}
					if( response.data.per_page ) {
						BackupEase.currentBackupsPerPage = response.data.per_page;
					}
					$section.html( response.data.html );
					// Re-bind handlers on the freshly inserted rows
					BackupEase.bindRecentBackupsEvents( $section );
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
					if( response.success && response.data ) {
						$( '#database-size' ).html( response.data.database_size );
						$( '#files-size' ).html( response.data.files_size );
					}
					else {
						$( '#database-size' ).html( BackupEaseAjaxObj.i18n.unknownError );
						$( '#files-size' ).html( BackupEaseAjaxObj.i18n.unknownError );
					}
				},
				error: function() {
					$( '#database-size' ).html( 'Error' );
					$( '#files-size' ).html( 'Error' );
				}
			} );
		},
		
		/**
		 * Show admin notice
		 */
		showNotice: function( type, message, persistent ) {
			const $notice = $( '<div class="notice notice-' + type + ' is-dismissible"><p></p></div>' );
			$notice.find( 'p' ).text( message );
			
			// Remove existing notices (except persistent errors and Google Drive auth error)
			$( '.backupease-dashboard .notice:not(.persistent-error)' ).remove();
			
			// Mark as persistent if it's an error
			if( type === 'error' && persistent !== false ) {
				$notice.addClass( 'persistent-error' );
			}
			
			// Add new notice after header (not inside it)
			const $header = $( '.backupease-header' );
			if( $header.length ) {
				$notice.insertAfter( $header );
			}
			else {
				$( '.backupease-dashboard' ).prepend( $notice );
			}
			
			// Auto-dismiss based on type and persistence
			let dismissDelay = 5000; // Default 5 seconds
			
			if( type === 'error' ) {
				if( persistent !== false ) {
					dismissDelay = 30000; // Errors stay for 30 seconds
				}
				else {
					dismissDelay = 15000; // Non-persistent errors stay for 15 seconds
				}
			}
			else if( type === 'warning' ) {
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
					
					if( response.success && response.data ) {
						BackupEase.renderTree( response.data, $target );
						
						// Change folder icon to open if there are children
						if( response.data && response.data.length > 0 ) {
							$parentItem.find( '.dashicons-category' ).removeClass( 'dashicons-category' ).addClass( 'dashicons-open-folder' );
						}
					}
					else {
						$target.html( '<p class="backupease-empty-state">Failed to load directory tree</p>' );
					}
				},
				error: function() {
					// Remove spinner
					$parentItem.find( '.spinner' ).remove();
					$target.html( '<p class="backupease-empty-state">Failed to load directory tree</p>' );
				}
			} );
		},
		
		/**
		 * Render tree structure
		 */
		renderTree: function( items, $container ) {
			if( !items || items.length === 0 ) {
				$container.html( '<p class="backupease-empty-state">No items found</p>' );
				return;
			}
			
			const $ul = $( '<ul></ul>' );
			
			items.forEach( function( item ) {
				const $li = $( '<li></li>' );
				const $item = $( '<div class="backupease-tree-item"></div>' );
				const isFolder = item.type === 'folder';
				
				// Add expand/collapse icon (only for folders)
				if( isFolder ) {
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
				if( isFolder ) {
					$item.append( '<span class="dashicons dashicons-category"></span>' );
				}
				else {
					$item.append( '<span class="dashicons dashicons-media-default"></span>' );
				}
				
				// Add item name
				$item.append( $( '<span class="folder-name"></span>' ).text( item.text ) );
				
				// Store path data
				$item.attr( 'data-path', item.path );
				$item.attr( 'data-type', item.type );
				$item.attr( 'data-expanded', 'false' );
				
				// Add class for files (non-clickable)
				if( !isFolder ) {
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
			if( $target.is( 'input[type="checkbox"]' ) ) {
				return;
			}
			
			// Don't toggle if it's a file (only folders are expandable)
			const itemType = $item.attr( 'data-type' );
			if( itemType === 'file' ) {
				return;
			}
			
			const path = $item.attr( 'data-path' );
			const isExpanded = $item.attr( 'data-expanded' ) === 'true';
			
			if( isExpanded ) {
				// Collapse
				$item.removeClass( 'is-expanded' );
				$item.attr( 'data-expanded', 'false' );
				$item.parent().find( '> .backupease-tree-children' ).remove();
				
				// Change icon back to closed folder
				$item.find( '.dashicons-open-folder' ).removeClass( 'dashicons-open-folder' ).addClass( 'dashicons-category' );
			}
			else {
				// Expand
				$item.addClass( 'is-expanded' );
				$item.attr( 'data-expanded', 'true' );
				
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
		 * Exclude selected folders
		 */
		moveFilesRight: function( e ) {
			e.preventDefault();
			
			const $checkedBoxes = $( '#file-tree-browser input[type="checkbox"]:checked' );
			
			if( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one folder to exclude' );
				return;
			}
			
			const $excludedList = $( '#excluded-paths-list' );
			
			// Remove empty state if exists
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const path = $( this ).attr( 'data-path' );
				const relativePath = path.replace( BackupEaseAjaxObj.abspath, '' ).replace( /^\/+/, '' );
				
				// Check if already excluded
				if( $excludedList.find( '[data-path="' + relativePath + '"]' ).length > 0 ) {
					return;
				}
				
				// Add to excluded list
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-path', relativePath );
				$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
				$item.append( '<span class="dashicons dashicons-category"></span>' );
				$item.append( '<span class="exclusion-path">' + relativePath + '</span>' );
				
				$excludedList.append( $item );
				
				// Uncheck the checkbox
				$( this ).prop( 'checked', false );
			} );
			
			// Auto-save the exclusions
			BackupEase._saveFileExclusions( '#excluded-paths-list', false );
			BackupEase.showNotice( 'success', $checkedBoxes.length + ' folder(s) moved to excluded paths.' );
		},
		
		/**
		 * Remove exclusion
		 */
		removeExclusion: function( e ) {
			e.preventDefault();
			
			const $item = $( e.currentTarget ).closest( '.backupease-excluded-item' );
			$item.fadeOut( function() {
				$( this ).remove();
				
				// Check if list is empty
				if( $( '#excluded-paths-list .backupease-excluded-item' ).length === 0 ) {
					$( '#excluded-paths-list' ).html( '<p class="backupease-empty-state">No exclusions configured</p>' );
				}
			} );
		},
		
		/**
		 * Save exclusions
		 */
		moveFilesLeft: function( e ) {
			e.preventDefault();
			
			const $checkedItems = $( '#excluded-paths-list input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );
			
			if( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one item to remove' );
				return;
			}
			
			$checkedItems.remove();
			
			if( $( '#excluded-paths-list .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-paths-list' ).html( '<p class="backupease-empty-state">No exclusions configured</p>' );
			}
			
			BackupEase._saveFileExclusions( '#excluded-paths-list', false );
		},
		
		/**
		 * Exclude selected folders (scheduled panel)
		 */
		moveFilesRightScheduled: function( e ) {
			e.preventDefault();
			
			const $checkedBoxes = $( '#file-tree-browser-scheduled input[type="checkbox"]:checked' );
			
			if( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one folder to exclude' );
				return;
			}
			
			const $excludedList = $( '#excluded-paths-list-scheduled' );
			
			// Remove empty state if exists
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const path = $( this ).attr( 'data-path' );
				const relativePath = path.replace( BackupEaseAjaxObj.abspath, '' ).replace( /^\/+/, '' );
				
				// Check if already excluded
				if( $excludedList.find( '[data-path="' + relativePath + '"]' ).length > 0 ) {
					return;
				}
				
				// Add to excluded list
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-path', relativePath );
				$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
				$item.append( '<span class="dashicons dashicons-category"></span>' );
				$item.append( '<span class="exclusion-path">' + relativePath + '</span>' );
				
				$excludedList.append( $item );
				
				// Uncheck the checkbox
				$( this ).prop( 'checked', false );
			} );
			
			// Auto-save the exclusions
			BackupEase._saveFileExclusions( '#excluded-paths-list-scheduled', true );
			BackupEase.showNotice( 'success', $checkedBoxes.length + ' folder(s) moved to excluded paths.' );
		},
		
		/**
		 * Save exclusions (scheduled panel)
		 */
		moveFilesLeftScheduled: function( e ) {
			e.preventDefault();
			
			const $checkedItems = $( '#excluded-paths-list-scheduled input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );
			
			if( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one item to remove' );
				return;
			}
			
			$checkedItems.remove();
			
			if( $( '#excluded-paths-list-scheduled .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-paths-list-scheduled' ).html( '<p class="backupease-empty-state">No exclusions configured</p>' );
			}
			
			BackupEase._saveFileExclusions( '#excluded-paths-list-scheduled', true );
		},
		
		/**
		 * Schedule backup
		 */
		scheduleBackup: function( e ) {
			e.preventDefault();
			
			const $form = $( '#schedule-backup-form' );
			const $button = $form.find( 'button[type="submit"]' );
			const originalText = $button.html();
			
			const frequency = $( '#schedule-frequency' ).val();
			const time = $( '#schedule-time' ).val();
			const includeDB = $( '#schedule-backup-database' ).is( ':checked' );
			const includeFiles = $( '#schedule-backup-files' ).is( ':checked' );
			let dayVal = null;
			if( 'weekly' === frequency || 'monthly' === frequency ) {
				dayVal = $( '#schedule-day-of-week' ).val();
			}
			
			const scheduleStorageData = {};
			$( '#scheduled-backups .backupease-storage-selection input[type="checkbox"]' ).each( function() {
				const id = $( this ).attr( 'id' );
				if( id && 0 === id.indexOf( 'schedule-storage-' ) ) {
					scheduleStorageData[ 'schedule_storage_' + id.slice( 'schedule-storage-'.length ) ] = $( this ).is( ':checked' );
				}
			} );
			const anyScheduleStorage = Object.keys( scheduleStorageData ).some( function( k ) {
				return scheduleStorageData[ k ];
			} );
			
			// Validation
			if( !time ) {
				BackupEase.showNotice( 'error', 'Please select a time for the backup' );
				return;
			}
			
			if( !includeDB && !includeFiles ) {
				BackupEase.showNotice( 'error', 'Please select at least one backup option (Database or Files)' );
				return;
			}
			
			if( !anyScheduleStorage ) {
				BackupEase.showNotice( 'error', 'Please select at least one storage destination' );
				return;
			}
			
			// Disable button
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Scheduling...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: $.extend( {
					action: 'backupease_schedule_backup',
					security: BackupEaseAjaxObj.security.scheduleBackup,
					frequency: frequency,
					time: time,
					day: dayVal,
					include_db: includeDB,
					include_files: includeFiles,
				}, scheduleStorageData ),
				success: function( response ) {
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message );
						// Reload page to show updated schedule status
						setTimeout( function() {
							location.reload();
						}, 1500 );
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
		 * Unschedule backup
		 */
		unscheduleBackup: function( e ) {
			e.preventDefault();
			
			if( !confirm( 'Are you sure you want to disable scheduled backups?' ) ) {
				return;
			}
			
			const $button = $( e.currentTarget );
			const originalText = $button.html();
			
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Disabling...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_unschedule_backup',
					security: BackupEaseAjaxObj.security.unscheduleBackup
				},
				success: function( response ) {
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message );
						// Reload page to hide schedule status card
						setTimeout( function() {
							location.reload();
						}, 1500 );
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
		 * Save schedule settings
		 */
		saveScheduleSettings: function( e ) {
			e.preventDefault();
			
			const $button = $( e.currentTarget );
			const originalText = $button.html();
			
			const notifications = $( '#schedule-notifications' ).is( ':checked' ) ? '1' : '0';
			const email = $( '#schedule-email' ).val();
			const failureOnly = $( '#schedule-notifications-failure-only' ).is( ':checked' ) ? '1' : '0';
			
			// Validate email only when notifications are enabled
			if( notifications === '1' && ( !email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) ) {
				BackupEase.showNotice( 'error', 'Please enter a valid email address' );
				return;
			}
			
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Saving...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_schedule_settings',
					security: BackupEaseAjaxObj.security.saveScheduleSettings,
					notifications: notifications,
					email: email,
					failure_only: failureOnly
				},
				success: function( response ) {
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message );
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
					if( response.success && response.data ) {
						$( '#database-size' ).html( response.data.database_size );
						$( '#files-size' ).html( response.data.files_size );
						
						// Update timestamp
						if( response.data.timestamp ) {
							$( '#size-timestamp small' ).text( 'Last calculated: just now' );
						}
						
						BackupEase.showNotice( 'success', 'Size calculation complete!' );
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
					$( '#database-size' ).html( 'Error' );
					$( '#files-size' ).html( 'Error' );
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
					if( response.success ) {
						const count = response.data.count;
						const size = response.data.size_formatted;
						
						if( count > 0 ) {
							$preview.html(
								'<span class="dashicons dashicons-warning" style="color:#d63638; vertical-align: middle;"></span> ' +
								count + ' orphaned file(s) using <strong>' + size + '</strong> found. Click <em>Run Cleanup Now</em> to remove them.'
							).show();
						}
						else {
							$preview.html(
								'<span class="dashicons dashicons-yes-alt" style="color:#00a32a; vertical-align: middle;"></span> No orphaned files found. Your backup folder is clean.'
							).show();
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
					if( response.success ) {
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
					if( response.success && response.data ) {
						if( response.data.available ) {
							BackupEase.showNotice( 'success', response.data.message + ' Path: ' + response.data.path );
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
		 * WP-CLI path browse — triggered by .backupease-wpcli-browse button
		 */
		handleWpcliPathBrowse: function() {
			var val = $( '#wpcli-path' ).val();
			var path;
			
			if( !val || '/' === val ) {
				// Empty or bare root — start from a common WP-CLI install location.
				// Sending '/' will fail on servers with open_basedir restrictions.
				path = '/usr/local/bin';
			}
			else if( '/' === val.slice( -1 ) ) {
				// Already a directory path (e.g. set via "Use This Path") — browse from it directly
				path = val;
			}
			else {
				// Looks like a file path — browse its parent directory
				path = val.replace( /\/[^/]+$/, '' ) || '/usr/local/bin';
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
				if( !res.success ) {
					// wp_send_json_error( WP_Error ) produces data as [{code, message}, ...]
					var msg = BackupEaseAjaxObj.i18n.unknownError;
					if( Array.isArray( res.data ) && res.data[ 0 ] && res.data[ 0 ].message ) {
						msg = res.data[ 0 ].message;
					}
					else if( res.data && res.data.message ) {
						msg = res.data.message;
					}
					$browser.html( '<span style="color:#d63638;word-break:break-all;">' + msg + '</span>' );
					return;
				}
				
				// When the requested path is outside open_basedir, the server returns
				// accessible roots instead — render them as a location picker.
				if( res.data.roots && res.data.roots.length ) {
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
				
				if( parentAccessible ) {
					var parent = currentPath.replace( /\/[^/]+\/?$/, '' ) || '/';
					$wrap.append(
						$( '<a href="#" class="backupease-wpcli-path-nav"></a>' )
							.attr( 'data-path', parent )
							.text( '\u2191 Parent Directory' )
					);
					$wrap.append( '<br/>' );
				}
				
				if( dirs.length ) {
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
				
				if( files.length ) {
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
				
				if( !dirs.length && !files.length ) {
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
					if( response.success && response.data ) {
						const status = response.data.status;
						const useWpCli = response.data.use_wpcli || false;
						
						// Check if backup is in progress
						if( status === 'initializing' || status === 'dumping_database' || status === 'zipping_files' || status === 'uploading' ) {
							// Show progress bar and start timer
							$( '#backup-progress' ).fadeIn();
							BackupEase.updateProgress( response.data );
							
							// Start timer based on backup start time
							if( response.data.started_at ) {
								const startedAt = new Date( response.data.started_at.replace( ' ', 'T' ) );
								BackupEase.startTime = startedAt.getTime();
								BackupEase.timerInterval = setInterval( function() {
									const elapsed = Math.floor( ( Date.now() - BackupEase.startTime ) / 1000 );
									const minutes = Math.floor( elapsed / 60 );
									const seconds = elapsed % 60;
									const formatted = String( minutes ).padStart( 2, '0' ) + ':' + String( seconds ).padStart( 2, '0' );
									$( '#progress-timer' ).text( formatted );
								}, 1000 );
							}
							
							if( useWpCli ) {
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
			
			// Fire long-running request — response comes when backup is done.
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
					// Backup completed — SSE stream will deliver the final state event.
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
					if( response.success && response.data ) {
						const state = response.data;
						
						// Update progress display
						BackupEase.updateProgress( state );
						
						// If not complete and not error, continue processing
						if( state.status !== 'complete' && state.status !== 'error' ) {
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
			
			if( !confirm( 'Are you sure you want to cancel the backup? All progress will be lost.' ) ) {
				return;
			}
			
			const $button = $( e.currentTarget );
			const originalText = $button.html();
			
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Canceling...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_cancel_backup',
					security: BackupEaseAjaxObj.security.cancelBackup
				},
				success: function( response ) {
					if( response.success ) {
						const message = response.data.message || 'Backup canceled';
						const stateDeleted = response.data.state_deleted;
						
						// If state file wasn't deleted, the process might still be running
						if( !stateDeleted ) {
							BackupEase.showNotice( 'warning', message + ' (Note: Backup process may still be running. It will complete and stop automatically.)' );
						}
						else {
							BackupEase.showNotice( 'info', message );
						}
						
						BackupEase.stopProgressStream();
						$( '#backup-progress' ).fadeOut();
						$( '#start-backup-btn' ).prop( 'disabled', false );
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
		 * Start timer
		 */
		startTimer: function() {
			BackupEase.startTime = Date.now();
			$( '#progress-timer' ).text( '00:00' );
			
			BackupEase.timerInterval = setInterval( function() {
				const elapsed = Math.floor( ( Date.now() - BackupEase.startTime ) / 1000 );
				const minutes = Math.floor( elapsed / 60 );
				const seconds = elapsed % 60;
				const formatted = String( minutes ).padStart( 2, '0' ) + ':' + String( seconds ).padStart( 2, '0' );
				$( '#progress-timer' ).text( formatted );
			}, 1000 );
		},
		
		/**
		 * Stop timer
		 */
		stopTimer: function() {
			if( BackupEase.timerInterval ) {
				clearInterval( BackupEase.timerInterval );
				BackupEase.timerInterval = null;
			}
		},
		
		/**
		 * Toggle delete dropdown menu
		 */
		toggleDeleteDropdown: function( e ) {
			e.preventDefault();
			e.stopPropagation();
			
			const $dropdown = $( e.currentTarget ).closest( '.backupease-delete-dropdown' );
			
			// Close other dropdowns
			$( '.backupease-delete-dropdown' ).not( $dropdown ).removeClass( 'active' );
			
			// Toggle current dropdown
			$dropdown.toggleClass( 'active' );
		},
		
		/**
		 * Delete from specific provider
		 */
		deleteFromProvider: function( e ) {
			e.preventDefault();
			
			const $link = $( e.currentTarget );
			const backupId = $link.data( 'backup-id' );
			const provider = $link.data( 'provider' );
			const providerLabel = provider === 'local' ? 'Local' : provider.charAt( 0 ).toUpperCase() + provider.slice( 1 );
			
			if( !confirm( 'Are you sure you want to delete this backup from ' + providerLabel + '? This action cannot be undone.' ) ) {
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
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || 'Backup deleted from ' + providerLabel );
						
						if( response.data.removed_completely ) {
							// Backup was removed from all storage - remove the row
							$row.fadeOut( function() {
								$( this ).remove();
								
								// Check if table is empty
								if( $( '.backupease-backups-table tbody tr' ).length === 0 ) {
									$( '.backupease-backups-table' ).replaceWith(
										'<p class="backupease-empty-state">' +
										'<span class="dashicons dashicons-info"></span>' +
										'No backups found. Create your first backup from the Manual Backup tab.' +
										'</p>'
									);
								}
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
						const message = response.data && response.data.message ? response.data.message : 'Failed to delete backup';
						const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"><span class="dashicons dashicons-warning"></span> ' + message + '</p>' );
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
					const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"><span class="dashicons dashicons-warning"></span> ' + BackupEaseAjaxObj.i18n.unknownError + '</p>' );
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
		},
		
		/**
		 * Retry / on-demand upload to a storage provider.
		 *
		 * Flow:
		 *   1. Open SSE stream — all progress and completion driven by server-sent events.
		 *   2. Fire one POST to backupease_retry_upload (non-blocking loopback, returns immediately).
		 *   3. Background worker runs the upload server-to-server; progress transient feeds SSE.
		 *   4. SSE 'complete' event carries message + actions_html; 'error' event carries phase.
		 */
		retryUpload: function( e ) {
			e.preventDefault();
			
			const $btn = $( e.currentTarget );
			const backupId = $btn.data( 'backup-id' );
			const provider = $btn.data( 'provider' );
			const providerLabel = 'local' === provider ? 'Local Server' : provider.charAt( 0 ).toUpperCase() + provider.slice( 1 ).replace( /drive/i, 'Drive' );
			
			const $row = $btn.closest( 'tr' );
			const originalHtml = $btn.html();
			
			// --- Show progress bar ---
			const $progress = $( '#backup-progress' );
			$progress
				.removeClass( 'backupease-progress-complete backupease-progress-error' )
				.fadeIn();
			$( '#cancel-backup-btn' )
				.show()
				.off( 'click.retryUpload' )
				.one( 'click.retryUpload', function( evt ) {
					evt.preventDefault();
					stopPolling();
					BackupEase.stopTimer();
					$progress.fadeOut( function() {
						$progress.removeClass( 'backupease-progress-complete backupease-progress-error' );
					} );
					$btn.html( originalHtml );
					$btn.prop( 'disabled', false );
					BackupEase.showNotice(
						'info',
						BackupEaseAjaxObj.i18n.uploadRunningInBackground || 'Upload is running in the background.'
					);
				} );
			$( '#progress-status' ).text( 'Uploading to ' + providerLabel + '...' );
			$( '#progress-fill' ).css( 'width', '0%' );
			$( '#progress-percentage' ).text( '0%' );
			$( '#progress-details' ).text( '' );
			BackupEase.startTimer();
			
			$btn.prop( 'disabled', true );
			$btn.html( '<span class="dashicons dashicons-update spin"></span>' );
			
			// --- Helper: stop polling ---
			let pollInterval = null;
			
			const stopPolling = function() {
				if( pollInterval ) {
					clearInterval( pollInterval );
					pollInterval = null;
				}
			};
			
			// --- Helper: show upload error ---
			const onUploadError = function( message ) {
				stopPolling();
				BackupEase.stopTimer();
				
				$( '#progress-status' ).text( message || BackupEaseAjaxObj.i18n.uploadFailed || 'Upload failed' );
				$( '#progress-details' ).text( '' );
				$progress.addClass( 'backupease-progress-error' );
				
				setTimeout( function() {
					$progress.fadeOut( function() {
						$progress.removeClass( 'backupease-progress-complete backupease-progress-error' );
						$( '#cancel-backup-btn' ).off( 'click.retryUpload' ).show();
					} );
				}, 5000 );
				
				$btn.html( originalHtml );
				$btn.prop( 'disabled', false );
			};
			
			// --- Step 1: Poll progress every 2 seconds (short-lived requests, no proxy timeout) ---
			const pollProgress = function() {
				$.ajax( {
					url: BackupEaseAjaxObj.ajaxUrl,
					type: 'POST',
					data: {
						action: 'backupease_get_upload_progress',
						security: BackupEaseAjaxObj.security.getUploadProgress,
						backup_id: backupId,
					},
					success: function( response ) {
						if( !response.success ) {
							return; // Transient read error — keep polling
						}
						const state = response.data;
						const pct = Math.round( state.progress || 0 );
						
						$( '#progress-fill' ).css( 'width', pct + '%' );
						$( '#progress-percentage' ).text( pct + '%' );
						
						if( state.phase ) {
							$( '#progress-status' ).text( state.phase );
						}
						if( state.uploaded && state.total && state.total > 0 ) {
							$( '#progress-details' ).text(
								BackupEase.formatBytes( state.uploaded ) + ' / ' + BackupEase.formatBytes( state.total )
							);
						}
						
						if( 'complete' === state.status ) {
							stopPolling();
							BackupEase.stopTimer();
							
							$( '#progress-fill' ).css( 'width', '100%' );
							$( '#progress-percentage' ).text( '100%' );
							$( '#progress-status' ).text( state.phase || BackupEaseAjaxObj.i18n.uploadComplete || 'Upload complete' );
							$( '#progress-details' ).text( '' );
							$progress.addClass( 'backupease-progress-complete' );
							
							BackupEase.showNotice( 'success', state.message || BackupEaseAjaxObj.i18n.uploadComplete );
							
							if( state.actions_html ) {
								$btn.replaceWith( state.actions_html );
								BackupEase.bindRecentBackupsEvents( $row.closest( 'table' ) );
							}
							else {
								location.reload();
							}
							
							setTimeout( function() {
								$progress.fadeOut( function() {
									$progress.removeClass( 'backupease-progress-complete backupease-progress-error' );
									$( '#cancel-backup-btn' ).off( 'click.retryUpload' ).show();
								} );
							}, 3000 );
							
						}
						else if( 'error' === state.status ) {
							onUploadError( state.phase || BackupEaseAjaxObj.i18n.uploadFailed || 'Upload failed' );
						}
					},
					error: function() {
						// Transient network error — keep polling
					}
				} );
			};
			
			pollProgress();
			pollInterval = setInterval( pollProgress, 5000 );
			
			// --- Step 2: Fire the non-blocking loopback — returns immediately with {status:'started'} ---
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_retry_upload',
					security: BackupEaseAjaxObj.security.retryUpload,
					backup_id: backupId,
					provider: provider,
				},
				success: function( response ) {
					if( !response.success ) {
						const msg = response.data && response.data.message ? response.data.message : BackupEaseAjaxObj.i18n.unknownError;
						onUploadError( msg );
					}
					// On success ( status: 'started' ), do nothing — SSE drives everything.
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
			
			if( !confirm( 'Are you sure you want to delete this backup from ALL storage locations? This action cannot be undone.' ) ) {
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
					if( response.success ) {
						BackupEase.showNotice( 'success', response.data.message || 'Backup deleted from all storage locations' );
						$row.fadeOut( function() {
							$( this ).remove();
							
							// Check if table is empty
							if( $( '.backupease-backups-table tbody tr' ).length === 0 ) {
								$( '.backupease-backups-table' ).replaceWith(
									'<p class="backupease-empty-state">' +
									'<span class="dashicons dashicons-info"></span>' +
									'No backups found. Create your first backup from the Manual Backup tab.' +
									'</p>'
								);
							}
						} );
					}
					else {
						const message = response.data && response.data.message ? response.data.message : 'Failed to delete backup';
						const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"><span class="dashicons dashicons-warning"></span> ' + message + '</p>' );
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
					const $err = $( '<p class="backupease-inline-error" style="color:#d63638;margin:4px 0 0;"><span class="dashicons dashicons-warning"></span> ' + BackupEaseAjaxObj.i18n.unknownError + '</p>' );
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
		},
		
		/**
		 * Handle Local retention policy change
		 */
		handleRetentionLocalPolicyChange: function() {
			const policy = $( '#retention-local-policy' ).val();
			const $countRow = $( '#retention-local-count-row' );
			const $daysRow = $( '#retention-local-days-row' );
			
			// Show/hide fields based on policy
			if( 'count' === policy ) {
				$countRow.show();
				$daysRow.hide();
			}
			else if( 'days' === policy ) {
				$countRow.hide();
				$daysRow.show();
			}
			else if( 'both' === policy ) {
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
			
			if( isEnabled ) {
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
			if( 'count' === policy ) {
				$countRow.show();
				$daysRow.hide();
			}
			else if( 'days' === policy ) {
				$countRow.hide();
				$daysRow.show();
			}
			else if( 'both' === policy ) {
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
			
			if( isEnabled ) {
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
			
			if( isGoogleDriveChecked ) {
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
			if( $( e.currentTarget ).is( ':checked' ) ) {
				$( sectionId ).slideDown();
			}
			else {
				$( sectionId ).slideUp();
			}
		},
		
		/**
		 * Validate Google Drive credentials
		 */
		validateGoogleDriveCredentials: function() {
			const clientId = $( '#google-drive-client-id' ).val().trim();
			const clientSecret = $( '#google-drive-client-secret' ).val().trim();
			const $connectBtn = $( '#connect-googledrive-btn' );
			
			if( clientId && clientSecret ) {
				$connectBtn.prop( 'disabled', false );
			}
			else {
				$connectBtn.prop( 'disabled', true );
			}
		},
		
		/**
		 * Connect to Google Drive
		 */
		connectGoogleDrive: function( e ) {
			e.preventDefault();
			
			const clientId = $( '#google-drive-client-id' ).val().trim();
			const clientSecret = $( '#google-drive-client-secret' ).val().trim();
			
			if( !clientId || !clientSecret ) {
				BackupEase.showNotice( 'error', 'Please fill in both Client ID and Client Secret before connecting.' );
				return;
			}
			
			// Build OAuth URL - routes through WordPress admin so no direct-access file is needed.
			// The matching server-side handler is Plugin::handle_google_oauth_callback() hooked on admin_init.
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
			
			// Redirect to Google OAuth
			window.location.href = authUrl;
		},
		
		/**
		 * Disconnect from Google Drive
		 */
		disconnectGoogleDrive: function( e ) {
			e.preventDefault();
			
			if( !confirm( 'Are you sure you want to disconnect from Google Drive? You will need to reconnect to upload backups.' ) ) {
				return;
			}
			
			const $button = $( e.currentTarget );
			const originalText = $button.html();
			
			$button.prop( 'disabled', true ).html( '<span class="dashicons dashicons-update spin"></span> Disconnecting...' );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_settings',
					security: BackupEaseAjaxObj.security.saveSettings,
					data: 'backupease[google_drive_token]=&backupease[google_drive_refresh]='
				},
				success: function( response ) {
					if( response.success ) {
						BackupEase.showNotice( 'success', 'Disconnected from Google Drive successfully' );
						setTimeout( function() {
							location.reload();
						}, 1500 );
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
		 * Load the backup log from the server
		 */
		loadBackupLog: function() {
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
					if( response.success ) {
						const log = response.data.log || '';
						$textarea.val( log.length ? log : '(No log entries yet)' );
						$textarea.show();
						// Scroll to bottom
						$textarea[ 0 ].scrollTop = $textarea[ 0 ].scrollHeight;
					}
					else {
						$textarea.val( '(Failed to load log)' );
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
			const label = $btn.html();
			
			if( !text ) {
				return;
			}
			
			const done = function() {
				$btn.html( '<span class="dashicons dashicons-yes"></span> Copied!' );
				setTimeout( function() {
					$btn.html( label );
				}, 2000 );
			};
			
			if( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( done ).catch( function() {
					BackupEase.copyLogFallback( text, done );
				} );
			}
			else {
				BackupEase.copyLogFallback( text, done );
			}
		},
		
		/**
		 * Fallback copy via execCommand
		 *
		 * @param {string}   text Text to copy
		 * @param {Function} done Callback on success
		 */
		copyLogFallback: function( text, done ) {
			const $temp = $( '<textarea>' ).css( { position: 'absolute', left: '-9999px' } ).val( text );
			$( 'body' ).append( $temp );
			$temp[ 0 ].select();
			document.execCommand( 'copy' );
			$temp.remove();
			done();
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
			if( zipPath ) {
				pathText += 'Files backup: ' + zipPath;
			}
			if( dbPath ) {
				if( pathText ) {
					pathText += '\n';
				}
				pathText += 'Database backup: ' + dbPath;
			}
			
			if( !pathText ) {
				return;
			}
			
			const done = function() {
				$btn.html( '<span class="dashicons dashicons-yes"></span> Copied!' );
				$btn.attr( 'title', 'Path copied! Download via FTP or File Manager' );
				setTimeout( function() {
					$btn.html( label );
					$btn.attr( 'title', $btn.data( 'original-title' ) || 'Copy file path for FTP/File Manager download' );
				}, 3000 );
			};
			
			// Store original title
			if( !$btn.data( 'original-title' ) ) {
				$btn.data( 'original-title', $btn.attr( 'title' ) );
			}
			
			if( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( pathText ).then( done ).catch( function() {
					BackupEase.copyLogFallback( pathText, done );
				} );
			}
			else {
				BackupEase.copyLogFallback( pathText, done );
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
		 * Clear the log file
		 */
		clearLog: function( e ) {
			e.preventDefault();
			
			if( !window.confirm( BackupEaseAjaxObj.i18n.confirmClearLog ) ) {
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
					if( response.success ) {
						$textarea.val( '(No log entries yet)' );
					}
				},
				complete: function() {
					$link.removeClass( 'disabled' );
				}
			} );
		},
		
		/**
		 * Toggle files exclusion section visibility based on Include Files checkbox (manual backup)
		 */
		handleBackupFilesChange: function() {
			if( $( '#backup-files' ).is( ':checked' ) ) {
				$( '#exclusions-files-section' ).slideDown();
			}
			else {
				$( '#exclusions-files-section' ).slideUp();
			}
		},
		
		/**
		 * Toggle tables exclusion section visibility based on Include Database checkbox (manual backup)
		 */
		handleBackupDatabaseChange: function() {
			if( $( '#backup-database' ).is( ':checked' ) ) {
				$( '#exclusions-tables-section' ).slideDown();
			}
			else {
				$( '#exclusions-tables-section' ).slideUp();
			}
		},
		
		/**
		 * Toggle files exclusion section visibility based on Include Files checkbox (scheduled backup)
		 */
		handleScheduleFilesChange: function() {
			if( $( '#schedule-backup-files' ).is( ':checked' ) ) {
				$( '#exclusions-files-section-scheduled' ).slideDown();
			}
			else {
				$( '#exclusions-files-section-scheduled' ).slideUp();
			}
		},
		
		/**
		 * Toggle tables exclusion section visibility based on Include Database checkbox (scheduled backup)
		 */
		handleScheduleDatabaseChange: function() {
			if( $( '#schedule-backup-database' ).is( ':checked' ) ) {
				$( '#exclusions-tables-section-scheduled' ).slideDown();
			}
			else {
				$( '#exclusions-tables-section-scheduled' ).slideUp();
			}
		},
		
		/**
		 * Show/hide the day selector row based on the selected backup frequency
		 */
		handleFrequencyChange: function() {
			const freq = $( '#schedule-frequency' ).val();
			if( 'weekly' === freq || 'monthly' === freq ) {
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
			
			if( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one table to exclude' );
				return;
			}
			
			const $excludedList = $( '#excluded-tables-list' );
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const $checkbox = $( this );
				const tableName = $checkbox.val();
				
				if( $excludedList.find( '[data-table="' + tableName + '"]' ).length > 0 ) {
					return;
				}
				
				$checkbox.closest( 'label' ).remove();
				
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-table', tableName );
				$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
				$item.append( '<span class="dashicons dashicons-database"></span>' );
				$item.append( '<span class="exclusion-path">' + tableName + '</span>' );
				$excludedList.append( $item );
			} );
			
			BackupEase._saveTableExclusions( false );
		},
		
		/**
		 * Save table exclusions (scheduled backup panel)
		 */
		moveTablesRightScheduled: function( e ) {
			e.preventDefault();
			
			const $checkedBoxes = $( '#available-tables-list-scheduled input[type="checkbox"]:checked' );
			
			if( $checkedBoxes.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one table to exclude' );
				return;
			}
			
			const $excludedList = $( '#excluded-tables-list-scheduled' );
			$excludedList.find( '.backupease-empty-state' ).remove();
			
			$checkedBoxes.each( function() {
				const $checkbox = $( this );
				const tableName = $checkbox.val();
				
				if( $excludedList.find( '[data-table="' + tableName + '"]' ).length > 0 ) {
					return;
				}
				
				$checkbox.closest( 'label' ).remove();
				
				const $item = $( '<div class="backupease-excluded-item"></div>' );
				$item.attr( 'data-table', tableName );
				$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
				$item.append( '<span class="dashicons dashicons-database"></span>' );
				$item.append( '<span class="exclusion-path">' + tableName + '</span>' );
				$excludedList.append( $item );
			} );
			
			BackupEase._saveTableExclusions( true );
		},
		
		/**
		 * Move tables left (remove from exclusions)
		 */
		moveTablesLeft: function( e ) {
			e.preventDefault();
			
			const $checkedItems = $( '#excluded-tables-list input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );
			
			if( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one table to remove' );
				return;
			}
			
			const $availableList = $( '#available-tables-list' );
			
			$checkedItems.each( function() {
				const tableName = $( this ).attr( 'data-table' );
				const $label = $( '<label class="backupease-checkbox-label"></label>' );
				$label.append( '<input type="checkbox" class="exclude-table-checkbox" value="' + tableName + '" />' );
				$label.append( tableName );
				$availableList.append( $label );
				$( this ).remove();
			} );
			
			if( $( '#excluded-tables-list .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-tables-list' ).html( '<p class="backupease-empty-state">No tables excluded</p>' );
			}
			
			BackupEase._saveTableExclusions( false );
		},
		
		/**
		 * Move tables left - scheduled panel
		 */
		moveTablesLeftScheduled: function( e ) {
			e.preventDefault();
			
			const $checkedItems = $( '#excluded-tables-list-scheduled input[type="checkbox"]:checked' ).closest( '.backupease-excluded-item' );
			
			if( $checkedItems.length === 0 ) {
				BackupEase.showNotice( 'warning', 'Please select at least one table to remove' );
				return;
			}
			
			const $availableList = $( '#available-tables-list-scheduled' );
			
			$checkedItems.each( function() {
				const tableName = $( this ).attr( 'data-table' );
				const $label = $( '<label class="backupease-checkbox-label"></label>' );
				$label.append( '<input type="checkbox" class="exclude-table-checkbox-scheduled" value="' + tableName + '" />' );
				$label.append( tableName );
				$availableList.append( $label );
				$( this ).remove();
			} );
			
			if( $( '#excluded-tables-list-scheduled .backupease-excluded-item' ).length === 0 ) {
				$( '#excluded-tables-list-scheduled' ).html( '<p class="backupease-empty-state">No tables excluded</p>' );
			}
			
			BackupEase._saveTableExclusions( true );
		},
		
		/**
		 * Save file exclusions and sync both panels
		 */
		_saveFileExclusions: function( listSelector, isScheduled ) {
			const exclusions = [];
			$( listSelector + ' .backupease-excluded-item' ).each( function() {
				const path = $( this ).attr( 'data-path' );
				if( path ) {
					exclusions.push( path );
				}
			} );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_settings',
					security: BackupEaseAjaxObj.security.saveSettings,
					data: 'backupease[exclusions]=' + encodeURIComponent( JSON.stringify( exclusions ) )
				},
				success: function( response ) {
					if( response.success ) {
						const otherSelector = isScheduled ? '#excluded-paths-list' : '#excluded-paths-list-scheduled';
						$( otherSelector ).empty();
						if( exclusions.length === 0 ) {
							$( otherSelector ).html( '<p class="backupease-empty-state">No exclusions configured</p>' );
						}
						else {
							exclusions.forEach( function( path ) {
								const $item = $( '<div class="backupease-excluded-item"></div>' );
								$item.attr( 'data-path', path );
								$item.append( '<input type="checkbox" class="exclude-path-checkbox" />' );
								$item.append( '<span class="dashicons dashicons-category"></span>' );
								$item.append( '<span class="exclusion-path">' + path + '</span>' );
								$( otherSelector ).append( $item );
							} );
						}
					}
				},
				error: function() {
					BackupEase.showNotice( 'error', BackupEaseAjaxObj.i18n.unknownError );
				}
			} );
		},
		
		/**
		 * Save table exclusions and sync both panels
		 */
		_saveTableExclusions: function( isScheduled ) {
			const listSelector = isScheduled ? '#excluded-tables-list-scheduled' : '#excluded-tables-list';
			const excludedTables = [];
			
			$( listSelector + ' .backupease-excluded-item' ).each( function() {
				const table = $( this ).attr( 'data-table' );
				if( table ) {
					excludedTables.push( table );
				}
			} );
			
			$.ajax( {
				url: BackupEaseAjaxObj.ajaxUrl,
				type: 'POST',
				data: {
					action: 'backupease_save_excluded_tables',
					security: BackupEaseAjaxObj.security.saveSettings,
					excluded_tables: excludedTables
				},
				success: function( response ) {
					if( response.success ) {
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
			const availableSelector = isScheduled ? '#available-tables-list' : '#available-tables-list-scheduled';
			const excludedSelector = isScheduled ? '#excluded-tables-list' : '#excluded-tables-list-scheduled';
			const checkboxClass = isScheduled ? 'exclude-table-checkbox' : 'exclude-table-checkbox-scheduled';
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
				if( excludedTables.indexOf( table ) !== -1 ) {
					const $item = $( '<div class="backupease-excluded-item"></div>' );
					$item.attr( 'data-table', table );
					$item.append( '<input type="checkbox" class="excluded-table-item-checkbox" />' );
					$item.append( '<span class="dashicons dashicons-database"></span>' );
					$item.append( '<span class="exclusion-path">' + table + '</span>' );
					$( excludedSelector ).append( $item );
				}
				else {
					const $label = $( '<label class="backupease-checkbox-label"></label>' );
					$label.append( '<input type="checkbox" class="' + checkboxClass + '" value="' + table + '" />' );
					$label.append( table );
					$( availableSelector ).append( $label );
				}
			} );
			
			if( $( excludedSelector + ' .backupease-excluded-item' ).length === 0 ) {
				$( excludedSelector ).html( '<p class="backupease-empty-state">No tables excluded</p>' );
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
			if( $( this ).is( ':checked' ) ) {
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