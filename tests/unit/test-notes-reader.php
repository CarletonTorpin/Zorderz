<?php
/**
 * The optional reader (ZNOTE_Read): off until an administrator turns it on; after the reply, never before it; what it may
 * set and what it may only suggest; and what happens when the hub does not answer or the note changes meanwhile.
 *
 * Stand-alone (its own PHP process). Run: php tests/unit/test-notes-reader.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/notes-env.php';
global $wpdb;

NT_Jobs::on();
NT_Charts::on();
$A    = NT_Jobs::add( 1, array( 'open' => array( 7, 8, 20 ), 'on' => array( 7, 8 ), 'day' => day( 9 ) ) );
$B    = NT_Jobs::add( 2, array( 'open' => array( 7 ), 'on' => array( 7 ) ) );
$json = static function ( int $id ): array { return (array) json_decode( (string) row_of( $id )['read_json'], true ); };
$bits = static function ( int $id, int $uid = 7 ) { return ask( $uid, 'znote_one', array( 'id' => $id ) )->data['note']['charts'] ?? null; };
$says = static function ( string $when, string $date = '', bool $crew = false ) { NT_Charts::$answer = array( 'when' => $when, 'date' => $date, 'for_crew' => $crew ); };
$read = static function ( int $id ): string { ZNOTE_Notes::flush_memo(); NT_Charts::$sent = array(); return ZNOTE_Read::read_one( $id ); };
/** A note written and left waiting (the request ends on a server that cannot send its reply first). */
$left = static function ( int $uid, string $body, array $fields = array() ) { ZNOTE_Read::$finish = static function () { return false; }; $id = note( $uid, $body, $fields ); end_request(); ZNOTE_Read::$finish = static function () { return true; }; return $id; };

/* ================================================================== off */

$says( 'date', day( 3 ), true );
$n = note( 7, 'Call Sam on Thursday' );
end_request();
check( array() === NT_Charts::$sent && 'none' === row_of( $n )['read_state'] && null === row_of( $n )['read_json'], 'off by default: nothing is queued and nothing is sent', row_of( $n ) );
check( false === $bits( $n )['reading'] && false === wp_next_scheduled( ZNOTE_Read::CRON ), '... and nothing says it is being read' );
check( 'off' === $read( $n ) && array() === NT_Charts::$sent, '... however it is asked' );

update_option( ZNOTE_Read::MODE_OPTION, 'on' );
check( 'not_queued' === $read( $n ), 'turning it on reads no older note' );

/* ================================================================== after the reply */

$r = ask( 7, 'znote_add', array( 'body' => 'Everyone bring gloves', 'origin' => 'project', 'project_id' => $A ) );
$n = (int) $r->data['note']['id'];
check( 'queued' === row_of( $n )['read_state'] && array() === NT_Charts::$sent && true === $r->data['note']['charts']['reading'], 'the reply goes back first: queued, nothing asked yet' );
$says( 'install_day', '', true );
end_request();
check( 1 === count( NT_Charts::$sent ), 'then it is read, in the same request' );
$s = NT_Charts::$sent[0];
$k = array_keys( $s );
sort( $k );
check( array( 'install_day', 'on_job', 'origin', 'text', 'uid', 'when_now', 'written' ) === $k, 'sent: the writer and six things about the note; never a place, an id or a name', $k );
check( 7 === $s['uid'] && true === $s['on_job'] && 'project' === $s['origin'] && 'none' === $s['when_now'] && day( 9 ) === $s['install_day'] && '2026-11-23 15:00' === $s['written'], '... written in the site\'s own time', $s );
$row = row_of( $n );
check( 'install_day' === $row['when_kind'] && 'charts' === $row['when_by'] && 'me' === $row['share'] && 'done' === $row['read_state'], 'nobody chose a time, so it set one; the note is still just the writer\'s', $row );
check( array( 'reading' => false, 'set_when' => true, 'was' => array( 'kind' => 'none', 'date' => '' ), 'crew' => true ) === $bits( $n ), 'the writer is told: it set the time (Undo: none), and it may be for the crew', $bits( $n ) );
check( 0 === (int) $wpdb->get_var( "SELECT user_id FROM wp_zdz_note_log WHERE note_id = $n AND action = 'when_charts'" ), 'the history says who did it, and it was not the writer' );

