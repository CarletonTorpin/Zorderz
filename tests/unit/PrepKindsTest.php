<?php
/**
 * The kinds of piece a shop cuts (ZPREP_Kinds): what a line of text is, what a kind is cut from, the roll tried first,
 * and the plans that come of it. With none of it set, every plan is what it always was.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';
require_once __DIR__ . '/support/prep-plan-checks.php';
require_once __DIR__ . '/support/prep-odd-jobs.php';

final class PrepKindsTest extends ZPrepMatch_Case {

	private static function plan( array $m, array $opt = array() ): array {
		return ( new ZPREP_Engine() )->compute_plan( $m, $opt );
	}
	private static function piece_of( string $kind, int $qty, $w, $h, array $more = array() ): array {
		return array_merge( array( 'kind' => $kind, 'qty' => $qty, 'width_in' => $w, 'height_in' => $h, 'shape' => 'rectangle', 'color' => 'grey' ), $more );
	}
	/** The sizes on a plan's bench pages: "40x20" => how many. */
	private static function sizes( array $plan ): array {
		$n = array();
		foreach ( $plan['pages'] as $pg ) {
			foreach ( $pg['deliverables'] as $d ) {
				$k       = str_replace( array( '"', ' ', "\u{00D7}" ), array( '', '', 'x' ), $d['dims'] );
				$n[ $k ] = ( $n[ $k ] ?? 0 ) + $d['qty'];
			}
		}
		ksort( $n );
		return $n;
	}
	private static function rolls_used( array $plan ): array {
		return array_values( array_unique( array_column( $plan['pages'], 'roll_width_in' ) ) );
	}

	/* ------------------------------------------------------------------ nothing set */

	public function test_with_nothing_set_every_plan_is_what_it_was(): void {
		$this->assertSame( array(), ZPREP_Kinds::all() );
		$this->assertNull( ZPREP_Kinds::spare_sheet() );
		$this->assertSame( 0, ZPREP_Kinds::first_roll( 'grey' ) );
		$this->assertFalse( ZPREP_Kinds::known() );
		// Thirteen jobs of every sort, each with five sets of options, held to the hash of their plans.
		$this->assertSame(
			'1e7b5ff4f54b8a3873769ebc1833625ea379df750146009bb628db2d92cf369c',
			zprepmatch_plans_hash( static function ( $m, $o ) { return self::plan( $m, $o ); } )
		);
	}

	public function test_kinds_with_words_only_change_no_plan_either(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array(
			array( 'key' => 'side', 'words' => array( 'side panel' ) ),
			array( 'key' => 'top', 'words' => array( 'table top' ), 'needs_size' => true ),
		);
		$this->assertSame(
			'1e7b5ff4f54b8a3873769ebc1833625ea379df750146009bb628db2d92cf369c',
			zprepmatch_plans_hash( static function ( $m, $o ) { return self::plan( $m, $o ); } )
		);
	}

	/* ------------------------------------------------------------------ the list as data */

	public function test_kinds_are_cleaned_and_keep_their_order(): void {
		$k = ZPREP_Kinds::clean_kinds( array(
			'Top'   => array( 'label' => '<b>Table</b>  top', 'words' => 'table top, , Table Top, cap', 'blank' => '40x20', 'extra' => '5' ),
			array( 'key' => 'side', 'blank' => array( 12, 12 ), 'needs_size' => 1 ),
			array( 'key' => 'side', 'label' => 'said twice' ),
			array( 'key' => 'other' ),
			array( 'key' => 'custom' ),
			array( 'key' => 'spare_sheet' ),
			array( 'label' => 'no key' ),
			'not a kind',
			array( 'key' => 'odd', 'blank' => array( 'w' => 0, 'h' => 5 ), 'extra' => -1 ),
		) );
		$this->assertSame( array( 'top', 'side', 'odd' ), array_keys( $k ) );
		$this->assertSame( array( 'key' => 'top', 'label' => 'Table top', 'words' => array( 'Table Top', 'cap' ), 'blank' => array( 'w' => 40.0, 'h' => 20.0 ), 'extra' => 5.0, 'needs_size' => false ), $k['top'] );
		$this->assertSame( array( 'w' => 12.0, 'h' => 12.0 ), $k['side']['blank'] );
		$this->assertNull( $k['side']['extra'], 'no extra given is not an extra of nothing' );
		$this->assertTrue( $k['side']['needs_size'] );
		$this->assertNull( $k['odd']['blank'] );
		$this->assertNull( $k['odd']['extra'] );
		$this->assertSame( array(), ZPREP_Kinds::clean_kinds( 'top' ) );
		$this->assertSame( $k, ZPREP_Kinds::clean_kinds( array_values( $k ) ), 'cleaning what was cleaned changes nothing' );
	}

	public function test_the_settings_box_says_what_was_stored(): void {
		$this->kinds();
		$text = ZPREP_Kinds::to_text( ZPREP_Kinds::all() );
		$this->assertSame(
			"side | Side panel | side panel | 12x12\nbase | Base panel | base panel | 20x10\ntop | Table top | table top, desk top | 40x20 +5\nshelf | Shelf | shelf |  | needs size",
			$text
		);
		$this->assertSame( ZPREP_Kinds::all(), ZPREP_Kinds::from_text( $text ) );
		$this->assertSame( array( 'lid' ), array_keys( ZPREP_Kinds::from_text( "\n lid \n | no key | x\n" ) ) );
		$zero = ZPREP_Kinds::from_text( 'lid | Lid | lid | 12x8 +0' );
		$this->assertSame( 0.0, $zero['lid']['extra'], 'an extra of nothing still means: cut from the blank' );
		$this->assertSame( $zero, ZPREP_Kinds::from_text( ZPREP_Kinds::to_text( $zero ) ) );
	}

	public function test_the_spare_sheet_and_the_first_roll_are_cleaned(): void {
		$this->assertSame( array( 'w' => 40.0, 'h' => 24.0, 'label' => '' ), ZPREP_Kinds::clean_spare_sheet( '40 x 24' ) );
		$this->assertNull( ZPREP_Kinds::clean_spare_sheet( array( 'w' => 40, 'label' => 'half a size' ) ) );
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::SHEET_OPT ] = array( 'w' => 40, 'h' => 24, 'label' => 'Extra sheet' );
		$this->assertSame( 'Extra sheet', ZPREP_Settings::kind_label( ZPREP_Kinds::SHEET ) );

		$this->assertSame( array( '*' => 60 ), ZPREP_Kinds::clean_first_roll( '60' ) );
		$this->assertSame( array( 'grey' => 60 ), ZPREP_Kinds::clean_first_roll( array( 'Grey' => '60', 'sand' => 0, 'a/b' => 36, 'blue' => 'wide' ) ) );
	}

	/* ------------------------------------------------------------------ what a line of text is */

	public function test_a_line_is_the_first_kind_whose_words_are_on_it(): void {
		$this->kinds();
		foreach ( array(
			'Side panel'                                   => 'side',
			'SIDE-PANELS, north wall'                      => 'side',
			'Sidepanel [12" x 24"] × 3'                    => 'side',
			"Side\u{00A0}panel \u{2014} north"             => 'side',
			"Side\u{2011}panel"                            => 'side',
			'Desk top over the side panel'                => 'side',
			'Desk top'                                    => 'top',
			'Shelf'                                        => 'shelf',
			'Shelflife'                                      => '',
			'Inside panel'                                 => '',
			'Something else [12 x 24] × 1'                 => 'other',
			'Something else'                               => '',
			''                                             => '',
		) as $text => $kind ) {
			$this->assertSame( $kind, ZPREP_Kinds::of_text( (string) $text ), (string) $text );
		}
		$this->assertTrue( ZPREP_Kinds::known() );
	}

	public function test_a_documents_own_lines_are_never_pieces(): void {
		$this->kinds();
		foreach ( array( 'Side panel installation', 'Install side panel [12 x 24]', 'Tax on side panels', 'Side panel fee', 'Side panel deposit', 'Side panel receipt', 'https://example.com/side-panel', 'Location: side panel, north', 'Total of 14 side panels', 'Total of 3 pieces [12 x 24]' ) as $line ) {
			$this->assertSame( '', ZPREP_Kinds::of_text( $line ), $line );
		}
		$GLOBALS['zdz_test_filters']['zprep_document_line'] = static function ( $is, $text ) { return false !== stripos( $text, 'montaje' ); };
		ZPREP_Kinds::flush();
		$this->assertSame( '', ZPREP_Kinds::of_text( 'Montaje, side panel' ), 'a word of the business\'s own language' );
		$this->assertSame( '', ZPREP_Kinds::of_text( 'Side panel installation' ), 'what Core knows stays known' );
	}

	public function test_the_catalog_names_kinds_too_and_a_ready_made_unit_is_not_a_piece(): void {
		$this->kinds();
		$this->catalog( array(
			'lid'        => array( 'panels', 'Bench lid', array( 'is_fabricated' => true ) ),
			'strip'      => array( 'panels', 'Edge strip', array() ),
			'ready-unit' => array( 'panels', 'Ready legs', array( 'is_fabricated' => false ) ),
			'side'       => array( 'panels', 'Wall flat', array() ),
			'big-table'  => array( 'tables', 'Round table', array( 'is_fabricated' => true ) ),
		) );
		// No product line bound to the queue: an item made here is a piece; one the catalog says nothing about is not sure.
		$this->assertSame( 'lid', ZPREP_Kinds::of_text( 'Bench lid' ) );
		$this->assertSame( '', ZPREP_Kinds::of_text( 'Edge strip' ) );
		$this->assertSame( 'other', ZPREP_Kinds::of_text( 'Edge strip [2 x 40]' ) );
		$this->assertSame( 'side', ZPREP_Kinds::of_text( 'Wall flat' ), 'a kind of the list, by its item' );
		$this->assertSame( '', ZPREP_Kinds::of_text( 'Ready legs for the side panel [12 x 24]' ), 'ready made, whatever else is on the line' );
		$this->assertTrue( ZPREP_Kinds::is_not_cut_here( 'Ready legs' ) );
		$this->assertFalse( ZPREP_Kinds::is_not_cut_here( 'Something else' ), 'nothing is sure about it' );

		$GLOBALS['zdz_test_options']['zprep_settings']['queue_subtype'] = 'panels';
		$this->assertSame( 'strip', ZPREP_Kinds::of_text( 'Edge strip' ) );
		$this->assertSame( '', ZPREP_Kinds::of_text( 'Round table [30 x 60]' ), 'another product line' );
		$this->assertTrue( ZPREP_Kinds::is_not_cut_here( 'Round table [30 x 60]' ) );
		$this->assertSame( 'side', ZPREP_Kinds::of_text( 'Round table with a side panel' ), 'a word of the list still names it' );
	}

	public function test_a_total_line_says_how_many_in_all(): void {
		$this->assertSame( 14, ZPREP_Kinds::total_of( 'Panels, made to fit. Total of 14 pieces.' ) );
		$this->assertSame( 14, ZPREP_Kinds::total_of( 'total of 14 flat grey panels' ) );
		$this->assertSame( 0, ZPREP_Kinds::total_of( 'Total of 14 dollars' ) );
		$this->assertSame( 0, ZPREP_Kinds::total_of( '14 pieces' ) );
		$GLOBALS['zdz_test_filters']['zprep_total_words'] = static function ( $w ) { $w[] = 'flaps'; return $w; };
		$this->assertSame( 4, ZPREP_Kinds::total_of( 'Total of 4 flaps' ) );
	}

	/* ------------------------------------------------------------------ what it is cut from */

	public function test_a_measured_size_is_cut_larger_and_never_smaller_than_the_blank(): void {
		$this->kinds();
		$at = static function ( $w, $h, bool $std = false ) { return ZPREP_Kinds::cut_size( 'top', $w, $h, $std ); };
		$this->assertSame( array( 'w' => 40.0, 'h' => 20.0 ), $at( 35.0, 15.0 ), 'five inches over is the blank exactly' );
		$this->assertSame( array( 'w' => 40.0, 'h' => 20.0 ), $at( 20.0, 10.0 ) );
		$this->assertSame( array( 'w' => 40.5, 'h' => 20.0 ), $at( 35.5, 15.0 ) );
		$this->assertSame( array( 'w' => 55.0, 'h' => 25.0 ), $at( 50.0, 20.0 ) );
		$this->assertSame( array( 'w' => 55.0, 'h' => 25.0 ), $at( 20.0, 50.0 ), 'one blank is one size, however it was written' );
		$this->assertSame( array( 'w' => 45.0, 'h' => 25.0 ), $at( 40.0, 20.0 ), 'a measured size the size of the blank is a measured one' );
		$this->assertSame( array( 'w' => 40.0, 'h' => 20.0 ), $at( 40.0, 20.0, true ), 'the standard size is the blank, never padded again' );
		$this->assertSame( array( 'w' => 40.0, 'h' => 20.0 ), $at( null, null ) );
		$this->assertNull( ZPREP_Kinds::cut_size( 'side', 10.0, 10.0 ), 'a standard size alone cuts a measured piece as measured' );
		$this->assertNull( ZPREP_Kinds::cut_size( 'nobody', 10.0, 10.0 ) );
	}

	public function test_an_extra_without_a_blank_is_added_to_the_measured_size(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array( array( 'key' => 'lid', 'extra' => 1.5 ) );
		$this->assertSame( array( 'w' => 11.5, 'h' => 21.5 ), ZPREP_Kinds::cut_size( 'lid', 10.0, 20.0 ) );
		$this->assertNull( ZPREP_Kinds::cut_size( 'lid', null, null ), 'and a line with no size still needs one' );
		$this->assertTrue( self::plan( array( self::piece_of( 'lid', 1, null, null ) ) )['batches'][0]['plan']['needs_dimensions'] );
	}

	public function test_the_plan_cuts_the_blank_and_says_so(): void {
		$this->kinds();
		$p = self::plan( array( self::piece_of( 'top', 3, 35, 15 ), self::piece_of( 'side', 2, null, null ) ) );
		$this->assertSame( array( '12x12' => 2, '40x20' => 3 ), self::sizes( $p ) );
		$this->assertSame( 'top|rectangle|grey|35|15|std', $p['batches'][0]['key'], 'known by the size noted, so a job half cut keeps its rows' );
		$this->assertTrue( $p['batches'][0]['as_cut'] );
		$this->assertSame( array( 'w' => 35.0, 'h' => 15.0 ), $p['batches'][0]['measured'] );
		$this->assertArrayNotHasKey( 'as_cut', $p['batches'][1], 'a standard size is not a blank to trim' );

		list( $top, $side ) = $p['deliverables'];
		$this->assertTrue( $top['as_cut'] );
		$this->assertSame( array( '40" × 20"' => 3 ), $top['dimensions'] );
		$this->assertSame( 'Cut 40" × 20", then trim to 35" × 15".', $top['note'] );
		$this->assertArrayNotHasKey( 'as_cut', $side );
		$this->assertArrayNotHasKey( 'note', $side );
		$marked = array();
		foreach ( $p['pages'] as $pg ) {
			foreach ( $pg['deliverables'] as $d ) {
				$marked[ $d['label'] ] = ! empty( $d['as_cut'] );
			}
		}
		$this->assertSame( array( 'Table top' => true, 'Side panel' => false ), $marked );
		$this->assertSame( array( '40×20 (as cut) Table top', '12×12 Side panel' ), array_column( ZPREP_Cut_State::items_from_plan( $p ), 'item_label' ), 'and so does the list of what is cut' );
		$this->assertSame( '', zprepio_plan_off_stock( $p ) );
	}

	public function test_one_line_for_each_blank_size_and_no_single_size_where_several_share_it(): void {
		$this->kinds();
		$p = self::plan( array( self::piece_of( 'top', 1, 35, 15 ), self::piece_of( 'top', 2, 20, 10 ), self::piece_of( 'top', 1, 50, 20 ) ) );
		$this->assertCount( 2, $p['deliverables'] );
		$this->assertSame( 3, $p['deliverables'][0]['qty'] );
		$this->assertSame( 'Cut 40" × 20", then trim to size.', $p['deliverables'][0]['note'] );
		$this->assertSame( 'Cut 55" × 25", then trim to 50" × 20".', $p['deliverables'][1]['note'] );
	}

	public function test_a_standard_size_is_not_padded_unless_a_measured_row_shares_its_batch(): void {
		$this->kinds();
		$std = self::piece_of( 'top', 1, 40, 20, array( 'size_source' => 'standard' ) );
		$this->assertSame( array( '40x20' => 1 ), self::sizes( self::plan( array( $std ) ) ) );
		$this->assertSame( array( '40x20' => 2 ), self::sizes( self::plan( array( self::piece_of( 'top', 2, null, null ) ) ) ) );
		// Two rows of one size are one batch and one cut size: with a measured one among them, the larger one.
		$p = self::plan( array( $std, self::piece_of( 'top', 1, 40, 20 ) ) );
		$this->assertSame( array( '45x25' => 2 ), self::sizes( $p ) );
		$this->assertCount( 1, $p['batches'] );
	}

	public function test_a_row_typed_as_the_piece_is_cut_as_typed(): void {
		$this->kinds();
		$p = self::plan( array( self::piece_of( 'top', 1, 35, 15, array( 'as_typed' => true ) ) ) );
		$this->assertSame( array( '35x15' => 1 ), self::sizes( $p ) );
		$this->assertArrayNotHasKey( 'as_cut', $p['batches'][0] );
	}

	public function test_a_round_piece_of_such_a_kind_is_cut_from_the_blank(): void {
		$this->kinds();
		$round = array( 'shape' => 'circle' );
		$this->assertSame( array( '40x35' => 1 ), self::sizes( self::plan( array( self::piece_of( 'top', 1, 30, null, $round ) ) ) ) );
		$this->assertSame( array( '40x20' => 1 ), self::sizes( self::plan( array( self::piece_of( 'top', 1, null, null, $round ) ) ) ) );
		$this->assertTrue( self::plan( array( self::piece_of( 'side', 1, 12, 12, $round ) ) )['batches'][0]['plan']['not_cut'], 'a round piece of another kind comes ready made, as before' );
	}

	public function test_a_blank_no_roll_takes_is_named_at_the_size_it_is_cut(): void {
		$this->kinds();
		// 44 x 47 comes out of the 48-inch roll as noted; five inches larger, it does not.
		$p = self::plan( array( self::piece_of( 'top', 1, 44, 47, array( 'color' => 'sand' ) ) ) );
		$this->assertSame( array( 'Table top (52×49)' ), array_column( $p['dropped'], 'label' ) );
		$this->assertSame( array(), $p['pages'] );
	}

	public function test_a_leftover_is_matched_by_the_size_the_piece_is_cut_at(): void {
		$this->kinds();
		$db = new class() extends ZPrepIo_Sqlite_DB {
			public $asked = array();
			public function get_results( $sql, $output = OBJECT ) { $this->asked[] = (string) $sql; return array(); }
		};
		$GLOBALS['wpdb'] = $db;
		self::plan( array( self::piece_of( 'top', 1, 35, 15 ) ), array( 'use_leftovers' => true ) );
		$this->assertStringContainsString( '40', implode( "\n", $db->asked ) );
		$this->assertStringNotContainsString( '35', implode( "\n", $db->asked ) );
	}

	public function test_the_review_screen_says_what_the_plan_will_cut(): void {
		$this->kinds();
		$rows = array(
			'a' => self::piece_of( 'top', 1, 35, 15 ),
			'b' => self::piece_of( 'top', 1, 40, 20, array( 'size_source' => 'standard' ) ),
			'c' => self::piece_of( 'top', 1, 40, 20 ),
			'd' => self::piece_of( 'side', 1, 9, 9 ),
			'e' => self::piece_of( 'top', 0, null, null ),
			'f' => self::piece_of( 'top', 1, 600, 15 ),
			'g' => 'not a row',
		);
		$cut = ( new ZPREP_Engine() )->cut_sizes_as_planned( $rows );
		$this->assertSame( array( 'w' => 40.0, 'h' => 20.0 ), $cut['a'] );
		$this->assertSame( array( 'w' => 45.0, 'h' => 25.0 ), $cut['b'], 'its batch has a measured one of that size in it' );
		$this->assertSame( $cut['b'], $cut['c'] );
		$this->assertNull( $cut['d'] );
		$this->assertSame( $cut['b'], $cut['e'], 'so is a row with no size, which takes the standard one' );
		$this->assertNull( $cut['f'], 'an area waiting for a measurement is not cut from a blank' );
		$this->assertNull( $cut['g'] );
		$plan = self::plan( array( $rows['a'], $rows['b'], $rows['c'], $rows['d'] ) );
		$this->assertSame( array( '40x20' => 1, '45x25' => 2, '9x9' => 1 ), self::sizes( $plan ) );
	}

	public function test_what_code_may_add_by_itself(): void {
		$this->kinds();
		$this->assertTrue( ZPREP_Kinds::may_add( 'side' ) );
		$this->assertTrue( ZPREP_Kinds::may_add( 'top' ) );
		$this->assertFalse( ZPREP_Kinds::may_add( 'shelf' ), 'it has to be measured' );
		$this->assertFalse( ZPREP_Kinds::may_add( ZPREP_Kinds::OTHER ) );
		$this->assertFalse( ZPREP_Kinds::may_add( 'nobody' ), 'no standard size is known' );
		$this->assertSame( '2 × Side panel, 1 × other', ZPREP_Kinds::words( array( 'total' => 3, 'types' => array( 'side' => 2, 'other' => 1 ), 'bundle' => false ) ) );
		$this->assertSame( '14 pieces', ZPREP_Kinds::words( array( 'total' => 14, 'types' => array(), 'bundle' => true ) ) );
	}

	/* ------------------------------------------------------------------ the roll tried first */

	public function test_the_first_roll_is_tried_first_on_either_table(): void {
		$job = array( self::piece_of( 'side', 6, 12, 12 ) );
		$this->assertSame( array( 40 ), self::rolls_used( self::plan( $job ) ), 'the flat table takes the narrow roll' );
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = array( 'grey' => 60 );
		$this->assertSame( array( 60 ), self::rolls_used( self::plan( $job ) ) );
		$this->assertSame( array( 60 ), self::rolls_used( self::plan( $job, array( 'workspace' => 'large' ) ) ) );
		$this->assertSame( array( 40 ), self::rolls_used( self::plan( $job, array( 'force_roll' => 40 ) ) ), 'a roll somebody chose is used as chosen' );
		$sand = array( self::piece_of( 'side', 6, 12, 12, array( 'color' => 'sand' ) ) );
		$this->assertSame( array( 48 ), self::rolls_used( self::plan( $sand ) ), 'nothing is set for this colour' );
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = array( '*' => 60 );
		$this->assertSame( array( 48 ), self::rolls_used( self::plan( $sand ) ), 'and it is not kept in that width' );
	}

	public function test_the_auto_choice_says_which_roll_is_first(): void {
		$say = static function ( $first ): string {
			$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = $first;
			return ZPREP_Kinds::auto_roll_label();
		};
		$this->assertSame( 'Auto', $say( array() ), 'nothing set: as it always read' );
		$this->assertSame( 'Auto (40" first for grey)', $say( 40 ) );
		$this->assertSame( 'Auto (60" first for grey)', $say( 60 ), 'the other colour is not kept in that width' );
		$this->assertSame( 'Auto (60" first for grey; 48" first for sand)', $say( array( 'sand' => 48, '*' => 60 ) ) );
	}

	public function test_the_other_rolls_are_for_what_the_first_cannot_take(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = 60;
		// 28 x 57 is longer than a sheet of the wide roll, and comes out of the narrow one.
		$p = self::plan( array( self::piece_of( 'side', 1, 28, 57 ), self::piece_of( 'base', 1, 41, 46 ) ) );
		$this->assertSame( array(), $p['dropped'] );
		$by = array();
		foreach ( $p['pages'] as $pg ) {
			$by[ $pg['roll_width_in'] ] = $pg['deliverables'][0]['dims'];
		}
		ksort( $by );
		$this->assertSame( array( 40 => '28" × 57"', 60 => '41" × 46"' ), $by );
	}

	public function test_long_work_takes_the_narrowest_roll_that_carries_it(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = 60;
		$p = self::plan( array(
			self::piece_of( 'base', 1, 600, 11 ),
			self::piece_of( 'base', 1, 72, 11, array( 'measure' => 'section', 'run_key' => 'a' ) ),
			self::piece_of( 'base', 1, 72, 40, array( 'measure' => 'section', 'run_key' => 'b' ) ),
			self::piece_of( 'side', 1, 30, 130, array( 'measure' => 'piece' ) ),
		) );
		$at = array();
		foreach ( $p['pages'] as $pg ) {
			$at[] = array( $pg['roll_width_in'], (string) ( $pg['run_key'] ?? '' ), ! empty( $pg['needs_sections'] ) );
		}
		$this->assertContains( array( 40, '', true ), $at, 'an area waiting to be measured' );
		$this->assertContains( array( 40, 'a', false ), $at, 'a narrow section' );
		$this->assertContains( array( 60, 'b', false ), $at, 'a wide one' );
		$this->assertContains( array( 40, '', false ), $at, 'a piece no sheet takes whole' );
	}
}
