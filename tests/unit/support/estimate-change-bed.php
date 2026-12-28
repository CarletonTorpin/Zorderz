<?php
/**
 * What the tests of a change to an estimate stand on: the app's own classes and the platform's own FreshBooks client down to
 * the HTTP request, FreshBooks kept in memory (estimate-billing-world.php), a model that answers what the test says, and
 * short names for making an estimate and changing it by hand, in words, and in the chat. Nothing leaves this process.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

require __DIR__ . '/estimate-billing-world.php';
require __DIR__ . '/../../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'bill' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );
class_alias( 'stdClass', 'PHPUnit\Framework\TestCase' );   // the shared set-up is written as a test's
require __DIR__ . '/estimate-book-stubs.php';
require __DIR__ . '/desk-lead-stubs.php';
$zdz_root = dirname( __DIR__, 3 );
$zdz_est  = $zdz_root . '/zorderz-apps/apps/estimate/includes/';
foreach ( array( 'core-freshbooks', 'doc-guard', 'doc-preservation' ) as $zdz_f ) {
	require_once $zdz_root . '/zorderz/inc/class-zdz-' . $zdz_f . '.php';
}
foreach ( array( 'interface-zest-ai-provider', 'interface-zest-desk-billing', 'class-zest-desk-billing-freshbooks', 'class-zest-poe-client', 'class-zest-router-client', 'class-zest-engine', 'class-zest-followup-ajax', 'class-zest-rows-note', 'class-zest-dashboard', 'class-zest-approve', 'class-zest-put-lines', 'class-zest-lists', 'class-zest-doc-reader', 'class-zest-zana-bridge', 'class-zest-tax' ) as $zdz_f ) {
	require_once $zdz_est . $zdz_f . '.php';
}

/** The model that works out a change: what the test says it answers. */
final class ZDZ_Test_Change_Model implements ZEST_AI_Provider {
	/** @var callable the lines it is shown => the lines it answers */
	public static $does;
	public function is_configured(): bool { return true; }
	public function complete( array $messages, array $opts = array() ): array {
		return array( 'ok' => true, 'text' => json_encode( array( 'line_items' => call_user_func( self::$does, json_decode( $messages[1]['content'], true )['existing_line_items'] ) ) ), 'error' => '' );
	}
	public function parse_json( string $text ) { return json_decode( $text, true ); }
}

/** Who was told what. */
final class ZDZ_Alert_Router {
	/** @var array[] [ user, words ] */
	public static $sent = array();
	public static function send( $type, $uid, $title, $message, $args = array() ) { self::$sent[] = array( (int) $uid, $title . '. ' . $message ); return true; }
}

/* ── the checks ───────────────────────────────────────────────────────────── */

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want, JSON_UNESCAPED_UNICODE ) . "\n     got      " . json_encode( $got, JSON_UNESCAPED_UNICODE );
	}
}
function has( string $needle, string $hay, string $what, bool $want = true ): void { is_same( $want, false !== strpos( $hay, $needle ), $what . ' [' . $needle . ']' . ( $want ? ' in "' . $hay . '"' : '' ) ); }
function all_checked(): void {
	@unlink( $GLOBALS['zdz_log'] );
	if ( $GLOBALS['failed'] ) {
		echo count( $GLOBALS['failed'] ) . ' of ' . $GLOBALS['checks'] . " checks failed\n - " . implode( "\n - ", $GLOBALS['failed'] ) . "\n";
		exit( 1 );
	}
	echo 'OK (' . $GLOBALS['checks'] . " checks)\n";
}

/* ── the site ─────────────────────────────────────────────────────────────── */

$site = new class() extends ZDZ_Test_DeskOld_LeadCase {
	public function start(): void {
		$this->setUp();
		$this->catalog( array( 'sample-widget' => 'Widget' ) );
		$this->db->table( ( new ReflectionMethod( ZDZ_Test_DeskOld_Case::class, 'create_of' ) )->getClosure()( 'zorderz-apps/apps/estimate/includes/class-zest-db.php', '{$changes}', 'wp_zest_line_changes' ) );
	}
	public function db(): ZDZ_Test_DeskOld_DB { return $this->db; }
	public function row( int $id ): array { return (array) $this->db->one( 'wp_zest_estimates', 'id', $id ); }
};
$site->start();
const ALEX = 81;   // sales, AA
const CASEY = 85;  // the administrator tier
$zdz_engine = new ReflectionProperty( 'ZEST_Dashboard', 'engine' );
$zdz_engine->setAccessible( true );
$zdz_engine->setValue( null, new ZEST_Estimate_Engine( new ZDZ_Test_Change_Model() ) );
$GLOBALS['zdz_test_current_user'] = ALEX;

/** The business: the taxes it lists ([ name, percent, usual ]) and its house style. */
function business( array $rates = array(), array $style = array() ): void {
	update_option( ZDZ_Business_Profile::OPTION, array(
		'contact' => array( 'address' => array( 'country' => 'US', 'state' => 'CA' ) ),
		'locale'  => array( 'currency' => 'USD', 'number_format' => '1,234.56', 'currency_sign' => '' ),
		'tax'     => array( 'rates' => array_map( static function ( $r ) { return array( 'name' => $r[0], 'percent' => $r[1], 'usual' => $r[2] ); }, $rates ), 'prices_include' => '' ),
	) );
	$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $style;
	ZDZ_Business_Profile::flush();
	ZEST_Tax::flush();
	ZDZ_Doc_Conventions::flush();
}

