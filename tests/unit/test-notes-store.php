<?php
/**
 * Notes, end to end over its requests: who has it, what is kept, which job, who reads, the writer's choices, Today, edits
 * and removal, the tables, and the company's data file.
 *
 * Stand-alone (its own PHP process). Run: php tests/unit/test-notes-store.php
 *
 * People: 7 a technician, 8 a salesperson, 9 an operator, 12 the shop, 14 a technician Notes was taken away from, 20 an
 * owner, 30 the shared device, 40 a plain subscriber.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/notes-env.php';
global $wpdb;

/* ================================================================== no app answers for jobs */

check( ZNOTE_DB::ready(), 'the tables are made as the app loads' );
check( ! ZNOTE_Notes::jobs_answer() && ! ZNOTE_Notes::places_used(), 'nobody answers for jobs yet' );
$r = ask( 7, 'znote_add', array( 'body' => 'Bring the long ladder', 'origin' => 'home', 'lat' => '40.1', 'lng' => '-88.1', 'acc' => '8' ) );
$row = row_of( $r->data['note']['id'] );
check( $r->ok && 'Bring the long ladder' === $row['body'] && 7 === (int) $row['author_id'], 'a note is saved with no Jobs app at all', $row );
check( '' === $row['anchor_kind'] && '' === $row['anchor_id'] && 'me' === $row['share'] && 'none' === $row['when_kind'], '... on no job, just for its writer, with no reminder', $row );
check( null === $row['lat'] && '' === $r->data['note']['fix'], '... and a place nobody would use is not kept', $row );
check( array() === $r->data['ask'], '... with nothing asked' );
$alone = (int) $r->data['note']['id'];
check( ! ask( 7, 'znote_add', array( 'body' => 'x', 'project_id' => NT_Jobs::id( 1 ) ) )->ok, 'a job named by the page is refused, never quietly dropped' );
check( ! ask( 7, 'znote_set_share', array( 'id' => $alone, 'share' => 'job' ) )->ok, 'there is no job to share it on' );
$r = ask( 7, 'znote_set_when', array( 'id' => $alone, 'kind' => 'date', 'date' => day( 0 ) ) );
check( $r->ok && array( $alone => 'today' ) === today_of( 7 ), 'a dated reminder works all the same', $r->data );
$r = ask( 7, 'znote_for_project', array( 'project_id' => NT_Jobs::id( 1 ) ) );
check( ! $r->ok && 404 === $r->status, 'a list for a job: not found' );
$GLOBALS['NT']['uid'] = 7;
znote_enqueue();
check( 'off' === $GLOBALS['NT']['loc']['znoteApp']['jobs'] && 'off' === $GLOBALS['NT']['loc']['znoteApp']['place'], 'the page is told: no jobs, no use for a place' );

/* ================================================================== the apps answer from here on */

NT_Jobs::on();
$A = NT_Jobs::add( 1, array( 'label' => '1001 Example Lane', 'open' => array( 7, 8, 12, 20 ), 'on' => array( 7, 8, 12 ), 'names' => array( 'Alex Rivera' ), 'streets' => array( '1001 Example Lane' ) ) );
$B = NT_Jobs::add( 2, array( 'label' => '2 Maple Street', 'open' => array( 7, 9 ), 'on' => array( 7 ) ) );
$C = NT_Jobs::add( 3, array( 'label' => '3 Oak Street', 'open' => array( 8 ), 'on' => array( 8 ) ) );
check( (int) $A === (int) $B, 'the ids are such that a number made of one is every one of them' );

/* ------------------------------------------------------------------ whose note it is */

check( 'AR' === ZNOTE_Notes::initials( 7 ), 'the initials a person was given' );
check( 'P9' === ZNOTE_Notes::initials( 9 ), 'nobody gave them initials: the letters of their name, never "From ?"', ZNOTE_Notes::initials( 9 ) );

/* ------------------------------------------------------------------ who has it */

