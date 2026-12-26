<?php
namespace BackupEase\Restore;

use BackupEase\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * SqlImporter Class
 *
 * Imports a BackupEase database dump into a set of temporary, prefixed tables and
 * swaps them into place in a single RENAME TABLE statement once the whole dump has
 * been read.
 *
 * Nothing this class does touches a live table until swap_tables() runs, which is
 * what makes a restore that dies halfway harmless: the live site is still reading
 * the tables it was reading before the restore started.
 *
 * The import is resumable. Every batch stops on a statement boundary and returns the
 * byte offset it stopped at, so the next request re-opens the file, seeks there and
 * starts the tokenizer from a clean state.
 */
final class SqlImporter {

	/**
	 * Prefix prepended to every table name while the dump is being imported.
	 */
	public const TEMP_PREFIX = 'bkrs_';

	/**
	 * Prefix the replaced live tables are renamed to during the swap.
	 */
	public const OLD_PREFIX = 'bkold_';

	/**
	 * Prefix used to park tables that are being thrown away during an undo.
	 */
	public const DISCARD_PREFIX = 'bkx_';

	/**
	 * MySQL's hard limit on an identifier.
	 */
	private const MAX_IDENTIFIER = 64;

	/**
	 * How much of the dump to read when looking for the character set it declares.
	 */
	private const HEADER_BYTES = 8192;

	/**
	 * A foreign key clause inside a CREATE TABLE, together with the comma in front of it.
	 */
	private const FOREIGN_KEY_CLAUSE = '/,\s*(?:CONSTRAINT\s+(?:`[^`]+`|[A-Za-z0-9_$]+)\s+)?FOREIGN\s+KEY\s*\([^)]*\)\s*REFERENCES\s+(?:`[^`]+`\s*\.\s*)?(?:`[^`]+`|[A-Za-z0-9_$]+)\s*\([^)]*\)(?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:RESTRICT|CASCADE|SET\s+NULL|NO\s+ACTION|SET\s+DEFAULT))*/i';

	/**
	 * Foreign key clauses taken out of this batch's CREATE TABLE statements, by source table.
	 *
	 * @var array<string, string[]>
	 */
	private $foreign_keys = [];

	/**
	 * One foreign key clause, in parts: 1/2 name, 3 the key and REFERENCES, 4/5 the parent table, 6 its columns and actions.
	 */
	private const FOREIGN_KEY_PARTS = '/^(?:CONSTRAINT\s+(?:`([^`]+)`|([A-Za-z0-9_$]+))\s+)?(FOREIGN\s+KEY\s*\([^)]*\)\s*REFERENCES\s+)(?:`[^`]+`\s*\.\s*)?(?:`([^`]+)`|([A-Za-z0-9_$]+))(\s*\([^)]*\)(?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:RESTRICT|CASCADE|SET\s+NULL|NO\s+ACTION|SET\s+DEFAULT))*)$/i';

	/**
	 * Absolute path to the .sql dump being imported.
	 *
	 * @var string
	 */
	private string $sql_file;

	/**
	 * Prefix prepended to table names for this run.
	 *
	 * @var string
	 */
	private string $temp_prefix;

	/**
	 * Message the database gave for the last statement that failed.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Database used in place of $wpdb, when WordPress is not running.
	 *
	 * @var StandaloneDatabase|null
	 */
	private static ?StandaloneDatabase $database = null;

	/**
	 * Run every database call through a connection of our own instead of $wpdb.
	 *
	 * Only the emergency restore page uses this. It runs without WordPress, so there is
	 * no $wpdb, and it has to share this class rather than carry a copy of it: two
	 * copies of the import would drift apart the way the two skip lists once did.
	 *
	 * @param StandaloneDatabase|null $database Connection to use, or null to go back to $wpdb.
	 *
	 * @return void
	 */
	public static function use_database( ?StandaloneDatabase $database ): void {
		self::$database = $database;
	}

	/**
	 * The database every call in this class goes through.
	 *
	 * @return \wpdb|StandaloneDatabase
	 */
	private static function db() {
		if ( null !== self::$database ) {
			return self::$database;
		}

		global $wpdb;

		return $wpdb;
	}

	/**
	 * Constructor.
	 *
	 * @param string $sql_file    Absolute path to the dump.
	 * @param string $temp_prefix Prefix to prepend while importing.
	 */
	public function __construct( string $sql_file, string $temp_prefix = self::TEMP_PREFIX ) {
		$this->sql_file    = $sql_file;
		$this->temp_prefix = $temp_prefix;
	}

	/**
	 * Size of the dump in bytes, used to report progress.
	 *
	 * @return int Byte count, 0 when the file is unreadable.
	 */
	public function get_size(): int {
		if ( ! file_exists( $this->sql_file ) ) {
			return 0;
		}

		return (int) filesize( $this->sql_file );
	}

