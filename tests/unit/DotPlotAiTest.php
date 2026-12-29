<?php
/**
 * A dot plot asked for in words: the question goes to the site's Ai with a customer in it coded, or to the model gateway
 * where that is all a site has; the plot that is proposed is checked like any other; a failure is said, three in a row
 * pause it, and one person asks so many times an hour.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
require_once __DIR__ . '/support/dotplot-app.php';

final class DotPlotAiTest extends Zdz_Road_Case {

	const PLOT = '{"rows":"party","marks":["visits"],"window":{"last":28},"draw":"density","title":"Visits","sort":{"by":"total","dir":"desc"},"sql":"x"}';

	/** @var array */
	private $roles;

	protected function setUp(): void {
		parent::setUp();
		$this->roles = $GLOBALS['zdz_test_user_roles'] ?? array();
		$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'administrator' ) );
		$GLOBALS['zdz_test_transients'] = $GLOBALS['zdz_test_transients'] ?? array();
		$GLOBALS['zdz_test_filters'][ ZDZ_Report_Sources::SOURCES_FILTER ] = static function () {
			$count = array( 'count' => static function () { return array( 'rows' => array() ); } );
			return array(
				array( 'key' => 'visits', 'label' => 'Visits', 'entities' => array( 'party' ), 'marks' => $count ),
				array( 'key' => 'pay', 'label' => 'Pay settled', 'entities' => array( 'party' ), 'money_class' => true, 'marks' => $count ),
			);
		};
		ZDP_Marks::flush();
		ZDP_Rows::flush();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_user_roles'] = $this->roles;
		foreach ( array_keys( $GLOBALS['zdz_test_transients'] ?? array() ) as $k ) {
			if ( 0 === strpos( $k, 'zdp_said_' ) ) {
				unset( $GLOBALS['zdz_test_transients'][ $k ] );
			}
		}
		foreach ( array( 'fails', 'until', 'auth401' ) as $k ) {
			unset( $GLOBALS['zdz_test_options'][ 'zdz_breaker_' . ZDP_Ai::SERVICE . '_' . $k ] );
		}
		parent::tearDown();
		ZDP_Marks::flush();
		ZDP_Rows::flush();
	}

	public function test_the_question_is_coded_on_both_roads(): void {
		$this->with_router();
		$this->provider( array( ZDZ_LLM_Fake::answer( self::PLOT ) ) );
		$r = ZDP_Ai::plan( 'Visits to Alex Example in January', 1 );
		$this->assertIsArray( $r, is_object( $r ) ? $r->get_error_message() : '' );
		$this->assertSame( array( 'party', array( 'visits' ), array( 'last' => 28 ), 'density', 'Visits' ), array( $r['rows'], $r['marks'], $r['window'], $r['draw'], $r['title'] ) );
		$this->assertArrayNotHasKey( 'sql', $r, 'what is no field of a plot goes no further' );
		$sent = self::words_of( $this->router->fake->requests[0] );
		$this->assertStringNotContainsString( 'Alex', $sent );
		$this->assertStringContainsString( 'mark visits: Visits', $sent );

		unset( $GLOBALS['zdz_test_options']['zdz_model_slot_llm_primary'], $GLOBALS['zdz_test_options']['zdz_llm_budgets'] );
		$GLOBALS['zdz_test_options']['zdz_model_slot_report'] = self::GATEWAY;
		$this->gw->script = array( Zdz_Road_Gateway::ok( self::PLOT ) );
		$r = ZDP_Ai::plan( 'Visits to Alex Example in January', 1 );
		$this->assertIsArray( $r, is_object( $r ) ? $r->get_error_message() : '' );
		$this->assertStringNotContainsString( 'Alex', self::words_at_gateway( $this->gw->sent[0] ) );
		$this->assertSame( array( 'dotplot', 'dotplot' ), array_column( $this->rows(), 'caller' ) );
	}

	public function test_a_mark_somebody_may_not_see_is_not_named_to_the_ai(): void {
		$this->with_router();
		$this->provider( array( ZDZ_LLM_Fake::answer( self::PLOT ) ) );
		ZDP_Ai::plan( 'Visits', 1 );
		$money = ZDP_Access::of( 1 )['money'];
		$this->assertSame( $money, false !== strpos( self::words_of( $this->router->fake->requests[0] ), 'Pay settled' ) );
	}

	public function test_what_is_not_there_is_said_with_what_is(): void {
		$this->with_router();
		$this->provider( array( ZDZ_LLM_Fake::answer( '{"miss":"There is nothing about rain."}' ), ZDZ_LLM_Fake::answer( '{"rows":"party","marks":["rain"]}' ), ZDZ_LLM_Fake::answer( 'no idea' ) ) );
		$this->assertStringStartsWith( 'There is nothing about rain. You can plot: Visits', ZDP_Ai::plan( 'Rain by day', 1 )->get_error_message() );
		$this->assertStringContainsString( 'called “rain”', ZDP_Ai::plan( 'Rain by day', 1 )->get_error_message(), 'what it made up is refused' );
		$this->assertStringContainsString( 'could not be turned into a plot', ZDP_Ai::plan( 'Rain by day', 1 )->get_error_message() );
	}

	/** A word where a list belongs, a list where a word belongs: a plot, or a sentence that says why there is none; never an error page. */
	public function test_an_answer_of_an_odd_shape_is_a_plot_or_a_sentence(): void {
		$good = json_decode( self::PLOT, true );
		foreach ( array_merge( ZDP_Spec::FIELDS, array( 'miss' ) ) as $field ) {
			foreach ( array( 'day', '', 7, -1, 1.5, true, null, array(), array( 'day' ), array( array( 'day' ) ), array( 'entity' => array( 'x' ) ), array( 'last' => array( 1 ), 'by' => array( 1 ), 'dir' => array( 1 ) ), array( 'from' => array(), 'to' => 'x' ) ) as $odd ) {
				$this->with_router();
				$this->provider( array( ZDZ_LLM_Fake::answer( (string) json_encode( array( $field => $odd ) + $good ) ) ) );
				$GLOBALS['zdz_test_transients'] = array();
				$r = ZDP_Ai::plan( 'Visits by day', 1 );
				$this->assertTrue( is_array( $r ) ? array( 'party' ) === array( $r['rows'] ) : '' !== $r->get_error_message(), $field . ' ' . json_encode( $odd ) );
			}
		}
	}

	public function test_a_failure_is_said(): void {
		$this->assertSame( 'off', ZDP_Ai::availability( 1 )['state'] );
		$this->assertSame( 'zdp_ai_off', ZDP_Ai::plan( 'Visits in January', 1 )->get_error_code() );
		$this->with_router( 0 );
		$r = ZDP_Ai::plan( 'Visits in January', 1 );
		$this->assertStringContainsString( 'budget for this month is used up', $r->get_error_message() );
		$this->assertSame( 'ready', ZDP_Ai::availability( 1 )['state'], 'a used-up budget is not an Ai that is down' );
	}

	public function test_three_failures_pause_it_until_somebody_asks_again(): void {
		$this->with_router();
		$road = ZDZ_LLM_Road::$router;
		ZDZ_LLM_Road::$router = static function () { return new WP_Error( 'x', 'The Ai is busy.', array( 'kind' => 'overloaded' ) ); };
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'ready', ZDP_Ai::availability( 1 )['state'] );
			$this->assertSame( 'zdp_ai', ZDP_Ai::plan( 'Visits', 1 )->get_error_code() );
		}
		$this->assertSame( array( 'paused', 15 ), array( ZDP_Ai::availability( 1 )['state'], ZDP_Ai::availability( 1 )['minutes'] ) );
		$this->assertSame( 'zdp_ai_paused', ZDP_Ai::plan( 'Visits', 1 )->get_error_code() );
		ZDP_Ai::retry();
		ZDZ_LLM_Road::$router = $road;
		$this->provider( array( ZDZ_LLM_Fake::answer( self::PLOT ) ) );
		$this->assertIsArray( ZDP_Ai::plan( 'Visits', 1 ) );
	}

	public function test_so_many_an_hour(): void {
		$this->with_router();
		$GLOBALS['zdz_test_filters']['zdz_dotplot_hourly'] = static function () { return 2; };
		$this->provider( array( ZDZ_LLM_Fake::answer( self::PLOT ), ZDZ_LLM_Fake::answer( self::PLOT ), ZDZ_LLM_Fake::answer( self::PLOT ) ) );
		$this->assertIsArray( ZDP_Ai::plan( 'Visits', 1 ) );
		$this->assertInstanceOf( WP_Error::class, ZDP_Ai::plan( '  ', 1 ), 'nothing said costs nothing' );
		$this->assertIsArray( ZDP_Ai::plan( 'Visits', 1 ) );
		$this->assertSame( 'zdp_often', ZDP_Ai::plan( 'Visits', 1 )->get_error_code() );
	}
}
