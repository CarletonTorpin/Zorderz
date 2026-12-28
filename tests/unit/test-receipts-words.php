<?php
/**
 * Receipts: the business's own words, written on Receipts → Words, and its settings.
 *
 *   1. the page has a box for every sentence, each with what is printed now;
 *   2. saving: the neutral words are not kept, own words are, and a receipt then says them; an emptied sentence prints
 *      nothing, an emptied label is the neutral one again;
 *   3. cards and words for where: what is kept comes back as it was typed, and is what the receipt prints;
 *   4. one thing that cannot be kept: nothing is, and everything typed comes back with the reason;
 *   5. somebody else's change is not written over unseen; a form that was cut short changes nothing;
 *   6. who may; and the settings: days and receipts without photos.
 *
 * Also run by StandaloneScriptsTest.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
function wp_safe_redirect( $url ) { throw new ZRCPT_Test_Die( 'redirect:' . $url ); }
function wp_check_invalid_utf8( $s, $strip = false ) { return 1 === preg_match( '//u', $s ) ? $s : ''; }
function esc_textarea( $s ) { return esc_html( $s ); }
function submit_button( $t = '' ) { echo '<button type="submit">' . esc_html( $t ) . '</button>'; }
function checked( $a, $b = true, $e = true ) { return (string) $a === (string) $b ? ' checked="checked"' : ''; }
function selected( $a, $b = true, $e = true ) { return (string) $a === (string) $b ? ' selected="selected"' : ''; }
function add_settings_error( ...$a ) { $GLOBALS['zrcpt_said'][] = $a[2]; }
class ZDZ_Item_Engine {
	public static function all() { return array( 'example_rug' => array( 'display_name' => 'Example rug' ), 'example_lamp' => array( 'display_name' => 'Example lamp <b>' ) ); }
	public static function get( $id ) { return self::all()[ $id ] ?? null; }
}
require $root . '/zorderz-apps/apps/receipts/app.php';
$B = 'ZRCPT_Receipt_Builder';
ZRCPT_Test_WP::$users = array( 7 => array( 'display_name' => 'Riley Example', 'user_login' => 'riley', 'user_email' => 'riley@example.com', 'roles' => array( 'administrator' ) ), 9 => array( 'display_name' => 'Sam Example', 'user_login' => 'sam', 'user_email' => 'sam@example.com', 'roles' => array( 'zdz_sales' ) ) );
ZRCPT_Test_WP::$caps  = array( 7 => array( 'manage_options', 'read' ), 9 => array( 'read' ) );
ZRCPT_Test_WP::$uid   = 7;

/** The page as a browser has it: its text, and its form's fields. */
$page = static function ( array $get = array() ): array {
	$_GET = $get;
	ob_start();
	ZRCPT_Words_Page::render();
	$html = (string) ob_get_clean();
	$dom  = new DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	$pairs = array();
	foreach ( array( 'input', 'textarea', 'select' ) as $tag ) {
		foreach ( $dom->getElementsByTagName( $tag ) as $el ) {
			$name = $el->getAttribute( 'name' );
			if ( 'checkbox' === $el->getAttribute( 'type' ) && ! $el->hasAttribute( 'checked' ) ) { continue; }
			$v = 'textarea' === $tag ? $el->textContent : $el->getAttribute( 'value' );
			foreach ( 'select' === $tag ? $el->getElementsByTagName( 'option' ) : array() as $o ) { $v = $o->hasAttribute( 'selected' ) ? $o->getAttribute( 'value' ) : $v; }
			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $v );
		}
	}
	parse_str( implode( '&', $pairs ), $fields );
	return array( 'html' => $html, 'fields' => $fields );
};
$save = static function ( array $fields, int $uid = 7 ): string {
	ZRCPT_Test_WP::$uid = $uid;
	$_POST = wp_slash( $fields );
	try { ZRCPT_Words_Page::handle(); } catch ( ZRCPT_Test_Die $e ) { $said = $e->getMessage(); }
	ZRCPT_Test_WP::$uid = 7;
	return (string) ( $said ?? '' );
};
$kept = static function (): array { return array( get_option( 'zrcpt_wording', null ), get_option( 'zrcpt_line_words', null ), get_option( 'zrcpt_cards', null ) ); };

