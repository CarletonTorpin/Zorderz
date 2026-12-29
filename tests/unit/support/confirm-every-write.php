<?php
/**
 * Every change the chat can make, asked for and confirmed: a script of its own (php confirm-every-write.php), run by
 * ChatConfirmEveryWriteTest.php, which reads the JSON it prints.
 *
 * The rows of the verb registry, the apps' chat bridges, and the chat's own Confirm are the shipped ones. Behind each
 * bridge stands a small stand-in for the part of the app that writes, which notes what it did and can be told to fail
 * the way that part fails. Each verb is asked for once in a world where it works and once in a world where it does not,
 * and Confirm is pressed twice; what is printed is what the person was told and what had happened.
 *
 * Made-up data only (Alex, Jordan, Example Co).
 */

require dirname( __DIR__, 2 ) . '/bootstrap-unit.php';

$root = dirname( __DIR__, 3 );
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
define( 'ZANA_APP_ID', 'sales-analytics' );
foreach ( array( 'CREATE', 'UPDATE', 'SEND', 'STUB', 'LOOKUP', 'ATTACH_EMAIL' ) as $m ) {
	define( 'ZEST_MARKER_' . $m, '[ZEST_' . $m . ']' );
}
define( 'ZSV_MARKER_LOOKUP', '[ZDZ_SURVEY_LOOKUP]' );
define( 'ZSV_MARKER_EXCLUDE', '[ZDZ_SURVEY_EXCLUDE]' );
define( 'ZSV_MARKER_EXCLUDE_DRAFT', '[ZDZ_SURVEY_EXCLUDE_DRAFT]' );

/** What was written, and whether writing works now. */
final class Confirm_World {
	public static $did   = array();
	public static $works = true;
	public static function write( string $what ): bool {
		if ( self::$works ) {
			self::$did[] = $what;
		}
		return self::$works;
	}
}

/* ── the few WordPress functions the bootstrap leaves out ── */
$fns = array(
	'get_transient'        => function ( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; },
	'set_transient'        => function ( $k, $v, $t = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; },
	'delete_transient'     => function ( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; },
	'update_option'        => function ( $k, $v, $a = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; },
	'get_user_meta'        => function ( $uid, $k, $one = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $k ] ?? ''; },
	'get_current_user_id'  => function () { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); },
	'_n'                   => function ( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; },
	'wp_date'              => function ( $f, $ts = null ) { return gmdate( $f, null === $ts ? time() : (int) $ts ); },
	'date_i18n'            => function ( $f, $ts = false ) { return gmdate( $f, false === $ts ? time() : (int) $ts ); },
	'wp_timezone'          => function () { return new DateTimeZone( 'UTC' ); },
	'has_filter'           => function ( $h, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $h ] ); },
	'home_url'             => function ( $p = '' ) { return 'https://app.example.com' . $p; },
	'esc_url_raw'          => function ( $u, $p = null ) { return (string) $u; },
	'wp_json_encode'       => function ( $v ) { return json_encode( $v ); },
	'wp_parse_url'         => function ( $u, $c = -1 ) { return parse_url( (string) $u, $c ); },
	'sanitize_email'       => function ( $e ) { return filter_var( (string) $e, FILTER_VALIDATE_EMAIL ) ? (string) $e : ''; },
	'sanitize_textarea_field' => function ( $s ) { return trim( strip_tags( (string) $s ) ); },
	'wp_strip_all_tags'    => function ( $s ) { return trim( strip_tags( (string) $s ) ); },
	'zdh_user_can_use'     => function ( $uid ) { return $uid > 0; },
	'zdh_user_is_admin'    => function ( $uid ) { return 1 === $uid; },
	'zdh_is_kiosk'         => function ( $uid ) { return false; },
	'zsch_user_can_write'  => function ( $uid ) { return $uid > 0; },
	'zjob_component_label' => function ( $c ) { return ucfirst( (string) $c ); },
	'zjob_default_component' => function () { return 'other'; },
);
foreach ( $fns as $name => $fn ) {
	if ( ! function_exists( $name ) ) {
		$GLOBALS['confirm_fn'][ $name ] = $fn;
		eval( "function $name( ...\$a ) { return call_user_func_array( \$GLOBALS['confirm_fn']['$name'], \$a ); }" ); // sentinel:allow a fixed list of names above, no input
	}
}

