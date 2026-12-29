<?php
/**
 * Receipts: what an Identity Pack may write (ZRCPT_Pack), read from pack files by the platform's own reader.
 *
 *   - the preview writes nothing; apply writes what the receipt then says; revert puts back exactly what was there;
 *   - a sentence, a card or a row that cannot be read is refused with its reason, and a list with one in it changes nothing;
 *   - a receipt built after the pack uses its words, its card and its words for where the work was.
 *
 * Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$dir = sys_get_temp_dir() . '/zrcpt-pack-' . getmypid();
define( 'WP_CONTENT_DIR', $dir . '/no-content' );
function get_template_directory() { return $GLOBALS['dir'] . '/no-theme'; }
function wp_roles() { return (object) array( 'role_names' => array() ); }
function wp_cache_flush() {}
function get_users( $a = array() ) { return array(); }
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
require $root . '/zorderz/inc/class-zdz-business-profile.php';
require $root . '/zorderz/inc/class-zdz-identity-pack.php';
require $root . '/zorderz-apps/apps/receipts/app.php';
zrcpt_test_uploads();
@mkdir( $dir . '/example-co', 0700, true );
register_shutdown_function( static function () use ( $dir ) {
	foreach ( (array) glob( $dir . '/example-co/*' ) as $f ) { @unlink( $f ); }
	@rmdir( $dir . '/example-co' );
	@rmdir( $dir );
} );
add_filter( 'zdz_identity_pack_paths', static function () use ( $dir ) { return array( $dir ); } );
ZRCPT_Test_WP::$uid     = 1;
ZRCPT_Test_WP::$caps[1] = array( 'manage_options' );
$write = static function ( string $stem, string $yaml ) use ( $dir ) { file_put_contents( "$dir/example-co/$stem.yml", $yaml ); };
$ours  = static function () { return array_filter( ZRCPT_Test_WP::$options, static function ( $k ) { return 0 === strpos( $k, 'zrcpt_' ) && 'zrcpt_version' !== $k; }, ARRAY_FILTER_USE_KEY ); };
$paths = static function ( array $p, string $k = 'refused' ) { $l = array_map( static function ( $r ) { return $r['path']; }, $p[ $k ] ?? array() ); sort( $l ); return $l; };

$write( 'pack', "schema: 1\nslug: example-co\nlabel: \"Example Co\"\n" );
$write( 'voice', <<<'YAML'
receipts:
  wording:
    headline: "{count} delivered to {address}."
    warranty: "Call us within a year of {date} if anything is wrong."
    thanks: "Thank you, {business}"
    footer_note: ""
    paid_invoice_heading: "Paid, with thanks"
    unpaid_invoice_heading: "Your invoice (paid)"
    questions: "Ask {person}."
    price_note: "Not a sentence of the receipt"
YAML
);
$write( 'catalog', <<<'YAML'
receipts:
  item: example_rug
  cards:
    - title: "Example rug"
      match: [ example rug ]
      subtitle: "Woven by hand"
      url: "https://example.com/rug"
      documents:
        - name: "Care sheet"
          note: "Hand wash only"
      specifications:
        - label: "Size"
          value: "100 x 200 cm"
      about: "Each one is a little different."
      pairs:
        - match: [ felt mat ]
          rows:
            - label: "Mat"
              value: "Felt"
  line_words:
    - match: [ study, office ]
      say: "the study"
YAML
);

/* the preview */
$before = $ours();
$p      = ZDZ_Identity_Pack::preview( 'example-co' );
check( is_array( $p ) && $before === $ours(), 'the preview writes nothing', is_wp_error( $p ) ? $p->get_error_message() : null );
check( array( 'receipts.wording.price_note', 'receipts.wording.questions', 'receipts.wording.unpaid_invoice_heading' ) === $paths( $p ), 'refused: a key that is not one, a name the sentence may not use, and an unpaid heading that says paid', $p['refused'] ?? null );
$rows = array_values( array_filter( $p['changes'] ?? array(), static function ( $r ) { return 0 === strpos( $r['path'], 'receipts.' ); } ) );
check( 8 === count( $rows ), 'and it shows each change', array_column( $rows, 'path' ) );

