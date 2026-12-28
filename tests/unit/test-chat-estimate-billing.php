<?php
/**
 * What a chat card says is what the billing system gets, to the cent: the whole road, from the action the Ai writes, over its
 * Confirm card and the press, to the lines that are written there. FreshBooks is kept in memory.
 *
 *   1. a new estimate, with the prices the way a model writes them, and the house's rounding on the card already
 *   2. a change: a line nobody spoke of keeps its price to the cent, a new or changed one is rounded, and a line whose price or
 *      quantity was left out stays as it stands
 *      The boxes under a paper in the chat: half pieces, a box that is empty or cannot be read
 *      The lines the business puts on its papers: this app's own copy, the card, and the billing system have the same ones, and a
 *      change adds none with a price, and gives none another price, but to an estimate that gets its first prices by it. A line at
 *      0.00 that stands there stops nothing
 *      What else a card says: a tax that comes on top, a note for the team, another order
 *   3. a deleted estimate has no card: no change, no sending, no address; nor has a number beside the id of another
 *   4. two estimates to send: one card, and the other is named
 *   5. many random actions, as a model might write them: what is put up runs exactly as its card says. In a third of them the
 *      business puts a priced line on its papers and lists its taxes. Some change an estimate that has no price yet
 *   6. the screen of a new estimate shows the business's priced lines, the taxes, and the total as they are saved, also for one that
 *      waited for its prices; many random ones
 *
 * Standalone (its own PHP process): it answers WordPress' HTTP requests itself. Nothing leaves this process.
 * Run: php tests/unit/test-chat-estimate-billing.php [how many random actions] [seed]
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

require __DIR__ . '/support/estimate-billing-world.php';
require __DIR__ . '/../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'cards' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );
class_alias( 'stdClass', 'PHPUnit\Framework\TestCase' );   // the shared set-up is written as a test's
require __DIR__ . '/support/estimate-book-stubs.php';
require __DIR__ . '/support/desk-lead-stubs.php';
$zdz_root = dirname( __DIR__, 2 );
$zdz_est  = $zdz_root . '/zorderz-apps/apps/estimate/includes/';
foreach ( array( 'core-freshbooks', 'doc-guard', 'doc-preservation' ) as $zdz_f ) {
	require_once $zdz_root . '/zorderz/inc/class-zdz-' . $zdz_f . '.php';
}
foreach ( array( 'interface-zest-ai-provider', 'interface-zest-desk-billing', 'class-zest-desk-billing-freshbooks', 'class-zest-poe-client', 'class-zest-router-client', 'class-zest-engine', 'class-zest-followup-ajax', 'class-zest-rows-note', 'class-zest-dashboard', 'class-zest-approve', 'class-zest-put-lines', 'class-zest-lists', 'class-zest-doc-reader', 'class-zest-tax', 'class-zest-screen-lines', 'class-zest-zana-bridge' ) as $zdz_f ) {
	require_once $zdz_est . $zdz_f . '.php';
}
foreach ( array( 'markers', 'actions' ) as $zdz_f ) {
	require_once $zdz_root . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_f . '.php';
}

/** The model that works out a change: what the test says it answers. */
final class ZDZ_Test_Card_Model implements ZEST_AI_Provider {
	/** @var callable the lines it is shown => the lines it answers */
	public static $does;
	public function is_configured(): bool { return true; }
	public function complete( array $messages, array $opts = array() ): array {
		return array( 'ok' => true, 'text' => json_encode( array( 'line_items' => call_user_func( self::$does, json_decode( $messages[1]['content'], true )['existing_line_items'] ) ) ), 'error' => '' );
	}
	public function parse_json( string $text ) { return json_decode( $text, true ); }
}

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want, JSON_UNESCAPED_UNICODE ) . "\n     got      " . json_encode( $got, JSON_UNESCAPED_UNICODE );
	}
}
function says( string $card, array $words, string $what, bool $want = true ): void { foreach ( $words as $w ) { is_same( $want, false !== strpos( $card, $w ), $what . ' [' . $w . ']' . ( $want ? ' in "' . $card . '"' : '' ) ); } }

$site = new class() extends ZDZ_Test_DeskOld_LeadCase {
	public function start(): void {
		$this->setUp();
		$this->catalog( array( 'sample-widget' => 'Widget' ) );
		$this->db->table( ( new ReflectionMethod( ZDZ_Test_DeskOld_Case::class, 'create_of' ) )->getClosure()( 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$changes}', 'wp_zest_line_changes' ) );   // the history of changes
	}
	public function row( int $id ): array { return (array) $this->db->one( 'wp_zest_estimates', 'id', $id ); }
	public function put( int $id, array $f ): void { $GLOBALS['wpdb']->update( 'wp_zest_estimates', $f, array( 'id' => $id ) ); }
	public function newest(): int { return (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(id) FROM wp_zest_estimates' ); }
};
$site->start();
const ALEX = 81;   // sales, AA
$GLOBALS['zdz_test_current_user'] = ALEX;
$engine = new ReflectionProperty( 'ZEST_Dashboard', 'engine' );
$engine->setAccessible( true );
$engine->setValue( null, new ZEST_Estimate_Engine( new ZDZ_Test_Card_Model() ) );
ZANA_Actions::$why_not = static function ( $verb, $uid ) { return ''; };
ZANA_Actions::$get     = static function ( $verb ) { return ZEST_ZANA_Bridge::verbs()[ $verb ] ?? null; };
ZANA_Actions::$invoke  = static function ( $verb, $args ) { return array( 'needs_confirm' => true ); };   // the registry holds every write

function house( array $rounding ): void {
	$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $rounding ? array( 'rounding' => array( 'price' => $rounding ) ) : array();
	ZDZ_Doc_Conventions::flush();
}
/** The model asks for these: [ the words, the ids of the cards ]. */
function asks( array $actions, string $message = 'please' ): array {
	$GLOBALS['zdz_test_transients'] = array();   // the hourly cap is another test's
	$text = ZANA_Actions::process( implode( "\n", array_map( static function ( $a ) { return '[ZDZ_ACTION]' . json_encode( array( 'verb' => $a[0], 'args' => $a[1] ) ) . '[/ZDZ_ACTION]'; }, $actions ) ), array( 'user_id' => ALEX, 'session_id' => 3, 'message' => $message, 'sources' => array() ) );
	preg_match_all( '/\[ZDZ_CONFIRM:([a-f0-9]{32})/', $text, $m );
	return array( $text, $m[1] );
}
function press( string $id ): array { return ZANA_Actions::confirm( ALEX, 3, $id ); }
function there(): array { return end( ZDZ_Test_FB::$ests ) ?: array(); }
function lines_of( array $e ): array { return array_map( static function ( $l ) { return array( $l['name'], $l['description'], (float) $l['qty'], (float) $l['unit_cost']['amount'] ); }, $e['lines'] ); }
$morgan = array( 'name' => 'Morgan Example', 'email' => 'morgan@example.com' );

/* 1. a new estimate */

house( array( 'increment' => 10, 'mode' => 'ceil' ) );
list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => array( array( 'name' => 'Widget', 'description' => 'white', 'qty' => '2 1/2', 'price' => '$1,250.00' ), array( 'description' => 'Fitting', 'quantity' => 1, 'unit_price' => 355.2 ), array( 'description' => 'Discount', 'unit_price' => '-$50.00' ) ) ) ) ) );
says( $text, array( '2.5 × Widget, white at $1,250.00', '1 × Fitting at $360.00', '1 × Discount at -$50.00', 'The lines come to $3,435.00' ), 'its card says the prices as they will stand there' );
is_same( true, isset( $ids[0] ) && press( $ids[0] )['success'], 'a press makes it' );
is_same( array( array( 'Widget', 'white', 2.5, 1250.0 ), array( 'Fitting', '', 1.0, 360.0 ), array( 'Discount', '', 1.0, -50.0 ) ), lines_of( there() ), 'and there they are' );
is_same( '3435.00', there()['amount']['amount'], 'to the same sum' );
list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => '12,50' ) ) ) ) ) );
is_same( array(), $ids, 'a price nobody can read has no card' );
says( $text, array( 'can\'t read the price on Widget', '12,50' ), 'and is asked about' );
list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => array( 'client_id' => 77 ) + $morgan, 'billing_cust_id' => 77, 'discount_value' => 5, 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 100, 'taxName1' => 'VAT', 'taxAmount1' => 20, 'pb' => array( 'x' => 1 ) ) ) ) ) ) );
is_same( array( 'customer' => array( 'email' => 'morgan@example.com', 'name' => 'Morgan Example' ), 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 100 ) ) ),
	isset( $ids[0] ) ? array_intersect_key( ZANA_Actions::normalize_args( json_decode( ZANA_Actions::get_row( ALEX, 3, $ids[0] )['args']['worked_out'], true ) ), array( 'customer' => 1, 'line_items' => 1 ) ) : $text, 'what the card does not say is not held' );

