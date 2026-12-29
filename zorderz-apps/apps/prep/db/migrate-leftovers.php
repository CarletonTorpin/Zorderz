<?php
/**
 * Zorderz Prep: makes or widens the leftovers table (ZPREP_Leftovers::migrate()). Safe to run again.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZPREP_Leftovers' ) ) {
	zdz_app_file( dirname( __DIR__ ) . '/includes/class-zprep-leftovers.php' );
}

ZPREP_Leftovers::migrate();
