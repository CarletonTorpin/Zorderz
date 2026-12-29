<?php
/**
 * Media for an account in Privacy View: what it is given, and everything it is refused.
 *
 *   1  closed until an administrator opens it, and closed while the app cannot make the list; then exactly its two apps,
 *      one read and that read's fields are declared to the platform;
 *   2  the lock: every other request of this app ends with the platform's refusal, for the account alone;
 *   3  the list: the team's photos, never a private one and never "all"; its own and shared lists are empty;
 *   4  each photo is built field by field: no title, note, place, name, keyword or file address anywhere in the reply;
 *   5  two filters; a request that carries any other is refused; the place is sealed and never a plain offset;
 *   6  counts are only of drawings the whole team may see;
 *   7  its photo addresses are its own;
 *   8  which photo it may ask a person to show it.
 *
 * The app's filtered list is stood in for here (it has tests of its own): what matters is what this class asks it for
 * and what it does with the answer.
 *
 * Run: php tests/unit/test-media-privacy-view.php
 */
require __DIR__ . '/support/media-3d-site.php';
require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-media-marks.php';

/** The platform's Privacy View, as far as an app asks it: accounts 60 (uses the app) and 61 (does not). */
final class ZDZ_Privacy_View {
	public static function is_on( $uid = null ) { return in_array( null === $uid ? get_current_user_id() : (int) $uid, array( 60, 61 ), true ); }
}

require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-privacy-view.php';
ZML_Privacy_View::boot();

$opt = ZML_Privacy_View::MODE_OPTION;
$as  = static function ( int $uid ): void { $GLOBALS['zdz_test_current_user'] = $uid; };
$declared = static function (): array {
	return array(
		apply_filters( 'zdz_privacy_view_allowed_apps', array( 'charts' ), 60 ),
		apply_filters( 'zdz_privacy_view_allowed_ajax', array( 'one' ) ),
		apply_filters( 'zdz_privacy_view_ajax_keys', array( 'one' => array( 'id' ) ) ),
		apply_filters( 'zdz_privacy_view_page_apps', array() ),
		apply_filters( 'zdz_privacy_view_net_actions', array() ),
	);
};
$nothing = array( array( 'charts' ), array( 'one' ), array( 'one' => array( 'id' ) ), array(), array() );

/* 1 */
$as( 60 );
m3_ok( $nothing === $declared(), '1  off by default: nothing is declared' );
$GLOBALS['zdz_test_options'][ $opt ] = 'look';
m3_ok( ! ZML_Privacy_View::open() && $nothing === $declared(), '1  opened, but the app cannot make the list here: still closed' );

/* the app's list, stood in for: rows newest first, and what it was asked */
const ZML_FEED_TYPES = array( 'photo', 'sketch', 'video', 'image' );
$GLOBALS['m3_rows']  = array();
$GLOBALS['m3_asked'] = array();
function zml_browses_team( int $uid ): bool { return 61 !== $uid; }
function zml_filter_sig( string $scope, string $type, array $f ): string { return md5( $scope . '|' . $type . '|' . json_encode( $f ) ); }
function zml_cursor_seal( int $n, int $viewer, string $sig ): string { return 'sealed_' . $viewer . '_' . $sig . '_' . $n; }
function zml_cursor_open( string $token, int $viewer, string $sig ): int { return preg_match( '/\Asealed_' . $viewer . '_' . $sig . '_(\d+)\z/', $token, $m ) ? (int) $m[1] : -1; }
function zml_day_of( array $m ): string { return substr( (string) ( $m['captured_at'] ?? $m['created_at'] ), 0, 10 ); }
function zml_extract_video_meta( array $m ): array { return (array) json_decode( (string) ( $m['meta_json'] ?? '' ), true ) + array( 'duration_ms' => 0, 'reel_id' => '', 'seq' => 0 ); }
function zml_filtered_page( int $viewer, string $scope, string $type, array $f, int $limit, int $offset ): array {
	$GLOBALS['m3_asked'][] = compact( 'viewer', 'scope', 'type', 'f', 'limit', 'offset' );
	$rows = array_values( array_filter( $GLOBALS['m3_rows'], static function ( $r ) use ( $scope, $type ) {
		return in_array( $r['privacy'], 'team' === $scope ? array( 'team', 'public' ) : array( 'public' ), true ) && ( '' === $type || $type === $r['media_type'] );
	} ) );
	return array( array_slice( $rows, $offset, $limit ), min( $limit, max( 0, count( $rows ) - $offset ) ), count( $rows ) > $offset + $limit );
}
m3_ok( ZML_Privacy_View::open() && array( array( 'charts', 'zdz-media', 'zdz-media-all' ), array( 'one', 'zml_list' ), ZML_Privacy_View::READS + array( 'one' => array( 'id' ) ), array( 'zdz-media-all' ), array( 'zml_list' ) ) === $declared(), '1  opened: its two apps, one read with that read\'s fields, and the page of the gallery', $declared() );
$GLOBALS['zdz_test_options'][ $opt ] = 'everything';
m3_ok( $nothing === $declared(), '1  any other word is off' );
$GLOBALS['zdz_test_options'][ $opt ] = 'look';
foreach ( array( null, 'x', false ) as $odd ) {
	m3_ok( array( 'zml_list' ) === ZML_Privacy_View::allowed_ajax( $odd ), '1  handed nonsense, it still answers with a list' );
}