/** A database whose statements really run (SQLite in memory); writes fail while the world does not work. */
final class Confirm_DB {
	public $prefix = 'wp_', $options = 'wp_options', $usermeta = 'wp_usermeta', $last_error = '', $insert_id = 0;
	private $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->sqliteCreateFunction( 'CONCAT', function ( ...$a ) { return implode( '', $a ); } );
		$this->pdo->query( 'CREATE TABLE wp_options (option_name TEXT UNIQUE, option_value TEXT, autoload TEXT)' );
		$this->pdo->query( 'CREATE TABLE wp_zsv_leads (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, city TEXT, crm_lead_id TEXT, operator_status TEXT)' );
		$this->pdo->query( 'CREATE TABLE wp_zsv_exclusions (id INTEGER PRIMARY KEY, email TEXT, customer_name TEXT, reason TEXT, permanent INTEGER, lead_id INTEGER, user_id INTEGER, created_at TEXT)' );
		$this->pdo->query( 'CREATE TABLE wp_zdz_contacts (id INTEGER PRIMARY KEY, lead_id, ref_kind, ref_id, user_id, channel, outcome, result, app, occurred_at, reached_at, note, tap_key, dedupe, ns_state, ns_next_at)' );
		$this->pdo->query( 'CREATE TABLE wp_zana_referrals (id INTEGER PRIMARY KEY, case_id INTEGER UNIQUE, zip, place, work, candidates DEFAULT \'\', finds DEFAULT 0, found_at, found_by DEFAULT 0, vetted_idx DEFAULT -1, vetted_note DEFAULT \'\', vetted_at, vetted_by DEFAULT 0, emailed_at, emailed_by DEFAULT 0, emailed_how DEFAULT \'\', closed_at, closed_by DEFAULT 0)' );
		$this->pdo->query( "INSERT INTO wp_zsv_leads VALUES (1, 'Alex', 'Example', 'alex@example.com', 'Sampletown', '41', ''), (2, 'Jordan', 'Example', 'jordan@example.com', '', NULL, '')" );
	}
	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		$i    = 0;
		return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : $this->pdo->quote( (string) $v ) );
		}, $sql );
	}
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	private function write( string $what, string $sql ) {
		if ( false === strpos( $sql, 'wp_options' ) && ! Confirm_World::write( $what ) ) {
			$this->last_error = 'gone away';
			return false;
		}
		$this->last_error = '';
		return $this->pdo->query( str_replace( 'INSERT IGNORE', 'INSERT OR IGNORE', $sql ) )->rowCount();
	}
	public function query( $sql ) { return $this->write( strtok( $sql, '(' ), (string) $sql ); }
	public function get_row( $sql, $o = null ) { return $this->pdo->query( (string) $sql )->fetch( PDO::FETCH_ASSOC ) ?: null; }
	public function get_results( $sql, $o = null ) { return $this->pdo->query( (string) $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	public function get_var( $sql ) { $r = $this->pdo->query( (string) $sql )->fetch( PDO::FETCH_NUM ); return $r ? $r[0] : null; }
	private function lit( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }
	public function insert( $t, $row, $f = null ) {
		$n = $this->write( 'insert ' . $t, "INSERT INTO $t (" . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'lit' ), $row ) ) . ')' );
		$this->insert_id = $n ? (int) $this->pdo->lastInsertId() : 0;
		return $n;
	}
	public function update( $t, $row, $where, $f = null, $w = null ) {
		$set = array();
		foreach ( $row as $k => $v ) { $set[] = "$k = " . $this->lit( $v ); }
		$if = array();
		foreach ( $where as $k => $v ) { $if[] = "$k = " . $this->lit( $v ); }
		return $this->write( 'update ' . $t, "UPDATE $t SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $if ) );
	}
}