/* apply */
ZRCPT_Test_WP::$options['zrcpt_options'] = array( 'cdn_base_url' => '', 'photo_route' => 'all' );
ZRCPT_Test_WP::$options['zrcpt_wording'] = array( 'thanks' => 'Thank you.', 'intro' => 'Done on {date}.' );
$before = $ours();
$r      = ZDZ_Identity_Pack::apply( 'example-co', true );
check( true === $r['ok'], 'applied', $r );
$w = get_option( 'zrcpt_wording' );
check( 'Thank you, {business}' === $w['thanks'] && 'Done on {date}.' === $w['intro'] && '' === $w['footer_note'] && ! isset( $w['unpaid_invoice_heading'], $w['questions'], $w['price_note'] ), 'its sentences are kept beside the ones it does not name', $w );
check( array( 'cdn_base_url' => '', 'photo_route' => 'all', 'item_tag' => 'example_rug' ) === get_option( 'zrcpt_options' ) && 'example_rug' === zrcpt_receipt_item_tag(), 'the receipts are for the item it names, and the other settings stay' );
check( 1 === count( ZRCPT_Receipt_Builder::configured_cards() ) && array( array( 'match' => array( 'study', 'office' ), 'say' => 'the study' ) ) === ZRCPT_Receipt_Builder::configured_where(), 'its card and its words for where the work was' );

/* a receipt after it */
$made = ZRCPT_Receipt_Builder::build( array(
	'heading' => 'Completed Work', 'install_date' => 'March 20th, 2026', 'address' => '12 Example Lane, Springfield', 'count' => 3, 'count_words' => '3 rugs', 'units' => 'rugs',
	'lines' => array( array( 'name' => 'Rugs for the office', 'description' => 'Example rug with a felt mat' ) ), 'photo_urls' => array( 'https://app.example.com/a.jpg' ),
) );
$html = is_wp_error( $made ) ? '' : (string) base64_decode( $made['html_base64'] );
foreach ( array( 'Example rug', 'https://example.com/rug', 'Care sheet', 'Hand wash only', '100 x 200 cm', '>Felt<', 'Each one is a little different.', 'the study', 'within a year of March 20th, 2026', 'Thank you' ) as $say ) {
	check( false !== strpos( $html, $say ), "a receipt then says: $say" );
}
check( '' !== $html && false === strpos( $html, 'This document is a receipt' ), 'a sentence it emptied is not printed' );

/* a second apply changes nothing; revert puts everything back */
$after = $ours();
$p     = ZDZ_Identity_Pack::preview( 'example-co' );
check( array() === array_filter( $p['changes'], static function ( $r ) { return 0 === strpos( $r['path'], 'receipts.' ); } ), 'a second preview has nothing to change', $p['changes'] );
ZDZ_Identity_Pack::revert();
check( $before === $ours(), 'revert: exactly what was there', $ours() );

/* a list with one bad entry changes nothing */
foreach ( array(
	'a card with no title'           => array( 'cards', "    - title: \"Example rug\"\n      always: true\n    - subtitle: \"No name\"\n", 'receipts.cards.2' ),
	'a card nobody could ever see'   => array( 'cards', "    - title: \"Example rug\"\n", 'receipts.cards.1' ),
	'an address that is not one'     => array( 'cards', "    - title: \"Example rug\"\n      always: true\n      url: \"javascript:alert(1)\"\n", 'receipts.cards.1' ),
	'a row with nothing to say'      => array( 'line_words', "    - match: [ porch ]\n", 'receipts.line_words.1' ),
	'a map where a list belongs'     => array( 'cards', "    rug: \"Example rug\"\n", 'receipts.cards' ),
	'a grade known by a number alone' => array( 'cards', "    - title: \"Example rug\"\n      always: true\n      grades:\n        - id: heavy\n          match: [ \"75\" ]\n", 'receipts.cards.1' ),
	'a key a grade does not have'    => array( 'cards', "    - title: \"Example rug\"\n      always: true\n      grades:\n        - id: heavy\n          rating: high\n", 'receipts.cards.1' ),
	'a usual colour that is not one' => array( 'cards', "    - title: \"Example rug\"\n      always: true\n      usual_colour: grey\n", 'receipts.cards.1' ),
	'a key a card does not have'     => array( 'cards', "    - title: \"Example rug\"\n      always: true\n      colour: blue\n", 'receipts.cards.1' ),
) as $what => $x ) {
	$write( 'catalog', "receipts:\n  {$x[0]}:\n{$x[1]}" );
	$p = ZDZ_Identity_Pack::preview( 'example-co' );
	check( in_array( $x[2], $paths( $p ), true ) && ! in_array( 'receipts.' . $x[0], $paths( $p, 'changes' ), true ), "refused, with its place in the list: $what", $p['refused'] );
}
/* the example in the class's own notes reads as it is written there */
$notes = (string) file_get_contents( $root . '/zorderz-apps/apps/receipts/includes/class-zrcpt-pack.php' );
foreach ( array( 'voice', 'catalog', 'rules' ) as $stem ) {
	preg_match( '/^ \*   ' . $stem . '\.yml\n((?: \*     .*\n)+)/m', $notes, $m );
	$write( $stem, (string) preg_replace( '/^ \*     /m', '', $m[1] ?? '' ) );
}
$p = ZDZ_Identity_Pack::preview( 'example-co' );
check( array() === $paths( $p ) && array( 'receipts.cards', 'receipts.item', 'receipts.line_words', 'receipts.wording.closing_line', 'receipts.wording.headline', 'receipts.wording.link_label', 'receipts.wording.thanks', 'receipts.wording.warranty' ) === $paths( $p, 'changes' ), 'the example in the class\'s notes is one the reader takes whole', $p );
ZDZ_Identity_Pack::apply( 'example-co', true );
$card = ZRCPT_Receipt_Builder::configured_cards()[0] ?? array();
check( 'Hand wash only' === ( $card['documents'][0]['note'] ?? '' ) && '100 x 200 cm' === ( $card['specifications'][0]['value'] ?? '' ) && 'Felt' === ( $card['pairs'][0]['rows'][0]['value'] ?? '' ) && 'Heavy weave' === ( $card['grades'][0]['title'] ?? '' ) && array( 'heavy weave' ) === $card['grades'][0]['match'], 'every value whole', $card );
check( 'Tax included.' === zrcpt_document_convention( 'closing_line' ) && 'Receipt' === zrcpt_document_convention( 'receipt_link_label' ), 'the closing line, and the name of the line on the invoice' );
ZDZ_Identity_Pack::revert();
check( 'Receipt - Link' === zrcpt_document_convention( 'receipt_link_label' ) && ZRCPT_Receipt_Builder::is_link_label( 'Receipt' ), 'after a revert the line has its old name again, and one written in between is still found', get_option( 'zrcpt_link_labels' ) );
unset( ZRCPT_Test_WP::$options['zrcpt_link_labels'] );
$write( 'voice', '' );

