<?php
/**
 * Lessons: each person's own training page.
 *
 *   - An address is https, on this site, on one of the business's own domains or on a site an administrator listed, and
 *     carries no user name, password or port. It is checked when it is read too, so a value written another way opens
 *     nothing.
 *   - Exactly the people with a page have the app, and the admin tier. Never the shared device or an account in Privacy
 *     View, whatever is saved for them.
 *   - The card shows a person their own page and nobody else's; the admin tier sees which pages are set.
 *   - An Identity Pack lists the other sites, never a person's page.
 *
 * Saving, the settings page and its nonce are pinned by test-lessons-admin.php, in its own process.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return esc_html( $s ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
}
if ( ! defined( 'ZLES_APP_ID' ) ) {
	define( 'ZLES_APP_ID', 'zdz-lessons' );
}

require_once __DIR__ . '/WrittenByAPackAppsTest.php'; // its WordPress stubs, the Business Profile and the pack reader
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-privacy-view.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/interface-zdz-app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/lessons/includes/class-zles-pages.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/lessons/includes/class-zles-admin.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/lessons/includes/class-zles-widget-app.php';

final class LessonsTest extends TestCase {

	const PAGE = 'https://app.example.com/training/alex/';

	const ALEX   = 81; // a technician with a page
	const JORDAN = 82; // a technician without one
	const SAM    = 83; // sales, with a page on another site
	const RILEY  = 84; // the shared device, with a page
	const CASEY  = 85; // owner, without manage_options
	const BLAKE  = 86; // administrator
	const MORGAN = 87; // a technician whose stored address is not one
	const PV     = 88; // an account in Privacy View, with an administrator's role and a page

	protected function setUp(): void {
		$GLOBALS['zdz_test_user_roles'] = array( self::ALEX => array( 'zdz_tech' ), self::JORDAN => array( 'zdz_tech' ), self::SAM => array( 'zdz_sales' ), self::RILEY => array( 'zdz_general' ), self::CASEY => array( 'zdz_owner' ), self::BLAKE => array( 'administrator' ), self::MORGAN => array( 'zdz_tech' ), self::PV => array( 'administrator' ) );
		$GLOBALS['zdz_test_user_names'] = array( self::ALEX => 'Alex', self::JORDAN => 'Jordan', self::SAM => 'Sam', self::RILEY => 'Riley', self::CASEY => 'Casey', self::BLAKE => 'Blake', self::MORGAN => 'Morgan', self::PV => 'Assistant' );
		$GLOBALS['zdz_test_users']      = TeamRolesTest::users();
		$GLOBALS['zdz_test_user_meta']  = array(
			self::ALEX   => array( 'zles_page_url' => self::PAGE ),
			self::SAM    => array( 'zles_page_url' => 'https://videos.example.com/showcase/1001' ),
			self::RILEY  => array( 'zles_page_url' => self::PAGE ),
			self::MORGAN => array( 'zles_page_url' => 'http://app.example.com/training/old/' ),
			self::PV     => array( 'zles_page_url' => self::PAGE, 'zdz_privacy_view' => '1' ),
		);
		$GLOBALS['zdz_test_options']      = array( 'zles_hosts' => array( 'videos.example.com' ) );
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_current_user'] = self::BLAKE;
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Business_Profile::flush();
	}

	private static function card( int $uid ): string {
		return (string) ( new ZLES_Widget_App() )->render_dashboard_widget( $uid );
	}

	/* ── an address ───────────────────────────────────────────────────────────────────────── */

	public function test_a_page_on_the_businesss_own_sites_is_kept_as_typed(): void {
		foreach ( array( self::PAGE, ' ' . self::PAGE . "\n", 'https://App.Example.com/Training/?lesson=2#top', 'HTTPS://www.app.example.com', 'https://videos.example.com/1001' ) as $url ) {
			$this->assertSame( trim( $url ), ZLES_Pages::clean_url( $url ) );
		}
	}

	public function test_what_is_no_lessons_address(): void {
		$bad = array(
			'http'                       => 'http://app.example.com/training/',
			'another site'               => 'https://example.org/training/',
			'a look-alike site'          => 'https://app.example.com.example.org/',
			'one below an allowed site'  => 'https://other.videos.example.com/',
			'one above an allowed site'  => 'https://example.com/',
			'a name and password in it'  => 'https://alex:secret@app.example.com/',
			'a name in it'               => 'https://alex@app.example.com/',
			'a port'                     => 'https://app.example.com:8443/training/',
			'a script'                   => 'javascript:alert(1)',
			'data'                       => 'data:text/html,x',
			'a quote'                    => 'https://app.example.com/a"onmouseover=x',
			'an apostrophe'              => "https://app.example.com/a'b",
			'a backquote'                => 'https://app.example.com/a`b',
			'a tag'                      => 'https://app.example.com/<b>',
			'a backslash'                => 'https://app.example.com\\@example.org/',
			'a space'                    => 'https://app.example.com/a page/',
			'a control character'        => "https://app.example.com/a\x01page/",
			'a DEL character'            => "https://app.example.com/a\x7f/",
			'no scheme'                  => '//app.example.com/training/',
			'no site'                    => 'https:///training/',
			'a path'                     => '/training/alex/',
			'nothing'                    => '',
			'too long'                   => self::PAGE . str_repeat( 'a', 500 ),
			'a list'                     => array( self::PAGE ),
			'no text'                    => 12,
			'null'                       => null,
		);
		foreach ( $bad as $why => $raw ) {
			$this->assertSame( '', ZLES_Pages::clean_url( $raw ), $why );
		}
	}

	public function test_the_sites_a_page_may_be_on(): void {
		unset( $GLOBALS['zdz_test_options']['zles_hosts'] );
		$this->assertSame( array( 'app.example.com', 'www.app.example.com' ), ZLES_Pages::hosts(), 'with nothing set: this site' );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'web' => array( 'app_domain' => 'app.example.com', 'marketing_domain' => 'www.example.com' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( array( 'app.example.com', 'www.app.example.com', 'example.com', 'www.example.com' ), ZLES_Pages::hosts(), 'and the business\'s own domains, with and without www' );
		$GLOBALS['zdz_test_options']['zles_hosts'] = array( 'Videos.Example.com', 'no host', 'videos.example.com', 7, 'example.com' );
		$this->assertSame( array( 'videos.example.com', 'example.com' ), ZLES_Pages::more_hosts() );
		$this->assertCount( 5, ZLES_Pages::hosts(), 'each once' );
		$GLOBALS['zdz_test_filters']['zles_allowed_hosts'] = function ( $h ) { return array( $h[0], 'https://Lessons.example.com/x', '*.example.com', 'localhost', array() ); };
		$this->assertSame( array( 'app.example.com', 'lessons.example.com' ), ZLES_Pages::hosts(), 'the filter has the last word, and can add no pattern' );
		$GLOBALS['zdz_test_filters']['zles_allowed_hosts'] = function () { return 'videos.example.com'; };
		$this->assertSame( array(), ZLES_Pages::hosts(), 'a filter that gives no list allows nothing' );
		$this->assertSame( '', ZLES_Pages::url_for( self::ALEX ) );
	}

	public function test_a_list_of_sites_as_typed(): void {
		$l = ZLES_Pages::host_list( array( ' https://videos.example.com/page ', 'VIDEOS.example.com', '', 'http://example.com', 'exa mple.com', '-a.example.com', 'example', 'https://example.com:8443' ) );
		$this->assertSame( array( 'videos.example.com', 'example.com' ), $l['ok'] );
		$this->assertSame( array( 'http://example.com', 'exa mple.com', '-a.example.com', 'example' ), $l['refused'] );
		$many = ZLES_Pages::host_list( array_map( function ( $i ) { return "v$i.example.com"; }, range( 1, 25 ) ) );
		$this->assertCount( ZLES_Pages::MAX_HOSTS, $many['ok'] );
		$this->assertCount( 5, $many['refused'], 'one too many is said, not dropped' );
	}

	/* ── who ──────────────────────────────────────────────────────────────────────────────── */

	public function test_who_has_the_app(): void {
		$may = array( self::ALEX => true, self::SAM => true, self::CASEY => true, self::BLAKE => true, self::JORDAN => false, self::RILEY => false, self::MORGAN => false, self::PV => false, 0 => false, 999 => false );
		foreach ( $may as $uid => $yes ) {
			$this->assertSame( $yes, ZLES_Pages::may_open( $uid ), "user $uid" );
			if ( $yes ) {
				$this->assertStringNotContainsString( 'No lessons page is set for you yet.', self::card( $uid ), "the card for user $uid" );
			}
		}
		foreach ( array( self::RILEY, self::PV, 0 ) as $uid ) {
			$this->assertSame( '', self::card( $uid ), 'no card at all' );
		}
		$this->assertStringContainsString( 'No lessons page is set for you yet.', self::card( self::JORDAN ), 'an administrator gave them the app by hand: its tile opens a card that says why it is empty' );
		$this->assertSame( '', ZLES_Pages::url_for( self::RILEY ), 'never the shared device, whatever is saved for it' );
		$this->assertSame( '', ZLES_Pages::url_for( self::PV ), 'nor an account in Privacy View' );
		$this->assertFalse( ZLES_Pages::is_admin( self::PV ), 'whatever its role' );
		unset( $GLOBALS['zdz_test_options']['zles_hosts'] );
		$this->assertFalse( ZLES_Pages::may_open( self::SAM ), 'a site taken off the list takes its pages with it' );
	}

	public function test_a_person_sees_their_own_page_and_nobody_elses(): void {
		$html = self::card( self::ALEX );
		$this->assertStringContainsString( 'href="' . self::PAGE . '" target="_blank" rel="noopener noreferrer"', $html );
		$this->assertStringContainsString( '>Open my lessons</a>', $html );
		foreach ( array( 'videos.example.com', 'Sam', 'Lessons pages set', 'wp-admin', '<input', 'password"' ) as $never ) {
			$this->assertStringNotContainsString( $never, $html );
		}
	}

	public function test_the_admin_tier_sees_which_pages_are_set(): void {
		$html = self::card( self::BLAKE );
		$this->assertMatchesRegularExpression( '/Lessons pages set.*>Alex<.*>Sam</s', $html, 'by name' );
		foreach ( array( 'Riley', 'Assistant', 'Morgan', 'Open my lessons' ) as $never ) {
			$this->assertStringNotContainsString( $never, $html, 'never the shared device, Privacy View or an address that is none; no button with no page of their own' );
		}
		$this->assertStringContainsString( 'page=zles-pages', $html );
		$this->assertStringNotContainsString( 'page=zles-pages', self::card( self::CASEY ), 'where to set them: only for someone who may' );
		$GLOBALS['zdz_test_user_meta'] = array();
		$this->assertStringContainsString( 'No lessons page is set for anyone yet.', self::card( self::CASEY ) );
		$GLOBALS['zdz_test_user_meta'] = array( self::CASEY => array( 'zles_page_url' => self::PAGE ) );
		$this->assertStringContainsString( 'Open my lessons', self::card( self::CASEY ) );
	}

	public function test_the_app_as_the_launcher_gets_it(): void {
		$c = ( new ZLES_Widget_App() )->get_config();
		$this->assertSame( array( 'zdz-lessons', 'Lessons', 'graduation-cap', 'team', 'inline_widget' ), array( $c['id'], $c['nm'], $c['icon'], $c['cat'], $c['bridge_type'] ) );
		$this->assertNotContains( 'zdz_general', $c['roles'] );
	}

	/* ── an Identity Pack ─────────────────────────────────────────────────────────────────── */

	public function test_a_pack_lists_the_other_sites(): void {
		$root = sys_get_temp_dir() . '/zdz-pack-lessons-' . getmypid() . '-' . mt_rand();
		mkdir( $root . '/example-co', 0700, true );
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_identity_pack_paths'     => function () use ( $root ) { return array( $root ); },
			'zdz_identity_pack_consumers' => array( 'ZLES_Pages', 'register_pack' ),
		);
		file_put_contents( $root . '/example-co/rules.yml', "lessons:\n  allowed_hosts: [Lessons.example.org, \"not a site\"]\n  pages: { AA: \"https://app.example.com/a\" }\n" );
		try {
			$p = ZDZ_Identity_Pack::preview( 'example-co' );
			$this->assertSame( array( 'lessons.allowed_hosts' ), array_column( $p['changes'], 'path' ) );
			$this->assertSame( array( 'lessons.allowed_hosts' ), array_column( $p['refused'], 'path' ) );
			$this->assertContains( 'rules: lessons.pages.AA', $p['unconsumed'], 'whose page is where is never in a pack' );
			$this->assertSame( array( 'videos.example.com' ), ZLES_Pages::more_hosts(), 'a preview writes nothing' );
			ZDZ_Identity_Pack::apply( 'example-co', true );
			$this->assertSame( array( 'lessons.example.org' ), ZLES_Pages::more_hosts() );
			ZDZ_Identity_Pack::revert();
			$this->assertSame( array( 'videos.example.com' ), ZLES_Pages::more_hosts() );
			file_put_contents( $root . '/example-co/rules.yml', "lessons:\n  allowed_hosts: [\"nothing usable\"]\n" );
			ZDZ_Identity_Pack::apply( 'example-co', true );
			$this->assertSame( array( 'videos.example.com' ), ZLES_Pages::more_hosts(), 'a list with no site in it changes nothing' );
		} finally {
			unlink( $root . '/example-co/rules.yml' );
			rmdir( $root . '/example-co' );
			rmdir( $root );
		}
	}
}
