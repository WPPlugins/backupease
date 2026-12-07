<?php
namespace BackupEase\Restore;

// phpcs:disable WordPress.DB.RestrictedFunctions -- This class exists for the emergency restore page, which runs when WordPress cannot load, so there is no wpdb to call instead.

defined( 'ABSPATH' ) || exit;

/**
 * StandaloneDatabase Class
 *
 * A mysqli connection with the small part of the wpdb interface that SqlImporter uses,
 * for the emergency restore page, which runs when WordPress itself cannot.
 *
 * It copies wpdb where wpdb's behaviour matters to an import: the same host string
 * forms (host, host:port, host:/socket, [ipv6]:port), the same utf8 to utf8mb4
 * upgrade, the same set_charset() order, and false rather than an exception when a
 * statement fails. Anything SqlImporter does not call is deliberately left out.
 */
final class StandaloneDatabase {

	/**
	 * Table prefix of the site being restored, from wp-config.php.
	 *
	 * @var string
	 */
	public string $prefix;

	/**
	 * Character set of the connection.
	 *
	 * @var string
	 */
	public string $charset;

	/**
	 * Collation of the connection, or '' for the server default.
	 *
	 * @var string
	 */
	public string $collate;

	/**
	 * Name of the options table.
	 *
	 * @var string
	 */
	public string $options;

	/**
	 * Name of the usermeta table.
	 *
	 * @var string
	 */
	public string $usermeta;

	/**
	 * Name of the users table.
	 *
	 * @var string
	 */
	public string $users;

	/**
	 * The connection.
	 *
	 * @var \mysqli
	 */
	public \mysqli $dbh;

	/**
	 * Error from the last statement that failed, or ''.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * The connection esc_sql() escapes against when WordPress is not running.
	 *
	 * @var StandaloneDatabase|null
	 */
	private static ?StandaloneDatabase $current = null;

	/**
	 * Constructor.
	 *
	 * @param \mysqli $dbh     Open connection with the database already selected.
	 * @param string  $prefix  Table prefix.
	 * @param string  $charset Character set from DB_CHARSET.
	 * @param string  $collate Collation from DB_COLLATE.
	 */
	public function __construct( \mysqli $dbh, string $prefix, string $charset = 'utf8mb4', string $collate = '' ) {
		$this->dbh      = $dbh;
		$this->prefix   = $prefix;
		$this->options  = $prefix . 'options';
		$this->usermeta = $prefix . 'usermeta';
		$this->users    = $prefix . 'users';

		if ( 'utf8' === $charset ) {
			$charset = 'utf8mb4';

			if ( 'utf8_unicode_ci' === $collate ) {
				$collate = 'utf8mb4_unicode_ci';
			} else {
				$collate = str_replace( 'utf8_', 'utf8mb4_', $collate );
			}
		}

		$this->charset = '' !== $charset ? $charset : 'utf8mb4';
		$this->collate = $collate;

		$this->set_charset( $this->dbh );

		self::$current = $this;
	}

	/**
	 * Open a connection from the values wp-config.php defines.
	 *
	 * @param string $host         DB_HOST, in any form wpdb accepts.
	 * @param string $user         DB_USER.
	 * @param string $password     DB_PASSWORD.
	 * @param string $name         DB_NAME.
	 * @param int    $client_flags MYSQL_CLIENT_FLAGS.
	 *
	 * @return \mysqli|string Connection, or the reason it could not be made.
	 */
	public static function connect( string $host, string $user, string $password, string $name, int $client_flags = 0 ) {
		if ( ! function_exists( 'mysqli_init' ) ) {
			return 'The mysqli extension is not available.';
		}

		mysqli_report( MYSQLI_REPORT_OFF );

		$parsed = self::parse_host( $host );

		if ( null === $parsed ) {
			return 'DB_HOST could not be read.';
		}

		$dbh = mysqli_init();

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A refused connection raises a warning carrying the host name; the reason is returned instead.
		$connected = @mysqli_real_connect( $dbh, $parsed['host'], $user, $password, null, $parsed['port'], $parsed['socket'], $client_flags );

		if ( ! $connected ) {
			return trim( (string) mysqli_connect_error() );
		}

		if ( ! mysqli_select_db( $dbh, $name ) ) {
			$error = trim( (string) mysqli_error( $dbh ) );
			mysqli_close( $dbh );

			return $error;
		}

		return $dbh;
	}

