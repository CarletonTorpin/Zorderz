<?php
/**
 * Surveys: a lead somebody closed in the CRM. The sync notices it, a send asks once more just before the e-mail, and a
 * customer whose lead was lost, cancelled, or deleted is not written to. And the sync itself: in steps, keeping its place.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/surveys-test-doubles.php';
zsv220_load( array( 'db', 'settings', 'budget', 'owed', 'counts', 'note-reader', 'send-once', 'crm', 'sync', 'survey-manager', 'dashboard' ) );
require_once __DIR__ . '/support/surveys-lite-db.php';

/** The manager, with the mail recorded instead of sent. */
class ZSV_State_Mailer extends ZSV_Survey_Manager {
	public $mails = array();
	protected function deliver( string $to, string $subject, string $body, array $headers ): bool { $this->mails[] = $to; return true; }
}

final class SurveysCrmStateTest extends TestCase {

	private $db;
	private $crm;
	private $mgr;

	protected function setUp(): void {
		$this->db  = zsv_lite_site();
		$this->crm = new ZSV_Lite_CRM();
		$this->mgr = new ZSV_State_Mailer( new stdClass(), $this->crm );
		$GLOBALS['zdz_test_options'] += array( 'zsv_operator_name' => 'Casey Example', 'zsv_review_url_custom' => 'https://reviews.example.com/page' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['wpdb'] );
		ZSV_Budget::close();
	}

	private static function call( string $words, string $by = 'Casey Example' ): array {
		return array( 'logNote' => array( 'user' => array( 'name' => $by ), 'note' => $words ) );
	}

	/** Step after step, as the page does. */
	private function sync( int &$steps = 0 ): array {
		$sum = array( 'synced' => 0, 'missed' => 0 );
		$at  = 0;
		do {
			$a = ZSV_Sync::step( $this->mgr, $at );
			$at = $a['after'];
			$steps++;
			$sum['synced'] += $a['synced'];
			$sum['missed'] += $a['missed'];
		} while ( ! $a['done'] && ! $a['stopped'] && $steps < 50 );
		return $sum + $a;
	}

	public function test_how_a_lead_stands_in_every_shape_a_crm_writes_it(): void {
		foreach ( array(
			array( array( 'status' => 0 ), 'Open' ), array( array( 'status' => '11' ), 'Lost' ), array( array( 'status' => 10 ), 'Won' ), array( array( 'status' => 12 ), 'Cancelled' ),
			array( array( 'status' => array( 'id' => 2, 'name' => 'x' ) ), 'Lost' ), array( array( 'status' => array( 'id' => 3 ) ), 'Cancelled' ), array( array( 'status' => array( 'name' => 'Lost' ) ), 'Lost' ),
			array( array( 'status' => 'canceled' ), 'Cancelled' ), array( array( 'status' => 0, 'deletedTime' => '2026-03-01T10:00:00Z' ), 'Deleted' ),
			array( array(), '' ), array( array( 'status' => 77 ), '' ), array( array( 'status' => 'on hold' ), '' ),
		) as list( $lead, $want ) ) {
			$this->assertSame( $want, ZSV_Crm::state_of( $lead ), (string) json_encode( $lead ) );
		}
		foreach ( array( 'Lost' => true, 'cancelled' => true, 'Deleted' => true, 'Won' => false, 'Open' => false, '' => false ) as $state => $holds ) {
			$this->assertSame( $holds, ZSV_Crm::holds_email( (string) $state ), (string) $state );
		}
		$this->assertTrue( ZSV_Crm::says_gone( 400, 'Lead not found' ) );
		foreach ( array( array( 500, 'Lead not found' ), array( 401, 'not found' ), array( 429, 'not found' ), array( 400, 'Invalid rev' ), array( 0, '' ) ) as list( $code, $words ) ) {
			$this->assertFalse( ZSV_Crm::says_gone( $code, $words ), "$code $words" );
		}
	}

