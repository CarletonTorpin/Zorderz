<?php
/**
 * A material kept in more than one grade (ZPREP_Grades): a second choice beside the colour. The two together are one roll,
 * two grades never share a sheet, and without a grade nothing is any different.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-shop-doubles.php';

final class PrepGradesTest extends ZPrepSh_Case {

	const GRADES = array( array( 'grade' => 'heavy', 'words' => array( 'heavy duty', 'type 2' ), 'colors' => array( 'grey' => 'grey heavy', 'sand' => 'sand heavy', 'teal' => 'teal heavy' ) ) );

	/** Grey and sand rolls, and a heavy roll of grey and of teal; a heavy sand roll is only spoken of. */
	private function stock( bool $grades = true ): void {
		$rolls = array();
		foreach ( array( 'grey', 'sand', 'grey heavy', 'teal heavy' ) as $c ) {
			$rolls[] = array( 'width_in' => 40, 'color' => $c, 'cost_per_ft' => 1, 'available' => true );
		}
		$GLOBALS['zdz_test_options'][ ZPREP_Settings::OPT ] = array( 'rolls' => $rolls ) + (array) ( $GLOBALS['zdz_test_options'][ ZPREP_Settings::OPT ] ?? array() );
		$GLOBALS['zdz_test_options'][ ZPREP_Colors::OPT ]   = array( 'grades' => $grades ? self::GRADES : array() );
	}
	private static function lamp_of( string $color, string $notes = '' ): array {
		return array( 'kind' => 'lamp', 'qty' => 1, 'width_in' => 12, 'height_in' => 24, 'color' => $color, 'notes' => $notes );
	}
	private static function rolls( array $cut ): array {
		return array_column( $cut['rows'], 'color' );
	}

	public function test_a_colour_and_a_grade_together_are_one_roll(): void {
		$this->stock();
		$this->assertSame( array( 'color' => 'grey', 'grade' => 'heavy' ), ZPREP_Grades::split( 'Grey heavy' ) );
		$this->assertSame( array( 'color' => 'grey', 'grade' => '' ), ZPREP_Grades::split( 'grey' ) );
		$this->assertSame( array( 'grey heavy', 'grey', 'grey', '', '' ), array( ZPREP_Grades::roll_of( 'grey', 'heavy' ), ZPREP_Grades::roll_of( 'grey', 'usual' ), ZPREP_Grades::roll_of( 'grey', '' ), ZPREP_Grades::roll_of( 'sand', 'heavy' ), ZPREP_Grades::roll_of( 'teal', '' ) ) );
		$this->assertSame( array( 'grey', 'sand', 'teal' ), ZPREP_Grades::plain_colors(), 'a grade\'s roll is no colour of its own' );
		$this->assertSame( array( 'grey heavy', 'teal heavy' ), array_keys( ZPREP_Grades::for_page()['of'] ), 'only what is in stock' );
	}

	public function test_a_row_is_of_a_grade_only_by_its_roll_or_by_a_listed_word(): void {
		$this->stock();
		$rows = array( self::lamp_of( 'grey', 'heavy duty, by the kitchen' ), self::lamp_of( 'grey', 'heavy gate, kitchen' ), self::lamp_of( 'grey heavy' ), self::lamp_of( 'grey', 'prototype 2' ), self::lamp_of( 'sand' ), self::lamp_of( '', 'Type-2' ) );
		$this->assertSame( array( 'grey heavy', 'grey', 'grey heavy', 'grey', 'sand', 'grey heavy' ), array_column( ZPREP_Grades::mark( $rows ), 'color' ) );
		$this->assertSame( array( 'sand' ), array_column( ZPREP_Grades::mark( array( self::lamp_of( 'sand', 'heavy duty' ) ) ), 'color' ), 'no such roll: the row stays, and the plan says so' );
		$this->assertStringContainsString( '"sand" in the grade "heavy"', ZPREP_Grades::cut_in( array( self::lamp_of( 'sand', 'heavy duty' ) ), '', '' )['missing'] );
		$this->assertSame( array( 'grey' ), self::rolls( ZPREP_Grades::cut_in( array( self::lamp_of( 'grey', 'heavy duty' ) ), '', '', false ) ), 'the shop\'s own order was given its roll' );
	}

	public function test_what_is_picked_for_the_job_goes_over_its_rows(): void {
		$this->stock();
		$rows = array( self::lamp_of( 'grey' ), self::lamp_of( 'grey heavy' ), self::lamp_of( 'grey', 'type 2' ) );
		$this->assertSame( array( 'grey', 'grey heavy', 'grey heavy' ), self::rolls( ZPREP_Grades::cut_in( $rows, '', '' ) ) );
		$this->assertSame( array( 'grey', 'grey', 'grey' ), self::rolls( ZPREP_Grades::cut_in( $rows, '', 'usual' ) ) );
		$this->assertSame( array( 'grey heavy', 'grey heavy', 'grey heavy' ), self::rolls( ZPREP_Grades::cut_in( $rows, 'grey', 'Heavy' ) ) );
		$this->assertSame( array( 'teal heavy', 'teal heavy', 'teal heavy' ), self::rolls( ZPREP_Grades::cut_in( $rows, 'teal heavy', '' ) ), 'a roll picked by its own name' );
		$this->assertStringContainsString( '"sand" in the grade "heavy"', ZPREP_Grades::cut_in( $rows, 'sand', '' )['missing'], 'a colour for all leaves a row its grade, and there is no such roll' );
		$this->assertStringContainsString( 'the color "teal"', ZPREP_Grades::cut_in( $rows, 'teal', 'usual' )['missing'] );
		$this->assertStringContainsString( 'the color "blue"', ZPREP_Grades::cut_in( $rows, 'blue', '' )['missing'] );
		$this->assertStringContainsString( 'grade "light"', ZPREP_Grades::cut_in( $rows, '', 'light' )['missing'] );
	}

	public function test_without_a_grade_nothing_is_any_different(): void {
		$this->stock( false );
		$rows = array( self::lamp_of( 'grey', 'heavy duty' ), self::lamp_of( 'no such colour' ), 'not a row' );
		$this->assertNull( ZPREP_Grades::for_page() );
		$this->assertSame( $rows, ZPREP_Grades::mark( $rows ) );
		$this->assertSame( array( 'rows' => $rows, 'missing' => '' ), ZPREP_Grades::cut_in( $rows, '', '' ) );
		$this->assertSame( array( 'grey heavy', 'grey heavy' ), array_column( array_filter( ZPREP_Grades::cut_in( $rows, 'grey heavy', '' )['rows'], 'is_array' ), 'color' ) );
		$this->assertSame( array( 'grey', 'sand', 'grey heavy', 'teal heavy' ), ZPREP_Grades::plain_colors() );
		$this->assertSame( '', ZPREP_Grades::known( 'heavy' ) );
	}

	public function test_what_was_cut_for_one_job_is_not_told_of_another(): void {
		$this->stock();
		$now = time();
		$map = array();
		foreach ( array( array( 'inv:3001', 'grey heavy', 90 ), array( '4002', 'grey', 40 ) ) as $p ) {
			$map = ZPREP_Plan_Preview::put( $map, 'Casey Sample', '77', array( 'pieces' => 2, 'area' => array( $p[1] => 9.0 ) ), '', $p[0], 0, $now - $p[2] * 86400 );
		}
		update_option( ZPREP_Plan_Preview::OPTION, $map );
		$cut = static function ( string $number, int $until = 0, array $also = array() ): array {
			$r = ZPREP_Plan_Preview::cut_for( 'Casey Sample', '77', $number, 0, $until, $also );
			return array( implode( '+', $r['grade'] ), $r['grade'] ? 1 : 0, $r['sure'], $r['doubt'] );
		};
		$this->assertSame( array( 'heavy', 1, true, false ), $cut( '3001' ), 'by its invoice' );
		$this->assertSame( array( '', 1, true, false ), $cut( '3999', 0, array( '4002', 'est:4002' ) ), 'by its estimate' );
		$this->assertSame( array( '', 0, false, true ), $cut( '3999' ), 'a job nobody planned: their two jobs were not cut in the same, and nothing says which' );
		$this->assertSame( '', ZPREP_Plan_Preview::cut_grade_for( 'Casey Sample', '77', '3999' ) );
		$this->assertSame( array( 'heavy', 1, false, false ), $cut( '3999', $now - 60 * 86400 ), 'a plan made after the work is not of it' );
		$this->assertSame( array( '', 0, false, true ), $cut( '3999', $now - 120 * 86400 ), 'all of them after it' );
	}

	public function test_two_grades_never_share_a_sheet_and_the_pick_is_remembered(): void {
		$this->stock();
		$plan = function ( array $over ): array {
			return $this->ask( 'ajax_compute_cuts', self::ALEX, array_merge( array( 'measurements' => json_encode( array( self::lamp_of( 'grey' ), self::lamp_of( 'grey', 'heavy duty' ) ) ), 'source_job' => 'inv:2002', 'lead_id' => '0', 'customer_name' => 'Casey Sample' ), $over ) );
		};
		$both = $plan( array() );
		$this->assertTrue( $both[0] );
		$colors = array_column( $both[2]['pages'], 'color' );
		sort( $colors );
		$this->assertSame( array( 'grey', 'grey heavy' ), $colors );
		$this->assertSame( array( 'grey', '' ), array( ZPREP_Plan_Preview::cut_color_for( 'Casey Sample', '', '', 0 ), ZPREP_Plan_Preview::cut_grade_for( 'Casey Sample', '', '', 0 ) ), 'one colour, cut in two grades' );
		$all = ZPREP_Plan_Preview::cut_for( 'Casey Sample', '', '', 0 );
		sort( $all['grade'] );
		$this->assertSame( array( 'color' => array( 'grey' ), 'grade' => array( '', 'heavy' ), 'sure' => false, 'doubt' => false ), $all, 'and all of it, for the receipt' );
		$this->assertTrue( ZPREP_Plan_Preview::cut_for( 'Casey Sample', '', '2002' )['sure'], 'by the number of its invoice' );
		$this->assertSame( array( 'color' => array(), 'grade' => array(), 'sure' => false, 'doubt' => false ), ZPREP_Plan_Preview::cut_for( '', '' ) );
		$heavy = $plan( array( 'force_grade' => 'heavy' ) );
		$this->assertSame( array( 'grey heavy' ), array_values( array_unique( array_column( $heavy[2]['pages'], 'color' ) ) ) );
		$this->assertSame( array( 'color' => '', 'grade' => 'heavy' ), ZPREP_Plan_Preview::picked_for( 'Casey Sample', '', '', 'inv:2002', 0 ) );
		$this->assertSame( array( 'grey', 'heavy' ), array( ZPREP_Plan_Preview::cut_color_for( 'Casey Sample', '', '', 0 ), ZPREP_Plan_Preview::cut_grade_for( 'Casey Sample', '', '', 0 ) ) );
		$this->assertSame( 'heavy', ZPREP_Job_Desk::color_for( 0, 'inv:2002', array( 'name' => 'Casey Sample' ), array( 'number' => '', 'invoice' => false, 'key' => '' ) )['grade'] );
		$no = $plan( array( 'force_grade' => 'light' ) );
		$this->assertFalse( $no[0] );
		$this->stock( false );
		$this->assertSame( '', ZPREP_Job_Desk::color_for( 0, 'inv:2002', array( 'name' => 'Casey Sample' ), array( 'number' => '', 'invoice' => false, 'key' => '' ) )['grade'], 'a grade that is gone is not asked for' );
	}

	public function test_the_grades_as_typed_and_as_a_pack_writes_them(): void {
		$typed = ZPREP_Colors::sanitize( array( 'usual_grade' => ' Standard ', 'grades_text' => "Heavy | heavy duty, type 2 | Grey = grey heavy, sand=sand heavy, teal = teal heavy, x, white = white\nlight | l\nusual | u | grey = b" ) );
		$this->assertSame( self::GRADES, $typed['grades'] );
		$this->assertSame( 'standard', $typed['usual_grade'] );
		$this->assertSame( $typed, ZPREP_Colors::sanitize( $typed ) );
		$this->assertSame( self::GRADES, ZPREP_Grades::from_text( ZPREP_Grades::to_text( self::GRADES ) ) );
	}
}
