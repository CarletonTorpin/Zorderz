<?php
/**
 * A customer's job without measurements in the CRM, through the requests themselves (ZPREP_Job_Desk, ZPREP_Job_Sizes): a card
 * from billing opens by its own document, its sizes are typed and kept, it is planned in one colour, printed, finished and
 * kept in the list, each by whoever may and by nobody else.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-shop-doubles.php';
require_once __DIR__ . '/support/prep-match-doubles.php';

if ( ! class_exists( 'ZPrepDesk_Crm' ) ) {
	/** A CRM with these leads, each { id, notes, customer }. */
	class ZPrepDesk_Crm extends ZPREP_Crm {
		private $leads;
		public $searched = array();
		public function __construct( array $leads ) { $this->leads = array_map( static function ( $l ) { return array( 'id' => $l[0], 'description' => 'Lead', 'notes' => $l[1], 'meta' => array( 'customer' => $l[2], 'estimate_number' => '' ) ); }, $leads ); }
		public function is_ready(): bool { return true; }
		public function get_lead_by_id( int $id ): ?array { return array_column( $this->leads, null, 'id' )[ $id ] ?? null; }
		public function find_all_leads_for_query( string $q ): array { $this->searched[] = $q; return array_values( array_filter( $this->leads, static function ( $l ) use ( $q ) { return false !== stripos( $l['meta']['customer'], $q ); } ) ); }
		public function find_lead_by_estimate_number( string $n, float $until = 0.0 ): ?array {
			foreach ( $this->leads as $l ) {
				if ( ZPREP_Notes::block_number( ZPREP_Notes::pick_block( $l['notes'] ) ) === $n ) { return $l; }
			}
			return null;
		}
	}
}

final class PrepJobDeskTest extends ZPrepSh_Case {

	const ROWS = array( array( 'kind' => 'lamp', 'qty' => 2, 'width' => 12, 'height' => 24, 'color' => '', 'notes' => 'left one' ) );

	protected function setUp(): void {
		parent::setUp();
		$this->db->delta( ZPREP_Match_Store::schema_sql() );
		ZPREP_Job_Desk::$lists = static function (): array {
			return array(
				array( array( 'estimate_number' => '1001', 'estimate_id' => '91', 'customer_name' => 'Riley Sample', 'customer_id' => '', 'updated' => '2026-06-01 10:00:00', 'says_color' => array( 'color' => 'grey', 'all' => true ) ), array( 'estimate_number' => '2002', 'estimate_id' => '92', 'customer_name' => 'Somebody Else', 'customer_id' => '' ) ),
				array( array( 'invoice_number' => '2001', 'estimateid' => '91', 'customer_name' => 'Riley Sample', 'customer_id' => '', 'updated' => '2026-06-02 10:00:00', 'says_color' => array( 'color' => 'sand', 'all' => true ) ), array( 'invoice_number' => '2002', 'estimateid' => '', 'customer_name' => 'Casey Sample', 'customer_id' => '' ) ),
			);
		};
	}

	protected function tearDown(): void {
		ZPREP_Job_Desk::$lists = null;
		parent::tearDown();
	}

	private function type_sizes( int $uid, array $over = array() ): array {
		return $this->ask( array( 'ZPREP_Job_Desk', 'ajax_save_sizes' ), $uid, array_merge( array( 'lead_id' => '0', 'source_job' => 'inv:2002', 'customer_name' => 'Casey Sample', 'rows' => json_encode( self::ROWS ), 'version' => '' ), $over ) );
	}
	private function open_job( int $uid, string $job = 'inv:2002', int $lead = 0 ): array {
		return $this->ask( 'ajax_parse_measurements', $uid, array( 'customer' => json_encode( array( 'name' => 'Casey Sample', 'estimate_number' => '' ) ), 'source_job' => $job, 'lead_id' => (string) $lead ) );
	}

	/* ------------------------------------------------------------------ typing the sizes */

