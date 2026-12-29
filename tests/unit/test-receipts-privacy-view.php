<?php
/**
 * Receipts: the test receipts an account in Privacy View may make (ZRCPT_Privacy_View), and its own lock.
 *
 *   1. closed by default, and what it tells the platform when it is open;
 *   2. the lock: nothing else of Receipts, however a request is spelled; anyone else is left alone;
 *   3. who may run each of the seven;
 *   4. test Projects (their ids are text) and their own photos;
 *   5. a test receipt: made like a real one, kept apart from every real one, nothing sent anywhere;
 *   6. Review & Approve, and Send to its administrator only;
 *   7. lists, removing, and the day's limits;
 *   8. what the account is sent: no file address, no inline picture, in any spelling.
 *
 * Its page and photos as a web server sends them: test-receipts-served.php. Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
require $root . '/zorderz-apps/apps/jobs/includes/flow/class-zdz-ulid.php';
require __DIR__ . '/support/receipts-test-receipts-env.php';
require $root . '/zorderz-apps/apps/receipts/app.php';
zrcpt_test_uploads();
ZRCPT_Test_World::make();

$R   = ZRCPT_Receipt::get_instance();
$PV  = 'ZRCPT_Privacy_View';
$ACC = ZRCPT_Test_World::ACCOUNT;
$ADM = ZRCPT_Test_World::ADMIN;
$STF = ZRCPT_Test_World::STAFF;
$TP  = ZRCPT_Test_World::TEST;
$RP  = ZRCPT_Test_World::REAL;
$DB  = $GLOBALS['wpdb'];
$ajax = array( 'ZRCPT_Test_World', 'ajax' );
$said = array( 'ZRCPT_Test_World', 'said' );
$as   = array( 'ZRCPT_Test_World', 'as_user' );
$SEVEN = array( 'zrcpt_pv_list', 'zrcpt_pv_new', 'zrcpt_pv_generate', 'zrcpt_pv_detail', 'zrcpt_pv_approve', 'zrcpt_pv_send', 'zrcpt_pv_remove' );
$URL  = ZRCPT_Test_World::SITE . ZRCPT_Test_World::UPLOADS . '/';
$CDN  = ZRCPT_Test_World::CDN . ZRCPT_Test_World::UPLOADS . '/';
$one  = ZRCPT_Test_World::file( 'one' );
$two  = ZRCPT_Test_World::file( 'two' );

/* 1. the switch, and the platform's lists */
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'off';
$lists = static function () {
	return array(
		apply_filters( 'zdz_privacy_view_allowed_apps', array( 'x' ), 41 ), apply_filters( 'zdz_privacy_view_allowed_ajax', array( 'x' ) ), apply_filters( 'zdz_privacy_view_ajax_keys', array( 'x' => array() ) ),
		apply_filters( 'zdz_privacy_view_app_only', array( 'x' ) ), apply_filters( 'zdz_privacy_view_net_actions', array( 'x' ) ), apply_filters( 'zdz_privacy_view_app_phrases', array( 'x' ) ), apply_filters( 'zdz_privacy_view_front_pages', array( 'x' ) ),
	);
};
check( array( array( 'x' ), array( 'x' ), array( 'x' => array() ), array( 'x' ), array( 'x' ), array( 'x' ), array( 'x' ) ) === $lists(), 'off (the default): the platform\'s lists come back unchanged' );
unset( ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] );
check( false === ZRCPT_Privacy_View::open(), 'never chosen: closed' );
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = '1';
check( false === ZRCPT_Privacy_View::open(), 'an unknown value: closed' );
$links = apply_filters( 'zdz_privacy_view_secret_links', array() );
check( 1 === count( $links ) && 'receipt' === $links[0]['path'] && 'zrcpt_receipt_path' === $links[0]['query'] && 'words' === $links[0]['key'] && 4 === $links[0]['whole'] && 1000 <= count( ( $links[0]['words'] )() ), 'a receipt\'s link is named as a secret one, open or closed, with its word list' );
foreach ( $SEVEN as $a ) {
	$r = $ajax( $a, array(), $ACC );
	check( 'lock' === $r[0] && false === $r[1], "closed: $a is refused to the account", $r );
}
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'test';
$l = $lists();
check( array( 'x', 'receipts' ) === $l[0] && array( 'x', 'receipts' ) === $l[3], 'open: its app, on the account\'s list and closed to the registry\'s verbs' );
check( array_merge( array( 'x' ), $SEVEN ) === $l[1] && $SEVEN === array_keys( array_diff_key( $l[2], array( 'x' => 1 ) ) ), 'exactly the seven requests' );
check( array( 'project_id', 'install_date', 'units', 'colour', 'material', 'media_ids' ) === $l[2]['zrcpt_pv_generate'] && array() === $l[2]['zrcpt_pv_list'] && array( 'post_id', 'confirm', 'html_hash' ) === $l[2]['zrcpt_pv_approve'], 'each with exactly its fields' );
check( array( 'skip' => array( 'display_html' ) ) === ( $l[4]['zrcpt_pv_detail'] ?? null ) && in_array( 'zrcpt_pv_list', $l[4], true ), 'the second reader reads every reply but a whole page' );
foreach ( $l[5] as $p ) {
	check( 'x' === $p || ( strlen( $p ) <= 60 && 1 === preg_match( "/\A[A-Za-z][A-Za-z ,.'&\/()\-]* [A-Za-z ,.'&\/()\-]+\z/", $p ) ), "a phrase the platform takes: $p" );
}
$row = $l[6][1];
check( 1 === preg_match( $row['path'], '/receipt/amber-river-stone-lake/', $m ) && 'amber-river-stone-lake' === $m[1] && ! preg_match( $row['path'], '/receipt/12-example-lane/' ) && ! preg_match( $row['path'], '/x/receipt/amber-river-stone-lake/' ) && true === $row['one'] && array( 'photo' => '/\A[a-f0-9]{16}\z/' ) === $row['keys'], 'one page of the site: a receipt by its words, and one photo of it' );

