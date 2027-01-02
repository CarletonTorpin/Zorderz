<?php
/**
 * Plugin Name: Zorderz Camera
 * Description: Take photos and video from any phone. Everything is kept in Media, where the other apps find it.
 * Version: 1.15.0
 * Author: Zorderz
 *
 * Behaviour, in short:
 *   - A live in-page viewfinder (getUserMedia) that stays open between shots: pinch and visible zoom controls with
 *     real lens selection, tap-to-focus/expose, exposure compensation, AE/AF lock, a shutter flash and haptic, and
 *     a full-screen confirmation of each shot. The system camera is the fallback when the live camera is refused.
 *   - Photos AND video are saved upright whatever way the phone is held: the device's real rotation (screen
 *     orientation, plus the motion sensor for the inverted case) rotates the capture canvas, the preview matches,
 *     and the controls re-flow for landscape and inverted portrait. Video records through an upright canvas pipe.
 *   - Video mode: a [Photo | Video] toggle; 1080p30 clips (HEVC where supported, else H.264/AAC MP4), a 2:00 cap
 *     per clip with a 30-seconds-left warning; chunks stream to a durable IndexedDB queue and upload while
 *     recording; on Stop the server joins them into one file with a first-frame poster.
 *   - Durable upload: an IndexedDB queue with single-uploader leases and Background Sync, idempotent by
 *     capture_uid; a washed-out frame (exposure not settled yet) is re-grabbed; a photo over 3000 px on its long
 *     edge is reduced before upload (GPS and time are read from the original first); transient failures back
 *     off, permanent ones wait for Retry.
 *   - Permissions: one at a time, when needed. Location and camera decisions are remembered per person (user meta
 *     + a local mirror), so a person who said no is not asked again and is shown where the switch is.
 *   - A photo or clip taken from a Job fires `zcam_photo_saved( $media_id, $job_id, $user_id )` on the server after
 *     the save, so Jobs can link it at once; a listener's failure never fails the save.
 *   - Another app may open the camera for something of its own (options.for = { app, kind, ref }): the words stay with
 *     each photo, through a reload or no signal, and after the save `zcam_photo_for` tells that app.
 *   - Every photo is judged by Media's photo check when Media is there. A clear mark of Ai refuses it: the stored file
 *     goes, the queue shows why, offers Discard, and never sends it again.
 *   - A new photo is private (its taker and administrators) unless the business lets everyone who is signed in see it
 *     (Zorderz → Settings, "Who sees new photos"); one taken on the shared device is always private.
 *   - The last photo stays in the corner of the live camera: a tap looks at it, with the way to Media beside it. When
 *     the live camera closes it says so on the page, once (`zcam_live_closed`), with the reason and its photos.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZCAM_VERSION', '1.15.0' );
define( 'ZCAM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ZCAM_NONCE', 'zcam_nonce_v1' );

// Where a clip's streamed parts wait, who may stream them, the per-person limits and the hourly clean-up.
zdz_app_file( __DIR__ . '/includes/class-zcam-video-store.php' );
ZCAM_Video_Store::boot();

// Who sees a new photo, what it was taken for, the addresses its reply gives, and the photo reader's one line.
require_once __DIR__ . '/includes/zcam-capture.php';
zdz_app_file( __DIR__ . '/includes/class-zcam-settings.php' );
ZCAM_Settings::init();

/** Bundle deactivation: the clean-up event goes with the app. */
function zcam_deactivate() {
	ZCAM_Video_Store::unschedule();
}

/* ── Register as Zorderz Widget App ─────────────────── */

