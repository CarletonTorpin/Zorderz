<?php
/**
 * What an app may open to an account in Privacy View, beyond its requests: a page of its own by its address, itself in the
 * app list, its page sent with that list, its own phrases on the screen; and the words that mark a made-up record.
 *
 *   - A front page opens only when the app's own row says the address is the account's; its pattern must be held at both
 *     ends; its query keys are held to the row. Before the apps have loaded, only its shape is told, by the kept note.
 *   - An app may answer the list for one account; an app opened for its own small part keeps its registry verbs closed.
 *   - An app's phrase is kept only whole, exactly as written, and never when it is also somebody's name.
 *   - A test customer's name starts with the mark, whole words; the mark is the one name sent as written.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-view-gate-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/interface-zdz-app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-plugin-api.php';

/** A made-up app: a full-screen one whose page is given, or throws. */
class ZDZ_Test_Kpv_Page_App implements \Zorderz\App_Interface {
	public static $drawn = array();
	protected $c;
	private $page;
	public function __construct( array $c, $page ) { $this->c = $c + array( 'icon' => 'box', 'color' => '#123456' ); $this->page = $page; }
	public function get_config(): array { return $this->c; }
	public function render_mobile_view( int $user_id ): void {
		self::$drawn[] = $this->c['id'] . ':' . $user_id;
		if ( null === $this->page ) {
			echo '<p>half a page, then</p>';
			throw new RuntimeException( 'cannot draw' );
		}
		echo $this->page;
	}
}

final class PrivacyViewAppsPartTest extends TestCase {

	/** What the example app was asked about its page. */
	private $asked = array();

	protected function setUp(): void {
		ZDZ_Test_Kpv_Request::reset();
		ZDZ_Test_Kpv_Request::people();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		ZDZ_Privacy_View::new_view( 'Bcdf' );
		$this->asked                  = array();
		ZDZ_Test_Kpv_Page_App::$drawn = array();
	}

	protected function tearDown(): void {
		ZDZ_Test_Kpv_Request::reset();
		unset( $GLOBALS['wp_filter'] );
	}

	private static function filter( $hook, $fn ): void {
		$GLOBALS['zdz_test_filters'][ $hook ] = $fn;
	}

	/** An app with one page of its own: /card/<number>/, with ?photo=<16 hex> or ?download=pdf. */
	private function card_page( array $change = array() ): void {
		self::filter( 'zdz_privacy_view_front_pages', function ( $rows ) use ( $change ) {
			$rows[] = array_merge( array(
				'path' => '#^/card/(\d{1,6})/?$#',
				'keys' => array( 'photo' => '/\A[a-f0-9]{16}\z/', 'download' => '/\Apdf\z/', 'plain' ),
				'one'  => true,
				'ok'   => function ( $m ) { $this->asked[] = $m[1]; return '41' === $m[1]; },
			), $change );
			return $rows;
		} );
	}

	/* ── a page by its address ──────────────────────────────────────────────── */

