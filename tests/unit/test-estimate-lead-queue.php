<?php
/**
 * Leads in Estimates, with the whole Estimates app loaded: the Leads tab, the CRM's waiting leads, and the $0 estimate made for one.
 *
 *   - who gets what: a salesperson their own leads, the admin tier the CRM's queue, the shared device and an account in Privacy
 *     View nothing;
 *   - a waiting lead becomes one $0 estimate of the person picked, with the customer and the appointment, on the lead it was
 *     made from; pressed again it is refused while that estimate is open;
 *   - the save asks the CRM nothing about a new lead, and the lead learns the number afterwards;
 *   - an estimate begun from a person's own lead takes that lead only when it is for that customer;
 *   - words name a lead or a person only when one is meant for sure.
 *
 * Standalone (its own PHP process: working hooks, and requests that end). Run: php tests/unit/test-estimate-lead-queue.php
 */

require __DIR__ . '/support/estimate-site.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-postcode.php';

final class ZDZ_Core_LLM {
	public static function models() { return array(); }
	public static function ask( ...$a ) { return new WP_Error( 'off', 'off' ); }
}
final class ZDZ_Item_Engine {
	public static function version() { return 1; }
	public static function kinds() { return array( 'lamp' ); }
	public static function all() { return array( 'lamp' => self::get( 'lamp' ) ); }
	public static function get( $id ) { return 'lamp' === $id ? array( 'id' => 'lamp', 'display_name' => 'Garden lamp', 'attributes' => array( 'reference_code' => 'GL' ) ) : null; }
	public static function classify( $t ) { return null; }
	public static function match( $t, $o = array() ) { return null; }
	public static function resolve_price( $s, $c = array() ) { return array( 'amount' => null ); }
}

/** The team: everybody but the shared device and the account in Privacy View; one of them has no short code yet. */
final class ZDZ_Party {
	public static function selectable_people() {
		return array( array( 'id' => 61, 'name' => 'Alex Example', 'initials' => 'AA' ), array( 'id' => 62, 'name' => 'Jordan Example', 'initials' => 'JO' ), array( 'id' => 65, 'name' => 'Casey Example', 'initials' => 'CC' ), array( 'id' => 68, 'name' => 'Blake Example', 'initials' => '' ) );
	}
	public static function __callStatic( $m, $a ) { return null; }
}

/** The CRM: leads by id, contacts by id, and what was written to it. */
final class Queue_Crm {
	public $leads    = array();
	public $contacts = array();
	public $wrote    = array();
	public $asked    = array();
	public $down     = false;
	public function is_configured() { return true; }
	public function find_leads_page( $q, $page = 1, $n = 100, $by = 'id', $dir = 'ASC' ) {
		if ( $this->down ) { throw new RuntimeException( 'no line' ); }
		$this->asked[] = array( $q, $n, $by, $dir );
		return array_values( $this->leads );
	}
	public function read_lead( $id ) { return $this->leads[ $id ] ?? null; }
	public function rpc_outcome( $m, $p = array(), $t = 30 ) {
		$ok = static function ( $r ) { return array( 'ok' => true, 'result' => $r, 'code' => 200, 'error' => '' ); };
		$this->asked[] = array( $m, $p );
		switch ( $m ) {
			case 'getContact': return isset( $this->contacts[ $p['contactId'] ] ) ? $ok( $this->contacts[ $p['contactId'] ] ) : array( 'ok' => false, 'result' => null, 'code' => 500, 'error' => '' );
			case 'getLead': return $ok( ( $this->leads[ $p['leadId'] ] ?? array() ) + array( 'rev' => '7' ) );
			case 'findActivities': return $ok( isset( $p['query']['leadId'] ) && 92 === $p['query']['leadId'] ? array( array( 'startTime' => gmdate( 'Y-m-d 10:00:00', time() + 3 * 86400 ) ) ) : array() );
			case 'findStagesets': return $ok( array( array( 'id' => 5, 'name' => 'Installations', 'milestones' => array() ) ) );
			case 'newNote': case 'editLead': case 'newLead': $this->wrote[] = array( $m, $p ); return $ok( array( 'id' => 1 ) );
		}
		return $ok( array() );
	}
	public function __call( $m, $a ) { return array(); }
}

