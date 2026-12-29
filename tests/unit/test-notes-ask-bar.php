<?php
/**
 * A reminder from the ask bar, saved at once (ZNOTE_Remind::save): for whom, when and on which job; what is asked before
 * anything is saved; and that it never shares a note on a job the person did not mean.
 *
 * Stand-alone (its own PHP process). Run: php tests/unit/test-notes-ask-bar.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/notes-env.php';
global $wpdb;

$count = static function () use ( $wpdb ) { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zdz_notes WHERE deleted_at IS NULL' ); };
$say   = static function ( string $words, array $more = array(), int $uid = 7 ) { return ask( $uid, 'znote_remind', array( 'words' => $words ) + $more ); };
$kept  = static function ( NT_Reply $r ) { return $r->ok && ! empty( $r->data['note'] ) ? row_of( (int) $r->data['note']['id'] ) : null; };

/* ================================================================== no app answers for jobs */

$r   = $say( 'remind me tomorrow to call the supplier' );
$row = $kept( $r );
check( true === $r->data['saved'] && 'Call the supplier' === $row['body'] && day( 1 ) === $row['when_date'] && 'said' === $row['when_by'] && 'ask' === $row['origin'] && 'me' === $row['share'], 'saved at once: the words without "remind me" and the day, just theirs', $row );
$r = $say( 'remind me to call the supplier' );
check( day( 1 ) === $kept( $r )['when_date'] && 'guess' === $kept( $r )['when_by'] && array( 'No day was said, so: tomorrow.' ) === $r->data['lines'], 'no day said: tomorrow, and the sheet says so', $r->data['lines'] );
$n = $count();
foreach ( array( 'remind the crew to bring gloves', 'remind me next time I\'m at the Rivera house to measure', 'remind me on the install day to bring screws' ) as $q ) {
	$r = $say( $q );
	check( ! $r->ok && 400 === $r->status && false !== strpos( $r->data, 'no jobs to keep notes on here yet' ) && $n === $count(), 'what needs a job is refused in plain words: ' . $q, $r->data );
}
$row = $kept( $say( 'remind me tomorrow to bring the samples to the Rivera job' ) );
check( 'Bring the samples (the Rivera job)' === $row['body'] && '' === $row['anchor_kind'], 'a job named where none are kept: its name stays in the words', $row );

/* ================================================================== with jobs */

NT_Jobs::on();
$A    = NT_Jobs::add( 1, array( 'label' => '1001 Example Lane', 'open' => array( 7, 8, 20 ), 'on' => array( 7, 8 ), 'names' => array( 'Alex Rivera' ), 'streets' => array( '1001 Example Lane' ) ) );
$B    = NT_Jobs::add( 2, array( 'label' => '2 Maple Street', 'open' => array( 7 ), 'on' => array( 7 ), 'names' => array( 'Jordan Carter' ), 'streets' => array( '2 Maple Street' ) ) );
$C    = NT_Jobs::add( 3, array( 'label' => '3 Oak Street', 'open' => array( 8 ), 'on' => array( 8 ), 'names' => array( 'Casey Blake' ) ) );
$one  = static function ( string $id, string $why = 'named', bool $sure = true ) { return array( 'id' => $id, 'why' => $why, 'sure' => $sure ); };
$find = static function ( array $by ) { NT_Jobs::$asked = array(); NT_Jobs::$find = static function ( $w ) use ( $by ) { return array_key_exists( $w, $by ) ? $by[ $w ] : array(); }; };
$searched = static function () { return array_values( preg_grep( '/^find:/', NT_Jobs::$asked ) ); };

$find( array( 'Rivera' => array( $one( $A ) ) ) );
$r   = $say( 'remind everyone on the Rivera job to bring gloves' );
$row = $kept( $r );
check( $A === $row['anchor_id'] && 'named' === $row['anchor_why'] && 'job' === $row['share'] && 'install_day' === $row['when_kind'] && 'guess' === $row['when_by'] && 'Bring gloves' === $row['body'], 'for everyone, on the job that was named: there at once, on the install day', $row );
check( array( 'Everyone on the job sees it on the Project. Nobody is sent a message.' ) === $r->data['lines'], '... saying who sees it, and that nobody is messaged', $r->data['lines'] );
check( in_array( (int) $row['id'], array_column( ask( 8, 'znote_for_project', array( 'project_id' => $A ) )->data['items'], 'id' ), true ), '... and a colleague finds it there' );
$row = $kept( $say( 'remind me on Friday to bring the ladder to the Rivera job' ) );
check( $A === $row['anchor_id'] && 'me' === $row['share'] && day( 4 ) === $row['when_date'], 'just for them, on that job, on that day', $row );
$row = $kept( $say( 'note to self the Rivera job has a dog' ) );
check( $A === $row['anchor_id'] && 'none' === $row['when_kind'], '"note to self": a note there, with no reminder', $row );

