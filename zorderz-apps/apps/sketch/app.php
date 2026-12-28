<?php
/*
Plugin Name: Zorderz Sketch Pad
Description: Canvas-based drawing app for field sketches, diagrams, and visual notes. Save, manage, and share sketches across Zorderz apps.
Version: 1.1.0
Author: Zorderz
Requires at least: 6.5
Requires PHP: 8.0

A drawing pad on the dashboard. The canvas in the widget is live; the Expand button opens the same drawing full screen,
and the two stay in step. Save keeps a JPEG in Media (`ZDZ_User_Media`, source_app `zdz-sketch-pad`) together with the
strokes, so a saved sketch can be opened again: read only first, and editable once the person asks to add to it.

When Sketch opens as its own page the theme sizes the canvas to the space that is left, by the canvas's
`data-zdz-fill` mark. On the dashboard the mark does nothing.
*/
if ( ! defined( 'ABSPATH' ) ) exit;
define( 'ZSP_VERSION', '1.1.0' );
define( 'ZSP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ZSP_NONCE', 'zsp_nonce' );

add_action( 'after_setup_theme', function () {
	if ( interface_exists( '\\Zorderz\\Widget_App_Interface' ) ) {
		class ZSP_App implements \Zorderz\Widget_App_Interface {
			public function get_config(): array {
				return [ 'id'=>'zdz-sketch-pad', 'nm'=>'Sketch', 'name'=>'Sketch', 'icon'=>'pencil',
					'desc'=>'Draw sketches, diagrams, and visual notes',
					'description'=>'Draw sketches, diagrams, and visual notes',
					'cat'=>'Tools', 'cc'=>'#CC79A7',
					'bridge_type'=>'inline_widget', 'order'=>52 ];
			}
			public function render_mobile_view( int $user_id ): void { echo '<p>Use the dashboard widget.</p>'; }
			public function render_dashboard_widget( int $user_id ): ?string {
				ob_start();
				wp_enqueue_style( 'zsp-widget-css', ZSP_PLUGIN_URL.'assets/css/widget.css', [], ZSP_VERSION );
				wp_enqueue_script( 'zsp-widget-js', ZSP_PLUGIN_URL.'assets/js/widget.js', [], ZSP_VERSION, true );
				wp_localize_script( 'zsp-widget-js', 'zspWidget', [
					'ajaxurl'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce(ZSP_NONCE), 'version'=>ZSP_VERSION ] );
				?>
				<div class="zsp-w" id="zsp-widget">
					<div class="zsp-w-tabs">
						<button class="zsp-w-tab zsp-w-tab-active" data-tab="draw">New Sketch</button>
						<button class="zsp-w-tab" data-tab="gallery">My Sketches</button>
					</div>
					<div class="zsp-w-panel" id="zsp-w-tab-draw">
						<div class="zsp-w-canvas-wrap" id="zsp-w-canvas-wrap">
							<span class="zsp-w-placeholder" id="zsp-w-placeholder">Draw here, or tap &#10138; to go full screen</span>
							<canvas class="zsp-w-canvas" id="zsp-w-canvas" data-zdz-fill="220"></canvas>
							<span class="zsp-w-canvas-hint" id="zsp-w-canvas-hint" aria-hidden="true">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
								Tap to draw
							</span>
						</div>
						<div class="zsp-w-toolbar">
							<button type="button" class="zsp-w-tool" id="zsp-w-undo" title="Undo" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/></svg></button>
							<button type="button" class="zsp-w-tool" id="zsp-w-redo" title="Redo" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 7v6h-6"/><path d="M3 17a9 9 0 0 1 9-9 9 9 0 0 1 6 2.3L21 13"/></svg></button>
							<div class="zsp-w-sep"></div>
							<button type="button" class="zsp-w-tool" id="zsp-w-clear" title="Clear" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg></button>
							<div class="zsp-w-sep"></div>
							<button type="button" class="zsp-w-tool zsp-w-tool-cta" id="zsp-w-expand" title="Open full-screen canvas"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg></button>
							<span class="zsp-w-status" id="zsp-w-status"></span>
						</div>
					</div>
					<div class="zsp-w-panel" id="zsp-w-tab-gallery" style="display:none;">
						<div id="zsp-w-gallery" class="zsp-w-gallery"><div class="zsp-w-loading">Loading sketches…</div></div>
					</div>
				</div>
				<?php
				return ob_get_clean();
			}
		}
		add_filter( 'zdz_register_apps', function ( $apps ) { $apps[] = new ZSP_App(); return $apps; } );
	}
}, 12 );

add_action( 'init', function () {
	// The widget posts zsp_* actions; each has a nopriv twin that refuses.
	add_action( 'wp_ajax_zsp_save_sketch', 'zsp_ajax_save_sketch' );
	add_action( 'wp_ajax_nopriv_zsp_save_sketch', 'zsp_deny_nopriv' );
	add_action( 'wp_ajax_zsp_list_sketches', 'zsp_ajax_list_sketches' );
	add_action( 'wp_ajax_nopriv_zsp_list_sketches', 'zsp_deny_nopriv' );
	add_action( 'wp_ajax_zsp_delete_sketch', 'zsp_ajax_delete_sketch' );
	add_action( 'wp_ajax_nopriv_zsp_delete_sketch', 'zsp_deny_nopriv' );
	add_action( 'wp_ajax_zsp_load_sketch', 'zsp_ajax_load_sketch' );
	add_action( 'wp_ajax_nopriv_zsp_load_sketch', 'zsp_deny_nopriv' );
} );

