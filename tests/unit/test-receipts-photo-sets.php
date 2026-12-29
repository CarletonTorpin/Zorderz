<?php
/**
 * Receipts: the photos as sets, and whose they are; the date of the work in the business's order of day and month, and the
 * other receipts of a day found by that date, however it was printed.
 *
 * Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
require $root . '/zorderz/inc/class-zdz-business-profile.php';

/** The photo library: what it was asked, and the rows it gives. */
class ZDZ_User_Media {
	const TABLE = 'zdz_user_media';
	public static $rows  = array();
	public static $asked = array();
	public static function get_user_media( $uid, $args ) { self::$asked = array( $uid, $args ); return self::$rows; }
	public static function get_all_media( $args ) { self::$asked = array( 'everybody', $args ); return self::$rows; }
}
class ZDZ_User_Roles {
	public static function is_admin_role( $r ) { return in_array( $r, array( 'administrator', 'zdz_owner', 'zdz_admin' ), true ); }
	public static function is_shared_device( $uid ) { return 12 === $uid; }
}
class ZDZ_Plugin_API { public static function user_can_access_app( $uid, $app ) { return true; } }
require $root . '/zorderz-apps/apps/receipts/app.php';

$photo = static function ( int $id, string $taken, array $more = array() ): array {
	return $more + array( 'id' => $id, 'wp_attachment_id' => 900 + $id, 'file_url' => "https://example.com/$id.jpg", 'thumbnail_url' => "https://example.com/$id-s.jpg", 'filename' => "$id.jpg", 'captured_at' => $taken, 'created_at' => $taken, 'gps_lat' => null, 'gps_lng' => null, 'meta_json' => '' );
};
$ago  = static function ( int $days, string $time ): string { return gmdate( 'Y-m-d ', time() - $days * 86400 ) . $time; };
$sets = static function () { return ZRCPT_Media::get_sessions_for_user( 9 )['sessions']; };
$ids  = static function ( array $s ): array { return array_map( static function ( $x ) { return array_column( $x['photos'], 'media_id' ); }, $s ); };

/* ---------------------------------------------------------------- the sets */
$batch                = array( 'meta_json' => json_encode( array( 'batch' => array( 'id' => 'b1', 'note' => 'Upstairs' ) ) ) );
ZDZ_User_Media::$rows = array(
	$photo( 1, $ago( 2, '15:00:00' ) ), $photo( 2, $ago( 2, '14:50:00' ) ),   // one visit
	$photo( 3, $ago( 2, '08:00:00' ) ),                                       // the same day, hours before
	$photo( 4, $ago( 9, '10:00:00' ) ),
	$photo( 5, $ago( 2, '14:55:00' ), $batch ), $photo( 6, $ago( 5, '09:00:00' ), $batch ), // uploaded together
	$photo( 7, $ago( 400, '09:00:00' ) ),                                     // long ago
);
$s = $sets();
check( array( array( 1, 2 ), array( 5, 6 ), array( 3 ), array( 4 ) ) === $ids( $s ), 'a set is one visit, or what was uploaded together', $ids( $s ) );
check( array( 'newest', 'previous', 'older', 'older' ) === array_column( $s, 'role' ), 'the newest first, and named so', array_column( $s, 'role' ) );
check( true === $s[1]['is_batch'] && 'Upstairs' === $s[1]['batch_note'] && false === $s[0]['is_batch'], 'with the note typed at the upload' );
check( 9 === ZDZ_User_Media::$asked[0] && 'photo' === ZDZ_User_Media::$asked[1]['media_type'], 'only the person\'s own, and only photos', ZDZ_User_Media::$asked );
add_filter( 'zrcpt_photo_lookback_days', static function () { return 4; } );
check( array( array( 1, 2 ), array( 5 ), array( 3 ) ) === $ids( $sets() ), 'a business can look back less far', $ids( $sets() ) );
ZDZ_User_Media::$rows = array( $photo( 1, $ago( 1, '10:00:00' ), array( 'gps_lat' => '37.0', 'gps_lng' => '-100.0' ) ), $photo( 2, $ago( 1, '09:55:00' ), array( 'gps_lat' => '37.01', 'gps_lng' => '-100.0' ) ) );
check( array( array( 1 ), array( 2 ) ) === $ids( $sets() ), 'two places are two sets', $ids( $sets() ) );
$sent = ZRCPT_Media::sanitize_sessions_for_client( $sets() );
check( false === strpos( (string) json_encode( $sent ), '37.0' ) && true === $sent[0]['has_gps'], 'no coordinate leaves the server', $sent );
$job                  = static function ( int $j ): array { return array( 'meta_json' => json_encode( array( 'job_id' => $j ) ) ); };
ZDZ_User_Media::$rows = array( $photo( 1, $ago( 1, '10:00:00' ), $job( 4 ) ), $photo( 2, $ago( 1, '09:58:00' ), $job( 5 ) ), $photo( 3, $ago( 1, '09:55:00' ), $job( 5 ) ), $photo( 4, $ago( 1, '09:54:00' ) ) );
check( array( array( 1 ), array( 2, 3 ), array( 4 ) ) === $ids( $sets() ), 'two jobs on the camera, or a job and none, are never one set', $ids( $sets() ) );