/* ── the part of each app that writes ── */
class ZEST_Access { public static function field_permissions( $u ) { return array( 'view_pricing' => true ); } public static function is_admin_tier( $u ) { return true; } private static function r() { return array( 'id' => 9, 'billing_doc_num' => '1042', 'customer_name' => 'Alex Example', 'customer_email' => 'alex@example.com', 'approved_fp' => 'f1' ); } public static function row( $id, $u = 0 ) { return 9 === (int) $id ? self::r() : null; } public static function row_by_number( $n ) { return '1042' === $n ? self::r() : null; } public static function may_open( $r, $u ) { return true; } public static function is_kiosk( $u ) { return false; } }
class ZEST_Salesperson { public static function is_admin_tier( $u ) { return true; } public static function is_kiosk( $u ) { return false; } public static function initials_of( $u ) { return 'AE'; } }
class ZEST_Side_Notes { public static function apply( $l ) { return $l; } }
class ZEST_Sizes { public static function settle( $l ) { return $l; } public static function customer_text( $l ) { return (string) ( $l['sub_description'] ?? '' ); } }
class ZEST_Price_Book_Lines { public static function packages( $l ) { return array( 'items' => $l, 'flags' => array() ); } }
class ZEST_Making { public static function sellers_may_zero() { return false; } }
class ZEST_Billing_View { public static function sees_prices( $u ) { return true; } }
class ZEST_Crm_Lead { public static function ready() { return false; } public static function id( $v ) { return ctype_digit( (string) $v ) ? (string) $v : ''; } }
class ZEST_Lead_Stub { public static function find( $said ) { return array( 'ok' => true, 'id' => $said, 'name' => 'Sam Example', 'about' => array() ); } public static function taken( $id ) { return null; } }
class ZEST_FreshBooks { public static function clean_email( $e ) { return sanitize_email( $e ); } public static function is_configured() { return false; } }
class ZEST_Approve { public static function send( $row, $uid ) { return Confirm_World::write( 'sent' ) ? array( 'ok' => true ) : array( 'ok' => false, 'message' => 'This copy was not approved. Approve it first.' ); } }
class ZEST_Dashboard {
	private static function r( string $what, array $more = array() ) { return Confirm_World::write( $what ) ? array( 'ok' => true, 'number' => '1042' ) + $more : array( 'ok' => false, 'error' => 'The billing system did not answer.' ); }
	public static function create_core( $e, $uid ) { return self::r( 'made' ); }
	public static function create_stub_from_lead( $lead, $who, $uid, $by_id = false ) { return self::r( 'stub', array( 'customer_name' => 'Sam Example', 'assignee' => 'Jordan Example' ) ); }
	public static function person_named( $words, $uid ) { return array( 'person' => array( 'id' => 2, 'name' => 'Jordan Example', 'initials' => 'JE' ), 'ask' => '' ); }
	public static function assignable_people() { return array(); }
	public static function compute_doc_total( $l ) { return array_sum( array_map( static function ( $i ) { return $i['quantity'] * $i['unit_price']; }, $l ) ); }
	public static function compute_update_preview( $a, $uid ) {
		$was = array( array( 'description' => 'Garden lamp', 'quantity' => 1, 'unit_price' => 111 ) );
		$now = array( array( 'quantity' => 2 ) + $was[0] );
		return array( 'ok' => true, 'id' => 9, 'number' => '1042', 'preview' => array( 'line_items' => $now ), 'confirm_hash' => 'h', 'was' => array( 'lines' => $was, 'total' => 111.0 ), 'total' => 222.0 );
	}
	public static function commit_update( $a, $uid ) { return self::r( 'changed' ); }
	public static function attach_email( $n, $e, $uid ) { return self::r( 'email put' ); }
}
class ZDH_Plan {
	public static function init() {}
	public static function preview( $a, $uid ) {
		return array( 'ok' => true, 'token' => 'Tok3nTok3nTok3nTok3n', 'summary' => array( 'name' => 'Oak St', 'streets' => array( 'Oak St' ), 'missing' => array(), 'houses' => 12, 'est_min' => 24, 'city' => 'Sampletown', 'zip' => '00001', 'for' => array( 'id' => $uid, 'name' => 'Alex Example', 'is_you' => true ), 'due_text' => '', 'hours_text' => '', 'piece' => '', 'notes' => '', 'lookup' => array() ) );
	}
	public static function create( $token, $uid ) {
		return 'Tok3nTok3nTok3nTok3n' === $token && Confirm_World::write( 'route' )
			? array( 'success' => true, 'id' => 3, 'message' => 'Route #3 is planned in Doorhangers for Alex Example: 12 houses on Oak St.' )
			: array( 'success' => false, 'reason' => 'db', 'message' => 'The route could not be saved.' );
	}
}
class ZSCH_Availability {}
class ZSCH_Appointments { public static function create( $uid, $p ) { return Confirm_World::write( 'booked' ) ? array( 'success' => true, 'appointment' => array( 'id' => 1 ) ) : array( 'success' => false, 'error' => 'The start time is missing.' ); } }
class ZJOB_Jobs {
	public static function count_of( $v ) { return (int) $v; }
	public static function user_can_hand_off( $u ) { return true; }
	public static function create( $d, $u ) { return Confirm_World::write( 'handed off' ) ? 5 : 0; }
	public static function get( $id ) { return null; }
}
class ZDZ_Party { public static function selectable_people( $o = array() ) { return array( array( 'id' => 2, 'name' => 'Jordan Example', 'initials' => 'JE' ) ); } }
class ZAGR_People { public static function is_kiosk( $u ) { return false; } public static function is_staff( $u ) { return true; } public static function is_viewer( $u ) { return true; } }
class ZAGR_Paper { public static function record( $id, $uid, $in ) { return Confirm_World::write( 'paper' ) ? array( 'ok' => true, 'code' => 'done', 'message' => 'The paper signing is recorded.' ) : array( 'ok' => false, 'code' => 'not_language', 'message' => 'The agreement was not in the language of the sale.' ); } }
class ZSV_DB { public static function leads_table() { return 'wp_zsv_leads'; } public static function exclusions_table() { return 'wp_zsv_exclusions'; } public static function disposition( $c, $d = array() ) {} }
class ZSV_Settings { public static $crm = null; public static function crm() { return self::$crm; } public static function billing() { return null; } public static function stamp() { return '2026-06-15'; } public static function excluded_companies(): array { return array(); } }
class ZL_Lead_Assignment { public static function is_kiosk( $u ) { return false; } }
class ZL_Lead_Groups { public static function __callStatic( $n, $a ) { return false; } }
class ZANA_LLM_Client { const CALLER = 'analytics'; public static function is_shared_device( $u ) { return false; } }
class ZDZ_Data_Permissions { public static function can( $u, $w ) { return true; } }