$has = static function ( $uid ) { return ZNOTE_Notes::may_use( $uid ); };
check( $has( 7 ) && $has( 9 ) && $has( 12 ), 'every staff role has Notes by default' );
check( $has( 8 ), '... also someone whose own list of apps was written before Notes existed' );
check( $has( 20 ), 'the owner has every app' );
check( ! $has( 14 ), 'someone it was taken away from has it no more' );
check( ! $has( 30 ) && ! $has( 40 ) && ! $has( 0 ) && ! $has( 999 ), 'never the shared device, a subscriber, nobody, or an account that is not there' );
$GLOBALS['NT']['meta'][9]['zdz_safe_mode'] = 1;
check( ! $has( 9 ), 'nobody in Safe Mode' );
unset( $GLOBALS['NT']['meta'][9]['zdz_safe_mode'] );
update_option( 'zdz_role_default_apps', array( 'zdz_tech' => array( 'zdz-camera' ), 'zdz_mfg' => array( 'zdz-notes' ), 'zdz_operator' => true, 'zdz_general' => array( 'zdz-notes' ) ) );
check( ! $has( 7 ) && $has( 12 ) && $has( 9 ), 'a business that sets each role\'s apps decides with that list' );
check( ! $has( 30 ), '... and never for the shared device' );
delete_option( 'zdz_role_default_apps' );
foreach ( array( 30 => 403, 14 => 403, 0 => 401 ) as $who => $code ) {
	$r = ask( $who, 'znote_today' );
	check( ! $r->ok && $code === $r->status, "a request from $who is refused ($code)", array( $r->status, $r->data ) );
}
$GLOBALS['NT']['nonce_ok'] = false;
check( 403 === ask( 7, 'znote_today' )->status, 'a bad nonce is refused' );
$GLOBALS['NT']['nonce_ok'] = true;
ask( 7, 'znote_today' );
check( array( 'zdz_notes', 'nonce' ) === $GLOBALS['NT']['nonce_seen'], 'the nonce is the app\'s own' );
check( ! preg_grep( '/^wp_ajax_nopriv_/', array_keys( $GLOBALS['NT']['filters'] ) ), 'nothing answers a signed-out visitor' );
check( 16 === count( ZNOTE_Ajax::ACTIONS ) && 16 === count( preg_grep( '/^wp_ajax_znote_/', array_keys( $GLOBALS['NT']['filters'] ) ) ), 'sixteen requests' );
foreach ( array( 7 => true, 30 => false, 14 => false, 0 => false ) as $who => $on ) {
	$GLOBALS['NT']['uid'] = $who;
	$GLOBALS['NT']['enq'] = array();
	znote_enqueue();
	check( $on === in_array( 'znote-js', $GLOBALS['NT']['enq'], true ), "the page script for $who: " . ( $on ? 'yes' : 'no' ) );
}
$app = apply_filters( 'zdz_register_apps', array() )['zdz-notes'];
check( 'inline_widget' === $app->get_config()['bridge_type'] && ! in_array( 'zdz_general', $app->get_config()['roles'], true ), 'the home card, never for the shared device' );
check( null === $app->render_dashboard_widget( 30 ) && false !== strpos( (string) $app->render_dashboard_widget( 7 ), 'znote-w' ), '... drawn only for someone who has Notes' );

/* ------------------------------------------------------------------ written on a job */

$r = ask( 7, 'znote_add', array( 'body' => 'Side gate sticks', 'origin' => 'project', 'project_id' => $A, 'author_id' => 8 ) );
$gate = (int) $r->data['note']['id'];
$row  = row_of( $gate );
check( 7 === (int) $row['author_id'], 'the writer is the person signed in, never one the page names' );
check( $A === $row['anchor_id'] && 'project' === $row['anchor_kind'] && 'opened' === $row['anchor_why'], 'kept with the job it was written on, by its whole id', $row );
check( $A === $r->data['note']['anchor']['id'] && '1001 Example Lane' === $r->data['note']['anchor']['label'], '... and the page is sent that id as text', $r->data['note']['anchor'] );
$no  = ask( 7, 'znote_add', array( 'body' => 'x', 'project_id' => $C ) );
$no2 = ask( 7, 'znote_add', array( 'body' => 'x', 'project_id' => NT_Jobs::id( 99 ) ) );
check( ! $no->ok && $no->data === $no2->data, 'a job the writer may not open, and one that is not there: refused with the same words', array( $no->data, $no2->data ) );
$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zdz_notes' );
foreach ( array( '1', '01J8ZQ4T7M', $A . ' ', $A . "\n", strtolower( $A ), "$A' OR '1'='1", '0', '-1', '../x' ) as $bad ) {
	check( ! ask( 7, 'znote_add', array( 'body' => 'x', 'project_id' => $bad ) )->ok, 'an id that is not one is refused, never "no job": ' . json_encode( $bad ) );
}
check( $before === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zdz_notes' ), '... and nothing was saved' );
foreach ( array( $B, 1 ) as $other ) {
	NT_Jobs::$p[ $A ]['answers'] = $other;
	check( ! ask( 7, 'znote_add', array( 'body' => 'x', 'project_id' => $A ) )->ok, 'an answer about another job, or with an id that is a number, is no answer: ' . json_encode( $other ) );
}
unset( NT_Jobs::$p[ $A ]['answers'] );
check( '' === ZNOTE_Notes::project_id( 1 ) && '' === ZNOTE_Notes::project_id( null ) && $A === ZNOTE_Notes::project_id( $A ), 'an id is text or it is none' );
check( array( $A, $B ) === ZNOTE_Notes::project_ids( array( $A, 1, $B, $A, 'x y', null ) ), 'a list of ids: checked, no repeats' );

/* ------------------------------------------------------------------ the words */

check( 'Write something first.' === ask( 7, 'znote_add', array( 'body' => " \n \u{00A0}\u{3000} " ) )->data, 'nothing written, of whatever kind of space' );
$r = ask( 7, 'znote_add', array( 'body' => str_repeat( 'é', 1001 ) ) );
check( ! $r->ok && false !== strpos( $r->data, '1000' ), 'over a thousand characters: refused, with the limit' );
check( ask( 7, 'znote_add', array( 'body' => str_repeat( 'é', 1000 ) ) )->ok, '... a thousand of any script fit' );
check( "one\n\ntwo" === row_of( note( 7, "\u{00A0}one\x07\r\n\n\n\ntwo\u{2028}" ) )['body'], 'control characters out, at most one blank line, trimmed' );
$r = ask( 7, 'znote_add', array( 'body' => 'Ladder costs $10.50 to rent', 'project_id' => $A ) );
check( 'Ladder costs to rent' === $r->data['note']['body'] && array( 'Amounts are not kept on a job, so they were taken out.' ) === $r->data['said'], 'on a job an amount is taken out, and the writer is told', $r->data );
$r = ask( 7, 'znote_add', array( 'body' => 'The gate code is 4821', 'project_id' => $A ) );
check( false === strpos( $r->data['note']['body'], '4821' ) && 1 === count( $r->data['said'] ), 'a code is sealed with the job, and the writer is told', $r->data );
check( ! ask( 7, 'znote_add', array( 'body' => '$45', 'project_id' => $A ) )->ok, 'nothing but an amount: refused' );
check( 'Pay $45' === row_of( note( 7, 'Pay $45' ) )['body'], 'on no job the words stay as typed: only the writer reads them' );
NT_Jobs::$clean = false;
check( ! ask( 7, 'znote_add', array( 'body' => 'x', 'project_id' => $A ) )->ok, 'when Jobs does not say what a note there may keep, nothing is saved on the job' );
NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'here', 'sure' => true ) );
$row = row_of( note( 7, 'Written at the house' ) );
check( '' === $row['anchor_kind'] && '' === $row['anchor_why'], '... a job that was only suggested is let go, and the note is kept', $row );
NT_Jobs::$clean = true;

