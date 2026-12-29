<?php
/**
 * The days a question about a list names (ZANA_Date_Window), as "which accepted estimates were never invoiced ...?" asks for
 * them (ZANA_Billing_Gaps::window_from()): the right days, or "cannot be read", and never the nearest thing.
 *
 *   - several hundred wordings, each in five ways to ask (support/assistant-date-wordings.txt), and whole questions
 *     (support/assistant-date-questions.txt);
 *   - 6/5 is read the way the business writes its own dates, a week begins on its own day, its towns and its products may
 *     have a month in their names;
 *   - today is the site's own day: at 8 in the evening of a month's last day it is still that month;
 *   - when the dates cannot be read, the answer says so first.
 *
 * Today is Monday, 15 June 2026. Invented names only.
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
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once ZANA_DIR . 'includes/class-zana-staff-pay.php';

final class AssistantDateWindowTest extends TestCase {

	const TODAY = '2026-06-15';

	/** Other ways to ask for the same days. */
	const ASKED = array(
		'accepted but not invoiced %s',
		'Which estimates were approved %s but never invoiced?',
		'Show me accepted lamp estimates in Marville %s that were never invoiced',
		'%s: accepted estimates over $500 never invoiced',
	);

	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		$this->business( 'n/j/Y' );
		ZANA_Ledger_Periods::$now     = gmmktime( 15, 0, 0, 6, 15, 2026 );
		ZANA_Ledger_Answers::$cities  = array( 'Marville', 'Springfield' );
		ZANA_Staff_Pay::$products     = array( 'lamp', 'lamps', 'shelf', 'shelves', 'table', 'tables' );
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		ZANA_Staff_Pay::$products = null;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
	}

	private function business( string $date_format, int $week = 1 ): void {
		$GLOBALS['zdz_test_options'] = array( 'zdz_business_profile' => array( 'locale' => array( 'date_format' => $date_format ) ), 'start_of_week' => $week );
		ZDZ_Business_Profile::flush();
	}

	/** "2026-06-05 2026-06-15", 'F' (cannot be read) or '-' (none is named). */
	private static function days( string $question ): string {
		$w = ZANA_Billing_Gaps::window_from( $question );
		return $w[3] ? $w[0] . ' ' . $w[1] : ( $w[4] ? 'F' : '-' );
	}

	/** @return string[] wording => days */
	private static function listed( string $file ): array {
		$out = array();
		foreach ( file( __DIR__ . '/support/' . $file, FILE_IGNORE_NEW_LINES ) as $line ) {
			if ( '' !== trim( $line ) && '#' !== $line[0] ) {
				list( $said, $want ) = explode( ' | ', $line );
				$out[ trim( $said ) ] = trim( $want );
			}
		}
		return $out;
	}

	public function test_the_days_of_every_wording(): void {
		$all   = self::listed( 'assistant-date-wordings.txt' );
		$wrong = array();
		foreach ( $all as $said => $want ) {
			$got = self::days( "Which accepted estimates were never invoiced $said?" );
			if ( $got !== $want ) {
				$wrong[] = "$said: $got, not $want";
			}
		}
		$this->assertSame( array(), $wrong );
		$this->assertGreaterThanOrEqual( 400, count( $all ) );
	}

	/** Whatever stands around them the days are the same, or they cannot be read; never other days. */
	public function test_the_same_days_in_other_ways_to_ask(): void {
		$wrong = array();
		$n     = 0;
		foreach ( self::listed( 'assistant-date-wordings.txt' ) as $said => $want ) {
			if ( in_array( $said, array( 'within 30 days', 'this morning' ), true ) ) {
				continue;   // "approved within 30 days" and "approved this morning" name their days
			}
			foreach ( self::ASKED as $way ) {
				$got = self::days( sprintf( $way, $said ) );
				$n  += $got === $want ? 1 : 0;
				if ( $got !== $want && 'F' !== $got ) {
					$wrong[] = sprintf( $way, $said ) . ": $got, not $want";
				}
			}
		}
		$this->assertSame( array(), $wrong );
		$this->assertGreaterThan( 1700, $n, 'and hardly any of them cannot be read' );
	}

	public function test_whole_questions(): void {
		$wrong = array();
		foreach ( self::listed( 'assistant-date-questions.txt' ) as $q => $want ) {
			$got = self::days( $q );
			if ( $got !== $want ) {
				$wrong[] = "$q: $got, not $want";
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/** @dataProvider businesses */
	public function test_a_date_in_figures_is_read_the_way_the_business_writes_its_own( string $format, array $table ): void {
		$this->business( $format );
		foreach ( $table as $said => $want ) {
			$this->assertSame( $want, self::days( "accepted but not invoiced $said" ), "$format: $said" );
		}
	}

	public function businesses(): array {
		$since = static function ( string $day ): string { return $day . ' ' . self::TODAY; };
		return array(
			'the day first'         => array( 'j/n/Y', array(
				'since 5/6' => $since( '2026-06-05' ), 'since 5/6/2026' => $since( '2026-06-05' ), 'since 5/6/26' => $since( '2026-06-05' ), 'since 05.06.2026' => $since( '2026-06-05' ), 'since 5-6' => $since( '2026-06-05' ),
				'on 5/6/2026' => '2026-06-05 2026-06-05', 'from 1/5 to 15/5' => '2026-05-01 2026-05-15', '1/5-15/5' => '2026-05-01 2026-05-15', '1/5/26-31/5/26' => '2026-05-01 2026-05-31', 'between 25/5 and 5/6' => '2026-05-25 2026-06-05',
				'from 01.05.2026 to 15.05.2026' => '2026-05-01 2026-05-15', '01.05.2026-15.05.2026' => '2026-05-01 2026-05-15', 'before 1/6' => '2024-11-30 2026-05-31', 'since 12/11' => $since( '2025-11-12' ), 'since 5/25/2026' => $since( '2026-05-25' ),
				'from 5/25 to 5/6' => 'F', 'on 5.6' => 'F', 'since 2026-06-05' => $since( '2026-06-05' ), 'since June 5' => $since( '2026-06-05' ), 'since 5 June' => $since( '2026-06-05' ),
			) ),
			'the month first'       => array( 'm/d/Y', array(
				'since 5/6' => $since( '2026-05-06' ), 'since 5/6/2026' => $since( '2026-05-06' ), 'since 25/5' => $since( '2026-05-25' ), 'since 5.6.2026' => 'F', 'from 25/5 to 6/5' => 'F', 'from 5/25 to 6/5' => '2026-05-25 2026-06-05',
			) ),
			'the year first'        => array( 'Y-m-d', array(
				'since 5/6' => 'F', 'since 25/5' => $since( '2026-05-25' ), 'since 25/5/2026' => $since( '2026-05-25' ), 'since 25/5/26' => 'F', 'since 5.6.2026' => 'F', 'since 2026-06-05' => $since( '2026-06-05' ), 'since 2026/06/05' => $since( '2026-06-05' ), 'since June 5' => $since( '2026-06-05' ),
			) ),
		);
	}

	public function test_a_week_begins_on_the_businesss_own_day(): void {
		$this->business( 'n/j/Y', 0 );
		$this->assertSame( '2026-06-14 2026-06-15', self::days( 'accepted but not invoiced this week' ) );
		$this->assertSame( '2026-06-07 2026-06-13', self::days( 'accepted but not invoiced last week' ) );
		$this->assertSame( '2026-06-07 2026-06-13', self::days( 'accepted but not invoiced in the week of June 10' ) );
		$this->assertSame( '2026-06-07 2026-06-15', self::days( 'accepted but not invoiced since last week' ) );
		$this->assertStringContainsString( 'last week (Sunday to Saturday)', ZANA_Billing_Gaps::window_from( 'accepted but not invoiced last week' )[2] );
		$this->business( 'n/j/Y', 6 );
		$this->assertSame( '2026-06-13 2026-06-15', self::days( 'accepted but not invoiced this week' ) );
	}

	/** A town or a product with a month in its name says nothing about time. */
	public function test_a_month_in_the_name_of_a_town_or_a_product(): void {
		$this->assertSame( 'F', self::days( 'accepted estimates in June Lake never invoiced' ) );
		ZANA_Ledger_Answers::$cities = array( 'June Lake', 'Marville' );
		$this->assertSame( '-', self::days( 'accepted estimates in June Lake never invoiced' ) );
		$this->assertSame( '2026-05-01 2026-05-31', self::days( 'accepted estimates in June Lake in May never invoiced' ) );
		ZANA_Staff_Pay::$products = array( 'march table', 'day bed' );
		$this->assertSame( '-', self::days( 'accepted march table estimates never invoiced' ) );
		$this->assertSame( '2026-06-05 2026-06-15', self::days( 'accepted march table estimates never invoiced since June 5' ) );
		$this->assertSame( '-', self::days( 'accepted estimates for 12 day beds never invoiced' ) );
	}

	/** At 8 in the evening here, London is in tomorrow. */
	public function test_today_is_the_sites_own_day(): void {
		$asked = array( 'this month' => '2026-05-01 2026-05-31', 'today' => '2026-05-31 2026-05-31', 'since the 30th' => '2026-05-30 2026-05-31', 'last month' => '2026-04-01 2026-04-30', 'in the last 7 days' => '2026-05-25 2026-05-31', 'this week' => '2026-05-25 2026-05-31', 'in May' => '2026-05-01 2026-05-31', 'in June' => '2025-06-01 2025-06-30' );
		$ten   = array( 'America/New_York' => gmmktime( 0, 0, 0, 6, 1, 2026 ), 'Australia/Sydney' => gmmktime( 10, 0, 0, 5, 31, 2026 ), 'Europe/Berlin' => gmmktime( 18, 0, 0, 5, 31, 2026 ) );
		foreach ( $ten as $zone => $evening ) {
			ZANA_Ledger_Periods::$tz  = new DateTimeZone( $zone );
			ZANA_Ledger_Periods::$now = $evening;   // 8 in the evening of 31 May, there
			foreach ( $asked as $said => $want ) {
				$this->assertSame( $want, self::days( "estimates accepted $said and never invoiced" ), "$zone: $said" );
			}
			$this->assertSame( array( '2026-05-01', '2026-05-31' ), array_slice( ZANA_Ledger_Answers::detect( 'how much did we sell this month' )['period'], 0, 2 ), $zone );
			$this->assertSame( array( '2026-05-31', '2026-05-31' ), array_slice( ZANA_Ledger_Answers::detect( 'how much did we sell today' )['period'], 0, 2 ), $zone );
			$this->assertSame( array( array( '2026-05-25', '2026-05-31' ), array( '2025-05-26', '2025-06-01' ) ), array_map( static function ( $p ) { return array_slice( $p, 0, 2 ); }, ZANA_Ledger_Answers::periods( ZANA_Ledger_Answers::detect( 'sales this week vs the same week last year' ) ) ), $zone );
		}
	}

	public function test_the_words_say_which_days_they_are(): void {
		$say = static function ( string $q ): string { return ZANA_Billing_Gaps::window_from( 'accepted but not invoiced ' . $q )[2]; };
		$this->assertSame( 'since June 5, 2026 (Jun 5 to Jun 15, 2026)', $say( 'since June 5' ), 'as every other answer says it' );
		$this->assertSame( 'since Jun 5, 2026', $say( 'since the 5th' ) );
		$this->assertSame( 'from Jun 5 to Jun 12, 2026', $say( 'June 5 to 12' ) );
		$this->assertSame( 'from Jun 5, 2026 to Jun 12, 2026', $say( 'between the 5th and the 12th' ) );
		$this->assertSame( 'in the 18 months up to Jun 4, 2026', $say( 'before June 5' ) );
		$this->business( 'j/n/Y' );
		$this->assertSame( 'in the 18 months up to 4 Jun 2026', $say( 'before 5 June' ) );
	}

	/** The answer: a word at the top when the dates could not be read, and none when no date is named. */
	public function test_the_answer_says_first_that_the_dates_could_not_be_read(): void {
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'invoices', 'estimates' ) as $k ) {
			$state[ $k ] = array( 'done' => true, 'rows' => 1, 'last_ok' => $now );
		}
		update_option( ZANA_Ledger::STATE_OPTION, array_replace_recursive( ZANA_Ledger::state(), $state ) );
		ZANA_Billing_Gaps::$now           = null;
		ZANA_Billing_Gaps::$customer_docs = function () { return array(); };
		$asked                            = array();
		ZANA_Billing_Gaps::$estimates     = function ( $from, $to ) use ( &$asked ) { $asked = array( $from, $to ); return array(); };
		$say = static function ( string $q ): string { return (string) strtok( ZANA_Billing_Gaps::accepted_answer( 7, $q ), "\n" ); };
		$sorry = 'I couldn\'t read the time period in the question, so this covers the last 18 months.';
		foreach ( array( 'around June 5', 'in early June', 'since Christmas', 'not counting June', 'in FY2025', 'in jume' ) as $when ) {
			$this->assertSame( $sorry, $say( "accepted estimates never invoiced $when" ), $when );
			$this->assertSame( array( '2024-12-16', self::TODAY ), $asked, $when );
		}
		foreach ( array( 'accepted estimates never invoiced', 'accepted estimates that need to be invoiced this week, never invoiced so far', 'accepted estimates for June Example never invoiced' ) as $q ) {
			$this->assertNotSame( $sorry, $say( $q ), $q );
		}
		$this->assertSame( 'No accepted estimate since Jun 5, 2026 is left un-invoiced in the billing system.', $say( 'accepted estimates never invoiced since the 5th' ) );
		$this->assertSame( array( '2026-06-05', self::TODAY ), $asked );
	}

	/** Any text gives days that exist, in order and not to come, or none; and never a warning. */
	public function test_no_text_gives_days_that_cannot_be(): void {
		mt_srand( 11 );
		$w = explode( ' ', "accepted estimates never invoiced since from to until before after between and or in on at the of last this next first second week month quarter year june may march 5 12 31 5th 2025 2026 6/5 13/45 2026-06-05 2026-13-40 q3 h1 half early late days weeks 30 60 ago old than older no more less over under \$500 5k , . ; - / ( ) ' today yesterday now friday monday spring not except around by per through + -> 5.6. 5/6/26 '25 0 99999 \xc3\xa9 \xc2\xab \xc2\xbb & % ? ever back beginning start end" );
		$order = array( 'n', 'j', '' );
		for ( $i = 0; $i < 2000; $i++ ) {
			$q = '';
			for ( $k = mt_rand( 1, 18 ); $k > 0; $k-- ) {
				$q .= $w[ mt_rand( 0, count( $w ) - 1 ) ] . ' ';
			}
			$r = ZANA_Date_Window::read( $q, self::TODAY, array( 'order' => $order[ $i % 3 ], 'week' => 1 + $i % 7 ) );
			if ( is_array( $r ) ) {
				$this->assertTrue( $r[0] <= $r[1] && $r[1] <= self::TODAY && checkdate( (int) substr( $r[0], 5, 2 ), (int) substr( $r[0], 8, 2 ), (int) substr( $r[0], 0, 4 ) ), $q . ' => ' . implode( ' ', $r ) );
			}
		}
		foreach ( array( '', "\xff since june 5", str_repeat( 'since june 5 to ', 400 ) ) as $q ) {
			$this->assertNull( ZANA_Date_Window::read( $q, self::TODAY ) );
		}
	}
}
