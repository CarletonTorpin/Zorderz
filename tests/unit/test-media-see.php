<?php
/**
 * The photo reader (ZML_See): what is queued and what never is, the pass and what it sends, what is kept, when a reading
 * leads to a log and when it never does, a person's own catch-up, the brake, and the administrators' page.
 *
 * Run: php tests/unit/test-media-see.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/media-harness.php';

global $wpdb;
const ALEX = 7, JORDAN = 9, DEVICE = 8, CODED = 66, BOSS = 1;
$ZMH = &$GLOBALS['ZMH'];
$ZMH['roles'] = array( BOSS => array( 'administrator' ), ALEX => array( 'zdz_tech' ), JORDAN => array( 'zdz_sales' ), DEVICE => array( 'zdz_general' ), CODED => array( 'zdz_viewer' ) );
$ZMH['names'] = array( BOSS => 'Morgan Sample', ALEX => 'Alex Sample', JORDAN => 'Jordan Sample', DEVICE => 'Shop Device', CODED => 'Casey Sample' );
$ZMH['pv']    = array( CODED );
$ZMH['uid']   = ALEX;

$now = strtotime( '2026-12-16 18:00:00 UTC' );   // the site's clock is UTC here
ZML_See::$now = $now;
$ZMH['clock'] = $now;

/** The business's trailers, as an Identity Pack leaves them. */
$ZMH['options']['zml_photo_look'] = array( 'trailers' => array(
	array( 'key' => 'big', 'label' => 'The big trailer', 'vehicles' => array( 'trailer_big' ), 'words' => array( 'Example Co' ), 'look' => 'long and flat' ),
	array( 'key' => 'box', 'label' => 'The box trailer', 'vehicles' => array( 'trailer_box', 'trailer_spare' ), 'words' => array( 'Example Works' ) ),
) );
$WORDS = "Example Co\nExample Works";