/* 1. every sentence has its box */
$titled = array_merge( ...array_values( array_map( 'array_keys', ZRCPT_Words_Page::groups() ) ) );
sort( $titled );
$known = array_keys( ZRCPT_Receipt_Builder::WORDING );
sort( $known );
check( $known === $titled, 'every sentence of the receipt is on the page, once', array_merge( array_diff( $known, $titled ), array_diff( $titled, $known ) ) );
$p = $page();
check( 'The work for this job is complete.' === $p['fields']['wording']['headline_no_count'] && 'Paid Invoice · Payment in Full' === $p['fields']['wording']['paid_invoice_heading'] && 'Receipt - Link' === $p['fields']['wording']['link_label'], 'each says what is printed now', $p['fields']['wording'] );
check( false !== strpos( $p['html'], 'It may use {count}, {units}, {address}, {date}, {business}.' ), 'and which names it may use' );
check( 0 === strpos( $save( $p['fields'] ), 'redirect:' ) && array( null, null, null ) === $kept(), 'saved as it was opened: nothing is kept, so better neutral words still arrive', $kept() );

/* 2. own words */
$f = $page()['fields'];
$f['wording'] = array( 'headline_no_count' => "All done \\ \"really\" at\n{address}.", 'intro' => '', 'paid_invoice_heading' => '', 'closing_line' => 'Tax included.', 'link_label' => '', 'before_heading' => 'How it was' ) + $f['wording'];
check( false !== strpos( $save( $f ), 'kept=yes' ) && array( 'headline_no_count' => 'All done \\ "really" at {address}.', 'intro' => '', 'closing_line' => 'Tax included.', 'before_heading' => 'How it was' ) === array_diff_key( array_replace( array( 'headline_no_count' => '', 'intro' => 'x', 'closing_line' => '', 'before_heading' => '' ), $kept()[0] ), array() ), 'own words are kept; an emptied label is not', $kept()[0] );
$words = ZRCPT_Receipt_Builder::words_for( array( 'address' => '12 Example Lane, Springfield', 'install_date' => 'March 20th, 2026' ) );
check( 'All done \\ "really" at 12 Example Lane.' === $words['headline'] && '' === $words['intro'] && 'Tax included.' === zrcpt_document_convention( 'closing_line' ) && 'Receipt - Link' === zrcpt_document_convention( 'receipt_link_label' ), 'and a receipt says them', $words );
check( false !== strpos( ZRCPT_Finalize::build_before_gallery( array( 'https://example.com/a.jpg' ) ), '>How it was<' ), 'its sections too' );
check( false !== strpos( ( $p = $page( array( 'kept' => 'yes' ) ) )['html'], 'Saved.' ) && 'Paid Invoice · Payment in Full' === $p['fields']['wording']['paid_invoice_heading'] && '' === $p['fields']['wording']['intro'], 'the page shows them again' );
$f = $p['fields'];
$f['wording']['document_heading'] = 'Record of work';
$save( $f );
check( 'Record of work' === ZRCPT_Receipt::heading(), 'what the document is called' );

/* 3. where, and cards */
$f = $page()['fields'];
$f['where'][0] = array( 'match' => 'study, office', 'say' => 'the study' );
$card = array(
	'title' => 'Example rug', 'item' => 'example_rug', 'match' => 'rug, mat', 'subtitle' => 'Woven', 'url' => 'https://example.com/rug', 'badge' => '', 'about' => "Two\nlines", 'note' => '',
	'documents' => "Care sheet | Hand wash only\n\nLabel", 'specifications' => "Size | 100 x 200 cm\nWool | Yes \\| no | https://example.com/wool", 'pairs' => "felt mat, underlay | | Mat | Felt\nfelt mat, underlay | | Under | Rubber\n| hall, entrance | For | Halls | https://example.com/halls",
);
$f['cards'][0] = $card;
check( false !== strpos( $save( $f ), 'kept=yes' ), 'saved', get_transient( 'zrcpt_words_typed_7' ) );
$c = ZRCPT_Receipt_Builder::configured_cards()[0] ?? array();
check( array( array( 'match' => array( 'study', 'office' ), 'say' => 'the study' ) ) === ZRCPT_Receipt_Builder::configured_where(), 'the words for where', $kept()[1] );
check( array( 'example_rug', array( 'rug', 'mat' ), false ) === array( $c['item'], $c['match'], $c['always'] ) && array( array( 'name' => 'Care sheet', 'note' => 'Hand wash only' ), array( 'name' => 'Label', 'note' => '' ) ) === $c['documents'], 'the card, when it shows and its papers', $c );
check( 'Yes | no' === $c['specifications'][1]['value'] && array( array( 'felt mat', 'underlay' ), array() ) === array_column( $c['pairs'], 'match' ) && 2 === count( $c['pairs'][0]['rows'] ) && array( 'hall', 'entrance' ) === $c['pairs'][1]['assume'] && 'https://example.com/halls' === $c['pairs'][1]['rows'][0]['url'], 'its specifications, and what goes with it', $c['pairs'] );
$was = $kept();
$p   = $page();
$save( $p['fields'] );
check( $was === $kept(), 'opened and saved again: exactly the same', $kept()[2] );
check( false !== strpos( $p['html'], 'Example lamp &lt;b&gt;' ) && 'example_rug' === $p['fields']['cards'][0]['item'] && 2 === count( $p['fields']['cards'] ), 'the catalog\'s items to choose from, and room for another card' );

