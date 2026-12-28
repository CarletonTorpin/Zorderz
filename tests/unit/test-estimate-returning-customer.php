<?php
/**
 * A returning customer's record in the billing system, brought up to date by their new estimate (ZEST_Returning_Client).
 *
 *   1. the rule by itself: what is written, and what never is
 *   2. off, as it ships: no request more, nothing written
 *   3. on: the record first, then the estimate; one request when there is nothing to write
 *   4. an estimate that goes in later than it was made only fills what is missing
 *   5. while the billing system does not answer: it follows, before the estimate, and the later word stays
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-returning-customer.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-away-bed.php';
$site->copies();

/* 1. the rule */

$rec  = array( 'id' => 7, 'fname' => 'Morgan', 'lname' => 'Example', 'email' => 'morgan@example.com', 'mob_phone' => '555-555-0101', 'p_street' => '1 First Street', 'p_street2' => '', 'p_city' => 'Springfield', 'p_province' => 'NY', 'p_code' => '10001', 'vis_state' => 0 );
$said = array( 'fname' => 'Morgan', 'lname' => 'Example', 'email' => 'morgan@example.com', 'mob_phone' => '555-555-0101', 'p_street' => '1 First Street', 'p_street2' => '', 'p_city' => 'Springfield', 'p_province' => 'NY', 'p_code' => '10001', 'organization' => '' );
$rule = static function ( array $s, array $r = array(), bool $older = false ) use ( $rec, $said ): array { return ZEST_Returning_Client::update_of( $s + $said, $r + $rec, $older ); };
is_same( array(), $rule( array() ), 'the same: nothing' );
is_same( array(), $rule( array( 'fname' => 'MORGAN', 'p_street' => '1 first st.', 'mob_phone' => '+1 (555) 555-0101' ) ), 'the same written another way: nothing' );
is_same( array( 'p_street' => '20 Oak Avenue', 'p_code' => '10002' ), $rule( array( 'p_street' => '20 Oak Avenue', 'p_code' => '10002' ) ), 'another address: what differs of it' );
is_same( array(), $rule( array( 'p_street' => '', 'p_city' => 'Northtown', 'p_code' => '20001' ) ), 'an address without a street says nothing' );
is_same( array(), $rule( array( 'mob_phone' => '555-555-0199' ) ), 'a number is never written over' );
is_same( array( 'mob_phone' => '555-555-0199' ), $rule( array( 'mob_phone' => '555-555-0199' ), array( 'mob_phone' => '' ) ), 'but where there is none' );
is_same( array(), $rule( array(), array( 'mob_phone' => '', 'home_phone' => '555 555 0101' ) ), 'nor one that is there in another box' );
is_same( array(), $rule( array( 'mob_phone' => 'ring' ), array( 'mob_phone' => '' ) ), 'nor something that is no number' );
is_same( array( 'p_street2' => '555-555-0199' ), $rule( array( 'mob_phone' => '555-555-0199', 'p_street2' => '555-555-0199' ), array( 'p_street2' => '555-555-0101' ) ), 'the second line, where the business keeps the phone there' );
is_same( array(), $rule( array( 'mob_phone' => '555-555-0199', 'p_street2' => '555-555-0199' ), array( 'p_street2' => 'Apt 4' ) ), 'never over a flat number' );
is_same( array( 'fname' => 'Alex', 'lname' => 'Example' ), $rule( array( 'fname' => 'Alex' ) ), 'another first name of the same surname' );
is_same( array(), $rule( array( 'lname' => 'Sampleton' ) ), 'a surname the email address does not back renames nobody' );
is_same( array(), $rule( array( 'fname' => 'Alex', 'lname' => 'Sampleton' ) ), 'and no first name goes there alone' );
is_same( array( 'fname' => 'Morgan', 'lname' => 'Sampleton' ), $rule( array( 'lname' => 'Sampleton', 'email' => 'm.sampleton@example.com' ) ), 'one it backs does' );
is_same( array(), $rule( array( 'lname' => 'Zampleton', 'email' => 'msampleton@example.com' ), array( 'lname' => 'Sampleton' ) ), 'a letter misread is put right by it: nothing to write' );
is_same( array( 'fname' => 'Mary Ann', 'lname' => 'Example' ), $rule( array( 'fname' => 'Mary Ann' ), array( 'fname' => '', 'lname' => '' ) ), 'a record without a name gets one' );
is_same( array(), $rule( array( 'fname' => 'Example', 'lname' => 'Works' ), array( 'fname' => '', 'lname' => '', 'organization' => 'Example Works' ) ), 'not when it is the company\'s' );
is_same( array(), $rule( array( 'fname' => 'Mary', 'lname' => 'Ann Example' ), array( 'fname' => 'Mary Ann' ) ), 'one name cut in two ways' );
is_same( array(), $rule( array( 'fname' => 'Alex', 'mob_phone' => '555-555-0199', 'p_street' => '20 Oak Avenue' ), array(), true ), 'an older estimate changes nothing' );
is_same( array( 'mob_phone' => '555-555-0101', 'p_street' => '1 First Street' ), $rule( array(), array( 'mob_phone' => '', 'p_street' => '' ), true ), 'it fills what is missing' );
is_same( array(), $rule( array( 'p_street' => '20 Oak Avenue' ), array( 'vis_state' => 2 ) ), 'an archived record is left alone' );
is_same( array( 'Zample', true ), ZEST_Returning_Client::surname( 'Zample', 'jzample@example.com' ), 'the address backs a spelling' );
is_same( array( 'MacSample', true ), ZEST_Returning_Client::surname( 'MasSample', 'macsample@example.com' ), 'and corrects one letter, the capitals kept' );
is_same( array( 'Example', false ), ZEST_Returning_Client::surname( 'Example', '' ), 'none: nothing is known' );

