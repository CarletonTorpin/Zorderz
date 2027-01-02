<?php
/**
 * Plugin Name: Zorderz Media
 * Description: The organization's photos, clips and sketches in one place: everyone's first, then your own, by the day they were taken, with one-tap filters, notes, tags, sharing and drawings.
 * Version: 2.17.0
 * Author: Zorderz
 * Requires PHP: 8.0
 *
 * Behaviour, in short:
 *   - Everyone first: one tab with the team's photos (every photo, private ones too, for an administrator), then My
 *     Photos and Shared with me. The shared device, and an account that does not use the app, get the public list.
 *   - Lists are filed by the day a photo was taken (inc/zml-day.php) and narrowed by one-tap filters: a person, Notes,
 *     For me, Today, Week, Here, Private, a keyword, a day (inc/zml-filters.php).
 *   - A note or drawing shown to others tells the people it is for, once, and opens the photo (ZML_Note_Notice).
 *   - The photo reader (ZML_See, Zorderz -> Photo reader): one switch a use, all Off until an administrator turns them
 *     on. It looks at a small redrawn copy of each new photo and says what it shows; On, it hands a photo of one of the
 *     business's yard signs or trailers to the app that logs them. ZML_Product_Look drafts what product a photo shows.
 *   - Notes and keyword tags on each photo; visibility private / team / public; delete (granular and bulk,
 *     double-confirmed); bulk upload; rotate one photo 90° at a time, in place (owner or admin).
 *   - Share a photo to a teammate as a direct message; move a photo to someone else when the theme allows it.
 *   - The uploader's initials on each photo tile.
 *   - Draw on a photo: the theme kit's ZDZ.ui.marks layer over any viewer's image, stored apart from the photo by
 *     the platform's media-marks service (ZDZ_Media_Marks); without that service the drawing tools stay hidden.
 *   - Another app (Jobs, Estimates) can open the shared viewer on its own list of photos (ZMLMedia.openItems);
 *     an estimate's photos count as photos and can carry drawings like any photo.
 *   - A count of this person's own photos for the home screen (ZML_My_Counts).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZML_VERSION', '2.17.0' );
define( 'ZML_FILE', __FILE__ );
define( 'ZML_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZML_URL', plugin_dir_url( __FILE__ ) );

// Is this a real photo? Every photo taken in is checked from its metadata (Zorderz → Photo check). Camera and any other
// app ask through the filters zdz_photo_provenance and zdz_photo_as_proof.
zdz_app_file( ZML_DIR . 'inc/class-zml-provenance.php' );
ZML_Provenance::init();
// Media for an account in Privacy View: closed until an administrator opens it, then to look only.
zdz_app_file( ZML_DIR . 'inc/class-zml-privacy-view.php' );
ZML_Privacy_View::boot();
// Add 3D: spatial photos, spatial videos and scans, kept whole behind the media gateway. Off until an administrator turns
// it on (Zorderz → 3D uploads).
zdz_app_file( ZML_DIR . 'inc/class-zml-3d.php' );
ZML_3D::init();

// media.my_counts: a home tile's "Photos this week" (counts only).
zdz_app_file( ZML_DIR . 'inc/class-zml-my-counts.php' );
zdz_app_file( ZML_DIR . 'inc/class-zml-dotplot-source.php' );   // what Dot Plot may show of photos
add_filter( 'zdz_register_capabilities', array( 'ZML_My_Counts', 'register' ) );
define( 'ZML_NONCE', 'zml_nonce_v1' );

// A note or drawing shown to others tells the people it is for: one notice, which opens the photo.
zdz_app_file( ZML_DIR . 'inc/class-zml-note-notice.php' );
ZML_Note_Notice::init();
// The lists by the photo's day, and the filters that narrow them.
require_once ZML_DIR . 'inc/zml-filters.php';
// The photo reader: every use is Off until an administrator turns it on (Zorderz -> Photo reader).
zdz_app_file( ZML_DIR . 'inc/class-zml-see.php' );
ZML_See::init();

/** The bundle is switched off (zorderz-apps.php): no event of the photo reader's is left behind. */
function zml_deactivate() {
	ZML_See::deactivate();
}

/* ───────────────────────────────────────────────────────────────────────────
 * 1. The two app surfaces
 *
 *   • 'zdz-media'        the dashboard card (inline_widget). A Widget_App_Interface, so
 *                         the theme renders its body into .dash-widget-body, where it
 *                         also runs an inline <script>.
 *   • 'zdz-media-all'    the full-screen gallery (ajax_html), opened by the card's
 *                         "See All" (Bridge.loadApp).
 *
 * Two registered apps, so each has the bridge_type it needs and the theme shows and
 * grants each (zdz_allowed_apps) by itself.
 * ──────────────────────────────────────────────────────────────────────────*/

add_action( 'after_setup_theme', function () {
	if ( ! interface_exists( 'Zorderz\\App_Interface' ) ) return;

	zdz_app_file( ZML_DIR . 'inc/class-zml-widget-app.php' );
	zdz_app_file( ZML_DIR . 'inc/class-zml-fullscreen-app.php' );

	$widget     = new ZML_Widget_App();
	$fullscreen = new ZML_Fullscreen_App();

	add_filter( 'zdz_register_apps', function ( $apps ) use ( $widget, $fullscreen ) {
		$apps[] = $widget;
		$apps[] = $fullscreen;
		return $apps;
	} );
} );

/* ───────────────────────────────────────────────────────────────────────────
 * 2. Global front-end assets (the shared controller)
 *
 * Loaded on the app's page for anyone signed in, so the controller is there before
 * either surface opens (a script inside markup the theme injects would not run).
 * After 'zdz-app-js', which brings window.Bridge and zdzData.
 * ──────────────────────────────────────────────────────────────────────────*/

add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() ) return;

	// The theme enqueues 'zdz-app-js' wherever its dashboard is drawn; without it there is nothing to mount into.
	if ( ! wp_script_is( 'zdz-app-js', 'enqueued' ) && ! wp_script_is( 'zdz-app-js', 'registered' ) ) {
		return;
	}

	wp_enqueue_style(
		'zml-css',
		ZML_URL . 'assets/css/media.css',
		[ 'zdz-app-css' ],          // load after the theme's tokens/base
		ZML_VERSION
	);

	// exifr (vendored, no runtime CDN): reads EXIF — including HEIC/HEIF, which
	// PHP's exif_read_data() cannot — in the browser, so bulk-uploaded photos
	// keep their capture time and GPS. A copy of its own, so Media does not need
	// the Camera app.
	wp_enqueue_script( 'zml-exifr', ZML_URL . 'assets/js/vendor/exifr.umd.js', [], '7.1.3', true );

	// After the theme's kit of parts (ZDZ.ui). Named only when the theme registers it: with a missing dependency
	// WordPress would leave media.js out altogether, and nothing could say what is wrong.
	$zml_deps = [ 'zdz-app-js', 'zml-exifr' ];  // window.Bridge / zdzData + exifr available
	if ( wp_script_is( 'zdz-kit-js', 'registered' ) || wp_script_is( 'zdz-kit-js', 'enqueued' ) ) {
		$zml_deps[] = 'zdz-kit-js';
	}
	wp_enqueue_script(
		'zml-js',
		ZML_URL . 'assets/js/media.js',
		$zml_deps,
		ZML_VERSION,
		true                       // in footer, after the SPA core
	);

	wp_localize_script( 'zml-js', 'zmlApp', ZML_Privacy_View::page_config( [
		'ajaxurl' => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( ZML_NONCE ),
		'version' => ZML_VERSION,
		'user_id' => get_current_user_id(),
		// is the viewer an admin (WP administrator / zdz_owner / zdz_admin)?
		// Drives whether the admin-only "All" scope tab is shown. The server
		// re-checks on every zml_list request regardless — this flag is only a
		// UI convenience, never the authorization.
		'is_admin' => zml_current_user_is_admin(),
		'alone'    => zml_current_user_is_admin() && zml_alone(),   // one person runs everything: no word of a team
		// App ids the controller uses to drive the theme Bridge.
		'widgetAppId'     => 'zdz-media',
		'fullscreenAppId' => 'zdz-media-all',
		'pageSize'        => 40,
		// Bulk upload: server's effective per-file limit (bytes) so the client can
		// reject oversize files up front with a clear message, and the cap on how
		// many files are uploaded concurrently (keeps weak uplinks healthy).
		'maxUploadBytes'  => (int) wp_max_upload_size(),
		'uploadConcurrency' => 3,
		// Whether this person is offered Add 3D, and what may be picked (the server decides again on every call).
		'd3'              => ZML_3D::page_config( get_current_user_id() ),
	] ) );
	ZML_3D::enqueue();
}, 20 );

