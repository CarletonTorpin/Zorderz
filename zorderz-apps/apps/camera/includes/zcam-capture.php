<?php
/**
 * What the camera decides about a photo besides the picture itself.
 *
 *   who sees it       zcam_capture_privacy(): its taker and administrators, or everyone who is signed in, as the
 *                     business chose (Zorderz → Settings, "Who sees new photos"). Private until it chooses, and private
 *                     always on the shared device, which is nobody in particular.
 *   what it is for    zcam_for_context(): another app may open the camera for something of its own ({ app, kind, ref }).
 *                     The words are checked for their shape, kept with the photo (meta_json.for) and, once it is saved,
 *                     handed to that app (action zcam_photo_for). The app they name decides what the photo proves.
 *   where it is       zcam_reply_addresses(): the photo server's addresses, which keep working where a host refuses a
 *                     camera file by its own address.
 *   the reader's line zcam_see_config(): while Media's photo reader is on, the live camera shows one line that says so,
 *                     in the reader's own words. Every photo goes up with what the line said at the shutter.
 *
 * @package Zorderz\Camera
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The camera shows the photo reader's line and sends what it said with each photo; Media asks before it acts on one. */
define( 'ZCAM_SEE_LINE', true );

/** Who sees new photos and clips: 'private' (the default) or 'team'. */
define( 'ZCAM_VISIBILITY_OPTION', 'zcam_new_photo_visibility' );

/* ── who sees it ─────────────────────────────────────────────────────────────────────────────────────── */

/** Nobody signed in, an unknown account, the shared device, or a device in Demo Mode: nobody in particular. */
function zcam_nobody_in_particular( int $uid ): bool {
	if ( $uid <= 0 || ! get_userdata( $uid ) || ZCAM_Video_Store::is_shared_device( $uid ) ) {
		return true;
	}
	return class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active();
}

/**
 * Who sees a photo or clip this person takes: 'team' (everyone who is signed in; never 'public'), or 'private' (the
 * person and administrators). The business's choice, which the filter zcam_capture_privacy may answer for one person;
 * any other word is ignored. On the shared device it is always private.
 */
function zcam_capture_privacy( int $uid ): string {
	if ( zcam_nobody_in_particular( $uid ) ) {
		return 'private';
	}
	$p = 'team' === get_option( ZCAM_VISIBILITY_OPTION, 'private' ) ? 'team' : 'private';
	$f = apply_filters( 'zcam_capture_privacy', $p, $uid );
	return in_array( $f, array( 'team', 'private' ), true ) ? $f : $p;
}

/* ── what it is for ──────────────────────────────────────────────────────────────────────────────────── */

/**
 * What the photo in this request is for, as the page sent it: { app, kind, ref }, or null when there is nothing or any
 * of the three is not in its shape. A ref may be a row number or a Project's id, so it is text and stays text.
 */
function zcam_for_context(): ?array {
	$shapes = array( 'app' => '/\A[a-z0-9-]{1,30}\z/', 'kind' => '/\A[a-z_]{1,30}\z/', 'ref' => '/\A[A-Za-z0-9:_-]{1,40}\z/' );
	$out    = array();
	foreach ( $shapes as $k => $shape ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- called only by the save handler, after its nonce check; the value must match the exact shape on the next line or nothing is kept
		$v = isset( $_POST[ 'for_' . $k ] ) && is_string( $_POST[ 'for_' . $k ] ) ? wp_unslash( $_POST[ 'for_' . $k ] ) : '';
		if ( ! preg_match( $shape, $v ) ) {
			return null;
		}
		$out[ $k ] = $v;
	}
	return $out;
}

/** Tell the app that opened the camera that its photo is saved. A listener's failure never fails the save. */
function zcam_photo_for( int $media_id, $for, int $user_id, $verdict = null ) {
	if ( $media_id <= 0 || $user_id <= 0 || ! is_array( $for ) ) {
		return;
	}
	try {
		do_action( 'zcam_photo_for', $media_id, $for, $user_id, $verdict );
	} catch ( \Throwable $e ) {
		error_log( 'ZCAM save: a zcam_photo_for listener failed (' . get_class( $e ) . '); the photo is saved.' );
	}
}

/* ── where it is ─────────────────────────────────────────────────────────────────────────────────────── */

/**
 * The addresses a saved photo's reply hands back: the photo server's, read back from the stored row, the same ones a
 * duplicate's reply and the gallery give. When the row does not read back: the file's own addresses.
 */
function zcam_reply_addresses( int $media_id, string $url, string $thumb ): array {
	$own = array( 'file_url' => $url, 'thumbnail_url' => '' !== $thumb ? $thumb : $url );
	if ( $media_id <= 0 || ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'get_by_id' ) ) {
		return $own;
	}
	$row  = ZDZ_User_Media::get_by_id( $media_id );
	$file = is_array( $row ) ? (string) ( $row['file_url'] ?? '' ) : '';
	if ( '' === $file ) {
		return $own;
	}
	$t = (string) ( $row['thumbnail_url'] ?? '' );
	return array( 'file_url' => $file, 'thumbnail_url' => '' !== $t ? $t : $file );
}

/* ── the photo reader's line ─────────────────────────────────────────────────────────────────────────── */

/**
 * Does the camera show this person the photo reader's line, on this request? Only while the reader is on (asked now,
 * never when the file loads); never the shared device, Demo Mode or an account in Privacy View. Anything that throws: no.
 */
function zcam_see_line_on( int $uid ): bool {
	try {
		if ( ! class_exists( 'ZML_See' ) || ! method_exists( 'ZML_See', 'reader_on' ) || ! ZML_See::reader_on() ) {
			return false;
		}
		if ( zcam_nobody_in_particular( $uid ) ) {
			return false;
		}
		return ! ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_on' ) && ZDZ_Privacy_View::is_on( $uid ) );
	} catch ( \Throwable $e ) {
		return false;
	}
}

/**
 * What the page is told about the line: nothing while it is not shown, else
 *   seeLine  the words (the reader's own: one line of plain text, at most 200 characters);
 *   seeMode  what they mean, said outright: 'on' while a photo may be acted on, 'watch' while it is only read.
 */
function zcam_see_config( int $uid ): array {
	if ( ! zcam_see_line_on( $uid ) ) {
		return array();
	}
	$words = '';
	$mode  = 'watch';
	try {
		$w     = method_exists( 'ZML_See', 'sentence' ) ? ZML_See::sentence() : '';
		$words = is_string( $w ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $w ) ) ) : '';
		$mode  = method_exists( 'ZML_See', 'acting' ) && ZML_See::acting() ? 'on' : 'watch';
	} catch ( \Throwable $e ) {
		$mode = 'watch';
	}
	if ( '' === $words ) {
		$words = __( 'The business\'s own computer may read the photos you take here.', 'zorderz' );
	}
	return array( 'seeLine' => function_exists( 'mb_substr' ) ? mb_substr( $words, 0, 200 ) : substr( $words, 0, 200 ), 'seeMode' => $mode );
}

/**
 * What the line said when the photo in this request was taken: 'on', 'watch', 'none' (no line was shown), or '' when
 * the page did not say (a retry sent by the service worker).
 */
function zcam_see_shown(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- called only by the save handler, after its nonce check; one of three fixed words or nothing
	$v = $_POST['see_shown'] ?? '';
	return in_array( $v, array( 'on', 'watch', 'none' ), true ) ? $v : '';
}
