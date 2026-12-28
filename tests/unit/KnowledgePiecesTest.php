<?php
/**
 * A long text cut into pieces (ZKV_Indexer::split_into_chunks()), each made ready for its reader (ZKV_Words): nothing of it
 * vanishes at a cut. Every sentence and every row stands whole in one of the pieces, in scripts without blanks between the
 * words and in every kind of list too, and a very long text is cut in seconds.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-file-text.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-words.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-indexer.php';

final class KnowledgePiecesTest extends Zdz_Road_Case {

	protected function setUp(): void {
		parent::setUp();
		ZKV_Words::$coder = $this->coder;
	}

	protected function tearDown(): void {
		ZKV_Words::$coder = null;
		parent::tearDown();
	}

	/** The pieces of a text as their reader gets them. */
	private static function pieces( string $text, bool $prices = false, int $size = 2000, int $overlap = 200 ): array {
		$all  = ZKV_Indexer::split_into_chunks( $text, $size, $overlap );
		$last = count( $all ) - 1;
		$out  = array();
		foreach ( $all as $i => $p ) { $out[] = ZKV_Words::ready( trim( $p ), $prices, $i > 0, $i < $last ); }
		return $out;
	}

	/** Which of these stand whole in no piece. */
	private static function lost( array $units, array $pieces ): array {
		$bare = static function ( $s ) { return (string) preg_replace( '/[\s|]+/u', '', (string) $s ); };
		$all  = implode( "\x01", array_map( $bare, $pieces ) );
		return array_values( array_filter( $units, static function ( $u ) use ( $all, $bare ) { return false === strpos( $all, $bare( $u ) ); } ) );
	}

	public static function scripts(): array {
		return array(
			'Chinese'       => array( '第%d句：这盏灯的价格是一百二十元，两周内到货。', '' ),
			'Japanese'      => array( '第%d文：このランプの価格は百二十円で、二週間以内に届きます。', '' ),
			'Thai'          => array( 'ข้อ%dโคมไฟนี้ราคาหนึ่งร้อยยี่สิบบาทและจะมาถึงภายในสองสัปดาห์', ' ' ),
			'Khmer'         => array( 'ទី%dចង្កៀងនេះមានតម្លៃមួយរយម្ភៃហើយនឹងមកដល់ក្នុងរយៈពេលពីរសប្តាហ៍។', '' ),
			'Lao'           => array( 'ຂໍ້%dໂຄມໄຟນີ້ລາຄາໜຶ່ງຮ້ອຍຊາວ', "\n" ),
			'English'       => array( 'Sentence %d: this lamp costs one hundred and twenty.', ' ' ),
			'long English'  => array( 'Sentence %d: this lamp, which hangs over the table in the hall, costs one hundred and twenty, comes within two weeks, has a shade in white or in green, takes three bulbs, is made to order by hand in our own workshop, and goes back when it does not fit, at no cost to whoever bought it.', ' ' ),
			'German'        => array( 'Satz %d: Die Deckenleuchtenaufhängevorrichtung kostet hundertzwanzig und kommt in zwei Wochen.', ' ' ),
			'lines of text' => array( "Sentence %d: this lamp costs\none hundred and twenty, and it comes\nwithin two weeks to the shop.", "\n" ),
		);
	}

	/** @dataProvider scripts */
	public function test_every_sentence_is_whole_in_a_piece( string $form, string $between ): void {
		$units = array_map( static function ( $n ) use ( $form ) { return sprintf( $form, $n ); }, range( 1001, 1500 ) );
		$text  = implode( $between, $units );
		foreach ( array( array( 2000, 200 ), array( 12000, 500 ) ) as $how ) {
			$pieces = self::pieces( $text, false, ...$how );
			$this->assertGreaterThan( 1, count( $pieces ) );
			$this->assertSame( array(), self::lost( $units, $pieces ), implode( ', ', $how ) );
			foreach ( array_slice( $pieces, 0, -1 ) as $p ) { $this->assertGreaterThan( 0.5 * strlen( $text ) / count( $pieces ), strlen( $p ), 'no piece is left nearly empty' ); }
		}
		// Pieces as they were kept before: cut anywhere, 200 characters twice. No word of the text is in none of them.
		$bare = static function ( $s ) { return (string) preg_replace( '/\s+/u', '', $s ); };
		$had  = $bare( $text );
		$upto = 0;
		for ( $at = 0, $n = mb_strlen( $text, 'UTF-8' ); $at < $n; $at += 1700 ) {
			$p     = $bare( ZKV_Words::ready( mb_substr( $text, $at, 1900, 'UTF-8' ), false, $at > 0, $at + 1900 < $n ) );
			$where = strpos( $had, $p );
			$this->assertNotFalse( $where );
			$this->assertLessThanOrEqual( $upto, $where, 'nothing between two pieces' );
			$upto = $where + strlen( $p );
		}
		$this->assertGreaterThan( strlen( $had ) - 10, $upto );
	}

	public static function lists(): array {
		return array(
			'semicolons'          => array( 'A%d;Messinglampe;12,50;Stk' ),
			'commas'              => array( 'A%d,brass-lamp,12.50,each' ),
			'quoted'              => array( '"A%d","Lamp, brass","12.50","ea"' ),
			'tabs'                => array( "A%d\tLampe Messing\t1.250,00\tStk" ),
			'bars'                => array( 'A%d | Lampe Messing | 1.250,00 | Stk' ),
			'long, semicolons'    => array( 'A%d;Hängeleuchte aus massivem Messing mit weißem Glasschirm, Höhe 90 cm, mit 3 Lampen, auf Bestellung in zwei Wochen, ohne Montage;1.250,00;Stk;7 Tage;Halle 3;Fach 12' ),
			'very long, tabs'     => array( "A%d\t" . 'Pendant lamp in solid brass with a white glass shade, 36 in high, with 3 bulbs. Made to order in two weeks. It can be hung over a table, in a hall, or over the stairs, and comes with a chain of 6 ft that is cut to length in the shop, two screws, and a drawing' . "\t\$1,250.00\teach" ),
			'words and a price'   => array( 'Lamp model A%d brass 120.50' ),
			'a unit at the end'   => array( 'A%d Lampe Messing 12,50 EUR / Stk' ),
			'the price first'     => array( '12.50 A%d brass lamp' ),
			'long, a price'       => array( 'A%d Pendant lamp in solid brass with a white glass shade, 36 in high, with 3 bulbs, made to order in two weeks - $1,250.00 each' ),
			'Chinese'             => array( 'A%d;黄铜吊灯;1250;个' ),
		);
	}

	/** @dataProvider lists */
	public function test_every_row_is_whole_in_a_piece( string $form ): void {
		$rows = array_map( static function ( $n ) use ( $form ) { return sprintf( $form, $n ); }, range( 1001, 1600 ) );
		foreach ( array( false, true ) as $prices ) {
			$this->assertSame( array(), self::lost( $rows, self::pieces( implode( "\n", $rows ), $prices ) ) );
			$this->assertSame( array(), self::lost( $rows, self::pieces( implode( "\r\n", $rows ), $prices, 12000, 500 ) ) );
		}
		// a long paragraph above a list, and one below it
		$prose = trim( str_repeat( 'This is how we price our lamps for shops and for homes. ', 60 ) );
		$text  = $prose . "\n" . implode( "\n", $rows ) . "\n" . $prose;
		$this->assertSame( array(), self::lost( $rows, self::pieces( $text ) ) );
	}

	/** The rows of a file with cells keep lines of their own, and no row begins or ends in the middle at a cut. */
	public function test_rows_with_cells_stay_apart(): void {
		$rows = array_map( static function ( $n ) { return 'A' . $n . ';Messinglampe;12,50;Stk'; }, range( 1001, 1600 ) );
		foreach ( self::pieces( implode( "\n", $rows ), true ) as $p ) {
			foreach ( explode( "\n", $p ) as $line ) { $this->assertMatchesRegularExpression( '/^A\d{4};Messinglampe;12,50;Stk(?: \|)?$/', $line ); }
		}
	}

	/** Rows with people in them: nothing of a person leaves where a list is cut, whatever keeps its cells apart. */
	public function test_people_in_a_list_are_coded_at_every_cut(): void {
		mt_srand( 5 );
		foreach ( array( ';', ',', "\t", ' | ' ) as $by ) {
			$rows = array();
			for ( $i = 0; $i < 300; $i++ ) { $rows[] = implode( $by, array( 1000 + $i, 'Alex Example', '14 Example Street', '555-555-0142', 'alex@example.com', 5 * mt_rand( 3, 90 ) ) ); }
			foreach ( self::pieces( implode( "\n", $rows ) ) as $p ) {
				$sent = (string) preg_replace( '/⟦[^⟧]*⟧/u', '▮', $this->coder->encode( $p ) );
				$this->assertDoesNotMatchRegularExpression( '/Alex|Example|0142|alex@/', $sent, $by );
			}
		}
	}

	/** Twenty megabytes are cut in seconds, and every piece is whole letters. */
	public function test_a_very_long_text_is_cut_in_seconds(): void {
		$text = '';
		for ( $i = 0; strlen( $text ) < 20 * 1048576; $i++ ) { $text .= "The $i lamp in brass costs 120.50 € and takes two weeks to come, with its shade in white or in green.\n"; }
		$began = microtime( true );
		$all   = ZKV_Indexer::split_into_chunks( $text, 2000, 200 );
		$this->assertLessThan( 20, microtime( true ) - $began );
		$this->assertGreaterThan( 10000, count( $all ) );
		$this->assertSame( 1, preg_match( '//u', $all[7000] ) );
		$this->assertStringContainsString( 'The ' . ( $i - 1 ) . ' lamp', end( $all ) );
	}
}
