<?php
/**
 * Leads: a search that asks the site's own copy of the billing system first, from its first request to its end, with the
 * app's own generator. Only the network is made up: a billing system and a CRM that count every live look-up, and the copy's
 * answer.
 *
 *   used       only the copy's customers are looked up; one billed in another town stays; those it cannot judge are checked by
 *              billing address; a customer turned away by the cooldown or the spend range is never looked up at all;
 *   nobody     the search ends at once: the billing system is not read, the person may run another, and it says why;
 *   not used   every customer is checked, and it says why;
 *   the end    a search that found nobody says where the customers went, and the numbers add up.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-copy-first.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';

class ZDZ_Party {
	public static function selectable_people( $args = array() ) { return array(); }
}

/** The connections: set up, but no Ai. */
class ZL_Admin {
	public static function get_shared_option( $a, $b = '', $d = '' ) { return 'made-up'; }
	public static function decrypt_shared( $a, $b = '' ) { return false === strpos( $a . $b, 'poe' ) ? 'made-up' : ''; }
}

/** The billing system: six customers, one paid invoice each. */
class ZL_FreshBooks {
	/** customer => name, billing town, postal code, spent, the invoice's last change */
	const PEOPLE = array(
		80101 => array( 'Alex Sample', 'Northtown', '12345', 3000, '2025-06-01 08:00:00' ),
		80102 => array( 'Jordan Sample', 'Springfield', '12301', 2500, '2025-06-01 08:00:00' ),      // a job in Northtown, billed to Springfield
		80103 => array( 'Sam Sample', 'West Northtown', '12390', 3000, '2025-06-01 08:00:00' ),      // a longer name that ends with it
		80104 => array( 'Riley Sample', 'Sampletown', '12325', 500, '2025-06-01 08:00:00' ),
		80105 => array( 'Casey Sample', 'Northtown', '12346', 9000, '2025-06-01 08:00:00' ),
		80106 => array( 'Blake Sample', '', '', 4000, '2025-06-01 08:00:00' ),
	);
	public static $pages    = 0;
	public static $looked   = array();
	public static $changed  = array();   // customer => another time their invoice was last changed
	public static $breaks   = array();   // a customer whose record cannot be read
	public function __construct( ...$a ) {}
	public function set_access_token( $t ) {}
	public function get_paid_invoices_page( $days, $page = 1, $per_page = 100, $skip = false ) {
		self::$pages++;
		$out = array();
		foreach ( self::PEOPLE as $id => $p ) {
			$out[] = array( 'invoiceid' => $id - 79100, 'customerid' => $id, 'create_date' => '2025-06-01', 'updated' => self::$changed[ $id ] ?? $p[4], 'amount' => array( 'amount' => $p[3] . '.00' ),
				'lines' => array( array( 'name' => 80104 === $id ? 'Gadget' : 'Widget', 'description' => '', 'qty' => 1, 'amount' => array( 'amount' => $p[3] . '.00' ) ) ) );
		}
		return array( 'invoices' => $out, 'total_pages' => 1, 'total' => count( $out ) );
	}
	public function get_client( $id ) {
		self::$looked[] = (int) $id;
		if ( in_array( (int) $id, self::$breaks, true ) ) {
			throw new RuntimeException( 'made-up failure' );
		}
		$p = self::PEOPLE[ (int) $id ];
		return array( 'fname' => explode( ' ', $p[0] )[0], 'lname' => explode( ' ', $p[0] )[1], 'email' => 'c' . $id . '@example.com', 'mob_phone' => '555-0100', 'p_city' => $p[1], 'p_province' => $p[1] ? 'xx' : '', 'p_code' => $p[2] );
	}
}

/** The CRM: knows nobody, and counts who was asked for. */
class ZL_Nutshell {
	public static $asked = array();
	public function __construct( ...$a ) {}
	public function bulk_search_contacts( $emails, $cap = 8, $cb = null ) {
		$out = array();
		foreach ( $emails as $e ) {
			self::$asked[]            = $e;
			$out[ strtolower( $e ) ] = array( 'contact_id' => null, 'raw' => null );
		}
		return $out;
	}
	public function search_by_email( $e ) { self::$asked[] = $e; return array(); }
	public function search_contacts( $s, $n = 5 ) { return array(); }
	public function get_contact( $id ) { return null; }
}

