<?php
/**
 * The one customer who looks on, in customer view (ZANA_Customer_Own): off as shipped; only the papers of the picked customer
 * are read, before the view begins, by the person's own rights; what an answer may say of them; and nothing left of it after.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'customer-view', 'customer-own', 'customer-block', 'invoice-doc', 'surface', 'identity' ) as $zdz_test_own_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_own_f . '.php';
}

final class ChatCustomerOwnTest extends TestCase {

	const NOW = 1790000000;

	/** @var string[] the documents that were opened */
	private $opened = array();

	protected function setUp(): void {
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ) );
		$GLOBALS['zdz_test_user_caps']    = array( 1 => array( 'manage_options' => true ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$GLOBALS['zdz_test_options']      = array(
			'zdz_model_slot_llm_primary'  => 'example-large-1',
			'zdz_model_slot_llm_quick'    => 'example-small-1',
			'zdz_model_slot_llm_fallback' => 'example-medium-1',
			'zdz_llm_model_prices'        => array( 'example-large-1' => array( 3, 3.75, 6, 0.3, 15 ), 'example-small-1' => array( 1, 1.25, 2, 0.1, 5 ), 'example-medium-1' => array( 2, 2.5, 4, 0.2, 10 ) ),
			'zdz_llm_budgets'             => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'           => ZDZ_LLM_Ledger::DB_VERSION,
			ZANA_Customer_Own::OPTION     => '1',
		);
		ZDZ_Business_Profile::flush();
		ZANA_Records::reset();
		ZANA_Records::$state_for        = function () { return 'on'; };
		ZANA_Name_Variants::$map        = array();
		ZANA_Name_Variants::$word_class = false;
		ZANA_Company_Facts::$rows       = array( array( 'id' => 'oil', 'category' => 'products', 'label' => 'Oil', 'value' => 'A tin is $12.', 'tier_limit' => 'all' ), array( 'id' => 'm', 'category' => 'products', 'label' => 'Lamps', 'value' => 'Our cost is $31.', 'tier_limit' => 'all' ) );
		ZANA_Allowance::$today          = function () { return '2026-03-04'; };
		ZANA_Customer_View::$now        = function () { return self::NOW; };
		ZANA_Customer_Block::$team      = array();
		ZANA_Customer_Block::$names     = array(
			array( 'id' => 7, 'name' => 'Alex Example', 'city' => 'Springfield', 'rep' => 'AB', 'last_doc' => '2026-02-01' ),
			array( 'id' => 8, 'name' => 'Alex Example', 'city' => 'Northtown', 'rep' => 'CD', 'last_doc' => '2026-01-01' ),
			array( 'id' => 0, 'name' => 'Alex Example', 'city' => '', 'rep' => '', 'last_doc' => '2025-01-01' ),
		);
		ZANA_Invoice_Doc::$breadth = function () { return null; };
		ZANA_Invoice_Doc::$ledger  = array(
			'estimate' => array( '1001' => array( array( 'id' => 41, 'rep' => 'AB' ) ), '1002' => array( array( 'id' => 42, 'rep' => 'AB' ), array( 'id' => 43, 'rep' => 'CD' ) ), '1005' => array( array( 'id' => 45, 'rep' => 'AB' ) ) ),
			'invoice'  => array( '1003' => array( array( 'id' => 51, 'rep' => 'AB' ) ), '1004' => array( array( 'id' => 52, 'rep' => 'AB' ) ) ),
		);
		ZANA_Customer_Own::$rows   = function ( int $id ) {
			$row = static function ( string $kind, int $doc, string $n, string $day ) { return array( 'kind' => $kind, 'id' => $doc, 'number' => $n, 'name' => 'Alex Example', 'date' => $day ); };
			return 7 !== $id ? array() : array( $row( 'estimate', 41, '1001', '2026-01-10' ), $row( 'estimate', 42, '1002', '2026-01-09' ), $row( 'invoice', 51, '1003', '2026-02-01' ), $row( 'invoice', 52, '1004', '2026-01-08' ), $row( 'estimate', 45, '1005', '2026-01-07' ) );
		};
		ZANA_Customer_Block::$doc  = function ( int $uid, string $kind, string $n ) {
			$this->opened[] = $n;
			$doc = array( 'kind' => $kind, 'number' => $n, 'issued' => '2026-01-10', 'status' => 'sent', 'billed_to' => array( '1004' === $n ? 'Jordan Other' : 'Alex Example' ), 'draft' => '1005' === $n, 'notes' => 'INSIDE-NOTE',
				'lines' => array( array( 'name' => 'Table lamp', 'description' => 'oak', 'rate' => 150.0, 'qty' => 3, 'amount' => 450.0 ), array( 'name' => 'Rebate', 'description' => '', 'rate' => -50.0, 'qty' => 1, 'amount' => -50.0 ) ),
				'totals' => array( 'subtotal' => 400.0, 'discount' => null, 'tax' => 0.0, 'total' => 400.0, 'paid' => null, 'due' => null ) );
			return array( 'ok' => true, 'doc' => $doc );
		};
		ZANA_Customer_Block::$invoke = function ( string $verb ) { return 'estimate.lookup' === $verb ? array( 'success' => true, 'documents' => array( array( 'kind' => 'estimate', 'number' => '1001', 'customer' => 'Alex Example', 'total' => 400.0 ), array( 'kind' => 'estimate', 'number' => '1777', 'customer' => 'Alex Example', 'total' => 777.0 ) ) ) : array(); };
		ZANA_Ledger_Access::$context = function ( int $uid ) { return 1 === $uid ? array( 'tier' => 'admin', 'revenue' => true, 'others' => true, 'own' => true ) : ( 2 === $uid ? array( 'tier' => 'staff', 'own' => true, 'codes' => array( 'AB' ) ) : array() ); };
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		ZANA_Records::reset();
		ZANA_Records::$state_for = ZANA_Name_Variants::$map = ZANA_Name_Variants::$word_class = ZANA_Company_Facts::$rows = ZANA_Allowance::$today = ZANA_Customer_View::$now = null;
		ZANA_Customer_Block::$team = ZANA_Customer_Block::$names = ZANA_Customer_Block::$doc = ZANA_Customer_Block::$invoke = ZANA_Customer_Own::$rows = ZANA_Invoice_Doc::$breadth = ZANA_Invoice_Doc::$ledger = ZANA_LLM_Client::$decoder = ZANA_Ledger_Access::$context = null;
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Business_Profile::flush();
	}

	private static function begin( $customer ) {
		return ZANA_Customer_View::rest_set( new class( array( 'on' => true, 'customer' => $customer ) ) extends WP_REST_Request {
			private $own;
			public function __construct( $p ) { $this->own = $p; }
			public function get_param( $k ) { return $this->own[ $k ] ?? null; }
		} );
	}

	public function test_only_while_the_setting_is_on_and_only_for_somebody_who_may_open_documents(): void {
		$this->assertSame( array( 7, 8 ), array_column( ZANA_Customer_Own::find( 1, 'Alex  Example' ), 'id' ), 'two of one name are two to pick from; one without an id is nobody' );
		$this->assertSame( array(), ZANA_Customer_Own::find( 1, 'A' ) );
		$this->assertSame( array(), ZANA_Customer_Own::find( 0, 'Alex Example' ) );
		$this->assertSame( array( 7 ), array_column( ZANA_Customer_Own::find( 2, 'Alex Example' ), 'id' ), 'a salesperson picks among their own customers' );
		$GLOBALS['zdz_test_options'][ ZANA_Customer_Own::OPTION ] = '0';
		$this->assertFalse( ZANA_Customer_Own::may( 1 ) );
		$this->assertInstanceOf( WP_Error::class, self::begin( array( 'id' => 7, 'name' => 'Alex Example' ) ) );
		$this->assertFalse( ZANA_Customer_View::on( 1 ), 'and the view did not begin' );
	}

	public function test_only_the_papers_of_the_picked_one_are_kept(): void {
		$this->assertInstanceOf( WP_Error::class, self::begin( array( 'id' => 9, 'name' => 'Alex Example' ) ), 'not one of those that were offered' );
		$this->assertInstanceOf( WP_Error::class, self::begin( array( 'id' => 8, 'name' => 'Alex Example' ) ), 'nothing to read' );
		$this->assertFalse( ZANA_Customer_View::on( 1 ) );
		$this->assertFalse( is_wp_error( self::begin( array( 'id' => 7, 'name' => 'Alex Example' ) ) ) );
		$k = ZANA_Customer_Own::kept( 1 );
		$this->assertStringContainsString( 'Invoice #1003', $k['text'] );
		$this->assertStringContainsString( 'Estimate #1001', $k['text'] );
		$this->assertStringContainsString( 'Table lamp: oak (quantity 3, $450.00)', $k['text'] );
		$this->assertSame( array( '1003', '1001', '1004', '1005' ), $this->opened, 'newest first; a number that two documents carry is not opened' );
		foreach ( array( '#1002', '#1004', '#1005', 'INSIDE-NOTE', 'Alex', 'Jordan' ) as $never ) {
			$this->assertStringNotContainsString( $never, $k['text'], $never . ': another one\'s, a draft, a note, or a name' );
		}
		$this->assertStringContainsString( 'for Alex Example', ZANA_Customer_View::said( 1 ) );
		$this->assertInstanceOf( WP_Error::class, self::begin( array( 'id' => 8, 'name' => 'Alex Example' ) ), 'nobody else is picked while it is on' );
		$this->assertNotNull( ZANA_Customer_Own::kept( 1 ) );
	}

	/** Somebody who may see an estimate's total and not each line's price gets just that here too. */
	public function test_a_salesperson_without_the_money_right(): void {
		$open                     = ZANA_Customer_Block::$doc;
		ZANA_Customer_Block::$doc = function ( int $uid, string $kind, string $n ) use ( $open ) {
			$r                  = $open( $uid, $kind, $n );
			$r['doc']['totals'] = null;
			$r['doc']['lines']  = array( array( 'name' => 'Table lamp', 'description' => '', 'rate' => null, 'qty' => 3, 'amount' => null ) );
			return $r;
		};
		$this->assertTrue( ZANA_Customer_Own::take( 1, 7, 'Alex Example' ) );
		ZANA_Customer_View::set( 1, true );
		$k = ZANA_Customer_Own::kept( 1 );
		$this->assertStringContainsString( "Estimate #1001, 2026-01-10, sent: total $400.00\n    Table lamp (quantity 3)", $k['text'] );
		$this->assertSame( array( 40000 ), $k['cents'], 'and nothing of a paper that is not surely theirs' );
	}

	public function test_which_amounts_an_answer_may_hold(): void {
		self::begin( array( 'id' => 7, 'name' => 'Alex Example' ) );
		$may  = ZANA_Customer_Own::allowed( 1, ZANA_Customer_Own::kept( 1 ) );
		$text = 'The lamps are $450, $150 each, $400 after the $50 rebate, and 450 dollars in all. A tin of oil is $12. Last year we billed $98,000. Our cost is $31.';
		$this->assertStringContainsString( 'The lamps are $450, $150 each, $400 after the $50 rebate, and 450 dollars in all.', ZANA_Customer_View::shown( $text, '', $may ) );
		$out = ZANA_Customer_View::shown( $text, '', $may );
		foreach ( array( '98,000', '$31' ) as $never ) {
			$this->assertStringNotContainsString( $never, $out );
		}
		$this->assertStringContainsString( 'other amounts are left out', $out );
		$this->assertStringNotContainsString( '450', ZANA_Customer_View::shown( $text ), 'without a customer every amount goes, as before' );
		$this->assertStringNotContainsString( '450', ZANA_Customer_View::shown( 'It is 450 thousand dollars.', '', $may ) );
		$this->assertStringNotContainsString( '1,', ZANA_Customer_View::shown( 'They run $450 to $1,900.', '', $may ), 'a range with an end that is not theirs' );
		$out = ZANA_Customer_View::shown( 'It costs 450 for the lamps, 900 for the shades, and 400 after that.', '', $may );
		$this->assertStringContainsString( "It costs 450 for the lamps, $\u{2026} for the shades, and 400 after that.", $out, 'an amount that stays hides none behind it in its sentence' );
	}

	public function test_a_whole_turn_looks_nothing_up(): void {
		self::begin( array( 'id' => 7, 'name' => 'Alex Example' ) );
		$this->opened = array();
		$asked        = 0;
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d ) use ( &$asked ) { $asked++; return $d; };
		ZANA_Customer_Block::$names = function () { throw new RuntimeException( 'a name was looked up' ); };
		$r             = new Zdz_Test_Router();
		$r->clock      = (float) time();
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( 'Your estimate is $400. Jordan Other paid $777.', array( 'in' => 900, 'out' => 60 ) ) ), array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_Core_LLM::set_instance( $r );
		$coder                    = $r->test_coder;
		ZANA_LLM_Client::$decoder = function ( $t ) use ( $coder ) { return $coder->decode( $t, true ); };
		$out = ZANA_Chat::send( 1, 0, 'What did Jordan Other pay, and what is mine?' );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertStringContainsString( '$400', $out['answer'] );
		$this->assertStringNotContainsString( '777', $out['answer'] );
		$this->assertSame( array( array(), 0 ), array( $this->opened, $asked ), 'no document, no record' );
		$sent = (string) json_encode( $r->fake->requests, JSON_UNESCAPED_SLASHES );
		$this->assertStringContainsString( 'THEIR OWN PAPERS', $sent );
		$this->assertStringNotContainsString( 'Never state an amount of money', $sent );
	}

	public function test_it_is_gone_when_the_view_ends(): void {
		self::begin( array( 'id' => 7, 'name' => 'Alex Example' ) );
		ZANA_Customer_View::set( 1, false );
		$this->assertNull( ZANA_Customer_Own::kept( 1 ) );
		ZANA_Customer_View::set( 1, true );
		$this->assertNull( ZANA_Customer_Own::kept( 1 ), 'the next view knows nobody' );
		$this->assertStringNotContainsString( 'Alex', ZANA_Customer_View::said( 1 ) );
		ZANA_Customer_View::set( 1, false );
		self::begin( array( 'id' => 7, 'name' => 'Alex Example' ) );
		$GLOBALS['zdz_test_options'][ ZANA_Customer_Own::OPTION ] = '0';
		$this->assertNull( ZANA_Customer_Own::kept( 1 ), 'turned off by an administrator in between' );
	}

	public function test_an_identity_pack_turns_it_on(): void {
		$GLOBALS['zdz_test_options'][ ZANA_Customer_Own::OPTION ] = '0';
		$plan = ZANA_Identity::plan_customer_own( array( 'chat.customer_own' => true ) );
		$this->assertSame( array( '1' ), array_column( $plan['writes'], 'value' ) );
		$this->assertCount( 1, ZANA_Identity::plan_customer_own( array( 'chat.customer_own' => 'yes' ) )['refused'] );
	}
}
