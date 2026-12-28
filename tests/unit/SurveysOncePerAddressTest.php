<?php
/**
 * Surveys: one review e-mail per ADDRESS inside the window, whichever follow-up it is on.
 *
 * The real send path (ZSV_Dashboard::send_one), the list the widget draws and the settings screen's
 * "already sent" list, on the survey table in memory (surveys-test-doubles.php).
 *
 * NOT PROVEN HERE: two real database connections racing for the two locks (they are modelled: a lock
 * held by the other worker is not granted), and a real mail service.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/surveys-test-doubles.php';
zsv220_load( array( 'db', 'settings', 'budget', 'owed', 'note-reader', 'send-once', 'survey-manager', 'dashboard', 'admin' ) );

/** The manager, with the mail hand-off recorded instead of made. */
if ( ! class_exists( 'ZSV220_Mailer' ) ) {
	class ZSV220_Mailer extends ZSV_Survey_Manager {
		public $mails  = array();
		public $during = null;   // what another request does while this e-mail is on its way
		protected function deliver( string $to, string $subject, string $body, array $headers ): bool {
			if ( $this->during ) {
				$f            = $this->during;
				$this->during = null;
				$f();
			}
			$this->mails[] = $to;
			return true;
		}
	}
}

final class SurveysOncePerAddressTest extends TestCase {

	private const ONE = 'riley@example.com';

	private $prev_db;
	/** @var ZSV220_DB */
	private $db;
	/** @var ZSV220_CRM */
	private $crm;
	/** @var ZSV220_Mailer */
	private $mgr;

	protected function setUp(): void {
		$this->prev_db   = $GLOBALS['wpdb'] ?? null;
		$this->db        = new ZSV220_DB();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['zdz_test_options'] = array(
			'zsv_review_url_custom' => 'https://example.com/review',
			'zsv_review_routing'    => 'custom_only',
			'admin_email'           => 'office@example.com',
		);
		unset( $GLOBALS['zdz_test_filters']['zsv_once_per_address_days'] );
		ZSV_Budget::close();
		ZSV_Owed::$now = null;
		$this->crm     = new ZSV220_CRM();
		$this->mgr     = new ZSV220_Mailer( new stdClass(), $this->crm );
	}

	protected function tearDown(): void {
		ZSV_Budget::close();
		$this->assertSame( array(), $this->db->locks, 'no lock of any kind is left held' );
		$GLOBALS['wpdb'] = $this->prev_db;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters']['zsv_once_per_address_days'], $GLOBALS['zsv210_usage'] );
	}

	/** One follow-up; $sent = when it was e-mailed. */
	private function seed( int $id, string $email, ?string $sent = null, array $more = array() ): void {
		$this->db->rows[ $id ] = array_merge(
			array(
				'id' => $id, 'batch_id' => 7, 'first_name' => 'Riley', 'last_name' => 'Example', 'email' => $email, 'city' => 'Springfield',
				'operator_status' => 'satisfied', 'operator_notes' => 'Happy, send link', 'work_description' => 'Annual service',
				'crm_lead_id' => (string) ( 6000 + $id ), 'crm_status' => 'Open', 'review_left' => 0, 'created_at' => '2026-03-01 10:00:00',
				'email_sent_at' => $sent, 'email_send_log' => null === $sent ? null : json_encode( array( $sent ) ),
			),
			$more
		);
	}

	private function send( int $id, bool $again = false, string $seen = '' ): array {
		return ZSV_Dashboard::send_one( $this->mgr, $id, $again, $seen );
	}

	private static function days_ago( float $d ): string {
		return gmdate( 'Y-m-d H:i:s', time() - (int) round( $d * 86400 ) );
	}

	private function logged( callable $fn ): string {
		$tmp  = tempnam( sys_get_temp_dir(), 'zsv220-' );
		$prev = ini_set( 'error_log', $tmp );
		try {
			$fn();
		} finally {
			ini_set( 'error_log', false === $prev ? '/dev/null' : $prev );
		}
		$txt = (string) file_get_contents( $tmp );
		unlink( $tmp );
		return $txt;
	}

	/* ── one address, two follow-ups ───────────────────────────────────────────────── */

