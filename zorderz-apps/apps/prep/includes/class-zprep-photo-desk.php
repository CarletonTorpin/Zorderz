<?php
/**
 * ZPREP_Photo_Desk — the requests that read a photo:
 *
 *   zprep_internal_photo_read  a handwritten order, for the internal-order form: whoever may make an order
 *                              (ZPREP_Photo_Order::can_make())
 *   zprep_section_transcribe   the measurement sheet of a long run, for its panels: whoever may work that job
 *   zprep_job_photo_read       the sizes of a customer's job (ZPREP_Job_Desk, which hands it to read_order())
 *
 * They answer with what was read and save nothing: the page shows it beside the photo, and the request that saves asks for
 * the person's word that each number was compared. The photo is read (ZPREP_Photo_Reader) and dropped. Never the shared
 * device, and never an account in Privacy View.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Photo_Desk {

	public static function init(): void {
		add_action( 'wp_ajax_zprep_internal_photo_read', array( __CLASS__, 'ajax_order' ) );
		add_action( 'wp_ajax_zprep_section_transcribe', array( __CLASS__, 'ajax_run' ) );
	}

	/** The photos of this request, at most $most; or it ends here with $none, or because nothing on this site reads one. */
	private static function photos( int $most, string $none, string $instead ): array {
		$photos = ZPREP_Photo_Reader::pictures( isset( $_POST['images'] ) ? wp_unslash( $_POST['images'] ) : '', $most ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller's ZPREP_Dashboard::guard() checked the nonce; pictures() keeps only strings that are data: addresses of pictures, and they are never printed or stored.
		if ( ! $photos ) {
			wp_send_json_error( array( 'message' => $none ) );
		}
		if ( ! ZPREP_Photo_Reader::ready() ) {
			wp_send_json_error( array( 'message' => __( 'Reading a photo needs the site’s Ai or a hub of your own, and neither is set up here.', 'zorderz' ) . ' ' . $instead ) );
		}
		return $photos;
	}

	/** A handwritten order -> rows for the form, each with what it was read as and its question. */
	public static function ajax_order(): void {
		ZPREP_Dashboard::guard();
		$uid = (int) get_current_user_id();
		if ( ZPREP_Photo_Order::excluded( $uid ) || ! ZPREP_Photo_Order::can_make( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Orders from a photo are not turned on for your account. An administrator can add you in Prep\'s settings.', 'zorderz' ) ), 403 );
		}
		self::read_order( __( 'Type the order in instead.', 'zorderz' ) );
	}

	/**
	 * Read the photos of this request as a list of pieces, and answer with it. The caller has settled that this person may.
	 *
	 * @param string $instead what to do when it cannot be read.
	 */
	public static function read_order( string $instead ): void {
		$photos = self::photos( ZPREP_Photo_Order::MAX_PHOTOS, __( 'No photo came through, or it was too large. Take it again, or type the sizes.', 'zorderz' ), $instead );
		$read   = ZPREP_Photo_Reader::order( $photos, ZPREP_AI::deadline() );
		if ( null === $read ) {
			wp_send_json_error( array( 'message' => ZPREP_Photo_Reader::failure_message( $instead ) ) );
		}
		if ( ! $read['rows'] ) {
			wp_send_json_error( array( 'message' => __( 'The photo was read, but no pieces with a count were found on it. Check that the whole page is in the photo, or type them.', 'zorderz' ) ) );
		}
		wp_send_json_success( $read + array( 'reader' => ZPREP_Photo_Reader::for_page() ) );
	}

	/** The measurement sheet of one run -> its panels, for the person measuring that job to compare. */
	public static function ajax_run(): void {
		ZPREP_Dashboard::guard();
		if ( ZPREP_Photo_Order::excluded( (int) get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account cannot read a photo here.', 'zorderz' ) ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and app access checked in ZPREP_Dashboard::guard() above
		ZPREP_Dashboard::enforce_job_scope( isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0, isset( $_POST['source_job'] ) ? sanitize_text_field( wp_unslash( $_POST['source_job'] ) ) : '' );
		$about = array(
			'run_length_in' => isset( $_POST['run_length_in'] ) ? (float) $_POST['run_length_in'] : 0,
			'run_height_in' => isset( $_POST['run_height_in'] ) ? (float) $_POST['run_height_in'] : 0,
			'hint'          => isset( $_POST['hint'] ) ? sanitize_textarea_field( wp_unslash( $_POST['hint'] ) ) : '',
		);
		// phpcs:enable
		$instead = __( 'Type the measurements instead.', 'zorderz' );
		$photos  = self::photos( ZPREP_Photo_Reader::RUN_PHOTOS, __( 'No photo came through, or it was too large. Take it again, or type the measurements.', 'zorderz' ), $instead );
		$read    = ZPREP_Photo_Reader::run( $photos, $about, ZPREP_AI::deadline() );
		if ( null === $read ) {
			wp_send_json_error( array( 'message' => ZPREP_Photo_Reader::failure_message( $instead ) ) );
		}
		if ( ! $read['panels'] ) {
			wp_send_json_error( array( 'message' => __( 'The photo was read, but no panels were found on it. Check that the whole sheet is in the photo, or type the measurements.', 'zorderz' ) ) );
		}
		wp_send_json_success( $read + array( 'reader' => ZPREP_Photo_Reader::for_page() ) );
	}
}