leads_harness_load( array(
	'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php', 'class-zl-nutshell-writeback.php',
	'class-zl-lead-groups.php', 'class-zl-lead-calls.php', 'class-zl-lead-recovery.php', 'class-zl-progress.php', 'class-zl-rejection-ledger.php', 'class-zl-copy-shortlist.php', 'class-zl-lead-generator.php', 'class-zl-dashboard.php',
) );
global $wpdb;
$D = new ZL_Dashboard();
ZL_Lead_Groups::$kicker = function () {};
leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );

/** The copy's answer: these customers match "Northtown". */
$used = function ( array $ids, array $more = array() ) {
	return $more + array( 'success' => true, 'used' => true, 'customer_ids' => $ids, 'matched' => count( $ids ), 'all_years' => 0, 'unplaced_ids' => array(), 'unplaced_town_ids' => array(), 'unplaced_zip_ids' => array(),
		'recent' => array(), 'recent_cut' => '2026-06-13 14:30:00', 'recent_capped' => false, 'places' => array( 'Northtown' ), 'places_unread' => array(), 'places_unknown' => array(), 'read_as' => array(),
		'left_out' => array(), 'steps' => array( 'Northtown' => 1 ), 'source_line' => 'Complete up to 2:30 pm.' );
};
$not_used = array( 'success' => true, 'used' => false, 'reason' => 'viewer' );

/** One search for everybody, followed to its end: who was looked up, what it found, what it said on the way and at the end. */
$search = function ( array $filters, $copy ) use ( $D ) {
	global $wpdb;
	ZL_FreshBooks::$pages  = 0;
	ZL_FreshBooks::$looked = array();
	ZL_Nutshell::$asked    = array();
	$asked                 = array();
	ZL_Copy_Shortlist::$invoker = null === $copy ? null : function ( $verb, $args ) use ( $copy, &$asked ) {
		$asked[] = $args;
		return $copy;
	};
	$GLOBALS['leads_requests'] = array();
	$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
	$said = array();
	$note = function ( $bid ) use ( &$said ) {
		$p = get_transient( 'zl_batch_progress_' . $bid );
		if ( is_array( $p ) && end( $said ) !== $p['message'] ) {
			$said[] = $p['message'];
		}
	};
	leads_call( array( $D, 'ajax_start_background' ), 1, $filters + array( 'is_test' => '0', 'salesperson' => '', 'lookback_days' => '730', 'product_filter' => '', 'city_zip_filter' => '', 'spend_min' => '0', 'spend_max' => '0' ) );   // (its first answer is printed: the search runs on after it)
	$bid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_zl_batches' );
	$note( $bid );
	$hops = 0;
	while ( ( $q = array_shift( $GLOBALS['leads_requests'] ) ) && $hops++ < 20 ) {
		$b = $q[1]['body'];
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		leads_call( array( $D, 'ajax_' . substr( $b['action'], 3 ) ), 0, array( 'batch_id' => (string) $b['batch_id'], 'relay_token' => $b['relay_token'] ) );
		$note( $bid );
	}
	$row  = leads_row( 'zl_batches', $bid );
	$prog = get_transient( 'zl_batch_progress_' . $bid );
	sort( ZL_FreshBooks::$looked );
	return array(
		'pages'  => ZL_FreshBooks::$pages,
		'looked' => array_values( array_unique( ZL_FreshBooks::$looked ) ),
		'crm'    => array_map( function ( $e ) { return (int) substr( $e, 1, 5 ); }, ZL_Nutshell::$asked ),
		'leads'  => array_map( 'intval', $wpdb->get_col( "SELECT freshbooks_client_id FROM wp_zl_leads WHERE batch_id = {$bid} ORDER BY freshbooks_client_id" ) ),
		'status' => $row['status'], 'pct' => $prog['pct'], 'last' => $prog['message'], 'kept' => (string) $row['error_message'], 'said' => implode( "\n", $said ),
		'locked' => false !== get_transient( 'zl_batch_lock_1' ), 'asked' => $asked, 'hops' => $hops, 'left' => get_transient( 'zl_batch_' . $bid . '_options' ),
	);
};
$all = array_keys( ZL_FreshBooks::PEOPLE );

