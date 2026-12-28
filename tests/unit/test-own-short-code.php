<?php
/**
 * A person's own short code, on lists and on paperwork.
 *
 *   1. a list shows a person's own code, and the first letters of their name only when they have none;
 *   2. a general word on paperwork (EA, NA, PO) is nobody, until somebody here has it as their own code: then it is them;
 *   3. a word the business reserved itself stays nobody, whoever has it;
 *   4. where a code is typed, it is said when the code is also such a word;
 *   5. the letters Commission and Leads match a code against stay the first letters of the name.
 *
 * Standalone (its own PHP process). Invented names only.
 * Run: php tests/unit/test-own-short-code.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ZDZ_REST_NS', 'zorderz/v1' );

final class WP_User {
	public $ID, $display_name, $user_email, $user_login = '', $roles;
	public function __construct( int $id, string $name, string $role ) {
		$this->ID           = $id;
		$this->display_name = $name;
		$this->user_email   = 'person' . $id . '@example.com';
		$this->roles        = array( $role );
	}
}
final class WP_REST_Request { public function get_param( $k ) { return ''; } }
final class ZDZ_User_Roles { public static function is_shared_device( $id ): bool { return 9 === (int) $id; } }

$GLOBALS['people'] = array( new WP_User( 1, 'Example Alex', 'zdz_sales' ), new WP_User( 2, 'Alex Morgan', 'zdz_sales' ), new WP_User( 3, 'Alex Morgan Blake', 'zdz_sales' ), new WP_User( 4, 'Éxample Álex', 'zdz_tech' ), new WP_User( 9, 'Shared Device', 'zdz_general' ) );
$GLOBALS['meta']   = array();
$GLOBALS['asked']  = 0;
$GLOBALS['conv']   = array();
$GLOBALS['words']  = null;
function get_option( $k, $d = false ) { return 'zdz_document_conventions' === $k ? $GLOBALS['conv'] : $d; }
function get_user_meta( $id, $k = '', $one = false ) { return $GLOBALS['meta'][ (int) $id ][ $k ] ?? ''; }
/** Everybody; or, for a question about their values, the ones who have one of them (letters as typed). */
function get_users( $q = array() ) {
	if ( empty( $q['meta_query'] ) ) {
		return $GLOBALS['people'];
	}
	$GLOBALS['asked']++;
	$hit = array();
	foreach ( $GLOBALS['people'] as $p ) {
		foreach ( $q['meta_query'] as $c ) {
			if ( is_array( $c ) && in_array( get_user_meta( $p->ID, $c['key'] ), $c['value'], true ) ) {
				$hit[ $p->ID ] = $p->ID;
			}
		}
	}
	return array_values( $hit );
}
function apply_filters( $tag, $v ) { return 'zdz_doc_reserved_tokens' === $tag && $GLOBALS['words'] ? array_merge( (array) $v, $GLOBALS['words'] ) : $v; }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function rest_ensure_response( $r ) { return $r; }
function get_current_user_id() { return 1; }
function user_can( $u, $c ) { return false; }
function is_email( $e ) { return (bool) strpos( $e, '@' ); }
require __DIR__ . '/../bootstrap-unit.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-salesperson-code.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-doc-conventions.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-party.php';

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want ) . "\n     got      " . json_encode( $got );
	}
}
function again( array $meta, array $conv = array() ): void {
	$GLOBALS['meta'] = $meta;
	$GLOBALS['conv'] = $conv;
	ZDZ_Doc_Conventions::flush();
	$m = new ReflectionProperty( 'ZDZ_Party', 'memo' );
	$m->setAccessible( true );
	$m->setValue( null, array() );
}
function codes( string $line ): array { return ZDZ_Doc_Conventions::parse_location_line( $line )['party_codes']; }

