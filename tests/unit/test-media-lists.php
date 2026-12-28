<?php
/**
 * Media's lists, through the real AJAX handlers, the theme's real media classes and a real SQL engine:
 *
 *   1  Everyone first: the team's photos for a person who uses the app, every photo for an administrator, the public list
 *      for the shared device and an account that does not use the app; never a private photo, an estimate's sheet or a
 *      document; pages neither skip nor repeat
 *   2  one day per photo: the same in SQL and in PHP; lists newest day first; the site's today in every reply
 *   3  "Visible to the Team", "Visible only to You", a public photo stays public
 *   4  one photo by its number: theirs to see, or one answer
 *   5  each filter, and filters together; the sealed place in a filtered list
 *   6  a filter never widens a list, and a reply never says what its reader may not know
 *   7  what the filter row offers
 *   8  the home tile's counts, by the photo's day
 *
 * Runs in its own process (StandaloneScriptsTest runs it). Made-up people and data only.
 * Run: php tests/unit/test-media-lists.php
 */

require __DIR__ . '/support/media-harness.php';

// 7 and 9 in the field, 8 in sales, 20 the owner role, 30 the shared device, 50 a customer's account, 60 an account that is gone
$ZMH['roles'] = array( 7 => array( 'zdz_tech' ), 8 => array( 'zdz_sales' ), 9 => array( 'zdz_tech' ), 20 => array( 'zdz_owner' ), 30 => array( 'zdz_general' ), 50 => array( 'subscriber' ) );
$ZMH['names'] = array( 7 => 'Alex Sample', 8 => 'Jordan Sample', 9 => 'Sam Sample', 20 => 'Morgan Sample', 30 => 'Shop', 50 => 'Sam Customer' );
$ZMH['initials'] = array( 7 => 'AS', 8 => 'JS', 9 => 'SS', 20 => 'MS' );
$ZMH['clock'] = strtotime( '2026-11-19 15:00:00 UTC' );   // "today" is 19 November on the site

function lst( int $uid, array $post = array() ) { $r = zmh_call( 'zml_ajax_list', $uid, $post ); return $r && $r->ok ? zmh_ids( $r ) : null; }
function wipe(): void { $GLOBALS['wpdb']->pdo->query( 'DELETE FROM wp_zdz_user_media' ); }
$db = $wpdb;   // the real one, whatever a check puts in its place

/* ── 1. Everyone first ─────────────────────────────────────────────────────────────────────────── */