$asked = static function (): array {
	static $n = 0;
	$out = array_map( static function ( $r ) { return $r[0] . ' ' . preg_replace( '/\d+/', '#', (string) preg_replace( '~\?.*~', '', $r[1] ) ); }, array_slice( ZDZ_Test_FB::$log, $n ) );
	$n   = count( ZDZ_Test_FB::$log );
	return array_values( array_filter( $out, static function ( $r ) { return false !== strpos( $r, 'client' ) || 0 === strpos( $r, 'POST' ); } ) );
};
$who   = static function ( string $mail, array $c = array() ): array { return array( 'customer_email' => $mail, 'customer_name' => 'Riley Example', 'customer' => $c + array( 'first_name' => 'Riley', 'last_name' => 'Example', 'email' => $mail, 'phone' => '555-555-0110', 'street' => '7 Oak Street', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ) ); };
$there = static function ( array $r ): array { $c = ZDZ_Test_FB::$clients[ (int) row( $r )['billing_cust_id'] ]; return array( $c['p_street'] ?? '', $c['p_code'] ?? '', $c['mob_phone'] ?? '' ); };
$moved = array( 'street' => '20 Birch Street', 'zip' => '10002', 'phone' => '555-555-0119' );

/* 2. off */

$r = make( $who( 'riley@example.com' ) );
$asked();
$r = make( $who( 'riley@example.com', $moved ) );
$plain = $asked();
is_same( array( '7 Oak Street', '10001', '555-555-0110' ), $there( $r ), 'off: the record stays as it is' );
is_same( 0, count( ZDZ_Test_FB::asked( 'PUT /users' ) ), 'and nothing is written' );

/* 3. on */

update_option( ZEST_Returning_Client::OPTION, 'update' );
$r  = make( $who( 'riley@example.com', $moved ) );
$is = $asked();
is_same( array( '20 Birch Street', '10002', '555-555-0110' ), $there( $r ), 'on: the new address, and the number that was there' );
is_same( 2, count( $is ) - count( $plain ), 'one question and one write more' );
$post = array_keys( array_filter( $is, static function ( $l ) { return 0 === strpos( $l, 'POST' ); } ) );
$put  = array_keys( array_filter( $is, static function ( $l ) { return 0 === strpos( $l, 'PUT' ) && false !== strpos( $l, 'client' ); } ) );
is_same( array( 1, true ), array( count( $put ), $put[0] < end( $post ) ), 'before the estimate is made' );
make( $who( 'riley@example.com', $moved ) );
is_same( 1, count( $asked() ) - count( $plain ), 'nothing to write: only the question' );
$n = count( ZDZ_Test_FB::$clients );
make( $who( 'new-one@example.com' ) );
is_same( array( $n + 1, count( ZDZ_Test_FB::asked( 'PUT /users' ) ) ), array( count( ZDZ_Test_FB::$clients ), 1 ), 'a new customer is made as ever' );
$asked();

