<?php
/**
 * Prep's list of jobs, built whole: the CRM's cut stage, approved estimates, invoices, the install days Jobs knows, and Prep's
 * own records together. Which jobs are in it, in which order, how many are sent, and what is said about the rest.
 *
 * Only the services behind Prep are stand-ins (the CRM, the billing system, Jobs' install days), with made-up jobs.
 *
 * Standalone (its own PHP process): it stands in for the platform's two clients. Run: php tests/unit/test-prep-job-list.php
 *
 * @package Zorderz\Tests
 */

namespace PHPUnit\Framework {
	/** The shared doubles name the case class they build on; nothing here runs one. */
	abstract class TestCase {}
}

namespace {

error_reporting( E_ALL & ~E_DEPRECATED );

/** The billing system. */
final class ZDZ_Core_Freshbooks {
	public static $asked     = 0;
	public static $estimates = array();
	public static $invoices  = array();
	public function is_configured(): bool { return true; }
	public function api_request( $method, $endpoint, $data = array() ) {
		++self::$asked;
		$kind = false !== strpos( $endpoint, '/invoices/' ) ? 'invoices' : ( false !== strpos( $endpoint, '/estimates/' ) ? 'estimates' : 'clients' );
		return array( 'response' => array( 'result' => array( $kind => 'clients' === $kind ? array() : self::${$kind}, 'pages' => 1 ) ) );
	}
}
/** The CRM: leads in the cut stage, id => [ customer, estimate number, created ]. */
final class ZDZ_Core_Nutshell {
	public static $leads = array();
	public function is_configured(): bool { return true; }
	public function rpc_call( $method, $params ) {
		if ( 'findMilestones' === $method ) {
			return array( array( 'id' => 2, 'name' => 'To cut', 'stagesetId' => 5, 'position' => 2 ) );
		}
		if ( 'getLead' === $method ) {
			return self::lead( (int) $params['leadId'] );
		}
		return 'findLeads' === $method ? array_map( array( __CLASS__, 'lead' ), array_keys( self::$leads ) ) : array();
	}
	private static function lead( int $id ): array {
		list( $who, $est, $made ) = self::$leads[ $id ] ?? array( '', '', '' );
		$note = '' === $est ? 'call back' : "=== ZDZ Measurements - FULL MEASUREMENTS ===\nCustomer: {$who}\nEstimate #: {$est}\n1. Lamp [12\" x 24\"] x 2";
		return array( 'id' => $id, 'description' => 'Lamps for ' . $who . ' in Springfield', 'createdTime' => $made, 'milestone' => array( 'id' => 2, 'name' => 'To cut', 'stagesetId' => 5 ), 'notes' => array( array( 'body' => $note ) ) );
	}
}
/** Jobs' install days, by estimate number. */
final class ZJOB_Install_Date {
	public static $days  = array();
	public static $asked = 0;
	public static function for_leads( array $ids, int $viewer ): array { ++self::$asked; return array(); }
	public static function for_estimate_numbers( array $numbers, int $viewer ): array {
		++self::$asked;
		$out = array();
		foreach ( $numbers as $n ) {
			if ( isset( self::$days[ $n ] ) ) {
				$out[ $n ] = array( 'status' => 'scheduled', 'state' => 'known', 'date' => self::$days[ $n ], 'start' => self::$days[ $n ] . 'T09:00:00+00:00', 'start_utc' => self::$days[ $n ] . ' 09:00:00', 'start_ts' => strtotime( self::$days[ $n ] . ' 09:00:00 UTC' ) );
			}
		}
		return $out;
	}
	public static function is_scheduled( array $env ): bool { return 'known' === ( $env['state'] ?? '' ); }
	public static function paper_line( array $env ): string { return (string) ( $env['date'] ?? 'Not known' ); }
}
final class ZDZ_Core_Settings {
	public static function get_fb_account_id(): string { return 'example'; }
}

require __DIR__ . '/../bootstrap-unit.php';
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $at = null, $zone = null ) { return gmdate( $format, $at ?? time() ); }
}
require __DIR__ . '/support/prep-match-doubles.php';

