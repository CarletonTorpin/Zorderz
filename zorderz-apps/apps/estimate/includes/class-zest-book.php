<?php
/**
 * ZEST_Book - what a list says about an estimate or an invoice, read from the copies this site keeps.
 *
 *   facts()          one document's lines: who sold it (the codes on the line that names the salesperson), where (the
 *                    place on that line), the main thing sold (the line with the most money on it; the first real line
 *                    when nothing is priced), how many other things, and the total
 *   invoices()       the invoice list: the billing system's invoices from the chat app's stored ledger, and the
 *                    invoices this app made itself. The billing system is not asked, so the list works without it.
 *   fb_estimates()   the billing system's estimates this app has no row for: made there, or a row deleted here since
 *   says()           what that ledger says became of the estimates this app does have, and whole(): whether one that is not in
 *                    it is not in the billing system either (ZEST_Last_Word asks both)
 *   copy_states()    the short form of says() (viewed, accepted, invoiced,
 *                    archived, deleted there), so a count of open estimates is right before this app has noticed
 *   saved_doc()      one estimate or invoice from those copies, in the shape the billing system answers in, for the
 *                    moment it does not answer: the document view then shows the copy, to read, and says so
 *
 * The copies: {prefix}zana_ledger_invoices and _estimates (numbers, customers, dates, amounts, status; the chat app
 * refreshes them) and {prefix}zch_feed (each invoice's lines and the estimate it came from; the charts app keeps it).
 * Reading another app's table is kept to this one class. It only ever reads, and a missing table or column reads as
 * "no copy on this site yet", which the screen says; a query that fails is never passed off as an empty list.
 *
 * Every figure is one the billing system reported or one this app wrote. A state ("Deposit paid") is worked out from
 * those figures by the rule in invoice_state(), never guessed, and the lists say how old the copy is.
 *
 * What a business decides elsewhere: the codes that are never a person (document conventions), how much a deposit may
 * be (the deposit limit), the time zone, the currency.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Book {

	/** Most rows one list carries. The screen says when there were more. */
	const MAX_ROWS = 800;

	/**
	 * An estimate this app did not make is listed as open only when it is dated within this many days: a billing system
	 * keeps every estimate ever written and never calls one expired. This app's own stay open whatever their age.
	 */
	const FB_EST_DAYS = 400;

	/** Invoices issued within this many days are listed whatever their state; older ones only while money is owed. */
	const WINDOW_DAYS = 400;

	const NAME_MAX = 70;
	const AREA_MAX = 40;

	/** The billing system's status words, as numbers a list can compare (0: a word this app does not know). */
	const WORDS = array( 'draft' => 1, 'sent' => 2, 'viewed' => 3, 'replied' => 4, 'accepted' => 5, 'invoiced' => 6 );

	/** @var array|null the deposit limit for this request (ZEST_Deposit_Limit's shape); tests set it directly */
	public static $limit = null;

	/* ================================================================== lines, one shape */

	/** This app's saved items as plain lines { name, description, qty, rate }. */
	public static function lines_from_items( $items ): array {
		if ( is_string( $items ) ) {
			$items = json_decode( $items, true );
		}
		$out = array();
		foreach ( (array) $items as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			// this app's own shape names the thing in `description`; the billing system's names it in `name`
			$own   = array_key_exists( 'sub_description', $it ) || ! isset( $it['name'] );
			$out[] = array(
				'name'        => self::text( $own ? ( $it['description'] ?? '' ) : $it['name'] ),
				'description' => self::text( $own ? ( $it['sub_description'] ?? '' ) : ( $it['description'] ?? '' ) ),
				'qty'         => self::num( $it['qty'] ?? ( $it['quantity'] ?? 1 ) ),
				'rate'        => self::num( $it['unit_price'] ?? ( $it['unit_cost'] ?? ( $it['rate'] ?? 0 ) ) ),
			);
		}
		return $out;
	}

	/** The charts app's copy of an invoice's lines (n, d, r, q) as plain lines. */
	public static function lines_from_feed( $rows ): array {
		$out = array();
		foreach ( (array) $rows as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$out[] = array(
				'name'        => self::text( $l['n'] ?? '' ),
				'description' => self::text( $l['d'] ?? '' ),
				'qty'         => self::num( $l['q'] ?? 1 ),
				'rate'        => self::num( $l['r'] ?? 0 ),
			);
		}
		return $out;
	}

	/** Plain lines as the billing system writes them (name, description, qty, unit_cost.amount). */
	public static function fb_lines( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$out[] = array(
				'name'        => (string) $l['name'],
				'description' => (string) $l['description'],
				'qty'         => self::plain( $l['qty'] ),
				'unit_cost'   => self::amount( $l['rate'] ),
			);
		}
		return $out;
	}

	/* ================================================================== one row's facts */

	/**
	 * @param array  $lines    plain lines (lines_from_items / lines_from_feed)
	 * @param string $notes    the document's notes, for its provenance line ("Prepared by: AB")
	 * @param bool   $by_price false for someone who may not see prices: the main thing is then the first real line, so
	 *                         the choice itself says nothing about what costs most
	 * @return array{sp:string,entered:bool,area:string,item:string,more:int,total:float}
	 *         entered: the code is whoever typed the document in, because no line names a salesperson. The screen says so.
	 */
	public static function facts( array $lines, string $notes = '', bool $by_price = true ): array {
		$who     = self::who_line( $lines );
		$codes   = $who ? $who['codes'] : array();
		$entered = false;
		if ( ! $codes && '' !== $notes && class_exists( 'ZEST_Salesperson' ) ) {
			$codes   = self::people( ZEST_Salesperson::provenance_codes( $notes ) );
			$entered = (bool) $codes;
		}
		$codes = array_slice( $codes, 0, 3 );

		// Where: the words before the codes on that line; without one, a location line's own words.
		$area  = '';
		$where = -1;
		if ( $who ) {
			$where = $who['index'];
			$area  = $who['before'];
		} else {
			foreach ( $lines as $i => $l ) {
				if ( self::is_location( (string) $l['name'] ) ) {
					$where = $i;
					$area  = self::location_words( $l );
					break;
				}
			}
		}

		// What: the line with the most money on it. Nothing priced, or a reader who may not see prices: the first real line.
		$total = 0.0;
		$best  = -1;
		$most  = 0.0;
		$first = -1;
		$real  = 0;
		foreach ( $lines as $i => $l ) {
			$amt    = round( (float) $l['qty'] * (float) $l['rate'], 2 );
			$total += $amt;
			if ( $i === $where || self::is_admin_line( (string) $l['name'], (string) $l['description'], (float) $l['rate'] ) ) {
				continue;
			}
			++$real;
			if ( $first < 0 ) {
				$first = $i;
			}
			if ( $by_price && $amt > $most + 0.004 ) {
				$most = $amt;
				$best = $i;
			}
		}
		$pick = $best >= 0 ? $best : $first;
		$item = '';
		if ( $pick >= 0 ) {
			// a line with no name says what it is in its description
			$words = '' !== trim( (string) $lines[ $pick ]['name'] ) ? (string) $lines[ $pick ]['name'] : (string) $lines[ $pick ]['description'];
			$item  = self::clip( self::sealed( trim( (string) preg_replace( '/\s+/u', ' ', $words ) ) ), self::NAME_MAX );
		}
		return array(
			'sp'      => implode( '/', $codes ),
			'entered' => $entered,
			'area'    => self::area( $area ),
			'item'    => $item,
			'more'    => max( 0, $real - ( $pick >= 0 ? 1 : 0 ) ),
			'total'   => round( $total, 2 ),
		);
	}

	/** Codes that can be a person's: the length this business writes, and never one of its not-a-person words. */
	public static function people( array $codes ): array {
		list( $min, $max ) = self::code_length();
		$reserved          = class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::reserved_tokens() : array();
		$out               = array();
		foreach ( $codes as $c ) {
			$c = strtoupper( trim( (string) $c ) );
			if ( preg_match( '/^[A-Z]{' . $min . ',' . $max . '}$/', $c ) && ! in_array( $c, $reserved, true ) && ! in_array( $c, $out, true ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	private static function code_length(): array {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return array( 2, 4 );
		}
		$min = max( 1, min( 8, (int) ZDZ_Doc_Conventions::get( 'initials.token_len.min', 2 ) ) );
		return array( $min, max( $min, min( 8, (int) ZDZ_Doc_Conventions::get( 'initials.token_len.max', 4 ) ) ) );
	}

	/**
	 * The line that names the salesperson, asked in this order:
	 *   1. a location line ("Location", the place and the codes in its description: "Springfield (AB)");
	 *   2. only when no location line names a person: a line at no charge whose name starts that way
	 *      ("Springfield (AB) Scheduled"), as people write one in the billing system itself.
	 * A bracket that holds anything but codes ("(gate on the left)"), or only words that are never a person, never makes
	 * a line the salesperson's line. Who may open a document is ZEST_Salesperson's rule and is not decided here.
	 *
	 * @return array{index:int,before:string,codes:string[]}|null
	 */
	private static function who_line( array $lines ): ?array {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return null;
		}
		$o = preg_quote( (string) ZDZ_Doc_Conventions::get( 'initials.open', '(' ), '/' );
		$c = preg_quote( (string) ZDZ_Doc_Conventions::get( 'initials.close', ')' ), '/' );
		if ( '' === $o || '' === $c ) {
			return null;
		}
		foreach ( array( true, false ) as $location ) {
			foreach ( $lines as $i => $l ) {
				if ( $location !== self::is_location( (string) $l['name'] ) ) {
					continue;
				}
				if ( ! $location && ( abs( (float) $l['rate'] ) > 0.004 || ! preg_match( '/^\s*[^' . $o . $c . '\-\x{2013}\x{2014}]{1,60}?\s*[\-\x{2013}\x{2014}]\s*' . $o . '/u', (string) $l['name'] ) ) ) {
					continue;
				}
				$text = $location ? self::location_words( $l ) : (string) $l['name'];
				if ( ! preg_match_all( '/' . $o . '([^' . $c . ']*)' . $c . '/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				foreach ( $m[1] as $k => $group ) {
					$codes = self::group_codes( (string) $group[0] );
					if ( $codes ) {
						return array( 'index' => $i, 'before' => substr( $text, 0, (int) $m[0][ $k ][1] ), 'codes' => $codes );
					}
					if ( ! $location ) {
						break;   // only the bracket the name starts with
					}
				}
			}
		}
		return null;
	}

	/** The codes in a bracket that holds nothing else, typed the way this business types them; [] otherwise. */
	private static function group_codes( string $inner ): array {
		$upper = 'upper' === ZDZ_Doc_Conventions::get( 'initials.case', 'upper' );
		foreach ( (array) preg_split( '/(?:[\s\/&,+]|\band\b)+/i', trim( $inner ), -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			if ( ! preg_match( '/^[A-Za-z]+$/', (string) $part ) || ( $upper && strtoupper( (string) $part ) !== $part ) ) {
				return array();
			}
		}
		return self::people( ZDZ_Doc_Conventions::parse_initials( $inner ) );
	}

	private static function is_location( string $name ): bool {
		return (bool) preg_match( '/^\s*(?:property\s+)?location\b/i', $name );
	}

	/** A location line's words: its description, or what follows the word on a line that has none. */
	private static function location_words( array $l ): string {
		$d = (string) $l['description'];
		return '' !== trim( $d ) ? $d : (string) preg_replace( '/^\s*(?:property\s+)?location\s*[-:|]?\s*/i', '', (string) $l['name'] );
	}

	/**
	 * A line that says something about the document, not something sold: the place, tax wording, a revision note, or one
	 * of the business's own lines at no charge (document conventions). A deposit line stays a real line: on a deposit
	 * invoice it is the thing billed.
	 */
	public static function is_admin_line( string $name, string $description = '', float $rate = 0.0 ): bool {
		$n = strtolower( trim( $name ) );
		if ( '' === $n ) {
			return '' === trim( $description );
		}
		if ( self::is_location( $n ) || preg_match( '/^\[?revision\]?\b/', $n ) ) {
			return true;
		}
		if ( preg_match( '/^(?:sales\s+|use\s+)?(?:tax(?:es)?|vat|gst|hst)\b.*\binclud|^(?:sales\s+|use\s+)?(?:tax|vat|gst|hst)$/', $n ) ) {
			return true;
		}
		return abs( $rate ) < 0.005 && class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_metadata_line( $n );
	}

	/** "Springfield - " as "Springfield". Anything that is not a short place name is left out. */
	private static function area( string $s ): string {
		$s = self::sealed( self::text( $s ) );
		$s = (string) preg_replace( '/\([^)]*\)/u', ' ', $s );                          // any bracket
		$s = (string) preg_replace( '/[\s\-\x{2013}\x{2014}:,]+$/u', '', trim( $s ) );   // the dash before the codes
		$s = (string) preg_replace( '/^[\s\-\x{2013}\x{2014}:,]+/u', '', $s );
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		return ( '' === $s || false !== strpos( $s, '[' ) ) ? '' : self::clip( $s, self::AREA_MAX );   // a sealed code's marker is not a place
	}

	/* ================================================================== the invoice list */

	/** Is the copy there? Table names are fixed words plus the site's prefix. */
	private static function has_table( string $table ): bool {
		global $wpdb;
		return is_object( $wpdb ) && (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	private static function has_col( string $table, string $col ): bool {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $col ) ) === $col; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix plus one of this class's fixed names
	}

	/** Did the query just run fail? (The database class empties last_error before each query and fills it when one fails.) */
	private static function failed(): bool {
		global $wpdb;
		return is_object( $wpdb ) && isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
	}

	/** Today in the business's time zone, as Y-m-d: what "overdue" is measured against. */
	public static function today(): string {
		$d = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : gmdate( 'Y-m-d' );
	}

	/**
	 * How an invoice stands, from the billing system's own figures:
	 *   draft    never sent (status 0)
	 *   paid     nothing left to pay on an invoice with an amount
	 *   deposit  something paid, something owed, and what was paid is no more than a deposit may be here (deposit_cap(),
	 *            one cent of rounding allowed); a business with no deposit limit never sees this one
	 *   part     something paid, something owed
	 *   unpaid   sent, nothing paid
	 */
	public static function invoice_state( float $amount, float $paid, float $owed, int $status ): string {
		if ( 0 === $status ) {
			return 'draft';
		}
		if ( $amount > 0.004 && $owed <= 0.004 ) {
			return 'paid';
		}
		if ( $paid > 0.004 && $owed > 0.004 ) {
			$cap = self::deposit_cap( $amount );
			return null !== $cap && $paid <= $cap + 0.011 ? 'deposit' : 'part';
		}
		return 'unpaid';
	}

	/** The most a deposit may be on this amount (ZEST_Deposit_Limit, for a job whose state is not known), or null: no limit. */
	public static function deposit_cap( float $amount ): ?float {
		if ( null === self::$limit ) {
			self::$limit = class_exists( 'ZEST_Deposit_Limit' ) ? ZEST_Deposit_Limit::for_region( '' ) : array();
		}
		$cap = null;
		if ( isset( self::$limit['rate_bp'] ) ) {
			$cap = round( $amount * (int) self::$limit['rate_bp'] / 10000, 2 );
		}
		if ( isset( self::$limit['cap_cents'] ) ) {
			$fixed = (int) self::$limit['cap_cents'] / 100;
			$cap   = null === $cap ? $fixed : min( $cap, $fixed );
		}
		return $cap;
	}

	/**
	 * The invoice list: every invoice issued in the last WINDOW_DAYS days, and any older one that still owes money.
	 * Deleted and archived ones never. When there are more than one list carries, the ones left out are the oldest PAID
	 * ones: an invoice that still owes is read first, so what is owed stays the whole of it.
	 *
	 * @param string|null $today Y-m-d (tests)
	 * @param array|null  $only  only these billing invoice ids, whatever their date (another screen of this app picked
	 *                           them); null: the list as above, with this app's own invoices
	 * @return array{ok:bool,why:string,rows:array,more:bool,more_owed:bool,as_of:string,lines:bool,copy:bool,own:int}
	 *         copy: the billing system's invoices were read; own: how many rows are this app's own; why (when not ok):
	 *         no_copy | read_failed | no_db
	 */
	public static function invoices( ?string $today = null, ?array $only = null ): array {
		$today = ( is_string( $today ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ) ? $today : self::today();
		$out   = self::ledger_invoices( $today, $only );
		$out  += array( 'copy' => $out['ok'], 'own' => 0 );
		if ( null !== $only || 'read_failed' === $out['why'] || 'no_db' === $out['why'] ) {
			return $out;   // an unreadable copy is said, never covered by the app's own few
		}
		$own = self::own_invoices( $today );
		if ( null === $own ) {
			$out['ok']  = false;
			$out['why'] = 'read_failed';
			return $out;
		}
		$out['own'] = count( $own );
		if ( $own ) {
			$out['ok']   = true;
			$out['why']  = '';
			$out['rows'] = self::newest_first( array_merge( $out['rows'], $own ) );
		}
		return $out;
	}

	/**
	 * The Document desk's invoices put into the list (invoices()' answer), each once: one that the billing system's copy has
	 * stands there already, one that went there after the copy was read, or never did, is added. A payment recorded at the desk
	 * counts at once, also while the billing system's copy does not have it. $desk: ZEST_Desk::invoices_for()'s answer.
	 * Pure.
	 */
	public static function with_desk( array $out, array $desk, ?string $today = null ): array {
		$out['desk'] = 0;
		if ( 'unread' === ( $desk['state'] ?? '' ) ) {
			$out['more_owed'] = true;   // what they owe is not in the totals: "at least"
		}
		if ( 'read' !== ( $desk['state'] ?? '' ) || 'read_failed' === $out['why'] || 'no_db' === $out['why'] ) {
			return $out;
		}
		$today = is_string( $today ) ? $today : self::today();
		$since = self::days_before( $today, self::WINDOW_DAYS );
		$read  = '' !== $out['as_of'] ? (int) strtotime( (string) $out['as_of'] ) : 0;
		$at    = array();   // where the billing system's rows stand, by id and by number
		$num   = array();
		foreach ( $out['rows'] as $k => $r ) {
			if ( empty( $r['own'] ) ) {
				$at[ (string) $r['id'] ] = $k;
				if ( '' !== (string) $r['number'] ) {
					$num[ (string) $r['number'] ] = $k;
				}
			}
		}
		foreach ( (array) $desk['paid_here'] as $id => $cents ) {
			if ( isset( $at[ (string) $id ] ) ) {
				$out['rows'][ $at[ (string) $id ] ] = self::paid_at_desk( $out['rows'][ $at[ (string) $id ] ], (int) $cents );
			}
		}
		$add = array();
		foreach ( (array) $desk['rows'] as $d ) {
			$there = '' === $d['fb_id'] ? null : ( $at[ $d['fb_id'] ] ?? ( '' !== $d['fb_number'] ? ( $num[ $d['fb_number'] ] ?? null ) : null ) );
			if ( null !== $there ) {
				$out['rows'][ $there ] = self::paid_at_desk( $out['rows'][ $there ], (int) $d['paid'] );
				continue;
			}
			if ( '' !== $d['fb_id'] && $out['copy'] && $read > 0 && $d['fb_at'] > 0 && $d['fb_at'] < $read && 1 === preg_match( '/^[1-9]\d{0,17}\z/', $d['fb_id'] ) ) {
				continue;   // it was there when the copy was read, and the copy does not list it: deleted or filed away there, or older than this list
			}
			$total = (float) ( $d['total'] / 100 );
			$paid  = (float) ( $d['paid'] / 100 );
			$owed  = (float) ( $d['owed'] / 100 );
			if ( $owed <= 0.004 && $d['issued'] < $since ) {
				continue;
			}
			$state = self::invoice_state( $total, $paid, $owed, $d['sent'] ? 1 : 0 );
			$add[] = array(
				'id'       => 'desk' . $d['id'],                               // never an id the billing system's requests take
				'desk'     => true,
				'number'   => self::clip( self::text( $d['number'] ), 40 ),
				'customer' => self::clip( self::text( $d['customer'] ), 120 ),
				'sp'       => (string) $d['sp'],
				'area'     => '',
				'item'     => '',
				'more'     => 0,
				'total'    => $total,
				'paid'     => $paid,
				'owed'     => $owed,
				'state'    => $state,
				'seen'     => false,
				'overdue'  => ( 'draft' !== $state && $owed > 0.004 && '' !== $d['due'] && $d['due'] < $today ),
				'issued'   => (string) $d['issued'],
				'due'      => (string) $d['due'],
				'paid_on'  => '',
				'estimate' => '',
			);
		}
		$out['desk'] = count( $add );
		if ( $add ) {
			$out['ok']   = true;
			$out['why']  = '';
			$out['rows'] = self::newest_first( array_merge( $out['rows'], $add ) );
		}
		if ( ! empty( $desk['more'] ) ) {
			$out['more']      = true;
			$out['more_owed'] = true;
		}
		return $out;
	}

	/** An invoice of the billing system's copy on which the desk knows at least this much was paid (cents). */
	private static function paid_at_desk( array $row, int $cents ): array {
		$extra = round( $cents / 100 - (float) $row['paid'], 2 );
		if ( $extra <= 0.004 ) {
			return $row;
		}
		$row['paid']    = round( (float) $row['paid'] + $extra, 2 );
		$row['owed']    = max( 0.0, round( (float) $row['owed'] - $extra, 2 ) );
		$row['state']   = self::invoice_state( (float) $row['total'], (float) $row['paid'], (float) $row['owed'], 1 );
		$row['overdue'] = $row['overdue'] && $row['owed'] > 0.004;
		return $row;
	}

	private static function newest_first( array $rows ): array {
		$n = 0;
		foreach ( $rows as $k => $r ) {
			$rows[ $k ]['_n'] = $n++;
		}
		usort( $rows, static function ( $a, $b ) {
			$c = strcmp( (string) $b['issued'], (string) $a['issued'] );
			return 0 !== $c ? $c : $a['_n'] <=> $b['_n'];
		} );
		return array_map( static function ( $r ) {
			unset( $r['_n'] );
			return $r;
		}, $rows );
	}

	/** The billing system's invoices, from the chat app's stored ledger. */
	private static function ledger_invoices( string $today, ?array $only ): array {
		global $wpdb;
		$out = array( 'ok' => false, 'why' => '', 'rows' => array(), 'more' => false, 'more_owed' => false, 'as_of' => '', 'lines' => false );
		if ( ! is_object( $wpdb ) ) {
			$out['why'] = 'no_db';
			return $out;
		}
		$t = $wpdb->prefix . 'zana_ledger_invoices';
		if ( ! self::has_table( $t ) ) {
			$out['why'] = 'no_copy';
			return $out;
		}
		$since = self::days_before( $today, self::WINDOW_DAYS );
		$dates = self::has_col( $t, 'due_date' ) && self::has_col( $t, 'paid_date' );
		$cols  = 'invoice_id, invoice_number, customer_name, city, inv_date, amount, paid, outstanding, status, rep_code, rep_inferred, synced_at'
			. ( $dates ? ', due_date, paid_date' : '' );
		if ( null !== $only ) {
			$in = array();
			foreach ( $only as $i ) {
				if ( preg_match( '/^[1-9]\d{0,17}$/', (string) $i ) ) {
					$in[ (string) $i ] = true;
				}
			}
			if ( ! $in ) {
				$out['ok'] = true;
				return $out;
			}
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT {$cols} FROM {$t} WHERE vis_state = 0 AND invoice_id IN ( " . implode( ',', array_keys( $in ) ) . ' ) ORDER BY ( outstanding > 0.004 ) DESC, inv_date DESC, invoice_id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL -- $cols and $t are this class's fixed names; the ids passed the digits-only check above
				self::MAX_ROWS + 1
			), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT {$cols} FROM {$t} WHERE vis_state = 0 AND ( inv_date >= %s OR outstanding > 0.004 ) ORDER BY ( outstanding > 0.004 ) DESC, inv_date DESC, invoice_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $cols and $t are this class's fixed names
				$since, self::MAX_ROWS + 1
			), ARRAY_A );
		}
		// A query that FAILED comes back as an empty list, not null, and says so in last_error. An unreadable copy must
		// never read as "no invoices, nothing owed".
		if ( ! is_array( $rows ) || self::failed() ) {
			$out['why'] = 'read_failed';
			return $out;
		}
		if ( count( $rows ) > self::MAX_ROWS ) {
			$out['more']      = true;
			$out['more_owed'] = (float) $rows[ self::MAX_ROWS ]['outstanding'] > 0.004;   // even the owing ones did not all fit
			$rows             = array_slice( $rows, 0, self::MAX_ROWS );
		}
		usort( $rows, static function ( $a, $b ) {   // on the screen: newest first, whatever is owed
			$c = strcmp( (string) $b['inv_date'], (string) $a['inv_date'] );
			return 0 !== $c ? $c : ( (int) $b['invoice_id'] <=> (int) $a['invoice_id'] );
		} );

		// Each invoice's lines and the estimate it came from: the charts app's copy, in parts of 200.
		$feed = array();
		$f    = $wpdb->prefix . 'zch_feed';
		if ( $rows && self::has_table( $f ) ) {
			$out['lines'] = true;
			$ids          = array_map( static function ( $r ) {
				return (int) $r['invoice_id'];
			}, $rows );
			foreach ( array_chunk( $ids, 200 ) as $part ) {
				$got = $wpdb->get_results( "SELECT invoice_id, estimate_id, row_json FROM {$f} WHERE vis_state <> 1 AND invoice_id IN ( " . implode( ',', $part ) . ' )', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- $f is $wpdb->prefix plus a fixed name; $part holds int-cast ids
				if ( self::failed() ) {
					$out['lines'] = false;   // the lines could not be read: the list comes with its money, and says so
					$feed         = array();
					break;
				}
				foreach ( (array) $got as $g ) {
					$feed[ (int) $g['invoice_id'] ] = $g;
				}
			}
		}

		$newest = '';
		foreach ( $rows as $r ) {
			$id     = (int) $r['invoice_id'];
			$amount = round( (float) $r['amount'], 2 );
			$paid   = round( (float) $r['paid'], 2 );
			$owed   = round( (float) $r['outstanding'], 2 );
			$state  = self::invoice_state( $amount, $paid, $owed, (int) $r['status'] );
			$due    = $dates ? self::date( $r['due_date'] ?? '' ) : '';
			$facts  = array( 'sp' => '', 'area' => '', 'item' => '', 'more' => 0 );
			$est    = '';
			if ( isset( $feed[ $id ] ) ) {
				$j = json_decode( (string) $feed[ $id ]['row_json'], true );
				if ( is_array( $j ) ) {
					$facts = self::facts( self::lines_from_feed( $j['L'] ?? array() ) );
				}
				$est = preg_match( '/^[1-9]\d{0,14}$/', (string) $feed[ $id ]['estimate_id'] ) ? (string) $feed[ $id ]['estimate_id'] : '';
			}
			// The code on the invoice's own line first; else the ledger's, when it read one off the document (never one it
			// inferred from somewhere else).
			$sp = (string) $facts['sp'];
			if ( '' === $sp && empty( $r['rep_inferred'] ) ) {
				$sp = implode( '/', self::people( array( (string) $r['rep_code'] ) ) );
			}
			$out['rows'][] = array(
				'id'       => (string) $id,
				'number'   => self::clip( self::text( $r['invoice_number'] ), 40 ),
				'customer' => self::clip( self::text( $r['customer_name'] ), 120 ),
				'sp'       => $sp,
				'area'     => '' !== (string) $facts['area'] ? (string) $facts['area'] : self::clip( self::text( $r['city'] ), self::AREA_MAX ),
				'item'     => (string) $facts['item'],
				'more'     => (int) $facts['more'],
				'total'    => $amount,
				'paid'     => $paid,
				'owed'     => $owed,
				'state'    => $state,
				'seen'     => 3 === (int) $r['status'],                        // the customer opened it
				'overdue'  => ( 'draft' !== $state && $owed > 0.004 && '' !== $due && $due < $today ),
				'issued'   => self::date( $r['inv_date'] ?? '' ),
				'due'      => $due,
				'paid_on'  => $dates ? self::date( $r['paid_date'] ?? '' ) : '',
				'estimate' => $est,
			);
			$newest = max( $newest, (string) ( $r['synced_at'] ?? '' ) );
		}
		$out['as_of'] = self::as_of( 'invoices', $newest );
		$out['ok']    = true;
		return $out;
	}

	/** This app's own invoices, in the same row shape (`own` true, `row` its id here). Null: they could not be read. */
	private static function own_invoices( string $today ): ?array {
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) ) {
			return array();
		}
		$t = ZEST_DB::invoices_table();
		if ( ! self::has_table( $t ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE status <> 'void' AND ( COALESCE( doc_date, created_at ) >= %s OR total_amount - amount_paid > 0.004 ) ORDER BY ( total_amount - amount_paid > 0.004 ) DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::invoices_table())
			self::days_before( $today, self::WINDOW_DAYS ), self::MAX_ROWS
		), ARRAY_A );
		if ( ! is_array( $rows ) || self::failed() ) {
			return null;
		}
		$out   = array();
		$alone = ZEST_Sheet::alone();
		foreach ( $rows as $r ) {
			$amount = round( (float) $r['total_amount'], 2 );
			$paid   = round( (float) $r['amount_paid'], 2 );
			$owed   = max( 0.0, round( $amount - $paid, 2 ) );
			$state  = self::invoice_state( $amount, $paid, $owed, 'draft' === (string) $r['status'] ? 0 : 1 );
			$facts  = self::facts( self::lines_from_items( $r['items_json'] ?? '' ), (string) ( $r['notes'] ?? '' ) );
			$due    = self::date( $r['due_date'] ?? '' );
			$date   = self::date( $r['doc_date'] ?? '' );
			$sp     = $facts['entered'] ? '' : (string) $facts['sp'];
			if ( '' === $sp && class_exists( 'ZDZ_Doc_Conventions' ) ) {
				$sp = implode( '/', self::people( ZDZ_Doc_Conventions::parse_initials( (string) $r['salesperson'] ) ) );
			}
			$out[] = array(
				'id'       => 'own' . (int) $r['id'],                          // never an id the billing system's requests take
				'own'      => true,
				'row'      => (int) $r['id'],
				'of'       => (int) ( $r['source_estimate_id'] ?? 0 ),          // the estimate here that it was made from
				'number'   => self::clip( self::text( $r['invoice_number'] ), 40 ),
				'customer' => self::clip( self::text( '' !== trim( (string) $r['customer_name'] ) ? $r['customer_name'] : ( $r['customer_org'] ?? '' ) ), 120 ),
				'sp'       => $sp,
				'area'     => '' !== (string) $facts['area'] ? (string) $facts['area'] : self::clip( self::text( $r['customer_city'] ), self::AREA_MAX ),
				'item'     => (string) $facts['item'],
				'more'     => (int) $facts['more'],
				'total'    => $amount,
				'paid'     => $paid,
				'owed'     => $owed,
				'state'    => $state,
				'seen'     => false,
				'overdue'  => ( 'draft' !== $state && $owed > 0.004 && '' !== $due && $due < $today ),
				'issued'   => '' !== $date ? $date : self::date( $r['created_at'] ?? '' ),
				'due'      => $due,
				'paid_on'  => self::date( $r['paid_at'] ?? '' ),
				'estimate' => '',
			) + ( $alone && empty( $r['sent_at'] ) ? array( 'unsent' => true ) : array() );   // one person is told on home too which ones did not go out
		}
		return $out;
	}

	private static function days_before( string $day, int $n ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $day . ' 12:00:00 UTC' ) - $n * 86400 );
	}

	/** How old a copy is: the ledger's own last good read of these documents; without it, the newest row's time. */
	private static function as_of( string $kind, string $newest ): string {
		if ( class_exists( 'ZANA_Ledger' ) && is_callable( array( 'ZANA_Ledger', 'coverage' ) ) ) {
			try {
				$cov = ZANA_Ledger::coverage();
				$at  = self::utc( $cov[ $kind ]['last_ok'] ?? '' );
				if ( '' !== $at ) {
					return $at;
				}
			} catch ( \Throwable $e ) {
				return self::utc( $newest );
			}
		}
		return self::utc( $newest );
	}

	/* ================================================================== estimates in the billing system */

	/** The stored ledger's estimates table, when it holds every column these reads name; '' otherwise. */
	private static function estimates_copy(): string {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		$t = $wpdb->prefix . 'zana_ledger_estimates';
		if ( ! self::has_table( $t ) ) {
			return '';
		}
		foreach ( array( 'est_date', 'amount', 'status_label', 'accepted', 'invoiced', 'rep_code', 'vis_state', 'synced_at' ) as $col ) {
			if ( ! self::has_col( $t, $col ) ) {
				return '';
			}
		}
		return $t;
	}

	/** The billing system's own status as a number (WORDS): its marks first, then its word. */
	private static function status_number( array $r ): int {
		return ! empty( $r['invoiced'] ) ? 6 : ( ! empty( $r['accepted'] ) ? 5 : ( self::WORDS[ strtolower( trim( (string) ( $r['status_label'] ?? '' ) ) ) ] ?? 0 ) );
	}

	/**
	 * The billing system's estimates that have NO row in this app, from the stored ledger. What that copy holds, and so
	 * what a row can say: number, customer, town, date, amount and status; a code, which is the one on the document's
	 * line or, without one, the territory's for that town (the copy does not say which, so `sp_copy` marks it and the
	 * screen says so); no lines, so the main thing is the item group with the most money on it (`mix`).
	 *
	 * @param bool        $open_only only estimates neither accepted nor invoiced, dated in the last FB_EST_DAYS days
	 * @param int         $limit     most rows to return (the newest)
	 * @param string|null $today     Y-m-d (tests)
	 * @param string      $q         only those whose number or customer's name has this in it ('': all)
	 * @return array{ok:bool,why:string,rows:array,more:bool,as_of:string}
	 */
	public static function fb_estimates( bool $open_only, int $limit, ?string $today = null, string $q = '' ): array {
		global $wpdb;
		$out = array( 'ok' => false, 'why' => 'no_copy', 'rows' => array(), 'more' => false, 'as_of' => '' );
		$t   = self::estimates_copy();
		if ( '' === $t || ! class_exists( 'ZEST_DB' ) ) {
			return $out;
		}
		$limit = max( 1, min( self::MAX_ROWS, $limit ) );
		$mix   = self::has_col( $t, 'mix' );
		$today = ( is_string( $today ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ) ? $today : self::today();
		$mine  = ZEST_DB::estimates_table();
		$where = "l.estimate_id NOT IN ( SELECT CAST( e.billing_doc_id AS UNSIGNED ) FROM {$mine} e WHERE e.billing_doc_id <> '' )";
		$args  = array();
		if ( $open_only ) {
			// open: active there, neither accepted nor invoiced; an archived one is not open
			$where .= ' AND l.vis_state = 0 AND l.accepted = 0 AND l.invoiced = 0 AND l.est_date >= %s';
			$args[] = self::days_before( $today, self::FB_EST_DAYS );
		} else {
			// any status: the active ones, and an ARCHIVED one when it was accepted or invoiced (many businesses archive an
			// estimate once it is won). Never a deleted one.
			$where .= ' AND ( l.vis_state = 0 OR ( l.vis_state = 2 AND ( l.accepted <> 0 OR l.invoiced <> 0 ) ) )';
		}
		if ( '' !== $q ) {
			$where .= ' AND ( l.estimate_number LIKE %s OR l.customer_name LIKE %s )';
			array_push( $args, '%' . $wpdb->esc_like( $q ) . '%', ZEST_DB::like_typed( $q ) );
		}
		$args[] = $limit + 1;
		$cols   = 'l.estimate_id, l.estimate_number, l.customer_name, l.city, l.est_date, l.amount, l.status_label, l.accepted, l.invoiced, l.rep_code, l.synced_at' . ( $mix ? ', l.mix' : '' );
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT {$cols} FROM {$t} l WHERE {$where} ORDER BY l.est_date DESC, l.estimate_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb->prefix plus fixed names, $cols is the fixed list above, $where is built above from fixed clauses and placeholders
			$args
		), ARRAY_A );
		if ( ! is_array( $rows ) || self::failed() ) {
			$out['why'] = 'read_failed';
			return $out;
		}
		if ( count( $rows ) > $limit ) {
			$out['more'] = true;
			$rows        = array_slice( $rows, 0, $limit );
		}
		$newest = '';
		foreach ( $rows as $r ) {
			$id = (int) $r['estimate_id'];
			if ( $id <= 0 ) {
				continue;
			}
			// the main thing: the item group with the most money on it
			$item = '';
			$more = 0;
			$cats = $mix ? json_decode( (string) ( $r['mix'] ?? '' ), true ) : null;
			if ( is_array( $cats ) ) {
				$cats = array_filter( $cats, 'is_numeric' );
				arsort( $cats );
				if ( $cats ) {
					$item = self::clip( self::sealed( self::text( (string) key( $cats ) ) ), self::NAME_MAX );
					$more = count( $cats ) - 1;
				}
			}
			$code          = self::people( array( (string) $r['rep_code'] ) );
			$date          = self::date( $r['est_date'] ?? '' );
			$amount        = round( (float) $r['amount'], 2 );
			$out['rows'][] = array(
				'id'              => 'fb' . $id,                       // not a row of this app: never an id its requests take
				'fb_only'         => true,
				'fb_estimate_id'  => (string) $id,
				'fb_estimate_num' => self::clip( self::text( $r['estimate_number'] ), 40 ),
				'customer_name'   => self::clip( self::sealed( self::text( $r['customer_name'] ) ), 120 ),
				'fb_status'       => self::status_number( $r ),
				'total'           => $amount,
				'is_stub'         => $amount <= 0.004,
				'sp_code'         => $code ? $code[0] : '',
				'sp_entered'      => false,
				'sp_copy'         => (bool) $code,
				'area'            => self::clip( self::sealed( self::text( $r['city'] ) ), self::AREA_MAX ),
				'main_item'       => $item,
				'more_items'      => $more,
				'est_date'        => $date,
				'created_at'      => '' !== $date ? $date . ' 00:00:00' : '',
			);
			$newest = max( $newest, (string) ( $r['synced_at'] ?? '' ) );
		}
		$out['as_of'] = self::as_of( 'estimates', $newest );
		$out['ok']    = true;
		$out['why']   = '';
		return $out;
	}

	/**
	 * What the stored ledger says of these billing estimate ids: id => { st: a WORDS number (0 unknown), vis: 0 active, 1
	 * deleted, 2 archived, date: the day on the document (Y-m-d or ''), at: when the copy read it (UTC) }. An id it does not hold
	 * is not in the answer. null: there is no such copy, or it could not be read whole; a figure made of half a copy is none.
	 */
	public static function says( array $ids ): ?array {
		global $wpdb;
		$t = self::estimates_copy();
		if ( '' === $t ) {
			return null;
		}
		$want = array();
		foreach ( $ids as $i ) {
			if ( preg_match( '/^[1-9]\d{0,17}$/', (string) $i ) ) {
				$want[ (string) $i ] = true;
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $want ), 500 ) as $part ) {
			$rows = $wpdb->get_results( "SELECT estimate_id, est_date, status_label, accepted, invoiced, vis_state, synced_at FROM {$t} WHERE estimate_id IN ( " . implode( ',', $part ) . ' )', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- $t is $wpdb->prefix plus a fixed name; the ids passed the digits-only check above
			if ( ! is_array( $rows ) || self::failed() ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) (int) $r['estimate_id'] ] = array( 'st' => self::status_number( $r ), 'vis' => (int) $r['vis_state'], 'date' => self::date( $r['est_date'] ?? '' ), 'at' => substr( (string) ( $r['synced_at'] ?? '' ), 0, 19 ) );
			}
		}
		return $out;
	}

	/** The same, only how far along each is and whether it is still there: id => { st, vis }; empty when there is nothing to read. */
	public static function copy_states( array $ids ): array {
		return array_map( static function ( $c ) { return array( 'st' => $c['st'], 'vis' => $c['vis'] ); }, self::says( $ids ) ?? array() );
	}

	/** A ledger that has not caught up for this long says nothing of what is missing from it. */
	const WHOLE_S = 259200;

	/**
	 * Of which estimates the stored ledger can say that they are not in the billing system any more: those made from `from` on, as it
	 * was at `until` (UTC times). Its history has been read to its end, but only so many years of it (a business may name the first
	 * one), and without what had been deleted by then; since, it hears of every change. null: it cannot say that of any.
	 */
	public static function whole(): ?array {
		if ( ! class_exists( 'ZANA_Ledger' ) || ! is_callable( array( 'ZANA_Ledger', 'state' ) ) ) {
			return null;
		}
		try {
			$e = (array) ( ZANA_Ledger::state()['estimates'] ?? array() );
		} catch ( \Throwable $x ) {
			return null;
		}
		$t    = ! empty( $e['done'] ) && (int) ( $e['rows'] ?? 0 ) > 0 && is_string( $e['caught_up_at'] ?? null ) ? strtotime( $e['caught_up_at'] . ' UTC' ) : false;
		$year = (int) ( $e['loaded_from'] ?? 0 );
		return $t && $year > 1900 && time() - $t < self::WHOLE_S ? array( 'from' => $year . '-01-03 00:00:00', 'until' => gmdate( 'Y-m-d H:i:s', $t ) ) : null;
	}

	/* ================================================================== one saved document */

	/**
	 * One estimate or invoice from this site's copies, in the shape the billing system answers in (id, number, name,
	 * lines, amount, paid, outstanding ...), with `_saved` => { at: when the copy was last written ('' not known), lines:
	 * whether it has the lines, app: it is this app's own row }. Null when the site has none, or when the document was
	 * deleted in the billing system. What a copy does not hold is left empty, never made up.
	 */
	public static function saved_doc( string $kind, string $id, string $number ): ?array {
		global $wpdb;
		$id     = ctype_digit( $id ) ? ltrim( $id, '0' ) : '';
		$number = ZDZ_Doc_Number::bare( $number );
		$number = ctype_digit( $number ) ? ltrim( $number, '0' ) : $number;
		if ( ! is_object( $wpdb ) || ( '' === $id && '' === $number ) ) {
			return null;
		}
		return 'invoice' === $kind ? self::saved_invoice( $id, $number ) : self::saved_estimate( $id, $number );
	}

	/** Of rows whose number ends with this one, the one whose number is exactly this, zeros before it aside. */
	private static function exact_number( $rows, string $col, string $number ): ?array {
		foreach ( (array) $rows as $c ) {
			if ( is_array( $c ) && ZDZ_Doc_Number::same( $c[ $col ], $number ) ) {
				return $c;
			}
		}
		return null;
	}

	private static function saved_invoice( string $id, string $number ): ?array {
		global $wpdb;
		$t = $wpdb->prefix . 'zana_ledger_invoices';
		if ( ! self::has_table( $t ) ) {
			return null;
		}
		$due  = self::has_col( $t, 'due_date' );
		$cols = 'invoice_id, invoice_number, customer_name, city, zip, inv_date, amount, paid, outstanding, status, vis_state, synced_at' . ( $due ? ', due_date' : '' );
		if ( '' !== $id ) {
			$r = $wpdb->get_row( $wpdb->prepare( "SELECT {$cols} FROM {$t} WHERE invoice_id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $cols and $t are this class's fixed names
		} else {
			$r = self::exact_number( $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$t} WHERE invoice_number LIKE %s AND vis_state <> 1 ORDER BY invoice_id DESC LIMIT 20", '%' . $wpdb->esc_like( $number ) ), ARRAY_A ), 'invoice_number', $number ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $cols and $t are this class's fixed names; $number is digits only
		}
		if ( ! is_array( $r ) || 1 === (int) $r['vis_state'] ) {
			return null;   // not on this site, or deleted in the billing system: no copy stands in
		}
		$lines = array();
		$est   = '';
		$f     = $wpdb->prefix . 'zch_feed';
		if ( self::has_table( $f ) ) {
			$g = $wpdb->get_row( $wpdb->prepare( "SELECT estimate_id, row_json FROM {$f} WHERE invoice_id = %d AND vis_state <> 1", (int) $r['invoice_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $f is $wpdb->prefix plus a fixed name
			$j = is_array( $g ) ? json_decode( (string) $g['row_json'], true ) : null;
			if ( is_array( $j ) ) {
				$lines = self::lines_from_feed( $j['L'] ?? array() );
				// the estimate it was made from decides whose it is (access given or removed is recorded on the estimate)
				$est = preg_match( '/^[1-9]\d{0,17}$/', (string) ( $g['estimate_id'] ?? '' ) ) ? (string) $g['estimate_id'] : '';
			}
		}
		$state = self::invoice_state( (float) $r['amount'], (float) $r['paid'], (float) $r['outstanding'], (int) $r['status'] );
		$words = array( 'draft' => 'draft', 'paid' => 'paid', 'deposit' => 'partial', 'part' => 'partial', 'unpaid' => ( 3 === (int) $r['status'] ? 'viewed' : 'sent' ) );
		return array(
			'id'             => (string) (int) $r['invoice_id'],
			'invoiceid'      => (string) (int) $r['invoice_id'],
			'invoice_number' => (string) $r['invoice_number'],
			'estimateid'     => $est,
			'fname'          => '',
			'lname'          => '',
			'organization'   => self::text( $r['customer_name'] ),
			'street'         => '',
			'city'           => self::text( $r['city'] ),
			'province'       => '',
			'code'           => self::text( $r['zip'] ),
			'create_date'    => self::date( $r['inv_date'] ?? '' ),
			'due_date'       => $due ? self::date( $r['due_date'] ?? '' ) : '',
			'amount'         => self::amount( $r['amount'] ),
			'paid'           => self::amount( $r['paid'] ),
			'outstanding'    => self::amount( $r['outstanding'] ),
			'v3_status'      => $words[ $state ],
			'vis_state'      => (int) $r['vis_state'],
			'lines'          => self::fb_lines( $lines ),
			'notes'          => '',
			'terms'          => '',
			'_saved'         => array( 'at' => self::utc( (string) $r['synced_at'] ), 'lines' => (bool) $lines, 'app' => false ),
		);
	}

	private static function saved_estimate( string $id, string $number ): ?array {
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) ) {
			return null;
		}
		$t = ZEST_DB::estimates_table();
		if ( '' !== $id ) {
			$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE billing_doc_id = %s ORDER BY id DESC LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		} else {
			$r = self::exact_number( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE billing_doc_num LIKE %s AND billing_doc_id <> '' ORDER BY id DESC LIMIT 20", '%' . $wpdb->esc_like( $number ) ), ARRAY_A ), 'billing_doc_num', $number ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); $number is digits only
		}
		if ( ! is_array( $r ) || '' === (string) ( $r['billing_doc_id'] ?? '' ) ) {
			return null;
		}
		// This app's row does not know what happened in the billing system afterwards; the stored ledger does.
		$did  = (string) $r['billing_doc_id'];
		$copy = self::copy_states( array( $did ) )[ $did ] ?? array( 'st' => 0, 'vis' => 0 );
		if ( 1 === $copy['vis'] ) {
			return null;
		}
		$lines = self::lines_from_items( $r['items_json'] ?? '' );
		$name  = self::text( $r['customer_name'] ?? '' );
		$parts = (array) preg_split( '/\s+/', $name, 2 );
		$word  = $copy['st'] > 0 ? (string) array_search( $copy['st'], self::WORDS, true ) : (string) ( array( 'sent' => 'sent', 'accepted' => 'accepted', 'converted' => 'invoiced' )[ (string) ( $r['status'] ?? '' ) ] ?? '' );
		return array(
			'id'              => $did,
			'estimateid'      => $did,
			'estimate_number' => (string) $r['billing_doc_num'],
			'customerid'      => (string) ( $r['billing_cust_id'] ?? '' ),
			'fname'           => (string) ( $parts[0] ?? '' ),
			'lname'           => (string) ( $parts[1] ?? '' ),
			'organization'    => self::text( $r['customer_org'] ?? '' ),
			'street'          => self::text( $r['customer_street'] ?? '' ),
			'city'            => self::text( $r['customer_city'] ?? '' ),
			'province'        => self::text( $r['customer_state'] ?? '' ),
			'code'            => self::text( $r['customer_zip'] ?? '' ),
			'create_date'     => self::date( $r['created_at'] ?? '' ),
			'po_number'       => self::text( $r['reference'] ?? '' ),
			'amount'          => self::amount( self::sum( $lines ) ),
			'ui_status'       => $word,
			'vis_state'       => $copy['vis'],
			'lines'           => self::fb_lines( $lines ),
			'notes'           => (string) ( $r['notes'] ?? '' ),
			'terms'           => (string) ( $r['terms'] ?? '' ),
			'_saved'          => array( 'at' => self::utc( (string) ( $r['updated_at'] ?? '' ) ), 'lines' => (bool) $lines, 'app' => true ),
		);
	}

	/* ================================================================== small things */

	/** What plain lines add up to. */
	public static function sum( array $lines ): float {
		$t = 0.0;
		foreach ( $lines as $l ) {
			$t += class_exists( 'ZEST_Doc_Renderer' ) ? ZEST_Doc_Renderer::line_amount( (float) $l['rate'], (float) $l['qty'] ) : round( (float) $l['qty'] * (float) $l['rate'], 2 );
		}
		return round( $t, 2 );
	}

	private static function text( $v ): string {
		$v = is_scalar( $v ) ? (string) $v : '';
		return trim( (string) preg_replace( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $v ) );
	}

	private static function num( $v ): float {
		if ( is_array( $v ) ) {
			$v = $v['amount'] ?? 0;
		}
		return is_numeric( $v ) ? (float) $v : 0.0;
	}

	/** A number as the billing system writes one: "1875", "2.5". */
	private static function plain( $v ): string {
		$s = rtrim( rtrim( sprintf( '%.4F', round( self::num( $v ), 4 ) ), '0' ), '.' );
		return ( '' === $s || '-0' === $s ) ? '0' : $s;
	}

	/** A sum as the billing system writes one, in the business's currency. */
	private static function amount( $v ): array {
		$code = class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) : 'USD';
		return array( 'amount' => self::plain( $v ), 'code' => '' !== $code ? $code : 'USD' );
	}

	private static function clip( string $s, int $n ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $s, 'UTF-8' ) > $n ? rtrim( mb_substr( $s, 0, $n - 1, 'UTF-8' ) ) . "\u{2026}" : $s;
		}
		return strlen( $s ) > $n ? rtrim( substr( $s, 0, $n - 3 ) ) . '...' : $s;
	}

	/** Words that leave for a list carry no access code. */
	private static function sealed( string $s ): string {
		return class_exists( 'ZEST_Sealed' ) ? (string) ZEST_Sealed::cut( $s ) : $s;
	}

	private static function date( $v ): string {
		$v = substr( trim( (string) $v ), 0, 10 );
		return ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) && '0000-00-00' !== $v ) ? $v : '';
	}

	/** A stored time (MySQL UTC text, or a Unix time) as ISO 8601 UTC, or ''. */
	private static function utc( $v ): string {
		if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) && strlen( $v ) >= 9 ) ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', (int) $v );
		}
		$v = trim( (string) $v );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $v ) || 0 === strpos( $v, '0000' ) ) {
			return '';
		}
		$t = strtotime( str_replace( 'T', ' ', substr( $v, 0, 19 ) ) . ' UTC' );
		return $t ? gmdate( 'Y-m-d\TH:i:s\Z', $t ) : '';
	}
}