/* a material in grades and colours, as lines */
$f = $page()['fields'];
$f['cards'][0]['grades']       = "Light | | thin weave | Weight | 1 kg\nheavy | Heavy weave | heavy weave, thick | Weight | 2 kg | https://example.com/heavy\nheavy | | | Knots | Close";
$f['cards'][0]['usual_grade']  = 'light';
$f['cards'][0]['details']      = "heavy | Tested | Twice";
$f['cards'][0]['colours']      = "grey | Grey | grey, gray | Dye | Grey\nwhite";
check( false !== strpos( $save( $f ), 'kept=yes' ), 'grades and colours are saved', get_transient( 'zrcpt_words_typed_7' ) );
$c = ZRCPT_Receipt_Builder::configured_cards()[0] ?? array();
check( array( 'light', 'heavy' ) === array_column( $c['grades'], 'id' ) && array( 'Light', 'Heavy weave' ) === array_column( $c['grades'], 'title' ) && 2 === count( $c['grades'][1]['specifications'] ) && 'Twice' === $c['grades'][1]['details'][0]['value'] && 'light' === $c['usual_grade'] && array( 'grey', 'white' ) === array_column( $c['colours'], 'id' ) && ! isset( $c['usual_colour'] ), 'lines of the same name belong together', $c );
$grown = $kept();
$p     = $page();
$save( $p['fields'] );
check( $grown === $kept(), 'opened and saved again: exactly the same', $kept()[2] );
foreach ( array( 'a number alone' => array( 'grades' => 'heavy | | 75' ), 'a label alone' => array( 'grades' => 'heavy | | thick | Weight' ), 'details of no grade' => array( 'details' => 'heavy | Tested | Twice' ), 'a usual one that is not there' => array( 'usual_colour' => 'red' ), 'a bad address' => array( 'colours' => 'grey | | | Dye | Grey | example.com' ), 'too many columns' => array( 'colours' => 'a | b | c | d | e | https://example.com/ | g' ) ) as $what => $bad ) {
	check( null === ZRCPT_Words_Page::card_from( $bad + array( 'title' => 'Rug', 'always' => '1' ) + array_fill_keys( ZRCPT_Words_Page::CARD_BOXES, '' ), $why ) && '' !== $why, "refused with a reason: $what", $why );
}
$f = $p['fields'];
foreach ( array( 'grades', 'usual_grade', 'details', 'colours', 'usual_colour' ) as $b ) { $f['cards'][0][ $b ] = ''; }
$save( $f );
check( $was === $kept(), 'and taken off again: the card is as it was', $kept()[2] );
$p = $page();

/* 4. what cannot be kept */
$f = $p['fields'];
$f['wording']['headline'] = 'Done for {person}';
$f['wording']['thanks']   = 'Thank you <b>very</b> much';
$f['where'][1]            = array( 'match' => 'porch', 'say' => '' );
$f['cards'][1]            = array( 'title' => 'Lamp', 'always' => '1', 'specifications' => 'Only a label' );
$to = $save( $f );
check( false !== strpos( $to, 'kept=typed' ) && $was === $kept(), 'one thing that cannot be kept: nothing is', $to );
$p = $page( array( 'kept' => 'typed' ) );
check( 'Done for {person}' === $p['fields']['wording']['headline'] && 'Thank you <b>very</b> much' === $p['fields']['wording']['thanks'] && 'porch' === $p['fields']['where'][1]['match'] && 'Only a label' === $p['fields']['cards'][1]['specifications'] && '1' === $p['fields']['cards'][1]['always'], 'everything typed is still there', $p['fields'] );
check( false !== strpos( $p['html'], 'It uses {person}.' ) && false !== strpos( $p['html'], 'At least one word to match' ) && false !== strpos( $p['html'], 'needs all of its first columns' ) && 3 === preg_match_all( '/role="alert"/', $p['html'] ), 'with a reason at each place' );
check( 2 === substr_count( $p['html'], '<details open>' ), 'and the closed parts that hold one are open' );
foreach ( array( 'four columns' => array( 'documents' => 'a | b | c' ), 'no address' => array( 'specifications' => 'a | b | example.com' ), 'no words' => array( 'pairs' => ' | | a | b' ), 'a bad address' => array( 'url' => 'javascript:alert(1)' ), 'never shown' => array( 'always' => '' ) ) as $what => $bad ) {
	check( null === ZRCPT_Words_Page::card_from( $bad + array_fill_keys( ZRCPT_Words_Page::CARD_BOXES, '' ) + array(), $why ) && '' !== $why, "refused with a reason: a card with $what", $why );
}
$f = $page()['fields'];
$f['wording']['unpaid_invoice_heading'] = 'Your paid invoice';
$save( $f );
check( isset( get_transient( 'zrcpt_words_typed_7' )['errors']['wording.unpaid_invoice_heading'] ), 'no words that claim a payment nobody confirmed' );

