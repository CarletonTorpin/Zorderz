<?php
/**
 * The requests behind Send an email, Send a text and Call them, as a browser makes them: who gets in, with which nonce,
 * and an email's whole way from the press to the person's mailbox through the Email app as it ships.
 *
 *   - the nonce another app's page is given for a recorded try opens that one request and no other; the one it is given
 *     for the rest opens those and "Talked with them", never a re-send, a reopen, a take-back or the history;
 *   - the shared device, somebody signed out, somebody without Estimates and an account in Privacy View are refused;
 *   - an email leaves only inside this app's own Send request, to the address on record, whatever the request says.
 *
 * Standalone (its own PHP process: it has WordPress' request functions of its own).
 * Run: php zorderz-apps/apps/estimate/tests/test-reach-requests.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 4 );
require $root . '/tests/bootstrap-unit.php';

final class Reach_Requests_Stop extends Exception {
	public $ok;
	public $data;
	public $status;
	public function __construct( bool $ok, $data, int $status ) {
		parent::__construct( 'answered' );
		list( $this->ok, $this->data, $this->status ) = array( $ok, $data, $status );
	}
}
function wp_send_json_success( $d = null, $s = 200 ) { throw new Reach_Requests_Stop( true, $d, (int) $s ); }
function wp_send_json_error( $d = null, $s = 200 ) { throw new Reach_Requests_Stop( false, $d, (int) $s ); }
function wp_create_nonce( $a = -1 ) { return 'nonce-' . $a . '-' . get_current_user_id(); }
function check_ajax_referer( $a = -1, $arg = false, $die = true ) {
	$good = is_string( $_POST[ $arg ] ?? null ) && wp_create_nonce( $a ) === $_POST[ $arg ];
	if ( ! $good && $die ) {
		wp_send_json_error( 'nonce', 403 );
	}
	return $good ? 1 : false;
}
function is_user_logged_in() { return get_current_user_id() > 0; }

require $root . '/tests/unit/support/estimate-reach-stubs.php';
require $root . '/tests/unit/support/mail-reply-doubles.php';
require $root . '/tests/unit/support/reach-doubles.php';
foreach ( array( 'connections', 'graph', 'vault', 'mail-html' ) as $f ) {
	require $root . '/zorderz-apps/apps/inbox/includes/class-zib-' . $f . '.php';
}

/** Whether somebody has the Estimates app, as the platform says it. */
final class ZDZ_Plugin_API {
	public static function user_can_access_app( $uid, $app ) { return 66 !== (int) $uid && 'estimate-creator' === $app; }
}

/** One site: the estimates' tables, and the mailboxes' for everything the Email app asks. */
final class Reach_Requests_DB {
	public $prefix     = 'wp_';
	public $insert_id  = 0;
	public $last_error = '';
	public $est;
	public $box;
	public function __construct( $est, $box ) { list( $this->est, $this->box ) = array( $est, $box ); }
	private function of( $sql ) { return false !== strpos( is_array( $sql ) ? $sql['sql'] : (string) $sql, 'zib_' ) ? $this->box : $this->est; }
	public function __call( $m, $a ) {
		$db  = $this->of( $a[0] ?? '' );
		$out = $db->$m( ...$a );
		$this->insert_id = $db->insert_id;
		return $out;
	}
}

$pass = 0;
$fail = 0;
function ok( bool $c, string $m, $seen = null ): void {
	global $pass, $fail;
	if ( $c ) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m" . ( null !== $seen ? '  -- ' . substr( (string) json_encode( $seen ), 0, 300 ) : '' ) . "\n"; }
}

const ALEX  = 61;   // sales: the estimate's salesperson
const RILEY = 64;   // the shared device
const CASEY = 65;   // owner
const DEVIN = 66;   // sales, without the Estimates app

