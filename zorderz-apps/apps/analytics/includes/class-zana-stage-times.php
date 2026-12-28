<?php
/**
 * ZANA_Stage_Times — how long the steps from an estimate to its payment take: estimate made, accepted, invoiced, paid.
 * "How long does it take from estimate to payment?", "Average days to close this year vs last year". Counted from the
 * ledger's copy of the billing system; no model.
 *
 *   made_accepted      the estimate's date to the day it was accepted
 *   accepted_invoiced  that day to the date of the first invoice made from it
 *   invoiced_paid      an invoice's date to the day it was paid in full
 *   accepted_paid      the day it was accepted to the day the last invoice made from it was paid in full
 *   made_paid          the estimate's date to that same day
 *
 * Each step is measured on its own documents, so the steps do not add up to one another. A step counts in the period in
 * which it began. A step that ends before it begins (a date typed later) is left out. Drafts and deleted documents never
 * count. The billing system keeps no day on which the work was done: the answer says so.
 *
 * Who: company rights (ZANA_Ledger_Access). When: once the copy holds the days an estimate was accepted and which invoice
 * was made from it (ZANA_Ledger::STAGES); until then the answer is that they are still being read.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Stage_Times extends ZANA_Ledger_Answers {

	const STEPS = array( 'made_accepted', 'accepted_invoiced', 'invoiced_paid', 'accepted_paid', 'made_paid' );

	/** Injected in tests: { estimates: [ { id, made, accepted } ], invoices: [ { estimate_id, issued, paid } ] }; bool: is the copy complete with them? */
	public static $docs = null;
	public static $held = null;

	public static function init(): void {
		add_filter( 'zana_quick_routes', array( __CLASS__, 'quick_routes' ) );
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 17, 4 );
	}

	public static function quick_routes( $routes ) {
		$routes   = is_array( $routes ) ? $routes : array();
		$routes[] = function ( $q, $uid ) {
			$a = ZANA_Stage_Times::route( (string) $q, (int) $uid );
			return null === $a ? null : array( 'ledger', $a );
		};
		return $routes;
	}

	public static function label( string $step ): string {
		$l = array(
			'made_accepted'     => __( 'Estimate made to accepted', 'zorderz' ),
			'accepted_invoiced' => __( 'Accepted to invoiced', 'zorderz' ),
			'invoiced_paid'     => __( 'Invoiced to paid in full', 'zorderz' ),
			'accepted_paid'     => __( 'Accepted to paid in full', 'zorderz' ),
			'made_paid'         => __( 'Estimate made to paid in full', 'zorderz' ),
		);
		return $l[ $step ] ?? $step;
	}

	/* ─────────────────────────── the question ─────────────────────────── */

	/** Does a question ask how long the steps take? */
	public static function asks( string $question ): bool {
		$q    = self::norm( $question );
		$from = '(?:estimates?|quotes?|bids?|proposals?|invoices?|accept\w*|sign(?:ed|ing))';
		$to   = '(?:invoic\w*|payments?|paid|pay\w*|clos\w*|accept\w*|sign\w*)';
		$sets = array(
			'\b(?:cycle[- ]*times?|sales[- ]+cycles?|pipeline[- ]+(?:velocity|speed|duration))\b',
			'\b(?:days?|time)[- ]+to[- ]+(?:close|convert|accept\w*|invoice)\b|\bconversion[- ]+(?:time|speed|lag)\b',
			'\bhow (?:long|fast|quickly)\b.{0,60}\b(?:estimates?|quotes?|bids?|proposals?|accept\w*|convert\w*|clos(?:e|ed|ing)|invoic\w*)\b',
			'\b(?:time|days?|weeks?|turn[- ]?around(?: time)?|lag|gap|delay) (?:it takes )?(?:from|between) (?:(?:an?|the|our|sending|getting|issuing|writing|giving) ){0,2}' . $from . '\b.{0,40}?\b(?:to|and|until|till) (?:(?:an?|the|our|getting|being|final|first) ){0,2}' . $to . '\b',
			'\bwhen (?:do|does|did)\b.{0,40}?\b(?:estimates?|quotes?|bids?|proposals?) (?:turn|convert|become|get (?:invoiced|accepted|signed|paid|closed))\b',
			'\b(?:average|avg|mean|median|typical) (?:number of )?(?:days?|weeks?|time) (?:it takes )?(?:to|until|till|before) (?:(?:an?|the|we|they|customers?|clients?) )?(?:clos\w*|convert\w*|accept\w*|invoic\w*|sign\w*|win)\b',
		);
		return (bool) preg_match( '/' . implode( '|', $sets ) . '/', $q );
	}

	/** A question for the reader of dates: "days from estimate to payment" is a length of time there, no dates. */
	private static function for_dates( string $q ): string {
		return trim( (string) preg_replace( '/\b(?:(?:how many|number of) )?(?:days?|weeks?|months?)\b(?= (?:it takes|from|to|between|until|till|before)\b)/', ' ', self::norm( $q ) ) );
	}

	/** Is the whole question that, with nothing else in it: { periods, by_year } or null. */
	public static function detect( string $question ): ?array {
		if ( strlen( $question ) > 240 || ! self::asks( $question ) ) {
			return null;
		}
		$rest = ' ' . self::for_dates( $question ) . ' ';
		$year = (bool) self::cut( $rest, '/\b(?:by|per|each|every) year\b|\byear by year\b|\b(?:over|across) the years\b|\byearly\b/' );
		$ps   = self::periods_named( trim( $rest ) );
		if ( null === $ps || ( ! $ps && self::says_when( trim( $rest ) ) ) ) {
			return null;
		}
		self::compare_cut( $rest );
		$rest = self::strip_period_words( $rest );
		$rest = (string) preg_replace( '/\b(?:how|long|fast|quickly|soon|many|does|do|did|is|are|was|were|has|have|it|that|this|take|takes|took|taking|from|to|the|an?|of|for|in|on|and|until|till|before|between|after|on|average|avg|mean|median|typical(?:ly)?|usual(?:ly)?|number|days?|weeks?|months?|time|times|cycle|cycles|sales|pipeline|velocity|speed|duration|lag|gap|delay|turn-?around|conversion|steps?|stages?|estimates?|quotes?|bids?|proposals?|invoices?|invoiced|invoicing|accept|accepts|accepted|accepting|acceptance|sign|signed|signing|close|closes|closed|closing|convert|converts|converted|converting|turn|turns|turned|into|become|becomes|get|gets|getting|got|be|being|pay|pays|paying|paid|payments?|full|customers?|clients?|they|them|we|us|our|when|what|what\'s|whats|show|tell|me|give|please|make|making|made|send|sending|sent|vs|versus|compared?|with|than|first|final|an)\b/', ' ', $rest );
		if ( '' !== trim( (string) preg_replace( '/[\s,.\'-]+/', '', $rest ) ) ) {
			return null;   // a person, a town, the work itself: not all of it is this reader's
		}
		return array( 'periods' => array_slice( $ps, 0, 2 ), 'by_year' => $year );
	}

	/* ─────────────────────────── the figures ─────────────────────────── */

	/** Does the copy hold the days every step needs? */
	private static function held(): bool {
		if ( null !== self::$held ) {
			return (bool) self::$held;
		}
		$c = ZANA_Ledger::coverage();
		return ! empty( $c['invoices']['stages'] ) && ! empty( $c['estimates']['stages'] );
	}

	private static function docs(): array {
		if ( is_callable( self::$docs ) ) {
			return (array) call_user_func( self::$docs );
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL -- the ledger's own fixed table names; no value from anywhere.
		$e = $wpdb->get_results( 'SELECT estimate_id AS id, est_date AS made, accepted_date AS accepted FROM ' . ZANA_Ledger_Store::table( 'estimates' ) . " WHERE vis_state <> 1 AND status_label <> 'draft' AND est_date IS NOT NULL", ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		$i = $wpdb->get_results( 'SELECT estimate_id, inv_date AS issued, CASE WHEN outstanding <= 0.004 THEN paid_date END AS paid FROM ' . ZANA_Ledger_Store::table( 'invoices' ) . ' WHERE vis_state <> 1 AND status <> 0 AND amount > 0 AND inv_date IS NOT NULL', ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		// phpcs:enable WordPress.DB.PreparedSQL
		return array( 'estimates' => is_array( $e ) ? $e : array(), 'invoices' => is_array( $i ) ? $i : array() );
	}

	/** Every step on file: step => [ [ the day it began, how many days ] ]. */
	public static function steps(): array {
		$docs = self::docs();
		$day  = function ( $v ): string { return preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) $v ) && 0 !== strpos( (string) $v, '0000' ) ? substr( (string) $v, 0, 10 ) : ''; };
		$out  = array_fill_keys( self::STEPS, array() );
		$add  = function ( string $step, string $a, string $b ) use ( &$out ) {
			if ( '' !== $a && '' !== $b && $b >= $a ) {
				$out[ $step ][] = array( $a, (int) round( ( strtotime( $b . ' 12:00:00 UTC' ) - strtotime( $a . ' 12:00:00 UTC' ) ) / 86400 ) );
			}
		};
		$of = array();   // estimate => { issued: its first invoice's date, paid: the day the last one was paid, '' while one is open }
		foreach ( $docs['invoices'] as $i ) {
			$a = $day( $i['issued'] ?? '' );
			$b = $day( $i['paid'] ?? '' );
			$add( 'invoiced_paid', $a, $b );
			$e = (int) ( $i['estimate_id'] ?? 0 );
			if ( $e <= 0 || '' === $a ) {
				continue;
			}
			$h        = $of[ $e ] ?? array( 'issued' => $a, 'paid' => $b );
			$of[ $e ] = array( 'issued' => min( $h['issued'], $a ), 'paid' => '' === $h['paid'] || '' === $b ? '' : max( $h['paid'], $b ) );
		}
		foreach ( $docs['estimates'] as $e ) {
			$made = $day( $e['made'] ?? '' );
			$acc  = $day( $e['accepted'] ?? '' );
			$i    = $of[ (int) ( $e['id'] ?? 0 ) ] ?? array( 'issued' => '', 'paid' => '' );
			$add( 'made_accepted', $made, $acc );
			$add( 'accepted_invoiced', $acc, $i['issued'] );
			$add( 'accepted_paid', $acc, $i['paid'] );
			$add( 'made_paid', $made, $i['paid'] );
		}
		return $out;
	}

	/** One period's figures: step => { n, avg, median }. $p null: every document. */
	public static function in_period( array $steps, $p ): array {
		$out = array();
		foreach ( $steps as $k => $rows ) {
			$d         = array_column( null === $p ? $rows : array_filter( $rows, function ( $r ) use ( $p ) { return $r[0] >= $p[0] && $r[0] <= $p[1]; } ), 1 );
			$out[ $k ] = array( 'n' => count( $d ), 'avg' => ZANA_Ledger_Figures::avg( $d ), 'median' => ZANA_Ledger_Figures::median( $d ) );
		}
		return $out;
	}

	private static function days( $v ): string {
		if ( null === $v ) {
			return 'none';
		}
		$v = round( (float) $v, 1 );
		return ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $v, floor( $v ) === $v ? 0 : 1 ) : (string) $v ) . ( 1.0 === $v ? ' day' : ' days' );
	}

	/** The answer, or null (not such a question, or not for this person). */
	public static function route( string $question, int $uid ): ?string {
		$f = self::detect( $question );
		if ( null === $f || ! ZANA_Ledger_Access::may( ZANA_Ledger_Access::context( $uid ), 'company' ) || ! self::ready() ) {
			return null;
		}
		if ( ! self::held() ) {
			return __( 'The days on which estimates were accepted are still being read from the billing system. Ask again in a few hours.', 'zorderz' );
		}
		$steps = self::steps();
		if ( $f['by_year'] ) {
			return self::with_note( array_merge( array( '**From estimate to payment · by year**' ), self::years( $steps ) ) );
		}
		$today = ZANA_Ledger_Periods::today();
		$ps    = $f['periods'] ? $f['periods'] : array( array( ZANA_Ledger_Periods::back( $today, 12 ), $today, 'the last 12 months' ) );
		$a     = self::in_period( $steps, $ps[0] );
		$out   = array( '**From estimate to payment · ' . self::when( $ps[0] ) . ( isset( $ps[1] ) ? ' vs ' . self::when( $ps[1] ) : '' ) . '**', '' );
		if ( isset( $ps[1] ) ) {
			$b     = self::in_period( $steps, $ps[1] );
			$out[] = '| Step, on average | ' . self::cell( self::when( $ps[0] ) ) . ' | ' . self::cell( self::when( $ps[1] ) ) . ' |';
			$out[] = '|---|---:|---:|';
			foreach ( self::STEPS as $s ) {
				$out[] = '| ' . self::label( $s ) . ' | ' . self::days( $a[ $s ]['avg'] ) . ' (' . self::n( $a[ $s ]['n'] ) . ') | ' . self::days( $b[ $s ]['avg'] ) . ' (' . self::n( $b[ $s ]['n'] ) . ') |';
			}
			$out[] = '';
			$out[] = '_In brackets: how many documents._';
			return self::with_note( $out );
		}
		$out[] = '| Step | Average | Median | Documents |';
		$out[] = '|---|---:|---:|---:|';
		foreach ( self::STEPS as $s ) {
			$out[] = '| ' . self::label( $s ) . ' | ' . self::days( $a[ $s ]['avg'] ) . ' | ' . self::days( $a[ $s ]['median'] ) . ' | ' . self::n( $a[ $s ]['n'] ) . ' |';
		}
		return self::with_note( $out );
	}

	/** A table of each year's averages, the newest first. */
	private static function years( array $steps ): array {
		$y = array();
		foreach ( $steps as $rows ) {
			foreach ( $rows as $r ) {
				$y[ substr( $r[0], 0, 4 ) ] = true;
			}
		}
		krsort( $y );
		$out = array( '', '| Year | ' . implode( ' | ', array_map( array( __CLASS__, 'label' ), self::STEPS ) ) . ' |', '|---' . str_repeat( '|---:', count( self::STEPS ) ) . '|' );
		foreach ( array_slice( array_keys( $y ), 0, 8 ) as $year ) {
			$f     = self::in_period( $steps, array( $year . '-01-01', $year . '-12-31', '' ) );
			$out[] = '| ' . $year . ' | ' . implode( ' | ', array_map( function ( $s ) use ( $f ) { return self::days( $f[ $s ]['avg'] ) . ( $f[ $s ]['n'] ? ' (' . self::n( $f[ $s ]['n'] ) . ')' : '' ); }, self::STEPS ) ) . ' |';
		}
		return $out;
	}

	private static function with_note( array $out ): string {
		$t     = self::synced_text();
		$out[] = '';
		$out[] = '_' . self::MARK . ( '' !== $t ? ' (' . $t . ')' : '' ) . '. Each step counts by the day it began, on its own documents, so the steps do not add up. The billing system keeps no day on which the work was done._';
		return trim( implode( "\n", $out ) );
	}

	/* ─────────────────────────── the same figures, for the model ─────────────────────────── */

	/** The chat's data seam: a question that is about these days and more. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data    = is_array( $data ) ? $data : array();
		$context = is_array( $context ) ? $context : array();
		if ( ! empty( $context['signals']['web'] ) || strlen( (string) $message ) > 1000 || ! self::asks( (string) $message ) ) {
			return $data;
		}
		try {
			if ( ! ZANA_Ledger_Access::may( ZANA_Ledger_Access::context( (int) $user_id ), 'company' ) || ! self::ready() ) {
				return $data;
			}
			$out = array( '=== DAYS FROM ESTIMATE TO PAYMENT ===' );
			if ( ! self::held() ) {
				$out[] = 'Not known yet: the days on which estimates were accepted are still being read from the billing system. Say so; never estimate them.';
			} else {
				$steps = self::steps();
				foreach ( array_merge( array_slice( (array) self::periods_named( self::for_dates( (string) $message ) ), 0, 2 ), array( null ) ) as $p ) {
					$out[] = null === $p ? 'Every document on file:' : $p[0] . ' to ' . $p[1] . ':';
					foreach ( self::in_period( $steps, $p ) as $s => $f ) {
						$out[] = '- ' . self::label( $s ) . ': average ' . self::days( $f['avg'] ) . ', median ' . self::days( $f['median'] ) . ', ' . (int) $f['n'] . ' documents';
					}
				}
				$out   = array_merge( $out, array( '', 'Averages by year:' ), self::years( $steps ) );
				$out[] = '';
				$out[] = 'Each step counts by the day it began, on its own documents: never add the steps up. The billing system keeps no day on which the work was done or installed: when that is asked, say so.';
			}
			$out[] = '=== END OF DAYS FROM ESTIMATE TO PAYMENT ===';
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the days from estimate to payment failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return $data;
		}
		$data['text']    = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . implode( "\n", $out ) );
		$data['records'] = true;
		return $data;
	}
}
