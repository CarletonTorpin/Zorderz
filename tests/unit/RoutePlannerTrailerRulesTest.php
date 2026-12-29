<?php
/**
 * Route Planner: what a place's own rules say about a parked sign trailer, read once and kept.
 *
 *   - Nothing is read until an administrator lets the Ai read, and nothing without a model that can search and a budget.
 *   - The first search that meets a place queues one reading: two calls, web then a fixed shape, each with its share of the cap.
 *   - What an answer is worth is decided here: one that would permit needs its section, in the reading's own words, and an
 *     official page; one that would restrict is kept, and only makes the rule stricter; "no ban found" needs where was looked.
 *   - "Not clear" and "not read" are answers, and neither is ever offered. No line says that anything is legal.
 *   - A person's word stands until a later reading disagrees; then the place is not clear until a person settles it.
 *   - A reading is made again after its days, a failed one waits longer each time, and an old run never writes over a newer one.
 *   - Reading ahead starts one at a time, waits after failures, and starts at most one reading per place in 30 days.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-trailer.php';

final class RoutePlannerTrailerRulesTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const OWNER = ZDZ_Test_Rpl::OWNER;

	protected function setUp(): void { ZDZ_Test_Rpt::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpt::close(); }

	private function row( $jur ) { return ZRP_Rules::row( $jur ); }
	private function rows(): int { return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . ZDZ_Test_Rpt::T ); }
	private function says( ...$a ): array { return ZDZ_Test_Rpt::says( ...$a ); }
	private function check( array $over = array(), $text = ZDZ_Test_Rpt::TEXT, $cites = null, $jur = 'EX' ): array { return ZRP_Rules::check( ZDZ_Test_Rpt::shape( $over ), $text, $cites ?? ZDZ_Test_Rpt::cites(), $jur ); }

	private function refused( $code, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( $code, $r->get_error_code() );
	}

	/* ── whether anything is read at all ───────────────────────────────────────── */

	public function test_nothing_is_read_until_an_administrator_lets_the_ai_read(): void {
		$this->assertSame( array( 0, 0 ), array( ZRP_Trailer::default_settings( array() )['trailer_read_rules'], ZRP_Trailer::default_settings( array() )['trailer_read_ahead'] ), 'both off as the app comes' );
		ZDZ_Test_Rpl::set( 'trailer_read_rules', 0 );
		$this->assertSame( array( 'not_read', 'unknown' ), array( ZDZ_Test_Rpt_Rules::ensure( 'EX' ), ZDZ_Test_Rpt_Rules::ensure( 'ZZ' ) ) );
		$this->refused( 'off', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::OWNER ) );
		$this->assertSame( array( 0, array(), array() ), array( $this->rows(), ZDZ_Test_Rpt_Rules::$asked, ZDZ_Test_Rpt::$router->calls ) );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( 'not_read', false, false, 'Exampleton: rules not read yet.' ), array( $e['street'], $e['bookable'], $e['wait'], $e['line'] ) );
		$this->assertTrue( ZRP_Rules::set_person( 'EX', self::OWNER, array( 'street' => 'allowed', 'section' => 'Section 1.2', 'overnight' => 'none_found' ) ), 'a person may still write them in' );
		$this->assertTrue( ZRP_Rules::effective( 'EX' )['bookable'] );
	}

	public function test_nothing_is_read_without_a_model_or_a_budget(): void {
		$this->assertSame( '', ZRP_Rules::why_not() );
		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array();
		$this->assertStringContainsString( 'budget', ZRP_Rules::why_not() );
		$this->assertSame( 'not_read', ZDZ_Test_Rpt_Rules::ensure( 'EX' ) );
		$this->assertSame( 0, $this->rows() );
		unset( $GLOBALS['zdz_test_options']['zdz_model_slot_llm_primary'] );
		if ( '' === (string) ( ZDZ_Core_LLM::role( 'web' )['model'] ?? '' ) ) {
			$this->assertStringContainsString( 'search the web', ZRP_Rules::why_not() );
		}
		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array( 'app' => 10 );
		ZDZ_Test_Rpt::read( 'EX' );
		ZDZ_Test_Rpl::set( 'trailer_read_rules', 0 );
		$this->assertTrue( ZRP_Rules::effective( 'EX' )['bookable'], 'what was read before stays' );
	}

	/* ── one reading ───────────────────────────────────────────────────────────── */

	public function test_the_first_search_queues_one_reading_and_two_calls_make_it(): void {
		$this->assertSame( array( 'queued', 'queued', 'queued' ), array( ZDZ_Test_Rpt_Rules::ensure( 'ex' ), ZDZ_Test_Rpt_Rules::ensure( 'EX' ), ZDZ_Test_Rpt_Rules::ensure( 'EX' ) ) );
		$this->assertSame( array( array( 'EX' ), 1 ), array( ZDZ_Test_Rpt_Rules::$asked, $this->rows() ), 'however often it comes up' );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( true, false, 'Reading the rules of Exampleton…' ), array( $e['wait'], $e['bookable'], $e['line'] ) );
		$this->assertSame( array(), ZDZ_Test_Rpt::$router->calls, 'the search itself waits for nothing' );

		ZDZ_Test_Rpl::set( 'trailer_rules_cap_usd', 0.8 );
		ZDZ_Test_Rpt::$router->script = ZDZ_Test_Rpt::answers();
		ZRP_Rules::run( 'EX' );
		list( $web, $extract ) = ZDZ_Test_Rpt::$router->calls;
		$this->assertCount( 2, ZDZ_Test_Rpt::$router->calls );
		$this->assertSame( array( 'web', 'route-planner', 0, 0.6 ), array( $web['role'], $web['ctx']['caller'], $web['ctx']['user_id'], $web['ctx']['cap_usd'] ), 'in the background, by nobody, inside its share of the cap' );
		$this->assertSame( array( 'extract', 0.2 ), array( $extract['role'], $extract['ctx']['cap_usd'] ) );
		$this->assertArrayNotHasKey( 'json_schema', $web['req'] );
		$this->assertSame( ZRP_Rules::shape(), $extract['req']['json_schema'] );
		$this->assertStringContainsString( '[2] Exampleton Code, Title 11', $extract['req']['messages'][0]['content'], 'its pages, numbered' );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( 'done', 'allowed', true, 72, true, 'not_allowed', 60, 'Section 45.21' ), array( $e['status'], $e['street'], $e['bookable'], $e['max_hours'], $e['stay_stated'], $e['overnight'], $e['corner_ft'], $e['section'] ) );
		$this->assertSame( 'Exampleton: its rules let a sign trailer stand on the street, up to 72 h, not 1 am to 5 am · read by Ai, ' . ZRP_Rules::day( ZRP_Rules::now() ) . ' · Section 45.21', $e['line'], 'what was read, by whom, when, and the section' );
		$this->assertSame( array( ZDZ_Test_Rpt::PAGE, 'between 1:00 a.m. and 5:00 a.m.' ), array( $e['ai']['overnight']['url'], $e['ai']['overnight']['quote'] ) );
		ZRP_Rules::run( 'EX' );
		$this->assertSame( array( 'done', 2 ), array( ZDZ_Test_Rpt_Rules::ensure( 'EX' ), count( ZDZ_Test_Rpt::$router->calls ) ), 'kept: a later search reads nothing' );
	}

	public function test_the_question_names_the_place_and_nothing_of_the_business(): void {
		$q = ZRP_Rules::question( 'EX' );
		$this->assertStringContainsString( 'Town of Exampleton: what does its municipal code say', $q );
		foreach ( array( 'overnight', 'distance from an intersection', 'to display advertising', 'commercial vehicles or trailers parked in residential areas' ) as $kind ) {
			$this->assertStringContainsString( $kind, $q );
		}
		foreach ( array( 'Lamp', 'Rug', 'Example Co', 'Ann', 'Big trailer' ) as $ours ) {
			$this->assertStringNotContainsString( $ours, $q );
		}
		$this->assertLessThan( 2500, mb_strlen( $q ) );
		$this->assertStringContainsString( 'whether a small sign trailer falls under them', $q, 'no weight is made up' );
		ZDZ_Test_Rpl::set( 'trailer_weight_lb', 1200 );
		$this->assertStringContainsString( 'whether a small sign trailer of about 1,200 lb falls under them', ZRP_Rules::question( 'EX' ) );
		ZDZ_Test_Rpl::set( 'rules_region_words', 'mobile advertising display (Example Traffic Act, Section 9)' );
		$GLOBALS['zdz_test_options']['zrp_jurisdictions']['EX']['code_name'] = 'the Example County Code';
		$q = ZRP_Rules::question( 'EX' );
		$this->assertStringContainsString( 'what does the Example County Code say', $q );
		$this->assertStringContainsString( 'mobile advertising display (Example Traffic Act, Section 9)', $q, 'the region\'s own words are the business\'s to add' );
	}

	public function test_no_line_says_that_anything_is_legal(): void {
		foreach ( array( 'allowed', 'not_allowed', 'no_ban_found', 'unclear' ) as $v ) {
			foreach ( array( 'allowed', 'not_allowed', 'none_found', 'unclear' ) as $o ) {
				$line = ZRP_Rules::line( array( 'name' => 'Exampleton', 'conflict' => false, 'by' => 'read by Ai', 'on' => 'Jan 5, 2026', 'section' => 'Section 1.2', 'max_hours' => 48, 'stay_stated' => true, 'street' => $v, 'overnight' => $o, 'night' => array( '', '' ), 'why' => 'Two pages disagree.' ) );
				$this->assertDoesNotMatchRegularExpression( '/\b(?:il)?legal(?:ly)?\b|\blawful|[\x{2013}\x{2014}]/iu', $line );
				$this->assertStringContainsString( 'read by Ai, Jan 5, 2026', $line, 'every one says who read it and when' );
			}
		}
	}

	/* ── what an answer is worth ───────────────────────────────────────────────── */

	public function test_an_answer_that_would_permit_needs_its_section_and_an_official_page(): void {
		$street = function ( $section, $source, array $more = array(), $cites = null ) { return $this->check( array( 'street' => $this->says( $section, $source, $more + array( 'verdict' => 'allowed', 'says' => 'x' ) ) ), ZDZ_Test_Rpt::TEXT, $cites )['street']; };
		$this->assertSame( array( 'allowed', ZDZ_Test_Rpt::PAGE ), array( $street( 'Section 45.21', 1 )['verdict'], $street( 'Section 45.21', 1 )['url'] ) );
		foreach ( array(
			'no section'                                  => $street( '', 1 ),
			'a section the reading does not have'         => $street( 'Section 99.99', 1 ),
			'a page the search did not return'            => $street( 'Section 45.21', 7 ),
			'two pages that disagree'                     => $street( 'Section 45.21', 1, array( 'conflict' => true ) ),
			'a page that is not official'                 => $street( 'Section 45.21', 1, array(), array( array( 'url' => 'https://parking-tips.example.com/trailers', 'title' => 'A blog' ) ) ),
			'a word that is no verdict'                   => $street( 'Section 45.21', 1, array( 'verdict' => 'sure' ) ),
		) as $what => $a ) {
			$this->assertSame( 'unclear', $a['verdict'], $what );
		}
		$this->assertStringContainsString( 'not an official one', $street( 'Section 45.21', 1, array(), array( array( 'url' => 'https://parking-tips.example.com/x', 'title' => '' ) ) )['why'] );
	}

	public function test_an_answer_that_restricts_is_kept_and_only_makes_the_rule_stricter(): void {
		$none = $this->says( '', 0, array( 'verdict' => 'not_allowed', 'from' => '1:00', 'to' => '5:00' ) );
		$e = ZDZ_Test_Rpt::read( 'EX', array( 'overnight' => $none, 'max_hours' => $this->says( '', 0, array( 'value' => 24 ) ), 'corner_ft' => $this->says( '', 0, array( 'value' => 100 ) ) ) );
		$this->assertSame( array( true, 'not_allowed', 24, 100, true ), array( $e['bookable'], $e['overnight'], $e['max_hours'], $e['corner_ft'], $e['stay_unsourced'] ) );
		$this->assertStringContainsString( 'up to 24 h (no section given)', $e['line'] );
		$e = ZDZ_Test_Rpt::read( 'EX', array( 'max_hours' => $this->says( '', 0, array( 'value' => 200 ) ), 'corner_ft' => $this->says( 'Section 45.21', 1, array( 'value' => 20 ) ) ) );
		$this->assertSame( array( 48, 50 ), array( $e['max_hours'], $e['corner_ft'] ), 'a longer stay with no source, or a shorter distance, never loosens the usual ones' );
		$k = $this->check( array( 'street' => $this->says( '', 0, array( 'verdict' => 'not_allowed', 'says' => 'x' ) ) ) );
		$this->assertSame( 'unclear', $k['street']['verdict'], 'a ban with no source is not said as a ban, and is not offered either' );
		foreach ( array( -5, 100000, 'x' ) as $n ) {
			$this->assertSame( 0, $this->check( array( 'max_hours' => $this->says( 'Section 45.22', 1, array( 'value' => $n ) ) ) )['max_hours']['value'] );
		}
	}

	public function test_a_subsection_is_on_the_page_of_its_section(): void {
		$text = ZDZ_Test_Rpt::TEXT . ' Section 45.21(b) applies at night.';
		$k = $this->check( array( 'overnight' => $this->says( 'Section 45.21(b)', 0, array( 'verdict' => 'not_allowed', 'from' => '1:00', 'to' => '5:00' ) ), 'max_hours' => $this->says( 'Section 45.22', 0, array( 'value' => 72 ) ) ), $text );
		$this->assertSame( array( true, ZDZ_Test_Rpt::PAGE, '' ), array( $k['overnight']['sourced'], $k['overnight']['url'], $k['overnight']['why'] ) );
		$this->assertSame( array( false, 'Given with its section but no link to an official page. Kept only to make the rule stricter.' ), array( $k['max_hours']['sourced'], $k['max_hours']['why'] ), 'another section is not' );
	}

	public function test_no_ban_found_needs_where_was_looked(): void {
		$text  = 'City of Northtown Municipal Code: no rule on mobile billboards or trailers on streets was found. No rule limiting the hours a trailer may park, overnight included, was found. Searched: Title 10 (Vehicles), Title 17 (Signs).';
		$cites = array( array( 'url' => 'https://library.municode.com/xx/northtown', 'title' => 'Northtown code' ) );
		$over  = array( 'street' => $this->says( '', 0, array( 'verdict' => 'no_ban_found', 'says' => 'None.' ) ), 'overnight' => $this->says( '', 0, array( 'verdict' => 'none_found', 'from' => '', 'to' => '' ) ), 'max_hours' => $this->says( '', 0, array( 'value' => 0 ) ), 'corner_ft' => $this->says( '', 0, array( 'value' => 0 ) ), 'searched' => array( 'Title 10 (Vehicles)', 'Title 17 (Signs)' ) );
		$both  = function ( array $k ) { return array( $k['street']['verdict'], $k['overnight']['verdict'] ); };
		$this->assertSame( array( 'no_ban_found', 'none_found' ), $both( $this->check( $over, $text, $cites, 'NT' ) ) );
		$this->assertSame( array( 'unclear', 'unclear' ), $both( $this->check( array( 'searched' => array() ) + $over, $text, $cites, 'NT' ) ), 'without the chapters searched' );
		$this->assertSame( array( 'unclear', 'unclear' ), $both( $this->check( $over, 'Northtown code, Title 10 and Title 17.', $cites, 'NT' ) ), 'when the reading never says it found none' );
		$this->assertSame( array( 'unclear', 'unclear' ), $both( $this->check( $over, $text, array( array( 'url' => 'https://news.example.com/x', 'title' => '' ) ), 'NT' ) ), 'without one official page' );
		$this->assertSame( array( 'no_ban_found', 'unclear' ), $both( $this->check( $over, 'City of Northtown Municipal Code: no mobile billboard ordinance was found. Searched: Title 10 (Vehicles), Title 17 (Signs).', $cites, 'NT' ) ), '"none found" about billboards says nothing about the night' );
		$e = ZDZ_Test_Rpt::read( 'NT', $over, $text, $cites );
		$this->assertSame( 'Northtown: no ban found in its rules, no stay limit found (kept to 48 h) · read by Ai, ' . $e['on'], $e['line'] );
		$this->assertTrue( $e['bookable'] );
	}

	public function test_a_section_is_in_the_reading_whole(): void {
		$text = ZDZ_Test_Rpt::TEXT . ' Vehicle Act 1207 allows removal. Ordinance 2019 amended it.';
		foreach ( array( 'Section 45.21', 'Sec. 45.22', '117.05', 'Act 1207' ) as $good ) {
			$this->assertSame( $good, ZRP_Rules::section_in( $good, $text ) );
		}
		foreach ( array( '45.2', '45.212', '45.21.5', '5.21', 'Title 4, Section 99.99', 'Sec. 2', 'Title 4', 'Ordinance 2019', '', 'the sign rules' ) as $bad ) {
			$this->assertSame( '', ZRP_Rules::section_in( $bad, $text ), "\"$bad\"" );
		}
	}

	public function test_which_pages_are_official(): void {
		foreach ( array( 'https://docs.exampleton.gov/x.pdf', 'https://www.exampleton.gov.uk/x', 'https://www.ci.exampleton.xx.us/code', 'https://library.municode.com/xx/x', 'https://rules.example.org/10.40' ) as $url ) {
			$this->assertTrue( ZRP_Rules::official( $url, 'ST' ), $url );
		}
		foreach ( array( 'https://www.exampletonnews.example.com/x', 'https://parkingtips.example/x', 'https://notrules.example.org/x', 'https://municode.com.example.net/x', 'http://docs.exampleton.gov/x.pdf', 'javascript:alert(1)', '' ) as $url ) {
			$this->assertFalse( ZRP_Rules::official( $url, 'ST' ), $url );
		}
		$this->assertFalse( ZRP_Rules::official( 'https://rules.example.org/10.40', 'EX' ), 'a site one place named is not another\'s' );
	}

	public function test_a_quote_is_short_and_in_the_reading(): void {
		$long = 'one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen';
		$this->assertSame( 'one two three four five six seven eight nine ten eleven twelve thirteen fourteen…', ZRP_Rules::quote( $long, "Before. $long. After." ) );
		$this->assertSame( '', ZRP_Rules::quote( 'sign trailers are expressly permitted on every street', ZDZ_Test_Rpt::TEXT ), 'made up' );
	}

	public function test_a_reading_cut_short_or_in_the_wrong_shape_is_no_reading(): void {
		foreach ( array(
			'zrp_cut'       => array( array( 'text' => 'x', 'citations' => array(), 'stop' => 'max_tokens' ) ),
			'zdz_llm_empty' => array( array( 'text' => ' ', 'citations' => array() ) ),
			'zrp_extract'   => array( array( 'text' => 'x', 'citations' => array(), 'stop' => 'end_turn' ), array( 'text' => 'no', 'json' => null ) ),
		) as $code => $script ) {
			ZDZ_Test_Rpt::$router->script = $script;
			$this->refused( $code, ZRP_Rules::read( 'EX' ) );
		}
	}

	/* ── again, and again after a failure ──────────────────────────────────────── */

	public function test_a_place_is_read_again_after_its_days(): void {
		ZDZ_Test_Rpt::read( 'EX' );
		ZDZ_Test_Rpt::aged( 'EX', 'ai_at', 179 * 86400 );
		$this->assertSame( 'done', ZDZ_Test_Rpt_Rules::ensure( 'EX' ) );
		ZDZ_Test_Rpt::aged( 'EX', 'ai_at', 181 * 86400 );
		$this->assertSame( array( 'queued', 'queued' ), array( ZDZ_Test_Rpt_Rules::ensure( 'EX' ), ZDZ_Test_Rpt_Rules::ensure( 'EX' ) ) );
		$this->assertSame( array( 'EX' ), ZDZ_Test_Rpt_Rules::$asked, 'one reading, not one per search' );
		$this->assertTrue( ZRP_Rules::effective( 'EX' )['bookable'], 'and what was read before holds until it is done' );
		ZDZ_Test_Rpt::read( 'NT', array( 'amended' => true ) );
		ZDZ_Test_Rpt::aged( 'NT', 'ai_at', 31 * 86400 );
		$this->assertSame( 'queued', ZDZ_Test_Rpt_Rules::ensure( 'NT' ), 'rules that changed lately: sooner' );
	}

	public function test_a_failed_reading_waits_longer_each_time(): void {
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		foreach ( array( 1 => 1, 2 => 6, 3 => 24 ) as $try => $hours ) {
			ZDZ_Test_Rpt::$router->script = array( new WP_Error( 'zdz_llm_unreachable', 'raw words of the provider' ) );
			ZRP_Rules::run( 'EX' );
			$r = $this->row( 'EX' );
			$this->assertSame( array( 'failed', (string) $try ), array( $r['status'], $r['tries'] ) );
			$this->assertStringNotContainsString( 'raw words', $r['error'], 'never the provider\'s own words' );
			ZDZ_Test_Rpt::aged( 'EX', 'started_at', $hours * 3600 - 60 );
			$this->assertSame( 'failed', ZDZ_Test_Rpt_Rules::ensure( 'EX' ), "not before $hours h" );
			ZDZ_Test_Rpt::aged( 'EX', 'started_at', $hours * 3600 + 60 );
			$this->assertSame( 'queued', ZDZ_Test_Rpt_Rules::ensure( 'EX' ) );
		}
		ZDZ_Test_Rpt::$router->script = array( new WP_Error( 'zdz_llm_unreachable', '' ) );
		ZRP_Rules::run( 'EX' );
		ZDZ_Test_Rpt::aged( 'EX', 'started_at', 90 * 86400 );
		$this->assertSame( 'failed', ZDZ_Test_Rpt_Rules::ensure( 'EX' ), 'after the fourth, only Read again' );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( false, false, 'not_read' ), array( $e['bookable'], $e['wait'], $e['street'] ) );
		$this->assertStringContainsString( 'could not be read', $e['line'] );
	}

	public function test_a_refusal_that_cost_nothing_uses_no_try_and_one_after_the_first_call_does(): void {
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		ZDZ_Test_Rpt::$router->script = array( new WP_Error( 'zdz_llm_month', '' ) );
		ZRP_Rules::run( 'EX' );
		$this->assertSame( array( 'failed', '0', 'The Ai\'s budget for this month is used up.' ), array( $this->row( 'EX' )['status'], $this->row( 'EX' )['tries'], $this->row( 'EX' )['error'] ) );
		ZDZ_Test_Rpt::put( 'EX', "status = 'queued'" );
		ZDZ_Test_Rpt::$router->script = array( ZDZ_Test_Rpt::answers()[0], new WP_Error( 'zdz_llm_prices', '' ) );
		ZRP_Rules::run( 'EX' );
		$this->assertSame( '1', $this->row( 'EX' )['tries'], 'the web call was paid for' );
		$this->assertStringContainsString( 'prices', $this->row( 'EX' )['error'] );
	}

	public function test_a_reading_that_died_and_one_that_comes_back_late(): void {
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		ZDZ_Test_Rpt::put( 'EX', "status = 'reading', tries = 1" );
		ZDZ_Test_Rpt::aged( 'EX', 'started_at', 600 );
		$this->assertSame( 'reading', ZDZ_Test_Rpt_Rules::ensure( 'EX' ) );
		ZDZ_Test_Rpt::aged( 'EX', 'started_at', 1000 );
		$this->assertSame( 'failed', ZDZ_Test_Rpt_Rules::ensure( 'EX' ), 'it died with its request, and waits like any failure' );
		// while a first run is still asking, its row is taken for dead and a second run claims it: the first one's outcome is lost
		ZDZ_Test_Rpt::put( 'EX', "status = 'queued', tries = 0" );
		$answers = ZDZ_Test_Rpt::answers();
		ZDZ_Test_Rpt::$router->script = array( function () use ( $answers ) {
			ZDZ_Test_Rpt::put( 'EX', "status = 'reading', started_at = '2030-01-01 00:00:00', tries = 2" );
			return $answers[0];
		}, $answers[1] );
		ZRP_Rules::run( 'EX' );
		$r = $this->row( 'EX' );
		$this->assertSame( array( 'reading', '2', null ), array( $r['status'], $r['tries'], $r['ai'] ) );
		ZRP_Rules::run( 'EX' );
		$this->assertCount( 2, ZDZ_Test_Rpt::$router->calls, 'a row that is not queued starts nothing' );
		// and so is its failure
		ZDZ_Test_Rpt::put( 'EX', "status = 'queued', tries = 0, error = ''" );
		ZDZ_Test_Rpt::$router->script = array( function () {
			ZDZ_Test_Rpt::put( 'EX', "status = 'reading', started_at = '2030-01-01 00:00:00', tries = 2" );
			return new WP_Error( 'zdz_llm_money', 'cap' );
		} );
		ZRP_Rules::run( 'EX' );
		$r = $this->row( 'EX' );
		$this->assertSame( array( 'reading', '2', '' ), array( $r['status'], $r['tries'], $r['error'] ), 'the run that is still at it is not failed by an older one' );
	}

	public function test_a_detail_the_router_coded_is_never_opened_for_everyone(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-private.php';
		if ( ! ZDZ_Private::can_seal() ) {
			$this->markTestSkipped( 'no libsodium here' );
		}
		$coded = ZDZ_Private::for( 'llm' )->seal( '555-0123' );
		$this->assertSame( '555-0123', ZDZ_Private::for( 'llm' )->decode( $coded, true ), 'the code could be opened' );
		$says  = $this->says( 'Section 45.21', 1, array( 'verdict' => 'allowed', 'says' => "Ask first: $coded." ) );
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		ZDZ_Test_Rpt::$router->script = ZDZ_Test_Rpt::answers( array( 'street' => $says ) );
		ZRP_Rules::run( 'EX' );
		$this->assertSame( 'Ask first: [private].', ZRP_Rules::effective( 'EX' )['ai']['street']['says'] );
		$this->assertStringNotContainsString( '0123', $this->row( 'EX' )['ai'] );
	}

	public function test_a_queued_reading_whose_event_was_lost_is_asked_for_again(): void {
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		ZDZ_Test_Rpt::aged( 'EX', 'queued_at', 1000 );
		$this->assertSame( 'queued', ZDZ_Test_Rpt_Rules::ensure( 'EX' ) );
		$this->assertSame( array( 'EX', 'EX' ), ZDZ_Test_Rpt_Rules::$asked );
		ZDZ_Test_Rpt::put( 'EX', 'queued_at = NULL' );
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		ZDZ_Test_Rpt_Rules::ensure( 'EX' );
		$this->assertCount( 3, ZDZ_Test_Rpt_Rules::$asked, 'one with no time is given one, once' );
	}

	public function test_read_again_is_not_pressed_all_day(): void {
		ZDZ_Test_Rpt::read( 'EX' );
		$this->refused( 'unknown', ZDZ_Test_Rpt_Rules::read_again( 'ZZ', self::OWNER ) );
		$this->assertSame( 'queued', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::ANN ) );
		ZDZ_Test_Rpt::put( 'EX', "status = 'done'" );
		$this->refused( 'too_soon', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::ANN ) );
		ZDZ_Test_Rpt::aged( 'EX', 'asked_at', 7200 );
		$this->refused( 'too_soon', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::ANN ) );
		$this->assertSame( 'queued', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::OWNER ), 'the admin tier once an hour' );
		ZDZ_Test_Rpt::put( 'EX', "status = 'done', asked_at = NULL" );
		$GLOBALS['zdz_test_transients'][ ZRP_Rules::AGAIN_KEY . gmdate( 'Ymd' ) ] = ZRP_Rules::AGAIN_STAFF_DAY;
		$this->refused( 'too_many', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::ANN ) );
		$this->assertSame( 'queued', ZDZ_Test_Rpt_Rules::read_again( 'EX', self::OWNER ) );
	}

	/* ── a person's word ───────────────────────────────────────────────────────── */

	public function test_a_persons_word_stands_until_a_later_reading_disagrees(): void {
		ZDZ_Test_Rpt::read( 'EX' );
		foreach ( array( self::ANN, ZDZ_Test_Rpl::DEVICE, ZDZ_Test_Rpl::PV, 0 ) as $u ) {
			$this->refused( 'forbidden', ZRP_Rules::set_person( 'EX', $u, array( 'street' => 'not_allowed' ) ) );
		}
		$this->assertTrue( ZRP_Rules::set_person( 'EX', self::OWNER, array( 'max_hours' => 48, 'section' => 'Section 5.5', 'url' => 'https://rules.example.org/5', 'note' => 'Asked the town hall.' ) ) );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( 48, true, 'set by OO', 'Section 45.21', array( '1:00', '5:00' ), 60 ), array( $e['max_hours'], $e['bookable'], $e['by'], $e['section'], $e['night'], $e['corner_ft'] ), 'only what was changed is changed; the rest keeps its own section' );
		$this->assertSame( array( 'Section 5.5', 'https://rules.example.org/5' ), array( $e['person']['max_hours']['section'], $e['person']['max_hours']['url'] ) );

		ZDZ_Test_Rpt::read( 'EX' );   // read again: it still says 72
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( true, false, 'unclear' ), array( $e['conflict'], $e['bookable'], $e['street'] ) );
		$this->assertStringContainsString( 'disagree', $e['line'] );
		$this->assertSame( array( 48, 72 ), array( $e['person']['max_hours']['value'], $e['ai']['max_hours']['value'] ), 'both are kept' );
		$this->assertTrue( ZRP_Rules::set_person( 'EX', self::OWNER, null ), 'Confirm: the reading as it stands' );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( false, true, 72, 'confirmed by OO' ), array( $e['conflict'], $e['bookable'], $e['max_hours'], $e['by'] ) );
	}

	public function test_a_person_may_write_the_rules_of_a_place_nobody_read(): void {
		$this->refused( 'nothing', ZRP_Rules::set_person( 'NT', self::OWNER, null ) );
		$this->refused( 'unknown', ZRP_Rules::set_person( 'ZZ', self::OWNER, array( 'street' => 'allowed' ) ) );
		$this->assertTrue( ZRP_Rules::set_person( 'NT', self::OWNER, array( 'street' => 'not_allowed' ) ) );
		$this->assertSame( array( 'Northtown: its rules let no sign trailer stand on a street · set by OO, ' . ZRP_Rules::day( ZRP_Rules::now() ), false ), array( ZRP_Rules::effective( 'NT' )['line'], ZRP_Rules::effective( 'NT' )['bookable'] ) );
		$this->assertSame( 'done', ZDZ_Test_Rpt_Rules::ensure( 'NT' ), 'theirs stands: no reading is bought for it' );
		$this->assertTrue( ZRP_Rules::set_person( 'NT', self::OWNER, array( 'street' => 'sure', 'overnight' => 'x', 'max_hours' => 99999, 'corner_ft' => -4, 'from' => '99', 'url' => 'javascript:alert(1)', 'section' => str_repeat( 'x', 90 ) ) ) );
		$p = ZRP_Rules::effective( 'NT' )['person'];
		$this->assertSame( array( 'not_allowed', 'unclear', 720, 0, '' ), array( $p['street']['verdict'], $p['overnight']['verdict'], $p['max_hours']['value'], $p['corner_ft']['value'], $p['overnight']['from'] ), 'what is no answer changes nothing, and numbers are held to their limits' );
		$this->assertSame( array( '', 40 ), array( $p['max_hours']['url'], mb_strlen( $p['max_hours']['section'] ) ) );
	}

	public function test_the_hours_of_the_night_are_kept_unless_they_are_changed(): void {
		ZDZ_Test_Rpt::read( 'EX' );
		ZRP_Rules::set_person( 'EX', self::OWNER, array( 'overnight' => 'not_allowed', 'from' => '1 am', 'to' => '5:00' ) );
		$this->assertSame( array( '1:00', '5:00' ), ZRP_Rules::effective( 'EX' )['night'], 'what is no time of day is not taken' );
		ZRP_Rules::set_person( 'EX', self::OWNER, array( 'overnight' => 'not_allowed', 'from' => '', 'to' => '' ) );
		$e = ZRP_Rules::effective( 'EX' );
		$this->assertSame( array( array( '', '' ), array( 22, 6 ), 'overnight' ), array( $e['night'], ZRP_Rules::ban( $e ), ZRP_Rules::ban_words( $e ) ), 'left empty: no hours stated, so the whole night, and it says so' );
	}

	public function test_the_hours_no_trailer_may_stand(): void {
		$ban = function ( $from, $to ) { $e = array( 'night' => array( $from, $to ), 'overnight' => 'not_allowed' ); return array( ZRP_Rules::ban( $e ), ZRP_Rules::ban_words( $e ) ); };
		$this->assertSame( array( array( 1, 5 ), '1 am to 5 am' ), $ban( '1:00', '5:00' ) );
		$this->assertSame( array( array( 22, 7 ), '10:30 pm to 6:15 am' ), $ban( '22:30', '6:15' ), 'a part of an hour counts whole' );
		$this->assertSame( array( array( 0, 0 ), 'at any hour' ), $ban( '0:00', '24:00' ) );
		$this->assertSame( array( array( 22, 6 ), 'overnight' ), $ban( '', '' ) );
		$this->assertSame( array( array( 22, 5 ), '10 pm to 5 am' ), $ban( '22:00', '5:00' ), 'the same hours stated are said' );
	}

	public function test_the_limits_can_only_be_made_stricter(): void {
		$this->assertSame( array( 'corner_ft' => 50, 'stay_h' => 48 ), ZRP_Rules::limits() );
		ZDZ_Test_Rpl::filter( 'zrp_trailer_limits', function () { return array( 'corner_ft' => 80, 'stay_h' => 24 ); } );
		$this->assertSame( array( 'corner_ft' => 80, 'stay_h' => 24 ), ZRP_Rules::limits() );
		ZDZ_Test_Rpl::filter( 'zrp_trailer_limits', function () { return array( 'corner_ft' => 5, 'stay_h' => 500 ); } );
		$this->assertSame( array( 'corner_ft' => 50, 'stay_h' => 48 ), ZRP_Rules::limits() );
	}

	public function test_a_place_by_any_name_it_goes_by(): void {
		foreach ( array( 'Exampleton' => 'EX', 'exampleton, XX' => 'EX', 'in Old Town' => 'EX', 'NORTHTOWN' => 'NT', '00001' => '', 'Example' => '', 'Elsewhere' => '', '' => '' ) as $say => $jur ) {
			$this->assertSame( $jur, ZRP_Rules::jur_of_place( (string) $say ), (string) $say );
		}
		$this->assertSame( array( 'EX' ), array_keys( ZRP_Rules::early( array( 'ex', 'EX', 'ZZ', '', null ) ) ), 'one on no list is left out' );
		$e = ZRP_Rules::effective( 'ZZ' );
		$this->assertSame( array( false, false, 'unknown', 'No place is named for ZZ yet, so its rules are not known.' ), array( $e['bookable'], $e['wait'], $e['why'], $e['line'] ) );
		$this->assertStringContainsString( 'does not say whose rules', ZRP_Rules::effective( '' )['line'] );
	}

	/* ── reading ahead ─────────────────────────────────────────────────────────── */

	/** Six places, P1 to P6, and reading ahead on. */
	private function ahead_of( $n = 6 ): void {
		$GLOBALS['zdz_test_options']['zrp_jurisdictions'] = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$GLOBALS['zdz_test_options']['zrp_jurisdictions'][ "P$i" ] = array( 'name' => "Place $i" );
		}
		ZDZ_Test_Rpl::set( 'trailer_read_ahead', 1 );
	}

	/** The row reading ahead queued is read, and gives $answers. */
	private function run_with( $jur, array $answers ): void {
		ZDZ_Test_Rpt::$router->script = $answers;
		ZRP_Rules::run( $jur );
	}

	public function test_reading_ahead_takes_one_place_at_a_time(): void {
		$this->ahead_of();
		$this->assertSame( array( 'P1', '', array( 'P1' ), 1 ), array( ZDZ_Test_Rpt_Rules::ahead(), ZDZ_Test_Rpt_Rules::ahead(), ZDZ_Test_Rpt_Rules::$asked, $this->rows() ) );
		$this->run_with( 'P1', ZDZ_Test_Rpt::answers() );
		$this->assertSame( 'done', $this->row( 'P1' )['status'] );
		$this->assertSame( 'P2', ZDZ_Test_Rpt_Rules::ahead(), 'then the next' );
		foreach ( array( 'trailer_read_ahead', 'trailer_read_rules' ) as $switch ) {
			ZDZ_Test_Rpl::set( $switch, 0 );
			ZDZ_Test_Rpt::put( 'P2', "status = 'done', ai_at = '" . ZRP_Rules::now() . "'" );
			$this->assertSame( '', ZDZ_Test_Rpt_Rules::ahead(), "$switch off" );
			ZDZ_Test_Rpl::set( $switch, 1 );
		}
		$this->assertSame( 'P3', ZDZ_Test_Rpt_Rules::ahead() );
	}

	public function test_reading_ahead_waits_after_failures_and_takes_new_places_first(): void {
		$this->ahead_of();
		ZDZ_Test_Rpt_Rules::ahead();
		$this->run_with( 'P1', array( new WP_Error( 'zdz_llm_unreachable', '' ) ) );
		$this->assertSame( '', ZDZ_Test_Rpt_Rules::ahead(), 'an hour after the first failure' );
		ZDZ_Test_Rpt::aged( 'P1', 'started_at', 3700 );
		$this->assertSame( 'P2', ZDZ_Test_Rpt_Rules::ahead(), 'a place not read yet comes before a retry' );
		$this->run_with( 'P2', array( new WP_Error( 'zdz_llm_unreachable', '' ) ) );
		ZDZ_Test_Rpt::aged( 'P2', 'started_at', 3700 );
		ZDZ_Test_Rpt::aged( 'P1', 'started_at', 7400 );
		$this->assertSame( '', ZDZ_Test_Rpt_Rules::ahead(), 'two in a row: two hours' );
		ZDZ_Test_Rpt::aged( 'P2', 'started_at', 7300 );
		$this->assertSame( 'P3', ZDZ_Test_Rpt_Rules::ahead() );
		$this->run_with( 'P3', ZDZ_Test_Rpt::answers() );
		$this->assertSame( 'P4', ZDZ_Test_Rpt_Rules::ahead(), 'a good one ends the wait' );
	}

	public function test_an_outage_costs_a_few_readings_and_no_tries(): void {
		$this->ahead_of();
		for ( $i = 0; $i < 200; $i++ ) {   // about 16 hours of looks, five minutes apart, the month's budget used up
			$jur = ZDZ_Test_Rpt_Rules::ahead();
			if ( '' !== $jur ) {
				$this->run_with( $jur, array( new WP_Error( 'zdz_llm_month', '' ) ) );
			}
			foreach ( array_keys( ZRP_Rules::jurisdictions() ) as $j ) {
				$r = $this->row( $j );
				if ( $r && $r['started_at'] ) {
					ZDZ_Test_Rpt::put( $j, "started_at = '" . gmdate( 'Y-m-d H:i:s', strtotime( $r['started_at'] . ' UTC' ) - 300 ) . "'" );
				}
			}
		}
		$calls = count( ZDZ_Test_Rpt::$router->calls );
		$this->assertGreaterThanOrEqual( 3, $calls );
		$this->assertLessThanOrEqual( 6, $calls, 'one, two, four and eight hours apart' );
		$this->assertSame( array(), array_filter( $GLOBALS['wpdb']->get_col( 'SELECT tries FROM ' . ZDZ_Test_Rpt::T ) ), 'the router said no, not the place' );
		$this->assertSame( array(), ZRP_Rules::ahead_log(), 'and none of them cost anything' );
	}

	public function test_reading_ahead_starts_at_most_one_reading_a_place_in_30_days(): void {
		$this->ahead_of( 3 );
		foreach ( array( 'P1', 'P2', 'P3' ) as $jur ) {
			$this->assertSame( $jur, ZDZ_Test_Rpt_Rules::ahead() );
			$this->run_with( $jur, ZDZ_Test_Rpt::answers() );
		}
		$this->assertSame( array( 'P1', 'P2', 'P3' ), array_column( ZRP_Rules::ahead_log(), 1 ) );
		ZDZ_Test_Rpt::aged( 'P1', 'ai_at', 200 * 86400 );
		$this->assertSame( '', ZDZ_Test_Rpt_Rules::ahead(), 'due again, but the 30 days are used up' );
		$GLOBALS['zdz_test_options'][ ZRP_Rules::AHEAD_LOG ][0][0] -= 31 * 86400;
		$this->assertSame( 'P1', ZDZ_Test_Rpt_Rules::ahead() );
		$this->assertSame( 'done', ZDZ_Test_Rpt::read( 'P2' )['status'] );
	}

	public function test_a_place_out_of_tries_gets_one_more_when_it_would_be_due(): void {
		$this->ahead_of( 1 );
		ZDZ_Test_Rpt_Rules::ensure( 'P1' );
		ZDZ_Test_Rpt::put( 'P1', "status = 'failed', tries = 4" );
		ZDZ_Test_Rpt::aged( 'P1', 'started_at', 100 * 86400 );
		$this->assertSame( '', ZDZ_Test_Rpt_Rules::ahead() );
		ZDZ_Test_Rpt::aged( 'P1', 'started_at', 181 * 86400 );
		$this->assertSame( 'P1', ZDZ_Test_Rpt_Rules::ahead() );
		$this->run_with( 'P1', array( new WP_Error( 'zdz_llm_unreachable', '' ) ) );
		ZDZ_Test_Rpt::aged( 'P1', 'started_at', 90000 );
		$this->assertSame( array( '4', '' ), array( $this->row( 'P1' )['tries'], ZDZ_Test_Rpt_Rules::ahead() ), 'one, and then left alone again' );
	}
}