	/**
	 * Split DB_HOST into host, port and socket, the way wpdb::parse_db_host() does.
	 *
	 * @param string $host DB_HOST.
	 *
	 * @return array|null [ 'host' => string, 'port' => int|null, 'socket' => string|null ]
	 */
	public static function parse_host( string $host ): ?array {
		$socket = null;
		$is_v6  = false;

		$socket_at = strpos( $host, ':/' );

		if ( false !== $socket_at ) {
			$socket = substr( $host, $socket_at + 1 );
			$host   = substr( $host, 0, $socket_at );
		}

		if ( substr_count( $host, ':' ) > 1 ) {
			$pattern = '#^(?:\[)?(?P<host>[0-9a-fA-F:]+)(?:\]:(?P<port>[\d]+))?#';
			$is_v6   = true;
		} else {
			$pattern = '#^(?P<host>[^:/]*)(?::(?P<port>[\d]+))?#';
		}

		if ( 1 !== preg_match( $pattern, $host, $matches ) ) {
			return null;
		}

		$name = ! empty( $matches['host'] ) ? $matches['host'] : '';

		if ( $is_v6 && '' !== $name ) {
			$name = '[' . $name . ']';
		}

		return [
			'host'   => $name,
			'port'   => ! empty( $matches['port'] ) ? abs( (int) $matches['port'] ) : null,
			'socket' => $socket,
		];
	}

	/**
	 * The connection esc_sql() should escape against.
	 *
	 * @return StandaloneDatabase|null
	 */
	public static function current(): ?StandaloneDatabase {
		return self::$current;
	}

	/**
	 * Set the connection character set, in the same order wpdb::set_charset() does.
	 *
	 * mysqli_set_charset() first, because only it moves the client side that
	 * real_escape_string() reads, then SET NAMES to carry the collation.
	 *
	 * @param \mysqli     $dbh     Connection.
	 * @param string|null $charset Character set, or null for the connection's own.
	 * @param string|null $collate Collation, or null for the connection's own.
	 *
	 * @return void
	 */
	public function set_charset( \mysqli $dbh, ?string $charset = null, ?string $collate = null ): void {
		$charset = $charset ?? $this->charset;
		$collate = $collate ?? $this->collate;

		if ( '' === $charset || ! mysqli_set_charset( $dbh, $charset ) ) {
			return;
		}

		$query = $this->prepare( 'SET NAMES %s', $charset );

		if ( '' !== $collate ) {
			$query .= $this->prepare( ' COLLATE %s', $collate );
		}

		mysqli_query( $dbh, $query );
	}

	/**
	 * Escape a value for use inside quotes.
	 *
	 * @param string $value Raw value.
	 *
	 * @return string Escaped value.
	 */
	public function escape( string $value ): string {
		return mysqli_real_escape_string( $this->dbh, $value );
	}