	/**
	 * Import one time-budgeted batch of statements.
	 *
	 * Always stops on a statement boundary so the returned offset can be handed
	 * straight back to the next call.
	 *
	 * @param int $offset   Byte offset to resume from.
	 * @param int $deadline Unix timestamp to stop work at.
	 *
	 * @return array|WP_Error {
	 *     @type int      $offset     Byte offset reached.
	 *     @type bool     $done       Whether the end of the dump was reached.
	 *     @type int      $statements Statements executed in this batch.
	 *     @type string[] $tables     Source table names created in this batch.
	 *     @type string[] $warnings   Human-readable notes about skipped statements.
	 *     @type array    $foreign_keys Foreign key clauses taken out of the CREATE TABLEs, by source table, for swap_tables().
	 * }
	 */
	public function import_batch( int $offset, int $deadline ) {
		if ( ! file_exists( $this->sql_file ) ) {
			return new WP_Error( 'sql_missing', __( 'The database file for this backup could not be found.', 'backupease' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $this->sql_file, 'rb' );

		if ( false === $handle ) {
			return new WP_Error( 'sql_unreadable', __( 'The database file for this backup could not be opened.', 'backupease' ) );
		}

		if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );

			return new WP_Error( 'sql_seek_failed', __( 'The database file could not be read from where the restore left off.', 'backupease' ) );
		}

		$this->apply_session_settings();

		$position     = $offset;
		$statement    = '';
		$in_string    = false;
		$string_char  = '';
		$escape_next  = false;
		$in_comment   = false;
		$executed     = 0;
		$tables       = [];
		$warnings     = [];
		$done         = true;
		$stop_at      = $offset;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$length = strlen( $line );

			for ( $i = 0; $i < $length; $i++ ) {
				$char = $line[ $i ];

				if ( $in_comment ) {
					if ( '*' === $char && isset( $line[ $i + 1 ] ) && '/' === $line[ $i + 1 ] ) {
						$in_comment = false;
						++$i;
					}
					continue;
				}

				if ( $escape_next ) {
					$statement  .= $char;
					$escape_next = false;
					continue;
				}

				if ( $in_string ) {
					$statement .= $char;

					if ( '\\' === $char ) {
						$escape_next = true;
					} elseif ( $char === $string_char ) {
						if ( isset( $line[ $i + 1 ] ) && $line[ $i + 1 ] === $string_char ) {
							$statement .= $line[ $i + 1 ];
							++$i;
						} else {
							$in_string = false;
						}
					}
					continue;
				}

				if ( ( '-' === $char && isset( $line[ $i + 1 ] ) && '-' === $line[ $i + 1 ] ) || '#' === $char ) {
					break;
				}

				if ( '/' === $char && isset( $line[ $i + 1 ] ) && '*' === $line[ $i + 1 ] ) {
					if ( isset( $line[ $i + 2 ] ) && '!' === $line[ $i + 2 ] ) {
						$statement .= $char;
						continue;
					}

					$in_comment = true;
					++$i;
					continue;
				}

				if ( '"' === $char || "'" === $char || '`' === $char ) {
					$in_string   = true;
					$string_char = $char;
					$statement  .= $char;
					continue;
				}

				if ( ';' === $char ) {
					$result = $this->run_statement( trim( $statement ) );

					if ( is_wp_error( $result ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $handle );

						return $result;
					}

					if ( '' !== $result['table'] ) {
						$tables[] = $result['table'];
					}

					if ( '' !== $result['warning'] ) {
						$warnings[] = $result['warning'];
					}

					$executed += $result['executed'];
					$statement = '';
					$stop_at   = $position + $i + 1;

					if ( time() >= $deadline ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $handle );

						return [
							'offset'       => $stop_at,
							'done'         => false,
							'statements'   => $executed,
							'tables'       => $tables,
							'warnings'     => $warnings,
							'foreign_keys' => $this->foreign_keys,
						];
					}

					continue;
				}

				$statement .= $char;
			}

			$position += $length;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$trailing = trim( $statement );

		if ( '' !== $trailing ) {
			$result = $this->run_statement( $trailing );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( '' !== $result['table'] ) {
				$tables[] = $result['table'];
			}

			$executed += $result['executed'];
		}

