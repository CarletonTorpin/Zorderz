<?php
/**
 * "Add measurements": the block that goes on the lead is the block that was shown; on which lead it goes is found, chosen, or
 * made, never guessed; and it goes there once. And an estimate's lead kept as the estimate stands (ZEST_Crm_Keep).
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-measurements-add.php';

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }
}

if ( ! class_exists( 'ZDZ_Test_MeasAdd_Crm' ) ) {
	/** The CRM in memory, with its own search, and every field of a lead that is changed. */
	final class ZDZ_Test_MeasAdd_Crm {
		/** @var ZDZ_Test_DeskOld_Crm */
		public $in;
		/** @var int[] the leads its search finds */
		public $finds = array();
		public function __construct( ZDZ_Test_DeskOld_Crm $in ) { $this->in = $in; }
		public function rpc_outcome( string $method, array $params = array(), int $timeout = 30 ): array {
			$fields = $params['lead'] ?? array();
			if ( 'editLead' === $method ) {
				$params['lead'] += array( 'customFields' => array() );
			}
			$r = $this->in->rpc_outcome( $method, $params, $timeout );
			if ( 'searchLeads' === $method && 0 !== $r['code'] ) {
				return array( 'ok' => true, 'code' => 200, 'error' => '', 'result' => array_map( static function ( $id ) { return array( 'id' => $id ); }, $this->finds ) );
			}
			if ( 'editLead' === $method && $r['ok'] ) {
				$this->in->leads[ $params['leadId'] ] = array_diff_key( $fields, array( 'customFields' => 1 ) ) + $this->in->leads[ $params['leadId'] ];
			}
			return $r;
		}
		public function read_lead( int $id ): ?array { return $this->in->read_lead( $id ); }
		public function add_note( array $note ) { return $this->in->add_note( $note ); }
	}
}

final class EstimateMeasurementsAddTest extends ZDZ_Test_DeskOld_LeadCase {

	/** @var ZDZ_Test_MeasAdd_Crm */
	private $all;

	protected function setUp(): void {
		parent::setUp();
		$this->wants( false, array( 'estimates' => 0, 'number_field' => 'Estimate Number' ) );
		$this->all                       = new ZDZ_Test_MeasAdd_Crm( $this->crm );
		ZEST_Nutshell::$test_client      = $this->all;
		$GLOBALS['zdz_test_transients'] = array();
		ZEST_Crm_Keep::$scheduler        = static function ( ...$a ) { $GLOBALS['zdz_test_measadd_cron'][] = $a; };
		$GLOBALS['zdz_test_measadd_cron'] = array();
		$this->catalog( array( 'sample-widget' => 'Widget' ) );
	}

	protected function tearDown(): void {
		ZEST_Crm_Keep::$scheduler = null;
		ZEST_Crm_Keep::$clock     = null;
		unset( $GLOBALS['zdz_test_measadd_cron'], $GLOBALS['zdz_test_transients'] );
		parent::tearDown();
	}

	private function row( int $id ): array {
		return (array) $this->db->one( 'wp_zest_estimates', 'id', $id );
	}

	/** A contact of the CRM's. */
	private function contact( string $name, string $email = '' ): int {
		$id                         = 40 + count( $this->crm->contacts );
		$this->crm->contacts[ $id ] = array( 'id' => $id, 'name' => array( 'givenName' => $name ), 'notes' => array() ) + ( '' !== $email ? array( 'email' => array( array( 'address' => $email ) ) ) : array() );
		return $id;
	}

	private function lead( int $contact, string $words, array $over = array() ): int {
		return (int) $this->crm->lead( $over + array( 'description' => $words, 'contacts' => array( array( 'id' => $contact ) ), 'status' => 0 ) )['id'];
	}

	/** What the reader made of the words. */
	private static function read( string $size = '36 x 48 in' ): array {
		return array( 'ok' => true, 'estimate' => array( 'line_items' => array( array( 'description' => 'Widget', 'sub_description' => 'Black, $40.00', 'dimensions' => $size, 'quantity' => 2, 'unit_price' => 40 ) ) ), 'warnings' => array( 'Check it.' ) );
	}

