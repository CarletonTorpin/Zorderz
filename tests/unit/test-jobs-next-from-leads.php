<?php
/**
 * My next, in Jobs, and the groups of leads the Leads app puts on it: Leads' own answer, asked through the same two
 * filters as on a site, arrives whole for each person and stands in its place.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-jobs-next-from-leads.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require_once LEADS_INC . 'class-zdz-user-roles.php';
leads_harness_load( array( 'class-zl-permissions.php', 'class-zl-lead-interaction.php', 'class-zl-counts.php', 'class-zl-lead-assignment.php', 'class-zl-poe-client.php', 'class-zl-nutshell-writeback.php', 'class-zl-lead-groups.php' ) );
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-my-next.php';
ZL_Lead_Groups::init();
ZL_Lead_Groups::$kicker = function () {};
ZL_Lead_Groups::$now    = strtotime( '2026-03-10 17:14:00 UTC' );

leads_person( 1, 'Alex', 'administrator', array(), array( 'zdz_access_app', 'manage_options' ) );
leads_person( 2, 'Jordan', 'zdz_sales', array( 'zl_salesperson_code' => 'JB' ) );
leads_person( 3, 'Sam', 'zdz_sales', array( 'zdz_salesperson_initials' => 'SR' ) );
leads_person( 9, 'Front counter', 'zdz_general' );

same( array( 'leads' ), ZJOB_My_Next::group_steps(), 'the step Leads sends is one Jobs draws' );
same( array(), ZJOB_My_Next::group_items( 2 ), 'no group, no step' );

list( $a, $la ) = leads_search( array(), array( array(), array(), array() ) );
ok( empty( ZL_Lead_Groups::file( $a, $la, 'Glass lamps, Springfield', 2, 1 )['error'] ), 'a group is filed' );
ZL_Lead_Groups::$now += 86400;
list( $b, $lb ) = leads_search( array(), array( array(), array() ) );
ZL_Lead_Groups::file( $b, $lb, str_repeat( 'A long name of a group ', 12 ), 2, 1 );
$GLOBALS['wpdb']->query( "UPDATE wp_zl_leads SET assigned_user_id = 3 WHERE id = {$la[1]}" );

$sent = ZL_Lead_Groups::jobs_items( array(), 2 );
$got  = ZJOB_My_Next::group_items( 2 );
same( array( 'leads:' . $b, 'leads:' . $a ), array_column( $got, 'key' ), 'both arrive, the newest first' );
foreach ( $got as $i => $g ) {
	same( $sent[ $i ] + array( 'cut_by' => '' ), array_replace( $sent[ $i ], $g ), 'as Leads said it' );
	same( '', $g['project']['id'], 'on no Project' );
	same( array( 'app' => 'leads', 'options' => array( 'group_id' => (int) substr( $g['key'], 6 ) ), 'label' => 'Open the leads' ), $g['start'], 'and it opens that group' );
}
same( array( 'leads:' . $b, 'leads:' . $a ), array_column( ZJOB_My_Next::sort_present( $got ), 'key' ), 'in that order on the card' );
same( array( '1 to contact · 0 done' ), array_column( ZJOB_My_Next::group_items( 3 ), 'why' ), 'someone with one lead in a colleague\'s group is told of that one' );
same( array( array(), array() ), array( ZJOB_My_Next::group_items( 9 ), ZJOB_My_Next::group_items( 1 ) ), 'the shared device and somebody with none are told nothing' );
ok( ZL_Lead_Groups::in_jobs(), 'so Leads may tell a group\'s owner to look on My next' );

leads_harness_done( 'groups of leads on My next' );