	public function test_typed_sizes_are_the_jobs_for_everybody(): void {
		$none = $this->open_job( self::JORDAN );
		$this->assertSame( array( false, true ), array( $none[0], $none[2]['can_type'] ) );
		$saved = $this->type_sizes( self::JORDAN );
		$this->assertTrue( $saved[0], json_encode( $saved[2] ) );
		$this->assertSame( 'Jordan', $saved[2]['typed']['by'] );
		$this->assertFalse( $saved[2]['noted'], 'no Notes app here: kept in Prep' );
		$open = $this->open_job( self::SAM );
		$this->assertTrue( $open[0] );
		$m = $open[2]['parsed']['measurements'][0];
		$this->assertSame( array( 'lamp', 2, 12.0, 24.0, 'grey', 'left one' ), array( $m['kind'], $m['qty'], $m['width_in'], $m['height_in'], $m['color'], $m['notes'] ) );
		$this->assertSame( array( null, 'Jordan', true ), array( $open[2]['ai'], $open[2]['typed']['by'], $open[2]['can_type'] ) );
		$this->assertFalse( $this->open_job( self::SAM, '2002' )[0], 'the estimate of that number is another job' );
		$this->assertSame( array( array( 'sizes_saved', 0 ) ), $GLOBALS['zdz_test_prep_usage'] );
	}

	public function test_notes_without_sizes_and_nobody_to_read_them(): void {
		$ask = function ( array $notes ): array { return $this->ask( 'ajax_parse_measurements', self::JORDAN, array( 'customer' => json_encode( array( 'name' => 'Casey Sample' ) ), 'lead_id' => '71', 'source_job' => '', 'notes' => addslashes( json_encode( $notes ) ) ) ); };
		$none = $ask( array( 'Call back on Tuesday' ) );
		$this->assertSame( array( false, true ), array( $none[0], $none[2]['can_type'] ) );
		$this->assertArrayNotHasKey( 'can_type', $ask( array( self::block( '1001' ) ) )[2], 'the lead has measurements: they are read when the Ai is back, not typed again' );
	}

