<?php
/**
 * ZRP_Events -- every log and every undo keeps its history.
 *
 * One row of wp_zrp_events per change to a drop of yard signs, one of its signs, or a trailer log: when (UTC), who, which
 * log and sign, what (a short code), how (by hand, from a photo, by the person's answer to a question, by the system when
 * nobody is signed in) and the photo when there is one. Rows are only ever added, so an undo never erases that something was
 * logged: it is recorded beside what it undid.
 *
 * HOW. This request's own writes to the two tables are watched as they are sent. WordPress's "query" filter sees every query
 * this PHP request sends, and only this request's. Just before an UPDATE the rows it will change are read, with the columns
 * it sets; at the next query, while $wpdb still holds that write's own answers, an UPDATE that changed nothing is dropped
 * and an INSERT's new id is taken. When the unit of work ends (a run(), or the request) those rows are read again and every
 * change of a kept field becomes an event. Only columns this request set count, each as the person whose statement set it
 * (as_person(): a photo linked by someone else's request is its taker's). So whatever another request changes at the same
 * moment is that request's to record, and a write is recorded wherever in the app it was made.
 *
 * THE CALLER IS LEFT AS IT WAS. The watcher returns every query unchanged. Its own reads run inside the caller's
 * wpdb::query(), so what $wpdb says about the caller's last query, and the protected check_current_query, are given back.
 * A failure to record is written to the error log and never reaches the person.
 *
 * WHO SEES IT. The admin tier: on a log's card, and the logs undone in the last few days, so what an undo took off the list
 * stays findable. Never the shared device; the Privacy View account's own test tables are not watched at all.
 *
 * PHOTOS. When a sign, or its whole drop, is undone, the reading of its photo is told (zdz_see_taken_back), so whoever counts
 * what photos logged follows.
 *
 * NOT RECORDED, on purpose: a booking's pins one by one (each one placed is), a drop of signs "picked up" by itself (its
 * signs are), due days, answers about a home, the design, what is promoted, the words for a place.
 *
 * KNOWN: a write counts as sent from the moment it leaves the last "query" filter; its rows are read at the request's next
 * database call after that, so only a change another request makes in that instant could be taken for this one's. A "query"
 * filter another plugin adds at PHP_INT_MAX after this one runs after the seal.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Events {

	const DB          = '1.1.0';   // the schema that has wp_zrp_events
	const SHOW        = 12;        // a card's history: the newest this many
	const UNDONE_DAYS = 7;         // an undone log stays findable for the admin tier this long
	const UNDONE_MAX  = 20;        // and this many at most
	const READ_MAX    = 500;       // rows one UPDATE may change that are read before it

	/** A run inside a run (a route that calls another) is the outer one's. */
	private static $depth = 0;
	/** The outermost run's who and how: uid, via, media, relabel. Null: the request's own. */
	private static $ctx = null;
	/**
	 * This unit's rows, "p41" or "s7" => [ k, id, before, made, cols, own ]. before: the row before this unit's first
	 * statement on it, or as it was made (made: by whom); cols: each column this unit set after that, and whose statement
	 * last set it; own: the value it set, read at once.
	 */
	private static $rows = array();
	/** An INSERT into one of the two tables, sent; settled at the next query, or when the unit ends. */
	private static $pending = null;
	/** An UPDATE or DELETE of one of the two tables, sent: its rows before and the columns it sets; settled the same way. */
	private static $stmt = null;
	/** The watcher's own queries are not watched. */
	private static $busy = false;
	/** How many events the last run recorded: wrap() refreshes what it returns when there were some. */
	private static $last = 0;
	/** History already read for the admin tier, by viewer and log. Emptied when events are added. */
	private static $cache = array();
	/** Does $wpdb count the queries it sends? null: not learned yet in this request. */
	private static $counts = null;

	public static function t() { global $wpdb; return $wpdb->prefix . 'zrp_events'; }

	public static function create_tables() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( 'CREATE TABLE ' . self::t() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			act varchar(60) NOT NULL DEFAULT '',
			via varchar(8) NOT NULL DEFAULT 'hand',
			media_id bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY placement (placement_id, id),
			KEY at (at)
		) $c;" );
	}

	public static function boot() {
		add_action( 'zrp_create_tables', array( __CLASS__, 'create_tables' ) );
		add_filter( 'query', array( __CLASS__, 'observe' ), 1000 );         // late: the query as it will be sent
		add_filter( 'query', array( __CLASS__, 'sealed' ), PHP_INT_MAX );   // the write as it leaves every filter
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 1, 0 );        // a write outside any run is kept when the request ends
	}

	/** Recorded only with the schema in place, and never for the Privacy View account's own tables. */
	public static function ready() {
		return class_exists( 'ZRP_Mkt' ) && ! ZRP_Mkt::$pv && version_compare( (string) get_option( 'zrp_db_version', '0' ), self::DB, '>=' );
	}

	/* ------------------------------------------------------------------ who and how */

	/**
	 * A REST callback run inside run(). $via says how; "answer" takes the question's photo as the run's. $kind "seen" is the
	 * route that confirms or takes back what was read off a photo: with do=not its undos are recorded as what they are. What
	 * the callback returns is given back as it was, except that the admin tier's card and list in it carry the history just
	 * written.
	 */
	public static function wrap( $cb, $via = 'hand', $kind = '' ) {
		return function ( $req ) use ( $cb, $via, $kind ) {
			$uid   = (int) get_current_user_id();
			$not   = 'seen' === $kind && is_object( $req ) && 'not' === (string) $req->get_param( 'do' );
			$re    = $not ? array( 'back_to_booked' => 'it_wasnt', 'pickup_undone' => 'it_wasnt', 'sign_undone' => 'not_a_sign', 'undone' => 'not_a_sign' ) : array();
			$media = 'answer' === $via && is_object( $req ) ? self::ask_media( (int) $req->get_param( 'id' ), $uid ) : 0;
			$res   = self::run( function () use ( $cb, $req ) { return call_user_func( $cb, $req ); }, $uid, $via, $media, $re );
			return self::$last > 0 ? self::fresh( $res, $uid ) : $res;
		};
	}

	/** The photo a question of this person's is about (0 if none). */
	private static function ask_media( $id, $uid ) {
		global $wpdb;
		if ( $id <= 0 || ! class_exists( 'ZRP_See' ) || ! self::ready() ) {
			return 0;
		}
		self::$busy = true;
		try {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT media_id FROM ' . ZRP_See::t_ask() . ' WHERE id = %d AND user_id = %d', $id, $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_See::t_ask() ($wpdb->prefix plus a constant)
		} catch ( \Throwable $e ) {
			return 0;
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * Run $fn as $uid's, saying how it came: "hand" (a person's press), "photo" (the photo reader) or "answer" (their answer
	 * to a question), with that photo in $media. What $fn writes is recorded when it ends. Never changes what $fn returns or
	 * throws.
	 */
	public static function run( callable $fn, $uid, $via = 'hand', $media = 0, array $relabel = array() ) {
		if ( self::$depth > 0 ) {
			return $fn();
		}
		self::flush();   // what this request wrote before the run is its own
		self::$ctx = array(
			'uid'     => (int) $uid,
			'via'     => in_array( $via, array( 'hand', 'photo', 'answer' ), true ) ? $via : 'hand',
			'media'   => (int) $media,
			'relabel' => $relabel,
		);
		self::$depth++;
		try {
			return $fn();
		} finally {
			self::$depth--;
			self::$last = self::flush();
			self::$ctx  = null;
		}
	}

	/** Who the writes made inside $fn are by: the person whose photo or press it is, when that is not the run's. */
	public static function as_person( $uid, callable $fn ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return $fn();
		}
		$was       = self::$ctx;
		$base      = self::ctx();
		self::$ctx = array_merge( $base, array( 'uid' => $uid, 'via' => 'system' === $base['via'] ? 'hand' : $base['via'] ) );
		try {
			return $fn();
		} finally {
			self::$ctx = $was;
		}
	}

	/** The panel's part of the page's first answer, run and refreshed as a route's is. */
	public static function page( $uid, callable $fn ) {
		$res = self::run( $fn, $uid );
		return self::$last > 0 ? self::fresh( $res, (int) $uid ) : $res;
	}

	private static function ctx() {
		if ( is_array( self::$ctx ) ) {
			return self::$ctx;
		}
		$uid = function_exists( 'wp_get_current_user' ) ? (int) get_current_user_id() : 0;   // a query before the user is known
		return array( 'uid' => $uid, 'via' => $uid > 0 ? 'hand' : 'system', 'media' => 0, 'relabel' => array() );
	}

	private static function oops( $e ) {
		error_log( 'Route Planner: a log\'s history could not be kept (' . ( is_object( $e ) ? get_class( $e ) : (string) $e ) . ').' );
	}

	/* ------------------------------------------------------------------ watching this request's writes */

	/** WordPress's "query" filter. Never changes the query. */
	public static function observe( $sql ) {
		if ( self::$busy || ! is_string( $sql ) ) {
			return $sql;
		}
		$ours = ( false !== stripos( $sql, 'zrp_placements' ) || false !== stripos( $sql, 'zrp_signs' ) ) && preg_match( '/^\s*(?:UPDATE|INSERT|REPLACE|DELETE)\b/i', $sql );
		if ( ! $ours && null === self::$pending && null === self::$stmt ) {
			return $sql;
		}
		self::$busy = true;
		$keep       = self::keep();
		try {
			self::settle( $sql );   // the write sent just before this query: what it did
			if ( $ours && self::ready() ) {
				self::before( $sql );
			}
		} catch ( \Throwable $e ) {
			self::oops( $e );
		} finally {
			self::give_back( $keep );
			self::$busy = false;
		}
		return $sql;
	}

	/** Which of the two tables a write is to: "p", "s" or "". */
	private static function which( $table ) {
		global $wpdb;
		return array( $wpdb->prefix . 'zrp_placements' => 'p', $wpdb->prefix . 'zrp_signs' => 's' )[ $table ] ?? '';
	}

	private static function table( $k ) { return 'p' === $k ? ZRP_Mkt::t_place() : ZRP_Mkt::t_sign(); }

	/** Before a write: an UPDATE's or DELETE's rows as they are and the columns it sets; an INSERT noted. settle() learns what it did. */
	private static function before( $sql ) {
		global $wpdb;
		if ( preg_match( '/^\s*(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?[`"]?(\w+)[`"]?/i', $sql, $m ) ) {
			$k = self::which( $m[1] );
			if ( '' !== $k ) {
				self::abandoned();
				self::$pending = array( 'k' => $k, 'ctx' => self::ctx(), 'nq' => self::sent(), 'depth' => self::depth(), 'sealed' => false );
			}
			return;
		}
		if ( ! preg_match( '/^\s*(UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*|DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+)[`"]?(\w+)[`"]?/i', $sql, $m ) ) {
			return;
		}
		$k = self::which( $m[2] );
		if ( '' === $k ) {
			return;
		}
		$w = self::parts( $sql );
		if ( null === $w ) {
			self::oops( 'a write it could not read' );
			return;
		}
		self::abandoned();
		self::from_primary();
		$rows       = $wpdb->get_results( 'SELECT * FROM ' . self::table( $k ) . ' WHERE ' . $w['where'] . ( $w['limit'] ? '' : ' LIMIT ' . self::READ_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the WHERE of a statement WordPress is about to send, already prepared by its caller, read back word for word
		self::$stmt = array(
			'k'      => $k,
			'rows'   => is_array( $rows ) ? $rows : array(),
			'cols'   => 0 === stripos( ltrim( $sql ), 'DELETE' ) ? array() : $w['cols'],
			'ctx'    => self::ctx(),
			'nq'     => self::sent(),
			'depth'  => self::depth(),
			'sealed' => false,
		);
	}

	/**
	 * A new write of ours while one is still unsealed: that one's filters were left by a throw (WordPress leaves "query" on
	 * its list of running filters then, so a query at its own level may never come), and it was never sent.
	 */
	private static function abandoned() {
		if ( null !== self::$pending && empty( self::$pending['sealed'] ) ) {
			self::$pending = null;
		}
		if ( null !== self::$stmt && empty( self::$stmt['sealed'] ) ) {
			self::$stmt = null;
		}
	}

	private static function running() { return (array) ( $GLOBALS['wp_current_filter'] ?? array() ); }

	/** How deep in "query" filters this is: 1 at a statement's own filters, more for a query made inside them. */
	private static function depth() { return count( array_keys( self::running(), 'query', true ) ); }

	/**
	 * The last "query" filter. A write noted at observe() has been through every later filter now. Emptied, it is never
	 * sent. Otherwise the count of queries is taken here, so queries other filters made inside its own are not taken for it.
	 */
	public static function sealed( $sql ) {
		if ( self::$busy ) {
			return $sql;
		}
		self::$pending = self::seal( self::$pending, $sql );
		self::$stmt    = self::seal( self::$stmt, $sql );
		return $sql;
	}

	private static function seal( $w, $sql ) {
		if ( null === $w ) {
			return null;
		}
		$sends = is_string( $sql ) && '' !== $sql;
		if ( $w['sealed'] ) {
			if ( $sends ) {
				// held at this query's observe() (else it was settled there), so this query goes before the write: the write is
				// sent once the count moves past it
				$c       = self::sent();
				$w['nq'] = null === $c ? null : $c + 1;
			}
			return $w;
		}
		if ( self::depth() !== $w['depth'] ) {
			return $w;   // a query made inside its filters
		}
		if ( ! $sends ) {
			return null;
		}
		return array_merge( $w, array( 'nq' => self::sent(), 'sealed' => true, 'stack' => count( self::running() ) ) );
	}

	/**
	 * Has a sealed write not been sent yet? WordPress reads its table between its filters and the write, and may convert its
	 * text after that read; a query made inside a filter meanwhile is deeper in the running filters than the write was.
	 */
	private static function still_held( array $w, $sql ) {
		return count( self::running() ) > (int) ( $w['stack'] ?? PHP_INT_MAX )
			|| preg_match( '/^\s*(?:SHOW\s+FULL\s+COLUMNS\s+FROM\s+`?' . preg_quote( self::table( $w['k'] ), '/' ) . '`?(?:\s|$)|SELECT\s+CONVERT\s*\()/i', $sql );
	}

	/**
	 * The write sent just before, settled with $wpdb's answers about it (the next query has not cleared them yet). An UPDATE
	 * that changed nothing, one that failed, or one refused before it was sent records nothing. A kept UPDATE's rows are read
	 * at once, so what this request set is its own values whatever another sets later. An INSERT's id: WordPress's insert()
	 * zeroes insert_id before its next INSERT, so when it reads 0 after a row was made, LAST_INSERT_ID() on this connection
	 * says which; the row is read the moment it is made. $sql: the query now passing the filter, if any.
	 */
	private static function settle( $sql = null ) {
		global $wpdb;
		$insert = null !== self::$pending;
		$w      = $insert ? self::$pending : self::$stmt;
		if ( null === $w ) {
			return;
		}
		if ( empty( $w['sealed'] ) ) {
			if ( null === $sql || self::depth() > $w['depth'] ) {
				return;   // still in its own filters: wait
			}
			self::$pending = null;
			self::$stmt    = null;
			return;       // a query of its own level: its filters were left by a throw, and it was never sent
		}
		$err   = (string) ( $wpdb->last_error ?? '' );
		$moved = null === $w['nq'] || self::sent() !== $w['nq'];
		if ( ! $moved && is_string( $sql ) && '' === $err && self::still_held( $w, $sql ) ) {
			return;
		}
		$aff = property_exists( $wpdb, 'rows_affected' ) ? (int) $wpdb->rows_affected : -1;
		$iid = (int) $wpdb->insert_id;
		self::$pending = null;
		self::$stmt    = null;
		if ( '' !== $err || ( ! $moved && self::counts() ) || 0 === $aff ) {
			return;   // failed, never sent, or it changed nothing: nothing of it is this request's
		}
		if ( $insert ) {
			self::made( $w, $iid );
		} elseif ( $w['rows'] ) {
			self::changed( $w );
		}
	}

	/** An INSERT that made a row: the row, read the moment it was made. */
	private static function made( array $w, $id ) {
		global $wpdb;
		if ( $id <= 0 ) {
			self::from_primary();
			$id = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		}
		$key = $w['k'] . $id;
		$row = $id > 0 && ! isset( self::$rows[ $key ] ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( $w['k'] ) . ' WHERE id = %d', $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_Mkt
		if ( is_array( $row ) ) {
			self::$rows[ $key ] = array( 'k' => $w['k'], 'id' => $id, 'before' => $row, 'made' => $w['ctx'], 'cols' => array(), 'own' => array() );
		}
	}

	/** An UPDATE that changed rows: each row before it, and each column it set, by whom and to what. */
	private static function changed( array $w ) {
		$own = $w['cols'] ? self::rows_by_id( $w['k'], array_column( $w['rows'], 'id' ) ) : array();
		foreach ( $w['rows'] as $r ) {
			$id  = (int) $r['id'];
			$key = $w['k'] . $id;
			if ( ! isset( self::$rows[ $key ] ) ) {
				self::$rows[ $key ] = array( 'k' => $w['k'], 'id' => $id, 'before' => $r, 'made' => null, 'cols' => array(), 'own' => array() );
			}
			foreach ( $w['cols'] as $c ) {
				self::$rows[ $key ]['cols'][ $c ] = $w['ctx'];
				if ( isset( $own[ $id ] ) && array_key_exists( $c, $own[ $id ] ) ) {
					self::$rows[ $key ]['own'][ $c ] = $own[ $id ][ $c ];
				}
			}
		}
	}

	/** Rows of one of the two tables, by id. */
	private static function rows_by_id( $k, array $ids ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), 200 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( $k ) . ' WHERE id IN ( ' . self::places( $chunk ) . ' )', $chunk ), ARRAY_A ) as $a ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_Mkt; the IN list is only "%d" placeholders
				$out[ (int) $a['id'] ] = $a;
			}
		}
		return $out;
	}

	/** One "%d" per value, for an IN list. */
	private static function places( array $ids ) { return implode( ', ', array_fill( 0, count( $ids ), '%d' ) ); }

	/** Does $wpdb count the queries it sends? Learned once a request, with one read. */
	private static function counts() {
		global $wpdb;
		if ( null === self::$counts ) {
			$n = self::sent();
			$wpdb->get_var( 'SELECT 1' );
			self::$counts = null !== $n && self::sent() !== $n;
		}
		return self::$counts;
	}

	/** How many queries $wpdb has sent; null where it does not say. */
	private static function sent() {
		global $wpdb;
		return is_object( $wpdb ) && property_exists( $wpdb, 'num_queries' ) ? (int) $wpdb->num_queries : null;
	}

	/** A $wpdb that reads from replicas reads from the primary, from the watcher's first read on. */
	private static function from_primary() {
		global $wpdb;
		static $done = false;
		if ( ! $done && is_object( $wpdb ) && method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
		$done = true;
	}

	/**
	 * The end of the quoted text or the character at $i: where reading goes on after it, whether it was quoted, and how much
	 * deeper in brackets it leads. Pure.
	 */
	private static function step( $sql, $i ) {
		$c = $sql[ $i ];
		if ( "'" !== $c && '"' !== $c && '`' !== $c ) {
			return array( $i + 1, false, '(' === $c ? 1 : ( ')' === $c ? -1 : 0 ) );
		}
		for ( $n = strlen( $sql ), $j = $i + 1; $j < $n; $j++ ) {
			if ( '\\' === $sql[ $j ] ) {
				$j++;                                            // an escaped character, as WordPress escapes
			} elseif ( $sql[ $j ] === $c ) {
				if ( $j + 1 < $n && $sql[ $j + 1 ] === $c ) {
					$j++;                                        // a doubled quote
				} else {
					return array( $j + 1, true, 0 );
				}
			}
		}
		return array( $n + 1, true, 0 );                         // never closed
	}

	/**
	 * A single-table UPDATE's or DELETE's parts, found outside quoted text and brackets: its WHERE (limit: it has its own
	 * ORDER BY or LIMIT) and the columns its SET names. Null when it has none, or cannot be read. Pure.
	 */
	public static function parts( $sql ) {
		$n     = strlen( $sql );
		$lvl   = 0;
		$where = -1;
		$set   = -1;
		$limit = false;
		$commas = array();
		for ( $i = 0; $i < $n; ) {
			if ( 0 === $lvl && ( 0 === $i || ! preg_match( '/\w/', $sql[ $i - 1 ] ) ) ) {
				if ( preg_match( '/\GWHERE\b/i', $sql, $m, 0, $i ) ) {
					$where = $i;
					$limit = false;
				} elseif ( $set < 0 && $where < 0 && preg_match( '/\GSET\b/i', $sql, $m, 0, $i ) ) {
					$set = $i + 3;
				} elseif ( $where >= 0 && preg_match( '/\G(?:ORDER\s+BY|LIMIT)\b/i', $sql, $m, 0, $i ) ) {
					$limit = true;
				}
			}
			if ( 0 === $lvl && ',' === $sql[ $i ] && $set >= 0 && $where < 0 ) {
				$commas[] = $i;
			}
			list( $i, $quoted, $deeper ) = self::step( $sql, $i );
			$lvl += $deeper;
		}
		$w = $where >= 0 ? trim( substr( $sql, $where + 5 ) ) : '';
		if ( '' === $w || 0 !== $lvl || $i > $n ) {
			return null;
		}
		$cols = array();
		if ( $set >= 0 ) {
			$from = $set;
			foreach ( array_merge( $commas, array( $where ) ) as $to ) {
				if ( preg_match( '/^\s*[`"]?(\w+)[`"]?\s*=/', substr( $sql, $from, $to - $from ), $m ) ) {
					$cols[] = strtolower( $m[1] );
				}
				$from = $to + 1;
			}
		}
		return array( 'where' => $w, 'limit' => $limit, 'cols' => $cols );
	}

	/** $wpdb's answers about the caller's last query, kept for the caller across the watcher's own. */
	private static function keep() {
		global $wpdb;
		$k = array();
		foreach ( array( 'insert_id', 'rows_affected', 'last_error', 'num_rows', 'last_result', 'last_query' ) as $p ) {
			try {
				if ( is_object( $wpdb ) && property_exists( $wpdb, $p ) ) {
					$k[ $p ] = $wpdb->$p;
				}
			} catch ( \Throwable $e ) {
				continue;   // a $wpdb of the site's own that does not let it be read: nothing to give back
			}
		}
		try {
			if ( is_object( $wpdb ) && property_exists( $wpdb, 'check_current_query' ) ) {
				$k["\0check"] = (bool) $wpdb->check_current_query;   // protected; WordPress's own class lets it be read
			}
		} catch ( \Throwable $e ) {
			unset( $k["\0check"] );
		}
		return $k;
	}

	private static function give_back( array $k ) {
		global $wpdb;
		foreach ( $k as $p => $v ) {
			try {
				if ( "\0check" === $p ) {
					// WordPress refuses to have this one set from outside; a closure in the class's own scope puts it back, so the
					// caller's query is checked, or not, as WordPress meant
					$set = @\Closure::bind( function ( $v ) { $this->check_current_query = $v; }, $wpdb, get_class( $wpdb ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- binding to a built-in class warns and answers null
					if ( $set ) {
						$set( $v );
					}
				} else {
					$wpdb->$p = $v;
				}
			} catch ( \Throwable $e ) {
				self::oops( $e );
			}
		}
	}

	/* ------------------------------------------------------------------ recording */

	/** Ends a unit of work: what it wrote, read again, becomes events. Answers how many. */
	public static function flush() {
		if ( self::$busy ) {
			return 0;
		}
		if ( ! self::$rows && null === self::$pending && null === self::$stmt ) {
			return 0;
		}
		self::$busy = true;
		$keep       = self::keep();
		$n          = 0;
		try {
			self::settle();
			$rows       = self::$rows;
			self::$rows = array();
			if ( $rows && self::ready() ) {
				$n = self::record( $rows );
			}
		} catch ( \Throwable $e ) {
			self::oops( $e );
		} finally {
			self::give_back( $keep );
			self::$busy = false;
		}
		if ( $n > 0 ) {
			self::$cache = array();
		}
		return $n;
	}

	/**
	 * Who changed what on one row: [ ctx, before, after ] for each person. A row made here is first what it was made as, by its
	 * maker; then each column is the person's whose statement last set it, at the value it set, and only the columns this
	 * request set count. A row made and taken back in the same unit was never a log: no history.
	 */
	private static function shares( array $r, array $now ) {
		$out = array();
		if ( null !== $r['made'] ) {
			if ( 'undone' === (string) ( $r['own']['state'] ?? $r['before']['state'] ) ) {
				return array();
			}
			$out[] = array( $r['made'], null, $r['before'] );
		}
		$by = array();
		foreach ( $r['cols'] as $col => $ctx ) {
			$k = (int) $ctx['uid'] . '|' . $ctx['via'] . '|' . (int) $ctx['media'] . '|' . implode( ',', array_keys( (array) $ctx['relabel'] ) );
			$by[ $k ]['ctx']   = $ctx;
			$by[ $k ]['after'] = $by[ $k ]['after'] ?? $r['before'];
			if ( array_key_exists( $col, $r['own'] ) ) {
				$by[ $k ]['after'][ $col ] = $r['own'][ $col ];
			} elseif ( array_key_exists( $col, $now ) ) {
				$by[ $k ]['after'][ $col ] = $now[ $col ];
			}
		}
		foreach ( $by as $g ) {
			$out[] = array( $g['ctx'], $r['before'], $g['after'] );
		}
		return $out;
	}

	private static function record( array $rows ) {
		global $wpdb;
		$after = array();
		foreach ( array( 'p', 's' ) as $k ) {
			$after[ $k ] = self::rows_by_id( $k, array_column( array_filter( $rows, function ( $r ) use ( $k ) { return $k === $r['k']; } ), 'id' ) );
		}
		$events = array();
		$tell   = array();   // photos whose sign was taken back
		$off    = array();   // drops of signs taken off: their signs' photos are told too
		foreach ( $rows as $r ) {
			$now = $after[ $r['k'] ][ $r['id'] ] ?? null;
			if ( ! $now ) {
				continue;
			}
			$place = 'p' === $r['k'];
			foreach ( self::shares( $r, $now ) as $x ) {
				list( $ctx, $was, $is ) = $x;
				foreach ( $place ? self::place_acts( $was, $is ) : self::sign_acts( $was, $is ) as $a ) {
					$act      = (string) ( $ctx['relabel'][ $a[0] ] ?? $a[0] );
					$media    = (int) $a[1] ?: ( in_array( $ctx['via'], array( 'photo', 'answer' ), true ) ? (int) $ctx['media'] : 0 );
					$events[] = array(
						'user_id'      => (int) $ctx['uid'],
						'placement_id' => $place ? (int) $r['id'] : (int) $now['placement_id'],
						'sign_id'      => $place ? 0 : (int) $r['id'],
						'act'          => substr( $act, 0, 60 ),
						'via'          => (string) $ctx['via'],
						'media_id'     => $media,
					);
					if ( ! $place && 'sign_undone' === $act ) {
						$tell[] = (int) $is['media_id'];
					}
				}
				if ( $place && 'signs' === (string) $now['kind'] && $was && 'undone' !== (string) $was['state'] && 'undone' === (string) $is['state'] ) {
					$off[] = (int) $r['id'];
				}
			}
		}
		foreach ( array_chunk( $off, 200 ) as $chunk ) {
			$tell = array_merge( $tell, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT media_id FROM ' . ZRP_Mkt::t_sign() . " WHERE media_id > 0 AND state IN ( 'out', 'back', 'missing' ) AND placement_id IN ( " . self::places( $chunk ) . ' )', $chunk ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_Mkt; the IN list is only "%d" placeholders
		}
		$at = ZRP_Mkt::utc();
		foreach ( $events as $e ) {
			$wpdb->insert( self::t(), array( 'at' => $at ) + $e );
		}
		foreach ( array_unique( array_filter( $tell ) ) as $mid ) {
			do_action( 'zdz_see_taken_back', $mid );
		}
		return count( $events );
	}

	/** What changed on a drop or a trailer log: a list of [ code, photo ]. $was null: it was made. Pure. */
	public static function place_acts( $was, array $r ) {
		$state = (string) $r['state'];
		$trail = 'trailer' === (string) $r['kind'];
		if ( ! $was ) {
			return 'out' === $state ? array( array( 'logged', (int) $r['start_media'] ) ) : ( 'planned' === $state ? array( array( 'booked', 0 ) ) : array() );
		}
		$out  = array();
		$from = (string) $was['state'];
		if ( $from !== $state ) {
			if ( 'planned' === $from && 'out' === $state ) {
				$out[] = $trail ? array( 'dropped_off', (int) $r['start_media'] ) : array( 'started', 0 );
			} elseif ( 'out' === $from && 'planned' === $state ) {
				$out[] = array( 'back_to_booked', 0 );
			} elseif ( 'undone' === $state ) {
				$out[] = array( empty( $was['cancelled_at'] ) && ! empty( $r['cancelled_at'] ) ? 'called_off' : 'undone', 0 );
			} elseif ( $trail && 'back' === $state ) {
				$out[] = array( 'picked_up', (int) $r['end_media'] );
			} elseif ( $trail && 'back' === $from && 'out' === $state ) {
				$out[] = array( 'pickup_undone', 0 );
			}
		}
		if ( 'back' !== $state && empty( $was['end_logged_at'] ) && ! empty( $r['end_logged_at'] ) ) {
			$out[] = array( 'pickup_pressed', 0 );
		}
		if ( (int) $r['start_media'] > 0 && (int) $was['start_media'] !== (int) $r['start_media'] && 'planned' !== $from ) {
			$out[] = array( 'photo', (int) $r['start_media'] );
		}
		if ( 'back' !== $state && (int) $r['end_media'] > 0 && (int) $was['end_media'] !== (int) $r['end_media'] ) {
			$out[] = array( 'pickup_photo', (int) $r['end_media'] );
		}
		foreach ( array( 'see_start', 'see_end' ) as $f ) {
			if ( 1 === (int) $was[ $f ] && 2 === (int) $r[ $f ] ) {
				$out[] = array( 'confirmed', 0 );
			}
		}
		if ( $trail && (string) $was['trailer'] !== (string) $r['trailer'] && '' !== (string) $r['trailer'] ) {
			$out[] = array( 'trailer:' . $r['trailer'], 0 );
		}
		return $out;
	}

	/** What changed on a sign: a list of [ code, photo ]. A booked pin made is not recorded; each one placed is. Pure. */
	public static function sign_acts( $was, array $r ) {
		$state = (string) $r['state'];
		if ( ! $was ) {
			return 'out' === $state ? array( array( 'sign_logged', (int) $r['media_id'] ) ) : array();
		}
		$out    = array();
		$from   = (string) $was['state'];
		$placed = 'out' === $state && in_array( $from, array( 'planned', 'undone' ), true );
		if ( $from !== $state ) {
			if ( $placed ) {
				$out[] = array( 'sign_placed', (int) $r['media_id'] );
			} elseif ( 'back' === $state ) {
				$out[] = array( 'sign_picked_up', 0 );
			} elseif ( 'missing' === $state ) {
				$out[] = array( 'sign_missing', 0 );
			} elseif ( 'out' === $state ) {
				$out[] = array( 'sign_put_back', 0 );
			} elseif ( 'planned' !== $from ) {   // undone; or a booked pin that waits for its sign again
				$not   = (int) $r['see_media'] > 0 && (int) $was['see_media'] !== (int) $r['see_media'];
				$out[] = array( $not ? 'not_a_sign' : 'sign_undone', (int) ( $not ? $r['see_media'] : $was['media_id'] ) );
			}
		} elseif ( (int) $was['media_id'] > 0 && 0 === (int) $r['media_id'] ) {
			$out[] = array( 'sign_photo_off', (int) $was['media_id'] );
		}
		if ( 'undone' !== $state && (int) $r['media_id'] > 0 && (int) $was['media_id'] !== (int) $r['media_id'] && ! $placed ) {
			$out[] = array( 'sign_photo', (int) $r['media_id'] );
		}
		if ( 1 === (int) $was['see'] && 2 === (int) $r['see'] ) {
			$out[] = array( 'sign_confirmed', 0 );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ what the admin tier sees */

	/** An event's words. $n: the sign's number, 0 for the log itself. $trailers: names by key. */
	private static function say( $act, $sign, $n, array $trailers ) {
		if ( 0 === strpos( $act, 'trailer:' ) ) {
			/* translators: %s: a trailer's name */
			return sprintf( __( 'Trailer changed to %s', 'zorderz' ), $trailers[ substr( $act, 8 ) ]['name'] ?? __( 'another trailer', 'zorderz' ) );
		}
		if ( $sign ) {
			$words = array(
				/* translators: %s: "Sign 3" */
				'sign_logged'    => __( '%s logged', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_placed'    => __( '%s placed', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_picked_up' => __( '%s picked up', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_missing'   => __( '%s reported missing', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_put_back'  => __( '%s back out (undone)', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_undone'    => __( '%s undone', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_photo'     => __( '%s photo added', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_photo_off' => __( '%s photo taken off again', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'sign_confirmed' => __( '%s confirmed', 'zorderz' ),
				/* translators: %s: "Sign 3" */
				'not_a_sign'     => __( '%s taken off: not a sign', 'zorderz' ),
			);
			/* translators: %d: the sign's number in its drop */
			$which = $n > 0 ? sprintf( __( 'Sign %d', 'zorderz' ), $n ) : __( 'Sign', 'zorderz' );
			return isset( $words[ $act ] ) ? sprintf( $words[ $act ], $which ) : $which . ': ' . $act;
		}
		$words = array(
			'logged'         => __( 'Logged', 'zorderz' ),
			'booked'         => __( 'Booked', 'zorderz' ),
			'dropped_off'    => __( 'Dropped off', 'zorderz' ),
			'started'        => __( 'Started', 'zorderz' ),
			'back_to_booked' => __( 'Undone: back to booked', 'zorderz' ),
			'it_wasnt'       => __( 'It wasn\'t: taken back', 'zorderz' ),
			'picked_up'      => __( 'Picked up', 'zorderz' ),
			'pickup_undone'  => __( 'Pick-up undone', 'zorderz' ),
			'pickup_pressed' => __( 'Pick up pressed', 'zorderz' ),
			'called_off'     => __( 'Called off', 'zorderz' ),
			'undone'         => __( 'Undone', 'zorderz' ),
			'photo'          => __( 'Photo added', 'zorderz' ),
			'pickup_photo'   => __( 'Pick-up photo added', 'zorderz' ),
			'confirmed'      => __( 'Confirmed', 'zorderz' ),
			'not_a_sign'     => __( 'Taken off: not a sign', 'zorderz' ),
		);
		return $words[ $act ] ?? $act;
	}

	/** Read the history of these logs for the admin tier in two queries, so a list of many cards costs no more than one. */
	public static function preload( array $ids, $viewer ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids || ! self::ready() || ! ZRP_Mkt::is_admin( (int) $viewer ) ) {
			return;
		}
		$by   = array_fill_keys( $ids, array() );
		$sids = array();
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, at, user_id, placement_id, sign_id, act, via FROM ' . self::t() . ' WHERE placement_id IN ( ' . self::places( $chunk ) . ' ) ORDER BY id DESC', $chunk ), ARRAY_A ) as $e ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t(); the IN list is only "%d" placeholders
				$pid = (int) $e['placement_id'];
				if ( isset( $by[ $pid ] ) && count( $by[ $pid ] ) < self::SHOW ) {
					$by[ $pid ][]                 = $e;
					$sids[ (int) $e['sign_id'] ] = 0;
				}
			}
		}
		unset( $sids[0] );
		foreach ( array_chunk( array_keys( $sids ), 200 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, n FROM ' . ZRP_Mkt::t_sign() . ' WHERE id IN ( ' . self::places( $chunk ) . ' )', $chunk ), ARRAY_A ) as $s ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_Mkt; the IN list is only "%d" placeholders
				$sids[ (int) $s['id'] ] = (int) $s['n'];
			}
		}
		$trailers = ZRP_Mkt::trailers();
		$who      = array();
		/* translators: said after what was done: how it came */
		$how = array( 'photo' => __( '(from a photo)', 'zorderz' ), 'answer' => __( '(their answer)', 'zorderz' ), 'system' => __( '(by the system)', 'zorderz' ) );
		foreach ( $by as $pid => $list ) {
			$out = array();
			foreach ( $list as $e ) {
				$u         = (int) $e['user_id'];
				$who[ $u ] = $who[ $u ] ?? ZRP_Mkt::initials( $u );
				$sid       = (int) $e['sign_id'];
				$out[]     = array(
					'when' => ZRP_Mkt::words( ZRP_Mkt::ts( $e['at'] ) ),
					'what' => trim( self::say( (string) $e['act'], $sid > 0, $sids[ $sid ] ?? 0, $trailers ) . ' ' . ( $how[ $e['via'] ] ?? '' ) ),
					'who'  => $who[ $u ],
					'via'  => (string) $e['via'],
				);
			}
			self::$cache[ (int) $viewer . ':' . $pid ] = $out;
		}
	}

	/** A log's history for its card, newest first: [ when, what, who, via ]. Only for the admin tier. */
	public static function lines( $pid, $viewer ) {
		$pid = (int) $pid;
		$key = (int) $viewer . ':' . $pid;
		if ( $pid <= 0 || ! self::ready() || ! ZRP_Mkt::is_admin( (int) $viewer ) ) {
			return array();
		}
		if ( ! array_key_exists( $key, self::$cache ) ) {
			self::preload( array( $pid ), $viewer );
		}
		return self::$cache[ $key ] ?? array();
	}

	/**
	 * Logs someone undid in the last UNDONE_DAYS, for the admin tier, newest first. Only logs whose undo is in their history:
	 * a second tap taken back as if never made was never a log anyone undid. who logged it, by who undid it, by_self when that
	 * is the same person (told apart by user, not by initials), more when there are more than UNDONE_MAX.
	 */
	public static function undone_list( $viewer ) {
		global $wpdb;
		if ( ! self::ready() || ! ZRP_Mkt::is_admin( (int) $viewer ) ) {
			return array( 'items' => array(), 'more' => false );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from t() and ZRP_Mkt; every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT e.placement_id AS id, e.user_id AS by_id, e.at AS at, p.kind AS kind, p.trailer AS trailer, p.user_id AS user_id FROM ' . self::t() . ' e JOIN ' . ZRP_Mkt::t_place() . " p ON p.id = e.placement_id
			WHERE e.sign_id = 0 AND e.act IN ( 'undone', 'called_off', 'not_a_sign' ) AND e.at >= %s AND p.state = 'undone' ORDER BY e.id DESC LIMIT %d",
			ZRP_Mkt::utc( ZRP_Mkt::now() - self::UNDONE_DAYS * 86400 ),
			self::UNDONE_MAX * 2 + 1
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$seen = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$seen[ (int) $r['id'] ] = $seen[ (int) $r['id'] ] ?? $r;
		}
		$more = count( $seen ) > self::UNDONE_MAX;
		$seen = array_slice( $seen, 0, self::UNDONE_MAX, true );
		self::preload( array_keys( $seen ), $viewer );
		$all = ZRP_Mkt::trailers();
		$out = array();
		foreach ( $seen as $id => $r ) {
			$by    = (int) $r['by_id'];
			$out[] = array(
				'id'      => (int) $id,
				'title'   => 'trailer' === (string) $r['kind'] ? (string) ( $all[ $r['trailer'] ]['name'] ?? __( 'Trailer', 'zorderz' ) ) : __( 'Yard signs', 'zorderz' ),
				'who'     => ZRP_Mkt::initials( (int) $r['user_id'] ),
				'by'      => $by > 0 ? ( ZRP_Mkt::initials( $by ) ?: __( 'someone', 'zorderz' ) ) : __( 'the system', 'zorderz' ),
				'by_self' => $by > 0 && $by === (int) $r['user_id'],
				'when'    => ZRP_Mkt::words( ZRP_Mkt::ts( $r['at'] ) ),
				'history' => self::lines( (int) $id, $viewer ),
			);
		}
		return array( 'items' => $out, 'more' => $more );
	}

	/**
	 * What a wrapped route returns, for the admin tier, with the history it just wrote: the card (item), the list (items, or
	 * list => items) and the week's undone logs (undone, undone_more). Anything else as it was.
	 */
	private static function fresh( $res, $uid ) {
		if ( ! self::ready() || ! ZRP_Mkt::is_admin( (int) $uid ) ) {
			return $res;
		}
		$obj = is_object( $res ) && method_exists( $res, 'get_data' ) && method_exists( $res, 'set_data' );
		$d   = $obj ? $res->get_data() : $res;
		if ( ! is_array( $d ) ) {
			return $res;
		}
		$one  = function ( $it ) use ( $uid ) {
			if ( is_array( $it ) && isset( $it['id'] ) ) {
				unset( $it['history'] );
				$h  = self::lines( (int) $it['id'], $uid );
				$it = $h ? $it + array( 'history' => $h ) : $it;
			}
			return $it;
		};
		$many = function ( $items ) use ( $one, $uid ) {
			if ( ! is_array( $items ) ) {
				return $items;
			}
			self::preload( array_column( array_filter( $items, 'is_array' ), 'id' ), $uid );
			return array_map( $one, $items );
		};
		$u = self::undone_list( $uid );
		if ( isset( $d['item'] ) ) {
			$d['item'] = $one( $d['item'] );
		}
		if ( isset( $d['items'] ) ) {
			$d['items'] = $many( $d['items'] );
		}
		if ( isset( $d['list']['items'] ) && is_array( $d['list'] ) ) {
			$d['list'] = array_merge( $d['list'], array( 'items' => $many( $d['list']['items'] ), 'undone' => $u['items'], 'undone_more' => $u['more'] ) );
		}
		$d['undone']      = $u['items'];
		$d['undone_more'] = $u['more'];
		if ( ! $obj ) {
			return $d;
		}
		$res->set_data( $d );
		return $res;
	}
}
