<?php
/**
 * ZDZ_Privacy_View_Net: the second reader behind Privacy View's rules, on the business's own hub.
 *
 *   - Off by default. On, it reads the free text of the replies an app names, after the rules have coded them; never the
 *     chat's, a direct message's, an ask's or a page's.
 *   - Only places come back, and each is hidden; no word of the hub's ever reaches the reply. No answer, or one that is not
 *     exactly that, hides every text it was asked about.
 *   - What is sent holds no code, no own name and no tag, and no place can hide one.
 *   - Places are kept a day under a keyed hash; never a text, never a failure.
 *   - Its work grows with the length of a text, and a text that cannot be read is hidden, not sent.
 *
 * The hub's door is a stand-in here: it finds two made-up words. The administrator's switch is tried with the other parts
 * of that page, in tests/unit/test-privacy-view-level.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-view-gate-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-portability.php';

final class PrivacyViewSecondReaderTest extends TestCase {

	const HIDDEN = 'Hidden in Privacy View';

	/** What the door was asked: each call's array( uid, texts, seconds ). */
	private $calls = array();
	/** The door's answer: null for the honest one, else what it returns (or a callable). */
	private $says = null;
	private $time = 0.0;

	protected function setUp(): void {
		ZDZ_Test_Kpv_Request::reset();
		ZDZ_Test_Kpv_Request::people();
		$GLOBALS['zdz_test_user_names'] = array( ZDZ_Test_Kpv_Request::ACCOUNT => 'Privacy Account' );
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		ZDZ_Privacy_View::new_view( 'Bcdf' );
		$GLOBALS['zdz_test_options'] = array( ZDZ_Privacy_View_Net::OPTION => 'on' );
		$this->calls                 = array();
		$this->says                  = null;
		$this->time                  = 1000.0;
		ZDZ_Privacy_View_Net::$clock = function () { return $this->time; };
		ZDZ_Privacy_View_Net::$sleep = function ( $s ) { $this->time += $s; };
		$GLOBALS['zdz_test_filters']['zdz_charts_pv_scrub'] = function ( $null, $uid, $texts, $secs ) {
			$this->calls[] = array( $uid, $texts, $secs );
			if ( null !== $this->says ) {
				return is_callable( $this->says ) ? call_user_func( $this->says, $texts, $secs ) : $this->says;
			}
			return array_map( array( __CLASS__, 'places' ), $texts );
		};
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_net_actions'] = function ( $a ) {
			return array_merge( $a, array( 'example_list', 'example_mine' => array( 'own' => true ), 'example_page' => array( 'skip' => array( 'display_html' ) ), 'zana_send_message' ) );
		};
	}

	protected function tearDown(): void {
		ZDZ_Privacy_View_Net::$clock = null;
		ZDZ_Privacy_View_Net::$sleep = null;
		unset( $GLOBALS['zdz_test_user_names'] );
		ZDZ_Test_Kpv_Request::reset();
	}

	/** Where the two made-up details stand in a text: [start, end, kind] in characters. */
	public static function places( $t ): array {
		$out = array();
		foreach ( array( 'zinnsmith' => 'name', '1001 zinnoak' => 'street' ) as $w => $kind ) {
			for ( $at = mb_strpos( $t, $w ); false !== $at; $at = mb_strpos( $t, $w, $at + 1 ) ) {
				$out[] = array( $at, $at + mb_strlen( $w ), $kind );
			}
		}
		return $out;
	}

	/** One reply to $action, as the account is sent it, decoded. */
	private static function reply( array $data, $action = 'example_list' ) {
		ZDZ_Test_Kpv_Request::build( 'ajax', array(), array( 'action' => $action, 'nonce' => 'n' ) );
		return json_decode( (string) ZDZ_Privacy_View::mask_response( (string) json_encode( $data, JSON_UNESCAPED_SLASHES ), 'application/json; charset=UTF-8' ), true );
	}

	/** Every text the door was sent. */
	private function sent(): array {
		return array_merge( array(), ...array_column( $this->calls, 1 ) );
	}

	/* ── which replies ──────────────────────────────────────────────────────── */

	public function test_it_is_off_until_an_administrator_switches_it_on(): void {
		foreach ( array( null, 'off', 'On', '1', true, array( 'on' ) ) as $v ) {
			$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View_Net::OPTION ] = $v;
			$this->assertSame( 'ask zinnsmith', self::reply( array( 'note' => 'ask zinnsmith' ) )['note'], (string) json_encode( $v ) );
		}
		$this->assertSame( array(), $this->calls );
	}

	public function test_it_reads_what_the_rules_missed_and_hides_only_places(): void {
		$out = self::reply( array( 'items' => array( array( 'id' => 41, 'note' => 'one tall shelf for zinnsmith at 1001 zinnoak, call 555-555-0142 for Alex Riley', 'title' => 'Plain words here' ) ) ) );
		$n   = $out['items'][0]['note'];
		$this->assertStringStartsWith( 'one tall shelf for [name] at [street], call ', $n );
		$this->assertStringNotContainsString( '0142', $n );
		$this->assertStringNotContainsString( 'Alex', $n );
		$this->assertSame( array( 41, 'Plain words here' ), array( $out['items'][0]['id'], $out['items'][0]['title'] ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( array( ZDZ_Test_Kpv_Request::ACCOUNT, 12 ), array( $this->calls[0][0], $this->calls[0][2] ), 'asked as the account, with its time' );
		$this->assertStringNotContainsString( "\u{F8E0}", (string) json_encode( $out, JSON_UNESCAPED_UNICODE ) );
	}

	public function test_only_the_named_replies_are_read(): void {
		foreach ( array( 'zana_send_message', 'zana_load_session', 'zim_poll', 'zdz_pv_ask_state', 'zdz_fresh_nonce', 'example_other' ) as $a ) {
			$this->assertSame( 'ask zinnsmith', self::reply( array( 'note' => 'ask zinnsmith' ), $a )['note'], $a . ': as the rules make it, whoever names it' );
		}
		$this->assertSame( array(), $this->calls );
		foreach ( ZDZ_Privacy_View_Net::ACTIONS as $a ) {
			$this->assertSame( 'ask [name]', self::reply( array( 'note' => 'ask zinnsmith' ), $a )['note'], $a );
		}
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::MEMBER;
		$n = count( $this->calls );
		self::reply( array( 'note' => 'ask zinnsmith and more' ) );
		$this->assertCount( $n, $this->calls, 'nobody else\'s reply' );
	}

	public function test_the_accounts_own_words_and_a_page_are_the_rules_alone(): void {
		$out = self::reply( array( 'items' => array( array( 'mine' => true, 'body' => 'my own zinnsmith note' ), array( 'mine' => 1, 'body' => 'a zinnsmith note' ), array( 'mine' => 'true', 'body' => 'one more zinnsmith' ) ) ), 'example_mine' );
		$this->assertSame( array( 'my own zinnsmith note', 'a [name] note', 'one more [name]' ), array_column( $out['items'], 'body' ), 'only exactly true counts' );
		$this->assertSame( array( 'my own [name] note' ), array_column( self::reply( array( 'items' => array( array( 'mine' => true, 'body' => 'my own zinnsmith note' ) ) ) )['items'], 'body' ), 'and only in a reply whose app says so' );
		$page = '<!DOCTYPE html><html><body><p>for zinnsmith</p></body></html>';
		$out  = self::reply( array( 'display_html' => $page, 'title' => 'for zinnsmith' ), 'example_page' );
		$this->assertStringContainsString( 'for zinnsmith', $out['display_html'] );
		$this->assertSame( 'for [name]', $out['title'] );
		$this->assertSame( array(), array_filter( $this->sent(), function ( $t ) { return false !== strpos( $t, 'my own' ) && false === strpos( $t, 'note' ); } ) );
	}

	/* ── no answer ──────────────────────────────────────────────────────────── */

	public function bad_answers(): array {
		return array(
			'nothing'                       => array( null, false ),
			'not reached'                   => array( array( 'sent' => false, 'why' => 'asleep' ), true ),
			'the text itself'               => array( array( 'ask zinnsmith today' ), true ),
			'fewer lists than texts'        => array( array(), true ),
			'more lists than texts'         => array( array( array(), array() ), true ),
			'another key'                   => array( array( 'a' => array() ), true ),
			'a place past the end'          => array( array( array( array( 0, 900, 'name' ) ) ), true ),
			'a place that is empty'         => array( array( array( array( 4, 4, 'name' ) ) ), true ),
			'a kind nobody knows'           => array( array( array( array( 0, 3, 'zinnsmith' ) ) ), true ),
			'words where numbers belong'    => array( array( array( array( '0', '3', 'name' ) ) ), true ),
		);
	}

	/** @dataProvider bad_answers */
	public function test_an_answer_that_is_not_one_list_of_places_hides_the_text( $says, bool $given ): void {
		if ( $given ) {
			$this->says = $says;
		} else {
			unset( $GLOBALS['zdz_test_filters']['zdz_charts_pv_scrub'] );
		}
		$out = self::reply( array( 'items' => array( array( 'id' => 7, 'share' => 'job', 'body' => 'ask zinnsmith today' ) ) ) );
		$this->assertSame( array( 'id' => 7, 'share' => 'job', 'body' => self::HIDDEN ), $out['items'][0], 'the text hidden, the rest of the reply sent' );
		$this->assertArrayNotHasKey( ZDZ_Privacy_View_Net::KEPT, $GLOBALS['zdz_test_options'], 'a failure is not kept' );
	}

	public function test_a_door_that_falls_over_or_prints_hides_the_text_and_leaves_the_reply_whole(): void {
		$was = ini_set( 'display_errors', '1' );
		$this->says = function () { throw new RuntimeException( 'zinnsmith' ); };
		$out = self::reply( array( 'body' => 'ask zinnsmith today', 'id' => 7 ) );
		$this->assertSame( array( 'body' => self::HIDDEN, 'id' => 7 ), $out );
		$this->assertSame( '1', ini_get( 'display_errors' ), 'put back as it was' );
		ini_set( 'display_errors', (string) $was );
	}

	public function test_places_of_every_kind_and_a_whole_text(): void {
		$this->says = function ( $texts ) { return array( array( array( 0, 3, 'name' ), array( 4, 7, 'phone' ), array( 8, 11, 'email' ), array( 12, 15, 'code' ), array( 16, 19, 'street' ) ) ); };
		$this->assertSame( '[name] [phone] [email] [code] [street] zinnsmith', self::reply( array( 'note' => 'aaa bbb ccc ddd eee zinnsmith' ) )['note'] );
		$this->says = function () { return array( array( array( 0, 2, 'all' ) ) ); };
		$this->assertSame( self::HIDDEN, self::reply( array( 'note' => 'all of it, zinnsmith' ) )['note'] );
		$this->says = function () { return array( array( array( 0, 9, 'name' ), array( 4, 12, 'street' ), array( 12, 14, 'name' ) ) ); };
		$this->assertSame( '[name]h', self::reply( array( 'note' => 'ab cd zinnsmith' ) )['note'], 'places that touch are one' );
	}

	/* ── kept a day ─────────────────────────────────────────────────────────── */

	public function test_a_checked_text_is_not_sent_again_for_a_day_and_never_kept_as_words(): void {
		self::reply( array( 'body' => 'one shelf for zinnsmith at the gate' ) );
		ZDZ_Privacy_View::new_view( 'Cdfg' );
		$this->assertSame( 'one shelf for [name] at the gate', self::reply( array( 'body' => 'one shelf for zinnsmith at the gate' ) )['body'] );
		$this->assertCount( 1, $this->calls );
		$kept = $GLOBALS['zdz_test_options'][ ZDZ_Privacy_View_Net::KEPT ];
		$this->assertCount( 1, $kept );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', (string) key( $kept ) );
		$this->assertStringNotContainsString( 'strip', (string) json_encode( $kept ) );
		$this->assertStringNotContainsString( 'zinnsmith', (string) json_encode( $kept ) );
		$h = key( $kept );
		$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View_Net::KEPT ][ $h ][0] = time() - 90000;
		self::reply( array( 'body' => 'one shelf for zinnsmith at the gate' ) );
		$this->assertCount( 2, $this->calls, 'after a day it is asked again' );
		$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View_Net::KEPT ][ $h ] = array( time(), array( array( 0, 5000, 'name' ) ) );
		self::reply( array( 'body' => 'one shelf for zinnsmith at the gate' ) );
		$this->assertCount( 3, $this->calls, 'a row that does not fit is not used' );
	}

	public function test_a_text_with_a_code_in_it_is_known_the_next_time(): void {
		self::reply( array( 'body' => 'Alex Riley sent zinnsmith over' ) );
		ZDZ_Privacy_View::new_view( 'Cdfg' );
		$out = self::reply( array( 'body' => 'Alex Riley sent zinnsmith over' ) );
		$this->assertCount( 1, $this->calls, 'a new code each reply is the same text to the reader' );
		$this->assertMatchesRegularExpression( '/^Cdfg·[0-9A-Z]{4}[0-9A-Z_] sent \[name\] over$/u', $out['body'] );
	}

	public function test_a_piece_with_very_many_places_is_not_kept(): void {
		self::reply( array( 'body' => trim( str_repeat( 'zinnsmith and ', 70 ) ) ) );
		$this->assertCount( 1, $this->calls );
		$this->assertArrayNotHasKey( ZDZ_Privacy_View_Net::KEPT, $GLOBALS['zdz_test_options'] );
	}

	/* ── batches and time ───────────────────────────────────────────────────── */

	public function test_batches_hold_to_their_size(): void {
		$items = array();
		for ( $i = 1; $i <= 45; $i++ ) {
			$items[] = array( 'body' => 'note ' . $i . ' for zinnsmith' );
		}
		$out = self::reply( array( 'items' => $items ) );
		$this->assertSame( array( 40, 5 ), array_map( function ( $c ) { return count( $c[1] ); }, $this->calls ) );
		$this->assertSame( 45, substr_count( (string) json_encode( $out ), '[name]' ) );
		$this->calls = array();
		$long        = trim( str_repeat( 'plain words and then zinnsmith said so ', 125 ) );
		$out         = self::reply( array( 'body' => $long ) );
		$this->assertLessThanOrEqual( 2000, max( array_map( 'mb_strlen', $this->sent() ) ) );
		$this->assertSame( str_replace( 'zinnsmith', '[name]', $long ), $out['body'], 'a long text goes in pieces, and its places land where they are' );
		$this->calls = array();
		self::reply( array( 'items' => array_map( function ( $i ) { return array( 'body' => $i . ' ' . str_repeat( 'zinnsmith word ', 120 ) ); }, range( 1, 9 ) ) ) );
		$this->assertGreaterThan( 1, count( $this->calls ) );
		foreach ( $this->calls as $c ) {
			$this->assertLessThanOrEqual( 10000, array_sum( array_map( 'mb_strlen', $c[1] ) ) );
		}
	}

	public function test_a_detail_cut_in_two_by_a_piece_is_found_in_the_next(): void {
		$text = str_repeat( 'x word ', 284 ) . 'at 1001 zinnoak and more words';   // the cut falls inside the address
		$this->assertStringContainsString( 'at [street] and more words', self::reply( array( 'body' => $text ) )['body'] );
		$this->assertGreaterThan( 1, count( $this->sent() ) );
	}

	public function test_a_reply_waits_about_twelve_seconds_and_no_more(): void {
		$items = array_map( function ( $i ) { return array( 'body' => 'note ' . $i . ' for zinnsmith' ); }, range( 1, 45 ) );
		$this->says = function ( $texts ) { $this->time += 9; return array_map( array( __CLASS__, 'places' ), $texts ); };
		$out = array_count_values( array_map( function ( $r ) { return self::HIDDEN === $r['body'] ? 'hidden' : 'read'; }, self::reply( array( 'items' => $items ) )['items'] ) );
		$this->assertCount( 1, $this->calls, 'less than four seconds are left: no second call' );
		$this->assertSame( array( 'read' => 40, 'hidden' => 5 ), $out );
	}

	public function test_a_busy_model_is_asked_again_in_the_time_there_is(): void {
		$n          = 0;
		$this->says = function ( $texts ) use ( &$n ) { return ++$n < 3 ? array( 'sent' => true, 'why' => 'busy' ) : array_map( array( __CLASS__, 'places' ), $texts ); };
		$this->assertSame( 'ask [name] now', self::reply( array( 'body' => 'ask zinnsmith now' ) )['body'] );
		$n          = 0;
		$this->says = array( 'sent' => true, 'why' => 'busy' );
		$this->calls = array();
		$this->assertSame( self::HIDDEN, self::reply( array( 'body' => 'ask zinnsmith once more' ) )['body'] );
		$this->assertCount( 3, $this->calls );
	}

	/* ── what is sent ───────────────────────────────────────────────────────── */

	public function test_no_code_own_name_mark_or_tag_is_sent_or_hidden(): void {
		$this->says = function ( $texts ) { return array_map( function ( $t ) { return array( array( 0, mb_strlen( $t ), 'name' ) ); }, $texts ); };   // a reader that says everything is a name
		$out = self::reply( array( 'body' => 'Test Customer: Privacy Account asked zinnsmith for Alex Riley' ) );
		$st  = $this->sent()[0];
		foreach ( array( 'Test Customer', 'Privacy Account', 'Riley', '·' ) as $w ) {
			$this->assertStringNotContainsString( $w, $st, $w );
		}
		$this->assertSame( mb_strlen( 'Test Customer: Privacy Account asked zinnsmith for ' ) + 10, mb_strlen( $st ), 'one character for each, so the places line up' );
		$this->assertMatchesRegularExpression( '/^Test Customer: Privacy Account \[name\] Bcdf·[0-9A-Z]{4}[0-9A-Z_]$/u', $out['body'], 'a place over any of them hides nothing of them' );
		$out = self::reply( array( 'body' => '<p>ask <b>zinnsmith</b> at the <span class="x">gate</span></p>' ) );
		$this->assertSame( '<p>[name] <b>[name]</b> [name] <span class="x">[name]</span></p>', $out['body'], 'nor cuts a tag' );
		$this->assertStringNotContainsString( 'class', end( $this->calls )[1][0] );
	}

	public function test_the_words_in_a_tags_readable_attributes_are_read_and_entities_as_characters(): void {
		$out = self::reply( array(
			'a' => '<p>see <a href="https://example.com/map" title="ask zinnsmith at 1001 zinnoak">map</a></p>',
			'b' => '<p>x<img src=x.png alt=zinnsmith><span data-who="zinnsmith said so" data-id="zinnsmith">y</span></p>',
			'c' => '<p>at 1001&nbsp;zinnoak, ask zinn&#115;mith</p>',
		) );
		$this->assertSame( '<p>see <a href="https://example.com/map" title="ask [name] at [street]">map</a></p>', $out['a'] );
		$this->assertStringContainsString( 'alt=[name]><span data-who="[name] said so"', $out['b'] );
		$this->assertStringContainsString( 'src=x.png', $out['b'] );
		$sent = implode( ' ', $this->sent() );
		$this->assertStringNotContainsString( 'example.com', $sent );
		$this->assertStringNotContainsString( '&#115;', $sent );
		$this->assertStringContainsString( 'ask [name]</p>', $out['c'], 'an entity is the character it stands for, hidden whole' );
	}

	public function test_what_could_hold_no_detail_is_not_sent(): void {
		$out = self::reply( array(
			'status' => 'booked zinnsmith', 'state' => 'ok', 'how' => 'hand', 'billing_state' => 'ok', 'day' => '2026-11-27', 'when' => 'Thu 3 Dec, 8:00 am', 'price' => '$1,250.00', 'share' => 'team',
			'title' => 'Plain words here', 'kind_label' => 'Photo and note', 'ref' => 'job:41', 'number_text' => 'ABC-2026-0042', 'sealed' => 'Side gate: [gate code sealed], call first', 'n' => 12,
		) );
		$this->assertSame( array(), $this->calls, (string) json_encode( $this->sent() ) );
		$this->assertSame( array( 'ok', 'hand', 'ok' ), array( $out['state'], $out['how'], $out['billing_state'] ) );
		$out = self::reply( array( 'state' => 'waiting for zinnsmith', 'note' => 'ask robin', 'token_text' => '1450-zinnoak' ) );
		$this->assertSame( 'waiting for [name]', $out['state'], 'more than one word under such a key is free text' );
		$this->assertContains( 'ask robin', $this->sent(), 'an ordinary word that is a name too is read' );
		$this->assertContains( '1450-zinnoak', $this->sent(), 'an address written as one word too' );
	}

	public function test_an_app_names_its_own_one_word_values(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_net_value_keys'] = function ( $k ) { return array_merge( $k, array( 'finish' ) ); };
		$this->says = array( 'sent' => false, 'why' => 'asleep' );
		$out        = self::reply( array( 'finish' => 'zinnsatin', 'other' => 'zinnsatin' ) );
		$this->assertSame( array( 'zinnsatin', self::HIDDEN ), array( $out['finish'], $out['other'] ) );
	}

	public function test_a_reader_that_finds_nothing_changes_nothing(): void {
		$data       = array( 'a' => '<p>Riley &amp; Example Hardware, call <b>zinnsmith</b></p>', 'b' => "two\nlines of zinnsmith", 'c' => 'Alex Riley at 1450 Example St', 'd' => array( 'x' => null, 'y' => true, 'z' => 1.5 ) );
		$this->says = function ( $texts ) { return array_fill( 0, count( $texts ), array() ); };
		$with       = self::reply( $data );
		$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View_Net::OPTION ] = 'off';
		$this->assertSame( self::reply( $data ), $with );
		$this->assertNotSame( array(), $this->calls );
	}

	/** A Company Data file carries neither this site's switch and kept places, nor the record of asks, in either direction. */
	public function test_what_is_this_sites_own_stays_on_this_site(): void {
		$GLOBALS['zdz_test_filters']['zdz_export_non_portable_option_patterns'] = array( 'ZDZ_Privacy_View_Net', 'stays_here' );
		$GLOBALS['zdz_test_filters']['zdz_export_skip_table_suffixes']          = array( 'ZDZ_Privacy_Asks', 'stays_here' );
		foreach ( array( ZDZ_Privacy_View_Net::OPTION, ZDZ_Privacy_View_Net::KEPT, ZDZ_Privacy_View::DECLARED_OPT, ZDZ_Privacy_Asks::SCHEMA_OPTION ) as $name ) {
			$this->assertTrue( ZDZ_Data_Portability::is_non_portable_option( $name ), $name );
		}
		$this->assertFalse( ZDZ_Data_Portability::is_non_portable_option( ZDZ_Privacy_View::TEST_MARK_OPT ), 'the words a made-up name starts with are the business\'s' );
		$this->assertFalse( ZDZ_Data_Portability::is_importable_table( ZDZ_Privacy_Asks::TABLE ) );
		$this->assertTrue( ZDZ_Data_Portability::is_importable_table( 'zdz_items' ) );
	}

	/* ── long texts ─────────────────────────────────────────────────────────── */

	public function test_the_work_grows_with_the_text_not_its_square(): void {
		$t0 = microtime( true );
		self::reply( array( 'body' => str_repeat( '<p>ask <b>zinnsmith</b> &amp; go.</p> ', 4000 ) ) );
		$this->assertLessThan( 12.0, microtime( true ) - $t0 );
	}

	public function test_a_text_too_long_or_only_markup_is_hidden_whole_and_not_sent(): void {
		$out = self::reply( array( 'a' => str_repeat( 'zinnsmith said. ', 13000 ), 'b' => str_repeat( '<b>x</b>&amp;', 15000 ), 'note' => 'Plain words here' ) );
		$this->assertSame( array( self::HIDDEN, self::HIDDEN, 'Plain words here' ), array( $out['a'], $out['b'], $out['note'] ) );
		$this->assertSame( array(), $this->calls );
	}
}
