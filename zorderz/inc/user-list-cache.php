<?php
/**
 * WordPress keeps the answer to a question about its accounts under the words of the statement alone. "Which ids" (fields => 'ID')
 * and "a list of accounts with their id" (fields => array( 'ID' )) are one statement and two shapes of answer, so whoever asks
 * second gets the shape of whoever asked first: a job that goes through everybody sees one account, or none. With an object
 * cache that lasts beyond the request, any plugin's question can do that to any other's.
 *
 * So a list with a single field is always read anew: it neither takes such an answer nor leaves one behind.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'pre_get_users',
	static function ( $query ) {
		$fields = $query->query_vars['fields'] ?? null;
		if ( ! is_array( $fields ) ) {
			return;
		}
		// a name that is no field of an account is left out by WordPress, so array( 'ID', 'roles' ) is a list with one field too
		$known = array( 'id', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name', 'spam', 'deleted' );
		if ( count( array_intersect( $known, array_map( 'strtolower', array_filter( $fields, 'is_string' ) ) ) ) < 2 ) {
			$query->query_vars['cache_results'] = false;
		}
	},
	PHP_INT_MAX
);
