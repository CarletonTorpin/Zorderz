<?php
/**
 * A note written at a yard sign, a trailer or a door-hanger walk (ZNOTE_Mkt): kept with it beside its job, read by whoever
 * may see the item as the app that owns it says, on the Today list of the item's own person, and closed whenever nobody
 * answers.
 *
 * Stand-alone (its own PHP process). Run: php tests/unit/test-notes-marketing.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/notes-env.php';
global $wpdb;

$fix = array( 'lat' => '40.11', 'lng' => '-88.2', 'acc' => '8' );

/* ================================================================== nobody answers */

$r = ask( 9, 'znote_add', array( 'body' => 'At the corner' ) + $fix );
check( $r->ok && '' === row_of( $r->data['note']['id'] )['mkt_ref'] && null === $r->data['note']['mkt'], 'with no marketing app the note is saved, with no tag' );
check( 404 === ask( 9, 'znote_for_mkt', array( 'key' => 'signs:13' ) )->status, '... and there is no list for an item' );

NT_Jobs::on();
NT_Marketing::on();
$A = NT_Jobs::add( 1, array( 'open' => array( 7, 8, 12, 20 ), 'on' => array( 7, 8, 12 ) ) );
NT_Marketing::$items = array(
	'signs:13'  => array( 'label' => 'Yard signs · Example Lane', 'see' => array( 8, 20 ), 'mine' => array( 8 ) ),
	'signs:14'  => array( 'label' => 'Yard signs · Maple and Oak', 'see' => array( 8, 20 ), 'mine' => array( 8 ) ),
	'trailer:3' => array( 'label' => 'The trailer', 'see' => array( 8, 20 ), 'mine' => array() ),
	'hangers:7' => array( 'label' => 'Door hangers · Northtown', 'see' => array( 9, 20 ), 'mine' => array( 9 ) ),
);
$sign = static function ( string $key, $m ) { return array( 'key' => $key, 'kind' => strtok( $key, ':' ), 'm' => $m, 'area' => false ); };
$walk = array( 'key' => 'hangers:7', 'kind' => 'hangers', 'm' => 0, 'area' => true );
$at   = static function ( int $uid, array $here, array $more = array() ) use ( $fix ) { NT_Marketing::$here = $here; return row_of( note( $uid, 'Written here', $more + $fix ) ); };

/* ================================================================== the tag */

NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'here', 'sure' => true ) );
NT_Marketing::$here = array( $sign( 'signs:13', 10.4 ) );
$r = ask( 7, 'znote_add', array( 'body' => 'The sign leans' ) + $fix );
$oak = (int) $r->data['note']['id'];
$row = row_of( $oak );
check( $A === $row['anchor_id'] && 'signs:13' === $row['mkt_ref'] && 'here' === $row['mkt_why'] && 10 === (int) $row['mkt_m'], 'at a sign in front of a customer\'s house: on that job, and with the sign beside it', $row );
check( array() === $r->data['ask'], '... with no question' );
$v = $r->data['note']['mkt'];
check( '' === $v['key'] && false === $v['seen'] && 'A yard sign out here' === $v['label'] && 'yard signs' === $v['word'], 'a writer who may not see the sign is told only what kind of thing it was', $v );
check( '33 ft' === $v['away'], '... and how far, in the business\'s units', $v );
update_option( 'zdz_business_profile', array( 'locale' => array( 'units' => 'metric' ) ) );
ZDZ_Business_Profile::flush();
check( '10 m' === ZNOTE_Mkt::distance_words( 10 ), '... metres where the business measures in them' );
delete_option( 'zdz_business_profile' );
ZDZ_Business_Profile::flush();
NT_Jobs::$cands = array();