$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'rounding' => array( 'price' => array( 'increment' => 10, 'mode' => 'ceil' ) ), 'estimate' => array( 'trailing' => array( array( 'text' => 'Call-out', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => 'Thank you.' ) ) ) );
ZDZ_Doc_Conventions::flush();
list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => 95 ) ) ) ) ) );
says( $text, array( '1 × Widget at $100.00', '1 × Call-out at $45.00', 'The lines come to $145.00' ), 'a line with a price that the house puts on every estimate is on the card' );
press( $ids[0] );
is_same( '145.00', there()['amount']['amount'], 'and it comes to the same there' );

/* 2. a change */

/** An estimate of Alex's that the office has worked on: a price to the cent, a line below a cent, two lines of one name. */
function estimate( array $conventions = array() ): int {
	house( array() );
	house_lines( $conventions['estimate'] ?? array() );
	list( , $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $GLOBALS['morgan'], 'line_items' => array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 2, 'unit_price' => 355.2 ), array( 'description' => 'Fitting', 'quantity' => 1.5, 'unit_price' => 41.25 ) ) ) ) ) );
	press( $ids[0] );
	$k = array_key_last( ZDZ_Test_FB::$ests );
	ZDZ_Test_FB::$ests[ $k ]['lines'][] = array( 'type' => 0, 'name' => 'Screw', 'description' => '', 'qty' => '1000', 'unit_cost' => array( 'amount' => '0.125', 'code' => 'USD' ) );
	house( array( 'increment' => 10, 'mode' => 'ceil' ) );
	return $GLOBALS['site']->newest();
}
/** The person asks for a change, and the model answers with these lines: [ the card, its id or '' ]. */
function change( int $row, callable $does, array $args = array() ): array {
	ZDZ_Test_Card_Model::$does = $does;
	list( $text, $ids ) = asks( array( array( 'estimate.modify', $args + array( 'estimate_number' => $GLOBALS['site']->row( $row )['billing_doc_num'], 'instruction' => 'change it' ) ) ) );
	return array( $text, $ids[0] ?? '' );
}
$at = estimate();
list( $text, $id ) = change( $at, static function ( $lines ) { $lines[1]['unit_price'] = '$52.50'; $lines[] = array( 'name' => 'Shelf', 'price' => 61, 'qty' => '1/2' ); return $lines; } );
says( $text, array( 'Line 2 (Fitting): price $41.25 to $60.00', 'Shelf (quantity 0.5), $35.00', 'come to $897.28 now, and to $960.40 after' ), 'its card says each change as it will be written' );
says( $text, array( 'Widget', 'Screw' ), 'and not a word of the lines nobody spoke of', false );
is_same( true, '' !== $id && press( $id )['success'], 'a press writes it' );
is_same( array( array( 'Widget', 'white', 2.0, 355.2 ), array( 'Fitting', '', 1.5, 60.0 ), array( 'Screw', '', 1000.0, 0.125 ), array( 'Shelf', '', 0.5, 70.0 ) ), lines_of( there() ), 'the lines that stood there keep their price, one below a cent too' );
is_same( '960.40', there()['amount']['amount'], 'and it comes to what the card said' );

$at = estimate();
list( $text, $id ) = change( $at, static function ( $lines ) { $lines[0]['description'] = 'Widget, large'; return $lines; } );
says( $text, array( 'come to $897.28 now, and to $897.28 after' ), 'a line that is only reworded' );
press( $id );
is_same( array( 'Widget, large', 'white', 2.0, 355.2 ), lines_of( there() )[0], 'keeps its price there' );

$at = estimate();
list( $text, $id ) = change( $at, static function ( $lines ) { return array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 3 ), array( 'description' => 'Fitting' ), array( 'description' => 'Screw', 'unit_price' => '0.125' ) ); } );
says( $text, array( 'can\'t read the price on Screw' ), 'a price below a cent as text is asked about' );
list( $text, $id ) = change( $at, static function ( $lines ) { return array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 3 ), array( 'description' => 'Fitting' ), array( 'description' => 'Screw' ) ); } );
says( $text, array( 'quantity 2 to 3' ), 'what is left out is as it stands' );
press( $id );
is_same( array( array( 'Widget', 'white', 3.0, 355.2 ), array( 'Fitting', '', 1.5, 41.25 ), array( 'Screw', '', 1000.0, 0.125 ) ), lines_of( there() ), 'there as well' );
list( $text, $id ) = change( $at, static function ( $lines ) { $lines[0]['unit_price'] = 'about 900'; return $lines; } );
is_same( '', $id, 'a change with a price nobody can read has no card' );
says( $text, array( 'can\'t read the price on Widget', 'about 900' ), 'and is asked about' );
house( array( 'increment' => 0.05, 'mode' => 'floor' ) );
list( $text, $id ) = change( $at, static function ( $lines ) { $lines[1]['unit_price'] = 2.3; return $lines; } );
says( $text, array( 'price $41.25 to $2.30' ), 'steps of five cents' );
press( $id );
is_same( 2.3, lines_of( there() )[1][3], 'and written as shown' );

/* the boxes under a paper in the chat: the same change once more, after it was changed back */

house( array() );
$at  = estimate();
$num = (string) $site->row( $at )['billing_doc_num'];
$box = static function ( string $to ) use ( $num ): array {
	$c = ZEST_Chat_Card::card( array( 'estimate_number' => $num, 'user_id' => ALEX ) );
	return ZEST_Chat_Card::preview_change( array( 'estimate_number' => $num, 'user_id' => ALEX, 'base' => $c['card']['base'], 'changes' => array( array( 'type' => 'qty', 'line' => 0, 'to' => $to ) ) ) );
};
$yes = static function ( array $p ): array { return ZEST_ZANA_Bridge::update_from_chat( ( $p['args'] ?? array() ) + array( 'confirmed' => true, 'user_id' => ALEX ) ); };
$was = null;
foreach ( array( '3', '2', '3', '2', '3' ) as $n => $to ) {
	$p = $box( $to );
	$r = $yes( $p );
	is_same( array( true, (float) $to, (float) $to ), array( $r['success'], (float) there()['lines'][0]['qty'], (float) json_decode( (string) $site->row( $at )['items_json'], true )[0]['quantity'] ), 'press ' . ( $n + 1 ) . ", to $to: " . $r['message'] );
	$was = $was ?? $p;
}
$two_cards = array( $box( '4' ), $box( '4' ) );
is_same( true, $yes( $two_cards[0] )['success'], 'a card' );
$before = there();
$r = $yes( $two_cards[0] );
is_same( array( true, $before ), array( false === strpos( $r['message'], 'is changed' ) || $r['success'], there() ), 'pressed twice it is written once: ' . $r['message'] );
is_same( array( false, $before ), array( $yes( $two_cards[1] )['success'], there() ), 'and so is a second card of the same copy' );
$r = $yes( $was );
is_same( array( false, $before ), array( $r['success'], there() ), 'an old card once more: ' . $r['message'] );
$yes( $box( '3' ) );
$before = there();
$r = $yes( $two_cards[0] );
is_same( array( false, $before ), array( $r['success'], there() ), 'a card that was pressed, and whose change was taken back since: nothing is written, and it is not called changed' );
says( $r['message'], array( 'was changed back', 'Nothing was changed now' ), 'that is said' );
says( $r['message'], array( 'is changed' ), 'and nothing else', false );

/* the lines that the business puts on its papers */

