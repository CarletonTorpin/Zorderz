<?php
/**
 * A letter, a note, or a question in somebody's own words, told to an outside Ai service (ZDZ_Plain_Letter), and the stand-ins
 * that come back as the words they stand for (ZDZ_LLM_Stand_Ins).
 *
 *   - a name is held wherever it stands and however it is typed: known here or not, a tenant's or a neighbor's, an everyday word
 *     where it is a name, a last name behind a first one; an everyday word that means itself stays;
 *   - the words behind a name that say what somebody did are not lost, with a slip of the finger in them or without;
 *   - phones, mail, streets, links, sums, long numbers, and codes are held; sizes, counts, and dates stay;
 *   - one word is one stand-in, the same word the same one; the answer has every word back as it was written, in JSON too; a
 *     stand-in nobody gave out opens to nothing and is counted.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/people-on-the-books.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/llm/class-zdz-llm-cover.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/llm/class-zdz-llm-stand-ins.php';

final class PlainLetterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array(
			'zdz_outside_ai_words' => array( 'words' => array( 'Zephyrline' ), 'towns' => array( 'Springfield', 'Northtown' ) ),
		);
		unset( $GLOBALS['zdz_test_filters'] );
		zdz_test_people( array( 'Casey Thornberry', 'Robin Glass', 'Rose Hill', 'Morgan Long' ), array( 'Alex Example' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		zdz_test_people_forget();
	}

	private static function told( string $letter, bool $sums = true ): string {
		return (string) ZDZ_Plain_Letter::hold( $letter, static function ( $kind ) { return "[$kind]"; }, array(), array(), $sums );
	}

	public static function sentences(): array {
		return array(
			'people in it'                 => array( array(
				'Osric was wonderful.'                                  => '[NAME] was wonderful.',
				'Osric tried three times to fix the lamp, and it works.' => '[NAME] tried three times to fix the lamp, and it works.',
				'Osric instaled the lamp.'                              => '[NAME] [WORD] the lamp.', // it comes back, so no word is lost
				'Osric smith fixed the lamp.'                           => '[NAME] [NAME] fixed the lamp.',
				'Osric Best was great.'                                 => '[NAME] [NAME] was great.',
				'We met Osric Monday at noon.'                          => 'We met [NAME] Monday at noon.',
				'Osric, Tamsin, and Will came.'                         => '[NAME], [NAME], and [NAME] came.',
				'The installer (Osric) was early.'                      => 'The installer ([NAME]) was early.',
				'T.J. was the best!'                                    => '[NAME] was the best!',
				'Regards, O S R I C'                                    => 'Regards, [NAME]',
				'My tenant Maite lets you in.'                          => 'My tenant [NAME] lets you in.',
				'My neighbor Tamsin saw it.'                            => 'My neighbor [NAME] saw it.',
				'My husband Osric has a bad back.'                      => 'My husband [NAME] has a bad back.',
			) ),
			'a name that is an everyday word' => array( array(
				'Will was on time. We will call again.'                 => '[NAME] was on time. We will call again.',
				'Will you come again?'                                  => 'Will you come again?',
				'thanks will!'                                          => 'thanks [NAME]!',
				'Hope Day was careful. We hope to see you soon.'        => '[NAME] [NAME] was careful. We hope to see you soon.',
				'The bill was fair, and Bill was kind.'                 => 'The bill was fair, and [NAME] was kind.',
				'Bill, the lamps look great.'                           => '[NAME], the lamps look great.',
				'BILL SHARP FIXED THE LAMPS AND THEY LOOK GREAT'        => '[NAME] [NAME] FIXED THE LAMPS AND THEY LOOK GREAT',
				'Thank you, Rose Hill, for the cake.'                   => 'Thank you, [NAME] [NAME], for the cake.',
				'The Longs next door want one too.'                     => 'The [NAME] next door want one too.',
				'the Day residence'                                     => 'the [NAME] residence',
				'Mrs. Day called.'                                      => 'Mrs. [NAME] called.',
				'Kit and Osric painted it.'                             => '[NAME] and [NAME] painted it.',
				'Chip Wood installed the shelf.'                        => '[NAME] [NAME] installed the shelf.',
				'The wood shelf has a chip.'                            => 'The wood shelf has a chip.',
				'The skip was full. Skip was late.'                     => 'The skip was full. [NAME] was late.',
				'We moved in May. May was kind.'                        => 'We moved in May. [NAME] was kind.',
				'Thanks to Gates for the lamp, and to the gates.'       => 'Thanks to [NAME] for the lamp, and to the gates.',
				'Installer: hope'                                       => 'Installer: [NAME]',
			) ),
			'typed without capitals'       => array( array(
				'it was a joy to have osric fenwillow here. he swept up after' => 'it was a [NAME] to have [WORD] [WORD] here. he swept up after',
				'he said his name was fenwillow.'                       => 'he said his name was [WORD].',
				'the lamps work and the bill was fair'                  => 'the lamps work and the bill was fair',
			) ),
			'how to reach them'            => array( array(
				'My number is (555) 555-0142, mail casey@example.com.'  => 'My number is [PHONE], mail [EMAIL].',
				'I live at 47 Larkspur Lane, Springfield.'              => 'I live at [ADDRESS], Springfield.',
				'Look at bit.ly/abc123 or thornberry.example.'             => 'Look at [LINK] or [LINK].',
				'the pin is 4821'                                       => 'the [gate code sealed]',
			) ),
			'sums and numbers'             => array( array(
				'We paid $950 and a tip of 40.'                         => 'We paid [AMOUNT] and a tip of [NUMBER].',
				'Born 4/5/1961, card 4111 1111 1111 1111.'              => 'Born [NUMBER], card [NUMBER].',
				'Order no. 10234.'                                      => 'Order no. [NUMBER].',
				'12 lamps, 24 x 36, in 2024.'                           => '12 lamps, 24 x 36, in 2024.',
			) ),
			'marks and signs'              => array( array(
				'The word [NAME-1] is on the sign.'                     => 'The word (name 1) is on the sign.',
				"Hi Casey,\n\nThe lamps work.\n\nBest,\nTamsin\nSent from my iPhone" => "Hi [NAME],\n\nThe lamps work.\n\nBest,\n[NAME]\nSent from my iPhone",
				"On Mon, May 5, 2025, Casey Thornberry wrote:\n> The lamp is broken." => "On Mon, May 5, 2025, [NAME] [NAME] wrote:\n> The lamp is broken.",
			) ),
		);
	}

	/** @dataProvider sentences */
	public function test_what_goes_of_a_sentence( array $sentences ): void {
		foreach ( $sentences as $letter => $goes ) {
			$this->assertSame( $goes, self::told( $letter ), $letter );
		}
	}

	public function test_ordinary_sentences_of_many_trades_go_as_they_are(): void {
		foreach ( array(
			'The cake was delicious and arrived on time, and the frosting was perfect.',
			'Our dog came home clean and happy. We will be back next month.',
			'The brakes squeak when it rains; could you look at them again on Tuesday?',
			'Please trim the hedge, mow the lawn, and take the branches away.',
			'The new water heater works well, but the old pipe still leaks a little.',
			'My lawyer asked for a copy of the contract before the end of the week.',
			'The dress fits now. Thank you for the quick work!',
		) as $s ) {
			$this->assertSame( $s, self::told( $s ), $s );
		}
	}

	public function test_another_language_holds_more_and_breaks_nothing(): void {
		$s    = 'Guten Tag, wir brauchen drei Lampen für die Küche. Nachbar Müller ruft an.';
		$held = new ZDZ_LLM_Stand_Ins();
		$out  = $held->hide( $s );
		$this->assertStringNotContainsString( 'Müller', $out );
		$this->assertSame( $s, $held->show( $out ) );
	}

	public function test_sums_stay_where_a_question_needs_them(): void {
		$this->assertSame( 'We paid $950 for 3 lamps.', self::told( 'We paid $950 for 3 lamps.', false ) );
		$this->assertSame( '[NAME] paid $950, call [PHONE].', self::told( 'Osric paid $950, call 555-555-0142.', false ) );
	}

	/* ── the stand-ins ──────────────────────────────────────────── */

	public function test_the_same_word_is_the_same_stand_in_and_comes_back_as_it_was_written(): void {
		$held   = new ZDZ_LLM_Stand_Ins();
		$letter = "Dear Jordan,\n\nOsric and Tamsin fixed the lamps; Osric Fenwillow even swept up. It was a joy, and Joy agrees. Call 555-555-0142.\n\nBest,\nCasey Thornberry";
		$out    = $held->hide( $letter );
		foreach ( array( 'Jordan', 'Osric', 'Tamsin', 'Fenwillow', 'Casey', 'Thornberry', '0142' ) as $w ) {
			$this->assertStringNotContainsString( $w, $out );
		}
		preg_match_all( '/(\[NAME-\d+\]) (?:and|Fenwillow|\[NAME-\d+\] even)/', $out, $m );
		$this->assertSame( $m[1][0], $m[1][1], 'Osric, both times' );
		$this->assertSame( $letter, $held->show( $out ) );
		$this->assertSame( 0, $held->unknown() );
		$more = $held->hide( 'osric again' );
		$this->assertSame( $m[1][0] . ' again', str_replace( 'WORD', 'NAME', $more ), 'in another text of the same question, without its capital' );
	}

	public function test_an_answer_has_its_words_back_in_json_too(): void {
		$held = new ZDZ_LLM_Stand_Ins();
		$out  = $held->hide( 'Osric "Ozzy" Fenwillow, and Tamsin' );
		preg_match_all( '/\[(?:NAME|WORD)-(\d+)\]/', $out, $m );
		list( $osric, , , $tamsin ) = $m[0];
		$this->assertSame( array( 'who' => 'Osric', 'all' => array( 'Tamsin', 3 ) ), $held->show( array( 'who' => $osric, 'all' => array( $tamsin, 3 ) ) ) );
		$this->assertSame( array( 'who' => 'Osric', 'all' => array( 'Osric', 'Tamsin' ) ), json_decode( $held->show( "{\"who\": $osric, \"all\": [$osric, $tamsin]}", true ), true ), 'without the quotes it needed' );
		$this->assertSame( '{"who":"Osric"}', $held->show( '{"who":"\\' . substr( $osric, 0, -1 ) . '\\]"}', true ), 'with signs it did not need' );
		$n = trim( $osric, '[]NAMEWORD-' );
		foreach ( array( "[NAME $n]", "[name-$n]", "[NAME_$n]", "[NAME-$n]" ) as $written ) {
			$this->assertSame( 'Osric', $held->show( $written ), $written );
		}
	}

	public function test_a_stand_in_nobody_gave_out_opens_to_nothing(): void {
		$held = new ZDZ_LLM_Stand_Ins();
		$out  = $held->hide( 'Osric called from 555-555-0142.' );
		preg_match( '/\[PHONE-(\d+)\]/', $out, $m );
		$this->assertSame( 'Thanks, !', $held->show( 'Thanks, [NAME-77]!' ) );
		$this->assertSame( 'Thanks, !', $held->show( "Thanks, [NAME-{$m[1]}]!" ), 'nor does a name open to a phone' );
		$this->assertSame( 2, $held->unknown() );
		$this->assertSame( 'Two lamps for [private] and [private].', ZDZ_LLM_Stand_Ins::gone( 'Two lamps for [NAME-1] and [WORD-2].' ) );
	}

	/** Somebody types "[NAME-1]", or a table of the business has it: in the answer it is nobody's name. */
	public function test_a_stand_in_that_stood_in_the_text_opens_to_nobody(): void {
		foreach ( array( array(), array( 'company' => true ) ) as $opts ) {
			$held = new ZDZ_LLM_Stand_Ins();
			$out  = $held->hide( 'Casey Thornberry wants what [NAME-1] and \\[word 2\\] had.', $opts );
			$this->assertSame( '[NAME-1] [NAME-2] wants what (name 1) and (word 2) had.', $out );
			$this->assertSame( 'Casey Thornberry wants what (name 1) and (word 2) had.', $held->show( $out ) );
		}
		$this->assertSame( 'Columns: PHONE 1, phone_2.', ( new ZDZ_LLM_Stand_Ins() )->hide( 'Columns: PHONE 1, phone_2.', array( 'company' => true ) ), 'a heading of the business stays' );
	}

	public function test_a_link_with_a_number_in_it_comes_back_whole(): void {
		foreach ( array( 'https://shop.example/x?id=5555550142', 'https://pay.example/a?sum=$500', 'https://shop.example/a?p=1,250.00&b=2', 'www.shop.example/?m=casey@shop.example' ) as $link ) {
			foreach ( array( array(), array( 'sums' => true ), array( 'company' => true, 'sums' => true ) ) as $opts ) {
				$held   = new ZDZ_LLM_Stand_Ins();
				$letter = "See $link please.";
				$out    = $held->hide( $letter, $opts );
				$this->assertStringNotContainsString( 'shop.example/x', $out );
				$this->assertSame( $letter, $held->show( $out ), $link );
			}
		}
	}

	public function test_without_the_list_of_names_nothing_goes(): void {
		zdz_test_people( null );
		$this->assertNull( ( new ZDZ_LLM_Stand_Ins() )->hide( 'The lamps work.' ) );
		$this->assertNull( ( new ZDZ_LLM_Stand_Ins() )->hide( 'The lamps work.', array( 'company' => true ) ) );
		$this->assertSame( ' ', ( new ZDZ_LLM_Stand_Ins() )->hide( ' ' ), 'nothing is nothing' );
	}

	public function test_a_long_letter_is_read_in_time(): void {
		$long = str_repeat( "Osric fixed the lamp of Mrs. Day at 47 Larkspur Lane; the gate code 4821 works, and Will was kind.\n", 300 );
		$t    = microtime( true );
		$this->assertStringNotContainsString( 'Osric', (string) ( new ZDZ_LLM_Stand_Ins() )->hide( $long ) );
		$this->assertLessThan( 15, microtime( true ) - $t, 'thirty thousand letters' );
	}

	/** A page of Chinese, Japanese, or Thai is one row of letters: it was refused ("Private details can't be coded right now"), or came out as one "[private]". */
	public function test_a_long_text_without_blanks_is_read(): void {
		$tell = "\u{8BF7}\u{62E8}\u{6253}555-555-0142\u{FF0C}\u{5BB6}\u{5728}1450 Oak Hollow St\u{3002}\u{90AE}\u{4EF6} sam@example.com \u{3002}";   // "please call ..., home at ..., e-mail ..."
		foreach ( array( "\u{8FD9}\u{76CF}\u{706F}\u{7684}\u{4EF7}\u{683C}\u{662F}\u{4E00}\u{767E}\u{5143}", "\u{3053}\u{306E}\u{30E9}\u{30F3}\u{30D7}\u{306E}\u{4FA1}\u{683C}\u{306F}", "\u{0E42}\u{0E04}\u{0E21}\u{0E44}\u{0E1F}\u{0E19}\u{0E35}\u{0E49}\u{0E23}\u{0E32}\u{0E04}\u{0E32}", 'abcdefgh' ) as $row ) {
			$long = str_repeat( $row, 3000 );
			foreach ( array( array(), array( 'company' => true ), array( 'sums' => true ) ) as $how ) {
				$held = new ZDZ_LLM_Stand_Ins();
				$out  = $held->hide( $long . ' ' . $tell . $long, $how );
				$this->assertNotNull( $out, 'nothing may be sent: ' . mb_substr( $row, 0, 4 ) );
				foreach ( array( '555-0142', '1450', 'Hollow', 'sam@' ) as $detail ) {
					$this->assertStringNotContainsString( $detail, $out );
				}
				$this->assertSame( $long . ' ' . $tell . $long, $held->show( $out ), 'every word comes back' );
				if ( ! empty( $how['company'] ) ) {
					$this->assertStringStartsWith( $long, $out, 'the words themselves stay' );
				}
			}
		}
	}
}
