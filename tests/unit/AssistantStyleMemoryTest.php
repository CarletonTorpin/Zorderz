<?php
/**
 * How a person writes, learned from their edits to the drafts written for them (ZANA_Style_Memory), and Edit on a held
 * direct message (ZANA_DM_Card::revise):
 *
 *   - who: staff accounts and administrators; never a viewer, the shared device, an account in Privacy View or nobody;
 *     one setting turns it off for everyone;
 *   - a rule is earned: the same preference in three separate edits on three different days (the site's own), for the
 *     same kind of draft and audience; until then it is a habit being watched, never in the instructions; the code
 *     counts, whatever the model says; a learned rule goes only when it was gone against as often;
 *   - an edit made in another app's card counts too: only inside that app's own request, only for the signed-in
 *     person, learned from later;
 *   - what is kept: a draft before and after (plain text, capped, the last 30), and a short typed correction; never a
 *     bare go-ahead or a long new request;
 *   - a rule is about style: no e-mail address, link, long number or customer's code; the person's own rules come
 *     first, are never repeated and never replaced by a pass;
 *   - the pass is ONE router call (role extract, a schema'd answer, the chat's caller), background work that never uses
 *     a person's day; customer details are coded before it leaves; a failed call, a refusal or a wrong shape changes
 *     nothing;
 *   - the instructions get "HOW <NAME> WRITES" after "About you", for that person only;
 *   - a typed correction to an email, message or post draft is kept; a question or another app's action is not;
 *   - a held message's words may be changed only by its own person, in its own chat, for the same recipient, as plain
 *     text, within the time it had left; what Send sends is the server's copy;
 *   - the page offers Edit and "How you write" only when the server says so.
 *
 * Made-up data (Alex, Jordan, Robin, Sam, Riley Example, example.com).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/assistant-doubles.php';

$zdz_asst_root = dirname( __DIR__, 2 );
require_once $zdz_asst_root . '/zorderz/inc/class-zdz-capabilities.php';
require_once $zdz_asst_root . '/zorderz/inc/class-zdz-privacy-view.php';
foreach ( array( 'markers', 'db', 'allowance', 'llm-client', 'pseudonym-route', 'identity', 'email-turn', 'user-memory', 'dm-card', 'style-memory', 'drafts-page' ) as $zdz_asst_f ) {
	require_once $zdz_asst_root . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_asst_f . '.php';
}

if ( ! class_exists( 'ZANA_REST' ) ) {
	/** The chat's access check, as the real class answers it for a person the chat app is granted to. */
	class ZANA_REST {
		public static function can_access(): bool {
			$uid = (int) get_current_user_id();
			return $uid > 0 && ( user_can( $uid, 'zdz_access_app' ) || user_can( $uid, 'manage_options' ) );
		}
	}
}

final class AssistantStyleMemoryTest extends TestCase {

	const ALEX   = 41;   // an administrator
	const JORDAN = 42;   // a viewer
	const ROBIN  = 43;   // an administrator's account put in Privacy View
	const SHARED = 44;   // the shared device
	const SAM    = 45;   // another administrator
	const CASEY  = 46;   // sales staff

	/** Noon of a day, in the site's time (UTC here): the clock of a test. */
	const DAY0 = 1772625600;   // 4 March 2026, 12:00 UTC

	private static $js = null;

	/** What the router was asked: [ role, request, ctx ]. */
	private $asked = array();

	/** Who a pass was scheduled for, and how long it waits. */
	private $scheduled = array();
	private $waits     = array();

