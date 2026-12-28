<?php
/**
 * The photo reader's product look (ZML_Product_Look) against a database: when it is offered, the drafts the pass keeps, an
 * administrator's Right, Save and Clear with the tags they put on a photo, older readings sent back, and its page section.
 *
 * Run: php tests/unit/test-media-product-look.php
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

/** The business's look, as an Identity Pack leaves it. */
$LOOK = array(
	'label' => 'Planters', 'tag' => 'planter', 'none' => 'No planter', 'about' => 'planters on porches and steps',
	'kinds' => array( array( 'key' => 'porch', 'label' => 'Porch planter', 'look' => 'clay or metal on a porch' ), array( 'key' => 'step', 'label' => 'Step planter' ), array( 'key' => 'top_rail', 'label' => 'Railing planter' ) ),
	'questions' => array(
		array( 'key' => 'fitted', 'label' => 'Fitted', 'options' => array( array( 'key' => 'yes', 'label' => 'Fitted', 'draft' => 'looks fitted', 'tag' => 'fitted' ), array( 'key' => 'no', 'label' => 'Not fitted', 'tag' => 'not-fitted' ) ) ),
		array( 'key' => 'pot', 'label' => 'Pot', 'when' => array( 'fitted' => array( 'yes' ) ), 'options' => array( array( 'key' => 'clay', 'label' => 'Clay', 'draft' => 'clay' ), array( 'key' => 'metal', 'label' => 'Metal' ) ) ),
		array( 'key' => 'folds', 'label' => 'Folds', 'person' => false, 'options' => array( array( 'key' => 'folds' ) ) ),
	),
);
$DRAFT = array( 'main_kind' => 'porch', 'kinds_seen' => array( 'porch', 'step' ), 'count' => 1, 'fitted' => 'yes', 'pot' => 'clay', 'folds' => 'folds' );
$OTHER = array( 'what' => 'none_of_these', 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' );
$SIGN  = array( 'what' => 'yard_sign', 'standing' => 'in_the_ground' ) + $OTHER;
$ZMH['options']['zml_photo_look'] = $LOOK;

$row_of = static function ( int $att ) use ( $wpdb ) { return $wpdb->pdo->query( 'SELECT * FROM wp_zml_see WHERE media_id = ' . $att )->fetch( PDO::FETCH_ASSOC ) ?: null; };
$label  = static function ( int $att ) use ( $row_of ) { return json_decode( (string) $row_of( $att )['product_label'], true ); };
$uses   = static function ( array $u ) { $GLOBALS['ZMH']['options']['zml_see_uses'] = $u; };
$tags   = static function ( int $att ) use ( $wpdb ) { return json_decode( (string) $wpdb->pdo->query( 'SELECT meta_json FROM wp_zdz_user_media WHERE wp_attachment_id = ' . $att )->fetchColumn(), true )['tags'] ?? array(); };
$reader = static function ( array $answer ) {
	remove_all_filters( 'zdz_see_read' );
	add_filter( 'zdz_see_read', static function ( $v, $req ) use ( $answer ) { $GLOBALS['KINDS'][] = $req['kinds']; return array_merge( array( 'words_found' => array( 'Example Co' ), 'ms' => 1 ), $answer ); }, 10, 2 );
};
$drafts = static function ( $form, string $why = 'read' ) use ( $OTHER ) { return array( 'form' => $OTHER, 'product' => $form, 'product_why' => $why, 'product_ver' => 'p1' ); };
$taken  = static function () {
	static $id = 100;
	$a = zmh_att();
	zmh_row( ++$id, ALEX, 'team', '2026-12-16 17:30:00', array( 'wp_attachment_id' => $a, 'meta_json' => '' ) );
	apply_filters( 'zdz_photo_provenance', null, $a, array( 'source' => 'camera', 'app' => 'zdz-camera', 'user_id' => ALEX, 'see_shown' => 'on' ) );
	return $a;
};
$run    = static function () { ZML_See::$now = $GLOBALS['now'] + 120; $d = ZML_See::pass(); ZML_See::$now = $GLOBALS['now']; return $d; };
/** One photo, read with this answer. */
$read   = static function ( array $answer, array $u = array( 'product' => 'watch' ) ) use ( $uses, $reader, $taken, $run ) { $uses( $u ); $reader( $answer ); $a = $taken(); $run(); return $a; };
$press  = static function ( int $att, string $do, array $fields = array(), $nonce = 'nonce-zml_look_label' ) use ( $row_of ) { return ZML_See::handle_post( array_merge( array( 'zml_look' => 1, '_zml_look' => $nonce, 'row' => (string) $row_of( $att )['id'], 'look_do' => $do ), $fields ) ); };
$FIELDS = array( 'main_kind' => 'step', 'count' => '2', 'q' => array( 'fitted' => 'no', 'pot' => 'clay' ), 'kinds_also' => array( 'step', 'top_rail', 'top_rail' ) );

// ------------------------------------------------------------------------------------------------ when it is offered
$uses( array( 'product' => 'watch' ) );
zmh_ok( ! ZML_Product_Look::door() && 'off' === ZML_See::uses()['product'], 'a reader that does not know the look would refuse every photo: the use reads Off' );
zmh_ok( false !== strpos( ZML_See::render( '', 1, false ), 'does not know the product look yet' ) && false === strpos( ZML_See::render( '', 1, false ), 'name="uses[product]"' ), '... and the page says so and offers no switch' );
if ( ! class_exists( 'ZCH_See', false ) ) {
	/** Charts' door, standing in: the uses it can pass on. */
	final class ZCH_See { const KINDS = array( 'sign', 'trailer', 'paper', 'product' ); }
}
zmh_ok( 'watch' === ZML_See::uses()['product'] && array( 'product' ) === ZML_See::kinds() && ZML_See::reader_on() && ! ZML_See::acting(), "Charts' door knows it: Watch only reads, and never acts" );
$uses( array( 'product' => 'on' ) );
zmh_same( 'off', ZML_See::uses()['product'], 'the look is never On' );
zmh_same( array( 'off', 'watch' ), array( ZML_See::sanitize_uses( array( 'product' => 'on' ) )['product'], ZML_See::sanitize_uses( array( 'product' => 'watch' ) )['product'] ), '... nor saved so' );
$uses( array( 'product' => 'watch' ) );
$h   = ZML_See::render( '', 1, false );
$sel = substr( $h, (int) strpos( $h, 'name="uses[product]"' ), 400 );
$sel = substr( $sel, 0, (int) strpos( $sel, '</select>' ) );
zmh_ok( false !== strpos( $h, 'Planters (a draft of the kind and count, for a person to confirm)' ) && false !== strpos( $sel, 'value="watch" selected' ) && false === strpos( $sel, 'value="on"' ), "the page offers it by the business's own name, Off or Watch only" );
unset( $ZMH['options']['zml_photo_look'] );
$h = ZML_See::render( '', 1, false );
zmh_ok( 'off' === ZML_See::uses()['product'] && false !== strpos( $h, 'no product look is set up' ) && false === strpos( $h, 'id="look"' ), 'no kinds: not offered, and the page says where they come from' );
$ZMH['options']['zml_photo_look'] = $LOOK;

// ------------------------------------------------------------------------------------------------ the drafts the pass keeps
zmh_same( 'saved', ZML_See::handle_post( array( 'zml_see_save' => 1, '_zml_see' => 'nonce-zml_see_save', 'uses' => array( 'product' => 'watch' ), 'words' => 'Example Co' ) ), 'an administrator turns it on' );
$GLOBALS['KINDS'] = array();
$a = $read( $drafts( $DRAFT ), array( 'sign' => 'watch', 'product' => 'watch' ) );
$r = $row_of( $a );
zmh_ok( 'read' === $r['state'] && 'other' === $r['label'] && array( array( 'sign', 'product' ) ) === $GLOBALS['KINDS'], 'the reader is asked for the look beside the other uses' );
zmh_same( array( 'form' => $DRAFT, 'why' => 'read', 'ver' => 'p1' ), json_decode( $r['product'], true ), '... and its draft is kept on the reading' );
foreach ( array( 'an unknown kind' => array( 'main_kind' => 'fountain' ), 'free text beside it' => array( 'note' => 'free text from the reader' ), 'a count past 20' => array( 'count' => 21 ) ) as $l => $x ) {
	$b = $read( $drafts( array_merge( $DRAFT, $x ) ) );
	$k = $row_of( $b );
	zmh_ok( 'read' === $k['state'] && array( 'form' => null, 'why' => 'shape', 'ver' => '' ) === json_decode( $k['product'], true ) && false === strpos( $k['product'], 'free text' ), 'off the lists: no draft, and the reading still stands: ' . $l );
}
$b = $read( $drafts( null, 'busy' ) );
zmh_same( array( 'form' => null, 'why' => 'busy', 'ver' => '' ), json_decode( $row_of( $b )['product'], true ), 'no draft: why there is none is kept' );
$b = $read( array( 'form' => $OTHER, 'product' => $DRAFT ), array( 'sign' => 'watch' ) );
zmh_ok( 'read' === $row_of( $b )['state'] && null === $row_of( $b )['product'], 'not asked: nothing is kept, whatever the reader sent' );

// ------------------------------------------------------------------------------------------------ Right, Save, Clear
$a = $read( $drafts( $DRAFT ) );
zmh_same( 'look_saved', $press( $a, 'right' ), 'Right' );
zmh_same( array( 'main_kind' => 'porch', 'count' => 1, 'answers' => array( 'fitted' => 'yes', 'pot' => 'clay' ), 'kinds_also' => array( 'step' ), 'how' => 'right', 'tags' => array( 'planter', 'planter-porch', 'planter-step', 'planter-fitted' ) ), $label( $a ), 'the draft is the label' );
zmh_same( array( 'planter', 'planter-porch', 'planter-step', 'planter-fitted' ), $tags( $a ), '... and the photo is tagged' );
zmh_ok( '2026-12-16 18:00:00' === $row_of( $a )['product_at'] && false === strpos( json_encode( $label( $a ) ), 'Morgan' ), 'when is kept, and not who' );
zmh_same( 'look_saved', $press( $a, 'save', $FIELDS ), "Save with the person's own fields" );
$l = $label( $a );
zmh_ok( 'step' === $l['main_kind'] && 2 === $l['count'] && array( 'fitted' => 'no', 'pot' => 'none' ) === $l['answers'] && array( 'top_rail' ) === $l['kinds_also'] && 'changed' === $l['how'], 'their label, and an answer that does not apply is none' );
$got = $tags( $a );
sort( $got );
zmh_same( array( 'planter', 'planter-not-fitted', 'planter-step', 'planter-top-rail' ), $got, "the old label's tags are off, the new one's on" );
zmh_same( 'look_saved', $press( $a, 'save', array( 'main_kind' => 'none', 'count' => '3', 'q' => array( 'fitted' => 'yes', 'pot' => 'clay' ), 'kinds_also' => array( 'step' ) ) ), 'none in the photo' );
zmh_ok( 0 === $label( $a )['count'] && array() === $label( $a )['tags'] && array() === $tags( $a ), '... is a label with no tags, and takes the old ones off' );
$press( $a, 'right' );
zmh_same( 'look_cleared', $press( $a, 'clear' ), 'Clear' );
zmh_ok( array( 'how' => 'cleared' ) === $label( $a ) && null === $row_of( $a )['product_at'] && array() === $tags( $a ), 'takes the label and its tags off, and keeps that a person did' );
$b = $read( $drafts( array_merge( $DRAFT, array( 'main_kind' => 'not_sure' ) ) ) );
zmh_ok( 'refused' === $press( $b, 'right' ) && null === $label( $b ), 'a draft that is not sure cannot be Right' );

// only tags this page put on are ever taken off
$a = $read( $drafts( $DRAFT ) );
ZDZ_User_Media::apply_tags( ZML_See::media_row( $a ), array( 'planter', 'planter-porch', 'my own' ), array(), BOSS );
$press( $a, 'right' );
zmh_same( array( 'planter-step', 'planter-fitted' ), $label( $a )['tags'], 'a tag the photo had already is not claimed' );
$press( $a, 'save', $FIELDS );
$press( $a, 'clear' );
zmh_same( array( 'planter', 'planter-porch', 'my own' ), $tags( $a ), '... so neither a new label nor a Clear takes it off' );

// the photo's row is gone, or cannot be tagged
$a = $read( $drafts( $DRAFT ) );
$press( $a, 'right' );
$wpdb->pdo->query( "CREATE TRIGGER stop BEFORE UPDATE ON wp_zdz_user_media BEGIN SELECT RAISE( ABORT, 'no' ); END" );
zmh_same( 'look_clear_failed', $press( $a, 'clear' ), 'the tags could not be taken off' );
zmh_same( 4, count( $label( $a )['tags'] ), '... so the label is kept, and its tags can still come off later' );
$b = $read( $drafts( $DRAFT ) );
zmh_same( 'look_no_tags', $press( $b, 'right' ), 'the tags could not be put on' );
zmh_same( array(), $label( $b )['tags'], '... the label is kept, and claims none' );
$wpdb->pdo->query( 'DROP TRIGGER stop' );
zmh_same( 'look_cleared', $press( $a, 'clear' ), 'and then they come off' );
$wpdb->pdo->query( 'DELETE FROM wp_zdz_user_media WHERE wp_attachment_id = ' . $b );
zmh_ok( 'look_saved' === $press( $b, 'right' ) && 'look_cleared' === $press( $b, 'clear' ), 'a photo no longer in Media: a label saves and clears with no tags, and is never stuck' );
$c = $read( $drafts( $DRAFT ) );
$press( $c, 'right' );
$wpdb->pdo->query( 'DELETE FROM wp_zdz_user_media WHERE wp_attachment_id = ' . $c );
zmh_ok( 4 === count( $label( $c )['tags'] ) && 'look_saved' === $press( $c, 'save', $FIELDS ) && array() === $label( $c )['tags'], '... and a new label on it no longer claims the old tags' );

// ------------------------------------------------------------------------------------------------ what a press must be
$a = $read( $drafts( $DRAFT ) );
foreach ( array( 'an unknown kind' => array( 'main_kind' => 'fountain' ), 'a count of 0' => array( 'count' => '0' ), 'a count past 20' => array( 'count' => '21' ), 'an unknown answer' => array( 'q' => array( 'fitted' => 'maybe', 'pot' => 'clay' ) ), 'a question left out' => array( 'q' => array( 'fitted' => 'no' ) ), 'an unknown other kind' => array( 'kinds_also' => array( 'fountain' ) ) ) as $l => $x ) {
	zmh_same( 'look_refused', $press( $a, 'save', array_merge( $FIELDS, $x ) ), 'off the lists, and the page says what a label needs: ' . $l );
}
foreach ( array( 'a list for a kind' => array( 'main_kind' => array( 'step' ) ), 'a list for a count' => array( 'count' => array( '1' ) ), 'a word for the answers' => array( 'q' => 'yes' ), 'a word for the other kinds' => array( 'kinds_also' => 'step' ), 'a word for the reading' => array( 'row' => '1 OR 1' ), 'a reading nobody has' => array( 'row' => '999999' ), 'a list for the press' => array( 'look_do' => array( 'save' ) ), 'a press nobody knows' => array( 'look_do' => 'zap' ) ) as $l => $x ) {
	zmh_same( 'refused', $press( $a, 'save', array_merge( $FIELDS, $x ) ), 'refused, never cast: ' . $l );
}
zmh_same( array( 'refused', 'refused', 'refused' ), array( $press( $a, 'right', array(), '' ), $press( $a, 'right', array(), 'nonce-zml_see_mark' ), $press( $a, 'right', array(), array( 'nonce-zml_look_label' ) ) ), 'each press needs its own nonce' );
$ZMH['uid'] = ALEX;
zmh_same( 'refused', $press( $a, 'right' ), 'and an administrator' );
$ZMH['uid'] = BOSS;
$b = $read( array( 'form' => $OTHER ), array( 'sign' => 'watch' ) );
zmh_same( 'refused', $press( $b, 'save', $FIELDS ), 'a reading the look was never asked about is not labelled' );
zmh_ok( null === $label( $a ) && null === $label( $b ) && array() === $tags( $a ), 'and none of that kept or tagged anything' );
zmh_ok( false !== strpos( ZML_See::render( 'look_refused', 1, false ), 'That label was not saved' ), 'the notice' );

// ------------------------------------------------------------------------------------------------ older readings
$wpdb->pdo->query( 'DELETE FROM wp_zml_see' );
$ask = static function ( $nonce = 'nonce-zml_look_ask' ) { return ZML_See::handle_post( array( 'zml_look_ask' => '1', '_zml_look' => $nonce ) ); };
$old = $read( array( 'form' => $OTHER ), array( 'sign' => 'watch' ) );
$id  = (int) $row_of( $old )['id'];
zmh_same( 1, ZML_Product_Look::askable(), 'a reading from before the look was on can be asked again' );
$read( $drafts( $DRAFT ) );
zmh_same( 1, ZML_Product_Look::askable(), '... and one with a draft cannot' );
foreach ( array( "acted = 'logged'" => 0, "acted = '', label = 'our_sign'" => 0, "label = 'not_sure'" => 1 ) as $set => $want ) {
	$wpdb->pdo->query( "UPDATE wp_zml_see SET {$set} WHERE id = {$id}" );
	zmh_same( $want, ZML_Product_Look::askable(), "never one that led to something, or that was placed: {$set}" );
}
// a reader with no look of its own, or one that does not know the use, took none: asked again once it has one
foreach ( array( 'off' => 2, 'hub_old' => 2, 'skipped' => 1, 'busy' => 1, 'shape' => 1 ) as $why => $want ) {
	$b = $read( $drafts( null, $why ) );
	zmh_same( $want, ZML_Product_Look::askable(), "no draft, why {$why}" );
	if ( 2 === $want ) {
		$press( $b, 'save', $FIELDS );
		zmh_same( 1, ZML_Product_Look::askable(), '... and never one a person labelled' );
	}
	$wpdb->pdo->query( "DELETE FROM wp_zml_see WHERE media_id = {$b}" );
}
$ZMH['options']['zml_photo_look']['questions'][] = array( 'key' => 'why', 'options' => array( array( 'key' => 'off' ), array( 'key' => 'skipped' ) ) );
foreach ( array( 'off', 'skipped' ) as $a ) {
	$b = $read( $drafts( array_merge( $DRAFT, array( 'why' => $a ) ) ) );
	zmh_ok( 1 === ZML_Product_Look::askable() && in_array( (string) $b, array_map( 'strval', array_column( ZML_Product_Look::rows(), 'media_id' ) ), true ), "a business's own question may be called why: its answer {$a} is a draft like any other" );
}
$ZMH['options']['zml_photo_look'] = $LOOK;
$uses( array( 'sign' => 'watch' ) );
$h = ZML_See::render();
zmh_ok( 'refused' === $ask() && false === strpos( $h, 'name="zml_look_ask"' ) && false !== strpos( $h, 'Set Planters to Watch only to ask about them.' ), 'not while the look is Off' );
$uses( array( 'product' => 'watch', 'sign' => 'on' ) );
add_filter( 'zdz_see_act', static function () { $GLOBALS['ACTED'] = true; return array( 'did' => 'logged' ); } );
zmh_ok( 'refused' === $ask( '' ) && 'refused' === $ask( 'nonce-zml_look_label' ) && 'refused' === $ask( array( 'nonce-zml_look_ask' ) ), 'its own nonce' );
$ZMH['uid'] = ALEX;
zmh_same( 'refused', $ask(), 'and an administrator' );
$ZMH['uid'] = BOSS;
zmh_same( 'read', $row_of( $old )['state'], 'nothing moved' );
$wpdb->pdo->query( "UPDATE wp_zml_see SET on_uses = 'sign', tries = 2, verdict = 'wrong', verdict_at = '2026-12-16 10:00:00' WHERE id = {$id}" );
unset( $ZMH['cron']['zml_see_pass'] );
$h = ZML_See::render();
zmh_ok( false !== strpos( $h, 'name="zml_look_ask"' ) && false !== strpos( $h, '(it called them something else, or was not sure): 1.' ), 'the page counts them and offers to ask' );
$n = $ask();
$q = $row_of( $old );
zmh_ok( 'look_asked' === $n && 'queued' === $q['state'] && 0 === (int) $q['tries'] && '' === $q['on_uses'] && '' === $q['verdict'] && null === $q['verdict_at'] && isset( $ZMH['cron']['zml_see_pass'] ), 'asked: back in the queue, with no use On and its old mark cleared' );
zmh_ok( false !== strpos( ZML_See::render( $n ), 'Sent back to the reader: 1.' ), 'the notice' );
$reader( array( 'form' => $SIGN, 'product' => null, 'product_why' => 'skipped' ) );
$run();
zmh_ok( 'our_sign' === $row_of( $old )['label'] && '' === $row_of( $old )['acted'] && ! isset( $GLOBALS['ACTED'] ), 'a reading taken again this way never leads to anything, even when it now says our sign and signs are On' );

$wpdb->pdo->query( 'DELETE FROM wp_zml_see' );
for ( $i = 1; $i <= 105; $i++ ) { $wpdb->insert( 'wp_zml_see', array( 'media_id' => 90000 + $i, 'user_id' => ALEX, 'source' => 'camera', 'queued_at' => '2026-12-10 10:00:00', 'state' => 'read', 'label' => 'other', 'read_at' => '2026-12-10 10:05:00' ) ); }
$ask();
$first = array( ZML_Product_Look::$asked, ZML_Product_Look::askable(), $row_of( 90001 )['state'], $row_of( 90105 )['state'] );
$ask();
zmh_same( array( 100, 5, 'read', 'queued', 5, 0 ), array_merge( $first, array( ZML_Product_Look::$asked, ZML_Product_Look::askable() ) ), 'the newest 100 a press, the rest the next' );
$wpdb->pdo->query( 'DELETE FROM wp_zml_see' );
$b = $read( $drafts( null, 'off' ) );
$ask();
$q = $row_of( $b );
$reader( $drafts( $DRAFT ) );
$run();
zmh_ok( 'queued' === $q['state'] && null === $q['product'] && $DRAFT === json_decode( $row_of( $b )['product'], true )['form'], 'one whose reader had no look yet is sent back too, and gets its draft' );

// ------------------------------------------------------------------------------------------------ the page's section
$wpdb->pdo->query( 'DELETE FROM wp_zml_see' );
$a = $read( $drafts( $DRAFT ) );
$press( $a, 'right' );
$wpdb->pdo->query( 'UPDATE wp_zml_see SET user_id = 98765' );
$read( $drafts( null, 'busy' ) );
$read( $drafts( null, 'skipped' ) );
$h = ZML_See::render();
$s = substr( $h, (int) strpos( $h, '<h2 id="look">Planters' ) );
zmh_ok( false !== strpos( $s, 'Porch planter x1 · looks fitted, clay? · also: Step planter' ) && false !== strpos( $s, 'Porch planter x1 · Fitted, Clay · also: Step planter (as drafted)' ), 'a draft and a label in words' );
zmh_ok( false !== strpos( $s, 'No draft: the reader was busy' ) && false === strpos( $s, 'the first look placed the photo' ), 'why there is no draft; a photo the first look placed is not listed' );
zmh_ok( false !== strpos( $s, 'Asked: 2. Drafted: 1. Labelled: 1 (right as drafted: 1; changed: 0).' ), 'counts' );
zmh_ok( 1 === substr_count( $s, 'value="right"' ) && 1 === substr_count( $s, 'value="clear"' ) && 1 === substr_count( $s, '<option value="" selected>Choose…</option>' ), 'Right only for a draft that is one, Clear only for a label, and nothing set for a person where there is neither' );
zmh_ok( strpos( $s, 'value="save"' ) < strpos( $s, 'value="right"' ), 'Save is the first button: Enter keeps what was typed' );
zmh_ok( false !== strpos( $s, 'name="q[fitted]"' ) && false !== strpos( $s, 'name="q[pot]"' ) && false === strpos( $s, 'name="q[folds]"' ), 'a person is asked only the questions that are theirs' );
zmh_ok( false !== strpos( $s, 'about planters on porches and steps only' ) && false !== strpos( $s, '<strong>Porch planter</strong>: clay or metal on a porch' ), "what it looks for, and what each kind looks like, in the business's own words" );
zmh_ok( false === stripos( $h, 'Alex' ) && false === strpos( $h, '98765' ), 'no person is named' );
$ZMH['options']['zml_photo_look']['kinds'][0]['label'] = 'Porch "planter" & more';
zmh_ok( false !== strpos( ZML_See::render(), 'Porch &quot;planter&quot; &amp; more x1' ) && false === strpos( ZML_See::render(), 'Porch "planter"' ), "the pack's words are escaped" );
$ZMH['options']['zml_photo_look'] = $LOOK;
for ( $i = 1; $i <= 25; $i++ ) { $wpdb->insert( 'wp_zml_see', array( 'media_id' => 80000 + $i, 'user_id' => ALEX, 'source' => 'camera', 'queued_at' => '2026-12-10 10:00:00', 'state' => 'read', 'label' => 'other', 'product' => '{"form":null,"why":"busy","ver":""}' ) ); }
zmh_ok( false !== strpos( ZML_Product_Look::render( 1, true ), 'look_page=2#look' ) && false !== strpos( ZML_Product_Look::render( 2, true ), 'look_page=1#look' ), '25 a page' );

zmh_same( array(), $ZMH['notices'], 'no PHP warning or notice in the whole run' );
zmh_done();