$SIGN    = array( 'what' => 'yard_sign', 'standing' => 'in_the_ground', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'not_sure' );
$TRAILER = array( 'what' => 'trailer', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'box' );
$NOTHING = array( 'what' => 'none_of_these', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' );

$rows   = static function () use ( $wpdb ) { return $wpdb->columns( 'wp_zml_see' ) ? $wpdb->pdo->query( 'SELECT * FROM wp_zml_see ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC ) : array(); };
$row_of = static function ( int $att ) use ( $wpdb ) { return $wpdb->pdo->query( 'SELECT * FROM wp_zml_see WHERE media_id = ' . $att )->fetch( PDO::FETCH_ASSOC ) ?: null; };
$n_rows = static function () use ( $rows ) { return count( $rows() ); };
$uses   = static function ( array $u ) { $GLOBALS['ZMH']['options']['zml_see_uses'] = $u; };
$fresh  = static function () use ( $wpdb ) {
	$wpdb->pdo->query( 'DELETE FROM wp_zml_see' );
	$wpdb->pdo->query( 'DELETE FROM wp_zdz_user_media' );
	remove_all_filters( 'zdz_see_read' );
	$GLOBALS['ASKED'] = array();
	$GLOBALS['ZMH']['transients'] = array();
	ZML_See::$now = $GLOBALS['now'];
};
/** A Media row for an attachment: taken in Camera, with a place. */
$media = static function ( int $att, int $uid = ALEX, array $x = array() ) {
	static $id = 100;
	return zmh_row( ++$id, $uid, 'team', '2026-12-16 17:30:00', array_merge( array( 'wp_attachment_id' => $att, 'gps_lat' => 45.5, 'gps_lng' => -122.5 ), $x ) );
};
/** Camera saves a photo: the photo check's filter hears it. */
$camera = static function ( int $att, int $uid = ALEX, array $ctx = array() ) {
	return apply_filters( 'zdz_photo_provenance', array( 'verdict' => 'photo' ), $att, array_merge( array( 'source' => 'camera', 'app' => 'zdz-camera', 'user_id' => $uid, 'mime' => 'image/jpeg', 'see_shown' => 'on' ), $ctx ) );
};
/** Someone adds a photo in Media, through the real handler. */
$upload = static function ( int $uid = ALEX, array $post = array() ) {
	$_FILES = array( 'photo' => array( 'name' => 'photo.jpg', 'tmp_name' => '', 'size' => 9, 'error' => 0 ) );
	return zmh_call( 'zml_ajax_upload', $uid, array_merge( array( 'batch_id' => 'b1', 'time_source' => 'exif' ), $post ) );
};
$reader = static function ( $answer, array $words = array( 'Example Co', 'Example Works' ) ) {
	remove_all_filters( 'zdz_see_read' );
	add_filter( 'zdz_see_read', static function ( $v, $req ) use ( $answer, $words ) {
		$GLOBALS['SENT'][] = $req;
		return is_array( $answer ) ? array( 'form' => $answer, 'words_found' => $words, 'reader_ver' => 'r1', 'model' => 'm1', 'ms' => 900 ) : ( is_callable( $answer ) ? $answer( $req ) : $answer );
	}, 10, 2 );
};
$app = static function ( $answer ) {
	remove_all_filters( 'zdz_see_act' );
	add_filter( 'zdz_see_act', static function ( $v, $ask ) use ( $answer ) { $GLOBALS['ASKED'][] = $ask; return is_callable( $answer ) ? $answer( $ask ) : $answer; }, 10, 2 );
};
$run    = static function () { ZML_See::$now = $GLOBALS['now'] + 120; $d = ZML_See::pass(); ZML_See::$now = $GLOBALS['now']; return $d; };
/** A photo taken in Camera and saved to Media. */
$taken  = static function ( int $uid = ALEX, array $ctx = array() ) use ( $camera, $media ) { $a = zmh_att(); $media( $a, $uid ); $camera( $a, $uid, $ctx ); return $a; };
$save   = static function ( array $u, ?string $line = null ) use ( $WORDS ) { ZML_See::save_settings( $u, $WORDS, $line ); };
$OFF    = array( 'sign' => 'off', 'trailer' => 'off', 'paper' => 'off', 'product' => 'off' );
$GLOBALS['SENT'] = $GLOBALS['ASKED'] = array();

// ------------------------------------------------------------------------------------------------ every use Off
zmh_same( $OFF, ZML_See::uses(), 'every use is Off until somebody turns it on' );
zmh_same( array( 'Example Co', 'Example Works' ), ZML_See::words(), "the names looked for are the business's own (Business Profile) and its trailers' until a list is saved" );
zmh_ok( ! ZML_See::reader_on() && ! ZML_See::acting() && '' === ZML_See::sentence(), 'Off: not reading, not acting, and the camera has nothing to say' );
$camera( zmh_att() );
$r = $upload();
zmh_ok( $r && $r->ok && ! $wpdb->columns( 'wp_zml_see' ) && array() === $ZMH['cron'], 'Off: a camera photo and an upload make no table, no row and no event, and the upload still saves' );
$before = count( $wpdb->log );
zmh_ok( 0 === array_sum( ZML_See::pass() ) && count( $wpdb->log ) === $before, 'Off: the pass reads nothing' );

$ZMH['options']['zml_see_uses'] = array( 'sign' => 'WATCH', 'trailer' => 'yes', 'paper' => array( 'watch' ), 'product' => 'watch' );
zmh_same( $OFF, ZML_See::uses(), 'anything but the three settings reads Off, and the product look is Off with no kinds' );
$ZMH['options']['zml_see_uses'] = 'watch';
zmh_same( $OFF, ZML_See::uses(), 'a setting that is not a list reads Off' );

// ------------------------------------------------------------------------------------------------ the table is an administrator's to make
$uses( array( 'sign' => 'watch' ) );
$camera( zmh_att() );
$r = $upload();
zmh_ok( $r->ok && ! $wpdb->columns( 'wp_zml_see' ) && ! isset( $ZMH['options']['zml_see_db'] ), 'on, and no table yet: a camera save and an upload never make one' );
$ZMH['uid'] = BOSS;
zmh_same( 'saved', ZML_See::handle_post( array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => array( 'sign' => 'off' ), 'words' => '' ) ), 'an administrator saves every use Off' );
zmh_ok( ! $wpdb->columns( 'wp_zml_see' ), '... and that makes no table' );
zmh_same( 'saved', ZML_See::handle_post( array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => array( 'sign' => 'watch' ), 'words' => $WORDS ) ), 'an administrator turns a use on' );
$cols = $wpdb->columns( 'wp_zml_see' );
zmh_same( array(), array_values( array_diff( array( 'id', 'media_id', 'user_id', 'source', 'queued_at', 'tries', 'state', 'on_uses', 'read_at', 'reader_ver', 'model', 'ms', 'form', 'words', 'label', 'verdict', 'verdict_at', 'acted', 'acted_why', 'acted_at', 'product', 'product_label', 'product_at' ), $cols ) ), '... which makes the table, every column of it' );
zmh_same( '1', $ZMH['options']['zml_see_db'], '... and stamps it' );

// ------------------------------------------------------------------------------------------------ what is queued
$fresh();
$a = zmh_att();
$camera( $a );
$camera( $a );
$q = $rows();
zmh_ok( 1 === count( $q ) && 'camera' === $q[0]['source'] && 'queued' === $q[0]['state'] && 0 === (int) $q[0]['tries'] && ALEX === (int) $q[0]['user_id'] && '' === $q[0]['on_uses'], 'a camera photo is queued once, however often it is heard' );
$r = $upload();
zmh_ok( $r->ok && 2 === $n_rows() && 'upload' === $rows()[1]['source'], 'a photo added in Media is queued through the real handler' );
zmh_ok( 'zml_see_5min' === ( $ZMH['cron']['zml_see_pass'][1] ?? '' ) && 300 === ZML_See::schedules( array() )['zml_see_5min']['interval'] && 'daily' === ( $ZMH['cron']['zml_see_forget'][1] ?? '' ), 'the first row schedules the 5-minute pass and the daily delete' );

// ------------------------------------------------------------------------------------------------ what never is
$never = static function ( string $l, callable $do ) use ( $n_rows ) { $n = $n_rows(); $do(); zmh_same( $n, $n_rows(), 'never queued: ' . $l ); };
$never( 'the shared device, by camera or upload', static function () use ( $camera, $upload ) { $camera( zmh_att(), DEVICE ); $upload( DEVICE ); } );
$never( 'a Privacy View account, or nobody', static function () use ( $camera ) { $camera( zmh_att(), CODED ); $camera( zmh_att(), 0 ); } );
$never( 'Demo Mode, whoever is signed in', static function () use ( $camera, $upload ) { $GLOBALS['ZMH']['demo'] = true; $camera( zmh_att() ); $upload(); $GLOBALS['ZMH']['demo'] = false; } );
$never( "another app's own photo", static function () use ( $camera ) { $camera( zmh_att(), ALEX, array( 'source' => 'upload', 'app' => 'route-planner' ) ); $camera( zmh_att(), ALEX, array( 'app' => 'estimate-creator' ) ); } );
$never( 'a photo the camera took for another app', static function () use ( $camera ) { $camera( zmh_att(), ALEX, array( 'for' => 'route-planner' ) ); $camera( zmh_att(), ALEX, array( 'for' => array( 'app' => 'x' ) ) ); } );
$never( 'a clip', static function () use ( $camera ) { $camera( zmh_att(), ALEX, array( 'mime' => 'video/mp4' ) ); } );
$never( 'something that is not a photo the camera could have saved', static function () use ( $camera ) { apply_filters( 'zdz_photo_provenance', null, 'x.jpg', array( 'source' => 'camera', 'app' => 'zdz-camera', 'user_id' => ALEX ) ); apply_filters( 'zdz_photo_provenance', null, zmh_att(), 'x' ); } );
$v = array( 'verdict' => 'photo', 'why' => 'x' );
zmh_same( $v, ZML_See::heard( $v, zmh_att(), array( 'source' => 'camera', 'app' => 'zdz-camera', 'user_id' => ALEX ) ), "the photo check's verdict goes back to the camera untouched" );
$n = $n_rows();
$camera( zmh_att(), ALEX, array( 'for' => '' ) );
zmh_same( $n + 1, $n_rows(), 'an empty "for" is a photo of its own' );

// ------------------------------------------------------------------------------------------------ the pass
$fresh();
$old = $taken();
$new = $taken();
$d = $run();
zmh_ok( 1 === $d['waiting'] && 'queued' === $row_of( $old )['state'] && 'waiting' === $row_of( $new )['state'] && 0 === (int) $row_of( $new )['tries'], 'no reader at all: the newest waits, no try is spent, and the run stops there' );
$calls = 0;
$reader( static function () use ( &$calls ) { $calls++; return null; } );
$d = $run();
zmh_ok( 1 === $calls && 1 === $d['waiting'] && 0 === (int) $row_of( $new )['tries'], 'a reader that cannot answer now (null): asked once, and the try is given back' );

$fresh();
$a = $taken();
$k = 0;
$reader( static function () use ( &$k ) { return ++$k < 3 ? new WP_Error( 'x' ) : 'free text'; } );
$run();
$one = $row_of( $a );
$run();
$run();
$three = $row_of( $a );
zmh_ok( 1 === (int) $one['tries'] && 'queued' === $one['state'] && 3 === (int) $three['tries'] && 'failed' === $three['state'] && null === $three['form'] && '' === $three['label'], 'an answer that is no answer spends a try, and the third makes the row failed' );

$fresh();
$a = $taken();
$reader( static function () use ( $SIGN ) { return $SIGN + array( 'words_found' => array( 'EXAMPLE  CO', 'Another Name', 'Example Cost' ), 'reader_ver' => 'see 1<b>', 'model' => 'm/9b', 'ms' => 1234, 'note' => 'free text from the reader', 'words_seen' => array( 'Example Works' ) ); } );
$d = $run();
$r = $row_of( $a );
zmh_ok( 1 === $d['read'] && 'read' === $r['state'] && 'our_sign' === $r['label'] && '2026-12-16 18:02:00' === $r['read_at'], 'a whole answer: read, with its label' );
zmh_same( array( 'Example Co' ), json_decode( $r['words'], true ), "only the business's own names are kept, as its list spells them" );
zmh_same( array( 'what', 'standing', 'paper_is', 'has_sizes', 'which_trailer' ), array_keys( json_decode( $r['form'], true ) ), 'the closed form only' );
zmh_ok( 'see1b' === $r['reader_ver'] && 'm/9b' === $r['model'] && 1234 === (int) $r['ms'] && false === strpos( json_encode( $r ), 'free text' ) && null === $r['product'], 'a version and a model as codes, and no free text anywhere' );

foreach ( array( 'a value off the form' => array( 'what' => 'dog' ), 'a trailer that is not a word' => array( 'which_trailer' => 3 ), 'a time that is not a number' => array( 'ms' => 'soon' ), 'names that are not a list' => array( 'words_found' => 'Example Co' ) ) as $l => $bad ) {
	$fresh();
	$a = $taken();
	$reader( static function () use ( $SIGN, $bad ) { return array_merge( $SIGN, $bad ); } );
	$run();
	$r = $row_of( $a );
	zmh_ok( 'failed' === $r['state'] && null === $r['form'] && '' === $r['label'], 'off the form, and nothing of it is kept: ' . $l );
}

$fresh();
$many = array( $taken(), $taken(), $taken(), $taken(), $taken() );
$seen = 0;
$reader( static function () use ( &$seen ) { $seen++; return new WP_Error( 'x' ); } );
$run();
zmh_ok( 3 === $seen && 0 === (int) $row_of( $many[1] )['tries'] && 1 === (int) $row_of( $many[2] )['tries'] && 1 === (int) $row_of( $many[4] )['tries'], 'newest first, three a run' );

$fresh();
$a = $taken();
$seen = 0;
$reader( static function () use ( &$seen ) { $seen++; return null; } );
ZML_See::$now = $now + 30;
ZML_See::pass();
$soon = $seen;
$run();
zmh_ok( 0 === $soon && 1 === $seen, 'a photo queued under a minute ago is left for the next run: its Media row is saved after it is heard' );

$fresh();
$a = zmh_att();
$camera( $a );
$seen = 0;
$reader( static function () use ( &$seen ) { $seen++; return null; } );
$d = $run();
zmh_ok( 0 === $seen && 1 === $d['dropped'] && 'dropped' === $row_of( $a )['state'], 'a photo that never became a Media photo is dropped, not read' );

$fresh();
$good = $taken();
$bad  = $taken();
$ZMH['crash'] = $ZMH['files'][ $bad ];
$seen = 0;
$reader( static function () use ( &$seen ) { $seen++; return null; } );
$died = 0;
for ( $i = 0; $i < 3; $i++ ) { try { $run(); } catch ( Throwable $e ) { $died++; } }
$mid = $row_of( $bad );
$then = $seen;
$run();
unset( $ZMH['crash'] );
zmh_ok( 3 === $died && 0 === $then && 3 === (int) $mid['tries'] && 'failed' === $row_of( $bad )['state'] && 1 === $seen && 'waiting' === $row_of( $good )['state'] && 0 === (int) $row_of( $good )['tries'], 'a photo that kills the run spends its try first: after three it has failed, and the queue moves on' );

// ------------------------------------------------------------------------------------------------ the copy that is sent
$fresh();
$uses( array( 'sign' => 'watch', 'paper' => 'watch' ) );
$secret = zmh_seg( 0xE1, "Exif\0\0GPSLatitude 45.5231 Camera Seven" ) . zmh_seg( 0xE2, 'ICC profile' ) . zmh_seg( 0xED, 'IPTC Springfield' ) . zmh_seg( 0xFE, 'a comment 45.5231' );
$a = zmh_att( zmh_jpeg( $secret ) );
$media( $a );
$camera( $a );
$ZMH['size'] = array( 'width' => 4000, 'height' => 3000 );
$GLOBALS['SENT'] = array();
$reader( null );
$run();
$req   = $GLOBALS['SENT'][0] ?? array();
$bytes = (string) base64_decode( (string) ( $req['image_b64'] ?? '' ), true );
zmh_same( zmh_jpeg(), $bytes, 'the copy is the picture alone: no place, camera, profile or comment' );
zmh_same( array( 'open', 'upright', 'resize 1024x1024', 'quality 82' ), $ZMH['editor'], '... turned upright and at most 1024 px on its long side, never cropped' );
zmh_ok( array( 'image_b64', 'mime', 'words', 'kinds' ) === array_keys( $req ) && 'image/jpeg' === $req['mime'] && array( 'Example Co', 'Example Works' ) === $req['words'] && array( 'sign', 'paper' ) === $req['kinds'], 'sent with it: the names to look for and the uses that are on, and nothing else' );
zmh_same( array(), glob( ZMH_DIR . '/zml-see-*' ), 'the copy is not left on disk' );
$ZMH['size'] = array( 'width' => 640, 'height' => 480 );
$run();
zmh_same( array( 'open', 'upright', 'quality 82' ), $ZMH['editor'], 'a small photo is not made larger' );

// ------------------------------------------------------------------------------------------------ keeping, and forgetting
$fresh();
$uses( array( 'sign' => 'watch' ) );
$a = $taken();
$b = $taken();
$wpdb->pdo->query( "UPDATE wp_zml_see SET state = 'read', queued_at = '" . gmdate( 'Y-m-d H:i:s', strtotime( '-14 months', $now ) ) . "' WHERE media_id = $a" );
$wpdb->pdo->query( "UPDATE wp_zml_see SET state = 'read', queued_at = '" . gmdate( 'Y-m-d H:i:s', strtotime( '-12 months', $now ) ) . "' WHERE media_id = $b" );
ZML_See::pass();
zmh_ok( null === $row_of( $a ) && null !== $row_of( $b ), 'readings go after 13 months' );

$fresh();
$read = $taken();
$wait = $taken();
$wpdb->pdo->query( "UPDATE wp_zml_see SET state = 'read' WHERE media_id = $read" );
$ZMH['uid'] = BOSS;
ZML_See::handle_post( array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => $OFF, 'words' => $WORDS ) );
$camera( zmh_att() );
zmh_ok( 'read' === $row_of( $read )['state'] && 'dropped' === $row_of( $wait )['state'] && ! isset( $ZMH['cron']['zml_see_pass'] ) && 2 === $n_rows(), 'every use turned Off: what waits is dropped, what was read stays, the pass stops, and nothing more is queued' );
$wpdb->pdo->query( "UPDATE wp_zml_see SET queued_at = '2025-01-01 00:00:00'" );
ZML_See::daily();
zmh_ok( 0 === $n_rows() && ! isset( $ZMH['cron']['zml_see_forget'] ), 'the daily delete runs with every use Off, and goes away with the last row' );
$ZMH['cron'] = array( 'zml_see_pass' => array( 1, 'x' ), 'zml_see_forget' => array( 1, 'daily' ), 'another' => array( 1, 'daily' ) );
zml_deactivate();
zmh_same( array( 'another' ), array_keys( $ZMH['cron'] ), 'switching the apps off leaves neither event behind' );

