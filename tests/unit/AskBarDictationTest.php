<?php
/**
 * What a phone's dictation writes for a word the ask bar knows ("open massages", "pay roll"), and a whole sentence that
 * an app takes. Both sides, the same answer:
 *
 *   - ZDZ_Ask_Phrases::repair(): Core's short list, the business's own words (option zdz_ask_dictation, written by the
 *     pack key voice.yml ask.dictation) and what apps add on zdz_ask_repair, as patterns the page and the server both
 *     run; an entry an app got wrong is dropped, not fatal; a word the business itself uses is never taken for a slip;
 *   - each slip is put back only where it cannot be meant as written, so ordinary sentences are left as said;
 *   - the launch rows: a row for a whole sentence (anywhere) needs no launch verb, may ask for the words as said (pass),
 *     and a row that would fire only on the ask's first word gives way to it;
 *   - ZDZ_Orchestrator::classify() reads the words meant; the look-ahead for a quick answer reads them as typed.
 *
 * The page is the shipped one: tests/unit/support/ask-bar-page.mjs types each ask into the bar out of app.js.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-pb-no-content' );
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-pb-no-theme'; }
}
require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/notify-media-stubs.php';
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
$zdz_test_root = dirname( __DIR__, 2 );
require_once $zdz_test_root . '/zorderz/inc/class-zdz-business-profile.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-identity-pack.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-ask-phrases.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-ask-actions.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-orchestrator.php';

final class AskBarDictationTest extends TestCase {

	const APPS = array( 'sales-analytics', 'estimate-creator', 'scheduler', 'leads', 'surveys', 'prep', 'stock', 'internal-messaging',
		'commission-calculator', 'zdz-sketch-pad', 'zdz-media', 'knowledge-vault', 'game', 'route-planner' );

	/** Dictated => meant => the app it opens (null: no launch row takes it). */
	const SLIPS = array(
		'open my apartments'                     => array( 'open my appointments', 'scheduler' ),
		'check my apartment for tomorrow'        => array( 'check my appointment for tomorrow', 'scheduler' ),
		'check the apartment on Friday'          => array( 'check the appointment on Friday', 'scheduler' ),
		'Open the apartment please'              => array( 'Open the appointment please', 'scheduler' ),
		'new coat for Alex Example'              => array( 'new quote for Alex Example', 'estimate-creator' ),
		'create a coat for Jordan'               => array( 'create a quote for Jordan', 'estimate-creator' ),
		'send a coat to Jordan Example'          => array( 'send a quote to Jordan Example', null ),
		'new a stimate for Sam'                  => array( 'new an estimate for Sam', 'estimate-creator' ),
		'pay roll'                               => array( 'payroll', 'commission-calculator' ),
		'open pay roll for last month'           => array( 'open payroll for last month', 'commission-calculator' ),
		'Pay rolls'                              => array( 'payrolls', 'commission-calculator' ),
		'installers pay'                         => array( 'installer pay', 'commission-calculator' ),
		"open installer's pay"                   => array( 'open installer pay', 'commission-calculator' ),
		"installers' pay"                        => array( 'installer pay', 'commission-calculator' ),
		"installer\u{2019}s pay this month"      => array( 'installer pay this month', 'commission-calculator' ),
		'open the prep cue'                      => array( 'open the prep queue', 'prep' ),
		'prep q'                                 => array( 'prep queue', 'prep' ),
		'open shop Q'                            => array( 'open shop queue', 'prep' ),
		'ad a lead'                              => array( 'add a lead', 'leads' ),
		'Ad an estimate for Morgan'              => array( 'add an estimate for Morgan', 'estimate-creator' ),
		'OK, ad a survey'                        => array( 'OK, add a survey', 'surveys' ),
		'so um ad a lead'                        => array( 'so um add a lead', 'leads' ),
		'knew estimate for Sam'                  => array( 'new estimate for Sam', 'estimate-creator' ),
		'open massages'                          => array( 'open messages', 'internal-messaging' ),
		'check my massages'                      => array( 'check my messages', 'internal-messaging' ),
		"open\u{2009}massages"                   => array( "open\u{2009}messages", 'internal-messaging' ),
		"open\u{3000}massages"                   => array( "open\u{3000}messages", 'internal-messaging' ),
		'open the in box'                        => array( 'open the inbox', 'internal-messaging' ),
		'check my in-box'                        => array( 'check my inbox', 'internal-messaging' ),
		'open Leeds'                             => array( 'open leads', 'leads' ),
		'show me my Leeds'                       => array( 'show me my leads', 'leads' ),
		'open C sat'                             => array( 'open csat', 'surveys' ),
		'open the c-sat batch'                   => array( 'open the csat batch', 'surveys' ),
		'C sat scores this month'                => array( 'csat scores this month', null ),
	);

	/** Ordinary sentences with the same words in them: left exactly as said. */
	const AS_SAID = array( 'new estimate for Alex', 'send to Alex', "I'm en route to the Example job", 'route this lead to Sam', 'open the schedule for Alex Leeds',
		"open Leeds's estimate", 'add Leeds to the schedule', 'pull up Leeds', 'view Leeds', 'send a winter coat to Alex', 'send the coat to Alex', 'coat',
		'new coat for 3 chairs', 'new coat to match', 'send a coat to the shop', 'how many jobs scheduled this week', 'quoted the Example job',
		'how many estimates were estimated', 'what is our quota this month', 'check the apartment building on Example Street', 'measure the apartment shelves for Alex',
		'open the apartment gate', 'check my apartment for leaks tomorrow', 'check the apartment address for Alex', 'cue the music', 'q3 commission',
		'open massage chairs list', 'massages', 'pay roll of tape', 'installers paid', 'how many new in box motors do we have', 'open the in box tray',
		'check in box 4 of the order', 'what is new in box 12', 'the ad a customer saw', 'I knew estimates were late', 'he sat by the sea', '', '  ', '42' );

	/** A route-planning app's row, as it adds one: a whole sentence, handed over as said. */
	const SENTENCE = '\b(?:plan|make|prep|draw up|schedule)\b.{0,40}\broutes?\b(?!\s+(?:late|done)\b)';

	private static $pages = array();

	protected function setUp(): void {
		ZDZ_Business_Profile::flush();
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'],
			$GLOBALS['zdz_test_transients'] );
		ZDZ_Business_Profile::flush();
		ZDZ_Capabilities::flush();
	}

	private static function with_the_sentence_row(): void {
		$GLOBALS['zdz_test_filters']['zdz_ask_launch_rows'] = function ( $rows ) {
			$rows[] = array( 'ids' => array( 'route-planner' ), 're' => self::SENTENCE, 'verb' => 'Open', 'require_verb' => true, 'icon' => 'map', 'cc' => '#009E73',
				'anywhere' => ZDZ_Ask_Phrases::can( 'anywhere' ), 'pass' => 'ask' );
			return $rows;
		};
	}

	/** Type asks into the page's bar, with the rules as the server now gives them. */
	private function page( array $asks, array $apps = self::APPS ): array {
		$input = json_encode( array( 'phrases' => ZDZ_Ask_Phrases::for_js( 0 ), 'apps' => $apps, 'asks' => array_values( $asks ) ) );
		$key   = md5( $input );
		if ( isset( self::$pages[ $key ] ) ) {
			return self::$pages[ $key ];
		}
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) ); // sentinel:allow fixed command, no input
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not installed here' );
		}
		$tmp = tempnam( sys_get_temp_dir(), 'zdzask' );
		file_put_contents( $tmp, $input );
		$out = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/support/ask-bar-page.mjs' ) . ' ' . escapeshellarg( $tmp ) . ' 2>&1' ); // sentinel:allow every argument is escapeshellarg()'d
		unlink( $tmp );
		$res = json_decode( (string) $out, true );
		$this->assertIsArray( $res, 'the page side did not run: ' . substr( (string) $out, 0, 600 ) );
		self::$pages[ $key ] = $res;
		return $res;
	}

	/* ── the list ──────────────────────────────────────────────────────────────────────────────────── */

	public function test_every_entry_runs_on_both_sides_and_the_page_gets_the_same_list(): void {
		$list = ZDZ_Ask_Phrases::repair();
		$this->assertSame( array( 'apartment', 'coat', 'a-stimate', 'pay-roll', 'installer-pay', 'queue', 'add', 'new', 'messages', 'inbox', 'leads', 'csat', 'csat-thing' ),
			array_column( $list, 'id' ), 'none of the entries is dropped' );
		foreach ( $list as $e ) {
			$this->assertSame( array( 'id', 're', 'to' ), array_keys( $e ) );
			$this->assertTrue( ZDZ_Ask_Phrases::valid( $e['re'] ), $e['re'] );
			$this->assertMatchesRegularExpression( "/^\\$1[A-Za-z][A-Za-z0-9 '\-]*\\$2$/", $e['to'] );
		}
		$this->assertSame( $list, ZDZ_Ask_Phrases::for_js( 0 )['repair'] );
	}

	public function test_slips_are_put_back_and_ordinary_sentences_are_left_as_said(): void {
		foreach ( self::SLIPS as $q => $want ) {
			$this->assertSame( $want[0], ZDZ_Ask_Phrases::repair_text( (string) $q ), (string) $q );
			$this->assertSame( $want[0], ZDZ_Ask_Phrases::repair_text( $want[0] ), 'once is enough: ' . $want[0] );
		}
		foreach ( self::AS_SAID as $q ) {
			$this->assertSame( $q, ZDZ_Ask_Phrases::repair_text( $q ), $q );
		}
		$this->assertSame( 'Open My  appointments please', ZDZ_Ask_Phrases::repair_text( 'Open My  Apartments please' ), 'only the slip changes' );
		$this->assertSame( "open mass\xFFages", ZDZ_Ask_Phrases::repair_text( "open mass\xFFages" ), 'text that is not UTF-8 is left alone' );
	}

	public function test_the_page_reads_every_ask_as_the_server_does_and_opens_the_app_meant(): void {
		$asks = array_merge( array_map( 'strval', array_keys( self::SLIPS ) ), self::AS_SAID );
		$page = $this->page( $asks );
		foreach ( $asks as $q ) {
			$this->assertSame( ZDZ_Ask_Phrases::repair_text( $q ), $page[ $q ]['read'], $q );
			$this->assertSame( ZDZ_Ask_Phrases::said( $q ), $page[ $q ]['said'], $q );
		}
		foreach ( self::SLIPS as $q => list( $meant, $app ) ) {
			if ( null === $app ) {
				continue;
			}
			$this->assertSame( $app, $page[ $q ]['app'], (string) $q );
			$s = ZDZ_Ask_Phrases::match_launch( $meant, self::APPS );
			$this->assertSame( $app, $s['id'] ?? null, "the server too: $meant" );
			if ( '' !== $s['value'] ) {
				$this->assertSame( $s['value'], $page[ $q ]['options'][ $s['key'] ] ?? null, "$q (what it opens with)" );
			}
		}
	}

	public function test_near_forms_of_an_apps_word_open_it(): void {
		$near = array( 'open schedules' => 'scheduler', 'scheduling' => 'scheduler', 'check the calendars' => 'scheduler', 'open proposals' => 'estimate-creator', 'check stocks' => 'stock',
			'payrolls' => 'commission-calculator', 'open sketches' => 'zdz-sketch-pad', 'drawings' => 'zdz-sketch-pad', 'doodles' => 'zdz-sketch-pad', 'open sketch pads' => 'zdz-sketch-pad',
			'fabrication' => 'prep', 'start fabricating' => 'prep', 'open team chats' => 'internal-messaging', 'open galleries' => 'zdz-media', 'open the picture library' => 'zdz-media',
			'open the image libraries' => 'zdz-media', 'games' => 'game' );
		$page = $this->page( array_keys( $near ) );
		foreach ( $near as $q => $app ) {
			$this->assertSame( $app, $page[ $q ]['app'], $q );
			$this->assertSame( $app, ZDZ_Ask_Phrases::match_launch( $q, self::APPS )['id'] ?? null, $q );
		}
		$this->assertNull( ZDZ_Ask_Phrases::match_launch( 'fabricated parts', self::APPS ), 'a past tense is no app' );
	}

	/* ── whole sentences ───────────────────────────────────────────────────────────────────────────── */

	public function test_a_whole_sentence_opens_the_app_that_asked_for_it_with_the_words_as_said(): void {
		self::with_the_sentence_row();
		$asks = array(
			'please make three routes around Springfield on Friday' => 'route-planner',
			'prep three routes'                                     => 'route-planner',   // not Prep, whose word opens the ask
			'draw up three routes'                                  => 'route-planner',   // not the sketch pad
			'schedule three routes for Saturday'                    => 'route-planner',   // not the schedule
			'OK so pay roll is done, plan 2 routes in Northtown'    => 'route-planner',
			'open the schedule and plan three routes'               => 'scheduler',       // a launch verb keeps the table's order
			'prep the Example job'                                  => 'prep',
			'schedule'                                              => 'scheduler',
			'draw a diagram'                                        => 'zdz-sketch-pad',
			'schedule the game night'                               => 'scheduler',       // a later ordinary row takes nothing over
		);
		$page = $this->page( array_keys( $asks ) );
		foreach ( $asks as $q => $app ) {
			$s = ZDZ_Ask_Phrases::match_launch( $q, self::APPS );
			$this->assertSame( $app, $s['id'] ?? null, $q );
			$this->assertSame( $app, $page[ $q ]['app'], $q );
			$this->assertSame( 'route-planner' === $app ? $q : null, $page[ $q ]['options']['ask'] ?? null, "$q (as said, slips and all)" );
			$this->assertSame( 'route-planner' === $app ? $q : null, $s['ask'] ?? null, $q );
			$verb = 0 === strpos( $q, 'open ' );   // only a spoken launch verb leaves no doubt; the chat stays listed under the rest
			$this->assertSame( ! $verb, in_array( 'Ask the assistant', $page[ $q ]['rows'], true ), "$q: the chat's row" );
		}
		$this->assertNull( ZDZ_Ask_Phrases::match_launch( 'why do routes run late', self::APPS ), 'its own pattern decides what is a command' );

		// For someone without the app, nothing gives way to its row.
		$without = array_values( array_diff( self::APPS, array( 'route-planner' ) ) );
		$page    = $this->page( array( 'prep three routes', 'schedule three routes for Saturday' ), $without );
		$this->assertSame( 'prep', $page['prep three routes']['app'] );
		$this->assertSame( 'prep', ZDZ_Ask_Phrases::match_launch( 'prep three routes', $without )['id'] );
		$this->assertSame( 'scheduler', $page['schedule three routes for Saturday']['app'] );
		$this->assertSame( 'scheduler', ZDZ_Ask_Phrases::match_launch( 'schedule three routes for Saturday', $without )['id'] );
	}

	public function test_a_row_asks_for_a_sentence_or_the_words_by_their_exact_names_only(): void {
		$this->assertTrue( ZDZ_Ask_Phrases::can( 'anywhere' ) );
		$this->assertTrue( ZDZ_Ask_Phrases::can( 'pass' ) );
		$this->assertFalse( ZDZ_Ask_Phrases::can( 'Anywhere' ) );
		$this->assertFalse( ZDZ_Ask_Phrases::can( '' ) );
		foreach ( ZDZ_Ask_Phrases::launch_rows() as $r ) {
			$this->assertArrayNotHasKey( 'anywhere', $r );
			$this->assertArrayNotHasKey( 'pass', $r );
		}
		foreach ( array( array( 1, 'ask', false, true ), array( 'true', 'ASK', false, false ), array( true, 'query', true, false ), array( true, 'ask', true, true ), array( false, true, false, false ) ) as $i => $c ) {
			$GLOBALS['zdz_test_filters']['zdz_ask_launch_rows'] = function () use ( $c ) {
				return array( array( 'ids' => array( 'route-planner' ), 're' => '\broutes\b', 'anywhere' => $c[0], 'pass' => $c[1] ) );
			};
			$row = ZDZ_Ask_Phrases::launch_rows()[0];
			$this->assertSame( $c[2], true === ( $row['anywhere'] ?? null ), "case $i: anywhere" );
			$this->assertSame( $c[3], 'ask' === ( $row['pass'] ?? null ), "case $i: pass" );
			$this->assertSame( ( $c[2] ? 1 : 0 ) + ( $c[3] ? 1 : 0 ), count( array_intersect( array( 'anywhere', 'pass' ), array_keys( $row ) ) ), "case $i: sent only when set" );
		}
	}

	public function test_the_words_handed_over_are_one_line_of_at_most_300_characters(): void {
		$long = str_repeat( "\u{1F6B2}", 310 );
		$asks = array( "  plan\tthree\n routes\u{A0}\u{2028} in Springfield \u{FEFF}", $long, str_repeat( 'a', 299 ) . '  b c', "a\u{0}b\u{85}c" );
		$page = $this->page( $asks );
		foreach ( $asks as $q ) {
			$this->assertSame( $page[ $q ]['said'], ZDZ_Ask_Phrases::said( $q ) );
		}
		$this->assertSame( 'plan three routes in Springfield', ZDZ_Ask_Phrases::said( $asks[0] ) );
		$this->assertSame( 300, mb_strlen( ZDZ_Ask_Phrases::said( $long ), 'UTF-8' ), 'counted by character, none cut in half' );
		$this->assertSame( str_repeat( 'a', 299 ), ZDZ_Ask_Phrases::said( $asks[2] ), 'and trimmed after the cut' );
	}

	/* ── words an app or the business adds ─────────────────────────────────────────────────────────── */

	public function test_an_app_adds_its_own_words_and_a_bad_entry_is_dropped(): void {
		$core = count( ZDZ_Ask_Phrases::repair_words() );
		$GLOBALS['zdz_test_filters']['zdz_ask_repair'] = function ( $w ) {
			return array_merge( $w, array(
				array( 'id' => 'rote', 'heard' => 'rote', 'meant' => 'route', 'plural' => true, 'after' => '(?:plan|the|\d)' ),
				array( 'id' => 'bad-meant', 'heard' => 'foo', 'meant' => '$1 x' ),
				array( 'id' => 'bad-group', 'heard' => '(foo)', 'meant' => 'bar' ),
				array( 'id' => 'bad-name', 'heard' => "(?'n'foo)", 'meant' => 'bar' ),
				array( 'id' => 'bad-both', 'heard' => 'foo', 'meant' => 'bar', 'start' => true, 'after' => 'open' ),
				array( 'id' => 'bad-behind', 'heard' => 'foo(?<=x)', 'meant' => 'bar' ),
				array( 'id' => 'bad-pcre', 'heard' => 'f++oo', 'meant' => 'bar' ),
				array( 'id' => 'bad-type', 'heard' => 'foo', 'meant' => 'bar', 'before' => array( 'x' ) ),
				array( 'id' => 'bad-open', 'heard' => '(?:foo', 'meant' => 'bar' ),
				'not an entry', null, array( 'heard' => '', 'meant' => 'bar' ), array( 'meant' => 'bar' ),
			) );
		};
		$list = ZDZ_Ask_Phrases::repair();
		$this->assertCount( $core + 1, $list );
		$this->assertSame( 'rote', $list[ $core ]['id'] );
		$this->assertSame( 'plan 3 routes and the route', ZDZ_Ask_Phrases::repair_text( 'plan 3 rotes and the rote' ) );
		$this->assertSame( 'learned by rote', ZDZ_Ask_Phrases::repair_text( 'learned by rote' ) );
		$page = $this->page( array( 'plan 3 rotes and the rote', 'learned by rote' ) );
		$this->assertSame( 'plan 3 routes and the route', $page['plan 3 rotes and the rote']['read'] );
		$this->assertSame( 'learned by rote', $page['learned by rote']['read'] );

		$GLOBALS['zdz_test_filters']['zdz_ask_repair'] = function ( $w ) {
			for ( $i = 0; $i < 150; $i++ ) {
				$w[] = array( 'id' => "n$i", 'heard' => "foo$i", 'meant' => 'bar' );
			}
			return $w;
		};
		$this->assertCount( ZDZ_Ask_Phrases::REPAIR_MAX, ZDZ_Ask_Phrases::repair() );
		$GLOBALS['zdz_test_filters']['zdz_ask_repair'] = function () { return 'nonsense'; };
		$this->assertSame( array(), ZDZ_Ask_Phrases::repair() );
		$this->assertSame( 'open massages', ZDZ_Ask_Phrases::repair_text( 'open massages' ) );
	}

	public function test_a_business_adds_the_words_dictation_gets_wrong_for_it(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Ask_Phrases::DICTATION_OPT ] = array(
			array( 'heard' => 'north down', 'meant' => 'Northtown' ),
			array( 'heard' => array( "o'ring", 'oar-ring' ), 'meant' => 'O-ring', 'plural' => true ),
			array( 'heard' => 'four', 'meant' => 'for', 'after' => array( 'estimate', 'quote' ) ),
			array( 'heard' => 'by', 'meant' => 'buy', 'start' => true, 'before' => array( 'more' ) ),
			array( 'heard' => array( 'bench list', 'bench cue' ), 'meant' => 'prep queue' ),   // its own name for an app's screen
			array( 'heard' => 'zurick', 'meant' => 'Zürich' ),
			array( 'heard' => 'café', 'meant' => 'coffee' ),                  // an accent in what is heard: left out
			array( 'heard' => 'to', 'meant' => 'two' ),                       // a common word with nothing around it: left out
			array( 'heard' => 'a.*b', 'meant' => 'x' ),                       // a pattern: left out
			'nonsense',
		);
		$asks = array(
			'schedule for north down tomorrow'  => 'schedule for Northtown tomorrow',
			"check stock for O\u{2019}rings"    => 'check stock for O-rings',
			'do we have oar-ring kits'          => 'do we have O-ring kits',
			'new estimate four Alex'            => 'new estimate for Alex',
			'plan four stops'                   => 'plan four stops',
			'So, by more tape'                  => 'So, buy more tape',
			'stand by more tape is coming'      => 'stand by more tape is coming',
			'send to Alex'                      => 'send to Alex',
			'open massages'                     => 'open messages',
			'open the bench cue'                => 'open the prep queue',
			'new estimate for Alex in zurick'   => 'new estimate for Alex in Zürich',
			'meet at the café'                  => 'meet at the café',
		);
		$page = $this->page( array_keys( $asks ) );
		foreach ( $asks as $q => $want ) {
			$this->assertSame( $want, ZDZ_Ask_Phrases::repair_text( $q ), $q );
			$this->assertSame( $want, $page[ $q ]['read'], $q );
		}
		$this->assertSame( 'prep', $page['open the bench cue']['app'], 'the app it means opens' );
		$this->assertCount( 6, ZDZ_Ask_Phrases::own_slips() );
		$many = array();
		for ( $i = 0; $i < 90; $i++ ) {
			$many[] = array( 'heard' => "foo$i", 'meant' => 'bar' );
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Ask_Phrases::DICTATION_OPT ] = $many;
		$this->assertCount( ZDZ_Ask_Phrases::OWN_SLIPS_MAX, ZDZ_Ask_Phrases::own_slips() );
		$this->assertCount( ZDZ_Ask_Phrases::OWN_SLIPS_MAX + count( ZDZ_Ask_Phrases::repair_words() ), ZDZ_Ask_Phrases::repair() );
	}

	public function test_a_word_the_business_itself_uses_is_never_a_slip(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Ask_Phrases::TRADE_OPT ] = array( 'massage', 'lamp' );
		$this->assertSame( 'open massages', ZDZ_Ask_Phrases::repair_text( 'open massages' ), 'where massages are the trade' );
		$this->assertSame( 'open payroll', ZDZ_Ask_Phrases::repair_text( 'open pay roll' ), 'the rest of the list still works' );
		$this->assertSame( 'new coat for lamps', ZDZ_Ask_Phrases::repair_text( 'new coat for lamps' ), 'a coat for something the business works on' );
		$this->assertSame( 'did we pay roll lamp makers', ZDZ_Ask_Phrases::repair_text( 'did we pay roll lamp makers' ), 'and "roll" right before one' );
		$page = $this->page( array( 'open massages', 'new coat for lamps' ) );
		$this->assertSame( 'open massages', $page['open massages']['read'] );
		$this->assertSame( 'new coat for lamps', $page['new coat for lamps']['read'] );
		unset( $GLOBALS['zdz_test_options'] );
		$this->assertSame( 'new quote for lamps', ZDZ_Ask_Phrases::repair_text( 'new coat for lamps' ), 'Core knows no trade' );
	}

	public function test_a_pack_writes_the_business_words_and_says_which_it_refused(): void {
		$rows = array(
			array( 'heard' => 'north down', 'meant' => 'Northtown', 'colour' => 'blue' ),
			array( 'heard' => 'to', 'meant' => 'two' ),
			array( 'heard' => '(a|b)+', 'meant' => 'x' ),
			array( 'heard' => 'four', 'meant' => 'for', 'after' => array( 'estimate' ) ),
			array( 'heard' => 'x', 'meant' => 'ex' ),
			array( 'heard' => 'same', 'meant' => 'Same' ),
			array( 'heard' => 'by', 'meant' => 'buy', 'start' => true, 'after' => 'please' ),
			array( 'heard' => 'wide', 'meant' => '$1' ),
			'words',
		);
		$p = ZDZ_Ask_Phrases::plan_dictation( array( 'ask.dictation' => $rows ) );
		$this->assertSame( ZDZ_Ask_Phrases::DICTATION_OPT, $p['writes'][0]['option'] );
		$this->assertSame( array( 'Northtown', 'for' ), array_column( $p['writes'][0]['value'], 'meant' ) );
		$refused = array_column( $p['refused'], 'path' );
		$this->assertContains( 'ask.dictation.1.colour', $refused, 'a key it does not know is named' );
		foreach ( array( 2, 3, 5, 6, 7, 8, 9 ) as $n ) {
			$this->assertContains( "ask.dictation.$n", $refused );
		}
		$this->assertNotContains( 'ask.dictation.4', $refused );
		$GLOBALS['zdz_test_options'][ ZDZ_Ask_Phrases::DICTATION_OPT ] = $p['writes'][0]['value'];
		$this->assertSame( 'new estimate for Northtown', ZDZ_Ask_Phrases::repair_text( 'new estimate four north down' ), 'what is written is what the bar reads' );

		$none = ZDZ_Ask_Phrases::plan_dictation( array( 'ask.dictation' => 'north down' ) );
		$this->assertSame( array(), $none['writes'] ?? array() );
		$this->assertCount( 1, $none['refused'] );
		$c = ZDZ_Ask_Phrases::pack_consumer( array( 'other' => 1 ) );
		$this->assertSame( array( 'other', 'ask-dictation' ), array_keys( $c ), 'one entry, added' );
		$this->assertArrayHasKey( 'ask-dictation', ZDZ_Ask_Phrases::pack_consumer( null ) );
	}

	public function test_a_voice_file_reaches_the_bar_and_can_be_taken_back(): void {
		$root = sys_get_temp_dir() . '/zdz-ask-pack-' . getmypid() . '-' . mt_rand();
		mkdir( $root . '/example-co', 0700, true );
		file_put_contents( $root . '/example-co/voice.yml', "pack:\n  schema: 1\nask:\n  dictation:\n    - { heard: north down, meant: Northtown }\n    - heard: [oar ring, or ring]\n      meant: O-ring\n      plural: true\n    - { heard: four, meant: for, after: [estimate, quote] }\n    - { heard: to, meant: two }\n" );
		$GLOBALS['zdz_test_filters'] = array(
			'zdz_identity_pack_paths'     => function () use ( $root ) { return array( $root ); },
			'zdz_identity_pack_consumers' => array( 'ZDZ_Ask_Phrases', 'pack_consumer' ),
		);
		try {
			$p = ZDZ_Identity_Pack::preview( 'example-co' );
			$this->assertSame( array(), $p['errors'] );
			$this->assertContains( 'ask.dictation', array_column( $p['changes'], 'path' ) );
			$this->assertSame( array( 'ask.dictation.4' ), array_column( $p['refused'], 'path' ), 'the common word, by its place in the list' );
			$this->assertArrayNotHasKey( ZDZ_Ask_Phrases::DICTATION_OPT, (array) ( $GLOBALS['zdz_test_options'] ?? array() ), 'a preview writes nothing' );

			$this->assertTrue( ZDZ_Identity_Pack::apply( 'example-co', true )['ok'] );
			$this->assertSame( 'new quote for Northtown, 20 O-rings', ZDZ_Ask_Phrases::repair_text( 'new quote four north down, 20 oar rings' ) );
			ZDZ_Identity_Pack::revert();
			$this->assertSame( 'new quote four north down', ZDZ_Ask_Phrases::repair_text( 'new quote four north down' ) );
		} finally {
			unlink( $root . '/example-co/voice.yml' );
			rmdir( $root . '/example-co' );
			rmdir( $root );
		}
	}

	/* ── the server ────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_server_classifies_the_words_meant_and_looks_ahead_with_the_words_typed(): void {
		$asked = new ArrayObject();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'zdz_owner' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = function ( $caps ) use ( $asked ) {
			$caps['ask.quick'] = array( 'tier' => 'viewer', 'side_effect' => false, 'needs_app' => false, 'provider' => 'unit', 'callback' => function ( $a ) use ( $asked ) {
				$asked[] = $a['question'];
				return array( 'success' => true, 'answered' => false );
			} );
			return $caps;
		};
		ZDZ_Capabilities::flush();
		$q = "pay\u{A0}roll   this month";
		$this->assertSame( 'chat', ZDZ_Orchestrator::classify( $q, 1 )['route'] );
		ZDZ_Orchestrator::classify( 'check the apartment building on Example Street', 1 );
		ZDZ_Orchestrator::quick( 'pay roll this month' );
		$this->assertSame( array( 'payroll this month', 'check the apartment building on Example Street', 'pay roll this month' ), $asked->getArrayCopy() );
	}

	public function test_the_trades_words_count_as_a_question_for_the_quick_answers(): void {
		$this->assertSame( '', ZDZ_Orchestrator::quick_hint_pattern(), 'none configured, none sent' );
		$GLOBALS['zdz_test_options'][ ZDZ_Ask_Phrases::TRADE_OPT ] = array( 'floor lamp', 'mirror' );
		$re = '/' . ZDZ_Orchestrator::quick_hint_pattern() . '/iu';
		foreach ( array( 'how many mirrors last month', 'Floor lamps for Alex?', 'mirror' ) as $q ) {
			$this->assertMatchesRegularExpression( $re, $q );
		}
		$this->assertDoesNotMatchRegularExpression( $re, 'the mirroring' );
		$GLOBALS['zdz_test_filters']['zdz_ask_quick_words'] = function () { return array( 'rug', '(x)' ); };
		$re = '/' . ZDZ_Orchestrator::quick_hint_pattern() . '/iu';
		$this->assertMatchesRegularExpression( $re, 'any rug jobs' );
		$this->assertMatchesRegularExpression( $re, 'any mirrors' );
	}
}
