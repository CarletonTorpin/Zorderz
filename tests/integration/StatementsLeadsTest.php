<?php
/**
 * Leads' statements: a group is filed once and in one piece, its counts, who has a customer already, the queue that puts
 * its leads in the CRM, the e-mails to leads, and the searches a Privacy View account may run in a day.
 *
 * @package Zorderz\Tests
 */

final class StatementsLeadsTest extends ZDZ_Database_Case {

	const NOW = 1772618400; // 2026-03-04 10:00:00 UTC

	/** The write-back queue makes its table when it is first asked for: before the tests, not in one's transaction. */
	public static function wpSetUpBeforeClass(): void {
		self::call( 'ZL_Nutshell_Writeback', 'ensure_table' );
	}

	public function set_up() {
		parent::set_up();
		ZL_Lead_Groups::$now    = self::NOW;
		ZL_Lead_Groups::$kicker = function () {}; // no request to this site
		ZL_Lead_Groups::reset_names();
	}

	public function tear_down() {
		ZL_Lead_Groups::$now    = null;
		ZL_Lead_Groups::$kicker = null;
		parent::tear_down();
	}

	private static function ago( int $ago ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $ago );
	}

	private function search( array $more = array() ): int {
		return $this->put( 'zl_batches', $more + array( 'batch_tag' => 'FULL', 'status' => 'complete', 'created_at' => self::ago( 3600 ) ) );
	}

	private function lead( int $batch, array $more = array() ): int {
		return $this->put( 'zl_leads', $more + array( 'batch_id' => $batch, 'first_name' => 'Alex', 'created_at' => self::ago( 3600 ) ) );
	}

	private function lead_row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'zl_leads' ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/* ── Filing ─────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_search_is_filed_once_and_whole(): void {
		$boss  = $this->person( 'Alex Reed', 'administrator' );
		$owner = $this->person( 'Jordan Lee', 'administrator' );
		$third = $this->person( 'Sam Hill', 'administrator' );
		$other = $this->search( array( 'filed_at' => self::ago( 7200 ), 'filed_by' => $boss, 'owner_user_id' => $third ) );
		$this->lead( $other, array( 'email' => 'Riley@Example.com' ) );
		$this->put( 'zl_lead_history', array( 'freshbooks_client_id' => '111', 'email' => 'x@example.com', 'last_generated_at' => self::ago( 86400 * 200 ), 'last_batch_id' => $other, 'times_generated' => 4 ) );
		$this->put( 'zl_lead_history', array( 'freshbooks_client_id' => '222', 'email' => 'y@example.com', 'last_generated_at' => self::ago( 86400 * 5 ), 'last_batch_id' => $other ) );

		$b    = $this->search( array( 'product_filter' => 'Widgets', 'premise' => '' ) );
		$ids  = array(
			'plain'    => $this->lead( $b, array( 'freshbooks_client_id' => '111', 'email' => 'new@example.com' ) ),
			'worked'   => $this->lead( $b, array( 'contact_status' => 'contacted', 'assigned_user_id' => $third ) ),
			'in_group' => $this->lead( $b, array( 'email' => 'riley@example.com' ) ),
			'recent'   => $this->lead( $b, array( 'freshbooks_client_id' => '222' ) ),
			'in_crm'   => $this->lead( $b, array( 'nutshell_lead_id' => '9001' ) ),
			'left'     => $this->lead( $b ),
		);
		$pick = array_values( array_diff_key( $ids, array( 'left' => 1 ) ) );
		$r    = ZL_Lead_Groups::file( $b, $pick, "Widgets \u{00B7} Springfield", $owner, $boss );
		$this->assertArrayNotHasKey( 'error', $r );
		$this->assertSame( array( 3, 1, 2, 'queued' ), array( $r['filed'], $r['dropped'], $r['already'], $r['crm'] ) );
		$state = function ( string $k ) use ( $ids ) { $l = $this->lead_row( $ids[ $k ] ); return array( (int) $l['assigned_user_id'], $l['contact_status'], $l['ns_state'] ); };
		$this->assertSame( array( $owner, 'pending', 'queued' ), $state( 'plain' ) );
		$this->assertSame( array( $third, 'contacted', 'queued' ), $state( 'worked' ), 'work already done keeps its person' );
		$this->assertSame( array( 0, 'dropped', '' ), $state( 'in_group' ), 'the address is in another open group, written another way' );
		$this->assertSame( array( 0, 'dropped', '' ), $state( 'recent' ) );
		$this->assertSame( array( $owner, 'pending', '' ), $state( 'in_crm' ), 'it is in the CRM: not queued again' );
		$this->assertSame( array( 0, 'dropped', '' ), $state( 'left' ) );
		$this->assertSame( '5', $this->value( 'SELECT times_generated FROM ' . self::t( 'zl_lead_history' ) . ' WHERE freshbooks_client_id = %s', '111' ), 'one row per customer, counted up' );
		$this->assertSame( 'new@example.com', $this->value( 'SELECT email FROM ' . self::t( 'zl_lead_history' ) . ' WHERE freshbooks_client_id = %s', '111' ) );
		$this->assertSame( '7', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zl_lead_events' ) . ' WHERE batch_id = %d', $b ), 'one line for the group and one for each lead' );

		$again = ZL_Lead_Groups::file( $b, $pick, 'Other', $owner, $boss );
		$this->assertArrayHasKey( 'error', $again );
		$this->assertSame( "Widgets \u{00B7} Springfield", ZL_Lead_Groups::batch( $b )['premise'] );

		$g = ZL_Lead_Groups::get_group( $b, $owner );
		$this->assertSame( array( 3, 2, 1, 0, 2, 2, 0, 0 ), array_map( 'intval', array( $g['total'], $g['open_n'], $g['contacted_n'], $g['skipped_n'], $g['mine_n'], $g['mine_open'], $g['mine_contacted'], $g['mine_skipped'] ) ) );
		$this->assertSame( array( 'total' => 3, 'open' => 2, 'contacted' => 1, 'skipped' => 0 ), ZL_Lead_Groups::counts( $b ) );
		$last = ZL_Lead_Groups::last_events( $b, array_values( $ids ) );
		$this->assertCount( 6, $last );
		$this->assertSame( array( 'assigned', 'note', 'dropped' ), array( $last[ $ids['plain'] ]['kind'], $last[ $ids['worked'] ]['kind'], $last[ $ids['left'] ]['kind'] ) );
	}

	/** When one statement of the filing is refused, nothing of it stays. */
	public function test_a_filing_that_fails_leaves_nothing(): void {
		$boss = $this->person( 'Alex Reed', 'administrator' );
		$b    = $this->search();
		$id   = $this->lead( $b, array( 'freshbooks_client_id' => '111' ) );
		$gone = function ( $sql ) { return false !== strpos( $sql, 'INSERT INTO ' . self::t( 'zl_lead_events' ) ) ? 'SELECT nothing_here FROM ' . self::t( 'zl_lead_events' ) : $sql; };
		$this->means_fault( '/nothing_here/' );
		add_filter( 'query', $gone );
		$r = ZL_Lead_Groups::file( $b, array( $id ), 'Widgets', $boss, $boss );
		remove_filter( 'query', $gone );
		$this->assertArrayHasKey( 'error', $r );
		$this->assertNull( ZL_Lead_Groups::batch( $b )['filed_at'] );
		$this->assertSame( array( null, '' ), array( $this->lead_row( $id )['assigned_user_id'], $this->lead_row( $id )['ns_state'] ) );
		$this->assertSame( '0', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zl_lead_history' ) ) );
		$this->assertArrayNotHasKey( 'error', ZL_Lead_Groups::file( $b, array( $id ), 'Widgets', $boss, $boss ), 'the next try goes through' );
	}

	/* ── Counts ─────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_groups_in_order_with_their_counts(): void {
		$old    = $this->search( array( 'filed_at' => self::ago( 9000 ), 'premise' => 'old' ) );
		$new    = $this->search( array( 'filed_at' => self::ago( 100 ), 'premise' => 'new' ) );
		$closed = $this->search( array( 'filed_at' => self::ago( 50 ), 'closed_at' => self::ago( 10 ), 'premise' => 'closed' ) );
		$this->search( array( 'premise' => 'not filed' ) );
		$a = $this->lead( $new, array( 'assigned_user_id' => 5, 'callback_on' => '2026-03-04' ) );
		$c = $this->lead( $new, array( 'assigned_user_id' => 6, 'contact_status' => 'contacted', 'callback_on' => '2026-03-03' ) );
		$d = $this->lead( $new, array( 'assigned_user_id' => 5, 'contact_status' => 'dropped', 'callback_on' => '2026-04-01' ) );
		$rows = ZL_Lead_Groups::query_groups( '1 = 1', array(), 5, 20 );
		$this->assertSame( array( 'new', 'old', 'closed' ), array_column( $rows, 'premise' ), 'open before closed, newest first' );
		$this->assertSame( array( '2', '0', '0' ), array_map( 'strval', array_column( $rows, 'total' ) ), 'a group without leads is there with none' );
		$this->assertCount( 1, ZL_Lead_Groups::query_groups( '1 = 1', array(), 5, 1 ) );

		$batch = ZL_Lead_Groups::batch( $new );
		foreach ( array( array( $a, 'emailed', '' ), array( $a, 'emailed', '' ), array( $a, 'called', 'talked' ), array( $c, 'called', 'no_answer' ), array( $c, 'called', 'talked' ), array( $d, 'called', 'talked' ) ) as $e ) {
			$this->assertGreaterThan( 0, ZL_Lead_Groups::record( $e[0], $new, 5, $e[1], 'said', null, $batch, $e[2] ) );
		}
		$how = ZL_Lead_Groups::how_it_went( array( $new, $old ), 5 );
		$this->assertSame( array( 1, 3, 2, 1, 1 ), array( $how[ $new ]['all']['emailed'], $how[ $new ]['all']['calls'], $how[ $new ]['all']['talked'], $how[ $new ]['all']['no_answer'], $how[ $new ]['all']['callbacks'] ), 'two e-mails to one lead are one lead; a dropped lead counts nowhere' );
		$this->assertSame( array( 1, 1, 1, 0, 1 ), array( $how[ $new ]['mine']['emailed'], $how[ $new ]['mine']['calls'], $how[ $new ]['mine']['talked'], $how[ $new ]['mine']['no_answer'], $how[ $new ]['mine']['callbacks'] ) );
		$this->assertSame( 0, $how[ $old ]['all']['calls'] );
		$touched = ZL_Lead_Groups::touched( $new );
		sort( $touched );
		$this->assertSame( array( $a, $c, $d ), $touched );
	}

	public function test_a_group_closes_and_opens(): void {
		global $wpdb;
		$b  = $this->search( array( 'filed_at' => self::ago( 100 ) ) );
		$id = $this->lead( $b );
		$this->assertSame( '', ZL_Lead_Groups::sync_closed( $b, false ) );
		$wpdb->update( self::t( 'zl_leads' ), array( 'contact_status' => 'skipped' ), array( 'id' => $id ) );
		$this->assertSame( 'closed', ZL_Lead_Groups::sync_closed( $b, false ) );
		$this->assertSame( '', ZL_Lead_Groups::sync_closed( $b, false ) );
		$wpdb->update( self::t( 'zl_leads' ), array( 'contact_status' => 'pending' ), array( 'id' => $id ) );
		$this->assertSame( 'reopened', ZL_Lead_Groups::sync_closed( $b, true ) );
	}

	/** What nobody took on is not work: a search a person ran and did not file, a test of a Privacy View account, a dropped lead. */
	public function test_which_leads_are_work(): void {
		global $wpdb;
		$mine = $this->search( array( 'created_by' => 5 ) );
		$test = $this->search( array( 'pv_test' => 30, 'is_test' => 1, 'filed_at' => self::ago( 5 ) ) );
		$real = $this->search( array( 'created_by' => 5, 'filed_at' => self::ago( 5 ) ) );
		$this->lead( $mine );
		$this->lead( $test, array( 'assigned_user_id' => 30 ) );
		$this->lead( $real, array( 'contact_status' => 'dropped' ) );
		$want = array( $this->lead( $mine, array( 'assigned_user_id' => 5 ) ), $this->lead( $real ), $this->lead( $this->search() ) );
		$this->assertSame( $want, array_map( 'intval', $wpdb->get_col( 'SELECT l.id FROM ' . self::t( 'zl_leads' ) . ' l WHERE 1 = 1' . ZL_Lead_Groups::work_sql( 'l' ) . ' ORDER BY l.id' ) ) );
	}

	/* ── The CRM's queue ────────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_lead_is_claimed_once(): void {
		$open  = $this->search();
		$filed = $this->search( array( 'filed_at' => self::ago( 5 ) ) );
		$a     = $this->lead( $open );
		$this->assertSame( 'ok', ZL_Lead_Groups::claim_unfiled( $a, $open ) );
		$this->assertSame( 'taken', ZL_Lead_Groups::claim_unfiled( $a, $open ), 'the second press' );
		ZL_Lead_Groups::release_claim( $a, $open, (object) array( 'last_create' => array( 'new_lead_attempted' => false ) ) );
		$this->assertSame( '', $this->lead_row( $a )['ns_state'], 'the CRM was never asked: it can be tried again' );
		$this->assertSame( 'filed', ZL_Lead_Groups::claim_unfiled( $this->lead( $filed ), $filed ) );
		$this->assertSame( 'ok', ZL_Lead_Groups::claim_unfiled( $a, $open ) );
		ZL_Lead_Groups::release_claim( $a, $open );
		$this->assertSame( 'failed', $this->lead_row( $a )['ns_state'], 'it may be there already' );
		$this->assertSame( 'failed', ZL_Lead_Groups::claim_by_hand( $a ) );
		$this->assertNull( ZL_Lead_Groups::claim_by_hand( $a ) );
		ZL_Lead_Groups::claim_done( $a, '9001' );
		$this->assertSame( array( '9001', 'done', 'Lead Created' ), array( $this->lead_row( $a )['nutshell_lead_id'], $this->lead_row( $a )['ns_state'], $this->lead_row( $a )['status'] ) );
		$this->assertNull( ZL_Lead_Groups::claim_by_hand( $a ), 'it is in the CRM' );
	}

	/** Without a CRM the queue settles what a request that died left behind, and gives a claimed lead back. */
	public function test_the_queue_settles_what_was_left(): void {
		$g     = 'ZL_Lead_Groups';
		$b     = $this->search( array( 'filed_at' => self::ago( 86400 ) ) );
		$stale = $this->lead( $b, array( 'ns_state' => 'creating', 'email' => 'Alex@Example.com' ) );
		$ready = $this->lead( $b, array( 'ns_state' => 'queued', 'email' => 'jordan@example.com' ) );
		$waits = $this->lead( $b, array( 'ns_state' => 'queued', 'ns_retry_at' => self::ago( -600 ) ) );
		$event = ZL_Lead_Groups::record( $stale, $b, 5, 'contacted', 'said', 'queued' );
		$lost  = ZL_Lead_Groups::record( $ready, $b, 5, 'contacted', 'said', 'queued' );
		$this->assertTrue( self::call( $g, 'set_event_state', $lost, 'posting', 'queued' ) );
		$this->assertFalse( self::call( $g, 'set_event_state', $lost, 'posting', 'queued' ) );
		$r = ZL_Lead_Groups::drain_now( 5 );
		$this->assertSame( array( 1, 0, 0 ), array( $r['stale'], $r['created'], $r['failed'] ) );
		$this->assertSame( array( 'failed', 'queued', 'queued' ), array( $this->lead_row( $stale )['ns_state'], $this->lead_row( $ready )['ns_state'], $this->lead_row( $waits )['ns_state'] ) );
		$state = function ( int $id ) { return $this->value( 'SELECT ns_state FROM ' . self::t( 'zl_lead_events' ) . ' WHERE id = %d', $id ); };
		$this->assertSame( array( 'skip', 'queued' ), array( $state( $event ), $state( $lost ) ) );

		$this->assertSame( 'retry', self::call( $g, 'create_failed', $this->lead_row( $ready ), array( 'new_lead_attempted' => false ) ) );
		$this->assertSame( array( 'queued', '1', self::ago( -300 ) ), array( $this->lead_row( $ready )['ns_state'], $this->lead_row( $ready )['ns_attempts'], $this->lead_row( $ready )['ns_retry_at'] ) );
		$this->assertSame( 'uncertain', self::call( $g, 'create_failed', $this->lead_row( $ready ), null ) );
		$this->assertSame( 'failed', $this->lead_row( $ready )['ns_state'] );

		$twin = $this->lead( $this->search( array( 'filed_at' => self::ago( 5 ) ) ), array( 'email' => 'riley@example.com' ) );
		$this->assertSame( 0, self::call( $g, 'made_elsewhere', $this->lead_row( $twin ) ) );
		$this->lead( $b, array( 'ns_state' => 'done', 'email' => 'Riley@example.com' ) );
		$this->assertSame( $b, self::call( $g, 'made_elsewhere', $this->lead_row( $twin ) ) );
	}

	public function test_the_write_back_queue(): void {
		$w   = 'ZL_Nutshell_Writeback';
		$job = function ( array $more ) { return $more + array( 'local_lead_id' => 7, 'nutshell_lead_id' => 0, 'channel' => 'phone', 'note' => "said \u{1F4DE}", 'occurred_at' => '2026-03-04 10:00:00' ); };
		$all = function ( string $where ) { return (int) $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zl_ns_writeback_queue' ) . ' WHERE ' . $where ); };
		self::call( $w, 'enqueue', $job( array() ), 'no lead yet' );
		self::call( $w, 'enqueue', $job( array() ), 'no lead yet' );
		$this->assertSame( 1, $all( '1 = 1' ), 'the same contact once' );
		$note = $job( array( 'type' => 'note', 'event_id' => 12, 'text' => 'a line' ) );
		$this->assertFalse( ZL_Nutshell_Writeback::event_job_exists( 12 ) );
		self::call( $w, 'remember_done', $note );
		$this->assertTrue( ZL_Nutshell_Writeback::event_job_exists( 12 ) );
		self::call( $w, 'enqueue', $note, 'again' );
		$this->assertSame( 2, $all( '1 = 1' ), 'an event that was posted is not queued again' );
		self::call( $w, 'enqueue', $job( array( 'type' => 'note', 'event_id' => 13, 'text' => 'a line' ) ), 'later' );
		$this->assertSame( 1, ZL_Nutshell_Writeback::cancel_contact_jobs( 7 ), 'the contact, not the note' );
		$this->assertSame( 1, $all( "status = 'pending'" ) );
		$this->assertSame( 0, ZL_Nutshell_Writeback::prune_done( 7 ) );
		$GLOBALS['wpdb']->query( 'UPDATE ' . self::t( 'zl_ns_writeback_queue' ) . " SET updated_at = '2020-01-01 00:00:00'" );
		$this->assertSame( 2, ZL_Nutshell_Writeback::prune_done( 7 ), 'what is owed stays' );
		$this->assertSame( 1, $all( "status = 'pending'" ) );
	}

	/* ── E-mails to leads ───────────────────────────────────────────────────────────────────────────────────── */

	public function test_an_email_to_a_lead_goes_once(): void {
		global $wpdb;
		$e    = 'ZL_Lead_Email';
		$b    = $this->search();
		$one  = $this->lead( $b, array( 'last_name' => 'Reed' ) );
		$two  = $this->lead( $b );
		$mail = function ( int $lead, string $state, array $more = array() ) use ( $b ) {
			return $this->put( 'zl_lead_emails', $more + array( 'lead_id' => $lead, 'batch_id' => $b, 'user_id' => 5, 'state' => $state, 'subject' => 'Hello', 'body' => "two \"lines\"\n\u{1F4E8}", 'model' => 'a-model', 'created_at' => self::ago( 60 ) ) );
		};
		$row = function ( int $id ) use ( $wpdb ) { return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'zl_lead_emails' ) . ' WHERE id = %d', $id ), ARRAY_A ); };
		$a   = $mail( $one, 'draft' );
		$c   = $mail( $one, 'draft' );
		$d   = $mail( $two, 'draft' );
		$this->assertSame( array( 3, 2 ), array( self::call( $e, 'drafts_today', 5 ), self::call( $e, 'drafts_today', 5, $c ) ) );
		$this->assertTrue( self::call( $e, 'claim', $a, 'alex@example.com' ) );
		$this->assertFalse( self::call( $e, 'claim', $a, 'alex@example.com' ), 'the second press' );
		$this->assertArrayHasKey( 'message', self::call( $e, 'block', $two, 'alex@example.com', $d, 5, -1 ), 'the same address, on its way for another lead' );
		$this->assertNull( self::call( $e, 'block', $two, 'sam@example.com', $d, 5, -1 ) );
		self::call( $e, 'release', $a );
		$this->assertSame( array( 'draft', null ), array( $row( $a )['state'], $row( $a )['sent_at'] ), 'the time goes with the claim' );
		$this->assertTrue( self::call( $e, 'claim', $a, 'alex@example.com' ) );
		self::call( $e, 'close_others', $one, $a );
		$this->assertSame( array( 'sending', 'failed', 'draft' ), array( $row( $a )['state'], $row( $c )['state'], $row( $d )['state'] ) );
		$lead = array( 'id' => $two, 'batch_id' => $b );
		$this->assertSame( array( $one ), array_map( 'intval', array_column( self::call( $e, 'others', $lead, false ), 'lead_id' ) ) );
		$this->assertSame( array( $two, $one ), array_map( 'intval', array_column( self::call( $e, 'others', $lead, true ), 'lead_id' ) ), 'its own first' );
		$this->assertSame( array( $one ), ZL_Lead_Email::touched_leads( $b ) );
		$plain = $mail( $two, 'logged', array( 'model' => ZL_Lead_Email::TEMPLATE ) );
		ZL_Lead_Email::on_batch_deleted( $b );
		$this->assertSame( array( 'unsure', 'failed', '', '' ), array( $row( $a )['state'], $row( $d )['state'], $row( $a )['subject'], $row( $a )['model'] ) );
		$this->assertSame( array( 'logged', ZL_Lead_Email::TEMPLATE ), array( $row( $plain )['state'], $row( $plain )['model'] ) );
		self::call( $e, 'release', $a );
		$this->assertSame( array( 'failed', self::ago( 0 ) ), array( $row( $a )['state'], $row( $a )['sent_at'] ), 'its search is gone: closed, with its time' );
	}

	public function test_addresses_that_want_no_email(): void {
		global $wpdb;
		$this->put( 'zl_no_email', array( 'addr' => 'alex@example.com', 'added_at' => self::ago( 5 ), 'added_by' => 5 ) );
		$this->assertSame( 0, (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::t( 'zl_no_email' ) . ' (addr, added_at, added_by) VALUES (%s, %s, %d)', 'alex@example.com', self::ago( 0 ), 6 ) ), 'once only' );
		$this->assertSame( 'listed', ZL_No_Email::why_not( 'alex@example.com', false ) );
		$b    = $this->search();
		$this->lead( $b, array( 'email' => ' Alex@Example.com ' ) );
		$want = $this->lead( $b, array( 'email' => 'jordan@example.com' ) );
		$this->assertSame( array( (string) $want ), $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'zl_leads' ) . ' l WHERE batch_id = %d', $b ) . ZL_No_Email::sql_not_listed( 'l' ) ) );
	}

	/* ── A Privacy View account's searches ──────────────────────────────────────────────────────────────────── */

	public function test_the_days_searches(): void {
		$two = function () { return 2; };
		add_filter( 'zl_pv_max_per_day', $two );
		add_option( ZL_Privacy_View::SLOT . '30_20200101_1', '1', '', false );
		add_option( ZL_Privacy_View::SLOT . '301_20200101_1', '1', '', false );
		$this->assertSame( array( true, true, false ), array( ZL_Privacy_View::take_slot( 30 ), ZL_Privacy_View::take_slot( 30 ), ZL_Privacy_View::take_slot( 30 ) ) );
		remove_filter( 'zl_pv_max_per_day', $two );
		$left = 'SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->options . ' WHERE option_name = %s';
		$this->assertSame( array( '0', '1' ), array( $this->value( $left, ZL_Privacy_View::SLOT . '30_20200101_1' ), $this->value( $left, ZL_Privacy_View::SLOT . '301_20200101_1' ) ), 'yesterday\'s go, and only this account\'s' );
		$own  = $this->search( array( 'is_test' => 1, 'pv_test' => 30 ) );
		$real = $this->search();
		$this->assertSame( array( $own ), self::call( 'ZL_Privacy_View', 'own_ids', array( $own, $real ), 30 ) );
		$a = $this->lead( $own );
		$this->assertTrue( self::call( 'ZL_Privacy_View', 'leads_own', array( $a ), 30 ) );
		$this->assertFalse( self::call( 'ZL_Privacy_View', 'leads_own', array( $a, $this->lead( $real ) ), 30 ) );
	}

	/** A search nothing was heard from is closed out and its person may start the next; everybody else's lock stays. */
	public function test_a_stuck_search_frees_its_own_lock_only(): void {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - 7200 );
		$now = gmdate( 'Y-m-d H:i:s' );
		$ids = array();
		foreach ( array( array( 51, $old ), array( 52, $now ), array( 53, $old ) ) as $r ) {
			$wpdb->insert( self::t( 'zl_batches' ), array( 'batch_tag' => 'Search', 'status' => 'running', 'created_by' => $r[0], 'created_at' => $r[1], 'updated_at' => $r[1] ) );
			$ids[] = (int) $wpdb->insert_id;
		}
		set_transient( 'zl_batch_lock_51', $ids[0], HOUR_IN_SECONDS );
		set_transient( 'zl_batch_lock_52', $ids[1], HOUR_IN_SECONDS );
		set_transient( 'zl_batch_lock_53', 999999, HOUR_IN_SECONDS ); // a newer search of the same person holds it
		ZL_Lead_Interaction::get_instance()->cleanup_stale_batches();
		$this->assertSame( array( 'failed', 'running', 'failed' ), $wpdb->get_col( 'SELECT status FROM ' . self::t( 'zl_batches' ) . ' WHERE id IN (' . implode( ',', $ids ) . ') ORDER BY id' ) );
		$this->assertFalse( get_transient( 'zl_batch_lock_51' ) );
		$this->assertSame( $ids[1], (int) get_transient( 'zl_batch_lock_52' ), 'a search that runs keeps its lock' );
		$this->assertSame( 999999, (int) get_transient( 'zl_batch_lock_53' ) );
	}
}