/* ───────────────────────────────────────────────────────────────────────────
 * 3. AJAX endpoints
 * ──────────────────────────────────────────────────────────────────────────*/

add_action( 'init', function () {
	// media.js posts zml_* actions; each logged-in action has a signed-out denial.
	add_action( 'wp_ajax_zml_list', 'zml_ajax_list' );
	add_action( 'wp_ajax_nopriv_zml_list', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_item', 'zml_ajax_item' );   // one photo this person may see (a notice opens it)
	add_action( 'wp_ajax_nopriv_zml_item', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_save_note', 'zml_ajax_save_note' );
	add_action( 'wp_ajax_nopriv_zml_save_note', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_save_visibility', 'zml_ajax_save_visibility' );
	add_action( 'wp_ajax_nopriv_zml_save_visibility', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_upload', 'zml_ajax_upload' );
	add_action( 'wp_ajax_nopriv_zml_upload', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_delete', 'zml_ajax_delete' );
	add_action( 'wp_ajax_nopriv_zml_delete', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_rotate', 'zml_ajax_rotate' );   // rotate a photo 90° in place
	add_action( 'wp_ajax_nopriv_zml_rotate', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_update_tags', 'zml_ajax_update_tags' );   // keyword tagging
	add_action( 'wp_ajax_nopriv_zml_update_tags', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_share', 'zml_ajax_share' );   // share to a teammate via DM
	add_action( 'wp_ajax_nopriv_zml_share', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_unshare', 'zml_ajax_unshare' );   // stop sharing
	add_action( 'wp_ajax_nopriv_zml_unshare', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_recipients', 'zml_ajax_recipients' );   // teammate picker
	add_action( 'wp_ajax_nopriv_zml_recipients', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_set_owner', 'zml_ajax_set_owner' );   // an administrator moves a photo to its owner
	add_action( 'wp_ajax_nopriv_zml_set_owner', 'zml_deny_nopriv' );
	add_action( 'wp_ajax_zml_owner_people', 'zml_ajax_owner_people' );   // who it can be moved to (administrators)
	add_action( 'wp_ajax_nopriv_zml_owner_people', 'zml_deny_nopriv' );
} );

function zml_deny_nopriv() {
	wp_send_json_error( __( 'Authentication required.', 'zorderz' ), 403 );
}

/** Does one person run everything here ("Just me")? Then nobody else's photos are there, and nothing is shared with anybody. */
function zml_alone(): bool {
	return class_exists( 'ZDZ_Home_Start' ) && ZDZ_Home_Start::alone();
}

/**
 * Is the current user an admin for Media purposes?
 *
 * WP administrators (manage_options) plus the theme's admin-level roles
 * (zdz_owner / zdz_admin) — the same definition the rest of the platform uses
 * (ZDZ_User_Roles::is_admin_role). Admins may delete ANY photo; everyone else
 * only their own. Used for the per-item can_delete flag and re-checked by the
 * delete endpoint on every request.
 */
function zml_current_user_is_admin(): bool {
	if ( current_user_can( 'manage_options' ) ) return true;
	if ( class_exists( 'ZDZ_User_Roles' ) ) {
		$u = wp_get_current_user();
		if ( $u && $u->exists() && ZDZ_User_Roles::is_admin_role( $u->roles[0] ?? '' ) ) return true;
	}
	return false;
}

/** What the team's feed shows: pictures and clips people took, never another app's paperwork. */
const ZML_FEED_TYPES = array( 'photo', 'sketch', 'video', 'image', 'spatial_photo', 'spatial_video', 'scan' );

/** Reads made to fill one page of a list that leaves some rows out. */
const ZML_READS = 6;

/**
 * One page of the team's rows for a list that leaves some of them out (an estimate's sheets from Everyone, a team photo
 * from the public list). It reads on, page after page, until it has a full page of rows to show or the rows run out, so
 * a page whose newest rows are all left out is never shown as "no photos" with more behind it. At most ZML_READS reads;
 * it stops exactly at the last row it keeps, so the next page starts after it.
 *
 * @return array{0:array,1:int,2:bool} the rows kept, how many rows were gone through, whether more follow
 */
function zml_read_kept( array $filters, callable $keep ): array {
	$limit = max( 1, (int) ( $filters['limit'] ?? 40 ) );
	$start = max( 0, (int) ( $filters['offset'] ?? 0 ) );
	$kept  = array();
	$gone  = 0;
	$more  = true;
	for ( $i = 0; $i < ZML_READS && $more && count( $kept ) < $limit; $i++ ) {
		$got  = ZDZ_User_Media::get_team_media( array_merge( $filters, array( 'limit' => $limit, 'offset' => $start + $gone ) ) );
		$seen = 0;
		foreach ( $got as $r ) {
			$gone++;
			$seen++;
			if ( $keep( $r ) ) {
				$kept[] = $r;
				if ( count( $kept ) >= $limit ) {
					break;
				}
			}
		}
		if ( count( $got ) < $limit && $seen === count( $got ) ) {
			$more = false;   // the rows ran out, and every one of them was gone through
		}
	}
	return array( $kept, $gone, $more );
}

/** The shared device, or nobody at all. It never browses the team's photos: that list is for people. */
function zml_is_kiosk( int $uid ): bool {
	if ( $uid <= 0 ) return true;
	if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) return true;   // the theme's own answer, as its drawings and its alerts ask it
	if ( class_exists( 'ZDZ_Media_Share' ) && method_exists( 'ZDZ_Media_Share', 'is_kiosk' ) ) return ZDZ_Media_Share::is_kiosk( $uid );
	$u = get_userdata( $uid );
	return ! $u || in_array( 'zdz_general', (array) $u->roles, true );
}

/**
 * May this account browse the team's photos? A person who uses the app (ZDZ_User_Media::uses_app(): viewer tier and up)
 * and never the shared device. A bare signed-in account (a subscriber, a customer's login) is given the public list, as
 * the shared device is.
 */
function zml_browses_team( int $uid ): bool {
	if ( $uid <= 0 || zml_is_kiosk( $uid ) ) return false;
	if ( class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'uses_app' ) ) return (bool) ZDZ_User_Media::uses_app( $uid );
	return function_exists( 'user_can' ) && ( user_can( $uid, 'zdz_access_app' ) || user_can( $uid, 'manage_options' ) );
}

/**
 * May this person OPEN this one row in Media (zml_item, and so a notice's link)? Never more than Media's own lists show
 * them, plus what was shared with them by name:
 *   - theirs: yes;  not theirs to see at all (ZDZ_User_Media::may_see_photo()): no;
 *   - an administrator (viewer_can_view_others()): yes, as in their Everyone;
 *   - public: yes (the public list shows it to anyone signed in);
 *   - team: only a person who browses the team's photos, and only a picture or clip (ZML_FEED_TYPES). An estimate's
 *     sheet, its transcript or a document is team-visible for the app that shows it beside its own record, and is not
 *     opened by its number here;
 *   - private and not theirs: a grant the theme accepted (shared with them, or an app's signed grant): yes.
 */
function zml_may_open( int $viewer, array $row ): bool {
	if ( $viewer <= 0 || ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'may_see_photo' ) ) return false;
	if ( (int) ( $row['user_id'] ?? 0 ) === $viewer ) return true;
	if ( ! ZDZ_User_Media::may_see_photo( $viewer, $row ) ) return false;
	$privacy = (string) ( $row['privacy'] ?? 'private' );
	if ( 'public' === $privacy ) return true;
	if ( zml_is_kiosk( $viewer ) ) return false;
	if ( method_exists( 'ZDZ_User_Media', 'viewer_can_view_others' ) && ZDZ_User_Media::viewer_can_view_others( $viewer ) ) return true;
	if ( 'team' === $privacy ) {
		return zml_browses_team( $viewer ) && in_array( (string) ( $row['media_type'] ?? 'photo' ), ZML_FEED_TYPES, true );
	}
	return true;
}

/**
 * Shape a raw ZDZ_User_Media row into the safe payload the front end uses.
 * Only fields appropriate to expose are included. is_owner drives whether the
 * client shows the note editor and the visibility toggle (the server re-checks
 * ownership on every write regardless).
 */
function zml_shape_item( array $m, int $viewer_id ): array {
	$is_owner = ( (int) ( $m['user_id'] ?? 0 ) === $viewer_id );
	$vmeta    = zml_extract_video_meta( $m );
	// who uploaded it (kept by the theme when an administrator moves a photo; the owner otherwise).
	$owner    = (int) ( $m['user_id'] ?? 0 );
	$uploader = $owner;
	if ( class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'provenance' ) ) {
		$prov     = ZDZ_User_Media::provenance( $m );
		$uploader = (int) ( $prov['uploaded_by'] ?? $owner ) ?: $owner;
	}
	$can_move = zml_can_move_owner( $viewer_id );
	$item     = [
		'id'            => (int) $m['id'],
		'title'         => (string) ( $m['title'] ?? '' ),
		'note'          => (string) ( $m['description'] ?? '' ),
		'media_type'    => (string) ( $m['media_type'] ?? 'photo' ),
		'source_app'    => (string) ( $m['source_app'] ?? '' ),
		'thumbnail_url' => (string) ( $m['thumbnail_url'] ?: $m['file_url'] ),
		// the 768-pixel thumb, for high-density screens
		'thumbnail_2x_url' => (string) ( $m['thumbnail_2x_url'] ?? '' ),
		'file_url'      => (string) $m['file_url'],
		'privacy'       => (string) ( $m['privacy'] ?? 'private' ),
		'created_at'    => (string) ( $m['created_at'] ?? '' ),
		'captured_at'   => isset( $m['captured_at'] ) ? (string) $m['captured_at'] : null,
		// the photo's day, by the one rule (zml_day_of()): the full view's sections go by it
		'day'           => zml_day_of( $m ),
		'gps_lat'       => isset( $m['gps_lat'] ) && $m['gps_lat'] !== null ? (float) $m['gps_lat'] : null,
		'gps_lng'       => isset( $m['gps_lng'] ) && $m['gps_lng'] !== null ? (float) $m['gps_lng'] : null,
		'is_owner'      => $is_owner,
		// Who UPLOADED it (even after an administrator moved it to someone else), as INITIALS only, never a user id, name
		// or email, for the badge in the tile's corner. '' for the shared device or anyone without initials.
		'uploader_initials' => zml_uploader_initials( $uploader ),
		// when it now belongs to someone other than who uploaded it, their initials ("Belongs to").
		'owner_initials'    => $uploader !== $owner ? zml_uploader_initials( $owner ) : '',
		// an administrator may move it to its rightful owner (the theme re-checks); the owner's id only for them.
		'can_move'          => $can_move,
		'owner_id'          => $can_move ? $owner : 0,
		// owners may delete their own photos; admins may delete any.
		// Drives the delete affordances; the server re-checks on every delete.
		'can_delete'    => $is_owner || zml_current_user_is_admin(),
		// Keyword tags (meta_json.tags). The owner or an administrator adds and removes them, so a photo its taker
		// forgot to tag can still get one.
		'tags'          => zml_extract_tags( $m ),
		'can_tag'       => $is_owner || zml_current_user_is_admin(),
		// may this viewer SHARE this item to a teammate? Owner or admin,
		// and never from a shared-kiosk account. The server re-authorizes
		// on share (ZDZ_Media_Share::create checks ownership per item).
		'can_share'     => ( $is_owner || zml_current_user_is_admin() ) && ! ( class_exists( 'ZDZ_Media_Share' ) && ZDZ_Media_Share::is_kiosk( $viewer_id ) ),
		// may this viewer ROTATE this item 90° in place? Owner or admin,
		// PHOTOS only (a video can't be rotated in place). Server re-authorizes.
		'can_rotate'    => ( $is_owner || zml_current_user_is_admin() ) && ( (string) ( $m['media_type'] ?? 'photo' ) !== 'video' ),
		// whether this viewer may draw on it (the theme decides and re-checks on save).
		// anyone who sees it, never the shared device; each person draws their own drawing.
		// How many drawings and notes THIS viewer sees on it (theme counts them; never the lines - the viewer
		// loads those when the photo opens), for the outline on its tile.
		'marks_n'       => (int) ( $m['marks_n'] ?? 0 ),
		'notes_n'       => (int) ( $m['notes_n'] ?? 0 ),
		'can_mark'      => class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'viewer_may_mark' )
			&& class_exists( 'ZDZ_Media_Marks' ) && method_exists( 'ZDZ_Media_Marks', 'counts_for' ) && ZDZ_User_Media::viewer_may_mark( $viewer_id, $m ),
		// video fields (from meta_json) — drive the grid badge + player +
		// back-to-back reel playback. Zero/empty for photos and sketches.
		'is_video'      => ( (string) ( $m['media_type'] ?? 'photo' ) === 'video' ),
		'duration_ms'   => (int) $vmeta['duration_ms'],
		'reel_id'       => (string) $vmeta['reel_id'],
		'seq'           => (int) $vmeta['seq'],
	];
	return ZML_3D::shape( $item, $m, $viewer_id );   // a 3D file: what it holds, and a grant to play or open it
}

/**
 * The uploader's initials, for the badge in the lower-right corner of each photo. Read the way the
 * theme reads them: ZDZ_Person_Color, else the `zdz_user_initials` user meta. Only the initials leave the server (the browser maps
 * them to the person's shape and tone through zdzData.people, which the theme already sends); the shared
 * kiosk gets none, so its photos carry no badge. Memoized per request (a page has up to 40 photos).
 */
function zml_uploader_initials( int $uid ): string {
	static $memo = [];
	if ( $uid <= 0 ) return '';
	if ( isset( $memo[ $uid ] ) ) return $memo[ $uid ];
	$ini = '';
	if ( class_exists( 'ZDZ_Person_Color' ) && method_exists( 'ZDZ_Person_Color', 'for_user' ) ) {
		$p   = ZDZ_Person_Color::for_user( $uid );
		$ini = ( 'kiosk' === ( $p['shape'] ?? '' ) ) ? '' : (string) ( $p['initials'] ?? '' );
	} elseif ( ! ( class_exists( 'ZDZ_Media_Share' ) && ZDZ_Media_Share::is_kiosk( $uid ) ) ) {
		$ini = (string) get_user_meta( $uid, 'zdz_user_initials', true );
	}
	$ini = trim( sanitize_text_field( $ini ) );
	if ( function_exists( 'mb_substr' ) ) { $ini = mb_substr( $ini, 0, 4 ); } else { $ini = substr( $ini, 0, 4 ); }
	return $memo[ $uid ] = $ini;
}

/** Pull video fields (duration/reel/seq) off a row's meta_json. */
function zml_extract_video_meta( array $m ): array {
	$out = [ 'duration_ms' => 0, 'reel_id' => '', 'seq' => 0 ];
	$mj = $m['meta_json'] ?? '';
	if ( is_string( $mj ) && $mj !== '' ) {
		$meta = json_decode( $mj, true );
		if ( is_array( $meta ) ) {
			if ( isset( $meta['duration_ms'] ) ) { $out['duration_ms'] = (int) $meta['duration_ms']; }
			if ( isset( $meta['reel_id'] ) )     { $out['reel_id']     = (string) $meta['reel_id']; }
			if ( isset( $meta['seq'] ) )         { $out['seq']         = (int) $meta['seq']; }
		}
	}
	return $out;
}

/**
 * Read the keyword tags off a raw media row's meta_json.tags.
 */
function zml_extract_tags( array $m ): array {
	$mj = $m['meta_json'] ?? '';
	if ( is_string( $mj ) && $mj !== '' ) {
		$meta = json_decode( $mj, true );
		if ( is_array( $meta ) && ! empty( $meta['tags'] ) && is_array( $meta['tags'] ) ) {
			$out = [];
			foreach ( $meta['tags'] as $t ) {
				$t = trim( (string) $t );
				if ( $t !== '' ) { $out[] = $t; }
			}
			return array_values( array_slice( $out, 0, 40 ) );
		}
	}
	return [];
}

/**
 * Normalize a posted tag list (JSON array, or comma/newline string)
 * into a clean, capped, de-duped string[].
 */
function zml_tag_list_from_post( $raw ): array {
	$raw  = wp_unslash( $raw );
	$list = [];
	if ( is_array( $raw ) ) {
		$list = $raw;
	} elseif ( is_string( $raw ) && $raw !== '' ) {
		$maybe = json_decode( $raw, true );
		$list  = is_array( $maybe ) ? $maybe : preg_split( '/[,\n]+/', $raw );
	}
	$out = [];
	foreach ( (array) $list as $t ) {
		$t = trim( sanitize_text_field( (string) $t ) );
		if ( $t !== '' && mb_strlen( $t ) <= 60 ) { $out[] = $t; }
	}
	return array_slice( array_values( array_unique( $out ) ), 0, 20 );
}

/**
 * Add/remove keyword tags on a media item.
 * The owner or an administrator, as for delete. Who, when and why is recorded by
 * ZDZ_User_Media::apply_tags() in meta_json and in the administrators' audit log.
 */
function zml_ajax_update_tags() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	}
	if ( ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'apply_tags' ) ) {
		wp_send_json_error( __( 'Tagging isn’t available yet. Please update the Zorderz theme.', 'zorderz' ) );
	}

	$add    = zml_tag_list_from_post( $_POST['add'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- zml_tag_list_from_post() unslashes and runs sanitize_text_field() on every tag
	$remove = zml_tag_list_from_post( $_POST['remove'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- zml_tag_list_from_post() unslashes and runs sanitize_text_field() on every tag
	$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
	if ( empty( $add ) && empty( $remove ) ) {
		wp_send_json_error( __( 'Nothing to change.', 'zorderz' ) );
	}

	$uid      = get_current_user_id();
	$is_admin = zml_current_user_is_admin();

	// BATCH mode: media_ids[] tags many photos at once (bulk-tag from the
	// selection toolbar). Per-item owner-or-admin, mirroring bulk delete; partial
	// failures are reported, never silently dropped.
	$ids_raw = isset( $_POST['media_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['media_ids'] ) ) : '';
	if ( $ids_raw !== '' && $ids_raw !== '[]' ) {
		$ids = json_decode( $ids_raw, true );
		if ( ! is_array( $ids ) ) {
			wp_send_json_error( __( 'Invalid selection.', 'zorderz' ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			wp_send_json_error( __( 'No photos selected.', 'zorderz' ) );
		}
		if ( count( $ids ) > 100 ) {
			wp_send_json_error( __( 'Too many photos in one request (max 100).', 'zorderz' ) );
		}

		$tagged = [];
		$failed = [];
		foreach ( $ids as $mid ) {
			$row = ZDZ_User_Media::get_by_id( $mid );
			if ( ! $row ) {
				$failed[] = [ 'id' => $mid, 'reason' => __( 'not found', 'zorderz' ) ];
				continue;
			}
			if ( (int) ( $row['user_id'] ?? 0 ) !== $uid && ! $is_admin ) {
				$failed[] = [ 'id' => $mid, 'reason' => __( 'not yours', 'zorderz' ) ];
				continue;
			}
			$r = ZDZ_User_Media::apply_tags( $mid, $add, $remove, $uid, $reason );
			if ( null === $r ) {
				$failed[] = [ 'id' => $mid, 'reason' => __( 'save failed', 'zorderz' ) ];
				continue;
			}
			$tagged[] = [ 'id' => $mid, 'tags' => $r['tags'] ];
		}
		wp_send_json_success( [ 'tagged' => $tagged, 'failed' => $failed, 'count' => count( $tagged ) ] );
	}

	// Single-item mode.
	$id = (int) ( $_POST['media_id'] ?? 0 );
	if ( $id <= 0 ) {
		wp_send_json_error( __( 'Invalid item.', 'zorderz' ) );
	}

	$row = ZDZ_User_Media::get_by_id( $id );
	if ( ! $row ) {
		wp_send_json_error( __( 'Not found.', 'zorderz' ) );
	}
	// Owner OR admin — server-enforced (the client's can_tag flag is only a hint).
	if ( (int) ( $row['user_id'] ?? 0 ) !== $uid && ! $is_admin ) {
		wp_send_json_error( __( 'You don’t have permission to tag this photo.', 'zorderz' ), 403 );
	}

	$res = ZDZ_User_Media::apply_tags( $id, $add, $remove, $uid, $reason );
	if ( null === $res ) {
		wp_send_json_error( __( 'Could not save tags. Please try again.', 'zorderz' ) );
	}

	wp_send_json_success( [
		'media_id' => $id,
		'tags'     => $res['tags'],
		'added'    => $res['added'],
		'removed'  => $res['removed'],
	] );
}

/**
 * List media for a scope, newest photo's day first (zml_plain_page()).
 *   scope=team   → everyone's photos: privacy team or public, pictures and clips only
 *                  (ZML_FEED_TYPES), whoever took them. For a person who uses the app;
 *                  anyone else (the shared device, a bare signed-in account) is given
 *                  'public' instead.
 *   scope=public → org-wide media with privacy = 'public' only.
 *   scope=mine   → the current user's own uploads (any privacy).
 *   scope=all    → EVERY photo org-wide, any owner, any privacy. ADMIN-ONLY
 *                  (WP administrator / zdz_owner / zdz_admin, via
 *                  zml_current_user_is_admin): the list in which an administrator
 *                  finds photos stored 'private'. Anyone else who asks for it is
 *                  given 'team'.
 * Optional media_type filter and the filters of inc/zml-filters.php, which only narrow the scope settled here.
 * Paginated via offset (page size 40); a filtered list by a sealed cursor instead.
 *
 * limit accepts an override (used by the dashboard widget to request a small
 * recent slice, e.g. 6) but is hard-clamped 1..40 so it can't be abused.
 */
function zml_ajax_list() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	// An account in Privacy View has a list of its own, built field by field. Nothing below ever runs for it.
	if ( ZML_Privacy_View::on() ) { ZML_Privacy_View::list_for_account(); return; }
	if ( ! class_exists( 'ZDZ_User_Media' ) ) { wp_send_json_success( [ 'items' => [], 'has_more' => false, 'is_admin' => false ] ); return; }

	$viewer   = get_current_user_id();
	$is_admin = zml_current_user_is_admin();
	$scope    = sanitize_key( $_POST['scope'] ?? 'team' );   // everyone's photos first
	$type     = sanitize_key( $_POST['media_type'] ?? '' );
	$offset   = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
	$limit    = (int) ( $_POST['limit'] ?? 40 );
	$limit    = max( 1, min( 40, $limit ) );   // clamp 1..40

	// Every photo is for administrators, whatever the page asked.
	if ( $scope === 'all' && ! $is_admin ) {
		$scope = 'team';   // what this person may browse of everyone's
	}
	// "Everyone" for a person who is not an administrator is the team's photos (privacy team or public). The shared
	// device never browses the team's photos, and neither does a signed-in account that does not use the app: each is
	// given the public view.
	if ( $scope === 'team' && ! zml_browses_team( $viewer ) ) {
		$scope = 'public';
	}

	$filters = [ 'limit' => $limit, 'offset' => $offset ];
	if ( $type !== '' ) $filters['media_type'] = $type;
	$read   = null;   // how many rows the read went through, where the list then leaves some out
	$more   = null;   // ... and whether there are rows after them
	$cursor = null;
	$own    = in_array( $scope, [ 'mine', 'team', 'public', 'all' ], true );   // the scopes read here, not by the theme's getters

	// The filters only narrow the scope settled above (inc/zml-filters.php).
	$f        = zml_filters_from( $_POST );
	$filtered = $f && $own;
	$first    = 0 === $offset;
	if ( $filtered ) {
		// A filtered list's place is sealed (zml_cursor_seal()): a plain offset is never taken, and never given back.
		$sig    = zml_filter_sig( $scope, $type, $f );
		$token  = isset( $_POST['cursor'] ) && is_string( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';
		$first  = '' === $token;
		$offset = $first ? 0 : zml_cursor_open( $token, $viewer, $sig );
		if ( $offset < 0 ) {
			$rows   = [];   // not a place of ours: the list ends, quietly
			$read   = 0;
			$more   = false;
			$offset = 0;
			$cursor = '';
		} else {
			list( $rows, $read, $more ) = zml_filtered_page( $viewer, $scope, $type, $f, $limit, $offset );
			$cursor = zml_cursor_seal( $offset + $read, $viewer, $sig );
			if ( '' === $cursor ) {
				$more = false;   // the place cannot be sealed on this site: one page only
			}
		}
	} elseif ( $own && null !== ( $page = zml_plain_page( $viewer, $scope, $type, $limit, $offset ) ) ) {
		// By the photo's day, newest first. A read that fails comes back null, and the theme's getters below answer.
		list( $rows, $read, $more ) = $page;
	} elseif ( $scope === 'mine' ) {
		$rows = ZDZ_User_Media::get_user_media( $viewer, $filters );
	} elseif ( $scope === 'shared' ) {
		// "Shared With Me": items another teammate granted to this viewer.
		// Read-only here; the grants + gating live in the theme (ZDZ_Media_Share).
		$rows = method_exists( 'ZDZ_User_Media', 'get_shared_with_me' )
			? ZDZ_User_Media::get_shared_with_me( $viewer, $filters )
			: [];
	} elseif ( $scope === 'all' ) {
		$rows = ZDZ_User_Media::get_all_media( $filters );   // every row, whoever took it and whoever may see it
	} elseif ( $scope === 'team' ) {
		// Every photo, sketch and clip saved for the team or for everyone, whoever took it. Never an estimate's sheet or
		// transcript and never a document: those are team-visible for the apps that show them beside their own record.
		list( $rows, $read, $more ) = zml_read_kept( $filters, function ( $r ) { return in_array( (string) ( $r['media_type'] ?? 'photo' ), ZML_FEED_TYPES, true ); } );
	} else {
		$scope = 'public';   // any other word is the public view, and the reply says so
		// get_team_media returns privacy IN ('team','public'): only the fully PUBLIC ones here. Paging counts the rows
		// READ, not the rows kept, so a page that held a team photo neither ends the list early nor repeats rows.
		list( $rows, $read, $more ) = zml_read_kept( $filters, function ( $r ) { return ( $r['privacy'] ?? '' ) === 'public'; } );
	}
	if ( null === $read ) {
		$read = count( $rows );
	}

	$items = array_map( function ( $r ) use ( $viewer, $scope ) {
		$it = zml_shape_item( $r, $viewer );
		if ( $scope === 'shared' ) {
			// A recipient is not the owner: view-only (no delete, tag, or re-share).
			$it['is_shared']      = true;
			$it['shared_by_name'] = (string) ( $r['shared_by_name'] ?? '' );
			$it['shared_at']      = (string) ( $r['shared_at'] ?? '' );
			$it['share_group']    = (string) ( $r['share_group'] ?? '' );
			$it['can_delete']     = false;
			$it['can_tag']        = false;
			$it['can_share']      = false;
		}
		return $it;
	}, $rows );

	// On a first page, when asked: what the filter row can offer in this scope (people with a photo there; keywords).
	$facets = ( $first && $own && ! empty( $_POST['facets'] ) ) ? zml_facets( $viewer, $scope ) : null;

	wp_send_json_success( [
		'items'    => $items,
		'facets'   => $facets,
		'filtered' => (bool) $filtered,
		'has_more' => null === $more ? $read >= $limit : $more,
		// On a filtered list the place is 'cursor' (sealed) and 'offset' says nothing.
		'offset'   => $filtered ? 0 : $offset + $read,
		'cursor'   => $filtered ? (string) $cursor : null,
		// The scope actually served (it can differ from the one asked for) and
		// whether the viewer is an administrator.
		'scope'    => $scope,
		'is_admin' => $is_admin,
		// The site's today, so the page's Today is the server's Today whatever the device's clock says.
		'today'    => (string) current_time( 'Y-m-d' ),
	] );
}

/**
 * One photo, for the viewer a notice opens ("?zml_photo=<id>").
 *
 * zml_may_open() decides: what Media's own lists show this person, plus what was shared with them by name. One answer
 * for "no such photo" and "not yours to see", so the id teaches nothing.
 */
function zml_ajax_item() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	$no = __( 'That photo is not one you can see.', 'zorderz' );
	if ( ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'may_see_photo' ) ) wp_send_json_error( $no, 404 );

	$viewer = get_current_user_id();
	$id     = (int) ( $_POST['media_id'] ?? 0 );
	$row    = $id > 0 ? ZDZ_User_Media::get_by_id( $id ) : null;
	if ( ! is_array( $row ) || ! zml_may_open( $viewer, $row ) ) wp_send_json_error( $no, 404 );
	wp_send_json_success( [ 'item' => zml_shape_item( $row, $viewer ) ] );
}

/**
 * Save (transcribe / edit) a note on a media item.
 * OWNER-ONLY: only the user who uploaded the item may edit its note.
 * The note is stored in ZDZ_User_Media's `description` field.
 */
function zml_ajax_save_note() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	if ( ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( __( 'Unavailable.', 'zorderz' ) );

	$id   = (int) ( $_POST['media_id'] ?? 0 );
	$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

	if ( $id <= 0 ) wp_send_json_error( __( 'Invalid item.', 'zorderz' ) );

	// Practical length cap so a "note" stays a note.
	if ( mb_strlen( $note ) > 2000 ) {
		$note = mb_substr( $note, 0, 2000 );
	}

	$row = ZDZ_User_Media::get_by_id( $id );
	if ( ! $row ) wp_send_json_error( __( 'Not found.', 'zorderz' ) );

	// Owner-only edit — server-enforced.
	if ( (int) ( $row['user_id'] ?? 0 ) !== get_current_user_id() ) {
		wp_send_json_error( __( 'You can only edit notes on your own media.', 'zorderz' ), 403 );
	}

	$ok = ZDZ_User_Media::update( $id, [ 'description' => $note ] );
	if ( ! $ok ) wp_send_json_error( __( 'Could not save note. Please try again.', 'zorderz' ) );

	wp_send_json_success( [ 'media_id' => $id, 'note' => $note ] );
}

/**
 * Change a photo's visibility.
 *   visible=team     → privacy = 'team'    ("Visible to the Team")
 *   visible=me       → privacy = 'private' ("Visible only to You")
 *   visible=everyone → privacy = 'public'  (sent by a page that was open since 2.1; the page offers the two above)
 * OWNER-ONLY, server-enforced. 'team' is every person who uses the app, and never the shared device's list. A photo that
 * is already 'public' stays so when "the Team" is pressed: the team sees it already, and another app may rely on it
 * being public.
 * EXIF provenance is untouched (update() whitelists privacy only).
 */
function zml_ajax_save_visibility() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	if ( ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( __( 'Unavailable.', 'zorderz' ) );

	$id      = (int) ( $_POST['media_id'] ?? 0 );
	$visible = sanitize_key( $_POST['visible'] ?? '' ); // 'team' | 'me' | 'everyone'

	if ( $id <= 0 ) wp_send_json_error( __( 'Invalid item.', 'zorderz' ) );
	if ( ! in_array( $visible, [ 'everyone', 'team', 'me' ], true ) ) {
		wp_send_json_error( __( 'Invalid visibility.', 'zorderz' ) );
	}

	$row = ZDZ_User_Media::get_by_id( $id );
	if ( ! $row ) wp_send_json_error( __( 'Not found.', 'zorderz' ) );

	// Owner-only — server-enforced.
	if ( (int) ( $row['user_id'] ?? 0 ) !== get_current_user_id() ) {
		wp_send_json_error( __( 'You can only change visibility on your own media.', 'zorderz' ), 403 );
	}

	$was = (string) ( $row['privacy'] ?? 'private' );
	if ( $visible === 'me' ) {
		$privacy = 'private';
	} elseif ( $visible === 'everyone' ) {
		$privacy = 'public';
	} else {
		$privacy = ( 'public' === $was ) ? 'public' : 'team';
	}
	$ok = ( $privacy === $was ) ? true : ZDZ_User_Media::update( $id, [ 'privacy' => $privacy ] );
	if ( ! $ok ) wp_send_json_error( __( 'Could not update visibility. Please try again.', 'zorderz' ) );

	wp_send_json_success( [
		'media_id' => $id,
		'privacy'  => $privacy,
		'visible'  => $visible,
	] );
}

/**
 * Bulk photo upload: store ONE photo per request into ZDZ_User_Media.
 *
 * A person picks many photos at once and may type one note for all of them; the page sends one zml_upload per file, a
 * few at a time, so each request is small and stands alone on a weak connection.
 *
 * Time and place. The ORIGINAL uploaded file is the full-size attachment (no re-encode, no strip), and
 * ZDZ_User_Media::save() reads its EXIF (time, GPS and the full raw block, kept in meta_json). PHP cannot read a
 * HEIC/HEIF file's EXIF, so the page reads it in the browser (exifr) and sends captured_at, gps_*, geo_source and
 * time_source beside the file; save() prefers those.
 *
 * The note goes on every photo of the batch as its description, which its owner can change photo by photo, and into
 * meta_json.batch { id, note, seq, count, uploaded_at }, whose id is the one upload the photos came in with.
 *
 * Who sees it: 'private' (the uploader and administrators), ZDZ_User_Media's default; its owner can show it to the team
 * afterwards.
 */
function zml_ajax_upload() {
	global $wpdb;

	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() )            wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	if ( ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( __( 'Photo storage is unavailable. Please try again.', 'zorderz' ) );

	if ( empty( $_FILES['photo'] ) || ! isset( $_FILES['photo']['name'] ) ) {
		wp_send_json_error( __( 'No photo received. Please try again.', 'zorderz' ) );
	}

	// Only accept images. media_handle_upload() also enforces allowed MIME types
	// (incl. the theme's HEIC/HEIF allowance), but we reject obvious non-images
	// early with a clear, per-file message the UI can surface.
	$ftype = wp_check_filetype( $_FILES['photo']['name'] );
	if ( empty( $ftype['type'] ) || strpos( (string) $ftype['type'], 'image/' ) !== 0 ) {
		wp_send_json_error( __( 'That file isn’t an image. Only photos can be added here.', 'zorderz' ) );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	// Store the ORIGINAL as the full-size attachment (EXIF-preserving — see docblock).
	$att_id = media_handle_upload( 'photo', 0, zdz_team_file_post(), zdz_team_file_overrides() );
	if ( is_wp_error( $att_id ) ) {
		error_log( 'ZML upload: ' . $att_id->get_error_message() );
		$is = wp_check_filetype_and_ext( (string) $_FILES['photo']['tmp_name'], (string) $_FILES['photo']['name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- the file just refused, looked at again to say why: by what is in it, not by its name. Nothing is kept or shown.
		wp_send_json_error( empty( $is['type'] ) ? __( 'This file is damaged, or it is not a photo. It cannot be added.', 'zorderz' ) : __( 'Upload failed. Please try again.', 'zorderz' ) );
	}

	$url   = wp_get_attachment_url( $att_id );
	$thumb = wp_get_attachment_image_url( $att_id, 'medium' );

	// ── Batch identity (shared across every file in one upload) ───────────
	// The client generates a stable id once per "Add Photos" action and sends it
	// with every file, so all photos from one selection share a batch handle.
	$batch_id = isset( $_POST['batch_id'] ) ? sanitize_text_field( wp_unslash( $_POST['batch_id'] ) ) : '';
	if ( $batch_id === '' ) {
		$batch_id = 'batch_' . wp_generate_uuid4();
	}
	$batch_seq   = max( 0, (int) ( $_POST['batch_seq'] ?? 0 ) );    // 0-based index in the batch
	$batch_count = max( 0, (int) ( $_POST['batch_count'] ?? 0 ) );  // total files in the batch

	// ── Batch note ────────────────────────────────────────────────────────
	// One note for the whole batch. Capped to match the Media app's note cap.
	$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
	if ( mb_strlen( $note ) > 2000 ) {
		$note = mb_substr( $note, 0, 2000 );
	}

	// ── Time and place, as the page read them (HEIC) ─
	$captured_at = isset( $_POST['captured_at'] ) ? sanitize_text_field( wp_unslash( $_POST['captured_at'] ) ) : '';
	$gps_lat     = isset( $_POST['gps_lat'] ) && $_POST['gps_lat'] !== '' ? $_POST['gps_lat'] : '';
	$gps_lng     = isset( $_POST['gps_lng'] ) && $_POST['gps_lng'] !== '' ? $_POST['gps_lng'] : '';
	$geo_source  = isset( $_POST['geo_source'] ) ? sanitize_key( $_POST['geo_source'] ) : '';
	$time_source = isset( $_POST['time_source'] ) ? sanitize_key( $_POST['time_source'] ) : '';

	// Auto-title: prefer the original filename (meaningful for picked photos),
	// fall back to a timestamped label.
	$orig_name = sanitize_file_name( $_FILES['photo']['name'] );
	$title     = $orig_name !== '' ? $orig_name : ( 'Photo · ' . wp_date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, g:i A' ) : 'M j, g:i A' ) ) );

	// Kept on EVERY photo of the batch.
	$batch_meta = [
		'id'          => $batch_id,
		'note'        => $note,
		'seq'         => $batch_seq,
		'count'       => $batch_count,
		'uploaded_at' => current_time( 'mysql' ),
	];

	// No 'privacy' here on purpose: save() makes it 'private'. Never default to 'public'.
	$save_args = [
		'user_id'          => get_current_user_id(),
		'file_url'         => $url,
		'thumbnail_url'    => $thumb ?: $url,
		'filename'         => $_FILES['photo']['name'],
		'media_type'       => 'photo',
		'source_app'       => 'zdz-media',
		'source_ref'       => 'bulk:' . $batch_id . ':' . $batch_seq,
		'title'            => $title,
		'description'      => $note,   // visible + per-photo editable, like a camera note
		'wp_attachment_id' => $att_id,
		'captured_at'      => $captured_at,
		'gps_lat'          => $gps_lat,
		'gps_lng'          => $gps_lng,
		'meta'             => [ 'batch' => $batch_meta ],
	];
	if ( $geo_source !== '' )  { $save_args['meta']['geo_source']  = $geo_source; }
	if ( $time_source !== '' ) { $save_args['meta']['time_source'] = $time_source; }

	// The photo check: a clear mark of Ai refuses the upload, and the stored file goes with it. Everything else is kept
	// with its verdict, which another app may read later when the photo is offered as proof.
	$prov = ZML_Provenance::filter_judge( null, $att_id, [
		'source'      => 'upload',
		'app'         => 'zdz-media',
		'user_id'     => get_current_user_id(),
		'mime'        => (string) get_post_mime_type( $att_id ),
		'filename'    => $orig_name,
		'captured_at' => $captured_at,
		'time_source' => $time_source,
		'gps_lat'     => $gps_lat,
		'gps_lng'     => $gps_lng,
		'geo_source'  => $geo_source,
	] );
	if ( ZML_Provenance::refuse_upload( $prov ) ) {
		wp_delete_attachment( $att_id, true );
		error_log( 'ZML upload: refused by the photo check (' . implode( ',', $prov['clear'] ) . ')' );
		wp_send_json_error( ZML_Provenance::refusal_words( $prov ) );   // a sentence: the page shows it as it is
	}
	$save_args['meta']['provenance'] = $prov;

	$media = ZDZ_User_Media::save( $save_args );
	if ( ! $media ) {
		error_log( 'ZML upload: metadata save failed. db_error:' . $wpdb->last_error );
		wp_send_json_error( __( 'Could not save photo details. Please try again.', 'zorderz' ) );
	}

	// Queued for the photo reader, only while one of its uses is on. It never fails the upload.
	ZML_See::queue_upload( (int) $att_id, get_current_user_id(), $captured_at );

	// Return the shaped item so the controller can insert it straight into the
	// grid (same shape zml_list emits), plus the batch id for client tracking.
	// The row as it was STORED (save() hands back what it was given), so the day the page is told, where the photo will
	// be filed, is the one the lists use, and its addresses are the gated ones.
	$stored = isset( $media['id'] ) ? ZDZ_User_Media::get_by_id( (int) $media['id'] ) : null;
	if ( is_array( $stored ) ) {
		$media = $stored;
	}
	wp_send_json_success( [
		'item'     => zml_shape_item( $media, get_current_user_id() ),
		'batch_id' => $batch_id,
	] );
}

/**
 * Permanently delete media items — single or bulk.
 *
 * AUTHORIZATION (server-enforced PER ID, regardless of what the UI showed):
 *   • The item's OWNER may delete it (users manage their own uploads/captures).
 *   • ADMINS (zml_current_user_is_admin: WP administrator / zdz_owner /
 *     zdz_admin) may delete ANY item.
 *   Anything else lands in `failed` with a human-readable reason.
 *
 * The page asks TWICE before calling this, because nothing brings a photo back:
 * ZDZ_User_Media::delete() removes the row AND the file.
 *
 * Accepts media_ids as a JSON array (preferred) or a comma list; hard-capped at
 * 100 ids per call. Returns { deleted:[ids], failed:[{id,reason}] } so partial
 * failures surface honestly — the UI removes exactly the `deleted` ids from the
 * grid and reports the rest.
 */
function zml_ajax_delete() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() )             wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	if ( ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( __( 'Unavailable.', 'zorderz' ) );

	$raw = isset( $_POST['media_ids'] ) ? trim( (string) wp_unslash( $_POST['media_ids'] ) ) : '';
	$ids = [];
	if ( $raw !== '' ) {
		$decoded = json_decode( $raw, true );
		$ids = is_array( $decoded ) ? $decoded : explode( ',', $raw );
	}
	$ids = array_values( array_unique( array_filter(
		array_map( 'intval', $ids ),
		function ( $v ) { return $v > 0; }
	) ) );

	if ( empty( $ids ) )       wp_send_json_error( __( 'No items to delete.', 'zorderz' ) );
	if ( count( $ids ) > 100 ) wp_send_json_error( __( 'Too many items in one request (max 100).', 'zorderz' ) );

	$viewer   = get_current_user_id();
	$is_admin = zml_current_user_is_admin();

	$deleted = [];
	$failed  = [];

	foreach ( $ids as $id ) {
		$row = ZDZ_User_Media::get_by_id( $id );
		if ( ! $row ) {
			$failed[] = [ 'id' => $id, 'reason' => __( 'Not found.', 'zorderz' ) ];
			continue;
		}
		$owner_id = (int) ( $row['user_id'] ?? 0 );

		// Owner-or-admin — the ONLY rule. (Server-side; the UI's can_delete is
		// a convenience, never trusted.)
		if ( $owner_id !== $viewer && ! $is_admin ) {
			$failed[] = [ 'id' => $id, 'reason' => __( 'You can only delete your own photos.', 'zorderz' ) ];
			continue;
		}

		// Authorization happened above. We pass the ROW owner's id so the
		// store's own owner-or-manage_options check passes for an administrator's
		// delete too, whatever capabilities their role has.
		// true = also delete the WP attachment file.
		if ( ZDZ_User_Media::delete( $id, $owner_id, true ) ) {
			$deleted[] = $id;
		} else {
			$failed[] = [ 'id' => $id, 'reason' => __( 'Delete failed. Please try again.', 'zorderz' ) ];
		}
	}

	wp_send_json_success( [
		'deleted' => $deleted,
		'failed'  => $failed,
	] );
}

/**
 * Rotate ONE photo 90° at a time, IN PLACE. Owner or admin only; photos
 * only. The pixel work + thumbnail regeneration live in the theme
 * (ZDZ_User_Media::rotate_photo, the one media authority), which re-authorizes and
 * bumps the row's updated_at so the gated URL's cache-buster refreshes the image
 * immediately. Returns the fresh URLs so the client can swap the <img> at once.
 */
function zml_ajax_rotate() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() )             wp_send_json_error( __( 'Not logged in.', 'zorderz' ) );
	if ( ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( __( 'Unavailable.', 'zorderz' ) );
	if ( ! method_exists( 'ZDZ_User_Media', 'rotate_photo' ) ) wp_send_json_error( __( 'Rotate needs the theme updated first.', 'zorderz' ) );

	$id = isset( $_POST['media_id'] ) ? absint( $_POST['media_id'] ) : 0;
	$cw = isset( $_POST['cw'] ) ? absint( $_POST['cw'] ) : 0;
	if ( $id <= 0 )                                        wp_send_json_error( __( 'No item.', 'zorderz' ) );
	if ( ! in_array( $cw, [ 90, 180, 270 ], true ) )       wp_send_json_error( __( 'Rotation must be 90, 180, or 270.', 'zorderz' ) );

	$row = ZDZ_User_Media::get_by_id( $id );
	if ( ! $row ) wp_send_json_error( __( 'Not found.', 'zorderz' ) );

	$viewer = get_current_user_id();
	// Owner-or-admin — the same rule as delete. (Server-side; the UI's can_rotate
	// flag is a convenience, never trusted. The theme re-authorizes as well.)
	if ( (int) ( $row['user_id'] ?? 0 ) !== $viewer && ! zml_current_user_is_admin() ) {
		wp_send_json_error( __( 'You can only rotate your own photos.', 'zorderz' ) );
	}
	if ( (string) ( $row['media_type'] ?? 'photo' ) === 'video' || ZML_3D::is_3d_type( (string) ( $row['media_type'] ?? '' ) ) ) {
		wp_send_json_error( __( 'Only photos can be rotated.', 'zorderz' ) );   // a 3D file's picture is only its preview
	}

	$res = ZDZ_User_Media::rotate_photo( $id, $viewer, $cw );
	if ( ! $res ) wp_send_json_error( __( 'Rotate failed. Please try again.', 'zorderz' ) );

	wp_send_json_success( is_array( $res ) ? $res : [] );
}

/* ───────────────────────────────────────────────────────────────────────────
 * Share media to a teammate via DM
 *
 * The Media app is a thin caller here: it validates the nonce + login + a light
 * rate limit, then hands off to the DM plugin's published bridge, which records
 * the per-recipient grants in the theme (ZDZ_Media_Share::create authorizes the
 * sender against every media id) and posts the gallery card. Authorization is
 * NOT done here — it lives in the theme, the one media authority.
 * ──────────────────────────────────────────────────────────────────────────*/

/** Share one or more media items to a teammate via DM. */
function zml_ajax_share() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( __( 'Not logged in.', 'zorderz' ), 403 ); }

	$sender = get_current_user_id();

	// Light per-user rate limit: blunt the "share bomb" without getting in
	// a normal user's way. Fail-open if the object cache is unavailable.
	$rk   = 'zml_share_rl_' . $sender;
	$hits = (int) get_transient( $rk );
	if ( $hits >= 20 ) { wp_send_json_error( __( 'You are sharing too fast. Give it a moment.', 'zorderz' ), 429 ); }
	set_transient( $rk, $hits + 1, 60 );

	$recipient = intval( wp_unslash( $_POST['recipient_id'] ?? 0 ) );
	$note      = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
	$ids       = array_values( array_filter( array_map( 'absint', (array) ( $_POST['media_ids'] ?? [] ) ) ) );

	if ( $recipient <= 0 || empty( $ids ) ) {
		wp_send_json_error( __( 'Pick a teammate and at least one item.', 'zorderz' ), 400 );
	}
	if ( count( $ids ) > 100 ) {
		wp_send_json_error( __( 'You can share up to 100 items at once.', 'zorderz' ), 400 );
	}
	if ( ! class_exists( 'ZIM_Media_Cards' ) ) {
		wp_send_json_error( __( 'Messaging is unavailable, so sharing to a DM is not possible right now.', 'zorderz' ), 503 );
	}

	$res = ZIM_Media_Cards::post_share_to_dm( $sender, $recipient, $ids, $note );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( $res->get_error_message(), 400 );
	}
	wp_send_json_success( $res );
}

/** Stop sharing (revoke a whole share group). Sender or admin only (enforced in the theme). */
function zml_ajax_unshare() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( __( 'Not logged in.', 'zorderz' ), 403 ); }
	if ( ! class_exists( 'ZDZ_Media_Share' ) ) { wp_send_json_error( __( 'Unavailable.', 'zorderz' ), 503 ); }

	$group = isset( $_POST['group'] ) ? preg_replace( '/[^a-f0-9]/i', '', sanitize_text_field( wp_unslash( $_POST['group'] ) ) ) : '';
	if ( '' === $group ) { wp_send_json_error( __( 'Nothing to revoke.', 'zorderz' ), 400 ); }

	$ok = ZDZ_Media_Share::revoke( get_current_user_id(), $group );
	if ( ! $ok ) { wp_send_json_error( __( 'You cannot stop this share.', 'zorderz' ), 403 ); }
	wp_send_json_success( [ 'revoked' => true ] );
}

/**
 * May this person move a photo to someone else? The theme decides
 * (ZDZ_User_Media::actor_may_reassign: administrators only, never the shared device).
 */
function zml_can_move_owner( int $uid ): bool {
	static $memo = [];
	if ( ! isset( $memo[ $uid ] ) ) {
		$memo[ $uid ] = $uid > 0 && class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'actor_may_reassign' )
			&& method_exists( 'ZDZ_User_Media', 'reassign_owner' ) && ZDZ_User_Media::actor_may_reassign( $uid );
	}
	return $memo[ $uid ];
}

/** An administrator moves a photo to its rightful owner. The theme keeps who uploaded it and every move. */
function zml_ajax_set_owner() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( __( 'Not logged in.', 'zorderz' ), 403 ); }
	$actor = get_current_user_id();
	if ( ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'reassign_owner' ) ) {
		wp_send_json_error( __( 'Moving a photo needs the theme updated first.', 'zorderz' ), 400 );
	}
	if ( ! zml_can_move_owner( $actor ) ) {
		wp_send_json_error( __( 'Only an administrator can move a photo to someone else.', 'zorderz' ), 403 );
	}
	$id = isset( $_POST['media_id'] ) ? absint( $_POST['media_id'] ) : 0;
	$to = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
	if ( $id <= 0 || $to <= 0 ) { wp_send_json_error( __( 'Choose a photo and a person.', 'zorderz' ), 400 ); }
	$r = ZDZ_User_Media::reassign_owner( $id, $to, $actor );
	if ( is_wp_error( $r ) ) { wp_send_json_error( $r->get_error_message(), 400 ); }
	$row = ZDZ_User_Media::get_by_id( $id );
	wp_send_json_success( [ 'item' => $row ? zml_shape_item( $row, $actor ) : null, 'moved' => ! empty( $r['moved'] ) ] );
}

/** Who a photo can be moved to (administrators only): the theme's selectable people, the administrator too. */
function zml_ajax_owner_people() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( __( 'Not logged in.', 'zorderz' ), 403 ); }
	if ( ! zml_can_move_owner( get_current_user_id() ) ) { wp_send_json_error( __( 'Only an administrator can move a photo to someone else.', 'zorderz' ), 403 ); }
	$people = class_exists( 'ZDZ_Party' ) ? ZDZ_Party::selectable_people( [ 'include_self' => true ] ) : [];
	wp_send_json_success( [ 'people' => array_values( array_map( function ( $p ) {
		return [ 'id' => (int) $p['id'], 'name' => (string) $p['name'], 'initials' => (string) ( $p['shown'] ?? $p['initials'] ?? '' ) ];
	}, (array) $people ) ) ] );
}

/**
 * Teammate picker for the share dialog. Reads the theme's authoritative
 * selectable-people roster (ZDZ_Party), which already excludes the shared-kiosk
 * role. A kiosk account itself gets an empty list (it can't share).
 */
function zml_ajax_recipients() {
	check_ajax_referer( ZML_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) { wp_send_json_error( __( 'Not logged in.', 'zorderz' ), 403 ); }

	if ( class_exists( 'ZDZ_Media_Share' ) && ZDZ_Media_Share::is_kiosk( get_current_user_id() ) ) {
		wp_send_json_success( [ 'people' => [] ] );
	}

	$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
	$people = class_exists( 'ZDZ_Party' )
		? ZDZ_Party::selectable_people( [ 'include_self' => false, 'search' => $search ] )
		: [];

	$out = array_map(
		function ( $p ) {
			return [
				'id'       => (int) $p['id'],
				'name'     => (string) $p['name'],
				'initials' => (string) ( $p['shown'] ?? $p['initials'] ?? '' ),
			];
		},
		$people
	);
	wp_send_json_success( [ 'people' => $out ] );
}

