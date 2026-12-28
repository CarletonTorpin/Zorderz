<?php
/**
 * Notes for an account in Privacy View (ZNOTE_Privacy_View): closed until an administrator opens it; everyone else's words
 * coded where the data is; writing only on a Project marked as a test or on no job; nothing about where anyone is.
 *
 * Stand-alone (its own PHP process). Run: php tests/unit/test-notes-privacy-view.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/notes-env.php';
global $wpdb;

NT_Jobs::on();
NT_Marketing::on();
NT_Marketing::$items = array( 'signs:13' => array( 'label' => 'Yard signs · Example Lane', 'see' => array( 8, 20, 21 ), 'mine' => array( 21 ) ) );
$A = NT_Jobs::add( 1, array( 'label' => '1001 Example Lane', 'open' => array( 7, 8, 20, 21 ), 'on' => array( 7, 8, 21 ), 'names' => array( 'Alex Rivera', 'Rivera' ), 'streets' => array( '1001 Example Lane', 'Example Lane' ) ) );
$T = NT_Jobs::add( 2, array( 'label' => '2 Maple Street', 'open' => array( 7, 21 ), 'on' => array( 21 ), 'marked' => true ) );
$L = NT_Jobs::add( 3, array( 'label' => 'Test Street 3', 'open' => array( 7, 21 ), 'test' => true, 'names' => array( 'Test Customer' ) ) );   // reads like a test, not marked as one
$pv = 21;   // an administrator's role, in Privacy View

$real = note( 7, 'Call alex rivera at 1001  example lane before Jordan comes', array( 'project_id' => $A ) );
ask( 7, 'znote_set_share', array( 'id' => $real, 'share' => 'job' ) );
$private = note( 7, 'Just mine', array( 'project_id' => $A ) );
ZDZ_Privacy_View::$on = array( $pv );
$C = NT_Jobs::add( 4, array( 'label' => '3 Maple Street', 'open' => array( 7, 21 ), 'on' => array( 7, 21 ), 'names' => array( 'Acme' ) ) );   // a customer whose name is a word of an address
$addr = note( 7, 'Acme: r.k@acme.example, papers at https://acme.example/r-k', array( 'project_id' => $C ) );
ask( 7, 'znote_set_share', array( 'id' => $addr, 'share' => 'job' ) );

/* ================================================================== closed until it is opened */

$lists = static function (): array {
	return array(
		apply_filters( 'zdz_privacy_view_allowed_apps', array( 'x' ), 21 ),
		apply_filters( 'zdz_privacy_view_allowed_ajax', array( 'x' ) ),
		apply_filters( 'zdz_privacy_view_ajax_keys', array( 'x' => array() ) ),
		apply_filters( 'zdz_privacy_view_net_actions', array( 'x' ) ),
		apply_filters( 'zdz_privacy_view_net_value_keys', array( 'x' ) ),
		apply_filters( 'zdz_privacy_view_app_phrases', array( 'x y' ) ),
	);
};
check( array( array( 'x' ), array( 'x' ), array( 'x' => array() ), array( 'x' ), array( 'x' ), array( 'x y' ) ) === $lists(), 'off: the platform is told nothing' );
check( ! ZNOTE_Notes::may_use( $pv ), '... and the account does not have the app' );
foreach ( array_keys( ZNOTE_Ajax::ACTIONS ) as $a ) {
	$r = ask( $pv, $a, array( 'id' => $real, 'body' => 'x' ) );
	check( ! $r->ok && 403 === $r->status && 'zdz_privacy_view' === ( $r->data['code'] ?? '' ), "... $a is refused by the app itself", $r->data );
}
check( ask( 7, 'znote_today' )->ok, 'nobody else is touched by that lock' );
check( ask( 20, 'znote_one', array( 'id' => $real ) )->ok, '... an administrator neither' );

/* ================================================================== opened */

