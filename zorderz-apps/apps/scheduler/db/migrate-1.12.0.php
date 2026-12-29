<?php
/**
 * Schedule tables, step 1.12.0: ids of other calendars, exactly as they are written.
 *
 * Microsoft's ids tell capital letters from small ones; a column of words usually does not, so two events whose ids differ
 * only in the case of a letter counted as one: the second took the first one's place, or could not be stored. The four
 * columns that hold such an id compare letter by letter now (the _bin collation of the character set they have). Their
 * keys stay as they are. The tables are small, and only a column that is not that way yet is changed.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Migrate_1_12_0 {

	/** table (without the prefix) => column => length */
	const COLUMNS = array(
		'zsch_calendar_feeds'  => array( 'external_cal_id' => 191 ),
		'zsch_external_events' => array( 'external_event_id' => 191 ),
		'zsch_writeback_map'   => array( 'external_event_id' => 191 ),
		'zsch_graph_map'       => array( 'graph_event_id' => 512 ),
	);

	public static function run(): void {
		global $wpdb;
		foreach ( self::COLUMNS as $suffix => $columns ) {
			foreach ( $columns as $column => $length ) {
				$table = $wpdb->prefix . $suffix;
				$is    = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM `' . $table . '` WHERE Field = %s', $column ) ); // phpcs:ignore WordPress.DB
				$now   = strtolower( (string) ( $is->Collation ?? '' ) );
				if ( '' === $now || '_bin' === substr( $now, -4 ) ) {
					continue;   // no such table yet, or exact already
				}
				$charset = strtok( $now, '_' );
				$wpdb->query( "ALTER TABLE `{$table}` MODIFY `{$column}` varchar({$length}) CHARACTER SET {$charset} COLLATE {$charset}_bin NOT NULL DEFAULT ''" ); // phpcs:ignore WordPress.DB
			}
		}
	}
}