	public function test_the_second_follow_up_of_one_address_is_not_emailed(): void {
		$this->seed( 21, self::ONE );
		$this->seed( 22, self::ONE, null, array( 'batch_id' => 8 ) );
		$a = $this->send( 21 );
		$b = $this->send( 22 );
		$this->assertSame( 'sent', $a['result'] );
		$this->assertSame( 'skipped', $b['result'] );
		$this->assertSame( 'already_elsewhere', $b['reason'] );
		$this->assertSame( array( self::ONE ), $this->mgr->mails, 'one e-mail to the address in all' );
		$this->assertTrue( $b['already_emailed'], 'marked for the page as already e-mailed' );
		$this->assertSame( $this->db->rows[21]['email_sent_at'], $b['emailed_at'], 'with when' );
		$this->assertSame( array( 'id' => 21, 'batch' => 7 ), $b['elsewhere'], 'and on which follow-up' );
		$this->assertNull( $this->db->rows[22]['email_sent_at'], 'the second one is not marked e-mailed itself' );
		$this->assertArrayNotHasKey( 6022, $this->crm->notes, 'and gets no CRM note' );
		$line = ZSV_Dashboard::log_press( array( $a, $b ) );
		$this->assertStringContainsString( 'sent 1, skipped 1 (#22 already_elsewhere)', $line );
		$this->assertStringNotContainsString( '@', $line );
	}

	public function test_the_address_is_compared_without_case_or_white_space(): void {
		$this->seed( 41, "  RILEY@Example.COM\t", self::days_ago( 3 ) );
		$this->seed( 42, self::ONE );
		$this->assertSame( 'already_elsewhere', $this->send( 42 )['reason'] );
		$this->assertSame( ZSV_Send_Once::address_key( "zo\u{00EB}@example.com" ), ZSV_Send_Once::address_key( " ZO\u{00CB}@example.com" ), 'an accented capital is the same letter' );
		$this->assertNotSame( ZSV_Send_Once::address_key( "zo\u{00EB}@example.com" ), ZSV_Send_Once::address_key( 'zoe@example.com' ), 'an accent makes another address' );
	}

	public function test_another_address_is_not_held_back(): void {
		$this->seed( 51, self::ONE, self::days_ago( 3 ) );
		$this->seed( 52, 'sam@example.com' );
		$this->assertSame( 'sent', $this->send( 52 )['result'] );
	}

	/* ── the window ────────────────────────────────────────────────────────────────── */

	public function test_the_window_is_a_year_unless_the_business_sets_another(): void {
		$this->seed( 61, self::ONE, self::days_ago( 366 ) );
		$this->seed( 62, self::ONE );
		$this->assertSame( 'sent', $this->send( 62 )['result'], 'e-mailed 366 days ago: this person may be asked again' );

		$this->db->rows = array();
		$this->seed( 63, self::ONE, self::days_ago( 364 ) );
		$this->seed( 64, self::ONE );
		$this->assertSame( 'already_elsewhere', $this->send( 64 )['reason'], '364 days ago: not yet' );

		$GLOBALS['zdz_test_options']['zsv_once_per_address_days'] = 200;
		$this->assertSame( 'sent', $this->send( 64 )['result'], 'a business that set 200 days' );
	}

	public function test_a_business_may_shorten_the_window_but_never_below_the_floor(): void {
		$this->assertSame( 365, ZSV_Settings::once_per_address_days() );
		foreach ( array( '180' => 180, '179' => 180, '0' => 180, '-4' => 180, '90' => 180, '400' => 400, '99999' => 3650, 'soon' => 365, '' => 365 ) as $stored => $want ) {
			$GLOBALS['zdz_test_options']['zsv_once_per_address_days'] = (string) $stored;
			$this->assertSame( $want, ZSV_Settings::once_per_address_days(), 'stored "' . $stored . '"' );
		}
		unset( $GLOBALS['zdz_test_options']['zsv_once_per_address_days'] );
		$GLOBALS['zdz_test_filters']['zsv_once_per_address_days'] = static function () { return 1; };
		$this->assertSame( 180, ZSV_Settings::once_per_address_days(), 'the filter does not go below it either' );

		$this->seed( 65, self::ONE, self::days_ago( 100 ) );
		$this->seed( 66, self::ONE );
		$this->assertSame( 'already_elsewhere', $this->send( 66 )['reason'], 'so 100 days ago always holds the second e-mail back' );
	}

