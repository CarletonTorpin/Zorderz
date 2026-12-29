<?php
/**
 * Receipts: a receipt's page and photos as a web server really sends them, headers and all.
 *
 * test-receipts-photo-route.php and test-receipts-privacy-view.php check the decisions. This one starts PHP's own web
 * server on this machine (127.0.0.1 only, a free port, stopped at the end) and asks receipt_template() for real pages:
 *
 *   1. a customer's receipt: its page, its photos through its own link, and the same small answer for every miss;
 *   2. the account in Privacy View: its own test receipt only, through the platform's mask, its photos drawn again;
 *   3. anyone else with a test receipt's link: its recorded photos only, marked TEST;
 *   4. a receipt as a PDF file: after the page's own checks only, never for the account in Privacy View;
 *   5. receipts that came from another site (Company Data): the customer's own link opens, the street never does, and one
 *      that nobody approved or sent stays closed, however old it is.
 *
 * Skipped, with a line saying so, where a local server cannot be started.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
require $root . '/zorderz-apps/apps/jobs/includes/flow/class-zdz-ulid.php';
require __DIR__ . '/support/receipts-test-receipts-env.php';
require __DIR__ . '/support/privacy-view-served.php';
require $root . '/zorderz-apps/apps/receipts/app.php';
$up = zrcpt_test_uploads();
ZRCPT_Test_World::make();

/* one test receipt, made and approved by the account */
$ACC = ZRCPT_Test_World::ACCOUNT;
$r   = ZRCPT_Test_World::ajax( 'zrcpt_pv_generate', array( 'project_id' => ZRCPT_Test_World::TEST, 'install_date' => '2026-03-20', 'units' => '12', 'colour' => '', 'media_ids' => '301,302' ), $ACC );
$pid = (int) ( $r[2]['post_id'] ?? 0 );
check( $pid > 0, 'a test receipt to serve', $r );
// as an older build could have left it: it names a file that is not one of its photos
$html = str_replace( '</body>', '<p><img src="' . ZRCPT_Test_World::SITE . ZRCPT_Test_World::UPLOADS . '/' . ZRCPT_Test_World::file( 'real' ) . '"></p></body>', (string) get_post_meta( $pid, '_receipt_html', true ) );
$tok  = (string) get_post_meta( $pid, '_share_token', true );
ZRCPT_Test_WP::$meta[ $pid ]['_receipt_html']    = $html;
ZRCPT_Test_WP::$meta[ $pid ]['_zrcpt_sanitized'] = ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $html );

$dir    = sys_get_temp_dir() . '/zrcptserved' . bin2hex( random_bytes( 4 ) );
$router = $dir . '/index.php';
mkdir( $dir, 0700, true );
file_put_contents( $dir . '/state.json', '{}' );
file_put_contents( $router, strtr( <<<'ROUTER'
<?php
/* WordPress as it stands when template_redirect runs: who is signed in, the address, and the buffers in front. */
define( 'ZRCPT_TEST_SERVER', true );
$repo = __REPO__;
require $repo . '/tests/unit/receipts-wp-doubles.php';
require $repo . '/zorderz/inc/class-zdz-share-link.php';
require $repo . '/zorderz-apps/apps/jobs/includes/flow/class-zdz-ulid.php';
require $repo . '/tests/unit/support/receipts-test-receipts-env.php';
require $repo . '/zorderz-apps/apps/receipts/app.php';
$s = json_decode( (string) file_get_contents( __DIR__ . '/state.json' ), true );
if ( empty( $s['posts'] ) ) { http_response_code( 204 ); return; }   // the harness asking whether the server is up
ZRCPT_Test_WP::$uploads = $s['uploads'];
ZRCPT_Test_World::make();
ZRCPT_Test_WP::$posts      = array_map( static function ( $p ) { return new WP_Post( $p ); }, $s['posts'] );
ZRCPT_Test_WP::$meta       = $s['meta'];
ZRCPT_Test_WP::$transients = $s['transients'];
if ( isset( $s['mode'] ) ) { ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = $s['mode']; }
ZRCPT_Test_World::as_user( (int) $s['user'] );
$path = (string) parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$GLOBALS['zrcpt_test_vars']['zrcpt_receipt_path'] = preg_match( '#^/receipt/([^/]+)/?$#', $path, $m ) ? rawurldecode( $m[1] ) : '';
if ( ZDZ_Privacy_View::is_on() && empty( $s['no_mask'] ) ) {
	ob_start( array( 'ZDZ_Privacy_View', 'filter_output' ) );
	echo 'EARLIER-IN-THE-MASK';
}
ob_start();
echo 'WRITTEN-ABOVE-IT';
ZRCPT_Receipt::get_instance()->receipt_template();
echo 'NOT-A-RECEIPT';
ROUTER
	, array( '__REPO__' => var_export( $root, true ) ) ) );

