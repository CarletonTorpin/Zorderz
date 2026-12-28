<?php
/**
 * Leads: the widget as it is printed: what the page is told about the person, and the places the lead group screens go.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-screen.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';
require_once LEADS_INC . 'interface-zdz-app.php';

function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( ...$a ) {}
function wp_localize_script( $handle, $name, $data ) { $GLOBALS['leads_page'] = $data; }
function wp_create_nonce( $action ) { return 'good-' . $action; }
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }

/** The platform's Privacy View: which accounts it is on for. */
class ZDZ_Privacy_View {
	public static function is_on( $uid = null ) { return 30 === (int) $uid; }
}

leads_harness_load( array(
	'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-lead-groups.php', 'class-zl-lead-calls.php', 'class-zl-dashboard-tile.php', 'class-zl-privacy-view.php',
) );
leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
leads_person( 2, 'Jordan', 'zdz_sales' );
leads_person( 30, 'Robin', 'zdz_admin' );
leads_search( array( 'filed_at' => '2026-03-02 16:00:00', 'owner_user_id' => 2 ), array( array( 'assigned_user_id' => 2 ), array( 'assigned_user_id' => 2 ) ) );

do_action( 'after_setup_theme' );
$app  = apply_filters( 'zdz_register_apps', array() )['leads'];
$page = function ( $uid ) use ( $app ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$html = $app->render_dashboard_widget( $uid );
	$d    = $GLOBALS['leads_page'];
	return array( 'html' => $html, 'data' => $d, 'who' => array( $d['userId'], $d['isLeadAdmin'], $d['pv'], $d['jobs'] ) );
};

$p = $page( 1 );
same( array( 1, true, false, false ), $p['who'], 'a lead admin' );
$at = array_map( function ( $id ) use ( $p ) { return strpos( $p['html'], 'id="' . $id . '"' ); }, array( 'zl-panel-generate', 'zl-w-actions', 'zl-pick-panel', 'zl-progress-panel', 'zl-panel-groups', 'zl-lg', 'zl-panel-leads', 'zl-batch-list' ) );
$in = $at;
sort( $in );
ok( ! in_array( false, $at, true ) && $at === $in, 'the pick panel under the search buttons, the lead groups above the list of searches', $at );
ok( 1 === preg_match( '/<div id="zl-pick-panel"[^>]* hidden>/', $p['html'] ), 'nothing to pick yet' );
ok( false === strpos( $p['html'], 'id="zl-w-leadbanner"' ), 'no banner for a lead admin' );

$p = $page( 2 );
same( array( 2, false, false, false ), $p['who'], 'a salesperson' );
ok( 1 === preg_match( '/id="zl-w-leadbanner-count">2</', $p['html'] ) && false !== strpos( $p['html'], 'id="zl-panel-groups"' ), 'their banner counts their leads, and the groups are there' );

/* somebody who may not see the past searches: what is theirs, and nothing that waits for ever */
leads_person( 5, 'Riley', 'zdz_tech' );
leads_person( 9, 'Front counter', 'zdz_general' ); // the shared device
$p = $page( 5 );
ok( false === strpos( $p['html'], 'zl-panel-leads' ) && false === strpos( $p['html'], 'Loading searches' ), 'a field tech has no list of searches, and no promise of one' );
ok( false !== strpos( $p['html'], 'id="zl-panel-groups"' ) && false !== strpos( $p['html'], 'id="zl-panel-mine"' ), 'and the groups and leads that are theirs' );
$p = $page( 9 );
ok( false === strpos( $p['html'], 'Loading ' ) && false === strpos( $p['html'], 'id="zl-lg"' ), 'the shared device has neither, so nothing is asked that would be refused' );
ok( false !== strpos( $p['html'], 'The shared device shows no leads. Sign in with your own account to see yours.' ), 'and says whose they are' );
ok( false === strpos( $p['html'], 'Show leads that are ready to email' ) && false !== strpos( $page( 5 )['html'], 'Show leads that are ready to email' ), 'a figure is no button where it can show nothing' );
ok( false === strpos( $page( 5 )['html'], 'The shared device shows no leads' ) && false === strpos( $page( 1 )['html'], 'The shared device shows no leads' ), 'nobody else is told so' );

update_option( 'zl_salespeople', wp_json_encode( array( array( 'code' => 'JB', 'name' => 'Jordan', 'territories' => 'N' ) ) ) );
$p    = $page( 30 );
$told = function ( $p ) { $d = $p['data']; return array( $d['salespeople'], $d['spCode'], $d['userEmailName'], $d['userPhone'], $d['companyPhone'], $d['teamLeads'] ); };
same( array( 30, true, true, false ), $p['who'], 'a Privacy View account is told so' );
same( array( array(), '', '', '', '', null ), $told( $p ), 'nobody\'s name, code or phone is on its page' );
ok( false === strpos( $p['html'], 'Loading ' ) && false !== strpos( $p['html'], 'Leads is not open to this account.' ), 'nor does it wait for lists it is refused' );
same( array( array(), false ), array( $p['data']['features'], strpos( $p['html'], 'id="zl-admin-link"' ) ), 'it is offered nothing while Leads is closed to it, and no way into the site\'s administration' );
update_option( 'zl_privacy_view_mode', 'tests' );
same( array_merge( ZL_Privacy_View::FEATURES, array( 'view_pricing' ) ), $page( 30 )['data']['features'], 'once it is opened, a button for what it may ask, and no more' );
ok( 'Jordan' === $page( 1 )['data']['salespeople'][0]['name'] && in_array( 'can_send_to_nutshell', $page( 1 )['data']['features'], true ), 'a colleague\'s page is as it was' );
delete_option( 'zl_salespeople' );
delete_option( 'zl_privacy_view_mode' );

$g = array( 'id' => 1, 'premise' => 'Check-ins', 'total' => 2, 'owner_user_id' => 2, 'filed_by' => 1 );
ok( false !== strpos( ZL_Lead_Groups::provenance( $g, array() ), 'In the app: Leads, Lead groups, "Check-ins"' ), 'without Jobs, the CRM is told to look in Leads' );

/* the Jobs app comes, one that can show a filed group on its owner's My next (declared here, not from the start) */
if ( ! class_exists( 'ZJOB_My_Next' ) ) {
	class ZJOB_My_Next {
		public static function group_items( int $uid ): array { return array(); }
	}
}
same( true, $page( 1 )['who'][3], 'filing says "File to Jobs" only where Jobs shows it' );
ok( false !== strpos( ZL_Lead_Groups::provenance( $g, array() ), 'In the app: Jobs, My next, "Check-ins"' ), 'and so does the word left in the CRM' );

leads_harness_done( 'the widget' );