$db              = new ZPrepIo_Sqlite_DB();
$GLOBALS['wpdb'] = $db;
ZPREP_Remakes::$delta = array( $db, 'delta' );
foreach ( array( 'ZPREP_Remakes', 'ZPREP_Assignments', 'ZPREP_Cut_State', 'ZPREP_Marks', 'ZPREP_Job_Sizes', 'ZPREP_Match_Store' ) as $c ) {
	$db->delta( $c::schema_sql() );
}
$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'administrator' ), 2 => array( 'zdz_tech' ), 3 => array( 'zdz_tech' ) );
$GLOBALS['zdz_test_user_names'] = array( 1 => 'Alex', 2 => 'Jordan', 3 => 'Sam' );
$GLOBALS['zdz_test_user_meta']  = array( 2 => array( 'zdz_allowed_apps' => array( ZPREP_APP_ID ) ), 3 => array( 'zdz_allowed_apps' => array() ) );
$GLOBALS['zdz_test_filters']    = array( 'zdz_extra_allowed_apps' => array( 'ZPREP_Assignments', 'filter_extra_allowed_apps' ) );
ZPREP_Queue_Counts::$schedule   = static function (): void {};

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
/** The next request: a minute later, or ($at_once) while what the last one read is still kept. */
function later( bool $at_once = false ): void {
	$GLOBALS['zdz_test_transients'] = $at_once ? $GLOBALS['zdz_test_transients'] : array();
	foreach ( array( 'answered' => array(), 'read_at' => array(), 'fresh' => false ) as $name => $v ) {
		$p = new ReflectionProperty( 'ZPREP_Billing', $name );
		$p->setAccessible( true );
		$p->setValue( null, $v );
	}
	ZPREP_Test_Jobs::flush();
	ZPREP_Assignments::flush_memo();
}
function settings( array $over = array(), string $sync = 'no' ): void {
	$GLOBALS['zdz_test_options'] = array(
		'zprep_settings'             => array_merge( array( 'cut_stage_name' => 'To cut', 'rolls' => array( array( 'width_in' => 40, 'color' => 'grey' ), array( 'width_in' => 48, 'color' => 'sand' ) ) ), $over ),
		'zprep_billing_ground_truth' => $sync,
		'zprep_prints_since'         => time() - 90 * DAY_IN_SECONDS,
		'timezone_string'            => 'UTC',
	);
}
function queue( int $uid = 1, bool $all = false ): array {
	later();
	return ZPREP_Dashboard::build_queue( $uid, false, false, $all );
}
function numbers( array $q ): array { return array_column( $q['jobs'], 'estimate_number' ); }
function estimate( int $id, string $number, string $who, array $over = array() ): array {
	return array_merge( array( 'id' => $id, 'estimate_number' => $number, 'ui_status' => 'accepted', 'customerid' => $id, 'organization' => $who, 'po_number' => '', 'create_date' => gmdate( 'Y-m-d' ), 'updated' => gmdate( 'Y-m-d H:i:s' ), 'lines' => array() ), $over );
}
function invoice( string $number, int $estimate, string $who, array $over = array() ): array {
	return array_merge( array( 'id' => 'i' . $number, 'invoice_number' => $number, 'estimateid' => $estimate, 'customerid' => $estimate, 'organization' => $who, 'v3_status' => 'sent', 'create_date' => gmdate( 'Y-m-d' ), 'updated' => gmdate( 'Y-m-d H:i:s' ), 'lines' => array() ), $over );
}
function day( int $n ): string { return gmdate( 'Y-m-d', time() + $n * DAY_IN_SECONDS ); }
/** Plan a job, and cut it when asked. */
function planned( int $lead, string $job, bool $cut ): void {
	ZPREP_Cut_State::sync_from_plan( $lead, $job, array( 'batches' => array( array( 'key' => 'a', 'kind' => 'lamp', 'total_qty' => 2, 'plan' => array( 'sheets' => array( 1 ) ) ) ) ) );
	if ( $cut ) {
		ZPREP_Cut_State::mark_cut( $lead, $job, array( array( 'work_class' => 'bench', 'item_key' => 'a', 'item_label' => 'Lamp', 'qty_total' => 2, 'qty_cut' => 2 ) ), 1 );
	}
}