$row = $at( 9, array( $sign( 'signs:14', 3 ), $walk ) );
$corner = (int) $row['id'];
check( '' === $row['anchor_kind'] && 'signs:14' === $row['mkt_ref'], 'a sign inside a walk\'s area: the sign, which is more particular', $row );
check( 'signs:14' === $at( 9, array( $sign( 'signs:13', 12 ), $sign( 'signs:14', 6 ) ) )['mkt_ref'], 'two near: the nearer' );
check( 'signs:13' === $at( 9, array( $sign( 'trailer:3', 6 ), $sign( 'signs:13', 6 ) ) )['mkt_ref'], 'two as near: the same one every time' );
$row = $at( 9, array( $walk ) );
check( 'hangers:7' === $row['mkt_ref'] && null === $row['mkt_m'], 'inside the area of their own walk: the walk, with no distance', $row );
check( '' === $at( 8, array( $walk ) )['mkt_ref'] && '' === $at( 20, array( $walk ) )['mkt_ref'], 'anyone else inside it, an owner included: no tag (a neighbourhood says nothing about their note)' );
check( '' === $at( 9, array( $sign( 'signs:13', 5 ) ), array( 'acc' => '120' ) )['mkt_ref'], 'a vague fix decides nothing' );
check( '' === $at( 9, array( $sign( 'signs:13', 5 ) ), array( 'acc' => '' ) )['mkt_ref'], '... nor one whose accuracy is not known' );
NT_Marketing::$asked = 0;
note( 9, 'No place' );
check( 0 === NT_Marketing::$asked, 'with no fix the apps are not even asked' );
foreach ( array( array( 'key' => 'signs:0', 'm' => 1 ), array( 'key' => 'SIGNS:1', 'm' => 1 ), array( 'key' => "signs:1\n", 'm' => 1 ), array( 'key' => 'signs:13', 'm' => -1 ), array( 'key' => 'signs:13', 'm' => 'x' ), array( 'key' => 'signs:13' ), 'x' ) as $junk ) {
	check( '' === $at( 9, array( $junk ) )['mkt_ref'], 'junk is no tag: ' . json_encode( $junk ) );
}
add_filter( 'znote_usable_accuracy_m', static function () { return 5.0; } );
check( '' === $at( 9, array( $sign( 'signs:13', 5 ) ) )['mkt_ref'], 'a site may ask for a better fix' );
$GLOBALS['NT']['filters']['znote_usable_accuracy_m'] = array( 10 => array( array( static function () { return 5000.0; }, 1 ) ) );
check( 75.0 === ZNOTE_Mkt::good_acc(), '... never settle for a vaguer one' );
unset( $GLOBALS['NT']['filters']['znote_usable_accuracy_m'] );

/* ================================================================== who reads it */

$reads = static function ( $id ) { return array_values( array_filter( array( 7, 8, 9, 12, 20, 30 ), static function ( $u ) use ( $id ) { return ask( $u, 'znote_one', array( 'id' => $id ) )->ok; } ) ); };
check( array( 7 ) === $reads( $oak ), 'just its writer, though the job and the sign have people', $reads( $oak ) );
ask( 7, 'znote_set_share', array( 'id' => $oak, 'share' => 'job' ) );
check( array( 7, 8, 12, 20 ) === $reads( $oak ), 'shared: the job\'s people and the sign\'s', $reads( $oak ) );
check( ask( 9, 'znote_set_share', array( 'id' => $corner, 'share' => 'job' ) )->ok && array( 8, 9, 20 ) === $reads( $corner ), 'on no job, with a sign: shared with whoever may see the sign', $reads( $corner ) );
$v = ask( 8, 'znote_one', array( 'id' => $corner ) )->data['note']['mkt'];
check( 'signs:14' === $v['key'] && 'Yard signs · Maple and Oak' === $v['label'], 'they see it by name', $v );
$v = ask( 12, 'znote_one', array( 'id' => $oak ) )->data['note']['mkt'];
check( '' === $v['key'] && 'A yard sign out here' === $v['label'], 'someone on the job who may not see the sign: only its kind', $v );

/* ================================================================== the writer's choices */