/* 5. two people, and a form cut short */
$mine = $page()['fields'];
update_option( 'zrcpt_wording', array( 'thanks' => 'Theirs' ) );
$mine['wording']['thanks'] = 'Mine';
check( false !== strpos( $save( $mine ), 'kept=typed' ) && array( 'thanks' => 'Theirs' ) === $kept()[0], 'somebody else\'s change is not written over unseen' );
$p = $page( array( 'kept' => 'typed' ) );
check( false !== strpos( $p['html'], 'Somebody changed these words after you opened this page' ) && 'Mine' === $p['fields']['wording']['thanks'], 'it is said, and mine is still there' );
$save( $p['fields'] );
check( 'Mine' === ( $kept()[0]['thanks'] ?? '' ) && false === get_transient( 'zrcpt_words_typed_7' ), 'a second press puts mine in its place' );
$f = $page()['fields'];
unset( $f['all'], $f['cards'] );
$was = $kept();
check( false !== strpos( $save( $f ), 'kept=typed' ) && $was === $kept(), 'a form the server cut short never empties the cards' );
$f = $page()['fields'];
$f['cards'][0]['gone'] = '1';
$f['where'][0]         = array( 'match' => '', 'say' => '' );
$save( $f );
check( array( array(), array() ) === array( $kept()[1], $kept()[2] ), 'a card is removed when somebody says so, a row when it is emptied', $kept() );

/* 6. who, and the settings */
$f   = $page()['fields'];
$was = $kept();
$f['wording']['thanks'] = 'Not mine to say';
check( 'You are not allowed to do that.' === $save( $f, 9 ) && $was === $kept(), 'only an administrator' );
ZRCPT_Test_WP::$nonce_ok = false;
check( 'You are not allowed to do that.' === $save( $f ) && $was === $kept(), 'and only from the page' );
ZRCPT_Test_WP::$nonce_ok = true;
ZRCPT_Test_WP::$user_meta[7]['zdz_privacy_view'] = '1';
check( 'You are not allowed to do that.' === $save( $f ) && $was === $kept(), 'never an account in Privacy View' );
ZRCPT_Test_WP::$user_meta = array();
$R = ZRCPT_Receipt::get_instance();
ZRCPT_Test_WP::$options['zrcpt_options'] = array( 'item_tag' => 'example_rug', 'photo_days' => 90 );
$GLOBALS['zrcpt_said'] = array();
$set = $R->sanitize_options( array( 'form' => '1', 'list_lines' => '1', 'photo_days' => ' 400 ', 'without_photos' => '1', 'photo_route' => 'all' ) );
check( array( 400, 1, 'example_rug', array() ) === array( $set['photo_days'], $set['without_photos'], $set['item_tag'], $GLOBALS['zrcpt_said'] ), 'the settings: days, and receipts without photos', $set );
foreach ( array( '0', '-3', '12.5', '5000', 'ninety', '' ) as $bad ) {
	$set = $R->sanitize_options( array( 'form' => '1', 'photo_days' => $bad ) );
	check( 90 === $set['photo_days'] && 0 === $set['without_photos'], "days that are none ('$bad') leave the number as it was" );
}
check( 6 === count( $GLOBALS['zrcpt_said'] ), 'and that is said' );
check( array( 'item_tag' => 'example_lamp' ) === $R->sanitize_options( array( 'item_tag' => 'example_lamp' ) ) && array() === $R->sanitize_options( array() ), 'what code writes, such as an Identity Pack or its revert, is kept as it is: a setting nobody chose does not become a no' );
check( array( 180, 0 ) === array( ZRCPT_Media::LOOKBACK_DAYS, ( static function () { ZRCPT_Test_WP::$options = array(); return ZRCPT_Receipt::get_options()['without_photos']; } )() ), 'a new site starts as before: 180 days, and no receipt without photos' );

finish();
