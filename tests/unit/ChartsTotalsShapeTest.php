<?php
/**
 * What may cross the totals door of Charts, in either direction (ZCH_Agg_Shape):
 *
 *   - a spec is rebuilt from the list of what this level allows; any other key or value refuses the whole of it, and
 *     dollars need the right to them;
 *   - the hub's answer is rebuilt from the fields this level has: no planted field, name or free sentence passes, a row
 *     passes only when it plainly shows, and an answer with no row left reads as "fewer than 5" does;
 *   - a total is shown only where it says nothing that the rows do not: never for a table whose rows can overlap;
 *   - Privacy View is given only the labels the reply itself holds.
 *
 * Invented towns, products and figures.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';

final class ChartsTotalsShapeTest extends TestCase {

	/** The hub's answer to "jobs by town in 2025", with anything changed. */
	public static function reply( array $change = array() ): array {
		return $change + array(
			'status'  => 'ok',
			'intent'  => 'chart',
			'title'   => 'Jobs by town, 2025',
			'measure' => array( 'key' => 'jobs', 'label' => 'Jobs' ),
			'split'   => array( 'key' => 'area', 'label' => 'Town' ),
			'grain'   => array( 'key' => 'none', 'label' => 'No time split' ),
			'spec'    => array( 'measure' => 'jobs', 'periods' => array( '2025' ), 'split' => 'area' ),
			'chips'   => array( array( 'k' => 'measure', 'label' => 'Jobs' ), array( 'k' => 'when', 'label' => '2025' ), array( 'k' => 'not', 'label' => 'Not Benches' ) ),
			'read_as' => array( 'Measure: Jobs', 'Towns: every town' ),
			'columns' => array( 'period', 'group', 'value', 'small' ),
			'rows'    => array( array( '2025', 'Northtown', 40, false ), array( '2025', 'Springfield', 25, false ) ),
			'periods' => array( '2025' ),
			'groups'  => array( 'Northtown', 'Springfield' ),
			'total'   => array( 'value' => 65 ),
			'caption' => 'Largest: Northtown, 40.',
			'notes'   => array( 'A group with fewer than 5 customers is never listed here and is in no total.' ),
			'meta'    => array( 'hub_version' => '1.0.0', 'through' => '2025-12-31', 'min_customers' => 5, 'source' => 'spec' ),
		);
	}
	private static function measured( string $key, string $split, array $figures, $total ): array {
		$rows = array();
		foreach ( $figures as $i => $v ) {
			$rows[] = array( '2025', 'Group ' . $i, $v, false );
		}
		return ZCH_Agg::shape( self::reply( array( 'measure' => array( 'key' => $key, 'label' => 'x' ), 'split' => array( 'key' => $split, 'label' => 'x' ), 'rows' => $rows, 'total' => $total ) ), true );
	}
	/** The hub's lists. */
	public static function lists( array $change = array(), array $filters = array() ): array {
		return $change + array(
			'status'        => 'ok',
			'min_customers' => 5,
			'measures'      => array( array( 'key' => 'jobs', 'label' => 'Jobs' ), array( 'key' => 'customers', 'label' => 'Distinct customers' ), array( 'key' => 'revenue', 'label' => 'Revenue' ) ),
			'grains'        => array( array( 'key' => 'none', 'label' => 'No time split' ), array( 'key' => 'year', 'label' => 'By year' ) ),
			'splits'        => array( array( 'key' => 'none', 'label' => 'No grouping' ), array( 'key' => 'area', 'label' => 'Town' ), array( 'key' => 'zip', 'label' => 'ZIP code' ), array( 'key' => 'tag_brand', 'label' => 'Brand' ) ),
			'filters'       => $filters + array(
				'areas'      => array( 'Northtown', 'Springfield' ),
				'regions'    => array( 'North side' ),
				'zips'       => array( '12345', '12346' ),
				'zip_places' => array( 'Sampletown' ),
				'products'   => array( 'Benches', 'Garden lamps' ),
				'work_types' => array( 'New / install' ),
				'tags'       => array( array( 'group' => 'Brand', 'split' => 'tag_brand', 'tags' => array( 'Brightline' ) ) ),
				'payment'    => array( 'any', 'paid', 'unpaid' ),
				'job_size'   => true,
				'job_sizes'  => array( 100, 1000, 100000 ),
			),
			'years'         => array( 2015, 2025 ),
			'through'       => '2025-12-31',
			'reader'        => true,
		);
	}

	/* ── a spec on its way out ─────────────────────────────────────────────────────────────────────── */

	public function test_a_spec_keeps_everything_this_level_has(): void {
		$full = array(
			'measure' => 'revenue',
			'periods' => array( '2024-q1..2025-06' ),
			'grain'   => 'month',
			'split'   => 'tag_brand',
			'filters' => array( 'areas' => array( 'Northtown' ), 'zips' => array( '12345' ), 'exclude_products' => array( 'Benches' ), 'payment' => 'paid', 'job_min' => 1000.0, 'job_max' => 5000.0 ),
		);
		$this->assertSame( $full, ZCH_Agg::clean_spec( $full, true ) );
		$this->assertSame( array( 'measure' => 'jobs' ), ZCH_Agg::clean_spec( array( 'periods' => 'all', 'grain' => 'none', 'split' => 'none', 'filters' => array( 'areas' => array(), 'payment' => 'any', 'job_min' => null ) ), false ), 'what is not said is not sent' );
		$this->assertSame( array( 'measure' => 'jobs', 'filters' => array( 'products' => array( 'Garden lamps' ) ) ), ZCH_Agg::clean_spec( array( 'measure' => 'jobs', 'filters' => array( 'products' => array( 'Garden lamps', 'Garden lamps' ) ) ), true ) );
	}

	public function test_anything_else_refuses_the_whole_spec(): void {
		$ok = array( 'measure' => 'jobs' );
		foreach ( array(
			null, 'x', 7, array(), array( 'jobs' ),
			array( 'search_lines' => 1 ) + $ok, array( 'drill' => 1 ) + $ok, array( 'chart_type' => 'bar' ) + $ok, array( 'intent' => 'number' ) + $ok, array( 'prospect' => array() ) + $ok, array( 'floor_key' => 'x' ) + $ok,
			array( 'measure' => 'median' ), array( 'measure' => array( 'jobs' ) ), array( 'measure' => null ),
			array( 'split' => 'salesperson' ) + $ok, array( 'split' => 'customer' ) + $ok, array( 'split' => 'tag_' ) + $ok, array( 'split' => "area\n" ) + $ok, array( 'grain' => 'week' ) + $ok, array( 'grain' => 'quarter' ) + $ok,
			array( 'periods' => array( '2024', '2025' ) ) + $ok, array( 'periods' => array() ) + $ok, array( 'periods' => array( 2025 ) ) + $ok,
			array( 'filters' => 'x' ) + $ok, array( 'filters' => array( 'salespeople' => array( 'AB' ) ) ) + $ok, array( 'filters' => array( 'customers' => array( 'x' ) ) ) + $ok, array( 'filters' => array( 'accounts' => array( 'x' ) ) ) + $ok, array( 'filters' => array( 'text' => 'x' ) ) + $ok,
			array( 'filters' => array( 'areas' => 'Northtown' ) ) + $ok, array( 'filters' => array( 'areas' => array( 'a' => 'Northtown' ) ) ) + $ok, array( 'filters' => array( 'areas' => array( 5 ) ) ) + $ok, array( 'filters' => array( 'areas' => array_fill( 0, 41, 'x' ) ) ) + $ok,
			array( 'filters' => array( 'areas' => array( str_repeat( 'x', 81 ) ) ) ) + $ok, array( 'filters' => array( 'areas' => array( "North\u{200B}town" ) ) ) + $ok, array( 'filters' => array( 'areas' => array( "North\ttown" ) ) ) + $ok, array( 'filters' => array( 'areas' => array( "\xff" ) ) ) + $ok,
			array( 'filters' => array( 'zips' => array( '1234' ) ) ) + $ok, array( 'filters' => array( 'zips' => array( "\u{FF11}2345" ) ) ) + $ok, array( 'filters' => array( 'payment' => 'overdue' ) ) + $ok,
			array( 'filters' => array( 'job_min' => 500.50 ) ) + $ok, array( 'filters' => array( 'job_max' => 2001 ) ) + $ok, array( 'filters' => array( 'job_min' => '1000' ) ) + $ok, array( 'filters' => array( 'job_min' => true ) ) + $ok,
		) as $i => $bad ) {
			$this->assertNull( ZCH_Agg::clean_spec( $bad, true ), 'case ' . $i );
		}
	}

	public function test_dollars_need_the_right_to_them(): void {
		foreach ( array( array( 'measure' => 'revenue' ), array( 'measure' => 'avg_job' ), array( 'measure' => 'jobs', 'filters' => array( 'job_min' => 1000 ) ) ) as $spec ) {
			$this->assertNotNull( ZCH_Agg::clean_spec( $spec, true ) );
			$this->assertNull( ZCH_Agg::clean_spec( $spec, false ) );
		}
	}

	public function test_a_period_is_a_month_or_longer(): void {
		foreach ( array( 'all', 'ytd', 'this_year', 'last_12m', 'last_2y', '2025', '2025-q2', '2025-h1', '2025-winter', '2025-09', '2024..2025', 'start..2024', '2024-06..now', '2024..', '..2024' ) as $p ) {
			$this->assertTrue( ZCH_Agg::period_ok( $p ), $p );
		}
		foreach ( array( '', '..', 'today', 'yesterday', 'last_7d', 'last_week', 'mtd', 'qtd', '2025-13', '2025-03-14', '2025-03-14..2025-03-20', '1850', '2125', "2025\n", "\u{FF12}025", 2025, null ) as $p ) {
			$this->assertFalse( ZCH_Agg::period_ok( $p ), json_encode( $p ) );
		}
	}

	/* ── the answer on its way in ──────────────────────────────────────────────────────────────────── */

	public function test_an_answer_has_exactly_these_fields(): void {
		$r = ZCH_Agg::shape( self::reply( array( 'floor_key' => 'k', 'drill' => array( 'jobs' => array( 'Jordan' ) ), 'hidden' => 3, 'shown' => 2, 'trace' => 'x' ) ), true );
		$this->assertSame( array( 'status', 'kind', 'title', 'chips', 'read_as', 'measure', 'split', 'grain', 'spec', 'min_customers', 'meta', 'caption', 'notes', 'periods', 'groups', 'rows', 'total' ), array_keys( $r ) );
		$this->assertSame( array( array( '2025', 'Northtown', 40, false ), array( '2025', 'Springfield', 25, false ) ), $r['rows'] );
		$this->assertSame( array( 'value' => 65 ), $r['total'] );
		$this->assertSame( 'Largest: Northtown, 40.', $r['caption'] );
		$this->assertSame( self::reply()['notes'], $r['notes'] );
		$this->assertSame( array( 'date' => '2025-12-31' ), $r['meta'], 'never the hub\'s version, nor where the question came from' );
		$this->assertSame( self::reply()['spec'], $r['spec'] );
		$this->assertStringNotContainsString( 'Jordan', json_encode( $r ) );
	}

	public function test_what_is_not_an_answer_of_this_level_reads_as_the_refusal(): void {
		$refusal = array( 'status' => 'not_available', 'message' => 'Not available at this access level' );
		foreach ( array( null, 'x', array(), array( 'status' => 'internal' ), array( 'status' => 'not_available', 'message' => 'because of Jordan' ) ) as $d ) {
			$this->assertSame( $refusal, ZCH_Agg::shape( $d, true ) );
		}
		foreach ( array(
			array( 'measure' => array( 'key' => 'median', 'label' => 'x' ) ), array( 'measure' => 'jobs' ), array( 'split' => array( 'key' => 'salesperson' ) ), array( 'grain' => null ),
			array( 'rows' => array( array( '2025', 'Northtown', 40 ) ) ), array( 'rows' => array( array( '2025', 'Northtown', 40, false, 'Jordan' ) ) ), array( 'rows' => array( 'x' ) ),
			array( 'rows' => array( array( '2025', "\u{200B}", 40, false ), array( '2025', 'Springfield', 25, false ) ) ), array( 'rows' => array( array( '', 'Northtown', 40, false ) ) ),
		) as $i => $bad ) {
			$this->assertSame( $refusal, ZCH_Agg::shape( self::reply( $bad ), true ), 'case ' . $i );
		}
		$this->assertSame( $refusal, ZCH_Agg::shape( self::reply( array( 'measure' => array( 'key' => 'revenue', 'label' => 'Revenue' ) ) ), false ), 'dollars to somebody without them' );
		$big = array_fill( 0, ZCH_Agg::MAX_ROWS + 1, array( '2025', 'Northtown', 40, false ) );
		$this->assertSame( array( 'status' => 'too_big', 'message' => ZCH_Agg::TOO_BIG ), ZCH_Agg::shape( self::reply( array( 'rows' => $big ) ), true ) );
		$this->assertSame( array( 'status' => 'too_big', 'message' => ZCH_Agg::TOO_BIG ), ZCH_Agg::shape( array( 'status' => 'too_big', 'message' => 'x' ), true ) );
	}

	public function test_a_row_passes_only_when_it_plainly_shows(): void {
		foreach ( array( array( 3, true ), array( 3, 1 ), array( 3, 'small' ), array( 3, null ), array( 3, 0 ), array( null, false ), array( '3', false ), array( INF, false ), array( true, false ) ) as $i => list( $value, $small ) ) {
			$r = ZCH_Agg::shape( self::reply( array( 'rows' => array( array( '2025', 'Northtown', 40, false ), array( '2025', 'Springfield', $value, $small ) ), 'total' => array( 'value' => 43 ) ) ), true );
			$this->assertSame( array( array( '2025', 'Northtown', 40, false ) ), $r['rows'], 'case ' . $i );
			$this->assertSame( array( 'Northtown' ), $r['groups'], 'a name with no row would say that the group is there' );
			$this->assertNull( $r['total'], 'the rows that show, taken from it, would be that row\'s figure' );
			$this->assertSame( '', $r['caption'], 'the largest of what shows is not the largest' );
			$this->assertStringNotContainsString( 'Springfield', json_encode( $r ) );
		}
		$average = ZCH_Agg::shape( self::reply( array( 'measure' => array( 'key' => 'avg_job', 'label' => 'Average job' ), 'rows' => array( array( '2025', 'Northtown', 400, false ), array( '2025', 'Westfield', 441, false ), array( '2025', 'Springfield', 9000, true ) ), 'total' => array( 'value' => 700 ) ) ), true );
		$this->assertSame( array( 2, null ), array( count( $average['rows'] ), $average['total'] ), 'an average of all three, which no sum of the rows could give away as wrong' );
		$count = ZCH_Agg::shape( self::reply( array( 'measure' => array( 'key' => 'customers', 'label' => 'Distinct customers' ), 'rows' => array( array( '2025', 'Northtown', 12, false ), array( '2025', 'Springfield', 3, false ) ) ) ), true );
		$this->assertSame( array( array( '2025', 'Northtown', 12, false ) ), $count['rows'], 'a count of customers below the least group is itself such a figure' );
	}

	public function test_an_answer_with_no_row_left_reads_as_fewer_than_five(): void {
		$small = ZCH_Agg::shape( self::reply( array( 'status' => 'small', 'message' => 'fewer than 5' ) ), true );
		$this->assertSame( array( 'status', 'kind', 'title', 'chips', 'read_as', 'measure', 'split', 'grain', 'spec', 'min_customers', 'meta' ), array_keys( $small ) );
		foreach ( array(
			array( 'rows' => array() ),
			array( 'rows' => array( array( '2025', 'Northtown', 3, true ) ) ),
			array( 'rows' => array( array( '2025', 'All jobs', 40, false ) ), 'total' => array( 'value' => 40, 'jobs' => 40, 'customers' => 4 ) ),
			array( 'rows' => array( array( '2025', 'All jobs', 40, false ) ), 'total' => array( 'customers' => 4 ) ),
		) as $i => $change ) {
			$this->assertSame( $small, ZCH_Agg::shape( self::reply( $change ), true ), 'case ' . $i );
		}
		$this->assertSame( 8, ZCH_Agg::shape( self::reply( array( 'meta' => array( 'min_customers' => 8 ) ) ), true )['min_customers'] );
		foreach ( array( 1, 0, -4, '9', null, true ) as $low ) {
			$this->assertSame( 5, ZCH_Agg::shape( self::reply( array( 'meta' => array( 'min_customers' => $low ) ) ), true )['min_customers'], 'never lower than five' );
		}
	}

	/* ── the total ─────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_table_whose_rows_can_overlap_has_no_total(): void {
		// 6 customers in one year and 11 in the next, 12 in all: 12 less the 11 is the ONE customer of the first year only.
		foreach ( array( array( 'customers', 'none' ), array( 'customers', 'area' ), array( 'jobs', 'tag_brand' ), array( 'revenue', 'tag_brand' ), array( 'jobs', 'product' ), array( 'avg_job', 'product' ) ) as list( $measure, $split ) ) {
			$this->assertTrue( ZCH_Agg::overlaps( $measure, $split ) );
			$r = self::measured( $measure, $split, array( 6, 11 ), array( 'value' => 12 ) );
			$this->assertNull( $r['total'], $measure . ' by ' . $split );
			$this->assertCount( 2, $r['rows'] );
			$this->assertNull( self::measured( $measure, $split, array( 6, 11 ), array( 'value' => 17 ) )['total'], 'though it were their sum' );
		}
		foreach ( array( array( 'jobs', 'area' ), array( 'revenue', 'product' ), array( 'units', 'zip' ), array( 'avg_job', 'area' ) ) as list( $measure, $split ) ) {
			$this->assertFalse( ZCH_Agg::overlaps( $measure, $split ) );
		}
	}

	public function test_any_other_table_has_its_rows_own_sum_or_none(): void {
		$this->assertSame( array( 'value' => 300.3 ), self::measured( 'revenue', 'area', array( 100.1, 200.2 ), array( 'value' => 300.3, 'customers' => 9, 'jobs' => 9 ) )['total'], 'to the cent, and nothing beside it' );
		$this->assertNull( self::measured( 'revenue', 'area', array( 100.1, 200.2 ), array( 'value' => 300.32 ) )['total'] );
		$this->assertSame( array( 'value' => 4 ), self::measured( 'units', 'area', array( 1.5, 2 ), array( 'value' => 4 ) )['total'], 'units are shown rounded' );
		$this->assertNull( self::measured( 'units', 'area', array( 1.5, 2 ), array( 'value' => 5 ) )['total'] );
		$this->assertNull( self::measured( 'jobs', 'area', array( 10, 20 ), array( 'value' => 30.4 ) )['total'] );
		$this->assertSame( array( 'value' => 420.5 ), self::measured( 'avg_job', 'area', array( 400, 441 ), array( 'value' => 420.5 ) )['total'], 'an average is no sum' );
		foreach ( array( null, 'x', array(), array( 'value' => 'many' ), array( 'value' => null ) ) as $none ) {
			$this->assertNull( self::measured( 'jobs', 'area', array( 10, 20 ), $none )['total'] );
		}
	}

	public function test_one_figure_carries_its_own_group_s_others(): void {
		$one = function ( string $measure, $figure, array $total, bool $money = true ) {
			return ZCH_Agg::shape( self::reply( array( 'measure' => array( 'key' => $measure, 'label' => 'x' ), 'split' => array( 'key' => 'none', 'label' => 'x' ), 'rows' => array( array( '2025', 'All jobs', $figure, false ) ), 'total' => $total ) ), $money );
		};
		$this->assertSame( array( 'value' => 40, 'customers' => 31, 'jobs' => 40, 'revenue' => 9000.5 ), $one( 'jobs', 40, array( 'value' => 40, 'jobs' => 40, 'customers' => 31, 'revenue' => 9000.5 ) )['total'] );
		$this->assertArrayNotHasKey( 'revenue', $one( 'jobs', 40, array( 'value' => 40, 'jobs' => 40, 'customers' => 31, 'revenue' => 9000.5 ), false )['total'] );
		$this->assertSame( array( 'value' => 500.0 ), $one( 'revenue', 500.0, array( 'value' => 500.0 ) )['total'], 'a count that was not sent is not a count of none' );
		$this->assertNull( $one( 'customers', 11, array( 'value' => 12, 'customers' => 12, 'jobs' => 20 ) )['total'], 'another figure than the row\'s may be the groups\' that do not show' );
		$this->assertNull( $one( 'jobs', 40, array( 'value' => 40, 'jobs' => 44, 'customers' => 31 ) )['total'] );
		$this->assertSame( 'small', $one( 'revenue', 500.0, array( 'value' => 500.0, 'customers' => 1 ) )['status'], 'the hub itself says it is one customer\'s' );
	}

	/* ── words ─────────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_caption_is_the_hub_s_one_sentence_about_a_row_that_shows(): void {
		$say = function ( string $caption, array $rows = array() ) {
			return ZCH_Agg::shape( self::reply( array( 'caption' => $caption, 'total' => null ) + ( $rows ? array( 'rows' => $rows ) : array() ) ), true )['caption'];
		};
		foreach ( array( 'Largest: Northtown, 40.', 'Largest: Springfield, 25.', 'Largest: 2025, 40.' ) as $ok ) {
			$this->assertSame( $ok, $say( $ok ) );
		}
		$money = array( array( '2025', '12345 Northtown', 1234.5, false ), array( '2025', '12346 Springfield', 25, false ) );
		foreach ( array( 'Largest: ZIP 12345, $1,234.50.', "Largest: ZIP 12345, \u{A3}1,234.50.", 'Largest: 12345 Northtown, 1234.5.' ) as $ok ) {
			$this->assertSame( $ok, $say( $ok, $money ), 'in whichever money the business counts' );
		}
		foreach ( array( 'Largest: Westfield, 40.', 'Largest: Northtown, 41.', 'Largest: Northtown, 555-0100.', '3 groups are too small to show.', 'Largest: Northtown, 40. Ask Jordan.', 'largest: Northtown, 40.', 'Largest: Northtown, 1,2,3.' ) as $no ) {
			$this->assertSame( '', $say( $no ), $no );
		}
	}

	public function test_the_caption_s_figure_may_stand_in_any_of_the_business_s_number_formats(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		$rows = array( array( '2025', 'Northtown', 12345.5, false ), array( '2025', 'Springfield', 1234, false ), array( '2025', 'Westfield', 12.5, false ) );
		$say  = function ( string $caption ) use ( $rows ) {
			return ZCH_Agg::shape( self::reply( array( 'caption' => $caption, 'total' => null, 'rows' => $rows ) ), true )['caption'];
		};
		$with = static function ( string $sign ): void {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency_sign' => $sign ) );
			ZDZ_Business_Profile::flush();
		};
		$with( '€' );
		foreach ( array( '€12.345,50', '12.345,50', '€ 12 345,50', '12’345.50', '€12,345.50' ) as $figure ) {
			$this->assertSame( "Largest: Northtown, $figure.", $say( "Largest: Northtown, $figure." ) );
		}
		$this->assertSame( 'Largest: Northtown, €12 345,50.', $say( "Largest: Northtown, €12\u{A0}345,50." ), 'a space that does not break is one plain space here' );
		$this->assertSame( 'Largest: Springfield, 1.234.', $say( 'Largest: Springfield, 1.234.' ), 'three digits are thousands: nothing here has three decimals' );
		$this->assertSame( 'Largest: Westfield, €12,50.', $say( 'Largest: Westfield, €12,50.' ) );
		foreach ( array( '€12.345,51', '€123.455', '12.34,50', '1.23.45,50', '12.345.50', '€€12.345,50', 'kr12 345,50', 'CHF 12’345.50', 'Jordan 12.345,50', '12.345,50 €' ) as $figure ) {
			$this->assertSame( '', $say( "Largest: Northtown, $figure." ), $figure );
		}
		foreach ( array( 'kr' => 'kr12 345,50', 'CHF ' => 'CHF 12’345.50', 'R$' => 'R$12.345,50' ) as $sign => $figure ) {
			$with( $sign );
			$this->assertSame( "Largest: Northtown, $figure.", $say( "Largest: Northtown, $figure." ), 'letters only when they are the business\'s own sign' );
			$this->assertSame( '', $say( "Largest: Northtown, SEK $figure." ) );
		}
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	public function test_notes_and_read_as_lines_are_the_hub_s_own_or_nothing(): void {
		$r = ZCH_Agg::shape( self::reply( array(
			'notes'   => array( sprintf( ZCH_Agg::NOTES[0], 8 ), sprintf( ZCH_Agg::NOTES[0], 5 ), ZCH_Agg::NOTES[3], 'Two groups are hidden.' ),
			'read_as' => array( 'Measure: Jobs', 'Customer: Jordan', 'Towns: Northtown', 'just words', "ZIP codes: 12345\u{202E}" ),
			'meta'    => array( 'min_customers' => 8 ),
		) ), true );
		$this->assertSame( array( sprintf( ZCH_Agg::NOTES[0], 8 ), ZCH_Agg::NOTES[3] ), $r['notes'], 'the least group of THIS reply' );
		$this->assertSame( array( 'Measure: Jobs', 'Towns: Northtown', 'ZIP codes: 12345' ), $r['read_as'] );
	}

	public function test_every_text_is_one_plain_line_and_cut_by_letters(): void {
		$r = ZCH_Agg::shape( self::reply( array(
			'title' => "  Jobs\u{00A0}by \n<b>town</b>\u{200B} ",
			'chips' => array( array( 'k' => 'when', 'label' => str_repeat( 'é', 91 ) ), array( 'k' => 'salesperson', 'label' => 'Jordan' ), array( 'k' => 'when', 'label' => "\u{200B}" ), 'x' ),
			'meta'  => array( 'through' => "2025-12-31\n" ),
			'spec'  => array( 'measure' => 'jobs', 'filters' => array( 'areas' => array( 'North  town' ) ) ),
		) ), true );
		$this->assertSame( 'Jobs by b town /b', $r['title'] );
		$this->assertSame( array( array( 'kind' => 'when', 'label' => str_repeat( 'é', 90 ) ) ), $r['chips'] );
		$this->assertSame( array( 'date' => '' ), $r['meta'] );
		$this->assertEquals( new stdClass(), $r['spec'], 'a value nobody\'s list would hold: the spec is not said back at all' );
		$dollars = self::reply( array( 'spec' => array( 'measure' => 'jobs', 'filters' => array( 'job_min' => 1000 ) ) ) );
		$this->assertEquals( new stdClass(), ZCH_Agg::shape( $dollars, false )['spec'] );
		$this->assertSame( array( 'job_min' => 1000.0 ), ZCH_Agg::shape( $dollars, true )['spec']['filters'] );
	}

	/* ── the lists ─────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_lists_hold_what_this_level_has_and_no_more(): void {
		$v = ZCH_Agg::shape_vocab( self::lists( array( 'salespeople' => array( 'AB' ), 'splits' => array( array( 'key' => 'salesperson', 'label' => 'Salesperson' ), array( 'key' => 'area', 'label' => 'Town' ) ) ), array( 'accounts' => array( 'Example Co' ) ) + self::lists()['filters'] ), true, true );
		$this->assertStringNotContainsString( 'Example Co', json_encode( $v ) );
		$this->assertStringNotContainsString( 'alesperson', json_encode( $v ) );
		$this->assertSame( array( array( 'key' => 'area', 'label' => 'Town' ) ), $v['splits'] );
		$this->assertSame( array( 100, 1000, 100000 ), $v['filters']['job_sizes'] );
		$this->assertSame( array( array( 2015, 2025 ), true, array( 'date' => '2025-12-31' ) ), array( $v['years'], $v['ask'], $v['meta'] ) );

		$plain = ZCH_Agg::shape_vocab( self::lists(), false, false );
		$this->assertSame( array( array( 'jobs', 'customers' ), false, false, array() ), array( array_column( $plain['measures'], 'key' ), $plain['ask'], $plain['filters']['job_size'], $plain['filters']['job_sizes'] ), 'without dollars or the ask' );
		$this->assertFalse( ZCH_Agg::shape_vocab( self::lists( array( 'reader' => false ) ), true, true )['ask'], 'nor when the hub reads no questions' );
		$this->assertSame( array( 100 ), ZCH_Agg::shape_vocab( self::lists( array(), array( 'job_sizes' => array( 100, 500.50, 'x' ) ) + self::lists()['filters'] ), true, true )['filters']['job_sizes'] );
		$this->assertSame( array( '12345' ), ZCH_Agg::shape_vocab( self::lists( array(), array( 'zips' => array( '12345', 12346, '1234', 'x' ) ) + self::lists()['filters'] ), true, true )['filters']['zips'] );
		foreach ( array( array( 2025, 2015 ), array( 2015 ), array( '2015', '2025' ), array( 1850, 2025 ), 'x' ) as $years ) {
			$this->assertSame( array(), ZCH_Agg::shape_vocab( self::lists( array( 'years' => $years ) ), true, true )['years'] );
		}
		foreach ( array( null, array(), array( 'status' => 'not_available' ), self::lists( array( 'status' => 'x' ) ), self::lists( array( 'measures' => array( array( 'key' => 'revenue', 'label' => 'Revenue' ) ) ) ) ) as $none ) {
			$this->assertNull( ZCH_Agg::shape_vocab( $none, false, true ) );
		}
	}

	/* ── labels for Privacy View ───────────────────────────────────────────────────────────────────── */

	public function test_only_what_looks_like_a_label_is_one(): void {
		foreach ( array( 'Northtown', 'New / install', 'St. Example Hills', 'Example 80%', "O'Example" ) as $ok ) {
			$this->assertTrue( ZCH_Agg::label_like( $ok ), $ok );
		}
		foreach ( array( '', 'a@example.com', 'call 555 555 0100', '(555) 555-0100', '12345 Northtown', 'example.com', '<b>x</b>', 'two  spaces', " Northtown", "North\u{200B}town", str_repeat( 'x', 91 ), 7, null ) as $no ) {
			$this->assertFalse( ZCH_Agg::label_like( $no ), json_encode( $no ) );
		}
		$all = ZCH_Agg::labels_of( ZCH_Agg::shape_vocab( self::lists(), true, true ) );
		foreach ( array( 'Northtown', 'North side', 'Sampletown', 'Garden lamps', 'New / install', 'Brand', 'Brightline', 'Distinct customers', 'By year', 'ZIP code' ) as $l ) {
			$this->assertContains( $l, $all );
		}
	}

	public function test_a_reply_gives_only_its_own_labels(): void {
		$lists = ZCH_Agg_Shape::shape_vocab( self::lists(), true, true );
		$body  = ZCH_Agg_Shape::shape( self::reply( array( 'groups' => array( '12345 Sampletown', 'Northtown' ), 'rows' => array( array( '2025', '12345 Sampletown', 40, false ), array( '2025', 'Northtown', 25, false ) ), 'caption' => '' ) ), true );
		$given = ZCH_Agg_Shape::reply_labels( $body, $lists );
		sort( $given );
		$want = array( self::reply()['notes'][0], 'Jobs', 'Measure:', 'No time split', 'Northtown', 'Sampletown', 'Benches', 'Town', 'Towns:' );
		sort( $want );
		$this->assertSame( $want, $given, 'its groups, the place after a ZIP code, what a "Not ..." chip leaves out, its measure and groupings, the heads with their colon, its note: and no other word of the lists' );
		$this->assertSame( array(), ZCH_Agg_Shape::reply_labels( 'x', $lists ) );
		$this->assertSame( array( self::reply()['notes'][0] ), ZCH_Agg_Shape::reply_labels( $body, null ), 'no lists kept: the fixed sentences alone' );
		$this->assertSame( array( 'Sorry.' ), ZCH_Agg_Shape::reply_labels( array( 'message' => 'Sorry.' ), null, array( 'Sorry.' ) ) );
		$this->assertSame( array(), ZCH_Agg_Shape::reply_labels( array( 'message' => 'Sorry, Jordan.' ), $lists, array( 'Sorry.' ) ) );
		$this->assertSame( ZCH_Agg_Shape::labels_of( $lists ), array_values( ZCH_Agg_Shape::reply_labels( $lists, $lists ) ), 'the lists themselves: every label' );
	}
}
