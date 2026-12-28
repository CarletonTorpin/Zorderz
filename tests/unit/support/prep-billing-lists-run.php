<?php
/**
 * Runs Prep's billing adapter in a process of its own (its account number and client come from classes the suite has other
 * stand-ins for) and prints, as JSON, what each case saw. Run by PrepBillingListsTest.
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['options']    = array();
$GLOBALS['transients'] = array();
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
function apply_filters( $hook, $v ) { return $v; }
function do_action( ...$a ) {}
function has_filter( $h ) { return false; }
function __( $s, $d = null ) { return $s; }
function _n( $a, $b, $n, $d = null ) { return 1 === $n ? $a : $b; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_current_user_id() { return 0; }

class ZDZ_Core_Settings {
	public static function get_fb_account_id() { return 'example'; }
}
/** The billing client: gives each address the next of its scripted answers, and keeps what it was asked. */
class ZDZ_Core_Freshbooks {
	public static $answers = array(); // 'estimates' | 'invoices' => [ answer, ... ]
	public static $asked   = array();
	public function is_configured() { return true; }
	public function api_request( $method, $path ) {
		self::$asked[] = $method . ' ' . $path;
		$what = false !== strpos( $path, '/estimates/' ) ? 'estimates' : 'invoices';
		return array_shift( self::$answers[ $what ] );
	}
}
$inc = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/prep/includes/';
foreach ( array( 'settings', 'match', 'billing-chain', 'billing' ) as $f ) {
	require $inc . 'class-zprep-' . $f . '.php';
}

function lists_page( string $what, array $docs, int $pages = 1 ): array {
	return array( 'response' => array( 'result' => array( $what => $docs, 'pages' => $pages ) ) );
}
function lists_doc( string $number, int $panels ): array {
	return array(
		'id' => '7' . $number, 'estimate_number' => $number, 'invoice_number' => '5' . $number, 'estimateid' => '7' . $number, 'ui_status' => 'accepted', 'organization' => 'Example Co',
		'create_date' => '2026-11-01', 'updated' => '2026-11-02 10:00:00', 'lines' => array( array( 'name' => 'Side panel', 'description' => 'grey', 'qty' => $panels ) ),
	);
}
/** One case: the settings, the scripted answers, then both lists read twice (the second time from what was kept). */
function lists_case( bool $on, array $estimates, array $invoices, int $days ): array {
	$GLOBALS['transients'] = array();
	$GLOBALS['options']    = $on ? array( 'zprep_match' => array( 'on' => true ), 'zprep_kinds' => array( array( 'key' => 'side', 'words' => array( 'side panel' ) ) ) ) : array();
	ZDZ_Core_Freshbooks::$answers = array( 'estimates' => $estimates, 'invoices' => $invoices );
	ZDZ_Core_Freshbooks::$asked   = array();
	$out = array();
	foreach ( array( 'read', 'kept' ) as $when ) {
		$b   = new ZPREP_Billing();
		$est = $b->list_approved_queue_estimates( $days );
		$inv = $b->list_recent_queue_invoices();
		$out[ $when ] = array(
			'estimates' => array_column( $est, 'estimate_number' ),
			'invoices'  => array_column( $inv, 'invoice_number' ),
			'pieces'    => array_map( static function ( $r ) { return $r['pieces'] ?? 'none'; }, array_merge( $est, $inv ) ),
			'answered'  => ZPREP_Billing::lists_answered(),
			'asked'     => count( ZDZ_Core_Freshbooks::$asked ),
		);
	}
	$out['paths'] = ZDZ_Core_Freshbooks::$asked;
	return $out;
}

/** What the row of an estimate says of the invoices made from it: { bucket, statuses }. */
function lists_linked( array $statuses ): array {
	$GLOBALS['transients'] = array();
	$linked = array_map( static function ( $s ) { return array( 'v3_status' => $s ); }, $statuses );
	ZDZ_Core_Freshbooks::$answers = array( 'estimates' => array( lists_page( 'estimates', array( array( 'invoices' => $linked ) + lists_doc( '1001', 2 ) ) ) ) );
	$row = ( new ZPREP_Billing() )->list_approved_queue_estimates( 60 )[0];
	return array( $row['bucket'], $row['invoice_statuses'] );
}

$error = array( 'response' => array( 'errors' => array( array( 'message' => 'not now' ) ) ) );
$est   = array( lists_page( 'estimates', array( lists_doc( '1001', 2 ) ), 5 ), lists_page( 'estimates', array( lists_doc( '1002', 3 ) ), 5 ), lists_page( 'estimates', array( lists_doc( '1003', 1 ) ), 5 ) );
$inv   = array( lists_page( 'invoices', array( lists_doc( '1001', 2 ) ) ) );
echo json_encode( array(
	'off'       => lists_case( false, $est, $inv, 60 ),
	'on'        => lists_case( true, $est, $inv, 180 ),
	'an error'  => lists_case( true, array( $error ), $inv, 180 ),
	'half read' => lists_case( true, array( $est[0], $error ), $inv, 180 ),
	'silence'   => lists_case( true, $est, array( null ), 180 ),
	'after'     => lists_case( true, $est, $inv, 180 ),
	'linked'    => array_map( 'lists_linked', array( array( 'Auto-Paid', 'sent' ), array( 'draft', 'autopaid', 'draft' ), array( 'draft' ), array() ) ),
) );
