<?php
/**
 * Receipts: "Is there a receipt for this work?", as other apps ask it (the filter zrcpt_receipt_for, ZRCPT_Receipt_For).
 *
 *   - by the invoices a receipt was made from, an approved one before a draft;
 *   - never another customer's: an estimate can have the same number as somebody else's invoice;
 *   - what it says of the receipt: approved now, approved or sent once, its day, and who;
 *   - what is already answered stays, and nothing is written.
 *
 * Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';

/** Jobs: what the app says of a job, and of a Project's invoices. */
class ZJOB_Handoff { public static $jobs = array(); public static function get( $id ) { return self::$jobs[ $id ] ?? null; } }
class Zdz_Flow_Refs { public static $of = array(); public static function get( $system, $entity, $ref ) { return self::$of[ $system . ':' . $ref ] ?? null; } }
class ZJOB_Project_Refs {
	public static $invoices = array();
	public static function all( $project, $ns ) { return 'invoice' === $ns ? ( self::$invoices[ $project ] ?? array() ) : array(); }
	public static function project_for( $ns, $id ) { return ''; }
}
/** Estimates: whose estimate a number is. */
class ZEST_Access { public static $rows = array(); public static function row_by_number( $n ) { return self::$rows[ $n ] ?? null; } }

/** The two tables behind the one statement. */
$wpdb = new class() {
	public $prefix     = 'wp_';
	public $posts      = 'wp_posts';
	public $postmeta   = 'wp_postmeta';
	public $last_error = '';
	public $asked      = 0;
	public function prepare( $q, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? $a[0] : $a;
		return preg_replace_callback( '/%[ds]/', static function () use ( &$a ) { return "'" . addslashes( (string) array_shift( $a ) ) . "'"; }, $q );
	}
	public function get_results( $q, $as = null ) {
		$this->asked++;
		preg_match( "/post_type = '([^']+)' AND p.post_status IN \(([^)]*)\)/", $q, $p );
		preg_match( '/n.meta_value IN \((.*?)\) ORDER BY p.ID DESC/', $q, $v );
		$list = static function ( string $s ): array { return array_map( static function ( $x ) { return strtolower( stripslashes( trim( $x, "' " ) ) ); }, explode( ',', $s ) ); };
		$rows = array();
		foreach ( ZRCPT_Test_WP::$posts as $id => $post ) {
			if ( $post->post_type !== $p[1] || ! in_array( $post->post_status, $list( $p[2] ), true ) ) { continue; }
			foreach ( array( '_fb_doc_numbers', '_fb_doc_number' ) as $key ) {
				foreach ( get_post_meta( $id, $key, false ) as $n ) {
					if ( in_array( strtolower( (string) $n ), $list( $v[1] ), true ) ) { $rows[] = array( 'id' => (string) $id, 'number' => (string) $n ); }
				}
			}
		}
		usort( $rows, static function ( $a, $b ) { return $b['id'] <=> $a['id']; } );
		return $rows;
	}
};
require $root . '/zorderz-apps/apps/receipts/app.php';

$ask     = static function ( array $numbers, array $jobs = array(), $given = null ) { ZRCPT_Houses::flush_memo(); return apply_filters( 'zrcpt_receipt_for', $given, $numbers, $jobs ); };
$receipt = static function ( int $id, array $numbers, array $meta = array(), array $fields = array() ): void {
	ZRCPT_Test_WP::post( $id, $meta + array( '_fb_doc_numbers' => array( '__many' => $numbers ), '_fb_doc_number' => $numbers[0], '_fb_numbers_whole' => '1', '_install_date' => 'March 4th, 2026', '_address_full' => '12 Example Lane, Springfield, 11111', '_fb_customer_id' => '501', '_created_by' => 9 ), $fields + array( 'post_type' => 'zrcpt_receipt' ) );
};
$job = static function ( int $id, string $address, string $project = '' ): void { ZJOB_Handoff::$jobs[ $id ] = array( 'id' => $id, 'customer_address' => $address ); if ( '' !== $project ) { Zdz_Flow_Refs::$of[ 'job:' . $id ] = $project; } };

/* ---------------------------------------------------------------- by its invoices */
$receipt( 101, array( '1001', 'INV-1002' ) );
$receipt( 102, array( '1003' ), array( '_approved_at' => '2026-03-05 08:00:00', '_approved_by_user_id' => 7, '_install_date' => '4th March 2026' ) );
$receipt( 103, array( '1004' ), array(), array( 'post_status' => 'trash' ) );
$receipt( 104, array( '1005' ), array(), array( 'post_type' => 'zrcpt_receipt_test' ) );
$was = serialize( ZRCPT_Test_WP::$meta );
check( array( 'id' => 101, 'approved' => false, 'signed' => false, 'day' => '2026-03-04', 'by' => 9 ) === $ask( array( '1001' ) ), 'a draft: nobody has approved it, and its maker is named', $ask( array( '1001' ) ) );
check( 101 === ( $ask( array( '#inv-1002' ) )['id'] ?? 0 ) && 101 === ( $ask( array( '9', 'INV-1002' ) )['id'] ?? 0 ), 'by any of its invoices, among other numbers' );
check( array( 'id' => 102, 'approved' => true, 'signed' => true, 'day' => '2026-03-04', 'by' => 7 ) === $ask( array( '1003' ) ), 'an approved one: by whom, and the day read whichever way it is printed', $ask( array( '1003' ) ) );
check( 102 === ( $ask( array( '1001', '1003' ) )['id'] ?? 0 ) && 102 === ( $ask( array( '1003', '1001' ) )['id'] ?? 0 ), 'of two, the approved one' );
check( null === $ask( array( '1002' ) ) && null === $ask( array( '100' ) ) && null === $ask( array( '1004' ) ) && null === $ask( array( '1005' ) ), 'never by a part of a number, never a deleted one or a test' );
$before = $wpdb->asked;
check( null === $ask( array() ) && null === $ask( array( '', '#', 'none' ), array( 0, -3 ) ) && $before === $wpdb->asked, 'nothing asked, nothing looked for' );
check( array( 'x' => 1 ) === $ask( array( '1001' ), array(), array( 'x' => 1 ) ), 'what another callback said stays' );
$before = $wpdb->asked;
$ask( array( '1001', '1003', '1004' ) );
check( 1 === $wpdb->asked - $before, 'one statement for all the numbers', $wpdb->asked - $before );

