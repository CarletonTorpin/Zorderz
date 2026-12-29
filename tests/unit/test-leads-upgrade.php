<?php
/**
 * Leads: the first request after an update, on a new site and on one that had an earlier release.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-upgrade.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
leads_harness_load( array() );
global $wpdb;

same( array( ZL_DB_VERSION, false ), array( get_option( 'zl_db_version' ), get_option( 'zl_crm_territory_field' ) ), 'a new site: its tables, and no field of the CRM is asked for a territory' );
same( '', ZL_Choices::territory_field(), 'the postal code decides' );
$columns = array_column( $wpdb->get_results( "PRAGMA table_info( wp_zl_batches )", ARRAY_A ), 'name' );
ok( ! array_diff( array( 'city_zip_filter', 'spend_min', 'error_message', 'updated_at', 'pv_test', 'filed_at' ), $columns ), 'one schema, whole', $columns );

same( array( false, false, false ), array( get_option( 'zl_score_value_steps' ), get_option( 'zl_excluded_companies' ), get_option( ZL_Choices::LINES_OPTION ) ), 'nor are sums, companies or invoice lines chosen for it' );
same( array( true, false ), array( ZL_Choices::is_ignored_line( 'Deposit on order' ), ZL_Choices::is_ignored_line( 'Appt. Summary' ) ), 'a line of money is no purchase; what else is none, the business says' );

update_option( 'zl_db_version', '2.11.1' );
update_option( 'zl_assignment_backfill_pending', 1 );
update_option( 'zl_excluded_companies', "Example Co\nrealty" );
zl_maybe_upgrade();
same( array( 25, 20, 15, 10, 5 ), array_map( static function ( $n ) { return ZL_Choices::value_points( $n, 100.0 ); }, array( 5000, 2000, 1999, 500, 499 ) ), 'an updated site scores what a customer spent as before' );
$out = ZL_Choices::rows( (string) get_option( ZL_Choices::EXCLUDED_OPTION ) );
same( array( 'Example Co', 'realty', 1 ), array( $out[0], $out[1], count( array_keys( $out, 'realty', true ) ) ), 'its own companies first, each once' );
ok( in_array( 'property management', $out, true ) && in_array( 'hoa', $out, true ), 'and those Leads left out by itself', $out );
same( array( true, true, false ), array( ZL_Choices::is_ignored_line( 'Appt. Summary' ), ZL_Choices::is_ignored_line( 'Service call' ), ZL_Choices::is_ignored_line( 'Oak table' ) ), 'and it goes on leaving out the invoice lines it left out' );
same( array( ZL_DB_VERSION, 'Territory', false ), array( get_option( 'zl_db_version' ), ZL_Choices::territory_field(), get_option( 'zl_assignment_backfill_pending' ) ), 'one that had an earlier release goes on reading the CRM field it read' );

update_option( 'zl_db_version', '2.11.1' );
update_option( 'zl_crm_territory_field', 'Area' );
zl_maybe_upgrade();
same( 'Area', ZL_Choices::territory_field(), 'and one that chose a field keeps it' );
update_option( 'zl_crm_territory_field', '' );
update_option( 'zl_db_version', '2.13.0' );
update_option( 'zl_excluded_companies', '' );
update_option( ZL_Choices::LINES_OPTION, 'voucher' );
zl_maybe_upgrade();
same( array( true, false ), array( ZL_Choices::is_ignored_line( 'A voucher' ), ZL_Choices::is_ignored_line( 'Appt. Summary' ) ), 'one with a list of its own keeps that list' );
same( array( '', '' ), array( ZL_Choices::territory_field(), get_option( 'zl_excluded_companies' ) ), 'or none; a list emptied since stays empty' );

leads_harness_done( 'the first request after an update' );
