<?php
/**
 * What happened to a Project's invoices, from the billing system's own history (ZJOB_Billing_History): which invoices the hourly
 * pass asks for and in which order, what the screen says of the answers, and how Estimates reads one from the billing system.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$zjob_hist_inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/';
require_once $zjob_hist_inc . 'class-zjob-project-homes.php';
require_once $zjob_hist_inc . 'parts/class-zjob-part-billing.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-billing-doc.php';

final class JobsBillingHistoryTest extends TestCase {

	const NOW = 1781532000; // 2026-06-15 14:00:00 UTC

	protected function tearDown(): void {
		ZEST_Billing_Doc::$transport = null;
		ZEST_Billing_Doc::$account   = null;
	}

	private static function ago( int $s ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $s );
	}

	private static function plan( array $copy, array $have ): array {
		foreach ( $copy as $id => $c ) {
			$copy[ $id ] = $c + array( 'deleted' => false, 'open' => true, 'updated' => '2026-06-01 00:00:00' );
		}
		foreach ( $have as $id => $h ) {
			$have[ $id ] = $h + array( 'read_at' => null, 'failed_at' => null, 'wanted_at' => null, 'doc_updated' => '2026-06-01 00:00:00' );
		}
		return ZJOB_Billing_History::plan( array_map( 'strval', array_keys( $copy + $have ) ), $copy, $have, self::NOW );
	}

	public function test_which_invoices_are_asked_for_and_in_which_order(): void {
		$day = 86400;
		$this->assertSame( array( '14', '13', '22', '21', '32', '31', '42', '41' ), self::plan(
			array( 13 => array(), 14 => array(), 21 => array(), 22 => array(), 31 => array( 'open' => false, 'updated' => '2026-06-10 00:00:00' ), 32 => array( 'open' => false, 'updated' => '2026-06-10 00:00:00' ), 41 => array(), 42 => array() ),
			array(
				13 => array( 'wanted_at' => self::ago( 600 ) ),
				14 => array( 'wanted_at' => self::ago( 60 ), 'read_at' => self::ago( $day ) ),
				31 => array( 'read_at' => self::ago( $day ) ),
				32 => array( 'read_at' => self::ago( 2 * $day ) ),
				41 => array( 'read_at' => self::ago( 7 * 3600 ) ),
				42 => array( 'read_at' => self::ago( 9 * 3600 ) ),
			)
		), 'waited for (the last first), never read (the newest first), changed, still open' );
	}

	public function test_which_are_left_alone(): void {
		$day = 86400;
		$this->assertSame( array(), self::plan(
			array( 1 => array( 'deleted' => true ), 2 => array( 'open' => false ), 3 => array(), 4 => array() ),
			array(
				2 => array( 'read_at' => self::ago( 90 * $day ) ),
				3 => array( 'read_at' => self::ago( 3600 ) ),
				4 => array( 'failed_at' => self::ago( 3600 ) ),
			)
		), 'deleted there; paid and read since; open and read an hour ago; it was not given today' );
		$this->assertSame( array( '6', '5' ), self::plan( array( 5 => array(), 6 => array() ), array(
			5 => array( 'failed_at' => self::ago( $day + 60 ) ),
			6 => array( 'failed_at' => self::ago( 3600 ), 'wanted_at' => self::ago( 60 ) ),
		) ), 'a day later it is asked for again, and at once when somebody opens it' );
		$this->assertSame( array( '7' ), self::plan( array(), array( 7 => array( 'read_at' => self::ago( $day ) ) ) ), 'one the copy does not hold may be open' );
	}

	public function test_what_the_lines_say(): void {
		$e = array( array( 'k' => 'sent', 'at' => '2026-06-01 09:00:00' ), array( 'k' => 'sent', 'at' => '2026-06-04 09:00:00' ), array( 'k' => 'viewed', 'at' => '2026-06-04 10:00:00' ), array( 'k' => 'viewed', 'at' => '2026-06-04 18:00:00' ), array( 'k' => 'reminder', 'at' => '2026-06-20' ), array( 'k' => 'paid', 'at' => '2026-06-21 08:00:00' ), array( 'k' => 'created', 'at' => '2026-06-01' ), array( 'k' => 'sent', 'at' => 'someday' ) );
		$this->assertSame( array( '2026-06-01 Sent', '2026-06-04 Sent', '2026-06-04 Opened by the customer, 2 times', '2026-06-20 Reminder sent' ), array_map( static function ( $l ) {
			return $l['at'] . ' ' . $l['what'];
		}, ZJOB_Billing_History::lines( $e, true ) ), 'a payment that is on file is said with its amount, not twice' );
		$this->assertSame( 'Payment recorded', array_slice( ZJOB_Billing_History::lines( $e, false ), -1 )[0]['what'] );
	}

	public function test_nothing_on_file_is_only_said_when_it_is_known(): void {
		$say = static function ( bool $read, bool $known, array $events ): string {
			return ZJOB_Billing_History::nothing( array( 'read' => $read, 'known' => $known, 'events' => $events ) );
		};
		$this->assertStringContainsString( 'within the hour', $say( false, false, array() ) );
		$this->assertStringContainsString( 'did not say', $say( true, false, array() ) );
		$this->assertStringContainsString( 'no sending and no opening', $say( true, true, array() ) );
		$this->assertSame( '', $say( true, true, array( array( 'k' => 'sent', 'at' => '2026-06-01' ) ) ) );
	}

	public function test_the_few_words_on_the_progress_bar(): void {
		$say = static function ( string $day ): string { return '<' . $day . '>'; };
		$s1  = array( 'k' => 'sent', 'at' => '2026-06-01 09:00:00' );
		$s2  = array( 'k' => 'sent', 'at' => '2026-06-04 09:00:00' );
		$this->assertSame( '', ZJOB_Billing_History::short( array(), $say ) );
		$this->assertSame( 'sent <2026-06-01>', ZJOB_Billing_History::short( array( $s1 ), $say ) );
		$this->assertSame( 'sent 2 times, last <2026-06-04>', ZJOB_Billing_History::short( array( $s1, $s2 ), $say ) );
		$this->assertSame( 'opened <2026-06-05>', ZJOB_Billing_History::short( array( $s1, $s2, array( 'k' => 'viewed', 'at' => '2026-06-05' ) ), $say ) );
	}

	public function test_an_invoice_on_the_screen(): void {
		$inv = static function ( string $id, bool $own, string $sent = '' ): array {
			return array( 'key' => ( $own ? '' : 'b' ) . $id, 'id' => $id, 'own' => $own, 'number' => '1001', 'issued' => '2026-06-01', 'due_on' => '', 'paid_on' => '', 'sent_on' => $sent, 'amount' => 90.0, 'paid' => 0.0, 'due' => 90.0, 'draft' => false, 'seen' => false, 'vis' => 0, 'client' => '', 'twice' => false );
		};
		$r = ZJOB_Part_Billing::rows( array( $inv( '7', false ) ), array(), '2026-06-15', array( '7' => array( 'read' => true, 'known' => true, 'events' => array( array( 'k' => 'sent', 'at' => '2026-06-02 08:00:00' ) ) ) ) )[0];
		$this->assertSame( array( array( 'Sent' ), '' ), array( array_column( $r['events'], 'what' ), $r['none'] ) );
		$r = ZJOB_Part_Billing::rows( array( $inv( '7', false ) ), array(), '2026-06-15' )[0];
		$this->assertSame( array( array(), '' ), array( $r['events'], $r['none'] ), 'a billing system without such a history: nothing more than today' );
		$r = ZJOB_Part_Billing::rows( array( $inv( 'own3', true, '2026-06-03' ) ), array(), '2026-06-15', array( '3' => array( 'read' => false, 'known' => false, 'events' => array() ) ) )[0];
		$this->assertSame( array( array( 'Sent' ), '' ), array( array_column( $r['events'], 'what' ), $r['none'] ), 'one Estimates made: the day kept here' );
	}

	public function test_estimates_reads_one_from_the_billing_system(): void {
		$asked = array();
		$doc   = array( 'id' => 7001, 'invoiceid' => 7001, 'updated' => '2026-06-04 10:00:00', 'audit_logs' => array( array( 'event' => 'invoice_sent', 'created_at' => '2026-06-01 09:00:00', 'user' => 'Alex Example' ) ) );
		ZEST_Billing_Doc::$account   = 'acct';
		ZEST_Billing_Doc::$transport = static function ( $method, $path ) use ( &$asked, &$doc ) {
			$asked[] = "$method $path";
			return null === $doc ? null : array( 'response' => array( 'result' => array( 'invoice' => $doc ) ) );
		};
		$this->assertSame( $doc, ZEST_Billing_Doc::with_log( '7001' ) );
		$this->assertSame( array( 'GET /accounting/account/acct/invoices/invoices/7001?include[]=audit_logs' ), $asked, 'one read, and nothing written' );
		$this->assertNull( ZEST_Billing_Doc::with_log( '7002' ), 'another invoice than the one asked for is no answer' );
		$this->assertNull( ZEST_Billing_Doc::with_log( 'own3' ) );
		$this->assertCount( 2, $asked );
		$doc = null;
		$this->assertNull( ZEST_Billing_Doc::with_log( '7001' ) );
	}

	public function test_a_time_with_its_zone_is_put_on_the_sites_clock(): void {
		$this->assertSame( '2026-03-02 10:15:00', ZJOB_Project_Homes::when( array( 'created_at' => '2026-03-02T12:15:00+02:00' ) ) );
		$this->assertSame( '2026-03-02 10:15:00', ZJOB_Project_Homes::when( array( 'created_at' => '2026-03-02T10:15:00.120Z' ) ) );
		$this->assertSame( '2026-03-02 23:15:00', ZJOB_Project_Homes::when( array( 'created_at' => '2026-03-02 23:15:00' ) ), 'one without a zone as it is written' );
	}
}
