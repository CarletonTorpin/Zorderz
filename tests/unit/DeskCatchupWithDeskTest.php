<?php
/**
 * The line with the desk itself: its gateway client (signed requests, sealed texts), its people and its ways to pay. Only
 * the two far ends are stand-ins: the documents store and the billing system.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupWithDeskTest extends DeskCatchupCase {

	private $heads = array();
	private $waits = array();

	protected function setUp(): void {
		$inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/';
		if ( ! is_file( $inc . 'class-zest-docs-gate.php' ) || ! is_file( $inc . 'class-zest-desk.php' ) ) {
			$this->markTestSkipped( 'The desk\'s server side is not in this copy.' );
		}
		require_once __DIR__ . '/support/desk-core-doubles.php';
		parent::setUp();
		$this->heads = array();
		$this->waits = array();
		ZEST_Desk_Catchup::$parts                       = array( 'gate' => 'ZEST_Docs_Gate', 'desk' => 'ZEST_Desk' ) + ZEST_Desk_Catchup::$parts;
		$GLOBALS['zdz_test_options']['zest_docs_gate_url'] = 'https://docs.example.com';
		$GLOBALS['zdz_test_options']['zest_desk_mode']     = 'on';
		ZEST_Docs_Gate::$secret    = 'example-secret-0123456789-abcdefghij';
		ZEST_Docs_Gate::$key       = base64_encode( str_repeat( "\x01", 32 ) );
		ZEST_Docs_Gate::$transport = function ( $url, $args ) {
			$this->heads   = $args['headers'];
			$this->waits[] = $args['timeout'];
			$r             = json_decode( $args['body'], true );
			$a             = DeskLineStore::call( (string) $r['op'], (array) $r['args'] );
			return array( 'response' => array( 'code' => $a['ok'] ? 200 : 409 ), 'body' => json_encode( $a ) );
		};
		ZEST_Docs_Gate::flush_creds();
		ZEST_Desk::flush();
	}

	protected function tearDown(): void {
		if ( class_exists( 'ZEST_Docs_Gate', false ) ) {
			ZEST_Docs_Gate::$transport = null;
			ZEST_Docs_Gate::$secret    = null;
			ZEST_Docs_Gate::$key       = null;
			ZEST_Desk::flush();
		}
		parent::tearDown();
	}

	/** Every text in the store, sealed with the desk's own key. */
	private function seal_all(): void {
		foreach ( DeskLineStore::$bodies as $id => $b ) {
			DeskLineStore::$bodies[ $id ] = ZEST_Docs_Gate::seal( DeskLineGate::unseal( $b ) );
		}
		foreach ( DeskLineStore::$pays as $id => $p ) {
			DeskLineStore::$pays[ $id ]['sealed'] = ZEST_Docs_Gate::seal( DeskLineGate::unseal( $p['sealed'] ) );
		}
	}

	public function test_an_estimate_its_invoice_and_a_payment_go_through_the_desks_own_client(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Desk::PAY_METHODS ] = array( array( 'key' => 'card', 'label' => 'By card', 'billing' => 'VISA' ), array( 'key' => 'check', 'label' => 'Check', 'number' => true, 'billing' => 'Check' ) );
		$e = DeskLine::doc( 'DESK-E-0304-RGAA' );
		$i = DeskLine::invoice( 'DESK-I-0304-RGAB', array( 'row' => array( 'from_doc' => $e ), 'body' => array( 'from_doc' => $e ) ) );
		$p = DeskLine::pay( $i, 5000, 'card' );
		$q = DeskLine::pay( $i, 20000, 'check', array(), '1234' );
		$this->seal_all();
		$r = DeskLine::run();
		$this->assertSame( array( 4, 1, '' ), array( $r['done'], $r['marked'], $r['why'] ) );
		foreach ( array( $e, $i, $p, $q ) as $id ) {
			$this->assertDone( $id );
		}
		$this->assertSame( array( 'VISA', 'Check' ), array_column( array_column( array_column( DeskLineBooks::created( 'payments' ), 'data' ), 'payment' ), 'type' ) );
		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $this->heads['X-Zdz-Sig'], 'signed' );
		$this->assertSame( array( true, true ), array( min( $this->waits ) >= 2, max( $this->waits ) <= 5 ) );
		$this->assertSame( '5001', $GLOBALS['wpdb']->rows[1]['billing_doc_id'] );
	}

	public function test_a_text_sealed_with_another_key_is_not_sent(): void {
		$e = DeskLine::doc( 'DESK-E-0304-RGAC' );
		$this->seal_all();
		ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x02", 32 ) );
		$this->assertSame( 'unseal_failed', DeskLine::run()['why'] );
		$this->assertBack( $e, 'cannot_unlock' );
		$this->assertNothingWritten();
	}

	/** @dataProvider broken_stores */
	public function test_a_store_that_does_not_answer_as_it_should( $answer ): void {
		$e = DeskLine::doc( 'DESK-E-0304-RGAD' );
		$this->seal_all();
		ZEST_Docs_Gate::$transport = static function () use ( $answer ) {
			return is_string( $answer ) ? new WP_Error( 'http', $answer ) : $answer;
		};
		$this->assertSame( 'store_unreachable', DeskLine::run()['why'] );
		$this->assertNothingWritten();
		$this->assertSame( 0, DeskLine::row( $e )['fb_tries'] );
	}

	public static function broken_stores(): array {
		return array(
			'no answer'        => array( 'timed out' ),
			'a page'           => array( array( 'response' => array( 'code' => 502 ), 'body' => '<html></html>' ) ),
			'it does not know this site' => array( array( 'response' => array( 'code' => 401 ), 'body' => '{"ok":false,"error":"unauthorized","message":""}' ) ),
		);
	}

	public function test_without_its_settings_nothing_is_asked(): void {
		DeskLine::doc( 'DESK-E-0304-RGAE' );
		ZEST_Docs_Gate::$secret = 'too short';
		$this->assertSame( 'not_configured', DeskLine::run()['why'] );
		$this->assertSame( array( array(), array() ), array( DeskLineStore::$calls, DeskLineBooks::$asked ) );
	}

	public function test_a_number_of_the_desks_is_one_the_line_takes(): void {
		foreach ( array( 'estimate', 'invoice' ) as $kind ) {
			for ( $n = 0; $n < 50; $n++ ) {
				$no = ZEST_Docs_Gate::new_number( $kind );
				$this->assertTrue( $this->call( 'is_desk', $kind, $no ), $no );
				$this->assertTrue( ZEST_Desk_Catchup::temp_like( $no ) );
			}
		}
	}

	public function test_the_salesperson_is_who_the_desk_says(): void {
		$this->assertSame( array( 7, 'SB', 'for' ), array_values( array_intersect_key( (array) ZEST_Desk_Catchup::salesperson( array( 'for' => array( 'uid' => 7 ) ), array( 'id' => 'd_' . str_repeat( 'a', 20 ) ) ), array_flip( array( 'uid', 'initials', 'how' ) ) ) ) );
		$this->assertNull( ZEST_Desk_Catchup::salesperson( array( 'for' => array( 'uid' => 99 ) ), array() ) );
	}

	/** Nobody in the business has a code: this estimate, made by Riley Devin and for nobody, and its invoice. */
	private function without_codes(): array {
		foreach ( array( 7, 8 ) as $uid ) {
			unset( $GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_user_initials'] );
		}
		DeskLine::writes_codes();
		ZEST_Salesperson::flush();
		ZEST_Desk::flush();
		$made = array( 'made_by' => array( 'id' => 8, 'name' => 'Riley Devin' ), 'for' => null );
		$e    = DeskLine::doc( 'DESK-E-0304-RGAF', array( 'body' => $made, 'row' => array( 'created_by' => 8 ) ) );
		$i    = DeskLine::invoice( 'DESK-I-0304-RGAG', array( 'body' => $made + array( 'from_doc' => $e ), 'row' => array( 'created_by' => 8, 'from_doc' => $e ) ) );
		return array( $e, $i, DeskLine::pay( $i, 5000, 'check' ) );
	}

	public function test_a_business_without_salesperson_codes(): void {
		$ids = $this->without_codes();
		$this->seal_all();
		$this->assertSame( array( 'uid' => 8, 'name' => 'Riley Devin', 'initials' => '', 'paren' => '', 'how' => 'maker' ), ZEST_Desk_Catchup::salesperson( array( 'made_by' => array( 'id' => 8 ) ), array( 'id' => $ids[0] ) ) );
		$plan = ZEST_Desk_Catchup::plan_for( DeskLine::row( $ids[0] ), ZEST_Docs_Gate::unseal( DeskLineStore::$bodies[ $ids[0] ] ) );
		$this->assertSame( array( array(), 'Riley Devin' ), array( $plan['problems'], $plan['salesperson']['name'] ) );
		$r = DeskLine::run();
		$this->assertSame( array( 3, '' ), array( $r['done'], $r['why'] ) );
		foreach ( $ids as $id ) {
			$this->assertDone( $id );
		}
		$sent = DeskLineBooks::created( 'estimates' )[0]['data']['estimate'];
		$this->assertSame( array( 'Widgets' ), array_column( $sent['lines'], 'name' ), 'no line names a salesperson' );
		$this->assertSame( "Ring the side bell\nEarlier number: DESK-E-0304-RGAF", $sent['notes'] );
		$this->assertSame( array( 8, '' ), array( (int) $GLOBALS['wpdb']->rows[1]['created_by'], $GLOBALS['wpdb']->rows[1]['salesperson'] ), 'in Estimates it is its maker\'s' );
	}

	public function test_a_list_of_people_that_could_not_be_read_is_not_a_business_without_codes(): void {
		list( $e ) = $this->without_codes();
		$this->seal_all();
		ZEST_Desk_Catchup::$parts['desk'] = 'DeskLinePeople';   // the list is asked for and fails
		DeskLinePeople::$list             = false;
		$this->assertSame( 'no_people', DeskLine::run()['why'] );
		$this->assertSame( 'waiting', DeskLine::state( $e ) );
		$this->assertNothingWritten( 'estimates' );
	}
}
