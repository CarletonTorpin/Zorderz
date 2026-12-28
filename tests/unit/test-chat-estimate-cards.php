<?php
/**
 * What the chat does with an estimate on a press of Confirm is what its card showed: a change asked for in words, a new
 * estimate, and one that is emailed. The whole Estimates app is loaded, and the chat's own Confirm (ZANA_Actions); the Ai
 * answers what the test tells it. Between card and press the estimate, its address, and its approved copy change.
 *
 * Standalone (its own PHP process: working hooks). Run: php tests/unit/test-chat-estimate-cards.php
 */

require __DIR__ . '/support/estimate-site.php';

function get_user_meta( $uid, $key = '', $single = false ) { $m = $GLOBALS['zdz_test_user_meta'][ (int) $uid ] ?? array(); return '' === $key ? array_map( static function ( $v ) { return array( $v ); }, $m ) : ( $m[ $key ] ?? '' ); }
function update_user_meta( $uid, $key, $v ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; }
const ALEX  = 61; // sales
const SAM   = 62; // sales
const CASEY = 65; // the owner
$db = est_site_boot( array(
	ALEX  => array( 'zdz_sales', 'AA', 'Alex Example', 'alex@example.com' ),
	SAM   => array( 'zdz_sales', 'SS', 'Sam Example', 'sam@example.com' ),
	CASEY => array( 'zdz_owner', 'CC', 'Casey Example', 'casey@example.com' ),
) );

/** The Ai: answers in turn. */
final class Cards_Ai implements ZEST_AI_Provider {
	public static $says  = array();
	public static $asked = 0;
	public function is_configured(): bool { return true; }
	public function complete( array $messages, array $opts = array() ): array {
		self::$asked++;
		$a = array_shift( self::$says );
		return null === $a ? array( 'ok' => false, 'text' => '', 'error' => 'The Ai did not answer.', 'raw' => array() ) : array( 'ok' => true, 'text' => (string) json_encode( $a ), 'error' => '', 'raw' => array() );
	}
	public function parse_json( string $response ): ?array { $j = json_decode( $response, true ); return is_array( $j ) ? $j : null; }
}
ZEST_Dashboard::boot( new ZEST_Estimate_Engine( new Cards_Ai() ) );

if ( ! class_exists( 'ZANA_LLM_Client' ) ) {
	class ZANA_LLM_Client { const CALLER = 'analytics'; public static function is_shared_device( $u ) { return false; } }
}
foreach ( array( 'markers', 'actions' ) as $f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $f . '.php';
}
ZANA_Actions::$why_not = static function ( $verb, $uid ) { return ''; };
ZANA_Actions::$get     = static function ( $verb ) { return ZEST_ZANA_Bridge::verbs()[ $verb ] ?? null; };
ZANA_Actions::$invoke  = static function ( $verb, $args ) { return array( 'needs_confirm' => true ); };   // the registry holds every write

function line( string $name, $qty = 1, $price = 100.0, array $more = array() ): array { return $more + array( 'description' => $name, 'sub_description' => '', 'quantity' => $qty, 'unit_price' => $price ); }
function row( int $id ): array { global $wpdb; return (array) $wpdb->get_row( "SELECT * FROM wp_zest_estimates WHERE id = {$id}", ARRAY_A ); }
function rows(): int { global $wpdb; return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zest_estimates' ); }
/** The model asks for a change: [ the card's words, its id or '' ]. */
function card( string $verb, array $args ): array {
	$text = ZANA_Actions::process( '[ZDZ_ACTION]' . json_encode( array( 'verb' => $verb, 'args' => $args ) ) . '[/ZDZ_ACTION]', array( 'user_id' => get_current_user_id(), 'session_id' => 3, 'message' => 'please', 'sources' => array() ) );
	return array( $text, preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})/', $text, $m ) ? $m[1] : '' );
}
function press( string $id, ?int $uid = null ): array { return ZANA_Actions::confirm( $uid ?? get_current_user_id(), 3, $id ); }
function says( string $card, string ...$words ): bool { foreach ( $words as $w ) { if ( false === strpos( $card, $w ) ) { return false; } } return true; }

