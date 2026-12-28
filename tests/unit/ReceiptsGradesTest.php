<?php
/**
 * Receipts: a material that comes in more than one grade or colour (ZRCPT_Grades).
 *
 *   - what a card may say about them, and what is refused (a number alone is no word for a grade);
 *   - where the answer comes from, in order: picked, cut, the lines, the notes, the usual one the business named;
 *   - two grades: the main one's rows on the card, both on a second one;
 *   - every place agrees: the rows, the second card, the sentence about the colour;
 *   - nothing is guessed: with no answer the rows that depend on it are left out, and the reviewer is told;
 *   - a card without them prints what it always printed.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/class-zrcpt-sanitize.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/class-zrcpt-writer.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/class-zrcpt-receipt-builder.php';

final class ReceiptsGradesTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_options']['zrcpt_cards'], $GLOBALS['zdz_test_options']['zrcpt_wording'] );
	}
	protected function tearDown(): void {
		$this->setUp();
	}

	private static function row( string $label, string $value ): array {
		return array( 'label' => $label, 'value' => $value, 'url' => '' );
	}

	/** A shelf board in two grades and three colours. */
	private static function raw( array $over = array() ): array {
		return $over + array(
			'title'          => 'Example board',
			'match'          => array( 'board' ),
			'specifications' => array( self::row( 'Material', 'Oak' ), self::row( 'Finish', 'Clear oil' ), self::row( 'Thickness', '10 mm' ), self::row( 'Made in', 'Sampletown' ) ),
			'grades'         => array(
				array( 'id' => 'Light', 'match' => array( 'light board', 'board 10' ), 'specifications' => array( self::row( 'thickness', '10 mm' ), self::row( 'Bears', '20 kg' ) ) ),
				array( 'id' => 'heavy', 'title' => 'Heavy duty', 'match' => array( 'heavy board' ), 'specifications' => array( self::row( 'Thickness', '20 mm' ), self::row( 'Bears', '60 kg' ) ), 'details' => array( self::row( 'Tested', 'Twice' ) ) ),
			),
			'usual_grade'    => 'light',
			'colours'        => array(
				array( 'id' => 'clear', 'match' => array( 'clear' ), 'specifications' => array( self::row( 'Finish', 'Clear oil' ) ) ),
				array( 'id' => 'grey', 'match' => array( 'grey', 'gray' ), 'specifications' => array( self::row( 'Finish', 'Grey oil' ) ) ),
				array( 'id' => 'white', 'match' => array( 'white' ), 'specifications' => array( self::row( 'Finish', 'White oil' ) ) ),
			),
			'usual_colour'   => 'clear',
		);
	}

	private static function card( array $over = array() ): array {
		$c = ZRCPT_Receipt_Builder::card( self::raw( $over ), $why );
		self::assertIsArray( $c, (string) $why );
		return $c;
	}

	private static function decide( array $pick, array $cut, string $lines, string $notes = '', array $over = array() ): array {
		$cut += array( 'grade' => array(), 'color' => array() );
		$d    = ZRCPT_Grades::decide( self::card( $over ), $pick, $cut, $lines, $notes );
		return array( implode( '+', $d['grades'] ), $d['grade_from'], $d['colour'], $d['colour_from'] );
	}

	/* ── what a card may say ──────────────────────────────────────────────── */

	public function test_a_card_with_grades_is_read(): void {
		$c = self::card();
		$this->assertSame( array( 'light', 'heavy' ), array_column( $c['grades'], 'id' ), 'names are compared in lower case' );
		$this->assertSame( array( 'Light', 'Heavy duty' ), array_column( $c['grades'], 'title' ), 'one without a title is called by its name' );
		$this->assertSame( 'light', $c['usual_grade'] );
		$this->assertSame( $c, ZRCPT_Receipt_Builder::card( $c ), 'what is kept reads the same again' );
	}

	public function test_a_card_without_them_has_none_of_the_keys(): void {
		$c = ZRCPT_Receipt_Builder::card( array( 'title' => 'Lamp', 'always' => true ) );
		$this->assertSame( array(), array_intersect( ZRCPT_Grades::KEYS, array_keys( $c ) ), 'a pack applied before reads as unchanged' );
	}

	/** @dataProvider refused */
	public function test_what_is_refused( array $over, string $says ): void {
		$this->assertNull( ZRCPT_Receipt_Builder::card( self::raw( $over ), $why ) );
		$this->assertStringContainsString( $says, (string) $why );
	}
	public function refused(): array {
		return array(
			'a number alone'       => array( array( 'grades' => array( array( 'id' => 'heavy', 'match' => array( '75' ) ) ), 'usual_grade' => '' ), '"75" is a number alone' ),
			'no name'              => array( array( 'grades' => array( array( 'title' => 'Heavy' ) ) ), 'needs an id' ),
			'a name of digits'     => array( array( 'grades' => array( array( 'id' => '75' ) ) ), 'needs an id' ),
			'the same one twice'   => array( array( 'grades' => array( array( 'id' => 'heavy' ), array( 'id' => 'Heavy' ) ) ), 'there twice' ),
			'a usual one not in it' => array( array( 'usual_grade' => 'medium' ), '"medium" is not in the list' ),
			'usual without a list' => array( array( 'colours' => array() ), 'not in the list' ),
			'a key it does not have' => array( array( 'grades' => array( array( 'id' => 'heavy', 'rating' => 'A' ) ), 'usual_grade' => '' ), '"heavy" has no "rating"' ),
			'details of a colour'  => array( array( 'colours' => array( array( 'id' => 'grey', 'details' => array() ) ), 'usual_colour' => '' ), '"grey" has no "details"' ),
			'no list'              => array( array( 'grades' => 'heavy' ), 'grades is a list' ),
			'too many'             => array( array( 'grades' => array_map( static function ( $n ) { return array( 'id' => 'g' . $n ); }, range( 1, 7 ) ) ), 'at most 6' ),
		);
	}

	/* ── which grade ──────────────────────────────────────────────────────── */

	/** @dataProvider grades */
	public function test_where_the_grade_comes_from( array $pick, array $cut, string $lines, string $notes, string $grades, string $from ): void {
		$this->assertSame( array( $grades, $from ), array_slice( self::decide( $pick, array( 'grade' => $cut ), $lines, $notes ), 0, 2 ) );
	}
	public function grades(): array {
		return array(
			'nothing says it: the usual one'       => array( array(), array(), 'Board', '', 'light', 'usual' ),
			'the line says it'                     => array( array(), array(), 'Heavy board, 3', '', 'heavy', 'lines' ),
			'a note says it'                       => array( array(), array(), 'Board', 'he wants the heavy board', 'heavy', 'notes' ),
			'a size is no grade'                   => array( array(), array(), 'Board 75 x 98, 75 pieces', 'heavy traffic', 'light', 'usual' ),
			'what was cut'                         => array( array(), array( 'heavy' ), 'Board', '', 'heavy', 'cut' ),
			'cut in the usual one, by Prep\'s word' => array( array(), array( '' ), 'Board', '', 'light', 'cut' ),
			'cut in two: both, the most first'     => array( array(), array( 'heavy', '' ), 'Board', '', 'heavy+light', 'cut' ),
			'the invoice names two'                => array( array(), array(), 'Light board, and heavy board for the hall', '', 'light+heavy', 'lines' ),
			'the invoice names two, the shop cut one of them' => array( array(), array( 'heavy' ), 'Light board, and heavy board for the hall', '', 'heavy+light', 'differ' ),
			'the shop cut two, the invoice names one' => array( array(), array( 'heavy', '' ), 'Heavy board', '', 'heavy+light', 'cut' ),
			'the notes name two, the invoice one: both' => array( array(), array(), 'Heavy board', 'light board above, heavy board below', 'heavy+light', 'differ' ),
			'the notes name two, nothing else one' => array( array(), array(), 'Board', 'light board or heavy board?', 'light+heavy', 'differ' ),
			'the invoice against the shop: both'   => array( array(), array( '' ), 'Heavy board', '', 'light+heavy', 'differ' ),
			'the notes against the invoice: both'  => array( array(), array(), 'Heavy board', 'she asked about the light board first', 'heavy+light', 'differ' ),
			'the notes against what was cut: both' => array( array(), array( 'heavy' ), 'Board', 'she asked about the light board first', 'heavy+light', 'differ' ),
			'all three, and two of them agree'     => array( array(), array( 'heavy' ), 'Heavy board', 'light board', 'heavy+light', 'differ' ),
			'a pick settles it'                    => array( array( 'grade' => 'heavy', 'also' => '', 'colour' => '' ), array( '' ), 'Heavy board', 'light board', 'heavy', 'picked' ),
			'cut in one the card has not: not even the usual one' => array( array(), array( 'marine' ), 'Board', '', '', '' ),
			'what was not used'                    => array( array(), array(), 'Heavy board', 'not the light board', 'heavy', 'lines' ),
			'what was taken away'                  => array( array(), array(), 'Remove the old light board, install heavy board', '', 'heavy', 'lines' ),
			'only what was not used: not the usual one either' => array( array(), array(), 'Board', 'no light board', '', '' ),
			'a word inside a word of another alphabet' => array( array(), array(), "Board, heavy board\u{0901}", '', 'light', 'usual' ),
			'a grade of the shop the card has not' => array( array(), array( 'marine' ), 'Heavy board', '', 'heavy', 'lines' ),
			'a pick wins over everything'          => array( array( 'grade' => 'light', 'also' => '', 'colour' => '' ), array( 'heavy' ), 'Heavy board', 'heavy board', 'light', 'picked' ),
			'two picked, the first is the main one' => array( array( 'grade' => 'heavy', 'also' => 'light', 'colour' => '' ), array(), 'Board', '', 'heavy+light', 'picked' ),
		);
	}

	public function test_the_usual_one_is_never_assumed_unless_the_business_named_it(): void {
		$none = array( 'usual_grade' => '', 'usual_colour' => '' );
		$this->assertSame( array( '', '', '', '' ), self::decide( array(), array(), 'Board', '', $none ) );
		$this->assertSame( array( '', '', '', '' ), self::decide( array(), array( 'grade' => array( '' ) ), 'Board', '', $none ), 'Prep\'s usual one is not told apart then' );
		$this->assertSame( array( 'heavy', 'lines', 'grey', 'said' ), self::decide( array(), array(), 'Grey heavy board', '', $none ) );
	}

	/* ── which colour ─────────────────────────────────────────────────────── */

	/** @dataProvider colours */
	public function test_where_the_colour_comes_from( array $pick, array $cut, string $lines, string $notes, string $colour, string $from ): void {
		$this->assertSame( array( $colour, $from ), array_slice( self::decide( $pick, array( 'color' => $cut ), $lines, $notes ), 2 ) );
	}
	public function colours(): array {
		return array(
			'nothing says it'                          => array( array(), array(), 'Board', '', 'clear', 'usual' ),
			'a line'                                   => array( array(), array(), 'Board, gray', '', 'grey', 'said' ),
			'another one counts before the usual one'  => array( array(), array(), 'Board, clear', 'she changed it to white', 'white', 'said' ),
			'the usual one, when only it is named'     => array( array(), array(), 'Board, clear', '', 'clear', 'said' ),
			'what was cut wins over the words'         => array( array(), array( 'white' ), 'Grey board', '', 'white', 'cut' ),
			'cut in two: the words say'                => array( array(), array( 'white', 'clear' ), 'White board', '', 'white', 'said' ),
			'cut in two, and the words name a third'  => array( array(), array( 'white', 'clear' ), 'Grey board', '', '', '' ),
			'a colour that was not used'               => array( array(), array(), 'Grey board', 'she does not want white', 'grey', 'said' ),
			'cut in two, and no word: not stated'      => array( array(), array( 'white', 'clear' ), 'Board', '', '', '' ),
			'cut in one the card has not: not stated'  => array( array(), array( 'red' ), 'Board', '', '', '' ),
			'two other ones named: not stated'         => array( array(), array(), 'Grey board', 'white board', '', '' ),
			'picked'                                   => array( array( 'grade' => '', 'also' => '', 'colour' => 'grey' ), array( 'white' ), 'White board', '', 'grey', 'picked' ),
		);
	}

	/* ── what somebody picked ─────────────────────────────────────────────── */

	public function test_what_was_picked(): void {
		$cards = array( self::card(), ZRCPT_Receipt_Builder::card( array( 'title' => 'Lamp', 'always' => true ) ) );
		$k     = ZRCPT_Grades::key( $cards[0] );
		$this->assertSame( array( $k ), array_column( ZRCPT_Grades::choices( $cards ), 'key' ), 'only a material that has any is asked for' );
		$this->assertSame( array(), ZRCPT_Grades::picks( array(), $cards ) );
		$this->assertSame( array(), ZRCPT_Grades::picks( 'x', $cards ) );
		$this->assertSame( array(), ZRCPT_Grades::picks( array( $k => array( 'grade' => '', 'also' => '', 'colour' => '' ), 'other' => array( 'grade' => 'x' ) ), $cards ) );
		$this->assertSame( array( $k => array( 'grade' => 'heavy', 'also' => 'light', 'colour' => 'grey' ) ), ZRCPT_Grades::picks( array( $k => array( 'grade' => 'heavy', 'also' => 'light', 'colour' => 'grey' ) ), $cards ) );
		$this->assertSame( array( $k => array( 'grade' => 'heavy', 'also' => '', 'colour' => '' ) ), ZRCPT_Grades::picks( array( $k => array( 'grade' => 'heavy', 'also' => 'heavy' ) ), $cards ), 'the same one twice is one' );
		$this->assertSame( array( $k => array( 'grade' => 'light', 'also' => '', 'colour' => '' ) ), ZRCPT_Grades::picks( array( $k => array( 'also' => 'light' ) ), $cards ), 'a second one without a first is the first' );
		$this->assertNull( ZRCPT_Grades::picks( array( $k => array( 'grade' => 'marine' ) ), $cards ), 'one that is no longer there: said, never made on Auto' );
		$this->assertNull( ZRCPT_Grades::picks( array( $k => array( 'colour' => 'heavy' ) ), $cards ) );
	}

	/* ── on the page ──────────────────────────────────────────────────────── */

	private static function made( array $over ): array {
		$r = ZRCPT_Receipt_Builder::build( $over + array(
			'install_date' => 'March 3rd, 2026', 'address' => '12 Example Lane, Springfield', 'count' => 3, 'count_words' => '3 boards', 'units' => 'boards',
			'lines'        => array( array( 'name' => 'Boards', 'description' => 'For the hall', 'qty' => '3' ) ), 'photo_urls' => array( 'https://example.com/a.jpg' ),
		) );
		self::assertIsArray( $r );
		return $r + array( 'html' => ZRCPT_Sanitize::clean( (string) base64_decode( $r['html_base64'] ) ) );
	}

	/** The rows of the first card on the page: label => value. */
	private static function rows( string $html ): array {
		preg_match( '~<section class="zrcpt-card">.*?</section>~s', $html, $m );
		preg_match_all( '~<span class="label">([^<]*)</span><span class="value">([^<]*)</span>~', $m[0] ?? '', $r );
		return array_combine( $r[1], $r[2] );
	}

	public function test_the_rows_agree_with_the_grade_and_the_colour(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( self::raw() );
		$key = ZRCPT_Grades::key( self::card() );
		$r   = self::made( array( 'colour' => 'white', 'cut' => array( 'grade' => array( 'heavy' ), 'color' => array( 'white' ) ) ) );
		$this->assertSame( array( 'Material' => 'Oak', 'Finish' => 'White oil', 'Thickness' => '20 mm', 'Made in' => 'Sampletown', 'Bears' => '60 kg' ), self::rows( $r['html'] ), 'each row in its place, and the new one after them' );
		$this->assertStringContainsString( 'Material color: White.', $r['html'] );
		$this->assertStringNotContainsString( 'zrcpt-grades', $r['html'], 'one grade: no second card' );
		$this->assertSame( array( 'Heavy duty, White', array() ), array( $r['materials'][0]['text'], $r['materials'][0]['look'] ) );

		$r = self::made( array( 'colour' => 'white', 'cut' => array( 'grade' => array( 'heavy' ), 'color' => array( 'white' ) ), 'picks' => array( $key => array( 'grade' => 'light', 'also' => '', 'colour' => 'grey' ) ) ) );
		$this->assertSame( array( 'Grey oil', '10 mm', '20 kg' ), array( self::rows( $r['html'] )['Finish'], self::rows( $r['html'] )['thickness'], self::rows( $r['html'] )['Bears'] ) );
		$this->assertStringContainsString( 'Material color: Grey.', $r['html'], 'the sentence never names another colour than the rows' );
		$this->assertStringNotContainsString( 'White', $r['html'] );
	}

	public function test_two_grades_make_a_second_card(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( self::raw() );
		$r = self::made( array( 'cut' => array( 'grade' => array( 'heavy', '' ), 'color' => array( 'grey' ) ) ) );
		$this->assertSame( '20 mm', self::rows( $r['html'] )['Thickness'], 'the card has the rows of the main grade' );
		preg_match( '~<section class="zrcpt-card zrcpt-grades">.*?</section>~s', $r['html'], $m );
		$text = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( str_replace( '<', ' <', $m[0] ?? '' ) ) ) );
		$this->assertStringStartsWith( 'Example board: the grades used More than one grade of Example board was used on this job. The specifications above are those of the main one, Heavy duty.', $text );
		$this->assertStringContainsString( 'Main grade Heavy duty · Grey Thickness 20 mm Bears 60 kg Tested Twice Finish Grey oil Also used on this job Light · Grey thickness 10 mm Bears 20 kg Finish Grey oil', $text );
		$this->assertStringNotContainsString( 'Twice', (string) str_replace( $m[0], '', $r['html'] ), 'its details stand on the second card only' );
	}

	public function test_what_nobody_knows_is_left_out_and_said(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( self::raw( array( 'usual_grade' => '', 'usual_colour' => '' ) ) );
		$r = self::made( array() );
		$this->assertSame( array( 'Material' => 'Oak', 'Made in' => 'Sampletown' ), self::rows( $r['html'] ), 'no rating and no finish that may be another one\'s' );
		$w = ZRCPT_Receipt_Builder::warnings( $r, false );
		$this->assertCount( 2, $w );
		$this->assertStringContainsString( 'Example board: it is not clear which grade was used', $w[0] );
		$this->assertStringContainsString( 'which color was used', $w[1] );
	}

	/** A job whose papers name two grades: the shop cut the light one, the invoice and the notes name others. */
	private static function differing(): array {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( self::raw() );
		return self::made( array( 'cut' => array( 'grade' => array( '' ), 'color' => array() ), 'lines' => array( array( 'name' => 'Heavy board' ) ), 'notes' => 'light board and heavy board' ) );
	}

	public function test_sources_that_do_not_agree_are_both_printed_and_none_is_the_main_one(): void {
		$r = self::differing();
		$this->assertSame( 'Light and Heavy duty, Clear', $r['materials'][0]['text'] );
		$this->assertSame( array( 'Material', 'Finish', 'Made in' ), array_keys( self::rows( $r['html'] ) ), 'the card itself gives no rating that may be the other one\'s' );
		preg_match( '~<section class="zrcpt-card zrcpt-grades">.*?</section>~s', $r['html'], $m );
		$text = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( str_replace( '<', ' <', $m[0] ?? '' ) ) ) );
		$this->assertStringStartsWith( 'Example board: the grades on record Our records of this job name more than one grade of Example board: Light and Heavy duty. On record for this job', $text );
		$this->assertStringContainsString( 'On record for this job Light · Clear thickness 10 mm Bears 20 kg Finish Clear oil On record for this job Heavy duty · Clear Thickness 20 mm Bears 60 kg Tested Twice', $text );
		foreach ( array( 'was used', 'Main grade', 'Also used' ) as $claim ) {
			$this->assertStringNotContainsString( $claim, $text, 'it says what is on record, and does not claim that both were used' );
		}
	}

	public function test_who_is_told_which_record_says_what(): void {
		$r    = self::differing();
		$told = static function ( array $may ) use ( $r ): string {
			$w = ZRCPT_Receipt_Builder::warnings( $r, false, array(), $may );
			self::assertCount( 1, $w );
			return $w[0];
		};
		$this->assertSame( 'Example board: the records of this job do not name the same grade. The receipt prints each of them: Light and Heavy duty. The shop cut Light. The invoice says Heavy duty. The notes of the work say Light and Heavy duty. If only one was used, pick it and make the receipt again.', $told( array( 'shop' => true, 'notes' => true ) ) );
		$this->assertSame( 'Example board: the records of this job do not name the same grade. The receipt prints each of them: Light and Heavy duty. The invoice says Heavy duty. The notes of the work say Light and Heavy duty. An administrator sees which record says what. If only one was used, pick it and make the receipt again.', $told( array( 'shop' => false, 'notes' => true ) ), 'somebody who may not open the shop\'s records' );
		$this->assertSame( 'Example board: the records of this job do not name the same grade. The receipt prints each of them: Light and Heavy duty. The invoice says Heavy duty. An administrator sees which record says what. If only one was used, pick it and make the receipt again.', $told( array() ), 'nobody said who asks: only what stands on the invoice' );
	}

	public function test_a_single_record_that_is_not_open_to_somebody_is_not_named(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( self::raw() );
		$r = self::made( array( 'cut' => array( 'grade' => array( 'heavy' ), 'color' => array(), 'sure' => false ) ) );
		$this->assertStringContainsString( 'the shop\'s record of this customer says Heavy duty', ZRCPT_Receipt_Builder::warnings( $r, false, array(), array( 'shop' => true ) )[0] );
		$this->assertSame( array( 'Example board: a record that is not open to you says Heavy duty. Ask an administrator to look at it.' ), ZRCPT_Receipt_Builder::warnings( $r, false, array(), array( 'notes' => true ) ) );
	}

	public function test_what_is_kept_for_whoever_reviews_it_later_says_the_same(): void {
		$r    = self::differing();
		$kept = ZRCPT_Grades::to_keep( $r['materials'] );
		$this->assertSame( array( 'title', 'look' ), array_keys( $kept[0] ) );
		$may  = array( 'shop' => true, 'notes' => true );
		$this->assertSame( ZRCPT_Receipt_Builder::warnings( $r, false, array(), $may ), ZRCPT_Grades::checks( $kept[0], $may ) );
		$this->assertSame( array(), ZRCPT_Grades::to_keep( self::made( array( 'lines' => array( array( 'name' => 'Heavy board, grey' ) ) ) )['materials'] ), 'nothing to look at: nothing is kept' );
		$this->assertSame( array(), ZRCPT_Grades::checks( array( 'title' => 'x', 'look' => 'broken' ) ) );
	}

	/** What the receipt says of each material: title => "grades | colour"; and how much the reviewer is told of it. */
	private static function each( array $cards, array $lines, string $notes = '', array $cut = array() ): array {
		$out = array();
		foreach ( ZRCPT_Receipt_Builder::pick_cards( $cards, '', array(), implode( ' ', $lines ), $notes, array(), $cut, $lines ) as $c ) {
			$out[ $c['title'] ] = array( $c['told']['text'], count( ZRCPT_Grades::checks( $c['told'] ) ) );
		}
		return $out;
	}

	public function test_two_materials_on_one_job_each_have_their_own(): void {
		$two = array( self::card(), self::card( array( 'title' => 'Example glass', 'match' => array( 'glass' ), 'usual_grade' => '', 'usual_colour' => '',
			'grades' => array( array( 'id' => 'light', 'match' => array( 'light' ) ), array( 'id' => 'heavy', 'match' => array( 'heavy' ) ) ) ) ) );
		$this->assertSame( array( 'Example board' => array( 'Heavy duty, White', 0 ), 'Example glass' => array( 'Light, Grey', 0 ) ), self::each( $two, array( 'Heavy board, white', 'Glass, light, grey' ) ) );
		$this->assertSame( array( 'Example board' => array( 'Heavy duty, White', 0 ), 'Example glass' => array( '', 2 ) ), self::each( $two, array( 'Heavy board, white', 'Glass pane' ) ), 'the grade of one is not the other\'s' );
		$this->assertSame( array( 'Example board' => array( '', 2 ), 'Example glass' => array( '', 2 ) ), self::each( $two, array( 'Board', 'Glass pane' ), '', array( 'grade' => array( 'heavy' ), 'color' => array( 'white' ) ) ), 'the shop cut one of them, and nothing says which' );
		$this->assertSame( array( '', '' ), array_values( array_column( self::each( $two, array( 'Board', 'Glass pane', 'Heavy board, all of the glass white' ), '' ), 0 ) ), 'a line that names both' );
	}

	public function test_a_line_that_does_not_name_the_material_counts_last_and_is_pointed_out(): void {
		$one = array( self::card( array( 'grades' => array( array( 'id' => 'light', 'match' => array( 'light' ) ), array( 'id' => 'heavy', 'match' => array( 'heavy' ) ) ) ) ) );
		$this->assertSame( array( 'Example board' => array( 'Heavy, Clear', 0 ) ), self::each( $one, array( 'Board, heavy', 'Light fixture' ) ) );
		$this->assertSame( array( 'Example board' => array( 'Light, Clear', 1 ) ), self::each( $one, array( 'Board', 'Light fixture' ) ) );
		$this->assertSame( array( 'Example board' => array( 'Heavy, Clear', 1 ) ), self::each( $one, array( 'Board', 'Light fixture' ), '', array( 'grade' => array( 'heavy' ), 'color' => array() ) ), 'what was cut for this job is known, and that the invoice says something else somewhere is told' );
	}

	public function test_what_the_shop_cut_for_the_customer_and_not_surely_for_this_job(): void {
		$one  = array( self::card() );
		$that = array( 'grade' => array( 'heavy' ), 'color' => array( 'white' ), 'sure' => false );
		$this->assertSame( array( 'Example board' => array( 'Heavy duty, White', 1 ) ), self::each( $one, array( 'Board' ), '', $that ), 'said, and the reviewer looks' );
		$this->assertSame( array( 'Example board' => array( 'Light, Grey', 1 ) ), self::each( $one, array( 'Light board, grey' ), '', $that ), 'the invoice counts before another job\'s record' );
		$this->assertSame( array( 'Example board' => array( '', 2 ) ), self::each( $one, array( 'Board' ), '', array( 'doubt' => true ) ), 'their jobs were cut in more than one: not even the usual one' );
	}

	/** One board in "light" and "heavy", its words alone; what the receipt states of it, and the codes of what the reviewer is told. */
	private static function short( array $lines, string $notes, array $cut = array(), string $older = '', array $more = array() ): array {
		$plain = array( 'grades' => array( array( 'id' => 'light', 'match' => array( 'light' ) ), array( 'id' => 'heavy', 'match' => array( 'heavy' ) ) ), 'colours' => array(), 'usual_colour' => '' );
		$c     = ZRCPT_Receipt_Builder::pick_cards( array_merge( array( self::card( $plain ) ), $more ), '', array(), implode( ' ', $lines ), $notes, array(), $cut, $lines, $older )[0];
		return array( $c['told']['text'], array_keys( $c['told']['look']['look'] ?? array() ) );
	}

	/** @dataProvider unused */
	public function test_what_a_note_says_was_not_used_is_never_printed( string $note ): void {
		$this->assertSame( array( 'Heavy', array() ), self::short( array( 'Board, heavy' ), $note, array( 'grade' => array( 'heavy' ), 'color' => array() ) ) );
	}
	public function unused(): array {
		return array_map( static function ( $s ) { return array( $s ); }, array(
			'we did not use the light board', 'do not install light', "didn't use light board", 'not using light', 'not installing the light one', 'she does not want light', 'not the light board', 'no light board',
			'without the light one', 'instead of light', 'light was not used', 'light board: not used', 'changed from light to heavy', 'swapped light for heavy', 'replaced light with heavy', 'remove the old light board',
			'took off the light board, put on heavy', 'took out light', 'light board removed', 'light was out of stock', "the light one wasn't used", 'light declined', 'upgraded from the light to the heavy board',
		) );
	}

	public function test_what_was_used_is_not_taken_for_unused(): void {
		$cut = array( 'grade' => array( 'heavy' ), 'color' => array() );
		foreach ( array( 'light on the porch', 'no trouble. Light on the porch', 'old one out, new light board in', 'removed the old, installed light', 'not only heavy but light too', 'light installed, looks good' ) as $note ) {
			$this->assertSame( array( 'Heavy and Light', array( 'differ' ) ), self::short( array( 'Board, heavy' ), $note, $cut ), $note );
		}
	}

	public function test_a_note_about_another_material_is_not_this_ones(): void {
		$shade = self::card( array( 'title' => 'Shade', 'match' => array( 'shade' ), 'grades' => array( array( 'id' => 'light', 'match' => array( 'light' ) ), array( 'id' => 'heavy', 'match' => array( 'heavy' ) ) ), 'colours' => array(), 'usual_colour' => '' ) );
		$two   = array( 'Board, heavy', 'Shade, light' );
		$this->assertSame( array( 'Heavy', array() ), self::short( $two, 'Heavy board for the hall, light shade for the porch', array(), '', array( $shade ) ), 'all agree: nothing to tell' );
		$this->assertSame( array( 'Heavy', array() ), self::short( $two, 'Put up the light shade. Board is fine.', array(), '', array( $shade ) ) );
		$this->assertSame( array( 'Heavy and Light', array( 'differ' ) ), self::short( $two, 'light board in the hall', array(), '', array( $shade ) ), 'it names this one' );
	}

	public function test_an_older_note_of_the_customer_is_told_and_not_printed_beside_the_job(): void {
		$quote = "Quoted the light board and the heavy board.\nShe chose heavy.";
		$this->assertSame( array( 'Heavy', array( 'older_other' ) ), self::short( array( 'Board, heavy' ), '', array(), $quote ) );
		$this->assertSame( array( 'Light', array( 'only_older' ) ), self::short( array( 'Board' ), '', array(), 'she wants the light one' ), 'the only word there is' );
		$this->assertSame( array( '', array( 'older_other' ) ), self::short( array( 'Board' ), '', array(), $quote ), 'two, and nothing of the job: none is stated' );
		$told = array( 'title' => 'Board', 'look' => array( 'look' => array( 'older_other' => array( 'Light' ) ) ) );
		$this->assertSame( array( 'Board: an older note of this customer says Light as well. It is no record of the work, so it is not on the receipt.' ), ZRCPT_Grades::checks( $told, array( 'older' => true ) ) );
		$this->assertSame( array( 'Board: a record that is not open to you names something else. Ask an administrator to look at it.' ), ZRCPT_Grades::checks( $told, array( 'notes' => true ) ), 'and not what it says, because it is not on the receipt' );
	}

	public function test_a_record_that_may_be_another_jobs_and_one_the_card_does_not_know_are_told_and_not_printed(): void {
		$that = array( 'grade' => array( '' ), 'color' => array(), 'sure' => false );
		$this->assertSame( array( 'Heavy', array( 'only_notes', 'shop_other' ) ), ( static function ( $r ) { sort( $r[1] ); return $r; } )( self::short( array( 'Board' ), 'heavy board', $that ) ), 'what is said of this job counts before it' );
		$this->assertSame( array( 'Heavy', array( 'shop_unknown' ) ), self::short( array( 'Board, heavy' ), '', array( 'grade' => array( 'extra' ), 'color' => array() ) ) );
		$this->assertSame( array( 'Light', array( 'other_line' ) ), self::short( array( 'Board', 'Upgrade to heavy' ), '', array( 'grade' => array( '' ), 'color' => array() ) ) );
		$told = static function ( string $code, array $may ): string { return ZRCPT_Grades::checks( array( 'title' => 'Board', 'look' => array( 'look' => array( $code => array( 'extra' ) ) ) ), $may )[0]; };
		$this->assertStringContainsString( 'the shop\'s record says extra, which is not in the list', $told( 'shop_unknown', array( 'shop' => true ) ) );
		$this->assertStringNotContainsString( 'extra', $told( 'shop_unknown', array() ) . $told( 'shop_other', array() ) );
		$this->assertSame( array( 'Board: the records of this job do not name the same grade. The receipt prints each of them: Light. If only one was used, pick it and make the receipt again.' ), ZRCPT_Grades::checks( array( 'title' => 'Board', 'look' => array( 'look' => array( 'differ' => 'Light' ), 'said' => 'x' ) ), array() ), 'a broken note from a file' );
	}

	public function test_a_row_that_only_the_second_card_has_is_not_left_on_the_first(): void {
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( self::raw( array( 'specifications' => array( self::row( 'Material', 'Oak' ), self::row( 'Tested', 'Once' ) ) ) ) );
		$r = self::made( array( 'cut' => array( 'grade' => array( '' ), 'color' => array() ), 'lines' => array( array( 'name' => 'Heavy board' ) ) ) );
		$this->assertArrayNotHasKey( 'Tested', self::rows( $r['html'] ) );
		$r = self::made( array( 'lines' => array( array( 'name' => 'Light board' ) ) ) );
		$this->assertSame( 'Once', self::rows( $r['html'] )['Tested'] );
	}

	public function test_a_business_without_grades_sees_nothing(): void {
		$plain = array( 'title' => 'Example board', 'match' => array( 'boards' ), 'specifications' => array( self::row( 'Finish', 'Clear oil' ) ) );
		$GLOBALS['zdz_test_options']['zrcpt_cards'] = array( $plain );
		$r = self::made( array( 'colour' => 'grey', 'cut' => array( 'grade' => array( 'heavy' ), 'color' => array( 'grey' ) ) ) );
		$this->assertSame( array( 'Finish' => 'Clear oil' ), self::rows( $r['html'] ) );
		$this->assertStringContainsString( 'Material color: grey.', $r['html'], 'the colour the shop recorded, as ever' );
		$this->assertSame( array(), $r['materials'] );
		$this->assertSame( array(), ZRCPT_Receipt_Builder::warnings( $r, false ) );
		$this->assertSame( '', ZRCPT_Grades::picker( ZRCPT_Receipt_Builder::configured_cards(), array( 'group' => 'a', 'label' => 'b', 'select' => 'c' ) ) );
	}

	public function test_what_goes_with_it_is_added_after_the_grade(): void {
		$c = self::card( array( 'pairs' => array( array( 'match' => array( 'bracket' ), 'rows' => array( self::row( 'Finish', 'Steel bracket' ) ) ) ) ) );
		$o = ZRCPT_Receipt_Builder::pick_cards( array( $c ), '', array(), 'White board with a bracket' )[0];
		$this->assertSame( array( 'White oil', 'Steel bracket' ), array_values( array_column( array_filter( $o['specifications'], static function ( $r ) { return 'Finish' === $r['label']; } ), 'value' ) ) );
	}
}
