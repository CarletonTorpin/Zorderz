<?php
/**
 * A customer's job that is really a test, as billing and the CRM answer for it.
 *
 *   - the check that moves the leads of approved estimates to the cut stage leaves a test alone: its customer is not read
 *     and its lead is not moved;
 *   - a job opened by a document's number is a test only by the estimate billing has under that number: an invoice counts by
 *     the estimate it was made from, and a list that failed or left some out decides nothing.
 *
 * Prep's own billing and CRM adapters run; only the two services behind them are stand-ins, with made-up documents.
 *
 * Standalone (its own PHP process): it stands in for the platform's two clients. Run: php tests/unit/test-prep-test-jobs-billing.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

/** The billing system: estimates and invoices as it words them. $asked keeps every address it was asked for. */
final class ZDZ_Core_Freshbooks {
	public static $asked     = array();
	public static $estimates = array();
	public static $invoices  = array();
	public static $pages     = 1;
	/** What does not answer: a part of an address, or ''. */
	public static $down      = '';
	public function is_configured(): bool { return true; }
	public function api_request( $method, $endpoint, $data = array() ) {
		self::$asked[] = $method . ' ' . $endpoint;
		if ( '' !== self::$down && false !== strpos( $endpoint, self::$down ) ) {
			return null;
		}
		if ( preg_match( '#/users/clients/(\d+)#', $endpoint, $m ) ) {
			return array( 'response' => array( 'result' => array( 'client' => array( 'id' => (int) $m[1], 'fname' => 'Alex', 'lname' => 'Example', 'email' => 'alex@example.com' ) ) ) );
		}
		$kind = false !== strpos( $endpoint, '/invoices/' ) ? 'invoices' : 'estimates';
		return array( 'response' => array( 'result' => array( $kind => self::${$kind}, 'pages' => self::$pages ) ) );
	}
}

/** The CRM: a lead for each estimate number. $calls keeps what it was asked to do. */
final class ZDZ_Core_Nutshell {
	public static $calls = array();
	const LEADS = array( '1000' => 70, '1001' => 71 );
	public function is_configured(): bool { return true; }
	public function rpc_call( $method, $params ) {
		self::$calls[] = $method . ( isset( $params['leadId'] ) ? ' ' . $params['leadId'] : '' );
		switch ( $method ) {
			case 'searchLeads':
				$id = self::LEADS[ $params['string'] ] ?? 0;
				return $id ? array( array( 'id' => $id, 'stub' => true ) ) : array();
			case 'getLead':
				return array( 'id' => $params['leadId'], 'rev' => '1', 'description' => 'Lamps for Example Co', 'notes' => array( array( 'bodyMarkup' => '1. Lamp [12" x 24"] x 2' ) ), 'milestone' => array( 'id' => 1, 'name' => 'Sold', 'stagesetId' => 5 ) );
			case 'findMilestones':
				return array( array( 'id' => 1, 'name' => 'Sold', 'stagesetId' => 5, 'position' => 1 ), array( 'id' => 2, 'name' => 'To cut', 'stagesetId' => 5, 'position' => 2 ) );
		}
		return array();
	}
}

final class ZDZ_Core_Settings {
	public static function get_fb_account_id(): string { return 'example'; }
}

require __DIR__ . '/../bootstrap-unit.php';
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }
function get_current_user_id() { return 0; }
foreach ( array( 'settings', 'kinds', 'match', 'match-desk', 'notes', 'crm', 'billing', 'privacy-view', 'test-jobs' ) as $file ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-' . $file . '.php';
}

$pass = 0;
$fail = 0;
function same( $want, $got, string $what ): void {
	global $pass, $fail;
	if ( $want === $got ) {
		$pass++;
		return;
	}
	$fail++;
	echo "FAILED: $what\n  wanted " . json_encode( $want ) . "\n  got    " . json_encode( $got ) . "\n";
}
/** A new request, a minute later: what was kept and what was answered are forgotten. */
function later(): void {
	$GLOBALS['zdz_test_transients'] = array();
	$answered = new ReflectionProperty( 'ZPREP_Billing', 'answered' );
	$answered->setAccessible( true );
	$answered->setValue( null, array() );
	ZPREP_Test_Jobs::flush();
	ZDZ_Core_Freshbooks::$asked = array();
	ZDZ_Core_Nutshell::$calls   = array();
}
function estimate( int $id, string $number, int $customer ): array {
	return array( 'id' => $id, 'estimate_number' => $number, 'ui_status' => 'accepted', 'customerid' => $customer, 'fname' => 'Alex', 'lname' => 'Example', 'po_number' => '', 'create_date' => gmdate( 'Y-m-d' ) );
}
function invoice( string $number, $estimate ): array {
	return array( 'id' => 900, 'invoice_number' => $number, 'estimateid' => $estimate, 'customerid' => 41, 'fname' => 'Alex', 'lname' => 'Example', 'create_date' => gmdate( 'Y-m-d' ) );
}

