<?php
/**
 * Receipts: "Which house?" in words, the photos to sort, and the check of receipts that are made already.
 *
 *   1. distances in the units the business reads, and how exactly a house's place is known;
 *   2. who filed a photo, and when;
 *   3. photos to sort: the person's own, with two houses or more, never a coordinate; none for the shared device;
 *   4. Photo check: what it lists and what not, "Checked: correct" for exactly these findings, Undo, who may.
 *
 * Also run by StandaloneScriptsTest.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
function wp_get_attachment_image_url( $id, $size = '' ) { return 'https://app.example.com/?zdz_media=' . $id . '&s=' . $size; }
function wp_safe_redirect( $url ) { throw new ZRCPT_Test_Die( 'redirect:' . $url ); }

class ZDZ_Business_Profile {
	public static $metric = true;
	public static function metric() { return self::$metric; }
	public static function typed_number( $n ) { return self::$metric ? str_replace( '.', ',', $n ) : $n; }
	public static function get( $k, $d = '' ) { return $d; }
	public static function name() { return 'Example Co'; }
	public static function date_text( ...$a ) { return ''; }
}
class ZDZ_User_Media {
	const TABLE = 'zdz_user_media';
	public static $rows  = array();
	public static $asked = array();
	public static function get_user_media( $uid, $args ) { self::$asked = array( $uid, $args ); return self::$rows; }
	public static function get_all_media( $args ) { self::$asked = array( 'everybody', $args ); return self::$rows; }
	public static function get_by_id( $id ) { return 1 === $id ? array( 'thumbnail_url' => 'https://app.example.com/?zdz_media=1&s=thumb&t=x', 'file_url' => 'https://app.example.com/?zdz_media=1&t=x' ) : null; }
}
class ZDZ_User_Roles {
	public static function is_admin_role( $r ) { return 'administrator' === $r; }
	public static function is_shared_device( $uid ) { return 12 === $uid; }
}
class ZDZ_Plugin_API { public static function user_can_access_app( $uid, $app ) { return 77 !== $uid; } }

/** The library and the filings, as the statements ask for them. */
$wpdb = new class() {
	public $prefix     = 'wp_';
	public $posts      = 'wp_posts';
	public $postmeta   = 'wp_postmeta';
	public $last_error = '';
	public $filed      = array();
	public $away       = false;
	public function prepare( $q, ...$a ) { return $q; }
	public function get_results( $q, $as = null ) {
		if ( $this->away ) { return null; }
		if ( false !== strpos( $q, 'zrcpt_photo_house' ) ) { return $this->filed; }
		if ( ! preg_match( '/wp_attachment_id IN \(([0-9,]+)\)/', (string) $q, $m ) ) { return array(); }
		$ids = explode( ',', $m[1] );
		return array_values( array_filter( ZDZ_User_Media::$rows, static function ( $r ) use ( $ids ) { return in_array( (string) $r['wp_attachment_id'], $ids, true ); } ) );
	}
	public function get_col( $q ) { return array(); }
	public function get_var( $q ) { return null; }
};
require $root . '/zorderz-apps/apps/receipts/app.php';
ZRCPT_Test_WP::$options[ ZRCPT_Houses::DB_OPTION ] = ZRCPT_Houses::DB_VERSION;
foreach ( array( 9 => 'Sam Example', 7 => 'Riley Example', 12 => 'Tablet', 77 => 'Nobody' ) as $id => $name ) {
	ZRCPT_Test_WP::$users[ $id ] = array( 'display_name' => $name, 'user_login' => "u$id", 'user_email' => "u$id@example.com", 'roles' => array( 7 === $id ? 'administrator' : 'zdz_tech' ) );
}
ZRCPT_Test_WP::$caps = array( 7 => array( 'manage_options', 'read' ), 9 => array( 'read' ) );
const LAT = 37.0;
const M   = 1 / 111320; // a degree of latitude is this many metres
$house = static function ( string $key, float $north, array $more = array() ): array { return ZRCPT_Houses::house( $more + array( 'key' => $key, 'label' => 'House ' . $key, 'address' => $key . ' Example Lane, Springfield', 'lat' => LAT + $north * M, 'lng' => -100.0, 'precision' => 'rooftop' ) ); };

