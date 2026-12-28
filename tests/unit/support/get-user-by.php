<?php
/** A stand-in for WordPress' get_user_by() over $GLOBALS['zdz_test_users']; loaded inside a test, so a stand-in of another test file is used when there is one. */
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $value ) {
		foreach ( (array) ( $GLOBALS['zdz_test_users'] ?? array() ) as $u ) {
			if ( is_object( $u ) && (string) ( 'login' === $field ? $u->user_login : ( 'email' === $field ? $u->user_email : $u->ID ) ) === (string) $value ) {
				return $u;
			}
		}
		return false;
	}
}
