<?php
namespace BackupEase\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.RestrictedFunctions -- The emergency restore page runs when WordPress cannot load, so only plain PHP is available.

defined( 'ABSPATH' ) || exit;

/**
 * EmergencySite Class
 *
 * Everything the emergency restore page knows about the site, worked out without
 * WordPress: where WordPress lives, what wp-config.php says, the database
 * connection, the BackupEase working folder and the restore points index.
 *
 * Nothing here comes from the request. Every path is found on disk from where this
 * file is, so a request cannot point the page at another folder.
 */
final class EmergencySite {

	/**
	 * The constants read from wp-config.php.
	 */
	private const CONFIG_NAMES = [
		'DB_NAME',
		'DB_USER',
		'DB_PASSWORD',
		'DB_HOST',
		'DB_CHARSET',
		'DB_COLLATE',
		'MYSQL_CLIENT_FLAGS',
		'UPLOADS',
		'WP_CONTENT_DIR',
		'WP_LANG_DIR',
		'WPMU_PLUGIN_DIR',
		'MULTISITE',
	];

	/**
	 * The constants the page cannot work without.
	 */
	private const REQUIRED_NAMES = [ 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ];

	/**
	 * Languages written right to left, by language code.
	 */
	private const RTL_LANGUAGES = [ 'ar', 'arq', 'ary', 'azb', 'ckb', 'dv', 'fa', 'haz', 'he', 'ps', 'sd', 'ug', 'ur' ];

	/**
	 * The WordPress folder (the real ABSPATH), with trailing slash.
	 *
	 * @var string
	 */
	public string $wp_root = '';

	/**
	 * The folder the paths inside a files archive start from, with trailing slash.
	 *
	 * @var string
	 */
	public string $site_root = '';

	/**
	 * This plugin's folder, with trailing slash.
	 *
	 * @var string
	 */
	public string $plugin_dir = '';

	/**
	 * The wp-content directory, with trailing slash.
	 *
	 * @var string
	 */
	public string $content_dir = '';

	/**
	 * The uploads folder holding the working folder, without trailing slash.
	 *
	 * @var string
	 */
	public string $uploads_dir = '';

	/**
	 * The staging folder, without trailing slash.
	 *
	 * @var string
	 */
	public string $staging_dir = '';

	/**
	 * The working folder's secret, which names it.
	 *
	 * @var string
	 */
	public string $secret = '';

	/**
	 * Values read from wp-config.php, plus table_prefix.
	 *
	 * @var array
	 */
	public array $config = [];

	/**
	 * The database, when it could be reached.
	 *
	 * @var StandaloneDatabase|null
	 */
	public ?StandaloneDatabase $db = null;

	/**
	 * Why the database could not be reached, or ''.
	 *
	 * @var string
	 */
	public string $db_error = '';

	/**
	 * The restore points index, or null when there is none.
	 *
	 * @var array|null
	 */
	public ?array $index = null;

	/**
	 * Locale the page is shown in.
	 *
	 * @var string
	 */
	public string $locale = 'en_US';

	/**
	 * Find the site this copy of the plugin belongs to.
	 *
	 * @param string $plugin_dir This plugin's folder.
	 *
	 * @return self|null The site, or null when any part of it cannot be found for certain.
	 */
	public static function discover( string $plugin_dir ): ?self {
		$site             = new self();
		$site->plugin_dir = self::slash( $plugin_dir );

		$found = self::find_wordpress( $site->plugin_dir );

		if ( null === $found ) {
			return null;
		}

		$site->wp_root = $found['wp_root'];

		$config = self::read_config( $found['config'], $site->wp_root );

		if ( null === $config || ! empty( $config['MULTISITE'] ) ) {
			return null;
		}

		$site->config      = $config;
		$site->content_dir = isset( $config['WP_CONTENT_DIR'] ) && '' !== (string) $config['WP_CONTENT_DIR']
			? self::slash( (string) $config['WP_CONTENT_DIR'] )
			: $site->wp_root . 'wp-content/';

		$site->connect();

		if ( ! $site->find_staging_dir() ) {
			return null;
		}

		$site->index = RestorePointIndex::read( $site->staging_dir . '/' . RestorePointIndex::FILE_NAME );

		$wp_root_suffix  = trim( str_replace( '\\', '/', (string) ( $site->index['site']['wp_root'] ?? '' ) ), '/' );
		$site->site_root = $site->wp_root;

		if ( '' !== $wp_root_suffix && false === strpos( $wp_root_suffix, '..' ) ) {
			$tail = '/' . $wp_root_suffix . '/';

			if ( substr( $site->wp_root, -strlen( $tail ) ) === $tail ) {
				$site->site_root = substr( $site->wp_root, 0, -strlen( $tail ) + 1 );
			}
		}

		$locale = (string) ( $site->index['site']['locale'] ?? '' );

		if ( 1 === preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/', $locale ) ) {
			$site->locale = $locale;
		}

		return $site;
	}

