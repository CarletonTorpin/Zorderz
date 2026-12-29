<?php
/**
 * Sizes and corrected lists on the photo reader's labels (ZML_Product_Look, ZML_Photo_Names), against a database: the size a
 * person types, the one the reader measured and the one a kind usually has, the page's Size box, a later list that says
 * otherwise than an earlier one, names that come off, runs that were cut short, and a person's word above every list.
 *
 * Run: php tests/unit/test-media-photo-sizes.php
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

$KINDS = array( array( 'key' => 'porch', 'label' => 'Porch planter', 'sizes' => array( '12 x 36', '15 x 30' ), 'usual_size' => 'no' ), array( 'key' => 'step', 'label' => 'Step planter', 'sizes' => array( '20 x 10' ) ), array( 'key' => 'top_rail', 'label' => 'Railing planter' ) );
$LOOK  = array(
	'label' => 'Planters', 'tag' => 'planter', 'none' => 'No planter', 'kinds' => $KINDS,
	'questions' => array( array( 'key' => 'fitted', 'label' => 'Fitted', 'options' => array( array( 'key' => 'yes', 'label' => 'Fitted', 'draft' => 'looks fitted', 'tag' => 'fitted' ), array( 'key' => 'no', 'label' => 'Not fitted', 'tag' => 'not-fitted' ) ) ) ),
);
$ZMH['options']['zml_photo_look'] = $LOOK;
$ZMH['options']['zml_see_uses']   = array( 'product' => 'watch' );

$wpdb->pdo->query( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_date TEXT )' );
$wpdb->pdo->query( 'CREATE TABLE wp_postmeta ( post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
$wpdb->pdo->sqliteCreateFunction( 'GET_LOCK', static function () { return 1; } );
$wpdb->pdo->sqliteCreateFunction( 'RELEASE_LOCK', static function () { return 1; } );
ZML_See::ensure_table();

$row  = static function ( int $att ) use ( $wpdb ) { return $wpdb->pdo->query( 'SELECT * FROM wp_zml_see WHERE media_id = ' . $att )->fetch( PDO::FETCH_ASSOC ) ?: null; };
$lab  = static function ( int $att ) use ( $row ) { return json_decode( (string) ( $row( $att )['product_label'] ?? '' ), true ); };
$tags = static function ( int $att ) use ( $wpdb ) { return json_decode( (string) $wpdb->pdo->query( 'SELECT meta_json FROM wp_zdz_user_media WHERE wp_attachment_id = ' . $att )->fetchColumn(), true )['tags'] ?? array(); };
/** Photo $att at 2026/03/p$att.jpg, with these tags of its own. */
$photo = static function ( int $att, array $tags = array() ) use ( $wpdb ) {
	zmh_row( $att + 1000, ALEX, 'team', '2026-03-05 10:00:00', array( 'wp_attachment_id' => $att, 'meta_json' => $tags ? json_encode( array( 'tags' => $tags ) ) : '' ) );
	$wpdb->insert( 'wp_posts', array( 'ID' => $att, 'post_date' => '2026-03-05 10:00:00' ) );
	$wpdb->insert( 'wp_postmeta', array( 'post_id' => $att, 'meta_key' => '_wp_attached_file', 'meta_value' => "2026/03/p{$att}.jpg" ) );
	$GLOBALS['ZMH']['post_meta'][ $att ]['_wp_attached_file'] = "2026/03/p{$att}.jpg";
};
$draft   = static function ( string $kind ) { return array( 'main_kind' => $kind, 'kinds_seen' => array(), 'count' => 'none' === $kind ? 0 : 1, 'fitted' => 'none' === $kind ? 'none' : 'yes' ); };
$reading = static function ( int $att, string $kind, string $ver = 'look1+768+aa', string $at = '2026-12-10 10:05:00' ) use ( $wpdb, $draft ) {
	$wpdb->insert( 'wp_zml_see', array( 'media_id' => $att, 'user_id' => ALEX, 'source' => 'camera', 'queued_at' => $at, 'state' => 'read', 'label' => 'other', 'read_at' => $at, 'product' => json_encode( ZML_Product_Look::from_answer( array( 'product' => $draft( $kind ), 'product_why' => 'read', 'product_ver' => $ver ) ) ) ) );
};
$fresh = static function () use ( $wpdb ) { foreach ( array( 'wp_zml_see', 'wp_zdz_user_media', 'wp_posts', 'wp_postmeta' ) as $t ) { $wpdb->pdo->query( "DELETE FROM {$t}" ); } unset( $GLOBALS['ZMH']['options']['zml_photo_names'], $GLOBALS['ZMH']['post_meta'] ); };
$press = static function ( int $att, string $do, array $f = array() ) use ( $row ) { return ZML_See::handle_post( array( 'zml_look' => 1, '_zml_look' => 'nonce-zml_look_label', 'row' => (string) $row( $att )['id'], 'look_do' => $do ) + $f + array( 'q' => array( 'fitted' => 'yes' ), 'count' => '1' ) ); };
/** The list: photo => "kind", or "kind size". */
$list = static function ( array $photos ) {
	$csv = "photo,kind,size,fitted\n";
	foreach ( $photos as $att => $says ) {
		$says = explode( ' ', $says, 2 );
		$csv .= "2026/03/p{$att}.jpg,{$says[0]}," . ( $says[1] ?? '' ) . ",\n";
	}
	ZML_Photo_Names::take( $csv, '2026-06-30' );
	zmh_same( array(), ZML_Photo_Names::$did['bad'], 'the whole list is taken' );
};
$put    = static function () { return ZML_Photo_Names::put( BOSS ); };
$locked = static function ( callable $do ) use ( $wpdb ) {   // photos that cannot be tagged: a run that dies between the label and the tags
	$wpdb->pdo->query( "CREATE TRIGGER stop BEFORE UPDATE ON wp_zdz_user_media BEGIN SELECT RAISE( ABORT, 'no' ); END" );
	$do();
	$wpdb->pdo->query( 'DROP TRIGGER stop' );
};
$words = static function ( string $html ) { return html_entity_decode( (string) preg_replace( '/\s+/', ' ', strip_tags( $html ) ), ENT_QUOTES ); };