/** Somebody who has been signed out meanwhile. (Whether a sketch that is not saved yet is safe, the page knows, and adds.) */
function zsp_deny_nopriv() {
	$saving = 'zsp_save_sketch' === sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks one of two sentences
	wp_send_json_error( $saving ? 'You are signed out. Sign in and save again.' : 'You are signed out. Please sign in again.', 403 );
}

function zsp_ajax_save_sketch() {
	check_ajax_referer( ZSP_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) zsp_deny_nopriv();
	if ( ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( 'The sketch could not be saved. Please try again in a minute.' );
	if ( empty( $_FILES['image'] ) ) wp_send_json_error( 'The sketch did not arrive whole. Please try again in a minute.' );

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
	$canvas_data = wp_unslash( $_POST['canvas_data'] ?? '' );
	$safe = $title ? sanitize_file_name( $title ) : 'sketch';
	$_FILES['image']['name'] = "zsp-{$safe}-" . date('Ymd-His') . '.jpg';

	$att_id = media_handle_upload( 'image', 0, zdz_team_file_post(), zdz_team_file_overrides( [ 'mimes' => [ 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png' ] ] ) );
	if ( is_wp_error( $att_id ) ) {
		error_log( 'Sketch Pad: upload failed for user ' . get_current_user_id() . ': ' . $att_id->get_error_message() );
		wp_send_json_error( 'The sketch could not be saved. Please try again in a minute.' );
	}

	$url = wp_get_attachment_url( $att_id );
	$thumb = wp_get_attachment_image_url( $att_id, 'medium' );

	$media = ZDZ_User_Media::save( [
		'user_id'          => get_current_user_id(),
		'file_url'         => $url,
		'thumbnail_url'    => $thumb ?: $url,
		'filename'         => $_FILES['image']['name'],
		'media_type'       => 'sketch',
		'source_app'       => 'zdz-sketch-pad',
		'source_ref'       => 'sketch:' . $att_id,
		'title'            => $title ?: 'Untitled Sketch',
		'canvas_data'      => $canvas_data ?: null,
		'wp_attachment_id' => $att_id,
	] );
	if ( ! $media ) wp_send_json_error( 'The sketch could not be saved. Please try again in a minute.' ); // save() has logged the database's reason

	$stored = ZDZ_User_Media::get_by_id( (int) $media['id'] );   // its gated addresses, never the file's own
	wp_send_json_success( [ 'media_id' => $media['id'], 'file_url' => (string) ( $stored['file_url'] ?? '' ), 'thumbnail_url' => (string) ( $stored['thumbnail_url'] ?? '' ), 'title' => $media['title'] ] );
}

function zsp_ajax_list_sketches() {
	check_ajax_referer( ZSP_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) zsp_deny_nopriv();
	if ( ! class_exists( 'ZDZ_User_Media' ) ) { wp_send_json_success( [ 'sketches' => [] ] ); return; }
	$items = ZDZ_User_Media::get_user_media( get_current_user_id(), [
		'media_type' => 'sketch',
		'source_app' => 'zdz-sketch-pad',
		'limit'      => 20,
		'offset'     => (int)( $_POST['offset'] ?? 0 ),
	] );
	$out = array_map( function( $s ) {
		$meta = ! empty( $s['meta_json'] ) ? json_decode( $s['meta_json'], true ) : [];
		return [
			'id'            => (int) $s['id'],
			'title'         => $s['title'],
			'thumbnail_url' => $s['thumbnail_url'] ?: $s['file_url'],
			'file_url'      => $s['file_url'],
			'privacy'       => $s['privacy'],
			'created_at'    => $s['created_at'],
			'has_strokes'   => ! empty( $meta['canvas_data'] ),
		];
	}, $items );
	wp_send_json_success( [ 'sketches' => $out ] );
}

/**
 * Load a single sketch's full data including canvas strokes.
 */
function zsp_ajax_load_sketch() {
	check_ajax_referer( ZSP_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) zsp_deny_nopriv();
	$id = (int)( $_POST['media_id'] ?? 0 );
	if ( ! $id || ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( 'That sketch could not be opened. Please try again in a minute.' );
	$row = ZDZ_User_Media::get_by_id( $id );
	if ( ! $row || (int) $row['user_id'] !== get_current_user_id() ) {
		wp_send_json_error( 'That sketch is not there any more.' );
	}
	$meta = ! empty( $row['meta_json'] ) ? json_decode( $row['meta_json'], true ) : [];
	wp_send_json_success( [
		'id'            => (int) $row['id'],
		'title'         => $row['title'],
		'file_url'      => $row['file_url'],
		'thumbnail_url' => $row['thumbnail_url'] ?: $row['file_url'],
		'canvas_data'   => $meta['canvas_data'] ?? null,
		'created_at'    => $row['created_at'],
	] );
}

function zsp_ajax_delete_sketch() {
	check_ajax_referer( ZSP_NONCE, 'nonce' );
	if ( ! is_user_logged_in() ) zsp_deny_nopriv();
	$id = (int)( $_POST['media_id'] ?? 0 );
	if ( ! $id || ! class_exists( 'ZDZ_User_Media' ) ) wp_send_json_error( 'That sketch could not be deleted. Please try again in a minute.' );
	$deleted = ZDZ_User_Media::delete( $id, get_current_user_id() );
	if ( ! $deleted ) wp_send_json_error( 'That sketch could not be deleted. It may be gone already: reload the page to see.' );
	wp_send_json_success();
}
