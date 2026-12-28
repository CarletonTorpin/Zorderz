<?php
/**
 * The statements about test Projects (those of an account in Privacy View, which only it and its administrator know of),
 * test visits, and the question whether the work at a house is finished.
 *
 * @package Zorderz\Tests
 */

final class StatementsTestProjectsTest extends ZDZ_Database_Case {

	const HERE = '12 Example Street, Springfield';
	const LAT  = 40.0001;
	const LNG  = -100.0001;

	/** @var int the account in Privacy View, its administrator, and another one */
	private $account, $partner, $other;

	public function set_up() {
		parent::set_up();
		$this->account = $this->person( 'Riley Park' );
		$this->partner = $this->person( 'Jordan Hill', 'administrator' );
		$this->other   = $this->person( 'Sam Reed', 'administrator' );
		update_user_meta( $this->account, ZDZ_Privacy_View::META, '1' );
		update_option( ZDZ_Privacy_View::DM_OPTION, $this->partner, false );
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		self::forget();
	}

	public function tear_down() {
		ZJOB_Ask_Finished::$now = null;
		parent::tear_down();
		self::forget();
	}

	private static function forget(): void {
		foreach ( array( 'ZJOB_Project_PV_Test', 'ZJOB_Project_Locate', 'ZJOB_Photo_Places', 'ZJOB_Media' ) as $class ) {
			$class::flush_memo();
		}
		ZEST_Privacy_View::cols_changed();
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $ago );
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => self::utc( 86400 ), 'customer_name' => 'Alex Reed', 'created_by' => 5 ) );
	}

	/** A test estimate of the account, and its Project. */
	private function tested( array $more = array() ): array {
		$id = $this->estimate( $more + array( 'customer_name' => ZDZ_Privacy_View::test_mark(), 'created_by' => $this->account, 'pv_test' => $this->account ) );
		self::forget();
		$pid = Zjob_Project::ensure_for_estimate( $id );
		$this->assertMatchesRegularExpression( '/\A[0-9A-Z]{26}\z/', $pid );
		return array( $id, $pid );
	}

	/** The Projects of a list, of the ones this test made. */
	private static function listed( int $viewer, array $of ): array {
		$got = array_column( Zjob_Project::list_for( $viewer, array( 'reading' => true, 'confirmed' => true ) ), 'id' );
		return array_values( array_intersect( $of, $got ) );
	}

	/* ── Whose they are ──────────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_test_project_is_in_nobody_elses_list(): void {
		$p     = 'ZJOB_Project_PV_Test';
		$plain = $this->estimate();
		$made  = Zjob_Project::ensure_for_estimate( $plain );
		$this->assertSame( array( '', '' ), array( $p::sql( $this->other ), $p::jobs_sql( 0 ) ), 'no test yet: nothing is added to a question' );
		list( $id, $pid ) = $this->tested();
		$this->assertSame( array( (string) $this->account, 'own', (string) $id ), array_values( array_map( 'strval', (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT account_id, how, estimate_id FROM ' . $p::table() . ' WHERE project_id = %s', $pid ), ARRAY_A ) ) ) );
		$this->assertSame( $pid, Zjob_Project::ensure_for_estimate( $id ), 'the same one again' );
		$GLOBALS['wpdb']->query( 'UPDATE ' . Zdz_Flow_DB::work_items() . " SET state = 'active'" );
		$both = array( $made, $pid );
		$this->assertSame( array( $made ), self::listed( $this->other, $both ) );
		$this->assertSame( $both, self::listed( $this->partner, $both ) );

		$jobs = function ( int $e ) { return $this->put( 'zdz_jobs', array( 'customer_name' => 'A test', 'customer_address' => self::HERE, 'status' => 'open', 'estimate_id' => $e, 'created_at' => self::utc(), 'updated_at' => self::utc(), 'created_by' => 5 ) ); };
		$seen = $jobs( $plain );
		$none = $jobs( 0 );
		$mine = $jobs( $id );
		$rows = function ( int $viewer ) use ( $p ) { return array_map( 'intval', $GLOBALS['wpdb']->get_col( 'SELECT id FROM ' . ZJOB_DB::table() . ' WHERE 1 = 1' . $p::jobs_sql( $viewer ) . ' ORDER BY id' ) ); };
		$this->assertSame( array( $seen, $none ), $rows( $this->other ), 'a job of no estimate is still there' );
		$this->assertSame( array( $seen, $none, $mine ), $rows( $this->account ) );
		$this->assertSame( 2, ZJOB_Jobs::test_jobs_summary()['count'] ?? -1, 'the test jobs an administrator may clear' );

		$told = $p::tests_for_keys( array( 'lead' => array( 7 ), 'fb_id' => array( 8 ), 'fb_num' => array( 9 ) ) );
		$this->assertSame( array( array( 7 => 0 ), array( 8 => 0 ), array( 9 => 0 ) ), array_values( $told ) );
		$this->assertSame( array( 0, 1, 1 ), array( $p::export_count( 1, 'zjob_project_tests' ), $p::export_count( 2, 'zdz_work_items' ), $p::export_count( 2, 'zdz_work_item_refs' ) ) );
		$this->assertSame( 2, $p::export_count( 3, 'zdz_jobs' ) );
		$this->assertSame( array( array( 'id' => (string) $seen ) ), $p::export_rows( array( array( 'id' => (string) $seen ), array( 'id' => (string) $mine ) ), 'zdz_jobs' ) );

		$note = function ( string $on ) { return $this->put( 'zdz_notes', array( 'author_id' => 5, 'body' => 'A note', 'share' => 'job', 'anchor_kind' => 'project', 'anchor_id' => $on, 'created_at' => self::utc(), 'updated_at' => self::utc() ) ); };
		foreach ( array( $note( $made ), $note( $pid ) ) as $n ) {
			$this->put( 'zdz_note_done', array( 'note_id' => $n, 'user_id' => 5, 'done_at' => self::utc() ) );
		}
		$p::flush_memo();
		$this->assertSame( array( 1, 1 ), array( $p::export_count( 2, 'zdz_notes' ), $p::export_count( 2, 'zdz_note_done' ) ), 'a note on one, and who ticked it off' );
		$file = ZDZ_Data_Portability::manifest_counts()['tables'];
		$this->assertSame( array( 0, 2, 1, 1, 1 ), array( $file['zjob_project_tests'] ?? 0, $file['zdz_jobs'], $file['zdz_notes'], $file['zdz_note_done'], $file['zest_estimates'] ), 'what the page that offers the file counts' );
	}

	/** What another app asks: by the billing system's number, unless a real estimate carries it too. */
	public function test_which_numbers_are_a_test(): void {
		list( $id, $pid ) = $this->tested( array( 'billing_doc_id' => '2001', 'billing_doc_num' => '1001', 'doc_number' => '1001' ) );
		$this->tested( array( 'billing_doc_num' => '1002' ) );
		$this->estimate( array( 'billing_doc_num' => '1002' ) );
		$this->put( 'zdz_work_item_refs', array( 'work_item_id' => $pid, 'system' => 'crm', 'entity' => 'lead', 'external_id' => '3001' ) );
		$got = ZJOB_Project_PV_Test::tests_for_keys( array( 'lead' => array( 3001, 3002 ), 'fb_id' => array( 2001 ), 'fb_num' => array( 1001, 1002, 1003 ) ) );
		$this->assertSame( array( 3001 => $this->account, 3002 => 0 ), $got['lead'] );
		$this->assertSame( array( 2001 => $this->account ), $got['fb_id'] );
		$this->assertSame( array( 1001 => $this->account, 1002 => 0, 1003 => 0 ), $got['fb_num'] );
	}

	public function test_accepted_ones_are_dealt_with_once(): void {
		$p         = 'ZJOB_Project_PV_Test';
		$id        = $this->estimate( array( 'customer_name' => ZDZ_Privacy_View::test_mark(), 'created_by' => $this->account, 'pv_test' => $this->account ) );
		$removed   = $this->estimate( array( 'customer_name' => ZDZ_Privacy_View::test_mark(), 'created_by' => $this->account, 'pv_test' => $this->account, 'pv_removed_at' => self::utc() ) );
		self::forget();
		$this->assertSame( array( $id ), $p::unminted(), 'not the removed one' );
		$this->assertSame( '', Zjob_Project::ensure_for_estimate( $removed ) );
		$pid = Zjob_Project::ensure_for_estimate( $id );
		$this->assertSame( array(), $p::unminted() );
		$this->assertSame( 0, $p::accept_pass()['found'] );
		$GLOBALS['wpdb']->update( self::t( 'zest_estimates' ), array( 'status' => 'accepted', 'accepted_at' => current_time( 'mysql' ) ), array( 'id' => $id ) );
		$this->assertSame( array( 1, 1 ), array_values( array_slice( $p::accept_pass(), 0, 2 ) ) );
		$this->assertCount( 1, ZJOB_Jobs::jobs_for_estimate( $id ) );
		$this->assertNotNull( $this->value( 'SELECT accept_done_at FROM ' . $p::table() . ' WHERE project_id = %s', $pid ) );
		$this->assertSame( 0, $p::accept_pass()['found'], 'once' );
		$GLOBALS['wpdb']->update( $p::table(), array( 'accept_done_at' => '2026-03-04 10:00:00' ), array( 'project_id' => $pid ) );
		$this->assertNull( self::call( $p, 'accept_one', $id, $pid ), 'another pass that saw it a moment earlier takes nothing' );
		$this->assertSame( '2026-03-04 10:00:00', $this->value( 'SELECT accept_done_at FROM ' . $p::table() . ' WHERE project_id = %s', $pid ) );
	}

	public function test_an_administrator_marks_one(): void {
		$p    = 'ZJOB_Project_PV_Test';
		$pid  = Zjob_Project::ensure_for_estimate( $this->estimate() );
		$next = Zjob_Project::ensure_for_estimate( $this->estimate() );
		foreach ( array( $pid, $next, $pid ) as $one ) { // two without an estimate, and one marked again
			$this->assertTrue( $p::mark( $one, $this->account, $this->other ) );
		}
		$this->assertSame( array( $this->account, $this->account ), array( $p::marked_for( $pid ), $p::marked_for( $next ) ) );
		$this->assertTrue( $p::mark( $pid, 0, $this->other ) );
		$this->assertSame( array( 0, $this->account ), array( $p::marked_for( $pid ), $p::marked_for( $next ) ) );
		$this->assertSame( '', $p::sql( $this->other ), 'it stays in every list it was in' );
	}

	/* ── Visits ──────────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_test_visits_stay_out_of_the_data_file(): void {
		$n     = 0;
		$visit = function ( int $of ) use ( &$n ) {
			return $this->put( 'zsch_appointments', array( 'uid' => 'visit-' . ( ++$n ), 'title' => 'A visit', 'owner_user_id' => 5, 'created_by' => 5, 'start_utc' => '2026-03-04 10:00:00', 'end_utc' => '2026-03-04 11:00:00', 'status' => 'confirmed', 'pv_test' => $of, 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
		};
		$plain = $visit( 0 );
		$test  = $visit( $this->account );
		foreach ( array( $plain, $test, $test ) as $i => $of ) {
			$this->put( 'zsch_participants', array( 'appointment_id' => $of, 'user_id' => 5 + $i ) );
		}
		$this->assertSame( array( 1, 1, 9 ), array( ZSCH_PV_Test::export_count( 2, 'zsch_appointments' ), ZSCH_PV_Test::export_count( 3, 'zsch_participants' ), ZSCH_PV_Test::export_count( 9, 'zest_estimates' ) ) );
		$this->assertSame( array( array( 'id' => (string) $plain ) ), ZSCH_PV_Test::export_rows( array( array( 'id' => (string) $plain ), array( 'id' => (string) $test ) ), 'zsch_appointments' ) );
	}

	/* ── "Service finished?" ─────────────────────────────────────────────────────────────────────────────────── */

	public function test_whether_the_work_is_finished(): void {
		$uid = $this->person( 'Casey Hill' );
		$now = new DateTimeImmutable( 'today 14:00', wp_timezone() );
		ZJOB_Ask_Finished::$now = $now->getTimestamp();
		update_option( ZJOB_Ask_Finished::OPTION, array( 'on' => true, 'minutes' => 30 ), false );
		self::call( 'ZDZ_Geocoder', 'cache_set', self::call( 'ZDZ_Geocoder', 'normalize_string', self::HERE ), array( 'lat' => self::LAT, 'lng' => self::LNG, 'precision' => 'rooftop', 'matched' => self::HERE, 'provider' => 'test' ) );
		$e   = $this->estimate( array( 'status' => 'accepted', 'created_at' => self::utc( 86400 * 9 ) ) );
		$pid = Zjob_Project::ensure_for_estimate( $e );
		$job = $this->put( 'zdz_jobs', array( 'customer_name' => 'Alex Reed', 'customer_address' => self::HERE, 'status' => 'open', 'estimate_id' => $e, 'assigned_user_id' => $uid, 'created_by' => 5, 'created_at' => self::utc( 86400 * 8 ), 'updated_at' => self::utc( 86400 * 8 ) ) );
		ZJOB_Project_Locate::refresh( $pid );
		$shot = function ( int $ago, float $lat = self::LAT ) use ( $uid, $now ) {
			$at = $now->modify( "-{$ago} minutes" )->format( 'Y-m-d H:i:s' );
			return $this->put( 'zdz_user_media', array( 'user_id' => $uid, 'media_type' => 'photo', 'filename' => 'a.jpg', 'file_url' => 'https://example.com/a.jpg', 'source_app' => 'zdz-camera', 'gps_lat' => $lat, 'gps_lng' => self::LNG, 'meta_json' => '{"gps_accuracy":8}', 'created_at' => $at, 'updated_at' => $at, 'captured_at' => $at ) );
		};
		$shot( 60 * 24 * 2 ); // of another day
		$ids = array( $shot( 90 ), $shot( 1 ) );
		$got = ZJOB_Ask_Finished::decide( $uid, $ids );
		$this->assertSame( array( 'shown', $job, $pid ), array( $got['outcome'], $got['line']['job_id'] ?? 0, $got['line']['project_id'] ?? '' ) );
		$done = ZJOB_Ask_Finished::finish( $uid, $job );
		$this->assertTrue( $done['ok'], $done['message'] );
		$row = (array) ZJOB_Jobs::get( $job );
		$this->assertSame( 'pending_close', $row['status'] );
		$this->assertEqualsWithDelta( self::LAT, (float) $row['finish_gps_lat'], 0.000001 );
		$this->assertTrue( ZJOB_Ask_Finished::undo( $uid, $job )['ok'] );
		$row = (array) ZJOB_Jobs::get( $job );
		$this->assertSame( array( 'open', null, null, null ), array( $row['status'], $row['worker_done_at'], $row['finish_gps_lat'], $row['close_deadline'] ) );
		$this->assertFalse( ZJOB_Ask_Finished::undo( $uid, $job )['ok'], 'taken back once' );
	}
}