/** The Leads app, as Estimates asks it. */
final class ZL_Lead_Handoff {
	public static $mine = array();
	public static $made = array();
	public static function open_to( int $uid ): bool { return 61 === $uid; }
	public static function mine( int $uid ): array { return 61 === $uid ? self::$mine : array(); }
	public static function one( int $id, int $uid ): ?array { return 61 === $uid ? ( self::$mine[ $id ] ?? null ) : null; }
	public static function estimate_made( int $lead, string $crm, string $number, int $by ): void { self::$made[] = array( $lead, $crm, $number, $by ); }
}

const ALEX  = 61; // sales
const JO    = 62; // sales
const RILEY = 64; // the shared device
const CASEY = 65; // the owner
const PV    = 70; // an account in Privacy View
est_site_boot( array(
	ALEX  => array( 'zdz_sales', 'AA', 'Alex Example', 'alex@example.com' ),
	JO    => array( 'zdz_sales', 'JO', 'Jordan Example', 'jordan@example.com' ),
	RILEY => array( 'zdz_general', '', 'Riley', 'riley@example.com' ),
	CASEY => array( 'zdz_owner', 'CC', 'Casey Example', 'casey@example.com' ),
	PV    => array( 'administrator', 'PV', 'Assistant', 'assistant@example.com' ),
) );
$GLOBALS['zdz_test_user_meta'][ PV ]['zdz_privacy_view'] = '1';
update_option( 'zest_crm_lead', array( 'number_field' => 'Estimate Number', 'pipelines' => array( 'lamp' => 'Installations' ) ) );
$crm                       = new Queue_Crm();
ZEST_Nutshell::$test_client = $crm;
$crm->leads                 = array(
	92 => array( 'id' => 92, 'number' => 12, 'name' => 'Lead-12', 'description' => 'Two lamps', 'createdTime' => '2026-12-01T10:00:00+0000', 'milestone' => array( 'name' => 'New' ), 'stagesetId' => 5,
		'contacts' => array( array( 'id' => 501, 'name' => 'Sam Example' ) ) ),
	93 => array( 'id' => 93, 'number' => 13, 'description' => 'Call back', 'createdTime' => '2026-12-01', 'contacts' => array( array( 'id' => 502, 'name' => 'Robin Example' ) ) ),
	94 => array( 'id' => 94, 'number' => 14, 'description' => '', 'contacts' => array() ),
);
$crm->contacts = array(
	501 => array( 'name' => array( 'givenName' => 'Sam', 'familyName' => 'Example' ), 'email' => array( '--primary' => 'sam@example.net' ), 'phone' => array( array( 'number' => '5550102', 'numberFormatted' => '(555) 555-0102' ) ),
		'address' => array( array( 'address_1' => '00011' ), array( 'address_1' => '12 Example St, Northtown 00012', 'city' => 'Northtown' ) ) ),
	502 => array( 'name' => 'Robin Example', 'email' => 'robin@example.net' ),
);

function ask( int $who, string $action, array $fields = array() ) { as_user( $who ); return est_site_post( $action, $fields + array( 'nonce' => 'nonce-zest_nonce' ) ); }
global $wpdb;

/* ── who gets what ── */
ok( array( 'mine' => true, 'queue' => false ) === ZEST_Lead_Queue::views( ALEX ), 'a salesperson has their own leads' );
ok( array( 'mine' => false, 'queue' => true ) === ZEST_Lead_Queue::views( CASEY ), 'the owner has the queue' );
foreach ( array( RILEY, PV ) as $u ) {
	ok( array( 'mine' => false, 'queue' => false ) === ZEST_Lead_Queue::views( $u ), 'no tab for ' . $u );
	foreach ( array( 'zest_my_leads', 'zest_lead_start', 'zest_list_assigned_leads', 'zest_list_ns_leads', 'zest_lead_to_stub' ) as $a ) {
		$r = ask( $u, $a, array( 'lead' => 7, 'lead_id' => 92, 'assignee_id' => ALEX ) );
		ok( ! $r->ok && 403 === $r->status, $a . ' is closed to ' . $u );
	}
}
foreach ( array( 'zest_list_assigned_leads', 'zest_list_ns_leads', 'zest_lead_to_stub' ) as $a ) {
	$r = ask( ALEX, $a, array( 'lead_id' => 92, 'assignee_id' => ALEX ) );
	ok( ! $r->ok && 403 === $r->status, $a . ' is the admin tier\'s' );
}
ok( array() === $crm->wrote && array() === $crm->asked, 'and nothing was asked of the CRM for any of them' );