/* ------------------------------------------------------------------ which job */

$fix = array( 'lat' => '40.1100001', 'lng' => '-88.2', 'acc' => '12' );
$row = row_of( note( 7, 'At the house', $fix ) );
check( $A === $row['anchor_id'] && 'here' === $row['anchor_why'] && abs( (float) $row['lat'] - 40.1100001 ) < 1e-7 && 12.0 === (float) $row['acc'], 'the one job at the house the writer is at, with the fix kept', $row );
NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'photos', 'sure' => true ) );
check( 'photos' === row_of( note( 7, 'By my photos' ) )['anchor_why'], '... or where their photos put them' );
NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'photos', 'sure' => false ) );
$r = ask( 7, 'znote_add', array( 'body' => 'Not certain' ) );
check( '' === row_of( $r->data['note']['id'] )['anchor_kind'] && array( $A ) === array_column( $r->data['ask'], 'id' ), 'one Jobs is not sure of: offered, not taken', $r->data['ask'] );
NT_Jobs::$cands = array( array( 'id' => $B, 'why' => 'here', 'sure' => true ), array( 'id' => $A, 'why' => 'here', 'sure' => true ), array( 'id' => $A ), array( 'id' => $C ), array( 'id' => 5 ), 'x' );
$r = ask( 7, 'znote_add', array( 'body' => 'Two jobs here' ) );
$two = (int) $r->data['note']['id'];
check( '' === row_of( $two )['anchor_kind'] && array( $B, $A ) === array_column( $r->data['ask'], 'id' ), 'two at one house: both offered, neither picked, none twice, none the writer may not open', $r->data['ask'] );
check( ! array_key_exists( 'names', $r->data['ask'][0] ) && '2 Maple Street' === $r->data['ask'][0]['label'], '... by their street' );
NT_Jobs::$cands = array( array( 'id' => $C, 'why' => 'here', 'sure' => true ) );
$r = ask( 7, 'znote_add', array( 'body' => 'Next door' ) );
check( '' === row_of( $r->data['note']['id'] )['anchor_kind'] && array() === $r->data['ask'] && false === strpos( json_encode( $r->data ), 'Oak' ), 'at a house whose job they may not open: nothing is offered and nothing is told' );
NT_Jobs::$cands = array();
foreach ( array( array( 'lat' => '95', 'lng' => '10' ), array( 'lat' => '0', 'lng' => '0' ), array( 'lat' => 'x', 'lng' => '10' ), array( 'lat' => '10' ) ) as $bad ) {
	check( null === row_of( note( 7, 'x', $bad ) )['lat'], 'a fix that is not one is dropped: ' . json_encode( $bad ) );
}
check( null === row_of( note( 7, 'x', array( 'lat' => '10', 'lng' => '10', 'acc' => '-4' ) ) )['acc'], '... and an accuracy that is not one' );
$GLOBALS['NT']['uid'] = 7;
$GLOBALS['NT']['loc'] = array();
znote_enqueue();
check( 'on' === $GLOBALS['NT']['loc']['znoteApp']['jobs'] && 'on' === $GLOBALS['NT']['loc']['znoteApp']['place'], 'the page is told that jobs answer and a place is of use' );
check( 'home' === row_of( note( 7, 'x', array( 'origin' => 'nonsense' ) ) )['origin'], 'where it was started: one of the known places' );

/* ------------------------------------------------------------------ the writer's choices */

$r = ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => $A ) );
check( $r->ok && $A === row_of( $two )['anchor_id'] && 'chosen' === row_of( $two )['anchor_why'], '"Which job?" answered', $r->data );
check( ! ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => $C ) )->ok && $A === row_of( $two )['anchor_id'], 'not onto a job they may not open' );
check( ! ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => '1' ) )->ok && $A === row_of( $two )['anchor_id'], 'an id that is not one is refused, never taken for "off the job"' );
check( ! ask( 8, 'znote_set_anchor', array( 'id' => $two, 'project_id' => $C ) )->ok, 'nobody else moves it' );
check( ask( 7, 'znote_set_share', array( 'id' => $two, 'share' => 'job' ) )->ok && 'job' === row_of( $two )['share'], 'shared on the job' );
$r = ask( 8, 'znote_set_share', array( 'id' => $two, 'share' => 'me' ) );
check( ! $r->ok && 'job' === row_of( $two )['share'], 'only the writer chooses who sees it' );
check( ! ask( 7, 'znote_set_share', array( 'id' => $two, 'share' => 'everyone' ) )->ok, 'an audience Notes does not know is refused' );
ask( 7, 'znote_set_when', array( 'id' => $two, 'kind' => 'next_visit' ) );
$r = ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => $B ) );
check( $B === row_of( $two )['anchor_id'] && 'me' === row_of( $two )['share'], 'moved to another job it is the writer\'s alone until shared there', row_of( $two ) );
$r = ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => '' ) );
$row = row_of( $two );
check( $r->ok && '' === $row['anchor_kind'] && '' === $row['anchor_id'] && 'me' === $row['share'] && 'none' === $row['when_kind'], 'off the job: just theirs, and a reminder that needs a job goes', $row );

ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => $A ) );
ask( 7, 'znote_set_share', array( 'id' => $two, 'share' => 'job' ) );
ask( 7, 'znote_set_anchor', array( 'id' => $two, 'project_id' => '' ) );
check( 'me' === row_of( $two )['share'], 'one that was shared is just theirs again once it is off the job' );