$db = zdz_test_reach_people( array( ALEX => array( 'zdz_sales', 'AA' ), RILEY => array( 'zdz_general', 'RR' ), CASEY => array( 'zdz_owner', 'CC' ), DEVIN => array( 'zdz_sales', 'DD' ) ) );
$GLOBALS['zdz_test_user_caps'] = array_fill_keys( array( ALEX, RILEY, CASEY, DEVIN ), array( 'zdz_access_app' ) );
$GLOBALS['zdz_test_home']      = 'https://app.example.com';
$GLOBALS['zdz_test_options']  += array( 'zib_enabled' => 'yes', 'zib_write_enabled' => 'yes', 'zib_config' => array( 'tenant_id' => 'example-tenant', 'client_id' => 'example-client' ), 'zib_ms_secret' => 'example-secret' );
$box = new ZDZ_Test_Reach_Mailbox();
$GLOBALS['wpdb'] = new Reach_Requests_DB( $db, $box );
$box->connect( ALEX, 3 );
$est = $db->estimate( array( 'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'customer_phone' => '555-555-0142', 'sent_at' => zdz_test_reach_ago( 6 ), 'billing_status' => 3 ) );
$ai  = ZEST_Reach_Words::$llm = new ZDZ_Test_Reach_Ai( array( 'subject' => 'Estimate 1001', 'body' => 'Any questions on it?' ) );
$net = array();
ZIB_Graph::$transport = function ( $method, $url, $args ) use ( &$net ) {
	$net[] = json_decode( (string) $args['body'], true );
	return array( 'response' => array( 'code' => 202 ), 'body' => '' );
};
// The Email app's own two filters, as it registers them.
$GLOBALS['zdz_test_filters']['zib_app_send']     = array( 'ZIB_Compose', 'f_app_send' );
$GLOBALS['zdz_test_filters']['zib_compose_plan'] = array( 'ZIB_Compose', 'f_plan' );

const REQUESTS = array(
	'zest_fu_tap'        => array( 'ZEST_Reach_Ajax', 'ajax_tap' ),
	'zest_reach_open'    => array( 'ZEST_Reach_Ajax', 'ajax_open' ),
	'zest_reach_send'    => array( 'ZEST_Reach_Ajax', 'ajax_send' ),
	'zest_reach_settle'  => array( 'ZEST_Reach_Ajax', 'ajax_settle' ),
	'zest_fu_answer'     => array( 'ZEST_Followup_Ajax', 'ajax_answer' ),
	'zest_fu_people'     => array( 'ZEST_Followup_Ajax', 'ajax_people' ),
	'zest_fu_send'       => array( 'ZEST_Followup_Ajax', 'ajax_send' ),
	'zest_fu_reopen'     => array( 'ZEST_Followup_Ajax', 'ajax_reopen' ),
	'zest_fu_history'    => array( 'ZEST_Followup_Ajax', 'ajax_history' ),
	'zest_fu_undo'       => array( 'ZEST_Followup_Ajax', 'ajax_undo' ),
	'zest_fu_line_retry' => array( 'ZEST_Followup_Ajax', 'ajax_line_retry' ),
);

/** One request by $uid, with the nonce for $nonce (or a wrong one). */
function request( string $action, array $post, string $nonce = 'zest_nonce', int $uid = ALEX, string $doing = '' ): Reach_Requests_Stop {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$GLOBALS['zdz_test_doing']        = array( '' !== $doing ? $doing : 'wp_ajax_' . $action );
	$_POST = array_map( static function ( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; }, $post ) + array( 'nonce' => '' === $nonce ? 'made-up' : wp_create_nonce( $nonce ) );
	try {
		call_user_func( REQUESTS[ $action ] );
	} catch ( Reach_Requests_Stop $s ) {
		return $s;
	} finally {
		$_POST                     = array();
		$GLOBALS['zdz_test_doing'] = array();
	}
	return new Reach_Requests_Stop( false, 'no answer at all', 500 );
}
/** Did it get past the door? (A refusal of the door is "Not allowed." with 403.) */
function let_in( Reach_Requests_Stop $r ): bool {
	return ! ( ! $r->ok && 403 === $r->status && 'Not allowed.' === ( $r->data['message'] ?? '' ) );
}

echo "the door\n";
$ID   = array( 'id' => (string) $est );
$tap  = array( 'zest_fu_tap' );
$rest = array( 'zest_reach_open', 'zest_reach_send', 'zest_reach_settle', 'zest_fu_answer' );
foreach ( array_keys( REQUESTS ) as $a ) {
	ok( ! let_in( request( $a, $ID, '' ) ), "$a: a made-up nonce is refused" );
	ok( ! let_in( request( $a, $ID, 'zest_nonce', 0 ) ), "$a: signed out is refused" );
	ok( in_array( $a, $tap, true ) === let_in( request( $a, $ID, 'zest_fu_tap' ) ), "$a: the recorded try's nonce " . ( in_array( $a, $tap, true ) ? 'opens it' : 'does not open it' ) );
	ok( in_array( $a, $rest, true ) === let_in( request( $a, $ID, 'zest_reach' ) ), "$a: the other nonce " . ( in_array( $a, $rest, true ) ? 'opens it' : 'does not open it' ) );
	ok( let_in( request( $a, $ID ) ), "$a: this app's own nonce opens it" );
}
foreach ( array_merge( $tap, $rest ) as $a ) {
	foreach ( array( 'zest_nonce', in_array( $a, $tap, true ) ? 'zest_fu_tap' : 'zest_reach' ) as $n ) {
		$r = request( $a, $ID + array( 'kind' => 'call' ), $n, RILEY );
		ok( ! $r->ok && 403 === $r->status, "$a: never the shared device ($n)", $r->data );
		$r = request( $a, $ID + array( 'kind' => 'call' ), $n, DEVIN );
		ok( ! $r->ok && 403 === $r->status, "$a: never without the app ($n)", $r->data );
	}
}
$GLOBALS['zdz_test_user_meta'][ CASEY ][ ZDZ_Privacy_View::META ] = 1;
ZDZ_Privacy_View::flush();
if ( ZDZ_Privacy_View::is_on( CASEY ) ) {
	foreach ( array_merge( $tap, $rest ) as $a ) {
		$r = request( $a, $ID + array( 'kind' => 'call' ), in_array( $a, $tap, true ) ? 'zest_fu_tap' : 'zest_reach', CASEY );
		ok( ! $r->ok && 403 === $r->status && 'zdz_privacy_view' === ( $r->data['code'] ?? '' ), "$a: never an account in Privacy View", array( $r->status, $r->data ) );
	}
} else {
	ok( false, 'an account in Privacy View could not be made for this test' );
}
unset( $GLOBALS['zdz_test_user_meta'][ CASEY ] );
$GLOBALS['zdz_test_user_meta'][ CASEY ] = array( 'zdz_user_initials' => 'CC' );
ZDZ_Privacy_View::flush();

echo "what it asks for\n";
foreach ( array( '', '0', '05', '1e3', '-1', ' 1', array( '1' ) ) as $bad ) {
	$r = request( 'zest_reach_open', array( 'id' => $bad, 'kind' => 'call' ) );
	ok( ! $r->ok && 'Which estimate? Reload the list and try again.' === $r->data['message'], 'an id that is not one: ' . json_encode( $bad ), $r->data );
}
$r = request( 'zest_reach_open', $ID + array( 'kind' => 'call' ), 'zest_reach' );
ok( $r->ok && '+15555550142' === $r->data['to'] && ! array_key_exists( 'ok', $r->data ), 'Call them answers with the number', $r->data );
ok( array() === $ai->asked && array() === $net, 'and asks nobody anything' );

echo "from the press to the mailbox\n";
$r = request( 'zest_reach_open', $ID + array( 'kind' => 'email' ), 'zest_reach' );
ok( $r->ok && true === $r->data['send']['ready'] && 'Estimate 1001' === $r->data['subject'], 'a draft, ready to send from their own mailbox', $r->data );
$id   = (string) $r->data['draft_id'];
$mine = array( 'draft_id' => $id, 'subject' => 'Your "estimate"', 'body' => "It's ready.\n\nAlex", 'to' => 'someone@example.net', 'cc' => 'someone@example.net' );

$r = request( 'zest_reach_send', $mine, 'zest_reach', ALEX, 'wp_ajax_zest_fu_answer' );
ok( ! $r->ok && array() === $net && 'draft' === ZEST_Reach::get( (int) $id )['state'], 'inside any other request the Email app refuses it, and the draft is put back', $r->data );
$r = request( 'zest_reach_send', array( 'subject' => array( 'x' ), 'body' => array( 'y' ) ) + $mine );
ok( ! $r->ok && 'Write a subject and a message first.' === $r->data['message'], 'a list where words should be is no words', $r->data );

$r = request( 'zest_reach_send', $mine, 'zest_reach' );
ok( $r->ok && true === $r->data['sent'] && true === $r->data['logged'] && 'Emailed today' === $r->data['follow']['line'], 'it goes, and the estimate says so', $r->data );
$m = $net[0]['message'] ?? array();
ok( 1 === count( $net ) && array( array( 'emailAddress' => array( 'address' => 'morgan@example.com' ) ) ) === ( $m['toRecipients'] ?? null ) && ! isset( $m['ccRecipients'] ), 'one email, to the address on record, whatever the request said', $m );
ok( 'Your "estimate"' === ( $m['subject'] ?? '' ) && ZIB_Compose::text_html( "It's ready.\n\nAlex" ) === ( $m['body']['content'] ?? '' ), 'with the words as typed: no slashes', $m );
$l = end( $box->log );
ok( 'allow' === $l['decision'] && 0 === strpos( (string) $l['reason'], 'new:estimates:' ) && false === strpos( (string) json_encode( $box->log ), 'morgan' ), 'the Email app keeps who sent it from where, and no address', $l );
$r = request( 'zest_reach_send', $mine, 'zest_reach' );
ok( ! $r->ok && ! empty( $r->data['done'] ) && 1 === count( $net ), 'pressed again: it went already', $r->data );

$r = request( 'zest_fu_tap', $ID + array( 'kind' => 'text', 'expect' => ZEST_Followup::token( ZEST_Followup::latest( $est ) ) ), 'zest_fu_tap' );
ok( $r->ok && 'Texted today' === $r->data['follow']['line'], 'and one press records a text', $r->data );

echo "switched off by an administrator\n";
$GLOBALS['zdz_test_options']['zib_write_enabled'] = 'no';
$r = request( 'zest_reach_open', $ID + array( 'kind' => 'email' ), 'zest_reach' );
ok( $r->ok && false === $r->data['send']['ready'] && false !== strpos( $r->data['send']['why'], 'switched off' ), 'sending: the draft is still written, and Send says why not', $r->data['send'] ?? $r->data );
$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
ZEST_Follow_Clock::reset();
$r = request( 'zest_reach_open', $ID + array( 'kind' => 'call' ) );
ok( ! $r->ok && false !== strpos( $r->data['message'], 'switched off' ), 'the lines and the buttons', $r->data );

echo "\n$pass ok, $fail failed\n";
exit( $fail ? 1 : 0 );
