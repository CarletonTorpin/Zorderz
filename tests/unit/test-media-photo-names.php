<?php
/**
 * Names for the photos that are in Media already (ZML_Photo_Names), against a database: the list as a CSV, the names put on
 * and taken off again, a person's word that stands above a list, photos the reader never read, the list cut down to a kind,
 * and the readings that say a kind by its name.
 *
 * Run: php tests/unit/test-media-photo-names.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/media-harness.php';

global $wpdb;
const ALEX = 7, BOSS = 1;
$ZMH = &$GLOBALS['ZMH'];
$ZMH['roles'] = array( BOSS => array( 'administrator' ), ALEX => array( 'zdz_tech' ) );
$ZMH['names'] = array( BOSS => 'Morgan Sample', ALEX => 'Alex Sample' );
$ZMH['uid']   = BOSS;
$now = strtotime( '2026-12-16 18:00:00 UTC' );
ZML_See::$now = $now;
$ZMH['clock'] = $now;
final class ZCH_See { const KINDS = array( 'sign', 'trailer', 'paper', 'product' ); }

$LOOK = array(
	'label' => 'Planters', 'tag' => 'planter', 'none' => 'No planter', 'about' => 'planters on porches and steps',
	'kinds' => array( array( 'key' => 'porch', 'label' => 'Porch planter' ), array( 'key' => 'step', 'label' => 'Step planter' ), array( 'key' => 'top_rail', 'label' => 'Railing planter' ) ),
	'questions' => array(
		array( 'key' => 'fitted', 'label' => 'Fitted', 'options' => array( array( 'key' => 'yes', 'label' => 'Fitted', 'draft' => 'looks fitted', 'tag' => 'fitted' ), array( 'key' => 'no', 'label' => 'Not fitted', 'tag' => 'not-fitted' ) ) ),
		array( 'key' => 'folds', 'label' => 'Folds', 'person' => false, 'options' => array( array( 'key' => 'folds' ) ) ),
	),
);
$OTHER = array( 'what' => 'none_of_these', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' );
$ZMH['options']['zml_see_uses'] = array( 'product' => 'watch' );

$wpdb->pdo->query( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_date TEXT )' );
$wpdb->pdo->query( 'CREATE TABLE wp_postmeta ( post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
$HELD = array();   // the database's named locks, by whoever holds them
$wpdb->pdo->sqliteCreateFunction( 'GET_LOCK', static function ( $n, $s ) { if ( isset( $GLOBALS['HELD'][ $n ] ) ) { return 0; } $GLOBALS['HELD'][ $n ] = 'me'; return 1; } );
$wpdb->pdo->sqliteCreateFunction( 'RELEASE_LOCK', static function ( $n ) { unset( $GLOBALS['HELD'][ $n ] ); return 1; } );

$look = static function ( $on = true ) use ( $LOOK ) { if ( $on ) { $GLOBALS['ZMH']['options']['zml_photo_look'] = $LOOK; } else { unset( $GLOBALS['ZMH']['options']['zml_photo_look'] ); } };
$look();
ZML_See::ensure_table();
$row  = static function ( int $att ) use ( $wpdb ) { return $wpdb->pdo->query( 'SELECT * FROM wp_zml_see WHERE media_id = ' . $att )->fetch( PDO::FETCH_ASSOC ) ?: null; };
$lab  = static function ( int $att ) use ( $row ) { return json_decode( (string) ( $row( $att )['product_label'] ?? '' ), true ); };
$tags = static function ( int $att ) use ( $wpdb ) { return json_decode( (string) $wpdb->pdo->query( 'SELECT meta_json FROM wp_zdz_user_media WHERE wp_attachment_id = ' . $att )->fetchColumn(), true )['tags'] ?? array(); };
/** A photo in Media under this path. */
$photo = static function ( int $att, string $rel, string $day = '2026-03-05 10:00:00', array $tags = array() ) use ( $wpdb ) {
	zmh_row( $att + 1000, ALEX, 'team', $day, array( 'wp_attachment_id' => $att, 'meta_json' => $tags ? json_encode( array( 'tags' => $tags ) ) : '' ) );
	$wpdb->insert( 'wp_posts', array( 'ID' => $att, 'post_date' => $day ) );
	$wpdb->insert( 'wp_postmeta', array( 'post_id' => $att, 'meta_key' => '_wp_attached_file', 'meta_value' => $rel ) );
	$GLOBALS['ZMH']['post_meta'][ $att ]['_wp_attached_file'] = $rel;
};
/** Its reading. $form: the look's draft, '' for none asked, null for asked and not had. */
$reading = static function ( int $att, $form, string $label = 'other', string $ver = 'look1+768+aa', string $at = '2026-12-10 10:05:00' ) use ( $wpdb ) {
	$wpdb->insert( 'wp_zml_see', array( 'media_id' => $att, 'user_id' => ALEX, 'source' => 'camera', 'queued_at' => $at, 'state' => 'read', 'label' => $label, 'read_at' => $at, 'product' => '' === $form ? null : json_encode( ZML_Product_Look::from_answer( array( 'product' => $form, 'product_why' => null === $form ? 'busy' : 'read', 'product_ver' => $ver ) ) ) ) );
};
$draft = static function ( string $kind, int $n = 1 ) { return array( 'main_kind' => $kind, 'kinds_seen' => array(), 'count' => $n, 'fitted' => 'yes', 'folds' => 'folds' ); };
$fresh = static function () use ( $wpdb ) { foreach ( array( 'wp_zml_see', 'wp_zdz_user_media', 'wp_posts', 'wp_postmeta' ) as $t ) { $wpdb->pdo->query( "DELETE FROM {$t}" ); } unset( $GLOBALS['ZMH']['options']['zml_photo_names'], $GLOBALS['ZMH']['post_meta'] ); };
$post  = static function ( string $do, $nonce = 'nonce-zml_photo_names' ) { return ZML_See::handle_post( array( 'zml_names' => $do, '_zml_names' => $nonce ) ); };
$press = static function ( int $att, string $do, array $f = array() ) use ( $row ) { return ZML_See::handle_post( array( 'zml_look' => 1, '_zml_look' => 'nonce-zml_look_label', 'row' => (string) $row( $att )['id'], 'look_do' => $do ) + $f ); };
$words = static function ( string $html ) { return html_entity_decode( (string) preg_replace( '/\s+/', ' ', strip_tags( $html ) ), ENT_QUOTES ); };

