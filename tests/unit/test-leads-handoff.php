<?php
/**
 * Leads: what Estimates and the chat are told and may do, on a real SQL database.
 *
 *   lists          a person's own leads, and everybody's by salesperson: only real work, contact details held to the viewer's
 *                  rights, never an address that asked for no email;
 *   an estimate    made for a lead is a line on its trail, and the lead says so;
 *   assigning      from the chat: administrators and operators only, for leads that exist, to one person who is named for sure;
 *                  what was shown is what the yes does, and it leaves the same trail as in the app;
 *   a new lead     from the chat: a name is needed, an open one the customer has there is shown first, it goes in the CRM once, and
 *                  an unclear answer is said as that;
 *   nobody else    the shared device and an account in Privacy View get and do nothing.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-handoff.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';

class ZDZ_Privacy_View { public static function is_on( $uid ) { return 30 === (int) $uid; } }
class ZL_Privacy_View { public static function on( $uid ) { return false; } }
/** Estimates' way into the CRM: what it was asked, and what it answers. */
class ZEST_Crm_Lead {
	public static $ready = true;
	public static $state = 'made';
	public static $asked  = array();
	public static $looked = array();
	public static $open   = array();
	public static function ready(): bool { return self::$ready; }
	public static function open_for( string $email, string $name ): ?array { self::$looked[] = array( $email, $name ); return self::$open; }
	public static function contact( array $c ): string { self::$asked[] = array( 'contact', $c ); return '700'; }
	public static function make( array $l ): array { self::$asked[] = array( 'make', $l ); return array( 'state' => self::$state, 'lead_id' => 'made' === self::$state ? '900' : '' ); }
	public static function note( string $id, string $t ): bool { self::$asked[] = array( 'note', $id, $t ); return true; }
}