/* ------------------------------------------------------------------ more than one, or not certain */

$find( array( 'Rivera' => array( $one( $A ), $one( $B ), $one( $C ) ) ) );
$n = $count();
$q = 'remind me next time I\'m at the Rivera house to use 1/2" screws';
$r = $say( $q );
check( $r->ok && false === $r->data['saved'] && 'job' === $r->data['need'] && array( $A, $B ) === array_column( $r->data['choices'], 'id' ) && 'Use 1/2" screws' === $r->data['words'] && $n === $count(), 'two jobs fit: which one? Nothing is saved, and one they may not open is not named', $r->data );
NT_Jobs::$asked = array();
$row = $kept( $say( $q, array( 'project_id' => $A ) ) );
check( $A === $row['anchor_id'] && 'chosen' === $row['anchor_why'] && 'next_visit' === $row['when_kind'] && 'Use 1/2" screws' === $row['body'], 'the choice pressed: on that one', $row );
check( array() === $searched(), '... without searching again' );
check( 'Use 1/2" screws (the Rivera house)' === $kept( $say( $q, array( 'project_id' => $B ) ) )['body'], 'another chosen: the name that was said stays in the words' );
$row = $kept( $say( 'remind me tomorrow to call Sam at the Rivera job', array( 'project_id' => $B ) ) );
check( 'Call Sam (the Rivera job)' === $row['body'], 'a choice that is not called that keeps the name that was said', $row );
$r = $say( 'remind me tomorrow to call Sam at the Rivera job' );
check( false === $r->data['saved'], 'a name two jobs fit is asked about also when the reminder is just theirs' );
$find( array( 'Ash' => array( $one( $A, 'named', false ) ) ) );
$r = $say( 'remind everyone on the Ash job to bring boots' );
check( false === $r->data['saved'] && array( $A ) === array_column( $r->data['choices'], 'id' ), 'a part of a name is not certain: asked, not shared' );
foreach ( array( $C, '1', 'x y', NT_Jobs::id( 50 ) ) as $bad ) {
	check( ! $say( $q, array( 'project_id' => $bad ) )->ok, 'a choice that is not theirs, or no id: refused: ' . $bad );
}

/* ------------------------------------------------------------------ no job by that name */

$find( array() );
NT_Jobs::$cands = array();
$r   = $say( 'remind me tomorrow to bring the samples to the Blake job' );
$row = $kept( $r );
check( '' === $row['anchor_kind'] && 'Bring the samples (the Blake job)' === $row['body'] && array( 'No job of yours matched "Blake".' ) === $r->data['lines'], 'on no job, the name kept, and the sheet says so', $r->data );
$find( array( 'Blake' => null ) );
check( ! preg_grep( '/matched/', $say( 'remind me tomorrow to bring the samples to the Blake job' )->data['lines'] ), 'a search that was not made is not said to have found nothing' );
$find( array( '' => array( $one( $A, 'mine' ), $one( $B, 'mine' ) ) ) );
$n = $count();
$r = $say( 'remind the crew to wear boots when we install' );
check( false === $r->data['saved'] && array( $A, $B ) === array_column( $r->data['choices'], 'id' ) && array( 'find: wear boots when we install (said)', 'find:' ) === $searched() && $n === $count(), 'everyone, and no job said: their own jobs to choose from', $r->data );

/* ------------------------------------------------------------------ where the phone is */

$here = array( 'lat' => '40.11', 'lng' => '-88.2', 'acc' => '8' );
$find( array( 'Rivera' => array(), 'Blake' => array(), '' => array( $one( $A, 'mine' ) ) ) );
NT_Jobs::$cands = array( $one( $B, 'here' ) );
$row = $kept( $say( 'remind me to check the side gate', $here ) );
check( $B === $row['anchor_id'] && 'here' === $row['anchor_why'] && 'install_day' === $row['when_kind'] && null !== $row['lat'], 'at a job, none named: on that job, with the place kept', $row );
$row = $kept( $say( 'remind me tomorrow to check the gate at the Carter job', $here ) );
check( $B === $row['anchor_id'] && 'Check the gate' === $row['body'], 'the job they are at is the one they named', $row );
$n = $count();
$r = $say( 'remind everyone on the Blake job to bring gloves', $here );
check( false === $r->data['saved'] && array( $B, $A ) === array_column( $r->data['choices'], 'id' ) && $n === $count(), 'another job was named: the one they stand at is offered, with one of their own, and never shared with its people', $r->data );
$r   = $say( 'remind me tomorrow to call the Blake house', $here );
$row = $kept( $r );
check( '' === $row['anchor_kind'] && array( $B ) === array_column( $r->data['ask'], 'id' ) && 'Call the Blake house' === $row['body'], '... nor is a note of their own put there quietly', $r->data );
NT_Jobs::$cands = array( $one( $A, 'here' ), $one( $B, 'here' ) );
$r = $say( 'remind me to check the gate', $here );
check( '' === $kept( $r )['anchor_kind'] && 2 === count( $r->data['ask'] ) && 'date' === $kept( $r )['when_kind'], 'two at one house: saved on no job, and asked which' );
NT_Jobs::$cands = array();

