<?php
/**
 * Where a Project stands, from facts alone (ZJOB_Part_Stage::decide()); the business's settings for it (ZJOB_Stage_Rules, the
 * form and the Identity Pack); what closing out writes (ZJOB_Part_Closeout::plan()); the steps of the progress bar
 * (ZJOB_Part_Progress::decide()); and what a screen sends back (ZJOB_Project_Marks::token()).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = '' ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s, $breaks = false ) { return trim( strip_tags( (string) $s ) ); }
}

$zjob_stage_dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/';
require_once $zjob_stage_dir . 'class-zjob-project-parts.php';
foreach ( array( 'jobs', 'project-orders', 'my-next', 'project-people', 'parcels', 'sign-homes', 'ask-finished', 'pack' ) as $zjob_stage_file ) {
	require_once $zjob_stage_dir . 'class-zjob-' . $zjob_stage_file . '.php';
}
foreach ( array( 'stage', 'closeout', 'progress', 'agreement', 'search' ) as $zjob_stage_file ) {
	require_once $zjob_stage_dir . 'parts/class-zjob-part-' . $zjob_stage_file . '.php';
}

final class JobsProjectStageTest extends TestCase {

	const NOW  = 1796000000;
	const DAYS = array( 'quote_days' => 60, 'sold_days' => 60, 'finished_days' => 30 );

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZJOB_Stage_Rules::flush_memo();
	}
	protected function tearDown(): void { $this->setUp(); }

	/** What decide() says of these facts, as "stage section". */
	private static function stood( array $f, array $jobs = array() ): string {
		$f += array( 'state' => 'open', 'quote' => 'quoted', 'asked_on' => '2026-10-01', 'accepted_on' => '2026-10-05', 'installed_on' => '', 'done_on' => '2026-10-20', 'closed_reason' => '', 'closed_on' => '2026-11-01',
			'agr_state' => '', 'agr_on' => '', 'agr_refund_by' => '', 'receipt' => null, 'visit_ts' => 0, 'work_ts' => self::NOW - 86400, 'today' => '2026-11-29' );
		$f['jobs'] = $jobs + array( 'open' => 0, 'busy' => 0, 'done' => 0, 'cancelled' => 0 );
		$r         = ZJOB_Part_Stage::decide( $f, self::DAYS, self::NOW );
		return $r['stage'] . ' ' . $r['section'] . ( '' !== $r['since'] ? ' ' . $r['since'] : '' );
	}

	private static function old( int $days ): array { return array( 'work_ts' => self::NOW - $days * 86400 ); }

	public function test_by_its_estimate_its_visit_and_its_jobs(): void {
		foreach ( array(
			array( 'quote quote 2026-10-01', array() ),
			array( 'quote quote 2026-10-01', self::old( 60 ) ),
			array( 'quote older 2026-10-01', self::old( 61 ) ),
			array( 'accepted working 2026-10-05', array( 'quote' => 'accepted' ) ),
			array( 'accepted working 2026-10-05', array( 'quote' => 'invoiced' ) + self::old( 60 ) ),
			array( 'accepted older 2026-10-05', array( 'quote' => 'accepted' ) + self::old( 61 ) ),
			array( 'scheduled working', array( 'quote' => 'accepted', 'visit_ts' => self::NOW + 9 * 86400 ) + self::old( 200 ) ),
			array( 'scheduled working', array( 'quote' => 'accepted', 'visit_ts' => self::NOW - 7 * 86400 ) + self::old( 200 ) ),
			array( 'accepted older 2026-10-05', array( 'quote' => 'accepted', 'visit_ts' => self::NOW - 8 * 86400 ) + self::old( 200 ) ),
			array( 'accepted working 2026-10-05', self::old( 900 ), array( 'open' => 1 ) ),
			array( 'in_progress working', self::old( 900 ), array( 'open' => 1, 'busy' => 1 ) ),
			array( 'in_progress working', array(), array( 'open' => 1, 'done' => 2 ) ),
			array( 'installed done 2026-10-20', self::old( 30 ), array( 'done' => 2, 'cancelled' => 1 ) ),
			array( 'installed older 2026-10-20', self::old( 31 ), array( 'done' => 2 ) ),
			array( 'cancelled older', array( 'quote' => 'accepted' ), array( 'cancelled' => 1 ) ),
			array( 'cancelled older', array( 'state' => 'cancelled' ) ),
		) as $i => $c ) {
			$this->assertSame( $c[0], self::stood( $c[1], $c[2] ?? array() ), 'case ' . $i );
		}
	}

	public function test_a_mark_and_a_receipt_say_that_it_is_finished_and_do_not_move_it(): void {
		$sold = array( 'quote' => 'accepted' );
		$this->assertSame( 'installed working 2026-10-09', self::stood( $sold + array( 'installed_on' => '2026-10-09' ) ) );
		$this->assertSame( 'installed working 2026-10-11', self::stood( $sold + array( 'receipt' => array( 'proof' => true, 'day' => '2026-10-11' ) ) ) );
		$this->assertSame( 'installed older 2026-10-09', self::stood( $sold + array( 'installed_on' => '2026-10-09' ) + self::old( 61 ) ) );
		$this->assertSame( 'accepted working 2026-10-05', self::stood( $sold + array( 'receipt' => array( 'proof' => false, 'day' => '2026-10-11' ) ) ), 'a draft is no proof' );
		$this->assertSame( 'accepted working 2026-10-05', self::stood( $sold + array( 'receipt' => array( 'proof' => true, 'day' => '2026-10-11' ) ), array( 'open' => 1 ) ), 'nor is one beside an open job' );
	}

	public function test_closed_out_and_called_off(): void {
		$this->assertSame( 'closed done 2026-11-01', self::stood( array( 'closed_reason' => 'finished_receipt' ) + self::old( 30 ), array( 'open' => 1 ) ) );
		$this->assertSame( 'closed older 2026-11-01', self::stood( array( 'closed_reason' => 'finished_receipt' ) + self::old( 31 ) ), 'closing is not itself work' );
		$this->assertSame( 'closed older 2026-11-01', self::stood( array( 'closed_reason' => 'test' ) ) );
		$this->assertSame( 'cancelled older 2026-11-01', self::stood( array( 'closed_reason' => 'cancelled_the_customer_moved' ) ) );
		$off = array( 'quote' => 'accepted', 'agr_state' => 'cancelled', 'agr_on' => '2026-11-19' );
		$this->assertSame( 'cancelled working 2026-11-19', self::stood( $off + array( 'agr_refund_by' => '2026-11-29' ) ), 'through the last day the refund is due' );
		$this->assertSame( 'cancelled older 2026-11-19', self::stood( $off + array( 'agr_refund_by' => '2026-11-28' ) ) );
		$this->assertSame( 'cancelled working 2026-11-19', self::stood( $off + self::old( 900 ) ), 'with no day known, until somebody closes it' );
	}

	public function test_the_newest_thing_that_happened(): void {
		$this->assertSame( self::NOW - 5, ZJOB_Part_Stage::newest( array( 0, self::NOW - 5, self::NOW - 9 ), self::NOW ) );
		$this->assertSame( self::NOW - 9, ZJOB_Part_Stage::newest( array( self::NOW + 2 * 86400, self::NOW - 9 ), self::NOW ), 'a day far ahead is a typing slip' );
		$this->assertSame( array( 0, 0, 1790812800 ), array_map( array( 'ZJOB_Part_Stage', 'ts' ), array( '', '0000-00-00 00:00:00', '2026-10-01 00:00:00' ) ) );
		$this->assertSame( array( ',a,b_c,', '', array( 'a', 'b_c' ) ), array( ZJOB_Part_Stage::pack( array( 'a', 'B_c', 'a' ) ), ZJOB_Part_Stage::pack( array() ), ZJOB_Part_Stage::unpack( ',a,b_c,' ) ) );
	}

	public function test_the_business_s_own_rules(): void {
		$this->assertSame( self::DAYS, ZJOB_Stage_Rules::days() );
		$this->assertSame( array( 'finished_receipt', 'finished_no_receipt', 'cancelled', 'test' ), array_keys( ZJOB_Stage_Rules::reasons() ) );
		ZJOB_Stage_Rules::save( array( 'quote_days' => '90', 'sold_days' => '60', 'finished_days' => 'x', 'finished_word' => ' <b>Fitted</b> ', 'close_reasons' => "finished = Fitted, paper signed\r\nnothing\ncancelled = The customer moved" ) );
		$this->assertSame( array( 'quote_days' => 90 ) + self::DAYS, array_replace( self::DAYS, ZJOB_Stage_Rules::days() ) );
		$this->assertArrayNotHasKey( 'sold_days', get_option( ZJOB_Stage_Rules::OPTION ), 'a default is not stored' );
		$this->assertSame( array( 'Fitted', 'Mark as fitted' ), array( ZJOB_Stage_Rules::finished_word(), ZJOB_Stage_Rules::mark_words() ) );
		$this->assertSame( array( 'finished_fitted_paper_signed' => 'finished', 'cancelled_the_customer_moved' => 'cancelled' ), array_column( array_map( null, array_keys( ZJOB_Stage_Rules::reasons() ), array_column( ZJOB_Stage_Rules::reasons(), 'means' ) ), 1, 0 ) );
		$this->assertSame( 'Gone away', ZJOB_Stage_Rules::reason_label( 'cancelled_gone_away' ), 'a reason no longer on the list' );
		$this->assertSame( "finished = Fitted, paper signed\ncancelled = The customer moved", ZJOB_Stage_Rules::lines_of( array_values( ZJOB_Stage_Rules::reasons() ) ) );
	}

	public function test_an_identity_pack_sets_the_same(): void {
		$GLOBALS['zdz_test_options'][ ZJOB_Stage_Rules::OPTION ] = array( 'sold_days' => 45 );
		$plan = ZJOB_Pack::plan( array( 'flows' => array( 'projects' => array( 'quote_days' => 30, 'finished_days' => 0, 'finished_word' => 'Delivered', 'close_reasons' => array( array( 'label' => 'Delivered', 'means' => 'finished' ), array( 'label' => 'No', 'means' => 'maybe' ) ), 'odd' => 1 ) ) ) );
		$this->assertSame( array( 'quote_days' => 30, 'finished_word' => 'Delivered', 'close_reasons' => array( array( 'label' => 'Delivered', 'means' => 'finished' ) ), 'sold_days' => 45 ), $plan['write'][ ZJOB_Stage_Rules::OPTION ] );
		$this->assertSame( array( 'flows.projects.finished_days', 'flows.projects.close_reasons.1', 'flows.projects.odd' ), array_column( $plan['refused'], 'path' ) );
		$this->assertContains( 'projects', ZJOB_Pack::register( array() )['jobs']['paths']['flows'] );
		ZJOB_Pack::apply( array( 'flows' => array( 'projects' => array( 'finished_word' => 'Delivered' ) ) ) );
		$this->assertSame( 'Delivered', ZJOB_Stage_Rules::finished_word() );
	}

	public function test_what_a_screen_sends_back(): void {
		$m = 'ZJOB_Project_Marks';
		$this->assertSame( 'open|2026-10-02|', $m::token( 'open', array( 'installed_on' => '2026-10-02' ) + $m::NONE ) );
		$this->assertSame( array( 'state' => 'active', 'on' => '', 'reason' => 'cancelled_x' ), $m::parse_token( 'active||cancelled_x' ) );
		foreach ( array( '', 'open', 'open|', '|x|', 'open|2026-1-1|', "open||' OR 1" ) as $bad ) {
			$this->assertNull( $m::parse_token( $bad ), $bad );
		}
		$this->assertSame( array( '2026-10-02', '', '', '' ), array_map( array( $m, 'day' ), array( '2026-10-02 10:00:00', '0000-00-00', null, 'soon' ) ) );
	}

	public function test_what_closing_and_reopening_write(): void {
		$c     = 'ZJOB_Part_Closeout';
		$none  = ZJOB_Project_Marks::NONE;
		$rules = ZJOB_Stage_Rules::reasons();
		$want  = array( 'state' => 'open', 'on' => '', 'reason' => '' );
		$at    = '2026-11-01 10:00:00';
		$this->assertNull( $c::plan( 'finished_receipt', $want, $none, '', $rules, 5, $at ), 'finished on no day' );
		$this->assertSame( array( array( 'closed_reason' => 'finished_receipt', 'closed_by' => 5, 'closed_at' => $at, 'installed_on' => '2026-10-30', 'installed_by' => 5, 'installed_at' => $at ), 'finished_receipt|2026-10-30' ), $c::plan( 'finished_receipt', $want, $none, '2026-10-30', $rules, 5, $at ) );
		$this->assertSame( array( 'closed_reason', 'closed_by', 'closed_at' ), array_keys( $c::plan( 'finished_receipt', array( 'on' => '2026-10-01' ) + $want, $none, '2026-10-30', $rules, 5, $at )[0] ), 'one that is marked keeps its day' );
		$this->assertNull( $c::plan( 'cancelled', array( 'reason' => 'test' ) + $want, $none, '', $rules, 5, $at ), 'closed already' );
		$this->assertNull( $c::plan( '', $want, $none, '', $rules, 5, $at ), 'nothing to reopen' );
		$shut = array( 'installed_on' => '2026-10-30', 'installed_by' => 5, 'installed_at' => $at, 'closed_reason' => 'finished_receipt', 'closed_by' => 5, 'closed_at' => $at ) + $none;
		$back = array( 'state' => 'open', 'on' => '2026-10-30', 'reason' => 'finished_receipt' );
		$this->assertArrayHasKey( 'installed_on', $c::plan( '', $back, $shut, '', $rules, 6, $at )[0], 'the mark that closing wrote goes with it' );
		$this->assertArrayNotHasKey( 'installed_on', $c::plan( '', $back, array( 'installed_at' => '2026-10-30 09:00:00' ) + $shut, '', $rules, 6, $at )[0], 'one of its own stays' );
		$this->assertArrayNotHasKey( 'installed_on', $c::plan( '', $back, array( 'installed_by' => 9 ) + $shut, '', $rules, 6, $at )[0] );
	}

	public function test_a_day_somebody_may_record(): void {
		$d = array( 'ZJOB_Part_Install', 'valid_day' );
		$this->assertSame( array( '2026-11-29', '2000-01-01', '', '', '', '' ), array( $d( '2026-11-29', '2026-11-29' ), $d( '2000-01-01', '2026-11-29' ), $d( '2026-11-30', '2026-11-29' ), $d( '1999-12-31', '2026-11-29' ), $d( '2026-02-30', '2026-11-29' ), $d( "2026-11-01\n", '2026-11-29' ) ) );
	}

	/** The steps of these facts, "key:state" each. */
	private static function bar( array $f ): string {
		$f = array_replace_recursive( array( 'quote' => array( 'sent' => true, 'note' => 'Sent Thu Oct 1' ), 'accepted' => false, 'accepted_on' => '', 'accepted_on_ymd' => '', 'signed_via' => '', 'signed_on' => '', 'called_off' => false, 'cancelled_on' => '', 'closed' => false,
			'money' => null, 'invoice_first' => false, 'orders' => array( 'n' => 0, 'ordered' => 0, 'checked' => 0, 'on' => '' ), 'calendar' => true, 'visit' => null, 'suggested' => '', 'jobs' => array( 'live' => 0, 'done' => 0, 'open' => 0, 'begun' => 0 ),
			'finished' => false, 'finished_on' => '', 'marked' => '', 'receipt' => null ), $f );
		return implode( ' ', array_map( static function ( $s ) { return $s['key'] . ':' . $s['at'] . ( '' !== $s['note'] ? '(' . $s['note'] . ')' : '' ); }, ZJOB_Part_Progress::decide( $f ) ) );
	}

	const BILL = array( 'invoiced' => true, 'invoices' => 1, 'invoiced_on' => 'Mon Oct 5', 'invoiced_on_ymd' => '2026-10-05', 'paid' => false, 'paid_on' => '', 'due' => '$50.00' );

	public function test_the_steps_of_the_bar(): void {
		$this->assertSame( 'quote:done(Sent Thu Oct 1) accepted:now scheduled:next installed:next', self::bar( array() ) );
		$this->assertSame( 'quote:done(Sent Thu Oct 1) accepted:now installed:next', self::bar( array( 'calendar' => false ) ), 'no calendar, no such step' );
		$sold = array( 'accepted' => true, 'accepted_on' => 'Tue Oct 6', 'accepted_on_ymd' => '2026-10-06' );
		$this->assertSame( 'quote:done(Sent Thu Oct 1) accepted:done(Recorded Tue Oct 6) ordered:part(1 of 2 ordered) scheduled:part(Suggested Fri) installed:next', self::bar( $sold + array( 'orders' => array( 'n' => 2, 'ordered' => 1 ), 'suggested' => 'Suggested Fri' ) ) );
		$this->assertSame( 'quote:done(Sent Thu Oct 1) accepted:done(By Mon Oct 5 (invoiced)) invoiced:done(Mon Oct 5) scheduled:now installed:next paid:next($50.00 still due)', self::bar( $sold + array( 'money' => self::BILL ) ), 'an invoice from before it was recorded says by when it was accepted; one that went out before the work stands there' );
		$this->assertSame( 'quote:done(Sent Thu Oct 1) accepted:done(Recorded Tue Oct 6) scheduled:now installed:next invoiced:next paid:next', self::bar( $sold + array( 'money' => array( 'invoiced' => false, 'invoices' => 0, 'invoiced_on' => '', 'invoiced_on_ymd' => '', 'due' => '' ) + self::BILL ) ), 'else after the work' );
		$this->assertStringContainsString( 'accepted:done(Recorded Tue Oct 6) invoiced:now scheduled:next', self::bar( $sold + array( 'invoice_first' => true, 'money' => array( 'invoiced' => false, 'invoices' => 0, 'invoiced_on' => '', 'invoiced_on_ymd' => '', 'due' => '' ) + self::BILL ) ), 'or before it, for a business that invoices first' );
		$this->assertSame( 'quote:done(Signed on paper Mon) accepted:done(Signed on paper Mon) scheduled:now installed:next', self::bar( array( 'accepted' => true, 'signed_via' => 'paper', 'signed_on' => 'Mon', 'quote' => array( 'sent' => false, 'note' => 'Not sent yet' ) ) ) );
		$this->assertSame( 'quote:done(Sent Thu Oct 1) accepted:done(Recorded Tue Oct 6) cancelled:done(By the customer) scheduled:next installed:next', self::bar( $sold + array( 'called_off' => true ) ), 'after a cancellation nothing is next' );
		$this->assertStringNotContainsString( ':now', self::bar( $sold + array( 'closed' => true ) ) );
		$this->assertStringEndsWith( 'scheduled:done installed:done(Receipt Fri)', self::bar( $sold + array( 'finished' => true, 'receipt' => array( 'proof' => true, 'on' => 'Fri' ) ) ) );
		$this->assertStringEndsWith( 'installed:part(Receipt; work still open)', self::bar( $sold + array( 'jobs' => array( 'live' => 1, 'open' => 1 ), 'receipt' => array( 'proof' => true, 'on' => 'Fri' ) ) ) );
		$this->assertStringEndsWith( 'scheduled:done(Mon 10:00) installed:part(Visit was Mon 10:00)', self::bar( $sold + array( 'visit' => array( 'line' => 'Mon 10:00', 'passed' => true ) ) ) );
		$this->assertStringEndsWith( 'installed:part(1 of 3 done)', self::bar( $sold + array( 'jobs' => array( 'live' => 3, 'done' => 1, 'open' => 2 ) ) ) );
	}

	public function test_a_deleted_project_and_words_are_looked_for_plainly(): void {
		$this->assertSame( 'casey exampleton', ZJOB_Part_Search::fold( "  Casey \t Exampleton " ) );
		$this->assertSame( array_merge( ZJOB_Part_Stage::SECTIONS, array( ZJOB_Part_Stage::TESTS ) ), array_values( array_filter( array_map( 'strval', array_keys( ZJOB_Part_Search::PLACE ) ), 'strlen' ) ), 'the search knows every section, in the list\'s order' );
	}
}