// ------------------------------------------------------------------------------------------------ a person's size
$photo( 1 );   $reading( 1, 'porch', 'look1+768+aa+ex4+s12x36' );
$photo( 2 );   $reading( 2, 'step' );
$photo( 3 );   $reading( 3, 'top_rail' );
$h = ZML_See::render();
$t = $words( $h );
zmh_ok( false !== strpos( $t, 'Porch planter x1, about 12 x 36 in · looks fitted?' ) && false !== strpos( $t, 'Step planter x1, usually 20 x 10 in · looks fitted?' ) && false !== strpos( $t, 'Railing planter x1 · looks fitted?' ), 'about, when it was measured in the photo; usually, when only the kind says so; nothing where neither does' );
zmh_ok( false !== strpos( $t, '"About" is a size measured in the photo' ), 'and the page says what the two mean' );
zmh_same( 1, substr_count( $h, '<datalist id="zml-look-sizes"><option value="12 x 36"><option value="15 x 30"><option value="20 x 10"></datalist>' ), 'the sizes to pick from, once' );
zmh_same( array( 1, 3 ), array( substr_count( $h, 'value="12 x 36" style="width:17ch" aria-label="Size, width x height in inches"' ), substr_count( $h, '<input type="text" name="size" list="zml-look-sizes" maxlength="60"' ) ), 'a box for each photo, with the measured size and never a usual one' );
$press( 1, 'right' );
$press( 2, 'right' );
zmh_same( array( '12x36in', 'right', array( 'planter', 'planter-porch', 'planter-fitted', 'planter-12x36' ) ), array( $lab( 1 )['size'], $lab( 1 )['how'], $tags( 1 ) ), 'Right keeps a measured size, and tags it' );
zmh_same( array( false, array( 'planter', 'planter-step', 'planter-fitted' ) ), array( isset( $lab( 2 )['size'] ), $tags( 2 ) ), '... and never a usual one' );
zmh_same( 'look_saved', $press( 2, 'save', array( 'main_kind' => 'step', 'size' => ' 18 × 7½" ' ) ), 'another size may be typed' );
zmh_same( array( '18x7.5in', 'changed', array( 'planter', 'planter-step', 'planter-fitted', 'planter-18x7-5' ) ), array( $lab( 2 )['size'], $lab( 2 )['how'], $tags( 2 ) ), '... and is kept as every size is' );
$press( 2, 'save', array( 'main_kind' => 'step', 'size' => '15 round' ) );
zmh_same( array( 'planter', 'planter-step', 'planter-fitted', 'planter-15-round' ), $tags( 2 ), 'the tag of the size before it comes off' );
$before = $row( 2 );
foreach ( array( 'large', '10', '30 x 10 x 2' ) as $bad ) {
	zmh_same( 'look_size', $press( 2, 'save', array( 'main_kind' => 'porch', 'size' => $bad ) ), "$bad: not a size" );
}
zmh_same( 'refused', $press( 2, 'save', array( 'main_kind' => 'porch', 'size' => array( '30 x 10' ) ) ), 'a list where a word goes' );
zmh_same( $before, $row( 2 ), 'and nothing of the label was saved' );
zmh_same( 'look_refused', $press( 2, 'save', array( 'main_kind' => 'fountain', 'size' => '10 x 20' ) ), 'a kind that is none' );
zmh_ok( false !== strpos( $words( ZML_See::render( 'look_size' ) ), 'That label was not saved. A size is width x height in inches, like 12 x 36, or one measure and a word, like 18 round.' ), 'the page says what a size looks like' );
$t = $words( ZML_See::render() );
zmh_ok( false !== strpos( $t, 'Planters: Step planter, 15 in round' ) && false !== strpos( $t, 'Step planter x1, 15 in round · Fitted' ), 'the label and the latest readings say it' );
$press( 2, 'save', array( 'main_kind' => 'step', 'size' => '' ) );
zmh_same( array( false, array( 'planter', 'planter-step', 'planter-fitted' ) ), array( isset( $lab( 2 )['size'] ), $tags( 2 ) ), 'an empty box: no size' );
$ZMH['options']['zml_photo_look'] = array( 'kinds' => array_map( static function ( $k ) { return array_diff_key( $k, array( 'sizes' => 1, 'usual_size' => 1 ) ); }, $KINDS ) ) + $LOOK;
$h = ZML_See::render( 'look_refused' );
zmh_ok( 1 === substr_count( $h, 'name="size"' ) && false === strpos( $h, '<datalist' ) && false === strpos( $h, 'A size is' ) && false === strpos( $h, 'measured in the photo' ), 'a business that offers no sizes sees no box for one, but where a photo has one' );
$ZMH['options']['zml_photo_look'] = $LOOK;