$sealed = note( 7, 'The back door code is 5150 today' );
ask( 7, 'znote_set_anchor', array( 'id' => $sealed, 'project_id' => $A ) );
$log = json_encode( $wpdb->get_results( "SELECT * FROM wp_zdz_note_log WHERE note_id = $sealed" ) );
check( false === strpos( row_of( $sealed )['body'], '5150' ) && false === strpos( $log, '5150' ), 'put on a job, a code in it is sealed and is not left in the history either', $log );

$when = static function ( $id, $kind, $date = '' ) { return ask( 7, 'znote_set_when', array( 'id' => $id, 'kind' => $kind, 'date' => $date ) ); };
$r = $when( $gate, 'date', day( 3 ) );
check( day( 3 ) === row_of( $gate )['when_date'] && 'person' === row_of( $gate )['when_by'] && 'On Thu, Nov 26' === $r->data['note']['when']['words'], 'on a day, said the business\'s way', $r->data['note']['when'] );
update_option( 'zdz_business_profile', array( 'locale' => array( 'date_format' => 'd/m/Y' ) ) );
ZDZ_Business_Profile::flush();
check( 'On Thu 26 Nov' === ask( 7, 'znote_one', array( 'id' => $gate ) )->data['note']['when']['words'], '... day first where the business writes it so' );
delete_option( 'zdz_business_profile' );
ZDZ_Business_Profile::flush();
check( $when( $gate, 'date', day( -1 ) )->ok, 'yesterday may still be chosen' );
foreach ( array( day( -2 ), '2027-02-30', '', 'soon', day( 800 ), day( 1 ) . 'x' ) as $bad ) {
	check( ! $when( $gate, 'date', $bad )->ok, 'not a day to be reminded on: ' . json_encode( $bad ) );
}
check( ! $when( $gate, 'someday' )->ok, 'a kind of time Notes does not know is refused' );
$free = note( 7, 'On no job' );
check( ! $when( $free, 'install_day' )->ok && ! $when( $free, 'next_visit' )->ok, 'the install day and the next visit need a job' );
$r = $when( $gate, 'install_day' );
check( false !== strpos( $r->data['note']['when']['words'], 'not on the calendar' ) && null === row_of( $gate )['when_date'], 'the install day while the calendar holds none: said so', $r->data['note']['when'] );
NT_Jobs::$p[ $A ]['day'] = day( 2 );
check( 'On the install day, Wed, Nov 25' === ask( 7, 'znote_one', array( 'id' => $gate ) )->data['note']['when']['words'], '... and by its day once it does' );

/* ------------------------------------------------------------------ who reads */

$mine = note( 7, 'For me alone', array( 'project_id' => $A ) );
$ours = note( 7, 'Bring gloves', array( 'project_id' => $A ) );
ask( 7, 'znote_set_share', array( 'id' => $ours, 'share' => 'job' ) );
$reads = static function ( $id ) { return array_values( array_filter( array( 7, 8, 9, 12, 14, 20, 30 ), static function ( $u ) use ( $id ) { return ask( $u, 'znote_one', array( 'id' => $id ) )->ok; } ) ); };
check( array( 7 ) === $reads( $mine ), 'Just you: its writer and nobody else, the owner included', $reads( $mine ) );
check( array( 7, 8, 12, 20 ) === $reads( $ours ), 'on the job: whoever may open the job', $reads( $ours ) );
$gone = ask( 7, 'znote_one', array( 'id' => 99999 ) );
foreach ( array( 'znote_one', 'znote_edit', 'znote_remove', 'znote_done', 'znote_set_share', 'znote_set_when', 'znote_set_anchor', 'znote_set_mkt' ) as $act ) {
	$more = array( 'body' => 'x', 'done' => 1, 'share' => 'me', 'kind' => 'none', 'key' => '' );
	$x = ask( 20, $act, array( 'id' => $mine ) + $more );
	$y = ask( 20, $act, array( 'id' => 99999 ) + $more );
	check( ! $x->ok && $x->data === $y->data && $x->status === $y->status, "$act: someone else's private note answers exactly as one that is not there", array( $x->data, $y->data ) );
}
NT_Jobs::$p[ $A ]['open'] = array( 7, 8, 12 );
check( array( 7, 8, 12 ) === $reads( $ours ), 'who may open the job is asked on every read', $reads( $ours ) );
NT_Jobs::$p[ $A ]['open'] = array( 8, 12, 20 );
$v = ask( 7, 'znote_one', array( 'id' => $ours ) )->data['note'];
check( true === $v['anchor']['closed'] && '' === $v['anchor']['id'] && '' === $v['anchor']['label'], 'a job the writer can no longer open is not named to them', $v['anchor'] );
check( ! ask( 7, 'znote_set_share', array( 'id' => $mine, 'share' => 'job' ) )->ok, '... and they can share nothing more on it' );
NT_Jobs::$p[ $A ]['open'] = array( 7, 8, 12, 20 );

