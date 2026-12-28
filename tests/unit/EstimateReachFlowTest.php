<?php
/**
 * Send an email, Send a text, Call them, and one press that records a try (ZEST_Reach_Ajax over ZEST_Reach's record).
 *
 *   - who: whoever may answer the estimate's follow-up; an accepted or a declined estimate is not written about;
 *   - a draft is reserved before the Ai is asked, so forty a day is forty whatever fails; never alike: written once more;
 *   - the email goes only to the address this site holds now; a draft goes once, whatever is pressed twice; a second one
 *     within a day only on the person's say; two of one estimate at once never both go;
 *   - "it may have gone" is never sent again: its owner says whether it went; nothing went puts the draft back;
 *   - what went is recorded as a try, and a record that cannot be written never makes a sent email look unsent.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-reach-stubs.php';

final class EstimateReachFlowTest extends TestCase {

	const ALEX   = 61; // sales, AA: the estimate's salesperson
	const JORDAN = 62; // sales, JJ
	const RILEY  = 64; // the shared device
	const CASEY  = 65; // owner, CC

	/** @var ZDZ_Test_EstFu_DB */
	private $db;
	private $est;
	/** @var array[] every email handed to the Email app: [ person, request ] */
	private $mail = array();
	/** @var mixed what the Email app answers */
	private $answer = array( 'ok' => true );
	/** @var ZDZ_Test_Reach_Ai */
	private $ai;

	protected function setUp(): void {
		$this->db  = zdz_test_reach_people( array( self::ALEX => array( 'zdz_sales', 'AA' ), self::JORDAN => array( 'zdz_sales', 'JJ' ), self::RILEY => array( 'zdz_general', 'RR' ), self::CASEY => array( 'zdz_owner', 'CC' ) ) );
		$this->est = $this->estimate();
		$this->as_person( self::ALEX );
		$this->mail   = array();
		$this->answer = array( 'ok' => true );
		$GLOBALS['zdz_test_filters']['zib_app_send']     = function ( $none, $uid, $req ) {
			$this->mail[] = array( $uid, $req );
			return is_callable( $this->answer ) ? ( $this->answer )() : $this->answer;
		};
		$GLOBALS['zdz_test_filters']['zib_compose_plan'] = static function () {
			return array( 'ok' => true, 'docs' => array() );
		};
		$this->ai = ZEST_Reach_Words::$llm = new ZDZ_Test_Reach_Ai( array( 'subject' => 'Estimate 1001', 'body' => "Hi Morgan,\n\nAny questions on it?\n\nAlex\nExample Co" ) );
	}

	protected function tearDown(): void {
		zdz_test_reach_teardown();
	}

	private function as_person( int $uid ): void {
		$GLOBALS['zdz_test_current_user'] = $uid;
	}

	private function estimate( array $over = array() ): int {
		return $this->db->estimate( $over + array( 'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'customer_phone' => '555-555-0142', 'sent_at' => zdz_test_reach_ago( 12 ), 'billing_status' => 3 ) );
	}

	private function open( string $kind = 'email', bool $again = false, int $uid = self::ALEX, ?int $id = null ): array {
		return ZEST_Reach_Ajax::open( $id ?? $this->est, $uid, $kind, $again );
	}

	/** A draft of Alex's, ready to send; its id. */
	private function drafted(): int {
		$r = $this->open();
		$this->assertTrue( $r['ok'], (string) ( $r['message'] ?? '' ) );
		return (int) $r['draft_id'];
	}

	private function send( int $id, bool $again = false, int $uid = self::ALEX, string $body = "Hi Morgan,\n\nA line of my own.\n\nAlex" ): array {
		return ZEST_Reach_Ajax::send( $id, $uid, 'Estimate 1001', $body, $again );
	}

	private function state( int $id ): string {
		return (string) ZEST_Reach::get( $id )['state'];
	}

	private function set( int $id, array $set ): void {
		foreach ( $set as $k => $v ) {
			$this->db->query( $this->db->prepare( "UPDATE wp_zest_reach SET {$k} = %s WHERE id = %d", $v, $id ) );
		}
	}

	private function tries( ?int $est = null ): array {
		return array_column( ZEST_Followup::tries_of( (array) ZEST_Followup::latest( $est ?? $this->est ) ), 'channel' );
	}

	/* ── the draft ───────────────────────────────────────────────────────── */

	public function test_an_email_is_drafted_for_this_estimate_and_this_customer(): void {
		$r = $this->open();
		$this->assertSame( array( 'email', $this->est, '1001', 'Estimate 1001', 'morgan@example.com', 'Morgan Example <morgan@example.com>', 'Morgan', 'due' ), array( $r['kind'], $r['id'], $r['number'], $r['subject'], $r['to'], $r['to_label'], $r['first_name'], $r['stage'] ) );
		$this->assertSame( array( 'ready' => true, 'why' => '', 'label' => 'Send' ), $r['send'] );
		$this->assertSame( array( '', 'fallback', 0 ), array( $r['heads_up'], $r['voice_state'], $r['rules_used'] ) );
		$d = ZEST_Reach::get( $r['draft_id'] );
		$this->assertSame( array( 'draft', 'due', 'Morgan', 'example-model', $d['subject'], $d['body'] ), array( $d['state'], $d['stage'], $d['first_name'], $d['model'], $d['ai_subject'], $d['ai_body'] ) );
		$told = $this->ai->told();
		$this->assertStringContainsString( 'What it is for: ' . ZEST_Reach_Words::PURPOSE['due'], $told );
		$this->assertStringNotContainsString( 'morgan@example.com', $told, 'the address is not the Ai\'s to know' );
		$this->assertSame( array(), $this->mail, 'nothing was sent' );
	}

	public function test_a_text_and_a_call(): void {
		$this->ai->answers = array( array( 'body' => 'Hi Morgan, this is Alex from Example Co. Any questions?' ) );
		$t = $this->open( 'text' );
		$this->assertSame( array( 'text', '', '+15555550142', 'Morgan Example · (555) 555-0142', null, '' ), array( $t['kind'], $t['subject'], $t['to'], $t['to_label'], $t['send'], $t['heads_up'] ) );
		$c = $this->open( 'call' );
		$this->assertSame( array( '+15555550142', '(555) 555-0142', 'Morgan' ), array( $c['to'], $c['to_label'], $c['first_name'] ) );
		$this->assertCount( 1, $this->ai->asked, 'a call needs no Ai' );
		$this->assertSame( array( 'talked', 'voicemail', 'no_answer' ), array_column( $c['how'], 'code' ) );
	}

	public function test_what_is_missing_is_said_before_the_ai_is_asked(): void {
		$none = $this->estimate( array( 'customer_email' => '', 'customer_phone' => '', 'billing_cust_id' => '' ) );
		foreach ( array( 'email' => 'no email address', 'text' => 'no phone number', 'call' => 'no phone number' ) as $kind => $say ) {
			$this->assertStringContainsString( $say, $this->open( $kind, false, self::ALEX, $none )['message'] );
		}
		$this->assertFalse( $this->open( 'letter' )['ok'] );
		$this->assertSame( array(), $this->ai->asked );
		$this->ai->answers = array( new WP_Error( 'zdz_llm_model', 'No Ai model is set for this yet.' ) );
		$this->assertSame( 'No Ai model is set for this yet.', $this->open()['message'] );
	}

	/** @dataProvider not_now */
	public function test_an_estimate_that_is_not_open_is_not_written_about( array $row, string $say ): void {
		$id = $this->estimate( $row );
		foreach ( array( 'email', 'text', 'call' ) as $kind ) {
			$this->assertStringContainsString( $say, $this->open( $kind, false, self::ALEX, $id )['message'] );
		}
		$this->assertSame( array(), $this->ai->asked );
	}

	public static function not_now(): array {
		return array(
			'accepted'  => array( array( 'accepted_at' => '2026-01-06 10:00:00' ), 'was accepted' ),
			'converted' => array( array( 'status' => 'converted' ), 'was accepted' ),
			'void'      => array( array( 'status' => 'void' ), 'not an open one' ),
			'invoice'   => array( array( 'doc_type' => 'invoice' ), 'Only an estimate' ),
		);
	}

	public function test_a_customer_who_said_no_is_not_written_to_again(): void {
		$this->db->insert( 'wp_zest_followups', array( 'estimate_id' => $this->est, 'state' => 'done', 'answer' => 'reached', 'declined' => 1, 'sent_to' => self::ALEX, 'sent_at' => zdz_test_reach_ago( 1 ), 'answered_at' => zdz_test_reach_ago( 1 ) ) );
		$this->assertStringContainsString( 'Reopen it first', $this->open()['message'] );
		$this->assertStringContainsString( 'Reopen it first', $this->open( 'call' )['message'] );
	}

	public function test_only_whoever_may_follow_it_up_and_only_while_it_is_on(): void {
		foreach ( array( self::JORDAN, self::RILEY, 0 ) as $uid ) {
			$r = $this->open( 'call', false, $uid );
			$this->assertSame( array( false, 403 ), array( $r['ok'], $r['status'] ?? 0 ) );
		}
		$this->assertTrue( $this->open( 'call', false, self::CASEY )['ok'] );
		$this->db->insert( 'wp_zest_followups', array( 'estimate_id' => $this->est, 'state' => 'open', 'sent_by' => self::CASEY, 'sent_to' => self::JORDAN, 'sent_at' => zdz_test_reach_ago( 1 ) ) );
		$this->assertTrue( $this->open( 'call', false, self::JORDAN )['ok'], 'the person asked to follow it up' );
		$this->assertFalse( ZEST_Reach_Ajax::open( 999, self::CASEY, 'call', false )['ok'] );
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		ZEST_Follow_Clock::reset();
		$this->assertStringContainsString( 'switched off', $this->open( 'call' )['message'] );
	}

	/* ── forty a day, whatever fails ─────────────────────────────────────── */

	public function test_the_days_drafts_count_the_ones_that_failed(): void {
		$add = function ( int $n, string $at ) {
			for ( $i = 0; $i < $n; $i++ ) {
				$this->db->insert( 'wp_zest_reach', array( 'user_id' => self::ALEX, 'kind' => 'text', 'body' => '', 'ai_body' => '', 'model' => 'reserved', 'created_at' => $at ) );
			}
		};
		$noon              = (int) strtotime( gmdate( 'Y-m-d' ) . ' 12:00:00 UTC' );
		ZEST_Reach::$now   = $noon;
		$add( 60, gmdate( 'Y-m-d H:i:s', $noon - 86400 ) );
		$add( 39, gmdate( 'Y-m-d H:i:s', $noon - 60 ) );
		$this->ai->answers = array( new WP_Error( 'zdz_llm_unreachable', 'x' ) );
		$this->assertStringContainsString( 'busy', $this->open()['message'] );
		$r = $this->open();
		$this->assertStringContainsString( '40 drafts', $r['message'], 'the one that failed was the fortieth' );
		$this->assertCount( 1, $this->ai->asked );
		$this->open( 'email', false, self::CASEY );
		$this->assertCount( 2, $this->ai->asked, 'another person has their own forty' );
		$this->assertTrue( $this->open( 'call' )['ok'], 'a call is no draft' );
	}

	/* ── never alike ─────────────────────────────────────────────────────── */

	public function test_a_draft_like_another_is_written_once_more_and_told_what_to_avoid(): void {
		$this->drafted();
		$two = $this->estimate( array( 'customer_name' => 'Robin Sample', 'billing_doc_id' => '502', 'billing_doc_num' => '1002' ) );
		$this->ai->answers = array( array( 'subject' => 'Estimate 1002', 'body' => 'Something new here.' ), array( 'subject' => 'Your widgets', 'body' => 'A fresh start.' ) );
		$r = $this->open( 'email', false, self::ALEX, $two );
		$this->assertSame( array( 'Your widgets', array( 'compared' => 1, 'retried' => true, 'close' => false ) ), array( $r['subject'], $r['unique'] ) );
		$last = $this->ai->told( 2 );
		$this->assertStringContainsString( 'Subject: "Estimate #" / Opening: "Any questions on it?"', $last );
		$this->assertStringNotContainsString( 'Morgan', $last, 'nobody else\'s name' );
	}

	public function test_a_draft_still_like_another_goes_only_once_it_is_changed(): void {
		$first = $this->drafted();
		$this->set( $first, array( 'to_addr' => '', 'state' => 'draft' ) );
		$two = $this->estimate( array( 'customer_name' => 'Robin Sample', 'customer_email' => 'robin@example.com', 'billing_doc_id' => '502', 'billing_doc_num' => '1002' ) );
		$r   = $this->open( 'email', false, self::ALEX, $two );
		$this->assertTrue( $r['unique']['close'] );
		$same = ZEST_Reach_Ajax::send( $r['draft_id'], self::ALEX, $r['subject'], str_replace( ' ', '  ', $r['body'] ), false );
		$this->assertStringContainsString( 'too close to another', $same['message'], 'more spaces are no change' );
		$this->assertSame( array(), $this->mail );
		$this->assertTrue( $this->send( $r['draft_id'] )['ok'] );
	}

	public function test_try_another_stays_away_from_this_estimates_own_drafts(): void {
		$this->drafted();
		$this->ai->answers = array( array( 'subject' => 'A new one', 'body' => 'Quite different.' ) );
		$this->open( 'email', true );
		$this->assertStringContainsString( 'Opening: "Any questions on it?"', $this->ai->told( 1 ) );
		$this->db->query( "UPDATE wp_zest_reach SET body = 'Typed by a person about 100 Oak St'" );
		$this->assertStringNotContainsString( 'Typed', implode( '', array_column( ZEST_Reach::others( 'email', 0, false ), 'body' ) ), 'only the Ai\'s own words are ever compared or quoted back' );
	}

	/* ── Send ────────────────────────────────────────────────────────────── */

	public function test_send_goes_to_the_address_held_now_with_the_words_as_read(): void {
		$id = $this->drafted();
		$this->db->query( "UPDATE wp_zest_estimates SET customer_email = 'new@example.com' WHERE id = " . $this->est );
		$_POST['to'] = 'someone@example.net';
		$r = ZEST_Reach_Ajax::send( $id, self::ALEX, "Estimate\r\n 1001\x07", "Hi  Morgan,\r\n\r\n<b>A</b> & \x07b\n", false );
		$this->assertSame( array( true, true, true, '', 'Emailed today' ), array( $r['ok'], $r['sent'], $r['logged'], $r['log_why'], $r['follow']['line'] ) );
		$this->assertSame( array( array( self::ALEX, array( 'app' => 'estimates', 'to' => 'new@example.com', 'subject' => 'Estimate 1001', 'body' => "Hi  Morgan,\n\n<b>A</b> & b" ) ) ), $this->mail );
		$d = ZEST_Reach::get( $id );
		$this->assertSame( array( 'sent', 'new@example.com', '1', "Hi  Morgan,\n\n<b>A</b> & b" ), array( $d['state'], $d['to_addr'], (string) $d['edited'], $d['body'] ) );
		$this->assertSame( 'Any questions on it?', explode( "\n", $d['ai_body'] )[2], 'the Ai\'s own words are kept apart' );
		$this->assertSame( array( 'email' ), $this->tries() );
		$this->assertStringContainsString( 'already sent', $this->send( $id )['message'] );
		$this->assertCount( 1, $this->mail );
	}

	/** @dataProvider refused_words */
	public function test_words_that_may_not_go( string $subject, string $body, string $say ): void {
		$id = $this->drafted();
		$r  = ZEST_Reach_Ajax::send( $id, self::ALEX, $subject, $body, false );
		$this->assertStringContainsString( $say, $r['message'] );
		$this->assertSame( array( array(), 'draft' ), array( $this->mail, $this->state( $id ) ) );
	}

	public static function refused_words(): array {
		return array(
			'no subject'  => array( " \n", 'x', 'Write a subject' ), 'no message' => array( 'x', " \n ", 'Write a subject' ),
			'a long one'  => array( str_repeat( 'x', 201 ), 'x', 'at most 200' ), 'a longer one' => array( 'x', str_repeat( 'é', 10001 ), 'at most 10,000' ),
			'a gap'       => array( 'x', 'Hi [Name],', '[bracketed]' ), 'a code' => array( 'x', 'Hi ⟦c:12⟧', 'hidden code' ),
		);
	}

	public function test_a_draft_is_its_writers_and_lasts_a_day(): void {
		$id = $this->drafted();
		foreach ( array( self::JORDAN, self::CASEY ) as $uid ) {
			$this->assertStringContainsString( 'can no longer be sent', $this->send( $id, false, $uid )['message'] );
		}
		$this->assertStringContainsString( 'can no longer be sent', $this->send( 999 )['message'] );
		ZEST_Reach::$now = time() + ZEST_Reach::DRAFT_LIFE_S + 5;
		$this->assertStringContainsString( 'can no longer be sent', $this->send( $id )['message'] );
		ZEST_Reach::$now = null;
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZEST_Access_Requests::REVOKED ] = array( 'row:' . $this->est => 1 );
		$this->assertSame( 403, $this->send( $id )['status'], 'their access was removed since' );
		$this->ai->answers = array( array( 'body' => 'Hi Morgan.' ) );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZEST_Access_Requests::REVOKED ] = array();
		$this->assertStringContainsString( 'can no longer be sent', $this->send( (int) $this->open( 'text' )['draft_id'] )['message'], 'a text is not an email' );
		$this->assertSame( array(), $this->mail );
	}

	public function test_a_second_press_sends_nothing(): void {
		$id = $this->drafted();
		$this->answer = function () use ( $id ) {
			$r = $this->send( $id );   // pressed again while the first is on its way
			$this->assertSame( array( false, true, false ), array( $r['ok'], $r['unsure'], $r['settle'] ) );
			$this->assertStringContainsString( 'already going out', $r['message'] );
			return array( 'ok' => true );
		};
		$this->assertTrue( $this->send( $id )['ok'] );
		$this->assertCount( 1, $this->mail );
		$this->assertFalse( ZEST_Reach::claim( $id, 'x@example.com' ), 'the claim itself is one update' );
	}

	public function test_two_drafts_of_one_estimate_at_once_never_both_go(): void {
		$a = $this->drafted();
		$b = $this->drafted();
		$this->answer = function () use ( $b ) {
			$r = $this->send( $b );
			$this->assertStringContainsString( 'Another email for this estimate', $r['message'] );
			$this->assertArrayNotHasKey( 'settle', $r, 'it is still going: not theirs to settle yet' );
			return array( 'ok' => true );
		};
		$this->assertTrue( $this->send( $a )['ok'] );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( 'draft', $this->state( $b ), 'put back: nothing went' );
	}

	public function test_a_second_email_within_a_day_only_on_the_persons_say(): void {
		$this->send( $this->drafted() );
		$id = $this->drafted();
		$this->assertStringContainsString( 'less than a day ago', $this->open()['heads_up'], 'said before Send, too' );
		$r = $this->send( $id );
		$this->assertSame( array( false, true, 'draft' ), array( $r['ok'], $r['recent'], $this->state( $id ) ) );
		$this->assertTrue( $this->send( $id, true )['ok'], '"Send another anyway"' );
		$this->assertCount( 2, $this->mail );

		$other = $this->estimate( array( 'billing_doc_id' => '502', 'billing_doc_num' => '1002', 'customer_email' => 'Morgan@Example.com' ) );
		$o     = (int) $this->open( 'email', false, self::ALEX, $other )['draft_id'];
		$this->assertTrue( $this->send( $o )['recent'] ?? false, 'the same address from another estimate counts' );
		$this->db->query( "UPDATE wp_zest_reach SET sent_at = '" . zdz_test_reach_ago( 1, 5 ) . "' WHERE sent_at IS NOT NULL" );
		$this->assertTrue( $this->send( $o )['ok'], 'a day later it does not' );
	}

	public function test_an_email_recorded_by_hand_counts_and_a_reply_does_not(): void {
		$tap = ZEST_Reach_Ajax::tap( $this->est, self::ALEX, 'email', '0' );
		$this->assertTrue( $tap['ok'], (string) ( $tap['message'] ?? '' ) );
		$this->assertTrue( ZEST_Reach::mailed_recently( $this->est ) );
		$b = $this->estimate();
		ZEST_Followup_Ajax::answer( (array) ZEST_Access::row( $b ), self::ALEX, array( 'answer' => 'reached', 'outcome' => 'deciding', 'channel' => 'email', 'expect' => '0' ) );
		$this->assertFalse( ZEST_Reach::mailed_recently( $b ), 'they wrote to us' );
	}

	/* ── when it did not go, and when nobody knows ───────────────────────── */

	/** @dataProvider reasons */
	public function test_nothing_went_puts_the_draft_back( $answer, string $say ): void {
		$id           = $this->drafted();
		$this->answer = $answer;
		$r            = $this->send( $id );
		$this->assertSame( array( false, 'draft', array() ), array( $r['ok'], $this->state( $id ), $this->tries() ) );
		$this->assertStringContainsString( $say, $r['message'] );
		$this->assertNull( ZEST_Reach::get( $id )['sent_at'] );
	}

	public static function reasons(): array {
		return array(
			'no Email app'      => array( null, 'Sending from here is not available' ),
			'not connected'     => array( array( 'ok' => false, 'reason' => 'not-connected' ), 'Connect your email' ),
			'an unknown reason' => array( array( 'ok' => false, 'reason' => 'something new' ), 'could not be sent' ),
			'no reason'         => array( array(), 'could not be sent' ),
		);
	}

	/** @dataProvider unsure */
	public function test_what_may_have_gone_is_never_sent_again_and_its_owner_says( $answer ): void {
		$id           = $this->drafted();
		$this->answer = $answer;
		$r            = $this->send( $id );
		$this->assertSame( array( false, true, $id, 'unsure' ), array( $r['ok'], $r['unsure'], $r['draft_id'], $this->state( $id ) ) );
		$again = $this->send( $id, true );
		$this->assertSame( array( false, true ), array( $again['ok'], $again['settle'] ) );
		$this->assertCount( 1, $this->mail );
		$o = $this->open();
		$this->assertSame( array( true, $id, 'Estimate 1001' ), array( $o['settle'], $o['draft_id'], $o['subject'] ), 'asked about first, before another is written' );

		$this->assertFalse( ZEST_Reach_Ajax::settle( $id, self::CASEY, '1' )['ok'], 'nobody else says' );
		$this->assertFalse( ZEST_Reach_Ajax::settle( $id, self::ALEX, 'yes' )['ok'] );
		$s = ZEST_Reach_Ajax::settle( $id, self::ALEX, '1' );
		$this->assertSame( array( true, true, 'sent', array( 'email' ) ), array( $s['went'], $s['logged'], $this->state( $id ), $this->tries() ) );
		$this->assertStringContainsString( 'already recorded', ZEST_Reach_Ajax::settle( $id, self::ALEX, '0' )['message'] );
	}

	public static function unsure(): array {
		return array( 'it says so' => array( array( 'ok' => false, 'reason' => 'unsure' ) ), 'not an answer' => array( true ), 'words' => array( 'sent' ) );
	}

	public function test_a_request_that_died_is_asked_about_after_five_minutes(): void {
		$id = $this->drafted();
		ZEST_Reach::claim( $id, 'morgan@example.com' );
		$this->assertStringContainsString( 'still going out', $this->open()['message'] );
		$this->assertStringContainsString( 'still going out', ZEST_Reach_Ajax::settle( $id, self::ALEX, '1' )['message'] );
		ZEST_Reach::$now = time() + ZEST_Reach::SENDING_STALE_S + 5;
		$this->assertTrue( $this->open()['settle'] );
		$b = $this->db->insert( 'wp_zest_reach', array( 'estimate_id' => $this->est, 'user_id' => self::ALEX, 'kind' => 'email', 'state' => 'draft', 'body' => 'x', 'ai_body' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ? $this->db->insert_id : 0;
		$r = $this->send( $b );
		$this->assertSame( array( true, $id ), array( $r['settle'], $r['draft_id'] ), 'an earlier one of theirs may have gone: that one is asked about first' );
		$this->assertSame( array( 'ok' => true, 'went' => false ), ZEST_Reach_Ajax::settle( $id, self::ALEX, '0' ) );
		$this->assertSame( array( 'failed', array() ), array( $this->state( $id ), $this->tries() ) );
		$this->assertTrue( $this->send( $b )['ok'], 'and then this one goes' );
		$this->assertStringContainsString( 'nothing to settle', ZEST_Reach_Ajax::settle( $this->drafted(), self::ALEX, '1' )['message'] );
	}

	public function test_somebody_elses_that_may_have_gone_is_not_theirs_to_settle(): void {
		$id = $this->drafted();
		$this->set( $id, array( 'user_id' => (string) self::CASEY, 'state' => 'unsure', 'sent_at' => gmdate( 'Y-m-d H:i:s' ), 'subject' => 'Not yours to read' ) );
		$this->assertArrayNotHasKey( 'settle', $this->open(), 'a draft is still written' );
		$r = $this->send( $this->drafted() );
		$this->assertStringContainsString( 'may have gone', $r['message'] );
		$this->assertArrayNotHasKey( 'settle', $r );
		$this->assertStringNotContainsString( 'Not yours', (string) json_encode( $r ) );
	}

	public function test_an_email_that_went_is_sent_even_when_it_cannot_be_recorded(): void {
		$id             = $this->drafted();
		$this->db->busy = array( 'zest_fu_' . $this->est );
		$r              = $this->send( $id );
		$this->assertSame( array( true, true, false, null, 'sent' ), array( $r['ok'], $r['sent'], $r['logged'], $r['follow'], $this->state( $id ) ) );
		$this->assertStringContainsString( 'It went, but it was not recorded', $r['log_why'] );
	}

	public function test_the_send_button_says_why_it_is_not_ready(): void {
		$GLOBALS['zdz_test_filters']['zib_compose_plan'] = static function () {
			return array( 'ok' => false, 'reason' => 'not-connected' );
		};
		$this->assertFalse( ZEST_Reach_Ajax::send_state( self::ALEX )['ready'] );
		$this->assertStringContainsString( 'Connect your email', ZEST_Reach_Ajax::send_state( self::ALEX )['why'] );
		unset( $GLOBALS['zdz_test_filters']['zib_app_send'] );
		$s = ZEST_Reach_Ajax::send_state( self::ALEX );
		$this->assertSame( array( false, 'Send' ), array( $s['ready'], $s['label'] ) );
		$this->assertStringContainsString( 'Sending from here is not available', $s['why'] );
	}

	/* ── one press ───────────────────────────────────────────────────────── */

	public function test_one_press_records_a_try_on_what_the_screen_showed(): void {
		$r = ZEST_Reach_Ajax::tap( $this->est, self::ALEX, 'voicemail', '0' );
		$this->assertSame( array( true, 'waiting', 'Left a message today' ), array( $r['ok'], $r['follow']['stage'], $r['follow']['line'] ) );
		$this->assertArrayNotHasKey( 'id', $r );
		$this->assertSame( 'changed', ZEST_Reach_Ajax::tap( $this->est, self::ALEX, 'call', '0' )['code'], 'drawn before the last one' );
		$this->assertTrue( ZEST_Reach_Ajax::tap( $this->est, self::ALEX, 'call', $r['followup']['token'] )['ok'] );
		$this->assertSame( array( 'voicemail', 'call' ), $this->tries() );
		$this->assertFalse( ZEST_Reach_Ajax::tap( $this->est, self::ALEX, 'in_person', '0' )['ok'], 'meeting them is no try' );
		$this->assertSame( 403, ZEST_Reach_Ajax::tap( $this->est, self::JORDAN, 'call', '0' )['status'] );
	}

	public function test_sent_it_after_open_in_mail_counts_for_the_address(): void {
		$id = $this->drafted();
		$this->assertTrue( ZEST_Reach_Ajax::tap( $this->est, self::ALEX, 'email', '0', $id )['ok'] );
		$d = ZEST_Reach::get( $id );
		$this->assertSame( array( 'sent', 'morgan@example.com' ), array( $d['state'], $d['to_addr'] ) );
		$this->assertTrue( ZEST_Reach::recent_sent( 999, 'MORGAN@example.com', 0 ) );
		$b = $this->drafted();
		$this->assertFalse( ZEST_Reach::mark_mailed( $b, self::JORDAN, $this->est, 'x@example.com' ), 'their own draft' );
		$this->assertFalse( ZEST_Reach::mark_mailed( $b, self::ALEX, 999, 'x@example.com' ), 'of this estimate' );
		$this->assertSame( 'draft', $this->state( $b ) );
	}
}