$screens = preg_replace( '/&nbsp;/', ' ', file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-widget-app.php' ) . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-fullscreen-app.php' ) );
foreach ( apply_filters( 'zdz_privacy_view_app_phrases', array() ) as $phrase ) {
	m3_ok( false !== strpos( $screens, $phrase ), '1  a phrase it says its screens write is on one of them: ' . $phrase );
}

/* 2 */
define( 'DOING_AJAX', true );
$lock = static function ( string $action ) { $_POST = array( 'action' => $action ); return m3_reply( array( 'ZML_Privacy_View', 'guard' ) ); };
$app  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/app.php' );
preg_match_all( "/'wp_ajax_(zml_[a-z0-9_]+)'/", $app, $m );
$all = array_diff( array_unique( $m[1] ), array( 'zml_list' ) );
m3_ok( count( $all ) > 8, '2  (the app\'s own requests, read from its file)', count( $all ) );
foreach ( array_merge( $all, array( 'zml_added_one_day', 'ZML_DELETE', ' zml_delete ', 'zml', 'zml_list_all' ) ) as $a ) {
	$r = $lock( $a );
	m3_ok( $r && ! $r->ok && 403 === $r->status && 'zdz_privacy_view' === ( $r->data['code'] ?? '' ), '2  refused: ' . $a );
}
m3_ok( null === $lock( 'zml_list' ) && null === $lock( 'zcam_save_photo' ) && null === $lock( 'another_app' ), '2  its one read, and other apps\' requests, pass this lock' );
$GLOBALS['zdz_test_options'][ $opt ] = 'off';
$r = $lock( 'zml_list' );
m3_ok( $r && 403 === $r->status, '2  while Media is closed to it, that read is refused too' );
$GLOBALS['zdz_test_options'][ $opt ] = 'look';
$as( 7 );
m3_ok( null === $lock( 'zml_delete' ), '2  a person is not the account: untouched' );
$cfg = array( 'is_admin' => true, 'maxUploadBytes' => 9, 'pageSize' => 40 );
m3_ok( $cfg === ZML_Privacy_View::page_config( $cfg ), '2  and the page is told what it always was' );
$as( 60 );
m3_ok( array( 'is_admin' => false, 'maxUploadBytes' => 0, 'pageSize' => 40, 'pv' => true ) === ZML_Privacy_View::page_config( $cfg ), '2  for the account: no administrator, nothing to upload, in Privacy View', ZML_Privacy_View::page_config( $cfg ) );

/* 3 and 4 */
$row = static function ( int $id, string $privacy, array $more = array() ): array {
	$at = 'https://app.example.com/?zdz_media=' . $id . '&t=token-token-1';
	return $more + array(
		'id' => $id, 'user_id' => 7, 'privacy' => $privacy, 'media_type' => 'photo', 'source_app' => 'zdz-camera', 'title' => 'Secret title', 'description' => 'gate code 1001',
		'filename' => 'IMG_1001.jpg', 'file_url' => $at . '&v=1800000000', 'thumbnail_url' => $at . '&s=thumb&v=1800000000', 'thumbnail_2x_url' => $at . '&s=thumb2',
		'created_at' => '2027-03-10 09:00:00', 'captured_at' => null, 'gps_lat' => '10.25', 'gps_lng' => '20.5', 'meta_json' => '{"tags":["stairs"],"reel_id":"r_secret","provenance":{"device":"Some phone"}}',
	);
};
$GLOBALS['m3_rows'] = array(
	$row( 9, 'team', array( 'captured_at' => '2027-03-09 15:30:00' ) ), $row( 8, 'private' ), $row( 7, 'public', array( 'source_app' => 'another-app' ) ),
	$row( 6, 'team', array( 'media_type' => 'video', 'meta_json' => '{"duration_ms":12400,"reel_id":"r_secret","seq":2}' ) ), $row( 5, 'team', array( 'media_type' => 'estimate_photo' ) ),
);
$list = static function ( array $post = array() ) { $GLOBALS['m3_asked'] = array(); $_POST = $post; return m3_reply( array( 'ZML_Privacy_View', 'list_for_account' ) ); };
$ids  = static function ( $r ) { return array_column( $r->data['items'], 'id' ); };

