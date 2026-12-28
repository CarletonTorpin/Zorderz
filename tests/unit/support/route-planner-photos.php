<?php
/**
 * The Route Planner's test site with Media's real photo reader on it, its two uses On, and what a page or the reader asks
 * of the logs made from a photo.
 *
 * Every double carries the prefix ZDZ_Test_Rpp_.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/route-planner-logs.php';

if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $uid ) { $GLOBALS['zdz_test_current_user'] = (int) $uid; }
}
if ( defined( 'ZCAM_VERSION' ) && ! defined( 'ZCAM_SEE_LINE' ) ) {
	define( 'ZCAM_SEE_LINE', true );   // another suite loaded the camera: here it is one that shows the reader's line
}
require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/media/inc/class-zml-see.php';

/** What the photo reader and the page ask, as they ask it. */
final class ZDZ_Test_Rpp {

	/** Two looks the reader tells apart: the big trailer by itself, and two plain ones it cannot tell from each other. */
	const LOOKS = array(
		array( 'key' => 'big_look', 'label' => 'The big trailer', 'vehicles' => array( 'big' ), 'words' => array( 'Example Co' ) ),
		array( 'key' => 'plain_look', 'label' => 'A plain trailer', 'vehicles' => array( 'demo', 'old' ), 'words' => array( 'Sample Works' ) ),
	);

	/** The site, with the reader's uses set. */
	public static function open( $at = '2026-01-05 18:00:00', array $uses = array( 'sign' => 'on', 'trailer' => 'on' ) ) {
		ZDZ_Test_Rpl::open( $at );
		$GLOBALS['zdz_test_options']['zrp_db_version'] = ZRP_See::DB;
		$GLOBALS['zdz_test_options']['zml_photo_look'] = array( 'trailers' => self::LOOKS );
		$GLOBALS['zdz_test_options']['zml_see_uses']   = $uses;
		$GLOBALS['zdz_test_options']['zml_see_words']  = array( 'Example Co', 'Sample Works' );
		ZDZ_Test_Rpl::filter( 'zdz_see_act', array( 'ZRP_See', 'on_read' ) );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array(
			'big'  => array( 'name' => 'Big trailer', 'brand' => 'Example Co', 'length_ft' => 20, 'banner' => 'Lamp repair', 'active' => 1 ),
			'demo' => array( 'name' => 'Demo trailer', 'brand' => 'Sample Works', 'active' => 1 ),
			'old'  => array( 'name' => 'Old trailer', 'brand' => 'Sample Works', 'active' => 1 ),
		) );
	}

	/** A photo a person took with a good reading of its place, $minutes from now; its id. */
	public static function photo( $uid, $lat, $lng, $minutes = 0, array $more = array() ) {
		$at = ZRP_Mkt::local( ZRP_Mkt::now() + 60 * $minutes, 'Y-m-d H:i:s' );
		return ZDZ_Test_Rpl::photo( $uid, $lat, $lng, $more + array( 'captured_at' => $at, 'acc' => 6 ) );
	}

	/** The reader read that photo, on its own run with nobody signed in: "did" or "did/why". */
	public static function read( $use, $mid, $uid, $look = '', $words = null ) {
		$mine = ZML_See::trailers()[ $look ] ?? null;
		$was  = get_current_user_id();
		ZDZ_Test_Rpl::be( 0 );
		$r = apply_filters( 'zdz_see_act', null, array(
			'use'           => $use,
			'media'         => $mid,
			'user_id'       => $uid,
			'which_trailer' => $look,
			'words'         => $words ?? ( $mine ? $mine['words'] : array( 'Example Co' ) ),
			'vehicles'      => $mine ? $mine['vehicles'] : array(),
			'trailer_words' => $mine ? ZML_See::trailer_words( $mine ) : array(),
		) );
		if ( 0 !== get_current_user_id() ) {
			throw new RuntimeException( 'the reader\'s run was left signed in as someone' );
		}
		ZDZ_Test_Rpl::be( $was );
		return $r['did'] . ( '' !== $r['why'] ? '/' . $r['why'] : '' );
	}

	/** A yard sign logged at the phone's own reading, with no photo yet: [ log, sign ]. */
	public static function bare_sign( $uid, $lat, $lng ) {
		$pid = ZDZ_Test_Rpl::log( $uid, 'signs' )['id'];
		$r   = ZDZ_Test_Rpl::post( 'rest_sign_nophoto', array( 'id' => $pid, 'lat' => $lat, 'lng' => $lng, 'acc' => 5 ) );
		return array( $pid, $r['sign'] );
	}

	/** A trailer parked and proven by a photo there; the log's id. */
	public static function parked( $uid, $trailer, $lat, $lng, $acc = 6 ) {
		$pid = ZDZ_Test_Rpl::log( $uid, 'trailer', array( 'trailer' => $trailer ) )['id'];
		ZDZ_Test_Rpl::shoot( $uid, $pid, 'trailer_start', $lat, $lng, array( 'acc' => $acc ) );
		return $pid;
	}

	/** Confirm, Not a sign or It wasn't, as the page sends it. */
	public static function seen( $uid, $pid, $do, array $more = array() ) {
		ZDZ_Test_Rpl::be( $uid );
		return self::reply( call_user_func( ZRP_Events::wrap( array( 'ZRP_See', 'rest_seen' ), 'hand', 'seen' ), new WP_REST_Request( array( 'id' => $pid, 'do' => $do ) + $more ) ) );
	}

	/** The question a photo asked, as kept; null for none. */
	public static function question( $mid ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_zrp_asks WHERE media_id = ' . (int) $mid, ARRAY_A ); }

	/** An answer to a photo's question, as the page sends it. */
	public static function answer( $uid, $mid, $do, $trailer = '' ) {
		ZDZ_Test_Rpl::be( $uid );
		return self::reply( call_user_func( ZRP_Events::wrap( array( 'ZRP_See', 'rest_ask' ), 'answer' ), new WP_REST_Request( array( 'id' => (int) ( self::question( $mid )['id'] ?? 0 ), 'do' => $do, 'trailer' => $trailer ) ) ) );
	}

	private static function reply( $r ) { return is_wp_error( $r ) ? $r : $r->get_data(); }

	/** What was said: the line, or "code: words" of a refusal. */
	public static function said( $r ) { return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : (string) $r['line']; }
	public static function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() . ' ' . $r->get_error_data()['status'] : 'ok'; }

	/** A question's state and answer: "used proved". */
	public static function state( $mid ) {
		$q = self::question( $mid );
		return $q ? trim( $q['state'] . ' ' . $q['answer'] ) : '';
	}

	/** The ids of the photos this person is asked about now. */
	public static function asked( $uid ) {
		$ids = array_column( ZRP_See::asks_for( $uid ), 'id' );
		return array_map( function ( $id ) { return (int) $GLOBALS['wpdb']->get_var( 'SELECT media_id FROM wp_zrp_asks WHERE id = ' . (int) $id ); }, $ids );
	}
}