	public function test_with_several_earlier_emails_the_newest_is_named(): void {
		$this->seed( 65, self::ONE, self::days_ago( 300 ), array( 'batch_id' => 2 ) );
		$this->seed( 66, self::ONE, self::days_ago( 20 ), array( 'batch_id' => 3 ) );
		$this->seed( 67, self::ONE );
		$this->assertSame( array( 'id' => 66, 'batch' => 3 ), $this->send( 67 )['elsewhere'] );
	}

	/* ── what counts as e-mailed ───────────────────────────────────────────────────── */

	public function test_a_time_only_in_the_other_send_log_or_only_remembered_counts(): void {
		$this->seed( 71, self::ONE, null, array( 'email_send_log' => json_encode( array( self::days_ago( 2 ) ) ) ) );
		$this->seed( 72, self::ONE );
		$this->assertSame( 'already_elsewhere', $this->send( 72 )['reason'], 'only in the send log' );

		$this->db->rows = array();
		$this->seed( 73, self::ONE );
		$this->seed( 74, self::ONE );
		$GLOBALS['zdz_test_options'][ ZSV_Send_Once::UNRECORDED_OPTION ] = array( 73 => self::days_ago( 1 ) );
		$this->assertSame( 73, $this->send( 74 )['elsewhere']['id'], 'e-mailed, though its record would not take the time' );
		unset( $GLOBALS['zdz_test_options'][ ZSV_Send_Once::UNRECORDED_OPTION ] );

		$this->db->rows = array();
		$this->seed( 75, self::ONE, null, array( 'email_send_log' => '["not a date"]' ) );
		$this->seed( 76, self::ONE );
		$this->assertSame( 'already_elsewhere', $this->send( 76 )['reason'], 'an entry that is not a date is still an e-mail that went' );
		$this->assertSame( array(), $this->mgr->mails );
	}

	public function test_the_rule_itself(): void {
		$since = ZSV_Send_Once::window_start();
		$this->assertLessThan( 5, abs( strtotime( $since . ' UTC' ) - ( time() - 365 * 86400 ) ) );
		$one = array( 'id' => 1, 'batch_id' => 4, 'email_sent_at' => self::days_ago( 1 ), 'email_send_log' => null );
		$odd = array( 'id' => 3, 'batch_id' => 5, 'email_sent_at' => null, 'email_send_log' => '["not a date"]' );
		$this->assertNull( ZSV_Send_Once::newest_among( array( $one ), 1, $since ), 'never counted against itself' );
		$this->assertSame( array( 'at' => $one['email_sent_at'], 'id' => 1, 'batch' => 4 ), ZSV_Send_Once::newest_among( array( $one ), 2, $since ) );
		$this->assertSame( 1, ZSV_Send_Once::newest_among( array( $one, $odd ), 2, $since )['id'], 'a dated e-mail is named before one that is not' );
		$this->assertSame( 1, ZSV_Send_Once::newest_among( array( $odd, $one ), 2, $since )['id'], 'in either order' );
		$this->assertSame( 3, ZSV_Send_Once::newest_among( array( $odd ), 2, $since )['id'] );
		$kept = array( 1 => self::days_ago( 0.5 ) );
		$this->assertSame( $kept[1], ZSV_Send_Once::newest_among( array( $one ), 2, $since, $kept )['at'], 'a newer remembered time is the one that counts' );
		$this->assertNull( ZSV_Send_Once::newest_among( array(), 2, $since ) );
	}

	/* ── two at the same moment ────────────────────────────────────────────────────── */

	public function test_two_follow_ups_with_one_address_at_the_same_moment(): void {
		$this->seed( 91, self::ONE );
		$this->seed( 92, self::ONE, null, array( 'batch_id' => 8 ) );
		$other             = null;
		$second            = new ZSV220_Mailer( new stdClass(), $this->crm );
		$this->mgr->during = function () use ( &$other, $second ) {   // while the first e-mail is on its way: its row has no time yet
			$this->db->proc = 'B';
			$other          = ZSV_Dashboard::send_one( $second, 92 );
			$this->db->proc = 'A';
			$this->assertArrayNotHasKey( ZSV_Send_Once::lock_name( 92 ), $this->db->locks, 'the refused request let its own lock go again' );
		};
		$this->assertSame( 'sent', $this->send( 91 )['result'] );
		$this->assertSame( 'send_in_progress', $other['reason'] );
		$this->assertTrue( $other['in_progress'] );
		$this->assertSame( array(), $second->mails );
		$this->assertSame( 'already_elsewhere', $this->send( 92 )['reason'], 'and afterwards it is refused as e-mailed on another follow-up' );
	}