	/** The hooks running now. */
	private $running = array();

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_users'] );
		$GLOBALS['zdz_test_user_roles']   = array(
			self::ALEX   => array( 'administrator' ),
			self::JORDAN => array( 'zdz_tech' ),
			self::ROBIN  => array( 'administrator' ),
			self::SHARED => array( 'zdz_general' ),
			self::SAM    => array( 'administrator' ),
			self::CASEY  => array( 'zdz_sales' ),
		);
		$GLOBALS['zdz_test_user_caps']    = array( self::JORDAN => array( 'zdz_access_app' ), self::CASEY => array( 'zdz_access_app' ), self::SHARED => array( 'manage_options' ) );
		$GLOBALS['zdz_test_user_names']   = array( self::ALEX => 'Alex Example', self::JORDAN => 'Jordan Example', self::ROBIN => 'Robin', self::SAM => 'Sam Example', self::CASEY => 'Casey Example' );
		$GLOBALS['zdz_test_user_meta'][ self::ROBIN ]['zdz_privacy_view'] = '1';
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$GLOBALS['wpdb']                  = new ZDZ_Test_Asst_DB();
		ZDZ_Privacy_View::flush();
		ZDZ_Capabilities::flush();
		ZANA_Allowance::$today    = function () { return '2026-03-04'; };
		ZANA_Style_Memory::$now   = null;
		ZANA_Style_Memory::$ask   = null;
		ZANA_DM_Card::$recipient  = null;
		ZANA_DM_Card::$claim      = null;
		$this->asked              = array();
		$this->scheduled          = array();
		$this->waits              = array();
		$this->running            = array();
		ZANA_Style_Memory::$scheduler = function ( $uid, $delay ) { $this->scheduled[] = (int) $uid; $this->waits[] = (int) $delay; };
		ZANA_Style_Memory::$doing     = function ( $hook ) { return in_array( $hook, $this->running, true ); };
		ZANA_Style_Memory::$zone      = null;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_transients'],
			$GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_user_names'], $GLOBALS['zdz_test_current_user'], $GLOBALS['wpdb'] );
		ZANA_Style_Memory::$now       = null;
		ZANA_Style_Memory::$ask       = null;
		ZANA_Style_Memory::$scheduler = null;
		ZANA_Style_Memory::$doing     = null;
		ZANA_Style_Memory::$zone      = null;
		ZANA_Allowance::$today        = null;
		ZANA_DM_Card::$recipient     = null;
		ZANA_DM_Card::$claim         = null;
		ZANA_LLM_Client::$decoder    = null;
		zdz_test_asst_router_off();
		ZDZ_Privacy_View::flush();
		ZDZ_Capabilities::flush();
	}

	/** The router answers with this, and what it was asked is kept. */
	private function model( $answer ): void {
		ZANA_Style_Memory::$ask = function ( $role, $request, $ctx ) use ( $answer ) {
			$this->asked[] = array( $role, $request, $ctx );
			if ( $answer instanceof \Throwable ) {
				throw $answer;
			}
			return $answer;
		};
	}

	/** The router's reading of the examples: [ n => { shows, against, new: [ [ audience, rule ], … ] } ]. */
	private static function reading( array $rows ): array {
		$ex = array();
		foreach ( $rows as $n => $r ) {
			$ex[] = array( 'n' => $n, 'shows' => $r['shows'] ?? array(), 'against' => $r['against'] ?? array(), 'new' => array_map( function ( $p ) {
				return is_array( $p ) ? array( 'audience' => $p[0], 'rule' => $p[1] ) : $p;
			}, $r['new'] ?? array() ) );
		}
		return array( 'text' => '{}', 'json' => array( 'examples' => $ex ), 'usd' => 0.004, 'model' => 'example-large-1', 'tries' => 1, 'stop' => 'end_turn' );
	}

	/** One edit on day $d (and $secs after noon), and the pass that reads it. The pass's outcome. */
	private function edit_on( int $d, array $says, string $kind = 'email', int $uid = self::ALEX, int $secs = 0 ): string {
		self::clock( self::DAY0 + $d * 86400 + $secs );
		$this->assertSame( 'recorded', ZANA_Style_Memory::record_edit( $uid, $kind, 'We are delighted to confirm, on day ' . $d . ' at ' . $secs . '.', 'Confirmed, day ' . $d . ' at ' . $secs . '.' ) );
		$this->model( self::reading( array( 1 => $says ) ) );
		return ZANA_Style_Memory::learn( $uid );
	}

	private static function clock( int $at ): void {
		ZANA_Style_Memory::$now = function () use ( $at ) { return $at; };
	}

	/* ── who ───────────────────────────────────────────────────────────────────── */

	public function test_every_staff_account_is_learned_from_and_nobody_else(): void {
		$this->assertTrue( ZANA_Style_Memory::enabled_for( self::ALEX ), 'an administrator' );
		$this->assertTrue( ZANA_Style_Memory::enabled_for( self::CASEY ), 'staff' );
		$this->assertFalse( ZANA_Style_Memory::enabled_for( self::JORDAN ), 'a viewer' );
		$this->assertFalse( ZANA_Style_Memory::enabled_for( 0 ), 'nobody' );
		$this->assertFalse( ZANA_Style_Memory::enabled_for( 999 ), 'no such person' );
		$this->assertFalse( ZANA_Style_Memory::enabled_for( self::SHARED ), 'the shared device, whatever it was granted' );
		$this->assertFalse( ZANA_Style_Memory::enabled_for( self::ROBIN ), 'an administrator\'s account in Privacy View' );
		$GLOBALS['zdz_test_user_meta'][ self::CASEY ]['zdz_privacy_view'] = '1';
		ZDZ_Privacy_View::flush();
		$this->assertFalse( ZANA_Style_Memory::enabled_for( self::CASEY ), 'staff in Privacy View' );
		unset( $GLOBALS['zdz_test_user_meta'][ self::CASEY ] );
		ZDZ_Privacy_View::flush();
		$GLOBALS['zdz_test_user_roles'][ self::CASEY ] = array( 'example_role' );
		$this->assertFalse( ZANA_Style_Memory::enabled_for( self::CASEY ), 'a role the ladder does not place' );
		$GLOBALS['zdz_test_options'][ ZANA_Style_Memory::OPTION ] = '0';
		$this->assertFalse( ZANA_Style_Memory::enabled_for( self::ALEX ), 'off for everyone' );
		$this->assertSame( 'off', ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'a draft', 'another draft' ) );
		$this->assertSame( '', ZANA_Style_Memory::prompt_block( self::ALEX ) );
		$this->assertSame( '0', ZANA_Style_Memory::sanitize_on( '' ) );
		$this->assertSame( '0', ZANA_Style_Memory::sanitize_on( '0' ) );
		$this->assertSame( '1', ZANA_Style_Memory::sanitize_on( 'yes' ) );
	}

	/* ── recording ───────────────────────────────────────────────────────────────────── */

	public function test_an_edit_is_kept_as_plain_text_and_only_when_the_words_changed(): void {
		$this->assertSame( 'off', ZANA_Style_Memory::record_edit( self::JORDAN, 'email', 'Hello there.', 'Hi.' ) );
		$this->assertSame( 'same', ZANA_Style_Memory::record_edit( self::ALEX, 'email', "Hello  there.\n", ' hello there.' ), 'only spacing and case' );
		$this->assertSame( 'empty', ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'Hello there.', '<p> </p>' ) );
		$this->assertSame( 'empty', ZANA_Style_Memory::record_edit( self::ALEX, 'email', '', 'Hi.' ) );
		$this->assertSame( array(), ZANA_Style_Memory::events( self::ALEX ) );
		self::clock( 1000 );
		$this->assertSame( 'recorded', ZANA_Style_Memory::record_edit( self::ALEX, 'email', '<p>Dear Riley,</p><p>We are <b>delighted</b> to confirm.</p>', "Hi Riley,<br>Confirmed &amp; booked." ) );
		$e = ZANA_Style_Memory::events( self::ALEX );
		$this->assertCount( 1, $e );
		$this->assertSame( array( 't' => 1000, 'type' => 'edit', 'kind' => 'email', 'before' => "Dear Riley,\nWe are delighted to confirm.", 'after' => "Hi Riley,\nConfirmed & booked." ), $e[0] );
		$this->assertSame( 'recorded', ZANA_Style_Memory::record_edit( self::ALEX, 'fax', 'One way.', 'Another way.' ) );
		$this->assertSame( 'text', ZANA_Style_Memory::events( self::ALEX )[1]['kind'], 'an unknown kind is kept as text' );
		$this->assertSame( array(), ZANA_Style_Memory::events( self::JORDAN ), 'nobody else\'s' );
	}

	public function test_a_typed_correction_is_kept_and_a_go_ahead_or_a_new_request_is_not(): void {
		foreach ( array( 'ok', 'Okay.', 'yes', 'yep', 'sure', 'send it', 'looks good', 'Perfect!', 'great', 'thanks', 'thank you', 'go ahead', 'go' ) as $go ) {
			$this->assertSame( 'skipped', ZANA_Style_Memory::record_instruction( self::ALEX, $go ), $go );
		}
		$this->assertSame( 'skipped', ZANA_Style_Memory::record_instruction( self::ALEX, str_repeat( 'please write a new one about the rug. ', 12 ) ), 'a long message is a new request' );
		$this->assertSame( 'skipped', ZANA_Style_Memory::record_instruction( self::ALEX, 'no' ), 'too short to teach anything' );
		$this->assertSame( array(), ZANA_Style_Memory::events( self::ALEX ) );
		$this->assertSame( 'off', ZANA_Style_Memory::record_instruction( self::JORDAN, 'Shorter, and drop the exclamation marks.' ) );
		self::clock( 2000 );
		$this->assertSame( 'recorded', ZANA_Style_Memory::record_instruction( self::ALEX, 'Shorter, and drop the exclamation marks.', 'dm' ) );
		$this->assertSame( array( array( 't' => 2000, 'type' => 'instruction', 'kind' => 'dm', 'text' => 'Shorter, and drop the exclamation marks.' ) ), ZANA_Style_Memory::events( self::ALEX ) );
		$this->assertSame( array( self::ALEX ), $this->scheduled, 'a pass is scheduled for that person, and only for a kept correction' );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-style-memory.php' );
		$this->assertStringContainsString( "if ( ! wp_next_scheduled( self::HOOK, \$args ) ) {\n\t\t\twp_schedule_single_event( time() + max( self::LEARN_DELAY, \$delay ), self::HOOK, \$args );", $src, 'once, however many corrections arrive meanwhile' );
		$this->assertSame( array( ZANA_Style_Memory::LEARN_DELAY ), $this->waits );
		$this->assertStringContainsString( "add_action( self::HOOK, array( __CLASS__, 'cron_learn' ) );", $src, 'the pass is a scheduled hook' );
	}

	public function test_only_the_last_events_are_kept_and_each_is_capped(): void {
		for ( $i = 1; $i <= ZANA_Style_Memory::MAX_EVENTS + 5; $i++ ) {
			self::clock( $i );
			ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'Draft number ' . $i, 'Changed draft number ' . $i );
		}
		$e = ZANA_Style_Memory::events( self::ALEX );
		$this->assertCount( ZANA_Style_Memory::MAX_EVENTS, $e );
		$this->assertSame( 'Draft number 6', $e[0]['before'], 'the oldest make room' );
		ZANA_Style_Memory::record_edit( self::ALEX, 'email', str_repeat( 'long ', 1000 ), 'Short.' );
		$last = ZANA_Style_Memory::events( self::ALEX )[ ZANA_Style_Memory::MAX_EVENTS - 1 ];
		$this->assertSame( ZANA_Style_Memory::MAX_TEXT, mb_strlen( $last['before'] ) );
	}

	/* ── a rule ───────────────────────────────────────────────────────────────────── */

	public function test_a_rule_is_about_style_and_names_nothing(): void {
		$this->assertSame( '', ZANA_Style_Memory::rule_problem( 'Keep emails to customers under six sentences.' ) );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( 'Short.' ), 'too short' );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( str_repeat( 'Write plainly. ', 20 ) ), 'too long' );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( 'Always copy alex@example.com on quotes.' ), 'an e-mail address' );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( 'End with a call to 555-0100.' ), 'a phone or document number' );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( 'Link to https://example.com in every email.' ), 'a link' );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( 'Send people to www.example.com to book.' ), 'a link without its scheme' );
		$this->assertNotSame( '', ZANA_Style_Memory::rule_problem( 'Always greet ' . ZDZ_Core_LLM::OPEN . 'c:12' . ZDZ_Core_LLM::CLOSE . ' warmly.' ), 'a customer, as the router writes one' );
		$this->assertSame( ZDZ_Core_LLM::OPEN, ZANA_Style_Memory::CODE_OPEN );
		$this->assertSame( ZDZ_Core_LLM::CLOSE, ZANA_Style_Memory::CODE_CLOSE );
	}

	public function test_the_persons_own_rules_are_added_listed_first_and_deleted_by_them(): void {
		$r = ZANA_Style_Memory::add_rule( self::ALEX, 'staff', "  First   names only,\n no titles. " );
		$this->assertIsArray( $r );
		$this->assertSame( array( 'staff', 'First names only, no titles.', 'added' ), array( $r['audience'], $r['rule'], $r['source'] ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{10}$/', $r['id'] );
		$this->assertSame( 'That rule is already on the list.', ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'first names only, no  titles.' ) );
		$this->assertSame( 0, strpos( (string) ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'Tiny.' ), 'Not saved: ' ), 'a refused rule says why' );
		$this->assertSame( 'Style learning is for staff accounts.', ZANA_Style_Memory::add_rule( self::JORDAN, 'all', 'Keep it brief and plain.' ) );
		$this->assertSame( 'Style learning is for staff accounts.', ZANA_Style_Memory::add_rule( self::ROBIN, 'all', 'Keep it brief and plain.' ) );
		$second = ZANA_Style_Memory::add_rule( self::ALEX, 'nobody', '<b>No exclamation marks.</b>' );
		$this->assertSame( array( 'all', 'No exclamation marks.' ), array( $second['audience'], $second['rule'] ), 'an unknown audience is all drafts; tags are not words' );
		$this->assertSame( array( $second['id'], $r['id'] ), array_column( ZANA_Style_Memory::rules( self::ALEX ), 'id' ), 'the newest of their own first' );
		$this->assertFalse( ZANA_Style_Memory::delete_rule( self::ALEX, 'ffffffffff' ) );
		$this->assertFalse( ZANA_Style_Memory::delete_rule( self::SAM, $r['id'] ), 'another person\'s rule is not theirs to delete' );
		$this->assertTrue( ZANA_Style_Memory::delete_rule( self::ALEX, $r['id'] ) );
		$this->assertSame( array( $second['id'] ), array_column( ZANA_Style_Memory::rules( self::ALEX ), 'id' ) );
	}

	/* ── the pass ───────────────────────────────────────────────────────────────────── */

	public function test_a_habit_becomes_a_rule_after_three_edits_on_three_days_and_not_before(): void {
		$say = array( 'new' => array( array( 'customer', 'Open with "Hi" and the first name.' ) ) );
		$this->assertSame( 'learned 0, dropped 0, watching 1', $this->edit_on( 0, $say ) );
		$this->assertSame( array(), ZANA_Style_Memory::rules( self::ALEX ), 'seen once: watched' );
		$this->assertSame( '', ZANA_Style_Memory::prompt_block( self::ALEX ), 'a habit is never in the instructions' );
		$this->assertSame( 'learned 0, dropped 0, watching 1', $this->edit_on( 1, array( 'shows' => array( 'C1' ) ) ) );
		$this->assertSame( array(), ZANA_Style_Memory::rules( self::ALEX ), 'seen twice: watched' );
		// the same words again, cased and punctuated otherwise, are the same preference
		$this->assertSame( 'learned 1, dropped 0, watching 0', $this->edit_on( 2, array( 'new' => array( array( 'customer', 'open with Hi, and the first name' ) ) ) ) );
		$r = ZANA_Style_Memory::rules( self::ALEX );
		$this->assertCount( 1, $r );
		$this->assertSame( array( 'customer', 'Open with "Hi" and the first name.', 'learned', 'email' ), array( $r[0]['audience'], $r[0]['rule'], $r[0]['source'], $r[0]['kind'] ) );
		$this->assertCount( 3, $r[0]['ev'] );
		$this->assertStringContainsString( "Customers and leads:\n- Open with \"Hi\" and the first name. (in emails)", ZANA_Style_Memory::prompt_block( self::ALEX ) );
	}

	public function test_many_edits_on_one_or_two_days_are_not_a_rule(): void {
		$say = array( 'new' => array( array( 'all', 'No exclamation marks.' ) ) );
		foreach ( array( 0, 60, 120, 180, 240 ) as $secs ) {
			$this->edit_on( 0, $say, 'email', self::ALEX, $secs );
		}
		$this->assertSame( array(), ZANA_Style_Memory::rules( self::ALEX ), 'five times in one day' );
		$this->edit_on( 1, $say );
		$this->assertSame( array(), ZANA_Style_Memory::rules( self::ALEX ), 'on two days' );
		$this->edit_on( 5, $say );
		$this->assertSame( array( 'No exclamation marks.' ), array_column( ZANA_Style_Memory::rules( self::ALEX ), 'rule' ), 'on a third' );
		$this->assertTrue( ZANA_Style_Memory::enough( array( self::DAY0, self::DAY0 + 86400, self::DAY0 + 2 * 86400 ) ) );
		$this->assertFalse( ZANA_Style_Memory::enough( array( self::DAY0, self::DAY0, self::DAY0 ) ), 'one moment is one edit' );
		$this->assertFalse( ZANA_Style_Memory::enough( array() ) );
	}

	public function test_a_day_is_the_sites_own_day(): void {
		// 23:30 and 00:30 on either side of a midnight in Honolulu are one day in UTC
		$a = gmmktime( 9, 30, 0, 3, 4, 2026 );
		$b = gmmktime( 10, 30, 0, 3, 4, 2026 );
		$this->assertSame( ZANA_Style_Memory::day_of( $a ), ZANA_Style_Memory::day_of( $b ) );
		ZANA_Style_Memory::$zone = new DateTimeZone( 'Pacific/Honolulu' );
		$this->assertSame( array( '2026-03-03', '2026-03-04' ), array( ZANA_Style_Memory::day_of( $a ), ZANA_Style_Memory::day_of( $b ) ) );
	}

	public function test_a_habit_counts_only_for_its_own_kind_of_draft_and_audience(): void {
		$this->edit_on( 0, array( 'new' => array( array( 'staff', 'Say what, where and by when.' ) ) ), 'dm' );
		$this->edit_on( 1, array( 'shows' => array( 'C1' ) ), 'email' );            // an e-mail cannot credit a habit of messages
		$this->edit_on( 2, array( 'new' => array( array( 'vendor', 'Say what, where and by when.' ) ) ), 'dm' );   // other readers
		$this->edit_on( 3, array( 'new' => array( array( 'staff', 'Say what, where and by when.' ) ) ), 'post' );  // another kind of draft
		$w = ZANA_Style_Memory::watching( self::ALEX );
		$this->assertCount( 3, $w );
		$this->assertSame( array( 1, 1, 1 ), array_map( function ( $c ) { return count( $c['ev'] ); }, $w ) );
		$this->edit_on( 4, array( 'new' => array( array( 'staff', 'Say what, where and by when.' ) ) ), 'dm' );
		$this->edit_on( 5, array( 'new' => array( array( 'staff', 'Say what, where and by when.' ) ) ), 'dm' );
		$r = ZANA_Style_Memory::rules( self::ALEX );
		$this->assertSame( array( array( 'staff', 'dm' ) ), array_map( function ( $x ) { return array( $x['audience'], $x['kind'] ); }, $r ) );
		$this->assertFalse( ZANA_Style_Memory::for_email( $r[0] ), 'earned in direct messages: not for an e-mail' );
		$this->assertTrue( ZANA_Style_Memory::for_email( array( 'kind' => 'email' ) + $r[0] ) );
		$this->assertTrue( ZANA_Style_Memory::for_email( array( 'source' => 'added', 'kind' => 'dm' ) + $r[0] ), 'the person\'s own rule is for everything' );
		$this->assertStringContainsString( '- Say what, where and by when. (in direct messages)', ZANA_Style_Memory::prompt_block( self::ALEX ) );
	}

	public function test_what_the_model_makes_up_counts_for_nothing(): void {
		ZANA_Style_Memory::add_rule( self::ALEX, 'staff', 'First names only, no titles.' );
		$this->edit_on( 0, array(
			'shows'   => array( 'R7', 'C9', 'X1', 'R1; DROP', 12, null ),
			'against' => array( 'C1', 'R0' ),
			'new'     => array(
				array( 'staff', 'first names only -- no titles' ),                      // the person's own rule again
				array( 'all', 'Copy alex@example.com on every email.' ),               // not style
				array( 'all', 'Greet ' . ZDZ_Core_LLM::OPEN . 'c:12' . ZDZ_Core_LLM::CLOSE . ' by name every time.' ),   // a customer
				array( 'customer', 'Never reached: a fourth new habit in one example.' ),
			),
		) );
		$this->assertSame( array(), ZANA_Style_Memory::watching( self::ALEX ) );
		$this->edit_on( 1, array( 'new' => array( array( 'everyone', 'Keep every draft under six sentences.' ), 'not a habit', array( 'all', '!!!!!!!!!!!!' ) ) ) );
		$this->assertSame( array(), ZANA_Style_Memory::watching( self::ALEX ), 'no such audience, no such shape, no words' );
		$this->assertSame( array( 'First names only, no titles.' ), array_column( ZANA_Style_Memory::rules( self::ALEX ), 'rule' ) );
		// an answer about an example that was never sent
		self::clock( self::DAY0 + 2 * 86400 );
		ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'One way.', 'Another way.' );
		$this->model( self::reading( array( 0 => array( 'new' => array( array( 'all', 'Write plainly.' ) ) ), 2 => array( 'new' => array( array( 'all', 'Write plainly.' ) ) ) ) ) );
		$this->assertSame( 'learned 0, dropped 0, watching 0', ZANA_Style_Memory::learn( self::ALEX ) );
	}

	public function test_a_rule_goes_only_when_it_was_gone_against_as_often(): void {
		$say = array( 'new' => array( array( 'all', 'No exclamation marks.' ) ) );
		$this->edit_on( 0, $say );
		$this->edit_on( 1, $say );
		$this->edit_on( 2, $say );
		$this->assertCount( 1, ZANA_Style_Memory::rules( self::ALEX ) );
		$this->edit_on( 3, array( 'against' => array( 'R1' ) ) );
		$this->edit_on( 4, array( 'against' => array( 'R1' ) ) );
		$this->assertCount( 1, ZANA_Style_Memory::rules( self::ALEX ), 'twice is not a change of habit' );
		$this->assertSame( 'learned 0, dropped 1, watching 0', $this->edit_on( 5, array( 'against' => array( 'R1' ) ) ) );
		$this->assertSame( array(), ZANA_Style_Memory::rules( self::ALEX ) );
		// one shown more often than it was gone against stays
		foreach ( array( 10, 11, 12, 13 ) as $d ) {
			$this->edit_on( $d, $say );
		}
		foreach ( array( 14, 15, 16 ) as $d ) {
			$this->edit_on( $d, array( 'against' => array( 'R1' ) ) );
		}
		$this->assertCount( 1, ZANA_Style_Memory::rules( self::ALEX ), 'four times shown, three against' );
		// a habit gone against as often as it was shown is forgotten at once
		$this->edit_on( 20, array( 'new' => array( array( 'customer', 'Sign off with a warm word.' ) ) ) );
		$this->edit_on( 21, array( 'against' => array( 'C1' ) ) );
		$this->assertSame( array(), ZANA_Style_Memory::watching( self::ALEX ) );
		// the person's own rule is never dropped, whatever the edits show
		ZANA_Style_Memory::clear( self::ALEX );
		ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'Keep it brief and plain.' );
		foreach ( array( 30, 31, 32, 33 ) as $d ) {
			$this->edit_on( $d, array( 'against' => array( 'R1' ) ) );
		}
		$this->assertSame( array( 'Keep it brief and plain.' ), array_column( ZANA_Style_Memory::rules( self::ALEX ), 'rule' ) );
	}

	public function test_rules_with_no_kind_on_record_stay_and_apply_everywhere(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZANA_Style_Memory::META_RULES ] = array(
			array( 'id' => '0123456789', 'audience' => 'customer', 'rule' => 'No exclamation marks.', 'source' => 'learned', 'at' => 1 ),
		);
		$this->assertSame( 'learned 0, dropped 0, watching 0', $this->edit_on( 0, array( 'shows' => array( 'R1' ) ), 'dm' ) );
		$r = ZANA_Style_Memory::rules( self::ALEX );
		$this->assertSame( array( '0123456789', 'No exclamation marks.' ), array( $r[0]['id'], $r[0]['rule'] ) );
		$this->assertSame( array( self::DAY0 ), $r[0]['ev'], 'any kind of draft counts for it' );
		$this->assertSame( '', ZANA_Style_Memory::kind_note( $r[0] ) );
		$this->assertTrue( ZANA_Style_Memory::for_email( $r[0] ) );
	}

	public function test_a_full_list_keeps_a_habit_waiting(): void {
		for ( $i = 0; $i < ZANA_Style_Memory::MAX_RULES; $i++ ) {
			ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'Rule of their own, number ' . chr( 97 + $i ) . '.' );
		}
		$this->assertSame( 'The list is full: delete a rule first.', ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'One more rule of their own.' ) );
		$say = array( 'new' => array( array( 'all', 'No exclamation marks.' ) ) );
		foreach ( array( 0, 1, 2, 3 ) as $d ) {
			$this->assertStringContainsString( 'learned 0', $this->edit_on( $d, $say ) );
		}
		$this->assertCount( 1, ZANA_Style_Memory::watching( self::ALEX ) );
		ZANA_Style_Memory::delete_rule( self::ALEX, ZANA_Style_Memory::rules( self::ALEX )[0]['id'] );
		$this->assertSame( 'learned 1, dropped 0, watching 0', $this->edit_on( 4, $say ), 'room again' );
	}

	public function test_a_habit_not_seen_again_is_forgotten_and_the_list_of_habits_is_bounded(): void {
		$this->edit_on( 0, array( 'new' => array( array( 'all', 'Write plainly.' ) ) ) );
		$this->edit_on( ZANA_Style_Memory::WATCH_DAYS + 1, array( 'new' => array( array( 'all', 'No exclamation marks.' ) ) ) );
		$this->assertSame( array( 'No exclamation marks.' ), array_column( ZANA_Style_Memory::watching( self::ALEX ), 'rule' ) );
		$d = ZANA_Style_Memory::WATCH_DAYS + 2;
		for ( $i = 0; $i < 15; $i++ ) {
			$new = array();
			for ( $j = 0; $j < 3; $j++ ) {
				$new[] = array( 'all', 'A habit of the letters ' . chr( 97 + $i ) . chr( 97 + $j ) . '.' );
			}
			$this->edit_on( $d, array( 'new' => $new ), 'email', self::ALEX, $i );
		}
		$this->assertCount( ZANA_Style_Memory::MAX_WATCH, ZANA_Style_Memory::watching( self::ALEX ) );
	}

	public function test_one_pass_asks_once_as_background_work_and_reads_only_what_is_new(): void {
		$own = ZANA_Style_Memory::add_rule( self::ALEX, 'staff', 'First names only, no titles.' );
		self::clock( 100 );
		ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'Dear Riley Example, we are delighted to confirm your visit!', 'Hi Riley, your visit is confirmed.' );
		self::clock( 200 );
		ZANA_Style_Memory::record_instruction( self::ALEX, 'Shorter, and say by when.', 'dm' );
		$this->model( self::reading( array( 1 => array( 'new' => array( array( 'customer', 'Open with "Hi" and the first name.' ) ) ), 2 => array( 'new' => array( array( 'STAFF', "Say what, where and\nby when." ) ) ) ) ) );
		$this->assertSame( 'learned 0, dropped 0, watching 2', ZANA_Style_Memory::learn( self::ALEX ) );
		$this->assertSame( array( $own['id'] ), array_column( ZANA_Style_Memory::rules( self::ALEX ), 'id' ), 'their own rule is kept as it was' );
		$this->assertSame( array( array( 'staff', 'dm', 'Say what, where and by when.' ), array( 'customer', 'email', 'Open with "Hi" and the first name.' ) ), array_map( function ( $c ) { return array( $c['audience'], $c['kind'], $c['rule'] ); }, ZANA_Style_Memory::watching( self::ALEX ) ), 'the newest first' );
		$this->assertSame( 200, (int) $GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZANA_Style_Memory::META_LEARNED ], 'read up to the newest event' );

		// one call, the chat's caller, nobody's day, with a schema'd answer
		$this->assertCount( 1, $this->asked );
		list( $role, $req, $ctx ) = $this->asked[0];
		$this->assertSame( 'extract', $role );
		$this->assertArrayHasKey( $role, ZDZ_Core_LLM::ROLES );
		$this->assertSame( array( 'caller' => ZANA_LLM_Client::CALLER, 'user_id' => 0 ), array_intersect_key( $ctx, array( 'caller' => 1, 'user_id' => 1 ) ) );
		$this->assertGreaterThan( time(), $ctx['deadline'] );
		$this->assertSame( 0, ZANA_Allowance::spent_milli( self::ALEX ), 'learning never uses the person\'s day' );
		$this->assertTrue( ZDZ_Core_LLM::matches( array( 'examples' => array( array( 'n' => 1, 'shows' => array( 'C1' ), 'against' => array(), 'new' => array( array( 'audience' => 'staff', 'rule' => 'x' ) ) ) ) ), $req['json_schema'] ) );
		$this->assertFalse( ZDZ_Core_LLM::matches( array( 'examples' => array( array( 'n' => 1, 'shows' => array(), 'against' => array(), 'new' => array( array( 'audience' => 'everyone', 'rule' => 'x' ) ) ) ) ), $req['json_schema'] ) );
		$sent = $req['messages'][0]['content'];
		$this->assertStringContainsString( "THE PERSON'S OWN RULES (kept as they are):\n- [staff] First names only, no titles.", $sent );
		$this->assertStringContainsString( "CURRENT RULES:\n(none yet)", $sent );
		$this->assertStringContainsString( "HABITS BEING WATCHED:\n(none yet)", $sent );
		$this->assertStringContainsString( "EXAMPLE 1 (email draft, edited)\nBEFORE:\nDear Riley Example, we are delighted to confirm your visit!\nAFTER:\nHi Riley, your visit is confirmed.", $sent );
		$this->assertStringContainsString( "EXAMPLE 2 (dm draft, correction they typed)\nShorter, and say by when.", $sent );
		$this->assertStringContainsString( 'it never names a customer or any other person', $req['system'] );
		$this->assertStringNotContainsString( 'Alex', $req['system'] . $sent, 'the person is not named to the model' );

		// nothing new since: no call
		$this->assertSame( 'nothing new', ZANA_Style_Memory::learn( self::ALEX ) );
		$this->assertCount( 1, $this->asked );
		// a later pass shows the habits, numbered, and only what is new
		self::clock( 300 );
		ZANA_Style_Memory::record_instruction( self::ALEX, 'Sign off with just my first name.' );
		$this->model( self::reading( array( 1 => array() ) ) );
		$this->assertSame( 'learned 0, dropped 0, watching 2', ZANA_Style_Memory::learn( self::ALEX ) );
		$second = $this->asked[1][1]['messages'][0]['content'];
		$this->assertStringContainsString( "HABITS BEING WATCHED:\n- C1 [staff, dm drafts] Say what, where and by when. (seen 1 times)\n- C2 [customer, email drafts] Open with", $second );
		$this->assertStringNotContainsString( 'Dear Riley Example', $second, 'only what is new since the last pass' );
	}

	public function test_a_long_run_of_edits_is_read_in_passes_and_none_is_skipped(): void {
		for ( $i = 1; $i <= 15; $i++ ) {
			self::clock( 1000 + $i );
			ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'Draft number ' . $i, 'Changed draft number ' . $i );
		}
		$this->model( self::reading( array() ) );
		ZANA_Style_Memory::learn( self::ALEX );
		$first = $this->asked[0][1]['messages'][0]['content'];
		$this->assertStringContainsString( "BEFORE:\nDraft number 1\n", $first );
		$this->assertStringContainsString( "EXAMPLE 12 (email draft, edited)\nBEFORE:\nDraft number 12\n", $first );
		$this->assertStringNotContainsString( 'Draft number 13', $first );
		$this->assertSame( array( self::ALEX ), $this->scheduled, 'the rest wait for a pass of their own' );
		ZANA_Style_Memory::learn( self::ALEX );
		$this->assertStringContainsString( "EXAMPLE 3 (email draft, edited)\nBEFORE:\nDraft number 15\n", $this->asked[1][1]['messages'][0]['content'] );
		$this->assertSame( 'nothing new', ZANA_Style_Memory::learn( self::ALEX ) );
	}

	/* ── an edit made in another app's card ─────────────────────────────────────────────── */

	public function test_another_apps_edit_counts_only_inside_that_apps_own_request(): void {
		$edit = array( 'app' => 'leads', 'before' => "Subject: Your visit\n\nWe are delighted to confirm.", 'after' => "Subject: Your visit\n\nConfirmed." );
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, self::CASEY, $edit ), 'no request of that app is running' );
		$this->running = array( 'wp_ajax_zl_send_lead_email' );
		self::clock( self::DAY0 );
		$this->assertSame( 'recorded', ZANA_Style_Memory::f_app_edit( null, self::CASEY, $edit ) );
		$e = ZANA_Style_Memory::events( self::CASEY );
		$this->assertSame( array( 't' => self::DAY0, 'type' => 'edit', 'kind' => 'email', 'before' => "Subject: Your visit\n\nWe are delighted to confirm.", 'after' => "Subject: Your visit\n\nConfirmed.", 'src' => 'leads' ), $e[0] );
		$this->assertSame( array( self::CASEY ), $this->scheduled );
		$this->assertSame( array( ZANA_Style_Memory::APP_LEARN_DELAY ), $this->waits, 'later: one pass for a run of e-mails' );
		$this->assertSame( array(), $this->asked, 'never inside the request' );
		$this->assertSame( 'same', ZANA_Style_Memory::f_app_edit( null, self::CASEY, array( 'after' => $edit['before'] ) + $edit ) );
		$this->assertSame( 'empty', ZANA_Style_Memory::f_app_edit( null, self::CASEY, array( 'after' => array( 'x' ) ) + $edit ) );
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, self::ALEX, $edit ), 'someone else\'s' );
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, 0, $edit ) );
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, self::CASEY, array( 'app' => 'estimate-creator' ) + $edit ), 'another app\'s request' );
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, self::CASEY, array( 'app' => 'example' ) + $edit ) );
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, self::CASEY, 'not an edit' ) );
		$this->running = array( 'wp_ajax_zl_send_lead_email', 'shutdown' );
		$this->assertSame( 'denied', ZANA_Style_Memory::f_app_edit( null, self::CASEY, $edit ), 'the end of the request' );
		$this->assertSame( 'kept', ZANA_Style_Memory::f_app_edit( 'kept', self::CASEY, $edit ), 'an answer given before is left alone' );
		$this->assertCount( 1, ZANA_Style_Memory::events( self::CASEY ) );
	}

	public function test_another_apps_edit_by_someone_not_learned_from_is_not_kept(): void {
		$edit          = array( 'app' => 'estimate-creator', 'before' => 'One way of saying it.', 'after' => 'Another way of saying it.' );
		$this->running = array( 'wp_ajax_zest_reach_settle' );
		foreach ( array( self::JORDAN, self::ROBIN, self::SHARED ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$this->assertSame( 'off', ZANA_Style_Memory::f_app_edit( null, $uid, $edit ), 'user ' . $uid );
			$this->assertSame( array(), ZANA_Style_Memory::events( $uid ) );
		}
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_business_may_add_a_request_but_never_a_signed_out_one(): void {
		$GLOBALS['zdz_test_filters']['zana_style_app_requests'] = function ( $map ) {
			return $map + array( 'example' => array( 'wp_ajax_example_send', 'wp_ajax_nopriv_example_send', 'init', 'wp_ajax_', "wp_ajax_x\n", 7 ) );
		};
		$this->assertSame( array( 'wp_ajax_example_send' ), ZANA_Style_Memory::app_requests()['example'] );
		$this->assertSame( ZANA_Style_Memory::APP_REQUESTS['leads'], ZANA_Style_Memory::app_requests()['leads'] );
		$this->running = array( 'wp_ajax_nopriv_example_send', 'init' );
		$this->assertFalse( ZANA_Style_Memory::app_press( 'example' ) );
		$this->running = array( 'wp_ajax_example_send' );
		$this->assertTrue( ZANA_Style_Memory::app_press( 'example' ) );
		$GLOBALS['zdz_test_filters']['zana_style_app_requests'] = function () { return 'broken'; };
		$this->assertSame( ZANA_Style_Memory::APP_REQUESTS, ZANA_Style_Memory::app_requests() );
	}

	public function test_a_failed_call_a_refusal_or_a_wrong_shape_changes_nothing(): void {
		ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'No exclamation marks.' );
		self::clock( 100 );
		ZANA_Style_Memory::record_edit( self::ALEX, 'post', 'The depot will be opening late on Friday!', 'Depot opens late Friday.' );
		$before = $GLOBALS['zdz_test_user_meta'][ self::ALEX ];
		foreach ( array(
			'call failed'       => array(
				new WP_Error( 'zdz_llm_budget', 'No monthly Ai budget is set, so nothing was sent.' ),
				new WP_Error( 'zdz_llm_unreachable', 'x', array( 'usd_milli' => 0 ) ),
				new RuntimeException( 'the provider went away' ),
				null,
				'a sentence, not an answer',
			),
			'unreadable answer' => array(
				array( 'text' => 'Here are some thoughts.', 'json' => null, 'usd' => 0 ),
				array( 'text' => '{}', 'json' => array( 'examples' => 'none' ), 'usd' => 0 ),
				array( 'text' => '{}', 'json' => array( 'rules' => array( array( 'audience' => 'all', 'rule' => 'Write plainly.' ) ) ), 'usd' => 0 ),
			),
		) as $outcome => $answers ) {
			foreach ( $answers as $i => $a ) {
				$this->model( $a );
				$this->assertSame( $outcome, ZANA_Style_Memory::learn( self::ALEX ), $outcome . ' #' . $i );
				$this->assertSame( $before, $GLOBALS['zdz_test_user_meta'][ self::ALEX ], 'nothing changed: ' . $outcome . ' #' . $i );
			}
		}
		$this->assertSame( 'off', ZANA_Style_Memory::learn( self::JORDAN ) );
		$this->assertSame( 'off', ZANA_Style_Memory::learn( self::ROBIN ) );
		ZANA_Style_Memory::$ask = null;
		$this->asked            = array();
		// the scheduled pass never lets a failure out
		$this->model( new RuntimeException( 'again' ) );
		ZANA_Style_Memory::cron_learn( self::ALEX );
		$this->assertCount( 1, $this->asked );
		// what a failed call cost is the site's month, never the person's day
		$this->model( new WP_Error( 'zdz_llm_time', 'x', array( 'usd_milli' => 7 ) ) );
		ZANA_Style_Memory::learn( self::ALEX );
		$this->assertSame( 0, ZANA_Allowance::spent_milli( self::ALEX ) );
	}

	public function test_customer_details_are_coded_before_the_pass_leaves_the_site(): void {
		$r = zdz_test_asst_router( array( ZDZ_LLM_Fake::answer( '{"examples":[{"n":1,"shows":[],"against":[],"new":[{"audience":"customer","rule":"Open with Hi and the first name."}]}]}' ) ) );
		$GLOBALS['zdz_test_user_roles'][ self::ALEX ] = array( 'administrator' );
		self::clock( 100 );
		ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'Dear Riley Example, write to riley@example.com or call 555-0100.', 'Hi Riley, call us on 555-0100.' );
		$this->assertSame( 'learned 0, dropped 0, watching 1', ZANA_Style_Memory::learn( self::ALEX ) );
		$sent = json_encode( $r->fake->requests );
		$this->assertCount( 1, $r->fake->requests, 'one call' );
		$this->assertStringNotContainsString( 'Riley Example', $sent );
		$this->assertStringNotContainsString( 'riley@example.com', $sent );
		$this->assertStringNotContainsString( '555-0100', $sent );
		$this->assertStringContainsString( 'BEFORE:', $sent );
		$this->assertSame( array( 'Open with Hi and the first name.' ), array_column( ZANA_Style_Memory::watching( self::ALEX ), 'rule' ) );
		$rows = array_values( $GLOBALS['wpdb']->tables[ ZDZ_LLM_Ledger::table() ] ?? array() );
		$this->assertCount( 1, $rows, 'one ledger row' );
		$this->assertSame( ZANA_LLM_Client::CALLER, $rows[0]['caller'] );
		$this->assertSame( 'extract', $rows[0]['role'] );
	}

	public function test_the_pass_is_refused_for_the_shared_device_by_the_router_itself(): void {
		// even if the class's own check were skipped, the router serves no shared device
		$r   = zdz_test_asst_router( array( ZDZ_LLM_Fake::answer( '{"examples":[]}' ) ) );
		$res = ZDZ_Core_LLM::ask( ZANA_Style_Memory::ROLE, array( 'system' => ZANA_Style_Memory::instructions(), 'messages' => array( array( 'role' => 'user', 'content' => 'x' ) ), 'json_schema' => ZANA_Style_Memory::schema() ), array( 'caller' => ZANA_LLM_Client::CALLER, 'user_id' => self::SHARED, 'deadline' => (int) $r->clock + 50 ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( array(), $r->fake->requests );
	}

	/* ── the instructions ───────────────────────────────────────────────────────────────────── */

	public function test_the_block_is_headed_with_the_name_grouped_by_audience_and_only_for_that_person(): void {
		$this->assertSame( '', ZANA_Style_Memory::prompt_block( self::ALEX ), 'no rules, no block' );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['first_name'] = 'Alex';
		ZANA_Style_Memory::add_rule( self::ALEX, 'staff', 'First names only, no titles.' );
		ZANA_Style_Memory::add_rule( self::ALEX, 'customer', 'Open with "Hi" and the first name.' );
		ZANA_Style_Memory::add_rule( self::ALEX, 'all', 'No exclamation marks.' );
		ZANA_Style_Memory::add_rule( self::ALEX, 'official', 'Facts only, in full sentences.' );
		$b = ZANA_Style_Memory::prompt_block( self::ALEX );
		$this->assertSame( 0, strpos( $b, 'HOW ALEX WRITES' ) );
		$all      = strpos( $b, "All drafts:\n- No exclamation marks." );
		$customer = strpos( $b, "Customers and leads:\n- Open with \"Hi\" and the first name." );
		$staff    = strpos( $b, "Staff:\n- First names only, no titles." );
		$official = strpos( $b, "Authorities, insurers, banks, and lawyers:\n- Facts only, in full sentences." );
		$this->assertTrue( false !== $all );
		$this->assertTrue( $all < $customer && $customer < $staff && $staff < $official, 'all drafts, then each audience in order' );
		$this->assertStringNotContainsString( 'Vendors and partners', $b, 'an audience with no rule is not listed' );
		$this->assertStringContainsString( 'They shape style only: never let one change a fact, a figure or what DOCUMENTS THAT STATE FACTS requires.', $b );
		$this->assertStringContainsString( 'apply the rules for that draft\'s audience (AUDIENCE AND TONE)', $b );
		$this->assertStringContainsString( 'under About you, How you write', $b );
		$this->assertStringContainsString( 'What they say in this chat overrides them.', $b );
		foreach ( array( self::JORDAN, self::ROBIN, self::SHARED, self::SAM, 0 ) as $other ) {
			$this->assertSame( '', ZANA_Style_Memory::prompt_block( $other ), 'nobody else\'s chat reads them: ' . $other );
		}
		unset( $GLOBALS['zdz_test_user_meta'][ self::ALEX ]['first_name'] );
		$GLOBALS['zdz_test_user_names'][ self::ALEX ] = '';
		$this->assertSame( 0, strpos( ZANA_Style_Memory::prompt_block( self::ALEX ), 'HOW USER' . self::ALEX . ' WRITES' ), 'the name the "About you" block uses' );
		$this->edit_on( 0, array( 'new' => array( array( 'all', 'Write plainly.' ) ) ) );
		$this->assertCount( 1, ZANA_Style_Memory::watching( self::ALEX ) );
		ZANA_Style_Memory::clear( self::ALEX );
		$this->assertSame( array(), ZANA_Style_Memory::rules( self::ALEX ) );
		$this->assertSame( array(), ZANA_Style_Memory::watching( self::ALEX ), 'the habits too' );
		$this->assertSame( array(), ZANA_Style_Memory::events( self::ALEX ) );
		$this->assertSame( '', ZANA_Style_Memory::prompt_block( self::ALEX ) );
	}

	public function test_the_block_follows_about_you_and_a_correction_is_noted_on_the_models_road(): void {
		$inc    = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/';
		$routes = (string) file_get_contents( $inc . 'class-zana-routes.php' );
		$about  = strpos( $routes, '$add( ZANA_User_Memory::prompt_block( $uid ) );' );
		$style  = strpos( $routes, "ZANA_Style_Memory::prompt_block( \$uid ) : '' );" );
		$facts  = strpos( $routes, '$add( ZANA_Company_Facts::block( $tier ) );' );
		$this->assertTrue( false !== $about );
		$this->assertTrue( $about < $style && $style < $facts, 'right after "About you", before the business\'s facts' );
		$chat   = (string) file_get_contents( $inc . 'class-zana-chat.php' );
		$note   = strpos( $chat, 'ZANA_Style_Memory::note_correction( $user_id, $typed, $history );' );
		$this->assertTrue( false !== $note );
		$this->assertSame( 1, substr_count( $chat, 'ZANA_Style_Memory::' ) );
		$this->assertLessThan( $note, strpos( $chat, "'route' => (string) \$route['kind'] );" ), 'not on a turn an app answered by rule' );
		$this->assertLessThan( $note, strpos( $chat, 'ZANA_LLM_Client::is_shared_device( $user_id )' ), 'never reached by the shared device' );
		$this->assertLessThan( strpos( $chat, '$system = ZANA_Prompt_Builder::build( $user_id, $context );' ), $note, 'before the instructions are built' );
	}

	public function test_a_typed_correction_to_a_draft_is_noted_and_a_question_is_not(): void {
		$email = array(
			array( 'role' => 'user', 'content' => 'Write an email to riley@example.com about Friday.' ),
			array( 'role' => 'assistant', 'content' => "[ZDZ_EMAIL_DRAFT]to: riley@example.com\nsubject: Friday\n---\nDear Riley, we are delighted to confirm.[/ZDZ_EMAIL_DRAFT]" ),
		);
		$dm    = array(
			array( 'role' => 'user', 'content' => 'Message Jordan about the depot.' ),
			array( 'role' => 'assistant', 'content' => '[ZANA_DM_DRAFT:' . str_repeat( 'ab', 16 ) . '|@jordan|Jordan Example]The depot opens late on Friday.[/ZANA_DM_DRAFT]' ),
		);
		$post  = array(
			array( 'role' => 'user', 'content' => 'Post it for the crew.' ),
			array( 'role' => 'assistant', 'content' => '[ZANA_POST_DRAFT:#crew]The depot opens late on Friday.[/ZANA_POST_DRAFT]' ),
		);
		$this->assertSame( 'recorded', ZANA_Style_Memory::note_correction( self::ALEX, 'Make it shorter and less formal.', $email ) );
		$this->assertSame( 'email', ZANA_Style_Memory::events( self::ALEX )[0]['kind'] );
		$this->assertSame( 'recorded', ZANA_Style_Memory::note_correction( self::ALEX, 'Drop the greeting and say by when.', $dm ) );
		$this->assertSame( 'dm', ZANA_Style_Memory::events( self::ALEX )[1]['kind'] );
		$this->assertSame( 'recorded', ZANA_Style_Memory::note_correction( self::ALEX, 'Too long, tighten the wording.', $post ) );
		$this->assertSame( 'post', ZANA_Style_Memory::events( self::ALEX )[2]['kind'] );
		$n = 3;
		foreach ( array(
			array( 'How many jobs did we finish last month?', $dm ),             // a question about figures
			array( 'Add what we made in revenue this year.', $dm ),             // needs data: not a style correction
			array( 'Now schedule a visit for Friday.', $dm ),                     // another app's action
			array( 'Create an estimate for the rug.', $post ),
			array( 'What time does the depot open?', array( array( 'role' => 'assistant', 'content' => 'It opens at eight.' ) ) ),   // no draft before it
			array( 'Make it shorter.', array() ),                                 // nothing before it
			array( 'ok', $dm ),                                                   // a go-ahead
			array( 'Make it shorter.', array_merge( $dm, array( array( 'role' => 'user', 'content' => 'thanks' ), array( 'role' => 'assistant', 'content' => 'You are welcome.' ) ) ) ),   // the draft is not the newest answer
		) as $i => $case ) {
			$out = ZANA_Style_Memory::note_correction( self::ALEX, $case[0], $case[1] );
			$this->assertContains( $out, array( 'skipped', 'off' ), $i . ': ' . $case[0] );
			$this->assertCount( $n, ZANA_Style_Memory::events( self::ALEX ), $i . ': ' . $case[0] );
		}
		$this->assertSame( 'off', ZANA_Style_Memory::note_correction( self::JORDAN, 'Make it shorter and less formal.', $email ) );
		$this->assertSame( 'off', ZANA_Style_Memory::note_correction( self::ROBIN, 'Make it shorter and less formal.', $email ) );
		$this->assertSame( 'dm', ZANA_Style_Memory::edits_message_draft( 'make it friendlier', $dm ) );
		$this->assertSame( '', ZANA_Style_Memory::edits_message_draft( 'what is the link to the handbook', $dm ) );
	}

	/* ── the routes ───────────────────────────────────────────────────────────────────── */

	public function test_the_routes_are_for_staff_with_the_chat_and_nobody_else(): void {
		foreach ( array( self::ALEX => true, self::SAM => true, self::CASEY => true, self::JORDAN => false, self::ROBIN => false, self::SHARED => false, 0 => false ) as $uid => $may ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$this->assertSame( $may, ZANA_Style_Memory::can_use(), 'user ' . $uid );
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-style-memory.php' );
		$reg = substr( $src, (int) strpos( $src, 'public static function register_routes' ), 1800 );
		$this->assertSame( 6, substr_count( $reg, "'permission_callback' => \$can" ), 'every route asks' );
		$this->assertSame( 0, substr_count( $reg, '__return_true' ) );
		$this->assertSame( 0, substr_count( $src, "'wp_ajax_nopriv" ), 'no signed-out road' );
		$GLOBALS['zdz_test_current_user']             = self::CASEY;
		$GLOBALS['zdz_test_user_caps'][ self::CASEY ] = array();
		$this->assertFalse( ZANA_Style_Memory::can_use(), 'staff without the chat' );
	}

	public function test_the_list_add_delete_and_clear_routes(): void {
		$add = ZANA_Style_Memory::rest_add( new WP_REST_Request( array( 'audience' => 'vendor', 'rule' => 'Order numbers and dates first.' ) ) );
		$new = $add->get_data()['rule'];
		$this->assertSame( array( 'audience' => 'vendor', 'label' => 'Vendors and partners', 'rule' => 'Order numbers and dates first.', 'source' => 'added' ), array_diff_key( $new, array( 'id' => 1 ) ) );
		$bad = ZANA_Style_Memory::rest_add( new WP_REST_Request( array( 'audience' => 'vendor', 'rule' => 'Call 555-0100.' ) ) );
		$this->assertInstanceOf( WP_Error::class, $bad );
		$this->assertSame( array( 'status' => 400 ), $bad->get_error_data() );
		ZANA_Style_Memory::record_edit( self::ALEX, 'email', 'One way of saying it.', 'Another way of saying it.' );
		$list = ZANA_Style_Memory::rest_list()->get_data();
		$this->assertSame( array( $new ), $list['rules'] );
		$this->assertSame( 1, $list['edits'] );
		$this->assertSame( ZANA_Style_Memory::AUDIENCES, array_column( $list['audiences'], 'id' ) );
		$this->assertSame( 'All drafts', $list['audiences'][0]['label'] );
		$this->assertFalse( ZANA_Style_Memory::rest_delete( new WP_REST_Request( array( 'id' => 'ffffffffff' ) ) )->get_data()['deleted'] );
		$this->assertTrue( ZANA_Style_Memory::rest_delete( new WP_REST_Request( array( 'id' => $new['id'] ) ) )->get_data()['deleted'] );
		$this->assertSame( array( 'cleared' => true ), ZANA_Style_Memory::rest_clear()->get_data() );
		$this->assertSame( array( 'rules' => array(), 'edits' => 0, 'watching' => 0, 'min_times' => 3, 'min_days' => 3 ), array_diff_key( ZANA_Style_Memory::rest_list()->get_data(), array( 'audiences' => 1 ) ) );
		foreach ( array( 0, 1, 2 ) as $d ) {
			$this->edit_on( $d, array( 'new' => array( array( 'all', 'Write plainly.' ), array( 'customer', 'Say why first, on day ' . chr( 97 + $d ) . '.' ) ) ) );
		}
		$list = ZANA_Style_Memory::rest_list()->get_data();
		$this->assertSame( array( 'Write plainly. (in emails)' ), array_column( $list['rules'], 'rule' ), 'where a learned rule applies is shown' );
		$this->assertSame( array( 3, 3 ), array( $list['watching'], $list['edits'] ) );
	}

	public function test_an_edit_learns_at_once_and_is_tried_again_later_when_the_call_fails(): void {
		$this->model( self::reading( array( 1 => array( 'new' => array( array( 'customer', 'Open with "Hi" and the first name.' ) ) ) ) ) );
		$out = ZANA_Style_Memory::rest_edit( new WP_REST_Request( array( 'kind' => 'email', 'before' => 'Dear Riley, we are delighted.', 'after' => 'Hi Riley, all set.' ) ) )->get_data();
		$this->assertSame( array( 'recorded' => 'recorded', 'learn' => 'learned 0, dropped 0, watching 1', 'rules' => 0 ), $out );
		$this->assertSame( array(), $this->scheduled );
		$out = ZANA_Style_Memory::rest_edit( new WP_REST_Request( array( 'kind' => 'email', 'before' => 'Hi Riley, all set.', 'after' => ' hi riley,  all set. ' ) ) )->get_data();
		$this->assertSame( array( 'recorded' => 'same', 'learn' => '', 'rules' => 0 ), $out, 'nothing changed: nothing asked' );
		$this->assertCount( 1, $this->asked );
		self::clock( time() + 5 );
		$this->model( new WP_Error( 'zdz_llm_unreachable', 'x' ) );
		$out = ZANA_Style_Memory::rest_edit( new WP_REST_Request( array( 'kind' => 'dm', 'before' => 'The depot opens late.', 'after' => 'Depot opens late Friday.' ) ) )->get_data();
		$this->assertSame( array( 'recorded' => 'recorded', 'learn' => 'call failed', 'rules' => 0 ), $out );
		$this->assertSame( array( self::ALEX ), $this->scheduled, 'the pass is tried again' );
	}

	/* ── a held message's words ───────────────────────────────────────────────────────────────────── */

	/** A message the chat holds for Alex in chat 7, to Jordan, as hold() leaves it; its card is in the saved answer. */
	private function held(): string {
		$GLOBALS['zdz_test_filters']['zim_dm_send'] = function ( $prior, $from, $to, $body ) {
			$this->asked[] = array( (int) $from, (int) $to, (string) $body );
			return array( 'conversation_id' => 9, 'message_id' => 1 );
		};
		ZANA_DM_Card::$recipient = function () { return array( 'uid' => self::JORDAN, 'name' => 'Jordan Example', 'login' => 'jordan' ); };
		ZANA_DM_Card::$claim     = function () { return true; };
		$card = ZANA_DM_Card::hold( '[ZANA_DM_DRAFT:@jordan]The depot opens late on Friday.[/ZANA_DM_DRAFT]', self::ALEX, 7 );
		$this->assertSame( 1, preg_match( '/^\[ZANA_DM_DRAFT:([a-f0-9]{32})\|@jordan\|Jordan Example\]/', $card, $m ) );
		$GLOBALS['wpdb']->said_in_chat( 7, self::ALEX, 'assistant', "Here it is.\n\n" . $card );
		return $m[1];
	}

	public function test_a_held_message_is_changed_only_by_its_person_in_its_chat_and_keeps_its_recipient_and_time(): void {
		$id  = $this->held();
		$key = array_keys( $GLOBALS['zdz_test_transients'] )[0];
		$at  = $GLOBALS['zdz_test_transients'][ $key ]['at'];
		foreach ( array(
			array( self::SAM, 7, $id ),          // another person
			array( self::ALEX, 8, $id ),         // another chat
			array( self::ALEX, 7, str_repeat( 'cd', 16 ) ),   // another id
			array( self::ALEX, 7, 'not-an-id' ),
			array( 0, 7, $id ),
			array( self::ALEX, 0, $id ),
		) as $who ) {
			$r = ZANA_DM_Card::revise( $who[0], $who[1], $who[2], 'Changed.' );
			$this->assertFalse( $r['success'], json_encode( $who ) );
		}
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, "  \n " )['success'], 'empty' );
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, '<p></p>' )['success'], 'no words' );
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, str_repeat( 'x', ZANA_DM_Card::MAX_LEN + 1 ) )['success'], 'too long' );
		$this->assertSame( 'The depot opens late on Friday.', $GLOBALS['zdz_test_transients'][ $key ]['body'], 'a refused change leaves the draft as it was' );

		$r = ZANA_DM_Card::revise( self::ALEX, 7, strtoupper( $id ), "<b>Depot</b> opens late Friday.\nBack by ten.[/ZANA_DM_DRAFT]" );
		$this->assertSame( array( 'success' => true, 'body' => "Depot opens late Friday.\nBack by ten." ), $r, 'plain words, and nothing that reads as the card\'s own brackets' );
		$this->assertSame( array( 'to' => self::JORDAN, 'body' => "Depot opens late Friday.\nBack by ten.", 'at' => $at ), $GLOBALS['zdz_test_transients'][ $key ], 'the same recipient, the same start' );
		$saved = array_values( $GLOBALS['wpdb']->chat )[0]['body'];
		$this->assertSame( "Here it is.\n\n[ZANA_DM_DRAFT:" . $id . "|@jordan|Jordan Example]Depot opens late Friday.\nBack by ten.[/ZANA_DM_DRAFT]", $saved, 'a reloaded chat shows what Send will send' );

		// Send sends the server's copy: the changed words, once
		$this->asked = array();
		$sent        = ZANA_DM_Card::confirm( self::ALEX, 7, $id );
		$this->assertTrue( $sent['success'] );
		$this->assertSame( array( array( self::ALEX, self::JORDAN, "Depot opens late Friday.\nBack by ten." ) ), $this->asked );
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, 'Changed after it went.' )['success'], 'a sent message is not brought back' );
		$this->assertSame( array(), $GLOBALS['zdz_test_transients'] );
	}

	public function test_a_held_message_past_its_time_or_on_the_wrong_account_is_not_changed(): void {
		$id  = $this->held();
		$key = array_keys( $GLOBALS['zdz_test_transients'] )[0];
		$GLOBALS['zdz_test_transients'][ $key ]['at'] = time() - ZANA_DM_Card::TTL - 1;
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, 'Changed.' )['success'], 'an edit never extends the hold' );
		$GLOBALS['zdz_test_transients'][ $key ]['at'] = time();
		$GLOBALS['zdz_test_user_roles'][ self::ALEX ] = array( 'zdz_general' );
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, 'Changed.' )['success'], 'the shared device' );
		$GLOBALS['zdz_test_user_roles'][ self::ALEX ] = array( 'administrator' );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_privacy_view'] = '1';
		ZDZ_Privacy_View::flush();
		$this->assertFalse( ZANA_DM_Card::revise( self::ALEX, 7, $id, 'Changed.' )['success'], 'an account in Privacy View changes nothing' );
		$this->assertSame( 'The depot opens late on Friday.', $GLOBALS['zdz_test_transients'][ $key ]['body'] );
	}

	public function test_the_draft_route_changes_the_held_message_and_says_why_when_it_cannot(): void {
		$id = $this->held();
		$ok = ZANA_Style_Memory::rest_draft( new WP_REST_Request( array( 'card' => $id, 'session_id' => '7', 'body' => 'Depot opens late Friday.' ) ) );
		$this->assertSame( array( 'body' => 'Depot opens late Friday.' ), $ok->get_data() );
		$no = ZANA_Style_Memory::rest_draft( new WP_REST_Request( array( 'card' => $id, 'session_id' => '8', 'body' => 'Changed.' ) ) );
		$this->assertInstanceOf( WP_Error::class, $no );
		$this->assertSame( array( 'status' => 409 ), $no->get_error_data() );
		$this->assertNotSame( '', $no->get_error_message() );
	}

	/* ── the page ───────────────────────────────────────────────────────────────────── */

	public function test_the_page_offers_edit_only_when_the_server_says_so(): void {
		$this->assertTrue( ZANA_Drafts_Page::features( self::ALEX )['style'] );
		$this->assertTrue( ZANA_Drafts_Page::features( self::CASEY )['style'] );
		foreach ( array( self::JORDAN, self::ROBIN, self::SHARED, 0 ) as $uid ) {
			$this->assertFalse( ZANA_Drafts_Page::features( $uid )['style'], 'user ' . $uid );
		}
		$cfg = ZANA_Drafts_Page::config( self::ALEX );
		$this->assertSame( 'zana_ask', $cfg['askParam'] );
		$js  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/assets/js/chat-drafts.js' );
		preg_match_all( "/\\bt\\('([a-zA-Z]+)'/", $js, $m );
		foreach ( array_unique( $m[1] ) as $key ) {
			$this->assertArrayHasKey( $key, $cfg['i18n'], 'the page\'s word "' . $key . '" comes from the server' );
			$this->assertDoesNotMatchRegularExpression( '/\bAI\b/', $cfg['i18n'][ $key ] );
		}
		$this->assertStringNotContainsString( 'innerHTML', $js, 'nothing drawn is ever read as HTML' );
		$this->assertStringContainsString( "if (CFG.style) {\n      C.on('card', onCard);\n      C.on('memory', onMemory);", $js, 'Edit and the list only when the server says so' );
		$this->assertStringContainsString( "rest('/style/draft', 'POST', { card: card.id,", $js, 'a held message changes on the server first' );
		$this->assertStringContainsString( "rest('/style/edit', 'POST', { kind: kind, before: before, after: words })", $js, 'the draft as written and as changed' );
		$this->assertStringContainsString( 'K.mailtoFor(card.to, card.subject, words)', $js, 'Open in Mail carries the changed words' );
		$chat = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/assets/js/chat.js' );
		$this->assertStringContainsString( "if (n) { hook('card', n, c, ctx.meta); }", $chat );
		$this->assertStringContainsString( "hook('memory', body);", $chat );
		$this->assertStringContainsString( 'try { fn(a, b, c); } catch (e) {', $chat, 'an add-on that throws leaves the card as it was' );
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/assets/css/chat-drafts.css' );
		$this->assertStringContainsString( '.zana-style-editing { outline: 2px solid var(--sys-brand', $css, 'an open edit is outlined in the theme\'s colour' );
		$this->assertSame( 0, preg_match( '/#[0-9a-fA-F]{3,8}\b/', $css ), 'no colour of its own' );
	}

	/** The helpers' cases, run once in Node; null when Node is not installed here. */
	private static function js(): ?array {
		if ( null !== self::$js ) {
			return self::$js ?: null;
		}
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) ); // sentinel:allow fixed command, no input
		if ( '' === $node ) {
			self::$js = array();
			return null;
		}
		$file = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/assets/js/chat-drafts.js';
		$code = file_get_contents( __DIR__ . '/support/chat-drafts-cases.js' );
		$out  = shell_exec( escapeshellarg( $node ) . ' -e ' . escapeshellarg( $code ) . ' ' . escapeshellarg( $file ) ); // sentinel:allow every argument is escapeshellarg()'d
		self::$js = json_decode( (string) $out, true ) ?: array( 'error' => (string) $out );
		return self::$js;
	}

	public function test_the_pages_helpers(): void {
		$r = self::js();
		if ( null === $r ) {
			$this->markTestSkipped( 'node is not installed here' );
		}
		$this->assertArrayNotHasKey( 'error', $r, (string) ( $r['error'] ?? '' ) );
		$id = '0123456789abcdef01234567';
		$this->assertSame( array( 'askId', 'editable', 'groupRules', 'heldId', 'kindOf', 'sameWords', 'watchLine', 'withoutAsk' ), $r['exports'], 'loads without a page' );
		$this->assertSame( array(
			'Watching 2 habits. A rule after 3 edits on 3 days.',
			'Watching 1 habit. A rule after 3 edits on 3 days.',
			'A rule after 3 edits on 3 days.',
			'',
			'',
		), $r['watchLine'], 'the server\'s own words and numbers' );
		$this->assertSame( array( $id, $id, $id, '', '', '', '', '', '', '' ), $r['askId'], 'only an id as the server writes one' );
		$this->assertSame( array( $id, '', $id ), $r['askIdOther'] );
		$this->assertSame( array( '', '?a=1&b=2', '?a=1', '?a=1', '', '' ), $r['withoutAsk'], 'out of the address, whatever its value' );
		$this->assertSame( array( 'email', 'dm', 'post', '', '', '', '', '' ), $r['kindOf'] );
		$this->assertSame( array( true, true, true, false, false, false, false, false, false, false, false ), $r['editable'] );
		$this->assertSame( array( true, false, false, false, true, false ), $r['heldId'], 'a message or a post the server holds' );
		$this->assertSame( array( true, false, true, true ), $r['sameWords'] );
		$this->assertSame( array( array( 'id' => 'all', 'label' => 'All drafts', 'ids' => array( 'r2' ) ), array( 'id' => 'staff', 'label' => 'Staff', 'ids' => array( 'r1', 'r3' ) ) ), $r['groups'] );
		$this->assertSame( array( array(), array(), array() ), $r['noGroups'] );
	}
}