/* ------------------------------------------------------------------ telling the people on it */

$told  = array();
$tells = array( 'people' => 2, 'told' => 2, 'lately' => 0 );
$tell  = static function ( $who, $id ) { return ask( $who, 'znote_tell', array( 'id' => $id ) ); };
check( ! ZNOTE_Notes::can_tell( 7 ) && ! $tell( 7, $ours )->ok, 'no app sends messages: the tick is not offered, and its request is refused' );
$GLOBALS['NT']['uid'] = 7;
znote_enqueue();
check( 'off' === $GLOBALS['NT']['loc']['znoteApp']['tell'], '... and the page is told so' );
add_filter( 'zdz_notes_can_tell', static function () { return true; } );
add_filter( 'zdz_notes_tell_people', static function ( $v, $uid, $pid, $text ) use ( &$told, &$tells ) { $told[] = array( $uid, $pid, $text ); return $tells; }, 10, 4 );
$r = $tell( 7, $ours );
check( $r->ok && array( array( 7, $A, 'Bring gloves' ) ) === $told && array( 'Told 2 people in Messages.' ) === $r->data['said'], 'a shared note: Jobs is asked with who writes, the job as text, and the words', array( $told, $r->data ) );
check( '' !== (string) ( $r->data['note']['told'] ?? '' ), 'the note says when they were last told', $r->data['note'] );
check( ! isset( ask( 8, 'znote_one', array( 'id' => $ours ) )->data['note']['told'] ), '... to its writer only' );
check( ! $tell( 7, $mine )->ok && ! $tell( 8, $ours )->ok && ! $tell( 20, $mine )->ok && 1 === count( $told ), 'never of a note that is not shared, nor by somebody who did not write it' );
$tells = array( 'people' => 2, 'told' => 0, 'lately' => 2 );
check( false !== strpos( $tell( 7, $ours )->data['said'][0], 'few minutes ago' ), 'told a moment ago: it says so' );
$tells = array( 'people' => 0, 'told' => 0, 'lately' => 0 );
check( false !== strpos( $tell( 7, $ours )->data['said'][0], 'Nobody else' ), 'nobody else is on it: it says so' );
$tells = null;
check( ! $tell( 7, $ours )->ok && 'job' === row_of( $ours )['share'], 'an answer that did not come is said, and the note stays shared' );
$tells = array( 'people' => 1, 'told' => 1, 'lately' => 0 );
$told  = array();
$both  = note( 7, 'Two ladders', array( 'project_id' => $A ) );
$r     = ask( 7, 'znote_set_share', array( 'id' => $both, 'share' => 'job', 'tell' => '1' ) );
check( $r->ok && 'job' === row_of( $both )['share'] && 1 === count( $told ) && array( 'Told 1 person in Messages.' ) === $r->data['said'], 'ticked with the press that shares it: shared, and told once', $r->data );
// Copied to the CRM: only what is shared, by its writer, and only as the app that has the job answers.
$copied = array();
$takes  = array( 'ok' => true );
add_filter( 'zdz_notes_copy_to_crm', static function ( $v, $uid, $pid, $job, $text ) use ( &$copied, &$takes ) { $copied[] = array( $uid, $job, $text ); return $takes; }, 10, 5 );
check( ! ask( 8, 'znote_copy_crm', array( 'id' => $both, 'job' => 12 ) )->ok && ! $copied, 'somebody else does not copy it' );
$r = ask( 7, 'znote_copy_crm', array( 'id' => $both, 'job' => 12 ) );
check( $r->ok && 1 === count( $copied ) && 12 === $copied[0][1] && array( 'Copied to the CRM.' ) === $r->data['said'], 'its writer copies it, from that job', $r->data );
$takes = array( 'ok' => false, 'error' => 'no answer' );
check( ! ask( 7, 'znote_copy_crm', array( 'id' => $both, 'job' => 12 ) )->ok, 'a CRM that did not take it is said' );
$copied = array();
ask( 7, 'znote_set_share', array( 'id' => $both, 'share' => 'me', 'tell' => '1' ) );
check( ! ask( 7, 'znote_copy_crm', array( 'id' => $both, 'job' => 12 ) )->ok && ! $copied, 'a note that is only its writer\'s never leaves the site' );
check( 1 === count( $told ), 'taking it back tells nobody' );
NT_Jobs::$p[ $A ]['open'] = array( 8, 12, 20 );
check( ! $tell( 7, $ours )->ok && 1 === count( $told ), 'nor does a writer who can no longer open the job' );
NT_Jobs::$p[ $A ]['open'] = array( 7, 8, 12, 20 );
ask( 7, 'znote_remove', array( 'id' => $both ) );

