<?php
/**
 * "How many … did we sell …?" is counted by the counting verb, never by a model (ZANA_Count_Words, ZANA_Count_Route):
 *
 *   - which questions are piece counts, of what (the catalog's own names, aliases, nouns and subtypes) and when (one clear
 *     period, kept as said); jobs, customers and invoices are not pieces; a place, a person, a customer, a payment status,
 *     advice and stock are left alone (each month's own count, and two periods side by side: AssistantCountPartsTest);
 *   - the verb is asked for the count by invoice date with the paid count beside it; the words follow the basis it says it
 *     really used; "the same" when they are, both and why when they differ; paid first when the question is about pay;
 *   - a count that failed is said as that, never as 0; an item an older verb did not count is not "none"; lines nothing
 *     explains are said; totals are the verb's own;
 *   - only for someone who may see the whole company's figures and whom the registry lets ask;
 *   - a question that asks more gets the count as data, with how to quote it; "and in October?" is the same question.
 *
 * Made-up data: made-up lamps and shelves, round numbers.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
$zdz_anc_dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-';
foreach ( array( 'ledger-rules', 'ledger-access', 'ledger-periods', 'count-words', 'count-route' ) as $zdz_anc_f ) {
	require_once $zdz_anc_dir . $zdz_anc_f . '.php';
}

final class AssistantCountsTest extends TestCase {

	const ALEX = 71;   // may see the whole company's figures

	const ITEMS = array(
		'desk-lamp' => array( 'display_name' => 'Desk lamp', 'aliases' => array( array( 'value' => 'reading light' ), 'lámpara de mesa' ), 'unit_noun_singular' => 'lamp', 'unit_noun_plural' => 'lamps', 'subtype' => 'lamp' ),
		'floor-lamp' => array( 'display_name' => 'Floor lamp', 'aliases' => array(), 'unit_noun_singular' => 'lamp', 'unit_noun_plural' => 'lamps', 'subtype' => 'lamp' ),
		'oak-shelf'  => array( 'display_name' => 'Oak shelf', 'aliases' => array( 'shelf board' ), 'unit_noun_singular' => 'shelf', 'unit_noun_plural' => 'shelves', 'subtype' => 'shelving' ),
		'gift-box'  => array( 'display_name' => 'Gift box', 'aliases' => array(), 'unit_noun_singular' => 'unit', 'unit_noun_plural' => 'units', 'subtype' => '' ),
	);

	/** Every payload the verb was asked with. */
	private $asked = array();

	protected function setUp(): void {
		$GLOBALS['wpdb']                  = new ZDZ_Test_Empty_DB();
		$GLOBALS['zdz_test_options']      = array();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'administrator' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$this->asked                      = array();
		ZANA_Ledger_Periods::$now  = gmmktime( 15, 0, 0, 12, 13, 2026 );   // a Sunday
		ZANA_Ledger_Periods::$tz   = new DateTimeZone( 'UTC' );
		ZANA_Ledger_Access::$context = function ( $uid ) { return array( 'user_id' => $uid, 'tier' => 'admin', 'revenue' => true, 'others' => true ); };
		ZANA_Count_Route::reset();
		ZANA_Count_Words::$items = self::ITEMS;
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
		ZANA_Ledger_Periods::$now    = null;
		ZANA_Ledger_Periods::$tz     = null;
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger_Access::flush();
		ZANA_Count_Words::$items     = null;
		ZANA_Count_Route::$invoke    = null;
		ZANA_Count_Route::reset();
		ZDZ_Capabilities::flush();
		ZDZ_Core_LLM::set_instance( null );
		ZANA_LLM_Client::$decoder = null;
	}

	/** The verb answers with this (a reply, or a callable on the payload). */
	private function verb( $reply ): void {
		ZANA_Count_Route::reset();
		ZANA_Count_Route::$invoke = function ( $payload, $uid ) use ( $reply ) {
			$this->asked[] = $payload + array( 'uid' => $uid );
			return is_callable( $reply ) ? $reply( $payload ) : $reply;
		};
	}

	private static function sold( array $counts, array $paid = null, array $more = array() ): array {
		$r = array( 'success' => true, 'error' => '', 'counts' => $counts, 'units_total' => array_sum( $counts ), 'job_count' => 20, 'unclassified_lines' => 0, 'date_basis' => 'issued' );
		if ( null !== $paid ) {
			$r['paid_basis'] = array( 'success' => true, 'date_basis' => 'paid', 'counts' => $paid, 'units_total' => array_sum( $paid ), 'job_count' => 15, 'unclassified_lines' => 0, 'differs' => $counts !== $paid );
		}
		return array_merge( $r, $more );
	}

	/** [ ids, from, to, lead, whole ] as read, or null. */
	private static function read( string $q ): ?array {
		$r = ZANA_Count_Words::read( $q );
		return null === $r ? null : array( implode( ',', $r['ids'] ), $r['period'][0], $r['period'][1], $r['lead'], $r['whole'] );
	}

	private function say( string $q, array $history = array() ): ?string {
		return ZANA_Count_Route::route( self::ALEX, $q, $history );
	}

	public function test_a_fraction_is_said_as_a_fraction(): void {
		$this->verb( self::sold( array( 'desk-lamp' => 2.5 ), array( 'desk-lamp' => 1204.25 ) ) );
		$a = $this->say( 'How many desk lamps did we sell in November 2026?' );
		$this->assertStringContainsString( ': 2.5', $a );
		$this->assertStringContainsString( ': 1,204.25', $a );
		$this->verb( self::sold( array( 'desk-lamp' => 1204.0 ) ) );
		$this->assertStringContainsString( ': 1,204**', $this->say( 'How many desk lamps did we sell in November 2026?' ) );
	}

	/* ── what is read ─────────────────────────────────────────────────────── */

	public function test_plain_count_questions_are_understood_whole(): void {
		$nov  = array( '2026-11-01', '2026-11-30' );
		$y25  = array( '2025-01-01', '2025-12-31' );
		foreach ( array(
			'How many desk lamps did we sell last month?'                      => array( 'desk-lamp', $nov, 'sold' ),
			'how many desk lamps did we sell in November 2026'                 => array( 'desk-lamp', $nov, 'sold' ),
			'How many lamps did we sell in November?'                           => array( 'desk-lamp,floor-lamp', $nov, 'sold' ),
			'Can you tell me how many oak shelves we installed in 2025?'        => array( 'oak-shelf', $y25, 'sold' ),
			'number of reading lights sold in 2025'                             => array( 'desk-lamp', $y25, 'sold' ),
			'# of floor lamps we sold in Q3 2025'                               => array( 'floor-lamp', array( '2025-07-01', '2025-09-30' ), 'sold' ),
			'How many units did we sell this year?'                             => array( '', array( '2026-01-01', '2026-12-13' ), 'sold' ),
			'What was the total number of desk lamps and oak shelves sold in 2025?' => array( 'desk-lamp,oak-shelf', $y25, 'sold' ),
			'Desk lamps sold in November 2026?'                                => array( 'desk-lamp', $nov, 'sold' ),
			'Did we sell any oak shelves in 2025?'                              => array( 'oak-shelf', $y25, 'sold' ),
			'how many lamps did we do in the last 30 days'                      => array( 'desk-lamp,floor-lamp', array( '2026-11-14', '2026-12-13' ), 'sold' ),
			'How many desk lamps did our crews get paid for in November 2026?' => array( 'desk-lamp', $nov, 'paid' ),
			'how many desk lamps did we pay workers for last month'         => array( 'desk-lamp', $nov, 'paid' ),
			'How many desk lamps did we sell in November by paid date?'        => array( 'desk-lamp', $nov, 'paid' ),
			'How many lamps did the commission calculator count for November?'  => array( 'desk-lamp,floor-lamp', $nov, 'paid' ),
			'how many shelving did we sell yesterday'                           => array( 'oak-shelf', array( '2026-12-12', '2026-12-12' ), 'sold' ),
		) as $q => $want ) {
			$this->assertSame( array( $want[0], $want[1][0], $want[1][1], $want[2], true ), self::read( $q ), $q );
		}
	}

	public function test_a_question_that_asks_more_keeps_its_count_for_the_model(): void {
		foreach ( array(
			'How many desk lamps did we sell last month and was that a good month?',
			'How many desk lamps did we sell in 2025 compared with floor lamps?',
			'Can I see how many lamps we sold this year by type?',
			'¿Cuántas lámparas de mesa vendimos en noviembre de 2026?',
		) as $q ) {
			$r = self::read( $q );
			$this->assertNotNull( $r, $q );
			$this->assertFalse( $r[4], $q );
			$this->assertStringContainsString( 'desk-lamp', $r[0], $q );
		}
		$this->assertSame( array( '2026-11-01', '2026-11-30' ), array_slice( self::read( '¿Cuántas lámparas de mesa vendimos el mes pasado?' ), 1, 2 ) );
		$this->assertSame( 'paid', self::read( '¿Cuántas lámparas de mesa nos pagaron en noviembre?' )[3] );
	}

	public function test_what_is_no_piece_count_is_left_alone(): void {
		foreach ( array(
			'How many jobs did we do last month?', 'how many customers did we have in 2025', 'How many desk lamp jobs did we do last month?', 'number of invoices in November 2026',
			'How many desk lamps did we sell?',                                         // no period
			'How many desk lamps did we sell before June?', 'how many desk lamps in the first week of June 2025',   // unclear
			'How many gadgets did we sell last month?',                                  // not in the catalog
			'How many desk lamps did we sell in Northtown last month?', 'How many desk lamps did Casey sell last month?', 'how many desk lamps did casey sell in november',
			'how many desk lamps did we sell for riley in 2025', 'How many lamps did I sell last month and where?', 'how many unpaid desk lamps did we sell in 2025 in total by town',
			'How many desk lamps did we sell in 12345 last month?', 'how many desk lamps did each person install last month',
			'How many desk lamps should we sell this month to do better?', 'how many desk lamps are in stock this week', 'How many desk lamps were ordered last month?',
			'how many desk lamps did we quote last month', 'write an email about how many desk lamps we sold last month',
			'How many times did we sell last month?', 'What did we sell last month?', 'Desk lamp price for 3', 'desk lamps sold well in November, why?', 'desk lamps', '',
			'¿Cuántos clientes compraron lámparas en noviembre?', '¿Cuántas lámparas de mesa debemos vender en noviembre?', '¿Cuántas lámparas de mesa vendimos entre mayo y junio?',
			'¿Cuántas lámparas vendimos el 3 de noviembre?',
		) as $q ) {
			$this->assertNull( self::read( $q ), $q );
		}
		$this->assertNull( ZANA_Count_Words::read( str_repeat( 'How many desk lamps did we sell last month? ', 12 ) ), 'a long message' );
		ZANA_Count_Words::flush();
		ZANA_Count_Words::$items = array();
		$this->assertNull( self::read( 'How many units did we sell last month?' ), 'an empty catalog counts nothing' );
	}

	public function test_pieces_on_a_document_are_pieces(): void {
		$this->assertFalse( ZANA_Count_Words::counts_things( 'how many desk lamps were on the invoices last month' ) );
		$this->assertTrue( ZANA_Count_Words::counts_things( 'how many desk lamp jobs last month' ) );
		$this->assertTrue( ZANA_Count_Words::counts_things( 'how many of our customers' ) );
	}

	/* ── what is asked, and said ──────────────────────────────────────────── */

	public function test_the_verb_is_asked_by_invoice_date_with_the_paid_count_beside_it(): void {
		$this->verb( self::sold( array( 'desk-lamp' => 30 ), array( 'desk-lamp' => 30 ) ) );
		$this->assertSame( "**Desk lamp, sold in November 2026: 30**\n\nCounted by invoice date: every invoice dated in the period except drafts.\n\nThe count by the date paid is the same.", $this->say( 'How many desk lamps did we sell last month?' ) );
		$this->assertSame( array( array( 'date_start' => '2026-11-01', 'date_end' => '2026-11-30', 'kinds' => 'desk-lamp', 'date_basis' => 'issued', 'also_paid' => true, 'uid' => self::ALEX ) ), $this->asked );
		$this->say( 'How many desk lamps did we sell last month?' );
		$this->assertCount( 1, $this->asked, 'asked once a turn' );
		$this->say( 'How many units did we sell in 2025?' );
		$this->assertSame( 'all', $this->asked[1]['kinds'] );
	}

	public function test_both_counts_are_said_when_they_differ_and_why(): void {
		$this->verb( self::sold( array( 'desk-lamp' => 30 ), array( 'desk-lamp' => 25 ), array( 'unclassified_lines' => 3 ) ) );
		$a = (string) $this->say( 'How many desk lamps did we sell last month?' );
		$this->assertSame( 0, strpos( $a, "**Desk lamp, sold in November 2026: 30**\n\nCounted by invoice date" ) );
		$this->assertStringContainsString( "\n\nDesk lamp, paid in November 2026: 25\nCounted by the date paid: paid and part-paid invoices.\n\nWhy the two differ:", $a );
		$this->assertStringContainsString( '3 lines on those invoices match nothing in the catalog and are not counted.', $a );
		$b = (string) $this->say( 'How many desk lamps did our crews get paid for in November 2026?' );
		$this->assertSame( 0, strpos( $b, "**Desk lamp, paid in November 2026: 25**\n\nCounted by the date paid" ), 'a question about pay leads with the paid count' );
		$this->assertStringContainsString( 'Desk lamp, sold in November 2026: 30', $b );
		foreach ( array( $a, $b ) as $t ) {
			$this->assertStringNotContainsString( '$', $t, 'no money in a count' );
			$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $t );
			$this->assertTrue( ZANA_Count_Route::is_answer( $t ) );
		}
	}

	public function test_several_items_are_a_list_with_the_verbs_own_total(): void {
		$this->verb( self::sold( array( 'oak-shelf' => 10, 'desk-lamp' => 30, 'floor-lamp' => 20, 'gift-box' => 0 ), null, array( 'units_total' => 60 ) ) );
		$a = (string) $this->say( 'How many units did we sell in 2025?' );
		$this->assertSame( 0, strpos( $a, "**Sold in 2025: 60 pieces in all**\n- Desk lamp: 30\n- Floor lamp: 20\n- Oak shelf: 10\n\nCounted by invoice date" ), $a );
		$this->assertStringNotContainsString( 'Gift box', $a );
		$this->verb( self::sold( array( 'desk-lamp' => 30, 'oak-shelf' => 10 ), null, array( 'units_total' => 30 ) ) );
		$this->assertSame( 0, strpos( (string) $this->say( 'How many lamps did we sell in 2025?' ), "**Sold in 2025: 30 pieces in all**\n- Desk lamp: 30\n\n" ), 'only the items asked about are listed' );
		$this->assertSame( 'desk-lamp,floor-lamp', $this->asked[1]['kinds'] );
	}

	public function test_none_is_said_only_when_it_was_really_counted(): void {
		$this->verb( self::sold( array() ) );
		$this->assertSame( 0, strpos( (string) $this->say( 'How many desk lamps did we sell last month?' ), '**Desk lamp, sold in November 2026: 0**' ) );
		// an app that names no basis counts by the paid date, and only the items that earn a piece rate
		$old = array( 'success' => true, 'error' => '', 'counts' => array( 'desk-lamp' => 25 ), 'units_total' => 90, 'job_count' => 15, 'unclassified_lines' => 0 );
		$this->verb( $old );
		$a = (string) $this->say( 'How many desk lamps did we sell last month?' );
		$this->assertSame( 0, strpos( $a, '**Desk lamp, paid in November 2026: 25**' ), 'never called sold' );
		$this->assertStringContainsString( 'The count by invoice date is not available here, so this is not what was sold in the period.', $a );
		$this->assertNull( $this->say( 'How many oak shelves did we sell last month?' ), 'an item it did not count is not "none"' );
		$t = (string) $this->say( 'How many units did we sell last month?' );
		$this->assertStringContainsString( "**Desk lamp, paid in November 2026: 25**", $t );
	}

	public function test_a_failed_count_is_never_a_number(): void {
		foreach ( array(
			array( 'success' => false, 'error' => 'Unit count could not be completed.', 'counts' => array(), 'units_total' => 0, 'fetch_failed' => true ),
			array( 'success' => true, 'error' => 'Nothing was counted.', 'counts' => array( 'desk-lamp' => 0 ) ),
			array( 'success' => true, 'counts' => 'none' ),
			null,
		) as $r ) {
			$this->verb( function () use ( $r ) { return $r; } );
			$a = (string) $this->say( 'How many desk lamps did we sell last month?' );
			$this->assertStringContainsString( 'I could not make that count just now', $a );
			$this->assertDoesNotMatchRegularExpression( '/\d/', $a );
		}
		$this->verb( function () { throw new RuntimeException( 'down' ); } );
		$this->assertStringContainsString( 'I could not make that count', (string) $this->say( 'How many desk lamps did we sell last month?' ) );
		// the paid count beside it failed: it is not made up, and a question about pay is told
		$this->verb( self::sold( array( 'desk-lamp' => 30 ), null, array( 'paid_basis' => array( 'success' => false, 'date_basis' => 'paid', 'error' => 'x' ) ) ) );
		$a = (string) $this->say( 'How many desk lamps did we get paid for last month?' );
		$this->assertSame( 0, strpos( $a, '**Desk lamp, sold in November 2026: 30**' ) );
		$this->assertStringContainsString( 'The count by the date paid is not available just now.', $a );
	}

	/* ── who ──────────────────────────────────────────────────────────────── */

	public function test_only_someone_who_may_see_the_whole_companys_figures(): void {
		$this->verb( self::sold( array( 'desk-lamp' => 30 ) ) );
		foreach ( array(
			array( 'tier' => 'staff', 'others' => false ),
			array( 'tier' => 'viewer', 'others' => true ),
			array( 'tier' => 'admin', 'others' => true, 'is_kiosk' => true ),
			array( 'tier' => 'admin', 'others' => true, 'demo' => true ),
		) as $ctx ) {
			ZANA_Ledger_Access::$context = function () use ( $ctx ) { return $ctx; };
			$this->assertNull( $this->say( 'How many desk lamps did we sell last month?' ), json_encode( $ctx ) );
			$this->assertSame( array( 'text' => 'x' ), ZANA_Count_Route::data_context( array( 'text' => 'x' ), 'How many desk lamps did we sell last month and why?', self::ALEX ) );
		}
		$this->assertSame( array(), $this->asked, 'the verb is not even asked' );
		// the registry's word: a verb that is not there, or not for this person
		ZANA_Ledger_Access::$context = function ( $uid ) { return array( 'user_id' => $uid, 'tier' => 'staff', 'others' => true ); };
		ZANA_Count_Route::$invoke    = null;
		$this->assertFalse( ZANA_Count_Route::may( self::ALEX ), 'no such verb' );
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = function ( $caps ) {
			$caps['commission.units'] = array( 'callable' => function ( $args ) { $this->asked[] = $args; return self::sold( array( 'desk-lamp' => 5 ) ); }, 'descriptor' => array( 'needs_app' => false, 'side_effect' => false ) );
			return $caps;
		};
		ZDZ_Capabilities::flush();
		$this->assertTrue( ZANA_Count_Route::may( self::ALEX ) );
		$this->assertStringContainsString( 'November 2026: 5**', (string) $this->say( 'How many desk lamps did we sell last month?' ) );
		$this->assertSame( array( self::ALEX, 'issued' ), array( $this->asked[0]['user_id'], $this->asked[0]['date_basis'] ), 'as the signed-in person, through the registry' );
		$GLOBALS['zdz_test_user_roles'][ self::ALEX ] = array( 'zdz_sales' );
		$this->assertNull( $this->say( 'How many desk lamps did we sell in 2025?' ), 'the registry keeps an unmarked verb for administrators' );
	}

	/* ── "and in October?" ────────────────────────────────────────────────── */

	public function test_a_follow_up_changes_one_thing_and_keeps_the_rest(): void {
		$this->verb( function ( $p ) { return self::sold( array_fill_keys( explode( ',', $p['kinds'] ), 9 ) ); } );
		$h = array(
			array( 'role' => 'user', 'content' => 'How many desk lamps did we sell last month?' ),
			array( 'role' => 'assistant', 'content' => (string) $this->say( 'How many desk lamps did we sell last month?' ) ),
		);
		$this->assertStringContainsString( '**Desk lamp, sold in October 2026: 9**', (string) $this->say( 'and in October?', $h ) );
		$this->assertStringContainsString( '**Desk lamp, sold in 2025: 9**', (string) $this->say( 'What about 2025?', $h ) );
		$this->assertStringContainsString( '**Oak shelf, sold in November 2026: 9**', (string) $this->say( 'what about oak shelves', $h ), 'the period is kept' );
		$h2 = array_merge( $h, array( array( 'role' => 'user', 'content' => 'and in October?' ), array( 'role' => 'assistant', 'content' => (string) $this->say( 'and in October?', $h ) ) ) );
		$this->assertStringContainsString( '**Oak shelf, sold in October 2026: 9**', (string) $this->say( 'and oak shelves?', $h2 ) );
		foreach ( array( 'thanks', 'and why?', 'and in Northtown?', 'and oak shelves in October?', 'what about before June?', 'and jobs?' ) as $q ) {
			$this->assertNull( $this->say( $q, $h ), $q );
		}
		$h[1]['content'] = 'Thirty desk lamps.';
		$this->assertNull( $this->say( 'and in October?', $h ), 'only right after a count answer' );
	}

	/* ── the count as data ────────────────────────────────────────────────── */

	public function test_the_model_gets_the_count_with_how_to_quote_it(): void {
		$this->verb( self::sold( array( 'desk-lamp' => 30 ), array( 'desk-lamp' => 25 ), array( 'unclassified_lines' => 2 ) ) );
		$d = ZANA_Count_Route::data_context( array( 'text' => 'EARLIER' ), 'How many desk lamps did we sell last month and was that a good month?', self::ALEX );
		$t = $d['text'];
		$this->assertSame( 0, strpos( $t, "EARLIER\n\n=== PIECE COUNT in November 2026" ) );
		$this->assertStringContainsString( "Desk lamp, sold in November 2026: 30\n(Counted by invoice date", $t );
		$this->assertStringContainsString( "Desk lamp, paid in November 2026: 25\n(Counted by the date paid", $t );
		$this->assertStringContainsString( '2 lines on those invoices match nothing in the catalog', $t );
		foreach ( array( 'never add counts up yourself', 'Give the sold count first', 'whole company', 'never add up amounts from lines', 'Do not ask for a chart of units' ) as $w ) {
			$this->assertStringContainsString( $w, $t );
		}
		$t = ZANA_Count_Route::data_context( array(), '¿Cuántas lámparas de mesa nos pagaron en noviembre de 2026?', self::ALEX )['text'];
		$this->assertStringContainsString( 'Give the paid count first', $t );
		$this->verb( array( 'success' => false, 'error' => 'x' ) );
		$t = ZANA_Count_Route::data_context( array(), 'How many desk lamps did we sell last month and was that a good month?', self::ALEX )['text'];
		$this->assertStringContainsString( 'The count could not be made just now. Say so plainly. Never give 0', $t );
		$this->assertSame( array(), ZANA_Count_Route::data_context( array(), 'What did we earn last month?', self::ALEX ), 'any other question: nothing added' );
	}

	public function test_periods_in_words(): void {
		foreach ( array( 'last month' => 'in November 2026', 'this year' => 'in 2026 so far', 'today' => 'today', 'the last 30 days' => 'in the last 30 days (Nov 14 to Dec 13, 2026)', '2024 to 2025' => 'in 2024 to 2025 (Jan 1, 2024 to Dec 31, 2025)' ) as $q => $want ) {
			$this->assertSame( $want, ZANA_Count_Route::when( ZANA_Ledger_Periods::period_in( $q ) ), $q );
		}
	}

	/* ── a whole turn ─────────────────────────────────────────────────────── */

	public function test_a_plain_count_never_reaches_a_model(): void {
		$this->verb( self::sold( array( 'desk-lamp' => 30 ), array( 'desk-lamp' => 30 ) ) );
		$GLOBALS['wpdb'] = new Zdz_Test_Wpdb();
		$r               = new Zdz_Test_Router();
		$r->test_coder   = new Zdz_Test_Coder();
		$r->fake         = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( 'a model answered' ) ), array(), function () {} );
		ZDZ_Core_LLM::set_instance( $r );
		$out = ZANA_Chat::send( self::ALEX, 0, 'How many desk lamps did we sell last month?' );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( 'piece_count', $out['route'] );
		$this->assertSame( 0, strpos( $out['answer'], '**Desk lamp, sold in November 2026: 30**' ) );
		$this->assertSame( array(), $r->fake->requests );
		$this->assertTrue( $out['instant'], 'the page says it was worked out from the records' );
		$this->verb( array( 'success' => false, 'error' => 'the invoices could not be read' ) );
		$out = ZANA_Chat::send( self::ALEX, 0, 'How many desk lamps did we sell last month?' );
		$this->assertSame( 'piece_count', $out['route'] );
		$this->assertArrayNotHasKey( 'instant', $out, 'no count was given, so none was worked out' );
	}
}
