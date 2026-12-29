<?php
/**
 * Two checks of an answer that need no model: does its total add up (ZDZ_Total_Check), and is a document given to its own
 * customer (ZDZ_Document_Check). And what the outbound gate says about what they find.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class AnswerTotalsTest extends TestCase {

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
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'], $GLOBALS['zdz_test_options']['blogname'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
	}

	/* ─────────────────────────── totals ─────────────────────────── */

	/** @dataProvider adds_up */
	public function test_a_total_that_belongs_to_its_rows_passes( string $text ): void {
		$this->assertSame( array(), ZDZ_Total_Check::run( $text ) );
	}

	public static function adds_up(): array {
		$table = "| Month | Billed | Avg job |\n|---|---|---|\n";
		return array(
			'a list'                              => array( "- Springfield: \$1,200.00\n- Northtown: \$300.50\n- Total: \$1,500.50" ),
			'a table, with an average column'     => array( $table . "| May | \$1,000 | \$250 |\n| June | \$2,000 | \$400 |\n| **Total** | **\$3,000** | \$333 |" ),
			'an empty cell'                       => array( "| Who | Open | Paid |\n|---|---|---|\n| Alex | \$100 | \$200 |\n| Sam | - | \$50 |\n| Riley | \$40 | |\n| Total | \$140 | \$250 |" ),
			'a number without its sign'           => array( "| Who | Billed |\n|---|---|\n| Alex | \$100 |\n| Sam | 900 |\n| Riley | \$40 |\n| Total | \$1,040 |" ),
			'a line under a table of two columns' => array( "| Item | Price | Amount |\n|---|---|---|\n| Visit | \$35 | \$105 |\n| Part | \$20 | \$40 |\n\nTotal: \$145" ),
			'whole amounts'                       => array( "- May: \$1,001\n- June: \$2,001\n- July: \$3,000\n- Total: \$6,001" ),
			'thousands'                           => array( "- May: \$1.2K\n- June: \$2.4K\n- Total: \$3.6K" ),
			'rates beside the amounts'            => array( "- 3 visits × \$35 = \$105\n- 2 parts at \$20: \$40\n- Total: \$145" ),
			'averages beside the amounts'         => array( "- 2025: \$8,000 (avg \$800.50)\n- 2026: \$9,000 (avg \$900.10)\n- Total: \$17,000" ),
			'a limit in the label'                => array( "- May: \$8,000\n- June: \$9,000\nThe total for jobs of \$1,000 or more was good." ),
			'a sentence about a change'           => array( "- May: \$8,000\n- June: \$9,000\nTotal revenue fell \$1,000 since then." ),
			'a sentence about totals'             => array( "- May: \$8,000\n- June: \$9,000\nYour category totals put repairs at \$3,000." ),
			'a detail after the amount'           => array( "- Alex: \$3,725.00 of repairs, \$3,225.00 invoice total\n- Sam: \$300\n- Riley: \$200 total" ),
			'another measure'                     => array( "- May: \$8,000 billed\n- June: \$9,000 billed\n- Total: \$15,500 collected" ),
			'what is open among what is not'      => array( "- #1001: \$500 (paid)\n- #1002: \$300 (open)\n- Total outstanding: \$300" ),
			'the headline first'                  => array( "**Waiting for a bill:** 2 estimates · \$225.00\n- Alex: \$225.00\n- Sam: \$0.50\n\nTotal: 2 estimates · \$225.50" ),
			'another count first'                 => array( "**Overdue now:** 9 invoices · \$9,000.00\nAlex, \$500.00\nSam, \$600.00\nTotal: 2 invoices · \$1,100.00" ),
			'the block right above'               => array( "May was \$7,000 and good.\nJune: \$9,000\nThe jobs:\nAlex: \$500\nSam: \$600\n\nTotal: \$1,100" ),
			'documents and their lines'           => array( "Invoice for Alex: \$500.00\n- Repair: \$300.00\n- Parts: \$200.00\nInvoice for Sam: \$600.00\n- Repair: \$600.00\n\nTotal: 2 jobs · \$1,100.00" ),
			'customers and what each bought'      => array( "**1. Alex Example:** \$4,200 · 2 invoices\nRepairs \$3,100; Parts \$1,000.\n**2. Sam Example:** \$1,535\nRepairs \$1,500.\n**Both together, total:** \$5,735" ),
			'age groups beside the invoices'      => array( "1-30 days late: \$500\nOver 90 days: \$600\n- Alex: \$500\n- Sam: \$600\nTotal: \$1,100" ),
			'the first few'                       => array( "Top 2 customers:\n- Alex: \$4,000\n- Sam: \$3,000\n- Total billed: \$94,500" ),
			'shares of a larger whole'            => array( "- Alex: \$4,000 (4%)\n- Sam: \$3,000 (3%)\n- Riley: \$2,000 (2%)\n- Total: \$100,000" ),
			'a subtotal, a discount, and a tax'   => array( "- Repair: \$300.00\n- Parts: \$200.00\n- Subtotal: \$500.00\n- Discount: \$50.00\n- Tax: \$36.00\n- Total: \$486.00" ),
			'the total of two subtotals'          => array( "- Repair: \$300\n- Parts: \$200\n- Subtotal: \$500\n- Visit: \$70\n- Call: \$30\n- Subtotal: \$100\n- Grand total: \$600" ),
			'two sections'                        => array( "## May\n- Alex: \$500\n- Sam: \$600\n## June\nTotal: \$9,000" ),
			'what could not be read'              => array( "- Repair: \$300\n- Parts: \$200\n- 4 lines (\$970) need manual review\n- Total: \$500" ),
		);
	}

	/** @dataProvider does_not */
	public function test_a_total_that_no_reading_of_the_rows_adds_up_to_is_found( string $text, float $printed, float $sum ): void {
		$bad = ZDZ_Total_Check::run( $text );
		$this->assertCount( 1, $bad, json_encode( $bad ) );
		$this->assertSame( $printed, $bad[0]['printed'] );
		$this->assertEqualsWithDelta( $sum, array_sum( $bad[0]['rows'] ), 0.001 );
	}

	public static function does_not(): array {
		return array(
			'a list'                  => array( "- Springfield: \$1,200.00\n- Northtown: \$300.50\n- Total: \$1,900.50", 1900.5, 1500.5 ),
			'a table'                 => array( "| Who | Billed | Paid |\n|---|---|---|\n| Alex | \$1,000 | \$900 |\n| Sam | \$2,000 | \$100 |\n| **Total** | **\$3,000** | \$1,400 |", 1400.0, 1000.0 ),
			'a table without a rule'  => array( "| Alex | \$1,000 |\n| Sam | \$2,000 |\n| Total | \$3,500 |", 3500.0, 3000.0 ),
			'under a table'           => array( "| Item | Price | Amount |\n|---|---|---|\n| Visit | \$35 | \$105 |\n| Part | \$20 | \$40 |\n\nTotal: \$190", 190.0, 145.0 ),
			'a bold label'            => array( "Repairs: \$300\nParts: \$250\n**Repairs and parts total:** \$700", 700.0, 550.0 ),
			'a subtotal'              => array( "- Repair: \$300\n- Parts: \$200\n- Category subtotal: \$700", 700.0, 500.0 ),
			'the first few, too low'  => array( "Top 2 customers:\n- Alex: \$4,000\n- Sam: \$3,000\n- Total: \$5,000", 5000.0, 7000.0 ),
			'cents'                   => array( "- Repair: \$300.00\n- Parts: \$200.00\n- Total: \$503.10", 503.1, 500.0 ),
		);
	}

	public function test_amounts_are_read_as_the_business_writes_them(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency_sign' => '€', 'number_format' => '1.234,56' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array(), ZDZ_Total_Check::run( "- May: 1.200,00 €\n- June: 300,50 €\n- Total: 1.500,50 €" ) );
		$this->assertCount( 1, ZDZ_Total_Check::run( "- May: 1.200,00 €\n- June: 300,50 €\n- Total: 1.900,50 €" ) );
	}

	public function test_a_name_that_begins_with_total_is_no_total(): void {
		$rows = "- Alex: \$500\n- Sam: \$600\n- Total Example: \$813";
		$this->assertCount( 1, ZDZ_Total_Check::run( $rows ) );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'identity' => array( 'trading_name' => 'Total Example' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array(), ZDZ_Total_Check::run( $rows ) );
		$this->assertCount( 1, ZDZ_Total_Check::run( "- Alex: \$500\n- Sam: \$600\n- Total Example total: \$1,813" ) );
	}

	/* ─────────────────────────── documents ─────────────────────────── */

	const READ = "INVOICES, newest first:\n- #1001 · 2026-08-01 · Sam Example · Springfield · \$945.00 · paid\n- #1042 · 2026-08-02 · Riley Example · Northtown · \$8,900.00 · open\nInvoice 1043, 2026-08-03, \$120.00\nCustomers this month: Jordan Sample, \$80.00";

	private static function pairs( string $answer, string $read = self::READ ): array {
		return ZDZ_Document_Check::run( $answer, array( $read ) );
	}

	public function test_a_name_the_records_do_not_show_with_a_document_is_found(): void {
		$bad = self::pairs( '- **#1001** | Casey Blakely | $8,900.00' );
		$this->assertCount( 1, $bad );
		$this->assertSame( array( '1001', 'Casey Blakely', '$8,900.00', true ), array( $bad[0]['number'], $bad[0]['name'], $bad[0]['amount'], $bad[0]['made_up'] ) );
		$near = self::pairs( 'Invoice #1001 for Casey Blakely is $945.00.' );
		$this->assertCount( 1, $near );
		$this->assertFalse( $near[0]['made_up'], 'the amount is the document\'s own' );
		$this->assertCount( 1, self::pairs( "| #1042 | Casey Blakely | open |" ) );
	}

	/** @dataProvider fine_pairs */
	public function test_other_pairs_are_left_alone( string $answer ): void {
		$this->assertSame( array(), self::pairs( $answer ) );
	}

	public static function fine_pairs(): array {
		return array(
			'its own customer'                 => array( '#1001: Sam Example, $945.00' ),
			'written the other way round'      => array( 'Invoice 1001 | Example, Sam | $945' ),
			'another amount of the same one'   => array( '#1042 · Riley Example · $4,000 still open' ),
			'a real name of another record'    => array( '#1001 · Jordan Sample · $945.00' ),
			'the town'                         => array( '#1001 · Springfield · $945.00' ),
			'a record that names nobody'       => array( '#1043 · Casey Blakely · $120.00' ),
			'a number that was not read'       => array( '#1099 · Casey Blakely · $120.00' ),
			'labels'                           => array( "**Next Step:** #1001, Paid, Due Tomorrow, \$945.00" ),
			'one capitalized word in a phrase' => array( 'Reminders went out for #1001 on Tuesday.' ),
			'what was done'                    => array( '#1001 · Garden bench repair · $945.00' ),
			'a link'                           => array( '[#1001](https://example.com/invoice/99120) Sam Example $945.00' ),
		);
	}

	/* ─────────────────────────── the gate ─────────────────────────── */

	private static function gate( string $text, array $context = array() ): array {
		return ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => $context + array( 'evidence' => array( self::READ ), 'records' => true, 'totals' => true ) ) );
	}

	public function test_the_gate_says_that_a_total_is_off_and_changes_nothing(): void {
		$text = "- Sam Example: \$945.00\n- Jordan Sample: \$80.00\n- Total: \$8,900.00";
		$g    = self::gate( $text );
		$this->assertSame( 'partial', $g['verdict'] );
		$this->assertStringStartsWith( $text, $g['text'] );
		$this->assertStringContainsString( '$8,900.00', substr( $g['text'], strlen( $text ) ) );
		$this->assertStringContainsString( '$1,025.00', substr( $g['text'], strlen( $text ) ) );
		$this->assertContains( 'total_reconcile', array_column( $g['dispositions'], 'code' ) );
		$right = "- Sam Example: \$945.00\n- Jordan Sample: \$80.00\n- Total: \$1,025.00";
		$this->assertSame( $right, self::gate( $right )['text'] );
		$this->assertSame( $text, self::gate( $text, array( 'totals' => false ) )['text'], 'only where the caller asks for it' );
	}

	public function test_what_the_server_wrote_itself_is_not_added_up(): void {
		$card = "- Repair: \$945.00\n- Parts: \$80.00\n- Total: \$8,900.00";
		$this->assertSame( 'ok', self::gate( "Here it is.\n\n" . $card, array( 'server_text' => array( $card ) ) )['verdict'] );
	}

	public function test_a_document_given_to_a_stranger_is_marked_and_a_made_up_one_is_withheld(): void {
		$g = self::gate( '#1001 is for Casey Blakely: $945.00.' );
		$this->assertSame( 'partial', $g['verdict'] );
		$this->assertStringContainsString( 'does not show Casey Blakely with #1001', $g['text'] );
		$g = self::gate( '#1001 · Casey Blakely · $8,900.00' );
		$this->assertSame( 'refuse', $g['verdict'] );
		$this->assertStringNotContainsString( 'Casey', $g['text'] );
		$this->assertStringContainsString( '#1001', $g['text'] );
		$this->assertSame( 'ok', self::gate( '#1001 · Casey Blakely · $8,900.00', array( 'records' => false ) )['verdict'], 'a turn that read no records has none to compare with' );
	}

	public function test_the_chat_asks_the_gate_for_both(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-answer-check.php';
		if ( ! class_exists( 'ZANA_Markers' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-markers.php';
		}
		ZANA_Answer_Check::begin( 'Who is #1001 for?' );
		ZANA_Answer_Check::read( self::READ );
		$c = ZANA_Answer_Check::context( 'x' );
		ZANA_Answer_Check::end();
		$this->assertTrue( $c['totals'] );
		$this->assertTrue( $c['records'] );
		$this->assertContains( self::READ, $c['evidence'] );
	}
}
