=== BackupEase - Scheduled Backup, Restore & Site Migration ===
Contributors: precisionwp
Tags: google drive, shared hosting, wp-cli cloud backup, backup
Requires at least: 5.3
Tested up to: 7.1
Stable tag: 2.7.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: backupease
Domain Path: /languages

Google Drive backup and scheduled backups that finish on any host, shared hosting included. One-click restore, WP-CLI or chunked PHP, no timeouts.

== Description ==

Tired of WordPress backups that time out or fail on shared hosting? BackupEase is built to just work, reliably. Run scheduled backups, keep a Google Drive backup off-site, and restore your site in one click.

- **Never times out**: Automatically uses WP-CLI when available, or falls back to chunked PHP, so your backup finishes on any server.
- **Runs itself**: Schedule automatic backups to Google Drive, with a rolling history and retention per storage provider.
- **Move fast**: Migrate an entire site to a new host in minutes with one-click migration ([BackupEase Pro](https://precisionwp.net/product/backupease/)).

**BackupEase** is a powerful yet user-friendly WordPress backup plugin that protects your website data with automated backups, flexible scheduling, and multiple storage options. BackupEase combines intelligent backup technology with an intuitive interface to make website protection effortless.

= Key Benefits =

- **Intelligent Backup System**: Uses WP-CLI when available for the fastest backups, otherwise runs in pure PHP on any host
- **Flexible Scheduling**: Daily, weekly, or monthly automated backups at your preferred time
- **Multiple Storage Options**: Local storage and Google Drive built in; unlock FTP, SFTP, OneDrive, Dropbox and S3-compatible storage with [BackupEase Pro](https://precisionwp.net/product/backupease/)
- **Smart Exclusions**: Exclude unnecessary files and folders to save time and space
- **Real-Time Progress**: Monitor backup progress with detailed status updates
- **WP-CLI Integration**: Background processing for large sites without timeout issues
- **Google Drive Backup**: Upload backups to Google Drive with OAuth integration. Each finished upload is checked against the size of the backup file
- **Backup Retention**: Auto-delete old backups by count, age, or both - per storage provider
- **Encrypted Credentials**: Your Google Drive login details are encrypted, never stored in plain text
- **Works on Any Host**: No shell access, no configuration - it just works

== Features ==

= Backup Methods =
- **Manual Backup**: Create a backup anytime with a single click.
- **Scheduled Backup**: Set it and forget it - daily, weekly, or monthly.
- **Works on Any Host**: Automatically uses WP-CLI when available for speed, or pure PHP when it isn't - no shell access needed, no timeouts.
- **Full Site Backup**: Complete database and file backups, so nothing gets left behind.

= Restore =
- **One-Click Restore**: Put your site back from any backup, database, files, or both, without phpMyAdmin or FTP.
- **Safe by Default**: Your old database is set aside instead of deleted, and replaced files are kept, so a restore that fails partway through undoes itself.
- **Undo**: Changed your mind after a restore finished? One click gives you your site back exactly as it was, for up to 24 hours.
- **Test a Backup**: Check that a backup is complete and readable without touching your live site.

= Easy to Manage =
- **Backup History**: See every backup, with status, size, and method, from one dashboard.
- **One-Click Downloads**: Download your database or files anytime.
- **Live Progress**: Watch your backup happen in real time and cancel it if you need to.
- **Backup Log**: A clear, timestamped record of everything BackupEase has done.
- **Retry Failed Uploads**: If an upload fails, retry it with one click instead of running the whole backup again.
- **Preview Before Cleanup**: See exactly which old backups will be removed before it happens.
- **Delete Several at Once**: Tick backups in Recent Backups and delete them together, from every storage location.
- **Dashboard Box**: The WordPress Dashboard shows your last backup, where it is stored, and the next scheduled run.
- **Site Health Check**: Tools > Site Health warns you when no backup has finished in the last 7 days, or when WP-Cron is switched off and scheduled backups may not run.
- **Quick Menu**: Each BackupEase tab has its own link in the admin menu.

= Reliable Scheduling =
- **Flexible Schedules**: Daily, weekly, or monthly, at whatever time works for you.
- **Monthly on a Set Date**: Pick the day of the month a monthly backup runs, or the last day.
- **Last Run at a Glance**: Each schedule shows whether its last run succeeded, finished with a warning, or failed.
- **Timezone-Aware**: Backups run on your site's actual time, not a server default.
- **Email Notifications**: Get an email when a scheduled backup succeeds or fails, so you're never caught off guard.
- **Test Email**: Send a test email to check that backup emails reach you before a real backup ends.

= Storage & Retention =
- **Local & Google Drive Storage**: Keep backups on your server, off-site on Google Drive, or both.
- **Encrypted Credentials**: Your Google Drive connection details are encrypted, never stored in plain text.
- **Automatic Retention**: Old backups are cleaned up automatically by count, age, or both - set separately for each storage location, so you're never paying for storage you don't need.
- **Exclude What You Don't Need**: Skip cache and other unnecessary folders to keep backups fast and small.
- **Exclude by Name**: Skip a file or folder name in every folder, for example *.log or node_modules. Letter case does not matter, so *.mp4 also skips CLIP.MP4.
- **Privacy Policy Text**: Settings > Privacy > Policy Guide gets suggested text about your backups.

= Built for Reliability =
- **Adjustable Speed**: Choose how intensive a backup is, to match your server's limits.
- **No Timeouts**: Large sites are processed in chunks, so backups finish even on tight hosting plans.
- **Background Processing**: With WP-CLI, backups run in the background so they're not tied to your browser staying open.

= For Developers =
- **WP-CLI Commands**: [Run and manage backups from the command line](https://precisionwp.net/docs/backupease/hooks-filters-in-backupease/#elementor-toc__heading-anchor-7) with `wp backupease`.
- **Hooks & Filters**: Extend BackupEase with your own storage providers and custom logic.
- **More WP-CLI Commands**: List, verify, restore and delete backups, and create or change schedules, with `wp backupease list`, `verify`, `restore`, `delete` and `schedule`.

== Installation ==

= Automatic Installation =
1. Log in to your WordPress admin panel
2. Go to Plugins > Add New
3. Search for "BackupEase"
4. Click "Install Now" and then "Activate"
5. Navigate to the BackupEase menu to configure your settings

= Manual Installation =
1. Download the plugin zip file
2. Log in to your WordPress admin panel
3. Go to Plugins > Add New > Upload Plugin
4. Choose the downloaded zip file and click "Install Now"
5. Activate the plugin
6. Navigate to the BackupEase menu to configure your settings

= After Activation =
1. Go to the BackupEase menu in your WordPress admin
2. Configure your backup settings (aggressiveness, exclusions, storage)
3. Create your first manual backup to test the system
4. Set up scheduled backups if desired
5. Configure email notifications for scheduled backups

**Important:** The plugin will automatically detect if WP-CLI is available on your server. If WP-CLI is not available, BackupEase runs backups in pure PHP using chunked processing - no shell access required.

== Important Disclaimer ==

This plugin creates backups of your WordPress installation. While we strive to maintain reliability and stability:

* Backup performance depends on your server configuration, hosting environment, and site size
* Large sites may require longer backup times depending on the aggressiveness setting
* We strongly recommend testing the plugin in a staging environment first
* Always verify that backups are created successfully before relying on them
* Maintain regular backups and store them in multiple locations

== Server Compatibility Notice ==

Different server configurations may affect the plugin's functionality:

* **WP-CLI (optional)**: Faster backups for HTTP-initiated runs require WP-CLI plus the shell_exec function. Driving WP-CLI from system cron requires only SSH access.
* **PHP Backup Runner**: Works on every server, no shell access required. May take longer for very large sites.
* **Shared Hosting**: May have restrictions on execution time and memory
* **Storage Space**: Ensure adequate disk space for backup files
* **.htaccess**: Some features may require Apache or compatible web servers
* **File Permissions**: Proper permissions required for backup file creation

If you experience any issues, please check with your hosting provider about server limitations.

== External services ==

This plugin connects to Google Drive (an external service) only when you explicitly enable and configure Google Drive as a storage provider in the plugin settings. No data is sent externally for core backup functionality (local backups).

= Google Drive API =

* What the service is: Google's cloud storage API, used to upload backup archives to your own Google Drive account.
* What it is used for: Off-site storage and retrieval of your backup .zip / .sql files, plus listing and deleting previously uploaded backups for retention cleanup.
* What data is sent:
  - The backup archive file contents, uploaded to a folder named "BackupEase" created by this plugin in your own Drive.
  - The OAuth client ID and client secret you supply in Settings, used solely to exchange the authorization code for access / refresh tokens.
  - Minimal metadata required by the Drive API (file name, MIME type, parent folder ID).
* When it is sent:
  - During the one-time OAuth connection flow when you click "Connect to Google Drive".
  - Each time a backup completes and Google Drive is selected as a target.
  - When you run retention cleanup or retry a failed upload.
* Account requirement: You must create your own Google Cloud project and provide your own Client ID / Client Secret. The plugin does not share a Google application with other users.
* Endpoints contacted:
  - https://accounts.google.com/o/oauth2/v2/auth
  - https://oauth2.googleapis.com/token
  - https://www.googleapis.com/drive/v3/files
  - https://www.googleapis.com/upload/drive/v3/files
* Google's Terms of Service: https://policies.google.com/terms
* Google's Privacy Policy: https://policies.google.com/privacy
* Google API Services User Data Policy: https://developers.google.com/terms/api-services-user-data-policy

== Frequently Asked Questions ==

= Do I need WP-CLI to use BackupEase? =
No, WP-CLI is optional. BackupEase automatically detects if WP-CLI is available and uses it for optimal performance when backups are triggered from the admin UI. If WP-CLI is not available, the plugin runs backups in pure PHP using chunked processing - no shell access required. SSH-equipped users can also paste the per-schedule crontab line shown in the Scheduled Backups tab to drive `wp backupease run` directly from system cron, bypassing PHP request timeouts entirely.

= Does BackupEase work on shared hosting? =
Yes, BackupEase is built to finish backups on shared hosting. Without WP-CLI, it runs in pure PHP and processes large sites in chunks, so backups do not time out. No shell access is needed. You can also lower the aggressiveness setting to match your hosting plan's limits.

= How do I set up scheduled backups to Google Drive? =
Connect Google Drive in Settings, then create a schedule with Google Drive as the storage target. You need your own Google Cloud project with a Client ID and Client Secret. Enter them in Settings and click "Connect to Google Drive". Then open the Scheduled Backups tab and choose daily, weekly or monthly, and the time you want.

= How long does a backup take? =
Backup time depends on your site size and server resources. Small sites (< 1GB) typically complete in minutes. Large sites may take longer. The aggressiveness setting controls how intensive the backup process is.

= Where are backups stored? =
By default, backups are stored on your server in a folder inside wp-content/uploads whose name ends in a long random code, for example, wp-content/uploads/backupease-a7f3.../staging. The random part is unique to your site and keeps the folder from being found by anyone browsing your site. You can also configure Google Drive integration to store backups off-site.

= Can I exclude certain files from backups? =
Yes, you can configure file and folder exclusions in the Settings tab. Common exclusions include cache directories, staging directories, and temporary files. To skip a name in every folder, type it in the box above the exclusion list and click Add, for example *.log or node_modules.

= What happens if a backup fails? =
If a scheduled backup fails, BackupEase tries it once more about 30 minutes later, and you'll receive an email notification (if enabled). You can view the error details in the backup history. Failed backups can be retried manually.

= Can I cancel a running backup? =
Yes, you can cancel a backup in progress using the Cancel button on the progress bar. This will stop the backup process and clean up temporary files.

= How do I restore a backup? =
Open the Restore tab, pick a backup and press Restore. You can restore the database, the files, or both. No phpMyAdmin and no FTP needed.

Your current database is kept aside while the restore runs, so if the result is not what you expected you can press Undo and get your site back exactly as it was. If the restore fails partway through, BackupEase puts everything back on its own.

Restoring a backup onto a different web address (moving a site to a new domain) needs BackupEase Pro 2.1 or newer, because every address saved inside the database has to be rewritten, including the ones buried inside theme and plugin settings. With Pro installed, BackupEase does that rewriting for you as part of the restore. The free plugin restores a site onto the address it was taken from.

Pro looks for your old address written every way it is likely to appear: with or without https, with or without www at the front, the form page builders such as Elementor save it in, the form used when one address is stored inside another such as a saved redirect, and the coded form some plugins keep their settings in. So links written before you moved to a secure certificate are caught too. If a handful of images or links still point at the old site after a move, it will be a plugin that stores its settings in an unusual format, and you can fix those by hand.

= Can I check a backup without restoring it? =
Yes. Press Test next to any backup. BackupEase reads the whole database file into a temporary copy, checks it is complete and readable, then throws the copy away. Nothing on your site is changed.

From the command line, `wp backupease verify <id>` (or `--latest`) does the same check. It prints OK or what is wrong, and ends with an error code on a bad backup, so monitoring scripts can use it.

= Can I restore from the command line when wp-admin does not load? =
Yes, if SSH and WP-CLI work. Run `wp backupease restore <id>` (or `--latest`). Add `--database-only` or `--files-only` to restore part of it. When it finishes, check the site, then run `wp backupease restore --keep`, or `--undo` within 24 hours to put the site back.

A restore that includes the database puts back the backup list from that moment too, so the restored backup and any newer ones no longer show in Recent Backups or `wp backupease list`. Their files stay on disk.

= Can a monthly backup run on a fixed date? =
Yes. When you pick Monthly for a schedule, choose the day of the month (1 to 28) or Last day. A schedule made before this option keeps running every 30 days until you edit it and pick a day.

= Can I manage backups and schedules from the command line? =
Yes, with WP-CLI. `wp backupease list` shows your backups, `wp backupease delete <id>` removes one from every storage location, and `wp backupease schedule` lists, creates, changes, pauses and deletes schedules. `wp backupease run` exits with an error when an upload failed, and stops before it starts when none of its storage destinations can be used.

= Does BackupEase work on WordPress Multisite? =
Basic compatibility exists.

Practical implications if you run it on Multisite:
- Network-activate or per-site activate - both work, but admin UI appears under each subsite's admin (no Network Admin page).
- Backups will include everything (good for disaster recovery, bad if you wanted per-subsite isolation).
- Restoring would restore the entire network from one archive - there's no per-subsite restore.
- Scheduled backups configured on subsite A won't be visible from subsite B; each site has its own schedule list.

= How are my Google Drive credentials protected? =
BackupEase encrypts your Google Drive OAuth tokens and client secret at rest using AES-256-CBC. The encryption key is derived from your WordPress secret keys. Existing plaintext credentials are automatically migrated to encrypted form the first time you save settings.

= Why is WP-CLI mode not activating even though WP-CLI is installed? =
BackupEase requires PHP's exec() function to be enabled in addition to WP-CLI being installed. This is because WP-CLI's `wp db export` command calls exec() internally. If exec() is disabled via disable_functions in your server's php.ini, BackupEase will automatically fall back to PHP chunked mode. You can check your server's detected capabilities on the Settings page.

= Can I keep separate backup retention policies for local and Google Drive storage? =
Yes. BackupEase supports per-provider retention settings. You can keep more local backups (e.g., 10) while keeping fewer on Google Drive (e.g., 3), or configure different age-based policies for each location. Configure these in Settings → Backup Retention.

= Does this plugin contact external services? =
Only if you enable Google Drive as a storage target. In that case the plugin communicates with the Google Drive API to upload, list, and delete your backup files in your own Drive account, and with Google's OAuth 2.0 endpoints to authenticate. Nothing is sent externally for local-storage backups. See the "External services" section above for full details, including what data is sent and links to Google's Terms of Service and Privacy Policy.

= Is there a Pro version? =

Yes. [BackupEase Pro](https://precisionwp.net/product/backupease/) is an add-on that runs alongside the free plugin, from the same dashboard. It needs the free plugin installed and active.

**More storage destinations**:

- FTP
- SFTP
- Microsoft OneDrive
- Dropbox
- S3-compatible (Amazon S3, DigitalOcean Spaces, Backblaze B2, or Wasabi)

**Advanced scheduling**:
Create as many named schedules as you need, each with its own frequency (from hourly up to monthly), time of day, scope of a database, files or both, storage destinations, and notification address.

**One-click migration**:
Move a WordPress site to another server without FTP access to the source. Generate a key on the old site, paste it on the new one, and the files, database, URLs, and wp-config.php are all handled for you.

**Automatic updates** delivered from PrecisionWP once your license is activated.

= Where can I get support? =

For support, please visit our [support page](https://precisionwp.net/my-account/support/) or contact us through the plugin's support forum.

**Support Resources:**

- [Documentation](https://precisionwp.net/docs/backupease/installing-backupease-on-your-wordpress-site/)
- [Tutorials](https://precisionwp.net/tutorials/)
- [Support Forum](https://wordpress.org/support/plugin/backupease/)
- [PrecisionWP Website](https://precisionwp.net/)
- [BackupEase Pro](https://precisionwp.net/product/backupease/)

Unlock all Pro features with BackupEase Pro.

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the BackupEase plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/4065caa0-41fc-4811-ab88-ce768e1f03a0). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Screenshots ==

1. Dashboard
2. Manual Backup
3. Scheduled Backups
4. Restore
5. Backup Log
6. License
7. Settings

== Changelog ==

= 2.7.0 =

- Added: Recent Backups list checks every backup file on disk, not only the 20 shown (performance)
- Added: Log a warning when a backup notification email could not be sent
- Added: Site Health warns when the uploads folder lists its files on the web
- Fixed: Fix the Plugin Check findings (6 Dec)
- Fixed: A database backup can be cut short and still be reported as "Backup completed successfu...
- Fixed: Site Health shows a red "No successful backup in the last 7 days" for sites that back up monthly
- Fixed: Google connect no longer crashes when Google sends a bad reply
- Fixed: Retry a failed scheduled backup once after a short wait
- Fixed: Google Drive upload is not checked against the local file size
- Fixed: Restore tab shows raw dates and code names for storage, and hides good backups after failed runs
- Fixed: Undo data cleanup is scheduled again after the plugin is deactivated and reactivated
- Fixed: Say so when saved Google Drive keys cannot be unlocked after a move or key change
- Fixed: Backup emails say which schedule made the backup, or that it was manual, and show its label
- Fixed: Seen on nt.third-ear.com with BackupEase 2.6.0 (the release that fixed the earlier "Quo...
- Fixed: Test sFTP connection button is not working, showing "Network error. Please try again." ...
- Fixed: Built-in database backup writes binary columns as raw text, so they come back damaged
- Fixed: Wp backupease restore  from the command line, with --keep and --undo
- Fixed: Local Storage Retention set to 1. OneDrive Retention set to 7. Currently there are 10 b...
- Fixed: "Manage backup notifications" link in email footer sends to the wrong location
- Fixed: Schedules stop running after the plugin is turned off and on again
- Fixed: Exclude by name ignores capital letters, so *.mp4 also skips VIDEO.MP4
- Fixed: Do not delete a backup while a restore is using it
- Fixed: Still vulnerable in version 2.6.0: The PHP dumper runs scrub_secrets() on every generat...
- Fixed: Title: Google Drive auto cleanup cannot free space when Drive holds backup files that h...
- Fixed: Show why an upload failed in Recent Backups and the failure email
- Fixed: Warn when WP-Cron is switched off and schedules are on
- Fixed: Wp backupease schedule: --day-of-month option, and list shows the day for monthly schedules
- Fixed: WP-CLI database dump uses a snapshot (single-transaction) so the shop is not locked
- Fixed: Disconnect Google Drive also revokes the token at Google
- Fixed: Google Drive folder ID: take it from a pasted address, refuse a bad one
- Fixed: Wp backupease run refuses --database-only with --files-only
- Fixed: Exact sizes show as 1 MB, not 1024 KB
- Fixed: Dashboard database size updates after excluded tables change
- Fixed: Backup Log uses the site's date and time format
- Fixed: Wp backupease run checks storage destinations before it starts
- Fixed: Folder tree refuses paths that still contain '..'
- Fixed: Database backup: skip generated columns so the restore does not fail
- Fixed: File backup no longer hangs when the PHP memory limit is a plain number
- Fixed: Built-in database backup: read rows in UTC so TIMESTAMP values are not shifted on restore
- Fixed: Built-in database backup: split INSERTs at about 1 MB so restore does not fail

= 2.6.0 =

- Added: Monthly schedules can run on a chosen day of the month, or on the last day.
- Added: Delete several backups at once in Recent Backups.
- Added: Each schedule card shows how its last run went: success, warning or failed.
- Added: A BackupEase box on the WordPress Dashboard shows the last backup and the next scheduled run.
- Added: A Backups check in Tools > Site Health warns you when no backup has finished in the last 7 days.
- Added: A Send test email button, so you know backup emails reach you before a real backup ends.
- Added: Exclude a file or folder name in every folder, for example *.log or node_modules.
- Added: Suggested privacy policy text in Settings > Privacy > Policy Guide.
- Added: The BackupEase admin menu links straight to each tab.
- Added: New command line tools: `wp backupease list`, `verify` and `delete`, and `wp backupease schedule` to create and manage schedules.
- Improved: When a backup fails, BackupEase now tells you why (for example disk space or memory) and notices sooner when the backup process stopped.
- Improved: Closing the terminal no longer stops a backup started with `wp backupease run`.
- Improved: When Google Drive is full, the oldest backups there are removed before the new one uploads, following your Google Drive retention setting.
- Improved: Backup emails show the site's web address next to its name.
- Improved: Google Drive is greyed out in Manual Backup until it is connected.
- Improved: The review request shows only after your first complete backup.
- Improved: The database backup without WP-CLI keeps every row exactly once on a busy site, and large tables export faster.
- Improved: The database backup skips tables of another WordPress site that shares the same database.
- Fixed: Scheduled backups moved by an hour after a daylight saving or timezone change. They now stay at the time you chose.
- Fixed: A database view made a backup impossible to restore or test. Views are now left out, with a note in the log.
- Fixed: The progress bar jumped back and forth when a Google Drive upload was retried.
- Fixed: With email only on failure, no email was sent when a backup finished but an upload failed.
- Fixed: Clear log left the old entries in a copy of the log file.
- Fixed: Email subjects showed &amp; for site names with an ampersand.
- Fixed: Google Drive Test credentials messages showed &#39; instead of apostrophes.
- Fixed: The backup size estimate followed folder shortcuts (symlinks), which could give a false "not enough disk space" message.
- Fixed: Default exclusions did not work on sites whose wp-content folder has another name.
- Fixed: The exclusions picker had a grey gap under the folder tree.
- Fixed: The saved Google Drive client secret is no longer printed into the settings page source.
- Fixed: `wp backupease cleanup` removed real backups, the log and the Undo data. It now removes only leftovers from a stopped run.
- Fixed: `wp backupease run` reported success when an upload failed. It now ends with an error.

= 2.5.0 =

- Added: Clear the Plugin Check error on the emergency restore file
- Added: Suggested exclusions for cache and log folders
- Added: Copy system info for support button
- Added: Stop two backups running at once (duplicate scheduled trigger kills the live zip)
- Added: Show how much disk space local backups use
- Added: Warn when a scheduled backup was missed
- Added: Check and allow several notification email addresses
- Added: Edit the label of an existing backup
- Added: Update fields and field group design
- Added: Stop Chrome's "Save password?" popup when saving a backup label
- Fixed: Fix bug: Backup Log shows PRE_UPDATE backuped FAILED during execution
- Fixed: Fix bug: שגיאה: תהליך הרקע של WP-CLI נעצר לפני שהגיבוי התחיל: Fatal error:
- Fixed: Fix bug: Email about failed backup is insanely long
- Fixed: Fix bug: Progress bar jumped to 100% during upload
- Fixed: Fix bug: Recent Backups contains corrupted rows
- Fixed: Fix bug: Backup Progress log is littered

= 2.4.2 =

- Fixed: The Recent Backups table did not show an upload that succeeded when another upload for the same backup failed or was cancelled, until you reloaded the page. It now updates on its own.
- Fixed: A failed upload showed its error twice in the progress log. It now shows once, in red.

= 2.4.1 =

- Fixed: Connecting Google Drive could show as connected even when it was not fully working, so a backup could fail later with a warning. Setup now checks this before showing you are connected.
- Fixed: A folder the server would not let BackupEase read could stop a backup partway, leaving most files out. It is now skipped and the rest of the site is backed up.

= 2.4.0 =

- Added: Emergency restore. Create a private, one-time link in Settings that puts your site back even when WordPress will not load. It is also available from the command line, and from the email WordPress sends when a plugin breaks your site.
- Added: Offer to save a backup before you update WordPress, a plugin or a theme, so you can go back if something breaks. Choose what it saves and how many to keep in Settings. Automatic updates can wait for one too, if you turn that on.
- Added: Backups saved as .tar.gz or Zstandard (with BackupEase Pro) can now be restored, and the download buttons show the real format.
- Added: The Test button now works on backups that hold only files.
- Added: Each schedule can now keep its own number of local backups.
- Added: An upload that stalls or is cut off by your server now starts again on its own.
- Added: A setting to delete your backups and settings when the plugin is deleted. It is off by default.
- Fixed: Cleaning up old backups could delete another schedule's backups, or your last good one.
- Fixed: Progress messages and errors now show in your language.
- Fixed: Backups kept only in cloud storage could not always be restored.
- Fixed: Closing a "Restore stopped" message brought it back when the page was refreshed.
- Fixed: An undo that could not put back every file now keeps your old copies and tells you where they are.
- Fixed: A backup that stopped or hit a database error part way could be saved as if it had finished.
- Fixed: A restore that failed part way could leave temporary files and database tables behind.
- Fixed: A backup that failed to start now shows an error straight away.
- Fixed: Restoring a damaged backup could write files outside your site or replace files that should never be touched.
- Fixed: The Zstandard option could be chosen without BackupEase Pro, and the backup then came out as a ZIP.
- Fixed: The command line backup tool always made a ZIP, whatever format was chosen in Settings.
- Fixed: Backup downloads could be refused on Windows servers.
- Fixed: Security improvements, including who can manage backups on multisite networks, download links that did not always expire, backup file names that were easy to guess, private details kept in database copies, and restores that could run unsafe commands from a damaged backup.
- Fixed: Deleting BackupEase could also remove BackupEase Pro settings.
- Tweak: Large backups upload faster.
- Updated: Translations template.

= 2.3.3 =

- Added: Spanish translation.
- Fixed: The Hebrew translation was included with the plugin but never used, so everything stayed in English.
- Fixed: The plugin could stop loading if its saved settings were damaged by another tool.
- Fixed: Your Google Drive connection details could be stored unprotected after a change to the exclusions list.
- Fixed: The files that stop your backup folder being read over the web could go missing and were never put back. They are now checked every time the folder is used.
- Fixed: On some hosts the backup stopped with an error the moment you started it, because the plugin was not allowed to check how much free space the server had.
- Fixed: On any server, when the plugin's own folder inside Uploads was not there yet, it could fail to be created and the backup would not start. This affected the first backup after installing, and the first backup after updating from version 2.2.2 or older.
- Fixed: An upload that your server stopped part way could look stuck for hours with no error, and Cancel did nothing. It now shows an error so you can try again, and Cancel always clears it.
- Fixed: On Windows servers, the log was harder to read than it should be, showing messages that had nothing to do with your backup and sometimes missing parts of its own record.

= 2.3.2 =

- Fixed: The "Low" activity setting slowed the work down but not the reading and writing to disk, which is the part a shared host actually limits. A backup on "Low" now stays at 8 MB a second. It takes longer to finish, but it leaves your host's limit alone.
- Fixed: Cancelling a backup stopped the progress bar but left the work running on the server, sometimes for another hour, and a new backup could start on top of it. Cancel now really stops it.
- Fixed: The email notification switches in Settings could not be switched on or off.
- Updated: Translations template.

= 2.3.1 =

- Added: Full RTL (right to left) support. Every Pro screen now reads correctly on sites in Hebrew, Arabic and other right to left languages.
- Added: The Storage settings now show which Google account your backups are going to, so you no longer have to disconnect just to check.
- Fixed: A backup sent only to Google Drive still left its files behind on your own server, and nothing ever cleared them out, so your disk slowly filled up. The tidy-up now removes them once you are past the number of copies you chose to keep.
- Fixed: A backup kept only on Google Drive showed no size and no Download button once its copy on your server was gone. It now shows its size, with a Download menu that takes you straight to the file in Google Drive.
- Fixed: On sites using a right-to-left language, several icons, toggles, and indents in the plugin's screens still pointed and lined up as if the page were left-to-right.
- Updated: Translations template.

= 2.3.0 =

- Added: Restore. There is now a Restore tab where you pick a backup, the database, the files, or both, and put your site back the way it was, without phpMyAdmin and without FTP. Backups kept on Google Drive can be restored straight from the same tab; BackupEase downloads them for you a piece at a time, so even a very large backup comes down without running your server out of memory or timing out. Your old database tables are set aside instead of deleted and any replaced file is kept, so a restore that fails partway through returns your site to how it was before you pressed Restore, and if the restore finished but the result is not what you wanted, the Undo button gives you your site back exactly as it was for up to 24 hours. There is also a Test button next to every backup: BackupEase reads the whole database file into a temporary copy to make sure it is complete and readable, then throws the copy away, so you can find out a backup is broken before the day you need it. Nothing on your site changes when you test. Restoring a backup onto a different web address needs BackupEase Pro 2.1 or newer, because every address saved inside the database has to be rewritten.
- Fixed: Emoji, and a handful of other characters that take up more room than usual, could be written into your database backup as a question mark and were then gone for good. Sites set up a few years ago were the ones affected. Backups made from now on keep them. Hebrew, Arabic, Greek, Russian and Chinese text was never affected.
- Fixed: In Recent Backups, the button that removes a backup still kept on your own server disappeared from the list as soon as the list refreshed after a delete, an upload, or a change of page. It only came back when you reloaded the whole page.
- Fixed: The page buttons under Recent Backups were too large. They now match the rest of the plugin.
- Fixed: The folder used while a backup is being built is now protected on Windows servers running IIS as well.
- Fixed: In Recent Backups, the Storage names lost their rounded background whenever the list refreshed on its own, after a backup finished or a delete, an upload, or a change of page. They came back when you reloaded the page.
- Tweak: The Actions column in Recent Backups was getting crowded, with a separate button for every place a backup was stored. The database and files downloads are now under one Download menu, everything you can upload to is under one Upload to menu, and removing a backup from one place is now the small x on that place's name in the Storage column. Restoring and testing a backup have moved out of this list entirely, to the Restore tab, where they belong. The Backup Log tab got the same Download menu, and its delete button is no longer shorter than the buttons beside it.

= 2.2.3 =

- Added: BackupEase now checks your storage connections once a day and emails you as soon as one stops working, instead of you finding out days later when a backup fails.
- Added: A Settings button to change the Folder ID of a storage service you are already connected to.
- Fixed: Your backups could be downloaded by anyone who knew where to look. BackupEase kept them in a fixed, predictable folder and relied on a protection file that Apache servers obey but nginx and IIS servers ignore. On those servers, a visitor who was not logged in could read your database backup and your site files, which include your site's passwords and settings. Backups are now kept in a folder whose name ends in a long random code that cannot be guessed, so they are protected on every type of server. Your existing backups are moved into the new folder automatically and stay in your Backup Log. Thanks to Ananda Dhakal of Patchstack for reporting this.
- Fixed: When a backup fails, the activity log now tells you the full story: which backup it was, how far it got, what it managed to create, and exactly what each storage service said went wrong.
- Fixed: On some hosts, a scheduled backup would say, "Backup started" and then stop at 5% and stay there. These hosts block the tool BackupEase normally uses to run a backup in the background, so nothing was left to carry the backup forward once the browser was out of the picture. Scheduled backups on these hosts now carry themselves forward step by step and finish on their own.
- Fixed: A backup that got stuck and was given up on after 10 minutes now explains what happened instead of just saying it stopped unexpectedly.
- Fixed: You now get a failure email when a backup is built, but none of your storage services will accept it.
- Fixed: A backup that could not start because a storage connection had expired now appears in the Backup Log, instead of only in the log file.
- Fixed: Google Drive kept disconnecting every 7 days. This happens when your Google app is left in "Testing" mode, which Google cuts off after a week. The setup guide now tells you to publish your app, which takes one click and does not need a review from Google, and the connection then stays active.
- Fixed: When Google disconnected, BackupEase told you that your authorization code had expired and to connect again, which only bought you another week. It now explains what actually happened and how to stop it from happening again.
- Fixed: Some error messages appeared as "An unknown error occurred" instead of saying what actually went wrong. Every message BackupEase sends to the screen now comes through in full.
- Fixed: Clicking Download twice in a row on the same backup could log a harmless PHP warning on some hosts. This did not affect the download itself.
- Fixed: A backup sent to FTP, SFTP, OneDrive, Dropbox, or S3-compatible storage said nothing about the upload while it was happening, and a files-only backup left no record of it at all in either the progress log or the activity log. Every storage service now reports when its upload starts and when it finishes, the same way Google Drive always has.
- Fixed: On hosts that run backups in PHP mode, a backup sent to FTP, SFTP, OneDrive, Dropbox, or S3-compatible storage could send your files successfully and then sit at the final step until it was given up on ten minutes later. It now finishes as soon as the upload is done.
- Improved: A failed backup is now correctly shown as Full, Database, or Files in the Backup Log.
- Improved: A scheduled backup no longer gives up completely when one storage service is unavailable. It now saves to the ones that are working and tells you which it had to skip. Before, an expired Google Drive connection also cost you the copy kept on your own server.
- Improved: Settings → Storage now has a more consistent look across all storage services.
- Improved: Settings → Storage now shows every storage service BackupEase can use, including the ones in BackupEase Pro (FTP, SFTP, OneDrive, Dropbox, and S3-compatible). Without Pro, they are greyed out and marked "Pro", so you can see what is available at a glance.
- Improved: A manual backup now checks your storage services before it starts, so you find out about a broken connection at the click instead of half an hour later when the finished backup has nowhere to go. If one service is unavailable, the backup still runs and saves to the rest.
- Improved: Google Drive uploads are now resumable whatever the size of the backup. A small file used to be sent in one go, so a dropped connection meant starting it again from the beginning.
- Improved: BackupEase now renews its Google Drive access before it lapses rather than after, which saves a wasted round trip at the start of every backup.
- Improved: Old failed backup entries are now cleared out of the Backup Log during the regular tidy-up. The 20 most recent are kept, and anything older than 90 days is removed, so the log stays readable.
- Improved: Storage services are now named properly in the logs. FTP, SFTP, and S3 Compatible used to appear as "Ftp", "Sftp" and "S3compatible".
- Updated: Translations template.

= 2.2.2 =

- Fixed: On Windows setups (Local, WAMP, XAMPP, IIS), every completed backup was deleted moments after it finished, with no error shown - the tidy-up that runs after each backup mistook the brand-new files for leftovers. Backups now stay put and show their correct size; backups already lost to this cannot be recovered.
- Fixed: On servers where WP-CLI isn't available, "%" characters were not always preserved in the database backup file. This could affect permalinks that use non-Latin characters (Hebrew, Arabic, Cyrillic, and similar) and page-builder content stored as serialized data, such as Elementor layouts. Backups now store these values exactly as they appear in your database - if you have backups from before this update, we recommend taking a fresh one.
- Fixed: On some hosts, a backup could get stuck at the very beginning and never move past "Starting WP-CLI background process". These hosts keep your site's security keys in a separate file next to wp-config.php, and the background process was started from the wrong folder, so it couldn't find that file and stopped before it even began. It now starts from your site's main folder, so the file is always found.
- Fixed: On Hostinger, starting a backup could fail right away with just "An unknown error occurred", and nothing useful in the log. These hosts fully remove a server function BackupEase normally uses to launch WP-CLI backups, and the plugin wasn't checking for that before trying to use it, causing a crash instead of a graceful switch to its PHP-based backup method. BackupEase now checks for this correctly, so the backup runs in PHP mode instead of failing.
- Fixed: Clicking "Cancel" on a running backup would report success and say its temporary files were deleted, but the backup kept running in the background and made further progress anyway. Cancel now reliably stops the backup and cleans up its files.
- Fixed: In rare cases a backup that produced no files at all could be recorded in your history as if it had succeeded.
- Fixed: Clicking "Run Now" on a schedule could look like nothing happened. The progress bar it uses lived on the Dashboard tab, so it stayed out of sight, and when the backup couldn't start, no reason was shown. You are now taken to the progress bar, and if the backup can't start, you get a message telling you why.
- Improved: Backups now check their storage destinations before they start - Google Drive, and with BackupEase Pro also FTP, SFTP, OneDrive, Dropbox and S3-compatible storage. If a connection has expired or was never finished, you're told straight away instead of waiting for the whole backup to be built and only then failing at the upload step. This applies to both "Run Now" and backups that run automatically on their schedule.
- Improved: Background backups no longer load your theme. They don't need it, and it's one less thing that can interrupt a backup.

= 2.2.1 =

- Fixed: Some scheduled backups completed successfully but didn't show up in Recent Backups. Backups are now reliably recorded every time, and a clear error is logged in the rare case a backup record still can't be saved.
- Fixed: A "file not within allowed path" warning could appear on the Recent Backups and Backup Log screens after moving or cloning a site (for example, promoting a staging site to production).
- Fixed: Fatal error on PHP 7.4 ("must be an instance of BackupEase\mixed") caused by a PHP 8.0-only `mixed` type declaration on `Plugin::get_settings()` and `Plugin::wp_recursive_sanitize()`. The plugin now loads correctly on PHP 7.4 as documented.
- Fixed: Backups could fail to start if the path to WP-CLI contained a space.
- Fixed: Some UI issues.
- Fixed: A scheduled backup started via `wp backupease run --schedule=<id>` would run even if the schedule was disabled/paused in the UI; WP-CLI now checks the schedule's enabled state just like WP-Cron does.
- Fixed: The cleanup summary counted a backup once for every destination it was stored to, so "Deleted X old backup(s), kept Y backup(s)" reported a backup saved to three places three times. Each backup is now counted once.
- Improved: WP-CLI is now detected on more hosts, including many shared hosting setups.
- Improved: Clearer message when WP-CLI is installed, but your host blocks it.
- Improved: In Settings → Retention, each storage provider's retention options (Google Drive, Local Server) now only show up when that provider is selected as a storage destination.
- Improved: Consolidated design guide to PrecisionWP.css
- Security: The WP-CLI Path setting is now checked before it is saved.
- Added: New filter for developers to set a custom WP-CLI location.
- Added: New filters for developers to add their own storage providers to the retention cleanup run and supply each one's keep-count/keep-days policy.
- Added: New settings field for email notifications theme (light or dark).
- Updated: Translations template.

= 2.2.0 =

- Fixed: Issue with download ZIP file in some cases.
- Fixed: Backup Summary destinations text.
- Fixed: UI fixes.
- Fixed: A folder could be left out of a backup by mistake when its name simply started with the name of an excluded folder (for example, "cacheplus" being treated like the excluded "cache"). Exclusions now match the intended folder only.
- Fixed: Manual backups now always skip the cache, staging, and backup-storage folders automatically - just like scheduled backups do - so an in-progress backup can never accidentally be packed into itself.
- Fixed: Exclusion paths typed with a leading or trailing slash (e.g. "/wp-content/cache/") are now saved in a consistent form so they reliably exclude the right folder.
- Fixed: Live backup log shows more accurate information.
- Added: Google Drive connection wizard.
- Improved: Added domain name to the backup files.
- Improved: Faster admin pages. The automatic check for leftover folders from other backup/migration plugins now runs at most once per hour instead of on every admin page load.
- Improved: Faster backups on sites with large excluded folders. Excluded folders are now skipped entirely instead of being scanned file by file.
- Updated: Translations template.

= 2.1.0 =

- Added: Every scheduled backup now shows a ready-to-paste cron line. If you have SSH access to your server, you can run any backup schedule straight from your server's crontab - no PHP timeouts to worry about.
- Added: A new WP-CLI flag, `wp backupease run --schedule=<id>`, runs any saved schedule from the command line.
- Improved: Smarter auto-detection of leftover folders from other backup and migration plugins (UpdraftPlus, Duplicator, BlogVault, WP Time Capsule, WPvivid, All-in-One WP Migration). They show up pre-excluded in your exclusion list, so they don't bloat your backups - uncheck any of them if you want a fully comprehensive backup.
- Improved: Friendlier wording when WP-CLI isn't installed. Backups still run reliably in pure PHP - that's a normal, supported setup, not a fallback.
- Improved: The "How to enable WP-CLI" guide is tucked into an "Advanced" section, so it stays out of the way until you need it.
- Updated: Translations template.

= 2.0.0 =

- Redesign release: Brand-new dark-theme admin UI with the "moss" accent palette across the Dashboard, Manual Backup, Scheduled Backups, Backup Log, License, and Settings tabs.
- Fixed: A backup that failed to upload to every configured storage destination was incorrectly reported as "complete". Such a backup is now correctly marked as failed, so failure notifications fire, and the local copy is kept for a retry.
- Fixed: A corrupted or zero backup-retention value (by count or by age) could cause a cleanup to delete every backup for that storage provider. Retention now falls back to safe defaults instead of removing everything.
- Fixed: Resuming an interrupted Google Drive upload could miscalculate the resume position when Google did not return a progress header, stalling the upload. The resume offset is now tracked reliably.
- Fixed: Database dump chunks are now verified to be fully written to disk. A partial writing (for example, when the server runs out of disk space) is treated as an error instead of silently producing a truncated .sql file.
- Improved: Backup progress is now read using a blocking lock and re-read once on a partial read, so the live progress display no longer briefly resets while a backup is updating its status.
- Fixed: Exclusions not showing on Scheduled Backups.
- Fixed: Google Drive integration using saved settings value instead of current input.
- Added: Dedicated Backup Log screen separated from the dashboard, with its own paginated table view.
- Added: New License tab introducing the BackupEase Pro upgrade path.
- Improved: More accurate server-capability detection: `ServerCapabilities` now explicitly checks PHP `exec()` availability and reports whether WP-CLI `wp db export` can run, falling back to PHP chunked mode automatically when it cannot.
- Improved: More reliable WP-CLI detection using a recheck transient so capability changes on the host are picked up without manual reactivation.
- Improved: Hardened settings persistence.
- Improved: Better Pro plugin support.
- Updated: Translations template.

= 1.0.0 =

- Initial release of BackupEase

== Upgrade Notice ==

= 2.6.0 =
Monthly schedules can now run on a set date. Schedules you made before keep running every 30 days until you edit them and pick a day of the month.

= 2.3.0 =
Adds Restore. Put your site back from any backup, database, files, or both, without phpMyAdmin or FTP. Includes a 24-hour Undo and a Test button that checks a backup is readable before you need it.