		return [
			'offset'       => $position,
			'done'         => $done,
			'statements'   => $executed,
			'tables'       => $tables,
			'warnings'     => $warnings,
			'foreign_keys' => $this->foreign_keys,
		];
	}

	/**
	 * Rewrite a single statement onto the temporary prefix and run it.
	 *
	 * Only statement types a BackupEase or mysqldump dump actually emits are run.
	 * Anything else is skipped and reported rather than executed blind, because a
	 * statement whose table reference this class does not understand would be run
	 * against a live table instead of the temporary copy.
	 *
	 * @param string $statement Trimmed statement, without its terminator.
	 *
	 * @return array|WP_Error {
	 *     @type int    $executed 1 when the statement ran, 0 when it was skipped.
	 *     @type string $table    Source table name when the statement created one.
	 *     @type string $warning  Note about a skipped statement, or ''.
	 * }
	 */
	private function run_statement( string $statement ) {
		if ( '' === $statement ) {
			return [
				'executed' => 0,
				'table'    => '',
				'warning'  => '',
			];
		}

		$table   = '';
		$pattern = '/^(\/\*![0-9]+\s+)?(DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?|CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?|INSERT\s+(?:IGNORE\s+)?INTO\s+|REPLACE\s+(?:IGNORE\s+)?INTO\s+|ALTER\s+TABLE\s+|TRUNCATE\s+(?:TABLE\s+)?|LOCK\s+TABLES\s+)`?([A-Za-z0-9_$]+)`?/i';

		if ( 1 === preg_match( $pattern, $statement, $matches ) ) {
			$source_table = $matches[3];
			$temp_table   = $this->temp_prefix . $source_table;

			if ( self::is_working_table( $source_table ) ) {
				return [
					'executed' => 0,
					'table'    => '',
					'warning'  => '',
				];
			}

			$unsafe = $this->find_unsafe_reference( $matches[2], substr( $statement, strlen( $matches[0] ) ) );

			if ( '' !== $unsafe ) {
				Logger::warning( sprintf( 'Restore: skipped a statement because %1$s. Statement starts: %2$s', $unsafe, substr( $statement, 0, 80 ) ) );

				return [
					'executed' => 0,
					'table'    => '',
					'warning'  => substr( $statement, 0, 60 ),
				];
			}

			if ( strlen( $temp_table ) > self::MAX_IDENTIFIER ) {
				return new WP_Error(
					'table_name_too_long',
					sprintf(
						/* translators: %s: database table name */
						__( 'The table %s has a name too long to restore safely. Please contact support.', 'backupease' ),
						$source_table
					)
				);
			}

			$statement = preg_replace_callback(
				$pattern,
				static function ( $found ) use ( $temp_table ) {
					return $found[1] . $found[2] . '`' . $temp_table . '`';
				},
				$statement,
				1
			);

			if ( 1 === preg_match( '/^(\/\*![0-9]+\s+)?CREATE\s+TABLE/i', $matches[0] ) ) {
				$table     = $source_table;
				$statement = $this->strip_foreign_keys( $statement, $source_table );
			}
		} elseif ( $this->is_managed_session_setting( $statement ) ) {
			return [
				'executed' => 0,
				'table'    => '',
				'warning'  => '',
			];
		} elseif ( ! $this->is_safe_passthrough( $statement ) ) {
			return [
				'executed' => 0,
				'table'    => '',
				'warning'  => substr( $statement, 0, 60 ),
			];
		}

		if ( ! $this->execute( $statement ) ) {
			return $this->statement_error( $statement );
		}

		return [
			'executed' => 1,
			'table'    => $table,
			'warning'  => '',
		];
	}

	/**
	 * Say why a statement that names one table is still not safe to run, or '' when it is.
	 *
	 * run_statement() moves only the first table name onto the temporary prefix. Plain
	 * mysqldump and BackupEase output never names a second table, so anything that does
	 * (a table list, another database, LIKE, SELECT, a subquery, a rename, a foreign key
	 * added after the fact) is refused instead of being left to reach a live table.
	 *
	 * @param string $verb Statement type with its trailing words, as matched, such as "DROP TABLE IF EXISTS ".
	 * @param string $rest Statement text after the first table name.
	 *
	 * @return string Reason, or empty string when the statement is fine.
	 */
	private function find_unsafe_reference( string $verb, string $rest ): string {
		$rest = trim( $rest );

		if ( '' !== $rest && '.' === $rest[0] ) {
			return 'it names a table in another database';
		}

		$tail = trim( (string) preg_replace( '/\*\/\s*$/', '', $rest ) );

		if ( 1 === preg_match( '/^(?:DROP|TRUNCATE|LOCK)/i', $verb ) ) {
			if ( 1 === preg_match( '/^DROP/i', $verb ) ) {
				$plain = 1 === preg_match( '/^(?:RESTRICT|CASCADE)?$/i', $tail );
			} elseif ( 1 === preg_match( '/^LOCK/i', $verb ) ) {
				$plain = 1 === preg_match( '/^(?:AS\s+`?[A-Za-z0-9_$]+`?\s+)?(?:READ(?:\s+LOCAL)?|(?:LOW_PRIORITY\s+)?WRITE)$/i', $tail );
			} else {
				$plain = '' === $tail;
			}

			return $plain ? '' : 'it names more than one table';
		}

		if ( 1 === preg_match( '/^(?:INSERT|REPLACE)/i', $verb ) ) {
			$rows = '/^(?:PARTITION\s*\([^)]*\)\s*)?(?:\(\s*(?:`[^`]+`|[A-Za-z0-9_$]+)(?:\s*,\s*(?:`[^`]+`|[A-Za-z0-9_$]+))*\s*\)\s*)?(?:VALUES?|SET)\b/i';

			if ( 1 !== preg_match( $rows, substr( $rest, 0, 65536 ) ) ) {
				return 'it inserts from another table';
			}

			if ( false !== stripos( $rest, 'select' ) ) {
				$found = preg_match( '/(?:\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]*+`)(*SKIP)(*FAIL)|\bSELECT\b/is', $rest );

				if ( 0 !== $found ) {
					return 'it contains a subquery';
				}
			}

			return '';
		}

		$bare = (string) preg_replace( '/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|`[^`]*`/s', ' ', $tail );

		if ( 1 === preg_match( '/^ALTER/i', $verb ) ) {
			if ( '' !== $tail && ',' === $tail[0] ) {
				return 'it names more than one table';
			}

			if ( 1 === preg_match( '/\b(?:RENAME(?!\s+(?:COLUMN|INDEX|KEY)\b)|REFERENCES|SELECT|UNION|EXCHANGE|WITH\s+TABLE)\b/i', $bare ) ) {
				return 'it refers to another table';
			}

			return '';
		}

		if ( 1 === preg_match( '/^(?:AS\s+)?\(?\s*(?:LIKE|SELECT|TABLE|WITH|VALUES)\b/i', $bare ) || 1 === preg_match( '/\b(?:SELECT|UNION)\b/i', $bare ) ) {
			return 'it copies from another table';
		}

		return '';
	}

	/**
	 * Remove the foreign key clauses from a CREATE TABLE being imported.
	 *
	 * A foreign key's name belongs to the whole database in InnoDB, not to the table
	 * that declares it, so recreating a table under the temporary prefix while the
	 * live table still holds the same constraint name fails outright with errno 121.
	 * The clause is dropped rather than renamed because a renamed constraint would
	 * survive the swap and collide with itself on the next restore.
	 *
	 * The clauses are kept, and swap_tables() adds them back on the live tables once
	 * every table and row is in place, so the order of the tables does not matter.
	 *
	 * @param string $statement    CREATE TABLE already rewritten onto the temp prefix.
	 * @param string $source_table Table name as it appears in the dump.
	 *
	 * @return string Statement with any foreign key clauses removed.
	 */
	private function strip_foreign_keys( string $statement, string $source_table ): string {
		if ( ! preg_match_all( self::FOREIGN_KEY_CLAUSE, $statement, $found ) ) {
			return $statement;
		}

		$stripped = preg_replace( self::FOREIGN_KEY_CLAUSE, '', $statement );

		if ( null === $stripped ) {
			return $statement;
		}

		$this->foreign_keys[ $source_table ] = array_map(
			static function ( $clause ) {
				return ltrim( $clause, ", \t\r\n" );
			},
			$found[0]
		);

		return $stripped;
	}

	/**
	 * Build the error for a statement the database refused, and log what it was.
	 *
	 * The statement itself goes to the log rather than to the screen: it can be
	 * megabytes of row data, and the part that matters to the user is why the
	 * database turned it down.
	 *
	 * @param string $statement Statement that failed.
	 *
	 * @return WP_Error
	 */
	private function statement_error( string $statement ): WP_Error {
		Logger::error(
			sprintf(
				'Restore: the database refused a statement. Reason: %s. Statement starts: %s',
				'' !== $this->last_error ? $this->last_error : 'none given',
				substr( $statement, 0, 300 )
			)
		);

		$message = __( 'Your database would not accept part of this backup, so nothing on your site was changed.', 'backupease' );

		if ( '' !== $this->last_error ) {
			$message .= ' ' . sprintf(
				/* translators: %s: error message reported by the database server */
				__( 'The database said: %s', 'backupease' ),
				$this->last_error
			);
		}

		$message .= ' ' . __( 'The Backup Log has the full details.', 'backupease' );

		return new WP_Error( 'sql_statement_failed', $message );
	}

	/**
	 * Whether a statement carries no table reference and so is safe to run as it stands.
	 *
	 * @param string $statement Trimmed statement.
	 *
	 * @return bool True when the statement only changes session state.
	 */
	private function is_safe_passthrough( string $statement ): bool {
		return 1 === preg_match( '/^(\/\*![0-9]+\s+)?(SET\s|UNLOCK\s+TABLES|START\s+TRANSACTION|BEGIN|COMMIT)/i', $statement );
	}

	/**
	 * Whether a statement sets session state this class owns and must not take from the dump.
	 *
	 * Two kinds qualify. Anything mentioning a user variable is half of a save and
	 * restore pair a dump writes around itself, and those pairs do not survive here:
	 * each batch is a separate request and so a separate MySQL session, so by the
	 * time the closing "SET SQL_MODE=@OLD_SQL_MODE" is read the variable it names
	 * belongs to a session that ended, the value is NULL, and MySQL rejects the
	 * statement outright. Anything setting the connection character set is the
	 * second kind, because apply_session_settings() has already pinned that for the
	 * whole batch and letting the dump move it afterwards would desynchronise the
	 * escaping wpdb does on the same connection.
	 *
	 * Every other SET still runs, so directives the row data depends on, TIME_ZONE
	 * above all, keep working.
	 *
	 * @param string $statement Trimmed statement.
	 *
	 * @return bool True when the statement should be skipped rather than run.
	 */
	private function is_managed_session_setting( string $statement ): bool {
		if ( 1 !== preg_match( '/^(\/\*![0-9]+\s+)?SET\s/i', $statement ) ) {
			return false;
		}

		if ( false !== strpos( $statement, '@' ) ) {
			return true;
		}

		return 1 === preg_match( '/\b(NAMES|CHARSET|CHARACTER_SET_[A-Z]+|COLLATION_CONNECTION)\b/i', $statement );
	}

	/**
	 * Work out which character set the dump's bytes are written in.
	 *
	 * The dump says so itself in a SET NAMES line near the top, and that line is the
	 * only reliable description of what its bytes mean, so it is read even when the
	 * batch in hand resumes long past it. A dump calling itself utf8 is widened to
	 * whatever this site connects with, because every three-byte sequence is also
	 * valid utf8mb4 and the tables being written are the wider one. Anything else is
	 * taken at its word: bytes declared latin1 really are latin1, and reading them
	 * as UTF-8 would have the server reject them as malformed.
	 *
	 * @return string Character set name.
	 */
	private function resolve_charset( string $header ): string {
		$wpdb = self::db();

		$declared = '';

		if ( 1 === preg_match( '/SET\s+NAMES\s+[`\']?([A-Za-z0-9_]+)/i', $header, $matches ) ) {
			$declared = strtolower( $matches[1] );
		}

		$site_charset = '' !== (string) $wpdb->charset ? $wpdb->charset : 'utf8mb4';

		if ( '' === $declared || 'utf8' === $declared || 'utf8mb3' === $declared ) {
			return $site_charset;
		}

		return $declared;
	}

	/**
	 * Work out which time zone offset the dump's rows were written against.
	 *
	 * mysqldump converts every `timestamp` column to UTC on the way out and says so
	 * with a `SET TIME_ZONE` line in its header, so the rows only go back in as the
	 * same instants while that offset is still in force. It sits in the header and
	 * nowhere else, which means a batch resuming past the header would otherwise
	 * insert the rest of the dump against the server's own time zone and shift every
	 * one of those columns by the local offset.
	 *
	 * Only a plain numeric offset is accepted, both because that is the only form
	 * either dumper writes and because it is what makes the value safe to put
	 * straight into a statement.
	 *
	 * @param string $header Opening bytes of the dump.
	 *
	 * @return string Offset such as +00:00, or empty string when the dump names none.
	 */
	private function resolve_time_zone( string $header ): string {
		if ( 1 !== preg_match( '/SET\s+(?:SESSION\s+)?TIME_ZONE\s*=\s*[\'"]([+\-][0-9]{1,2}:[0-9]{2})[\'"]/i', $header, $matches ) ) {
			return '';
		}

		return $matches[1];
	}

	/**
	 * Read the opening bytes of the dump, where it describes itself.
	 *
	 * Read fresh on each batch rather than carried in the state file: it is one small
	 * read against a file the batch is about to open anyway, and a batch that resumed
	 * at a megabyte offset still needs what the first few lines said.
	 *
	 * @return string Opening bytes, or empty string when the file cannot be read.
	 */
	private function read_dump_header(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $this->sql_file, 'rb' );

		if ( false === $handle ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$header = (string) fread( $handle, self::HEADER_BYTES );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return $header;
	}

	/**
	 * Put the session into the state an import needs.
	 *
	 * Every batch runs in its own request, and therefore its own MySQL session, so
	 * this has to be re-applied on each one rather than once per restore.
	 *
	 * The character set is pinned here instead of being left to the dump's own SET
	 * NAMES line, which is skipped. Going through wpdb means mysqli_set_charset()
	 * rather than a bare SET NAMES, and only the former also moves the client side
	 * of the connection, which is what wpdb reads when it escapes a value later in
	 * the same request.
	 *
	 * The time zone is re-applied for the opposite reason: the dump states it once
	 * in its header and every batch after the first resumes past it.
	 *
	 * @return void
	 */
	private function apply_session_settings(): void {
		$wpdb = self::db();

		$header = $this->read_dump_header();

		if ( $wpdb->dbh instanceof \mysqli ) {
			$wpdb->set_charset( $wpdb->dbh, $this->resolve_charset( $header ) );
		}

		$this->execute( 'SET FOREIGN_KEY_CHECKS = 0' );
		$this->execute( 'SET UNIQUE_CHECKS = 0' );
		$this->execute( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );

		$time_zone = $this->resolve_time_zone( $header );

		if ( '' !== $time_zone ) {
			$this->execute( "SET TIME_ZONE = '" . $time_zone . "'" );
		}
	}

	/**
	 * Run one statement against the database.
	 *
	 * Goes through mysqli directly, bypassing wpdb::query(), for the same reason
	 * Pro's migration importer does: wpdb's strip_invalid_text() silently mangles
	 * multi-byte content on the way in. That bypass also means wpdb never records
	 * the error, so it has to be read off the connection here.
	 *
	 * @param string $query Statement to run.
	 *
	 * @return bool True on success.
	 */
	private function execute( string $query ): bool {
		$wpdb = self::db();

		$this->last_error = '';

		if ( $wpdb->dbh instanceof \mysqli ) {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Direct mysqli_query bypasses wpdb's strip_invalid_text, which corrupts multi-byte characters during an import.
			$success = false !== mysqli_query( $wpdb->dbh, $query );

			if ( ! $success ) {
				// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error -- The error belongs to the direct mysqli_query() above; wpdb never ran that statement, so $wpdb->last_error is empty.
				$this->last_error = trim( (string) mysqli_error( $wpdb->dbh ) );
			}

			return $success;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$success = false !== $wpdb->query( $query );

		if ( ! $success ) {
			$this->last_error = trim( (string) $wpdb->last_error );
		}

		return $success;
	}

	/**
	 * Work out which table prefix the dump was written with.
	 *
	 * A candidate prefix has to explain the whole core set, not just one table.
	 * Plenty of plugins own a table ending in "options" or "users", and accepting
	 * the first of those would hand back a prefix no core table actually carries.
	 *
	 * @param string[] $tables Source table names collected during the import.
	 *
	 * @return string Prefix, or the current site's prefix when it cannot be told.
	 */
	public static function detect_source_prefix( array $tables ): string {
		$wpdb = self::db();

		$companions = [ 'posts', 'users', 'usermeta', 'postmeta' ];

		foreach ( $tables as $table ) {
			$suffix_at = strlen( $table ) - strlen( 'options' );

			if ( $suffix_at <= 0 || 'options' !== substr( $table, $suffix_at ) ) {
				continue;
			}

			$prefix  = substr( $table, 0, $suffix_at );
			$matched = 0;

			foreach ( $companions as $companion ) {
				if ( in_array( $prefix . $companion, $tables, true ) ) {
					++$matched;
				}
			}

			if ( count( $companions ) === $matched ) {
				return $prefix;
			}
		}

		return $wpdb->prefix;
	}

	/**
	 * Read a single option straight out of an imported, not yet swapped, options table.
	 *
	 * Used for the site-URL check, which has to happen after the import (the dump is
	 * the only place the old URL is recorded) and before the swap (so a mismatch
	 * costs the user nothing).
	 *
	 * @param string $temp_prefix   Prefix the dump was imported under.
	 * @param string $source_prefix Prefix the dump was written with.
	 * @param string $option_name   Option to read.
	 *
	 * @return string Option value, or '' when it is not present.
	 */
	public static function read_imported_option( string $temp_prefix, string $source_prefix, string $option_name ): string {
		$wpdb = self::db();

		$table = $temp_prefix . $source_prefix . 'options';

		if ( ! self::table_exists( $table ) ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM `' . esc_sql( $table ) . '` WHERE option_name = %s LIMIT 1', $option_name ) );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Whether a table exists in the current database.
	 *
	 * @param string $table Full table name.
	 *
	 * @return bool True when present.
	 */
	public static function table_exists( string $table ): bool {
		$wpdb = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return null !== $found;
	}

	/**
	 * Swap the imported tables into place.
	 *
	 * Every replaced live table is renamed aside rather than dropped, so the previous
	 * database is still there, intact, until the restore is confirmed. Live tables the
	 * dump does not contain - anything the backup excluded - are left alone.
	 *
	 * The whole swap is one RENAME TABLE statement, which MySQL applies atomically.
	 * There is no window in which the site can read a half-swapped database.
	 *
	 * @param string[] $tables        Source table names that were imported.
	 * @param string   $source_prefix Prefix the dump was written with.
	 * @param string   $temp_prefix   Prefix the dump was imported under.
	 * @param string   $old_prefix    Prefix to rename the replaced live tables to.
	 *
	 * @return array|WP_Error {
	 *     @type string[] $restored Live table names now holding restored data.
	 *     @type string[] $old      Renamed-aside table names holding the previous data.
	 *     @type string[] $added    Live table names the site did not have before the swap.
	 * }
	 */
	public static function swap_tables( array $tables, string $source_prefix, string $temp_prefix, string $old_prefix ) {
		$wpdb = self::db();

		if ( empty( $tables ) ) {
			return new WP_Error( 'nothing_imported', __( 'This backup contains no database tables to restore.', 'backupease' ) );
		}

		$pairs    = [];
		$restored = [];
		$old      = [];
		$added    = [];

		foreach ( $tables as $source_table ) {
			$temp_table = $temp_prefix . $source_table;

			if ( ! self::table_exists( $temp_table ) ) {
				continue;
			}

			$target = self::map_table_name( $source_table, $source_prefix, $wpdb->prefix );

			if ( strlen( $old_prefix . $target ) > self::MAX_IDENTIFIER ) {
				return new WP_Error(
					'table_name_too_long',
					sprintf(
						/* translators: %s: database table name */
						__( 'The table %s has a name too long to restore safely. Please contact support.', 'backupease' ),
						$target
					)
				);
			}

			if ( self::table_exists( $target ) ) {
				$pairs[] = '`' . esc_sql( $target ) . '` TO `' . esc_sql( $old_prefix . $target ) . '`';
				$old[]   = $old_prefix . $target;
			} else {
				$added[] = $target;
			}

			$pairs[]    = '`' . esc_sql( $temp_table ) . '` TO `' . esc_sql( $target ) . '`';
			$restored[] = $target;
		}

		if ( empty( $pairs ) ) {
			return new WP_Error( 'nothing_imported', __( 'This backup contains no database tables to restore.', 'backupease' ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query( 'RENAME TABLE ' . implode( ', ', $pairs ) );

		if ( false === $result ) {
			return new WP_Error(
				'swap_failed',
				sprintf(
					/* translators: %s: database error message */
					__( 'The restored data could not be put in place, so nothing was changed: %s', 'backupease' ),
					$wpdb->last_error
				)
			);
		}

		return [
			'restored' => $restored,
			'old'      => $old,
			'added'    => $added,
		];
	}

	/**
	 * Add the foreign keys taken out on import back onto the restored live tables.
	 *
	 * The runners call this after the swap is saved in their state, so a request
	 * that dies here still leaves a restore that can be undone. Checks are off, as
	 * mysqldump has them, so the rows are not read again, and a lock is waited for
	 * 10 seconds at most. When the parked copy of the replaced table still holds
	 * the constraint's name, that copy's key is given a name the database picks
	 * (an Undo brings the old table back with that name), so the restored table
	 * keeps the original one. A key that cannot be added is logged and the restore
	 * goes on: the table and its rows are already in place.
	 *
	 * @param array    $foreign_keys  Foreign key clauses from import_batch(), by source table.
	 * @param string   $source_prefix Prefix the dump was written with.
	 * @param string[] $restored      Live table names now holding restored data.
	 *
	 * @return void
	 */
	public static function add_foreign_keys( array $foreign_keys, string $source_prefix, array $restored ): void {
		$wpdb = self::db();

		if ( empty( $foreign_keys ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$lock_wait = (int) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET SESSION lock_wait_timeout = 10' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		foreach ( $foreign_keys as $source_table => $clauses ) {
			$table = self::map_table_name( (string) $source_table, $source_prefix, $wpdb->prefix );

			if ( ! in_array( $table, $restored, true ) ) {
				continue;
			}

			foreach ( (array) $clauses as $clause ) {
				if ( 1 !== preg_match( self::FOREIGN_KEY_PARTS, (string) $clause, $part ) ) {
					Logger::warning( sprintf( 'Restore: a foreign key on %s could not be read, so it was not recreated.', $table ) );
					continue;
				}

				$name   = '' !== $part[2] ? $part[2] : $part[1];
				$parent = '' !== $part[5] ? $part[5] : $part[4];
				$body  = $part[3] . '`' . self::map_table_name( $parent, $source_prefix, $wpdb->prefix ) . '`' . $part[6];
				$alter = 'ALTER TABLE `' . esc_sql( $table ) . '` ADD ';

				if ( '' !== $name ) {
					self::free_parked_name( $name );
				}

				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Rebuilt from the parts FOREIGN_KEY_PARTS matched.
				$added = '' !== $name && false !== $wpdb->query( $alter . 'CONSTRAINT `' . esc_sql( $name ) . '` ' . $body );

				if ( ! $added ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The same key under a name the database picks.
					$added = false !== $wpdb->query( $alter . $body );
				}

				if ( ! $added ) {
					Logger::warning( sprintf( 'Restore: a foreign key on %1$s could not be recreated (%2$s). The table, its indexes and its rows were restored in full.', $table, $wpdb->last_error ) );
				}
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

		if ( $lock_wait > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', $lock_wait ) );
		}
	}

	/**
	 * Move a constraint name off the parked copy of a replaced table.
	 *
	 * The parked copy keeps the same key under a name the database picks, so an
	 * Undo still brings it back with its key.
	 *
	 * @param string $name Constraint name.
	 *
	 * @return void
	 */
	private static function free_parked_name( string $name ): void {
		$wpdb = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$holder = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = %s', $name ) );

		if ( 0 !== strpos( $holder, self::OLD_PREFIX ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SHOW CREATE TABLE only reads.
		$rows   = $wpdb->get_results( 'SHOW CREATE TABLE `' . esc_sql( $holder ) . '`', 'ARRAY_A' );
		$create = (string) ( $rows[0]['Create Table'] ?? '' );

		if ( ! preg_match_all( self::FOREIGN_KEY_CLAUSE, $create, $found ) ) {
			return;
		}

		foreach ( $found[0] as $clause ) {
			if ( 1 !== preg_match( self::FOREIGN_KEY_PARTS, ltrim( $clause, ", \t\r\n" ), $part ) || ( '' !== $part[2] ? $part[2] : $part[1] ) !== $name ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The parked copy's own key, read from SHOW CREATE TABLE.
			$wpdb->query( 'ALTER TABLE `' . esc_sql( $holder ) . '` DROP FOREIGN KEY `' . esc_sql( $name ) . '`, ADD ' . $part[3] . '`' . ( '' !== $part[5] ? $part[5] : $part[4] ) . '`' . $part[6] );

			return;
		}
	}

	/**
	 * Undo a completed swap, putting the previous tables back.
	 *
	 * The tables the swap added have no previous copy, so they are thrown away with the
	 * replaced ones; otherwise the undo would leave them behind.
	 *
	 * @param string[] $restored   Live table names holding restored data.
	 * @param string   $old_prefix Prefix the previous tables were renamed to.
	 * @param string[] $added      Live table names the swap added.
	 *
	 * @return bool|WP_Error True on success.
	 */
	public static function unswap_tables( array $restored, string $old_prefix, array $added = [] ) {
		$wpdb = self::db();

		$pairs = [];

		foreach ( $restored as $table ) {
			if ( in_array( $table, $added, true ) ) {
				if ( self::table_exists( $table ) ) {
					$pairs[] = '`' . esc_sql( $table ) . '` TO `' . esc_sql( self::DISCARD_PREFIX . $table ) . '`';
				}

				continue;
			}

			if ( ! self::table_exists( $old_prefix . $table ) ) {
				continue;
			}

			if ( self::table_exists( $table ) ) {
				$pairs[] = '`' . esc_sql( $table ) . '` TO `' . esc_sql( self::DISCARD_PREFIX . $table ) . '`';
			}

			$pairs[] = '`' . esc_sql( $old_prefix . $table ) . '` TO `' . esc_sql( $table ) . '`';
		}

		if ( empty( $pairs ) ) {
			return new WP_Error( 'nothing_to_undo', __( 'The previous database is no longer available to go back to.', 'backupease' ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query( 'RENAME TABLE ' . implode( ', ', $pairs ) );

		if ( false === $result ) {
			return new WP_Error(
				'undo_failed',
				sprintf(
					/* translators: %s: database error message */
					__( 'The previous database could not be put back: %s', 'backupease' ),
					$wpdb->last_error
				)
			);
		}

		self::drop_tables( self::list_tables_with_prefix( self::DISCARD_PREFIX ) );

		return true;
	}

	/**
	 * Translate a source table name into the name it must take on this site.
	 *
	 * @param string $source_table  Table name as it appears in the dump.
	 * @param string $source_prefix Prefix the dump was written with.
	 * @param string $dest_prefix   Prefix this site uses.
	 *
	 * @return string Table name to use here.
	 */
	public static function map_table_name( string $source_table, string $source_prefix, string $dest_prefix ): string {
		if ( $source_prefix === $dest_prefix || '' === $source_prefix ) {
			return $source_table;
		}

		if ( 0 !== strpos( $source_table, $source_prefix ) ) {
			return $source_table;
		}

		return $dest_prefix . substr( $source_table, strlen( $source_prefix ) );
	}

	/**
	 * Repair the rows that embed the table prefix in their own value.
	 *
	 * WordPress stores the roles option and the per-user capability keys under names
	 * built from the table prefix, so a restore of a dump written with a different
	 * prefix leaves every user without a role until these are rewritten.
	 *
	 * @param string $source_prefix Prefix the dump was written with.
	 *
	 * @return void
	 */
	public static function reconcile_prefix_rows( string $source_prefix ): void {
		$wpdb = self::db();

		if ( $source_prefix === $wpdb->prefix || '' === $source_prefix ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->options,
			[ 'option_name' => $wpdb->prefix . 'user_roles' ],
			[ 'option_name' => $source_prefix . 'user_roles' ]
		);

		foreach ( [ 'capabilities', 'user_level' ] as $key ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Renames the prefixed usermeta keys after a prefix change; meta_key is the indexed column and the only one that identifies these rows.
			$wpdb->update(
				$wpdb->usermeta,
				[ 'meta_key' => $wpdb->prefix . $key ],
				[ 'meta_key' => $source_prefix . $key ]
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
	}

	/**
	 * Every table in the database carrying a given prefix.
	 *
	 * @param string $prefix Prefix to match.
	 *
	 * @return string[] Table names.
	 */
	public static function list_tables_with_prefix( string $prefix ): array {
		$wpdb = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );

		return is_array( $tables ) ? $tables : [];
	}

	/**
	 * Whether a table is one a restore works with: an imported copy, the previous
	 * tables kept for an undo, or tables being thrown away.
	 *
	 * These never belong in a backup, and restoring them from one breaks the restore.
	 *
	 * @param string $table Table name.
	 *
	 * @return bool
	 */
	public static function is_working_table( string $table ): bool {
		$site_prefix = (string) self::db()->prefix;

		if ( '' !== $site_prefix && 0 === strpos( $table, $site_prefix ) ) {
			return false;
		}

		foreach ( [ self::TEMP_PREFIX, self::OLD_PREFIX, self::DISCARD_PREFIX ] as $prefix ) {
			if ( 0 === strpos( $table, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drop a set of tables.
	 *
	 * Foreign key checks are turned off for the run. The tables parked aside by a swap
	 * keep whatever foreign keys the site had before the restore, and dropping one that
	 * another parked table still points at would otherwise be refused, leaving the
	 * copies behind for good.
	 *
	 * @param string[] $tables Table names.
	 *
	 * @return void
	 */
	public static function drop_tables( array $tables ): void {
		$wpdb = self::db();

		if ( empty( $tables ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'UNLOCK TABLES' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops only the temporary tables the restore itself created.
			$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table ) . '`' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

		Logger::info( sprintf( 'Restore: removed %d temporary table(s).', count( $tables ) ) );
	}

	/**
	 * Check that an imported set of tables can be put in place safely.
	 *
	 * A dump carrying none of the core tables is a deliberate subset - one table group
	 * picked out of a site rather than a whole site - and is allowed through, because
	 * the swap only replaces tables the dump actually contains and leaves the rest of
	 * the database alone. A dump carrying some but not all of them is refused, because
	 * swapping in posts without postmeta, or users without usermeta, would leave the
	 * site holding two halves that do not match.
	 *
	 * @param string[] $tables        Source table names that were imported.
	 * @param string   $source_prefix Prefix the dump was written with.
	 * @param string   $temp_prefix   Prefix the dump was imported under.
	 *
	 * @return array {
	 *     @type bool     $usable   Whether the dump can be put in place.
	 *     @type bool     $partial  Whether the dump is a subset rather than a whole site.
	 *     @type string[] $missing  Core tables the dump does not contain.
	 *     @type int      $rows     Row count of the imported options table.
	 *     @type string   $site_url Site URL recorded in the dump.
	 *     @type string   $home_url Home URL recorded in the dump.
	 * }
	 */
	public static function inspect_import( array $tables, string $source_prefix, string $temp_prefix ): array {
		$wpdb = self::db();

		$required = [ 'options', 'posts', 'users', 'usermeta', 'postmeta' ];
		$present  = [];
		$missing  = [];

		foreach ( $required as $core_table ) {
			if ( in_array( $source_prefix . $core_table, $tables, true ) ) {
				$present[] = $source_prefix . $core_table;
			} else {
				$missing[] = $source_prefix . $core_table;
			}
		}

		$partial       = empty( $present ) && ! empty( $tables );
		$options_table = $temp_prefix . $source_prefix . 'options';
		$rows          = 0;

		if ( self::table_exists( $options_table ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . esc_sql( $options_table ) . '`' );
		}

		return [
			'usable'   => $partial || ( empty( $missing ) && $rows > 0 ),
			'partial'  => $partial,
			'missing'  => $missing,
			'rows'     => $rows,
			'site_url' => self::read_imported_option( $temp_prefix, $source_prefix, 'siteurl' ),
			'home_url' => self::read_imported_option( $temp_prefix, $source_prefix, 'home' ),
		];
	}
}