// Jobs names one account's tests: the lead 71, the estimate 5001 and its number 1003. $says: it answers, 'none' of them any more, or 'fails'.
$ACCOUNT               = 7;
$says                  = '';
ZPREP_Test_Jobs::$jobs = static function ( array $keys ) use ( $ACCOUNT, &$says ): array {
	if ( 'fails' === $says ) {
		throw new RuntimeException( 'the database did not answer' );
	}
	return 'none' === $says ? array() : array(
		'lead'   => array_intersect_key( array( '71' => $ACCOUNT ), array_flip( $keys['lead'] ) ),
		'fb_id'  => array_intersect_key( array( '5001' => $ACCOUNT ), array_flip( $keys['fb_id'] ) ),
		'fb_num' => array_intersect_key( array( '1003' => $ACCOUNT ), array_flip( $keys['fb_num'] ) ),
	);
};
$GLOBALS['zdz_test_options'] = array( 'zprep_settings' => array( 'cut_stage_name' => 'To cut' ), 'zprep_billing_ground_truth' => 'yes' );

/* ── the leads of approved estimates ──────────────────────────────────── */

// 1000 is the shop's own; 1001 is too, but the CRM's best guess for it is a test's lead; 1003 is the test's estimate.
ZDZ_Core_Freshbooks::$estimates = array( estimate( 5002, '1000', 41 ), estimate( 5004, '1001', 42 ), estimate( 5001, '1003', 43 ) );
later();
$out = ZPREP_Billing::run_approved_sync();
same( array( 3, array( '1000' ), 2, array() ), array( $out['checked'], $out['moved'], $out['skipped'], $out['errors'] ), 'only the shop\'s own lead is moved' );
$read = array_values( array_filter( ZDZ_Core_Freshbooks::$asked, static function ( $a ) { return false !== strpos( $a, '/users/clients/' ); } ) );
same( 2, count( $read ), 'two customers are read' );
same( false, strpos( implode( ' ', $read ), '/43' ), 'and not the test\'s' );
same( array( 'editLead 70' ), array_values( array_filter( ZDZ_Core_Nutshell::$calls, static function ( $c ) { return 0 === strpos( $c, 'editLead' ); } ) ), 'one lead is changed' );
same( array( '1000' => 'moved', '1001' => 'test', '1003' => 'test' ), array_map( static function ( $r ) { return $r['state']; }, get_option( 'zprep_billing_promotions' ) ), 'what is kept about each' );
later();
$out = ZPREP_Billing::run_approved_sync();
same( array( array(), 3, array() ), array( $out['moved'], $out['skipped'], ZDZ_Core_Nutshell::$calls ), 'a minute later nothing is asked again' );

// Six hours on, each test is asked about again. While Jobs cannot say, what was a test stays one; the mark can be taken off.
$aged = static function (): void {
	$GLOBALS['zdz_test_options']['zprep_billing_promotions'] = array_map( static function ( $r ) { return array( 't' => time() - 7 * HOUR_IN_SECONDS ) + $r; }, get_option( 'zprep_billing_promotions' ) );
	later();
};
$aged();
$says = 'fails';
ini_set( 'error_log', '/dev/null' ); // Prep says once that Jobs could not be asked
$out  = ZPREP_Billing::run_approved_sync();
same( array( array(), array(), 'test', 'test' ), array( $out['moved'], ZDZ_Core_Nutshell::$calls, get_option( 'zprep_billing_promotions' )['1001']['state'], get_option( 'zprep_billing_promotions' )['1003']['state'] ), 'Jobs fails: nothing is moved' );
$aged();
$says = '';
$out  = ZPREP_Billing::run_approved_sync();
same( array(), $out['moved'], 'still tests' );
$aged();
$says = 'none';
ZPREP_Billing::run_approved_sync();
same( 'moved', get_option( 'zprep_billing_promotions' )['1001']['state'], 'no test any more: its lead is moved' );
$says = '';

/* ── a job opened by a document's number ──────────────────────────────── */

$whose = static function ( string $key, int $lead = 0 ): int { return ZPREP_Test_Jobs::of_job( $lead, $key ); };
later();
same( 0, $whose( '1000' ), 'a number Jobs names no test for' );
same( array(), ZDZ_Core_Freshbooks::$asked, 'billing is not asked about it' );
same( $ACCOUNT, $whose( '1003' ), 'the test\'s estimate' );
same( 2, count( ZDZ_Core_Freshbooks::$asked ), 'the two lists are read once' );
same( $ACCOUNT, $whose( 'est:1003' ), 'the same job by its key' );
same( 2, count( ZDZ_Core_Freshbooks::$asked ), 'and kept for a minute' );

later();
ZDZ_Core_Freshbooks::$invoices = array( invoice( '1003', 5002 ) );
same( 0, $whose( '1003' ), 'the shop\'s own invoice with that number' );
same( $ACCOUNT, $whose( '1003', 70 ), 'with a CRM lead the number is an estimate\'s' );
later();
ZDZ_Core_Freshbooks::$invoices = array( invoice( '1003', 5001 ) );
same( $ACCOUNT, $whose( '1003' ), 'an invoice made from the test\'s estimate' );
later();
ZDZ_Core_Freshbooks::$invoices = array( invoice( '1003', 0 ) );
same( 0, $whose( '1003' ), 'an invoice made from no estimate' );

ZDZ_Core_Freshbooks::$invoices = array();
foreach ( array( 'four pages of invoices, of which three are read' => array( 4, '' ), 'billing does not answer' => array( 1, '/' ), 'only the invoices do not come' => array( 1, '/invoices/' ) ) as $what => $how ) {
	later();
	list( ZDZ_Core_Freshbooks::$pages, ZDZ_Core_Freshbooks::$down ) = $how;
	same( 0, $whose( '1003' ), $what . ': the number decides nothing' );
	same( 0, $whose( '1003' ), $what . ': nor from the lists as they are kept' );
}

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