	public function test_of_two_people_who_change_them_the_second_is_told(): void {
		$first = $this->type_sizes( self::JORDAN )[2]['typed']['version'];
		$rows  = self::ROWS;
		$rows[0]['qty'] = 5;
		$late = $this->type_sizes( self::SAM, array( 'rows' => json_encode( $rows ) ) );
		$this->assertFalse( $late[0], 'typed for a job that had none when the page was opened' );
		$this->assertStringContainsString( 'Jordan has changed the sizes', $late[2]['message'] );
		$again = $this->type_sizes( self::SAM, array( 'rows' => json_encode( $rows ), 'version' => $first ) );
		$this->assertTrue( $again[0] );
		$this->assertFalse( $this->type_sizes( self::JORDAN, array( 'version' => $first ) )[0] );
		$this->assertSame( 5, $this->open_job( self::JORDAN )[2]['parsed']['measurements'][0]['qty'] );
		$this->assertSame( '1', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zprep_job_sizes' ) );
	}

	public function test_what_cannot_be_kept_is_said(): void {
		$bad = function ( $rows, array $over = array() ): string { return $this->type_sizes( self::JORDAN, array( 'rows' => json_encode( $rows ) ) + $over )[2]['message']; };
		$this->assertStringContainsString( 'at least one row', $bad( array() ) );
		$this->assertStringContainsString( 'Row 2 needs', $bad( array( self::ROWS[0], array( 'kind' => 'lamp', 'qty' => 1, 'width' => 12 ) ) ) );
		$this->assertStringContainsString( 'Check each one against the photo', $bad( self::ROWS, array( 'source' => 'photo' ) ) );
		$this->assertTrue( $this->type_sizes( self::JORDAN, array( 'source' => 'photo', 'photo_checked' => '1' ) )[2]['typed']['photo'] );
	}

	public function test_a_kind_with_a_size_of_its_own_needs_none(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array_values( ZPREP_Kinds::clean_kinds( array( array( 'key' => 'side', 'label' => 'Side panel', 'words' => array( 'side panel' ), 'blank' => array( 'w' => 12, 'h' => 12 ) ) ) ) );
		ZPREP_Kinds::flush();
		$this->assertTrue( $this->type_sizes( self::JORDAN, array( 'rows' => json_encode( array( array( 'kind' => 'side', 'qty' => 3, 'width' => '', 'height' => '' ) ) ) ) )[0] );
		$m = $this->open_job( self::JORDAN )[2]['parsed']['measurements'][0];
		$this->assertSame( array( 'standard', 12.0, 12.0 ), array( $m['size_source'], (float) $m['width_in'], (float) $m['height_in'] ) );
		ZPREP_Kinds::flush();
	}

	public function test_who_may_type(): void {
		$this->assertSame( 403, $this->type_sizes( self::RILEY )[1], 'no Prep' );
		$this->assertSame( 403, $this->type_sizes( self::DEVICE )[1], 'the shared device' );
		$this->assertFalse( $this->type_sizes( self::JORDAN, array( 'source_job' => 'remake:4' ) )[0], 'the shop\'s own job has its own rows' );
		$this->assertFalse( $this->type_sizes( self::JORDAN, array( 'source_job' => '1001, 1002' ) )[0], 'several jobs on one sheet are not one record' );
		$this->assertSame( 403, $this->type_sizes( self::JORDAN, array( 'source_job' => 'project:01J8ZQ4T7M0000000000000001' ) )[1], 'a Project is opened to whoever Jobs lets, and there is no Jobs here' );
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'inv:2002' );
		$this->assertTrue( $this->type_sizes( self::RILEY )[0], 'given the job' );
		$this->assertSame( 403, $this->type_sizes( self::RILEY, array( 'source_job' => '1001' ) )[1] );
		$GLOBALS['zdz_test_options'][ ZPREP_Match::OPT ] = array( 'on' => true, 'hide' => true );
		$this->assertSame( 403, $this->type_sizes( self::JORDAN )[1], 'held to the check: the notes decide' );
		$this->assertFalse( $this->open_job( self::JORDAN )[0] );
		$this->assertTrue( $this->type_sizes( self::ALEX, array( 'source_job' => '1001' ) )[0], 'the office is not' );
	}

	public function test_an_account_in_privacy_view_reaches_none_of_it(): void {
		foreach ( array( 'zprep_job_sizes_save', 'zprep_job_photo_read', 'zprep_mark_printed', 'zprep_keep_in_queue', 'zprep_remake_customer', 'zprep_lookup', 'zprep_sync_crm' ) as $action ) {
			$this->assertArrayNotHasKey( $action, ZPREP_Privacy_View::ACTIONS );
		}
		$this->assertNotContains( 'force_color', ZPREP_Privacy_View::ACTIONS['zprep_compute_cuts'] );
		$this->assertSame( array(), ZPREP_Privacy_View::ACTIONS['zprep_approved_to_cut'] );
	}

	/** The kept note reads as a measurement block: the job check counts from it what was typed. */
	public function test_the_note_of_typed_sizes_reads_like_any_other(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array_values( ZPREP_Kinds::clean_kinds( array( array( 'key' => 'shelf', 'label' => 'Shelf', 'words' => array( 'shelf' ) ) ) ) );
		ZPREP_Kinds::flush();
		$note = ZPREP_Job_Sizes::note( array( array( 'kind' => 'shelf', 'qty' => 3, 'width' => 12.5, 'height' => 24, 'color' => 'grey', 'notes' => 'two table tops, later' ) ), 'Riley Sample', '1001', 1767225600 );
		$this->assertStringContainsString( '1. Shelf [12.5" x 24"] × 3, grey', $note );
		$side = ZPREP_Match::lead_side( array( $note ) );
		$this->assertSame( array( true, '1001', 3, 0, 1767225600 ), array( $side['has_block'], $side['est'], $side['tally']['total'], $side['people'], $side['m_at'] ) );
		ZPREP_Kinds::flush();
	}