add_action( 'after_setup_theme', function () {
	if ( ! interface_exists( 'Zorderz\\Widget_App_Interface' ) ) return;

	$app = new class implements \Zorderz\Widget_App_Interface {

		public function get_config(): array {
			return [
				'id'          => 'zdz-camera',
				'nm'          => 'Camera',
				'name'        => 'Camera',
				'icon'        => 'camera',
				'cat'         => 'Tools',
				'cc'          => '#CC79A7',
				'desc'        => 'Take photos and manage your photo library',
				'description' => 'Take photos and manage your photo library',
				// The roles this app is meant for. Access itself is granted by each
				// user's `zdz_allowed_apps` meta (seeded from the role's app defaults)
				// and resolved in ZDZ_Plugin_API::get_user_app_configs().
				'roles'       => [ 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech', 'zdz_general' ],
				'bridge_type' => 'inline_widget',
				'admin_url'   => '',
			];
		}

		public function render_mobile_view( int $user_id ): void {
			echo '<p>Use the dashboard widget.</p>';
		}

		public function render_dashboard_widget( int $user_id ): ?string {
			wp_enqueue_style( 'zcam-widget-css', ZCAM_PLUGIN_URL . 'assets/css/widget.css', [], ZCAM_VERSION );

			// exifr (vendored, no runtime CDN): reads EXIF — incl. HEIC/HEIF —
			// in the browser so iPhone provenance survives (PHP can't read HEIC).
			wp_enqueue_script( 'zcam-exifr', ZCAM_PLUGIN_URL . 'assets/js/vendor/exifr.umd.js', [], '7.1.3', true );
			// Durable IndexedDB upload queue (source of truth for uploads).
			wp_enqueue_script( 'zcam-queue', ZCAM_PLUGIN_URL . 'assets/js/zcam-queue.js', [], ZCAM_VERSION, true );
			// The widget depends on both of the above and on the theme's zdz-app-js, which localizes
			// window.zdzData (the fresh wp_rest nonce the camera sends). zdz-app-js is always
			// registered on the dashboard; widget.js also reads zdzData again at send time.
			wp_enqueue_script( 'zcam-widget-js', ZCAM_PLUGIN_URL . 'assets/js/widget.js', [ 'zcam-exifr', 'zcam-queue', 'zdz-app-js' ], ZCAM_VERSION, true );
			wp_localize_script( 'zcam-widget-js', 'zcamWidget', [
				'ajaxurl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( ZCAM_NONCE ),
				'version'     => ZCAM_VERSION,
				// Take the device's own location with a photo that has no GPS EXIF, labelled as
				// such (geo_source 'device_fallback'). iOS strips the embedded GPS from every photo
				// taken through the browser, so without this a new photo has no place at all. It
				// never replaces real EXIF GPS. The filter `zcam_geo_fallback` turns it off.
				'geoFallback' => (bool) apply_filters( 'zcam_geo_fallback', true ),
				// The camera starts with the widest view the phone has; false: at 1x.
				'startWide'   => (bool) apply_filters( 'zcam_start_wide', true ),
				// What this person answered to the location question, so the app does not go on asking
				// someone who said no. Kept here so it follows the person across devices; the browser's
				// localStorage has the fast copy.
				'geoConsent'  => (string) ( get_user_meta( get_current_user_id(), 'zcam_geo_consent', true ) ?: 'unset' ),
				'camConsent'  => (string) ( get_user_meta( get_current_user_id(), 'zcam_cam_consent', true ) ?: 'unset' ),
				// The installed app's name as the phone's Settings list shows it, for the "allow the camera" help.
				'appName'     => class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' ),
				// Video mode only for someone the server takes clips from (never the shared device or Demo Mode).
				'video'       => '' === ZCAM_Video_Store::may_record( (int) get_current_user_id() ),
				// Seen by the person when the photo check refuses a photo and the server's own words did not arrive.
				'refused'     => __( 'This doesn\'t look like a real photo, so it wasn\'t added.', 'zorderz' ),
			] + zcam_see_config( (int) get_current_user_id() ) );   // the photo reader's line, only while it is shown

			ob_start(); ?>
			<div class="zcam-w" id="zcam-widget">
				<div class="zcam-w-tabs">
					<button class="zcam-w-tab zcam-w-tab-active" data-tab="capture">Take Photo</button>
					<button class="zcam-w-tab" data-tab="gallery">My Photos</button>
				</div>
				<div class="zcam-w-panel" id="zcam-w-tab-capture">
					<input type="file" accept="image/*" capture="environment" id="zcam-w-file" class="zcam-hidden-input" />
					<?php
					/* Shown only when this person has denied location. Once a browser has recorded a denial it never raises the
					   question again (getCurrentPosition fails at once, without a dialog), so one wrong tap would otherwise leave
					   a person's photos without a place for good, and nobody would know. Empty and hidden; widget.js fills it. */
					?>
					<div id="zcam-w-geo-chip" class="zcam-w-geo-chip" hidden></div>
					<?php /* The same for the camera, in the same style. Hidden until denied. */ ?>
					<div id="zcam-w-cam-chip" class="zcam-w-geo-chip" hidden></div>
					<div class="zcam-w-actions">
						<button id="zcam-w-capture" class="zcam-w-btn zcam-w-btn-primary zcam-w-btn-full">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg>
							Take Photo</button>
					</div>
					<?php
					/* An optional note for the next photo ("back porch, loose step"), typed before the shutter. It is stored as the
					   photo's description and can be changed later in Media. */
					?>
					<div class="zcam-w-note-wrap">
						<input type="text" id="zcam-w-note" class="zcam-w-note" maxlength="2000"
						       placeholder="Add a note for the next photo (optional)"
						       autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" />
						<button type="button" id="zcam-w-note-clear" class="zcam-w-note-clear" aria-label="Clear note" hidden>&times;</button>
					</div>
					<p class="zcam-w-hint">Photos upload automatically. Keep shooting, they save in the background. They're stored in your Media library.</p>
					<?php /* Upload status. This region keeps its space, so rows that come and go never move the dashboard. */ ?>
					<div id="zcam-w-queue" class="zcam-w-queue" aria-live="polite"></div>
				</div>
				<div class="zcam-w-panel" id="zcam-w-tab-gallery" style="display:none;">
					<div id="zcam-w-gallery" class="zcam-w-gallery"></div>
				</div>
			</div>
			<?php return ob_get_clean();
		}
	};

	if ( function_exists( 'add_filter' ) ) {
		add_filter( 'zdz_register_apps', function ( $apps ) use ( $app ) {
			$apps[] = $app;
			return $apps;
		} );
	}
} );

/* ── AJAX Handlers ──────────────────────────────────────── */

add_action( 'init', function () {
	// The widget, its upload queues and the theme service worker all post zcam_* actions.
	add_action( 'wp_ajax_zcam_save_photo', 'zcam_ajax_save_photo' );
	add_action( 'wp_ajax_nopriv_zcam_save_photo', 'zcam_deny_nopriv' );
	add_action( 'wp_ajax_zcam_list_photos', 'zcam_ajax_list_photos' );
	add_action( 'wp_ajax_nopriv_zcam_list_photos', 'zcam_deny_nopriv' );
	add_action( 'wp_ajax_zcam_delete_photo', 'zcam_ajax_delete_photo' );
	add_action( 'wp_ajax_nopriv_zcam_delete_photo', 'zcam_deny_nopriv' );
	add_action( 'wp_ajax_zcam_geo_consent', 'zcam_ajax_geo_consent' );
	add_action( 'wp_ajax_nopriv_zcam_geo_consent', 'zcam_deny_nopriv' );
	add_action( 'wp_ajax_zcam_cam_consent', 'zcam_ajax_cam_consent' );
	add_action( 'wp_ajax_nopriv_zcam_cam_consent', 'zcam_deny_nopriv' );
	add_action( 'wp_ajax_zcam_video_chunk', 'zcam_ajax_video_chunk' );
	add_action( 'wp_ajax_nopriv_zcam_video_chunk', 'zcam_deny_nopriv' );
	add_action( 'wp_ajax_zcam_video_finalize', 'zcam_ajax_video_finalize' );
	add_action( 'wp_ajax_nopriv_zcam_video_finalize', 'zcam_deny_nopriv' );
} );

function zcam_deny_nopriv() { wp_send_json_error( 'Authentication required.', 403 ); }

/* ── Nonce verification ─────────────────────────────────────────
 * Two nonces are accepted. First the theme's wp_rest nonce, sent as the
 * standard X-WP-Nonce header (or the _wpnonce POST field): it is printed with
 * zdz-app-js (window.zdzData.nonce) on every real page load, so it is fresh.
 * Else the widget's own ZCAM_NONCE in the 'nonce' field. That one alone is not
 * enough: it travels with the widget's HTML, which the app puts back on the
 * page again and a page cache may keep, so it can belong to an ended session.
 */

/** The wp_rest nonce on this request: X-WP-Nonce header, else _wpnonce field. */
function zcam_incoming_rest_nonce(): string {
	if ( isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) );
	}
	return isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
}