// ------------------------------------------------------------------------------------------------ which drafts are older
$fresh();
$reading( 1, 'porch', 'look1+768+aa+ex4+u2+s12x36', '2026-12-01 10:00:00' );
$reading( 2, 'porch', 'look1+768+aa+ex4+u1', '2026-12-02 10:00:00' );
$reading( 3, 'porch', 'look1+768+aa+ex4', '2026-12-03 10:00:00' );
$reading( 4, 'porch', 'look1+768+aa+ex4+s15x30', '2026-12-04 10:00:00' );
zmh_same( array( '2026-12-01 10:00:00', 0 ), array( ZML_Product_Look::better_since(), ZML_Product_Look::askable() ), 'a size, and how a photo stood, are said of that photo: all four were asked the same way' );
$fresh();
$reading( 3, 'porch', 'look1+768+aa+u1', '2026-12-03 10:00:00' );
$reading( 4, 'porch', 'look1+768+aa', '2026-12-04 10:00:00' );
zmh_same( '2026-12-03 10:00:00', ZML_Product_Look::better_since(), 'nor does the way the first one stood alone' );
$reading( 1, 'porch', 'look1+768+aa+ex4' );
$reading( 2, 'porch', 'look1+768+aa+ex4', '2026-12-02 10:00:00' );
$wpdb->pdo->query( "UPDATE wp_zml_see SET read_at = '2026-12-01 10:00:00' WHERE media_id = 1" );
$reading( 5, 'porch', 'look1+768+aa+ex4+m3f9a1c+s15x30', '2026-12-05 10:00:00' );
$reading( 6, 'porch', 'look1+768+aa+ex4', '2026-12-06 10:00:00' );   // no time to compare it
zmh_same( array( '2026-12-05 10:00:00', 4 ), array( ZML_Product_Look::better_since(), ZML_Product_Look::askable() ), 'a reader that compares a photo with the business\'s own is a better one' );