$kinds = array(
	1 => array( 7, 'team', 'photo', 'zdz-camera' ), 2 => array( 7, 'private', 'photo', 'zdz-camera' ), 3 => array( 8, 'public', 'photo', 'zdz-camera' ),
	4 => array( 8, 'team', 'estimate_photo', 'estimate-creator' ), 5 => array( 8, 'team', 'estimate_transcript', 'estimate-creator' ),
	6 => array( 9, 'team', 'sketch', 'zdz-sketch-pad' ), 7 => array( 9, 'team', 'video', 'zdz-camera' ), 8 => array( 9, 'private', 'photo', 'zdz-camera' ),
	9 => array( 8, 'team', 'document', 'knowledge-vault' ), 10 => array( 7, 'team', 'photo', 'zdz-camera' ), 11 => array( 8, 'private', 'photo', 'zdz-camera' ),
	12 => array( 7, 'public', 'photo', 'zdz-camera' ),
);
foreach ( $kinds as $i => $k ) {
	zmh_row( $i, $k[0], $k[1], sprintf( '2026-11-%02d 10:00:00', $i ), array( 'media_type' => $k[2], 'source_app' => $k[3] ) );
}
$r = zmh_call( 'zml_ajax_list', 8 );
zmh_same( 'team', $r->data['scope'], 'no scope asked: the team\'s photos' );
zmh_same( array( 12, 10, 7, 6, 3, 1 ), zmh_ids( $r ), 'Everyone: team and public photos, sketches and clips of anyone, newest first; no private photo, no estimate sheet, no transcript, no document' );
zmh_ok( false === $r->data['has_more'] && false === $r->data['is_admin'] && '2026-11-19' === $r->data['today'], 'the end of the list is said, and the site\'s today' );
zmh_same( array(), lst( 8, array( 'scope' => 'team', 'media_type' => 'estimate_photo' ) ), 'asking the team list for estimate sheets by type gives none' );
zmh_same( array( 6 ), lst( 8, array( 'scope' => 'team', 'media_type' => 'sketch' ) ), 'the Sketches chip' );
zmh_same( array( 7 ), lst( 8, array( 'scope' => 'team', 'media_type' => 'video' ) ), 'the Videos chip' );
foreach ( array( 'team' => array( 12, 10, 7, 6, 3, 1 ), 'public' => array( 12, 3 ) ) as $scope => $want ) {
	foreach ( array( 1, 2, 4 ) as $size ) {
		$seen = array(); $off = 0; $n = 0;
		do { $r = zmh_call( 'zml_ajax_list', 8, array( 'scope' => $scope, 'limit' => $size, 'offset' => $off ) ); $seen = array_merge( $seen, zmh_ids( $r ) ); $off = $r->data['offset']; $n++; } while ( $r->data['has_more'] && $n < 20 );
		zmh_same( $want, $seen, "scope {$scope}, pages of {$size}: every photo once, in order" );
	}
}
$r = zmh_call( 'zml_ajax_list', 8, array( 'scope' => 'all' ) );
zmh_ok( 'team' === $r->data['scope'] && array( 12, 10, 7, 6, 3, 1 ) === zmh_ids( $r ), 'a person who asks for every photo is given the team\'s' );
$r = zmh_call( 'zml_ajax_list', 20, array( 'scope' => 'all' ) );
zmh_ok( 'all' === $r->data['scope'] && 12 === count( zmh_ids( $r ) ) && true === $r->data['is_admin'], 'the owner role\'s Everyone: every photo, the private ones too' );
foreach ( array( 30 => 'the shared device', 50 => 'an account that does not use the app' ) as $uid => $who ) {
	foreach ( array( '', 'team', 'all' ) as $scope ) {
		$r = zmh_call( 'zml_ajax_list', $uid, '' === $scope ? array() : array( 'scope' => $scope ) );
		zmh_ok( 'public' === $r->data['scope'] && array( 12, 3 ) === zmh_ids( $r ), $who . ', asking for "' . $scope . '": the public list' );
	}
}
zmh_same( array( 12, 10, 2, 1 ), lst( 7, array( 'scope' => 'mine' ) ), 'My Photos: all of mine, private too' );
$r = zmh_call( 'zml_ajax_list', 8, array( 'scope' => 'anything' ) );
zmh_same( 'public', $r->data['scope'], 'an unknown scope is the public list, and the reply says so' );
$r = zmh_call( 'zml_ajax_list', 0 );
zmh_ok( $r && ! $r->ok, 'signed out: refused' );

// the theme's getters (used where the ordered read cannot run) read past rows a list leaves out, never "no photos" with more behind
for ( $i = 0; $i < 9; $i++ ) { zmh_row( 500 + $i, 8, 'team', '2026-12-0' . ( $i + 1 ) . ' 10:00:00', array( 'media_type' => 'estimate_photo' ) ); }
$keep = function ( $r ) { return in_array( $r['media_type'], ZML_FEED_TYPES, true ); };
$num  = function ( $rows ) { return array_map( function ( $r ) { return (int) $r['id']; }, $rows ); };
list( $rows, $read, $more ) = zml_read_kept( array( 'limit' => 4, 'offset' => 0 ), $keep );
zmh_ok( array( 12, 10, 7, 6 ) === $num( $rows ) && $more, 'nine sheets newer than every photo, pages of 4: the first page still holds four photos' );
list( $rows, , $more ) = zml_read_kept( array( 'limit' => 4, 'offset' => $read ), $keep );
zmh_ok( array( 3, 1 ) === $num( $rows ) && ! $more, '... and the next page starts right after the last photo shown, and ends the list' );
list( $rows, , $more ) = zml_read_kept( array( 'limit' => 1, 'offset' => 0 ), $keep );
zmh_ok( array() === $rows && $more, 'a list that cannot reach a photo in its reads says there is more, never "the end"' );

/* ── 2. One day per photo ──────────────────────────────────────────────────────────────────────── */