/* 1. Lists. */
again( array( 3 => array( 'zdz_user_initials' => 'amb' ), 2 => array( 'zl_salesperson_code' => 'NORTH-EAST', 'zdz_party_code' => 'AX' ) ) );
is_same( 'AMB', ZDZ_Salesperson_Code::shown( 3, 'Alex Morgan Blake' ), 'the own code, in capitals' );
is_same( 'AM', ZDZ_Salesperson_Code::shown( 2, 'Alex Morgan' ), 'a code too long for a badge is not shown as one' );
is_same( 'ÉÁ', ZDZ_Salesperson_Code::shown( 4, ' Éxample  Álex ' ), 'two letters, with their accents' );
is_same( '?', ZDZ_Salesperson_Code::shown( 0, '' ), 'nobody' );
$rows = ZDZ_Party::selectable_people();
is_same( array( 'AM', 'AMB' ), array( $rows[2]['initials'], $rows[2]['shown'] ), 'what a code is matched against stays; what a list shows is the own code' );
is_same( array( 'EA', 'AM', 'AMB', 'ÉÁ' ), array_column( ZDZ_Party::rest_people( new WP_REST_Request() )['people'], 'initials' ), 'two people with the same first letters can be told apart in a picker' );
is_same( array( 'id', 'name', 'initials', 'role' ), array_keys( ZDZ_Party::rest_people( new WP_REST_Request() )['people'][0] ), 'a browser gets no second pair of letters' );

/* 2. A general word. */
again( array( 2 => array( 'zdz_user_initials' => 'AM' ) ) );
is_same( array(), codes( 'Springfield - (EA)' ), 'nobody has it: a word' );
is_same( array( 'AM' ), codes( 'Springfield - (AM & NA)' ), 'the person beside it stays' );
again( array( 1 => array( 'zdz_user_initials' => 'ea' ) ) );
$GLOBALS['asked'] = 0;
is_same( array( 'EA' ), codes( 'Springfield - (EA)' ), 'somebody has it: them' );
is_same( array(), codes( 'Springfield - (NA)' ), 'and only that word' );
is_same( 1, $GLOBALS['asked'], 'the people are asked once a request' );
foreach ( array( 'zdz_salesperson_initials', 'zl_salesperson_code', 'zdz_party_code' ) as $k ) {
	again( array( 1 => array( $k => 'EA' ) ) );
	is_same( array( 'EA' ), codes( 'Springfield - (EA)' ), 'typed in ' . $k );
}
again( array( 9 => array( 'zdz_user_initials' => 'EA' ) ) );
is_same( array(), codes( 'Springfield - (EA)' ), 'the shared device is nobody' );

/* 3. The business's own words. */
$own = array( 'initials' => array( 'parse' => array( 'reserved_tokens' => array( 'sp', 'EA' ) ) ) );
again( array( 1 => array( 'zdz_user_initials' => 'EA' ), 2 => array( 'zdz_user_initials' => 'SP' ) ), $own );
is_same( array( array(), array() ), array( codes( 'Springfield - (EA)' ), codes( 'Springfield - (SP)' ) ), 'reserved by the business: nobody, whoever has it' );
$GLOBALS['words'] = array( 'PO' );
again( array( 1 => array( 'zdz_user_initials' => 'PO' ) ) );
is_same( array(), codes( 'Springfield - (PO)' ), 'also by the filter' );
$GLOBALS['words'] = null;

/* 4. What is said where it is typed. */
again( array(), $own );
is_same( true, false !== strpos( ZDZ_Doc_Conventions::code_warning( ' na ' ), 'NA is also a word on paperwork' ), 'a general word' );
is_same( true, false !== strpos( ZDZ_Doc_Conventions::code_warning( 'EA' ), 'no estimate or invoice can be credited by it' ), 'one the business reserved' );
is_same( array( '', '' ), array( ZDZ_Doc_Conventions::code_warning( 'AM' ), ZDZ_Doc_Conventions::code_warning( '' ) ), 'nothing for any other code' );
is_same( true, isset( ZDZ_Doc_Conventions::code_warnings()['SP'], ZDZ_Doc_Conventions::code_warnings()['PO'] ), 'the page has them all' );

/* Words written in capitals stay in capitals, whoever has them. */
again( array( 1 => array( 'zdz_user_initials' => 'EA' ), 3 => array( 'zdz_user_initials' => 'AMB' ) ) );
is_same( array(), array_diff( array( 'EA', 'PO', 'AMB', 'AM' ), ZDZ_Doc_Conventions::preserve_tokens() ), 'casing keeps them' );

if ( $failed ) {
	echo "FAILED\n - " . implode( "\n - ", $failed ) . "\n";
	exit( 1 );
}
echo "OK ($checks checks)\n";