// ------------------------------------------------------------------------------------------------ a list, and a corrected one
$fresh();
foreach ( range( 1, 9 ) as $i ) { $photo( $i, 1 === $i ? array( 'planter', 'planter-step', 'my own' ) : array() ); }
$reading( 3, 'porch' );
$reading( 6, 'porch' );
$reading( 7, 'none' );
$list( array( 1 => 'porch', 2 => 'porch 12x36', 3 => 'porch', 4 => 'step', 5 => 'porch', 8 => 'porch', 9 => 'step 20x10' ) );
$put();
zmh_same( array( array( 'planter', 'planter-step', 'my own', 'planter-porch' ), array( 'planter-porch' ) ), array( $tags( 1 ), $lab( 1 )['tags'] ), 'a first list, on a photo with tags of its own' );
$t = $words( ZML_See::render() );
zmh_ok( false !== strpos( $t, 'Porch planter, 12 x 36 in · Fitted: not sure (named from your list)' ) && false !== strpos( $t, 'Step planter, usually 20 x 10 in · Fitted: not sure (named from your list)' ), 'a size of the list as it is; a kind\'s usual one where the list says none' );
$press( 5, 'save', array( 'main_kind' => 'step', 'size' => '20 x 10' ) );
$press( 8, 'clear' );
$first = array( $row( 5 ), $row( 8 ), $row( 9 ), $tags( 5 ), $tags( 8 ), $tags( 9 ) );
$list( array( 1 => 'step 20x10', 2 => 'porch 15x30', 3 => 'none', 4 => 'off', 5 => 'top_rail 10x10', 6 => 'step', 7 => 'off', 8 => 'top_rail', 9 => 'step 20x10' ) );
zmh_same( array( 'new' => 1, 'fix' => 4, 'what' => array( 'the kind' => 2, 'the size' => 2, 'names taken off' => 1 ) ), ZML_Photo_Names::waiting(), 'one photo without a name, and four whose name is said otherwise: not the one a person labelled nor the one they cleared, not one that says the same, and no name to take off a photo that has none' );
$h = ZML_See::render();
zmh_ok( false !== strpos( $h, '5 photos in Media can get their name, or a corrected one, from your list now.' ) && false !== strpos( $words( $h ), 'Photos in Media waiting for their name: 1. Names from an earlier list to correct: 4. What changes: the kind (2), the size (2), names taken off (1). Put the names on' ), 'the page says both' );
zmh_same( array( 'did' => 'put', 'named' => 5, 'left' => 0, 'failed' => false ), $put(), 'one press' );
zmh_same( array( array( 'planter', 'planter-step', 'my own', 'planter-20x10' ), array( 'planter-20x10' ), 'step', '20x10in' ), array( $tags( 1 ), $lab( 1 )['tags'], $lab( 1 )['main_kind'], $lab( 1 )['size'] ), 'the old name\'s tag is off and the new one\'s are on; the photo\'s own stay, and are not claimed' );
zmh_same( array( array( 'planter', 'planter-porch', 'planter-15x30' ), array( 'planter', 'planter-porch', 'planter-15x30' ), 'list' ), array( $tags( 2 ), $lab( 2 )['tags'], $lab( 2 )['how'] ), 'only the size: only its tag' );
zmh_same( array( 'none', array(), array() ), array( $lab( 3 )['main_kind'], $lab( 3 )['tags'], $tags( 3 ) ), 'none in the photo after all' );
zmh_same( array( null, array() ), array( $row( 4 ), $tags( 4 ) ), 'off: the name goes, and with it the row that held nothing else' );
zmh_same( array( 'step', array( 'planter', 'planter-step' ) ), array( $lab( 6 )['main_kind'], $tags( 6 ) ), 'a photo that had no name gets one' );
zmh_same( null, $lab( 7 ), 'off, on a photo with no name' );
zmh_same( $first, array( $row( 5 ), $row( 8 ), $row( 9 ), $tags( 5 ), $tags( 8 ), $tags( 9 ) ), "a person's label, a name they took off, and a name that is right already: as they were" );
zmh_same( array( 0, array( 'new' => 0, 'fix' => 0, 'what' => array() ) ), array( $put()['named'], ZML_Photo_Names::waiting() ), 'pressed again: nothing' );
$list( array( 6 => 'step' ) );
zmh_same( array( 0, 'step', '20x10in' ), array( $put()['named'], $lab( 1 )['main_kind'], $lab( 1 )['size'] ), 'a photo a later list does not name keeps its name' );
ZML_Photo_Names::off( BOSS );
zmh_same( array( array( 'planter', 'planter-step', 'my own' ), array(), array(), array(), array(), $first[3] ), array( $tags( 1 ), $tags( 2 ), $tags( 3 ), $tags( 6 ), $tags( 9 ), $tags( 5 ) ), 'the names off again: every photo has the tags it had before any list, and what a person put on' );