// ------------------------------------------------------------------------------------------------ the list as a CSV
$fp  = substr( sha1( '2026/03/a.jpg' ), 0, 12 );
$csv = static function ( string $text, string $until = '2026-06-30' ) { return ZML_Photo_Names::from_csv( $text, $until ); };
$g   = $csv( "photo,kind,count,also,Fitted\n2026/03/a.jpg,porch,2,step;Railing planter,yes\n" );
zmh_same( array( 'until' => '2026-06-30 23:59:59', 'photos' => array( '{"main_kind":"porch","count":2,"answers":{"fitted":"yes"},"kinds_also":["step","top_rail"]}' => $fp ) ), $g['list'], 'a photo by its path: only the fingerprint is kept' );
zmh_ok( false === strpos( json_encode( $g ), 'a.jpg' ), '... and the path nowhere' );
foreach ( array( 'its fingerprint' => $fp, 'the whole SHA-1' => sha1( '2026/03/a.jpg' ), 'an address' => 'https://example.com/wp-content/uploads/2026/03/a.jpg', 'an address of a site of many' => 'https://example.com/wp-content/uploads/sites/3/2026/03/a.jpg', 'a path from another computer' => '\\2026\\03\\a.jpg' ) as $what => $p ) {
	zmh_same( $fp, ZML_Photo_Names::photo_key( $p ), $what );
}
foreach ( array( '', 'porch', '2026/03/', "a\n.jpg", 'https://example.com/' ) as $p ) { zmh_same( '', ZML_Photo_Names::photo_key( $p ), 'not a photo: ' . json_encode( $p ) ); }
$g = $csv( "\xEF\xBB\xBFkind;File\r\nStep Planter;2026/03/a.jpg\r\n\r\nno planter;2026/03/b.jpg\r\n" );
zmh_same( array( '{"main_kind":"step"}', '{"main_kind":"none"}' ), array_keys( $g['list']['photos'] ), 'semicolons, a byte order mark, the columns in another order, a kind by its label; of what has no column nothing is said' );
$g = $csv( "photo,kind,count,also,fitted\n2026/03/a.jpg,fountain,,,\nporch,porch,,,\n2026/03/b.jpg,porch,21,,\n2026/03/c.jpg,porch,,fountain,\n2026/03/d.jpg,porch,,,maybe\n2026/03/e.jpg,porch,,,\n2026/03/e.jpg,step,,,\n" );
zmh_same( array( 'Line 2', 'Line 3', 'Line 4', 'Line 5', 'Line 6', 'Line 8' ), array_column( $g['bad'], 0 ), 'what cannot be used is left out, and it is said where it stands' );
zmh_same( 'There is no kind called "fountain".', $g['bad'][0][1], '... and why' );
zmh_same( 1, count( $g['list']['photos'] ), 'the rest is taken' );
foreach ( array( 'nothing' => '', 'no header' => "2026/03/a.jpg,porch\n", 'no kind column' => "photo,what\n2026/03/a.jpg,porch\n", 'no line that can be used' => "photo,kind\n2026/03/a.jpg,fountain\n", 'another alphabet' => "photo,kind\n\xE9.jpg,porch\n" ) as $what => $t ) {
	$g = $csv( $t );
	zmh_ok( null === $g['list'] && '' !== $g['error'], $what . ': no list, and the page says why', $g );
}