echo "== a new estimate\n";
as_user( ALEX );
$make = array( 'customer' => array( 'name' => 'Morgan Example', 'email' => 'morgan@example.com', 'city' => 'Springfield' ), 'line_items' => array( line( 'Table lamp', 2, 120 ), line( 'Shelf', 1, 60.5, array( 'sub_description' => 'oak' ) ) ), 'reference' => 'PO 7' );
$had  = rows();
list( $text, $id ) = card( 'estimate.create', $make );
ok( '' !== $id && says( $text, 'make an estimate for Morgan Example', 'morgan@example.com', '2 × Table lamp at', '120.00', '1 × Shelf, oak at', '60.50', 'The lines come to', '300.50', 'PO 7' ) && rows() === $had, 'its card says for whom, every line with its price, and the sum', $text );
$r = press( $id );
ok( $r['success'] && $had + 1 === rows(), 'a press makes it', $r );
$it = (int) $db->get_var( 'SELECT MAX(id) FROM wp_zest_estimates' );
$l  = json_decode( row( $it )['items_json'], true );
same( array( 'Table lamp', 2, 120, 'Shelf', 60.5 ), array( $l[0]['description'], (int) $l[0]['quantity'], (int) $l[0]['unit_price'], $l[1]['description'], (float) $l[1]['unit_price'] ), 'as it was shown' );
$r = press( $id );
ok( ! $r['success'] && $had + 1 === rows(), 'a second press makes nothing', $r );
list( $text, $id ) = card( 'estimate.create', array( 'line_items' => array() ) + $make );
ok( '' === $id && says( $text, 'Name at least one line' ), 'without a line there is a question, and no card', $text );
list( $text, $id ) = card( 'estimate.create', array( 'worked_out' => json_encode( array( 'line_items' => array( line( 'Hidden thing', 9, 9 ) ) ) ) ) + $make );
ok( says( $text, 'Table lamp' ) && ! says( $text, 'Hidden thing' ), 'what the model says of the held copy is not believed', $text );

echo "== a change in words\n";
$num = (string) row( $it )['billing_doc_num'];
$ask = array( 'estimate_number' => $num, 'instruction' => 'three lamps, and the shelf in walnut' );
$new = array( 'line_items' => array( line( 'Table lamp', 3, 120 ), line( 'Shelf', 1, 60.5, array( 'sub_description' => 'walnut' ) ), line( 'Delivery', 1, 25 ) ) );
Cards_Ai::$says = array( $new );
$was = row( $it )['items_json'];
list( $text, $id ) = card( 'estimate.modify', $ask );
ok( '' !== $id && says( $text, "change estimate #{$num} for Morgan Example", 'quantity 2 to 3', 'walnut', 'Delivery', '25.00', '300.50', '445.50' ) && row( $it )['items_json'] === $was, 'its card says each difference, and what the lines come to before and after', $text );
Cards_Ai::$asked = 0;
$r = press( $id );
$l = json_decode( row( $it )['items_json'], true );
ok( $r['success'] && 0 === Cards_Ai::$asked && 3 === count( $l ) && 3 === (int) $l[0]['quantity'] && 'walnut' === $l[1]['sub_description'], 'a press writes what was shown, without asking the Ai once more', array( $r, Cards_Ai::$asked, $l ) );

Cards_Ai::$says = array( array( 'line_items' => array( line( 'Table lamp', 1, 120 ) ) ) );
list( , $id ) = card( 'estimate.modify', array( 'instruction' => 'only one lamp' ) + $ask );
$db->query( "UPDATE wp_zest_estimates SET items_json = '" . json_encode( array( line( 'Floor lamp', 4, 200 ) ) ) . "' WHERE id = {$it}" );
$r = press( $id );
ok( ! $r['success'] && false !== strpos( $r['message'], 'changed since' ) && false !== strpos( row( $it )['items_json'], 'Floor lamp' ), 'when somebody changed the estimate meanwhile, nothing is written over it', $r );

