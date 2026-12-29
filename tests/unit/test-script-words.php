<?php
/**
 * The sentences some scripts say (ZEST_Script_Words, ZPREP_Script_Words, ZRO_Script_Words): an English site sends none, a
 * site in another language sends the ones it says another way, before the script, and nothing in them can end the script.
 *
 * Standalone (its own PHP process): it stands in for WordPress' translations. Run: php tests/unit/test-script-words.php
 */

define( 'ABSPATH', __DIR__ );
$GLOBALS['own']  = array();
$GLOBALS['sent'] = array();
function __( $text, $domain = '' ) {
	return 'zorderz' === $domain ? ( $GLOBALS['own'][ $text ] ?? $text ) : $text;
}
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}
function wp_add_inline_script( $handle, $code, $where = 'after' ) {
	$GLOBALS['sent'][] = array( $handle, $code, $where );
	return true;
}

$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
require $apps . 'estimate/includes/class-zest-script-words.php';
require $apps . 'prep/includes/class-zprep-script-words.php';
require $apps . 'team-roles/includes/class-zro-script-words.php';

$bad = 0;
$ok  = 0;
function ok( $yes, string $what ): void {
	global $bad, $ok;
	if ( $yes ) {
		++$ok;
		return;
	}
	++$bad;
	echo "FAIL $what\n";
}

foreach ( array( 'ZEST_Script_Words' => 'zestWords', 'ZPREP_Script_Words' => 'zprepWords', 'ZRO_Script_Words' => 'zroWords' ) as $class => $name ) {
	$GLOBALS['own']  = array();
	$GLOBALS['sent'] = array();
	$class::send( 'a-script' );
	ok( array() === $GLOBALS['sent'], "$class: an English site sends nothing" );

	$words          = array_keys( $class::all() );
	$GLOBALS['own'] = array( $words[0] => 'Éxample </script> & "two"', $words[1] => $words[1], $words[2] => '' );
	$class::send( 'a-script' );
	ok( 1 === count( $GLOBALS['sent'] ) && 'a-script' === $GLOBALS['sent'][0][0] && 'before' === $GLOBALS['sent'][0][2], "$class: once, before the script" );
	$code = (string) ( $GLOBALS['sent'][0][1] ?? '' );
	ok( 0 === strpos( $code, "window.$name = {" ) && false === stripos( $code, '</script' ), "$class: under its own name, and no way out of the script" );
	$got = json_decode( rtrim( substr( $code, strlen( "window.$name = " ) ), ';' ), true );
	ok( array( $words[0] => 'Éxample </script> & "two"' ) === $got, "$class: only what is said another way" );
}

echo "$ok passed, $bad failed\n";
exit( $bad ? 1 : 0 );
