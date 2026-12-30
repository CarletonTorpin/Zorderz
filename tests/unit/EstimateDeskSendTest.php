<?php
/**
 * Sending from the Document desk: one press is one email, to the document's own customer, and whatever is refused is
 * refused before anything is spent. Payments, voids and the PDF.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskSendTest extends TestCase {

	const ADMIN = 1;
	const SALES = 2;
	const OTHER = 3;
	const PAY   = 'p_aaaaaaaaaaaaaaaaaaaa';

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;
	/** @var ZDZ_Test_DeskCore_DB */
	private $db;
	/** @var ZDZ_Test_DeskCore_Mails */
	private $mails;

	protected function setUp(): void {
		list( $this->store, $this->db, $this->mails ) = zdz_test_deskcore_start( array(
			self::ADMIN => array( 'administrator', 'AA', 'Alex' ),
			self::SALES => array( 'zdz_sales', 'BB', 'Jordan' ),
			self::OTHER => array( 'zdz_operator', 'CC', 'Casey' ),
		) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	private function made( array $over = array(), int $uid = self::SALES ): string {
		$r = zdz_test_deskcore_press( $uid, 'save', $over + array(
			'kind' => 'estimate', 'customer' => array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com' ), 'lines' => array( array( 'name' => 'Widget <b>', 'qty' => '2', 'rate' => '100' ) ), 'from_old' => '',
		) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		return (string) $r->data['id'];
	}

	private function invoice( array $over = array() ): string {
		return $this->made( $over + array( 'kind' => 'invoice' ) );
	}

	private function email( string $id, array $over = array(), int $uid = self::SALES ): ZDZ_Test_DeskCore_Reply {
		return zdz_test_deskcore_press( $uid, 'email', $over + array( 'id' => $id, 'to' => 'morgan@example.com' ) );
	}

	private function pay( string $id, array $over = array(), int $uid = self::SALES ): ZDZ_Test_DeskCore_Reply {
		return zdz_test_deskcore_press( $uid, 'pay', $over + array( 'id' => $id, 'amount' => '50', 'method' => 'check', 'paid_on' => wp_date( 'Y-m-d' ), 'check_no' => '1234', 'note' => 'in person', 'pay_id_new' => self::PAY ) );
	}

	/** As if the last email had gone some minutes ago. */
	private function later( string $id ): void {
		$this->store->docs[ $id ]['emailed_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 300 );
	}

	/** The counters this person has used in this hour. */
	private function used( int $uid = self::SALES ): int {
		return (int) $this->db->get_var( "SELECT option_value FROM wp_options WHERE option_name = '_zest_mails_h_{$uid}_" . gmdate( 'YmdH' ) . "'" );
	}

	private function locks(): int {
		return (int) $this->db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '_zest_once_%'" );
	}

	/* ---- the email ---- */

	public function test_an_e_mail_from_the_site(): void {
		$id = $this->made();
		$r  = $this->email( $id, array( 'message' => "Hello <i>\nSee below." ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array( 'site', 1, class_exists( 'ZEST_Desk_View' ) ), array( $r->data['via'], $r->data['emailed_count'], $r->data['link'] ) );
		$m      = $this->mails->sent[0];
		$number = $this->store->docs[ $id ]['number'];
		$this->assertSame( array( 'morgan@example.com', 'Estimate ' . $number . ' from Example Co' ), array( $m['to'], $m['subject'] ) );
		$this->assertSame( array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: Jordan <jordan@example.org>' ), $m['headers'], 'a reply reaches the person who sent it' );
		foreach ( array( 'Hello &lt;i&gt;', 'Example Co', '555-0100', 'Prepared For', 'Morgan Example', 'Estimate number', $number, 'Widget &lt;b&gt;', '$100.00', '$200.00', 'Estimate Total (USD)', 'Due upon completion', 'Sent by Jordan. Reply to this email to reach them.' ) as $has ) {
			$this->assertStringContainsString( $has, $m['html'], $has );
		}
		foreach ( array( '<img', '<script', 'Temporary', 'temporary', 'http://' ) as $not ) {
			$this->assertStringNotContainsString( $not, $m['html'], $not );
		}
		$this->assertLessThanOrEqual( 1, substr_count( $m['html'], '<a ' ), 'one link at most' );
		$this->assertSame( array( 1, 0 ), array( $this->used(), $this->locks() ) );
	}

	public function test_an_invoice_says_what_is_owed_and_how_to_pay(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Card', 'text' => 'call us at {phone}' ) );
		$id = $this->invoice( array( 'due' => gmdate( 'Y-m-d', time() + 9 * DAY_IN_SECONDS ) ) );
		$this->assertTrue( $this->pay( $id )->ok );
		$this->email( $id );
		$html = $this->mails->sent[0]['html'];
		foreach ( array( 'Billed To', 'Amount Paid', '$50.00', 'Amount Due (USD)', '$150.00', 'Due ' . gmdate( 'F j, Y', time() + 9 * DAY_IN_SECONDS ), 'To pay, reply to this email or call us at <span style="white-space:nowrap;">555-0100</span>.' ) as $has ) {
			$this->assertStringContainsString( $has, $html, $has );
		}
		$this->assertStringNotContainsString( '1234', $html, 'a check number is the team s' );
		$this->assertStringNotContainsString( 'in person', $html );
	}

	/** @dataProvider not_to_send */
	public function test_what_is_not_sent_spends_nothing( array $row, array $post, string $says ): void {
		$id = $this->made();
		if ( 'now' === ( $row['emailed_at'] ?? '' ) ) {   // worked out here: the cases are made when the whole suite begins
			$row['emailed_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 20 );
		}
		$this->store->docs[ $id ] = $row + $this->store->docs[ $id ];
		$r = $this->email( $id, $post );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( $says, $r->getMessage() );
		$this->assertSame( array( array(), 0, 0 ), array( $this->mails->sent, $this->used(), $this->locks() ) );
		$this->assertNotContains( 'doc.emailed', $this->store->ops() );
	}

	public static function not_to_send(): array {
		return array(
			'void'            => array( array( 'status' => 'void' ), array(), 'voided' ),
			'another address' => array( array(), array( 'to' => 'someone@example.com' ), 'customer on the document only' ),
			'no address'      => array( array(), array( 'to' => '' ), 'customer on the document only' ),
			'just emailed'   => array( array( 'emailed_at' => 'now' ), array(), 'less than a minute ago' ),
		);
	}

	public function test_a_customer_without_an_address(): void {
		$id = $this->made( array( 'customer' => array( 'last' => 'Example' ) ) );
		$r  = $this->email( $id, array( 'to' => 'morgan@example.com' ) );
		$this->assertSame( 'no_email', $r->code() );
	}

	public function test_two_people_at_once_send_it_once(): void {
		$id = $this->made();
		$this->db->insert( 'wp_options', array( 'option_name' => '_zest_once_' . md5( 'zest_desk_mail_' . $id ), 'option_value' => time() . ':abc', 'autoload' => 'no' ) );
		$this->assertSame( 'busy', $this->email( $id )->code() );
		$this->assertSame( 1, $this->locks(), 'their lock stays theirs' );
		$this->db->query( "UPDATE wp_options SET option_value = '" . ( time() - 400 ) . ":abc'" );
		$this->assertTrue( $this->email( $id )->ok, 'one left behind long ago is taken over' );
	}

	/** A press that took so long that another one took its lock over does not give that one's lock back. */
	public function test_a_lock_taken_over_is_left_to_who_has_it_now(): void {
		$id = $this->made();
		$db = $this->db;
		$this->store->before['doc.emailed'] = static function () use ( $db ): void {
			$db->query( "UPDATE wp_options SET option_value = '" . time() . ":theirs' WHERE option_name LIKE '_zest_once_%'" );
		};
		$this->assertTrue( $this->email( $id )->ok );
		$this->assertSame( 1, $this->locks() );
		$this->assertStringEndsWith( ':theirs', (string) $db->get_var( "SELECT option_value FROM wp_options WHERE option_name LIKE '_zest_once_%'" ) );
	}

	public function test_a_log_line_holds_a_number_and_a_code_only(): void {
		$inner = static function ( string $method, string $given ): string {
			$m = new ReflectionMethod( 'ZEST_Desk', $method );
			$m->setAccessible( true );
			return $m->invoke( null, $given );
		};
		$this->assertSame( 'DESK-E-0105-R4HWMorganmorganexamplecom', $inner( 'safe_number', "DESK-E-0105-R4HW\nMorgan <morgan@example.com>" ) );
		$this->assertSame( 40, strlen( $inner( 'safe_number', str_repeat( '9', 100 ) ) ) );
		$this->assertSame( 'not_found', $inner( 'safe_code', "Not_Found\n1" ) );
	}

	public function test_it_is_read_again_under_the_lock(): void {
		$id = $this->made();
		$n  = 0;
		$this->store->before['doc.get'] = function ( $in, $store ) use ( $id ) {
			$store->before['doc.get'] = function ( $in, $store ) use ( $id ) {   // the second read: another press has just sent it
				$store->docs[ $id ]['emailed_at'] = $store->now();
			};
		};
		$r = $this->email( $id );
		$this->assertStringContainsString( 'less than a minute ago', $r->getMessage() );
		$this->assertSame( array( array(), 0, 0 ), array( $this->mails->sent, $this->used(), $this->locks() ) );
	}

	public function test_an_hour_has_a_limit_and_an_administrator_none(): void {
		$id = $this->made();
		$this->db->insert( 'wp_options', array( 'option_name' => '_zest_mails_h_' . self::SALES . '_' . gmdate( 'YmdH' ), 'option_value' => (string) ZEST_Desk::MAILS_HOUR, 'autoload' => 'no' ) );
		$r = $this->email( $id );
		$this->assertSame( 'limited', $r->code() );
		$this->assertStringContainsString( '15 in an hour, 60 in a day', $r->getMessage() );
		$this->assertSame( array( array(), 15, 0 ), array( $this->mails->sent, $this->used(), $this->locks() ), 'the one refused gives its place back' );
		$this->assertTrue( $this->email( $id, array(), self::ADMIN )->ok );
		$this->assertSame( 0, $this->used( self::ADMIN ) );
	}

	public function test_old_counters_are_swept_with_the_new(): void {
		$this->db->insert( 'wp_options', array( 'option_name' => '_zest_mails_h_' . self::SALES . '_2026010500', 'option_value' => '9', 'autoload' => 'no' ) );
		$this->email( $this->made() );
		$this->assertNull( $this->db->get_var( "SELECT option_value FROM wp_options WHERE option_name = '_zest_mails_h_" . self::SALES . "_2026010500'" ) );
	}

	public function test_a_mailer_that_fails_gives_everything_back(): void {
		$id = $this->made();
		$this->mails->down = true;
		$this->assertSame( 'not_sent', $this->email( $id )->code() );
		$this->assertSame( array( 0, 0 ), array( $this->used(), $this->locks() ) );
		$this->mails->down = false;
		$this->assertTrue( $this->email( $id )->ok, 'and it can be tried again at once' );
	}

	public function test_a_store_that_does_not_record_it_keeps_the_lock(): void {
		$id = $this->made();
		$this->store->wrong['doc.emailed'] = array( 'down', 'down' );
		$r = $this->email( $id );
		$this->assertTrue( $r->ok, 'the customer has it' );
		$this->assertSame( 1, $this->locks() );
		$this->assertSame( 'busy', $this->email( $id )->code() );
	}

	public function test_an_answer_lost_after_it_was_recorded_is_not_recorded_twice(): void {
		$id = $this->made();
		$this->store->wrong['doc.emailed'] = array( 'lost' );
		$this->email( $id );
		$this->assertSame( 1, $this->store->docs[ $id ]['emailed_count'] );
		$this->assertSame( 0, $this->locks() );
	}

	/* ---- from the person's own mailbox ---- */

	/** @param mixed $answer */
	private function mailbox( $answer ): void {
		$GLOBALS['zdz_test_filters']['zib_app_send'] = static function ( $v, $uid, $mail ) use ( $answer ) {
			$GLOBALS['zdz_test_options']['_mail'] = array( $uid, $mail );
			return $answer;
		};
	}

	public function test_the_person_s_own_mailbox_first(): void {
		$this->mailbox( array( 'ok' => true ) );
		$id = $this->made();
		$r  = $this->email( $id, array( 'message' => 'Hello' ) );
		$this->assertSame( 'mailbox', $r->data['via'] );
		$this->assertSame( array(), $this->mails->sent );
		list( $uid, $mail ) = $GLOBALS['zdz_test_options']['_mail'];
		$this->assertSame( array( self::SALES, 'desk', 'morgan@example.com' ), array( $uid, $mail['app'], $mail['to'] ) );
		$this->assertStringStartsWith( "Hello\n\nEstimate DESK-E-", $mail['body'] );
		$this->assertStringContainsString( "Estimate total: \$200.00", $mail['body'] );
		$this->assertStringEndsWith( 'Sent by Jordan.', $mail['body'] );
	}

	/** @dataProvider site_sends */
	public function test_when_nothing_left_the_mailbox_the_site_sends_it( $answer ): void {
		$this->mailbox( $answer );
		$this->assertSame( 'site', $this->email( $this->made() )->data['via'] );
		$this->assertCount( 1, $this->mails->sent );
	}

	public static function site_sends(): array {
		return array( array( null ), array( array( 'ok' => false, 'reason' => 'not-connected' ) ), array( array( 'ok' => false, 'reason' => 'off' ) ), array( array( 'ok' => false, 'reason' => 'something new' ) ), array( array( 'ok' => false ) ) );
	}

	/** @dataProvider may_have_gone */
	public function test_one_that_may_have_gone_is_never_sent_again_by_itself( $answer ): void {
		$this->mailbox( $answer );
		$id = $this->made();
		$r  = $this->email( $id );
		$this->assertSame( array( 'unsure', true, 'mailbox' ), array( $r->code(), $r->data['maybe'], $r->data['via'] ) );
		$this->assertSame( array( array(), 1, 1, 1 ), array( $this->mails->sent, $this->used(), $this->locks(), $this->store->docs[ $id ]['emailed_count'] ) );
	}

	public static function may_have_gone(): array {
		return array( array( array( 'ok' => false, 'reason' => 'unsure' ) ), array( true ), array( 'sent' ) );
	}

	public function test_an_address_the_mailbox_refuses_is_said_and_costs_nothing(): void {
		$this->mailbox( array( 'ok' => false, 'reason' => 'no-recipients' ) );
		$id = $this->made();
		$this->assertStringContainsString( 'not accepted', $this->email( $id )->getMessage() );
		$this->assertSame( array( array(), 0, 0 ), array( $this->mails->sent, $this->used(), $this->locks() ) );
	}

	/** Gate codes are cut; when that cannot be done, nothing goes to a customer. */
	public function test_a_gate_code_never_reaches_the_customer(): void {
		$id = $this->made( array( 'notes' => 'Gate code: 4321#, thanks' ) );
		$this->assertStringContainsString( '4321', zdz_test_deskcore_press( self::SALES, 'get', array( 'id' => $id ) )->data['doc']['notes'], 'the team has it' );
		$this->assertStringNotContainsString( '4321', json_encode( zdz_test_deskcore_press( self::SALES, 'get', array( 'id' => $id ) )->data['print'] ) );
		$this->assertTrue( $this->email( $id, array( 'message' => 'The gate code is 4321#' ) )->ok );
		$this->assertStringNotContainsString( '4321', $this->mails->sent[0]['html'] );
	}

	public function test_when_codes_cannot_be_looked_for_nothing_goes_out(): void {
		$id    = $this->made();
		$fails = static function (): void {   // the finder fails somewhere in this request
			$p = new ReflectionProperty( 'ZEST_Desk', 'unchecked' );
			$p->setAccessible( true );
			$p->setValue( null, true );
		};
		$this->store->before['doc.get'] = $fails;
		$this->assertSame( 'codes_unread', $this->email( $id )->code() );
		$this->assertSame( array( array(), 0, 0 ), array( $this->mails->sent, $this->used(), $this->locks() ) );
		$this->store->before['doc.get'] = $fails;
		$this->assertSame( 'codes_unread', zdz_test_deskcore_press( self::SALES, 'pdf', array( 'id' => $id ) )->code(), 'nor a PDF' );
		$this->assertTrue( $this->email( $id )->ok, 'the next press is looked at anew' );
	}

	/* ---- the customer's link ---- */

	/** @dataProvider links */
	public function test_a_link_is_this_site_s_own_page_and_nothing_else( string $url, string $kind, bool $ok ): void {
		$this->assertSame( $ok, ZEST_Desk::link_shape_ok( str_replace( '{43}', str_repeat( 'aB3_-', 8 ) . 'xyz', $url ), $kind ) );
	}

	public static function links(): array {
		return array(
			array( 'https://app.example.com/estimate/{43}/', '', true ), array( 'https://APP.example.com/invoice/{43}', 'invoice', true ), array( 'https://app.example.com/invoice/{43}/', 'estimate', false ),
			array( 'http://app.example.com/estimate/{43}/', '', false ), array( 'https://app.example.com:8443/estimate/{43}/', '', false ), array( 'https://evil.example.com/estimate/{43}/', '', false ),
			array( 'https://app.example.com/sub/estimate/{43}/', '', false ), array( 'https://app.example.com/estimate/{43}/?a=1', '', false ), array( 'https://app.example.com/estimate/{43}x/', '', false ),
			array( "https://app.example.com/estimate/{43}/\n", '', false ), array( 'https://app.example.com@evil.example.com/estimate/{43}/', '', false ), array( '', '', false ),
		);
	}

	public function test_turning_the_link_off(): void {
		$id = $this->made();
		$this->store->docs[ $id ]['view_at'] = '2026-01-05T10:00:00Z';
		$off = static function ( int $uid, string $since ) use ( $id ): ZDZ_Test_DeskCore_Reply {
			return zdz_test_deskcore_press( $uid, 'link_off', array( 'id' => $id, 'since' => $since ) );
		};
		$this->assertSame( 'not_yours', $off( self::OTHER, '2026-01-05T10:00:00Z' )->code() );
		$this->assertSame( 'link_changed', $off( self::SALES, '2026-01-04T10:00:00Z' )->code(), 'one made since is not the one turned off' );
		$this->db->insert( 'wp_options', array( 'option_name' => '_zest_once_' . md5( 'zest_desk_mail_' . $id ), 'option_value' => time() . ':abc', 'autoload' => 'no' ) );
		$this->assertSame( 'busy', $off( self::SALES, '2026-01-05T10:00:00Z' )->code(), 'never while it is being emailed' );
		$this->db->query( 'DELETE FROM wp_options' );
		$this->store->wrong['doc.unview'] = array( 'lost' );
		$r = $off( self::SALES, '2026-01-05T10:00:00Z' );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertFalse( $r->data['doc']['customer_view']['link'] );
		$this->assertSame( 0, $this->locks() );
	}

	/* ---- payments ---- */

	public function test_a_payment_is_recorded_once_however_often_it_is_pressed(): void {
		$id = $this->invoice();
		$this->store->wrong['pay.add'] = array( 'lost' );
		$r = $this->pay( $id );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->pay( $id );
		$this->assertCount( 1, $this->store->pays );
		$p = $r->data['doc']['pays'][0];
		$this->assertSame( array( '50.00', 'check', '1234', 'in person', 'Jordan', true ), array( $p['amount'], $p['method'], $p['check_no'], $p['note'], $p['by'], $p['can_void'] ) );
		$this->assertSame( array( '200.00', '50.00', '150.00' ), array( $r->data['doc']['totals']['total'], $r->data['doc']['totals']['paid'], $r->data['doc']['totals']['due'] ) );
		$this->assertStringNotContainsString( '1234', zdz_test_but_hashes( json_encode( $this->store->pays ) ), 'the store reads none of it' );
	}

	public function test_an_id_of_another_payment_is_not_this_one(): void {
		$id = $this->invoice();
		$this->pay( $id );
		$this->assertSame( 'id_taken', $this->pay( $id, array( 'amount' => '60' ) )->code() );
	}

	/** @dataProvider bad_payments */
	public function test_a_payment_that_cannot_be_right( array $post, string $says ): void {
		$r = $this->pay( $this->invoice(), $post );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( $says, $r->getMessage() );
		$this->assertSame( array(), $this->store->pays );
	}

	public static function bad_payments(): array {
		return array(
			array( array( 'amount' => '0' ), 'amount paid' ), array( array( 'amount' => '-5' ), 'amount paid' ), array( array( 'amount' => '12,50' ), 'amount paid' ), array( array( 'method' => 'barter' ), 'how it was paid: Card, Check, Cash, Bank transfer' ),
			array( array( 'paid_on' => gmdate( 'Y-m-d', time() + 3 * 86400 ) ), 'date paid' ), array( array( 'paid_on' => gmdate( 'Y-m-d', time() - 400 * 86400 ) ), 'date paid' ), array( array( 'paid_on' => '2026-02-30' ), 'date paid' ),
			array( array( 'amount' => '200.01' ), 'more than the balance' ),
		);
	}

	public function test_a_payment_typed_with_a_decimal_comma(): void {
		ZDZ_Business_Profile::set( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'locale' => array( 'number_format' => '1.234,56', 'currency_sign' => '€' ) ) );
		ZDZ_Business_Profile::flush();
		$id = $this->invoice( array( 'lines' => array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '2.000' ) ) ) );
		$says = function ( string $typed ) use ( $id ): string {
			return $this->pay( $id, array( 'amount' => $typed ) )->getMessage();
		};
		foreach ( array( '1,234', '1,234.50', '12;5', '' ) as $typed ) {
			$this->assertSame( 'Type the amount paid. Type it like 1.234,50.', $says( $typed ), $typed );
		}
		$this->assertSame( 'Type the amount paid.', $says( '-5' ), 'read well, and no payment' );
		$this->assertStringContainsString( 'more than the balance', $says( '2.000,01' ) );
		$this->assertSame( array(), $this->store->pays );
		$r = $this->pay( $id, array( 'amount' => '1.234,5' ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array( '1234.50', '2000.00', '1234.50', '765.50' ), array( $r->data['doc']['pays'][0]['amount'], $r->data['doc']['totals']['total'], $r->data['doc']['totals']['paid'], $r->data['doc']['totals']['due'] ) );
	}

	public function test_an_estimate_takes_no_payment(): void {
		$this->assertSame( 'not_invoice', $this->pay( $this->made() )->code() );
	}

	public function test_the_business_s_own_ways_to_pay(): void {
		$GLOBALS['zdz_test_options']['zest_desk_pay_methods'] = array( array( 'key' => 'transfer', 'label' => 'Bank transfer', 'said' => 'By transfer', 'number' => true, 'billing' => 'Bank Transfer' ), array( 'key' => 'Bad key', 'label' => 'x' ) );
		$this->assertSame( array( 'transfer' ), array_keys( ZEST_Desk::pay_methods() ) );
		$id = $this->invoice();
		$this->assertFalse( $this->pay( $id )->ok, 'check is no longer one of them' );
		$this->assertTrue( $this->pay( $id, array( 'method' => 'transfer' ) )->ok );
		$this->assertSame( 'Check', ZEST_Desk::pay_method( 'check' )['said'], 'one recorded before still has its words' );
		$this->assertSame( 'Gift card', ZEST_Desk::pay_method( 'gift_card' )['label'] );
		$this->assertNull( ZEST_Desk::pay_method( '<b>' ) );
	}

	/* ---- voids ---- */

	public function test_who_may_void_a_payment_and_a_document(): void {
		$id = $this->invoice();
		$this->pay( $id );
		$void = static function ( int $uid ) use ( $id ): ZDZ_Test_DeskCore_Reply {
			return zdz_test_deskcore_press( $uid, 'void', array( 'id' => $id ) );
		};
		$unpay = static function ( int $uid ) use ( $id ): ZDZ_Test_DeskCore_Reply {
			return zdz_test_deskcore_press( $uid, 'pay_void', array( 'id' => $id, 'pay_id' => self::PAY ) );
		};
		$this->assertSame( 'not_yours', $void( self::OTHER )->code() );
		$this->assertSame( 'has_payments', $void( self::SALES )->code() );
		$this->assertSame( 'not_yours', $unpay( self::OTHER )->code() );
		$this->assertSame( 'not_found', zdz_test_deskcore_press( self::SALES, 'pay_void', array( 'id' => $id, 'pay_id' => 'p_bbbbbbbbbbbbbbbbbbbb' ) )->code() );
		$this->assertTrue( $unpay( self::ADMIN )->ok );
		$this->assertTrue( $void( self::SALES )->ok );
		$this->assertSame( 'void', $this->store->docs[ $id ]['status'] );
	}

	/* ---- the PDF ---- */

	public function test_no_pdf_of_a_voided_document(): void {
		$id = $this->made();
		$this->store->docs[ $id ]['status'] = 'void';
		$this->assertSame( 'void', zdz_test_deskcore_press( self::SALES, 'pdf', array( 'id' => $id ) )->code() );
	}

	public function test_a_pdf_is_named_after_the_business(): void {
		$this->assertSame( 'Example-Co-%s-%s.pdf', ZEST_Desk_Words::say( 'FILE' ) );
		ZDZ_Business_Profile::set( array( 'identity' => array( 'trading_name' => '100% "Odd" / Names' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( '100-Odd-Names-%s-%s.pdf', ZEST_Desk_Words::say( 'FILE' ) );
	}

	/* ---- no Project id anywhere near an email ---- */

	public function test_an_id_that_is_text_is_no_document(): void {
		$this->assertSame( 'That document was not found.', $this->email( '01J8ZQ4T7M0000000000000001' )->getMessage() );
		$this->assertTrue( ZEST_Desk::fb_id_ok( '501' ) && ZEST_Desk::fb_id_ok( 'aB_9:x.1-2' ) );
		foreach ( array( '', '0', 'manual', 'a b', "501\n", str_repeat( 'x', 65 ), array(), null ) as $no ) {
			$this->assertFalse( ZEST_Desk::fb_id_ok( $no ) );
		}
		$this->assertTrue( ZEST_Desk::fb_number_ok( 'INV/2026-#17' ) );
		$this->assertFalse( ZEST_Desk::fb_number_ok( 'x@y' ) );
	}
}
