<?php
/**
 * Dot Plot's rules, without a database: which days a mark falls on, whose it is, what may stand on one plot, and how rows
 * are ordered. What each app's marks count is tests/integration/StatementsDotPlotTest.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/dotplot-app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/class-zsch-my-counts.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/class-zsch-dotplot-source.php';

final class DotPlotTest extends TestCase {

	private $was;

	protected function setUp(): void {
		foreach ( array( 'zdz_test_filters', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_user_meta', 'zdz_test_users', 'zdz_test_transients' ) as $g ) {
			$this->was[ $g ] = $GLOBALS[ $g ] ?? null;
			$GLOBALS[ $g ]   = array();
		}
		$steps = static function ( string $key, string $label, int $stage, array $more = array() ) {
			return $more + array( 'key' => $key, 'label' => $label, 'entities' => array( 'party' ), 'family' => 'sale', 'stage' => (string) $stage, 'marks' => array( 'count' => static function () { return array( 'rows' => array() ); } ) );
		};
		$GLOBALS['zdz_test_filters']['zdz_report_sources'] = static function () use ( $steps ) {
			$one = static function ( string $key, array $more = array() ) { return $more + array( 'key' => $key, 'label' => ucfirst( $key ), 'entities' => array( 'party' ), 'marks' => array( 'count' => static function () { return array( 'rows' => array() ); } ) ); };
			return array(
				$steps( 'paid', 'Paid', 7, array( 'money_class' => true ) ), $one( 'photo' ), $steps( 'written', 'Written', 1 ), $steps( 'sent', 'Sent', 2 ), $steps( 'accepted', 'Accepted', 5 ), $steps( 'invoiced', 'Invoiced', 6 ),
				$one( 'survey' ), $one( 'lead' ),
				array( 'key' => 'visit', 'label' => 'Visit', 'entities' => array( 'salesperson', 'customer' ), 'event_types' => array( 'visit.done' ) ),
				$one( 'nonsense', array( 'marks' => array( 'table' => 'x', 'stamp' => 'y', 'clock' => 'moon', 'by' => array( 'party' => 'z' ) ) ) ),
			);
		};
		ZDP_Marks::flush();
		ZDP_Rows::flush();
	}

	protected function tearDown(): void {
		foreach ( $this->was as $g => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $g ] );
			} else {
				$GLOBALS[ $g ] = $v;
			}
		}
		ZDP_Marks::flush();
		ZDP_Rows::flush();
	}

	/* ── what there is ── */

	public function test_the_marks_there_are(): void {
		$this->assertSame( array( 'written', 'sent', 'accepted', 'invoiced', 'paid', 'photo', 'survey', 'lead', 'visit' ), array_keys( ZDP_Marks::all() ), 'steps of one thing together and in order; one that does not say how it is counted is left out' );
		$this->assertSame( array( 'party', 'customer' ), array_keys( ZDP_Rows::all() ), 'an event may name a kind of row of its own' );
		$this->assertSame( array( 'party', 'customer' ), ZDP_Marks::get( 'visit' )['rows'], 'a salesperson is a person' );
		$this->assertSame( 'zdz_report_app_counts_it', ZDZ_Report_Sources::read( array( 'source' => 'photo', 'entity' => 'party', 'window' => array( 'from' => '2026-01-01', 'to' => '2026-01-31' ), '__viewer' => 1 ) )['error'], 'never read as events: none would be found' );
	}

	/* ── which day ── */

	public function test_days_around_a_change_of_the_clocks(): void {
		$zone = new DateTimeZone( 'America/Chicago' );
		$this->assertSame( array( array( 'from' => '2026-07-01 05:00:00', 'to' => '2026-07-04 05:00:00', 'shift' => -18000 ) ), ZDP_Marks::spans( 'utc', '2026-07-01', '2026-07-03', $zone ) );
		$cut = ZDP_Marks::spans( 'utc', '2026-10-30', '2026-11-02', $zone );
		$this->assertSame( array(
			array( 'from' => '2026-10-30 05:00:00', 'to' => '2026-11-01 07:00:00', 'shift' => -18000 ),
			array( 'from' => '2026-11-01 07:00:00', 'to' => '2026-11-03 06:00:00', 'shift' => -21600 ),
		), $cut );
		// every moment of those days, half an hour apart, on its own day
		$at  = new DateTimeImmutable( '2026-10-30 00:00:00', $zone );
		$end = new DateTimeImmutable( '2026-11-03 00:00:00', $zone );
		for ( ; $at < $end; $at = $at->modify( '+30 minutes' ) ) {
			$utc = gmdate( 'Y-m-d H:i:s', $at->getTimestamp() );
			$in  = array_values( array_filter( $cut, static function ( $s ) use ( $utc ) { return $utc >= $s['from'] && $utc < $s['to']; } ) );
			$this->assertCount( 1, $in );
			$this->assertSame( $at->format( 'Y-m-d' ), gmdate( 'Y-m-d', $at->getTimestamp() + $in[0]['shift'] ) );
		}
		$this->assertSame( array( array( 'from' => '2026-10-30 00:00:00', 'to' => '2026-11-03 00:00:00', 'shift' => 0 ) ), ZDP_Marks::spans( 'site', '2026-10-30', '2026-11-02', $zone ) );
		$this->assertSame( array( array( 'from' => '2026-10-30', 'to' => '2026-11-03', 'shift' => 0 ) ), ZDP_Marks::spans( 'day', '2026-10-30', '2026-11-02', $zone ) );
	}

	/* ── whose ── */

	public function test_a_name_two_people_share_is_nobodys(): void {
		$GLOBALS['zdz_test_user_roles'] = array( 5 => array( 'zdz_sales' ), 6 => array( 'zdz_sales' ), 7 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_user_names'] = array( 5 => 'Alex Example', 6 => 'alex example ', 7 => 'Jordan Example' );
		$this->assertSame( array( 'raw' => array( 'Jordan Example' ), 'row' => array( 'jordan example' => '7' ) ), ZDP_Marks::who( 'name', false, array( 'keys' => array( '5', '6', '7' ) ) ) );
		$this->assertSame( array( 'raw' => array( 5, 0 ), 'row' => array( '5' => '5', '0' => '-1' ) ), ZDP_Marks::who( 'account', true, array( 'keys' => array( '5', '-1' ) ) ) );
		$this->assertSame( array( 5 ), ZDP_Marks::who( 'account', false, array( 'keys' => array( '5', '-1' ) ) )['raw'], 'what must be somebody\'s is not nobody\'s' );
	}

	public function test_an_appointment_counts_as_in_the_schedule(): void {
		$zone = new DateTimeZone( 'America/Chicago' );
		$row  = static function ( int $id, int $owner, string $a, string $b, array $on = array() ) { return array( 'id' => $id, 'owner_user_id' => $owner, 'participant_ids' => $on, 'start_utc' => $a, 'end_utc' => $b ); };
		$rows = array(
			$row( 1, 5, '2026-03-04 15:00:00', '2026-03-04 16:00:00' ),
			$row( 1, 5, '2026-03-04 15:00:00', '2026-03-04 16:00:00' ),              // the same one twice
			$row( 1, 5, '2026-03-05 15:00:00', '2026-03-05 16:00:00' ),              // it repeats
			$row( 2, 6, '2026-03-05 03:00:00', '2026-03-05 08:00:00', array( 5 ) ),  // from the evening of the 4th into the 5th
			$row( 3, 6, '2026-03-07 06:00:00', '2026-03-08 06:00:00', array( 7 ) ),  // all of the 7th
			$row( 4, 5, '2026-03-08 06:00:00', '2026-03-08 06:00:00' ),              // no length, at midnight
			$row( 5, 5, '', '' ),
		);
		$day = new DateTimeImmutable( '2026-03-03 00:00:00', $zone );
		$sum = ZSCH_Dotplot_Source::by_day( $rows, $day, $day->modify( '+7 days' ), array( 5 => 0, 6 => 1 ) );
		foreach ( array( 5, 6 ) as $uid ) {
			for ( $i = 0; $i < 7; $i++ ) {
				$d = $day->modify( "+{$i} days" );
				$n = ZSCH_My_Counts::tally( ZSCH_My_Counts::mine( $rows, $uid ), $d->getTimestamp(), $d->modify( '+1 day' )->getTimestamp(), 0 )['n'];
				$this->assertSame( $n, $sum[ $uid . '|' . $d->format( 'Y-m-d' ) ] ?? 0, $uid . ' on ' . $d->format( 'Y-m-d' ) );
			}
		}
		$this->assertSame( array( 2, 2, 1 ), array( $sum['5|2026-03-04'], $sum['5|2026-03-05'], $sum['5|2026-03-08'] ) );
		$this->assertSame( array(), array_filter( array_keys( $sum ), static function ( $k ) { return 0 === strpos( $k, '7|' ); } ), 'only the people asked about' );
	}

	/* ── what one plot may hold ── */

	private function no( array $spec ): string {
		$r = ZDP_Spec::check( $spec + array( 'rows' => 'party', 'marks' => array( 'photo' ) ) );
		$this->assertInstanceOf( WP_Error::class, $r );
		return $r->get_error_message();
	}

	public function test_a_plot(): void {
		$s = ZDP_Spec::check( array( 'rows' => 'party', 'marks' => array( 'sent', 'written', 'accepted' ), 'draw' => 'spans', 'group' => array( 'role' ), 'sort' => array( 'by' => 'total', 'dir' => 'desc' ), 'top' => 12, 'title' => ' A sale ' ) );
		$this->assertSame( array( 'party', array( 'last' => 84 ), array( 'written', 'sent', 'accepted' ), 'spans', array( 'role' ), array( 'by' => 'total', 'dir' => 'desc' ), 12, 'A sale', 'sale' ), array_values( $s ) );
		$this->assertSame( $s, ZDP_Spec::check( array_diff_key( $s, array( 'family' => 1 ) ) ), 'checked again it is the same' );
		$this->assertSame( 'Photo, Survey, by day: people', ZDP_Spec::name( ZDP_Spec::check( array( 'rows' => 'party', 'marks' => array( 'survey', 'photo' ) ) ) ) );
		$this->assertCount( 28, ZDP_Spec::days( ZDP_Spec::check( array( 'rows' => 'party', 'marks' => array( 'photo' ), 'window' => array( 'last' => 28 ) ) ) ) );
		$days = ZDP_Spec::days( ZDP_Spec::check( array( 'rows' => 'party', 'marks' => array( 'photo' ), 'window' => array( 'from' => '2024-02-26', 'to' => '2024-03-04' ) ) ) );
		$this->assertSame( array( 8, '2024-02-29', '2024-03-04' ), array( count( $days ), $days[3], $days[7] ) );
	}

	public function test_three_marks_or_four_steps_of_one_thing(): void {
		$this->assertStringStartsWith( 'Three things', $this->no( array( 'marks' => array( 'photo', 'survey', 'lead', 'written' ) ) ) );
		$this->assertIsArray( ZDP_Spec::check( array( 'rows' => 'party', 'marks' => array( 'written', 'sent', 'accepted', 'invoiced' ) ) ) );
		$this->assertStringStartsWith( 'Four steps', $this->no( array( 'marks' => array( 'written', 'sent', 'accepted', 'invoiced', 'paid' ) ) ) );
		$this->assertCount( 1, ZDP_Spec::check( array( 'rows' => 'party', 'marks' => array( 'photo', 'photo' ) ) )['marks'], 'one twice is one' );
	}

	public function test_what_does_not_fit_is_refused_with_a_sentence(): void {
		$this->assertStringContainsString( 'no field called “DROP TABLE”', $this->no( array( 'DROP TABLE;' => 1 ) ) );
		$this->assertStringContainsString( 'A person on the team, Customer', $this->no( array( 'rows' => 'planet' ) ) );
		$this->assertStringContainsString( 'called “estimate.gone”', $this->no( array( 'marks' => array( 'estimate.gone' ) ) ) );
		$this->assertStringContainsString( '“Photo” does not go on rows of this kind (Customer)', $this->no( array( 'rows' => 'customer' ) ) );
		$this->assertStringContainsString( 'Pick at least one', $this->no( array( 'marks' => array() ) ) );
		$this->assertStringContainsString( 'not steps of one thing', $this->no( array( 'marks' => array( 'photo', 'sent' ), 'draw' => 'spans' ) ) );
		$this->assertStringContainsString( 'one thing at a time', $this->no( array( 'marks' => array( 'photo', 'sent' ), 'draw' => 'density' ) ) );
		$this->assertStringContainsString( 'dots', $this->no( array( 'draw' => array( 'x' ) ) ) );
		$this->assertStringContainsString( 'grouped by: Role', $this->no( array( 'group' => array( 'shoe size' ) ) ) );
		$this->assertStringContainsString( 'cannot be grouped', $this->no( array( 'rows' => 'customer', 'marks' => array( 'visit' ), 'group' => array( 'role' ) ) ) );
		$this->assertStringContainsString( 'sorted by: Name, When they joined, First activity', $this->no( array( 'sort' => array( 'by' => 'user_pass' ) ) ) );
		foreach ( array( array( 'last' => 6 ), array( 'last' => 367 ), array( 'last' => 'many' ), array( 'from' => '2025-01-01', 'to' => '2026-01-02' ), array( 'from' => '2026-01-01', 'to' => '2026-01-03' ) ) as $w ) {
			$this->assertStringContainsString( 'between 7 and 366 days', $this->no( array( 'window' => $w ) ), json_encode( $w ) );
		}
		foreach ( array( array( 'from' => '2026-02-30', 'to' => '2026-03-20' ), array( 'from' => '2026-03-20', 'to' => '2026-03-01' ), array( 'from' => '2026-03-20' ) ) as $w ) {
			$this->assertStringContainsString( 'two dates', $this->no( array( 'window' => $w ) ) );
		}
		$this->assertInstanceOf( WP_Error::class, ZDP_Spec::check( 'not json' ) );
	}

	/* ── rows ── */

	public function test_where_a_rows_dots_begin_and_its_longest_silence(): void {
		$this->assertSame( array( 'first' => 2, 'last' => 9, 'total' => 6, 'gap' => 5, 'days' => 3 ), ZDP_Grid::stats( array( 9 => array( 1 ), 2 => array( 1, 3 ), 3 => array( 1 ) ), 12 ) );
		$this->assertSame( 8, ZDP_Grid::stats( array( 3 => array( 1 ) ), 12 )['gap'], 'the silence up to today counts' );
		$this->assertSame( array( 'first' => null, 'last' => null, 'total' => 0, 'gap' => 12, 'days' => 0 ), ZDP_Grid::stats( array(), 12 ) );
		$sorted = static function ( string $by, string $dir ) {
			$m = new ReflectionMethod( 'ZDP_Grid', 'sorted' );
			$m->setAccessible( true );
			$rows  = array( array( 'key' => 'a', 'label' => 'Alex' ), array( 'key' => 'b', 'label' => 'Blake' ), array( 'key' => 'c', 'label' => 'Casey' ), array( 'key' => 'd', 'label' => 'Devin' ) );
			$stats = array( 'a' => ZDP_Grid::stats( array(), 12 ), 'b' => ZDP_Grid::stats( array( 5 => array( 4 ) ), 12 ), 'c' => ZDP_Grid::stats( array( 1 => array( 1 ) ), 12 ), 'd' => ZDP_Grid::stats( array( 5 => array( 1 ) ), 12 ) );
			return implode( '', array_column( $m->invoke( null, $rows, $stats, $by, $dir ), 'key' ) );
		};
		$this->assertSame( array( 'cbda', 'bdca', 'bcda', 'acbd' ), array( $sorted( 'first', 'asc' ), $sorted( 'first', 'desc' ), $sorted( 'total', 'desc' ), $sorted( 'gap', 'desc' ) ), 'a row without dots has no first one: it is last either way' );
	}

	/* ── who ── */

	public function test_money_and_marks_for_administrators(): void {
		$own = array( 'tier' => 'own', 'money' => false, 'viewer' => 5, 'people' => array( 5 ) );
		$this->assertFalse( ZDP_Marks::may( ZDP_Marks::get( 'paid' ), $own ) );
		$this->assertTrue( ZDP_Marks::may( ZDP_Marks::get( 'paid' ), array( 'money' => true ) + $own ) );
		$this->assertTrue( ZDP_Marks::may( ZDP_Marks::get( 'photo' ), $own ) );
		$this->assertFalse( ZDP_Marks::may( ZDP_Marks::get( 'photo' ), array( 'tier' => 'none' ) + $own ) );
		$admin = array( 'admin' => true ) + ZDP_Marks::get( 'photo' );
		$this->assertSame( array( false, true ), array( ZDP_Marks::may( $admin, $own ), ZDP_Marks::may( $admin, array( 'tier' => 'all' ) + $own ) ) );
		$its_own           = ZDP_Marks::get( 'photo' );
		$its_own['marks'] += array( 'may' => static function ( $ctx ) { return 6 === $ctx['viewer']; } );
		$this->assertSame( array( false, true ), array( ZDP_Marks::may( $its_own, $own ), ZDP_Marks::may( $its_own, array( 'viewer' => 6 ) + $own ) ) );
	}

	public function test_a_mark_that_cannot_be_read_is_not_none(): void {
		$m          = ZDP_Marks::get( 'photo' );
		$m['marks'] = array( 'count' => static function () { throw new RuntimeException( 'db' ); } );
		$q          = array( 'rows' => 'party', 'keys' => array( '5' ), 'from' => '2026-01-01', 'to' => '2026-01-31', 'viewer' => 5, 'tier' => 'own' );
		$log        = ini_set( 'error_log', '/dev/null' );
		$this->assertNull( ZDP_Marks::count( $m, $q ) );
		ini_set( 'error_log', (string) $log );
		$m['marks'] = array( 'count' => static function () { return array( 'rows' => array( array( '5', '2026-01-02', 3 ) ) ); } );
		$this->assertSame( array( 'rows' => array( array( '5', '2026-01-02', 3 ) ), 'unmatched' => 0, 'names' => array() ), ZDP_Marks::count( $m, $q ) );
	}
}
