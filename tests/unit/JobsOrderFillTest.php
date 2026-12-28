<?php
/**
 * A material order filled in from the estimate (ZJOB_Order_Fill), by what the order form says about itself: which lines it
 * takes, where each field's value is from, how a size is written, the tag, what was left out and why. Neutral forms only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$zjob_fill_inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book.php';
require_once $zjob_fill_inc . 'class-zjob-project-orders.php';
require_once $zjob_fill_inc . 'class-zjob-order-paper.php';
require_once $zjob_fill_inc . 'class-zjob-visits.php';
unset( $zjob_fill_inc );

final class JobsOrderFillTest extends TestCase {

	const PROJECT = array( 'id' => '01J8ZQ4T7M0000000000000001', 'human_code' => 'PRJ-2026-0001', 'customer_name' => 'Alex Exampleton', 'customer_business' => '' );

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZJOB_Project_Orders::flush_memo();
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			ZDZ_Business_Profile::flush();
		}
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	/** Two forms of made-up lamp makers: sizes split in two, a pair with sides, words for the color and the model. */
	private static function lamps( array $over = array() ): array {
		return $over + array(
			'label'       => 'Alpha lamps',
			'short'       => 'Alpha',
			'supplier'    => 'alpha',
			'takes'       => array(
				'words'  => array( 'lamp', 'lamps' ),
				'named'  => array( 'alpha', 'brightline' ),
				'others' => array( 'beta' ),
				'not'    => array( array( 'words' => array( 'repair', 'service', 're-wire' ), 'why' => 'A repair, not a new lamp.' ) ),
			),
			'pair'        => array( 'words' => array( 'pair', 'double' ), 'field' => 'side', 'values' => array( 'L', 'R' ) ),
			'sizes'       => array( 'unit' => 'in', 'as' => 'fraction', 'nearest' => 16, 'turn_below' => 48 ),
			'unit_fields' => array(
				array( 'k' => 'type', 'label' => 'Type', 'type' => 'choice', 'options' => array( array( 'S', 'Standing' ), array( 'H', 'Hanging' ) ), 'from' => 'words', 'words' => array( 'S' => array( 'standing', 'floor stand' ), 'H' => array( 'hanging' ) ) ),
				array( 'k' => 'high', 'label' => 'Height', 'from' => 'height' ),
				array( 'k' => 'wide', 'label' => 'Width', 'from' => 'width' ),
				array( 'k' => 'color', 'label' => 'Color', 'type' => 'choice', 'options' => array( array( 'W', 'White' ), array( 'K', 'Black' ) ), 'from' => 'words', 'not_beside' => array( 'shade' ) ),
				array( 'k' => 'side', 'label' => 'Side', 'type' => 'choice', 'options' => array( array( 'L', 'Left' ), array( 'R', 'Right' ) ), 'from' => 'side' ),
				array( 'k' => 'qty', 'label' => 'Quantity', 'type' => 'number' ),
				array( 'k' => 'tag', 'label' => 'Tag', 'from' => 'customer_last_name', 'max' => 12 ),
			),
		);
	}

	private static function beta(): array {
		return array(
			'label'       => 'Beta lamps in stock sizes',
			'short'       => 'Beta',
			'supplier'    => 'beta',
			'takes'       => array( 'words' => array( 'lamp' ), 'named' => array( 'beta' ), 'which' => array( 'compact', 'grand' ), 'unnamed' => 'leave' ),
			'sizes'       => array( 'unit' => 'in', 'stock' => array( array( 'k' => 'S', 'w' => 12, 'h' => 24 ), array( 'k' => 'M', 'w' => 24, 'h' => 24 ), array( 'k' => 'L', 'w' => 24, 'h' => 48 ) ) ),
			'unit_fields' => array(
				array( 'k' => 'stock', 'label' => 'Stock size', 'type' => 'choice', 'options' => array( array( 'S', '12 x 24' ), array( 'M', '24 x 24' ), array( 'L', '24 x 48' ) ), 'from' => 'stock_size' ),
				array( 'k' => 'space', 'label' => 'Space', 'from' => 'size' ),
				array( 'k' => 'qty', 'label' => 'Quantity', 'type' => 'number' ),
			),
		);
	}

	private static function forms(): array {
		return array(
			'materials' => ZJOB_Project_Orders::core_form(),
			'alpha'     => ZJOB_Project_Orders::clean_form( self::lamps() ),
			'beta'      => ZJOB_Project_Orders::clean_form( self::beta() ),
		);
	}

	private static function lines( array $items ): array {
		return ZJOB_Order_Fill::lines_from( $items );
	}

	private static function item( string $name, string $size = '', array $more = array() ): array {
		return $more + array( 'description' => $name, 'sub_description' => '', 'quantity' => 1, 'unit_price' => 111, 'dimensions' => $size );
	}

	private static function fill( string $form, array $items, array $on = array(), array $project = self::PROJECT ): array {
		return ZJOB_Order_Fill::fill( $form, self::lines( $items ), self::forms(), $project, $on );
	}

	/* ── the fields ──────────────────────────────────────────────────────── */

	public function test_each_field_takes_its_value_from_where_the_form_says(): void {
		$r = self::fill( 'alpha', array( self::item( 'Alpha standing lamp', '10.5 x 40', array( 'sub_description' => 'White, switch on the left', 'quantity' => 2 ) ) ) );
		$this->assertCount( 1, $r['units'] );
		$u = $r['units'][0];
		$this->assertSame( array( 'S', '40', '10 1/2', 'W', 'L', '2', 'Exampleton' ), array( $u['type'], $u['high'], $u['wide'], $u['color'], $u['side'], $u['qty'], $u['tag'] ) );
		$this->assertSame( array( 'type' => 'text', 'high' => 'estimate', 'wide' => 'estimate', 'color' => 'text', 'side' => 'text', 'qty' => 'estimate', 'tag' => 'estimate' ), $u['src'], 'and each says where it is from' );
		$this->assertSame( array( 0 => 'Alpha standing lamp' ), $r['used'] );
	}

	public function test_a_value_is_blank_when_the_words_do_not_say_exactly_one(): void {
		$r = self::fill( 'alpha', array( self::item( 'Alpha standing or hanging lamp, black or white' ) ) )['units'][0];
		foreach ( array( 'type', 'color', 'side', 'high', 'wide' ) as $k ) {
			$this->assertArrayNotHasKey( $k, $r, $k . ': blank for a person' );
		}
		$this->assertArrayNotHasKey( 'color', self::fill( 'alpha', array( self::item( 'Alpha lamp, blackish' ) ) )['units'][0], 'whole words only' );
	}

	public function test_a_color_beside_another_part_is_that_parts(): void {
		$this->assertSame( 'W', self::fill( 'alpha', array( self::item( 'White Alpha lamp with a black glass shade' ) ) )['units'][0]['color'] );
		$this->assertArrayNotHasKey( 'color', self::fill( 'alpha', array( self::item( 'Alpha lamp, black shade' ) ) )['units'][0] );
	}

	public function test_a_size_wider_than_high_is_turned_only_as_far_as_the_form_says(): void {
		$u = self::fill( 'alpha', array( self::item( 'Alpha lamp', '40 x 16' ) ) )['units'][0];
		$this->assertSame( array( '40', '16' ), array( $u['high'], $u['wide'] ) );
		$u = self::fill( 'alpha', array( self::item( 'Alpha lamp', '90 x 60' ) ) )['units'][0];
		$this->assertSame( array( '60', '90' ), array( $u['high'], $u['wide'] ), 'higher than that: as it was written' );
	}

	public function test_a_size_only_in_the_words_is_read_and_marked_so(): void {
		$u = self::fill( 'alpha', array( self::item( 'Alpha lamp 14" x 40 3/8"' ) ) )['units'][0];
		$this->assertSame( array( '40 3/8', '14', 'text' ), array( $u['high'], $u['wide'], $u['src']['high'] ) );
	}

	public function test_a_pair_is_two_rows_each_half_the_width(): void {
		$r = self::fill( 'alpha', array( self::item( 'Alpha lamp pair', '21 x 40', array( 'quantity' => 1 ) ) ) )['units'];
		$this->assertSame( array( array( 'L', '10 1/2', 'derived', 'derived' ), array( 'R', '10 1/2', 'derived', 'derived' ) ), array_map( static function ( $u ) {
			return array( $u['side'], $u['wide'], $u['src']['wide'], $u['src']['side'] );
		}, $r ) );
		$this->assertSame( array( 'u1', 'u2' ), array_column( $r, 'k' ) );
		$this->assertSame( array( 0, 0 ), array_column( $r, 'line' ), 'both from the one line' );
	}

	public function test_the_side_estimates_keeps_for_the_team_goes_ahead_of_loose_words(): void {
		$note = array( 'side' => array( 'text' => 'x', 'notes' => array( array( 'id' => 's1', 'side' => 'left', 'opposite' => 'right', 'conflict' => false ) ) ) );
		$u    = self::fill( 'alpha', array( self::item( 'Alpha lamp, right of the desk', '', $note ) ) )['units'][0];
		$this->assertSame( array( 'L', 'estimate' ), array( $u['side'], $u['src']['side'] ) );
		$note['side']['notes'][0]['conflict'] = true;
		$this->assertSame( 'R', self::fill( 'alpha', array( self::item( 'Alpha lamp, right of the desk', '', $note ) ) )['units'][0]['side'], 'two sides that do not agree say nothing' );
		$opp                          = self::lamps();
		$opp['unit_fields'][4]['side_of'] = 'opposite';
		$note['side']['notes'][0]['conflict'] = false;
		$rows = ZJOB_Order_Fill::rows( ZJOB_Project_Orders::clean_form( $opp ), self::lines( array( self::item( 'Alpha lamp', '', $note ) ) )[0], self::PROJECT );
		$this->assertSame( 'R', $rows[0]['side'] );
	}

	public function test_the_smallest_stock_size_that_covers_it_or_none(): void {
		$get = static function ( string $size ): array {
			$u = self::fill( 'beta', array( self::item( 'Beta compact lamp', $size ) ) )['units'][0];
			return array( $u['stock'] ?? '', $u['space'] ?? '' );
		};
		$this->assertSame( array( 'S', '10 x 20' ), $get( '10 x 20' ) );
		$this->assertSame( array( 'M', '13 x 20' ), $get( '13 x 20' ), 'height first, then width' );
		$this->assertSame( array( 'L', '12 x 25' ), $get( '12 x 25' ) );
		$this->assertSame( array( '', '30 x 60' ), $get( '30 x 60' ), 'nothing in stock covers it: blank, and the size stays' );
	}

	public function test_sizes_are_written_the_way_the_supplier_writes_them(): void {
		$w = static function ( float $v, array $s, string $u = 'in' ): string {
			return ZJOB_Order_Fill::written( $v, $s, $u );
		};
		$this->assertSame( array( '40 1/2', '40', '3/16', '40 1/4' ), array( $w( 40.5, array( 'as' => 'fraction' ) ), $w( 40.01, array( 'as' => 'fraction' ) ), $w( 0.1875, array( 'as' => 'fraction' ) ), $w( 40.3, array( 'as' => 'fraction', 'nearest' => 4 ) ) ) );
		$this->assertSame( array( '40.5', '100', '250' ), array( $w( 40.5, array() ), $w( 100, array() ), $w( 250, array(), 'mm' ) ) );
		$this->assertSame( '', ZJOB_Order_Fill::written( null, array(), 'in' ) );
		$this->assertSame( array( 254.0, 508.0 ), ZJOB_Order_Fill::measure( '10" x 20"', 'mm' ) );
		$this->assertSame( array( 250.0, 500.0 ), ZJOB_Order_Fill::measure( '250mm x 500mm', 'mm' ), 'and back again without a crumb' );
	}

	public function test_a_metric_business_writes_its_own_numbers(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'units' => 'metric' ) );
		ZDZ_Business_Profile::flush();
		$this->assertTrue( ZDZ_Business_Profile::metric() );
		$this->assertSame( array( 400.0, 1100.0 ), ZJOB_Order_Fill::measure( '400 x 1100', 'mm' ), 'a size with no unit is what the business writes, never inches' );
		$form = self::lamps( array( 'sizes' => array() ) );
		$u    = ZJOB_Order_Fill::rows( ZJOB_Project_Orders::clean_form( $form ), self::lines( array( self::item( 'Alpha lamp', '400 x 1100' ) ) )[0], self::PROJECT )[0];
		$this->assertSame( array( '1100', '400' ), array( $u['high'], $u['wide'] ) );
	}

	/* ── whose line is it ────────────────────────────────────────────────── */

	public function test_what_is_left_out_says_why(): void {
		$r = self::fill( 'alpha', array(
			self::item( 'Alpha lamp' ),
			self::item( 'Alpha lamp repair' ),
			self::item( 'Beta compact lamp' ),
			self::item( 'Shelf' ),
			self::item( 'Discount', '', array( 'unit_price' => -20 ) ),
		) );
		$this->assertCount( 1, $r['units'] );
		$this->assertSame( array(
			array( 'name' => 'Alpha lamp repair', 'why' => 'A repair, not a new lamp.' ),
			array( 'name' => 'Beta compact lamp', 'why' => 'On the form "Beta".' ),
			array( 'name' => 'Shelf', 'why' => 'Not one of this form\'s products.' ),
			array( 'name' => 'Discount', 'why' => 'Nothing to order.' ),
		), $r['left_out'] );
	}

	private static function place( string $form, string $name, string $sub = '' ): array {
		return ZJOB_Order_Fill::place( $form, self::lines( array( self::item( $name, '', array( 'sub_description' => $sub ) ) ) )[0], self::forms() );
	}

	public function test_what_has_to_be_checked_about_a_line(): void {
		$this->assertSame( '', self::place( 'alpha', 'Alpha lamp' )['check'] );
		$p = self::place( 'alpha', 'Reading lamp' );
		$this->assertSame( array( true, 'unnamed' ), array( $p['on'], $p['code'] ), 'no maker named: on the form that was chosen, to be checked' );
		$p = self::place( 'alpha', 'Alpha lamp', 'instead of the Beta one' );
		$this->assertSame( array( true, 'makers' ), array( $p['on'], $p['code'] ) );
		$this->assertStringContainsString( 'Alpha, Beta', $p['check'] );
		$p = self::place( 'beta', 'Beta lamp' );
		$this->assertSame( array( true, 'which' ), array( $p['on'], $p['code'] ), 'the maker, but not which of its products' );
		$this->assertSame( array( false, 'Names no maker.' ), array( self::place( 'beta', 'Reading lamp' )['on'], self::place( 'beta', 'Reading lamp' )['why'] ) );
		$this->assertFalse( self::place( 'alpha', 'Beta compact lamp' )['on'] );
	}

	public function test_words_that_mean_other_work_only_until_the_maker_is_named(): void {
		$form                  = self::lamps();
		$form['takes']['not'][] = array( 'words' => array( 'garden' ), 'why' => 'A garden lamp.', 'unnamed' => true );
		$forms                 = array( 'alpha' => ZJOB_Project_Orders::clean_form( $form ) );
		$place                 = static function ( string $name ) use ( $forms ): array {
			return ZJOB_Order_Fill::place( 'alpha', self::lines( array( self::item( $name ) ) )[0], $forms );
		};
		$this->assertSame( array( false, 'A garden lamp.' ), array( $place( 'Lamp for the garden' )['on'], $place( 'Lamp for the garden' )['why'] ) );
		$this->assertTrue( $place( 'Alpha lamp for the garden' )['on'], 'there it says where the lamp goes' );
		$this->assertFalse( $place( 'Alpha lamp repair, garden' )['on'] );
	}

	public function test_the_makers_other_product_goes_on_its_own_form(): void {
		$one                   = self::beta();
		$two                   = array( 'short' => 'Beta grand' ) + self::beta();
		$one['takes']['which'] = array( 'compact' );
		$two['takes']['which'] = array( 'grand' );
		$forms                 = array( 'compact' => ZJOB_Project_Orders::clean_form( $one ), 'grand' => ZJOB_Project_Orders::clean_form( $two ) );
		$line                  = self::lines( array( self::item( 'Beta grand lamp' ) ) )[0];
		$this->assertSame( 'On the form "Beta grand".', ZJOB_Order_Fill::place( 'compact', $line, $forms )['why'] );
		$this->assertSame( array( true, '' ), array( ZJOB_Order_Fill::place( 'grand', $line, $forms )['on'], ZJOB_Order_Fill::place( 'grand', $line, $forms )['check'] ) );
	}

	public function test_a_word_for_a_pair_inside_another_phrase_makes_none(): void {
		$form                   = self::lamps();
		$form['pair']['except'] = array( 'double check', 'double checked' );
		$rows                   = static function ( string $name ) use ( $form ): int {
			return count( ZJOB_Order_Fill::rows( ZJOB_Project_Orders::clean_form( $form ), self::lines( array( self::item( $name, '24 x 60' ) ) )[0], self::PROJECT ) );
		};
		$this->assertSame( array( 1, 2, 2 ), array( $rows( 'Alpha lamp, double-checked' ), $rows( 'Alpha double lamp, double checked' ), $rows( 'Alpha double lamp' ) ) );
	}

	public function test_a_turned_size_is_written_turned_everywhere(): void {
		$form                    = self::beta();
		$form['sizes']['turn_below'] = 48;
		$u                       = ZJOB_Order_Fill::rows( ZJOB_Project_Orders::clean_form( $form ), self::lines( array( self::item( 'Beta compact lamp', '40 x 20' ) ) )[0], self::PROJECT )[0];
		$this->assertSame( array( 'L', '20 x 40', 'estimate' ), array( $u['stock'], $u['space'], $u['src']['space'] ) );
	}

	public function test_a_form_may_hold_more_lines_than_the_usual_forty(): void {
		$GLOBALS['zdz_test_options'][ ZJOB_Project_Orders::OPT_FORMS ] = array( 'alpha' => self::lamps( array( 'max_units' => 48 ) ), 'beta' => self::beta() );
		$body = array( 'units' => array_fill( 0, 60, array( 'high' => '40', 'space' => '1 x 1' ) ) );
		$this->assertCount( 48, ZJOB_Project_Orders::clean_body( 'alpha', $body )['units'] );
		$this->assertCount( 40, ZJOB_Project_Orders::clean_body( 'beta', $body )['units'] );
		$this->assertStringContainsString( 'room for 48', ZJOB_Project_Orders::too_many( 'alpha', $body ) );
		$notes = static function ( $most ): int {
			$GLOBALS['zdz_test_options'][ ZJOB_Project_Orders::OPT_FORMS ] = array( 'alpha' => self::lamps( null === $most ? array() : array( 'max_notes' => $most ) ) );
			ZJOB_Project_Orders::flush_memo();
			return strlen( ZJOB_Project_Orders::clean_body( 'alpha', array( 'notes' => str_repeat( 'a', 900 ) ) )['notes'] );
		};
		$this->assertSame( array( 600, 300, 0, 600, 600 ), array_map( $notes, array( null, '300', 0, '', 9999 ) ), 'and shorter notes, or none' );
	}

	public function test_the_plain_list_takes_every_line_of_work(): void {
		$r = self::fill( 'materials', array( self::item( 'Shelf', '12 x 24' ), self::item( 'Alpha lamp' ) ) );
		$this->assertSame( array( 'Shelf', 'Alpha lamp' ), array_column( $r['units'], 'item' ) );
		$this->assertSame( array(), $r['left_out'] );
	}

	public function test_a_form_that_is_never_filled_says_so_and_one_that_says_nothing_takes_nothing(): void {
		$forms = array( 'x' => ZJOB_Project_Orders::clean_form( self::lamps( array( 'prefill' => false ) ) ), 'y' => ZJOB_Project_Orders::clean_form( array( 'label' => 'Y', 'unit_fields' => array( array( 'k' => 'item', 'label' => 'Item' ) ) ) ) );
		$lines = self::lines( array( self::item( 'Alpha lamp' ) ) );
		$this->assertStringContainsString( 'not filled from the estimate', ZJOB_Order_Fill::fill( 'x', $lines, $forms, self::PROJECT )['left_out'][0]['why'] );
		$r = ZJOB_Order_Fill::fill( 'y', $lines, $forms, self::PROJECT );
		$this->assertSame( array( array(), 'This form does not say which lines it takes.' ), array( $r['units'], $r['left_out'][0]['why'] ) );
	}

	public function test_what_does_not_fit_and_what_is_on_another_order(): void {
		$forms          = self::forms();
		$forms['alpha'] = ZJOB_Project_Orders::clean_form( self::lamps( array( 'max_units' => 2 ) ) );
		$lines          = self::lines( array( self::item( 'Alpha lamp one' ), self::item( 'Alpha lamp two' ), self::item( 'Alpha lamp three' ) ) );
		$other          = array( 'id' => 5, 'form' => 'materials', 'status' => 'ordered', 'body' => array( 'units' => array( array( 'k' => 'u1', 'line' => 1, 'sig' => $lines[1]['sig'] ), array( 'k' => 'u2', 'line' => 0, 'sig' => 'aaaaaaaaaa' ) ) ) );
		$r              = ZJOB_Order_Fill::fill( 'alpha', $lines, $forms, self::PROJECT, array( $other ) );
		$this->assertSame( array( 2, 1 ), array( count( $r['units'] ), $r['over'] ) );
		$this->assertSame( array( array( 'form' => 'Materials list', 'ordered' => true, 'lines' => 1 ) ), $r['also_on'], 'a row whose line is not in the estimate any more counts for nothing' );
	}

	public function test_a_row_is_followed_to_its_line_though_the_estimate_moved(): void {
		$lines = self::lines( array( self::item( 'Shelf' ), self::item( 'Alpha lamp', '12 x 24' ) ) );
		$row   = array( 'line' => 0, 'sig' => $lines[1]['sig'] );
		$this->assertSame( 1, ZJOB_Order_Fill::line_of( $row, $lines ), 'found by its words where a line was put in before it' );
		$twice = self::lines( array( self::item( 'Alpha lamp' ), self::item( 'Alpha lamp' ) ) );
		$this->assertSame( 1, ZJOB_Order_Fill::line_of( array( 'line' => 1, 'sig' => $twice[1]['sig'] ), $twice ), 'two that read the same are told apart by their place' );
		$this->assertSame( -1, ZJOB_Order_Fill::line_of( array( 'line' => 7, 'sig' => $twice[1]['sig'] ), $twice ), 'and without one, neither is picked' );
		$this->assertSame( -1, ZJOB_Order_Fill::line_of( array( 'line' => 0 ), $twice ) );
	}

	/* ── the tag ─────────────────────────────────────────────────────────── */

	public function test_the_tag_is_only_ever_a_name(): void {
		$tag = static function ( string $name, string $business = '', int $max = 30 ): string {
			return ZJOB_Order_Fill::tag_for( array( 'human_code' => 'PRJ-2026-0001', 'customer_name' => $name, 'customer_business' => $business ), $max );
		};
		$this->assertSame( 'Exampleton', $tag( 'Alex Exampleton' ) );
		$this->assertSame( 'Exampleton', $tag( 'Exampleton, Alex' ) );
		$this->assertSame( 'Exampleton', $tag( 'Alex & Sam Exampleton' ), 'a couple: the last one written' );
		$this->assertSame( 'Exampleton', $tag( 'Alex Exampleton 12 Sample St' ), 'it ends at an address' );
		$this->assertSame( 'Exampleton', $tag( 'Alex Exampleton (555) 555-0142 alex@example.com' ) );
		$this->assertSame( 'Exampleton', $tag( 'Mr. Alex Exampleton Jr' ) );
		$this->assertSame( 'Sampletown Dental', $tag( 'Alex Exampleton', 'Sampletown Dental' ) );
		$this->assertSame( 'Exampleton', $tag( 'Alex Exampleton', 'n/a' ) );
		$this->assertSame( 'Sampletown Homes', $tag( 'Alex Exampleton, Sampletown Homes' ), 'a business written in the name' );
		$this->assertSame( 'PRJ-2026-0001', $tag( '555-555-0142' ), 'no name left: the project' );
		$this->assertSame( 'Exampl', $tag( 'Alex Exampleton', '', 6 ) );
		$this->assertSame( "O'Example", $tag( "Pat O'Example" ) );
	}

	/* ── the settings of a form ──────────────────────────────────────────── */

	public function test_a_forms_settings_are_checked_part_by_part(): void {
		$f = ZJOB_Project_Orders::clean_form( array(
			'label' => 'X', 'email' => 'orders@example.com', 'email_file' => 'doc', 'max_units' => 999, 'prefill' => '0', 'takes' => 'everything',
			'pair'  => array( 'words' => array( 'pair' ), 'field' => 'side', 'values' => array( 'L' ) ), 'sizes' => array( 'unit' => 'yd', 'nearest' => 7, 'stock' => array( array( 'k' => 'S', 'w' => 0, 'h' => 2 ), 'x' ) ),
			'cost'  => 'much', 'unit_fields' => array( array( 'k' => 'a', 'label' => 'A', 'from' => 'the_moon', 'words' => array( 'V' => array( 'fine', '<b>', '...' ) ) ) ),
		) );
		$this->assertSame( array( 'orders@example.com', '', ZJOB_Project_Orders::MOST_ROWS, false, array(), null ), array( $f['email'], $f['email_file'], $f['max_units'], $f['prefill'], $f['takes'], $f['cost'] ) );
		$this->assertSame( array( '', array() ), array( $f['pair']['field'], $f['pair']['values'] ), 'two values or none' );
		$this->assertSame( array( '', 'decimal', 16, array() ), array( $f['sizes']['unit'], $f['sizes']['as'], $f['sizes']['nearest'], $f['sizes']['stock'] ) );
		$this->assertArrayNotHasKey( 'from', $f['unit_fields'][0] );
		$this->assertSame( '', ZJOB_Project_Orders::clean_form( array( 'label' => 'X', 'email' => 'a@example.com, b@example.com', 'unit_fields' => array( array( 'k' => 'a', 'label' => 'A' ) ) ) )['email'], 'one address' );
	}

	public function test_words_are_words_and_never_a_pattern(): void {
		$this->assertTrue( ZJOB_Order_Fill::says( 'A Snap-Lock lamp', array( 'snap lock' ) ) );
		$this->assertFalse( ZJOB_Order_Fill::says( 'aaaa', array( 'a+' ) ), 'a sign stands for itself' );
		$this->assertTrue( ZJOB_Order_Fill::says( 'Größe: groß', array( 'groß' ) ) );
		$this->assertFalse( ZJOB_Order_Fill::says( 'Größer', array( 'groß' ) ) );
		$this->assertSame( array( 'floor stand', 'lamp' ), ZJOB_Order_Fill::words( " Lamp , floor  stand,, lamp,\u{2026}" ) );
	}

	/* ── what the record keeps ───────────────────────────────────────────── */

	public function test_the_record_keeps_where_each_value_is_from_until_it_is_changed(): void {
		$GLOBALS['zdz_test_options'][ ZJOB_Project_Orders::OPT_FORMS ] = array( 'alpha' => self::lamps() );
		$rows = self::fill( 'alpha', array( self::item( 'White Alpha lamp', '10 x 40' ) ) )['units'];
		$rows[0]['color'] = '';
		$b    = ZJOB_Project_Orders::clean_body( 'alpha', array( 'units' => $rows, 'date' => '2026-02-30' ) );
		$this->assertArrayNotHasKey( 'color', $b['units'][0]['src'], 'a value that is gone has no source' );
		$this->assertSame( 'estimate', $b['units'][0]['src']['high'] );
		$this->assertSame( array( 0, $rows[0]['sig'], '' ), array( $b['units'][0]['line'], $b['units'][0]['sig'], $b['date'] ), 'no such day' );
		$old = ZJOB_Project_Orders::clean_body( 'alpha', array( 'units' => array( array( 'k' => 'u1', 'src' => 'estimate', 'high' => '40', 'line' => 1 ) ) ) );
		$this->assertSame( array( 'high' => 'estimate' ), $old['units'][0]['src'], 'an order made earlier said it once for the row' );
		$this->assertTrue( ZJOB_Project_Orders::same( 'alpha', array( 'units' => $rows ), array( 'units' => array_map( static function ( $r ) {
			unset( $r['src'], $r['line'], $r['sig'] );
			return $r;
		}, $rows ) ) ), 'where a value is from is no fact of the order' );
	}

	public function test_the_admins_boxes_make_the_same_form(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-order-forms-admin.php';
		$in = array(
			'label' => 'Alpha lamps', 'short' => 'Alpha', 'supplier' => 'alpha', 'prefill' => '1', 'unnamed' => 'check',
			'takes_words' => 'lamp, lamps', 'takes_named' => 'alpha, brightline', 'takes_others' => 'beta', 'takes_not' => "repair, service, re-wire = A repair, not a new lamp.\n",
			'takes_not_unnamed' => 'garden = A garden lamp.', 'pair_except' => 'double check', 'pair_words' => 'pair, double', 'pair_field' => 'side', 'pair_values' => 'L, R', 'sizes_unit' => 'in', 'sizes_as' => 'fraction', 'sizes_nearest' => '16', 'sizes_turn_below' => '48', 'sizes_stock' => "S = 12 x 24\nnonsense",
			'unit_fields' => array(
				array( 'k' => 'color', 'label' => 'Color', 'type' => 'choice', 'options' => "W = White\nK = Black", 'from' => 'words', 'words' => "W = white, snow\nK = black", 'not_beside' => 'shade' ),
				array( 'k' => '', 'label' => 'Taken away' ),
			),
		);
		$f  = ZJOB_Project_Orders::clean_form( ZJOB_Order_Forms_Admin::from_boxes( $in, array( 'paper' => 'kept', 'own' => 1 ) ) );
		$w  = self::lamps();
		$w['takes']['not'][]  = array( 'words' => array( 'garden' ), 'why' => 'A garden lamp.', 'unnamed' => true );
		$w['pair']['except'] = array( 'double check' );
		$w  = ZJOB_Project_Orders::clean_form( $w );
		$this->assertSame( $w['takes'], $f['takes'] );
		$this->assertSame( $w['pair'], $f['pair'] );
		$this->assertSame( array( array( 'k' => 'S', 'w' => 12.0, 'h' => 24.0 ) ), $f['sizes']['stock'] );
		$this->assertSame( array( array( 'W', 'White' ), array( 'K', 'Black' ) ), $f['unit_fields'][0]['options'] );
		$this->assertSame( array( 'W' => array( 'white', 'snow' ), 'K' => array( 'black' ) ), $f['unit_fields'][0]['words'] );
		$this->assertCount( 1, $f['unit_fields'] );
		$raw = ZJOB_Order_Forms_Admin::from_boxes( $in, array( 'paper' => 'kept', 'own' => 1 ) );
		$this->assertSame( array( 'kept', 1 ), array( $raw['paper'], $raw['own'] ), 'what the page has no box for stays' );
		$this->assertSame( "W = white, snow\nK = black", ZJOB_Order_Forms_Admin::pairs_text( $f['unit_fields'][0]['words'] ) );
	}
}