/* ── the order, and who is in it ──────────────────────────────────────── */

ZDZ_Core_Nutshell::$leads = array(
	11 => array( 'Alex Sample', '1001', '2026-01-01' ),
	12 => array( 'Riley Sample', '1002', '2026-01-02' ),
	13 => array( 'Devin Sample', '1003', '2026-01-03' ),
	14 => array( 'Morgan Sample', '1004', '2026-01-04' ),
);
ZDZ_Core_Freshbooks::$invoices = array( invoice( '2005', 55, 'Casey Works' ), invoice( '2001', 51, 'Alex Sample' ), invoice( '1009', 0, 'Devin Works' ), invoice( '2008', 0, 'Blake Works' ) );
ZJOB_Install_Date::$days       = array( '1002' => day( 9 ), '1003' => day( 2 ), '1009' => day( 1 ) );
settings();
$q = queue();
same( array( '1003', '1002', '1004', '1001', '2005', '1009', '2008' ), numbers( $q ), 'the soonest first, then the others as they came; the invoice of a listed customer is that job; two invoices made from no estimate are two' );
same( 'Not known', $q['jobs'][5]['install_fallback']['line'], 'the day of estimate 1009 is not invoice 1009\'s' );
same( false, isset( $q['jobs'][0]['install_ts'] ) || isset( $q['jobs'][0]['install_day'] ), 'the time of a date is not sent' );
same( true, isset( $q['billing_age_s'] ) && $q['billing_age_s'] < 5, 'when billing was read' );

/* ── how many are sent ────────────────────────────────────────────────── */

settings( array( 'queue_max_jobs' => 2 ) );
$q = queue();
same( array( array( '1003', '1002' ), 2, 7 ), array( numbers( $q ), $q['shown'], $q['total'] ), 'two of seven, the soonest' );
same( array( 7, false ), array( count( queue( 1, true )['jobs'] ), isset( queue( 1, true )['total'] ) ), 'all of them when asked' );
later();
same( 7, count( ZPREP_Dashboard::build_queue( 1, false, true )['jobs'] ), 'a count counts every job' );
ZPREP_Assignments::create( 1, 1, 'est:1004' );
$q = queue( 2 );
same( array( 2, 6 ), array( $q['shown'], $q['total'] ), 'a job given to somebody else is not in the number a person is told' );
ZPREP_Assignments::create( 1, 3, 'est:1001' );
same( array( '1001' ), numbers( queue( 3 ) ), 'somebody with only the jobs given to them' );
settings( array( 'queue_scheduled_only' => true ) );
same( array( '1003', '1002' ), numbers( queue() ), 'only jobs with a day, where the business has asked for that' );

/* ── what is cut leaves, whichever road it came by ────────────────────── */

settings();
planned( 13, '1003', true );
planned( 0, 'inv:2005', true );
planned( 0, '1009', true ); // an estimate of the number of Devin's invoice
planned( 12, '1002', false );
same( array( '1002', '1004', '1001', '2005', '1009', '2008' ), numbers( queue() ), 'the lead is cut; an invoice\'s own key is not known to its card until it was finished from it' );
ZPREP_Marks::set( ZPREP_Marks::SENT, 'inv:2005', 1, 0, 'inv:2005' );
same( array( '1002', '1004', '1001', '1009', '2008' ), numbers( queue() ), 'finished from its card' );