function house_lines( array $lines, array $more = array() ): void {
	$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $more + array( 'estimate' => $lines );
	ZDZ_Doc_Conventions::flush();
}
/** Of the newest estimate: its lines there, its lines on this app's own row, and both sums. */
function both( int $row ): array {
	$e    = ZDZ_Test_FB::$ests[ (int) $GLOBALS['site']->row( $row )['billing_doc_id'] ];
	$mine = json_decode( (string) $GLOBALS['site']->row( $row )['items_json'], true );
	return array( lines_of( $e ), array_map( static function ( $l ) { return array( $l['description'], (string) ( $l['sub_description'] ?? '' ), (float) $l['quantity'], (float) $l['unit_price'] ); }, $mine ), $e['amount']['amount'], number_format( ZEST_Doc_Renderer::row_total( $GLOBALS['site']->row( $row ) ), 2, '.', '' ) );
}
/** The same lines and the same sum in both places. */
function same_both( array $want, string $sum, int $row, string $what ): void { is_same( array( $want, $want, $sum, $sum ), both( $row ), $what ); }
/** The office works on it in the billing system. */
function office( int $row, callable $does ): void {
	$k = (int) $GLOBALS['site']->row( $row )['billing_doc_id'];
	ZDZ_Test_FB::$ests[ $k ]['lines'] = array_values( $does( ZDZ_Test_FB::$ests[ $k ]['lines'] ) );
	ZDZ_Test_FB::$ests[ $k ]          = ZDZ_Test_FB::sum( ZDZ_Test_FB::$ests[ $k ] );
}
function made( array $lines ): int {
	list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $GLOBALS['morgan'], 'line_items' => $lines ) ) ) );
	is_same( true, isset( $ids[0] ) && press( $ids[0] )['success'], 'it is made: ' . $text );
	return $GLOBALS['site']->newest();
}
$two   = array( array( 'description' => 'Widget', 'sub_description' => 'white', 'quantity' => 3, 'unit_price' => 300 ), array( 'description' => 'Fitting', 'quantity' => 1.5, 'unit_price' => 40 ) );
$usual = array( 'leading' => array( array( 'description' => 'Valid 30 days' ) ), 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => 'Thank you.' ) ) );
$more  = static function ( $lines ) { foreach ( $lines as $k => $l ) { if ( 'Fitting' === $l['description'] ) { $lines[ $k ]['quantity'] = 2; } } return $lines; };
$first = array( 'Valid 30 days', '', 1.0, 0.0 );
$last  = array( 'Thank you.', '', 1.0, 0.0 );
$goods = array( array( 'Widget', 'white', 3.0, 300.0 ), array( 'Fitting', '', 1.5, 40.0 ) );
$goods2 = array( $goods[0], array( 'Fitting', '', 2.0, 40.0 ) );
$cost  = static function ( float $p, float $n = 1.0, string $words = '' ): array { return array( 'Delivery', $words, $n, $p ); };
foreach ( array( array(), array( 'rounding' => array( 'price' => array( 'increment' => 10, 'mode' => 'ceil' ) ) ) ) as $rounding ) {
	$how = $rounding ? ', prices in steps of ten' : '';
	house_lines( $usual, $rounding );
	list( $text ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => $two ) ) ) );
	says( $text, array( '1 × Delivery at $45.00', 'The lines come to $1,005.00', 'Valid 30 days; Thank you.' ), 'the card of a new one has the business\'s own lines' . $how );
	$at = made( $two );
	same_both( array( $first, $goods[0], $goods[1], $cost( 45 ), $last ), '1005.00', $at, 'and so have both copies' . $how );
	$at = made( array( $two[0], array( 'description' => 'Delivery', 'sub_description' => 'to the yard', 'unit_price' => 20 ), $two[1] ) );
	same_both( array( $first, $goods[0], $cost( 20, 1, 'to the yard' ), $goods[1], $last ), '980.00', $at, 'one that was typed keeps its price' . $how );

	$at = made( $two );
	office( $at, static function ( $l ) { $l[3]['unit_cost']['amount'] = '22.50'; return $l; } );
	list( $text, $id ) = change( $at, $more );
	says( $text, array( 'come to $982.50 now, and to $1,002.50 after' ), 'a delivery that the office made cheaper' . $how );
	press( $id );
	same_both( array( $first, $goods2[0], $goods2[1], $cost( 22.5 ), $last ), '1002.50', $at, 'stays as cheap' . $how );

	office( $at, static function ( $l ) { unset( $l[3] ); return $l; } );
	list( $text, $id ) = change( $at, static function ( $l ) { $l[2]['quantity'] = 1.5; return $l; } );
	says( $text, array( 'come to $980.00 now, and to $960.00 after' ), 'one that the office took off' . $how );
	press( $id );
	same_both( array( $first, $goods[0], $goods[1], $last ), '960.00', $at, 'stays off' . $how );

	$at = made( $two );
	list( $text, $id ) = change( $at, static function ( $l ) { unset( $l[3] ); return array_values( $l ); } );
	says( $text, array( 'removed: Delivery', 'come to $1,005.00 now, and to $960.00 after' ), '"take the delivery off"' . $how );
	press( $id );
	same_both( array( $first, $goods[0], $goods[1], $last ), '960.00', $at, 'takes it off' . $how );

	$at = made( $two );
	list( $text, $id ) = change( $at, static function ( $l ) { $l[3]['quantity'] = 2; $l[3]['sub_description'] = 'both houses'; return $l; } );
	says( $text, array( 'quantity 1 to 2', 'and to $1,050.00 after' ), 'two deliveries' . $how );
	press( $id );
	same_both( array( $first, $goods[0], $goods[1], $cost( 45, 2, 'both houses' ), $last ), '1050.00', $at, 'are two' . $how );

	house_lines( array(), $rounding );
	$at = made( $two );
	house_lines( $usual, $rounding );
	list( $text, $id ) = change( $at, $more );
	says( $text, array( 'come to $960.00 now, and to $980.00 after' ), 'a change of an estimate from before the business had these lines' . $how );
	says( $text, array( 'added', 'Delivery', 'Valid', 'Thank you' ), 'puts none of them on' . $how, false );
	press( $id );
	same_both( $goods2, '980.00', $at, 'in either place' . $how );

	$at = made( $two );
	list( $text, $id ) = change( $at, static function ( $l ) use ( $more ) { unset( $l[3] ); return array_values( $more( $l ) ); } );
	press( $id );
	same_both( array( $first, $goods2[0], $goods2[1], $last ), '980.00', $at, 'one that has them' . $how );
	list( $text, $id ) = change( $at, static function ( $l ) { $l[] = array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 60 ); return $l; } );
	says( $text, array( 'added: Shelf' ), 'one more line' . $how );
	says( $text, array( 'order' ), 'the closing line stays last without a word' . $how, false );
	press( $id );
	same_both( array( $first, $goods2[0], $goods2[1], array( 'Shelf', '', 1.0, 60.0 ), $last ), '1040.00', $at, 'above the closing line' . $how );
	office( $at, static function ( $l ) { $l[] = array( 'type' => 0, 'name' => 'Extra trip', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '80.00', 'code' => 'USD' ) ); return $l; } );
	list( $text, $id ) = change( $at, static function ( $l ) { $l[1]['quantity'] = 4; return $l; } );
	press( $id );
	same_both( array( $first, array( 'Widget', 'white', 4.0, 300.0 ), $goods2[1], array( 'Shelf', '', 1.0, 60.0 ), $last, array( 'Extra trip', '', 1.0, 80.0 ) ), '1420.00', $at, 'what the office put under it stays there' . $how );
}
$stub = static function ( $lines ) { return array_map( static function ( $l ) { return array( 'unit_price' => 0 ) + $l; }, $lines ); };
update_option( ZEST_Making::ZERO_BY, 'sellers' );
$at   = made( $stub( $two ) );
same_both( array( $first, array( 'Widget', 'white', 3.0, 0.0 ), array( 'Fitting', '', 1.5, 0.0 ), $last ), '0.00', $at, 'an estimate without a price has no priced line of the business' );
$first_prices = static function ( $l ) { foreach ( $l as $k => $x ) { $l[ $k ]['unit_price'] = array( 'Widget' => 300, 'Fitting' => 40 )[ $x['description'] ] ?? $x['unit_price']; } return $l; };
$whole        = array( $first, $goods[0], $goods[1], $cost( 45 ), $last );
list( $text, $id ) = change( $at, $first_prices );
says( $text, array( 'come to $0.00 now, and to $1,005.00 after', 'added: Delivery (quantity 1), $45.00' ), 'when it gets its first prices, the priced line of the business is put on, and the card says it' );
press( $id );
same_both( $whole, '1005.00', $at, 'and what the card said is there' );
list( $text, $id ) = change( $at, static function ( $l ) { unset( $l[3] ); return array_values( $l ); } );
press( $id );
list( $text, $id ) = change( $at, $more );
says( $text, array( 'Delivery' ), 'once it has prices, a line that was taken off does not come back', false );
house_lines( $usual, array( 'rounding' => array( 'price' => array( 'increment' => 10, 'mode' => 'ceil' ) ) ) );
$at = made( $stub( $two ) );
list( $text, $id ) = change( $at, $first_prices );
says( $text, array( 'and to $1,005.00 after' ), 'a business that rounds its prices: its own line has the price it was given' );
press( $id );
same_both( $whole, '1005.00', $at, 'there as well' );
house_lines( $usual );
$at = made( $stub( $two ) );
list( $text, $id ) = change( $at, $more );
says( $text, array( 'Delivery' ), 'a change without a price puts none on', false );
list( $text, $id ) = change( $at, static function ( $l ) use ( $first_prices ) { $l = $first_prices( $l ); $l[] = array( 'description' => 'Delivery', 'quantity' => 1, 'unit_price' => 20 ); return $l; } );
says( $text, array( 'and to $980.00 after' ), 'one that comes with the change has its own price' );

$always = array( 'leading' => array( array( 'description' => 'Call-out', 'price' => 45.5 ) ), 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ) ) );
house_lines( $always );
$at = made( $stub( $two ) );
is_same( '90.50', both( $at )[2], 'a line that the business charges on each estimate is on one that waits for its prices' );
list( $text, $id ) = change( $at, static function ( $l ) use ( $first_prices ) { return $first_prices( $l ); } );
says( $text, array( 'come to $90.50 now, and to $1,050.50 after' ), 'and is on it once afterwards' );
house_lines( $always );
is_same( false, ZEST_Put_Lines::named( (string) $site->row( $at )['billing_doc_num'], ALEX )['priced'], 'with nothing but lines of the business it still waits' );
$r = ZEST_Put_Lines::put( $site->row( $at ), array( 'line_items' => $two, 'customer' => array() ), ALEX, false );
is_same( true, $r['ok'], 'and takes the lines of a reading: ' . $r['message'] );
same_both( array( array( 'Call-out', '', 1.0, 45.5 ), $goods[0], $goods[1], $cost( 45 ) ), '1050.50', $at, 'with each of the business\'s lines once' );