	/* ------------------------------------------------------------------ a card from billing */

	private static function card( string $n, bool $invoice ): array {
		return array( 'number' => $n, 'invoice' => $invoice, 'key' => ( $invoice ? 'inv:' : 'est:' ) . $n );
	}
	private static function block( string $estimate ): string {
		return "=== ZDZ Measurements - FULL MEASUREMENTS ===\nCustomer: Riley Sample\nEstimate #: {$estimate}\n1. Lamp [12\" x 24\"] × 2";
	}

	public function test_a_card_opens_the_lead_whose_measurements_name_its_estimate(): void {
		$crm = new ZPrepDesk_Crm( array( array( 105, array( self::block( '1001' ) ), 'R. Sample' ), array( 106, array(), 'Riley Sample' ) ) );
		$got = ZPREP_Job_Desk::open_card( self::card( '2001', true ), $crm, self::JORDAN, false );
		$this->assertSame( array( 'crm', 105, 'Riley Sample' ), array( $got['source'], $got['lead_id'], $got['bill_name'] ) );
		$this->assertSame( array(), $crm->searched, 'nothing is guessed by the name' );
	}

	public function test_a_name_alone_is_only_offered(): void {
		$crm = new ZPrepDesk_Crm( array( array( 106, array(), 'Riley Sample' ), array( 107, array( self::block( '1009' ) ), 'Riley Sample' ) ) );
		$got = ZPREP_Job_Desk::open_card( self::card( '2001', true ), $crm, self::JORDAN, false );
		$this->assertSame( array( 'crm_multi', array( 106 ), '1001' ), array( $got['source'], array_column( $got['leads'], 'lead_id' ), $got['or']['job_key'] ), 'the other lead is of another estimate' );
		$mine = ZPREP_Job_Desk::open_card( self::card( '2001', true ), $crm, self::RILEY, true );
		$this->assertSame( 'billing', $mine['source'], 'somebody who works only their own jobs is offered no other' );
	}

	public function test_an_invoices_number_is_never_an_estimates(): void {
		$crm = new ZPrepDesk_Crm( array( array( 108, array( self::block( '2002' ) ), 'Somebody Else' ) ) );
		$got = ZPREP_Job_Desk::open_card( self::card( '2002', true ), $crm, self::JORDAN, false );
		$this->assertSame( array( 'billing', 'inv:2002', '', '2002', 'Casey Sample' ), array( $got['source'], $got['matches'][0]['job_key'], $got['matches'][0]['number'], $got['matches'][0]['invoice_number'], $got['matches'][0]['customer_name'] ) );
		$this->assertSame( 108, ZPREP_Job_Desk::open_card( self::card( '2002', false ), $crm, self::JORDAN, false )['lead_id'] );
		$this->assertNull( ZPREP_Job_Desk::open_card( self::card( '7777', true ), $crm, self::JORDAN, false ), 'a card the lists do not hold' );
	}

	public function test_the_lead_a_finished_cut_went_to_is_the_cards(): void {
		ZPREP_Marks::set( ZPREP_Marks::SENT, 'inv:2002', self::ALEX, 109, '' );
		$crm = new ZPrepDesk_Crm( array( array( 109, array( 'a note' ), 'Casey Sample' ) ) );
		$this->assertSame( 109, ZPREP_Job_Desk::open_card( self::card( '2002', true ), $crm, self::JORDAN, false )['lead_id'] );
	}

