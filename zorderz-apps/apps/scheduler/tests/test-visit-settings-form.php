<?php
/**
 * Schedule: the "Booked visits" form on the settings page.
 *
 *   - Every box shows its default as a placeholder and is empty until somebody fills it; words are escaped.
 *   - Only an administrator with the form's own nonce saves it.
 *   - A wrong value is refused with its reason and the rest are saved; an empty form keeps nothing, so every default
 *     is back.
 *   - How often the sheet's first proposal was kept is said once something was booked.
 *
 * Runs in its own process, with small stand-ins for wp-admin.
 * Run: php zorderz-apps/apps/scheduler/tests/test-visit-settings-form.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;   // a test, not a page
}
error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 4 );
require $root . '/tests/bootstrap-unit.php';

final class Stopped extends Exception {}
function register_activation_hook( ...$a ) { return true; }
function register_deactivation_hook( ...$a ) { return true; }
function wp_die( $m = '' ) { throw new Stopped( (string) $m ); }
function check_admin_referer( $action = -1 ) {
	if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce:' . $action ) {
		throw new Stopped( 'nonce' );
	}
	return 1;
}
function wp_nonce_field( $action = -1 ) { echo '<input type="hidden" name="_wpnonce" value="nonce:' . $action . '">'; }
function map_deep( $v, $cb ) { return is_array( $v ) ? array_map( static function ( $x ) use ( $cb ) { return map_deep( $x, $cb ); }, $v ) : $cb( $v ); }
function add_settings_error( $s, $code, $msg, $type = 'error' ) { $GLOBALS['said'][ $type ][] = $msg; }
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'selected' ) ) {
	function selected( $a, $b = true ) { echo $a === $b ? ' selected' : ''; }
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $a, $b = true ) { echo $a === $b ? ' checked' : ''; }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
require $root . '/zorderz-apps/apps/scheduler/app.php';
foreach ( array( 'visits', 'booking' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $f . '.php';
}

$pass = 0;
$fail = 0;
function ok( bool $c, string $m ): void {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		echo "  ok   $m\n";
	} else {
		$fail++;
		echo "  FAIL $m\n";
	}
}
function fresh( array $options = array(), int $uid = 1 ): void {
	$GLOBALS['zdz_test_options']      = $options;
	$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ) );
	$GLOBALS['zdz_test_current_user'] = $uid;
	$GLOBALS['said']                  = array();
	ZSCH_Visits::flush();
}
/** Press Save with this in the form; what stopped it, or ''. */
function save( array $form, string $nonce = 'nonce:zsch_visits' ): string {
	$_POST = array( 'zsch_visits_save' => '1', '_wpnonce' => $nonce, 'zsch_visits' => $form );
	try {
		ZSCH_Visits::maybe_save();
	} catch ( Stopped $e ) {
		return 'stopped: ' . $e->getMessage();
	}
	return '';
}
function form(): string {
	ob_start();
	ZSCH_Visits::render_panel();
	return (string) ob_get_clean();
}
function box( string $html, string $name ): array {
	preg_match( '/<input[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*>/', $html, $m );
	preg_match( '/ value="([^"]*)"/', $m[0] ?? '', $v );
	preg_match( '/ placeholder="([^"]*)"/', $m[0] ?? '', $p );
	return array( $v[1] ?? null, $p[1] ?? null );
}