$says( 'none' );
$n2 = $left( 7, 'The ladder is in the shed' );
check( array() === array_slice( NT_Charts::$sent, 1 ) && 'queued' === row_of( $n2 )['read_state'], 'a server that would keep the writer waiting does not read it in the request at all' );
check( wp_next_scheduled( ZNOTE_Read::CRON ) <= $GLOBALS['NT']['now'] + 65, '... the scheduled job will, within about a minute' );
NT_Charts::$sent = array();
ZNOTE_Read::run_queue();
check( array() === NT_Charts::$sent, '... and leaves a note this new to the request that saved it' );
later( 61 );
do_action( ZNOTE_Read::CRON );
check( 1 === count( NT_Charts::$sent ) && 'done' === row_of( $n2 )['read_state'] && 'none' === row_of( $n2 )['when_kind'], 'then reads it; "none" leaves it as it was' );

/* ================================================================== when: only where nobody chose */

$n3 = $left( 7, 'Order lamps' );
ask( 7, 'znote_set_when', array( 'id' => $n3, 'kind' => 'date', 'date' => day( 5 ) ) );
$says( 'date', day( 1 ) );
check( 'nothing' === $read( $n3 ) && day( 5 ) === row_of( $n3 )['when_date'] && 'person' === row_of( $n3 )['when_by'], 'a time the person chose is never changed' );
ask( 7, 'znote_edit', array( 'id' => $n3, 'body' => 'Order lamps tomorrow' ) );
check( 'queued' === row_of( $n3 )['read_state'] && 'nothing' === $read( $n3 ) && day( 5 ) === row_of( $n3 )['when_date'], '... not after an edit either, though new words are read again' );
foreach ( array( 'said' => false, 'person' => false, 'guess' => true, 'charts' => true ) as $by => $may ) {
	check( $may === ZNOTE_Read::may_set( array( 'when_by' => $by, 'when_kind' => 'date' ) ), "a time that is '$by': " . ( $may ? 'may' : 'may not' ) . ' be changed' );
}
check( ZNOTE_Read::may_set( array( 'when_by' => '', 'when_kind' => 'none' ) ) && ! ZNOTE_Read::may_set( array( 'when_by' => '', 'when_kind' => 'date' ) ), 'with nobody\'s name on it: only while there is no time' );

$n4 = $left( 7, 'Call the supplier' );
ZNOTE_Notes::set_when( 7, $n4, 'date', day( 1 ), 'guess' );
$says( 'date', day( 4 ) );
$wpdb->insert( 'wp_zdz_note_done', array( 'note_id' => $n4, 'user_id' => 7, 'done_at' => ZNOTE_Notes::now() ) );
check( 'when' === $read( $n4 ) && day( 4 ) === row_of( $n4 )['when_date'], 'a guess may be improved' );
check( array( 'kind' => 'date', 'date' => day( 1 ) ) === $bits( $n4 )['was'], '... and Undo goes back to that guess, not to nothing', $bits( $n4 ) );
check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zdz_note_done WHERE note_id = $n4" ), '... a Done already pressed stays pressed' );
ask( 7, 'znote_set_when', array( 'id' => $n4, 'kind' => 'date', 'date' => day( 1 ) ) );
check( false === $bits( $n4 )['set_when'] && 'person' === row_of( $n4 )['when_by'] && ! isset( $json( $n4 )['p'] ), 'undone, it is the person\'s own now' );
$n5 = $left( 7, 'Call Alex' );
ZNOTE_Notes::set_when( 7, $n5, 'date', day( 1 ), 'guess' );
$says( 'none' );
check( 'nothing' === $read( $n5 ) && day( 1 ) === row_of( $n5 )['when_date'], '"none" never clears a time' );
$n6 = $left( 7, 'On no job' );
$says( 'install_day', '', true );
check( 'nothing' === $read( $n6 ) && 'none' === row_of( $n6 )['when_kind'] && false === $bits( $n6 )['crew'], 'on no job there is no install day and no crew' );
$says( 'date', '2026-02-30' );
$n7 = $left( 7, 'A day that is not one' );
check( 'nothing' === $read( $n7 ) && 'none' === row_of( $n7 )['when_kind'], 'an answer that is no day sets nothing' );