$cases = array(   // added, taken, the photo's day, why
	array( '2026-11-19 08:00:00', '2026-11-10 08:00:00', '2026-11-10', 'taken earlier' ),
	array( '2026-11-19 08:00:00', null, '2026-11-19', 'no taken time' ),
	array( '2026-11-19 08:00:00', '0000-00-00 00:00:00', '2026-11-19', 'a zero date' ),
	array( '2026-11-19 08:00:00', '2026-00-00 10:00:00', '2026-11-19', 'a month of 00' ),
	array( '2026-11-19 08:00:00', '2026-03-00 10:00:00', '2026-11-19', 'a day of 00' ),
	array( '2026-11-19 08:00:00', '1970-01-01 00:00:00', '2026-11-19', 'a clock never set' ),
	array( '2026-11-19 08:00:00', '2000-01-01 12:00:00', '2026-11-19', 'a camera\'s reset day' ),
	array( '2026-11-19 08:00:00', '2000-01-02 00:00:00', '2000-01-02', 'the first moment that counts' ),
	array( '2026-11-19 08:00:00', '2026-11-20 00:00:10', '2026-11-19', 'a clock that runs ahead' ),
	array( '2026-11-19 00:00:30', '2026-11-18 23:59:59', '2026-11-18', 'taken just before midnight, added just after' ),
	array( '2026-11-19 08:00:00', '2026-11-19 08:00:00', '2026-11-19', 'the same second' ),
	array( '2026-11-19 08:00:00', '2026-11-10', '2026-11-19', 'a date with no time' ),
	array( '2026-11-19 08:00:00', '2026-11-10T10:00:00', '2026-11-19', 'another shape of time' ),
);
wipe();
foreach ( $cases as $i => $c ) {
	zmh_same( $c[2], zml_day_of( array( 'created_at' => $c[0], 'captured_at' => $c[1] ) ), 'in PHP: ' . $c[3] );
	zmh_row( 600 + $i, 7, 'team', $c[0], array( 'captured_at' => $c[1] ) );
}
zmh_same( '2026-11-19', zml_day_of( array( 'created_at' => '2026-11-19 08:00:00', 'captured_at' => '2026-02-30 10:00:00' ) ), 'in PHP: 30 February is not a day' );
zmh_same( '', zml_day_of( array() ), 'no time at all: no day' );
$bad = array();
foreach ( $wpdb->get_results( 'SELECT id, created_at, captured_at, ' . zml_day_sql() . ' AS d FROM wp_zdz_user_media', ARRAY_A ) as $x ) {
	if ( substr( (string) $x['d'], 0, 10 ) !== zml_day_of( $x ) ) { $bad[] = $x; }
}
zmh_same( array(), $bad, 'the SQL and the PHP give every row the same day' );

wipe();
// Newest first is id descending, except 10: added today, taken on the 10th.
zmh_row( 1, 7, 'team', '2026-11-01 10:00:00', array( 'gps_lat' => 10.0000, 'gps_lng' => 20.0000, 'meta_json' => '{"tags":["porch","before"]}' ) );
zmh_row( 2, 7, 'private', '2026-11-02 10:00:00', array( 'meta_json' => '{"tags":["onlymine"]}', 'gps_lat' => 10.0001, 'gps_lng' => 20.0001 ) );
zmh_row( 3, 8, 'public', '2026-11-03 10:00:00', array( 'gps_lat' => 10.0004, 'gps_lng' => 20.0002 ) );
zmh_row( 4, 8, 'team', '2026-11-04 10:00:00', array( 'media_type' => 'estimate_photo', 'source_app' => 'estimate-creator', 'meta_json' => '{"tags":["onsheet"]}', 'gps_lat' => 10.0000, 'gps_lng' => 20.0000 ) );
zmh_row( 5, 9, 'team', '2026-11-13 10:00:00', array( 'media_type' => 'video' ) );
zmh_row( 6, 9, 'team', '2026-11-14 09:00:00', array( 'gps_lat' => 10.3000, 'gps_lng' => 20.3000, 'meta_json' => '{"tags":["porch"]}' ) );
zmh_row( 7, 9, 'private', '2026-11-15 10:00:00' );
zmh_row( 8, 7, 'team', '2026-11-18 23:59:59' );
zmh_row( 9, 8, 'team', '2026-11-19 00:00:00' );
zmh_row( 10, 7, 'team', '2026-11-19 08:00:00', array( 'captured_at' => '2026-11-10 08:00:00' ) );
zmh_row( 11, 60, 'team', '2026-11-19 09:00:00' );
zmh_row( 12, 20, 'private', '2026-11-19 10:00:00' );
zmh_row( 13, 60, 'team', '2026-11-12 23:59:59' );   // the last second of the day before "Week" starts
zmh_row( 14, 60, 'team', '2026-10-30 10:00:00', array( 'gps_lat' => 10.0014, 'gps_lng' => 20.0014 ) );   // some 220 m from "here": inside the square the read asks for, outside the circle
$TEAM = array( 11, 9, 8, 6, 5, 13, 10, 3, 1, 14 );
zmh_same( $TEAM, lst( 8 ), 'Everyone, newest DAY first: the photo added today and taken on the 10th sits under the 10th' );
zmh_same( array( 12, 11, 9, 8, 7, 6, 5, 13, 10, 4, 3, 2, 1, 14 ), lst( 20, array( 'scope' => 'all' ) ), 'every photo, newest day first' );
zmh_same( array( 8, 10, 2, 1 ), lst( 7, array( 'scope' => 'mine' ) ), 'My Photos, newest day first' );
$r = zmh_call( 'zml_ajax_list', 8, array( 'limit' => 7 ) );
zmh_same( '2026-11-10', $r->data['items'][6]['day'], 'each item carries its day' );
zmh_ok( false === $r->data['filtered'] && null === $r->data['facets'] && null === $r->data['cursor'] && 7 === $r->data['offset'], 'nothing is filtered: a plain offset, and the row\'s choices only when asked for' );

