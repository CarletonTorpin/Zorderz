<?php
/**
 * The whole request of an account whose chat is totals only, as the chat page sends it: admin-ajax zana_send_message and
 * zana_load_session through ZANA_Ajax, with the kernel's output filter around what is printed.
 *
 *   - the page gets Charts' answer with its figures readable, once more when the chat is opened again; every other number
 *     in the reply is still coded: it is masked once, by the filter, which asks the lane for the figures;
 *   - where that filter is not running the reply masks itself; when it cannot, it is refused, never sent as it is;
 *   - a file sent along is refused and Charts is not asked; what the turn refuses, the page is told in words;
 *   - an account in Privacy View without the level is answered by the chat's own turn, masked as before.
 *
 * The kernel is a stand-in that codes every number of three digits or more, except the ones the lane names for that very
 * text.
 *
 * Run: php tests/unit/test-chat-agg-served.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
error_reporting( E_ALL & ~E_DEPRECATED );

final class ZDZ_Privacy_View {
	public static $on     = array( 8 => true, 9 => true );
	public static $level  = array( 9 => 'aggregate' );
	public static $broken = false;
	public static $passes = 0;      // how often this request's reply was masked
	public static $asked  = 0;      // how often the lane was asked for its figures
	public static function is_on( $uid = null ) { return ! empty( self::$on[ (int) $uid ] ); }
	public static function level( $uid = null ) { return self::is_on( $uid ) ? ( self::$level[ (int) $uid ] ?? '' ) : ''; }
	public static function chat_aggregate( $uid = 0 ) { return 'aggregate' === self::level( $uid ); }
	public static function mask_json_text( $json ) {
		self::$passes++;
		if ( self::$broken ) {
			return null;
		}
		$figs = array();
		if ( 0 === self::$asked ) {
			self::$asked++;
			foreach ( ZANA_Agg_Lane::chat_figures( get_current_user_id(), $_REQUEST['action'] ) as $e ) {
				$figs[ $e['text'] ] = $e['numbers'];
			}
		}
		$d = json_decode( (string) $json, true );
		if ( ! is_array( $d ) ) {
			return null;
		}
		array_walk_recursive( $d, function ( &$v ) use ( $figs ) {
			if ( is_string( $v ) ) {
				$keep = $figs[ $v ] ?? array();
				$v    = preg_replace_callback( '/\p{Sc}?\d[\d,.]*\d/u', function ( $m ) use ( $keep ) {
					return in_array( $m[0], $keep, true ) || strlen( preg_replace( '/\D/', '', $m[0] ) ) < 3 ? $m[0] : '[code]';
				}, $v );
			}
		} );
		return json_encode( $d );
	}
	public static function filter_output( $buffer, $phase = null ) {
		$out = self::mask_json_text( $buffer );
		return null === $out ? '{"success":false,"data":{"message":"refused by the filter"}}' : $out;
	}
}
final class ZANA_REST {
	public static function can_access(): bool { return get_current_user_id() > 0; }
}
final class ZDZ_Test_Served_End extends Exception {}
function check_ajax_referer( $a, $k = '' ) { return 1; }
function status_header( $s ) {}
function wp_die( ...$a ) { throw new ZDZ_Test_Served_End( '' ); }

require dirname( __DIR__ ) . '/bootstrap-unit.php';
require __DIR__ . '/support/agg-lane-doubles.php';
require ZANA_DIR . 'includes/class-zana-ajax.php';

$pass = 0;
$fail = 0;
function ok( $c, $w, $d = null ) {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		return;
	}
	$fail++;
	echo "  FAIL  $w" . ( null !== $d ? ' -- ' . substr( (string) json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 900 ) : '' ) . "\n";
}

/** One request: what the browser gets, decoded. $filter: is the kernel's output filter around it? */
function served( array $post, array $files = array(), bool $filter = true ) {
	$_POST    = $post + array( 'nonce' => 'n' );
	$_REQUEST = $_POST;
	$_FILES   = $files;
	ZDZ_Privacy_View::$passes = 0;
	ZDZ_Privacy_View::$asked  = 0;
	Zdz_Test_Agg::set( array( 'carried' => array(), 'carried_uid' => 0 ) );
	Zdz_Test_Agg_Door::$asked = array();
	ob_start();
	if ( $filter ) {
		ob_start( array( 'ZDZ_Privacy_View', 'filter_output' ) );
	}
	try {
		call_user_func( array( 'ZANA_Ajax', 'ajax_' . substr( $post['action'], 5 ) ) );
	} catch ( ZDZ_Test_Served_End $e ) {
		unset( $e );
	}
	if ( $filter ) {
		ob_end_flush();
	}
	return json_decode( (string) ob_get_clean(), true );
}

$GLOBALS['wpdb'] = new Zdz_Test_Agg_DB();
Zdz_Test_Agg::up();
Zdz_Test_Agg::set( array( 'kernel' => 'ZDZ_Privacy_View' ) );
$NO = ZANA_Agg_Lane::REFUSAL;