// A tag of the first name that somebody took off the photo in Media is not put back by a corrected one that has it too.
$fresh();
$photo( 1 );
$list( array( 1 => 'porch' ) );
$put();
ZDZ_User_Media::apply_tags( ZML_See::media_row( 1 ), array(), array( 'planter' ), ALEX );
$list( array( 1 => 'step' ) );
$put();
zmh_same( array( 'planter-step' ), $tags( 1 ), 'only what is new goes on' );

// The business writes its kinds anew: a question added, a kind gone. The names on the photos are not said otherwise by that.
$fresh();
$photo( 1 );
$list( array( 1 => 'step 20x10' ) );
$put();
$ZMH['options']['zml_photo_look']['questions'][] = array( 'key' => 'pot', 'label' => 'Pot', 'options' => array( array( 'key' => 'clay' ) ) );
zmh_same( array( 'new' => 0, 'fix' => 0, 'what' => array() ), ZML_Photo_Names::waiting(), 'a question added since corrects no name' );
$ZMH['options']['zml_photo_look'] = $LOOK;
$ZMH['options']['zml_photo_look']['size_unit'] = 'cm';
zmh_same( array( 'new' => 0, 'fix' => 0, 'what' => array() ), ZML_Photo_Names::waiting(), 'nor does another unit' );
$ZMH['options']['zml_photo_look'] = $LOOK;

// ------------------------------------------------------------------------------------------------ cut short
$cut = static function ( string $then, bool $tags_went ) use ( $fresh, $photo, $list, $put, $locked ) {   // porch 12x36 is on; the press for $then dies before or after the tags
	$fresh();
	$photo( 1, array( 'my own' ) );
	$list( array( 1 => 'porch 12x36' ) );
	$put();
	$list( array( 1 => $then ) );
	$locked( $put );
	if ( $tags_went ) {
		ZDZ_User_Media::apply_tags( ZML_See::media_row( 1 ), array( 'planter-step', 'planter-20x10' ), array( 'planter-porch', 'planter-12x36' ), BOSS );
	}
};
foreach ( array( false, true ) as $went ) {
	$when = $went ? 'after the tags' : 'before the tags';
	$cut( 'step 20x10', $went );
	zmh_same( array( 'step', null, array( 'planter-porch', 'planter-12x36' ) ), array( $lab( 1 )['main_kind'], $lab( 1 )['tags'], $lab( 1 )['off'] ), "a correction cut short $when: the label says what is still to come off" );
	zmh_same( array( 'new' => 0, 'fix' => 1, 'what' => array( 'tags to finish' => 1 ) ), ZML_Photo_Names::waiting(), '... and waits' );
	$put();
	zmh_same( array( array( 'my own', 'planter', 'planter-step', 'planter-20x10' ), array( 'planter', 'planter-step', 'planter-20x10' ), false ), array( $went ? $tags( 1 ) : array_values( $tags( 1 ) ), $lab( 1 )['tags'], isset( $lab( 1 )['off'] ) ), 'the next press finishes it' );
	foreach ( array( 'none' => 'none in the photo', 'top_rail' => 'another kind', 'off' => 'off', '' => 'nothing of this photo' ) as $says => $what ) {
		$cut( 'step 20x10', $went );
		$photo( 2 );
		$list( array( 2 => 'step' ) + ( '' !== $says ? array( 1 => $says ) : array() ) );
		$put();
		$want = array( 'none' => array( 'none', array( 'my own' ) ), 'top_rail' => array( 'top_rail', array( 'my own', 'planter', 'planter-top-rail' ) ), 'off' => array( '', array( 'my own' ) ), '' => array( 'step', array( 'my own', 'planter', 'planter-step', 'planter-20x10' ) ) )[ $says ];
		zmh_same( $want, array( (string) ( $lab( 1 )['main_kind'] ?? '' ), $tags( 1 ) ), "$when, and the list says $what by then: it is finished all the same" );
	}
	foreach ( array( 'off' => array( 'my own' ), 'clear' => array( 'my own' ), 'save' => array( 'my own', 'planter', 'planter-porch', 'planter-fitted', 'planter-15-round' ) ) as $do => $want ) {
		$cut( 'step 20x10', $went );
		'off' === $do ? ZML_Photo_Names::off( BOSS ) : $press( 1, $do, array( 'main_kind' => 'porch', 'size' => '15 round' ) );
		$got = $tags( 1 );
		sort( $got );
		sort( $want );
		zmh_same( $want, $got, "$when, then $do: nothing of either name stays" );
	}
}
$fresh();
$photo( 1 );
$list( array( 1 => 'porch' ) );
$locked( $put );
$press( 1, 'save', array( 'main_kind' => 'porch', 'q' => array( 'fitted' => 'not_sure' ) ) );
zmh_same( array( array( 'planter', 'planter-porch' ), array( 'planter', 'planter-porch' ) ), array( $lab( 1 )['tags'], $tags( 1 ) ), "a person saves the name a run was cut short on: its tags go on, for they never got there" );
$fresh();
$photo( 1, array( 'planter-step' ) );
$list( array( 1 => 'porch' ) );
$locked( $put );
$list( array( 1 => 'step' ) );
$put();
ZML_Photo_Names::off( BOSS );
zmh_same( array( 'planter-step' ), $tags( 1 ), 'a tag of its own that only the second list\'s name has: it is not claimed, so it stays' );

