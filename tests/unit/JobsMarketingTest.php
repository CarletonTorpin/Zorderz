<?php
/**
 * The Marketing side of Projects, with the Route Planner's own answers:
 *
 *   - every item arrives in its section and its order, with only the fields the page draws;
 *   - each person sees their own and the admin tier everybody's, whatever an app answers;
 *   - an app that fails, or answers something else, costs only its own items, and the list says so;
 *   - an account in Privacy View has nothing of the team's, and its own only where an app answers for it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-logs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-hierarchy.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-my-next.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-marketing.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-privacy-view.php';

final class JobsMarketingTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const BO    = ZDZ_Test_Rpl::BO;
	const OWNER = ZDZ_Test_Rpl::OWNER;
	const PV    = ZDZ_Test_Rpl::PV;

	protected function setUp(): void {
		ZDZ_Test_Rpl::open();
		ZDZ_Test_Rpl::filter( 'zdz_marketing_items', array( 'ZRP_Mkt', 'filter_items' ) );
		ZDZ_Test_Rpl::filter( 'zdz_extra_allowed_apps', function ( $apps ) { return array_merge( (array) $apps, array( 'projects' ) ); } ); // all of them hold Projects
		$this->clock( '2026-01-05 16:00:00' );
		unset( $GLOBALS['wp_filter'] );
	}
	protected function tearDown(): void {
		ZJOB_Marketing::$now = null;
		unset( $GLOBALS['wp_filter'] );
		ZDZ_Test_Rpl::close();
	}

	private function clock( string $utc ): void {
		ZDZ_Test_Rpl::at( $utc );
		ZJOB_Marketing::$now = strtotime( $utc . ' UTC' );
	}

	/** Apps on the filter as WordPress keeps them: one callback after another. */
	private function apps( callable ...$apps ): void {
		$GLOBALS['wp_filter'] = array( 'zdz_marketing_items' => (object) array( 'callbacks' => array( 10 => array_map( function ( $f ) { return array( 'function' => $f, 'accepted_args' => 3 ); }, $apps ) ) ) );
	}

	/** An item as an app sends it, with these fields different. */
	private function sent( array $over = array() ): array {
		return $over + array( 'key' => 'signs:7', 'kind' => 'signs', 'app' => 'route-planner', 'title' => 'Yard signs', 'where' => 'Example Pkwy', 'mine' => true, 'section' => 'now', 'status' => 'out', 'open' => array( 'app' => 'route-planner', 'options' => array( 'mkt' => 7 ) ) );
	}

	private function parked( int $uid ): array {
		$it = ZDZ_Test_Rpl::log( $uid, 'trailer' );
		ZDZ_Test_Rpl::shoot( $uid, $it['id'], 'trailer_start', 40.0005, -90.0001 );
		return $it;
	}
	private function drop( int $uid, int $n = 1 ): array {
		$it = ZDZ_Test_Rpl::log( $uid, 'signs' );
		for ( $i = 0; $i < $n; $i++ ) {
			ZDZ_Test_Rpl::shoot( $uid, $it['id'], 'sign', 40.001 + $i * 0.001, -90.0 );
		}
		return $it;
	}

	public function test_the_route_planners_items_arrive_whole_and_in_their_sections(): void {
		ZDZ_Test_Rpl::roads();
		$this->parked( self::ANN );                       // mkt 1
		$this->drop( self::ANN, 2 );                      // mkt 2
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );          // mkt 3: no photo yet
		$got = ZJOB_Marketing::for_viewer( self::ANN );
		$this->assertSame( array( false, false, false, 1, '2026-01-05', 60 ), array( $got['everyone'], $got['mine'], $got['partial'], $got['sources'], $got['today'], $got['days'] ) );
		$this->assertSame( array( 'signs:3', 'trailer:1', 'signs:2' ), array_column( $got['items'], 'key' ), 'the one that waits for its photo first, then by when each is due' );
		$sent = array_column( ZRP_Mkt::filter_items( array(), self::ANN ), null, 'key' );
		foreach ( $got['items'] as $it ) {
			foreach ( array( 'kind', 'title', 'where', 'city', 'who', 'mine', 'placed', 'due', 'due_at', 'status', 'section', 'overdue', 'incomplete', 'missing_what', 'pin' ) as $k ) {
				$this->assertSame( $sent[ $it['key'] ][ $k ], $it[ $k ], $it['key'] . ' ' . $k );
			}
			$this->assertSame( $sent[ $it['key'] ]['open'], $it['open'] );
			$this->assertSame( (int) substr( strstr( $it['key'], ':' ), 1 ), $it['open']['options']['mkt'] );
			foreach ( $sent[ $it['key'] ]['count'] ?? array() as $k => $n ) {
				$this->assertSame( $n, $it['count'][ $k ] ?? null, $k );
			}
		}
		$this->assertArrayNotHasKey( 'id', $got['items'][0], 'and nothing the page does not draw' );
		$this->clock( '2026-01-06 09:00:00' );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'got' ) );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 2, 'act' => 'got' ) );
		$by = array_column( ZJOB_Marketing::for_viewer( self::ANN )['items'], 'section', 'key' );
		$this->assertSame( 'done', $by['signs:2'], 'picked up: done' );
		$this->clock( '2026-03-20 09:00:00' );
		$this->assertArrayNotHasKey( 'signs:2', array_column( ZJOB_Marketing::for_viewer( self::ANN )['items'], 'section', 'key' ) );
		$this->assertSame( 'older', array_column( ZJOB_Marketing::for_viewer( self::ANN, true )['items'], 'section', 'key' )['signs:2'] ?? '', 'and older once it is asked for' );
	}

	public function test_each_person_their_own_and_the_admin_tier_everybodys(): void {
		$this->parked( self::ANN );
		$this->drop( self::BO );
		$keys = function ( array $r ) { return array_column( $r['items'], 'key' ); };
		$this->assertSame( array( 'trailer:1' ), $keys( ZJOB_Marketing::for_viewer( self::ANN ) ) );
		$this->assertSame( array( 'signs:2' ), $keys( ZJOB_Marketing::for_viewer( self::BO ) ) );
		$all = ZJOB_Marketing::for_viewer( self::OWNER );
		$this->assertSame( array( true, array( 'trailer:1', 'signs:2' ) ), array( $all['everyone'], $keys( $all ) ) );
		$mine = ZJOB_Marketing::for_viewer( self::OWNER, false, true );
		$this->assertSame( array( true, array() ), array( $mine['mine'], $keys( $mine ) ), 'Mine narrows it' );
		$this->assertFalse( ZJOB_Marketing::for_viewer( self::ANN, false, true )['mine'], 'and means nothing to somebody whose list is their own' );
		foreach ( array( ZDZ_Test_Rpl::DEVICE, self::PV, 0 ) as $nobody ) {
			$this->assertSame( array( false, array() ), array( ZJOB_Marketing::may_see( $nobody ), ZJOB_Marketing::for_viewer( $nobody )['items'] ), (string) $nobody );
		}
		// The second lock: an app that hands somebody everybody's.
		$this->apps( function () { return array( $this->sent( array( 'mine' => false ) ), $this->sent( array( 'key' => 'signs:8', 'mine' => 1 ) ), $this->sent( array( 'key' => 'signs:9' ) ) ); } );
		$this->assertSame( array( 'signs:9' ), $keys( ZJOB_Marketing::for_viewer( self::ANN ) ), 'an item not marked as theirs, and marked so exactly, is not shown' );
		$this->assertCount( 3, ZJOB_Marketing::for_viewer( self::OWNER )['items'] );
	}

	public function test_a_site_with_no_marketing_has_no_marketing_side(): void {
		unset( $GLOBALS['zdz_test_filters']['zdz_marketing_items'] );
		$this->assertFalse( ZJOB_Marketing::switch_on( self::OWNER ) );
		$this->assertSame( array(), ZJOB_Marketing::for_viewer( self::OWNER )['items'] );
	}

	public function test_an_app_that_fails_costs_only_its_own_items_and_none_takes_anothers(): void {
		$this->apps(
			function ( $list ) { $list[] = $this->sent( array( 'key' => 'walk:1' ) ); return $list; },
			function () { throw new RuntimeException( 'no' ); },
			function () { return 'broken'; },
			function ( $list ) { return array_slice( $list, 1 ); },
			array( 'ZRP_Mkt', 'filter_items' )
		);
		$this->drop( self::ANN );
		$got = ZJOB_Marketing::for_viewer( self::ANN );
		$this->assertSame( array( true, array( 'walk:1', 'signs:1' ) ), array( $got['partial'], array_values( array_intersect( array( 'walk:1', 'signs:1' ), array_column( $got['items'], 'key' ) ) ) ) );
		$this->apps( function () { return array(); } );
		$this->assertFalse( ZJOB_Marketing::for_viewer( self::ANN )['partial'], 'nothing is an answer' );
		unset( $GLOBALS['wp_filter'] );
		foreach ( array( function () { throw new RuntimeException( 'no' ); }, function () { return null; } ) as $broken ) {
			ZDZ_Test_Rpl::filter( 'zdz_marketing_items', $broken );
			$got = ZJOB_Marketing::for_viewer( self::ANN );
			$this->assertSame( array( true, array() ), array( $got['partial'], $got['items'] ), 'the same where the filter is kept in another way' );
		}
	}

	public function test_an_item_is_rebuilt_field_by_field(): void {
		$whole = array(
			'key' => 'signs:7', 'kind' => 'signs', 'app' => 'route-planner', 'title' => 'Yard signs', 'where' => 'Example Pkwy', 'streets' => '', 'city' => 'Exampleton', 'who' => 'AE', 'mine' => true,
			'placed' => 'Mon, Jan 5, 4 pm', 'placed_at' => '2026-01-05T16:00', 'due' => 'Mon, Feb 2', 'due_at' => '2026-02-02', 'back' => '', 'back_at' => '', 'left' => '28 d left', 'out_for' => '2 d', 'promoting' => 'Bench repair',
			'status' => 'out', 'section' => 'now', 'overdue' => false, 'incomplete' => false, 'missing_what' => '', 'line' => '3 signs', 'photos' => 3, 'count' => array( 'total' => 3, 'live' => null ), 'pin' => array( 40.123457, -90.0 ),
			'open' => array( 'app' => 'route-planner', 'options' => array( 'mkt' => 7 ) ), 'next' => array( 'do' => 'pickup', 'label' => 'Pick up 3 signs' ),
		);
		$this->assertSame( $whole, ZJOB_Marketing::item( $whole + array( 'customer' => 'Casey', 'home_project' => ZDZ_Test_Rpl::PROJECT, 'color' => '#fff', 'signs' => array( 1 ) ) ), 'what it names, whole, and nothing else' );
		foreach ( array( 'no list' => 'x', 'no key' => array( 'key' => '' ), 'a key with a Project' => array( 'key' => 'signs:' . ZDZ_Test_Rpl::PROJECT ), 'a line under the key' => array( 'key' => "signs:7\n" ), 'no kind' => array( 'kind' => 'Yard Signs' ), 'no app' => array( 'app' => '', 'open' => null ) ) as $what => $bad ) {
			$this->assertNull( ZJOB_Marketing::item( is_array( $bad ) ? $bad + $whole : $bad ), $what );
		}
		$this->assertSame( 'route-planner', ZJOB_Marketing::item( array( 'app' => null ) + $whole )['app'], 'the app that opens it, where none is named' );
		$odd = ZJOB_Marketing::item( array(
			'who' => 'Alex Example', 'mine' => 1, 'section' => 'later', 'overdue' => 'yes', 'placed_at' => '2026-02-30', 'due_at' => '2026-02-02 25:00', 'back_at' => 'soon', 'photos' => '3', 'pin' => array( 0, 0 ), 'where' => array( 'x' ),
			'title' => str_repeat( "\xC3\xA9", 90 ), 'line' => "a\nb\x07", 'missing_what' => "\xC3\x28", 'count' => array( 'live' => -4, 'total' => '12', 'Bad Name' => 1, 'x' => array() ), 'next' => array( 'do' => 'pickup', 'label' => '' ), 'thumb' => 'https://elsewhere.example.com/x.jpg',
		) + $whole );
		$this->assertSame( array( '', false, 'now', false, '', '', '', 0, null, '', 'a b', '', null ), array( $odd['who'], $odd['mine'], $odd['section'], $odd['overdue'], $odd['placed_at'], $odd['due_at'], $odd['back_at'], $odd['photos'], $odd['pin'], $odd['where'], $odd['line'], $odd['missing_what'], $odd['next'] ), 'a name is not initials, and what does not fit is left empty' );
		$this->assertSame( 80, mb_strlen( $odd['title'] ) );
		$this->assertSame( array( 'live' => 0, 'total' => 12, 'x' => null ), $odd['count'] );
		$this->assertArrayNotHasKey( 'thumb', $odd );
		$url = 'https://app.example.com/?zdz_media=12&t=0123456789abcdef&s=thumb';
		$this->assertSame( $url, ZJOB_Marketing::item( array( 'thumb' => $url ) + $whole )['thumb'] );
		foreach ( array( array( 'mkt' => 1.5 ), array( 'mkt' => -1 ), array( 'Mkt' => 1 ), array( 'mkt' => array( 1 ) ), array( 'mkt' => 'a b' ), array( 7 ), 'x', array_combine( range( 'a', 'g' ), range( 1, 7 ) ) ) as $opts ) {
			$x = ZJOB_Marketing::item( array( 'open' => array( 'app' => 'route-planner', 'options' => $opts ) ) + $whole );
			$this->assertSame( array( null, null ), array( $x['open'], $x['next'] ), 'it can be shown and not opened: ' . json_encode( $opts ) );
		}
	}

	public function test_the_order_of_each_section(): void {
		$mk = function ( $key, $section, array $over = array() ) { return ZJOB_Marketing::item( $this->sent( array( 'key' => $key, 'section' => $section ) + $over ) ); };
		$in = array(
			$mk( 'o:1', 'older', array( 'back_at' => '2025-10-01' ) ), $mk( 'd:1', 'done', array( 'back_at' => '2026-01-02' ) ), $mk( 'd:2', 'done', array( 'back_at' => '2026-01-04' ) ),
			$mk( 'c:1', 'coming', array( 'placed_at' => '' ) ), $mk( 'c:2', 'coming', array( 'placed_at' => '2026-01-09' ) ), $mk( 'c:3', 'coming', array( 'placed_at' => '2026-01-08' ) ),
			$mk( 'n:1', 'now', array( 'due_at' => '2026-01-20' ) ), $mk( 'n:2', 'now', array( 'status' => 'due', 'due_at' => '2026-01-05' ) ), $mk( 'n:3', 'now', array( 'incomplete' => true ) ),
			$mk( 'n:4', 'now', array( 'overdue' => true, 'due_at' => '2026-01-03' ) ), $mk( 'n:5', 'now', array( 'overdue' => true, 'due_at' => '2026-01-02' ) ), $mk( 'n:7', 'now' ), $mk( 'n:6', 'now' ),
		);
		$this->assertSame( array( 'n:5', 'n:4', 'n:3', 'n:2', 'n:1', 'n:6', 'n:7', 'c:3', 'c:2', 'c:1', 'd:2', 'd:1', 'o:1' ), array_column( ZJOB_Marketing::order( $in ), 'key' ) );
		$many = array();
		for ( $i = 1; $i <= 700; $i++ ) {
			$many[] = $this->sent( array( 'key' => 'd:' . $i, 'section' => 'done', 'back_at' => '2026-01-01' ) );
		}
		$many[] = $this->sent( array( 'key' => 'n:1' ) );
		$this->apps( function () use ( $many ) { return $many; } );
		$got = ZJOB_Marketing::for_viewer( self::ANN )['items'];
		$this->assertSame( array( ZJOB_Marketing::MAX_OUT, 'n:1' ), array( count( $got ), $got[0]['key'] ), 'a list that is cut loses the end of Done, never what is out' );
	}

	public function test_the_home_card_asks_only_what_is_out(): void {
		$asked = array();
		$this->apps( function ( $l, $u, $o ) use ( &$asked ) { $asked = $o; return array( $this->sent(), $this->sent( array( 'key' => 'd:1', 'section' => 'done' ) ) ); } );
		$got = ZJOB_Marketing::for_viewer( self::ANN, false, false, true );
		$this->assertSame( array( array( 'days' => 1, 'mine' => false ), array( 'signs:7' ) ), array( $asked, array_column( $got['items'], 'key' ) ) );
	}

	public function test_the_account_in_privacy_view_has_its_own_list_or_none(): void {
		$this->parked( self::ANN );
		$this->assertFalse( ZJOB_Marketing::switch_on( self::PV ), 'closed until an app answers for it' );
		$this->assertSame( array(), ZJOB_Marketing::for_account( self::PV )['items'] );
		ZDZ_Test_Rpl::filter( 'zdz_marketing_items', function () { throw new LogicException( 'the team\'s list must not even be asked' ); } );
		ZDZ_Test_Rpl::filter( 'zdz_marketing_items_pv', function () {
			return array( $this->sent( array( 'key' => 'pvtest:1', 'mine' => false ) ), $this->sent( array( 'key' => 'walk:1', 'app' => 'doorhangers' ) ), $this->sent( array( 'key' => 'pvtest:2', 'open' => array( 'app' => 'jobs', 'options' => array() ) ) ), $this->sent( array( 'key' => 'pvtest:3', 'section' => 'older' ) ) );
		} );
		$this->assertFalse( ZJOB_Marketing::switch_on( self::PV ), 'and until an administrator opens it' );
		$GLOBALS['zdz_test_options']['zjob_privacy_view_mode'] = 'on';
		$this->assertTrue( ZJOB_Marketing::switch_on( self::PV ) );
		$this->assertFalse( ZJOB_Marketing::may_see( self::PV ), 'and still nothing of the team\'s' );
		$got = ZJOB_Marketing::for_account( self::PV );
		$this->assertSame( array( true, false, false, array( 'pvtest:1' ), true ), array( $got['test'], $got['everyone'], $got['partial'], array_column( $got['items'], 'key' ), $got['items'][0]['mine'] ), 'its own test logs, of the one app that keeps them' );
		$this->assertSame( array(), ZJOB_Marketing::for_account( self::ANN )['items'], 'nobody else is given that list' );
		foreach ( array( function () { throw new RuntimeException( 'no' ); }, function () { return 'x'; } ) as $broken ) {
			ZDZ_Test_Rpl::filter( 'zdz_marketing_items_pv', $broken );
			$this->assertTrue( ZJOB_Marketing::for_account( self::PV )['partial'] );
		}
	}

	public function test_the_week_starts_when_the_site_says(): void {
		$week = function ( $day, string $utc ) {
			$GLOBALS['zdz_test_options']['start_of_week'] = $day;
			ZJOB_Marketing::$now                          = strtotime( $utc . ' UTC' );
			return ZJOB_Marketing::week_start();
		};
		$this->assertSame( array( '2026-01-05', '2026-01-04', '2026-01-05', '2025-12-29', '2026-01-05' ), array( $week( 1, '2026-01-07 09:00:00' ), $week( 0, '2026-01-07 09:00:00' ), $week( 1, '2026-01-05 00:00:00' ), $week( 1, '2026-01-04 23:59:00' ), $week( 9, '2026-01-07 09:00:00' ) ) );
	}

	public function test_every_word_the_pages_ask_for_is_there(): void {
		$words = ZJOB_Marketing::words();
		$dir   = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/assets/js/';
		$js    = file_get_contents( $dir . 'marketing.js' ) . file_get_contents( $dir . 'marketing-card.js' );
		preg_match_all( "/(?:\\bt|row|many)\\((?:n, |[a-z.]+, |signs, |walks, )?'([A-Za-z]+)'(?:, '([A-Za-z]+)')?/", $js, $m );
		preg_match_all( "/^\\s*(?:trailer|signs|hangers): \\{ placed: '(\\w+)', due: '(\\w+)', back: '(\\w+)'/m", $js, $w );
		preg_match_all( "/(?:STATUS|APPS|PLAIN) = \\{([^}]*)\\}/", $js, $maps );
		preg_match_all( "/: '(\\w+)'/", implode( ' ', $maps[1] ), $x );
		$used = array_unique( array_filter( array_merge( $m[1], $m[2], $w[1], $w[2], $w[3], $x[1], array( 'hangers', 'trailers', 'signs', 'now', 'nowNote', 'coming', 'comingNote', 'done', 'doneNote', 'olderHead', 'olderNote' ) ) ) );
		$this->assertGreaterThan( 60, count( $used ) );
		$this->assertSame( array(), array_values( array_diff( $used, array_keys( $words ) ) ) );
		foreach ( $words as $k => $s ) {
			$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]|FreshBooks|Nutshell/u', $s, $k );
		}
	}
}