/* ================================================================== refusals: nothing saved */

$n = $count();
foreach ( array(
	'remind me on Feb 30 to call'                  => 'That day is not on the calendar',
	'remind me fri to call the yard'               => 'I could not tell which day. Say it like "tomorrow", "Friday" or "Dec 3".',
	'remind me on Nov 24, 2030 to call'            => 'Notes can remind you from today up to two years ahead.',
	'remind me'                                    => 'Say what to be reminded of',
	'remind me tomorrow'                           => 'Say what to be reminded of',
	'how do I set a reminder'                      => 'Start with "Remind me to',
	'remind me what the gate code is'              => 'Start with "Remind me to',
	''                                             => 'Start with "Remind me to',
) as $q => $why ) {
	$r = $say( $q );
	check( ! $r->ok && 400 === $r->status && 0 === strpos( $r->data, $why ), 'refused in plain words: "' . $q . '"', $r->data );
}
$r = $say( 'remind me tomorrow to pay $450', array( 'project_id' => $A ) );
check( 'Pay' === $kept( $r )['body'], 'on a job the words keep what a note there may keep' );
$n = $count();
check( ! $say( 'remind me tomorrow to $450', array( 'project_id' => $A ) )->ok && $n === $count(), 'nothing but an amount on a job they chose: refused, never saved on no job instead' );
NT_Jobs::$find = static function ( $w ) use ( $one, $A ) { return array( $one( $A ) ); };
$wpdb->break = "share = 'job'";
$r = $say( 'remind everyone on the Rivera job to bring gloves' );
$wpdb->break = '';
check( ! $r->ok && $n === $count(), 'a step that fails takes the reminder back off: nothing half set', $r->data );
foreach ( array( 30 => 403, 14 => 403, 0 => 401 ) as $who => $code ) {
	check( $code === $say( 'remind me tomorrow to call', array(), $who )->status, "refused for $who" );
}

/* ================================================================== what only the bar may say */

$row = row_of( note( 7, 'From a page', array( 'project_id' => $A, '_why' => 'named', '_no_guess' => '1' ) ) );
check( 'opened' === $row['anchor_why'], 'a page cannot say why a job was chosen', $row );
NT_Jobs::$cands = array( $one( $B, 'here' ) );
check( $B === row_of( note( 7, 'x', array( '_no_guess' => '1' ) + $here ) )['anchor_id'], '... nor turn off looking for it' );

/* ================================================================== an hour, and marketing */

$r = $say( 'remind me tomorrow at 3pm to call Sam' );
check( in_array( 'Notes come up on your Today list by the day, not at an hour.', $r->data['lines'], true ), 'an hour is noticed: notes come up by the day', $r->data['lines'] );
check( 'Call Sam (at 3pm)' === $kept( $r )['body'], '... and the hour stays in its words, so it can still be read on the day', $kept( $r ) );
NT_Marketing::on();
NT_Marketing::$items = array( 'trailer:3' => array( 'label' => 'The trailer', 'see' => array( 8 ) ) );
NT_Marketing::$here  = array( array( 'key' => 'trailer:3', 'kind' => 'trailer', 'm' => 4, 'area' => false ) );
$r = $say( 'remind everyone on the Rivera job to bring gloves', $here );
check( 'trailer:3' === $kept( $r )['mkt_ref'] && false !== strpos( implode( ' ', $r->data['lines'] ), 'on the card for the trailer too' ), 'at a trailer, for everyone: says who else will see it', $r->data['lines'] );

/* ================================================================== a Privacy View account */

update_option( ZNOTE_Privacy_View::MODE_OPTION, 'on' );
ZDZ_Privacy_View::$on = array( 21 );
NT_Jobs::$asked = array();
$r   = $say( 'remind me tomorrow to check the list at the Rivera job', $here, 21 );
$row = $kept( $r );
check( '' === $row['anchor_kind'] && null === $row['lat'] && '' === $row['mkt_ref'] && 'Check the list (the Rivera job)' === $row['body'], 'saved on no job, with no place and no marketing', $row );
check( ! array_intersect( array( 'candidates', 'find:Rivera' ), NT_Jobs::$asked ), '... and nothing was looked up: a code must never confirm a guessed name', NT_Jobs::$asked );
$r = $say( 'remind everyone on the Rivera job to bring gloves', $here, 21 );
check( ! $r->ok && false !== strpos( $r->data, 'Privacy View' ) && ! array_intersect( array( 'candidates', 'find:Rivera', 'find:' ), NT_Jobs::$asked ), 'for everyone: refused, and nothing looked up', $r->data );

finish();