/* the Email app and Knowledge: one ordinary document, sent on a press */
class ZIB_Compose { const MAX_DOCS = 5; public static function vault_ready() { return true; } }
$GLOBALS['zdz_test_filters'] = array(
	'zdz_vault_find_for_user' => function ( $prev, $words ) { return array( array( 'id' => 4, 'title' => 'Care sheet', 'score' => 3, 'is_private' => false ) ); },
	'zib_compose_plan'        => function ( $prev, $uid, $req ) { return array( 'ok' => true, 'docs' => array( array( 'id' => 4, 'title' => 'Care sheet', 'how' => 'attach', 'days' => 14, 'is_private' => false, 'why' => '' ) ) ); },
	'zib_compose_send'        => function ( $prev, $uid, $req ) { return Confirm_World::write( 'emailed' ) ? array( 'ok' => true ) : array( 'ok' => false, 'reason' => 'busy' ); },
) + (array) ( $GLOBALS['zdz_test_filters'] ?? array() );

foreach ( array( 'user-roles', 'capabilities', 'contacts' ) as $f ) {
	require_once $root . '/zorderz/inc/class-zdz-' . $f . '.php';
}
$apps = $root . '/zorderz-apps/apps/';
foreach ( array( 'markers', 'actions', 'referrals' ) as $f ) {
	require_once $apps . 'analytics/includes/class-zana-' . $f . '.php';
}
foreach ( array( 'estimate/includes/class-zest-line-edits.php', 'estimate/includes/class-zest-whole-lines.php', 'estimate/includes/class-zest-zana-bridge.php', 'doorhangers/includes/class-zdh-bridge.php', 'surveys/includes/class-zsv-survey-manager.php', 'surveys/includes/class-zsv-chat-bridge.php',
	'jobs/includes/class-zjob-chat-bridge.php', 'scheduler/includes/class-zsch-zana-bridge.php', 'agreements/includes/class-zagr-verbs.php', 'leads/includes/class-zl-zana-bridge.php', 'inbox/includes/class-zib-chat-document.php' ) as $f ) {
	require_once $apps . $f;
}

