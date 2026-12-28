<?php
/**
 * A note on a photo reaches its person, end to end: each save and each change of who sees a drawing runs through the
 * theme's own save_layer() / share_layer(), between WordPress's two REST filters, as a real request does.
 *
 *   - nobody for a drawing only its maker sees; the photo's owner when it is shown; the note is the message in the app and
 *     never on the lock screen; never the same note twice; a drawing alone is quiet; a corrected typo is quiet
 *   - a teammate a note names first; two of that name: nobody; only people who can see the photo and the drawing
 *   - never the shared device, never an account in Privacy View, never for a refused save
 *   - no word of the note where the notice would also go out by e-mail; at most twenty a day from one person to another
 *
 * Runs in its own process (StandaloneScriptsTest runs it). Made-up people and data only.
 * Run: php tests/unit/test-media-note-notice.php
 */

require __DIR__ . '/support/media-harness.php';

// 7 and 9 in the field, 8 in sales, 20 the owner role, 30 the shared device, 50 a customer's account
$ZMH['roles'] = array( 7 => array( 'zdz_tech' ), 8 => array( 'zdz_sales' ), 9 => array( 'zdz_tech' ), 20 => array( 'zdz_owner' ), 30 => array( 'zdz_general' ), 50 => array( 'subscriber' ) );
$ZMH['names'] = array( 7 => 'Alex Sample', 8 => 'Jordan Sample', 9 => 'Sam Sample', 20 => 'Morgan Sample', 30 => 'Shop Device', 50 => 'Sam Customer' );
$i = 0;
foreach ( array( array( 7, 'team' ), array( 7, 'private' ), array( 8, 'public' ), array( 8, 'team', 'estimate_photo' ), array( 9, 'team', 'sketch' ), array( 9, 'team', 'video' ), array( 9, 'private' ), array( 7, 'team' ), array( 7, 'public' ) ) as $p ) {
	$i++;
	zmh_row( $i, $p[0], $p[1], sprintf( '2026-11-%02d 10:00:00', $i ), array( 'media_type' => $p[2] ?? 'photo' ) );
}
list( $TEAM7, $PRIV7, $PUB8, $SHEET8, $SKETCH9, $CLIP9, $PRIV9, $TEAM7B, $PUB7 ) = range( 1, 9 );

final class ZMN_Req {
	private $route; private $method;
	public function __construct( $r, $m = 'POST' ) { $this->route = $r; $this->method = $m; }
	public function get_route() { return $this->route; }
	public function get_method() { return $this->method; }
}
/** One REST call as WordPress runs it: the filter before, the theme's own handler, the filter after. */
function rest_call( int $uid, string $route, callable $work ) {
	$GLOBALS['ZMH']['uid'] = $uid;
	$req = new ZMN_Req( $route );
	apply_filters( 'rest_request_before_callbacks', null, array(), $req );
	$res = $work();
	zmh_ok( apply_filters( 'rest_request_after_callbacks', $res, array(), $req ) === $res, 'the response is handed back untouched' );
	return $res;
}
function draw( int $uid, int $media, array $strokes, ?string $share = null, array $people = array() ) {
	return rest_call( $uid, '/zorderz/v1/media/' . $media . '/marks', function () use ( $uid, $media, $strokes, $share, $people ) {
		$rev = ZDZ_Media_Marks::last_rev( ZDZ_Media_Marks::decode( $GLOBALS['wpdb']->get_var( 'SELECT marks_json FROM wp_zdz_user_media WHERE id = ' . $media ) ), $uid );
		return ZDZ_User_Media::save_layer( $media, $uid, $strokes, $rev, '', $share, $people );
	} );
}
function share( int $uid, int $media, string $share, array $people = array() ) {
	return rest_call( $uid, '/zorderz/v1/media/' . $media . '/marks/share', function () use ( $uid, $media, $share, $people ) { return ZDZ_User_Media::share_layer( $media, $uid, $share, $people ); } );
}
/** What was sent since the last look, in the order of who it went to. */
function sent(): array { $s = $GLOBALS['ZMH']['sent']; $GLOBALS['ZMH']['sent'] = array(); usort( $s, function ( $a, $b ) { return $a['to'] <=> $b['to']; } ); return $s; }
function to( array $s ): array { return array_column( $s, 'to' ); }
function quiet_again(): void { $GLOBALS['ZMH']['transients'] = array(); }
$S = function ( string $id, ?string $note = null ) { $s = array( 'id' => $id, 'c' => 'r', 's' => 2, 'p' => array( 1, 1, 9, 9 ), 'k' => 'a' ); if ( null !== $note ) { $s['n'] = $note; } return $s; };

zmh_ok( has_filter( 'rest_request_before_callbacks' ) && has_filter( 'rest_request_after_callbacks' ) && has_filter( 'zdz_register_alert_types' ), 'the app listens at both REST filters and registers its kind of notice' );

