<?php
/**
 * The statements behind an opened job: that the shop has finished its part and takes it up again, the lead's stage, where
 * the customer came from, the history, the notes; tests kept out of the lists; and the practice job, made and taken away.
 *
 * @package Zorderz\Tests
 */

final class StatementsJobSheetTest extends ZDZ_Database_Case {

	/** @var int */
	private $boss, $seller, $worker;

	/** @var object|null */
	private $crm;

	public function set_up() {
		parent::set_up();
		require_once ZJOB_DIR . 'includes/class-zjob-admin.php'; // these two are loaded on the admin's screens only
		require_once ZJOB_DIR . 'includes/class-zjob-practice.php';
		$this->boss   = $this->person( 'Morgan Reed', 'administrator' );
		$this->seller = $this->person( 'Jordan Hill' );
		$this->worker = $this->person( 'Sam Lake', 'zdz_tech' );
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		self::forget();
	}

	public function tear_down() {
		parent::tear_down();
		self::forget();
		self::ask_again();
	}

	private static function forget(): void {
		foreach ( array( 'ZJOB_Project_PV_Test', 'ZJOB_Part_Stage', 'ZJOB_Part_Search', 'ZJOB_Stage_Rules', 'ZJOB_Scope', 'ZJOB_Project_Marks', 'ZJOB_Project_Locate' ) as $class ) {
			$class::flush_memo();
		}
		ZDZ_Data_Permissions::flush_cache();
	}