	public function test_a_sync_notices_what_somebody_closed(): void {
		$ids = array();
		foreach ( array( 'open' => 0, 'won' => 10, 'lost' => 11, 'cancelled' => 12, 'gone' => null, 'silent' => 0 ) as $k => $status ) {
			$ids[ $k ] = $this->db->follow_up( array( 'crm_lead_id' => (string) ( 100 + count( $ids ) ), 'operator_status' => 'not_contacted' ) );
			if ( null !== $status ) {
				$this->crm->leads[ 99 + count( $ids ) ] = array( 'status' => $status );
				$this->crm->calls[ 99 + count( $ids ) ] = array( self::call( 'Very happy, send the link' ) );
			}
		}
		$this->crm->calls[105] = null;   // about this one it does not answer
		$this->db->update( 'wp_zdz_survey_leads', array( 'operator_status' => 'satisfied', 'operator_notes' => 'Happy' ), array( 'id' => $ids['silent'] ) );
		$a = $this->sync();
		$this->assertSame( array( 5, 1 ), array( $a['synced'], $a['missed'] ) );
		$state = function ( string $k ) use ( $ids ) { $r = $this->db->row( $ids[ $k ] ); return array( $r['crm_status'], $r['operator_status'] ); };
		$this->assertSame( array( 'Open', 'satisfied' ), $state( 'open' ) );
		$this->assertSame( array( 'Won', 'satisfied' ), $state( 'won' ) );
		$this->assertSame( array( 'Lost', 'satisfied' ), $state( 'lost' ) );
		$this->assertSame( array( 'Cancelled', 'satisfied' ), $state( 'cancelled' ) );
		$this->assertSame( array( 'Deleted', 'not_contacted' ), $state( 'gone' ), 'a lead that is gone keeps what was known of the call' );
		$this->assertSame( array( null, 'satisfied' ), $state( 'silent' ), 'no answer changes nothing' );
	}

	public function test_a_note_on_the_lead_is_a_call_note_and_the_apps_own_is_not(): void {
		$id = $this->db->follow_up( array( 'crm_lead_id' => '7', 'operator_status' => 'not_contacted' ) );
		$this->crm->leads[7] = array( 'status' => 0, 'notes' => array(
			array( 'user' => array( 'name' => 'Casey Example' ), 'note' => '[Surveys] Follow-up opened for Sam Example: Service.' ),
			array( 'user' => array( 'name' => 'Casey Example' ), 'note' => 'Left voicemail' ),
			array( 'user' => array( 'name' => 'Riley Example' ), 'note' => 'Very happy' ),
		) );
		$this->crm->calls[7] = array( self::call( 'Left voicemail' ) );
		$this->sync();
		$r = $this->db->row( $id );
		$this->assertSame( array( 'Left voicemail', 'left_vm' ), array( $r['operator_notes'], $r['operator_status'] ), 'once, though it stands there twice; not another person\'s, not the app\'s' );
	}

	public function test_excluded_is_a_persons_word_and_stays(): void {
		$id = $this->db->follow_up( array( 'crm_lead_id' => '7', 'operator_status' => 'excluded' ) );
		$this->crm->leads[7] = array( 'status' => 0 );
		$this->crm->calls[7] = array( self::call( 'Very happy, send the link' ) );
		$this->sync();
		$this->assertSame( 'excluded', $this->db->row( $id )['operator_status'] );
		$this->assertSame( 'Very happy, send the link', $this->db->row( $id )['operator_notes'] );
	}

