<?php
/**
 * Stand-ins for the classes that read documents which began in the billing system, for one test that runs in its own
 * process (DeskViewTest): never loaded beside the real ones.
 *
 * @package Zorderz\Tests
 */

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) { return false; }
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['zdz_test_deskpg_jobs'][] = array( $at, $hook, $args ); return true; }
}

final class ZEST_Desk_Old {
	/** @var array[] what was asked of it */
	public static $asked = array();
	public static $may   = array( 11, 15 );
	public static function is_linked_number( string $n ): bool { return 1 === preg_match( '/^DESK-[EI]-(?:00|1[3-9]|[2-9]\d)/', $n ); }
	public static function old_of_body( array $body ): ?array { return is_array( $body['old_fb'] ?? null ) ? $body['old_fb'] : null; }
	public static function view_body( array $body ): array { return $body; }
	public static function newest_real_row( string $id ): ?array { return array( 'id' => 5, 'created_by' => 16, 'billing_doc_id' => $id, 'items_json' => '[]', 'notes' => '', 'salesperson' => 'CC' ); }
	public static function allowed( int $uid ): bool { return true; }
	public static function may_see_estimate( int $uid, string $id ): ?bool { return in_array( $uid, self::$may, true ); }
	public static function keep_seen( string $doc, int $version, array $body ): bool {
		self::$asked[] = array( 'keep_seen', $doc, $version, (string) ( $body['number'] ?? '' ) );
		return true;
	}
}

final class ZEST_Follow_Clock {
	public static $marks = array();
	public static function desk_mark( string $id, string $what, string $at ): void { self::$marks[] = array( $id, $what, 1 === preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $at ) ); }
}