check( ! ask( 8, 'znote_set_mkt', array( 'id' => $corner, 'key' => '' ) )->ok, 'nobody else takes the tag off' );
check( ! ask( 9, 'znote_set_mkt', array( 'id' => $corner, 'key' => 'signs:13' ) )->ok && 'signs:14' === row_of( $corner )['mkt_ref'], 'a note is not moved to other marketing' );
$r = ask( 9, 'znote_set_mkt', array( 'id' => $corner, 'key' => '' ) );
$row = row_of( $corner );
check( $r->ok && '' === $row['mkt_ref'] && null === $row['mkt_m'] && 'me' === $row['share'], '"Not about this": off, and with nothing left it is just the writer\'s', $row );
check( 'signs:14' === $wpdb->get_var( "SELECT was FROM wp_zdz_note_log WHERE note_id = $corner AND action = 'mkt'" ), '... the history keeps what it was with' );
check( ! ask( 9, 'znote_set_share', array( 'id' => $corner, 'share' => 'job' ) )->ok, '... and there is nobody to share it with' );
ask( 7, 'znote_set_anchor', array( 'id' => $oak, 'project_id' => '' ) );
check( 'job' === row_of( $oak )['share'] && array( 7, 8, 20 ) === $reads( $oak ), 'off the job, still with the sign: read by the sign\'s people, fewer than before', $reads( $oak ) );
NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'here', 'sure' => true ) );
$row = $at( 7, array( $sign( 'signs:13', 9 ) ) );
NT_Jobs::$cands = array();
$both = (int) $row['id'];
NT_Jobs::$p[ $A ]['open'] = array( 8, 12, 20 );
check( ! ask( 7, 'znote_set_share', array( 'id' => $both, 'share' => 'job' ) )->ok && array( 7 ) === $reads( $both ), 'on a job the writer can no longer open, sharing is refused, sign or not' );
NT_Jobs::$p[ $A ]['open'] = array( 7, 8, 12, 20 );
ask( 7, 'znote_set_share', array( 'id' => $both, 'share' => 'job' ) );
ask( 7, 'znote_set_mkt', array( 'id' => $both, 'key' => '' ) );
check( 'job' === row_of( $both )['share'] && array( 7, 8, 12, 20 ) === $reads( $both ), 'off the sign, still on the job: shared with the job' );
check( ask( 20, 'znote_remove', array( 'id' => $oak ) )->ok, 'an owner may remove a shared note kept with marketing' );

/* ================================================================== from the item's own card */

$r = ask( 8, 'znote_add', array( 'body' => 'Needs a new stake', 'origin' => 'mkt', 'mkt_key' => 'signs:14' ) );
$card = (int) $r->data['note']['id'];
$row  = row_of( $card );
check( 'signs:14' === $row['mkt_ref'] && 'opened' === $row['mkt_why'] && 'mkt' === $row['origin'] && null === $row['lat'], 'from the card: with that item, no place needed', $row );
check( 'signs:14' === $at( 8, array( $sign( 'signs:13', 1 ) ), array( 'mkt_key' => 'signs:14' ) )['mkt_ref'], '... whatever is nearer' );
$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zdz_notes' );
foreach ( array( 'hangers:7', 'signs:99', 'signs:013', 'signs:13 ', ' signs:13', 'signs', '../1' ) as $bad ) {
	check( ! ask( 8, 'znote_add', array( 'body' => 'x', 'mkt_key' => $bad ) )->ok, 'an item they may not see, or that is not one: refused: ' . json_encode( $bad ) );
}
check( $n === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zdz_notes' ), '... and nothing saved' );
$r = ask( 8, 'znote_for_mkt', array( 'key' => 'signs:14' ) );
check( in_array( $card, array_column( $r->data['items'], 'id' ), true ) && 'Yard signs · Maple and Oak' === $r->data['label'] && 'signs' === $r->data['kind'], 'the item\'s notes, by its name' );
check( ! in_array( $card, array_column( ask( 20, 'znote_for_mkt', array( 'key' => 'signs:14' ) )->data['items'], 'id' ), true ), '... another person who may see the item: only what is shared' );
foreach ( array( 'hangers:7', 'signs:99', 'nonsense' ) as $k ) {
	check( 404 === ask( 8, 'znote_for_mkt', array( 'key' => $k ) )->status, "not theirs, or not there: 404 ($k)" );
}
check( 403 === ask( 30, 'znote_for_mkt', array( 'key' => 'signs:14' ) )->status, 'never the shared device' );

/* ================================================================== Today */

$wpdb->query( 'DELETE FROM wp_zdz_notes' );
NT_Marketing::$asked = 0;
today_of( 8 );
check( 0 === NT_Marketing::$asked, 'with no such note due, the marketing apps are not asked at all' );
$due = (int) $at( 9, array( $sign( 'signs:14', 3 ) ) )['id'];
ask( 9, 'znote_set_when', array( 'id' => $due, 'kind' => 'date', 'date' => day( 0 ) ) );
check( ! isset( today_of( 8 )[ $due ] ), 'just its writer\'s: on nobody else\'s Today' );
ask( 9, 'znote_set_share', array( 'id' => $due, 'share' => 'job' ) );
check( 'today' === ( today_of( 8 )[ $due ] ?? '' ), 'shared: on the Today of the person the sign is theirs' );
check( ! isset( today_of( 20 )[ $due ] ) && ! isset( today_of( 7 )[ $due ] ) && isset( today_of( 9 )[ $due ] ), '... not of an owner who only sees it, nor of anyone else; still of its writer' );
NT_Marketing::$items['signs:14']['mine'] = array();
check( ! isset( today_of( 8 )[ $due ] ), 'no longer theirs: gone' );
NT_Marketing::$items['signs:14'] = array( 'label' => 'x', 'see' => array( 20 ), 'mine' => array( 8 ) );
check( ! isset( today_of( 8 )[ $due ] ), 'theirs, but no app says they may see it: gone' );
NT_Marketing::$items['signs:14'] = array( 'label' => 'x', 'see' => array( 8, 20 ), 'mine' => array( 8 ) );
NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'here', 'sure' => true ) );
$twice = (int) $at( 7, array( $sign( 'signs:14', 3 ) ) )['id'];
NT_Jobs::$cands = array();
ask( 7, 'znote_set_share', array( 'id' => $twice, 'share' => 'job' ) );
ask( 7, 'znote_set_when', array( 'id' => $twice, 'kind' => 'date', 'date' => day( 0 ) ) );
$ids = array_column( ask( 8, 'znote_today' )->data['items'], 'id' );
check( 1 === count( array_keys( $ids, $twice, true ) ), 'on their job and at their sign: once' );

