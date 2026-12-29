<?php
/**
 * The statements of Prep about a customer's job: what is remembered of it (one row for each thing and job, the first time
 * said once), the sizes typed for it (two people, one of them told), and what the other apps are told when its cut list is
 * done, with the Project and the jobs that Jobs has for it.
 *
 * @package Zorderz\Tests
 */

final class StatementsPrepTest extends ZDZ_Database_Case {

	/** @var array[] what zprep_cut_finished was fired with */
	private $told = array();

	public function set_up() {
		parent::set_up();
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		add_action( 'zprep_cut_finished', function ( $refs, $uid ) { $this->told[] = array( $refs, $uid ); }, 10, 2 );
	}

	private function row( int $qty ): array {
		return array( array( 'kind' => 'custom', 'qty' => $qty, 'width' => 12, 'height' => 24, 'shape' => 'rectangle', 'color' => '', 'notes' => "it's \u{1F4D0}" ) );
	}
	private static function card( string $key ): array {
		list( $kind, $n ) = '' === $key ? array( '', '' ) : explode( ':', $key, 2 );
		return array( 'number' => $n, 'invoice' => 'inv' === $kind, 'key' => $key );
	}

	/** An update dropped over a site that has Prep's tables of the version before makes the new ones, and says since when prints are kept. */
	public function test_the_new_tables_come_with_the_next_request(): void {
		global $wpdb;
		$this->assertSame( ZPREP_JOB_TABLES, get_option( 'zprep_jobs_schema_version' ) );
		foreach ( array( ZPREP_Marks::table_name(), ZPREP_Job_Sizes::table_name() ) as $t ) {
			$this->assertSame( $t, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) );
		}
		$since = (int) get_option( ZPREP_Marks::SINCE_OPT );
		$this->assertGreaterThan( 0, $since );
		update_option( ZPREP_Marks::SINCE_OPT, 5, false );
		ZPREP_Marks::migrate();
		$this->assertSame( 5, (int) get_option( ZPREP_Marks::SINCE_OPT ), 'said once' );
	}

	public function test_a_mark_is_one_row_and_its_first_time_is_said_once(): void {
		$this->assertTrue( ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'est:1001', 3, 7, '1001' ) );
		$this->assertFalse( ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'est:1001', 4, 8, '1001' ) );
		$this->assertTrue( ZPREP_Marks::set( ZPREP_Marks::KEPT, 'est:1001', 3 ) );
		$got = ZPREP_Marks::of( ZPREP_Marks::PRINTED, array( 'est:1001', 'inv:1001' ) );
		$this->assertSame( array( 'est:1001' ), array_keys( $got ) );
		$this->assertSame( 8, $got['est:1001']['lead_id'], 'the last one' );
		$this->assertSame( '2', $this->value( 'SELECT COUNT(*) FROM ' . ZPREP_Marks::table_name() . ' WHERE job_key = %s', 'est:1001' ) );
		$this->put( 'zprep_job_marks', array( 'mark' => 'printed', 'job_key' => 'est:900', 'marked_at' => time() - 500 * DAY_IN_SECONDS ) );
		ZPREP_Marks::set( ZPREP_Marks::PRINTED, 'est:1002', 3 );
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . ZPREP_Marks::table_name() . ' WHERE job_key = %s', 'est:900' ), 'what is old is let go' );
		ZPREP_Marks::forget( array( ZPREP_Marks::PRINTED ), array( 'est:1001', 'est:1002' ) );
		$this->assertSame( array(), ZPREP_Marks::of( ZPREP_Marks::PRINTED, array( 'est:1001', 'est:1002' ) ) );
	}

	public function test_typed_sizes_are_one_record_and_the_later_of_two_is_told(): void {
		$a   = $this->person( 'Alex Reed' );
		$b   = $this->person( 'Sam Reed' );
		$job = array( 'lead_id' => 0, 'source_job' => 'inv:2001', 'customer' => 'Riley Park' );
		$one = ZPREP_Job_Sizes::save( $job, $this->row( 2 ), '', false, $a );
		$this->assertTrue( $one['ok'], $one['message'] );
		$this->assertSame( "it's \u{1F4D0}", $one['row']['rows'][0]['notes'] );
		$this->assertFalse( ZPREP_Job_Sizes::save( $job, $this->row( 3 ), '', false, $b )['ok'] );
		$v    = ZPREP_Job_Sizes::version( $one['row'] );
		$same = ZPREP_Job_Sizes::save( $job, $this->row( 2 ), $v, false, $a );
		$this->assertTrue( $same['ok'], 'the same again is no trouble, though the database may count no row' );
		$two = ZPREP_Job_Sizes::save( $job, $this->row( 4 ), ZPREP_Job_Sizes::version( $same['row'] ), true, $b );
		$this->assertTrue( $two['ok'], $two['message'] );
		$this->assertSame( array( 4, 'photo' ), array( $two['row']['rows'][0]['qty'], $two['row']['source'] ) );
		$this->assertFalse( ZPREP_Job_Sizes::save( $job, $this->row( 9 ), $v, false, $a )['ok'] );
		$this->assertSame( array( 'inv:2001' ), array_keys( ZPREP_Job_Sizes::of_keys( array( 'inv:2001', 'est:2001' ) ) ) );
		$this->assertNull( ZPREP_Job_Sizes::for_job( 0, '2001' ) );

		$lead = ZPREP_Job_Sizes::save( array( 'lead_id' => 71, 'source_job' => '' ), $this->row( 5 ), '', false, $a );
		$this->assertTrue( $lead['ok'] );
		$this->assertSame( 5, ZPREP_Job_Sizes::for_job( 71, '1071' )['rows'][0]['qty'], 'first met by its lead, now by its number' );
	}

	/** The estimate's Project, its jobs, and the note that goes on it. */
	public function test_a_finished_cut_is_told_once_with_what_jobs_has(): void {
		$boss = $this->person( 'Jordan Hill', 'administrator' );
		wp_set_current_user( $boss );
		$est = $this->put( 'zest_estimates', array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'customer_name' => 'Riley Park', 'created_by' => $boss, 'doc_number' => '1001', 'doc_type' => 'estimate' ) );
		$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $est, 'created_by' => $boss ) );
		$job = $this->put( 'zdz_jobs', array( 'estimate_id' => $est, 'customer_name' => 'Riley Park', 'component' => 'service', 'status' => 'open', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$off = $this->put( 'zdz_jobs', array( 'estimate_id' => $est, 'customer_name' => 'Riley Park', 'component' => 'other', 'status' => 'cancelled', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertSame( $pid, ZPREP_Projects::of_job( 0, '1001' ) );
		$this->assertSame( $pid, ZPREP_Projects::of_job( 0, 'est:1001' ) );
		$this->assertSame( '', ZPREP_Projects::of_job( 0, 'inv:1001' ), 'an invoice of that number is another job' );

		$saved = ZPREP_Job_Sizes::save( array( 'lead_id' => 0, 'source_job' => '1001', 'customer' => 'Riley Park' ), $this->row( 2 ), '', false, $boss );
		$this->assertTrue( $saved['ok'] && $saved['noted'], 'the same lines, as a note on the Project' );
		$note = ZPREP_Job_Sizes::for_job( 0, '1001' )['note_id'];
		$this->assertStringContainsString( '[12" x 24"] × 2', (string) $this->value( 'SELECT body FROM ' . ZNOTE_DB::notes() . ' WHERE id = %d', $note ) );
		$again = ZPREP_Job_Sizes::save( array( 'lead_id' => 0, 'source_job' => '1001' ), $this->row( 6 ), ZPREP_Job_Sizes::version( $saved['row'] ), false, $boss );
		$this->assertTrue( $again['ok'] );
		$this->assertSame( (string) $note, (string) ZPREP_Job_Sizes::for_job( 0, '1001' )['note_id'], 'brought up to date, not a second one' );
		$this->assertStringContainsString( '× 6', (string) $this->value( 'SELECT body FROM ' . ZNOTE_DB::notes() . ' WHERE id = %d', $note ) );

		foreach ( array( 1, 2 ) as $press ) {
			ZPREP_Job_Desk::finished( 0, '1001', self::card( 'inv:2001' ), $boss );
		}
		$this->assertCount( 1, $this->told );
		$this->assertSame(
			array( array( 'job_key' => 'est:1001', 'lead_id' => 0, 'estimate_numbers' => array( '1001' ), 'invoice_numbers' => array( '2001' ), 'project_ids' => array( $pid ), 'job_ids' => array( $job ) ), $boss ),
			$this->told[0],
			'without the cancelled one (' . $off . ')'
		);
		do_action( 'zprep_cut_state_changed', 0, array( 'bench' => array( 'state' => 'partial' ) ), 'est:1001' );
		ZPREP_Job_Desk::finished( 0, '1001', self::card( '' ), $boss );
		$this->assertCount( 2, $this->told, 'taken back and finished anew' );
		ZPREP_Job_Desk::finished( 0, 'remake:4', self::card( '' ), $boss );
		$this->assertCount( 2, $this->told, 'the shop\'s own work is not a customer\'s' );
	}

	/** A job that only Jobs has is found by its name or its estimate's number, and opens for whoever Jobs lets open its Project. */
	public function test_a_job_that_only_jobs_has(): void {
		$boss = $this->person( 'Jordan Hill', 'administrator' );
		$out  = $this->person( 'Casey Reed', 'subscriber' );
		$est  = $this->put( 'zest_estimates', array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'customer_name' => 'Morgan Example', 'created_by' => $boss, 'doc_number' => '1042', 'doc_type' => 'estimate' ) );
		$pid  = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $est, 'created_by' => $boss ) );
		$this->assertTrue( ZPREP_Projects::may_open( $boss, $pid ) );
		$this->assertFalse( ZPREP_Projects::may_open( $out, $pid ) );
		$this->assertFalse( ZPREP_Dashboard::job_scope_allows( $out, 0, 'project:' . $pid ) );
		$this->assertTrue( ZPREP_Dashboard::job_scope_allows( $boss, 0, 'project:' . $pid ) );
		global $wpdb;
		$wpdb->replace( ZJOB_Project_Locate::table(), array( 'project_id' => $pid, 'address' => '12 Example Street, Springfield', 'customer_name' => 'Morgan Example', 'begun_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // Jobs' own index, which it fills in the background
		$got = ZPREP_Projects::find( 'Morgan', $boss );
		$this->assertSame( array( 'est:1042' ), array_column( $got, 'job_key' ), wp_json_encode( $got ) );
		$this->assertSame( array(), ZPREP_Projects::find( 'Morgan', $out ) );
		$this->assertSame( array( 'est:1042' ), array_column( ZPREP_Projects::find( '1042', $boss ), 'job_key' ), 'and by its estimate\'s number, which "Start in Prep" sends' );
		$this->assertSame( array(), ZPREP_Projects::find( '1042', $out ) );
		$this->assertSame( array(), ZPREP_Projects::find( '1043', $boss ) );
	}
}
