<?php
/**
 * Which customers' jobs stay in Prep's list and in which order (ZPREP_Queue), what is remembered about a job (ZPREP_Marks),
 * the colour a job is cut in (ZPREP_Colors), and what goes with ready-made pieces (ZPREP_Bring).
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

final class PrepJobListTest extends ZPrepMatch_Case {

	private static function invoice_card( string $number, string $behind = '', array $over = array() ): array {
		return array_merge( array( 'lead_id' => 0, 'customer' => 'Example Co', 'estimate_number' => $number, 'billing_source' => 'invoice' ), '' !== $behind ? array( 'estimate_behind' => $behind ) : array(), $over );
	}
	private static function lead_card( int $lead, string $number, array $over = array() ): array {
		return array_merge( array( 'lead_id' => $lead, 'customer' => 'Example Co', 'estimate_number' => $number ), $over );
	}
	/** Plan a job of two bench pieces and mark this many of them cut. */
	private function planned( int $lead, string $job, int $cut ): void {
		$item = array( 'work_class' => 'bench', 'item_key' => 'a', 'item_label' => 'Lamp', 'qty_total' => 2, 'qty_cut' => $cut );
		ZPREP_Cut_State::sync_from_plan( $lead, $job, array( 'batches' => array( array( 'key' => 'a', 'kind' => 'lamp', 'total_qty' => 2, 'plan' => array( 'sheets' => array( 1 ) ) ) ) ) );
		if ( $cut > 0 ) {
			ZPREP_Cut_State::mark_cut( $lead, $job, array( $item ), self::ALEX );
		}
	}
	private static function left( array $jobs ): array {
		return array_column( ZPREP_Queue::without_cut( $jobs, self::ALEX )['jobs'], 'estimate_number' );
	}

	/* ------------------------------------------------------------------ what is cut leaves */

	public function test_a_cut_job_leaves_by_its_lead_its_number_or_the_estimate_behind_its_invoice(): void {
		$this->planned( 101, '1001', 2 );
		$this->planned( 0, '1002', 2 );
		$this->planned( 103, '1003', 1 );
		$jobs = array(
			self::lead_card( 101, '' ),
			self::lead_card( 0, '1002', array( 'billing_source' => 'estimate' ) ),
			self::lead_card( 103, '1003' ),
			self::invoice_card( '2001', '1001' ),
			self::invoice_card( '1002' ),      // an invoice that has the number of somebody's cut estimate
			self::lead_card( 109, '1009' ),    // never planned: not known is not cut
		);
		$this->assertSame( array( '1003', '1002', '1009' ), self::left( $jobs ) );
	}

	public function test_a_card_whose_own_finished_cut_went_to_another_number_leaves_too(): void {
		$this->planned( 105, '1005', 2 );
		$this->assertSame( array( '2005' ), self::left( array( self::invoice_card( '2005' ) ) ), 'nothing ties them yet' );
		ZPREP_Marks::set( ZPREP_Marks::SENT, 'inv:2005', self::ALEX, 105, '1005' );
		$this->assertSame( array(), self::left( array( self::invoice_card( '2005' ) ) ) );
		$this->assertSame( array( '2005' ), self::left( array( self::lead_card( 0, '2005' ) ) ), 'the estimate of that number is another job' );
	}

	public function test_a_finished_job_with_no_pieces_on_record_stays_out_and_a_plan_that_grew_brings_one_back(): void {
		ZPREP_Marks::set( ZPREP_Marks::FINISHED, 'est:1007', self::ALEX );
		$this->assertSame( array(), self::left( array( self::lead_card( 0, '1007' ) ) ), 'cut on one sheet with another job, or all of it ready made' );
		$this->planned( 0, '1007', 1 );
		$this->assertSame( array( '1007' ), self::left( array( self::lead_card( 0, '1007' ) ) ), 'where there are pieces, they decide' );
	}

	public function test_a_job_without_a_lead_keeps_its_records_when_its_lead_is_known(): void {
		$this->planned( 0, 'inv:2001', 2 );
		$this->assertSame( 'inv:2001', ZPREP_Cut_State::resolve_job_key( 0, 'inv:2001' ) );
		$this->assertSame( 'project:01J8ZQ4T7M0000000000000001', ZPREP_Cut_State::default_job_key( 0, 'project:01J8ZQ4T7M0000000000000001' ) );
		$this->planned( 111, '', 0 );
		$this->assertSame( 'lead:111', ZPREP_Cut_State::resolve_job_key( 111, 'inv:2009' ), 'first met by its lead' );
	}

	/* ------------------------------------------------------------------ paid, and printed or installed */

	public function test_a_paid_job_is_let_go_only_when_it_is_surely_done(): void {
		$now  = strtotime( '2026-06-10 18:00:00 UTC' );
		$paid = array( 'billing_paid' => true, 'install_day' => '2026-06-10' );
		$ask  = static function ( array $job, int $printed, bool $planned, string $today = '2026-06-10', string $since = '2026-06-01' ) use ( $now ): string {
			return ZPREP_Queue::paid_and_done( $job, $printed, $planned, $now, $today, $since );
		};
		$this->assertSame( 'printed', $ask( $paid, $now - 13 * 3600, false ) );
		$this->assertSame( '', $ask( $paid, $now - 3600, false ), 'printed this afternoon: it is being cut' );
		$this->assertSame( '', $ask( array( 'install_day' => '2026-06-12' ) + $paid, $now - 13 * 3600, false ), 'its day has not come' );
		$this->assertSame( '', $ask( array( 'install_day' => '' ) + $paid, $now - 13 * 3600, true ), 'without a day nothing is let go' );
		$this->assertSame( '', $ask( array( 'billing_paid' => false ) + $paid, $now - 13 * 3600, true ) );
		$this->assertSame( 'installed', $ask( array( 'install_day' => '2026-05-20' ) + $paid, 0, true ), 'from before prints were written down' );
		$this->assertSame( '', $ask( array( 'install_day' => '2026-05-20' ) + $paid, 0, false ), 'never planned here' );
		$this->assertSame( '', $ask( array( 'install_day' => '2026-06-05' ) + $paid, 0, true ), 'since then a print would be known' );
	}

	public function test_paid_in_full_is_every_invoice(): void {
		$this->assertTrue( ZPREP_Queue::paid_in_full( array( 'paid' ) ) );
		$this->assertTrue( ZPREP_Queue::paid_in_full( array( 'autopaid', 'Auto-Paid ', 'paid' ) ), 'collected from a saved card, in either spelling' );
		$this->assertFalse( ZPREP_Queue::paid_in_full( array( 'auto-paid', 'partial' ) ) );
		$this->assertFalse( ZPREP_Queue::paid_in_full( array( 'paid', 'sent' ) ) );
		$this->assertFalse( ZPREP_Queue::paid_in_full( array( '', ' ' ) ), 'none is not all' );
	}

	public function test_the_jobs_that_left_are_named_and_one_can_be_kept(): void {
		$old = time() - 2 * DAY_IN_SECONDS;
		$day = wp_date( 'Y-m-d', $old );
		ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'est:1001', self::ALEX );
		ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'inv:2002', self::ALEX );
		$this->db->statement( 'UPDATE wp_zprep_job_marks SET marked_at = ' . $old );
		$jobs = array(
			self::lead_card( 101, '1001', array( 'billing_paid' => true, 'install_day' => $day ) ),
			self::invoice_card( '2002', '', array( 'billing_paid' => true, 'install_day' => $day ) ),
			self::lead_card( 0, '2002', array( 'billing_paid' => true, 'install_day' => $day ) ),
			self::lead_card( 103, '1003', array( 'install_day' => $day ) ),
		);
		$r = ZPREP_Queue::without_paid( $jobs, array(), array() );
		$this->assertSame( array( '2002', '1003' ), array_column( $r['jobs'], 'estimate_number' ) );
		$this->assertSame( array( 'est:1001', 'inv:2002' ), array_column( $r['cleared'], 'key' ) );
		$this->assertSame( array( false, true ), array_column( $r['cleared'], 'invoice' ) );
		ZPREP_Marks::set( ZPREP_Marks::KEPT, 'est:1001', self::ALEX );
		$this->assertSame( array( 'inv:2002' ), array_column( ZPREP_Queue::without_paid( $jobs, array(), array() )['cleared'], 'key' ) );
	}

	/* ------------------------------------------------------------------ order and number */

	public function test_the_soonest_install_first_the_undated_last_as_they_came(): void {
		$jobs = array( array( 'n' => 'a' ), array( 'n' => 'b', 'install_ts' => 300 ), array( 'n' => 'c', 'install_ts' => 100 ), array( 'n' => 'd', 'install_ts' => 0 ), array( 'n' => 'e', 'install_ts' => 100 ) );
		$this->assertSame( array( 'c', 'e', 'b', 'a', 'd' ), array_column( ZPREP_Queue::soonest_first( $jobs ), 'n' ) );
		$this->assertSame( array( 'b', 'c', 'e' ), array_column( ZPREP_Queue::with_a_day( $jobs ), 'n' ) );
		$this->assertSame( array( 2, 5 ), array( count( ZPREP_Queue::first( $jobs, 2 )['jobs'] ), ZPREP_Queue::first( $jobs, 2 )['total'] ) );
		$this->assertCount( 5, ZPREP_Queue::first( $jobs, 0 )['jobs'] );
	}

	public function test_what_is_for_the_server_alone_never_leaves(): void {
		$sent = ZPREP_Queue::to_send( array( array( 'customer' => 'Example Co', 'install_ts' => 5, 'install_day' => '2026-06-10', 'billing_paid' => true, 'cut_lead_id' => 9, 'cut_job' => 'x' ) ) );
		$this->assertSame( array( array( 'customer' => 'Example Co' ) ), $sent );
	}

	public function test_an_approved_estimate_without_its_lead_gets_one_card(): void {
		$e = static function ( string $n, string $name, array $over = array() ): array { return array_merge( array( 'estimate_number' => $n, 'estimate_id' => '9' . $n, 'customer_name' => $name, 'customer_id' => '', 'bucket' => 'ready', 'invoice_statuses' => array() ), $over ); };
		$cards = array( self::lead_card( 101, '1001' ), array( 'lead_id' => 102, 'customer' => 'Alex Sample', 'estimate_number' => '' ) );
		$got   = ZPREP_Queue::approved_cards( array(
			$e( '1001', 'Example Co' ),                                        // in the list
			$e( '1002', 'Alex Sample' ),                                       // its lead names no number, and the customer is the same
			$e( '1003', 'Example Co' ),                                        // a second job of a listed customer
			$e( '1004', 'Jordan Sample' ),                                     // its lead was moved, and has left the stage
			$e( '1005', 'Sam Sample', array( 'bucket' => 'billed' ) ),         // its invoice has a card
			$e( '1006', 'Devin Sample', array( 'invoice_statuses' => array( 'draft' ) ) ),
			$e( '1006', 'Devin Sample' ),
		), $cards, array( '1004' => array( 'state' => 'moved' ), '1003' => array( 'state' => 'no_lead' ) ) );
		$this->assertSame( array( '1003', '1006' ), array_column( $got, 'estimate_number' ) );
		$this->assertStringContainsString( 'invoice drafted', $got[1]['billing_note'] );
		$this->assertStringContainsString( 'lead not there yet', $got[0]['billing_note'] );
	}

	public function test_how_much_was_sold_without_a_plan(): void {
		$this->kinds();
		$l = static function ( string $name, string $says, int $qty ): array { return array( 'name' => $name, 'description' => $says, 'qty' => $qty ); };
		$a = ZPREP_Queue::sold_area( array( $l( 'Shelf', 'Grey [12" x 24"]', 3 ), $l( 'Side panel', 'Grey', 2 ), $l( 'Shelf', 'no size', 1 ), $l( 'Location', '1 Example St', 1 ) ) );
		$this->assertSame( array( 'pieces' => 6, 'area' => 8.0, 'unsized' => 1 ), $a, 'three of 2 sq ft, two of 1 sq ft at their standard size, one nobody can say' );
	}

	/* ------------------------------------------------------------------ the marks */

	public function test_the_first_time_is_said_once(): void {
		$this->assertTrue( ZPREP_Marks::set( ZPREP_Marks::FINISHED, 'est:1001', self::ALEX, 5, '1001' ) );
		$this->assertFalse( ZPREP_Marks::set( ZPREP_Marks::FINISHED, 'est:1001', self::JORDAN, 5, '1001' ) );
		$this->assertSame( array(), ZPREP_Marks::of( ZPREP_Marks::PRINTED, array( 'est:1001' ) ) );
		ZPREP_Marks::forget( array( ZPREP_Marks::FINISHED ), array( 'est:1001' ) );
		$this->assertTrue( ZPREP_Marks::set( ZPREP_Marks::FINISHED, 'est:1001', self::ALEX ) );
		$this->assertFalse( ZPREP_Marks::set( ZPREP_Marks::KEPT, 'est:<b>', self::ALEX ), 'not a job' );
	}

	/* ------------------------------------------------------------------ the colour */

	private function words(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Colors::OPT ] = array( 'material' => array( 'fabric', 'cloth' ), 'colors' => array( 'grey' => array( 'graphite' ), 'teal' => array( 'teal' ) ) );
	}

	public function test_a_colour_is_read_only_before_the_material(): void {
		$this->words();
		foreach ( array(
			'Panel, sand fabric for all'            => array( 'sand', true ),
			'Sand-fabric'                           => array( 'sand', true ),
			'Graphite cloth'                      => array( 'grey', true ),
			'sand fabric on the porch'              => array( 'sand', false ),
			'A sand gate'                         => array( '', false ),
			'sand fabric, grey fabric'                => array( '', false ),
			'Fabric'                                => array( '', false ),
			'teal fabric'                           => array( 'teal', true ),
		) as $text => $want ) {
			$this->assertSame( array( 'color' => $want[0], 'all' => $want[1] ), ZPREP_Colors::in_text( $text ), $text );
		}
	}

	public function test_without_a_setting_only_the_plain_word_counts(): void {
		$this->assertSame( 'grey', ZPREP_Colors::in_text( 'grey material' )['color'] );
		$this->assertSame( '', ZPREP_Colors::in_text( 'grey fabric' )['color'] );
	}

	public function test_what_a_job_is_cut_in_when_nobody_picks(): void {
		$paper = array( 'color' => 'sand', 'doc' => 'invoice #2001' );
		$this->assertSame( array( 'color' => 'sand', 'from' => 'paper', 'doc' => 'invoice #2001', 'missing' => '' ), ZPREP_Colors::settle( $paper, 'grey' ) );
		$this->assertSame( array( 'grey', 'kept' ), array_slice( array_values( ZPREP_Colors::settle( null, 'Grey' ) ), 0, 2 ) );
		$none = ZPREP_Colors::settle( array( 'color' => 'teal', 'doc' => 'estimate #1001' ), '' );
		$this->assertSame( array( '', 'teal', 'estimate #1001' ), array( $none['color'], $none['missing'], $none['doc'] ), 'a colour there is no roll of is said, never cut in' );
		$this->assertSame( '', ZPREP_Colors::settle( null, 'purple' )['color'] );
	}

	public function test_the_newest_document_that_names_a_colour_decides(): void {
		$doc = static function ( string $kind, string $n, int $ts, string $color, bool $all = true ): array { return array( 'kind' => $kind, 'number' => $n, 'ts' => $ts, 'says_color' => array( 'color' => $color, 'all' => $all ) ); };
		$this->assertSame( array( 'color' => 'sand', 'doc' => 'invoice #2001' ), ZPREP_Billing_Chain::decide( array( $doc( 'estimate', '1001', 9, 'grey' ), $doc( 'invoice', '2001', 5, 'sand' ) ) )['color'] );
		$this->assertSame( array( 'color' => 'grey', 'doc' => 'estimate #1001' ), ZPREP_Billing_Chain::decide( array( $doc( 'estimate', '1001', 9, 'grey' ), $doc( 'invoice', '2001', 5, '' ) ) )['color'] );
		$this->assertNull( ZPREP_Billing_Chain::decide( array( $doc( 'estimate', '1001', 9, 'grey' ), $doc( 'invoice', '2001', 5, 'sand', false ) ) )['color'], 'the newest speaks of a part of the job: each row keeps its own' );
	}

	public function test_a_colour_picked_by_hand_holds_for_that_job_alone(): void {
		$plan = array( 'summary' => array( 'total_pieces' => 2 ), 'pages' => array() );
		ZPREP_Plan_Preview::remember( 'Example Co', '', $plan, '', '1001', 101, 'sand' );
		$this->assertSame( 'sand', ZPREP_Plan_Preview::picked_for( 'Example Co', '', '', '1001', 101 )['color'] );
		$this->assertSame( '', ZPREP_Plan_Preview::picked_for( 'Example Co', '', '', '1002', 0 )['color'], 'the same customer\'s other job' );
		$this->assertSame( 'sand', ZPREP_Plan_Preview::picked_for( 'Another name', '', '', '', 101 )['color'] );
		$GLOBALS['zdz_test_options'][ ZPREP_Plan_Preview::OPTION ] = array_map( static function ( $r ) { $r['at'] -= 9; return $r; }, $GLOBALS['zdz_test_options'][ ZPREP_Plan_Preview::OPTION ] );
		ZPREP_Plan_Preview::remember( 'Example Co', '', $plan, '1001', '1001', 101, '' );
		$this->assertSame( '', ZPREP_Plan_Preview::picked_for( 'Example Co', '', '', '1001', 101 )['color'], 'the last word counts' );
	}

	public function test_the_words_are_kept_as_typed_and_as_a_pack_writes_them(): void {
		$typed = ZPREP_Colors::sanitize( array( 'material' => 'Fabric, wire  cloth', 'colors_text' => "Grey | graphite, storm grey\nnothing\n| x" ) );
		$this->assertSame( array( 'material' => array( 'fabric', 'wire cloth' ), 'colors' => array( 'grey' => array( 'graphite', 'storm grey' ) ), 'usual_grade' => '', 'grades' => array() ), $typed );
		$this->assertSame( $typed, ZPREP_Colors::sanitize( $typed ), 'saving the page again changes nothing' );
		$this->assertSame( $typed, ZPREP_Colors::clean( array( 'material' => array( 'Fabric', 'wire cloth' ), 'colors' => array( array( 'color' => 'Grey', 'words' => array( 'graphite', 'storm grey' ) ) ) ) ) );
		$this->assertSame( 'grey | graphite, storm grey', ZPREP_Colors::to_text( $typed['colors'] ) );
	}

	/* ------------------------------------------------------------------ what to bring */

	public function test_what_goes_with_ready_made_pieces_by_the_notes(): void {
		$rows = ZPREP_Bring::from_text( "clear sealant\nred sealant | red roof, brick\n\n<b>tape</b>" );
		$this->assertSame( array( 'clear sealant', 'red sealant', 'tape' ), array_column( $rows, 'text' ) );
		$this->assertSame( array( 'clear sealant', 'tape' ), ZPREP_Bring::pick( $rows, array( 'A plain house', null ) ) );
		$this->assertSame( array( 'red sealant' ), ZPREP_Bring::pick( $rows, array( 'It has a red-roof.' ) ) );
		$this->assertSame( array( 'clear sealant', 'tape' ), ZPREP_Bring::pick( $rows, array( 'brickwork' ) ), 'a whole word only' );
		$this->assertSame( array(), ZPREP_Bring::pick( array(), array( 'x' ) ) );
		$this->assertSame( $rows, ZPREP_Bring::sanitize( $rows ) );
		$this->assertSame( $rows, ZPREP_Bring::sanitize( array( 'text' => ZPREP_Bring::to_text( $rows ) ) ) );
	}
}
