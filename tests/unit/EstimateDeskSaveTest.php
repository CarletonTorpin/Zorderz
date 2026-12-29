<?php
/**
 * Saving on the Document desk: one press makes one document, a change never lands on a document someone else has, and what
 * is stored is what was typed, cleaned.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskSaveTest extends TestCase {

	const ADMIN = 1;
	const SALES = 2;
	const TECH  = 3;

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;
	/** @var ZDZ_Test_DeskCore_DB */
	private $db;

	protected function setUp(): void {
		list( $this->store, $this->db ) = zdz_test_deskcore_start( array(
			self::ADMIN => array( 'administrator', 'AA', 'Alex' ),
			self::SALES => array( 'zdz_sales', 'BB', 'Jordan' ),
			self::TECH  => array( 'zdz_tech', 'CC', 'Sam' ),
		) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	private function form( array $over = array() ): array {
		return $over + array(
			'kind'     => 'estimate',
			'customer' => array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com', 'zip' => '00001' ),
			'lines'    => array( array( 'name' => 'Widget', 'description' => 'blue', 'qty' => '2', 'rate' => '100.50' ), array( 'name' => 'Visit', 'rate' => '10' ) ),
			'number'   => $this->number( 'E' ),
			'from_old' => '',
		);
	}

	private function number( string $letter, string $tail = 'ABCD' ): string {
		return 'DESK-' . $letter . '-' . wp_date( 'md' ) . '-' . $tail;
	}

	private function save( array $over = array(), int $uid = self::SALES ): ZDZ_Test_DeskCore_Reply {
		return zdz_test_deskcore_press( $uid, 'save', $this->form( $over ) );
	}

	/** Saves and answers the id. */
	private function made( array $over = array(), int $uid = self::SALES ): string {
		$r = $this->save( $over, $uid );
		$this->assertTrue( $r->ok, $r->getMessage() );
		return (string) $r->data['id'];
	}

	private function edit( string $id, array $over = array() ): array {
		return $this->form( $over + array( 'id' => $id, 'base_version' => (string) $this->store->docs[ $id ]['version'] ) );
	}

	/* ---- a new one ---- */

	public function test_a_new_estimate_is_stored_sealed_with_its_total(): void {
		$r = $this->save();
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array( $this->number( 'E' ), 1, '' ), array( $r->data['number'], $r->data['version'], $r->data['fb_client'] ) );
		$this->assertSame( array( 'uid' => self::SALES, 'name' => 'Jordan', 'initials' => 'BB', 'on_list' => true ), $r->data['for'] );
		$row = $this->store->docs[ $r->data['id'] ];
		$this->assertSame( array( 21100, self::SALES, 'estimate' ), array( $row['total_cents'], $row['created_by'], $row['kind'] ) );
		$this->assertStringNotContainsString( 'Morgan', json_encode( $row ) . $this->store->body[ $row['id'] ], 'no customer detail leaves this site readable' );
		$b = $this->store->opened( $row['id'] );
		$this->assertSame( array( 1, 'estimate', $row['number'], wp_date( 'Y-m-d' ) ), array( $b['v'], $b['kind'], $b['number'], $b['issued'] ) );
		$this->assertSame( array( 'id' => self::SALES, 'name' => 'Jordan' ), $b['made_by'] );
		$this->assertSame( array( 'name' => 'Widget', 'description' => 'blue', 'qty' => '2', 'rate_cents' => 10050 ), $b['lines'][0] );
		$this->assertSame( array( 'qty' => '1', 'rate_cents' => 1000 ), array_intersect_key( $b['lines'][1], array( 'qty' => 1, 'rate_cents' => 1 ) ) );
		$this->assertSame( 'Due upon completion', $b['terms'] );
		$this->assertSame( array( 'name' => 'Morgan Example', 'email' => 'morgan@example.com', 'for' => self::SALES, 'from_old' => array( 'k' => 'n' ) ), $this->store->label( $row['id'] ) );
	}

	public function test_the_same_press_twice_is_one_document(): void {
		$first = $this->save();
		$again = $this->save();
		$this->assertTrue( $again->data['again'] );
		$this->assertSame( $first->data['id'], $again->data['id'] );
		$this->assertCount( 1, $this->store->docs );
	}

	public function test_an_answer_lost_on_the_way_is_not_a_second_document(): void {
		$this->store->wrong['doc.create'] = array( 'lost' );
		$r = $this->save();
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertCount( 1, $this->store->docs );
		$this->assertSame( array_keys( $this->store->docs )[0], $r->data['id'] );
	}

	public function test_without_a_sure_answer_the_person_is_told_where_to_look(): void {
		$this->store->wrong['doc.create'] = array( 'lost', 'down' );
		$r = $this->save();
		$this->assertSame( array( 'unsure', $this->number( 'E' ) ), array( $r->code(), $r->data['number'] ) );
		$this->assertStringContainsString( $this->number( 'E' ), $r->getMessage() );
		$this->store->wrong['doc.create'] = array( 'server_error', 'number_taken' );
		$this->store->wrong['doc.find']   = array( 'down' );
		$this->assertSame( 'unsure', $this->save( array( 'number' => $this->number( 'E', 'WXYZ' ) ) )->code() );
		$this->assertCount( 1, $this->store->docs );
	}

	public function test_a_number_used_for_other_work_gets_a_new_one(): void {
		$one = $this->made();
		foreach ( array( array( 'lines' => array( array( 'name' => 'Widget', 'rate' => '7' ) ) ), array( 'customer' => array( 'first' => 'Robin', 'last' => 'Sample' ) ) ) as $other ) {
			$r = $this->save( $other );
			$this->assertNotSame( $this->number( 'E' ), $r->data['number'] );
			$this->assertNotSame( $one, $r->data['id'] );
		}
		$this->assertNotSame( $one, $this->save( array(), self::ADMIN )->data['id'], 'someone else pressed with that number' );
	}

	/** @dataProvider numbers_not_taken */
	public function test_a_number_that_is_not_the_page_s_own_is_not_used( string $number ): void {
		$r = $this->save( array( 'number' => str_replace( 'MMDD', wp_date( 'md' ), $number ) ) );
		$this->assertTrue( $r->ok );
		$this->assertTrue( ZEST_Docs_Gate::is_temp_number( $r->data['number'] ) );
		$this->assertNotSame( str_replace( 'MMDD', wp_date( 'md' ), $number ), $r->data['number'] );
	}

	public static function numbers_not_taken(): array {
		return array( 'an invoice s' => array( 'DESK-I-MMDD-ABCD' ), 'a gate code' => array( 'DESK-E-MMDD-GATE' ), 'an old day' => array( 'DESK-E-1301-ABCD' ), 'the billing system s' => array( '1001' ), 'none' => array( '' ) );
	}

	public function test_a_plain_refusal_is_said_as_it_is(): void {
		$this->store->wrong['doc.create'] = array( 'too_large' );
		$r = $this->save();
		$this->assertSame( array( 'too_large', ZEST_Docs_Gate::message_for( 'too_large' ) ), array( $r->code(), $r->getMessage() ) );
	}

	/** @dataProvider bad_lines */
	public function test_lines_that_cannot_be_read_are_refused( $lines, string $says ): void {
		$r = $this->save( array( 'lines' => $lines ) );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( $says, $r->getMessage() );
		$this->assertSame( array(), $this->store->docs );
	}

	public static function bad_lines(): array {
		return array(
			array( array(), 'at least one line' ), array( 'junk', 'at least one line' ), array( array( array( 'name' => ' ' ) ), 'at least one line' ),
			array( array( array( 'name' => 'Widget', 'rate' => '12,50' ) ), 'Line 1: the price' ), array( array( array( 'name' => 'Widget', 'rate' => '-5' ) ), 'Line 1: the price' ),
			array( array( array( 'name' => 'Widget', 'rate' => '5' ), array( 'name' => 'Visit', 'qty' => 'two', 'rate' => '5' ) ), 'Line 2: the quantity' ),
			array( array( array( 'name' => 'Widget', 'rate' => '5' ), array( 'name' => ' ', 'rate' => '60' ) ), 'Line 2 has a price and no words' ), array( array( array( 'name' => 'Widget', 'rate' => '5' ), array( 'rate' => 'sixty' ) ), 'Line 2 has a price and no words' ),
			array( array_fill( 0, 61, array( 'name' => 'Widget', 'rate' => '1' ) ), 'at most 60 lines' ),
			array( array_fill( 0, 11, array( 'name' => 'Widget', 'rate' => '99000' ) ), 'The total is over $1,000,000' ),
		);
	}

	/** The business's number format. Everything else about it stays as the other tests have it. */
	private function writes( string $format, string $sign ): void {
		ZDZ_Business_Profile::set( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'locale' => array( 'number_format' => $format, 'currency_sign' => $sign ) ) );
		ZDZ_Business_Profile::flush();
	}

	/** @dataProvider the_same_lines_in_other_formats */
	public function test_what_is_typed_the_business_s_way_is_stored_with_a_point( string $format, string $sign, array $typed ): void {
		$this->writes( $format, $sign );
		$lines = array();
		foreach ( $typed as list( $qty, $rate ) ) {
			$lines[] = array( 'name' => 'Widget', 'qty' => $qty, 'rate' => $rate );
		}
		$id = $this->made( array( 'lines' => $lines ) );
		$at = static function ( array $l ): array { return array( $l['qty'], $l['rate_cents'] ); };
		$b  = $this->store->opened( $id );
		$this->assertSame( array( array( '1.5', 123450 ), array( '2', 1250 ), array( '1', 50 ), array( '0.3333', 100000 ) ), array_map( $at, $b['lines'] ) );
		$this->assertSame( 185175 + 2500 + 50 + 33330, $this->store->docs[ $id ]['total_cents'] );
		$doc = zdz_test_deskcore_press( self::SALES, 'get', array( 'id' => $id ) )->data['doc'];
		$this->assertSame( array( '1.5', '1234.50', '1851.75' ), array( $doc['lines'][0]['qty'], $doc['lines'][0]['rate'], $doc['lines'][0]['amount'] ), 'what the page is told has a point in every format' );
		// opened, changed nowhere and saved again: the boxes hold the figures as the page writes them
		$again = array();
		foreach ( $doc['lines'] as $l ) {
			$again[] = array( 'name' => $l['name'], 'qty' => ZDZ_Business_Profile::typed_number( $l['qty'] ), 'rate' => ZDZ_Business_Profile::typed_number( $l['rate'] ) );
		}
		$r = zdz_test_deskcore_press( self::SALES, 'save', $this->edit( $id, array( 'lines' => $again ) ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array_map( $at, $b['lines'] ), array_map( $at, $this->store->opened( $id )['lines'] ) );
	}

	public static function the_same_lines_in_other_formats(): array {
		return array(
			'1,234.56' => array( '1,234.56', '$', array( array( '1.5', '1,234.50' ), array( '2', '12.5' ), array( '', '.5' ), array( '0.3333', '1000' ) ) ),
			'1.234,56' => array( '1.234,56', '€', array( array( '1,5', '1.234,50' ), array( '2', '12.50' ), array( '', ',5' ), array( '0,3333', '1.000' ) ) ),
			'1 234,56' => array( '1 234,56', 'kr', array( array( '1,5', "1\u{a0}234,50" ), array( '2', 'kr 12,5' ), array( '1', '0,50' ), array( '0,3333', "1\u{202f}000" ) ) ),
			"1'234.56" => array( "1'234.56", 'CHF ', array( array( '1.5', "1'234.50" ), array( '2', '12.50' ), array( '1', '.5' ), array( '0.3333', "CHF 1\u{2019}000" ) ) ),
		);
	}

	public function test_what_could_be_read_in_two_ways_is_refused_with_an_example(): void {
		$refused = function ( array $line, string $says ): void {
			$r = $this->save( array( 'lines' => array( array( 'name' => 'Widget' ) + $line ) ) );
			$this->assertFalse( $r->ok, json_encode( $line ) );
			$this->assertSame( $says, $r->getMessage(), json_encode( $line ) );
		};
		$this->writes( '1.234,56', '€' );
		foreach ( array( '1,234', '1,234.50', '1.234.50', '12,50,1', 'free' ) as $rate ) {
			$refused( array( 'rate' => $rate ), 'Line 1: the price does not look right. Type it like 1.234,50.' );
		}
		foreach ( array( '1.000', '1 000', '1.234,5', 'two' ) as $qty ) {
			$refused( array( 'qty' => $qty, 'rate' => '5' ), 'Line 1: the quantity does not look right. Type it like 1,5.' );
		}
		$refused( array( 'rate' => '-5' ), 'Line 1: the price does not look right.' );
		$this->writes( "1'234.56", 'CHF ' );
		$refused( array( 'rate' => '12,50' ), "Line 1: the price does not look right. Type it like 1\u{2019}234.50." );
		$this->writes( '1,234.56', '$' );   // the sentences are written for it
		$refused( array( 'rate' => '12,50' ), 'Line 1: the price does not look right.' );
		$refused( array( 'qty' => '1,5', 'rate' => '5' ), 'Line 1: the quantity does not look right.' );
		$this->assertSame( array(), $this->store->docs );
	}

	public function test_a_line_with_only_a_description_gets_a_name(): void {
		$b = $this->store->opened( $this->made( array( 'lines' => array( array( 'description' => "Fix the lamp\nand the shelf", 'rate' => '5' ) ) ) ) );
		$this->assertSame( array( 'Fix the lamp and the shelf', "Fix the lamp\nand the shelf" ), array( $b['lines'][0]['name'], $b['lines'][0]['description'] ) );
	}

	/* ---- the due date and the terms ---- */

	public function test_a_due_date_is_an_invoice_s_and_within_a_year(): void {
		$day = static function ( int $n ): string {
			return gmdate( 'Y-m-d', time() + $n * DAY_IN_SECONDS );
		};
		$inv = array( 'kind' => 'invoice', 'number' => $this->number( 'I' ) );
		$this->assertSame( 'due_not_invoice', $this->save( array( 'due' => $day( 3 ) ) )->code() );
		foreach ( array( $day( -1 ), $day( 370 ), '2026-02-30', 'soon' ) as $bad ) {
			$this->assertSame( 'due_invalid', $this->save( $inv + array( 'due' => $bad ) )->code(), $bad );
		}
		$id = $this->made( $inv + array( 'due' => $day( 30 ) ) );
		$b  = $this->store->opened( $id );
		$this->assertSame( $day( 30 ), $b['due'] );
		$this->assertSame( 'Due by ' . gmdate( 'F j, Y', strtotime( $day( 30 ) ) ), $b['terms'] );
		$this->assertSame( $day( 30 ), $this->store->label( $id )['due'] );
		// taken off again: the terms the app wrote go back to the usual ones; terms a person typed stay
		$this->assertTrue( zdz_test_deskcore_press( self::SALES, 'save', $this->edit( $id, array( 'due' => '', 'terms' => $b['terms'] ) ) )->ok );
		$b = $this->store->opened( $id );
		$this->assertArrayNotHasKey( 'due', $b );
		$this->assertSame( 'Due upon completion', $b['terms'] );
		zdz_test_deskcore_press( self::SALES, 'save', $this->edit( $id, array( 'due' => $day( 9 ), 'terms' => 'Half now' ) ) );
		$this->assertSame( 'Half now', $this->store->opened( $id )['terms'] );
	}

	public function test_a_field_not_sent_keeps_what_is_stored(): void {
		$due = gmdate( 'Y-m-d', time() + 9 * DAY_IN_SECONDS );
		$id  = $this->made( array( 'kind' => 'invoice', 'number' => $this->number( 'I' ), 'due' => $due ) );
		zdz_test_deskcore_press( self::SALES, 'save', $this->edit( $id ) );
		$this->assertSame( $due, $this->store->opened( $id )['due'] );
	}

	/* ---- the reference ---- */

	public function test_the_reference_is_the_postal_code_and_the_work_s_code(): void {
		$c = array( 'zip' => '00001-1234' );
		$l = array( array( 'name' => 'Location', 'description' => 'near the widget works' ), array( 'name' => 'Big gadget', 'description' => '' ) );
		$this->assertSame( '', ZEST_Desk::suggest_reference( $c, $l ), 'no codes: no reference' );
		$none = zdz_test_deskcore_press( self::SALES, 'boot' )->data['reference'];
		$this->assertSame( array( '', array() ), array( $none['write'], $none['words'] ), 'and the page says nothing of one' );
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] = array( 'reference_code' => array( 'categories' => array( 'widget' => 'WI', 'gadget' => 'GA' ) ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( '00001-GA', ZEST_Desk::suggest_reference( $c, $l ), 'the line that says where is not the work' );
		$this->assertSame( '', ZEST_Desk::suggest_reference( array( 'zip' => 'AB1 2CD' ), $l ) );
		$this->assertSame( '1234-GA', ZEST_Desk::suggest_reference( array( 'zip' => '1234' ), $l ) );
		$this->db->item( 'sprocket', array( 'display_name' => 'Sprocket', 'aliases' => array( 'cog wheel' ), 'attributes' => array( 'reference_code' => 'SP' ) ) );
		ZDZ_Item_Engine::flush();
		$this->assertSame( '00001-SP', ZEST_Desk::suggest_reference( $c, array( array( 'name' => 'New cog wheel' ) ) ), 'a product s own code, by any of its names' );
		$words = zdz_test_deskcore_press( self::SALES, 'boot' )->data['reference'];
		$this->assertSame( array( '{postal}-{category}', '-', array( array( 'widget', 'WI' ), array( 'gadget', 'GA' ), array( 'sprocket', 'SP' ), array( 'cog wheel', 'SP' ) ), true ), array( $words['write'], $words['sep'], $words['words'], $words['coded'] ) );
		$other = array( array( 'name' => 'Visit' ) );
		$this->assertSame( '', ZEST_Desk::suggest_reference( $c, $other ), 'nothing on it has a code' );
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::KEPT ] = ZDZ_Doc_Conventions::PATTERNS_BEFORE;
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( array( '00001', '00001-GA' ), array( ZEST_Desk::suggest_reference( $c, $other ), ZEST_Desk::suggest_reference( $c, $l ) ), 'an updated site goes on writing the postal code alone' );
		$words = zdz_test_deskcore_press( self::SALES, 'boot' )->data['reference'];
		$this->assertSame( array( '{postal}-{category}', false ), array( $words['write'], $words['coded'] ) );
	}

	public function test_an_empty_reference_is_filled_in_and_a_typed_one_is_kept(): void {
		$this->assertSame( '', $this->store->opened( $this->made() )['reference'], 'a business without codes' );
		$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] = array( 'reference_code' => array( 'categories' => array( 'widget' => 'WI' ) ) );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( '00001-WI', $this->store->opened( $this->made( array( 'number' => $this->number( 'E', 'ABCE' ) ) ) )['reference'] );
		$this->assertSame( 'My own 7', $this->store->opened( $this->made( array( 'reference' => " My\u{200B} own 7 ", 'number' => '' ) ) )['reference'] );
		$this->assertSame( 100, strlen( $this->store->opened( $this->made( array( 'reference' => str_repeat( 'é', 90 ), 'number' => '' ) ) )['reference'] ) );
	}

	/** The desk's own number in a reference would make two documents look like one to the billing system. */
	public function test_a_reference_never_holds_a_desk_number(): void {
		foreach ( array( 'DESK-E-0105-ABCD', 'see desk-i-0105-wxyz', "DESK-E-01\u{200B}05-ABCD" ) as $bad ) {
			$this->assertSame( 'reference_invalid', $this->save( array( 'reference' => $bad ) )->code(), $bad );
		}
		$GLOBALS['zdz_test_filters']['zest_desk_reference'] = static function () {
			return 'DESK-E-0105-ABCD';
		};
		$this->assertSame( '', $this->store->opened( $this->made() )['reference'] );
	}

	/* ---- changing one ---- */

	public function test_a_change_lands_on_the_version_it_started_from(): void {
		$id = $this->made();
		$e  = $this->edit( $id, array( 'lines' => array( array( 'name' => 'Widget', 'rate' => '30' ) ), 'notes' => 'By the desk' ) );
		$r  = zdz_test_deskcore_press( self::SALES, 'save', $e );
		$this->assertSame( array( $id, 2 ), array( $r->data['id'], $r->data['version'] ) );
		$b = $this->store->opened( $id );
		$this->assertSame( array( 'By the desk', array( 'id' => self::SALES, 'name' => 'Jordan' ), 3000 ), array( $b['notes'], $b['edited_by'], $this->store->docs[ $id ]['total_cents'] ) );
		$this->assertSame( 'changed', zdz_test_deskcore_press( self::SALES, 'save', $e )->code() );
	}

	/** @dataProvider closed_documents */
	public function test_a_document_someone_else_has_never_changes( array $row, string $code ): void {
		$id = $this->made();
		$this->store->docs[ $id ] = $row + $this->store->docs[ $id ];
		$r = zdz_test_deskcore_press( self::ADMIN, 'save', $this->edit( $id ) );
		$this->assertSame( $code, $r->code() );
		$this->assertNotContains( 'doc.update', $this->store->ops() );
	}

	public static function closed_documents(): array {
		return array(
			array( array( 'approved_at' => '2026-01-05T10:00:00Z' ), 'approved' ), array( array( 'fb_state' => 'done' ), 'locked' ), array( array( 'fb_state' => 'sending' ), 'locked' ),
			array( array( 'fb_state' => 'check' ), 'locked' ), array( array( 'fb_checked' => 1 ), 'locked' ), array( array( 'status' => 'void' ), 'locked' ),
		);
	}

	public function test_whom_it_is_for_may_look_and_not_edit(): void {
		$id = $this->made( array( 'for_uid' => self::TECH ) );
		$d  = zdz_test_deskcore_press( self::TECH, 'get', array( 'id' => $id ) )->data['doc'];
		$this->assertSame( array( false, true, 'Jordan' ), array( $d['editable'], $d['changeable'], $d['ask_maker'] ) );
		$this->assertSame( 'That document was not found.', zdz_test_deskcore_press( self::TECH, 'save', $this->edit( $id ) )->getMessage() );
		$this->assertTrue( zdz_test_deskcore_press( self::ADMIN, 'get', array( 'id' => $id ) )->data['doc']['editable'] );
	}

	/** An administrator chose another person meanwhile: the editor's older idea never undoes it without a word. */
	public function test_the_editor_says_whom_it_started_from(): void {
		$id = $this->made();
		$GLOBALS['zdz_test_options'][ ZEST_Desk::FOR_OVERRIDE ] = array( $id => self::TECH );
		$e = $this->edit( $id, array( 'for_uid' => self::ADMIN, 'for_seen' => self::SALES ) );
		$this->assertSame( 'for_changed', zdz_test_deskcore_press( self::SALES, 'save', $e )->code() );
		$this->assertSame( 1, $this->store->docs[ $id ]['version'] );
		// seen, and sent again as it was: the administrator's choice stays
		$this->assertTrue( zdz_test_deskcore_press( self::SALES, 'save', $this->edit( $id, array( 'for_uid' => self::TECH, 'for_seen' => self::TECH ) ) )->ok );
		$this->assertSame( array( $id => self::TECH ), $GLOBALS['zdz_test_options'][ ZEST_Desk::FOR_OVERRIDE ] );
		// seen, and changed to someone else: the later choice wins, and the older one goes
		$this->assertTrue( zdz_test_deskcore_press( self::SALES, 'save', $this->edit( $id, array( 'for_uid' => self::ADMIN, 'for_seen' => self::TECH ) ) )->ok );
		$this->assertSame( array(), $GLOBALS['zdz_test_options'][ ZEST_Desk::FOR_OVERRIDE ] );
		$this->assertSame( array( 'uid' => self::ADMIN ), $this->store->opened( $id )['for'] );
	}

	/* ---- an invoice from an estimate ---- */

	public function test_an_invoice_made_from_an_estimate(): void {
		$est = $this->made();
		$inv = $this->made( array( 'kind' => 'invoice', 'number' => $this->number( 'I' ), 'from_id' => $est ) );
		$this->assertSame( $est, $this->store->docs[ $inv ]['from_doc'] );
		$this->assertSame( $this->number( 'E' ), $this->store->opened( $inv )['from_number'] );
		$this->assertStringContainsString( 'from an estimate only', $this->save( array( 'kind' => 'invoice', 'number' => '', 'from_id' => $inv ) )->getMessage() );
		$this->assertStringContainsString( 'from an estimate only', $this->save( array( 'number' => '', 'from_id' => $est ) )->getMessage() );
		$this->assertSame( 'That document was not found.', $this->save( array( 'kind' => 'invoice', 'number' => '', 'from_id' => $est ), self::TECH )->getMessage() );
	}

	public function test_a_second_invoice_of_the_same_estimate_is_asked_about(): void {
		$est  = $this->made();   // 211.00
		$part = static function ( string $rate ): array { return array( 'lines' => array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => $rate ) ) ); };
		$one  = $this->made( array( 'kind' => 'invoice', 'number' => $this->number( 'I', 'AAAA' ), 'from_id' => $est ) + $part( '100' ) );
		$this->made( array( 'kind' => 'invoice', 'number' => $this->number( 'I', 'BBBB' ), 'from_id' => $est ) + $part( '111' ) );
		$this->assertCount( 3, $this->store->docs, 'a deposit and the rest are two invoices, and nothing is asked' );
		$more = array( 'kind' => 'invoice', 'number' => $this->number( 'I', 'CCCC' ), 'from_id' => $est ) + $part( '50' );
		$r    = $this->save( $more );
		$this->assertFalse( $r->ok );
		$this->assertSame( array( 'invoiced', true ), array( $r->data['code'], $r->data['fb_invoice']['ours'] ) );
		$this->assertArrayNotHasKey( 'keys', $r->data['fb_invoice'] );
		$this->assertStringContainsString( 'already has invoice ' . $r->data['fb_invoice']['number'] . ' on the desk, for $1', $r->getMessage() );
		$this->assertCount( 3, $this->store->docs, 'and nothing was saved' );
		$this->assertTrue( $this->save( array( 'second_invoice' => 'desk:' . $one ) + $more )->ok, 'a yes that names one of them stands' );
		$again = $this->save( array( 'second_invoice' => 'desk:' . $one ) + $more );
		$this->assertSame( array( true, true ), array( $again->ok, $again->data['again'] ), 'the same press again is the same invoice' );
		$other = $this->made( array( 'number' => $this->number( 'E', 'DDDD' ) ) );
		$this->assertTrue( $this->save( array( 'kind' => 'invoice', 'number' => $this->number( 'I', 'EEEE' ), 'from_id' => $other ) )->ok, 'another estimate has its own' );
	}

	public function test_the_press_whose_answer_was_lost_is_not_asked_about_its_own_invoice(): void {
		$est  = $this->made();
		$form = array( 'kind' => 'invoice', 'number' => $this->number( 'I' ), 'from_id' => $est );
		$inv  = $this->made( $form );
		$r    = $this->save( $form );
		$this->assertSame( array( true, true, $inv ), array( $r->ok, $r->data['again'], $r->data['id'] ) );
	}

	public function test_an_invoice_that_was_voided_or_is_in_the_billing_system_is_no_second_one_here(): void {
		foreach ( array( 'status' => 'void', 'fb_state' => 'done' ) as $k => $v ) {
			$est = $this->made( array( 'number' => '' ) );
			$inv = $this->made( array( 'kind' => 'invoice', 'number' => '', 'from_id' => $est ) );
			$this->store->docs[ $inv ][ $k ] = $v;
			$this->assertTrue( $this->save( array( 'kind' => 'invoice', 'number' => '', 'from_id' => $est ) )->ok, $k );
		}
	}

	public function test_what_an_estimate_was_made_from_goes_on_to_its_invoice(): void {
		$this->db->estimate( array( 'created_by' => self::SALES ) );
		$est = $this->made( array( 'from_fb' => '1001', 'number' => '' ) );
		$inv = $this->made( array( 'kind' => 'invoice', 'number' => '', 'from_id' => $est ), self::ADMIN );
		$this->assertSame( array( 'kind' => 'estimate', 'id' => '501' ), $this->store->opened( $inv )['from_old'] );
	}

	/* ---- starting from an estimate the app has ---- */

	public function test_an_estimate_the_app_has_fills_the_form(): void {
		$this->db->estimate( array(
			'created_by' => self::SALES, 'salesperson' => 'CC', 'customer_street' => '1 Main Street', 'customer_zip' => '00001', 'notes' => 'internal words', 'reference' => '00001-WI',
			'items_json' => '[{"description":"Widget","sub_description":"blue","unit_price":100.5,"quantity":2},{"name":"Visit","full_description":"Visit","rate":"10"},{"description":""}]',
		) );
		$r = zdz_test_deskcore_press( self::SALES, 'prefill', array( 'fb_number' => '#1001' ) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		$this->assertSame( array( array( 'name' => 'Widget', 'description' => 'blue', 'qty' => '2', 'rate' => '100.50' ), array( 'name' => 'Visit', 'description' => '', 'qty' => '1', 'rate' => '10.00' ) ), $r->data['lines'] );
		$this->assertSame( array( 'Morgan', 'Example', '1 Main Street' ), array( $r->data['customer']['first'], $r->data['customer']['last'], $r->data['customer']['street'] ) );
		$this->assertSame( array( '', '1001', '00001-WI' ), array( $r->data['notes'], $r->data['from_fb'], $r->data['reference'] ), 'internal words stay where they are' );
		$this->assertSame( self::TECH, $r->data['for_uid'], 'the salesperson the row names' );
	}

	public function test_someone_else_s_estimate_fills_nothing(): void {
		$this->db->estimate( array( 'created_by' => self::ADMIN ) );
		$r = zdz_test_deskcore_press( self::SALES, 'prefill', array( 'fb_number' => '1001' ) );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( 'no estimate #1001 that you can open', $r->getMessage() );
		$this->assertSame( $r->getMessage(), str_replace( '1002', '1001', zdz_test_deskcore_press( self::SALES, 'prefill', array( 'fb_number' => '1002' ) )->getMessage() ), 'the same words as for one that is not there' );
		$this->assertFalse( zdz_test_deskcore_press( self::SALES, 'prefill', array( 'fb_number' => "1' OR 1=1" ) )->ok );
		$id = $this->made( array( 'from_fb' => '1001' ) );
		$this->assertSame( array( '', array( 'kind' => 'none' ) ), array( $this->store->opened( $id )['from_fb'], $this->store->opened( $id )['from_old'] ), 'nor does saving take it' );
	}

	/* ---- the price list ---- */

	public function test_the_price_list_holds_prices_and_never_a_cost(): void {
		$this->db->item( 'widget', array( 'display_name' => 'Widget', 'aliases' => array( 'thing' ), 'unit_noun_singular' => 'unit', 'attributes' => array( 'cost' => 41.5, 'line_description' => 'in [color]' ) ), array( 'per_unit', array( 'rate' => 100 ) ) );
		$this->db->item( 'labor', array( 'display_name' => 'Labor' ), array( 'per_hour', array( 'rate' => 90 ) ) );
		$this->db->item( 'cloth', array( 'display_name' => 'Cloth' ), array( 'per_area', array( 'rate' => 3, 'area_basis' => 'sq_ft', 'min_charge' => 50 ) ) );
		$this->db->item( 'made', array( 'display_name' => 'Made to order' ), array( 'formula', array( 'markup' => 2, 'cost' => 41.5 ) ) );
		$this->db->item( 'part', array( 'display_name' => 'A part', 'sellable' => 'component' ), array( 'flat', array( 'amount' => 5 ) ) );
		$this->db->item( 'old', array( 'display_name' => 'Gone', 'active' => 0 ), array( 'flat', array( 'amount' => 5 ) ) );
		$r     = zdz_test_deskcore_press( self::SALES, 'prices' )->data;
		$items = array_column( $r['items'], null, 'item' );
		ksort( $items );
		$this->assertSame( array( 'Cloth', 'Labor', 'Made to order', 'Widget' ), array_keys( $items ) );
		$this->assertSame( array( 10000, 'per unit', 'Widget thing', 'in [color]' ), array( $items['Widget']['price_cents'], $items['Widget']['hint'], $items['Widget']['words'], $items['Widget']['desc'] ) );
		$this->assertSame( array( null, '$90.00 an hour' ), array( $items['Labor']['price_cents'], $items['Labor']['hint'] ) );
		$this->assertSame( array( null, "$3.00 per sq ft \u{00B7} $50.00 at least" ), array( $items['Cloth']['price_cents'], $items['Cloth']['hint'] ) );
		$this->assertSame( array( null, '' ), array( $items['Made to order']['price_cents'], $items['Made to order']['hint'] ) );
		$this->assertStringNotContainsString( '41.5', json_encode( $r ) );
	}

	public function test_a_row_of_the_price_book_whose_words_hold_its_cost_is_left_out(): void {
		$row = static function ( string $sku, string $label, $price = 120 ): array {
			return array( 'sku' => $sku, 'label' => $label, 'price' => $price, 'cost' => 999.25 );
		};
		$this->db->item( 'cases', array( 'display_name' => 'Cases', 'attributes' => array( 'price_book_family' => 'cases' ) ), array( 'grid', array( 'variants' => array( $row( 'A1', 'Case 12x24' ), $row( 'A2', 'Case (41.50 to us)' ), $row( 'A3', 'Case, by hand', null ) ) ) ) );
		$GLOBALS['zdz_test_options'][ ZDZ_Price_Book::COSTS_OPT ] = array( 'items' => array( 'A1' => array( 'cost' => 55 ), 'A2' => array( 'cost' => 41.5 ) ) );
		$r = zdz_test_deskcore_press( self::SALES, 'prices' )->data;
		$this->assertSame( array( array( 'book', 'Cases', 'Case 12x24', 12000 ) ), array_map( static function ( $i ) {
			return array( $i['src'], $i['group'], $i['item'], $i['price_cents'] );
		}, $r['items'] ), 'the family\'s own line is not there twice, nor one quoted by hand' );
		$this->assertStringNotContainsString( '999.25', json_encode( $r ) );
		$this->assertStringNotContainsString( '55', json_encode( $r['items'] ) );
	}

	public function test_who_may_not_see_prices_gets_none(): void {
		$this->db->item( 'widget', array( 'display_name' => 'Widget' ), array( 'flat', array( 'amount' => 100 ) ) );
		$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) {
			return array( 'view_pricing' => false ) + $p;
		};
		$this->assertSame( array(), zdz_test_deskcore_press( self::TECH, 'prices' )->data['items'] );
	}
}