/* ---------------------------------------------------------------- made again since */
$receipt( 110, array( '1010' ), array( '_approval_log' => array( array( 'user_id' => 6, 'at' => 'then' ), array( 'user_id' => 8, 'at' => 'later' ) ) ) );
$receipt( 111, array( '1011' ), array( '_prev_sent_at' => '2026-03-06 08:00:00' ) );
check( array( false, true, 8 ) === array_values( array_intersect_key( $ask( array( '1010' ) ), array( 'approved' => 1, 'signed' => 1, 'by' => 1 ) ) ), 'approved once and made again: not approved now, and the work was done all the same', $ask( array( '1010' ) ) );
check( false === $ask( array( '1011' ) )['approved'] && true === $ask( array( '1011' ) )['signed'], 'and so with one that went to the customer' );
foreach ( array( 'soon' => '', '' => '', 'March 4' => '', '2026-03-04' => '2026-03-04' ) as $printed => $day ) {
	check( $day === ZRCPT_Receipt_For::day( (string) $printed ), "the day \"$printed\"", ZRCPT_Receipt_For::day( (string) $printed ) );
}

/* ---------------------------------------------------------------- whose */
$job( 41, '12 Example Ln, Springfield 11111' );
$job( 42, '200 Sample Road, Springfield, 11111' );
$job( 43, '' );
check( 101 === ( $ask( array( '1001' ), array( 41 ) )['id'] ?? 0 ), 'the job is at the receipt\'s house' );
check( null === $ask( array( '1001' ), array( 42 ) ), 'the job is at another house: the number is an estimate\'s, or somebody else\'s' );
check( 101 === ( $ask( array( '1001' ), array( 42, 41 ) )['id'] ?? 0 ), 'one of its jobs is there' );
check( 101 === ( $ask( array( '1001' ), array( 43 ) )['id'] ?? 0 ) && 101 === ( $ask( array( '1001' ), array( 99 ) )['id'] ?? 0 ), 'a job that says nothing stands in nobody\'s way' );
ZEST_Access::$rows = array( '1001' => array( 'billing_cust_id' => '777' ) );
check( null === $ask( array( '1001' ) ), 'an estimate of another customer has this number: not theirs' );
check( 101 === ( $ask( array( '1001' ), array( 41 ) )['id'] ?? 0 ), 'unless the job is at the house' );
ZEST_Access::$rows['88'] = array( 'billing_cust_id' => '501' );
check( 101 === ( $ask( array( '1001', '88' ) )['id'] ?? 0 ), 'or the work has an estimate of the receipt\'s own customer' );
ZEST_Access::$rows = array();
$receipt( 120, array( '1020' ), array( '_fb_customer_id' => '', '_address_full' => '' , '_address_short' => '12 Example Lane' ) );
check( 120 === ( $ask( array( '1020' ), array( 41 ) )['id'] ?? 0 ) && null === $ask( array( '1020' ), array( 42 ) ), 'an older receipt has its street line only' );

/* ---------------------------------------------------------------- the digits of a number are all an older receipt keeps */
$receipt( 130, array( '2001' ), array( '_fb_numbers_whole' => '' ) );
check( null === $ask( array( 'INV-2001' ) ) && 130 === ( $ask( array( 'INV-2001' ), array( 41 ) )['id'] ?? 0 ) && null === $ask( array( 'INV-2001' ), array( 42 ) ), 'it counts only at the house' );
check( 130 === ( $ask( array( '2001' ) )['id'] ?? 0 ), 'the number itself finds it' );

/* ---------------------------------------------------------------- jobs alone */
$job( 51, '12 Example Lane, Springfield, 11111', '01J8ZQ4T7M0000000000000001' );
ZJOB_Project_Refs::$invoices = array( '01J8ZQ4T7M0000000000000001' => array( '1003' ) );
check( 102 === ( $ask( array(), array( 51 ) )['id'] ?? 0 ) && null === $ask( array(), array( 41 ) ), 'a job\'s Project knows its invoices; a job without one knows none' );

check( $was === serialize( array_intersect_key( ZRCPT_Test_WP::$meta, array_flip( array( 101, 102, 103, 104 ) ) ) ), 'asking writes nothing' );
finish();