/* ── not used: every customer, as without a copy ── */
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $not_used );
same( array( $all, $all ), array( $r['looked'], $r['crm'] ), 'the copy not used: every customer is looked up, in the billing system and the CRM' );
same( array( 80101, 80103, 80105 ), $r['leads'], 'and the billing town decides, by the words anywhere in it' );
same( array( array( 'places' => array( 'Northtown' ), 'spend_min' => 0.0, 'spend_max' => 0.0, 'date_min' => gmdate( 'Y-m-d', strtotime( '-730 days' ) ) ) ), $r['asked'], 'the copy was asked once, with the search\'s own filters' );

/* ── used: only the copy's customers ── */
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array( 80101, 80102, 80105 ), array( 'all_years' => 5 ) ) );
same( array( 1, array( 80101, 80102, 80105 ), array( 80101, 80102, 80105 ) ), array( $r['pages'], $r['looked'], $r['crm'] ), 'only the copy\'s three customers are looked up' );
same( array( 'complete', array( 80101, 80102, 80105 ), false ), array( $r['status'], $r['leads'], $r['locked'] ), 'a job in Northtown billed to Springfield is kept; West Northtown was never looked up' );

/* ── nobody: it ends at once ── */
$r = $search( array( 'city_zip_filter' => 'Nortown', 'lookback_days' => '90' ), $used( array(), array( 'all_years' => 4, 'places_unknown' => array( 'Nortown' ), 'steps' => array( 'Nortown' => 0 ) ) ) );
same( array( 0, array(), array(), 0 ), array( $r['pages'], $r['looked'], $r['crm'], $r['hops'] ), 'the copy has nobody: nothing is read or looked up' );
same( array( 'no_matches', 100, false, false ), array( $r['status'], $r['pct'], $r['locked'], $r['left'] ), 'it is a finished search that found nobody; the person may run another, and its working data is gone' );
same( 'The site\'s copy of the billing system has no customer with paid invoices for: location "Nortown", last 90 days. Over all years there are 4: try a longer lookback. No paid jobs in the copy for: Nortown. Complete up to 2:30 pm. An invoice entered or paid after that is not in it yet. Nothing was looked up in the billing system or the CRM.', $r['last'], 'it says so in full' );
same( $r['last'], $r['kept'], 'to a screen opened later as well' );
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array(), array( 'unplaced_ids' => array( 80104, 80105 ), 'unplaced_town_ids' => array( 80104, 80105 ) ) ) );
same( array( array( 80104, 80105 ), array( 80105 ) ), array( $r['looked'], $r['leads'] ), 'nobody matched, but two could not be judged: they are looked up, and the billing address decides' );

/* ── customers the copy cannot judge, or holds in an older state ── */
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array( 80101 ), array( 'unplaced_ids' => array( 80104 ), 'unplaced_town_ids' => array( 80104 ) ) ) );
same( array( array( 80101, 80104 ), array( 80101 ) ), array( $r['looked'], $r['leads'] ), 'one whose invoice names no town is checked by billing address (Sampletown: not kept)' );
ZL_FreshBooks::$changed = array( 80103 => '2026-06-15 09:00:00', 80105 => '2026-06-15 09:00:00', 80106 => '2026-06-14 10:00:00' );
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array( 80101 ), array( 'recent' => array( '1006' => '2026-06-14 10:00:00' ) ) ) );
same( array( array( 80101, 80103, 80105 ), array( 80101, 80105 ) ), array( $r['looked'], $r['leads'] ), 'invoices newer than the copy are checked, by the town\'s whole name (West Northtown: not kept); one the copy holds as it is, not' );
$r = $search( array( 'spend_min' => '2000' ), $used( array( 80101 ), array( 'places' => array(), 'steps' => array() ) ) );
same( array( array( 80101, 80103, 80105, 80106 ), array( 80101, 80103, 80105, 80106 ) ), array( $r['looked'], $r['leads'] ), 'with no place asked for, a newer invoice is enough' );
ZL_FreshBooks::$changed = array();

/* ── what needs no look-up comes first ── */
$r = $search( array( 'spend_min' => '2000', 'spend_max' => '5000' ), $not_used );
same( array( array( 80101, 80102, 80103, 80106 ), array( 80101, 80102, 80103, 80106 ) ), array( $r['looked'], $r['leads'] ), 'spent too little or too much: never looked up, with a copy or without' );
same( array( 80101, 80102, 80103, 80106 ), $r['crm'], 'nor asked for in the CRM' );
$r = $search( array( 'spend_min' => '2000', 'spend_max' => '5000' ), $used( array( 80101, 80105 ), array( 'places' => array(), 'steps' => array() ) ) );
same( array( 80101 ), $r['looked'], 'the copy applies no highest spend; the invoices do' );
$wpdb->insert( 'wp_zl_lead_history', array( 'freshbooks_client_id' => '80101', 'email' => 'c80101@example.com', 'last_generated_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'last_batch_id' => 1 ) );
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array( 80101, 80105 ) ) );
same( array( array( 80105 ), array( 80105 ), array( 80105 ) ), array( $r['looked'], $r['crm'], $r['leads'] ), 'nor is one contacted lately' );

