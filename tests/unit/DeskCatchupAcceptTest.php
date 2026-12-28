<?php
/**
 * An estimate its customer approved on the desk's page: marked accepted in the billing system (read back, and only when it
 * still is what was approved), and stamped on Estimates' row whether or not that worked.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupAcceptTest extends DeskCatchupCase {

	private $n = 0;

	/** An approved estimate that is in the billing system, with its row. */
	private function approved( array $row = array(), array $there = array(), bool $has_row = true ): string {
		$this->n++;
		$fid = 5100 + $this->n;
		$num = 'DESK-E-0304-AP' . 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[ $this->n - 1 ] . 'A';
		$d   = DeskLine::doc( $num, array( 'row' => $row + array( 'fb_state' => 'done', 'fb_id' => (string) $fid, 'fb_number' => (string) ( 9000 + $this->n ), 'fb_client_id' => '5000', 'fb_accept' => 'waiting', 'approved_at' => DeskLineStore::iso( $this->n ) ) ) );
		DeskLineBooks::$estimates[ $fid ] = $there + array( 'id' => $fid, 'estimate_number' => (string) ( 9000 + $this->n ), 'vis_state' => 0, 'status' => 2, 'create_date' => '2026-03-04', 'lines' => array(), 'po_number' => '' );
		if ( $has_row ) {
			$GLOBALS['wpdb']->rows[ $this->n ] = array( 'id' => $this->n, 'billing_doc_id' => (string) $fid, 'billing_doc_num' => (string) ( 9000 + $this->n ), 'billing_cust_id' => '5000', 'status' => 'sent', 'accepted_at' => null, 'billing_invoice_id' => '', 'customer_email' => '', 'customer_name' => '' );
		}
		return $d;
	}

	private function result( string $d ): array { return array( DeskLine::row( $d )['fb_accept'], (string) DeskLine::row( $d )['fb_note'] ); }

	/** The status writes. */
	private function marks(): array {
		return array_values( array_filter( DeskLineBooks::sent( 'estimates' ), static function ( $q ) {
			$d = (array) ( $q['data']['estimate'] ?? array() );
			return 'PUT' === $q['method'] && ( isset( $d['ui_status'] ) || isset( $d['status'] ) );
		} ) );
	}

	private function reads_fail( array $answer ): void {
		$this->fault( static function ( $m, $p ) {
			return 'GET' === $m && 1 === preg_match( '#^/estimates/estimates/\d+$#', $p );
		}, 'before', $answer );
	}

	private function marks_fail( string $when, array $answer ): void {
		$this->fault( static function ( $m, $p, $q, $d ) {
			return 'PUT' === $m && ( isset( $d['estimate']['ui_status'] ) || isset( $d['estimate']['status'] ) );
		}, $when, $answer );
	}

	/* ─────────────────────────── plainly ─────────────────────────── */

	public function test_an_approval_is_marked_read_back_and_stamped_once(): void {
		$d = $this->approved();
		$r = DeskLine::run();
		$this->assertSame( array( 1, 0, 0, 0 ), array( $r['accepted'], $r['accept_failed'], $r['accept_manual'], $r['accept_later'] ) );
		$this->assertSame( array( 'done', '' ), $this->result( $d ) );
		$this->assertSame( array( 'estimate' => array( 'ui_status' => 'accepted' ) ), $this->marks()[0]['data'], 'the status and nothing else' );
		$last = end( DeskLineBooks::$asked );
		$this->assertSame( 'GET', $last['method'], 'only what it then says counts' );
		$this->assertSame( array( array( 1, 'desk', 0 ) ), DeskLineWatch::$stamped );
		DeskLine::later();
		$this->assertCount( 1, $this->marks() );
		$this->assertCount( 1, DeskLineWatch::$stamped );
	}

	public function test_approved_before_it_was_sent_it_is_made_then_marked_in_one_run(): void {
		$d = DeskLine::doc( 'DESK-E-0304-PREA', array( 'row' => array( 'approved_at' => '2026-03-04T10:00:00Z', 'fb_accept' => 'waiting' ) ) );
		$r = DeskLine::run();
		$this->assertDone( $d );
		$this->assertSame( 1, $r['accepted'] );
		$this->assertSame( 'done', DeskLine::row( $d )['fb_accept'] );
		$this->assertCount( 1, DeskLineWatch::$stamped );
	}

	public function test_one_already_accepted_there_is_only_recorded(): void {
		foreach ( array( array( 'ui_status' => 'accepted' ), array( 'display_status' => 'accepted' ), array( 'reply_status' => 'accepted' ), array( 'status' => 5 ), array( 'status' => 6 ), array( 'ui_status' => 'invoiced' ) ) as $there ) {
			$d = $this->approved( array(), $there );
			DeskLine::later();
			$this->assertSame( array( 'done', '' ), $this->result( $d ), (string) json_encode( $there ) );
		}
		$this->assertCount( 0, $this->marks() );
		$this->approved( array(), array( 'status' => 4 ) );   // the customer replied: that is no acceptance
		DeskLine::later();
		$this->assertCount( 1, $this->marks() );
	}

	public function test_one_entered_by_hand_is_a_persons_to_mark(): void {
		$d = $this->approved( array( 'fb_id' => 'manual' ), array(), false );
		$r = DeskLine::run();
		$this->assertSame( array( 1, 1 ), array( $r['accept_failed'], $r['accept_manual'] ) );
		$this->assertSame( array( 'failed', 'manual' ), $this->result( $d ) );
		$this->assertNothingWritten();
	}

	public function test_one_that_is_gone_there(): void {
		$d = $this->approved();
		unset( DeskLineBooks::$estimates[5101] );
		DeskLine::run();
		$this->assertSame( array( 'failed', 'not_found' ), $this->result( $d ) );
		$this->assertCount( 0, $this->marks() );
		$this->assertSame( array(), DeskLineWatch::$stamped );
		$this->assertCount( 1, DeskLine::notes( 'estimate_gone' ) );
	}

	/** The billing system still answers with a deleted estimate, and says that it is deleted. */
	public function test_one_that_was_deleted_there_and_is_still_answered(): void {
		$d = $this->approved();
		DeskLineBooks::$estimates[5101]['vis_state'] = 1;
		DeskLine::run();
		$this->assertSame( array( 'failed', 'not_found' ), $this->result( $d ) );
		$this->assertCount( 0, $this->marks(), 'nothing is written into a deleted estimate' );
		$this->assertCount( 1, DeskLine::notes( 'estimate_gone' ), 'the administrators are told' );
	}

	public function test_deleted_there_after_it_was_accepted_it_is_only_recorded(): void {
		$d = $this->approved();
		DeskLineBooks::$estimates[5101]['vis_state'] = 1;
		DeskLineBooks::$estimates[5101]['accepted']  = true;
		DeskLineBooks::$estimates[5101]['status']    = 5;
		DeskLineBooks::$estimates[5101]['ui_status'] = 'accepted';
		DeskLine::run();
		$this->assertSame( array( 'done', '' ), $this->result( $d ) );
		$this->assertCount( 0, $this->marks() );
	}

	/* ─────────────────────────── not clear ─────────────────────────── */

	public function test_a_page_that_is_not_its_own_answer_never_says_it_is_gone(): void {
		foreach ( array( DeskLineBooks::answered( 404, '<html>Not here</html>' ), DeskLineBooks::answered( 404, array( 'error' => 'Not Found' ) ) ) as $answer ) {
			DeskLine::reset();
			$this->n = 0;
			$d       = $this->approved();
			$this->fault( static function ( $m, $p ) {
				return 0 === strpos( $p, '/estimates/' );
			}, 'before', $answer );
			$this->assertSame( 1, DeskLine::run()['accept_later'] );
			$this->assertSame( array( 'waiting', '' ), $this->result( $d ) );
			$this->assertSame( array(), DeskLine::notes( 'estimate_gone' ) );
			$this->assertCount( 1, DeskLineWatch::$stamped, 'the customer\'s approval stands here all the same' );
		}
	}

	public function test_taken_but_never_shown_as_accepted(): void {
		$d                            = $this->approved();
		DeskLineBooks::$never_accepts = true;
		DeskLine::run();
		$this->assertSame( array( 'failed', 'not_verified' ), $this->result( $d ) );
		$this->assertCount( 1, DeskLineWatch::$stamped );
	}

	public function test_refused_and_read_back_as_a_draft(): void {
		$d = $this->approved();
		$this->marks_fail( 'before', DeskLineBooks::refusal() );
		DeskLine::run();
		$this->assertSame( array( 'failed', 'not_verified' ), $this->result( $d ) );
	}

	/** @dataProvider unclear */
	public function test_an_unclear_answer_is_asked_again_in_a_later_run( string $when, array $answer, int $marks ): void {
		$d = $this->approved();
		$this->marks_fail( $when, $answer );
		$inner                 = DeskLineBooks::$fault;
		$n                     = 0;
		DeskLineBooks::$fault  = static function ( $m, $p, $q, $x ) use ( $inner, &$n ) {
			$is = 'GET' === $m && 1 === preg_match( '#^/estimates/estimates/\d+$#', $p );
			return $is && ++$n > 1 ? array( 'before', DeskLineBooks::answered( 503, '' ) ) : $inner( $m, $p, $q, $x );
		};
		$r = DeskLine::run();
		$this->assertSame( 1, $r['accept_later'] );
		$this->assertSame( 'waiting', DeskLine::row( $d )['fb_accept'] );
		$this->assertCount( 1, DeskLineWatch::$stamped );
		$this->all_well();
		DeskLine::later();
		$this->assertSame( array( 'done', '' ), $this->result( $d ) );
		$this->assertCount( $marks, $this->marks() );
		$this->assertCount( 1, DeskLineWatch::$stamped );
	}

	public static function unclear(): array {
		return array(
			'both writes landed, no answer' => array( 'after', DeskLineBooks::curl( 28 ), 2 ),
			'none landed, no answer'        => array( 'before', DeskLineBooks::curl( 28 ), 3 ),
			'an error page'                 => array( 'before', DeskLineBooks::answered( 503, '<html></html>' ), 3 ),
		);
	}

	public function test_never_reached_the_run_stops_and_every_row_is_stamped_all_the_same(): void {
		$a = $this->approved();
		$b = $this->approved();
		$n = 0;
		DeskLineBooks::$fault = static function ( $m ) use ( &$n ) {
			return ++$n > 1 ? array( 'before', DeskLineBooks::curl( 7 ) ) : null;
		};
		$r = DeskLine::run();
		$this->assertSame( array( 'billing_down', 1 ), array( $r['why'], $r['accept_later'] ) );
		$this->assertSame( array( 'waiting', 'waiting' ), array( DeskLine::row( $a )['fb_accept'], DeskLine::row( $b )['fb_accept'] ) );
		$this->all_well();
		DeskLine::later();
		$this->assertSame( array( 'done', 'done' ), array( DeskLine::row( $a )['fb_accept'], DeskLine::row( $b )['fb_accept'] ) );
		$this->assertCount( 2, DeskLineWatch::$stamped );
	}

	public function test_two_unclear_ones_in_a_row_end_it_and_the_next_run_begins_with_the_untried(): void {
		$a = $this->approved();
		$b = $this->approved();
		$c = $this->approved();
		$this->reads_fail( DeskLineBooks::answered( 502, '' ) );
		$this->assertSame( 2, DeskLine::run()['accept_later'] );
		$this->all_well();
		DeskLineBooks::$asked = array();
		DeskLine::later();
		$this->assertSame( array( 'done', 'done', 'done' ), array( DeskLine::row( $a )['fb_accept'], DeskLine::row( $b )['fb_accept'], DeskLine::row( $c )['fb_accept'] ) );
		$first = array_values( array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return 0 === strpos( $q['path'], '/estimates/' );
		} ) )[0];
		$this->assertStringEndsWith( '/5103', $first['path'] );
	}

	public function test_a_store_that_does_not_know_the_question_changes_nothing_else(): void {
		$d                    = DeskLine::doc( 'DESK-E-0304-NKNW' );
		DeskLineStore::$fault = static function ( $op ) {
			return 'fb.accept_queue' === $op ? 'unknown_op' : null;
		};
		$this->assertSame( '', DeskLine::run()['why'] );
		$this->assertDone( $d );
	}

	public function test_not_asked_with_too_little_time_left(): void {
		$this->approved();
		DeskLine::doc( 'DESK-E-0304-BSYA' );
		DeskLineBooks::$fault = static function ( $m, $p ) {
			DeskLine::$now += 'POST' === $m && false !== strpos( $p, '/estimates' ) ? 21 : 0;
			return null;
		};
		DeskLine::run();
		$this->assertSame( array(), DeskLineStore::calls( 'fb.accept_queue' ) );
	}

	public function test_the_log_names_nobody(): void {
		$this->approved();
		DeskLine::run();
		$this->assertStringContainsString( 'accepted 1', $this->logged() );
		foreach ( array( 'Morgan', 'example.com' ) as $w ) {
			$this->assertStringNotContainsString( $w, $this->logged() );
		}
	}

	/* ─────────────────────────── is it still what was approved ─────────────────────────── */

	/** @dataProvider changed */
	public function test_what_changed_since_it_was_approved_waits_for_a_person( bool $there, bool $row, bool $reads, array $result, int $marks, int $stamps, string $words ): void {
		$d                          = $this->approved( array(), $reads ? array( 'ui_status' => 'accepted' ) : array() );
		DeskLineOld::$there_same    = $there;
		DeskLineOld::$row_same      = $row;
		DeskLine::run();
		$this->assertSame( $result, $this->result( $d ) );
		$this->assertCount( $marks, $this->marks() );
		$this->assertCount( $stamps, DeskLineWatch::$stamped );
		$n = DeskLine::notes( 'approved_changed' );
		$this->assertCount( '' === $words ? 0 : 1, $n );
		if ( '' !== $words ) {
			$this->assertStringContainsString( $words, $n[0]['message'] );
		}
	}

	public static function changed(): array {
		return array(
			'the same in both'                       => array( true, true, false, array( 'done', '' ), 1, 1, '' ),
			'changed there, the row is what it was'  => array( false, true, false, array( 'failed', 'changed_since' ), 0, 1, 'it is accepted here. It has changed since, so it was not marked accepted in the billing system' ),
			'changed in both'                        => array( false, false, false, array( 'failed', 'changed_since' ), 0, 0, 'not marked accepted, here or in the billing system' ),
			'the row changed'                        => array( true, false, false, array( 'failed', 'changed_since' ), 0, 0, 'not marked accepted, here or in the billing system' ),
			'changed there and accepted by a person' => array( false, true, true, array( 'done', 'changed_since' ), 0, 1, 'the billing system already shows it accepted' ),
			'changed here and accepted by a person'  => array( true, false, true, array( 'done', 'changed_since' ), 0, 0, 'not marked accepted here; the billing system already shows it accepted' ),
		);
	}

	public function test_what_cannot_be_compared_is_not_marked_on_a_guess(): void {
		$d                       = $this->approved();
		DeskLineOld::$there_same = null;
		$this->assertSame( 1, DeskLine::run()['accept_later'] );
		$this->assertSame( array( 'waiting', 0, 1 ), array( DeskLine::row( $d )['fb_accept'], count( $this->marks() ), count( DeskLineWatch::$stamped ) ) );
		DeskLineOld::$row_same = null;
		$e                     = $this->approved();
		DeskLine::later();
		$this->assertSame( array( 'waiting', 0, 1 ), array( DeskLine::row( $e )['fb_accept'], count( $this->marks() ), count( DeskLineWatch::$stamped ) ) );
	}

	public function test_a_read_that_failed_writes_nothing(): void {
		$d = $this->approved();
		$this->reads_fail( DeskLineBooks::answered( 502, '' ) );
		DeskLine::run();
		$this->assertCount( 0, $this->marks() );
		$this->assertSame( 'waiting', DeskLine::row( $d )['fb_accept'] );
		$this->assertCount( 1, DeskLineWatch::$stamped, 'Estimates\' row holds what was approved' );
	}

	public function test_it_is_compared_line_by_line(): void {
		$this->approved();
		DeskLine::run();
		$read = array_values( array_filter( DeskLineBooks::$asked, static function ( $q ) {
			return '/estimates/estimates/5101' === $q['path'];
		} ) )[0];
		$this->assertSame( array( 'include[]' => 'lines' ), $read['query'] );
		$this->assertSame( array( 25000, false ), array( DeskLineOld::$compared[0][0], DeskLineOld::$compared[0][3] ) );
	}

	/* ─────────────────────────── its date ─────────────────────────── */

	public function test_a_mark_that_moves_the_date_has_it_put_back(): void {
		$this->approved();
		$this->moves_date( 'ui_status' );
		DeskLine::run();
		$this->assertSame( '2026-03-04', DeskLineBooks::$estimates[5101]['create_date'] );
		$this->assertCount( 1, DeskLineBooks::changed( 'estimates', 'create_date' ) );
	}

	public function test_a_person_accepted_and_dated_it_the_app_wrote_nothing(): void {
		$d = $this->approved( array(), array( 'ui_status' => 'accepted', 'create_date' => '2026-03-10' ) );
		DeskLine::run();
		$this->assertSame( array( 'done', '' ), $this->result( $d ) );
		$this->assertSame( array( '2026-03-10', array() ), array( DeskLineBooks::$estimates[5101]['create_date'], $this->dates() ) );
		$this->assertNothingWritten( 'estimates' );
	}

	public function test_a_mark_that_landed_unanswered_and_moved_the_date_is_shown(): void {
		$d = $this->approved();
		$n = 0;
		DeskLineBooks::$fault = static function ( $m, $p, $q, $x ) use ( &$n ) {
			$mark                  = isset( $x['estimate']['ui_status'] ) || isset( $x['estimate']['status'] );
			DeskLineBooks::$writes = $mark ? array( 'create_date' => '2026-12-18' ) : array();
			if ( $mark ) {
				return array( 'after', DeskLineBooks::curl( 28 ) );
			}
			return 'GET' === $m && 0 === strpos( $p, '/estimates/' ) && ++$n > 1 ? array( 'before', DeskLineBooks::answered( 503, '' ) ) : null;
		};
		DeskLine::run();
		$this->assertSame( array( $d => '2026-03-04' ), DeskLine::option( ZEST_Desk_Catchup::ACCEPT_MW ) );
		$this->all_well();
		DeskLine::later();
		$this->assertSame( array( 'done', '' ), $this->result( $d ) );
		$this->assertSame( '2026-12-18', DeskLineBooks::$estimates[5101]['create_date'] );
		$this->assertSame( array( 'estimate', '2026-03-04', '2026-12-18', 'unclear_write' ), array( $this->dates()[0]['kind'], $this->dates()[0]['knew'], $this->dates()[0]['now'], $this->dates()[0]['why'] ) );
		$this->assertSame( array(), DeskLine::option( ZEST_Desk_Catchup::ACCEPT_MW ) );
	}

	public function test_a_mark_that_did_not_land_leaves_a_persons_date_alone(): void {
		$d = $this->approved();
		$this->marks_fail( 'before', DeskLineBooks::answered( 503, '<html></html>' ) );
		$inner                = DeskLineBooks::$fault;
		$n                    = 0;
		DeskLineBooks::$fault = static function ( $m, $p, $q, $x ) use ( $inner, &$n ) {
			return 'GET' === $m && 0 === strpos( $p, '/estimates/' ) && ++$n > 1 ? array( 'before', DeskLineBooks::answered( 503, '' ) ) : $inner( $m, $p, $q, $x );
		};
		DeskLine::run();
		$this->all_well();
		DeskLineBooks::$estimates[5101]['create_date'] = '2026-03-10';
		DeskLine::later();
		$this->assertSame( array( 'done', '2026-03-10', array() ), array( DeskLine::row( $d )['fb_accept'], DeskLineBooks::$estimates[5101]['create_date'], $this->dates() ) );
	}

	/* ─────────────────────────── the stamp ─────────────────────────── */

	public function test_no_row_yet_it_is_added_first_and_stamped_once(): void {
		$d = $this->approved( array(), array(), false );
		DeskLine::run();
		DeskLine::later();
		$this->assertSame( 'done', DeskLine::row( $d )['fb_accept'] );
		$this->assertCount( 1, $GLOBALS['wpdb']->rows );
		$this->assertCount( 1, DeskLineWatch::$stamped );
	}

	public function test_a_row_that_is_accepted_already_is_left_as_it_is(): void {
		$this->approved();
		$GLOBALS['wpdb']->rows[1]['accepted_at'] = '2026-03-01 10:00:00';
		DeskLine::run();
		$this->assertSame( array(), DeskLineWatch::$stamped );
		$this->assertSame( '2026-03-01 10:00:00', $GLOBALS['wpdb']->rows[1]['accepted_at'] );
	}

	public function test_too_little_time_left_the_stamp_waits(): void {
		$d = $this->approved();
		DeskLineBooks::$fault = static function ( $m, $p, $q, $x ) {
			DeskLine::$now += isset( $x['estimate']['ui_status'] ) ? 9.5 : 0;
			DeskLine::$now += 'GET' === $m && 0 === strpos( $p, '/estimates/' ) ? 9.5 : 0;
			return null;
		};
		DeskLine::run();
		$this->assertSame( 'done', DeskLine::row( $d )['fb_accept'] );
		$this->assertSame( array(), DeskLineWatch::$stamped );
		$this->assertArrayHasKey( $d, DeskLine::option( ZEST_Desk_Catchup::ROW_PENDING ) );
		$this->all_well();
		DeskLine::later();
		$this->assertCount( 1, DeskLineWatch::$stamped );
		$this->assertSame( array(), DeskLine::option( ZEST_Desk_Catchup::ROW_PENDING ) );
	}
}
