<?php
/**
 * The line that says how old an answer's figures are (ZANA_Copy_Age), and when the billing system counts as down
 * (ZANA_Billing_Down):
 *
 *   - which failed reads are "it is down", for how long that is remembered, and what ends it;
 *   - the line in the business's own date and time format, found again after the page's language changes, printed once;
 *   - texts that are cut keep it whole, or its short form for a model;
 *   - an earlier answer in a question about pay: its figures are left out, its words, dates and lists stay;
 *   - which later answer repeats an old figure, and which read it again;
 *   - how old a copy may be.
 *
 * Invented data only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-service-breaker.php';
require_once ZANA_DIR . 'includes/class-zana-markers.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

final class ChatCopyAgeTest extends TestCase {

	const NOW = 1781535600; // 2026-06-15 15:00:00 UTC

	protected function setUp(): void {
		zdz_test_ldg_reset();
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage   = null;
		ZANA_Copy_Age::end();
		ZANA_Staff_Pay::$people      = array( 'riley' );
		ZANA_Staff_Pay::$town        = function (): bool { return false; };
		ZANA_Staff_Pay::$products    = array( 'lamp', 'lamps' );
		$GLOBALS['zdz_test_filters'] = array();
		zdz_test_ldg_as( 'owner' );
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage   = null;
		ZANA_Copy_Age::end();
		ZANA_Staff_Pay::$people      = null;
		ZANA_Staff_Pay::$town        = null;
		ZANA_Staff_Pay::$products    = null;
		ZANA_Staff_Pay::forget();
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger::$fb             = null;
		ZANA_Ledger::$ns             = null;
		$GLOBALS['zdz_test_filters'] = array();
		$GLOBALS['zdz_test_options'] = array();
	}

	private static function until(): int {
		return (int) ( $GLOBALS['zdz_test_options']['zdz_breaker_chat_billing_until'] ?? 0 );
	}

	/* ─────────────────────────── is it down ─────────────────────────── */

	public function test_what_counts_as_the_billing_system_being_down(): void {
		$why = function ( string $m ): string { return ZANA_Billing_Down::why( new RuntimeException( $m ) ); };
		foreach ( array( 'Billing read failed (HTTP 503)', 'Billing read failed (HTTP 429)', 'Billing read failed (HTTP 408)', 'Billing read failed: the answer held no list.', 'Operation timed out after 8001 milliseconds' ) as $m ) {
			$this->assertSame( 'down', $why( $m ), $m );
		}
		$this->assertSame( 'auth', $why( 'Billing read failed (HTTP 401)' ) );
		foreach ( array( 'Billing read failed (HTTP 400)', 'Billing read failed (HTTP 403)', 'Billing read failed (HTTP 404)' ) as $m ) {
			$this->assertSame( 'refused', $why( $m ), $m );
		}
		$this->assertSame( 'gone', $why( 'The billing system is not connected.' ), 'there is nothing to be down' );
	}

	public function test_a_failed_read_is_remembered_for_minutes_and_the_first_good_answer_ends_it(): void {
		$this->assertFalse( ZANA_Billing_Down::skip() );
		$t = time();
		$this->assertTrue( ZANA_Billing_Down::failed( new RuntimeException( 'Billing read failed (HTTP 503)' ) ) );
		$this->assertTrue( ZANA_Billing_Down::skip() );
		$this->assertEqualsWithDelta( $t + 180, self::until(), 2 );
		ZANA_Billing_Down::new_turn();
		$this->assertTrue( ZANA_Billing_Down::skip(), 'the next question goes without asking' );
		ZANA_Billing_Down::failed( new RuntimeException( 'Billing read failed (HTTP 503)' ), true );
		$this->assertEqualsWithDelta( $t + 900, self::until(), 2, 'the hourly read failed too' );
		ZANA_Billing_Down::ok();
		$this->assertFalse( ZANA_Billing_Down::skip() );
		$this->assertSame( 0, self::until() );
	}

	public function test_a_refused_sign_in_is_asked_again_at_the_next_question(): void {
		ZANA_Billing_Down::failed( new RuntimeException( 'Billing read failed (HTTP 401)' ), true );
		$this->assertTrue( ZANA_Billing_Down::skip(), 'not twice in one turn' );
		$this->assertTrue( ZANA_Billing_Down::refused_sign_in() );
		ZANA_Billing_Down::new_turn();
		$this->assertFalse( ZANA_Billing_Down::skip() );
		$this->assertSame( 0, self::until() );
		$this->assertTrue( ZANA_Billing_Down::failed( new RuntimeException( 'Billing read failed (HTTP 403)' ) ) );
		$this->assertTrue( ZANA_Billing_Down::skip() );
		ZANA_Billing_Down::new_turn();
		$this->assertFalse( ZANA_Billing_Down::skip(), 'a refused request the same' );
	}

	public function test_a_billing_system_that_is_not_connected_is_not_down(): void {
		ZANA_Ledger::$fb = new ZDZ_Test_Ldg_FB();
		$this->assertFalse( ZANA_Billing_Down::gone() );
		$this->assertFalse( ZANA_Billing_Down::failed( new RuntimeException( 'The billing system is not connected.' ) ) );
		$this->assertTrue( ZANA_Billing_Down::gone() );
		$this->assertFalse( ZANA_Billing_Down::skip(), 'there is nothing to wait for' );
		ZANA_Billing_Down::new_turn();
		$this->assertFalse( ZANA_Billing_Down::gone() );
		ZANA_Ledger::$fb = false;
		$this->assertTrue( ZANA_Billing_Down::gone() );
		ZANA_Billing_Down::met();
		$this->assertFalse( ZANA_Billing_Down::gone(), 'a read has just failed, so there is one' );
		ZANA_Billing_Down::ok();
		ZANA_Ledger::$staging = true;
		$this->assertFalse( ZANA_Billing_Down::gone(), 'a staging copy asks no provider' );
	}

	public function test_one_small_look_tells_whether_it_is_down(): void {
		$fb = new ZDZ_Test_Ldg_FB();
		$this->assertFalse( ZANA_Billing_Down::now(), 'a site without a billing connection has nothing that is down' );
		ZANA_Ledger::$fb = $fb;
		$this->assertFalse( ZANA_Billing_Down::now() );
		$this->assertFalse( ZANA_Billing_Down::now() );
		$this->assertCount( 1, $fb->calls, 'once in a turn' );
		$this->assertSame( array( 'date_min' => '2026-06-15', 'date_max' => '2026-06-15' ), $fb->calls[0][2] );
		ZANA_Billing_Down::new_turn();
		$fb->fail = true;
		$this->assertTrue( ZANA_Billing_Down::now() );
		$this->assertTrue( ZANA_Billing_Down::now() );
		$this->assertCount( 2, $fb->calls );
		ZANA_Billing_Down::ok();
		ZANA_Billing_Down::new_turn();
		ZANA_Ledger::$staging = true;
		$this->assertFalse( ZANA_Billing_Down::now(), 'a staging copy asks no provider' );
		$this->assertCount( 2, $fb->calls );
	}

	/* ─────────────────────────── how old a copy may be ─────────────────────────── */

	public function test_only_the_age_of_the_copy_is_set_aside_and_only_two_weeks_of_it(): void {
		$cov = function ( int $ago, array $more = array() ): array {
			$k = $more + array( 'rows' => 900, 'complete' => true, 'loaded_from' => 2020, 'caught_up_at' => gmdate( 'Y-m-d H:i:s', self::NOW - $ago ), 'last_error' => true, 'relabelling' => false );
			return array( 'invoices' => $k, 'estimates' => $k );
		};
		$year = array( '2026-01-01', '2026-06-15', '' );
		$why  = function ( array $c, $w = null, string $who = 'owner' ) use ( $year ): string { return ZANA_Copy_First::stale_why( 'invoices', $w ?? $year, zdz_test_ldg_ctx( $who ), $c, self::NOW ); };
		$this->assertSame( 'not fresh', ZANA_Copy_First::why_not( 'invoices', $year, zdz_test_ldg_ctx( 'owner' ), $cov( 5 * 3600 ), self::NOW ), 'on any other day' );
		$this->assertSame( '', $why( $cov( 5 * 3600 ) ) );
		$this->assertSame( '', $why( $cov( 14 * 86400 ) ) );
		$this->assertSame( 'not fresh', $why( $cov( 14 * 86400 + 1 ) ) );
		foreach ( array( 'sales', 'kiosk', 'demo', 'nobody' ) as $who ) {
			$this->assertSame( 'viewer', $why( $cov( 60 ), null, $who ), $who );
		}
		$this->assertSame( 'not complete', $why( $cov( 60, array( 'complete' => false ) ) ) );
		ZANA_Ledger_Rules::$override = array( 'history_from_year' => 2020 );
		ZANA_Ledger_Rules::flush();
		$this->assertSame( 'before the copy', $why( $cov( 60 ), array( '2015-01-01', '2015-12-31', '' ) ) );
		$this->assertSame( 'not fresh', $why( $cov( 2 * 86400 ), array( '2026-06-14', '2026-06-15', '' ) ), 'nothing of these days is in the copy' );
		$this->assertSame( '', $why( $cov( 2 * 86400 ), array( '2026-06-13', '2026-06-15', '' ) ), 'the day it reaches is, up to that moment' );
		$GLOBALS['zdz_test_options']['zana_copy_first'] = 'off';
		$this->assertSame( 'off', $why( $cov( 60 ) ) );
	}

	/** One range read in a turn about this question, with the copy six hours old: { how, why, rows }. */
	private function read_in_turn( string $ask, $fb, bool $turn = true ): array {
		$k = array( 'rows' => 3, 'complete' => true, 'loaded_from' => 2024, 'caught_up_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 6 * 3600 ), 'last_error' => false, 'relabelling' => false );
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage  = function () use ( $k ) { return array( 'invoices' => $k, 'estimates' => $k ); };
		ZANA_Ledger_Figures::$rows  = function () { return array( array( 'id' => 1, 'd' => '2026-05-04', 'amount' => 80 ) ); };
		ZANA_Ledger::$fb            = $fb;
		$GLOBALS['zdz_test_options']['zdz_breaker_chat_billing_until'] = 0;
		if ( $turn ) {
			ZANA_Copy_Age::begin( $ask );
		}
		$r = ZANA_Copy_First::read( 'invoices', array( '2026-05-01', '2026-05-31', 'May 2026' ), zdz_test_ldg_ctx( 'owner' ) );
		return array( $r['how'], $r['why'], count( $r['rows'] ) );
	}

	public function test_one_range_while_the_billing_system_is_down(): void {
		$fb       = new ZDZ_Test_Ldg_FB();
		$fb->fail = true;
		$this->assertSame( array( 'stale', 'not fresh', 1 ), $this->read_in_turn( 'How much did we sell in May?', $fb ) );
		$this->assertStringEndsWith( ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' ), ZANA_Copy_Age::finish( 'It was $80.00.', 'May: $80.00' ) );
		$this->assertSame( array( 'none', 'pay', 0 ), $this->read_in_turn( 'What about the porch in May?', $fb ), 'nobody can place it: it waits' );
		$this->assertSame( array( 'none', 'pay', 0 ), $this->read_in_turn( 'What do we owe the installers for May?', $fb ) );
		ZANA_Copy_Age::end();
		$this->assertSame( array( 'none', 'down', 0 ), $this->read_in_turn( '', $fb, false ), 'outside a turn nobody would say how old it is' );
	}

	public function test_an_answer_without_a_list_is_never_none(): void {
		$page = new class() {
			public function list_page( string $resource, array $search, int $page = 1, int $timeout = 30 ): array { return array( 'pages' => 1 ); }
		};
		$this->assertSame( array( 'stale', 'not fresh', 1 ), $this->read_in_turn( 'How much did we sell in May?', $page ) );
	}

	public function test_an_answer_with_figures_from_both_says_some_of_them(): void {
		ZANA_Ledger::$fb = new ZDZ_Test_Ldg_FB();
		ZANA_Copy_Age::begin( 'How much did we sell in May?' );
		ZANA_Copy_Age::used( self::NOW - 6 * 3600 );
		ZANA_Copy_Age::used( self::NOW - 30 * 3600 );
		ZANA_Copy_Age::read_live();
		$this->assertStringEndsWith( ZANA_Copy_Age::line( 'Sun, Jun 14, 9:00 am UTC', 'some' ), ZANA_Copy_Age::finish( 'It was $80.00.', '' ), 'and the oldest of the times' );
	}

	/* ─────────────────────────── the line ─────────────────────────── */

	public function test_the_line_is_written_the_way_the_business_writes_dates_and_times(): void {
		$t = self::NOW - 6 * 3600;
		$this->assertSame( 'Mon, Jun 15, 9:00 am UTC', ZANA_Copy_Age::when( $t ) );
		ZANA_Ledger_Periods::$tz = new DateTimeZone( 'America/New_York' );
		$this->assertSame( 'Mon, Jun 15, 5:00 am EDT', ZANA_Copy_Age::when( $t ) );
		$line = ZANA_Copy_Age::line( ZANA_Copy_Age::when( $t ), 'some' );
		$this->assertStringContainsString( 'so some of its figures here are from the site\'s own copy, complete up to Mon, Jun 15, 5:00 am EDT.', $line );
		$this->assertSame( 'Mon, Jun 15, 5:00 am EDT', ZANA_Copy_Age::when_of( "It was \$80.00.\n\n" . $line ) );
		$GLOBALS['zdz_test_filters']['zdz_system_of_record_label'] = function () { return 'Example Billing'; };
		$this->assertStringStartsWith( '_Example Billing could not be read when this was answered', ZANA_Copy_Age::line( 'Mon, Jun 15, 5:00 am EDT' ) );
		$this->assertStringContainsString( 'could not sign in to Example Billing: if it is up, it needs to be connected again in Settings.', ZANA_Copy_Age::line( 'Mon, Jun 15, 5:00 am EDT', 'all', true ) );
		$this->assertSame( '', ZANA_Copy_Age::line( '' ) );
	}

	public function test_a_line_printed_in_another_language_is_known_again(): void {
		$other = 'No se pudo leer %1$s al responder: sus cifras vienen de la copia propia del sitio, completa hasta %2$s. Puede faltar lo ingresado desde entonces.';
		$GLOBALS['zdz_test_options'][ ZANA_Copy_Age::FORMS_OPT ] = array( $other );
		$text = "Mayo: \$80.00.\n\n_" . sprintf( $other, 'Example Billing', 'lun., 15 jun., 9:00 UTC' ) . '_';
		$this->assertSame( 'lun., 15 jun., 9:00 UTC', ZANA_Copy_Age::when_of( $text ) );
		$this->assertSame( 'Mayo: $80.00.', ZANA_Copy_Age::strip( $text ) );
		ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' );
		$this->assertCount( 2, $GLOBALS['zdz_test_options'][ ZANA_Copy_Age::FORMS_OPT ], 'the wordings printed here are kept' );
	}

	public function test_a_text_has_one_line_and_ordinary_text_is_left_alone(): void {
		$line = ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' );
		$old  = ZANA_Copy_Age::line( 'Mon, Jun 1, 8:00 am UTC', 'some' );
		$this->assertSame( "It was \$80.00.\n\n" . $line, ZANA_Copy_Age::with_note( "It was \$80.00.\n\n" . $old, $line ) );
		$loose = "It was \$80.00.\n\n**Note:** The billing system could not be read when this was answered, so I used a copy from June.";
		$this->assertSame( 'It was $80.00.', ZANA_Copy_Age::strip( $loose ), 'a model\'s own version of it' );
		foreach ( array( "A list:\n\n\n1. one\n2. two\n", 'The billing system was read at 9:00 am UTC.', '' ) as $t ) {
			$this->assertSame( $t, ZANA_Copy_Age::strip( $t ) );
			$this->assertSame( $t, ZANA_Copy_Age::for_model( $t ) );
			$this->assertSame( $t, ZANA_Copy_Age::for_pay( $t ) );
		}
	}

	public function test_a_shortened_text_keeps_the_line(): void {
		$cut  = function ( string $s, int $n ): string { return mb_strlen( $s ) > $n ? mb_substr( $s, 0, $n ) . ' …' : $s; };
		$line = ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' );
		$long = str_repeat( 'word ', 400 );
		$kept = ZANA_Copy_Age::keep_line( $long . "\n\n" . $line, 600, $cut );
		$this->assertStringEndsWith( " …\n\n" . $line, $kept );
		$this->assertLessThanOrEqual( 602, mb_strlen( $kept ) );
		$this->assertStringEndsWith( ' … ' . ZANA_Copy_Age::TAG . 'Mon, Jun 15, 9:00 am UTC]', ZANA_Copy_Age::keep_line( $long . "\n\n" . $line, 600, $cut, true ) );
		$this->assertSame( $cut( $long, 600 ), ZANA_Copy_Age::keep_line( $long, 600, $cut ), 'without a line: as ever' );
	}

	/* ─────────────────────────── pay reads no old figure ─────────────────────────── */

	public function test_the_figures_of_an_earlier_answer_are_left_out_and_its_words_stay(): void {
		$line = ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' );
		$t    = ZANA_Copy_Age::for_pay( "In May 2026 you sold 12 lamps for \$2,650.00 (25% of sales), twelve jobs in all:\n1. Riverton: 7\n2. Midvale: 5\nThe last one was on May 28, 2026 at 9:30 am.\n\n" . $line );
		foreach ( array( '12 lamps', '2,650', '25%', 'twelve', ': 7', ': 5' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $t );
		}
		foreach ( array( 'In May 2026 you sold [left out] lamps', "\n1. Riverton", "\n2. Midvale", 'May 28, 2026 at 9:30 am', ZANA_Copy_Age::LEFT_OUT ) as $stays ) {
			$this->assertStringContainsString( $stays, $t );
		}
		$this->assertStringNotContainsString( 'could not be read when this was answered', $t );
	}

	/** "June 12 lamps" and "2019 lamps" hold a count; "June 12" and "2019 was slow" a day and a year. */
	public function test_a_number_before_what_is_sold_is_a_count(): void {
		ZANA_Staff_Pay::$products = array( 'lamp', 'oak table' );
		$this->assertSame( 'In June [left out] lamps went out, [left out] new lamps, and [left out] lamps in 2019.', ZANA_Copy_Age::without_figures( 'In June 12 lamps went out, 2019 new lamps, and 2040 lamps in 2019.' ) );
		$this->assertSame( 'On June 12 we sold [left out] lamps; 2019 was slow, and in 2019 we sold [left out].', ZANA_Copy_Age::without_figures( 'On June 12 we sold 7 lamps; 2019 was slow, and in 2019 we sold 9.' ) );
		$this->assertSame( 'June [left out] oak tables, 2019 we sold lamps', ZANA_Copy_Age::without_figures( 'June 12 oak tables, 2019 we sold lamps' ) );
		ZANA_Staff_Pay::$products = null;
	}

	public function test_notes_made_from_another_chat_are_read_the_same_way(): void {
		$tag  = ZANA_Copy_Age::TAG . 'Mon, Jun 15, 9:00 am UTC]';
		$note = array( array( 'role' => 'user', 'content' => "Notes from the chats:\n\nAsked: May?\nAnswer: It was \$2,650.00. " . $tag ), array( 'role' => 'assistant', 'content' => 'Noted.' ) );
		ZANA_Copy_Age::begin( 'And how much is Riley owed for that?', $note );
		$this->assertStringNotContainsString( '2,650', ZANA_Copy_Age::history( $note )[0]['content'] );
		ZANA_Copy_Age::begin( 'Which town had the most sales?', $note );
		$this->assertSame( $note, ZANA_Copy_Age::history( $note ), 'its short form is what a model reads anyway' );
		$this->assertStringContainsString( 'repeated here from earlier in the chat', ZANA_Copy_Age::finish( 'Sales came to $2,650.00.', '' ) );
	}

	/* ─────────────────────────── repeated, or read again ─────────────────────────── */

	private function later( string $answer, string $data, string $ask = 'Which town had the most sales?', string $old = 'Sales came to $2,650.00 over 17 jobs, about 25% of the year.' ): string {
		$h = array( array( 'role' => 'user', 'content' => 'Sales in May?' ), array( 'role' => 'assistant', 'content' => $old . "\n\n" . ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' ) ) );
		ZANA_Copy_Age::begin( $ask, $h );
		return ZANA_Copy_Age::finish( $answer, $data );
	}

	public function test_a_repeated_figure_carries_the_line_and_one_read_again_does_not(): void {
		$chat = 'repeated here from earlier in the chat';
		$this->assertStringContainsString( $chat, $this->later( 'It was $2,650.00.', '' ) );
		$this->assertStringContainsString( $chat, $this->later( 'It was $2,650.00, and April came to $80.00.', 'April: $80.00' ), 'beside a figure read just now' );
		$this->assertStringContainsString( $chat, $this->later( 'That is $155.88 a job.', '' ), 'worked out from them, with nothing else read' );
		$this->assertStringNotContainsString( $chat, $this->later( 'It was $2,650.00.', 'May: 17 jobs, billed $2,650.00' ), 'read again by this turn' );
		$this->assertStringNotContainsString( $chat, $this->later( 'About $2,700.', 'May: billed $2,650.00' ), 'and rounded' );
		$this->assertStringNotContainsString( $chat, $this->later( 'There are 17 open estimates.', 'Open estimates: 17' ) );
		$this->assertStringNotContainsString( $chat, $this->later( 'Happy to help.', '' ), 'no figure at all' );
		$this->assertStringNotContainsString( $chat, $this->later( 'In 2026 it opens at 9:30 am.', '' ), 'a year and a time are no figures' );
	}

	/** @dataProvider said_again */
	public function test_an_old_figure_said_in_other_words_carries_the_line( string $answer, bool $line ): void {
		$said = $this->later( $answer, "April: 3 jobs, billed \$881.77, of it \$317.29 in Midvale\nBy postal code: 10001", 'How does April compare with that?', 'May came to $7,777.77 over 38 jobs, most of it in Riverton ($4,444.44).' );
		$this->assertSame( $line, false !== strpos( $said, 'repeated here from earlier in the chat' ), $said );
	}

	public function said_again(): array {
		$out = array();
		foreach ( array( 'against $7,778 in May', 'against about $7,800 in May', 'against $7.8k in May', 'against roughly 7.8 thousand in May', '$6,896 lower than May', '89% lower than May', 'down 89 percent', '11% of May', 'over fewer than the 38 jobs of May', 'over 3; May had thirty-eight jobs', 'and May $204.68 a job', 'against Riverton\'s $4,400 in May', 'roughly a ninth of May', 'against close to eight thousand in May', 'against nearly $8,000 in May', 'while May ran at $251 a day' ) as $x ) {
			$out[ $x ] = array( 'April came to $881.77, ' . $x . '.', true );
		}
		foreach ( array( 'over 3 jobs', 'about $880', 'of it $317.29 in Midvale', 'so $564.48 in the other towns', 'over the last 38 days', 'with 38 leads', 'a third of it in Midvale', 'close to nine hundred', 'or $29.39 a day', 'in the first half of the month', 'a thousand thanks', 'on April 10, 2026 at 7:30 am', '36% of it in Midvale' ) as $x ) {
			$out[ 'not: ' . $x ] = array( 'April came to $881.77, ' . $x . '.', false );
		}
		return $out;
	}

	/** 89% lower: than the earlier answer's figure, or than another one this turn has read? */
	public function test_a_share_between_two_figures_of_this_turn_is_not_an_old_one(): void {
		$old  = 'May came to $7,777.77 over 38 jobs.';
		$data = 'April: billed $881.77. March: billed $100.00.';
		$this->assertStringNotContainsString( 'repeated here', $this->later( 'March came to $100.00, 89% lower than April ($881.77).', $data, 'How does March compare with April?', $old ) );
		$this->assertStringContainsString( 'repeated here', $this->later( 'April came to $881.77, 89% lower than May.', $data, 'How does April compare with that?', $old ) );
	}

	/** What this turn has read explains a rounded sum, so much a day, or a half, when it is the nearer one. */
	public function test_a_figure_of_this_turn_in_other_words_has_no_line(): void {
		$old = 'May came to $7,777.77 over 38 jobs.';
		foreach ( array( 'June came to close to $8,000.' => 'June: billed $8,100.00', 'June came to $7,790.00, or $251 a day.' => 'June: billed $7,790.00', 'June came to $3,900.00, most of it in the first half of the month.' => 'June: billed $3,900.00' ) as $said => $data ) {
			$this->assertSame( $said, $this->later( $said, $data, 'How was June?', $old ) );
		}
		$this->assertStringContainsString( 'repeated here', $this->later( 'June came to $3,900.00, half of May.', 'June: billed $3,900.00', 'How was June?', $old ) );
	}

	public function test_a_figure_counts_as_the_last_answer_had_it(): void {
		$line = ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' );
		$h    = array(
			array( 'role' => 'user', 'content' => 'Sales in May?' ), array( 'role' => 'assistant', 'content' => "Sales came to \$2,650.00.\n\n" . $line ),
			array( 'role' => 'user', 'content' => 'Try again' ), array( 'role' => 'assistant', 'content' => 'Read just now: sales came to $2,650.00.' ),
		);
		ZANA_Copy_Age::begin( 'What were sales in May?', $h );
		$this->assertSame( 'They were $2,650.00.', ZANA_Copy_Age::finish( 'They were $2,650.00.', '' ), 'read live since' );
	}

	/** A model's answer may be cut inside a letter: the draft keeps every byte it had, and its figure still gets its day. */
	public function test_a_draft_with_half_a_letter_in_it_stays_whole(): void {
		ZANA_Copy_Age::begin( 'Tell Casey how June went' );
		ZANA_Copy_Age::used( gmmktime( 8, 0, 0, 6, 14, 2026 ) );
		$said = "Hi Casey, June came to \$900.00 at the caf\xC3";
		$out  = ZANA_Copy_Age::in_drafts( '[ZANA_DM_DRAFT:@casey]' . $said . '[/ZANA_DM_DRAFT]', 'June 2026: $900.00' );
		ZANA_Copy_Age::end();
		$this->assertSame( 0, strpos( $out, '[ZANA_DM_DRAFT:@casey]' . $said . "\n\nThe figures from " ), 'nothing of it is lost' );
		$this->assertStringEndsWith( 'may be missing.[/ZANA_DM_DRAFT]', $out );
	}

	public function test_outside_a_turn_nothing_is_noted_or_printed(): void {
		ZANA_Copy_Age::used( self::NOW );
		$this->assertFalse( ZANA_Copy_Age::in_turn() );
		$this->assertFalse( ZANA_Copy_Age::may() );
		$this->assertSame( 'It was $80.00.', ZANA_Copy_Age::finish( 'It was $80.00.' ) );
	}

	/* ─────────────────────────── every place that shortens or shows an answer ─────────────────────────── */

	public function test_an_answer_shown_while_it_is_written_carries_the_line(): void {
		require_once ZANA_DIR . 'includes/class-zana-db.php';
		require_once ZANA_DIR . 'includes/class-zana-live-answer.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-answer-authority.php';
		$db = new class() {
			public $prefix     = 'wp_';
			public $last_error = '';
			public $set        = array();
			public function update( $t, array $data, array $where, $f1 = null, $f2 = null ) { $this->set = $data + $this->set; return 1; }
		};
		$was             = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $db;
		ZANA_Ledger::$fb = new ZDZ_Test_Ldg_FB();
		ZANA_Copy_Age::begin( 'Sales in May?', array() );
		ZANA_Copy_Age::used( self::NOW - 6 * 3600 );
		$take = new ReflectionMethod( 'ZANA_Live_Answer', 'take' );
		$take->setAccessible( true );
		ZANA_Live_Answer::begin( 5, 1 );
		$take->invoke( null, "Two jobs so far.\n", array( 'text' => 'Jobs: 2' ) );
		$this->assertStringEndsWith( "\n\n" . ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' ), (string) ( $db->set['partial_text'] ?? '' ) );
		// from charts, which nothing has noted yet: the copy feeds them
		$k = array( 'rows' => 3, 'complete' => true, 'loaded_from' => 2024, 'caught_up_at' => '2026-06-15 09:00:00', 'last_error' => false, 'relabelling' => false );
		ZANA_Copy_First::$coverage = function () use ( $k ) { return array( 'invoices' => $k, 'estimates' => $k ); };
		require_once ZANA_DIR . 'includes/class-zana-charts-tool.php';
		ZANA_Ledger::$fb->fail    = true;
		ZANA_Charts_Tool::$invoke = function () { return array( 'success' => true, 'title' => 'Jobs', 'rows' => array( array( 'Riverton', 212 ) ), 'columns' => array( 'Town', 'Jobs' ) ); };
		ZANA_Copy_Age::begin( 'Chart our jobs and tell me what stands out', array() );
		ZANA_Charts_Tool::run_specs( array( array( 'measure' => 'jobs' ) ), 1, array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() ), 'plan' );
		$db->set = array();
		ZANA_Live_Answer::begin( 6, 1 );
		$take->invoke( null, "Riverton leads.\n", array( 'text' => '' ) );
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$invoke = null;
		$this->assertStringEndsWith( ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' ), (string) ( $db->set['partial_text'] ?? '' ) );
		ZANA_Live_Answer::begin( 0, 0 );
		$GLOBALS['wpdb'] = $was;
	}

	public function test_a_message_that_shortens_an_answer_keeps_the_line(): void {
		require_once ZANA_DIR . 'includes/class-zana-pv-dm-agent.php';
		$line = ZANA_Copy_Age::line( 'Mon, Jun 15, 9:00 am UTC' );
		$dm   = ZANA_PV_DM_Agent::for_dm( str_repeat( 'word ', 3000 ) . "\n\n" . $line, 'x' );
		$this->assertStringEndsWith( $line, $dm );
		$this->assertLessThanOrEqual( ZANA_PV_DM_Agent::BODY_MAX + 2, mb_strlen( $dm ) );
	}

	public function test_the_planner_reads_the_age_of_a_long_earlier_answer(): void {
		require_once ZANA_DIR . 'includes/class-zana-turn-planner.php';
		$tag = ZANA_Copy_Age::TAG . 'Mon, Jun 15, 9:00 am UTC]';
		$m   = ZANA_Turn_Planner::messages( 'And in April?', array( array( 'role' => 'assistant', 'content' => str_repeat( 'word ', 300 ) . "\n\n" . $tag ) ) );
		$this->assertStringEndsWith( '9:00 am UTC]', $m[0]['content'] );
	}
}