	public function test_the_address_lock_name_gives_nothing_away(): void {
		$name = ZSV_Send_Once::address_lock_name( self::ONE );
		$this->assertLessThanOrEqual( 64, strlen( $name ), 'inside MySQL\'s 64 characters' );
		$this->assertStringNotContainsString( '@', $name );
		$this->assertStringNotContainsString( 'riley', strtolower( $name ) );
		$this->assertSame( $name, ZSV_Send_Once::address_lock_name( ' RILEY@example.com ' ), 'one address, one lock' );
		$this->assertNotSame( $name, ZSV_Send_Once::address_lock_name( 'sam@example.com' ) );
		$tail    = substr( $name, strrpos( $name, '_' ) + 1 );
		$install = 'wp_' . ( defined( 'DB_NAME' ) ? DB_NAME : '' );
		$this->assertSame( 32, strlen( $tail ) );
		$this->assertNotSame( substr( hash( 'sha256', $install . '|' . self::ONE ), 0, 32 ), $tail, 'keyed with the site\'s secret, so a guess cannot be tested against it' );
	}

	public function test_no_answer_to_the_address_lock_sends_nothing(): void {
		$this->seed( 104, self::ONE );
		$this->db->no_answer = array( 'zsv_sendto_' );
		$b = $this->send( 104 );
		$this->assertSame( 'lock_unavailable', $b['reason'] );
		$this->assertSame( array(), $this->db->locks, 'both locks or neither' );
		$this->db->no_answer = array();
		$this->assertSame( 'sent', $this->send( 104 )['result'] );
	}

	/* ── the check cannot be made ──────────────────────────────────────────────────── */

	public function test_when_the_other_follow_ups_cannot_be_read_nothing_is_sent(): void {
		$this->seed( 103, self::ONE );
		$this->db->broken = array( 'WHERE email_sent_at >= %s' );
		$b   = null;
		$log = $this->logged( function () use ( &$b ) { $b = $this->send( 103 ); } );
		$this->assertSame( 'others_unreadable', $b['reason'], 'a failed read is never "nobody was e-mailed"' );
		$this->assertSame( 'others_unreadable', $this->send( 103, true, self::days_ago( 1 ) )['reason'], 'nor when a person asks again' );
		$this->assertSame( array(), $this->mgr->mails );
		$this->assertStringContainsString( '#103 NOT sent: the other follow-ups with its address could not be read', $log );
		$this->assertStringNotContainsString( '@', $log );
		$this->db->broken = array();
		$this->assertSame( 'sent', $this->send( 103 )['result'] );
	}

	/* ── a person says "send again" ────────────────────────────────────────────────── */

	public function test_send_again_goes_for_what_the_person_was_shown_and_the_crm_says_so(): void {
		$at = self::days_ago( 5 );
		$this->seed( 81, self::ONE, $at );
		$this->seed( 82, self::ONE );
		$b   = null;
		$log = $this->logged( function () use ( &$b, $at ) { $b = $this->send( 82, true, $at ); } );
		$this->assertSame( 'sent', $b['result'] );
		$this->assertSame( 1, $b['send_no'], 'the first send of this follow-up' );
		$note = $this->crm->notes[6082][0];
		$this->assertStringContainsString( 'Review email sent because a person asked for it', $note );
		$this->assertStringContainsString( 'This address was already emailed on ' . ZSV_Settings::stamp_local( $at ) . ' (another follow-up, #81)', $note );
		$this->assertStringNotContainsString( '@', $note );
		$this->assertStringContainsString( '#82 e-mailed although its address was e-mailed on follow-up #81', $log );
		$this->assertStringNotContainsString( '@', $log );
	}

	public function test_a_first_send_that_carries_send_again_adds_no_warning(): void {
		$this->seed( 83, self::ONE );
		$this->assertSame( 'sent', $this->send( 83, true )['result'] );
		foreach ( $this->crm->notes[6083] as $n ) {
			$this->assertStringNotContainsString( 'already emailed', $n );
			$this->assertStringNotContainsString( 'a person asked', $n );
		}
	}

