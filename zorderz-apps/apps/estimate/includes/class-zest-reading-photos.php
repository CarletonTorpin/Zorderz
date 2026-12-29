<?php
/**
 * ZEST_Reading_Photos - the photos sent with several estimates at once (many.js).
 *
 * They arrive together and belong to nobody yet: each reading of the group knows them all (its context's `pool`) and the ones
 * the person gave it by tapping (`given`). Given photos stay with the estimate that is made from the reading. One photo can be
 * given to two estimates. Nothing on them is read before the person asks for it: what is written on one house's note never
 * lands on another house's estimate by itself.
 *
 *   zest_reading_photos { job, photos[], read }   the photos of this reading, all of them, in place of what was given before;
 *                                                 read: '1' reads the words once more together with these photos. When they
 *                                                 cannot be read, the reading that was there stands, and says so
 *
 * An address is taken only when this person stored the file (ZEST_Estimate_Photos::mine()) and it came with this group.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Reading_Photos {

	/** What pool() found, once a request: group => [ { url, thumb, gone } ]. */
	private static $pools = array();

	public static function init(): void {
		add_action( 'wp_ajax_zest_reading_photos', array( __CLASS__, 'ajax_give' ) );
	}

	/** The addresses posted under $field that are this person's own photos. */
	private static function posted( string $field, int $uid ): array {
		$urls = isset( $_POST[ $field ] ) ? array_map( 'esc_url_raw', array_filter( (array) wp_unslash( $_POST[ $field ] ), 'is_scalar' ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each caller checked the nonce first; every address goes through esc_url_raw(), and only the person's own photos are kept
		return $urls ? array_map( 'strval', array_keys( ZEST_Estimate_Photos::mine( $urls, $uid ) ) ) : array();
	}

	/** For the context of a reading that is one of several: { pool }, or nothing. */
	public static function sent_along( int $uid ): array {
		$pool = self::posted( 'pool', $uid );
		return $pool ? array( 'pool' => $pool ) : array();
	}

	private static function of( array $ctx, string $what ): array {
		return array_values( array_filter( (array) ( $ctx[ $what ] ?? array() ), 'is_string' ) );
	}

	/** Has this reading photos to choose from? */
	public static function any( array $ctx ): bool {
		return array() !== self::of( $ctx, 'pool' );
	}

	/** The photos this reading was given, of those it can have. */
	public static function given( array $ctx ): array {
		return array_values( array_intersect( self::of( $ctx, 'given' ), self::of( $ctx, 'pool' ) ) );
	}

	/** For its card: { pool: [ { url, thumb, gone } ], given: [ url ], read: [ url ], the photos its lines were read from }; nothing where it was sent without photos. */
	public static function for_card( array $ctx, array $read, int $uid ): array {
		return self::any( $ctx ) ? array( 'pool' => self::pool( $ctx, $uid ), 'given' => self::given( $ctx ), 'read' => array_values( array_filter( $read, 'is_string' ) ) ) : array();
	}

	/** The group's photos, each with a small picture that asks who looks; gone: it is on an estimate that was made already. */
	private static function pool( array $ctx, int $uid ): array {
		$urls = self::of( $ctx, 'pool' );
		$key  = $uid . '|' . (string) ( $ctx['group'] ?? '' ) . '|' . md5( implode( '|', $urls ) );
		if ( ! isset( self::$pools[ $key ] ) ) {
			$used = self::on_made( (string) ( $ctx['group'] ?? '' ), $uid );
			$out  = array();
			foreach ( ZEST_Estimate_Photos::mine( $urls, $uid ) as $url => $its ) {
				$m     = $its['id'] > 0 ? ZDZ_User_Media::get_by_id( $its['id'] ) : null;
				$out[] = array( 'url' => (string) $url, 'thumb' => is_array( $m ) && '' !== (string) ( $m['thumbnail_url'] ?? '' ) ? (string) $m['thumbnail_url'] : (string) $url, 'gone' => in_array( (string) $url, $used, true ) );
			}
			self::$pools[ $key ] = $out;
		}
		return self::$pools[ $key ];
	}

	/** The photos given to readings of this group that are estimates now. */
	private static function on_made( string $group, int $uid ): array {
		if ( ! preg_match( '/\A[a-f0-9]{8,40}\z/', $group ) ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT context_json FROM ' . ZEST_DB::jobs_table() . " WHERE user_id = %d AND status = 'used' AND context_json LIKE %s", $uid, '%' . $wpdb->esc_like( '"group":"' . $group . '"' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $json ) {
			$ctx = json_decode( (string) $json, true );
			$out = array_merge( $out, is_array( $ctx ) ? self::given( $ctx ) : array() );
		}
		return array_values( array_unique( $out ) );
	}

	/** A finished reading as it is opened: the photos it was given go on with its estimate. */
	public static function on_result( array $result, array $ctx ): array {
		if ( self::any( $ctx ) && is_array( $result['estimate'] ?? null ) ) {
			$result['estimate']['image_urls'] = self::given( $ctx );
		}
		return $result;
	}

	/**
	 * The words were read once more with their photos, and that failed: the reading that was there before, with the reason among
	 * its warnings. null: there is none to go back to.
	 */
	public static function before( array $row, array $ctx, string $why ): ?array {
		$had = self::any( $ctx ) ? json_decode( (string) ( $row['result_json'] ?? '' ), true ) : null;
		if ( ! is_array( $had ) || empty( $had['ok'] ) || ! is_array( $had['estimate'] ?? null ) ) {
			return null;
		}
		/* translators: %s: why it failed */
		$had['warnings'] = array_values( array_unique( array_merge( array_filter( (array) ( $had['warnings'] ?? array() ), 'is_string' ), array( trim( sprintf( __( 'The photos could not be read, so this is still what your words say. %s', 'zorderz' ), $why ) ) ) ) ) );
		return $had;
	}

	public static function ajax_give(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		$job  = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard() above
		$read = isset( $_POST['read'] ) && '1' === $_POST['read']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		$row  = ZEST_Readings::one( $job, $uid );
		$ctx  = $row ? json_decode( (string) $row['context_json'], true ) : null;
		if ( ! is_array( $ctx ) || ! self::any( $ctx ) || ! in_array( $row['status'], $read ? array( 'done' ) : array( 'queued', 'running', 'done', 'error' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'That reading is not here any more.', 'zorderz' ) ) );
		}
		$ctx['given'] = array_values( array_intersect( self::posted( 'photos', $uid ), self::of( $ctx, 'pool' ) ) );
		if ( $read && ( ! $ctx['given'] || ! ZEST_Background::reads() ) ) {
			wp_send_json_error( array( 'message' => $ctx['given'] ? __( 'Photos are read by the Ai, and it is not set up on this site. Type the items instead.', 'zorderz' ) : __( 'Give it a photo first.', 'zorderz' ) ) );
		}
		if ( ! ZEST_Readings::keep_photos( $job, $uid, $ctx, $read ) ) {
			wp_send_json_error( array( 'message' => __( 'That could not be kept on the site just now. Tap again in a moment.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'given' => $ctx['given'] ) );
	}
}