$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = function ( $caps ) {
	$caps  = array_merge( (array) $caps, ZEST_ZANA_Bridge::verbs(), ZSV_Chat_Bridge::get_capability_descriptor() );
	$caps  = ZAGR_Verbs::register( ZDH_Bridge::register( ZDZ_Contacts::register_verbs( ZANA_Referrals::register( $caps ) ) ) );
	$caps  = ZIB_Chat_Document::register( $caps );
	$sched = ZSCH_ZANA_Bridge::get_capability_descriptor();
	$caps['appointment.create'] = $sched['appointment.create'] ?? ( $sched['verbs']['appointment.create'] ?? array() );
	$caps['jobs.handoff']       = array( 'callable' => array( 'ZJOB_Chat_Bridge', 'handoff_from_chat' ), 'descriptor' => ZJOB_Chat_Bridge::get_capability_descriptor() );
	$caps['lead.create']        = array( 'provider' => 'leads', 'tier' => 'sales', 'callback' => array( 'ZL_ZANA_Bridge', 'create_lead_from_zana' ), 'side_effect' => true );
	return $caps;
};

$ask = array(
	'agreements.record_paper' => array( 'estimate_id' => 9, 'date' => '2026-06-01', 'language_ok' => 'yes' ),
	'appointment.create'      => array( 'title' => 'Measure', 'start_local' => '2026-06-16 09:00', 'end_local' => '2026-06-16 10:00' ),
	'contact.log'             => array( 'channel' => 'call', 'outcome' => 'reached', 'lead_id' => 41, 'note' => 'Wants two.' ),
	'doorhangers.plan'        => array( 'streets' => array( 'Oak St' ), 'for' => 'me' ),
	'email.send_document'     => array( 'docs' => array( 'care sheet' ), 'to' => 'alex@example.com', 'subject' => 'Your care sheet', 'body' => 'Here it is.' ),
	'estimate.attach_email'   => array( 'estimate_number' => '1042', 'email' => 'alex@example.com' ),
	'estimate.create'         => array( 'customer' => array( 'name' => 'Alex Example' ), 'line_items' => array( array( 'description' => 'Garden lamp', 'quantity' => 1, 'unit_price' => 111 ) ) ),
	'estimate.modify'         => array( 'estimate_number' => '1042', 'instruction' => 'two lamps' ),
	'estimate.send'           => array( 'estimate_number' => '1042' ),
	'estimate.stub'           => array( 'lead' => '41', 'assignee' => 'JE' ),
	'jobs.handoff'            => array( 'assignee' => 'Jordan Example', 'component' => 'doors', 'customer_name' => 'Alex Example', 'source_ref' => '1042' ),
	'lead.create'             => array( 'name' => 'Alex Example' ),
	'referrals.close'         => array( 'case' => 5 ),
	'referrals.email'         => array( 'case' => 5 ),
	'referrals.find'          => array( 'case' => 5 ),
	'referrals.vet'           => array( 'case' => 5, 'idx' => 0 ),
	'survey.exclude'          => array( 'customer' => 'Alex Example', 'reason' => 'asked us not to write' ),
);

$out    = array( 'writes' => array(), 'names' => array(), 'told' => array() );
$run    = function ( string $verb, array $args, bool $works, string $says = 'please do it, and plan the route' ) {
	$GLOBALS['wpdb']                  = new Confirm_DB();
	$GLOBALS['zdz_test_transients']   = array();
	$GLOBALS['zdz_test_options']      = array();
	$GLOBALS['zdz_test_current_user'] = 1;
	$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ) );
	$GLOBALS['zdz_test_user_names']   = array( 1 => 'Alex Example', 2 => 'Jordan Example' );
	ZANA_Referrals::$invoke = function ( $v, $a ) { return 'territories.uncovered' === $v
		? array( 'success' => true, 'cases' => array( array( 'id' => 5, 'stage' => 'stub', 'mode' => 'live', 'test' => true, 'zip' => '10001', 'place' => 'Exampleton', 'items' => array( array( 'label' => 'Boilers' ) ), 'saved' => true ) ) ) : array( 'success' => false ); };
	ZANA_Referrals::$search = function () use ( $works ) { return array( $works ? '{"candidates":[{"name":"Example Co","website":"https://example.com"}]}' : 'Sorry, I could not find', 'end_turn', 1 ); };
	Confirm_World::$works   = true;
	if ( in_array( $verb, array( 'referrals.vet', 'referrals.email' ), true ) ) {   // the steps before it
		$GLOBALS['wpdb']->insert( 'wp_zana_referrals', array( 'case_id' => 5, 'zip' => '10001', 'place' => 'Exampleton', 'work' => 'boilers', 'candidates' => '[{"name":"Example Co","website":"https://example.com"}]', 'vetted_idx' => 'referrals.email' === $verb && $works ? 0 : -1 ) );
	}
	Confirm_World::$did = array();
	$text  = ZANA_Actions::process( '[ZDZ_ACTION]' . json_encode( array( 'verb' => $verb, 'args' => $args ) ) . '[/ZDZ_ACTION]', array( 'user_id' => 1, 'session_id' => 3, 'message' => $says, 'sources' => array() ) );
	$early = Confirm_World::$did;
	Confirm_World::$works = $works;
	$r = array( 'card' => $text, 'held' => (bool) preg_match( '/\[ZDZ_CONFIRM:([a-f0-9]{32})(?:\|[a-z0-9-]+)?\]/', $text, $m ), 'early' => $early, 'said' => null, 'happened' => array(), 'twice' => null );
	if ( $r['held'] ) {
		$r['said']     = ZANA_Actions::confirm( 1, 3, $m[1] );
		$r['happened'] = Confirm_World::$did;
		$again         = ZANA_Actions::confirm( 1, 3, $m[1] );
		$r['twice']    = array( 'success' => $again['success'], 'happened' => count( Confirm_World::$did ) - count( $r['happened'] ) );
	}
	return $r;
};

