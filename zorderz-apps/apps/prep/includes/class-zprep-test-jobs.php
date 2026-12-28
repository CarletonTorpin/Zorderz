<?php
/**
 * ZPREP_Test_Jobs — a customer's job that is really a test is left out of the shop's sight.
 *
 * An administrator can mark a Project as a test for one Privacy View account (the Jobs app keeps that mark). If its CRM
 * lead, or an estimate billing holds for it, reaches Prep's queue, the job is a test there too: "the two" who may see it
 * are that account and its administrator (ZPREP_Privacy_View::sees_account()). For everyone else Prep leaves it out of the
 * list, the count and the search, and refuses its notes, plan, cut state and field measurements. For the two it is marked;
 * it is planned without the shop's leftover stock, logs no offcuts, is counted in no usage, can be given only to them,
 * and is never sent to the CRM.
 *
 * Prep decides nothing itself: it asks Jobs (Zjob_Project_PV_Test::tests_for_keys()) about the job's CRM lead and about the
 * billing estimate behind it, by that estimate's own id. A document's NUMBER is a weak sign, for a real job may carry the
 * same one. It is asked about only where billing answered and knows no id for it: a card or a search result is then left out
 * on Jobs' word. A job is never REFUSED for its number (of_number()). Without Jobs, or when Jobs cannot tell, every job is an
 * ordinary one.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zprep-projects.php'; // a job that only the Jobs app has goes by its Project

class ZPREP_Test_Jobs {

	/** Jobs answers at most this many of a kind in one question. */
	const ASK_MAX = 500;

	/** @var callable|null asked in place of Jobs (the suites). */
	public static $jobs = null;
	/** @var callable|null billing's two lists in place of ZPREP_Billing's (the suites): documents()'s answer. */
	public static $billing = null;
	/** What Jobs is asked about: CRM leads, billing estimates by their id, billing estimates by their number. */
	const NOTHING = array( 'lead' => array(), 'fb_id' => array(), 'fb_num' => array() );
	/** @var array<string,array<string,int>> this request's answers: kind => value => the account's id, or 0. */
	private static $known = self::NOTHING;
	/** @var bool a question failed in this request: it is not asked again. */
	private static $failed = false;

	public static function flush(): void {
		self::$known  = self::NOTHING;
		self::$failed = false;
	}

	/** Jobs' own answer to "whose test is this?", or null when there is no Jobs that can say. */
	private static function jobs(): ?callable {
		$ask = null !== self::$jobs ? self::$jobs : array( 'Zjob_Project_PV_Test', 'tests_for_keys' );
		return is_array( $ask ) && ( ! class_exists( $ask[0] ) || ! method_exists( $ask[0], $ask[1] ) ) ? null : $ask;
	}

	/** Can Jobs say? No: it is not on this site, or a question of this request failed. Then 0 is no answer. */
	public static function can_tell(): bool {
		return ! self::$failed && null !== self::jobs();
	}

	/**
	 * Whose test each of these is: [ 'lead' => [ id => account or 0 ], 'fb_id' => [ ... ], 'fb_num' => [ ... ] ]. Whole
	 * numbers only. What cannot be told is 0, an ordinary job; a failure is said in the log once a request.
	 */
	public static function owners( array $leads, array $billing = array(), array $numbers = array() ): array {
		$out = self::NOTHING;
		$ask = self::NOTHING;
		foreach ( array( 'lead' => $leads, 'fb_id' => $billing, 'fb_num' => $numbers ) as $kind => $list ) {
			foreach ( $list as $v ) {
				$v = is_scalar( $v ) ? trim( (string) $v ) : '';
				if ( 'fb_num' === $kind && ! ctype_digit( $v ) ? $v !== ZDZ_Doc_Number::bare( $v ) || '' === $v : ! preg_match( '/\A(?=\d*[1-9])\d{1,20}\z/', $v ) ) {
					continue;
				}
				$out[ $kind ][ $v ] = 0;
				if ( ! isset( self::$known[ $kind ][ $v ] ) ) {
					$ask[ $kind ][ $v ] = $v;
				}
			}
		}
		$n    = max( array_map( 'count', $ask ) );
		$jobs = ! self::$failed && $n > 0 ? self::jobs() : null;
		if ( null !== $jobs ) {
			try {
				for ( $at = 0; $at < $n; $at += self::ASK_MAX ) {
					$some = array_map( static function ( array $list ) use ( $at ): array { return array_values( array_slice( $list, $at, self::ASK_MAX ) ); }, $ask );
					$said = call_user_func( $jobs, $some );
					foreach ( $some as $kind => $list ) {
						foreach ( $list as $v ) {
							self::$known[ $kind ][ $v ] = max( 0, (int) ( $said[ $kind ][ $v ] ?? 0 ) );
						}
					}
				}
			} catch ( \Throwable $e ) {
				self::$failed = true;
				error_log( 'Prep [test jobs] Jobs could not say which jobs are tests: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the class of the error only.
			}
		}
		foreach ( $out as $kind => $list ) {
			foreach ( array_keys( $list ) as $v ) {
				$out[ $kind ][ (string) $v ] = self::$known[ $kind ][ (string) $v ] ?? 0;
			}
		}
		return $out;
	}

	/** Is either of these, a CRM lead or a billing estimate, a test's? */
	public static function is_test( int $lead_id, string $estimate_id ): bool {
		$whose = self::owners( array( $lead_id ), array( $estimate_id ) );
		return array_sum( $whose['lead'] ) + array_sum( $whose['fb_id'] ) > 0;
	}

	/**
	 * Whose test a job is, by its lead or its key ("lead:<id>", "est:<number>", or the number alone, as the page sends it;
	 * "inv:<number>" by the estimate that invoice was made from). A job that goes by its Project is refused by Jobs itself to
	 * whoever may not see it (ZPREP_Projects::may_open()), and here it is asked about by the estimate Jobs has for it.
	 */
	public static function of_job( int $lead_id, string $job_key ): int {
		$job_key = trim( $job_key );
		$lead    = $lead_id > 0 ? $lead_id : ( preg_match( '/\Alead:(\d+)\z/', $job_key, $m ) ? (int) $m[1] : 0 );
		$number  = preg_match( ZPREP_Projects::BY_NUMBER, $job_key, $m ) ? $m[1] : '';
		$whose   = self::owners( array( $lead ), array(), array( $number ) );
		$pv      = $whose['lead'][ (string) $lead ] ?? 0;
		if ( 0 === $pv && null !== self::jobs() ) {
			if ( preg_match( '/\Ainv:(' . ZDZ_Doc_Number::PART . ')\z/u', $job_key, $m ) ) {
				$id = (string) ( self::documents( true )['invoices'][ $m[1] ] ?? '' );
				return self::owners( array(), array( $id ) )['fb_id'][ $id ] ?? 0;
			}
			if ( '' !== ZPREP_Projects::id_of( $job_key ) ) {
				return ZPREP_Projects::test_of( ZPREP_Projects::id_of( $job_key ) );
			}
		}
		return 0 === $pv && ( $whose['fb_num'][ $number ] ?? 0 ) > 0 ? self::of_number( $number, $lead > 0 ) : $pv;
	}

	/**
	 * Whose test the job under a number is that Jobs says a test has. The number alone never decides: billing's lists are
	 * read, and the estimate found there is asked about by its own id. With no CRM lead the number may be an invoice's, which
	 * counts by the estimate it was made from. A number the lists do not hold, or a list that did not answer or left some
	 * out: an ordinary job.
	 */
	private static function of_number( string $number, bool $has_lead ): int {
		$docs = self::documents( ! $has_lead );
		$id   = (string) ( ! $has_lead && isset( $docs['invoices'][ $number ] ) ? $docs['invoices'][ $number ] : ( $docs['estimates'][ $number ] ?? '' ) );
		return self::owners( array(), array( $id ) )['fb_id'][ $id ] ?? 0;
	}

	/**
	 * Billing's documents by number, as the queue reads them (each list is kept a minute): { estimates: number => id,
	 * invoices: number => the id of the estimate it was made from }, or null when billing did not answer, or when $invoices
	 * are asked for and there are more than one read holds.
	 */
	private static function documents( bool $invoices ): ?array {
		if ( null !== self::$billing ) {
			return call_user_func( self::$billing, $invoices );
		}
		$b = new ZPREP_Billing();
		if ( ! $b->is_ready() ) {
			return null;
		}
		$est = $b->list_approved_queue_estimates( ZPREP_Match_Desk::lookback_days() );
		$inv = $invoices ? $b->list_recent_queue_invoices() : array();
		if ( ! ZPREP_Billing::lists_answered() || ( $invoices && ZPREP_Billing::invoices_cut_short() ) ) {
			return null;
		}
		return array( 'estimates' => self::ids( $est ), 'invoices' => array_column( $inv, 'estimateid', 'invoice_number' ) );
	}

	/** number => id of a list of approved estimates: one without either is left out, and of two with one number the first counts. PURE. */
	private static function ids( array $estimates ): array {
		$out = array();
		foreach ( $estimates as $e ) {
			$n  = trim( (string) ( $e['estimate_number'] ?? '' ) );
			$id = trim( (string) ( $e['estimate_id'] ?? '' ) );
			if ( '' !== $n && '' !== $id ) {
				$out += array( $n => $id );
			}
		}
		return $out;
	}

	/**
	 * The number a job's own records (its cut state, its field measurements) go by. A test with a CRM lead goes by its lead
	 * alone: the number of a real job's invoice can be a test estimate's too, and no real job may take up a test's marks.
	 */
	public static function book( int $lead_id, string $source_job ): string {
		return $lead_id > 0 && 0 !== strpos( trim( $source_job ), 'remake:' ) && self::of_job( $lead_id, $source_job ) > 0 ? '' : $source_job;
	}

	/** May $uid work this job? A test's only for the two; any other job: this rule says nothing. */
	public static function open_to( int $uid, int $lead_id, string $job_key ): bool {
		$pv = self::of_job( $lead_id, $job_key );
		return 0 === $pv || ZPREP_Privacy_View::sees_account( $pv, $uid );
	}

	/**
	 * $items without the tests $uid may not see; one that stays is marked 'test' => true when $mark.
	 *
	 * @param callable $keys item => [ its CRM lead id or 0, the billing id it came from or '', its number or '' (only for an
	 *                       item whose id nobody knows) ].
	 * @param int      $left_out how many were left out.
	 */
	public static function keep( array $items, callable $keys, int $uid, bool $mark, int &$left_out ): array {
		$left_out = 0;
		$of       = array();
		foreach ( $items as $i => $item ) {
			$of[ $i ] = is_array( $item ) ? $keys( $item ) : array( 0, '', '' );
		}
		$whose = self::owners( array_column( $of, 0 ), array_column( $of, 1 ), array_column( $of, 2 ) );
		$out   = array();
		foreach ( $items as $i => $item ) {
			$pv = max( $whose['lead'][ (string) $of[ $i ][0] ] ?? 0, $whose['fb_id'][ (string) $of[ $i ][1] ] ?? 0, $whose['fb_num'][ (string) $of[ $i ][2] ] ?? 0 );
			if ( $pv > 0 && ! ZPREP_Privacy_View::sees_account( $pv, $uid ) ) {
				++$left_out;
				continue;
			}
			$out[] = $pv > 0 && $mark ? $item + array( 'test' => true ) : $item;
		}
		return $out;
	}

	/**
	 * The queue's customer cards for $uid, before any date is looked up. A card is asked about by its lead, and by the estimate
	 * its invoice was made from or the approved estimate its number names. A number no approved estimate has is asked about
	 * itself, unless billing did not answer: a real estimate's id would then be missing too. An invoice's never is.
	 *
	 * @param array[]|null $approved the approved estimates this build read, or null.
	 */
	public static function cards( array $jobs, ?array $approved, int $uid, int &$left_out ): array {
		$ids      = self::ids( (array) $approved );
		$answered = null !== $approved && ZPREP_Billing::lists_answered();
		return self::keep( $jobs, static function ( array $j ) use ( $ids, $answered ): array {
			$lead = (int) ( $j['lead_id'] ?? 0 );
			if ( 'invoice' === ( $j['billing_source'] ?? '' ) ) {
				return array( $lead, (string) ( $j['billing_estimateid'] ?? '' ), '' );
			}
			$n = trim( (string) ( $j['estimate_number'] ?? '' ) );
			return array( $lead, $ids[ $n ] ?? '', $answered && ! isset( $ids[ $n ] ) ? $n : '' );
		}, $uid, true, $left_out );
	}

	/** CRM leads a search found, for $uid: each by its lead and by the estimate number its notes name, as its card is. */
	public static function leads( array $leads, int $uid, int &$left_out ): array {
		$number = static function ( array $l ): string { return trim( (string) ( $l['meta']['estimate_number'] ?? '' ) ); };
		$items  = array_filter( $leads, 'is_array' );
		$named  = array_filter( self::owners( array_column( $items, 'id' ), array(), array_map( $number, $items ) )['fb_num'] );
		$docs   = $named ? self::documents( false ) : null; // billing's list is read only when Jobs named one of the numbers
		return self::keep( $leads, static function ( array $l ) use ( $number, $named, $docs ): array {
			$n    = $number( $l );
			$n    = isset( $named[ $n ] ) && null !== $docs ? $n : '';
			$from = (string) ( $docs['estimates'][ $n ] ?? '' );
			return array( (int) ( $l['id'] ?? 0 ), $from, '' === $from ? $n : '' );
		}, $uid, false, $left_out );
	}

	/** Billing estimates a search found, for $uid. */
	public static function estimates( array $found, int $uid, int &$left_out ): array {
		return self::keep( $found, static function ( array $m ): array { return array( 0, (string) ( $m['id'] ?? '' ), '' ); }, $uid, false, $left_out );
	}

	/** Why a test job is not finished in the CRM. */
	public static function not_to_crm(): string {
		return __( 'A test job is not sent to the CRM.', 'zorderz' );
	}
}