/* 2. the lock */
foreach ( array( 'zrcpt_generate', 'zrcpt_receipt_detail', 'zrcpt_send_receipt', 'zrcpt_match_media', 'zrcpt_widget_stats', 'zrcpt_smart_lookup', 'zrcpt_upload_photo', 'zrcpt_wh_file', 'ZRCPT_GENERATE' ) as $a ) {
	$r = $ajax( $a, array( 'post_id' => '101' ), $ACC );
	check( 'lock' === $r[0] && false === $r[1] && $PV::refused() === $r[2], "the account: $a is refused by Receipts' own lock", $r );
}
check( 'handler' === $ajax( 'zrcpt_pv_list', array(), $ACC )[0], 'the account: its own list passes the lock' );
check( 'none' === $ajax( 'zrcpt_generate', array(), $ADM )[0], 'anyone else: the lock leaves every request alone' );
check( 'none' === $ajax( 'zdz_other', array(), $ACC )[0], 'the account, another app\'s request: not Receipts\' to refuse' );
foreach ( array(
	'a menu search naming the receipts' => array( 'menu-quick-search', array( 'type' => 'quick-search-posttype-zrcpt_receipt', 'q' => 'a' ) ),
	'a menu search of anything'         => array( 'menu-quick-search', array( 'q' => 'a' ) ),
	'the Customizer\'s menu items'      => array( 'load-available-menu-items-customizer', array() ),
	'a save of the Customizer'          => array( 'customize_save', array() ),
	'a nested field naming the test type' => array( 'zdz_other', array( 'a' => array( 'b' => array( 'type' => 'zrcpt_receipt_test' ) ) ) ),
	'a key naming the type'             => array( 'zdz_other', array( 'zrcpt_receipt' => '1' ) ),
) as $what => $x ) {
	check( 'lock' === $ajax( $x[0], $x[1], $ACC )[0], "the account: $what is refused" );
	check( 'lock' !== $ajax( $x[0], $x[1], $ADM )[0], "its administrator: $what is as before" );
}
$admin = static function ( array $get, array $post, int $uid, string $file = 'admin.php', string $page = '' ) use ( $as ) {
	$as( $uid );
	$_GET               = wp_slash( $get );
	$_POST              = wp_slash( $post );
	$_REQUEST           = $_GET + $_POST;
	$GLOBALS['pagenow'] = $file;
	if ( '' !== $page ) { $GLOBALS['plugin_page'] = $page; }
	$r = ZRCPT_Test_WP::run( array( 'ZRCPT_Privacy_View', 'guard' ) );
	unset( $GLOBALS['pagenow'], $GLOBALS['plugin_page'] );
	$_GET = $_POST = $_REQUEST = array();
	return 'die' === $r[0];
};
foreach ( array(
	'the settings page'                   => array( array( 'page' => 'zrcpt-settings' ), array() ),
	'Manage Receipts'                     => array( array( 'page' => 'zorderz-manage' ), array() ),
	'the generator page, slashes doubled' => array( array( 'page' => '//zrcpt-dashboard' ), array() ),
	'the page with ".php" inside its name' => array( array( 'page' => 'zrcpt-dash.phpboard' ), array() ),
	'an admin-post action'                => array( array( 'action' => 'zrcpt_admin_trash_receipt' ), array(), 'admin-post.php' ),
	'the same with a tag in it'           => array( array(), array( 'action' => "zrcpt<b></b>_regenerate_link" ), 'admin-post.php' ),
	'the list of receipts'                => array( array( 'post_type' => 'zrcpt_receipt' ), array(), 'edit.php' ),
	'the list of test receipts'           => array( array( 'post_type' => 'zrcpt_receipt_test' ), array(), 'edit.php' ),
	'a receipt in the editor'             => array( array( 'post' => '101', 'action' => 'edit' ), array(), 'post.php' ),
	'the editor, another post in the POST' => array( array( 'post' => '101' ), array( 'post_ID' => '77' ), 'post.php' ),
	'a bulk action on receipts'           => array( array( 'post' => array( '77', '101' ), 'action2' => 'trash' ), array(), 'edit.php' ),
	'a menu item by a receipt\'s id'      => array( array(), array( 'menu-item' => array( array( 'menu-item-object-id' => '101' ) ) ), 'nav-menus-save.php' ),
	'a page put under a receipt'          => array( array(), array( 'parent_id' => '101' ), 'post.php' ),
	'the settings form'                   => array( array(), array( 'option_page' => 'zrcpt' ), 'elsewhere.php' ),
	'the export'                          => array( array( 'download' => '1', 'content' => 'anything' ), array(), 'export.php' ),
	'every option'                        => array( array(), array(), 'options.php' ),
	'the menus'                           => array( array(), array(), 'nav-menus.php' ),
	'the Customizer'                      => array( array(), array(), 'customize.php' ),
) as $what => $x ) {
	check( true === $admin( $x[0], $x[1], $ACC, $x[2] ?? 'admin.php' ), "wp-admin, the account: $what is refused" );
	check( false === $admin( $x[0], $x[1], $ADM, $x[2] ?? 'admin.php' ), "wp-admin, its administrator: $what is as before" );
}
check( $admin( array(), array(), $ACC, 'admin.php', 'zrcpt-dashboard' ), 'the page WordPress routes by is refused too' );
check( ! $admin( array( 'page' => 'other-page' ), array(), $ACC ) && ! $admin( array( 'post' => '77' ), array(), $ACC, 'post.php' ), 'a screen that is not Receipts\' is not its to refuse' );
check( $admin( array( 'post' => range( 1000, 1200 ) ), array(), $ACC, 'edit.php' ), 'more than 200 posts at once: refused' );
$as( $ACC );
check( array( 'do_not_allow' ) === $PV::no_post_caps( array( 'edit_pages' ), 'edit_post', $ACC, array( 101 ) ) && array( 'do_not_allow' ) === $PV::no_post_caps( array( 'delete_pages' ), 'delete_post', $ACC, array( get_post( 101 ) ) ), 'WordPress\'s "may edit or delete this receipt?" says no for the account' );
check( array( 'edit_pages' ) === $PV::no_post_caps( array( 'edit_pages' ), 'edit_post', $ADM, array( 101 ) ) && array( 'edit_posts' ) === $PV::no_post_caps( array( 'edit_posts' ), 'edit_post', $ACC, array( 77 ) ) && array( 'manage_options' ) === $PV::no_post_caps( array( 'manage_options' ), 'manage_options', $ACC, array() ), 'and nothing else is touched' );
check( 'die' === ZRCPT_Test_WP::run( array( $PV, 'no_export' ) )[0], 'the export itself is refused to the account' );
foreach ( ZRCPT_Privacy_View::KEPT_OPTIONS as $o ) {
	check( 'old' === apply_filters( 'pre_update_option_' . $o, 'new', 'old' ), "the account never changes $o" );
}
check( 0 === apply_filters( 'wp_insert_post_parent', 101, 5 ) && 77 === apply_filters( 'wp_insert_post_parent', 77, 5 ), 'the account never makes a receipt a page\'s parent' );
$GLOBALS['zrcpt_test_menus'] = array();
$R->add_admin_menu();
check( array() === $GLOBALS['zrcpt_test_menus'], 'no page of Receipts is registered for the account' );
check( '' === $R->render_shortcode( array() ), 'and the generator\'s shortcode prints nothing for it' );
$plain = 'https://app.example.com/?post_type=zrcpt_receipt&p=101';
check( $plain === $R->filter_receipt_permalink( $plain, get_post( 101 ) ), 'the account is not handed a real receipt\'s link' );
$rest = static function ( string $route, array $args ) {
	return new class( $route, $args ) {
		private $r; private $a;
		public function __construct( $r, $a ) { $this->r = $r; $this->a = $a; }
		public function get_route() { return $this->r; }
		public function get_params() { return $this->a; }
	};
};
check( is_wp_error( $PV::no_rest( null, null, $rest( '/wp/v2/menu-items', array() ) ) ) && is_wp_error( $PV::no_rest( null, null, $rest( '/wp/v2/search', array( 'subtype' => 'zrcpt_receipt' ) ) ) ) && is_wp_error( $PV::no_rest( null, null, $rest( '/wp/v2/pages', array( 'parent' => 101 ) ) ) ) && null === $PV::no_rest( null, null, $rest( '/wp/v2/pages', array( 'parent' => 77 ) ) ), 'REST: menu items, a receipt type and a receipt as a parent are refused; the rest is not Receipts\' to say' );
$_GET = array( 'customize_changeset_uuid' => 'x' );
check( 'die' === ZRCPT_Test_WP::run( array( $PV, 'no_customize' ) )[0], 'the Customizer\'s preview is refused to the account' );
$as( $ADM );
check( 'none' === ZRCPT_Test_WP::run( array( $PV, 'no_customize' ) )[0] && null === $PV::no_rest( null, null, $rest( '/wp/v2/menu-items', array() ) ) && 'new' === apply_filters( 'pre_update_option_zrcpt_options', 'new', 'old' ) && 101 === apply_filters( 'wp_insert_post_parent', 101, 5 ), 'its administrator: all of these as before' );
$_GET = array();
$R->add_admin_menu();
check( in_array( 'zrcpt-settings', $GLOBALS['zrcpt_test_menus'], true ) && 0 === strpos( $R->filter_receipt_permalink( $plain, get_post( 101 ) ), 'https://app.example.com/receipt/' ), 'its administrator: the pages and the link' );
$item = $PV::no_receipt_menu_item( (object) array( 'type' => 'post_type', 'object_id' => 101, 'url' => 'https://x', 'title' => 'A receipt' ) );
$page = $PV::no_receipt_menu_item( (object) array( 'type' => 'post_type', 'object_id' => 77, 'url' => 'https://x', 'title' => 'A page' ) );
check( ! empty( $item->_invalid ) && '' === $item->url && '' === $item->title && empty( $page->_invalid ) && 'A page' === $page->title, 'a menu item made of a receipt is not shown on the site, to anyone' );

