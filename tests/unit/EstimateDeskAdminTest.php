<?php
/**
 * The Document desk for administrators: its panel with no billing system, "How to pay", who a document is credited to, the
 * switch on Zorderz -> Settings, what a saved settings form becomes, and the desk's part of an Identity Pack.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskAdminTest extends TestCase {

	const ADMIN = 1;
	const SALES = 2;
	const OTHER = 3;
	const OUT   = 4;   // an account that cannot use the desk and has no salesperson code

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;

	protected function setUp(): void {
		list( $this->store ) = zdz_test_deskcore_start( array(
			self::ADMIN => array( 'administrator', 'AA', 'Alex' ),
			self::SALES => array( 'zdz_sales', 'BB', 'Jordan' ),
			self::OTHER => array( 'zdz_sales', 'CC', 'Casey' ),
			self::OUT   => array( 'subscriber', '', 'Devin' ),
		) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	private function admin( string $action, array $post = array() ): ZDZ_Test_DeskCore_Reply {
		return zdz_test_deskcore_press( self::ADMIN, $action, $post );
	}

	private function made( int $uid = self::SALES ): string {
		$r = zdz_test_deskcore_press( $uid, 'save', array( 'kind' => 'estimate', 'customer' => array( 'last' => 'Example' ), 'lines' => array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '100' ) ), 'from_old' => '' ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		return (string) $r->data['id'];
	}

	private function no_billing(): void {
		if ( ZEST_Desk::billing_connected() ) {
			$this->markTestSkipped( 'a billing system is connected in this run' );
		}
	}

	/* ---- the panel ---- */

	public function test_with_no_billing_system_the_panel_holds_the_desk_s_own_settings_only(): void {
		$this->no_billing();
		$r = $this->admin( 'admin' );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array( true, array( 'connected' => false, 'name' => 'the billing system' ), array(), false, false, array( 'state' => 'missing', 'until' => '' ), array(), null, array() ), array(
			$r->data['configured'], $r->data['billing'], $r->data['pay'], $r->data['catchup_on'], $r->data['owing_sent'], $r->data['sign_in'], $r->data['check'], $r->data['last'], $r->data['accepts'],
		) );
		$this->assertSame( array( 'approved' => 2, 'waiting' => 1, 'failed' => 1 ), $r->data['accept_counts'] );
		$this->assertSame( array( 'stats' ), $this->store->ops(), 'nothing about a billing system is asked' );
	}

	/** @dataProvider about_sending */
	public function test_an_action_about_sending_needs_a_billing_system( string $action, array $post ): void {
		$this->no_billing();
		$this->assertSame( 'no_billing', $this->admin( $action, $post )->code() );
		$this->assertSame( array(), $this->store->ops() );
		$this->assertArrayNotHasKey( 'zest_desk_catchup', $GLOBALS['zdz_test_options'] );
		$this->assertArrayNotHasKey( 'zest_desk_owing_sent', $GLOBALS['zdz_test_options'] );
	}

	public static function about_sending(): array {
		$doc = array( 'kind' => 'doc', 'id' => 'd_aaaaaaaaaaaaaaaaaaaa' );
		return array(
			array( 'admin_retry', $doc ), array( 'admin_done', $doc + array( 'fb_number' => '1001' ) ), array( 'admin_accept_retry', $doc ), array( 'admin_run', array() ), array( 'admin_preview', array() ),
			array( 'admin_send_one', $doc ), array( 'admin_set', array( 'catchup' => 'on' ) ), array( 'admin_set', array( 'owing_sent' => 'on' ) ),
		);
	}

	public function test_the_panel_still_opens_when_the_store_does_not_answer(): void {
		$this->store->wrong['stats'] = array( 'down' );
		$r = $this->admin( 'admin' );
		$this->assertTrue( $r->ok );
		$this->assertNull( $r->data['stats'] );
		$this->assertSame( array( 'approved' => 0, 'waiting' => 0, 'failed' => 0 ), $r->data['accept_counts'] );
	}

	public function test_how_to_pay_is_kept_whole_or_not_at_all(): void {
		$good = array( array( 'label' => 'Card', 'text' => "call us\nat {phone}" ), array( 'label' => '', 'text' => '' ) );
		$r    = $this->admin( 'admin_set', array( 'pay_lines' => $good ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$kept = array( array( 'label' => 'Card', 'text' => "call us\nat {phone}" ) );
		$this->assertSame( $kept, $r->data['pay'], 'as it was typed: the phone is filled in when a customer reads it' );
		foreach ( array( 'pay_empty' => array( $good[0], array( 'label' => 'Check', 'text' => '' ) ), 'pay_long' => array( array( 'label' => str_repeat( 'x', 41 ), 'text' => 'a' ) ) ) as $code => $rows ) {
			$this->assertSame( $code, $this->admin( 'admin_set', array( 'pay_lines' => $rows ) )->code() );
			$this->assertSame( $kept, $GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] );
		}
		$this->assertSame( 'bad_request', $this->admin( 'admin_set', array( 'pay_lines' => 'not a list' ) )->code() );
		$this->assertSame( array(), $this->admin( 'admin_set', array( 'pay_lines' => array() ) )->data['pay'], 'and it can be emptied' );
	}

	public function test_only_what_a_request_names_is_changed(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Card', 'text' => 'call us' ) );
		$before = $GLOBALS['zdz_test_options'];
		$this->assertTrue( $this->admin( 'admin_set' )->ok );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'] );
	}

	/* ---- who a document is credited to ---- */

	public function test_an_administrator_says_who_a_document_is_for(): void {
		$id = $this->made();
		$this->assertFalse( zdz_test_deskcore_press( self::OTHER, 'get', array( 'id' => $id ) )->ok );
		$r = $this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => self::OTHER ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array( $id, self::OTHER, 'Casey', 'CC' ), array( $r->data['id'], $r->data['uid'], $r->data['for']['name'], $r->data['salesperson']['initials'] ) );
		$seen = zdz_test_deskcore_press( self::OTHER, 'get', array( 'id' => $id ) );
		$this->assertTrue( $seen->ok, 'and that person sees it now' );
		$this->assertSame( 'CC', $seen->data['doc']['salesperson']['initials'] );
		$this->assertFalse( $seen->data['doc']['editable'], 'to look at' );
		$this->assertTrue( zdz_test_deskcore_press( self::SALES, 'get', array( 'id' => $id ) )->ok, 'its maker still does' );
		$back = $this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => '0' ) );
		$this->assertSame( array( 0, 'BB' ), array( $back->data['uid'], $back->data['salesperson']['initials'] ) );
		$this->assertFalse( zdz_test_deskcore_press( self::OTHER, 'get', array( 'id' => $id ) )->ok );
	}

	/** @dataProvider nobody */
	public function test_a_document_is_never_credited_to_nobody( string $uid ): void {
		$id = $this->made();
		$this->assertFalse( $this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => $uid ) )->ok );
		$this->assertArrayNotHasKey( 'zest_desk_for_override', $GLOBALS['zdz_test_options'] );
	}

	public static function nobody(): array {
		return array( array( '' ), array( '-1' ), array( '2x' ), array( '03' ), array( '999' ), array( (string) self::OUT ), array( '99999999999' ) );
	}

	/** @dataProvider states */
	public function test_when_it_can_no_longer_be_chosen( array $row, string $code ): void {
		$id = $this->made();
		$this->store->docs[ $id ] = $row + $this->store->docs[ $id ];
		$r = $this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => self::OTHER ) );
		$this->assertSame( $code, $r->code(), $r->getMessage() );
		$this->assertSame( '' === $code, $r->ok );
	}

	public static function states(): array {
		return array(
			'never tried'                    => array( array( 'fb_state' => 'waiting' ), '' ),
			'approved, not sent on'          => array( array( 'fb_state' => 'waiting', 'approved_at' => '2026-01-05T10:00:00Z' ), '' ),
			'held for want of a salesperson' => array( array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'no_salesperson: nobody is named' ), '' ),
			'its estimate is held'           => array( array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'estimate_in_check' ), '' ),
			'put back in the line after'     => array( array( 'fb_state' => 'waiting', 'fb_checked' => 1, 'fb_note' => 'no_salesperson' ), '' ),
			'held for another reason'        => array( array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'unknown' ), 'may_be_sent' ),
			'a note that only begins so'     => array( array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'no_salesperson_line' ), 'may_be_sent' ),
			'tried once'                     => array( array( 'fb_state' => 'waiting', 'fb_checked' => 1, 'fb_note' => '' ), 'may_be_sent' ),
			'on its way'                     => array( array( 'fb_state' => 'sending' ), 'not_waiting' ),
			'sent'                           => array( array( 'fb_state' => 'done' ), 'not_waiting' ),
			'void'                           => array( array( 'fb_state' => 'void', 'status' => 'void' ), 'not_waiting' ),
		);
	}

	public function test_a_document_that_left_meanwhile_keeps_whom_it_had(): void {
		$id = $this->made();
		$this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => self::OTHER ) );
		$leaves = static function ( $in, $store ) use ( $id ) {
			$store->before['doc.get'] = static function ( $in, $store ) use ( $id ) { $store->docs[ $id ]['fb_state'] = 'sending'; };   // the second look
		};
		$this->store->before['doc.get'] = $leaves;
		$r = $this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => self::SALES ) );
		$this->assertSame( 'not_waiting', $r->code() );
		$this->assertSame( array( $id => self::OTHER ), $GLOBALS['zdz_test_options']['zest_desk_for_override'], 'nothing was changed' );
	}

	public function test_a_second_look_that_fails_changes_nothing_either(): void {
		$id = $this->made();
		$this->store->wrong['doc.get'] = array( '', 'down', 'down' );
		$this->assertSame( 'not_checked', $this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => self::OTHER ) )->code() );
		$this->assertSame( array(), $GLOBALS['zdz_test_options']['zest_desk_for_override'] ?? array() );
	}

	public function test_the_oldest_choices_go_when_the_list_is_full(): void {
		$all = array();
		for ( $i = 0; $i < ZEST_Desk::FOR_OVERRIDE_MAX; $i++ ) {
			$all[ 'd_' . str_pad( strtr( (string) $i, '0123456789', 'abcdefghij' ), 20, 'z', STR_PAD_LEFT ) ] = self::SALES;
		}
		$GLOBALS['zdz_test_options']['zest_desk_for_override'] = $all;
		$id = $this->made();
		$this->admin( 'admin_set_for', array( 'id' => $id, 'uid' => self::OTHER ) );
		$now = $GLOBALS['zdz_test_options']['zest_desk_for_override'];
		$this->assertCount( ZEST_Desk::FOR_OVERRIDE_MAX, $now );
		$this->assertSame( self::OTHER, $now[ $id ] );
		$this->assertArrayNotHasKey( array_key_first( $all ), $now );
	}

	/* ---- the switch ---- */

	private function turn( string $to, int $uid = self::ADMIN ): array {
		zdz_test_deskcore_flush();
		return ZEST_Desk_Settings::switch_to( $uid, $to );
	}

	public function test_it_turns_on_only_after_the_gateway_answered(): void {
		$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'off';
		unset( $GLOBALS['zdz_test_options']['zest_desk_since'] );
		foreach ( array( 'stats' => array( 'down' ), 'doc.list' => array( 'down' ) ) as $op => $wrong ) {
			$this->store->wrong = array( $op => $wrong );
			list( $done, $say ) = $this->turn( 'on' );
			$this->assertFalse( $done, $op );
			$this->assertNotSame( '', $say['message'] );
			$this->assertFalse( ZEST_Desk::on() );
		}
		$this->store->wrong  = array();
		$this->store->health = array( 'ready' => array( 'database' => true, 'bucket' => false, 'gate_secret' => true ) ) + $this->store->health;
		$this->assertStringContainsString( 'bucket', $this->turn( 'on' )[1]['message'] );
		$this->store->health['ready']['bucket'] = true;
		$this->assertSame( array( true, false ), array( $this->turn( 'check' )[0], ZEST_Desk::on() ), 'asking is not turning on' );
		$this->assertSame( array( true, true, 200 ), array( $this->turn( 'on' )[0], ZEST_Desk::on(), $this->turn( 'on' )[2] ) );
		$this->assertTrue( ZEST_Desk::links_live() );
	}

	public function test_never_with_a_key_that_does_not_open_what_is_stored(): void {
		$this->made();
		$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'off';
		ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x02", 32 ) );
		list( $done, $say ) = $this->turn( 'on' );
		$this->assertFalse( $done );
		$this->assertStringContainsString( 'this sealing key cannot open', $say['message'] );
		$this->assertFalse( ZEST_Desk::on() );
	}

	public function test_what_is_missing_is_named(): void {
		ZEST_Docs_Gate::$secret = '';
		ZEST_Docs_Gate::$key    = '';
		$say = $this->turn( 'on' )[1]['message'];
		$this->assertStringContainsString( 'the signing secret, the sealing key', $say );
		$this->assertStringNotContainsString( 'address,', $say );
	}

	public function test_off_always_works_and_customers_keep_their_links(): void {
		$this->store->wrong = array( 'stats' => array( 'down' ) );
		list( $done, $say ) = $this->turn( 'off' );
		$this->assertSame( array( true, false, false, true ), array( $done, $say['on'], ZEST_Desk::on(), ZEST_Desk::links_live() ) );
		$this->assertSame( array(), $this->store->ops() );
		$this->store->wrong = array();
		$since = $GLOBALS['zdz_test_options']['zest_desk_since'];
		$this->turn( 'on' );
		$this->assertSame( $since, $GLOBALS['zdz_test_options']['zest_desk_since'], 'the first time stays the first time' );
	}

	public function test_only_an_administrator_turns_it(): void {
		foreach ( array( 0, self::SALES, self::OUT, 999 ) as $uid ) {
			foreach ( array( 'on', 'off', 'check' ) as $to ) {
				$this->assertSame( array( false, 403 ), array( $this->turn( $to, $uid )[0], $this->turn( $to, $uid )[2] ) );
			}
		}
		$GLOBALS['zdz_test_user_caps'][ self::ADMIN ] = array( 'zdz_is_shared_device' );
		$this->assertSame( 403, $this->turn( 'off' )[2], 'an administrator\'s account that is the shared device' );
		unset( $GLOBALS['zdz_test_user_caps'][ self::ADMIN ] );
		$GLOBALS['zdz_test_user_meta'][ self::ADMIN ][ ZDZ_Privacy_View::META ] = '1';
		ZDZ_Privacy_View::flush();
		$this->assertSame( 403, $this->turn( 'off' )[2], 'or in Privacy View' );
		$this->assertTrue( ZEST_Desk::on() );
		$this->assertSame( array(), $this->store->ops() );
	}

	/* ---- a saved settings form ---- */

	public function test_a_new_way_to_pay_gets_a_key_once(): void {
		$rows = array(
			array( 'key' => 'check', 'label' => 'Cheque', 'said' => 'Cheque', 'billing' => 'Check', 'number' => '1' ), array( 'key' => '', 'label' => 'Bank transfer' ), array( 'key' => '', 'label' => 'Bank transfer!' ),
			array( 'key' => 'cash', 'label' => '' ), array( 'key' => '', 'label' => '' ), array( 'key' => '', 'label' => '3 parts' ), array( 'key' => 'Not a key', 'label' => 'Check' ), array( 'key' => '', 'label' => '!!!' ),
		);
		$got = ZEST_Desk_Settings::clean_ways( $rows );
		$this->assertSame( array( 'check', 'bank_transfer', 'bank_transfer_2', 'way_3_parts', 'check_2', 'way' ), array_column( $got, 'key' ) );
		$this->assertSame( array( 'Cheque', true, 'Check' ), array( $got[0]['label'], $got[0]['number'], $got[0]['billing'] ), 'another label keeps the key payments are stored with' );
		$this->assertSame( $got, ZEST_Desk_Settings::clean_ways( $got ), 'saving the form again changes nothing' );
		$this->assertSame( array(), ZEST_Desk_Settings::clean_ways( null ) );
	}

	public function test_only_a_role_that_can_be_chosen_is_kept(): void {
		$this->assertSame( array( 'zdz_sales', 'zdz_mfg', 'zdz_tech' ), ZEST_Desk_Settings::choosable_roles() );
		$this->assertSame( array( 'zdz_sales' ), ZEST_Desk_Settings::clean_roles( array( 'subscriber', 'zdz_sales', 'administrator', array( 'x' ) ) ) );
		$this->assertSame( array(), ZEST_Desk_Settings::clean_roles( 'zdz_sales' ) );
	}

	public function test_the_usual_terms_are_one_line(): void {
		$this->assertSame( 'Net 30', ZEST_Desk_Settings::clean_terms( "  Net\n30 \x07" ) );
		$this->assertSame( 300, strlen( ZEST_Desk_Settings::clean_terms( str_repeat( 'x', 400 ) ) ) );
		$this->assertSame( '', ZEST_Desk_Settings::clean_terms( array( 'x' ) ) );
	}

	/* ---- the Identity Pack ---- */

	private function pack( array $files ): array {
		$all = ZEST_Desk_Pack::register( array() );
		$this->assertSame( array( 'document-desk', 'document-desk-store' ), array_keys( $all ) );
		$out = array();
		foreach ( $all as $id => $c ) {
			$out[ $id ] = array( 'before' => ( $c['snapshot'] )( $files ), 'messages' => ( $c['apply'] )( $files ), 'restore' => $c['restore'] );
		}
		return $out;
	}

	public function test_a_pack_fills_the_desk_s_words_and_taking_it_off_puts_all_back(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] = array( 'reference_code' => array( 'separator' => '/' ), 'other' => 1 );
		$GLOBALS['zdz_test_options']['zest_default_terms']         = 'Net 10';
		$was  = $GLOBALS['zdz_test_options'];
		$done = $this->pack( array( 'document-conventions' => array(
			'desk'           => array( 'pay_methods' => array( array( 'key' => 'card', 'label' => 'Card' ) ), 'how_to_pay' => array( array( 'label' => 'Card', 'text' => 'call us at {phone}' ) ), 'default_terms' => 'Net 30', 'see_all_roles' => array( 'zdz_sales' ) ),
			'reference_code' => array( 'categories' => array( 'Widget' => 'WI' ) ),
		) ) );
		$this->assertSame( array( 'Document desk: 5 settings applied.' ), $done['document-desk']['messages'] );
		$o = $GLOBALS['zdz_test_options'];
		$this->assertSame( array( 'card' ), array_keys( ZEST_Desk::pay_methods() ) );
		$this->assertSame( 'call us at 555-0100', ZEST_Desk::how_to_pay()[0]['text'] );
		$this->assertSame( array( 'Net 30', array( 'zdz_sales' ) ), array( $o['zest_default_terms'], $o['zest_desk_see_all_roles'] ) );
		$this->assertSame( array( 'reference_code' => array( 'categories' => array( 'widget' => 'WI' ), 'separator' => '/' ), 'other' => 1 ), $o[ ZDZ_Doc_Conventions::OPTION ], 'what else is there stays' );
		$this->assertTrue( zdz_test_deskcore_press( self::SALES, 'boot' )->data['me']['sees_all'] );
		foreach ( $done as $d ) {
			( $d['restore'] )( $d['before'] );
		}
		ksort( $was );
		ksort( $GLOBALS['zdz_test_options'] );
		$this->assertSame( $was, $GLOBALS['zdz_test_options'] );
	}

	/** @dataProvider refused */
	public function test_what_a_pack_may_not_say( string $file, array $data, string $path ): void {
		$was  = $GLOBALS['zdz_test_options'];
		$done = $this->pack( array( $file => $data ) );
		$said = implode( ' ', array_merge( $done['document-desk']['messages'], $done['document-desk-store']['messages'] ) );
		$this->assertStringContainsString( $path . ' refused.', $said );
		$this->assertSame( $was, $GLOBALS['zdz_test_options'] );
	}

	public static function refused(): array {
		$words = static function ( string $k, $v ): array { return array( 'document-conventions', array( 'desk' => array( $k => $v ) ), 'desk.' . $k ); };
		$store = static function ( string $k, $v ): array { return array( 'connections', array( 'documents_gateway' => array( $k => $v ) ), 'documents_gateway.' . $k ); };
		return array(
			$words( 'pay_methods', array( array( 'key' => 'card', 'label' => 'Card' ), array( 'key' => 'Card', 'label' => 'Card' ) ) ), $words( 'pay_methods', 'card' ), $words( 'how_to_pay', array( array( 'label' => 'Card' ) ) ),
			$words( 'default_terms', str_repeat( 'x', 301 ) ), $words( 'default_terms', array( 'Net 30' ) ), $words( 'see_all_roles', array( 'zdz_sales', 'subscriber' ) ), $words( 'see_all_roles', array( array( 'zdz_sales' ) ) ),
			array( 'document-conventions', array( 'reference_code' => array( 'categories' => array( 'x' => 'WI' ) ) ), 'reference_code.categories' ),
			array( 'document-conventions', array( 'reference_code' => array( 'categories' => array( 'widget' => 'W-I' ) ) ), 'reference_code.categories' ),
			$store( 'url', 'http://docs.example.com' ), $store( 'secret', 'a-secret-typed-into-a-file' ), $store( 'sealing_key', 'secret://docs_gate_secret' ),
		);
	}

	public function test_a_pack_names_the_gateway_and_never_carries_its_keys(): void {
		$done = $this->pack( array( 'connections' => array( 'documents_gateway' => array( 'url' => 'https://docs2.example.com/', 'secret' => 'secret://docs_gate_secret', 'sealing_key' => 'secret://docs_key' ) ) ) );
		$this->assertSame( array( 'Document desk: 1 setting applied.' ), $done['document-desk-store']['messages'] );
		$this->assertSame( 'https://docs2.example.com', $GLOBALS['zdz_test_options']['zest_docs_gate_url'] );
		$plan = ZEST_Desk_Pack::plan_store( array( 'documents_gateway.secret' => 'secret://docs_gate_secret', 'documents_gateway.sealing_key' => 'secret://docs_key' ) );
		$this->assertCount( 2, $plan['notes'] );
		$this->assertStringContainsString( 'is empty; enter it on', $plan['notes'][0] );
		$this->assertSame( array( array(), array() ), array( $plan['refused'], $plan['writes'] ) );
	}

	public function test_a_pack_never_turns_the_desk_on(): void {
		$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'off';
		$this->pack( array( 'document-conventions' => array( 'desk' => array( 'mode' => 'on', 'enabled' => true, 'default_terms' => 'Net 30' ) ), 'connections' => array( 'documents_gateway' => array( 'url' => 'https://docs2.example.com', 'enabled' => true ) ) ) );
		$this->assertSame( 'off', $GLOBALS['zdz_test_options']['zest_desk_mode'] );
	}
}
