<?php
/**
 * The sealed history when something of the billing system stays broken: one bad document or one bad page never holds up the
 * others for good, and the Admin panel says what is so.
 *
 * Standalone (a PHP process of its own). Run: php tests/unit/test-history-breaks.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/history-site.php';

/** Two estimates, both copied; then both changed here, with answers that carry no lines: each is to be read by its id. */
function two_to_read(): void {
	foreach ( array( '501', '502' ) as $id ) {
		HistBooks::estimate( $id );
		HistSite::ledger_row( $id );
	}
	HistSite::on();
	HistSite::runs( 14 );
	HistBooks::$answers_lines = false;
	foreach ( array( '501', '502' ) as $id ) {
		HistSite::app_changes( 'estimate', $id, array( 'lines' => array( array( 'name' => 'Gadget', 'qty' => 1, 'unit_cost' => array( 'amount' => 70 ) ) ), 'notes' => 'New words' ) );
		HistSite::$now += 5;
	}
}
function in_store( string $id ): string { return (string) ( HistSite::$store->open( 'estimate', $id )['notes'] ?? '' ); }
function panel(): array { HistSite::request(); return (array) ZEST_History_Copy::panel(); }
function store_puts(): int { return count( HistSite::$store->puts ); }
function waits( string $id ): array { $r = $GLOBALS['wpdb']->history()[ 'e:' . $id ] ?? array(); return array( (int) ( $r['want'] ?? -1 ), (string) ( $r['why'] ?? '' ) ); }

foreach ( array( 0 => 'no answer', 422 => 'refused', 500 => 'an error' ) as $code => $what ) {
	check( 'one document that is never answered (' . $what . ') holds up no other', function () use ( $code ) {
		two_to_read();
		HistBooks::$sick = array( '501' => $code );
		HistSite::runs( 24 );   // two hours
		same( 'New words', in_store( '502' ), 'the other one is read, and copied' );
		HistSite::runs( 40, 1800 );
		HistSite::runs( 10, 1800 );
		same( array( 3, 'unreadable' ), waits( '501' ), 'the one that never answers is set aside after three tries' );
		ok( false !== strpos( HistSite::log(), 'estimate 501 set aside' ), 'and the log names it' );
	} );
}

check( 'while nobody gets an answer, no document uses up a try', function () {
	two_to_read();
	HistBooks::$fault  = 0;
	ZANA_Ledger::$read = (int) HistSite::$now - 7200;   // the ledger has none either
	HistSite::runs( 90, 1800 );
	foreach ( array( '501', '502' ) as $id ) {
		same( 1, waits( $id )[0], $id . ' still waits' );
	}
	HistBooks::$fault  = null;
	ZANA_Ledger::$read = null;
	HistSite::runs( 40, 1800 );
	same( array( 'New words', 'New words' ), array( in_store( '501' ), in_store( '502' ) ), 'and both are read once it answers' );
} );

foreach ( array( 0 => 'no answer', 500 => 'an error' ) as $code => $what ) {
	check( 'one day of the lists that is never answered (' . $what . ') does not hold up what is older', function () use ( $code ) {
		foreach ( array( '501' => '2026-03-01', '502' => '2026-02-03', '503' => '2024-05-05' ) as $id => $day ) {
			HistBooks::estimate( (string) $id, array( 'create_date' => $day, 'notes' => 'Words of ' . $id ) );
			HistSite::ledger_row( (string) $id );
		}
		HistBooks::$sick = array( '2026-02-03' => $code );
		HistSite::on();
		HistSite::runs( 60, 1200 );   // twenty hours
		same( array( 'Words of 501', 'Words of 503' ), array( in_store( '501' ), in_store( '503' ) ), 'what is newer and what is older has its lines' );
		HistSite::runs( 30, 1200 );
		same( 'Words of 502', in_store( '502' ), 'and that day\'s are read one at a time' );
		ok( 0 === strpos( panel()['say'], 'On: every estimate and invoice is copied.' ), 'then the panel says that all is copied: ' . panel()['say'] );
	} );
}

check( 'an invoice changed here while the history was off comes with the ledger\'s next page', function () {
	HistBooks::invoice( '9001' );
	HistInvoices::read( '9001', time() - 9000 );
	HistSite::on();
	HistSite::runs( 12 );
	ZEST_History_Copy::press( 1, 'off' );
	HistSite::boot();
	HistSite::app_changes( 'invoice', '9001', array( 'notes' => 'New words' ) );   // its time there does not move
	HistSite::on();
	HistSite::runs( 6 );   // the comparison is through before the ledger has read it again
	same( '', (string) HistSite::$store->open( 'invoice', '9001' )['notes'], 'nothing here shows the change yet' );
	HistInvoices::read( '9001', (int) HistSite::$now );
	HistSite::ledger_page( 'invoices', array( HistBooks::$invoices['9001'] ) );
	HistSite::runs( 2 );
	same( 'New words', (string) HistSite::$store->open( 'invoice', '9001' )['notes'], 'it is copied minutes later, not at the next daily check' );
	$n = store_puts();
	HistSite::ledger_page( 'invoices', array( HistBooks::$invoices['9001'] ) );
	HistSite::runs( 2 );
	same( $n, store_puts(), 'and the same text again sends nothing' );
} );

check( 'while nobody gets an answer, the lists wait as they are', function () {
	HistBooks::estimate( '501' );
	HistSite::ledger_row( '501' );
	HistBooks::$fault  = 0;
	ZANA_Ledger::$read = (int) HistSite::$now - 7200;
	HistSite::on();
	HistSite::runs( 40, 1800 );
	same( array( 0, 366 ), array( HistSite::state()['walk']['done'], HistSite::state()['walk']['span'] ), 'no day is passed over' );
} );

finish();
