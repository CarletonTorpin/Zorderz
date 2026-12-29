<?php
/**
 * Company Data: what of this app goes into the export file, and what stays on this site and why. Everything under the
 * names below goes unless it is listed here. ZDZ_Company_Data (the theme) explains each part of the list.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'names'    => array( 'zstock_' ),
	'settings' => array(
		'zstock_db_version'   => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
		'zstock_own_change_*' => array( 'state', __( 'An invoice that was changed here and is looked at with the next read.', 'zorderz' ) ),
	),
	'goes'     => array(
		'zstock_auto_sync'     => __( 'Your choice: whether jobs are taken off the stock by themselves.', 'zorderz' ),
		'zstock_sync_interval' => __( 'Your choice: how often that happens.', 'zorderz' ),
		'zstock_last_sync'     => __( 'Up to when jobs were taken off the stock, so that nothing is taken off twice.', 'zorderz' ),
		'zstock_sweep_from'    => __( 'From which day jobs are taken off the stock.', 'zorderz' ),
		'zstock_sweep_state'   => __( 'Up to which day the billing system was read for it, so that nothing is taken off twice.', 'zorderz' ),
		'zstock_sync_log'      => __( 'Which jobs were taken off the stock, so that nothing is taken off twice.', 'zorderz' ),
	),
);