	private function shown( int $row, string $words = 'two widgets', string $size = '36 x 48 in', int $uid = self::ALEX ): array {
		$s = ZEST_Measurements_Add::shown( $this->row( $row ), $uid, $words, self::read( $size ) );
		$this->assertTrue( $s['ok'], json_encode( $s ) );
		return $s;
	}

	private function put( int $row, string $token, string $choice = '', ?string $words = 'two widgets', int $uid = self::ALEX ): array {
		return ZEST_Measurements_Add::put( $this->row( $row ), $uid, $token, $words, $choice );
	}

	/** The block without its time, which is when it goes. */
	private static function timeless( string $note ): string {
		return (string) preg_replace( '/^Measurements added: \S+/m', 'Measurements added:', $note );
	}

	/* ------------------------------------------------------------------ what was shown is what goes, once */

	public function test_the_block_that_was_shown_goes_on_the_lead_and_nothing_is_read_again(): void {
		$c = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$l = $this->lead( $c, 'Widgets', array( 'customFields' => array( 'Estimate Number' => '1001' ) ) );
		$e = $this->estimate( array( 'crm_lead_id' => (string) $l ) );
		$s = $this->shown( $e );
		$this->assertStringContainsString( "1. Widget - Black, [36 x 48 in] \u{00D7} 2", $s['note'] );
		$this->assertStringNotContainsString( '40.00', $s['note'], 'no price' );
		$this->assertSame( array( 1, array( 'Check it.' ) ), array( $s['lines'], $s['warnings'] ) );
		$left = ZEST_Measurements_Add::shown( $this->row( $e ), self::ALEX, '', array( 'rejected' => array( array( 'text' => '4 gutters 12 ft', 'reason' => 'No catalog match' ) ) ) + self::read() );
		$this->assertStringContainsString( '"4 gutters 12 ft"', $left['warnings'][1], 'what is not in the block is said' );
		$this->assertSame( array(), $this->crm->calls, 'to show it, the CRM is asked nothing' );
		$r = $this->put( $e, $s['token'] );
		$this->assertSame( array( true, true ), array( $r['ok'], $r['added'] ) );
		$this->assertSame( array( self::timeless( $s['note'] ) ), array_map( array( __CLASS__, 'timeless' ), $this->crm->notes( $l ) ) );
		$this->assertTrue( $this->put( $e, $s['token'] )['already'], 'a second press' );
		$this->assertCount( 1, $this->crm->notes( $l ) );
	}

	public function test_a_block_whose_answer_was_lost_is_not_written_twice(): void {
		$l = $this->lead( $this->contact( 'Morgan Example', 'morgan@example.com' ), 'Widgets', array( 'customFields' => array( 'Estimate Number' => '1001' ) ) );
		$e = $this->estimate( array( 'crm_lead_id' => (string) $l ) );
		$s = $this->shown( $e );
		$this->crm->lose = array( 'newNote' );
		$this->assertSame( array( false, 'silent' ), array( $this->put( $e, $s['token'] )['ok'], 'silent' ) );
		$this->assertTrue( $this->put( $e, $s['token'] )['ok'] );
		$this->assertCount( 1, $this->crm->notes( $l ) );
		$two = $this->shown( $e, 'three', '20 x 30 in' );
		$this->assertTrue( $this->put( $e, $two['token'], '', 'three' )['ok'] );
		$this->assertCount( 2, $this->crm->notes( $l ), 'another reading is another block' );
	}

