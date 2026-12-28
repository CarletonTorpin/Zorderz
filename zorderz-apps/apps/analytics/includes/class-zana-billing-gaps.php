<?php
/**
 * ZANA_Billing_Gaps — work that was never invoiced, from the ledger's copy of the billing system: "which accepted
 * estimates were never invoiced?" (accepted_answer()), "which finished jobs have no invoice?" and "which jobs had their
 * invoice deleted?" (jobs_answer()). Each answer is a join, so it is computed, never asked of a model.
 *
 * ACCEPTED ESTIMATES. The copy's estimates carry the billing system's own "invoiced" mark and include archived ones. Each accepted, never-invoiced estimate in the window
 * is split by what happened to its customer since:
 *   - no invoice to the customer since (from a week before the estimate): the ones to read; the work may never have
 *     been billed, or the job was lost without the estimate being declined;
 *   - invoiced afterwards, but for less than these estimates add up to, once the estimates the billing system did link
 *     are taken out (short by more than SHORT_MIN and 10%): read these next (company view only: a salesperson is never
 *     shown a customer's invoice totals);
 *   - invoiced afterwards, for at least as much: most likely billed on an invoice the billing system never linked.
 *
 * Who: the company view (every estimate), or a salesperson with the right to see their own figures (the estimates
 * under their own codes). Never a Privacy View account (the list names customers), the shared device or Demo Mode.
 * Claimed only while both billing copies are complete and synced in the last three hours.
 *
 * FINISHED JOBS. The Jobs app says which jobs are done and what it knows of each one's invoice, as far as the person may see
 * jobs and money (its verb `jobs.billing_gaps`); this class puts it into words. "No invoice" is said only of a job it is
 * known of: while the copy is not whole or not up to date those that hang on it are counted as "cannot be told now". For the
 * company view the answer also lists the other estimates whose invoice was deleted since, with none made after it.
 * Most work is never marked done, so it goes on with the accepted, never-invoiced estimates (the first list above, for whoever
 * may see it): those whose customer a finished appointment names after the day of acceptance, and those with no visit found.
 * The calendar is asked as this person may see it (its verb `schedule.visits_since`).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-date-window.php';

class ZANA_Billing_Gaps {

	/** How far back the window reaches when the question names none. */
	const DEFAULT_MONTHS = 18;
	/** The billing copies must have synced within this many seconds. */
	const FRESH = 10800;
	/** Lines shown per section. */
	const SHOW = 25;
	/** Most accepted estimates one answer reads. */
	const MAX = 500;
	/** A shortfall at or under this is not worth a line: 100 dollars, or as much of the business's own money. */
	const SHORT_MIN = 100;

	/** Injected in tests. */
	public static $now = null;
	public static $estimates = null; // callable( from, to, codes ) => accepted, never-invoiced rows
	public static $customer_docs = null; // callable( customer ids ) => { invoices: cid => [[date, amount]], linked: cid => [[date, amount]] }
	public static $jobs = null; // callable( uid ) => what the verb jobs.billing_gaps answers
	public static $deleted = null; // callable() => rows of deleted_rows()
	public static $visits = null; // callable( from Y-m-d, wanted ) => what the verb schedule.visits_since answers
	public static $places = null; // callable( estimate ids ) => rows of places()

	protected static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/**
	 * What the message asks: '' (not this), 'jobs' (done jobs not invoiced), 'deleted' (invoices deleted), 'accepted'
	 * (accepted estimates never invoiced). Pure.
	 */
	public static function detect( string $message ): string {
		$m = strtolower( str_replace( array( "\u{2019}", "\u{2018}", '`' ), "'", $message ) );
		$m = str_replace( array( '-', '_' ), ' ', $m );
		$m = trim( (string) preg_replace( '/\s+/', ' ', $m ) );
		if ( '' === $m || strlen( $m ) > 400 ) {
			return '';
		}
		// a request to MAKE or SEND an invoice is an action, not this report
		if ( preg_match( '/(?:^|[.!?;,:]\s*)(?:(?:please|pls|can you|could you|now|then|and|also)\s+)?(?:(?:create|make|send|draft|write|generate|build|prepare|email|convert)\b(?: [\w\']+){0,3}? (?:invoices?|bills?|it|them)\b|invoice (?:the|them|it|those|these|all|every)\b)/', $m )
			|| preg_match( '/\b(?:please|pls|can you|could you)\s+(?:\w+\s+){0,2}(?:create|make|send|draft|generate|prepare|convert)\b/', $m ) ) {
			return '';
		}
		$done_w = '(?:complete|completed|done|finished|closed|wrapped up)';
		if ( preg_match( "/(?:\\bnot|n't|\\bnever)\\s+(?:yet\\s+|been\\s+|fully\\s+|all\\s+)*{$done_w}\\b/", $m ) ) {
			return '';
		}
		$work     = (bool) preg_match( '/\b(?:jobs|orders|deliveries|installs|installations|projects|work|appointments|visits)\b/', $m )
			|| ( preg_match( '/\b(?:job|order|delivery|install|installation|project|appointment|visit)\b/', $m ) && preg_match( '/\b(?:which|any|list|show|all|every|how many|what)\b/', $m ) );
		$done     = (bool) preg_match( "/\\b{$done_w}\\b|\\b(?:installed|delivered|visited|serviced|happened)\\b|\\bdid (?:we |you |they |the crew )?(?:do|install|deliver|finish|complete|service|visit)\\b|\\bwent out\\b|\\bpast (?:appointments|visits|installs)\\b/", $m );
		$unbilled = (bool) preg_match( "/\\bun ?(?:invoiced|billed)\\b|(?:\\bnot|n't|\\bnever|\\bwithout|\\bno|\\bmissing|\\byet to)\\b(?: [\\w']+){0,3}? (?:invoic\\w*|bill(?:ed|ing)?)\\b|\\bneed(?:s|ing)? (?:to be )?(?:invoic\\w*|bill(?:ed|ing)?)\\b|\\b(?:awaiting|pending|waiting (?:on|for)) (?:an? )?(?:invoic\\w*|bill(?:ing)?)\\b/", $m );
		$est_w    = (bool) preg_match( '/\b(?:estimates?|quotes?|proposals?|bids?)\b/', $m );
		$accept_w = (bool) preg_match( '/\b(?:accepted|approved|signed|won|awarded)\b/', $m );
		$turned   = (bool) preg_match( "/\\b(?:never|not|n't|wasn't|weren't)\\b(?: [\\w']+){0,2}? (?:turned|converted|made|changed)(?: (?:in)?to| into)? (?:an? )?invoices?\\b/", $m );
		if ( ! ( $work && $done ) && $est_w && ( ( $accept_w && ( $unbilled || $turned ) ) || preg_match( '/\b(?:awaiting|pending|waiting (?:on|for)) (?:an? )?(?:invoic\w*|bill(?:ing)?)\b/', $m ) ) ) {
			return 'accepted';
		}
		if ( preg_match( '/\b(?:schedul\w*|quot(?:e|ed|es|ing)|sold|sell|selling|book(?:ed|ing)?|deposits?)\b/', $m )
			&& ! preg_match( "/\\b{$done_w}\\b|\\b(?:installed|delivered|visited|serviced)\\b/", $m ) ) {
			return '';
		}
		$asks_billed = (bool) preg_match( '/^(?:have|has|were)\b.*\b(?:all|every|each)\b.*\b(?:been )?(?:invoiced|billed)\b/', $m );
		if ( $work && $done && ( $unbilled || $asks_billed ) ) {
			return 'jobs';
		}
		$deleted = (bool) preg_match( '/\b(?:deleted|removed|voided)\b(?: [\w\']+){0,3}? invoices?\b|\binvoices?\b(?: [\w\']+){0,5}? (?:(?:was|were|got|been|is|are) )?(?:deleted|removed|no longer exists?|gone)\b/', $m );
		if ( $deleted && preg_match( '/\b(?:jobs?|estimates?|projects?|accepted|complete|completed|done)\b/', $m ) ) {
			return 'deleted';
		}
		return '';
	}

	/**
	 * The window a message names (ZANA_Date_Window): array( since Y-m-d, until Y-m-d, words, read, unread ). The words are those
	 * every other answer has for the same days. With no time named, or one that cannot be read for sure, the last DEFAULT_MONTHS
	 * months, and read = false; unread = true when it was named.
	 */
	public static function window_from( string $message ): array {
		$today = ZANA_Ledger_Periods::today();
		$w     = ZANA_Date_Window::read( $message, $today, self::own_ways() );
		$p     = is_array( $w ) ? ZANA_Ledger_Periods::period_in( (string) preg_replace( '/\b(?:since|from|after) the (?:start|beginning) of\b/', 'since', strtolower( $message ) ) ) : null;
		if ( is_array( $w ) ) {
			return array( $w[0], $w[1], is_array( $p ) && array( $w[0], $w[1] ) === array( $p[0], $p[1] ) ? ZANA_Ledger_Periods::in_words( $p ) : $w[2], true, false );
		}
		$p = array( ZANA_Ledger_Periods::back( $today, self::DEFAULT_MONTHS ), $today, 'the last ' . self::DEFAULT_MONTHS . ' months' );
		return array( $p[0], $p[1], ZANA_Ledger_Periods::in_words( $p ), false, false === $w );
	}

	/** What ZANA_Date_Window has to know of this business: how it writes a date, when its week begins, its towns, its products. */
	private static function own_ways(): array {
		$order = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::date_order() : 'n';
		return array(
			'order'  => in_array( $order, array( 'n', 'j' ), true ) ? $order : '',
			'week'   => ZANA_Ledger_Periods::week_start(),
			'places' => array_map( 'strval', array_keys( ZANA_Ledger_Answers::cities() ) ),
			'goods'  => class_exists( 'ZANA_Staff_Pay' ) ? array( 'ZANA_Staff_Pay', 'with_products' ) : null,
		);
	}

	/** Both billing copies complete and synced within FRESH? '' when yes, else the sentence. */
	protected static function not_ready(): string {
		try {
			$cov = ZANA_Ledger::coverage();
		} catch ( \Throwable $e ) {
			return __( 'The billing copy is not set up on this site yet.', 'zorderz' );
		}
		foreach ( array( 'invoices', 'estimates' ) as $k ) {
			$t = strtotime( (string) ( $cov[ $k ]['last_ok'] ?? '' ) . ' UTC' );
			if ( empty( $cov[ $k ]['complete'] ) || ! $t || self::now() - $t > self::FRESH ) {
				return __( 'I can\'t list accepted estimates that were never invoiced right now: the billing copy isn\'t fully loaded or hasn\'t synced in the last few hours. Please ask again later.', 'zorderz' );
			}
		}
		return '';
	}

	/** Accepted, never-invoiced, not-deleted estimates dated in the window (newest first), for these codes ([] = all). */
	protected static function accepted_rows( string $since, string $until, array $codes ): array {
		if ( is_callable( self::$estimates ) ) {
			return (array) call_user_func( self::$estimates, $since, $until, $codes );
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT estimate_id, estimate_number, customer_id, customer_name, city, est_date, accepted_date, amount, rep_code, vis_state FROM ' . ZANA_Ledger_Store::table( 'estimates' ) // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name.
			. " WHERE accepted = 1 AND invoiced = 0 AND vis_state IN (0, 2) AND LOWER(status_label) <> 'draft' AND est_date >= %s AND est_date <= %s ORDER BY est_date DESC, estimate_id DESC LIMIT %d",
			$since, $until, self::MAX * 4
		), ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		if ( $codes ) {
			$rows = array_values( array_filter( $rows, function ( $r ) use ( $codes ) { return ZANA_Ledger_Access::rep_matches( (string) $r['rep_code'], $codes ); } ) );
		}
		return $rows;
	}

	/** Every issued invoice (date, amount) of these customers, and their accepted estimates the billing system did link. */
	protected static function customer_docs( array $cids ): array {
		if ( is_callable( self::$customer_docs ) ) {
			return (array) call_user_func( self::$customer_docs, $cids );
		}
		global $wpdb;
		$out = array( 'invoices' => array(), 'linked' => array() );
		foreach ( array_chunk( array_map( 'intval', $cids ), 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			foreach ( (array) $wpdb->get_results( 'SELECT customer_id, inv_date, amount FROM ' . ZANA_Ledger_Store::table( 'invoices' ) . " WHERE customer_id IN ({$in}) AND vis_state <> 1 AND status <> 0", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- integer ids, fixed table.
				$out['invoices'][ (int) $r['customer_id'] ][] = array( (string) $r['inv_date'], (float) $r['amount'] );
			}
			foreach ( (array) $wpdb->get_results( 'SELECT customer_id, est_date, amount FROM ' . ZANA_Ledger_Store::table( 'estimates' ) . " WHERE customer_id IN ({$in}) AND accepted = 1 AND invoiced = 1 AND vis_state <> 1", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- integer ids, fixed table.
				$out['linked'][ (int) $r['customer_id'] ][] = array( (string) $r['est_date'], (float) $r['amount'] );
			}
		}
		ZANA_Ledger_Figures::db_ok();
		return $out;
	}

	/**
	 * The split, pure: { open[], short[], later[], open_total, cut }. $company: the full view (with the "invoiced for
	 * less" check, which reads a customer's invoice totals).
	 */
	public static function split( array $rows, array $docs, bool $company ): array {
		$cut  = count( $rows ) > self::MAX;
		$rows = array_slice( $rows, 0, self::MAX );
		$inv  = (array) ( $docs['invoices'] ?? array() );
		$link = (array) ( $docs['linked'] ?? array() );
		$open = array();
		$later = array();
		$open_total = 0.0;
		foreach ( $rows as $r ) {
			$cid    = (int) $r['customer_id'];
			$dates  = array_column( $inv[ $cid ] ?? array(), 0 );
			$cutoff = gmdate( 'Y-m-d', strtotime( (string) $r['est_date'] . ' 00:00:00 UTC -7 days' ) );
			$after  = array_values( array_filter( $dates, function ( $d ) use ( $cutoff ) { return $d >= $cutoff; } ) );
			$before = array_values( array_filter( $dates, function ( $d ) use ( $cutoff ) { return $d < $cutoff; } ) );
			$row    = array(
				'customer'        => (string) $r['customer_name'],
				'customer_id'     => $cid,
				'estimate_id'     => (string) ( $r['estimate_id'] ?? '' ),
				'city'            => (string) ( $r['city'] ?? '' ),
				'accepted'        => max( (string) $r['est_date'], (string) ( $r['accepted_date'] ?? '' ) ),
				'estimate_number' => (string) $r['estimate_number'],
				'est_date'        => (string) $r['est_date'],
				'cutoff'          => $cutoff,
				'amount'          => (float) $r['amount'],
				'archived'        => 2 === (int) $r['vis_state'],
			);
			if ( $after ) {
				sort( $after );
				$row['first_after'] = $after[0];
				$row['count_after'] = count( $after );
				$later[]            = $row;
			} else {
				rsort( $before );
				$row['last_before'] = $before[0] ?? '';
				$open[]             = $row;
				$open_total        += (float) $r['amount'];
			}
		}
		$short = array();
		$least = self::SHORT_MIN * ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money_scale() : 1 );
		if ( $later && $company ) {
			$by = array();
			foreach ( $later as $o ) {
				$c = $o['customer_id'];
				if ( ! isset( $by[ $c ] ) ) {
					$by[ $c ] = array( 'customer' => $o['customer'], 'rows' => array(), 'u' => 0.0, 'from' => $o['cutoff'] );
				}
				$by[ $c ]['rows'][] = $o;
				$by[ $c ]['u']     += $o['amount'];
				$by[ $c ]['from']   = min( $by[ $c ]['from'], $o['cutoff'] );
			}
			foreach ( $by as $c => $g ) {
				$i = 0.0;
				foreach ( $inv[ $c ] ?? array() as $x ) {
					if ( $x[0] >= $g['from'] ) {
						$i += $x[1];
					}
				}
				$l     = 0.0;
				$lfrom = gmdate( 'Y-m-d', strtotime( $g['from'] . ' 00:00:00 UTC -90 days' ) );
				foreach ( $link[ $c ] ?? array() as $x ) {
					if ( $x[0] >= $lfrom ) {
						$l += $x[1];
					}
				}
				$gap = round( $g['u'] - max( 0.0, $i - $l ), 2 );
				if ( $gap > $least && $gap > 0.1 * $g['u'] ) {
					$short[ $c ] = $g + array( 'i' => $i, 'l' => $l, 'gap' => $gap );
				}
			}
			uasort( $short, function ( $a, $b ) { return $b['gap'] <=> $a['gap']; } );
			$later = array_values( array_filter( $later, function ( $o ) use ( $short ) { return ! isset( $short[ $o['customer_id'] ] ); } ) );
		}
		return array( 'open' => $open, 'short' => array_values( $short ), 'later' => $later, 'open_total' => $open_total, 'cut' => $cut, 'n' => count( $rows ) );
	}

	/** A count, grouped the way the business writes its numbers. */
	protected static function n( $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( (int) $v ) : number_format( (int) $v );
	}

	protected static function clean( $s ): string {
		$t = (string) preg_replace( '/[<>\[\]*_`~\\\\|]/', '', (string) $s );
		return trim( (string) preg_replace( '/\s+/', ' ', $t ) );
	}

	protected static function day( string $ymd ): string {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return $t ? gmdate( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y' ), $t ) : '-';
	}

	protected static function line( array $o, string $tail ): string {
		$name = self::clean( $o['customer'] );
		$enum = self::clean( $o['estimate_number'] );
		return '- **' . ( '' !== $name ? $name : __( 'Unnamed customer', 'zorderz' ) ) . '** · ' . ( '' !== $enum ? 'estimate #' . $enum : 'estimate (no number)' )
			. ' of ' . self::day( $o['est_date'] ) . ( ! empty( $o['archived'] ) ? ' (archived)' : '' )
			. ' · ' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( (float) $o['amount'], 2 ) : '$' . number_format( (float) $o['amount'], 2 ) ) . ' · ' . $tail;
	}

	/** The answer (markdown) for this person, or a sentence saying why not. */
	public static function accepted_answer( int $uid, string $message ): string {
		$ctx = ZANA_Ledger_Access::context( $uid );
		if ( ZANA_Ledger_Access::may( $ctx, 'list' ) ) {
			$codes   = array();
			$company = true;
		} elseif ( ZANA_Ledger_Access::may( $ctx, 'list_own' ) ) {
			$codes   = $ctx['codes'];
			$company = false;
		} else {
			return __( 'Accepted estimates that were never invoiced are shown to the company view and to the salesperson on them.', 'zorderz' );
		}
		$why = self::not_ready();
		if ( '' !== $why ) {
			return $why;
		}
		list( $since, $until, $label, , $unread ) = self::window_from( $message );
		$rows = self::accepted_rows( $since, $until, $codes );
		$cids = array_values( array_unique( array_filter( array_map( function ( $r ) { return (int) $r['customer_id']; }, array_slice( $rows, 0, self::MAX ) ) ) ) );
		$s    = self::split( $rows, $cids ? self::customer_docs( $cids ) : array(), $company );

		$whose = $company ? '' : ' under your codes';
		$out   = array();
		if ( $unread ) {
			// first, so that a short answer keeps it: what follows is not for the dates asked about
			$out[] = 'I couldn\'t read the time period in the question, so this covers the last ' . self::DEFAULT_MONTHS . ' months.';
			$out[] = '';
		}
		if ( 0 === $s['n'] ) {
			$out[] = 'No accepted estimate' . $whose . ' ' . $label . ' is left un-invoiced in the billing system.';
		} else {
			$out[] = '**Accepted estimates' . $whose . ' never invoiced, ' . $label . ': ' . self::n( $s['n'] ) . ( $s['cut'] ? '+' : '' ) . '**';
		}
		if ( $s['open'] ) {
			$out[] = '';
			$out[] = '**No invoice to the customer since: ' . count( $s['open'] ) . ( $s['open_total'] > 0 ? ' · ' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $s['open_total'], 2 ) : '$' . number_format( $s['open_total'], 2 ) ) : '' ) . '**';
			$out[] = '_These are the ones to read: the work may never have been billed, or the job was lost without the estimate being declined._';
			foreach ( array_slice( $s['open'], 0, self::SHOW ) as $o ) {
				$out[] = self::line( $o, '' !== $o['last_before'] ? 'last invoiced ' . self::day( $o['last_before'] ) : 'no earlier invoice on file' );
			}
			if ( count( $s['open'] ) > self::SHOW ) {
				$out[] = '- …and ' . ( count( $s['open'] ) - self::SHOW ) . ' more';
			}
		}
		if ( $s['short'] ) {
			$gap   = array_sum( array_column( $s['short'], 'gap' ) );
			$n     = array_sum( array_map( function ( $g ) { return count( $g['rows'] ); }, $s['short'] ) );
			$out[] = '';
			$out[] = '**Invoiced afterwards, but for less: ' . $n . ' · ' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $gap, 2 ) : '$' . number_format( $gap, 2 ) ) . ' not accounted for**';
			$out[] = '_The customer was invoiced after these estimates, but for less than they add up to once the estimates the billing system did link are taken out. Read these next._';
			foreach ( array_slice( $s['short'], 0, self::SHOW ) as $g ) {
				$name  = self::clean( $g['customer'] );
				$nums  = array_map( function ( $o ) { $e = self::clean( $o['estimate_number'] ); return '' !== $e ? '#' . $e : '(no number)'; }, $g['rows'] );
				$out[] = '- **' . ( '' !== $name ? $name : __( 'Unnamed customer', 'zorderz' ) ) . '** · ' . count( $g['rows'] ) . ' estimate' . ( 1 === count( $g['rows'] ) ? '' : 's' )
					. ' (' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $g['u'], 2 ) : '$' . number_format( $g['u'], 2 ) ) . ': ' . implode( ', ', $nums ) . ') · invoiced ' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $g['i'], 2 ) : '$' . number_format( $g['i'], 2 ) ) . ' since ' . self::day( $g['from'] )
					. ( $g['l'] > 0 ? ', of which ' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $g['l'], 2 ) : '$' . number_format( $g['l'], 2 ) ) . ' for estimates the billing system linked' : '' )
					. ' · **' . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() . ZDZ_Business_Profile::number( $g['gap'], 2 ) : '$' . number_format( $g['gap'], 2 ) ) . ' not accounted for**';
			}
		}
		if ( $s['later'] ) {
			$out[] = '';
			$out[] = '**The customer was invoiced afterwards' . ( $company ? ', and for at least as much' : '' ) . ': ' . count( $s['later'] ) . '**';
			$out[] = '_Most likely billed on an invoice the billing system never linked to the estimate._';
			foreach ( array_slice( $s['later'], 0, self::SHOW ) as $o ) {
				$out[] = self::line( $o, 'invoiced ' . self::day( $o['first_after'] ) . ( $o['count_after'] > 1 ? ' (+' . ( $o['count_after'] - 1 ) . ' more)' : '' ) );
			}
			if ( count( $s['later'] ) > self::SHOW ) {
				$out[] = '- …and ' . ( count( $s['later'] ) - self::SHOW ) . ' more';
			}
		}
		$foot = array( 'From the billing copy: the billing system\'s own "invoiced" mark on each accepted estimate, archived estimates included, deleted ones left out.' );
		if ( $s['cut'] ) {
			$foot[] = 'Only the newest ' . self::n( self::MAX ) . ' are counted; name a shorter period to see the rest.';
		}
		$out[] = '';
		$out[] = '_' . implode( ' ', $foot ) . '_';
		return trim( implode( "\n", $out ) );
	}

	/* ─────────────────────────── finished jobs, and deleted invoices ─────────────────────────── */

	/** The answer to what detect() found, or '' when this class has none. */
	public static function answer( int $uid, string $message, string $kind ): string {
		if ( 'accepted' === $kind ) {
			return self::accepted_answer( $uid, $message );
		}
		return in_array( $kind, array( 'jobs', 'deleted' ), true ) ? self::jobs_answer( $uid, $message, $kind ) : '';
	}

	/** Is "it has no invoice" something the copies can say now? Whole, and up to date. */
	protected static function fresh(): bool {
		return '' === self::not_ready();
	}

	/**
	 * Estimates the customer had accepted whose invoice was deleted, with no other made since, newest first:
	 * { customer_name, estimate_number, invoice_number, est_date }.
	 */
	protected static function deleted_rows(): array {
		if ( is_callable( self::$deleted ) ) {
			return (array) call_user_func( self::$deleted );
		}
		global $wpdb;
		$f = $wpdb->prefix . 'zch_feed'; // the Charts app's copy of an invoice names the estimate it was made from
		if ( $f !== (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $f ) ) ) ) {
			return array();
		}
		$i    = ZANA_Ledger_Store::table( 'invoices' );
		$e    = ZANA_Ledger_Store::table( 'estimates' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.customer_name, e.estimate_number, i.invoice_number, e.est_date FROM {$i} i JOIN {$f} f ON f.invoice_id = i.invoice_id JOIN {$e} e ON e.estimate_id = CAST( f.estimate_id AS UNSIGNED ) " // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
			. "WHERE i.vis_state = 1 AND f.estimate_id <> '' AND e.vis_state <> 1 AND ( e.accepted = 1 OR e.invoiced = 1 ) "
			. "AND NOT EXISTS ( SELECT 1 FROM {$f} g JOIN {$i} j ON j.invoice_id = g.invoice_id WHERE g.estimate_id = f.estimate_id AND j.vis_state <> 1 AND j.status <> 0 ) ORDER BY i.inv_date DESC, i.invoice_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
			self::MAX
		), ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['estimate_number'] . '|' . (string) $r['customer_name'] ] = $r; // one line for an estimate, however many were deleted
		}
		return array_values( $out );
	}

	/** Words in the question that this list is not narrowed by. Pure. */
	public static function not_narrowed( string $message ): array {
		$m   = strtolower( $message );
		$out = array();
		if ( ZANA_Ledger_Periods::says_when( $m ) ) {
			$out[] = __( 'a time', 'zorderz' );
		}
		if ( preg_match( '/\b(?:my|mine)\b/', $m ) ) {
			$out[] = __( '"my" (it lists every finished job you can see)', 'zorderz' );
		}
		return $out;
	}

	/** The answer (markdown) about finished jobs and their invoices, for this person. $kind: jobs | deleted. */
	public static function jobs_answer( int $uid, string $message, string $kind = 'jobs' ): string {
		$ctx = ZANA_Ledger_Access::context( $uid );
		if ( $ctx['privacy_view'] ) {
			return ZANA_Ledger_Access::refusal_text( 'privacy_view' ); // a list that names customers
		}
		if ( is_callable( self::$jobs ) ) {
			$r = call_user_func( self::$jobs, $uid );
		} else {
			// The registry names the person who is signed in: it is only asked for them.
			$r = (int) get_current_user_id() === $uid && class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::invoke( 'jobs.billing_gaps' ) : array( 'success' => false );
		}
		$fresh   = self::fresh();
		$no_jobs = is_array( $r ) && 'unknown' === ( $r['reason'] ?? '' );
		$groups  = is_array( $r['groups'] ?? null ) ? $r['groups'] : array();
		$visited = 'jobs' === $kind && ( $no_jobs || is_array( $r['groups'] ?? null ) ) ? self::visited( $uid, $ctx, $fresh, array_column( $groups, 'estimate' ) ) : array();
		if ( $no_jobs && ! empty( $visited['seen'] ) ) {
			$r = array( 'success' => true, 'groups' => array(), 'scanned' => 0 ); // no Jobs app, and the calendar has an answer
		}
		if ( ! is_array( $r ) || empty( $r['success'] ) || ! is_array( $r['groups'] ?? null ) ) {
			if ( is_array( $r ) && 'unknown' === ( $r['reason'] ?? '' ) ) {
				return ''; // no Jobs app here: the chat answers another way
			}
			$why = is_array( $r ) ? (string) ( $r['message'] ?? '' ) : '';
			return '' !== $why ? $why : __( 'I couldn\'t read the list of finished jobs just now. Please ask again in a moment.', 'zorderz' );
		}
		$company = ZANA_Ledger_Access::may( $ctx, 'list' );
		return self::jobs_text( $r, $company && $fresh ? self::deleted_rows() : array(), array(
			'kind'    => $kind,
			'company' => $company,
			'fresh'   => $fresh,
			'ignored' => self::not_narrowed( $message ),
			'now'     => self::now(),
			'visited' => $visited,
		) );
	}

	/**
	 * The accepted estimates of the last DEFAULT_MONTHS months with no invoice to the customer since, by what the calendar says:
	 * { seen[], unseen[], cut, say }. say: '' (both lists stand), 'calendar' (there is no calendar here for this person, or it
	 * could not be read), 'who' (not theirs to see), 'copy' (the copy of the billing system is behind). Nothing is listed then.
	 *
	 * @param array $listed estimate numbers the finished jobs have named already
	 */
	protected static function visited( int $uid, array $ctx, bool $fresh, array $listed ): array {
		$own = ! ZANA_Ledger_Access::may( $ctx, 'list' );
		if ( $own && ! ZANA_Ledger_Access::may( $ctx, 'list_own' ) ) {
			return array( 'say' => 'who' );
		}
		if ( ! $fresh ) {
			return array( 'say' => 'copy' );
		}
		$today = ZANA_Ledger_Periods::today();
		$from  = ZANA_Ledger_Periods::back( $today, self::DEFAULT_MONTHS );
		$rows  = self::accepted_rows( $from, $today, $own ? $ctx['codes'] : array() );
		$cids  = array_values( array_unique( array_filter( array_map( static function ( $r ) { return (int) $r['customer_id']; }, array_slice( $rows, 0, self::MAX ) ) ) ) );
		$s     = self::split( $rows, $cids ? self::customer_docs( $cids ) : array(), false );
		$open  = array_values( array_filter( $s['open'], static function ( $o ) use ( $listed ) { return '' === $o['estimate_number'] || ! in_array( $o['estimate_number'], $listed, true ); } ) );
		$out   = array( 'seen' => array(), 'unseen' => array(), 'cut' => false, 'say' => '' );
		if ( ! $open ) {
			return $out;
		}
		$at     = self::places( array_filter( array_column( $open, 'estimate_id' ) ) );
		$wanted = array();
		foreach ( $open as $i => $o ) {
			$p        = $at[ $o['estimate_id'] ] ?? array();
			$wanted[] = array(
				'key'    => (string) $i,
				'name'   => $o['customer'],
				'street' => (string) ( $p['street'] ?? '' ),
				'city'   => '' !== $o['city'] ? $o['city'] : (string) ( $p['city'] ?? '' ),
				'after'  => max( $o['accepted'], (string) ( $p['accepted'] ?? '' ) ),
			);
		}
		$ask = min( array_column( $wanted, 'after' ) );
		if ( is_callable( self::$visits ) ) {
			$v = call_user_func( self::$visits, $ask, $wanted );
		} else {
			$v = (int) get_current_user_id() === $uid && class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::invoke( 'schedule.visits_since', array( 'from' => $ask, 'wanted' => $wanted ) ) : null;
		}
		if ( ! is_array( $v ) || empty( $v['success'] ) || ! is_array( $v['matches'] ?? null ) ) {
			return array( 'say' => 'calendar' );
		}
		$out['cut'] = ! empty( $v['cut'] );
		$nothing    = array_map( 'strval', (array) ( $v['nothing'] ?? array() ) );
		foreach ( $open as $i => $o ) {
			if ( isset( $v['matches'][ $i ] ) ) {
				$out['seen'][] = $o + array( 'visit' => (array) $v['matches'][ $i ] );
			} else {
				$out['unseen'][] = $o + array( 'nameless' => in_array( (string) $i, $nothing, true ) );
			}
		}
		usort( $out['seen'], static function ( $a, $b ) { return strcmp( (string) $b['visit']['day'], (string) $a['visit']['day'] ); } );
		return $out;
	}

	/** Where each of these estimates is for, and when it was accepted here, from the Estimates app: billing id => { street, city, accepted }. */
	protected static function places( array $ids ): array {
		if ( is_callable( self::$places ) ) {
			return (array) call_user_func( self::$places, $ids );
		}
		if ( ! $ids || ! class_exists( 'ZEST_DB' ) ) {
			return array();
		}
		global $wpdb;
		$out = array();
		$ids = array_map( 'strval', array_values( $ids ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT billing_doc_id, customer_street, customer_city, accepted_at FROM ' . ZEST_DB::estimates_table() . ' WHERE pv_test = 0 AND billing_doc_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') ORDER BY id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- fixed table name, one placeholder for each id
			$ids
		), ARRAY_A ) as $r ) {
			$out[ (string) $r['billing_doc_id'] ] = array( 'street' => (string) $r['customer_street'], 'city' => (string) $r['customer_city'], 'accepted' => substr( (string) $r['accepted_at'], 0, 10 ) );
		}
		return $out;
	}

	/**
	 * The words, from what the Jobs app said and the deleted invoices. Pure apart from the translations.
	 *
	 * @param array $r     jobs.billing_gaps: { scanned, truncated, hidden, as_of, groups }
	 * @param array $other deleted_rows()
	 * @param array $o     { kind, company, fresh, ignored, now, visited: visited() }
	 */
	public static function jobs_text( array $r, array $other, array $o ): string {
		$by = array( 'none' => array(), 'gone' => array(), 'unknown' => array(), 'no_estimate' => array(), 'invoiced' => array(), 'marked' => array() );
		foreach ( (array) $r['groups'] as $g ) {
			$by[ isset( $by[ $g['state'] ?? '' ] ) ? $g['state'] : 'unknown' ][] = $g;
		}
		$listed  = array_column( $by['gone'], 'estimate' );
		$other   = array_values( array_filter( $other, static function ( $x ) use ( $listed ) { return ! in_array( (string) $x['estimate_number'], $listed, true ); } ) );
		$scanned = (int) ( $r['scanned'] ?? 0 );
		$hidden  = (int) ( $r['hidden'] ?? 0 );
		$fine    = count( $by['invoiced'] ) + count( $by['marked'] );
		$stale   = __( 'I can\'t tell right now which finished jobs have no invoice: the billing copy isn\'t fully loaded or hasn\'t synced in the last few hours. Please ask again later.', 'zorderz' );
		$out     = array();
		if ( 0 === $scanned ) {
			$out[] = __( 'I don\'t see any finished jobs that you have access to.', 'zorderz' );
		} elseif ( $by['none'] || $by['gone'] || $by['no_estimate'] ) {
			$out[] = '**' . __( 'Finished jobs and their invoices', 'zorderz' ) . '**';
		} elseif ( $by['unknown'] ) {
			$out[] = $stale;
		} elseif ( 0 === $fine ) {
			$out[] = __( 'The finished jobs you can see are on work whose billing is shown only to the people on it, so I can\'t say whether they were invoiced.', 'zorderz' );
		} else {
			$out[] = $hidden > 0 ? __( 'Every finished job whose billing you can see has its invoice.', 'zorderz' ) : __( 'Every finished job you can see has its invoice.', 'zorderz' );
		}

		$section = static function ( string $title, string $note, array $rows, callable $tail ) use ( &$out, $o ): void {
			if ( ! $rows ) {
				return;
			}
			$out[] = '';
			$out[] = '**' . $title . ': ' . self::n( count( $rows ) ) . '**';
			if ( '' !== $note ) {
				$out[] = '_' . $note . '_';
			}
			foreach ( array_slice( $rows, 0, self::SHOW ) as $g ) {
				$out[] = self::job_line( $g, (string) $tail( $g ), (int) $o['now'] );
			}
			if ( count( $rows ) > self::SHOW ) {
				/* translators: %s: a number */
				$out[] = '- ' . sprintf( __( '…and %s more', 'zorderz' ), self::n( count( $rows ) - self::SHOW ) );
			}
		};
		$est = static function ( array $g ): string {
			$n = self::clean( $g['estimate'] ?? '' );
			/* translators: %s: an estimate number */
			return '' !== $n ? sprintf( __( 'estimate #%s', 'zorderz' ), $n ) : __( 'its estimate', 'zorderz' );
		};
		$gone = static function ( array $g ): string {
			$n = self::clean( $g['invoice'] ?? '' );
			/* translators: %s: an invoice number */
			return '' !== $n ? sprintf( __( 'invoice #%s was deleted', 'zorderz' ), $n ) : __( 'its invoice was deleted', 'zorderz' );
		};
		$section( __( 'Finished, no invoice yet', 'zorderz' ), '', $by['none'], static function ( $g ) use ( $est ) {
			/* translators: %s: "estimate #1001" */
			return ! empty( $g['est_gone'] ) ? sprintf( __( '%s was deleted in the billing system', 'zorderz' ), $est( $g ) )
				/* translators: %s: "estimate #1001" */
				: sprintf( __( '%s was not made into an invoice', 'zorderz' ), $est( $g ) );
		} );
		$section( __( 'Finished, but the invoice was deleted', 'zorderz' ), '', $by['gone'], static function ( $g ) use ( $est, $gone ) {
			return $gone( $g ) . ( '' !== self::clean( $g['estimate'] ?? '' ) ? ' (' . $est( $g ) . ')' : '' );
		} );
		$section( __( 'Finished, with no estimate', 'zorderz' ), __( 'Without an estimate I can\'t tell whether these were billed.', 'zorderz' ), $by['no_estimate'], static function () {
			return '';
		} );
		if ( $by['none'] || $by['gone'] || $by['no_estimate'] ) {
			$section( __( 'Finished, and it can\'t be told now', 'zorderz' ), __( 'The billing copy isn\'t fully loaded, hasn\'t synced in the last few hours, or doesn\'t have the estimate yet. Ask again later.', 'zorderz' ), $by['unknown'], $est );
		}
		if ( $other ) {
			$out[] = '';
			$out[] = '**' . __( 'Other estimates whose invoice was deleted', 'zorderz' ) . ': ' . self::n( count( $other ) ) . '**';
			foreach ( array_slice( $other, 0, self::SHOW ) as $x ) {
				$name  = self::clean( $x['customer_name'] );
				$out[] = '- **' . ( '' !== $name ? $name : __( 'Unnamed customer', 'zorderz' ) ) . '** · ' . $est( array( 'estimate' => $x['estimate_number'] ) ) . ( '' !== (string) $x['est_date'] ? ' (' . self::day( (string) $x['est_date'] ) . ')' : '' ) . ' · ' . $gone( array( 'invoice' => $x['invoice_number'] ) );
			}
			if ( count( $other ) > self::SHOW ) {
				/* translators: %s: a number */
				$out[] = '- ' . sprintf( __( '…and %s more', 'zorderz' ), self::n( count( $other ) - self::SHOW ) );
			}
		}

		$visited = (array) ( $o['visited'] ?? array() );
		$more    = static function ( string $title, string $note, array $rows, callable $tail ) use ( &$out ): void {
			if ( ! $rows ) {
				return;
			}
			$out[] = '';
			$out[] = '**' . $title . ': ' . self::n( count( $rows ) ) . '**';
			$out[] = '_' . $note . '_';
			foreach ( array_slice( $rows, 0, self::SHOW ) as $x ) {
				$out[] = self::line( $x, (string) $tail( $x ) );
			}
			if ( count( $rows ) > self::SHOW ) {
				/* translators: %s: a number */
				$out[] = '- ' . sprintf( __( '…and %s more', 'zorderz' ), self::n( count( $rows ) - self::SHOW ) );
			}
		};
		$more( __( 'Accepted and visited since, but not invoiced', 'zorderz' ), __( 'Nobody marked this work done in Jobs. A finished appointment names the customer on a day after the estimate was accepted.', 'zorderz' ), (array) ( $visited['seen'] ?? array() ), array( __CLASS__, 'visit_words' ) );
		$more( __( 'Accepted, not invoiced, and no visit found', 'zorderz' ), __( 'Not done yet, never went ahead, or the visit is on a calendar that you do not see.', 'zorderz' ), (array) ( $visited['unseen'] ?? array() ), static function ( $x ) {
			$last = '' !== $x['last_before']
				/* translators: %s: a day */
				? sprintf( __( 'last invoiced %s', 'zorderz' ), self::day( $x['last_before'] ) )
				: __( 'no earlier invoice', 'zorderz' );
			return $last . ( $x['nameless'] ? ' · ' . __( 'no street or name to look for', 'zorderz' ) : '' );
		} );

		$foot = array();
		if ( $scanned > 0 ) {
			$foot[] = ! empty( $r['truncated'] )
				/* translators: %s: a number of jobs */
				? sprintf( __( 'Checked the newest %s finished jobs you can see.', 'zorderz' ), self::n( $scanned ) )
				/* translators: %s: a number of jobs */
				: sprintf( _n( 'Checked %s finished job you can see.', 'Checked %s finished jobs you can see.', $scanned, 'zorderz' ), self::n( $scanned ) );
		}
		if ( $by['marked'] ) {
			/* translators: %s: a number */
			$foot[] = sprintf( _n( '%s more is marked as invoiced in the billing system, which does not say here which invoice it is.', '%s more are marked as invoiced in the billing system, which does not say here which invoices they are.', count( $by['marked'] ), 'zorderz' ), self::n( count( $by['marked'] ) ) );
		}
		if ( $hidden > 0 && ( $fine || $by['none'] || $by['gone'] || $by['no_estimate'] || $by['unknown'] ) ) {
			/* translators: %s: a number */
			$foot[] = sprintf( _n( '%s more is on work whose billing is shown only to the people on it.', '%s more are on work whose billing is shown only to the people on it.', $hidden, 'zorderz' ), self::n( $hidden ) );
		}
		if ( 'deleted' === $o['kind'] && ! $o['company'] ) {
			$foot[] = __( 'Deleted invoices of every estimate are shown to the company view only; this covers your finished jobs.', 'zorderz' );
		} elseif ( $o['company'] && ! $o['fresh'] && '' !== (string) ( $r['as_of'] ?? '' ) ) {
			$foot[] = __( 'Deleted invoices of other estimates are left out until the billing copy is up to date.', 'zorderz' );
		} elseif ( $o['company'] && $o['fresh'] && ! $other ) {
			$foot[] = __( 'No other estimate\'s invoice was found deleted.', 'zorderz' );
		}
		$at = strtotime( (string) ( $r['as_of'] ?? '' ) . ' UTC' );
		if ( '' !== (string) ( $r['as_of'] ?? '' ) && $at ) {
			/* translators: %s: how long ago, such as "20 minutes" */
			$foot[] = sprintf( __( 'From this site\'s copy of the billing system, read %s ago.', 'zorderz' ), self::ago( max( 0, (int) $o['now'] - $at ) ) );
		}
		if ( $o['ignored'] ) {
			/* translators: %s: what the question named, such as "a time" */
			$foot[] = sprintf( __( 'It is not narrowed by %s.', 'zorderz' ), implode( ', ', $o['ignored'] ) );
		}
		if ( '' !== ( $visited['say'] ?? 'calendar' ) || 'jobs' !== $o['kind'] ) {
			$foot[] = 'who' === ( $visited['say'] ?? '' ) && 'jobs' === $o['kind']
				? __( 'Work that was never marked done in Jobs is not here: accepted estimates are listed for the company view and for the salesperson on them.', 'zorderz' )
				: __( 'Work that was never marked done in Jobs is not here: ask which accepted estimates were never invoiced.', 'zorderz' );
		} else {
			/* translators: %s: a number of months */
			$foot[] = sprintf( __( 'Also checked against the calendar, as far as you can see it: accepted estimates of the last %s months whose customer was not invoiced since.', 'zorderz' ), self::n( self::DEFAULT_MONTHS ) );
			if ( ! empty( $visited['cut'] ) ) {
				$foot[] = __( 'Only the newest appointments were read, so an older visit may be missing.', 'zorderz' );
			}
		}
		$out[]  = '';
		$out[]  = '_' . implode( ' ', $foot ) . '_';
		return trim( implode( "\n", $out ) );
	}

	/** 'visited Mar 4, 2026 (Deliver lamps), found by the address, and 2 more visits' */
	private static function visit_words( array $x ): string {
		$v     = $x['visit'];
		$title = self::clean( $v['title'] ?? '' );
		$title = mb_strlen( $title ) > 60 ? mb_substr( $title, 0, 59 ) . '…' : $title;
		/* translators: %s: a day */
		$out  = sprintf( __( 'visited %s', 'zorderz' ), self::day( (string) $v['day'] ) ) . ( '' !== $title ? ' (' . $title . ')' : '' );
		$out .= ', ' . ( 'address' === ( $v['why'] ?? '' ) ? __( 'found by the address', 'zorderz' ) : __( 'found by the name', 'zorderz' ) );
		$n    = (int) ( $v['count'] ?? 1 ) - 1;
		/* translators: %s: a number */
		return $out . ( $n > 0 ? ', ' . sprintf( _n( '%s more visit', '%s more visits', $n, 'zorderz' ), self::n( $n ) ) : '' );
	}

	/** One finished job's line. */
	private static function job_line( array $g, string $tail, int $now ): string {
		$name = self::clean( $g['customer'] ?? '' );
		$bits = array( '**' . ( '' !== $name ? $name : __( 'Unnamed customer', 'zorderz' ) ) . '**' );
		if ( '' !== self::clean( $g['code'] ?? '' ) ) {
			$bits[] = self::clean( $g['code'] );
		}
		$kinds = array_filter( array_map( array( __CLASS__, 'clean' ), (array) ( $g['kinds'] ?? array() ) ), 'strlen' );
		if ( $kinds ) {
			$bits[] = implode( ', ', $kinds );
		}
		$t = '' !== (string) ( $g['done'] ?? '' ) ? strtotime( (string) $g['done'] . ' UTC' ) : false;
		if ( $t ) {
			/* translators: %s: a day */
			$bits[] = sprintf( __( 'done %s', 'zorderz' ), self::day( function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', $t ) : gmdate( 'Y-m-d', $t ) ) );
		}
		if ( '' !== $tail ) {
			$bits[] = $tail;
		}
		$open = (int) ( $g['open_parts'] ?? 0 );
		if ( $open > 0 ) {
			/* translators: %s: a number */
			$bits[] = sprintf( _n( '%s more part not done yet', '%s more parts not done yet', $open, 'zorderz' ), self::n( $open ) );
		}
		return '- ' . implode( ' · ', $bits );
	}

	/** "20 minutes", "3 hours", "2 days". */
	private static function ago( int $s ): string {
		if ( $s < 7200 ) {
			$n = max( 1, (int) round( $s / 60 ) );
			/* translators: %s: a number */
			return sprintf( _n( '%s minute', '%s minutes', $n, 'zorderz' ), self::n( $n ) );
		}
		if ( $s < 172800 ) {
			$n = (int) round( $s / 3600 );
			/* translators: %s: a number */
			return sprintf( _n( '%s hour', '%s hours', $n, 'zorderz' ), self::n( $n ) );
		}
		$n = (int) round( $s / 86400 );
		/* translators: %s: a number */
		return sprintf( _n( '%s day', '%s days', $n, 'zorderz' ), self::n( $n ) );
	}
}