	public function test_a_test_job_is_nobody_elses_to_open(): void {
		ZPREP_Test_Jobs::$jobs = static function ( array $keys ): array { return array( 'fb_id' => array_intersect_key( array( '91' => PrepJobDeskTest::ACCOUNT ), array_flip( $keys['fb_id'] ) ) ); };
		$this->assertNull( ZPREP_Job_Desk::open_card( self::card( '2001', true ), new ZPrepDesk_Crm( array() ), self::JORDAN, false ) );
		$this->assertNotNull( ZPREP_Job_Desk::open_card( self::card( '2001', true ), new ZPrepDesk_Crm( array() ), self::ALEX, false ) );
	}

	public function test_somebody_with_only_their_own_jobs_opens_those_cards_and_searches_nothing(): void {
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'inv:2002' );
		$ask = function ( array $post ): array { return $this->ask( 'ajax_lookup', self::RILEY, $post ); };
		$this->assertSame( 403, $ask( array( 'query' => 'Sample' ) )[1] );
		$this->assertSame( 403, $ask( array( 'query' => 'x', 'card_ref' => '2001', 'card_invoice' => '1' ) )[1] );
		$ok = $ask( array( 'query' => 'x', 'card_ref' => '2002', 'card_invoice' => '1' ) );
		$this->assertSame( array( true, 'inv:2002' ), array( $ok[0], $ok[2]['matches'][0]['job_key'] ) );
	}

	/* ------------------------------------------------------------------ the colour */

	public function test_the_colour_of_the_jobs_newest_paper(): void {
		$none = array( 'number' => '', 'invoice' => false, 'key' => '' );
		$this->assertSame( array( 'sand', 'paper', 'invoice #2001' ), array_slice( array_values( ZPREP_Job_Desk::color_for( 0, '1001', array( 'name' => 'Riley Sample' ), $none ) ), 0, 3 ) );
		$this->assertSame( 'sand', ZPREP_Job_Desk::color_for( 0, 'inv:2001', array(), $none )['color'] );
		$this->assertSame( '', ZPREP_Job_Desk::color_for( 0, '1001, 1002', array(), $none )['color'], 'several jobs on one sheet have no one paper' );
		$this->assertSame( '', ZPREP_Job_Desk::color_for( 0, 'inv:2002', array(), $none )['color'] );
	}

	private function plan( array $over ): array {
		return $this->ask( 'ajax_compute_cuts', self::ALEX, array_merge( array( 'measurements' => json_encode( array( array( 'kind' => 'lamp', 'qty' => 1, 'width_in' => 12, 'height_in' => 24, 'color' => 'grey' ), array( 'kind' => 'lamp', 'qty' => 1, 'width_in' => 10, 'height_in' => 20, 'color' => 'sand' ) ) ), 'source_job' => 'inv:2002', 'lead_id' => '0', 'customer_name' => 'Casey Sample' ), $over ) );
	}

	public function test_one_colour_is_asked_of_every_row_and_one_without_a_roll_is_refused(): void {
		$as_noted = $this->plan( array() );
		$this->assertSame( array( 'grey', 'sand' ), array_values( array_unique( array_column( $as_noted[2]['pages'], 'color' ) ) ) );
		$sand = $this->plan( array( 'force_color' => 'Sand', 'force_color_from' => 'picked' ) );
		$this->assertSame( array( 'sand' ), array_values( array_unique( array_column( $sand[2]['pages'], 'color' ) ) ) );
		$this->assertSame( 'sand', ZPREP_Plan_Preview::picked_for( 'Casey Sample', '', '', 'inv:2002', 0 )['color'] );
		$this->plan( array( 'force_color' => 'grey', 'force_color_from' => 'paper' ) );
		$this->assertSame( '', ZPREP_Plan_Preview::picked_for( 'Casey Sample', '', '', 'inv:2002', 0 )['color'], 'the paper is read again each time, not kept as somebody\'s word' );
		$no = $this->plan( array( 'force_color' => 'teal' ) );
		$this->assertFalse( $no[0] );
		$this->assertStringContainsString( 'no roll of the color "teal"', $no[2]['message'] );
	}

	/* ------------------------------------------------------------------ finished, printed, kept */

	public function test_a_job_without_a_lead_is_finished_here_and_its_card_leaves(): void {
		$this->plan( array() );
		$card = array( 'lead_id' => 0, 'customer' => 'Casey Sample', 'estimate_number' => '2002', 'billing_source' => 'invoice' );
		$this->assertCount( 1, ZPREP_Queue::without_cut( array( $card ), self::ALEX )['jobs'] );
		$ok = $this->ask( 'ajax_sync_crm', self::ALEX, array( 'lead_id' => '0', 'body' => 'Cut', 'source_job' => 'inv:2002', 'card_ref' => '2002', 'card_invoice' => '1' ) );
		$this->assertSame( array( true, true ), array( $ok[0], $ok[2]['here'] ) );
		$this->assertSame( 'complete', ZPREP_Cut_State::for_job( 0, 'inv:2002' )['bench']['state'] );
		$this->assertCount( 0, ZPREP_Queue::without_cut( array( $card ), self::ALEX )['jobs'] );
		$this->assertCount( 1, ZPREP_Marks::of( ZPREP_Marks::FINISHED, array( 'inv:2002' ) ) );
		$this->assertContains( self::ALEX, $GLOBALS['zdz_test_scheduled'], 'the number on the home screen is counted again' );
		ZPREP_Job_Desk::cut_changed( 0, array( 'bench' => array( 'state' => 'uncut' ) ), 'inv:2002' );
		$this->assertCount( 0, ZPREP_Marks::of( ZPREP_Marks::FINISHED, array( 'inv:2002' ) ), 'a cut that is taken back is not finished' );
	}

	public function test_a_finished_job_takes_only_its_own_card_out_of_the_list(): void {
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'est:1003' );
		$this->assertTrue( $this->ask( 'ajax_sync_crm', self::RILEY, array( 'lead_id' => '0', 'body' => 'Cut', 'source_job' => '1003', 'card_ref' => '2001', 'card_invoice' => '1' ) )[0] );
		$this->assertSame( array(), ZPREP_Marks::of( ZPREP_Marks::SENT, array( 'inv:2001' ) ), 'the card of a job that is not theirs' );
	}

	public function test_neither_a_lead_nor_a_job_is_nothing_to_finish(): void {
		$this->assertFalse( $this->ask( 'ajax_sync_crm', self::ALEX, array( 'lead_id' => '0', 'body' => 'Cut', 'source_job' => '' ) )[0] );
		$this->assertFalse( $this->ask( 'ajax_sync_crm', self::JORDAN, array( 'lead_id' => '0', 'body' => 'Cut', 'source_job' => 'remake:4' ) )[0] );
	}

	public function test_what_is_known_of_a_job_for_the_other_apps(): void {
		$r = ZPREP_Projects::refs( 105, '1001, 1002', 'inv:2001' );
		$this->assertSame( array( 105, array( '1001', '1002' ), array( '2001' ), array(), array() ), array( $r['lead_id'], $r['estimate_numbers'], $r['invoice_numbers'], $r['project_ids'], $r['job_ids'] ) );
		$this->assertSame( array( '01J8ZQ4T7M0000000000000001' ), ZPREP_Projects::refs( 0, 'project:01J8ZQ4T7M0000000000000001' )['project_ids'], 'a Project\'s id is text' );
	}

	public function test_a_print_is_written_down_under_the_job_and_its_card(): void {
		$print = function ( int $uid, array $post ): array { return $this->ask( array( 'ZPREP_Job_Desk', 'ajax_mark_printed' ), $uid, $post ); };
		$this->assertSame( 2, $print( self::JORDAN, array( 'lead_id' => '105', 'source_job' => '1001', 'card_ref' => '2001', 'card_invoice' => '1' ) )[2]['recorded'] );
		$this->assertCount( 2, ZPREP_Marks::of( ZPREP_Marks::PRINTED, array( 'est:1001', 'inv:2001', 'lead:105' ) ) );
		$this->assertSame( 1, $print( self::JORDAN, array( 'lead_id' => '106', 'source_job' => '' ) )[2]['recorded'] );
		$this->assertSame( 2, $print( self::JORDAN, array( 'lead_id' => '107', 'source_job' => '1007, 1008' ) )[2]['recorded'] );
		$this->assertSame( 3, count( array_filter( $GLOBALS['zdz_test_prep_usage'], static function ( $u ) { return 'cut_sheets_printed' === $u[0]; } ) ) );
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'est:1003' );
		$this->assertSame( 1, $print( self::RILEY, array( 'source_job' => '1003', 'card_ref' => '1004' ) )[2]['recorded'], 'only the job that was given, whatever card is named' );
		$this->assertSame( 403, $print( self::RILEY, array( 'source_job' => '1004' ) )[1] );
	}

	public function test_a_tests_print_never_touches_a_real_card(): void {
		ZPREP_Test_Jobs::$jobs = static function ( array $keys ): array { return array( 'lead' => array_intersect_key( array( '71' => PrepJobDeskTest::ACCOUNT ), array_flip( $keys['lead'] ) ) ); };
		$r = $this->ask( array( 'ZPREP_Job_Desk', 'ajax_mark_printed' ), self::ALEX, array( 'lead_id' => '71', 'source_job' => '1001', 'card_ref' => '1001' ) );
		$this->assertTrue( $r[0] );
		$this->assertSame( array( 'lead:71' ), array_keys( ZPREP_Marks::of( ZPREP_Marks::PRINTED, array( 'lead:71', 'est:1001' ) ) ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_prep_usage'] );
	}

	public function test_who_may_keep_a_paid_job_in_the_list(): void {
		$keep = function ( int $uid, string $key ): array { return $this->ask( array( 'ZPREP_Job_Desk', 'ajax_keep' ), $uid, array( 'key' => $key ) ); };
		$this->assertTrue( $keep( self::JORDAN, 'inv:2001' )[0] );
		$this->assertFalse( $keep( self::JORDAN, 'nonsense' )[0] );
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'inv:2001' );
		$this->assertSame( 403, $keep( self::RILEY, 'inv:2001' )[1] );
	}

	/* ------------------------------------------------------------------ keys and people */

	public function test_an_invoices_card_is_given_and_taken_back_under_one_key(): void {
		ZPREP_Assignments::create( self::ALEX, self::SAM, 'est:2002' ); // as it was given before invoices had keys of their own
		$card = array( 'lead_id' => 0, 'customer' => 'Casey Sample', 'estimate_number' => '2002', 'billing_source' => 'invoice' );
		$seen = ZPREP_Assignments::filter_cards( array( $card ), self::SAM, 'team' );
		$this->assertSame( array( self::SAM, 'est:2002' ), array( $seen[0]['assignee_id'], $seen[0]['assign_key'] ) );
		$this->assertSame( array(), ZPREP_Assignments::filter_cards( array( $card ), self::JORDAN, 'team' ) );
		$this->assertTrue( ZPREP_Dashboard::job_scope_allows( self::SAM, 0, 'inv:2002' ) );
	}

	public function test_only_a_manager_asks_whose_an_estimate_is(): void {
		$this->assertSame( 403, $this->ask( array( 'ZPREP_Job_Desk', 'ajax_remake_customer' ), self::JORDAN, array( 'number' => '1001' ) )[1] );
		$this->assertStringContainsString( 'Type the estimate', $this->ask( array( 'ZPREP_Job_Desk', 'ajax_remake_customer' ), self::ALEX, array( 'number' => 'Sample' ) )[2]['message'], 'a number, never a search by name' );
	}
}