/* 3. who */
foreach ( $SEVEN as $a ) {
	$r = $ajax( $a, array(), $STF );
	check( 'handler' === $r[0] && false === $r[1] && false !== strpos( $said( $r ), 'Privacy View account only' ), "a staff member: $a is refused", $r );
}
foreach ( array_diff( $SEVEN, array( 'zrcpt_pv_list', 'zrcpt_pv_remove' ) ) as $a ) {
	check( false === $ajax( $a, array(), $ADM )[1], "its administrator: $a is refused" );
}
check( true === $ajax( 'zrcpt_pv_list', array(), $ADM )[1], 'its administrator may see the account\'s test receipts' );
ZDZ_Privacy_View::$partner = 0;
check( false === $ajax( 'zrcpt_pv_list', array(), $ADM )[1], 'with none chosen, nobody else may' );
ZDZ_Privacy_View::$partner = $ADM;
check( false === $ajax( 'zrcpt_pv_list', array(), 0 )[1], 'signed out: refused' );
ZRCPT_Test_WP::$nonce_ok = false;
$r = $ajax( 'zrcpt_pv_new', array(), $ACC );
check( false === $r[1] && false !== strpos( $said( $r ), 'expired' ), 'a wrong nonce: refused before anything is read' );
ZRCPT_Test_WP::$nonce_ok = true;