/* ---------------------------------------------------------------- how many days back */
remove_filter( 'zrcpt_photo_lookback_days', ZRCPT_Test_WP::$filters['zrcpt_photo_lookback_days'][10][0] );
check( 180 === ZRCPT_Media::lookback_days(), 'half a year until the business says otherwise' );
foreach ( array( array( 30, 30 ), array( 400, 400 ), array( 0, 180 ), array( -5, 180 ), array( 99999, 180 ) ) as $c ) {
	ZRCPT_Test_WP::$options['zrcpt_options'] = array( 'photo_days' => $c[0] );
	check( $c[1] === ZRCPT_Media::lookback_days(), "the setting: {$c[0]}", ZRCPT_Media::lookback_days() );
}
unset( ZRCPT_Test_WP::$options['zrcpt_options'] );

/* ---------------------------------------------------------------- whose photos */
foreach ( array( 1 => array( 'administrator' ), 2 => array( 'zdz_owner' ), 3 => array( 'zdz_sales', 'zdz_admin' ), 9 => array( 'zdz_sales' ), 12 => array( 'zdz_general' ), 13 => array( 'zdz_tech' ), 14 => array( 'zdz_admin' ) ) as $u => $roles ) {
	ZRCPT_Test_WP::$users[ $u ] = array( 'display_name' => 13 === $u ? 'Riley Example' : 'Person ' . $u, 'user_login' => 'u' . $u, 'user_email' => "u$u@example.com", 'roles' => $roles );
}
ZRCPT_Test_WP::$caps = array( 1 => array( 'manage_options', 'read' ), 2 => array( 'read' ), 3 => array( 'read' ), 9 => array( 'read' ), 12 => array( 'read', 'manage_options' ), 13 => array( 'read' ), 14 => array( 'read' ) );
ZRCPT_Test_WP::$user_meta[14]['zdz_privacy_view'] = '1';
$team = array();
foreach ( array( 0, 1, 2, 3, 9, 12, 13, 14 ) as $u ) { $team[ $u ] = ZRCPT_Media::sees_team( $u ); }
check( array( 0 => false, 1 => true, 2 => true, 3 => true, 9 => false, 12 => false, 13 => false, 14 => false ) === $team, 'the owner and administrators, by capability or role; never the shared device or an account in Privacy View', $team );