$r = $list();
m3_ok( $r->ok && array( 9, 7, 6 ) === $ids( $r ), '3  the team\'s photos: no private one, and not an estimate\'s sheet even if the read returned one', $ids( $r ) );
foreach ( array( 'all', 'public', 'team', 'admin', '' ) as $scope ) {
	m3_ok( array( 9, 7, 6 ) === $ids( $list( array( 'scope' => $scope ) ) ) && 'team' === $GLOBALS['m3_asked'][0]['scope'], '3  the same whatever list it asks for: ' . $scope );
}
foreach ( array( 'mine', 'shared' ) as $scope ) {
	$x = $list( array( 'scope' => $scope ) );
	m3_ok( $x->ok && array() === $x->data['items'] && $scope === $x->data['scope'] && false === $x->data['has_more'] && ! $GLOBALS['m3_asked'], '3  nothing of its own: ' . $scope );
}
$as( 61 );
m3_ok( array( 7 ) === $ids( $list() ) && 'public' === $GLOBALS['m3_asked'][0]['scope'], '3  an account that does not use the app: public photos only' );
$as( 60 );
m3_ok( array( 'team_layers' => true, 'feed_only' => true ) === ( $list() ? $GLOBALS['m3_asked'][0]['f'] : null ), '3  the read is told to count only the team\'s drawings and to list only what a feed shows' );

$it = $r->data['items'][0];
m3_ok( array( 'id', 'title', 'note', 'media_type', 'source_app', 'thumbnail_url', 'thumbnail_2x_url', 'file_url', 'privacy', 'created_at', 'captured_at', 'day', 'gps_lat', 'gps_lng', 'is_owner', 'uploader_initials',
	'owner_initials', 'can_move', 'owner_id', 'can_delete', 'tags', 'can_tag', 'can_share', 'can_rotate', 'marks_n', 'notes_n', 'can_mark', 'is_video', 'duration_ms', 'reel_id', 'seq', 'pv' ) === array_keys( $it ), '4  exactly these fields', array_keys( $it ) );
m3_ok( array( '2027-03-10 09:00:00', '2027-03-09 15:30:00', '2027-03-09', 'zdz-camera' ) === array( $it['created_at'], $it['captured_at'], $it['day'], $it['source_app'] ), '4  its dates and where it came from' );
m3_ok( '' === $r->data['items'][1]['source_app'], '4  a source that is neither of the two words is not sent' );
m3_ok( true === $r->data['items'][2]['is_video'] && 12400 === $r->data['items'][2]['duration_ms'] && 2 === $r->data['items'][2]['seq'], '4  a clip\'s length' );
$text = json_encode( $list( array( 'facets' => '1' ) )->data );
foreach ( array( 'Secret', '1001.jpg', 'gate', '10.25', '20.5', 'stairs', 'r_secret', 'phone', '&v=', 'another-app', '"user_id"', 'wp-content' ) as $secret ) {
	m3_ok( false === strpos( $text, $secret ), '4  nowhere in the reply: ' . $secret );
}
foreach ( $r->data['items'] as $x ) {
	$flags = array_filter( $x, static function ( $v, $k ) { return ( 0 === strpos( $k, 'can_' ) || 'is_owner' === $k ) && false !== $v; }, ARRAY_FILTER_USE_BOTH );
	m3_ok( ! $flags, '4  it may do nothing to photo ' . $x['id'], $flags );
}
m3_ok( null === ZML_Privacy_View::shape( $row( 8, 'private' ), array( 0, 0 ) ) && null === ZML_Privacy_View::shape( $row( 9, 'team' ), array( 0, 0 ), 'public' ) && null === ZML_Privacy_View::shape( $row( 0, 'team' ), array( 0, 0 ) ), '4  a row the scope does not show is not shaped at all' );

