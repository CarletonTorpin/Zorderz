<?php
/**
 * Schedule: a person's appointments, copied into their own Google or Microsoft calendar.
 *
 * The appointments are made, moved, and cancelled through the app itself, on its own tables; the copies go to strict
 * stand-ins (own-calendar-providers.php), never over the network.
 *
 *   - nothing until an administrator allows it AND the person picks a calendar whose account may be written to;
 *   - who gets a copy, what it says at each of the three levels, never a guest, and nothing of an address left behind when
 *     somebody chooses to show less;
 *   - never twice: after a lost answer, an answer lost for good, two at once, a second calendar, a shared calendar, the
 *     company's own connection;
 *   - moved, cancelled, taken off, a series and its days;
 *   - deleted by hand stays deleted; what is ours comes out before a calendar is forgotten;
 *   - a copy is not read back as busy time, and the other business's is;
 *   - only the person's own calendars can be picked or emptied; nobody is asked for more than they want, and a renewed
 *     sign-in is asked for no less than they gave.
 *
 * Run: php zorderz-apps/apps/scheduler/tests/test-own-calendar.php
 *
 * @package Zorderz\Scheduler
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;   // a test, not a page
}
define( 'DB_NAME', 'test' );
require dirname( __DIR__, 2 ) . '/jobs/tests/projects-kit.php';
require __DIR__ . '/own-calendar-providers.php';
function update_user_meta( $id, $k, $v ) { $GLOBALS['meta'][ (int) $id ][ $k ] = $v; return true; }
function get_user_by( $field, $value ) { return false; } // no account has another one's address here
function get_bloginfo( $k = '' ) { return 'Example Co'; }
function rest_url( $p = '' ) { return 'https://app.example.com/wp-json/' . $p; }
function rest_sanitize_boolean( $v ) { return is_string( $v ) ? ! in_array( strtolower( $v ), array( 'false', '0', '' ), true ) : (bool) $v; }
class WP_REST_Request {
	private $p;
	public function __construct( array $p = array() ) { $this->p = $p; }
	public function get_param( $k ) { return $this->p[ $k ] ?? null; }
}
class ZDZ_Share_Link {
	public static function sign( $ns, $id ) { return md5( $ns . $id ); }
	public static function verify_signed( $ns, $id, $sig ) { return hash_equals( self::sign( $ns, $id ), $sig ); }
}
class ZSCH_Widget { public static function should_render() { return true; } }
foreach ( array( 'vault', 'connections', 'google', 'graph-delegated', 'oauth', 'rest', 'mailboxes' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/class-zsch-' . $f . '.php';
}

/* ── the stage ── */
$google = ' https://www.googleapis.com/auth/calendar.events';
$GLOBALS['options'] += array(
	'zsch_connected_cals'  => 'yes',
	'zsch_conncal_config'  => array( 'google_client_id' => 'g', 'ms_client_id' => 'm' ),
	'zsch_google_secret'   => 'gs',
	'zsch_ms_delegated_secret' => 'ms',
	'zsch_pv_test_col'     => 1,
);
ZSCH_Writeback::register();