/* 1. distances and exactness */
foreach ( array( array( 0.4, '1 m' ), array( 12.0, '12 m' ), array( 43.0, '40 m' ), array( 1234.0, '1,2 km' ) ) as $c ) { check( $c[1] === ZRCPT_Houses::distance_words( $c[0] ), "$c[0] m", ZRCPT_Houses::distance_words( $c[0] ) ); }
ZDZ_Business_Profile::$metric = false;
foreach ( array( array( 3.0, '10 ft' ), array( 12.0, '40 ft' ), array( 300.0, '980 ft' ), array( 400.0, '0.2 mi' ), array( 4000.0, '2.5 mi' ) ) as $c ) { check( $c[1] === ZRCPT_Houses::distance_words( $c[0] ), "$c[0] m in feet and miles", ZRCPT_Houses::distance_words( $c[0] ) ); }
check( 'Its place is the building itself, give or take 50 ft.' === ZRCPT_Houses::exact_words( $house( '1', 0, array( 'unc_m' => 15 ) ) ), 'how exactly a place is known', ZRCPT_Houses::exact_words( $house( '1', 0, array( 'unc_m' => 15 ) ) ) );
check( 0 === strpos( ZRCPT_Houses::exact_words( $house( '1', 0, array( 'precision' => 'zip' ) ) ), 'Its place is only roughly known' ) && 'This address is not on the map' === ZRCPT_Houses::exact_words( ZRCPT_Houses::house( array( 'key' => 'x' ) ) ), 'and when it is not' );
$away = ZRCPT_Houses::away( array( array( 'reach' => array( 'a' => array( 'd' => 30, 'r' => 1 ) ) ), array( 'reach' => array( 'a' => array( 'd' => 3, 'r' => 1 ), 'b' => array( 'd' => 90, 'r' => 1 ) ) ), array( 'reach' => array( 'a' => array( 'd' => 12, 'r' => 1 ) ) ) ) );
check( array( 'a' => 'About 40 ft from the photos', 'b' => 'About 300 ft from the photos' ) === $away, 'the middle distance of a set, for each house', $away );

