<?php
/**
 * What a business sets about its rolls and how it cuts, where that comes from, and what a plan does without it.
 *
 *   - with no roll listed nothing is laid out: each piece is named, and why;
 *   - the settings page and an Identity Pack write the same one option, and a pack changes only what it names;
 *   - a half piece with no size asks for its size, unless its kind or the settings have one;
 *   - a day in a billing document is read in the business's own order of day and month.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-internal-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-sections.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}

final class PrepCuttingSettingsTest extends ZPrepIo_Case {

	private static function row( array $more = array() ): array {
		return array( $more + array( 'kind' => 'custom', 'qty' => 2, 'width_in' => 12, 'height_in' => 20, 'shape' => 'rectangle', 'color' => 'grey' ) );
	}
	private static function planned( array $rows, array $options = array() ): array {
		return ( new ZPREP_Engine() )->compute_plan( $rows, $options );
	}

	public function test_with_no_roll_listed_nothing_is_laid_out_and_the_plan_says_why(): void {
		$GLOBALS['zdz_test_options']['zprep_settings'] = array();
		$this->assertSame( array( array(), array( 'standard' ), 'standard' ), array( ZPREP_Settings::rolls(), ZPREP_Settings::roll_colors(), ZPREP_Settings::default_color() ) );
		$p = self::planned( self::row() );
		$this->assertSame( array( array(), 2 ), array( $p['pages'], count( $p['dropped'] ) ) );
		$this->assertStringContainsString( 'No roll is set up yet', $p['dropped'][0]['message'] );
		// Sheets of a stated size need no roll.
		$s = self::planned( self::row(), array( 'stock_sheet' => array( 'w' => 24, 'l' => 32 ) ) );
		$this->assertSame( array( 1, array(), 'standard' ), array( count( $s['pages'] ), $s['dropped'], $s['pages'][0]['color'] ) );
	}

	public function test_a_half_piece_without_a_size_is_cut_from_the_square_in_the_settings(): void {
		$half = array( 'shape' => 'half_circle', 'width_in' => null, 'height_in' => null );
		$opt  = &$GLOBALS['zdz_test_options'];
		$opt['zprep_settings'] = array( 'rolls' => array( array( 'width_in' => 40, 'color' => 'grey' ) ) );
		$this->assertSame( array(), self::planned( self::row( $half ) )['pages'], 'none is set: it is asked for' );
		$opt['zprep_settings']['half_blank_in'] = 20;
		$this->assertSame( '20" × 20"', self::planned( self::row( $half ) )['pages'][0]['deliverables'][0]['dims'] );
		$this->assertSame( 20.0, ZPREP_Admin::sanitize_settings( array( 'half_blank_in' => '20' ) )['half_blank_in'], 'the settings page keeps it' );
	}

	public function test_the_page_keeps_every_setting_and_holds_the_numbers(): void {
		$s = ZPREP_Admin::sanitize_settings( array( 'rough_edge_in' => '-3', 'max_sheet_in' => '0', 'max_sheet_wide_in' => '40', 'wide_roll_in' => 'wide', 'bought_shapes' => array( 'Circle', 'rectangle', array() ), 'section_overage_grace_in' => '2', 'cut_ability' => 'Cut!', 'rolls_text' => "48,Grey,1.5,1" ) );
		$this->assertSame( array(), array_diff_key( ZPREP_Settings::defaults(), $s ) );
		$this->assertSame( array( 'circle' ), $s['bought_shapes'], 'a shape it knows, and never a rectangle' );
		$this->assertSame( array( 0.0, 100.0, 40.0, 0.0, 2.0, 'cut', 'fewest_sheets' ), array( $s['rough_edge_in'], $s['max_sheet_in'], $s['max_sheet_wide_in'], $s['wide_roll_in'], $s['section_overage_grace_in'], $s['cut_ability'], $s['roll_tiebreaker'] ) );
		$GLOBALS['zdz_test_options']['zprep_settings'] = $s;
		$this->assertSame( array( 100.0, 100.0, 2.0 ), array( ZPREP_Settings::max_page_length_in( 48 ), ZPREP_Settings::max_page_length_in( 60 ), ZPREP_Sections::grace_in() ), 'no roll counts as a wide one' );
		$GLOBALS['zdz_test_options']['zprep_settings']['wide_roll_in'] = 50;
		$this->assertSame( array( 100.0, 40.0 ), array( ZPREP_Settings::max_page_length_in( 48 ), ZPREP_Settings::max_page_length_in( 60 ) ) );
		$GLOBALS['zdz_test_options']['zprep_settings']['max_sheet_wide_in'] = 0;
		$this->assertSame( 100.0, ZPREP_Settings::max_page_length_in( 60 ), 'a wide roll without a length of its own has the usual one' );
	}

	/** A site that has used Prep goes on cutting as it did; one that has not gets the defaults. */
	public function test_an_update_keeps_how_a_site_cuts(): void {
		$opt   = &$GLOBALS['zdz_test_options'];
		$yes   = static function (): bool { return true; };
		$no    = static function (): bool { return false; };
		$asks  = static function (): bool { throw new LogicException( 'nothing had to be asked' ); };
		$roll  = array( array( 'width_in' => 40, 'color' => 'grey' ) );
		$opt['zprep_settings'] = array( 'rolls' => $roll, 'min_saveable_in' => 9.0, 'ai_model' => 'example-1' );
		ZPREP_Settings::keep_how_it_cuts( $asks );
		$this->assertSame( array( 0.5, 60.0, 48.0, 9.0, array( 'circle' ), 'example-1' ), array( ZPREP_Settings::rough_edge_in(), ZPREP_Settings::max_page_length_in( 40 ), ZPREP_Settings::max_page_length_in( 60 ), ZPREP_Settings::min_saveable_in(), ZPREP_Settings::bought_shapes(), $opt['zprep_settings']['ai_model'] ), 'its rolls say that it cuts, and what it had set stays' );

		$opt['zprep_settings'] = array( 'ai_model' => '' );
		ZPREP_Settings::keep_how_it_cuts( $yes );
		$this->assertSame( 60.0, ZPREP_Settings::max_page_length_in( 40 ), 'no roll listed, but it has cut lists' );
		$done = $opt['zprep_settings'];
		ZPREP_Settings::keep_how_it_cuts( $asks );
		$this->assertSame( $done, $opt['zprep_settings'], 'once' );

		$opt['zprep_settings'] = array( 'ai_model' => '' );
		ZPREP_Settings::keep_how_it_cuts( $no );
		$this->assertSame( array( 0.0, 100.0, array() ), array( ZPREP_Settings::rough_edge_in(), ZPREP_Settings::max_page_length_in( 60 ), ZPREP_Settings::bought_shapes() ), 'never used here' );

		unset( $opt['zprep_settings'], $opt['zprep_db_version'] );
		ZPREP_Settings::keep_how_it_cuts( $asks );
		$this->assertArrayNotHasKey( 'zprep_settings', $opt, 'a new site is set up by its activation' );
		$opt['zprep_settings'] = ZPREP_Settings::defaults();
		ZPREP_Settings::keep_how_it_cuts( $asks );
		$this->assertSame( ZPREP_Settings::defaults(), $opt['zprep_settings'] );
	}

	public function test_a_round_piece_is_cut_unless_the_business_buys_it(): void {
		$round = array( 'shape' => 'circle', 'width_in' => 12, 'height_in' => null );
		$opt   = &$GLOBALS['zdz_test_options'];
		$opt['zprep_settings'] = array( 'rolls' => array( array( 'width_in' => 40, 'color' => 'grey' ) ) ) + ZPREP_Settings::defaults();
		$this->assertSame( '12" × 12"', self::planned( self::row( $round ) )['pages'][0]['deliverables'][0]['dims'] );
		$opt['zprep_settings']['bought_shapes'] = array( 'circle' );
		$p = self::planned( self::row( $round ) );
		$this->assertSame( array( array(), true ), array( $p['pages'], $p['batches'][0]['plan']['not_cut'] ?? $p['batches'][0]['not_cut'] ?? null ) );
	}

	public function test_the_reader_is_told_the_shapes_and_the_places_as_this_business_has_them(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-parser.php';
		$ask = static function (): string { return ( new ReflectionClass( 'ZPREP_Parser' ) )->newInstanceWithoutConstructor()->system_prompt(); };
		$GLOBALS['zdz_test_options']['zprep_settings'] = ZPREP_Settings::defaults();
		$this->assertStringContainsString( '"shape": "rectangle" | "circle" | "half_circle",', $ask() );
		$this->assertStringContainsString( '"circle" only where it says a circle, or a round piece; "half_circle" only', $ask() );
		$GLOBALS['zdz_test_options']['zprep_settings']['bought_shapes'] = array( 'circle' );
		$this->assertStringContainsString( 'a round piece that comes ready-made; "half_circle" only', $ask() );
		$plan = self::planned( array( self::row( array( 'side' => '2' ) )[0], self::row( array( 'side' => 'counter', 'width_in' => 13 ) )[0] ), array( 'stock_sheet' => array( 'w' => 24, 'l' => 32 ) ) );
		$this->assertSame( array( 'Side 2', 'counter' ), array_map( static function ( $b ) { return key( $b['sides'] ); }, $plan['batches'] ) );
	}

	public function test_a_pack_sets_the_rolls_and_how_the_shop_cuts(): void {
		$GLOBALS['zdz_test_options']['zprep_settings'] = array( 'ai_model' => 'example-1', 'cut_stage_name' => 'To cut', 'rolls' => array( array( 'width_in' => 48, 'color' => 'sand' ) ) );
		$files = array(
			'catalog' => array( 'prep' => array( 'rolls' => array( array( 'width_in' => 48, 'color' => 'Grey' ), array( 'width_in' => 0, 'color' => 'grey' ), 'x' ) ) ),
			'costs'   => array( 'prep' => array( 'roll_cost_per_ft' => array( array( 'width_in' => 48, 'color' => 'grey', 'cost' => 1.5 ), array( 'width_in' => 24, 'color' => 'grey', 'cost' => 9 ) ) ) ),
			'rules'   => array( 'prep' => array( 'cutting' => array( 'rough_edge_in' => 1, 'roll_tiebreaker' => 'shortest_length' ), 'jobs' => array( 'tag' => 'PN', 'subtype' => 'Panels' ) ) ),
		);
		$set = ZPREP_Pack::plan( $files )['zprep_settings'];
		$this->assertSame( array( array( 'width_in' => 48, 'color' => 'grey', 'cost_per_ft' => 1.5, 'available' => true ) ), $set['rolls'] );
		$this->assertSame( array( 1.0, 'shortest_length', 'PN', 'panels', 'To cut', 'example-1', 12.0 ), array( $set['rough_edge_in'], $set['roll_tiebreaker'], $set['queue_tag'], $set['queue_subtype'], $set['cut_stage_name'], $set['ai_model'], $set['min_saveable_in'] ) );
		$this->assertArrayNotHasKey( 'zprep_settings', ZPREP_Pack::plan( array( 'rules' => array( 'prep' => array( 'first_roll' => 48 ) ) ) ), 'a pack that says nothing of them changes nothing' );

		$was  = $GLOBALS['zdz_test_options']['zprep_settings'];
		$kept = ZPREP_Pack::snapshot( $files );
		ZPREP_Pack::apply( $files );
		$this->assertSame( $set, get_option( 'zprep_settings' ) );
		ZPREP_Pack::restore( $kept );
		$this->assertSame( $was, get_option( 'zprep_settings' ) );
	}

	public function test_the_list_and_the_leeway_of_a_panel_are_set_on_the_page_or_by_a_pack(): void {
		$s = ZPREP_Admin::sanitize_settings( array( 'queue_max_jobs' => '40', 'queue_scheduled_only' => 'yes', 'section_height_grace_in' => '3' ) );
		$this->assertSame( array( 40, true, 3.0 ), array( $s['queue_max_jobs'], $s['queue_scheduled_only'], $s['section_height_grace_in'] ) );
		$d = ZPREP_Admin::sanitize_settings( array() );
		$this->assertSame( array( 25, false, 0.0 ), array( $d['queue_max_jobs'], $d['queue_scheduled_only'], $d['section_height_grace_in'] ), 'as Prep is without them' );
		$this->assertSame( array( 0, 1000 ), array( ZPREP_Admin::clean_queue( array( 'queue_max_jobs' => '-4' ) )['queue_max_jobs'], ZPREP_Admin::clean_queue( array( 'queue_max_jobs' => '99999' ) )['queue_max_jobs'] ) );
		$this->assertEquals( $s, ZPREP_Admin::sanitize_settings( $s ), 'a pack\'s write goes through the same check and changes nothing' );
		$files = array(
			'rules'   => array( 'prep' => array( 'queue' => array( 'show' => 10 ), 'cutting' => array( 'section_height_grace_in' => 1 ) ) ),
			'catalog' => array( 'prep' => array( 'materials' => array( 'words' => array( 'Fabric' ), 'colors' => array( array( 'color' => 'grey', 'words' => array( 'graphite' ) ) ), 'usual_grade' => 'Standard', 'grades' => array( array( 'grade' => 'Heavy', 'words' => array( 'heavy duty' ), 'colors' => array( 'grey' => 'grey heavy' ) ), array( 'grade' => 'no roll' ) ) ), 'bring' => array( array( 'text' => 'sealant', 'words' => array( 'brick' ) ), 'tape' ) ) ),
		);
		$GLOBALS['zdz_test_options']['zprep_settings'] = array( 'queue_scheduled_only' => true );
		$plan = ZPREP_Pack::plan( $files );
		$this->assertSame( array( 10, true, 1.0 ), array( $plan['zprep_settings']['queue_max_jobs'], $plan['zprep_settings']['queue_scheduled_only'], $plan['zprep_settings']['section_height_grace_in'] ), 'what a pack does not name stays as it is set' );
		$this->assertSame( array( 'material' => array( 'fabric' ), 'colors' => array( 'grey' => array( 'graphite' ) ), 'usual_grade' => 'standard', 'grades' => array( array( 'grade' => 'heavy', 'words' => array( 'heavy duty' ), 'colors' => array( 'grey' => 'grey heavy' ) ) ) ), $plan['zprep_material_words'] );
		$this->assertSame( array( array( 'text' => 'sealant', 'words' => array( 'brick' ) ), array( 'text' => 'tape', 'words' => array() ) ), $plan['zprep_bring'] );
		$kept = ZPREP_Pack::snapshot( $files );
		ZPREP_Pack::apply( $files );
		$this->assertSame( array( 'fabric' ), ZPREP_Colors::stored()['material'] );
		ZPREP_Pack::restore( $kept );
		$this->assertNull( get_option( 'zprep_bring', null ), 'put back to not set at all' );
	}

	public function test_a_half_piece_with_no_size_asks_for_one(): void {
		$half = array( 'shape' => 'half_circle', 'width_in' => null, 'height_in' => null );
		$p    = self::planned( self::row( $half ) );
		$this->assertSame( array( array(), true ), array( $p['pages'], $p['batches'][0]['plan']['needs_dimensions'] ) );
		$this->assertStringContainsString( 'needs dimensions', implode( ' ', $p['warnings'] ) );
		$p = self::planned( self::row( array( 'width_in' => 18, 'height_in' => 9, 'shape' => 'half_circle' ) ) );
		$this->assertSame( '18" × 18"', $p['pages'][0]['deliverables'][0]['dims'], 'two come out of one square' );
		// Its kind's usual size, where the business has one.
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array( array( 'key' => 'arch', 'blank' => '20x20' ) );
		$p = self::planned( self::row( array( 'kind' => 'arch' ) + $half ) );
		$this->assertSame( '20" × 20"', $p['pages'][0]['deliverables'][0]['dims'] );
	}

	public function test_a_day_and_a_month_are_read_in_the_business_order(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-install-fallback.php';
		$ref  = (int) strtotime( '2026-03-20 12:00:00 UTC' );
		$read = static function ( string $line ) use ( $ref ): string { return (string) ( ZPREP_Install_Fallback::parse( $line, $ref )['date'] ?? '' ); };
		$opt  = $GLOBALS['zdz_test_options']['zdz_business_profile'] ?? null;
		try {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'country' => 'US' ) );
			ZDZ_Business_Profile::flush();
			$this->assertSame( array( '2026-04-05', '2026-04-05', '' ), array( $read( 'Northtown, scheduled 4/5' ), $read( 'Install 2026-04-05' ), $read( 'Tax and installation 4/5' ) ) );
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'country' => 'GB', 'date_format' => 'd/m/Y' ) );
			ZDZ_Business_Profile::flush();
			$this->assertSame( array( '2026-05-04', '2026-05-25', '2026-04-05' ), array( $read( 'Northtown, scheduled 4/5' ), $read( 'scheduled 25/5/26' ), $read( 'Install 2026-04-05' ) ) );
		} finally {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = $opt;
			ZDZ_Business_Profile::flush();
		}
	}
}