	public function test_the_sync_goes_in_steps_and_looks_at_each_follow_up_once(): void {
		for ( $i = 1; $i <= 32; $i++ ) {
			$this->db->follow_up( array( 'crm_lead_id' => (string) ( 200 + $i ) ) );
			$this->crm->leads[ 200 + $i ] = array( 'status' => 0 );
		}
		$this->db->follow_up( array( 'crm_lead_id' => '500', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 90 * 86400 ) ) );   // before the window
		$steps = 0;
		$a     = $this->sync( $steps );
		$this->assertSame( array( 32, 0, 32, true, 3 ), array( $a['synced'], $a['missed'], $a['total'], $a['done'], $steps ) );
		$seen = array_column( $this->crm->asked( 'getLead' ), 'leadId' );
		$this->assertCount( 32, array_unique( $seen ) );
		$this->assertCount( 32, $seen );
		$GLOBALS['zdz_test_options']['zsv_sync_window_days'] = 0;
		$this->assertSame( 33, $this->sync()['synced'], 'no window: all of them' );
	}

	public function test_a_crm_that_does_not_answer_changes_nothing(): void {
		$id = $this->db->follow_up( array( 'crm_lead_id' => '7', 'crm_status' => 'Open', 'operator_notes' => 'Happy' ) );
		$this->crm->silent = true;
		$a = $this->sync();
		$this->assertSame( array( 0, 1 ), array( $a['synced'], $a['missed'] ) );
		$this->assertSame( array( 'Open', 'satisfied', 'Happy' ), array( $this->db->row( $id )['crm_status'], $this->db->row( $id )['operator_status'], $this->db->row( $id )['operator_notes'] ) );
	}

	/* ── just before a send ─────────────────────────────────────────────── */

	private function send( int $id ): array { return ZSV_Dashboard::send_one( $this->mgr, $id ); }

	public function test_a_lead_closed_since_the_last_sync_gets_no_email(): void {
		foreach ( array( 11 => 'Lost', 12 => 'Cancelled', 2 => 'Lost' ) as $status => $word ) {
			$id = $this->db->follow_up( array( 'email' => "customer$status@example.com", 'crm_lead_id' => (string) ( 40 + $status ), 'crm_status' => 'Open' ) );
			$this->crm->leads[ 40 + $status ] = array( 'status' => $status );
			$this->assertSame( array( 'skipped', 'crm_closed' ), array( $this->send( $id )['result'], $this->db->row( $id )['email_sent_at'] ?? 'crm_closed' ) );
			$this->assertSame( $word, $this->db->row( $id )['crm_status'], 'and the row says so from now on' );
		}
		$id = $this->db->follow_up( array( 'email' => 'gone@example.com', 'crm_lead_id' => '99', 'crm_status' => 'Open' ) );
		$this->assertSame( 'crm_closed', $this->send( $id )['reason'], 'a lead that was deleted there' );
		$this->assertSame( array(), $this->mgr->mails );
		$this->assertSame( array(), $this->db->locks, 'and no lock is left' );
	}

	public function test_a_lead_that_is_open_or_won_may_be_written_to(): void {
		$open = $this->db->follow_up( array( 'email' => 'open@example.com', 'crm_lead_id' => '41', 'crm_status' => 'Lost' ) );
		$won  = $this->db->follow_up( array( 'email' => 'won@example.com', 'crm_lead_id' => '42' ) );
		$this->crm->leads = array( 41 => array( 'status' => 0 ), 42 => array( 'status' => 10 ) );
		$this->assertSame( 'sent', $this->send( $open )['result'], 'opened again over there' );
		$this->assertSame( 'sent', $this->send( $won )['result'], 'a happy call closed by hand: the review is still asked for' );
		$this->assertSame( array( 'open@example.com', 'won@example.com' ), $this->mgr->mails );
	}

	public function test_when_the_crm_is_silent_the_last_word_known_decides(): void {
		$lost = $this->db->follow_up( array( 'email' => 'lost@example.com', 'crm_lead_id' => '41', 'crm_status' => 'Lost' ) );
		$open = $this->db->follow_up( array( 'email' => 'open@example.com', 'crm_lead_id' => '42', 'crm_status' => 'Open' ) );
		$none = $this->db->follow_up( array( 'email' => 'none@example.com', 'crm_lead_id' => null ) );
		$this->crm->silent = true;
		$this->assertSame( 'crm_closed', $this->send( $lost )['reason'] );
		$this->assertSame( 'sent', $this->send( $open )['result'] );
		$this->crm->asked = array();
		$this->assertSame( 'sent', $this->send( $none )['result'] );
		$this->assertSame( array(), $this->crm->asked, 'a follow-up without a lead: nobody to ask' );
	}
}