$server = ZDZ_Test_Kpv_Server::start( $router );
register_shutdown_function( static function () use ( &$server, $dir ) {
	if ( $server ) { $server->stop(); }
	ZDZ_Test_Kpv_Server::remove_tree( $dir );
} );
if ( null === $server ) {
	echo "SKIPPED: PHP's own web server could not be started on 127.0.0.1 here, so nothing was served.\n";
	finish();
}
/** One real request: { status, text, head: name => value }. */
$ask = static function ( string $uri, int $uid = 0, array $more = array(), string $method = 'GET' ) use ( $server, $dir, $up ) {
	file_put_contents( $dir . '/state.json', json_encode( $more + array( 'user' => $uid, 'uploads' => $up, 'posts' => array_map( 'get_object_vars', ZRCPT_Test_WP::$posts ), 'meta' => ZRCPT_Test_WP::$meta, 'transients' => array() ) ) );
	$r    = $server->send( $method, $uri );
	$head = array();
	foreach ( explode( "\r\n", (string) ( $r['head'] ?? '' ) ) as $line ) {
		if ( false !== strpos( $line, ': ' ) ) {
			list( $k, $v )            = explode( ': ', $line, 2 );
			$head[ strtolower( $k ) ] = $v;
		}
	}
	return array( 'status' => (int) ( $r['status'] ?? 0 ), 'text' => (string) ( $r['text'] ?? '' ), 'head' => $head );
};
$key  = static function ( string $k, int $post ) { return ZRCPT_Photo_Route::id_for( ZRCPT_Test_World::file( $k ), ZRCPT_Receipt::photo_key( $post ) ); };
$REAL = '/receipt/amber-river-stone-lake/';
$TEST = "/receipt/$tok/";
$ADM  = ZRCPT_Test_World::ADMIN;

/* 1. a customer's receipt */
$r = $ask( $REAL );
check( 200 === $r['status'] && false !== strpos( $r['text'], 'A customer' ) && false !== strpos( $r['text'], $REAL . '?photo=' . $key( 'real', 101 ) ) && false === strpos( $r['text'], '/wp-content/uploads/' ), 'a customer: the page, its photo through its own link', $r['status'] );
check( false === strpos( $r['text'], 'WRITTEN-ABOVE-IT' ) && 0 === strpos( $r['head']['content-type'], 'text/html' ) && false !== strpos( $r['head']['content-security-policy'], "default-src 'none'" ) && false !== strpos( $r['head']['x-robots-tag'], 'noindex' ) && 'no-referrer' === $r['head']['referrer-policy'] && false !== strpos( $r['head']['cache-control'], 'no-store' ), 'nothing in front of it, and the page\'s own headers', $r['head'] );
$photo = $REAL . '?photo=' . $key( 'real', 101 );
$r     = $ask( $photo );
check( 200 === $r['status'] && 'BYTES-real' === $r['text'] && 'image/jpeg' === $r['head']['content-type'] && '10' === $r['head']['content-length'], 'its photo: the file\'s own bytes', $r );
check( 'private, max-age=86400' === $r['head']['cache-control'] && 'nosniff' === $r['head']['x-content-type-options'] && false !== strpos( $r['head']['x-robots-tag'], 'noindex' ) && 'inline; filename="photo.jpg"' === $r['head']['content-disposition'] && ! isset( $r['head']['set-cookie'] ), 'kept a day by the browser only, never sniffed or indexed, and the stored name is not shown', $r['head'] );
$h = $ask( $photo, 0, array(), 'HEAD' );
check( 200 === $h['status'] && '' === $h['text'] && '10' === $h['head']['content-length'], 'HEAD: the headers only', $h );
$miss = $ask( $REAL . '?photo=0123456789abcdef' );
check( 404 === $miss['status'] && 'Not found.' === $miss['text'] && 0 === strpos( $miss['head']['content-type'], 'text/plain' ) && false !== strpos( $miss['head']['cache-control'], 'no-store' ), 'another id: a small 404', $miss );
foreach ( array( '/receipt/wrong-river-stone-lake/?photo=' . $key( 'real', 101 ), $REAL . '?photo=x', $REAL . '?photo[]=x', $REAL . '?photo=' . $key( 'one', 101 ) ) as $u ) {
	$x = $ask( $u );
	check( array( $miss['status'], $miss['text'] ) === array( $x['status'], $x['text'] ), "the same answer: $u", $x );
}
$full = array( 'transients' => array( 'zdz_share_rl_' . md5( 'receipt|127.0.0.1' ) => 30 ) );
$x    = $ask( $REAL . '?photo=0123456789abcdef', 0, $full );
check( 429 === $x['status'] && '60' === $x['head']['retry-after'] && 200 === $ask( $photo, 0, $full )['status'] && 429 === $ask( $REAL, 0, $full )['status'], 'over the limit: a miss and a page wait a minute, a photo of the page is still shown', $x );