/* the three rules */
$write( 'catalog', '' );
$write( 'rules', "receipts:\n  list_lines: false\n  photo_days: 400\n  without_photos: true\n" );
$p = ZDZ_Identity_Pack::preview( 'example-co' );
check( array( 'receipts.list_lines', 'receipts.photo_days', 'receipts.without_photos' ) === $paths( $p, 'changes' ), 'the rules are shown first', $p );
ZDZ_Identity_Pack::apply( 'example-co', true );
$o = ZRCPT_Receipt::get_options();
check( 400 === ZRCPT_Media::lookback_days() && 0 === $o['list_lines'] && 1 === $o['without_photos'], 'and then kept', $o );
check( array() === $paths( ZDZ_Identity_Pack::preview( 'example-co' ), 'changes' ), 'once' );
ZDZ_Identity_Pack::revert();
check( $before === $ours(), 'and put back', $ours() );
$write( 'rules', "receipts:\n  list_lines: often\n  photo_days: 0\n  without_photos: 7\n" );
$p = ZDZ_Identity_Pack::preview( 'example-co' );
check( array( 'receipts.list_lines', 'receipts.photo_days', 'receipts.without_photos' ) === $paths( $p ) && array() === $paths( $p, 'changes' ), 'what is no rule is refused', $p['refused'] );
$write( 'rules', '' );

/* the letterhead: the business's own licence line, once it has one */
$plain = zrcpt_render_letterhead();
ZRCPT_Test_WP::$options[ ZDZ_Business_Profile::OPTION ] = array( 'identity' => array( 'license' => 'Licence 1001 <b>' ) );
ZDZ_Business_Profile::flush();
check( false === strpos( $plain, 'Licence' ) && false !== strpos( zrcpt_render_letterhead(), 'Licence 1001 &lt;b&gt;' ), 'the licence line is printed once the business has written one, and escaped' );
unset( ZRCPT_Test_WP::$options[ ZDZ_Business_Profile::OPTION ] );
ZDZ_Business_Profile::flush();

$write( 'catalog', "receipts:\n  item: \"Two Words\"\n" );
check( in_array( 'receipts.item', $paths( ZDZ_Identity_Pack::preview( 'example-co' ) ), true ), 'an item is an id' );
$write( 'catalog', "receipts:\n  cards:\n" . str_repeat( "    - title: \"Example rug\"\n      always: true\n", ZRCPT_Receipt_Builder::MAX_CARDS + 1 ) );
check( in_array( 'receipts.cards', $paths( ZDZ_Identity_Pack::preview( 'example-co' ) ), true ), 'more cards than a receipt keeps: refused, not cut' );
finish();