$match = static function ( int $u ): array {
	ZRCPT_Test_WP::$uid = $u;
	$_POST              = array( 'invoice_numbers' => '[]' );
	return ZRCPT_Test_WP::run( array( ZRCPT_Receipt::get_instance(), 'ajax_match_media' ) );
};
$by                   = static function ( int $u ): array { return array( 'user_id' => $u ); };
ZDZ_User_Media::$rows = array( $photo( 1, $ago( 1, '10:00:00' ), $by( 13 ) ), $photo( 2, $ago( 1, '09:59:00' ), $by( 2 ) ), $photo( 3, $ago( 1, '09:58:00' ), $by( 13 ) ), $photo( 4, $ago( 1, '09:57:00' ), $by( 2 ) ) );
$r = $match( 2 );
check( 'ok' === $r[0] && 'everybody' === ZDZ_User_Media::$asked[0] && 'photo' === ZDZ_User_Media::$asked[1]['media_type'] && true === $r[1]['team'], 'the owner is offered everybody\'s photos', $r[1] );
check( array( array( 1, 3 ), array( 2, 4 ) ) === $ids( $r[1]['sessions'] ), 'two people at work at the same hour are two sets', $ids( $r[1]['sessions'] ) );
check( array( 'Riley Example', '' ) === array_column( $r[1]['sessions'], 'by_name' ) && ! isset( $r[1]['sessions'][0]['taken_by'] ), 'with who took them, where it was somebody else', array_column( $r[1]['sessions'], 'by_name' ) );
$r = $match( 13 );
check( 13 === ZDZ_User_Media::$asked[0] && false === $r[1]['team'] && array( '', '' ) === array_column( $r[1]['sessions'], 'by_name' ), 'everyone else is asked for their own only', ZDZ_User_Media::$asked );
$r = $match( 12 );
check( 12 === ZDZ_User_Media::$asked[0] && false === $r[1]['team'], 'and the shared device for its own', ZDZ_User_Media::$asked );

/* ---------------------------------------------------------------- the date of the work */
$day     = strtotime( '2026-03-04 12:00:00' );
$profile = static function ( string $format ): void {
	ZRCPT_Test_WP::$options[ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'date_format' => $format ) );
	ZDZ_Business_Profile::flush();
};
check( 'March 4th, 2026' === ZRCPT_Receipt::work_date_text( $day ), 'month first, as a new site prints it', ZRCPT_Receipt::work_date_text( $day ) );
$profile( 'd/m/Y' );
check( '4th March 2026' === ZRCPT_Receipt::work_date_text( $day ), 'day first for a business that writes it so', ZRCPT_Receipt::work_date_text( $day ) );

/* the other receipts of a day, printed either way */
ZRCPT_Test_WP::post( 101, array( '_install_date' => 'March 4th, 2026', '_source_media_ids' => array( 901 ), '_address_short' => '12 Example Lane' ), array( 'post_type' => 'zrcpt_receipt' ) );
ZRCPT_Test_WP::post( 102, array( '_install_date' => '4th March 2026', '_source_media_ids' => array( 902 ), '_address_short' => '200 Sample Road' ), array( 'post_type' => 'zrcpt_receipt' ) );
ZRCPT_Test_WP::post( 103, array( '_install_date' => '5th March 2026', '_source_media_ids' => array( 903 ), '_address_short' => '30 Sample Street' ), array( 'post_type' => 'zrcpt_receipt' ) );
$wpdb = new class() {
	public $prefix     = 'wp_';
	public $last_error = '';
	public function get_results( $q, $as = null ) {
		preg_match( '/wp_attachment_id IN \(([0-9,]+)\)/', (string) $q, $m );
		return array_map( static function ( $id ) {
			return array( 'id' => (int) $id - 900, 'user_id' => 9, 'wp_attachment_id' => (int) $id, 'source_app' => 'camera', 'source_ref' => '', 'captured_at' => '2026-03-04 10:00:00', 'created_at' => '2026-03-04 10:00:00', 'gps_lat' => '37.0', 'gps_lng' => '-100.0', 'meta_json' => '{"gps_accuracy":5}' );
		}, explode( ',', $m[1] ?? '' ) );
	}
};
$houses = new ReflectionMethod( 'ZRCPT_Houses', 'receipt_houses_on' );
$houses->setAccessible( true );
$found = array_column( $houses->invoke( null, '2026-03-04' ), 'address' );
sort( $found );
check( array( '12 Example Lane', '200 Sample Road' ) === $found, 'the day\'s receipts are found whichever way they print it', $found );

finish();
