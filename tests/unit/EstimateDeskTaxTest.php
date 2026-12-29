<?php
/**
 * The tax of a Document desk document: what is stored, what the team's screen, the printed page, the customer's page, the
 * email, and the PDF say, what may be paid, and what an invoice made from an estimate comes to. The figures are worked out
 * by hand beside them. Without a tax in the Business Profile a document is the document it was.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';
foreach ( array( 'payment-plan', 'tax' ) as $zdz_dtax_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_dtax_f . '.php';
}
unset( $zdz_dtax_f );

final class EstimateDeskTaxTest extends TestCase {

	const ADMIN = 1;
	const SALES = 2;

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;

	protected function setUp(): void {
		list( $this->store, $db ) = zdz_test_deskcore_start( array( self::ADMIN => array( 'administrator', 'AA', 'Alex' ), self::SALES => array( 'zdz_sales', 'BB', 'Jordan' ) ) );
		self::charge( array() );
		$db->insert( 'wp_' . ZDZ_Item_Engine::ITEMS_TABLE, array( 'id' => 'handbook', 'type' => 'product', 'display_name' => 'Handbook', 'aliases' => '["Handbook"]', 'negative_aliases' => '[]', 'attributes' => '{"tax":"VAT 7"}' ) );
		ZEST_Tax::$connected = static function () { return false; };
	}

	protected function tearDown(): void {
		ZEST_Tax::$connected = null;
		zdz_test_deskcore_end();
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
	}

	private static function charge( array $rates, bool $inside = false ): void {
		$rows = array();
		foreach ( $rates as $r ) {
			$rows[] = array( 'name' => $r[0], 'percent' => $r[1], 'usual' => $r[2] ?? false );
		}
		$now        = (array) get_option( ZDZ_Business_Profile::OPTION, array() );
		$now['tax'] = array( 'rates' => $rows, 'prices_include' => $inside ? 'yes' : '' );
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = $now;
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
	}

	/** Two widgets at 100.50 and three handbooks at 33.33: 201.00 and 99.99, 300.99 in all. */
	const LINES = array( array( 'name' => 'Widget', 'description' => 'blue', 'qty' => '2', 'rate' => '100.50' ), array( 'name' => 'Handbook', 'qty' => '3', 'rate' => '33.33' ) );

	private function press( string $what, array $post, int $uid = self::SALES ): ZDZ_Test_DeskCore_Reply {
		return zdz_test_deskcore_press( $uid, $what, $post );
	}

	private function save( array $over = array() ): ZDZ_Test_DeskCore_Reply {
		return $this->press( 'save', $over + array( 'kind' => 'estimate', 'customer' => array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com', 'zip' => '00001' ), 'lines' => self::LINES, 'from_old' => '' ) );
	}

	private function made( array $over = array() ): string {
		$r = $this->save( $over );
		$this->assertTrue( $r->ok, $r->getMessage() );
		return (string) $r->data['id'];
	}

	private function open( string $id ): array {
		$r = $this->press( 'get', array( 'id' => $id ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		return $r->data;
	}

	private static function call( string $method, ...$args ) {
		$m = new ReflectionMethod( 'ZEST_Desk', $method );
		$m->setAccessible( true );
		return $m->invoke( null, ...$args );
	}

	/** What a document says of money, on every kind of paper: [ [ label, amount ] ]. */
	private function says( string $id ): array {
		return array_map( static function ( $r ) { return array( $r[0], $r[1] ); }, self::call( 'totals_rows', $this->open( $id )['print'] ) );
	}

	public function test_without_a_tax_nothing_is_there(): void {
		$id = $this->made();
		$g  = $this->open( $id );
		$this->assertSame( 30099, $this->store->docs[ $id ]['total_cents'] );
		$this->assertArrayNotHasKey( 'taxes', $g['doc']['totals'] );
		$this->assertArrayNotHasKey( 'taxes', $g['paper']['totals'] );
		$this->assertSame( array( '0.00', '300.99' ), array( $g['paper']['totals']['tax'], $g['paper']['totals']['total'] ) );
		foreach ( $this->store->opened( $id )['lines'] as $l ) {
			$this->assertArrayNotHasKey( 'tax', $l );
		}
		$this->assertFalse( $this->press( 'boot', array() )->data['tax'] );
	}

	public function test_a_tax_on_top(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ) );
		$this->assertTrue( $this->press( 'boot', array() )->data['tax'] );
		// 201.00 x 19% = 38.19; 99.99 x 7% = 6.9993, so 7.00; 300.99 + 45.19 = 346.18
		$live = $this->press( 'tax', array( 'lines' => self::LINES ) )->data;
		$want = array( array( 'label' => 'VAT 19% on $201.00', 'amount' => '38.19' ), array( 'label' => 'VAT 7% on $99.99', 'amount' => '7.00' ) );
		$this->assertSame( array( 'taxes' => $want, 'total' => '346.18' ), $live, 'what the editor shows before it is saved' );
		$id = $this->made();
		$this->assertSame( 34618, $this->store->docs[ $id ]['total_cents'], 'and what is stored' );
		$g = $this->open( $id );
		$this->assertSame( array( '300.99', '45.19', '346.18', $want ), array( $g['doc']['totals']['subtotal'], $g['doc']['totals']['tax'], $g['doc']['totals']['total'], $g['doc']['totals']['taxes'] ) );
		$this->assertSame( $want, $g['paper']['totals']['taxes'] );
		$this->assertSame( array( array( 'Subtotal', '$300.99' ), array( 'VAT 19% on $201.00', '$38.19' ), array( 'VAT 7% on $99.99', '$7.00' ), array( 'Estimate Total (USD)', '$346.18' ) ), $this->says( $id ), 'the customer\'s page, the email, and the PDF' );
		$mail = ZEST_Desk::email_html( $g['print'], '', 'Jordan', self::call( 'business' ) );
		foreach ( array( 'VAT 19% on $201.00', '$38.19', '$346.18' ) as $w ) {
			$this->assertStringContainsString( $w, $mail );
		}
		$sheet = self::call( 'pdf_sheet', $g['print'] );
		$this->assertStringContainsString( 'VAT 7% on $99.99', json_encode( $sheet ) );
		$this->assertStringNotContainsString( 'differs from its lines', (string) json_encode( $g ) );
	}

	public function test_a_change_and_a_list_that_changed(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		$id = $this->made();   // 300.99 x 19% = 57.1881
		$this->assertSame( 30099 + 5719, $this->store->docs[ $id ]['total_cents'] );
		self::charge( array( array( 'VAT', 21, true ) ) );
		$this->assertSame( 'VAT 19% on $300.99', $this->open( $id )['doc']['totals']['taxes'][0]['label'], 'what is made stays' );
		$r = $this->save( array( 'id' => $id, 'base_version' => '1' ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( 30099 + 6321, $this->store->docs[ $id ]['total_cents'], 'saved again: 300.99 x 21% = 63.2079, the list of today' );
		self::charge( array() );
		$this->assertSame( '364.20', $this->open( $id )['doc']['totals']['total'], 'and with no list at all it is still what it was' );
	}

	public function test_an_invoice_is_paid_with_its_tax(): void {
		self::charge( array( array( 'VAT', 20, true ) ) );
		$inv = $this->made( array( 'kind' => 'invoice', 'lines' => array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '100' ) ) ) );
		$g   = $this->open( $inv );
		$this->assertSame( array( '120.00', '120.00' ), array( $g['doc']['totals']['total'], $g['doc']['totals']['due'] ) );
		$b = ZEST_Desk::balance( $this->store->docs[ $inv ], $this->store->opened( $inv ), array( array( 'id' => 'p', 'amount_cents' => 5000, 'void' => 0, 'fb_state' => 'waiting' ) ) );
		$this->assertSame( array( 'desk', 5000, 7000 ), array( $b['state'], $b['paid'], $b['due'] ), 'what the customer is told is owed: 120.00 less 50.00' );
		$this->assertSame( array( 'Total', '$120.00' ), $this->says( $inv )[2] );
	}

	public function test_a_tax_inside(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ), true );
		// 201.00 x 19/119 = 32.0924, on 168.9076; 99.99 x 7/107 = 6.5414, on 93.4486
		$id = $this->made();
		$this->assertSame( 30099, $this->store->docs[ $id ]['total_cents'], 'the total is what the lines are' );
		$this->assertSame( array( array( 'Subtotal', '$300.99' ), array( 'Includes VAT 19% on $168.91', '$32.09' ), array( 'Includes VAT 7% on $93.45', '$6.54' ), array( 'Estimate Total (USD)', '$300.99' ) ), $this->says( $id ) );
		ZEST_Tax::$connected = static function () { return true; };
		$r = $this->save();
		$this->assertSame( array( false, 'tax_inside' ), array( $r->ok, $r->code() ), 'a billing system would add the tax once more: nothing is saved for it' );
		$this->assertCount( 1, $this->store->docs );
		$this->assertStringContainsString( 'billing system', (string) ZEST_Tax::refuse_inside( '' ) );
	}

	public function test_a_total_over_the_highest_is_refused_with_its_tax(): void {
		self::charge( array( array( 'VAT', 100, true ) ) );
		$max = (int) self::call( 'money_max', 'line' );
		$qty = (string) intdiv( (int) self::call( 'money_max', 'total' ), $max );
		$r   = $this->save( array( 'lines' => array( array( 'name' => 'Widget', 'qty' => $qty, 'rate' => (string) ( $max / 100 ) ) ) ) );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( 'The total is over', $r->getMessage() );
		$this->assertSame( array(), $this->store->docs );
	}
}