leads_harness_load( array(
	'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php', 'class-zl-nutshell-writeback.php',
	'class-zl-lead-groups.php', 'class-zl-lead-email.php', 'class-zl-no-email.php', 'class-zl-dashboard-tile.php', 'class-zl-lead-handoff.php', 'class-zl-zana-bridge.php',
) );
global $wpdb;
$boss  = leads_person( 1, 'Alex Boss', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
$sam   = leads_person( 2, 'Sam Seller', 'zdz_sales', array( 'zl_salesperson_code' => 'SS' ) );
$jo    = leads_person( 3, 'Jordan Seller', 'zdz_sales', array( 'zl_salesperson_code' => 'JS' ) );
$ops   = leads_person( 4, 'Robin Office', 'zdz_operator' );
$kiosk = leads_person( 9, 'Shop', 'zdz_general' );
$pv    = leads_person( 30, 'Assistant', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
$me    = static function ( int $uid ): void { $GLOBALS['zdz_test_current_user'] = $uid; };

list( $b, $l ) = leads_search( array( 'filed_at' => '2026-03-02 16:00:00', 'filed_by' => 1, 'owner_user_id' => $sam ), array(
	array( 'assigned_user_id' => $sam, 'assigned_at' => '2026-03-02 16:00:00', 'first_name' => 'Avery', 'last_name' => 'One' ),
	array( 'assigned_user_id' => $sam, 'assigned_at' => '2026-03-02 16:00:00', 'first_name' => 'Blake', 'last_name' => 'Two', 'contact_status' => 'contacted' ),
	array( 'assigned_user_id' => $jo, 'assigned_at' => '2026-03-02 16:00:00', 'first_name' => 'Casey', 'last_name' => 'Three', 'nutshell_lead_id' => '77' ),
	array( 'assigned_user_id' => $sam, 'contact_status' => 'dropped' ),
) );
leads_search( array( 'pv_test' => 30 ), array( array( 'assigned_user_id' => $sam ) ) );
$wpdb->insert( 'wp_zl_no_email', array( 'addr' => strtolower( leads_row( 'zl_leads', $l[1] )['email'] ), 'added_at' => '2026-03-01 00:00:00', 'added_by' => 1 ) );

/* ── lists ── */
$me( $sam );
$mine = ZL_Lead_Handoff::mine( $sam );
same( array( $l[0], $l[1] ), array_map( 'intval', array_column( $mine, 'id' ) ), 'what is still to do first; nothing dropped, no test' );
ok( '' !== $mine[0]['email'] && '' === $mine[1]['email'], 'no address of somebody who asked for no email' );
ok( null === ZL_Lead_Handoff::one( $l[2], $sam ) && null !== ZL_Lead_Handoff::one( $l[0], $sam ), 'one of their own, never a colleague\'s' );
same( array(), ZL_Lead_Handoff::mine( $kiosk ), 'the shared device has none' );
same( array(), ZL_Lead_Handoff::mine( $pv ), 'an account in Privacy View has none' );
$me( $boss );
$all = ZL_ZANA_Bridge::assigned_leads_grouped( $boss );
same( array( array( 'Jordan Seller', 1, 1 ), array( 'Sam Seller', 1, 2 ) ), array_map( static function ( $g ) { return array( $g['salesperson'], $g['pending'], count( $g['leads'] ) ); }, $all ), 'by the salesperson\'s name, with what is still to do' );
same( array(), ZL_ZANA_Bridge::assigned_leads_grouped( $pv ), 'not for Privacy View' );
update_option( 'zl_permissions', '' );
ZL_Permissions::save_config( array( 'zdz_sales' => array() ) + ZL_Permissions::get_config() );

/* ── an estimate was made ── */
ZL_Lead_Handoff::estimate_made( $l[0], '', '1001', $sam );
ZL_Lead_Handoff::estimate_made( 0, '77', '1002', $boss );
ZL_Lead_Handoff::estimate_made( 0, '78', '1003', $boss );
same( array( 'estimate', 'skip' ), array( leads_events( $l[0] )[0]['kind'], leads_events( $l[0] )[0]['ns_state'] ), 'a line on the trail, not for the CRM: Estimates tells it' );
same( 'Estimate #1002 made by Alex Boss', leads_events( $l[2] )[0]['detail'], 'found by its number in the CRM' );
same( array( '1001', '' ), array_column( ZL_Lead_Handoff::mine( $sam ), 'estimate' ), 'the lead says it has one' );
same( 'pending', leads_row( 'zl_leads', $l[0] )['contact_status'], 'that is no contact with the customer' );

/* ── assigning from the chat ── */
$find = ZL_ZANA_Bridge::find_leads_for_zana( array( 'city' => 'Springfield' ) );
ok( false !== strpos( $find['message'], 'Lead ' . $l[0] . ': Avery One, Springfield' ), 'a list gives each lead its number', $find['message'] );
$ask = static function ( int $uid, array $a ) use ( $me ): array { $me( $uid ); return ZL_ZANA_Bridge::preview_assign( $a ); };
foreach ( array( $sam, $kiosk, $pv ) as $u ) {
	ok( empty( $ask( $u, array( 'leads' => array( $l[0] ), 'assignee' => 'Jordan Seller' ) )['ok'] ), 'may not: ' . $u );
	ok( empty( ZL_ZANA_Bridge::assign_leads_from_zana( array( 'leads' => array( $l[0] ), 'assignee' => 'Jordan Seller', 'confirmed' => true ) )['success'] ), 'nor with a yes: ' . $u );
}
$p = $ask( $ops, array( 'leads' => array( $l[0], 'Lead ' . $l[2], $l[3], 99999 ), 'assignee' => 'jordan' ) );
ok( $p['ok'] && array( $l[0], $l[2] ) === $p['args']['leads'] && $jo === $p['args']['assignee_id'], 'only leads that are work, and the person', $p );
ok( 'assign 2 leads to Jordan Seller' === $p['what'] && false !== strpos( $p['lines'][0], 'Avery One, Springfield (now with Sam Seller)' ), 'shown by name, with who has them now', $p );
same( $sam, (int) leads_row( 'zl_leads', $l[0] )['assigned_user_id'], 'and nothing has happened yet' );
foreach ( array( array( 'leads' => array( $l[0] ), 'assignee' => 'seller' ), array( 'leads' => array( $l[0] ), 'assignee' => 'Taylor' ), array( 'leads' => array( $l[0] ), 'assignee' => '' ), array( 'leads' => array(), 'assignee' => 'Jordan Seller' ), array( 'leads' => array( 99999 ), 'assignee' => 'Jordan Seller' ), array( 'leads' => array( $l[0] ), 'assignee' => 'Shop' ) ) as $a ) {
	$r = $ask( $ops, $a );
	ok( empty( $r['ok'] ) && '' !== $r['message'], 'asked back: ' . json_encode( $a ) );
}
same( $jo, $ask( $boss, array( 'leads' => array( $l[0] ), 'assignee' => 'js' ) )['args']['assignee_id'], 'a salesperson\'s code' );
$me( $ops );
ok( empty( ZL_ZANA_Bridge::assign_leads_from_zana( $p['args'] )['success'] ), 'no yes, no change' );
$r = ZL_ZANA_Bridge::assign_leads_from_zana( $p['args'] + array( 'confirmed' => true ) );
ok( $r['success'] && 2 === $r['count'] && $jo === (int) leads_row( 'zl_leads', $l[0] )['assigned_user_id'], 'the yes does what was shown', $r );
$last = leads_events( $l[0] );
same( array( 'reassigned', $ops ), array( end( $last )['kind'], (int) end( $last )['actor_id'] ), 'the trail says who did it' );

/* ── a new lead from the chat ── */
$me( $sam );
$p = ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example', 'email' => 'no address', 'phone' => '555-0104' ), 'items' => array( array( 'description' => 'Two lamps', 'quantity' => 2, 'dimensions' => '12x24' ), array( 'description' => '' ) ), 'notes' => 'Call after five' ) );
ok( $p['ok'] && 'Emery' === $p['args']['customer']['first_name'] && '' === $p['args']['customer']['email'] && 1 === count( $p['args']['items'] ), 'read and cleaned', $p );
same( array(), ZEST_Crm_Lead::$asked, 'nothing was written in the CRM' );
same( array( array( '', 'Emery Example' ) ), ZEST_Crm_Lead::$looked, 'it was asked whether there is one' );
$q = ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example' ), 'items' => array( array( 'description' => 'Lamp', 'sub_description' => 'brass', 'quantity' => 2, 'unit_price' => 120, 'notes' => 'hall' ) ), 'salesperson' => 'Sam Example', 'estimate_number' => '#1042' ) );
ok( ! empty( $q['ok'] ) && false !== strpos( implode( "\n", $q['lines'] ), '2 x Lamp, brass, hall at' ) && false !== strpos( implode( "\n", $q['lines'] ), '120.00' ) && in_array( 'Salesperson: Sam Example', $q['lines'], true ) && in_array( 'For estimate #1042', $q['lines'], true ), 'its card says the prices, whose it is, and which estimate, when those would be written', $q );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-chat-lines.php';
$q = ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example', 'organization' => 'Example Co', 'city' => 'Springfield', 'state' => 'NY', 'zip' => '10001' ), 'items' => array( array( 'name' => 'Lamp', 'qty' => '2 1/2', 'price' => '$1,250.00' ), array( 'description' => 'Shelf' ), 'Delivery' ) ) );
same( array( array( 'Lamp', 2.5, 1250.0 ), array( 'Shelf', 1, 0.0 ), array( 'Delivery', 1, 0.0 ) ), array_map( static function ( $i ) { return array( $i['description'], $i['quantity'], $i['unit_price'] ); }, $q['args']['items'] ?? array() ), 'numbers as text, and lines without a price, which a lead needs none of' );
ok( false !== strpos( implode( "\n", $q['lines'] ), 'Example Co, Springfield, NY 10001' ) && false !== strpos( implode( "\n", $q['lines'] ), '2.5 x Lamp at' ), 'its card says all that is written, the company and the postal code too', $q );
$q = ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example' ), 'items' => array( array( 'description' => 'Lamp', 'quantity' => 'a few' ) ) ) );
ok( empty( $q['ok'] ) && false !== strpos( $q['message'], 'can\'t read the quantity on Lamp' ), 'a quantity nobody can read is asked about', $q );
ZEST_Crm_Lead::$looked = array( array( '', 'Emery Example' ) );
ok( empty( ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'phone' => '555-0104' ) ) )['ok'] ), 'a lead of nobody is asked about' );
$r = ZL_ZANA_Bridge::create_lead_from_zana( $p['args'] + array( 'confirmed' => true ) );
same( array( 'contact', 'make', 'note' ), array_column( ZEST_Crm_Lead::$asked, 0 ), 'the contact, the lead, the notes' );
ok( $r['success'] && 'Sam Seller' === ZEST_Crm_Lead::$asked[1][1]['salesperson'] && 'Two lamps' === ZEST_Crm_Lead::$asked[1][1]['items'][0]['description'] && 1 === count( ZEST_Crm_Lead::$asked[1][1]['items'] ), 'whose it is, and only what is to be made', $r );
ZEST_Crm_Lead::$state = 'unclear';
$r = ZL_ZANA_Bridge::create_lead_from_zana( $p['args'] + array( 'confirmed' => true ) );
ok( ! $r['success'] && false !== strpos( $r['message'], 'may be there already' ), 'an answer that was lost is said as that', $r );
ZEST_Crm_Lead::$state = 'made';
ZEST_Crm_Lead::$asked = array();
ZEST_Crm_Lead::$open  = array( 812 => array( 'words' => 'Lamp for Emery', 'made' => gmmktime( 12, 0, 0, 5, 3, 2026 ), 'how' => 'name' ) );
$r = ZL_ZANA_Bridge::create_lead_from_zana( $p['args'] + array( 'confirmed' => true ) );
ok( ! $r['success'] && false !== strpos( $r['message'], 'not shown' ) && array() === ZEST_Crm_Lead::$asked, 'one that came after the card: nothing is added', $r );
$p2 = ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example' ) ) );
ok( $p2['ok'] && array( '812' ) === $p2['args']['known'] && false !== strpos( $p2['lines'][0], '"Lamp for Emery" (number 812, ' ), 'an open lead is the first thing on the card', $p2 );
$r = ZL_ZANA_Bridge::create_lead_from_zana( $p2['args'] + array( 'confirmed' => true ) );
ok( $r['success'], 'a yes to that card adds another one', $r );
ZEST_Crm_Lead::$open  = null;
ZEST_Crm_Lead::$asked = array();
$p2 = ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example' ) ) );
ok( $p2['ok'] && false !== strpos( $p2['lines'][0], 'did not say' ), 'the CRM did not answer: the card says so', $p2 );
$r = ZL_ZANA_Bridge::create_lead_from_zana( $p2['args'] + array( 'confirmed' => true ) );
ok( ! $r['success'] && array() === ZEST_Crm_Lead::$asked, 'and still not at the yes: nothing is added', $r );
ZEST_Crm_Lead::$open  = array();
ok( ZL_ZANA_Bridge::create_lead_from_zana( $p2['args'] + array( 'confirmed' => true ) )['success'], 'it answers again, and there is none' );
ZEST_Crm_Lead::$ready = false;
ok( empty( ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example' ) ) )['ok'] ), 'no CRM: said before anything is asked' );
ZEST_Crm_Lead::$ready = true;
$me( $kiosk );
ok( empty( ZL_ZANA_Bridge::preview_create( array( 'customer' => array( 'name' => 'Emery Example' ) ) )['ok'] ), 'not on the shared device' );

leads_harness_done( 'leads for Estimates and the chat' );