/** The database as it is, except that a read by the photo's day fails (a table with no taken time). */
final class ZMH_No_Taken_Time {
	private $db; public $prefix = 'wp_'; public $last_error = '';
	public function __construct( $db ) { $this->db = $db; }
	public function get_results( $q, $o = null ) {
		$this->last_error = '';
		if ( false !== strpos( $q, 'CASE WHEN' ) ) { $this->last_error = 'no such column'; return array(); }
		return $this->db->get_results( $q, $o );
	}
	public function __call( $m, $a ) { return $this->db->$m( ...$a ); }
}
$wpdb = new ZMH_No_Taken_Time( $db );
zmh_same( array( 11, 10, 9, 8, 6, 5, 13, 3, 1, 14 ), lst( 8 ), 'a table with no taken time: the same photos, by the day added, never an empty list' );
$wpdb = $db;

/* ── 3. Who can see it ─────────────────────────────────────────────────────────────────────────── */

$priv = function ( int $id ) use ( $wpdb ) { return $wpdb->get_var( 'SELECT privacy FROM wp_zdz_user_media WHERE id = ' . $id ); };
$r = zmh_call( 'zml_ajax_save_visibility', 7, array( 'media_id' => 2, 'visible' => 'team' ) );
zmh_ok( $r->ok && 'team' === $r->data['privacy'] && 'team' === $priv( 2 ), '"the Team" on a private photo: team' );
$r = zmh_call( 'zml_ajax_save_visibility', 7, array( 'media_id' => 2, 'visible' => 'me' ) );
zmh_ok( $r->ok && 'private' === $priv( 2 ), '"only You": private' );
$r = zmh_call( 'zml_ajax_save_visibility', 8, array( 'media_id' => 3, 'visible' => 'team' ) );
zmh_ok( $r->ok && 'public' === $r->data['privacy'] && 'public' === $priv( 3 ), '"the Team" on a photo that is public: it stays public' );
$r = zmh_call( 'zml_ajax_save_visibility', 7, array( 'media_id' => 2, 'visible' => 'everyone' ) );
zmh_ok( $r->ok && 'public' === $priv( 2 ), 'an older page still sends "everyone": public' );
zmh_call( 'zml_ajax_save_visibility', 7, array( 'media_id' => 2, 'visible' => 'me' ) );
foreach ( array( 8 => 'someone else', 20 => 'an administrator' ) as $uid => $who ) {
	$r = zmh_call( 'zml_ajax_save_visibility', $uid, array( 'media_id' => 2, 'visible' => 'team' ) );
	zmh_ok( ! $r->ok && 403 === $r->status && 'private' === $priv( 2 ), $who . ' does not open another person\'s private photo' );
}
zmh_ok( ! zmh_call( 'zml_ajax_save_visibility', 7, array( 'media_id' => 2, 'visible' => 'public' ) )->ok, 'any other word: refused' );

/* ── 4. One photo by its number ────────────────────────────────────────────────────────────────── */

$no = 'That photo is not one you can see.';
$item = function ( int $uid, int $id ) { return zmh_call( 'zml_ajax_item', $uid, array( 'media_id' => $id ) ); };
zmh_ok( $item( 8, 1 )->ok && false === $item( 8, 1 )->data['item']['is_owner'], 'a teammate\'s team photo opens' );
zmh_ok( $item( 7, 2 )->ok, 'my own private photo opens' );
$a = $item( 8, 2 ); $b = $item( 8, 99999 );
zmh_ok( ! $a->ok && ! $b->ok && $no === $a->data && $a->data === $b->data && 404 === $a->status && $a->status === $b->status, 'someone else\'s private photo and one that is not there: one answer' );
zmh_ok( $item( 20, 2 )->ok, 'the owner role opens a private photo, as in the list' );
zmh_ok( ! $item( 30, 1 )->ok && $item( 30, 3 )->ok, 'the shared device opens a public photo and not a team one' );
zmh_ok( ! $item( 50, 1 )->ok, 'an account that does not use the app does not open a team photo' );
zmh_ok( ! $item( 0, 1 )->ok, 'signed out: refused' );
zmh_ok( ! $item( 7, 4 )->ok && 404 === $item( 7, 4 )->status && $item( 8, 4 )->ok && $item( 20, 4 )->ok, 'an estimate\'s sheet, though team-visible, is not opened by its number by a teammate; its maker and the owner role open it' );
$ZMH['grants'] = array( 9 => array( 2 ) );
zmh_ok( $item( 9, 2 )->ok, 'a private photo shared with them by name opens' );
$ZMH['grants'] = array();