$uses( array( 'sign' => 'watch' ) );
$a = $taken();
$b = $taken();
do_action( 'delete_attachment', $a, null );
zmh_ok( null === $row_of( $a ) && null !== $row_of( $b ), 'a photo deleted from WordPress takes its reading with it' );

// ------------------------------------------------------------------------------------------------ On, and what it needs
$uses( array( 'sign' => 'on', 'trailer' => 'on', 'paper' => 'on' ) );
zmh_same( 'app', ZML_See::on_ok(), 'On needs an app that keeps the logs' );
zmh_ok( 'watch' === ZML_See::uses()['sign'] && ZML_See::reader_on() && ! ZML_See::acting() && ZML_See::watch_line() === ZML_See::sentence(), '... without one it reads as Watch only, and the camera says nothing is done' );
$app( array( 'did' => 'logged' ) );
zmh_same( array( 'sign' => 'on', 'trailer' => 'on', 'paper' => 'off', 'product' => 'off' ), ZML_See::uses(), 'with one: signs and trailers may be On, paperwork may not' );
zmh_same( array( 'sign' => 'on', 'trailer' => 'watch', 'paper' => 'off', 'product' => 'off' ), ZML_See::sanitize_uses( array( 'sign' => 'on', 'trailer' => 'watch', 'paper' => 'on', 'product' => 'on', 'x' => 'on' ) ), 'and only that is saved' );
zmh_ok( ZML_See::acting() && ZML_See::on_line() === ZML_See::sentence(), 'On: the camera says what is done' );
$save( array( 'sign' => 'on' ), "  Photos <b>are</b>   read.\n" . str_repeat( 'x', 300 ) );
zmh_ok( 0 === strpos( ZML_See::sentence(), 'Photos are read. xxx' ) && 200 === strlen( ZML_See::sentence() ), "the camera's line in the business's own words: one line, no tags, 200 characters" );
$save( array( 'sign' => 'on' ) );
zmh_ok( 0 === strpos( ZML_See::sentence(), 'Photos are read.' ), 'a save without the line keeps it' );
$save( array( 'sign' => 'on' ), '' );
zmh_same( ZML_See::on_line(), ZML_See::sentence(), 'and an empty one is the usual words again' );
add_filter( 'zml_see_reader_words', static function () { return 'an outside service'; } );
zmh_ok( false !== strpos( ZML_See::watch_line(), 'read by an outside service' ) && false !== strpos( ZML_See::on_line(), 'read by an outside service' ), 'a site whose reader is another service says so in both lines' );
remove_all_filters( 'zml_see_reader_words' );

