<?php
/**
 * Where an open estimate stands in the business's follow-up rhythm (ZEST_Follow_Clock), and who is told
 * (ZEST_Follow_Lines, ZEST_Lists).
 *
 *   - the rhythm is the business's: five numbers of days in order, Core's where nothing valid is stored, off until an
 *     administrator turns it on;
 *   - age counts from the send or the newest answer, never from a try; the wait for the next follow-up starts again with
 *     every try; both in whole days of the site's calendar;
 *   - what is not known is never said: no "not opened" without the billing system's word;
 *   - a kept status is only ever raised, never on an accepted estimate, with the moment only when it is one;
 *   - the due list is kept, and forgotten the moment anything changes; two rows of one billing estimate are one;
 *   - other apps get words for whoever they ask about, the buttons only for the person asking and only where they may
 *     record a follow-up; the shared device gets nothing.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-reach-stubs.php';

final class EstimateFollowClockTest extends TestCase {

	const ALEX   = 61; // sales, AA: the estimates' salesperson
	const JORDAN = 62; // sales, JJ
	const SAM    = 63; // operator, SS: types estimates in
	const RILEY  = 64; // the shared device
	const CASEY  = 65; // owner, CC

	const TODAY = '2026-06-30';

	/** @var ZDZ_Test_EstFu_DB */
	private $db;
	private $bills = 500;

	protected function setUp(): void {
		$this->db = zdz_test_reach_people( array(
			self::ALEX => array( 'zdz_sales', 'AA' ), self::JORDAN => array( 'zdz_sales', 'JJ' ), self::SAM => array( 'zdz_operator', 'SS' ),
			self::RILEY => array( 'zdz_general', 'RR' ), self::CASEY => array( 'zdz_owner', 'CC' ),
		) );
	}

	protected function tearDown(): void {
		zdz_test_reach_teardown();
	}

	/** stage() for an estimate sent $sent days before TODAY, with Core's rhythm. */
	private static function step( int $sent, array $in = array(), ?array $rhythm = null ): array {
		$day = static function ( int $n ): string {
			return ZEST_Follow_Clock::add_days( self::TODAY, -$n );
		};
		foreach ( array( 'touch_on', 'answer_on', 'replied_on' ) as $k ) {
			if ( isset( $in[ $k ] ) && is_int( $in[ $k ] ) ) {
				$in[ $k ] = $day( $in[ $k ] );
			}
		}
		return ZEST_Follow_Clock::stage( $in + array( 'sent' => $day( $sent ), 'signal' => 'viewed' ), self::TODAY, $rhythm ?? ZEST_Follow_Clock::DEFAULTS );
	}

	private static function short( array $s ): array {
		return array( $s['stage'], $s['due'], $s['on_list'], $s['line'] );
	}

	/* ── the rhythm ──────────────────────────────────────────────────────── */

	public function test_the_rhythm_is_five_whole_numbers_in_order_or_cores(): void {
		$core = ZEST_Follow_Clock::DEFAULTS;
		$this->assertSame( $core, ZEST_Follow_Clock::valid_days( array() ) );
		$this->assertSame( array( 'not_opened' => 1, 'due' => 2 ) + $core, ZEST_Follow_Clock::valid_days( array( 'not_opened' => '1', 'due' => 2 ) ), 'a missing one is Core\'s' );
		foreach ( array(
			'not a number'       => array( 'due' => 'soon' ),
			'not whole'          => array( 'due' => 2.5 ),
			'nothing at all'     => array( 'due' => 0 ),
			'negative'           => array( 'due' => -3 ),
			'yes'                => array( 'due' => true ),
			'a list'             => array( 'due' => array( 3 ) ),
			'more than a year'   => array( 'older' => 366 ),
			'due after resting'  => array( 'due' => 14, 'rest' => 14 ),
			'nudge after resting' => array( 'not_opened' => 20 ),
			'last before rest'   => array( 'rest' => 30 ),
			'older before last'  => array( 'older' => 30 ),
		) as $why => $bad ) {
			$this->assertNull( ZEST_Follow_Clock::valid_days( $bad ), $why );
			$this->assertNull( ZEST_Follow_Clock::clean( array( 'enabled' => true ) + $bad ), $why );
		}
		$this->assertNull( ZEST_Follow_Clock::clean( 'on' ) );
		$this->assertSame( array( 'enabled' => false ) + $core, ZEST_Follow_Clock::clean( array() ) );
	}

	public function test_it_is_off_until_it_is_turned_on_and_a_broken_one_reads_as_cores_days(): void {
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array( 'enabled' => '1', 'due' => 'soon' );
		ZEST_Follow_Clock::reset();
		$this->assertSame( array( 'enabled' => true ) + ZEST_Follow_Clock::DEFAULTS, ZEST_Follow_Clock::rhythm() );
		unset( $GLOBALS['zdz_test_options']['zest_follow_rhythm'] );
		ZEST_Follow_Clock::reset();
		$this->assertFalse( ZEST_Follow_Clock::on() );

		$GLOBALS['zdz_test_filters']['zest_follow_rhythm'] = static function ( $r ) {
			return array( 'enabled' => true, 'due' => 8 ) + $r;
		};
		ZEST_Follow_Clock::reset();
		$this->assertSame( array( true, 8 ), array( ZEST_Follow_Clock::on(), ZEST_Follow_Clock::rhythm()['due'] ) );
		$GLOBALS['zdz_test_filters']['zest_follow_rhythm'] = static function ( $r ) {
			return array( 'enabled' => true, 'due' => 700 ) + $r;
		};
		ZEST_Follow_Clock::reset();
		$this->assertFalse( ZEST_Follow_Clock::on(), 'an answer that is no rhythm leaves the stored one' );
	}

	/* ── the steps ───────────────────────────────────────────────────────── */

	/** @dataProvider steps */
	public function test_each_step( int $sent, array $in, string $stage, bool $due, bool $on_list, string $line ): void {
		$this->assertSame( array( $stage, $due, $on_list, $line ), self::short( self::step( $sent, $in ) ) );
	}

	public static function steps(): array {
		$text = array( 'touch_kind' => 'try', 'touch_how' => 'text' );
		return array(
			'never sent'                      => array( 0, array( 'sent' => '' ), 'draft', false, false, '' ),
			'the billing system says draft'   => array( 4, array( 'signal' => 'draft' ), 'draft', false, false, '' ),
			'sent today, opened'              => array( 0, array(), 'waiting', false, true, 'Sent today · opened' ),
			'sent, not opened yet'            => array( 1, array( 'signal' => 'sent' ), 'waiting', false, true, 'Sent yesterday · not opened yet' ),
			'not opened for two days'         => array( 2, array( 'signal' => 'sent' ), 'unopened', true, true, 'Sent 2 days ago, not opened · ask them to check spam' ),
			'not opened, texted since'        => array( 6, array( 'signal' => 'sent', 'touch_on' => 1 ) + $text, 'waiting', false, true, 'Texted yesterday · not opened yet' ),
			'not opened, texted long ago'     => array( 9, array( 'signal' => 'sent', 'touch_on' => 5 ) + $text, 'unopened', true, true, 'Not opened · Texted 5 days ago · ask them to check spam' ),
			'opened, the day before it is due' => array( 6, array(), 'waiting', false, true, 'Sent 6 days ago · opened' ),
			'opened and quiet'                => array( 7, array(), 'due', true, true, 'Opened, no answer in 7 days · follow up' ),
			'not known whether opened'        => array( 7, array( 'signal' => '' ), 'due', true, true, 'Sent 7 days ago, no answer · follow up' ),
			'not known, still early'          => array( 4, array( 'signal' => '' ), 'waiting', false, true, 'Sent 4 days ago' ),
			'a try starts the wait again'     => array( 12, array( 'touch_on' => 4 ) + $text, 'waiting', false, true, 'Texted 4 days ago' ),
			'... until it is due again'       => array( 12, array( 'touch_on' => 7 ) + $text, 'due', true, true, 'Texted 7 days ago, no answer · follow up' ),
			'the day before it rests'         => array( 13, array( 'touch_on' => 2, 'touch_kind' => 'try', 'touch_how' => 'call' ), 'waiting', false, true, 'Tried to call 2 days ago' ),
			'it rests, whatever was tried'    => array( 14, array( 'touch_on' => 2 ) + $text, 'resting', false, false, 'No answer in 14 days · resting until Jul 16' ),
			'the last check'                  => array( 30, array(), 'last_check', true, true, 'No answer in 30 days · last check: ready to go?' ),
			'the last check is done'          => array( 32, array( 'touch_on' => 1, 'touch_kind' => 'try', 'touch_how' => 'voicemail' ), 'last_done', false, true, 'Last check yesterday, no answer · older from Aug 27' ),
			'a try before it does not count'  => array( 32, array( 'touch_on' => 3 ) + $text, 'last_check', true, true, 'No answer in 32 days · last check: ready to go?' ),
			'older'                           => array( 90, array( 'touch_on' => 1 ) + $text, 'older', false, false, 'No answer since Apr 1' ),
			'older, another year'             => array( 200, array(), 'older', false, false, 'No answer since Dec 12, 2025' ),
			'an answer starts it all again'   => array( 50, array( 'answer_on' => 1, 'touch_on' => 1, 'touch_kind' => 'reached', 'touch_how' => 'call' ), 'waiting', false, true, 'Talked with them yesterday' ),
			'answered, quiet since'           => array( 50, array( 'answer_on' => 11, 'touch_on' => 11, 'touch_kind' => 'reached', 'touch_how' => 'email' ), 'due', true, true, 'Heard back by email 11 days ago, no answer · follow up' ),
			'reopened'                        => array( 90, array( 'answer_on' => 0, 'touch_on' => 0, 'touch_kind' => 'reopened' ), 'waiting', false, true, 'Reopened today' ),
			'recorded before it was sent'     => array( 1, array( 'answer_on' => 30, 'touch_on' => 30, 'touch_kind' => 'handled' ), 'waiting', false, true, 'Followed up May 31' ),
			'declined'                        => array( 5, array( 'declined' => true ), 'declined', false, false, '' ),
			'declined in the billing system'  => array( 5, array( 'signal' => 'declined' ), 'declined', false, false, '' ),
			'accepted here'                   => array( 5, array( 'closed' => true ), 'closed', false, false, '' ),
			'accepted there'                  => array( 5, array( 'signal' => 'customer_accepted' ), 'closed', false, false, '' ),
			'invoiced there'                  => array( 5, array( 'signal' => 'invoiced' ), 'closed', false, false, '' ),
		);
	}

	public function test_a_reply_is_answered_first_and_not_for_ever(): void {
		$r = array( 'signal' => 'replied' );
		$this->assertSame( array( 'replied', true, true, 'Replied on the estimate · answer them' ), self::short( self::step( 2, $r + array( 'replied_on' => 0 ) ) ) );
		$this->assertSame( 'waiting', self::step( 9, $r + array( 'replied_on' => 2, 'touch_on' => 1, 'touch_kind' => 'try', 'touch_how' => 'call' ) )['stage'], 'something was recorded since' );
		$this->assertSame( 'replied', self::step( 9, $r + array( 'replied_on' => 1, 'replied_open' => true, 'touch_on' => 1, 'touch_kind' => 'try' ) )['stage'], 'the same day, the reply came after' );
		$this->assertSame( 'waiting', self::step( 9, $r + array( 'replied_on' => 1, 'replied_open' => false, 'touch_on' => 1, 'touch_kind' => 'try' ) )['stage'], 'the same day, it was answered after' );
		$this->assertSame( 'replied', self::step( 100, $r + array( 'replied_on' => 89 ) )['stage'] );
		$this->assertSame( 'older', self::step( 100, $r + array( 'replied_on' => 90 ) )['stage'], 'an old reply nobody recorded' );
		$this->assertSame( 'replied', self::step( 13, $r )['stage'], 'the day it came is not known: until it would rest' );
		$this->assertSame( 'resting', self::step( 14, $r )['stage'] );
		$this->assertSame( 'waiting', self::step( 1, $r + array( 'replied_on' => 3 ) )['stage'], 'the estimate was sent again after the reply' );
	}

	public function test_a_business_with_its_own_days_gets_its_own_steps(): void {
		$own = array( 'not_opened' => 1, 'due' => 1, 'rest' => 2, 'last_check' => 3, 'older' => 4 );
		$this->assertSame( array( 'waiting', 'due', 'resting', 'last_check', 'older' ), array_map( static function ( $n ) use ( $own ) {
			return self::step( $n, array(), $own )['stage'];
		}, array( 0, 1, 2, 3, 4 ) ) );
		$this->assertSame( 'Opened, no answer in 1 day · follow up', self::step( 1, array(), $own )['line'] );
		$this->assertSame( '2026-07-01', self::step( 2, array(), $own )['back_on'] );
	}

	public function test_days_are_whole_days_of_the_calendar(): void {
		$this->assertSame( 1, ZEST_Follow_Clock::days( '2026-03-07', '2026-03-08' ) );
		$this->assertSame( 30, ZEST_Follow_Clock::days( '2026-10-15', '2026-11-14' ), 'over a clock change' );
		$this->assertSame( 0, ZEST_Follow_Clock::days( '2026-03-08', '2026-03-07' ), 'never negative' );
		$this->assertSame( 0, ZEST_Follow_Clock::days( '', '2026-03-07' ) );
		$this->assertSame( '2028-02-29', ZEST_Follow_Clock::add_days( '2028-02-28', 1 ) );
		$this->assertSame( '', ZEST_Follow_Clock::add_days( 'soon', 1 ) );
		$this->assertSame( array( '2026-01-05', '', '' ), array( ZEST_Follow_Clock::ymd( ' 2026-01-05 10:00:00' ), ZEST_Follow_Clock::ymd( '0000-00-00 00:00:00' ), ZEST_Follow_Clock::ymd( '5 Jan' ) ) );
		$words = static function ( string $d, bool $plain = false ): string {
			return ZEST_Follow_Clock::day_words( $d, self::TODAY, $plain );
		};
		$this->assertSame( array( 'today', 'yesterday', '13 days ago', 'Jun 16', 'Jul 2', '' ), array( $words( '2026-06-30' ), $words( '2026-06-29' ), $words( '2026-06-17' ), $words( '2026-06-16' ), $words( '2026-07-02' ), $words( '' ) ) );
		$this->assertSame( 'Jun 30', $words( '2026-06-30', true ) );
	}

	public function test_a_date_is_written_the_business_way(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => 'GB' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( '3 Dec', '3 Dec 2025' ), array( ZEST_Follow_Clock::date_words( '2026-12-03' ), ZEST_Follow_Clock::date_words( '2025-12-03', true ) ) );
	}

	public function test_no_line_has_a_long_dash_or_names_a_provider(): void {
		foreach ( self::steps() as $s ) {
			$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]|fresh|nutshell/iu', $s[5] );
		}
	}

	/* ── from the rows ───────────────────────────────────────────────────── */

	/** One sent estimate of Alex's, sent $sent days ago, with a billing id of its own (501, 502, ...). */
	private function estimate( int $sent, array $over = array() ): int {
		return $this->db->estimate( $over + array( 'billing_doc_id' => (string) ( ++$this->bills ), 'created_by' => self::SAM, 'status' => 'sent', 'sent_at' => zdz_test_reach_ago( $sent ), 'created_at' => zdz_test_reach_ago( $sent + 1 ), 'billing_status' => 3 ) );
	}

	private function stand( int $id ): array {
		return ZEST_Follow_Clock::for_rows( array( (array) ZEST_Access::row( $id ) ) )[ $id ] ?? array();
	}

	private function fu( int $est, array $over ): void {
		$this->db->insert( 'wp_zest_followups', $over + array( 'estimate_id' => $est, 'state' => 'tried', 'sent_by' => 0, 'sent_to' => self::ALEX, 'sent_at' => zdz_test_reach_ago( 1 ) ) );
	}

	private static function tries( ...$t ): string {
		return (string) json_encode( array_map( static function ( $x ) {
			return array( 'at' => $x[0], 'by' => self::ALEX, 'channel' => $x[1], 'note' => '' );
		}, $t ) );
	}

	public function test_the_status_is_read_through_the_business_map_first(): void {
		$this->assertSame( array( '', 'draft', 'sent', 'viewed', 'replied', 'customer_accepted', 'invoiced', '' ), array_map( array( 'ZEST_Follow_Clock', 'signal' ), array( 0, 1, 2, 3, 4, 5, 6, 7 ) ) );
		$GLOBALS['zdz_test_filters']['zdz_billing_estimate_status'] = static function () {
			return array( 4 => array( 'label' => 'Accepted', 'signal' => 'customer_accepted' ), 9 => array( 'label' => 'Seen', 'signal' => 'viewed' ) );
		};
		$this->assertSame( array( 'customer_accepted', 'viewed', 'sent' ), array_map( array( 'ZEST_Follow_Clock', 'signal' ), array( 4, 9, 2 ) ) );
	}

	public function test_a_row_and_its_follow_ups_become_one_step(): void {
		$id = $this->estimate( 10 );
		$s  = $this->stand( $id );
		$this->assertSame( array( 'due', '1001', 'viewed' ), array( $s['stage'], $s['number'], $s['signal'] ) );

		$this->fu( $id, array( 'try_notes' => self::tries( array( zdz_test_reach_ago( 3 ), 'call' ), array( zdz_test_reach_ago( 1 ), 'text' ) ) ) );
		$this->assertSame( 'Texted yesterday', $this->stand( $id )['line'], 'the newest try' );
		$this->fu( $id, array( 'state' => 'withdrawn', 'try_notes' => self::tries( array( zdz_test_reach_ago( 0 ), 'email' ) ) ) );
		$this->assertSame( 'Texted yesterday', $this->stand( $id )['line'], 'one taken back never happened' );
		$this->fu( $id, array( 'state' => 'done', 'answer' => 'reached', 'channel' => 'in_person', 'answered_at' => zdz_test_reach_ago( 0 ) ) );
		$this->assertSame( 'Met them today', $this->stand( $id )['line'] );
		$this->fu( $id, array( 'state' => 'done', 'answer' => 'reached', 'channel' => 'call', 'declined' => 1, 'answered_at' => zdz_test_reach_ago( 0 ) ) );
		$this->assertSame( 'declined', $this->stand( $id )['stage'] );
		$this->db->query( "UPDATE wp_zest_followups SET declined = 0, reopened_at = '" . gmdate( 'Y-m-d H:i:s' ) . "' WHERE declined = 1" );
		$this->assertSame( 'Reopened today', $this->stand( $id )['line'] );
	}

	public function test_two_tries_in_one_second_read_as_the_later_one(): void {
		$id = $this->estimate( 5 );
		$at = zdz_test_reach_ago( 0 );
		$this->fu( $id, array( 'try_notes' => self::tries( array( $at, 'call' ), array( $at, 'voicemail' ) ) ) );
		$this->assertSame( 'Left a message today', $this->stand( $id )['line'] );
	}

	public function test_what_went_out_without_a_status_is_not_called_unopened(): void {
		$this->assertSame( 'Sent 10 days ago, no answer · follow up', $this->stand( $this->estimate( 10, array( 'billing_status' => 1 ) ) )['line'], 'sent by this app; the status was not read since' );
		$own = $this->estimate( 9, array( 'sent_at' => null, 'status' => 'created', 'billing_status' => 2, 'billing_status_at' => zdz_test_reach_ago( 6 ) ) );
		$this->assertSame( 'Sent 6 days ago, not opened · ask them to check spam', $this->stand( $own )['line'], 'sent from the billing system: from the day it was noticed' );
		$old = $this->estimate( 9, array( 'sent_at' => null, 'status' => 'created', 'billing_status' => 3, 'billing_status_at' => null ) );
		$this->assertSame( 10, $this->stand( $old )['age'], 'or, when that is not known, from the day it was made' );
		$this->assertSame( 'draft', $this->stand( $this->estimate( 9, array( 'sent_at' => null, 'status' => 'created', 'billing_status' => 1 ) ) )['stage'] );
	}

	public function test_a_reply_answered_the_same_day_to_the_second(): void {
		$id = $this->estimate( 6, array( 'billing_status' => 4, 'billing_status_at' => zdz_test_reach_ago( 0, 30 ) ) );
		$this->fu( $id, array( 'try_notes' => self::tries( array( zdz_test_reach_ago( 0, 40 ), 'text' ) ) ) );
		$this->assertSame( 'replied', $this->stand( $id )['stage'], 'texted at 10, the reply at 20: still to answer' );
		$this->db->query( "UPDATE wp_zest_followups SET try_notes = '" . self::tries( array( zdz_test_reach_ago( 0, 20 ), 'text' ) ) . "'" );
		$this->assertNotSame( 'replied', $this->stand( $id )['stage'] );
	}

	public function test_two_rows_of_one_billing_estimate_are_one_estimate(): void {
		$first  = $this->estimate( 30 );
		$second = $this->estimate( 11, array( 'billing_doc_id' => '501' ) );
		$this->assertSame( 11, $this->stand( $first )['age'], 'the newest send of either' );
		$this->assertSame( array( $second ), ZEST_Follow_Clock::due_ids() );
		$this->db->query( "UPDATE wp_zest_estimates SET status = 'accepted', accepted_at = '" . zdz_test_reach_ago( 0 ) . "' WHERE id = " . $first );
		ZEST_Follow_Clock::forget_due();
		$this->assertSame( 'closed', $this->stand( $second )['stage'], 'accepted on one is accepted' );
		$this->assertSame( array(), ZEST_Follow_Clock::due_ids() );
	}

	public function test_a_later_row_of_a_billing_estimate_starts_no_clock_and_repeats_no_reply(): void {
		$first = $this->estimate( 6, array( 'billing_status' => 4, 'billing_status_at' => zdz_test_reach_ago( 2 ) ) );
		$this->fu( $first, array( 'try_notes' => self::tries( array( zdz_test_reach_ago( 1 ), 'text' ) ) ) );
		$row   = array( 'billing_doc_id' => '501', 'status' => 'created', 'sent_at' => null, 'billing_status' => 1, 'billing_status_at' => null );
		$later = $this->estimate( 0, $row );
		$s     = $this->stand( $later );
		$this->assertSame( array( 6, 'replied' ), array( $s['age'], $s['signal'] ), 'a row made today is the estimate that went out six days ago' );

		$this->db->query( "UPDATE wp_zest_estimates SET billing_status = 4, billing_status_at = '" . zdz_test_reach_ago( 0 ) . "' WHERE id = " . $later );
		$this->assertSame( 'Texted yesterday', $this->stand( $first )['line'], 'the later row is only seen at that status today: the reply, two days old, was answered yesterday' );
		$this->assertSame( ZEST_Follow_Clock::siblings( array( '501' ) )['501']['noticed'], zdz_test_reach_ago( 2 ) );

		$this->db->query( 'UPDATE wp_zest_estimates SET billing_status = 6 WHERE id = ' . $first );
		$this->assertSame( 'closed', $this->stand( $later )['stage'], 'invoiced, whichever row says so' );
		$this->assertSame( array( 'sent', 'closed' ), array_keys( ZEST_Follow_Clock::siblings( array( (string) ZEST_Access::row( $this->estimate( 3 ) )['billing_doc_id'] ) )['503'] ), 'one row: it speaks for itself' );
	}

	public function test_an_invoice_and_a_test_estimate_are_not_asked_about(): void {
		$inv = $this->estimate( 5, array( 'doc_type' => 'invoice' ) );
		$this->assertSame( array(), $this->stand( $inv ) );
		$row = (array) ZEST_Access::row( $this->estimate( 5 ) );
		$this->assertCount( 1, ZEST_Follow_Clock::for_rows( array( $row ) ) );
		$this->assertSame( array(), ZEST_Follow_Clock::for_rows( array( array( 'pv_test' => 9 ) + $row ) ), 'a Privacy View account\'s test' );
		$this->assertSame( array(), ZEST_Follow_Clock::for_rows( array( array( 'pv_removed_at' => '2026-01-01 00:00:00' ) + $row ) ), 'a removed one' );
	}

	/* ── what is due ─────────────────────────────────────────────────────── */

	public function test_the_due_list_is_kept_and_forgotten_when_anything_changes(): void {
		$due = $this->estimate( 10 );
		$this->estimate( 1 );
		$this->assertSame( array( $due ), ZEST_Follow_Clock::due_ids() );
		$this->db->log = array();
		$this->assertSame( array( $due ), ZEST_Follow_Clock::due_ids() );
		$this->assertSame( array(), $this->db->log, 'kept: the second ask reads nothing' );

		$r = ZEST_Followup_Ajax::answer( (array) ZEST_Access::row( $due ), self::ALEX, array( 'answer' => 'tried', 'channel' => 'call', 'expect' => '0' ) );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array(), ZEST_Follow_Clock::due_ids(), 'a try: no longer due' );

		$GLOBALS['zdz_test_transients']['zest_fu_due_ids'] = array( 'day' => '2020-01-01', 'ids' => array( 99 ) );
		$this->assertSame( array(), ZEST_Follow_Clock::due_ids(), 'yesterday\'s list is not today\'s' );
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		$GLOBALS['zdz_test_transients']['zest_fu_due_ids'] = array( 'day' => gmdate( 'Y-m-d' ), 'ids' => array( $due ) );
		ZEST_Follow_Clock::reset();
		$this->assertSame( array(), ZEST_Follow_Clock::due_ids(), 'switched off' );
	}

	/* ── the billing system's status, kept ───────────────────────────────── */

	private function keep( int $id, $status ): int {
		return ZEST_Follow_Clock::keep_status( array( (array) ZEST_Access::row( $id ) ), array( 'id' => 501, 'status' => $status ) );
	}

	private function kept( int $id ): array {
		$r = (array) ZEST_Access::row( $id );
		return array( (int) $r['billing_status'], null !== $r['billing_status_at'] );
	}

	public function test_a_status_is_only_ever_raised_with_the_moment_it_was_noticed(): void {
		$id = $this->estimate( 2, array( 'billing_status' => 2 ) );
		$this->assertSame( 1, $this->keep( $id, 3 ) );
		$this->assertSame( array( 3, true ), $this->kept( $id ) );
		$this->assertSame( array( 0, 0 ), array( $this->keep( $id, 3 ), $this->keep( $id, 2 ) ), 'the same, or an older copy: nothing' );
		$this->assertSame( array( 0, 0, 0 ), array( $this->keep( $id, 5 ), $this->keep( $id, 9 ), $this->keep( $id, 'viewed' ) ), 'an acceptance is its own record; an unknown one says nothing' );
		$this->assertSame( 1, $this->keep( $id, 4 ) );
		$this->assertSame( 'replied', $this->stand( $id )['stage'] );
		$this->db->query( "UPDATE wp_zest_estimates SET accepted_at = '2026-01-06 10:00:00', billing_status = 2 WHERE id = " . $id );
		$this->assertSame( 0, $this->keep( $id, 3 ), 'accepted' );
	}

	public function test_the_first_look_at_an_older_estimate_keeps_no_moment(): void {
		$old = $this->estimate( 20, array( 'billing_status' => 1 ) );
		$this->assertSame( 1, $this->keep( $old, 4 ) );
		$this->assertSame( array( 4, false ), $this->kept( $old ), 'nobody knows when they replied' );
		$this->assertSame( 'resting', $this->stand( $old )['stage'], 'so an old reply does not come up as today\'s' );
		$new = $this->estimate( 0, array( 'billing_status' => 1, 'created_at' => zdz_test_reach_ago( 0 ) ) );
		$this->keep( $new, 3 );
		$this->assertSame( array( 3, true ), $this->kept( $new ), 'sent today: it was opened today' );

		$draft = $this->estimate( 30, array( 'billing_status' => 1, 'sent_at' => null, 'status' => 'created' ) );
		$this->assertSame( 1, $this->keep( $draft, 1 ), 'seen as a draft: the next change is a moment' );
		$this->assertSame( 0, $this->keep( $draft, 1 ) );
		$this->keep( $draft, 2 );
		$this->assertSame( array( 2, true ), $this->kept( $draft ) );
		$this->assertSame( 'Sent today · not opened yet', $this->stand( $draft )['line'] );
	}

	public function test_nothing_is_kept_while_it_is_off_or_before_the_upgrade(): void {
		$id = $this->estimate( 2, array( 'billing_status' => 2 ) );
		$GLOBALS['zdz_test_options']['zest_db_version'] = '1.28.0';
		$this->assertSame( 0, $this->keep( $id, 3 ) );
		$this->assertStringNotContainsString( 'billing_status_at', ZEST_Follow_Clock::cols() );
		$GLOBALS['zdz_test_options']['zest_db_version']    = '1.29.0';
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		ZEST_Follow_Clock::reset();
		$this->assertSame( 0, $this->keep( $id, 3 ) );
	}

	/** The watch reads these from the billing system: id => what it says of the estimate. */
	private static function billing( array $said ): void {
		ZEST_Accept_Watch::$transport = static function () use ( $said ) {
			$list = array();
			foreach ( $said as $id => $est ) {
				$list[] = array( 'id' => $id ) + $est;
			}
			return array( 'response' => array( 'result' => array( 'estimates' => $list ) ) );
		};
	}

	public function test_the_acceptance_watch_keeps_what_it_read_and_records_an_acceptance_with_nothing_set_up(): void {
		$open = $this->estimate( 2, array( 'billing_status' => 2 ) );
		$won  = $this->estimate( 4, array( 'billing_status' => 3 ) );
		$GLOBALS['zdz_test_transients']['zest_fu_due_ids'] = array( 'day' => gmdate( 'Y-m-d' ), 'ids' => array( $won ) );
		self::billing( array( 501 => array( 'status' => 3 ), 502 => array( 'status' => 5 ), 999 => array( 'status' => 5 ) ) );
		$this->assertSame( array( 'read' => 2, 'stamped' => 1 ), ZEST_Accept_Watch::run() );
		$this->assertSame( array( 3, true ), $this->kept( $open ) );
		$this->assertArrayNotHasKey( 'zest_fu_due_ids', $GLOBALS['zdz_test_transients'], 'an accepted estimate is no longer due' );
		$this->assertSame( 0, ZEST_Accept_Watch::run()['stamped'], 'once' );
		ZEST_Accept_Watch::$transport = null;
	}

	public function test_a_site_may_read_a_status_its_own_way(): void {
		$this->estimate( 2, array( 'billing_status' => 2 ) );
		self::billing( array( 501 => array( 'status' => 5 ) ) );
		$GLOBALS['zdz_test_filters']['zdz_billing_estimate_status'] = static function () {
			return array( 5 => array( 'label' => 'Kept', 'signal' => 'replied' ) );
		};
		$this->assertSame( 0, ZEST_Accept_Watch::run()['stamped'] );
		ZEST_Accept_Watch::$transport = null;
	}

	public function test_what_the_billing_system_says_of_an_estimate(): void {
		foreach ( array( array( 'status' => 1 ), array( 'status' => 2 ), array( 'status' => 3 ), array( 'status' => 4 ), array( 'status' => 4, 'display_status' => 'replied' ), array( 'status' => 9 ), array(), array( 'ui_status' => 'draft' ), array( 'ui_status' => 0 ) ) as $est ) {
			$this->assertFalse( ZEST_FreshBooks::reads_accepted( $est ), (string) json_encode( $est ) );
		}
		foreach ( array( array( 'status' => 5 ), array( 'status' => '6' ), array( 'status' => 4, 'reply_status' => 'accepted' ), array( 'display_status' => 'Invoiced' ), array( 'ui_status' => 'accepted' ) ) as $est ) {
			$this->assertTrue( ZEST_FreshBooks::reads_accepted( $est ), (string) json_encode( $est ) );
		}
		$this->assertSame( 'draft', ZEST_FreshBooks::status_signal( array( 'ui_status' => 'draft' ) ) );
	}

	public function test_what_was_accepted_before_anybody_watched_is_recorded_without_waking_anybody(): void {
		$day  = static function ( int $ago ): string { return gmdate( 'Y-m-d H:i:s', time() - $ago * 86400 ); };
		$old  = array( 'id' => 71, 'created_at' => $day( 60 ) );
		$said = array( 'status' => 5, 'updated' => $day( 50 ) );

		// A site that ran before without a way to tell an acceptance: its first day is today, whatever it kept.
		$GLOBALS['zdz_test_options']['zest_accept_watch_since'] = $day( 300 );
		$this->assertTrue( ZEST_Accept_Watch::is_backlog( $old, $said ) );
		$this->assertGreaterThan( $day( 1 ), ZEST_Accept_Watch::since() );
		$this->assertFalse( ZEST_Accept_Watch::is_backlog( array( 'id' => 72, 'created_at' => gmdate( 'Y-m-d H:i:s', time() + 5 ) ), $said ), 'made since: news' );

		// From then on the day stands.
		$GLOBALS['zdz_test_options']['zest_accept_watch_since'] = $day( 10 );
		$this->assertSame( $day( 10 ), ZEST_Accept_Watch::since() );
		$this->assertTrue( ZEST_Accept_Watch::is_backlog( $old, $said ) );
		$this->assertTrue( ZEST_Accept_Watch::is_backlog( $old ), 'nothing more known' );
		$this->assertFalse( ZEST_Accept_Watch::is_backlog( $old, array( 'updated' => $day( 3 ) ) + $said ), 'the billing system says it changed since' );
		$GLOBALS['zdz_test_options']['zest_accept_watch_open'] = array( 71 => 1 );
		$this->assertFalse( ZEST_Accept_Watch::is_backlog( $old, $said ), 'seen open since: news' );

		// A site that had its own map knew all along: its first day stays.
		unset( $GLOBALS['zdz_test_options']['zest_accept_watch_knows'] );
		$GLOBALS['zdz_test_options']['zest_accept_watch_since']     = $day( 300 );
		$GLOBALS['zdz_test_filters']['zdz_billing_estimate_status'] = static function () {
			return array( 5 => array( 'label' => 'Accepted', 'signal' => 'customer_accepted' ) );
		};
		$this->assertSame( $day( 300 ), ZEST_Accept_Watch::since() );
	}

	public function test_an_old_estimate_seen_open_and_accepted_later_is_news(): void {
		$this->estimate( 40, array( 'billing_status' => 2 ) );
		self::billing( array( 501 => array( 'status' => 2 ) ) );
		ZEST_Accept_Watch::run();
		$this->assertSame( 1, count( $GLOBALS['zdz_test_options']['zest_accept_watch_open'] ) );
		$row = array( 'id' => (int) key( $GLOBALS['zdz_test_options']['zest_accept_watch_open'] ), 'created_at' => '2020-01-01 00:00:00' );
		$this->assertFalse( ZEST_Accept_Watch::is_backlog( $row, array( 'status' => 5 ) ) );
		ZEST_Accept_Watch::$transport = null;
	}

	/* ── the desk's sends ────────────────────────────────────────────────── */

	public function test_the_desks_send_and_our_page_speak_for_the_estimate(): void {
		$id = $this->estimate( 70, array( 'billing_status' => 3 ) );
		$this->assertSame( 'last_check', $this->stand( $id )['stage'] );
		ZEST_Follow_Clock::desk_mark( '501', 'opened', zdz_test_reach_ago( 1 ) );
		$this->assertSame( 'last_check', $this->stand( $id )['stage'], 'opened without a send of the desk\'s: nothing' );
		ZEST_Follow_Clock::desk_mark( '501', 'sent', zdz_test_reach_ago( 6 ) );
		$this->assertSame( 'Sent 6 days ago, not opened · ask them to check spam', $this->stand( $id )['line'], 'the older "opened" was about an earlier email' );
		ZEST_Follow_Clock::desk_mark( '501', 'opened', zdz_test_reach_ago( 9 ) );
		$this->assertSame( 'unopened', $this->stand( $id )['stage'], 'an opening before the send does not count' );
		ZEST_Follow_Clock::desk_mark( '501', 'opened', zdz_test_reach_ago( 1 ) );
		$this->assertSame( 'Sent 6 days ago · opened', $this->stand( $id )['line'] );

		$this->db->query( 'UPDATE wp_zest_estimates SET billing_status = 4 WHERE id = ' . $id );
		$this->assertSame( 'replied', $this->stand( $id )['signal'], 'a reply in the billing system still wins' );
		$this->db->query( "UPDATE wp_zest_estimates SET billing_status = 2, sent_at = '" . zdz_test_reach_ago( 1 ) . "' WHERE id = " . $id );
		$this->assertSame( 'Sent yesterday · not opened yet', $this->stand( $id )['line'], 'sent again from Estimates after the desk' );
	}

	public function test_the_desks_map_takes_only_what_it_should(): void {
		foreach ( array( array( '0', 'sent' ), array( '', 'sent' ), array( "501\n", 'sent' ), array( '501 OR 1', 'sent' ), array( str_repeat( '9', 51 ), 'sent' ), array( '501', 'seen' ), array( '501', 'sent', 'yesterday' ) ) as $bad ) {
			ZEST_Follow_Clock::desk_mark( ...$bad );
		}
		$this->assertArrayNotHasKey( 'zest_desk_old_clock', $GLOBALS['zdz_test_options'] );
		ZEST_Follow_Clock::desk_mark( '501', 'sent', '2026-06-01 10:00:00' );
		ZEST_Follow_Clock::desk_mark( '501', 'sent', '2026-05-01 10:00:00' );
		$this->assertSame( array( '501' => array( 's' => '2026-06-01 10:00:00' ) ), array_map( static function ( $e ) { return $e; }, $GLOBALS['zdz_test_options']['zest_desk_old_clock'] ), 'an older send changes nothing' );
		$this->db->busy = array( 'zest_desk_old_clock' );
		ZEST_Follow_Clock::desk_mark( '501', 'opened', '2026-06-02 10:00:00' );
		$this->assertArrayNotHasKey( 'o', $GLOBALS['zdz_test_options']['zest_desk_old_clock']['501'], 'a customer\'s page never waits for the lock' );
		ZEST_Follow_Clock::desk_mark( '502', 'sent', '2026-06-02 10:00:00' );
		$this->assertArrayHasKey( '502', $GLOBALS['zdz_test_options']['zest_desk_old_clock'], 'a send is always kept' );
		ZEST_Follow_Clock::desk_mark( 'est_A-9', 'sent', '2026-06-02 10:00:00' );
	}

	/* ── the lists, and other apps ───────────────────────────────────────── */

	private function as_person( int $uid ): void {
		$GLOBALS['zdz_test_current_user'] = $uid;
	}

	public function test_the_open_list_holds_every_undecided_estimate_with_its_line(): void {
		$sent  = $this->estimate( 10 );
		$draft = $this->estimate( 3, array( 'status' => 'created', 'sent_at' => null, 'billing_status' => 1, 'billing_doc_num' => '1002' ) );
		$this->estimate( 5, array( 'status' => 'accepted', 'accepted_at' => zdz_test_reach_ago( 1 ) ) );
		$this->as_person( self::ALEX );
		$r    = ZEST_Lists::reply( self::ALEX, 'open' );
		$rows = array_column( $r['rows'], null, 'id' );
		$this->assertEqualsCanonicalizing( array( $sent, $draft ), array_keys( $rows ) );
		$this->assertSame( 'Opened, no answer in 10 days · follow up', $rows[ $sent ]['follow']['line'] );
		$this->assertSame( array( 'id' => $sent, 'expect' => '0' ), $rows[ $sent ]['follow']['tap'], 'on this app\'s own page the page\'s own nonce serves' );
		$this->assertSame( array( 'draft', '', null ), array( $rows[ $draft ]['follow']['stage'], $rows[ $draft ]['follow']['line'], $rows[ $draft ]['follow']['tap'] ) );
		$this->assertSame( array( 'email', 'text', 'call' ), array_column( $r['followups']['reach']['actions'], 'kind' ) );

		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		ZEST_Follow_Clock::reset();
		$r = ZEST_Lists::reply( self::ALEX, 'open' );
		$this->assertSame( array( $draft, $sent ), array_column( $r['rows'], 'id' ), 'switched off: a sent one still waits on the list for its answer' );
		$this->assertArrayNotHasKey( 'follow', $r['rows'][0] );
		$this->assertArrayNotHasKey( 'reach', $r['followups'] );
	}

	public function test_a_longer_list_asks_the_database_no_more_often(): void {
		$asked = function ( int $uid ): array {
			$this->db->log = array();
			$this->as_person( $uid );
			$rows = ZEST_Lists::reply( $uid, 'open' )['rows'];
			return array( count( $rows ), count( $this->db->log ), implode( ' ', $this->db->log ) );
		};
		$this->estimate( 5, array( 'salesperson' => 'AA' ) );
		$asked( self::ALEX );   // who is who is read once
		list( $n, $reads, $sql ) = $asked( self::ALEX );
		$this->assertSame( 1, $n );
		$this->assertStringContainsString( 'LIMIT 800', $sql, 'room for the sent ones' );
		for ( $i = 0; $i < 25; $i++ ) {
			$this->estimate( $i, array( 'salesperson' => 'AA' ) );
		}
		$this->assertSame( array( 26, $reads ), array_slice( $asked( self::ALEX ), 0, 2 ), 'a salesperson: whose each is, is worked out without asking' );
		$this->assertSame( 26, $asked( self::CASEY )[0] );
		$this->assertLessThanOrEqual( $reads, $asked( self::CASEY )[1] );

		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		ZEST_Follow_Clock::reset();
		$this->assertStringContainsString( 'LIMIT 800', $asked( self::ALEX )[2], 'the same without the rhythm' );
	}

	public function test_the_line_goes_on_the_newest_row_of_an_estimate(): void {
		$a = $this->estimate( 12 );
		$b = $this->estimate( 10, array( 'billing_doc_id' => '501' ) );
		$this->as_person( self::CASEY );
		$open = ZEST_Lists::reply( self::CASEY, 'open' )['rows'];
		$this->assertSame( array( array( $b ), 'due' ), array( array_column( $open, 'id' ), $open[0]['follow']['stage'] ), 'one estimate, once' );
		$rows = array_column( ZEST_Lists::reply( self::CASEY, 'history' )['rows'], null, 'id' );
		$this->assertSame( array( null, $b ), array( $rows[ $a ]['follow'], $rows[ $a ]['older'] ), 'an earlier version says which one is the newest' );
		$this->assertSame( 'due', $rows[ $b ]['follow']['stage'] );
	}

	public function test_the_overview_of_every_estimate_gets_the_lines_too(): void {
		$a    = $this->estimate( 12 );
		$b    = $this->estimate( 10, array( 'billing_doc_id' => '501' ) );
		$c    = $this->estimate( 20 );
		$rows = array(
			array( 'id' => $a, 'customer' => 'Alex Example' ),
			array( 'id' => '9001', 'fb_only' => true ),
			array( 'id' => $b ),
			array( 'id' => $c ),
			array( 'id' => 999 ),
			'not a row',
		);
		$this->as_person( self::ALEX );
		$out = ZEST_Follow_Lines::book_rows( $rows, self::ALEX );
		$this->assertSame( array( 'id' => $a, 'customer' => 'Alex Example', 'follow' => null ), $out[0], 'an older row of the same estimate: the line is on the newest' );
		$this->assertSame( array( $rows[1], 'not a row' ), array( $out[1], $out[5] ), 'the billing system\'s own are left as they are' );
		$this->assertSame( array( true, true, $b ), array( $out[2]['follow']['due'], $out[2]['follow']['on_list'], $out[2]['follow']['tap']['id'] ) );
		$this->assertSame( array( 'resting', false ), array( $out[3]['follow']['stage'], $out[3]['follow']['on_list'] ) );
		$this->assertNull( $out[4]['follow'] );
		$this->assertArrayHasKey( 'reach', ZEST_Followup_Ajax::for_list( array( $b ), self::ALEX )['meta'], 'and the buttons' );
		$this->assertSame( 'x', ZEST_Follow_Lines::book_rows( 'x', self::ALEX ) );

		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		ZEST_Follow_Clock::reset();
		$this->assertSame( $rows, ZEST_Follow_Lines::book_rows( $rows, self::ALEX ), 'switched off: untouched' );
		$this->assertArrayNotHasKey( 'reach', ZEST_Followup_Ajax::for_list( array( $b ), self::ALEX )['meta'] );
	}

	public function test_other_apps_get_the_words_and_only_the_asker_gets_the_buttons(): void {
		$id  = $this->estimate( 5 );
		$ask = static function ( int $viewer, $ids, $tap = true ) {
			return ZEST_Follow_Lines::filter( array(), $viewer, $ids, $tap );
		};
		$this->as_person( self::ALEX );
		$r = $ask( self::ALEX, array( $id, (string) $id, 0, 'x', 999 ) );
		$this->assertSame( array( 1, array( $id ) ), array( $r['v'], array_keys( $r['rows'] ) ), 'ids this app does not know are left out' );
		$this->assertSame( array( 'stage', 'due', 'on_list', 'line', 'back_on', 'number', 'tap' ), array_keys( $r['rows'][ $id ] ) );
		$tap = $r['rows'][ $id ]['tap'];
		$this->assertSame( array( 'id', 'expect', 'nonce', 'reach_nonce' ), array_keys( $tap ) );
		$this->assertNotSame( '', $tap['nonce'] . $tap['reach_nonce'] );
		$this->assertSame( ZEST_Reach::meta(), $r['reach'] );
		$this->assertNull( $ask( self::ALEX, array( $id ), false )['rows'][ $id ]['tap'], 'a list that draws no button' );
		$this->assertNull( $ask( self::CASEY, array( $id ) )['rows'][ $id ]['tap'], 'asked about someone else than the person signed in: words only' );
		$this->as_person( self::JORDAN );
		$this->assertNull( $ask( self::JORDAN, array( $id ) )['rows'][ $id ]['tap'], 'not theirs to follow up' );
		$this->as_person( self::CASEY );
		$this->assertNotNull( $ask( self::CASEY, array( $id ) )['rows'][ $id ]['tap'], 'the owner' );
		$this->as_person( self::RILEY );
		$this->assertSame( array(), $ask( self::RILEY, array( $id ) ), 'the shared device' );
		$this->assertSame( array(), $ask( 0, array( $id ) ) );
		$this->assertSame( array(), $ask( self::CASEY, 'all' ) );
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array();
		ZEST_Follow_Clock::reset();
		$this->assertSame( array(), $ask( self::CASEY, array( $id ) ), 'switched off' );
	}

	public function test_what_is_due_for_everyone_and_what_is_due_for_one_person(): void {
		$alex   = $this->estimate( 10 );
		$jordan = $this->estimate( 10, array( 'salesperson' => 'JJ' ) );
		$nobody = $this->estimate( 10, array( 'salesperson' => '', 'created_by' => self::JORDAN ) );
		$this->estimate( 1 );
		$ask = static function ( int $uid, bool $mine = true ) {
			$r = ZEST_Follow_Lines::due_filter( null, $uid, $mine );
			return is_array( $r ) ? array_values( $r ) : $r;
		};
		$this->assertSame( array( $nobody, $jordan, $alex ), $ask( self::CASEY, false ) );
		$this->assertSame( array( $alex ), $ask( self::ALEX ) );
		$this->assertSame( array( $nobody, $jordan ), $ask( self::JORDAN ), 'named on it, or made by them and naming nobody' );
		$this->assertSame( array(), $ask( self::SAM ), 'typing an estimate in for someone does not make it yours to follow up' );
		$this->assertSame( array(), $ask( self::CASEY ), 'an owner sees all of them, and none is theirs' );
		$this->assertNull( $ask( self::RILEY ), 'the shared device: no answer' );

		$this->fu( $jordan, array( 'state' => 'open', 'sent_by' => self::CASEY, 'sent_to' => self::ALEX ) );
		$this->assertSame( array( $jordan, $alex ), $ask( self::ALEX ), 'and one asked of them' );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZEST_Access_Requests::REVOKED ] = array( 'row:' . $alex => 1 );
		$this->assertSame( array( $jordan ), $ask( self::ALEX ), 'an administrator removed their access' );
	}

	public function test_a_read_that_fails_is_no_line_and_never_an_error(): void {
		$id = $this->estimate( 10 );
		$this->as_person( self::ALEX );
		$log = ini_set( 'error_log', '/dev/null' );
		$this->db->missing = array( 'wp_zest_followups' );
		$this->assertSame( 'due', ZEST_Follow_Lines::filter( array(), self::ALEX, array( $id ) )['rows'][ $id ]['stage'], 'without the follow-ups\' table the send alone speaks' );
		$this->db->missing = array( 'wp_zest_estimates' );
		$this->assertSame( array(), ZEST_Follow_Lines::filter( array(), self::ALEX, array( $id ) )['rows'] );
		$this->assertNull( ZEST_Follow_Lines::one( $id, self::ALEX ) );
		ini_set( 'error_log', (string) $log );
	}

	/* ── the pack and the setting ────────────────────────────────────────── */

	public function test_the_pack_writes_the_rhythm_or_says_why_not(): void {
		$plan = static function ( $r ) {
			return ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'followup' => array( 'rhythm' => $r ) ) ) ) );
		};
		$p = $plan( array( 'enabled' => true, 'due' => 8 ) );
		$this->assertSame( array( 'zest_follow_rhythm' => array( 'enabled' => true, 'not_opened' => 2, 'due' => 8, 'rest' => 14, 'last_check' => 30, 'older' => 90 ) ), $p['writes'] );
		$p = $plan( array( 'enabled' => true, 'rest' => 2 ) );
		$this->assertSame( array( array(), 'estimates.followup.rhythm' ), array( $p['writes'], $p['refused'][0]['path'] ) );
		$this->assertContains( 'zest_follow_rhythm', ZEST_Pack::OPTIONS, 'a revert puts it back' );
	}

	public function test_the_setting_keeps_the_saved_days_when_the_new_ones_are_not_in_order(): void {
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array( 'enabled' => true, 'due' => 7 );
		$this->assertSame( array( 'enabled' => false ) + ZEST_Follow_Clock::DEFAULTS, ZEST_Settings::clean_rhythm( array( 'enabled' => '0' ) + array_map( 'strval', ZEST_Follow_Clock::DEFAULTS ) ) );
		$this->assertSame( array( 'enabled' => true, 'due' => 7 ), ZEST_Settings::clean_rhythm( array( 'enabled' => '1', 'rest' => '99' ) ) );
	}
}
