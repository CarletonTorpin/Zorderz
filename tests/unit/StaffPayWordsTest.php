<?php
/**
 * What an old copy of the billing system may answer (ZANA_Staff_Pay with ZANA_Sales_Words and ZANA_Pay_Offer), held against long
 * lists of questions (tests/unit/support/assistant-*.txt):
 *
 *   - more than 1,400 questions about what somebody gets, or about money that goes out: none is answered, alone, after a
 *     question about sales, or after an answer with old figures;
 *   - more than 430 ordinary ones, and 100 that follow one: all are answered;
 *   - a "yes" to the chat's own offer to work out somebody's pay is a question about pay, however it is said, and a whole
 *     question about sales right after such an offer is not;
 *   - a shape with an open place takes no word along that nobody knows; a slip of the finger in a word of sales is read, one
 *     in a word of pay never as a word of sales.
 *
 * Invented names only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-staff-pay.php';

final class StaffPayWordsTest extends TestCase {

	const BEFORE = array( 'How many lamps did we sell in June?' );

	const ANSWER = "**42 lamps** in June 2026, $7,800.00 from 12 jobs.\n\n";

	protected function setUp(): void {
		$GLOBALS['zdz_test_filters'] = array();
		ZANA_Ledger_Periods::$now    = gmmktime( 15, 0, 0, 7, 15, 2026 );
		ZANA_Staff_Pay::forget();
		ZANA_Staff_Pay::$people   = array( 'riley', 'casey', 'morgan' );
		ZANA_Staff_Pay::$town     = function ( string $w ): bool { return in_array( trim( $w ), array( 'riverton', 'midvale' ), true ); };
		ZANA_Staff_Pay::$products = array( 'lamp', 'lamps', 'shelf', 'shelves', 'table', 'tables', 'cake', 'cakes', 'haircut', 'haircuts', 'lawn', 'lawns', 'flyer', 'flyers', 'lunch', 'lunches', 'plate', 'plates', 'lesson', 'lessons', 'tire', 'tires' );
	}

	protected function tearDown(): void {
		ZANA_Ledger_Periods::$now = null;
		ZANA_Staff_Pay::$people   = null;
		ZANA_Staff_Pay::$town     = null;
		ZANA_Staff_Pay::$products = null;
		ZANA_Staff_Pay::forget();
		$GLOBALS['zdz_test_filters'] = array();
	}

	/** The lines of a list; with a [heading], those under it. */
	private static function listed( string $file, string $under = '' ): array {
		$out = array();
		$at  = '';
		foreach ( file( __DIR__ . '/support/' . $file, FILE_IGNORE_NEW_LINES ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^\[(.+)\]$/', $line, $m ) ) {
				$at = $m[1];
			} elseif ( '' !== $line && '#' !== $line[0] && $at === $under ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	public function test_no_question_about_pay_is_answered_from_an_old_copy(): void {
		$all = self::listed( 'assistant-pay-questions.txt' );
		$this->assertGreaterThanOrEqual( 300, count( $all ) );
		foreach ( array( 'alone' => array( array(), false ), 'after a question about sales' => array( self::BEFORE, false ), 'after an answer with old figures' => array( self::BEFORE, true ) ) as $when => $in ) {
			$got = array_filter( $all, static function ( $q ) use ( $in ) { return 'sales' === ZANA_Staff_Pay::turn( $q, $in[0], $in[1] ); } );
			$this->assertSame( array(), array_values( $got ), $when );
		}
	}

	/**
	 * Every kind of pay, everybody who may be paid, and what is paid out besides, in every sentence they are asked about with:
	 * several thousand questions, and none is answered. The same names and sentences with somebody who pays are.
	 */
	public function test_a_grid_of_questions_about_pay(): void {
		$when  = array( 'in May', 'for last month', 'year to date', 'from May 1 to May 15', 'up to today', 'this year compared to last year', 'by month' );
		$asked = 0;
		$ask   = function ( array $frames, array $what, bool $sales ) use ( $when, &$asked ): void {
			$wrong = array();
			foreach ( $frames as $f => $frame ) {
				foreach ( $what as $w => $of ) {
					foreach ( false === strpos( $frame, '{when}' ) ? array( '' ) : $when as $p => $time ) {
						$q = ucfirst( str_replace( array( '{what}', '{when}' ), array( $of, $time ), $frame ) );
						$v = ZANA_Staff_Pay::turn( $q, ( $f + $w + $p ) % 2 ? self::BEFORE : array(), ! $sales && 0 === ( $f + $w + $p ) % 3 );
						$asked++;
						if ( $sales !== ( 'sales' === $v ) ) {
							$wrong[] = $q;
						}
					}
				}
			}
			$this->assertSame( array(), $wrong );
		};
		$kinds = array();
		foreach ( array( 'gross', 'net', 'total', 'base', 'holiday', 'sick', 'back', 'severance', 'hourly', 'weekly', 'average', 'take-home', 'Saturday', 'May', 'crew', 'shop', 'the', "Riley's", "my son's", "everybody's", 'normal', 'night' ) as $kind ) {
			$kinds[] = $kind . ' pay';
		}
		$ask( array( 'what is the {what} {when}?', '{what} {when}', 'can you show me {what} {when}?', 'could you give me {what} {when}', 'will {what} be higher {when}?', 'how does {what} compare {when}?', 'did {what} go up {when}?', 'what did {what} come to {when}?', 'how much {what} did we have {when}?', 'I need to see {what} {when}', 'sales and {what} {when}' ), $kinds, false );
		$people = array( 'Riley', 'Pete Example', 'my son', 'my wife', 'the painter', 'our cleaner', 'the cleaners', 'the bookkeeper', 'the crew', 'the subs', 'the helper', 'the lady from the office', 'Alex Example and Sam', 'the two new ones', 'the night shift', 'everyone in the shop' );
		$ask( array( 'was {what} paid {when}?', 'how much was {what} paid {when}?', 'what were {what} paid {when}?', 'what is {what} paid per job {when}?', 'has {what} been paid {when}?', 'did {what} get paid {when}?', 'which invoices was {what} paid for {when}?', 'how much of the sales was {what} paid {when}?', 'when does {what} get paid?', 'what is {what} owed {when}?', 'what did we pay {what} {when}?' ), $people, false );
		$ask( array( '{what} paid {when}', 'what {what} did we have {when}?', 'how much were {what} {when}?', 'total {what} {when}', 'show me {what} and sales {when}' ), array( 'per diems', 'allowances', 'stipends', 'referral fees', 'finder\'s fees', 'dividends', 'owner distributions', 'bonuses', 'reimbursements', 'sick days', 'overtime' ), false );
		$this->assertGreaterThan( 2500, $asked );
		// whoever pays is a customer
		$ask( array( 'did {what} pay {when}?', 'has {what} paid {when}?', 'how much did {what} pay us {when}?', 'how much does {what} owe us?', 'does {what} still owe us money?' ), array( 'Example Homes', 'Alex Example', 'Baker', 'the hotel', 'the Example family' ), true );
	}

	/** After a question about pay, a short one that names only what may be counted of pay too is about pay; a whole one about sales is not. */
	public function test_a_short_question_after_one_about_pay(): void {
		$pay = array( 'What do we owe the installers for June?' );
		foreach ( array( "what's the average", 'lamps in October', 'the average by town', 'how many units', 'balances', 'and the total', 'thanks, and in May?' ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q, $pay ), $q );
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q, self::BEFORE ), $q );
		}
		foreach ( array( 'Top 3 towns in April?', 'How many lamps did we sell in June?', 'Unpaid invoices by customer' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q, $pay ), $q );
		}
	}

	public function test_ordinary_questions_are_answered(): void {
		$all = self::listed( 'assistant-sales-questions.txt' );
		$this->assertGreaterThanOrEqual( 200, count( $all ) );
		$got = array_filter( $all, static function ( $q ) { return 'sales' !== ZANA_Staff_Pay::turn( $q ); } );
		$this->assertSame( array(), array_values( $got ) );
		foreach ( array( false, true ) as $old ) {
			$got = array_filter( self::listed( 'assistant-sales-followups.txt' ), static function ( $q ) use ( $old ) { return 'sales' !== ZANA_Staff_Pay::turn( $q, self::BEFORE, $old ); } );
			$this->assertSame( array(), array_values( $got ), $old ? 'after an answer with old figures' : 'after a question about sales' );
		}
	}

	public function test_who_sold_the_most_is_no_question_about_pay(): void {
		foreach ( array( 'Who is our best salesperson?', "who's the top rep this year", 'Who was our best rep in May?' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
		foreach ( array( 'Who is our best paid salesperson?', 'Who is our best salesperson, and what does she get?', 'who is the best rep to pay in June', 'What did our best salesperson make in May?' ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
	}

	/** Whatever the business sells: with nothing in the catalog and no names, what nobody knows waits. */
	public function test_an_empty_setup_is_safe(): void {
		ZANA_Staff_Pay::$people   = array();
		ZANA_Staff_Pay::$products = array();
		ZANA_Staff_Pay::$town     = function () { return false; };
		$got = array_filter( self::listed( 'assistant-pay-questions.txt' ), static function ( $q ) { return 'sales' === ZANA_Staff_Pay::turn( $q, self::BEFORE, true ); } );
		$this->assertSame( array(), array_values( $got ) );
		$this->assertSame( 'sales', ZANA_Staff_Pay::turn( 'How much did we sell in June?' ) );
		$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( 'How many lamps did we sell in June?' ), 'a word that is not in the catalog' );
	}

	/* ─────────────────────────── the chat's own offers ─────────────────────────── */

	public function test_a_yes_to_an_offer_about_pay_is_about_pay(): void {
		$offers = self::listed( 'assistant-offers.txt', 'offers about pay' );
		$yes    = self::listed( 'assistant-offers.txt', 'answers' );
		$own    = self::listed( 'assistant-offers.txt', 'questions of their own' );
		$this->assertGreaterThan( 80, count( $offers ) );
		$this->assertGreaterThan( 70, count( $yes ) );
		foreach ( $offers as $o ) {
			$this->assertTrue( ZANA_Pay_Offer::taken( 'yes', self::ANSWER . $o ), $o );
		}
		foreach ( $yes as $y ) {
			$this->assertTrue( ZANA_Pay_Offer::taken( $y, self::ANSWER . $offers[0] ), $y );
			$this->assertFalse( ZANA_Pay_Offer::taken( $y, self::ANSWER . 'Want me to break this down by town?' ), $y );
			$this->assertFalse( ZANA_Pay_Offer::taken( $y, self::ANSWER ), $y );
		}
		foreach ( $own as $q ) {
			$this->assertFalse( ZANA_Pay_Offer::taken( $q, self::ANSWER . $offers[0] ), $q );
		}
	}

	public function test_a_yes_to_any_other_offer_is_not(): void {
		$got = array_filter( self::listed( 'assistant-offers.txt', 'other offers' ), static function ( $o ) { return ZANA_Pay_Offer::taken( 'yes please', self::ANSWER . $o ); } );
		$this->assertSame( array(), array_values( $got ) );
	}

	public function test_what_an_answer_offers(): void {
		$this->assertSame( '', ZANA_Pay_Offer::in( self::ANSWER ) );
		$this->assertSame( 'Want me to add May?', ZANA_Pay_Offer::in( self::ANSWER . 'Want me to add May?' ) );
		$this->assertSame( 'Jordan gets 5%. Want me to apply that?', ZANA_Pay_Offer::in( self::ANSWER . 'Jordan gets 5%. Want me to apply that?' ), 'what "that" is stands before it' );
		$this->assertSame( 'Shall I compare it with May?', ZANA_Pay_Offer::in( 'The commission is not in these figures. Shall I compare it with May?' ), 'an offer about sales, whatever stands before it' );
		$this->assertStringStartsWith( 'Next steps', ZANA_Pay_Offer::in( self::ANSWER . "Next steps:\n1. the totals\n2. the reps' cuts" ) );
		$long = str_repeat( "Lamps in June \u{2705}\n", 400 );
		$this->assertTrue( ZANA_Pay_Offer::taken( 'yes', $long . 'Want me to work out the commission on that?' ) );
	}

	/* ─────────────────────────── shapes, and slips ─────────────────────────── */

	public function test_a_shape_takes_no_word_along_that_nobody_knows(): void {
		foreach ( array( 'How are draws looking?', 'customers draws spent in June', 'Which customers draw paid in June?', 'How much did customers mileage pay?', 'give the fitter discount in June', 'invoices kitty are pending', 'have we whatsit sent in June' ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
		foreach ( array( 'How are sales looking?', 'What do customers spend?', 'Which customers fully paid in June?', 'What discounts did we give in June?', 'Which estimates are still pending?', 'Did Example Homes pay?' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
	}

	public function test_a_slip_of_the_finger(): void {
		$this->assertSame( 'november sales adn what customers owe', ZANA_Sales_Words::typed_right( 'novmber slaes adn waht custmers owe' ) );
		foreach ( array( 'novmber sales', 'revnue in june', 'outstanding invocies', 'how mnay estiamtes did we send' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
		foreach ( array( 'comisson in june', 'salry in june', 'bouns for june', 'the darw for june', 'tpis in june' ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
	}

	/** A threshold says what it is for; a small number alone may be a rate. */
	public function test_over_three_is_no_threshold(): void {
		foreach ( array( 'June sales over 3', 'June sales between 8 and 10', 'June at least 7', 'under 12 for June' ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
		foreach ( array( 'Jobs over $3 in June', 'Invoices over 30 days old', 'Customers with more than 3 jobs', 'Jobs over 500 in June', 'Are we up more than 10% on last year?', 'Jobs between 200 and 900 in June', 'Invoices over 10k', 'Customers with between 2 and 5 orders' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
	}
}
