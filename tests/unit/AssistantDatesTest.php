<?php
/**
 * The dates a question names, and what is done with them (ZANA_Ledger_Periods, and everyone who asks it): the count of
 * items sold, the ledger's own answers, and the figures handed to the chat's model.
 *
 * Code answers for exactly the dates asked about, or it does not answer: a day is a day and never its month, "last June"
 * said in June is last year's, 05/06/2026 is read the way the business writes its own dates, and a week, a season, a
 * weekday or a number beside a month that is no day of it leaves the question to the model, with no figures handed over
 * as its answer.
 *
 * Today is Monday, 15 June 2026. The business sells lamps, shelves and tables; every number is made up.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
foreach ( array( 'markers', 'copy-first', 'count-words', 'count-route', 'turn-planner' ) as $zdz_dates_f ) {
	require_once ZANA_DIR . 'includes/class-zana-' . $zdz_dates_f . '.php';
}

final class AssistantDatesTest extends TestCase {

	const UID = 71;

	const ITEMS = array(
		'desk-lamp' => array( 'display_name' => 'Desk lamp', 'aliases' => array( 'lampara' ), 'unit_noun_singular' => 'lamp', 'unit_noun_plural' => 'lamps', 'subtype' => '' ),
		'oak-shelf' => array( 'display_name' => 'Oak shelf', 'aliases' => array(), 'unit_noun_singular' => 'shelf', 'unit_noun_plural' => 'shelves', 'subtype' => '' ),
		'end-table' => array( 'display_name' => 'End table', 'aliases' => array(), 'unit_noun_singular' => 'table', 'unit_noun_plural' => 'tables', 'subtype' => '' ),
	);

	/** Lamps sold by day. */
	const SOLD = array( '2025-06-20' => 7, '2026-02-01' => 500, '2026-05-06' => 4, '2026-06-05' => 2, '2026-06-09' => 10, '2026-06-12' => 30 );

	/** Every business: what is asked after "How many lamps did we sell …?" => the first and last day, or null (code does not answer). */
	const EVERYWHERE = array(
		// a day, the month first
		'on June 5'                             => '2026-06-05 2026-06-05',
		'on June 5th'                           => '2026-06-05 2026-06-05',
		'on June 5, 2026'                       => '2026-06-05 2026-06-05',
		'on Jun 5 2025'                         => '2025-06-05 2025-06-05',
		'on Jun. 5'                             => '2026-06-05 2026-06-05',
		'on June the 5th'                       => '2026-06-05 2026-06-05',
		'on June 20'                            => '2025-06-20 2025-06-20',
		'on Friday, June 5'                     => '2026-06-05 2026-06-05',
		// a day, the day first
		'on 5 June'                             => '2026-06-05 2026-06-05',
		'on 5th June'                           => '2026-06-05 2026-06-05',
		'on 5 June 2026'                        => '2026-06-05 2026-06-05',
		'on the 5th of June'                    => '2026-06-05 2026-06-05',
		'on the 5th of June 2025'               => '2025-06-05 2025-06-05',
		'on 5 June last year'                   => '2025-06-05 2025-06-05',
		'on 5-Jun-2026'                         => '2026-06-05 2026-06-05',
		'on Friday 5 June'                      => '2026-06-05 2026-06-05',
		'on 29 February'                        => '2024-02-29 2024-02-29',
		'today'                                 => '2026-06-15 2026-06-15',
		'yesterday'                             => '2026-06-14 2026-06-14',
		// from a day to a day
		'from June 1 to June 7'                 => '2026-06-01 2026-06-07',
		'from 1 June to 7 June'                 => '2026-06-01 2026-06-07',
		'from 1 to 7 June'                      => '2026-06-01 2026-06-07',
		'from June 1 through 7, 2025'           => '2025-06-01 2025-06-07',
		'between 1 June and 7 June'             => '2026-06-01 2026-06-07',
		'between June 1 and 7'                  => '2026-06-01 2026-06-07',
		'between the 1st and the 7th of June'   => '2026-06-01 2026-06-07',
		'June 1-7'                              => '2026-06-01 2026-06-07',
		'1–7 June 2025'                         => '2025-06-01 2025-06-07',
		'from 28 December to 3 January'         => '2025-12-28 2026-01-03',
		'from 25 May until yesterday'           => '2026-05-25 2026-06-14',
		'from 1 June to 30 June'                => '2026-06-01 2026-06-15',
		'from 1 January to 30 June 2026'        => '2026-01-01 2026-06-15',
		'from Monday 1 June to Friday 5 June'   => '2026-06-01 2026-06-05',
		// since a day, after a day
		'since 10 June'                         => '2026-06-10 2026-06-15',
		'since June 10'                         => '2026-06-10 2026-06-15',
		'since the 10th of June'                => '2026-06-10 2026-06-15',
		'after June 9'                          => '2026-06-10 2026-06-15',
		'from June 10 onwards'                  => '2026-06-10 2026-06-15',
		'from 10 June to now'                   => '2026-06-10 2026-06-15',
		'since yesterday'                       => '2026-06-14 2026-06-15',
		// figures that every country reads alike
		'on 2026-06-05'                         => '2026-06-05 2026-06-05',
		'on 2026/06/05'                         => '2026-06-05 2026-06-05',
		'from 2026-06-01 to 2026-06-07'         => '2026-06-01 2026-06-07',
		'on 25/05/2026'                         => '2026-05-25 2026-05-25',
		'on 05/25/2026'                         => '2026-05-25 2026-05-25',
		'on 05/05/2026'                         => '2026-05-05 2026-05-05',
		'in 05/2026'                            => '2026-05-01 2026-05-31',
		'in 2026-05'                            => '2026-05-01 2026-05-31',
		// a month
		'in June'                               => '2026-06-01 2026-06-15',
		'in May'                                => '2026-05-01 2026-05-31',
		'for May'                               => '2026-05-01 2026-05-31',
		'in the month of May'                   => '2026-05-01 2026-05-31',
		'in May 2025'                           => '2025-05-01 2025-05-31',
		'in May of 2025'                        => '2025-05-01 2025-05-31',
		'in May last year'                      => '2025-05-01 2025-05-31',
		'in December'                           => '2025-12-01 2025-12-31',
		'in Dec 2025'                           => '2025-12-01 2025-12-31',
		'last June'                             => '2025-06-01 2025-06-30',
		'last November'                         => '2025-11-01 2025-11-30',
		'this June'                             => '2026-06-01 2026-06-15',
		'this month'                            => '2026-06-01 2026-06-15',
		'last month'                            => '2026-05-01 2026-05-31',
		'month to date'                         => '2026-06-01 2026-06-15',
		'since January'                         => '2026-01-01 2026-06-15',
		'since May 2025'                        => '2025-05-01 2026-06-15',
		'since last month'                      => '2026-05-01 2026-06-15',
		'from March to May'                     => '2026-03-01 2026-05-31',
		'between March and May 2025'            => '2025-03-01 2025-05-31',
		'from November to February'             => '2025-11-01 2026-02-28',
		// a quarter, a half, a year
		'this quarter'                          => '2026-04-01 2026-06-15',
		'last quarter'                          => '2026-01-01 2026-03-31',
		'in Q1'                                 => '2026-01-01 2026-03-31',
		'in Q4'                                 => '2025-10-01 2025-12-31',
		'in Q3 2025'                            => '2025-07-01 2025-09-30',
		'in 2025 Q3'                            => '2025-07-01 2025-09-30',
		'in the third quarter of 2025'          => '2025-07-01 2025-09-30',
		'in the last quarter of 2025'           => '2025-10-01 2025-12-31',
		'in the first half of 2025'             => '2025-01-01 2025-06-30',
		'in the second half of last year'       => '2025-07-01 2025-12-31',
		'in H2 2025'                            => '2025-07-01 2025-12-31',
		'in 2025'                               => '2025-01-01 2025-12-31',
		'in the year 2025'                      => '2025-01-01 2025-12-31',
		'this year'                             => '2026-01-01 2026-06-15',
		'so far this year'                      => '2026-01-01 2026-06-15',
		'year to date'                          => '2026-01-01 2026-06-15',
		'last year'                             => '2025-01-01 2025-12-31',
		'since 2024'                            => '2024-01-01 2026-06-15',
		'after 2024'                            => '2025-01-01 2026-06-15',
		'from 2024 to 2025'                     => '2024-01-01 2025-12-31',
		'2024-2025'                             => '2024-01-01 2025-12-31',
		// so many days back from today, today among them
		'in the last 7 days'                    => '2026-06-09 2026-06-15',
		'in the last 30 days'                   => '2026-05-17 2026-06-15',
		'in the last two weeks'                 => '2026-06-02 2026-06-15',
		'in the last fortnight'                 => '2026-06-02 2026-06-15',
		'in the last 3 months'                  => '2026-03-16 2026-06-15',
		'in the past month'                     => '2026-05-16 2026-06-15',
		'in the past year'                      => '2025-06-16 2026-06-15',
		'this week'                             => '2026-06-15 2026-06-15',
		'last week'                             => '2026-06-08 2026-06-14',

		// a part of a month, a week, a season: not the month, not the year
		'in the first week of June'             => null,
		'in the last week of May'               => null,
		'in the second week of June 2025'       => null,
		'in the week of June 8'                 => null,
		'in week 23'                            => null,
		'on the first weekend of June'          => null,
		'last weekend'                          => null,
		'in the first 10 days of June'          => null,
		'in early June'                         => null,
		'in mid-June'                           => null,
		'in late May'                           => null,
		'at the end of May'                     => null,
		'at the start of 2026'                  => null,
		'in the first half of June'             => null,
		'in half of May'                        => null,
		'in the last 3 months of 2025'          => null,
		'last summer'                           => null,
		'in the summer of 2025'                 => null,
		'over the holidays'                     => null,
		'over Christmas'                        => null,
		'in fiscal 2025'                        => null,
		'in the financial year 2025'            => null,
		'in FY2025'                             => null,
		'in 2025/26'                            => null,
		// no beginning, or not known when
		'before June'                           => null,
		'before 5 June'                         => null,
		'until May'                             => null,
		'through May'                           => null,
		'by June'                               => null,
		'on Monday'                             => null,
		'last Friday'                           => null,
		'since Monday'                          => null,
		'on the 5th'                            => null,
		'since the 10th'                        => null,
		'two weeks ago'                         => null,
		'a year ago'                            => null,
		'three days ago'                        => null,
		'recently'                              => null,
		'in the last 24 hours'                  => null,
		'this morning'                          => null,
		'in the last few months'                => null,
		'in the last couple of weeks'           => null,
		'the month before last'                 => null,
		'this time last year'                   => null,
		'in the same week last year'            => null,
		// two readings
		'last March'                            => null,
		'in the last month'                     => null,
		'over the last year'                    => null,
		'from June 5'                           => null,
		'from March to October'                 => null,
		'around 5 June'                         => null,
		// a number beside a month that is no day of it, a day that is not in the calendar
		'in June 31'                            => null,
		'on 31 June'                            => null,
		'on June 45'                            => null,
		'on 30/02/2026'                         => null,
		'on Monday 5 June'                      => null,
		'from Monday 1 June to Saturday 5 June' => null,
		'on June 5 and 6'                       => null,
		'on 5 and 6 June'                       => null,
		'on the second of June'                 => null,
		'on 5 Jun 26'                           => null,
		// not these dates, or more than one
		'in 2025 except June'                   => null,
		'in May, not in June'                   => null,
		'in May and June'                       => null,
		'in May or June'                        => null,
		'in 2024 and 2025'                      => null,
		'this month and last month'             => null,
		'in June 2025 and 2026'                 => null,
		'per week in June'                      => null,
		'each month in 2025'                    => null,
		'in June by year'                       => null,
		// still to come
		'next month'                            => null,
		'next week'                             => null,
		'tomorrow'                              => null,
		'in November 2026'                      => null,
		'in 2027'                               => null,
		'on 20 June 2026'                       => null,
		// too old to be read as a year
		'in 1999'                               => null,
	);

	/** A business in the United States: the month first. */
	const AMERICAN = array(
		'on 05/06/2026'                      => '2026-05-06 2026-05-06',
		'on 5/6/2026'                        => '2026-05-06 2026-05-06',
		'on 5/6/26'                          => '2026-05-06 2026-05-06',
		'on 5/6'                             => '2026-05-06 2026-05-06',
		'on 05-06-2026'                      => '2026-05-06 2026-05-06',
		'since 5/6/2026'                     => '2026-05-06 2026-06-15',
		'from 5/6/2026 to 5/9/2026'          => '2026-05-06 2026-05-09',
		'5/6-5/9/2026'                       => '2026-05-06 2026-05-09',
		'on 12/11/2025'                      => '2025-12-11 2025-12-11',
		'on 05.06.2026'                      => null,   // nobody writes the month first with points
		'on 06/20/2026'                      => null,   // still to come
		'from 25/05/2026 to 05/06/2026'      => null,   // the first one says that this text writes the day first
		'before 5/6/2026'                    => null,
	);

	/** A business in the United Kingdom: the day first. */
	const BRITISH = array(
		'on 05/06/2026'                      => '2026-06-05 2026-06-05',
		'on 5/6/2026'                        => '2026-06-05 2026-06-05',
		'on 5/6/26'                          => '2026-06-05 2026-06-05',
		'on 5/6'                             => '2026-06-05 2026-06-05',
		'on 05-06-2026'                      => '2026-06-05 2026-06-05',
		'on 05.06.2026'                      => '2026-06-05 2026-06-05',
		'since 10/06/2026'                   => '2026-06-10 2026-06-15',
		'from 01/06/2026 to 07/06/2026'      => '2026-06-01 2026-06-07',
		'from 1/6 to 7/6'                    => '2026-06-01 2026-06-07',
		'between 25/05/2026 and 05/06/2026'  => '2026-05-25 2026-06-05',
		'1/6-7/6/2026'                       => '2026-06-01 2026-06-07',
		'on 12/11/2025'                      => '2025-11-12 2025-11-12',
		'from 05/25/2026 to 05/06/2026'      => null,   // the first one says that this text writes the month first
	);

	/** A business in Germany that bills in euros: the day first, with points. */
	const IN_EUROS = array(
		'on 05.06.2026'                      => '2026-06-05 2026-06-05',
		'on 5.6.2026'                        => '2026-06-05 2026-06-05',
		'on 5.6.26'                          => '2026-06-05 2026-06-05',
		'on 5. June 2026'                    => '2026-06-05 2026-06-05',
		'on 05/06/2026'                      => '2026-06-05 2026-06-05',
		'since 10.06.2026'                   => '2026-06-10 2026-06-15',
		'from 01.06.2026 to 07.06.2026'      => '2026-06-01 2026-06-07',
		'between 25.05.2026 and 05.06.2026'  => '2026-05-25 2026-06-05',
		'in 06.2026'                         => '2026-06-01 2026-06-15',
		'on 5.6'                             => null,   // a day, or five and a bit
	);

	/** A business that writes the year first: its format says nothing about 05/06/2026. */
	const YEAR_FIRST = array(
		'on 2026-06-05'                      => '2026-06-05 2026-06-05',
		'on 25/05/2026'                      => '2026-05-25 2026-05-25',
		'on 05/06/2026'                      => null,
		'on 05.06.2026'                      => null,
		'on 5/6'                             => null,
		'on 25/05/26'                        => null,   // or 2025, May 26
	);

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$GLOBALS['wpdb']                  = new ZDZ_Test_Empty_DB();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::UID => array( 'administrator' ) );
		$GLOBALS['zdz_test_current_user'] = self::UID;
		ZANA_Ledger_Access::$context      = function ( $uid ) { return array( 'user_id' => $uid, 'tier' => 'admin', 'revenue' => true, 'others' => true, 'own' => true ); };
		ZANA_Copy_First::reset();
		ZANA_Count_Words::$items = self::ITEMS;
		ZANA_Count_Route::reset();
		ZANA_Count_Route::$invoke = function ( $p ) {
			$n = 0;
			foreach ( self::SOLD as $day => $q ) {
				$n += $day >= $p['date_start'] && $day <= $p['date_end'] ? $q : 0;
			}
			return array( 'success' => true, 'error' => '', 'counts' => array( 'desk-lamp' => $n ), 'units_total' => $n, 'job_count' => 1, 'unclassified_lines' => 0, 'date_basis' => 'issued' );
		};
		$this->business( 'n/j/Y' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Business_Profile::flush();
		ZANA_Ledger_Periods::$now    = null;
		ZANA_Ledger_Periods::$tz     = null;
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger_Access::flush();
		ZANA_Count_Words::$items     = null;
		ZANA_Count_Route::$invoke    = null;
		ZANA_Count_Route::reset();
	}

	private function business( string $date_format, array $more = array() ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'date_format' => $date_format ) + $more );
		ZDZ_Business_Profile::flush();
	}

	/** "2026-06-05 2026-06-05", or null. */
	private static function days( ?array $p ): ?string {
		return $p ? $p[0] . ' ' . $p[1] : null;
	}

	/** One table, asked three ways: how many were sold, how much was sold, and a question the model answers from the figures. */
	private function check( array $table ): int {
		foreach ( $table as $when => $want ) {
			$q = "How many lamps did we sell $when?";
			$r = ZANA_Count_Words::read( $q );
			if ( 'each month in 2025' === $when ) {
				$this->assertSame( array( '2025-01-01 2025-12-31', array( 'month' ), true ), array( self::days( $r['period'] ), $r['by'], $r['whole'] ), $q );   // the year, with each month's own count beside it
			} elseif ( null !== $r && null === $want ) {
				$this->assertSame( array( true, false ), array( count( $r['periods'] ) > 1, $r['whole'] ), $q . ': two periods are two counts, never one' );
			} else {
				$this->assertSame( $want, self::days( $r['period'] ?? null ), $q );
				$this->assertSame( null !== $want, (bool) ( $r['whole'] ?? false ), $q . ': every word of it is known' );
			}
			$q = "How much did we sell $when?";
			$f = ZANA_Ledger_Answers::detect( $q );
			if ( 'each month in 2025' === $when ) {
				$this->assertSame( 'month', $f['group'], $q );   // one count is not twelve; the ledger's answer has a row for each
				continue;
			}
			if ( 'in June by year' === $when ) {
				$this->assertSame( array( 'year', array( 6, 6, 'June' ), null ), array( $f['group'], $f['each_year'], $f['period'] ), $q );   // the June of every year, a row for each (AssistantComparisonsTest)
				continue;
			}
			$this->assertSame( $want, self::days( $f['period'] ?? null ), $q );
			if ( null === $want ) {
				$this->assertSame( 'in 2024 and 2025' === $when ? array( 2024, 2025 ) : null, $f['years'] ?? null, $q );   // two whole years side by side
				$this->assertSame( 'in 2024 and 2025' === $when, null !== $f, $q . ': never answered for all time' );
			}
		}
		return count( $table );
	}

	public function test_every_business_gets_these_dates_or_no_answer(): void {
		$n = $this->check( self::EVERYWHERE );
		$this->assertGreaterThanOrEqual( 150, $n );
		foreach ( array( 'j/n/Y', 'j.n.Y', 'Y-m-d' ) as $format ) {
			$this->business( $format );
			$this->check( self::EVERYWHERE );
		}
	}

	public function test_a_date_in_figures_is_read_the_way_the_business_writes_its_own(): void {
		$this->check( self::AMERICAN );
		$this->business( 'j/n/Y' );
		$this->check( self::BRITISH );
		$this->business( 'j.n.Y' );
		$this->check( self::IN_EUROS );
		$this->business( 'Y-m-d' );
		$this->check( self::YEAR_FIRST );
	}

	/** The chat's model gets the figures of the same days, and none when the days are not known. */
	public function test_the_model_gets_the_figures_of_those_days_or_none(): void {
		$get = function ( string $q ): array { return array_map( function ( $r ) { return $r['p'][0] . ' ' . $r['p'][1]; }, ZANA_Copy_First::ranges( $q ) ); };
		foreach ( self::EVERYWHERE + self::AMERICAN as $when => $want ) {
			if ( null !== $want ) {
				$this->assertSame( array( $want ), $get( "How were sales $when, and what should we change?" ), $when );
			}
		}
		$two = array(   // two times are two sets of figures
			'in May and June'           => array( '2026-05-01 2026-05-31', '2026-06-01 2026-06-15' ),
			'in May or June'            => array( '2026-05-01 2026-05-31', '2026-06-01 2026-06-15' ),
			'in 2024 and 2025'          => array( '2024-01-01 2024-12-31', '2025-01-01 2025-12-31' ),
			'this month and last month' => array( '2026-06-01 2026-06-15', '2026-05-01 2026-05-31' ),
			'each month in 2025'        => array( '2025-01-01 2025-12-31' ),   // the block has the months
		);
		foreach ( self::EVERYWHERE as $when => $want ) {
			if ( null === $want ) {
				$this->assertSame( $two[ $when ] ?? array(), $get( "How were sales $when, and what should we change?" ), $when );
			}
		}
	}

	public function test_may_is_a_month_unless_it_is_the_verb(): void {
		$get = function ( string $q, array $before = array() ): array {
			return array_values( array_unique( array_map( function ( $r ) { return $r['p'][2]; }, ZANA_Copy_First::ranges( $q, array_map( function ( $m ) { return array( 'role' => 'user', 'content' => $m ); }, $before ) ) ) ) );
		};
		$this->assertSame( array( 'May 2026' ), $get( 'How were May sales?' ) );
		$this->assertSame( array( 'May 2026' ), $get( 'Total May revenue' ) );
		$this->assertSame( array( 'May 2026' ), $get( 'How was May?' ) );
		$this->assertSame( array( 'May 2026', 'April 2026' ), $get( 'How were sales, May vs April?' ) );
		$this->assertSame( array( 'May 2026', 'April 2026' ), $get( 'How did May sales compare to April?' ) );
		$this->assertSame( array( 'May 2026', 'April 2026' ), $get( 'Was May better than April for sales?' ) );
		$this->assertSame( array( 'May 2026' ), $get( 'How were May sales?', array( 'How were April sales?' ) ), 'never the month of the question before' );
		$this->assertSame( array( 'May 2026' ), $get( 'What about May?', array( 'How were April sales?' ) ) );
		$this->assertSame( array(), $get( 'What sales may we expect?' ) );
		$this->assertSame( array( 'April 2026' ), $get( 'May I see how sales went in April?' ) );
		$this->assertSame( array(), $get( 'Which customers may leave us after what we sold in April?' ), 'the month or the verb: not known' );
		$this->assertSame( '2025-01-01 2025-12-31', self::days( ZANA_Ledger_Answers::detect( 'May I see sales for 2025?' )['period'] ) );
	}

	public function test_a_time_that_was_not_understood_borrows_none(): void {
		$get = function ( string $q, array $before ): array {
			return array_map( function ( $r ) { return $r['p'][0] . ' ' . $r['p'][1]; }, ZANA_Copy_First::ranges( $q, array_map( function ( $m ) { return array( 'role' => 'user', 'content' => $m ); }, $before ) ) );
		};
		$this->assertSame( array( '2026-04-01 2026-04-30' ), $get( 'and which towns sold best?', array( 'How were April sales?' ) ) );
		$this->assertSame( array(), $get( 'and sales in the first week of June?', array( 'How were April sales?' ) ), 'not the April of the question before' );
		$this->assertSame( array(), $get( 'and sales next month?', array( 'How were April sales?' ) ) );
		$this->assertSame( array(), $get( 'and which towns sold best?', array( 'How were April sales?', 'How were sales in the first week of June?' ) ), 'the question before was about days nobody could read: no older ones stand in for them' );
	}

	public function test_the_model_is_told_when_the_dates_could_not_be_read(): void {
		$t = ZANA_Copy_First::data_context( array( 'text' => 'EARLIER' ), 'How were sales in the first week of June, and why?', self::UID )['text'];
		$this->assertStringContainsString( "EARLIER\n\n=== DATES ===", $t );
		$this->assertStringContainsString( 'no figures for exactly those dates', $t );
		$this->assertStringNotContainsString( 'COMPANY-WIDE and exact', $t );
		foreach ( array( 'good morning', 'What should we do on Monday?', 'thanks, see you next week' ) as $q ) {
			$this->assertSame( array( 'text' => 'x' ), ZANA_Copy_First::data_context( array( 'text' => 'x' ), $q, self::UID ), $q );
		}
		$this->assertTrue( ZANA_Turn_Planner::wants( 'How did the first week of June go?' ), 'a time code cannot place is for the planner' );
	}

	/* ── counts, answered whole ───────────────────────────────────────────── */

	public function test_a_count_is_of_the_days_asked_about(): void {
		$say = function ( string $q, array $h = array() ): string {
			ZANA_Count_Route::reset();
			return (string) strtok( (string) ZANA_Count_Route::route( self::UID, $q, $h ), "\n" );
		};
		foreach ( array(
			'How many lamps did we sell on 5 June?'                => '**Desk lamp, sold on June 5, 2026: 2**',
			'How many lamps did we sell since 10 June?'            => '**Desk lamp, sold since June 10, 2026 (Jun 10 to Jun 15, 2026): 30**',
			'How many lamps did we sell from 1 June to 7 June?'    => '**Desk lamp, sold from Jun 1 to Jun 7, 2026: 2**',
			'How many lamps did we sell last June?'                => '**Desk lamp, sold in June 2025: 7**',
			'How many lamps did we sell on 05/06/2026?'            => '**Desk lamp, sold on May 6, 2026: 4**',
			'How many lamps did we sell in the first half of 2026?' => '**Desk lamp, sold in the first half of 2026 so far (Jan 1 to Jun 15, 2026): 546**',
			'How many lamps did we sell in June?'                  => '**Desk lamp, sold in June 2026 so far: 42**',
			'How many lamps did we sell in the first week of June?' => '',
			'How many lamps did we sell each month in 2026?'       => '**Desk lamp, sold in 2026 so far: 546**',   // with a row for each month, when the counting app gives them (AssistantCountPartsTest)
			'How many lamps did we sell in the first week of June by month?' => '',
			'How many lamps did we sell in May and June?'          => '',
			'How many of the 5 lamps did we sell in June?'         => '',
		) as $q => $want ) {
			$this->assertSame( $want, $say( $q ), $q );
		}
		$h = array( array( 'role' => 'user', 'content' => 'How many lamps did we sell in June?' ), array( 'role' => 'assistant', 'content' => (string) ZANA_Count_Route::route( self::UID, 'How many lamps did we sell in June?' ) ) );
		$this->assertSame( '**Desk lamp, sold on June 9, 2026: 10**', $say( 'and on 9 June?', $h ) );
		$this->assertSame( '**Desk lamp, sold on May 6, 2026: 4**', $say( 'what about 5/6/2026?', $h ) );
		$this->assertSame( '', $say( 'and in the first week?', $h ) );
		$this->business( 'j/n/Y' );
		$this->assertSame( '**Desk lamp, sold on 5 June 2026: 2**', $say( 'How many lamps did we sell on 05/06/2026?' ), 'and says it the way the business writes' );
	}

	public function test_a_question_in_spanish_keeps_to_the_same_rule(): void {
		$get = function ( string $q ): ?string { return self::days( ZANA_Count_Words::read( $q )['period'] ?? null ); };
		$this->assertSame( '2026-05-01 2026-05-31', $get( '¿Cuántas lámparas vendimos en mayo?' ) );
		$this->assertSame( '2026-05-01 2026-05-31', $get( '¿Cuántas lámparas vendimos en el mes de mayo?' ) );
		$this->assertSame( '2025-01-01 2025-12-31', $get( '¿Cuántas lámparas vendimos en el año 2025?' ) );
		foreach ( array( 'el 5 de junio', 'el 05/06/2026', 'en la primera semana de junio', 'el junio pasado', 'del 1 al 7 de junio', 'por mes en la primera semana de junio' ) as $when ) {
			$this->assertNull( $get( "¿Cuántas lámparas vendimos $when?" ), $when );
		}
		$this->assertSame( '2025-01-01 2025-12-31', $get( '¿Cuántas lámparas vendimos por mes en 2025?' ), 'the year, and each month of it' );
	}

	/* ── the reader itself ────────────────────────────────────────────────── */

	public function test_a_size_a_fraction_and_a_document_number_are_no_dates(): void {
		$get = function ( string $q ) { return ZANA_Ledger_Periods::period_in( $q ); };
		$this->assertSame( 'June 2026 so far', $get( '12 x 24 shelves in june' )[2] );
		$this->assertSame( 'June 2026 so far', $get( '3/4 inch shelves in june' )[2] );
		$this->assertSame( 'June 2026 so far', $get( 'end tables in june' )[2] );
		$this->assertSame( 'December 2025', $get( 'christmas lights in december' )[2] );
		$this->assertNull( $get( 'invoice 2024-118' ) );
		$this->assertFalse( $get( 'estimate 2025' ), 'a number, or the year' );
		$this->assertSame( array( '2026-05-01', '2026-05-31', 'May 2026' ), $get( 'how many days do customers take to pay in may' ), 'days that are measured' );
		$this->assertSame( array( 6, 6, 'June' ), ZANA_Ledger_Answers::detect( 'June sales by year' )['each_year'], 'every June, not this one' );
		$this->assertNull( ZANA_Ledger_Answers::detect( 'sales vs the same week last year' ) );
	}

	public function test_two_periods_that_belong_together_get_the_right_years(): void {
		$get = function ( string $q ): array { return array_column( ZANA_Ledger_Periods::named( $q ), 2 ); };
		$this->assertSame( array( 'June 2025' ), $get( 'how were june sales in 2025' ) );
		$this->assertSame( array( 'June 2025' ), $get( 'in 2025, how were june sales' ) );
		$this->assertSame( array( 'June 2026 so far', 'June 2025' ), $get( 'how do june sales compare to june 2025' ) );
		$this->assertSame( array( 'March 2024', 'April 2024' ), $get( 'march and april 2024' ) );
		$this->assertSame( array( 'Mar 1 – May 31, 2024' ), $get( 'march, april and may 2024' ) );
		$this->assertSame( array( 'May 2026', 'June 2026 so far' ), $get( 'the difference between may and june' ) );
		$this->assertSame( array( 'Q1 2026', 'Q4 2025' ), $get( 'q1 vs q4' ) );
		$this->assertSame( array( 'June 2025', 'June 2026 so far' ), $get( 'compare june 2025 to june 2026' ), 'two months, not the year between them' );
		$this->assertSame( array( 'July 2025' ), $get( 'we plan july. how were sales in july last year' ) );
		$this->assertSame( array( 'May 2026' ), $get( 'how many estimates from may are still open today' ) );
		$this->assertSame( array(), $get( 'we opened in march 2025. how have sales been since then' ) );
		foreach ( array( 'june 2025 vs 2026', 'june vs 2025', 'march 2025 and april', 'june and july', 'how were may sales against our record in june 2019' ) as $q ) {
			$this->assertSame( array(), $get( $q ), $q );
			$this->assertTrue( ZANA_Ledger_Periods::unclear( $q ), $q );
		}
	}

	public function test_a_person_named_after_a_month_is_not_the_month(): void {
		ZANA_Ledger_Access::$reps = array( 'AB' => 'April Example', 'CD' => 'Casey Doe' );
		ZANA_Ledger_Access::flush();
		$f = ZANA_Ledger_Answers::detect( 'How much did we sell in April?' );
		$this->assertSame( array( array(), '2026-04-01 2026-04-30' ), array( $f['reps'], self::days( $f['period'] ) ) );
		$this->assertNull( ZANA_Ledger_Answers::detect( 'How much did April sell?' ), 'the person, or the month' );
		$this->assertSame( array( 'AB' ), ZANA_Ledger_Answers::detect( 'How much did April Example sell this year?' )['reps'] );
	}

	/** "About June 5", "not counting June", "this month and last": none of them is read as the nearest thing. */
	public function test_a_word_that_turns_a_date_round_leaves_it_unread(): void {
		foreach ( array( 'since about june 5', 'from about may 1', 'older than june 5', 'not counting june', 'anything but june', 'approx. june 5', 'shortly after june 5', 'in june/25', 'since june/5', 'since june or so', 'june 5ish', 'at the same time last year' ) as $said ) {
			$this->assertFalse( ZANA_Ledger_Periods::period_in( "how were sales $said" ), $said );
			$this->assertSame( array(), ZANA_Ledger_Periods::named( "how were sales $said" ), $said );
		}
		$get = static function ( string $q ): array { return array_map( static function ( $p ) { return $p[0] . ' ' . $p[1]; }, ZANA_Ledger_Periods::named( $q ) ); };
		$this->assertSame( array( '2026-06-08 2026-06-15' ), $get( 'sales on or after june 8' ) );
		$this->assertSame( array( '2026-06-01 2026-06-15', '2026-05-01 2026-05-31' ), $get( 'sales this month and last' ) );
		$this->assertSame( array( '2025-01-01 2025-12-31', '2026-01-01 2026-06-15' ), $get( 'sales last year vs this' ) );
		$this->assertSame( array( '2026-06-01 2026-06-15', '2025-06-01 2025-06-30' ), $get( 'sales this month and last june' ) );
		foreach ( array( 'what about june 5?', 'how about june 5?', 'tell me about june 5' ) as $q ) {
			$this->assertSame( array( '2026-06-05 2026-06-05' ), $get( $q ), $q );
		}
	}

	/** The site's own first day of the week (Settings > General). */
	public function test_a_week_begins_on_the_sites_own_day(): void {
		$get = static function ( string $q ): array { $p = ZANA_Ledger_Periods::period_in( $q ); return array( $p[0], $p[1], $p[2] ); };
		$this->assertSame( array( '2026-06-15', '2026-06-15', 'this week (from Monday)' ), $get( 'sales this week' ) );
		$GLOBALS['zdz_test_options']['start_of_week'] = 0;
		$this->assertSame( array( '2026-06-14', '2026-06-15', 'this week (from Sunday)' ), $get( 'sales this week' ) );
		$this->assertSame( array( '2026-06-07', '2026-06-13', 'last week (Sunday to Saturday)' ), $get( 'sales last week' ) );
		$this->assertSame( array( '2026-06-21', '2026-06-27' ), array_slice( ZANA_Ledger_Answers::detect( 'how much is due next week' )['period'], 0, 2 ) );
		$this->assertSame( array( '2026-06-07', '2026-06-08' ), array_slice( ZANA_Ledger_Answers::periods( ZANA_Ledger_Answers::detect( 'sales this week vs last week' ) )[1], 0, 2 ) );
		$GLOBALS['zdz_test_options']['start_of_week'] = 'sunday';
		$this->assertSame( 7, ZANA_Ledger_Periods::week_start(), 'what WordPress reads as 0' );
		$GLOBALS['zdz_test_options']['start_of_week'] = 9;
		$this->assertSame( 1, ZANA_Ledger_Periods::week_start() );
	}

	/** Accepted estimates that were never invoiced: the same dates, and a word at the top when they could not be read. */
	public function test_the_list_of_estimates_to_invoice_reads_the_same_dates(): void {
		$w = function ( string $q ): array { return array_slice( ZANA_Billing_Gaps::window_from( $q ), 0, 3 ); };
		$this->assertSame( array( '2026-06-05', '2026-06-15', 'since June 5, 2026 (Jun 5 to Jun 15, 2026)' ), $w( 'accepted estimates not invoiced since June 5' ) );
		$this->assertSame( array( '2026-03-16', '2026-06-15', 'in the last 3 months (Mar 16 to Jun 15, 2026)' ), $w( 'accepted estimates not invoiced in the last 3 months' ) );
		$this->assertSame( array( '2026-03-01', '2026-06-15' ), array_slice( $w( 'accepted estimates not invoiced since the start of March' ), 0, 2 ) );
		$this->assertSame( array( '1990-01-01', '2026-06-15', 'at any time' ), $w( 'accepted estimates that were never invoiced, all time' ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'invoices', 'estimates' ) as $k ) {
			$state[ $k ] = array( 'done' => true, 'rows' => 1, 'last_ok' => $now );
		}
		update_option( ZANA_Ledger::STATE_OPTION, array_replace_recursive( ZANA_Ledger::state(), $state ) );
		ZANA_Billing_Gaps::$now           = null;
		ZANA_Billing_Gaps::$estimates     = function () { return array(); };
		ZANA_Billing_Gaps::$customer_docs = function () { return array(); };
		$a = ZANA_Billing_Gaps::accepted_answer( self::UID, 'which accepted estimates were not invoiced in the first week of June' );
		$this->assertSame( 0, strpos( $a, 'I couldn\'t read the time period in the question, so this covers the last 18 months.' ), $a );
		$this->assertStringNotContainsString( 'couldn\'t read', ZANA_Billing_Gaps::accepted_answer( self::UID, 'which accepted estimates were never invoiced' ) );
	}
}