/* ── paid and done ────────────────────────────────────────────────────── */

ZDZ_Core_Nutshell::$leads = array( 14 => array( 'Morgan Sample', '1004', '2026-01-04' ), 15 => array( 'Devin Sample', '1005', '2026-01-05' ) );
ZDZ_Core_Freshbooks::$estimates = array( estimate( 64, '1004', 'Morgan Sample', array( 'ui_status' => 'invoiced', 'invoices' => array( array( 'v3_status' => 'paid' ) ) ) ), estimate( 65, '1005', 'Devin Sample', array( 'ui_status' => 'invoiced', 'invoices' => array( array( 'v3_status' => 'partial' ) ) ) ) );
ZDZ_Core_Freshbooks::$invoices  = array( invoice( '2004', 64, 'Morgan Sample', array( 'v3_status' => 'paid' ) ), invoice( '2006', 65, 'Devin Sample', array( 'v3_status' => 'partial' ) ) );
ZJOB_Install_Date::$days        = array( '1004' => day( -1 ), '1005' => day( -1 ) );
ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'est:1004', 1 );
ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'est:1005', 1 );
same( 2, count( queue()['jobs'] ), 'printed a moment ago: still being cut' );
$db->statement( 'UPDATE wp_zprep_job_marks SET marked_at = ' . ( time() - DAY_IN_SECONDS ) );
$q = queue();
same( array( array( '1005' ), array( 'est:1004' ), 'printed' ), array( numbers( $q ), array_column( $q['cleared'], 'key' ), $q['cleared'][0]['why'] ), 'paid in full, printed, and its day has come' );
same( false, isset( queue( 3 )['cleared'] ), 'not said to somebody who sees only their own jobs' );
ZPREP_Marks::set( ZPREP_Marks::KEPT, 'est:1004', 2 );
same( 2, count( queue()['jobs'] ), 'put back by hand' );

/* ── approved in billing, no lead yet ─────────────────────────────────── */

ZDZ_Core_Freshbooks::$estimates = array( estimate( 70, '1010', 'Robin Works', array( 'lines' => array( array( 'name' => 'Lamp', 'description' => 'sand material for all [12" x 24"]', 'qty' => 2 ) ) ) ), estimate( 71, '1004', 'Morgan Sample' ) );
ZDZ_Core_Freshbooks::$invoices  = array();
same( false, in_array( '1010', numbers( queue() ), true ), 'only where the business lets billing bring jobs' );
settings( array(), 'yes' );
$q  = queue();
$it = array_column( $q['jobs'], null, 'estimate_number' )['1010'] ?? array();
same( array( 0, 'estimate', true ), array( $it['lead_id'] ?? null, $it['billing_source'] ?? null, $it['billing_only'] ?? null ), 'a card from the approval itself' );
same( array( 'color' => 'sand', 'doc' => 'estimate #1010' ), $it['paper_color'] ?? null, 'and the colour its paper names' );
same( 1, count( array_keys( numbers( $q ), '1004', true ) ), 'a job the CRM lists is not there twice' );

/* ── asking billing again ─────────────────────────────────────────────── */

later();
ZPREP_Dashboard::build_queue( 1, false );
$n = ZDZ_Core_Freshbooks::$asked;
later( true );
ZPREP_Dashboard::build_queue( 1, false );
same( $n, ZDZ_Core_Freshbooks::$asked, 'a list read a moment ago is used again' );
later( true );
ZPREP_Billing::ask_again();
ZPREP_Dashboard::build_queue( 1, false );
$again = ZDZ_Core_Freshbooks::$asked;
same( true, $again > $n, 'Reload asks' );
ZPREP_Dashboard::build_queue( 1, false );
same( $again, ZDZ_Core_Freshbooks::$asked, 'each list once in a request' );

echo "$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
}
