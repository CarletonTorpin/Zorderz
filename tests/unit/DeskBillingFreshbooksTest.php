<?php
/**
 * The Document desk's billing adapter: what a request carries, what it refuses to send, and what each answer is taken for.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskBillingFreshbooksTest extends DeskCatchupCase {

	private function billing(): ZEST_Desk_Billing_FreshBooks { return new ZEST_Desk_Billing_FreshBooks( new DeskLineBooks() ); }

	private static function doc( array $o = array() ): array {
		return $o + array( 'client_id' => '5000', 'lines' => array( array( 'name' => 'Widgets', 'description' => 'blue', 'quantity' => '2', 'unit_price' => '125.00' ) ), 'notes' => 'Hello', 'terms' => '', 'po' => 'DESK-E-0304-ADPA', 'date' => '2026-03-04', 'estimate_id' => '', 'due_days' => null );
	}

	/* ─────────────────────────── what goes ─────────────────────────── */

	public function test_a_document_speaks_the_businesss_currency_and_language(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'currency' => 'CAD', 'locale' => 'fr-CA', 'country' => 'CA' ) );
		ZDZ_Business_Profile::flush();
		$b = $this->billing();
		$b->create_document( 'estimate', self::doc() );
		$b->create_client( array( 'fname' => 'Alex' ) );
		$b->create_payment( '7001', '10.00', '2026-03-04', 'Cash', 'a note' );
		$e = DeskLineBooks::created( 'estimates' )[0]['data']['estimate'];
		$this->assertSame( array( 'CAD', 'fr', 'CAD' ), array( $e['currency_code'], $e['language'], $e['lines'][0]['unit_cost']['code'] ) );
		$this->assertSame( 'CA', DeskLineBooks::created( 'users/clients' )[0]['data']['client']['p_country'] );
		$this->assertSame( 'CAD', DeskLineBooks::created( 'payments' )[0]['data']['payment']['amount']['code'] );
	}

	public function test_the_businesss_own_terms_when_the_document_has_none_and_else_nothing(): void {
		foreach ( array( array( '', '', '' ), array( '', 'Within ten days', 'Within ten days' ), array( 'On delivery', 'Within ten days', 'On delivery' ) ) as $c ) {
			$GLOBALS['zdz_test_options']['zest_default_terms'] = $c[1];
			DeskLineBooks::$asked                              = array();
			$this->billing()->create_document( 'estimate', self::doc( array( 'terms' => $c[0] ) ) );
			$this->assertSame( $c[2], DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['terms'] );
		}
	}

	public function test_a_line_without_a_name_gets_one(): void {
		$this->billing()->create_document( 'estimate', self::doc( array( 'lines' => array( array( 'name' => ' ', 'unit_price' => '1.00' ) ) ) ) );
		$this->assertSame( array( 'Item', '', '1' ), array_values( array_intersect_key( DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['lines'][0], array_flip( array( 'name', 'description', 'qty' ) ) ) ) );
	}

	/** @dataProvider not_sent */
	public function test_what_it_will_not_send( array $o ): void {
		$b = $this->billing();
		$this->assertNull( $b->create_document( 'estimate', self::doc( $o ) ) );
		$this->assertSame( array( 'refused', 'not sent: invalid', '' ), array( $b->last_outcome(), $b->last_refusal_note(), $b->last_refusal_sig() ) );
		$this->assertSame( array(), DeskLineBooks::$asked );
	}

	public static function not_sent(): array {
		return array( 'no customer' => array( array( 'client_id' => '' ) ), 'an odd customer' => array( array( 'client_id' => '12; 13' ) ), 'customer 0' => array( array( 'client_id' => '0' ) ), 'no number to find it by' => array( array( 'po' => ' ' ) ), 'no date' => array( array( 'date' => '4 March' ) ) );
	}

	public function test_a_filter_may_change_the_words(): void {
		$GLOBALS['zdz_test_filters']['zest_billing_outgoing'] = static function ( $f, $kind, $id ) {
			$f['notes'] = 'cut';
			return $f;
		};
		$this->assertNotNull( $this->billing()->create_document( 'estimate', self::doc() ) );
		$this->assertSame( 'cut', DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['notes'] );
	}

	/** @dataProvider harmful_filters */
	public function test_a_filter_that_changes_what_it_is_found_by_stops_it( callable $f ): void {
		$GLOBALS['zdz_test_filters']['zest_billing_outgoing'] = $f;
		$b = $this->billing();
		$this->assertNull( $b->create_document( 'estimate', self::doc() ) );
		$this->assertSame( array( 'refused', array() ), array( $b->last_outcome(), DeskLineBooks::$asked ) );
	}

	public static function harmful_filters(): array {
		return array(
			'its number'     => array( static function ( $f ) {
				return array( 'po_number' => '[cut]' ) + $f;
			} ),
			'its number gone' => array( static function ( $f ) {
				unset( $f['po_number'] );
				return $f;
			} ),
			'its customer'   => array( static function ( $f ) {
				return array( 'customerid' => 1 ) + $f;
			} ),
			'a line dropped' => array( static function ( $f ) {
				return array( 'lines' => array() ) + $f;
			} ),
			'not a list'     => array( static function () {
				return null;
			} ),
		);
	}

	public function test_an_invoice_can_name_its_estimate_and_its_days(): void {
		$b = $this->billing();
		$b->create_document( 'invoice', self::doc( array( 'estimate_id' => '6123', 'due_days' => 14, 'po' => 'DESK-I-0304-ADPB' ) ) );
		$b->create_document( 'invoice', self::doc( array( 'estimate_id' => 'x', 'due_days' => -3, 'po' => 'DESK-I-0304-ADPC' ) ) );
		$b->create_document( 'estimate', self::doc( array( 'estimate_id' => '6123', 'due_days' => 14 ) ) );
		$i = array_map( static function ( $q ) {
			return array_intersect_key( (array) reset( $q['data'] ), array_flip( array( 'estimateid', 'due_offset_days' ) ) );
		}, DeskLineBooks::sent() );
		$this->assertSame( array( array( 'estimateid' => 6123, 'due_offset_days' => 14 ), array( 'due_offset_days' => 0 ), array() ), $i );
	}

	public function test_a_customer_carries_only_the_fields_there_are(): void {
		$b = $this->billing();
		$this->assertSame( '5000', $b->create_client( array( 'fname' => 'Alex', 'email' => 'not an address', 'password' => 'x', 'vis_state' => 1, 'note' => array( 'x' ) ) ) );
		$this->assertSame( array( 'fname', 'p_country' ), array_keys( DeskLineBooks::created( 'users/clients' )[0]['data']['client'] ), 'a malformed address would refuse the whole customer' );
	}

	/** @dataProvider odd_payments */
	public function test_a_payment_that_is_none( string $invoice, string $amount, string $date, string $note ): void {
		$b = $this->billing();
		$this->assertNull( $b->create_payment( $invoice, $amount, $date, 'Cash', $note ) );
		$this->assertSame( array( 'refused', array() ), array( $b->last_outcome(), DeskLineBooks::$asked ) );
	}

	public static function odd_payments(): array {
		return array( array( '', '1.00', '2026-03-04', 'n' ), array( '7', '-1.00', '2026-03-04', 'n' ), array( '7', '1.005', '2026-03-04', 'n' ), array( '7', '1.00', '', 'n' ), array( '7', '1.00', '2026-03-04', '' ) );
	}

	/* ─────────────────────────── what an answer is taken for ─────────────────────────── */

	/** @dataProvider errors */
	public function test_its_own_error_is_told_from_anybody_elses( string $body, bool $own ): void {
		$this->assertSame( $own, ZEST_Desk_Billing_FreshBooks::own_error( $body ) );
	}

	public static function errors(): array {
		return array(
			array( '{"response":{"errors":[{"errno":1012,"field":"userid","message":"x"}]}}', true ),
			array( '{"response":{"errors":[{"errno":"1012"}]}}', true ),
			array( '{"response":{"errors":[{"message":"no number"}]}}', false ),
			array( '{"response":{"errors":[]}}', false ),
			array( '{"error":"Not Found"}', false ),
			array( '{"errors":[{"errno":1012}]}', false ),
			array( '{"response":{"errors":[{"errno":[1]}]}}', false ),
			array( '<html>404</html>', false ),
			array( '', false ),
			array( 'null', false ),
		);
	}

	public function test_a_refusals_words_are_never_repeated(): void {
		$b = $this->billing();
		$this->create_fails( 'estimates', 'before', DeskLineBooks::answered( 422, array( 'response' => array( 'errors' => array( array( 'errno' => 1004, 'field' => 'Alex <b>', 'code' => 'NOT_UNIQUE', 'message' => 'alex.morgan@example.com is taken' ) ) ) ) ) );
		$b->create_document( 'estimate', self::doc() );
		$this->assertSame( array( 'HTTP 422, errno 1004, code NOT_UNIQUE', 'HTTP 422 errno 1004' ), array( $b->last_refusal_note(), $b->last_refusal_sig() ) );
		$this->assertStringNotContainsString( 'alex', $this->logged() );
	}

	public function test_a_404_is_gone_only_when_it_says_so_itself(): void {
		$b = $this->billing();
		$b->client_state( '4040' );
		$this->assertTrue( $b->last_not_found() );
		DeskLineBooks::$fault = static function () {
			return array( 'before', DeskLineBooks::answered( 404, array( 'error' => 'Not Found' ) ) );
		};
		$b->client_state( '4040' );
		$this->assertFalse( $b->last_not_found() );
	}

	public function test_an_answer_about_another_document_says_nothing_of_this_one(): void {
		DeskLineBooks::$invoices[7001] = array( 'id' => 7001, 'vis_state' => 0, 'status' => 1 );
		$b                             = $this->billing();
		$this->fault( static function ( $m ) {
			return 'PUT' === $m;
		}, 'after', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array( 'invoice' => array( 'id' => 9999, 'create_date' => '2026-03-04' ) ) ) ) ) );
		$this->assertFalse( $b->mark_sent( '7001' )['ok'] );
		$this->assertSame( 'unknown', $b->last_outcome() );
	}

	public function test_a_reference_that_did_not_stick_is_not_set(): void {
		DeskLineBooks::$estimates[7001] = array( 'id' => 7001, 'vis_state' => 0, 'status' => 1, 'po_number' => 'old' );
		$b                              = $this->billing();
		DeskLineBooks::$writes          = array( 'po_number' => 'old' );
		$this->assertFalse( $b->set_po( 'estimate', '7001', 'REF-1002', '2026-03-04' )['ok'] );
		DeskLineBooks::$writes = array();
		$this->assertTrue( $b->set_po( 'estimate', '7001', 'REF-1002', '' )['ok'] );
		$this->assertSame( array( 'po_number' ), array_keys( DeskLineBooks::sent()[1]['data']['estimate'] ), 'no date, no date sent' );
	}

	/** @dataProvider drafts */
	public function test_is_it_still_a_draft( array $inv, ?bool $draft ): void {
		$this->assertSame( $draft, ZEST_Desk_Billing_FreshBooks::draft_of( $inv ) );
	}

	public static function drafts(): array {
		return array(
			array( array( 'status' => 1 ), true ), array( array( 'status' => '1' ), true ), array( array( 'v3_status' => 'draft', 'status' => 2 ), true ),
			array( array( 'status' => 2 ), false ), array( array( 'status' => 3 ), false ), array( array( 'v3_status' => 'Sent' ), false ), array( array( 'v3_status' => 'overdue' ), false ), array( array( 'v3_status' => 'viewed', 'status' => 1 ), false ),
			array( array( 'v3_status' => 'paid' ), null ), array( array( 'v3_status' => 'partial', 'status' => 1 ), null ), array( array( 'v3_status' => 'auto-paid' ), null ), array( array( 'status' => 4 ), null ), array( array(), null ),
		);
	}

	public function test_an_invoice_that_does_not_say_what_it_owes(): void {
		DeskLineBooks::$fault = static function () {
			return array( 'before', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array( 'invoice' => array( 'id' => 7001 ) ) ) ) ) );
		};
		$this->assertSame( 'failed', $this->billing()->invoice_balance( '7001' )['state'] );
	}

	public function test_every_request_has_its_own_wait_and_gives_it_back(): void {
		$b = $this->billing();
		$b->with_timeout( 7, static function ( $x ) {
			$x->ping( 3 );
			$x->find_client( 'alex.morgan@example.com' );
		} );
		$b->find_client( 'alex.morgan@example.com' );
		$this->assertSame( array( 3, 7, 30 ), array_column( DeskLineBooks::$asked, 'wait' ) );
	}

	/* ─────────────────────────── its sign-in ─────────────────────────── */

	/** @dataProvider sign_in_states */
	public function test_what_the_token_store_says( array $has, string $sent, string $state ): void {
		$now = 1000000;
		$has += array( 'expires_at' => (string) ( $now + 6000 ), 'last_refresh' => (string) ( $now - 3600 ), 'reauth_needed' => '', 'cooldown_until' => '', 'access_token' => 'example-token' );
		$this->assertSame( $state, ZEST_Desk_Billing_FreshBooks::sign_in_state( $has, $sent, $now ) );
	}

	public static function sign_in_states(): array {
		$now = 1000000;
		return array(
			'good for a while'                               => array( array(), 'example-token', 'ok' ),
			'good for a while, this site sends another'      => array( array(), 'another', 'ok' ),
			'running out, renewed long ago'                  => array( array( 'expires_at' => (string) ( $now + 300 ), 'last_refresh' => (string) ( $now - 39601 ) ), 'example-token', 'due' ),
			'running out, renewed a moment ago'              => array( array( 'expires_at' => (string) $now ), 'example-token', 'ok' ),
			'the same, but this site still sends the old one' => array( array( 'expires_at' => (string) $now ), 'another', 'due' ),
			'the same, and neither can be read'              => array( array( 'expires_at' => (string) $now, 'access_token' => '' ), '', 'due' ),
			'it asks to be connected again'                  => array( array( 'reauth_needed' => 'yes' ), 'example-token', 'reconnect' ),
			'it rests after too many failures'               => array( array( 'cooldown_until' => (string) ( $now + 1 ) ), 'example-token', 'reconnect' ),
			'that rest is over'                              => array( array( 'cooldown_until' => (string) $now ), 'example-token', 'ok' ),
			'no end on record: it never renews by itself'    => array( array( 'expires_at' => '' ), 'example-token', 'reconnect' ),
		);
	}

	public function test_a_site_that_has_kept_no_sign_in(): void {
		// The token service may or may not be loaded beside this test: with it, an empty store has to be connected again.
		$s = $this->billing()->sign_in();
		$this->assertSame( array( class_exists( 'ZDZ_Token_Service', false ) ? 'reconnect' : 'missing', 0, 0, 'FreshBooks' ), array( $s['state'], $s['expires_at'], $s['last'], $s['service'] ) );
	}
}