update_option( ZNOTE_Privacy_View::MODE_OPTION, 'on' );
list( $apps, $acts, $keys, $net, $vals, $phrases ) = $lists();
check( in_array( 'zdz-notes', $apps, true ) && ZNOTE_Notes::may_use( $pv ), 'on: the account has Notes' );
$mine = array_values( array_diff( $acts, array( 'x' ) ) );
check( array_keys( ZNOTE_Privacy_View::ACTIONS ) === $mine && ! array_intersect( array( 'znote_set_anchor', 'znote_set_mkt', 'znote_for_mkt' ), $mine ), 'eleven requests of the fourteen: never a move to a job, nothing of marketing', $mine );
$fields = array_unique( array_merge( ...array_values( array_diff_key( $keys, array( 'x' => 1 ) ) ) ) );
check( ! array_intersect( array( 'lat', 'lng', 'acc', 'mkt_key', 'key', 'page', 'user_id', 'author_id' ), $fields ), 'no field for a place, for marketing or for a person', $fields );
check( array() === array_diff( $mine, array_keys( $keys ) ), 'every request names its fields' );
foreach ( $mine as $a ) {
	check( array( 'own' => true ) === ( $net[ $a ] ?? null ), "$a goes through the second reader, which leaves the account's own words as they are" );
}
check( in_array( 'share', $vals, true ) && in_array( 'The next time you are at this job', $phrases, true ), 'the app\'s own one-word values and phrases are its own' );
foreach ( $phrases as $p ) {
	check( 1 === preg_match( "~\\A[A-Za-z ,.'&/()-]{3,60}\\z~", $p ), 'a phrase in the shape the platform takes: ' . $p );
}
foreach ( array_diff( array_keys( ZNOTE_Ajax::ACTIONS ), $mine ) as $a ) {
	check( 403 === ask( $pv, $a, array( 'id' => $real ) )->status, "$a stays refused" );
}
check( 403 === ask( $pv, 'ZNOTE_set_anchor', array() )->status, '... in capitals too' );

/* ------------------------------------------------------------------ what it is sent */

$r = ask( $pv, 'znote_for_project', array( 'project_id' => $A ) );
$n = $r->data['items'][0];
$raw = json_encode( $r->data, JSON_UNESCAPED_UNICODE );
check( array( $real ) === array_column( $r->data['items'], 'id' ), 'the shared note on a Project it may open; not a private one' );
foreach ( array( 'alex', 'rivera', 'example lane', '1001', 'jordan', 'sampletown', '"author_id":7', 'AR"' ) as $x ) {
	check( false === stripos( $raw, $x ), "nothing it is sent says \"$x\"", $raw );
}
check( 1 === preg_match( '/^Call Cust-\w+ at street-\w+ before Cust-prose comes$/', $n['body'] ), 'the words, coded: the Project\'s own customer and street whatever their case, then the rest', $n['body'] );
$b = ask( $pv, 'znote_for_project', array( 'project_id' => $C ) )->data['items'][0]['body'];
check( 1 === preg_match( '/^Cust-\w+: mail-\w+, papers at \[link\]$/', $b ), 'an e-mail address and a link go whole, before the customer named inside them', $b );
check( 0 === strpos( $n['author'], 'Staff-' ) && 0 === $n['author_id'] && 0 === strpos( $r->data['label'], 'street-' ) && 0 === strpos( $n['anchor']['label'], 'street-' ), 'who and where as codes', $n );
check( '' === $n['fix'] && null === $n['mkt'] && false === $n['can_edit'] && false === $n['can_remove'] && false === $r->data['can_add'], 'and nothing to press' );
ZDZ_Privacy_View::$broken = true;
$r = ask( $pv, 'znote_for_project', array( 'project_id' => $A ) );
check( 'Hidden in Privacy View' === $r->data['items'][0]['body'] && '' === $r->data['items'][0]['anchor']['label'] && '' === $r->data['label'] && 'Staff' === $r->data['items'][0]['author'], 'when the coder cannot run, the words are not sent at all', $r->data );
ZDZ_Privacy_View::$broken = false;

/* ------------------------------------------------------------------ what it may write */