/* Jordan (8) draws an arrow with a note on Alex's (7) team photo. A new drawing is its maker's alone. */
$r = draw( 8, $TEAM7, array( $S( 'j1aaaa', 'here is the loose handle' ) ) );
zmh_ok( ! is_wp_error( $r ) && array() === sent(), 'a new drawing is only its maker\'s: nobody is told' );
share( 8, $TEAM7, 'team' );
$s = sent();
zmh_same( array( 7 ), to( $s ), '"Show the team": the photo\'s owner is told, once' );
zmh_same( array( 'media_photo_note', 'Jordan left a note on your photo', 'here is the loose handle' ), array( $s[0]['type'], $s[0]['title'], $s[0]['message'] ), 'the title says who; the message is the note' );
zmh_same( array( 'https://app.example.com/?zml_photo=' . $TEAM7, 'Tap to see it.', 8 ), array( $s[0]['source']['url'], $s[0]['source']['push_body'], $s[0]['source']['sender_id'] ), 'the link opens that photo; the lock screen gets no note' );
zmh_ok( false === strpos( (string) json_encode( $s[0]['source'] ), 'handle' ), 'the note is nowhere in what the phone is sent' );
share( 8, $TEAM7, 'team' );
zmh_same( array(), sent(), 'the same choice pressed again: nobody is told again' );
draw( 8, $TEAM7, array( $S( 'j1aaaa', 'here is the loose handle' ), $S( 'j2aaaa' ) ) );
zmh_same( array(), sent(), 'one more line and no new words, minutes later: quiet' );
draw( 8, $TEAM7, array( $S( 'j1aaaa', 'here is the loose handle' ), $S( 'j2aaaa' ), $S( 'j3aaaa', 'and the hook is bent' ) ) );
$s = sent();
zmh_ok( array( 7 ) === to( $s ) && 'and the hook is bent' === $s[0]['message'], 'a new note: one notice, with only the new words' );
share( 8, $TEAM7, 'private' ); sent();
share( 8, $TEAM7, 'team' );
zmh_same( array(), sent(), 'hidden and shown again with nothing new: the same notes are never sent twice' );

/* Alex answers on Alex's own photo, to Jordan by name; then a third person joins. */
draw( 7, $TEAM7, array( $S( 'a1aaaa', 'Jordan - which handle do I order?' ) ), 'team' );
$s = sent();
zmh_ok( array( 8 ) === to( $s ) && 'Alex wrote to you on a photo' === $s[0]['title'], 'a note addressed by first name reaches that teammate' );
draw( 9, $TEAM7, array( $S( 's1aaaa', 'I have one on the truck' ) ), 'team' );
$s = sent();
zmh_same( array( array( 7, 'Sam left a note on your photo' ), array( 8, 'Sam left a note on a photo' ) ), array_map( function ( $x ) { return array( $x['to'], $x['title'] ); }, $s ), 'the photo\'s owner and the one who drew on it are told, never the writer' );

/* Names. 50 is a customer's account named Sam too: only people who use the app count, so one Sam is left. */
draw( 8, $TEAM7B, array( $S( 'j4aaaa', 'Sam: bring the ladder' ) ), 'team' );
zmh_same( array( 7, 9 ), to( sent() ), 'a customer\'s account of the same first name does not count' );
ZDZ_Media_Marks::forget();
$memo = new ReflectionProperty( 'ZDZ_Party', 'memo' ); $memo->setAccessible( true ); $memo->setValue( null, array() );
$ZMH['roles'][51] = array( 'zdz_tech' ); $ZMH['names'][51] = 'Sam Other';
draw( 8, $PUB7, array( $S( 'j5aaaa', 'Sam: bring the ladder' ) ), 'team' );
zmh_same( array( 7 ), to( sent() ), 'two teammates of that name: neither is guessed; the photo\'s owner is still told' );
unset( $ZMH['roles'][51], $ZMH['names'][51] ); $memo->setValue( null, array() );

/* Only people who can see it. */
draw( 20, $PRIV9, array( $S( 'm1aaaa', 'Alex - redo this corner' ) ), 'team' );
zmh_same( array( 9 ), to( sent() ), 'on a private photo only its owner is told, though the note names someone else' );
draw( 9, $PUB8, array( $S( 's2aaaa', 'check the lid' ) ), 'people', array( 7 ) );
zmh_same( array( 7 ), to( sent() ), 'shared with one chosen person: that person, and not the photo\'s owner, who cannot see the drawing' );
quiet_again();
share( 9, $PUB8, 'team' );
$s = sent();
zmh_ok( array( 8 ) === to( $s ) && 'check the lid' === $s[0]['message'], 'then with the team: the photo\'s owner sees it for the first time and is told; the one who saw it already is not' );
quiet_again();
share( 9, $PUB8, 'people', array( 7 ) );
zmh_same( array(), sent(), 'narrowed to a person who saw it already: nobody is told' );
draw( 7, $SHEET8, array( $S( 'a2aaaa', 'Sam - is this the right shelf?' ) ), 'team' );
zmh_same( array( 8 ), to( sent() ), 'on an estimate\'s sheet its owner is told; a teammate it names, who cannot open it in Media, is not' );

