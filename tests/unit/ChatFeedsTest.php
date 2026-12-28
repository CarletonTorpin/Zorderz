<?php
/**
 * Advertising and website traffic (ZANA_Feed_Link, ZANA_Feeds, ZANA_Feed_Block), without a network and without tables:
 *
 *   - off until the keys are typed AND somebody signed in; website traffic may use the advertising client's keys;
 *   - the sign-in state belongs to one person and one source, expires, and works once;
 *   - what is kept of a sign-in is sealed, and neither the row, the status, nor the page shows a token, a code, or a secret;
 *   - a copy of the live site calls nothing;
 *   - an answer is read whole or not at all, and days that were not asked for are never kept;
 *   - which days are due, and which question gets which figures.
 *
 * What the tables hold and add up to is held on real ones (StatementsFiguresTest). Stand-in values only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/GoogleBusinessProfileTest.php'; // its stand-ins for options, transients, and the options table
require_once __DIR__ . '/ledger-test-doubles.php';
foreach ( array( 'markers', 'feed-link', 'feeds', 'feed-block' ) as $zdz_feed_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_feed_part . '.php';
}

final class ChatFeedsTest extends TestCase {

	const ID      = 'example-client-id-0001';
	const SECRET  = 'example-client-secret-0002';
	const DEV     = 'example-developer-token-0003';
	const REFRESH = '1//example-refresh-token-0004';
	const ACCESS  = 'ya29.example-access-token-0005';
	const CODE    = '4/example-sign-in-code-0006';
	const NOW     = 1780000000; // 2026-05-28 UTC

	private $calls   = array();
	private $answers = array();

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']      = array();
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_current_user'] = 3;
		$GLOBALS['wpdb']                  = new ZDZ_Test_Gbp_DB();
		$GLOBALS['zdz_test_filters']['zdz_core_credentials_services'] = array( 'ZANA_Feed_Link', 'add_services' );
		ZANA_Feed_Link::$now              = self::NOW;
		ZANA_Feed_Link::$transport        = function ( string $method, string $url, array $args ): array {
			$this->calls[] = array( $url, $args );
			return array_shift( $this->answers ) ?? array( 0, '' );
		};
		self::staging( false );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_current_user'], $GLOBALS['wpdb'] );
		ZANA_Feed_Link::$now       = null;
		ZANA_Feed_Link::$transport = null;
		( new ReflectionProperty( 'ZDZ_Staging_Guard', 'status' ) )->setValue( null, null );
	}

	private static function staging( bool $on ): void {
		( new ReflectionProperty( 'ZDZ_Staging_Guard', 'status' ) )->setValue( null, $on ? array( 'active' => true, 'reason' => 'forced_on' ) : array( 'active' => false, 'reason' => 'live' ) );
	}

	private static function sealed( string $v ): string {
		return ZDZ_Core_Crypto::encode( $v, ZDZ_Core_Crypto::FIXED );
	}

	private static function keys( bool $web = true ): void {
		$GLOBALS['zdz_test_options'] += array( 'zana_ads_client_id' => self::sealed( self::ID ), 'zana_ads_client_secret' => self::sealed( self::SECRET ), 'zana_ads_developer_token' => self::sealed( self::DEV ), 'zana_ads_account' => '100-200-3000' );
		if ( $web ) {
			$GLOBALS['zdz_test_options']['zana_web_property'] = '10002000';
		}
	}

	private function connect( string $feed ): string {
		$this->answers[] = array( 200, wp_json_encode( array( 'refresh_token' => self::REFRESH, 'access_token' => self::ACCESS, 'expires_in' => 3600 ) ) );
		return ZANA_Feed_Link::exchange_code( $feed, self::CODE, 3 );
	}

	/* ── the connection ──────────────────────────────────────────────────── */

	public function test_the_two_entries_are_whole_and_take_no_row_of_another_service(): void {
		$all = ZDZ_Core_Credentials::services();
		$this->assertArrayHasKey( 'advertising', $all );
		$this->assertArrayHasKey( 'website_traffic', $all );
		$this->assertArrayHasKey( 'poe', $all );
		$this->assertTrue( ZDZ_Core_Credentials::field_value_ok( $all['advertising']['fields']['account'], '100-200-3000' ) );
		$this->assertFalse( ZDZ_Core_Credentials::field_value_ok( $all['advertising']['fields']['account'], '12345' ) );
		$this->assertFalse( ZDZ_Core_Credentials::field_value_ok( $all['advertising']['fields']['version'], '23/customers' ) );
		$this->assertFalse( ZDZ_Core_Credentials::field_value_ok( $all['website_traffic']['fields']['property'], 'properties/1' ) );
	}

	public function test_both_are_off_until_the_keys_and_a_sign_in_are_there(): void {
		$this->assertFalse( ZANA_Feed_Link::ready( 'ads' ) );
		$this->assertSame( '', ZANA_Feed_Link::connect_url( 'ads', 3 ) );
		self::keys();
		$this->assertTrue( ZANA_Feed_Link::has_keys( 'ads' ) );
		$this->assertTrue( ZANA_Feed_Link::has_keys( 'web' ), 'the advertising client stands in for a blank one' );
		$this->assertFalse( ZANA_Feed_Link::ready( 'ads' ), 'nobody signed in' );
		$this->assertSame( '1002003000', ZANA_Feed_Link::account( 'ads' ) );
		$this->assertSame( '', $this->connect( 'ads' ) );
		$this->assertTrue( ZANA_Feed_Link::ready( 'ads' ) );
		$this->assertFalse( ZANA_Feed_Link::ready( 'web' ), 'each source is its own sign-in' );
	}

	public function test_a_sign_in_state_is_one_persons_for_one_source_and_works_once(): void {
		self::keys();
		$s = ZANA_Feed_Link::issue_state( 'web', 3 );
		$this->assertSame( 'web', ZANA_Feed_Link::take_state( 3, $s ) );
		$this->assertSame( '', ZANA_Feed_Link::take_state( 3, $s ), 'a second time' );
		$s = ZANA_Feed_Link::issue_state( 'web', 3 );
		$this->assertSame( '', ZANA_Feed_Link::take_state( 3, 'ads' . substr( $s, 3 ) ), 'for the other source' );
		$s = ZANA_Feed_Link::issue_state( 'ads', 3 );
		$this->assertSame( '', ZANA_Feed_Link::take_state( 4, $s ), 'somebody else' );
		$s                   = ZANA_Feed_Link::issue_state( 'ads', 3 );
		ZANA_Feed_Link::$now = self::NOW + 601;
		$this->assertSame( '', ZANA_Feed_Link::take_state( 3, $s ), 'too late' );
	}

	public function test_nothing_kept_or_shown_carries_a_secret(): void {
		self::keys();
		$this->connect( 'ads' );
		$this->answers[] = array( 400, wp_json_encode( array( 'error' => 'invalid_grant', 'error_description' => self::REFRESH ) ) );
		$GLOBALS['zdz_test_transients'] = array();
		$this->assertSame( array( null, 'no_token' ), ZANA_Feed_Link::ask( 'ads', 'https://example.com/x', array() ) );
		$this->assertSame( 'reconnect', ZANA_Feed_Link::status( 'ads' )['state'] );
		$GLOBALS['zdz_test_user_caps'] = array( 3 => array( 'manage_options' ) );
		ob_start();
		ZANA_Feed_Link::render_block( 'ads' );
		$page = (string) ob_get_clean() . serialize( $GLOBALS['zdz_test_options'] ) . serialize( $GLOBALS['zdz_test_transients'] );
		foreach ( array( self::ID, self::SECRET, self::DEV, self::REFRESH, self::ACCESS, self::CODE ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $page );
		}
		$this->assertStringContainsString( 'Press Connect', $page );
		$this->assertContains( 'zana_ads_token', ZANA_Feed_Link::export_secret_names( array() ) );
		unset( $GLOBALS['zdz_test_user_caps'] );
	}

	public function test_a_copy_of_the_site_calls_nothing(): void {
		self::keys();
		$this->connect( 'ads' );
		$this->calls = array();
		self::staging( true );
		$this->assertFalse( ZANA_Feed_Link::ready( 'ads' ) );
		$this->assertSame( '', ZANA_Feed_Link::connect_url( 'ads', 3 ) );
		$this->assertSame( array( null, 'staging' ), ZANA_Feed_Link::ask( 'ads', 'https://example.com/x', array() ) );
		$this->assertSame( 'staging', ZANA_Feed_Link::exchange_code( 'ads', self::CODE, 3 ) );
		ZANA_Feeds::step();
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_refused_token_is_renewed_once(): void {
		self::keys();
		$this->connect( 'ads' );
		$this->calls     = array();
		$this->answers   = array( array( 401, '{}' ), array( 200, wp_json_encode( array( 'access_token' => 'ya29.example-second', 'expires_in' => 3600 ) ) ), array( 200, '[]' ) );
		$this->assertSame( array( array(), '' ), ZANA_Feed_Link::ask( 'ads', 'https://example.com/x', array(), array( 'developer-token' => self::DEV ) ) );
		$this->assertSame( array( 'Bearer ' . self::ACCESS, 'Bearer ya29.example-second' ), array( $this->calls[0][1]['headers']['Authorization'], $this->calls[2][1]['headers']['Authorization'] ) );
		$this->answers = array( array( 401, '{}' ), array( 200, wp_json_encode( array( 'access_token' => 'ya29.example-third' ) ) ), array( 401, '{}' ) );
		$this->assertSame( array( null, 'no_token' ), ZANA_Feed_Link::ask( 'ads', 'https://example.com/x', array() ) );
	}

	public function test_what_an_answer_means(): void {
		$err = static function ( string $code ) { return array( array( 'error' => array( 'message' => 'no', 'details' => array( array( 'errors' => array( array( 'errorCode' => array( 'x' => $code ) ) ) ) ) ) ) ); };
		$c   = 'ZANA_Feed_Link';
		$this->assertSame( '', $c::classify( 200, array() ) );
		$this->assertSame( 'bad_answer', $c::classify( 200, null ) );
		$this->assertSame( 'unreachable', $c::classify( 0, null ) );
		$this->assertSame( 'not_approved', $c::classify( 403, $err( 'DEVELOPER_TOKEN_NOT_APPROVED' ) ) );
		$this->assertSame( 'denied', $c::classify( 403, $err( 'USER_PERMISSION_DENIED' ) ) );
		$this->assertSame( 'old_version', $c::classify( 400, $err( 'UNSUPPORTED_VERSION' ) ) );
		$this->assertSame( 'old_version', $c::classify( 404, null ) );
		$this->assertSame( 'http_500', $c::classify( 500, null ) );
		$this->assertNotSame( '', $c::classify( 200, $err( 'x' ) ), 'an error that came with a 200' );
	}

	/* ── reading ─────────────────────────────────────────────────────────── */

	private static function ad( string $day, string $id, string $name, $micros, $clicks = 1, $conv = 0 ): array {
		return array( 'segments' => array( 'date' => $day ), 'campaign' => array( 'id' => $id, 'name' => $name ), 'customer' => array( 'currencyCode' => 'USD' ), 'metrics' => array( 'costMicros' => (string) $micros, 'clicks' => (string) $clicks, 'impressions' => '100', 'conversions' => $conv ) );
	}

	public function test_advertising_rows_are_a_day_and_a_campaign(): void {
		$r = ZANA_Feeds::ads_rows( array(
			array( 'results' => array( self::ad( '2026-05-01', '11', ' Lamps ', 12340000, 5, 1.5 ), self::ad( '2026-05-01', '11', 'Lamps', 10000 ) ) ),
			array( 'results' => array( self::ad( '2026-05-02', '12', 'Rugs', 0 ) ) ),
			array( 'fieldMask' => 'x' ),
		), '2026-05-01', '2026-05-02' );
		$this->assertSame( array( '', 'USD', 2 ), array( $r['why'], $r['currency'], count( $r['rows'] ) ) );
		$this->assertSame( array( 'Lamps', 12.35, 6, 200, 1.5 ), array( $r['rows'][0]['campaign'], round( $r['rows'][0]['spent'], 2 ), $r['rows'][0]['clicks'], $r['rows'][0]['shown'], $r['rows'][0]['conversions'] ) );
		$this->assertSame( array(), ZANA_Feeds::ads_rows( array(), '2026-05-01', '2026-05-02' )['rows'], 'days without advertising are days without a row' );
		foreach ( array( array( array( 'results' => array( self::ad( '2026-05-03', '11', 'x', 1 ) ) ) ), array( array( 'results' => array( self::ad( '2026-05-01', "1' OR", 'x', 1 ) ) ) ), array( array( 'results' => 'x' ) ), array( 'x' ) ) as $bad ) {
			$this->assertSame( 'bad_answer', ZANA_Feeds::ads_rows( $bad, '2026-05-01', '2026-05-02' )['why'] );
		}
	}

	private static function visit( string $day, ?string $name, array $m ): array {
		$v = static function ( $x ) { return array( 'value' => (string) $x ); };
		return array( 'dimensionValues' => array_map( $v, null === $name ? array( $day ) : array( $day, $name ) ), 'metricValues' => array_map( $v, $m ) );
	}

	public function test_website_rows_and_the_rest_of_a_long_list(): void {
		$all = ZANA_Feeds::web_rows( 'all', array( 'rows' => array( self::visit( '20260501', null, array( 10, 6, 8, 3, 25, 90.5, 2 ) ) ) ), '2026-05-01', '2026-05-01' );
		$this->assertSame( array( 'day' => '2026-05-01', 'kind' => 'all', 'name_key' => md5( '' ), 'name' => '', 'sessions' => 10, 'engaged' => 6, 'visitors' => 8, 'new_visitors' => 3, 'views' => 25, 'seconds' => 905, 'conversions' => 2.0 ), $all[0] );
		$rows = array();
		for ( $i = 0; $i < ZANA_Feeds::TOP + 3; $i++ ) {
			$rows[] = self::visit( '20260501', '/page-' . $i, array( 100 - $i, 1, 1 ) );
		}
		$got = ZANA_Feeds::web_rows( 'page', array( 'rows' => $rows ), '2026-05-01', '2026-05-01' );
		$this->assertCount( ZANA_Feeds::TOP + 1, $got );
		$this->assertSame( array( '(other)', 3 ), array( end( $got )['name'], end( $got )['sessions'] ), 'the rest is one row, and no visit is lost' );
		$this->assertSame( array(), ZANA_Feeds::web_rows( 'channel', array(), '2026-05-01', '2026-05-01' ) );
		$this->assertNull( ZANA_Feeds::web_rows( 'channel', array( 'rows' => array( self::visit( '20260502', 'Direct', array( 1 ) ) ) ), '2026-05-01', '2026-05-01' ), 'a day that was not asked for' );
	}

	public function test_which_days_are_due(): void {
		$s = array( 'account' => 'x', 'from' => '', 'through' => '', 'read_day' => '' );
		$this->assertSame( array( '2026-04-27', '2026-05-27', true ), ZANA_Feeds::due( 'ads', $s, '2026-05-28' ), 'the first read: a month up to yesterday' );
		$s = array( 'from' => '2026-04-27', 'through' => '2026-05-27', 'read_day' => '2026-05-28' ) + $s;
		$this->assertSame( array( '2026-04-01', '2026-04-26', false ), ZANA_Feeds::due( 'ads', $s, '2026-05-28' ), 'then the past, to the start of a month' );
		$s['from'] = '2026-04-01';
		$this->assertSame( array( '2026-03-01', '2026-03-31', false ), ZANA_Feeds::due( 'ads', $s, '2026-05-28' ) );
		$this->assertSame( array( '2026-04-27', '2026-05-28', true ), ZANA_Feeds::due( 'ads', $s, '2026-05-29' ), 'the next night: the days that may still change again' );
		$this->assertSame( array( '2026-05-24', '2026-05-28', true ), ZANA_Feeds::due( 'web', $s, '2026-05-29' ) );
		$this->assertSame( array( '2026-05-24', '2026-07-31', true ), ZANA_Feeds::due( 'web', $s, '2026-08-01' ), 'after a long pause: no day is left out' );
		$s['from'] = '2023-05-01';
		$this->assertNull( ZANA_Feeds::due( 'ads', $s, '2026-05-28' ), 'three years are enough' );
	}

	/* ── the question ────────────────────────────────────────────────────── */

	private static function ask( string $q, array $before = array() ): array {
		return ZANA_Feed_Block::wanted( $q, array_map( static function ( $x ) { return array( 'role' => 'user', 'content' => $x ); }, $before ), '2026-05-28' );
	}

	public function test_which_question_gets_which_figures(): void {
		zdz_test_ldg_reset();
		$this->assertSame( array(), self::ask( 'How were sales in April 2026?' )['feeds'] );
		$r = self::ask( 'What did we spend on ads in April 2026?' );
		$this->assertSame( array( array( 'ads' ), '2026-04-01', '2026-04-30' ), array( $r['feeds'], $r['spans'][0][0], $r['spans'][0][1] ) );
		$this->assertSame( array( 'web' ), self::ask( 'How many visitors did the website have in 2025?' )['feeds'] );
		$this->assertSame( array( 'ads', 'web' ), self::ask( 'Marketing and website traffic in 2025' )['feeds'] );
		$r = self::ask( 'How are the ads doing?' );
		$this->assertSame( array( '2026-04-28', '2026-05-27' ), array( $r['spans'][0][0], $r['spans'][0][1] ), 'no date: the last 30 days that can be read' );
		$r = self::ask( 'And in March 2026?', array( 'What did we spend on ads in April 2026?' ) );
		$this->assertSame( array( array( 'ads' ), '2026-03-01' ), array( $r['feeds'], $r['spans'][0][0] ) );
		$r = self::ask( 'And the website traffic?', array( 'What did we spend on ads in April 2026?' ) );
		$this->assertSame( array( array( 'web' ), '2026-04-01' ), array( $r['feeds'], $r['spans'][0][0] ) );
		$this->assertSame( array(), self::ask( 'Thanks', array( 'What did we spend on ads in April 2026?' ) )['feeds'] );
	}

	/* ── the two lists and the pack ──────────────────────────────────────── */

	public function test_a_pack_sets_the_two_lists_and_gives_them_back(): void {
		$files = array( 'mappings' => array( 'advertising' => array( 'lead_sources' => array( 'Paid search', 'paid SEARCH', '' ), 'channel_sources' => array( 'Organic Search' => 'Website', 'Direct' => '' ) ) ) );
		$this->assertCount( 2, ZANA_Feed_Block::pack_preview( $files ) );
		update_option( 'zana_ad_sources', array( 'Flyers' ) );
		$kept = ZANA_Feed_Block::pack_snapshot();
		ZANA_Feed_Block::pack_apply( $files );
		$this->assertSame( array( 'paid SEARCH' ), ZANA_Feed_Block::ad_sources(), 'one name once' );
		$this->assertSame( array( 'Organic Search' => 'Website' ), ZANA_Feed_Block::channel_sources() );
		ZANA_Feed_Block::pack_restore( $kept );
		$this->assertSame( array( array( 'Flyers' ), array() ), array( ZANA_Feed_Block::ad_sources(), ZANA_Feed_Block::channel_sources() ) );
		$this->assertSame( array(), ZANA_Feed_Block::pack_apply( array( 'mappings' => array() ) ) );
		$this->assertSame( 'refused', ZANA_Feed_Block::pack_preview( array( 'mappings' => array( 'advertising' => array( 'channel_sources' => 'x' ) ) ) )[0]['kind'] );
	}

	public function test_a_typed_list_reads_back(): void {
		$this->assertSame( array( 'Organic Search' => 'Website', 'Direct' => 'Phone = call' ), ZANA_Feed_Block::clean_map( "Organic Search = Website\nnothing\n Direct=Phone = call \n= x" ) );
		$this->assertSame( array( 'A', 'B' ), ZANA_Feed_Block::clean_list( "A\r\n\r\n B " ) );
	}
}
