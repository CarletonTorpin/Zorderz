<?php
/**
 * An opened Project's next step, from the facts alone (ZJOB_Project_Next::decide()): the first open step decides, one
 * step is never said twice, a visit is never offered beside a live job, and nothing is offered on what is called off.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-my-next.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-project-next.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-pack.php';

final class JobsProjectNextTest extends TestCase {

	const VISIT = array( 'line' => 'Fri Nov 27, 2 to 4 PM', 'passed' => false, 'move' => 5 );

	/** A sold Project with nothing on it, for somebody who may do everything; $over is laid over it. */
	private function decide( array $over = array() ): array {
		return ZJOB_Project_Next::decide( array_replace_recursive( array(
			'cancelled'     => false,
			'called_off'    => false,
			'finished'      => false,
			'quote'         => 'accepted',
			'sent'          => true,
			'jobs'          => array( 'live' => 0, 'unscheduled' => 0, 'sign_off' => false ),
			'orders'        => array( 'n' => 0, 'ordered' => 0, 'needed' => false, 'held' => '' ),
			'invoice_first' => false,
			'invoiced'      => null,
			'due'           => false,
			'install'       => null,
			'visit'         => null,
			'suggested'     => '',
			'may'           => array( 'jobs' => true, 'estimate' => true, 'orders' => true, 'book' => true ),
			'words'         => array( 'install' => 'Install', 'visit' => 'Site visit', 'book_install' => 'Book install', 'book_visit' => 'Book a site visit' ),
		), $over ) );
	}

	/** "key:go" of the main step, then of what stands beside it. */
	private function short( array $d ): array {
		return array_map( function ( $s ) { return $s ? $s['key'] . ':' . $s['go'] : null; }, array_merge( array( $d['main'] ), $d['more'] ) );
	}

	public function test_each_step_holds_up_what_comes_after_it(): void {
		$all = array(
			'jobs'          => array( 'live' => 2, 'unscheduled' => 1, 'sign_off' => true ),
			'orders'        => array( 'n' => 2, 'ordered' => 1 ),
			'invoice_first' => true,
			'invoiced'      => false,
		);
		$this->assertSame( 'sign_off', $this->decide( $all )['main']['key'] );
		$all['jobs']['sign_off'] = false;
		$this->assertSame( 'invoice', $this->decide( $all )['main']['key'] );
		$all['invoiced'] = true;
		$this->assertSame( array( 'orders', '1 of 2 orders not placed yet' ), array( $this->decide( $all )['main']['key'], $this->decide( $all )['main']['hint'] ) );
		$all['orders']['ordered'] = 2;
		$this->assertSame( 'Schedule the work', $this->decide( $all )['main']['label'] );
		$all['jobs']['unscheduled'] = 0;
		$this->assertSame( 'Finish the work', $this->decide( $all )['main']['label'] );
		$all['jobs']['live'] = 0;
		$this->assertSame( array( 'book:book', 'estimate:estimate' ), $this->short( $this->decide( $all ) ) );
		$this->assertSame( 'visit', $this->decide( $all + array( 'install' => self::VISIT ) )['main']['key'] );
		$all['finished'] = true;
		$this->assertNull( $this->decide( $all )['main'] );
		$this->assertSame( 'pay', $this->decide( $all + array( 'due' => true ) )['main']['key'] );
	}

	public function test_a_quote_waits_for_whoever_has_it(): void {
		$q = array( 'quote' => 'quoted' );
		$this->assertSame( array( 'send:estimate', 'book:book' ), $this->short( $this->decide( $q + array( 'sent' => false ) ) ), 'Estimates is offered once' );
		$this->assertSame( array( 'accept:', 'estimate:estimate', 'book:book' ), $this->short( $this->decide( $q ) ) );
		$this->assertSame( 'accept', $this->decide( $q + array( 'sent' => null ) )['main']['key'], 'nobody knows whether it was sent: it is not said to be unsent' );
		$d = $this->decide( $q + array( 'sent' => false, 'may' => array( 'estimate' => false ) ) );
		$this->assertSame( array( '', '' ), array( $d['main']['go'], $d['main']['hint'] ), 'said to somebody who cannot open it' );
		$this->assertSame( 'work', $this->decide( $q + array( 'jobs' => array( 'live' => 1 ) ) )['main']['key'], 'work that has begun is not waiting for a yes' );
	}

	public function test_the_two_visits_are_said_and_booked_apart(): void {
		$both = array( 'visit' => self::VISIT, 'install' => array( 'line' => 'Mon Nov 30', 'passed' => false, 'move' => 0 ) );
		$d    = $this->decide( array( 'quote' => 'quoted' ) + $both );
		$this->assertSame( array( 'Site visit booked', 5 ), array( $d['more'][1]['label'], $d['more'][1]['appt'] ), 'before the sale, the look at the job' );
		$this->assertCount( 2, $d['more'], 'and nothing of the install' );
		$d = $this->decide( $both );
		$this->assertSame( array( 'Install booked', 'Mon Nov 30', 0 ), array( $d['main']['label'], $d['main']['hint'], $d['main']['appt'] ), 'after it, the work' );
		$this->assertSame( array( 'visit:', 'estimate:estimate' ), $this->short( $d ) );
		$d = $this->decide( array( 'install' => array( 'passed' => true ) + self::VISIT ) );
		$this->assertSame( 'Install: the day has passed', $d['main']['label'] );
		$d = $this->decide( $both + array( 'orders' => array( 'n' => 1 ) ) );
		$this->assertSame( array( 'orders:orders', 'estimate:estimate', 'visit:' ), $this->short( $d ), 'an order still waits: the visit that is booked is said beside it' );
	}

	public function test_a_visit_is_never_offered_beside_a_live_job_nor_twice(): void {
		foreach ( array( array( 'jobs' => array( 'live' => 1 ) ), array( 'install' => self::VISIT ), array( 'finished' => true ), array( 'cancelled' => true ), array( 'called_off' => true ), array( 'may' => array( 'book' => false ) ) ) as $f ) {
			$this->assertNotContains( 'book:book', $this->short( $this->decide( $f ) ), json_encode( $f ) );
		}
		$this->assertSame( 1, count( array_keys( $this->short( $this->decide() ), 'book:book', true ) ), 'once, as the next step' );
		$this->assertSame( array( 'orders:orders', 'estimate:estimate', 'book:book' ), $this->short( $this->decide( array( 'orders' => array( 'n' => 1 ) ) ) ), 'or once beside it' );
		$this->assertSame( 'suggested Mon Nov 30, from estimate 1001', $this->decide( array( 'suggested' => 'suggested Mon Nov 30, from estimate 1001' ) )['main']['hint'] );
		$this->assertSame( array( 'book', 'Not on the calendar yet', '' ), array_values( array_intersect_key( $this->decide( array( 'may' => array( 'book' => false ) ) )['main'], array( 'key' => 1, 'label' => 1, 'go' => 1 ) ) ) );
	}

	public function test_what_is_called_off_offers_nothing(): void {
		$this->assertSame( array( null, 'estimate:estimate' ), $this->short( $this->decide( array( 'cancelled' => true, 'orders' => array( 'n' => 1 ) ) ) ) );
		$d = $this->decide( array( 'called_off' => true, 'orders' => array( 'n' => 1, 'held' => 'Don\'t order: cancelled' ) ) );
		$this->assertSame( array( 'called_off:', 'estimate:estimate' ), $this->short( $d ) );
	}

	public function test_a_held_order_says_what_it_waits_for_and_a_kind_that_is_ordered_opens_the_step(): void {
		$this->assertSame( 'Wait to order: not signed yet', $this->decide( array( 'orders' => array( 'n' => 1, 'held' => 'Wait to order: not signed yet' ) ) )['main']['label'] );
		$d = $this->decide( array( 'orders' => array( 'needed' => true ) ) );
		$this->assertSame( array( 'orders', 'no material order yet' ), array( $d['main']['key'], $d['main']['hint'] ), 'the same rule as My next\'s' );
	}

	public function test_money_is_said_only_when_somebody_knows(): void {
		$f = array( 'finished' => true );
		$this->assertNull( $this->decide( $f )['main'], 'no answer about money: nothing is claimed' );
		$this->assertSame( 'invoice', $this->decide( $f + array( 'invoiced' => false ) )['main']['key'] );
		$this->assertNull( $this->decide( $f + array( 'invoiced' => true ) )['main'] );
		$this->assertSame( 'book', $this->decide( array( 'invoiced' => false ) )['main']['key'], 'an invoice comes after the work, unless the business says otherwise' );
		$this->assertSame( 'book', $this->decide( array( 'invoice_first' => true ) )['main']['key'], 'nor is it claimed then without an answer' );
	}

	public function test_nothing_known_nothing_said(): void {
		$d = $this->decide( array( 'quote' => '', 'may' => array( 'book' => false ) ) );
		$this->assertSame( array( null, array() ), array( $d['main'], $d['more'] ) );
		$this->assertSame( array( null, 'book:book' ), $this->short( $this->decide( array( 'quote' => '', 'may' => array( 'estimate' => false ) ) ) ), 'a Project with neither a quote nor a job can still be booked' );
	}

	public function test_when_the_business_invoices_is_a_step_rule(): void {
		$was = $GLOBALS['zdz_test_options'] ?? array();
		$this->assertSame( 'finished', ZJOB_My_Next::step_rules()['invoice'] );
		foreach ( array( 'accepted' => 'accepted', 'finished' => 'finished', 'yesterday' => 'finished' ) as $set => $read ) {
			$GLOBALS['zdz_test_options'] = array( ZJOB_My_Next::RULES_OPTION => array( 'invoice' => array( 'when' => $set ) ) );
			$this->assertSame( $read, ZJOB_My_Next::step_rules()['invoice'] );
		}
		$GLOBALS['zdz_test_options'] = $was;
		$plan = ZJOB_Pack::plan( array( 'flows' => array( 'steps' => array( 'invoice' => array( 'when' => 'accepted' ), 'cut' => array( 'kinds' => array( 'Alpha' ) ) ) ) ) );
		$this->assertSame( array( 'write' => array( ZJOB_My_Next::RULES_OPTION => array( 'cut' => array( 'kinds' => array( 'alpha' ) ), 'invoice' => array( 'when' => 'accepted' ) ) ), 'refused' => array() ), $plan, 'and a pack may carry it' );
		$plan = ZJOB_Pack::plan( array( 'flows' => array( 'steps' => array( 'invoice' => array( 'when' => array( 'later' ) ) ) ) ) );
		$this->assertSame( array( array(), 'flows.steps.invoice.when' ), array( $plan['write'], $plan['refused'][0]['path'] ), 'anything else is refused and named' );
	}
}