// the handler decides for itself too, should anything ever run it without the lock
$handler = static function ( string $action, int $uid ) use ( $as ) {
	$as( $uid );
	$_REQUEST = array( 'action' => $action );
	$_POST    = array( 'action' => $action, 'nonce' => 'nonce' );
	$r        = ZRCPT_Test_WP::run( array( 'ZRCPT_Privacy_View', 'handle' ) );
	$_REQUEST = $_POST = array();
	return $r[0];
};
check( 'ok' === $handler( 'zrcpt_pv_list', $ACC ), 'open: its handler answers' );
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'off';
check( 'error' === $handler( 'zrcpt_pv_list', $ACC ) && 'error' === $handler( 'zrcpt_pv_generate', $ACC ), 'closed: it refuses, lock or no lock' );
check( 'ok' === $handler( 'zrcpt_pv_list', $ADM ), 'its administrator may still see, and remove, what was made' );
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'test';

/* 4. test Projects and their photos */
check( $TP === $PV::project_id( " $TP " ) && '' === $PV::project_id( '1' ) && '' === $PV::project_id( strtolower( $TP ) . 'x' ) && '' === $PV::project_id( array( $TP ) ) && '' === $PV::project_id( "$TP' OR 1" ), 'a Project\'s id is text of its own shape, never a number' );
$r  = $ajax( 'zrcpt_pv_new', array(), $ACC );
$ps = true === $r[1] ? $r[2]['projects'] : array();
check( 1 === count( $ps ) && $TP === $ps[0]['id'] && 'PRJ-1001' === $ps[0]['code'] && 'Test Customer Jordan & Co' === $ps[0]['customer'] && '12 Example Lane, Springfield' === $ps[0]['address'], 'the test Projects it may open, in plain text: not a real one, not one it may not open', $ps );
check( 5 === $r[2]['left_today'] && true === $r[2]['admin'], 'five left today, and an administrator is chosen' );
$r = $ajax( 'zrcpt_pv_new', array( 'project_id' => $RP ), $ACC );
check( false === $r[1] && false !== strpos( $said( $r ), 'only from a test Project' ), 'a real Project: refused' );
check( ! $PV::project_ok( ZRCPT_Test_World::HIDDEN, $ACC ) && ! $PV::project_ok( '01J8ZQ4T7M0000000000000009', $ACC ) && ! $PV::project_ok( '', $ACC ), 'one it may not open, one that is not there, none' );
$jobs_say = static function ( $prev, $pid, $uid ) use ( $RP ) { return array( 'id' => $pid, 'marked_test' => $pid === $RP ); };
add_filter( 'zdz_notes_project', $jobs_say );
check( $PV::project_ok( $RP, $ACC ) && ! $PV::project_ok( $TP, $ACC ), 'when Jobs says which Projects are tests, its answer alone decides' );
remove_filter( 'zdz_notes_project', $jobs_say );
$other = static function ( $prev, $pid, $uid ) { return array( 'id' => 1, 'marked_test' => true ); };
add_filter( 'zdz_notes_project', $other );
check( ! $PV::project_ok( $TP, $ACC ), 'an answer about another id is no answer' );
remove_filter( 'zdz_notes_project', $other );
$loose = static function ( $prev, $pid, $uid ) { return array( 'id' => $pid, 'marked_test' => 1 ); };
add_filter( 'zdz_notes_project', $loose );
check( ! $PV::project_ok( $TP, $ACC ), 'nor is anything but a plain yes' );
remove_filter( 'zdz_notes_project', $loose );
check( 'Test Customer Jordan' === $PV::test_name( 'Jordan' ) && 'test customer - Jordan' === $PV::test_name( 'test customer - Jordan' ) && 'Test Customer' === $PV::test_name( '' ) && 'Jordan' === $PV::without_mark( 'Test Customer Jordan' ) && 'Test Customers Bakery' === $PV::without_mark( 'Test Customers Bakery' ), 'the test mark, once, in front of a name; and a greeting without it' );
$r   = $ajax( 'zrcpt_pv_new', array( 'project_id' => $TP ), $ACC );
$d   = true === $r[1] ? $r[2] : array( 'photos' => array() );
$ids = array_map( static function ( $p ) { return $p['media_id']; }, $d['photos'] );
check( array( 302, 301, 306 ) === $ids, 'its own photos, newest first: taken or uploaded for its job; not one of a real job, not one on a real receipt, not a HEIC, not job 6012\'s', $ids );
$pp = $PV::project_photos( $TP, $ACC );
check( array( $one, ZRCPT_Test_World::file( 'one-small' ) ) === $pp[301]['rels'] && $URL . $one === $pp[301]['url'] && array( ZRCPT_Test_World::file( 'upload' ) ) === $pp[306]['rels'], 'a photo\'s files: the file and its sizes, or the upload itself' );
$shown = array_column( $d['photos'], 'thumb', 'media_id' );
check( false === strpos( json_encode( $d, JSON_UNESCAPED_SLASHES ), '/wp-content/uploads' ) && false !== strpos( $shown[301], 'zdz_media=301' ) && '' === $shown[302], 'the reply carries the photo server\'s address, and none for a photo that has no key yet' );
check( '2026-03-20' === $d['install_date'] && 24 === $d['max_photos'] && 'Test Customer Jordan & Co' === $d['project']['customer'], 'the day of its newest photo' );
$DB->media[301]['meta_json'] = '{"job_id":602}';
$as( $ACC );
check( ! $PV::test_only( 301 ), 'a photo of a real job is never test-only' );
$DB->media[301]['meta_json'] = '{"job_id":601,"other":1}';
$as( $ACC );
check( $PV::test_only( 301 ) && ! $PV::test_only( 0 ) && ! $PV::test_only( 12345 ), 'a photo of the test job is; no photo, or an unknown one, is not' );
$DB->media[308] = array( 'id' => 308, 'meta_json' => '', 'source_ref' => '', 'source_app' => 'zdz-camera', 'captured_at' => '2026-03-20', 'created_at' => '2026-03-20', 'wp_attachment_id' => 901 );
check( ! $PV::test_only( 308 ), 'one that names no job is not' );
unset( $DB->media[308] );

