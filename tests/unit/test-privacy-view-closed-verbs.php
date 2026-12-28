<?php
/**
 * An app that an account in Privacy View may use only inside the app itself stays closed to the chat and to every other
 * caller of the registry: ZDZ_Capabilities::why_not() asks ZDZ_Privacy_View::verb_app_closed() for each verb that needs its
 * app, before the general "may this person open the app", and answers "app". Everyone else, and a verb that needs no app,
 * is untouched. In a PHP of its own, because the Privacy View class here is a stand-in.
 *
 * Run: php tests/unit/test-privacy-view-closed-verbs.php
 */
require dirname( __DIR__ ) . '/bootstrap-unit.php';
require __DIR__ . '/support/privacy-stubs.php';

class ZDZ_Privacy_View {
	public static $asked = array();
	public static function is_on( $uid = null ) { return 5 === (int) ( $uid ?? get_current_user_id() ); }
	public static function verb_app_closed( $app, $uid ) {
		self::$asked[] = array( $app, $uid );
		return 5 === $uid && 'surveys' === $app;
	}
}
require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-hierarchy.php';
require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-capabilities.php';

$pass = 0;
$fail = 0;
function ok( bool $c, string $m ): void {
	global $pass, $fail;
	$c ? $pass++ : $fail++;
	echo ( $c ? '  ok    ' : '  FAIL  ' ) . $m . "\n";
}

$ran = new ArrayObject();
$GLOBALS['zdz_test_user_roles'] = array( 5 => array( 'zdz_operator' ), 6 => array( 'zdz_operator' ), 8 => array( 'subscriber' ) );
$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = function ( $caps ) use ( $ran ) {
	$verb = function ( string $app, bool $needs ) use ( $ran ) {
		return array( 'tier' => 'staff', 'side_effect' => false, 'app' => $app, 'needs_app' => $needs, 'provider' => 'unit', 'callback' => function () use ( $ran, $app ) {
			$ran[] = $app;
			return array( 'success' => true );
		} );
	};
	return array( 'surveys.lookup' => $verb( 'surveys', true ), 'jobs.lookup' => $verb( 'jobs', true ), 'surveys.about' => $verb( 'surveys', false ) );
};
ZDZ_Capabilities::flush();

ok( 'app' === ZDZ_Capabilities::why_not( 'surveys.lookup', 5 ), 'the account may not use the app\'s verb from outside it' );
ok( array( array( 'surveys', 5 ) ) === ZDZ_Privacy_View::$asked, 'asked once, with the verb\'s app and the person' );
ok( 'app' !== ZDZ_Capabilities::why_not( 'jobs.lookup', 5 ), 'another app\'s verb is its own question' );
ZDZ_Privacy_View::$asked = array();
ok( '' === ZDZ_Capabilities::why_not( 'surveys.about', 5 ) && array() === ZDZ_Privacy_View::$asked, 'a verb that needs no app is not asked about' );
ok( '' === ZDZ_Capabilities::why_not( 'surveys.lookup', 6 ), 'everyone else as before' );
ZDZ_Privacy_View::$asked = array();
ok( 'tier' === ZDZ_Capabilities::why_not( 'surveys.lookup', 8 ) && array() === ZDZ_Privacy_View::$asked, 'and a role too low is refused first, as before' );

$GLOBALS['zdz_test_current_user'] = 5;
$r = ZDZ_Capabilities::invoke( 'surveys.lookup', array() );
ok( ! empty( $r['denied'] ) && 0 === count( $ran ), 'nothing runs' );
$GLOBALS['zdz_test_current_user'] = 6;
$r = ZDZ_Capabilities::invoke( 'surveys.lookup', array() );
ok( empty( $r['denied'] ) && 1 === count( $ran ), 'for everyone else it does' );

echo "RESULT: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