/* 2 and 3. photos to sort */
$day   = gmdate( 'Y-m-d', time() - 86400 );
$photo = static function ( int $id, ?float $north, array $more = array() ) use ( $day ): array {
	return $more + array( 'id' => $id, 'user_id' => 9, 'wp_attachment_id' => 900 + $id, 'file_url' => "https://example.com/$id.jpg", 'thumbnail_url' => "https://example.com/$id-s.jpg", 'filename' => "$id.jpg", 'source_app' => 'zdz-camera', 'source_ref' => '', 'captured_at' => "$day 10:0" . ( $id % 10 ) . ':00', 'created_at' => "$day 10:00:00", 'gps_lat' => null === $north ? null : (string) ( LAT + $north * M ), 'gps_lng' => null === $north ? null : '-100.0', 'meta_json' => '{"gps_accuracy":10}' );
};
$houses = array( $house( 'job:1', 0 ), $house( 'job:2', 20 ) );
add_filter( 'zrcpt_same_day_houses', static function () use ( &$houses ) { return $houses; } );
ZDZ_User_Media::$rows = array( $photo( 1, 10 ), $photo( 2, 11 ), $photo( 3, 400 ) );
$ask = static function ( int $uid ): array {
	ZRCPT_Test_WP::$uid = $uid;
	ZRCPT_Houses::flush_memo();
	$_POST = array( 'nonce' => 'nonce' );
	return ZRCPT_Test_WP::run( array( 'ZRCPT_Houses', 'ajax_photos_to_sort' ) );
};
$r   = $ask( 9 );
$set = $r[1]['sets'][0] ?? array();
check( 1 === count( $r[1]['sets'] ?? array() ) && array( 2, 1 ) === array_column( $set['photos'], 'media_id' ) && 2 === $set['needs_count'], 'a set between two houses is asked about, with the photos in question only', $r[1] );
check( array( 'job:1', 'job:2' ) === array_column( $set['houses'], 'key' ) && array( 'A', 'B' ) === array_column( $set['houses'], 'letter' ) && array( 'About 40 ft from the photos', 'About 30 ft from the photos' ) === array_column( $set['houses'], 'away' ), 'with its houses and how far they are', $set['houses'] ?? null );
check( ! preg_match( '/37\.0|-100|gps_l/', (string) json_encode( $r[1] ) ), 'never a coordinate', $r[1] );
check( 9 === ZDZ_User_Media::$asked[0] && 300 === ZDZ_User_Media::$asked[1]['limit'], 'the person\'s own photos', ZDZ_User_Media::$asked );
$ask( 7 );
check( 7 === ZDZ_User_Media::$asked[0], 'an administrator\'s own too: whoever took a photo knows its house', ZDZ_User_Media::$asked );
ZDZ_User_Media::$asked = array();
check( array( 'sets' => array() ) === $ask( 12 )[1] && array( 'sets' => array() ) === $ask( 77 )[1] && array( 'sets' => array() ) === $ask( 0 )[1] && array() === ZDZ_User_Media::$asked, 'nothing for the shared device, nor for somebody without the app' );
$houses = array( $house( 'job:1', 0 ) );
check( array() === $ask( 9 )[1]['sets'], 'one house is no question' );
$houses = array( $house( 'job:1', 0 ), $house( 'job:2', 20 ) );
$wpdb->away = true;
check( array() === $ask( 9 )[1]['sets'], 'a library that does not answer: an empty list, no error on the page' );
$wpdb->away = false;
$wpdb->filed = array( array( 'id' => 1, 'media_id' => 1, 'house_key' => 'job:1', 'house_address' => '', 'house_label' => '12 Example Lane', 'decided_by' => 7, 'decided_at' => '2026-03-20 18:00:00' ) );
check( array( 2 ) === array_column( $ask( 9 )[1]['sets'][0]['photos'] ?? array(), 'media_id' ), 'a photo that somebody answered for is not asked about again' );
$target = ZRCPT_Houses::target( array( 'address' => '5 Example Lane, Springfield', 'lat' => LAT, 'lng' => -100.0, 'precision' => 'rooftop' ) );
$seen   = ZRCPT_Houses::annotate( array( array( 'id' => 's', 'photos' => array( array( 'media_id' => 1, 'attachment_id' => 901 ), array( 'media_id' => 2, 'attachment_id' => 902 ) ) ) ), $target )[0]['photos'] ?? array();
check( '12 Example Lane, by Riley Example, 2026-03-20' === ( $seen[0]['place']['filed'] ?? '' ) && '' === ( $seen[1]['place']['filed'] ?? '-' ) && 'filed_other' === $seen[0]['place']['status'], 'the picker says who filed a photo, where, and when', $seen );
$wpdb->filed = array();

