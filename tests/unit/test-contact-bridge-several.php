<?php
/**
 * The contact card: which customer a spoken name means (ZDZ_Contact_Bridge over a billing system and a CRM kept in memory).
 *
 *   1. everybody found is ranked by closeness: a hit that only sounds alike never stands in for the right one, one single
 *      hit with another name is nobody, and one customer entered twice is one;
 *   2. several of one name: the person is asked for the first name, and no one's town is shown;
 *   3. a record that only speaks of somebody never hands out its phone as theirs;
 *   4. the CRM fills gaps for the same person only.
 *
 * Standalone (its own PHP process). Invented names only.
 * Run: php tests/unit/test-contact-bridge-several.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ZDZ_REST_NS', 'zorderz/v1' );

/** The billing system: its clients, found the way it finds them (every word, in any name field). */
final class ZDZ_Core_FreshBooks {
	public static $clients = array();
	public static $asked   = array();
	public function is_configured(): bool { return true; }
	public function get_clients( array $q ): array {
		$words         = array_filter( explode( ' ', strtolower( $q['search[user_like]'] ) ) );
		$old           = 2 === ( $q['search[vis_state]'] ?? 0 );
		self::$asked[] = $q['search[user_like]'] . ( $old ? ' (archived)' : '' );
		$hit = array_values( array_filter( self::$clients, static function ( $c ) use ( $words, $old ) {
			$hay = strtolower( $c['fname'] . ' ' . $c['lname'] . ' ' . ( $c['organization'] ?? '' ) );
			foreach ( $words as $w ) {
				if ( false === strpos( $hay, $w ) ) { return false; }
			}
			return $old === ! empty( $c['old'] );
		} ) );
		return array( 'response' => array( 'result' => array( 'clients' => $hit ) ) );
	}
	public function get_client_invoices( $id, $days ): array { return array(); }
}
final class ZDZ_Core_Nutshell {
	public static $rows = array();
	public function is_configured(): bool { return true; }
	public function rpc_call( $m, $a ): array { return self::$rows; }
}
$GLOBALS['zdz_test_options'] = array( 'zdz_name_homophones' => array( 'surnames' => array( array( 'spellings' => array( 'Quinn', 'Kwin' ) ) ), 'given_names' => array( array( 'spellings' => array( 'Robin', 'Robyn' ) ) ) ) );
function get_option( $k, $d = false ) { return $GLOBALS['zdz_test_options'][ $k ] ?? $d; }
function get_current_user_id() { return 1; }
function user_can( $u, $c ) { return true; }
require __DIR__ . '/../bootstrap-unit.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-name-match.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-contact-bridge.php';

ini_set( 'error_log', '/dev/null' );
$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want ) . "\n     got      " . json_encode( $got );
	}
}
function client( int $id, string $first, string $last, array $more = array() ): array {
	return $more + array( 'id' => $id, 'fname' => $first, 'lname' => $last, 'organization' => '', 'mob_phone' => '555-01' . $id, 'email' => 'c' . $id . '@example.com', 'p_city' => 'Springfield' );
}
/** What the card says for a name. */
function card( string $name, array $clients, array $crm = array() ): array {
	ZDZ_Core_FreshBooks::$clients = $clients;
	ZDZ_Core_FreshBooks::$asked   = array();
	ZDZ_Core_Nutshell::$rows      = $crm;
	return ZDZ_Contact_Bridge::lookup_for_zana( array( 'query' => $name ) );
}
function phone( array $r ): string { return (string) ( $r['contact']['phone'] ?? '' ); }