/* ── 5. Each filter ────────────────────────────────────────────────────────────────────────────── */

zmh_same( array( 8, 10, 1 ), lst( 8, array( 'who' => 'AS' ) ), 'a person: their photos the team sees' );
zmh_same( array( 8, 10, 2, 1 ), lst( 20, array( 'scope' => 'all', 'who' => 'AS' ) ), 'the same for the owner role: the private one too' );
zmh_same( array(), lst( 7, array( 'scope' => 'mine', 'who' => 'JS' ) ), 'in My Photos, someone else\'s badge: none' );
zmh_same( array( 11, 9 ), lst( 8, array( 'when' => 'today' ) ), 'Today: a photo added today but taken on the 10th is not today\'s' );
zmh_same( array( 11, 9, 8, 6, 5 ), lst( 8, array( 'when' => 'week' ) ), 'Week: the seven days ending today' );
zmh_same( array( 8 ), lst( 8, array( 'when' => '2026-11-18' ) ), 'a day, its last second included' );
zmh_same( array( 10 ), lst( 8, array( 'when' => '2026-11-10' ) ), 'a day goes by when the photo was taken' );
zmh_same( array( 3, 1 ), lst( 8, array( 'lat' => '10.0002', 'lng' => '20.0001' ) ), 'Here: within 150 m; never an estimate\'s sheet or a private photo there' );
zmh_same( array(), lst( 8, array( 'lat' => '10.0100', 'lng' => '20.0001' ) ), 'Here, a kilometre away: none' );
zmh_same( array( 6, 1 ), lst( 8, array( 'tag' => 'porch' ) ), 'a keyword' );
zmh_same( array(), lst( 8, array( 'tag' => 'por' ) ), 'part of a keyword is not the keyword' );
zmh_same( array( 2 ), lst( 7, array( 'scope' => 'mine', 'priv' => '1' ) ), 'Private, in My Photos' );
zmh_same( array( 12, 7, 2 ), lst( 20, array( 'scope' => 'all', 'priv' => '1' ) ), 'Private, for the owner role' );

$S    = function ( $id, $note = null ) { $s = array( 'id' => $id, 'c' => 'r', 's' => 2, 'p' => array( 1, 1, 9, 9 ), 'k' => 'a' ); if ( null !== $note ) { $s['n'] = $note; } return $s; };
$draw = function ( $uid, $media, $strokes, $share, $people = array() ) { $GLOBALS['ZMH']['uid'] = $uid; return ZDZ_User_Media::save_layer( $media, $uid, $strokes, 0, '', $share, $people ); };
zmh_ok( ! is_wp_error( $draw( 8, 1, array( $S( 'j1aaaa', 'the handle' ) ), 'team' ) ), '(Jordan draws on photo 1 for the team)' );
zmh_ok( ! is_wp_error( $draw( 9, 6, array( $S( 's1aaaa', 'my own' ) ), 'private' ) ), '(Sam draws on photo 6 for Sam alone)' );
zmh_ok( ! is_wp_error( $draw( 7, 9, array( $S( 'a1aaaa', 'Sam - is this yours?' ) ), 'team' ) ), '(Alex writes to Sam on photo 9)' );
zmh_ok( ! is_wp_error( $draw( 9, 3, array( $S( 's2aaaa', 'look' ) ), 'people', array( 7 ) ) ), '(Sam shares a drawing on photo 3 with Alex)' );
zmh_same( array( 9, 1 ), lst( 8, array( 'notes' => '1' ) ), 'Notes, for Jordan: drawings Jordan may see' );
zmh_same( array( 9, 6, 3, 1 ), lst( 9, array( 'notes' => '1' ) ), 'Notes, for Sam: Sam\'s own private drawing counts for Sam' );
zmh_same( array( 9, 3, 1 ), lst( 7, array( 'notes' => '1' ) ), 'Notes, for Alex: the one shared by name too' );
zmh_same( array( 3, 1 ), lst( 7, array( 'forme' => '1' ) ), 'For me, Alex: a drawing on my photo, and one shared with me by name' );
zmh_same( array( 9 ), lst( 9, array( 'forme' => '1' ) ), 'For me, Sam: a note that starts with my first name' );
zmh_same( array( 9 ), lst( 8, array( 'forme' => '1' ) ), 'For me, Jordan: someone drew on my photo; not the drawing I made' );
zmh_same( array( 1 ), lst( 8, array( 'who' => 'AS', 'tag' => 'porch', 'notes' => '1' ) ), 'a person, a keyword and Notes together' );