Zdz_Test_Agg_Door::$next = array( 200, Zdz_Test_Agg::body() );
$r = served( array( 'action' => 'zana_send_message', 'message' => 'How many jobs in 10001?', 'session_id' => '0' ) );
ok( true === $r['success'] && false !== strpos( $r['data']['answer'], '**120**' ) && false !== strpos( $r['data']['answer'], '$98,765.50' ), 'the figures reach the page as they are written', $r );
ok( array( array( 9, 'How many jobs in 10001?', 'chat' ) ) === Zdz_Test_Agg_Door::$asked, 'Charts was asked, once, with the message alone', Zdz_Test_Agg_Door::$asked );
ok( 1 === ZDZ_Privacy_View::$passes && 1 === ZDZ_Privacy_View::$asked, 'the reply was masked once: a second pass would code the figures', array( ZDZ_Privacy_View::$passes, ZDZ_Privacy_View::$asked ) );
$sid = (int) $r['data']['session_id'];

$r = served( array( 'action' => 'zana_load_session', 'session_id' => (string) $sid ) );
$m = array_column( $r['data']['messages'], 'body' );
ok( 2 === count( $m ) && 'How many jobs in [code]?' === $m[0], 'opened again: what the account typed is coded like any text', $m );
ok( false !== strpos( $m[1], '**120**' ) && false !== strpos( $m[1], '$98,765.50' ), '... and its answer keeps its figures', $m );
ok( 1 === ZDZ_Privacy_View::$passes, '... in one pass' );

$r = served( array( 'action' => 'zana_send_message', 'message' => 'How many jobs?', 'session_id' => (string) $sid ), array(), false );
ok( true === $r['success'] && 1 === ZDZ_Privacy_View::$passes && false !== strpos( $r['data']['answer'], '**120**' ), 'no filter around it: the reply masks itself, once, and keeps the figures too', $r );
ZDZ_Privacy_View::$broken = true;
$r = served( array( 'action' => 'zana_send_message', 'message' => 'How many jobs?', 'session_id' => (string) $sid ), array(), false );
ok( false === $r['success'] && false === strpos( json_encode( $r ), '120' ), '... and is refused when it cannot', $r );
$r = served( array( 'action' => 'zana_send_message', 'message' => 'How many jobs?', 'session_id' => (string) $sid ) );
ok( array( 'success' => false, 'data' => array( 'message' => 'refused by the filter' ) ) === $r, 'a filter that cannot mask it refuses it', $r );
ZDZ_Privacy_View::$broken = false;

$r = served( array( 'action' => 'zana_send_message', 'message' => 'What is in this?', 'session_id' => (string) $sid ), array( 'file' => array( 'name' => 'a.pdf', 'tmp_name' => '/x', 'size' => 1, 'error' => 0 ) ) );
ok( $NO === $r['data']['answer'] && array() === Zdz_Test_Agg_Door::$asked, 'a file sent along is refused, and Charts is not asked', $r );
Zdz_Test_Agg_Door::$next = array( 403, array( 'status' => 'not_available', 'message' => $NO ) );
$r = served( array( 'action' => 'zana_send_message', 'message' => 'Who are our customers?', 'session_id' => (string) $sid ) );
ok( true === $r['success'] && $NO === $r['data']['answer'] && 'refuse' === $r['data']['verdict'], 'what Charts refuses is the one refusal', $r );
$r = served( array( 'action' => 'zana_send_message', 'message' => '  ', 'session_id' => '0' ) );
ok( false === $r['success'] && 'Empty message.' === $r['data']['message'], 'what is not sent is said in words, where the page reads them', $r );

// an account in Privacy View without the level: the chat's own turn (here one it does not take, so no more of the chat is needed)
$GLOBALS['zdz_test_current_user'] = 8;
$r = served( array( 'action' => 'zana_send_message', 'message' => '  ', 'session_id' => '0' ), array( 'file' => array( 'name' => 'a.pdf', 'tmp_name' => '/x', 'size' => 1, 'error' => 0 ) ) );
ok( array() === Zdz_Test_Agg_Door::$asked && 2 === ZDZ_Privacy_View::$passes, 'without the level: the chat\'s own turn, and the reply masks itself before the filter does, as before', array( $r, ZDZ_Privacy_View::$passes ) );
ok( false === $r['success'] && 'Empty message.' === $r['data']['message'] && $r['data']['message'] === $r['data']['error'], 'a turn that was refused says why', $r );
$GLOBALS['zdz_test_current_user'] = 1;
$r = served( array( 'action' => 'zana_load_session', 'session_id' => (string) $sid ) );
ok( array( 'success' => false, 'data' => array( 'message' => 'No such conversation.' ) ) === $r, 'and nobody else opens its chat', $r );

echo $fail ? "\n$pass passed, $fail failed\n" : "All $pass checks of a served totals-only chat passed.\n";
exit( $fail ? 1 : 0 );