house_lines( $usual );
$at = made( $stub( array( $two[0] ) ) );
$r  = ZEST_Put_Lines::put( $site->row( $at ), array( 'line_items' => $two, 'customer' => array() ), ALEX, false );
is_same( true, $r['ok'], 'a reading is put on one without a price: ' . json_encode( $r ) );
says( (string) $r['message'], array( 'usually' ), 'with nothing to say', false );
same_both( $whole, '1005.00', $at, 'it is made like a new one' );
$r = ZEST_Put_Lines::put( $site->row( $at ), array( 'line_items' => array( $two[0] ), 'customer' => array() ), ALEX, true );
says( (string) $r['message'], array( 'Your estimates usually have this line too: Delivery at $45.00.' ), 'in place of the lines of one with prices: what does not come on is said' );
same_both( array( $first, $goods[0], $last ), '900.00', $at, 'and it has the lines that the screen showed' );

/** What the screen has: its lines, the business's own beside them, and the total it says. */
function screen( array $lines, int $for = 0 ): array {
	$raw = array( 'ok' => true, 'estimate' => array( 'line_items' => $lines, 'customer' => $GLOBALS['morgan'] ), 'warnings' => array() );
	$res = ZEST_Tax::preview( ZEST_Screen_Lines::as_made( $raw, ALEX, $for ) );
	$own = $res['house'] ?? array();
	$sum = 0.0;
	foreach ( array_merge( $res['estimate']['line_items'], $own ) as $l ) { $sum += ZEST_Doc_Renderer::line_amount( $l['unit_price'], $l['quantity'] ); }
	return array( 'lines' => $res['estimate']['line_items'], 'house' => $own, 'has' => array_key_exists( 'house', $res ), 'total' => number_format( $res['tax']['total'] ?? $sum, 2, '.', '' ), 'tax' => $res['tax'] ?? null );
}
$own = static function ( array $s ): array { return array_map( static function ( $l ) { return array( $l['description'], (float) $l['unit_price'], (float) $l['quantity'], ! empty( $l['first'] ) ); }, $s['house'] ); };

/* a line of the business that was taken off, or that it has worded anew since */

foreach ( array( 'in words', 'by hand', 'by the office' ) as $by ) {
	$at = made( $two );
	if ( 'in words' === $by ) {
		list( , $id ) = change( $at, static function ( $l ) { return array_slice( $l, 1, 3 ); } );
		press( $id );
	} elseif ( 'by hand' === $by ) {
		$doc = ZEST_Billing_Doc::read( 'estimate', (string) $site->row( $at )['billing_doc_id'] );
		ZEST_Billing_View::save( 'estimate', (string) $doc['id'], ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), bin2hex( random_bytes( 12 ) ), '', array( array( 'type' => 'remove', 'line' => 0 ), array( 'type' => 'remove', 'line' => 4 ) ), ALEX );
	} else {
		office( $at, static function ( $l ) { return array_slice( $l, 1, 3 ); } );
	}
	list( $text, $id ) = change( $at, $more );
	says( $text, array( 'come to $1,005.00 now, and to $1,025.00 after' ), "taken off $by: another change" );
	says( $text, array( 'added', 'Thank you', 'Valid' ), "brings neither back, taken off $by", false );
	press( $id );
	same_both( array( $goods2[0], $goods2[1], $cost( 45 ) ), '1025.00', $at, "nor writes it, taken off $by" );
}
$at   = made( $two );
$anew = $usual;
$anew['trailing'][1]['text'] = 'Thank you for asking us.';
$anew['trailing'][0]['price'] = 60;
house_lines( $anew );
list( $text, $id ) = change( $at, $more );
says( $text, array( 'and to $1,025.00 after' ), 'worded anew, and at another price' );
says( $text, array( 'added', 'Thank you' ), 'an estimate that stands keeps the one it has', false );
press( $id );
same_both( array( $first, $goods2[0], $goods2[1], $cost( 45 ), $last ), '1025.00', $at, 'there as well' );
$hold = static function ( int $days ): array { return array( 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => "Prices hold for {$days} days." ) ) ); };
house_lines( $hold( 30 ) );
$at = made( $two );
house_lines( $hold( 14 ) );
$r = ZEST_Put_Lines::put( $site->row( $at ), array( 'line_items' => array( $two[0] ), 'customer' => array() ), ALEX, true );
same_both( array( $goods[0], array( 'Prices hold for 30 days.', '', 1.0, 0.0 ) ), '900.00', $at, 'other lines in place of its own: it keeps its closing sentence, and has it once' );
house_lines( $hold( 30 ) );
$at = made( $stub( $two ) );
list( , $id ) = change( $at, static function ( $l ) { return array_slice( $l, 0, 2 ); } );
press( $id );
$r = ZEST_Put_Lines::put( array( 'house_lines' => 1 ) + $site->row( $at ), array( 'line_items' => $two, 'customer' => array() ), ALEX, false );
same_both( array( $goods[0], $goods[1], $cost( 45 ) ), '1005.00', $at, 'a sentence that was taken off one that waited for its prices stays off, and what comes with the prices comes' );
says( (string) $r['message'], array( 'usually have this line too: Prices hold for 30 days. It is not on this one.' ), 'which is said' );
$at = made( $stub( $two ) );
list( , $id ) = change( $at, static function ( $l ) { return array_slice( $l, 0, 2 ); } );
press( $id );
$is = ZEST_Put_Lines::standing( $site->row( $at ) );
is_same( array( 'Widget', 'Fitting', 'Delivery' ), array_column( ZEST_Dashboard::with_house( array( 'house_lines' => 1 ) + $site->row( $at ), $first_prices( $is ), $is ), 'description' ), 'its first prices in words bring what comes with prices, and not the sentence' );

$at = made( $stub( array( $two[0], array( 'description' => 'Delivery', 'quantity' => 1, 'unit_price' => 0 ) ) ) );
$r  = ZEST_Put_Lines::put( $site->row( $at ), array( 'line_items' => $two, 'customer' => array() ), ALEX, false );
same_both( array( $goods[0], $goods[1], $cost( 45 ), array( 'Prices hold for 30 days.', '', 1.0, 0.0 ) ), '1005.00', $at, 'a delivery that waited for its price like the rest gets the business\'s' );

/* an estimate that had prices waits for none, whatever is left on it */

house_lines( array( 'leading' => array( array( 'description' => 'Call-out', 'price' => 60 ) ) ) + $usual );
$repair = static function ( $l ) { $l[] = array( 'description' => 'Repair', 'quantity' => 1, 'unit_price' => 80 ); return $l; };
$at     = made( $two );
list( $text, $id ) = change( $at, static function ( $l ) { return array( $l[0] ); } );
says( $text, array( 'come to $1,065.00 now, and to $60.00 after' ), 'only the call-out is left' );
press( $id );
$num = (string) $site->row( $at )['billing_doc_num'];
is_same( true, ZEST_Put_Lines::named( $num, ALEX )['priced'], 'that is its price: it does not wait for one' );
$r = ZEST_Put_Lines::put( $site->row( $at ), array( 'line_items' => $two, 'customer' => array() ), ALEX, false );
is_same( array( false, 'priced' ), array( $r['ok'], $r['code'] ), 'so nothing is put on it unasked' );
is_same( array(), $own( screen( array( $two[0] ), $at ) ), 'and the screen has none of the business\'s lines for it' );
list( $text, $id ) = change( $at, static function ( $l ) { $l[0]['description'] = 'First hour'; return $l; } );
says( $text, array( 'come to $60.00 now, and to $60.00 after' ), 'another name for it is no first price' );
says( $text, array( 'added' ), 'and brings nothing on', false );
list( $text, $id ) = change( $at, $repair );
says( $text, array( 'come to $60.00 now, and to $140.00 after' ), 'nor does a repair' );
press( $id );
same_both( array( array( 'Call-out', '', 1.0, 60.0 ), array( 'Repair', '', 1.0, 80.0 ) ), '140.00', $at, 'in both places' );

house_lines( $usual );
$at = made( $two );
office( $at, static function ( $l ) { $l = array_slice( $l, 0, 3 ); $l[1]['unit_cost']['amount'] = $l[2]['unit_cost']['amount'] = '0.00'; return $l; } );
is_same( 0.0, (float) both( $at )[2], 'the office takes every price off, and the delivery' );
list( $text ) = change( $at, $first_prices );
says( $text, array( 'Delivery' ), 'this app\'s own copy still has them, so they are no first ones', false );
list( , $id ) = change( $at, static function ( $l ) { $l[1]['quantity'] = 4; return $l; } );
press( $id );
is_same( array( 0.0, 1 ), array( (float) both( $at )[3], (int) $site->row( $at )['had_prices'] ), 'a change later its own copy has none either, and a mark that it had' );
list( , $id ) = change( $at, static function ( $l ) { $l[1]['quantity'] = 3; return $l; } );
press( $id );
list( $text, $id ) = change( $at, $first_prices );
says( $text, array( 'come to $0.00 now, and to $960.00 after' ), 'given prices once more, it has them back' );
says( $text, array( 'Delivery' ), 'and the delivery stays off', false );
press( $id );
same_both( array( $first, $goods[0], $goods[1] ), '960.00', $at, 'in both places too' );

/* somebody who may change prices alone gives an estimate its first ones: the business's line is not theirs */