/** Every page of a filtered list, the way the page asks for them. */
$walk = function ( int $uid, array $post ) {
	$seen = array(); $cur = ''; $n = 0;
	do {
		$r    = zmh_call( 'zml_ajax_list', $uid, array_merge( $post, '' === $cur ? array() : array( 'cursor' => $cur ) ) );
		$seen = array_merge( $seen, zmh_ids( $r ) ); $cur = (string) ( $r->data['cursor'] ?? '' ); $n++;
		if ( count( zmh_ids( $r ) ) > (int) ( $post['limit'] ?? 40 ) || 0 !== $r->data['offset'] ) { $seen[] = 'BAD-PAGE'; }
	} while ( $r->data['has_more'] && '' !== $cur && $n < 30 );
	return $seen;
};
zmh_same( array( 8, 10, 1 ), $walk( 8, array( 'who' => 'AS', 'limit' => 1 ) ), 'pages of 1 through a person\'s photos: each once, in order' );
zmh_same( array( 9, 6, 3, 1 ), $walk( 9, array( 'notes' => '1', 'limit' => 2 ) ), 'pages of 2 through Notes' );
$p1 = zmh_call( 'zml_ajax_list', 8, array( 'who' => 'AS', 'limit' => 1 ) );
$c  = (string) $p1->data['cursor'];
zmh_ok( strlen( $c ) > 40 && ! ctype_digit( $c ), 'the place in a filtered list is sealed, not a number' );
zmh_same( zmh_ids( $p1 ), lst( 8, array( 'who' => 'AS', 'limit' => 1, 'offset' => 2 ) ), 'a plain offset sent with a filter is ignored' );
zmh_same( array( 10 ), lst( 8, array( 'who' => 'AS', 'limit' => 1, 'cursor' => $c ) ), 'its reader gets the next page with it' );
foreach ( array( 'another person' => array( 9, 'AS', $c ), 'other filters' => array( 8, 'JS', $c ), 'a changed cursor' => array( 8, 'AS', substr( $c, 0, -3 ) . 'AAA' ), 'a number' => array( 8, 'AS', '2' ) ) as $why => $x ) {
	$r = zmh_call( 'zml_ajax_list', $x[0], array( 'who' => $x[1], 'limit' => 1, 'cursor' => $x[2] ) );
	zmh_ok( array() === zmh_ids( $r ) && false === $r->data['has_more'], 'with ' . $why . ' it ends the list' );
}
zmh_same( -1, zml_cursor_open( zml_cursor_seal( 3, 8, 'sig' ), 8, 'other' ), 'a cursor for other filters opens to nothing' );
zmh_same( 3, zml_cursor_open( zml_cursor_seal( 3, 8, 'sig' ), 8, 'sig' ), 'a cursor of one\'s own opens to its place' );

// just this upload's photos
$batch = 'batch_sample0one';
zmh_row( 701, 7, 'private', '2026-11-19 11:00:00', array( 'source_ref' => 'bulk:' . $batch . ':0', 'captured_at' => '2025-03-02 10:00:00' ) );
zmh_row( 702, 7, 'private', '2026-11-19 11:00:01', array( 'source_ref' => 'bulk:' . $batch . ':1' ) );
zmh_row( 703, 7, 'private', '2026-11-19 11:00:02', array( 'source_ref' => 'bulk:batchXsample0one:0' ) );
zmh_same( array( 702, 701 ), lst( 7, array( 'scope' => 'mine', 'batch' => $batch ) ), 'Just added: that upload\'s photos, whatever days they span; a _ is a _' );
zmh_same( array(), lst( 8, array( 'scope' => 'mine', 'batch' => $batch ) ), 'someone else\'s upload: none' );
foreach ( array( "batch_sample0one' OR 1=1 -- ", 'batch_%', 'nothing' ) as $x ) { zmh_same( array(), lst( 7, array( 'scope' => 'mine', 'batch' => $x ) ), 'a batch nobody made ("' . $x . '"): nothing, never "no filter"' ); }
$wpdb->pdo->query( 'DELETE FROM wp_zdz_user_media WHERE id > 700' );

/* ── 6. A filter never widens, and never tells ─────────────────────────────────────────────────── */

