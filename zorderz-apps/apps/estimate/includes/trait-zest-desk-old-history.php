<?php
/**
 * ZEST_Desk_Old_History - ZEST_Desk_Old and the sealed history of the billing system (ZEST_History_Copy).
 *
 *   history_doc()   an estimate made in the billing system itself, which this site has no lines of, as an older document
 *   invoiced()      has the billing system an invoice of this estimate already?
 *   and two doors for the history: how Estimates' own row reads as a document, and which rows are real ones
 *
 * WHO. Such an estimate is nobody's here: only those who see every older document may open one, and only while an
 * administrator allows it and the history is on (ZEST_History_Copy::opens()).
 *
 * WHAT MAY BE SENT AGAIN. Whether it is open, deleted, accepted, or changed since it was copied is the assistant's ledger's to
 * say, or the copy's, whichever knows more; what is not known is refused, never let through. Its customer's page is drawn from
 * its lines alone, so one with a tax or a discount, in another currency, with a line longer than the desk keeps, or with a number
 * the page cannot show, is refused with the reason, and can still be read.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Old_History {

	/** The history's class (tests name their own). */
	public static $history = 'ZEST_History_Copy';

	/** What the desk keeps of a line's name and description. */
	private static $line_max = array( 'name' => 200, 'description' => 2000 );

	/** May estimates of the history be opened now? */
	private static function history_opens(): bool {
		return class_exists( self::$history ) && self::$history::opens();
	}

	/** It could not be read just now: said so, never "not found". */
	private static function history_unread( string $words ): ?array {
		self::$read_failed = true;
		self::$none_words  = $words;
		return null;
	}

	/** An estimate with no row in Estimates, from the sealed history; null: not found, or not read just now (none_words()). */
	private static function history_doc( int $uid, string $id ): ?array {
		if ( ! self::admin_tier( $uid ) || ! self::history_opens() ) {
			return null;
		}
		$db  = self::db();
		$any = $db->get_var( $db->prepare( 'SELECT id FROM ' . self::est_table() . ' WHERE billing_doc_id = %s LIMIT 1', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		$h   = self::failed() ? null : ( null === $any ? self::$history::whole( array( $id ) ) : array() );   // a row that is no real one: a test, or voided. It stays hidden
		if ( null === $h ) {
			return self::history_unread( self::say( 'H_UNREAD' ) );
		}
		if ( ! isset( $h[ $id ] ) ) {
			return null;
		}
		$led = self::ledger_estimates( array( $id ) );
		$dec = self::declined_ids( array( $id ) );
		$at  = false === $led || null === $dec ? null : self::ledger_stamp( $id );
		if ( null === $at ) {
			return self::history_unread( self::say( 'H_UNREAD' ) );
		}
		$l = is_array( $led ) ? ( $led[ $id ] ?? null ) : null;
		if ( null === $l ) {
			return null;   // the ledger does not know it: nor does the list
		}
		$d = self::$history::whole_doc( $uid, $id );
		if ( isset( $d['code'] ) ) {
			return self::history_unread( 'history_locked' === $d['code'] ? (string) $d['message'] : self::say( 'H_UNREAD' ) );   // (this site's table says it is there)
		}
		return self::history_checked( $d, $l, $at, isset( $dec[ $id ] ), $h[ $id ] );
	}

	/** The ledger's stamp of this estimate ('' for none), or null when it could not be read. */
	private static function ledger_stamp( string $id ): ?string {
		$db = self::db();
		$t  = $db->prefix . 'zana_ledger_estimates';
		$st = self::col_state( $t, 'fb_updated' );
		if ( 'yes' !== $st || ! ctype_digit( $id ) ) {
			return 'failed' === $st ? null : '';
		}
		$v = $db->get_var( "SELECT fb_updated FROM {$t} WHERE estimate_id = " . (int) $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's fixed table name and a whole number
		return self::failed() ? null : ZEST_History_Body::stamp( $v );
	}

	/** The copy's document ($d), with where it stands by the ledger ($l, $stamp), declined here or not, and what the history knows of it ($h). */
	private static function history_checked( array $d, array $l, string $stamp, bool $declined, array $h ): ?array {
		$words = array_flip( self::WORDS );
		$label = strtolower( trim( (string) $l['status_label'] ) );
		// a word this app does not know is not "open", whichever of the two says it: the copy can be the newer one
		$known = ! empty( $l['invoiced'] ) || ! empty( $l['accepted'] ) || ( isset( $words[ $d['status'] ] ) && ( '' === $label || isset( $words[ $label ] ) ) );
		list( $st, $vis, $there ) = self::est_status( array(), $l );
		$st  = max( $st, $words[ $d['status'] ] ?? 1 );
		$vis = in_array( 1, array( $vis, $d['vis_state'] ), true ) ? 1 : max( $vis, $d['vis_state'] );
		if ( 1 === $vis ) {
			return null;   // deleted there, by either
		}
		$number = (string) $d['number'];
		$long   = false;
		foreach ( $d['lines'] as $i => $x ) {
			foreach ( self::$line_max as $k => $max ) {
				$d['lines'][ $i ][ $k ] = ZEST_Desk::cut_text( (string) $x[ $k ] );
				$long                   = $long || self::clip( $d['lines'][ $i ][ $k ], $max ) !== $d['lines'][ $i ][ $k ];
			}
			unset( $d['lines'][ $i ]['taxes'] );   // the desk's own lines carry its own taxes; these stand in the total, and such an estimate is not sent again
		}
		$mail           = self::index_email( $d['client_id'] );   // an address corrected since is used, as for any other
		$cust           = array( 'country' => self::abroad( (string) $d['customer']['country'] ) ) + $d['customer'];
		$d['customer']  = self::customer( $cust );
		$d['email']     = '' !== $mail ? $mail : $d['customer']['email'];
		$d['number']    = self::number( $number, (string) $d['fb_id'] );
		$d['notes']     = ZEST_Desk::cut_text( (string) $d['notes'] );
		$d['terms']     = ZEST_Desk::cut_text( (string) $d['terms'] );
		$d['reference'] = ZEST_Desk::cut_text( (string) $d['reference'] );
		$d['status']    = self::est_word( $st, $vis, $declined );
		if ( ! $known && ! in_array( $d['status'], array( 'declined', 'archived' ), true ) ) {
			$d['status'] = '';   // none, as in the list; never "Draft"
		}
		$d['fb_word']   = $d['status'];
		$d['declined']  = $st <= 4 && $declined;
		$d['vis_state'] = $vis;
		$d['open']      = $known && $st <= 4 && 0 === $vis && ! $declined;
		$d['stale']     = in_array( $h['want'], array( 1, 2 ), true ) || null === $there || abs( $there - $d['amount_cents'] ) > 1 || '' === $stamp || $stamp > $d['fb_updated'];
		$d['unchecked'] = false;
		$aside          = 3 === $h['want'];
		if ( ! $d['stale'] && ! $aside ) {
			$d['as_of'] = self::ledger_as_of( 'estimates' );   // one known to be older keeps its own time, when it was made
		}
		// what keeps it from being sent again, beside refusal()'s own: accepted, declined, archived, no prices, the deposit limit
		$no = '';
		if ( $aside ) {
			$no = 'not_found' === $h['why'] ? 'UNKNOWN' : 'NEWEST';
		} elseif ( $d['stale'] ) {
			$no = 'CHANGED';
		} elseif ( ! $known ) {
			$no = 'UNKNOWN';
		} elseif ( ! in_array( $d['currency'], array( '', ZEST_History_Body::currency() ), true ) ) {
			$no = 'CURRENCY';
		} elseif ( 0 !== $d['adjust_cents'] || 0 !== $d['discount_cents'] || $d['subtotal_cents'] !== $d['amount_cents'] ) {
			$no = 'TOTALS';
		} elseif ( $number !== $d['number'] ) {
			$no = 'NUMBER';   // the customer would get another number than the billing system's
		} elseif ( $long ) {
			$no = 'LONG';
		}
		$d['no'] = '' === $no ? null : array( 'code' => 'CHANGED' === $no ? 'stale' : 'history_' . strtolower( $no ), 'message' => self::say( 'H_' . $no ) );
		return $d;
	}

	/** Why the older document behind a record that came from the history cannot be read now ($old: old_of_body()), in words; '' for any other record. */
	public static function history_none( int $uid, array $old ): string {
		if ( '' !== self::$none_words ) {
			return self::$none_words;
		}
		if ( 'history' !== (string) ( $old['source'] ?? '' ) || ! class_exists( self::$history ) ) {
			return '';
		}
		if ( ! self::$history::keeps() ) {
			return self::say( 'H_OFF' );
		}
		return self::say( ! self::admin_tier( $uid ) ? 'H_WHO' : ( self::history_opens() ? 'H_GONE' : 'H_FORBIDDEN' ) );
	}

	/**
	 * Does the desk's record ($body) hold other words than the history's document $d now: its lines and notes, or its terms (also
	 * terms added where it had none)? Then it is not sent again: the customer would read what the billing system no longer
	 * says, and their approval could never be marked there. The same rule as fb_still().
	 */
	public static function history_reworded( array $d, array $body ): bool {
		if ( 'history' !== (string) $d['source'] ) {
			return false;
		}
		$now  = self::seen_print( $d['lines'], (string) $d['notes'], (string) $d['terms'] );
		$held = self::seen_of_body( $body );
		return $now['ln'] !== $held['ln'] || ! self::terms_same( $held, $now );
	}

	/** Did this record's document come from the history? Then its page shows the billing system's own terms. */
	private static function from_history( array $body ): bool {
		return 'history' === (string) ( self::old_of_body( $body )['source'] ?? '' );
	}

	/** The rows of the list that were made in the billing system itself, with those the history has whole marked: they open (in_copy). */
	private static function with_history( array $rows ): array {
		$ids   = array_column( array_filter( $rows, static function ( $r ) {
			return ! empty( $r['fb_only'] );
		} ), 'fb_id' );
		$whole = $ids && self::history_opens() ? (array) self::$history::whole( $ids ) : array();
		$dec   = $whole ? (array) self::declined_ids( array_map( 'strval', array_keys( $whole ) ) ) : array();
		foreach ( $rows as $i => $r ) {
			if ( empty( $r['fb_only'] ) || ! isset( $whole[ $r['fb_id'] ] ) ) {
				continue;
			}
			$rows[ $i ]['in_copy'] = true;
			if ( isset( $dec[ $r['fb_id'] ] ) && ! in_array( $r['status'], array( 'accepted', 'invoiced' ), true ) ) {
				$rows[ $i ] = array( 'status' => 'declined', 'fb_word' => 'declined', 'open' => false ) + $rows[ $i ];
			}
		}
		return $rows;
	}

	/** The ledger's total of the estimates this site has no row of, as est_now() has them (`ln` null: their words are not compared here). */
	private static function bare_now( array $ids, array $now ): array {
		$bare = class_exists( self::$history ) && self::$history::keeps() ? array_values( array_diff( array_map( 'strval', $ids ), array_map( 'strval', array_keys( $now ) ) ) ) : array();
		foreach ( $bare ? (array) self::ledger_estimates( $bare ) : array() as $id => $l ) {
			if ( is_numeric( $l['amount'] ?? null ) ) {
				$cents      = self::minor( $l['amount'] );
				$now[ $id ] = array( 'amount' => $cents, 'ledger' => $cents, 'ln' => null );
			}
		}
		return $now;
	}

	/* ================================================================== was it invoiced there? */

	/**
	 * Has the billing system an invoice of this estimate already, by what this site has: Estimates' rows of it, or the ledger?
	 * { number: the invoice's own, '' when it is not known here; key: what a person's "make a second one" confirms }, or null: no, or
	 * not known. A copy that cannot be read just now is "not known", and nothing is asked: a question that comes only because a table
	 * was busy teaches people to press past it. One that is only accepted is never called invoiced, and an invoice deleted
	 * there since does not count.
	 */
	public static function invoiced( string $id ): ?array {
		$db = self::db();
		if ( null === $db || ! self::id_ok( 'estimate', $id ) ) {
			return null;
		}
		$is  = false;
		$num = '';
		foreach ( (array) self::rows_of( $id ) as $r ) {
			$inv = (string) ( $r['billing_invoice_id'] ?? '' );
			if ( '' !== $inv && 1 === (int) ( self::inv_copy( $inv )['vis_state'] ?? 0 ) ) {
				continue;   // the row keeps its invoice for good; that one was deleted there
			}
			$is  = $is || 6 === self::est_status( $r, null )[3];
			$num = '' !== $num ? $num : self::number( (string) ( $r['billing_invoice_num'] ?? '' ), '' );
		}
		$led = self::ledger_estimates( array( $id ) );
		$is  = $is || ( is_array( $led ) && ! empty( $led[ $id ]['invoiced'] ) );
		$t   = $db->prefix . 'zana_ledger_invoices';
		if ( ctype_digit( $id ) && 'yes' === self::cols_state( $t, array( 'estimate_id', 'invoice_number', 'vis_state' ) ) ) {
			$rows = self::read( "SELECT invoice_number FROM {$t} WHERE estimate_id = " . (int) $id . ' AND vis_state <> 1 ORDER BY invoice_id DESC LIMIT 1' );
			if ( $rows ) {
				$is  = true;
				$num = '' !== $num ? $num : self::number( (string) $rows[0]['invoice_number'], '' );
			}
		}
		return $is ? array( 'number' => $num, 'key' => $id . ':' . $num ) : null;
	}

	/* ================================================================== two doors for the history */

	/** SQL for "a real row of a billing estimate" (real()), of Estimates' own table. */
	public static function real_rows(): string {
		return self::real();
	}

	/** What the billing system itself said of a row's estimate later than the ledger, for the history's mark of it; null when the ledger's is the later word. */
	public static function history_word( array $row, ?array $led ): ?array {
		$h = self::there_said( $row, $led );
		return 'itself' === $h[1] && ( null !== $h[0] || $h[2] ) ? array( $h[0], $h[2] ) : null;
	}

	/** One Estimates row as the history reads it: [ est_doc(), est_status(), its lines whole, their sum, what the row adds to it ]. */
	public static function history_parts( array $row, ?array $led ): array {
		list( $lines, $sum ) = self::row_doc_lines( $row, true );
		return array( self::est_doc( $row, $led, false, false ), self::est_status( $row, $led ), $lines, $sum, self::row_adjust( $row, $sum ) );
	}
}
