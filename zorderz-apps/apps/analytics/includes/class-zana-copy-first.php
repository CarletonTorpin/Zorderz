<?php
/**
 * ZANA_Copy_First — the chat reads the site's own hourly copy of the billing system (the stored-data ledger) before it
 * asks the billing system, and says how far that copy reaches.
 *
 *   route()         a question one of the ledger's readers takes whole ("sales last month", "leads by source this year",
 *                   "which invoices are overdue") is answered from the copy; no model is asked.
 *   data_context()  any other question that names a date range gets that range's invoices and estimates, added up by the
 *                   server, as a data block for the model (`zdz_analytics_data_context`, in front of the standing DATA
 *                   LEDGER block). A comparison gets both ranges; a short follow-up ("and by town?") keeps the range of
 *                   the question before it.
 *   why_not()       may the copy answer for this range and this person now? '' for yes, else one short reason.
 *
 * WHERE THE FIGURES COME FROM. The copy, whenever it can answer: loaded, caught up within three hours, reaching back to
 * the range's first day. When it cannot, the range is read from the billing system itself, within a few pages and
 * seconds, and turned into the copy's own rows, so both are added up by the same code and the same rules. A range of the
 * last days that runs to today is read live too, unless the copy has just caught up: that is where an hour matters. When
 * the live read is not possible either (a staging copy, no connection, too much to read now), the copy is used as far as
 * it goes and the block says how far that is, or it says that there are no figures; never a guess, never a zero for "not
 * read".
 *
 * WHILE THE BILLING SYSTEM CANNOT BE READ (ZANA_Billing_Down: it is asked first, and a failed read is remembered for a few
 * minutes) the copy stands in for it, up to STALE_MAX_S old: stale_why() is why_not() with only the copy's age set aside, so
 * who may ask, a copy still loading and a range it does not reach are refused as on any other day. The server prints how
 * old the figures are under the answer (ZANA_Copy_Age), so only a turn of the chat may have them, and never one about pay
 * (ZANA_Staff_Pay): that waits. The same holds whatever the reason a live read gave nothing for an old copy: a refusal, or a
 * range too long to read at once. A site whose billing system is no longer connected has nothing to wait for: its copy
 * answers at any age, with the line. A staging copy asks no provider and stays as it is.
 *
 * "Caught up" is the start of the last sync cycle that read every list to its end (ZANA_Ledger's caught_up_at), not the
 * time a pass last ran: source_line() says "complete up to", and that is what it means.
 *
 * WHO. The copy is the whole company's: company rights only (ZANA_Ledger_Access), never the shared device or Demo Mode.
 * An account in Privacy View gets the figures without the lists that name customers.
 *
 * The rules of a figure are the ledger's (ZANA_Ledger_Figures): a job is an invoice, by its date, at its full amount;
 * drafts, $0 and deleted ones left out, archived ones included. So the chat, the ask bar and the home screen agree to
 * the cent.
 *
 * Switch: the option `zana_copy_first`, on unless set to "off". Nothing is stored; a failed read logs its kind and
 * reason, never a customer's detail.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-billing-down.php';
require_once __DIR__ . '/class-zana-copy-age.php';
require_once __DIR__ . '/class-zana-staff-pay.php';

class ZANA_Copy_First {

	/** "off" keeps the chat from answering from the copy first; anything else, or nothing, is on. */
	const OPTION = 'zana_copy_first';

	/** A copy that has not caught up for this long is not used: three hours. */
	const FRESH_S = 10800;

	/** A range that begins within this many days and runs to today is read live, unless the copy caught up this recently. */
	const RECENT_DAYS    = 7;
	const RECENT_FRESH_S = 900;

	/** The oldest copy that may stand in while the billing system cannot be read: 14 days. */
	const STALE_MAX_S = 1209600;

	/** What the copy holds, by date. */
	const KINDS = array( 'invoices', 'estimates' );

	/** Every reason why_not() gives, in the order they are tried. */
	const REASONS = array( 'off', 'other', 'no window', 'viewer', 'not complete', 'not fresh', 'recent window', 'before the copy' );

	/** The reasons a live read can help with. */
	const LIVE_FOR = array( 'not complete', 'not fresh', 'recent window', 'before the copy', 'read failed' );

	/** Memory one row costs while a range is read and added up; half of what is left may be used. */
	const ROW_BYTES = 6000;

	/** One live read: pages of a list at most, and seconds for all of a turn's live reads together. */
	const LIVE_PAGES   = 5;
	const LIVE_SECONDS = 12;

	/** Groups a breakdown lists (the rest as one line), and the ones a question may name on top of them. */
	const TOP       = 12;
	const NAMED_MAX = 4;

	/** Words a follow-up has at most ("and by town?"). */
	const FOLLOW_UP_WORDS = 14;

	/** Characters of a question that is read for a range; a pasted text is not a question. */
	const QUESTION_MAX = 1200;

	/** Characters of all blocks of one turn. */
	const MAX_CHARS = 18000;

	/** What the model is told when a question about figures says a time that was not understood. */
	const DATES_UNREAD = '=== DATES ===' . "\n" . 'The question says something about time that the server could not read for certain, so this data holds no figures for exactly those dates. Never give a whole month\'s, quarter\'s or year\'s figure as theirs. Ask for a chart of those dates, or ask the person which dates they mean.' . "\n" . '=== END DATES ===';

	/** Injected in tests: the copy's coverage, how many rows a range holds, and how many this request has room for. */
	public static $coverage = null;
	public static $count    = null;
	public static $room     = null;

	private static $last_error = '';
	private static $live_until = null;   // this request's live reads must be done by then
	private static $live_down  = false;  // the last live read failed because the billing system could not be read
	private static $memo       = array();
	private static $how        = array();

	public static function init(): void {
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 15, 4 );
	}

	/** Forget what this request read (a new turn in the same process, and tests). */
	public static function reset(): void {
		self::$last_error = '';
		self::$live_until = null;
		self::$live_down  = false;
		self::$memo       = array();
		self::$how        = array();
		ZANA_Billing_Down::new_turn();
	}

	/* ─────────────────────────── the switch and the rule ─────────────────────────── */

	public static function enabled(): bool {
		return ! function_exists( 'get_option' ) || 'off' !== strtolower( trim( (string) get_option( self::OPTION, '' ) ) );
	}

	/** What the copy holds and how far it reaches (ZANA_Ledger::coverage()); array() when that cannot be read. */
	public static function coverage(): array {
		try {
			return (array) ( is_callable( self::$coverage ) ? call_user_func( self::$coverage ) : ZANA_Ledger::coverage() );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the ledger\'s coverage could not be read (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only, for whoever looks into it
			return array();
		}
	}

	/**
	 * May the copy answer for this range now? '' when it may; else the first of REASONS that applies.
	 *
	 * @param string $kind   'invoices' | 'estimates'
	 * @param mixed  $window array( from Y-m-d, to Y-m-d or '' for no end, label )
	 * @param array  $ctx    the reader's context (ZANA_Ledger_Access::context())
	 * @param array  $cov    coverage()
	 * @param int    $now    unix time
	 */
	public static function why_not( string $kind, $window, array $ctx, array $cov, int $now ): string {
		if ( ! self::enabled() ) {
			return 'off';
		}
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return 'other';
		}
		$from = is_array( $window ) ? self::ymd( $window[0] ?? '' ) : '';
		$to   = is_array( $window ) ? trim( (string) ( $window[1] ?? '' ) ) : '';
		if ( '' === $from || ( '' !== $to && '' === self::ymd( $to ) ) ) {
			return 'no window';
		}
		if ( ! ZANA_Ledger_Access::may( $ctx, 'company' ) ) {
			return 'viewer';
		}
		$c = is_array( $cov[ $kind ] ?? null ) ? $cov[ $kind ] : array();
		if ( empty( $c['complete'] ) || (int) ( $c['rows'] ?? 0 ) <= 0 ) {
			return 'not complete';
		}
		// fresh: caught up in time, the last pass did not fail, and no re-derive is half done (labels under two rule sets)
		$caught = self::utc( $c['caught_up_at'] ?? '' );
		if ( null === $caught || $now - $caught > self::FRESH_S || ! empty( $c['last_error'] ) || ! empty( $c['relabelling'] ) ) {
			return 'not fresh';
		}
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( ZANA_Ledger_Periods::tz() )->format( 'Y-m-d' );
		if ( ( '' === $to || $to >= $today ) && $from >= gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) - self::RECENT_DAYS * 86400 )
			&& $now - $caught > self::RECENT_FRESH_S ) {
			return 'recent window';
		}
		return self::reaches( $c, $from ) ? '' : 'before the copy';
	}

	/** Does a loaded copy hold everything from this day on? Its first year is the business's first when the walk ended there. */
	private static function reaches( array $c, string $from ): bool {
		$first = $c['loaded_from'] ?? null;
		if ( ! is_numeric( $first ) ) {
			return true;
		}
		$floor = (int) ( ZANA_Ledger_Rules::get()['history_from_year'] ?? 0 );
		// no first year in the rules: the walk went back until two years in a row held nothing, so there is nothing before it
		return $floor <= 0 || $from >= sprintf( '%04d-01-01', (int) $first );
	}

	/** The moment (UTC) up to which every change is in the copy of $kind, or ''. */
	public static function as_of( string $kind, array $cov ): string {
		$t = is_array( $cov[ $kind ] ?? null ) ? trim( (string) ( $cov[ $kind ]['caught_up_at'] ?? '' ) ) : '';
		return null !== self::utc( $t ) ? $t : '';
	}

	/** The moment up to which every change is in the copy of $kind, as unix time; null when it was never read to its end. */
	private static function reaches_to( string $kind, array $cov ): ?int {
		return self::utc( self::as_of( $kind, $cov ) );
	}

	/** Has the copy of $kind caught up in time (whatever a range of the last days asks)? The cheapest look at it: no table is read. */
	public static function fresh( string $kind, ?int $now = null ): bool {
		$c = self::coverage_of( $kind );
		$t = self::utc( $c['caught_up_at'] ?? '' );
		return null !== $t && ( $now ?? ZANA_Ledger_Periods::now() ) - $t <= self::FRESH_S;
	}

	/** Does the site hold a copy of $kind at all? */
	public static function kept( string $kind ): bool {
		return (int) ( self::coverage_of( $kind )['rows'] ?? 0 ) > 0;
	}

	/** Is the billing system not connected, and has the site kept an old copy of it? */
	public static function gone( string $kind = 'invoices' ): bool {
		return ZANA_Billing_Down::gone() && self::kept( $kind ) && ! self::fresh( $kind );
	}

	/** How far the copy of $kind reaches, as unix time; 0 when it was never read to its end. */
	public static function reached( string $kind ): int {
		return (int) self::reaches_to( $kind, array( $kind => self::coverage_of( $kind ) ) );
	}

	/** Did the hourly read of $kind fail the last time it ran? */
	public static function hourly_failed( string $kind ): bool {
		return ! empty( self::coverage_of( $kind )['last_error'] );
	}

	private static function coverage_of( string $kind ): array {
		try {
			$c = is_callable( self::$coverage ) ? (array) call_user_func( self::$coverage ) : ZANA_Ledger::state();
		} catch ( \Throwable $e ) {
			return array();
		}
		return is_array( $c[ $kind ] ?? null ) ? $c[ $kind ] : array();
	}

	/**
	 * May the copy answer for this range although the billing system could not be read for it? '' when it may, else
	 * why_not()'s reason. The rule is why_not() itself with the copy's AGE set aside (and labels that are being worked out
	 * again, which cannot finish without the billing system: the block says so, as it does on any other day); then the time it reaches must be known
	 * and at most STALE_MAX_S ago, and the range must not begin after the day it reaches (the copy knows nothing of such a
	 * range: "none" would be a guess).
	 */
	public static function stale_why( string $kind, $window, array $ctx, array $cov, int $now ): string {
		$real = self::reaches_to( $kind, $cov );
		if ( is_array( $cov[ $kind ] ?? null ) ) {
			$cov[ $kind ]['caught_up_at'] = gmdate( 'Y-m-d H:i:s', $now );
			$cov[ $kind ]['last_error']   = false;
			$cov[ $kind ]['relabelling']  = false;
		}
		$why = self::why_not( $kind, $window, $ctx, $cov, $now );
		if ( '' !== $why ) {
			return $why;
		}
		if ( null === $real || $now - $real > self::STALE_MAX_S ) {
			return 'not fresh';
		}
		return self::after( $window, $real ) ? 'not fresh' : '';
	}

	/**
	 * Figures that are read from the copy whatever the day (the standing ledger block, an answer by rule), when the copy is
	 * old: may it still answer, and what is said of it? { use, why: '' | 'pay' | 'down' | 'too old' | 'gone', old: the server
	 * says how old it is, at: how far it reaches (unix; 0: not known) }. A copy that has caught up in time, and a day when the
	 * billing system answers, change nothing: use, no reason, not old.
	 *
	 * @param string[] $kinds   what is read: 'invoices', 'estimates'
	 * @param array[]  $windows the ranges asked about, each array( from, to ); none: all the copy holds
	 */
	public static function standing( array $kinds, array $ctx, array $windows = array() ): array {
		$now = ZANA_Ledger_Periods::now();
		$old = array_values( array_filter( $kinds, function ( $k ) use ( $now ) { return ! self::fresh( $k, $now ); } ) );
		$say = function ( bool $use, string $why = '', bool $old = false, int $at = 0 ): array {
			return array( 'use' => $use, 'why' => $why, 'old' => $old, 'at' => $at );
		};
		if ( ! $old || ! self::enabled() ) {
			return $say( true );
		}
		if ( ZANA_Copy_Age::is_pay() ) {
			return $say( false, 'pay' );   // pay never comes from an old copy, whatever the day
		}
		$cov = self::coverage();
		$at  = array();
		if ( ! ZANA_Billing_Down::now( self::hourly_failed( $old[0] ) ) ) {
			if ( ! ZANA_Copy_Age::in_turn() || ! self::gone( $old[0] ) ) {
				return $say( true );
			}
			if ( ZANA_Copy_Age::may_be_pay() ) {
				return $say( false, 'pay' );
			}
			foreach ( $old as $k ) {
				foreach ( $windows as $w ) {
					if ( self::after( $w, self::reaches_to( $k, $cov ) ) ) {
						return $say( false, 'gone' );
					}
				}
				$at[] = (int) self::reaches_to( $k, $cov );
			}
			return $say( true, '', true, min( $at ) );
		}
		if ( ZANA_Copy_Age::in_turn() && ! ZANA_Copy_Age::may() ) {
			return $say( false, 'pay' );   // nobody can tell what it is about: it waits like pay
		}
		if ( ! ZANA_Copy_Age::in_turn() ) {
			return $say( false, 'down' );   // nobody would say how old it is
		}
		foreach ( $old as $k ) {
			$first = is_numeric( $cov[ $k ]['loaded_from'] ?? null ) ? sprintf( '%04d-01-01', (int) $cov[ $k ]['loaded_from'] ) : '1990-01-01';
			foreach ( $windows ? $windows : array( array( $first, ZANA_Ledger_Periods::today() ) ) as $w ) {
				if ( '' !== self::stale_why( $k, $w, $ctx, $cov, $now ) ) {
					return $say( false, 'too old' );
				}
			}
			$at[] = (int) self::reaches_to( $k, $cov );
		}
		return $say( true, '', true, min( $at ) );
	}

	/** Does a range begin after the day the copy reaches ($real: unix, null: not known)? Then the copy knows nothing of it. */
	private static function after( array $window, ?int $real ): bool {
		return null !== $real && self::ymd( $window[0] ?? '' ) > ( new DateTimeImmutable( '@' . $real ) )->setTimezone( ZANA_Ledger_Periods::tz() )->format( 'Y-m-d' );
	}

	/**
	 * For work that has no turn of the chat and so no line under it (Deep Research, whose report is written over more than
	 * once): must the business's figures wait? Yes while the site's copy is old and the billing system cannot be read
	 * ('down') or is not connected ('gone'); everything the copy feeds, Charts and the records tool too. '' : no.
	 */
	public static function outage(): string {
		if ( ! self::enabled() || ! self::kept( 'invoices' ) || self::fresh( 'invoices' ) ) {
			return '';
		}
		return ZANA_Billing_Down::now( self::hourly_failed( 'invoices' ) ) ? 'down' : ( self::gone() ? 'gone' : '' );
	}

	/** What the business calls its billing system, else "the billing system". */
	public static function billing_system(): string {
		$s = function_exists( 'apply_filters' ) ? trim( (string) apply_filters( 'zdz_system_of_record_label', '' ) ) : '';
		return '' !== $s ? $s : __( 'the billing system', 'zorderz' );
	}

	/** A moment as the business writes it: "7:05 pm EST", with the day when it is not today. */
	private static function clock( int $t, int $now ): string {
		$tz  = ZANA_Ledger_Periods::tz();
		$d   = ( new DateTimeImmutable( '@' . $t ) )->setTimezone( $tz );
		$z   = $d->format( 'T' );
		$out = $d->format( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::time_format() : 'g:i a' ) . ' ' . ( preg_match( '/^[+-]\d/', $z ) ? 'UTC' . $z : $z );
		if ( $now > 0 && ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->format( 'Y-m-d' ) !== $d->format( 'Y-m-d' ) ) {
			/* translators: 1: a time of day, 2: a date */
			$out = sprintf( __( '%1$s on %2$s', 'zorderz' ), $out, $d->format( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j' ) : 'M j' ) );
		}
		return $out;
	}

	/** Where a figure read from the copy comes from, and how far the copy reaches ($utc: as_of()). */
	public static function source_line( string $utc, int $now = 0 ): string {
		$t = self::utc( $utc );
		if ( null === $t ) {
			/* translators: %s: the billing system */
			return sprintf( __( 'From the site\'s hourly copy of %s.', 'zorderz' ), self::billing_system() );
		}
		/* translators: 1: the billing system, 2: a time of day */
		return sprintf( __( 'From the site\'s hourly copy of %1$s, complete up to %2$s.', 'zorderz' ), self::billing_system(), self::clock( $t, $now ) );
	}

	/* ─────────────────────────── the question ─────────────────────────── */

	/** A message without the blocks another app shared into it; '' when what is left is too long to be a question. */
	private static function question_of( string $message ): string {
		$a = class_exists( 'ZANA_Markers' ) ? ZANA_Markers::data_start() : '';
		$b = class_exists( 'ZANA_Markers' ) ? ZANA_Markers::data_end() : '';
		if ( '' !== $a && false !== strpos( $message, $a ) ) {
			$message = (string) preg_replace( '/' . preg_quote( $a, '/' ) . '[\s\S]*?(?:' . preg_quote( $b, '/' ) . '|\z)/', ' ', $message );
		}
		$message = trim( $message );
		return strlen( $message ) <= self::QUESTION_MAX ? $message : '';
	}

	/** Which documents a question is about: invoices, estimates, both, or none. */
	public static function kinds( string $question ): array {
		$m     = ZANA_Ledger_Answers::norm( $question );
		$want  = ZANA_Ledger_Reports::wants( $question );
		$fam   = ZANA_Ledger_Answers::family_of( $m ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- family_of() is ZANA_Ledger_Answers' own method, not the removed fam extension
		$doing = false;
		if ( preg_match( '/\b(?:how|why)(?:\'s| is| was| are| were| did| does| have| has)\b((?:\s+[a-z\'-]+){0,6}?)\s+(?:do|doing|done|go|going|gone|look|looking|perform|performing|performed|business|drop|dropped|fall|fallen|grow|grown|slow|slower|quiet|quieter|busy|busier|better|worse|ahead|behind|down|up)\b/', $m, $w ) ) {
			// "how did we do", "why were we slow": the company; "how did <a town, a person, a product> do": what the ledger names
			$doing = '' === trim( (string) preg_replace( '/\b(?:we|our|us|the|all|overall|business|company|office|team|store|things|numbers|sales|this|last|month|year|week|quarter)\b/', '', $w[1] ) ) || (bool) self::named( $question );
		}
		// "how was May?": the company, when nothing else is named
		$doing = $doing || preg_match( '/^ *(?:(?:and|so|ok|okay|then|well),? )*how(?:\'s| is| was| are| were| did| has been| have been)(?: (?:it|we|us|business|things|our|the|company|month|for|in|do|go|during))* *$/', (string) preg_replace( '/ +/', ' ', ZANA_Ledger_Answers::strip_period_words( $m ) ) ) && ZANA_Ledger_Answers::says_when( $question );
		$out = array();
		if ( $doing || in_array( $fam, array( 'sales', 'customers', 'paid', 'owed' ), true ) || array_intersect( array( 'customers', 'where', 'products', 'receivables' ), $want ) ) {
			$out[] = 'invoices';
		}
		// a general report wants both; "compare sales in March and April" is about invoices alone
		if ( ( $doing && '' === $fam ) || 'estimates' === $fam || ( in_array( 'estimates', $want, true ) && ( '' === $fam || preg_match( '/\b(?:estimates?|quotes?|conversions?|convert(?:ed|ing)?|clos(?:e|ing)|accepted|pipeline)\b/', $m ) ) ) ) {
			$out[] = 'estimates';
		}
		return $out;
	}

	/**
	 * The ranges a question needs: each { kind, p: array( from, to, label ) }, the range asked about first. A short
	 * follow-up that names no range, or no subject, takes the missing one from the question before it. A question that
	 * says something about time that was not understood ("in the first week of June") gets none: neither the whole month's,
	 * nor those of the question before.
	 *
	 * @param array $history earlier messages of the chat: { role, content }
	 */
	public static function ranges( string $question, array $history = array() ): array {
		$q     = self::question_of( $question );
		$ps    = '' !== $q ? ZANA_Ledger_Answers::periods_named( $q ) : array();
		if ( null === $ps || ( ! $ps && '' !== $q && ZANA_Ledger_Answers::says_when( $q ) ) ) {
			return array(); // a time not understood, or still to come
		}
		$asked = array_values( array_filter( $history, function ( $h ) { return is_array( $h ) && 'user' === ( $h['role'] ?? '' ); } ) );
		$short = $asked && '' !== $q && str_word_count( $q ) <= self::FOLLOW_UP_WORDS
			&& ! preg_match( '/\b(?:all[- ]time|ever|overall|altogether|each year|per year|by year|every year|annual(?:ly)?|yearly)\b/i', $q );
		if ( ! $ps && ! $short ) {
			return array();
		}
		$kinds = self::kinds( $q );
		if ( $short && ( $kinds xor (bool) $ps ) ) {
			foreach ( array_slice( array_reverse( $asked ), 0, 3 ) as $h ) {
				$before = self::question_of( (string) ( $h['content'] ?? '' ) );
				$kinds  = $kinds ? $kinds : self::kinds( $before );
				$then   = $ps ? $ps : ZANA_Ledger_Answers::periods_named( $before );
				if ( null === $then || ( ! $then && ZANA_Ledger_Answers::says_when( $before ) ) ) {
					return array(); // the question before was about a time that could not be read: no older one stands in for it
				}
				$ps = $then;
				if ( $kinds && $ps ) {
					break;
				}
			}
		}
		$out = array();
		foreach ( $ps as $p ) {
			foreach ( $kinds as $k ) {
				$out[] = array( 'kind' => $k, 'p' => $p );
			}
		}
		return $out;
	}

	/**
	 * What a question narrows the figures to, in the ledger's own words (a town and a postal code it holds, a
	 * salesperson, a brand, a product line, a lead-source group): each { label, f: the ledger's filters }, and one more for
	 * all of them together when they are of different kinds. At most NAMED_MAX.
	 */
	public static function named( string $question ): array {
		$m   = ZANA_Ledger_Answers::strip_period_words( ' ' . ZANA_Ledger_Answers::norm( $question ) . ' ' ); // "in april" is a month, whoever is called April
		$hit = array();
		$cut = function ( string $words ) use ( &$m ) {
			$n = 0;
			$m = '' !== trim( $words ) ? (string) preg_replace( '/(?<![\p{L}\p{N}])' . str_replace( ' ', '\s+', preg_quote( trim( $words ), '/' ) ) . '(?:\'s|s|es)?(?![\p{L}\p{N}])/u', ' ', $m, -1, $n ) : $m;
			return $n > 0;
		};
		foreach ( ZANA_Ledger_Answers::rep_phrases() as $words => $codes ) {
			if ( $cut( (string) $words ) ) {
				$hit[] = array( 'label' => implode( ', ', array_map( array( 'ZANA_Ledger_Access', 'rep_label' ), (array) $codes ) ), 'f' => array( 'reps' => array_values( (array) $codes ) ) );
			}
		}
		foreach ( ZANA_Ledger_Answers::cities() as $words => $label ) {
			if ( strlen( (string) $words ) >= 4 && $cut( (string) $words ) ) {
				$hit[] = array( 'label' => (string) $label, 'f' => array( 'city' => (string) $label ) );
			}
		}
		if ( preg_match_all( '/\b(\d{5,10})\b/', $m, $z ) ) {
			foreach ( array_intersect( array_unique( $z[1] ), ZANA_Ledger_Answers::zips() ) as $zip ) {
				$hit[] = array( 'label' => (string) $zip, 'f' => array( 'zip' => (string) $zip ) );
			}
		}
		foreach ( (array) ( ZANA_Ledger_Rules::get()['brands'] ?? array() ) as $label => $words ) {
			foreach ( (array) $words as $w ) {
				if ( $cut( (string) $w ) ) {
					$hit[] = array( 'label' => (string) $label, 'f' => array( 'brand' => (string) $label ) );
					break;
				}
			}
		}
		foreach ( ZANA_Ledger_Answers::categories() as $words => $label ) {
			if ( $cut( (string) $words ) ) {
				$hit[] = array( 'label' => (string) $label, 'f' => array( 'category' => (string) $label ) );
			}
		}
		foreach ( ZANA_Lead_Sources::groups_in( $m ) as $key ) {
			$g = ZANA_Lead_Sources::group( (string) $key );
			if ( $g && ! empty( $g['billing'] ) ) {
				$hit[] = array( 'label' => (string) $g['label'], 'f' => array( 'source' => (string) $key ) );
			}
		}
		$out = array();
		foreach ( $hit as $h ) {
			$out[ (string) json_encode( $h['f'] ) ] = $h;
		}
		$out  = array_values( $out );
		$keys = array_map( function ( $h ) { return (string) key( $h['f'] ); }, $out );
		if ( count( $out ) > 1 && count( $out ) === count( array_unique( $keys ) ) && count( array_intersect( array( 'brand', 'category' ), $keys ) ) < 2 ) {
			array_unshift( $out, array( 'label' => implode( ', ', array_column( $out, 'label' ) ), 'f' => array_merge( ...array_column( $out, 'f' ) ) ) );
		}
		return array_slice( $out, 0, self::NAMED_MAX );
	}

	/* ─────────────────────────── reading ─────────────────────────── */

	/** Why the last rows() gave nothing to use ('' : it worked; a range with nothing in it is not an error). */
	public static function last_error(): string {
		return self::$last_error;
	}

	/** Rows one range may bring into a request: half of the memory left, at ROW_BYTES each; no known limit, no cap. */
	public static function row_cap( int $limit, int $used ): int {
		return $limit <= 0 ? PHP_INT_MAX : max( 0, (int) floor( 0.5 * ( $limit - $used ) / self::ROW_BYTES ) );
	}

	private static function room(): int {
		if ( null !== self::$room ) {
			return (int) self::$room;
		}
		$raw   = trim( (string) ini_get( 'memory_limit' ) );
		$limit = '' === $raw || '-1' === $raw ? 0 : ( function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( $raw )
			: (int) $raw * ( array( 'g' => 1073741824, 'm' => 1048576, 'k' => 1024 )[ strtolower( substr( $raw, -1 ) ) ] ?? 1 ) );
		return self::row_cap( $limit, (int) memory_get_usage( true ) );
	}

	/**
	 * The copy's rows of one kind dated in the range, as every ledger figure counts them (deleted ones and drafts out,
	 * archived ones in). Counted first: a range too big for this request is not read, and last_error() says so.
	 */
	public static function rows( string $kind, array $p ): array {
		global $wpdb;
		self::$last_error = '';
		if ( '' === self::ymd( $p[0] ?? '' ) || '' === self::ymd( $p[1] ?? '' ) ) {
			self::$last_error = 'no window';
			return array();
		}
		try {
			if ( is_callable( self::$count ) ) {
				$n = call_user_func( self::$count, $kind, $p );
			} elseif ( is_callable( ZANA_Ledger_Figures::$rows ) ) {
				$n = 0;
			} else {
				$t  = ZANA_Ledger_Store::table( $kind );
				$dc = 'estimates' === $kind ? 'est_date' : 'inv_date';
				$n  = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE vis_state <> 1 AND {$dc} >= %s AND {$dc} <= %s", $p[0], $p[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's own table and column names
				ZANA_Ledger_Figures::db_ok();
			}
			if ( ! is_numeric( $n ) ) {
				self::$last_error = 'read failed';
				return array();
			}
			$room = self::room();
			if ( (int) $n > $room ) {
				self::$last_error = 'too many rows';
				error_log( 'Zorderz Analytics: ' . $kind . ' not read from the copy (' . (int) $n . ' rows, room for ' . $room . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- two counts, for whoever looks into it
				return array();
			}
			return ZANA_Ledger_Figures::rows( $kind, $p );
		} catch ( \Throwable $e ) {
			self::$last_error = 'read failed';
			error_log( 'Zorderz Analytics: ' . $kind . ' could not be read from the copy (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			return array();
		}
	}

	/**
	 * The documents of one kind dated in the range, read from the billing system now (its default list, then the archived
	 * ones) as the copy's own rows. Null when they cannot be read whole: a staging copy, no connection, more than
	 * LIVE_PAGES pages of a list, no time left, or an error.
	 */
	public static function live_rows( string $kind, array $p ): ?array {
		self::$live_down = false;
		if ( ZANA_Ledger::staging() || ! in_array( $kind, self::KINDS, true ) ) {
			return null;
		}
		$fb = ZANA_Ledger::fb_client();
		if ( ! $fb ) {
			return null;
		}
		if ( null === self::$live_until ) {
			self::$live_until = microtime( true ) + self::LIVE_SECONDS;
		}
		$rows = array();
		$date = 'estimates' === $kind ? 'est_date' : 'inv_date';
		$read = false;
		try {
			$ctx = ZANA_Ledger::enrich_context();
			foreach ( array( 0, 2 ) as $vis ) {
				$page = 1;
				do {
					$left = self::$live_until - microtime( true );
					if ( $left < 2 ) {
						return null;
					}
					$read  = true;
					$res   = $fb->list_page( $kind, array( 'date_min' => $p[0], 'date_max' => $p[1] ) + ( $vis ? array( 'vis_state' => $vis ) : array() ), $page, (int) max( 2, min( 8, floor( $left ) ) ) );
					if ( ! is_array( $res['items'] ?? null ) ) {
						throw new RuntimeException( 'an answer without a list' );   // a failed read, never "none"
					}
					$read = false;
					ZANA_Billing_Down::ok();
					$pages = max( 1, (int) ( $res['pages'] ?? 1 ) );
					if ( $pages > self::LIVE_PAGES ) {
						return null;
					}
					foreach ( $res['items'] as $doc ) {
						$row = is_array( $doc ) ? ( 'estimates' === $kind ? ZANA_Ledger::estimate_row( $doc, $ctx ) : ZANA_Ledger::invoice_row( $doc, $ctx ) ) : null;
						if ( ! $row || 1 === (int) $row['vis_state'] || ( 'invoices' === $kind && 0 === (int) $row['status'] ) ) {
							continue; // deleted, or a draft: as the copy is read
						}
						$d = (string) $row[ $date ];
						if ( '' !== $d && $d >= $p[0] && $d <= $p[1] ) {
							$rows[ (int) reset( $row ) ] = array( 'd' => $d ) + $row;
						}
					}
				} while ( ++$page <= $pages );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: ' . $kind . ' could not be read live for the chat (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			self::$live_down = $read && ZANA_Billing_Down::failed( $e, self::hourly_failed( $kind ) );
			return null;
		}
		return array_values( $rows );
	}

	/**
	 * One range's rows and where they came from:
	 *   how   copy | live | behind (the copy as far as it goes) | stale (the copy in place of a billing system that cannot be
	 *         read; the server says so under the answer) | none (nothing that could be added up)
	 *   why   '' or the reason the copy could not answer; 'down', 'too old', 'too much' and 'pay' for what waits, 'gone' for days
	 *         the copy of a billing system that is not connected any more does not reach
	 *   rows  the rows (how "none": array())
	 *   line  the sentence that says where the figures come from
	 */
	public static function read( string $kind, array $p, array $ctx ): array {
		$key = $kind . '|' . $p[0] . '|' . $p[1];
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$now  = ZANA_Ledger_Periods::now();
		$cov  = self::coverage();
		$line = self::source_line( self::as_of( $kind, $cov ), $now );
		$why  = self::why_not( $kind, $p, $ctx, $cov, $now );
		$out  = array( 'how' => 'none', 'why' => $why, 'rows' => array(), 'line' => '' );
		if ( in_array( $why, array( 'off', 'other', 'no window', 'viewer' ), true ) ) {
			return $out;
		}
		if ( '' === $why ) {
			$rows = self::rows( $kind, $p );
			$why  = self::last_error();
			if ( '' === $why ) {
				return self::$memo[ $key ] = array( 'how' => 'copy', 'why' => '', 'rows' => $rows, 'line' => $line );
			}
		}
		$out['why'] = $why;
		$ask        = in_array( $why, self::LIVE_FOR, true );
		$down       = $ask && ZANA_Billing_Down::skip();   // it failed a moment ago: nobody waits for it again
		$live       = $ask && ! $down ? self::live_rows( $kind, $p ) : null;
		$down       = $down || ( $ask && null === $live && self::$live_down );
		if ( null !== $live ) {
			ZANA_Copy_Age::read_live();
			/* translators: 1: the billing system, 2: a time of day */
			return self::$memo[ $key ] = array( 'how' => 'live', 'why' => $why, 'rows' => $live, 'line' => sprintf( __( 'Read from %1$s at %2$s.', 'zorderz' ), self::billing_system(), self::clock( $now, $now ) ) );
		}
		if ( $down && in_array( $why, array( 'not complete', 'not fresh', 'recent window' ), true ) ) {
			return self::$memo[ $key ] = self::read_down( $kind, $p, $ctx, $cov, $now, $why );
		}
		if ( 'not fresh' === $why && ZANA_Copy_Age::is_pay() ) {
			return self::$memo[ $key ] = array( 'why' => 'pay' ) + $out;   // an old copy with nothing to read in its place, and a question about pay
		}
		$gone = ZANA_Copy_Age::in_turn() && $ask && self::gone( $kind );
		if ( ! $gone && 'not fresh' === $why && ZANA_Copy_Age::in_turn() && ! self::fresh( $kind, $now ) && ! ZANA_Ledger::staging() && ! ZANA_Billing_Down::gone() ) {
			$r = self::read_down( $kind, $p, $ctx, $cov, $now, $why );   // it answers, and the range is too long to read at once
			return self::$memo[ $key ] = 'too old' === $r['why'] ? array( 'why' => 'too much' ) + $r : $r;
		}
		if ( $gone && ZANA_Copy_Age::may_be_pay() ) {
			return self::$memo[ $key ] = array( 'why' => 'pay' ) + $out;
		}
		if ( $gone && self::after( $p, self::reaches_to( $kind, $cov ) ) ) {
			return self::$memo[ $key ] = array( 'why' => 'gone' ) + $out;
		}
		$c     = is_array( $cov[ $kind ] ?? null ) ? $cov[ $kind ] : array();
		$first = is_numeric( $c['loaded_from'] ?? null ) ? sprintf( '%04d-01-01', (int) $c['loaded_from'] ) : '';
		$whole = '' !== $first && $p[0] >= $first;
		if ( '' !== $first && (int) ( $c['rows'] ?? 0 ) > 0 && ( $whole || ( 'before the copy' === $why && $p[1] >= $first ) ) && 'read failed' !== $why && 'too many rows' !== $why ) {
			$rows = self::rows( $kind, $p );
			if ( '' === self::last_error() ) {
				if ( ! $whole ) {
					$line .= ' ' . self::begins_words( $first );
				} elseif ( ! empty( $c['relabelling'] ) ) {
					$line .= ' ' . self::relabel_words();
				} else {
					/* translators: %s: the billing system */
					$line .= ' ' . sprintf( __( 'Anything newer could not be read from %s just now.', 'zorderz' ), self::billing_system() );
				}
				$out = array( 'how' => 'behind', 'why' => $why, 'rows' => $rows, 'line' => $line );
				if ( $gone ) {
					$at = (int) self::reaches_to( $kind, $cov );
					ZANA_Copy_Age::used( $at, true );
					$out['how']  = 'stale';
					$out['line'] = ZANA_Copy_Age::model_line( $at ) . ( $whole && empty( $c['relabelling'] ) ? '' : ' ' . ( $whole ? self::relabel_words() : self::begins_words( $first ) ) );
				}
			}
		}
		return self::$memo[ $key ] = $out;
	}

	/** One range while the billing system cannot be read: the copy, marked with how far it reaches, or nothing and why. */
	private static function read_down( string $kind, array $p, array $ctx, array $cov, int $now, string $why ): array {
		$none = array( 'how' => 'none', 'why' => 'down', 'rows' => array(), 'line' => '' );
		if ( ! ZANA_Copy_Age::in_turn() ) {
			return $none;   // nobody would say how old it is
		}
		$stale = self::stale_why( $kind, $p, $ctx, $cov, $now );
		if ( '' !== $stale ) {
			return array( 'why' => 'not complete' === $why ? $why : 'too old' ) + $none;
		}
		if ( ! ZANA_Copy_Age::may() ) {
			return array( 'why' => 'pay' ) + $none;
		}
		$rows = self::rows( $kind, $p );
		if ( '' !== self::last_error() ) {
			return array( 'why' => self::last_error() ) + $none;
		}
		$at = (int) self::reaches_to( $kind, $cov );
		ZANA_Copy_Age::used( $at );
		return array( 'how' => 'stale', 'why' => $why, 'rows' => $rows, 'line' => ZANA_Copy_Age::model_line( $at ) . ( empty( $cov[ $kind ]['relabelling'] ) ? '' : ' ' . self::relabel_words() ) );
	}

	private static function begins_words( string $first ): string {
		/* translators: %s: a year */
		return sprintf( __( 'The copy begins in %s: nothing older is in these figures.', 'zorderz' ), substr( $first, 0, 4 ) );
	}

	private static function relabel_words(): string {
		return __( 'Its town, product and lead-source labels are being worked out again: the totals are right, a breakdown may not be yet.', 'zorderz' );
	}

	/** Why a block holds no figure, in words for the model. */
	public static function waits_words( string $why ): string {
		$down = 'the billing system is not answering just now';
		return array(
			'pay'     => 'they could only come from a copy of the billing system that is not current, and what is (or may be) about pay, commission or what anyone is owed is never worked out from an old copy: it has to wait until the figures are current again',
			'too old' => $down . ', and the site\'s copy of it does not reach far enough to stand in: it has to wait until the billing system answers again',
			'too much' => 'there is too much here to read from the billing system at once, and the site\'s copy of it is too old to stand in: ask for a shorter range',
			'gone'    => 'the billing system is not connected to this site, and the site\'s copy of it does not reach these dates: nothing is known of them here, which is not the same as none',
			'down'    => $down . ', and this cannot be answered without it: it has to wait until the billing system answers again',
		)[ $why ] ?? '';
	}

	/** How this turn's ranges were read, for the answer times: '' | '+copy' | '+live' | '+stale' | '+mixed'. */
	public static function how_tag(): string {
		$h = array_values( array_unique( self::$how ) );
		return ! $h ? '' : ( 1 === count( $h ) ? '+' . $h[0] : '+mixed' );
	}

	/* ─────────────────────────── adding up ─────────────────────────── */

	/** A row's label or labels in one grouping, as every ledger answer writes them: label => its share of $v. */
	private static function labels( string $group, array $r, float $v, array &$memo ): array {
		$col = array( 'city' => 'city', 'source' => 'lead_source', 'rep' => 'rep_code' )[ $group ] ?? '';
		if ( 'zip' === $group ) {
			$z = strtoupper( trim( (string) ( $r['zip'] ?? '' ) ) );
			return '' !== $z ? array( (string) preg_replace( '/^(\d{5})-\d{4}$/', '$1', $z ) => $v ) : array();
		}
		if ( '' === $col ) {
			return ZANA_Ledger_Figures::keys( array( 'group' => $group ), $r, $v );
		}
		$raw = (string) ( $r[ $col ] ?? '' );
		if ( ! isset( $memo[ $group ][ $raw ] ) ) {
			$memo[ $group ][ $raw ] = ZANA_Ledger_Figures::keys( array( 'group' => $group ), $r, 1.0 );
		}
		return array_map( function ( $share ) use ( $v ) { return $share * $v; }, $memo[ $group ][ $raw ] );
	}

	/** The groupings of a summary: not by what it is narrowed to (a brand or product-line filter counts lines, so neither). */
	private static function groupings( string $kind, array $f ): array {
		$g   = 'estimates' === $kind ? array( 'month', 'year', 'rep', 'category', 'brand', 'city', 'source' ) : array( 'month', 'year', 'rep', 'category', 'brand', 'city', 'zip', 'source', 'customer' );
		$out = '' !== $f['brand'] || '' !== $f['category'] ? array( 'category', 'brand' ) : array();
		foreach ( array( 'city', 'zip', 'source' ) as $k ) {
			if ( '' !== $f[ $k ] ) {
				$out[] = $k;
			}
		}
		return array_values( array_diff( $g, $out ) );
	}

	private static function tally( array &$groups, string $group, array $r, float $v, array &$memo, int $won = 0 ): void {
		foreach ( self::labels( $group, $r, $v, $memo ) as $k => $share ) {
			$k = (string) $k;
			if ( ! isset( $groups[ $group ][ $k ] ) ) {
				$groups[ $group ][ $k ] = array( 'n' => 0, 'value' => 0.0, 'won' => 0 );
			}
			$groups[ $group ][ $k ]['n']++;
			$groups[ $group ][ $k ]['value'] += $share;
			$groups[ $group ][ $k ]['won']   += $won;
		}
	}

	/**
	 * Invoices added up every way the chat may be asked about, in one pass over the rows. Pure. n, billed, customers,
	 * collected, owed; paid (in full), late (past due), due (not due yet), part (partly paid), arch (archived with a
	 * balance), each with its count; days from issue to payment; groups.
	 */
	public static function invoices( array $rows, array $filters, string $today ): array {
		$f    = ZANA_Ledger_Figures::filters( $filters );
		$out  = array( 'n' => 0, 'billed' => 0.0, 'customers' => 0, 'collected' => 0.0, 'owed' => 0.0, 'paid_n' => 0, 'late_n' => 0, 'late_owed' => 0.0,
			'due_n' => 0, 'due_owed' => 0.0, 'part_n' => 0, 'part_paid' => 0.0, 'arch_n' => 0, 'arch_owed' => 0.0, 'days' => array(), 'groups' => array() );
		$seen = array();
		$memo = array();
		$by   = self::groupings( 'invoices', $f );
		foreach ( $rows as $r ) {
			$amount = (float) ( $r['amount'] ?? 0 );
			if ( $amount <= 0 || ! ZANA_Ledger_Figures::passes( $f, $r ) ) {
				continue;
			}
			$v = ZANA_Ledger_Figures::value( $f, $r );
			if ( $v <= 0.004 ) {
				continue;
			}
			$left = (float) ( $r['outstanding'] ?? 0 );
			$got  = (float) ( $r['paid'] ?? 0 );
			$due  = substr( (string) ( $r['due_date'] ?? '' ), 0, 10 );
			$due  = '' !== $due ? $due : (string) $r['d'];
			$out['n']++;
			$out['billed']    += $v;
			$out['collected'] += $got;
			$out['owed']      += $left;
			if ( (int) ( $r['customer_id'] ?? 0 ) > 0 ) {
				$seen[ (int) $r['customer_id'] ] = true;
			}
			if ( $left <= 0.004 ) {
				$out['paid_n']++;
				$paid = substr( (string) ( $r['paid_date'] ?? '' ), 0, 10 );
				if ( '' !== $paid ) {
					$out['days'][] = max( 0, (int) round( ( strtotime( $paid . ' 12:00:00 UTC' ) - strtotime( $r['d'] . ' 12:00:00 UTC' ) ) / 86400 ) );
				}
			} elseif ( 2 === (int) ( $r['vis_state'] ?? 0 ) ) {
				$out['arch_n']++;
				$out['arch_owed'] += $left;
			} else {
				$k = $due < $today ? 'late' : 'due';
				$out[ $k . '_n' ]++;
				$out[ $k . '_owed' ] += $left;
				if ( $got > 0.004 ) {
					$out['part_n']++;
					$out['part_paid'] += $got;
				}
			}
			foreach ( $by as $g ) {
				self::tally( $out['groups'], $g, $r, $v, $memo );
			}
		}
		$out['customers'] = count( $seen );
		return $out;
	}

	/** Estimates added up the same way. Pure. n, value; accepted, invoiced, declined, open, each with count and value; groups. */
	public static function estimates( array $rows, array $filters ): array {
		$f    = ZANA_Ledger_Figures::filters( $filters );
		$out  = array( 'n' => 0, 'value' => 0.0, 'accepted' => 0, 'accepted_value' => 0.0, 'invoiced' => 0, 'invoiced_value' => 0.0, 'declined' => 0, 'open' => 0, 'open_value' => 0.0, 'groups' => array() );
		$memo = array();
		$by   = self::groupings( 'estimates', $f );
		foreach ( $rows as $r ) {
			$label = strtolower( (string) ( $r['status_label'] ?? '' ) );
			if ( 'draft' === $label || ! ZANA_Ledger_Figures::passes( $f, $r ) ) {
				continue;
			}
			$v = ZANA_Ledger_Figures::value( $f, $r );
			if ( ( '' !== $f['brand'] || '' !== $f['category'] ) && $v <= 0.004 ) {
				continue;
			}
			$acc = ! empty( $r['accepted'] );
			$inv = ! empty( $r['invoiced'] );
			$out['n']++;
			$out['value'] += $v;
			if ( $acc ) {
				$out['accepted']++;
				$out['accepted_value'] += $v;
			}
			if ( $inv ) {
				$out['invoiced']++;
				$out['invoiced_value'] += $v;
			}
			if ( ! $acc && ! $inv ) {
				if ( false !== strpos( $label, 'declin' ) ) {
					$out['declined']++;
				} else {
					$out['open']++;
					$out['open_value'] += $v;
				}
			}
			foreach ( $by as $g ) {
				self::tally( $out['groups'], $g, $r, $v, $memo, $inv ? 1 : 0 );
			}
		}
		return $out;
	}

	/* ─────────────────────────── the block ─────────────────────────── */

	private static function money( $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( (float) $v ) : ( $v < 0 ? '-' : '' ) . '$' . number_format( abs( (float) $v ), 2 );
	}

	private static function pct( $a, $b ): string {
		return $b > 0 ? round( 100 * $a / $b ) . '%' : 'n/a';
	}

	/** One breakdown as a line: the largest first (months and years in order), the rest as one entry; '' for none. */
	private static function by( string $title, array $groups, string $noun, int $top, bool $ordered = false, bool $won = false ): string {
		if ( ! $groups || ( 1 === count( $groups ) && '(' === substr( (string) key( $groups ), 0, 1 ) ) ) {
			return ''; // nothing, or only "(no town)"
		}
		$ordered ? ksort( $groups ) : uasort( $groups, function ( $a, $b ) { return $b['value'] <=> $a['value'] ?: $b['n'] <=> $a['n']; } );
		$bits = array();
		$more = array( 'k' => 0, 'n' => 0, 'value' => 0.0 );
		foreach ( $groups as $k => $g ) {
			if ( count( $bits ) >= $top ) {
				$more['k']++;
				$more['n']     += $g['n'];
				$more['value'] += $g['value'];
				continue;
			}
			$k      = (string) $k;
			$name   = 'customers' === $noun ? trim( (string) substr( $k, (int) strpos( $k, '|' ) + 1 ) ) : $k;
			$bits[] = $name . ' ' . $g['n'] . ' = ' . self::money( $g['value'] ) . ( $won ? ' (' . $g['won'] . ' invoiced)' : '' );
		}
		if ( $more['k'] ) {
			$bits[] = 'and ' . $more['k'] . ' more: ' . $more['n'] . ' = ' . self::money( $more['value'] );
		}
		return $title . ': ' . implode( '; ', $bits ) . '.';
	}

	/** The breakdowns of one summary, a line each. */
	private static function breakdowns( array $groups, string $noun, int $top, bool $names, bool $won ): array {
		$years = count( $groups['year'] ?? array() );
		$out   = array();
		if ( $years > 1 ) {
			$out[] = self::by( 'By year', $groups['year'], $noun, 40, true, $won );
		}
		if ( count( $groups['month'] ?? array() ) > 1 && $years <= 4 ) {
			$out[] = self::by( 'By month', $groups['month'], $noun, 60, true, $won );
		}
		$out[] = self::by( 'By salesperson', $groups['rep'] ?? array(), $noun, $top, false, $won );
		$out[] = self::by( 'By product line (the lines filed under it; one with two product lines counts under both)', $groups['category'] ?? array(), $noun, $top, false, $won );
		$out[] = self::by( 'By brand (the lines that name it)', $groups['brand'] ?? array(), $noun, $top, false, $won );
		$out[] = self::by( 'By town', $groups['city'] ?? array(), $noun, $top, false, $won );
		$out[] = self::by( 'By ' . ( method_exists( 'ZDZ_Business_Profile', 'postcode_word' ) ? ZDZ_Business_Profile::postcode_word() : 'postal code' ), $groups['zip'] ?? array(), $noun, $top, false, $won );
		$out[] = self::by( 'By lead source', $groups['source'] ?? array(), $noun, $top, false, $won );
		if ( $names ) {
			$out[] = self::by( 'Largest customers', $groups['customer'] ?? array(), 'customers', min( 10, $top ) );
		}
		return array_values( array_filter( $out ) );
	}

	/** The totals of one summary, in sentences. */
	private static function totals( string $kind, array $s ): array {
		if ( 'estimates' === $kind ) {
			return array(
				'Estimates: ' . $s['n'] . ', worth ' . self::money( $s['value'] ) . '; average ' . self::money( $s['n'] ? $s['value'] / $s['n'] : 0 ) . '.',
				'Accepted ' . $s['accepted'] . ' (' . self::money( $s['accepted_value'] ) . '); turned into invoices ' . $s['invoiced'] . ' (' . self::money( $s['invoiced_value'] ) . ') = ' . self::pct( $s['invoiced'], $s['n'] )
					. ' of them, ' . self::pct( $s['invoiced_value'], $s['value'] ) . ' of their value; declined ' . $s['declined'] . '; still open ' . $s['open'] . ' (' . self::money( $s['open_value'] ) . ').',
			);
		}
		$out = array(
			'Jobs (a job = an invoice): ' . $s['n'] . '; billed ' . self::money( $s['billed'] ) . '; average ' . self::money( $s['n'] ? $s['billed'] / $s['n'] : 0 ) . '; customers ' . $s['customers'] . '.',
			'Of those invoices: collected so far ' . self::money( $s['collected'] ) . ', still owed ' . self::money( $s['owed'] ) . '. Paid in full ' . $s['paid_n'] . '; past due ' . $s['late_n'] . ' (' . self::money( $s['late_owed'] ) . ' owed); not due yet '
				. $s['due_n'] . ' (' . self::money( $s['due_owed'] ) . ' owed); of the unpaid ones ' . $s['part_n'] . ' partly paid (' . self::money( $s['part_paid'] ) . ' in).'
				. ( $s['arch_n'] ? ' Apart: ' . $s['arch_n'] . ' archived with a balance of ' . self::money( $s['arch_owed'] ) . ' (usually settled or written off elsewhere).' : '' ),
		);
		if ( $s['days'] ) {
			$out[] = 'Days from issue to paid in full: average ' . round( ZANA_Ledger_Figures::avg( $s['days'] ), 1 ) . ', median ' . round( (float) ZANA_Ledger_Figures::median( $s['days'] ), 1 ) . ' (' . count( $s['days'] ) . ' invoices).';
		}
		return $out;
	}

	/**
	 * One range as a block of the model's data. $read: read(). $named: named(). $names: may the block list customers?
	 */
	public static function block( string $kind, array $p, array $read, array $named = array(), bool $names = false, int $top = self::TOP ): string {
		$title = '=== ' . strtoupper( $kind ) . ': ' . ZANA_Ledger_Periods::label( $p ) . ' ===';
		$end   = '=== END ' . strtoupper( $kind ) . ' ===';
		if ( 'none' === $read['how'] ) {
			$why = array(
				'too many rows'   => 'there are too many to add up at once here; ask for a shorter range',
				'before the copy' => 'the site\'s copy does not reach back that far, and they could not be read from the billing system just now',
				'not complete'    => 'the site\'s copy is still loading these dates, and they could not be read from the billing system just now',
			)[ $read['why'] ] ?? ( self::waits_words( (string) $read['why'] ) ?: 'they could not be read just now' );
			return $title . "\nNO FIGURES for this range: " . $why . '. Say so; never estimate them.' . "\n" . $end;
		}
		$sum = function ( array $f ) use ( $kind, $read ) {
			return 'estimates' === $kind ? self::estimates( $read['rows'], $f ) : self::invoices( $read['rows'], $f, ZANA_Ledger_Periods::today() );
		};
		$won = 'estimates' === $kind;
		$s   = $sum( array() );
		$out = array( $title, $read['line'] . ( 'behind' === $read['how'] ? ' Say so when you give these figures.' : '' ) );
		if ( preg_match( '/^the (?:last \d+ (?:week|month|year)|past (?:month|year))/', (string) $p[2] ) ) {
			$out[] = 'Counted back from today: say the dates. A chart of the same words takes whole weeks, months or years, so its total can differ; both are right for their own dates.';
		}
		if ( ! $s['n'] ) {
			$out[] = 'None are dated in this range (drafts' . ( $won ? '' : ', $0' ) . ' and deleted ones left out).';
			$out[] = $end;
			return implode( "\n", $out );
		}
		$out[] = 'COMPANY-WIDE and exact: quote them, never re-add or estimate. By the date ' . ( $won ? 'of the estimate' : 'of the invoice, at its full amount, paid or not' ) . '; drafts' . ( $won ? '' : ', $0' ) . ' and deleted ones left out, archived ones counted. In a list, "name N = amount" is N '
			. ( $won ? 'estimates' : 'jobs' ) . ' worth that amount.';
		$out   = array_merge( $out, self::totals( $kind, $s ), array_filter( array( (string) ( $read['more'] ?? '' ) ) ), self::breakdowns( $s['groups'], $kind, $top, $names, $won ) );
		foreach ( $named as $h ) {
			if ( $won && isset( $h['f']['zip'] ) ) {
				continue; // an estimate carries no postal code
			}
			$x     = $sum( $h['f'] );
			$out[] = 'ONLY ' . $h['label'] . ': ' . ( $x['n'] ? implode( ' ', array_merge( self::totals( $kind, $x ), self::breakdowns( $x['groups'], $kind, 6, false, $won ) ) ) : 'none in this range.' );
		}
		$out[] = 'NOT IN THIS BLOCK: how many pieces were sold (counts are ' . ( $won ? 'estimates' : 'jobs' ) . '), document numbers, what a line said, e-mail addresses' . ( $won ? ', whether the invoice made from an estimate was paid' : '' ) . '. Asked for one of those, say it is not here.';
		$out[] = $end;
		return implode( "\n", $out );
	}

	/**
	 * Every sum of money a block prints, as written, and each one rounded to a whole unit: what the outbound gate may
	 * read in an answer as a figure the server computed.
	 */
	public static function figures_in( string $text ): array {
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$';
		if ( ! preg_match_all( '/' . preg_quote( $sign, '/' ) . '\s?\d[\d.,\'\x{2019}\x{00A0}]*/u', $text, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( array_unique( $m[0] ) as $x ) {
			$x         = rtrim( $x, ".,'\u{2019}\u{00A0}" );
			$out[ $x ] = true;
			// the last separator with two digits after it ends the whole units
			if ( preg_match( '/^(.*\d)[.,](\d\d)$/su', $x, $c ) ) {
				$whole = preg_replace( '/\D+/', '', $c[1] );
				$round = (int) $whole + ( (int) $c[2] >= 50 ? 1 : 0 );
				$out[ $sign . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $round ) : number_format( $round ) ) ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/** The chat's data seam: the ranges this question names, added up, for someone with company rights. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data    = is_array( $data ) ? $data : array();
		$context = is_array( $context ) ? $context : array();
		self::$how = array();
		if ( ! self::enabled() || ! empty( $context['signals']['web'] ) ) {
			return $data;
		}
		try {
			$ctx = ZANA_Ledger_Access::context( (int) $user_id );
			if ( ! ZANA_Ledger_Access::may( $ctx, 'company' ) ) {
				return $data;
			}
			if ( ZANA_Copy_Age::pay_waits() ) {
				$data['text'] = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . ZANA_Copy_Age::pay_waits_text() );
				return $data;
			}
			$ranges = self::ranges( (string) $message, (array) ( $context['history'] ?? array() ) );
			if ( ! $ranges ) {
				$q = self::question_of( (string) $message );
				if ( '' !== $q && null === ZANA_Ledger_Answers::periods_named( $q ) && self::kinds( $q ) ) {
					$data['text'] = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . self::DATES_UNREAD );
				}
				return $data;
			}
			$named = self::named( self::question_of( (string) $message ) );
			$names = ZANA_Ledger_Access::may( $ctx, 'list' );
			$out   = array();
			$new   = (bool) preg_match( '/\b(?:new|first[- ]time|returning|repeat)\s+(?:customers?|clients?|people|ones)\b/i', (string) $message );
			foreach ( $ranges as $r ) {
				$read = self::read( $r['kind'], $r['p'], $ctx );
				if ( $new && in_array( $read['how'], array( 'copy', 'stale' ), true ) && 'invoices' === $r['kind'] ) {
					$c            = ZANA_Ledger_Figures::customers( array(), $r['p'] );
					$read['more'] = 'Customers new in this range (their first invoice ever): ' . $c['new'] . '; returning: ' . $c['returning'] . '; with two jobs or more in it: ' . $c['repeat'] . '.';
				}
				$out[] = self::block( $r['kind'], $r['p'], $read, $named, $names, count( $ranges ) > 2 ? 8 : self::TOP );
				if ( 'none' !== $read['how'] ) {
					self::$how[] = in_array( $read['how'], array( 'live', 'stale' ), true ) ? $read['how'] : 'copy';
				}
			}
			$text = implode( "\n\n", $out );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the chat\'s figures for a range failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			return $data;
		}
		if ( strlen( $text ) > self::MAX_CHARS ) {
			$cut  = strrpos( substr( $text, 0, self::MAX_CHARS ), "\n" );
			$text = substr( $text, 0, false === $cut ? self::MAX_CHARS : $cut ) . "\n(the rest of these figures was left out: say so if the answer needs them)";
		}
		$data['text']             = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . $text );
		$data['verified_figures'] = array_merge( (array) ( $data['verified_figures'] ?? array() ), self::figures_in( $text ) );
		$data['records']          = true;   // an amount that is not in it is not on file (ZANA_Answer_Check)
		return $data;
	}

	/* ─────────────────────────── the rule answers ─────────────────────────── */

	/**
	 * A question one of the ledger's readers takes whole, answered from the copy: { answer, kind }; null, and the turn
	 * goes on, when none does. Each reader decides who may, whether its copy can answer, and refuses a question with a
	 * word it does not know.
	 */
	public static function route( int $uid, string $message ): ?array {
		$q = trim( (string) preg_replace( '/\s+/', ' ', $message ) );
		if ( ! self::enabled() || '' === $q || strlen( $q ) > 400 ) {
			return null;
		}
		try {
			$ctx = ZANA_Ledger_Access::context( $uid );
			if ( ! ZANA_Ledger_Access::may( $ctx, 'leads' ) ) {
				return null; // signed out, the shared device, Demo Mode, or an account below the staff level
			}
			$gaps = ZANA_Billing_Gaps::detect( $q );
			if ( '' !== $gaps ) {
				$a = ZANA_Billing_Gaps::answer( $uid, $q, $gaps );
				return '' !== trim( $a ) ? array( 'answer' => $a, 'kind' => 'billing_gaps' ) : null;
			}
			$src = ZANA_Lead_Sources::detect( $q );
			if ( null !== $src ) {
				$a = ZANA_Lead_Sources::ready() ? ZANA_Lead_Sources::answer( $src, $ctx ) : '';
				return '' !== trim( $a ) ? array( 'answer' => $a, 'kind' => 'lead_sources' ) : null;
			}
			$at = null;
			$f  = ZANA_Ledger_Answers::resolve( $q, $uid ) ?? self::resolve_down( $q, $uid, $ctx, $at );
			$a  = null !== $f ? ZANA_Ledger_Answers::answer( $f, $uid ) : '';
			if ( '' === trim( $a ) ) {
				$a = class_exists( 'ZANA_Pay_Methods' ) ? (string) ZANA_Pay_Methods::route( $q, $uid ) : '';
				$a = '' === $a && class_exists( 'ZANA_Stage_Times' ) ? (string) ZANA_Stage_Times::route( $q, $uid ) : $a;
				$a = '' !== $a ? $a : self::own_lists( $q, $uid, $ctx );
				return '' !== $a ? array( 'answer' => $a, 'kind' => 'ledger' ) : null;
			}
			if ( null !== $at ) {
				ZANA_Copy_Age::used( $at, true );
			}
			return array( 'answer' => $a, 'kind' => 'ledger' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: a stored-data answer failed (' . get_class( $e ) . '); the chat answers another way.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			return null;
		}
	}

	/** A salesperson's own open estimates or unpaid invoices, or that no code on their account says which are theirs; '' otherwise. */
	private static function own_lists( string $q, int $uid, array $ctx ): string {
		if ( ! class_exists( 'ZANA_My_Figures' ) ) {
			return '';
		}
		$a = ZANA_My_Figures::lists( $q, $uid );
		if ( null !== $a ) {
			return $a;
		}
		if ( $ctx['codes'] || ! ZANA_My_Figures::serves( $ctx ) ) {
			return '';
		}
		$f = ZANA_Ledger_Answers::detect( $q );
		return null !== $f && $f['mine'] ? ZANA_My_Figures::no_code() : '';
	}

	/**
	 * A question the ledger's reader takes whole, while its copy is old because the billing system cannot be read: the
	 * filters it is answered with, or null (the copy is current, the billing system answers, or the question waits).
	 * $at: how far the copy reaches, for the line under the answer.
	 */
	private static function resolve_down( string $q, int $uid, array $ctx, ?int &$at ): ?array {
		if ( ! ZANA_Copy_Age::in_turn() || ZANA_Ledger_Answers::ready() ) {
			return null;
		}
		$f = ZANA_Ledger_Answers::resolve( $q, $uid, true );
		if ( null === $f || ! empty( $f['counts'] ) ) {
			return null;   // a salesperson's own counts wait for a current copy
		}
		$kind  = 'estimates' === $f['family'] ? 'estimates' : 'invoices';
		$ps    = 'owed' === $f['family'] ? array() : array_values( array_filter( ZANA_Ledger_Answers::periods( $f ) ) );   // money owed is as things stand, whatever day it falls due
		$stand = self::fresh( $kind ) ? array( 'use' => false ) : self::standing( array( $kind ), $ctx, $ps );
		if ( ! $stand['use'] || ! $stand['old'] ) {
			return null;
		}
		$at = (int) $stand['at'];
		return $f;
	}

	/* ─────────────────────────── helpers ─────────────────────────── */

	/** A Y-m-d, or ''. */
	private static function ymd( $v ): string {
		$v = substr( trim( (string) $v ), 0, 10 );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
	}

	/** A UTC "Y-m-d H:i:s" as the ledger writes it, as unix time; null for anything else. */
	private static function utc( $v ): ?int {
		$v = trim( (string) $v );
		$t = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/', $v ) ? strtotime( $v . ' UTC' ) : false;
		return false === $t ? null : (int) $t;
	}
}