// ------------------------------------------------------------------------------------------------ on, and off again
$fresh();
$photo( 1, '2026/03/never-read.jpg' );
$photo( 2, '2026/03/read.jpg' );                 $reading( 2, $draft( 'step' ) );
$photo( 3, '2026/03/labelled.jpg' );             $reading( 3, $draft( 'porch' ) );
$photo( 4, '2026/03/cleared.jpg' );              $reading( 4, $draft( 'porch' ) );
$photo( 5, '2026/03/none-drafted.jpg' );         $reading( 5, $draft( 'porch' ) );
$photo( 6, '2026/03/none-not-drafted.jpg' );     $reading( 6, $draft( 'none', 0 ) );
$photo( 7, '2026/03/none-never-read.jpg' );
$photo( 8, '2026/08/later.jpg', '2026-08-01 10:00:00' );
$photo( 9, '2026/03/not-listed.jpg' );
$photo( 10, '2026/03/tagged-scaled.jpg', '2026-03-05 10:00:00', array( 'planter', 'my own' ) );
$photo( 11, '2026/03/before-the-look.jpg' );     $reading( 11, '' );
$press( 3, 'save', array( 'main_kind' => 'step', 'count' => '1', 'q' => array( 'fitted' => 'no' ) ) );
ZML_Photo_Names::take( "photo,kind,fitted\n2026/03/cleared.jpg,step,\n", '2026-06-30' );
$press( 4, 'right' );
$press( 4, 'clear' );
zmh_same( '{"how":"cleared"}', $row( 4 )['product_label'], 'a person took the name off a photo a list knows: that is remembered' );
$LIST = "photo,kind,fitted\n2026/03/never-read.jpg,porch,yes\n2026/03/read.jpg,porch,\n2026/03/labelled.jpg,porch,\n2026/03/cleared.jpg,porch,\n2026/03/none-drafted.jpg,none,\n2026/03/none-not-drafted.jpg,none,\n2026/03/none-never-read.jpg,none,\n2026/08/later.jpg,porch,\n2026/03/tagged.jpg,porch,yes\n2026/03/before-the-look.jpg,top_rail,\n";
$before = array( $wpdb->get_results( 'SELECT * FROM wp_zml_see ORDER BY id' ), $wpdb->get_results( 'SELECT id, meta_json FROM wp_zdz_user_media ORDER BY id' ) );
ZML_Photo_Names::take( $LIST, '2026-06-30' );
zmh_ok( false === strpos( json_encode( $ZMH['options']['zml_photo_names'] ), '.jpg' ), 'what is kept names no file' );
zmh_same( $before[0], $wpdb->get_results( 'SELECT * FROM wp_zml_see ORDER BY id' ), 'taking a list changes no photo' );
$todo = array_column( ZML_Photo_Names::to_name(), 'att' );
zmh_same( array( 1, 2, 5, 10, 11 ), $todo, 'who waits: not one a person labelled or cleared, not one added after the list, not one without a planter that nobody said had one' );
$h = ZML_See::render();
zmh_ok( false !== strpos( $h, '5 photos in Media can get their name from your list now.' ) && false !== strpos( $words( $h ), 'Photos in Media waiting for their name: 5. Put the names on' ) && false === strpos( $h, 'Take those names off again' ), 'the page says how many before anything is pressed: ' . substr( $words( $h ), (int) strpos( $words( $h ), 'Names for the' ), 700 ) );
foreach ( array( '' , 'nonce-zml_look_label', array( 'x' ) ) as $n ) { zmh_same( 'refused', $post( 'put', $n ), 'its own nonce' ); }
$ZMH['uid'] = ALEX;
zmh_same( 'refused', $post( 'put' ), 'and an administrator' );
$ZMH['uid'] = BOSS;
zmh_same( 'refused', $post( 'everything' ), 'a press nobody knows' );
zmh_same( 5, count( ZML_Photo_Names::to_name() ), 'none of that named anything' );
zmh_same( 'names', $post( 'put' ), 'the press' );
zmh_same( array( 'did' => 'put', 'named' => 5, 'left' => 0, 'failed' => false ), ZML_Photo_Names::$did, '... names them' );
$r = $row( 1 );
zmh_ok( 'named' === $r['state'] && '0' === (string) $r['user_id'] && null === $r['product'] && null === $r['read_at'] && '' === (string) $r['label'], 'a photo never read gets a row with no reading in it and nobody on it', $r );
zmh_same( array( 'main_kind' => 'porch', 'count' => 0, 'answers' => array( 'fitted' => 'yes' ), 'kinds_also' => array(), 'how' => 'list', 'tags' => array( 'planter', 'planter-porch', 'planter-fitted' ) ), $lab( 1 ), 'its label' );
zmh_same( array( 'planter', 'planter-porch', 'planter-fitted' ), $tags( 1 ), '... and its tags' );
zmh_same( array( 'porch', array( 'planter', 'planter-porch' ), $draft( 'step' ) ), array( $lab( 2 )['main_kind'], $tags( 2 ), json_decode( $row( 2 )['product'], true )['form'] ), 'one that was read: the reading and its draft stay' );
zmh_same( array( 'step', 'changed' ), array( $lab( 3 )['main_kind'], $lab( 3 )['how'] ), "a person's label is not touched" );
zmh_same( array( 'how' => 'cleared' ), $lab( 4 ), 'nor is a name put back that a person took off' );
zmh_same( array( 'none', array() ), array( $lab( 5 )['main_kind'], $tags( 5 ) ), 'none in the photo, where the draft said otherwise: a label and no tags' );
zmh_ok( null === $lab( 6 ) && null === $row( 7 ) && null === $row( 8 ) && null === $row( 9 ), 'nothing on the others' );
zmh_same( array( array( 'planter', 'my own', 'planter-porch', 'planter-fitted' ), array( 'planter-porch', 'planter-fitted' ) ), array( $tags( 10 ), $lab( 10 )['tags'] ), 'a file WordPress made smaller is found by its first name; a tag the photo had is not claimed' );
zmh_same( 'top_rail', $lab( 11 )['main_kind'], 'a reading from before the look was on' );
$post( 'put' );
zmh_same( 0, ZML_Photo_Names::$did['named'], 'pressed again: nothing' );
zmh_same( array( 0, 6, 0 ), array( ZML_See::pass()['read'], (int) array_sum( ZML_See::states() ), ZML_See::states()['queued'] ), 'nothing reads or counts a row that only holds a name' );
zmh_ok( ! ZML_See::mark( (int) $row( 1 )['id'], 'right' ), '... nor marks it' );