/* 2. the account in Privacy View */
$r = $ask( $TEST, $ACC );
check( 200 === $r['status'] && 0 === strpos( $r['text'], 'MASKED:' ) && false === strpos( $r['text'], 'WRITTEN-ABOVE-IT' ) && false === strpos( $r['text'], 'EARLIER-IN-THE-MASK' ), 'the account, its own test receipt: the page passes the platform\'s mask, and nothing else is in it', array( $r['status'], substr( $r['text'], 0, 80 ) ) );
check( false !== strpos( $r['text'], $TEST . '?photo=' . $key( 'one', $pid ) ) && false === strpos( $r['text'], '/wp-content/uploads/' ) && false !== strpos( $r['text'], '/gone.svg' ) && false !== strpos( $r['text'], 'TEST RECEIPT' ), 'its photos through its link, no other file, and it says TEST' );
$r = $ask( $TEST, $ACC, array( 'no_mask' => true ) );
check( 404 === $r['status'] && 'Not found.' === $r['text'], 'with no mask in front of the page: nothing of it is sent', $r );
$r = $ask( $TEST . '?photo=' . $key( 'one', $pid ), $ACC );
check( 200 === $r['status'] && 'REDRAWN:' . ZRCPT_Test_World::$files['one'] === $r['text'] && 'image/jpeg' === $r['head']['content-type'] && false !== strpos( $r['head']['cache-control'], 'no-store' ) && 'inline; filename="photo.jpg"' === $r['head']['content-disposition'], 'its photo: drawn again from its pixels, never the file, never kept', $r );
$real_test = $TEST . '?photo=' . $key( 'real', $pid );
foreach ( array( 'a file its page named that is not its photo' => $real_test, 'a real receipt' => $REAL, 'a photo of a real receipt' => $photo, 'a link that is none' => '/receipt/wrong-river-stone-lake/' ) as $what => $u ) {
	$x = $ask( $u, $ACC );
	check( 404 === $x['status'] && false === strpos( $x['text'], 'BYTES' ) && false === strpos( $x['text'], 'A customer' ) && false === strpos( $x['text'], 'REDRAWN' ), "the account, $what: 404", $x );
}
check( 404 === $ask( $TEST, $ACC, array( 'mode' => 'off' ) )['status'] && 404 === $ask( $TEST . '?photo=' . $key( 'one', $pid ), $ACC, array( 'mode' => 'off' ) )['status'], 'closed again: its page and photos are gone' );
check( 404 === $ask( $TEST, ZRCPT_Test_World::OTHER )['status'], 'another account in Privacy View: 404' );

/* 3. anyone else with a test receipt's link */
$r = $ask( $TEST, $ADM );
check( 200 === $r['status'] && false === strpos( $r['text'], 'MASKED:' ) && false !== strpos( $r['text'], $TEST . '?photo=' . $key( 'one', $pid ) ) && false === strpos( $r['text'], ZRCPT_Test_World::$files['real'] ) && false !== strpos( $r['text'], 'TEST RECEIPT' ), 'its administrator: the page with its recorded photos only, marked TEST', $r['status'] );
check( 'BYTES-one' === $ask( $TEST . '?photo=' . $key( 'one', $pid ), $ADM )['text'] && 404 === $ask( $real_test, $ADM )['status'], 'and its photo, but never the other file its page named' );
check( 404 === $ask( $TEST )['status'], 'the public, before it is approved: 404' );
ZRCPT_Test_WP::$meta[ $pid ]['_approved_at'] = '2026-03-21 10:00:00';
$r = $ask( $TEST );
check( 200 === $r['status'] && false !== strpos( $r['text'], 'TEST RECEIPT' ), 'and after: it says TEST' );