	public function test_an_apps_page_opens_when_the_app_says_it_is_the_accounts(): void {
		$this->card_page();
		foreach ( array( '/card/41', '/card/41/' ) as $uri ) {
			$this->assertSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array(), array(), array( 'uri' => $uri ) ), $uri );
		}
		foreach ( array( array( 'photo' => '0123456789abcdef' ), array( 'download' => 'pdf' ), array( 'plain' => 'x' ) ) as $get ) {
			$this->assertSame( '', ZDZ_Test_Kpv_Request::hit( 'front', $get, array(), array( 'uri' => '/card/41/?' . http_build_query( $get ) ) ), (string) json_encode( $get ) );
		}
		$this->assertSame( array( '41', '41' ), $this->asked, 'asked once for each address in a request' );
		$this->assertSame( 'front:/card/42/', ZDZ_Test_Kpv_Request::hit( 'front', array(), array(), array( 'uri' => '/card/42/' ) ), 'somebody else\'s' );
	}

	public function test_one_thing_more_closes_it(): void {
		$this->card_page();
		foreach ( array(
			'a key it does not name'      => array( '/card/41/?view=all', array( 'view' => 'all' ) ),
			'a value it does not take'    => array( '/card/41/?photo=xyz', array( 'photo' => 'xyz' ) ),
			'two keys where one may come' => array( '/card/41/?download=pdf&photo=0123456789abcdef', array( 'download' => 'pdf', 'photo' => '0123456789abcdef' ) ),
			'a path below it'             => array( '/card/41/edit', array() ),
			'a path in front of it'       => array( '/x/card/41/', array() ),
			'an odd path'                 => array( '/card//41/', array() ),
		) as $what => $c ) {
			$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'front', $c[1], array(), array( 'uri' => $c[0] ) ), $what );
		}
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array(), array( 'a' => '1' ), array( 'uri' => '/card/41/', 'method' => 'POST' ) ), 'never by POST' );
		$_GET = array( 'plain' => array( 'x' ) );
		$this->assertFalse( ZDZ_Privacy_View::front_allowed( '/card/41/', array( 'plain' ) ), 'a list where a word belongs' );
	}

	public function test_it_is_found_below_a_home_in_a_folder(): void {
		$this->card_page();
		$_GET = array();
		$this->assertTrue( ZDZ_Privacy_View::front_allowed( '/shop/card/41/', array(), '/shop/' ) );
		$this->assertFalse( ZDZ_Privacy_View::front_allowed( '/card/41/', array(), '/shop/' ) );
		$this->assertFalse( ZDZ_Privacy_View::front_allowed( '/shopcard/41/', array(), '/shop' ) );
	}

	public function test_only_exactly_true_opens_it_and_an_error_does_not(): void {
		foreach ( array( function () { return 1; }, function () { return 'yes'; }, function () { throw new RuntimeException( 'x' ); }, 'no_such_function_here', null ) as $ok ) {
			ZDZ_Privacy_View::flush();
			$this->card_page( array( 'ok' => $ok ) );
			$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array(), array(), array( 'uri' => '/card/41/' ) ) );
		}
		ZDZ_Privacy_View::flush();
		$this->card_page();
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::MEMBER;
		$this->assertFalse( ZDZ_Privacy_View::own_page( '/card/41' ), 'the question is about an account in Privacy View' );
	}

	public function test_a_pattern_that_is_not_held_at_both_ends_is_no_page(): void {
		foreach ( array( '#/card/(\d+)#', '#^/card/(\d+)#', '#/card/(\d+)$#', '#^/card|/x$#', '#^/card/(\d+)$#m', '#^(/card$#', '/card/41', '#^/$#', '#^.*$#', 41, null, '#^/' . str_repeat( 'a', 400 ) . '$#' ) as $p ) {
			$d = ZDZ_Privacy_View::clean_declared( array( 'pages' => array( array( 'path' => $p ) ) ) );
			$this->assertSame( array(), $d['pages'], (string) json_encode( $p ) );
		}
		foreach ( array( '#^/card/(?:a|b)/$#', '~\A/card/[|]/\z~i', '#^/card/\|$#' ) as $p ) {
			$this->assertCount( 1, ZDZ_Privacy_View::clean_declared( array( 'pages' => array( array( 'path' => $p ) ) ) )['pages'], $p );
		}
		foreach ( array( array( 'bad key!' ), array( 'photo' => 'x' ), array( 'photo' => '/pdf/' ), array( 'photo' => 7 ) ) as $keys ) {
			$this->assertSame( array(), ZDZ_Privacy_View::clean_declared( array( 'pages' => array( array( 'path' => '#^/card$#', 'keys' => $keys ) ) ) )['pages'], 'a key it cannot hold closes the page: ' . json_encode( $keys ) );
		}
	}

	public function test_before_the_apps_load_only_its_shape_is_told_by_the_kept_note(): void {
		$this->card_page();
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::ADMIN;
		$this->assertTrue( ZDZ_Privacy_View::remember_declared( true ) );
		$note = $GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::DECLARED_OPT ];
		$this->assertSame( array( array( 'path' => '#^/card/(\d{1,6})/?$#', 'keys' => array( 'download' => '/\Apdf\z/', 'photo' => '/\A[a-f0-9]{16}\z/', 'plain' => '' ), 'one' => true ) ), $note['pages'], 'the note holds no callable' );
		unset( $GLOBALS['zdz_test_filters']['zdz_privacy_view_front_pages'] );
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::ACCOUNT;
		$this->assertSame( '', ZDZ_Test_Kpv_Request::early( 'front', array(), array(), array( 'uri' => '/card/42/' ) ), 'let by for now: the app is asked at the gate' );
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::early( 'front', array( 'view' => 'all' ), array(), array( 'uri' => '/card/42/?view=all' ) ) );
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::early( 'front', array(), array(), array( 'uri' => '/other/42/' ) ) );
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array(), array(), array( 'uri' => '/card/41/' ) ), 'at the gate, an app that has gone opens nothing' );
	}

	public function test_the_version_beacon_answers_it(): void {
		$this->assertSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array(), array(), array( 'uri' => '/zdz-version' ) ) );
		$this->assertSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array( 'cb' => '1' ), array(), array( 'uri' => '/zdz-version?cb=1' ) ) );
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array( 'x' => '1' ), array(), array( 'uri' => '/zdz-version?x=1' ) ) );
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'front', array(), array(), array( 'uri' => '/x/zdz-version' ) ) );
	}

	/* ── the app list ───────────────────────────────────────────────────────── */

	public function test_an_app_can_answer_the_list_for_one_account(): void {
		$seen = array();
		self::filter( 'zdz_privacy_view_allowed_apps', function ( $ids, $uid = null ) use ( &$seen ) {
			$seen[] = $uid;
			return 9 === $uid ? array_merge( $ids, array( 'example-app' ) ) : $ids;
		} );
		$this->assertTrue( ZDZ_Privacy_View::app_allowed( 'example-app' ), 'the signed-in account by default' );
		$this->assertTrue( ZDZ_Privacy_View::app_allowed( 'example-app', 9 ) );
		$this->assertFalse( ZDZ_Privacy_View::app_allowed( 'example-app', 5 ) );
		$this->assertTrue( ZDZ_Privacy_View::app_allowed( 'projects', 5 ), 'Core\'s own for every one' );
		$this->assertSame( array( 9, 9, 5, 5 ), $seen );
	}

	public function test_an_app_opened_for_its_own_part_keeps_its_verbs_closed(): void {
		self::filter( 'zdz_privacy_view_app_only', function ( $ids ) { return array_merge( $ids, array( 'example-app', 7 ) ); } );
		$this->assertSame( array( 'example-app' ), ZDZ_Privacy_View::app_only() );
		$this->assertTrue( ZDZ_Privacy_View::verb_app_closed( 'example-app', 9 ) );
		$this->assertFalse( ZDZ_Privacy_View::verb_app_closed( 'projects', 9 ) );
		$this->assertFalse( ZDZ_Privacy_View::verb_app_closed( 'example-app', 7 ), 'everybody else keeps them' );
		$this->assertFalse( ZDZ_Privacy_View::verb_app_closed( '', 9 ) );
	}

	public function test_a_full_screen_apps_page_comes_with_the_list_for_that_account_alone(): void {
		$full  = array( 'bridge_type' => 'ajax_html' );
		$apps  = array(
			new ZDZ_Test_Kpv_Page_App( $full + array( 'id' => 'example-full', 'name' => 'Example Full' ), '<div>the page</div>' ),
			new ZDZ_Test_Kpv_Page_App( $full + array( 'id' => 'example-other', 'name' => 'Example Other' ), '<div>not named</div>' ),
			new ZDZ_Test_Kpv_Page_App( $full + array( 'id' => 'example-broken', 'name' => 'Example Broken' ), null ),
			new ZDZ_Test_Kpv_Page_App( array( 'id' => 'example-frame', 'name' => 'Example Frame', 'bridge_type' => 'iframe' ), '<div>a frame has no page</div>' ),
			new ZDZ_Test_Kpv_Page_App( $full + array( 'id' => 'example-closed', 'name' => 'Example Closed' ), '<div>not on its list</div>' ),
		);
		$api   = ZDZ_Plugin_API::get_instance();
		$cache = new ReflectionProperty( $api, 'apps' );
		$cache->setAccessible( true );
		$was = $cache->getValue( $api );
		try {
			$cache->setValue( $api, null );
			self::filter( 'zdz_register_apps', function () use ( $apps ) { return $apps; } );
			self::filter( 'zdz_privacy_view_allowed_apps', function ( $ids ) { return array_merge( $ids, array( 'example-full', 'example-other', 'example-broken', 'example-frame' ) ); } );
			self::filter( 'zdz_privacy_view_page_apps', function ( $ids ) { return array( 'example-full', 'example-broken', 'example-frame', 'example-closed' ); } );
			$level = ob_get_level();
			ob_start();
			$got = array_column( $api->get_user_app_configs( 9 ), null, 'id' );
			$this->assertSame( '', (string) ob_get_clean(), 'nothing a page printed gets out' );
			$this->assertSame( $level, ob_get_level() );
			$this->assertSame( array( 'example-broken', 'example-frame', 'example-full', 'example-other' ), ( function ( $k ) { sort( $k ); return $k; } )( array_keys( $got ) ) );
			$this->assertSame( '<div>the page</div>', $got['example-full']['page_html'] ?? null );
			foreach ( array( 'example-other', 'example-broken', 'example-frame' ) as $id ) {
				$this->assertArrayNotHasKey( 'page_html', $got[ $id ], $id );
			}
			$this->assertSame( array( 'example-full:9', 'example-broken:9' ), ZDZ_Test_Kpv_Page_App::$drawn, 'no other page was drawn' );
			ZDZ_Test_Kpv_Page_App::$drawn = array();
			foreach ( $api->get_user_app_configs( 7 ) as $c ) {
				$this->assertArrayNotHasKey( 'page_html', $c, 'nobody else gets a page with the list' );
			}
			$this->assertSame( array(), ZDZ_Test_Kpv_Page_App::$drawn );
		} finally {
			$cache->setValue( $api, $was );
		}
	}

	/* ── an app's own phrases ───────────────────────────────────────────────── */

	public function test_an_apps_phrase_is_kept_whole_and_only_whole(): void {
		self::filter( 'zdz_privacy_view_app_phrases', function ( $p ) {
			return array_merge( $p, array( 'Harborview Signs Out', 'Pick up %d Harborview signs', 'Alex Riley', 'Oneword', 'Tilde~Phrase here', '<b>Bold</b> words', ' Leading Space', str_repeat( 'Long word ', 9 ), 41 ) );
		} );
		$this->assertSame( 'Harborview Signs Out', ZDZ_Privacy_View::mask_prose( 'Harborview Signs Out' ) );
		$this->assertSame( 'Pick up 12 Harborview signs', ZDZ_Privacy_View::mask_prose( 'Pick up 12 Harborview signs' ) );
		$this->assertSame( 'Harborview Signs Out', ZDZ_Privacy_View::mask_quiet( 'Harborview Signs Out' ) );
		foreach ( array( 'See Harborview Signs Out now', 'harborview Signs Out', 'Harborview  Signs Out', 'Pick up 123 Harborview signs', 'Pick up a Harborview signs' ) as $t ) {
			$this->assertStringNotContainsString( 'Harborview', ZDZ_Privacy_View::mask_prose( $t ), $t );
		}
		$this->assertStringNotContainsString( 'Alex', ZDZ_Privacy_View::mask_prose( 'Alex Riley' ), 'a phrase that is also a customer the coder knows is that customer' );
		$this->assertFalse( ZDZ_Privacy_View::app_phrase( 'Oneword' ) );
		$this->assertFalse( ZDZ_Privacy_View::app_phrase( 'Tilde~Phrase here' ) );
		$out = json_decode( (string) ZDZ_Privacy_View::mask_response( '{"label":"Harborview Signs Out","note":"Harborview said so"}', 'application/json' ), true );
		$this->assertSame( 'Harborview Signs Out', $out['label'] );
		$this->assertStringNotContainsString( 'Harborview', $out['note'] );
	}

	/* ── the words that mark a made-up record ───────────────────────────────── */

	public function test_the_test_mark_and_who_sets_it(): void {
		$this->assertSame( 'Test Customer', ZDZ_Privacy_View::test_mark() );
		$GLOBALS['zdz_test_options']['zagr_test_fixture'] = 'Practice Person';
		$this->assertSame( 'Practice Person', ZDZ_Privacy_View::test_mark() );
		$GLOBALS['zdz_test_options']['zest_test_fixture'] = ' Sample   Shopper ';
		$this->assertSame( 'Sample Shopper', ZDZ_Privacy_View::test_mark(), 'the Estimates app\'s before the Agreements app\'s' );
		$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::TEST_MARK_OPT ] = 'Demo Client';
		$this->assertSame( 'Demo Client', ZDZ_Privacy_View::test_mark(), 'this page\'s own before both' );
		foreach ( array( 'abc', 'Demo', 'one two three four five', '<b>Demo</b> Client', str_repeat( 'x', 41 ), '12345', array( 'Demo Client' ), '' ) as $bad ) {
			$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::TEST_MARK_OPT ] = $bad;
			$this->assertSame( 'Sample Shopper', ZDZ_Privacy_View::test_mark(), (string) json_encode( $bad ) );
		}
	}

	/** A word on its own could be the start of a customer's real name. */
	public function test_a_mark_of_one_word_marks_nobody(): void {
		foreach ( array( ZDZ_Privacy_View::TEST_MARK_OPT, 'zest_test_fixture', 'zagr_test_fixture' ) as $o ) {
			$GLOBALS['zdz_test_options'][ $o ] = 'Zinnia';
		}
		$this->assertSame( 'Test Customer', ZDZ_Privacy_View::test_mark() );
		$this->assertFalse( ZDZ_Privacy_View::is_test_name( 'Zinnia Riley' ) );
		$this->assertTrue( ZDZ_Privacy_View::is_test_name( 'Test Customer Riley' ) );
	}

	public function test_a_test_customers_name_starts_with_the_mark(): void {
		foreach ( array( 'Test Customer', 'test customer', 'TEST CUSTOMER 12', "Test  Customer\tRiley", 'Test Customer, Northtown', 'Test Customer (lamp)' ) as $n ) {
			$this->assertTrue( ZDZ_Privacy_View::is_test_name( $n ), $n );
		}
		foreach ( array( '', 'Customer', 'Riley Test Customer', 'Test Customers Union', 'Test Customer2', 'A Test Customer', null, array( 'Test Customer' ) ) as $n ) {
			$this->assertFalse( ZDZ_Privacy_View::is_test_name( $n ), (string) json_encode( $n ) );
		}
	}

	public function test_the_mark_is_sent_as_written_and_a_name_beside_it_is_not(): void {
		$GLOBALS['zdz_test_options']['zest_test_fixture'] = 'Zinnia Sample';
		$out = json_decode( (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'note' => 'Zinnia Sample at Northtown, and Zinnia alone', 'text' => 'ZINNIA SAMPLE' ) ), 'application/json' ), true );
		$this->assertStringContainsString( 'Zinnia Sample', $out['note'] );
		$this->assertSame( 1, substr_count( $out['note'], 'Zinnia' ), 'one word of the mark is a name like any other' );
		$this->assertSame( 'ZINNIA SAMPLE', $out['text'] );
		$GLOBALS['zdz_test_options']['zest_test_fixture'] = 'Zinnia';
		$this->assertStringNotContainsString( 'Zinnia', ZDZ_Privacy_View::mask_prose( 'It is for Zinnia today' ), 'a mark of one word never lets a name through' );
	}

	/* ── fields, and the grey picture ───────────────────────────────────────── */

	public function test_a_few_fields_are_read_more_closely(): void {
		$m = function ( $key, $v ) { return json_decode( (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( $key => $v ) ), 'application/json' ), true )[ $key ]; };
		$this->assertStringNotContainsString( 'Zinnia', (string) $m( 'phone', 'ask Zinnia' ), 'a phone field with something else in it is read as text' );
		$this->assertStringNotContainsString( 'Zinnia', (string) $m( 'invoice_number', 'ask Zinnia' ) );
		$this->assertSame( 'your administrator', $m( 'sent_to_name', 'your administrator' ) );
		$this->assertSame( 'You', $m( 'customer_name', 'You' ) );
		$this->assertNotSame( 'You there', $m( 'customer_name', 'You there' ) );
		$cursor = str_repeat( 'Ab9_-Zinnia', 6 );
		$this->assertSame( $cursor, $m( 'cursor', $cursor ), 'a sealed place in a list stays whole' );
		$this->assertNotSame( 'Zinnia Sample', $m( 'cursor', 'Zinnia Sample' ) );
	}

	public function test_the_placeholders_words_fit_the_square_a_tile_shows(): void {
		foreach ( array( array( 1600, 400 ), array( 300, 1200 ), array( 40, 40 ), array( 0, 0 ) ) as $s ) {
			$svg = ZDZ_Privacy_View::photo_placeholder( $s[0], $s[1], '2026-01-02 10:00:00', 41 );
			$this->assertSame( 3, preg_match_all( '#<text [^>]*font-size="(\d+)"[^>]*>([^<]+)</text>#', $svg, $t ) );
			$this->assertSame( array( 'Photo hidden', '2026-01-02' ), array( $t[2][0], $t[2][1] ) );
			$this->assertStringContainsString( '<title>Photo hidden · 2026-01-02 · Bcdf·', $svg );
			$side = min( $s[0] ? $s[0] : 800, $s[1] ? $s[1] : 600 );
			$this->assertTrue( 6 === (int) $t[1][0] || max( array_map( 'mb_strlen', $t[2] ) ) * 0.62 * (int) $t[1][0] <= $side * 0.81, 'inside the square: ' . $svg );
		}
		$this->assertSame( 2, substr_count( ZDZ_Privacy_View::photo_placeholder( 800, 600, '', 41 ), '<text ' ) );
	}

	/* ── one app's callback cannot take away what another added ───────────────── */

	public function test_an_app_can_only_add_to_the_lists_that_keep_something_hidden(): void {
		// as WordPress keeps them: a filter's callbacks on one object, by priority
		$on = function ( ...$fns ) {
			return (object) array( 'callbacks' => array( 5 => array( array( 'function' => array_shift( $fns ), 'accepted_args' => 1 ) ), 10 => array_map( function ( $f ) { return array( 'function' => $f, 'accepted_args' => 1 ); }, $fns ) ) );
		};
		$names = function ( ...$mine ) { return function ( $list ) use ( $mine ) { return array_values( array_unique( array_merge( $list, $mine ) ) ); }; };   // joins names, and would lose a row that is more than a name
		$alone = function ( ...$mine ) { return function () use ( $mine ) { return $mine; }; };                                                               // hands back its own and nothing else
		$GLOBALS['wp_filter'] = array(
			'zdz_privacy_view_net_actions'  => $on( function ( $rows ) { return $rows + array( 'example_notes' => array( 'own' => true ), 'example_page' => array( 'skip' => array( 'html' ) ) ); }, $names( 'example_list' ), $alone( 'example_other' ), function () { return 'no list'; } ),
			'zdz_privacy_view_secret_links' => $on( function ( $rows ) { $rows[] = array( 'path' => 'card', 'key' => 'words', 'whole' => 4 ); $rows[] = array( 'path' => 'share/s', 'key' => 'token' ); return $rows; }, $names( 'ticket' ), $alone( 'voucher' ) ),
			'zdz_privacy_view_app_only'     => $on( $names( 'example-notes' ), $alone( 'example-card' ), $names( 'example-notes', 'example-list' ) ),
		);
		$rows = ZDZ_Privacy_View_Net::rows();
		$this->assertSame( array( 'own' => true, 'skip' => array() ), $rows['example_notes'] ?? null, 'a row with an option is still there, with its option' );
		$this->assertSame( array( 'own' => false, 'skip' => array( 'html' ) ), $rows['example_page'] ?? null );
		foreach ( array_merge( ZDZ_Privacy_View_Net::ACTIONS, array( 'example_list', 'example_other' ) ) as $a ) {
			$this->assertSame( array( 'own' => false, 'skip' => array() ), $rows[ $a ] ?? null, $a );
		}
		$this->assertEqualsCanonicalizing( array( 'card', 'share/s', 'ticket', 'voucher' ), array_column( ZDZ_Privacy_View_Links::families(), 'path' ) );
		$this->assertSame( array( 'example-notes', 'example-card', 'example-list' ), ZDZ_Privacy_View::app_only(), 'each once' );
	}
}