/** True if either the wp_rest nonce or the widget's own nonce verifies. */
function zcam_verify_request_nonce(): bool {
	$rest = zcam_incoming_rest_nonce();
	if ( $rest !== '' && wp_verify_nonce( $rest, 'wp_rest' ) ) {
		return true;
	}
	return (bool) check_ajax_referer( ZCAM_NONCE, 'nonce', false );
}

/**
 * A posted coordinate as a number within ±$bound degrees, or '' when it is missing, not a
 * number or out of range. The value is written to the media row and to the save log line,
 * so nothing but a plain number gets through.
 */
function zcam_posted_coord( string $key, float $bound ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- called only from the save handlers, after zcam_verify_request_nonce() passed
	$raw = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	if ( '' === $raw || ! is_numeric( $raw ) ) {
		return '';
	}
	$v = (float) $raw;
	return abs( $v ) <= $bound ? $v : '';
}

/**
 * Record this person's answer to the location question.
 *
 * Only a memory: it grants nothing and gates nothing. The browser alone decides
 * whether location is allowed, and a photo can be taken either way. With it the
 * app can stop asking someone who declined and show them where the switch is:
 * once a browser has recorded a denial it never raises the question again.
 */
function zcam_ajax_geo_consent() {
	check_ajax_referer( ZCAM_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( 'Not signed in.' ); }

	$state = isset( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
	if ( ! in_array( $state, [ 'granted', 'denied', 'unset' ], true ) ) {
		wp_send_json_error( 'Bad state.' );
	}

	$uid = get_current_user_id();
	update_user_meta( $uid, 'zcam_geo_consent', $state );
	error_log( 'ZCAM geo-consent: uid=' . $uid . ' state=' . $state );
	wp_send_json_success( [ 'state' => $state ] );
}

/**
 * Record this person's answer to the camera question. As zcam_ajax_geo_consent():
 * only a memory, so the app does not ask again and can say why the phone's own
 * camera opened (the fallback, with which a photo can always be taken).
 */
function zcam_ajax_cam_consent() {
	check_ajax_referer( ZCAM_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( 'Not signed in.' ); }

	$state = isset( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
	if ( ! in_array( $state, [ 'granted', 'denied', 'unset' ], true ) ) {
		wp_send_json_error( 'Bad state.' );
	}

	$uid = get_current_user_id();
	update_user_meta( $uid, 'zcam_cam_consent', $state );
	error_log( 'ZCAM cam-consent: uid=' . $uid . ' state=' . $state );
	wp_send_json_success( [ 'state' => $state ] );
}

/**
 * The name a picture gets by itself: "Photo · May 10, 3:45 PM", the moment it was taken as the phone said it (a wall clock,
 * 'Y-m-d H:i:s'), so one that waited for a signal is not named after its upload. Without that, now on the business's clock.
 */
function zcam_auto_title( string $what, string $captured_at ): string {
	$format = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, g:i A' ) : 'M j, g:i A';
	$at     = preg_match( '/^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d)/', $captured_at, $m ) ? strtotime( $m[1] . ' ' . $m[2] . ' UTC' ) : false;
	return $what . ' · ' . ( $at ? wp_date( $format, $at, new DateTimeZone( 'UTC' ) ) : wp_date( $format ) );
}

function zcam_ajax_save_photo() {
	global $wpdb;
	$debug = [];

	// ── Entry log ───────────────────────────────────────────────────
	// One line per upload attempt, before the nonce check, so the log tells a
	// request that never arrived (no line: the phone, the network or a proxy)
	// from one that arrived and was refused (this line, then the refusal's).
	$debug[] = 'entry uid=' . ( isset( $_POST['capture_uid'] ) ? substr( preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $_POST['capture_uid'] ), 0, 40 ) : '-' )
	         . ' files=' . ( isset( $_FILES['photo'] ) ? '1' : '0' )
	         . ' bytes=' . ( isset( $_FILES['photo']['size'] ) ? (int) $_FILES['photo']['size'] : 0 );
	error_log( 'ZCAM save: ' . implode( ' | ', $debug ) );

	// Refused in words the page can show, never wp_die(), and logged with the account the request came as (0: it
	// arrived signed out, so no nonce can pass).
	if ( ! zcam_verify_request_nonce() ) {
		error_log( 'ZCAM save: nonce refused for user ' . get_current_user_id() . '. ' . implode( ' | ', $debug ) );
		wp_send_json_error( 'Your session expired. Please reload and try again.', 403 );
	}
	if ( ! is_user_logged_in() ) wp_send_json_error( 'Not logged in.' );
	$debug[] = 'auth:ok user=' . get_current_user_id();

	if ( ! class_exists( 'ZDZ_User_Media' ) ) {
		error_log( 'ZCAM save: ZDZ_User_Media class not found. ' . implode( ' | ', $debug ) );
		wp_send_json_error( 'Photo storage is unavailable. Please try again.' );
	}
	$debug[] = 'class:ok';

	// ── Idempotency ──────────────────────────────────────────────────────
	// Background Sync can re-deliver a request whose response was lost on a
	// dropped connection. The client sends a stable capture_uid; if we've
	// already stored it, return the existing row instead of inserting a dupe.
	$capture_uid = isset( $_POST['capture_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['capture_uid'] ) ) : '';
	if ( $capture_uid !== '' ) {
		$existing = zcam_find_by_capture_uid( get_current_user_id(), $capture_uid );
		if ( $existing ) {
			wp_send_json_success( [
				'media_id'      => (int) $existing['id'],
				'file_url'      => $existing['file_url'],
				'thumbnail_url' => $existing['thumbnail_url'] ?: $existing['file_url'],
				'title'         => $existing['title'],
				'duplicate'     => true,
			] );
		}
	}

	if ( empty( $_FILES['photo'] ) ) {
		error_log( 'ZCAM save: no photo file. ' . implode( ' | ', $debug ) );
		wp_send_json_error( 'No photo received. Please try again.' );
	}

	// ── Empty-body guard ────────────────────────────────────────
	// A file part of 0 bytes. The page never sends a body it knows is empty
	// (see widget.js on iOS and IndexedDB), so the bytes were lost on the way.
	// Caught before media_handle_upload, whose own message would blame the
	// server's upload settings. The page keeps the photo and tries again.
	if ( (int) ( $_FILES['photo']['error'] ?? 0 ) === UPLOAD_ERR_OK
	     && (int) ( $_FILES['photo']['size'] ?? 0 ) === 0 ) {
		error_log( 'ZCAM save: empty file body (0 bytes), lost on the way here. ' . implode( ' | ', $debug ) );
		wp_send_json_error( 'The photo data didn\'t arrive. It will retry automatically.' );
	}
	// Only an image comes in here (as in Media): this app widens upload_mimes for HEIC and video, so a PDF or a clip
	// is refused before media_handle_upload.
	$ftype = wp_check_filetype( (string) ( $_FILES['photo']['name'] ?? '' ) );
	if ( empty( $ftype['type'] ) || strpos( (string) $ftype['type'], 'image/' ) !== 0 ) {
		wp_send_json_error( 'That file isn\'t an image. Only photos can be added here.' );
	}

	$debug[] = 'file:' . $_FILES['photo']['name'] . ' size=' . $_FILES['photo']['size'];

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	// Stores the ORIGINAL uploaded file as the full-size attachment.
	// get_attached_file() (used by ZDZ_User_Media for server-side EXIF) returns
	// exactly this original — so JPEG/TIFF EXIF survives end-to-end.
	$att_id = media_handle_upload( 'photo', 0, zdz_team_file_post(), zdz_team_file_overrides() );
	if ( is_wp_error( $att_id ) ) {
		error_log( 'ZCAM save: upload_err ' . $att_id->get_error_message() . ' | ' . implode( ' | ', $debug ) );
		$is = wp_check_filetype_and_ext( (string) $_FILES['photo']['tmp_name'], (string) $_FILES['photo']['name'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- the nonce is checked at the top of this handler; the file just refused, looked at again to say why: by what is in it, not by its name. Nothing is kept or shown.
		wp_send_json_error( empty( $is['type'] ) ? 'This file is damaged, or it is not a photo. It cannot be added.' : 'Upload failed. Please try again.' );
	}
	$debug[] = 'attachment:' . $att_id;

	$url   = wp_get_attachment_url( $att_id );
	$thumb = wp_get_attachment_image_url( $att_id, 'medium' );

	// ── Client-supplied provenance (HEIC safety net) ─────────────────────
	// exifr reads EXIF — including HEIC, which PHP's exif_read_data() cannot —
	// in the browser. We pass those values through; ZDZ_User_Media::save()
	// prefers them, then falls back to reading EXIF from the original (JPEG),
	// and always logs the raw EXIF block to meta_json.
	$captured_at = isset( $_POST['captured_at'] ) ? sanitize_text_field( wp_unslash( $_POST['captured_at'] ) ) : '';
	$title       = zcam_auto_title( 'Photo', $captured_at );
	$gps_lat     = zcam_posted_coord( 'gps_lat', 90.0 );
	$gps_lng     = zcam_posted_coord( 'gps_lng', 180.0 );
	$geo_source  = isset( $_POST['geo_source'] ) ? sanitize_key( $_POST['geo_source'] ) : '';
	// Capture-time provenance: 'exif' (from the file) or 'device_clock' (the
	// device's local clock at shutter, used when the file carried no EXIF date —
	// the common iOS capture-through-browser case). Independent of geo_source.
	$time_source = isset( $_POST['time_source'] ) ? sanitize_key( $_POST['time_source'] ) : '';

	// The fix's accuracy in metres, as the device reports it. Kept in meta_json, not a column: nothing queries on it.
	// Only a device fix has one (EXIF has no such thing), and it is the phone's word, so a hint: meta_json.geo_source
	// says what kind of place this is.
	$gps_accuracy = '';
	if ( isset( $_POST['gps_accuracy'] ) && is_numeric( $_POST['gps_accuracy'] ) ) {
		$acc = (float) $_POST['gps_accuracy'];
		if ( $acc >= 0 && $acc < 1000000 ) { $gps_accuracy = round( $acc, 2 ); }
	}

	// The Job, only when the camera was opened from one: the person's own statement, not a guess.
	$job_id = zcam_photo_job( isset( $_POST['job_id'] ) ? absint( $_POST['job_id'] ) : 0, $captured_at ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked at the top of this function

	// Optional per-photo note → description.
	// Mirrors the Media app's 2000-char cap on description.
	$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
	if ( $note !== '' && function_exists( 'mb_substr' ) ) {
		$note = mb_substr( $note, 0, 2000 );
	} elseif ( $note !== '' ) {
		$note = substr( $note, 0, 2000 );
	}

	// Who sees it: the photo's taker and administrators, or everyone who is signed in, as the business chose; always
	// private on the shared device (zcam_capture_privacy()). Never 'public'. Its taker can change it in Media.
	$save_args = [
		'user_id'          => get_current_user_id(),
		'file_url'         => $url,
		'thumbnail_url'    => $thumb ?: $url,
		'filename'         => $_FILES['photo']['name'],
		'media_type'       => 'photo',
		'source_app'       => 'zdz-camera',
		// Embed the capture_uid so future retries can dedupe (see lookup helper).
		// The uid form is the idempotency key that get_by_source_ref() dedupes on,
		// so it stays authoritative; the job link rides in meta_json instead of
		// overwriting it. (A job-scoped source_ref would break retry dedupe.)
		'source_ref'       => $capture_uid !== '' ? ( 'photo:uid:' . $capture_uid ) : ( 'photo:' . $att_id ),
		'title'            => $title,
		'description'      => $note,            // photo purpose, set at capture (optional)
		'wp_attachment_id' => $att_id,
		'captured_at'      => $captured_at,
		'gps_lat'          => $gps_lat,
		'gps_lng'          => $gps_lng,
		'privacy'          => zcam_capture_privacy( (int) get_current_user_id() ),
	];
	$meta = [];
	if ( $geo_source !== '' )   { $meta['geo_source']   = $geo_source; }
	if ( $time_source !== '' )  { $meta['time_source']  = $time_source; }
	if ( $gps_accuracy !== '' ) { $meta['gps_accuracy'] = $gps_accuracy; }
	if ( $job_id > 0 )          { $meta['job_id']       = $job_id; }
	$for = zcam_for_context();   // what the photo is for, when another app opened the camera
	if ( $for )                 { $meta['for']          = $for; }

	// The photo check, asked of Media (without Media nothing is checked). A photo from this camera is judged by the
	// app's own record, the location fix and its accuracy, and by marks of Ai, never by missing EXIF: the viewfinder and
	// a phone's browser leave none. A clear mark refuses it like any upload: the stored file goes, and the page is told
	// a code and the words, so the queue shows why, offers only Discard, and never sends it again.
	$verdict = apply_filters( 'zdz_photo_provenance', null, $att_id, [
		'source'       => 'camera',
		'app'          => 'zdz-camera',
		'user_id'      => get_current_user_id(),
		'mime'         => (string) ( $ftype['type'] ?? '' ),
		'captured_at'  => $captured_at,
		'time_source'  => $time_source,
		'gps_lat'      => $gps_lat,
		'gps_lng'      => $gps_lng,
		'geo_source'   => $geo_source,
		'gps_accuracy' => $gps_accuracy,
		'for'          => $for ? $for['app'] : '',   // the photo reader leaves a photo taken inside another app's own flow alone
		'see_shown'    => zcam_see_shown(),          // and never acts on one whose line did not say it would
	] );
	if ( is_array( $verdict ) ) {
		if ( class_exists( 'ZML_Provenance' ) && ZML_Provenance::refuse_upload( $verdict ) ) {
			wp_delete_attachment( $att_id, true );
			error_log( 'ZCAM save: refused by the photo check (' . implode( ',', (array) ( $verdict['clear'] ?? [] ) ) . ') | ' . implode( ' | ', $debug ) );
			wp_send_json_error( [ 'code' => 'not_a_photo', 'message' => ZML_Provenance::refusal_words( $verdict ) ] );
		}
		$meta['provenance'] = $verdict;
	}
	if ( ! empty( $meta ) ) {
		$save_args['meta'] = $meta;
	}

	$media = ZDZ_User_Media::save( $save_args );

	if ( ! $media ) {
		error_log( 'ZCAM save: metadata save failed. last_db_error:' . $wpdb->last_error . ' | ' . implode( ' | ', $debug ) );
		wp_send_json_error( 'Could not save photo details. Please try again.' );
	}

	// One line for a good save, with what was stored: whether it has a place, and if not, why.
	$geo_log = ( $gps_lat !== '' && $gps_lng !== '' )
		? ( 'gps=yes'   // that there is a place, never where: it is somebody's house
			. ' acc=' . ( $gps_accuracy !== '' ? $gps_accuracy . 'm' : '?' )
			. ' geo_source=' . ( $geo_source !== '' ? $geo_source : '?' ) )
		: ( 'gps=none reason=' . ( isset( $_POST['geo_reason'] ) ? sanitize_key( $_POST['geo_reason'] ) : 'not_sent' ) );
	error_log( 'ZCAM save: ok media=' . (int) $media['id'] . ' att=' . (int) $att_id
		. ' ' . $geo_log
		. ' time_source=' . ( $time_source !== '' ? $time_source : '?' )
		. ( $job_id > 0 ? ' job=' . $job_id : '' ) );

	zcam_photo_saved( (int) $media['id'], $job_id, (int) get_current_user_id() );
	zcam_photo_for( (int) $media['id'], $for, (int) get_current_user_id(), is_array( $verdict ) ? $verdict : null );

	wp_send_json_success( [ 'media_id' => $media['id'], 'title' => $media['title'], 'job_says' => zcam_photo_job_words( $job_id ) ] + zcam_reply_addresses( (int) $media['id'], (string) $url, (string) $thumb ) );
}

/**
 * The Job a photo belongs to. $job_id is the one the camera was opened from, the person's own statement; without one Jobs may
 * know it (one person who has started one job is at that job), on the filter zcam_photo_job.
 *
 * @param string $captured_at when it was taken, as the phone says it: an old photo belongs to no job that goes on now
 */
function zcam_photo_job( int $job_id, string $captured_at = '' ): int {
	try {
		return $job_id > 0 ? $job_id : max( 0, (int) apply_filters( 'zcam_photo_job', 0, (int) get_current_user_id(), $captured_at ) );
	} catch ( \Throwable $e ) {
		error_log( 'ZCAM save: a zcam_photo_job listener failed (' . get_class( $e ) . ').' );
		return $job_id;
	}
}

/** "Saved to Riley Reed's job.", or ''. */
function zcam_photo_job_words( int $job_id ): string {
	try {
		return $job_id > 0 ? (string) apply_filters( 'zcam_photo_job_words', '', $job_id, (int) get_current_user_id() ) : '';
	} catch ( \Throwable $e ) {
		return '';
	}
}

/**
 * Tell the server a photo was saved. A Jobs app listens (checking the photographer may work that Job before it links
 * anything); without this only the browser hears about a save (widget.js dispatches its own event), so a photo taken
 * from a Job would reach the Job only when someone looked for it. Fired once per new save, only with a Job on it, and
 * never lets a listener's failure fail the upload.
 */
function zcam_photo_saved( int $media_id, int $job_id, int $user_id ) {
	if ( $media_id <= 0 || $job_id <= 0 || $user_id <= 0 ) {
		return;
	}
	try {
		do_action( 'zcam_photo_saved', $media_id, $job_id, $user_id );
	} catch ( \Throwable $e ) {
		error_log( 'ZCAM save: a zcam_photo_saved listener failed (' . get_class( $e ) . '); the photo is saved.' );
	}
}

/**
 * The photo this person already saved under a capture_uid (source_ref "photo:uid:<uid>"), or null: a retry of a save
 * whose answer was lost gives back the row instead of making a second one.
 */
function zcam_find_by_capture_uid( int $user_id, string $capture_uid ): ?array {
	if ( $capture_uid === '' || ! class_exists( 'ZDZ_User_Media' ) ) return null;
	return ZDZ_User_Media::get_by_source_ref( $user_id, 'photo:uid:' . $capture_uid ) ?: null;
}

function zcam_ajax_list_photos() {
	if ( ! zcam_verify_request_nonce() ) {
		wp_send_json_error( 'Your session expired. Please reload and try again.', 403 );
	}
	if ( ! is_user_logged_in() ) wp_send_json_error( 'Not logged in.' );
	if ( ! class_exists( 'ZDZ_User_Media' ) ) { wp_send_json_success( [ 'photos' => [] ] ); return; }
	$items = ZDZ_User_Media::get_user_media( get_current_user_id(), [
		'media_type' => 'photo',
		'limit'      => 30,
		'offset'     => (int) ( $_POST['offset'] ?? 0 ),
	] );
	$out = array_map( function ( $p ) {
		return [
			'id'            => (int) $p['id'],
			'title'         => $p['title'],
			'description'   => $p['description'] ?? '',
			'thumbnail_url' => $p['thumbnail_url'] ?: $p['file_url'],
			'thumbnail_2x_url' => (string) ( $p['thumbnail_2x_url'] ?? '' ), // the theme's 768-pixel thumb, when it makes one
			'file_url'      => $p['file_url'],
			'source_app'    => $p['source_app'],
			'privacy'       => $p['privacy'],
			'created_at'    => $p['created_at'],
		];
	}, $items );
	wp_send_json_success( [ 'photos' => $out ] );
}

function zcam_ajax_delete_photo() {
	if ( ! zcam_verify_request_nonce() ) {
		wp_send_json_error( 'Your session expired. Please reload and try again.', 403 );
	}
	if ( ! is_user_logged_in() ) wp_send_json_error( 'Not logged in.' );
	$id = (int) ( $_POST['media_id'] ?? 0 );
	if ( ! $id || ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( 'Invalid.' );
	$deleted = ZDZ_User_Media::delete( $id, get_current_user_id() );
	if ( ! $deleted ) wp_send_json_error( 'Delete failed.' );
	wp_send_json_success();
}

/* ── Allow HEIC/HEIF uploads ─────────────────────────────────────────────
 * iPhones capture HEIC by default, and that original file is what carries
 * EXIF provenance. WordPress doesn't allow .heic/.heif by default, so the
 * original would be rejected and we'd lose provenance. Permit them here.
 * Note: we store the ORIGINAL untouched. If a separate process transcodes
 * HEIC for browser display, it must write a COPY — get_attached_file() must
 * keep returning the original for EXIF reads.
 */
add_filter( 'upload_mimes', function ( $mimes ) {
	$mimes['heic'] = 'image/heic';
	$mimes['heif'] = 'image/heif';
	// Video clips. A phone's own recorder makes MP4 or MOV; the browser's makes MP4 (H.264/HEVC + AAC) on iOS and WebM
	// elsewhere.
	$mimes['mp4']  = 'video/mp4';
	$mimes['m4v']  = 'video/mp4';
	$mimes['mov']  = 'video/quicktime';
	$mimes['webm'] = 'video/webm';
	return $mimes;
} );

/* ══════════════════════════════════════════════════════════════════════════
 * VIDEO — chunked, resumable clip upload.
 *
 * A clip (one MediaRecorder session, ≤2 min) is streamed to the server AS IT
 * RECORDS as an ordered set of small "parts". zcam_video_chunk appends one part
 * idempotently (a retried part overwrites the same file — no double-write). When
 * the recorder stops, zcam_video_finalize concatenates parts 0..N-1 into one
 * file (the concatenation of MediaRecorder timeslice chunks IS a valid MP4/WebM;
 * individual parts are NOT independently playable), sideloads it as a WP video
 * attachment + a poster image, writes a ZDZ_User_Media row (media_type='video'),
 * and deletes the parts. Idempotent by capture_uid, so a re-delivered finalize
 * returns the existing row instead of creating a duplicate.
 *
 * Both requests need the Camera app and are refused for the shared device and
 * Demo Mode; a part over the person's limits (unfinished clips, bytes waiting)
 * is refused with 429 so the phone sends it again later. Where the parts wait,
 * and the hourly clean-up of abandoned ones: ZCAM_Video_Store.
 * ════════════════════════════════════════════════════════════════════════ */

/** Safe per-clip temp dir for streamed parts (outside the Media Library; see ZCAM_Video_Store). */
function zcam_video_parts_dir( int $user_id, string $capture_uid, bool $create = false ): string {
	return ZCAM_Video_Store::parts_dir( $user_id, $capture_uid, $create );
}

/** Refuse a clip request from someone the server takes no clips from (403, in words). */
function zcam_video_gate() {
	$why = ZCAM_Video_Store::may_record( (int) get_current_user_id() );
	if ( '' !== $why ) {
		wp_send_json_error( ZCAM_Video_Store::refusal( $why ), 403 );
	}
}

/** Receive one clip part and append it durably (idempotent by idx). */
function zcam_ajax_video_chunk() {
	if ( ! zcam_verify_request_nonce() ) { wp_send_json_error( 'Your session expired. Please reload and try again.', 403 ); }
	if ( ! is_user_logged_in() ) { wp_send_json_error( 'Not logged in.', 403 ); }
	zcam_video_gate();

	$uid = isset( $_POST['capture_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['capture_uid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by zcam_verify_request_nonce() at the top of this handler
	if ( ! preg_match( '/^[A-Za-z0-9\-]{8,64}$/', $uid ) ) { wp_send_json_error( 'Bad clip id.' ); }
	$idx = isset( $_POST['idx'] ) ? absint( $_POST['idx'] ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by zcam_verify_request_nonce() at the top of this handler
	if ( $idx < 0 || $idx > 20000 ) { wp_send_json_error( 'Bad chunk index.' ); }
	$chunk      = ( isset( $_FILES['chunk'] ) && is_array( $_FILES['chunk'] ) ) ? $_FILES['chunk'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by zcam_verify_request_nonce() at the top of this handler; tmp_name is checked with is_uploaded_file() and size cast to int below
	$chunk_tmp  = isset( $chunk['tmp_name'] ) && is_string( $chunk['tmp_name'] ) ? $chunk['tmp_name'] : '';
	$chunk_size = isset( $chunk['size'] ) ? (int) $chunk['size'] : 0;
	if ( '' === $chunk_tmp || ! is_uploaded_file( $chunk_tmp ) ) {
		wp_send_json_error( 'No chunk received.' );
	}
	// A 2s slice at ~5 Mbps is ~1.25 MB; 25 MB is a generous ceiling that still
	// refuses a runaway upload.
	if ( $chunk_size > 25 * 1024 * 1024 ) { wp_send_json_error( 'Chunk too large.' ); }

	// The person's limits: unfinished clips and bytes waiting. Over either, "try later" (429): the phone keeps the
	// part and sends it again once earlier clips are finished.
	$me      = (int) get_current_user_id();
	$safe    = (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $uid );
	$known   = zcam_video_parts_dir( $me, $uid, false );
	$replace = ( '' !== $known && is_file( $known . '/' . $idx . '.part' ) ) ? (int) filesize( $known . '/' . $idx . '.part' ) : 0;
	$over    = ZCAM_Video_Store::admit(
		ZCAM_Video_Store::usage( ZCAM_Video_Store::user_dirs( $me ) ),
		$safe,
		$chunk_size,
		$replace,
		ZCAM_Video_Store::max_open(),
		ZCAM_Video_Store::quota_bytes()
	);
	if ( 'open' === $over ) {
		wp_send_json_error( __( 'Earlier clips are still uploading. This one will follow.', 'zorderz' ), 429 );
	}
	if ( 'bytes' === $over ) {
		wp_send_json_error( __( 'Too much video is waiting to upload. This clip will follow.', 'zorderz' ), 429 );
	}

	$dir = zcam_video_parts_dir( $me, $uid, true );
	if ( $dir === '' || ! is_dir( $dir ) ) { wp_send_json_error( 'Could not open clip storage.' ); }

	$dest = $dir . '/' . $idx . '.part';
	if ( ! @move_uploaded_file( $chunk_tmp, $dest ) ) { // sentinel:allow video chunk into the private per-user clip store after nonce, app grant and quota checks
		// Fallback copy (some hosts): still idempotent.
		if ( ! @copy( $chunk_tmp, $dest ) ) { wp_send_json_error( 'Could not store chunk.' ); }
	}
	wp_send_json_success( [ 'idx' => $idx ] );
}

/** Assemble a clip's parts → attachment + poster + ZDZ_User_Media video row. */
function zcam_ajax_video_finalize() {
	global $wpdb;
	if ( ! zcam_verify_request_nonce() ) { wp_send_json_error( 'Your session expired. Please reload and try again.', 403 ); }
	if ( ! is_user_logged_in() ) { wp_send_json_error( 'Not logged in.', 403 ); }
	zcam_video_gate();
	if ( ! class_exists( 'ZDZ_User_Media' ) ) { wp_send_json_error( 'Video storage is unavailable.' ); }

	$uid = isset( $_POST['capture_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['capture_uid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by zcam_verify_request_nonce() at the top of this handler
	if ( ! preg_match( '/^[A-Za-z0-9\-]{8,64}$/', $uid ) ) { wp_send_json_error( 'Bad clip id.' ); }
	$user_id = get_current_user_id();

	// ── Idempotency: a re-delivered finalize returns the existing row ─────────
	$source_ref = 'video:uid:' . $uid;
	$existing   = ZDZ_User_Media::get_by_source_ref( $user_id, $source_ref );
	if ( $existing && ! empty( $existing['id'] ) ) {
		wp_send_json_success( [ 'media_id' => (int) $existing['id'], 'file_url' => $existing['file_url'] ?? '', 'duplicate' => true ] );
	}

	$total = isset( $_POST['total_chunks'] ) ? absint( $_POST['total_chunks'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by zcam_verify_request_nonce() at the top of this handler
	if ( $total < 1 || $total > 20000 ) { wp_send_json_error( 'Nothing to finalize.' ); }
	$ext   = isset( $_POST['ext'] ) ? preg_replace( '/[^a-z0-9]/', '', sanitize_key( wp_unslash( $_POST['ext'] ) ) ) : 'mp4'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by zcam_verify_request_nonce() at the top of this handler
	if ( ! in_array( $ext, [ 'mp4', 'webm', 'm4v', 'mov' ], true ) ) { $ext = 'mp4'; }

	$dir = zcam_video_parts_dir( $user_id, $uid, false );
	if ( $dir === '' || ! is_dir( $dir ) ) { wp_send_json_error( 'Clip storage not found. Please retry.' ); }

	// ── Concatenate parts 0..total-1 into one file (streamed, low memory) ─────
	$assembled = $dir . '/clip.' . $ext;
	$out = @fopen( $assembled, 'wb' );
	if ( ! $out ) { wp_send_json_error( 'Could not assemble clip.' ); }
	for ( $i = 0; $i < $total; $i++ ) {
		$part = $dir . '/' . $i . '.part';
		if ( ! file_exists( $part ) ) {
			fclose( $out ); @unlink( $assembled );
			wp_send_json_error( 'Missing chunk ' . $i . '. Please retry.' ); // client re-drains + re-finalizes
		}
		$in = @fopen( $part, 'rb' );
		if ( ! $in ) { fclose( $out ); @unlink( $assembled ); wp_send_json_error( 'Unreadable chunk ' . $i . '.' ); }
		stream_copy_to_stream( $in, $out );
		fclose( $in );
	}
	fclose( $out );
	if ( ! file_exists( $assembled ) || filesize( $assembled ) < 1 ) { @unlink( $assembled ); wp_send_json_error( 'Empty clip.' ); }

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	// Sideload the assembled clip as a video attachment (moves it into uploads).
	$name = 'clip-' . gmdate( 'Ymd-His' ) . '-' . substr( $uid, 0, 8 ) . '.' . $ext;
	$file_array = [ 'name' => zdz_team_file_name( $name ), 'tmp_name' => $assembled ];
	$att_id = media_handle_sideload( $file_array, 0, $name, zdz_team_file_post() );
	if ( is_wp_error( $att_id ) ) {
		@unlink( $assembled );
		zcam_video_cleanup_dir( $dir );
		error_log( 'ZCAM video finalize: sideload failed ' . $att_id->get_error_message() );
		wp_send_json_error( 'Could not save the video. Please try again.' );
	}
	$file_url = wp_get_attachment_url( $att_id );

	// Poster (first-frame JPEG the client sent) → its own image attachment.
	$poster_att = 0; $thumb_url = '';
	$poster     = ( isset( $_FILES['poster'] ) && is_array( $_FILES['poster'] ) ) ? $_FILES['poster'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by zcam_verify_request_nonce() at the top of this handler; tmp_name is checked with is_uploaded_file() and the name only gives the file type
	$poster_tmp = isset( $poster['tmp_name'] ) && is_string( $poster['tmp_name'] ) ? $poster['tmp_name'] : '';
	if ( '' !== $poster_tmp && is_uploaded_file( $poster_tmp ) ) {
		$pft = wp_check_filetype( sanitize_file_name( isset( $poster['name'] ) && is_string( $poster['name'] ) ? $poster['name'] : 'poster.jpg' ) );
		if ( ! empty( $pft['type'] ) && strpos( $pft['type'], 'image/' ) === 0 ) {
			$poster_att = media_handle_upload( 'poster', 0, zdz_team_file_post(), zdz_team_file_overrides() );
			if ( ! is_wp_error( $poster_att ) && $poster_att ) {
				$thumb_url = wp_get_attachment_image_url( $poster_att, 'medium' ) ?: wp_get_attachment_url( $poster_att );
			} else { $poster_att = 0; }
		}
	}

	// Provenance + reel metadata (mirrors the photo path; extras ride meta_json).
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by zcam_verify_request_nonce() at the top of this handler; each field is sanitized or cast as it is read
	$captured_at  = isset( $_POST['captured_at'] ) ? sanitize_text_field( wp_unslash( $_POST['captured_at'] ) ) : '';
	$gps_lat      = zcam_posted_coord( 'gps_lat', 90.0 );
	$gps_lng      = zcam_posted_coord( 'gps_lng', 180.0 );
	$geo_source   = isset( $_POST['geo_source'] ) ? sanitize_key( $_POST['geo_source'] ) : '';
	$time_source  = isset( $_POST['time_source'] ) ? sanitize_key( $_POST['time_source'] ) : '';
	$job_id       = zcam_photo_job( isset( $_POST['job_id'] ) ? absint( $_POST['job_id'] ) : 0, $captured_at );
	$reel_id      = isset( $_POST['reel_id'] ) ? preg_replace( '/[^A-Za-z0-9\-]/', '', sanitize_text_field( wp_unslash( $_POST['reel_id'] ) ) ) : '';
	$seq          = isset( $_POST['seq'] ) ? absint( $_POST['seq'] ) : 0;
	$duration_ms  = isset( $_POST['duration_ms'] ) ? absint( $_POST['duration_ms'] ) : 0;
	$width        = isset( $_POST['width'] ) ? absint( $_POST['width'] ) : 0;
	$height       = isset( $_POST['height'] ) ? absint( $_POST['height'] ) : 0;
	$codec        = isset( $_POST['mime'] ) ? sanitize_text_field( wp_unslash( $_POST['mime'] ) ) : '';
	$note         = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
	if ( $note !== '' ) { $note = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 2000 ) : substr( $note, 0, 2000 ); }

	$gps_accuracy = '';
	if ( isset( $_POST['gps_accuracy'] ) && is_numeric( $_POST['gps_accuracy'] ) ) {
		$acc = (float) $_POST['gps_accuracy'];
		if ( $acc >= 0 && $acc < 1000000 ) { $gps_accuracy = round( $acc, 2 ); }
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$meta = [
		'reel_id'     => $reel_id,
		'seq'         => $seq,
		'duration_ms' => $duration_ms,
		'width'       => $width,
		'height'      => $height,
		'codec'       => $codec,       // e.g. "video/mp4;codecs=hvc1"
	];
	if ( $poster_att )         { $meta['poster_attachment_id'] = (int) $poster_att; }
	if ( $geo_source !== '' )  { $meta['geo_source']   = $geo_source; }
	if ( $time_source !== '' ) { $meta['time_source']  = $time_source; }
	if ( $gps_accuracy !== '' ){ $meta['gps_accuracy'] = $gps_accuracy; }
	if ( $job_id > 0 )         { $meta['job_id']       = $job_id; }

	// A clip follows the photo rule: who sees it is what the business chose for new photos (zcam_capture_privacy()).
	$save_args = [
		'user_id'          => $user_id,
		'file_url'         => $file_url,
		'thumbnail_url'    => $thumb_url ?: $file_url,
		'filename'         => $name,
		'media_type'       => 'video',
		'source_app'       => 'zdz-camera',
		'source_ref'       => $source_ref,   // idempotency key
		'title'            => zcam_auto_title( 'Video', (string) $captured_at ),
		'description'      => $note,
		'wp_attachment_id' => $att_id,
		'captured_at'      => $captured_at,
		'gps_lat'          => $gps_lat,
		'gps_lng'          => $gps_lng,
		'privacy'          => zcam_capture_privacy( (int) $user_id ),
		'meta'             => $meta,
	];
	$media = ZDZ_User_Media::save( $save_args );
	if ( ! $media ) {
		error_log( 'ZCAM video finalize: ZDZ_User_Media::save failed. ' . $wpdb->last_error );
		wp_send_json_error( 'Could not save video details. Please try again.' );
	}

	zcam_video_cleanup_dir( $dir );

	error_log( 'ZCAM video: ok media=' . (int) $media['id'] . ' att=' . (int) $att_id
		. ' reel=' . $reel_id . ' seq=' . $seq . ' chunks=' . $total
		. ' dur=' . $duration_ms . 'ms ' . ( $gps_lat !== '' ? 'gps=yes' : 'gps=none' )
		. ( $job_id ? ' job=' . $job_id : '' ) );

	zcam_photo_saved( (int) $media['id'], $job_id, $user_id );

	wp_send_json_success( [
		'media_id'      => (int) $media['id'],
		'job_says'      => zcam_photo_job_words( $job_id ),
		'file_url'      => $file_url,
		'thumbnail_url' => $thumb_url,
		'title'         => $media['title'],
		'reel_id'       => $reel_id,
		'seq'           => $seq,
	] );
}

/** Remove a clip's temp parts directory (best-effort). */
function zcam_video_cleanup_dir( string $dir ) {
	if ( $dir === '' || ! is_dir( $dir ) ) { return; }
	$files = glob( $dir . '/*' );
	if ( is_array( $files ) ) { foreach ( $files as $f ) { @unlink( $f ); } }
	@rmdir( $dir );
}
