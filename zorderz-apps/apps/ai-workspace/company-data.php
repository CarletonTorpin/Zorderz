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
	'names'    => array( 'zaw_' ),
	'tables'   => array(
		'zaw_convs' => array( 'link', __( 'Which talk on the hub computer belongs to whom. The talks themselves are kept there.', 'zorderz' ) ),
		'zaw_turns' => array( 'queue', __( 'Questions of the last seven days, on their way to the hub computer and back.', 'zorderz' ) ),
	),
	'settings' => array(
		'zaw_money'      => array( 'state', __( 'What the workspace cost today.', 'zorderz' ) ),
		'zaw_db_version' => array( 'state', __( 'Which version of its tables this site has.', 'zorderz' ) ),
	),
);