/* ── the end of a search that found nobody ── */
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array( 80101 ), array( 'unplaced_ids' => array( 80104 ), 'unplaced_town_ids' => array( 80104 ) ) ) );
same( array( 'no_matches', 100, array(), false ), array( $r['status'], $r['pct'], $r['leads'], $r['locked'] ), 'found nobody: a result, not a fault' );
same( 'The site\'s copy found 1 matching customer; the billing system returned paid invoices in this lookback for 1, plus 1 to check by billing address. All of them were checked. Complete up to 2:30 pm. '
	. 'Scanned 2; 0 matched. Filters applied: salesperson: All, place: Northtown, last 730 days. Dropped: 1 at recently contacted (cooldown); 1 at location filter. The biggest drop was recently contacted (cooldown) (1). Nothing went wrong: try widening one of the filters.', $r['last'], 'it says what the copy found and where everybody went' );
$wpdb->query( 'DELETE FROM wp_zl_lead_history' );
ZL_FreshBooks::$breaks = array( 80102 );
$r = $search( array( 'city_zip_filter' => 'Westfield', 'product_filter' => 'widget', 'spend_min' => '2600' ), $not_used );
same( 'Every customer was checked (only owners and administrators search from the site\'s copy for now). Scanned 6; 0 matched. Filters applied: product: "widget", salesperson: All, place: Westfield, spend $2,600 or more, last 730 days. '
	. 'Dropped: 2 at spend range; 4 at location filter. The biggest drop was location filter (4). Nothing went wrong: try widening one of the filters.', $r['last'], 'without the copy: why, and where everybody went' );
$r = $search( array( 'city_zip_filter' => 'Westfield', 'product_filter' => 'widget' ), $not_used );
ok( false !== strpos( $r['last'], 'Scanned 6; 0 matched.' ) && false !== strpos( $r['last'], '1 at product filter; 1 at no usable contact data; 4 at location filter.' ), 'every gate has its count, and they add up to who was scanned', $r['last'] );
ZL_FreshBooks::$breaks = array();

/* ── not asked at all ── */
update_option( 'zl_copy_first', 'off' );
$r = $search( array( 'city_zip_filter' => 'Westfield' ), $used( array( 80101 ) ) );
same( array( array(), $all ), array( $r['asked'], $r['looked'] ), 'switched off: not asked, every customer looked up' );
ok( 0 === strpos( $r['last'], 'Every customer was checked (searching the site\'s copy first is switched off).' ), 'and said', $r['last'] );
delete_option( 'zl_copy_first' );
$r = $search( array( 'city_zip_filter' => 'Westfield' ), null );   // no registry here
ok( $all === $r['looked'] && 0 === strpos( $r['last'], 'Every customer was checked (this site keeps no copy that can be asked).' ), 'no copy on this site: the same', $r['last'] );
$r = $search( array(), $used( array( 80101 ) ) );
same( array( array(), $all, $all ), array( $r['asked'], $r['looked'], $r['leads'] ), 'nothing to narrow by: not asked, and nothing is said about it' );
$r = $search( array( 'city_zip_filter' => '9201, Northtown' ), array( 'success' => true, 'used' => false, 'reason' => 'places not read', 'places_unread' => array( '9201' ) ) );
same( array( $all, array( 80101, 80103, 80105 ) ), array( $r['looked'], $r['leads'] ), 'a place the copy cannot read: every customer is looked up' );
ok( false !== strpos( $r['said'], 'Checking every customer (the site\'s copy could not read the location "9201").' ) || false !== strpos( $r['said'], 'Complete: ' ), 'and it ends as it would have', $r['said'] );
$r = $search( array( 'city_zip_filter' => 'Northtown' ), $used( array( 80101 ), array( 'places' => array() ) ) );
same( $all, $r['looked'], 'an answer that names no place read is not trusted' );

leads_harness_done( 'a search from the site\'s own copy first' );
