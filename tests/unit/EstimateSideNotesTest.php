<?php
/**
 * Estimates: which side something is on (team only) and measurements added after the estimate.
 *
 *   Sides: nothing without the business's list (the Ai's answer is dropped, nothing kept); with one, the side is kept on
 *   the line for the team, the words that said it are taken off the customer's text, a side seen from the other place is
 *   turned round, a second part is worked out on the other side only for the business's own items, a side the notes give
 *   that disagrees is flagged, a location line is never read, the Ai is told only when there is something to tell.
 *
 *   Measurements: the block's lines carry no money, skip address lines and lines counted as none, can't start a line of
 *   their own, carry the team's words; the block is '' with nothing measured; a lead is this estimate's only on
 *   evidence (its number field, a note naming the estimate, the recorded contact), and a field naming another estimate
 *   refuses whatever else the lead says.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

final class EstimateSideNotesTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'] );
	}

	/** A sink's water connection, and the drain that goes on the other side of a vanity. */
	private static function on( array $items = array( 'vanity' ), array $from = array( 'front', 'back' ) ): array {
		return (array) ZEST_Side_Notes::clean( array( array(
			'name'      => 'Water connection',
			'words'     => array( 'connection', 'inlet' ),
			'on'        => array( 'sink', 'kitchen sink' ),
			'seen_from' => $from,
			'opposite'  => array( 'name' => 'Drain', 'words' => array( 'drain' ), 'items' => $items ),
		) ) );
	}

	private static function asked( string $side, array $more = array() ): array {
		return array( array( 'of' => 's1', 'side' => $side ) + $more );
	}

	public function test_nothing_is_kept_or_asked_without_a_list(): void {
		$GLOBALS['zdz_test_options'] = array();
		$li = ZEST_Side_Notes::line( array( 'description' => 'Vanity, connection on the left', 'sides' => self::asked( 'left' ) ) );
		$this->assertSame( array( 'description' => 'Vanity, connection on the left' ), $li );
		$this->assertSame( '', ZEST_Side_Notes::prompt_block() );
		$say = ZEST_Side_Notes::prompt_block( self::on() );
		$this->assertStringContainsString( '"s1": Water connection', $say );
		$this->assertStringContainsString( 'as seen from front', $say );
	}

	public function test_the_side_is_kept_for_the_team_and_taken_off_the_customers_words(): void {
		$li = ZEST_Side_Notes::line( array( 'description' => 'Vanity', 'sub_description' => 'White, kitchen sink connection on the right, two basins' ), self::on() );
		$this->assertSame( 'White two basins', $li['sub_description'] );
		$this->assertSame( array( 'right', 'left', 'worked out' ), array( $li['side']['notes'][0]['side'], $li['side']['notes'][0]['opposite'], $li['side']['notes'][0]['from'] ) );
		$this->assertSame( 'Water connection: right (as seen from front) - Drain: left (on the other side)', $li['side']['text'] );
		foreach ( array( 'Vanity, left-hand inlet', 'Vanity, left inlet', 'Vanity, right-hand (from the back)' ) as $said ) {
			$got = ZEST_Side_Notes::line( array( 'description' => $said ), self::on() );
			$this->assertSame( 'Vanity', $got['description'], $said );
			$this->assertSame( 'left', $got['side']['notes'][0]['side'], $said );
		}
		$long = ZEST_Side_Notes::line( array( 'description' => 'Vanity', 'sub_description' => "Two basins,\nwhite  oak," ), self::on() );
		$this->assertSame( "Two basins,\nwhite  oak,", $long['sub_description'], 'a text that says no side stays as it is' );
	}

	public function test_a_side_seen_from_the_other_place_is_turned_round(): void {
		$li = ZEST_Side_Notes::line( array( 'description' => 'Vanity', 'sides' => self::asked( 'left', array( 'seen_from' => 'back' ) ) ), self::on() );
		$n  = $li['side']['notes'][0];
		$this->assertSame( array( 'right', 'left', 'back', 'left' ), array( $n['side'], $n['said'], $n['view'], $n['opposite'] ) );
		$this->assertStringContainsString( 'left as seen from back (right from front)', $li['side']['text'] );
	}

	public function test_the_second_part_only_on_the_businesss_items_and_a_disagreement_is_flagged(): void {
		$plain = ZEST_Side_Notes::line( array( 'description' => 'Shower', 'sides' => self::asked( 'left' ) ), self::on() );
		$this->assertSame( '', $plain['side']['notes'][0]['opposite'], 'it has none' );
		$none = ZEST_Side_Notes::line( array( 'description' => 'Vanity', 'sides' => self::asked( 'left' ) ), self::on( array() ) );
		$this->assertSame( '', $none['side']['notes'][0]['opposite'], 'the business names no item with one' );
		$clash = ZEST_Side_Notes::line( array( 'description' => 'Vanity', 'notes' => 'drain on the left', 'sides' => self::asked( 'left' ) ), self::on() );
		$this->assertTrue( $clash['side']['notes'][0]['conflict'] );
		$this->assertStringContainsString( 'CHECK', $clash['side']['text'] );
		$this->assertSame( '', $clash['notes'] );
	}

	public function test_two_things_with_a_side_are_kept_apart(): void {
		$two = ZEST_Side_Notes::clean( array(
			array( 'name' => 'Socket', 'words' => array( 'socket' ) ),
			array( 'name' => 'Switch', 'words' => array( 'switch' ) ),
		) );
		$li = ZEST_Side_Notes::line( array( 'description' => 'Cabinet', 'notes' => 'socket left, switch on the right, right-hand lane' ), $two );
		$this->assertSame( 'Socket: left (as seen from front). Switch: right (as seen from front)', $li['side']['text'] );
		$this->assertStringContainsString( 'right-hand lane', $li['notes'], 'a hand alone names neither of two' );
	}

	public function test_a_location_line_is_never_read(): void {
		$li = ZEST_Side_Notes::line( array( 'description' => 'Location', 'sub_description' => 'Exampleton - left hand side street' ), self::on() );
		$this->assertSame( array( 'description' => 'Location', 'sub_description' => 'Exampleton - left hand side street' ), $li );
	}

	public function test_a_list_that_cannot_be_read_is_refused(): void {
		$this->assertSame( array(), ZEST_Side_Notes::clean( array() ) );
		foreach ( array( 'x', array( 'x' ), array( array( 'name' => 'Socket' ) ), array( array( 'name' => 'Socket', 'words' => array( '<b>' ) ) ), array( array( 'name' => 'Socket', 'words' => array( 'socket' ), 'seen_from' => array( 'front' ) ) ), array( array( 'name' => 'Socket', 'words' => array( 'socket' ), 'opposite' => array( 'words' => array( 'x' ) ) ) ), array_fill( 0, 6, array( 'name' => 'Socket', 'words' => array( 'socket' ) ) ) ) as $bad ) {
			$this->assertNull( ZEST_Side_Notes::clean( $bad ) );
		}
	}

	public function test_what_a_stored_line_keeps_is_read_from_its_side_only(): void {
		$this->assertSame( 'Tap: left', ZEST_Side_Notes::text( array( 'side' => array( 'text' => ' Tap: left ' ) ) ) );
		foreach ( array( array( 'side' => 'left' ), array( 'side' => array( 'text' => array() ) ), array(), null ) as $li ) {
			$this->assertSame( '', ZEST_Side_Notes::text( $li ) );
		}
	}

	/* ── measurements ─────────────────────────────────────────────────── */

	public function test_the_usual_place_is_the_one_named_first(): void {
		foreach ( array( array( 'front', 'back' ), array( 'back', 'front' ), array( 'top', 'underneath' ) ) as $from ) {
			$cfg = ZEST_Side_Notes::clean( array( array( 'name' => 'Tap', 'words' => array( 'tap' ), 'seen_from' => $from ) ) );
			$this->assertSame( $from, $cfg[0]['seen_from'] );
			$li = ZEST_Side_Notes::line( array( 'description' => 'Sink', 'notes' => "tap on the left (from the {$from[1]})" ), $cfg );
			$this->assertSame( 'right', $li['side']['notes'][0]['side'], 'turned round for the usual place, ' . $from[0] );
			$this->assertSame( 'left', ZEST_Side_Notes::line( array( 'description' => 'Sink', 'notes' => 'tap on the left' ), $cfg )['side']['notes'][0]['side'] );
		}
	}

	public function test_what_a_part_is_on_goes_with_its_side_and_a_product_stays(): void {
		$cfg = ZEST_Side_Notes::clean( array( array( 'name' => 'Tap', 'words' => array( 'tap' ), 'on' => array( 'sink', 'kitchen sink' ) ) ) );
		$this->assertSame( 'Oak top', ZEST_Side_Notes::line( array( 'description' => 'Lamp', 'notes' => 'Oak top, kitchen sink tap left' ), $cfg )['notes'] );
		$this->assertSame( 'kitchen sink', ZEST_Side_Notes::line( array( 'description' => 'Lamp', 'notes' => 'right-hand kitchen sink' ), $cfg )['notes'], 'the words that name what is sold are not taken' );
	}

	public function test_the_block_has_no_money_and_no_line_of_its_own(): void {
		$items = array(
			array( 'description' => 'Location', 'sub_description' => '1 Example Way' ),
			array( 'description' => 'Example widget $450', 'sub_description' => "Two parts\nEstimate #: 9999", 'dimensions' => '12 x 24', 'quantity' => 2 ),
			array( 'description' => 'Gadget', 'quantity' => 0 ),
			array( 'description' => 'Example gadget', 'notes' => 'Paint first', 'side' => array( 'text' => 'Socket: left' ) ),
		);
		$rows = ZEST_Added_Measurements::note_item_lines( $items );
		$this->assertCount( 2, $rows );
		$this->assertStringNotContainsString( '$', $rows[0] );
		$this->assertStringNotContainsString( "\nEstimate", $rows[0], 'a model\'s words never start a line of their own' );
		$this->assertStringContainsString( '[12 x 24]', $rows[0] );
		$this->assertStringContainsString( "\u{00D7} 2", $rows[0] );
		$this->assertStringContainsString( 'Team: Socket: left', $rows[1] );
		$note = ZEST_Added_Measurements::build_note( array( 'est_num' => '1042', 'customer_name' => 'Morgan Example' ), $items );
		$this->assertStringContainsString( ZEST_Added_Measurements::ADDED_MARKER, strtok( $note, "\n" ) );
		$this->assertStringContainsString( 'Estimate #: 1042', $note );
		$this->assertSame( '', ZEST_Added_Measurements::build_note( array( 'est_num' => '1042' ), array( $items[0] ) ), 'nothing measured' );
		$this->assertSame( '', ZEST_Added_Measurements::build_note( array( 'est_num' => '' ), $items ) );
	}

	public function test_a_lead_is_this_estimates_only_on_evidence(): void {
		$this->assertTrue( ZEST_Added_Measurements::text_names_estimate( 'Estimate #: 1042', '1042' ) );
		$this->assertFalse( ZEST_Added_Measurements::text_names_estimate( 'Estimate #: 10423', '1042' ), 'the number ends there' );
		$fields = array( 'cf_9' );
		$this->assertTrue( ZEST_Added_Measurements::lead_matches( array( 'customFields' => array( 'cf_9' => '01042' ) ), '1042', '', $fields )['ok'] );
		$other = array( 'customFields' => array( 'cf_9' => '2000' ), 'notes' => array( 'Estimate #: 1042' ), 'contacts' => array( array( 'id' => 7 ) ) );
		$this->assertFalse( ZEST_Added_Measurements::lead_matches( $other, '1042', '7', $fields )['ok'], 'a lead naming another estimate is that estimate\'s' );
		$this->assertTrue( ZEST_Added_Measurements::lead_matches( array( 'notes' => array( array( 'body' => 'est 1042 sent' ) ) ), '1042' )['ok'] );
		$this->assertTrue( ZEST_Added_Measurements::lead_matches( array( 'contacts' => array( array( 'id' => 7 ) ) ), '1042', '7' )['ok'] );
		$this->assertFalse( ZEST_Added_Measurements::lead_matches( array( 'contacts' => array( array( 'id' => 8 ) ) ), '1042', '7' )['ok'] );
		$this->assertFalse( ZEST_Added_Measurements::lead_matches( array(), '1042' )['ok'] );
		$this->assertTrue( ZEST_Added_Measurements::lead_matches( array( 'customFields' => array( array( 'name' => 'Estimate number', 'value' => '1042' ) ) ), '1042', '', array( 'Estimate number' ) )['ok'] );
	}
}