$says = array( 'email.send_document' => 'Email the care sheet to alex@example.com please.' );   // read in the person's own words
foreach ( ZDZ_Capabilities::all() as $verb => $row ) {
	if ( ! $row['side_effect'] ) {
		continue;
	}
	$out['writes'][]          = $verb;
	$out['told'][ $verb ]     = ! in_array( $verb, ZANA_Actions::NOT_ASKED, true );
	$out['args'][ $verb ]     = (bool) preg_match( '/\bargs?\b/i', $row['summary'] . ' ' . ( ZANA_Actions::HOW[ $verb ] ?? '' ) );
	$out['names'][ $verb ]    = ZANA_Actions::describe( $verb, array() );
	$out['works'][ $verb ]    = isset( $ask[ $verb ] ) ? $run( $verb, $ask[ $verb ], true, $says[ $verb ] ?? 'please do it, and plan the route' ) : null;
	$out['fails'][ $verb ]    = isset( $ask[ $verb ] ) ? $run( $verb, $ask[ $verb ], false, $says[ $verb ] ?? 'please do it, and plan the route' ) : null;
}
// asked for with something missing, or by nobody: a question or a refusal, and no card
$out['asks'] = array(
	'survey, no reason'    => $run( 'survey.exclude', array( 'customer' => 'Alex Example' ), true ),
	'survey, nobody'       => $run( 'survey.exclude', array( 'reason' => 'asked' ), true ),
	'survey, unknown'      => $run( 'survey.exclude', array( 'customer' => 'Riley Example', 'reason' => 'asked' ), true ),
	'survey, two'          => $run( 'survey.exclude', array( 'customer' => 'Example', 'reason' => 'asked' ), true ),
	'hand-off, nobody'     => $run( 'jobs.handoff', array( 'component' => 'doors' ), true ),
	'hand-off, unknown'    => $run( 'jobs.handoff', array( 'assignee' => 'Riley', 'component' => 'doors' ), true ),
	'route, not asked for' => $run( 'doorhangers.plan', $ask['doorhangers.plan'], true, 'who is free on Tuesday?' ),
	'route, name made up'  => $run( 'doorhangers.plan', array( 'for' => 'Jordan Example' ) + $ask['doorhangers.plan'], true ),
	'route, no street'     => $run( 'doorhangers.plan', array( 'for' => 'me' ), true ),
);
// what a card says: all of what would happen
$long = str_repeat( 'Wipe it with a soft cloth. ', 120 ) . 'Last words.';
$out['cards'] = array(
	'a long letter'   => $run( 'email.send_document', array( 'body' => $long ) + $ask['email.send_document'], true, $says['email.send_document'] ),
	'the CRM numbers' => $run( 'jobs.handoff', array( 'parent_lead_id' => 77, 'crm_contact_id' => 78 ) + $ask['jobs.handoff'], true ),
	'for one job'     => $run( 'survey.exclude', array( 'permanent' => false ) + $ask['survey.exclude'], true ),
);
$GLOBALS['zdz_test_current_user'] = 1;
Confirm_World::$did    = array();
$out['somebody else'] = array( 'said' => ZJOB_Chat_Bridge::handoff_from_chat( array( 'user_id' => 1, 'confirmed' => true, 'assignee_user_id' => 5 ) + $ask['jobs.handoff'] ), 'happened' => Confirm_World::$did );
echo json_encode( $out );