/* 1. closeness */
$casey = client( 10, 'Casey', 'Quinn' );
$robin = client( 11, 'Robin', 'Kwin' );
$r     = card( 'Robin Quinn', array( $casey, $robin ) );
is_same( '555-0111', phone( $r ), 'found under the other spelling, although the family name alone found somebody' );
$r = card( 'Casey Quinn', array( $casey, $robin ) );
is_same( '555-0110', phone( $r ), 'the name itself' );
is_same( array( 'Casey Quinn' ), ZDZ_Core_FreshBooks::$asked, 'and then no other spelling is asked for' );
$r = card( 'Morgan Quinn', array( $casey ) );
is_same( array( true, '', 'Casey Quinn' ), array( $r['closest_match'] ?? false, phone( $r ), $r['contact']['name'] ?? '' ), 'another first name: the closest, by name and town only' );
$r = card( 'Quinn', array( client( 12, 'Quinn', 'Devin' ) ) );
is_same( array( true, array() ), array( $r['needs_clarify'], $r['contact'] ), 'a single hit with another family name is nobody' );
is_same( '555-0113', phone( card( 'Riley Blake', array( client( 13, 'Riley', 'Blake' ), client( 14, 'Riley', 'Blake', array( 'email' => 'C13@example.com' ) ) ) ) ), 'entered twice with one email: one person' );
is_same( '555-0115', phone( card( 'Alex Devin', array( client( 15, 'Alex', 'Morgan-Devin' ) ) ) ), 'one of two family names' );
is_same( '555-0116', phone( card( 'Sample Bakery', array( client( 16, '', '', array( 'organization' => 'The Sample Bakery Co' ) ), client( 17, 'Sam', 'Bakery-Sample' ) ) ) ), 'a firm by its name' );
is_same( '555-0118', phone( card( 'Jordan Casey', array( client( 18, 'Jordan', 'Casey', array( 'old' => true ) ) ) ) ), 'an archived one, when no other answers' );

/* 2. several */
$r = card( 'Quinn', array( $casey, client( 20, 'Devin', 'Quinn', array( 'p_city' => 'Northtown' ) ) ) );
is_same( array( true, true, array(), 'Several customers are called "Quinn". What is the first name?' ), array( $r['success'], $r['needs_clarify'], $r['contact'], $r['message'] ), 'a family name that several have' );
$r = card( 'Casey Quinn', array( $casey, client( 21, 'Casey', 'Quinn', array( 'p_city' => 'Northtown' ) ) ), array( array( 'name' => 'Casey Quinn', 'phone' => '555-0199' ) ) );
is_same( array( true, array() ), array( $r['needs_clarify'], $r['contact'] ), 'two people of one name are never one, whatever the CRM knows' );
is_same( 1, preg_match( '/^Several customers fit "Casey Quinn"/', $r['message'] ), 'and it says so' );

/* 3. a record about somebody */
$about = client( 30, 'Neighbor of Robin', 'Blake' );
$r     = card( 'Robin Blake', array( $about ) );
is_same( array( true, '' ), array( $r['closest_match'] ?? false, phone( $r ) ), 'its phone is somebody else\'s' );
is_same( '555-0131', phone( card( 'Robin Blake', array( $about, client( 31, 'Robin', 'Blake' ) ) ) ), 'and it does not stand in the way of the person' );
is_same( '555-0130', phone( card( 'Neighbor of Robin Blake', array( $about ) ) ), 'asked for as it is written, it is the one' );

/* 4. the CRM */
$bare = client( 40, 'Sam', 'Casey', array( 'mob_phone' => '', 'email' => '' ) );
is_same( '555-0141', phone( card( 'Sam Casey', array( $bare ), array( array( 'name' => 'Sam Casey', 'phone' => '555-0141' ) ) ) ), 'fills what is missing' );
is_same( '', phone( card( 'Sam Casey', array( $bare ), array( array( 'name' => 'Alex Casey', 'phone' => '555-0142' ) ) ) ), 'never with another person\'s phone' );
is_same( '555-0143', phone( card( 'Alex Casey', array(), array( array( 'name' => 'Alex Casey', 'phone' => '555-0143' ) ) ) ), 'and answers alone when billing knows nobody' );

if ( $failed ) {
	echo count( $failed ) . ' of ' . $checks . " checks failed\n - " . implode( "\n - ", $failed ) . "\n";
	exit( 1 );
}
echo "OK ({$checks} checks)\n";
