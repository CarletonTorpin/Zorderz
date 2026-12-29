<?php
/**
 * Estimates: an estimate or an invoice whose lines were changed in the billing system itself (ZEST_Outside_Watch, and its
 * 15-minute pass ZEST_Outside_Pass).
 *
 *   Off until a business switches it on; posting what changed to the CRM lead is a second switch.
 *   A document's first sight is its copy, and nothing is said about it. After that only a read the billing system itself
 *   stamps as NEWER, with other lines, is a change made outside. What this site wrote becomes the copy, so its own save is
 *   never told as somebody else's, however late, lagging or reworded the billing system's answers come.
 *   What is said is never a guess: a quantity is stated only for a line matched beyond doubt; no price, no square bracket,
 *   no multiplication sign.
 *   A change is told once: on the lead that is positively the estimate's, never on one with no measurements, tried again
 *   when the CRM refuses, found when only the answer was lost, and kept when there is no lead.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';

final class EstimateOutsideWatchTest extends TestCase {

	const OWNER = 1;
	const SALES = 2;
	const OTHER = 3;
	const LEAD  = 4401;
	const T0    = 1767625200;   // Monday 5 January 2026, 15:00 UTC

	/** @var ZDZ_Test_EstBook_DB */
	private $db;
	/** @var ZDZ_Test_EstBook_Billing */
	private $fb;
	/** @var ZDZ_Test_EstBook_Crm */
	private $crm;
	private $now = self::T0;

	protected function setUp(): void {
		$this->db  = zdz_test_estbook_start( array( self::OWNER => array( 'zdz_owner', 'CC' ), self::SALES => array( 'zdz_sales', 'AB' ), self::OTHER => array( 'zdz_sales', 'CD' ) ) );
		$this->fb  = new ZDZ_Test_EstBook_Billing();
		$this->crm = new ZDZ_Test_EstBook_Crm();
		$this->now = self::T0;
		$this->fb->overheard          = true;
		ZEST_Billing_Doc::$account    = 'acc1';
		ZEST_Billing_Doc::$transport  = $this->fb;
		ZEST_Nutshell::$test_client   = $this->crm;
		ZEST_Outside_Watch::$clock    = function () { return $this->now; };
		$this->set( array( 'zest_outside_watch' => 'on', 'zest_outside_watch_notes' => 'on' ) );
		$this->fb->add( 'estimate', 501, '1001', self::lines() );
		$this->db->estimate( array( 'billing_doc_id' => '501', 'salesperson' => 'AB', 'crm_lead_id' => (string) self::LEAD, 'crm_contact_id' => '88' ) );
		$this->crm->leads[ self::LEAD ] = array( 'id' => self::LEAD, 'contacts' => array( array( 'id' => 88 ) ), 'notes' => array( array( 'body' => self::block() ) ) );
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
	}

	private static function lines(): array {
		return array( array( 'Location', 'Springfield - (AB)', 1, 0 ), array( 'Widget', 'Front', 5, 100 ), array( 'Widget', 'Back', 2, 100 ), array( 'Fitting', 'Brass', 1, 50 ) );
	}

	private static function block(): string {
		return ZEST_Added_Measurements::build_note( array( 'est_num' => '1001', 'customer_name' => 'Morgan Example', 'added_at' => '2026-01-04T18:00:00Z', 'added_by' => 'AB' ), array( array( 'description' => 'Widget', 'dimensions' => '12" x 24"', 'quantity' => 7 ) ) );
	}

	private function set( array $o ): void {
		foreach ( $o as $k => $v ) {
			$GLOBALS['zdz_test_options'][ $k ] = $v;
		}
	}

	/** Lines as the watch compares them, from [ name, description, quantity, price ]. */
	private static function kept( array ...$lines ): array {
		return array_map( static function ( $l ) { return array( 'name' => $l[0], 'description' => $l[1], 'qty' => (string) $l[2], 'rate' => (string) ( $l[3] ?? 0 ) ); }, $lines );
	}

	/** What changed, in the screen's words. */
	private static function said( array $old, array $new ): array {
		return array_map( array( 'ZEST_Outside_Watch', 'say' ), ZEST_Outside_Watch::diff( $old, $new ) );
	}

	private static function no_quantity( array $said ): bool {
		return array() === preg_grep( '/quantity changed/', $said );
	}

	private static function set_qty( int $line, string $to ): callable {
		return static function ( array $l ) use ( $line, $to ): array { $l[ $line ]['qty'] = $to; return $l; };
	}

	private function row( string $id = '501', string $kind = 'estimate' ): ?array {
		return ZEST_Outside_Watch::row( $kind, $id );
	}
	private function pending( string $id = '501', string $kind = 'estimate' ): array {
		return (array) json_decode( (string) ( $this->row( $id, $kind )['pending'] ?? '' ), true );
	}
	private function state( string $id = '501', string $kind = 'estimate' ): int {
		return (int) $this->row( $id, $kind )['note_state'];
	}
	private function copy_qty( int $line, string $id = '501', string $kind = 'estimate' ): string {
		return json_decode( $this->row( $id, $kind )['lines_json'], true )[ $line ]['qty'];
	}
	private function take( array $doc, string $kind = 'estimate' ): string {
		return ZEST_Outside_Watch::consider( $doc, $kind, $this->now );
	}

	/** One pass, $later seconds after the last. */
	private function pass( int $later = 900 ): void {
		$this->now      += $later;
		$this->fb->calls = array();
		ZEST_Outside_Pass::run();
	}
	/** The changes the lead was told of, made in the billing system itself. */
	private function told( int $lead = self::LEAD ): array {
		return $this->crm->notes( $lead, 'CHANGED IN BILLING' );
	}

	/* ------------------------------------------------------------------ when, and which documents */

	public function test_the_hours_are_the_businesss_own(): void {
		$h  = array( 'days' => array( 1, 2, 3, 4, 5 ), 'start' => '09:00', 'end' => '17:00' );
		$tz = new DateTimeZone( 'America/Chicago' );
		$at = static function ( string $t ) use ( $tz ): int { return ( new DateTimeImmutable( $t, $tz ) )->getTimestamp(); };
		$in = array( 'ZEST_Outside_Watch', 'in_hours' );
		$this->assertTrue( $in( $at( '2026-01-05 09:00' ), $h, $tz ) );
		$this->assertTrue( $in( $at( '2026-01-05 16:59' ), $h, $tz ) );
		$this->assertFalse( $in( $at( '2026-01-05 08:59' ), $h, $tz ) );
		$this->assertFalse( $in( $at( '2026-01-05 17:00' ), $h, $tz ) );
		$this->assertFalse( $in( $at( '2026-01-10 12:00' ), $h, $tz ), 'a Saturday' );
		$this->assertFalse( $in( strtotime( '2026-01-06 02:00 UTC' ), $h, $tz ), 'Tuesday 02:00 UTC is Monday evening there' );
		$night = array( 'days' => array( 5 ), 'start' => '22:00', 'end' => '06:00' );
		$this->assertTrue( $in( $at( '2026-01-09 23:00' ), $night, $tz ) );
		$this->assertTrue( $in( $at( '2026-01-10 05:59' ), $night, $tz ), 'Friday\'s night runs into Saturday' );
		$this->assertFalse( $in( $at( '2026-01-09 05:00' ), $night, $tz ), 'Thursday\'s night was off' );
		$this->assertTrue( $in( $at( '2026-01-12 03:00' ), array( 'days' => array( 7 ), 'start' => '22:00', 'end' => '06:00' ), $tz ), 'Sunday\'s night runs into Monday' );
		$this->assertSame( ZDZ_For_You::default_hours(), ZEST_Outside_Watch::hours() );
		$own = array( 'days' => array( 1, 6 ), 'start' => '07:30', 'end' => '18:00' );
		$this->set( array( 'zest_outside_watch_hours' => $own ) );
		$this->assertSame( $own, ZEST_Outside_Watch::hours(), 'or the ones it was given for this' );
		foreach ( array( 'always', array( 'days' => array( 1 ), 'start' => 'x', 'end' => 'y' ) ) as $bad ) {
			$this->set( array( 'zest_outside_watch_hours' => $bad ) );
			$this->assertSame( ZDZ_For_You::default_hours(), ZEST_Outside_Watch::hours(), 'hours that cannot be read are never "always"' );
		}
		$GLOBALS['zdz_test_filters']['zest_outside_watch_hours'] = static function () { return false; };
		$this->assertSame( ZDZ_For_You::default_hours(), ZEST_Outside_Watch::hours() );
	}

	public function test_what_the_adapter_knows_of_the_billing_system(): void {
		$u = array( 'ZEST_Billing_Doc', 'doc_in_url' );
		$this->assertSame( array( 'estimate', '501' ), $u( 'https://api.freshbooks.com/accounting/account/acc1/estimates/estimates/501?include[]=lines' ) );
		$this->assertSame( array( 'invoice', '7' ), $u( 'https://api.freshbooks.com/accounting/account/acc1/invoices/invoices/7' ) );
		foreach ( array( 'https://api.freshbooks.com/accounting/account/acc1/estimates/estimates', 'https://api.freshbooks.com/accounting/account/acc1/estimates/invoices/7', 'https://example.com/?u=https://api.freshbooks.com/accounting/account/acc1/estimates/estimates/501',
			'http://api.freshbooks.com/accounting/account/acc1/estimates/estimates/501', 'https://api.freshbooks.com/accounting/account/acc1/users/clients/7', null, array( 'x' ) ) as $other ) {
			$this->assertNull( $u( $other ) );
		}
		$this->assertSame( '2026-01-05 09:00:00', ZEST_Billing_Doc::stamp_of( array( 'updated' => '2026-01-05T09:00:00Z' ) ) );
		foreach ( array( array(), array( 'updated' => 'yesterday' ), array( 'updated' => array( 1 ) ), array( 'updated' => '2026-01-05' ) ) as $d ) {
			$this->assertSame( '', ZEST_Billing_Doc::stamp_of( $d ) );
		}
		$this->assertSame( '2026-01-04', ZEST_Billing_Doc::day_before( self::T0 ) );
		$this->assertSame( '2026-01-03', ZEST_Billing_Doc::day_before( strtotime( '2026-01-05 02:00 UTC' ) ), 'its day is not over yet at 02:00 UTC' );
		foreach ( array( array(), array( 'updated_min' => 'yesterday' ), array( 'number' => '1' ), array( 'updated_min' => array( '2026-01-04' ) ) ) as $open ) {
			$this->assertNull( ZEST_Billing_Doc::list_page( 'estimate', $open, 1, false, 8 ), 'never a list with no bound' );
		}
		$this->assertNull( ZEST_Billing_Doc::list_page( 'client', array( 'updated_min' => '2026-01-04' ), 1, false, 8 ) );
		$this->assertSame( array(), $this->fb->calls );
	}

	/** "Only documents with a piece the preparation app makes" narrows by that app's own answer, and by nothing while it is silent. */
	public function test_which_documents(): void {
		$plain = $this->fb->docs['estimate']['501'];
		$plain['lines'] = array( array( 'name' => 'Visit', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '5' ) ) );
		$this->set( array( 'zest_outside_watch_for' => 'pieces' ) );
		$this->assertTrue( ZEST_Outside_Watch::is_watched( $plain, 'estimate' ), 'nobody says what a piece is' );
		$prep = new ZDZ_Test_EstBook_Prep();
		$this->assertFalse( ZEST_Outside_Watch::is_watched( $plain, 'estimate' ) );
		$this->assertTrue( ZEST_Outside_Watch::is_watched( $this->fb->docs['estimate']['501'], 'estimate' ) );
		$prep->on = false;
		$this->assertTrue( ZEST_Outside_Watch::is_watched( $plain, 'estimate' ) );
		$this->set( array( 'zest_outside_watch_for' => 'all' ) );
		$prep->on = true;
		$this->assertTrue( ZEST_Outside_Watch::is_watched( $plain, 'estimate' ) );
		$GLOBALS['zdz_test_filters']['zest_outside_watch_is_watched'] = static function ( $is, $doc, $kind ) { return $is && 'invoice' !== $kind; };
		$this->assertFalse( ZEST_Outside_Watch::is_watched( $plain, 'invoice' ), 'the filter has the last word' );
	}

	/* ------------------------------------------------------------------ what changed, never guessed */

	public function test_what_changed_in_words(): void {
		$a = self::kept( ...self::lines() );
		$is = function ( array $want, callable $change ) use ( $a ): void { $this->assertSame( $want, self::said( $a, array_values( $change( $a ) ) ) ); };
		$this->assertSame( array(), self::said( $a, $a ) );
		$this->assertSame( array(), self::said( $a, array_reverse( $a ) ), 'another order is no change' );
		$is( array( 'Widget (Front): quantity changed from 5 to 6' ), static function ( $l ) { $l[1]['qty'] = '6'; return $l; } );
		$is( array( 'Fitting: its price changed' ), static function ( $l ) { $l[3]['rate'] = '45'; return $l; } );
		$is( array( 'Location: its description now reads "Northtown - (AB)"' ), static function ( $l ) { $l[0]['description'] = 'Northtown - (AB)'; return $l; } );
		$is( array( 'Fitting: its description was taken off' ), static function ( $l ) { $l[3]['description'] = ''; return $l; } );
		$is( array( '"Fitting" is now named "Fittings"' ), static function ( $l ) { $l[3]['name'] = 'Fittings'; return $l; } );
		$is( array( 'Removed: Fitting (quantity 1)' ), static function ( $l ) { unset( $l[3] ); return $l; } );
		$is( array( 'Added: Discount (quantity 1)' ), static function ( $l ) { $l[] = array( 'name' => 'Discount', 'description' => '', 'qty' => '1', 'rate' => '-20' ); return $l; } );
		$is( array( 'Widget (Back): quantity changed from 2 to 3', 'Fitting: its price changed', 'Added: Gadget (quantity 1)' ), static function ( $l ) {
			$l[2]['qty'] = '3'; $l[3]['rate'] = '60'; array_unshift( $l, array( 'name' => 'Gadget', 'description' => '', 'qty' => '1', 'rate' => '9' ) ); return $l;
		} );
		$is( array( 'Fitting: quantity changed from 1 to 2' ), static function ( $l ) { $l[3] = array( 'name' => 'FITTING', 'qty' => '2' ) + $l[3]; $l[3]['name'] = 'Fitting'; return $l; } );
		$this->assertSame( array( 'FITTING: quantity changed from 2 to 3' ), self::said( self::kept( array( 'Fitting', 'x', 2 ) ), self::kept( array( 'FITTING', 'x', 3 ) ) ), 'typed again in capitals it is the same line' );
	}

	/** Two lines that could each be the other: "Removed" and "Added" are always true, a quantity may not be. */
	public function test_a_quantity_is_said_only_of_a_line_known_for_certain(): void {
		$w = static function ( string $d, $q, string $n = 'Widget' ): array { return array( $n, $d, $q, 10 ); };
		$one = self::said( self::kept( $w( 'side', 2 ) ), self::kept( $w( 'under', 9 ), $w( 'over', 1 ) ) );
		$this->assertTrue( self::no_quantity( $one ), json_encode( $one ) );
		$this->assertContains( 'Added: Widget (under) (quantity 9)', $one );
		$this->assertContains( 'Removed: Widget (side) (quantity 2)', $one );
		$both = self::said( self::kept( $w( 'a', 2 ), $w( 'b', 5 ) ), self::kept( $w( 'c', 5 ), $w( 'd', 3 ) ) );
		$this->assertTrue( self::no_quantity( $both ) );
		$this->assertCount( 4, $both, 'both lines of one name described anew and moved' );
		$swap = self::said( self::kept( $w( 'x', 2, 'Widget' ), $w( 'y', 5, 'Gadget' ) ), self::kept( $w( 'x', 5, 'Gadget' ), $w( 'y', 2, 'Widget' ) ) );
		$this->assertTrue( self::no_quantity( $swap ), json_encode( $swap ) );
		$this->assertTrue( self::no_quantity( self::said( self::kept( $w( 'Brass', 1, 'Fitting' ) ), self::kept( $w( 'Steel', 4, 'Fitting' ) ) ) ), 'half its words and its count changed: it may be another line' );
		$this->assertSame( array( 'side: quantity changed from 1 to 3' ), self::said( self::kept( $w( 'side', 1, '' ), $w( 'top', 1, '' ) ), self::kept( $w( 'side', 3, '' ), $w( 'top', 1, '' ) ) ), 'lines with no name go by their description' );
		// twins: the same words on more than one line
		$this->assertSame( array(), self::said( self::kept( $w( 'x', 1 ), $w( 'x', 5 ) ), self::kept( $w( 'x', 5 ), $w( 'x', 1 ) ) ) );
		$this->assertSame( array( 'Removed: Widget (x) (quantity 1)' ), self::said( self::kept( $w( 'x', 1 ), $w( 'x', 5 ) ), self::kept( $w( 'x', 5 ) ) ) );
		$this->assertSame( array( 'Added: Widget (x) (quantity 7)' ), self::said( self::kept( $w( 'x', 1 ), $w( 'x', 5 ) ), self::kept( $w( 'x', 7 ), $w( 'x', 1 ), $w( 'x', 5 ) ) ) );
		$this->assertSame( array( 'Removed: Widget (x) (quantity 2)' ), self::said( self::kept( $w( 'x', 1 ), $w( 'x', 2 ), $w( 'x', 3 ) ), self::kept( $w( 'x', 1 ), $w( 'x', 3 ) ) ) );
		$this->assertSame( array( 'Widget (x): quantity changed from 5 to 6' ), self::said( self::kept( $w( 'x', 1 ), $w( 'x', 5 ) ), self::kept( $w( 'x', 1 ), $w( 'x', 6 ) ) ), 'the other is as it was, so it is this one' );
		$twins = self::said( self::kept( $w( 'x', 1 ), $w( 'x', 5 ) ), self::kept( $w( 'x', 2 ), $w( 'x', 6 ) ) );
		$this->assertTrue( self::no_quantity( $twins ) );
		$this->assertCount( 4, $twins );
	}

	public function test_a_long_list_is_cut_and_says_so(): void {
		$many = array();
		for ( $i = 1; $i <= 60; $i++ ) {
			$many[] = array( 'Widget ' . $i, '', 1, 1 );
		}
		$d = self::said( array(), self::kept( ...$many ) );
		$this->assertCount( ZEST_Outside_Watch::MAX_CHANGES + 1, $d );
		$this->assertSame( 'and 20 more (open the document to see them all)', end( $d ) );
	}

	/** The preparation app reads the counts, the estimate's number and the time out of the note, by the format both follow. */
	public function test_the_note(): void {
		$old  = self::kept( array( 'Widget [12x24] $40', '', 5 ), array( "Gadget \u{00D7} 2", '', 1 ), array( 'Fitting', '', 1, 5 ) );
		$new  = self::kept( array( 'Widget [12x24] $40', '', 6 ), array( 'Trim', '', 1 ), array( 'Fitting', '', 1, 7 ) );
		$what = ZEST_Outside_Watch::diff( $old, $new );
		$note = ZEST_Outside_Watch::note_text( 'estimate', '1001', '1001', array( array( 'at' => self::T0 - 900, 'what' => $what ), array( 'at' => self::T0, 'what' => array( array( 't' => 'price', 'label' => 'Fitting' ) ) ) ), self::T0 + 999999 );
		$this->assertStringStartsWith( "=== ZDZ Measurements - CHANGED IN BILLING ===\nEstimate #1001 was changed outside the Estimates app.\nEstimate #: 1001\nNoticed ", $note );
		$this->assertStringContainsString( "\nNote written: 2026-01-05T15:00:00Z", $note, 'when the newest change was noticed, not when it was posted' );
		$this->assertMatchesRegularExpression( '/^\x{2022} Widget \(12x24\) *: quantity changed from 5 to 6$/mu', $note );
		$this->assertMatchesRegularExpression( '/^\x{2022} Added: Trim \(quantity 1\)$/mu', $note );
		$this->assertMatchesRegularExpression( '/^\x{2022} Removed: Gadget x 2 \(quantity 1\)$/mu', $note );
		$this->assertStringNotContainsString( 'INVOICE', $note );
		$inv = ZEST_Outside_Watch::note_text( 'invoice', '7001', '1001', array( array( 'at' => self::T0, 'what' => $what ) ), self::T0 );
		$this->assertStringContainsString( "\nInvoice #7001 (estimate #1001) was changed outside the Estimates app.\nEstimate #: 1001\n", $inv );
		$this->assertStringContainsString( "These are changes to the INVOICE. The estimate's own lines are as they were unless a note says otherwise.\n", $inv );
		$this->assertStringContainsString( "\n\u{2022} On invoice #7001: Added: Trim (quantity 1)\n", $inv );
		foreach ( array( $note, $inv ) as $n ) {
			$this->assertDoesNotMatchRegularExpression( '/[\[\]\x{00D7}$]|40|MEASUREMENTS/u', str_replace( 'ZDZ Measurements', '', $n ), 'no size, no count and no price a reader could pick up' );
			$this->assertFalse( ZEST_Added_Measurements::is_app_block( $n ), 'and it never passes for the measurements' );
		}
	}

	/* ------------------------------------------------------------------ one document, as read */

	public function test_the_first_sight_is_the_copy_and_a_newer_read_with_other_lines_is_a_change(): void {
		$this->assertTrue( ZEST_Outside_Watch::ensure_table() );
		$this->assertTrue( ZEST_Outside_Watch::ensure_table(), 'making it again harms nothing' );
		$first = $this->fb->docs['estimate']['501'];
		$this->assertSame( 'new', $this->take( $first ) );
		$this->assertSame( array( '1001', '2026-01-05 09:00:00', 0, array() ), array( $this->row()['doc_number'], $this->row()['fb_updated'], $this->state(), $this->pending() ) );
		$this->assertSame( 'same', $this->take( $first ) );
		$second = $this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->assertSame( 'changed', $this->take( $second ) );
		$this->assertSame( ZEST_Outside_Watch::WAITING, $this->state() );
		$this->assertSame( array( 't' => 'qty', 'label' => 'Widget (Front)', 'from' => '5', 'to' => '6' ), $this->pending()[0]['what'][0] );
		$this->assertSame( 'same', $this->take( $second ), 'recorded once, not on every read' );
		$this->assertSame( 'stale', $this->take( $first ), 'an older answer that comes late decides nothing' );
		$this->assertSame( array( '6', 1 ), array( $this->copy_qty( 1 ), count( $this->pending() ) ) );
		$this->assertSame( 'changed', $this->take( $this->fb->by_hand( 'estimate', '501', static function ( $l ) { unset( $l[3] ); return $l; } ) ) );
		$this->assertCount( 2, $this->pending(), 'both wait, oldest first' );
		$this->assertSame( 'quiet', $this->take( $this->fb->by_hand( 'estimate', '501', 'array_reverse' ) ), 'only the order moved' );
		$this->assertCount( 2, $this->pending() );
	}

	public function test_reads_that_decide_nothing(): void {
		ZEST_Outside_Watch::ensure_table();
		$doc = $this->fb->docs['estimate']['501'];
		$this->assertSame( 'skip', $this->take( array( 'vis_state' => 1 ) + $doc ), 'a deleted one' );
		$none = $doc;
		unset( $none['lines'] );
		$this->assertSame( 'skip', $this->take( $none ) );
		$this->assertSame( 'skip', $this->take( array( 'lines' => array() ) + $doc ), 'a first sight with no lines keeps no copy' );
		$this->assertSame( 'skip', $this->take( array( 'id' => 'abc' ) + $doc ) );
		$this->assertSame( 'skip', $this->take( $doc, 'client' ) );
		$this->assertNull( $this->row() );
		$this->take( $doc );
		$newer = array( 'updated' => '2026-01-05 10:00:00' );
		$this->assertSame( 'skip', $this->take( array( 'lines' => array() ) + $newer + $doc ), 'every line gone in one read is not believed' );
		$this->assertSame( 'skip', $this->take( $newer + $none ) );
		$this->assertSame( 'same', $this->take( $newer + $doc ), 'and the next read with its lines says nothing was "added"' );
		$this->assertSame( array( 0, array() ), array( $this->state(), $this->pending() ) );
	}

	/** A billing system that gave no "last changed" at all is still watched, by the lines alone. */
	public function test_with_no_stamps_the_lines_decide(): void {
		ZEST_Outside_Watch::ensure_table();
		$doc = array( 'updated' => '' ) + $this->fb->docs['estimate']['501'];
		$this->assertSame( 'new', $this->take( $doc ) );
		$doc['lines'][1]['qty'] = '6';
		$this->assertSame( 'changed', $this->take( $doc ) );
		// but a copy that has a stamp is not judged by a read that has none
		$with = $this->fb->docs['estimate']['501'];
		$with['id'] = 502;
		$this->take( $with );
		$with['lines'][1]['qty'] = '9';
		$this->assertSame( 'stale', $this->take( array( 'updated' => '' ) + $with ) );
	}

	/* ------------------------------------------------------------------ this site's own writes */

	/** What this site wrote is the copy: whenever the billing system shows it, it is not somebody else's change. */
	public function test_this_sites_own_save_is_never_told_as_outside(): void {
		$this->pass( 0 );
		$old = $this->fb->docs['estimate']['501'];
		$this->save( 1, '6' );
		$this->assertSame( array( '6', 0 ), array( $this->copy_qty( 1 ), (int) $this->row()['app_flag'] ) );
		$this->assertSame( 'same', $this->take( $this->fb->docs['estimate']['501'] ) );
		$this->assertSame( 'stale', $this->take( $old ), 'a list that still shows it as it was' );
		$this->now += 5 * 86400;
		$this->assertSame( 'same', $this->take( $this->fb->docs['estimate']['501'] ), 'nothing here runs out with time' );
		$this->assertSame( array(), $this->pending() );
		$this->assertSame( 'changed', $this->take( $this->fb->by_hand( 'estimate', '501', self::set_qty( 2, '3' ) ) ) );
		$this->assertSame( array( 'Widget (Back): quantity changed from 2 to 3' ), array_map( array( 'ZEST_Outside_Watch', 'say' ), $this->pending()[0]['what'] ), 'told against what this site wrote: its own change is not in it' );
	}

	/** A save of the app's, through the document's own screen. */
	private function save( int $line, string $to ): void {
		static $n = 0;
		$doc = $this->fb->docs['estimate']['501'];
		$r   = ZEST_Billing_View::save( 'estimate', '501', ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), str_pad( dechex( ++$n ), 32, 'c' ), '', array( array( 'type' => 'qty', 'line' => $line, 'to' => $to ) ), self::OWNER, array() );
		$this->assertTrue( $r[0], json_encode( $r[1] ) );
	}

	/** An app reads a document just before it saves one: what somebody else changed is recorded then, not written over unseen. */
	public function test_a_change_made_just_before_this_sites_save_is_not_lost(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 2, '3' ) );
		$this->save( 1, '6' );
		$this->assertCount( 1, $this->pending() );
		$this->pass();
		$this->assertCount( 1, $this->told() );
		$this->assertStringContainsString( 'Widget (Back): quantity changed from 2 to 3', $this->told()[0] );
		$this->assertStringNotContainsString( 'Front', $this->told()[0] );
		$this->assertSame( '6', $this->copy_qty( 1 ) );
	}

	public function test_the_billing_systems_own_wording_of_what_this_site_wrote(): void {
		// its answer carries a stamp and no lines, and it stored other words
		$this->pass( 0 );
		$this->fb->rewrite = static function ( $d ) { $d['lines'][3]['name'] = 'Fitting (std)'; return $d; };
		$this->fb->answers = static function ( $d ) { unset( $d['lines'] ); return $d; };
		$this->fb->__invoke( 'PUT', '/accounting/account/acc1/estimates/estimates/501', array( 'estimate' => array( 'lines' => $this->fb->docs['estimate']['501']['lines'] ) ) );
		$this->assertSame( 2, (int) $this->row()['app_flag'] );
		$this->assertSame( 'quiet', $this->take( $this->fb->docs['estimate']['501'] ) );
		$this->assertSame( array( 0, array(), 'Fitting (std)' ), array( (int) $this->row()['app_flag'], $this->pending(), json_decode( $this->row()['lines_json'], true )[3]['name'] ) );
		// the same stamp with other words, whoever read it first
		$same = $this->fb->docs['estimate']['501'];
		$same['lines'][0]['description'] = 'Springfield (AB)';
		$this->assertSame( 'quiet', $this->take( $same ) );
	}

	public function test_a_write_whose_answer_never_came(): void {
		$this->pass( 0 );
		$url  = 'https://api.freshbooks.com/accounting/account/acc1/estimates/estimates/501';
		$put  = array( 'method' => 'PUT', 'body' => json_encode( array( 'estimate' => array( 'lines' => $this->fb->docs['estimate']['501']['lines'] ) ) ) );
		$same = $this->fb->docs['estimate']['501'];
		foreach ( array( new stdClass(), array( 'response' => array( 'code' => 503 ), 'body' => '' ) ) as $answer ) {
			$this->db->update( 'wp_zest_outside_watch', array( 'app_flag' => 0 ), array( 'billing_id' => '501' ) );
			ZEST_Outside_Watch::on_http( $answer, 'response', 'Requests', $put, $url );
			$this->assertSame( 1, (int) $this->row()['app_flag'] );
		}
		$lag = $same;
		$lag['lines'][1]['qty'] = '4';
		$this->assertSame( 'stale', $this->take( $lag ), 'a read no newer than the copy is from before the write' );
		$this->assertSame( 'quiet', $this->take( $this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) ) ), 'the first newer read shows what this site wrote' );
		$this->assertSame( array( 0, '6', array() ), array( (int) $this->row()['app_flag'], $this->copy_qty( 1 ), $this->pending() ) );
	}

	/** Another request reads this site's write a moment before its own answer arrives: the entry is taken off again. */
	public function test_a_write_seen_before_its_own_answer(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 2, '3' ) );
		$this->take( $this->fb->docs['estimate']['501'] );                       // a real change made outside
		$doc = $this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );   // this site's write, as stored
		$this->assertSame( 'changed', $this->take( $doc ) );
		$this->assertCount( 2, $this->pending() );
		ZEST_Outside_Watch::app_put( 'estimate', '501', $doc['lines'], $doc, $this->now );
		$this->assertCount( 1, $this->pending() );
		$this->assertSame( 'Widget (Back)', $this->pending()[0]['what'][0]['label'] );
		$this->assertSame( ZEST_Outside_Watch::WAITING, $this->state(), 'the real one still waits' );
		ZEST_Outside_Watch::app_put( 'estimate', '501', $doc['lines'], array( 'updated' => '2020-01-01 00:00:00' ) + $doc, $this->now );
		$this->assertSame( $doc['updated'], $this->row()['fb_updated'], 'a stamp only moves forward' );
	}

	/** Only an accepted write that carries lines, or a read whose answer does, of one estimate or invoice. */
	public function test_requests_that_are_nothing_to_the_watch(): void {
		$url  = 'https://api.freshbooks.com/accounting/account/acc1/estimates/estimates/501';
		$doc  = $this->fb->docs['estimate']['501'];
		$doc['lines'][1]['qty'] = '9';
		$doc['updated']         = '2026-01-05 11:00:00';
		$ok   = static function ( array $d ): array { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'response' => array( 'result' => array( 'estimate' => $d ) ) ) ) ); };
		$put  = array( 'method' => 'PUT', 'body' => json_encode( array( 'estimate' => array( 'lines' => $doc['lines'] ) ) ) );
		$hear = static function ( $answer, $args, $u ) { ZEST_Outside_Watch::on_http( $answer, 'response', 'Requests', $args, $u ); };
		$hear( $ok( $doc ), $put, $url );
		$this->assertSame( '', $this->db->last_error, 'before the first pass there is no table, and nothing asks for it' );
		$this->pass( 0 );
		foreach ( array(
			'refused'           => array( array( 'response' => array( 'code' => 422 ), 'body' => '{}' ), $put, $url ),
			'another host'      => array( $ok( $doc ), $put, 'https://example.com/accounting/account/acc1/estimates/estimates/501' ),
			'terms only'        => array( $ok( $doc ), array( 'method' => 'PUT', 'body' => '{"estimate":{"terms":"x"}}' ), $url ),
			'a new document'    => array( $ok( $doc ), array( 'method' => 'POST' ) + $put, $url ),
			'a removal'         => array( $ok( $doc ), array( 'method' => 'DELETE' ), $url ),
			'another document'  => array( $ok( array( 'id' => 777 ) + $doc ), array( 'method' => 'GET' ), $url ),
			'a write answered with another document' => array( $ok( array( 'id' => 777 ) + $doc ), $put, $url ),
			'not JSON'          => array( array( 'response' => array( 'code' => 200 ), 'body' => '<html>' ), $put, $url ),
			'a body that is not' => array( $ok( $doc ), array( 'method' => 'PUT', 'body' => array( 'x' ) ), $url ),
			'no document'       => array( array( 'response' => array( 'code' => 200 ), 'body' => '{"response":{}}' ), $put, $url ),
		) as $what => $a ) {
			$hear( ...$a );
			$this->assertSame( array( '5', 0, array(), null ), array( $this->copy_qty( 1 ), (int) $this->row()['app_flag'], $this->pending(), $this->row( '777' ) ), $what );
		}
		$this->set( array( 'zest_outside_watch' => 'off' ) );
		$hear( $ok( $doc ), array( 'method' => 'GET' ), $url );
		$this->assertSame( '5', $this->copy_qty( 1 ), 'switched off, a read is not looked at' );
		$hear( $ok( $doc ), $put, $url );
		$this->assertSame( array( '9', array() ), array( $this->copy_qty( 1 ), $this->pending() ), 'but what this site writes is still the copy, so switching it on again tells nothing old' );
		$this->set( array( 'zest_outside_watch' => 'on' ) );
		$doc['lines'][1]['qty'] = '8';
		$doc['updated']         = '2026-01-05 12:00:00';
		$hear( $ok( $doc ), array( 'method' => 'GET' ), $url );
		$this->assertSame( array( '8', 1 ), array( $this->copy_qty( 1 ), count( $this->pending() ) ), 'a document this site reads for any reason is looked at too' );
	}

	/* ------------------------------------------------------------------ the pass */

	public function test_off_out_of_hours_or_not_connected_nothing_is_read(): void {
		$this->set( array( 'zest_outside_watch' => 'off' ) );
		$this->pass( 0 );
		$this->set( array( 'zest_outside_watch' => 'on' ) );
		$this->pass( 12 * 3600 );
		$this->now = self::T0;
		list( ZEST_Billing_Doc::$transport, ZEST_Billing_Doc::$account ) = array( null, '' );
		$this->pass( 0 );
		list( ZEST_Billing_Doc::$transport, ZEST_Billing_Doc::$account ) = array( $this->fb, 'acc1' );
		$this->db->in->busy = array( 'zest_outside_' . md5( 'wp_' ) );
		$this->pass( 0 );
		$this->assertSame( array(), $this->fb->calls, 'nor while another pass is running' );
		$this->assertSame( '', (string) get_option( 'zest_outside_watch_table', '' ), 'nor does it listen to this site\'s requests before it has ever run' );
	}

	public function test_a_pass_reads_four_lists_and_one_page_of_the_round(): void {
		$this->fb->add( 'estimate', 504, '1004', self::lines(), array( 'vis_state' => 2 ) );
		$this->fb->add( 'invoice', 801, '7001', self::lines(), array( 'estimateid' => '501' ) );
		$this->fb->add( 'estimate', 505, '1005', self::lines(), array( 'vis_state' => 1 ) );
		$this->pass( 0 );
		$this->assertSame( array(
			'LIST estimate updated_min=2026-01-03&page=1', 'LIST estimate updated_min=2026-01-03&vis_state=2&page=1',
			'LIST invoice updated_min=2026-01-03&page=1', 'LIST invoice updated_min=2026-01-03&vis_state=2&page=1',
			'LIST estimate date_min=2025-09-07&page=1',
		), $this->fb->calls, 'reads only: a pass never writes to the billing system' );
		$this->assertNotNull( $this->row( '501' ) );
		$this->assertNotNull( $this->row( '504' ), 'an archived one is watched too: many are archived once they are won' );
		$this->assertSame( '501', $this->row( '801', 'invoice' )['est_id'] );
		$this->assertNull( $this->row( '505' ) );
		$this->assertSame( array(), $this->told(), 'a first pass says nothing' );
		$s = ZEST_Outside_Watch::state();
		$this->assertSame( array( self::T0, 1, 1 ), array( $s['last_ok'], $s['list'], $s['page'] ), 'the round goes on to the next list' );
		$this->pass();
		$this->assertStringContainsString( 'updated_min=2026-01-04', $this->fb->calls[0] );
		$this->assertStringContainsString( 'date_min=2025-09-07&vis_state=2', $this->fb->calls[4] );
		$this->assertSame( array(), $this->told() );
	}

	public function test_one_note_for_a_change(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass( 60 );
		$this->assertSame( array( array(), ZEST_Outside_Watch::WAITING ), array( $this->told(), $this->state() ), 'the pass that notices it does not post it: a save of this site\'s may still be landing' );
		$this->pass( 60 );
		$this->assertCount( 1, $this->told() );
		$this->assertStringContainsString( "\nEstimate #: 1001\n", $this->told()[0] );
		$this->assertStringContainsString( "\n\u{2022} Widget (Front): quantity changed from 5 to 6\n", $this->told()[0] );
		$this->assertSame( array( ZEST_Outside_Watch::TOLD, self::LEAD, array() ), array( $this->state(), (int) $this->row()['note_lead'], $this->pending() ) );
		$this->pass();
		$this->pass( 86400 );
		$this->assertCount( 1, $this->told(), 'told once' );
		$this->assertSame( array(), preg_grep( '/^PUT/', $this->fb->calls ) );
		$v = ZEST_Outside_Watch::for_view( 'estimate', '501' );
		$this->assertSame( array( 'told', true, array( 'Widget (Front): quantity changed from 5 to 6' ), 'On the CRM lead.' ), array( $v['state'], $v['entries'][0]['told'], $v['entries'][0]['what'], $v['entries'][0]['say'] ) );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '7' ) );
		$this->pass();
		$this->pass();
		$this->assertCount( 2, $this->told() );
		$this->assertStringNotContainsString( 'from 5', $this->told()[1], 'what was told is not said again' );
	}

	/** Finding a lead can be slow, so a pass posts two at most and the next one goes on. */
	public function test_two_notes_a_pass_the_oldest_first(): void {
		foreach ( array( 511 => '1011', 512 => '1012', 513 => '1013' ) as $id => $number ) {
			$this->fb->add( 'estimate', $id, $number, self::lines() );
			$this->db->estimate( array( 'billing_doc_id' => (string) $id, 'billing_doc_num' => $number, 'crm_lead_id' => (string) ( 4000 + $id ), 'crm_contact_id' => '88' ) );
			$this->crm->leads[ 4000 + $id ] = array( 'id' => 4000 + $id, 'contacts' => array( array( 'id' => 88 ) ), 'notes' => array( array( 'body' => self::block() ) ) );
		}
		$this->pass( 0 );
		foreach ( array( 511, 512, 513 ) as $id ) {
			$this->now += 5;
			$this->take( $this->fb->by_hand( 'estimate', (string) $id, self::set_qty( 1, '6' ) ) );
		}
		$told = function (): array { return array( count( $this->told( 4511 ) ), count( $this->told( 4512 ) ), count( $this->told( 4513 ) ) ); };
		$this->pass();
		$this->assertSame( array( 1, 1, 0 ), $told() );
		$this->pass();
		$this->assertSame( array( 1, 1, 1 ), $told() );
	}

	public function test_a_document_given_another_number_is_told_under_that(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass( 60 );
		$this->fb->docs['estimate']['501']['estimate_number'] = '1008';
		$this->pass( 60 );
		$this->assertStringContainsString( "
Estimate #1008 was changed outside the Estimates app.
Estimate #: 1008
", $this->told()[0] );
	}

	/** The log is read by whoever runs the site: numbers, never a name, a document or a word of a line. */
	public function test_the_log_line_names_nothing(): void {
		$to  = tempnam( sys_get_temp_dir(), 'zdz' );
		$was = ini_set( 'error_log', $to );
		try {
			$this->pass( 0 );
			$this->assertSame( '', (string) file_get_contents( $to ), 'nothing happened: nothing is logged' );
			$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
			$this->pass();
			$this->pass();
			$log = (string) file_get_contents( $to );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $to );
		}
		$this->assertMatchesRegularExpression( '/changes made in billing: reads \d+, .*changed 1/', $log );
		$this->assertMatchesRegularExpression( '/told 1/', $log );
		$this->assertDoesNotMatchRegularExpression( '/1001|501|4401|Widget|quantity|Example/', $log );
	}

	public function test_an_invoices_change_goes_to_its_estimates_lead(): void {
		$this->fb->add( 'invoice', 801, '7001', self::lines(), array( 'estimateid' => '501' ) );
		$this->fb->add( 'invoice', 802, '7002', self::lines() );
		$this->pass( 0 );
		$this->fb->by_hand( 'invoice', '801', self::set_qty( 1, '6' ) );
		$this->fb->by_hand( 'invoice', '802', self::set_qty( 1, '6' ) );
		$this->pass();
		$this->pass();
		$this->assertCount( 1, $this->told() );
		$this->assertStringContainsString( "Invoice #7001 (estimate #1001) was changed outside the Estimates app.\nEstimate #: 1001\n", $this->told()[0] );
		$this->assertSame( ZEST_Outside_Watch::NO_LEAD, $this->state( '802', 'invoice' ), 'one made from no estimate has no lead' );
	}

	public function test_no_lead_yet(): void {
		$lead = $this->crm->leads;
		$this->crm->leads[ self::LEAD ] = array( 'id' => self::LEAD, 'contacts' => array( array( 'id' => 99 ) ), 'notes' => array() );   // somebody else's
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass();
		$this->pass();
		$this->assertSame( array( ZEST_Outside_Watch::NO_LEAD, 1 ), array( $this->state(), (int) $this->row()['note_tries'] ) );
		$this->assertSame( 'no_lead', ZEST_Outside_Watch::for_view( 'estimate', '501' )['state'] );
		$this->assertTrue( ZEST_Outside_Watch::is_untold( 'estimate', '501' ) );
		$this->pass();
		$this->assertSame( 1, (int) $this->row()['note_tries'], 'not looked for on every pass' );
		$this->crm->leads = $lead;
		$this->pass( 10 * 86400 - 3600 );   // a Thursday
		$this->assertCount( 1, $this->told(), 'ten days on it is still looked for' );
	}

	/** On a lead with no measurements this note could be taken for them. */
	public function test_a_lead_with_no_measurements_is_left_alone(): void {
		$this->crm->leads[ self::LEAD ]['notes'] = array( array( 'body' => 'Alex wrote: the full measurements are on the way' ) );
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass();
		$this->pass();
		$this->assertSame( array( array(), ZEST_Outside_Watch::NO_MEAS, 'no_meas' ), array( $this->told(), $this->state(), ZEST_Outside_Watch::for_view( 'estimate', '501' )['state'] ) );
		$this->crm->leads[ self::LEAD ]['notes'][] = array( 'body' => self::block() );
		$r = ZEST_Change_Note::retell( 'estimate', '501', $this->fb->docs['estimate']['501'] );
		$this->assertSame( array( 'The CRM has it now.', 0, 'told' ), array( $r['message'], $r['untold'], $r['outside']['state'] ), 'a person can send it once they are there' );
		$this->assertCount( 1, $this->told() );
	}

	public function test_a_refused_note_is_tried_again_and_then_less_often(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass( 60 );
		$this->crm->next = array_fill( 0, ZEST_Outside_Watch::NOTE_TRIES + 1, 'refuse' );
		for ( $i = 1; $i <= ZEST_Outside_Watch::NOTE_TRIES; $i++ ) {
			$this->pass( 120 );
			$this->assertSame( array( $i, ZEST_Outside_Watch::REFUSED ), array( (int) $this->row()['note_tries'], $this->state() ) );
		}
		$this->assertSame( 'refused', ZEST_Outside_Watch::for_view( 'estimate', '501' )['state'] );
		$this->pass( 120 );
		$this->assertSame( ZEST_Outside_Watch::NOTE_TRIES, (int) $this->row()['note_tries'], 'then not on every pass' );
		$this->pass( 3700 );
		$this->assertSame( ZEST_Outside_Watch::NOTE_TRIES + 1, (int) $this->row()['note_tries'], 'but once an hour' );
		$this->pass( 86400 );
		$this->assertCount( 1, $this->told() );
	}

	public function test_a_note_whose_answer_was_lost_is_not_posted_twice(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass();
		$this->crm->next = array( 'lose' );
		$this->pass();
		$this->assertSame( array( 1, ZEST_Outside_Watch::REFUSED ), array( count( $this->told() ), $this->state() ) );
		$this->pass();
		$this->assertSame( array( 1, ZEST_Outside_Watch::TOLD ), array( count( $this->told() ), $this->state() ) );
	}

	/** The CRM or the billing system that cannot be read is "try again", never "no lead" or "no measurements". */
	public function test_not_knowing_is_not_the_same_as_no(): void {
		$this->fb->add( 'invoice', 801, '7001', self::lines(), array( 'estimateid' => '501' ) );
		$this->pass( 0 );
		$this->fb->by_hand( 'invoice', '801', self::set_qty( 1, '6' ) );
		$this->pass();
		$this->fb->down_after = 5;   // the lists answer; the invoice, asked for its estimate, does not
		$this->pass();
		$this->assertSame( ZEST_Outside_Watch::REFUSED, $this->state( '801', 'invoice' ) );
		$this->fb->down_after = 0;
		foreach ( array( 1, 0 ) as $before ) {   // the lead cannot be read at all; it is found, then cannot be read
			list( $this->crm->reads, $this->crm->blind_after ) = array( $before, 1 );
			$this->pass();
			$this->assertSame( ZEST_Outside_Watch::REFUSED, $this->state( '801', 'invoice' ) );
		}
		$this->crm->blind_after = 0;
		$this->pass();
		$this->assertCount( 1, $this->told() );
	}

	public function test_the_billing_system_not_answering_loses_nothing(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->fb->down = true;
		$this->pass( 86400 );
		$this->assertSame( array( self::T0, array(), '5' ), array( ZEST_Outside_Watch::state()['last_ok'], $this->pending(), $this->copy_qty( 1 ) ), 'the last good pass does not move, and no copy is wiped' );
		$this->fb->down = false;
		$this->pass( 86400 );
		$this->assertStringContainsString( 'updated_min=2026-01-04', $this->fb->calls[0], 'it asks again from the last good pass' );
		$this->assertCount( 1, $this->pending() );
	}

	/** A "changed since" list with more pages than one business changes in a day was not filtered at all. */
	public function test_a_list_that_ignored_what_it_was_asked(): void {
		$this->fb->add( 'estimate', 504, '1004', self::lines(), array( 'vis_state' => 2 ) );
		$this->pass( 0 );
		$this->fb->pages = 40;
		$this->pass();
		$this->assertCount( 5, $this->fb->calls, 'one page of each, and the round' );
		$s = ZEST_Outside_Watch::state();
		$this->assertSame( array( self::T0, 1, 2 ), array( $s['last_ok'], $s['list'], $s['page'] ), 'the round carries the rest, page by page' );
	}

	/* ------------------------------------------------------------------ one hand at a time */

	public function test_a_note_on_its_way_belongs_to_one_request(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass();
		$id = (int) $this->row()['id'];
		$a  = ZEST_Outside_Watch::claim( $id, $this->now );
		$this->assertIsArray( $a );
		$this->assertNull( ZEST_Outside_Watch::claim( $id, $this->now ) );
		$this->assertSame( array(), ZEST_Outside_Watch::due( $this->now + 120, 5 ) );
		ZEST_Outside_Pass::post_now( 'estimate', '501' );
		$this->assertSame( array(), $this->told(), 'a person pressing the button meanwhile posts nothing' );
		$this->assertSame( 'waiting', ZEST_Outside_Watch::for_view( 'estimate', '501' )['state'] );
		// another change is noticed while the note is on its way: it is told next, by itself
		$this->take( $this->fb->by_hand( 'estimate', '501', self::set_qty( 2, '3' ) ) );
		$this->assertSame( ZEST_Outside_Watch::CLAIMED, $this->state() );
		ZEST_Outside_Watch::mark_note( $a, self::LEAD, $this->now );
		$this->assertSame( array( ZEST_Outside_Watch::WAITING, 1, 'Widget (Back)' ), array( $this->state(), count( $this->pending() ), $this->pending()[0]['what'][0]['label'] ) );
		$v = ZEST_Outside_Watch::for_view( 'estimate', '501' );
		$this->assertSame( array( true, false ), array_column( $v['entries'], 'told' ) );
		$this->pass();
		$this->assertStringNotContainsString( 'Front', $this->told()[0] );
		// a claim that was never finished is taken up again
		$this->take( $this->fb->by_hand( 'estimate', '501', self::set_qty( 3, '4' ) ) );
		ZEST_Outside_Watch::claim( $id, $this->now );
		$this->pass( ZEST_Outside_Watch::CLAIM_STALE - 60 );
		$this->assertCount( 1, $this->told() );
		$this->pass( 120 );
		$this->assertCount( 2, $this->told() );
	}

	/* ------------------------------------------------------------------ the document's screen, and the second switch */

	public function test_posting_is_a_second_switch(): void {
		$this->set( array( 'zest_outside_watch_notes' => 'off' ) );
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		$this->pass();
		$this->pass();
		$this->assertSame( array( array(), ZEST_Outside_Watch::WAITING ), array( $this->told(), $this->state() ) );
		$p = ZEST_Billing_View::payload( $this->fb->docs['estimate']['501'], 'estimate', self::SALES );
		$this->assertSame( array( 'held', 0 ), array( $p['outside']['state'], $p['untold'] ) );
		$this->assertSame( array( 'Widget (Front): quantity changed from 5 to 6' ), $p['outside']['entries'][0]['what'] );
		$r = ZEST_Change_Note::retell( 'estimate', '501', $this->fb->docs['estimate']['501'] );
		$this->assertSame( array( 'The changes made in the app are in the CRM. Changes made in the billing system itself are kept here.', array() ), array( $r['message'], $this->told() ), 'the button does not post it either' );
		$this->set( array( 'zest_outside_watch_notes' => 'on' ) );
		$this->pass();
		$this->assertCount( 1, $this->told(), 'switched on, what was kept is told' );
	}

	public function test_opening_a_document_notices_a_change_at_once(): void {
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', self::set_qty( 1, '6' ) );
		ZEST_Billing_Doc::fetch( 'estimate', '501', '', 8 );
		$p = ZEST_Billing_View::payload( $this->fb->docs['estimate']['501'], 'estimate', self::SALES );
		$this->assertSame( array( 'waiting', 0 ), array( $p['outside']['state'], $p['untold'] ) );
		$this->assertNull( ZEST_Outside_Watch::for_view( 'estimate', '999' ) );
		$this->assertNull( ZEST_Outside_Watch::for_view( 'estimate', 'x' ) );
	}

	public function test_an_access_code_is_never_kept(): void {
		$this->fb->add( 'estimate', 501, '1001', array( array( 'Location', 'Springfield, gate code 4821 - (AB)', 1, 0 ), array( 'Widget', 'Front', 5, 100 ) ) );
		$this->pass( 0 );
		$this->fb->by_hand( 'estimate', '501', static function ( $l ) { $l[0]['description'] = 'Springfield, gate code 4833 - (AB)'; $l[1]['qty'] = '6'; return $l; } );
		$this->pass();
		$this->assertDoesNotMatchRegularExpression( '/4821|4833/', json_encode( $this->row() ) );
		$this->assertStringContainsString( 'quantity changed from 5 to 6', ZEST_Outside_Watch::say( $this->pending()[0]['what'][0] ) );
	}

	public function test_a_document_long_unseen_leaves_the_table(): void {
		$this->pass( 0 );
		ZEST_Outside_Watch::prune( $this->now + ( ZEST_Outside_Watch::KEEP_DAYS - 1 ) * 86400 );
		$this->assertNotNull( $this->row() );
		ZEST_Outside_Watch::prune( $this->now + ( ZEST_Outside_Watch::KEEP_DAYS + 1 ) * 86400 );
		$this->assertNull( $this->row() );
	}

	/** The table comes with the app's own install, which reads the statement by its form. */
	public function test_its_table_is_written_as_the_install_reads_one(): void {
		$sql = ZEST_Outside_Watch::schema( 'X' );
		$this->assertStringStartsWith( "CREATE TABLE wp_zest_outside_watch (\n", $sql );
		$this->assertStringContainsString( "\n\t\t\tPRIMARY KEY  (id),\n", $sql, 'two spaces: the install finds the key by them' );
		$this->assertDoesNotMatchRegularExpression( '/IF NOT EXISTS|`/', $sql );
		$this->assertStringContainsString( 'ZEST_Outside_Watch::schema( $charset )', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-db.php' ) );
	}

	public function test_its_own_schedule(): void {
		$s = ZEST_Outside_Pass::register_schedule( array( 'hourly' => array( 'interval' => 3600, 'display' => 'x' ) ) );
		$this->assertSame( array( 'hourly', ZEST_Outside_Pass::SCHEDULE ), array_keys( $s ) );
		$this->assertSame( 900, $s[ ZEST_Outside_Pass::SCHEDULE ]['interval'] );
		$this->assertSame( array( 'interval' => 1 ), ZEST_Outside_Pass::register_schedule( array( ZEST_Outside_Pass::SCHEDULE => array( 'interval' => 1 ) ) )[ ZEST_Outside_Pass::SCHEDULE ] );
	}
}