/* ── the CRM's queue ── */
$r = ask( CASEY, 'zest_list_ns_leads' );
ok( $r->ok && array( array( 'status' => 0 ), 20, 'createdTime', 'DESC' ) === $crm->asked[0], 'the newest 20 open leads' );
$l = $r->data['leads'];
ok( 3 === count( $l ) && 'Sam Example' === $l[0]['name'] && '12' === $l[0]['number'] && 'New' === $l[0]['milestone'], 'a lead as the person reads it' );
ok( '' !== $l[0]['appt_label'] && false !== strpos( $l[0]['appt_label'], '10:00' ) && '' === $l[1]['appt_label'], 'its appointment, by the clock on the wall' );
same( array( 'AA', 'JO', 'CC' ), array_column( $r->data['assignables'], 'initials' ), 'whom it can go to: people with a short code' );
$crm->asked = array();
ask( CASEY, 'zest_list_ns_leads' );
ok( ! in_array( 'findActivities', array_column( $crm->asked, 0 ), true ), 'appointments are kept for a while, also that there is none' );

/* ── one of them becomes an estimate ── */
$r = ask( CASEY, 'zest_lead_to_stub', array( 'lead_id' => 92 ) );
ok( ! $r->ok && 200 === $r->status, 'nobody picked: asked for, not taken as nobody' );
$GLOBALS['est_site']['cron'] = array();
$r = ask( CASEY, 'zest_lead_to_stub', array( 'lead_id' => 92, 'assignee_id' => JO ) );
ok( $r->ok && '' !== $r->data['estimate_num'] && 'Sam Example' === $r->data['customer_name'] && 'Jordan Example (JO)' === $r->data['assignee'], 'the answer names all three' );
$row = $wpdb->get_row( 'SELECT * FROM wp_zest_estimates ORDER BY id DESC LIMIT 1', ARRAY_A );
ok( '92' === $row['crm_lead_id'] && '501' === $row['crm_contact_id'], 'it is on the lead it was made from' );
ok( 'JO' === $row['salesperson'] && (string) CASEY === (string) $row['created_by'], 'it is Jordan\'s, made by Casey' );
ok( 'sam@example.net' === $row['customer_email'] && '(555) 555-0102' === $row['customer_phone'], 'the customer\'s contact details' );
ok( '12 Example St' === $row['customer_street'] && 'Northtown' === $row['customer_city'] && '00012' === $row['customer_zip'], 'the most complete address, each part in its place' );
$items = json_decode( $row['items_json'], true );
ok( 1 === count( $items ) && 0 == $items[0]['unit_price'] && 'Garden lamp' === $items[0]['sub_description'], 'one line without a price, about what the lead\'s pipeline sells' ); // phpcs:ignore Universal.Operators.StrictComparisons -- 0 or 0.0
ok( false !== strpos( $row['notes'], 'Appointment: ' ) && 0 === strpos( $row['reference'], '00012' ), 'the appointment and the reference' );
ok( array( 'zest_lead_told' ) === array_values( array_intersect( $GLOBALS['est_site']['cron'], array( 'zest_lead_told', 'zest_desk_lead_tick' ) ) ) && array() === $crm->wrote, 'the CRM is told later, and no second lead is asked for' );
ZEST_Lead_Queue::tell( (int) $row['id'], 1 );
ok( array( 'newNote', 'editLead' ) === array_column( $crm->wrote, 0 ) && false !== strpos( $crm->wrote[0][1]['note'], '#' . $row['billing_doc_num'] ) && $row['billing_doc_num'] === $crm->wrote[1][1]['lead']['customFields']['Estimate Number'], 'a note and the number' );
ok( array( 0, '92', $row['billing_doc_num'], CASEY ) === end( ZL_Lead_Handoff::$made ), 'the Leads app hears of it' );
$r = ask( CASEY, 'zest_lead_to_stub', array( 'lead_id' => 92, 'assignee_id' => ALEX ) );
ok( ! $r->ok && false !== strpos( $r->data['message'], '#' . $row['billing_doc_num'] ), 'a second one is refused while the first is open' );
ok( array( 'est_num' => $row['billing_doc_num'], 'status' => 'created' ) === ask( CASEY, 'zest_list_ns_leads' )->data['leads'][0]['linked'], 'the queue says it has one' );
$wpdb->update( 'wp_zest_estimates', array( 'status' => 'declined' ), array( 'id' => $row['id'] ) );
ok( ask( CASEY, 'zest_lead_to_stub', array( 'lead_id' => 92, 'assignee_id' => ALEX ) )->ok, 'a declined one is no hindrance' );
$r = ask( CASEY, 'zest_lead_to_stub', array( 'lead_id' => 94, 'assignee_id' => ALEX ) );
ok( ! $r->ok && 'no_contact' === ( $r->data['code'] ?? 'no_contact' ) && false !== strpos( $r->data['message'], 'no customer' ), 'a lead of nobody is said, not guessed from its title' );
$wpdb->held[] = 'zest_lead_stub_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|wp_|93' );
ok( ! ask( CASEY, 'zest_lead_to_stub', array( 'lead_id' => 93, 'assignee_id' => ALEX ) )->ok, 'two presses at once make one' );
$wpdb->held = array();
$crm->down  = true;
ok( ! ask( CASEY, 'zest_list_ns_leads' )->ok, 'a CRM that does not answer is said, never "no leads"' );
$crm->down  = false;

