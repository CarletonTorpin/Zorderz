<?php
/**
 * What the chat knows about the asker's own work and about one document: a salesperson without the company's figures is
 * answered with their own counts and never an amount or a colleague's job; an invoice or estimate named by its number is
 * answered from the document, to the people who may open it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-copy-age.php';
require_once ZANA_DIR . 'includes/class-zana-billing-down.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

final class ChatOwnWorkTest extends TestCase {

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$inv = array();
		$est = array();
		$add = function ( int $id, string $d, float $amount, string $rep, string $who, float $owed = 0.0, ?string $due = null ) use ( &$inv ) {
			$inv[] = array( 'id' => $id, 'invoice_number' => (string) ( 1000 + $id ), 'customer_id' => $id, 'customer_name' => $who, 'city' => 'Springfield', 'zip' => '', 'd' => $d, 'due_date' => $due ?? $d, 'paid_date' => $owed > 0 ? null : $d, 'amount' => $amount, 'paid' => $amount - $owed, 'outstanding' => $owed, 'vis_state' => 0, 'status' => 4, 'lead_source' => '', 'rep_code' => $rep, 'mix' => '{"Lamps":' . $amount . '}', 'brands' => '{}' );
		};
		$add( 1, '2026-06-02', 1111.0, 'AB', 'Alex Example' );
		$add( 2, '2026-06-04', 2222.0, 'AB', 'Jordan Example', 2222.0, '2026-06-05' );
		$add( 3, '2026-06-05', 3333.0, 'CD', 'Sam Example', 3333.0, '2026-06-06' );
		$add( 4, '2026-05-05', 4444.0, 'AB/CD', 'Riley Example' );
		foreach ( array( array( 21, '2026-06-01', 'AB', 0, 0, 'sent', 'Casey Example' ), array( 22, '2026-05-20', 'AB', 0, 0, 'viewed', 'Blake Example' ), array( 23, '2026-06-03', 'CD', 0, 0, 'sent', 'Quinn Example' ), array( 24, '2026-06-04', 'AB', 1, 1, 'invoiced', 'Robin Example' ), array( 25, '2025-01-04', 'AB', 0, 0, 'sent', 'Morgan Example' ) ) as $e ) {
			$est[] = array( 'id' => $e[0], 'estimate_number' => (string) ( 2000 + $e[0] ), 'customer_id' => $e[0], 'customer_name' => $e[6], 'city' => 'Springfield', 'zip' => '', 'd' => $e[1], 'amount' => 777.0, 'accepted' => $e[3], 'invoiced' => $e[4], 'status_label' => $e[5], 'vis_state' => 0, 'lead_source' => '', 'rep_code' => $e[2], 'mix' => '{}', 'brands' => '{}' );
		}
		$all = array( 'invoices' => $inv, 'estimates' => $est, 'payments' => array() );
		ZANA_Ledger_Figures::$rows         = function ( $kind ) use ( $all ) { return $all[ $kind ] ?? array(); };
		ZANA_Ledger_Answers::$ready        = true;
		ZANA_Ledger_Answers::$relabelling  = false;
		ZANA_Ledger_Answers::$cities       = array( 'Springfield' );
		ZANA_Ledger_Answers::$zips         = array();
		ZANA_Ledger_Answers::$categories   = array();
		ZANA_Ledger_Access::$reps          = array( 'AB' => 'Alex Rep', 'CD' => 'Jordan Rep' );
		$GLOBALS['zdz_test_filters']       = array();
	}

	protected function tearDown(): void {
		ZANA_Invoice_Doc::$ledger  = null;
		ZANA_Invoice_Doc::$fetcher = null;
		ZANA_Invoice_Doc::$breadth = null;
		zdz_test_ldg_reset();
		unset( $GLOBALS['zdz_test_filters'] );
	}

	/** Nothing in it is an amount of the fixtures, in any spelling, or a currency sign. */
	private function no_money( string $s ): void {
		$this->assertDoesNotMatchRegularExpression( '/\p{Sc}/u', $s );
		$this->assertDoesNotMatchRegularExpression( '/1,?111|2,?222|3,?333|4,?444|777|5,?555|6,?666|7,?777/', $s );
	}

	private function said( string $q ): string {
		$r = ZANA_Copy_First::route( 7, $q );
		return null === $r ? '' : (string) $r['answer'];
	}

	public function test_a_salesperson_is_answered_about_their_own_jobs_in_counts(): void {
		zdz_test_ldg_as( 'sales' );
		$a = $this->said( 'How many jobs have I sold this month?' );
		$this->assertStringContainsString( '**2 jobs**', $a );
		$this->assertStringContainsString( '(you)', $a );
		$this->no_money( $a );
		$a = $this->said( 'my sales this month vs last month' );
		$this->assertStringContainsString( '**2** vs **1** jobs', $a );
		$this->assertStringContainsString( 'counts here, not amounts', $a, 'asked for money: told why there is none' );
		$this->no_money( $a );
		$a = $this->said( 'my estimates this year by month' );
		$this->assertStringContainsString( '3 estimates', $a );
		$this->no_money( $a );
	}

	/** @dataProvider asks */
	public function test_no_amount_reaches_them_whatever_is_asked( string $q ): void {
		zdz_test_ldg_as( 'sales' );
		$a = $this->said( $q );
		$this->assertNotSame( '', $a, $q );
		$this->no_money( $a );
	}

	public static function asks(): array {
		$out = array();
		foreach ( array( 'how much did I sell this year', 'what is my average job this year', 'my sales by month this year', 'my sales by town this year', 'what do my customers still owe', 'how much of my invoices is overdue',
			'how many of my invoices were paid in full this year', 'my sales by product line this year', 'my new customers this year', 'what share of sales was mine this year', 'conversion rate of my estimates this year', 'my top customers this year' ) as $q ) {
			$out[ $q ] = array( $q );
		}
		return $out;
	}

	public function test_nothing_of_a_colleague_or_the_company(): void {
		zdz_test_ldg_as( 'sales' );
		foreach ( array( 'how many jobs did we sell this month', 'how many jobs has Jordan sold this month', 'sales by salesperson this month', 'which invoices are overdue', 'my sales by salesperson this month' ) as $q ) {
			$this->assertSame( '', $this->said( $q ), $q );
		}
		$this->assertStringContainsString( '**2 jobs**', $this->said( 'how many jobs did Alex sell this month' ), 'their own name is themselves' );
	}

	public function test_their_open_estimates_and_unpaid_invoices_are_listed_by_name_without_amounts(): void {
		zdz_test_ldg_as( 'sales' );
		$a = $this->said( 'Which of my estimates should I follow up on today?' );
		$this->assertStringContainsString( '#2021', $a );
		$this->assertLessThan( strpos( $a, '#2021' ), strpos( $a, '#2022' ), 'the oldest first' );
		$this->assertStringNotContainsString( 'Quinn', $a, 'a colleague\'s' );
		$this->assertStringNotContainsString( 'Robin', $a, 'already an invoice' );
		$this->assertStringContainsString( '1 older estimate is also still open', $a );
		$this->no_money( str_replace( array( '#2021', '#2022' ), '', $a ) );
		$a = $this->said( 'which of my customers are overdue' );
		$this->assertStringContainsString( 'Jordan Example', $a );
		$this->assertStringNotContainsString( 'Sam Example', $a );
		$this->no_money( $a );
		$this->assertSame( '', ZANA_My_Figures::list_asked( 'my open estimates in Springfield for lamps' ), 'a word it does not know' );
	}

	public function test_no_code_is_said_and_never_answered_with_the_companys(): void {
		zdz_test_ldg_as( 'sales_nocode' );
		$a = $this->said( 'How many jobs have I sold this month?' );
		$this->assertSame( ZANA_My_Figures::no_code(), $a );
		$this->assertSame( ZANA_My_Figures::no_code(), $this->said( 'my open estimates' ) );
		$this->assertSame( '', $this->said( 'how many jobs did we sell this month' ) );
	}

	public function test_a_viewer_the_shared_device_and_privacy_view(): void {
		foreach ( array( 'tech', 'kiosk', 'demo' ) as $who ) {
			zdz_test_ldg_as( $who );
			$this->assertSame( '', $this->said( 'How many jobs have I sold this month?' ), $who );
			$this->assertSame( '', (string) ( ZANA_My_Figures::data_context( array(), 'how are my sales going this month', 7 )['text'] ?? '' ), $who );
		}
		ZANA_Ledger_Access::$context = function () { return array_merge( zdz_test_ldg_ctx( 'sales' ), array( 'privacy_view' => true ) ); };
		$this->assertStringContainsString( '**2 jobs**', $this->said( 'How many jobs have I sold this month?' ) );
		$this->assertSame( '', $this->said( 'my open estimates' ), 'a list names customers' );
		$this->assertSame( '', $this->said( 'my top customers this year' ) );
		$d = ZANA_My_Figures::data_context( array(), 'why are my sales slow this month', 7 );
		$this->assertStringNotContainsString( 'Example', (string) ( $d['text'] ?? '' ) );
	}

	public function test_the_model_gets_their_own_counts_and_is_told_there_are_no_amounts(): void {
		zdz_test_ldg_as( 'sales' );
		$d = ZANA_My_Figures::data_context( array( 'text' => 'Before.' ), 'Write me a short note on how my sales went this month', 7 );
		$this->assertStringStartsWith( 'Before.', $d['text'] );
		$this->assertStringContainsString( 'Jobs sold (invoices): 2', $d['text'] );
		$this->assertStringContainsString( 'shows no amounts', $d['text'] );
		$this->assertStringNotContainsString( 'Sam Example', $d['text'] );
		$this->assertTrue( $d['records'] );
		$this->no_money( $d['text'] );
		$d = ZANA_My_Figures::data_context( array(), 'help me plan which of my estimates to call about first', 7 );
		$this->assertStringContainsString( '#2022 | Blake Example', $d['text'] );
		$this->assertArrayNotHasKey( 'text', ZANA_My_Figures::data_context( array(), 'how did the company do this month', 7 ) );
		zdz_test_ldg_as( 'owner' );
		$this->assertArrayNotHasKey( 'text', ZANA_My_Figures::data_context( array(), 'how did my sales go this month', 7 ), 'the company\'s figures are handed over elsewhere' );
	}

	public function test_the_company_view_is_answered_as_before(): void {
		zdz_test_ldg_as( 'owner' );
		$this->assertMatchesRegularExpression( '/\p{Sc}/u', $this->said( 'how much did we sell this month' ) );
	}

	/* ─────────────────────────── one document by its number ─────────────────────────── */

	/** @dataProvider documents */
	public function test_which_questions_are_about_one_document( string $q, ?array $want ): void {
		$this->assertSame( $want, ZANA_Doc_Route::asked( $q ), $q );
	}

	public static function documents(): array {
		$out = array();
		foreach ( array(
			'What is on invoice 1001?'               => array( 'invoice', '1001' ),
			'what’s on estimate #1042'               => array( 'estimate', '1042' ),
			'invoice 1001'                           => array( 'invoice', '1001' ),
			'Show me estimate 1042, please'          => null,
			'show me estimate 1042 please'           => array( 'estimate', '1042' ),
			'#1042 estimate'                         => array( 'estimate', '1042' ),
			'open invoice no. 1001'                  => array( 'invoice', '1001' ),
			'Is invoice 1001 paid?'                  => array( 'invoice', '1001' ),
			'Has invoice 1001 been paid yet?'        => array( 'invoice', '1001' ),
			'How much is invoice 1001?'              => array( 'invoice', '1001' ),
			'what did we bill on invoice 1001'       => array( 'invoice', '1001' ),
			'who is invoice 1001 for?'               => array( 'invoice', '1001' ),
			'what is the total of quote AB-1042?'    => array( 'estimate', 'AB-1042' ),
			'email Sam about invoice 1001'           => null,
			'send estimate 1042'                     => null,
			'change estimate 1042 to three lamps'    => null,
			'how many invoices did we send in 2025'  => null,
			'invoice Sam for the lamps'              => null,
			'what is on the schedule for 10 June'    => null,
		) as $q => $w ) {
			$out[ $q ] = array( $q, $w );
		}
		return $out;
	}

	private function doc(): void {
		ZANA_Invoice_Doc::$ledger  = array( 'invoice' => array( '1001' => array( array( 'id' => 1, 'rep' => 'AB' ) ), '1003' => array( array( 'id' => 3, 'rep' => 'CD' ) ) ) );
		ZANA_Invoice_Doc::$breadth = function () { return null; };
		ZANA_Invoice_Doc::$fetcher = function ( $kind, $number ) {
			if ( 'invoice' !== $kind || ! in_array( $number, array( '1001', '1003' ), true ) ) {
				return null;
			}
			$n = '1001' === $number ? 1 : 3;
			return array( 'invoiceid' => $n, 'invoice_number' => $number, 'fname' => 'Alex', 'lname' => 'Example', 'create_date' => '2026-06-02', 'due_date' => '2026-07-02', 'v3_status' => 'sent',
				'amount' => array( 'amount' => '1111.00' ), 'paid' => array( 'amount' => '100.00' ), 'outstanding' => array( 'amount' => '1011.00' ),
				'lines' => array( array( 'name' => 'Lamp | tall', 'qty' => 3, 'amount' => array( 'amount' => '1111.00' ), 'unit_cost' => array( 'amount' => '370.33' ) ), array( 'name' => 'Location', 'description' => 'Springfield - (' . ( 1 === $n ? 'AB' : 'CD' ) . ')', 'amount' => array( 'amount' => '0' ) ) ) );
		};
	}

	public function test_a_document_is_answered_from_the_billing_system(): void {
		$this->doc();
		zdz_test_ldg_as( 'owner' );
		$a = (string) ZANA_Doc_Route::route( 7, 'What is on invoice 1001?' );
		$this->assertStringContainsString( '**Invoice #1001** · Alex Example', $a );
		$this->assertStringContainsString( '| Lamp tall | 3 | ', $a, 'a bar in a line does not break the table' );
		$this->assertStringContainsString( '1,111.00', $a );
		$this->assertStringContainsString( 'still owed', $a );
		zdz_test_ldg_as( 'sales' );
		$a = (string) ZANA_Doc_Route::route( 7, 'What is on invoice 1001?' );
		$this->assertStringContainsString( 'Lamp tall', $a, 'their own' );
		$this->assertStringNotContainsString( '111', $a );
		$this->assertStringNotContainsString( '370', $a );
		$other = (string) ZANA_Doc_Route::route( 7, 'What is on invoice 1003?' );
		$none  = (string) ZANA_Doc_Route::route( 7, 'What is on invoice 1999?' );
		$this->assertSame( str_replace( '1003', 'N', $other ), str_replace( '1999', 'N', $none ), 'a colleague\'s and one that is not there get the same words' );
		ZANA_Ledger_Access::$context = function () { return array_merge( zdz_test_ldg_ctx( 'owner' ), array( 'privacy_view' => true ) ); };
		$a = (string) ZANA_Doc_Route::route( 7, 'What is on invoice 1001?' );
		$this->assertStringNotContainsString( 'Alex', $a );
		$this->assertStringNotContainsString( '111', $a );
	}

	public function test_an_estimate_of_the_estimates_app_opens_as_its_card(): void {
		foreach ( array( 'ZDZ_Capabilities' => '/zorderz/inc/class-zdz-capabilities.php', 'ZANA_Ledger_Admin' => '/zorderz-apps/apps/analytics/includes/class-zana-ledger-admin.php' ) as $class => $file ) {
			if ( ! class_exists( $class ) ) {
				require_once dirname( __DIR__, 2 ) . $file;
			}
		}
		$this->doc();
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['zdz_test_current_user'] = 7;
		$GLOBALS['zdz_test_user_roles'][7] = array( 'administrator' );
		$asked = array();
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = static function ( $caps ) use ( &$asked ) {
			return $caps + array( 'estimate.card' => array( 'provider' => 'estimates', 'app' => '', 'tier' => 'viewer', 'needs_app' => false, 'outside' => false, 'side_effect' => false, 'callback' => static function ( $a ) use ( &$asked ) {
				$asked[] = $a['estimate_number'];
				return '1042' !== $a['estimate_number'] ? array( 'ok' => false, 'message' => 'no' ) : array( 'ok' => true, 'success' => true,
					'doc'  => array( 'kind' => 'estimate', 'number' => '1042', 'billed_to' => array( 'Robin [x](y) Example' ), 'issued' => '2026-06-02', 'status' => 'not-sent', 'money' => true, 'totals' => array( 'total' => 250 ) ),
					'card' => array( 'number' => '1042' ) );
			} ) );
		};
		ZDZ_Capabilities::flush();
		$a = (string) ZANA_Doc_Route::route( 7, 'Show me estimate 1042' );
		$this->assertStringContainsString( 'Estimate <a href="#" data-zana-doc-kind="estimate" data-zana-doc-number="1042" data-zana-doc-open="1">#1042</a> · Robin xy Example', str_replace( array( '(', ')' ), '', $a ) );
		$this->assertStringContainsString( 'not sent', $a );
		$this->assertStringContainsString( '250.00', $a );
		$this->assertStringNotContainsString( 'data-zana-doc-open', (string) ZANA_Doc_Route::route( 7, 'Show me estimate 1043' ), 'not one the app opens: asked for as before' );
		ZANA_Doc_Route::route( 7, 'What is on invoice 1001?' );
		$this->assertSame( array( '1042', '1043' ), $asked, 'an invoice is no estimate' );
		unset( $GLOBALS['zdz_test_filters']['zdz_register_capabilities'] );
		ZDZ_Capabilities::flush();
	}

	public function test_an_apps_own_ask_bar_answer_is_given_in_the_chat_and_never_in_privacy_view(): void {
		$this->doc();
		$seen = array();
		$GLOBALS['zdz_test_filters']['zana_quick_routes'] = function ( $r ) use ( &$seen ) {
			$r[] = function ( $q, $uid ) use ( &$seen ) {
				$seen[] = $q;
				return preg_match( '/^estimate 1042$|^my open estimates$/i', $q ) ? array( 'estimate', '**Estimate #1042** for Robin Example' ) : null;
			};
			return $r;
		};
		if ( 'none' === ( apply_filters( 'zana_quick_routes', array() ) ? 'some' : 'none' ) ) {
			$this->markTestSkipped( 'the stand-in for apply_filters does not run a filter given here' );
		}
		zdz_test_ldg_as( 'sales' );
		$this->assertStringContainsString( 'Robin Example', (string) ZANA_Doc_Route::route( 7, 'What is on estimate 1042?' ) );
		$this->assertStringContainsString( 'Robin Example', (string) ZANA_Doc_Route::quick( 7, 'my open estimates' ) );
		$this->assertNull( ZANA_Doc_Route::quick( 7, 'what should I do today' ) );
		$seen = array();
		ZANA_Ledger_Access::$context = function () { return array_merge( zdz_test_ldg_ctx( 'sales' ), array( 'privacy_view' => true ) ); };
		$this->assertNull( ZANA_Doc_Route::quick( 7, 'my open estimates' ) );
		zdz_test_ldg_as( 'kiosk' );
		$this->assertNull( ZANA_Doc_Route::quick( 7, 'my open estimates' ) );
		$this->assertSame( array(), $seen, 'not even asked' );
	}
}
