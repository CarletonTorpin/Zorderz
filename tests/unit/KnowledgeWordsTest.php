<?php
/**
 * A document's words, made ready for the platform's coder (ZKV_Words), with the real coder:
 *
 *   - a name, a phone number, or a street over the end of a line, or at a cut, does not leave as it stands;
 *   - a table keeps its rows, and a price list its prices: neither reads like a street, a phone number, or a door's code;
 *   - a real code stays one.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-file-text.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-words.php';

final class KnowledgeWordsTest extends Zdz_Road_Case {

	const DETAILS = array( 'Alex Example', '14 Example Street', '1450 Example Ave', '(555) 555-0142', '555-555-0142', 'alex@example.com', 'Jordan Sample' );
	const LEFT    = '/Alex|Jordan|Example|Sample|0142|alex@/';

	protected function setUp(): void {
		parent::setUp();
		ZKV_Words::$coder = $this->coder;
	}

	protected function tearDown(): void {
		ZKV_Words::$coder = null;
		parent::tearDown();
	}

	/** What a model is sent of a text: "▮" for every code. */
	private function sent( string $text ): string {
		return (string) preg_replace( '/⟦[^⟧]*⟧/u', '▮', $this->coder->encode( $text ) );
	}

	public function test_a_detail_over_the_end_of_a_line_is_coded(): void {
		foreach ( array(
			"Letter to Alex\nExample about lamps"                              => 'Letter to ▮ about lamps',
			"Please come to 14\nExample Street on Friday at 9\nand bring 2"    => 'Please come to ▮ on Friday at 9 and bring 2',
			"Bill to\n14\nExample\nStreet\nTotal 480"                          => 'Bill to ▮ Total 480',
			"Josephine\u{A0}Sample and Jor\u{AD}dan\r\nSample"                 => 'Josephine ▮ and ▮',
		) as $in => $out ) {
			$this->assertSame( $out, $this->sent( ZKV_Words::ready( $in ) ) );
		}
	}

	/** Made-up letters, cut into lines anywhere: out of none leaves more than out of the same letter on one line, and that is nothing. */
	public function test_letters_cut_into_lines_anywhere(): void {
		mt_srand( 7 );
		$pick   = static function ( array $a ) { return $a[ mt_rand( 0, count( $a ) - 1 ) ]; };
		$before = array( 'Please come to', 'The parcel for', 'Send it to', 'Bring 2 lamps to', 'Paid 480, and', 'He lives at', 'Total 1250, bill to', 'Seat 14, rug 40, for' );
		$after  = array( 'on Friday at 9.', 'about the 3 lamps', 'and bring 2', 'for 480', 'with 12 rugs 40', 'near the shop 7', 'tomorrow. Then 25 more' );
		foreach ( array( false, true ) as $prices ) {
			for ( $i = 0; $i < 300; $i++ ) {
				$text = '';
				for ( $k = mt_rand( 1, 4 ); $k > 0; $k-- ) { $text .= $pick( $before ) . ' ' . $pick( self::DETAILS ) . ' ' . $pick( $after ) . ' '; }
				$text = (string) preg_replace_callback( '/ /', static function () { return mt_rand( 0, 3 ) ? ' ' : "\n"; }, trim( $text ) );
				$this->assertDoesNotMatchRegularExpression( self::LEFT, $this->sent( ZKV_Words::ready( $text, $prices ) ), $text );
			}
		}
	}

	/** Pieces cut out of a longer text at any place. */
	public function test_what_a_cut_breaks_stays_behind(): void {
		mt_srand( 11 );
		$text = '';
		for ( $i = 0; $i < 60; $i++ ) { $text .= 'the parcel for ' . self::DETAILS[ $i % 7 ] . ' goes out by noon please '; }
		$raw = 0;
		for ( $i = 0; $i < 250; $i++ ) {
			$piece = substr( $text, mt_rand( 100, 1200 ), mt_rand( 350, 500 ) );
			$raw  += preg_match( self::LEFT, $this->sent( $piece ) );
			$ready = ZKV_Words::ready( $piece, false, true, true );
			$this->assertDoesNotMatchRegularExpression( self::LEFT, $this->sent( $ready ), $piece );
			$this->assertGreaterThan( 100, strlen( $ready ) );
		}
		$this->assertGreaterThan( 5, $raw, 'cut as they are, some would leave' );
		$this->assertSame( 'whole as it is', ZKV_Words::ready( 'whole as it is' ) );
		// a row at a cut goes whole: half of one is read for another's
		$this->assertSame( "Rug 90 |\nChair 70 |\nTable 60", ZKV_Words::ready( "amp 80\nRug 90\nChair 70\nTable 60\nBench 5", false, true, true ) );
	}

	public function test_a_table_keeps_its_rows(): void {
		foreach ( array(
			"Table Top 330\nTennis Court 310\nGarden Loop 290"       => "Table Top 330 |\nTennis Court 310 |\nGarden Loop 290",
			"Monitor 425\nDisk Drive 160\nCable 45"                     => "Monitor 425 |\nDisk Drive 160 |\nCable 45",
			"Lamps\nTable lamp 45\nWall lamp 60\nAlex\nExample 20"      => "Lamps\nTable lamp 45 |\nWall lamp 60 |\n▮ 20",
			"Lamp | 330\nTennis Court | 310\nRug | 80"                 => "Lamp | 330 |\nTennis Court | 310 |\nRug | 80",
			"Single\n620\n680\n1040\nDouble\n720"                     => "Single 620 |\n680 |\n1040 |\nDouble 720",
			'Single 620 680 1040 1180'                                => 'Single 620 | 680 | 1040 | 1180',
			"Seat 14\nExample Street 55\nLamp 12\nRug 40"             => "Seat ▮ 55 |\nLamp 12 |\nRug 40",   // it may be an address, so it is one
		) as $in => $out ) {
			$this->assertSame( $out, $this->sent( ZKV_Words::ready( $in ) ) );
		}
	}

	public function test_a_price_list_keeps_its_prices_and_a_code_stays_one(): void {
		foreach ( array(
			"Shed door: 140\nSide gate 360\nGarage: 1,250.00"          => "Shed door: | 140 |\nSide gate | 360 |\nGarage: 1,250.00",
			"Alarm 245\nKeypad 219"                                   => "Alarm | price 245 |\nKeypad | price 219",
			'Single 620 680 1040'                                     => 'Single 620 | 680 | 1040',
			'Lamp 140.0000'                                           => 'Lamp 140.00',
			"Table Top 330\nTennis Court 310"                           => "Table Top 330 |\nTennis Court 310",
			'call 555 555 0142'                                       => 'call ▮',
			"Shed door: 140\nGate code 4821\nLamp 90"                  => "Shed door: | 140 |\n[gate code sealed] |\nLamp 90",
			'The side gate opens with code 4821, please.'             => 'The side gate opens with [gate code sealed], please.',
			"Alex Example\n555-555-0142\nLamp 90\nRug 40"             => "▮ ▮ |\nLamp 90 |\nRug 40",
		) as $in => $out ) {
			$this->assertSame( $out, $this->sent( ZKV_Words::ready( $in, true ) ) );
		}
		// made-up lists of the worst kind: every price is there, in its order
		mt_srand( 3 );
		$goods = array( 'Table Top', 'Tennis Court', 'Shed door', 'Side gate', 'Garage', 'Alarm', 'Keypad', 'Lamp', 'Disk Drive', 'Entry lock', 'Corner Court', 'Table, round' );
		for ( $i = 0; $i < 150; $i++ ) {
			$rows = array();
			for ( $k = mt_rand( 3, 9 ), $n = mt_rand( 1, 4 ), $how = mt_rand( 0, 2 ); $k > 0; $k-- ) {
				$row = $goods[ mt_rand( 0, 11 ) ] . ( 1 === $how ? ':' : '' );
				for ( $q = 0, $p = 5 * mt_rand( 4, 199 ); $q < $n; $q++, $p += 5 * mt_rand( 1, 10 ) ) { $row .= ( 2 === $how ? ' | ' : ' ' ) . $p; }
				$rows[] = $row;
			}
			$list = implode( "\n", $rows );
			preg_match_all( '/\d+/', $list, $had );
			preg_match_all( '/\d+/', $this->sent( ZKV_Words::ready( $list, true ) ), $has );
			$this->assertSame( $had[0], $has[0], $list );
		}
	}

	/** Thousands of numbers, and a text in another script: none is emptied. */
	public function test_nothing_is_emptied(): void {
		$this->assertStringContainsString( ' 3000 ', ZKV_Words::ready( implode( ' ', range( 100, 5100 ) ) ) );
		$this->assertStringContainsString( 'Лампа', ZKV_Words::ready( str_repeat( "Лампа и абажур\n", 3000 ), false, true, true ) );
		$this->assertSame( '', ZKV_Words::ready( "\u{FEFF}" ) );
	}
}