	/**
	 * Load the translations for the site's language.
	 *
	 * Looks where WordPress does: the language packs folder first, then the copy the
	 * plugin ships. The PHP translation files WordPress 6.5 introduced are read when
	 * present, otherwise the .mo file.
	 *
	 * @return void
	 */
	public function load_translations(): void {
		if ( 'en_US' === $this->locale ) {
			return;
		}

		$lang_dir = isset( $this->config['WP_LANG_DIR'] ) && '' !== (string) $this->config['WP_LANG_DIR']
			? self::slash( (string) $this->config['WP_LANG_DIR'] )
			: $this->content_dir . 'languages/';

		$base_names = [
			$lang_dir . 'plugins/backupease-' . $this->locale,
			$this->plugin_dir . 'languages/backupease-' . $this->locale,
		];

		foreach ( $base_names as $base_name ) {
			$messages = self::read_php_translations( $base_name . '.l10n.php' );

			if ( empty( $messages ) ) {
				$messages = self::read_mo( $base_name . '.mo' );
			}

			if ( ! empty( $messages ) ) {
				emergency_translations( $messages );

				return;
			}
		}
	}

	/**
	 * Whether the page's language is written right to left.
	 *
	 * @return bool
	 */
	public function is_rtl(): bool {
		return in_array( strtok( $this->locale, '_' ), self::RTL_LANGUAGES, true );
	}

	/**
	 * Read one option straight from the database.
	 *
	 * @param string $name Option name.
	 *
	 * @return string|null Raw value, or null when it is missing or the table cannot be read.
	 */
	public function get_option( string $name ): ?string {
		if ( null === $this->db ) {
			return null;
		}

		return $this->db->get_var( $this->db->prepare( 'SELECT option_value FROM `' . $this->db->escape( $this->db->options ) . '` WHERE option_name = %s LIMIT 1', $name ) );
	}

	/**
	 * Where WordPress lives, and which wp-config.php it loads.
	 *
	 * Walks up from the plugin folder to the first folder holding wp-settings.php and
	 * wp-load.php. wp-config.php is read from there, or from the folder above when it
	 * is not there and the folder above is not another WordPress, which is the same
	 * rule wp-load.php follows. A layout keeping WordPress in its own subfolder beside
	 * wp-config.php (Bedrock and similar) is found from the wp-config.php side.
	 *
	 * @param string $plugin_dir This plugin's folder.
	 *
	 * @return array|null wp_root and config, or null.
	 */
	private static function find_wordpress( string $plugin_dir ): ?array {
		$directory = rtrim( $plugin_dir, '/' );

		for ( $depth = 0; $depth < 12; $depth++ ) {
			$parent = dirname( $directory );

			if ( $parent === $directory ) {
				break;
			}

			$directory = $parent;

			if ( is_file( $directory . '/wp-settings.php' ) && is_file( $directory . '/wp-load.php' ) ) {
				if ( is_file( $directory . '/wp-config.php' ) ) {
					return [
						'wp_root' => self::slash( $directory ),
						'config'  => $directory . '/wp-config.php',
					];
				}

				$above = dirname( $directory );

				if ( is_file( $above . '/wp-config.php' ) && ! is_file( $above . '/wp-settings.php' ) ) {
					return [
						'wp_root' => self::slash( $directory ),
						'config'  => $above . '/wp-config.php',
					];
				}

				return null;
			}

			if ( is_file( $directory . '/wp-config.php' ) ) {
				$cores = glob( $directory . '/*/wp-settings.php' );

				if ( is_array( $cores ) && 1 === count( $cores ) && is_file( dirname( $cores[0] ) . '/wp-load.php' ) ) {
					return [
						'wp_root' => self::slash( dirname( $cores[0] ) ),
						'config'  => $directory . '/wp-config.php',
					];
				}
			}
		}

		return null;
	}

