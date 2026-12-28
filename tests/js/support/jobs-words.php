<?php
/**
 * The words the server gives the Marketing pages, as JSON on standard output: the page tests read what a person reads.
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ . '/' );
function __( $s, $domain = null ) { return $s; }
require dirname( __DIR__, 3 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-marketing.php';
echo json_encode( ZJOB_Marketing::words() );