/** Somebody connects an account: its calendars, the first one ticked as busy time. Gives the feed's id. */
$connect = static function ( int $uid, string $provider, bool $write, string $token, array $calendars, string $email = '' ): int {
	Fake_Calendars::$boxes[ $token ] = array( 'write' => $write, 'calendars' => array_map( static function ( $n ) { return array( 'name' => $n, 'events' => array() ); }, $calendars ) );
	$scopes = array( 'google' => array( 'openid https://www.googleapis.com/auth/calendar.events.readonly', 'openid https://www.googleapis.com/auth/calendar.events' ), 'microsoft' => array( 'openid User.Read Calendars.Read', 'openid User.Read Calendars.ReadWrite' ) );
	$acc    = ZSCH_Connections::upsert_account( $uid, $provider, 'id-' . $token, '' !== $email ? $email : $token . '@example.com', $scopes[ $provider ][ $write ? 1 : 0 ], array( 'access_token' => $token, 'refresh_token' => 'r-' . $token, 'expires_in' => 3600 ) );
	return (int) ZSCH_Connections::enable_feed( $uid, $acc, (string) array_key_first( $calendars ), reset( $calendars ), '' );
};
/** A new request: what the last one kept is gone. */
$request = static function (): void {
	ZSCH_Writeback::flush();
	flush_all();
	unset( $GLOBALS['temp']['zsch_writeback_running'] );
};
/** The end of a request, and then ticks until nothing is left to do. */
$reply = static function () use ( $request ): void {
	ZSCH_Writeback::after_reply();
	$request();
};
$ticks = static function ( int $n = 1 ) use ( $request ): void {
	for ( $i = 0; $i < $n; $i++ ) {
		ZSCH_Writeback::cron_drain();
		$request();
	}
};
/** Time goes by: every wait written down is this much shorter. */
$later = static function ( int $seconds ) use ( $wpdb ): void {
	foreach ( $wpdb->get_results( 'SELECT id, sent_at, next_attempt_at FROM wp_zsch_writeback_map' ) as $r ) {
		$at = static function ( $t ) use ( $seconds ) { return null === $t ? null : gmdate( 'Y-m-d H:i:s', strtotime( $t . ' UTC' ) - $seconds ); };
		$wpdb->update( 'wp_zsch_writeback_map', array( 'sent_at' => $at( $r->sent_at ), 'next_attempt_at' => $at( $r->next_attempt_at ) ), array( 'id' => $r->id ) );
	}
};
$tz  = 'America/New_York';
$day = static function ( int $n ) use ( $tz ): string { return ( new DateTimeImmutable( 'today', new DateTimeZone( $tz ) ) )->modify( sprintf( '%+d days', $n ) )->format( 'Y-m-d' ); };
$make = static function ( int $by, string $title, string $at, string $end, array $more = array(), array $server = array() ) use ( $tz ): int {
	$r = ZSCH_Appointments::create( $by, $more + array( 'title' => $title, 'start_local' => $at, 'end_local' => $end, 'time_zone' => $tz, 'location' => '12 Sample Street', 'body' => 'The gate is on the left' ), array(), $server );
	return (int) ( $r['id'] ?? 0 );
};
$clear = static function () use ( $wpdb, $request ): void {
	foreach ( array( 'appointments', 'participants', 'writeback_map', 'calendar_accounts', 'calendar_feeds', 'external_events', 'graph_map', 'change_log' ) as $t ) {
		$wpdb->query( 'DELETE FROM wp_zsch_' . $t );
	}
	Fake_Calendars::$boxes = Fake_Calendars::$trouble = Fake_Calendars::$asked = Fake_Calendars::$bodies = array();
	$GLOBALS['meta'] = array();
	$GLOBALS['temp'] = array();
	$GLOBALS['options']['zsch_writeback_enabled'] = 'yes';
	$request();
};
$rows = static function ( string $where = '1=1' ) use ( $wpdb ): int { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zsch_writeback_map WHERE ' . $where ); };
$see  = static function ( string $token, string $cal = 'main' ): array { return Fake_Calendars::see( $token, $cal ); };

section( 'Off until both say yes' );
$clear();
unset( $GLOBALS['options']['zsch_writeback_enabled'] );
$feed = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
ok( ! ZSCH_Writeback::is_enabled(), 'a site that chose nothing copies nothing' );
$id = $make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
$reply(); $ticks();
same( array(), Fake_Calendars::$asked, 'nobody is asked anything' );
same( 0, $rows(), 'and nothing is kept' );
$said = ZSCH_Writeback::choose( SAM, $feed, true );
ok( ! $said['ok'], 'and a person cannot switch it on by themselves', $said );
$GLOBALS['options']['zsch_writeback_enabled'] = 'yes';
$id = $make( SAM, 'Measure again', $day( 3 ) . ' 09:00:00', $day( 3 ) . ' 10:00:00' );
$reply(); $ticks();
same( array(), $see( 'sam' ), 'allowed, and still nothing until the person picks a calendar' );

section( 'A calendar that may be read and not written to' );
$read = $connect( RILEY, 'google', false, 'riley', array( 'main' => 'Riley' ) );
$said   = ZSCH_Writeback::choose( RILEY, $read, true );
ok( ! $said['ok'] && ! empty( $said['reconnect'] ), 'connected for reading only: refused, and what to do is said', $said );
ok( ! ZSCH_Connections::scopes_grant_write( 'openid https://www.googleapis.com/auth/calendar.events.readonly', 'google' ), 'the reading scope has the writing one in its name' );
ok( ZSCH_Connections::scopes_grant_write( 'profile calendars.readwrite User.Read', 'microsoft' ), 'however Microsoft writes it' );
$seen = $connect( ROBIN, 'microsoft', true, 'robin', array( 'main' => 'Shared with me' ) );
Fake_Calendars::$boxes['robin']['calendars']['main']['writable'] = false;
$said = ZSCH_Writeback::choose( ROBIN, $seen, true );
ok( ! $said['ok'] && empty( $said['reconnect'] ), 'a calendar somebody only shares with them: pick another', $said );
same( 0, $rows(), 'and nothing was begun' );

foreach ( array( 'google', 'microsoft' ) as $who ) {
	section( 'Into the calendar, changed there, and out again: ' . $who );
	$clear();
	$id   = $make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00', array( 'attendees' => array( 'casey@example.com' ), 'calendar_scope' => 'shared' ) );
	$old  = $make( SAM, 'Long ago', $day( -40 ) . ' 09:00:00', $day( -40 ) . ' 10:00:00' );
	$feed = $connect( SAM, $who, true, 'sam', array( 'main' => 'Sam' ) );
	$request();
	$yes = ZSCH_Writeback::choose( SAM, $feed, true );
	same( array( true, 1 ), array( $yes['ok'], $yes['queued'] ), 'picked: what is to come is asked for, not what has been' );
	same( array(), $see( 'sam' ), 'nobody waits for it' );
	$reply();
	same( array( $day( 2 ) . ' 09:00-10:00 Measure' ), $see( 'sam' ), 'and there it is: the title and the time, no address, no notes' );
	$entry = json_encode( Fake_Calendars::$boxes['sam']['calendars']['main']['events'] );
	ok( false === strpos( $entry, 'gate' ) && false === strpos( $entry, 'Sample Street' ) && false === strpos( $entry, 'casey@' ), 'nothing of the notes, the place, or who was invited is in it', $entry );
	ok( false !== strpos( $entry, 'Added by Example Co' ), 'it says where it is from' );
	same( 'synced', ZSCH_Writeback::states_map( array( $id ) )[ $id ][ SAM ], 'done' );

	$n = count( Fake_Calendars::$asked );
	ZSCH_Writeback::on_updated( $id );
	$reply(); $ticks();
	same( $n, count( Fake_Calendars::$asked ), 'told of it again with nothing changed: nobody is asked' );
	ZSCH_Appointments::update( SAM, $id, array( 'start_local' => $day( 3 ) . ' 13:00:00', 'end_local' => $day( 3 ) . ' 14:30:00', 'time_zone' => $tz ) );
	$reply();
	same( array( $day( 3 ) . ' 13:00-14:30 Measure' ), $see( 'sam' ), 'moved here, moved there' );

	ok( ZSCH_Writeback::set_detail( SAM, $feed, 'full' ), 'the person shows more' );
	$reply();
	same( array( $day( 3 ) . ' 13:00-14:30 Measure @ 12 Sample Street' ), $see( 'sam' ), 'what is there already says more at once' );
	ZSCH_Writeback::set_detail( SAM, $feed, 'busy_only' );
	$reply();
	same( array( $day( 3 ) . ' 13:00-14:30 Work' ), $see( 'sam' ), 'and less: the address goes' );
	ok( false === strpos( json_encode( Fake_Calendars::$boxes['sam']['calendars']['main']['events'] ), 'gate' ), 'and the notes' );
	ZSCH_Writeback::set_detail( SAM, $feed, 'everything!' );
	same( 'title_time', ZSCH_Connections::feed( $feed )->writeback_detail, 'a word that is none of the three is the careful one' );
	$reply();

	ZSCH_Appointments::update( SAM, $id, array( 'is_all_day' => 1, 'start_local' => $day( 4 ), 'end_local' => $day( 5 ), 'time_zone' => $tz ) );
	$reply();
	same( array( $day( 4 ) . ' to ' . $day( 6 ) . ' Measure' ), $see( 'sam' ), 'two whole days, as that calendar counts them' );
	ZSCH_Appointments::update( SAM, $id, array( 'is_all_day' => 0, 'start_local' => $day( 4 ) . ' 08:00:00', 'end_local' => $day( 4 ) . ' 09:00:00', 'time_zone' => $tz ) );
	$reply();
	same( array( $day( 4 ) . ' 08:00-09:00 Measure' ), $see( 'sam' ), 'and an hour again' );

	ZSCH_Appointments::delete( SAM, $id );
	$reply();
	same( array( array(), 0 ), array( $see( 'sam' ), $rows( 'appointment_id = ' . $id ) ), 'cancelled here, gone there, and off the list' );

	section( 'An answer that got lost: ' . $who );
	foreach ( array( 'the entry was made' => array( 'match' => 'POST', 'net' => true, 'after' => true ), 'it was not' => array( 'match' => 'POST', 'net' => true ), 'a server error after the work' => array( 'match' => 'POST', 'code' => 502, 'after' => true ) ) as $how => $t ) {
		Fake_Calendars::$asked   = array();
		Fake_Calendars::$trouble = array( $t );
		$id = $make( SAM, 'Survey', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
		$reply(); $ticks( 2 );
		same( 1, $rows( "state = 'pending'" ), $how . ': it waits, and is not sent again at once' );
		same( 1, count( array_filter( Fake_Calendars::$asked, static function ( $l ) { return 0 === strpos( $l, 'POST' ); } ) ), 'one request only' );
		$later( 200 );
		$ticks();
		same( array( $day( 2 ) . ' 09:00-10:00 Survey' ), $see( 'sam' ), 'later: there, and once' );
		same( 1, $rows( "state = 'synced' AND sent_at IS NULL" ), 'settled' );
		// The same, and it is cancelled before anybody knows whether it was made.
		ZSCH_Appointments::delete( SAM, $id );
		$reply();
		Fake_Calendars::$trouble = array( $t );
		$id = $make( SAM, 'Survey', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
		$reply();
		ZSCH_Appointments::delete( SAM, $id );
		$reply();
		same( 1, $rows( "state = 'cancelling'" ), 'cancelled meanwhile: it is remembered that something may be there' );
		$later( 200 );
		$ticks();
		same( array( array(), 0 ), array( $see( 'sam' ), $rows( 'appointment_id = ' . $id ) ), 'and it is taken out' );
	}

	section( 'Deleted by hand: ' . $who );
	$id = $make( SAM, 'Lunch', $day( 2 ) . ' 12:00:00', $day( 2 ) . ' 13:00:00' );
	$reply();
	$ev  = &Fake_Calendars::$boxes['sam']['calendars']['main']['events'];
	$key = array_keys( $ev )[ count( $ev ) - 1 ];
	if ( 'google' === $who ) {
		$ev[ $key ]['status'] = 'cancelled';
	} else {
		unset( $ev[ $key ] );
	}
	unset( $ev );
	ZSCH_Appointments::update( SAM, $id, array( 'title' => 'Late lunch' ) );
	$reply(); $ticks( 2 );
	same( array(), $see( 'sam' ), 'it stays deleted' );
	same( 'orphan', ZSCH_Writeback::states_map( array( $id ) )[ $id ][ SAM ], 'and that is written down' );
	ZSCH_Appointments::update( SAM, $id, array( 'title' => 'Lunch, really' ) );
	unset( $GLOBALS['temp']['zsch_writeback_filled'] );
	$reply(); $ticks( 2 );
	same( array(), $see( 'sam' ), 'also after the next change, and the next look at what is missing' );
	ZSCH_Writeback::choose( SAM, $feed, false );
	$reply();
	ZSCH_Writeback::choose( SAM, $feed, true );
	$reply();
	same( array( $day( 2 ) . ' 12:00-13:00 Lunch, really' ), $see( 'sam' ), 'picking the calendar anew begins anew' );

	section( 'It says no: ' . $who );
	Fake_Calendars::$trouble = array( array( 'match' => 'PATCH', 'code' => 500, 'times' => 99 ) );
	ZSCH_Appointments::update( SAM, $id, array( 'title' => 'Lunch at one' ) );
	$reply();
	for ( $i = 0; $i < 8; $i++ ) { $later( 4000 ); $GLOBALS['temp']['zsch_writeback_filled'] = 1; $ticks(); }
	same( 'error', ZSCH_Writeback::states_map( array( $id ) )[ $id ][ SAM ], 'six tries, and it is given up and shown' );
	Fake_Calendars::$trouble = array();
	unset( $GLOBALS['temp']['zsch_writeback_filled'] );
	$ticks();
	same( array( $day( 2 ) . ' 12:00-13:00 Lunch at one' ), $see( 'sam' ), 'half a day later it is tried once more' );
	Fake_Calendars::$trouble = array( array( 'match' => 'DELETE', 'code' => 500, 'times' => 20 ) );
	ZSCH_Appointments::delete( SAM, $id );
	$reply();
	for ( $i = 0; $i < 25; $i++ ) { $later( 90000 ); $ticks(); }
	same( array( array(), 0 ), array( $see( 'sam' ), $rows( 'appointment_id = ' . $id ) ), 'taking one out is never given up' );
	Fake_Calendars::$trouble = array( array( 'match' => 'POST', 'code' => 429, 'retry' => 700 ) );
	$id = $make( SAM, 'Slow', $day( 2 ) . ' 15:00:00', $day( 2 ) . ' 16:00:00' );
	$reply(); $later( 600 ); $ticks();
	same( array(), $see( 'sam' ), 'asked to wait 700 seconds, it waits them' );
	$later( 200 ); $ticks();
	same( 1, count( $see( 'sam' ) ), 'and then goes on' );

	section( 'The account has to be connected again: ' . $who );
	$acc = (int) ZSCH_Connections::feed( $feed )->account_id;
	ZSCH_Vault::mark_reauth( $acc, 'test' );
	ZSCH_Appointments::update( SAM, $id, array( 'title' => 'Slower' ) );
	$gone = $make( SAM, 'Meanwhile', $day( 3 ) . ' 15:00:00', $day( 3 ) . ' 16:00:00' );
	Fake_Calendars::$asked = array();
	$reply(); $ticks( 3 );
	same( array(), Fake_Calendars::$asked, 'nobody is asked while it waits' );
	same( array( 'pending', 'pending' ), array( ZSCH_Writeback::states_map( array( $id ) )[ $id ][ SAM ], ZSCH_Writeback::states_map( array( $gone ) )[ $gone ][ SAM ] ), 'and nothing is given up or taken for unwanted' );
	ok( ZSCH_Writeback::status_for_user( SAM )['waiting'], 'the card says so' );
	ZSCH_Connections::upsert_account( SAM, $who, 'id-sam', 'sam@example.com', 'google' === $who ? 'openid https://www.googleapis.com/auth/calendar.events' : 'openid User.Read Calendars.Read', array( 'access_token' => 'sam', 'refresh_token' => 'r', 'expires_in' => 3600 ) );
	ok( ZSCH_Connections::feed( $feed )->ready, 'signed in again, it may do what it could before' );
	$wpdb->query( "UPDATE wp_zsch_calendar_accounts SET token_expires_at = '2099-01-01 00:00:00'" ); // the new token, fetched
	ZSCH_Writeback::wake( $acc );
	$ticks();
	same( array( $day( 2 ) . ' 15:00-16:00 Slower', $day( 3 ) . ' 15:00-16:00 Meanwhile' ), $see( 'sam' ), 'what waited goes on' );

	section( 'Forgetting a calendar: ' . $who );
	ok( ZSCH_Connections::disable_feed( SAM, $feed ), 'unticked' );
	same( array( array(), 0, 0 ), array( $see( 'sam' ), $rows(), ZSCH_Writeback::left_behind() ), 'the copies came out first' );
	$feed = (int) ZSCH_Connections::enable_feed( SAM, $acc, 'main', 'Sam', '' );
	ZSCH_Writeback::choose( SAM, $feed, true );
	$reply(); $ticks();
	same( 2, count( $see( 'sam' ) ), 'ticked and picked once more' );
	Fake_Calendars::$trouble = array( array( 'match' => 'DELETE', 'code' => 500, 'times' => 1 ) );
	$request();
	ok( ZSCH_OAuth::disconnect( SAM, $acc ), 'disconnected' );
	same( array( 1, 1 ), array( count( $see( 'sam' ) ), ZSCH_Writeback::left_behind() ), 'one that could not be taken out is counted, the other is out' );
	$was  = Fake_Calendars::$boxes['sam'];
	$feed = $connect( SAM, $who, true, 'sam', array( 'main' => 'Sam' ) );
	Fake_Calendars::$boxes['sam'] = $was;
	$request();
	ZSCH_Writeback::choose( SAM, $feed, true );
	$reply(); $ticks();
	same( array( $day( 2 ) . ' 15:00-16:00 Slower', $day( 3 ) . ' 15:00-16:00 Meanwhile' ), $see( 'sam' ), 'connected again, that one is taken up, not made twice' );
}

section( 'Who has one' );
$clear();
$sam = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam', 'second' => 'Other' ) );
$bl  = $connect( BLAKE, 'microsoft', true, 'blake', array( 'main' => 'Blake' ) );
ZSCH_Writeback::choose( SAM, $sam, true );
ZSCH_Writeback::choose( BLAKE, $bl, true );
$id = $make( MORGAN, 'Install', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 12:00:00', array( 'calendar_scope' => 'shared' ), array( 'participant_user_ids' => array( SAM, BLAKE, ROBIN ) ) );
$reply(); $ticks();
same( array( 1, 1, 2 ), array( count( $see( 'sam' ) ), count( $see( 'blake' ) ), $rows() ), 'whoever is on it and picked a calendar; nobody else' );
same( array( SAM => 'synced', ROBIN => 'off', BLAKE => 'synced' ), array_column( ZSCH_Participants::list_for( $id ), 'writeback', 'user_id' ), 'and the appointment can say whose copy stands how' );
ZSCH_Participants::remove( MORGAN, $id, BLAKE );
$reply();
same( array( 1, 0 ), array( count( $see( 'sam' ) ), count( $see( 'blake' ) ) ), 'taken off it, theirs goes and the others\' stays' );
ZSCH_Participants::add( MORGAN, $id, array( BLAKE ) );
$reply();
same( 1, count( $see( 'blake' ) ), 'put on again, it is back' );
$own = $make( SAM, 'Dentist', $day( 5 ) . ' 09:00:00', $day( 5 ) . ' 10:00:00' );
$reply();
same( 2, count( $see( 'sam' ) ), 'and the appointments they own' );
$r = ZSCH_Writeback::set_own( SAM, false );
$reply();
same( array( 1, array( $day( 2 ) . ' 09:00-12:00 Install' ) ), array( $r['cancelling'], $see( 'sam' ) ), 'unless they say not those: the ones that are there come out' );
$make( SAM, 'Haircut', $day( 6 ) . ' 09:00:00', $day( 6 ) . ' 10:00:00' );
$reply();
same( 1, count( $see( 'sam' ) ), 'and new ones stay away' );
$r = ZSCH_Writeback::set_own( SAM, true );
$reply(); $ticks();
same( array( 2, 3 ), array( $r['queued'], count( $see( 'sam' ) ) ), 'and back' );
$other = (int) ZSCH_Connections::enable_feed( SAM, (int) ZSCH_Connections::feed( $sam )->account_id, 'second', 'Other', '' );
ZSCH_Writeback::choose( SAM, $other, true );
$ticks( 2 );
same( array( 0, 3 ), array( count( $see( 'sam' ) ), count( $see( 'sam', 'second' ) ) ), 'another calendar: out of the old one, into the new one' );
same( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_zsch_calendar_feeds f JOIN wp_zsch_calendar_accounts a ON a.id = f.account_id WHERE f.mode = 'two_way' AND a.owner_user_id = " . SAM ), 'one calendar a person' );

section( 'Somebody else\'s calendar' );
foreach ( array( 'emptied' => static function () use ( $bl ) { return ZSCH_Writeback::choose( SAM, $bl, false )['ok']; }, 'picked' => static function () use ( $bl ) { return ZSCH_Writeback::choose( SAM, $bl, true )['ok']; }, 'told what to show' => static function () use ( $bl ) { return ZSCH_Writeback::set_detail( SAM, $bl, 'full' ); } ) as $what => $try ) {
	same( false, $try(), 'cannot be ' . $what );
}
$reply(); $ticks();
same( array( 1, 'title_time' ), array( count( $see( 'blake' ) ), ZSCH_Connections::feed( $bl )->writeback_detail ), 'and nothing in it was touched' );

section( 'Two people, one calendar' );
$clear();
Fake_Calendars::$boxes = array();
$a = $connect( SAM, 'google', true, 'crew', array( 'main' => 'Crew' ) );
$b = $connect( BLAKE, 'google', true, 'crew', array( 'main' => 'Crew' ) );
ZSCH_Writeback::choose( SAM, $a, true );
ZSCH_Writeback::choose( BLAKE, $b, true );
$id = $make( SAM, 'Install', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 12:00:00', array( 'calendar_scope' => 'shared' ), array( 'participant_user_ids' => array( BLAKE ) ) );
$reply(); $ticks();
same( array( 1, 2 ), array( count( $see( 'crew' ) ), $rows() ), 'one entry for both' );
ZSCH_Participants::remove( MORGAN, $id, BLAKE );
$reply();
same( 1, count( $see( 'crew' ) ), 'which stays while one of them has it' );
ZSCH_Appointments::delete( MORGAN, $id );
$reply();
same( 0, count( $see( 'crew' ) ), 'and goes with the last' );

section( 'Two at once' );
$clear();
$sam = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
ZSCH_Writeback::choose( SAM, $sam, true );
$id  = $make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
$row = $wpdb->get_row( 'SELECT * FROM wp_zsch_writeback_map' );
$one = new ReflectionMethod( 'ZSCH_Writeback', 'one' );
$one->setAccessible( true );
$one->invoke( null, (int) $row->id, 10 );
$one->invoke( null, (int) $row->id, 10 );
same( 1, count( $see( 'sam' ) ), 'the second one reads the row anew and finds it done' );
// Changed while the provider was being asked: the answer of the first must not settle the second.
Fake_Calendars::$trouble = array();
ZSCH_Appointments::update( SAM, $id, array( 'title' => 'First' ) );
$row = $wpdb->get_row( 'SELECT * FROM wp_zsch_writeback_map' );
ZSCH_Writeback::on_updated( $id );   // asked for once more after the row was read
foreach ( array( 'settle' ) as $m ) {
	$x = new ReflectionMethod( 'ZSCH_Writeback', $m );
	$x->setAccessible( true );
	$x->invoke( null, $row );
}
same( 'pending', $wpdb->get_var( 'SELECT state FROM wp_zsch_writeback_map' ), 'a late answer does not settle what was asked for since' );
$x = new ReflectionMethod( 'ZSCH_Writeback', 'forget' );
$x->setAccessible( true );
$x->invoke( null, $row );
same( array( 1, 1 ), array( $rows(), $rows( "external_event_id = ''" ) ), 'taken out while it was asked for again: it begins anew' );
$reply();
same( array( $day( 2 ) . ' 09:00-10:00 First' ), $see( 'sam' ), 'once' );

section( 'A series' );
$clear();
$sam = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
ZSCH_Writeback::choose( SAM, $sam, true );
$on     = static function ( array $what ) use ( $see ): array { return array_map( static function ( $l ) { return substr( $l, 0, 10 ); }, $what ); };
$weekly = $make( SAM, 'Talk', $day( 1 ) . ' 07:00:00', $day( 1 ) . ' 07:30:00', array( 'rrule' => 'FREQ=WEEKLY' ) );
$ticks();
$all = $see( 'sam' );
same( 9, count( $all ), 'every week of the sixty days ahead' );
same( array( $day( 1 ) . ' 07:00-07:30 Talk', $day( 8 ) . ' 07:00-07:30 Talk' ), array_slice( $all, 0, 2 ), 'at its hour' );
$rid = $day( 8 ) . ' 07:00:00';
ZSCH_Series_Write::move_instance( SAM, $weekly, $rid, array( 'start_local' => $day( 9 ) . ' 10:00:00', 'end_local' => $day( 9 ) . ' 11:00:00' ) );
do_action( 'zsch_series_changed', $weekly );
$reply(); $ticks();
same( array( $day( 1 ) . ' 07:00-07:30 Talk', $day( 9 ) . ' 10:00-11:00 Talk', $day( 15 ) . ' 07:00-07:30 Talk' ), array_slice( $see( 'sam' ), 0, 3 ), 'one day moved: that one, and no other' );
ZSCH_Series_Write::cancel_instance( SAM, $weekly, $rid );
ZSCH_Series_Write::cancel_instance( SAM, $weekly, $day( 15 ) . ' 07:00:00' );
do_action( 'zsch_series_changed', $weekly );
$reply(); $ticks();
same( array( $day( 1 ), $day( 22 ) ), array_slice( $on( $see( 'sam' ) ), 0, 2 ), 'two days cancelled, the moved one among them' );
ZSCH_Appointments::update( SAM, $weekly, array( 'start_local' => $day( 1 ) . ' 08:00:00', 'end_local' => $day( 1 ) . ' 08:30:00', 'time_zone' => $tz ) );
$reply(); $ticks( 2 );
same( array( $day( 1 ) . ' 08:00-08:30 Talk', $day( 22 ) . ' 08:00-08:30 Talk' ), array_slice( $see( 'sam' ), 0, 2 ), 'every one at a new hour, none left at the old one' );
same( 7, count( $see( 'sam' ) ), 'and none twice' );
ZSCH_Series_Write::truncate_following( SAM, $weekly, $day( 29 ) . ' 08:00:00' );
do_action( 'zsch_series_changed', $weekly );
$reply(); $ticks();
same( array( $day( 1 ), $day( 22 ) ), $on( $see( 'sam' ) ), 'this and all following: gone from there on' );
$wpdb->query( "UPDATE wp_zsch_writeback_map SET occurrence = '" . $day( -7 ) . " 08:00:00' WHERE occurrence = '" . $day( 1 ) . " 08:00:00'" );
ZSCH_Writeback::on_updated( $weekly );
same( 'synced', $wpdb->get_var( "SELECT state FROM wp_zsch_writeback_map WHERE occurrence < '" . $day( 0 ) . "'" ), 'a day that has been stays in the calendar' );
$reply(); $ticks();
ZSCH_Appointments::delete( SAM, $weekly );
$reply(); $ticks();
same( array( array(), 0 ), array( $see( 'sam' ), $rows() ), 'the series cancelled: everything out' );
$far = $make( SAM, 'Yearly check', $day( 1 ) . ' 07:00:00', $day( 1 ) . ' 07:30:00', array( 'rrule' => 'FREQ=DAILY;COUNT=70' ) );
$ticks( 3 );
$n = count( $see( 'sam' ) );
$wpdb->query( "DELETE FROM wp_zsch_writeback_map WHERE occurrence > '" . $day( 50 ) . "'" );
Fake_Calendars::$boxes['sam']['calendars']['main']['events'] = array_filter( Fake_Calendars::$boxes['sam']['calendars']['main']['events'], static function ( $e ) use ( $day ) { return ! isset( $e['start']['dateTime'] ) || substr( $e['start']['dateTime'], 0, 19 ) <= $day( 50 ) . 'T23'; } );
ok( count( $see( 'sam' ) ) < $n, 'as it was ten days ago' );
$ticks();
$GLOBALS['temp'] = array();
$ticks( 2 );
same( $n, count( $see( 'sam' ) ), 'the days that come into reach are added by themselves' );

section( 'The company\'s own connection to the same mailbox' );
$clear();
$GLOBALS['options']['zsch_graph_config'] = array( 'tenant_id' => 't', 'client_id' => 'c', 'sync_enabled' => true, 'default_tz' => $tz );
$GLOBALS['options']['zsch_graph_secret'] = 's';
ok( ZSCH_Graph::is_available(), 'the company keeps the mailboxes that were confirmed' );
update_user_meta( SAM, 'zsch_mailbox_ok', 'person' . SAM . '@example.com' );
update_user_meta( BLAKE, 'zsch_mailbox_ok', 'person' . BLAKE . '@example.com' );
$sam = $connect( SAM, 'microsoft', true, 'sam', array( 'main' => 'Sam' ), 'Person' . SAM . '@Example.com' );
$bl  = $connect( BLAKE, 'microsoft', true, 'blake', array( 'main' => 'Blake' ), 'blake.at.home@example.com' );
$GLOBALS['token_answer'] = new WP_Error( 'off', 'off' );
ZSCH_Writeback::choose( SAM, $sam, true );
ZSCH_Writeback::choose( BLAKE, $bl, true );
$id = $make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00', array( 'calendar_scope' => 'shared' ), array( 'participant_user_ids' => array( BLAKE ) ) );
$to = $make( BLAKE, 'Install', $day( 3 ) . ' 09:00:00', $day( 3 ) . ' 10:00:00', array( 'calendar_scope' => 'shared' ), array( 'participant_user_ids' => array( SAM ) ) );
$reply(); $ticks();
same( array( $day( 3 ) . ' 09:00-10:00 Install' ), $see( 'sam' ), 'the owner has their own there already; the one they were put on is copied' );
same( 2, count( $see( 'blake' ) ), 'another mailbox is another matter' );
ok( ZSCH_Writeback::status_for_user( SAM )['company'], 'and the card says why' );
$GLOBALS['options']['zsch_graph_config']['sync_enabled'] = false;
$pulled = (int) $wpdb->insert( 'wp_zsch_appointments', array( 'owner_user_id' => SAM, 'title' => 'From the mailbox', 'created_by' => 0, 'time_zone' => 'UTC', 'uid' => 'x@example.com', 'start_utc' => $day( 4 ) . ' 15:00:00', 'end_utc' => $day( 4 ) . ' 16:00:00' ) );
$wpdb->insert( 'wp_zsch_graph_map', array( 'appointment_id' => $wpdb->get_var( "SELECT id FROM wp_zsch_appointments WHERE uid = 'x@example.com'" ), 'graph_user' => 'person' . SAM . '@example.com', 'graph_event_id' => 'e' ) );
$GLOBALS['temp'] = array();
$ticks();
ok( ! array_filter( $see( 'sam' ), static function ( $l ) { return false !== strpos( $l, 'From the mailbox' ); } ), 'what was read out of a mailbox is not written back into it', $see( 'sam' ) );

section( 'A copy is not busy time' );
$clear();
$GLOBALS['options']['zsch_graph_config'] = array( 'default_tz' => $tz );
$sam = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
$bl  = $connect( BLAKE, 'microsoft', true, 'blake', array( 'main' => 'Blake' ) );
ZSCH_Writeback::choose( SAM, $sam, true );
ZSCH_Writeback::choose( BLAKE, $bl, true );
$id = $make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00', array( 'calendar_scope' => 'shared' ), array( 'participant_user_ids' => array( BLAKE ) ) );
$reply(); $ticks();
$private = static function ( string $mark, string $h ) use ( $day ): array { return array( 'id' => 'theirs' . $h, 'status' => 'confirmed', 'summary' => 'Their own', 'start' => array( 'dateTime' => $day( 2 ) . "T{$h}:00:00Z" ), 'end' => array( 'dateTime' => $day( 2 ) . "T{$h}:30:00Z" ) ) + ( '' === $mark ? array() : array( 'extendedProperties' => array( 'private' => array( 'zdz_appt_id' => $mark ) ) ) ); };
Fake_Calendars::$boxes['sam']['calendars']['main']['events'] += array( 'a' => $private( '', '11' ), 'b' => $private( 'f00@another-business.example.com', '12' ) );
$graph = static function ( string $h, array $cats ) use ( $day ): array { return array( 'id' => 'theirs' . $h, 'subject' => 'Their own', 'categories' => $cats, 'showAs' => 'busy', 'start' => array( 'dateTime' => $day( 2 ) . "T{$h}:00:00", 'timeZone' => 'UTC' ), 'end' => array( 'dateTime' => $day( 2 ) . "T{$h}:30:00", 'timeZone' => 'UTC' ) ); };
Fake_Calendars::$boxes['blake']['calendars']['main']['events'] += array( 'a' => $graph( '11', array( 'Example Co' ) ) );
$blocks = static function ( int $uid ) use ( $wpdb ): array { return $wpdb->get_col( 'SELECT e.external_event_id FROM wp_zsch_external_events e JOIN wp_zsch_calendar_feeds f ON f.id = e.feed_id JOIN wp_zsch_calendar_accounts a ON a.id = f.account_id WHERE a.owner_user_id = ' . $uid . ' ORDER BY 1' ); };
foreach ( array( 'by the ids we have', 'and by the mark alone' ) as $how ) {
	ZSCH_Sync::sync_user( SAM );
	ZSCH_Sync::sync_user( BLAKE );
	same( array( array( 'theirs11', 'theirs12' ), array( 'theirs11' ) ), array( $blocks( SAM ), $blocks( BLAKE ) ), $how . ': ours are left out; their own is busy time, another business\'s too, and a meeting they filed under their employer\'s name' );
	$wpdb->query( 'DELETE FROM wp_zsch_writeback_map' );
}

section( 'The shared device, and an account in Privacy View' );
$GLOBALS['me'] = DEVICE;
same( array(), ZSCH_Sync::read_busy( array( SAM ), $day( 0 ) . ' 00:00:00', $day( 9 ) . ' 00:00:00' ), 'people\'s own calendars are not for the device' );
$GLOBALS['me'] = MORGAN;
ok( array() !== ZSCH_Sync::read_busy( array( SAM ), $day( 0 ) . ' 00:00:00', $day( 9 ) . ' 00:00:00' ), 'and are read for a person' );
same( '', ZSCH_Sync::read_busy( array( SAM ), $day( 0 ) . ' 00:00:00', $day( 9 ) . ' 00:00:00' )[ SAM ][0]['title'], 'busy, and not with what' );
$GLOBALS['me'] = 0;

section( 'Switched off again' );
$clear();
$sam = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
ZSCH_Writeback::choose( SAM, $sam, true );
$one   = $make( SAM, 'One', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
$two   = $make( SAM, 'Two', $day( 3 ) . ' 09:00:00', $day( 3 ) . ' 10:00:00' );
$three = $make( SAM, 'Three', $day( 4 ) . ' 09:00:00', $day( 4 ) . ' 10:00:00' );
$reply(); $ticks();
$GLOBALS['options']['zsch_writeback_enabled'] = 'no';
ZSCH_Appointments::delete( SAM, $one );
ZSCH_Appointments::update( SAM, $two, array( 'title' => 'Two, later' ) );
$make( SAM, 'Four', $day( 5 ) . ' 09:00:00', $day( 5 ) . ' 10:00:00' );
$reply(); $ticks();
same( array( $day( 3 ) . ' 09:00-10:00 Two', $day( 4 ) . ' 09:00-10:00 Three' ), $see( 'sam' ), 'what is cancelled still comes out; nothing is added or changed' );
same( 2, ZSCH_Writeback::status_for_user( SAM )['there'], 'the person sees that some are still there' );
$GLOBALS['options']['zsch_writeback_enabled'] = 'yes';
ZSCH_Writeback::catch_up();
$ticks( 2 );
same( array( $day( 3 ) . ' 09:00-10:00 Two, later', $day( 4 ) . ' 09:00-10:00 Three', $day( 5 ) . ' 09:00-10:00 Four' ), $see( 'sam' ), 'on again: what changed meanwhile is put right' );
$GLOBALS['options']['zsch_writeback_enabled'] = 'no';
ok( ZSCH_Writeback::choose( SAM, $sam, false )['ok'], 'off, and the person may still have theirs taken out' );
$reply(); $ticks();
same( array( array(), 0 ), array( $see( 'sam' ), $rows() ), 'and they are' );

section( 'A test visit' );
$clear();
$GLOBALS['partner'] = MORGAN;
$mo = $connect( MORGAN, 'google', true, 'morgan', array( 'main' => 'Morgan' ) );
$al = $connect( ALEX, 'google', true, 'alex', array( 'main' => 'Alex' ) );
ZSCH_Writeback::choose( MORGAN, $mo, true );
ZSCH_Writeback::choose( ALEX, $al, true );
$id = $make( MORGAN, 'Test visit', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00', array( 'calendar_scope' => 'shared' ), array( 'participant_user_ids' => array( ALEX ) ) );
$wpdb->query( 'UPDATE wp_zsch_appointments SET pv_test = ' . VIEWER );
$reply(); $ticks();
same( array( 1, 0 ), array( count( $see( 'morgan' ) ), count( $see( 'alex' ) ) ), 'only into the calendars of the two it is for, asked again when it is written' );
$GLOBALS['partner'] = ALEX;
ZSCH_Writeback::on_updated( $id );
$reply();
same( 0, count( $see( 'morgan' ) ), 'and out when somebody else is the one' );

section( 'The person\'s card' );
$clear();
$ask = static function ( int $uid, array $p ) use ( $request ) {
	$request();
	$GLOBALS['me'] = $uid;
	$r             = ZSCH_REST::set_writeback( new WP_REST_Request( $p ) );
	$GLOBALS['me'] = 0;
	return $r;
};
$card = static function ( int $uid ) {
	$GLOBALS['me'] = $uid;
	$r             = ZSCH_REST::list_connections( new WP_REST_Request() );
	$GLOBALS['me'] = 0;
	return $r;
};
$sam = $connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
$bl  = $connect( BLAKE, 'google', true, 'blake', array( 'main' => 'Blake' ) );
$id  = $make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
$r   = $card( SAM );
ok( $r['writeback']['enabled'] && 0 === $r['writeback']['target'] && true === $r['accounts'][0]['can_write'], 'it says that copies are allowed, that none is picked, and which account may be written to', $r );
ok( false !== strpos( $r['writeback']['start']['google'], 'want=write' ), 'and has the way to allow more' );
ok( ! preg_match( '/refresh|token_enc|calendar\.events|"r-sam"/', (string) json_encode( $r ) ), 'no sign-in and no scope goes to the browser' );
$r = $ask( SAM, array( 'feed_id' => $sam, 'on' => 'true', 'detail' => 'full' ) );
$reply();
same( array( true, 1, 'full', 1 ), array( $r['success'], $r['queued'], $r['writeback']['detail'], count( $see( 'sam' ) ) ), 'picked, with how much a copy says' );
$r = $ask( SAM, array( 'feed_id' => $sam, 'on' => 'false' ) );
$reply();
same( array( true, 0, 0 ), array( $r['success'], $r['writeback']['target'], count( $see( 'sam' ) ) ), '"false" from a form is no' );
$r = $ask( SAM, array( 'own' => 'false' ) );
same( array( true, false ), array( $r['success'], $r['writeback']['own'] ), 'only what is sent is changed' );
foreach ( array( array( 'feed_id' => $bl, 'on' => true ), array( 'feed_id' => $bl, 'on' => false ), array( 'feed_id' => $bl, 'detail' => 'full' ), array( 'feed_id' => 999, 'on' => true ) ) as $p ) {
	ok( empty( $ask( SAM, $p )['success'] ), 'not theirs, or not there: refused', $p );
}
$GLOBALS['options']['zsch_writeback_enabled'] = 'no';
same( array( 'enabled' => false, 'there' => 0, 'words' => false ), array( 'enabled' => $card( SAM )['writeback']['enabled'], 'there' => $card( SAM )['writeback']['there'], 'words' => isset( $card( SAM )['writeback']['words'] ) ), 'switched off, with nothing left there: the card has nothing to say' );

section( 'Asking for no more, and no less' );
$GLOBALS['options']['zsch_writeback_enabled'] = 'yes';
$asks = static function ( string $url ): string { parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q ); return ' ' . $q['scope'] . ' '; };
ok( false !== strpos( $asks( ZSCH_Google::auth_url( 's' ) ), 'calendar.events.readonly ' ) && false === strpos( $asks( ZSCH_Google::auth_url( 's' ) ), 'calendar.events ' ), 'Google: reading, for whoever connects a calendar' );
ok( false !== strpos( $asks( ZSCH_Google::auth_url( 's', true ) ), 'calendar.events ' ), 'and writing for whoever wants copies' );
ok( false !== strpos( $asks( ZSCH_Graph_Delegated::auth_url( 's' ) ), ' Calendars.Read ' ), 'Microsoft: the same' );
ok( false !== strpos( $asks( ZSCH_Graph_Delegated::auth_url( 's', true ) ), ' Calendars.ReadWrite ' ), 'both ways' );
$GLOBALS['token_answer'] = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'access_token' => 'fresh', 'refresh_token' => 'r2', 'expires_in' => 3600 ) ), 'headers' => array() );
foreach ( array( RILEY => array( false, 'Calendars.Read' ), ROBIN => array( true, 'Calendars.ReadWrite' ) ) as $uid => $x ) {
	$f = $connect( $uid, 'microsoft', $x[0], 'ms' . $uid, array( 'main' => 'Main' ) );
	$wpdb->query( "UPDATE wp_zsch_calendar_accounts SET token_expires_at = '2000-01-01 00:00:00'" );
	ZSCH_Vault::get_access_token( (int) ZSCH_Connections::feed( $f )->account_id );
	ok( in_array( $x[1], explode( ' ', end( $GLOBALS['tokens_asked'] )['scope'] ), true ), 'a token is renewed for what the person allowed: ' . $x[1] );
}
$GLOBALS['temp'][ 'zsch_oauth_state_77' ] = array( 'user_id' => SAM, 'provider' => 'google', 'want' => 'write' );
$state = '77.' . ZDZ_Share_Link::sign( 'zsch-oauth', 77 );
ok( ! ZSCH_OAuth::consume_state( $state, BLAKE, 'google' ) && array() === ZSCH_OAuth::last_state(), 'somebody else\'s sign-in says nothing about writing' );
$GLOBALS['temp'][ 'zsch_oauth_state_77' ] = array( 'user_id' => SAM, 'provider' => 'google', 'want' => 'write' );
ok( ZSCH_OAuth::consume_state( $state, SAM, 'google' ) && 'write' === ZSCH_OAuth::last_state()['want'], 'what was asked for is kept with the sign-in, not in the address it comes back to' );
ok( ! ZSCH_OAuth::consume_state( $state, SAM, 'google' ) && array() === ZSCH_OAuth::last_state(), 'and counts once' );

section( 'Before the tables are up to date' );
$clear();
$wpdb->query( 'ALTER TABLE wp_zsch_writeback_map RENAME COLUMN occurrence TO something' );
$ready = new ReflectionProperty( 'ZSCH_Writeback', 'ready' );
$ready->setAccessible( true );
$ready->setValue( null, false );
$make( SAM, 'Measure', $day( 2 ) . ' 09:00:00', $day( 2 ) . ' 10:00:00' );
$reply(); $ticks();
ok( ! ZSCH_Writeback::choose( SAM, 1, true )['ok'], 'nothing is done, and nothing breaks' );
$connect( SAM, 'google', true, 'sam', array( 'main' => 'Sam' ) );
$wpdb->query( 'ALTER TABLE wp_zsch_calendar_feeds DROP COLUMN writeback_detail' );
same( array( 'Sam', 'title_time' ), array_values( array_intersect_key( ZSCH_Connections::list_for_user( SAM )[0]['feeds'][0], array( 'name' => 1, 'writeback_detail' => 1 ) ) ), 'and the calendars somebody ticked are shown as ever' );

finish();