/* ================================================================== closed */

NT_Marketing::$throw = true;
$r = ask( 9, 'znote_add', array( 'body' => 'x' ) + $fix );
check( $r->ok && '' === row_of( $r->data['note']['id'] )['mkt_ref'], 'an app that fails: the note is saved, with no tag' );
check( array( 9 ) === $reads( $due ), '... and a shared one is read by its writer only', $reads( $due ) );
NT_Marketing::$throw = false;
NT_Marketing::$items['signs:14']['answers'] = 'signs:13';
check( ! in_array( 8, $reads( $due ), true ), 'an answer about another item is no yes' );
unset( NT_Marketing::$items['signs:14']['answers'] );
check( in_array( 8, $reads( $due ), true ), 'asked again on every read: back when it answers' );
NT_Marketing::$items['signs:14']['see'] = array( 8, 20, 21, 30 );
NT_Marketing::$items['signs:14']['mine'] = array( 8, 21, 30 );
update_option( ZNOTE_Privacy_View::MODE_OPTION, 'on' );
ZDZ_Privacy_View::$on = array( 21 );
$GLOBALS['NT']['uid'] = 21;
check( null === ZNOTE_Mkt::where( 21, 'signs:14' ) && array() === ZNOTE_Mkt::mine_keys( 21 ) && ! ask( 21, 'znote_one', array( 'id' => $due ) )->ok, 'a Privacy View account reads nothing through marketing, whatever an app answers' );
check( null === ZNOTE_Mkt::where( 30, 'signs:14' ) && null === ZNOTE_Mkt::here( array( 'lat' => 40.11, 'lng' => -88.2, 'acc' => 5.0 ), 30 ), '... nor the shared device' );
ZDZ_Privacy_View::$on = array();

check( 'marketing' === ZNOTE_Mkt::word( 'banners' ), 'a kind Notes does not know is "marketing"' );
add_filter( 'znote_marketing_words', static function ( $w ) { $w['banners'] = array( 'banner', 'A banner here' ); return $w; } );
check( 'banner' === ZNOTE_Mkt::word( 'banners' ), '... until a site gives it a name' );

finish();
