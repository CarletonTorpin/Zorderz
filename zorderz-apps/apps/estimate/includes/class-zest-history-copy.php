<?php
/**
 * ZEST_History_Copy - the sealed history: a second copy of every estimate and invoice of the billing system, locked on this
 * site and kept in a store of its own behind the documents gateway (gateway/docs-gate, hist.*), in case this site's own copies
 * are lost.
 *
 *   the copies this site has already ──────┐
 *   (Commission's invoices, Estimates'     │
 *    rows, the assistant's ledger)         ├──► the job (WP-Cron, every five minutes) ──► hist.put ──► the history's database
 *   one read of the billing system's ──────┤     one shape, gate codes cut, sealed HERE
 *   estimates, for their lines (the walk)  │     (ZEST_History_Body)
 *   two listeners: changes made here; ─────┴──► {prefix}zest_history: what the store confirmed, and the outbox
 *   the ledger's hourly pages                    (ZEST_History_Row, ZEST_History_Table)
 *
 * WHAT IT NEVER DOES
 *   - Write to the billing system, or renew its sign-in. It asks through a connection that only reads (ZEST_History_Source),
 *     and a guard around each of its requests refuses anything but a GET of the few addresses that source names (guarded()).
 *   - Slow, change or break somebody's save, or the ledger's pass. The listeners ask nothing of the network, catch everything,
 *     fall silent for the rest of the request at the first failure, and leave $wpdb as they found it (beside()).
 *   - Put a customer's details, a gate code or a key anywhere readable: not in the store, not in a log line, not in an option.
 *   - Call any of the store's operations but hist.*: the desk's own documents and their line to the billing system cannot be
 *     reached from here.
 *
 * THE SWITCH (the desk's Admin panel): off, as it ships | on | paused. Off: one option is read, there is no table, no listener and
 * no event. On asks for the check code of the sealing key, worked out from a copy the business keeps itself (gateway/README.md):
 * what is in the store can be read with that key alone, and a safety copy whose key is lost is worse than none, because people
 * lean on it. It pauses by itself when the site has another key or another address than it was turned on with, when the
 * storage is no longer set up, or when the store was replaced twice within a day; only a person turns it on again.
 *
 * WHICH VERSION WINS is decided inside the write, on both sides, by one rule (ZEST_History_Row::wins(); hist.put). One document
 * comes through seven doors in any order, and none of them is trusted to know whether it is late.
 *
 * WHAT IS CHANGED THROUGH THIS SITE does not get a new "updated" time from the billing system. So this site keeps its own time of
 * it (ZEST_History_Row, "two clocks"), and where nothing here can say how such a document is now, it is read by its id.
 *
 * The parts: ZEST_History_Table (the site's table), ZEST_History_Send (what goes to the store and what it answers),
 * ZEST_History_Round (the comparison of everything with the store), ZEST_History_Walk (reading the billing system),
 * ZEST_History_Listen (what is heard, and a document made ready), ZEST_History_Panel (the switch, what is said of it, the look-up).
 * Log lines carry codes, counts, ids and user ids only.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interface-zest-history-source.php';
require_once __DIR__ . '/class-zest-history-freshbooks.php';
require_once __DIR__ . '/class-zest-history-body.php';
require_once __DIR__ . '/class-zest-history-row.php';
require_once __DIR__ . '/trait-zest-history-table.php';
require_once __DIR__ . '/trait-zest-history-send.php';
require_once __DIR__ . '/trait-zest-history-round.php';
require_once __DIR__ . '/trait-zest-history-walk.php';
require_once __DIR__ . '/trait-zest-history-listen.php';
require_once __DIR__ . '/trait-zest-history-panel.php';

final class ZEST_History_Copy {

	use ZEST_History_Table;
	use ZEST_History_Send;
	use ZEST_History_Round;
	use ZEST_History_Walk;
	use ZEST_History_Listen;
	use ZEST_History_Panel;

	/** off | on | paused (autoloaded: all that a request reads while it is off). */
	const OPTION = 'zest_history_mode';
	/** Which key and which address it was turned on with, by whom and when, and what a person asked for since: written by a press or by a pause. */
	const KEY    = 'zest_history_key';
	/** How far the job is; written by the job alone, under its lock. */
	const STATE  = 'zest_history_state';
	/** 'on': those who see every older document may open, and send again, estimates made in the billing system itself. */
	const RESEND = 'zest_history_resend';

	const HOOK     = 'zest_history_tick';
	const LOCK     = '_zest_history_lock';
	const LOCK_TTL = 180;
	const FIRST_S  = 150;          // the first run after On: not beside the catch-up's

	const KINDS = array( 'e' => 'estimate', 'i' => 'invoice' );

	/* ---- one run, in seconds ---- */
	const LATE_S       = 32;       // it starts only in a request at most this old ...
	const LATE_AGAIN_S = 120;      // ... else once more this much later, in a request that is likely its own
	const RUN_S        = 30;       // it works this long ...
	const REQUEST_S    = 50;       // ... and ends by this second of the request
	const PUT_S        = 10;       // the longest wait for the store ...
	const PUT_MIN_S    = 12;       // ... which is asked only with this much left
	const ASK_S        = 15;       // the same for the billing system
	const ASK_MIN_S    = 18;
	const ROUND_KEEP_S = 22;       // the round leaves the walk this much, and then uses what the walk left

	/* ---- how much at once ---- */
	const BATCH       = 40;        // documents in one request to the store (its limit)
	const BATCH_BYTES = 921600;    // and their size: the gateway takes 1 MB
	const READ_BYTES  = 2097152;   // documents taken apart at once
	const DOC_MAX     = 4194304;   // one larger than this is set aside unopened
	const INV_LIST    = 400;
	const ROW_LIST    = 100;
	const LED_LIST    = 500;
	const BOX_MAX     = 5000;      // items that wait on this site at most; past it a mark each
	const WALK_REST_AT = 1000;     // the walk rests while so many wait
	const DAY_MAX     = 5000;      // documents a day outside a full round

	/* ---- when ---- */
	const ROUND_REST_S = 72000;    // from the beginning of one comparison to the next: 20 hours
	const STORE_WAITS  = array( 300, 600, 1200, 2400, 3600 );
	const SETUP_WAIT_S = 900;      // the gateway needs an update, a binding, or its secret: looked again after this
	const STOPPED_S    = 3600;     // no run for so long is said on the panel
	const PROMISED_S   = 7200;     // "New changes follow within an hour or two"
	const CHECK_OLD_S  = 129600;   // the last full comparison is older than a day and a half
	const REPLACED_S   = 86400;    // "the store was replaced" sends everything again at most once in this time

	/* ---- reading the billing system ---- */
	const WALK_ASKS   = 3;         // pages a run, and in one day
	const WALK_DAY    = 500;
	const TARGET      = 70;        // estimates a window of days aims for
	const SPAN_MAX    = 366;
	const DAY_PAGES   = 20;        // one day cannot have more pages than this: then it does not filter by day
	const OLDEST      = '1990-01-01';
	const YEARS       = 10;        // read window by window when nothing here names a first year; what is older is one window
	const ID_ASKS     = 5;         // documents by their id: a run, and in one day
	const ID_DAY      = 100;
	const ID_WAIT_S   = 10800;     // a marked estimate waits so long for the ledger's hourly page, which brings it for nothing
	const ID_KNOWN_S  = 3540;      // one that the comparison found behind: the ledger has had that version already
	const ID_AGAIN_S  = 21600;
	const TRIES       = 3;
	const OWN_READ_S  = 300;       // a change made here whose answer was not whole is read after this
	const MARK_TRIES  = 48;        // an invoice's mark that Commission's copy does not answer: looked at hourly, for two days
	const COPY_LATE_S = 120;       // a page stored up to so long after a change made here may have left the billing system before it

	/* ---- the listeners, in one request ---- */
	const HEAR_SEALS  = 5;
	const PAGE_SEAL_S = 1.5;
	const BIG_JSON    = 262144;

	/** The ledger's hourly pass: it comes first when both are due. */
	const LEDGER_HOOK = 'zana_ledger_sync';

	/** Tests: seconds (float) in place of microtime( true ), when this request began, and a source of the billing system (an object, or false for none). */
	public static $clock  = null;
	public static $began  = null;
	public static $origin = null;

	/** What is asked for Commission's copy of the invoices (tests name their own). */
	public static $copies = 'ZCC_Invoice_Copy_Bridge';

	private static $st       = array();   // the job's state, while a run holds the lock
	private static $t_end    = 0.0;
	private static $reserve  = 12.0;
	private static $ask      = null;      // may this run ask the billing system? null: not looked at yet
	private static $source   = null;
	private static $did      = array();
	private static $contacts = array();   // customer id => { email, phone, phone_home, phone_work }
	private static $people   = null;
	private static $mark_key = null;
	private static $cols     = array();   // table => its columns, for this request
	private static $box      = null;
	private static $asides   = 0;
	private static $docs     = array();   // id => whole_doc()'s answer, for this request

	private static $deaf     = false;     // the listeners fell silent for this request
	private static $sealed   = 0;
	private static $spent    = 0.0;
	private static $told     = false;

	/* ─────────────────────────── wiring ─────────────────────────── */

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'boot' ), 6 );   // after the catch-up's 5: its five-minute schedule is there
	}

	/** Off: nothing but reading one autoloaded option (written once, so that no request ever looks it up in vain). */
	public static function boot(): void {
		if ( false === get_option( self::OPTION, false ) && ! self::privacy_view() ) {
			add_option( self::OPTION, 'off', '', true );
		}
		$m = self::mode();
		if ( 'off' !== $m ) {
			add_action( 'http_api_debug', array( __CLASS__, 'on_http' ), 20, 5 );
			add_action( 'zana_ledger_fb_items', array( __CLASS__, 'on_items' ), 30, 2 );   // after Commission's copy (20)
		}
		if ( 'on' === $m ) {
			add_action( self::HOOK, array( __CLASS__, 'tick' ) );
		}
		self::sync_schedule( $m );
	}

	public static function mode(): string {
		$m = (string) get_option( self::OPTION, 'off' );
		return in_array( $m, array( 'on', 'paused' ), true ) ? $m : 'off';
	}

	/** The switch as the database has it this moment: another request may have pressed Off. Not readable: off, so a run stops. */
	private static function mode_now(): string {
		$v = self::raw_option( self::OPTION );
		return in_array( $v, array( 'on', 'paused' ), true ) ? $v : 'off';
	}

	/** An option past every cache; null when it is not there or could not be read. */
	private static function raw_option( string $name ): ?string {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return is_string( $v ) && '' === (string) $wpdb->last_error ? $v : null;
	}

	/** The job is on the schedule exactly while the history is on, its minute between two runs of the catch-up. */
	private static function sync_schedule( string $m ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( 'on' === $m && ! $next ) {
			$at = time() + self::FIRST_S;
			$c  = (int) wp_next_scheduled( ZEST_Desk_Catchup::HOOK );
			if ( $c > time() && $c <= time() + ZEST_Desk_Catchup::INTERVAL ) {
				$at = $c + ( $c + self::FIRST_S > time() + ZEST_Desk_Catchup::INTERVAL ? self::FIRST_S - ZEST_Desk_Catchup::INTERVAL : self::FIRST_S );
			}
			wp_schedule_event( $at, ZEST_Desk_Catchup::SCHEDULE, self::HOOK );
		} elseif ( 'on' !== $m && $next ) {
			self::unschedule();
		}
	}

	/** Also when the app is switched off. */
	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::HOOK );   // the second try of a late run too
		} else {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	private static function set_mode( string $m ): void {
		update_option( self::OPTION, $m, true );
		self::sync_schedule( $m );
	}

	/** The billing system, to read: filter zest_history_source, else FreshBooks when it is connected; null for none. */
	private static function source(): ?ZEST_History_Source {
		if ( null === self::$source ) {
			try {
				$s = null !== self::$origin ? self::$origin : apply_filters( 'zest_history_source', null );
				$s = null === $s && ZEST_History_FreshBooks::connected() ? new ZEST_History_FreshBooks() : $s;
			} catch ( \Throwable $e ) {
				$s = false;
				self::log( 'the billing system could not be set up to be read (' . get_class( $e ) . ')' );
			}
			self::$source = $s instanceof ZEST_History_Source ? $s : false;
		}
		return self::$source instanceof ZEST_History_Source ? self::$source : null;
	}

	/** Is there anything to keep a history of here: a billing system that can be read, or a history that was once turned on? */
	public static function possible(): bool {
		return '' !== self::key_opt()['kid'] || null !== self::source();
	}

	private static function privacy_view(): bool {
		return class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on();
	}

	/* ─────────────────────────── the key and the site ─────────────────────────── */

	/** Eight characters that name the key this site has, and say nothing about it; '' without one. */
	public static function kid(): string {
		$k = ZEST_Docs_Gate::derived_key( 'history-kid' );
		return '' === $k ? '' : substr( hash_hmac( 'sha256', 'kid', $k ), 0, 8 );
	}

	/**
	 * Which site this is: its address, unreadable. A copy of a site is made by replacing the address everywhere in its database;
	 * there is no address here to replace, so the copy finds that it is another site, and pauses. '' without a key.
	 */
	private static function home(): string {
		$k = ZEST_Docs_Gate::derived_key( 'history-home' );
		$u = wp_parse_url( home_url( '/' ) );
		$u = is_array( $u ) ? $u : array();
		$a = strtolower( (string) ( $u['host'] ?? '' ) ) . ( isset( $u['port'] ) ? ':' . (int) $u['port'] : '' ) . '/' . trim( (string) ( $u['path'] ?? '' ), '/' );
		return '' === $k ? '' : substr( hash_hmac( 'sha256', $a, $k ), 0, 32 );
	}

	/** Is this a copy of the live site (its guard is on)? It never writes into the live history. */
	private static function site_copy(): bool {
		return class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active();
	}

	/** { kid, home: what it was turned on with; who, when; again: "Check everything again"; gone: ... and the store has nothing; on; why }. */
	private static function key_opt(): array {
		$k = get_option( self::KEY, array() );
		return array_merge( array( 'kid' => '', 'home' => '', 'who' => 0, 'when' => 0, 'again' => 0, 'gone' => 0, 'on' => 0, 'why' => '' ), is_array( $k ) ? $k : array() );
	}

	/** '' when the history may be sealed and sent from here; else why not: setup | key | host. */
	private static function trouble(): string {
		if ( ! ZEST_Docs_Gate::configured() ) {
			return 'setup';
		}
		$k = self::key_opt();
		if ( '' === $k['kid'] || self::kid() !== $k['kid'] ) {
			return 'key';
		}
		return self::home() === $k['home'] && ! self::site_copy() ? '' : 'host';
	}

	/** It pauses itself and says why; it never turns itself on again. */
	private static function pause_itself( string $why ): void {
		if ( 'on' !== self::mode_now() ) {
			return;
		}
		update_option( self::KEY, array( 'why' => $why ) + self::key_opt(), true );
		self::set_mode( 'paused' );
		ZEST_Desk_Catchup::history_note( 'history_paused', self::words( 'note_' . $why ) );
		self::tell( 0 );   // the note above says how it stands now
		self::log( 'paused itself (' . $why . ')' );
	}

	/* ─────────────────────────── one run ─────────────────────────── */

	public static function tick(): void {
		if ( ! self::others_first() ) {
			self::run();
		}
	}

	/**
	 * WP-Cron runs every due job in one request. The catch-up and the ledger's pass need most of a request's time, and come before
	 * a safety copy: when one of them is due in this very request and has not had its turn, this run waits behind it.
	 */
	private static function others_first(): bool {
		foreach ( array( ZEST_Desk_Catchup::HOOK, self::LEDGER_HOOK ) as $h ) {
			$due = (int) wp_next_scheduled( $h );
			if ( $due > 0 && $due <= self::request_began() && ! doing_action( $h ) ) {
				add_action( $h, array( __CLASS__, 'tick' ), 99 );
				return true;
			}
		}
		return false;
	}

	private static function request_began(): float {
		return null !== self::$began ? (float) self::$began : ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::clock() );
	}

	/** One run. { ran, why: why it did not, or what stopped it ('' the end), and its counts }. Never throws. */
	public static function run(): array {
		global $wpdb;
		$out = array( 'ran' => false, 'why' => '' );
		$had = $wpdb->suppress_errors( true );   // a failed statement holds sealed text and ids at most, and not even those are printed
		try {
			if ( 'on' !== self::mode_now() ) {
				$out['why'] = 'off';
				return $out;
			}
			$began = self::request_began();
			$now   = self::clock();
			if ( $now - $began > self::LATE_S ) {
				// a slow job went first in this request. Not left to the next five minutes, where the same may happen every time
				$out['why'] = 'late';
				if ( ! wp_next_scheduled( self::HOOK, array( 'late' ) ) ) {
					wp_schedule_single_event( time() + self::LATE_AGAIN_S, self::HOOK, array( 'late' ) );
				}
				return $out;
			}
			$no = self::trouble();
			if ( '' !== $no ) {
				self::pause_itself( $no );
				$out['why'] = $no;
				return $out;
			}
			self::$t_end = min( $now + self::RUN_S, $began + self::REQUEST_S );
			$r           = ZEST_Desk_Catchup::locked( self::LOCK, static function () {
				return self::run_locked();
			}, self::LOCK_TTL, 0, true );
			if ( null === $r ) {
				$out['why'] = 'busy';
				return $out;
			}
			return $r;
		} catch ( \Throwable $e ) {
			self::log( 'a run stopped on ' . get_class( $e ) );
			$out['why'] = 'error';
			try {
				self::$st         = self::state( true );
				self::$st['last'] = array( 'at' => self::now(), 'why' => 'error' );   // so the panel can say it
				self::look( true );
				self::save();
			} catch ( \Throwable $x ) {
				self::log( 'and could not be written down (' . get_class( $x ) . ')' );
			}
			return $out;
		} finally {
			$wpdb->suppress_errors( $had );
		}
	}

	private static function run_locked(): array {
		self::$st     = self::state( true );
		self::$ask    = null;
		self::$box    = null;
		self::$cols   = array();
		self::$people = null;
		self::$did    = array( 'new' => 0, 'changed' => 0, 'same' => 0, 'older' => 0, 'bad' => 0, 'asks' => 0, 'ids' => 0 );
		$table        = self::ensure_table();
		$why          = '' === $table ? 'table' : self::pressed( 'made' === $table );
		if ( '' === $why ) {
			$why = self::steps();
		}
		self::$st['last'] = array( 'at' => self::now(), 'why' => $why ) + self::$did;
		if ( '' === $why ) {
			self::$st['wait'] = array( 'why' => '', 'until' => 0, 'n' => 0 );
		}
		if ( self::$st['full'] && self::$st['checked'] > 0 && ( self::$st['walk']['done'] > 0 || self::$st['walk']['stopped'] > 0 ) ) {
			self::$st['full'] = false;   // from here on the limit of a day counts
			self::$st['redo'] = 0;
		}
		self::look( ! in_array( $why, array( '', 'time', 'brake' ), true ) );
		self::save();
		$c = array_filter( self::$did );
		if ( $c || ! in_array( $why, array( '', 'time', 'wait' ), true ) ) {
			self::log( 'run: ' . ( $c ? implode( ', ', array_map( static function ( $n, $v ) {
				return $n . ' ' . $v;
			}, array_keys( $c ), $c ) ) : 'nothing' ) . ( '' !== $why ? ' (' . $why . ')' : '' ) . ( '' !== self::$st['round']['stage'] ? '; at ' . self::$st['round']['stage'] . ' ' . self::$st['round']['cursor'] : '' ) );
		}
		return array( 'ran' => true, 'why' => $why ) + self::$did;
	}

	/** What happened since the last run that begins something anew: the site's table was lost; a person asked. '' or why it stops. */
	private static function pressed( bool $made ): string {
		if ( $made && self::$st['round']['n'] > 0 ) {
			// everything is offered again; the store answers "same" or "older" for what it has
			self::$st['round']   = self::fresh_round( self::$st['round']['n'] );
			self::$st['full']    = true;
			self::$st['checked'] = 0;
			self::$st['redo']    = self::now();
			self::log( 'the site\'s own table was not there: everything is compared again' );
		}
		// noted while the server's clock was ahead: as of now (true_at first: MySQL reads the new value of a column set before)
		$now = self::now();
		self::put_sql( 'UPDATE ' . self::table() . " SET true_at = CASE WHEN true_at > {$now} THEN {$now} ELSE true_at END, ver = ver + 1, own_at = {$now} WHERE own_at > {$now}" );
		$k = self::key_opt();
		if ( (int) $k['again'] > self::$st['again'] ) {
			$gone = (int) $k['gone'] >= (int) $k['again'];
			if ( ! self::forget_marks( $gone, $gone ) ) {
				return 'read';
			}
			self::start_over();
			self::$st['redo']  = (int) $k['again'];
			self::$st['again'] = (int) $k['again'];
			self::$st['wait']  = array( 'why' => '', 'until' => 0, 'n' => 0 );
			self::save();
		}
		if ( (int) $k['on'] <= self::$st['on'] ) {
			return '';
		}
		// Turned on again: what changed meanwhile was not heard, so all is compared now (quickly: what the store has is passed over).
		// Where Off had emptied the outbox in the middle of the walk, its pages are read again rather than each estimate by its id
		$left = 0 === self::$st['walk']['done'] && '' !== self::$st['walk']['to'] ? self::number( 'SELECT COUNT(*) AS n FROM ' . self::table() . " WHERE want = 1 AND kind = 'e'" ) : 0;
		if ( null === $left ) {
			return 'read';
		}
		self::$st['on']       = (int) $k['on'];
		self::$st['round']    = self::fresh_round( (int) self::$st['round']['n'] );
		self::$st['wait']     = array( 'why' => '', 'until' => 0, 'n' => 0 );   // the store is asked now, not at the end of its rest
		self::$st['replaced'] = 0;                                              // a person has looked: "twice in one day" counts from here
		if ( $left > 0 ) {
			self::walk_anew();
		}
		return '';
	}

	/** The run's parts. '' or why it stopped: time | wait | off | read | brake | reader | restart. */
	private static function steps(): string {
		if ( self::$st['wait']['until'] > self::now() ) {
			return 'wait';
		}
		self::$st['reader'] = class_exists( 'ZEST_Sealed' ) && ZEST_Sealed::on();
		if ( ! self::$st['reader'] ) {
			return 'reader';   // gate codes cannot be found now: nothing is sealed or sent
		}
		if ( 0 === self::$st['walk']['done'] && self::may_ask() ) {
			self::$reserve = self::ROUND_KEEP_S;
			$w             = self::three();
			if ( ! in_array( $w, array( '', 'time', 'brake' ), true ) ) {
				return $w;
			}
			$w = self::walk();
			if ( '' !== $w ) {
				return $w;
			}
		}
		self::$reserve = self::PUT_MIN_S;
		return self::three();
	}

	/** The outbox, the documents marked to be read, the round: the first that must stop stops the others (the day's limit alone does not). */
	private static function three(): string {
		$brake = '';
		foreach ( array( 'send_box', 'read_marked', 'round_on' ) as $part ) {
			$w = self::$part();
			if ( 'brake' === $w ) {
				$brake = $w;
			} elseif ( '' !== $w ) {
				return $w;
			}
		}
		return $brake;
	}

	/* ─────────────────────────── how far the job is ─────────────────────────── */

	private static function state( bool $fresh = false ): array {
		if ( $fresh ) {
			ZEST_Desk_Catchup::fresh_option( self::STATE );
		}
		$s = get_option( self::STATE, array() );
		$s = is_array( $s ) ? $s : array();
		$d = array(
			'epoch'    => '',       // which database the store is, and how far it had got
			'seq'      => 0,
			'again'    => 0,        // the last "Check everything again" it has answered
			'on'       => 0,        // the last press of On it has seen
			'checked'  => 0,        // when a round last ended since everything was begun; 0: the first is still on
			'full_at'  => 0,        // when a round last ended, whatever was begun anew since
			'redo'     => 0,        // since when everything is compared or sent again; 0: it is not
			'bad'      => 0,        // since when it is not up to date; 0: it is
			'looked'   => 0,
			'full'     => true,     // a full round is on: no daily limit
			'replaced' => 0,        // when the store was last found replaced or put back
			'more'     => false,    // the store has more documents than it ever confirmed to this site: this round sends the deleted ones too
			'reader'   => true,
			'wait'     => array( 'why' => '', 'until' => 0, 'n' => 0 ),
			'out'      => array( 'day' => '', 'n' => 0 ),
			'round'    => self::fresh_round( 0 ),
			'walk'     => self::fresh_walk(),
			'ids'      => array( 'day' => '', 'n' => 0 ),
			'last'     => array( 'at' => 0, 'why' => '' ),
		);
		foreach ( $d as $k => $v ) {
			$x       = $s[ $k ] ?? $v;
			$s[ $k ] = is_array( $v ) ? array_merge( $v, is_array( $x ) ? $x : array() ) : ( gettype( $v ) === gettype( $x ) ? $x : $v );
		}
		// written while the server's clock was ahead: no rest is longer than a day, and nothing was done later than now
		$now                 = self::now();
		$s['wait']['until']  = $s['wait']['until'] > $now + HOUR_IN_SECONDS ? 0 : $s['wait']['until'];
		$s['walk']['until']  = $s['walk']['until'] > $now + DAY_IN_SECONDS ? 0 : $s['walk']['until'];
		$s['round']['began'] = $s['round']['ended'] > 0 && $s['round']['began'] > $now + HOUR_IN_SECONDS ? 1 : min( $s['round']['began'], $now );
		foreach ( array( 'checked', 'full_at', 'replaced', 'redo', 'bad', 'looked' ) as $k ) {
			$s[ $k ] = min( $s[ $k ], $now );
		}
		$s['last']['at'] = min( (int) $s['last']['at'], $now );
		return $s;
	}

	private static function save(): void {
		update_option( self::STATE, self::$st, false );
	}

	/** did: the stages this round has finished; inv: '' | done | loading | absent (Commission's copy of the invoices). */
	private static function fresh_round( int $n ): array {
		return array( 'n' => $n, 'stage' => '', 'cursor' => 0, 'began' => 0, 'ended' => 0, 'did' => array(), 'inv' => '' );
	}

	/** cap: while a day that cannot be read is looked for, no window has more days than this; 0: none is looked for. */
	private static function fresh_walk(): array {
		return array( 'list' => 0, 'floor' => '', 'top' => '', 'to' => '', 'span' => self::SPAN_MAX, 'cap' => 0, 'page' => 1, 'done' => 0, 'stopped' => 0, 'until' => 0, 'fails' => 0, 'odd' => 0, 'why' => '', 'n' => 0, 'day' => '', 'today' => 0 );
	}

	/** The walk from its beginning; the limits and rests towards the billing system go on. */
	private static function walk_anew(): void {
		self::$st['walk'] = array_merge( self::fresh_walk(), array_intersect_key( self::$st['walk'], array_flip( array( 'n', 'day', 'today', 'until', 'fails' ) ) ) );
	}

	/** A new full round and a new walk. */
	private static function start_over(): void {
		self::$st['round'] = self::fresh_round( self::$st['round']['n'] );
		self::walk_anew();
		self::$st['full']    = true;
		self::$st['checked'] = 0;
	}

	/* ─────────────────────────── small things ─────────────────────────── */

	private static function clock(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	private static function now(): int {
		return (int) self::clock();
	}

	/** Seconds this run still has. */
	private static function left(): float {
		return self::$t_end - self::clock();
	}

	private static function log( string $words ): void {
		error_log( 'Zorderz Estimates (history): ' . $words . '.' );
	}

	/** Tests: a new request. */
	public static function flush(): void {
		self::$st       = array();
		self::$ask      = null;
		self::$source   = null;
		self::$contacts = array();
		self::$people   = null;
		self::$cols     = array();
		self::$box      = null;
		self::$asides   = 0;
		self::$docs     = array();
		self::$deaf     = false;
		self::$sealed   = 0;
		self::$spent    = 0.0;
		self::$told     = false;
		self::$mark_key = null;
	}
}
