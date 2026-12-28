<?php
/**
 * What the chat knows about a customer a question names: whose name it is, spelling forgiven; "Did you mean …?" and
 * "Which one?" before anybody's details stand under another name; what each app lets the person see, and nothing more.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-name-match.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-contact-bridge.php';
require_once ZANA_DIR . 'includes/class-zana-copy-age.php';
require_once ZANA_DIR . 'includes/class-zana-billing-down.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';
require_once ZANA_DIR . 'includes/class-zana-name-variants.php';

final class ChatCustomerBlockTest extends TestCase {

	/** @var array verbs asked: [ verb, args ] */
	private $asked = array();

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$GLOBALS['zdz_test_current_user'] = 7;
		$this->asked                 = array();
		ZANA_Customer_Block::$team   = array( 'Devin Staff' );
		ZANA_Customer_Block::$names  = array(
			array( 'id' => 11, 'name' => 'Alex Example', 'city' => 'Springfield', 'rep' => 'AB', 'last_doc' => '2026-06-01' ),
			array( 'id' => 11, 'name' => 'Alex Example', 'city' => 'Northtown', 'rep' => 'AB', 'last_doc' => '2025-06-01' ),
			array( 'id' => 12, 'name' => 'Jordan Sampleton', 'city' => 'Northtown', 'rep' => 'CD', 'last_doc' => '2026-05-01' ),
			array( 'id' => 13, 'name' => 'Example Co', 'city' => 'Springfield', 'rep' => 'CD', 'last_doc' => '2026-04-01' ),
			array( 'id' => 14, 'name' => 'Riley Lampwright', 'city' => 'Springfield', 'rep' => 'CD', 'last_doc' => '2026-04-01' ),
			array( 'id' => 15, 'name' => 'Riley Lampwright', 'city' => 'Northtown', 'rep' => 'AB', 'last_doc' => '2026-03-01' ),
		);
		ZANA_Customer_Block::$crm    = function ( $who ) {
			return 'Alex Example' === $who ? array(
				array( array( 'lead_id' => 1, 'created_at' => '2026-05-01 10:00:00', 'status' => 10, 'source' => 'Referral', 'assignee' => 'Devin' ) ),
				array( array( 'created_at' => '2026-05-02 10:00:00', 'author' => 'Devin', 'body' => 'Wants two lamps, quoted $1,900 on site.' ) ),
			) : array( array(), array() );
		};
		ZANA_Customer_Block::$doc    = function ( $uid, $kind, $number ) {
			return '1001' === $number ? array( 'ok' => true, 'doc' => array( 'lines' => array( array( 'name' => 'Lamp', 'description' => 'tall, brass', 'qty' => 2, 'amount' => 1900.0 ) ) ) ) : array( 'ok' => false );
		};
		ZANA_Customer_Block::$invoke = function ( $verb, $args ) {
			$this->asked[] = array( $verb, $args );
			$q             = strtolower( (string) reset( $args ) );
			if ( 'contact.lookup' === $verb ) {
				return 'alex example' === $q ? array( 'success' => true, 'contact' => array( 'name' => 'Alex Example', 'phone' => '555-0101', 'email' => 'alex@example.com', 'address' => '12 Oak Street, Springfield', 'city' => 'Springfield' ) ) : array( 'success' => true, 'needs_clarify' => true, 'contact' => array() );
			}
			if ( 'estimate.lookup' === $verb ) {
				return 'alex example' === $q ? array( 'ok' => true, 'success' => true, 'withheld' => 1, 'documents' => array(
					array( 'kind' => 'estimate', 'number' => '1042', 'customer' => 'Alex Example', 'status' => 'accepted', 'date' => '2026-05-10', 'total' => 1900.0 ),
					array( 'kind' => 'invoice', 'number' => '1001', 'customer' => 'Alex Example', 'status' => 'paid', 'date' => '2026-06-01', 'total' => 1900.0 ),
					array( 'kind' => 'invoice', 'number' => '1999', 'customer' => 'Alexa Examples', 'status' => 'paid', 'date' => '2026-06-09', 'total' => 5.0 ),
				) ) : array( 'ok' => true, 'success' => true, 'documents' => array(), 'withheld' => 0 );
			}
			if ( 'survey.lookup' === $verb ) {
				return 'alex@example.com' === $q ? array( 'ok' => true, 'found' => true, 'name' => 'Alex Example', 'outcome' => 'reviewed', 'date' => '2026-06-05 09:00:00' ) : array( 'ok' => true, 'found' => false );
			}
			return array( 'success' => true, 'leads' => array() );
		};
		zdz_test_ldg_as( 'owner' );
	}

	protected function tearDown(): void {
		foreach ( array( 'invoke', 'names', 'crm', 'doc', 'team' ) as $k ) {
			ZANA_Customer_Block::${$k} = null;
		}
		zdz_test_ldg_reset();
		unset( $GLOBALS['zdz_test_current_user'] );
	}

	private function text( string $q, array $history = array() ): string {
		return (string) ( ZANA_Customer_Block::data_context( array(), $q, 7, array( 'history' => $history ) )['text'] ?? '' );
	}

	/** @dataProvider questions */
	public function test_whose_name_a_question_is_about( string $q, ?string $name, bool $sure = true ): void {
		$a = ZANA_Customer_Block::asked( $q );
		$this->assertSame( $name, $a['name'] ?? null, $q );
		if ( null !== $name ) {
			$this->assertSame( $sure, $a['sure'], $q );
		}
	}

	public static function questions(): array {
		$out = array();
		foreach ( array(
			array( 'What do we have on file for Alex Example?', 'Alex Example' ),
			array( 'what’s Alex Example’s phone number', 'Alex Example' ),
			array( 'Write Alex Example an email about their estimate.', 'Alex Example' ),
			array( 'Write an email to Alex Example about the lamps', 'Alex Example' ),
			array( 'Draft a short thank-you note to Example Co', 'Example Co' ),
			array( 'Look up Jordan Sampleton', 'Jordan Sampleton' ),
			array( 'When did we last work with Jordan Sampleton?', 'Jordan Sampleton' ),
			array( 'Does Example Co still owe us money?', 'Example Co' ),
			array( 'Tell me about Anna de la Example', 'Anna de la Example' ),
			array( 'address for José Example', 'José Example' ),
			array( 'What do we have on file for alex example', 'alex example', false ),
			array( 'what is alex example\'s email', 'alex example', false ),
			array( 'What do we have on file for the new lamps?', null ),
			array( 'Write Devin an email about tomorrow', null ),
			array( 'Tell me about Riverton', null ),
			array( 'How many jobs did we do for customers in May?', null ),
			array( 'Compare sales in March and April', null ),
			array( 'Who is available tomorrow?', null ),
			array( 'Good morning', null ),
		) as $r ) {
			$out[ $r[0] ] = $r;
		}
		return $out;
	}

	public function test_what_is_on_file_reaches_the_model(): void {
		$d = ZANA_Customer_Block::data_context( array( 'text' => 'Before.' ), 'What do we have on file for Alex Example?', 7 );
		$t = $d['text'];
		$this->assertStringStartsWith( 'Before.', $t );
		foreach ( array( 'Alex Example', '555-0101', 'alex@example.com', '12 Oak Street', 'Invoice #1001, 2026-06-01, paid', 'Estimate #1042', 'Lamp: tall, brass (quantity 2', '1 more belong to another salesperson', 'CRM lead from 2026-05-01: won', 'Wants two lamps', 'they left a review' ) as $w ) {
			$this->assertStringContainsString( $w, $t );
		}
		$this->assertStringNotContainsString( '1999', $t, 'a customer whose name only begins the same' );
		$this->assertLessThan( strpos( $t, '#1042' ), strpos( $t, '#1001' ), 'the newest first' );
		$this->assertTrue( $d['records'] );
		$this->assertContains( '$1,900.00', $d['verified_figures'] );
		$this->assertStringContainsString( 'Alex Example', $this->text( 'what is alex example\'s email' ), 'in small letters, because the name is on file' );
	}

	public function test_a_name_in_small_letters_that_is_not_on_file_asks_no_app(): void {
		$this->assertSame( '', $this->text( 'look up zoning rules' ) );
		$this->assertSame( array(), $this->asked );
	}

	public function test_nobody_on_file_is_said_and_nothing_is_made_up(): void {
		$t = $this->text( 'What do we have on file for Casey Nobody?' );
		$this->assertStringContainsString( 'nothing is on file under that name', $t );
		$this->assertStringContainsString( 'Never make up a customer', $t );
	}

	public function test_a_near_spelling_is_forgiven_or_asked_about(): void {
		// the same first name and a surname a letter off: the platform's own rule opens the card
		$this->assertNull( ZANA_Customer_Block::route( 7, 'What do we have on file for Jordan Samplton?' ) );
		$this->assertStringContainsString( 'spelled a little differently', $this->text( 'What do we have on file for Alex Exampel?' ) );
		// another first name: never the details, a question
		$a = (string) ZANA_Customer_Block::route( 7, 'What do we have on file for Casey Sampleton?' );
		$this->assertStringContainsString( 'Did you mean **Jordan Sampleton** (Northtown)?', $a );
		$this->assertSame( array(), array_filter( $this->asked, function ( $x ) { return in_array( 'Casey Sampleton', $x[1], true ); } ) );
	}

	public function test_two_customers_of_one_name_are_asked_about_and_the_answer_goes_on_with_the_question(): void {
		$q = 'Write Riley Lampwright an email about their estimate';
		$a = (string) ZANA_Customer_Block::route( 7, $q );
		$this->assertStringContainsString( 'More than one customer fits', $a );
		$this->assertStringContainsString( '(Northtown)', $a );
		$h = array( array( 'role' => 'user', 'content' => 'What is Casey Sampleton\'s phone?' ), array( 'role' => 'assistant', 'content' => (string) ZANA_Customer_Block::route( 7, 'What is Casey Sampleton\'s phone?' ) ) );
		foreach ( array( 'yes', 'Yes, that one', 'Jordan Sampleton', 'jordan' ) as $yes ) {
			$this->assertSame( 'What is Jordan Sampleton\'s phone?', ZANA_Customer_Block::resume( $yes, $h ), $yes );
		}
		foreach ( array( 'no', 'What is on the schedule today?' ) as $no ) {
			$this->assertNull( ZANA_Customer_Block::resume( $no, $h ), $no );
		}
		$h[1]['content'] = 'Your best customer is **Jordan Sampleton**. Shall I write?';
		$this->assertNull( ZANA_Customer_Block::resume( 'yes', $h ), 'only to the chat\'s own question' );
	}

	public function test_a_first_name_and_a_pronoun_take_the_customer_the_chat_is_about(): void {
		$h = array( array( 'role' => 'user', 'content' => 'What do we have on file for Alex Example?' ), array( 'role' => 'assistant', 'content' => '**Alex Example** has one invoice.' ) );
		$this->assertSame( 'Alex Example', ZANA_Customer_Block::asked( 'write a check-in email to Alex', $h )['name'] );
		$this->assertSame( 'Alex Example', ZANA_Customer_Block::asked( 'and what is their phone number?', $h )['name'] );
		$this->assertNull( ZANA_Customer_Block::asked( 'how many jobs did we sell in May?', $h ) );
	}

	public function test_a_salesperson_sees_their_own_customer_and_no_amount_from_the_crm(): void {
		zdz_test_ldg_as( 'sales' );
		$t = $this->text( 'What do we have on file for Alex Example?' );
		$this->assertStringContainsString( 'quoted (an amount) on site', $t );
		$this->assertNull( ZANA_Customer_Block::route( 7, 'What do we have on file for Casey Sampleton?' ), 'a colleague\'s customer is not named to them' );
		$this->assertStringNotContainsString( 'Sampleton (', $this->text( 'What do we have on file for Casey Sampleton?' ) );
		$this->assertSame( 'exact', ZANA_Customer_Block::matches( 'Riley Lampwright', ZANA_Ledger_Access::context( 7 ) )['tier'] );
		$this->assertCount( 1, ZANA_Customer_Block::matches( 'Riley Lampwright', ZANA_Ledger_Access::context( 7 ) )['who'], 'their own of the two' );
	}

	public function test_closed_accounts_get_nothing_and_ask_nothing(): void {
		foreach ( array( 'kiosk', 'demo', 'pv_owner' ) as $who ) {
			zdz_test_ldg_as( $who );
			$this->assertNull( ZANA_Customer_Block::route( 7, 'What do we have on file for Casey Sampleton?' ), $who );
			$this->assertSame( '', $this->text( 'What do we have on file for Alex Example?' ), $who );
		}
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['zdz_test_current_user'] = 8;
		$this->assertSame( '', $this->text( 'What do we have on file for Alex Example?' ), 'the verbs would answer somebody else' );
		$this->assertSame( array(), $this->asked );
	}

	public function test_somebody_who_works_below_the_sales_level_gets_what_the_apps_give_them(): void {
		zdz_test_ldg_as( 'tech' );
		$t = $this->text( 'What do we have on file for Alex Example?' );
		$this->assertStringContainsString( '555-0101', $t, 'the contact card decides for itself' );
		$this->assertStringNotContainsString( 'CRM', $t );
	}
}
