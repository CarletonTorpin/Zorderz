<?php
/**
 * ZDZ_Privacy_View_Figures: totals an account at the level "Aggregate figures" may read, and how such a reply is masked.
 *
 *   - The requests are the ones the totals door names, each with exactly its fields, and open only at the level while the
 *     door says exactly true for the signed-in account. No filter opens one. Before the apps load, only the level counts.
 *   - In that one reply a figure of its own stays a figure, unless it reads as a document's number or stands in a link; a
 *     label of its own is spared the guess at names, and nothing else. After it, every masking is the ordinary one.
 *   - The chat names, for each of its answers made of totals, the figures and labels in it: they hold for that text alone.
 *
 * The door and the chat's lane are stand-ins here.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-view-gate-doubles.php';

/** The totals door, answering what a test tells it to. */
class ZDZ_Test_Kpv_Door {
	const FIELDS  = array( 'example_totals_health' => array(), 'example_totals_ask' => array( 'question' ), 'example_totals_run' => array( 'spec' ) );
	const NOTES   = array( 'A group with fewer than %d customers is never listed here.' );
	const REFUSAL = 'Not available at this access level';
	public static $says  = true;
	public static $asked = array();
	public static function guard() {}
	public static function pv_open( $uid = null ) {
		self::$asked[] = $uid;
		if ( self::$says instanceof Throwable ) {
			throw self::$says;
		}
		return is_callable( self::$says ) ? call_user_func( self::$says ) : self::$says;
	}
}
class ZDZ_Test_Kpv_Door_Private { const FIELDS = ZDZ_Test_Kpv_Door::FIELDS; public static function guard() {} private static function pv_open( $uid ) { return true; } }
class ZDZ_Test_Kpv_Door_Instance { const FIELDS = ZDZ_Test_Kpv_Door::FIELDS; public static function guard() {} public function pv_open( $uid ) { return true; } }
class ZDZ_Test_Kpv_Door_Nobody { const FIELDS = ZDZ_Test_Kpv_Door::FIELDS; public static function guard() {} public static function pv_open() { return true; } }
class ZDZ_Test_Kpv_Door_Unlocked { const FIELDS = ZDZ_Test_Kpv_Door::FIELDS; public static function pv_open( $uid ) { return true; } }

/** The chat's lane. */
class ZDZ_Test_Kpv_Lane {
	const REPLY_ACTIONS = array( 'zana_send_message', 'zana_load_session', 'zana_list_sessions' );
	public static $says  = array();
	public static $asked = array();
	public static function chat_figures( $uid, $action ) {
		self::$asked[] = array( $uid, $action );
		if ( self::$says instanceof Throwable ) {
			throw self::$says;
		}
		return self::$says;
	}
}
class ZDZ_Test_Kpv_Lane_One { public static function chat_figures( $uid ) { return array( array( 'text' => 'The figure for 2025 is 1002.', 'numbers' => array( '1002' ) ) ); } }

/** The ledger's names, for the names of one word, and the accounts before the plugins load. */
class ZDZ_Test_Kpv_Ledger_Db {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $names      = array( 'Alex Riley', 'Copperfield', ' Lanternco ' );
	public $broken     = false;
	public $accounts   = array( 'zdz_privacy_view' => array( 9 ), 'zdz_privacy_view_level' => array( 9 ) );
	public $asked      = 0;
	public function prepare( $sql, ...$a ) { return array( $sql, $a ); }
	public function get_var( $q ) { return 'wp_zana_ledger_invoices' === ( $q[1][0] ?? '' ) ? 'wp_zana_ledger_invoices' : null; }
	public function get_results( $q ) {
		if ( is_array( $q ) ) {
			return array_map( function ( $id ) { return array( 'id' => $id, 'login' => 'account' . $id ); }, $this->accounts[ $q[1][0] ] ?? array() );
		}
		$this->asked++;
		if ( $this->broken ) {
			$this->last_error = 'gone';
			return array();
		}
		return array_map( function ( $n ) { return array( 'customer_name' => $n ); }, $this->names );
	}
}