$at     = made( $stub( $two ) );
$rights = $GLOBALS['zdz_test_user_meta'][ ALEX ] ?? array();
update_user_meta( ALEX, ZEST_Rights::META, array( 'edit_quantity' => 'no', 'edit_wording' => 'no' ) );
is_same( false, ZEST_Rights::all( ALEX ), 'they may not change everything' );
list( $text, $id ) = change( $at, $first_prices );
is_same( true, '' !== $id && press( $id )['success'], 'the first prices are written: ' . $text );
same_both( $whole, '1005.00', $at, 'with the business\'s line' );
list( $text, $id ) = change( $at, static function ( $l ) { unset( $l[3] ); return array_values( $l ); } );
is_same( '', $id, 'they may not take it off' );
$GLOBALS['zdz_test_user_meta'][ ALEX ] = $rights;
is_same( true, ZEST_Rights::all( ALEX ), 'and everything again' );

/* the screen of a new estimate */

$see = screen( $two );
is_same( array( $two, array( array( 'Delivery', 45.0, 1.0, false ) ), '1005.00' ), array( $see['lines'], $own( $see ), $see['total'] ), 'the screen has the business\'s priced line beside the lines, and in its total' );
house_lines( $always );
is_same( array( array( 'Call-out', 45.5, 1.0, true ), array( 'Delivery', 45.0, 1.0, false ) ), $own( screen( $two ) ), 'one that comes first says so' );
is_same( array( '90.50', both( made( $stub( $two ) ) )[2] ), array( screen( $stub( $two ) )['total'], '90.50' ), 'lines without a price: what is charged on each estimate is on the screen as it is saved' );
house_lines( $usual );
is_same( array(), $own( screen( array( $two[0], array( 'description' => 'Delivery', 'quantity' => 1, 'unit_price' => 20 ) ) ) ), 'one that was typed takes its place' );
$wait = made( $stub( $two ) );
$full = made( $two );
is_same( array( '1005.00', '960.00', array() ), array( screen( $two, $wait )['total'], screen( $two, $full )['total'], $own( screen( $two, $full ) ) ), 'for an estimate that waits for prices like a new one, for one that has some not' );
$again = ZEST_Screen_Lines::again( array( 'line_items' => $two, 'customer' => $morgan ), ALEX );
is_same( array( array( 'Delivery', 45.0, 1.0, false ) ), $own( $again + array( 'house' => array() ) ), 'worked out again, it is there' );
is_same( false, array_key_exists( 'house', ZEST_Screen_Lines::again( array( 'line_items' => $stub( $two ), 'customer' => $morgan ), ALEX ) ), 'and gone with the last price' );
$many  = static function ( int $n ) use ( $two ): array { return array_map( static function ( $i ) use ( $two ) { return array( 'description' => "Widget $i" ) + $two[0]; }, range( 1, $n ) ); };
$again = ZEST_Screen_Lines::again( array( 'line_items' => $many( 205 ), 'customer' => $morgan ), ALEX );
is_same( array( true, 205, 'Widget 205' ), array( $again['ok'], count( $again['estimate']['line_items'] ), end( $again['estimate']['line_items'] )['description'] ), 'more than 200 lines: every one is still there' );
$again = ZEST_Screen_Lines::again( array( 'line_items' => $many( ZEST_Screen_Lines::MOST + 1 ), 'customer' => $morgan ), ALEX );
is_same( false, $again['ok'], 'so many that they are no estimate any more' );
says( $again['error'], array( 'for 2,000 lines at most, and these are 2,001', 'still on this screen' ), 'which is said, and nothing goes' );
house_lines( array( 'leading' => array( array( 'description' => 'Call-out', 'price' => 60, 'quantity' => 1.5 ) ), 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'quantity' => 0.5 ), array( 'text' => 'Cleaning', 'price' => 10, 'quantity' => 2 ) ) ) );
$at = made( array( $two[0] ) );
same_both( array( array( 'Call-out', '', 1.5, 60.0 ), $goods[0], array( 'Delivery', '', 0.5, 45.0 ), array( 'Cleaning', '', 2.0, 10.0 ) ), '1032.50', $at, 'one and a half, and half of something, as the business wrote it' );
is_same( '1032.50', screen( array( $two[0] ) )['total'], 'on the screen as well' );
house_lines( $usual );
house_lines( array( 'trailing' => array( array( 'text' => 'Thank you.' ) ) ) );
$raw = array( 'ok' => true, 'estimate' => array( 'line_items' => $two, 'customer' => $morgan ), 'warnings' => array() );
is_same( json_encode( $raw ), json_encode( ZEST_Tax::preview( ZEST_Screen_Lines::as_made( $raw, ALEX ) ) ), 'a business without a priced line of its own: the answer is the same to the byte' );
house_lines( $usual );
$hidden = array( 'estimate' => array( 'price_hold' => str_repeat( 'a', 32 ), 'line_items' => array( array( 'description' => 'Widget', 'unit_price' => null ) ) ), 'house' => array( array( 'description' => 'Delivery' ) ) );
is_same( $hidden, ZEST_Screen_Lines::as_made( $hidden, ALEX ), 'a reading whose prices were taken off keeps what was worked out with them' );

/* a line at 0.00 that stands there */

house_lines( array() );
$heads = static function ( $l ) { $z = static function ( $name, $words ) { return array( 'type' => 0, 'name' => $name, 'description' => $words, 'qty' => '1', 'unit_cost' => array( 'amount' => '0.00', 'code' => 'USD' ) ); }; return array( $z( 'UPSTAIRS', '' ), $l[0], $z( '', 'as agreed' ), $z( '', '' ), $l[1], $z( 'Gift card', '' ) ); };
$at    = made( $two );
office( $at, $heads );
list( $text, $id ) = change( $at, static function ( $l ) { $l[1]['quantity'] = 4; return $l; } );
says( $text, array( 'quantity 3 to 4', 'and to $1,260.00 after' ), 'headings and gifts at 0.00 that the office typed stop no change' );
is_same( true, '' !== $id && press( $id )['success'], 'nor its press' );
is_same( array( 'UPSTAIRS', 'Widget', '', '', 'Fitting', 'Gift card' ), array_column( lines_of( ZDZ_Test_FB::$ests[ (int) $site->row( $at )['billing_doc_id'] ] ), 0 ), 'and they are all still there' );
list( $text, $id ) = change( $at, static function ( $l ) { $l[0]['description'] = 'UPSTAIRS, LEFT'; return $l; } );
is_same( true, '' !== $id && press( $id )['success'], 'one of them reworded: ' . $text );
foreach ( array(
	'a new one without a price' => static function ( $l ) { $l[] = array( 'description' => 'Hook', 'quantity' => 1 ); return $l; },
	'a price that goes to 0'    => static function ( $l ) { $l[4]['unit_price'] = 0; return $l; },
	'one put for another'       => static function ( $l ) { $l[5]['description'] = 'Fitting'; $l[4]['unit_price'] = 0; return $l; },
) as $what => $does ) {
	list( $text, $id ) = change( $at, $does );
	is_same( '', $id, $what . ' is still asked about' );
	says( $text, array( 'No price yet: ' ), $what );
	says( $text, array( 'UPSTAIRS', 'Gift card' ), 'and the ones that stood there are not named', false );
}
update_option( 'zest_free_lines', 'on' );
list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => array( $two[0], array( 'description' => 'Gift card' ) ) ) ) ) );
says( $text, array( '1 × Gift card at $0.00', 'come to $900.00' ), 'a business that gives things away is not asked for its price' );
is_same( true, isset( $ids[0] ) && press( $ids[0] )['success'], 'and it can be made' );
update_option( 'zest_free_lines', 'off' );

/* what else a card says: tax, a note for the team, another order */

