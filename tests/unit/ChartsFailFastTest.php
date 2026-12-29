<?php
/**
 * A hub that is asleep costs whoever asks one wait, not one for each chart, and an account in Privacy View gets nothing
 * from the doors Charts already had:
 *
 *   - charts.run (a chart, a recipe) and the assistant's word lists ask nothing for five minutes after a hub did not
 *     answer, and say what a failed call says; an answer clears it, a refusal is still that refusal, territories still
 *     answer, and a kept word list is still used;
 *   - the five minutes are the ones charts.records and charts.prospect keep;
 *   - charts.run, charts.survey and the canvassing apps' lookups refuse an account in Privacy View, named or signed in,
 *     before the hub is asked.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';
foreach ( array( 'prospect', 'chat-bridge', 'prospect-verb', 'records-verb', 'survey-verb', 'local', 'territories' ) as $zdz_test_ff_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-' . $zdz_test_ff_f . '.php';
}
if ( ! defined( 'ZCH_VERSION' ) ) {
	define( 'ZCH_VERSION', '0' );
}

final class ChartsFailFastTest extends TestCase {

	const JOBS = array( 'measure' => 'jobs', 'periods' => array( '2025' ) );

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;

	protected function setUp(): void {
		$this->hub = new ZDZ_Test_Doors_Hub( array( $this, 'answer' ), array( 'survey' => array( 'mode' => 'on' ) ) );
		zdz_test_doors_start( $this->hub );
		$all = array_fill_keys( ZCH_Access::KEYS, 'allow' );
		$GLOBALS['zdz_test_filters']['zch_role_defaults'] = function ( $d ) use ( $all ) {
			return array( 'administrator' => $all, 'zdz_owner' => $all, 'zdz_sales' => array( 'charts_access' => 'allow' ) ) + $d;
		};
		$GLOBALS['zdz_test_user_meta'][1]['zdz_user_initials'] = 'AB';
		$GLOBALS['zdz_test_user_meta'][2]['zdz_user_initials'] = 'CD';
		ZCH_Store::$settings = array( 'bot_totals' => true, 'bot_records' => true );
	}
	protected function tearDown(): void {
		zdz_test_doors_stop();
		if ( class_exists( 'ZDZ_Capabilities' ) ) {
			ZDZ_Capabilities::flush();
		}
	}

	public function answer( string $op, array $body ): array {
		if ( 'vocab' === $op ) {
			return array( 'ok' => true, 'data' => array( 'spec2' => array( 'measures' => array( 'jobs' ), 'splits' => array( 'area' ) ), 'areas' => array( 'Northtown' ) ) );
		}
		$spec = $body['spec'] ?? array();
		if ( isset( $spec['prospect'] ) ) {
			return array( 'ok' => true, 'data' => array( 'status' => 'prospect', 'spec' => $spec, 'result' => array( 'title' => 'Where to canvass', 'rows' => array() ) ) );
		}
		if ( isset( $spec['place'] ) ) {
			return array( 'ok' => true, 'data' => array( 'status' => 'place', 'result' => array( 'zip' => '12345', 'town' => 'Northtown' ) ) );
		}
		return array( 'ok' => true, 'data' => array( 'status' => 'chart', 'spec' => array( 'measure' => 'jobs' ), 'result' => array( 'columns' => array( 'period', 'value' ), 'rows' => array( array( '2025', 12 ) ) ) ) );
	}
	private function run_chart( array $spec = self::JOBS, int $uid = 1, bool $kiosk = false ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZCH_Chat_Bridge::run_for_chat( array( 'spec' => $spec, 'user_id' => $uid, 'requesting_user_id' => $uid, 'is_kiosk' => $kiosk ) );
	}
	private function lists( int $uid = 1 ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZCH_Chat_Bridge::vocab_for_chat( $uid );
	}
	private function failed_ago( int $s ): void { $GLOBALS['zdz_test_options']['zch_last_fail'] = time() - $s; }

	public function test_a_sleeping_hub_costs_a_chat_turn_one_wait(): void {
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$first             = $this->run_chart();
		$this->assertSame( array( false, 'hub_unavailable', 'Charts did not answer (hub_unavailable).' ), array( $first['success'], $first['error'], $first['message'] ) );
		foreach ( array( '2022', '2023', '2024' ) as $y ) {
			$this->assertSame( $first, $this->run_chart( array( 'measure' => 'jobs', 'periods' => array( $y ) ) ), 'the very same answer, at once' );
		}
		$this->assertSame( $first, $this->run_chart( array( 'prospect' => array( 'product' => 'x' ) ) ) );
		$this->assertSame( array(), $this->lists() );
		$this->assertCount( 1, $this->hub->calls );
		$this->assertSame( array(), $GLOBALS['zdz_test_transients'], 'no empty list is kept' );
	}

	public function test_after_five_minutes_it_is_asked_again_and_an_answer_clears_it(): void {
		foreach ( array( array( 'run_chart' ), array( 'run_chart', array( 'prospect' => array( 'product' => 'x' ) ) ), array( 'lists' ) ) as $ask ) {
			$what                           = array_shift( $ask );
			$GLOBALS['zdz_test_transients'] = array();
			$this->failed_ago( 299 );
			$n = count( $this->hub->calls );
			$this->$what( ...$ask );
			$this->assertCount( $n, $this->hub->calls, $what );
			$this->failed_ago( 301 );
			$this->$what( ...$ask );
			$this->assertCount( $n + 1, $this->hub->calls );
			$this->assertArrayNotHasKey( 'zch_last_fail', $GLOBALS['zdz_test_options'] );
		}
		$this->failed_ago( -600 );
		$this->assertTrue( $this->run_chart()['success'], 'a time from the future counts for nothing' );
	}

	public function test_the_word_lists_remember_a_hub_that_did_not_answer(): void {
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$this->assertSame( array(), $this->lists() );
		$this->assertTrue( ZCH_Hub_Client::backed_off() );
		$this->hub->answer           = zdz_test_doors_error( 'bad_request' );
		$GLOBALS['zdz_test_options'] = array();
		$this->assertSame( array(), $this->lists() );
		$this->assertFalse( ZCH_Hub_Client::backed_off(), 'a hub that refuses is awake' );
		$this->hub->answer = array( $this, 'answer' );
		$kept              = $this->lists();
		$this->assertSame( array( 'jobs' ), $kept['measures'] );
		$this->failed_ago( 10 );
		$this->assertSame( $kept, $this->lists(), 'a list kept while the hub was awake is still used' );
		$this->assertTrue( ZCH_Hub_Client::backed_off() );
	}

	public function test_a_refusal_is_still_that_refusal(): void {
		$this->failed_ago( 10 );
		$this->assertSame( 'kiosk', $this->run_chart( self::JOBS, 1, true )['reason'] );
		$this->assertSame( 'charts_access', $this->run_chart( self::JOBS, 4 )['reason'], 'nobody without Charts hears about the hub' );
		$this->assertSame( 'charts_access', $this->run_chart( array( 'prospect' => array( 'product' => 'x' ) ), 4 )['reason'] );
		$this->assertSame( 'money', $this->run_chart( array( 'measure' => 'revenue' ), 2 )['reason'] );
		$this->assertSame( 'bad_spec', $this->run_chart( array() )['error'] );
		$this->assertNotSame( 'hub_unavailable', $this->run_chart( array( 'territories' => array( 'who' => 'me' ) ) )['error'] ?? '', 'territories need no hub' );
		ZCH_Store::$settings = array( 'bot_totals' => false );
		$this->assertSame( 'bot_totals', $this->run_chart()['reason'] );
		ZCH_Store::$settings     = array( 'bot_totals' => true );
		ZCH_Hub_Client::$instead = false;
		$this->assertSame( ZCH_Config::local_message(), $this->run_chart()['message'], 'no hub connected: said as before' );
		$this->assertCount( 0, $this->hub->calls );
	}

	public function test_the_five_minutes_are_shared(): void {
		$this->assertSame( array( 300, 300 ), array( ZCH_Records_Verb::BACKOFF_S, ZCH_Prospect_Verb::BACKOFF_S ) );
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$this->run_chart();
		$this->assertNull( ZCH_Prospect::street_facts( null, array( array( 'name' => 'Sample St' ) ), null, 1 ) );
		$this->assertCount( 1, $this->hub->calls, 'a street lookup does not wait after a chart did' );
	}

	/** What a place is like, on the wire between the hub and this site: both sides' names (hub/tests/test_import_ops.py has the other). */
	public function test_what_the_hub_says_of_a_place(): void {
		$says = function ( array $result ) {
			$this->hub->answer = function () use ( $result ) { return array( 'ok' => true, 'data' => array( 'status' => 'place', 'result' => $result ) ); };
			return ZCH_Local::lookup( null, 'place', array( 'lat' => 10.0, 'lng' => 20.0 ), 1 );
		};
		$p = $says( array( 'zip' => '12345', 'zip_facts' => array( 'hazard_top_pct' => 40.0 ), 'past_events' => 2, 'hazard_year' => 2010, 'miles_to_coast' => 1.5 ) );
		$this->assertSame( array( 2, 2010, 1.5, array( 'hazard_top_pct' => 40.0 ) ), array( $p['past_events'], $p['hazard_year'], $p['miles_to_coast'], $p['zip_facts'] ) );
		$p = $says( array( 'zip' => '12345', 'a_name_of_another_hub' => 2 ) );
		$this->assertSame( array( '12345', null, null ), array( $p['zip'], $p['past_events'], $p['hazard_year'] ), 'a name this site does not know is no error' );
		$this->assertArrayNotHasKey( 'a_name_of_another_hub', $p );
	}

	public function test_an_account_in_privacy_view_gets_nothing_from_the_doors_charts_already_had(): void {
		$place = array( 'lat' => 10.0, 'lng' => 20.0 );
		$this->assertSame( 'Northtown', ZCH_Local::lookup( null, 'place', $place, 1 )['town'] );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertTrue( ZCH_Survey_Verb::from_capability( array( 'user_id' => 1, 'action' => 'status' ) )['success'] );
		$n = $this->hub->spoken();
		foreach ( array( array( 3, 3 ), array( 3, 1 ), array( 1, 3 ) ) as list( $named, $signed_in ) ) {
			$GLOBALS['zdz_test_current_user'] = $signed_in;
			$who                              = "named $named, signed in $signed_in";
			foreach ( array( self::JOBS, array( 'prospect' => array( 'product' => 'x' ) ), array( 'territories' => array( 'who' => 'all' ) ) ) as $spec ) {
				$r = ZCH_Chat_Bridge::run_for_chat( array( 'spec' => $spec, 'user_id' => $named ) );
				$this->assertSame( array( true, 'charts_access' ), array( $r['denied'], $r['reason'] ), $who );
			}
			$r = ZCH_Survey_Verb::from_capability( array( 'user_id' => $named, 'action' => 'status' ) );
			$this->assertSame( array( true, 'privacy_view', 'Not available at this access level' ), array( $r['denied'], $r['reason'], $r['message'] ), $who );
			$this->assertNull( ZCH_Local::lookup( null, 'place', $place, $named ), $who );
			$this->assertSame( 'kept', ZCH_Prospect::street_facts( 'kept', array( array( 'name' => 'Sample St' ) ), null, $named ), $who );
		}
		$this->assertSame( array(), ZCH_Chat_Bridge::vocab_for_chat( 3 ) );
		$this->assertSame( $n, $this->hub->spoken() );
	}

	public function test_another_hub_is_asked_afresh(): void {
		foreach ( ZCH_Door::MEMORY as $k ) {
			$GLOBALS['zdz_test_options'][ $k ] = time();
		}
		$GLOBALS['zdz_test_options']['zch_settings'] = array();
		ZCH_Door::forget();
		$this->assertSame( array( 'zch_settings' ), array_keys( $GLOBALS['zdz_test_options'] ) );
		$src = '';
		foreach ( array( 'door', 'notes', 'photos', 'pv', 'see', 'agg', 'local', 'hub-client' ) as $f ) {
			$src .= file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-' . $f . '.php' );
		}
		preg_match_all( "/(?:rest|resting|wake|get_option|update_option)\( '(zch_[a-z_]+)'/", $src, $m );
		$this->assertSame( array(), array_diff( array_unique( $m[1] ), ZCH_Door::MEMORY, array( 'zch_hub' ) ), 'every memory of a hub is on the list' );
	}
}