/* 4. the check of receipts */
$receipt = static function ( int $id, array $att, array $more = array() ): void {
	ZRCPT_Test_WP::post( $id, $more + array( '_source_media_ids' => $att, '_address_short' => "$id Example Lane", '_install_date' => 'March 20th, 2026', '_fb_doc_number' => "INV-$id", '_fb_customer_id' => '501' ), array( 'post_type' => 'zrcpt_receipt', 'post_date' => '2026-03-20 10:00:00' ) );
	ZRCPT_Test_WP::$meta[ $id ]['_fb_doc_numbers'] = "INV-$id";
};
ZDZ_User_Media::$rows = array( $photo( 1, 10 ), $photo( 2, 11 ), $photo( 3, 5000 ), $photo( 4, 10, array( 'source_app' => 'receipts', 'source_ref' => 'customer:501' ) ) );
$receipt( 201, array( 901, 903 ) );
$receipt( 202, array( 903 ) );
$receipt( 203, array(), array( ZRCPT_Receipt::BEFORE_META => array( 902 ) ) );
$receipt( 204, array( 904 ) );
$receipt( 205, array() );
$row = ZRCPT_Photo_Check::look( 201 );
check( is_array( $row ) && false === $row['unread'] && array( 'which_house' => 1 ) === $row['counts'] && array( 901 => 'which_house' ) === $row['found'] && 2 === $row['photos'], 'a receipt with a photo between two houses is listed, with that photo', $row );
check( array( 'House job:1', 'House job:2' ) === $row['near'] && false === $row['located'] && null === $row['checked'], 'with the houses near it', $row );
check( null === ZRCPT_Photo_Check::look( 202 ) && null === ZRCPT_Photo_Check::look( 205 ), 'one with nothing in question is not' );
check( array( 902 => 'which_house' ) === ( ZRCPT_Photo_Check::look( 203 )['found'] ?? null ), 'its before photos are looked at too' );
check( null === ZRCPT_Photo_Check::look( 204 ), 'a photo uploaded for this very customer is that person\'s word, as when a receipt is made' );
$wpdb->away = true;
check( true === ( ZRCPT_Photo_Check::look( 201 )['unread'] ?? null ), 'one that could not be read says so; it is never passed over as correct' );
$wpdb->away = false;
check( ZRCPT_Photo_Check::mark( 201, $row['mark'], 7 ) && 7 === ZRCPT_Photo_Check::look( 201 )['checked']['by'], '"Checked: correct" keeps who looked' );
$houses[] = $house( 'job:3', 25 );
ZRCPT_Houses::flush_memo();
check( null === ZRCPT_Photo_Check::look( 201 )['checked'], 'another neighbour is a new finding: listed again' );
array_pop( $houses );
ZRCPT_Houses::flush_memo();
check( ZRCPT_Photo_Check::mark( 201, '', 7 ) && null === ZRCPT_Photo_Check::look( 201 )['checked'], 'Undo' );
check( ! ZRCPT_Photo_Check::mark( 201, 'abc', 7 ) && ! ZRCPT_Photo_Check::mark( 999, $row['mark'], 7 ), 'only for a receipt, and only with findings' );
$press = static function ( int $uid, array $more = array() ) use ( $row ): string {
	ZRCPT_Test_WP::$uid = $uid;
	$_POST = $more + array( 'post_id' => '201', 'mark' => $row['mark'], '_wpnonce' => 'nonce', 'offset' => '20' );
	try { ZRCPT_Photo_Check::handle(); } catch ( ZRCPT_Test_Die $e ) { return $e->getMessage(); }
	return '';
};
check( 'You are not allowed to do that.' === $press( 9 ) && '' === (string) get_post_meta( 201, ZRCPT_Photo_Check::META, true ), 'not for everybody' );
$to = $press( 7 );
check( 0 === strpos( $to, 'redirect:' ) && false !== strpos( $to, 'offset=20' ) && '#zrcpt-r-201' === substr( $to, -12 ) && is_array( get_post_meta( 201, ZRCPT_Photo_Check::META, true ) ), 'an administrator, and back to the same row', $to );
ZRCPT_Test_WP::$nonce_ok = false;
check( 'You are not allowed to do that.' === $press( 7, array( 'undo' => '1' ) ) && is_array( get_post_meta( 201, ZRCPT_Photo_Check::META, true ) ), 'and only from the page' );
ob_start();
ZRCPT_Photo_Check::render();
$shown = (string) ob_get_clean();
check( false !== strpos( $shown, 'Check the newest 20 receipts' ) && false === strpos( $shown, '201 Example Lane' ), 'the page looks at nothing until it is asked to' );
ZRCPT_Test_WP::$nonce_ok = true;
$_GET = array( '_wpnonce' => 'nonce' );
ob_start();
ZRCPT_Photo_Check::render();
$shown = (string) ob_get_clean();
check( 1 === preg_match( '/Receipts looked at: 5\. To look at: 1\. Checked already: 1\./', $shown ), 'then it says how many', substr( $shown, 0, 900 ) );
check( false !== strpos( $shown, '1 could be of another house' ) && false !== strpos( $shown, 'zdz_media=1&' ) && false !== strpos( $shown, 'zdz_media=902&' ) && 1 === preg_match( '/Riley Example, \d{4}-\d\d-\d\d/', $shown ) && false !== strpos( $shown, 'Checked: correct' ) && false !== strpos( $shown, '>Undo<' ), 'with the photos, the button, and who has looked', $shown );
$GLOBALS['zrcpt_test_menus'] = array();
ZRCPT_Photo_Check::menu();
ZRCPT_Test_WP::$user_meta[7]['zdz_privacy_view'] = '1';
ZRCPT_Photo_Check::menu();
check( array( 'zrcpt-photo-check' ) === $GLOBALS['zrcpt_test_menus'], 'it is in the menu, but not of an account in Privacy View' );
check( 'You are not allowed to do that.' === $press( 7, array( 'undo' => '1' ) ), 'which cannot use it either' );

finish();
