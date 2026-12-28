<?php
/**
 * The Receipts dashboard widget as the app prints it, for receipts-*.test.mjs: its markup, the data its scripts are
 * given and the scripts on the page, as JSON.
 *
 *   php receipts-widget.php <account | admin | staff> [reader | no-photos | grades]
 *     "reader": an uploaded invoice can be read; "no-photos": a receipt may be made without a photo; "grades": the business
 *     prints a card of a material that comes in two grades and two colours
 *
 * @package Zorderz\Tests
 */

$root = dirname( __DIR__, 3 );
require $root . '/tests/unit/receipts-wp-doubles.php';
require $root . '/zorderz/inc/interface-zdz-app.php';
require $root . '/zorderz/inc/class-zdz-share-link.php';
require $root . '/zorderz-apps/apps/jobs/includes/flow/class-zdz-ulid.php';
require $root . '/tests/unit/support/receipts-test-receipts-env.php';
$out = array( 'html' => '', 'data' => array(), 'scripts' => array() );
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = '', $foot = false ) { $GLOBALS['out']['scripts'][] = basename( (string) $src ); }
/** Like WordPress: a value of its own is sent as text ("1" and ""), a list as it is. */
function wp_localize_script( $handle, $name, $data ) { $GLOBALS['out']['data'] = array_map( static function ( $v ) { return is_scalar( $v ) ? (string) $v : $v; }, $data ); }
if ( 'reader' === ( $argv[2] ?? '' ) ) {
	class ZDZ_Private {}
	class ZDZ_Core_LLM {
		public static function ask( ...$a ) { return new WP_Error( 'x', 'x' ); }
		public static function models() { return array( 'primary' => 'a-model' ); }
	}
}
require $root . '/zorderz-apps/apps/receipts/app.php';
zrcpt_test_uploads();
ZRCPT_Test_World::make();
$who = array( 'account' => ZRCPT_Test_World::ACCOUNT, 'admin' => ZRCPT_Test_World::ADMIN, 'staff' => ZRCPT_Test_World::STAFF );
$uid = $who[ $argv[1] ?? '' ] ?? 0;
ZRCPT_Test_World::as_user( $uid );
if ( 'no-photos' === ( $argv[2] ?? '' ) ) {
	ZRCPT_Test_WP::$options['zrcpt_options']['without_photos'] = 1;
}
if ( 'grades' === ( $argv[2] ?? '' ) ) {
	ZRCPT_Test_WP::$options['zrcpt_cards'] = array( array( 'title' => 'Example <b>board</b> & co', 'always' => true, 'grades' => array( array( 'id' => 'light' ), array( 'id' => 'heavy', 'title' => 'Heavy duty' ) ), 'colours' => array( array( 'id' => 'grey' ), array( 'id' => 'white' ) ) ), array( 'title' => 'Lamp', 'always' => true ) );
	$out['data_key'] = 'm' . substr( md5( 'example board & co' ), 0, 12 );
}
do_action( 'after_setup_theme' );
$apps        = apply_filters( 'zdz_register_apps', array() );
$out['html'] = (string) $apps['receipts']->render_dashboard_widget( $uid );
echo json_encode( $out );