$n8 = $left( 7, 'Set while it was read' );
NT_Charts::$answer = static function () use ( $n8 ) { ZNOTE_Notes::set_when( 7, $n8, 'date', day( 6 ) ); return array( 'when' => 'date', 'date' => day( 2 ), 'for_crew' => false ); };
$read( $n8 );
check( day( 6 ) === row_of( $n8 )['when_date'] && 'person' === row_of( $n8 )['when_by'], 'a time the person set while the hub was reading stands', row_of( $n8 ) );
check( ! ZNOTE_Notes::set_when( 7, $n8, 'date', day( 2 ), 'charts' )['ok'] && day( 6 ) === row_of( $n8 )['when_date'], '... the write itself refuses, whatever was read before it' );

/* ================================================================== the crew: a suggestion */

check( true === $bits( $n )['crew'], 'the suggestion stands' );
ask( 7, 'znote_set_share', array( 'id' => $n, 'share' => 'job' ) );
check( 'job' === row_of( $n )['share'] && false === $bits( $n )['crew'] && ! isset( $json( $n )['c'] ), 'the writer shares it with a press of their own' );
check( null === $bits( $n, 8 ), 'a colleague who reads it is told nothing about any of this' );
$says( 'none', '', true );
ask( 7, 'znote_edit', array( 'id' => $n, 'body' => 'Everyone bring gloves and boots' ) );
$read( $n );
check( false === $bits( $n )['crew'] && ! isset( $json( $n )['c'] ), 'a note already shared is never suggested again' );
$n9 = $left( 7, 'Bring the long ladder', array( 'project_id' => $A ) );
check( 'crew' === $read( $n9 ) && 'me' === row_of( $n9 )['share'], 'suggested, and still just the writer\'s' );
ask( 7, 'znote_edit', array( 'id' => $n9, 'body' => 'Bring the long ladder, all of you' ) );
check( true === $bits( $n9 )['crew'] && true === $bits( $n9 )['reading'], 'it stands while new words are read' );
$says( 'none' );
$read( $n9 );
check( false === $bits( $n9 )['crew'], '... and goes when the new reading does not say so' );
$says( 'none', '', true );
ask( 7, 'znote_edit', array( 'id' => $n9, 'body' => 'Bring the long ladder, everybody' ) );
$read( $n9 );
ask( 7, 'znote_set_share', array( 'id' => $n9, 'share' => 'me' ) );
ask( 7, 'znote_edit', array( 'id' => $n9, 'body' => 'Bring the long ladder, everybody please' ) );
$read( $n9 );
check( false === $bits( $n9 )['crew'], '"Keep it to me" is not asked again on this job' );
ask( 7, 'znote_set_anchor', array( 'id' => $n9, 'project_id' => $B ) );
check( 'queued' === row_of( $n9 )['read_state'] && 'crew' === $read( $n9 ), '... on another job it is read afresh' );
ask( 7, 'znote_set_anchor', array( 'id' => $n9, 'project_id' => '' ) );
check( ! isset( $json( $n9 )['c'] ) && false === $bits( $n9 )['crew'], '... and off the job the suggestion goes' );

/* ================================================================== the hub does not answer */

$wait = $left( 7, 'The hub is asleep' );
NT_Charts::$answer = array( 'sent' => false );
for ( $i = 0; $i < 5; $i++ ) {
	check( 'wait' === $read( $wait ), 'not reached: it waits, and nothing is counted' );
}
check( 0 === (int) ( $json( $wait )['t'] ?? 0 ) && strtotime( row_of( $wait )['read_after'] . ' UTC' ) === $GLOBALS['NT']['now'] + 300, '... for five minutes at a time', row_of( $wait ) );
$says( 'date', day( 2 ) );
later( 301 );
do_action( ZNOTE_Read::CRON );
check( day( 2 ) === row_of( $wait )['when_date'], '... and is read once the hub is back' );
NT_Charts::$answer = array( 'sent' => false );
$old = $left( 7, 'Asleep for days' );
later( ZNOTE_Read::HORIZON );
check( 'failed' === $read( $old ) && array() === NT_Charts::$sent && 'none' === row_of( $old )['when_kind'], 'after two days it is left alone, exactly as written' );