$list = ask( 8, 'znote_for_project', array( 'project_id' => $A ) );
$ids  = array_column( $list->data['items'], 'id' );
check( in_array( $ours, $ids, true ) && ! in_array( $mine, $ids, true ) && ! in_array( $gate, $ids, true ), 'the job\'s list for a colleague: what is shared, and never what is not', $ids );
check( array( $ours ) === $ids, '... and only that job\'s, though every id gives the same number', $ids );
$one = $list->data['items'][0];
check( 'AR' === $one['author'] && false === $one['mine'] && false === $one['can_edit'] && false === $one['can_remove'] && ! array_key_exists( 'charts', $one ), '... from AR, not theirs to change', $one );
check( array() === ask( 9, 'znote_for_project', array( 'project_id' => $B ) )->data['items'], 'another job of the same number has none of them' );
$x = ask( 9, 'znote_for_project', array( 'project_id' => $A ) );
$y = ask( 9, 'znote_for_project', array( 'project_id' => NT_Jobs::id( 77 ) ) );
check( 404 === $x->status && $x->data === $y->data, 'the list of a job they may not open: as one that is not there' );
$r = ask( 7, 'znote_for_project', array( 'project_id' => $A ) );
check( in_array( $mine, array_column( $r->data['items'], 'id' ), true ) && true === $r->data['can_add'] && '1001 Example Lane' === $r->data['label'], 'the writer\'s own list has both' );

/* ------------------------------------------------------------------ Today */

$wpdb->query( 'DELETE FROM wp_zdz_notes' );
NT_Jobs::$p[ $A ]['day'] = '';
$make = static function ( int $uid, string $kind, string $date = '', string $share = 'me', string $pid = '' ) {
	$id = note( $uid, "note $kind $date", '' === $pid ? array() : array( 'project_id' => $pid ) );
	if ( 'job' === $share ) { ask( $uid, 'znote_set_share', array( 'id' => $id, 'share' => 'job' ) ); }
	if ( 'none' !== $kind ) { $r = ask( $uid, 'znote_set_when', array( 'id' => $id, 'kind' => $kind, 'date' => $date ) ); if ( ! $r->ok ) { throw new RuntimeException( json_encode( $r->data ) ); } }
	return $id;
};
$now_day = $make( 7, 'date', day( 0 ) );
$yday    = $make( 7, 'date', day( -1 ) );
$morrow  = $make( 7, 'date', day( 1 ) );
$never   = $make( 7, 'none' );
check( array( $now_day => 'today', $yday => 'yesterday' ) === today_of( 7 ), 'today\'s first, yesterday\'s again until Done; not tomorrow\'s, not a note with no reminder', today_of( 7 ) );
ask( 7, 'znote_done', array( 'id' => $now_day, 'done' => 1 ) );
check( ! isset( today_of( 7 )[ $now_day ] ), 'Done takes it off' );
ask( 7, 'znote_done', array( 'id' => $now_day, 'done' => 1 ) );
ask( 7, 'znote_done', array( 'id' => $now_day, 'done' => 0 ) );
check( isset( today_of( 7 )[ $now_day ] ), '... and Undo puts it back' );
ask( 7, 'znote_done', array( 'id' => $now_day, 'done' => 1 ) );
ask( 7, 'znote_set_when', array( 'id' => $now_day, 'kind' => 'date', 'date' => day( 0 ) ) );
check( isset( today_of( 7 )[ $now_day ] ), 'a time set again is a new reminder' );
later( 86400 );
check( 'yesterday' === ( today_of( 7 )[ $now_day ] ?? '' ) && ! isset( today_of( 7 )[ $yday ] ) && 'today' === ( today_of( 7 )[ $morrow ] ?? '' ), 'the day turns by the site\'s own time', today_of( 7 ) );
later( -86400 );

$team = $make( 7, 'date', day( 0 ), 'me', $A );
check( ! isset( today_of( 12 )[ $team ] ), 'Just you: on nobody else\'s Today' );
ask( 7, 'znote_set_share', array( 'id' => $team, 'share' => 'job' ) );
check( isset( today_of( 12 )[ $team ] ) && isset( today_of( 8 )[ $team ] ), 'on the job: on the Today of everyone on it' );
check( ! isset( today_of( 20 )[ $team ] ), '... not of an owner who may open the job and is not on it' );
check( ! isset( today_of( 9 )[ $team ] ), '... nor of someone who may not open it' );
$GLOBALS['NT']['uid'] = 20;
check( '' === ZNOTE_Today::due( row_of( $team ), 20, day( 0 ), day( -1 ) ) && 'today' === ZNOTE_Today::due( row_of( $team ), 12, day( 0 ), day( -1 ) ), '... decided for each note, not only by which were looked up' );
ask( 12, 'znote_done', array( 'id' => $team, 'done' => 1 ) );
check( ! isset( today_of( 12 )[ $team ] ) && isset( today_of( 8 )[ $team ] ) && isset( today_of( 7 )[ $team ] ), 'Done is each person\'s own' );
NT_Jobs::$p[ $A ]['open'] = array( 7, 12, 20 );
check( ! isset( today_of( 8 )[ $team ] ), 'on the job but no longer able to open it: not on their Today' );
NT_Jobs::$p[ $A ]['open'] = array( 7, 8, 12, 20 );

$inst = $make( 7, 'install_day', '', 'me', $A );
$next = $make( 7, 'next_visit', '', 'me', $A );
check( ! isset( today_of( 7 )[ $inst ] ), 'the install day, not on the calendar: not today' );
NT_Jobs::$p[ $A ]['day'] = day( 0 );
check( 'today' === ( today_of( 7 )[ $inst ] ?? '' ), '... today when the calendar says so' );
NT_Jobs::$p[ $A ]['day'] = day( 2 );
check( ! isset( today_of( 7 )[ $inst ] ), '... not two days before' );
NT_Jobs::$p[ $A ]['day'] = '';
NT_Jobs::$p[ $A ]['at']  = array( 7 );
check( ! isset( today_of( 7 )[ $next ] ), 'the next visit is never the one it was written on' );
later( 2 * 86400 );
$t = today_of( 7 );
check( 'here' === ( $t[ $next ] ?? '' ) && 'here' === ( $t[ $inst ] ?? '' ), 'two days on, at the house: the next visit, and an install day no calendar holds', $t );
ask( 7, 'znote_set_when', array( 'id' => $next, 'kind' => 'next_visit' ) );
check( ! isset( today_of( 7 )[ $next ] ), 'set again today, it is the visit after this one' );
NT_Jobs::$p[ $A ]['at'] = array( 12 );
check( ! isset( today_of( 7 )[ $inst ] ), 'someone else\'s photos there do not put this person there' );
later( -2 * 86400 );

