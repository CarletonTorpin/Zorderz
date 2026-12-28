<?php
/**
 * Where the kinds of piece, the spare sheet, the first roll and the job check are set: Prep's settings page and an Identity
 * Pack. And what an internal order's sizes mean: the pieces themselves, or what was measured.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

if ( ! function_exists( 'checked' ) ) {
	function checked( $a, $b = true, $echo = true ) {
		$out = (string) $a === (string) $b ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
}

final class PrepMatchSettingsTest extends ZPrepMatch_Case {

	private static function pack(): array {
		return array(
			'catalog' => array( 'prep' => array(
				'kinds'       => array(
					array( 'key' => 'top', 'label' => 'Table top', 'words' => array( 'table top' ), 'blank' => array( 'w' => 40, 'h' => 20 ), 'extra' => 5 ),
					array( 'key' => 'shelf', 'needs_size' => true ),
				),
				'spare_sheet' => array( 'w' => 40, 'h' => 24, 'label' => 'Spare sheet' ),
			) ),
			'rules'   => array( 'prep' => array( 'first_roll' => array( 'grey' => 60 ), 'match' => array( 'on' => true, 'decide' => 'office' ) ) ),
		);
	}

	public function test_an_identity_pack_sets_them_and_can_be_put_back(): void {
		$files = self::pack();
		$this->assertSame(
			array( array( 'catalog', 'prep.kinds' ), array( 'catalog', 'prep.spare_sheet' ), array( 'rules', 'prep.first_roll' ), array( 'rules', 'prep.match' ) ),
			array_map( static function ( $r ) { return array( $r['file'], $r['path'] ); }, ZPREP_Pack::preview( $files ) )
		);
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = array( 'sand' => 36 );
		$kept = ZPREP_Pack::snapshot( $files );
		$this->assertCount( 4, ZPREP_Pack::apply( $files ) );
		$this->assertSame( array( 'top', 'shelf' ), array_keys( ZPREP_Kinds::all() ) );
		$this->assertTrue( ZPREP_Kinds::from_blank( 'top' ) );
		$this->assertSame( 60, ZPREP_Kinds::first_roll( 'grey' ) );
		$this->assertSame( array( 'on' => true, 'decide' => 'office', 'cover' => true, 'hide' => false ), ZPREP_Match::settings() );
		$this->assertSame( array(), ZPREP_Pack::preview( $files ) );

		ZPREP_Pack::restore( $kept );
		$this->assertSame( array(), ZPREP_Kinds::all() );
		$this->assertFalse( ZPREP_Match::on() );
		$this->assertSame( array( 'sand' => 36 ), $GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] );
		foreach ( array( ZPREP_Kinds::OPT, ZPREP_Kinds::SHEET_OPT, ZPREP_Match::OPT ) as $opt ) {
			$this->assertArrayNotHasKey( $opt, $GLOBALS['zdz_test_options'], '"not set at all" is not set at all again' );
		}
		$this->assertSame( array(), ZPREP_Pack::plan( array( 'catalog' => array( 'prep' => array() ), 'rules' => array( 'prep' => array() ) ) ), 'a pack that says nothing about them changes nothing' );
	}

	public function test_what_the_settings_page_sends_is_cleaned(): void {
		$text = "top | Table top | table top, desk top | 40x20 +5\nshelf | Shelf | shelf | | needs size\n<script> | x";
		$list = ZPREP_Match_Admin::sanitize_kinds( array( 'text' => $text ) );
		$this->assertSame( array( 'top', 'shelf', 'script' ), array_column( $list, 'key' ), 'a key is a slug' );
		$this->assertSame( array( 'w' => 40.0, 'h' => 20.0 ), $list[0]['blank'] );
		$this->assertSame( $list, ZPREP_Match_Admin::sanitize_kinds( $list ), 'a stored list is cleaned to itself' );
		$this->assertSame( array(), ZPREP_Match_Admin::sanitize_kinds( null ) );
		$this->assertSame( array( 'w' => 40.0, 'h' => 24.0, 'label' => 'Spare' ), ZPREP_Match_Admin::sanitize_spare_sheet( array( 'w' => '40', 'h' => '24', 'label' => '<i>Spare</i>' ) ) );
		$this->assertSame( array(), ZPREP_Match_Admin::sanitize_spare_sheet( array( 'w' => '', 'h' => '', 'label' => 'Spare' ) ) );
		$this->assertSame( array( '*' => 60, 'sand' => 36 ), ZPREP_Match_Admin::sanitize_first_roll( array( 'text' => "*,60\nSand, 36\nblue\n" ) ) );
		$this->assertSame( array( '*' => 60 ), ZPREP_Match_Admin::sanitize_first_roll( array( '*' => 60 ) ) );
		$this->assertSame( array( 'on' => true, 'decide' => 'billing', 'cover' => false, 'hide' => false ), ZPREP_Match_Admin::sanitize_match( array( 'on' => '1', 'decide' => 'billing', 'cover' => '0', 'hide' => '0' ) ) );
	}

	public function test_the_page_shows_what_is_stored_and_what_stands_in_the_way(): void {
		$this->kinds();
		$this->spare_sheet();
		$this->check_on( array( 'decide' => 'billing', 'hide' => true ) );
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::ROLL_OPT ] = array( '*' => 60 );
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ][0]['label'] = 'Side "A" <b>';
		ob_start();
		ZPREP_Match_Admin::render_section( false );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'side | Side &quot;A&quot; | side panel | 12x12', $html, 'escaped, and tags are not kept' );
		$this->assertStringContainsString( 'top | Table top | table top, desk top | 40x20 +5', $html );
		$this->assertStringContainsString( '*,60', $html );
		$this->assertMatchesRegularExpression( '/value="billing"[^>]*selected/', $html );
		$this->assertMatchesRegularExpression( '/name="zprep_match\[hide\]" value="1"\s+checked/', $html );
		foreach ( array( 'on', 'cover', 'hide' ) as $box ) {
			$this->assertStringContainsString( '<input type="hidden" name="zprep_match[' . $box . ']" value="0" />', $html, 'a box that is not ticked says so' );
		}
		$this->assertStringContainsString( 'the billing system is not connected', $html );
		$this->assertSame( '', ZPREP_Match_Admin::trouble( true ) );
		unset( $GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] );
		$this->assertStringContainsString( 'no words to tell a piece by', ZPREP_Match_Admin::trouble( true ) );
		$GLOBALS['zdz_test_options'][ ZPREP_Match::OPT ] = array();
		$this->assertSame( '', ZPREP_Match_Admin::trouble( false ), 'nothing to say while it is off' );
	}

	/* ------------------------------------------------------------------ an internal order's sizes */

	private function order_of_top( string $purpose ): array {
		return $this->saved( array( 'stock' => 'roll', 'sheet_w' => '', 'sheet_l' => '', 'purpose_code' => $purpose, 'pieces' => array( self::piece( 3, 35, 15, '', 'top' ) ) ) );
	}

	public function test_a_size_typed_on_an_order_is_the_piece_unless_its_purpose_says_measured(): void {
		$this->kinds();
		$stored = ZPREP_Admin::sanitize_internal_orders( array( 'purposes_text' => "fixtures,FIX,Shop fixtures\nahead,AHD,Paperwork to follow [measured]" ) );
		$this->assertSame( array( 'label' => 'Paperwork to follow', 'code' => 'AHD', 'sizes' => 'measured' ), $stored['purposes']['ahead'] );
		$this->assertSame( array( 'label' => 'Shop fixtures', 'code' => 'FIX' ), $stored['purposes']['fixtures'] );
		$sizes = static function ( $said ) {
			return ZPREP_Settings::clean_internal_purposes( array( 'ahead' => array( 'label' => 'Ahead', 'code' => 'AHD', 'sizes' => $said ) ) )['ahead']['sizes'] ?? '';
		};
		$this->assertSame( array( 'measured', 'measured', 'measured' ), array_map( $sizes, array( 'measured', ' Measured', 'on site' ) ), 'a stored list or a pack may say it in a word of its own' );
		$this->assertSame( array( '', '', '', '' ), array_map( $sizes, array( '', 'pieces', false, array( 'measured' ) ) ), 'and nothing, or "pieces", is the pieces themselves' );
		$this->assertSame( $stored, ZPREP_Admin::sanitize_internal_orders( $stored ), 'and it is kept when the page is saved again' );
		$GLOBALS['zdz_test_options'][ ZPREP_Settings::INTERNAL_OPT ] = $stored;

		$cut = static function ( array $row ): array {
			$plan = ( new ZPREP_Engine() )->compute_plan( ZPREP_Remakes::measurements( $row, 'grey' ), ZPREP_Remakes::plan_options( $row ) );
			return array_keys( $plan['deliverables'][0]['dimensions'] );
		};
		$typed = $this->order_of_top( 'fixtures' );
		$this->assertSame( array( '35" × 15"' ), $cut( $typed ), 'what that page counts is what is cut' );
		$this->assertArrayNotHasKey( 'as_cut', ZPREP_Remakes::card( $typed )['measurements'][0] );
		$open = $this->order_of_top( 'ahead' );
		$this->assertSame( array( '40" × 20"' ), $cut( $open ) );
		$m = ZPREP_Remakes::card( $open )['measurements'][0];
		$this->assertSame( array( 35.0, 15.0, true, 40.0, 20.0 ), array( $m['width_in'], $m['height_in'], $m['as_cut'], $m['cut_w_in'], $m['cut_h_in'] ), 'its card says what will be cut' );

		// An order is saved only when it can be cut, so it is laid out at the size it will be cut at: a 36 x 15 sheet takes the
		// piece as typed, and not the blank a measured size like it is cut from.
		$sheet = array( 'sheet_w' => '36', 'sheet_l' => '15', 'pieces' => array( self::piece( 1, 35, 15, '', 'top' ) ) );
		$this->saved( $sheet + array( 'purpose_code' => 'fixtures' ) );
		$e = ZPREP_Remakes::create( self::order( $sheet + array( 'purpose_code' => 'ahead' ) ), self::ALEX );
		$this->assertInstanceOf( WP_Error::class, $e );
		$this->assertSame( 'zprep_internal_no_plan', $e->get_error_code() );

		$remake = ZPREP_Remakes::create( array( 'customer_label' => 'Example Co', 'reason_code' => 'miscut', 'color' => 'grey', 'pieces' => array( array( 'qty' => 1, 'kind' => 'top', 'width' => 35, 'height' => 15 ) ) ), self::ALEX );
		$this->assertSame( array( '35" × 15"' ), $cut( $remake ), 'a remake takes a cut list: its sizes are pieces already' );
	}

	public function test_the_form_offers_the_listed_kinds_and_their_names_are_the_businesss(): void {
		$this->kinds();
		$this->assertSame( array( 'side' => 'Side panel', 'base' => 'Base panel', 'top' => 'Table top', 'shelf' => 'Shelf', 'custom' => 'Custom' ), ZPREP_Settings::internal_kinds() );
		$this->assertSame( array( 'w' => 12.0, 'h' => 12.0 ), ZPREP_Settings::default_dimensions_for( 'side' ) );
		$this->assertNull( ZPREP_Settings::default_dimensions_for( 'shelf' ) );
		$this->catalog( array( 'shelf' => array( 'panels', 'Shelf', array( 'is_fabricated' => false ) ) ) );
		$this->assertArrayNotHasKey( 'shelf', ZPREP_Settings::internal_kinds(), 'what the catalog says comes ready made is not cut here' );
	}

	public function test_with_no_kinds_listed_an_orders_rows_carry_nothing_new(): void {
		$row = $this->saved();
		$this->assertSame( array( 'kind', 'qty', 'width_in', 'height_in', 'shape', 'color', 'notes' ), array_keys( ZPREP_Remakes::measurements( $row, 'grey' )[0] ) );
		$this->assertSame( ZPREP_Remakes::measurements( $row, 'grey' ), ZPREP_Remakes::card( $row )['measurements'] );
	}
}