/* ── a person's own lead ── */
ZL_Lead_Handoff::$mine = array( 7 => array( 'id' => 7, 'first_name' => 'Emery', 'last_name' => 'Example', 'organization' => '', 'email' => 'emery@example.net', 'phone' => '555-0103', 'city' => 'Northtown', 'nutshell_lead_id' => '95', 'nutshell_contact_id' => '503', 'freshbooks_client_id' => '4001' ) );
ok( 1 === count( ask( ALEX, 'zest_my_leads' )->data['leads'] ) && ! ask( JO, 'zest_my_leads' )->ok, 'a person\'s own leads, where Leads is open to them' );
ok( 403 === ask( ALEX, 'zest_lead_start', array( 'lead' => 8 ) )->status, 'not somebody else\'s' );
$r = ask( ALEX, 'zest_lead_start', array( 'lead' => 7 ) );
ok( 'Emery Example, emery@example.net, 555-0103, Northtown' === $r->data['text'], 'the customer, as the box reads one' );
$read = apply_filters( 'zest_parse_result', array( 'ok' => true, 'estimate' => array( 'customer' => array( 'name' => 'emery  example' ) ) ) );
ok( '4001' === ( $read['estimate']['billing_cust_id'] ?? '' ), 'the customer the billing system has already' );
$read = apply_filters( 'zest_parse_result', array( 'ok' => true, 'estimate' => array( 'customer' => array( 'name' => 'Devin Example' ) ) ) );
ok( ! isset( $read['estimate']['billing_cust_id'] ), 'not for another customer' );
$line = array( array( 'description' => 'Garden lamp', 'quantity' => 1, 'unit_price' => 20 ) );
$make = static function ( string $name, string $email ) use ( $line, $wpdb ): array {
	$res = ZEST_Dashboard::create_core( array( 'customer' => array( 'name' => $name, 'email' => $email ), 'customer_name' => $name, 'customer_email' => $email, 'line_items' => $line ), ALEX );
	return $wpdb->get_row( 'SELECT * FROM wp_zest_estimates WHERE id = ' . (int) $res['row_id'], ARRAY_A );
};
ok( '' === $make( 'Devin Example', 'devin@example.net' )['crm_lead_id'], 'an estimate for somebody else does not take the lead' );
$row = $make( 'Emery Example', 'emery@example.net' );
ok( '95' === $row['crm_lead_id'] && array( 7, '95', $row['billing_doc_num'], ALEX ) === end( ZL_Lead_Handoff::$made ), 'the one for that customer does' );
ok( '' === $make( 'Emery Example', 'emery@example.net' )['crm_lead_id'], 'once' );

