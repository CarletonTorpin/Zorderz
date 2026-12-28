<?php
/**
 * ZANA_Agg_Lane: the chat of an account in Privacy View whose chat is totals only.
 *
 *   - whose chat it is: the level and the chat's switch, both; a kernel that cannot say is read the narrow way;
 *   - a message is asked at Charts' door alone, in this request, with nothing of the chat before it; an attachment is
 *     refused and never asked about; the question and the answer are kept in the account's own chat;
 *   - the answer is fixed text made of the door's own fields: figures, "fewer than N", or one of the door's sentences;
 *     anything else at all is the one refusal; a label is drawn as the plain words it is;
 *   - the figures of an answer are named to the kernel for that very text, account and request, and go with the chat;
 *   - behind the places that refuse, every verb, REST route and admin-ajax action of the app does.
 *
 * The other sources' own refusals are in ChatAggFloorTest; a whole request is served in test-chat-agg-served.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/agg-lane-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-pv-dm-agent.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-surface.php';

final class ChatAggLaneTest extends TestCase {

	const NO  = 'Not available at this access level';
	const SEP = '------------';
	const END = 'Data through Jun 14, 2026. A group of fewer than 5 customers never has a figure here.';

	protected function setUp(): void {
		$GLOBALS['wpdb']             = new Zdz_Test_Agg_DB();
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		$_REQUEST                    = array();
		ZDZ_Business_Profile::flush();
		Zdz_Test_Agg::up();
	}

	protected function tearDown(): void {
		Zdz_Test_Agg::down();
		$_REQUEST = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Business_Profile::flush();
	}

	private static function text( array $body, int $http = 200 ): array {
		return ZANA_Agg_Lane::render( $http, $body );
	}

	/** Ask as the account, with this answer waiting at the door. */
	private static function send( array $body, string $question = 'How many jobs in Springfield in 2025?', int $session = 0, int $http = 200 ): array {
		Zdz_Test_Agg_Door::$next = array( $http, $body );
		$_REQUEST                = array( 'action' => 'zana_send_message' );
		return ZANA_Agg_Lane::send( Zdz_Test_Agg::TOTALS, $session, $question );
	}

	private static function reopened( int $session, int $uid = Zdz_Test_Agg::TOTALS ): array {
		Zdz_Test_Agg::set( array( 'carried' => array(), 'carried_uid' => 0 ) );   // a later request
		$_REQUEST = array( 'action' => 'zana_load_session' );
		ZANA_Agg_Lane::carry_session( $session, $uid, ZANA_Chat::session_messages( $session, $uid ), 'zana_load_session' );
		return ZANA_Agg_Lane::chat_figures( $uid, 'zana_load_session' );
	}

	/* ── whose chat ─────────────────────────────────────────────────────────── */

	public function test_whose_chat_is_totals_only(): void {
		$who = function () {
			return array_map( array( 'ZANA_Agg_Lane', 'active' ), array( 9, 12, 8, 1, 7, 0, -9 ) );
		};
		$this->assertSame( array( true, false, false, false, false, false, false ), $who(),
			'the level with the switch on; not with the switch off, not in Privacy View without the level, not an administrator, a salesperson or nobody' );
		Zdz_Test_Agg_Kernel::$on = array();
		$this->assertSame( array_fill( 0, 7, false ), $who(), 'a level left behind by a Privacy View that was turned off is nothing' );
	}

	public function test_a_kernel_that_cannot_say_is_read_the_narrow_way(): void {
		Zdz_Test_Agg_Kernel::$throws = true;
		$this->assertTrue( ZANA_Agg_Lane::active( 9 ) );
		$this->assertTrue( ZANA_Agg_Lane::active( 8 ), 'any account in Privacy View, while it cannot be told' );
		$this->assertFalse( ZANA_Agg_Lane::active( 1 ), 'never anyone else' );
		Zdz_Test_Agg_Kernel::$throws = false;

		Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_Kernel_Level' ) );
		$this->assertSame( array( true, true, false, false ), array_map( array( 'ZANA_Agg_Lane', 'active' ), array( 9, 12, 8, 1 ) ), 'a kernel with levels and no switch: the level is enough' );
		Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_Kernel_Plain' ) );
		$this->assertFalse( ZANA_Agg_Lane::active( 9 ), 'one that knows no levels has nobody at one' );
		Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_No_Such_Kernel' ) );
		$this->assertFalse( ZANA_Agg_Lane::active( 9 ) );
	}

	public function test_a_source_refuses_for_the_account_named_and_for_the_one_signed_in(): void {
		$this->assertTrue( ZANA_Agg_Lane::floor(), 'signed in' );
		$this->assertTrue( ZANA_Agg_Lane::floor( 1 ), 'signed in, whoever is named' );
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertTrue( ZANA_Agg_Lane::floor( 9 ), 'named, in a run with nobody signed in' );
		$this->assertFalse( ZANA_Agg_Lane::floor() );
		$this->assertFalse( ZANA_Agg_Lane::floor( 0 ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertFalse( ZANA_Agg_Lane::floor( 1 ) );
		$this->assertFalse( ZANA_Agg_Lane::floor( 12 ), 'the switch off' );
	}

	/* ── the answer ─────────────────────────────────────────────────────────── */

	public function test_one_figure(): void {
		$a = self::text( Zdz_Test_Agg::body() );
		$this->assertSame( implode( "\n\n", array(
			'**Jobs in Springfield, 2025**',
			'Where and when: 2025',
			'What was counted: Jobs · Springfield',
			"| Jobs |\n|" . self::SEP . ":|\n| **120** |",
			'The same group:',
			"| Distinct customers | Revenue |\n|" . self::SEP . ':|' . self::SEP . ":|\n| 111 | \$98,765.50 |",
			self::END,
		) ), $a['text'] );
		$this->assertSame( array( '120', '111', '$98,765.50' ), $a['numbers'] );
		$this->assertSame( array( 'Jobs', '2025', 'Springfield' ), $a['labels'], 'the title is written and never named: it may hold what was typed' );
		$this->assertSame( 'ok', $a['status'] );
		foreach ( array( '2026-13-40', '14 June', 'yesterday, for Alex Example', null, 5 ) as $day ) {
			$this->assertStringNotContainsString( 'Data through', self::text( Zdz_Test_Agg::body( array( 'meta' => array( 'date' => $day ) ) ) )['text'], 'a date or nothing' );
		}

		$b = self::text( Zdz_Test_Agg::body( array( 'total' => array( 'value' => 120, 'jobs' => 120 ) ) ) );
		$this->assertStringNotContainsString( 'The same group', $b['text'], 'nothing beside it that the door did not send' );
		$this->assertStringNotContainsString( '$', $b['text'] );
	}

	public function test_one_figure_of_a_named_group(): void {
		$a = self::text( Zdz_Test_Agg::body( array(
			'split'  => array( 'key' => 'area', 'label' => 'Town' ),
			'groups' => array( 'Northtown' ),
			'rows'   => array( array( '2025', 'Northtown', 42, false ) ),
			'total'  => array( 'value' => 42 ),
		) ) );
		$this->assertStringContainsString( "| Town | Jobs |\n|" . self::SEP . '|' . self::SEP . ":|\n| Northtown | **42** |", $a['text'] );
		$this->assertSame( array( '42' ), $a['numbers'] );
	}

	/** Groups too small to show are left out, so one can be left alone: it still says which one it is. */
	public function test_a_lone_figure_never_reads_as_the_whole(): void {
		$year = array( 'key' => 'year', 'label' => 'By year' );
		$a    = self::text( Zdz_Test_Agg::body( array( 'title' => 'Jobs in Sampletown by year', 'grain' => $year, 'periods' => array( '2024' ), 'rows' => array( array( '2024', 'All jobs', 12, false ) ), 'total' => array( 'value' => 12, 'customers' => 11 ) ) ) );
		$this->assertStringContainsString( "| Period | Jobs |\n|" . self::SEP . '|' . self::SEP . ":|\n| 2024 | **12** |", $a['text'], 'one year left of a table by year: the figure is that year\'s' );
		$this->assertContains( '2024', $a['labels'] );
		$b = self::text( Zdz_Test_Agg::body( array( 'title' => 'Jobs by town and year', 'grain' => $year, 'split' => array( 'key' => 'area', 'label' => 'Town' ), 'periods' => array( '2024', '2025' ), 'groups' => array( 'Springfield' ),
			'rows' => array( array( '2024', 'Springfield', 12, false ), array( '2025', 'Springfield', 15, false ) ), 'total' => array( 'value' => 27 ) ) ) );
		$this->assertStringContainsString( "| Period | Town | Jobs |\n", $b['text'], 'one town left of a table by town: it is named' );
		$this->assertStringContainsString( "| 2025 | Springfield | 15 |\n\nTotal of the groups shown: 27", $b['text'] );
		$this->assertStringNotContainsString( 'Period', self::text( Zdz_Test_Agg::body() )['text'], 'a question that did not ask by time says its dates once, in its own line' );
	}

	public function test_a_table_by_town(): void {
		$a = self::text( Zdz_Test_Agg::towns() );
		$this->assertStringContainsString( "| Town | Revenue |\n|" . self::SEP . '|' . self::SEP . ":|\n| Springfield | \$12,345.50 |\n| Northtown | \$1,001.00 |", $a['text'] );
		$this->assertStringContainsString( 'Total of the groups shown: $13,346.50', $a['text'] );
		$this->assertStringEndsWith( "Data through Jun 14, 2026.\n\n_A group with fewer than 5 customers is never listed here and is in no total._", $a['text'], 'the rule of the least group is said once' );
		$this->assertSame( array( '$12,345.50', '$1,001.00', '$13,346.50' ), $a['numbers'] );
		$this->assertContains( 'Town', $a['labels'] );
		$this->assertContains( 'Springfield', $a['labels'] );
		$b = self::text( Zdz_Test_Agg::towns( array( 'total' => null ) ) );
		$this->assertStringNotContainsString( 'Total', $b['text'], 'a table without a total says none' );
	}

	/** An average by year, for two postal codes the question named. */
	private static function by_zip( array $zips ): array {
		return self::text( Zdz_Test_Agg::body( array(
			'title'   => 'Average job by year',
			'measure' => array( 'key' => 'avg_job', 'label' => 'Average job' ),
			'split'   => array( 'key' => 'zip', 'label' => 'ZIP code' ),
			'grain'   => array( 'key' => 'year', 'label' => 'By year' ),
			'chips'   => array( array( 'kind' => 'measure', 'label' => 'Average job' ), array( 'kind' => 'zip', 'label' => 'ZIP 00000, 10001' ), array( 'kind' => 'payment', 'label' => 'Paid invoices only' ) ),
			'spec'    => array( 'measure' => 'avg_job', 'grain' => 'year', 'split' => 'zip', 'filters' => array( 'zips' => $zips ) ),
			'periods' => array( '2024', '2025' ),
			'groups'  => array( '00000 Springfield', '10001 Northtown' ),
			'rows'    => array( array( '2024', '00000 Springfield', 612.25, false ), array( '2025', '10001 Northtown', 700, false ) ),
			'total'   => array( 'value' => 656.13 ),
		) ) );
	}

	public function test_a_table_by_year_and_postal_code(): void {
		$a = self::by_zip( array( '00000', '10001', '99999' ) );
		$this->assertStringContainsString( "| Period | ZIP code | Average job |\n|" . self::SEP . '|' . self::SEP . '|' . self::SEP . ":|\n| 2024 | 00000 Springfield | \$612.25 |\n| 2025 | 10001 Northtown | \$700.00 |", $a['text'] );
		$this->assertStringContainsString( 'Average job across the groups shown: $656.13', $a['text'] );
		$this->assertStringContainsString( "Where and when: ZIP 00000, 10001\n\nWhat was counted: Average job · Paid invoices only", $a['text'], 'a chip with a postal code or a year stands on its own line, first' );
		$this->assertSame( array( '$612.25', '$700.00', '$656.13', '00000', '10001' ), $a['numbers'], 'and the postal codes the question asked for, where the text shows them' );
		$this->assertSame( array( '$612.25', '$700.00', '$656.13' ), self::by_zip( array() )['numbers'], 'a group\'s own digits are never named for themselves' );
	}

	public function test_counts_and_units_have_no_needless_decimals(): void {
		$say = function ( $v, string $key = 'units' ) {
			return self::text( Zdz_Test_Agg::body( array( 'measure' => array( 'key' => $key, 'label' => 'Units' ), 'rows' => array( array( '2025', 'All jobs', $v, false ) ), 'total' => null ) ) );
		};
		$this->assertStringContainsString( '**1,234**', $say( 1234.0 )['text'] );
		$this->assertStringContainsString( '**12.5**', $say( 12.5 )['text'] );
		$this->assertStringContainsString( '**12.13**', $say( 12.125 )['text'] );
		$back = $say( -50.0, 'revenue' );
		$this->assertStringContainsString( '**-$50.00**', $back['text'], 'money given back is written' );
		$this->assertSame( array(), $back['numbers'], 'and not named: the kernel takes no number with a minus, and would drop the whole answer for one' );
	}

	public function test_a_row_that_is_not_a_plain_figure_is_left_out(): void {
		$rows = array(
			array( '2025', 'Springfield', 40, false ),
			array( '2025', 'Northtown', 3, true ),            // flagged as too small a group
			array( '2025', 'Sampletown', '41', false ),       // words
			array( '2025', 'Upper Riverton', INF, false ),
			array( '2025', 'Lake Sample', 42 ),
			array( 2025, 'Riverton', 43, false ),
			'nothing',
		);
		$a = self::text( Zdz_Test_Agg::towns( array( 'measure' => array( 'key' => 'jobs', 'label' => 'Jobs' ), 'rows' => $rows, 'total' => null ) ) );
		$this->assertSame( array( '40' ), $a['numbers'] );
		foreach ( array( 'Northtown', 'Sampletown', 'Upper Riverton', 'Lake Sample', '| Riverton' ) as $w ) {
			$this->assertStringNotContainsString( $w . ' |', $a['text'], 'a group without a figure is not named: that would say it is there' );
		}
	}

	public function test_fewer_than_the_least_group(): void {
		$small = array( 'status' => 'small' ) + Zdz_Test_Agg::body();
		$a     = self::text( $small );
		$this->assertStringContainsString( "**fewer than 5**\n\nNo group of 5 or more customers here, so there is no figure to show.", $a['text'] );
		$this->assertStringNotContainsString( '120', $a['text'], 'a figure sent beside it all the same is not passed on' );
		$this->assertStringNotContainsString( '111', $a['text'] );
		$this->assertSame( array( array(), 'small' ), array( $a['numbers'], $a['status'] ) );
		$this->assertStringContainsString( 'fewer than 7', self::text( array( 'min_customers' => 7 ) + $small )['text'], 'the hub\'s own least' );
		$this->assertStringContainsString( 'fewer than 5', self::text( array( 'min_customers' => 1 ) + $small )['text'], 'never less than five' );
		$this->assertStringContainsString( 'fewer than 5', self::text( array( 'min_customers' => '9' ) + $small )['text'] );
		foreach ( array( array(), null, 'x', array( array( '2025', 'Northtown', 3, true ) ) ) as $rows ) {
			$this->assertSame( 'small', self::text( Zdz_Test_Agg::body( array( 'rows' => $rows ) ) )['status'], '"ok" with nothing to show would say that something is there' );
		}
	}

	public function test_every_other_reply_is_the_one_refusal(): void {
		$ok = Zdz_Test_Agg::body();
		foreach ( array(
			'refused'                        => array( 403, array( 'status' => 'not_available', 'message' => self::NO ) ),
			'refused in other words'         => array( 403, array( 'status' => 'not_available', 'message' => 'Alex Example has 3 jobs.' ) ),
			'a status nobody knows'          => array( 200, array( 'status' => 'list', 'rows' => $ok['rows'] ) + $ok ),
			'no status'                      => array( 200, array_diff_key( $ok, array( 'status' => 1 ) ) ),
			'a status that is no word'       => array( 200, array( 'status' => array( 'ok' ) ) + $ok ),
			'nothing'                        => array( 200, null ),
			'words'                          => array( 200, 'Alex Example, 120' ),
			'ok, and an error code'          => array( 500, $ok ),
			'ok with no measure'             => array( 200, array( 'measure' => null ) + $ok ),
			'ok with a measure of no name'   => array( 200, array( 'measure' => array( 'label' => 'Jobs' ) ) + $ok ),
			'an error in its own words'      => array( 502, array( 'status' => 'error', 'message' => 'Table customers: no row for Alex Example' ) ),
			'too many, in other words'       => array( 429, array( 'code' => 'rate', 'message' => 'Alex Example asked too often' ) ),
			'"rate" beside another status'   => array( 429, array( 'status' => 'x', 'code' => 'rate', 'message' => 'Too many requests. Wait a minute and try again.' ) ),
		) as $what => $r ) {
			$this->assertSame( array( 'text' => self::NO, 'numbers' => array(), 'labels' => array(), 'status' => 'refused' ), ZANA_Agg_Lane::render( $r[0], $r[1] ), $what );
		}
	}

	public function test_busy_failed_too_big_and_away_are_said_in_charts_own_sentences(): void {
		$say = function ( $http, array $body ) {
			$a = ZANA_Agg_Lane::render( $http, $body );
			return array( $a['status'], $a['text'], $a['numbers'], $a['labels'] );
		};
		$this->assertSame( array( 'rate', 'Too many requests. Wait a minute and try again.', array(), array() ), $say( 429, array( 'code' => 'rate', 'message' => 'Too many requests. Wait a minute and try again.' ) ) );
		$this->assertSame( array( 'error', 'Charts could not answer that. Try again.', array(), array() ), $say( 502, array( 'status' => 'error', 'message' => 'Charts could not answer that. Try again.' ) ) );
		$this->assertSame( array( 'too_big', 'That is too many groups to show at once. Ask for a shorter period or fewer groups.', array(), array() ), $say( 200, array( 'status' => 'too_big', 'message' => 'anything' ) ) );
		$this->assertSame( array( 'unavailable', Zdz_Test_Agg_Hub::$says, array(), array() ), $say( 503, array( 'status' => 'unavailable', 'message' => '<b>x</b>' ) ), 'Charts\' sentence, not the reply\'s' );
		Zdz_Test_Agg::set( array( 'hub' => 'Zdz_Test_Agg_No_Such_Hub' ) );
		$this->assertSame( 'Charts hub unavailable: it may be asleep.', $say( 503, array( 'status' => 'unavailable', 'message' => 'Charts hub unavailable: it may be asleep.' ) )[1] );
		foreach ( array( 'Alex Example is away', "Charts hub unavailable: <b>Alex</b>", "Charts hub unavailable:\nAlex Example", 'Charts hub unavailable: ' . str_repeat( 'x', 300 ), '' ) as $words ) {
			$this->assertSame( 'Charts hub unavailable.', $say( 503, array( 'status' => 'unavailable', 'message' => $words ) )[1] );
		}
	}

	public function test_only_charts_own_notes_are_written(): void {
		$own = 'A job can carry several details, so these groups overlap.';
		$a   = self::text( Zdz_Test_Agg::towns( array( 'notes' => array( 'Alex Example has the most.', $own, 'A group with fewer than 7 customers is never listed here and is in no total.', 12 ) ) ) );
		$this->assertStringContainsString( "\n\n_" . $own . '_', $a['text'] );
		$this->assertStringNotContainsString( 'Alex', $a['text'] );
		$this->assertStringNotContainsString( 'fewer than 7', $a['text'], 'the sentence of another least group is not this reply\'s' );
		$this->assertStringContainsString( self::END, $a['text'], 'the rule is said here when Charts\' own note of it is not' );
		$this->assertContains( $own, $a['labels'] );
	}

	/** The kernel codes a number that has a word for a document close by, and "Jobs" is one. */
	public function test_no_word_for_a_document_stands_beside_a_figure(): void {
		$bodies = array(
			Zdz_Test_Agg::body( array( 'title' => 'Jobs' ) ),
			Zdz_Test_Agg::body( array( 'title' => '', 'split' => array( 'key' => 'zip', 'label' => 'ZIP code' ), 'groups' => array( '10001 Northtown' ), 'rows' => array( array( '2025', '10001 Northtown', 120, false ) ),
				'chips' => array( array( 'kind' => 'measure', 'label' => 'Jobs' ), array( 'kind' => 'zip', 'label' => '10001 Northtown' ), array( 'kind' => 'payment', 'label' => 'Paid invoices only' ) ), 'spec' => array( 'filters' => array( 'zips' => array( '10001' ) ) ) ) ),
			Zdz_Test_Agg::towns( array( 'title' => '', 'measure' => array( 'key' => 'jobs', 'label' => 'Jobs' ), 'rows' => array( array( '2025', 'Springfield', 120, false ), array( '2025', 'Northtown', 42, false ) ), 'total' => array( 'value' => 162 ) ) ),
			Zdz_Test_Agg::body( array( 'title' => '', 'measure' => array( 'key' => 'jobs', 'label' => 'Jobs' ), 'periods' => array( '2024', '2025' ), 'rows' => array( array( '2024', 'All jobs', 120, false ), array( '2025', 'All jobs', 111, false ) ), 'total' => array( 'value' => 231 ) ) ),
		);
		$word = '/(?<![\p{L}\p{N}])(?:invoices?|estimates?|jobs?|refs?|bills?|docs?|orders?|payments?|numbers?|ids?|no\.)(?![\p{L}\p{N}])/iu';
		$seen = 0;
		foreach ( $bodies as $i => $b ) {
			$a = self::text( $b );
			$this->assertNotSame( array(), $a['numbers'] );
			foreach ( $a['numbers'] as $n ) {
				for ( $at = strpos( $a['text'], $n ); false !== $at; $at = strpos( $a['text'], $n, $at + 1 ) ) {
					$near = substr( $a['text'], max( 0, $at - 13 ), min( $at, 13 ) ) . '#' . substr( $a['text'], $at + strlen( $n ), 13 );
					$this->assertSame( 0, preg_match( $word, $near ), 'answer ' . $i . ', ' . $n . ': ' . $near );
					$seen++;
				}
			}
		}
		$this->assertGreaterThan( 8, $seen );
	}

	public function test_a_label_is_drawn_as_the_plain_words_it_is(): void {
		$this->assertSame( 'Upper Riverton', ZANA_Agg_Lane::label( 'Upper Riverton' ) );
		$this->assertSame( '\[a\]\(https\://example\.com/x\)', ZANA_Agg_Lane::label( '[a](https://example.com/x)' ) );
		$this->assertSame( 'Lake \*bold\* \_x\_ \`c\` \!\# \| \~\~y\~\~ \\\\ b x /b', ZANA_Agg_Lane::label( "Lake\n*bold* _x_ `c`\t\x07!# | ~~y~~ \\ <b>x</b>" ), 'one line; no angle brackets; every mark with a backslash before it' );
		$this->assertSame( 'alex\@example\.com', ZANA_Agg_Lane::label( 'alex@example.com' ) );
		foreach ( array( null, 12, array( 'x' ), '', "  \n ", "bad \xFF", str_repeat( 'x', 301 ) ) as $v ) {
			$this->assertSame( '', ZANA_Agg_Lane::label( $v ) );
		}
	}

	/* ── the send ───────────────────────────────────────────────────────────── */

	public function test_a_message_is_asked_alone_and_kept_in_the_accounts_own_chat(): void {
		$r = self::send( Zdz_Test_Agg::body(), '  How many jobs <i>in</i> Springfield?  ' );
		$this->assertSame( array( array( 9, 'How many jobs in Springfield?', 'chat' ) ), Zdz_Test_Agg_Door::$asked );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'confirmed', 'ok', 'aggregate' ), array( $r['tier'], $r['verdict'], $r['route'] ) );
		$this->assertStringContainsString( '**120**', $r['answer'] );
		$kept = ZANA_Chat::session_messages( $r['session_id'], 9 );
		$this->assertSame( array( array( 'user', 'How many jobs in Springfield?' ), array( 'assistant', $r['answer'] ) ), array_map( function ( $m ) { return array( $m['role'], $m['body'] ); }, $kept ) );
		$this->assertSame( $r['message_id'], (int) $kept[1]['id'] );

		$r2 = self::send( Zdz_Test_Agg::towns(), 'and by town?', $r['session_id'] );
		$this->assertSame( array( 9, 'and by town?', 'chat' ), Zdz_Test_Agg_Door::$asked[1], 'the next message carries nothing of the one before' );
		$this->assertSame( $r['session_id'], $r2['session_id'] );
		$this->assertCount( 4, ZANA_Chat::session_messages( $r['session_id'], 9 ) );
	}

	public function test_a_chat_of_someone_else_is_never_written_to(): void {
		$theirs = $GLOBALS['wpdb']->session( 1, 'Mine' );
		$r      = self::send( Zdz_Test_Agg::body(), 'How many jobs?', $theirs );
		$this->assertNotSame( $theirs, $r['session_id'] );
		$this->assertSame( array(), ZANA_Chat::session_messages( $theirs, 1 ) );
		$this->assertTrue( ZANA_Chat::owns_session( 9, $r['session_id'] ) );
	}

	public function test_an_attachment_is_refused_and_nothing_is_asked(): void {
		Zdz_Test_Agg_Door::$next = array( 200, Zdz_Test_Agg::body() );
		$r                       = ZANA_Agg_Lane::send( 9, 0, 'What is in this file?', true );
		$this->assertSame( array( true, self::NO, 'refuse', 'unknown' ), array( $r['ok'], $r['answer'], $r['verdict'], $r['tier'] ) );
		$this->assertSame( array(), Zdz_Test_Agg_Door::$asked );
		$r = ZANA_Agg_Lane::send( 9, 0, '', true );
		$this->assertSame( self::NO, $r['answer'], 'a file with no words too' );
	}

	public function test_an_empty_message_and_the_notes_of_a_messages_thread(): void {
		$r = ZANA_Agg_Lane::send( 9, 0, "  \n " );
		$this->assertSame( array( false, 'Empty message.' ), array( $r['ok'], $r['error'] ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->sessions, 'nothing is kept' );
		$this->assertSame( array(), Zdz_Test_Agg_Door::$asked );
		$src = (string) file_get_contents( ZANA_DIR . 'includes/class-zana-agg-lane.php' );
		$fn  = substr( $src, (int) strpos( $src, 'public static function send(' ), 1700 );
		$this->assertLessThan( strpos( $fn, 'ZANA_Chat::keep(' ), strpos( $fn, 'ZANA_PV_DM_Agent::closed_to( $session_id )' ), 'the notes kept for a thread are refused before anything is stored' );
	}

	public function test_a_door_that_is_missing_or_fails_refuses(): void {
		foreach ( array( new RuntimeException( 'Alex Example' ), null, 'x', array(), array( 200 ), array( 'status' => 200, 'body' => Zdz_Test_Agg::body() ), array( 200, Zdz_Test_Agg::body(), 1 ) ) as $i => $says ) {
			Zdz_Test_Agg_Door::$next = $says;
			$this->assertSame( self::NO, ZANA_Agg_Lane::send( 9, 0, 'How many jobs?' )['answer'], (string) $i );
		}
		Zdz_Test_Agg::set( array( 'door' => 'Zdz_Test_Agg_No_Such_Door' ) );
		$r = ZANA_Agg_Lane::send( 9, 0, 'How many jobs?' );
		$this->assertSame( array( true, self::NO ), array( $r['ok'], $r['answer'] ), 'no Charts: the refusal, never another source' );
	}

	public function test_the_answer_times_say_how_it_went_and_nothing_it_said(): void {
		self::send( Zdz_Test_Agg::body() );
		self::send( array( 'status' => 'not_available' ), 'Who owes us money?', 0, 403 );
		self::send( array( 'status' => 'unavailable' ), 'How many jobs?', 0, 503 );
		$rows = array_map( function ( $r ) { return array( $r[1]['kind'], $r[1]['status'], $r[1]['how'], $r[1]['usd'] ); }, $GLOBALS['wpdb']->other );
		$this->assertSame( array( array( 'totals only', 'ok', 'charts', 0.0 ), array( 'totals only', 'refused', 'charts', 0.0 ), array( 'totals only', 'failed', 'charts', 0.0 ) ), $rows );
	}

	/* ── the figures, for the kernel ────────────────────────────────────────── */

	public function test_the_figures_of_this_reply_are_named_for_this_account_and_request_only(): void {
		$r    = self::send( Zdz_Test_Agg::body() );
		$want = array( array( 'text' => $r['answer'], 'numbers' => array( '120', '111', '$98,765.50' ), 'labels' => array( 'Jobs', '2025', 'Springfield' ) ) );
		$this->assertSame( $want, ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ) );
		$this->assertSame( $want, ZANA_Agg_Lane::chat_figures( '9', 'zana_send_message' ) );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 1, 'zana_send_message' ), 'another account named' );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_load_session' ), 'another action than this request\'s' );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, array( 'zana_send_message' ) ) );
		$_REQUEST = array( 'action' => 'zana_list_sessions' );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_list_sessions' ), 'an action that carries no answers' );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ), 'an action this request is not' );
		$_REQUEST                         = array( 'action' => 'zana_send_message' );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ), 'somebody else signed in' );
		$GLOBALS['zdz_test_current_user'] = 9;
		Zdz_Test_Agg_Kernel::$off         = array( 9 => true );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ), 'the switch turned off meanwhile' );
		Zdz_Test_Agg_Kernel::$off   = array();
		Zdz_Test_Agg_Kernel::$level = array();
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ), 'the level turned off meanwhile' );
	}

	public function test_the_kernel_can_ask_it_as_agreed(): void {
		$m = new ReflectionMethod( 'ZANA_Agg_Lane', 'chat_figures' );
		$this->assertTrue( $m->isPublic() && $m->isStatic() );
		$this->assertSame( 2, $m->getNumberOfParameters() );
		$this->assertSame( array( 'zana_send_message', 'zana_load_session' ), ZANA_Agg_Lane::REPLY_ACTIONS );
		foreach ( array( Zdz_Test_Agg::body(), Zdz_Test_Agg::towns(), array( 'status' => 'small' ) + Zdz_Test_Agg::body() ) as $b ) {
			foreach ( self::send( $b ) ? ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ) : array() as $e ) {
				$this->assertSame( array( 'text', 'numbers', 'labels' ), array_keys( $e ) );
				foreach ( array( 'numbers', 'labels' ) as $k ) {
					$this->assertSame( array_values( $e[ $k ] ), $e[ $k ] );
					foreach ( $e[ $k ] as $x ) {
						$this->assertIsString( $x );
						$this->assertStringContainsString( $x, $e['text'], 'only what is written in it' );
					}
				}
				foreach ( $e['numbers'] as $n ) {
					$this->assertMatchesRegularExpression( '/\A\p{Sc}?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?\z/u', $n, 'one number in another form and the kernel drops the whole answer\'s' );
				}
			}
			Zdz_Test_Agg::set( array( 'carried' => array(), 'carried_uid' => 0 ) );
		}
	}

	public function test_a_refusal_names_nothing(): void {
		self::send( array( 'status' => 'not_available', 'message' => self::NO ), 'Who are our customers?', 0, 403 );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 9, 'zana_send_message' ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_options'], 'and nothing is kept beside the chat' );
	}

	public function test_numbers_written_another_way_are_not_named(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'number_format' => '1.234,56', 'currency' => 'EUR' ) );
		ZDZ_Business_Profile::flush();
		$a = self::text( Zdz_Test_Agg::towns( array( 'rows' => array( array( '2025', 'Springfield', 12345.5, false ), array( '2025', 'Northtown', 42, false ) ), 'total' => null ) ) );
		$this->assertStringContainsString( '12.345,50', $a['text'] );
		$this->assertSame( array(), $a['numbers'], 'the kernel would refuse the form, and with it every other figure of the answer' );
		$b = self::text( Zdz_Test_Agg::body( array( 'total' => null ) ) );
		$this->assertSame( array( '120' ), $b['numbers'] );
	}

	public function test_a_reopened_chat_names_each_of_its_answers(): void {
		$one = self::send( Zdz_Test_Agg::body() );
		$sid = $one['session_id'];
		$two = self::send( Zdz_Test_Agg::towns(), 'Revenue by town in 2025', $sid );
		self::send( array( 'status' => 'not_available' ), 'Who paid late?', $sid, 403 );
		$got = self::reopened( $sid );
		$this->assertSame( array( $one['answer'], $two['answer'] ), array_column( $got, 'text' ), 'the refusal has none' );
		$this->assertSame( array( '$12,345.50', '$1,001.00', '$13,346.50' ), $got[1]['numbers'] );

		// an answer whose words are no longer the ones its figures were kept with
		$GLOBALS['wpdb']->chat[ $one['message_id'] ]['body'] .= ' Invoice 120.';
		$this->assertSame( array( $two['answer'] ), array_column( self::reopened( $sid ), 'text' ) );
		// the same words from the account itself are its question, not an answer
		$GLOBALS['wpdb']->chat[ $two['message_id'] ]['role'] = 'user';
		$this->assertSame( array(), self::reopened( $sid ) );
	}

	public function test_figures_kept_for_one_account_are_never_given_for_another(): void {
		$r   = self::send( Zdz_Test_Agg::body() );
		$sid = $r['session_id'];
		Zdz_Test_Agg_Kernel::$on[14]      = true;
		Zdz_Test_Agg_Kernel::$level[14]   = 'aggregate';
		$GLOBALS['zdz_test_current_user'] = 14;
		$_REQUEST                         = array( 'action' => 'zana_load_session' );
		Zdz_Test_Agg::set( array( 'carried' => array(), 'carried_uid' => 0 ) );
		$row = array( array( 'id' => $r['message_id'], 'role' => 'assistant', 'body' => $r['answer'] ) );
		ZANA_Agg_Lane::carry_session( $sid, 14, $row, 'zana_load_session' );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 14, 'zana_load_session' ), 'the same chat, the same words, another account' );
		$GLOBALS['zdz_test_current_user'] = 1;
		ZANA_Agg_Lane::carry_session( $sid, 1, $row, 'zana_load_session' );
		$this->assertSame( array(), ZANA_Agg_Lane::chat_figures( 1, 'zana_load_session' ), 'and nothing for an account that is not totals only' );
	}

	public function test_the_figures_go_with_their_chat_and_their_account(): void {
		$one = self::send( Zdz_Test_Agg::body() )['session_id'];
		$two = self::send( Zdz_Test_Agg::body() )['session_id'];
		$GLOBALS['zdz_test_options']['zana_agg_figs_note'] = 'kept';
		$this->assertArrayHasKey( ZANA_Agg_Lane::FIGS_OPT . $one, $GLOBALS['zdz_test_options'] );
		ZANA_Agg_Lane::forget_sessions( array( $one, 0, 'x' ) );
		$this->assertArrayNotHasKey( ZANA_Agg_Lane::FIGS_OPT . $one, $GLOBALS['zdz_test_options'] );
		$this->assertArrayHasKey( ZANA_Agg_Lane::FIGS_OPT . $two, $GLOBALS['zdz_test_options'] );
		ZANA_Agg_Lane::forget_account( 1 );
		$this->assertArrayHasKey( ZANA_Agg_Lane::FIGS_OPT . $two, $GLOBALS['zdz_test_options'], 'another account\'s' );
		ZANA_Agg_Lane::forget_account( 9 );
		$this->assertSame( array( 'zana_agg_figs_note' => 'kept' ), $GLOBALS['zdz_test_options'] );
	}

	public function test_a_chat_keeps_the_figures_of_its_latest_three_hundred_answers(): void {
		$r   = self::send( Zdz_Test_Agg::body() );
		$key = ZANA_Agg_Lane::FIGS_OPT . $r['session_id'];
		$one = $GLOBALS['zdz_test_options'][ $key ][ $r['message_id'] ];
		$all = array();
		for ( $i = 100; $i < 100 + ZANA_Agg_Lane::FIGS_KEEP; $i++ ) {
			$all[ $i ] = $one;
		}
		$GLOBALS['zdz_test_options'][ $key ] = $all;
		$GLOBALS['wpdb']->chat[900]          = array( 'id' => 900, 'session_id' => 0, 'user_id' => 0, 'role' => 'user', 'body' => '' );
		$last                                = self::send( Zdz_Test_Agg::body(), 'And again?', $r['session_id'] )['message_id'];
		$ids                                 = array_keys( $GLOBALS['zdz_test_options'][ $key ] );
		$this->assertCount( ZANA_Agg_Lane::FIGS_KEEP, $ids );
		$this->assertSame( array( 101, $last ), array( $ids[0], end( $ids ) ), 'the oldest goes' );
	}

	/* ── its page, and the nets behind the places that refuse ───────────────── */

	public function test_the_page_offers_what_such_a_chat_can_do(): void {
		$on = array( 'memory' => true, 'docs' => true, 'dm' => false );
		$this->assertSame( array( 'memory' => false, 'docs' => false, 'dm' => false ), ZANA_Agg_Lane::features( $on, 9 ) );
		$this->assertSame( $on, ZANA_Agg_Lane::features( $on, 8 ) );
		$this->assertSame( array( 'Which invoices are unpaid?' ), ZANA_Agg_Lane::starters( array( 'Which invoices are unpaid?' ), 12 ) );
		$q = ZANA_Agg_Lane::starters( array( 'Which invoices are unpaid?' ), 9 );
		$this->assertCount( 4, $q );
		$this->assertStringNotContainsString( 'invoice', strtolower( implode( ' ', $q ) ) );
		$this->assertStringContainsString( 'totals only', ZANA_Surface::config( 9, false, true )['i18n']['pvNote'], 'and says what it is' );
		foreach ( array( 8, 12, 1 ) as $uid ) {
			$this->assertSame( ZANA_Surface::words(), array_diff_key( ZANA_Surface::config( $uid, false, 1 !== $uid )['i18n'], array( 'empty' => 1 ) ), 'account ' . $uid . ': as before' );   // empty: no Ai model is set in this test
			$this->assertTrue( ZANA_Surface::config( $uid, false, 1 !== $uid )['no_ai'] );
		}
	}

	public function test_every_verb_of_the_app_refuses_it(): void {
		$asked = array();
		$run   = function ( $args = array() ) use ( &$asked ) {
			$asked[] = $args;
			return array( 'success' => true, 'rows' => array( 'Alex Example' ) );
		};
		$caps = ZANA_Agg_Lane::guard_verbs( array(
			'example.registered_with_a_callable' => array( 'callable' => $run, 'descriptor' => array( 'app' => ZANA_APP_ID ) ),
			'example.registered_with_a_callback' => array( 'callback' => $run, 'app' => ZANA_APP_ID ),
			'example.of_another_app'             => array( 'callable' => $run, 'descriptor' => array( 'app' => 'jobs' ) ),
			'example.not_a_row'                  => 'x',
		) );
		$this->assertSame( 'x', $caps['example.not_a_row'] );
		$this->assertSame( $run, $caps['example.of_another_app']['callable'], 'another app\'s verb is its own' );
		$no = function ( string $verb ) {
			return array( 'success' => false, 'answered' => false, 'denied' => true, 'reason' => 'access_level', 'message' => self::NO, 'verb' => $verb );
		};
		$this->assertSame( $no( 'example.registered_with_a_callable' ), $caps['example.registered_with_a_callable']['callable']( array( 'user_id' => 9 ) ) );
		$this->assertSame( $no( 'example.registered_with_a_callback' ), $caps['example.registered_with_a_callback']['callback']( array( 'requesting_user_id' => 9 ) ) );
		$this->assertSame( $no( 'example.registered_with_a_callback' ), $caps['example.registered_with_a_callback']['callback'](), 'the one signed in, with nobody named' );
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertTrue( $caps['example.registered_with_a_callable']['callable']( array( 'user_id' => 9 ) )['denied'], 'named, with nobody signed in' );
		$this->assertSame( array(), $asked, 'none of them ran' );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertTrue( $caps['example.registered_with_a_callable']['callable']( array( 'user_id' => 1, 'q' => 'x' ) )['success'] );
		$this->assertSame( array( array( 'user_id' => 1, 'q' => 'x' ) ), $asked, 'anyone else: as it came' );
		$this->assertSame( array(), ZANA_Agg_Lane::guard_verbs( null ) ?? array() );
	}

	public function test_every_rest_route_of_the_app_refuses_it(): void {
		$to = function ( string $route ) {
			$req = new class( $route ) {
				private $route;
				public function __construct( $r ) { $this->route = $r; }
				public function get_route() { return $this->route; }
			};
			return ZANA_Agg_Lane::refuse_rest( null, array(), $req );
		};
		foreach ( array( '/zorderz/v1/analytics/chat', '/zorderz/v1/analytics/research/12', '/zorderz/v1/analytics/invoice-doc', '/Zorderz/V1/Analytics/memory' ) as $route ) {
			$r = $to( $route );
			$this->assertInstanceOf( 'WP_Error', $r, $route );
			$this->assertSame( array( self::NO, array( 'status' => 403 ) ), array( $r->get_error_message(), $r->get_error_data() ) );
		}
		$this->assertNull( $to( '/zorderz/v1/notifications/unread-count' ), 'another part\'s route is its own' );
		$GLOBALS['zdz_test_current_user'] = 8;
		$this->assertNull( $to( '/zorderz/v1/analytics/chat' ), 'and the rest of the kernel\'s rules decide for everyone else' );
		$this->assertNull( ZANA_Agg_Lane::refuse_rest( null ) );
	}

	/** Every admin-ajax action this app answers is one of the account's own, refused before its handler, or refuses it itself. */
	public function test_every_admin_ajax_action_of_the_app_is_accounted_for(): void {
		$found = array();
		foreach ( glob( ZANA_DIR . 'includes/*.php' ) as $f ) {
			preg_match_all( "/add_action\(\s*'wp_ajax_(?:nopriv_)?(zana_[a-z_]+)'/", (string) file_get_contents( $f ), $m );
			$found = array_merge( $found, $m[1] );
		}
		$found   = array_values( array_unique( $found ) );
		$its_own = array( 'zana_send_message', 'zana_load_session', 'zana_list_sessions', 'zana_refresh_nonce' );
		$no_pv   = array( 'zana_push_subscribe', 'zana_push_unsubscribe', 'zana_push_test' );   // ZANA_Push::refused(): no account in Privacy View
		$runner  = array( 'zana_run_loopback' );                                              // a signed start of a queued turn: the turn refuses (ZANA_Chat::send())
		$this->assertSame( array(), array_values( array_diff( $found, $its_own, ZANA_Agg_Lane::CLOSED_AJAX, $no_pv, $runner ) ), 'a new action: is it closed to an account whose chat is totals only?' );
		$this->assertSame( array(), array_values( array_diff( $its_own, $found ) ) );
		$dm = (string) file_get_contents( ZANA_DIR . 'includes/class-zana-dm-card.php' );
		$this->assertStringContainsString( "const ACTION = 'zana_confirm_zim_dm';", (string) preg_replace( '/ {2,}/', ' ', $dm ), 'the send of a drafted message is one of the closed ones' );
	}

	public function test_how_it_is_wired(): void {
		$app = (string) file_get_contents( ZANA_DIR . 'app.php' );
		$this->assertStringContainsString( "zdz_app_file( ZANA_DIR . 'includes/class-zana-agg-lane.php' );\nZANA_Agg_Lane::boot();", $app );
		$src  = (string) file_get_contents( ZANA_DIR . 'includes/class-zana-agg-lane.php' );
		$boot = substr( $src, (int) strpos( $src, 'public static function boot()' ), 1100 );
		foreach ( array(
			"add_action( 'wp_ajax_' . \$a, array( __CLASS__, 'refuse_ajax' ), 0 );",
			"add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'refuse_rest' ), 0, 3 );",
			"add_filter( 'zdz_register_capabilities', array( __CLASS__, 'guard_verbs' ), 2000 );",
			"add_action( 'deleted_user', array( __CLASS__, 'forget_account' ), 10, 1 );",
			"add_filter( 'zana_chat_features', array( __CLASS__, 'features' ), 100, 2 );",
			"add_filter( 'zana_chat_starters', array( __CLASS__, 'starters' ), 100, 2 );",
		) as $hook ) {
			$this->assertStringContainsString( $hook, $boot );
		}
		foreach ( glob( ZANA_DIR . 'includes/*.php' ) as $f ) {
			preg_match_all( "/add_filter\( 'zdz_register_capabilities', array\( [^)]+\), (\d+) \)/", (string) file_get_contents( $f ), $m );
			foreach ( 'class-zana-agg-lane.php' === basename( $f ) ? array() : $m[1] as $p ) {
				$this->assertLessThan( 2000, (int) $p, basename( $f ) . ': its verbs are there before the net is put over them' );
			}
		}
		$this->assertStringContainsString( 'ZANA_Agg_Lane::REFUSAL', (string) file_get_contents( ZANA_DIR . 'includes/class-zana-chat.php' ) );
	}

	/* ── the chat page, in Node ─────────────────────────────────────────────── */

	public function test_the_page_draws_a_mark_with_a_backslash_before_it_as_itself(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) ); // sentinel:allow fixed command, no input
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not installed here' );
		}
		$label = '[a](https://example.com/x) **b** _c_ `d` ~~e~~ # ! | alex@example.com https://example.com/y \\ z';
		$a     = self::text( Zdz_Test_Agg::towns( array( 'title' => $label, 'groups' => array( $label, 'Springfield' ), 'rows' => array( array( '2025', $label, 42, false ), array( '2025', 'Springfield', 58, false ) ) ) ) );
		$code  = (string) file_get_contents( __DIR__ . '/support/chat-escape-cases.js' );
		$kit   = ZANA_DIR . 'assets/js/chat-kit.js';
		$out   = shell_exec( escapeshellarg( $node ) . ' -e ' . escapeshellarg( $code ) . ' ' . escapeshellarg( $kit ) . ' ' . escapeshellarg( base64_encode( $a['text'] ) ) ); // sentinel:allow every argument is escapeshellarg()'d
		$k     = json_decode( (string) $out, true );
		$this->assertIsArray( $k, (string) $out );

		$this->assertSame( array( array( 't' => 'strong', 'c' => array( array( 't' => 'text', 'v' => $label ) ) ) ), $k['title'], 'the title is one run of bold words: no link, no mark' );
		$this->assertSame( array( array( 't' => 'text', 'v' => $label ) ), $k['cell'], 'and so is a group\'s name in the table' );
		$this->assertSame( array( '', 'right' ), $k['align'] );
		$this->assertSame( 2, $k['rows'] );
		$this->assertStringContainsString( $label, $k['copied'], 'Copy gives the plain words' );
		$this->assertStringNotContainsString( '\\[', $k['copied'] );

		$this->assertSame( '1.5 * 2 [x]', $k['plain'], 'anywhere in an answer' );
		$this->assertSame( array( array( 't' => 'text', 'v' => 'C:\\Users\\alex' ) ), $k['path'], 'a backslash before a letter is a backslash' );
		$this->assertSame( array( array( 't' => 'code', 'v' => '\\d+\\.\\d+' ) ), $k['code'], 'and code is left as it is' );
		$this->assertStringStartsWith( "Use \\d+\\.\\d+ or\n", $k['codeCopied'], 'copied as it is too' );
		$this->assertStringContainsString( "\na\\*b\n", $k['codeCopied'] );
		$this->assertStringEndsWith( 'then 1.5', $k['codeCopied'] );
		$this->assertSame( array( array( 't' => 'text', 'v' => 'end\\' ) ), $k['last'] );
		$this->assertSame( array( array( 't' => 'strong', 'c' => array( array( 't' => 'text', 'v' => 'bold' ) ) ) ), $k['bold'], 'a mark without one is still a mark' );
	}

	/* ── the plugin deleted ─────────────────────────────────────────────────── */

	public function test_deleting_the_plugin_takes_the_kept_figures_and_nothing_else(): void {
		$file = dirname( __DIR__, 2 ) . '/zorderz-apps/uninstall.php';
		$run  = function ( string $define ) use ( $file ) {
			$code = $define . 'class W { public $options = "wp_options"; public $sql = array(); function esc_like( $s ) { return addcslashes( $s, "_%\\\\" ); }'
				. ' function prepare( $q, ...$a ) { return array( $q, $a ); } function get_col( $q ) { $this->sql[] = $q; return array( "zana_agg_figs_12", "zana_agg_figs_note", "zana_agg_figs_7", "zanaXaggXfigsX3" ); } }'
				. ' $wpdb = new W(); $gone = array(); function delete_option( $k ) { $GLOBALS["gone"][] = $k; return true; }'
				. ' require ' . var_export( $file, true ) . '; echo json_encode( array( $gone, $wpdb->sql ) );';
			return shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1' ); // sentinel:allow every argument is escapeshellarg()'d; runs the repository's own file with stand-ins
		};
		$this->assertSame( '', (string) $run( '' ), 'opened by itself it does nothing' );
		$got = json_decode( (string) $run( 'define( "WP_UNINSTALL_PLUGIN", "zorderz-apps/zorderz-apps.php" ); ' ), true );
		$this->assertSame( array( 'zana_agg_figs_12', 'zana_agg_figs_7' ), $got[0] ?? null );
		$this->assertSame( array( array( 'SELECT option_name FROM wp_options WHERE option_name LIKE %s', array( 'zana\\_agg\\_figs\\_%' ) ) ), $got[1] ?? null );
	}
}