zmh_same( array(), lst( 8, array( 'scope' => 'all', 'priv' => '1' ) ), 'a teammate asking for every private photo: none' );
zmh_same( array(), lst( 8, array( 'who' => 'MS' ) ), 'a person with only a private photo looks like a person with none' );
zmh_same( array(), lst( 8, array( 'tag' => 'onlymine' ) ), 'a keyword that is only on a private photo: none' );
zmh_same( array(), lst( 8, array( 'media_type' => 'estimate_photo', 'who' => 'JS' ) ), 'an estimate\'s sheet is not reached by asking for its type with a filter' );
zmh_same( array( 3 ), lst( 30, array( 'scope' => 'team', 'who' => 'JS' ) ), 'the shared device with a filter: still only the public list' );
zmh_same( array( 3 ), lst( 50, array( 'scope' => 'all', 'who' => 'JS' ) ), 'an account that does not use the app, with a filter: the public list' );
zmh_same( array(), lst( 8, array( 'who' => "AS' OR '1'='1" ) ), 'a person filter that is not initials is a person nobody is' );
zmh_same( array(), lst( 8, array( 'when' => '2026-02-31' ) ), 'a date that is not a day: none' );
zmh_same( $TEAM, lst( 8, array( 'when' => 'yesterday', 'lat' => 'north', 'lng' => 'west', 'notes' => '0' ) ), 'words that are no filter are ignored' );
foreach ( array( "porch%' OR 1=1 --", '%', '_' ) as $x ) { zmh_same( array(), lst( 8, array( 'tag' => $x ) ), 'a keyword of ' . $x . ' matches nothing' ); }
zmh_same( $TEAM, lst( 8, array( 'who' => array( 'AS' ), 'tag' => array( 'x' ), 'when' => array( 'today' ), 'notes' => array( 1 ) ) ), 'a list where a word goes is no filter, and no warning' );
foreach ( array( 'who' => 'AS', 'notes' => '1', 'forme' => '1', 'when' => 'week', 'tag' => 'porch', 'lat' => '10.0002' ) as $k => $v ) {
	zmh_same( array(), array_values( array_diff( (array) lst( 8, array( $k => $v, 'lng' => '20.0001' ) ), $TEAM ) ), 'with ' . $k . ' set, nothing the unfiltered list did not hold' );
}
// A reply is compared WHOLE (the photos, offset, more, the cursor's length) with and without the hidden thing.
$shape = function ( int $uid, array $post ) { $r = zmh_call( 'zml_ajax_list', $uid, $post ); return array( zmh_ids( $r ), $r->data['offset'], $r->data['has_more'], strlen( (string) $r->data['cursor'] ), $r->data['filtered'] ); };
$probes = array( 'Notes' => array( 8, array( 'notes' => '1' ) ), 'Notes, pages of 1' => array( 8, array( 'notes' => '1', 'limit' => 1 ) ), 'For me' => array( 8, array( 'forme' => '1' ) ), 'Notes, an account that does not use the app' => array( 50, array( 'notes' => '1' ) ) );
$was = array(); foreach ( $probes as $k => $p ) { $was[ $k ] = $shape( $p[0], $p[1] ); }
zmh_ok( ! is_wp_error( $draw( 9, 14, array( $S( 'h1aaaa', 'only me' ) ), 'private' ) ) && ! is_wp_error( $draw( 9, 13, array( $S( 'h2aaaa', 'me too' ) ), 'private' ) ) && ! is_wp_error( $draw( 9, 11, array( $S( 'h3aaaa', 'here' ) ), 'private' ) ), '(three drawings only their maker sees)' );
foreach ( $probes as $k => $p ) { zmh_same( $was[ $k ], $shape( $p[0], $p[1] ), $k . ': the whole reply is the same after hidden drawings appear' ); }
$wpdb->pdo->query( "UPDATE wp_zdz_user_media SET meta_json = '{\"tags\":[\"porch\"],\"tag_history\":[{\"why\":\"hiddenreason\",\"by\":20}],\"exif\":{\"Make\":\"HiddenMaker\"}}' WHERE id = 6" );
$none = $shape( 8, array( 'tag' => 'no-such-word' ) );
foreach ( array( 'hiddenreason', 'HiddenMaker', 'why', 'tags', 'onlymine' ) as $x ) { zmh_same( $none, $shape( 8, array( 'tag' => $x ) ), 'a guess of "' . $x . '" reads exactly like a word nobody used' ); }

/* ── 7. What the row offers ────────────────────────────────────────────────────────────────────── */