echo "The form\n";
fresh();
$h = form();
ok( array( '', 'Install' ) === box( $h, 'zsch_visits[kinds][install][label]' ) && array( '', 'Book a visit' ) === box( $h, 'zsch_visits[kinds][visit][book]' ), 'nothing set: empty boxes that show the default words' );
ok( array( '', '06:00' ) === box( $h, 'zsch_visits[times][first]' ) && array( '', '19:00' ) === box( $h, 'zsch_visits[times][last]' ) && array( '', '400' ) === box( $h, 'zsch_visits[ahead_days]' ), 'and the default times and days ahead' );
ok( 0 === substr_count( $h, ' checked' ) && 1 === substr_count( $h, ' selected' ) && false !== strpos( $h, '<option value="30"  selected>' ), 'no day ticked, every 30 minutes' );
ok( false === strpos( $h, 'first time the sheet offered' ), 'nothing booked: nothing is counted' );
fresh( array( 'zsch_visits' => array( 'kinds' => array( 'install' => array( 'label' => 'Fit & "finish"' ) ), 'installer_roles' => array( 'zdz_tech', 'zdz_mfg' ) ) ) );
$h = form();
ok( 'Fit &amp; &quot;finish&quot;' === box( $h, 'zsch_visits[kinds][install][label]' )[0], 'the business\'s own words, escaped' );
ok( 2 === substr_count( $h, 'name="zsch_visits[installer_roles][]"' ), 'a setting the form does not show is carried through it' );

echo "Saving\n";
$form = array(
	'kinds'      => array( 'install' => array( 'label' => ' Fitting ', 'book' => '', 'minutes' => '90' ), 'visit' => array( 'label' => '', 'book' => '', 'minutes' => '' ) ),
	'times'      => array( 'first' => '07:00', 'last' => '15:00', 'step_minutes' => '15' ),
	'days'       => array( '1', '3' ),
	'ahead_days' => '60',
);
fresh();
ok( '' === save( $form ) && array( 'Booked visits saved.' ) === ( $GLOBALS['said']['updated'] ?? array() ), 'an administrator saves it' );
ok( array( 'kinds' => array( 'install' => array( 'label' => 'Fitting', 'minutes' => 90 ) ), 'times' => array( 'step_minutes' => 15, 'first' => '07:00', 'last' => '15:00' ), 'days' => array( 1, 3 ), 'ahead_days' => 60 ) === get_option( 'zsch_visits' ), 'and only what was filled in is kept' );
$h = form();
ok( 2 === substr_count( $h, ' checked' ) && 'Fitting' === box( $h, 'zsch_visits[kinds][install][label]' )[0], 'the form shows it again' );
save( array( 'times' => array( 'first' => '15:00', 'last' => '07:00', 'step_minutes' => '30' ), 'ahead_days' => '2', 'days' => array( '5' ) ) );
ok( array( 'times' => array( 'step_minutes' => 30 ), 'days' => array( 5 ) ) === get_option( 'zsch_visits' ) && 2 === count( $GLOBALS['said']['error'] ?? array() ), 'a wrong value is refused with its reason, and the rest are saved' );
save( array() );
ok( false === get_option( 'zsch_visits', false ) && 'Install' === ZSCH_Visits::label( 'install' ), 'an empty form keeps nothing: every default is back' );

echo "Who may\n";
fresh( array(), 2 );
ok( 0 === strpos( save( $form ), 'stopped' ) && false === get_option( 'zsch_visits', false ), 'nobody but an administrator' );
fresh();
ok( 'stopped: nonce' === save( $form, 'nonce:other' ) && false === get_option( 'zsch_visits', false ), 'and only from this form' );
$_POST = array( 'zsch_visits' => $form );
ZSCH_Visits::maybe_save();
ok( false === get_option( 'zsch_visits', false ), 'another form on the page saves nothing here' );

echo "What was proposed\n";
$one = static function ( $shown, $chosen ) {
	return array( 'shown' => array( 'date' => '2030-01-07', 'start' => $shown ), 'chosen' => array( 'date' => '2030-01-07', 'start' => $chosen ) );
};
fresh( array( 'zsch_suggestion_log' => array( $one( '09:00', '09:00' ), $one( '09:00', '10:00' ), array( 'shown' => null, 'chosen' => array() ) ) ) );
ok( false !== strpos( form(), 'was kept for 1 of the last 2 visits booked' ), 'how often the first time offered was kept' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