/* 5. a test receipt */
$GOOD = array( 'project_id' => $TP, 'install_date' => '2026-03-20', 'units' => '12', 'colour' => 'Blue', 'media_ids' => '301,302' );
foreach ( array(
	'a real Project'       => array( array( 'project_id' => $RP ), 'only from a test Project' ),
	'a number for a Project' => array( array( 'project_id' => '1' ), 'only from a test Project' ),
	'no count'             => array( array( 'units' => '0' ), 'how many units' ),
	'too many'             => array( array( 'units' => '201' ), 'how many units' ),
	'a count with words'   => array( array( 'units' => '12a' ), 'how many units' ),
	'a day that is not one' => array( array( 'install_date' => '2026-02-30' ), 'date the work was done' ),
	'no photo'             => array( array( 'media_ids' => '' ), 'at least one photo' ),
	'a real photo'         => array( array( 'media_ids' => '301,399' ), 'own photos' ),
	'one of a real job'    => array( array( 'media_ids' => '303' ), 'own photos' ),
	'one on a real receipt' => array( array( 'media_ids' => '305' ), 'own photos' ),
	'too many photos'      => array( array( 'media_ids' => implode( ',', range( 1, 25 ) ) ), 'At most 24' ),
) as $what => $x ) {
	$r = $ajax( 'zrcpt_pv_generate', $x[0] + $GOOD, $ACC );
	check( false === $r[1] && false !== strpos( $said( $r ), $x[1] ), "refused: $what", $r );
}
check( 5 === $PV::left_today( $ACC, 'receipts', 5 ), 'none of those spent one of the five' );
$real = ZRCPT_Test_WP::$meta[101];
$r    = $ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
$g    = true === $r[1] ? $r[2] : array();
$pid  = (int) ( $g['post_id'] ?? 0 );
check( $pid > 0 && 'zrcpt_receipt_test' === get_post_type( $pid ), 'made: a new post of the test type', $r );
$m = ZRCPT_Test_WP::$meta[ $pid ] ?? array();
check( $ACC === $m['_created_by'] && '1' === $m['_zrcpt_test'] && $TP === $m['_zrcpt_test_project'] && 'PRJ-1001' === $m['_zrcpt_test_project_code'], 'its record: who, that it is a test, and which Project (its id as text)' );
check( ! isset( $m['_customer_email'] ) && 'none' === $m['_customer_email_source'] && ! isset( $m['_fb_doc_numbers'], $m['_fb_customer_id'], $m['_source_media_ids'], $m['_invoice_media_id'] ), 'never a customer\'s address, an invoice, a billing customer or the used-photo list' );
check( array( 301, 302 ) === array_column( $m['_zrcpt_test_media'], 'media_id' ) && in_array( ZRCPT_Test_World::file( 'one-small' ), $m['_zrcpt_test_media'][0]['rels'], true ), 'the photos it was made from, with their files' );
$st = (string) $m['_receipt_html'];
check( false !== strpos( $st, '12 items' ) && false !== strpos( $st, 'March 20th, 2026' ) && false !== strpos( $st, '12 Example Lane' ) && false !== stripos( $st, 'blue' ), 'the stored page: the count, the day, the street and the colour it typed' );
check( false === stripos( $st, '<script' ) && false === strpos( $st, 'class="zrcpt-paid-panel"' ) && false !== strpos( $st, $CDN . $one ) && strpos( $st, $CDN . $one ) < strpos( $st, $CDN . $two ), 'sanitized, no invoice panel, its photos in the order chosen' );
check( 'Test receipt · 12 Example Lane' === get_the_title( $pid ) && 0 === strpos( get_post( $pid )->post_name, 'test-' ) && 1 === preg_match( '#^https://app\.example\.com/receipt/[a-z]+(-[a-z]+){3}/$#', $g['permalink'] ), 'its title says it is a test, its name is its own, and it has its own link' );
check( false === $g['fb_linked'] && true === $g['test'] && 4 === $g['left_today'] && 2 === $g['photo_count'], 'the reply' );
check( $real === ZRCPT_Test_WP::$meta[101] && array() === ZRCPT_Test_WP::$http && array() === ZRCPT_Test_WP::$mail, 'the real receipt is untouched, and nothing went anywhere' );

/* kept apart from every real one */
$q = new WP_Query( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => 50 ) );
check( array( 101 ) === $q->posts, 'a list or count of receipts has no test receipt in it' );
check( ! isset( ZRCPT_Receipt::get_used_media_index()[901] ), 'its photos are not "used" for a real receipt' );
$find = new ReflectionMethod( $R, 'find_receipt_by_address' );
$find->setAccessible( true );
check( 0 === $find->invoke( $R, '12-example-lane', '12 Example Lane', array(), '' ), 'a real receipt for the same street never finds it to update' );
$tok = (string) $m['_share_token'];
check( 0 === ZRCPT_Receipt::receipt_id_for_token( $tok ) && $pid === ZRCPT_Receipt::receipt_id_for_token( $tok, true ) && $pid === ZRCPT_Receipt::test_id_for_token( $tok ) && 0 === ZRCPT_Receipt::test_id_for_token( 'amber-river-stone-lake' ), 'its link is found only by those that ask for test receipts' );
$row_ok = $row['ok'];
$as( $ACC );
check( true === $row_ok( array( '', $tok ) ) && false === $row_ok( array( '', 'amber-river-stone-lake' ) ) && false === $row_ok( array( '', 'no-such-link-here' ) ) && false === $row_ok( array() ), 'the platform\'s gate: its own test receipt\'s page, never a real one\'s' );
$as( $STF );
check( false === $row_ok( array( '', $tok ) ), 'and only for the account that made it' );

