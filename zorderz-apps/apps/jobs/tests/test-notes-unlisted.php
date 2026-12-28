<?php
/**
 * Which Project a reminder names while the hourly passes have not listed them all: right after an update or an import,
 * on a site with thousands of Projects as well.
 *
 * @package Zorderz\Jobs
 */

function remove_accents( $s ) { return strtr( (string) $s, array( "\u{e9}" => 'e', "\u{c9}" => 'E' ) ); }

require __DIR__ . '/photos-kit.php';

$GLOBALS['tz'] = 'UTC';
ZJOB_Notes_Anchor::init();
$find = static function ( int $uid, string $words, string $how = '' ): ?array {
	flush_all();
	$r = apply_filters( 'zdz_notes_find_projects', null, $uid, $words, $how );
	return null === $r ? null : array_map( static function ( $c ) { return array( $c['id'], $c['sure'] ); }, $r );
};
$rows = static function ( string $table ) use ( $wpdb ): int { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $table ); };

list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1042', 'billing_invoice_num' => 'INV-7001' ) );
list( , $B )    = quote( JORDAN, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1043', 'customer_org' => 'Example Co' ) );
list( $eC, $C ) = quote( ALEX, 'Blake Placeholder', '9 Far Rd', array( 'doc_number' => '2026/0014' ) );
job( $eA, ALEX, SAM, 'Casey Exampleton', '1 Sample Ln, Springfield, NY 10001' );
job( $eC, ALEX, SAM, "Ren\u{e9} O'Placeholder", '40 Kingfisher Rd, Northtown, NY 10002' );  // the job's own customer comes before the estimate's
$D = Zjob_Project::ensure( array( 'origin_system' => 'shop', 'origin_id' => 'x-1', 'created_by' => ALEX, 'customer' => array( 'name' => 'Morgan Sampleby', 'address' => '7 Example Way, Sampletown' ) ) );
list( , $T )    = quote( ALEX, 'Test Sampleton', '8 Far Rd', array( 'doc_number' => '1099' ) );

section( 'Nothing is listed yet' );
same( 0, $rows( 'wp_zjob_project_places' ), 'the hourly pass has not run' );
same( array( array( $A, true ) ), $find( SAM, 'Exampleton' ), 'a name: found, and sure' );
same( array( array( $A, true ) ), $find( SAM, 'casey exampleton' ), '... whole, in small letters' );
same( array( array( $C, true ) ), $find( SAM, "o'placeholder" ), 'the name on the job' );
same( array(), $find( SAM, 'blake' ), '... and not the one on its estimate' );
same( array( array( $C, false ) ), $find( SAM, 'rene' ), 'without its accent, as the database compares it' );
same( array( array( $D, true ) ), $find( ALEX, 'Sampleby' ), 'one with neither a job nor an estimate' );
same( array( array( $C, true ) ), $find( ALEX, 'kingfisher rd' ), 'a street' );
$wpdb->update( 'wp_zdz_work_items', array( 'human_code' => 'PRJ-2026-0042' ), array( 'id' => $A ) );
same( array( array( $A, true ) ), $find( SAM, 'prj-2026-0042' ), 'a code' );
same( array(), $find( SAM, 'Sampleford' ), 'one that is not theirs is not found' );
same( array(), $find( SAM, 'Nobody' ), 'and nobody is nobody: every Project was looked at' );
same( array(), $find( SAM, 'exa%ton' ), 'a wildcard is a letter like any other' );
same( array(), $find( ALEX, 'Sampleton' ), 'a test is nobody\'s job' );
same( array(), $find( VIEWER, 'Exampleton' ), 'and Privacy View finds none' );
same( array( array( $A, false ) ), $find( SAM, 'exampleton wants the paint in white', 'said' ), 'in a sentence' );
same( array( array( $C, false ) ), $find( SAM, 'the slab at Kingfisher is wet', 'said' ), 'by its street' );
same( array(), $find( ALEX, 'sampleton wants the paint in white', 'said' ), 'no test there either' );
same( 0, $rows( 'wp_zjob_project_places' ), 'looking writes nothing' );
ZJOB_Project_Locate::refresh( $B );
$both = ZJOB_Project_Locate::search( 'sample ln' );
$want = array( $A, $B );
sort( $both );
sort( $want );
same( $want, $both, 'the search gives those with a row and those without' );
$wpdb->query( 'DELETE FROM wp_zjob_project_places' );

section( 'By its number' );
$wpdb->query( 'DELETE FROM wp_zjob_project_stage' );
$many = array();
for ( $i = 0; $i < ZJOB_Part_Stage::PLACE + 5; $i++ ) { // newer ones, more than one look sorts
	$many[] = quote( JORDAN, 'Devin Sampleton', ( 500 + $i ) . ' Example Way', array( 'doc_number' => (string) ( 30000 + $i ), 'created_at' => '2026-11-01 09:00:00' ) )[1];
}
same( array( array( $A, true ) ), $find( SAM, '1042', 'estimate' ), 'an estimate the board has not sorted yet' );
$wpdb->query( 'DELETE FROM wp_zjob_project_stage' );
same( array( array( $C, true ) ), $find( SAM, '2026/0014', 'number' ), 'a number with a year' );
$wpdb->query( 'DELETE FROM wp_zjob_project_stage' );
same( null, $find( SAM, '7001', 'invoice' ), 'an invoice says nothing to somebody who does not see billing' );
same( array( array( $A, true ) ), $find( MORGAN, '7001', 'invoice' ), 'and something to who does' );
$wpdb->query( 'DELETE FROM wp_zjob_project_stage' );
same( array(), $find( SAM, '1043', 'number' ), 'one that is not theirs is not found' );
same( array(), $find( SAM, '9999', 'number' ), 'no such number' );

section( 'More than one look reads' );
$wpdb->query( 'DELETE FROM wp_zjob_project_stage' );
ZJOB_Unlisted::$look = 2;
same( null, $find( SAM, 'Exampleton' ), 'not looked for is never "none"' );
same( null, $find( SAM, '1042', 'estimate' ), 'nor for a number' );
$wpdb->query( 'DELETE FROM wp_zjob_project_stage' );
ZJOB_Project_Locate::refresh( $A );
same( array( array( $A, false ) ), $find( SAM, 'Exampleton' ), 'one that is found may not be the only one' );
ZJOB_Unlisted::$look = ZJOB_Unlisted::LOOK;
same( array( array( $A, true ) ), $find( SAM, 'Exampleton' ), 'listed or not, each is there once' );
$wpdb->fail = 'wp_zest_estimates';
same( null, $find( SAM, 'Nobody' ), 'one that cannot be read is no answer' );
$wpdb->fail = '';

section( 'Five thousand Projects' );
$wpdb->query( 'BEGIN' );
for ( $i = 0; $i < 5000; $i++ ) {
	$id = sprintf( '01J8ZQ4T7M%016d', $i );
	$at = gmdate( 'Y-m-d H:i:s', 1790000000 + $i * 60 );
	$wpdb->insert( 'wp_zest_estimates', array( 'id' => 10000 + $i, 'customer_name' => 'Quinn Sampler', 'customer_street' => ( 1 + $i ) . ' Sample Ave', 'customer_city' => 'Springfield', 'doc_number' => (string) ( 100000 + $i ), 'items_json' => str_repeat( 'x', 2000 ), 'created_at' => $at ) );
	$wpdb->insert( 'wp_zdz_work_items', array( 'id' => $id, 'tenant_id' => Zdz_Flow_DB::tenant_id(), 'work_type' => 'project', 'state' => 'open', 'human_code' => 'PRJ-2025-' . $i, 'natural_key' => 'estimate:' . ( 10000 + $i ), 'root_id' => $id, 'state_since' => $at, 'created_at' => $at ) );
	$wpdb->insert( 'wp_zdz_work_item_refs', array( 'work_item_id' => $id, 'system' => 'estimate', 'entity' => 'document', 'external_id' => (string) ( 10000 + $i ), 'ref_seq' => 100000 + $i ) );
}
$wpdb->query( 'COMMIT' );
$n = count( $wpdb->log );
$t = microtime( true );
$r = $find( SAM, "o'placeholder" );
$t = microtime( true ) - $t;
$n = count( $wpdb->log ) - $n;
same( array( array( $C, true ) ), $r, 'the oldest of five thousand is found' );
ok( $n < 100, 'in a few statements', $n );
ok( $t < 2.5, 'and in a moment', $t );
$n = count( $wpdb->log );
$find( SAM, 'the slab at Kingfisher is wet, and Exampleton called', 'said' );
ok( count( $wpdb->log ) - $n < 100, 'a sentence too', count( $wpdb->log ) - $n );

finish();