/* 5 */
$x = $list( array( 'facets' => '1', 'notes' => '1', 'when' => 'today', 'media_type' => 'video' ) );
m3_ok( array( 6 ) === $ids( $x ) && true === $x->data['filtered'] && array( 'people' => array(), 'tags' => array() ) === $x->data['facets'], '5  Notes, a day and a kind; no person and no keyword is offered' );
m3_ok( array( 'notes' => true, 'when' => 'today', 'team_layers' => true, 'feed_only' => true ) === $GLOBALS['m3_asked'][0]['f'], '5  and the read is asked for just that', $GLOBALS['m3_asked'][0]['f'] );
$list( array( 'when' => 'last year', 'notes' => '0', 'media_type' => 'estimate_photo', 'team_layers' => '0', 'feed_only' => '0' ) );
m3_ok( array( 'team_layers' => true, 'feed_only' => true ) === $GLOBALS['m3_asked'][0]['f'] && '' === $GLOBALS['m3_asked'][0]['type'], '5  a day that is no day, or a kind that is no kind, narrows and widens nothing' );
foreach ( ZML_Privacy_View::CLOSED as $k ) {
	foreach ( array( 'x', '' ) as $v ) {
		$x = $list( array( $k => $v ) );
		m3_ok( $x && ! $x->ok && 403 === $x->status && ! $GLOBALS['m3_asked'], '5  refused, whatever it holds: ' . $k );
	}
}
$many = array();
for ( $i = 200; $i > 100; $i-- ) {
	$many[] = $row( $i, 'team' );
}
$GLOBALS['m3_rows'] = $many;
$p1 = $list();
m3_ok( 40 === count( $ids( $p1 ) ) && true === $p1->data['has_more'] && 0 === $p1->data['offset'], '5  a page of 40, and no row number' );
m3_ok( $ids( $p1 ) === $ids( $list( array( 'offset' => '40' ) ) ), '5  a plain offset is not read' );
$p2 = $list( array( 'cursor' => $p1->data['cursor'] ) );
$p3 = $list( array( 'cursor' => $p2->data['cursor'] ) );
m3_ok( 100 === count( array_unique( array_merge( $ids( $p1 ), $ids( $p2 ), $ids( $p3 ) ) ) ) && false === $p3->data['has_more'], '5  page after page, each photo once' );
$over = static function ( $r ) { return $r->ok && array() === $r->data['items'] && false === $r->data['has_more']; };
m3_ok( $over( $list( array( 'cursor' => $p1->data['cursor'], 'notes' => '1' ) ) ) && $over( $list( array( 'cursor' => $p1->data['cursor'], 'limit' => '12' ) ) ) && $over( $list( array( 'cursor' => '40' ) ) ), '5  a place from another list, or none at all: the list ends' );
foreach ( array( '12' => 12, '1' => 40, '39' => 40, '500' => 40, 'x' => 40, '-1' => 40 ) as $limit => $n ) {
	m3_ok( $n === count( $ids( $list( array( 'limit' => (string) $limit ) ) ) ), '5  a page is 40, or the home card\'s 12: ' . $limit );
}
$odd = $list( array( 'scope' => array( 'mine' ), 'notes' => array( '1' ), 'when' => array( 'today' ), 'cursor' => array( 'x' ), 'limit' => array( '12' ), 'media_type' => array( 'video' ) ) );
m3_ok( 40 === count( $ids( $odd ) ) && false === $odd->data['filtered'], '5  a field sent as a list is no field' );

/* 6 */
$drawing = static function ( int $uid, string $share, array $notes ) {
	$s = array();
	foreach ( $notes as $i => $n ) {
		$s[] = array( 'id' => 's' . $uid . $i, 'c' => 'r', 's' => 2, 'p' => array( 1, 1, 9, 9 ), 'k' => 'l' ) + ( '' !== $n ? array( 'n' => $n ) : array() );
	}
	return array( 'uid' => $uid, 'rev' => 1, 'at' => '2027-03-09 10:00:00', 'share' => $share, 'people' => 'people' === $share ? array( 60 ) : array(), 'strokes' => $s );
};
$doc = json_encode( array( 'v' => 2, 'layers' => array( $drawing( 7, 'team', array( 'the handle', '' ) ), $drawing( 8, 'private', array( 'mine' ) ), $drawing( 9, 'people', array( 'look' ) ), $drawing( 60, 'private', array( 'kept' ) ), $drawing( 10, 'team', array() ) ) ) );
m3_ok( array( 1, 1 ) === ZML_Privacy_View::team_counts( $doc ), '6  one drawing and one note: not one kept by its maker, shown to chosen people, or emptied', ZML_Privacy_View::team_counts( $doc ) );
foreach ( array( null, '', '{not json', '[]', '{"v":1,"by":9}', '{"strokes":[{"id":"a","c":"r","s":2,"p":[1,1,9,9]}],"by":8}' ) as $raw ) {
	m3_ok( array( 0, 0 ) === ZML_Privacy_View::team_counts( $raw ), '6  nothing drawn', $raw );
}