$fac = function ( int $uid, array $post = array() ) { return zmh_call( 'zml_ajax_list', $uid, array_merge( array( 'facets' => '1' ), $post ) )->data['facets']; };
zmh_same( array( 'AS', 'JS', 'SS' ), $fac( 8 )['people'], 'the people with a photo in this list, the latest first; never one whose only photo is private' );
zmh_same( array( 'porch', 'before' ), $fac( 8 )['tags'], 'its keywords, most used first; never one from a private photo or a sheet' );
zmh_same( array( 'MS', 'AS', 'JS', 'SS' ), $fac( 20, array( 'scope' => 'all' ) )['people'], 'the owner role is offered everyone' );
zmh_same( array( 'AS' ), $fac( 7, array( 'scope' => 'mine' ) )['people'], 'My Photos offers only me' );
zmh_same( array( 'JS' ), $fac( 30, array( 'scope' => 'team' ) )['people'], 'the shared device: only the people in the public list' );
zmh_same( null, $fac( 8, array( 'offset' => 2 ) ), 'the choices come with a first page only' );
zmh_same( array( 'AS', 'JS', 'SS' ), $fac( 8, array( 'who' => 'AS' ) )['people'], 'with a filter on, the row still offers everyone in the list' );

/* ── 8. The home tile ──────────────────────────────────────────────────────────────────────────── */

ZML_My_Counts::$now = $ZMH['clock'];
$n = ZML_My_Counts::from_capability( array( 'user_id' => 7 ) );
zmh_ok( true === $n['success'] && 1 === $n['week']['photos'] && 0 === $n['today']['photos'], 'my photos this week, by the day taken: the one added today and taken on the 10th is not this week\'s' );
$n = ZML_My_Counts::from_capability( array( 'user_id' => 7, 'from' => '2026-11-08', 'to' => '2026-11-14' ) );
zmh_same( 1, $n['week']['photos'], '... it is in its own week' );
zmh_same( 'kiosk', ZML_My_Counts::from_capability( array( 'user_id' => 30 ) )['reason'], 'the shared device: refused' );
$wpdb = new ZMH_No_Taken_Time( $db );
$n = ZML_My_Counts::from_capability( array( 'user_id' => 7 ) );
zmh_ok( true === $n['success'] && 2 === $n['week']['photos'] && 1 === $n['today']['photos'], 'when the day cannot be read: counted by the day added, rather than not at all' );
$wpdb = $db;

/* ── 9. The two surfaces ───────────────────────────────────────────────────────────────────────── */

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/interface-zdz-app.php';
require_once ZML_DIR . 'inc/class-zml-widget-app.php';
require_once ZML_DIR . 'inc/class-zml-fullscreen-app.php';
$surfaces = function ( int $uid ) use ( &$ZMH ) {
	$ZMH['uid'] = $uid;
	ob_start();
	( new ZML_Fullscreen_App() )->render_mobile_view( $uid );
	return array( 'card' => (string) ( new ZML_Widget_App() )->render_dashboard_widget( $uid ), 'gallery' => (string) ob_get_clean() );
};
$of = function ( string $html, string $data ) { preg_match_all( '/data-' . $data . '="([^"]*)"/', $html, $m ); return $m[1]; };
foreach ( array( 'a field person' => array( 7, 'team' ), 'the owner role' => array( 20, 'all' ), 'the shared device' => array( 30, 'team' ) ) as $l => list( $uid, $first ) ) {
	foreach ( $surfaces( $uid ) as $which => $html ) {
		zmh_same( array( $first, 'mine', 'shared' ), $of( $html, 'scope' ), "{$l}, the {$which}: Everyone first, then their own, then what was shared with them" );
		zmh_ok( 1 === preg_match( '/zml-active" data-scope="' . $first . '"[^>]*>Everyone</', $html ), "{$l}, the {$which}: Everyone is the tab it opens on" );
		zmh_same( array( '', 'photo', 'sketch', 'video' ), $of( $html, 'type' ), "{$l}, the {$which}: videos have a chip of their own" );
		zmh_same( 'gallery' === $which, false !== strpos( $html, 'id="zml-fs-fbar"' ), "{$l}, the {$which}: the filter row is in the gallery only" );
	}
}
if ( class_exists( 'ZML_Privacy_View' ) && method_exists( 'ZML_Privacy_View', 'on' ) ) {
	$ZMH['pv'] = array( 20 );
	foreach ( $surfaces( 20 ) as $which => $html ) { zmh_ok( 'team' === $of( $html, 'scope' )[0] && array() === array_intersect( array( 'add', 'select' ), $of( $html, 'action' ) ), "a Privacy View account, whatever its role, the {$which}: the team's photos, and nothing that adds or selects" ); }
	$ZMH['pv'] = array();
}

zmh_same( array(), $ZMH['notices'], 'no PHP warning or notice in the whole run' );
zmh_done();