$taxes = static function ( array $rates, string $inside = '' ): void {
	$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => 'USD', 'number_format' => '1,234.56' ), 'tax' => array( 'rates' => $rates, 'prices_include' => $inside ) );
	ZDZ_Business_Profile::flush();
	ZEST_Tax::flush();
};
$taxes( array( array( 'name' => 'VAT', 'percent' => 20, 'usual' => true ), array( 'name' => 'VAT', 'percent' => 5, 'usual' => false ) ) );
list( $text, $ids ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => $two ) ) ) );
says( $text, array( 'The lines come to $960.00.', 'VAT 20% on $960.00 comes on top: $192.00. In all, $1,152.00.' ), 'a new one says the tax that comes on top' );
press( $ids[0] );
is_same( '1152.00', there()['amount']['amount'], 'and it comes to that there' );
$at = $site->newest();
list( $text, $id ) = change( $at, $more );
says( $text, array( 'and to $980.00 after', 'Tax comes on top of that: VAT 20%.' ), 'a change says that it does' );
office( $at, static function ( $l ) { $l[1]['taxAmount1'] = '5'; return $l; } );
list( $text, $id ) = change( $at, static function ( $l ) { unset( $l[1] ); return $l; } );
says( $text, array( 'Tax comes on top of that: VAT 20%.' ), 'only a tax that is still on it' );
$paper = ZEST_Chat_Card::card( array( 'estimate_number' => $site->row( $at )['billing_doc_num'] ) )['card'];
$text  = ZANA_Actions::from_page( ALEX, 3, 'estimate.modify', array( 'estimate_number' => $paper['number'], 'base' => $paper['base'], 'changes' => array( array( 'type' => 'qty', 'line' => 0, 'to' => '2' ) ) ) );
says( $text, array( 'and to $660.00 after', 'Tax comes on top of that: VAT 20%, VAT 5%.' ), 'the boxes under a paper as well' );
$taxes( array( array( 'name' => 'VAT', 'percent' => 20, 'usual' => true ) ), 'yes' );
list( $text ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => $two ) ) ) );
says( $text, array( 'The lines come to $960.00.', 'Includes VAT 20% on $800.00: $160.00.' ), 'prices with the tax inside: a new one says so' );
says( $text, array( 'on top', 'In all' ), 'and nothing comes on top', false );
$bill = $site->row( $at )['billing_doc_id'];
$site->put( $at, array( 'billing_doc_id' => '' ) );   // one that only this app has
list( $text, $id ) = change( $at, $more );
says( $text, array( 'and to $980.00 after', 'Tax is inside these prices: VAT 20%.' ), 'and so does a change' );
$site->put( $at, array( 'billing_doc_id' => $bill ) );
$taxes( array() );
list( $text ) = asks( array( array( 'estimate.create', array( 'customer' => $morgan, 'line_items' => $two ) ) ) );
says( $text, array( 'on top', 'Tax', 'tax' ), 'a business that lists no tax hears nothing of one', false );

$at = made( array( $two[0] + array( 'notes' => 'use the long screws' ), $two[1] ) );
list( $text, $id ) = change( $at, static function ( $l ) { $l[1]['notes'] = 'behind the shelf'; return $l; } );
says( $text, array( 'Line 2 (Fitting), note for the team: behind the shelf' ), 'a note for the team alone is a change, and its card says it' );
says( $text, array( 'long screws' ), 'the note that stood there is no news', false );
is_same( true, '' !== $id && press( $id )['success'], 'it can be pressed' );
is_same( 'behind the shelf', json_decode( (string) $site->row( $at )['items_json'], true )[1]['notes'] ?? '', 'and is kept' );
list( $text, $id ) = change( $at, static function ( $l ) { return array( $l[1], $l[0] ); } );
says( $text, array( 'The lines stand in another order: Fitting; Widget.' ), 'another order alone is a change' );
is_same( true, '' !== $id && press( $id )['success'], 'it can be pressed' );
is_same( array( 'Fitting', 'Widget' ), array_column( both( $at )[0], 0 ), 'and is so there' );
list( $text, $id ) = change( $at, static function ( $l ) { return $l; } );
is_same( '', $id, 'a change that changes nothing has no card' );
says( $text, array( 'Nothing on the estimate would change by that' ), 'and that is said' );

/* the page's own boxes: what was typed is what is written, or nothing is */

house( array( 'increment' => 10, 'mode' => 'ceil' ) );
$at    = estimate();
$paper = ZEST_Chat_Card::card( array( 'estimate_number' => $site->row( $at )['billing_doc_num'] ) )['card'];
is_same( array( array( 2.0, 355.2 ), array( 1.5, 41.25 ), array( 1000.0, 0.125 ) ), array_map( static function ( $l ) { return array( (float) $l['qty'], (float) $l['rate'] ); }, $paper['lines'] ), 'the boxes under a paper hold half pieces, and prices to the cent' );
$box = static function ( array $changes ) use ( $paper ): array {
	$text = ZANA_Actions::from_page( ALEX, 3, 'estimate.modify', array( 'estimate_number' => $paper['number'], 'base' => $paper['base'], 'changes' => $changes ) );
	return array( $text, preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})/', $text, $m ) ? $m[1] : '' );
};
foreach ( array( array( 'rate', '', 'the price must be a number' ), array( 'rate', '12,50', 'the price must be a number. Type it like 1,234.50.' ), array( 'qty', '', 'the quantity must be a number above 0' ), array( 'qty', '0', 'above 0' ), array( 'qty', '2,5', 'above 0. Type it like 1.5.' ) ) as list( $type, $to, $say ) ) {
	list( $text, $id ) = $box( array( array( 'type' => 'qty', 'line' => 2, 'to' => '900' ), array( 'type' => $type, 'line' => 1, 'to' => $to ) ) );
	is_same( '', $id, 'a box that holds "' . $to . '" is not saved, nor is the box beside it' );
	says( $text, array( 'Line 2', $say ), 'and the card says so' );
}
list( $text, $id ) = $box( array( array( 'type' => 'qty', 'line' => 0, 'to' => '2.5' ), array( 'type' => 'rate', 'line' => 1, 'to' => '42.75' ) ) );
says( $text, array( 'quantity 2 to 2.5', 'price $41.25 to $42.75' ), 'half a piece is half a piece' );
$r = press( $id );
is_same( true, $r['success'], 'pressed: ' . $r['message'] );
is_same( array( array( 'Widget', 'white', 2.5, 355.2 ), array( 'Fitting', '', 1.5, 42.75 ), array( 'Screw', '', 1000.0, 0.125 ) ), lines_of( there() ), 'and it is written as it was typed' );

/* 3. deleted; two of them in one action */

$num = (string) $site->row( $at )['billing_doc_num'];
$key = (int) $site->row( $at )['billing_doc_id'];
$two = estimate();
$no2 = (string) $site->row( $two )['billing_doc_num'];
$same = static function ( $lines ) { $lines[0]['quantity'] = 9; return $lines; };
list( $text, $id ) = change( $at, $same, array( 'estimate_id' => $two ) );
is_same( '', $id, 'a number beside the id of another estimate has no card' );
says( $text, array( 'got mixed up', '#' . $num ), 'and that is said' );
list( , $id ) = change( $at, $same, array( 'estimate_id' => '#' . $key ) );
is_same( true, '' !== $id, 'beside its own id in the billing system it has' );
list( , $id ) = change( $at, $same, array( 'estimate_number' => 'Estimate #' . $num ) );
is_same( true, '' !== $id, 'and so has "Estimate #' . $num . '"' );
list( $text, $id ) = change( $at, $same, array( 'estimate_number' => $num . ' and ' . $no2 ) );
is_same( '', $id, 'a change to two at once is asked about' );
says( $text, array( '#' . $num . ', #' . $no2 ), 'by both numbers' );
foreach ( array( array( 1, 'was deleted' ), array( 2, 'is archived' ) ) as list( $vis, $word ) ) {
	ZDZ_Test_FB::$ests[ $key ]['vis_state'] = $vis;
	$site->put( $at, array( 'customer_email' => 'morgan@example.com' ) );
	list( $text, $id ) = change( $at, $same );
	is_same( '', $id, 'no change of one that ' . $word );
	says( $text, array( '#' . $num . ' ' . $word ), 'and it says so' );
	foreach ( array( array( 'estimate.send', array( 'estimate_number' => $num ) ), array( 'estimate.attach_email', array( 'estimate_number' => $num, 'email' => 'robin@example.com' ) ) ) as $do ) {
		list( $text, $ids ) = asks( array( $do ) );
		is_same( array(), $ids, $do[0] . ': no card' );
		says( $text, array( '#' . $num . ' ' . $word ), $do[0] );
	}
	is_same( true, false !== strpos( (string) ( ZEST_Chat_Card::card( array( 'estimate_number' => $num ) )['card']['note'] ?? '' ), $word ), 'nor a button under its paper: that says it too' );
}
ZDZ_Test_FB::$ests[ $key ]['vis_state'] = 0;
list( $text, $ids ) = asks( array( array( 'estimate.attach_email', array( 'number' => $num, 'email' => 'robin@example.com.' ) ) ) );
is_same( 1, count( $ids ), 'an address for one that is there has its card' );
says( $text, array( 'estimate #' . $num . ' for Morgan Example', "Email: robin@example.com\n" ), 'with the address as it will be written' );

/* 4. two to send */

$site->put( $two, array( 'customer_email' => 'morgan@example.com' ) );
$send = static function ( $n ) { return array( 'estimate.send', array( 'estimate_number' => $n ) ); };
$next = 'After this one, ask me for #' . $no2;
foreach ( array(
	'two numbers in one action'               => array( array( $send( $num . ' and ' . $no2 ) ), 'please', 1, true ),
	'the other stands only in the question'   => array( array( $send( $num ) ), "send $num and $no2", 1, true ),
	'with the word in front'                  => array( array( $send( $num ) ), "Email estimates #$num, #$no2 to them please", 1, true ),
	'each has its own card'                   => array( array( $send( $num ), $send( $no2 ) ), "send $num and $no2", 2, false ),
	'one that is not to go'                   => array( array( $send( $num ) ), "send $num, not $no2", 1, false ),
	'nothing of sending in the question'      => array( array( $send( $num ) ), "what is on $no2?", 1, false ),
	'one alone'                               => array( array( $send( $num ) ), "send $num", 1, false ),
	'a number that is none of this person\'s' => array( array( $send( $num . ' and 88888' ) ), 'send it', 1, false ),
) as $what => list( $do, $question, $cards, $named ) ) {
	list( $text, $ids ) = asks( $do, $question );
	is_same( $cards, count( $ids ), 'to send, ' . $what );
	is_same( $named, false !== strpos( $text, $next ), 'to send, ' . $what . ': is the other named?' );
	is_same( false, strpos( $text, '88888' ), 'and nothing of a number that is not theirs' );
}