$post( 'off' );
zmh_same( array( 'did' => 'off', 'named' => 5, 'left' => 0, 'failed' => false ), ZML_Photo_Names::$did, 'off again' );
zmh_same( $before[0], $wpdb->get_results( 'SELECT * FROM wp_zml_see ORDER BY id' ), 'the readings are as they were, row by row' );
zmh_same( array_map( static function ( $r ) { return json_decode( (string) $r['meta_json'], true )['tags'] ?? array(); }, $before[1] ), array_map( static function ( $r ) { return json_decode( (string) $r['meta_json'], true )['tags'] ?? array(); }, $wpdb->get_results( 'SELECT id, meta_json FROM wp_zdz_user_media ORDER BY id' ) ), 'and so are the photos\' tags' );

// ------------------------------------------------------------------------------------------------ a person's word
$post( 'put' );
zmh_same( 'look_saved', $press( 1, 'save', array( 'main_kind' => 'step', 'count' => '1', 'q' => array( 'fitted' => 'not_sure' ) ) ), 'a name of the list is set right on a photo nobody read' );
zmh_same( array( 'step', 'changed', array( 'planter', 'planter-step' ) ), array( $lab( 1 )['main_kind'], $lab( 1 )['how'], $tags( 1 ) ), "... and is a person's label now" );
zmh_same( 'look_cleared', $press( 2, 'clear' ), 'and another is taken off' );
$post( 'off' );
zmh_same( array( 'step', array( 'how' => 'cleared' ) ), array( $lab( 1 )['main_kind'], $lab( 2 ) ), 'taking the names off leaves both as the person left them' );
$post( 'put' );
zmh_same( array( 'step', array( 'how' => 'cleared' ), array() ), array( $lab( 1 )['main_kind'], $lab( 2 ), $tags( 2 ) ), 'putting them on again too' );
ZML_Photo_Names::take( $LIST, '2026-06-30' );
$post( 'put' );
zmh_same( array( 'step', array( 'how' => 'cleared' ) ), array( $lab( 1 )['main_kind'], $lab( 2 ) ), 'and so does the same list brought again' );
ZML_Photo_Names::take( $LIST, '2026-06-30' );
$wpdb->pdo->query( 'DELETE FROM wp_zml_see WHERE media_id = 1' );   // what the 13 months do
zmh_ok( in_array( 1, array_column( ZML_Photo_Names::to_name(), 'att' ), true ), 'a photo with no word on it waits for its name' );
$post( 'put' );
$press( 1, 'clear' );
$wpdb->pdo->query( 'DELETE FROM wp_zml_see WHERE media_id = 1' );
zmh_ok( ! in_array( 1, array_column( ZML_Photo_Names::to_name(), 'att' ), true ), "a person's word took it off the list, so it does not come back when their word is 13 months old" );

