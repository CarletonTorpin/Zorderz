<?php
/**
 * Where a figure of an answer comes from (ZDZ_Figure_Check), and what the outbound gate makes of it
 * (ZDZ_Answer_Authority::assess() with `evidence`): backed figures pass, others are marked, and an answer read off the
 * business's records is withheld only for an amount nothing backs.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class FigureCheckTest extends TestCase {

	const DATA = "=== INVOICES: May 2026 ===\nTotal \$1,500.50 on 2 jobs. By town: Riverton 1 = \$1,200.00; Midvale 1 = \$300.50. April: \$80.00 on 1 job.";

	/** @var mixed */
	private $db;

	/** An empty database: the catalog has no words of its own. */
	protected function setUp(): void {
		$this->db        = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function __call( $name, $args ) {
				return in_array( $name, array( 'get_results', 'get_col' ), true ) ? array() : null;
			}
		};
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->db;
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
	}

	private static function assess( string $text, array $context = array() ): array {
		return ZDZ_Answer_Authority::assess( $text, $context + array( 'evidence' => array( self::DATA ), 'records' => true ) );
	}

	/** @dataProvider backed */
	public function test_a_figure_that_stands_in_the_data_or_follows_from_it_passes( string $text ): void {
		$a = self::assess( $text );
		$this->assertSame( 'ok', $a['verdict'], json_encode( $a ) );
		$this->assertSame( array(), $a['unbacked_figures'] );
	}

	public static function backed(): array {
		return array(
			'as it stands'            => array( 'May came to $1,500.50, most of it in Riverton ($1,200.00).' ),
			'without cents'           => array( 'May came to $1,501, most of it in Riverton ($1,200).' ),
			'in thousands'            => array( 'About $1.5K in May.' ),
			'a sum'                   => array( 'May and April together: $1,580.50.' ),
			'a difference'            => array( 'May was $1,420.50 ahead of April.' ),
			'an average'              => array( 'That is $750.25 a job.' ),
			'a share'                 => array( 'Riverton is 80% of May.' ),
			'a change'                => array( 'Midvale is 74.96% below Riverton.' ),
			'a total of the list'     => array( "- Riverton: \$1,200.00\n- Midvale: \$300.50\n- April: \$80.00\n- Total: \$1,580.50" ),
			'an average of the list'  => array( "Riverton \$1,200.00, Midvale \$300.50, April \$80.00: \$526.83 on average." ),
			'no figures at all'       => array( 'Riverton did best.' ),
			'sizes and numbers'       => array( 'Invoice #10422 is for a panel 12 x 24, 36 inches off the floor.' ),
			'everyday counts'         => array( 'I would call 3 customers first.' ),
		);
	}

	public function test_an_invented_amount_on_a_turn_that_read_the_records_is_withheld(): void {
		$a = self::assess( 'May came to $9,900.00.' );
		$this->assertSame( 'refuse', $a['verdict'] );
		$this->assertSame( array( '$9,900.00' ), $a['unbacked_figures'] );
		$this->assertSame( 'refuse', self::assess( "May: \$1,500.50.\nJune: \$8,000.\nJuly: \$22,150." )['verdict'] );
	}

	public function test_without_a_file_loose_shares_count_against_an_answer(): void {
		$this->assertSame( 'refuse', self::assess( "May \$1,500.50, Riverton \$1,200.00, and maybe \$620 more: 61%, 83%, 47%, and 91%." )['verdict'] );
	}

	public function test_one_loose_amount_among_many_that_stand_is_marked(): void {
		$a = self::assess( "May \$1,500.50, Riverton \$1,200.00, Midvale \$300.50, April \$80.00, both \$1,580.50, and maybe \$620 more." );
		$this->assertSame( 'partial', $a['verdict'], json_encode( $a ) );
		$this->assertSame( array( '$620' ), $a['unbacked_figures'] );
		$note = ZDZ_Answer_Authority::caveat_text( $a );
		$this->assertStringContainsString( '$620', $note );
		$this->assertStringNotContainsString( '$80', $note );
	}

	public function test_a_figure_that_is_a_little_off_is_not_the_figure_on_file(): void {
		$this->assertNotSame( 'ok', self::assess( 'Riverton came to $1,203.' )['verdict'] );
	}

	public function test_a_share_or_a_count_nothing_shows_is_said_and_never_withholds_the_answer(): void {
		$a = self::assess( 'We won 65.5% of them.' );
		$this->assertSame( 'partial', $a['verdict'] );
		$this->assertSame( array( '65.5%' ), $a['unbacked_figures'] );
		$this->assertSame( 'partial', self::assess( 'You sold 12,336 units.' )['verdict'] );
		$this->assertSame( 'ok', self::assess( 'You sold 12,336 units.', array( 'evidence' => array( 'Pieces sold: 12,336.' ) ) )['verdict'] );
	}

	public function test_without_records_a_loose_amount_is_marked_never_withheld(): void {
		$a = self::assess( 'A new roof costs $8,000, a repair $900, and a gutter $1,100.', array( 'evidence' => array( 'What does a roof cost?' ), 'records' => false ) );
		$this->assertSame( 'partial', $a['verdict'] );
		$this->assertCount( 3, $a['unbacked_figures'] );
	}

	/** @dataProvider own */
	public function test_the_persons_own_numbers_and_what_follows_from_them_pass( string $asked, string $said, string $also ): void {
		$a = ZDZ_Answer_Authority::assess( $said, array( 'evidence' => array( $asked, $also ), 'own_words' => $asked, 'records' => false ) );
		$this->assertSame( 'ok', $a['verdict'], json_encode( $a ) );
	}

	public static function own(): array {
		return array(
			'their amount'          => array( 'We pay $1,250 a month for ads. Is that a lot?', '$1,250 a month is usual.', '' ),
			'their amount, no sign' => array( 'we made 660k last year', 'With $660,000 you are ahead.', '' ),
			'their rate'            => array( 'What is 10% of $660,000?', 'That is $66,000.', '' ),
			'after a discount'      => array( 'Take 15% off $200', 'That leaves $170.', '' ),
			'hours times a rate'    => array( 'I charge 45 an hour and worked 6 hours', 'That is $270.', '' ),
			'a count of a price'    => array( 'what do 3 repairs cost', 'Three repairs come to $135.', 'A repair costs $45.' ),
			'the sum is shown'      => array( 'what do the visits cost in a year', '4 visits × $35 = $140.', 'Each visit: $35' ),
			'a table with no signs' => array( 'what does the care plan cost', 'The plan is $35 the first year and $45 the second.', "Year 1 | 35\nYear 2 | 45.00" ),
		);
	}

	public function test_with_records_the_arithmetic_an_answer_shows_is_no_proof(): void {
		$a = self::assess( '7 × $300.50 = $2,103.50.' );
		$this->assertSame( array( '$2,103.50' ), $a['unbacked_figures'] );
	}

	public function test_what_the_server_wrote_and_a_letter_are_not_the_answers_figures(): void {
		$card = "**From Commission:**\nAlex, May: \$1,240.55 on 9 jobs.";
		$this->assertSame( 'ok', self::assess( "Here it is.\n\n" . $card, array( 'server_text' => array( $card ) ) )['verdict'] );
		$this->assertSame( 'ok', self::assess( 'Your new price is $999.', array( 'figures' => 'skip', 'records' => false ) )['verdict'] );
	}

	public function test_a_business_that_withholds_every_loose_amount_still_does(): void {
		$GLOBALS['zdz_test_filters']['zdz_answer_authority_thresholds'] = function ( $d ) {
			return array( 'unbacked_figure' => 'refuse' ) + $d;
		};
		$this->assertSame( 'refuse', self::assess( 'A new roof costs $8,000.', array( 'evidence' => array( 'x' ), 'records' => false ) )['verdict'] );
	}

	public function test_amounts_are_read_as_the_business_writes_them(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => 'EUR', 'currency_sign' => '€', 'number_format' => '1.234,56' ) );
		ZDZ_Business_Profile::flush();
		$on = array( 'evidence' => array( 'Gesamt €1.500,50, Riverton €1.200,00' ), 'records' => true );
		$this->assertSame( 'ok', ZDZ_Answer_Authority::assess( 'Im Mai 1.500,50 €, davon €1.200.', $on )['verdict'] );
		$this->assertSame( 'refuse', ZDZ_Answer_Authority::assess( 'Im Mai 9.900,00 €.', $on )['verdict'] );
		$this->assertSame( 'ok', ZDZ_Answer_Authority::assess( 'Zusammen €2.700,50.', $on )['verdict'] );
		$GLOBALS['zdz_test_options']['zdz_business_profile']['locale']['number_format'] = '1 234,56';
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( '€1 950' ), array_column( ZDZ_Figure_Check::figures_of( 'You earned €1 950 in commission.' ), 'raw' ) );
		$this->assertSame( array( '1 950,80 €' ), array_column( ZDZ_Figure_Check::money_in( 'Le total est de 1 950,80 €.' ), 'raw' ), 'typed with a plain space' );
	}

	public function test_an_amount_before_the_word_in_is_no_measure(): void {
		$raw = static function ( string $t ): array { return array_column( ZDZ_Figure_Check::figures_of( $t ), 'raw' ); };
		$this->assertSame( array( '$48,771.90', '$310', '$ 95' ), $raw( 'You earned $48,771.90 in commission, $310 in tips, and $ 95 in cash.' ) );
		$this->assertSame( array(), $raw( 'It is 36 in wide, 7.5 ft high, 12-in deep, and 1,200 mm long.' ), 'and a measure is still none' );
	}

	public function test_a_written_number_is_read(): void {
		foreach ( array( '$1,234.50' => 1234.5, '1.234,50' => 1234.5, '1 234' => 1234.0, '$1.2K' => 1200.0, '$2 million' => 2000000.0, "1'250.75" => 1250.75, '1500.5' => 1500.5, '33.333333' => 33.33, 'none' => null ) as $raw => $v ) {
			$this->assertSame( $v, ZDZ_Figure_Check::value( (string) $raw ), (string) $raw );
		}
	}

	/* ─────────────────────────── what the assistant says it did ─────────────────────────── */

	/** @dataProvider ordinary */
	public function test_talking_about_a_record_is_no_claim( string $text, string $asked = '' ): void {
		$a = ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => array( 'evidence' => array(), 'asked' => ZDZ_Answer_Authority::asked_outcomes( $asked ) ) ) );
		$this->assertSame( array( 'ok', $text ), array( $a['verdict'], $a['text'] ) );
	}

	public static function ordinary(): array {
		return array(
			array( 'Two are paid and one is open.' ),
			array( 'Jordan is booked on Tuesday from 9 to 11.' ),
			array( 'Open Estimates and press Send. Once it is sent, the customer gets a link.', 'How do I send an estimate here?' ),
			array( 'The estimate was accepted, and the visit has been scheduled.' ),
			array( 'Estimate 1042 has been sent; 1043 is a draft.', 'make me a list of open estimates' ),
			array( 'Estimate 1042 was sent on 3 May.', 'send me the open estimates' ),
			array( 'Alex wrote: "I have paid the invoice."' ),
			array( 'I have not sent anything.', 'send it to Alex' ),
			array( 'Should I send it? It has been approved.' ),
			array( 'It has been sent on 3 May.', 'please send the estimate to Alex' ),
		);
	}

	public function test_the_i_of_a_draft_is_the_person_who_sends_it(): void {
		$draft = "[ZDZ_EMAIL_DRAFT:Alex]\nTo: alex@example.com\nSubject: Hi\n---\nI have sent you the estimate.\n[/ZDZ_EMAIL_DRAFT]";
		$with  = array( 'claims' => 'own', 'evidence' => array(), 'drafts' => array( $draft ) );
		$this->assertSame( 'ok', ZDZ_Answer_Authority::assess( "Here it is.\n" . $draft, $with )['verdict'] );
		$this->assertSame( 'refuse', ZDZ_Answer_Authority::assess( $draft . "\nI've sent it.", $with )['verdict'] );
	}

	/** @dataProvider claims */
	public function test_the_assistant_saying_it_did_something_is_withheld( string $text, string $asked = '' ): void {
		$a = ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => array( 'evidence' => array(), 'asked' => ZDZ_Answer_Authority::asked_outcomes( $asked ) ) ) );
		$this->assertSame( 'refuse', $a['verdict'], $text );
		$this->assertStringContainsString( 'system of record', $a['text'] );
	}

	public static function claims(): array {
		return array(
			array( 'I have sent the email to Alex.' ),
			array( 'I\'ve booked it for Tuesday.' ),
			array( "I\u{2019}ve just created the estimate." ),
			array( 'I went ahead and cancelled it.' ),
			array( 'I marked the invoice as paid.' ),
			array( 'Your email has been sent to Alex.', 'please send the email to Alex' ),
			array( 'The appointment has been successfully booked.', 'Book a visit with Jordan tomorrow at 9' ),
			array( 'Done! Sent it to Alex.', 'can you send it to Alex' ),
			array( 'The invoice is now paid.', 'mark invoice 1001 as paid' ),
		);
	}

	public function test_a_card_that_waits_for_confirm_is_kept_and_the_claim_beside_it_corrected(): void {
		$text = "I've created the estimate.\n[ZDZ_CONFIRM:" . str_repeat( 'a', 32 ) . ']';
		$a    = ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => array( 'evidence' => array(), 'pending' => true ) ) );
		$this->assertSame( 'partial', $a['verdict'] );
		$this->assertStringStartsWith( $text, $a['text'] );
		$this->assertStringContainsString( 'nothing has been done yet', $a['text'] );
	}

	public function test_what_leaves_the_site_may_still_name_no_outcome_the_records_do_not_show(): void {
		$say = array( 'channel' => 'email', 'text' => 'The invoice has been paid.', 'context' => array() );
		$this->assertSame( 'refuse', ZDZ_Answer_Authority::gate( $say )['verdict'] );
		$this->assertSame( 'ok', ZDZ_Answer_Authority::gate( array( 'context' => array( 'sor_outcomes' => array( 'paid' ) ) ) + $say )['verdict'] );
	}
}