ZDZ_Test_FB::$says = array( 'PUT /users' => array( 503, 'busy' ) );
$r = make( $who( 'riley@example.com', array( 'street' => '30 Elm Street' ) ) );
is_same( array( true, false ), array( $r['ok'], $r['local'] ), 'a record that cannot be written holds no estimate up' );
is_same( '20 Birch Street', $there( $r )[0], 'and stays as it was' );
back();

/* 4. later than it was made */

ZDZ_Test_FB::$says = array( 'POST /estimates' => 'down' );
$r = make( $who( 'riley@example.com', array( 'street' => '40 Elm Street' ) ) );
back();
is_same( true, $r['local'], 'this one stayed here' );
$c = array_key_first( array_filter( ZDZ_Test_FB::$clients, static function ( $c ) { return 'riley@example.com' === ( $c['email'] ?? '' ); } ) );
is_same( '40 Elm Street', ZDZ_Test_FB::$clients[ $c ]['p_street'], 'their word was the latest then' );
ZDZ_Test_FB::$clients[ $c ]['p_street'] = '50 Pine Street';
$GLOBALS['zdz_test_current_user'] = ALEX;
$r2 = ZEST_Dashboard::to_billing( row( $r ), ALEX );
is_same( array( true, '50 Pine Street' ), array( '' !== (string) $r2['row']['billing_doc_id'], ZDZ_Test_FB::$clients[ $c ]['p_street'] ), 'approved later: what somebody typed there since stays' );

/* 5. an outage */

ZEST_Desk::$mailer = static function () { return true; };
ZEST_Desk_Catchup::set( true );
ZEST_Away::set( true );
$copy = static function () use ( $c ): void { ZEST_Client_Index::upsert_many( array( array( 'id' => $c ) + ZDZ_Test_FB::$clients[ $c ] ) ); };
$copy();
$gone = static function (): void { away(); $GLOBALS['site']->later(); ZEST_Away::answers(); };
$gone();
$r = make( $who( 'riley@example.com', array( 'street' => '60 Cedar Street' ) ) );
is_same( array( true, true ), array( $r['ok'], ZEST_Away_Client::any() ), 'made, and their address waits' );
back();
$asked();
$k = count( ZDZ_Test_FB::$clients );
line();
is_same( array( '60 Cedar Street', $k, (string) $c, 'done' ), array( ZDZ_Test_FB::$clients[ $c ]['p_street'], count( ZDZ_Test_FB::$clients ), row( $r )['billing_cust_id'], rec( $r )['state'] ), 'it answers: their record, and the estimate on it' );
$is   = $asked();
$post = array_search( 'POST', array_map( static function ( $l ) { return substr( $l, 0, 4 ); }, $is ), true );
$put  = array_search( 'PUT ', array_map( static function ( $l ) { return substr( $l, 0, 4 ); }, $is ), true );
is_same( true, false !== $put && false !== $post && $put < $post, 'the record first: ' . implode( ', ', $is ) );

$copy();
$gone();
make( $who( 'riley@example.com', array( 'street' => '70 Maple Street' ) ) );
ZDZ_Test_FB::$clients[ $c ]['p_street'] = '80 Willow Street';
back();
line();
ZEST_Later::run();
is_same( '80 Willow Street', ZDZ_Test_FB::$clients[ $c ]['p_street'], 'somebody typed another one there meanwhile: it stays' );

$copy();
$gone();
$n = count( ZDZ_Test_FB::$log );
make( $who( 'riley@example.com', array( 'street' => '80 Willow Street' ) ) );
is_same( false, ZEST_Away_Client::any(), 'nothing new: nothing waits' );
$twin = array( 'id' => 990001, 'email' => 'riley@example.com', 'fname' => 'Riley', 'lname' => 'Twin', 'vis_state' => 0 );
ZEST_Client_Index::upsert_many( array( $twin ) );
make( $who( 'riley@example.com', array( 'street' => '90 Aspen Street' ) ) );
is_same( false, ZEST_Away_Client::any(), 'two customers with this address: nobody is guessed' );
back();

done();