/* Never the shared device, never an account in Privacy View. */
draw( 8, $SKETCH9, array( $S( 'j6aaaa', 'Shop - look' ) ), 'team' );
zmh_same( array( 9 ), to( sent() ), 'the shared device is never told, even when a note names it' );
quiet_again();
$ZMH['pv'] = array( 9 );
draw( 8, $SKETCH9, array( $S( 'j6aaaa', 'Shop - look' ), $S( 'j7aaaa', 'one more' ) ), 'team' );
zmh_same( array(), sent(), 'an account in Privacy View is never told' );
$ZMH['pv'] = array();

/* A save that is refused, a read, another address. */
$r = rest_call( 8, '/zorderz/v1/media/' . $CLIP9 . '/marks', function () use ( $CLIP9, $S ) { return ZDZ_User_Media::save_layer( $CLIP9, 8, array( $S( 'j8aaaa', 'on a clip' ) ), 0, '', 'team', array() ); } );
zmh_ok( is_wp_error( $r ) && array() === sent(), 'a save the theme refuses tells nobody' );
$r = rest_call( 8, '/zorderz/v1/media/' . $TEAM7B . '/marks', function () use ( $TEAM7B, $S ) { return ZDZ_User_Media::save_layer( $TEAM7B, 8, array( $S( 'j9aaaa', 'stale words' ) ), 0, '', null, array() ); } );
zmh_ok( is_wp_error( $r ) && array() === sent(), 'a save from an old screen tells nobody' );
zmh_same( 0, ZML_Note_Notice::photo_of( new ZMN_Req( '/zorderz/v1/media/1/marks', 'GET' ) ), 'reading the drawings is not a save' );
zmh_same( 0, ZML_Note_Notice::photo_of( new ZMN_Req( '/other/v1/media/1/marks' ) ), 'another plugin\'s address is not ours' );
zmh_same( 0, ZML_Note_Notice::photo_of( new ZMN_Req( '/zorderz/v1/media/1/marks/people' ) ), 'nor another address under the photo' );
zmh_same( 1, ZML_Note_Notice::photo_of( new ZMN_Req( '/zorderz/v1/media/1/marks/share' ) ), 'a change of who sees it is one' );

/* A corrected typo is not news. */
quiet_again();
draw( 9, $TEAM7B, array( $S( 's3aaaa', 'teh lid' ) ), 'team' ); $n1 = count( sent() );
draw( 9, $TEAM7B, array( $S( 's3aaaa', 'the lid' ) ) ); $n2 = count( sent() );
draw( 9, $TEAM7B, array( $S( 's3aaaa', 'the lid.' ) ) ); $n3 = count( sent() );
zmh_ok( $n1 >= 1 && 0 === $n2 && 0 === $n3, 'a note corrected twice: told once, then quiet' );

/* No word of the note in an e-mail. */
quiet_again();
draw( 9, $TEAM7B, array( $S( 's3aaaa', 'the lid.' ), $S( 's4aaaa', 'is cracked' ) ) );
$s = array_values( array_filter( sent(), function ( $x ) { return 7 === $x['to']; } ) );
zmh_same( 'is cracked', $s[0]['message'] ?? null, 'the bell and the phone only: the message is the note' );
$ZMH['email_on'] = array( 7 );
draw( 9, $TEAM7B, array( $S( 's3aaaa', 'the lid.' ), $S( 's4aaaa', 'is cracked' ), $S( 's5aaaa', 'and the shelf is bent' ) ) );
$s = array_values( array_filter( sent(), function ( $x ) { return 7 === $x['to']; } ) );
zmh_ok( 'Open it to see the note.' === ( $s[0]['message'] ?? '' ) && 'Sam left a note on your photo' === ( $s[0]['title'] ?? '' ) && false === strpos( (string) json_encode( $s ), 'frame' ), 'a person the router would also e-mail: the notice carries none of the note\'s words' );
$ZMH['email_on'] = array();

/* Twenty a day from one person to another. */
quiet_again();
$strokes = array(); $told = 0;
for ( $k = 0; $k < 24; $k++ ) {
	$strokes[] = $S( sprintf( 'cap%03d', $k ), 'note number ' . $k );
	if ( count( $strokes ) > 18 ) { array_shift( $strokes ); }
	draw( 9, $PUB7, $strokes, 'team' );
	$told += count( array_filter( sent(), function ( $x ) { return 7 === $x['to']; } ) );
}
zmh_same( ZML_Note_Notice::MAX_A_DAY, $told, 'twenty-four notes in a day from one person: twenty notices, then quiet' );

zmh_done();