/* a build that fails: a fixed sentence, and it counts */
ZRCPT_Test_Jobs::$projects[ $TP ]['customer']['address'] = '';
$r = $ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
check( false === $r[1] && false !== strpos( $said( $r ), 'no street address' ), 'a test Project without a street: said', $r );
ZRCPT_Test_Jobs::$projects[ $TP ]['customer']['address'] = '12 Example Lane, Springfield';
$e = $PV::failure_text( new WP_Error( 'zrcpt_build_error', 'a photo at ' . $URL . $one ) );
check( false === strpos( $e, 'uploads' ) && false !== strpos( $e, 'in the site\'s log' ), 'any other failure: a fixed sentence, never the reason' );
check( 3 === $PV::left_today( $ACC, 'receipts', 5 ), 'the failed one counted' );

/* 6. Review & Approve */
$other_pid = 7101;
ZRCPT_Test_WP::post( $other_pid, array( '_receipt_html' => '<p>x</p>', '_created_by' => ZRCPT_Test_World::OTHER, '_zrcpt_test_project' => $TP ), array( 'post_type' => 'zrcpt_receipt_test' ) );
ZRCPT_Test_WP::post( 7102, array( '_receipt_html' => '<p>x</p>', '_created_by' => $STF, '_zrcpt_test_project' => $TP ), array( 'post_type' => 'zrcpt_receipt_test' ) );
// a stored page as an older build could have left it: it names another file and holds an inline picture
$st = str_replace( '</body>', '<p><img src="' . $URL . ZRCPT_Test_World::file( 'real' ) . '"></p><p><img src="data:image/jpeg;base64,/9j/4AAQSkZJRgABAQ=="></p></body>', $st );
ZRCPT_Test_WP::$meta[ $pid ]['_receipt_html']    = $st;
ZRCPT_Test_WP::$meta[ $pid ]['_zrcpt_sanitized'] = ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $st );
$r  = $ajax( 'zrcpt_pv_detail', array( 'post_id' => (string) $pid ), $ACC );
$dd = true === $r[1] ? $r[2] : array();
check( hash( 'sha256', $st ) === ( $dd['html_hash'] ?? '' ) && '' === $dd['html'] && array() === $dd['photos'] && '{}' === json_encode( $dd['photo_raw'] ), 'its own opens: the stored page\'s hash, not the page, and no photo to move or remove', $r );
$show = (string) $dd['display_html'];
$id   = static function ( string $rel ) use ( $pid ) { return ZRCPT_Photo_Route::id_for( $rel, ZRCPT_Receipt::photo_key( $pid ) ); };
check( false !== strpos( $show, "/receipt/$tok/?photo=" . $id( $one ) ) && false !== strpos( $show, "/receipt/$tok/?photo=" . $id( $two ) ), 'the preview: its photos through the receipt\'s own link' );
check( false === strpos( $show, '/wp-content/uploads' ) && false !== strpos( $show, '/gone.svg' ) && false === strpos( $show, 'base64' ), 'no other file and no inline picture' );
check( false !== strpos( $show, 'TEST RECEIPT' ) && false === strpos( $st, 'TEST RECEIPT' ), 'the preview says TEST; the stored page is as it was' );
foreach ( array( 'a real receipt' => 101, 'nothing' => 999999, 'another account\'s' => $other_pid, 'one a staff member made' => 7102 ) as $what => $x ) {
	$r = $ajax( 'zrcpt_pv_detail', array( 'post_id' => (string) $x ), $ACC );
	check( false === $r[1] && false !== strpos( $said( $r ), 'only your own test receipts' ), "refused: $what" );
}
check( ! $PV::may_open( 7102, $STF ) && ! $PV::may_open( 7102, $ADM, true ), 'a test-type post an ordinary person made is nobody\'s here' );
$approve = array( 'post_id' => (string) $pid, 'confirm' => '1', 'html_hash' => $dd['html_hash'] );
check( false !== strpos( $said( $ajax( 'zrcpt_pv_approve', array( 'html_hash' => str_repeat( 'a', 64 ) ) + $approve, $ACC ) ), 'changed since you opened it' ), 'approve with another page\'s hash: refused' );
check( false !== strpos( $said( $ajax( 'zrcpt_pv_approve', array( 'confirm' => '' ) + $approve, $ACC ) ), 'confirm' ), 'approve without the tick: refused' );
check( false !== strpos( $said( $ajax( 'zrcpt_pv_send', array( 'post_id' => (string) $pid ), $ACC ) ), 'Approve the receipt before sending' ) && array() === ZRCPT_Test_WP::$mail, 'send before approval: refused' );
$r = $ajax( 'zrcpt_pv_approve', array( 'html_hash' => strtoupper( $dd['html_hash'] ) ) + $approve, $ACC );
$m = ZRCPT_Test_WP::$meta[ $pid ];
check( true === $r[1] && $dd['html_hash'] === $m['_approved_html_hash'] && $ACC === $m['_approved_by_user_id'] && 1 === count( $m['_approval_log'] ), 'approved: bound to the stored page, with who and the log', $r );
check( 'You' === $r[2]['state']['approved_by'] && true === $r[2]['state']['can_send'] && array() === ZRCPT_Test_WP::$mail, 'its state; and approving sent nothing' );
// an administrator takes the test mark off the Project
ZRCPT_Test_Jobs::$projects[ $TP ]['customer']['name'] = 'Jordan Example';
$r = $ajax( 'zrcpt_pv_detail', array( 'post_id' => (string) $pid ), $ACC );
check( false === $r[1] && ! $PV::page_ok( $tok, $ACC ) && ! $PV::project_ok( $TP, $ACC ), 'a Project that is no longer a test closes its receipts at once, page and all' );
$r  = $ajax( 'zrcpt_pv_list', array(), $ACC );
$un = array_values( array_filter( $r[2]['tests'], static function ( $x ) use ( $pid ) { return $pid === $x['id']; } ) );
check( 1 === count( $un ) && true === $un[0]['unmarked'] && '' === $un[0]['title'] . $un[0]['address'] . $un[0]['permalink'] . $un[0]['project_code'], 'its list says only that it is there, to remove', $un );
ZRCPT_Test_Jobs::$projects[ $TP ]['customer']['name'] = 'Test Customer Jordan &amp; Co';

