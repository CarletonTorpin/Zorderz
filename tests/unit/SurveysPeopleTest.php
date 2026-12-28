<?php
/**
 * Surveys: leaving a customer out with a reason, passing a call note on as a task, a task the site makes by itself, a
 * review recorded by hand, and the lists the widget draws. On a real (SQLite) database, with a CRM and people made up.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/surveys-test-doubles.php';
zsv220_load( array( 'db', 'settings', 'budget', 'owed', 'counts', 'note-reader', 'send-once', 'crm', 'exclusions', 'invite', 'tasks', 'list', 'sync', 'survey-manager', 'dashboard' ) );
require_once __DIR__ . '/support/surveys-lite-db.php';
if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		public $ID           = 0;
		public $roles        = array();
		public $user_email   = '';
		public $display_name = '';
		public $user_login   = '';
	}
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-party.php';

final class SurveysPeopleTest extends TestCase {

	private $db;
	private $crm;
	private $mgr;
	private $bell = array();   // notices: [ type, to, title, message ]
	private $dms  = array();

	protected function setUp(): void {
		$this->db  = zsv_lite_site();
		$this->crm = new ZSV_Lite_CRM();
		$this->mgr = new ZSV_Survey_Manager( new stdClass(), $this->crm );
		$GLOBALS['zdz_test_options'] += array( 'zsv_operator_name' => 'Casey Example' );
		$this->people( array( 1 => array( 'Morgan Admin', 'administrator' ), 2 => array( 'Alex Example', 'zdz_operator' ), 3 => array( 'Jordan Example', 'zdz_sales' ) ) );
		ZSV_Tasks::$bell = function ( $type, $to, $title, $message ) { $this->bell[] = array( $type, $to, $title, $message ); return true; };
		$GLOBALS['zdz_test_filters']['zim_dm_send'] = function ( $r, $from, $to, $body ) { $this->dms[] = array( $from, $to, $body ); return array( 'message_id' => count( $this->dms ) ); };
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['wpdb'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_names'] );
		self::forget();
		ZSV_Tasks::$bell = null;
		ZSV_Budget::close();
	}

	/** The people of the business: id => { name, role }. */
	private function people( array $who ): void {
		$GLOBALS['zdz_test_users'] = $GLOBALS['zdz_test_user_roles'] = $GLOBALS['zdz_test_user_names'] = array();
		foreach ( $who as $id => $p ) {
			$u               = new WP_User();
			$u->ID           = $id;
			$u->display_name = $p[0];
			$u->user_email   = 'person' . $id . '@example.com';
			$u->roles        = array( $p[1] );
			$GLOBALS['zdz_test_users'][]            = $u;
			$GLOBALS['zdz_test_user_roles'][ $id ] = array( $p[1] );
			$GLOBALS['zdz_test_user_names'][ $id ] = $p[0];
		}
		self::forget();
	}

	/** The roster is kept for a request; every test is one of its own. */
	private static function forget(): void {
		$r = new ReflectionProperty( 'ZDZ_Party', 'memo' );
		$r->setAccessible( true );
		$r->setValue( null, array() );
	}

	private function status( int $id ): string { return (string) $this->db->row( $id )['operator_status']; }
	private function screened( string $email ): string { return $this->mgr->screen( array( 'email' => $email, 'amount' => 50, 'first_name' => 'Sam', 'last_name' => 'Example' ) ); }

	/* ── leaving somebody out ───────────────────────────────────────────── */

	public function test_somebody_without_a_follow_up_can_be_left_out_for_good(): void {
		$this->crm->contacts[31] = array( 'email' => 'riley@example.com', 'tags' => array( array( 'name' => 'Newsletter' ) ) );
		$this->assertSame( '', $this->screened( 'riley@example.com' ) );
		$r = $this->mgr->exclude_customer_with_reason( array( 'email' => ' Riley@Example.com ', 'name' => 'Riley Example', 'reason' => 'Asked not to be called', 'permanent' => true, 'actor' => 'Casey Example' ) );
		$this->assertSame( array( true, array( 'local', 'contact', 'tag' ) ), array( $r['ok'], $r['wrote'] ) );
		$this->assertSame( 'Left out of surveys for good. The CRM has a note on the contact. The contact has the do-not-survey tag.', $r['message'] );
		$this->assertSame( 'do_not_survey', $this->screened( 'riley@example.com' ) );
		$this->assertSame( array( 'Newsletter', 'Do Not Survey' ), $this->crm->contacts[31]['tags'], 'beside the tags it had' );
		$this->assertStringContainsString( "[Surveys] Excluded from survey\nReason: Asked not to be called\nScope: for good\n", $this->crm->notes['Contacts:31'][0] );
		$this->db->query( "UPDATE wp_zdz_survey_exclusions SET created_at = '2019-01-01 10:00:00'" );
		$this->assertSame( 'do_not_survey', $this->screened( 'riley@example.com' ), 'however long ago' );
	}

	public function test_for_this_job_only_ends_with_the_time_between_two_surveys(): void {
		$old = gmdate( 'Y-m-d H:i:s', time() - 400 * 86400 );
		$id  = $this->db->follow_up( array( 'email' => 'riley@example.com', 'crm_lead_id' => '7' ) );
		$this->crm->leads[7] = array( 'status' => 0 );
		$r = $this->mgr->exclude_customer_with_reason( array( 'wp_lead_id' => $id, 'reason' => 'Handled by phone', 'permanent' => false ) );
		$this->assertSame( array( 'local', 'lead' ), $r['wrote'] );
		$this->assertStringStartsWith( 'Left out for this job. The CRM has a note on the lead.', $r['message'] );
		$this->assertSame( 'excluded', $this->status( $id ) );
		$this->assertSame( 'do_not_survey', $this->screened( 'riley@example.com' ) );
		$this->db->query( "UPDATE wp_zdz_survey_exclusions SET created_at = '$old'" );
		$this->assertSame( 'recently_surveyed', $this->screened( 'riley@example.com' ), 'their follow-up is still recent' );
		$this->db->query( "UPDATE wp_zdz_survey_leads SET created_at = '$old'" );
		$this->assertSame( '', $this->screened( 'riley@example.com' ), 'a later job may bring them back' );
		$this->assertSame( 'excluded', $this->status( $id ), 'the old follow-up stays as it is' );
	}

	public function test_an_exclusion_from_before_the_list_holds_for_good(): void {
		$old = gmdate( 'Y-m-d H:i:s', time() - 900 * 86400 );
		$this->db->follow_up( array( 'email' => 'riley@example.com', 'operator_status' => 'excluded', 'created_at' => $old ) );
		$this->assertSame( 'recently_surveyed', $this->screened( 'riley@example.com' ) );
		$this->mgr->exclude_customer_with_reason( array( 'email' => 'riley@example.com', 'reason' => 'Again', 'permanent' => false ) );
		$this->db->query( "UPDATE wp_zdz_survey_exclusions SET created_at = '$old'" );
		$this->assertSame( 'do_not_survey', $this->screened( 'riley@example.com' ), '"this job only" said later does not shorten it' );
	}

	public function test_the_answer_is_true(): void {
		$no = $this->mgr->exclude_customer_with_reason( array( 'email' => 'riley@example.com', 'reason' => ' ' ) );
		$this->assertSame( array( false, 'Nothing was recorded: a reason is required.' ), array( $no['ok'], $no['message'] ) );
		$no = $this->mgr->exclude_customer_with_reason( array( 'name' => 'Riley Example', 'reason' => 'Asked' ) );
		$this->assertFalse( $no['ok'], 'a name nobody on the list has' );
		$this->db->follow_up( array( 'first_name' => 'Riley', 'email' => 'one@example.com' ) );
		$this->db->follow_up( array( 'first_name' => 'Riley', 'email' => 'two@example.com' ) );
		$this->assertFalse( $this->mgr->exclude_customer_with_reason( array( 'name' => 'riley example', 'reason' => 'Asked' ) )['ok'], 'two customers of one name' );
		$id = $this->db->follow_up( array( 'first_name' => 'Drew', 'email' => 'quinn@example.com' ) );
		$this->assertTrue( $this->mgr->exclude_customer_with_reason( array( 'name' => 'Drew  Example', 'reason' => 'Asked' ) )['ok'] );
		$this->assertSame( 'excluded', $this->status( $id ) );
		$this->crm->silent = true;
		$r = $this->mgr->exclude_customer_with_reason( array( 'email' => 'blake@example.com', 'reason' => 'Asked', 'permanent' => true ) );
		$this->assertTrue( $r['ok'], 'the CRM does not answer: they are left out all the same' );
		$this->assertStringContainsString( 'The CRM has no note of it', $r['message'] );
		$this->db->broken = array( 'INSERT INTO wp_zdz_survey_exclusions' );
		$r = $this->mgr->exclude_customer_with_reason( array( 'email' => 'robin@example.com', 'reason' => 'Asked' ) );
		$this->assertSame( array( false, 'It could not be saved, so this customer is not left out yet. Try again.' ), array( $r['ok'], $r['message'] ) );
		$this->db->broken = array( 'FROM wp_zdz_survey_exclusions' );
		$this->assertSame( 'do_not_survey', $this->screened( 'anybody@example.com' ), 'the list cannot be read: nobody is surveyed on a guess' );
	}

	public function test_somebody_left_out_gets_no_email_on_any_follow_up(): void {
		$GLOBALS['zdz_test_options']['zsv_review_url_custom'] = 'https://reviews.example.com/page';
		$row = array( 'id' => 1, 'email' => 'riley@example.com', 'operator_status' => 'satisfied' );
		$this->assertSame( '', $this->mgr->invite_hold( $row ) );
		ZSV_Exclusions::add( 'riley@example.com', 'Riley Example', 'Asked', true, 0, 0 );
		$this->assertSame( 'status_holds_excluded', $this->mgr->invite_hold( $row ) );
	}

	/* ── a note passed on ───────────────────────────────────────────────── */

	private function forward( int $lead, int $to, bool $task = true, string $press = 'press-0001', string $text = 'She has a question about the lock.' ): array {
		return ZSV_Tasks::forward( $lead, 1, $to, $text, false, $task, $press );
	}

	public function test_a_note_goes_to_a_teammate_once_per_press(): void {
		$this->assertSame( array( 'Alex Example', 'Jordan Example', 'Morgan Admin' ), array_column( ZSV_Tasks::team(), 'name' ) );
		$to = 2;
		$id = $this->db->follow_up( array( 'first_name' => 'Riley', 'last_name' => 'Example', 'city' => 'Springfield' ) );
		$a  = $this->forward( $id, $to );
		$this->assertArrayNotHasKey( 'error', $a );
		$this->assertSame( $a['id'], $this->forward( $id, $to )['id'], 'the same press again: the same row' );
		$this->assertNotSame( $a['id'], $this->forward( $id, $to, false, 'press-0002' )['id'] );
		$list = ZSV_Tasks::for_lead( $id, $to );
		$this->assertSame( array( false, true ), array_column( $list, 'task' ), 'the newest first' );
		$this->assertSame( array( true, true ), array( $list[1]['open'], $list[1]['mine'] ) );
		$this->assertCount( 2, $this->dms, 'told once for each' );
		$this->assertSame( array( array( 'survey_task_assigned', 2, 'A survey task for you' ), array( 'survey_note_forwarded', 2, 'A survey note for you' ) ), array_map( static function ( $b ) { return array_slice( $b, 0, 3 ); }, $this->bell ), 'the title names nobody' );
		$this->assertSame( array( 1, 2, 'Survey task about Riley Example (Springfield): "She has a question about the lock." Mark it complete in Surveys when it is done.' ), $this->dms[0] );
		$this->forward( $id, 3, true, 'press-0004' );
		$this->assertStringEndsWith( 'Answer here when it is done.', $this->dms[2][2], 'Surveys is not theirs to open' );
	}

	public function test_a_task_goes_to_the_salesperson_by_letters_then_name_then_the_person_in_charge(): void {
		$this->assertSame( 3, ZSV_Tasks::whose( 'je', '' ) );
		$this->assertSame( 2, ZSV_Tasks::whose( '', 'alex example' ) );
		$this->assertSame( 1, ZSV_Tasks::whose( 'zz', 'Nobody' ), 'the first administrator' );
		$GLOBALS['zdz_test_options']['zsv_task_fallback_user_id'] = 2;
		$this->assertSame( 2, ZSV_Tasks::whose( '', '' ), 'the person the settings name' );
		$this->people( array( 1 => array( 'Morgan Admin', 'administrator' ), 4 => array( 'Alex Example', 'zdz_sales' ), 5 => array( 'Avery Example', 'zdz_sales' ) ) );
		$this->assertSame( 1, ZSV_Tasks::whose( 'AE', '' ), 'two people with the same letters: neither of them' );
	}

	public function test_what_cannot_be_passed_on(): void {
		$id = $this->db->follow_up();
		$this->assertArrayHasKey( 'error', $this->forward( $id, 0 ) );
		$this->assertArrayHasKey( 'error', $this->forward( $id, 999999 ), 'nobody on the roster' );
		$this->assertArrayHasKey( 'error', $this->forward( 77, 2 ), 'no such customer' );
		$this->assertArrayHasKey( 'error', $this->forward( $id, 2, true, 'press-0003', '   ' ) );
		$this->assertSame( array(), ZSV_Tasks::for_lead( $id, 1 ) );
		$this->assertSame( array(), $this->dms, 'nobody is told of what was not saved' );
	}

	private function task( int $lead, int $from, int $to ): int {
		$this->db->insert( 'wp_zdz_survey_forwards', array( 'lead_id' => $lead, 'sender_id' => $from, 'recipient_id' => $to, 'message_text' => 'Call them', 'is_task' => 1, 'task_status' => 'open', 'press' => "t$lead-$from-$to", 'created_at' => '2026-03-01 10:00:00' ) );
		return $this->db->insert_id;
	}

	public function test_a_task_ends_once_and_by_the_right_person(): void {
		$id   = $this->task( $this->db->follow_up(), 0, 5001 );
		$this->assertArrayHasKey( 'error', ZSV_Tasks::complete( $id, 5002, '' ), 'somebody else\'s' );
		$this->assertCount( 1, ZSV_Tasks::mine( 5001 ) );
		$done = ZSV_Tasks::complete( $id, 5001, 'Called, all settled' );
		$this->assertArrayNotHasKey( 'error', $done );
		$this->assertSame( array( 'error' => 'That task was already marked complete.' ), ZSV_Tasks::complete( $id, 5001, 'Again' ) );
		$row = ZSV_Tasks::for_lead( 1, 5001 )[0];
		$this->assertSame( array( false, 'Called, all settled' ), array( $row['open'], $row['note'] ) );
		$this->assertSame( array(), ZSV_Tasks::mine( 5001 ) );
		$this->assertArrayHasKey( 'error', ZSV_Tasks::complete( 999, 5001, '' ) );
	}

	/* ── a task the site makes by itself ────────────────────────────────── */

	private function sync_with( int $lead, string $note ): void {
		$this->crm->leads[ $lead ] = array( 'status' => 0 );
		$this->crm->calls[ $lead ] = array( array( 'logNote' => array( 'user' => array( 'name' => 'Casey Example' ), 'note' => $note ) ) );
		ZSV_Sync::step( $this->mgr, 0 );
	}

	public function test_a_note_that_tells_of_a_problem_makes_one_task(): void {
		$GLOBALS['zdz_test_options']['zsv_task_fallback_user_id'] = 1;
		$id = $this->db->follow_up( array( 'crm_lead_id' => '7', 'operator_status' => 'not_contacted', 'first_name' => 'Riley' ) );
		$this->sync_with( 7, '3/9/26 Great work. The door is stuck.' );
		$tasks = ZSV_Tasks::for_lead( $id, 1 );
		$this->assertCount( 1, $tasks );
		$this->assertTrue( $tasks[0]['auto'] );
		$this->assertStringContainsString( 'The call note says: "The door is stuck."', $tasks[0]['text'] );
		$this->sync_with( 7, '3/9/26 Great work. The door is stuck.' );
		$this->assertCount( 1, ZSV_Tasks::for_lead( $id, 1 ), 'the next sync: it was a follow-up already' );
		$this->assertStringContainsString( 'Follow-up task made', $this->crm->notes['Leads:7'][0] );
	}

	public function test_no_task_without_a_problem_or_when_switched_off(): void {
		$GLOBALS['zdz_test_options']['zsv_task_fallback_user_id'] = 1;
		$a = $this->db->follow_up( array( 'crm_lead_id' => '7', 'operator_status' => 'not_contacted' ) );
		$this->sync_with( 7, 'Everything good, no problems' );
		$this->assertSame( array(), ZSV_Tasks::for_lead( $a, 1 ) );
		$GLOBALS['zdz_test_options']['zsv_auto_tasks'] = '0';
		$this->sync_with( 7, 'The door is stuck' );
		$this->assertSame( array(), ZSV_Tasks::for_lead( $a, 1 ) );
		$this->assertSame( 'follow_up', $this->status( $a ), 'the outcome is noticed all the same' );
		$b = $this->db->follow_up( array( 'crm_lead_id' => '8', 'operator_status' => 'follow_up' ) );
		$GLOBALS['zdz_test_options']['zsv_auto_tasks'] = '1';
		$this->sync_with( 8, 'The door is stuck' );
		$this->assertSame( array(), ZSV_Tasks::for_lead( $b, 1 ), 'it was one before: no task for old notes' );
	}

	/* ── follow-ups that wait ───────────────────────────────────────────── */

	public function test_a_follow_up_that_waits_too_long_is_told_of_once(): void {
		$ago = static function ( int $days ): string { return gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ); };
		$new = $this->db->follow_up( array( 'email' => 'a@example.com', 'crm_lead_id' => '1', 'operator_status' => 'not_contacted', 'created_at' => $ago( 2 ) ) );
		$two = array();
		foreach ( array( 'not_contacted', 'left_vm' ) as $i => $s ) {
			$two[] = $this->db->follow_up( array( 'email' => "b$i@example.com", 'crm_lead_id' => (string) ( 2 + $i ), 'operator_status' => $s, 'created_at' => $ago( 9 ) ) );
		}
		$old = $this->db->follow_up( array( 'email' => 'c@example.com', 'crm_lead_id' => '4', 'operator_status' => 'left_vm', 'created_at' => $ago( 400 ) ) );
		$out = $this->db->follow_up( array( 'email' => 'd@example.com', 'crm_lead_id' => '5', 'operator_status' => 'excluded', 'created_at' => $ago( 9 ) ) );
		$GLOBALS['zdz_test_options']['zsv_operator_user_id'] = 2;
		$dry = $this->mgr->auto_close_stale_leads( true );
		$this->assertSame( array( 3, array() ), array( $dry['escalated'], $this->bell ), 'a dry run tells nobody' );
		$this->assertSame( 3, $this->mgr->auto_close_stale_leads()['escalated'] );
		$this->assertSame( array( array( 'survey_waiting', 2, 'Survey follow-ups are waiting', '2 follow-ups have waited too long. Surveys lists them under Waiting too long.' ) ), $this->bell, 'one notice, to the operator; one from long ago is not news' );
		$this->assertSame( 0, $this->mgr->auto_close_stale_leads()['escalated'] );
		$this->assertCount( 1, $this->bell, 'and not again the next day' );
		$this->assertSame( array_reverse( $two ), array_column( ZSV_List::page( 0, true )['rows'], 'id' ) );
		$this->assertSame( array( null, null ), array( $this->db->row( $new )['escalated_at'], $this->db->row( $out )['escalated_at'] ) );
		$this->assertNotNull( $this->db->row( $old )['escalated_at'] );
		$this->assertSame( array( null, null ), array( $this->db->row( $two[0] )['crm_status'], $this->db->row( $two[1] )['crm_status'] ), 'none of them was closed' );
	}

	public function test_nobody_is_told_when_it_is_switched_off(): void {
		$GLOBALS['zdz_test_options']['zsv_waiting_notice'] = '0';
		$this->db->follow_up( array( 'crm_lead_id' => '1', 'operator_status' => 'left_vm', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 9 * 86400 ) ) );
		$this->assertSame( 1, $this->mgr->auto_close_stale_leads()['escalated'] );
		$this->assertSame( array(), $this->bell );
		$this->assertSame( 1, ZSV_List::page()['waiting'], 'the list has it all the same' );
	}

	/* ── a review by hand ───────────────────────────────────────────────── */

	public function test_a_review_is_recorded_once_with_its_place(): void {
		$GLOBALS['zdz_test_options'] += array( 'zsv_review_url_primary' => 'https://g.page/r/abc/review', 'zsv_review_url_custom' => 'https://www.reviews.example.com/page' );
		$this->assertSame( array( 'google' => 'Google', 'own_page' => 'reviews.example.com', 'other' => 'Another place' ), ZSV_Settings::review_places() );
		$id = $this->db->follow_up( array( 'crm_lead_id' => '7', 'operator_status' => 'left_vm' ) );
		$this->crm->leads[7] = array( 'status' => 0 );
		$this->assertArrayHasKey( 'error', $this->mgr->record_review( $id, 'elsewhere', 'Casey Example' ) );
		$this->assertSame( array( 'won' => true ), $this->mgr->record_review( $id, 'google', 'Casey Example' ) );
		$r = $this->db->row( $id );
		$this->assertSame( array( '1', 'google', 'Won', 'left_vm' ), array( $r['review_left'], $r['review_source'], $r['crm_status'], $r['operator_status'] ) );
		$this->assertStringContainsString( "Review Source: Google\nRecorded By: Casey Example", $this->crm->notes['Leads:7'][0] );
		$this->assertSame( array( 'error' => 'That customer already has a review recorded.' ), $this->mgr->record_review( $id, 'other', 'Riley Example' ) );
		$this->assertCount( 1, $this->crm->notes['Leads:7'] );
	}

	/* ── the lists ──────────────────────────────────────────────────────── */

	public function test_pages_batches_and_who_waits(): void {
		$from = time() - 86400;
		for ( $i = 1; $i <= 65; $i++ ) {
			$this->db->follow_up( array( 'batch_id' => $i <= 40 ? 1 : 2, 'email' => "customer$i@example.com", 'operator_status' => 0 === $i % 2 ? 'satisfied' : 'left_vm', 'created_at' => gmdate( 'Y-m-d H:i:s', $from + $i ) ) );
		}
		$this->db->query( "UPDATE wp_zdz_survey_leads SET email_sent_at = '2026-03-05 10:00:00' WHERE id IN (2, 4)" );
		$this->db->query( "UPDATE wp_zdz_survey_leads SET escalated_at = '2026-03-05 10:00:00' WHERE id IN (2, 5)" );
		foreach ( array( 1, 2 ) as $b ) {
			$this->db->insert( 'wp_zdz_survey_batches', array( 'batch_tag' => "t$b", 'created_at' => '2026-03-0' . $b . ' 10:00:00' ) );
		}
		$seen = array();
		foreach ( array( 1, 2, 3 ) as $p ) {
			$a    = ZSV_List::page( 0, false, $p );
			$seen = array_merge( $seen, array_column( $a['rows'], 'id' ) );
			$this->assertSame( $p < 3, $a['more'] );
		}
		$this->assertSame( range( 65, 1 ), $seen, 'every one, once, the newest first' );
		$a = ZSV_List::page( 1 );
		$this->assertSame( array( 40, 40, false, 1 ), array( $a['total'], count( $a['rows'] ), $a['more'], $a['waiting'] ), 'a batch is one page' );
		$this->assertSame( array( 5 ), array_column( ZSV_List::page( 0, true )['rows'], 'id' ), 'emailed since: it waits no more' );
		$b = ZSV_List::batches()['batches'];
		$this->assertSame( array( 2, 1 ), array_column( $b, 'id' ) );
		$this->assertSame( array( 40, 2, 0, array( 'left_vm' => 20, 'satisfied' => 20 ) ), array( $b[1]['follow_ups'], $b[1]['emailed'], $b[1]['reviewed'], (array) $b[1]['by'] ) );
		$this->assertArrayNotHasKey( 'email', $a['rows'][0], 'the list has no address in it' );
	}

	public function test_a_card(): void {
		$id = $this->db->follow_up( array( 'email' => 'riley@example.com', 'salesperson_name' => 'Jordan Example', 'salesperson_code' => 'JE', 'total_amount' => 120.5, 'work_description' => 'New gate; Two hinges', 'crm_lead_id' => '7' ) );
		$c  = ZSV_List::card( $id, 1 );
		$this->assertSame( array( 'riley@example.com', 'Jordan Example (JE)', array( 'New gate', 'Two hinges' ), 7, null, array() ), array( $c['email'], $c['salesperson'], $c['work'], $c['crm'], $c['review'], $c['forwards'] ) );
		$this->assertStringContainsString( '120.50', $c['amount'] );
		$this->assertNull( ZSV_List::card( 999, 1 ) );
	}

	/* ── a customer without a person's name ─────────────────────────────── */

	public function test_a_firm_is_named_on_the_list(): void {
		$made = $this->mgr->create_survey_lead( array( 'invoice_id' => 1, 'number' => '1001', 'first_name' => '', 'last_name' => '', 'organization' => 'Example Homes', 'email' => 'office@example.com', 'amount' => 50, 'work_description' => 'Shelf', 'category' => 'Other' ), 0, null );
		$this->assertTrue( $made['ok'] );
		$this->assertSame( 'Example Homes', ZSV_Dashboard::recent_row( $this->db->row( $made['wp_lead_id'] ) )['name'] );
		$made = $this->mgr->create_survey_lead( array( 'invoice_id' => 2, 'number' => '1002', 'first_name' => 'Sam', 'last_name' => 'Example', 'organization' => 'Example Homes', 'email' => 'sam@example.com', 'amount' => 50, 'work_description' => 'Shelf', 'category' => 'Other' ), 0, null );
		$this->assertSame( 'Sam Example', ZSV_Dashboard::recent_row( $this->db->row( $made['wp_lead_id'] ) )['name'], 'the person first' );
		$this->assertSame( 'riley@example.com', ZSV_Dashboard::recent_row( array( 'email' => 'riley@example.com' ) )['name'], 'nobody is a blank line' );
	}
}
