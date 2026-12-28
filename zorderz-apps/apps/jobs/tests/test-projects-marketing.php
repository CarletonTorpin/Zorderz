<?php
/**
 * The Marketing side of Projects as a request, and the small Marketing card on the home screen: who may ask, whose card
 * it is, which buttons it has, and who holds its app.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-marketing.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
define( 'ZDH_APP_ID', 'doorhangers' );
require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-capabilities.php';
foreach ( array( 'marketing', 'marketing-rules' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/class-zjob-' . $f . '.php';
}
interface Kit_Widget {}
class_alias( 'Kit_Widget', 'Zorderz\\Widget_App_Interface' ); // the theme's interface, as far as the card asks
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( ...$a ) {}
function wp_localize_script( $h, $n, $d ) { $GLOBALS['page'][ $n ] = $d; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function zjob_asset_ver( $f ) { return '1'; }
define( 'ZJOB_URL', 'https://app.example.com/jobs/' );
require_once dirname( __DIR__ ) . '/includes/class-zjob-marketing-card.php';

$R    = 'ZJOB_Marketing_Rules';
$item = static function ( string $key, bool $mine, array $more = array() ): array {
	return $more + array( 'key' => $key, 'kind' => 'signs', 'app' => 'route-planner', 'title' => 'Yard signs', 'where' => 'Example Pkwy', 'mine' => $mine, 'section' => 'now', 'status' => 'out', 'open' => array( 'app' => 'route-planner', 'options' => array( 'mkt' => 7 ) ) );
};
$ask  = static function ( int $uid, array $post = array(), string $nonce = 'good' ): Answer { return ask( array( 'ZJOB_Marketing', 'ajax' ), $uid, $post, $nonce ); };
$keys = static function ( Answer $a ): array { return array_column( $a->data['items'] ?? array(), 'key' ); };

section( 'Before any app logs marketing' );
$GLOBALS['no_app'][ SAM . ':doorhangers' ] = true;
same( array( false, null, array() ), array( ZJOB_Marketing::switch_on( MORGAN ), $R::card_for( SAM ), $R::grant( array(), SAM ) ), 'no side, no card, and nobody is given its app' );

section( 'Who may ask' );
$opts = array();
add_filter( 'zdz_marketing_items', static function ( $list, $uid, $o ) use ( $item, &$opts ) {
	$opts   = $o;
	$list[] = $item( 'signs:1', SAM === $uid );
	$list[] = $item( 'signs:2', false, array( 'section' => 'older' ) );
	return $list;
}, 10, 3 );
same( 403, $ask( SAM, array(), 'bad' )->code_, 'a request without the page\'s nonce is refused' );
same( 401, $ask( 0 )->code_, 'so is nobody' );
same( array( 403, 'Not available on a shared device.' ), array( $ask( DEVICE )->code_, $ask( DEVICE )->data['message'] ), 'the shared device' );
$GLOBALS['no_app'][ SAM . ':projects' ] = true;
same( 403, $ask( SAM )->code_, 'and somebody who does not hold Projects' );
$GLOBALS['no_app'] = array();
$a = $ask( VIEWER );
same( array( 403, 'Marketing is not open to this account.' ), array( $a->code_, $a->data['message'] ), 'an account in Privacy View' );
$a = $ask( SAM );
same( array( true, array( 'signs:1' ), array( 'days' => 60, 'mine' => false ) ), array( $a->ok, $keys( $a ), $opts ), 'somebody who holds Projects gets their own' );
same( array(), $keys( $ask( ROBIN ) ), 'and nobody else\'s' );
$a = $ask( MORGAN );
same( array( true, array( 'signs:1' ) ), array( $a->data['everyone'], $keys( $a ) ), 'an owner everybody\'s' );
$a = $ask( MORGAN, array( 'older' => '1' ) );
same( array( array( 'signs:1', 'signs:2' ), 400 ), array( $keys( $a ), $opts['days'] ), 'with what is older when asked' );
$a = $ask( MORGAN, array( 'mine' => '1' ) );
same( array( array(), true ), array( $keys( $a ), $opts['mine'] ), 'only their own when asked: the apps are asked so too' );
$a = $ask( MORGAN, array( 'now' => '1', 'older' => '1' ) );
same( array( 1, false ), array( $opts['days'], $a->data['older'] ), 'the home card\'s ask is a day, whatever else is said' );
$ask( MORGAN, array( 'older' => 'yes', 'mine' => array( '1' ), 'uid' => SAM ) );
same( array( 'days' => 60, 'mine' => false ), $opts, 'anything else in the request changes nothing' );
add_filter( 'zdz_marketing_items_pv', static function () use ( $item ) { return array( $item( 'pvtest:1', true ) ); } );
same( array( false, 403 ), array( ZJOB_Marketing::may_see_account( VIEWER ), $ask( VIEWER )->code_ ), 'an app that answers for the account opens nothing until an administrator does' );
$GLOBALS['options'][ ZJOB_Privacy_View::MODE_OPTION ] = 'on';
$a = $ask( VIEWER );
same( array( true, array( 'pvtest:1' ), true ), array( $a->ok, $keys( $a ), $a->data['test'] ), 'opened, and once an app answers for the account, it has its own test logs' );
unset( $GLOBALS['options'][ ZJOB_Privacy_View::MODE_OPTION ] );
remove_all_filters( 'zdz_marketing_items_pv' );
ok( ! ZJOB_Marketing_Photos::may_see( DEVICE ) && ! ZJOB_Marketing_Photos::may_see( VIEWER ) && ZJOB_Marketing_Photos::may_see( SAM ), 'the photos taken at an item are for the same people' );

section( 'The home card: whose it is' );
$fresh = static function () use ( $R ): void { $R::flush_memo(); };
$log   = static function ( string $key, string $label ): array { return array( 'app' => 'route-planner', 'key' => $key, 'label' => $label, 'options' => array( 'log' => $key ) ); };
add_filter( 'zdz_marketing_actions', static function ( $acts, $uid ) use ( $log ) {
	return in_array( $uid, array( SAM, DEVICE, VIEWER ), true ) ? array_merge( $acts, array( $log( 'trailer', 'Log the trailer' ), $log( 'signs', 'Log yard signs' ) ) ) : $acts;
}, 10, 2 );
$GLOBALS['no_app'] = array( ROBIN . ':doorhangers' => true, MORGAN . ':doorhangers' => true );
$fresh();
same( array( 'Log the trailer', 'Log yard signs', 'Door hangers' ), array_column( $R::card_for( SAM ), 'label' ), 'a button for each thing they may log, and Door hangers for somebody who holds it' );
same( array( array( 'log' => 'signs' ), array() ), array( $R::card_for( SAM )[1]['options'], $R::card_for( SAM )[2]['options'] ), 'each with what its app takes' );
same( array( null, false, array() ), array( $R::card_for( ROBIN ), $R::is_theirs( ROBIN ), $R::grant( array(), ROBIN ) ), 'none for somebody who may log nothing' );
same( array( array(), true ), array( $R::card_for( MORGAN ), $R::is_theirs( MORGAN ) ), 'an owner has the line alone' );
foreach ( array( DEVICE, VIEWER, 0 ) as $u ) {
	same( array( null, false, array( 'x' ) ), array( $R::card_for( $u ), $R::is_theirs( $u ), $R::grant( array( 'x' ), $u ) ), 'never the shared device, an account in Privacy View, or nobody' );
}
$fresh();
same( array( array( 'jobs', 'marketing' ), array( 'marketing' ) ), array( $R::grant( array( 'jobs' ), SAM ), $R::grant( array( 'marketing' ), SAM ) ), 'its app is added for them, once, and nothing is taken' );
$fresh();
same( true, $R::is_theirs( SAM ) === ( null !== $R::card_for( SAM ) ), 'the quick answer and the card agree' );

section( 'A question inside the question, and answers that are not right' );
$fresh();
$inner = array();
add_filter( 'zdz_marketing_actions', static function ( $acts, $uid ) use ( $R, &$inner ) { $inner = $R::grant( array( 'jobs' ), $uid ); return $acts; }, 5, 2 );
$R::grant( array(), ROBIN );
same( array( 'jobs' ), $inner, 'an app that asks who holds what while the card is worked out is not asked back' );
remove_all_filters( 'zdz_marketing_actions' );
$good = $log( 'signs', 'Log yard signs' );
foreach ( array( 'x', array(), array( 'app' => 'Route Planner' ) + $good, array( 'key' => '' ) + $good, array( 'label' => '  ' ) + $good, array( 'label' => str_repeat( 'a', 41 ) ) + $good, array( 'label' => array() ) + $good, array( 'options' => 'x' ) + $good, array( 'options' => array( 'log' => 1.5 ) ) + $good ) as $bad ) {
	same( null, $R::action( $bad ), 'a button with anything wrong in it is none' );
}
same( 'Log signs', $R::action( array( 'label' => "<b>Log</b>\n signs" ) + $good )['label'], 'its label is plain text' );
$html = ZJOB_Marketing_Card::markup( array( array( 'label' => 'A "quoted" <one>' ) + $good ) );
ok( false === strpos( $html, '<one>' ) && false !== strpos( $html, 'data-mc-options="{&quot;log&quot;:&quot;signs&quot;}"' ), 'and stays so on the card', $html );
add_filter( 'zdz_marketing_actions', static function ( $acts ) use ( $log, $good ) {
	for ( $i = 1; $i <= 9; $i++ ) {
		$acts[] = $log( 'k' . $i, 'Log ' . $i );
		$acts[] = $log( 'k' . $i, 'again' );
	}
	return $acts;
} );
$fresh();
same( array( 'Log 1', 'Log 6', 6 ), array( $R::card_for( SAM )[0]['label'], $R::card_for( SAM )[5]['label'], count( $R::card_for( SAM ) ) ), 'each once, and six at most' );
remove_all_filters( 'zdz_marketing_actions' );
add_filter( 'zdz_marketing_actions', static function () { throw new RuntimeException( 'no' ); } );
$fresh();
same( array( null, null ), array( $R::card_for( SAM ), $R::card_for( SAM ) ), 'an app that fails leaves no card' );
remove_all_filters( 'zdz_marketing_actions' );
$fresh();

section( 'The card itself' );
$card = new ZJOB_Marketing_Card();
same( array( 'marketing', array(), 'inline_widget' ), array( $card->get_config()['id'], $card->get_config()['roles'], $card->get_config()['bridge_type'] ), 'no role has it by itself' );
same( null, $card->render_dashboard_widget( ROBIN ), 'nothing is drawn for somebody it is not for' );
ob_start();
$card->render_mobile_view( ROBIN );
same( '<div class="zprj-empty">Marketing is not open to this account.</div>', ob_get_clean(), 'and opened by hand it says so' );
$html = $card->render_dashboard_widget( SAM );
ok( false !== strpos( $html, 'data-mc-app="doorhangers"' ) && true === $GLOBALS['page']['zjobMarketingCard']['line'], 'drawn, with the line that says what is out now' );
$GLOBALS['no_app'][ SAM . ':projects' ] = true;
$card->render_dashboard_widget( SAM );
same( false, $GLOBALS['page']['zjobMarketingCard']['line'], 'without it for somebody who does not hold Projects' );

finish();