// A person's word that comes while a correction is put on.
$cut( 'porch 12x36', false );
$list( array( 1 => 'step 20x10' ) );
$theirs = '{"main_kind":"top_rail","count":1,"answers":{"fitted":"not_sure"},"kinds_also":[],"how":"changed","tags":["planter","planter-top-rail"]}';
$wpdb->pdo->query( "CREATE TRIGGER word AFTER UPDATE ON wp_zdz_user_media WHEN NEW.meta_json LIKE '%planter-step%' BEGIN UPDATE wp_zml_see SET product_label = '{$theirs}' WHERE media_id = 1; END" );
$r = $put();
$wpdb->pdo->query( 'DROP TRIGGER word' );
zmh_same( array( 0, json_decode( $theirs, true ), array( 'my own', 'planter' ) ), array( $r['named'], $lab( 1 ), $tags( 1 ) ), "it stands, and the list's tags it does not ask for go again" );

// Off, and the photo cannot be changed: the name stays, so that it still can come off.
$cut( 'porch 12x36', false );
$list( array( 1 => 'off' ) );
$locked( static function () use ( $put, $lab ) { $r = $put(); zmh_same( array( 0, 1, true, 'porch' ), array( $r['named'], $r['left'], $r['failed'], $lab( 1 )['main_kind'] ), 'a name that cannot come off is kept' ); } );
$put();
zmh_same( array( null, array( 'my own' ) ), array( $row( 1 ), $tags( 1 ) ), '... until it can' );