$look = $ZMH['options']['zml_photo_look'];
unset( $ZMH['options']['zml_photo_look'] );
$uses( array( 'sign' => 'on', 'trailer' => 'on' ) );
zmh_ok( 'off' === ZML_See::uses()['trailer'] && ! ZML_See::offered( 'trailer' ), 'no trailers listed: the trailer use is not offered, and a stored On reads Off' );
$ZMH['options']['zml_photo_look'] = $look;

// ------------------------------------------------------------------------------------------------ a reading that leads to a log
$fresh();
$save( array( 'sign' => 'on' ) );
$reader( $SIGN );
$app( array( 'did' => 'logged', 'why' => '' ) );
$a   = $taken();
$mid = ZML_See::media_row( $a );
$d   = $run();
$r   = $row_of( $a );
zmh_ok( 1 === $d['read'] && 1 === $d['acted'] && 'our_sign' === $r['label'] && 'logged' === $r['acted'] && '' !== (string) $r['acted_at'], 'On: a photo of our sign is handed to the app, and what it did is kept' );
zmh_same( array( array( 'use' => 'sign', 'media' => $mid, 'user_id' => ALEX, 'which_trailer' => 'not_sure', 'words' => array( 'Example Co', 'Example Works' ), 'vehicles' => array(), 'trailer_words' => array() ) ), $GLOBALS['ASKED'], '... once, as its Media photo and its taker' );
$run();
zmh_ok( '' === ZML_See::act( (int) $r['id'], $a, 'sign', $SIGN ) && 1 === count( $GLOBALS['ASKED'] ), 'and never asked again' );

$fresh();
$save( array( 'sign' => 'watch', 'trailer' => 'on' ) );
$reader( $TRAILER );
$app( array( 'did' => 'dropped_off' ) );
$a = $taken();
$run();
$ask = $GLOBALS['ASKED'][0] ?? array();
zmh_ok( 'dropped_off' === $row_of( $a )['acted'] && 'trailer' === $ask['use'] && 'box' === $ask['which_trailer'] && array( 'trailer_box', 'trailer_spare' ) === $ask['vehicles'] && array( 'Example Works' ) === $ask['trailer_words'], 'a trailer: asked with which one it is, the company vehicles it can be, and the names that say so' );
$reader( $SIGN );
$b = $taken();
$run();
zmh_ok( 'our_sign' === $row_of( $b )['label'] && '' === $row_of( $b )['acted'] && 1 === count( $GLOBALS['ASKED'] ), 'a sign with only trailers On is read and never handed on' );
$reader( array_merge( $TRAILER, array( 'which_trailer' => 'gone' ) ) );
$c = $taken();
$run();
zmh_ok( 'other' === $row_of( $c )['label'] && 'not_sure' === json_decode( $row_of( $c )['form'], true )['which_trailer'] && 1 === count( $GLOBALS['ASKED'] ), "a trailer that is not on the business's list is not ours" );
$reader( $TRAILER, array() );
$e = $taken();
$run();
zmh_ok( 'other' === $row_of( $e )['label'] && 1 === count( $GLOBALS['ASKED'] ), 'nor is one with none of its names read on it' );

