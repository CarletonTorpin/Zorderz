<?php
/**
 * Zorderz Prep: makes or widens the table of remakes and internal orders (ZPREP_Remakes::migrate()). Safe to run again.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZPREP_Remakes' ) ) {
	zdz_app_file( dirname( __DIR__ ) . '/includes/class-zprep-remakes.php' );
}

ZPREP_Remakes::migrate();