$bad = $left( 7, 'The hub answers nonsense' );
NT_Charts::$answer = null;
check( 'retry' === $read( $bad ) && strtotime( row_of( $bad )['read_after'] . ' UTC' ) === $GLOBALS['NT']['now'] + 120, 'an answer that failed is a try, asked again two minutes on' );
check( 'retry' === $read( $bad ) && 'failed' === $read( $bad ) && 'not_queued' === $read( $bad ), '... three, then it is left' );
check( 'none' === row_of( $bad )['when_kind'] && 'me' === row_of( $bad )['share'] && false === $bits( $bad )['reading'], '... and the note is as its writer left it' );

/* ================================================================== the note changes, or two read at once */

$chg = $left( 7, 'First words', array( 'project_id' => $A ) );
NT_Charts::$answer = static function () use ( $chg ) { ZNOTE_Notes::edit( 7, $chg, 'Other words' ); return array( 'when' => 'date', 'date' => day( 1 ), 'for_crew' => true ); };
check( 'changed' === $read( $chg ) && 'none' === row_of( $chg )['when_kind'] && 'queued' === row_of( $chg )['read_state'], 'words changed while it was read: that answer is not used, and the new words wait their turn' );
$says( 'date', day( 1 ), true );
check( 'when+crew' === $read( $chg ) && 'Other words' === NT_Charts::$sent[0]['text'], '... and are read next' );
$took = $left( 7, 'Another reader took it over' );
NT_Charts::$answer = static function () use ( $took, $json ) { put_row( $took, array( 'read_json' => json_encode( array( 'o' => 'another' ) + $json( $took ) ) ) ); return array( 'when' => 'date', 'date' => day( 1 ), 'for_crew' => true ); };
check( 'changed' === $read( $took ) && 'none' === row_of( $took )['when_kind'], 'an answer that comes after another reader took the note over is not used' );
$says( 'none' );
put_row( $chg, array( 'body' => 'Changed behind its back', 'read_state' => 'queued', 'read_after' => null ) );
check( 'changed' === $read( $chg ) && array() === NT_Charts::$sent, 'words that were never queued are queued first, not sent' );
$del = $left( 7, 'Gone before it is read' );
ask( 7, 'znote_remove', array( 'id' => $del ) );
check( 'not_queued' === $read( $del ) && array() === NT_Charts::$sent, 'a removed note is never sent' );

$dbl   = $left( 7, 'Two readers' );
$inner = '';
NT_Charts::$answer = static function () use ( $dbl, &$inner ) { $inner = ZNOTE_Read::read_one( $dbl ); return array( 'when' => 'none', 'for_crew' => false ); };
check( 'nothing' === $read( $dbl ) && 'busy' === $inner && 1 === count( NT_Charts::$sent ), 'one reader at a time', $inner );
$says( 'none' );
put_row( $dbl, array( 'read_state' => 'reading', 'read_after' => gmdate( 'Y-m-d H:i:s', $GLOBALS['NT']['now'] + 100 ) ) );
check( 'busy' === $read( $dbl ), 'a claim that is running is respected' );
later( 101 );
check( 'nothing' === $read( $dbl ), '... one that ran out (a reader that died) is taken over' );

/* ================================================================== turned off again */

$off = $left( 7, 'Waiting when it was turned off' );
update_option( ZNOTE_Read::MODE_OPTION, 'off' );
later( 61 );
NT_Charts::$sent = array();
do_action( ZNOTE_Read::CRON );
check( array() === NT_Charts::$sent && 'none' === row_of( $off )['read_state'], 'turned off, nothing that was waiting is sent' );
update_option( ZNOTE_Read::MODE_OPTION, 'on' );

/* ================================================================== a Privacy View account */

update_option( ZNOTE_Privacy_View::MODE_OPTION, 'on' );
ZDZ_Privacy_View::$on = array( 21 );
$GLOBALS['NT']['uid'] = 21;
NT_Charts::$sent = array();
$pv = note( 21, 'A test note' );
end_request();
check( 'none' === row_of( $pv )['read_state'] && array() === NT_Charts::$sent, 'its notes are never read' );
ZDZ_Privacy_View::$on = array();
$was = $left( 21, 'Written before Privacy View was switched on' );
ZDZ_Privacy_View::$on = array( 21 );
check( 'changed' === $read( $was ) && array() === NT_Charts::$sent && 'none' === row_of( $was )['read_state'], '... nor one that was already waiting' );

finish();