/* Send, to its administrator only */
ZDZ_Privacy_View::$partner = 0;
check( false !== strpos( $said( $ajax( 'zrcpt_pv_send', array( 'post_id' => (string) $pid ), $ACC ) ), 'No administrator is chosen' ) && array() === ZRCPT_Test_WP::$mail, 'nobody chosen: nobody to send to' );
ZDZ_Privacy_View::$partner = $ADM;
$r    = $ajax( 'zrcpt_pv_send', array( 'post_id' => (string) $pid ), $ACC );
$mail = ZRCPT_Test_WP::$mail[0] ?? array( 'to' => '', 'subject' => '', 'body' => '' );
check( true === $r[1] && 1 === count( ZRCPT_Test_WP::$mail ) && 'user7@example.com' === $mail['to'], 'sent: one email, to the administrator\'s own address', $r );
check( 0 === strpos( $mail['subject'], 'TEST receipt' ) && false !== strpos( $mail['body'], 'This is a TEST receipt' ) && false !== strpos( $mail['body'], $g['permalink'] ) && false !== strpos( $mail['body'], 'Hi Jordan' ), 'the subject and the first line say TEST; the customer\'s email follows, with the receipt\'s link' );
check( false === strpos( json_encode( $r[2] ), '@' ) && 'your administrator' === $r[2]['state']['sent_to'] && true === $r[2]['state']['sent'] && 'user7@example.com' === ZRCPT_Test_WP::$meta[ $pid ]['_sent_to'], 'the reply names no address; the record keeps it' );
check( array() === ZRCPT_Test_WP::$http, 'the CRM is not told' );
ZRCPT_Test_WP::$meta[ $pid ]['_receipt_html'] = $st . '<p>changed</p>';
check( false !== strpos( $said( $ajax( 'zrcpt_pv_send', array( 'post_id' => (string) $pid ), $ACC ) ), 'changed after it was approved' ) && 1 === count( ZRCPT_Test_WP::$mail ), 'changed after the approval: refused' );
ZRCPT_Test_WP::$meta[ $pid ]['_receipt_html'] = $st;
for ( $i = 0; $i < 9; $i++ ) { $ajax( 'zrcpt_pv_send', array( 'post_id' => (string) $pid ), $ACC ); }
check( false !== strpos( $said( $ajax( 'zrcpt_pv_send', array( 'post_id' => (string) $pid ), $ACC ) ), 'At most 10 test emails a day' ) && 10 === count( ZRCPT_Test_WP::$mail ), 'the eleventh of a day: refused' );
check( false === $ajax( 'zrcpt_pv_send', array( 'post_id' => '101' ), $ACC )[1], 'a real receipt: never' );

/* 7. lists, removing, the day's limits */
$rows = $ajax( 'zrcpt_pv_list', array(), $ACC )[2]['tests'];
check( array( $pid ) === array_column( $rows, 'id' ) && false === strpos( json_encode( $rows ), '@' ) && true === $rows[0]['test'], 'the account: its own test receipts only', $rows );
$seen = array_column( $ajax( 'zrcpt_pv_list', array(), $ADM )[2]['tests'], 'id' );
sort( $seen );
check( array( $pid, $other_pid ) === $seen, 'its administrator: every test receipt such an account made, and nothing else', $seen );
foreach ( array( array( 101, $ACC, 'a real receipt' ), array( $other_pid, $ACC, 'another account\'s' ), array( $other_pid, $STF, 'by a staff member' ), array( 101, $ADM, 'a real receipt, by the administrator' ) ) as $x ) {
	check( false === $ajax( 'zrcpt_pv_remove', array( 'post_id' => (string) $x[0] ), $x[1] )[1] && null !== get_post( $x[0] ), "not removed: {$x[2]}" );
}
check( true === $ajax( 'zrcpt_pv_remove', array( 'post_id' => (string) $other_pid ), $ADM )[1] && null === get_post( $other_pid ), 'its administrator may remove the account\'s' );
$gone = array( $said( $ajax( 'zrcpt_pv_remove', array( 'post_id' => (string) $other_pid ), $ADM ) ), $said( $ajax( 'zrcpt_pv_remove', array( 'post_id' => (string) $other_pid ), $ACC ) ) );
check( false !== strpos( $gone[0], 'not in the list any more' ) && false !== strpos( $gone[1], 'only your own test receipts' ), 'pressed on a row that is gone: each is told in words meant for them', $gone );
$ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
$ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
$r5 = $ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
$r6 = $ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
check( true === $r5[1] && 0 === $r5[2]['left_today'] && false === $r6[1] && false !== strpos( $said( $r6 ), 'At most 5 test receipts a day' ), 'the sixth of a day: refused', array( $r5[1], $r6 ) );
$DB->rows = array( 'zrcpt_pv_n_receipts_41_20200101' => '5', 'other' => 'x' );
check( true === $PV::count_today( $ACC, 'receipts', 1 ) && false === $PV::count_today( $ACC, 'receipts', 1 ) && array( 'other', 'zrcpt_pv_n_receipts_41_' . gmdate( 'Ymd' ) ) === array_keys( $DB->rows ), 'one step takes the last one, the next is refused, and a new day clears the old rows only', $DB->rows );
$DB->away = true;
$made     = count( ZRCPT_Test_WP::$posts );
$r        = $ajax( 'zrcpt_pv_generate', $GOOD, $ACC );
check( null === $PV::count_today( $ACC, 'receipts', 5 ) && 0 === $PV::left_today( $ACC, 'receipts', 5 ) && false !== strpos( $said( $r ), 'could not be counted' ) && $made === count( ZRCPT_Test_WP::$posts ), 'when it cannot be counted, nothing is made' );
$DB->away = false;
$DB->rows = array();

