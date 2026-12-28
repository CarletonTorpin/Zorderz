<?php
/**
 * A note on a photo reaches its person: the pure parts. What a save changed, who a note is addressed to, the words of the
 * notice, and that the platform's real alert router gives the notice the channels it should: the bell and the phone,
 * never e-mail by default, and a field role only when the organization opens the category to it.
 *
 * The whole of it, through the theme's own save, is in tests/unit/test-media-note-notice.php (its own process).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/notify-media-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-alert-router.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/inc/class-zml-note-notice.php';

final class MediaNoteNoticeTest extends TestCase {

	protected function tearDown(): void {
		zdz_notify_test_reset();
	}

	private static function layer( string $share, array $notes ): array {
		$strokes = array();
		foreach ( $notes as $id => $n ) {
			$strokes[] = null === $n ? array( 'id' => $id, 'k' => 'a' ) : array( 'id' => $id, 'k' => 'a', 'n' => $n );
		}
		return array( 'uid' => 8, 'share' => $share, 'people' => array(), 'strokes' => $strokes );
	}

	public function test_nothing_to_tell_for_a_drawing_only_its_maker_sees(): void {
		$c = ZML_Note_Notice::change( null, self::layer( 'private', array( 'a1' => 'hello' ) ) );
		$this->assertFalse( $c['shown'] );
		$this->assertSame( array(), $c['new_notes'] );
		$this->assertFalse( ZML_Note_Notice::change( self::layer( 'team', array( 'a1' => 'hello' ) ), null )['shown'], 'a cleared drawing' );
	}

	public function test_only_the_added_notes_are_news(): void {
		$c = ZML_Note_Notice::change( self::layer( 'team', array( 'a1' => 'hello' ) ), self::layer( 'team', array( 'a1' => 'hello', 'a2' => 'second', 'a3' => 'hello' ) ) );
		$this->assertSame( array( 'second', 'hello' ), $c['new_notes'], 'a second note with the same words is one too' );
		$this->assertTrue( $c['more_lines'] );
		$this->assertFalse( $c['edited'] );
	}

	public function test_nothing_changed(): void {
		$c = ZML_Note_Notice::change( self::layer( 'team', array( 'a1' => 'hello' ) ), self::layer( 'team', array( 'a1' => "hello " ) ) );
		$this->assertSame( array( 'shown' => true, 'new_notes' => array(), 'more_lines' => false, 'edited' => false ), $c );
	}

	public function test_a_corrected_note_is_an_edit_never_new_words(): void {
		$c = ZML_Note_Notice::change( self::layer( 'team', array( 'a1' => 'teh lid' ) ), self::layer( 'team', array( 'a1' => 'the lid' ) ) );
		$this->assertSame( array(), $c['new_notes'] );
		$this->assertTrue( $c['edited'] );
		$c = ZML_Note_Notice::change( self::layer( 'team', array( 'a1' => null ) ), self::layer( 'team', array( 'a1' => 'now with words' ) ) );
		$this->assertSame( array( 'now with words' ), $c['new_notes'], 'words added to an arrow that had none are new words' );
		$c = ZML_Note_Notice::change( self::layer( 'team', array( 'a1' => 'gone' ) ), self::layer( 'team', array( 'a1' => null ) ) );
		$this->assertTrue( $c['edited'] && array() === $c['new_notes'], 'words taken off an arrow' );
	}

	/** @dataProvider addressed_notes */
	public function test_who_a_note_is_addressed_to( string $note, string $want ): void {
		$this->assertSame( $want, ZML_Note_Notice::addressed( $note ) );
	}
	public function addressed_notes(): array {
		return array(
			'a name and a dash'       => array( 'Alex - here is the loose handle', 'alex' ),
			'a name and a colon'      => array( 'alex: look', 'alex' ),
			'an at sign and a comma'  => array( '@Alex, the handle', 'alex' ),
			'a long dash'             => array( "Alex \u{2014} see this", 'alex' ),
			'no name'                 => array( 'The handle is loose', '' ),
			'a name in the sentence'  => array( 'Alex said so', '' ),
			'a hyphen in a word'      => array( 'Cabinet-door handle is loose', '' ),
			'nothing before the dash' => array( ' - x', '' ),
			'a number'                => array( '12 - inch', '' ),
			'nothing after the name'  => array( 'Alex:', '' ),
		);
	}

	public function test_the_words_of_the_notice(): void {
		$this->assertSame( array( 'Jordan left a note on your photo', 'the handle' ), ZML_Note_Notice::words( 'Jordan', 'owner', true, array( 'the handle' ) ) );
		$this->assertSame( array( 'Jordan left a note on a photo', 'the handle' ), ZML_Note_Notice::words( 'Jordan', 'drew', false, array( 'the handle' ) ) );
		$this->assertSame( array( 'Alex wrote to you on a photo', 'Jordan - look' ), ZML_Note_Notice::words( 'Alex', 'addressed', false, array( 'Jordan - look' ) ) );
		$this->assertSame( array( 'Jordan drew on your photo', 'Open it to see the drawing.' ), ZML_Note_Notice::words( 'Jordan', 'owner', true, array() ) );
		$w = ZML_Note_Notice::words( 'Jordan', 'owner', true, array( str_repeat( 'x', 300 ), 'two' ) );
		$this->assertSame( 'Jordan left notes on your photo', $w[0] );
		$this->assertSame( ZML_Note_Notice::MSG_MAX, mb_strlen( $w[1] ), 'a long message is cut' );
	}

	public function test_the_real_router_gives_it_the_bell_and_the_phone_never_email(): void {
		$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'zdz_sales' ), 2 => array( 'zdz_owner' ), 3 => array( 'zdz_tech' ), 4 => array( 'zdz_mfg' ) );
		$router = ZDZ_Alert_Router::get_instance();
		ZML_Note_Notice::register_type( $router );
		$type = $router->get_types()[ ZML_Note_Notice::TYPE ] ?? null;
		$this->assertIsArray( $type );
		$this->assertSame( array( 'in_app', 'push' ), $type['default_channels'] );
		foreach ( array( 1, 2 ) as $uid ) {
			$this->assertSame( array( 'in_app', 'push' ), $router->resolve_channels( ZML_Note_Notice::TYPE, $uid ) );
		}
		$this->assertFalse( ZML_Note_Notice::would_email( 2 ) );
	}

	public function test_a_field_role_hears_it_once_the_organization_opens_job_notices_to_it(): void {
		$GLOBALS['zdz_test_user_roles'] = array( 3 => array( 'zdz_tech' ), 4 => array( 'zdz_mfg' ) );
		$router = ZDZ_Alert_Router::get_instance();
		ZML_Note_Notice::register_type( $router );
		$this->assertSame( array(), $router->resolve_channels( ZML_Note_Notice::TYPE, 3 ), 'as the platform ships: a field role gets no notices' );
		$GLOBALS['zdz_test_options'][ ZDZ_Alert_Router::OPT_ROLE_CATEGORY_GRANTS ] = array(
			'zdz_tech' => array( 'jobs' => array( 'in_app', 'push' ) ),
			'zdz_mfg'  => array( 'jobs' => array( 'in_app' ) ),
		);
		$this->assertSame( array( 'in_app', 'push' ), $router->resolve_channels( ZML_Note_Notice::TYPE, 3 ) );
		$this->assertSame( array( 'in_app' ), $router->resolve_channels( ZML_Note_Notice::TYPE, 4 ) );
	}

	public function test_an_administrator_who_switched_email_on_is_known(): void {
		$GLOBALS['zdz_test_user_roles'] = array( 2 => array( 'zdz_owner' ) );
		$GLOBALS['zdz_test_user_meta'][2]['zdz_alert_prefs'] = array( ZML_Note_Notice::TYPE => array( 'in_app', 'email' ) );
		ZML_Note_Notice::register_type( ZDZ_Alert_Router::get_instance() );
		$this->assertTrue( ZML_Note_Notice::would_email( 2 ), 'then the notice carries none of the note\'s words' );
	}

	public function test_only_a_save_of_a_drawing_is_listened_to(): void {
		$req = function ( string $route, string $method = 'POST' ) {
			return new class( $route, $method ) {
				private $r; private $m;
				public function __construct( $r, $m ) { $this->r = $r; $this->m = $m; }
				public function get_route() { return $this->r; }
				public function get_method() { return $this->m; }
			};
		};
		$ns = defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
		$this->assertSame( 12, ZML_Note_Notice::photo_of( $req( "/{$ns}/media/12/marks" ) ) );
		$this->assertSame( 12, ZML_Note_Notice::photo_of( $req( "/{$ns}/media/12/marks/share", 'post' ) ) );
		$this->assertSame( 0, ZML_Note_Notice::photo_of( $req( "/{$ns}/media/12/marks", 'GET' ) ) );
		$this->assertSame( 0, ZML_Note_Notice::photo_of( $req( "/{$ns}/media/12/marks/people" ) ) );
		$this->assertSame( 0, ZML_Note_Notice::photo_of( $req( "/x{$ns}/media/12/marks" ) ) );
		$this->assertSame( 0, ZML_Note_Notice::photo_of( null ) );
	}
}