$r = ask( $pv, 'znote_add', array( 'body' => 'x', 'project_id' => $A ) );
check( ! $r->ok && ZNOTE_Privacy_View::only_tests() === $r->data, 'a real Project: refused, in plain words', $r->data );
check( ! ask( $pv, 'znote_add', array( 'body' => 'x', 'project_id' => $L ) )->ok, 'one that only reads like a test: refused (it is the mark that counts)' );
NT_Jobs::$asked = array();
NT_Marketing::$asked = 0;
NT_Marketing::$here = array( array( 'key' => 'signs:13', 'kind' => 'signs', 'm' => 1, 'area' => false ) );
NT_Jobs::$cands = array( array( 'id' => $T, 'why' => 'here', 'sure' => true ) );
$r   = ask( $pv, 'znote_add', array( 'body' => 'Jordan checks 1001 Example Lane', 'lat' => '40.1', 'lng' => '-88.1', 'acc' => '5' ) );
$own = (int) $r->data['note']['id'];
$row = row_of( $own );
check( $r->ok && '' === $row['anchor_kind'] && null === $row['lat'] && null === $row['acc'] && '' === $row['mkt_ref'], 'on no job: saved, with no place, no job and no marketing, whatever was sent', $row );
check( ! in_array( 'candidates', NT_Jobs::$asked, true ) && 0 === NT_Marketing::$asked, '... and nobody was asked where houses are' );
check( 'Jordan checks 1001 Example Lane' === $r->data['note']['body'] && true === $r->data['note']['mine'], 'its own words come back as it wrote them' );
$r = ask( $pv, 'znote_add', array( 'body' => 'On the test Project', 'origin' => 'project', 'project_id' => $T ) );
$test = (int) $r->data['note']['id'];
check( $r->ok && $T === row_of( $test )['anchor_id'] && 0 === strpos( $r->data['note']['anchor']['label'], 'street-' ), 'a Project an administrator marked as a test: saved there', $r->data );
check( ask( $pv, 'znote_edit', array( 'id' => $test, 'body' => 'On the test Project, changed' ) )->ok, '... edited' );
check( ask( $pv, 'znote_set_share', array( 'id' => $test, 'share' => 'job' ) )->ok, '... shared there' );
check( ask( $pv, 'znote_set_when', array( 'id' => $test, 'kind' => 'date', 'date' => day( 0 ) ) )->ok && isset( today_of( $pv )[ $test ] ), '... and on its Today' );
check( ask( $pv, 'znote_done', array( 'id' => $test, 'done' => 1 ) )->ok && ! isset( today_of( $pv )[ $test ] ), '... Done' );
check( array( $test, $own ) === array_column( ask( $pv, 'znote_mine', array( 'pg' => 1 ) )->data['items'], 'id' ), 'its own notes' );
check( ! ask( $pv, 'znote_set_when', array( 'id' => $own, 'kind' => 'next_visit' ) )->ok, 'the next visit needs a job, for it as for anyone' );
foreach ( array( 'znote_edit' => array( 'body' => 'x' ), 'znote_remove' => array(), 'znote_set_share' => array( 'share' => 'me' ), 'znote_set_when' => array( 'kind' => 'none' ), 'znote_done' => array( 'done' => 1 ) ) as $a => $f ) {
	check( ! ask( $pv, $a, array( 'id' => $real ) + $f )->ok, "$a on someone else's note is refused, though its role is an administrator's" );
}
check( null === row_of( $real )['deleted_at'] && 'job' === row_of( $real )['share'], '... and the note is as it was' );
NT_Jobs::$p[ $T ]['marked'] = false;
check( ! ask( $pv, 'znote_edit', array( 'id' => $test, 'body' => 'x' ) )->ok && ! ask( $pv, 'znote_remove', array( 'id' => $test ) )->ok, 'the mark taken off: it can change nothing there any more, its own included' );
$seen = ask( $pv, 'znote_one', array( 'id' => $test ) );
check( $seen->ok && false === $seen->data['note']['can_edit'], '... and is told so' );
NT_Jobs::$p[ $T ]['marked'] = true;

/* ------------------------------------------------------------------ the page */

$GLOBALS['NT']['uid'] = $pv;
znote_enqueue();
check( 'on' === $GLOBALS['NT']['loc']['znoteApp']['pv'] && 'off' === $GLOBALS['NT']['loc']['znoteApp']['place'], 'its page is told not to ask where it is' );
$GLOBALS['NT']['uid'] = 7;
znote_enqueue();
check( 'off' === $GLOBALS['NT']['loc']['znoteApp']['pv'] && 'on' === $GLOBALS['NT']['loc']['znoteApp']['place'], '... nobody else\'s' );

finish();