// ------------------------------------------------------------------------------------------------ what a list does not say
/** A CSV as it is. */
$csv = static function ( string $text ) { ZML_Photo_Names::take( $text, '2026-06-30' ); zmh_same( array(), ZML_Photo_Names::$did['bad'], 'the whole list is taken' ); };
$full = "photo,kind,count,also,size,fitted\n2026/03/p1.jpg,porch,3,top_rail,12 x 36,yes\n2026/03/p2.jpg,porch,2,,15 x 30,yes\n";
$has  = array( 'planter', 'planter-porch', 'planter-top-rail', 'planter-fitted', 'planter-12x36' );
$says = static function ( int $att ) use ( $lab ) { return array_diff_key( (array) $lab( $att ), array( 'how' => 1, 'tags' => 1 ) ); };
$one  = array( 'main_kind' => 'porch', 'count' => 3, 'answers' => array( 'fitted' => 'yes' ), 'kinds_also' => array( 'top_rail' ), 'size' => '12x36in' );
$start = static function () use ( $fresh, $photo, $csv, $put, $full ) { $fresh(); $photo( 1 ); $photo( 2 ); $csv( $full ); $put(); };
$start();
zmh_same( array( $one, $has ), array( $says( 1 ), $tags( 1 ) ), 'a list with every column' );
$csv( "photo,kind\n2026/03/p1.jpg,porch\n2026/03/p2.jpg,step\n" );
$w = ZML_Photo_Names::waiting();
zmh_same( array( 0, 1 ), array( $w['new'], $w['fix'] ), 'a later list with the kinds alone corrects the one whose kind it says otherwise' );
zmh_ok( false !== strpos( $words( ZML_See::render() ), 'Names from an earlier list to correct: 1. What changes: the kind (1).' ), 'and the page says what will change' );
$put();
zmh_same( array( $one, $has ), array( $says( 1 ), $tags( 1 ) ), 'a column that is not in the file changes nothing' );
zmh_same( array( array( 'main_kind' => 'step', 'count' => 2, 'answers' => array( 'fitted' => 'yes' ), 'kinds_also' => array(), 'size' => '15x30in' ), array( 'planter', 'planter-fitted', 'planter-15x30', 'planter-step' ) ), array( $says( 2 ), $tags( 2 ) ), 'nor of a photo whose kind it corrects' );
zmh_same( 0, $put()['named'], 'pressed again: nothing' );
$start();
$csv( "photo,kind,count,also,size,fitted\n2026/03/p1.jpg,porch,,,,\n2026/03/p2.jpg,porch,2,,20 x 10,no\n" );
zmh_same( array( 'new' => 0, 'fix' => 2, 'what' => array( 'how many' => 1, 'the other kinds' => 1, 'the size' => 2, 'Fitted' => 2 ) ), ZML_Photo_Names::waiting(), 'what changes, and on how many photos' );
zmh_ok( false !== strpos( $words( ZML_See::render() ), 'What changes: how many (1), the other kinds (1), the size (2), Fitted (2).' ), 'on the page' );
$put();
zmh_same( array( 'main_kind' => 'porch', 'count' => 0, 'answers' => array( 'fitted' => 'not_sure' ), 'kinds_also' => array() ), $says( 1 ), 'an empty cell in a column that is there: not known' );
zmh_same( array( 'planter', 'planter-porch' ), $tags( 1 ), '... and its tags go' );
$start();
$csv( "photo,kind,size\n2026/03/p1.jpg,none,\n2026/03/p2.jpg,off,\n" );
zmh_same( array( 'the kind' => 1, 'names taken off' => 1 ), ZML_Photo_Names::waiting()['what'], 'none in the photo, and off' );
$put();
$csv( "photo,kind\n2026/03/p1.jpg,porch\n" );
$put();
zmh_same( array( 'main_kind' => 'porch', 'count' => 0, 'answers' => array( 'fitted' => 'not_sure' ), 'kinds_also' => array() ), $says( 1 ), 'a kind after none in the photo: nothing was known of it' );
$start();
$csv( "photo,kind,size\n2026/03/p1.jpg,step,20x10\n" );
$locked( $put );
$put();
zmh_same( array_merge( $one, array( 'main_kind' => 'step', 'size' => '20x10in' ) ), $says( 1 ), 'cut short and finished: what the list does not say is still there' );
$start();
$csv( "photo,kind,size\n2026/03/p1.jpg,step,20x10\n" );
$locked( $put );
$csv( "photo,kind\n2026/03/p1.jpg,top_rail\n" );
$put();
zmh_same( array( 'main_kind' => 'top_rail', 'count' => 3, 'answers' => array( 'fitted' => 'yes' ), 'kinds_also' => array(), 'size' => '20x10in' ), $says( 1 ), 'cut short, and then a third list' );
// A question that hangs on another: "does not apply" is no answer once it does.
$ZMH['options']['zml_photo_look']['questions'][] = array( 'key' => 'pot', 'label' => 'Pot', 'when' => array( 'fitted' => array( 'yes' ) ), 'options' => array( array( 'key' => 'clay', 'label' => 'Clay' ) ) );
$fresh();
$photo( 1 );
$csv( "photo,kind,fitted,pot\n2026/03/p1.jpg,porch,no,clay\n" );
$put();
zmh_same( array( 'fitted' => 'no', 'pot' => 'none' ), $lab( 1 )['answers'], 'a question that does not apply' );
$csv( "photo,kind,fitted\n2026/03/p1.jpg,porch,yes\n" );
$put();
zmh_same( array( 'fitted' => 'yes', 'pot' => 'not_sure' ), $lab( 1 )['answers'], 'it does now, and nobody has said' );
$csv( "photo,kind,pot\n2026/03/p1.jpg,porch,none\n" );
$put();
$csv( "photo,kind\n2026/03/p1.jpg,step\n" );
$put();
zmh_same( array( 'step', array( 'fitted' => 'yes', 'pot' => 'none' ) ), array( $lab( 1 )['main_kind'], $lab( 1 )['answers'] ), 'a list said that it does not apply where it could: that stays' );
$ZMH['options']['zml_photo_look'] = $LOOK;
// What has left the business's lists since is not carried on, and the rest is.
$start();
$ZMH['options']['zml_photo_look']['kinds']                        = array_slice( $KINDS, 0, 2 );
$ZMH['options']['zml_photo_look']['questions'][0]['options'][0]['key'] = 'all_in';
$ZMH['options']['zml_photo_look']['size_range']                   = array( 3, 20 );
$csv( "photo,kind\n2026/03/p1.jpg,step\n" );
$put();
zmh_same( array( 'main_kind' => 'step', 'count' => 3, 'answers' => array( 'fitted' => 'not_sure' ), 'kinds_also' => array(), 'size' => '12x36in' ), $says( 1 ), 'another kind and an answer that are gone; a size that is too long now was true of the photo' );
$ZMH['options']['zml_photo_look'] = $LOOK;
// A pack says of each entry what stands in it.
$fresh();
$photo( 1 );
$photo( 2 );
$csv( $full );
$put();
$look = ZML_Product_Look::look();
update_option( ZML_Photo_Names::OPTION, ZML_Photo_Names::from_pack( array( 'until' => '2026-06-30', 'list' => array( array( 'kind' => 'step', 'photos' => array( '2026/03/p1.jpg' ) ), array( 'kind' => 'porch', 'size' => '', 'photos' => array( '2026/03/p2.jpg' ) ) ) ), $look ) );
$put();
zmh_same( array( array( 'step', '12x36in' ), array( 'porch', null, 2 ) ), array( array( $lab( 1 )['main_kind'], $lab( 1 )['size'] ), array( $lab( 2 )['main_kind'], $lab( 2 )['size'] ?? null, $lab( 2 )['count'] ) ), 'in a pack too' );