$fresh();
$save( array( 'sign' => 'on' ) );
$reader( $SIGN );
$app( array( 'did' => 'logged' ) );
$a = zmh_att();
$media( $a, JORDAN );
$camera( $a );
$run();
zmh_ok( 'none' === $row_of( $a )['acted'] && 'no_media_row' === $row_of( $a )['acted_why'] && array() === $GLOBALS['ASKED'], "a photo that is now someone else's is never handed on" );
$app( array( 'did' => 'made up', 'why' => 'x' ) );
$b = $taken();
$run();
zmh_ok( 'none' === $row_of( $b )['acted'] && 'no_answer' === $row_of( $b )['acted_why'], 'an answer that is not on the list is no answer' );
foreach ( array( 'asking', 'taken_back', 'proved' ) as $word ) {
	$app( array( 'did' => $word ) );
	$b = $taken();
	$run();
	zmh_same( 'none', $row_of( $b )['acted'], "an app cannot answer '{$word}'" );
}
$app( static function () { throw new RuntimeException( 'x' ); } );
$b = $taken();
$d = $run();
zmh_ok( 1 === $d['read'] && 'error' === $row_of( $b )['acted'] && 'runtimeexception' === $row_of( $b )['acted_why'], 'an app that breaks is kept as an error, and the pass goes on' );
$app( array( 'did' => 'nothing', 'why' => 'Already out <b>at 12 Example Rd</b>, and a long tail of words' ) );
$b = $taken();
$run();
zmh_ok( 'nothing' === $row_of( $b )['acted'] && 1 === preg_match( '/\A[a-z0-9_]{1,24}\z/', $row_of( $b )['acted_why'] ), 'a reason is a short code, never words' );
$claimed = '';
$app( static function () use ( $wpdb, &$claimed ) { $claimed = $wpdb->pdo->query( "SELECT acted FROM wp_zml_see ORDER BY id DESC LIMIT 1" )->fetchColumn(); return array( 'did' => 'logged' ); } );
$b = $taken();
$run();
zmh_same( 'asking', $claimed, 'the reading is claimed before the app is asked, so a run that dies there says so' );

// ------------------------------------------------------------------------------------------------ only what was promised when it was taken
$fresh();
$save( array( 'sign' => 'watch' ) );
$app( array( 'did' => 'logged' ) );
$a = $taken();
$run();
$save( array( 'sign' => 'on' ) );
$reader( $SIGN );
$run();
zmh_ok( 'read' === $row_of( $a )['state'] && 'our_sign' === $row_of( $a )['label'] && '' === $row_of( $a )['acted'] && array() === $GLOBALS['ASKED'], 'a photo queued on Watch only is never acted on after the switch to On' );
foreach ( array( 'watch' => '', 'none' => '', 'on' => 'logged' ) as $shown => $did ) {
	$b = $taken( ALEX, array( 'see_shown' => $shown ) );
	$run();
	zmh_same( $did, $row_of( $b )['acted'], "the camera's line at the shutter was '{$shown}'" );
}
$b = $taken( ALEX, array( 'see_shown' => null, 'captured_at' => '2026-12-16 17:58:00' ) );
$c = $taken( ALEX, array( 'see_shown' => null, 'captured_at' => '2026-12-16 18:05:00' ) );
$run();
zmh_ok( '' === $row_of( $b )['acted'] && 'logged' === $row_of( $c )['acted'], 'a photo taken before the use went On is never acted on, however late it arrives; one taken after is' );
$fresh();
$save( array( 'sign' => 'on' ) );
$reader( $SIGN );
$r = $upload( ALEX, array( 'captured_at' => '2026-12-16 18:05:00' ) );
$wpdb->pdo->query( 'UPDATE wp_zml_see SET queued_at = "2026-12-16 17:00:00"' );
$run();
$row = $rows()[0];
zmh_ok( $r->ok && 'read' === $row['state'] && 'our_sign' === $row['label'] && '' === $row['on_uses'] && '' === $row['acted'], 'a photo added in Media, where nothing says what is done with it, is read and never acted on by itself' );

$fresh();
$save( array( 'sign' => 'on', 'trailer' => 'watch' ) );
$a = $taken();
zmh_same( 'sign', $row_of( $a )['on_uses'], 'a row keeps the uses that were On when it was taken' );
$save( array( 'sign' => 'on', 'trailer' => 'on' ) );
$reader( $TRAILER );
$app( array( 'did' => 'dropped_off' ) );
$run();
zmh_ok( 'our_trailer' === $row_of( $a )['label'] && '' === $row_of( $a )['acted'], '... so a trailer photo from before trailers went On is not acted on' );

// ------------------------------------------------------------------------------------------------ busy, and given back
$fresh();
$save( array( 'sign' => 'on' ) );
$k = 0;
$reads = 0;
$reader( static function () use ( &$reads, $SIGN ) { $reads++; return $SIGN + array( 'words_found' => array( 'Example Co' ), 'ms' => 1 ); } );
$app( static function () use ( &$k ) { return 1 === ++$k ? array( 'did' => 'nothing', 'why' => 'busy' ) : array( 'did' => 'logged' ); } );
$a = $taken();
$run();
$w = $row_of( $a );
$run();
zmh_ok( 'read' === $w['state'] && '' === $w['acted'] && 'logged' === $row_of( $a )['acted'] && 1 === $reads && 2 === $k && array( 'Example Co' ) === $GLOBALS['ASKED'][1]['words'], 'a busy app is asked again by the next run, from the reading kept: the photo is not looked at twice' );

$fresh();
$app( array( 'did' => 'logged' ) );
$a = $taken();
$save( array( 'sign' => 'watch' ) );
$reader( $SIGN );
$run();
$save( array( 'sign' => 'on' ) );
$run();
$run();
zmh_ok( 'our_sign' === $row_of( $a )['label'] && '' === $row_of( $a )['acted'], 'a photo read while its use was on Watch only is never acted on later by itself' );

// ------------------------------------------------------------------------------------------------ a person asks for their own week
$week = static function ( int $uid, string $source, string $at, array $x = array() ) use ( $media ) { $a = zmh_att(); $media( $a, $uid, array_merge( array( 'source_app' => $source, 'created_at' => $at ), $x ) ); return $a; };
$fresh();
$save( array( 'sign' => 'on' ) );
$a = $week( ALEX, 'zdz-camera', '2026-12-14 09:00:00' );
$b = $week( ALEX, 'zdz-media', '2026-12-12 09:00:00' );
$no = array(
	'one taken for another app'    => $week( ALEX, 'zdz-camera', '2026-12-15 09:00:00', array( 'meta_json' => '{"for":{"app":"route-planner"}}' ) ),
	"another app's own"            => $week( ALEX, 'route-planner', '2026-12-15 09:00:00' ),
	'one over a week old'          => $week( ALEX, 'zdz-camera', '2026-12-01 09:00:00' ),
	'one with no place'            => $week( ALEX, 'zdz-camera', '2026-12-15 09:00:00', array( 'gps_lat' => null ) ),
	"someone else's"               => $week( JORDAN, 'zdz-camera', '2026-12-15 09:00:00' ),
	'one moved from someone else'  => $week( ALEX, 'zdz-camera', '2026-12-15 09:00:00', array( 'meta_json' => '{"uploaded_by":9}' ) ),
	'one taken 6 days 23 hours ago, uploaded today' => $week( ALEX, 'zdz-media', '2026-12-16 08:00:00', array( 'captured_at' => '2026-12-09 19:00:00' ) ),
);
$r = ZML_See::catch_up( ALEX );
zmh_ok( is_array( $r ) && 2 === $r['queued'] && 'sign' === $row_of( $a )['on_uses'] && 'camera' === $row_of( $a )['source'] && 'upload' === $row_of( $b )['source'], "a person's own camera photos and uploads of the week, with a place, are handed to the reader when they ask" );
foreach ( $no as $l => $x ) { zmh_same( null, $row_of( $x ), "the catch-up leaves out {$l}" ); }
zmh_same( 'wait', ZML_See::catch_up( ALEX ), 'one press a minute' );
zmh_same( 'excluded', ZML_See::catch_up( DEVICE ), 'never the shared device' );
zmh_same( 'excluded', ZML_See::catch_up( CODED ), 'never a Privacy View account' );
$save( array( 'sign' => 'watch' ) );
zmh_same( 'off', ZML_See::catch_up( JORDAN ), 'not while nothing is On' );

