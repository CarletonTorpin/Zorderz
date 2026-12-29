<?php
/**
 * Route Planner: where a yard sign may stand, town by town.
 *
 *   - A corner is offered only where a reading, or a person, says such a sign may stand or no rule against one was found:
 *     with its section and official page, no permit, nothing in dispute. Not read and not clear are never allowed.
 *   - A customer's home is offered unless the place's rules say no.
 *   - Whether the reading names a permit, or found no rule about THIS, is judged from its own words, clause by clause.
 *   - Days and sizes only ever make it stricter; no words say that anything is legal.
 *   - The Ai reads nothing until an administrator turns it on, and is told nothing about the business.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';

final class RoutePlannerSignRulesTest extends TestCase {

	const OWNER = ZDZ_Test_RpSigns::OWNER;
	const ANN   = ZDZ_Test_RpSigns::ANN;
	const CODE  = 'https://library.municode.com/exampleton/codes/code_of_ordinances';
	const NEWS  = 'https://www.exampleton-news.example/signs';

	const TEXT = 'Section 12.401 says temporary signs may stand in the parkway up to 14 days, no larger than 4 square feet. Section 12.410 says off-site signs on residential lots are allowed with consent, up to 6 square feet.';

	protected function setUp(): void {
		ZDZ_Test_RpSigns::needs( $this, 'ZRP_Rules', 'ZRP_Sign_Rules' );
		ZDZ_Test_RpSigns::open();
	}
	protected function tearDown(): void {
		if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof ZDZ_Test_Rpl_DB ) {
			ZDZ_Test_RpSigns::close();
		}
	}

	/** A reading's table, checked and saved for Exampleton: the rule as the app applies it. */
	private function read( array $corner, array $home = array(), $text = self::TEXT, array $urls = array( self::CODE, self::NEWS ), $searched = array( 'Chapter 12 Signs', 'Chapter 6 Streets' ) ): array {
		$cites = array_map( function ( $u ) { return array( 'url' => $u, 'title' => 'Code' ); }, $urls );
		$a     = ZRP_Sign_Rules::check( array( 'corner' => $corner, 'home' => $home, 'searched' => $searched, 'amended' => false ), $text, $cites, 'EX' );
		if ( ! ZRP_Sign_Rules::row( 'EX' ) ) {
			$GLOBALS['wpdb']->elsewhere( "INSERT INTO wp_zrp_sign_rules (jur, status) VALUES ('EX', 'done')" );
		}
		ZRP_Sign_Rules::save_reading( 'EX', $a );
		return ZRP_Sign_Rules::effective( 'EX' );
	}

	private function ok( array $more = array() ): array { return $more + array( 'verdict' => 'allowed', 'days' => 14, 'sq_ft' => 4, 'section' => 'Section 12.401', 'source' => 1, 'quote' => 'may stand in the parkway', 'conflict' => false ); }
	private function home( array $more = array() ): array { return $more + array( 'verdict' => 'allowed', 'days' => 0, 'sq_ft' => 6, 'section' => 'Section 12.410', 'source' => 1, 'quote' => '', 'conflict' => false ); }

	/* ── what a reading may open ───────────────────────────────────────────────── */

	public function test_an_answer_with_its_section_and_official_page_opens_a_corner(): void {
		$e = $this->read( $this->ok(), $this->home() );
		$this->assertSame( array( 'allowed', true, 14, 4.0, true ), array( $e['corner'], $e['corner_ok'], $e['corner_days'], $e['corner_sq_ft'], $e['corner_days_stated'] ) );
		$this->assertSame( array( 'allowed', true, 14, 6.0 ), array( $e['home'], $e['home_ok'], $e['home_days'], $e['home_sq_ft'] ) );
		$this->assertStringContainsString( 'let a small sign stand on a public corner, up to 14 days, up to 4 sq ft · read by Ai', $e['line'] );
		$this->assertStringContainsString( 'Section 12.401', $e['line'] );
		$this->assertStringContainsString( 'may stand in the parkway', $e['quote'] );
		$this->assertStringNotContainsStringIgnoringCase( 'legal', $e['line'] . $e['home_line'] );
	}

	public function test_an_answer_that_would_permit_without_both_is_not_clear(): void {
		foreach ( array( 'no section' => array( 'section' => '' ), 'a section that is not in the text' => array( 'section' => 'Section 12.4015' ), 'a newspaper' => array( 'source' => 2 ), 'two pages disagree' => array( 'conflict' => true ), 'no page' => array( 'source' => 0 ), 'a page that was not returned' => array( 'source' => 9 ) ) as $what => $x ) {
			$e = $this->read( $this->ok( $x ) );
			$this->assertSame( array( 'unclear', false ), array( $e['corner'], $e['corner_ok'] ), $what );
			$this->assertNotSame( '', $e['why'], $what );
			$this->assertTrue( $e['home_ok'], 'a home stays its owner\'s to say' );
		}
	}

	public function test_a_home_is_closed_by_a_no_even_without_a_source(): void {
		$e = $this->read( $this->ok(), $this->home( array( 'verdict' => 'not_allowed', 'section' => '', 'source' => 0 ) ) );
		$this->assertSame( array( 'not_allowed', false, true ), array( $e['home'], $e['home_ok'], $e['corner_ok'] ) );
		$this->assertStringContainsString( 'let none stand there (Given without a section or a link to an official page. Applied, as the stricter rule)', $e['home_line'] );
		$e = $this->read( $this->ok( array( 'verdict' => 'not_allowed', 'section' => '', 'source' => 0 ) ) );
		$this->assertSame( array( 'unclear', false ), array( $e['corner'], $e['corner_ok'] ), 'a corner is not offered either way, and is said as not clear' );
		$e = $this->read( $this->ok( array( 'verdict' => 'not_allowed' ) ) );
		$this->assertSame( 'not_allowed', $e['corner'] );
	}

	public function test_no_rule_found_needs_the_chapters_an_official_page_and_a_sentence_about_this(): void {
		$none = array( 'verdict' => 'no_ban_found', 'days' => 0, 'sq_ft' => 0, 'section' => '', 'source' => 0, 'conflict' => false );
		$said = 'I searched chapters 6 and 12. No ordinance regulating temporary signs in the public right-of-way was found.';
		$this->assertTrue( $this->read( $none, array(), $said )['corner_ok'] );
		$this->assertFalse( $this->read( $none, array(), $said, array( self::NEWS ) )['corner_ok'], 'no official page' );
		$this->assertFalse( $this->read( $none, array(), $said, array( self::CODE ), array( 'Chapter 12' ) )['corner_ok'], 'one chapter' );
		$e = $this->read( $none, array(), 'No rule on fines for signs removed from the parkway was found.' );
		$this->assertSame( array( 'unclear', false ), array( $e['corner'], $e['corner_ok'] ) );
		$this->assertStringContainsString( 'never about signs in the right-of-way', $e['why'] );
	}

	public function test_a_permit_closes_a_corner_whoever_noticed_it(): void {
		$e = $this->read( $this->ok( array( 'permit' => true ) ) );
		$this->assertSame( array( true, false ), array( $e['permit'], $e['corner_ok'] ) );
		$this->assertStringContainsString( 'needs a permit', $e['line'] );
		$e = $this->read( $this->ok(), array(), 'Section 12.401 requires an encroachment permit for any sign placed in the parkway.' );
		$this->assertSame( array( true, false, 'The reading names a permit for such signs.' ), array( $e['permit'], $e['corner_ok'], $e['ai']['corner']['permit_why'] ), 'the table missed it; the text did not' );
	}

	/** @dataProvider permits */
	public function test_the_words_that_mean_a_permit( $needs, $text ): void { $this->assertSame( $needs, ZRP_Sign_Rules::says_permit( $text ) ); }

	public function permits(): array {
		return array(
			array( true, 'A sign permit is required for signs in the right-of-way.' ),
			array( true, 'Signs may stand in a median only under a temporary encroachment permit.' ),
			array( true, 'Signs may stand in the parkway without a permit for up to 3 days, after which an encroachment permit is required.' ),
			array( true, 'No permit is needed for open-house signs, but any other sign in the right-of-way requires an encroachment permit.' ),
			array( true, 'No sign may be placed in the parkway without a permit.' ),
			array( true, 'Signs may not be placed in the public right-of-way without a permit from the town engineer.' ),
			array( true, 'Temporary signs may be placed in the parkway if a permit is obtained.' ),
			array( true, 'Signs are prohibited in the parkway unless a permit is obtained.' ),
			array( true, 'In the parkway, a permit is required for any sign.' ),
			array( true, 'Signs in the parkway are allowed for 3 days; such signs require a permit.' ),
			array( true, 'Temporary signs require an encroachment permit.' ),
			array( true, 'A permit is required for signs in the parkway of residential streets.' ),
			array( true, 'Signs on a road verge require a licence from the council.' ),
			array( false, 'No permit is required for a temporary sign in the parkway.' ),
			array( false, 'Temporary signs in the parkway do not require a permit.' ),
			array( false, 'Yard signs may be placed in the parkway without a permit.' ),
			array( false, 'No encroachment permit is required for signs in the parkway.' ),
			array( false, 'Building permits are required for patios.' ),
			array( false, 'Permanent business signs on private property require a sign permit from the planning office.' ),
			array( false, 'Banners and other signs over 6 square feet require a building permit.' ),
			array( false, 'Signs on corner lots of private property require a sign permit.' ),
			array( false, 'Signs on residential property near a street corner require a permit.' ),
			array( false, 'Temporary signs may be placed in the parkway; permanent signs require a sign permit.' ),
			array( false, 'Signs at the corner of a building require a sign permit.' ),
			array( false, '' ),
		);
	}

	/** @dataProvider nones */
	public function test_the_words_that_mean_no_rule_about_this( $k, $says, $text ): void { $this->assertSame( $says, ZRP_Sign_Rules::says_none_about( $text, $k ) ); }

	public function nones(): array {
		return array(
			array( 'corner', true, 'I could not find any rule on yard signs at street corners.' ),
			array( 'corner', true, 'No rule was found on yard signs at street corners in residential neighborhoods.' ),
			array( 'corner', true, 'No rule was found on signs in the right-of-way or on private residential lots.' ),
			array( 'corner', false, 'No rule was found for signs on corner lots of private property.' ),
			array( 'corner', false, 'No rule was found on signs that encroach into a private front yard.' ),
			array( 'corner', false, 'No rule on fines for signs removed from corners was found.' ),
			array( 'corner', false, 'Signs may stand in the parkway.' ),
			array( 'home', true, 'No rule was found on signs in residential front yards.' ),
			array( 'home', false, 'No rule was found on yard signs in the parkway.' ),
		);
	}

	public function test_a_long_reading_with_no_full_stop_is_read_quickly(): void {
		$long = str_repeat( 'signs may not stand in the parkway ', 6000 );
		$t    = microtime( true );
		ZRP_Sign_Rules::says_permit( $long );
		ZRP_Sign_Rules::says_none_about( $long, 'corner' );
		$this->assertLessThan( 2.0, microtime( true ) - $t );
	}

	/* ── what the app obeys ────────────────────────────────────────────────────── */

	public function test_a_place_not_read_not_named_or_failed_offers_no_corner(): void {
		$e = ZRP_Sign_Rules::effective( 'ex' );
		$this->assertSame( array( 'not_read', false, true, false, 28, 14 ), array( $e['corner'], $e['corner_ok'], $e['home_ok'], $e['wait'], $e['corner_days'], $e['home_days'] ) );
		$this->assertSame( 'Exampleton: sign rules not read yet.', $e['line'] );
		foreach ( array( '', 'QQ' ) as $code ) {
			$e = ZRP_Sign_Rules::effective( $code );
			$this->assertSame( array( false, false, 'unknown' ), array( $e['corner_ok'], $e['home_ok'], $e['why'] ) );
			$this->assertNotSame( '', $e['line'] );
		}
		$GLOBALS['wpdb']->elsewhere( "INSERT INTO wp_zrp_sign_rules (jur, status, error) VALUES ('EX', 'failed', 'It broke.')" );
		$e = ZRP_Sign_Rules::effective( 'EX' );
		$this->assertSame( array( 'failed', false ), array( $e['status'], $e['corner_ok'] ) );
		$this->assertStringContainsString( 'It broke.', $e['line'] );
	}

	public function test_the_business_s_own_days_hold_when_a_place_allows_more(): void {
		$e = $this->read( $this->ok( array( 'days' => 90 ) ), $this->home( array( 'days' => 7 ) ) );
		$this->assertSame( array( 28, 7 ), array( $e['corner_days'], $e['home_days'] ) );
		$e = $this->read( $this->ok( array( 'days' => 900, 'sq_ft' => 5000 ) ) );
		$this->assertSame( array( 28, 0.0 ), array( $e['corner_days'], $e['corner_sq_ft'] ), 'numbers no rule would give are none' );
	}

	public function test_does_a_sign_fit(): void {
		$e = $this->read( $this->ok( array( 'sq_ft' => 3 ) ), $this->home( array( 'sq_ft' => 0 ) ) );
		$this->assertSame( array( true, 'Exampleton allows up to 3 sq ft: this sign fits' ), ZRP_Sign_Rules::fits( $e, 3.0 ) );
		$this->assertFalse( ZRP_Sign_Rules::fits( $e, 3.02 )[0], 'the exact area, with no tolerance' );
		$this->assertStringContainsString( 'too big there (its size is not measured yet)', ZRP_Sign_Rules::fits( $e, 4.0, 'corner', false )[1] );
		$this->assertSame( array( true, '' ), ZRP_Sign_Rules::fits( $e, 9.0, 'home' ), 'the place states no size' );
		$this->assertSame( array( true, '' ), ZRP_Sign_Rules::fits( $e, 0.0 ), 'the sign\'s size was not entered: nothing is said' );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'units' => 'metric' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 'Exampleton allows up to 0.28 m²: this sign fits', ZRP_Sign_Rules::fits( $e, 1.0 )[1] );
	}

	/* ── a person's word ───────────────────────────────────────────────────────── */

	public function test_a_person_writes_the_rules_with_no_reading_at_all(): void {
		$this->assertInstanceOf( WP_Error::class, ZRP_Sign_Rules::set_person( 'EX', self::ANN, array( 'corner' => 'allowed' ) ) );
		$this->assertInstanceOf( WP_Error::class, ZRP_Sign_Rules::set_person( 'QQ', self::OWNER, array( 'corner' => 'allowed' ) ) );
		$this->assertInstanceOf( WP_Error::class, ZRP_Sign_Rules::set_person( 'EX', self::OWNER ), 'nothing to confirm yet' );
		$this->assertFalse( ZRP_Sign_Rules::effective( 'EX' )['corner_ok'] );
		$this->assertTrue( ZRP_Sign_Rules::set_person( 'EX', self::OWNER, array( 'corner' => 'allowed', 'corner_days' => '10', 'home' => 'no_ban_found' ) ) );
		$e = ZRP_Sign_Rules::effective( 'EX' );
		$this->assertSame( array( true, 10, true ), array( $e['corner_ok'], $e['corner_days'], $e['home_ok'] ) );
		$this->assertStringContainsString( 'set by OO', $e['line'] );
	}

	public function test_a_correction_changes_only_what_was_changed(): void {
		$this->read( $this->ok(), $this->home() );
		$this->assertTrue( ZRP_Sign_Rules::set_person( 'EX', self::OWNER, array( 'corner' => 'allowed', 'corner_days' => '', 'corner_sq_ft' => '4', 'home' => 'not_allowed', 'section' => '12.500', 'url' => 'https://www.exampleton.gov/code' ) ) );
		$e = ZRP_Sign_Rules::effective( 'EX' );
		$this->assertSame( array( 'Section 12.401', self::CODE, 14 ), array( $e['section'], $e['url'], $e['corner_days'] ), 'the corner was left as it was: its own section and page' );
		$this->assertSame( array( 'not_allowed', '12.500', false ), array( $e['home'], $e['home_section'], $e['home_ok'] ) );
		$this->assertTrue( ZRP_Sign_Rules::set_person( 'EX', self::OWNER, array( 'permit' => 1 ) ) );
		$this->assertFalse( ZRP_Sign_Rules::effective( 'EX' )['corner_ok'] );
	}

	public function test_a_later_reading_that_disagrees_closes_the_corner_until_a_person_settles_it(): void {
		$this->read( $this->ok(), $this->home() );
		$this->assertTrue( ZRP_Sign_Rules::set_person( 'EX', self::OWNER ) );
		$this->assertStringContainsString( 'confirmed by OO', ZRP_Sign_Rules::effective( 'EX' )['line'] );
		$e = $this->read( $this->ok( array( 'days' => 7 ) ), $this->home( array( 'verdict' => 'not_allowed' ) ) );
		$this->assertSame( array( true, 'unclear', false, false ), array( $e['conflict'], $e['corner'], $e['corner_ok'], $e['home_ok'] ), 'a home too, when either word says no' );
		$this->assertStringContainsString( 'disagree', $e['line'] );
		$this->assertTrue( ZRP_Sign_Rules::set_person( 'EX', self::OWNER ) );
		$this->assertSame( array( false, 7 ), array( ZRP_Sign_Rules::effective( 'EX' )['conflict'], ZRP_Sign_Rules::effective( 'EX' )['corner_days'] ) );
	}

	/* ── the Ai, off until it is switched on ───────────────────────────────────── */

	public function test_nothing_is_read_until_an_administrator_says_so(): void {
		$this->assertSame( array( 'sign_read_rules' => 0, 'sign_read_ahead' => 0 ), ZRP_Sign_Rules::default_settings( array() ) );
		$this->assertSame( array( 'sign_read_rules' => 1, 'sign_read_ahead' => 0 ), ZRP_Sign_Rules::clean_settings( array( 'sign_read_rules' => 'yes', 'sign_read_ahead' => '' ) ) );
		$this->assertFalse( ZRP_Sign_Rules::may_read() );
		$this->assertSame( 'not_read', ZRP_Sign_Rules::ensure( 'EX' ) );
		$this->assertNull( ZRP_Sign_Rules::row( 'EX' ), 'no row, nothing queued' );
	}

	public function test_the_question_names_the_place_and_nothing_of_the_business(): void {
		ZDZ_Test_Rpl::set( 'rules_region_words', 'placard' );
		$q = ZRP_Sign_Rules::question( 'EX' );
		$this->assertStringStartsWith( 'Town of Exampleton: what does its municipal code say', $q );
		$this->assertStringContainsString( 'placard', $q );
		foreach ( array( 'Example Co', 'Lamp', 'Rug', 'Corner sign', '24', 'Ann', 'example.com' ) as $ours ) {
			$this->assertStringNotContainsString( $ours, $q );
		}
	}

	public function test_it_keeps_apart_from_the_trailers_rules(): void {
		$own = array( 'HOOK', 'AHEAD_HOOK', 'AHEAD_LOG', 'READ_SETTING', 'AHEAD_SETTING', 'AGAIN_KEY' );
		foreach ( $own as $c ) {
			$this->assertNotSame( constant( "ZRP_Rules::$c" ), constant( "ZRP_Sign_Rules::$c" ), $c );
		}
		$this->assertSame( array( 'wp_zrp_trailer_rules', 'wp_zrp_sign_rules' ), array( ZRP_Rules::t(), ZRP_Sign_Rules::t() ) );
		$this->read( $this->ok() );
		$this->assertNull( ZRP_Rules::row( 'EX' ) );
		$s = ZRP_Sign_Rules::shape();
		$this->assertSame( array( 'corner', 'home', 'searched', 'amended' ), $s['required'] );
	}

	public function test_the_page_is_given_the_rule_and_never_the_stored_reading(): void {
		$this->read( $this->ok(), $this->home() );
		$r = ZDZ_Test_RpSigns::call( 'ZRP_Sign_Rules', 'rest_get', array( 'jur' => 'ex,QQ' ) );
		$this->assertSame( array( 'EX' ), array_keys( $r['rules'] ) );
		$this->assertSame( array( 'jur', 'name', 'status', 'corner', 'home', 'corner_ok', 'home_ok', 'wait', 'permit', 'corner_days', 'home_days', 'corner_sq_ft', 'home_sq_ft', 'section', 'url', 'quote', 'line', 'home_line' ), array_keys( $r['rules']['EX'] ) );
	}
}