for ( $i = 0; $i < 30; $i++ ) { $make( 9, 'date', day( 0 ) ); }
$r = ask( 9, 'znote_today' );
check( 20 === count( $r->data['items'] ) && 10 === $r->data['more'], 'at most twenty, with how many more', array( count( $r->data['items'] ), $r->data['more'] ) );
foreach ( array( 'WHERE author_id = 9' => 9, "anchor_kind = 'project' AND anchor_id IN" => 8, "mkt_ref <> ''" => 9 ) as $part => $who ) {
	$wpdb->break = $part;
	$r = ask( $who, 'znote_today' );
	check( ! $r->ok && 503 === $r->status, 'a Today that cannot be read in full says so, and is never an empty day: ' . $part );
}
$wpdb->break = 'ORDER BY created_at';
check( 503 === ask( 9, 'znote_mine' )->status && 503 === ask( 8, 'znote_for_project', array( 'project_id' => $A ) )->status, '... and so do the lists' );
$wpdb->break = 'WHERE id = ';
$late        = 'That note could not be read just now. Try again in a minute.';
foreach ( array( 'znote_one' => array(), 'znote_edit' => array( 'body' => 'x' ), 'znote_remove' => array(), 'znote_done' => array( 'done' => '1' ) ) as $act => $more ) {
	$r = ask( 7, $act, array( 'id' => $two ) + $more );
	check( ! $r->ok && $late === $r->data && ( 'znote_one' !== $act && 'znote_done' !== $act || 503 === $r->status ), "one note that cannot be read is not called gone: $act", $r->data );
}
$wpdb->break = '';
check( 404 === ask( 7, 'znote_one', array( 'id' => 99999 ) )->status && 'That note is not there any more.' === ask( 7, 'znote_one', array( 'id' => 99999 ) )->data, '... and one that is gone still is' );
$down = false;   // the Jobs app cannot read its own tables
$old  = $GLOBALS['NT']['filters']['zdz_notes_project'];
$GLOBALS['NT']['filters']['zdz_notes_project'] = array( 10 => array( array( static function ( $v, $pid, $uid ) use ( &$down, $old, $wpdb ) {
	if ( $down ) {
		$wpdb->last_error = 'gone away';
		return null;
	}
	return $old[10][0][0]( $v, $pid, $uid );
}, 3 ) ) );
$theirs = note( 7, 'For everyone', array( 'project_id' => $A ) );
ask( 7, 'znote_set_share', array( 'id' => $theirs, 'share' => 'job' ) );
$down = true;
$r    = ask( 8, 'znote_one', array( 'id' => $theirs ) );
check( 503 === $r->status && $late === $r->data && 503 === ask( 8, 'znote_for_project', array( 'project_id' => $A ) )->status, 'nor when it is the job that cannot be read' );
$down = false;
check( ask( 8, 'znote_one', array( 'id' => $theirs ) )->ok && 404 === ask( 9, 'znote_for_project', array( 'project_id' => $A ) )->status, '... and then all is as before' );
$GLOBALS['NT']['filters']['zdz_notes_project'] = $old;

/* ------------------------------------------------------------------ why a note is on a job is its writer's */

NT_Jobs::$cands = array( array( 'id' => $A, 'why' => 'here', 'sure' => true ) );
$there = note( 7, 'Written there' );
NT_Jobs::$cands = array();
ask( 7, 'znote_set_share', array( 'id' => $there, 'share' => 'job' ) );
$seen = static function ( int $uid ) use ( $A, $there ) {
	return array_column( ask( $uid, 'znote_for_project', array( 'project_id' => $A ) )->data['items'], 'anchor', 'id' )[ $there ];
};
check( 'here' === $seen( 7 )['why'] && '' === $seen( 8 )['why'] && $A === $seen( 8 )['id'], '"where you were" says where they have been: a colleague reads the note, not that', $seen( 8 ) );
check( '' === ask( 8, 'znote_one', array( 'id' => $there ) )->data['note']['anchor']['why'], '... however the note is opened' );
$wpdb->query( "DELETE FROM wp_zdz_notes WHERE id IN ( $theirs, $there )" );

/* ------------------------------------------------------------------ edit, remove, My notes */

