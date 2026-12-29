<?php
/**
 * The two doors for private streets (ZCH_Gates), with the platform's real code vault and Doorhangers' real street keys:
 *
 *   - charts.gated_customers says 'few' for 1 to 4 whatever the hub sent, never a small exact number; a street without its
 *     ZIP code is not asked; only for people who hold a canvassing app;
 *   - zdz_charts_gate_codes serves an administrator, for themselves only, page by page of one preparation; "check" seals
 *     nothing, "bring" seals each new code under its street, and no answer ever holds a code or a passage.
 *
 * Invented streets, codes and keys.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/support/charts-doors-doubles.php';
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-hierarchy.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/route-planner/app.php';

final class ChartsGatesDoorTest extends TestCase {

	const ADMIN  = 1;
	const ROUTES = 2;    // a salesperson with the Route Planner.
	const NOBODY = 6;    // signed in, with neither canvassing app.
	const MADE   = '2026-12-17T10:00:00';
	const STREET = array( array( 'street_key' => 'sample gate ct', 'zip' => '12345' ), array( 'street_key' => 'example ln', 'zip' => '12345' ), array( 'street_key' => 'quiet way', 'zip' => '12345' ), array( 'street_key' => 'empty rd', 'zip' => '12345' ) );
	const ITEMS  = array(
		array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2025-06-10', 'text' => 'Gate code 2580, call first' ),
		array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2023-03-02', 'text' => 'Community gate: #2580' ),
		array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2024-01-05', 'text' => 'Sample shelf 1218 delivered; front door code 1379' ),
		array( 'street_key' => 'sample gate ct', 'zip' => '12345', 'street' => 'Sample Gate Ct', 'date' => '2024-02-02', 'text' => 'Alarm code 7755, disarm before entering. Lockbox: L4040' ),
		array( 'street_key' => 'ridge way', 'zip' => '12346', 'street' => 'Ridge <b>Way', 'date' => '', 'text' => 'gate code one two three four' ),
		array( 'street_key' => 'ridge way', 'zip' => '12346', 'street' => 'Ridge Way', 'date' => '2022-01-01', 'text' => 'Replace 2 shelves 12x24, no code here' ),
		array( 'street_key' => 'A Bad Key', 'zip' => '12346', 'street' => 'x', 'date' => '', 'text' => 'gate code 1111' ),
		array( 'street_key' => 'ridge way', 'zip' => '1234', 'street' => 'x', 'date' => '', 'text' => 'gate code 2222' ),
	);
	const SECRET = array( '2580', '1379', '7755', 'L4040', '1234 ', '1111', '2222', 'call first', 'disarm', 'installed' );

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;
	private $site_pk;

	protected function setUp(): void {
		list( $sk, $this->site_pk ) = ZCH_Envelope::keygen();
		list( , $hub_pk )           = ZCH_Envelope::keygen();
		$this->hub                  = new ZDZ_Test_Doors_Hub( array( $this, 'answer' ) );
		$this->hub->env             = new ZCH_Envelope( ZCH_WEB_PARTY, $sk, array( ZCH_HUB_PARTY => array( $hub_pk ) ) );
		$this->start();
	}
	protected function tearDown(): void {
		zdz_test_doors_stop();
		ZDZ_Sealed::reset_state();
		ZDZ_Capabilities::flush();
	}
	private function start(): void {
		zdz_test_doors_start( $this->hub );
		$GLOBALS['wpdb']                                           = new ZDZ_Test_Vault_DB();
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::SCHEMA_OPT ]     = ZDZ_Sealed::SCHEMA;
		$GLOBALS['zdz_test_user_roles'][ self::NOBODY ]            = array( 'subscriber' );
		$GLOBALS['zdz_test_user_meta'][ self::NOBODY ]             = array( 'zdz_denied_apps' => array( 'doorhangers', 'route-planner' ) );
		$GLOBALS['zdz_test_user_meta'][ self::ROUTES ]             = array( 'zdz_denied_apps' => array( 'doorhangers' ) );
		$GLOBALS['zdz_test_filters']['zdz_extra_allowed_apps']     = function ( $a, $uid = 0 ) { return self::ROUTES === (int) $uid ? array( 'route-planner' ) : $a; };
		ZDZ_Sealed::reset_state();
		ZDZ_Capabilities::flush();
	}

	private function box( array $items, ?string $pk = null ): string {
		return ZCH_Envelope::b64e( sodium_crypto_box_seal( json_encode( array( 'v' => 1, 'items' => $items ) ), ZCH_Envelope::b64d( null === $pk ? $this->site_pk : $pk ) ) );
	}

	/** The hub: counts by street, and one page of codes. */
	public function answer( string $op, array $body ): array {
		if ( 'gated_customers' === $op ) {
			$n   = array( 'sample gate ct|12345' => 'few', 'example ln|12345' => 12, 'quiet way|12345' => 3, 'empty rd|12345' => 0 );
			$out = array( array( 'street_key' => 'never asked st', 'zip' => '12345', 'customers' => 40 ) );
			foreach ( $body['streets'] as $s ) {
				$out[] = $s + array( 'customers' => $n[ $s['street_key'] . '|' . $s['zip'] ] ?? null );
			}
			return array( 'ok' => true, 'data' => array( 'ready' => true, 'streets' => $out ) );
		}
		$head = array( 'made' => self::MADE, 'expires' => '2026-12-31', 'pages' => 2, 'counts' => array( 'passages' => 9, 'streets' => 2, 'place' => 'sample gate ct' ) );
		if ( ! array_key_exists( 'page', $body ) ) {
			return array( 'ok' => true, 'data' => $head );
		}
		return $body['page'] > 1 ? zdz_test_doors_error( 'bad_request' ) : array( 'ok' => true, 'data' => $head + array( 'page' => $body['page'], 'box' => $this->box( self::ITEMS ) ) );
	}

	private function counts( array $args, int $uid = self::ADMIN ): array { return ZCH_Gates::count_from_capability( $args + array( 'user_id' => $uid, 'streets' => self::STREET ) ); }
	private function codes( array $args, int $uid = self::ADMIN ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZCH_Gates::codes_filter( null, $uid, $args );
	}
	private function page( string $action, array $more = array() ): array { return $this->codes( $more + array( 'action' => $action, 'page' => 0, 'made' => self::MADE ) ); }
	private function sealed(): array { return $GLOBALS['wpdb']->rows( 'zdz_sealed' ); }
	private function audit(): string { return (string) json_encode( $GLOBALS['wpdb']->rows( 'zch_audit' ) ); }

	/* ── customers on a private street ─────────────────────────────────────────────────────────────── */

	public function test_the_verb_is_a_plain_read_no_chat_and_no_shared_device(): void {
		$d = ZCH_Gates::descriptors()['charts.gated_customers'];
		$this->assertSame( array( 'viewer', false, false, false, false ), array( $d['tier'], $d['side_effect'], $d['kiosk'], $d['chat'], $d['needs_app'] ) );
		$this->assertCount( 1, ZCH_Gates::descriptors(), 'the import writes, so it is no registry verb' );
	}

	public function test_who_may_ask(): void {
		foreach ( array( array( 'is_kiosk' => true ), array( 'user_id' => 0 ), array( 'user_id' => self::NOBODY ), array( 'user_id' => 5 ), array( 'user_id' => 3 ) ) as $a ) {
			$r = $this->counts( $a );
			$this->assertTrue( $r['denied'], json_encode( $a ) );
			$this->assertFalse( $r['success'] );
		}
		$GLOBALS['zdz_test_current_user'] = 3;
		$this->assertSame( 'privacy_view', $this->counts( array() )['reason'], 'whatever id is named' );
		$this->assertSame( 0, $this->hub->spoken() );
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertTrue( $this->counts( array(), self::ROUTES )['success'], 'a holder of the Route Planner' );
	}

	public function test_a_small_count_is_only_ever_few(): void {
		$r = $this->counts( array( 'streets' => array_merge( self::STREET, array( array( 'street_key' => 'SAMPLE  Gate Ct', 'zip' => '12345' ), 'x' ) ) ) );
		$this->assertTrue( $r['ready'] );
		$this->assertSame( array( 'few', 12, 'few', 0 ), array_column( $r['streets'], 'customers' ), 'a 3 the hub sent anyway is few; a street that was never asked is left out' );
		$call = $this->hub->calls[0];
		$this->assertCount( 4, $call['body']['streets'], 'the same street twice is asked once' );
		$this->assertSame( array( 'wp_1', 8, ZCH_Gates::block() ), array( $call['user'], $call['timeout'], $call['body']['access'] ) );
		$this->assertStringNotContainsString( 'gate ct', $this->audit() );
		$this->assertSame( $r['streets'], $this->counts( array(), self::ROUTES )['streets'], 'asked again: kept' );
		$this->assertCount( 1, $this->hub->calls );
		foreach ( array( array( 4, 'few' ), array( 5, 5 ), array( '7', 7 ), array( 0, 0 ), array( -2, 0 ), array( 'few', 'few' ), array( 'lots', null ), array( 2.5, null ), array( null, null ), array( false, null ) ) as list( $in, $out ) ) {
			$this->assertSame( $out, ZCH_Gates::shown( $in ) );
		}
	}

	public function test_a_street_without_its_zip_code_is_not_asked(): void {
		foreach ( array( '', '1234', null, array( '12345' ) ) as $zip ) {
			$this->assertSame( 'no_streets', $this->counts( array( 'streets' => array( array( 'street_key' => 'sample gate ct', 'zip' => $zip ) ) ) )['error'], 'its sum over ZIP codes, less each of them, would give away a small count' );
		}
		$this->assertSame( 'too_many', $this->counts( array( 'streets' => array_fill( 0, 31, self::STREET[0] ) ) )['error'] );
		$this->assertSame( 0, $this->hub->spoken() );
	}

	public function test_a_hub_that_cannot_count(): void {
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$this->assertSame( 'hub_unavailable', $this->counts( array() )['error'] );
		$this->assertTrue( ZCH_Hub_Client::backed_off(), 'the memory the store\'s figures share' );
		$this->assertSame( 'hub_unavailable', $this->counts( array() )['error'] );
		$this->assertCount( 1, $this->hub->calls );

		$this->start();
		$this->hub->answer = zdz_test_doors_error( 'forbidden' );
		$this->assertSame( 'hub_too_old', $this->counts( array() )['error'] );
		$this->hub->answer = zdz_test_doors_error( 'gates_off' );
		$this->assertSame( 'hub_off', $this->counts( array() )['error'], 'the hub has it, and it is switched off there' );
		$this->hub->answer = array( 'ok' => true, 'data' => array( 'ready' => false, 'streets' => array( array( 'street_key' => 'example ln', 'zip' => '12345', 'customers' => 12 ) ) ) );
		$r = $this->counts( array() );
		$this->assertSame( array( true, false, array() ), array( $r['success'], $r['ready'], $r['streets'] ), 'not counted yet' );
		$this->assertSame( array(), preg_grep( '/^zch_gc_/', array_keys( $GLOBALS['zdz_test_transients'] ) ) );
		ZCH_Store::$settings = array( 'charts_per_minute' => 0 );
		$this->assertSame( 'rate_limited', $this->counts( array() )['error'] );
		ZCH_Hub_Client::$instead = false;
		$this->assertSame( 'hub_unavailable', $this->counts( array() )['error'] );
	}

	/* ── codes from the business's own files ───────────────────────────────────────────────────────── */

	public function test_only_an_administrator_and_only_for_themselves(): void {
		foreach ( array( self::ROUTES, 5, 0, 3 ) as $uid ) {
			$this->assertTrue( $this->codes( array( 'action' => 'status' ), $uid )['denied'], 'user ' . $uid );
		}
		$GLOBALS['zdz_test_current_user'] = self::ROUTES;
		$this->assertSame( 'not_you', ZCH_Gates::codes_filter( null, self::ADMIN, array( 'action' => 'status' ) )['reason'], 'in an administrator\'s name' );
		$GLOBALS['zdz_test_user_meta'][ self::ADMIN ]['zdz_privacy_view'] = '1';
		$this->assertSame( 'privacy_view', $this->codes( array( 'action' => 'status' ) )['reason'], 'an administrator in Privacy View' );
		$this->assertSame( array( 'theirs' ), ZCH_Gates::codes_filter( array( 'theirs' ), self::ADMIN, array() ) );
		$this->assertSame( 0, $this->hub->spoken() );
	}

	public function test_what_is_prepared_is_said_in_counts_only(): void {
		$r = $this->codes( array( 'action' => 'status', 'user_id' => 9, 'is_kiosk' => true ) );
		$this->assertSame( array( true, true, false, self::MADE, '2026-12-31', 2, array( 'passages' => 9, 'streets' => 2 ) ), array( $r['success'], $r['ready'], $r['expired'], $r['made'], $r['expires'], $r['pages'], $r['counts'] ) );
		$this->assertArrayNotHasKey( 'box', $r );
		$this->assertArrayNotHasKey( 'page', $this->hub->calls[0]['body'] );
		$this->assertSame( array( 10, 'wp_1' ), array( $this->hub->calls[0]['timeout'], $this->hub->calls[0]['user'] ) );
		foreach ( array( array( 'action' => 'peek' ), array( 'action' => 'check' ), array( 'action' => 'check', 'page' => '0', 'made' => self::MADE ), array( 'action' => 'bring', 'page' => -1, 'made' => self::MADE ), array( 'action' => 'check', 'page' => 0 ), array( 'action' => array( 'status' ) ) ) as $bad ) {
			$this->assertSame( 'bad_request', $this->codes( $bad )['error'], json_encode( $bad ) );
		}
		$this->assertCount( 1, $this->hub->calls );
	}

	public function test_check_reads_and_seals_nothing(): void {
		$r = $this->page( 'check' );
		$this->assertSame( array( 0, 6, 5, 2, 0, 0 ), array( $r['page'], $r['passages'], $r['read'], $r['not_read'], $r['known'], $r['lost'] ) );
		$got = array_map( function ( $c ) { return implode( '|', array( $c['kind'], $c['street_key'], $c['zip'], $c['date'], $c['vault_id'], $c['digits'] ) ); }, $r['codes'] );
		sort( $got );
		$this->assertSame(
			array( 'alarm|sample gate ct|12345|2024-02-02|0|4', 'door|sample gate ct|12345|2024-01-05|0|4', 'gate|ridge way|12346||0|4', 'gate|sample gate ct|12345|2025-06-10|0|4', 'lockbox|sample gate ct|12345|2024-02-02|0|5' ),
			$got,
			'each once, at its newest date; a door\'s size is no code; a spoken code is one'
		);
		$this->assertContains( 'Ridge bWay', array_column( $r['codes'], 'street' ), 'a street name keeps letters, digits and plain marks' );
		$this->assertSame( array(), $this->sealed(), 'a dry run' );
		$this->no_secret( $r );
		$this->assertStringNotContainsString( 'gate ct', $this->audit() );
	}

	private function no_secret( array $answer ): void {
		$json = json_encode( $answer );
		foreach ( self::SECRET as $s ) {
			$this->assertStringNotContainsStringIgnoringCase( $s, $json );
		}
	}

	public function test_bring_seals_what_check_counted_each_under_its_street(): void {
		$checked = array_column( $this->page( 'check' )['codes'], 'fp' );
		$r       = $this->page( 'bring' );
		$this->assertSame( $checked, array_column( $r['codes'], 'fp' ) );
		$this->assertSame( 0, $r['lost'] );
		$this->assertCount( 5, $this->sealed() );
		$this->no_secret( $r );
		$open = array();
		foreach ( $r['codes'] as $c ) {
			$row = $GLOBALS['wpdb']->tables['wp_zdz_sealed'][ $c['vault_id'] ];
			$this->assertSame( array( 'street', $c['street_key'] . '|' . $c['zip'], $c['kind'] ), array( $row['scope_type'], $row['scope_id'], $row['kind'] ) );
			$open[ $c['kind'] . ' ' . $c['street_key'] ] = ZDZ_Sealed::open( $c['vault_id'], self::ADMIN );
		}
		ksort( $open );
		$this->assertSame( array( 'alarm sample gate ct' => '7755', 'door sample gate ct' => '1379', 'gate ridge way' => '1234', 'gate sample gate ct' => '2580', 'lockbox sample gate ct' => 'L4040' ), $open );

		$again = $this->page( 'bring', array( 'known' => array_merge( $checked, array( 'x', 5 ) ) ) );
		sort( $checked );
		$file = $again['on_file'];
		sort( $file );
		$this->assertSame( array( array(), 5, $checked ), array( $again['codes'], $again['known'], $file ), 'nothing is filed twice' );
		$this->assertCount( 5, $this->sealed() );
		$seen = $this->page( 'check', array( 'seen' => $checked ) );
		$this->assertSame( array( array(), 0 ), array( $seen['codes'], $seen['known'] ), 'met earlier in this run: passed over, and not "already on file"' );
	}

	public function test_a_fingerprint_is_per_street_kind_and_site(): void {
		$fp = ZCH_Gates::fp( 'sample gate ct', '12345', 'gate', '2580', 'Gate code 2580' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{24}$/', $fp );
		$this->assertSame( $fp, ZCH_Gates::fp( 'sample gate ct', '12345', 'gate', '2580', 'the gate is 2580' ), 'the code, not its words' );
		foreach ( array( array( 'example ln', '12345', 'gate', '2580' ), array( 'sample gate ct', '12346', 'gate', '2580' ), array( 'sample gate ct', '12345', 'alarm', '2580' ), array( 'sample gate ct', '12345', 'gate', '2581' ), array( 'sample gate ct', '12345', 'gate', null ) ) as $other ) {
			$this->assertNotSame( $fp, ZCH_Gates::fp( ...array_merge( $other, array( 'Gate code 2580' ) ) ) );
		}
		$this->assertStringNotContainsString( $fp, hash( 'sha256', '2580' ) );
	}

	public function test_a_page_of_another_preparation_or_for_another_key_is_not_read(): void {
		$this->assertSame( 'changed', $this->codes( array( 'action' => 'bring', 'page' => 0, 'made' => '2026-12-16T09:00:00' ) )['error'] );
		$this->assertSame( 'no_page', $this->codes( array( 'action' => 'check', 'page' => 2, 'made' => self::MADE ) )['error'] );
		list( , $other ) = ZCH_Envelope::keygen();
		$head            = array( 'made' => self::MADE, 'pages' => 2, 'page' => 0 );
		foreach ( array(
			'cannot_open' => array( $this->box( self::ITEMS, $other ), substr( $this->box( self::ITEMS ), 0, -6 ) . 'AAAAAA', ZCH_Envelope::b64e( sodium_crypto_box_seal( '{"v":2,"items":[]}', ZCH_Envelope::b64d( $this->site_pk ) ) ) ),
			'no_page'     => array( '', null, array( 'x' ) ),
		) as $why => $boxes ) {
			foreach ( $boxes as $box ) {
				$this->hub->answer = array( 'ok' => true, 'data' => $head + array( 'box' => $box ) );
				$this->assertSame( $why, $this->page( 'bring' )['error'] );
			}
		}
		$this->hub->answer = array( 'ok' => true, 'data' => array( 'page' => 1, 'box' => $this->box( self::ITEMS ) ) + $head );
		$this->assertSame( 'no_page', $this->page( 'check' )['error'], 'the hub answered another page' );
		$this->assertSame( array(), $this->sealed() );
	}

	public function test_what_the_hub_says_when_it_cannot(): void {
		foreach ( array( 'bad_request' => 'hub_too_old', 'forbidden' => 'hub_too_old', 'gates_unreadable' => 'unreadable', 'gates_off' => 'hub_off', 'internal' => 'hub_error' ) as $code => $why ) {
			$this->hub->answer = zdz_test_doors_error( $code );
			$this->assertSame( $why, $this->codes( array( 'action' => 'status' ) )['error'], $code );
		}
		$this->hub->answer = array( 'ok' => true, 'data' => array( 'none' => true, 'expired' => true ) );
		$r = $this->codes( array( 'action' => 'status' ) );
		$this->assertSame( array( true, false, true, 0 ), array( $r['success'], $r['ready'], $r['expired'], $r['pages'] ) );
		$this->hub->answer = zdz_test_doors_error( 'hub_unavailable' );
		$n                 = count( $this->hub->calls );
		$this->assertSame( 'hub_unavailable', $this->codes( array( 'action' => 'status' ) )['error'] );
		$this->assertSame( 'hub_unavailable', $this->codes( array( 'action' => 'status' ) )['error'] );
		$this->assertCount( $n + 1, $this->hub->calls, 'an administrator does not wait again for five minutes' );
	}

	public function test_without_a_vault_no_code_is_read(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::CHECK_OPT ] = 'another key\'s check';
		ZDZ_Sealed::reset_state();
		$this->assertSame( 'no_vault', $this->page( 'check' )['error'] );
		$this->assertCount( 0, $this->hub->calls );
	}
}