	/**
	 * The values wp-config.php sets.
	 *
	 * A config made of plain define() calls with literal values is read without
	 * running it. Anything else (values from the environment, __DIR__, a value set
	 * twice under different conditions) is run, with ABSPATH pointing at a folder
	 * whose wp-settings.php only returns, so the config's last line loads nothing.
	 * Reading first is the safer order: running a config can fail in ways that
	 * cannot be caught, and guessing between two values could connect the restore
	 * to the wrong database.
	 *
	 * @param string $file    Absolute path to wp-config.php.
	 * @param string $wp_root The WordPress folder.
	 *
	 * @return array|null Values by constant name, plus table_prefix, or null.
	 */
	private static function read_config( string $file, string $wp_root ): ?array {
		$parsed = self::parse_config( $file );
		$config = null !== $parsed ? $parsed : self::run_config( $file );

		if ( null === $config ) {
			return null;
		}

		foreach ( self::REQUIRED_NAMES as $name ) {
			if ( ! isset( $config[ $name ] ) || ! is_scalar( $config[ $name ] ) ) {
				return null;
			}
		}

		if ( ! isset( $config['table_prefix'] ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/', (string) $config['table_prefix'] ) ) {
			return null;
		}

		$stub = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';

		foreach ( [ 'WP_CONTENT_DIR', 'WP_LANG_DIR', 'WPMU_PLUGIN_DIR' ] as $name ) {
			if ( isset( $config[ $name ] ) ) {
				$path = str_replace( '\\', '/', (string) $config[ $name ] );

				if ( 0 === strpos( $path, $stub ) ) {
					$path = $wp_root . substr( $path, strlen( $stub ) );
				}

				$config[ $name ] = $path;
			}
		}

		return $config;
	}

	/**
	 * Read a config made only of literal values, without running it.
	 *
	 * @param string $file Absolute path to wp-config.php.
	 *
	 * @return array|null Values, or null when the config is not that simple.
	 */
	private static function parse_config( string $file ): ?array {
		$source = file_get_contents( $file );

		if ( false === $source || ! function_exists( 'token_get_all' ) ) {
			return null;
		}

		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static function ( $token ) {
					return ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true );
				}
			)
		);

		$values = [];
		$seen   = [];
		$count  = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( is_array( $token ) && T_VARIABLE === $token[0] && '$table_prefix' === $token[1] ) {
				$seen['table_prefix'] = ( $seen['table_prefix'] ?? 0 ) + 1;

				if ( '=' !== ( $tokens[ $i + 1 ] ?? null ) || ';' !== ( $tokens[ $i + 3 ] ?? null ) ) {
					return null;
				}

				$value = self::literal( $tokens[ $i + 2 ] ?? null );

				if ( null === $value ) {
					return null;
				}

				$values['table_prefix'] = $value;
				continue;
			}

			if ( ! is_array( $token ) || T_STRING !== $token[0] || 'define' !== strtolower( $token[1] ) || '(' !== ( $tokens[ $i + 1 ] ?? null ) ) {
				continue;
			}

			$name = self::literal( $tokens[ $i + 2 ] ?? null );

			if ( ! is_string( $name ) || ! in_array( $name, self::CONFIG_NAMES, true ) ) {
				continue;
			}

			$seen[ $name ] = ( $seen[ $name ] ?? 0 ) + 1;

			if ( ',' !== ( $tokens[ $i + 3 ] ?? null ) || ')' !== ( $tokens[ $i + 5 ] ?? null ) ) {
				return null;
			}

			$value = self::literal( $tokens[ $i + 4 ] ?? null );

			if ( null === $value ) {
				return null;
			}

			$values[ $name ] = $value;
		}

		foreach ( $seen as $times ) {
			if ( $times > 1 ) {
				return null;
			}
		}

		foreach ( array_merge( self::REQUIRED_NAMES, [ 'table_prefix' ] ) as $name ) {
			if ( ! isset( $values[ $name ] ) ) {
				return null;
			}
		}

		return $values;
	}

	/**
	 * The value of a literal token.
	 *
	 * @param mixed $token Token from token_get_all().
	 *
	 * @return string|int|bool|null The value, or null for anything that is not a literal.
	 */
	private static function literal( $token ) {
		if ( ! is_array( $token ) ) {
			return null;
		}

		if ( T_LNUMBER === $token[0] ) {
			return (int) $token[1];
		}

		if ( T_STRING === $token[0] && in_array( strtolower( $token[1] ), [ 'true', 'false' ], true ) ) {
			return 'true' === strtolower( $token[1] );
		}

		if ( T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
			return null;
		}

		$quote = $token[1][0];
		$body  = substr( $token[1], 1, -1 );

		if ( "'" === $quote ) {
			return str_replace( [ '\\\\', "\\'" ], [ '\\', "'" ], $body );
		}

		if ( false !== strpos( $body, '$' ) ) {
			return null;
		}

		return stripcslashes( $body );
	}

	/**
	 * Run wp-config.php to read the values it computes.
	 *
	 * @param string $file Absolute path to wp-config.php.
	 *
	 * @return array|null Values, or null when the config could not be run.
	 */
	private static function run_config( string $file ): ?array {
		$load = static function ( string $backupease_config_file ) {
			include $backupease_config_file;

			return isset( $table_prefix ) ? $table_prefix : null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Set by the included config, read here.
		};

		ob_start();

		try {
			$table_prefix = $load( $file );
		} catch ( \Throwable $e ) {
			$table_prefix = null;
		}

		ob_end_clean();

		ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors, Squiz.PHP.DiscouragedFunctions.Discouraged -- Keeps errors off the page after the config ran.

		if ( ! is_string( $table_prefix ) ) {
			return null;
		}

		$values = [ 'table_prefix' => $table_prefix ];

		foreach ( self::CONFIG_NAMES as $name ) {
			if ( defined( $name ) ) {
				$values[ $name ] = constant( $name );
			}
		}

		return $values;
	}

	/**
	 * Open the database connection.
	 *
	 * @return void
	 */
	private function connect(): void {
		$dbh = StandaloneDatabase::connect(
			(string) $this->config['DB_HOST'],
			(string) $this->config['DB_USER'],
			(string) $this->config['DB_PASSWORD'],
			(string) $this->config['DB_NAME'],
			(int) ( $this->config['MYSQL_CLIENT_FLAGS'] ?? 0 )
		);

		if ( ! $dbh instanceof \mysqli ) {
			$this->db_error = (string) $dbh;

			return;
		}

		$this->db = new StandaloneDatabase(
			$dbh,
			(string) $this->config['table_prefix'],
			(string) ( $this->config['DB_CHARSET'] ?? '' ),
			(string) ( $this->config['DB_COLLATE'] ?? '' )
		);

		SqlImporter::use_database( $this->db );
	}

	/**
	 * Find the BackupEase working folder that holds the access record.
	 *
	 * Looks in every place WordPress could have put uploads. When the database names
	 * the working folder's secret, only that folder counts; otherwise exactly one
	 * folder holding an access record must exist, and two or more mean stop rather
	 * than guess.
	 *
	 * @return bool True when found.
	 */
	private function find_staging_dir(): bool {
		$candidates = [];

		if ( isset( $this->config['UPLOADS'] ) && '' !== (string) $this->config['UPLOADS'] ) {
			$candidates[] = $this->wp_root . ltrim( str_replace( '\\', '/', (string) $this->config['UPLOADS'] ), '/' );
		}

		$upload_path = trim( (string) $this->get_option( 'upload_path' ) );

		if ( '' !== $upload_path && 'wp-content/uploads' !== $upload_path ) {
			$upload_path  = str_replace( '\\', '/', $upload_path );
			$candidates[] = ( '/' === $upload_path[0] || 1 === preg_match( '#^[A-Za-z]:/#', $upload_path ) ) ? $upload_path : $this->wp_root . $upload_path;
		}

		$candidates[] = $this->content_dir . 'uploads';
		$candidates[] = dirname( $this->plugin_dir, 3 ) . '/uploads';

		$secret = (string) $this->get_option( 'backupease_dir_secret' );
		$secret = 1 === preg_match( '/^[A-Za-z0-9]{32}$/', $secret ) ? $secret : '';
		$found  = [];

		foreach ( $candidates as $candidate ) {
			$real = realpath( $candidate );

			if ( false === $real || ! is_dir( $real ) ) {
				continue;
			}

			$real    = rtrim( str_replace( '\\', '/', $real ), '/' );
			$folders = glob( $real . '/backupease-*', GLOB_ONLYDIR );

			foreach ( is_array( $folders ) ? $folders : [] as $folder ) {
				$folder = str_replace( '\\', '/', $folder );

				if ( 1 !== preg_match( '/\/backupease-([A-Za-z0-9]{32})$/', $folder, $match ) ) {
					continue;
				}

				if ( '' !== $secret && $match[1] !== $secret ) {
					continue;
				}

				if ( ! is_file( $folder . '/staging/' . EmergencyAccess::FILE_NAME ) ) {
					continue;
				}

				$found[ $folder ] = [ $real, $match[1] ];
			}
		}

		if ( 1 !== count( $found ) ) {
			return false;
		}

		$folder            = (string) key( $found );
		$this->uploads_dir = $found[ $folder ][0];
		$this->secret      = $found[ $folder ][1];
		$this->staging_dir = $folder . '/staging';

		return true;
	}

	/**
	 * Messages from a WordPress PHP translation file.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return array msgid => translation.
	 */
	private static function read_php_translations( string $file ): array {
		if ( ! is_file( $file ) ) {
			return [];
		}

		try {
			$data = include $file;
		} catch ( \Throwable $e ) {
			return [];
		}

		if ( ! is_array( $data ) || ! isset( $data['messages'] ) || ! is_array( $data['messages'] ) ) {
			return [];
		}

		$messages = [];

		foreach ( $data['messages'] as $original => $translation ) {
			$messages[ (string) $original ] = explode( "\0", (string) $translation )[0];
		}

		return $messages;
	}

	/**
	 * Messages from a .mo file.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return array msgid => translation.
	 */
	private static function read_mo( string $file ): array {
		$data = is_file( $file ) ? file_get_contents( $file ) : false;

		if ( false === $data || strlen( $data ) < 28 ) {
			return [];
		}

		$magic = unpack( 'V', substr( $data, 0, 4 ) )[1];

		if ( 0x950412de === $magic ) {
			$format = 'V';
		} elseif ( 0xde120495 === $magic ) {
			$format = 'N';
		} else {
			return [];
		}

		$header = unpack( $format . '5', substr( $data, 8, 20 ) );
		$total  = (int) $header[1];
		$source = (int) $header[2];
		$target = (int) $header[3];

		$messages = [];

		for ( $i = 0; $i < $total; $i++ ) {
			$original    = unpack( $format . '2', substr( $data, $source + ( $i * 8 ), 8 ) );
			$translation = unpack( $format . '2', substr( $data, $target + ( $i * 8 ), 8 ) );

			if ( ! $original || ! $translation ) {
				return [];
			}

			$key = (string) substr( $data, (int) $original[2], (int) $original[1] );

			if ( '' === $key || false !== strpos( $key, "\4" ) ) {
				continue;
			}

			$value = (string) substr( $data, (int) $translation[2], (int) $translation[1] );

			$messages[ explode( "\0", $key )[0] ] = explode( "\0", $value )[0];
		}

		return $messages;
	}

	/**
	 * A path with forward slashes and one trailing slash.
	 *
	 * @param string $path Path.
	 *
	 * @return string
	 */
	private static function slash( string $path ): string {
		return rtrim( str_replace( '\\', '/', $path ), '/' ) . '/';
	}
}
