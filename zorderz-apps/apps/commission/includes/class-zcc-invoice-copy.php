<?php
/**
 * ZCC_Invoice_Copy: Commission's own copy of the billing system's invoices, lines and all.
 *
 * WHY
 * ---
 * A count over a year pages the billing system while a person waits, and it stops when that system is down. The
 * Assistant's ledger already reads every new and changed invoice once an hour and hands each page on as it read it
 * (action `zana_ledger_fb_items`). This class keeps those invoices, so a count can be made from the site's own database
 * with the very same rules: ZCC_FreshBooks::with_source( 'copy', … ) swaps where the invoices are read, nothing else.
 *
 * THE SWITCH (option zcc_invoice_copy; Settings, Commission, Invoice copy)
 * -----------------------------------------------------------------------
 *   off      The default, and what any word it does not know means. Nothing is stored, walked, compared or answered.
 *   shadow   "Keep it, compare only". The copy is filled and kept current. Counts are still read live, and a live count
 *            is compared with the same count from the copy (ZCC_Copy_Check).
 *   on       Counts are answered from the copy while it is trusted, and read live in the same call when it is not. Once
 *            in a while an answer is counted again live, in the background, and compared. While the billing system cannot
 *            be read, a count of what was SOLD may come from a copy that is only old (stale_from()), and says so.
 * Commission, piece-rate pay, month locks, REST and every screen read the billing system live, whatever the switch says.
 * The constant ZCC_INVOICE_COPY = false (wp-config.php) keeps it off.
 *
 * WHAT IS KEPT
 * ------------
 * One row per invoice ({prefix}zcc_invoice_copy, db/migrate-1.1.0.php): the billing system's own object as JSON, with
 * every gate, lockbox, alarm, door or keypad code replaced by the words "[gate code sealed]" (seal(); no code is ever
 * written in plain text, and where codes cannot be found nothing is stored), plus the few columns a window is picked
 * by. An older read never overwrites a newer one.
 *
 * HOW IT IS FILLED
 * ----------------
 *   1. The ledger's hook: every page of invoices its hourly pass reads. No request of our own. A write that fails marks
 *      the copy dirty; nothing is ever thrown back into the ledger.
 *   2. One walk through the history, in WP-Cron only: the main list, then archived, then deleted invoices, a date window
 *      small enough to fit on one page a request, at most BUDGET seconds a step, the cursor saved after every request.
 *
 * TRUST (trusted(), why_code(), why_not())
 * ----------------------------------------
 * The copy answers only when codes can be sealed, the walk finished, no write failed since that walk began, and the
 * ledger caught up with the billing system within FRESH_S. A copy that is only kept while this app runs can miss a read,
 * so a heartbeat is written while the app is listening; a ledger read that no heartbeat covers marks the copy dirty and
 * the history is walked again. When another account of the billing system is connected, everything stored is thrown away
 * and the walk begins anew.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Invoice_Copy {

	const SCHEMA          = '1';
	const SWITCH_OPTION   = 'zcc_invoice_copy';          // off | shadow | on (autoloaded: all a request reads while it is off)
	const DB_OPTION       = 'zcc_invoice_copy_db';       // the schema the table was made at
	const WALK_OPTION     = 'zcc_invoice_copy_walk';     // the history walk: its cursor, when it finished, what it learned
	const DIRTY_OPTION    = 'zcc_invoice_copy_dirty';    // why it must be walked again: { since, last, why, count }
	const HB_OPTION       = 'zcc_invoice_copy_hb';       // when the copy was last listening (unix)
	const HOOK_OPTION     = 'zcc_invoice_copy_hook';     // what the ledger handed over: counts only
	const AUTOPAID_OPTION = 'zcc_invoice_copy_autopaid'; // when an automatically paid invoice was first stored (unix)
	const LOCK_OPTION     = 'zcc_invoice_copy_lock';
	const CRON_HOOK       = 'zcc_invoice_copy_walk';

	/** The Assistant's ledger: its state, its hourly event, and the options row it holds while it reads. */
	const ZANA_STATE     = 'zana_ledger_state';
	const ZANA_CRON_HOOK = 'zana_ledger_sync';
	const ZANA_LOCK      = 'zana_ledger_lock';

	/** The words the switch understands. Anything else, and nothing at all, is off. */
	const SWITCH_ON     = array( 'on', 'yes', '1', 'true', 'enabled' );
	const SWITCH_SHADOW = array( 'shadow', 'paused' );

	const EARLIEST     = '1990-01-01';        // the first day the walk asks about
	const FLOOR_YEARS  = 10;                  // years read a window at a time when the ledger names no first year
	const LISTS        = array( 0, 2, 1 );    // the billing system's main list (no filter), archived (2), deleted (1)
	const STEP_EVERY   = 120;                 // seconds between walk steps
	const BACKOFF      = 3600;                // ... after FAIL_LIMIT failed steps in a row
	const FAIL_LIMIT   = 5;
	const BUDGET       = 25;                  // seconds of reading a step (a host ends a web request near 60 to 80)
	const MIN_LEFT     = 8;                   // never start a request with less than this left of the budget
	const PAGE_TIMEOUT = 20;
	const PER_PAGE     = 100;                 // the billing system's own cap
	const TARGET       = 70;                  // invoices a window aims for (a page holds 100)
	const MAX_SPAN     = 366;                 // days
	const LOCK_S       = 300;                 // a lock older than this belongs to a step the host stopped
	const FRESH_S      = 10800;               // the ledger caught up within 3 hours
	const HB_EVERY     = 300;                 // the heartbeat is checked and written at most every 5 minutes
	const HB_GAP_S     = 900;                 // a ledger read more than 15 minutes after the last heartbeat went unheard
	const HB_AHEAD_S   = 300;                 // a ledger stamp more than 5 minutes after now is another clock: ignored
	const READ_MEM       = 0.8;               // a read stops, and fails, at this share of PHP's memory: a count is then made live
	const RECENT_DAYS    = 7;                 // a window this new, running to today, is read live ...
	const RECENT_FRESH_S = 900;               // ... unless the ledger caught up within 15 minutes
	const STALE_MAX_S    = 1209600;           // 14 days: the oldest copy a count may come from while the billing system cannot be read

	/** The orders the walk measures on every page it reads; the reader uses the first one with no break in it. */
	const ORDER_RULES = array( 'date_id', 'id', 'date_number' );

	/**
	 * Injected in tests: an object with list_invoices_page() (false = not connected), "now", "in a background job", "a
	 * staging copy", "the ledger is here", a step's budget in seconds and its most requests, a read's share of the memory,
	 * the billing account's mark.
	 */
	public static $fb           = null;
	public static $now          = null;
	public static $in_cron      = null;
	public static $staging      = null;
	public static $ledger_here  = null;
	public static $budget       = null;
	public static $max_requests = null;
	public static $read_mem     = null;
	public static $account      = null;

	private static $lock_stamp = '';

	/* ─────────────────────────── wiring ─────────────────────────── */

	public static function init(): void {
		add_action( 'zana_ledger_fb_items', array( __CLASS__, 'on_items' ), 20, 2 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'walk_step' ) );
		add_action( 'init', array( __CLASS__, 'heartbeat' ), 1 );   // before ensure_scheduled(), so a gap it finds schedules the walk
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( self::ZANA_CRON_HOOK, array( __CLASS__, 'heartbeat_before_pass' ), 1 );   // before the ledger's own pass (10)
		add_filter( 'zdz_export_skip_table_suffixes', array( __CLASS__, 'export_skip_table' ) );
		add_filter( 'zdz_export_non_portable_option_patterns', array( __CLASS__, 'export_non_portable' ) );
	}

	/**
	 * The company data export leaves the copy behind: it is read again from the billing system wherever it is switched on.
	 * What is known about the walk stays behind with it, so no other install can take an empty table for a finished copy.
	 * The switch itself, the business's own choice, travels.
	 */
	public static function export_skip_table( $suffixes ): array {
		return array_merge( (array) $suffixes, array( 'zcc_invoice_copy' ) );
	}

	public static function export_non_portable( $patterns ): array {
		return array_merge( (array) $patterns, array( '/^zcc_invoice_copy_/' ) );
	}

	/* ─────────────────────────── the switch ─────────────────────────── */

	/** The switch as every part of the copy reads it: 'on' | 'shadow' | 'off'. */
	public static function switch_state(): string {
		if ( defined( 'ZCC_INVOICE_COPY' ) && false === ZCC_INVOICE_COPY ) {
			return 'off';
		}
		$v = function_exists( 'get_option' ) ? get_option( self::SWITCH_OPTION, '' ) : '';
		$v = is_bool( $v ) ? ( $v ? '1' : '' ) : ( is_scalar( $v ) ? strtolower( trim( (string) $v ) ) : '' );
		if ( in_array( $v, self::SWITCH_ON, true ) ) {
			return 'on';
		}
		return in_array( $v, self::SWITCH_SHADOW, true ) ? 'shadow' : 'off';
	}

	public static function off(): bool {
		return 'off' === self::switch_state();
	}

	/** The copy is kept and compared, but no answer is taken from it ("Paused"). */
	public static function shadow_only(): bool {
		return 'shadow' === self::switch_state();
	}

	/**
	 * Turn the switch ('off' | 'shadow' | 'on'). The caller checks the capability and the nonce (ZCC_Admin). Switching off
	 * stops the walk and any waiting re-check and leaves the rows; switching on after a time off walks the history again,
	 * because nothing was heard meanwhile.
	 *
	 * @return array { ok: bool, state: string, error: string }
	 */
	public static function set_switch( string $want ): array {
		$no = static function ( string $why ) {
			return array( 'ok' => false, 'state' => self::switch_state(), 'error' => $why );
		};
		if ( ! in_array( $want, array( 'off', 'shadow', 'on' ), true ) || ! function_exists( 'update_option' ) ) {
			return $no( __( 'Nothing was changed.', 'zorderz' ) );
		}
		if ( 'off' !== $want ) {
			if ( defined( 'ZCC_INVOICE_COPY' ) && false === ZCC_INVOICE_COPY ) {
				return $no( __( 'The invoice copy is switched off in wp-config.php (ZCC_INVOICE_COPY), so it cannot be switched on here.', 'zorderz' ) );
			}
			if ( ! self::can_seal() ) {
				return $no( __( 'Gate and door codes cannot be sealed on this site, so invoices cannot be kept. Nothing was changed.', 'zorderz' ) );
			}
			if ( ! self::ensure_table() ) {
				return $no( __( 'The table for the invoice copy could not be made. Nothing was changed.', 'zorderz' ) );
			}
		}
		$was = self::switch_state();
		update_option( self::SWITCH_OPTION, $want, true );
		if ( $want !== self::switch_state() ) {
			return $no( __( 'The setting could not be saved.', 'zorderz' ) );
		}
		if ( 'off' === $want ) {
			self::stop();
		} elseif ( 'off' === $was ) {
			if ( self::walk_begun() ) {
				self::mark_dirty( 'switched_off' );   // what the ledger read meanwhile was not kept
			}
			update_option( self::HB_OPTION, self::now(), true );
			self::ensure_scheduled();
		}
		return array( 'ok' => true, 'state' => $want, 'error' => '' );
	}

	/** No walk step and no re-check left waiting. */
	private static function stop(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		if ( class_exists( 'ZCC_Copy_Check' ) ) {
			ZCC_Copy_Check::stop();
		}
	}

	/** The app is switched off: nothing listens from now on, so the copy is not trusted again until a new walk. */
	public static function on_deactivate(): void {
		try {
			if ( self::walk_begun() ) {
				self::mark_dirty( 'deactivated' );
			}
			self::stop();   // after: mark_dirty() may schedule a step
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Delete every stored invoice and everything known about the walk and the checks. Only while the switch is off.
	 *
	 * @return array { ok: bool, error: string }
	 */
	public static function forget(): array {
		if ( ! self::off() ) {
			return array( 'ok' => false, 'error' => __( 'Switch the invoice copy off first.', 'zorderz' ) );
		}
		if ( ! self::empty_table() ) {
			return array( 'ok' => false, 'error' => __( 'The stored invoices could not be deleted.', 'zorderz' ) );
		}
		foreach ( array( self::WALK_OPTION, self::DIRTY_OPTION, self::HB_OPTION, self::HOOK_OPTION, self::AUTOPAID_OPTION ) as $o ) {
			delete_option( $o );
		}
		if ( class_exists( 'ZCC_Copy_Check' ) ) {
			ZCC_Copy_Check::forget();
		}
		return array( 'ok' => true, 'error' => '' );
	}

	/** Throw away every stored invoice. False when the database would not. */
	private static function empty_table(): bool {
		global $wpdb;
		return ! self::ready() || ! is_object( $wpdb )
			|| false !== $wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table() is $wpdb->prefix plus a fixed name
	}

	/**
	 * May the count verb answer from the copy now? '' = yes (switched on and trusted), else the word the answer carries as
	 * source_why: 'off' | 'shadow' | 'untrusted'. Nothing else in the app asks this.
	 */
	public static function may_answer(): string {
		$sw = self::switch_state();
		if ( 'on' !== $sw ) {
			return $sw;
		}
		return self::trusted() ? '' : 'untrusted';
	}

	/**
	 * May the count of what was sold come from the copy although $why (may_answer()'s word, or 'recent') says to read the
	 * billing system, because that system itself could not be read? The time the copy is complete up to (unix), or null
	 * for no. Yes only when the copy's AGE is the one thing against it: it is trusted and the window is recent, or it is
	 * stale and no older than STALE_MAX_S. Never while it is off, only compared, loading, dirty or not sealed, and not for a
	 * window that starts after the day the copy reaches ($date_start, Y-m-d): of that it knows nothing, and 0 would be a
	 * guess. Only for an asker that will show the time. Never throws.
	 */
	public static function stale_from( string $why, string $date_start ): ?int {
		try {
			if ( 'on' !== self::switch_state() || ! in_array( $why, array( 'untrusted', 'recent' ), true ) || ! in_array( self::why_code(), array( '', 'stale' ), true ) ) {
				return null;
			}
			$at  = self::caught_up_at();
			$day = self::day( $date_start );
			if ( null === $at || '' === $day || self::now() - $at > self::STALE_MAX_S ) {
				return null;
			}
			return $day > self::day_at( $at ) ? null : $at;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Is a window too new for the copy? It runs to today (or has no end), starts within the last RECENT_DAYS, and the
	 * ledger last caught up more than RECENT_FRESH_S ago: the newest invoices are most of such an answer, and reading
	 * them live is a page or two.
	 */
	public static function recent_window( string $date_min, string $date_max ): bool {
		$now    = self::now();
		$today  = self::day_at( $now );
		$max    = self::day( $date_max );
		$caught = self::caught_up_at();
		return ( '' === $max || $max >= $today )
			&& self::day( $date_min ) >= gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) - self::RECENT_DAYS * 86400 )
			&& ( null === $caught || $now - $caught > self::RECENT_FRESH_S );
	}

	/* ─────────────────────────── the table ─────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? $wpdb->prefix : 'wp_' ) . 'zcc_invoice_copy';
	}

	/** The table is there, at today's schema. */
	public static function ready(): bool {
		return function_exists( 'get_option' ) && self::SCHEMA === (string) get_option( self::DB_OPTION, '' );
	}

	private static function ensure_table(): bool {
		return self::ready() || self::install();
	}

	/** Make the table through the app's own migration. True when it is there afterwards. */
	public static function install(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return false;
		}
		$file = ( defined( 'ZCC_DIR' ) ? ZCC_DIR : dirname( __DIR__ ) . '/' ) . 'db/migrate-1.1.0.php';
		if ( ! function_exists( 'zcc_migrate_1_1_0' ) && is_file( $file ) ) {
			require_once $file;
		}
		if ( ! function_exists( 'zcc_migrate_1_1_0' ) ) {
			return false;
		}
		zcc_migrate_1_1_0();
		$table = self::table();
		$like  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) !== $table ) {
			return false;
		}
		update_option( self::DB_OPTION, self::SCHEMA, true );
		return true;
	}

	/* ─────────────────────────── sealing ─────────────────────────── */

	/** Can gate, lockbox, alarm, door and keypad codes be found here? Without that nothing is stored. */
	public static function can_seal(): bool {
		try {
			return class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'find' ) && method_exists( 'ZDZ_Sealed', 'label' )
				&& ( ! method_exists( 'ZDZ_Sealed', 'ready' ) || (bool) ZDZ_Sealed::ready() );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** One invoice with every code in it replaced by its "[gate code sealed]" words: every string, at any depth. Throws when it cannot. */
	public static function seal( array $inv ): array {
		if ( ! self::can_seal() ) {
			throw new \RuntimeException( 'Codes cannot be sealed here.' );
		}
		return self::seal_deep( $inv );
	}

	private static function seal_deep( $v ) {
		if ( is_string( $v ) ) {
			return self::seal_text( $v );
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) {
				if ( is_string( $x ) || is_array( $x ) ) {
					$v[ $k ] = self::seal_deep( $x );
				}
			}
		}
		return $v;
	}

	/** One text. A door SIZE is not a code: a "door" span counts only when its words say code, pin, combo or key. */
	private static function seal_text( string $s ): string {
		if ( preg_match( '/^[0-9 .,:\/+-]*$/D', $s ) || ( method_exists( 'ZDZ_Sealed', 'might_have_code' ) && ! ZDZ_Sealed::might_have_code( $s ) ) ) {
			return $s;   // a number, an amount, a date or a phone alone names no code
		}
		foreach ( array_reverse( (array) ZDZ_Sealed::find( $s ) ) as $h ) {
			$words = substr( $s, (int) $h[0], (int) $h[1] );
			if ( 'door' === $h[2] && ! preg_match( '/code|pin|combo|key/i', $words ) ) {
				continue;
			}
			$s = substr( $s, 0, (int) $h[0] ) . ZDZ_Sealed::label( $h[2] ) . substr( $s, (int) $h[0] + (int) $h[1] );
		}
		return $s;
	}

	/* ─────────────────────────── the ledger's hook ─────────────────────────── */

	/**
	 * The ledger hands over one page it has read ('invoices' | 'estimates', the documents as the billing system returned
	 * them, lines included). Invoices are stored; estimates are not. Never throws: a page that could not be kept marks the
	 * copy dirty.
	 */
	public static function on_items( $kind = '', $items = array() ): void {
		try {
			if ( 'invoices' !== $kind || ! is_array( $items ) || ! $items || self::off() ) {
				return;
			}
			if ( ! self::can_seal() ) {
				if ( self::walk_begun() ) {   // before any walk began the walk itself will read this page
					self::mark_dirty( 'seal' );
				}
				return;
			}
			if ( ! self::ensure_table() ) {
				self::mark_dirty( 'table' );
				return;
			}
			$r = self::store( $items, 'hook' );
			if ( $r['failed'] > 0 ) {
				self::mark_dirty( 'write' );
			}
			$h = get_option( self::HOOK_OPTION, array() );
			$h = is_array( $h ) ? $h : array();
			$h['pages']   = (int) ( $h['pages'] ?? 0 ) + 1;
			$h['last_at'] = self::now();
			foreach ( array( 'written', 'same', 'older', 'failed' ) as $k ) {
				$h[ $k ] = (int) ( $h[ $k ] ?? 0 ) + (int) $r[ $k ];
			}
			update_option( self::HOOK_OPTION, $h, false );
		} catch ( \Throwable $e ) {
			error_log( 'Commission invoice copy: a page of the hourly read could not be stored (' . get_class( $e ) . ').' );
			try {
				self::mark_dirty( 'write' );
			} catch ( \Throwable $e2 ) {
				return;   // nothing more can be done here; the ledger must carry on
			}
		}
	}

	/* ─────────────────────────── writing ─────────────────────────── */

	/**
	 * Upsert invoices, each sealed first (one that cannot be sealed is a failure, never stored). One SELECT for what is
	 * held, then an INSERT for a new id, an UPDATE for a changed one (only while the held row is not newer), nothing for an
	 * identical one. The database's own error printing is off meanwhile, so a failed write never puts a customer's row in
	 * a log; it is still counted.
	 *
	 * @return array { written, same, older, skipped, failed }
	 */
	public static function store( array $items, string $source ): array {
		global $wpdb;
		$out = array( 'written' => 0, 'same' => 0, 'older' => 0, 'skipped' => 0, 'failed' => 0 );
		if ( ! self::can_seal() ) {
			$out['failed'] = count( $items );
			return $out;
		}
		$quiet = is_object( $wpdb ) && method_exists( $wpdb, 'suppress_errors' );
		$prev  = $quiet ? $wpdb->suppress_errors( true ) : null;
		try {
			return self::store_sealed( $items, $source, $out );
		} finally {
			if ( $quiet ) {
				$wpdb->suppress_errors( (bool) $prev );
			}
		}
	}

	private static function store_sealed( array $items, string $source, array $out ): array {
		global $wpdb;
		$rows = array();
		foreach ( $items as $inv ) {
			$id = is_array( $inv ) ? self::id_of( $inv ) : 0;
			if ( $id <= 0 ) {
				$out['skipped']++;
				continue;
			}
			try {
				$rows[ $id ] = self::row_from( $id, self::seal( $inv ), $source );   // a page that repeats an id: the later one wins
			} catch ( \Throwable $e ) {
				$out['failed']++;
			}
		}
		if ( ! $rows ) {
			return $out;
		}
		$table = self::table();
		$ids   = implode( ',', array_map( 'intval', array_keys( $rows ) ) );
		$have  = $wpdb->get_results( "SELECT invoice_id, fb_updated, doc_hash FROM {$table} WHERE invoice_id IN ({$ids})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix plus a fixed name, $ids are integers
		if ( '' !== (string) $wpdb->last_error || ! is_array( $have ) ) {
			$out['failed'] += count( $rows );
			return $out;
		}
		$held = array();
		foreach ( $have as $h ) {
			$held[ (int) $h['invoice_id'] ] = $h;
		}
		$auto = false;
		foreach ( $rows as $id => $row ) {
			$auto = $auto || self::autopaid( (string) $row['v3_status'] );
			if ( isset( $held[ $id ] ) ) {
				if ( (string) $held[ $id ]['doc_hash'] === $row['doc_hash'] ) {
					$out['same']++;
				} elseif ( '' !== $row['fb_updated'] && strcmp( $row['fb_updated'], (string) $held[ $id ]['fb_updated'] ) < 0 ) {
					$out['older']++;
				} else {
					$out[ false === self::update_row( $row ) ? 'failed' : 'written' ]++;   // 0 rows: a newer read landed in between, and stays
				}
				continue;
			}
			if ( false !== $wpdb->insert( $table, $row ) ) {
				$out['written']++;
				continue;
			}
			// Another request stored it since the SELECT, or the insert really failed: a row that is still not there is a failure.
			$n = self::update_row( $row );
			$out[ false !== $n && ( $n > 0 || self::held( $id ) ) ? 'written' : 'failed' ]++;
		}
		if ( $auto && 0 === (int) get_option( self::AUTOPAID_OPTION, 0 ) ) {
			update_option( self::AUTOPAID_OPTION, self::now(), false );
		}
		return $out;
	}

	private static function row_from( int $id, array $inv, string $source ): array {
		// Plain ASCII, so a database with a 3-byte character set never refuses a customer's emoji.
		$json = json_encode( $inv, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR );
		$day  = self::day( $inv['create_date'] ?? '' );
		$real = '' !== $day && checkdate( (int) substr( $day, 5, 2 ), (int) substr( $day, 8, 2 ), (int) substr( $day, 0, 4 ) );   // a strict database refuses a day that does not exist
		$text = static function ( $v, int $max ) {
			return substr( trim( is_scalar( $v ) ? (string) $v : '' ), 0, $max );
		};
		return array(
			'invoice_id'  => $id,
			'create_date' => $real ? $day : null,
			'date_paid'   => $text( $inv['date_paid'] ?? '', 25 ),
			'v3_status'   => $text( $inv['v3_status'] ?? '', 30 ),
			'status'      => (int) ( $inv['status'] ?? 0 ),
			'vis_state'   => (int) ( $inv['vis_state'] ?? 0 ),
			'fb_updated'  => $text( $inv['updated'] ?? '', 25 ),
			'doc_json'    => $json,
			'doc_hash'    => sha1( $json ),
			'source'      => substr( $source, 0, 8 ),
			'stored_at'   => self::now(),
		);
	}

	/** UPDATE one row, only while the held one is not newer. Rows changed, or false on a database error. */
	private static function update_row( array $row ) {
		global $wpdb;
		$set = array();
		foreach ( $row as $c => $v ) {
			if ( 'invoice_id' === $c ) {
				continue;
			}
			$set[] = null === $v ? "{$c} = NULL" : $wpdb->prepare( is_int( $v ) ? "{$c} = %d" : "{$c} = %s", $v ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $c is a column name fixed in row_from(), $v is prepared here
		}
		$sql = 'UPDATE ' . self::table() . ' SET ' . implode( ', ', $set )
			. $wpdb->prepare( " WHERE invoice_id = %d AND ( fb_updated = '' OR %s = '' OR fb_updated <= %s )", $row['invoice_id'], $row['fb_updated'], $row['fb_updated'] );
		$n   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a fixed table name, and every value prepared above
		return false === $n ? false : (int) $n;
	}

	private static function held( int $id ): bool {
		global $wpdb;
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE invoice_id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table() is $wpdb->prefix plus a fixed name
		return (int) $n > 0 && '' === (string) $wpdb->last_error;
	}

	/* ─────────────────────────── dirty ─────────────────────────── */

	public static function dirty(): array {
		$d = function_exists( 'get_option' ) ? get_option( self::DIRTY_OPTION, array() ) : array();
		return array_merge( array( 'since' => 0, 'last' => 0, 'why' => '', 'count' => 0, 'from' => 0, 'to' => 0 ), is_array( $d ) ? $d : array() );
	}

	/**
	 * Something was not kept: the copy is not trusted until a walk that BEGINS after this has finished. `last` only moves
	 * forward, so a walk step and the hook writing at once can never lose a failure.
	 *
	 * @param string $why  write | table | seal | missed | switched_off | deactivated
	 * @param int    $from With 'missed': the last heartbeat before the read nobody heard (unix) ...
	 * @param int    $to   ... and that read.
	 */
	public static function mark_dirty( string $why, int $from = 0, int $to = 0 ): void {
		$d   = self::dirty();
		$now = self::now();
		if ( empty( $d['since'] ) || (int) $d['last'] < (int) self::walk()['done_started_at'] ) {
			$d['since'] = $now;   // everything before was covered by the last finished walk
		}
		$d['last']  = max( (int) $d['last'], $now );
		$d['why']   = $why;
		$d['count'] = (int) $d['count'] + 1;
		$d['from']  = $from;
		$d['to']    = $to;
		update_option( self::DIRTY_OPTION, $d, true );
		self::ensure_scheduled();
	}

	/** Dirty: something was not kept since the last finished walk began (or ever, while none has finished), or it is not ours. */
	private static function is_dirty( array $w, array $d ): bool {
		return ( (int) $d['last'] > 0 && (int) $d['last'] >= (int) $w['done_started_at'] ) || self::other_account( $w );
	}

	/** The connected account of the billing system, as a short mark of its id; '' when there is none, or it is not known. */
	private static function account(): string {
		if ( null !== self::$account ) {
			return (string) self::$account;
		}
		$id = class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_fb_account_id' ) ? trim( (string) ZDZ_Core_Settings::get_fb_account_id() ) : '';
		return '' === $id ? '' : substr( sha1( 'zcc|' . $id ), 0, 12 );
	}

	/** Another account is connected than the one the history was read from: what is stored is another business's. */
	public static function other_account( ?array $w = null ): bool {
		$was = (string) ( $w ?? self::walk() )['account'];
		$is  = '' !== $was ? self::account() : '';
		return '' !== $is && $is !== $was;
	}

	/* ─────────────────────────── the heartbeat ─────────────────────────── */

	/**
	 * Prove the copy was listening whenever the ledger read. On 'init', at most every HB_EVERY seconds: if the ledger last
	 * read invoices more than HB_GAP_S after the previous heartbeat, that pass ran in a request without this app (switched
	 * off, replaced, rolled back), so the copy cannot show it heard it: it is marked dirty and walked again. Every request
	 * that runs the ledger's pass also runs 'init' first, so normal running never leaves such a gap.
	 *
	 * @return string 'off' | 'wait' | 'first' | 'beat' | 'missed' | 'held' (the mark did not stick: the next request looks again) | 'error'
	 */
	public static function heartbeat(): string {
		try {
			if ( self::off() ) {
				return 'off';
			}
			$now  = self::now();
			$prev = (int) get_option( self::HB_OPTION, 0 );
			if ( $prev > 0 && abs( $now - $prev ) < self::HB_EVERY ) {
				return 'wait';
			}
			$did = $prev > 0 ? 'beat' : 'first';
			if ( $prev > 0 && self::walk_begun() ) {
				$read = self::zana_last_read();
				if ( null !== $read && $read - $prev > self::HB_GAP_S ) {
					$prev = self::hb_stored( $prev );   // this process may be old: the database knows the latest heartbeat
				}
				if ( null !== $read && $read - $prev > self::HB_GAP_S ) {
					self::mark_dirty( 'missed', $prev, $read );
					$d = self::dirty();
					if ( (int) $d['last'] < $now || 'missed' !== $d['why'] ) {
						return 'held';
					}
					error_log( 'Commission invoice copy: a read of the billing system went unheard, so the history is walked again.' );
					$did = 'missed';
				}
			}
			update_option( self::HB_OPTION, $now, true );
			return $did;
		} catch ( \Throwable $e ) {
			return 'error';
		}
	}

	/** The ledger's pass is about to run in this request: check if it is due, then write the heartbeat now. */
	public static function heartbeat_before_pass(): void {
		try {
			if ( 'wait' === self::heartbeat() ) {
				update_option( self::HB_OPTION, self::now(), true );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** The heartbeat as the database holds it, past every cache; $cached when it cannot be read. */
	private static function hb_stored( int $cached ): int {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return $cached;
		}
		$v = trim( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . self::options_table() . ' WHERE option_name = %s', self::HB_OPTION ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- WordPress' own options table
		return '' === (string) $wpdb->last_error && ctype_digit( $v ) ? max( $cached, (int) $v ) : $cached;
	}

	private static function options_table(): string {
		global $wpdb;
		return $wpdb->options ?? ( $wpdb->prefix . 'options' );
	}

	/* ─────────────────────────── the ledger, as the copy sees it ─────────────────────────── */

	private static function ledger_here(): bool {
		return null !== self::$ledger_here ? (bool) self::$ledger_here : class_exists( 'ZANA_Ledger' );
	}

	/** The ledger's state for invoices, or array(). */
	private static function zana_invoice_state(): array {
		$st = null;
		try {
			if ( class_exists( 'ZANA_Ledger' ) && method_exists( 'ZANA_Ledger', 'state' ) ) {
				$st = ZANA_Ledger::state();
			}
		} catch ( \Throwable $e ) {
			$st = null;
		}
		if ( ! is_array( $st ) ) {
			$st = get_option( self::ZANA_STATE, array() );
		}
		return is_array( $st ) && is_array( $st['invoices'] ?? null ) ? $st['invoices'] : array();
	}

	/** When the ledger last read every list of invoices to its end (unix), or null. Answers whatever the switch says. */
	public static function caught_up_at(): ?int {
		return self::stamp( self::zana_invoice_state()['caught_up_at'] ?? null );
	}

	/**
	 * When the ledger last read invoices at all (unix), or null. The latest of three stamps, because each misses a pass the
	 * others see: the end of a pass, a finished cycle, and the start of the cycle in progress.
	 */
	public static function zana_last_read(): ?int {
		$inv   = self::zana_invoice_state();
		$limit = self::now() + self::HB_AHEAD_S;
		$best  = null;
		foreach ( array( 'last_ok', 'caught_up_at', 'inc_started' ) as $k ) {
			$t = self::stamp( $inv[ $k ] ?? null );
			if ( null !== $t && $t <= $limit && ( null === $best || $t > $best ) ) {
				$best = $t;
			}
		}
		return $best;
	}

	/** A stamp as unix: 'Y-m-d H:i:s' (UTC) or a whole number above 0; else null. */
	public static function stamp( $v ): ?int {
		if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) {
			return (int) $v > 0 ? (int) $v : null;
		}
		if ( ! is_string( $v ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', trim( $v ) ) ) {
			return null;
		}
		$t = strtotime( trim( $v ) . ' UTC' );
		return false === $t ? null : (int) $t;
	}

	/** The ledger holds its lock: it is paging the billing system now. */
	public static function zana_reading(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}
		$held = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . self::options_table() . ' WHERE option_name = %s', self::ZANA_LOCK ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- WordPress' own options table
		return '' === (string) $wpdb->last_error && $held > 0 && $held >= time() - self::LOCK_S;
	}

	/* ─────────────────────────── the history walk ─────────────────────────── */

	public static function walk(): array {
		$w = function_exists( 'get_option' ) ? get_option( self::WALK_OPTION, array() ) : array();
		return array_merge( array(
			'account'         => '',      // whose history: account() when the walk began
			'active'          => false,   // a walk is under way
			'started_at'      => 0,       // ... and when it began
			'floor'           => '',      // the first day read a window at a time; everything earlier is one window
			'list_i'          => 0,       // index into LISTS
			'from'            => self::EARLIEST,
			'span'            => 1,
			'page'            => 1,       // above 1 only for a single day with more than a page
			'end'             => '',      // the last day the walk reads: the end of next year, when it began
			'done_at'         => 0,       // when the last walk finished
			'done_started_at' => 0,       // ... and when that walk began
			'walks'           => 0,
			'requests'        => 0,
			'rows'            => 0,
			'last_step_at'    => 0,
			'last_error'      => '',
			'fail_streak'     => 0,
			'main_vis'        => array(), // vis_state => invoices the billing system's MAIN list returned with it
			'order'           => array( 'pairs' => 0 ) + array_fill_keys( self::ORDER_RULES, 0 ),
		), is_array( $w ) ? $w : array() );
	}

	private static function save_walk( array $w ): void {
		update_option( self::WALK_OPTION, $w, true );
	}

	/** A walk has begun at some time: before that nothing could be missed. */
	private static function walk_begun(): bool {
		$w = self::walk();
		return (int) $w['started_at'] > 0 || (int) $w['done_at'] > 0;
	}

	/** A walk is due: none has finished, one is under way, or something was not kept since the last one began. */
	public static function walk_due(): bool {
		$w = self::walk();
		return ! empty( $w['active'] ) || empty( $w['done_at'] ) || self::is_dirty( $w, self::dirty() );
	}

	private static function staging(): bool {
		return null !== self::$staging ? (bool) self::$staging : ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() );
	}

	/** Why no walk may run here at all, or ''. */
	private static function walk_blocked(): string {
		if ( self::off() ) {
			return 'off';
		}
		if ( self::staging() ) {
			return 'a staging copy of the site reads nothing';
		}
		if ( ! self::ledger_here() ) {
			return 'nothing would keep the copy current';
		}
		return self::can_seal() ? '' : 'codes cannot be sealed here';
	}

	/** Schedule the next step when one is due and none is waiting. Never walks. */
	public static function ensure_scheduled(): void {
		if ( self::off() || ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' )
			|| ! self::walk_due() || '' !== self::walk_blocked() || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + self::STEP_EVERY, self::CRON_HOOK );
	}

	/**
	 * One step, in a background job only: read a window a request for at most BUDGET seconds, and chain the next step
	 * while the walk is unfinished.
	 *
	 * @return array { ran: bool, more: bool, note: string }
	 */
	public static function walk_step(): array {
		$res = array( 'ran' => false, 'more' => false, 'note' => '' );
		try {
			$why = self::walk_blocked();
			if ( '' !== $why || ! self::in_cron() ) {
				$res['note'] = '' !== $why ? $why : 'not in a background job';
				return $res;
			}
			if ( ! self::lock() ) {
				$res['note'] = 'another step is running';
				return $res;
			}
			try {
				$res = self::walk_run();
			} finally {
				self::unlock();
			}
		} catch ( \Throwable $e ) {
			$res = array( 'ran' => false, 'more' => true, 'note' => 'stopped' );
			error_log( 'Commission invoice copy: a history step stopped (' . get_class( $e ) . ').' );
		}
		if ( $res['more'] && function_exists( 'wp_schedule_single_event' ) && ! ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::CRON_HOOK ) ) ) {
			wp_schedule_single_event( time() + ( (int) self::walk()['fail_streak'] >= self::FAIL_LIMIT ? self::BACKOFF : self::STEP_EVERY ), self::CRON_HOOK );
		}
		return $res;
	}

	private static function walk_run(): array {
		$now = self::now();
		$w   = self::walk();
		if ( self::other_account( $w ) ) {
			if ( ! self::empty_table() ) {
				return self::step_failed( $w, 'write' );
			}
			delete_option( self::WALK_OPTION );
			$w = self::walk();   // nothing is known about this account: its first walk
		}
		if ( empty( $w['active'] ) ) {
			if ( ! empty( $w['done_at'] ) && ! self::is_dirty( $w, self::dirty() ) ) {
				return array( 'ran' => false, 'more' => false, 'note' => 'nothing to do' );
			}
			$w['active']     = true;
			$w['account']    = self::account();
			$w['started_at'] = $now;
			$w['floor']      = self::floor_day();
			$w['end']        = ( (int) gmdate( 'Y', $now ) + 1 ) . '-12-31';
			$w['walks']      = (int) $w['walks'] + 1;
			$w['list_i']     = 0;
			$w['last_error'] = '';
			self::rewind( $w );
			self::save_walk( $w );
			if ( function_exists( 'add_option' ) && false === get_option( self::DIRTY_OPTION, false ) ) {
				add_option( self::DIRTY_OPTION, self::dirty(), '', true );   // so no later request looks up an option that is not there
			}
		}
		$w['last_step_at'] = $now;
		if ( self::zana_reading() ) {
			self::save_walk( $w );
			return array( 'ran' => false, 'more' => true, 'note' => 'the ledger is reading; the next step waits' );
		}
		if ( ! self::ensure_table() ) {
			self::mark_dirty( 'table' );
			return self::step_failed( $w, 'table' );
		}
		$deadline = microtime( true ) + ( null !== self::$budget ? (float) self::$budget : self::BUDGET );
		$asked    = 0;
		while ( true ) {
			$left = $deadline - microtime( true );
			if ( $left < self::MIN_LEFT || ( null !== self::$max_requests && $asked >= (int) self::$max_requests ) ) {
				break;
			}
			$asked++;
			list( $from, $to ) = self::window( $w );
			$vis    = self::LISTS[ (int) $w['list_i'] ] ?? 0;
			$search = array( 'date_min' => $from, 'date_max' => $to ) + ( $vis ? array( 'vis_state' => $vis ) : array() );
			try {
				$page = self::list_page( $search, max( 1, (int) $w['page'] ), (int) min( self::PAGE_TIMEOUT, floor( $left ) ) );
			} catch ( \Throwable $e ) {
				return self::step_failed( $w, 'no_answer' );
			}
			$w['requests'] = (int) $w['requests'] + 1;
			$items         = $page['invoices'];
			$page['pages'] = max( $page['pages'], (int) $w['page'] > 1 ? (int) ( $w['pages'] ?? 1 ) : 1 );   // the most this window has named
			if ( ! $items && (int) $w['page'] < $page['pages'] ) {
				return self::step_failed( $w, 'no_answer' );   // a list cut short: the page is asked for again
			}
			$w['pages'] = $page['pages'];
			$st            = self::store( $items, 'walk' );
			if ( $st['failed'] > 0 ) {
				self::mark_dirty( 'write' );
				return self::step_failed( $w, 'write' );   // the cursor stays: the window is read again
			}
			$w['rows'] = (int) $w['rows'] + $st['written'] + $st['same'] + $st['older'];
			self::evidence( $w, $vis, $items );
			$finished         = self::advance( $w, count( $items ), $page['pages'], $page['total'] );
			$w['last_error']  = '';
			$w['fail_streak'] = 0;
			if ( $finished ) {
				$w['active']          = false;
				$w['done_at']         = self::now();
				$w['done_started_at'] = (int) $w['started_at'];
				self::save_walk( $w );
				// something not kept while this walk ran (by the hook, or by the walk) needs one more
				return array( 'ran' => true, 'more' => self::is_dirty( $w, self::dirty() ), 'note' => 'history done' );
			}
			self::save_walk( $w );   // a step the host stops keeps every window it finished
		}
		self::save_walk( $w );
		return array( 'ran' => $asked > 0, 'more' => true, 'note' => 'more to read' );
	}

	/** @return array { invoices: array[], pages: int, total: int } Throws when there is no list. */
	private static function list_page( array $search, int $page, int $timeout ): array {
		if ( null !== self::$fb ) {
			if ( ! is_object( self::$fb ) ) {
				throw new \RuntimeException( 'not connected' );
			}
			$r = self::$fb->list_invoices_page( $search, $page, $timeout );
		} else {
			$r = ZCC_FreshBooks::list_invoices_page( $search, $page, $timeout );
		}
		if ( ! is_array( $r['invoices'] ?? null ) ) {
			throw new \RuntimeException( 'no list' );
		}
		return array( 'invoices' => array_values( $r['invoices'] ), 'pages' => max( 1, (int) ( $r['pages'] ?? 1 ) ), 'total' => (int) ( $r['total'] ?? 0 ) );
	}

	private static function step_failed( array $w, string $why ): array {
		$w['last_error']  = $why;
		$w['fail_streak'] = (int) $w['fail_streak'] + 1;
		self::save_walk( $w );
		return array( 'ran' => false, 'more' => true, 'note' => $why );
	}

	/**
	 * The first day read a window at a time: the year the ledger's rules or its own loaded history name, else FLOOR_YEARS
	 * back. Everything earlier is asked for in one window, which shrinks when it holds more than a page, so only the number
	 * of requests depends on this.
	 */
	private static function floor_day(): string {
		$y = 0;
		try {
			if ( class_exists( 'ZANA_Ledger_Rules' ) && method_exists( 'ZANA_Ledger_Rules', 'get' ) ) {
				$y = (int) ( ZANA_Ledger_Rules::get()['history_from_year'] ?? 0 );
			}
		} catch ( \Throwable $e ) {
			$y = 0;
		}
		$inv = self::zana_invoice_state();
		if ( $y <= 0 && ! empty( $inv['done'] ) ) {
			$y = (int) ( $inv['loaded_from'] ?? 0 );
		}
		$this_year = (int) gmdate( 'Y', self::now() );
		return ( $y > (int) self::EARLIEST && $y <= $this_year ? $y : $this_year - self::FLOOR_YEARS ) . '-01-01';
	}

	/** The cursor at the start of a list: one window from EARLIEST to the day before the floor. */
	private static function rewind( array &$w ): void {
		$w['from'] = self::EARLIEST;
		$w['span'] = max( 1, (int) round( ( strtotime( $w['floor'] . ' 00:00:00 UTC' ) - strtotime( self::EARLIEST . ' 00:00:00 UTC' ) ) / 86400 ) );
		$w['page'] = 1;
	}

	private static function window( array $w ): array {
		$to = self::day_add( (string) $w['from'], max( 1, (int) $w['span'] ) - 1 );
		return array( (string) $w['from'], $to > (string) $w['end'] ? (string) $w['end'] : $to );
	}

	/**
	 * Move the cursor after one page. A window that holds more than a page is read again smaller (what its first page
	 * brought is kept); a single day with more than a page is paged through; otherwise the next window starts the day
	 * after, sized for about TARGET invoices. True when the last window of the last list has been read.
	 */
	private static function advance( array &$w, int $n, int $pages, int $total ): bool {
		$span = max( 1, (int) $w['span'] );
		$page = max( 1, (int) $w['page'] );
		if ( $pages > 1 && 1 === $page && $span > 1 ) {
			$w['span'] = max( 1, min( $span - 1, (int) floor( $span * self::TARGET / max( $total, $n + 1 ) ) ) );
			return false;
		}
		if ( $pages > $page ) {
			$w['page'] = $page + 1;
			return false;
		}
		$n        += ( $page - 1 ) * self::PER_PAGE;
		$to        = self::window( $w )[1];
		$w['page'] = 1;
		$w['span'] = $n > 0 ? max( 1, min( self::MAX_SPAN, (int) floor( $span * self::TARGET / $n ) ) ) : self::MAX_SPAN;
		$w['from'] = self::day_add( $to, 1 );
		if ( $w['from'] > (string) $w['end'] ) {
			$w['list_i'] = (int) $w['list_i'] + 1;
			self::rewind( $w );
			if ( $w['list_i'] >= count( self::LISTS ) ) {
				$w['list_i'] = 0;
				return true;
			}
		}
		return false;
	}

	/**
	 * What one page shows about the billing system: which vis_states its main list returns (so the reader returns the same
	 * ones), and its order (each neighbouring pair against every rule; a rule's count is how often it was broken).
	 */
	private static function evidence( array &$w, int $vis, array $items ): void {
		$prev = null;
		foreach ( $items as $inv ) {
			if ( ! is_array( $inv ) ) {
				continue;
			}
			if ( 0 === $vis ) {
				$v = (int) ( $inv['vis_state'] ?? 0 );
				$w['main_vis'][ $v ] = (int) ( $w['main_vis'][ $v ] ?? 0 ) + 1;
			}
			if ( null !== $prev ) {
				$w['order']['pairs'] = (int) ( $w['order']['pairs'] ?? 0 ) + 1;
				foreach ( self::ORDER_RULES as $rule ) {
					if ( self::order_compare( $rule, $prev, $inv ) > 0 ) {
						$w['order'][ $rule ] = (int) ( $w['order'][ $rule ] ?? 0 ) + 1;
					}
				}
			}
			$prev = $inv;
		}
	}

	/** Below 0 when $a comes before $b under $rule (newest first), above 0 when after, 0 when the rule cannot tell. */
	public static function order_compare( string $rule, array $a, array $b ): int {
		if ( 'id' !== $rule ) {
			$c = strcmp( (string) ( $b['create_date'] ?? '' ), (string) ( $a['create_date'] ?? '' ) );
			if ( 0 !== $c || 'date_number' === $rule ) {
				return 0 !== $c ? $c : strnatcmp( (string) ( $b['invoice_number'] ?? '' ), (string) ( $a['invoice_number'] ?? '' ) );
			}
		}
		return self::id_of( $b ) <=> self::id_of( $a );
	}

	/** The rule the reader orders by: the first the walk never saw broken; newest date then newest id when nothing is known. */
	public static function order_rule(): string {
		$o = (array) self::walk()['order'];
		foreach ( (int) ( $o['pairs'] ?? 0 ) > 0 ? self::ORDER_RULES : array() as $rule ) {
			if ( 0 === (int) ( $o[ $rule ] ?? 0 ) ) {
				return $rule;
			}
		}
		return 'date_id';
	}

	/** The vis_states the billing system's main list returns: active always, archived or deleted only if the walk saw them there. */
	public static function main_list_vis(): array {
		$vis = array( 0 );
		foreach ( (array) self::walk()['main_vis'] as $v => $n ) {
			if ( (int) $n > 0 && in_array( (int) $v, array( 1, 2 ), true ) ) {
				$vis[] = (int) $v;
			}
		}
		sort( $vis );
		return $vis;
	}

	public static function in_cron(): bool {
		if ( null !== self::$in_cron ) {
			return (bool) self::$in_cron;
		}
		return function_exists( 'wp_doing_cron' ) && (bool) wp_doing_cron();
	}

	/** One step at a time: an INSERT IGNORE of one options row. A lock older than LOCK_S belongs to a step the host stopped. */
	private static function lock(): bool {
		global $wpdb;
		$table = self::options_table();
		for ( $try = 0; $try < 2; $try++ ) {
			$stamp = time() . '.' . random_int( 100000, 999999 );
			$got   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $stamp ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- WordPress' own options table
			if ( (int) $got > 0 ) {
				self::$lock_stamp = $stamp;
				return true;
			}
			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", self::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- WordPress' own options table
			if ( (int) $held > 0 && (int) $held >= time() - self::LOCK_S ) {
				return false;
			}
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $held ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- WordPress' own options table
		}
		return false;
	}

	private static function unlock(): void {
		global $wpdb;
		$table = self::options_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, self::$lock_stamp ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- WordPress' own options table
		self::$lock_stamp = '';
	}

	/* ─────────────────────────── trust ─────────────────────────── */

	public static function trusted(): bool {
		return '' === self::why_code();
	}

	/**
	 * '' when trusted, else one short code: off | no sealing | no table | no analytics | loading | dirty | not caught up |
	 * stale | error. Never throws.
	 */
	public static function why_code(): string {
		try {
			if ( self::off() ) {
				return 'off';
			}
			if ( ! self::can_seal() ) {
				return 'no sealing';
			}
			if ( ! self::ready() ) {
				return 'no table';
			}
			if ( ! self::ledger_here() ) {
				return 'no analytics';
			}
			$w = self::walk();
			if ( empty( $w['done_at'] ) ) {
				return 'loading';
			}
			if ( self::is_dirty( $w, self::dirty() ) ) {
				return 'dirty';
			}
			$at = self::caught_up_at();
			if ( null === $at ) {
				return 'not caught up';
			}
			return self::now() - $at > self::FRESH_S ? 'stale' : '';
		} catch ( \Throwable $e ) {
			return 'error';
		}
	}

	/** '' when trusted, else why not, in one plain sentence. */
	public static function why_not(): string {
		switch ( self::why_code() ) {
			case '':
				return '';
			case 'off':
				return __( 'The invoice copy is switched off.', 'zorderz' );
			case 'no sealing':
				return __( 'Gate and door codes cannot be sealed on this site, so the invoice copy keeps nothing.', 'zorderz' );
			case 'no table':
				return __( 'The invoice copy has not been set up yet.', 'zorderz' );
			case 'loading':
				$w = self::walk();
				if ( ! empty( $w['active'] ) ) {
					/* translators: %s: how far the walk is */
					return sprintf( __( 'The invoice copy is still reading the billing system\'s history (%s).', 'zorderz' ), self::walk_words( $w ) );
				}
				return self::staging()
					? __( 'This is a staging copy of the site, so it reads nothing from the billing system.', 'zorderz' )
					: __( 'The invoice copy has not read the billing system\'s history yet. It starts by itself within a few minutes.', 'zorderz' );
			case 'dirty':
				return self::dirty_words();
			case 'no analytics':
				return __( 'The Chat app is not active, so nothing keeps the invoice copy up to date.', 'zorderz' );
			case 'not caught up':
				return __( 'The Chat app\'s hourly read of the billing system has not caught up yet.', 'zorderz' );
			case 'stale':
				/* translators: %s: a length of time, like "5 hours" */
				return sprintf( __( 'The Chat app\'s hourly read of the billing system last caught up %s ago. The copy is used only while that is under 3 hours.', 'zorderz' ), self::ago( self::now() - (int) self::caught_up_at() ) );
			default:
				return __( 'The invoice copy could not be checked.', 'zorderz' );
		}
	}

	private static function dirty_words(): string {
		$d = self::dirty();
		$w = self::walk();
		if ( self::other_account( $w ) ) {
			return __( 'Another account of the billing system is connected now, so the invoice copy will throw away what it holds and read that account\'s history.', 'zorderz' );
		}
		switch ( $d['why'] ) {
			case 'missed':
				/* translators: 1: a time, 2: a time */
				$why = sprintf( __( 'The invoice copy may have missed an hourly read of the billing system (its last one was on %1$s, the Chat app\'s on %2$s), so it is reading the history again.', 'zorderz' ), self::when( (int) $d['from'] ), self::when( (int) $d['to'] ) );   // sentinel:allow the words "billing system (" in a sentence, no call
				break;
			case 'switched_off':
			case 'deactivated':
				$why = __( 'The invoice copy was switched off for a while, so it is reading the billing system\'s history again.', 'zorderz' );
				break;
			default:
				/* translators: %s: a time */
				$why = sprintf( __( 'An invoice could not be stored on %s, so the invoice copy is reading the billing system\'s history again.', 'zorderz' ), self::when( (int) ( $d['since'] ?: $d['last'] ) ) );
		}
		return empty( $w['active'] ) ? $why : $why . ' (' . self::walk_words( $w ) . ')';
	}

	/* ─────────────────────────── reading ─────────────────────────── */

	/**
	 * What one live read answers, from the copy: the invoices issued in the window (both ends kept, '' = no bound), of the
	 * billing system's main list, newest first in its own order; $status = one text status, or null for all. As stored
	 * (sealed). Throws when the copy cannot be read, and never answers an empty list for that. The switch and the trust are
	 * the caller's question.
	 */
	public static function series( string $date_min, string $date_max, ?string $status = null ): array {
		global $wpdb;
		if ( ! self::ready() || ! is_object( $wpdb ) ) {
			throw new \RuntimeException( 'The invoice copy is not set up.' );
		}
		$where = array( 'create_date IS NOT NULL', 'vis_state IN (' . implode( ',', array_map( 'intval', self::main_list_vis() ) ) . ')' );
		$args  = array();
		foreach ( array( '>=' => self::day( $date_min ), '<=' => self::day( $date_max ) ) as $op => $day ) {
			if ( '' !== $day ) {
				$where[] = "create_date {$op} %s";
				$args[]  = $day;
			}
		}
		if ( null !== $status ) {
			$where[] = 'v3_status = %s';
			$args[]  = $status;
		}
		$sql = 'SELECT doc_json FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY create_date DESC, invoice_id DESC';
		$col = $wpdb->get_col( $args ? $wpdb->prepare( $sql, ...$args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed words, integers and placeholders only
		if ( '' !== (string) $wpdb->last_error || ! is_array( $col ) ) {
			throw new \RuntimeException( 'The invoice copy could not be read.' );
		}
		$out = array();
		foreach ( $col as $i => $json ) {
			if ( 0 === $i % 200 && ! self::memory_below( null !== self::$read_mem ? (float) self::$read_mem : self::READ_MEM ) ) {
				throw new \RuntimeException( 'The period holds more invoices than there is room for.' );
			}
			$inv = json_decode( (string) $json, true );
			if ( ! is_array( $inv ) ) {
				throw new \RuntimeException( 'The invoice copy holds a row that cannot be read.' );
			}
			$out[] = $inv;
		}
		$rule = self::order_rule();
		if ( 'date_id' !== $rule ) {
			usort( $out, static function ( $a, $b ) use ( $rule ) {
				return self::order_compare( $rule, $a, $b );
			} );
		}
		return $out;
	}

	/**
	 * The stored invoices with these ids, whatever list they are in: id => the invoice, as stored. An id the copy does not
	 * hold is left out. Throws when it cannot be read: that is never "the copy has none".
	 */
	public static function held_docs( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) { return $id > 0; } ) ) );
		if ( ! $ids ) {
			return array();
		}
		if ( ! self::ready() || ! is_object( $wpdb ) ) {
			throw new \RuntimeException( 'The invoice copy is not set up.' );
		}
		$rows = $wpdb->get_results( 'SELECT invoice_id, doc_json FROM ' . self::table() . ' WHERE invoice_id IN (' . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table() is $wpdb->prefix plus a fixed name, $ids are integers
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The invoice copy could not be read.' );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$inv = json_decode( (string) $r['doc_json'], true );
			if ( ! is_array( $inv ) ) {
				throw new \RuntimeException( 'The invoice copy holds a row that cannot be read.' );
			}
			$out[ (string) (int) $r['invoice_id'] ] = $inv;
		}
		return $out;
	}

	/* ─────────────────────────── automatically paid invoices ─────────────────────────── */

	/** Is this text status the billing system's word for an invoice it collected by itself, from a saved card? */
	private static function autopaid( string $status ): bool {
		return class_exists( 'ZDZ_Compensation' ) && defined( 'ZDZ_Compensation::AUTOPAID_WORDS' )
			&& in_array( strtolower( trim( $status ) ), ZDZ_Compensation::AUTOPAID_WORDS, true );
	}

	/** How many automatically paid invoices the copy holds, or null when it cannot be read. */
	public static function autopaid_held(): ?int {
		global $wpdb;
		if ( ! self::ready() || ! is_object( $wpdb ) || ! defined( 'ZDZ_Compensation::AUTOPAID_WORDS' ) ) {
			return null;
		}
		$words = ZDZ_Compensation::AUTOPAID_WORDS;
		$n     = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE v3_status IN (' . implode( ',', array_fill( 0, count( $words ), '%s' ) ) . ')', ...$words ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- table() is $wpdb->prefix plus a fixed name; one placeholder a word
		return '' === (string) $wpdb->last_error && null !== $n ? (int) $n : null;
	}

	/* ─────────────────────────── status ─────────────────────────── */

	/** What the settings screen shows about the copy: counts, dates and codes, never a name, a number or an amount. */
	public static function status(): array {
		global $wpdb;
		$w    = self::walk();
		$h    = get_option( self::HOOK_OPTION, array() );
		$h    = is_array( $h ) ? $h : array();
		$rows = null;
		if ( self::ready() && is_object( $wpdb ) ) {
			$n    = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table() is $wpdb->prefix plus a fixed name
			$rows = '' === (string) $wpdb->last_error ? (int) $n : null;
		}
		return array(
			'switch'       => self::switch_state(),
			'may_answer'   => self::may_answer(),
			'code'         => self::why_code(),
			'why_not'      => self::why_not(),
			'stands_in'    => null !== self::stale_from( 'untrusted', self::EARLIEST ),
			'rows'         => $rows,
			'history_at'   => (int) $w['done_at'],
			'walking'      => ! empty( $w['active'] ) ? self::walk_words( $w ) : '',
			'walks'        => (int) $w['walks'],
			'requests'     => (int) $w['requests'],
			'walk_error'   => (string) $w['last_error'],
			'caught_up_at' => self::caught_up_at(),
			'heard_at'     => (int) ( $h['last_at'] ?? 0 ),
			'heard_pages'  => (int) ( $h['pages'] ?? 0 ),
			'heartbeat_at' => (int) get_option( self::HB_OPTION, 0 ),
			'order'        => self::order_rule(),
			'main_vis'     => self::main_list_vis(),
			'autopaid'     => self::autopaid_held(),
			'autopaid_at'  => (int) get_option( self::AUTOPAID_OPTION, 0 ),
		);
	}

	/* ─────────────────────────── small helpers ─────────────────────────── */

	private static function walk_words( array $w ): string {
		$names = array(
			0 => __( 'the main list', 'zorderz' ),
			2 => __( 'archived invoices', 'zorderz' ),
			1 => __( 'deleted invoices', 'zorderz' ),
		);
		$list = self::LISTS[ (int) $w['list_i'] ] ?? 0;
		if ( (string) $w['from'] < (string) $w['floor'] ) {
			/* translators: 1: which of the three lists, a number, 2: its name, 3: a year */
			return sprintf( __( 'list %1$d of 3, %2$s, before %3$s', 'zorderz' ), (int) $w['list_i'] + 1, $names[ $list ], substr( (string) $w['floor'], 0, 4 ) );
		}
		/* translators: 1: which of the three lists, a number, 2: its name, 3: a year */
		return sprintf( __( 'list %1$d of 3, %2$s, year %3$s', 'zorderz' ), (int) $w['list_i'] + 1, $names[ $list ], substr( (string) $w['from'], 0, 4 ) );
	}

	/** Does the memory in use, plus $extra bytes, stay below $share of PHP's limit? */
	public static function memory_below( float $share, int $extra = 0 ): bool {
		$limit = trim( (string) ini_get( 'memory_limit' ) );
		$bytes = (float) $limit * ( array( 'g' => 1073741824, 'm' => 1048576, 'k' => 1024 )[ strtolower( substr( $limit, -1 ) ) ] ?? 1 );
		return $bytes <= 0 || memory_get_usage() + $extra < $share * $bytes;
	}

	/** A time, the business's way, in the site's time zone. */
	public static function when( int $ts ): string {
		if ( $ts <= 0 ) {
			return __( 'an unknown time', 'zorderz' );
		}
		$fmt = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'Y-m-d H:i';
		return function_exists( 'wp_date' ) ? (string) wp_date( $fmt, $ts ) : gmdate( $fmt, $ts );
	}

	/** A length of time in words. */
	public static function ago( int $s ): string {
		if ( function_exists( 'human_time_diff' ) ) {
			return (string) human_time_diff( 0, max( 1, $s ) );
		}
		/* translators: %d: a number of hours */
		return sprintf( __( '%d hours', 'zorderz' ), (int) floor( max( 0, $s ) / 3600 ) );
	}

	private static function id_of( array $inv ): int {
		$id = $inv['invoiceid'] ?? $inv['id'] ?? 0;
		return is_scalar( $id ) ? (int) $id : 0;
	}

	/** The Y-m-d a value begins with, or ''. */
	public static function day( $v ): string {
		$v = substr( trim( is_scalar( $v ) ? (string) $v : '' ), 0, 10 );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $v ) ? $v : '';
	}

	/** The day a moment is on at the business (Y-m-d). */
	public static function day_at( int $ts ): string {
		return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', $ts ) : gmdate( 'Y-m-d', $ts );
	}

	private static function day_add( string $ymd, int $days ): string {
		return gmdate( 'Y-m-d', strtotime( $ymd . ' 00:00:00 UTC' ) + $days * 86400 );
	}

	public static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}
}
