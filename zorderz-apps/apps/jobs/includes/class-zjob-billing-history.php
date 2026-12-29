<?php
/**
 * ZJOB_Billing_History: what happened to each Project's invoice in the billing system: sent (each time), opened by the
 * customer, reminded, paid.
 *
 * READ ONCE AN HOUR, NEVER WHILE A PERSON WAITS. An hourly pass asks the billing system for the history of the invoices that need
 * it, at most MAX_CALLS of them and for BUDGET_S seconds, and keeps the answers in a table of this class. Which ones, in order: one
 * that somebody just opened and found unread; one never read, the newest first; one the billing system changed since; one that is
 * still open and was not read for OPEN_TTL seconds. A paid invoice is read once after it was paid, and then left alone. One that
 * could not be read is asked for again a day later, or when somebody opens it.
 *
 * A BILLING SYSTEM WITHOUT SUCH A HISTORY is never asked, and a Project then shows what it always showed. Estimates reads the one
 * it is connected to (ZEST_Billing_Doc::with_log()); a connection to another one can answer the filter zjob_invoice_history_reader.
 *
 * WHAT IS KEPT is the kind of event and its time, nothing else: no name, no email address, no note. An answer that carried no
 * history at all is kept as that: "nothing on file" is then never said. What is kept is billing: whoever shows it asks first who
 * may see this Project's money.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Billing_History {

	const HOOK      = 'zjob_billing_history_pass';
	const OPT_READY = 'zjob_billing_history_ready';

	const MAX_CALLS = 12;      // invoices one pass asks for
	const BUDGET_S  = 8.0;     // no new question after this many seconds
	const CALL_S    = 8;       // and each waits at most this long
	const OPEN_TTL  = 21600;   // an open invoice is looked at again after six hours, for an opening or a reminder
	const RETRY_S   = 86400;   // one that was not given is asked for again a day later
	const WANT_S    = 3600;    // that somebody found one unread is noted once an hour

	/** What is kept of an invoice; `created` is not said, the invoice's own day is. */
	const KINDS = array( 'sent', 'viewed', 'reminder', 'paid' );

	/** Injected in tests: how an invoice is read, and "now" (unix). */
	public static $reader = null;
	public static $now    = null;

	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'pass' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
	}

	/** Keep the hourly pass scheduled. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 1200, 'hourly', self::HOOK );
		}
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	private static function at( int $t ): string {
		return gmdate( 'Y-m-d H:i:s', $t );
	}

	/* ── The table ──────────────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_billing_history';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			invoice_id VARCHAR(24) NOT NULL DEFAULT '',
			events_json TEXT NULL,
			has_log TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			doc_updated VARCHAR(19) NOT NULL DEFAULT '',
			wanted_at DATETIME NULL DEFAULT NULL,
			read_at DATETIME NULL DEFAULT NULL,
			failed_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (invoice_id),
			KEY read_at (read_at)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::OPT_READY, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ? 1 : 0, true );
	}

	public static function ready(): bool {
		return 1 === (int) get_option( self::OPT_READY, 0 );
	}

	/* ── The billing system ─────────────────────────────────────────────────────────────────────────────── */

	/**
	 * How an invoice is read: callable( string $invoice_id, int $seconds ): the invoice as the billing system gives it with its
	 * history (ZJOB_Project_Homes::shape() reads it), or null when it did not answer. Null when nobody here can.
	 */
	public static function reader(): ?callable {
		if ( null !== self::$reader ) {
			return is_callable( self::$reader ) ? self::$reader : null;
		}
		$own = class_exists( 'ZEST_Billing_Doc' ) && method_exists( 'ZEST_Billing_Doc', 'with_log' ) && ZEST_Billing_Doc::available() ? array( 'ZEST_Billing_Doc', 'with_log' ) : null;
		/**
		 * How the history of one invoice is read. For a connection to another billing system.
		 *
		 * @param callable|null $reader callable( string $invoice_id, int $seconds ): ?array
		 */
		$reader = apply_filters( 'zjob_invoice_history_reader', $own );
		return is_callable( $reader ) ? $reader : null;
	}

	/* ── For the screen: local reads ────────────────────────────────────────────────────────────────────── */

	/**
	 * What is kept of these invoices: [ id => { read: bool, known: did the answer carry a history, events: [ { k, at } ] } ], every id
	 * asked for in it. Empty when this billing system has no history: then nothing of it is said. One that is not read yet is
	 * noted, so that the next pass takes it first.
	 *
	 * @param string[] $ids the billing system's own ids
	 */
	public static function said( array $ids, bool $note = true ): array {
		$ids = ZJOB_Billing_Copy::ids( $ids );
		if ( ! $ids || ! self::ready() || ! self::reader() ) {
			return array();
		}
		$have = self::stored( $ids, true );
		if ( null === $have ) {
			return array();
		}
		$out = array();
		foreach ( $ids as $id ) {
			$r      = $have[ $id ] ?? null;
			$events = $r ? json_decode( (string) $r['events_json'], true ) : null;
			$out[ $id ] = array( 'read' => $r && '' !== (string) $r['read_at'], 'known' => $r && 1 === (int) $r['has_log'], 'events' => is_array( $events ) ? $events : array() );
		}
		$unread = array_keys( array_filter( $out, static function ( $h ) {
			return ! $h['read'];
		} ) );
		if ( $note && $unread ) {
			self::want( array_map( 'strval', $unread ) );
		}
		return $out;
	}

	/** The rows kept of these invoices, by id; null when they could not be read. */
	private static function stored( array $ids, bool $whole = false ): ?array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table and columns; one %s per id.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT invoice_id, has_log, doc_updated, wanted_at, read_at, failed_at' . ( $whole ? ', events_json' : '' ) . ' FROM ' . self::table() . ' WHERE invoice_id IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['invoice_id'] ] = $r;
			}
		}
		return $out;
	}

	/** Somebody who may see the money opened a Project whose invoice was not read yet. Once an hour an invoice; nothing is asked here. */
	private static function want( array $ids ): void {
		global $wpdb;
		if ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) {
			return; // such an account changes nothing, not even this
		}
		$t   = self::table();
		$now = self::now();
		foreach ( array_slice( $ids, 0, 10 ) as $id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (invoice_id, wanted_at) VALUES (%s, %s) ON DUPLICATE KEY UPDATE wanted_at = CASE WHEN wanted_at IS NULL OR wanted_at < %s THEN VALUES(wanted_at) ELSE wanted_at END", $id, self::at( $now ), self::at( $now - self::WANT_S ) ) );
		}
	}

	/** The events in words, by day, the oldest first: [ { at: 'Y-m-d', what } ]. Several of one kind on one day are one line. $paid: is a payment on file already, with its amount? */
	public static function lines( array $events, bool $paid ): array {
		$by = array();
		foreach ( $events as $e ) {
			$k   = (string) ( $e['k'] ?? '' );
			$day = ZJOB_Billing_Copy::day( $e['at'] ?? '' );
			if ( '' !== $day && in_array( $k, self::KINDS, true ) && ! ( 'paid' === $k && $paid ) ) {
				$by[ $day . '|' . $k ] = ( $by[ $day . '|' . $k ] ?? 0 ) + 1;
			}
		}
		$words = array(
			'sent'     => __( 'Sent', 'zorderz' ),
			'viewed'   => __( 'Opened by the customer', 'zorderz' ),
			'reminder' => __( 'Reminder sent', 'zorderz' ),
			'paid'     => __( 'Payment recorded', 'zorderz' ),
		);
		$out   = array();
		foreach ( $by as $key => $n ) {
			list( $day, $k ) = explode( '|', $key );
			/* translators: 1: what happened to an invoice, 2: how many times that day */
			$out[] = array( 'at' => $day, 'what' => $n > 1 ? sprintf( __( '%1$s, %2$d times', 'zorderz' ), $words[ $k ], $n ) : $words[ $k ] );
		}
		return $out;
	}

	/** Why an invoice has no line about it: '' when it has. */
	public static function nothing( array $h ): string {
		if ( ! $h['read'] ) {
			return __( 'What happened to it is read from the billing system within the hour.', 'zorderz' );
		}
		if ( ! $h['known'] ) {
			return __( 'The billing system did not say whether it was sent or opened.', 'zorderz' );
		}
		return $h['events'] ? '' : __( 'The billing system has no sending and no opening of it on file.', 'zorderz' );
	}

	/** For the progress bar, of a Project's newest invoice: "opened Fri Nov 27", else "sent 3 times, last Fri Nov 27"; '' for neither. $say: a day as the page says it. */
	public static function short( array $events, callable $say ): string {
		$s = ZJOB_Project_Homes::summary( array( 'events' => $events ) );
		if ( $s['viewed_count'] > 0 ) {
			/* translators: %s: a day, such as "Fri Nov 27" */
			return sprintf( __( 'opened %s', 'zorderz' ), $say( ZJOB_Billing_Copy::day( $s['last_viewed'] ) ) );
		}
		if ( $s['sent_count'] > 1 ) {
			/* translators: 1: how many times, 2: a day, such as "Fri Nov 27" */
			return sprintf( __( 'sent %1$d times, last %2$s', 'zorderz' ), $s['sent_count'], $say( ZJOB_Billing_Copy::day( $s['last_sent'] ) ) );
		}
		/* translators: %s: a day, such as "Fri Nov 27" */
		return $s['sent_count'] ? sprintf( __( 'sent %s', 'zorderz' ), $say( ZJOB_Billing_Copy::day( $s['last_sent'] ) ) ) : '';
	}

	/* ── The hourly pass: the only questions to the billing system ───────────────────────────────────────── */

	/** The invoices of the Projects, by the billing system's ids: those written on one, and those somebody saw on one before that. */
	private static function all_ids(): array {
		global $wpdb;
		$ids = array();
		foreach ( array(
			'SELECT DISTINCT external_id FROM ' . Zdz_Flow_DB::refs() . " WHERE `system` = 'invoice' AND entity = 'document'",
			'SELECT invoice_id FROM ' . self::table(),
		) as $sql ) {
			$ids = array_merge( $ids, (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables; no input in either.
		}
		return ZJOB_Billing_Copy::ids( $ids );
	}

	/**
	 * Which invoices to ask for, the most wanted first. PURE.
	 *
	 * @param string[] $ids
	 * @param array    $copy the site's copy of each: { deleted, open: something is due or it is a draft, updated }
	 * @param array    $have the rows kept, by id
	 */
	public static function plan( array $ids, array $copy, array $have, int $now ): array {
		$open  = self::at( $now - self::OPEN_TTL );
		$retry = self::at( $now - self::RETRY_S );
		$lists = array( array(), array(), array(), array() );
		foreach ( $ids as $id ) {
			$c = $copy[ $id ] ?? null;
			$h = $have[ $id ] ?? array();
			if ( $c && $c['deleted'] ) {
				continue;
			}
			$read   = (string) ( $h['read_at'] ?? '' );
			$failed = (string) ( $h['failed_at'] ?? '' );
			$wanted = (string) ( $h['wanted_at'] ?? '' );
			$waits  = '' !== $wanted && ( '' === $read || $wanted > $read );
			if ( '' !== $failed && $failed > $retry && ! ( $waits && $wanted > $failed ) ) {
				continue;
			}
			if ( $waits ) {
				$lists[0][ $id ] = $wanted;
			} elseif ( '' === $read ) {
				$lists[1][ $id ] = (int) $id;
			} elseif ( $c && $c['updated'] > (string) ( $h['doc_updated'] ?? '' ) ) {
				$lists[2][ $id ] = $read;
			} elseif ( ( ! $c || $c['open'] ) && $read < $open ) {
				$lists[3][ $id ] = $read;
			}
		}
		arsort( $lists[0] ); // the last one that was asked for first
		arsort( $lists[1] ); // the newest invoices first
		asort( $lists[2] );  // the longest unread first
		asort( $lists[3] );
		return array_map( 'strval', array_merge( ...array_map( 'array_keys', $lists ) ) );
	}

	/** What the site's own copy says of these invoices, as plan() takes it. */
	private static function copy_of( array $ids ): ?array {
		$rows = ZJOB_Billing_Copy::changes( $ids );
		return null === $rows ? null : array_map( static function ( $r ) {
			return array( 'deleted' => ZJOB_Billing_Copy::DELETED === $r['vis'], 'open' => $r['due'] > 0.004 || $r['draft'], 'updated' => $r['updated'] );
		}, $rows );
	}

	/** One hour's reading: { read, failed, left }. Never throws. */
	public static function pass(): array {
		$out = array( 'read' => 0, 'failed' => 0, 'left' => 0 );
		try {
			$ask = self::ready() && class_exists( 'Zdz_Flow_DB' ) ? self::reader() : null;
			if ( ! $ask || ( class_exists( 'ZEST_Away' ) && method_exists( 'ZEST_Away', 'is_silent' ) && ZEST_Away::is_silent() ) ) {
				return $out;
			}
			$ids  = self::all_ids();
			$copy = self::copy_of( $ids );
			$have = self::stored( $ids );
			if ( null === $copy || null === $have ) {
				return $out; // what cannot be looked up here is not asked for there
			}
			$todo  = self::plan( $ids, $copy, $have, self::now() );
			$start = microtime( true );
			foreach ( $todo as $i => $id ) {
				if ( $i >= self::MAX_CALLS || microtime( true ) - $start >= self::BUDGET_S ) {
					$out['left'] = count( $todo ) - $i;
					break;
				}
				$out[ self::take( $id, $ask, $have[ $id ] ?? array(), (string) ( $copy[ $id ]['updated'] ?? '' ) ) ? 'read' : 'failed' ]++;
			}
			if ( $out['read'] || $out['failed'] ) {
				error_log( sprintf( 'Zorderz Jobs: the history of %d invoice(s) was read, %d could not be, %d wait for the next hour.', $out['read'], $out['failed'], $out['left'] ) );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: the history of the invoices could not be read (' . get_class( $e ) . ').' );
		}
		return $out;
	}

	/**
	 * Ask for one invoice and keep what it says. $copy: when it was changed last, as the site's copy has it. The later of that and
	 * the document's own time is kept: a billing system that does not say when, or by another clock, would be asked for every
	 * invoice again and again, and the open ones would wait behind them.
	 */
	private static function take( string $id, callable $ask, array $had, string $copy = '' ): bool {
		global $wpdb;
		$t = self::table();
		try {
			$inv = $ask( $id, self::CALL_S );
		} catch ( \Throwable $e ) {
			$inv = null;
		}
		if ( ! is_array( $inv ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (invoice_id, failed_at) VALUES (%s, %s) ON DUPLICATE KEY UPDATE failed_at = VALUES(failed_at)", $id, self::at( self::now() ) ) );
			return false;
		}
		$h      = ZJOB_Project_Homes::shape( $inv, null );
		$events = array_values( array_filter( $h['events'], static function ( $e ) {
			return in_array( $e['k'], self::KINDS, true );
		} ) );
		$known  = $h['log'] ? 1 : 0;
		// An answer without a history after one that had it: the billing system left it out this once. What is kept stays, and
		// so does the mark of the change it was asked for, so that the next pass asks again.
		$keep    = ! $known && 1 === (int) ( $had['has_log'] ?? 0 );
		$updated = is_string( $inv['updated'] ?? null ) && preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $inv['updated'], $m ) ? $m[1] . ' ' . $m[2] : '';
		$updated = max( $updated, preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $copy ) ? $copy : '' );
		$sql     = $keep
			? $wpdb->prepare( "UPDATE {$t} SET read_at = %s, failed_at = NULL WHERE invoice_id = %s", self::at( self::now() ), $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
			: $wpdb->prepare( "INSERT INTO {$t} (invoice_id, events_json, has_log, doc_updated, read_at, failed_at) VALUES (%s, %s, %d, %s, %s, NULL) ON DUPLICATE KEY UPDATE events_json = VALUES(events_json), has_log = VALUES(has_log), doc_updated = VALUES(doc_updated), read_at = VALUES(read_at), failed_at = NULL", $id, (string) wp_json_encode( $events ), $known, $updated, self::at( self::now() ) );
		return false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
	}
}
