<?php
/**
 * ZEST_Paper_Upload - a photo of the signature page, taken or chosen right on the "Signed on paper" sheet.
 *
 *   zest_paper_upload { id, photo (file), date }   kept as the person's own private photo in Media, and given back as
 *                                                  zest_paper_photos gives one: { photo: { id, thumb, thumb2, when } }
 *
 * Refused before anything is kept: an agreement this person may not record a paper signing on now, no whole file, one over
 * MAX_BYTES, one that is no picture, and one whose own date (EXIF) is before the day the customer signed: a signature
 * cannot be photographed before it exists. The file never keeps its own name, which may name the customer.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Paper_Upload {

	const MAX_BYTES = 26214400;   // 25 MB
	const PICTURES  = array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'heic' => 'image/heic', 'heif' => 'image/heif' );

	/** @var callable|null tests: ( path ) => was it uploaded with this request */
	public static $arrived = null;

	public static function init(): void {
		add_action( 'wp_ajax_zest_paper_upload', array( __CLASS__, 'ajax_upload' ) );
	}

	/** Why this file cannot be a photo of the signature page of $date, or ''. */
	public static function refusal( array $f, string $date ): string {
		$tmp = is_string( $f['tmp_name'] ?? null ) ? $f['tmp_name'] : '';
		$in  = is_callable( self::$arrived ) ? (bool) call_user_func( self::$arrived, $tmp ) : ( '' !== $tmp && is_uploaded_file( $tmp ) );
		if ( UPLOAD_ERR_OK !== (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE ) || ! $in || (int) ( $f['size'] ?? 0 ) <= 0 ) {
			return __( 'The photo did not arrive whole. Choose it again.', 'zorderz' );
		}
		if ( (int) $f['size'] > self::MAX_BYTES ) {
			return __( 'That photo is too large (25 MB at most).', 'zorderz' );
		}
		$type = wp_check_filetype( is_string( $f['name'] ?? null ) ? $f['name'] : '', self::PICTURES );
		if ( empty( $type['type'] ) ) {
			return __( 'That file is not a photo. Only photos of the signature page can be added here.', 'zorderz' );
		}
		$taken = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && is_callable( array( 'ZAGR_Paper', 'file_taken_on' ) ) ? (string) ZAGR_Paper::file_taken_on( $tmp ) : '';
		if ( '' !== $taken && $taken < $date ) {
			/* translators: 1: the day a photo was taken, 2: the day the customer signed */
			return sprintf( __( 'That photo was taken on %1$s, before the day the customer signed (%2$s).', 'zorderz' ), ZEST_Paper_Signing::short_date( $taken ), ZEST_Paper_Signing::short_date( $date ) );
		}
		return '';
	}

	public static function ajax_upload(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$view = ZEST_Paper_Signing::view( (int) $row['id'] );
		if ( ! $view || empty( $view['can'] ) ) {
			wp_send_json_error( array( 'code' => 'not_now', 'message' => __( 'A paper signing cannot be recorded on this estimate by you now.', 'zorderz' ) ), 403 );
		}
		$f    = isset( $_FILES['photo'] ) && is_array( $_FILES['photo'] ) ? $_FILES['photo'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- each part is checked in refusal(); nonce verified in ZEST_Access::load_owned() above
		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		$no   = self::refusal( $f, $date );
		if ( '' !== $no ) {
			wp_send_json_error( array( 'code' => 'photo', 'message' => $no ) );
		}
		if ( ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'save' ) ) {
			wp_send_json_error( array( 'code' => 'store', 'message' => __( 'Photos cannot be kept on this site just now.', 'zorderz' ) ) );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$att = media_handle_upload( 'photo', 0, zdz_team_file_post( array( 'post_title' => __( 'Signature page', 'zorderz' ) ) ), zdz_team_file_overrides( array( 'mimes' => self::PICTURES ) ) );
		if ( is_wp_error( $att ) ) {
			wp_send_json_error( array( 'code' => 'photo', 'message' => __( 'The photo could not be kept. Send a JPEG or a PNG.', 'zorderz' ) ) );
		}
		$url   = (string) wp_get_attachment_url( $att );
		$thumb = (string) wp_get_attachment_image_url( $att, 'medium' );
		$m     = ZDZ_User_Media::save( array(
			'user_id'          => $uid,
			'file_url'         => $url,
			'thumbnail_url'    => '' !== $thumb ? $thumb : $url,
			'wp_attachment_id' => $att,
			'filename'         => wp_basename( $url ),
			'media_type'       => 'photo',
			'source_app'       => ZEST_APP_ID,
			'source_ref'       => 'paper:' . (int) $row['id'] . ':' . $att,
			'title'            => __( 'Signature page', 'zorderz' ),
			'privacy'          => 'private',
		) );
		$mine = is_array( $m ) && (int) ( $m['id'] ?? 0 ) > 0 ? ZEST_Paper_Signing::photos( $uid, array( (int) $m['id'] ) ) : array();
		if ( ! $mine ) {
			wp_send_json_error( array( 'code' => 'store', 'message' => __( 'The photo could not be kept. Try again.', 'zorderz' ) ) );
		}
		wp_send_json_success( array( 'photo' => $mine[0] ) );
	}
}