	public function test_one_ok_on_two_follow_ups_of_one_address_sends_one_email(): void {
		$at = self::days_ago( 5 );
		$this->seed( 201, self::ONE, $at );
		$this->seed( 202, self::ONE );
		$this->seed( 203, self::ONE );
		$this->assertSame( 'sent', $this->send( 202, true, $at )['result'] );
		$b = $this->send( 203, true, $at );   // the person agreed to the same old time for both
		$this->assertSame( 'emailed_since', $b['reason'] );
		$this->assertTrue( $b['already_emailed'] );
		$this->assertSame( 202, $b['elsewhere']['id'] );
		$this->assertSame( $this->db->rows[202]['email_sent_at'], $b['emailed_at'], 'with the time they had not seen' );
		$this->assertCount( 1, $this->mgr->mails );
	}

	public function test_a_newer_email_on_another_follow_up_must_have_been_shown(): void {
		$own   = self::days_ago( 200 );
		$newer = self::days_ago( 3 );
		$this->seed( 211, self::ONE, $own );
		$this->seed( 212, self::ONE, $newer );
		$this->assertSame( 'emailed_since', $this->send( 211, true, $own )['reason'], 'shown its own old time' );
		$this->assertSame( 'emailed_since', $this->send( 211, true )['reason'], 'a page that sends no time showed the follow-up\'s own' );
		$this->assertSame( array(), $this->mgr->mails );
		$b = $this->send( 211, true, $newer );
		$this->assertSame( 'sent', $b['result'], 'shown the newer one: the person knew' );
		$this->assertSame( 2, $b['send_no'] );
		$note = $this->crm->notes[6211][0];
		$this->assertStringContainsString( 'send #2', $note );
		$this->assertStringContainsString( 'another follow-up, #212', $note );
	}

	public function test_the_follow_ups_own_send_again_still_goes(): void {
		$at = self::days_ago( 2 );
		$this->seed( 221, self::ONE, $at );
		$this->assertSame( 2, $this->send( 221, true, $at )['send_no'] );
		$this->seed( 222, 'sam@example.com', $at );
		$this->assertSame( 2, $this->send( 222, true )['send_no'], 'and with no time sent' );
	}

	public function test_a_remembered_send_newer_than_the_record_counts_on_the_follow_up_itself(): void {
		$old  = self::days_ago( 30 );
		$kept = self::days_ago( 1 );
		$this->seed( 231, self::ONE, $old );
		$GLOBALS['zdz_test_options'][ ZSV_Send_Once::UNRECORDED_OPTION ] = array( 231 => $kept );
		$this->assertSame( $kept, $this->send( 231 )['emailed_at'], 'the newest of the two is when they were e-mailed' );
		$this->assertSame( 'emailed_since', $this->send( 231, true, $old )['reason'] );
		$b = $this->send( 231, true, $kept );
		$this->assertSame( 3, $b['send_no'], 'the send its record would not take is counted' );
	}

	public function test_only_a_whole_time_is_taken_as_shown(): void {
		$this->assertSame( '2026-03-02 10:00:00', ZSV_Send_Once::seen_time( ' 2026-03-02 10:00:00 ' ) );
		foreach ( array( '', null, 'not a time', '2026-03-02', '2026-03-02 10:00', "2026-03-02 10:00:00\nx", array( '2026-03-02 10:00:00' ), '9999' ) as $bad ) {
			$this->assertSame( '', ZSV_Send_Once::seen_time( $bad ) );
		}
	}

	/* ── what the pages are told ───────────────────────────────────────────────────── */