/* 7 */
$ok  = 'https://app.example.com/?zdz_media=41&t=abcdefgh12';
$own = 'https://app.example.com/?zdz_media=041&t=abcdefgh12';
foreach ( array( $ok => $own, $ok . '&v=1800000000' => $own, $ok . '&s=thumb&v=1' => $own . '&s=thumb', $ok . '&s=thumb2' => $own . '&s=thumb2', $ok . '&s=full' => $own, $own => $own, '/?zdz_media=41&t=abcdefgh12' => '/?zdz_media=041&t=abcdefgh12', 'https://app.example.com:8443/site/?zdz_media=41&t=abcdefgh12' => 'https://app.example.com:8443/site/?zdz_media=041&t=abcdefgh12' ) as $in => $out ) {
	m3_ok( $out === ZML_Privacy_View::gated( $in ), '7  ' . $in, ZML_Privacy_View::gated( $in ) );
}
foreach ( array( '', 'https://app.example.com/wp-content/uploads/a.jpg', '/wp-content/uploads/a.jpg?zdz_media=1&t=abcdefgh12', 'https://app.example.com/uploads/?zdz_media=1&t=abcdefgh12', 'https://app.example.com/a.jpg?zdz_media=1&t=abcdefgh12', 'https://app.example.com/?zdz_media=1',
	'https://app.example.com/?zdz_media=1&t=ab', 'https://app.example.com/?zdz_media=1x&t=abcdefgh12', 'https://app.example.com/?zdz_media=0&t=abcdefgh12', 'https://app.example.com/?zdz_media[]=1&t=abcdefgh12', 'https://app.example.com/?zdz_media=1&t=abcdefgh12&download=1', 'https://app.example.com/?zdz_media=1&t=abcdefgh%22x', 'javascript://app.example.com/?zdz_media=1&t=abcdefgh12' ) as $in ) {
	m3_ok( '' === ZML_Privacy_View::gated( $in ), '7  not an address of the photo server: ' . $in, ZML_Privacy_View::gated( $in ) );
}

/* 8 */
$ask = static function ( array $row, int $account = 60, $ok = false ) { return apply_filters( 'zdz_privacy_view_askable', $ok, $row, $account ); };
m3_ok( $ask( $row( 9, 'team' ) ) && $ask( $row( 7, 'public' ) ) && $ask( $row( 7, 'public' ), 61 ), '8  a picture its own list shows it' );
m3_ok( ! $ask( $row( 8, 'private' ) ) && ! $ask( $row( 9, 'team' ), 61 ) && ! $ask( $row( 9, 'team', array( 'media_type' => 'video' ) ) ) && ! $ask( $row( 9, 'team', array( 'media_type' => 'estimate_photo' ) ) ) && ! $ask( $row( 0, 'team' ) ) && ! $ask( array() ), '8  never a private one, one its list leaves out, a clip, a sheet, or no photo' );
m3_ok( ! $ask( $row( 9, 'team' ), 7 ) && ! $ask( $row( 9, 'team' ), 0 ), '8  only for an account in Privacy View' );
m3_ok( $ask( $row( 8, 'private' ), 60, true ) && ! $ask( $row( 8, 'private' ), 60, 'yes' ), '8  another app\'s yes stands, and only a real yes is one' );
$GLOBALS['zdz_test_options'][ $opt ] = 'off';
m3_ok( ! $ask( $row( 9, 'team' ) ), '8  nothing while Media is closed to it' );
$r = $list();
m3_ok( $r && ! $r->ok && 403 === $r->status, '8  and the list itself is refused' );
/* the settings row */
foreach ( array( 'look' => 'look', 'off' => 'off', 'anything' => 'off' ) as $kept => $shown ) {
	$GLOBALS['zdz_test_options'][ ZML_Privacy_View::MODE_OPTION ] = $kept;
	ob_start();
	ZML_Privacy_View::row();
	$html = (string) ob_get_clean();
	m3_ok( 1 === substr_count( $html, ' selected=' ) && preg_match( '/value="' . $shown . '"\s+selected/', $html ), 'the settings row: "' . $kept . '" shows as ' . $shown );
}
m3_done();
