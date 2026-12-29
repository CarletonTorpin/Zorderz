<?php
/**
 * ZEST_Outside_Watch - notice an estimate or an invoice whose lines were changed in the billing system itself, and keep
 * exactly what changed. The document's own screen shows it; a note on the estimate's CRM lead is a second switch.
 *
 * Every 15 minutes in the business's usual hours (ZEST_Outside_Pass runs it from cron, never while a person waits) the
 * billing system is asked what changed, and each document's lines are compared with the copy kept from the last look. The
 * first sight of a document is its copy: nothing is said about it.
 *
 * MADE OUTSIDE, OR BY THIS SITE? Decided by the billing system's own "last changed" stamp, never by this server's clock.
 * Every request this site makes goes through WordPress' HTTP functions, and the watch listens (on_http()):
 *   - a write with lines that the billing system accepted, from any app here, IS this site's own change: the lines it wrote
 *     become the copy, under the stamp the answer carried;
 *   - every single document this site reads with its lines is looked at too. An app reads a document just before it saves
 *     one, so a change made outside is recorded then, before the app's own write goes over it.
 * A read is judged against the copy by those stamps: an older one decides nothing (a list that lags, an answer that comes
 * late); one with the SAME stamp and other lines is the billing system's own wording of what this site wrote, taken
 * quietly; only a NEWER one with other lines is a change made outside.
 *
 * WHAT IS SAID. The preparation app hands a lead's notes to whoever makes the pieces, so a wrong sentence can become a wrong
 * piece. A quantity is stated only for a line matched beyond doubt; anything else is "Removed" and "Added", which is
 * always true. A read with no lines at all, for a document that had some, is never a change. No price is written, no square
 * bracket (it reads as a size) and no multiplication sign (it reads as a count). A missed change is the lesser fault, a wrong
 * sentence the greater.
 *
 * SWITCHES (Zorderz -> Settings, or rules.yml `estimates.outside_changes`), all off or neutral until a business sets them:
 *   zest_outside_watch         off (the default) / on
 *   zest_outside_watch_for     all (the default) / pieces: only documents with a piece the preparation app makes
 *   zest_outside_watch_notes   off (the default) / on: post what changed to the CRM lead as well
 * The hours are the business's usual ones (ZDZ_For_You::default_hours()) unless it gave the watch its own (option
 * zest_outside_watch_hours, in the same shape); filter zest_outside_watch_hours. Filter zest_outside_watch_is_watched has
 * the last word on which documents.
 *
 * This class holds the rules and the table. It never compares an invoice with its estimate (a deposit invoice differs on
 * purpose), never changes a note already on a lead, and never writes to the billing system.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Outside_Watch {

	const SWITCH_OPT = 'zest_outside_watch';
	const FOR_OPT    = 'zest_outside_watch_for';
	const NOTES_OPT  = 'zest_outside_watch_notes';
	const HOURS_OPT  = 'zest_outside_watch_hours';
	const STATE      = 'zest_outside_watch_state';
	const TABLE_OPT  = 'zest_outside_watch_table';
	const TABLE_VER  = '1';

	const NOTE_TRIES  = 8;        // a refused note is tried on this many passes in a row, then hourly
	const REFUSED_FOR = 1209600;  // 14 days: how long a refused note keeps being tried
	const NO_LEAD_FOR = 2592000;  // 30 days: how long a change with no lead (or no measurements on it) keeps looking
	const RETRY_EVERY = 21600;    // 6 h between those looks
	const CLAIM_STALE = 900;      // a note claimed this long ago and not finished is tried again
	const SETTLE      = 60;       // a change is not posted in its first minute: the app's own save may still be landing
	const KEEP_DAYS   = 200;      // a document not seen for this long leaves the table
	const MAX_CHANGES = 40;       // most sentences kept about one look at one document

	/** note_state on a row. */
	const NOTHING = 0;
	const WAITING = 1;
	const TOLD    = 2;
	const CLAIMED = 3;
	const NO_LEAD = -1;
	const REFUSED = -2;
	const NO_MEAS = -4;   // its lead has no measurements yet

	/** @var callable|null the clock, for tests; null means time() */
	public static $clock = null;

	public static function now(): int {
		return is_callable( self::$clock ) ? (int) call_user_func( self::$clock ) : time();
	}

	public static function is_on(): bool {
		return 'on' === (string) get_option( self::SWITCH_OPT, 'off' );
	}

	/** Are changes made outside also posted to the CRM (one is connected, and the second switch is on)? */
	public static function notes_on(): bool {
		return self::is_on() && 'on' === (string) get_option( self::NOTES_OPT, 'off' ) && class_exists( 'ZEST_Nutshell' ) && null !== ZEST_Nutshell::client();
	}

	/** Has the watch ever run here? */
	private static function ready(): bool {
		return self::TABLE_VER === (string) get_option( self::TABLE_OPT, '' );
	}

	/** Listen while the watch is on, and once it has been: the copy then stays true, and switching it on again tells nothing old. */
	public static function boot(): void {
		if ( self::is_on() || self::ready() ) {
			add_action( 'http_api_debug', array( __CLASS__, 'on_http' ), 10, 5 );
		}
	}

	/** Run $fn with the database's own error printing off: a failed statement must never print a line's words. */
	private static function quiet( callable $fn ) {
		global $wpdb;
		$had = is_object( $wpdb ) && method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
		try {
			return $fn();
		} finally {
			if ( null !== $had ) {
				$wpdb->suppress_errors( $had );
			}
		}
	}

	/* ================================================================== hours, and which documents */

	/** Is $now inside these hours ({ days: 1 (Monday) to 7, start, end: "HH:MM" }) in this zone? An end before the start runs past midnight; a `week` gives each day its own stretches (ZDZ_Work_Week). */
	public static function in_hours( int $now, array $hours, DateTimeZone $tz ): bool {
		$d     = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );
		$at    = $d->format( 'H:i' );
		$day   = (int) $d->format( 'N' );
		if ( ! empty( $hours['week'] ) ) {
			return ZDZ_Work_Week::is_open( $hours, $day, 60 * (int) $d->format( 'G' ) + (int) $d->format( 'i' ) );
		}
		$days  = array_map( 'intval', (array) ( $hours['days'] ?? array() ) );
		$start = (string) ( $hours['start'] ?? '' );
		$end   = (string) ( $hours['end'] ?? '' );
		if ( $start < $end ) {
			return in_array( $day, $days, true ) && $at >= $start && $at < $end;
		}
		$before = 1 === $day ? 7 : $day - 1;
		return ( in_array( $day, $days, true ) && $at >= $start ) || ( in_array( $before, $days, true ) && $at < $end );
	}

	/** The hours it runs in: its own, else the business's usual ones. Hours that cannot be read are never "always". */
	public static function hours(): array {
		if ( ! class_exists( 'ZDZ_For_You' ) ) {
			return array( 'days' => array( 1, 2, 3, 4, 5 ), 'start' => '09:00', 'end' => '17:00' );
		}
		$h = ZDZ_For_You::sanitize_hours( get_option( self::HOURS_OPT, null ) ) ?? ZDZ_For_You::default_hours();
		return ZDZ_For_You::sanitize_hours( apply_filters( self::HOURS_OPT, $h ) ) ?? $h;
	}

	/** Is this document one to watch? (While the preparation app does not say what a piece is, "pieces" narrows nothing.) */
	public static function is_watched( array $doc, string $kind ): bool {
		$is = true;
		if ( 'pieces' === (string) get_option( self::FOR_OPT, 'all' ) && null !== apply_filters( 'zdz_prep_piece_kind', null, 'x' ) ) {
			$is = (bool) ZEST_FB_Sizes::kinds( ZEST_Line_Edits::lines_from_doc( $doc ) );
		}
		/**
		 * Whether a billing document's changes are watched.
		 *
		 * @param bool   $is   By the switch.
		 * @param array  $doc  The document as the billing system has it.
		 * @param string $kind estimate | invoice
		 */
		return (bool) apply_filters( 'zest_outside_watch_is_watched', $is, $doc, $kind );
	}

	/* ================================================================== lines, and what changed (pure) */

	/** The lines as kept and compared: name, description, quantity, price; access codes cut. */
	public static function lines_of( array $doc ): array {
		$out = array();
		foreach ( ZEST_Line_Edits::lines_from_doc( $doc ) as $l ) {
			$out[] = array(
				'name'        => self::squash( (string) $l['name'] ),
				'description' => self::squash( (string) $l['description'] ),
				'qty'         => ZEST_Line_Edits::fmt( $l['qty'] ),
				'rate'        => ZEST_Line_Edits::fmt( $l['rate'] ),
			);
		}
		return $out;
	}

	private static function squash( string $s ): string {
		$s = class_exists( 'ZEST_Sealed' ) ? (string) ZEST_Sealed::cut( $s ) : $s;
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	public static function fingerprint( array $lines ): string {
		return hash( 'sha256', (string) wp_json_encode( array_values( $lines ) ) );
	}

	/** What a line is matched by, letter case aside. */
	private static function key( array $l, string $by ): string {
		$n = mb_strtolower( (string) $l['name'], 'UTF-8' );
		$d = mb_strtolower( (string) $l['description'], 'UTF-8' );
		if ( 'name' === $by ) {
			return $n;
		}
		if ( 'description' === $by ) {
			return $d;
		}
		return $n . "\x1f" . $d . ( 'all' === $by ? "\x1f" . $l['qty'] . "\x1f" . $l['rate'] : '' );
	}

	/**
	 * What changed between two sets of lines, by code: a list of { t, label, from, to }, t one of renamed | described | qty |
	 * price | removed | added | more. say() puts one in words.
	 *
	 * A line is its old self only beyond doubt. Lines the same in every part pair off first, as many as there are on both
	 * sides. Then by its exact words, where exactly ONE unmatched line on each side bears them; then by its name alone, the
	 * same way and only when its quantity is the same; then the same by its description. Whatever is left on the old side was
	 * removed, on the new side added. So a quantity is said to have changed only on a line known to be the same line. A
	 * change of order alone is no change.
	 */
	public static function diff( array $old, array $new ): array {
		$old    = array_values( $old );
		$new    = array_values( $new );
		$pairs  = array();
		$used_o = array();
		$used_n = array();
		foreach ( $new as $j => $nl ) {
			foreach ( $old as $i => $ol ) {
				if ( ! isset( $used_o[ $i ] ) && self::key( $ol, 'all' ) === self::key( $nl, 'all' ) ) {
					$pairs[ $j ]  = $i;
					$used_o[ $i ] = true;
					$used_n[ $j ] = true;
					break;
				}
			}
		}
		foreach ( array( 'both', 'name', 'description' ) as $by ) {
			$o_by = self::unmatched( $old, $used_o, $by );
			$n_by = self::unmatched( $new, $used_n, $by );
			foreach ( $n_by as $k => $js ) {
				if ( 1 !== count( $js ) || 1 !== count( $o_by[ $k ] ?? array() ) ) {
					continue;
				}
				$i = $o_by[ $k ][0];
				$j = $js[0];
				// Half its words changed AND its quantity: it cannot be told from one line taken off and another put on.
				if ( 'both' !== $by && $old[ $i ]['qty'] !== $new[ $j ]['qty'] ) {
					continue;
				}
				$pairs[ $j ]  = $i;
				$used_o[ $i ] = true;
				$used_n[ $j ] = true;
			}
		}
		ksort( $pairs );

		$twice = array();   // a name more than one line bears, on either side, is told apart by its description
		foreach ( array( $old, $new ) as $side ) {
			foreach ( array_count_values( array_map( static function ( $l ) { return self::key( $l, 'name' ) . ' '; }, $side ) ) as $k => $n ) {
				$twice[ $k ] = ( $twice[ $k ] ?? false ) || $n > 1;
			}
		}
		$label = static function ( array $l ) use ( $twice ): string {
			$s = ZEST_Line_Edits::plain_words( (string) $l['name'], 80 );
			$d = ZEST_Line_Edits::plain_words( (string) $l['description'], 60 );
			if ( '' === $s ) {
				return $d;
			}
			return ! empty( $twice[ self::key( $l, 'name' ) . ' ' ] ) && '' !== $d ? $s . ' (' . $d . ')' : $s;
		};

		$out = array();
		foreach ( $pairs as $j => $i ) {
			$o = $old[ $i ];
			$n = $new[ $j ];
			$l = $label( $n );
			if ( self::key( $o, 'name' ) !== self::key( $n, 'name' ) ) {
				$out[] = array( 't' => 'renamed', 'label' => $l, 'from' => ZEST_Line_Edits::plain_words( $o['name'] ), 'to' => ZEST_Line_Edits::plain_words( $n['name'] ) );
			}
			if ( $o['description'] !== $n['description'] ) {
				$out[] = array( 't' => 'described', 'label' => $l, 'from' => '', 'to' => ZEST_Line_Edits::plain_words( $n['description'] ) );
			}
			if ( $o['qty'] !== $n['qty'] ) {
				$out[] = array( 't' => 'qty', 'label' => $l, 'from' => $o['qty'], 'to' => $n['qty'] );
			}
			if ( $o['rate'] !== $n['rate'] ) {
				$out[] = array( 't' => 'price', 'label' => $l, 'from' => '', 'to' => '' );
			}
		}
		foreach ( array_diff_key( $old, $used_o ) as $l ) {
			$out[] = array( 't' => 'removed', 'label' => $label( $l ), 'from' => $l['qty'], 'to' => '' );
		}
		foreach ( array_diff_key( $new, $used_n ) as $l ) {
			$out[] = array( 't' => 'added', 'label' => $label( $l ), 'from' => '', 'to' => $l['qty'] );
		}
		if ( count( $out ) > self::MAX_CHANGES ) {
			$more  = count( $out ) - self::MAX_CHANGES;
			$out   = array_slice( $out, 0, self::MAX_CHANGES );
			$out[] = array( 't' => 'more', 'label' => '', 'from' => '', 'to' => (string) $more );
		}
		return $out;
	}

	/** The lines not matched yet, by what they are matched on: key => [ index, ... ]. */
	private static function unmatched( array $lines, array $used, string $by ): array {
		$out = array();
		foreach ( $lines as $i => $l ) {
			$k = self::key( $l, $by );
			if ( ! isset( $used[ $i ] ) && ( 'both' === $by || '' !== $k ) ) {
				$out[ $k ][] = $i;
			}
		}
		return $out;
	}

	/** One change in words, for the screen. */
	public static function say( array $c ): string {
		switch ( $c['t'] ?? '' ) {
			case 'renamed':
				/* translators: 1: a line's old name, 2: its new name */
				return sprintf( __( '"%1$s" is now named "%2$s"', 'zorderz' ), $c['from'], $c['to'] );
			case 'described':
				return $c['label'] . ': ' . ( '' === $c['to'] ? __( 'its description was taken off', 'zorderz' )
					/* translators: %s: a description */
					: sprintf( __( 'its description now reads "%s"', 'zorderz' ), $c['to'] ) );
			case 'qty':
				/* translators: 1: a line's name, 2: the old quantity, 3: the new one */
				return sprintf( __( '%1$s: quantity changed from %2$s to %3$s', 'zorderz' ), $c['label'], $c['from'], $c['to'] );
			case 'price':
				/* translators: %s: a line's name */
				return sprintf( __( '%s: its price changed', 'zorderz' ), $c['label'] );
			case 'removed':
				/* translators: 1: a line's name, 2: its quantity */
				return sprintf( __( 'Removed: %1$s (quantity %2$s)', 'zorderz' ), $c['label'], $c['from'] );
			case 'added':
				/* translators: 1: a line's name, 2: its quantity */
				return sprintf( __( 'Added: %1$s (quantity %2$s)', 'zorderz' ), $c['label'], $c['to'] );
			case 'more':
				/* translators: %s: how many */
				return sprintf( __( 'and %s more (open the document to see them all)', 'zorderz' ), $c['to'] );
		}
		return '';
	}

	/** The same for a note on the lead: the preparation app reads the counts out of these, so they are never translated. */
	private static function note_words( array $c ): string {
		$say = array(
			'renamed'   => '"' . $c['from'] . '" is now named "' . $c['to'] . '"',
			'described' => $c['label'] . ': ' . ( '' === $c['to'] ? 'its description was taken off' : 'its description now reads "' . $c['to'] . '"' ),
			'qty'       => $c['label'] . ': quantity changed from ' . $c['from'] . ' to ' . $c['to'],
			'price'     => $c['label'] . ': its price changed',
			'removed'   => 'Removed: ' . $c['label'] . ' (quantity ' . $c['from'] . ')',
			'added'     => 'Added: ' . $c['label'] . ' (quantity ' . $c['to'] . ')',
			'more'      => 'and ' . $c['to'] . ' more (open the document to see them all)',
		);
		return $say[ $c['t'] ?? '' ] ?? '';
	}

	/**
	 * The note for the lead. $entries: { at: unix time noticed, what: diff() } oldest first. "Note written:" is when the
	 * newest change was NOTICED, not when the note was posted: a note that waited days for a lead must not read as newer than
	 * measurements added in between.
	 */
	public static function note_text( string $kind, string $number, string $est_num, array $entries, int $now ): string {
		$inv = 'invoice' === $kind;
		$out = array(
			ZEST_Change_Note::heading( ZEST_Change_Note::OUTSIDE ),
			( $inv ? 'Invoice' : 'Estimate' ) . ' #' . $number . ( $inv ? ' (estimate #' . $est_num . ')' : '' ) . ' was changed outside the Estimates app.',
			'Estimate #: ' . $est_num,
		);
		if ( $inv ) {
			$out[] = 'These are changes to the INVOICE. The estimate\'s own lines are as they were unless a note says otherwise.';
		}
		$newest = 0;
		foreach ( $entries as $e ) {
			$at     = (int) ( $e['at'] ?? $now );
			$newest = max( $newest, $at );
			$out[]  = 'Noticed ' . ZEST_Change_Note::when( $at ) . ':';
			foreach ( (array) ( $e['what'] ?? array() ) as $c ) {
				$out[] = "\u{2022} " . ( $inv ? 'On invoice #' . $number . ': ' : '' ) . self::note_words( (array) $c + array( 't' => '', 'label' => '', 'from' => '', 'to' => '' ) );
			}
		}
		$out[] = '(Made in the billing system itself, not in the Estimates app. The times are when it was noticed, not when the change was made.)';
		$out[] = 'Note written: ' . ZEST_Change_Note::stamp( $newest > 0 ? $newest : $now );
		return implode( "\n", $out );
	}

	/* ================================================================== the table */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_outside_watch';
	}

	/**
	 * One row per document watched: its lines as last seen, what changed and has not been told yet, and what was told.
	 * fb_updated: the billing system's own stamp of the copy. app_flag: this site wrote lines and the answer did not show
	 * them as stored (see app_put()). Made and upgraded with the app's other tables (ZEST_DB::install()).
	 */
	public static function schema( string $charset ): string {
		return 'CREATE TABLE ' . self::table() . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			doc_kind VARCHAR(10) NOT NULL DEFAULT '',
			billing_id VARCHAR(20) NOT NULL DEFAULT '',
			doc_number VARCHAR(40) NOT NULL DEFAULT '',
			est_id VARCHAR(20) NOT NULL DEFAULT '',
			lines_json LONGTEXT NULL,
			hash CHAR(64) NOT NULL DEFAULT '',
			first_seen DATETIME NOT NULL,
			seen_at DATETIME NOT NULL,
			fb_updated VARCHAR(25) NOT NULL DEFAULT '',
			app_flag TINYINT(4) NOT NULL DEFAULT 0,
			changed_at DATETIME NULL DEFAULT NULL,
			pending LONGTEXT NULL,
			told LONGTEXT NULL,
			note_state TINYINT(4) NOT NULL DEFAULT 0,
			note_tries INT(11) NOT NULL DEFAULT 0,
			note_lead BIGINT(20) NOT NULL DEFAULT 0,
			last_try DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uq_doc (doc_kind, billing_id),
			KEY idx_state (note_state),
			KEY idx_seen (seen_at)
		) {$charset}";
	}

	/** Before a pass: the table is there (made again if it went missing), and from now on this site's own writes are kept. */
	public static function ensure_table(): bool {
		global $wpdb;
		$made = $wpdb->query( preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', self::schema( $wpdb->get_charset_collate() ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a fixed statement: the table name is $wpdb->prefix plus a fixed name
		if ( false === $made ) {
			return false;
		}
		if ( ! self::ready() ) {
			update_option( self::TABLE_OPT, self::TABLE_VER, true );
		}
		return true;
	}

	private static function valid( string $kind, string $id ): bool {
		return in_array( $kind, array( 'estimate', 'invoice' ), true ) && (bool) preg_match( '/^[1-9]\d{0,17}$/', $id );
	}

	public static function row( string $kind, string $id ): ?array {
		global $wpdb;
		if ( ! self::valid( $kind, $id ) ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE doc_kind = %s AND billing_id = %s', $kind, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name
		return is_array( $r ) ? $r : null;
	}

	private static function utc( int $t ): string {
		return gmdate( 'Y-m-d H:i:s', $t );
	}

	private static function json( $v ): array {
		$v = is_string( $v ) ? json_decode( $v, true ) : $v;
		return is_array( $v ) ? $v : array();
	}

	/* ================================================================== listening to this site's own requests */

	/**
	 * WordPress' own hook after every HTTP request, from any app on this site. Only one estimate or invoice of the billing
	 * system, only a write that carries lines or a read whose answer does (see the header). It can never fail the request it
	 * listens to.
	 */
	public static function on_http( $response, $context = '', $class = '', $args = array(), $url = '' ): void {
		$doc = ZEST_Billing_Doc::doc_in_url( $url );
		if ( null === $doc || ! self::ready() ) {
			return;
		}
		$method = is_array( $args ) && is_string( $args['method'] ?? null ) ? strtoupper( $args['method'] ) : 'GET';
		if ( 'PUT' !== $method && 'GET' !== $method ) {
			return;
		}
		try {
			$sent = null;
			if ( 'PUT' === $method ) {
				$body = self::json( is_array( $args ) ? ( $args['body'] ?? '' ) : '' );
				$sent = $body[ $doc[0] ]['lines'] ?? null;
				if ( ! is_array( $sent ) || ! $sent ) {
					return;   // terms, notes, a status: it cannot change a line, so it is nothing to the watch
				}
			}
			$code = is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
			if ( $code < 200 || $code >= 300 ) {
				if ( null !== $sent && ( 0 === $code || $code >= 500 ) ) {
					self::app_maybe_wrote( $doc[0], $doc[1] );   // it may have been stored all the same
				}
				return;
			}
			$got = self::json( $response['body'] ?? '' )['response']['result'][ $doc[0] ] ?? null;
			if ( ! is_array( $got ) || (string) ( $got['id'] ?? '' ) !== $doc[1] ) {
				return;
			}
			if ( null !== $sent ) {
				self::app_put( $doc[0], $doc[1], $sent, $got, self::now() );
			} elseif ( self::is_on() ) {
				self::consider( $got, $doc[0], self::now() );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** A write with lines may have landed though its answer did not: the next read that differs is taken quietly. */
	public static function app_maybe_wrote( string $kind, string $id ): void {
		global $wpdb;
		if ( self::valid( $kind, $id ) ) {
			self::quiet( static function () use ( $wpdb, $kind, $id ) {
				return $wpdb->update( self::table(), array( 'app_flag' => 1 ), array( 'doc_kind' => $kind, 'billing_id' => $id ) );
			} );
		}
	}

	/**
	 * This site wrote these lines and the billing system accepted them: they become the copy, as its answer ($got) words
	 * them when it carries lines, else as sent. app_flag after it: 0 the copy is exactly what is stored, under that stamp; 2
	 * the answer carried a stamp and no lines (what was stored may be worded differently); 1 it carried no stamp.
	 *
	 * A change "noticed" by another request in the moment between the write being stored and its answer arriving is this very
	 * write seen early: an entry waiting to be told whose lines are exactly these is taken off again.
	 */
	public static function app_put( string $kind, string $id, array $sent, array $got, int $now ): void {
		global $wpdb;
		if ( ! self::valid( $kind, $id ) || ! self::ready() ) {
			return;
		}
		$has   = is_array( $got['lines'] ?? null ) && $got['lines'];
		$lines = self::lines_of( $has ? $got : array( 'lines' => $sent ) );
		$stamp = ZEST_Billing_Doc::stamp_of( $got );
		if ( ! $lines ) {
			return;
		}
		self::quiet( static function () use ( $wpdb, $kind, $id, $lines, $stamp, $got, $has, $now ) {
			$row = self::row( $kind, $id );
			if ( ! $row ) {
				return $has && self::is_on() ? self::take( $got, $kind, $now ) : '';   // first seen at this site's own write: its first copy
			}
			$hash = self::fingerprint( $lines );
			$set  = array( 'lines_json' => wp_json_encode( $lines ), 'hash' => $hash, 'seen_at' => self::utc( $now ), 'app_flag' => '' === $stamp ? 1 : ( $has ? 0 : 2 ) );
			if ( '' !== $stamp && strcmp( $stamp, (string) $row['fb_updated'] ) > 0 ) {
				$set['fb_updated'] = $stamp;
			}
			$pending = self::json( $row['pending'] );
			if ( $pending && self::CLAIMED !== (int) $row['note_state'] ) {
				$keep = array_values( array_filter( $pending, static function ( $e ) use ( $hash ) {
					return ! is_array( $e ) || (string) ( $e['h'] ?? '' ) !== $hash;
				} ) );
				if ( count( $keep ) !== count( $pending ) ) {
					$set['pending'] = $keep ? wp_json_encode( $keep ) : null;
					if ( ! $keep ) {
						$set['note_state'] = null !== $row['told'] ? self::TOLD : self::NOTHING;
					}
				}
			}
			return $wpdb->update( self::table(), $set, array( 'id' => (int) $row['id'] ) );
		} );
	}

	/* ================================================================== one document as just read */

	/**
	 * Take one document the billing system just returned.
	 *
	 * @return string skip (not watched, or not a read to judge by) | new | same | stale (no newer than the copy) | quiet
	 *                (other lines, taken without a word) | changed | error
	 */
	public static function consider( array $doc, string $kind, int $now ): string {
		return (string) self::quiet( static function () use ( $doc, $kind, $now ) {
			return self::take( $doc, $kind, $now );
		} );
	}

	private static function take( array $doc, string $kind, int $now ): string {
		global $wpdb;
		$id = (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) );
		// deleted, not one to watch, or a read that came without lines (never read as "no lines")
		if ( ! self::valid( $kind, $id ) || 1 === (int) ( $doc['vis_state'] ?? 0 ) || ! is_array( $doc['lines'] ?? null ) || ! self::is_watched( $doc, $kind ) ) {
			return 'skip';
		}
		$lines = self::lines_of( $doc );
		$hash  = self::fingerprint( $lines );
		$stamp = ZEST_Billing_Doc::stamp_of( $doc );
		$est   = 'invoice' === $kind ? ltrim( (string) preg_replace( '/\D/', '', (string) ( $doc['estimateid'] ?? '' ) ), '0' ) : '';
		$ids   = array( 'doc_number' => substr( (string) ( $doc[ $kind . '_number' ] ?? '' ), 0, 40 ), 'est_id' => substr( $est, 0, 20 ) );
		$row   = self::row( $kind, $id );
		if ( ! $row ) {
			if ( ! $lines ) {
				return 'skip';
			}
			$new = array( 'doc_kind' => $kind, 'billing_id' => $id, 'lines_json' => wp_json_encode( $lines ), 'hash' => $hash, 'fb_updated' => $stamp, 'first_seen' => self::utc( $now ), 'seen_at' => self::utc( $now ) );
			return $wpdb->insert( self::table(), $new + $ids ) ? 'new' : 'error';
		}
		$had = (string) $row['fb_updated'];
		if ( ( '' !== $stamp && '' !== $had && strcmp( $stamp, $had ) < 0 ) || ( '' === $stamp && '' !== $had && $hash !== (string) $row['hash'] ) ) {
			return 'stale';   // older than the copy, or it cannot say how old it is against a copy that can
		}
		$flag  = (int) $row['app_flag'];
		$where = array( 'id' => (int) $row['id'] );
		if ( $hash === (string) $row['hash'] ) {
			$set   = $flag ? array( 'app_flag' => 0 ) : array();   // this read shows what this site wrote
			$set  += '' !== $stamp && $stamp !== $had ? array( 'fb_updated' => $stamp ) : array();
			$moved = $ids['doc_number'] !== (string) $row['doc_number'] || $ids['est_id'] !== (string) $row['est_id'];
			if ( $moved || $now - (int) strtotime( $row['seen_at'] . ' UTC' ) > 3600 ) {
				$set += $ids + array( 'seen_at' => self::utc( $now ) );
			}
			if ( $set ) {
				$wpdb->update( self::table(), $set, $where );
			}
			return 'same';
		}
		$old = self::json( $row['lines_json'] );
		if ( ! $lines && $old ) {
			return 'skip';   // every line gone in one read is not believed: a later read with lines decides
		}
		$newer = '' === $had || ( '' !== $stamp && strcmp( $stamp, $had ) > 0 );
		if ( 1 === $flag && ! $newer ) {
			return 'stale';   // the copy's stamp is from before this site's write, and so is this read
		}
		$set  = array( 'lines_json' => wp_json_encode( $lines ), 'hash' => $hash, 'seen_at' => self::utc( $now ), 'app_flag' => 0 ) + $ids;
		$set += '' !== $stamp ? array( 'fb_updated' => $stamp ) : array();
		// Only one of two reads that see the same change may record it: the copy they both read must still be there.
		$where += array( 'hash' => (string) $row['hash'] );
		$what   = $newer && ! $flag ? self::diff( $old, $lines ) : array();
		if ( ! $what ) {
			// the same stamp (its own wording of what this site wrote), the first read after a write whose stored wording was
			// never seen, or only the order moved
			return false !== $wpdb->update( self::table(), $set, $where ) ? 'quiet' : 'error';
		}
		$state             = (int) $row['note_state'];
		$pending           = in_array( $state, array( self::TOLD, self::NOTHING ), true ) ? array() : self::json( $row['pending'] );
		$pending[]         = array( 'at' => $now, 'what' => $what, 'h' => $hash );
		$set['pending']    = wp_json_encode( array_slice( $pending, -10 ) );
		$set['changed_at'] = self::utc( $now );
		if ( self::CLAIMED !== $state ) {
			// (a row whose note is being posted this moment stays claimed: its poster puts it back to waiting for what is left)
			$set += array( 'note_state' => self::WAITING, 'note_tries' => 0, 'last_try' => null );
		}
		$got = $wpdb->update( self::table(), $set, $where );
		return false === $got ? 'error' : ( 0 === (int) $got ? 'same' : 'changed' );
	}

	/* ================================================================== notes waiting to be posted */

	/** Rows whose change has not reached the CRM and is due a try, the oldest change first. */
	public static function due( int $now, int $limit ): array {
		global $wpdb;
		$rows = self::quiet( static function () use ( $wpdb, $now, $limit ) {
			return $wpdb->get_results( $wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE changed_at IS NOT NULL AND pending IS NOT NULL AND ( ( note_state = 1 AND changed_at <= %s )' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name
				. ' OR ( note_state = -2 AND changed_at > %s AND ( note_tries < %d OR last_try IS NULL OR last_try < %s ) )'
				. ' OR ( note_state IN (-1,-4) AND changed_at > %s AND ( last_try IS NULL OR last_try < %s ) )'
				. ' OR ( note_state = 3 AND ( last_try IS NULL OR last_try < %s ) ) ) ORDER BY changed_at ASC, id ASC LIMIT %d',
				self::utc( $now - self::SETTLE ), self::utc( $now - self::REFUSED_FOR ), self::NOTE_TRIES, self::utc( $now - 3600 ),
				self::utc( $now - self::NO_LEAD_FOR ), self::utc( $now - self::RETRY_EVERY ), self::utc( $now - self::CLAIM_STALE ), max( 1, $limit )
			), ARRAY_A );
		} );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Take one row to post: only one request (a pass, or a person pressing "Tell the CRM again") gets it. A claimed row can be
	 * taken again only after CLAIM_STALE: a claim is a note on its way. The row as claimed, or null when another has it.
	 */
	public static function claim( int $row_id, int $now ): ?array {
		global $wpdb;
		return self::quiet( static function () use ( $wpdb, $row_id, $now ) {
			// note_tries moves with every claim, so the statement always changes the row it takes
			$got = $wpdb->query( $wpdb->prepare(
				'UPDATE ' . self::table() . ' SET note_state = 3, last_try = %s, note_tries = note_tries + 1 WHERE id = %d AND ( note_state IN (1,-1,-2,-4) OR ( note_state = 3 AND ( last_try IS NULL OR last_try < %s ) ) )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name
				self::utc( $now ), $row_id, self::utc( $now - self::CLAIM_STALE )
			) );
			$row = 1 === (int) $got ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $row_id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
			return is_array( $row ) ? $row : null;
		} );
	}

	/**
	 * How a claimed row's try went: $lead > 0 told; else NO_LEAD, NO_MEAS or REFUSED. Only the entries that were posted leave
	 * "pending": a change noticed while the note was on its way stays, and the row waits again for it. Written only if
	 * "pending" is still what was read, and tried again if a read slipped in between.
	 */
	public static function mark_note( array $claimed, int $lead, int $now ): void {
		self::quiet( static function () use ( $claimed, $lead, $now ) {
			for ( $try = 0; $try < 3 && ! self::mark_once( $claimed, $lead, $now ); $try++ ) {
				continue;
			}
			return true;
		} );
	}

	private static function mark_once( array $claimed, int $lead, int $now ): bool {
		global $wpdb;
		$t     = self::table();
		$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $claimed['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name
		if ( ! is_array( $fresh ) || self::CLAIMED !== (int) $fresh['note_state'] ) {
			return true;
		}
		$set = array( 'last_try' => self::utc( $now ) );
		if ( $lead > 0 ) {
			$posted = self::json( $claimed['pending'] );
			$sent   = array_map( 'wp_json_encode', $posted );
			$left   = array();
			foreach ( self::json( $fresh['pending'] ) as $e ) {
				$k = array_search( wp_json_encode( $e ), $sent, true );
				if ( false === $k ) {
					$left[] = $e;
				} else {
					unset( $sent[ $k ] );
				}
			}
			$set += array( 'note_lead' => $lead, 'told' => wp_json_encode( array( 'at' => $now, 'entries' => $posted ) ), 'pending' => $left ? wp_json_encode( $left ) : null, 'note_state' => $left ? self::WAITING : self::TOLD );
			$set += $left ? array( 'note_tries' => 0 ) : array();
		} else {
			$set['note_state'] = in_array( $lead, array( self::NO_LEAD, self::NO_MEAS ), true ) ? $lead : self::REFUSED;
		}
		$got = $wpdb->update( $t, $set, array( 'id' => (int) $fresh['id'], 'note_state' => self::CLAIMED, 'hash' => (string) $fresh['hash'] ) );
		return false === $got || (int) $got > 0;   // 0: a change was noticed this instant (its lines moved the hash): read again, decide again
	}

	/* ================================================================== the document's screen */

	/**
	 * What the document's own screen shows: { entries: [ { when, what: string[], told, say } ], state }. state: told |
	 * held (kept and shown; posting is off) | waiting | no_lead | no_meas | refused; say: where the CRM stands with it.
	 */
	public static function for_view( string $kind, string $id ): ?array {
		$row = self::ready() ? self::quiet( static function () use ( $kind, $id ) { return self::row( $kind, $id ); } ) : null;
		if ( ! $row ) {
			return null;
		}
		$say = array(
			'told'    => __( 'On the CRM lead.', 'zorderz' ),
			'held'    => __( 'Kept here. Changes made in the billing system itself are not sent to the CRM.', 'zorderz' ),
			'waiting' => __( 'On its way to the CRM lead.', 'zorderz' ),
			'no_lead' => __( 'No CRM lead names this estimate, so the CRM does not have it.', 'zorderz' ),
			'no_meas' => __( 'Its CRM lead has no measurements yet, so this was not added to it.', 'zorderz' ),
			'refused' => __( 'Not on the CRM lead yet: the CRM did not take it. It is tried again.', 'zorderz' ),
		);
		$list = static function ( array $entries, string $state ) use ( $say ): array {
			$o = array();
			foreach ( $entries as $e ) {
				if ( is_array( $e ) && ! empty( $e['what'] ) ) {
					$o[] = array(
						'when' => ZEST_Change_Note::when( (int) ( $e['at'] ?? 0 ) ),
						'what' => array_values( array_filter( array_map( static function ( $c ) { return self::say( (array) $c + array( 't' => '', 'label' => '', 'from' => '', 'to' => '' ) ); }, (array) $e['what'] ), 'strlen' ) ),
						'told' => 'told' === $state,
						'say'  => $say[ $state ] ?? '',
					);
				}
			}
			return $o;
		};
		$out   = $list( (array) ( self::json( $row['told'] )['entries'] ?? array() ), 'told' );
		$state = 'told';
		$note  = (int) $row['note_state'];
		if ( ! in_array( $note, array( self::NOTHING, self::TOLD ), true ) ) {
			$states = array( self::WAITING => 'waiting', self::CLAIMED => 'waiting', self::NO_LEAD => 'no_lead', self::NO_MEAS => 'no_meas', self::REFUSED => 'refused' );
			$state  = self::notes_on() ? ( $states[ $note ] ?? 'waiting' ) : 'held';
			$out    = array_merge( $out, $list( self::json( $row['pending'] ), $state ) );
		}
		return $out ? array( 'entries' => $out, 'state' => $state ) : null;
	}

	/** Did this document's outside change try to reach the CRM and not get there? */
	public static function is_untold( string $kind, string $id ): bool {
		$v = self::notes_on() ? self::for_view( $kind, $id ) : null;
		return $v && in_array( $v['state'], array( 'no_lead', 'no_meas', 'refused' ), true );
	}

	/* ================================================================== the pass's own state */

	public static function state(): array {
		$s = get_option( self::STATE, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'last_ok' => (int) ( $s['last_ok'] ?? 0 ),
			'list'    => (int) ( $s['list'] ?? 0 ),
			'page'    => max( 1, (int) ( $s['page'] ?? 1 ) ),
			'pruned'  => (int) ( $s['pruned'] ?? 0 ),
		);
	}

	public static function save_state( array $s ): void {
		update_option( self::STATE, $s, false );
	}

	/** A document not seen for KEEP_DAYS leaves the table, whatever it was waiting for: its lines are not kept for ever. */
	public static function prune( int $now ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE seen_at < %s', self::utc( $now - self::KEEP_DAYS * 86400 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name
	}
}
