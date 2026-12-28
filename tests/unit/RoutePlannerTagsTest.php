<?php
/**
 * What a survey drive listens for (ZRP_Vocab, zrp-names.php): the business's own tags out of an Identity Pack and out of the
 * box on the Route Planner's page, each with all its marks and choices, and what is refused by name.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( $s ) : ''; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/route-planner/app.php';

final class RoutePlannerTagsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private const PACK = array(
		'corner_lots'    => array( 'label' => 'Corner lots', 'product' => 'shelf_building', 'product_label' => 'Shelf building', 'phrases' => array( 'Corner lot', 'on the corner', 'corner lot' ), 'marks' => array( 'hard to see' ) ),
		'porches'        => array( 'label' => 'Porches (open or closed?)', 'phrases' => array( 'porch' ), 'marks' => array( 'ask' ), 'choices' => array( 'open_porches', 'closed_porches' ) ),
		'open_porches'   => array( 'phrases' => array( 'open porch' ) ),
		'closed_porches' => array( 'label' => 'Closed porches', 'phrases' => array( 'closed porch' ), 'marks' => array( 'code' ) ),
		'hoa_gated'      => array( 'phrases' => array( 'keypad gate' ) ),
	);

	public function test_a_pack_brings_the_tags_with_all_their_marks(): void {
		$rows = array_column( ZRP_Pack::entries(), null, 'path' );
		$this->assertSame( 'catalog', $rows['survey_tags']['file'] );
		$plan = call_user_func( $rows['survey_tags']['plan'], self::PACK );
		$this->assertSame( array(), $plan['refused'] );
		$GLOBALS['zdz_test_options'][ $plan['writes'][0]['option'] ] = $plan['writes'][0]['value'];
		$v = ZRP_Vocab::vocabulary();
		$this->assertSame( array( 'label' => 'Corner lots', 'product' => 'shelf_building', 'product_label' => 'Shelf building', 'phrases' => array( 'corner lot', 'on the corner' ), 'flags' => array( 'hard_to_see' ), 'choices' => array() ), $v['corner_lots'] );
		$this->assertSame( array( array( 'ask' ), array( 'open_porches', 'closed_porches' ) ), array( $v['porches']['flags'], $v['porches']['choices'] ) );
		$this->assertSame( array( 'Open porches', array( 'code' ) ), array( $v['open_porches']['label'], $v['closed_porches']['flags'] ) );
		$this->assertContains( 'keypad gate', $v['hoa_gated']['phrases'] );
		$this->assertSame( 'HOA / gated community', $v['hoa_gated']['label'], 'a tag of Core only hears more' );
		$this->assertSame( array( 'open_porches', 'corner_lots' ), ZRP_Vocab::parse( 'open porches, and a corner lot' )['tags'], 'the longer words win' );
	}

	public function test_what_a_pack_may_not_say(): void {
		$refused = array_column( ZRP_Pack::plan_tags( array(
			'Corner Lots' => array( 'phrases' => array( 'corner' ) ),
			'empty'       => array( 'label' => 'Empty' ),
			'odd'         => array( 'phrases' => array( 'odd' ), 'marks' => array( 'shiny' ), 'color' => 'red' ),
			'which'       => array( 'phrases' => array( 'which' ), 'marks' => array( 'ask' ), 'choices' => array( 'nowhere' ) ),
			'cafe'        => array( 'phrases' => array( "caf\u{e9}" ) ),
			'hoa_gated'   => array( 'phrases' => array( 'barrier' ), 'product' => 'shelf_building' ),
		) )['refused'], 'path' );
		sort( $refused );
		$this->assertSame( array( 'survey_tags.Corner Lots', 'survey_tags.cafe.phrases', 'survey_tags.empty', 'survey_tags.hoa_gated.product', 'survey_tags.odd.color', 'survey_tags.odd.marks', 'survey_tags.which.choices' ), $refused );
		$this->assertCount( 1, ZRP_Pack::plan_tags( 'corner lots' )['refused'] );
	}

	private static function box( string $text ): void {
		$GLOBALS['zdz_test_options']['zrp_settings'] = array( 'vocab_extra' => $text );
	}

	public function test_the_box_takes_the_marks_and_the_choices_as_well(): void {
		self::box( "corner_lots | Corner lots | shelf_building | Shelf building | corner lot, on the corner\nporches | Porches | | | porch | Hard to see, ask | corner_lots, no_solicit_signs" );
		$v = ZRP_Vocab::vocabulary();
		$this->assertSame( array( array(), array() ), array( $v['corner_lots']['flags'], $v['corner_lots']['choices'] ), 'a line without them is as before' );
		$this->assertSame( array( array( 'hard_to_see', 'ask' ), array( 'corner_lots', 'no_solicit_signs' ) ), array( $v['porches']['flags'], $v['porches']['choices'] ) );
		$this->assertSame( array(), ZRP_Vocab::not_read( zrp_get_settings()['vocab_extra'] ) );
	}

	public function test_the_box_marks_a_tag_of_the_pack_and_leaves_cores_alone(): void {
		$GLOBALS['zdz_test_options']['zrp_vocabulary'] = array( 'porches' => array( 'Porches', '', '', array( 'porch' ), array( 'hard_to_see' ), array() ) );
		self::box( "porches | | | | veranda\nhoa_gated | | | | barrier | hard to see" );
		$v = ZRP_Vocab::vocabulary();
		$this->assertSame( array( array( 'porch', 'veranda' ), array( 'hard_to_see' ) ), array( $v['porches']['phrases'], $v['porches']['flags'] ), 'a line that says no mark takes none away' );
		$this->assertSame( array( 'code' ), $v['hoa_gated']['flags'] );
		self::box( 'porches | | | | | code' );
		$this->assertSame( array( 'code' ), ZRP_Vocab::vocabulary()['porches']['flags'] );
	}

	public function test_a_line_that_was_not_taken_is_named(): void {
		$text = "# a remark\n\nx | X | | | xylophone\nporches | Porches | | |\ncorner | Corner | | | corner | shiny\nwhich | Which | | | which | ask | nowhere\nhoa_gated | | | | barrier";
		self::box( $text );
		$said = ZRP_Vocab::not_read( $text );
		$this->assertCount( 4, $said );
		foreach ( array( 'Line 3 adds nothing', 'Line 4 adds nothing', 'Line 5 has a mark', 'Line 6 is marked "ask"' ) as $i => $begins ) {
			$this->assertStringStartsWith( $begins, $said[ $i ] );
		}
	}
}
