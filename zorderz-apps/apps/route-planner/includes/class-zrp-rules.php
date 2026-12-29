<?php
/**
 * ZRP_Rules -- what each town's own rules say about leaving a trailer that carries a sign on its streets.
 *
 * One row per place on the business's list (zrp_trailer_jurisdictions(): the code the region's road map gives each side of
 * a street). While an administrator lets it (READ_SETTING, off until then), the first search that meets a place with no row
 * queues ONE reading of that place's own published rules, run in the background through the platform's Ai router:
 *
 *   1  web      a short question naming the place and the kinds of rule that decide this. Text and the pages it came from.
 *   2  extract  that text, with its numbered pages, into a fixed shape.
 *   3  check    here, never by a model: an answer keeps its section only when the reading's own text has it, and its page
 *               only when the search returned it AND it is official (a government host, a publisher of codes, or a site the
 *               business named). An answer that would PERMIT without both is Unclear. One that would RESTRICT is kept, and
 *               only ever makes the rule stricter. "No rule found" needs the chapters searched and an official page. Two
 *               pages that disagree are Unclear.
 *
 * NOTHING HERE IS LEGAL ADVICE, and no words say that something is legal. "Not clear" and "not read yet" are real answers:
 * neither is ever treated as allowed. Every answer is shown with its section, the official page it is on, who read it and on
 * what day, so anyone can check it. The admin tier may confirm a reading or write its own; a person's word stands until a later
 * reading says something else, and then the place is Unclear until a person settles it.
 *
 * A row is read again after `trailer_reread_days` (sooner when the reading said the rules changed lately), and when someone
 * presses Read again. Each reading is capped (`trailer_rules_cap_usd`), inside the router's own caps and monthly budget.
 *
 * Every call is late bound (static::), so another question about the same places reads, keeps, retries and corrects its own
 * answers with this same machinery: extend the class, give it its own table, hooks and switches, and call boot() on it.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Rules {

	const HOOK          = 'zrp_trailer_read_rules';
	const AHEAD_HOOK    = 'zrp_trailer_rules_ahead';
	const AHEAD_LOG     = 'zrp_rules_ahead_log';
	const READ_SETTING  = 'trailer_read_rules';    // lets the Ai read places' rules at all
	const AHEAD_SETTING = 'trailer_read_ahead';    // reads every place on the list ahead of time, one at a time
	const AGAIN_KEY     = 'zrp_reread_';
	const CALLER        = 'route-planner';         // this app, as the Ai router knows it

	const STALE_S         = 900;       // a reading still under way after 15 minutes died with its request
	const AMENDED_DAYS    = 30;        // the reading said the rules changed lately: read again sooner
	const RETRY_AFTER     = array( 1 => 3600, 2 => 21600, 3 => 86400 );   // a failed reading, by tries; after the fourth only Read again
	const AGAIN_S         = 3600;      // Read again: the admin tier once an hour per place
	const AGAIN_STAFF_S   = 86400;     // anyone else once a day per place
	const AGAIN_STAFF_DAY = 5;         // and five a day in all
	const AHEAD_MAX_PAUSE_S = 86400;   // after failures in a row reading ahead waits 1 h, 2 h, 4 h ... at most this long
	const AHEAD_WINDOW_S  = 2592000;   // reading ahead starts at most one reading per place in any 30 days, retries counted

	const DEFAULT_CORNER_FT = 50;      // kept clear of a corner until a row says more
	const DEFAULT_STAY_H    = 48;      // the longest stay where no limit is found
	const DEFAULT_NIGHT     = array( 22, 6 );   // "not overnight", where the rules give no hours
	const LB_KG             = 0.45359237;

	const QUOTE_WORDS = 14;
	const VERDICTS    = array( 'allowed', 'not_allowed', 'no_ban_found', 'unclear' );
	const SIMPLE      = array( 'allowed', 'not_allowed', 'unclear' );
	const OVERNIGHT   = array( 'allowed', 'not_allowed', 'none_found', 'unclear' );

	/**
	 * The router's refusals of the first call, made before anything is sent or spent. Such a reading learned nothing about the
	 * place and cost nothing, so it uses up none of the place's tries and is not counted against reading ahead. Anything after
	 * the first call was sent counts, "not reachable" included: it may have been paid for.
	 */
	const FREE_REFUSALS = array( 'zdz_llm_role', 'zdz_llm_caller', 'zdz_llm_kiosk', 'zdz_llm_primary_only', 'zdz_llm_model', 'zdz_llm_terms', 'zdz_llm_prices', 'zdz_llm_web', 'zdz_llm_coder', 'zdz_llm_budget', 'zdz_llm_ledger', 'zdz_llm_month', 'zdz_llm_time' );

	/** Who publishes towns' rules for them. A place's own list (hosts) and the filter `zrp_trailer_code_hosts` add more. */
	const CODE_HOSTS = array( 'municode.com', 'codepublishing.com', 'amlegal.com', 'ecode360.com', 'sterlingcodifiers.com', 'generalcode.com' );

	/* ------------------------------------------------------------------ install */

	public static function t() { global $wpdb; return $wpdb->prefix . 'zrp_trailer_rules'; }

	public static function create_tables() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( 'CREATE TABLE ' . static::t() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			jur varchar(16) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'queued',
			ai longtext NULL,
			ai_at datetime NULL,
			person longtext NULL,
			person_at datetime NULL,
			person_by bigint(20) unsigned NOT NULL DEFAULT 0,
			conflict tinyint(1) NOT NULL DEFAULT 0,
			error varchar(200) NOT NULL DEFAULT '',
			queued_at datetime NULL,
			started_at datetime NULL,
			asked_at datetime NULL,
			tries int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY jur (jur)
		) $c;" );
	}

	/** Everything the class it is called on needs: its table, its reading, its reading ahead. */
	public static function boot() {
		$me = static::class;
		add_action( 'zrp_create_tables', array( $me, 'create_tables' ) );
		add_action( static::HOOK, array( $me, 'run' ), 10, 1 );
		add_action( static::AHEAD_HOOK, array( $me, 'ahead' ), 10, 0 );
		add_action( 'init', array( $me, 'ensure_ahead_cron' ), 10, 0 );
		add_action( 'zrp_deactivate', array( $me, 'clear_cron' ), 10, 0 );
		if ( self::class === $me ) {
			add_action( 'zrp_rest_routes', array( $me, 'routes' ) );
		}
	}

	public static function clear_cron() { wp_clear_scheduled_hook( static::AHEAD_HOOK ); }

	public static function now() { return gmdate( 'Y-m-d H:i:s', time() ); }

	protected static function ago( $utc ) { return $utc ? time() - (int) strtotime( $utc . ' UTC' ) : PHP_INT_MAX; }

	protected static function setting( $key, $default ) {
		$s = function_exists( 'zrp_get_settings' ) ? zrp_get_settings() : array();
		return $s[ $key ] ?? $default;
	}

	/* ------------------------------------------------------------------ the places */

	public static function jurisdictions() { return zrp_trailer_jurisdictions(); }

	public static function name_of( $jur ) {
		$j = static::jurisdictions();
		return isset( $j[ $jur ] ) ? $j[ $jur ]['name'] : (string) $jur;
	}

	/** Words as places are compared: small letters and digits, accents and punctuation gone. */
	protected static function plain( $s ) {
		$s = function_exists( 'remove_accents' ) ? remove_accents( (string) $s ) : (string) $s;
		return trim( (string) preg_replace( '/[^\pL\pN]+/u', ' ', mb_strtolower( $s ) ) );
	}

	/** The place a search names ("Exampleton", "in Old Town", "Exampleton, ST"): its own name or a neighbourhood of it, the longest first; ''. */
	public static function jur_of_place( $text ) {
		$t = self::plain( $text );
		if ( '' === $t || preg_match( '/^\d+$/', $t ) ) {
			return '';
		}
		$names = array();
		foreach ( static::jurisdictions() as $code => $j ) {
			$names += array( self::plain( $j['name'] ) => $code );
		}
		foreach ( zrp_trailer_places() as $n => $code ) {
			$names += array( self::plain( $n ) => $code );
		}
		uksort( $names, function ( $a, $b ) { return mb_strlen( (string) $b ) - mb_strlen( (string) $a ) ?: strcmp( (string) $a, (string) $b ); } );
		foreach ( $names as $n => $code ) {
			if ( '' !== (string) $n && false !== mb_strpos( ' ' . $t . ' ', ' ' . $n . ' ' ) ) {
				return (string) $code;
			}
		}
		return '';
	}

	/** Start reading every place named that is not read (or is due again); answer each one's rule as the page shows it. A code that is on no list is left out. */
	public static function early( array $jurs ) {
		$out = array();
		foreach ( array_unique( array_filter( array_map( 'strtoupper', array_map( 'strval', $jurs ) ), 'strlen' ) ) as $j ) {
			if ( isset( static::jurisdictions()[ $j ] ) ) {
				static::ensure( $j );
				$out[ $j ] = static::out( static::effective( $j ) );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ may the Ai read */

	/** Has an administrator let the Ai read places' rules? */
	public static function reading_on() { return ! empty( static::setting( static::READ_SETTING, 0 ) ); }

	/** The platform's Ai router is there and knows this app. */
	public static function router_ready() {
		return class_exists( 'ZDZ_Core_LLM' ) && defined( 'ZDZ_Core_LLM::CALLERS' ) && isset( ZDZ_Core_LLM::CALLERS[ static::CALLER ] );
	}

	/** Why no reading can run now, in words for whoever sets the site up; '' when one can. */
	public static function why_not() {
		if ( ! static::reading_on() ) {
			return __( 'The Ai is not set to read places\' rules.', 'zorderz' );
		}
		if ( ! static::router_ready() ) {
			return __( 'The Ai is not on this site.', 'zorderz' );
		}
		$web = ZDZ_Core_LLM::role( 'web' );
		if ( '' === (string) ( $web['model'] ?? '' ) ) {
			return __( 'No Ai model that can search the web is set yet (Zorderz → Ai usage).', 'zorderz' );
		}
		return empty( ZDZ_Core_LLM::budgets()['set'] ) ? __( 'No monthly Ai budget is set yet (Zorderz → Ai usage).', 'zorderz' ) : '';
	}

	public static function may_read() { return '' === static::why_not(); }

	/* ------------------------------------------------------------------ asking for a reading */

	public static function row( $jur ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . static::t() . ' WHERE jur = %s', (string) $jur ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t() ($wpdb->prefix and a fixed name); the value is a placeholder
		return is_array( $r ) ? $r : null;
	}

	/** A place's first row. IGNORE: a second request at the same moment is a quiet no-op, not a database error. How many rows were made. */
	protected static function add( $jur, $status ) {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . static::t() . ' (jur, status, queued_at) VALUES (%s, %s, %s)', (string) $jur, $status, static::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t() ($wpdb->prefix and a fixed name); values are placeholders
	}

	/**
	 * A place's row changed, only while it still stands as $where says: how many rows changed. $set and $where are fixed text
	 * with a placeholder for each of their values.
	 */
	protected static function put( $jur, $set, array $values, $where, array $more = array() ) {
		global $wpdb;
		$values[] = (string) $jur;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . static::t() . " SET $set WHERE jur = %s AND $where", array_merge( $values, $more ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from t(); $set and $where are fixed text written in this class, and every value is a placeholder
	}

	protected static function json( $s ) {
		$j = is_string( $s ) && '' !== $s ? json_decode( $s, true ) : null;
		return is_array( $j ) ? $j : null;
	}

	/**
	 * A lookup of a place: queue its reading when it has no row, when its row is due to be read again, or when its last reading
	 * failed long enough ago. One reading at a time: a row already queued or being read is left alone. Returns the row's status
	 * after the call ('not_read' for a place with none while no reading can run, 'unknown' for a code on no list).
	 */
	public static function ensure( $jur ) {
		$jur = strtoupper( (string) $jur );
		if ( ! isset( static::jurisdictions()[ $jur ] ) ) {
			return 'unknown';
		}
		$r = static::row( $jur );
		if ( ! static::may_read() ) {
			return $r && ! in_array( $r['status'], array( 'queued', 'reading' ), true ) ? (string) $r['status'] : 'not_read';
		}
		if ( ! $r ) {
			if ( static::add( $jur, 'queued' ) ) {
				static::schedule( $jur );
				return 'queued';
			}
			$r = static::row( $jur );   // another request made it first
			return $r ? (string) $r['status'] : 'queued';
		}
		$st = (string) $r['status'];
		if ( 'reading' === $st && static::ago( $r['started_at'] ) > static::STALE_S ) {
			// it died with its request. Only a row still as it was seen is marked failed: a late finish wins
			$dead = __( 'The reading stopped before it finished.', 'zorderz' );
			$n    = $r['started_at'] ? static::put( $jur, "status = 'failed', error = %s", array( $dead ), "status = 'reading' AND started_at = %s", array( $r['started_at'] ) )
				: static::put( $jur, "status = 'failed', error = %s, started_at = %s", array( $dead, static::now() ), "status = 'reading' AND started_at IS NULL" );
			$r    = static::row( $jur ) ?: $r;
			$st   = $n ? 'failed' : (string) $r['status'];
		}
		if ( 'queued' === $st ) {
			// its event was lost (cron off for a while), or it never had a time: asked again, still one reading
			if ( ! $r['queued_at'] ? static::put( $jur, 'queued_at = %s', array( static::now() ), "status = 'queued' AND queued_at IS NULL" ) : static::ago( $r['queued_at'] ) > static::STALE_S ) {
				static::schedule( $jur );
			}
			return 'queued';
		}
		if ( 'failed' === $st ) {
			if ( ! $r['started_at'] ) {
				static::put( $jur, 'started_at = %s', array( static::now() ), "status = 'failed' AND started_at IS NULL" );   // it waits like any other
				return 'failed';
			}
			$wait = static::RETRY_AFTER[ max( 1, (int) $r['tries'] ) ] ?? null;
			return null !== $wait && static::ago( $r['started_at'] ) > $wait ? static::requeue( $jur ) : 'failed';
		}
		return 'done' === $st && static::due( $r ) ? static::requeue( $jur ) : $st;
	}

	/** Is a place that was read due to be read again? */
	public static function due( array $r ) {
		if ( empty( $r['ai_at'] ) ) {
			return empty( $r['person'] );   // a person wrote its rules and no reading was ever asked for: theirs stand
		}
		$ai   = static::json( $r['ai'] );
		$days = $ai && ! empty( $ai['amended'] ) ? min( static::reread_days(), static::AMENDED_DAYS ) : static::reread_days();
		return static::ago( $r['ai_at'] ) > $days * 86400;
	}

	/** The days after which a place is read again. */
	public static function reread_days() { return max( 7, (int) static::setting( 'trailer_reread_days', 180 ) ); }

	/** A row that is not already queued or being read goes back in the queue: two lookups at once queue one reading. */
	protected static function requeue( $jur ) {
		if ( static::put( $jur, "status = 'queued', queued_at = %s", array( static::now() ), "status IN ('done','failed')" ) ) {
			static::schedule( $jur );
		}
		$r = static::row( $jur );
		return $r ? (string) $r['status'] : 'queued';
	}

	protected static function schedule( $jur ) {
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time(), static::HOOK, array( (string) $jur ) );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** Read again, pressed: never while a reading is queued or under way; each costs money, so not often (the admin tier once an hour per place). */
	public static function read_again( $jur, $uid ) {
		$jur = strtoupper( (string) $jur );
		if ( ! isset( static::jurisdictions()[ $jur ] ) ) {
			return new WP_Error( 'unknown', __( 'That place is not on the list.', 'zorderz' ), array( 'status' => 400 ) );
		}
		if ( ! static::may_read() ) {
			return new WP_Error( 'off', static::why_not(), array( 'status' => 409 ) );
		}
		$r = static::row( $jur );
		if ( ! $r ) {
			return static::ensure( $jur );
		}
		if ( in_array( $r['status'], array( 'queued', 'reading' ), true ) ) {
			return static::ensure( $jur );   // under way, or lost and mended there
		}
		$admin = zrp_user_is_admin( (int) $uid );
		if ( $r['asked_at'] && static::ago( $r['asked_at'] ) < ( $admin ? static::AGAIN_S : static::AGAIN_STAFF_S ) ) {
			/* translators: %s: a place */
			return new WP_Error( 'too_soon', sprintf( $admin ? __( 'The rules of %s were read again less than an hour ago.', 'zorderz' ) : __( 'The rules of %s were read again less than a day ago.', 'zorderz' ), static::name_of( $jur ) ), array( 'status' => 429 ) );
		}
		$key   = static::AGAIN_KEY . gmdate( 'Ymd' );
		$today = (int) get_transient( $key );
		if ( ! $admin && $today >= static::AGAIN_STAFF_DAY ) {
			/* translators: %d: how many times a day */
			return new WP_Error( 'too_many', sprintf( __( 'Rules have been read again %d times today. An administrator can read one again.', 'zorderz' ), static::AGAIN_STAFF_DAY ), array( 'status' => 429 ) );
		}
		set_transient( $key, $today + 1, 2 * 86400 );
		static::put( $jur, 'asked_at = %s, tries = 0', array( static::now() ), "status IN ('done','failed')" );
		return static::requeue( $jur );
	}

	/* ------------------------------------------------------------------ reading ahead */

	public static function ahead_on() { return static::reading_on() && ! empty( static::setting( static::AHEAD_SETTING, 0 ) ); }

	/** On every request: the five-minute look is scheduled while reading ahead is on, and cleared once it is off. */
	public static function ensure_ahead_cron() {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$there = wp_next_scheduled( static::AHEAD_HOOK );
		if ( static::ahead_on() && ! $there ) {
			wp_schedule_event( time() + 300, 'zrp_5min', static::AHEAD_HOOK );
		} elseif ( $there && ! static::ahead_on() ) {
			static::clear_cron();
		}
	}

	/**
	 * Every five minutes at most ONE reading is started, on the path a search takes (ensure()), so a search seldom waits for
	 * a place nobody had looked up. Nothing is started:
	 *   - while reading ahead is off, or no reading can run;
	 *   - while a reading is queued or under way, whoever started it;
	 *   - after failures in a row (since the last good reading, in the last 48 hours): for an hour after the first, then two,
	 *     four ... at most a day, so an outage costs a few readings, not one every five minutes;
	 *   - once it has started one reading per place in the last 30 days, every one that could have cost anything counted.
	 * Places not read, or due again, come first, in the list's order; then the failed one that has waited longest. A place out of
	 * tries is left to Read again, but for one more try each time it would be due to be read again. Returns the place it queued, or ''.
	 */
	public static function ahead() {
		global $wpdb;
		if ( ! static::ahead_on() || ! static::may_read() || static::peer_busy( time() ) ) {
			return '';
		}
		$now  = time();
		$ts   = function ( $utc ) { return $utc ? (int) strtotime( $utc . ' UTC' ) : 0; };
		$rows = array();
		foreach ( (array) $wpdb->get_results( 'SELECT jur, status, ai_at, queued_at, started_at, tries FROM ' . static::t(), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t() ($wpdb->prefix and a fixed name); no values
			$rows[ (string) $r['jur'] ] = $r;
		}
		$good  = 0;
		$fails = array();
		foreach ( $rows as $r ) {
			if ( max( 'reading' === $r['status'] ? $ts( $r['started_at'] ) : 0, 'queued' === $r['status'] ? $ts( $r['queued_at'] ) : 0 ) >= $now - static::STALE_S ) {
				return '';
			}
			$good = 'done' === $r['status'] ? max( $good, $ts( $r['ai_at'] ) ) : $good;
		}
		foreach ( $rows as $r ) {
			if ( 'failed' === $r['status'] && $ts( $r['started_at'] ) > max( $good, $now - 2 * static::AHEAD_MAX_PAUSE_S ) ) {
				$fails[] = $ts( $r['started_at'] );
			}
		}
		if ( $fails && max( $fails ) >= $now - min( static::AHEAD_MAX_PAUSE_S, static::RETRY_AFTER[1] * ( 2 ** min( 10, count( $fails ) - 1 ) ) ) ) {
			return '';
		}
		$log = static::ahead_log();
		if ( count( $log ) >= count( static::jurisdictions() ) ) {
			return '';
		}
		$last  = count( static::RETRY_AFTER ) + 1;   // the try after which only Read again starts one
		$first = array();
		$retry = array();
		foreach ( array_map( 'strval', array_keys( static::jurisdictions() ) ) as $jur ) {
			if ( 'failed' === ( $rows[ $jur ]['status'] ?? '' ) ) {
				$retry[ $jur ] = $ts( $rows[ $jur ]['started_at'] );
			} else {
				$first[] = $jur;
			}
		}
		asort( $retry );
		foreach ( array_merge( $first, array_map( 'strval', array_keys( $retry ) ) ) as $jur ) {
			$r = $rows[ $jur ] ?? null;
			if ( $r && 'failed' === $r['status'] && (int) $r['tries'] >= $last && $r['started_at'] && $ts( $r['started_at'] ) < $now - static::reread_days() * 86400 ) {
				static::put( $jur, 'tries = %d', array( $last - 1 ), "status = 'failed' AND tries >= %d", array( $last ) );
			}
			if ( 'queued' === static::ensure( $jur ) ) {
				$log[] = array( $ts( static::row( $jur )['queued_at'] ?? '' ) ?: $now, $jur );
				update_option( static::AHEAD_LOG, $log, false );
				return $jur;
			}
		}
		return '';
	}

	/** Is a reading of another kind that shares this machinery queued or under way? The two never have a reading in flight at once. */
	public static function peer_busy( $now ) {
		global $wpdb;
		foreach ( array( 'ZRP_Rules', 'ZRP_Sign_Rules' ) as $c ) {
			if ( static::class === $c || ! class_exists( $c ) || ! is_callable( array( $c, 't' ) ) ) {
				continue;
			}
			$fresh = gmdate( 'Y-m-d H:i:s', $now - static::STALE_S );
			if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $c::t() . " WHERE ( status = 'reading' AND started_at >= %s ) OR ( status = 'queued' AND queued_at >= %s )", $fresh, $fresh ) ) > 0 ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from that class's own t() ($wpdb->prefix and a fixed name); values are placeholders
				return true;
			}
		}
		return false;
	}

	/** The readings started ahead of time in the last 30 days: [ time queued, place ] each. */
	public static function ahead_log() {
		$out = array();
		foreach ( (array) get_option( static::AHEAD_LOG, array() ) as $e ) {
			if ( is_array( $e ) && isset( $e[0], $e[1] ) && (int) $e[0] > time() - static::AHEAD_WINDOW_S ) {
				$out[] = array( (int) $e[0], (string) $e[1] );
			}
		}
		return $out;
	}

	/** A reading refused before anything was spent leaves that count: the very entry made when it was queued, never another one's. */
	protected static function unlog( $jur, $queued_at ) {
		$t   = $queued_at ? (int) strtotime( $queued_at . ' UTC' ) : 0;
		$log = static::ahead_log();
		foreach ( $log as $i => $e ) {
			if ( $t && $e[1] === (string) $jur && $e[0] === $t ) {
				array_splice( $log, $i, 1 );
				update_option( static::AHEAD_LOG, $log, false );
				return;
			}
		}
	}

	/* ------------------------------------------------------------------ the reading */

	/** What a place's book of rules is called: "its municipal code" unless its row says otherwise. */
	public static function code_words( $jur ) {
		$c = (string) ( static::jurisdictions()[ $jur ]['code_name'] ?? '' );
		return '' !== $c ? $c : 'its municipal code';
	}

	/** What the state's or the country's own law calls these things, as the business wrote it; '' when it wrote nothing. */
	public static function region_words() {
		$w = trim( (string) preg_replace( '/\s+/', ' ', (string) static::setting( 'rules_region_words', '' ) ) );
		return '' !== $w ? "\nThe law there uses these words: " . rtrim( mb_substr( $w, 0, 400 ), '.' ) . '.' : '';
	}

	/** " of about 1,200 lb": what the trailer weighs, for rules that go by weight; '' until the business says. */
	public static function weight_words() {
		$lb = (int) static::setting( 'trailer_weight_lb', 0 );
		if ( $lb < 1 ) {
			return '';
		}
		return ' of about ' . ( ZRP_Weather::metric() ? number_format( round( $lb * static::LB_KG ) ) . ' kg' : number_format( $lb ) . ' lb' );
	}

	/** The question for the web: the place's name and the kinds of rule looked for, and nothing about the business but what the trailer weighs. */
	public static function question( $jur ) {
		return ( static::jurisdictions()[ $jur ]['search'] ?? $jur ) . ': what does ' . static::code_words( $jur ) . " say about parking a privately owned trailer that has no motor and carries an advertising sign (a mobile billboard) on a public street, and about such a sign on private property?\n"
			. 'Look for, by name: (1) any rule about mobile billboards or advertising vehicles; '
			. '(2) parking rules for trailers, vehicles with no motor or oversized vehicles on streets: hours (overnight), distance from an intersection or corner, permits; '
			. '(3) the longest a vehicle may stay parked in one place on a street; '
			. '(4) the sign rules for a temporary or off-site sign on private property; '
			. '(5) any rule against parking a vehicle on a street to display advertising or a sign, or to sell or advertise something; '
			. '(6) limits on commercial vehicles or trailers parked in residential areas (by weight, length or kind), and whether a small sign trailer' . static::weight_words() . " falls under them.\n"
			. 'For each, give the section number, a link to the official page it is on, and quote under 15 words of it. '
			. 'If there is no such rule, say "none found" and list the chapters you searched (traffic, vehicles, signs). Say if any of these were amended in the last year. Use the official text itself, not news or blogs.'
			. static::region_words();
	}

	/** The second call's fixed shape: every field required, no extras. */
	public static function shape() {
		$src  = array( 'section' => array( 'type' => 'string' ), 'source' => array( 'type' => 'integer' ), 'quote' => array( 'type' => 'string' ) );
		$item = function ( array $props ) use ( $src ) {
			$p = $props + $src + array( 'conflict' => array( 'type' => 'boolean' ) );
			return array( 'type' => 'object', 'properties' => $p, 'required' => array_keys( $p ), 'additionalProperties' => false );
		};
		$root = array(
			'street'      => $item( array( 'verdict' => array( 'type' => 'string', 'enum' => static::VERDICTS ), 'says' => array( 'type' => 'string' ) ) ),
			'max_hours'   => $item( array( 'value' => array( 'type' => 'integer' ) ) ),
			'overnight'   => $item( array( 'verdict' => array( 'type' => 'string', 'enum' => static::OVERNIGHT ), 'from' => array( 'type' => 'string' ), 'to' => array( 'type' => 'string' ) ) ),
			'corner_ft'   => $item( array( 'value' => array( 'type' => 'integer' ) ) ),
			'private_lot' => $item( array( 'verdict' => array( 'type' => 'string', 'enum' => static::SIMPLE ) ) ),
			'searched'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			'amended'     => array( 'type' => 'boolean' ),
		);
		return array( 'type' => 'object', 'properties' => $root, 'required' => array_keys( $root ), 'additionalProperties' => false );
	}

	public static function extract_system() {
		return 'You turn a reading of one town\'s rules into a fixed table. Use ONLY the reading given: never add a rule, a section or a source it does not contain. '
			. 'Sources are numbered; "source" is that number, or 0 when the reading gives none for that answer. "section" is the section exactly as the reading writes it ("" when it gives none). '
			. '"quote" is under 15 words of the rule as the reading quotes it ("" when none). '
			. 'street.verdict: "not_allowed" when the rules ban parking a mobile billboard, an advertising trailer or any trailer on a public street (at all hours), or parking any vehicle on a street to display advertising; '
			. 'a limit on commercial vehicles counts only when the reading says it reaches a small sign trailer (otherwise say so in street.says and choose "unclear" if the reading cannot tell); '
			. '"allowed" when the rules let one park on a street (perhaps with limits) and ban none of this; '
			. '"no_ban_found" when the reading says it searched the traffic, vehicle and sign chapters and found no rule on this; '
			. '"unclear" otherwise. street.says: one plain sentence. '
			. 'max_hours.value: the longest stay in one place on a street, in hours (0 when none stated). '
			. 'overnight.verdict: "not_allowed" when trailers may not be on a street overnight or during stated hours (from/to on the 24-hour clock as "1:00"/"5:00", "" when no hours are stated), "allowed" when the rules expressly allow them overnight, "none_found" when the reading says it searched and found no such rule, else "unclear". '
			. 'corner_ft.value: the least distance from an intersection or corner, in feet (0 when none stated; turn metres into feet). '
			. 'private_lot.verdict: a temporary or off-site sign on private property with the owner\'s consent. '
			. 'conflict: true when two of the reading\'s sources disagree on that answer. '
			. 'searched: the chapters or titles the reading says it searched. amended: true when the reading says one of these rules changed in the last year.';
	}

	/** Why a reading failed, in words of our own: never the provider's. */
	protected static function why( $err ) {
		$c = is_wp_error( $err ) ? (string) $err->get_error_code() : '';
		if ( 'zrp_extract' === $c ) {
			$d = $err->get_error_data();
			$c = is_array( $d ) && is_string( $d['cause'] ?? null ) ? $d['cause'] : '';
		}
		$m = array(
			'zdz_llm_caller'   => __( 'The Ai is not set up for this app.', 'zorderz' ),
			'zdz_llm_model'    => __( 'No Ai model that can search the web is set yet.', 'zorderz' ),
			'zdz_llm_web'      => __( 'The Ai chosen for this cannot search the web.', 'zorderz' ),
			'zdz_llm_budget'   => __( 'No monthly Ai budget is set yet.', 'zorderz' ),
			'zdz_llm_month'    => __( 'The Ai\'s budget for this month is used up.', 'zorderz' ),
			'zdz_llm_money'    => __( 'The reading reached its spending cap before it finished.', 'zorderz' ),
			'zdz_llm_bad_json' => __( 'The reading came back in the wrong shape.', 'zorderz' ),
			'zdz_llm_empty'    => __( 'The reading came back empty.', 'zorderz' ),
			'zrp_cut'          => __( 'The reading was cut off before it finished.', 'zorderz' ),
		);
		if ( isset( $m[ $c ] ) ) {
			return $m[ $c ];
		}
		$kind = 0 === strpos( $c, 'zdz_llm_' ) ? substr( $c, 8, 30 ) : '';
		/* translators: %s: the router's own word for what went wrong */
		return '' !== $kind ? sprintf( __( 'The Ai could not read the rules just now (%s).', 'zorderz' ), $kind ) : __( 'The Ai could not read the rules just now.', 'zorderz' );
	}

	/** Cron: one reading of one place's rules. */
	public static function run( $jur ) {
		$jur = strtoupper( (string) $jur );
		$r   = static::row( $jur );
		if ( ! $r || 'queued' !== $r['status'] || ! isset( static::jurisdictions()[ $jur ] ) || ! static::reading_on() ) {
			return;
		}
		// one request claims it, and writes its outcome only on its own claim: a reading that outlived STALE_S never writes over a newer one
		$at = static::now();
		if ( ! static::put( $jur, "status = 'reading', started_at = %s, tries = tries + 1", array( $at ), "status = 'queued'" ) ) {
			return;
		}
		$res = static::read( $jur );
		if ( ! is_wp_error( $res ) ) {
			static::save_reading( $jur, $res, true, $at );
			return;
		}
		$free = in_array( $res->get_error_code(), static::FREE_REFUSALS, true );
		$back = $free ? ', tries = CASE WHEN tries > 0 THEN tries - 1 ELSE 0 END' : '';
		static::put( $jur, "status = 'failed', error = %s" . $back, array( mb_substr( static::why( $res ), 0, 200 ) ), "status = 'reading' AND started_at = %s", array( $at ) );
		if ( $free ) {
			static::unlog( $jur, (string) $r['queued_at'] );
		}
	}

	/** The two calls and the check: the checked reading, or a WP_Error. */
	public static function read( $jur ) {
		if ( ! static::router_ready() ) {
			return new WP_Error( 'zdz_llm_caller', 'not registered' );
		}
		$cap = max( 0.1, min( 5.0, (float) static::setting( 'trailer_rules_cap_usd', 1.0 ) ) );
		$web = ZDZ_Core_LLM::ask( 'web', array( 'system' => '', 'messages' => array( array( 'role' => 'user', 'content' => static::question( $jur ) ) ) ), array( 'caller' => static::CALLER, 'user_id' => 0, 'deadline' => time() + 240, 'cap_usd' => round( $cap * 0.75, 2 ) ) );
		if ( is_wp_error( $web ) ) {
			return $web;
		}
		$text = trim( (string) ( $web['text'] ?? '' ) );
		if ( '' === $text ) {
			return new WP_Error( 'zdz_llm_empty', 'empty' );
		}
		if ( 'max_tokens' === (string) ( $web['stop'] ?? '' ) ) {
			return new WP_Error( 'zrp_cut', 'cut off' );   // a reading cut short may have missed a rule
		}
		$cites = array();
		foreach ( (array) ( $web['citations'] ?? array() ) as $c ) {
			$u = is_array( $c ) ? (string) ( $c['url'] ?? '' ) : '';
			if ( preg_match( '#^https://#i', $u ) && ! in_array( $u, array_column( $cites, 'url' ), true ) && count( $cites ) < 20 ) {
				$cites[] = array( 'url' => mb_substr( $u, 0, 400 ), 'title' => mb_substr( sanitize_text_field( (string) ( $c['title'] ?? '' ) ), 0, 140 ) );
			}
		}
		$list = '';
		foreach ( $cites as $i => $c ) {
			$list .= '[' . ( $i + 1 ) . '] ' . $c['title'] . ' ' . $c['url'] . "\n";
		}
		$x = ZDZ_Core_LLM::ask( 'extract', array(
			'system'         => static::extract_system(),
			'system_company' => true,
			'messages'       => array( array( 'role' => 'user', 'content' => 'THE READING (' . static::name_of( $jur ) . "):\n" . mb_substr( $text, 0, 24000 ) . "\n\nITS SOURCES:\n" . ( '' !== $list ? $list : "(none)\n" ) . "\nReturn the table now." ) ),
			'json_schema'    => static::shape(),
		), array( 'caller' => static::CALLER, 'user_id' => 0, 'deadline' => time() + 120, 'cap_usd' => round( $cap * 0.25, 2 ) ) );
		if ( is_wp_error( $x ) ) {
			return new WP_Error( 'zrp_extract', $x->get_error_message(), array( 'cause' => $x->get_error_code() ) );   // the first call was paid for: never a free refusal
		}
		if ( ! is_array( $x['json'] ?? null ) ) {
			return new WP_Error( 'zrp_extract', 'no json', array( 'cause' => 'zdz_llm_bad_json' ) );
		}
		return static::check( static::decoded( $x['json'] ), $text, $cites, $jur );
	}

	/**
	 * The router's answer still carries its codes for anything it coded on the way out (a phone number in the rules). Opened
	 * WITHOUT showing what they stand for: the row reaches everyone who uses the app.
	 */
	protected static function decoded( $v ) {
		$coder = class_exists( 'ZDZ_Private' ) && method_exists( 'ZDZ_Private', 'for' ) ? ZDZ_Private::for( 'llm' ) : null;
		if ( ! is_object( $coder ) || ! method_exists( $coder, 'decode' ) ) {
			return $v;
		}
		$walk = function ( $x ) use ( &$walk, $coder ) {
			return is_array( $x ) ? array_map( $walk, $x ) : ( is_string( $x ) ? (string) $coder->decode( $x, false ) : $x );
		};
		return $walk( $v );
	}

	/* ------------------------------------------------------------------ the check */

	/**
	 * A section as written, when it is shaped like one (a dotted or dashed number, or three digits and more that are not a
	 * year) and the reading's own text has every number in it, whole: 45.21 is not found inside 45.212. '' otherwise.
	 */
	public static function section_in( $section, $text ) {
		$s = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', (string) $section ) ), 0, 40 );
		if ( '' === $s || ! preg_match_all( '/\d+(?:[.\-]\d+)*/', $s, $m ) ) {
			return '';
		}
		$shaped = false;
		$flat   = (string) preg_replace( '/\s+/u', ' ', (string) $text );
		foreach ( $m[0] as $num ) {
			$shaped = $shaped || false !== strpbrk( $num, '.-' ) || ( strlen( $num ) >= 3 && ! preg_match( '/^(?:19|20)\d\d$/', $num ) );
			if ( ! preg_match( '/(?<![\d.\-])' . preg_quote( $num, '/' ) . '(?!\d|[.\-]\d)/', $flat ) ) {
				return '';
			}
		}
		return $shaped ? $s : '';
	}

	/** A quote of up to QUOTE_WORDS words, kept only when the reading's own text has it; '' otherwise. */
	public static function quote( $q, $text = null ) {
		$q = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( array( '"', "\u{201C}", "\u{201D}", "\u{2026}" ), '', sanitize_text_field( (string) $q ) ) ) );
		if ( '' === $q ) {
			return '';
		}
		$norm = function ( $s ) { return mb_strtolower( trim( (string) preg_replace( '/[\s"\x{201C}\x{201D}\x{2018}\x{2019}\']+/u', ' ', (string) $s ) ) ); };
		if ( null !== $text && false === mb_strpos( $norm( $text ), $norm( $q ) ) ) {
			return '';
		}
		$w = explode( ' ', $q );
		$q = count( $w ) > static::QUOTE_WORDS ? implode( ' ', array_slice( $w, 0, static::QUOTE_WORDS ) ) . "\u{2026}" : $q;
		return mb_substr( $q, 0, 160 );
	}

	/**
	 * Is this link official? A government host, a publisher of codes, or a site the business named for this place. Never a host
	 * that merely carries the town's name (its newspaper), and never plain http.
	 */
	public static function official( $url, $jur = '' ) {
		$h = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' === $h || 0 !== stripos( (string) $url, 'https://' ) ) {
			return false;
		}
		if ( preg_match( '/\.gov$|\.(?:gov|gob|gouv|govt|gub|gc|go|gv)\.[a-z]{2}$|(?:^|\.)(?:ci|co|city|county|town|twp|village|vil|borough|parish|state)\.(?:[a-z0-9-]+\.)?[a-z]{2}\.us$/', $h ) ) {
			return true;
		}
		$hosts = array_merge( static::CODE_HOSTS, (array) ( static::jurisdictions()[ $jur ]['hosts'] ?? array() ) );
		foreach ( (array) apply_filters( 'zrp_trailer_code_hosts', $hosts, $jur ) as $c ) {
			$c = is_scalar( $c ) ? strtolower( trim( (string) $c ) ) : '';
			if ( '' !== $c && ( $h === $c || '.' . $c === substr( $h, -strlen( '.' . $c ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Does the reading's text say it looked and found no such rule? */
	public static function says_none( $text ) {
		return 1 === preg_match( '/\b(?:none found|no (?:such |specific |relevant )?(?:rule|ordinance|by-?law|provision|ban|restriction|prohibition|section)s?\b[^.]{0,100}\b(?:found|located|identified)|(?:did not|could not|didn\'t) find|found no|no [^.]{0,40}(?:ordinance|by-?law|rule|provision|ban|prohibition)s? (?:was|were) found)\b/i', (string) $text );
	}

	/** Does one sentence of it say no rule about the night or the hours was found? A "none found" about billboards says nothing about overnight. */
	public static function says_none_at_night( $text ) {
		foreach ( preg_split( '/(?<=[.!?;])\s+|\n+/', (string) $text ) as $sentence ) {
			if ( static::says_none( $sentence ) && preg_match( '/\b(?:overnight|night|nighttime|hours?|a\.m\.|p\.m\.|time limits?)\b|\d:\d\d/i', $sentence ) ) {
				return true;
			}
		}
		return false;
	}

	/** A section's base number ("45.21" of "45.21(a)"), or ''. */
	public static function base_of( $section ) {
		return preg_match( '/\d+(?:[.\-]\d+)*/', (string) $section, $m ) ? $m[0] : '';
	}

	/** What an answer lacks, in words that end a sentence. */
	public static function lacks( $sec, $url ) {
		if ( '' !== $sec ) {
			return __( 'with its section but no link to an official page', 'zorderz' );
		}
		return '' === $url ? __( 'without a section or a link to an official page', 'zorderz' ) : __( 'with a section that is not in what it read', 'zorderz' );
	}

	/** The chapters a reading says it searched, and whether it had an official page: what "no rule found" rests on. */
	protected static function looked( array $j, array $cites, $jur ) {
		$searched = array();
		foreach ( array_slice( (array) ( $j['searched'] ?? array() ), 0, 12 ) as $x ) {
			if ( is_string( $x ) && '' !== trim( $x ) ) {
				$searched[] = mb_substr( sanitize_text_field( $x ), 0, 80 );
			}
		}
		$official = (bool) array_filter( $cites, function ( $c ) use ( $jur ) { return static::official( $c['url'], $jur ); } );
		return array( $searched, count( $searched ) >= 2 && $official );
	}

	/**
	 * A reading checked, each answer by what it would do:
	 *   - one that would PERMIT (the street allowed, overnight allowed) with no section and official page is Unclear;
	 *   - one that would RESTRICT (no trailer at night, a stay limit, a distance from corners) is kept with or without them, marked
	 *     unsourced: such a limit only ever makes the rule stricter;
	 *   - two pages that disagree: Unclear (a number: kept as an unsourced limit);
	 *   - "no rule found" needs two chapters searched, an official page and the text saying it found none; overnight, one
	 *     sentence saying so about the night or the hours.
	 * The street not allowed with no source is Unclear: not offered either way, and said as not clear.
	 */
	public static function check( array $j, $text, array $cites, $jur = '' ) {
		$same = array();   // a section's base number => the page of an answer that is sourced: a subsection is on the same page
		$one  = function ( $k, $verdicts ) use ( $j, $text, $cites, $jur, &$same ) {
			$a    = is_array( $j[ $k ] ?? null ) ? $j[ $k ] : array();
			$src  = isset( $a['source'] ) && is_numeric( $a['source'] ) ? (int) $a['source'] : 0;
			$page = $src >= 1 && $src <= count( $cites ) ? $cites[ $src - 1 ] : array( 'url' => '', 'title' => '' );
			$sec  = static::section_in( $a['section'] ?? '', $text );
			if ( '' === $page['url'] && '' !== $sec && isset( $same[ static::base_of( $sec ) ] ) ) {
				$page = $same[ static::base_of( $sec ) ];
			}
			$off = '' !== $page['url'] && static::official( $page['url'], $jur );
			$out = array( 'section' => $sec, 'url' => $off ? $page['url'] : '', 'title' => $off ? $page['title'] : '', 'quote' => '', 'why' => '', 'sourced' => '' !== $sec && $off );
			if ( $out['sourced'] ) {
				$same[ static::base_of( $sec ) ] = $page;
				$out['quote']                    = static::quote( $a['quote'] ?? '', $text );
			} elseif ( '' !== $page['url'] && ! $off ) {
				$out['why'] = __( 'Its page is not an official one.', 'zorderz' );
			}
			$conflict = ! empty( $a['conflict'] );
			$apart    = __( 'Two of the reading\'s pages disagree.', 'zorderz' );
			$lacks    = static::lacks( $sec, $out['url'] );
			if ( ! $verdicts ) {
				$n = isset( $a['value'] ) && is_numeric( $a['value'] ) ? (int) $a['value'] : 0;
				$n = $n < 0 || $n > ( 'max_hours' === $k ? 720 : 1000 ) ? 0 : $n;
				if ( $n && ( ! $out['sourced'] || $conflict ) ) {
					/* translators: %s: what the answer lacks ("without a section or a link to an official page") */
					$out['why']     = ( $conflict ? $apart : sprintf( __( 'Given %s.', 'zorderz' ), $lacks ) ) . ' ' . __( 'Kept only to make the rule stricter.', 'zorderz' );
					$out['sourced'] = false;
				}
				$out['value'] = $n;
				return $out;
			}
			$v = in_array( $a['verdict'] ?? '', $verdicts, true ) ? (string) $a['verdict'] : 'unclear';
			if ( 'not_allowed' === $v && 'overnight' === $k && ( ! $out['sourced'] || $conflict ) ) {
				/* translators: %s: what the answer lacks ("without a section or a link to an official page") */
				$out['why'] = ( $conflict ? $apart : sprintf( __( 'Given %s.', 'zorderz' ), $lacks ) ) . ' ' . __( 'Applied, as the stricter rule.', 'zorderz' );
			} elseif ( 'unclear' !== $v && $conflict ) {
				$out['why'] = $apart;
				$v          = 'unclear';
			} elseif ( 'allowed' === $v && ! $out['sourced'] ) {
				/* translators: %s: what the answer lacks ("without a section or a link to an official page") */
				$out['why'] = '' !== $out['why'] ? $out['why'] : sprintf( __( 'The reading said allowed, %s.', 'zorderz' ), $lacks );
				$v          = 'unclear';
			} elseif ( 'not_allowed' === $v && ! $out['sourced'] ) {
				/* translators: %s: what the answer lacks ("without a section or a link to an official page") */
				$out['why'] = sprintf( __( 'The reading said not allowed, %s.', 'zorderz' ), $lacks );
				$v          = 'unclear';
			}
			$out['verdict'] = $v;
			return $out;
		};
		list( $searched, $looked ) = static::looked( $j, $cites, $jur );
		$looked         = $looked && static::says_none( $text );
		$street         = $one( 'street', static::VERDICTS );
		$street['says'] = mb_substr( sanitize_text_field( (string) ( $j['street']['says'] ?? '' ) ), 0, 300 );
		if ( 'no_ban_found' === $street['verdict'] && ! $looked ) {
			$street['verdict'] = 'unclear';
			$street['why']     = __( 'The reading said it found no ban, but not which chapters of the official rules it searched.', 'zorderz' );
		}
		$hours = $one( 'max_hours', null );
		$night = $one( 'overnight', static::OVERNIGHT );
		if ( 'none_found' === $night['verdict'] && ! ( $looked && static::says_none_at_night( $text ) ) ) {
			$night['verdict'] = 'unclear';
			$night['why']     = __( 'The reading said it found no overnight rule, but not where it searched.', 'zorderz' );
		}
		foreach ( array( 'from', 'to' ) as $f ) {
			$night[ $f ] = static::hour_text( $j['overnight'][ $f ] ?? '' );
		}
		return array(
			'street'      => $street,
			'max_hours'   => $hours,
			'overnight'   => $night,
			'corner_ft'   => $one( 'corner_ft', null ),
			'private_lot' => $one( 'private_lot', static::SIMPLE ),
			'searched'    => $searched,
			'amended'     => ! empty( $j['amended'] ),
			'sources'     => $cites,
			'read_by'     => 'Ai',
			'at'          => static::now(),
		);
	}

	/** "1:00", "22": a time on the 24-hour clock as it was given, or ''. */
	protected static function hour_text( $v ) {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return preg_match( '/\A(\d{1,2})(?::([0-5]\d))?\z/', $v, $m ) && (int) $m[1] <= 24 ? $v : '';
	}

	/** What a reading or a person says, for comparing: the parts the planner obeys. */
	public static function gist( array $v ) {
		return array(
			'street'    => (string) ( $v['street']['verdict'] ?? 'unclear' ),
			'max_hours' => (int) ( $v['max_hours']['value'] ?? 0 ),
			'overnight' => (string) ( $v['overnight']['verdict'] ?? 'unclear' ),
			'corner_ft' => (int) ( $v['corner_ft']['value'] ?? 0 ),
		);
	}

	/** A checked reading saved; from a run, only while the row is still that run's own claim. */
	public static function save_reading( $jur, array $reading, $from_run = false, $claimed_at = '' ) {
		$r        = static::row( $jur );
		$person   = $r ? static::json( $r['person'] ) : null;
		$conflict = $person && static::gist( $person ) !== static::gist( $reading ) ? 1 : 0;
		$claim    = '' !== (string) $claimed_at;
		static::put( $jur, "status = 'done', ai = %s, ai_at = %s, error = '', conflict = %d, tries = 0", array( wp_json_encode( $reading ), static::now(), $conflict ),
			$from_run ? "status = 'reading'" . ( $claim ? ' AND started_at = %s' : '' ) : '1 = 1', $from_run && $claim ? array( (string) $claimed_at ) : array() );
	}

	/* ------------------------------------------------------------------ a person's word */

	/** The row a person's word goes on, made when there is none; or a WP_Error when they may not. */
	protected static function row_for_person( $jur, $uid ) {
		if ( ! isset( static::jurisdictions()[ $jur ] ) ) {
			return new WP_Error( 'unknown', __( 'That place is not on the list.', 'zorderz' ) );
		}
		if ( ! zrp_user_is_admin( (int) $uid ) ) {
			return new WP_Error( 'forbidden', __( 'Only an owner or an administrator may confirm or correct a place\'s rules.', 'zorderz' ) );
		}
		if ( ! static::row( $jur ) ) {
			static::add( $jur, 'done' );
		}
		$r = static::row( $jur );
		return $r ? $r : new WP_Error( 'db', __( 'That did not save. Try again.', 'zorderz' ) );
	}

	/** A person's word kept: it stands, and what a reading said differently is settled. */
	protected static function keep_person( array $r, array $p, $uid, $how ) {
		global $wpdb;
		$p['how'] = $how;
		$p['by']  = (int) $uid;
		$p['at']  = static::now();
		$ok       = $wpdb->update( static::t(), array( 'person' => wp_json_encode( $p ), 'person_at' => static::now(), 'person_by' => (int) $uid, 'conflict' => 0, 'status' => in_array( $r['status'], array( 'queued', 'reading' ), true ) ? $r['status'] : 'done' ), array( 'jur' => $r['jur'] ) );
		return false === $ok ? new WP_Error( 'db', __( 'That did not save. Try again.', 'zorderz' ) ) : true;
	}

	/** The section, link and note typed beside a correction, checked. */
	protected static function typed( array $values ) {
		$url = esc_url_raw( (string) ( $values['url'] ?? '' ) );
		return array(
			mb_substr( sanitize_text_field( (string) ( $values['section'] ?? '' ) ), 0, 40 ),
			preg_match( '#^https://#i', $url ) ? mb_substr( $url, 0, 400 ) : '',
			mb_substr( sanitize_text_field( (string) ( $values['note'] ?? '' ) ), 0, 300 ),
		);
	}

	/**
	 * Confirm the reading as it stands ($values null), or correct it ($values: street, max_hours, overnight, from, to, corner_ft,
	 * section, url, note). The admin tier. A correction changes only what was changed: an answer left as it was keeps its own
	 * section, link and quote; a section and link typed in go on the answers that changed.
	 */
	public static function set_person( $jur, $uid, $values = null ) {
		$jur = strtoupper( (string) $jur );
		$r   = static::row_for_person( $jur, $uid );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$ai = static::json( $r['ai'] );
		if ( null === $values ) {
			return $ai ? static::keep_person( $r, $ai, $uid, 'confirmed' ) : new WP_Error( 'nothing', __( 'There is no reading to confirm yet.', 'zorderz' ) );
		}
		$cur = static::json( $r['person'] ) ?: ( $ai ?: array() );
		$p   = $cur;
		list( $sec, $url, $note ) = static::typed( $values );
		$put = function ( $k, array $fields ) use ( &$p, $cur, $sec, $url ) {
			$old  = is_array( $cur[ $k ] ?? null ) ? $cur[ $k ] : array();
			$same = (bool) $old;
			foreach ( $fields as $f => $v ) {
				$same = $same && (string) ( $old[ $f ] ?? '' ) === (string) $v;
			}
			if ( ! $same ) {
				$p[ $k ] = $fields + array( 'section' => $sec, 'url' => $url, 'title' => '', 'quote' => '', 'why' => '' === $sec && '' === $url ? __( 'Set by a person, with no section given.', 'zorderz' ) : '', 'sourced' => true );
			}
		};
		$pick = function ( $k, array $from ) use ( $values, $cur ) { return in_array( $values[ $k ] ?? '', $from, true ) ? (string) $values[ $k ] : (string) ( $cur[ $k ]['verdict'] ?? 'unclear' ); };
		$num  = function ( $k, $max ) use ( $values, $cur ) { return max( 0, min( $max, (int) ( $values[ $k ] ?? ( $cur[ $k ]['value'] ?? 0 ) ) ) ); };
		$time = function ( $f ) use ( $values, $cur ) {
			$old = (string) ( $cur['overnight'][ $f ] ?? '' );
			$raw = array_key_exists( $f, $values ) && is_scalar( $values[ $f ] ) ? trim( (string) $values[ $f ] ) : null;
			return null === $raw || ( '' !== $raw && '' === static::hour_text( $raw ) ) ? $old : $raw;   // not given, or no time of day: as it was; left empty: none stated
		};
		$put( 'street', array( 'verdict' => $pick( 'street', static::VERDICTS ) ) );
		$put( 'max_hours', array( 'value' => $num( 'max_hours', 720 ) ) );
		$put( 'overnight', array( 'verdict' => $pick( 'overnight', static::OVERNIGHT ), 'from' => $time( 'from' ), 'to' => $time( 'to' ) ) );
		$put( 'corner_ft', array( 'value' => $num( 'corner_ft', 1000 ) ) );
		if ( '' !== $note ) {
			$p['street']['says'] = $note;
		}
		return static::keep_person( $r, $p, $uid, 'corrected' );
	}

	/* ------------------------------------------------------------------ what the planner obeys */

	/** The distance from a corner and the longest stay where a place's rules say neither. The filter can only make them stricter. */
	public static function limits() {
		$f = (array) apply_filters( 'zrp_trailer_limits', array( 'corner_ft' => static::DEFAULT_CORNER_FT, 'stay_h' => static::DEFAULT_STAY_H ) );
		return array(
			'corner_ft' => max( static::DEFAULT_CORNER_FT, min( 1000, (int) ( $f['corner_ft'] ?? 0 ) ) ),
			'stay_h'    => max( 1, min( static::DEFAULT_STAY_H, (int) ( $f['stay_h'] ?? static::DEFAULT_STAY_H ) ) ),
		);
	}

	/** Who a row's word is, and from what day: [ by, on ]. */
	protected static function whose( array $r, $person ) {
		if ( ! $person ) {
			return array( __( 'read by Ai', 'zorderz' ), static::day( $r['ai_at'] ) );
		}
		/* translators: %s: a person's initials */
		$by = 'confirmed' === ( $person['how'] ?? '' ) ? __( 'confirmed by %s', 'zorderz' ) : __( 'set by %s', 'zorderz' );
		return array( sprintf( $by, static::initials( (int) ( $person['by'] ?? 0 ) ) ), static::day( $person['at'] ?? $r['person_at'] ) );
	}

	/**
	 * A place's rule as the planner applies it and a card says it. bookable: a street there may be offered (Allowed, or no ban
	 * found; read, with nothing in dispute). wait: a reading is queued or under way.
	 */
	public static function effective( $jur ) {
		$jur  = strtoupper( (string) $jur );
		$name = static::name_of( $jur );
		$lim  = static::limits();
		$out  = array( 'jur' => $jur, 'name' => $name, 'status' => 'not_read', 'street' => 'not_read', 'bookable' => false, 'wait' => false,
			'max_hours' => $lim['stay_h'], 'stay_stated' => false, 'stay_unsourced' => false, 'overnight' => 'unclear', 'night' => array( '', '' ), 'corner_ft' => $lim['corner_ft'], 'corner_stated' => false,
			'section' => '', 'url' => '', 'quote' => '', 'by' => '', 'on' => '', 'line' => '', 'why' => '', 'conflict' => false, 'person' => null, 'ai' => null, 'error' => '' );
		if ( ! isset( static::jurisdictions()[ $jur ] ) ) {
			/* translators: %s: a place's code on the road map */
			$out['line'] = '' === $jur ? __( 'The road map does not say whose rules hold on this side of the street.', 'zorderz' ) : sprintf( __( 'No place is named for %s yet, so its rules are not known.', 'zorderz' ), $jur );
			$out['why']  = 'unknown';
			return $out;
		}
		/* translators: %s: a place */
		$out['line'] = sprintf( __( '%s: rules not read yet.', 'zorderz' ), $name );
		$r           = static::row( $jur );
		if ( ! $r ) {
			return $out;
		}
		$under           = in_array( $r['status'], array( 'queued', 'reading' ), true );
		$out['wait']     = $under && static::may_read();
		$out['status']   = $under && ! $out['wait'] ? 'not_read' : (string) $r['status'];   // nothing reads it while reading is off
		$out['error']    = (string) $r['error'];
		$out['ai']       = static::json( $r['ai'] );
		$out['person']   = static::json( $r['person'] );
		$out['conflict'] = ! empty( $r['conflict'] );
		$use             = $out['person'] ?: $out['ai'];
		if ( ! $use ) {
			if ( $out['wait'] ) {
				/* translators: %s: a place */
				$out['line'] = sprintf( __( 'Reading the rules of %s…', 'zorderz' ), $name );
			} elseif ( 'failed' === $out['status'] ) {
				/* translators: 1: a place, 2: why */
				$out['line'] = trim( sprintf( __( '%1$s: its rules could not be read. %2$s', 'zorderz' ), $name, $out['error'] ) );
			}
			return $out;
		}
		$out['street'] = $out['conflict'] ? 'unclear' : (string) ( $use['street']['verdict'] ?? 'unclear' );
		foreach ( array( 'section', 'url', 'quote', 'why' ) as $f ) {
			$out[ $f ] = (string) ( $use['street'][ $f ] ?? '' );
		}
		$h = (int) ( $use['max_hours']['value'] ?? 0 );
		if ( $h > 0 ) {
			$out['stay_unsourced'] = isset( $use['max_hours']['sourced'] ) && empty( $use['max_hours']['sourced'] );
			$out['max_hours']      = $out['stay_unsourced'] ? min( $h, $lim['stay_h'] ) : $h;   // with no source, only where it is stricter
			$out['stay_stated']    = true;
		}
		$out['overnight'] = (string) ( $use['overnight']['verdict'] ?? 'unclear' );
		$out['night']     = array( (string) ( $use['overnight']['from'] ?? '' ), (string) ( $use['overnight']['to'] ?? '' ) );
		$c                = (int) ( $use['corner_ft']['value'] ?? 0 );
		if ( $c > 0 ) {
			$out['corner_ft']     = max( $lim['corner_ft'], $c );   // never closer than the starting distance
			$out['corner_stated'] = true;
		}
		list( $out['by'], $out['on'] ) = static::whose( $r, $out['person'] );
		// overnight Not allowed does not take the street away: it brings the trailer back the same evening
		$out['bookable'] = in_array( $out['street'], array( 'allowed', 'no_ban_found' ), true );
		$out['line']     = static::line( $out );
		return $out;
	}

	public static function initials( $uid ) {
		$i = class_exists( 'ZRP_Mkt' ) ? (string) ZRP_Mkt::initials( (int) $uid ) : '';
		return '' !== $i ? $i : __( 'a person', 'zorderz' );
	}

	/** The day of a stored UTC time, in the site's time and the business's order ("Dec 2, 2026"); ''. */
	public static function day( $dt ) {
		$t = $dt ? (int) strtotime( $dt . ' UTC' ) : 0;
		if ( ! $t ) {
			return '';
		}
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $t ) : gmdate( $f, $t );
	}

	/**
	 * The hours a trailer may not be on the street, on the 24-hour clock: [ from, to ]. A part of an hour counts whole. The same
	 * hour twice is the whole day. Where the rules give no hours: the night.
	 */
	public static function ban( array $e ) {
		$h = array();
		foreach ( array( 0, 1 ) as $i ) {
			if ( ! preg_match( '/^(\d{1,2})(?::(\d{2}))?$/', (string) ( $e['night'][ $i ] ?? '' ), $m ) ) {
				return static::DEFAULT_NIGHT;
			}
			$h[] = ( (int) $m[1] + ( $i && (int) ( $m[2] ?? 0 ) > 0 ? 1 : 0 ) ) % 24;
		}
		return $h;
	}

	/** Those hours in words that follow "not" or "no trailer": "overnight", "1 am to 5 am", "at any hour". */
	public static function ban_words( array $e ) {
		if ( static::DEFAULT_NIGHT === static::ban( $e ) && ( '' === (string) ( $e['night'][0] ?? '' ) || '' === (string) ( $e['night'][1] ?? '' ) ) ) {
			return __( 'overnight', 'zorderz' );
		}
		list( $from, $to ) = static::ban( $e );
		if ( $from === $to ) {
			return __( 'at any hour', 'zorderz' );
		}
		/* translators: 1: a time of day, 2: a later one */
		return sprintf( __( '%1$s to %2$s', 'zorderz' ), static::clock( $e['night'][0] ), static::clock( $e['night'][1] ) );
	}

	/** "22:30" or "6" -> a time of day the way the business writes it. */
	public static function clock( $h ) {
		$p = array_map( 'intval', explode( ':', (string) $h ) + array( 0, 0 ) );
		$t = sprintf( '%02d:%02d', $p[0] % 24, $p[1] ?? 0 );
		return class_exists( 'ZRP_Mkt' ) ? ZRP_Mkt::clock( ZRP_Mkt::local_ts( '2000-01-03 ' . $t ) ) : $t;
	}

	/** ", not 1 am to 5 am" where trailers must be off the streets at night; ", overnight not clear" where the reading could not say; else ''. */
	public static function night( array $e ) {
		if ( 'not_allowed' === $e['overnight'] ) {
			/* translators: %s: "overnight", "1 am to 5 am" */
			return ', ' . sprintf( __( 'not %s', 'zorderz' ), static::ban_words( $e ) );
		}
		return in_array( $e['overnight'], array( 'allowed', 'none_found' ), true ) ? '' : ', ' . __( 'overnight not clear', 'zorderz' );
	}

	/** A stay in hours, in words: "48 h". */
	public static function stay_words( $h ) {
		/* translators: %d: hours */
		return sprintf( __( '%d h', 'zorderz' ), (int) $h );
	}

	/** The rule in one line: what the place's rules say, who read them, when, and the section. Never that anything is legal. */
	public static function line( array $e ) {
		$n = (string) $e['name'];
		if ( ! empty( $e['conflict'] ) ) {
			/* translators: %s: a place */
			return sprintf( __( '%s: a person\'s word and a later reading disagree. An administrator settles it (Zorderz → Route Planner).', 'zorderz' ), $n );
		}
		$src  = implode( ' · ', array_filter( array( implode( ', ', array_filter( array( (string) $e['by'], (string) $e['on'] ), 'strlen' ) ), (string) $e['section'] ), 'strlen' ) );
		$src  = '' !== $src ? ' · ' . $src : '';
		$stay = static::stay_words( $e['max_hours'] );
		if ( ! empty( $e['stay_stated'] ) ) {
			/* translators: %s: hours */
			$stay = sprintf( ! empty( $e['stay_unsourced'] ) ? __( 'up to %s (no section given)', 'zorderz' ) : __( 'up to %s', 'zorderz' ), $stay );
		} else {
			/* translators: %s: hours */
			$stay = sprintf( __( 'no stay limit found (kept to %s)', 'zorderz' ), $stay );
		}
		switch ( $e['street'] ) {
			case 'allowed':
				/* translators: 1: a place, 2: how long ("up to 48 h, not overnight") */
				return sprintf( __( '%1$s: its rules let a sign trailer stand on the street, %2$s', 'zorderz' ), $n, $stay . static::night( $e ) ) . $src;
			case 'no_ban_found':
				/* translators: 1: a place, 2: how long ("up to 48 h, not overnight") */
				return sprintf( __( '%1$s: no ban found in its rules, %2$s', 'zorderz' ), $n, $stay . static::night( $e ) ) . $src;
			case 'not_allowed':
				/* translators: %s: a place */
				return sprintf( __( '%s: its rules let no sign trailer stand on a street', 'zorderz' ), $n ) . $src;
			default:
				/* translators: %s: a place */
				$l = sprintf( __( '%s: its rules are not clear on sign trailers', 'zorderz' ), $n );
				return $l . ( ! empty( $e['why'] ) ? ' (' . rtrim( $e['why'], '.' ) . ')' : '' ) . $src;
		}
	}

	/* ------------------------------------------------------------------ REST: the page's look, and Read again */

	public static function routes( $may ) {
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/trailer/rules', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_get' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/trailer/rules/read', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_read' ), 'permission_callback' => $may ) );
	}

	/** A rule as the page gets it. */
	public static function out( array $e ) {
		return array( 'jur' => $e['jur'], 'name' => $e['name'], 'status' => $e['status'], 'street' => $e['street'], 'bookable' => (bool) $e['bookable'], 'wait' => (bool) $e['wait'],
			'line' => $e['line'], 'section' => $e['section'], 'url' => $e['url'], 'quote' => $e['quote'], 'by' => $e['by'], 'on' => $e['on'], 'max_hours' => $e['max_hours'], 'overnight' => $e['overnight'], 'corner_ft' => $e['corner_ft'] );
	}

	public static function rest_get( WP_REST_Request $req ) {
		$out = array();
		foreach ( array_slice( array_unique( explode( ',', strtoupper( (string) $req->get_param( 'jur' ) ) ) ), 0, 20 ) as $j ) {
			if ( isset( static::jurisdictions()[ $j ] ) ) {
				$out[ $j ] = static::out( static::effective( $j ) );
			}
		}
		return rest_ensure_response( array( 'ok' => true, 'rules' => $out ) );
	}

	public static function rest_read( WP_REST_Request $req ) {
		$jur = strtoupper( (string) $req->get_param( 'jur' ) );
		$r   = static::read_again( $jur, get_current_user_id() );
		return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'ok' => true, 'status' => $r, 'rule' => static::out( static::effective( $jur ) ) ) );
	}
}