	/**
	 * Escape the LIKE wildcards in a value, as wpdb::esc_like() does.
	 *
	 * @param string $text Raw text.
	 *
	 * @return string Text with %, _ and \ escaped.
	 */
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Fill %s and %d placeholders with quoted, escaped values.
	 *
	 * Only the two placeholders this plugin uses are understood, plus %% for a literal
	 * percent sign. Anything else is a programming error and is refused outright
	 * rather than passed to the database half filled.
	 *
	 * @param string $query   Query with placeholders.
	 * @param mixed  ...$args Values, or one array of values.
	 *
	 * @return string Query ready to run.
	 *
	 * @throws \InvalidArgumentException When the placeholders and values do not match.
	 */
	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}

		$index    = 0;
		$prepared = preg_replace_callback(
			'/%(%|s|d|.)/',
			function ( array $found ) use ( &$index, $args ): string {
				if ( '%' === $found[1] ) {
					return '%';
				}

				if ( 's' !== $found[1] && 'd' !== $found[1] ) {
					throw new \InvalidArgumentException( 'Unsupported placeholder in query.' );
				}

				if ( ! array_key_exists( $index, $args ) ) {
					throw new \InvalidArgumentException( 'Too few values for the placeholders in query.' );
				}

				$value = $args[ $index ];
				++$index;

				if ( 'd' === $found[1] ) {
					return (string) (int) $value;
				}

				return "'" . $this->escape( (string) $value ) . "'";
			},
			$query
		);

		if ( count( $args ) !== $index ) {
			throw new \InvalidArgumentException( 'Too many values for the placeholders in query.' );
		}

		return (string) $prepared;
	}

	/**
	 * Run a statement.
	 *
	 * @param string $query Statement.
	 *
	 * @return int|bool Rows affected or returned, true for statements with neither, false on failure.
	 */
	public function query( string $query ) {
		$this->last_error = '';

		$result = mysqli_query( $this->dbh, $query );

		if ( false === $result ) {
			$this->last_error = trim( (string) mysqli_error( $this->dbh ) );

			return false;
		}

		if ( $result instanceof \mysqli_result ) {
			$rows = mysqli_num_rows( $result );
			mysqli_free_result( $result );

			return (int) $rows;
		}

		return max( 0, (int) mysqli_affected_rows( $this->dbh ) );
	}

	/**
	 * Every row a query returns, as associative arrays.
	 *
	 * @param string $query Statement.
	 *
	 * @return array[] Rows, empty on failure.
	 */
	public function get_results( string $query ): array {
		$this->last_error = '';

		$result = mysqli_query( $this->dbh, $query );

		if ( ! $result instanceof \mysqli_result ) {
			$this->last_error = trim( (string) mysqli_error( $this->dbh ) );

			return [];
		}

		$rows = [];

		$row = mysqli_fetch_assoc( $result );

		while ( null !== $row ) {
			$rows[] = $row;
			$row    = mysqli_fetch_assoc( $result );
		}

		mysqli_free_result( $result );

		return $rows;
	}

	/**
	 * The first column of every row a query returns.
	 *
	 * @param string $query Statement.
	 *
	 * @return string[] Values, empty on failure.
	 */
	public function get_col( string $query ): array {
		$values = [];

		foreach ( $this->get_results( $query ) as $row ) {
			$values[] = reset( $row );
		}

		return $values;
	}

	/**
	 * The first column of the first row a query returns.
	 *
	 * @param string $query Statement.
	 *
	 * @return string|null Value, or null when there is no row.
	 */
	public function get_var( string $query ): ?string {
		$rows = $this->get_results( $query );

		if ( empty( $rows ) ) {
			return null;
		}

		$value = reset( $rows[0] );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Update rows, as wpdb::update() does with every value treated as a string.
	 *
	 * @param string $table Table name.
	 * @param array  $data  Column => new value.
	 * @param array  $where Column => value to match.
	 *
	 * @return int|false Rows changed, or false on failure.
	 */
	public function update( string $table, array $data, array $where ) {
		$set     = [];
		$matches = [];

		foreach ( $data as $column => $value ) {
			$set[] = '`' . $this->escape( (string) $column ) . "` = '" . $this->escape( (string) $value ) . "'";
		}

		foreach ( $where as $column => $value ) {
			$matches[] = '`' . $this->escape( (string) $column ) . "` = '" . $this->escape( (string) $value ) . "'";
		}

		if ( empty( $set ) || empty( $matches ) ) {
			return false;
		}

		$result = $this->query( 'UPDATE `' . $this->escape( $table ) . '` SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $matches ) );

		return false === $result ? false : (int) $result;
	}
}