	public function test_what_was_shown_belongs_to_that_person_that_estimate_and_those_words(): void {
		$l     = $this->lead( $this->contact( 'Morgan Example', 'morgan@example.com' ), 'Widgets', array( 'customFields' => array( 'Estimate Number' => '1001' ) ) );
		$e     = $this->estimate( array( 'crm_lead_id' => (string) $l ) );
		$other = $this->estimate( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502' ) );
		$s     = $this->shown( $e );
		$tries = array(
			$this->put( $e, $s['token'], '', 'three widgets' ), $this->put( $e, $s['token'], '', 'two widgets', self::JORDAN ), $this->put( $other, $s['token'] ),
			$this->put( $e, str_repeat( 'a', 32 ) ), $this->put( $e, '' ),
		);
		$this->assertSame( array_fill( 0, 5, 'again' ), array_column( $tries, 'code' ) );
		$this->assertSame( array( array(), array() ), array( $this->crm->calls, $this->crm->notes( $l ) ) );
	}

	/* ------------------------------------------------------------------ which lead */

	public function test_a_lead_that_became_another_estimates_is_never_written_to(): void {
		$l = $this->lead( $this->contact( 'Morgan Example', 'morgan@example.com' ), 'Widgets', array( 'customFields' => array( 'Estimate Number' => '1009' ) ) );
		$e = $this->estimate( array( 'crm_lead_id' => (string) $l ) );
		$r = $this->put( $e, $this->shown( $e )['token'] );
		$this->assertSame( 'other_estimate', $r['code'] );
		$this->assertStringContainsString( '#1009', $r['message'] );
		$this->assertSame( array(), $this->crm->notes( $l ) );
	}

	public function test_one_lead_that_names_the_estimate_is_found_and_two_are_refused(): void {
		$c = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$this->lead( $c, 'An older one', array( 'customFields' => array( 'Estimate Number' => '900' ) ) );
		$l = $this->lead( $c, 'Widgets', array( 'notes' => array( array( 'body' => 'Estimate #: 1001' ) ) ) );
		$e = $this->estimate();
		$this->assertSame( array( 'ok' => true, 'lead' => array( 'id' => (string) $l ) ), ZEST_Measurements_Add::lead_for( $this->row( $e ) ) );
		$this->assertTrue( $this->put( $e, $this->shown( $e )['token'] )['ok'] );
		$this->assertSame( (string) $l, $this->row( $e )['crm_lead_id'], 'from then on the app knows its lead' );
		$two               = $this->estimate();
		$far               = $this->lead( $this->contact( 'Somebody Else' ), 'Found by its number', array( 'customFields' => array( 'Estimate Number' => '1001' ) ) );
		$this->all->finds  = array( $far );
		$this->assertSame( 'too_many', ZEST_Measurements_Add::lead_for( $this->row( $two ) )['code'] );
	}

	public function test_when_none_names_it_the_person_chooses_among_the_customers_own(): void {
		$c = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$a = $this->lead( $c, 'Windows' );
		$b = $this->lead( $c, 'Doors' );
		$this->lead( $c, 'For another estimate', array( 'customFields' => array( 'Estimate Number' => '900' ) ) );
		$far              = $this->lead( $this->contact( 'Morgan Examples' ), '1001 Hill Road' );   // the number is in an address, and the name is not quite this one
		$this->all->finds = array( $far );
		$e = $this->estimate();
		$w = ZEST_Measurements_Add::lead_for( $this->row( $e ) );
		$this->assertSame( array( $b => 'Doors (Morgan Example)', $a => 'Windows (Morgan Example)' ), $w['choose'], 'the newest first, and nobody else\'s' );
		$this->assertSame( array( true, (string) $c ), array( $w['make']['ok'], $w['make']['contact'] ) );
		$s = $this->shown( $e );
		$this->assertSame( array( 'choose', 'choose' ), array( $this->put( $e, $s['token'] )['code'], $this->put( $e, $s['token'], (string) $far )['code'] ), 'no choice, and one that was not offered' );
		$this->assertTrue( $this->put( $e, $s['token'], (string) $a )['ok'] );
		$this->assertSame( array( 1, 0, 0 ), array( count( $this->crm->notes( $a ) ), count( $this->crm->notes( $b ) ), count( $this->crm->notes( $far ) ) ) );
		$this->assertSame( array( 'ok' => true, 'lead' => array( 'id' => (string) $a ) ), ZEST_Measurements_Add::lead_for( $this->row( $e ) ), 'no question the next time' );
		$this->assertSame( 'changed', $this->put( $e, $this->shown( $e, 'more' )['token'], (string) $b, 'more' )['code'], 'and a choice made before that does not count any more' );
	}

	public function test_the_lead_the_estimate_never_got_is_made_once(): void {
		$c = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$e = $this->estimate();
		$s = $this->shown( $e );
		$r = $this->put( $e, $s['token'], 'new' );
		$this->assertTrue( $r['ok'], json_encode( $r ) );
		$new = $this->crm->sent( 'newLead' )['lead'];
		$this->assertSame( array( '2 Widget for Morgan Example in Springfield', array( array( 'id' => $c ) ), 222.0, array( 'Estimate Number' => '1001' ) ), array( $new['description'], $new['contacts'], $new['value']['amount'], $new['customFields'] ), 'titled and priced as the estimate is: 2 at 111.00' );
		$id = array_key_last( $this->crm->leads );
		$this->assertSame( array( self::timeless( $s['note'] ) ), array_map( array( __CLASS__, 'timeless' ), $this->crm->notes( $id ) ), 'its note is the block that was shown' );
		$this->assertSame( array( (string) $id, (string) $c ), array( $this->row( $e )['crm_lead_id'], $this->row( $e )['crm_contact_id'] ) );
		$this->assertTrue( $this->put( $e, $s['token'], 'new' )['already'] );
		$this->assertTrue( $this->put( $e, $this->shown( $e, 'more', '20 x 30 in' )['token'], 'new', 'more' )['ok'], 'a second reading goes on the same lead' );
		$this->assertSame( array( 1, 2 ), array( $this->crm->asked( 'newLead' ), count( $this->crm->notes( $id ) ) ) );
	}

	public function test_a_lead_nobody_said_was_made_is_not_asked_for_again_at_once(): void {
		$this->contact( 'Morgan Example', 'morgan@example.com' );
		$this->wants( false );   // no field for the number: the lost lead cannot be told by it
		$e               = $this->estimate();
		$s               = $this->shown( $e );
		$this->crm->lose = array( 'newLead' );
		$this->assertSame( 'making', $this->put( $e, $s['token'], 'new' )['code'] );
		$this->assertSame( 'making', $this->put( $e, $s['token'], 'new' )['code'] );
		$this->assertSame( 1, $this->crm->asked( 'newLead' ) );
	}

	public function test_two_people_of_one_name_and_no_email_address_make_nothing(): void {
		$this->contact( 'Morgan Example' );
		$this->contact( 'morgan example' );
		$e = $this->estimate( array( 'customer_email' => '', 'billing_cust_id' => '' ) );
		$w = ZEST_Measurements_Add::lead_for( $this->row( $e ) );
		$this->assertSame( array( array(), false ), array( $w['choose'], $w['make']['ok'] ) );
		$this->assertSame( 'whose', $this->put( $e, $this->shown( $e )['token'], 'new' )['code'] );
		$this->assertSame( 0, $this->crm->asked( 'newLead' ) + $this->crm->asked( 'newContact' ) );
	}

	public function test_a_customer_the_crm_does_not_know_becomes_a_contact_too(): void {
		$e = $this->estimate();
		$this->assertTrue( $this->put( $e, $this->shown( $e )['token'], 'new' )['ok'] );
		$this->assertSame( array( 1, 1 ), array( $this->crm->asked( 'newContact' ), $this->crm->asked( 'newLead' ) ) );
	}

	public function test_without_an_answer_nothing_is_offered_and_nothing_is_written(): void {
		$c = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$l = $this->lead( $c, 'Windows' );
		$e = $this->estimate();
		foreach ( array( 'searchByEmail', 'searchContacts', 'findLeads', 'searchLeads', 'getLead' ) as $m ) {
			$this->crm->dead = array( $m );
			$this->assertSame( 'silent', ZEST_Measurements_Add::lead_for( $this->row( $e ) )['code'], $m );
		}
		$this->crm->dead            = array();
		ZEST_Nutshell::$test_client = new stdClass();
		$this->assertSame( 'no_crm', ZEST_Measurements_Add::lead_for( $this->row( $e ) )['code'] );
		$this->assertSame( array(), $this->crm->notes( $l ) );
	}

	/* ------------------------------------------------------------------ the lead kept as the estimate stands */

	private function keeps( array $v ): void {
		$GLOBALS['zdz_test_options'][ ZEST_Crm_Keep::OPTION ] = $v;
	}

	public function test_nothing_is_sent_after_a_change_until_a_business_wants_it(): void {
		$e = $this->estimate( array( 'crm_lead_id' => '7' ) );
		ZEST_Crm_Keep::queue( $this->row( $e ) );
		$this->assertSame( array( 'off', array(), array(), false ), array( ZEST_Crm_Keep::run( $e ), $GLOBALS['zdz_test_measadd_cron'], $this->crm->calls, ZEST_Crm_Keep::photos() ) );
		$this->assertNull( ZEST_Crm_Keep::take_over( array( 'contact' => '40', 'number' => '1001' ) ) );
		$this->assertSame( array(), $this->crm->calls );
	}

	public function test_a_changed_estimate_sets_total_number_and_the_apps_own_title(): void {
		$this->keeps( array( 'current' => 1 ) );
		$c = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$l = $this->lead( $c, 'Lamp for Morgan Example in Springfield', array( 'value' => array( 'amount' => 90.0, 'currency' => 'USD' ), 'notes' => array( array( 'body' => 'Estimate #: 1001' ) ) ) );
		$e = $this->estimate( array( 'crm_lead_id' => (string) $l, 'crm_contact_id' => (string) $c, 'billing_doc_id' => '' ) );
		ZEST_Crm_Keep::queue( $this->row( $e ) );
		$this->assertSame( array( array( $e, ZEST_Crm_Keep::SOON_S, 0 ) ), $GLOBALS['zdz_test_measadd_cron'] );
		$this->assertSame( 'done', ZEST_Crm_Keep::run( $e ) );
		$now = $this->crm->leads[ $l ];
		$this->assertSame( array( '2 Widget for Morgan Example in Springfield', 222.0, '1001' ), array( $now['description'], $now['value']['amount'], $now['customFields']['Estimate Number'] ) );
		$this->assertSame( array( 'same', 1 ), array( ZEST_Crm_Keep::run( $e ), $this->crm->asked( 'editLead' ) ), 'nothing to say, nothing sent' );

		$this->crm->leads[ $l ]['description'] = 'Morgan, back gate';
		$this->db->update( 'wp_zest_estimates', array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'unit_price' => 100, 'quantity' => 3 ) ) ) ), array( 'id' => $e ) );
		$this->assertSame( 'done', ZEST_Crm_Keep::run( $e ) );
		$this->assertSame( array( 'Morgan, back gate', 300.0 ), array( $this->crm->leads[ $l ]['description'], $this->crm->leads[ $l ]['value']['amount'] ), 'a title of somebody\'s own stays' );

		$this->crm->dead = array( 'editLead' );
		$this->db->update( 'wp_zest_estimates', array( 'items_json' => (string) json_encode( array( array( 'description' => 'Widget', 'unit_price' => 100, 'quantity' => 1 ) ) ) ), array( 'id' => $e ) );
		$this->assertSame( 'again', ZEST_Crm_Keep::run( $e ) );
		$this->assertSame( array( $e, 900, 1 ), end( $GLOBALS['zdz_test_measadd_cron'] ) );
		$this->crm->dead                  = array();
		$this->crm->leads[ $l ]['status'] = 10;
		$this->assertSame( 'closed', ZEST_Crm_Keep::run( $e, 1 ) );
		$this->assertSame( 300.0, $this->crm->leads[ $l ]['value']['amount'] );
	}

	public function test_a_new_estimate_goes_on_the_lead_that_is_still_open_when_the_business_says_so(): void {
		$c               = $this->contact( 'Morgan Example', 'morgan@example.com' );
		$this->crm->time = 1767600000;
		$l               = $this->lead( $c, 'Widget for Morgan Example in Springfield', array( 'customFields' => array( 'Estimate Number' => '1000' ) ) );
		$ask             = ZEST_Estimate_Lead::told( $this->row( $this->estimate( array( 'billing_doc_id' => '' ) ) ), array() ) + array( 'contact' => (string) $c, 'number' => '1001' );
		$this->keeps( array( 'reuse_hours' => 2 ) );
		ZEST_Crm_Keep::$clock = 1767600000 + 7201;
		$this->assertNull( ZEST_Crm_Keep::take_over( $ask ), 'made longer ago' );
		ZEST_Crm_Keep::$clock = 1767600000 + 7200;
		$r                    = ZEST_Crm_Keep::take_over( $ask );
		$this->assertSame( array( 'made', (string) $l, true ), array( $r['state'], $r['lead_id'], $r['noted'] ) );
		$now = $this->crm->leads[ $l ];
		$this->assertSame( array( '2 Widget for Morgan Example in Springfield', 222.0, '1001' ), array( $now['description'], $now['value']['amount'], $now['customFields']['Estimate Number'] ) );
		$this->assertStringContainsString( '(Estimate #1001 goes on this lead in place of an earlier one', $this->crm->notes( $l )[0] );
		$this->assertSame( 0, $this->crm->asked( 'newLead' ) );

		$this->crm->lose = array( 'editLead' );
		$this->assertSame( 'unclear', ZEST_Crm_Keep::take_over( array( 'number' => '1002' ) + $ask )['state'], 'no plain answer: looked for first' );
		$this->crm->say = array( 'editLead' => array( array( 200, 'rev' ) ) );
		$this->assertNull( ZEST_Crm_Keep::take_over( array( 'number' => '1003' ) + $ask ), 'refused: one of its own' );
		$this->crm->dead = array( 'findLeads' );
		$this->assertSame( 'none', ZEST_Crm_Keep::take_over( $ask )['state'], 'it could not tell: later' );
		$this->crm->dead                  = array();
		$this->crm->leads[ $l ]['status'] = 11;
		$this->assertNull( ZEST_Crm_Keep::take_over( $ask ), 'closed' );
	}

	public function test_what_a_pack_may_say(): void {
		$p = ZEST_Crm_Keep::plan( array( 'crm.keep_lead_current' => true, 'crm.reuse_lead_hours' => 2, 'crm.photo_links' => true ) );
		$this->assertSame( array(), $p['refused'] );
		$p = ZEST_Crm_Keep::plan( array( 'crm.keep_lead_current' => 'yes', 'crm.reuse_lead_hours' => 100, 'crm.photo_links' => 1 ) );
		$this->assertCount( 3, $p['refused'] );
		$this->assertSame( array( 'current' => 0, 'reuse_hours' => 72, 'photos' => 1 ), ZEST_Crm_Keep::clean( array( 'reuse_hours' => '500', 'photos' => '1', 'x' => 1 ) ) );
	}

	/* ------------------------------------------------------------------ what a change by words was */

	public function test_the_lines_before_and_after_a_change_by_words(): void {
		$l   = static function ( string $n, string $t, $q, $p, string $s = '' ): array {
			return array( 'description' => $n, 'sub_description' => $t, 'quantity' => $q, 'unit_price' => $p, 'dimensions' => $s );
		};
		$was = array( $l( 'Widget', 'Black', 2, 40, '36 x 48 in' ), $l( 'Widget', 'White', 1, 40, '20 x 30 in' ), $l( 'Lamp', '', 1, 10 ), $l( 'Shelf', 'Oak', 1, 5 ) );
		$this->assertSame( array(), ZEST_Line_Edits::changed( $was, $was ) );
		$this->assertSame( array(), ZEST_Line_Edits::changed( $was, array( $was[3], $was[0], $was[1], $was[2] ) ), 'another order is no change' );
		$now = array( $l( 'Widget', 'Black', 3, 40, '36 x 50 in' ), $was[1], $l( 'Lamp', '', 1, 12 ), $l( 'Visit', '', 1, 0 ) );
		$this->assertSame( array(
			'Line 1 (Widget): size now reads "36 x 50 in"',
			'Line 1 (Widget): quantity 2 to 3',
			'Line 3 (Lamp): its price changed',
			'Line 4 (Visit): name now reads "Visit"',
			'Line 4 (Visit): description now reads ""',
			'Line 4 (Visit): its price changed',
		), ZEST_Line_Edits::note_lines( ZEST_Line_Edits::changed( $was, $now ) ) );
		$this->assertSame( array( 'Line 3 (Lamp) removed: Lamp (quantity 1)' ), ZEST_Line_Edits::note_lines( ZEST_Line_Edits::changed( $was, array( $was[0], $was[1], $was[3] ) ) ) );
		$this->assertSame( array( 'Line 5 (Widget) added: Widget, Red, 10 x 10 in (quantity 4)' ), ZEST_Line_Edits::note_lines( ZEST_Line_Edits::changed( $was, array_merge( $was, array( $l( 'Widget', 'Red', 4, 7, '10 x 10 in' ) ) ) ) ) );
	}
}