Cards_Ai::$says = array( array( 'line_items' => array( line( 'Floor lamp', 4, 200 ) ) ) );
list( $text, $id ) = card( 'estimate.modify', array( 'instruction' => 'nice lamps' ) + $ask );
ok( '' === $id && says( $text, 'Nothing on the estimate would change' ), 'a change that changes nothing has no card', $text );
Cards_Ai::$says = array();
list( $text, $id ) = card( 'estimate.modify', $ask );
ok( '' === $id && '' !== trim( $text ), 'when the Ai does not answer there is no card either', $text );
Cards_Ai::$says = array( array( 'line_items' => array( line( 'Floor lamp', 1, 1 ) ) ) );
$doc = array( 'customer' => array(), 'line_items' => array( line( 'Floor lamp', 1, 1 ) ), 'notes' => '', 'reference' => '' );
list( $text, $id ) = card( 'estimate.modify', array( 'doc' => $doc, 'worked_out' => json_encode( $doc ), 'confirm_hash' => ZEST_Dashboard::canonical_doc_hash( $doc ) ) + $ask );
ok( says( $text, 'quantity 4 to 1', '800.00' ), 'an estimate that the model hands over ready is worked out all the same', $text );
Cards_Ai::$says  = array_fill( 0, 9, array( 'line_items' => array( line( 'Floor lamp', 1, 1 ) ) ) );
Cards_Ai::$asked = 0;
$text = ZANA_Actions::process( str_repeat( '[ZDZ_ACTION]' . json_encode( array( 'verb' => 'estimate.modify', 'args' => $ask ) ) . '[/ZDZ_ACTION]', 5 ), array( 'user_id' => ALEX, 'session_id' => 4, 'message' => 'please', 'sources' => array() ) );
ok( 3 === substr_count( $text, '[ZDZ_CONFIRM:' ) && 3 === Cards_Ai::$asked && says( $text, 'a lot at once' ), 'one answer has no more than three of them worked out', array( Cards_Ai::$asked, $text ) );
as_user( SAM );
list( $text, $id2 ) = card( 'estimate.modify', $ask );
ok( '' === $id2, 'somebody else\'s estimate has no card', $text );
ok( ! press( $id )['success'] && false === strpos( row( $it )['items_json'], '"unit_price":1}' ), 'and somebody else\'s card does nothing for them' );

echo "== one that is emailed\n";
as_user( ALEX );
$db->query( "UPDATE wp_zest_estimates SET customer_email = 'morgan@example.com', approved_fp = 'aaaa' WHERE id = {$it}" );
list( $text, $id ) = card( 'estimate.send', array( 'estimate_number' => $num ) );
ok( '' !== $id && says( $text, 'To: morgan@example.com' ), 'its card says the address', $text );
$db->query( "UPDATE wp_zest_estimates SET customer_email = 'somebody@example.com' WHERE id = {$it}" );
$r = press( $id );
ok( ! $r['success'] && false !== strpos( $r['message'], 'address on this estimate has changed' ), 'another address by then: not sent, and said', $r );
list( , $id ) = card( 'estimate.send', array( 'estimate_number' => $num ) );
$db->query( "UPDATE wp_zest_estimates SET approved_fp = 'bbbb' WHERE id = {$it}" );
$r = press( $id );
ok( ! $r['success'] && false !== strpos( $r['message'], 'Another copy' ), 'another approved copy by then: not sent, and said', $r );
$db->query( "UPDATE wp_zest_estimates SET customer_email = '' WHERE id = {$it}" );
list( $text, $id ) = card( 'estimate.send', array( 'estimate_number' => $num, 'to' => 'x@example.com' ) );
ok( '' === $id && says( $text, 'no email address' ), 'without an address there is no card, whatever the model says', $text );

est_site_done( 'test-chat-estimate-cards' );