$r = ask( 7, 'znote_edit', array( 'id' => $next, 'body' => 'Next time, the side gate for $90' ) );
check( $r->ok && 'Next time, the side gate for' === row_of( $next )['body'] && true === $r->data['note']['edited'], 'edited, by the same rules as a new one on that job', row_of( $next ) );
check( 'note next_visit' === $wpdb->get_var( "SELECT was FROM wp_zdz_note_log WHERE note_id = $next AND action = 'edit'" ), 'the earlier words are in the history' );
check( ! ask( 8, 'znote_edit', array( 'id' => $team, 'body' => 'x' ) )->ok, 'only the writer edits' );
check( ! ask( 8, 'znote_remove', array( 'id' => $team ) )->ok && null === row_of( $team )['deleted_at'], 'a colleague cannot remove it' );
check( ! ask( 20, 'znote_remove', array( 'id' => $never ) )->ok, 'an owner cannot remove what they cannot read' );
check( ask( 20, 'znote_remove', array( 'id' => $team ) )->ok && 20 === (int) row_of( $team )['deleted_by'], 'an owner may remove one shared on a job' );
check( ask( 7, 'znote_remove', array( 'id' => $never ) )->ok && null !== row_of( $never )['deleted_at'] && ! ask( 7, 'znote_one', array( 'id' => $never ) )->ok, 'the writer removes their own: hidden, with who and when' );
$r = ask( 7, 'znote_mine' );
check( array( $next, $inst, $morrow, $yday, $now_day ) === array_column( $r->data['items'], 'id' ) && false === $r->data['more'], 'My notes: their own, the newest first, none that were removed', array_column( $r->data['items'], 'id' ) );
for ( $i = 0; $i < 45; $i++ ) { $make( 12, 'none' ); }
$p1 = ask( 12, 'znote_mine', array( 'pg' => 1 ) )->data;
$p2 = ask( 12, 'znote_mine', array( 'pg' => 2 ) )->data;
check( 40 === count( $p1['items'] ) && true === $p1['more'] && 5 === count( $p2['items'] ) && false === $p2['more'] && ! array_intersect( array_column( $p1['items'], 'id' ), array_column( $p2['items'], 'id' ) ), 'by the page' );

/* ------------------------------------------------------------------ the company's data file */

$rows = $wpdb->get_results( 'SELECT * FROM wp_zdz_notes' );
$wpdb->query( "UPDATE wp_zdz_notes SET lat = '40.1' WHERE id = $team" );
$rows = $wpdb->get_results( 'SELECT * FROM wp_zdz_notes' );
$kept = apply_filters( 'zdz_export_table_rows', $rows, 'zdz_notes' );
check( array( $team ) === array_map( 'intval', array_column( $kept, 'id' ) ), 'only what was shared on a job goes into the company\'s data file', array_column( $kept, 'id' ) );
check( null === $kept[0]['lat'] && null === $kept[0]['read_json'], '... without where its writer stood' );
check( array() === apply_filters( 'zdz_export_table_rows', $wpdb->get_results( 'SELECT * FROM wp_zdz_note_log' ), 'zdz_note_log' ), 'the history never goes' );
$done = apply_filters( 'zdz_export_table_rows', array( array( 'note_id' => $team, 'user_id' => 12 ), array( 'note_id' => $now_day, 'user_id' => 7 ) ), 'zdz_note_done' );
check( array( $team ) === array_column( $done, 'note_id' ), 'nor who pressed Done on a private note', $done );
check( array( array( 'id' => 1 ) ) === apply_filters( 'zdz_export_table_rows', array( array( 'id' => 1 ) ), 'zml_photos' ), 'another app\'s rows are left alone' );

/* ------------------------------------------------------------------ the tables */

$sql = file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/notes/includes/class-znote-db.php' );
check( ! preg_match( '/^  \w+_key /m', $sql ), 'no column is named like a secret: the data file would blank it and it could not come back' );
$GLOBALS['NT']['no_columns'] = array( 'mkt_ref' );
delete_option( ZNOTE_DB::OPTION );
ZNOTE_DB::maybe_install();
check( ! ZNOTE_DB::ready(), 'a column that could not be made: not ready' );
$r = ask( 7, 'znote_add', array( 'body' => 'x' ) );
check( 503 === $r->status, '... and Notes says so, rather than failing every note' );
$GLOBALS['NT']['no_columns'] = array();
ZNOTE_DB::maybe_install();
check( ! ZNOTE_DB::ready(), '... not tried again on every page' );
later( 301 );
ZNOTE_DB::maybe_install();
check( ZNOTE_DB::ready() && false === get_transient( ZNOTE_DB::RETRY ), '... tried again a few minutes later: ready' );
check( ask( 7, 'znote_add', array( 'body' => 'x' ) )->ok, 'and notes are saved again' );
znote_activate();
check( ZNOTE_DB::ready(), 'activating again changes nothing' );
wp_schedule_single_event( 5, ZNOTE_Read::CRON );
znote_deactivate();
check( false === wp_next_scheduled( ZNOTE_Read::CRON ), 'deactivating takes the scheduled job away' );

/* ------------------------------------------------------------------ the settings */

ZNOTE_Settings::register();
check( array( 'znote_reader_mode', 'znote_privacy_view_mode' ) === array_keys( $GLOBALS['NT']['settings'] ), 'two switches' );
foreach ( $GLOBALS['NT']['settings'] as $name => $s ) {
	check( 'zdz_core_settings_group' === $s[0] && 'off' === $s[1]['default'] && 'off' === call_user_func( $s[1]['sanitize_callback'], '1' ) && 'on' === call_user_func( $s[1]['sanitize_callback'], 'on' ), "$name: off until it is turned on" );
}
ob_start();
do_action( 'zdz_core_settings_rows' );
$html = ob_get_clean();
check( 2 === substr_count( $html, '<select' ) && 2 === substr_count( $html, 'value="off"  selected' ) + substr_count( $html, 'value="off" selected' ) && false !== strpos( $html, 'has no effect until it does' ), 'both drawn, off, and saying that nothing reads notes here yet', $html );

finish();