/* 4. the PDF file */
$r = $ask( $REAL . '?download=pdf' );
check( 200 === $r['status'] && 0 === strpos( $r['text'], '%PDF-1.4' ) && 'application/pdf' === $r['head']['content-type'] && 1 === preg_match( '/^attachment; filename="[a-z0-9-]+\.pdf"$/', $r['head']['content-disposition'] ) && false !== strpos( $r['head']['cache-control'], 'no-store' ) && false !== strpos( $r['head']['x-robots-tag'], 'noindex' ), 'a customer\'s receipt as a file, not indexed and not cached', array( $r['status'], $r['head'], substr( $r['text'], 0, 200 ) ) );
check( false !== strpos( $r['text'], 'A customer' ) && false === strpos( $r['text'], 'WRITTEN-ABOVE-IT' ) && false !== strpos( $ask( $REAL )['text'], $REAL . '?download=pdf' ), 'it says what the page says, and the page offers it' );
foreach ( array( 'a wrong link' => array( '/receipt/wrong-river-stone-lake/?download=pdf', 0 ), 'the account, a real receipt' => array( $REAL . '?download=pdf', $ACC ), 'the account, its own test receipt' => array( $TEST . '?download=pdf', $ACC ) ) as $what => $u ) {
	$x = $ask( $u[0], $u[1] );
	check( 404 === $x['status'] && false === strpos( $x['text'], '%PDF' ), "$what: no file", array( $x['status'], substr( $x['text'], 0, 80 ) ) );
}
check( 429 === $ask( $REAL . '?download=pdf', 0, $full )['status'], 'over the limit: no file' );
$r = $ask( $TEST . '?download=pdf', $ADM );
check( 200 === $r['status'] && false !== strpos( $r['text'], 'TEST RECEIPT' ) && 1 === preg_match( '/filename="[a-z0-9-]*test-receipt-' . $pid . '\.pdf"/', $r['head']['content-disposition'] ), 'a test receipt\'s file says TEST, and its name has no street', array( $r['status'], $r['head'] ) );
ZRCPT_Test_WP::$meta[ $pid ]['_approved_at'] = '';
check( 404 === $ask( $TEST . '?download=pdf' )['status'], 'one nobody approved has no file for the public' );
ZRCPT_Test_WP::$meta[ $pid ]['_approved_at'] = '2026-03-21 10:00:00';

/* 5. receipts that came from another site: made long before this site knew the approval rule (2026-01-01 here) */
$page  = (string) get_post_meta( 101, '_receipt_html', true );
$moved = static function ( int $id, string $token, array $meta, string $changed = '2025-05-01 10:00:00' ) use ( $page ) {
	ZRCPT_Test_WP::post( $id, $meta + array( '_receipt_html' => $page, '_share_token' => $token, '_zrcpt_sanitized' => ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $page ) ), array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_name' => '12-sample-lane-' . $id, 'post_date_gmt' => '2025-05-01 10:00:00', 'post_modified_gmt' => $changed ) );
};
$moved( 701, 'cedar-river-stone-lake', array( '_approval_rule_since' => 'approval', '_approved_at' => '2025-05-02 10:00:00' ) );
$moved( 702, 'birch-river-stone-lake', array( '_approval_rule_since' => 'approval' ) );
$moved( 703, 'maple-river-stone-lake', array( '_approval_rule_since' => '2025-06-01 10:00:00' ) );
$moved( 704, 'olive-river-stone-lake', array( '_approval_rule_since' => '2025-06-01 10:00:00' ), '2025-07-01 10:00:00' );
$moved( 705, 'elder-river-stone-lake', array() );
$is = static function ( string $path, int $uid = 0 ) use ( $ask ) { return $ask( "/receipt/$path/", $uid )['status']; };
check( 200 === $is( 'cedar-river-stone-lake' ), 'the link of an approved receipt opens after the move' );
check( 404 === $is( 'birch-river-stone-lake' ) && 200 === $is( 'birch-river-stone-lake', ZRCPT_Test_World::STAFF ), 'one nobody approved stays closed to the public, and its link shows it to somebody with Receipts' );
check( 200 === $is( 'maple-river-stone-lake' ), 'one whose link was shared before there was a rule, there, still opens' );
check( 404 === $is( 'olive-river-stone-lake' ), 'made again after the rule began there: closed until it is approved' );
check( 200 === $is( 'elder-river-stone-lake' ), 'and this site\'s own, from before its own rule, are as they were' );
$streets = array();
foreach ( array( 701, 702, 703, 704, 705 ) as $id ) {
	$streets[] = $is( '12-sample-lane-' . $id );
}
check( array( 404 ) === array_values( array_unique( $streets ) ), 'no street opens any of them', $streets );

/* the server's own log: nothing went wrong on the way */
$bad = array_values( array_filter( $server->log_lines(), static function ( $l ) { return 1 === preg_match( '/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $l ); } ) );
check( array() === $bad, 'no PHP warning on any of these', array_slice( $bad, 0, 5 ) );
finish();