$fresh();
$save( array( 'sign' => 'watch' ) );
$x = array();
foreach ( array( 'waiting', 'dropped', 'mine', 'wrong', 'other' ) as $i => $l ) { $x[ $l ] = $week( ALEX, 'zdz-camera', '2026-12-15 09:0' . $i . ':00' ); ZML_See::queue( $x[ $l ], ALEX, 'camera' ); }
$kept = "state = 'read', form = '" . json_encode( $SIGN ) . "', words = '[\"Example Co\"]'";
$wpdb->pdo->query( "UPDATE wp_zml_see SET state = 'dropped', tries = 2 WHERE media_id = {$x['dropped']}" );
$wpdb->pdo->query( "UPDATE wp_zml_see SET {$kept}, label = 'our_sign' WHERE media_id = {$x['mine']}" );
$wpdb->pdo->query( "UPDATE wp_zml_see SET {$kept}, label = 'our_sign', verdict = 'wrong' WHERE media_id = {$x['wrong']}" );
$wpdb->pdo->query( "UPDATE wp_zml_see SET {$kept}, label = 'other' WHERE media_id = {$x['other']}" );
$save( array( 'sign' => 'on' ) );
$app( array( 'did' => 'logged' ) );
$r = ZML_See::catch_up( ALEX );
zmh_ok( 0 === $r['queued'] && 3 === $r['again'] && 2 === $r['done'], 'photos never read are read again, and a reading of ours from Watch only is handed on; one marked Wrong or read as something else is done with' );
$reads = 0;
$reader( static function () use ( &$reads ) { $reads++; return null; } );
$run();
zmh_ok( 'logged' === $row_of( $x['mine'] )['acted'] && '' === $row_of( $x['wrong'] )['acted'] && '' === $row_of( $x['other'] )['acted'] && 1 === count( $GLOBALS['ASKED'] ), '... and that one is acted on from its reading, with no reader needed' );
$reader( $SIGN );
$run();
zmh_ok( 'logged' === $row_of( $x['waiting'] )['acted'] && 'logged' === $row_of( $x['dropped'] )['acted'], 'the others are read, then acted on' );
$ZMH['transients'] = array();
$r = ZML_See::catch_up( ALEX );
zmh_ok( 0 === $r['queued'] + $r['again'] && 5 === $r['done'], 'a second time there is nothing left to do' );

$fresh();
$old = $week( ALEX, 'zdz-camera', '2026-12-11 09:00:00' );
for ( $i = 0; $i < 61; $i++ ) {
	$y = $week( ALEX, 'zdz-camera', '2026-12-15 09:00:00', $i % 2 ? array( 'meta_json' => '{"for":"route-planner"}' ) : array() );
	if ( ! ( $i % 2 ) ) { $wpdb->pdo->query( "INSERT INTO wp_zml_see ( media_id, user_id, source, queued_at, state, label, verdict, acted, on_uses ) VALUES ( $y, 7, 'camera', '2026-12-15 10:00:00', 'read', 'other', '', '', '' )" ); }
}
$r = ZML_See::catch_up( ALEX );
zmh_ok( 1 === $r['queued'] && 31 === $r['done'] && null !== $row_of( $old ), 'photos already looked at, or taken for another app, never use up the 60: an older one of the week is still reached' );
$fresh();
for ( $i = 0; $i < 63; $i++ ) { $week( ALEX, 'zdz-camera', '2026-12-15 09:00:00' ); }
zmh_same( 60, ZML_See::catch_up( ALEX )['queued'], 'at most 60 a press' );
$ZMH['transients'] = array();
zmh_same( 60, ZML_See::catch_up( ALEX )['ahead'], 'and it says how many are ahead of them' );

// ------------------------------------------------------------------------------------------------ which photo is read first, and the run's budget
$fresh();
$reader( $SIGN );
$near = $week( ALEX, 'zdz-camera', '2026-12-10 04:00:00' );
ZML_See::queue( $near, ALEX, 'camera', 0, null, true );
$ups = array();
for ( $i = 0; $i < 4; $i++ ) { $ups[] = $y = $week( ALEX, 'zdz-media', '2026-12-10 0' . $i . ':00:00' ); ZML_See::queue( $y, ALEX, 'upload', 0, 'none' ); }
$new = array();
for ( $i = 0; $i < 3; $i++ ) { $new[] = $y = $week( ALEX, 'zdz-camera', '2026-12-16 17:0' . $i . ':00' ); ZML_See::queue( $y, ALEX, 'camera', 0, 'on' ); }
$run();
$state = static function ( int $a ) use ( $row_of ) { return $row_of( $a )['state']; };
zmh_ok( 'logged' === $row_of( $near )['acted'] && 'read' === $state( $new[2] ) && 'read' === $state( $new[1] ) && 'queued' === $state( $new[0] ), 'a photo near its 7 days that can still act is read first, then the newest' );
zmh_same( array( 'queued' ), array_values( array_unique( array_map( $state, $ups ) ) ), '... and old uploads that cannot act wait their turn' );

$fresh();
$a = $taken();
$wpdb->pdo->query( "UPDATE wp_zml_see SET {$kept}, label = 'our_sign'" );
$did  = array();
$left = ZML_See::act_read( $did, microtime( true ) - 30 );
zmh_ok( 1 === $left && array() === $GLOBALS['ASKED'], 'readings handed on are acted on only inside their share of the run' );
$did = array();
zmh_ok( 0 === ZML_See::act_read( $did, microtime( true ) ) && 'logged' === $row_of( $a )['acted'], '... and by the next run otherwise' );
$fresh();
$a = $taken();
$b = $taken();
$wpdb->pdo->query( "UPDATE wp_zml_see SET {$kept}, label = 'our_sign'" );
$app( static function () use ( $wpdb ) { $wpdb->pdo->query( "UPDATE wp_zml_see SET verdict = 'wrong' WHERE acted = ''" ); return array( 'did' => 'logged' ); } );
$run();
zmh_ok( 1 === count( $GLOBALS['ASKED'] ) && 1 === count( array_filter( $rows(), static function ( $r ) { return 'logged' === $r['acted']; } ) ), 'a Wrong marked while a run works through its readings is honoured' );