// ------------------------------------------------------------------------------------------------ cut short, and no list any more
foreach ( array( 'the list is thrown away' => static function () { delete_option( ZML_Photo_Names::OPTION ); }, 'the next list is of a day before the photo' => static function () { ZML_Photo_Names::take( "photo,kind\n2026/01/x.jpg,porch\n", '2026-01-30' ); } ) as $what => $then ) {
	$cut( 'step 20x10', false );
	$then();
	zmh_same( 1, ZML_Photo_Names::waiting()['fix'], "$what: the name that was cut short still waits" );
	zmh_ok( false !== strpos( ZML_See::render(), 'name="zml_names" value="put"' ), '... and the button is there' );
	$put();
	zmh_same( array( array( 'my own', 'planter', 'planter-step', 'planter-20x10' ), 'step', 0 ), array( $tags( 1 ), $lab( 1 )['main_kind'], array_sum( array_intersect_key( ZML_Photo_Names::waiting(), array( 'new' => 1, 'fix' => 1 ) ) ) ), '... and is finished' );
}
$fresh();
$photo( 1 );
$list( array( 1 => 'step' ) );
$put();
delete_option( ZML_Photo_Names::OPTION );
zmh_same( array(), ZML_Photo_Names::to_name(), 'a finished name waits for nothing' );

// ------------------------------------------------------------------------------------------------ the business narrows its sizes later
$fresh();
$photo( 1 );
$reading( 1, 'porch' );
$press( 1, 'save', array( 'main_kind' => 'porch', 'size' => '12 x 90' ) );
$photo( 2 );
$list( array( 2 => 'step 12x90' ) );
$put();
$ZMH['options']['zml_photo_look']['size_range'] = array( 3, 80 );
zmh_same( array( 'look_saved', '12x90in', 'no' ), array( $press( 1, 'save', array( 'main_kind' => 'porch', 'size' => '12 x 90', 'q' => array( 'fitted' => 'no' ) ) ), $lab( 1 )['size'], $lab( 1 )['answers']['fitted'] ), 'the size that stands there already is saved again with the rest' );
zmh_same( 'look_size', $press( 1, 'save', array( 'main_kind' => 'porch', 'size' => '12 x 95' ) ), 'another one outside it is not' );
zmh_same( array( 0, 0 ), array_values( array_intersect_key( ZML_Photo_Names::waiting(), array( 'new' => 1, 'fix' => 1 ) ) ), 'and no name of a list changes for it' );
zmh_ok( false !== strpos( $words( ZML_See::render() ), 'Step planter, 12 x 90 in' ), 'nor goes' );
$ZMH['options']['zml_photo_look'] = $LOOK;

zmh_same( array(), $ZMH['notices'], 'no PHP warning or notice in the whole run' );
zmh_done();