/* 8. what the account is sent */
$B64 = '/9j/4AAQSkZJRgABAQEASABIAAD';
check( 'Could not find [photo address] here' === $PV::clean_text( "Could not find $URL$two here" ) && '[image] and [image]' === $PV::clean_text( "data:image/jpeg;charset=utf-8;base64,$B64 and data:image/jpeg,%FF%D8" ), 'a text never carries a file\'s address or an inline picture' );
$esc = rawurlencode( $URL . $two );
check( false === stripos( $PV::clean_text( "see $esc" ), 'uploads' ) && false === stripos( $PV::clean_text( 'see ' . rawurlencode( $esc ) ), 'uploads' ) && '100% done, 5%25 off' === $PV::clean_text( '100% done, 5%25 off' ), 'also when it is written in escapes; a plain text stays as it was' );
$t = microtime( true );
$PV::clean_text( str_repeat( '//', 32768 ) );
check( microtime( true ) - $t < 1, 'and a long text is read in no time' );
foreach ( array(
	'plain'                => '<img src="data:image/jpeg;base64,' . $B64 . '">',
	'spaces in its header' => '<img src="data: image/jpeg ; base64 ,' . $B64 . '">',
	'a line break in it'   => "<img src=\"da\nta:image/jpeg;base64,$B64\">",
	'entities'             => '<img src="&#100;ata:image/jpeg;base64,' . $B64 . '">',
	'a srcset'             => '<img srcset="https://x.example.com/a.jpg 1x, data:image/png;base64,' . $B64 . ' 2x">',
	'a style attribute'    => '<div style="background:url(data:image/png;base64,' . $B64 . ')">x</div>',
	'a CSS escape'         => '<div style="background:url(\64 ata:image/png;base64,' . $B64 . ')">x</div>',
	'a style block'        => '<style>.a{background:url(data:image/png;base64,' . $B64 . ')}</style>',
	'a style block, escaped' => '<style>.a{background:url("d\61 ta:image/png;base64,' . $B64 . '")}</style>',
	'a poster'             => '<video poster="data:image/png;base64,' . $B64 . '"></video>',
) as $what => $html ) {
	$out = $PV::account_page( $pid, "<p>Hello</p>$html" );
	check( '' !== $out && false === strpos( $out, $B64 ) && false !== strpos( $out, 'Hello' ), "an inline picture, $what: taken out", substr( $out, 0, 160 ) );
}
check( '' === $PV::account_page( $pid, '<p>&#100;ata:image/png;base64,' . $B64 . '</p>' ), 'one that hides in the page\'s own text: nothing of the page is sent' );
$keep = '<style>.data:hover{color:red}.x::before{content:"Data: "}</style><p>Data: 5/8; black, 2</p>';
check( false !== strpos( $PV::account_page( $pid, $keep ), $keep ), 'words and selectors that only look like one stay' );
ZDZ_Privacy_View::$gone = ZDZ_Privacy_View::UPLOAD_GONE;
check( false !== strpos( $PV::account_page( $pid, '<p>x</p><img src="' . $URL . $two . 'x.jpg">' ), ZDZ_Privacy_View::UPLOAD_GONE ), 'the platform\'s own grey stand-in stays' );
ZDZ_Privacy_View::$gone = '/gone.svg';

/* the photos it may show */
$as( $ACC );
check( array( $one, ZRCPT_Test_World::file( 'one-small' ), $two ) === $PV::allowed_rels( $pid ), 'its recorded photos, with their sizes' );
$DB->media[302]['meta_json'] = '{"job_id":602}';
$as( $ACC );
check( array( $one, ZRCPT_Test_World::file( 'one-small' ) ) === $PV::allowed_rels( $pid ), 'one that has since become a real job\'s drops out at once' );
$DB->media[302]['meta_json'] = '{"job_id":601,"other":1}';
$as( $ACC );
check( '' !== $PV::account_photo_file( $tok, $id( $one ), $ACC ) && '' === $PV::account_photo_file( $tok, $id( ZRCPT_Test_World::file( 'real' ) ), $ACC ) && '' === $PV::account_photo_file( 'amber-river-stone-lake', $id( $one ), $ACC ) && '' === $PV::account_photo_file( $tok, $id( $one ), $STF ) && '' === $PV::account_photo_file( $tok, '../x', $ACC ), 'a photo by its id: its own receipt\'s, recorded, and for the account only' );
ZRCPT_Test_WP::$options['zrcpt_options']['photo_route'] = 'off';
check( '' !== $PV::account_photo_file( $tok, $id( $one ), $ACC ), 'also on a site where photos load by their own address' );
ZRCPT_Test_WP::$options['zrcpt_options']['photo_route'] = 'camera';
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'off';
check( '' === $PV::account_photo_file( $tok, $id( $one ), $ACC ) && ! $PV::page_ok( $tok, $ACC ), 'closed again: no page and no photo' );
ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'test';

/* for good */
check( true === $ajax( 'zrcpt_pv_remove', array( 'post_id' => (string) $pid ), $ACC )[1] && null === get_post( $pid ) && ! isset( ZRCPT_Test_WP::$meta[ $pid ] ), 'its own: removed for good, with its records' );
finish();