	private function job( array $more = array() ): int {
		return $this->put( 'zdz_jobs', $more + array( 'customer_name' => 'Casey Example', 'customer_address' => '5 Example Street, Springfield', 'status' => 'open', 'component' => 'service', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ),
			'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'created_by' => $this->seller, 'assigned_user_id' => $this->worker ) );
	}

	private static function lines( int $job ): array {
		return array_column( ZJOB_Job_History::lines_of( ZJOB_Jobs::get( $job ) ), 'words' );
	}

	/** A CRM that answers from this test: lead => [ stage, source ]. */
	private function crm( array $leads ): void {
		$crm = new class( $leads ) implements ZJOB_CRM_Lead_Provider {
			public $leads, $asked = array();
			public function __construct( array $leads ) { $this->leads = $leads; }
			public function available(): bool { return true; }
			public function create_child_lead( array $job ): array { return array( 'ok' => false, 'child_lead_id' => 0, 'steps' => array(), 'error' => 'no' ); }
			public function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array { return array( 'ok' => true, 'error' => '', 'steps' => array() ); }
			public function post_eta_note( array $job, string $eta, int $worker_id ): array { return array( 'ok' => true, 'error' => '' ); }
			public function close_child_lead( array $job, int $actor_id, bool $auto = false ): array { return array( 'ok' => true, 'error' => '', 'steps' => array() ); }
			public function resolve_contact_info( int $contact_id ): array { return array( 'address' => '', 'phone' => '', 'business' => '' ); }
			public function post_job_note( array $job, string $note, int $actor_id ): array { return array( 'ok' => true, 'error' => '' ); }
			public function lead_source( int $lead_id ): array { $this->asked[] = $lead_id; return array( 'ok' => true, 'source' => $this->leads[ $lead_id ][1] ?? '', 'more' => '', 'error' => '' ); }
			public function lead_sources(): array { return array( 'Fair', 'Neighbor' ); }
			public function set_lead_source( int $lead_id, string $name ): array { $this->leads[ $lead_id ][1] = $name; return array( 'ok' => true, 'source' => $name, 'error' => '' ); }
			public function lead_stage( int $lead_id ): array {
				$this->asked[] = $lead_id;
				return isset( $this->leads[ $lead_id ] ) ? array( 'ok' => true, 'stage' => $this->leads[ $lead_id ][0], 'error' => '' ) : array( 'ok' => false, 'stage' => '', 'error' => 'not_found' );
			}
		};
		add_filter( 'zdz_job_crm_provider', static function () use ( $crm ) { return $crm; } );
		$this->crm = $crm;
		self::ask_again();
	}

	/** Which CRM it is, is asked once a request. */
	private static function ask_again(): void {
		$p = new ReflectionProperty( 'ZJOB_CRM', 'provider' );
		$p->setAccessible( true );
		$p->setValue( null, null );
	}

	public function test_the_shops_part_moves_a_job_and_can_be_taken_back(): void {
		$job  = $this->job( array( 'crm_child_lead_id' => 91, 'scheduled_appt_id' => 55 ) );
		$shut = $this->job( array( 'crm_child_lead_id' => 91, 'status' => 'done' ) );
		$this->assertFalse( ZJOB_Job_Stage::is_ready( ZJOB_Jobs::get( $job ) ) );
		do_action( 'zprep_cut_finished', array( 'lead_id' => 91, 'job_ids' => array(), 'project_ids' => array() ), $this->boss );
		do_action( 'zprep_cut_finished', array( 'lead_id' => 91, 'job_ids' => array(), 'project_ids' => array() ), $this->boss );
		$row = ZJOB_Jobs::get( $job );
		$this->assertTrue( ZJOB_Job_Stage::is_ready( $row ) );
		$this->assertSame( $this->boss, (int) $row['ready_by'] );
		$this->assertSame( array( 'present', 'future' ), array( ZJOB_Jobs::bucket_for( $row, $this->worker ), ZJOB_Jobs::bucket_for( $row, $this->boss ) ) );
		$this->assertNull( ZJOB_Jobs::get( $shut )['ready_at'], 'work that is done is not made ready' );
		$this->assertSame( 1, count( array_keys( self::lines( $job ), 'The shop has finished its part. The job is ready.', true ) ), 'said once' );
		ZJOB_Job_Stage::on_shop_changed( 91, array( 'bench' => array( 'state' => 'complete' ) ), 'lead:91' );
		$this->assertTrue( ZJOB_Job_Stage::is_ready( ZJOB_Jobs::get( $job ) ), 'still done' );
		ZJOB_Job_Stage::on_shop_changed( 91, array( 'bench' => array( 'state' => 'started' ) ), 'lead:91' );
		$this->assertFalse( ZJOB_Job_Stage::is_ready( ZJOB_Jobs::get( $job ) ) );
	}

	public function test_the_leads_stage_is_read_for_open_jobs_once_the_business_wants_it(): void {
		$this->crm( array( 91 => array( 'Cut', '' ), 92 => array( 'Won', '' ) ) );
		$own  = $this->job( array( 'crm_child_lead_id' => 91, 'parent_lead_id' => 92 ) );
		$gone = $this->job( array( 'parent_lead_id' => 93, 'crm_stage' => 'Old' ) );
		$this->job( array( 'parent_lead_id' => 92, 'status' => 'done' ) );
		$this->job();
		ZJOB_Job_Stage::sweep();
		$this->assertSame( array(), $this->crm->asked, 'nothing is asked before' );
		update_option( ZJOB_Rules::CRM_OPTION, array( 'follow' => true, 'moves' => array( array( 'stage' => 'cut', 'who' => 'worker', 'says' => 'In the shop' ) ) ) );
		ZJOB_Job_Stage::sweep();
		$this->assertSame( array( 91, 93 ), $this->crm->asked, 'the job\'s own lead before the customer\'s; one that is done, or has none, not at all' );
		$row = ZJOB_Jobs::get( $own );
		$this->assertSame( array( 'stage' => 'Cut', 'says' => 'In the shop' ), ZJOB_Job_Stage::said( $row ) );
		$this->assertSame( array( 'present', 'future' ), array( ZJOB_Jobs::bucket_for( $row, $this->worker ), ZJOB_Jobs::bucket_for( $row, $this->seller ) ) );
		$this->assertSame( 'Old', ZJOB_Jobs::get( $gone )['crm_stage'], 'a lead that is not there leaves what the job says' );
		$this->assertContains( 'Now in "Cut" in the CRM.', self::lines( $own ) );
		$this->assertSame( array(), ZJOB_Job_Stage::waiting( 5 ), 'not asked again at once' );
	}

	public function test_where_the_customer_came_from(): void {
		$this->crm( array( 92 => array( '', 'Fair' ) ) );
		$job = $this->job( array( 'parent_lead_id' => 92 ) );
		$this->assertSame( array( 'source' => '', 'more' => '', 'ask' => true, 'can' => true ), ZJOB_Lead_Source::known( ZJOB_Jobs::get( $job ), null ) );
		$this->assertSame( 'Fair', ZJOB_Lead_Source::ask( ZJOB_Jobs::get( $job ) )['source'] );
		$this->assertSame( 'Fair', ZJOB_Lead_Source::ask( ZJOB_Jobs::get( $job ) )['source'] );
		$this->assertSame( array( 92 ), $this->crm->asked, 'the lead is asked once' );
		$this->assertSame( 'unknown_source', ZJOB_Lead_Source::set( ZJOB_Jobs::get( $job ), 'Made up', $this->seller )['error'] );
		$this->assertTrue( ZJOB_Lead_Source::set( ZJOB_Jobs::get( $job ), 'Neighbor', $this->seller )['ok'] );
		$this->assertSame( 'Neighbor', ZJOB_Jobs::get( $job )['lead_source'] );
		$this->assertContains( 'Wrote down where the customer came from: Neighbor.', self::lines( $job ) );
		// Without a lead, the business's own list, kept on the job alone.
		$loose = $this->job();
		$this->assertFalse( ZJOB_Lead_Source::known( ZJOB_Jobs::get( $loose ), null )['can'] );
		update_option( ZJOB_Rules::CRM_OPTION, array( 'sources' => array( 'Yard sign' ) ) );
		$this->assertSame( array( 'names' => array( 'Yard sign' ), 'crm' => false ), ZJOB_Lead_Source::names( ZJOB_Jobs::get( $loose ) ) );
		$this->assertTrue( ZJOB_Lead_Source::set( ZJOB_Jobs::get( $loose ), 'Yard sign', $this->seller )['ok'] );
	}

	public function test_the_history_says_each_thing_once_and_an_older_job_has_one_too(): void {
		wp_set_current_user( $this->seller );
		$new = ZJOB_Jobs::create( array( 'component' => 'service', 'customer_name' => 'Casey Example', 'assigned_user_id' => $this->worker ), $this->seller );
		$this->assertSame( array( 'Job made and given to Sam Lake.' ), self::lines( $new ) );
		$old = $this->job( array( 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 7200 ), 'status' => 'done', 'closed_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ), 'closed_by' => $this->seller, 'assurance_level' => 'two_party' ) );
		$this->put( 'zjob_user_log', array( 'user_id' => $this->seller, 'action' => 'job_reassigned', 'app_id' => 'jobs', 'meta' => wp_json_encode( array( 'job_id' => $old, 'new_assignee' => $this->worker ) ), 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40000 ) ) );
		$this->assertSame( array( 'Job made and given to Sam Lake.', 'Given to Sam Lake.', 'On the way. The job has started.', 'Signed off and closed.' ), self::lines( $old ) );
	}

	public function test_the_sheet_leaves_amounts_out_and_shows_the_notes(): void {
		$items = wp_json_encode( array( array( 'description' => 'Oak shelf', 'sub_description' => 'Two brackets', 'dimensions' => '36 x 12', 'quantity' => 2, 'rate' => 50, 'total' => 100 ) ) );
		$est   = $this->put( 'zest_estimates', array( 'items_json' => $items, 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'customer_name' => 'Casey Example', 'created_by' => $this->seller, 'status' => 'accepted', 'doc_number' => 'E-7' ) );
		$job   = $this->job( array( 'estimate_id' => $est ) );
		$mine  = ZJOB_Notes::add( $job, $this->worker, 'Bring the long ladder' );
		ZJOB_Notes::add( $job, $this->seller, 'They are home after noon', array( 'visibility' => ZJOB_Notes::VIS_TEAM ) );
		$r = ZJOB_Job_Sheet::reply( ZJOB_Jobs::get( $job ), $this->worker );
		$this->assertSame( array( 'E-7', null, null ), array( $r['scope']['estimate_num'], $r['scope']['lines'][0]['total'], $r['scope']['total'] ), 'the work without its price' );
		$this->assertSame( array( array( 'Bring the long ladder', false, true ), array( 'They are home after noon', true, false ) ), array_map( static function ( $n ) { return array( $n['words'], $n['team'], $n['can_remove'] ); }, $r['notes'] ) );
		update_option( ZJOB_Rules::OPTION, array( 'job_amounts' => true ) );
		$this->assertSame( 100.0, ZJOB_Job_Sheet::reply( ZJOB_Jobs::get( $job ), $this->worker )['scope']['total'] );
		$this->assertTrue( ZJOB_Notes::remove( $mine, $this->worker ) );
		$this->assertCount( 1, ZJOB_Job_Sheet::notes( ZJOB_Jobs::get( $job ), $this->worker ) );
		$this->assertSame( array( true, false ), array( ZJOB_Jobs::actor_can_manage( $this->worker, ZJOB_Jobs::get( $job ) ), ZJOB_Jobs::actor_can_manage( $this->person( 'Riley Stone' ), ZJOB_Jobs::get( $job ) ) ) );
	}

	public function test_tests_stay_out_of_the_lists_where_the_business_wants_it(): void {
		$make = function ( string $name, string $street ): string {
			$id  = $this->put( 'zest_estimates', array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'customer_name' => $name, 'customer_street' => $street, 'customer_city' => 'Springfield', 'created_by' => $this->seller, 'status' => 'accepted', 'accepted_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
			$job = $this->job( array( 'estimate_id' => $id, 'customer_name' => $name ) );
			$pid = Zjob_Project::ensure_for_estimate( $id );
			Zjob_Project::attach_job( $pid, $job );
			return $pid;
		};
		$real = $make( 'Casey Example', '1 Example Street' );
		$test = $make( 'Test Example', '2 Example Street' );
		ZJOB_Part_Stage::refresh( array( $real, $test ) );
		$seen = function ( int $uid ): array {
			self::forget();
			return array_filter( ZJOB_Part_Search::counts( $uid, 'all' ) );
		};
		$this->assertSame( array( 'working' => 2 ), $seen( $this->seller ), 'as ever' );
		$this->assertSame( 403, ZJOB_Part_Tests::say( $real, 'test', $this->boss )[1], 'nothing can be said while the rule is off' );
		update_option( ZJOB_Rules::OPTION, array( 'hide_tests' => true ) );
		$this->assertSame( array( 'working' => 1 ), $seen( $this->seller ) );
		$this->assertSame( array( 'working' => 1, 'tests' => 1 ), $seen( $this->boss ) );
		$this->assertSame( array( $test ), array_map( 'strval', array_keys( ZJOB_Part_Search::page( $this->boss, 'all', 'tests' ) ) ) );
		$this->assertSame( array( 0, 1 ), array( ZJOB_Part_Search::match( 'test', $this->seller )['n'], ZJOB_Part_Search::match( 'test', $this->boss )['n'] ), 'an administrator finds it by its words too' );
		$this->assertSame( array( $real ), array_keys( ZJOB_My_Next::read( time(), $this->seller )['projects'] ) );
		$this->assertSame( 403, ZJOB_Part_Tests::say( $test, 'real', $this->seller )[1] );
		$this->assertTrue( ZJOB_Part_Tests::say( $test, 'real', $this->boss ) );
		$this->assertTrue( ZJOB_Part_Tests::say( $real, 'test', $this->boss ) );
		$this->assertSame( array( 'working' => 1, 'tests' => 1 ), $seen( $this->boss ) );
		$this->assertSame( array( $real ), array_map( 'strval', array_keys( ZJOB_Part_Search::page( $this->boss, 'all', 'tests' ) ) ), 'what was said goes before the name' );
		$this->assertTrue( ZJOB_Part_Tests::say( $real, 'auto', $this->boss ) );
		$this->assertSame( array( 'working' => 2 ), $seen( $this->seller ) );
		$this->assertSame( array( '', 'test' ), array_column( ZJOB_Project_Marks::history( $real ), 'detail' ) );
	}

	public function test_a_practice_job_is_made_once_and_leaves_nothing_behind(): void {
		$this->crm( array() );
		$before = (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zdz_jobs' ) );
		$this->assertFalse( ZJOB_Practice::make( $this->seller )['ok'] );
		$r = ZJOB_Practice::make( $this->boss );
		$this->assertTrue( $r['ok'] );
		$this->assertFalse( ZJOB_Practice::make( $this->boss )['ok'], 'one at a time' );
		$job = ZJOB_Jobs::get( $r['job'] );
		$this->assertTrue( ZJOB_Jobs::is_test_name( $job['customer_name'] ) );
		$this->assertSame( array( $this->boss, $this->boss, 0, 0 ), array( (int) $job['assigned_user_id'], (int) $job['created_by'], (int) $job['crm_child_lead_id'], (int) $job['parent_lead_id'] ) );
		$this->assertStringNotContainsString( '5050', $job['access_notes'], 'its codes are sealed like real ones' );
		$this->put( 'zdz_sealed', array( 'scope_type' => 'job', 'scope_id' => (string) $r['job'], 'kind' => 'gate', 'sealed' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // whether or not this machine has a key to keep codes with
		$sealed = 'SELECT COUNT(*) FROM ' . ZDZ_Sealed::t_sealed() . " WHERE scope_type = 'job' AND scope_id = %s";
		$this->assertSame( ZDZ_Sealed::can_keep() ? 4 : 1, (int) $this->value( $sealed, (string) $r['job'] ) );
		$other = $this->job( array( 'customer_name' => 'Test customer (practice)' ) );
		$this->assertSame( array( 1, 0, 0 ), array_values( array_intersect_key( ZJOB_Practice::remove( $this->boss ), array_flip( array( 'removed', 'kept', 'held' ) ) ) ) );
		$this->assertNull( ZJOB_Jobs::get( $r['job'] ) );
		$this->assertNotNull( ZJOB_Jobs::get( $other ), 'only what it made' );
		$this->assertSame( 0, (int) $this->value( $sealed, (string) $r['job'] ) );
		$this->assertSame( array( $before + 1, 0, 0 ), array( (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zdz_jobs' ) ), (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zdz_job_events' ) . ' WHERE job_id = %d', $r['job'] ), (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zdz_job_notes' ) . ' WHERE job_id = %d', $r['job'] ) ) );
		$this->assertSame( array(), ZJOB_Practice::made() );
		// One that somebody made their own stays.
		$again = ZJOB_Practice::make( $this->boss );
		$GLOBALS['wpdb']->update( self::t( 'zdz_jobs' ), array( 'customer_name' => 'Casey Example' ), array( 'id' => $again['job'] ) );
		$this->assertSame( 1, ZJOB_Practice::remove( $this->boss )['kept'] );
		$this->assertNotNull( ZJOB_Jobs::get( $again['job'] ) );
	}
}
