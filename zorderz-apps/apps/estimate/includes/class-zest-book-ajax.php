<?php
/**
 * ZEST_Book_Ajax - the owner's lists: who gets them, their two requests, and the saved copy the document view shows
 * when the billing system does not answer. The reading is ZEST_Book's.
 *
 *   zest_book_estimates {}  the overview behind History for the admin tier: every open estimate this app has, the newest
 *                           of any status, and the ones made in the billing system itself, each row with its
 *                           salesperson, place, main thing sold, amount, status and follow-up
 *   zest_book_invoices  {}  the invoice list (paid, owed), from this site's copies
 *
 * WHO. viewer(): the admin tier (the people who already see every estimate), never the shared device, never an account
 * in Privacy View; the invoice list and every amount only for someone who sees prices. Everyone else's lists are
 * ZEST_Lists', unchanged. The Tools tab stays the admin tier's; a business may keep it for administrators who are not
 * its owner (option zest_tools_for = "administrators", rules.yml `estimates.tools_for`): that hides the tab only, and
 * every request behind it keeps its own checks.
 *
 * THE SAVED COPY. open_doc() reads one document for the document view:
 *   - an answer from the billing system always wins, also a "no" (not found, not allowed): no copy covers one;
 *   - when it does not answer (no connection, a server error, too many requests, the sign-in refused), or is not
 *     connected, the copy this site keeps is shown, to read only, and says so;
 *   - for QUIET_S seconds after it failed to answer, a document with a copy opens from it at once. That note is one for
 *     the whole site, so it is short, any answer clears it, and "Try again" always asks;
 *   - the copy is given only to someone who could open the live document (ZEST_Billing_View::owns()). It can be older
 *     than the document, so before the billing system has been asked it may say "yours" and never "not yours".
 *
 * Nothing here writes to a document, and nothing is logged.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-last-word.php';

class ZEST_Book_Ajax {

	const QUIET_KEY = 'zest_fb_quiet';
	const QUIET_S   = 120;

	/** How long to wait for the billing system when a copy can stand in, and when none can (seconds). */
	const WAIT_COPY = 15;
	const WAIT      = 30;

	/** The newest estimates of any status the overview carries. */
	const RECENT = 500;

	const TOOLS_OPT = 'zest_tools_for';

	public static function init(): void {
		add_action( 'wp_ajax_zest_book_estimates', array( __CLASS__, 'ajax_estimates' ) );
		add_action( 'wp_ajax_zest_book_invoices', array( __CLASS__, 'ajax_invoices' ) );
	}

	/* ================================================================== who */

	/**
	 * What the screen draws for this person (each request is checked again on its own).
	 *
	 * @return array{book:bool,invoices:bool,tools:bool}
	 */
	public static function viewer( int $uid ): array {
		$book = $uid > 0 && ZEST_Access::is_admin_tier( $uid ) && ! ZEST_Access::is_kiosk( $uid )
			&& ! ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $uid ) );
		return array(
			'book'     => $book,
			'invoices' => $book && ZEST_Billing_View::sees_prices( $uid ),
			'tools'    => self::tools_shown( $uid ),
		);
	}

	/** Is the Tools tab drawn for this person of the admin tier? By role: an owner may hold every capability there is. */
	public static function tools_shown( int $uid ): bool {
		if ( 'administrators' !== (string) get_option( self::TOOLS_OPT, 'admin_tier' ) ) {
			return true;
		}
		$u     = $uid > 0 ? get_userdata( $uid ) : null;
		$roles = $u ? (array) $u->roles : array();
		return in_array( 'administrator', $roles, true ) && ! in_array( 'zdz_owner', $roles, true );
	}

	/** Signed in, not the shared device, not Privacy View, the admin tier. Returns the user id or ends the request. */
	private static function gate(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		if ( empty( self::viewer( $uid )['book'] ) ) {
			wp_send_json_error( array( 'message' => __( 'This list is for the owner and administrators.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	/* ================================================================== the estimates */

	public static function ajax_estimates(): void {
		wp_send_json_success( self::estimates( self::gate() ) );
	}

	/**
	 * The overview's reply:
	 *   rows       this app's open estimates and newest estimates, then the billing system's own (own_row() and billing_row()
	 *              say what a row holds). An estimate this app has more than one row of is counted once, by its newest: the
	 *              others say which row that is (`older`) and stand only in the list of the newest
	 *   left       what the count of open ones leaves out, though this app's own rows call it open: { done: accepted or
	 *              invoiced, gone: deleted or archived in the billing system }; not there when it leaves out nothing
	 *   followups  what this person may do about a follow-up (ZEST_Followup_Ajax::for_list())
	 *   more       this app has more open estimates than MAX_ROWS: the counts are of the newest
	 *   prices     whether the amounts are there
	 *   billing    { n, cut, days, as_of, as_of_text } about the rows from the billing system, { n: 0, why } when its copy
	 *              could not be read, or null when no billing system is connected
	 */
	public static function estimates( int $uid ): array {
		$money = ZEST_Billing_View::sees_prices( $uid );
		$own   = self::own_rows();
		$at    = ZEST_Last_Word::look( $own['rows'] );
		$fu   = class_exists( 'ZEST_Followup_Ajax' ) ? ZEST_Followup_Ajax::for_list( array_keys( $own['rows'] ), $uid ) : array( 'map' => array(), 'any' => array(), 'meta' => null );
		$rows = array();
		$open = 0;
		$ours = array();   // what this app's own rows call open
		foreach ( $own['rows'] as $id => $row ) {
			$o                     = self::own_row( $row, $at[ $id ], $money );
			$latest                = $fu['map'][ $id ] ?? null;
			$o['followup']         = $latest;
			$o['followup_history'] = ! empty( $fu['any'][ $id ] );
			$o['can_follow']       = class_exists( 'ZEST_Followup_Ajax' ) && '' === ZEST_Followup_Ajax::not_open( $row );
			$o['declined']         = $o['declined'] || ! empty( $latest['declined'] );
			$o['recent']           = isset( $own['recent'][ $id ] );
			$open                 += $o['open'] ? 1 : 0;
			$rows[]                = $o;
			if ( ! $o['declined'] && empty( $row['accepted_at'] ) && ! in_array( (string) $row['status'], array( 'accepted', 'converted', 'void', 'imported' ), true ) ) {
				$ours[] = $row;
			}
		}
		foreach ( $rows && class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? ZEST_Own_Invoice::paid_of( array_column( $rows, 'id' ) ) : array() as $id ) {   // for one person the last word on it is the money
			$k = array_search( $id, array_column( $rows, 'id' ), true );
			if ( false !== $k && 'void' !== $rows[ $k ]['status'] ) {
				$rows[ $k ]['word'] = __( 'Paid', 'zorderz' );
			}
		}
		$billing = self::add_billing_rows( $rows, ZEST_Book::MAX_ROWS - $open, $money );
		/**
		 * The overview's rows, before they are sent (another part of this app adds what it knows of each estimate, such as
		 * where it stands in the business's follow-up rhythm: `follow`).
		 *
		 * @param array[] $rows The rows.
		 * @param int     $uid  Who is looking.
		 */
		$rows  = self::rest_sent_there( (array) apply_filters( 'zest_book_rows', $rows, $uid ), $at );
		$left  = ZEST_Last_Word::left_out( $ours, $at );
		$reply = array( 'rows' => array_values( $rows ), 'more' => $own['more'], 'prices' => $money, 'billing' => $billing ) + ( $left ? array( 'left' => $left ) : array() );
		if ( is_array( $fu['meta'] ) ) {
			$reply['followups'] = $fu['meta'];
		}
		return $reply;
	}

	/** The lines of the follow-up rhythm, with those the billing system itself sent (ZEST_Last_Word::rest_sent_there()). */
	private static function rest_sent_there( array $rows, array $at ): array {
		$lines = array();
		foreach ( $rows as $r ) {
			if ( is_array( $r ) && is_int( $r['id'] ?? null ) && ! empty( $r['open'] ) && is_array( $r['follow'] ?? null ) ) {
				$lines[ $r['id'] ] = $r['follow'];
			}
		}
		$now = $lines ? ZEST_Last_Word::rest_sent_there( $lines, $at ) : array();
		foreach ( $rows as $i => $r ) {
			if ( is_array( $r ) && is_int( $r['id'] ?? null ) && isset( $now[ $r['id'] ] ) ) {
				$rows[ $i ]['follow'] = $now[ $r['id'] ];
			}
		}
		return $rows;
	}

	/**
	 * This app's rows for the overview, newest first: every one that is not decided (as this app knows it), at most
	 * MAX_ROWS, and the RECENT newest of any status; no test estimate, for its counts and totals are of real ones.
	 * { rows: id => row, recent: id => true, more }.
	 */
	private static function own_rows(): array {
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$cols = 'id, customer_name, customer_org, customer_city, salesperson, item_count, billing_doc_id, billing_doc_num, items_json, notes, status, doc_type, created_by, created_at, updated_at, sent_at, accepted_at, discount_type, discount_value, tax_amount, shipping_amount';
		$real = ZEST_Access::real_sql();
		$open = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$t} WHERE doc_type = 'estimate' AND accepted_at IS NULL AND status NOT IN ('accepted','converted','void','imported'){$real} ORDER BY created_at DESC, id DESC LIMIT %d", ZEST_Book::MAX_ROWS + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name; $cols is the fixed list above; $real one of two fixed texts
		$last = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$t} WHERE doc_type = 'estimate'{$real} ORDER BY created_at DESC, id DESC LIMIT %d", self::RECENT ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
		$open = is_array( $open ) ? $open : array();
		$last = is_array( $last ) ? $last : array();
		$more = count( $open ) > ZEST_Book::MAX_ROWS;
		$out  = array( 'rows' => array(), 'recent' => array(), 'more' => $more );
		foreach ( array_merge( array_slice( $open, 0, ZEST_Book::MAX_ROWS ), $last ) as $r ) {
			$out['rows'][ (int) $r['id'] ] = $r;
		}
		foreach ( $last as $r ) {
			$out['recent'][ (int) $r['id'] ] = true;
		}
		uasort( $out['rows'], static function ( $a, $b ) {
			$c = strcmp( (string) $b['created_at'], (string) $a['created_at'] );
			return 0 !== $c ? $c : (int) $b['id'] <=> (int) $a['id'];
		} );
		return $out;
	}

	/**
	 * One of this app's estimates as the overview shows it, by the last word on it ($at: ZEST_Last_Word::look()): one accepted,
	 * invoiced, archived or deleted in the billing system is not open, whatever this app has noticed so far, and its price is the
	 * one that was said last. apart: the billing system never took it. older: the newer row of the same estimate.
	 */
	public static function own_row( array $row, array $at, bool $money ): array {
		$status   = (string) $row['status'];
		$st       = array( 'sent' => 2, 'accepted' => 5, 'converted' => 6 )[ $status ] ?? 1;
		$st       = ! empty( $row['accepted_at'] ) || ! empty( $row['sent_at'] ) ? max( ! empty( $row['accepted_at'] ) ? 5 : 2, $st ) : $st;
		$st       = max( $st, (int) $at['st'] );
		$declined = 'declined' === $status;
		$known    = '' === $at['why'] && 0 === $at['older'] && ! in_array( $status, array( 'void', 'imported' ), true );
		$lines    = ZEST_Book::lines_from_items( $row['items_json'] ?? '' );
		$f        = self::facts( $row, $lines, $money );
		$total    = 0 === $at['older'] && null !== $at['total'] ? $at['total'] : self::own_total( $row, $lines );
		return array(
			'id'         => (int) $row['id'],
			'customer'   => (string) ( '' !== trim( (string) $row['customer_name'] ) ? $row['customer_name'] : ( $row['customer_org'] ?? '' ) ),
			'number'     => (string) $row['billing_doc_num'],
			'status'     => $status,
			'created'    => (string) $row['created_at'],
			'items'      => (int) $row['item_count'],
			'when'       => self::day( substr( (string) $row['created_at'], 0, 10 ) ),
			'st'         => $st,
			'word'       => self::word( $st, 'gone' === $at['why'] ? ( 2 === $at['vis'] ? 'archived' : 'gone' ) : $status ),
			'open'       => $known && $st < 5,
			'declined'   => $declined,
			'is_stub'    => $total <= 0.004,
			'total'      => $money ? $total : null,
		) + ( $at['apart'] ? array( 'apart' => true ) : array() ) + ( $at['older'] ? array( 'older' => $at['older'] ) : array() ) + $f;
	}

	/** Who, where and the main thing sold, for one of this app's estimates. */
	public static function facts( array $row, array $lines, bool $money ): array {
		$f    = ZEST_Book::facts( $lines, (string) ( $row['notes'] ?? '' ), $money );
		$code = $f['sp'];
		$by   = $f['entered'];
		// no line names a salesperson: the estimate's own column does (whoever it was made for or routed to)
		if ( ( '' === $code || $by ) && class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$col = ZEST_Book::people( ZDZ_Doc_Conventions::parse_initials( trim( (string) ( $row['salesperson'] ?? '' ), " \t()" ) ) );
			if ( $col ) {
				$code = implode( '/', array_slice( $col, 0, 3 ) );
				$by   = false;
			}
		}
		return array(
			'sp_code'    => $code,
			'sp_entered' => $by,
			'area'       => '' !== $f['area'] ? $f['area'] : trim( (string) ( $row['customer_city'] ?? '' ) ),
			'main_item'  => $f['item'],
			'more_items' => $f['more'],
		);
	}

	/** What an estimate of this app's comes to: its lines, less its discount, with its tax and shipping. */
	private static function own_total( array $row, array $lines ): float {
		$sum = ZEST_Book::sum( $lines );
		if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
			return $sum;
		}
		$t = ZEST_Doc_Renderer::compute_totals( array( array( 'line_total' => $sum ) ), (string) ( $row['discount_type'] ?? 'none' ), (float) ( $row['discount_value'] ?? 0 ), (float) ( $row['tax_amount'] ?? 0 ), (float) ( $row['shipping_amount'] ?? 0 ) );
		return round( (float) $t['total'], 2 );
	}

	/** The status word on a row. */
	private static function word( int $st, string $status ): string {
		$other = array(
			'gone'     => __( 'Deleted in billing', 'zorderz' ),
			'archived' => __( 'Archived', 'zorderz' ),
			'declined' => class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? __( 'Said no', 'zorderz' ) : __( 'Declined', 'zorderz' ),
			'void'     => class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? __( 'Off the lists', 'zorderz' ) : __( 'Void', 'zorderz' ),
			'imported' => __( 'Imported', 'zorderz' ),
		);
		if ( isset( $other[ $status ] ) ) {
			return $other[ $status ];
		}
		$words = array( 1 => __( 'Not sent', 'zorderz' ), 2 => __( 'Sent', 'zorderz' ), 3 => __( 'Viewed', 'zorderz' ), 4 => __( 'Replied', 'zorderz' ), 5 => __( 'Accepted', 'zorderz' ), 6 => __( 'Invoiced', 'zorderz' ) );
		return $words[ $st ] ?? '';
	}

	/** A calendar day as the business writes it ("Nov 18, 2026" / "18 Nov 2026"), or ''. */
	private static function day( string $ymd ): string {
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ? self::text_date( 'M j, Y', (int) strtotime( $ymd . ' 12:00:00 UTC' ), false ) : '';
	}

	/** When a copy was last written, as the business reads a time, or ''. */
	public static function moment( string $iso ): string {
		$t = '' !== $iso ? strtotime( $iso ) : false;
		return $t ? self::text_date( 'M j, g:i a', (int) $t, true ) : '';
	}

	private static function text_date( string $format, int $time, bool $local ): string {
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( $format ) : $format;
		if ( ! function_exists( 'wp_date' ) ) {
			return gmdate( $f, $time );
		}
		return (string) ( $local ? wp_date( $f, $time ) : wp_date( $f, $time, new DateTimeZone( 'UTC' ) ) );
	}

	/** One of the billing system's own estimates (ZEST_Book::fb_estimates()) as the overview shows it. */
	private static function billing_row( array $r, bool $money ): array {
		return array(
			'id'         => (string) $r['id'],
			'fb_only'    => true,
			'billing_id' => (string) $r['fb_estimate_id'],
			'customer'   => (string) $r['customer_name'],
			'number'     => (string) $r['fb_estimate_num'],
			'status'     => '',
			'created'    => (string) $r['created_at'],
			'items'      => 0,
			'when'       => self::day( (string) $r['est_date'] ),
			'st'         => (int) $r['fb_status'],
			'word'       => self::word( (int) $r['fb_status'], '' ),
			'declined'   => false,
			'is_stub'    => (bool) $r['is_stub'],
			'total'      => $money ? (float) $r['total'] : null,
			'sp_code'    => (string) $r['sp_code'],
			'sp_entered' => false,
			'sp_copy'    => (bool) $r['sp_copy'],
			'area'       => (string) $r['area'],
			// the group with the most money on it says what costs most: not for someone who may not see prices
			'main_item'  => $money ? (string) $r['main_item'] : '',
			'more_items' => $money ? (int) $r['more_items'] : 0,
			'open'       => false,
			'recent'     => false,
			'can_follow' => false,
		);
	}

	/**
	 * The billing system's own estimates, added to $rows (newest first throughout): the open ones that fit in $room (this
	 * app's own are never pushed out by them), and the newest of any status that belong among the RECENT newest of both.
	 * Returns the reply's `billing`.
	 */
	private static function add_billing_rows( array &$rows, int $room, bool $money ): ?array {
		$open = ZEST_Book::fb_estimates( true, max( 1, $room ) );
		if ( empty( $open['ok'] ) ) {
			return ZEST_Billing_Doc::available() ? array( 'n' => 0, 'why' => (string) $open['why'] ) : null;
		}
		$last = ZEST_Book::fb_estimates( false, self::RECENT );
		if ( empty( $last['ok'] ) ) {
			return array( 'n' => 0, 'why' => (string) $last['why'] );
		}
		$add = array();
		foreach ( $room > 0 ? $open['rows'] : array() as $r ) {
			$add[ $r['id'] ]         = self::billing_row( $r, $money );
			$add[ $r['id'] ]['open'] = true;
		}
		// The newest of both together. A tie on the day goes to this app's own: its rows carry a time, the copy only a day.
		$days = array();
		foreach ( $rows as $o ) {
			if ( $o['recent'] ) {
				$days[] = substr( (string) $o['created'], 0, 10 );
			}
		}
		foreach ( $last['rows'] as $r ) {
			$newer = 0;
			foreach ( $days as $d ) {
				$newer += $d >= (string) $r['est_date'] ? 1 : 0;
			}
			$days[] = (string) $r['est_date'];
			if ( $newer >= self::RECENT ) {
				break;   // newest first: the rest are older still
			}
			if ( ! isset( $add[ $r['id'] ] ) ) {
				$add[ $r['id'] ] = self::billing_row( $r, $money );
			}
			$add[ $r['id'] ]['recent'] = true;
		}
		if ( ! $add && ! ZEST_Billing_Doc::available() ) {
			return null;   // no billing system, and nothing kept from one: the list does not speak of it
		}
		$rows = array_merge( $rows, array_values( $add ) );
		usort( $rows, static function ( $a, $b ) {
			$c = strcmp( (string) $b['created'], (string) $a['created'] );
			return 0 !== $c ? $c : strcmp( (string) $b['number'], (string) $a['number'] );
		} );
		return array(
			'n'          => count( $add ),
			'cut'        => ! empty( $open['more'] ) || ( $room <= 0 && (bool) $open['rows'] ),
			'days'       => ZEST_Book::FB_EST_DAYS,
			'as_of'      => (string) $open['as_of'],
			'as_of_text' => self::moment( (string) $open['as_of'] ),
		);
	}

	/* ================================================================== the invoices */

	public static function ajax_invoices(): void {
		$uid = self::gate();
		if ( empty( self::viewer( $uid )['invoices'] ) ) {
			wp_send_json_error( array( 'message' => __( 'The invoice list shows amounts, which this account does not see.', 'zorderz' ) ), 403 );
		}
		wp_send_json_success( self::invoices( $uid ) );
	}

	/**
	 * The invoice list's reply: { ready, why, rows, more, more_owed, lines, copy, own, connected, as_of, as_of_text, today,
	 * desk: { state, n, unchecked } }. ready false: there is nothing to show and `why` says why (no_copy | read_failed); a
	 * business with no billing system and no invoice yet is ready with no rows. The Document desk's invoices are in the list as
	 * $uid may see them there; desk.state says when they are not (ZEST_Desk::invoices_for()).
	 */
	public static function invoices( int $uid = 0 ): array {
		$r    = ZEST_Book::invoices();
		$desk = array( 'state' => 'none' );
		if ( class_exists( 'ZEST_Desk' ) && is_callable( array( 'ZEST_Desk', 'invoices_for' ) ) ) {
			try {
				$desk = ZEST_Desk::invoices_for( $uid );
			} catch ( \Throwable $e ) {
				$desk = array( 'state' => 'unread' );
			}
		}
		$r         = ZEST_Book::with_desk( $r, $desk );
		$connected = ZEST_Billing_Doc::available();
		$ready     = ! empty( $r['ok'] ) || ( 'no_copy' === $r['why'] && ! $connected );
		$rows      = array();
		foreach ( $ready ? $r['rows'] : array() as $row ) {
			$row['issued_text']  = self::day( (string) $row['issued'] );
			$row['due_text']     = self::day( (string) $row['due'] );
			$row['paid_on_text'] = self::day( (string) $row['paid_on'] );
			$rows[]              = $row;
		}
		return array(
			'ready'      => $ready,
			'why'        => (string) $r['why'],
			'rows'       => $rows,
			'more'       => ! empty( $r['more'] ),
			'more_owed'  => ! empty( $r['more_owed'] ),   // an invoice that still owes was among those left out: totals are "at least"
			'lines'      => ! empty( $r['lines'] ),
			'copy'       => ! empty( $r['copy'] ) && ( $connected || count( $rows ) > (int) $r['own'] + (int) $r['desk'] ),   // an empty copy of a billing system nobody connected is none
			'own'        => (int) $r['own'],
			'connected'  => $connected,
			'as_of'      => (string) $r['as_of'],
			'as_of_text' => self::moment( (string) $r['as_of'] ),
			'today'      => ZEST_Book::today(),
			'desk'       => array( 'state' => (string) $desk['state'], 'n' => (int) $r['desk'], 'unchecked' => (int) ( $desk['unchecked'] ?? 0 ) ),
		);
	}

	/* ================================================================== the saved copy of one document */

	/** The billing system failed to answer a moment ago. */
	private static function quiet(): bool {
		return (bool) get_transient( self::QUIET_KEY );
	}

	private static function mark_quiet( bool $quiet ): void {
		if ( $quiet ) {
			set_transient( self::QUIET_KEY, 1, self::QUIET_S );
		} elseif ( get_transient( self::QUIET_KEY ) ) {
			delete_transient( self::QUIET_KEY );
		}
	}

	/**
	 * One document for the document view. Exactly one of:
	 *   { doc: array|null }   what the billing system answered (null: no such document)
	 *   { saved: array }      the copy this site keeps, as the view's payload
	 *   { refused: true }     there is a copy, and it is not this person's
	 *   { why: off|signin|down }  the billing system was not read, and this site has no copy
	 *
	 * @param bool $live "Try again": ask the billing system whatever happened a moment ago
	 */
	public static function open_doc( string $kind, string $id, string $number, int $uid, bool $live = false ): array {
		if ( ! ZEST_Billing_Doc::available() ) {
			return self::saved( $kind, $id, $number, $uid, 'off' ) ?? array( 'why' => 'off' );
		}
		if ( ! $live && self::quiet() ) {
			$copy = self::saved( $kind, $id, $number, $uid, 'down' );
			if ( isset( $copy['saved'] ) ) {
				return $copy;
			}
		}
		$has   = ! $live && is_array( ZEST_Book::saved_doc( $kind, $id, $number ) );
		$asked = time();
		$got = ZEST_Billing_Doc::fetch( $kind, $id, $number, $has ? self::WAIT_COPY : self::WAIT );
		if ( in_array( $got['why'], array( 'down', 'signin' ), true ) ) {
			self::mark_quiet( true );
			return self::saved( $kind, $id, $number, $uid, $got['why'] ) ?? array( 'why' => $got['why'] );
		}
		self::mark_quiet( false );   // an answer, whatever it said: the billing system is there
		if ( is_array( $got['doc'] ) && ! is_array( $got['doc']['lines'] ?? null ) ) {   // it did not come whole: never shown as a document without lines
			return self::saved( $kind, $id, $number, $uid, 'down' ) ?? array( 'why' => 'down' );
		}
		if ( 'estimate' === $kind ) {
			ZEST_Last_Word::seen( $got['doc'], $asked );   // the lists show the price that is on the screen now
		}
		return array( 'doc' => $got['doc'] );
	}

	/**
	 * The copy as the view's payload: the fields the live one has, no right to change anything, no history (the copy may be
	 * older than its last lines), and `saved` { at, at_text, lines, app, gap, why }. Null: this site has no copy.
	 */
	private static function saved( string $kind, string $id, string $number, int $uid, string $why ): ?array {
		$doc = ZEST_Book::saved_doc( $kind, $id, $number );
		if ( ! is_array( $doc ) ) {
			return null;
		}
		if ( ! ZEST_Billing_View::owns( $doc, $kind, $uid ) ) {
			return array( 'refused' => true );
		}
		$words = array(
			'off'    => __( 'The billing system is not connected.', 'zorderz' ),
			'signin' => __( 'The app could not sign in to the billing system just now.', 'zorderz' ),
			'down'   => __( 'The billing system is not answering right now.', 'zorderz' ),
		);
		$say           = $words[ $why ] ?? $words['down'];
		$out           = ZEST_Billing_View::payload( $doc, $kind, $uid );
		$cust          = is_array( $out['customer'] ?? null ) ? $out['customer'] : array();
		if ( ! class_exists( 'ZEST_Away' ) || ! ZEST_Away::active( $uid, (string) ( $cust['name'] ?? '' ), (string) ( $cust['org'] ?? '' ) ) ) {
			$out['row_id'] = 0;   // its own sheet could not do more just now than this copy
		}
		$out['desk']   = class_exists( 'ZEST_Desk_Door' ) ? ZEST_Desk_Door::for_copy( $kind, (string) $out['id'], $uid ) : null;
		$out['base']   = '';
		$out['rights'] = array(
			'options'    => false,
			'text'       => false,
			'qty'        => false,
			'price'      => false,
			'add_remove' => false,
			'note'       => $say . ' ' . __( 'This is the copy saved on this site, to read. Changes wait until the billing system is back.', 'zorderz' ),
		);
		$out['history'] = array();
		$out['outside'] = null;   // what was changed in the billing system, and telling the CRM of it, need the billing system
		$out['untold']  = 0;
		$at             = (string) ( $doc['_saved']['at'] ?? '' );
		$gap            = 0.0;
		if ( is_array( $out['totals'] ) ) {
			// The lines (one copy) and the total (another) are written at different times. What the lines do not add up to is
			// shown as one row with a plain name, never called tax: the copy cannot tell tax from a discount or a later change.
			$gap = ( $out['lines'] && $out['totals']['total'] > 0 ) ? round( $out['totals']['total'] - $out['totals']['subtotal'], 2 ) : 0.0;
			$gap = abs( $gap ) < 0.005 ? 0.0 : $gap;
			$out['totals']['tax'] = 0.0;
			$out['totals']['gap'] = $gap;
			if ( ! $out['lines'] ) {
				$out['totals']['subtotal'] = $out['totals']['total'];
			}
		}
		$out['saved'] = array(
			'at'      => $at,
			'at_text' => self::moment( $at ),
			'lines'   => ! empty( $doc['_saved']['lines'] ),
			'app'     => ! empty( $doc['_saved']['app'] ),
			'gap'     => 0.0 !== $gap,
			'why'     => $say,
		);
		return array( 'saved' => $out );
	}
}
