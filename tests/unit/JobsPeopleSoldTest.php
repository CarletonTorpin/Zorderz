<?php
/**
 * Decisions of an opened Project that need no database:
 *
 *   - an amount is taken out of a line's words, and a size, a count or a model number is not;
 *   - the sizes a text holds, in feet, inches or millimetres;
 *   - a line keeps its size, its count and its unit, and carries money only when it was asked for;
 *   - Territories' answer names real people only, splits the work into at most two parts, and a rule being tried out names nobody;
 *   - a team needs a name and somebody on it; a pack writes teams, what being on one opens, and who a photo's notes are for;
 *   - the words of an email after the yes: places are filled, what is missing leaves no hole, a place nobody knows is refused.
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

$zjob_ps_apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
foreach ( array( 'jobs', 'project-resolver', 'project-orders', 'my-next', 'project-people', 'parcels', 'sign-homes', 'ask-finished', 'project-parts', 'pack' ) as $zjob_ps_file ) {
	require_once $zjob_ps_apps . 'jobs/includes/class-zjob-' . $zjob_ps_file . '.php';
}
require_once $zjob_ps_apps . 'jobs/includes/parts/class-zjob-part-sold.php';
require_once $zjob_ps_apps . 'jobs/includes/class-zjob-people-admin.php';
require_once $zjob_ps_apps . 'estimate/includes/class-zest-reach-words.php';
require_once $zjob_ps_apps . 'estimate/includes/class-zest-reach-sold.php';

final class JobsPeopleSoldTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZJOB_Part_Teams::flush_memo();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZJOB_Part_Teams::flush_memo();
	}

	/* ── what was sold ─────────────────────────────────────────────────────── */

	/** @dataProvider words */
	public function test_amounts_leave_a_line_and_its_measures_stay( string $in, string $want ): void {
		$this->assertSame( $want, ZJOB_Part_Sold::plain( $in ) );
	}

	public static function words(): array {
		return array(
			'a marked amount'              => array( 'Widget $111.00', 'Widget' ),
			'a unit price in words'        => array( 'Widget, 4 at 111 each', 'Widget, 4' ),
			'a unit price with its mark'   => array( 'Kitchen, 12 x 24, USD 111.00 each', 'Kitchen, 12 x 24' ),
			'an amount with thousands'     => array( 'Install 1,111.00', 'Install' ),
			'a price after its word'       => array( 'Price per piece - 111', '' ),
			'an amount in brackets'        => array( 'Widget (111.00)', 'Widget' ),
			'a size'                       => array( '12 x 24', '12 x 24' ),
			'a size with decimals'         => array( '12.50" wide, 24.25" tall', '12.50" wide, 24.25" tall' ),
			'metric sizes'                 => array( '300.50 mm x 600.25 mm', '300.50 mm x 600.25 mm' ),
			'a model number'               => array( 'Model 4400, white', 'Model 4400, white' ),
			'a count'                      => array( '3 pieces, 12 ft', '3 pieces, 12 ft' ),
			'lines are kept'               => array( "Bedroom\nWhite", "Bedroom\nWhite" ),
			'nothing'                      => array( '', '' ),
		);
	}

	/** @dataProvider sizes */
	public function test_the_sizes_a_text_holds( string $in, string $want ): void {
		$this->assertSame( $want, ZJOB_Part_Sold::sizes_in( $in ) );
	}

	public static function sizes(): array {
		return array(
			'plain'                    => array( 'Kitchen 12 x 24', '12 x 24' ),
			'fractions and marks'      => array( '12 1/2" x 24"', '12 1/2" x 24"' ),
			'three sides'              => array( 'Box 10 x 20 x 30 cm', '10 x 20 x 30 cm' ),
			'metric, joined'           => array( '300x600 mm', '300x600 mm' ),
			'each once'                => array( "12 x 24\n12 x 24\n10 x 40", '12 x 24, 10 x 40' ),
			'a decimal comma'          => array( '30,5 x 60,5 cm', '30,5 x 60,5 cm' ),
			'no size'                  => array( 'Model 4400, 3 pieces', '' ),
			'a day is none'            => array( 'Oct 12 at 3', '' ),
		);
	}

	public function test_a_line_has_money_only_when_asked(): void {
		$row = array( 'items_json' => json_encode( array(
			array( 'description' => 'Widget', 'sub_description' => 'Kitchen 12 x 24', 'quantity' => 2, 'unit_price' => 111, 'dimensions' => '13 x 25' ),
			array( 'description' => 'Rope', 'quantity' => 2.5, 'unit' => 'm', 'unit_price' => 4 ),
			array( 'description' => '  ' ),
			'x',
		) ) );
		$with = ZJOB_Part_Sold::lines_of( $row, true );
		$this->assertCount( 2, $with, 'a line that holds nothing is none' );
		$this->assertSame( array( 'Widget', 'Kitchen 12 x 24', '13 x 25', 2, 111.0, 222.0 ), array( $with[0]['name'], $with[0]['detail'], $with[0]['size'], $with[0]['qty'], $with[0]['rate'], $with[0]['total'] ), 'the size the estimate keeps comes before the one in its words' );
		$this->assertSame( array( 2.5, 'm', 10.0 ), array( $with[1]['qty'], $with[1]['unit'], $with[1]['total'] ) );
		$without = ZJOB_Part_Sold::lines_of( $row, false );
		$this->assertSame( array( null, null, null, null ), array_merge( array_column( $without, 'rate' ), array_column( $without, 'total' ) ) );
		$this->assertSame( array(), ZJOB_Part_Sold::lines_of( array( 'items_json' => 'not json' ), true ) );
	}

	/* ── Territories' answer ───────────────────────────────────────────────── */

	public function test_the_answer_as_the_people_block_uses_it(): void {
		$GLOBALS['zdz_test_users'] = array();
		$this->assertNull( ZJOB_Installer_Suggest::shape( array() ) );
		$this->assertNull( ZJOB_Installer_Suggest::part_for( null, 'installer' ) );
		$one = array( 'user_id' => 5, 'why' => 'Near', 'others' => array( 6 ), 'decision_id' => 3 );
		$this->assertSame( array( 'user_id' => 5, 'why' => 'Near', 'others' => array( 6 ), 'labels' => array() ), ZJOB_Installer_Suggest::part_for( $one, 'installer' ) );
		$this->assertNull( ZJOB_Installer_Suggest::part_for( $one, 'installer2' ), 'work for one person has no second part' );
		$this->assertNull( ZJOB_Installer_Suggest::part_for( $one, 'seller' ), 'and says nothing of any other step' );
		$two = $one + array( 'parts' => array( array( 'user_id' => 5 ), array( 'user_id' => 6 ) ) );
		$this->assertSame( 6, ZJOB_Installer_Suggest::part_for( $two, 'installer2' )['user_id'] );
	}

	public function test_the_postal_code_of_an_address(): void {
		$this->assertSame( '10001', ZJOB_Installer_Suggest::zip( '12345 Sample St, Springfield, NY 10001-1234' ) );
		$this->assertSame( '', ZJOB_Installer_Suggest::zip( '12 Sample St, Springfield' ) );
	}

	/* ── teams ─────────────────────────────────────────────────────────────── */

	public function test_a_team_needs_a_name_and_somebody(): void {
		$bad = array();
		$got = ZJOB_Part_Teams::clean( array(
			array( 'label' => 'Window work', 'people' => array( '5', 'ab', 5, -1 ), 'can' => 'install.shades<b>' ),
			array( 'label' => '', 'people' => array( 5 ) ),
			array( 'label' => 'Nobody' ),
			array( 'label' => 'window_work', 'codes' => array( 'CD' ) ),
			'x',
		), $bad );
		$this->assertSame( array( array( 'key' => 'window_work', 'label' => 'Window work', 'people' => array( 5 ), 'codes' => array( 'AB' ), 'can' => 'install.shadesb' ) ), $got );
		$this->assertSame( array( 1, 2, 3, 4 ), array_keys( $bad ) );
		$this->assertSame( array(), ZJOB_Part_Teams::clean( 'x' ) );
		$this->assertCount( ZJOB_Part_Teams::MAX, ZJOB_Part_Teams::clean( array_map( static function ( $i ) { return array( 'label' => 'Team ' . $i, 'people' => array( $i ) ); }, range( 1, 30 ) ) ) );
	}

	public function test_a_business_that_sets_nothing_has_no_team_and_opens_nothing(): void {
		$this->assertSame( array(), ZJOB_Part_Teams::all() );
		$this->assertFalse( ZJOB_Part_Teams::sees_on() );
		$this->assertSame( array(), ZJOB_Part_Teams::seen_ids( 5 ) );
		$this->assertNull( ZJOB_Part_Teams::only( 5, 'mine' ), 'the usual views are left alone' );
		$this->assertSame( array(), ZJOB_Part_Teams::only( 5, 'team-anything' ), 'a team that is none narrows the list to nothing' );
		$this->assertSame( 'people', ZJOB_Part_Marks::seen_by() );
	}

	public function test_a_pack_writes_teams_and_what_they_mean(): void {
		$files = array(
			'org'   => array( 'project_teams' => array( array( 'label' => 'Crew one', 'people' => array( 'AB', 'CD' ) ), array( 'label' => 'Nobody' ) ) ),
			'rules' => array( 'jobs' => array( 'teams_see_projects' => true, 'photo_notes_for' => 'open' ) ),
		);
		$p = ZJOB_Pack::plan( $files );
		$this->assertSame( array( 'org.project_teams.2' ), array_column( $p['refused'], 'path' ) );
		$this->assertSame( array( 'AB', 'CD' ), $p['write'][ ZJOB_Part_Teams::OPTION ][0]['codes'] );
		$this->assertSame( array( 1, 'open' ), array( $p['write'][ ZJOB_Part_Teams::SEE_OPTION ], $p['write'][ ZJOB_Part_Marks::FOR_OPTION ] ) );
		$p = ZJOB_Pack::plan( array( 'rules' => array( 'jobs' => array( 'teams_see_projects' => 'yes', 'photo_notes_for' => 'all' ) ) ) );
		$this->assertSame( array( 'rules.jobs.teams_see_projects', 'rules.jobs.photo_notes_for' ), array_column( $p['refused'], 'path' ) );
		$this->assertNotEmpty( ZJOB_Pack::preview( $files ) );
	}

	public function test_the_settings_form_keeps_what_is_right_and_names_the_rest(): void {
		$row = array( 'key' => 'crew', 'label' => 'Crew', 'people' => array( '5', '6' ), 'codes' => 'ab, cd', 'can' => '' );
		$bad = ZJOB_People_Admin::save( array( $row, array( 'label' => '', 'codes' => '' ), array( 'label' => 'Nobody', 'codes' => '' ), array( 'label' => 'Old', 'remove' => '1', 'people' => array( '5' ) ) ), true, 'open' );
		$this->assertSame( array( 'Nobody' ), array_keys( $bad ), 'an empty row is no team, and one taken off is gone without a word' );
		$this->assertSame( array( array( 'key' => 'crew', 'label' => 'Crew', 'people' => array( 5, 6 ), 'codes' => array( 'AB', 'CD' ), 'can' => '' ) ), ZJOB_Part_Teams::all() );
		$this->assertTrue( ZJOB_Part_Teams::sees_on() );
		$this->assertSame( 'open', ZJOB_Part_Marks::seen_by() );
		ZJOB_People_Admin::save( array(), false, 'nonsense' );
		$this->assertSame( array( array(), false, 'people' ), array( ZJOB_Part_Teams::all(), ZJOB_Part_Teams::sees_on(), ZJOB_Part_Marks::seen_by() ) );
	}

	/* ── the email after the yes ───────────────────────────────────────────── */

	public function test_a_draft_after_the_yes(): void {
		$facts = array( 'first_name' => 'Casey', 'number' => '#1001', 'sender' => 'Alex' );
		foreach ( ZEST_Reach_Sold::KINDS as $kind ) {
			$d = ZEST_Reach_Sold::draft( $kind, $facts );
			$this->assertStringContainsString( '1001', $d['subject'] );
			$this->assertStringStartsWith( 'Hi Casey,', $d['body'] );
			$this->assertStringContainsString( 'Alex', $d['body'] );
			$this->assertDoesNotMatchRegularExpression( '/[{}]|##|\x{2014}/u', $d['subject'] . $d['body'] );
		}
		$this->assertNull( ZEST_Reach_Sold::draft( 'nonsense', $facts ) );
		$bare = ZEST_Reach_Sold::draft( 'visit', array() );
		$this->assertStringStartsWith( 'Hi,', $bare['body'], 'a name nobody knows leaves no hole' );
		$this->assertDoesNotMatchRegularExpression( '/#|\(\s*\)|\n{3,}/', $bare['subject'] . $bare['body'] );
	}

	public function test_a_business_writes_its_own(): void {
		$this->assertSame( array( 'visit' => array( 'body' => 'Hello {first_name}' ) ), ZEST_Reach_Sold::clean( array( 'visit' => array( 'label' => '', 'body' => " Hello {first_name}\r\n" ) ) ) );
		foreach ( array( 'x', array( 'other' => array() ), array( 'visit' => 'x' ), array( 'visit' => array( 'to' => 'x' ) ), array( 'visit' => array( 'body' => '{amount}' ) ), array( 'visit' => array( 'subject' => "a\nb" ) ), array( 'visit' => array( 'label' => str_repeat( 'x', 61 ) ) ) ) as $wrong ) {
			$this->assertNull( ZEST_Reach_Sold::clean( $wrong ) );
		}
		$GLOBALS['zdz_test_options'][ ZEST_Reach_Sold::OPTION ] = array( 'visit' => array( 'label' => 'Pick a day' ) );
		$this->assertSame( array( 'Pick a day', ZEST_Reach_Sold::core()['visit']['body'] ), array( ZEST_Reach_Sold::words()['visit']['label'], ZEST_Reach_Sold::words()['visit']['body'] ), 'what it leaves out is said in the usual words' );
		$core = ZEST_Reach_Sold::core();
		$this->assertSame( array( 'order' => array( 'label' => 'In stock' ) ), ZEST_Reach_Sold::sanitize( array( 'visit' => $core['visit'], 'order' => array( 'label' => 'In stock', 'subject' => '', 'body' => $core['order']['body'] ) ) ), 'the usual words are not kept as the business\'s own' );
	}
}
