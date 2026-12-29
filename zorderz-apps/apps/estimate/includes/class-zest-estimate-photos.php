<?php
/**
 * ZEST_Estimate_Photos - the photos an estimate was read from stay with it.
 *
 * A photo of a handwritten note is kept as the person's own private photo when it is sent to the reader
 * (ZEST_Background::ajax_photo()). Once an estimate is made from it, or changed by it, the photo is that estimate's: it carries
 * the estimate's number and the place of its address in Media, its id stands on the estimate's row (image_url: "media:12,15"),
 * and the estimate's sheet shows it (filter zest_estimate_photos). For a business that wants it (ZEST_Crm_Keep::photos()) the
 * lead in the CRM gets a link to each, and the team may open them.
 *
 * An address that a request names is taken only when that very person stored the file (mine()): nobody's estimate ever points
 * at somebody else's photo.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Estimate_Photos {

	const MOST  = 20;          // photos of one estimate
	const ON_ROW = 'media:';   // how the row's image_url begins when it holds ids

	public static function init(): void {
		add_filter( 'zest_estimate_photos', array( __CLASS__, 'of_estimate' ), 10, 3 );
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_user_media';
	}

	/** Of these addresses, the files this person stored: address => { id, att }, id 0 for a file that Media has no row for. */
	public static function mine( array $urls, int $uid ): array {
		global $wpdb;
		$out = array();
		foreach ( array_slice( array_unique( array_filter( array_map( 'esc_url_raw', array_filter( $urls, 'is_scalar' ) ), 'strlen' ) ), 0, self::MOST ) as $url ) {
			$r = $uid > 0 && class_exists( 'ZDZ_User_Media' ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, wp_attachment_id FROM ' . self::table() . ' WHERE user_id = %d AND file_url = %s ORDER BY id DESC LIMIT 1', $uid, $url ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the theme's own table, $wpdb->prefix plus a fixed name
			if ( is_array( $r ) ) {
				$out[ $url ] = array( 'id' => (int) $r['id'], 'att' => (int) $r['wp_attachment_id'] );
				continue;
			}
			$att  = $uid > 0 && function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( $url ) : 0;
			$post = $att > 0 ? get_post( $att ) : null;
			if ( $post && (int) $post->post_author === $uid ) {
				$out[ $url ] = array( 'id' => 0, 'att' => $att );
			}
		}
		return $out;
	}

	/** The photos somebody wants read, each once: null when one of them is not theirs, for what is written on a photo is read out to them. */
	public static function to_read( array $urls, int $uid ): ?array {
		$urls = array_values( array_filter( $urls, static function ( $u ) { return '' !== $u && null !== $u; } ) );
		if ( count( $urls ) !== count( array_filter( $urls, 'is_string' ) ) ) {
			return null;
		}
		$urls = array_values( array_unique( array_map( 'esc_url_raw', $urls ) ) );
		$mine = array();
		foreach ( array_chunk( $urls, self::MOST ) as $some ) {
			$mine = array_merge( $mine, array_map( 'strval', array_keys( self::mine( $some, $uid ) ) ) );
		}
		return array_diff( $urls, $mine ) ? null : $urls;
	}

	/** What is said then. */
	public static function not_theirs(): string {
		return __( 'One of the photos is not one you added, so nothing was read. Add the photo again, then try again.', 'zorderz' );
	}

	/**
	 * One photo is an estimate's now: a row in Media under the estimate's number, with its place, in place of the row it had
	 * while it was only on its way to the reader. The row's id, 0 when it could not be kept.
	 *
	 * @param array $its { id, att } as mine() gives it
	 */
	public static function keep_one( string $url, array $its, string $ref, string $number, ?float $lat, ?float $lng, int $uid, int $nth = 1 ): int {
		$had = ZDZ_User_Media::get_by_source_ref( $uid, $ref );
		if ( $had ) {
			return (int) $had['id'];
		}
		$row = ZDZ_User_Media::save( array(
			'user_id'          => $uid,
			'file_url'         => $url,
			'wp_attachment_id' => (int) $its['att'],
			'media_type'       => 'photo',
			'source_app'       => ZEST_APP_ID,
			'source_ref'       => $ref,
			/* translators: 1: an estimate's number, 2: 1 for its first photo, 2 for the next */
			'title'            => '' !== trim( $number ) ? sprintf( __( 'Estimate #%1$s, photo %2$d', 'zorderz' ), $number, $nth ) : __( 'Photo of an estimate', 'zorderz' ),
			'privacy'          => ZEST_Crm_Keep::photos() ? 'team' : 'private',
			'gps_lat'          => $lat,
			'gps_lng'          => $lng,
		) );
		$id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
		if ( $id > 0 && (int) $its['id'] > 0 ) {
			self::drop_note_row( (int) $its['id'], $uid );
		}
		return $id;
	}

	/** The row a photo had while it was only a note on its way: gone, the file stays. A row of anything else is left. */
	private static function drop_note_row( int $id, int $uid ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE id = %d AND user_id = %d AND source_app = %s AND source_ref LIKE %s", $id, $uid, sanitize_key( ZEST_APP_ID ), $wpdb->esc_like( 'est-note:' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above
	}

	/** Their ids go on the estimate's row, beside those that are there. */
	public static function on_row( int $row_id, array $ids ): void {
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( $row_id <= 0 || ! $ids ) {
			return;
		}
		global $wpdb;
		$t   = ZEST_DB::estimates_table();
		$had = (string) $wpdb->get_var( $wpdb->prepare( "SELECT image_url FROM {$t} WHERE id = %d", $row_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table
		if ( '' !== $had && 0 !== strpos( $had, self::ON_ROW ) ) {
			return;   // an address stands there
		}
		$all = array_slice( array_values( array_unique( array_merge( self::ids( $had ), $ids ) ) ), 0, self::MOST );
		$wpdb->update( $t, array( 'image_url' => self::ON_ROW . implode( ',', $all ) ), array( 'id' => $row_id ) );
	}

	/** The ids a row's image_url holds. */
	public static function ids( string $v ): array {
		return 0 === strpos( $v, self::ON_ROW ) ? array_values( array_filter( array_map( 'intval', explode( ',', substr( $v, strlen( self::ON_ROW ) ) ) ) ) ) : array();
	}

	/** Filter zest_estimate_photos: { thumb, full } of each photo of this estimate that the person may see. */
	public static function of_estimate( $photos, $row, $uid = 0 ): array {
		$photos = is_array( $photos ) ? $photos : array();
		foreach ( is_array( $row ) && class_exists( 'ZDZ_User_Media' ) ? self::ids( (string) ( $row['image_url'] ?? '' ) ) : array() as $id ) {
			$m = ZDZ_User_Media::get_by_id( $id );
			if ( $m && ZDZ_User_Media::may_see_photo( (int) $uid, $m ) ) {
				$photos[] = array( 'thumb' => (string) $m['thumbnail_url'], 'full' => (string) $m['file_url'] );
			}
		}
		return $photos;
	}

	/** The links a lead's note carries: of photos the team may open, and only where the business wants them there. */
	public static function links( array $ids ): array {
		$out = array();
		foreach ( ZEST_Crm_Keep::photos() && class_exists( 'ZDZ_User_Media' ) ? $ids : array() as $id ) {
			$m = ZDZ_User_Media::get_by_id( (int) $id );
			if ( $m && 'private' !== (string) $m['privacy'] ) {
				$out[] = (string) $m['file_url'];
			}
		}
		return $out;
	}
}