/* 5. random actions */

$many = max( 0, (int) ( $argv[1] ?? 1500 ) );
mt_srand( (int) ( $argv[2] ?? 7 ) );
$any  = static function ( array $of ) { return $of[ mt_rand( 0, count( $of ) - 1 ) ]; };
$num_as = static function ( float $n ) use ( $any ) {   // a number as a model may write it
	$t = number_format( abs( $n ), 2, '.', ',' );
	$m = $n < 0 ? '-' : '';
	return $any( array( $n, $n, $n, $n, $n, $n, $n, $n, (string) $n, (string) $n, $m . '$' . $t, $m . '$' . $t, $m . '$' . $t, '$' . $m . $t, $m . $t, $m . $t, $n < 0 ? "($t)" : "$t USD", $m . str_replace( ',', '', $t ), $m . strtr( $t, array( ',' => '.', '.' => ',' ) ), $m . strtr( $t, array( ',' => ' ', '.' => ',' ) ), $m . $t . ' each', array( 'amount' => $m . str_replace( ',', '', $t ), 'code' => 'USD' ), 'about ' . $t, '', null, 'call', true, $m . $t . '0' ) );
};
$qty_as = static function () use ( $any ) { return $any( array( 1, 2, 3, 2.5, 0.5, 12, 1000, 1, 2, 3, 4, 5, 6, 7, 8, '1', '2.5', '2,5', '1,000', '1.000', '2 1/2', '1/2', "2\u{00BD}", '3 pcs', 'x4', 'three', 'a few', '', null, 0, -1, '-2', '2 widgets', '7 dozen', false, array( 2 ) ) ); };
$line   = static function () use ( $any, $num_as, $qty_as ) {
	$l = array( $any( array( 'description', 'description', 'name', 'item', 'title', 'Description' ) ) => $any( array( 'Widget', 'Fitting', 'Shelf', 'Lamp', 'Screw', 'Discount', 'Table', 'Bench', 'Chair', 'Rug', '', 5 ) ) );
	if ( mt_rand( 0, 9 ) ) { $l[ $any( array( 'unit_price', 'unit_price', 'unit_price', 'unit_price', 'unit_price', 'unit_price', 'price', 'price', 'rate', 'Unit Price', 'unitCost', 'amount', 'total' ) ) ] = $num_as( $any( array( 1250.0, 355.2, 99.99, -50.0, 0.0, 12.5, 1234567.89, 61.0, 1000.0, 75.0, 80.5, 110.0 ) ) ); }
	if ( mt_rand( 0, 3 ) ) { $l[ $any( array( 'quantity', 'quantity', 'quantity', 'qty', 'Qty', 'units', 'pieces' ) ) ] = $qty_as(); }
	if ( ! mt_rand( 0, 3 ) ) { $l[ $any( array( 'sub_description', 'description', 'notes', 'dimensions', 'size' ) ) ] = $any( array( 'white', '24 x 36', 'for the hall' ) ); }
	if ( ! mt_rand( 0, 14 ) ) { $l[ $any( array( 'line_total', 'discount', 'discount_percent', 'price', 'cost', 'is_discount', 'kind', 'tax_amount', 'item_id', 'fee' ) ) ] = $any( array( 10, '10%', true, 100, 'discount', 0, 'x' ) ); }
	return ! mt_rand( 0, 30 ) ? 'Delivery' : $l;
};
/** The sum a card says, and what stands under it. */
$sum  = static function ( string $text, string $rx ): string { return 1 === preg_match( $rx, $text, $m ) ? $m[1] : '?'; };
$live = static function ( array $b, array $rates ): void {   // where the business is, how it writes a number, and what taxes it charges
	$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => $b[0] ) ), 'locale' => array( 'currency' => $b[1], 'number_format' => $b[2], 'currency_sign' => '' ), 'tax' => array( 'rates' => $rates, 'prices_include' => '' ) );
	ZDZ_Business_Profile::flush();
	ZEST_Tax::flush();
};
$lists = array( array( array( 'name' => 'VAT', 'percent' => 19, 'usual' => true ), array( 'name' => 'VAT', 'percent' => 7, 'usual' => false ) ), array( array( 'name' => 'Sales Tax', 'percent' => 7.75, 'usual' => true ) ), array( array( 'name' => 'GST', 'percent' => 5, 'usual' => true ), array( 'name' => 'PST', 'percent' => 7, 'usual' => true ) ) );
$papers = array( $usual, $usual, array( 'leading' => array( array( 'description' => 'Call-out', 'price' => 45.5, 'quantity' => 1.5 ) ), 'trailing' => array( array( 'text' => 'Thank you.', 'only_if' => 'has_priced_line' ) ) ), array( 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'normalize_variants' => array( '^deliver' ) ) ) ) );
$put  = array( 'new' => 0, 'changed' => 0, 'given first prices' => 0, 'with a house line and taxes' => 0 );
$ran  = 0;
$bare = false;
$bad  = array();
for ( $n = 0; $n < $many && count( $bad ) < 5; $n++ ) {
	$new = 1 === mt_rand( 0, 1 );
	$full = 0 === $n % 3;
	$live( $any( array( array( 'US', 'USD', '1,234.56' ), array( 'US', 'USD', '1,234.56' ), array( 'DE', 'EUR', '1.234,56' ), array( 'FR', 'EUR', '1 234,56' ), array( 'CH', 'CHF', "1'234.56" ), $new ? array( 'JP', 'JPY', '1,234.56' ) : array( 'GB', 'GBP', '1,234.56' ) ) ), $full ? $any( $lists ) : array() );
	house( $any( array( array(), array( 'increment' => 10, 'mode' => 'ceil' ), array( 'increment' => 5, 'mode' => 'round' ), array( 'increment' => 0.1, 'mode' => 'floor' ), array( 'increment' => 0.05, 'mode' => 'ceil', 'applies_to' => 'all' ) ) ) );
	if ( $full ) { house_lines( $any( $papers ), $GLOBALS['zdz_test_options']['zdz_document_conventions'] ); }
	$lines = array();
	for ( $i = mt_rand( 1, 4 ); $i > 0; $i-- ) { $lines[] = $line(); }
	if ( $new ) {
		if ( count( ZDZ_Test_FB::$ests ) > 40 ) { ZDZ_Test_FB::reset(); }
		$args               = array( 'customer' => $morgan, $any( array( 'line_items', 'line_items', 'items' ) ) => $any( array( $lines, $lines, $lines, $lines, json_encode( $lines ), $lines[0] ) ) );
		list( $text, $ids ) = asks( array( array( 'estimate.create', $args ) ) );
		$said               = $sum( $text, '/The lines come to (.+?)\.\n/' );
		$kind               = 'new';
	} else {
		if ( empty( $at ) || ! mt_rand( 0, 5 ) || ! isset( ZDZ_Test_FB::$ests[ (int) ( $site->row( $at )['billing_doc_id'] ?? 0 ) ] ) ) {
			$round = $GLOBALS['zdz_test_options']['zdz_document_conventions'];
			$at    = estimate( mt_rand( 0, 2 ) ? array( 'estimate' => $round['estimate'] ?? array() ) : array() );
			$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $round;
			ZDZ_Doc_Conventions::flush();
		}
		$bare = $full && ! mt_rand( 0, 2 );
		if ( $bare ) {   // one that waits for its prices; now it gets them, or some, or none
			$at = made( array_map( static function ( $n ) { return array( 'description' => $n, 'quantity' => 2, 'unit_price' => 0 ); }, array( 'Widget', 'Fitting' ) ) );
		}
		$args = array( 'the model answered' => null );
		list( $text, $id ) = change( $at, static function ( $was ) use ( $lines, $bare, &$args ) {
			$out = mt_rand( 0, 3 ) ? array_merge( $was, $lines ) : $lines;
			foreach ( $bare ? $out : array() as $k => $l ) {
				if ( is_array( $l ) && in_array( $l['description'] ?? '', array( 'Widget', 'Fitting' ), true ) ) { $out[ $k ]['unit_price'] = 61.5; }
			}
			$at  = mt_rand( 0, count( $out ) - 1 );
			switch ( mt_rand( 0, 7 ) ) {   // a line gets another name, comes first, or goes
				case 0:
					$out[ $at ] = is_array( $out[ $at ] ) && isset( $out[ $at ]['description'] ) ? array( 'description' => $out[ $at ]['description'] . ', large' ) + $out[ $at ] : $out[ $at ];
					break;
				case 1:
					$out = array_merge( array( $out[ $at ] ), array_values( array_diff_key( $out, array( $at => 1 ) ) ) );
					break;
				case 2:
					$out = array_values( array_diff_key( $out, array( $at => 1 ) ) );
					break;
			}
			foreach ( $out as $k => $l ) {   // it leaves something out here and there
				if ( is_array( $l ) && $l && ! mt_rand( 0, 11 ) ) { unset( $out[ $k ][ array_rand( $l ) ] ); }
			}
			$args = $out;
			return $out;
		} );
		$ids  = '' !== $id ? array( $id ) : array();
		$said = $sum( $text, '/ now, and to (.+?) after it/' );
		$kind = 'changed';
	}
	if ( ! $ids ) {
		if ( '' === trim( $text ) ) { $bad[] = array( 'no card, and not a word', $args ); }
		continue;
	}
	$put[ $kind ]++;
	$put['given first prices'] += 'changed' === $kind && $bare ? 1 : 0;
	$put['with a house line and taxes'] += $full ? 1 : 0;
	$r     = press( $ids[0] );
	if ( ! $r['success'] ) {
		$bad[] = array( 'its press failed: ' . $r['message'], $args, $text );
		continue;
	}
	$ran++;
	$e    = 'new' === $kind ? there() : ZDZ_Test_FB::$ests[ (int) $site->row( $at )['billing_doc_id'] ];
	$made = 0.0;
	foreach ( lines_of( $e ) as list( $name, $sub, $q, $p ) ) {
		$made += ZEST_Doc_Renderer::line_amount( $p, $q );   // as the paper adds up: a currency without cents has none on a line either
		$words = rtrim( rtrim( number_format( $q, 4, '.', '' ), '0' ), '.' ) . ' × ' . $name . ( '' !== $sub ? ', ' . $sub : '' );
		$price = ZEST_Line_Edits::money( $p );
		if ( 'new' === $kind && 0.0 === $p && in_array( rtrim( $name, '.' ), explode( '; ', $sum( $text, '/Also on it, as always: (.+?)\.\n/' ) ), true ) ) {
			continue;
		}
		if ( 'new' === $kind && 1 !== preg_match( '/^- ' . preg_quote( $words, '/' ) . '(?:, [^\n]*)? at ' . preg_quote( $price, '/' ) . '$/m', $text ) ) {
			$bad[] = array( 'the card does not say "' . $words . ' at ' . $price . '"', $args, $text );
		}
	}
	if ( $said !== ZEST_Line_Edits::money( $made ) ) {
		$bad[] = array( "the card says $said, and there it comes to " . ZEST_Line_Edits::money( $made ), $args, $text, lines_of( $e ) );
	}
	$row  = $site->row( 'new' === $kind ? $site->newest() : $at );
	$here = array_map( static function ( $l ) { return array( (string) $l['description'], (float) $l['quantity'], (float) $l['unit_price'] ); }, json_decode( (string) $row['items_json'], true ) );
	$mine = array_map( static function ( $l, $h ) { return array( '' !== $l[0] || '' === ( $h[0] ?? '' ) ? $l[0] : $l[1], $l[2], $l[3] ); }, lines_of( $e ), array_pad( $here, count( $e['lines'] ), array() ) );   // (a line without a name has its words as one here)
	if ( $mine !== $here ) {
		$bad[] = array( 'this app\'s own copy has other lines', $args, $text, $here, lines_of( $e ) );
	}
	if ( abs( ZEST_Doc_Renderer::row_total( $row ) - (float) $e['amount']['amount'] ) > 0.001 ) {
		$bad[] = array( 'this app\'s own copy says another total than ' . $e['amount']['amount'] . ': ' . ZEST_Doc_Renderer::row_total( $row ), $args, $text, $row['items_json'], $e['lines'] );
	}
	$taxed = ZEST_Tax::names_on( $e['lines'] )[0];
	$words = 'new' === $kind ? $sum( $text, '/ In all, (.+?)\.\n/' ) : $sum( $text, '/Tax comes on top of that: (.+?)\.\n/' );
	$want  = 'new' === $kind ? ZEST_Line_Edits::money( $e['amount']['amount'] ) : implode( ', ', $taxed );
	if ( ( ( 'new' === $kind ? abs( (float) $e['amount']['amount'] - $made ) > 0.001 : (bool) $taxed ) ? $want : '?' ) !== $words ) {
		$bad[] = array( "the card says \"$words\" of the tax, and there it is \"$want\"", $args, $text, $e['lines'] );
	}
}
is_same( array(), $bad, "random actions ($many)" );

