<?php
/**
 * A document keeps the day its customer was given it, and gets its reference once it is recorded done. A date is put back
 * only when the app's own write plainly moved it; a person's date is never touched.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupDatesTest extends DeskCatchupCase {

	/** The date-only writes. */
	private function date_puts(): array {
		return array_values( array_filter( DeskLineBooks::sent(), static function ( $q ) {
			return 'PUT' === $q['method'] && array( 'create_date' ) === array_keys( (array) reset( $q['data'] ) );
		} ) );
	}

	/** The writes of the reference field after the create. */
	private function refs(): array { return array_merge( DeskLineBooks::changed( 'estimates', 'po_number' ), DeskLineBooks::changed( 'invoices', 'po_number' ) ); }

	private function refs_fail( string $when, array $answer ): void {
		$this->fault( static function ( $m, $path, $q, $d ) {
			return 'PUT' === $m && isset( ( (array) reset( $d ) )['po_number'] );
		}, $when, $answer );
	}

	private function there( string $id ): array {
		$fid = (int) DeskLine::row( $id )['fb_id'];
		return DeskLineBooks::$estimates[ $fid ] ?? DeskLineBooks::$invoices[ $fid ];
	}

	private function redate( string $id, string $date ): void {
		$fid = (int) DeskLine::row( $id )['fb_id'];
		if ( isset( DeskLineBooks::$estimates[ $fid ] ) ) {
			DeskLineBooks::$estimates[ $fid ]['create_date'] = $date;
		} else {
			DeskLineBooks::$invoices[ $fid ]['create_date'] = $date;
		}
	}

	private function pending(): array { return (array) DeskLine::option( ZEST_Desk_Catchup::REF_PENDING ); }

	/* ─────────────────────────── the rule ─────────────────────────── */

	/** @dataProvider rule */
	public function test_the_rule( bool $clear, string $before, string $after, string $desk, bool $back, string $want, bool $list ): void {
		$r = ZEST_Desk_Catchup::date_rule( $clear, $before, $after, $desk );
		$this->assertSame( array( $back, $want, $list ), array( $r['put_back'], $r['want'], $r['list'] ) );
	}

	public static function rule(): array {
		$d = '2026-03-04';   // the desk's
		$p = '2026-03-10';   // a person's
		$m = '2026-12-18';   // where a write moved it
		return array(
			'plain answer, the app moved it: back to what was read just before' => array( true, $d, $m, $d, true, $d, false ),
			'plain answer, it had a person\'s date: back to the person\'s'      => array( true, $p, $m, $d, true, $p, false ),
			'plain answer, not moved'                                           => array( true, $p, $p, $d, false, '', false ),
			'plain answer without a date: it cannot be told'                    => array( true, $d, '', $d, false, '', true ),
			'plain answer, nothing read before, the desk\'s date shows'         => array( true, '', $d, $d, false, '', false ),
			'plain answer, nothing read before, another date shows'             => array( true, '', $m, $d, false, '', true ),
			'plain answer, nothing read before, none of either known'           => array( true, '', $m, '', false, '', false ),
			'plain answer, nothing read before and no date'                     => array( true, '', '', $d, false, '', true ),
			'unclear answer, it shows what it showed'                           => array( false, $d, $d, $d, false, '', false ),
			'unclear answer, it shows another: the app or a person'             => array( false, $d, $m, $d, false, '', true ),
			'unclear answer, nothing read since'                                => array( false, $d, '', $d, false, '', true ),
			'unclear answer, nothing known before, the desk\'s shows'           => array( false, '', $d, $d, false, '', false ),
			'unclear answer, nothing known before, another shows'               => array( false, '', $m, $d, false, '', true ),
			'unclear answer, nothing known at all'                              => array( false, '', $m, '', false, '', true ),
			'a date that is none counts as not read'                            => array( true, '2026-02-31', $m, $d, false, '', true ),
		);
	}

	/* ─────────────────────────── the date it is made with ─────────────────────────── */

	public function test_it_is_made_with_its_own_day(): void {
		DeskLine::doc( 'DESK-E-0304-DAYA' );
		DeskLine::doc( 'DESK-E-0304-DAYB', array( 'body' => array( 'issued' => '' ) ) );
		DeskLine::doc( 'DESK-E-0304-DAYC', array( 'body' => array( 'issued' => '2026-02-31' ) ) );
		DeskLine::run();
		$dates = array_map( static function ( $q ) {
			return $q['data']['estimate']['create_date'];
		}, DeskLineBooks::created( 'estimates' ) );
		$this->assertSame( array( '2026-03-04', gmdate( 'Y-m-d' ), gmdate( 'Y-m-d' ) ), $dates );
	}

	public function test_a_site_can_give_its_test_documents_another_day(): void {
		$GLOBALS['zdz_test_filters']['zest_desk_create_date'] = static function ( $date, $body ) {
			return 'Alex Morgan' === $body['customer']['name'] ? '2027-01-01' : $date;
		};
		$i = DeskLine::invoice( 'DESK-I-0304-DAYD', array( 'body' => array( 'due' => '2026-03-18' ) ) );
		DeskLine::pay( $i, 25000 );
		$this->moves_date( 'action_mark_as_sent' );
		DeskLine::run();
		$made = DeskLineBooks::created( 'invoices' )[0]['data']['invoice'];
		$this->assertSame( array( '2027-01-01', 14 ), array( $made['create_date'], $made['due_offset_days'] ), 'it keeps its fourteen days, counted from its own day' );
		$this->assertSame( '2027-01-01', $this->there( $i )['create_date'], 'and that day is the one put back' );
	}

	/** @dataProvider dues */
	public function test_the_days_until_it_is_due( string $issued, $due, ?int $days ): void {
		DeskLine::invoice( 'DESK-I-0304-DUEA', array( 'body' => array( 'issued' => $issued, 'due' => $due ) ) );
		DeskLine::run();
		$made = DeskLineBooks::created( 'invoices' )[0]['data']['invoice'];
		if ( null === $days ) {
			$this->assertArrayNotHasKey( 'due_offset_days', $made );
		} else {
			$this->assertSame( $days, $made['due_offset_days'] );
		}
	}

	public static function dues(): array {
		return array( array( '2026-03-04', '2026-03-18', 14 ), array( '2026-03-04', '2026-03-04', 0 ), array( '2026-03-04', '2026-03-01', 0 ), array( '2026-03-04', '', null ), array( '2026-03-04', '18 March', null ), array( '2026-12-18', '2027-01-15', 28 ), array( '2026-03-04', '2026-04-04', 31 ) );
	}

	public function test_an_estimate_has_no_due_date(): void {
		DeskLine::doc( 'DESK-E-0304-DUEB', array( 'body' => array( 'due' => '2026-03-18' ) ) );
		DeskLine::run();
		$this->assertArrayNotHasKey( 'due_offset_days', DeskLineBooks::created( 'estimates' )[0]['data']['estimate'] );
	}

	/* ─────────────────────────── a person's date ─────────────────────────── */

	public function test_a_person_changed_the_date_while_it_waited_to_be_marked(): void {
		$i = DeskLine::doc( 'DESK-I-0304-DPAA', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::run();
		$this->redate( $i, '2026-03-10' );
		DeskLine::pay( $i, 25000 );
		$this->assertSame( 1, DeskLine::later( 1000 )['marked'] );
		$this->assertSame( '2026-03-10', $this->there( $i )['create_date'] );
		$this->assertSame( array( array(), array() ), array( $this->date_puts(), $this->dates() ) );
	}

	public function test_the_mark_moves_a_persons_date_and_it_goes_back_to_the_persons(): void {
		$i = DeskLine::doc( 'DESK-I-0304-DPAB', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::run();
		$this->redate( $i, '2026-03-10' );
		DeskLine::pay( $i, 25000 );
		$this->moves_date( 'action_mark_as_sent' );
		DeskLine::later( 1000 );
		$this->assertSame( '2026-03-10', $this->there( $i )['create_date'] );
		$this->assertCount( 1, DeskLine::notes( 'date_put_back' ) );
		$this->assertSame( array(), $this->dates() );
	}

	public function test_a_refused_mark_wrote_nothing(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DPAC', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		$this->fault( static function ( $m, $p, $q, $d ) {
			return isset( $d['invoice']['action_mark_as_sent'] );
		}, 'before', DeskLineBooks::refusal() );
		DeskLine::run();
		$this->all_well();
		$this->redate( $i, '2026-03-10' );
		$this->assertSame( 1, DeskLine::later( 1000 )['marked'] );
		$this->assertSame( array( '2026-03-10', array(), array() ), array( $this->there( $i )['create_date'], $this->date_puts(), $this->dates() ) );
	}

	public function test_a_page_before_the_mark_wrote_nothing_either(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DPAD', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		$this->fault( static function ( $m, $p, $q, $d ) {
			return isset( $d['invoice']['action_mark_as_sent'] );
		}, 'before', DeskLineBooks::answered( 503, '<html></html>' ) );
		DeskLine::run();
		$this->all_well();
		$this->redate( $i, '2026-03-10' );
		$this->assertSame( 1, DeskLine::later( 1000 )['marked'], 'it still reads as a draft: the mark did not land' );
		$this->assertSame( array( '2026-03-10', array(), array() ), array( $this->there( $i )['create_date'], $this->date_puts(), $this->dates() ) );
	}

	public function test_a_mark_answered_without_the_invoice_is_not_a_plain_answer(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DPAE', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		$this->moves_date( 'action_mark_as_sent', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array() ) ) ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::later( 1000 );
		$this->assertSame( '2026-12-18', $this->there( $i )['create_date'] );
		$this->assertSame( array(), $this->date_puts() );
		$this->assertSame( array( '2026-03-04', '2026-12-18', 'unclear_write' ), array( $this->dates()[0]['knew'], $this->dates()[0]['now'], $this->dates()[0]['why'] ) );
	}

	public function test_a_plain_answer_without_a_date_is_shown(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DPAF', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		DeskLineBooks::$fault = static function ( $m, $p, $q, $d ) {
			DeskLineBooks::$writes = isset( $d['invoice']['action_mark_as_sent'] ) ? array( 'create_date' => '' ) : array();
			return null;
		};
		DeskLine::run();
		$this->assertSame( array( 'no_date_in_answer', '2026-03-04', '' ), array( $this->dates()[0]['why'], $this->dates()[0]['knew'], $this->dates()[0]['now'] ) );
		$this->assertSame( array(), $this->date_puts() );
	}

	/* ─────────────────────────── putting it back ─────────────────────────── */

	public function test_it_is_put_back_with_the_date_alone_and_once_more_the_other_way(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DKPA', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		DeskLineBooks::$fault = static function ( $m, $p, $q, $d ) {
			$only                  = 'PUT' === $m && array( 'create_date' ) === array_keys( (array) reset( $d ) );
			$last                  = end( DeskLineBooks::$asked );
			DeskLineBooks::$writes = isset( $d['invoice']['action_mark_as_sent'] ) || ( $only && $last['api_version'] ) ? array( 'create_date' => '2026-12-18' ) : array();
			return null;
		};
		DeskLine::run();
		$this->assertSame( '2026-03-04', $this->there( $i )['create_date'] );
		$this->assertSame( array( true, false ), array_column( $this->date_puts(), 'api_version' ) );
	}

	public function test_one_that_is_never_taken_back_is_told_and_that_is_all(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DKPB', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		DeskLineBooks::$fault = static function ( $m, $p, $q, $d ) {
			DeskLineBooks::$writes = 'PUT' === $m ? array( 'create_date' => '2026-12-18' ) : array();
			return null;
		};
		DeskLine::run();
		DeskLine::later( 1000 );
		$this->assertCount( 2, $this->date_puts() );
		$n = DeskLine::notes( 'date_moved' );
		$this->assertCount( 1, $n );
		$this->assertStringContainsString( '2026-03-04', $n[0]['message'] );
		$this->assertStringContainsString( '2026-12-18', $n[0]['message'] );
	}

	public function test_no_time_left_to_put_it_back(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-DKPC', array( 'body' => array( 'reference' => '' ) ) );
		DeskLine::pay( $i, 25000 );
		DeskLineBooks::$fault = static function ( $m, $p, $q, $d ) {
			$mark                  = isset( $d['invoice']['action_mark_as_sent'] );
			DeskLineBooks::$writes = $mark ? array( 'create_date' => '2026-12-18' ) : array();
			DeskLine::$now        += $mark ? 30 : 0;
			return null;
		};
		DeskLine::run();
		$this->assertSame( array(), $this->date_puts() );
		$this->assertCount( 1, DeskLine::notes( 'date_moved' ) );
	}

	/* ─────────────────────────── the reference ─────────────────────────── */

	public function test_the_reference_takes_the_numbers_place_once_it_is_done(): void {
		$d = DeskLine::doc( 'DESK-E-0304-REFA' );
		DeskLine::run();
		$this->assertSame( 'DESK-E-0304-REFA', DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['po_number'] );
		$this->assertCount( 1, $this->refs() );
		$this->assertSame( array( 'estimate' => array( 'po_number' => 'REF-1002', 'create_date' => '2026-03-04' ) ), $this->refs()[0]['data'], 'its date goes along' );
		$ops = array_column( DeskLineStore::$calls, 0 );
		$this->assertContains( 'fb.done', $ops );
		$this->assertSame( array(), $this->pending() );
		$this->assertStringNotContainsString( 'REF-1002', DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['notes'] );
		$this->assertDone( $d );
	}

	public function test_an_invoice_is_paid_marked_and_then_gets_its_reference(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-REFB' );
		DeskLine::pay( $i, 25000 );
		DeskLine::run();
		$steps = array_map( static function ( $q ) {
			$d = (array) reset( $q['data'] );
			return isset( $d['action_mark_as_sent'] ) ? 'mark' : ( 'PUT' === $q['method'] ? 'reference' : 'create ' . basename( $q['path'] ) );
		}, DeskLineBooks::sent() );
		$this->assertSame( array( 'create clients', 'create invoices', 'create payments', 'mark', 'reference' ), $steps );
	}

	public function test_no_reference_nothing_to_set(): void {
		DeskLine::doc( 'DESK-E-0304-REFC', array( 'body' => array( 'reference' => '  ' ) ) );
		DeskLine::run();
		$this->assertSame( array( array(), array() ), array( $this->refs(), $this->pending() ) );
	}

	public function test_a_reference_that_reads_like_a_temporary_number_is_never_written(): void {
		DeskLine::doc( 'DESK-E-0304-REFD', array( 'body' => array( 'reference' => 'see desk-e-0304-refx' ) ) );
		DeskLine::run();
		$this->assertSame( array( array(), array() ), array( $this->refs(), $this->pending() ) );
		$this->assertCount( 1, DeskLine::notes( 'reference_not_set' ) );
		$this->assertTrue( ZEST_Desk_Catchup::temp_like( 'x DESK-I-0304-REFA y' ) );
		$this->assertFalse( ZEST_Desk_Catchup::temp_like( 'DESK-1' ) );
	}

	public function test_a_reference_that_was_not_taken_is_tried_three_more_times(): void {
		$d = DeskLine::doc( 'DESK-E-0304-REFE' );
		$this->refs_fail( 'before', DeskLineBooks::answered( 502, '' ) );
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertSame( array( 'estimate', 'REF-1002', 0, '2026-03-04' ), array( $this->pending()[ $d ]['kind'], $this->pending()[ $d ]['reference'], $this->pending()[ $d ]['tries'], $this->pending()[ $d ]['date'] ) );
		DeskLine::later();
		DeskLine::later();
		$this->assertSame( 2, $this->pending()[ $d ]['tries'] );
		DeskLine::later();
		$this->assertSame( array(), $this->pending() );
		$this->assertCount( 4, $this->refs() );
		$n = DeskLine::notes( 'reference_not_set' );
		$this->assertCount( 1, $n );
		$this->assertStringNotContainsString( '12345', (string) json_encode( $n ) . $this->logged(), 'it can hold a postcode' );
	}

	public function test_what_earlier_runs_left_comes_before_anything_new(): void {
		$a = DeskLine::doc( 'DESK-E-0304-REFF' );
		$this->refs_fail( 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::doc( 'DESK-E-0304-REFG' );
		DeskLineBooks::$asked = array();
		$this->assertSame( 1, DeskLine::later()['refs'] );
		$w = DeskLineBooks::sent();
		$this->assertSame( 'REF-1002', $w[0]['data']['estimate']['po_number'] );
		$this->assertSame( 'REF-1002', $this->there( $a )['po_number'] );
	}

	public function test_two_of_them_at_most_before_new_ones(): void {
		$this->refs_fail( 'before', DeskLineBooks::curl( 7 ) );
		foreach ( array( 'A', 'B', 'C' ) as $x ) {
			DeskLine::doc( 'DESK-E-0304-RFT' . $x );
		}
		DeskLine::run();
		$this->assertCount( 3, $this->pending() );
		$this->all_well();
		$n                    = DeskLine::doc( 'DESK-E-0304-RFTN' );
		DeskLineBooks::$asked = array();
		DeskLine::later();
		$this->assertDone( $n );
		$first = array_slice( array_map( static function ( $q ) {
			return $q['method'];
		}, DeskLineBooks::sent() ), 0, 3 );
		$this->assertSame( array( 'PUT', 'PUT', 'POST' ), $first );
		DeskLine::later();
		$this->assertSame( array(), $this->pending() );
	}

	public function test_nothing_is_written_to_it_until_the_store_says_it_is_done(): void {
		$d = DeskLine::doc( 'DESK-E-0304-REFH' );
		DeskLineStore::$fault = static function ( $op ) {
			return 'fb.done' === $op ? 'bad_state' : null;
		};
		DeskLine::run();
		$this->assertArrayHasKey( $d, $this->pending(), 'noted before it is recorded done' );
		DeskLineStore::$fault = null;
		DeskLine::later();
		$this->assertCount( 0, $this->refs() );
		$this->assertSame( 0, $this->pending()[ $d ]['tries'], 'waiting is no try' );
	}

	public function test_the_store_had_it_done_though_its_answer_was_lost(): void {
		$d = DeskLine::doc( 'DESK-E-0304-REFJ' );
		DeskLineStore::$before = static function ( $op, $a ) {
			if ( 'fb.done' === $op ) {
				DeskLineStore::$docs[ $a['id'] ] = array_merge( DeskLineStore::$docs[ $a['id'] ], array( 'fb_state' => 'done', 'fb_id' => $a['fb_id'], 'fb_number' => $a['fb_number'] ?? null ) );
				DeskLineStore::$down             = true;
			}
		};
		$this->assertSame( 'store_unreachable', DeskLine::run()['why'] );
		$this->assertCount( 0, $this->refs() );
		DeskLineStore::$before = null;
		DeskLineStore::$down   = false;
		$this->assertSame( 1, DeskLine::later()['refs'] );
		$this->assertSame( 'REF-1002', $this->there( $d )['po_number'] );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_a_document_done_another_way_gets_no_reference(): void {
		$d = DeskLine::doc( 'DESK-E-0304-REFK' );
		$this->refs_fail( 'before', DeskLineBooks::curl( 7 ) );
		DeskLine::run();
		$this->all_well();
		DeskLineStore::$docs[ $d ]['fb_id'] = 'manual';
		$n                                  = count( $this->refs() );
		DeskLine::later();
		$this->assertCount( $n, $this->refs() );
		$this->assertSame( array(), $this->pending() );
		$this->assertCount( 1, DeskLine::notes( 'reference_not_set' ) );
	}

	/* ─────────────────────────── the reference, and a person's changes ─────────────────────────── */

	public function test_a_later_try_carries_the_date_a_person_gave_it(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RPAA' );
		$this->refs_fail( 'before', DeskLineBooks::answered( 503, '<html></html>' ) );
		DeskLine::run();
		$this->all_well();
		$this->redate( $d, '2026-03-10' );
		DeskLine::later();
		$this->assertSame( array( 'REF-1002', '2026-03-10' ), array( $this->there( $d )['po_number'], $this->there( $d )['create_date'] ) );
		$this->assertSame( array(), $this->dates() );
	}

	public function test_a_reference_that_landed_and_lost_its_answer_and_moved_the_date(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RPAB' );
		$this->moves_date( 'po_number', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::later();
		$this->assertSame( array( 'REF-1002', '2026-12-18' ), array( $this->there( $d )['po_number'], $this->there( $d )['create_date'] ), 'who moved it cannot be told' );
		$this->assertSame( array(), $this->date_puts() );
		$this->assertSame( array( '2026-03-04', '2026-12-18', 'unclear_write' ), array( $this->dates()[0]['knew'], $this->dates()[0]['now'], $this->dates()[0]['why'] ) );
		$this->assertCount( 1, $this->refs(), 'it reads as set: nothing more is written' );
		$this->assertSame( array(), $this->pending() );
	}

	public function test_a_reference_answered_without_the_document_is_not_a_plain_answer(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RPAC' );
		$this->moves_date( 'po_number', DeskLineBooks::answered( 200, array( 'response' => array( 'result' => array() ) ) ) );
		DeskLine::run();
		$this->all_well();
		DeskLine::later();
		$this->assertSame( '2026-12-18', $this->there( $d )['create_date'] );
		$this->assertCount( 1, $this->dates() );
		$this->assertSame( array(), $this->date_puts() );
	}

	public function test_a_reference_that_plainly_moved_the_date_has_it_put_back(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RPAD' );
		$this->moves_date( 'po_number' );
		DeskLine::run();
		$this->assertSame( array( 'REF-1002', '2026-03-04' ), array( $this->there( $d )['po_number'], $this->there( $d )['create_date'] ) );
		$this->assertCount( 1, $this->date_puts() );
		$this->assertSame( array(), $this->dates() );
	}

	public function test_no_time_to_put_it_back_the_next_run_does_unless_a_person_was_there(): void {
		foreach ( array( '2026-12-18' => '2026-03-04', '2026-03-10' => '2026-03-10' ) as $shows => $ends ) {
			DeskLine::reset();
			$d = DeskLine::doc( 'DESK-E-0304-RPAE' );
			DeskLineBooks::$fault = static function ( $m, $p, $q, $x ) {
				$hit                   = 'PUT' === $m && isset( $x['estimate']['po_number'] );
				DeskLineBooks::$writes = $hit ? array( 'create_date' => '2026-12-18' ) : array();
				DeskLine::$now        += $hit ? 30 : 0;
				return null;
			};
			DeskLine::run();
			$this->all_well();
			$this->assertTrue( $this->pending()[ $d ]['po_set'] );
			$this->redate( $d, $shows );
			DeskLine::later();
			$this->assertSame( $ends, $this->there( $d )['create_date'] );
			$this->assertSame( array(), $this->pending() );
			$this->assertCount( '2026-03-10' === $shows ? 1 : 0, $this->dates() );
			$this->assertCount( 1, $this->refs() );
		}
	}

	public function test_one_found_again_keeps_the_date_it_has_there(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RPAF' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		DeskLineBooks::$estimates[5001]['create_date'] = '2026-03-10';
		DeskLine::again( $d );
		DeskLine::later();
		$this->assertDone( $d );
		$this->assertSame( array( 'REF-1002', '2026-03-10' ), array( $this->there( $d )['po_number'], $this->there( $d )['create_date'] ) );
		$this->assertSame( array( '2026-03-04', '2026-03-10', 'found_again' ), array( $this->dates()[0]['knew'], $this->dates()[0]['now'], $this->dates()[0]['why'] ) );
	}

	/* ─────────────────────────── "Dates to check" ─────────────────────────── */

	public function test_checked_takes_off_exactly_what_was_on_the_screen(): void {
		$this->call( 'date_check', 'invoice', 'DESK-I-0304-DCAA', '7001', '2026-03-04', '2026-03-10', 'unclear_write' );
		$seen = array( 'invoice:7001' => $this->dates()[0]['at'] );
		$this->call( 'date_check', 'invoice', 'DESK-I-0304-DCAB', '7002', '2026-03-04', '2026-03-11', 'unclear_write' );
		$this->assertSame( 1, ZEST_Desk_Catchup::dates_check_clear( $seen ) );
		$this->assertSame( array( '7002' ), array_column( $this->dates(), 'fb_id' ) );
		// One that came again after the screen was drawn stays.
		$this->assertSame( 0, ZEST_Desk_Catchup::dates_check_clear( array( 'invoice:7002' => '2020-01-01T00:00:00Z' ) ) );
		$this->assertSame( 0, ZEST_Desk_Catchup::dates_check_clear( array( 'invoice:7002' => array() ) ) );
		$this->assertCount( 1, $this->dates() );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::LOCK ] = time() . ':a run';
		$this->assertSame( 'busy', ZEST_Desk_Catchup::dates_check_clear( $seen ) );
	}

	public function test_past_two_hundred_the_dropped_ones_are_counted(): void {
		foreach ( range( 1, 205 ) as $n ) {
			$this->call( 'date_check', 'invoice', '', (string) ( 7000 + $n ), '2026-03-04', '2026-03-10', 'unclear_write' );
		}
		$this->assertCount( 200, $this->dates() );
		$this->assertSame( array( '7006', 5 ), array( $this->dates()[0]['fb_id'], DeskLine::option( ZEST_Desk_Catchup::DATES_DROPPED ) ) );
		ZEST_Desk_Catchup::dates_check_clear( array(), 5 );
		$this->assertSame( 0, DeskLine::option( ZEST_Desk_Catchup::DATES_DROPPED ) );
	}
}
