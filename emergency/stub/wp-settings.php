<?php
/**
 * Stands in for WordPress's wp-settings.php while the emergency restore page reads
 * wp-config.php. The config's last line loads this file, which does nothing, so
 * reading the config never loads WordPress.
 *
 * @package BackupEase
 */

return;