// ------------------------------------------------------------------------------------------------ taken back, and answered later
$fresh();
$save( array( 'sign' => 'on', 'trailer' => 'on' ) );
$reader( $SIGN );
$app( array( 'did' => 'logged' ) );
$a = $taken();
$b = $taken();
$run();
do_action( 'zdz_see_taken_back', ZML_See::media_row( $a ) );
zmh_ok( 'taken_back' === $row_of( $a )['acted'] && 'logged' === $row_of( $b )['acted'], 'the person says it is not one: taken back, and only that one' );
$reader( $TRAILER );
$app( array( 'did' => 'moved' ) );
$c = $taken();
$run();
do_action( 'zdz_see_taken_back', ZML_See::media_row( $c ), 'start' );
$half = $row_of( $c )['acted'];
do_action( 'zdz_see_taken_back', ZML_See::media_row( $c ), 'end' );
zmh_ok( 'picked_up' === $half && 'taken_back' === $row_of( $c )['acted'], 'one half of a moved trailer taken back keeps the other half; then the other goes too' );
$app( array( 'did' => 'asked', 'why' => 'which' ) );
$e = $taken();
$run();
zmh_same( 'asked', $row_of( $e )['acted'], 'an app may ask its taker first' );
do_action( 'zdz_see_answered', ZML_See::media_row( $b ), 'proved', '' );
do_action( 'zdz_see_answered', ZML_See::media_row( $e ), 'asking', '' );
do_action( 'zdz_see_answered', ZML_See::media_row( $e ), array( 'proved' ), '' );
zmh_ok( 'logged' === $row_of( $b )['acted'] && 'asked' === $row_of( $e )['acted'], 'an answer changes only a reading that was asked, and only to a word on the list' );
do_action( 'zdz_see_answered', ZML_See::media_row( $e ), 'proved', 'Their Yes' );
zmh_ok( 'proved' === $row_of( $e )['acted'] && 'theiryes' === $row_of( $e )['acted_why'], 'what the answer led to replaces it' );
$c7 = ZML_See::acted_counts( 7 );
zmh_ok( 1 === $c7['logged'] && 2 === $c7['taken_back'] && 1 === $c7['proved'] && 0 === $c7['asked'], 'and the counts follow' );
do_action( 'zdz_see_taken_back', ZML_See::media_row( $e ) );
zmh_same( 'taken_back', $row_of( $e )['acted'], 'an undo takes that back too' );
do_action( 'zdz_see_taken_back', 'x' );
do_action( 'zdz_see_answered', 0, 'proved' );

// ------------------------------------------------------------------------------------------------ Right, Wrong, and the brake
$fresh();
$mark = static function ( int $row, string $v, string $nonce = 'nonce-zml_see_mark' ) { return ZML_See::handle_post( array( 'zml_see_mark' => 1, '_zml_see' => $nonce, 'row' => (string) $row, 'mark' => $v ) ); };
$read = static function ( string $label, int $n ) use ( $wpdb ) {
	$ids = array();
	for ( $i = 0; $i < $n; $i++ ) { $wpdb->insert( 'wp_zml_see', array( 'media_id' => mt_rand( 100000, 9999999 ), 'user_id' => ALEX, 'source' => 'camera', 'queued_at' => '2026-12-16 10:00:00', 'state' => 'read', 'label' => $label, 'read_at' => '2026-12-16 10:05:00' ) ); $ids[] = $wpdb->insert_id; }
	return $ids;
};
$ZMH['uid'] = BOSS;
$save( array( 'sign' => 'on', 'trailer' => 'on' ) );
$s = $read( 'our_sign', 3 );
$t = $read( 'our_trailer', 2 );
$said = array( $mark( $s[0], 'wrong' ), $mark( $s[1], 'wrong' ), $mark( $t[0], 'wrong' ), $mark( $t[1], 'wrong' ) );
zmh_ok( array_fill( 0, 4, 'marked' ) === $said && 'on' === ZML_See::uses()['sign'], 'two Wrongs of a use leave it On' );
$mark( $s[2], 'wrong' );
zmh_ok( 'watch' === ZML_See::uses()['sign'] && 'on' === ZML_See::uses()['trailer'], 'the third puts it, and only it, back to Watch only' );
zmh_ok( false !== strpos( ZML_See::render(), 'Our yard signs went back to Watch only by itself: 3 readings were marked Wrong in 7 days' ), '... and the page says so' );
ZML_See::$now = $now + 60;
$save( array( 'sign' => 'on' ) );
zmh_same( array(), ZML_See::brake(), 'an administrator who turns it On again is not overruled by the old Wrongs' );
ZML_See::$now = $now + 3600;
$more = $read( 'our_sign', 3 );
foreach ( $more as $m ) { $last = $mark( $m, 'wrong' ); }
zmh_same( 'watch', ZML_See::uses()['sign'], '... but three new ones count' );
$save( array( 'sign' => 'on' ) );
$wpdb->pdo->query( "UPDATE wp_zml_see SET verdict_at = '2026-12-01 10:00:00'" );
$ZMH['options']['zml_see_on_since'] = array();
zmh_same( array(), ZML_See::brake(), 'Wrongs over 7 days old do not count' );
ZML_See::$now = $now;

// ------------------------------------------------------------------------------------------------ the page's locks
$row1 = (int) $rows()[0]['id'];
$ZMH['uid'] = ALEX;
$a = array( $mark( $row1, 'right' ), ZML_See::handle_post( array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => $OFF, 'words' => 'x' ) ) );
ob_start();
ZML_See::admin_page();
zmh_ok( array( 'refused', 'refused' ) === $a && '' === ob_get_clean() && 'on' === ZML_See::uses()['sign'], 'nobody but an administrator marks, saves or sees the page' );
$ZMH['uid'] = BOSS;
zmh_same( array( 'refused', 'refused', 'refused' ), array( $mark( $row1, 'right', '' ), $mark( $row1, 'right', 'nonce-zml_see_save' ), $mark( $row1, 'maybe' ) ), "each press needs its own nonce and a word on its list" );
$bad = array(
	array( 'zml_see_save' => 1, '_zml_see' => array( 'nonce-zml_see_save' ), 'uses' => $OFF, 'words' => 'x' ),
	array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => $OFF, 'words' => array( 'x' ) ),
	array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => 'off', 'words' => 'x' ),
	array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => $OFF, 'words' => 'x', 'on_line' => array( 'x' ) ),
	array( 'zml_see_mark' => 1, '_zml_see' => 'nonce-zml_see_mark', 'row' => $row1, 'mark' => array( 'wrong' ) ),
	array( 'zml_see_mark' => 1, '_zml_see' => 'nonce-zml_see_mark', 'row' => array( $row1 ), 'mark' => 'wrong' ),
);
zmh_same( array_fill( 0, count( $bad ), 'refused' ), array_map( array( 'ZML_See', 'handle_post' ), $bad ), 'a list where a word goes is refused' );
zmh_same( 'marked', $mark( $row1, 'right' ), 'an administrator marks a reading Right' );

