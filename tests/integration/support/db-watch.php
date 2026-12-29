<?php
/**
 * Watches the statements WordPress sends to its database, for the integration suite.
 *
 * A statement that fails, or that the server only half likes (a value cut to its column, a date it cannot read), is easy
 * to miss: WordPress returns false or carries on. This notes every statement with its error and its warnings, without
 * changing what any caller sees: it looks at the statement before when the next one starts, after wpdb has kept what it
 * needs (rows changed, the new id, the error).
 *
 * SQLite has no warnings: there only errors are noted.
 *
 * @package Zorderz\Tests
 */

final class ZDZ_DB_Watch {

	/** One row per statement: [ 'sql' => string, 'error' => string, 'warnings' => string[] ]. */
	private static $log = array();

	/** Every table definition given to dbDelta(), as text (it sends one to the server only when the table is missing). */
	private static $defined = array();

	/** The statement that ran last and is not in the log yet. */
	private static $open = null;

	private static $on = false;

	/**
	 * Warnings that say nothing about a statement of ours: a skipped duplicate (INSERT IGNORE is meant to skip it), what
	 * MySQL 8 says about any table with a display width, about VALUES() in ON DUPLICATE KEY and about utf8's name, and
	 * that a table is rebuilt for its first full-text index; and that a mode WordPress sets on every new connection belongs
	 * with another (MySQL 8 keeps saying it until a statement that reads a table).
	 */
	const HARMLESS = array( 124, 1062, 1287, 1681, 3135, 3719 );

	/** "Truncated incorrect … value": a text read as a number. Meant where a SELECT casts it itself. */
	const NOT_A_NUMBER = 1292;

	/** Is this the SQLite layer (a developer's machine), not a MySQL or MariaDB server? */
	public static function is_sqlite(): bool {
		return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
	}

	/** Start with an empty log. The filter runs first, so a statement is noted as the caller wrote it. */
	public static function start(): void {
		self::stop();
		self::$log     = array();
		self::$defined = array();
		self::$open    = null;
		self::$on      = true;
		add_filter( 'query', array( __CLASS__, 'seen' ), -1000 );
		add_filter( 'dbdelta_create_queries', array( __CLASS__, 'defined_by_dbdelta' ), -1000 );
	}

	/** Stop, and return what was seen. */
	public static function stop(): array {
		if ( self::$on ) {
			self::close();
			remove_filter( 'query', array( __CLASS__, 'seen' ), -1000 );
			remove_filter( 'dbdelta_create_queries', array( __CLASS__, 'defined_by_dbdelta' ), -1000 );
			self::$on = false;
		}
		return self::$log;
	}

	/** What was seen so far. */
	public static function log(): array {
		self::close();
		return self::$log;
	}

	/** The definitions dbDelta() was given. */
	public static function defined(): array {
		return self::$defined;
	}

	/** The `query` filter: the statement before this one is over. */
	public static function seen( $sql ) {
		self::close();
		self::$open = (string) $sql;
		return $sql;
	}

	/** The `dbdelta_create_queries` filter. */
	public static function defined_by_dbdelta( $queries ) {
		foreach ( (array) $queries as $sql ) {
			self::$defined[] = trim( (string) $sql );
		}
		return $queries;
	}

	/** Note the last statement's error and warnings. */
	private static function close(): void {
		if ( null === self::$open ) {
			return;
		}
		global $wpdb;
		$row        = array( 'sql' => self::$open, 'error' => (string) $wpdb->last_error, 'warnings' => array() );
		self::$open = null;
		if ( ! self::is_sqlite() && $wpdb->dbh instanceof mysqli && $wpdb->dbh->warning_count > 0 ) {
			$res = mysqli_query( $wpdb->dbh, 'SHOW WARNINGS' );
			$cast = 1 === preg_match( '/^\s*SELECT\b.*\bCAST\s*\(/is', $row['sql'] );
			while ( $res && ( $w = mysqli_fetch_assoc( $res ) ) ) {
				if ( 'Note' !== $w['Level'] && ! in_array( (int) $w['Code'], self::HARMLESS, true ) && ! ( $cast && self::NOT_A_NUMBER === (int) $w['Code'] ) ) {
					$row['warnings'][] = $w['Level'] . ' ' . $w['Code'] . ': ' . $w['Message'];
				}
			}
		}
		self::$log[] = $row;
	}

	/**
	 * What went wrong in a log, in words, one line each. A look at a table that is not there yet (how dbDelta and the
	 * installers find out that they have to make it) is not a fault.
	 */
	public static function faults( array $log ): array {
		$out = array();
		foreach ( $log as $row ) {
			$sql = trim( preg_replace( '/\s+/', ' ', $row['sql'] ) );
			if ( '' !== $row['error'] && ! preg_match( '/^(DESCRIBE|SHOW)\b/i', $sql ) ) {
				$out[] = 'ERROR ' . self::plain( $row['error'] ) . ' <- ' . substr( $sql, 0, 400 );
			}
			foreach ( $row['warnings'] as $w ) {
				$out[] = $w . ' <- ' . substr( $sql, 0, 400 );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** SQLite's layer says an error as a page of HTML with every statement it made of ours; keep the message. */
	public static function plain( string $error ): string {
		if ( false === strpos( $error, '<div' ) ) {
			return $error;
		}
		$text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $error ), ENT_QUOTES ) ) );
		if ( preg_match( '/SQLSTATE.{1,300}/', $text, $m ) ) {
			return $m[0]; // the database's own words
		}
		return preg_match( '/Error message(?: \w+)*:? (.{1,300})/i', $text, $m ) ? $m[1] : substr( $text, 0, 300 );
	}

	/** The statements of a log that make or change a table. */
	public static function ddl( array $log ): array {
		$out = array();
		foreach ( $log as $row ) {
			if ( preg_match( '/^\s*(CREATE|ALTER|DROP|TRUNCATE|RENAME)\s/i', $row['sql'] ) ) {
				$out[] = trim( $row['sql'] );
			}
		}
		return $out;
	}
}