final class PrivacyViewFiguresTest extends TestCase {

	private $was = null;

	private static function prop( $name, $value ): void {
		$p = new ReflectionProperty( 'ZDZ_Privacy_View_Figures', $name );
		$p->setAccessible( true );
		$p->setValue( null, $value );
	}

	protected function setUp(): void {
		ZDZ_Test_Kpv_Request::reset();
		ZDZ_Test_Kpv_Request::people();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		self::prop( 'door', 'ZDZ_Test_Kpv_Door' );
		self::prop( 'lane', 'ZDZ_Test_Kpv_Lane' );
		self::prop( 'hub', 'ZDZ_Test_Kpv_No_Hub' );
		ZDZ_Test_Kpv_Door::$says  = true;
		ZDZ_Test_Kpv_Door::$asked = array();
		ZDZ_Test_Kpv_Lane::$says  = array();
		ZDZ_Test_Kpv_Lane::$asked = array();
		$this->was       = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new ZDZ_Test_Kpv_Ledger_Db();
		self::level( 'aggregate' );
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_known_docs'] = function () { return array( 1001 => 'invoice', 1002 => 'invoice', 2001 => 'estimate', 412 => 'invoice', 10010 => 'invoice' ); };
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_own_names']  = function ( $n ) { return array_merge( (array) $n, array( 'Harborview', 'Zinnia Point', 'Alex Riley', 'Copperfield', 'Lanternco Signs', '555-555-0142', 'willow@example.com' ) ); };
	}

	protected function tearDown(): void {
		self::prop( 'door', 'ZCH_Agg' );
		self::prop( 'lane', 'ZANA_Agg_Lane' );
		self::prop( 'hub', 'ZCH_Hub_Client' );
		$GLOBALS['wpdb'] = $this->was;
		ZDZ_Test_Kpv_Request::reset();
	}

	private static function level( $level, $chat = null ): void {
		$GLOBALS['zdz_test_user_meta'][ ZDZ_Test_Kpv_Request::ACCOUNT ] = array_filter( array( 'zdz_privacy_view' => '1', 'zdz_privacy_view_level' => $level, 'zdz_privacy_view_chat' => $chat ) );
	}

	/** The gate's verdict on one of the door's requests, as its script sends it. */
	private static function ask( $action = 'example_totals_ask', array $extra = array() ): string {
		return ZDZ_Test_Kpv_Request::hit( 'ajax', array(), ZDZ_Test_Kpv_Request::own( $action, $extra ) );
	}

	/** A totals reply: three groups, one of them a postal code's. */
	private static function body( array $more = array() ): array {
		return array_replace_recursive( array(
			'groups'        => array( 'Harborview', '10010 Zinnia Point', 'Copperfield' ),
			'rows'          => array( array( '2025', 0, 412, false ), array( '2025', 1, 1002, false ), array( '2025', 2, 7, false ) ),
			'total'         => array( 'value' => 2001, 'customers' => 55 ),
			'min_customers' => 5,
			'measure'       => array( 'label' => 'Jobs done' ),
			'notes'         => array( 'A group with fewer than 5 customers is never listed here.' ),
			'spec'          => array( 'filters' => array( 'zips' => array( '10010' ) ), 'periods' => array( 'last_412m' ) ),
		), $more );
	}