	public function test_the_list_marks_an_address_emailed_on_another_follow_up(): void {
		$this->seed( 121, self::ONE, self::days_ago( 10 ) );
		$this->seed( 122, ' Riley@example.com' );
		$this->seed( 123, 'sam@example.com' );
		$this->seed( 124, 'casey@example.com', self::days_ago( 400 ) );
		$this->seed( 125, 'casey@example.com' );
		$this->seed( 126, 'blake@example.com', self::days_ago( 200 ) );
		$this->seed( 127, 'blake@example.com', self::days_ago( 3 ) );
		$marks = ZSV_Send_Once::marks( array_values( $this->db->rows ) );
		$this->assertSame( array( 122, 126 ), array_keys( $marks ), 'never the newest e-mailed one itself, another address, or an e-mail before the window' );
		$this->assertSame( 121, $marks[122]['id'] );
		$this->assertSame( 127, $marks[126]['id'], 'a follow-up e-mailed itself is marked when the address had a NEWER e-mail on another' );

		$row = ZSV_Dashboard::recent_row( $this->db->rows[122], array(), $marks[122] );
		$this->assertFalse( $row['invited'], 'not e-mailed itself: its own state stays true' );
		$this->assertSame( $this->db->rows[121]['email_sent_at'], $row['elsewhere_at'] );
		$this->assertSame( 121, $row['elsewhere_id'] );
		$GLOBALS['zdz_test_options'] = array( 'date_format' => 'd.m.Y', 'time_format' => 'H:i' ) + (array) ( $GLOBALS['zdz_test_options'] ?? array() );
		$shown = ZSV_Dashboard::recent_row( array( 'email_sent_at' => '2026-11-05 09:30:12', 'created_at' => '2026-10-02 08:00:00' ) + $this->db->rows[122], array(), array( 'at' => '2026-10-07 16:45:00', 'id' => 121, 'batch' => 0 ) );
		$this->assertSame( array( '02.10.2026', '05.11.2026 09:30', '07.10.2026' ), array( $shown['added'], $shown['emailed_text'], $shown['elsewhere_day'] ), 'the times it shows are written as the business writes them' );
		$this->assertSame( array( '', '' ), array( $row['emailed_text'], ZSV_Dashboard::recent_row( $this->db->rows[123] )['elsewhere_day'] ), 'and are empty when there is none' );
		$this->assertArrayNotHasKey( 'email', $row, 'the address is not sent to the page' );
		$this->assertSame( '', ZSV_Dashboard::recent_row( $this->db->rows[123] )['elsewhere_at'] );

		$this->db->broken = array( 'WHERE email_sent_at >= %s' );
		$this->assertSame( array(), ZSV_Send_Once::marks( array_values( $this->db->rows ) ), 'a failed read marks nobody; the send still refuses' );
		$this->assertSame( array(), ZSV_Send_Once::marks( array() ) );
	}

	public function test_the_settings_screen_lists_who_is_held_back_and_the_newest_time(): void {
		$this->seed( 1, self::ONE, '2026-11-05 09:30:12', array( 'first_name' => 'Riley' ) );
		$this->seed( 2, self::ONE, null, array( 'first_name' => 'Sam' ) );                                      // held back by follow-up 1
		$this->seed( 3, 'casey@example.com', null, array( 'first_name' => 'Casey' ) );                          // nobody was e-mailed there
		$this->seed( 4, self::ONE, null, array( 'first_name' => 'Blake', 'operator_status' => 'left_vm' ) );    // the call did not earn the e-mail
		$this->seed( 5, 'quinn@example.com', '2026-04-01 08:00:00', array( 'first_name' => 'Quinn' ) );
		$this->seed( 6, 'quinn@example.com', '2026-11-01 08:00:00', array( 'first_name' => 'Robin' ) );
		$GLOBALS['zdz_test_options']['zsv_once_per_address_days'] = 3650;                                       // whatever today is, these are inside it
		$rows = array_column( ZSV_Admin::sent_rows(), null, 'id' );
		$this->assertSame( array( 2, 1, 6, 5 ), array_keys( $rows ), 'the one held back first, then the newest e-mail first' );
		$this->assertSame( array( 'id' => 2, 'name' => 'Sam Example', 'at' => '', 'sends' => 0, 'other_at' => 'Nov 5, 2026 9:30 AM', 'other_id' => 1, 'seen' => '2026-11-05 09:30:12' ), $rows[2] );
		$this->assertSame( 'Apr 1, 2026 8:00 AM', $rows[5]['at'] );
		$this->assertSame( 'Nov 1, 2026 8:00 AM', $rows[5]['other_at'], 'a newer e-mail on another follow-up is shown beside its own' );
		$this->assertSame( '2026-11-01 08:00:00', $rows[5]['seen'], 'and is the time "send again" is agreed to' );
		$this->assertSame( '', $rows[6]['other_at'] );
		$this->assertSame( array(), $this->db->unknown, 'every query was one the table knows' );
	}
}