/* ── words ── */
as_user( CASEY );
ok( '92' === ZEST_Lead_Stub::find( '#12' )['id'] && '93' === ZEST_Lead_Stub::find( 'robin' )['id'] && '93' === ZEST_Lead_Stub::find( 'Robyn Example' )['id'], 'a number, a first name, a slip of the finger' );
ok( '93' === ZEST_Lead_Stub::find( 'the newest' )['id'], 'the newest one without an estimate' );
foreach ( array( 'Taylor', '#99', '' ) as $w ) {
	$a = ZEST_Lead_Stub::find( $w );
	ok( ! $a['ok'] && '' !== $a['error'], 'asked back for "' . $w . '"' );
}
$p = ZEST_ZANA_Bridge::preview_stub( array( 'lead' => 'sam', 'assignee' => 'me' ) );
ok( ! $p['ok'] && 'has_one' === $p['code'] && false !== strpos( $p['message'], 'which is still open' ), 'a lead that has an open estimate is said before anybody says yes' );
ok( 'which_person' === ( ZEST_ZANA_Bridge::preview_stub( array( 'lead' => 'robin' ) )['code'] ?? '' ), 'no person named: asked for, not taken as nobody' );
$p = ZEST_ZANA_Bridge::preview_stub( array( 'lead' => 'robin', 'assignee' => 'me' ) );
ok( array( 'Lead #13', 'Call back' ) === $p['lines'], 'and what else there is to know the lead by' );
ok( $p['ok'] && '93' === $p['args']['lead_id'] && CASEY === $p['args']['assignee_id'] && false !== strpos( $p['words'], 'Robin Example' ), 'the chat shows the lead and the person it found' );
ok( ! ZEST_ZANA_Bridge::preview_stub( array( 'lead' => 'robin', 'assignee' => 'Taylor' ) )['ok'], 'and asks who, when nobody is meant for sure' );
$r = ZEST_ZANA_Bridge::stub_from_lead( $p['args'] + array( 'confirmed' => true ) );
ok( ! empty( $r['success'] ) && false !== strpos( $r['message'], 'Robin Example' ), 'the yes makes what was shown' );
as_user( ALEX );
ok( ! ZEST_ZANA_Bridge::preview_stub( array( 'lead' => 'robin', 'assignee' => 'me' ) )['ok'] && empty( ZEST_ZANA_Bridge::stub_from_lead( array( 'lead_id' => '93', 'assignee_id' => ALEX ) )['success'] ), 'the admin tier only' );


/* ── an address put right ── */
$at = static function ( array $c ): array { $c = ZEST_Lead_Stub::right_address( $c ); return array( $c['street'], $c['city'], $c['zip'], $c['phone'] ); };
same( array( '12 Oak Ct', 'Northtown', '00012', '' ), $at( array( 'street' => '12 Oak Ct 00012', 'city' => 'Northtown', 'state' => 'CT' ) ), 'a street that ends like the state keeps its end' );
same( array( '12 Oak Ct', 'Northtown', '00012', '' ), $at( array( 'street' => '12 Oak Ct, Northtown, CT 00012', 'city' => 'Northtown', 'state' => 'CT', 'zip' => '00012' ) ), 'the town and its state go from the street' );
same( array( '12 Oak Ct 00013', 'Northtown', '00012', '555-555-0102' ), $at( array( 'street' => '12 Oak Ct 00013 555-555-0102', 'city' => 'Northtown', 'zip' => '00012' ) ), 'another code than the contact\'s own is left; a phone number moves' );
same( array( '', 'Northtown', '', '' ), $at( array( 'street' => '4711', 'city' => 'Northtown' ) ), 'a number alone is no street' );

est_site_done( 'leads in Estimates' );
