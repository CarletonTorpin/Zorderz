<?php
/**
 * Who reads a job's notes, with what, for how long, and what is said when nobody can.
 *
 *   - the router reads first, with customer details coded; the gateway reads the same words by itself when the router
 *     gives nothing, for any reason, inside the same deadline;
 *   - no coder, or a broken one: nothing is sent to anyone;
 *   - only codes that were sent are read back;
 *   - a failure names its real reason, never the service's own words; the log holds code words and numbers only;
 *   - the lines the Ai was not shown, and why, are the office's: anyone else is told only that there is something to ask.
 *
 * The router and the coder are the real ones, over a scripted provider; the gateway client is a stand-in (the real one:
 * PrepGatewayTest).
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';

final class PrepAiRoadsTest extends ZPrepAi_Case {

	const PRIMARY  = 'example-large-1';
	const QUICK    = 'example-small-1';
	const FALLBACK = 'example-large-0';

	const NOTE = "=== BASE MEASUREMENTS (primary block — source of truth for sizes) ===\n=== ZDZ Measurements - FULL MEASUREMENTS ===\n"
		. "Customer: Alex Example\nAddress: 1450 Example Avenue, Springfield, NY 10001\nPhone: (555) 555-0177\nEmail: alex@example.com\nEstimate #: 1001\n\n"
		. "-- LINE ITEMS (with measurements) --\n1. Corner-shelf bookcase - Shelf boards [36\" x 11.5\"] × 12\n2. Wall bookcase - Back panel [36\" x 72\"] × 3\n3. Bench - Round top [18\" x 18\"] × 5\n\nGate code 4821# at the side.\n\n"
		. "Spoke to Alex, wants one more bench and the Wall bookcases white.\n";

	const ROWS    = array( '3. Bench - Round top [18" x 18"] × 5', '2. Wall bookcase - Back panel [36" x 72"] × 3', 'wants one more bench and the Wall bookcases white.' );
	const PRIVATE_WORDS = array( 'Alex', '1450', 'Example Avenue', 'Springfield', '10001', '555-0177', 'alex@', '4821', '1001' );

	/** @var Zdz_Test_Router */
	private $r;
	/** @var ZDZ_LLM_Fake */
	private $provider;
	/** @var ZPrepAi_Gateway */
	private $gw;
	/** @var string what error_log() received */
	private $log;
	private $log_was;

	protected function business(): array {
		return array_merge( parent::business(), array(
			'zdz_model_slot_llm_primary'  => self::PRIMARY,
			'zdz_model_slot_llm_quick'    => self::QUICK,
			'zdz_model_slot_llm_fallback' => self::FALLBACK,
			'zdz_model_slot_prep_backup'  => 'example-fast-1',
			'zdz_llm_model_prices'        => array( self::PRIMARY => array( 3, 3.75, 6, 0.3, 15 ), self::QUICK => array( 1, 1.25, 2, 0.1, 5 ), self::FALLBACK => array( 6, 7.5, 12, 0.6, 30 ) ),
			'zdz_llm_budgets'             => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'           => ZDZ_LLM_Ledger::DB_VERSION,
			'zdz_core_anthropic_api_key'  => 'example-key',
			'zdz_core_anthropic_workspace_id' => 'example-workspace', // the key's own workspace: without it nothing is sent
		) );
	}

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['zdz_test_options']['zprep_settings']['ai_model'] = 'example-gateway-1';
		$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'administrator' ), 2 => array( 'zdz_tech' ), 5 => array( ZDZ_User_Roles::SHARED_DEVICE_ROLE ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->r             = new Zdz_Test_Router();
		$this->r->test_coder = $this->coder;
		$r                   = $this->r;
		ZDZ_LLM_Ledger::$now = static function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZPREP_AI::$router = static function ( $role, $req, $ctx ) use ( $r ) { return $r->handle( $role, $req, $ctx ); };
		ZPREP_AI::$clock  = static function () use ( $r ) { return $r->clock; };
		$this->gw         = new ZPrepAi_Gateway();
		$gw               = $this->gw;
		$gw->tick         = static function ( $s ) use ( $r ) { $r->clock += $s; };
		ZPREP_AI::$gateway = static function () use ( $gw ) { return $gw; };
		$this->provider( array() );
		$this->log     = (string) tempnam( sys_get_temp_dir(), 'zprepai' );
		$this->log_was = array( ini_get( 'log_errors' ), ini_get( 'error_log' ) );
		ini_set( 'log_errors', '1' );
		ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void {
		ini_set( 'log_errors', (string) $this->log_was[0] );
		ini_set( 'error_log', (string) $this->log_was[1] );
		@unlink( $this->log );
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		parent::tearDown();
	}

	/** Script the router's provider. */
	private function provider( array $answers ): void {
		$r              = $this->r;
		$this->provider = new ZDZ_LLM_Fake( $answers, array(), static function ( $s ) use ( $r ) { $r->clock += $s; } );
		$r->fake        = $this->provider;
	}

	/** A model's answer: two rows, and whatever stood for the customer's name and address where it was sent them. */
	private static function answer_to( string $sent ): string {
		$pick = static function ( string $label ) use ( $sent ): string {
			return preg_match( '/' . $label . ': (⟦[ce]:[A-Za-z0-9_\-]+⟧|\[private \d+\])/u', $sent, $m ) ? $m[1] : 'NOTHING-SENT';
		};
		return ZPREP_Parser::SENTINEL . "\n" . json_encode( array(
			'customer'     => array( 'name' => $pick( 'Customer' ), 'address' => $pick( 'Address' ) ),
			'measurements' => array(
				array( 'kind' => 'bench', 'qty' => 3, 'width_in' => 12, 'height_in' => 24, 'source_line' => '3. Bench bookcase - Panel [12" x 24"] × 2 @ $40.00' ),
				array( 'kind' => 'wall', 'qty' => 4, 'width_in' => 10, 'height_in' => 8, 'shape' => 'blob' ),
			),
		), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** Every word of a request to the provider: [ system, user ]. */
	private static function words_of( array $neutral ): array {
		$sys = is_array( $neutral['system'] ?? '' ) ? implode( '', array_map( static function ( $b ) { return is_array( $b ) ? (string) ( $b['text'] ?? '' ) : (string) $b; }, $neutral['system'] ) ) : (string) ( $neutral['system'] ?? '' );
		$usr = '';
		foreach ( $neutral['messages'] as $m ) {
			foreach ( (array) $m['content'] as $p ) {
				$usr .= (string) ( $p['text'] ?? '' );
			}
		}
		return array( $sys, $usr );
	}

	private static function good(): callable {
		return static function ( $neutral ) { return ZDZ_LLM_Fake::answer( self::answer_to( self::words_of( $neutral )[1] ), array(), 4 ); };
	}

	private static function error( string $kind, float $secs = 0.2 ): WP_Error {
		return new WP_Error( 'zdz_llm_x', 'the service said: Alex Example', array( 'status' => 0, 'kind' => $kind, 'secs' => $secs ) );
	}

	/** How hard it was told to think, without what the ledger is told ("_role", "_coded"). */
	private static function knobs( array $call ): array {
		return array_filter( $call['knobs'], static function ( $k ) { return '_' !== $k[0]; }, ARRAY_FILTER_USE_KEY );
	}

	private static function gw_good(): callable {
		return static function ( $user ) { return array( 'text' => self::answer_to( $user ), 'seconds' => 5.0 ); };
	}

	private function read( float $seconds = 52, string $note = self::NOTE ): ?array {
		return ZPREP_AI::read_notes( new ZPREP_Parser(), $note, 77, $this->r->clock + $seconds );
	}

	private function assertGoodRead( $out ): void {
		$this->assertIsArray( $out );
		$this->assertSame( array( 'Alex Example', '1450 Example Avenue, Springfield, NY 10001' ), array( $out['customer']['name'], $out['customer']['address'] ), 'the person at the screen gets the name and the address back' );
		$this->assertCount( 2, $out['measurements'] );
		$this->assertSame( array( 3, 'rectangle' ), array( $out['measurements'][0]['qty'], $out['measurements'][1]['shape'] ) );
		$this->assertStringNotContainsString( '$', $out['measurements'][0]['source_line'] );
	}

	/* ── the router first ───────────────────────────────────────────────── */

	public function test_the_router_reads_first_with_details_coded(): void {
		$this->assertSame( 'ready', ZPREP_AI::router_status() );
		$this->provider( array( self::good() ) );
		$out = $this->read();
		$this->assertGoodRead( $out );
		$this->assertCount( 1, $this->provider->requests );
		$this->assertSame( array(), $this->gw->calls );
		$req = $this->provider->requests[0];
		$this->assertSame( self::PRIMARY, $req['model'] );
		list( $sys, $usr ) = self::words_of( $req );
		$this->assertSame( array(), self::leaks( $usr, self::PRIVATE_WORDS ) );
		foreach ( self::ROWS as $row ) {
			$this->assertStringContainsString( $row, $usr );
		}
		$this->assertStringContainsString( 'PRIVATE DETAILS ARE CODED', $sys );
		$this->assertStringContainsString( 'You extract fabrication measurements', $sys );
		$this->assertStringStartsWith( ZPREP_Parser::NOTE_LEAD, $usr );
		$l = ZPREP_AI::last();
		$this->assertSame( array( 'notes', 'router', 'ok', '', true, 1 ), array( $l['what'], $l['via'], $l['router'], $l['gateway'], $l['coded'], $l['asks'] ) );
		$this->assertGreaterThanOrEqual( 2, $l['guarded'] );
		$s = ZPREP_AI::summary();
		$this->assertSame( array( false, '', '', 0 ), array( $s['backup'], $s['why'], $s['check'], $s['withheld'] ) );
		$this->assertStringContainsString( self::PRIMARY, $s['label'] );
		$this->assertStringContainsString( 'Customer details were coded.', $s['label'] );
	}

	/** The router is given the time of the request less what the backup needs; with no backup, nearly all of it. */
	public function test_the_time_the_router_is_given(): void {
		$ctx    = array();
		$sent   = array();
		$router = ZPREP_AI::$router;
		ZPREP_AI::$router = static function ( $role, $req, $c ) use ( &$ctx, &$sent, $router ) { $ctx[] = $c; $sent = array( $role ) + $req; return $router( $role, $req, $c ); };
		$this->provider( array( self::good(), self::good() ) );
		$at = $this->r->clock;
		$this->read( 52 );
		$this->assertEqualsWithDelta( 52 - ZPREP_AI::RESERVE_S, $ctx[0]['deadline'] - $at, 0.01 );
		$this->assertSame( array( 'prep', 1, true ), array( $ctx[0]['caller'], $ctx[0]['user_id'], $ctx[0]['primary_only'] ) );
		$this->assertSame( array( 'extract', true, ZPREP_AI::MAX_OUTPUT ), array( $sent[0], $sent['system_company'], $sent['max_output'] ), 'a piece named in Prep\'s own instructions is a piece, not a customer' );
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'road' => 'router' );
		$at = $this->r->clock;
		$this->read( 52 );
		$this->assertEqualsWithDelta( 50, $ctx[1]['deadline'] - $at, 0.01 );
	}

	/* ── the gateway, by itself ─────────────────────────────────────────── */

	public function test_the_gateway_reads_the_same_words_when_the_router_is_busy(): void {
		$this->provider( array( self::error( 'overloaded' ), self::error( 'overloaded' ), self::error( 'overloaded' ), self::error( 'overloaded' ), self::error( 'overloaded' ), self::error( 'overloaded' ) ) );
		$this->gw->script = array( self::gw_good() );
		$at  = $this->r->clock;
		$out = $this->read();
		$this->assertGoodRead( $out );
		$this->assertGreaterThanOrEqual( 2, count( $this->provider->requests ) );
		$this->assertCount( 1, $this->gw->calls );
		$c = $this->gw->calls[0];
		$this->assertSame( array(), self::leaks( $c['user'], self::PRIVATE_WORDS ) );
		list( $sys, $usr ) = self::words_of( $this->provider->requests[0] );
		$this->assertSame( self::flat( $usr ), self::flat( $c['user'] ), 'both roads are sent the same words, codes apart' );
		$this->assertSame( self::flat( $sys ), self::flat( $c['system'] ) );
		$this->assertLessThanOrEqual( 52.0, $this->r->clock - $at );
		$l = ZPREP_AI::last();
		$this->assertSame( array( 'gateway', 'busy', 'ok', true ), array( $l['via'], $l['router'], $l['gateway'], $l['coded'] ) );
		$s = ZPREP_AI::summary();
		$this->assertTrue( $s['backup'] );
		$this->assertSame( 'busy', $s['why'] );
		$this->assertStringContainsString( 'Read by the backup', $s['label'] );
		$this->assertStringContainsString( 'is busy right now', $s['label'] );
	}

	/** Every way the router gives nothing leads to the gateway, and the read is used. */
	public function test_every_failure_of_the_router_leads_to_the_gateway(): void {
		$cases = array(
			'its key is refused'               => array( array( self::error( 'auth' ) ), 'key', 1 ),
			'it cannot be reached'             => array( array_fill( 0, 8, self::error( 'network' ) ), 'net', null ),
			'it answers too late'              => array( array( self::error( 'network', 40 ) ), 'slow', null ),
			'its answer is cut off'            => array( array( static function ( $n ) { return array( 'stop' => 'max_tokens' ) + ZDZ_LLM_Fake::answer( self::answer_to( self::words_of( $n )[1] ) ); } ), 'bad', 1 ),
			'its answer is not what was asked' => array( array( ZDZ_LLM_Fake::answer( 'I could not find any measurements, sorry.' ) ), 'bad', 1 ),
			'its answer is empty'              => array( array( ZDZ_LLM_Fake::answer( '  ' ) ), 'bad', null ),
		);
		$bad = array();
		foreach ( $cases as $name => $c ) {
			$this->provider( $c[0] );
			$this->gw->script = array( self::gw_good(), self::gw_good() );
			$this->gw->calls  = array();
			$out = $this->read();
			$l   = ZPREP_AI::last();
			if ( ! is_array( $out ) || 'gateway' !== $l['via'] || $c[1] !== $l['router'] || 1 !== count( $this->gw->calls ) || ( null !== $c[2] && $c[2] !== count( $this->provider->requests ) ) ) {
				$bad[ $name ] = array( $l, count( $this->provider->requests ), count( $this->gw->calls ) );
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** Busy or unreachable: the router is asked once more under its own rule, so its fallback model can read. */
	public function test_the_router_is_asked_again_under_its_own_rule(): void {
		$pins   = array();
		$router = ZPREP_AI::$router;
		ZPREP_AI::$router = static function ( $role, $req, $c ) use ( &$pins, $router ) {
			$pins[] = ! empty( $c['primary_only'] );
			return 1 === count( $pins ) ? self::error( 'overloaded' ) : $router( $role, $req, $c );
		};
		$this->provider( array( self::good() ) );
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array( true, false ), $pins );
		$this->assertSame( array(), $this->gw->calls, 'the gateway is not needed' );
		$this->assertSame( 'router', ZPREP_AI::last()['via'] );

		$this->assertSame( 'pinned', ZPREP_AI::router_kind( new WP_Error( 'zdz_llm_primary_only', 'x', array( 'kind' => 'refused_primary_only' ) ), 0.1, 43.0 ) );
	}

	/** A business that points this kind of read at another provider: the router's own rule from the start, and no refusal is counted on the Ai usage page. */
	public function test_a_read_pointed_at_another_provider_is_asked_once_under_the_routers_own_rule(): void {
		$GLOBALS['zdz_test_options']['zdz_llm_role_overrides'] = array( 'extract' => array( 'provider' => 'poe', 'poe_model' => 'example-roster-1' ) );
		unset( $GLOBALS['zdz_test_options']['zdz_core_anthropic_api_key'], $GLOBALS['zdz_test_options']['zdz_core_anthropic_workspace_id'], $GLOBALS['zdz_test_options']['zdz_model_slot_llm_primary'] );
		$this->assertSame( 'no-model', ZPREP_AI::router_status(), 'that provider has no model here yet' );
		$GLOBALS['zdz_test_filters']['zdz_model_choices'] = static function () { return array( 'example-roster-1' ); };
		$this->assertSame( 'ready', ZPREP_AI::router_status(), 'the site\'s own key and model are not needed for it' );
		$pins   = array();
		$router = ZPREP_AI::$router;
		ZPREP_AI::$router = static function ( $role, $req, $c ) use ( &$pins, $router ) {
			$pins[] = array( $role, ! empty( $c['primary_only'] ) );
			return $router( $role, $req, $c );
		};
		$this->provider( array( self::good(), ZDZ_LLM_Fake::answer( 'PONG', array(), 2 ) ) );
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array( array( 'extract', false ) ), $pins );
		$this->assertSame( array( 1, 'router' ), array( ZPREP_AI::last()['asks'], ZPREP_AI::last()['via'] ) );
		$this->assertStringContainsString( 'answered in 2.0 s', ZPREP_AI::test()['message'], 'the test button asks as a read does' );
		$this->assertSame( array( 'extract', false ), $pins[1] );
	}

	/** What the site's own key still needs is said on the settings page, and the router is not asked until it is there. */
	public function test_a_router_that_is_half_set_up_is_not_asked(): void {
		foreach ( array(
			'no-model'     => array( 'zdz_model_slot_llm_primary', 'it has no model yet (Zorderz → Ai usage)' ),
			'no-key'       => array( 'zdz_core_anthropic_api_key', 'its key is not set (Zorderz → Credentials)' ),
			'no-workspace' => array( 'zdz_core_anthropic_workspace_id', 'the workspace its key belongs to is not set (Zorderz → Credentials)' ),
			'no-prices'    => array( 'zdz_llm_model_prices', 'its model has no prices yet (Zorderz → Ai usage)' ),
			'no-budget'    => array( 'zdz_llm_budgets', 'it has no monthly budget yet (Zorderz → Ai usage)' ),
		) as $status => $missing ) {
			$kept = $GLOBALS['zdz_test_options'][ $missing[0] ];
			unset( $GLOBALS['zdz_test_options'][ $missing[0] ] );
			$this->assertSame( $status, ZPREP_AI::router_status() );
			$this->assertStringContainsString( 'The model gateway reads', ZPREP_AI::road_label(), $status );
			$this->assertStringContainsString( $missing[1], ZPREP_AI::road_label(), $status );
			$this->gw->script = array( self::gw_good() );
			$this->assertGoodRead( $this->read() );
			$this->assertSame( array( 'off', 'gateway', 1 ), array( ZPREP_AI::last()['router'], ZPREP_AI::last()['via'], ZPREP_AI::last()['asks'] ), $status );
			$GLOBALS['zdz_test_options'][ $missing[0] ] = $kept;
		}
		$this->assertSame( array(), $this->provider->requests );
		$this->assertSame( 'ready', ZPREP_AI::router_status() );
	}

	public function test_a_spent_budget_and_the_shared_device_leave_the_gateway(): void {
		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array( 'app' => 0, 'all' => 0 );
		$this->provider( array( self::good() ) );
		$this->gw->script = array( self::gw_good() );
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array(), $this->provider->requests, 'nothing reached the router\'s provider' );
		$this->assertSame( 'budget', ZPREP_AI::last()['router'] );

		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array( 'app' => 10, 'all' => 12 );
		$GLOBALS['zdz_test_current_user']               = 5;
		$this->gw->script = array( self::gw_good() );
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array(), $this->provider->requests );
		$this->assertSame( 'kiosk', ZPREP_AI::last()['router'] );
		$this->assertSame( array(), self::leaks( $this->gw->calls[1]['user'], self::PRIVATE_WORDS ) );
	}

	/** A code the model was never given opens nothing for anyone. */
	public function test_only_codes_that_were_sent_are_read_back(): void {
		$this->provider( array( self::error( 'auth' ) ) );
		$other            = ZPREP_Reader_Codes::code( $this->coder, "Mrs. Riley Wall, 77 Other Street\n" );
		$this->gw->script = array( static function () use ( $other ) {
			return ZPREP_Parser::SENTINEL . "\n" . json_encode( array( 'customer' => array( 'name' => '⟦c:901⟧', 'address' => trim( $other ), 'phone' => '[private 99]' ), 'measurements' => array( array( 'kind' => 'bench', 'qty' => 1 ) ) ), JSON_UNESCAPED_UNICODE );
		} );
		$out  = $this->read();
		$json = (string) json_encode( $out, JSON_UNESCAPED_UNICODE );
		$this->assertSame( 'Robin Bench', $this->coder->decode( '⟦c:901⟧', true ), 'a code this site can read' );
		foreach ( array( 'Robin', 'Riley', '77 Other' ) as $w ) {
			$this->assertStringNotContainsString( $w, $json );
		}
		$this->assertSame( array( 'a customer', '[private 99]' ), array( $out['customer']['name'], $out['customer']['phone'] ) );
	}

	/* ── time ───────────────────────────────────────────────────────────── */

	public function test_little_time_goes_to_the_fast_model_and_none_to_nobody(): void {
		$this->gw->script = array( self::gw_good() );
		$this->assertGoodRead( $this->read( 15 ) );
		$this->assertSame( array(), $this->provider->requests, 'too little for the router' );
		$this->assertSame( array( 'notime', 'example-fast-1', array( 'thinking_level' => 'low' ), 13.0 ), array( ZPREP_AI::last()['router'], $this->gw->calls[0]['model'], self::knobs( $this->gw->calls[0] ), $this->gw->calls[0]['seconds'] ) );

		$this->gw->calls = array();
		$this->assertNull( $this->read( 5 ) );
		$this->assertSame( array(), $this->gw->calls );
		$this->assertSame( array( 'notime', 'notime' ), array( ZPREP_AI::last()['router'], ZPREP_AI::last()['gateway'] ) );
		$this->assertSame( 'The Ai could not read the notes in time. Tap Reload to try again.', ZPREP_AI::failure_message() );

		// the router used its time up: the reserve is the fast model's
		$this->provider( array( self::error( 'network', 43 ) ) );
		$this->gw->script = array( self::gw_good() );
		$at               = $this->r->clock;
		$this->assertGoodRead( $this->read( 52 ) );
		$this->assertSame( array( 'slow', 'example-fast-1' ), array( ZPREP_AI::last()['router'], $this->gw->calls[0]['model'] ) );
		$this->assertLessThanOrEqual( 7.0, $this->gw->calls[0]['seconds'] );
		$this->assertLessThanOrEqual( 52.0, $this->r->clock - $at );
	}

	/** A site with only a gateway: the model it is set to reads as before, then the backup with what is left; both coded, inside the deadline. */
	public function test_a_site_with_only_a_gateway(): void {
		unset( $GLOBALS['zdz_test_options']['zdz_llm_budgets'] );
		$this->assertSame( 'no-budget', ZPREP_AI::router_status() );
		$this->gw->script = array( self::gw_good() );
		$this->assertGoodRead( $this->read() );
		$c = $this->gw->calls[0];
		$this->assertSame( array( 'example-gateway-1', array( 'output_effort' => 'max', 'thinking_budget' => 8192 ), 34.0 ), array( $c['model'], self::knobs( $c ), $c['seconds'] ) );
		$this->assertSame( 'extract', $c['knobs']['_role'], 'the ledger is told what kind of call it was' );
		$this->assertGreaterThan( 0, $c['knobs']['_coded'], 'and how many details went as codes' );
		$s = ZPREP_AI::summary();
		$this->assertSame( array( 'gateway', false, '' ), array( $s['via'], $s['backup'], $s['why'] ), 'it is the reader, not a backup' );
		$this->assertStringContainsString( 'Read by the gateway', $s['label'] );
		$this->assertSame( array(), $this->provider->requests );

		$this->gw->calls  = array();
		$this->gw->script = array( array( 'kind' => 'slow', 'seconds' => 34.0 ), self::gw_good() );
		$at               = $this->r->clock;
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array( 'example-gateway-1', 'example-fast-1' ), array_column( $this->gw->calls, 'model' ) );
		$this->assertSame( 16.0, $this->gw->calls[1]['seconds'] );
		$this->assertSame( array(), self::leaks( $this->gw->calls[0]['user'] . $this->gw->calls[1]['user'], self::PRIVATE_WORDS ) );
		$this->assertLessThanOrEqual( 52.0, $this->r->clock - $at );

		// a refused key: another model would hear the same
		$this->gw->calls  = array();
		$this->gw->script = array( array( 'kind' => 'key', 'status' => 401 ), self::gw_good() );
		$this->assertNull( $this->read() );
		$this->assertCount( 1, $this->gw->calls );
		$this->assertSame( 'The Ai could not read the notes: it refused the site’s key. An administrator can check Zorderz → Credentials. Tap Reload to try again.', ZPREP_AI::failure_message() );

		// no backup model of its own: the one model gets all the time
		unset( $GLOBALS['zdz_test_options']['zdz_model_slot_prep_backup'] );
		$this->gw->calls  = array();
		$this->gw->script = array( self::gw_good() );
		$this->read();
		$this->assertSame( 50.0, $this->gw->calls[0]['seconds'] );
		$GLOBALS['zdz_test_filters']['zdz_model_fallback'] = static function () { return array( 'example-gateway-1' => 'example-registry-2' ); };
		$this->assertSame( 'example-registry-2', ZPREP_AI::backup_model( 'example-gateway-1' ), 'the registry\'s own fallback stands behind it' );
	}

	/** One road only, by setting or by filter. */
	public function test_a_business_may_use_one_road_only(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'road' => 'gateway' );
		$this->provider( array( self::good() ) );
		$this->gw->script = array( self::gw_good(), self::gw_good() );
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array( 'off', array() ), array( ZPREP_AI::router_status(), $this->provider->requests ) );
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array();
		$GLOBALS['zdz_test_filters']['zprep_ai_router_first'] = static function () { return false; };
		$this->assertGoodRead( $this->read() );
		$this->assertSame( array(), $this->provider->requests );

		unset( $GLOBALS['zdz_test_filters']['zprep_ai_router_first'] );
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'road' => 'router' );
		$this->provider( array( self::error( 'auth' ) ) );
		$this->gw->calls = array();
		$this->assertNull( $this->read() );
		$this->assertSame( array(), $this->gw->calls );
		$this->assertSame( 'The Ai could not read the notes: it refused the site’s key. An administrator can check Zorderz → Credentials. Tap Reload to try again.', ZPREP_AI::failure_message() );
	}

	public function test_a_pasted_cut_list_takes_the_same_roads(): void {
		$this->provider( array( self::good() ) );
		$out = ZPREP_AI::read_cut_list( new ZPREP_Parser(), "Remake for Alex Example, 1450 Example Avenue\n2 Bench 12 x 24 black\n23 corner-shelf 10 x 30\n", $this->r->clock + 55 );
		$this->assertIsArray( $out );
		$usr = self::words_of( $this->provider->requests[0] )[1];
		$this->assertSame( array(), self::leaks( $usr, array( 'Alex', '1450', 'Example' ) ) );
		$this->assertStringContainsString( '2 Bench 12 x 24 black', $usr );
		$this->assertSame( 'remake', ZPREP_AI::last()['what'] );
		$this->provider( array( self::error( 'auth' ) ) );
		$this->gw->script = array( array( 'kind' => 'points' ) );
		$this->assertNull( ZPREP_AI::read_cut_list( new ZPREP_Parser(), '2 Bench 12 x 24', $this->r->clock + 55 ) );
		$this->assertStringContainsString( 'add the pieces by hand below.', ZPREP_AI::failure_message( 'the cut list', 'Try again, or add the pieces by hand below.' ) );
	}

	/* ── nothing may go ─────────────────────────────────────────────────── */

	public function test_without_a_working_coder_nobody_is_asked(): void {
		$broken = static function ( string $mode ) {
			return new class( $mode ) {
				private $mode;
				private $n = 0;
				public function __construct( $mode ) { $this->mode = $mode; }
				public function new_request() {}
				public function open( $c ) { return null; }
				public function decode( $t, $s ) { return $t; }
				public function from_reader( $t, $c = null, $x = null, $e = null ) { return $t; }
				public function encode( $t, $i = null, $k = false, $s = null, array $o = array() ) {
					if ( 'encode' === $this->mode ) { throw new RuntimeException( 'the coder broke' ); }
					return $t;
				}
				public function index() {
					if ( 'index' === $this->mode ) { throw new RuntimeException( 'the list of names broke' ); }
					return array();
				}
			};
		};
		$sources = array(
			'cannot be had'                    => static function () { return null; },
			'throws when it is asked for'      => static function () { throw new RuntimeException( 'no coder today' ); },
			'breaks while the note is covered' => static function () use ( $broken ) { return $broken( 'index' ); },
			'breaks when it codes'             => static function () use ( $broken ) { return $broken( 'encode' ); },
		);
		$bad = array();
		foreach ( $sources as $what => $src ) {
			ZPREP_Reader_Codes::$source = $src;
			$this->provider( array() );
			$this->gw->script = array( self::gw_good(), self::gw_good() );
			$this->gw->calls  = array();
			$asked            = 0;
			$router           = ZPREP_AI::$router;
			ZPREP_AI::$router = static function () use ( &$asked ) { $asked++; return self::error( 'auth' ); };
			$out              = $this->read();
			$sent             = implode( '', array_column( $this->gw->calls, 'user' ) );
			ZPREP_AI::$router = $router;
			$says             = ZPREP_AI::failure_message();
			if ( null !== $out || $this->gw->calls || self::leaks( $sent, self::PRIVATE_WORDS ) || false === strpos( $says, 'could not be coded' ) || ( 'breaks when it codes' !== $what && $asked ) ) {
				$bad[ $what ] = array( $out, count( $this->gw->calls ), $asked, $says );
			}
		}
		$this->assertSame( array(), $bad );
		ZPREP_Reader_Codes::$source = $sources['cannot be had'];
		$this->assertNull( ZPREP_AI::prepared( self::NOTE ), 'there are no words to give to any road' );
		$this->read();
		$this->assertSame( 'The Ai could not read the notes: it was not asked, because the customer details could not be coded. Tap Reload to try again.', ZPREP_AI::failure_message() );
	}

	/* ── what is said ───────────────────────────────────────────────────── */

	public function test_when_neither_reads_the_real_reason_is_given(): void {
		$this->provider( array_fill( 0, 8, self::error( 'overloaded' ) ) );
		$this->gw->script = array( array( 'kind' => 'key', 'status' => 401 ) );
		$this->assertNull( $this->read() );
		$m = ZPREP_AI::failure_message( 'the notes' );
		$this->assertSame( 'The Ai could not read the notes. The first reader is busy right now, and the backup refused the site’s key. An administrator can check Zorderz → Credentials. Tap Reload to try again.', $m );

		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array( 'app' => 0, 'all' => 0 );
		$this->gw->script = array( array( 'kind' => 'busy' ), array( 'kind' => 'busy' ) );
		$this->assertNull( $this->read() );
		$this->assertSame( 'The Ai could not read the notes. The first reader has used up its budget for this month, and the backup is busy right now. An administrator can check Zorderz → Ai usage. Tap Reload to try again.', ZPREP_AI::failure_message( 'the notes' ) );
		$this->gw->script = array( array( 'text' => null, 'kind' => 'budget' ), self::gw_good() );
		$this->gw->calls  = array();
		$this->assertNull( $this->read() );
		$this->assertCount( 1, $this->gw->calls, 'the two readers share one budget: the backup model would hear the same' );
		$this->assertSame( 'The Ai could not read the notes: it has used up its budget for this month. An administrator can check Zorderz → Ai usage. Tap Reload to try again.', ZPREP_AI::failure_message( 'the notes' ) );
		foreach ( array( 'kiosk', 'budget', 'setup', 'none', 'cost', 'ledger', 'notime', 'slow', 'busy', 'net', 'key', 'points', 'bad', 'picture', 'coder', 'other' ) as $k ) {
			$w = ( new ReflectionMethod( 'ZPREP_AI', 'why_words' ) );
			$w->setAccessible( true );
			$this->assertDoesNotMatchRegularExpression( '/[—–]|\bAI\b|Poe|Claude/u', $w->invoke( null, $k ) );
		}
	}

	public function test_what_the_router_said_as_a_code_word(): void {
		$kind = static function ( string $k, float $secs = 0.1, string $code = 'zdz_llm_x' ) { return ZPREP_AI::router_kind( new WP_Error( $code, 'x', array( 'kind' => $k ) ), $secs, 43.0 ); };
		$this->assertSame( array( 'slow', 'net', 'busy', 'busy', 'busy' ), array( $kind( 'network', 40.0 ), $kind( 'network' ), $kind( 'overloaded' ), $kind( 'rate_limited' ), $kind( 'server' ) ) );
		$this->assertSame( array( 'budget', 'cost', 'ledger', 'kiosk', 'pinned', 'notime', 'setup', 'setup', 'coder' ), array( $kind( 'refused_month' ), $kind( 'refused_money' ), $kind( 'refused_ledger' ), $kind( 'refused_kiosk' ), $kind( 'refused_primary_only' ), $kind( 'refused_time' ), $kind( 'refused_model' ), $kind( 'refused_budget' ), $kind( 'refused_coder' ) ) );
		$this->assertSame( array( 'key', 'bad', 'other', 'notime', 'other' ), array( $kind( 'auth' ), $kind( 'empty' ), $kind( 'bad_request' ), $kind( '', 0.1, 'zdz_llm_time' ), ZPREP_AI::router_kind( null, 0.1, 43.0 ) ) );
	}

	/** One line per read, code words and numbers: never a name, a street, a phone, a code, or the service's own words. */
	public function test_the_log_holds_no_words_of_the_note(): void {
		$this->provider( array( self::good() ) );
		$this->read();
		$this->provider( array_fill( 0, 8, self::error( 'overloaded' ) ) );
		$this->gw->script = array( array( 'kind' => 'http', 'status' => 400 ), array( 'kind' => 'http', 'status' => 400 ) );
		$this->read( 52, self::NOTE . "Avery wants 2 more\n" );
		$log = (string) file_get_contents( $this->log );
		$this->assertSame( 2, substr_count( $log, 'Prep [ai] notes lead #77: ' ) );
		$this->assertStringContainsString( 'router=ok gateway=- via=router', $log );
		$this->assertStringContainsString( 'router=busy gateway=http via=none', $log );
		$this->assertSame( array(), self::leaks( $log, array_merge( self::PRIVATE_WORDS, array( 'Avery', 'Example', 'the service said', 'bench' ) ) ) );
	}

	/* ── whose the held lines are ───────────────────────────────────────── */

	public function test_held_lines_are_the_offices(): void {
		$note = self::NOTE . "Avery said add 2 bench 12 x 24\nbenchh 12 x 24\n";
		$this->provider( array( self::good() ) );
		$this->read( 52, $note );
		$p = ZPREP_AI::for_page();
		$this->assertStringContainsString( 'The Ai was not shown all of 2 lines of this note', $p['check'] );
		$this->assertStringContainsString( 'Avery said add 2 bench 12 x 24 ◆ benchh 12 x 24', $p['check'] );
		$this->assertSame( array( '“Avery” is not a word Prep knows', '“benchh” is not a word Prep knows' ), $p['held'] );
		$this->assertArrayNotHasKey( 'ask_office', $p );

		foreach ( array( 2, 0, 5 ) as $uid ) {   // a cutter, nobody signed in, the shared device
			$GLOBALS['zdz_test_current_user'] = $uid;
			$p = ZPREP_AI::for_page();
			$this->assertArrayNotHasKey( 'check', $p );
			$this->assertArrayNotHasKey( 'held', $p );
			$this->assertSame( 2, $p['withheld'] );
			$this->assertSame( array(), ZPREP_AI::summary()['held'] );
			$this->assertStringContainsString( 'Ask the office', $p['ask_office'] );
			$this->assertStringNotContainsString( 'Avery', (string) json_encode( $p ) );
			$this->assertStringContainsString( 'Avery said add', ZPREP_AI::summary()['check'], 'server code can still keep the sentence for the office' );
		}
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'tell_team' => 0 );
		$this->assertSame( '', ZPREP_AI::for_page()['ask_office'], 'a business may turn that off' );

		// an account in Privacy View gets neither the lines nor the words behind a code
		$GLOBALS['zdz_test_current_user'] = 1;
		$GLOBALS['zdz_test_user_meta']    = array( 1 => array( ZDZ_Privacy_View::META => '1' ) );
		ZDZ_Privacy_View::flush();
		if ( ZDZ_Privacy_View::is_on( 1 ) ) {
			$this->assertFalse( ZPREP_AI::for_office() );
			$this->provider( array( self::good() ) );
			$out = $this->read();
			$this->assertStringNotContainsString( 'Alex', (string) json_encode( $out ) );
		}
	}

	public function test_what_the_office_reads(): void {
		$many = '';
		for ( $i = 1; $i <= 13; $i++ ) {
			$many .= "Avery{$i} wants {$i} more bench\n";
		}
		$many .= 'Avery says ' . str_repeat( 'the front of the house has the usual bookcases and ', 5 ) . "add 2 bench 12 x 24\n";
		$this->provider( array( self::good(), self::good(), self::good(), self::good() ) );
		$this->read( 52, $many );
		$c = ZPREP_AI::summary()['check'];
		$this->assertStringStartsWith( 'The Ai was not shown all of 14 lines', $c );
		$this->assertSame( 10, substr_count( $c, 'more bench' ) );
		$this->assertStringContainsString( 'and 4 more: read the whole note.', $c );
		$this->assertCount( 10, ZPREP_AI::summary()['held'] );
		$this->read( 52, 'Avery says ' . str_repeat( 'the front of the house has the usual bookcases and ', 5 ) . "add 2 bench 12 x 24\n" );
		$this->assertStringContainsString( 'add 2 bench 12 x 24', ZPREP_AI::summary()['check'], 'a line of 250 characters is shown to its end' );
		$this->read( 52, 'Alex Example wants 2 more bench 12 x 24 ' . str_repeat( 'and 2 more bench 12 x 24 ', 20 ) . "gizmo\n" );
		$this->assertStringContainsString( '… (cut here: read this line in the note)', ZPREP_AI::summary()['check'] );
		$this->provider( array( self::good(), self::good() ) );
		$this->read( 52, "gate code 1422 by the 12 x 24 bench\nbenchh 12 x 24\n" );
		$this->assertMatchesRegularExpression( '/: benchh 12 x 24\n1 number on a measurement line/', ZPREP_AI::summary()['check'], 'a quoted line ends before the next sentence begins' );
		$this->read( 52, "gate code 1422 by the 12 x 24 bench\nBench\nall white\n" );
		$s = ZPREP_AI::summary();
		$this->assertSame( array( 1, 1 ), array( $s['hidden'], $s['words'] ) );
		$this->assertStringContainsString( '1 number on a measurement line was hidden from the Ai', $s['check'] );
		$this->assertStringContainsString( '1 word for a piece or a color was hidden from the Ai', $s['check'] );
		$this->assertStringContainsString( 'Check the rows against the note before you cut.', $s['check'] );
		$this->assertDoesNotMatchRegularExpression( '/1422|[—–]|\bAI\b/u', $s['check'] );
	}

	/** Notes in another language: Prep's own cover off, the site's coder never. */
	public function test_coded_lines_only(): void {
		$note = "Kunde: Alex Example, Tel (555) 555-0177\nBitte 2 Platten 12 x 24\nBench bookcase 12 x 24\n";
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'lines' => 'coded' );
		$this->provider( array( self::good() ) );
		$this->read( 52, $note );
		$usr = self::words_of( $this->provider->requests[0] )[1];
		$this->assertStringContainsString( 'Bitte 2 Platten 12 x 24', $usr );
		$this->assertSame( array(), self::leaks( $usr, array( 'Alex', 'Example', '555-0177' ) ) );
		$this->assertStringContainsString( 'Bench bookcase 12 x 24', $usr );
		$this->assertSame( '', ZPREP_AI::summary()['check'] );

		// the gateway passes on what it is asked: there a word that nobody checked is held, and comes back
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'lines' => 'coded', 'road' => 'gateway' );
		$this->gw->script = array( self::gw_good() );
		$out              = $this->read( 52, $note . "Nachbar: Fenwillow, Bench bookcase 10 x 20\n" );
		$sent             = $this->gw->calls[0]['user'];
		$this->assertSame( array(), self::leaks( $sent, array( 'Alex', 'Example', '555-0177', 'Fenwillow', 'Nachbar' ) ) );
		foreach ( array( '12 x 24', '10 x 20' ) as $size ) {
			$this->assertStringContainsString( $size, $sent );
		}
		$this->assertStringContainsString( 'stand-ins', $this->gw->calls[0]['system'] );
		$this->assertCount( 2, $out['measurements'] );
	}

	/* ── settings, test button, the parser ──────────────────────────────── */

	public function test_the_settings_are_checked(): void {
		$def = array( 'road' => 'both', 'lines' => 'strict', 'seconds' => 52, 'tell_team' => true );
		$this->assertSame( $def, ZPREP_AI::clean_options( null ) );
		$this->assertSame( $def, ZPREP_AI::clean_options( array( 'road' => 'x', 'lines' => 'none', 'seconds' => 'soon' ) ) );
		$this->assertSame( array( 'road' => 'router', 'lines' => 'coded', 'seconds' => 170, 'tell_team' => false ), ZPREP_AI::clean_options( array( 'road' => 'router', 'lines' => 'coded', 'seconds' => 900, 'tell_team' => '0' ) ) );
		$this->assertSame( 20, ZPREP_AI::clean_options( array( 'seconds' => 3 ) )['seconds'] );
		$was = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.5;
		$this->assertSame( array( 1052.5, 1055.5 ), array( ZPREP_AI::deadline(), ZPREP_AI::deadline( true ) ) );
		$GLOBALS['zdz_test_filters']['zprep_parse_wall_seconds'] = static function () { return 25; };
		$this->assertSame( 1025.5, ZPREP_AI::deadline() );
		$_SERVER['REQUEST_TIME_FLOAT'] = $was;
		$this->assertArrayHasKey( 'prep_backup', ZPREP_AI::register_slot( array() ) );
		$this->assertFalse( ZPREP_AI::register_slot( array() )['prep_backup']['inherit_base'], 'a backup that is not set is not the same model again' );
	}

	public function test_the_settings_page_says_who_reads_and_tests_it(): void {
		$this->assertStringContainsString( 'The site’s Ai reads first', ZPREP_AI::road_label() );
		$this->provider( array( ZDZ_LLM_Fake::answer( 'PONG', array(), 2 ) ) );
		$this->gw->script = array( array( 'kind' => 'key' ) );
		$t = ZPREP_AI::test();
		$this->assertTrue( $t['ok'] );
		$this->assertStringContainsString( 'The site’s Ai (' . self::PRIMARY . ') answered in 2.0 s.', $t['message'] );
		$this->assertStringContainsString( 'The model gateway refused the site’s key.', $t['message'] );
		unset( $GLOBALS['zdz_test_options']['zdz_llm_budgets'] );
		$this->gw->script = array( 'PONG' );
		$t = ZPREP_AI::test();
		$this->assertTrue( $t['ok'] );
		$this->assertStringContainsString( 'it has no monthly budget yet', $t['message'] );
		$this->assertStringContainsString( 'The model gateway (example-gateway-1) answered', $t['message'] );
		$this->assertStringContainsString( 'The model gateway reads', ZPREP_AI::road_label() );
		$GLOBALS['zdz_test_options'][ ZPREP_AI::OPT ] = array( 'road' => 'router' );
		$this->assertFalse( ZPREP_AI::ready() );
		$this->assertStringContainsString( 'Nothing reads notes here yet', ZPREP_AI::road_label() );
		$this->assertFalse( ZPREP_AI::test()['ok'] );
	}

	public function test_an_answer_is_read_the_same_whoever_gave_it(): void {
		$p = new ZPREP_Parser();
		$this->assertNull( $p->finish_parse( '' ) );
		$this->assertNull( $p->finish_parse( 'Error: no' ) );
		$this->assertNull( $p->finish_parse( 'no rows here' ) );
		$out = $p->finish_parse( "Sure.\nzdz-begin-json\n```json\n{\"measurements\":[{\"kind\":\"Corner Panel\",\"shape\":\"circle\",\"source_line\":\"2 panel = \$1,040.50 white\"},\"junk\",{\"shape\":7}]}\n```" );
		$this->assertSame( array( 'corner_panel', 'circle', '2 panel white' ), array( $out['measurements'][0]['kind'], $out['measurements'][0]['shape'], $out['measurements'][0]['source_line'] ) );
		$this->assertCount( 2, $out['measurements'], 'a row that is no row is left out' );
		$this->assertSame( array( 'custom', 'rectangle' ), array( $out['measurements'][1]['kind'], $out['measurements'][1]['shape'] ) );
		$this->assertStringContainsString( ZPREP_Parser::SENTINEL, ZPREP_Parser::NOTE_LEAD );
		$this->assertStringContainsString( ZPREP_Parser::SENTINEL, $p->system_prompt() );
	}

	public function test_pictures_are_given_as_parts(): void {
		$jpg = 'data:image/jpeg;base64,' . base64_encode( 'not a real picture' );
		$this->assertSame( array( 'image', 'image/jpeg' ), array_slice( array_values( ZPREP_AI::image_parts( array( $jpg ) )[0] ), 0, 2 ) );
		$this->assertSame( 'image/jpeg', ZPREP_AI::image_parts( array( 'data:image/jpg;base64,AAAA' ) )[0]['media_type'] );
		$this->assertCount( 2, ZPREP_AI::image_parts( array( $jpg, 'data:image/png;base64,AAAA' ) ) );
		foreach ( array( array( 'data:image/heic;base64,AAAA' ), array( $jpg, 'https://example.com/a.jpg' ), array( 'data:image/png,AAAA' ), array( 'data:image/png;base64,' ), array() ) as $no ) {
			$this->assertNull( ZPREP_AI::image_parts( $no ) );
		}
	}
}