/** A line of the app's. */
function li( string $name, string $words, $qty, $price, array $more = array() ): array { return array( 'description' => $name, 'sub_description' => $words, 'quantity' => $qty, 'unit_price' => $price ) + $more; }

/** The same as the billing system has it, with the percent of its tax. */
function there( string $name, string $words, $qty, float $price, string $tax = '' ): array {
	return array( 'type' => 0, 'name' => $name, 'description' => $words, 'qty' => (string) $qty, 'unit_cost' => array( 'amount' => number_format( $price, 2, '.', '' ), 'code' => 'USD' ) ) + ( '' !== $tax ? array( 'taxName1' => 'VAT', 'taxAmount1' => $tax ) : array() );
}

function make( array $lines = array(), array $over = array() ): array {
	return ZEST_Dashboard::create_core( $over + array(
		'customer'       => array( 'first_name' => 'Morgan', 'last_name' => 'Example', 'email' => 'morgan@example.com', 'phone' => '555-555-0101', 'street' => '1 First Street', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ),
		'customer_email' => 'morgan@example.com',
		'customer_name'  => 'Morgan Example',
		'line_items'     => $lines ? $lines : array( li( 'Widget', 'white', 3, 300 ), li( 'Fitting', '', 1.5, 40 ) ),
		'notes'          => 'Thank you.',
		'reference'      => 'LAMP-7',
	), ALEX );
}

/** One the office has worked on: these lines stand there now. */
function office( array $r, array $lines ): array {
	$e          = &ZDZ_Test_FB::$ests[ (int) $r['id'] ];
	$e['lines'] = $lines;
	return $r;
}

function row( array $r ): array { return $GLOBALS['site']->row( (int) $r['row_id'] ); }
function items( array $r ): array { return (array) json_decode( row( $r )['items_json'], true ); }

/** The lines there: "Widget, white: 3 x 300.00 VAT 20". */
function lines_there( array $r ): array {
	return array_map( static function ( $l ) { return trim( $l['name'] . ( '' !== $l['description'] ? ', ' . $l['description'] : '' ) . ': ' . $l['qty'] . ' x ' . $l['unit_cost']['amount'] . ' ' . trim( ( $l['taxName1'] ?? '' ) . ' ' . ( $l['taxAmount1'] ?? '' ) ) ); }, ZDZ_Test_FB::$ests[ (int) row( $r )['billing_doc_id'] ]['lines'] );
}

/** What it comes to there, and here. */
function totals( array $r ): array {
	$t = 0.0;
	foreach ( ZDZ_Test_FB::$ests[ (int) row( $r )['billing_doc_id'] ]['lines'] as $l ) {
		$t += (float) $l['qty'] * (float) $l['unit_cost']['amount'] * ( 1 + (float) ( $l['taxAmount1'] ?? 0 ) / 100 );
	}
	return array( round( $t, 2 ), ZEST_Doc_Renderer::row_total( row( $r ) ) );
}

/** The first step of a change in words, up to its card. */
function card( array $r, callable $does, string $words = 'change it' ): array {
	ZDZ_Test_Change_Model::$does = $does;
	return ZEST_Dashboard::compute_update_preview( array( 'estimate_number' => $r['number'], 'estimate_id' => (int) $r['row_id'], 'instruction' => $words, 'image_urls' => array(), 'confirm_hash' => '', 'doc' => null ), ALEX );
}

/** Confirm on that card. */
function confirm( array $r, array $card ): array {
	return ZEST_Dashboard::commit_update( array( 'estimate_number' => $r['number'], 'estimate_id' => (int) $r['row_id'], 'instruction' => '', 'image_urls' => array(), 'confirm_hash' => $card['confirm_hash'], 'doc' => json_decode( json_encode( $card['preview'] ), true ) ), ALEX );
}

function in_words( array $r, callable $does ): array {
	$card = card( $r, $does );
	return empty( $card['ok'] ) ? $card : confirm( $r, $card );
}

/** What "Edit lines" would send for these changes now. */
function by_hand( array $r, array $changes, string $batch = '', string $base = '', int $uid = ALEX ): array {
	$id   = (string) row( $r )['billing_doc_id'];
	$doc  = ZDZ_Test_FB::$ests[ (int) $id ];
	$base = '' !== $base ? $base : ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] );
	return ZEST_Billing_View::save( 'estimate', $id, $base, '' !== $batch ? $batch : bin2hex( random_bytes( 20 ) ), '', $changes, $uid, array(), true );
}

/** The same on an estimate that only this app has. */
function by_hand_here( array $r, array $changes ): void {
	$row = row( $r );
	$doc = ZEST_Salesperson::doc_from_row( $row );
	$res = ZEST_Line_Edits::apply( ZEST_Line_Edits::lines_from_doc( $doc ), $changes, array( 'text' => true, 'qty' => true, 'price' => true, 'add_remove' => true ) );
	if ( ! empty( $res['ok'] ) ) {
		ZEST_Line_Edits::store_here( $row, $doc, $res, array(), ALEX );
	}
}
business();