// ------------------------------------------------------------------------------------------------ cut short, locked, failing
$fresh();
foreach ( range( 1, 6 ) as $i ) { $photo( $i, "2026/03/p{$i}.jpg" ); }
ZML_Photo_Names::take( "photo,kind\n" . implode( "\n", array_map( static function ( $i ) { return "2026/03/p{$i}.jpg,porch"; }, range( 1, 6 ) ) ), '2026-06-30' );
$r = ZML_Photo_Names::put( BOSS, -1.0 );
zmh_same( array( 1, 5 ), array( $r['named'], $r['left'] ), 'out of time: the rest waits for the next press' );
$HELD = array( 'wp_zml_photo_names_' . substr( md5( defined( 'DB_NAME' ) ? DB_NAME : '' ), 0, 8 ) => 'another' );
zmh_same( array( 'busy', 'busy' ), array( ZML_Photo_Names::put( BOSS )['did'], ZML_Photo_Names::off( BOSS )['did'] ), 'another press is at it' );
$HELD = array();
$wpdb->pdo->query( "CREATE TRIGGER stop BEFORE UPDATE ON wp_zdz_user_media BEGIN SELECT RAISE( ABORT, 'no' ); END" );
$r = ZML_Photo_Names::put( BOSS );
zmh_same( array( 0, 5, true, null ), array( $r['named'], $r['left'], $r['failed'], $lab( 2 )['tags'] ), 'photos that cannot be tagged: it stops after three, and their names are not finished' );
$wpdb->pdo->query( 'DROP TRIGGER stop' );
ZDZ_User_Media::apply_tags( ZML_See::media_row( 2 ), array( 'planter', 'planter-porch' ), array(), BOSS );   // a run that died after the tags and before it wrote them down
$r = ZML_Photo_Names::put( BOSS );
zmh_same( array( 5, 0, array( 'planter', 'planter-porch' ) ), array( $r['named'], $r['left'], $lab( 2 )['tags'] ), 'the next press finishes them, and claims what the run before it had put on' );
ZML_Photo_Names::off( BOSS );
zmh_same( array( array(), 0 ), array( $tags( 2 ), (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zml_see' ) ), 'so all of it comes off' );
$photo( 20, '2026/03/p20.jpg' );
ZML_Photo_Names::take( "photo,kind\n2026/03/p20.jpg,porch\n", '2026-06-30' );
$reading( 20, $draft( 'step' ) );   // read, and labelled by a person, after the press had made up its mind
$press( 20, 'right' );
zmh_same( 'right', $lab( 20 )['how'], "a person's Save during the press" );
ZML_Photo_Names::take( "photo,kind\n2026/03/p20.jpg,porch\n", '2026-06-30' );
ZML_Photo_Names::put( BOSS );
zmh_same( array( 'step', 'right' ), array( $lab( 20 )['main_kind'], $lab( 20 )['how'] ), '... stands' );

// A run that died, on a photo that had one of the tags itself: that one stays, whichever way the name goes.
foreach ( array( 'the names are finished and taken off', 'they are taken off at once', 'a person clears the name' ) as $k => $what ) {
	$fresh();
	$photo( 1, '2026/03/p1.jpg', '2026-03-05 10:00:00', array( 'Planter', 'my own' ) );
	ZML_Photo_Names::take( "photo,kind\n2026/03/p1.jpg,porch\n", '2026-06-30' );
	$wpdb->pdo->query( "CREATE TRIGGER stop BEFORE UPDATE ON wp_zdz_user_media BEGIN SELECT RAISE( ABORT, 'no' ); END" );
	ZML_Photo_Names::put( BOSS );
	$wpdb->pdo->query( 'DROP TRIGGER stop' );
	ZDZ_User_Media::apply_tags( ZML_See::media_row( 1 ), array( 'planter-porch' ), array(), BOSS );
	if ( 0 === $k ) {
		ZML_Photo_Names::put( BOSS );
		zmh_same( array( array( 'planter-porch' ), false ), array( $lab( 1 )['tags'], isset( $lab( 1 )['own'] ) ), 'finished: only what the run put on is claimed' );
	}
	2 === $k ? $press( 1, 'clear' ) : ZML_Photo_Names::off( BOSS );
	zmh_same( array( 'Planter', 'my own' ), $tags( 1 ), "$what: the photo's own tags stay" );
}
// A person's word while the tags go on.
$fresh();
$photo( 1, '2026/03/p1.jpg' );
$reading( 1, $draft( 'step' ) );
ZML_Photo_Names::take( "photo,kind\n2026/03/p1.jpg,porch\n", '2026-06-30' );
$theirs = '{"main_kind":"step","count":1,"answers":{"fitted":"not_sure"},"kinds_also":[],"how":"changed","tags":["planter","planter-step"]}';
$wpdb->pdo->query( "CREATE TRIGGER word AFTER UPDATE ON wp_zdz_user_media WHEN NEW.meta_json LIKE '%planter-porch%' BEGIN UPDATE wp_zml_see SET product_label = '{$theirs}' WHERE media_id = 1; END" );
ZML_Photo_Names::put( BOSS );
$wpdb->pdo->query( 'DROP TRIGGER word' );
zmh_same( array( json_decode( $theirs, true ), array( 'planter' ) ), array( $lab( 1 ), $tags( 1 ) ), 'it stands, and the tags it does not ask for go again' );
// The same on a photo whose name was left unfinished.
$fresh();
$photo( 1, '2026/03/p1.jpg' );
$photo( 2, '2026/03/p2.jpg' );
ZML_Photo_Names::take( "photo,kind\n2026/03/p1.jpg,porch\n2026/03/p2.jpg,porch\n", '2026-06-30' );
$wpdb->pdo->query( "CREATE TRIGGER stop BEFORE UPDATE ON wp_zdz_user_media BEGIN SELECT RAISE( ABORT, 'no' ); END" );
ZML_Photo_Names::put( BOSS );
$wpdb->pdo->query( 'DROP TRIGGER stop' );
$wpdb->pdo->query( "CREATE TRIGGER word AFTER UPDATE ON wp_zdz_user_media WHEN NEW.wp_attachment_id = 1 BEGIN UPDATE wp_zml_see SET product_label = '{$theirs}' WHERE media_id = 2; END" );
$r = ZML_Photo_Names::put( BOSS );
$wpdb->pdo->query( 'DROP TRIGGER word' );
zmh_same( array( 1, 'step', array() ), array( $r['named'], $lab( 2 )['main_kind'], $tags( 2 ) ), 'an unfinished name that a person set right meanwhile gets no tag of the list' );

// ------------------------------------------------------------------------------------------------ a named photo is read after all
$fresh();
$photo( 1, '2026/03/p1.jpg' );
ZML_Photo_Names::take( "photo,kind\n2026/03/p1.jpg,porch\n", '2026-06-30' );
ZML_Photo_Names::put( BOSS );
zmh_ok( ZML_See::queue( 1, ALEX, 'camera' ), 'the reader takes the row over' );
zmh_same( array( 'queued', (string) ALEX, 'camera', 'list' ), array( $row( 1 )['state'], (string) $row( 1 )['user_id'], $row( 1 )['source'], $lab( 1 )['how'] ), '... and the name stays' );
zmh_ok( ! ZML_See::queue( 1, ALEX, 'camera' ), 'once' );

// ------------------------------------------------------------------------------------------------ what the page says
$fresh();
foreach ( range( 1, 6 ) as $i ) { $photo( $i, "2026/03/p{$i}.jpg" ); }
$reading( 1, $draft( 'porch' ) );
$reading( 2, $draft( 'step' ) );
$reading( 3, $draft( 'none', 0 ) );
$reading( 4, null );
$reading( 5, null, 'our_sign' );
$reading( 6, $draft( 'not_sure', 1 ), 'not_sure' );
$press( 2, 'right' );
$h = ZML_See::render();
$t = $words( substr( $h, (int) strpos( $h, 'is this right?' ), 9000 ) );
zmh_ok( false !== strpos( $t, 'Planters: Porch planter?-' ) && false !== strpos( $t, 'Planters: Step planter-' ) && false === strpos( $t, 'Planters: Step planter?' ), 'a latest reading says the kind: with a question mark while it is the reader\'s draft, without it when a person said so: ' . $t );
zmh_ok( false !== strpos( $t, 'Planters: not sure which kind' ) && false !== strpos( $t, 'Something else' ), 'and Something else is left for photos without one', $t );
$c = ZML_See::counts( 30 );
zmh_same( array( 'other' => 2, 'not_sure' => 1 ), $c['kinds'], 'counted' );
zmh_ok( false !== strpos( $words( $h ), 'Planters (which kind: see below) 3 3 ' ) || false !== strpos( $h, '<td>Planters (which kind: see below)</td><td>3</td><td>3</td>' ), 'in a line of its own' );
zmh_ok( false !== strpos( $h, '<td>Something else</td><td>2</td><td>2</td>' ), '... and no longer under Something else' );
zmh_same( array( 'porch' => 1, 'step' => 1, 'none' => 1, 'not_sure' => 1 ), ZML_Product_Look::counts()['kinds'], 'how many of each' );
$atts = static function ( string $show ) { return array_map( 'intval', array_column( ZML_Product_Look::rows( 1, $show ), 'media_id' ) ); };
zmh_same( array( array( 6, 5, 4, 3, 2, 1 ), array( 6, 5, 4, 3, 1 ), array( 2 ), array( 1 ), array( 3 ), array() ), array( $atts( '' ), $atts( 'unnamed' ), $atts( 'step' ), $atts( 'porch' ), $atts( 'none' ), $atts( 'top_rail' ) ), 'the list by kind, by what has no name, the newest photo first' );
$press( 1, 'save', array( 'main_kind' => 'top_rail', 'count' => '1', 'q' => array( 'fitted' => 'yes' ) ) );
zmh_same( array( array(), array( 1 ) ), array( $atts( 'porch' ), $atts( 'top_rail' ) ), 'a name counts before the draft' );
$h = ZML_See::render( '', 1, true, 1, 'step' );
zmh_ok( false !== strpos( $h, '<strong aria-current="true">Step planter: 1</strong>' ) && false !== strpos( $h, 'look_show=unnamed' ) && 1 === substr_count( $h, 'value="save"' ), 'the links, and only that kind' );
zmh_same( array( '', '', 'step' ), array( ZML_Product_Look::shows( "step' OR 1" ), ZML_Product_Look::shows( 'fountain' ), ZML_Product_Look::shows( 'step' ) ), 'only what is on the lists is asked for' );
for ( $i = 1; $i <= 25; $i++ ) { $reading( 500 + $i, $draft( 'step' ) ); }
zmh_ok( 1 === preg_match( '/look_show=step[^"]*look_page=2#look|look_page=2[^"]*look_show=step[^"]*#look/', html_entity_decode( ZML_See::render( '', 1, true, 1, 'step' ) ) ), 'the next page keeps it' );

// ------------------------------------------------------------------------------------------------ older drafts
$fresh();
$reading( 1, $draft( 'porch' ), 'other', 'look1+768+aa', '2026-12-01 10:00:00' );
$reading( 2, $draft( 'porch' ), 'other', 'look1+768+aa', '2026-12-02 10:00:00' );
$reading( 3, null, 'other', '', '2026-12-02 11:00:00' );
$reading( 4, null, 'our_sign', '', '2026-12-02 12:00:00' );
zmh_same( 0, ZML_Product_Look::askable(), 'one reader, one way of asking: none is older' );
$reading( 5, $draft( 'step' ), 'other', 'look1+768+bb+ex4', '2026-12-05 10:00:00' );
$reading( 6, $draft( 'step' ), 'other', 'look1+768+cc', '2026-12-06 10:00:00' );   // no time for the examples
$press( 2, 'right' );
zmh_same( 2, ZML_Product_Look::askable(), 'once it asks with the business\'s examples, the drafts from before can be asked again: not a named one, not one placed as a sign, not one since then' );
zmh_ok( false !== strpos( ZML_See::render(), 'or got it before the reader&#039;s words for it were changed: 2.' ), 'the page says so' );
ZML_Product_Look::ask();
zmh_same( array( 'queued', 'read', 'queued', 'read', 'read', 'read' ), array_map( static function ( $a ) use ( $row ) { return $row( $a )['state']; }, range( 1, 6 ) ), 'and sends them back' );
zmh_same( array( 'step', 0 ), array( json_decode( $row( 5 )['product'], true )['form']['main_kind'], ZML_Product_Look::askable() ), 'the others are as they were' );

// ------------------------------------------------------------------------------------------------ a list without a reader, and no kinds
$fresh();
$photo( 1, '2026/03/p1.jpg' );
ZML_Photo_Names::take( "photo,kind\n2026/03/p1.jpg,porch\n", '' );
zmh_same( substr( (string) current_time( 'mysql' ), 0, 10 ), substr( $ZMH['options']['zml_photo_names']['until'], 0, 10 ), 'a list with no day is of today' );
add_filter( 'zml_product_look_door', static function () { return false; } );
$h = ZML_See::render();
zmh_ok( false !== strpos( $h, 'does not know the product look yet' ) && false !== strpos( $h, 'value="put"' ), 'a business whose reader does not know the look can still name its photos' );
remove_all_filters( 'zml_product_look_door' );
ZML_Photo_Names::put( BOSS );
$ZMH['options']['zml_photo_look']['kinds'] = array( array( 'key' => 'step', 'label' => 'Step planter' ) );
zmh_same( null, ZML_Photo_Names::kept(), 'a kind that has left the lists is put on no photo' );
$look( false );
$queries = count( $wpdb->log );
$h       = ZML_See::render();
zmh_ok( false === strpos( $h, 'id="look"' ) && false === strpos( $h, 'id="names"' ) && false === strpos( $h, 'which kind' ) && 'refused' === $post( 'put' ), 'no kinds: the page is what it was, and nothing is named' );
zmh_same( array(), array_values( preg_grep( '/_wp_attached_file|product_label IS NOT NULL/', array_slice( $wpdb->log, $queries ) ) ), '... and nothing is asked of the database for it' );

// ------------------------------------------------------------------------------------------------ photos of the list that are not in Media
$look();
$fresh();
$photo( 1, '2026/03/p1.jpg' );
$photo( 2, '2026/03/p2-scaled.jpg' );
$photo( 3, '2026/08/later.jpg', '2026-08-01 10:00:00' );
$take = static function ( string $csv ) use ( $words ) { ZML_Photo_Names::take( $csv, '2026-06-30' ); return trim( $words( ZML_Photo_Names::notice_html() ) ); };
$h    = $take( "photo,kind\n2026/03/p1.jpg,porch\n2026/03/gone.jpg,step\n2026/03/p2.jpg,porch\n2026/08/later.jpg,porch\n" );
zmh_same( 'The list was taken: it names 4 photos. Nothing is on a photo yet: press "Put the names on". Not in Media by 2026-06-30: 2.Line 3: 2026/03/gone.jpgLine 5: 2026/08/later.jpg', $h, 'a list of four, and which two of them Media does not have' );
zmh_ok( false === strpos( json_encode( $ZMH['options']['zml_photo_names'] ), 'gone' ), '... which is said now and not kept' );
zmh_ok( false !== strpos( $words( ZML_See::render() ), 'Your list names 4 photos, added up to 2026-06-30. Not in Media by that day: 2. Photos in Media waiting for their name: 2.' ), 'and the page says how many', $words( ZML_See::render() ) );
ZML_Photo_Names::put( BOSS );
$h = $take( "photo,kind\n2026/03/p1.jpg,porch\n" );
zmh_same( 'The list was taken: it names 1 photo. None of them waits for its name.', $h, 'nothing to put on: no word of a button that is not there' );
zmh_ok( false === strpos( ZML_See::render(), 'value="put"' ) && false === strpos( ZML_See::render(), 'Not in Media' ), '... and it is not there' );
$h = $take( "photo,kind\n" . implode( "\n", array_map( static function ( $i ) { return "2026/03/x{$i}.jpg,porch"; }, range( 1, 11 ) ) ) );
zmh_ok( 0 === strpos( $h, 'The list was taken: it names 11 photos. None of them waits for its name. Not in Media by 2026-06-30: 11.Line 2: 2026/03/x1.jpg' ) && false !== strpos( $h, 'Line 9: 2026/03/x8.jpgand 3 more' ) && false === strpos( $h, 'Put the names on' ), 'none of them is there: the first eight are named', $h );

zmh_same( array(), $ZMH['notices'], 'no PHP warning or notice in the whole run' );
zmh_done();
