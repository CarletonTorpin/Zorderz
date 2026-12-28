<?php
/**
 * ZEST_History_Table - the site's own table of the sealed history: what the store has confirmed of each document, and the
 * outbox. What a row means, and every way it may change, is ZEST_History_Row's; here it is read and written.
 *
 * Another request may be working on the same document (somebody's save, the ledger's hourly pass, the job). So a change is
 * worked out from the row as it was read and written over exactly that version of it (`ver`); when that version is gone, it is
 * read and worked out again. A read that failed is never "there is nothing": it answers null, and whoever asked stops.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_History_Table {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_history';
	}

	/** Its definition: also what the upgrade of the app's tables and the tests go by. */
	public static function table_sql(): string {
		global $wpdb;
		return 'CREATE TABLE ' . self::table() . " (
			kind CHAR(1) NOT NULL,
			doc_id VARCHAR(64) NOT NULL,
			grade SMALLINT(6) NOT NULL DEFAULT -1,
			stamp VARCHAR(19) NOT NULL DEFAULT '',
			text_mark VARCHAR(40) NOT NULL DEFAULT '',
			doc_print VARCHAR(40) NOT NULL DEFAULT '',
			codes VARCHAR(40) NOT NULL DEFAULT '',
			has_lines TINYINT(4) NOT NULL DEFAULT 0,
			sent_at INT(10) UNSIGNED NOT NULL DEFAULT 0,
			own_at INT(10) UNSIGNED NOT NULL DEFAULT 0,
			true_at INT(10) UNSIGNED NOT NULL DEFAULT 0,
			want TINYINT(4) NOT NULL DEFAULT 0,
			due_at INT(10) UNSIGNED NOT NULL DEFAULT 0,
			item MEDIUMTEXT NULL,
			item_stamp VARCHAR(19) NOT NULL DEFAULT '',
			item_grade SMALLINT(6) NOT NULL DEFAULT 0,
			then_read VARCHAR(19) NOT NULL DEFAULT '',
			rev INT(10) UNSIGNED NOT NULL DEFAULT 0,
			ver INT(10) UNSIGNED NOT NULL DEFAULT 0,
			tries SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
			why VARCHAR(24) NOT NULL DEFAULT '',
			PRIMARY KEY  (kind, doc_id),
			KEY want_due (want, due_at)
		) " . $wpdb->get_charset_collate() . ';';
	}

	/** 'there', 'made' (it was not there), or '' (it could not be made, or that could not be asked). Made when the history is first turned on. */
	private static function ensure_table(): string {
		global $wpdb;
		$there = self::columns( self::table() );
		if ( null === $there ) {
			return '';
		}
		if ( $there ) {
			return 'there';
		}
		if ( ! function_exists( 'dbDelta' ) && is_readable( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( function_exists( 'dbDelta' ) ) {
			dbDelta( self::table_sql() );
		} else {
			$wpdb->query( self::table_sql() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the fixed definition above
		}
		unset( self::$cols[ self::table() ] );
		return self::columns( self::table() ) ? 'made' : '';
	}

	/** Rows of a SELECT, or null when it failed (never taken as "none"). */
	private static function rows( string $sql ): ?array {
		global $wpdb;
		$r = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller prepares its values
		return is_array( $r ) && '' === (string) $wpdb->last_error ? $r : null;
	}

	/** One number of a SELECT ... AS n, or null when it failed. */
	private static function number( string $sql ): ?int {
		$r = self::rows( $sql );
		return null === $r ? null : (int) ( $r[0]['n'] ?? 0 );
	}

	/** A statement: the rows it changed, or null when it failed. */
	private static function put_sql( string $sql ): ?int {
		global $wpdb;
		$n = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller prepares its values
		return false === $n ? null : (int) $n;
	}

	/** "%s,%s,%s" for so many values. */
	private static function places( array $values ): string {
		return implode( ',', array_fill( 0, count( $values ), '%s' ) );
	}

	/** A table's columns; [] when it is not here; null when that could not be asked (never taken as "not here"). */
	private static function columns( string $table ): ?array {
		global $wpdb;
		if ( isset( self::$cols[ $table ] ) ) {
			return self::$cols[ $table ];
		}
		$got = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		if ( $table === (string) $got ) {
			$r = self::rows( "SHOW COLUMNS FROM {$table}" );
			if ( null === $r ) {
				return null;
			}
			$out = array_column( $r, 'Field' );
		}
		self::$cols[ $table ] = $out;
		return $out;
	}

	/** What is remembered of these documents: id => row (ZEST_History_Row), without its item; null when it could not be read. */
	private static function known( string $k, array $ids ): ?array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $ids ) ) ), 200 ) as $part ) {
			$r = self::rows( $wpdb->prepare( 'SELECT doc_id, ' . implode( ', ', array_keys( ZEST_History_Row::NONE ) ) . ' FROM ' . self::table() . ' WHERE kind = %s AND doc_id IN ( ' . self::places( $part ) . ' )', array_merge( array( $k ), $part ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- the app's own table, fixed column names, one %s per id
			if ( null === $r ) {
				return null;
			}
			foreach ( $r as $x ) {
				$out[ (string) $x['doc_id'] ] = ZEST_History_Row::of( $x );
			}
		}
		return $out;
	}

	/**
	 * $f( the row as it is, its id ) works out what changes ({ column => value }, null for nothing), and that is written over
	 * exactly the version it was worked out from. $make: a document that has no row yet gets one; else it is passed over. How many
	 * changed; null when a statement failed.
	 */
	private static function change( string $k, array $ids, callable $f, bool $make = true ): ?int {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'strval', $ids ) ) );
		$n   = 0;
		for ( $try = 0; $ids && $try < 6; $try++ ) {
			$rows = self::known( $k, $ids );
			if ( null === $rows ) {
				return null;
			}
			$new = $make ? array_values( array_diff( $ids, array_map( 'strval', array_keys( $rows ) ) ) ) : array();
			foreach ( array_chunk( $new, 200 ) as $part ) {
				$v = array();
				foreach ( $part as $id ) {
					$v[]         = $wpdb->prepare( '(%s, %s)', $k, $id );
					$rows[ $id ] = ZEST_History_Row::NONE;
				}
				if ( null === self::put_sql( 'INSERT IGNORE INTO ' . self::table() . ' (kind, doc_id) VALUES ' . implode( ', ', $v ) ) ) {
					return null;
				}
			}
			$again = array();
			foreach ( $ids as $id ) {
				$set = isset( $rows[ $id ] ) ? $f( $rows[ $id ], $id ) : null;
				if ( null === $set ) {
					continue;
				}
				$done = self::write( $k, $id, $rows[ $id ]['ver'], $set );
				if ( null === $done ) {
					return null;
				}
				if ( 0 === $done ) {
					$again[] = $id;   // another request changed it since it was read: worked out again from what it is now
				} else {
					$n++;
				}
			}
			$ids = $again;
		}
		return $ids ? null : $n;
	}

	/** One row, over exactly this version of it: 1, 0 (that version is gone), or null (the statement failed). */
	private static function write( string $k, string $id, int $ver, array $set ): ?int {
		global $wpdb;
		$sql = array( 'ver = ver + 1' );
		foreach ( $set as $c => $v ) {
			$sql[] = null === $v ? "{$c} = NULL" : $wpdb->prepare( is_int( $v ) ? "{$c} = %d" : "{$c} = %s", $v ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $c is a column name fixed in ZEST_History_Row
		}
		return self::put_sql( 'UPDATE ' . self::table() . ' SET ' . implode( ', ', $sql ) . $wpdb->prepare( ' WHERE kind = %s AND doc_id = %s AND ver = %d', $k, $id, $ver ) );
	}

	/* ─────────────────────────── the changes, by name ─────────────────────────── */

	/** These documents are to be read, from $due on. $ids: id => the stamp that is known to be there, or ''. */
	private static function mark( string $k, array $ids, int $due ): bool {
		return ! $ids || null !== self::change( $k, array_keys( $ids ), static function ( array $r, string $id ) use ( $ids, $due ) {
			return ZEST_History_Row::mark( $r, (string) $ids[ $id ], $due );
		} );
	}

	private static function unmark( string $k, string $id, int $rev, string $mark = '' ): bool {
		return null !== self::change( $k, array( $id ), static function ( array $r ) use ( $rev, $mark ) {
			return ZEST_History_Row::unmark( $r, $rev, $mark );
		}, false );
	}

	private static function touch( string $k, string $id, string $mark ): bool {
		return null !== self::change( $k, array( $id ), static function ( array $r ) use ( $mark ) {
			return ZEST_History_Row::touch( $r, $mark );
		} );
	}

	private static function aside( string $k, string $id, string $mark, string $stamp, string $why, ?int $rev = null ): bool {
		if ( self::$asides++ < 20 ) {
			self::log( self::KINDS[ $k ] . ' ' . $id . ' set aside (' . $why . ')' );
		}
		return null !== self::change( $k, array( $id ), static function ( array $r ) use ( $mark, $stamp, $why, $rev ) {
			return ZEST_History_Row::aside( $r, $mark, $stamp, $why, $rev );
		} );
	}

	private static function true_as_of( string $k, string $id, int $at ): bool {
		return null !== self::change( $k, array( $id ), static function ( array $r ) use ( $at ) {
			return ZEST_History_Row::true_as_of( $r, $at );
		}, false );
	}

	/**
	 * One sealed item into the outbox. $asked: the stamp it was read for, when it was read by its id. $left: when it left the
	 * billing system at the latest, 0 for the answer to a change made just now. 1, 0 (what is there is the newer one), or null.
	 */
	private static function queue( string $k, array $e, string $asked = '', int $left = 0 ): ?int {
		$json = wp_json_encode( array( 'w' => $e['w'], 'p' => $e['p'], 'c' => $e['c'], 'm' => $e['m'], 'a' => $asked ) );
		if ( ! is_string( $json ) ) {
			return null;
		}
		$now = self::now();
		$n   = self::change( $k, array( $e['w']['fb_id'] ), static function ( array $r ) use ( $e, $json, $asked, $left, $now ) {
			$set = ZEST_History_Row::queue( $r, (int) $e['w']['grade'], (string) $e['w']['fb_updated'], $e['m'], $asked, $left, $now );
			return null === $set ? null : array( 'item' => $json ) + $set;
		} );
		if ( $n && null !== self::$box ) {
			self::$box++;   // at most one too many: it is a limit, not a count
		}
		return $n;
	}

	/** Items waiting in the outbox; as if it were full when that cannot be read, so nothing grows unseen. */
	private static function box(): int {
		if ( null === self::$box ) {
			$n         = self::number( 'SELECT COUNT(*) AS n FROM ' . self::table() . ' WHERE want = 2' );
			self::$box = $n ?? self::BOX_MAX;
		}
		return self::$box;
	}

	/**
	 * Every document is compared again. $gone: the store does not have them (it was replaced, or they are locked with another
	 * key). $drop: the waiting items are locked with a key that is not this site's any more: they go, and are made again. An estimate
	 * marked to be read is compared too (the walk that begins now reads it); an invoice's mark stays.
	 * (Each column is worked out only from columns that are set after it: MySQL reads the new value of one set before.)
	 */
	private static function forget_marks( bool $gone, bool $drop ): bool {
		$t         = self::table();
		self::$box = null;
		if ( $drop && null === self::put_sql( "UPDATE {$t} SET item = NULL, then_read = '', why = '', rev = rev + 1, ver = ver + 1, want = 0 WHERE want = 2" ) ) {
			return false;
		}
		return null !== self::put_sql( "UPDATE {$t} SET text_mark = '', doc_print = '', grade = -1, stamp = ''" . ( $gone ? ", sent_at = 0, has_lines = 0, codes = ''" : '' )
			. ", true_at = CASE WHEN kind = 'i' THEN 0 ELSE true_at END, item_stamp = CASE WHEN want = 2 THEN item_stamp ELSE '' END, why = CASE WHEN want = 2 THEN why ELSE '' END, ver = ver + 1"
			. ", want = CASE WHEN want = 3 OR ( want = 1 AND kind = 'e' ) THEN 0 ELSE want END WHERE 1 = 1" );
	}

	/** Off: what waits is not kept, only that it is to be read. */
	private static function empty_box(): void {
		if ( self::columns( self::table() ) ) {
			self::put_sql( 'UPDATE ' . self::table() . " SET item = NULL, text_mark = '', then_read = '', why = '', rev = rev + 1, ver = ver + 1, true_at = CASE WHEN kind = 'i' THEN 0 ELSE true_at END, want = 1 WHERE want = 2" );
		}
		self::$box = null;
	}

	/** SQL: a row's time has come (also one set while the server's clock was far ahead). */
	private static function due(): string {
		return '( due_at <= ' . self::now() . ' OR due_at > ' . ( self::now() + DAY_IN_SECONDS ) . ' )';
	}

	/** The keyed mark of a source's text as it came. Keyed because that text still has its gate codes in it, and four digits are soon found again from a plain hash. */
	private static function mark_of( $what ): string {
		if ( null === self::$mark_key ) {
			self::$mark_key = ZEST_Docs_Gate::derived_key( 'history-print' );
		}
		return hash_hmac( 'sha1', is_string( $what ) ? $what : (string) wp_json_encode( $what ), self::$mark_key );
	}
}
