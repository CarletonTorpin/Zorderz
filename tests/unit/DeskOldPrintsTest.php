<?php
/**
 * The Document desk: does a copy of an estimate still hold the version its customer approved?
 *
 *   - the same estimate has the same fingerprint wherever it is read (the desk's record, Estimates' row, the billing
 *     system's answer): what this app writes itself, codes, spaces and the way a number is written do not count;
 *   - every word, quantity, price or line that is another one does;
 *   - the terms a customer read, the default ones among them, are compared as text;
 *   - only hashes are kept, written once; the fingerprint kept at the approval decides;
 *   - a read that failed, or a part of an answer, is "not known", never yes or no;
 *   - the row that was compared is the one that is named.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-old-stubs.php';

final class DeskOldPrintsTest extends ZDZ_Test_DeskOld_Case {

	const DOC = 'd_abcdefghij234567abcd';

	/** A line of the desk's. */
	private static function line( string $name, string $desc = '', $qty = '1', int $cents = 0 ): array {
		return array( 'name' => $name, 'description' => $desc, 'qty' => $qty, 'rate_cents' => $cents );
	}

	private static function ln( array $lines, string $notes = '' ): string {
		return ZEST_Desk_Old::seen_print( $lines, $notes, '' )['ln'];
	}

	/** The billing system's own answer for an estimate like the one estimate() writes. */
	private static function live( array $over = array() ): array {
		return $over + array(
			'id' => '501', 'amount' => array( 'amount' => '222.00' ), 'notes' => 'Call before you come.', 'terms' => '',
			'lines' => array(
				array( 'name' => 'Location', 'description' => 'Springfield - (AA)', 'qty' => 1, 'unit_cost' => array( 'amount' => '0.00' ) ),
				array( 'name' => 'Widget', 'description' => 'Blue, 12x24', 'qty' => '2.0', 'unit_cost' => array( 'amount' => '111.00' ) ),
			),
		);
	}

	/** The sealed body of a record made from the estimate now, as link() keeps it. */
	private function body( string $id = '501' ): array {
		$this->again();
		return ZEST_Desk_Old::body_of( self::ALEX, ZEST_Desk_Old::doc( self::ALEX, 'estimate', $id ), 'morgan@example.com', 'DESK-E-1301-AAAA' );
	}

	/* ── what counts ─────────────────────────────────────────────────── */

	public function test_the_way_the_same_words_and_numbers_are_written_does_not_count(): void {
		$one = self::ln( array( self::line( 'Widget', 'Blue, 12x24', '4', 25000 ) ), "Call first.\nBring a ladder." );
		$this->assertSame( $one, self::ln( array( self::line( ' Widget ', "Blue,\u{00A0}12x24\r\n", '4.0', 25000 ) ), "Call first. \r\n\r\nBring a ladder.\n" ) );
		$this->assertSame( $one, self::ln( array( self::line( "Wid\u{00AD}get", 'Blue, 12x24', 4, 25000 ) ), 'Call first. Bring a ladder.' ), 'a soft hyphen is not a letter' );
		$this->assertSame( self::ln( array( self::line( "Caf\u{00E9}", '', 1, 5 ) ) ), self::ln( array( self::line( "Cafe\u{0301}", '', 1, 5 ) ) ), 'an accent composed or not' );
		$this->assertSame( self::ln( array( self::line( 'Widget', '', 1, 5 ) ) ), self::ln( array( self::line( 'Widget', 'Widget', 1, 5 ) ) ), 'a description that only repeats the name' );
	}

	public function test_any_other_word_number_or_line_does(): void {
		$base = array( self::line( 'Widget', 'Blue, 12x24', '2', 11100 ), self::line( 'Delivery' ) );
		$one  = self::ln( $base, 'Call first.' );
		$more = array(
			array( array( self::line( 'Widget', 'Blue, 12x36', '2', 11100 ), $base[1] ), 'Call first.' ),
			array( array( self::line( 'Widget', 'Blue, 12x24', '3', 11100 ), $base[1] ), 'Call first.' ),
			array( array( self::line( 'Widget', 'Blue, 12x24', '1', 22200 ), $base[1] ), 'Call first.' ),
			array( array( $base[0] ), 'Call first.' ),
			array( array( $base[1], $base[0] ), 'Call first.' ),
			array( $base, 'Call first' ),
			array( $base, '' ),
			array( array( self::line( str_repeat( 'long ', 100 ) . 'end', '', '1', 5 ) ), '' ),
			array( array( self::line( str_repeat( 'long ', 100 ) . 'fin', '', '1', 5 ) ), '' ),
		);
		$seen = array( $one => true );
		foreach ( $more as $i => $m ) {
			$p = self::ln( $m[0], $m[1] );
			$this->assertArrayNotHasKey( $p, $seen, 'case ' . $i );
			$seen[ $p ] = true;
		}
	}

	public function test_the_lines_and_notes_this_app_writes_itself_are_left_out(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] = array( 'estimate' => array(
			'leading'  => array( array( 'id' => 'site', 'description' => 'Job site', 'description_synonyms' => array( 'Site' ), 'price' => 0 ) ),
			'trailing' => array( array( 'id' => 'closing_note', 'text' => 'Everything included', 'price' => 0 ) ),
		) );
		ZDZ_Doc_Conventions::flush();
		$plain = self::ln( array( self::line( 'Widget', '', 1, 11100 ) ), 'Call first.' );
		$own   = array( self::line( 'Property location', 'Springfield - (AA)' ), self::line( 'site', 'Northtown' ), self::line( 'Widget', '', 1, 11100 ), self::line( 'Everything included' ), self::line( '', '' ) );
		$this->assertSame( $plain, self::ln( $own, "Submitted by: AA\nCall first.\nEarlier number: DESK-E-0105-AAAA\nFollow-up 1/8/2026 (AA): " . ZEST_Followup::phrases()[0] ) );
		$this->assertNotSame( $plain, self::ln( array( self::line( 'Location', 'Springfield', 1, 500 ), self::line( 'Widget', '', 1, 11100 ) ), 'Call first.' ), 'a priced line is never the app\'s own' );
		$this->assertNotSame( $plain, self::ln( array( self::line( 'Widget', '', 1, 11100 ) ), "Call first.\nFollow-up 1/8/2026 (AA): bring the other key" ), 'a person\'s words that only start like one' );
	}

	public function test_an_access_code_does_not_make_two_versions(): void {
		$a = self::ln( array( self::line( 'Widget', '', 1, 5 ) ), 'Gate code: 4821' );
		$this->assertSame( $a, self::ln( array( self::line( 'Widget', '', 1, 5 ) ), (string) ZEST_Desk::cut_text( 'Gate code: 4821' ) ), 'the copy that has it cut' );
	}

	/* ── the same estimate in three places ───────────────────────────── */

	public function test_the_record_the_row_and_the_billing_system_read_the_same(): void {
		$row  = $this->estimate();
		$seen = ZEST_Desk_Old::seen_of_body( $this->body() );
		$now  = ZEST_Desk_Old::est_now( array( '501' ) )['501'];
		$this->assertSame( $seen['ln'], $now['ln'] );
		$this->assertSame( $seen['ln'], ZEST_Desk_Old::fb_print( self::live() )['ln'] );
		$this->assertSame( array( 22200, null, $row ), array( $now['amount'], $now['ledger'], $now['id'] ) );
		$id = 0;
		$this->assertTrue( ZEST_Desk_Old::row_still( '501', 22200, $seen, true, $id ) );
		$this->assertSame( $row, $id, 'the very row compared' );
		$this->assertTrue( ZEST_Desk_Old::fb_still( 22200, $seen, self::live(), true ) );
		$this->assertSame( 22200, ZEST_Desk_Old::seen_cents( $this->body() ) );
	}

	public function test_a_revision_at_the_same_total_is_another_version(): void {
		$this->estimate();
		$seen = ZEST_Desk_Old::seen_of_body( $this->body() );
		$new  = $this->estimate( array( 'items_json' => self::items( 'AA', 111, 'Gadget' ) ) );
		$id   = 0;
		$this->assertFalse( ZEST_Desk_Old::row_still( '501', 22200, $seen, true, $id ) );
		$this->assertSame( $new, $id );
		$this->assertFalse( ZEST_Desk_Old::row_still( '501', 22201 ) );
		$other = self::live();
		$other['lines'][1]['description'] = 'Green, 12x24';
		$this->assertFalse( ZEST_Desk_Old::fb_still( 22200, $seen, $other, true ) );
		$this->assertFalse( ZEST_Desk_Old::fb_still( 22200, $seen, self::live( array( 'amount' => array( 'amount' => '222.02' ) ) ), true ) );
		$this->assertTrue( ZEST_Desk_Old::fb_still( 22200, $seen, self::live( array( 'amount' => array( 'amount' => '222.01' ) ) ), true ), 'a cent of rounding' );
	}

	public function test_what_is_not_known_is_never_yes_or_no(): void {
		$this->estimate();
		$seen = ZEST_Desk_Old::seen_of_body( $this->body() );
		foreach ( array( '/FROM wp_zest_estimates/', '/FROM wp_zana_ledger_estimates/' ) as $broken ) {
			$this->again();
			$this->db->fail = array( $broken );
			$this->assertNull( ZEST_Desk_Old::row_still( '501', 22200, $seen ), $broken );
			$this->assertNull( ZEST_Desk_Old::est_now( array( '501' ) ) );
		}
		$this->db->fail = array();
		$this->assertTrue( ZEST_Desk_Old::row_still( '999', 22200, $seen ), 'Estimates has no row of it: nothing to compare' );
		$this->assertNull( ZEST_Desk_Old::row_still( '501', -1, $seen ) );
		$this->assertNull( ZEST_Desk_Old::fb_still( 22200, $seen, array( 'amount' => array( 'amount' => '222.00' ) ), true ), 'no lines in the answer' );
		$this->assertNull( ZEST_Desk_Old::fb_still( 22200, $seen, self::live( array( 'lines' => array() ) ), true ), 'an empty list beside a total' );
		$this->assertFalse( ZEST_Desk_Old::fb_still( 22200, $seen, self::live( array( 'lines' => array(), 'amount' => 0 ) ), true ), 'nothing on it, and it says so' );
	}

	/* ── terms ───────────────────────────────────────────────────────── */

	public function test_the_terms_a_customer_read_are_compared_as_text(): void {
		$tm = static function ( string $t ): array {
			return ZEST_Desk_Old::seen_print( array(), '', $t );
		};
		$none = $tm( '' ) + array( 'dh' => ZEST_Desk_Old::default_terms_hash() );
		$this->assertTrue( ZEST_Desk_Old::terms_same( $tm( 'Net 30' ), $tm( ' Net  30' ) ) );
		$this->assertFalse( ZEST_Desk_Old::terms_same( $tm( 'Net 30' ), $tm( 'Net 15' ) ) );
		$this->assertFalse( ZEST_Desk_Old::terms_same( $tm( 'Net 30' ), $tm( '' ) ) );
		$this->assertTrue( ZEST_Desk_Old::terms_same( $none, $tm( 'Due upon completion' ) ), 'what the app writes for none' );
		$this->assertFalse( ZEST_Desk_Old::terms_same( $none, $tm( 'Net 30' ) ) );

		$GLOBALS['zdz_test_options']['zest_default_terms'] = 'Due on receipt';
		$then = $tm( '' ) + array( 'dh' => ZEST_Desk_Old::default_terms_hash() );
		$GLOBALS['zdz_test_options']['zest_default_terms'] = 'Net 7';
		$this->assertTrue( ZEST_Desk_Old::terms_same( $then, $tm( 'Due on receipt' ) ), 'the default in force at the approval' );
		$this->assertFalse( ZEST_Desk_Old::terms_same( $then, $tm( 'Net 7' ) ), 'never a newer one' );
	}

	public function test_terms_a_re_sent_page_showed_must_still_stand_and_ones_it_never_showed_are_not_asked(): void {
		$this->estimate( array( 'terms' => 'Net 30' ) );
		$seen = ZEST_Desk_Old::seen_of_body( $this->body() );
		$this->assertTrue( ZEST_Desk_Old::row_still( '501', 22200, $seen ) );
		$this->assertTrue( ZEST_Desk_Old::fb_still( 22200, $seen, self::live( array( 'terms' => 'Net 30' ) ), true ) );
		$this->assertFalse( ZEST_Desk_Old::fb_still( 22200, $seen, self::live( array( 'terms' => 'Net 90' ) ), true ) );
		$this->estimate( array( 'billing_doc_id' => '502' ) );
		$none = ZEST_Desk_Old::seen_of_body( $this->body( '502' ) );
		$this->assertTrue( ZEST_Desk_Old::fb_still( 22200, $none, self::live( array( 'terms' => 'Net 90' ) ), true ), 'this site never had them to show' );
		$this->assertFalse( ZEST_Desk_Old::fb_still( 22200, $none, self::live( array( 'terms' => 'Net 90' ) ), false ), 'the desk\'s own estimate showed none' );
	}

	/* ── a row the desk wrote ────────────────────────────────────────── */

	public function test_a_row_the_desk_wrote_holds_its_own_document_until_someone_changes_it(): void {
		$body = array( 'lines' => array( self::line( 'Widget', 'Blue, 12x24', '2', 11100 ) ), 'notes' => 'Call first.', 'terms' => '' );
		$seen = ZEST_Desk_Old::seen_of_body( $body );
		$this->assertSame( 22200, ZEST_Desk_Old::seen_cents( $body ) );
		$row = array( 'items_json' => self::items( 'AA' ), 'notes' => "Call first.\nSubmitted by: AA" );
		$this->assertTrue( ZEST_Desk_Old::row_holds( $row, 22200, $seen ) );
		$this->assertFalse( ZEST_Desk_Old::row_holds( array( 'notes' => 'Call later.' ) + $row, 22200, $seen ) );
		$this->assertFalse( ZEST_Desk_Old::row_holds( array( 'items_json' => self::items( 'AA', 112 ) ) + $row, 22200, $seen ) );
	}

	/* ── what is kept ────────────────────────────────────────────────── */

	public function test_only_hashes_are_kept_and_once(): void {
		$this->estimate();
		$body = $this->body();
		$this->assertNull( ZEST_Desk_Old::kept_seen( self::DOC ) );
		$this->assertTrue( ZEST_Desk_Old::keep_seen( self::DOC, 1, $body ) );
		$raw = (string) $this->db->option( 'zest_desk_seen_' . self::DOC );
		$this->assertDoesNotMatchRegularExpression( '/widget|morgan|springfield|call/i', $raw );
		$this->assertSame( ZEST_Desk_Old::seen_of_body( $body )['ln'], ZEST_Desk_Old::kept_seen( self::DOC )['ln'] );
		$this->assertFalse( ZEST_Desk_Old::keep_seen( self::DOC, 2, array( 'notes' => 'another' ) + $body ), 'the first approval is the one' );
		$this->assertSame( $raw, $this->db->option( 'zest_desk_seen_' . self::DOC ) );
		$this->assertFalse( ZEST_Desk_Old::keep_seen( "d_x' OR 1=1", 1, $body ) );
	}

	public function test_a_long_text_the_desk_keeps_cut_is_compared_whole(): void {
		$long = str_repeat( 'Blue. ', 500 );
		$this->estimate( array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'sub_description' => $long . 'End A', 'unit_price' => 111, 'quantity' => 2 ) ) ) ) );
		$body = $this->body();
		$this->assertLessThan( strlen( $long ), strlen( $body['old_lines'][0]['description'] ), 'the desk keeps it cut' );
		$this->assertTrue( ZEST_Desk_Old::keep_print( self::DOC, $body ) );
		$this->assertTrue( ZEST_Desk_Old::keep_seen( self::DOC, 1, $body ) );
		$seen = ZEST_Desk_Old::approved_seen( self::DOC, $body );
		$this->assertTrue( ZEST_Desk_Old::row_still( '501', 22200, $seen ), 'the row it was made from' );
		$this->estimate( array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'sub_description' => $long . 'End B', 'unit_price' => 111, 'quantity' => 2 ) ) ) ) );
		$this->assertFalse( ZEST_Desk_Old::row_still( '501', 22200, $seen ), 'changed past what the desk shows' );
	}

	public function test_a_print_kept_after_the_approval_never_stands_in_for_it(): void {
		$long = str_repeat( 'Blue. ', 500 );
		$item = static function ( string $end ) use ( $long ): array {
			return array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'sub_description' => $long . $end, 'unit_price' => 111, 'quantity' => 2 ) ) ) );
		};
		$this->estimate( $item( 'End A' ) );
		$body = $this->body();
		ZEST_Desk_Old::keep_seen( self::DOC, 1, $body );   // approved: nothing was kept yet, so the whole text is kept now
		$this->estimate( $item( 'End B' ) );
		$this->assertFalse( ZEST_Desk_Old::keep_print( self::DOC, $body ), 'kept at the approval already' );
		$this->assertFalse( ZEST_Desk_Old::row_still( '501', 22200, ZEST_Desk_Old::approved_seen( self::DOC, $body ) ) );
	}

	public function test_what_was_kept_at_the_approval_decides_not_the_body_read_later(): void {
		$this->estimate();
		$body  = $this->body();
		$other = array( 'notes' => 'Call after you come.' ) + $body;
		ZEST_Desk_Old::keep_seen( self::DOC, 1, $body );
		$this->assertNotSame( ZEST_Desk_Old::seen_of_body( $body )['ln'], ZEST_Desk_Old::seen_of_body( $other )['ln'] );
		$this->assertSame( ZEST_Desk_Old::kept_seen( self::DOC ), ZEST_Desk_Old::approved_seen( self::DOC, $other ) );
		$this->assertSame( ZEST_Desk_Old::seen_of_body( $other )['ln'], ZEST_Desk_Old::approved_seen( 'd_' . str_repeat( 'z', 20 ), $other )['ln'], 'nothing kept: the body it is' );
	}

	public function test_only_an_older_estimates_text_is_kept(): void {
		$this->estimate();
		$body = $this->body();
		$this->assertFalse( ZEST_Desk_Old::keep_print( 'd_short', $body ) );
		$this->assertFalse( ZEST_Desk_Old::keep_print( self::DOC, array( 'old_fb' => array( 'kind' => 'invoice' ) + $body['old_fb'] ) + $body ) );
		$this->assertFalse( ZEST_Desk_Old::keep_print( self::DOC, array( 'lines' => array( array( 'name' => 'Widget' ) ) ) ), 'nor of one the desk made itself' );
		$this->assertSame( 0, (int) $this->db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'zest_desk_print_%'" ) );
	}

	public function test_when_the_row_can_not_be_read_at_the_approval_the_comparison_fails_safe(): void {
		$long = str_repeat( 'Blue. ', 500 );
		$this->estimate( array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'sub_description' => $long, 'unit_price' => 111, 'quantity' => 2 ) ) ) ) );
		$body           = $this->body();
		$this->db->fail = array( '/FROM wp_zest_estimates/' );
		$this->assertTrue( ZEST_Desk_Old::keep_seen( self::DOC, 1, $body ) );
		$this->db->fail = array();
		$this->assertNull( ZEST_Desk_Old::kept_print( self::DOC ) );
		$this->assertFalse( ZEST_Desk_Old::row_still( '501', 22200, ZEST_Desk_Old::approved_seen( self::DOC, $body ) ), 'a person looks' );
	}

	public function test_a_record_whose_row_changed_before_its_print_was_kept_reads_as_changed(): void {
		$this->estimate();
		$body = $this->body();
		$this->estimate( array( 'items_json' => self::items( 'AA', 111, 'Gadget' ) ) );
		$this->assertTrue( ZEST_Desk_Old::keep_print( self::DOC, $body ) );
		$this->assertNotSame( ZEST_Desk_Old::est_now( array( '501' ) )['501']['ln'], ZEST_Desk_Old::kept_print( self::DOC ) );
	}

	public function test_one_kept_by_other_rules_is_made_again(): void {
		$this->estimate();
		$name = 'zest_desk_print_' . self::DOC;
		$this->db->insert( 'wp_options', array( 'option_name' => $name, 'option_value' => '{"n":0,"ln":"' . str_repeat( 'a', 64 ) . '"}' ) );
		$this->assertNull( ZEST_Desk_Old::kept_print( self::DOC ) );
		$this->assertTrue( ZEST_Desk_Old::keep_print( self::DOC, $this->body() ) );
		$this->assertSame( ZEST_Desk_Old::est_now( array( '501' ) )['501']['ln'], ZEST_Desk_Old::kept_print( self::DOC ) );
	}
}