/* 6. random screens */

$screens = 0;
$bad     = array();
for ( $n = 0; $n < intdiv( $many, 5 ) && count( $bad ) < 5; $n++ ) {
	$land = $any( array( array( 'US', 'USD', '1,234.56' ), array( 'DE', 'EUR', '1.234,56' ), array( 'JP', 'JPY', '1,234.56' ), array( 'VN', 'VND', '1.234,56' ), array( 'CO', 'COP', '1.234,56' ) ) );
	$by   = in_array( $land[1], array( 'VND', 'COP' ), true ) ? 10000000 : 1;   // where a unit of money is small, a machine is a sum of ten digits
	$live( $land, mt_rand( 0, 3 ) ? $any( $lists ) : array() );
	house( $any( array( array(), array( 'increment' => 10, 'mode' => 'ceil' ), array( 'increment' => 0.05, 'mode' => 'round' ) ) ) );
	if ( mt_rand( 0, 5 ) ) { house_lines( $any( $papers ), $GLOBALS['zdz_test_options']['zdz_document_conventions'] ); }
	if ( count( ZDZ_Test_FB::$ests ) > 40 ) { ZDZ_Test_FB::reset(); }
	$lines = array();
	for ( $i = mt_rand( 1, 5 ); $i > 0; $i-- ) { $lines[] = array( 'description' => $any( array( 'Widget', 'Fitting', 'Shelf', 'Delivery', 'Thank you.', 'Call-out' ) ), 'sub_description' => $any( array( '', 'oak' ) ), 'quantity' => $any( array( 1, 2, 2.5, 0.5, 12 ) ), 'unit_price' => $by * $any( array( 100, 1250, 75, 61, 45, 33 ) ) ); }
	if ( ! mt_rand( 0, 3 ) ) { $lines[] = array( 'description' => 'Discount', 'sub_description' => '', 'quantity' => 1, 'unit_price' => -20 * $by ); }
	$over = ! mt_rand( 0, 3 );
	$on   = $over || mt_rand( 0, 1 ) ? made( array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => $over ? 700 : 0 ) ) ) : 0;   // in place of the lines of one with prices, on one that waits for prices, or a new one
	$shot = screen( $lines, $on );
	$mine = $on > 0 ? ZEST_Put_Lines::put( $site->row( $on ), array( 'line_items' => $shot['lines'], 'customer' => array() ), ALEX, $over ) : ZEST_Dashboard::create_core( array( 'customer' => $morgan, 'customer_name' => $morgan['name'], 'customer_email' => $morgan['email'], 'line_items' => $shot['lines'] ), ALEX );
	if ( empty( $mine['ok'] ) ) {
		if ( (float) $shot['total'] <= 0 && $on > 0 && false !== strpos( (string) ( $mine['message'] ?? '' ), 'Nothing was written' ) ) { continue; }   // money off alone: an estimate that stands is not written over with that
		$bad[] = array( $mine, $lines );
		continue;
	}
	$screens++;
	list( $billed, $kept, $sum1, $sum2 ) = both( $on > 0 ? $on : $site->newest() );
	$sold = static function ( array $all ): array { $all = array_values( array_filter( $all, static function ( $l ) { return 0.0 !== $l[2]; } ) ); sort( $all ); return $all; };
	$seen = $sold( array_map( static function ( $l ) { return array( $l['description'], (float) $l['quantity'], (float) $l['unit_price'] ); }, array_merge( $shot['lines'], $shot['house'] ) ) );
	$flat = static function ( array $all ): array { return array_map( static function ( $l ) { return array( $l[0], $l[2], $l[3] ); }, $all ); };
	if ( $seen !== $sold( $flat( $billed ) ) || $flat( $billed ) !== $flat( $kept ) || $shot['total'] !== $sum1 || $sum1 !== $sum2 ) {
		$bad[] = array( $on > 0 ? 'put on' : 'new', $shot, $billed, $kept, $sum1, $sum2 );
	}
}
is_same( array(), $bad, "random screens ($screens)" );
if ( $many >= 1000 ) {
	is_same( array( true, true, true ), array( $put['new'] > $many / 30, $put['changed'] > $many / 30, $put['with a house line and taxes'] > $many / 30 ), 'enough of them were put up: ' . json_encode( $put ) );
}

$log = (string) file_get_contents( $zdz_log );
unlink( $zdz_log );
is_same( 0, preg_match_all( '/PHP (?:Warning|Notice|Fatal|Deprecated)/', $log ), 'nothing was complained about: ' . substr( $log, 0, 1500 ) );
is_same( false, stripos( $log, 'morgan' ), 'and no name is in the log' );
echo $failed ? implode( "\n", $failed ) . "\n" . count( $failed ) . " of $checks checks failed\n" : "test-chat-estimate-billing: $checks checks passed; $many random actions, " . $put['new'] . ' new estimates and ' . $put['changed'] . " changes put up, $ran of them pressed, " . $put['with a house line and taxes'] . ' with a priced line of the business and its taxes, ' . $put['given first prices'] . " given their first prices; $screens screens saved\n";
exit( $failed ? 1 : 0 );