	private static function send( array $data ): array {
		return json_decode( (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'success' => true, 'data' => $data ) ), 'application/json; charset=UTF-8' ), true )['data'];
	}

	/* ── the door ───────────────────────────────────────────────────────────── */

	public function test_the_doors_requests_open_at_the_level_while_it_says_true(): void {
		foreach ( array_keys( ZDZ_Test_Kpv_Door::FIELDS ) as $a ) {
			$this->assertSame( '', self::ask( $a ), $a );
		}
		$this->assertContains( ZDZ_Test_Kpv_Request::ACCOUNT, ZDZ_Test_Kpv_Door::$asked, 'told whose account it is asked about' );
		$this->assertNotSame( '', self::ask( 'example_totals_run', array( 'question' => 'x' ) ), 'each with its own fields only' );
		$this->assertNotSame( '', self::ask( 'example_totals_health', array( 'x' => '1' ) ) );
		$this->assertNotSame( '', ZDZ_Test_Kpv_Request::hit( 'ajax', array( 'action' => 'example_totals_health', 'nonce' => 'n' ) ), 'never by GET' );
		foreach ( array( false, 1, 'true', null, array( true ), new RuntimeException( 'x' ) ) as $says ) {
			ZDZ_Test_Kpv_Door::$says = $says;
			$this->assertSame( 'ajax:example_totals_ask', self::ask(), 'only exactly true opens it' );
		}
	}

	public function test_without_the_level_no_filter_opens_them(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_allowed_ajax'] = function ( $a ) { return array_merge( $a, array( 'example_totals_ask' ) ); };
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_ajax_keys']    = function ( $r ) { return $r + array( 'example_totals_ask' => array( 'question', 'anything' ) ); };
		foreach ( array( null, 'Aggregate', '1' ) as $level ) {
			self::level( $level );
			$this->assertSame( 'ajax:example_totals_ask', self::ask() );
		}
		self::level( 'aggregate' );
		$this->assertSame( array( 'action', 'nonce', 'question' ), ZDZ_Privacy_View::ajax_keys( 'example_totals_ask' ), 'and the door\'s row is the only one' );
		$d = ZDZ_Privacy_View::declared_now();
		$this->assertArrayNotHasKey( 'example_totals_ask', $d['ajax'] );
		$this->assertSame( array( 'question' ), $d['figures']['example_totals_ask'] );
	}

	public function test_a_door_of_another_shape_is_no_door(): void {
		foreach ( array( 'ZDZ_Test_Kpv_Door_Private', 'ZDZ_Test_Kpv_Door_Instance', 'ZDZ_Test_Kpv_Door_Nobody', 'ZDZ_Test_Kpv_Door_Unlocked', 'ZDZ_Test_Kpv_No_Such_Door' ) as $class ) {
			self::prop( 'door', $class );
			$this->assertFalse( ZDZ_Privacy_View_Figures::ready(), $class );
		}
	}

	public function test_the_door_is_asked_only_for_the_person_signed_in_and_never_while_it_is_being_asked(): void {
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::ADMIN;
		$this->assertFalse( ZDZ_Privacy_View_Figures::ready( ZDZ_Test_Kpv_Request::ACCOUNT ) );
		$this->assertSame( array(), ZDZ_Test_Kpv_Door::$asked, 'an administrator\'s page never waits for the hub' );
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::ACCOUNT;
		$inner = null;
		ZDZ_Test_Kpv_Door::$says = function () use ( &$inner ) { $inner = ZDZ_Privacy_View_Figures::ready(); return true; };
		$this->assertTrue( ZDZ_Privacy_View_Figures::ready() );
		$this->assertFalse( $inner );
	}

	public function test_before_the_apps_load_the_level_alone_is_asked(): void {
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::ADMIN;
		ZDZ_Privacy_View::remember_declared( true );
		$GLOBALS['zdz_test_current_user'] = ZDZ_Test_Kpv_Request::ACCOUNT;
		self::prop( 'door', 'ZDZ_Test_Kpv_No_Such_Door' );   // no app has loaded
		$post = array( 'action' => 'example_totals_ask', 'nonce' => 'n', 'question' => 'x' );
		ZDZ_Test_Kpv_Request::set( 'early_login', 'account9' );
		$this->assertSame( '', ZDZ_Test_Kpv_Request::early( 'ajax', array(), $post ), 'the one account the cookies name is at the level' );
		$GLOBALS['wpdb']->accounts = array( 'zdz_privacy_view' => array( 9 ), 'zdz_privacy_view_level' => array() );
		$this->assertSame( 'ajax:example_totals_ask', ZDZ_Test_Kpv_Request::early( 'ajax', array(), $post ) );
		ZDZ_Test_Kpv_Request::set( 'early_login', '' );
		ZDZ_Test_Kpv_Request::build( 'ajax', array(), $post );
		ZDZ_Test_Kpv_Request::set( 'defer_ready', true );
		$this->assertSame( 'ajax:example_totals_ask', ZDZ_Privacy_View::verdict(), 'at plugins_loaded, only for the account WordPress named' );
		ZDZ_Test_Kpv_Request::set( 'judge_uid', ZDZ_Test_Kpv_Request::ACCOUNT );
		$this->assertSame( '', ZDZ_Privacy_View::verdict() );
		self::level( null );
		$this->assertSame( 'ajax:example_totals_ask', ZDZ_Privacy_View::verdict() );
		ZDZ_Test_Kpv_Request::set( 'defer_ready', false );
		ZDZ_Test_Kpv_Request::set( 'judge_uid', null );
	}

	/* ── one totals reply ───────────────────────────────────────────────────── */

	public function test_a_figure_of_the_reply_stays_a_figure(): void {
		$this->assertSame( '', self::ask() );
		$out = self::send( self::body( array( 'caption' => 'The largest is 412, then 1002; 2001 in all. Also 1001.', 'title' => 'Customers, last 412 months' ) ) );
		$this->assertStringContainsString( 'is 412, then 1002; 2001 in all', $out['caption'] );
		$this->assertStringNotContainsString( '1001', $out['caption'], 'a number the reply does not explain is a document\'s, as always' );
		$this->assertStringContainsString( 'last 412 months', $out['title'] );
		$this->assertSame( array( '2025', 0, 412, false ), $out['rows'][0] );
	}

	public function test_a_figure_that_reads_as_a_documents_number_is_coded(): void {
		foreach ( array( 'quote 412', 'Ref 412', 'the invoice is 412', '412 (invoice)', 'bill no 412', 'work order 412', 'factura 412', 'N° 412', "in\u{00AD}voice was 412", 'Ｉｎｖｏｉｃｅ was 412', 'case      412',
			'412 jobs', 'see https://example.com/open?n=412 now', 'href= 412 x', 'a="412' ) as $t ) {
			ZDZ_Privacy_View::flush();
			ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
			$this->assertSame( '', self::ask() );
			$out = self::send( self::body( array( 'caption' => "It says {$t} there" ) ) );
			$this->assertDoesNotMatchRegularExpression( '/(?<!\d)412(?!\d)/', $out['caption'], $t );
		}
		foreach ( array( 'jobs, 412', 'up to 412 customers', 'the count was 412.' ) as $t ) {
			ZDZ_Privacy_View::flush();
			ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
			$this->assertSame( '', self::ask() );
			$this->assertStringContainsString( '412', self::send( self::body( array( 'caption' => 'jobs, 412' === $t ? 'Largest: Harborview, 412' : $t ) ) )['caption'], $t );
		}
	}

	public function test_only_the_replys_own_figure_fields_explain_a_number(): void {
		foreach ( array(
			'a number under a key of another name' => array( 'total' => array( 'invoice_number' => 1001 ) ),
			'a row that is no row of four'         => array( 'rows' => array( 3 => array( 'x' => 1, 2 => 1001 ) ) ),
			'a period in free text'                => array( 'spec' => array( 'periods' => array( 'Harborview 1001' ) ) ),
			'a least group of three digits'        => array( 'min_customers' => 1001 ),
		) as $what => $more ) {
			ZDZ_Privacy_View::flush();
			ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
			$this->assertSame( '', self::ask() );
			$out = self::send( array_replace( self::body(), $more, array( 'caption' => 'It was 1001 then.' ) ) );
			$this->assertStringNotContainsString( '1001', $out['caption'], $what );
		}
	}

	/** Here 10010 and 10011 are document numbers of the ledger as well. */
	public function test_a_postal_code_the_reply_groups_or_filters_by_stays_one(): void {
		$docs = function () { return array( 10010 => 'invoice', 10011 => 'invoice', 1001 => 'invoice' ); };
		$send = function ( array $more ) use ( $docs ) {
			ZDZ_Privacy_View::flush();
			ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
			$GLOBALS['zdz_test_filters']['zdz_privacy_view_known_docs'] = $docs;
			$this->assertSame( '', self::ask() );
			return self::send( array_replace( self::body(), $more ) );
		};
		$by  = array( 'groups' => array( '10010 Harborview', '10011', 'Copperfield' ), 'spec' => array( 'filters' => array() ), 'caption' => 'Largest: 10010 Harborview, 412; then 10011.' );
		$out = $send( $by + array( 'split' => array( 'key' => 'zip', 'label' => 'ZIP code' ) ) );
		$this->assertSame( array( '10010 Harborview', '10011' ), array_slice( $out['groups'], 0, 2 ) );
		$this->assertSame( $by['caption'], $out['caption'] );
		$out = $send( $by + array( 'split' => array( 'key' => 'area', 'label' => 'Area' ) ) );
		$this->assertStringNotContainsString( '9021', $out['groups'][0] . $out['caption'], 'grouped by anything else, a number at the start of a label is not a postal code' );
		// said to be one, beside a word a document's number has too
		$zips = array( 'spec' => array( 'filters' => array( 'zips' => array( '10010', '10011' ) ) ) );
		foreach ( array( 'Jobs in ZIP 10010 and 10011 by town', 'Jobs in ZIP codes 10010, 10011', 'Jobs by month, postal code 10011' ) as $title ) {
			$this->assertSame( $title, $send( $zips + array( 'title' => $title ) )['title'] );
		}
		foreach ( array( 'Jobs 10010 by town', 'Jobs in ZIP: invoice 10010', 'ZIP 10010 (invoice)', 'Jobs in ZIP 1001', 'Jobs in ZIP 10010', 'see https://example.com/zip 10010' ) as $i => $title ) {
			$out = $send( ( 4 === $i ? array( 'spec' => array( 'filters' => array() ) ) : $zips ) + array( 'title' => $title ) )['title'];
			$this->assertSame( 5 === $i ? 1 : 0, preg_match( '/10010|1001/', $out ), $title . ' -> ' . $out );
		}
	}

	public function test_a_label_is_spared_the_guess_and_nothing_else(): void {
		$this->assertSame( '', self::ask() );
		$out = self::send( self::body( array(
			'caption' => 'Harborview leads. Zinnia Point and Copperfield follow. Riley Harborview asked, and Alex Riley too. Call 555-555-0142.',
			'chips'   => array( array( 'label' => 'Not Harborview' ) ),
		) ) );
		$this->assertSame( 'Harborview', $out['groups'][0], 'an unknown word is a name to the rule; as the reply\'s own label it stays' );
		$this->assertSame( 'Not Harborview', $out['chips'][0]['label'] );
		$this->assertStringContainsString( 'Harborview leads.', $out['caption'] );
		$this->assertStringContainsString( '[name] Harborview asked', $out['caption'], 'the word beside a label is still a name' );
		$this->assertStringNotContainsString( 'Alex', $out['caption'], 'a customer the coder knows is coded, label or not' );
		$this->assertStringNotContainsString( 'Copperfield', (string) json_encode( $out ), 'a customer the ledger names in one word is no label' );
		$this->assertStringNotContainsString( '555-0142', $out['caption'] );
		$this->assertSame( 'A group with fewer than 5 customers is never listed here.', $out['notes'][0] );
	}

	public function test_a_label_given_that_the_reply_does_not_show_is_a_name(): void {
		$this->assertSame( '', self::ask() );
		$out = self::send( array_replace( self::body( array( 'caption' => 'Harborview is not in it.' ) ), array( 'groups' => array( 'North', 'South', 'West' ) ) ) );
		$this->assertStringNotContainsString( 'Harborview', $out['caption'] );
		ZDZ_Privacy_View::flush();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		$this->assertSame( '', self::ask() );
		$out = self::send( self::body( array( 'notes' => array( 'Harborview asked us to call back' ), 'message' => 'Harborview' ) ) );
		$this->assertSame( 'Harborview asked us to call back', $out['notes'][0], '(the label stands as a group here)' );
	}

	public function test_when_the_ledgers_names_cannot_be_read_no_label_is_taken(): void {
		$GLOBALS['wpdb']->broken = true;
		$this->assertSame( '', self::ask() );
		$this->assertStringNotContainsString( 'Harborview', (string) json_encode( self::send( self::body() ) ) );
	}

	public function test_a_postal_codes_group_is_a_place_not_a_street(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_words'] = function ( $v ) { $v['phrases'][] = 'zinnia point'; return $v; };
		ZDZ_Privacy_View::flush();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		$this->assertSame( '', self::ask() );
		$out = self::send( self::body( array( 'caption' => 'In 10010 Zinnia Point. Not at 1450 Zinnia Point.' ) ) );
		$this->assertSame( '10010 Zinnia Point', $out['groups'][1] );
		$this->assertStringContainsString( 'In 10010 Zinnia Point.', $out['caption'] );
		$this->assertStringNotContainsString( '1450', $out['caption'], 'a house number is a street all the same' );
	}

	public function test_after_that_reply_every_masking_is_the_ordinary_one(): void {
		$this->assertSame( '', self::ask() );
		self::send( self::body() );
		$again = self::send( self::body( array( 'caption' => 'The largest is 412 in Harborview.' ) ) );
		$this->assertStringNotContainsString( '412', $again['caption'] );
		$this->assertStringNotContainsString( 'Harborview', (string) json_encode( $again ) );
	}

	public function test_no_other_request_gets_it(): void {
		foreach ( array(
			'never judged by the gate'     => function () { self::ask(); ZDZ_Privacy_View_Figures::let_by( '' ); },
			'refused for a field too many' => function () { $this->assertNotSame( '', self::ask( 'example_totals_ask', array( 'x' => '1' ) ) ); },
			'another allowed read'         => function () { $this->assertSame( '', self::ask( 'zana_list_sessions' ) ); $_REQUEST['action'] = 'example_totals_ask'; },
		) as $what => $request ) {
			ZDZ_Privacy_View::flush();
			ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
			$request();
			$out = self::send( self::body( array( 'caption' => 'The largest is 412.' ) ) );
			$this->assertStringNotContainsString( '412', $out['caption'], $what );
		}
	}

	/* ── the chat's answers made of totals ──────────────────────────────────── */

	const TEXT = 'The figure for 2025 is 1002.';

	private static function chat( $says, array $messages, $action = 'zana_load_session' ): array {
		unset( $GLOBALS['zdz_test_filters']['zdz_privacy_view_own_names'] );   // (the totals door gives labels for its own reply alone)
		ZDZ_Test_Kpv_Lane::$says = $says;
		self::ask( $action );
		$json = (string) json_encode( array( 'success' => true, 'data' => array( 'messages' => $messages ) ) );
		return json_decode( (string) ZDZ_Privacy_View::mask_json_text( $json ), true )['data']['messages'];
	}

	public function test_the_figures_hold_for_the_named_text_alone(): void {
		$out = self::chat( array( array( 'text' => self::TEXT, 'numbers' => array( '1002' ) ) ), array( self::TEXT, 'Is it 1002?', self::TEXT . ' ' ) );
		$this->assertSame( self::TEXT, $out[0] );
		$this->assertStringNotContainsString( '1002', $out[1] );
		$this->assertStringNotContainsString( '1002', $out[2], 'not a text that is only nearly the same' );
		$this->assertSame( array( array( 9, 'zana_load_session' ) ), ZDZ_Test_Kpv_Lane::$asked, 'the lane is asked once, whose account and which reply' );
	}

	public function test_a_later_reply_of_the_request_is_masked_as_always(): void {
		$says = array( array( 'text' => self::TEXT, 'numbers' => array( '1002' ) ) );
		self::chat( $says, array( self::TEXT ) );
		$again = json_decode( (string) ZDZ_Privacy_View::mask_json_text( (string) json_encode( array( self::TEXT ) ) ), true );
		$this->assertStringNotContainsString( '1002', $again[0] );
	}

	public function test_the_output_filter_reads_the_same_lane(): void {
		ZDZ_Test_Kpv_Lane::$says = array( array( 'text' => self::TEXT, 'numbers' => array( '1002' ) ) );
		self::ask( 'zana_send_message' );
		$out = (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'response' => self::TEXT ) ), 'application/json' );
		$this->assertStringContainsString( self::TEXT, $out );
	}

	public function test_a_label_in_a_chat_answer(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_words'] = function ( $v ) { $v['phrases'][] = 'zinnia point'; return $v; };   // a place the site knows
		$t   = 'Harborview had 412 customers. Riley Harborview did not. In 10010 Zinnia Point, 7.';
		$out = self::chat( array( array( 'text' => $t, 'numbers' => array( '412', '7', '10010' ), 'labels' => array( 'Harborview', '10010 Zinnia Point', 'Not here at all' ) ) ), array( $t ) );
		$this->assertStringContainsString( 'Harborview had 412 customers. [name] Harborview did not.', $out[0] );
		$this->assertStringContainsString( 'In 10010 Zinnia Point, 7.', $out[0], 'nor is its postal code\'s group read as a street' );
	}

	public function test_when_it_is_not_that_reply_nothing_is_kept(): void {
		$says = array( array( 'text' => self::TEXT, 'numbers' => array( '1002' ) ) );
		foreach ( array(
			'the door is shut'               => function () { ZDZ_Test_Kpv_Door::$says = false; },
			'the chat\'s switch is off'      => function () { self::level( 'aggregate', 'off' ); },
			'no level'                       => function () { self::level( null ); },
			'the lane cannot be told whose'  => function () { self::prop( 'lane', 'ZDZ_Test_Kpv_Lane_One' ); },
			'no lane'                        => function () { self::prop( 'lane', 'ZDZ_Test_Kpv_No_Such_Lane' ); },
			'the lane falls over'            => function () use ( &$says ) { $says = new RuntimeException( 'x' ); },
		) as $what => $change ) {
			$this->tearDown();
			$this->setUp();
			$change();
			$this->assertStringNotContainsString( '1002', self::chat( $says, array( self::TEXT ) )[0], $what );
		}
	}

	public function test_an_entry_that_is_not_well_formed_is_dropped_and_the_others_stand(): void {
		$good = array( 'text' => self::TEXT, 'numbers' => array( '1002' ) );
		$bad  = array(
			array( 'text' => 'It is 412 now.', 'numbers' => array( '412' ), 'more' => 1 ),
			array( 'text' => 'It is 412 now.', 'numbers' => array( 412 ) ),
			array( 'text' => 'It is 412 now.', 'numbers' => array( '412 now' ) ),
			array( 'text' => 'It is 412 now.', 'numbers' => array( 'a' => '412' ) ),
			array( 'text' => 'It is 412 now.', 'numbers' => array( '0412' ), 'labels' => array( ' ' ) ),
			array( 'text' => '', 'numbers' => array( '412' ) ),
			array( 'text' => "It is 412 \xFF", 'numbers' => array( '412' ) ),
			'It is 412 now.',
			array( 'text' => 'It is 412 now.', 'numbers' => array_fill( 0, 5001, '412' ) ),
		);
		foreach ( $bad as $i => $b ) {
			$this->tearDown();
			$this->setUp();
			$out = self::chat( array( $b, $good ), array( 'It is 412 now.', self::TEXT ) );
			$this->assertStringNotContainsString( '412', $out[0], 'entry ' . $i );
			$this->assertSame( self::TEXT, $out[1], 'entry ' . $i );
		}
		$this->tearDown();
		$this->setUp();
		$this->assertStringNotContainsString( '1002', self::chat( array( 'x' => $good ), array( self::TEXT ) )[0], 'an answer that is no list' );
	}
}
