<?php
/**
 * Zorderz: the tables of goals and personal records
 *
 *   {prefix}zdz_user_goals        a goal per person, figure and period (ZDZ_User_Goals; Users → Team Goals)
 *   {prefix}zdz_personal_records  each person's all-time bests (ZDZ_Personal_Records)
 *
 * Made once, on an admin request or when the theme is activated, with dbDelta(). The option zdz_goals_records_schema
 * says they are there; without it the step runs again, which changes nothing on a site that has the tables.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function zdz_migrate_goals_and_records() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();

	$t_goals   = $wpdb->prefix . 'zdz_user_goals';
	$t_records = $wpdb->prefix . 'zdz_personal_records';

	dbDelta( "CREATE TABLE {$t_goals} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint(20) unsigned NOT NULL,
		kpi_key varchar(64) NOT NULL,
		period_type varchar(16) NOT NULL DEFAULT 'month',
		period_start date NOT NULL,
		target_value decimal(14,2) NOT NULL DEFAULT 0.00,
		unit varchar(16) NOT NULL DEFAULT 'dollars',
		set_by bigint(20) unsigned DEFAULT NULL,
		set_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		notes text,
		PRIMARY KEY  (id),
		UNIQUE KEY user_kpi_period (user_id, kpi_key, period_type, period_start),
		KEY user_id (user_id),
		KEY kpi_key (kpi_key)
	) {$charset};" );

	dbDelta( "CREATE TABLE {$t_records} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint(20) unsigned NOT NULL,
		record_type varchar(64) NOT NULL,
		record_value decimal(14,2) NOT NULL DEFAULT 0.00,
		achieved_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		context_json text,
		PRIMARY KEY  (id),
		UNIQUE KEY user_record_type (user_id, record_type),
		KEY user_id (user_id)
	) {$charset};" );

	update_option( 'zdz_goals_records_schema', 1 );
}

add_action( 'admin_init', function () {
	if ( (int) get_option( 'zdz_goals_records_schema', 0 ) < 1 ) {
		zdz_migrate_goals_and_records();
	}
} );
add_action( 'after_switch_theme', 'zdz_migrate_goals_and_records' );