// ------------------------------------------------------------------------------------------------ the page
$fresh();
$save( array( 'sign' => 'watch', 'trailer' => 'on' ) );
$a = zmh_att();
$media( $a, JORDAN );
$wpdb->insert( 'wp_zml_see', array( 'media_id' => $a, 'user_id' => JORDAN, 'source' => 'upload', 'queued_at' => '2026-12-16 10:00:00', 'state' => 'read', 'label' => 'our_trailer', 'read_at' => '2026-12-16 10:05:00', 'verdict' => 'wrong', 'verdict_at' => '2026-12-16 11:00:00', 'acted' => 'picked_up', 'acted_at' => '2026-12-16 10:06:00' ) );
$wpdb->insert( 'wp_zml_see', array( 'media_id' => 424242, 'user_id' => 98765, 'source' => 'camera', 'queued_at' => '2026-12-01 10:00:00', 'state' => 'read', 'label' => 'our_sign', 'read_at' => '2026-12-01 10:05:00' ) );
ob_start();
ZML_See::admin_page();
$p = (string) ob_get_clean();
$c7 = ZML_See::counts( 7 );
zmh_ok( 1 === $c7['labels']['our_trailer'] && 0 === $c7['labels']['our_sign'] && 1 === ZML_See::counts( 30 )['labels']['our_sign'] && 1 === $c7['wrong'], 'counts by kind, over 7 and 30 days' );
zmh_ok( false === stripos( $p, 'Jordan' ) && false === stripos( $p, 'Alex' ) && false === strpos( $p, '98765' ), 'the page names no person and prints no id of one' );
zmh_ok( false !== strpos( $p, '?zdz_media=' ) && false !== strpos( $p, 'Picked up a trailer' ) && false !== strpos( $p, 'Log the yard sign' ) && false !== strpos( $p, '(no longer in Media)' ), "it shows each photo by the theme's gated address, what it led to, or what it would offer" );
zmh_same( 2, substr_count( $p, '<option value="on"' ), 'On is offered for signs and trailers only' );
zmh_ok( false === strpos( $p, 'nothing is answering' ) && false === strpos( $p, 'log nothing until' ), 'nothing waits and every trailer has its name: no warnings' );
$wpdb->insert( 'wp_zml_see', array( 'media_id' => 434343, 'user_id' => ALEX, 'source' => 'camera', 'queued_at' => '2026-12-16 10:00:00', 'state' => 'waiting' ) );
ZML_See::save_settings( array( 'trailer' => 'on' ), "Example <b>&</b> \"Co\"\nExample Works Incorporated\nEXAMPLE-CO." );
$p = ZML_See::render();
zmh_ok( false !== strpos( $p, 'nothing is answering for the reader now' ), 'photos waiting: the page says nothing answers' );
zmh_ok( false !== strpos( $p, 'Example &amp; &quot;Co&quot;' ) && false === strpos( $p, 'Example & "Co"' ), 'what an administrator typed is escaped' );
zmh_same( array( 'The box trailer' => array( 'Example Works' ) ), ZML_See::trailer_words_missing(), "a trailer whose own name is not a line by itself: a longer line does not stand in for it, letters and digits are what count" );
zmh_ok( false !== strpos( $p, 'Photos of &quot;The box trailer&quot; log nothing until a line here is just its name: &quot;Example Works&quot;' ), '... and the page says so while trailers are On' );
$uses( array( 'trailer' => 'watch' ) );
zmh_ok( false === strpos( ZML_See::render(), 'log nothing until' ), '... and not on Watch only, when nothing is logged anyway' );
remove_all_filters( 'zdz_see_act' );
$p = ZML_See::render();
zmh_ok( 0 === substr_count( $p, '<option value="on"' ) && false !== strpos( $p, 'On (log it) needs an app that keeps such a log' ), 'no app keeps the logs: On is not offered, and the page says why' );
unset( $ZMH['options']['zml_photo_look'] );
zmh_ok( false !== strpos( ZML_See::render(), "none of the business&#039;s trailers are listed" ) && false === strpos( ZML_See::render(), 'name="uses[trailer]"' ), 'no trailers listed: the page says where they are listed, and offers no switch' );
$ZMH['options']['zml_photo_look'] = $look;
$ZMH['menu'] = array();
do_action( 'admin_menu' );
$out  = apply_filters( 'zdz_export_non_portable_option_patterns', array( '/_db_version$/' ) );
$left = array_values( array_filter( array( 'zml_see_db', 'zml_see_on_since', 'zml_see_brake', 'zml_see_uses', 'zml_see_words', 'zml_photo_look' ), static function ( $o ) use ( $out ) { return array() === array_filter( $out, static function ( $re ) use ( $o ) { return (bool) preg_match( $re, $o ); } ); } ) );
zmh_ok( '/_db_version$/' === $out[0] && array( 'zml_see_uses', 'zml_see_words', 'zml_photo_look' ) === $left, 'a copy of the settings for another site never says that this one has made its table' );
$mine = array_values( array_filter( $ZMH['menu'], static function ( $m ) { return 'zml-photo-reader' === ( $m[4] ?? '' ); } ) );
zmh_ok( 1 === count( $mine ) && array( 'zdz-core-settings', 'Photo reader', 'Photo reader', 'manage_options' ) === array_slice( $mine[0], 0, 4 ), 'the page is under Zorderz, for administrators' );

// ------------------------------------------------------------------------------------------------ the camera's half (last: a constant stays)
$app( array( 'did' => 'logged' ) );
$uses( array( 'sign' => 'on' ) );
if ( ! defined( 'ZCAM_VERSION' ) ) { define( 'ZCAM_VERSION', '1.0.0' ); }
if ( ! defined( 'ZCAM_SEE_LINE' ) ) {
	zmh_ok( 'camera' === ZML_See::on_ok() && 'watch' === ZML_See::uses()['sign'] && false !== strpos( ZML_See::render(), 'needs a Camera that says what is done' ), "a Camera that does not show the reader's line: On reads as Watch only, and the page says why" );
	define( 'ZCAM_SEE_LINE', true );
}
zmh_ok( '' === ZML_See::on_ok() && 'on' === ZML_See::uses()['sign'], 'a Camera that does: On is On' );

zmh_same( array(), $ZMH['notices'], 'no PHP warning or notice in the whole run' );
zmh_done();
