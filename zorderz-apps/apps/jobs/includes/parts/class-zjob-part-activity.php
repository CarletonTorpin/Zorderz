<?php
/**
 * ZJOB_Part_Activity — "what did somebody just add?": the newest photos and papers of the media library, who added each,
 * when, and which Project it is of.
 *
 * WHO SEES WHAT is the media library's own rule, asked and never repeated (ZDZ_User_Media): somebody who may see other
 * people's media sees everybody's, and may look at one person's; everybody else sees their own. The addresses are the
 * library's, too. Never on the shared device, never in Privacy View.
 *
 * WHICH PROJECT is only said where something ties the photo to it (ZJOB_Photo_Relevance::links(): somebody put it there, it
 * is on a job of it, it was added to its estimate, an app that owns it says so, or it was taken at that house), and only to
 * somebody who may open that Project. A guess is no tie. Without one, the photo simply opens.
 *
 * It reads and writes nothing.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Activity {

	const LIMIT  = 30;
	const PEOPLE = 40;

	public static function init(): void {
		ZJOB_Project_Parts::add( 'activity', array() ); // it stands over the list, not on a Project
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_action( 'wp_ajax_zjob_recent_activity', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
	}

	/** { items, people (who else may be chosen; empty for somebody who sees their own), who, title, more }. */
	public static function recent( int $viewer, int $only = 0, int $offset = 0 ): array {
		$out = array( 'items' => array(), 'people' => array(), 'who' => 0, 'title' => __( 'What you added', 'zorderz' ), 'more' => false );
		if ( $viewer <= 0 || ! class_exists( 'ZDZ_User_Media' ) ) {
			return $out;
		}
		$all  = ZDZ_User_Media::viewer_can_view_others( $viewer );
		$only = $all ? max( 0, $only ) : $viewer;
		$ask  = array( 'limit' => self::LIMIT + 1, 'offset' => max( 0, $offset ), 'order' => 'DESC' );
		$rows = $only > 0 ? ZDZ_User_Media::get_user_media( $only, $ask ) : ZDZ_User_Media::get_all_media( $ask );
		$rows = array_values( array_filter( (array) $rows, 'is_array' ) );

		$out['more']  = count( $rows ) > self::LIMIT;
		$out['who']   = $all ? $only : 0;
		$out['title'] = ! $all || $only === $viewer ? $out['title'] : ( $only > 0 ? ZJOB_Projects_Ajax::person( $only ) : __( 'Everyone', 'zorderz' ) );
		$rows         = array_slice( $rows, 0, self::LIMIT );
		$of           = self::projects_of( array_map( 'intval', array_column( $rows, 'id' ) ), $viewer );
		$apps         = self::app_names();
		foreach ( $rows as $r ) {
			$id             = (int) $r['id'];
			$app            = (string) ( $r['source_app'] ?? '' );
			$out['items'][] = array(
				'media_id'     => $id,
				'url'          => (string) ( $r['file_url'] ?? '' ),
				'thumb_url'    => (string) ( ! empty( $r['thumbnail_url'] ) ? $r['thumbnail_url'] : ( $r['file_url'] ?? '' ) ),
				'title'        => self::plain( (string) ( $r['title'] ?? '' ) ),
				'doc'          => ZJOB_Project_Photos::is_document( $r ),
				'type'         => 'video' === (string) ( $r['media_type'] ?? '' ) ? 'video' : 'photo',
				'source'       => $app,
				'app'          => $apps[ $app ] ?? '',
				'photographer' => ZJOB_Projects_Ajax::person( (int) ( $r['user_id'] ?? 0 ) ),
				'captured_at'  => (string) ( ! empty( $r['captured_at'] ) ? $r['captured_at'] : ( $r['created_at'] ?? '' ) ),
				'projects'     => $of[ $id ] ?? array(),
			);
		}
		$out['people'] = $all ? self::people() : array();
		return $out;
	}

	private static function plain( string $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES, 'UTF-8' ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, 160 ) : substr( $s, 0, 160 );
	}

	/** The Projects these photos are tied to, for those this person may open: photo id => [ { id, code, street } ]. */
	private static function projects_of( array $ids, int $viewer ): array {
		$out   = array();
		$links = $ids && class_exists( 'ZJOB_Photo_Relevance' ) ? ZJOB_Photo_Relevance::links( $ids ) : array();
		$pids  = array();
		foreach ( is_array( $links ) ? $links : array() as $id => $l ) {
			foreach ( empty( $l['guess'] ) ? array_filter( array_merge( $l['projects'], array( (string) $l['home'] ) ), 'strlen' ) : array() as $pid ) {
				$pids[ $pid ][] = (int) $id;
			}
		}
		foreach ( $pids ? (array) Zjob_Project::brief( array_map( 'strval', array_keys( $pids ) ) ) : array() as $pid => $p ) {
			if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $viewer, $p ) ) {
				continue;
			}
			$say = array( 'id' => (string) $pid, 'code' => (string) $p['human_code'], 'street' => ZJOB_Installs::street_line( Zjob_Project::customer_facts( (string) $pid )['address'] ) );
			foreach ( array_unique( $pids[ $pid ] ) as $id ) {
				$out[ $id ][] = $say;
			}
		}
		return $out;
	}

	/** What the apps that add photos are called here. */
	private static function app_names(): array {
		return array(
			'zdz-camera'       => __( 'Camera', 'zorderz' ),
			'estimate-creator' => __( 'Estimate', 'zorderz' ),
			'zdz-sketch-pad'   => __( 'Sketch', 'zorderz' ),
			'zdz-media'        => __( 'Media', 'zorderz' ),
			'receipts'         => __( 'Receipt', 'zorderz' ),
			'jobs'             => __( 'Job', 'zorderz' ),
			'doorhangers'      => __( 'Doorhangers', 'zorderz' ),
			'zdz-route-planner' => __( 'Route Planner', 'zorderz' ),
		);
	}

	/** Whoever added something, the latest first: [ { id, name, n } ]. */
	private static function people(): array {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, COUNT(*) AS n, MAX(created_at) AS last_at FROM {$wpdb->prefix}zdz_user_media WHERE user_id > 0 GROUP BY user_id ORDER BY last_at DESC LIMIT %d", self::PEOPLE ), ARRAY_A ) as $r ) {
			$name = ZJOB_Projects_Ajax::person( (int) $r['user_id'] );
			if ( '' !== $name ) {
				$out[] = array( 'id' => (int) $r['user_id'], 'name' => $name, 'n' => (int) $r['n'] );
			}
		}
		return $out;
	}

	/** POST zjob_recent_activity { nonce, user, offset }. */
	public static function ajax(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This action is not available on the shared device.', 'zorderz' ) ), 403 );
		}
		if ( ZJOB_Privacy_View::on() || ( class_exists( 'ZDZ_Plugin_API' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		$out = self::recent( $uid, isset( $_POST['user'] ) ? (int) $_POST['user'] : 0, isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0 );
		wp_send_json_success( class_exists( 'ZJOB_Sealed' ) ? ZJOB_Sealed::deep( $out ) : $out );
	}

	public static function words( $words ): array {
		return array(
			'actOpen'  => __( 'Recent activity', 'zorderz' ),
			'actWho'   => __( 'Show', 'zorderz' ),
			'actAll'   => __( 'Everyone', 'zorderz' ),
			'actNone'  => __( 'Nothing has been added yet.', 'zorderz' ),
			'actLoad'  => __( 'Loading.', 'zorderz' ),
			'actFail'  => __( 'That could not be read just now. Try again.', 'zorderz' ),
			'actMore'  => __( 'Show more', 'zorderz' ),
			'actPhoto' => __( 'Photo', 'zorderz' ),
			'actDoc'   => __( 'Document', 'zorderz' ),
		) + (array) $words;
	}
}
