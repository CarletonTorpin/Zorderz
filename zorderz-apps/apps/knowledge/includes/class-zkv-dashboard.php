<?php
/**
 * ZKV_Dashboard - the requests of the Knowledge app's own screens, and the questions it asks the Ai.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Dashboard {

	public function __construct() {
		// AJAX handlers (all require login — wp_ajax_ prefix, NOT wp_ajax_nopriv_)
		add_action( 'wp_ajax_zkv_preanalyze',       array( $this, 'ajax_preanalyze' ) );
		add_action( 'wp_ajax_zkv_upload_document',  array( $this, 'ajax_upload' ) );
		add_action( 'wp_ajax_zkv_search',           array( $this, 'ajax_search' ) );
		add_action( 'wp_ajax_zkv_list_documents',   array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_zkv_get_document',     array( $this, 'ajax_get' ) );
		add_action( 'wp_ajax_zkv_delete_document',  array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_zkv_get_categories',   array( $this, 'ajax_categories' ) );
		add_action( 'wp_ajax_zkv_download',         array( $this, 'ajax_download' ) );
		add_action( 'wp_ajax_zkv_paste_text',       array( $this, 'ajax_paste_text' ) );
		add_action( 'wp_ajax_zkv_reindex',          array( $this, 'ajax_reindex' ) );
		add_action( 'wp_ajax_zkv_save_settings',    array( $this, 'ajax_save_settings' ) );
		add_action( 'wp_ajax_zkv_get_settings',     array( $this, 'ajax_get_settings' ) );
		add_action( 'wp_ajax_zkv_update_context',   array( $this, 'ajax_update_context' ) );
		add_action( 'wp_ajax_zkv_update_details',   array( $this, 'ajax_update_details' ) );   // rename / re-file
		add_action( 'wp_ajax_zkv_diagnostic',       array( $this, 'ajax_diagnostic' ) );
		add_action( 'wp_ajax_zkv_toggle_pricing',   array( $this, 'ajax_toggle_pricing' ) );
		add_action( 'wp_ajax_zkv_upload_from_chat', array( $this, 'ajax_upload_from_chat' ) );

		// The browser reads a PDF's text where the server cannot (no pdftotext).
		add_action( 'wp_ajax_zkv_check_chunks',      array( $this, 'ajax_check_chunks' ) );
		add_action( 'wp_ajax_zkv_browser_chunks',    array( $this, 'ajax_browser_chunks' ) );

		// Private transcripts: the administrators' queue, and sharing by whoever speaks in one. Each handler works out for
		// itself what the caller may do; hiding a button decides nothing.
		add_action( 'wp_ajax_zkv_transcript_queue',   array( $this, 'ajax_transcript_queue' ) );
		add_action( 'wp_ajax_zkv_transcript_confirm', array( $this, 'ajax_transcript_confirm' ) );
		add_action( 'wp_ajax_zkv_transcript_detected',        array( $this, 'ajax_transcript_detected' ) );
		add_action( 'wp_ajax_zkv_transcript_confirm_parties', array( $this, 'ajax_transcript_confirm_parties' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_detected',        array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_confirm_parties', array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_zkv_transcript_reject',  array( $this, 'ajax_transcript_reject' ) );
		add_action( 'wp_ajax_zkv_transcript_bind',    array( $this, 'ajax_transcript_bind' ) );
		add_action( 'wp_ajax_zkv_transcript_unbind',  array( $this, 'ajax_transcript_unbind' ) );
		add_action( 'wp_ajax_zkv_transcript_context', array( $this, 'ajax_transcript_context' ) );
		add_action( 'wp_ajax_zkv_vault_users',        array( $this, 'ajax_vault_users' ) );
		add_action( 'wp_ajax_zkv_transcript_lines',   array( $this, 'ajax_transcript_lines' ) );
		add_action( 'wp_ajax_zkv_share_create',       array( $this, 'ajax_share_create' ) );
		add_action( 'wp_ajax_zkv_share_revoke',       array( $this, 'ajax_share_revoke' ) );
		// Private documents, the recovery code, outside links.
		add_action( 'wp_ajax_zkv_set_private',        array( $this, 'ajax_set_private' ) );
		add_action( 'wp_ajax_zkv_private_status',     array( $this, 'ajax_private_status' ) );
		add_action( 'wp_ajax_zkv_private_code',       array( $this, 'ajax_private_code' ) );
		add_action( 'wp_ajax_zkv_private_saved',      array( $this, 'ajax_private_saved' ) );
		add_action( 'wp_ajax_zkv_private_unlock',     array( $this, 'ajax_private_unlock' ) );
		add_action( 'wp_ajax_zkv_link_create',        array( $this, 'ajax_link_create' ) );
		add_action( 'wp_ajax_zkv_link_revoke',        array( $this, 'ajax_link_revoke' ) );
		add_action( 'wp_ajax_zkv_discard_temp',       array( $this, 'ajax_discard_temp' ) );

		// Every one of them refuses a signed-out visitor.
		add_action( 'wp_ajax_nopriv_zkv_preanalyze',       array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_download',         array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_paste_text',       array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_upload_document',  array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_search',           array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_list_documents',   array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_get_document',     array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_delete_document',  array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_get_categories',   array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_toggle_pricing',    array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_upload_from_chat',  array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_queue',   array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_confirm', array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_reject',  array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_bind',    array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_unbind',  array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_context', array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_vault_users',        array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_transcript_lines',   array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_share_create',       array( $this, 'deny_nopriv' ) );
		add_action( 'wp_ajax_nopriv_zkv_share_revoke',       array( $this, 'deny_nopriv' ) );
		foreach ( array( 'set_private', 'private_status', 'private_code', 'private_saved', 'private_unlock', 'link_create', 'link_revoke', 'discard_temp' ) as $a ) {
			add_action( 'wp_ajax_nopriv_zkv_' . $a, array( $this, 'deny_nopriv' ) );
		}

		// Hide vault files from media library.
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_media_library' ) );
	}

	/**
	 * Refuse a signed-out visitor. WordPress sends them nowhere without this hook; with it they get a plain 403.
	 */
	public function deny_nopriv() {
		status_header( 403 );
		wp_send_json_error( 'Authentication required.', 403 );
	}

	// ──────────────────────────────────────────────────────────────
	//  Helpers
	// ──────────────────────────────────────────────────────────────

	private function check_access() {
		if ( ! is_user_logged_in() ) { return false; }
		// The platform's own answer: does this account hold the app?
		if ( is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
			return ZDZ_Plugin_API::user_can_access_app( get_current_user_id(), 'knowledge-vault' );
		}
		return current_user_can( 'manage_options' ) || current_user_can( 'zdz_access_app' );
	}

	private function is_admin_user( $user_id = null ) {
		$user_id = $user_id ?: get_current_user_id();
		if ( class_exists( 'ZDZ_User_Roles' ) ) {
			$user  = get_userdata( $user_id );
			$roles = (array) ( $user ? $user->roles : array() );
			$role  = ! empty( $roles ) ? $roles[0] : '';
			return ZDZ_User_Roles::is_admin_role( $role );
		}
		return user_can( $user_id, 'manage_options' );
	}

	private function visibility_sql( $alias = 'd' ) {
		// The one access rule, in view mode: whoever speaks in a transcript, or was given all of it, sees it; administrators
		// see every other document, and everyone else the ones for all employees.
		if ( class_exists( 'ZKV_ACL' ) ) {
			return ZKV_ACL::sql_where_view( get_current_user_id(), $alias );
		}
		// The rule is not loaded: no transcript for anyone.
		if ( $this->is_admin_user() ) { return " AND {$alias}.visibility <> 'transcript_private'"; }
		return " AND {$alias}.visibility = 'all_employees'";
	}

	/** The same content is there, in a document that this person may not open. */
	private static function there_and_closed(): string {
		return __( 'This is in the Vault already, in a document that is not open to you. Ask an administrator.', 'zorderz' );
	}

	private function allowed_mimes() {
		return array(
			'pdf'      => 'application/pdf',
			'txt'      => 'text/plain',
			'md'       => 'text/markdown',
			'csv'      => 'text/csv',
			'doc'      => 'application/msword',
			'docx'     => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'      => 'application/vnd.ms-excel',
			'xlsx'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'webp'     => 'image/webp',
			'heic'     => 'image/heic',
			// Transcript & caption formats.
			'srt'      => 'application/x-subrip',
			'vtt'      => 'text/vtt',
			'itt'      => 'application/xml',
			'sbv'      => 'text/plain',
			'ass'      => 'text/plain',
			'ssa'      => 'text/plain',
			'sub'      => 'text/plain',
			'lrc'      => 'text/plain',
			'xml'      => 'application/xml',
			'json'     => 'application/json',
			'rtf'      => 'application/rtf',
		);
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: look at a file as soon as it is chosen
	//
	//  Stores it in the Vault folder, reads a little of its text, and asks
	//  the Ai for a title, a category, and a description to fill the form
	//  with. The upload that follows uses the stored file (by transient).
	// ──────────────────────────────────────────────────────────────

	public function ajax_preanalyze() {
		ob_start();

		// Catch ALL errors including fatal-level ones in PHP 8+.
		try {

		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { ob_end_clean(); wp_send_json_error( 'Access denied.' ); }
		if ( ! ZKV_ACL::may_upload( get_current_user_id() ) ) { ob_end_clean(); wp_send_json_error( ZKV_ACL::no_upload() ); }

		if ( empty( $_FILES['file'] ) ) {
			ob_end_clean();
			wp_send_json_error( 'No file provided.' );
		}

		$file = $_FILES['file'];
		if ( ! empty( $file['size'] ) && (int) $file['size'] > ZKV_MAX_UPLOAD_BYTES ) {
			ob_end_clean();
			wp_send_json_error( 'File exceeds ' . size_format( ZKV_MAX_UPLOAD_BYTES ) . ' limit.' );
		}

		// Keep private: nothing is done with the file here. It is not stored (a plain copy would wait in the Vault folder for
		// the form), not read, and not sent anywhere. The form gets the file's name as its title, and the upload sends the file
		// itself, straight to encryption.
		if ( '1' === sanitize_text_field( wp_unslash( $_POST['private'] ?? '' ) ) ) {
			ob_end_clean();
			wp_send_json_success( array(
				'temp_key'    => '',
				'suggestions' => array( 'title' => $this->filename_to_title( (string) ( $file['name'] ?? '' ) ), 'category' => '', 'description' => '' ),
				'duplicate'   => null,
				'private'     => true,
			) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Ensure vault dir exists.
		if ( function_exists( 'zkv_create_secure_vault_dir' ) ) {
			zkv_create_secure_vault_dir();
		}

		// Upload to protected vault directory.
		$vault_filter = function( $uploads ) {
			$uploads['path'] = ZKV_VAULT_DIR;
			$uploads['url']  = ZKV_VAULT_URL;
			$uploads['subdir'] = '';
			return $uploads;
		};
		add_filter( 'upload_dir', $vault_filter );
		$result = wp_handle_upload( $file, array( 'test_form' => false, 'mimes' => $this->allowed_mimes(), 'unique_filename_callback' => array( 'ZKV_File_Names', 'upload_name_cb' ) ) ); // a random name
		remove_filter( 'upload_dir', $vault_filter );

		if ( ! empty( $result['error'] ) ) {
			ob_end_clean();
			wp_send_json_error( $result['error'] );
		}

		// Compute content hash for duplicate detection.
		$file_hash = hash_file( 'sha256', $result['file'] );

		// Check for duplicate — same content hash = exact same file.
		global $wpdb;
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, title, original_name FROM {$wpdb->prefix}zkv_documents WHERE file_hash = %s AND is_private = 0 LIMIT 1",
			$file_hash
		), ARRAY_A );

		$duplicate_info = null;
		if ( $existing ) {
			$seen           = ZKV_ACL::title_for( get_current_user_id(), (int) $existing['id'] );
			$duplicate_info = array(
				'id'    => (int) $existing['id'],
				'title' => $seen,   // '' when this person may not open it: that it is there is enough
				'name'  => '' !== $seen ? $existing['original_name'] : '',
			);
		}

		// Store file info in a transient so ajax_upload can reuse it.
		$temp_key = 'zkv_temp_' . get_current_user_id() . '_' . md5( $file['name'] );
		set_transient( $temp_key, array(
			'file'      => $result['file'],
			'url'       => $result['url'],
			'type'      => $result['type'],
			'name'      => $file['name'],
			'size'      => filesize( $result['file'] ),
			'file_hash' => $file_hash,
		), 30 * MINUTE_IN_SECONDS );
		// Noted, so an abandoned form's file is removed (ZKV_Private::sweep, hourly) or Cleared at once.
		if ( class_exists( 'ZKV_Private' ) ) { ZKV_Private::temp_add( $result['file'] ); }

		// Quick text extraction (first 4K chars for speed).
		$text = '';
		if ( class_exists( 'ZKV_Indexer' ) ) {
			$text = ZKV_Indexer::quick_extract( $result['file'], $result['type'], 4000 );   // without words: ''
			error_log( 'ZKV preanalyze: Extracted ' . strlen( $text ) . ' chars from ' . $result['type'] . ' file.' );
		}

		// For image-only PDFs, try vision (send first page to Ai).
		$vision_b64 = null;
		if ( empty( trim( $text ) ) && $result['type'] === 'application/pdf'
		     && class_exists( 'ZKV_PDF_Reader' )
		     && ZKV_PDF_Reader::is_image_only( $result['file'] ) ) {
			$page_images = ZKV_PDF_Reader::extract_page_images( $result['file'], 1, 800 );
			if ( ! empty( $page_images ) ) {
				$vision_b64 = $page_images[0];
				error_log( 'ZKV preanalyze: Image-only PDF detected, sending first page to vision Ai.' );
			}
		} elseif ( '' === trim( $text ) && 0 === strpos( (string) $result['type'], 'image/' ) && class_exists( 'ZKV_Indexer' ) ) {
			// A photo: it is looked at, and not named after its file.
			$vision_b64 = ZKV_Indexer::picture( $result['file'], 1000 );
		}

		// Call fast Ai for suggestions.
		$suggestions = $this->get_ai_suggestions( $file['name'], $result['type'], $text, $vision_b64 );

		ob_end_clean();
		wp_send_json_success( array(
			'temp_key'    => $temp_key,
			'suggestions' => $suggestions,
			'duplicate'   => $duplicate_info,
		) );

		} catch ( \Throwable $e ) {
			ob_end_clean();
			error_log( 'ZKV: a chosen file could not be looked at: ' . $e->getMessage() . ' in ' . basename( $e->getFile() ) . ':' . $e->getLine() );
			wp_send_json_error( 'The file could not be read just now. You can still upload it.' );
		}
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: the whole road a document takes to the Ai, tried step by step, for an administrator. No button: run it in the
	//  browser's console on the Knowledge screen:
	//  fetch(zkvData.ajaxUrl,{method:'POST',body:new URLSearchParams({action:'zkv_diagnostic',nonce:zkvData.nonce})}).then(r=>r.json()).then(console.log)
	// ──────────────────────────────────────────────────────────────

	public function ajax_diagnostic() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( 'Admin only.' ); }

		$report = array();

		// 1. Check exec() availability.
		$report['exec_available'] = ZKV_Indexer::exec_allowed();

		// 2. Check pdftotext.
		$bin = ZKV_Indexer::pdftotext_bin();
		$report['pdftotext_path'] = '' !== $bin ? $bin : 'not at a fixed path (indexing tries "pdftotext" on the PATH)';
		if ( '' !== $bin && ! $report['exec_available'] ) {
			$report['pdftotext_path'] .= ' (installed, but exec() is disabled so it cannot run)'; // sentinel:allow diagnostic text only; nothing is executed here
		}

		// 3. Check ZDZ_Core_Poe.
		$report['poe_class_exists'] = class_exists( 'ZDZ_Core_Poe' );

		// 4. Check API key (properly decrypted).
		$has_key = false;
		$key = self::get_poe_api_key();
		$has_key = ! empty( $key );
		if ( self::poe_managed() ) {
			// Managed on Zorderz → Credentials: report it as set, print no part of it.
			$report['poe_api_key'] = $has_key ? 'SET (managed)' : 'EMPTY';
		} else {
			$report['poe_api_key'] = $has_key ? 'SET (' . strlen( $key ) . ' chars, starts with ' . substr( $key, 0, 6 ) . '...)' : 'EMPTY';
		}
		$report['poe_key_source'] = self::key_source();

		// 5. The model calls really use (the stored choice through approved_model(), else the
		// registry's slot), and the live test below uses it too.
		$stored = (string) get_option( 'zkv_ai_model', '' );
		$report['ai_model'] = ( '' !== self::get_ai_model() ? self::get_ai_model() : 'none configured' )
			. ' (stored: ' . ( '' !== $stored ? $stored : 'none, platform model' )
			. '; roster: ' . ( self::model_choices() ? count( self::model_choices() ) . ( 1 === count( self::model_choices() ) ? ' model' : ' models' ) : 'not set, any handle' ) . ')';

		// 6. A live question, on the road documents take.
		$report['ai_road'] = self::ai_words();
		if ( self::ai_ready() ) {
			try {
				$start = microtime( true );
				$test_response = self::poe_query( $key, 'Reply with exactly: {"status":"ok"}', self::get_ai_model() );
				$elapsed = round( ( microtime( true ) - $start ) * 1000 );
				$report['poe_test_response'] = substr( $test_response, 0, 200 );
				$report['poe_test_ms'] = $elapsed;
			} catch ( \Throwable $e ) {
				$report['poe_test_error'] = $e->getMessage();
			}
		} else {
			$report['poe_test_response'] = 'SKIPPED: no Ai is set up';
		}

		// 7. ZKV classes loaded.
		$report['classes'] = array(
			'ZKV_Indexer'    => class_exists( 'ZKV_Indexer' ),
			'ZKV_Categories' => class_exists( 'ZKV_Categories' ),
			'ZKV_Dashboard'  => class_exists( 'ZKV_Dashboard' ),
			'ZKV_PDF_Reader' => class_exists( 'ZKV_PDF_Reader' ),
		);

		// 8. Vision pipeline diagnostics.
		$vision = array();
		$vision['imagick_available'] = class_exists( 'Imagick' );
		$vision['gd_available']      = function_exists( 'imagecreatetruecolor' );

		if ( $vision['imagick_available'] ) {
			try {
				$im = new \Imagick();
				$vision['imagick_formats'] = implode( ', ', array_slice( $im->queryFormats( 'PDF*' ), 0, 5 ) );
				if ( empty( $vision['imagick_formats'] ) ) {
					$vision['imagick_pdf_support'] = 'NO: PDF format not supported (Ghostscript missing)';
				} else {
					$vision['imagick_pdf_support'] = 'YES';
				}
				$im->destroy();
			} catch ( \Throwable $e ) {
				$vision['imagick_error'] = $e->getMessage();
			}
		}

		// 9. Try to find and test a real PDF in the vault.
		global $wpdb;
		$test_doc = $wpdb->get_row(
			// Page 1 goes to the Ai service below - only a document every employee may see, never a Private one.
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE mime_type = 'application/pdf' AND visibility = 'all_employees' AND is_private = 0 ORDER BY id DESC LIMIT 1",
			ARRAY_A
		);

		if ( $test_doc ) {
			// Resolve URL to filesystem path if needed.
			$pdf_path = $test_doc['file_url'];
			if ( ! empty( $pdf_path ) && ! file_exists( $pdf_path ) && strpos( $pdf_path, 'http' ) === 0 ) {
				$upload_dir = wp_upload_dir();
				$pdf_path = str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], $pdf_path );
			}
			// Also try via attachment_id.
			if ( ! file_exists( $pdf_path ) && ! empty( $test_doc['attachment_id'] ) ) {
				$att_path = get_attached_file( (int) $test_doc['attachment_id'] );
				if ( $att_path && file_exists( $att_path ) ) { $pdf_path = $att_path; }
			}
			$vision['test_pdf_id']    = $test_doc['id'];
			$vision['test_pdf_title'] = $test_doc['title'];
			$vision['test_pdf_path']  = $pdf_path;
			$vision['test_pdf_exists'] = file_exists( $pdf_path );

			if ( file_exists( $pdf_path ) && class_exists( 'ZKV_PDF_Reader' ) ) {
				$vision['is_image_only'] = ZKV_PDF_Reader::is_image_only( $pdf_path );

				// Try image extraction.
				try {
					$start = microtime( true );
					$images = ZKV_PDF_Reader::extract_page_images( $pdf_path, 1, 600 );
					$elapsed = round( ( microtime( true ) - $start ) * 1000 );
					$vision['extract_time_ms'] = $elapsed;
					$vision['images_extracted'] = count( $images );
					if ( ! empty( $images ) ) {
						$vision['first_image_size'] = strlen( $images[0] ) . ' bytes base64';
						// Decode to check dimensions.
						$raw = base64_decode( $images[0] );
						$gd = function_exists( 'imagecreatefromstring' ) ? @imagecreatefromstring( $raw ) : false;
						if ( $gd ) {
							$vision['first_image_dims'] = imagesx( $gd ) . 'x' . imagesy( $gd );
							unset( $gd );
						}

						// Try sending to Ai vision.
						if ( self::ai_ready() ) {
							$vision_content = array(
								array( 'type' => 'image_url', 'image_url' => array( 'url' => 'data:image/jpeg;base64,' . $images[0] ) ),
								array( 'type' => 'text', 'text' => 'Read the first line of text visible in this document image. Reply with ONLY that text, nothing else.' ),
							);
							$start2 = microtime( true );
							$vision_response = self::poe_query( $key, $vision_content );
							$vision['ai_vision_ms'] = round( ( microtime( true ) - $start2 ) * 1000 );
							$vision['ai_vision_response'] = substr( $vision_response, 0, 300 );
						}
					} else {
						$vision['extraction_failed'] = 'No images returned: check Imagick/GD';
					}
				} catch ( \Throwable $e ) {
					$vision['extract_error'] = $e->getMessage() . ' in ' . basename( $e->getFile() ) . ':' . $e->getLine();
				}
			}
		} else {
			$vision['test_pdf'] = 'No PDFs found in vault';
		}

		$report['vision'] = $vision;

		wp_send_json_success( $report );
	}

	/**
	 * AJAX (administrators): mark a document as a price source, or take the mark off.
	 */
	public function ajax_toggle_pricing() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Admin access required.' );
		}

		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 ) {
			wp_send_json_error( 'Invalid document ID.' );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'zkv_documents';

		// Get current value.
		$current = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT is_pricing_authority FROM {$table} WHERE id = %d",
			$doc_id
		) );

		// Toggle.
		$new_value = $current ? 0 : 1;

		// Only a document filed in a category for prices may be marked, where the business has one. The mark can always be
		// taken off.
		if ( 1 === $new_value && class_exists( 'ZKV_Private' ) && ZKV_Private::is_private( $doc_id ) ) {
			wp_send_json_error( 'A Private document is never read by the chat, so it can\'t be a pricing source.' );
		}
		if ( 1 === $new_value && ! self::doc_in_pricing_folder( $doc_id ) ) {
			wp_send_json_error( sprintf( 'Only a document filed under “%s” can be a price source. Move it there first, then mark it.', implode( '” or “', self::pricing_folders() ) ) );
		}

		$wpdb->update(
			$table,
			array( 'is_pricing_authority' => $new_value, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $doc_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		// The chat's list of price sources is stale now.
		if ( class_exists( 'ZKV_Bridge' ) ) {
			ZKV_Bridge::invalidate_cache();
		}

		wp_send_json_success( array(
			'document_id'          => $doc_id,
			'is_pricing_authority' => $new_value,
			'message'              => $new_value ? 'Marked as a price source.' : 'No longer a price source.',
		) );
	}

	// ══════════════════════════════════════════════════════════════
	//  Which documents may be a price source
	// ══════════════════════════════════════════════════════════════

	/**
	 * The categories a price source must be filed in: the business's own (knowledge.yml documents.price_categories), else
	 * "pricing-documents". Filter `zkv_pricing_category_slugs`.
	 *
	 * @return string[] category slugs
	 */
	public static function pricing_category_slugs() {
		$own   = class_exists( 'ZKV_Pack' ) ? ZKV_Pack::words( 'price_categories' ) : array();
		$slugs = apply_filters( 'zkv_pricing_category_slugs', $own ? $own : array( 'pricing-documents' ) );
		return array_values( array_filter( array_map( 'sanitize_title', (array) $slugs ) ) );
	}

	/** Those of them this site has, by name. @return string[] labels */
	public static function pricing_folders() {
		$out = array();
		foreach ( class_exists( 'ZKV_Categories' ) ? ZKV_Categories::get_all() : array() as $c ) {
			if ( in_array( (string) $c['slug'], self::pricing_category_slugs(), true ) ) { $out[] = (string) $c['label']; }
		}
		return $out;
	}

	/** May this document be a price source? It is filed in one of those categories, or the site has none of them. */
	public static function doc_in_pricing_folder( $doc_id ) {
		global $wpdb;
		if ( ! self::pricing_folders() ) { return true; }
		$slug = $wpdb->get_var( $wpdb->prepare(
			"SELECT c.slug FROM {$wpdb->prefix}zkv_documents d
			 LEFT JOIN {$wpdb->prefix}zkv_categories c ON c.id = d.category_id
			 WHERE d.id = %d",
			(int) $doc_id
		) );
		return $slug && in_array( $slug, self::pricing_category_slugs(), true );
	}

	/**
	 * AJAX: file a document given to the chat. The file comes base64-encoded.
	 *
	 * POST: nonce; file_data (base64); filename; mime_type; and, each optional, title, context, category_slug.
	 */
	public function ajax_upload_from_chat() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );

		if ( ! $this->check_access() ) {
			wp_send_json_error( 'Access denied.' );
		}
		if ( ! ZKV_ACL::may_upload( get_current_user_id() ) ) {
			wp_send_json_error( ZKV_ACL::no_upload() );
		}

		$file_data = $_POST['file_data'] ?? '';
		$filename  = sanitize_file_name( $_POST['filename'] ?? '' );
		$mime_type = sanitize_text_field( wp_unslash( $_POST['mime_type'] ?? '' ) );

		if ( empty( $file_data ) || empty( $filename ) ) {
			wp_send_json_error( 'Missing file_data or filename.' );
		}

		// Decode base64.
		$decoded = base64_decode( $file_data, true );
		if ( false === $decoded ) {
			wp_send_json_error( 'Invalid base64 file data.' );
		}

		// Check file size.
		$file_size = strlen( $decoded );
		if ( $file_size > ZKV_MAX_UPLOAD_BYTES ) {
			wp_send_json_error( 'File exceeds ' . size_format( ZKV_MAX_UPLOAD_BYTES ) . ' limit.' );
		}

		// Validate MIME type against allowed list.
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$allowed = $this->allowed_mimes();
		$mime_ok = false;
		foreach ( $allowed as $exts => $allowed_mime ) {
			$ext_list = explode( '|', $exts );
			if ( in_array( $ext, $ext_list, true ) ) {
				$mime_ok = true;
				if ( empty( $mime_type ) ) {
					$mime_type = $allowed_mime;
				}
				break;
			}
		}
		if ( ! $mime_ok ) {
			wp_send_json_error( 'File type not allowed: .' . $ext );
		}

		// Ensure vault directory exists.
		if ( function_exists( 'zkv_create_secure_vault_dir' ) ) {
			zkv_create_secure_vault_dir();
		}

		// Stored under a random name (ZKV_File_Names); the row keeps $filename as the name a person sees and downloads.
		$safe_name = ZKV_File_Names::random_name( $filename );
		$file_path = ZKV_VAULT_DIR . '/' . $safe_name;
		$written   = file_put_contents( $file_path, $decoded );

		if ( false === $written ) {
			wp_send_json_error( 'Failed to write file to vault.' );
		}

		// Compute hash for duplicate detection.
		$file_hash = hash( 'sha256', $decoded );

		global $wpdb;

		// Check for duplicates.
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, title FROM {$wpdb->prefix}zkv_documents WHERE file_hash = %s LIMIT 1",
			$file_hash
		), ARRAY_A );

		if ( $existing ) {
			// Clean up the file we just wrote.
			@unlink( $file_path );
			$seen = ZKV_ACL::title_for( get_current_user_id(), (int) $existing['id'] );
			wp_send_json_error( '' !== $seen ? 'Duplicate file: already exists as "' . $seen . '" (ID: ' . $existing['id'] . ').' : self::there_and_closed() );
		}

		// Determine category.
		$category_id = null;
		$cat_slug = sanitize_title( $_POST['category_slug'] ?? '' );
		if ( ! empty( $cat_slug ) && class_exists( 'ZKV_Categories' ) ) {
			$cat = ZKV_Categories::get_by_slug( $cat_slug );
			if ( $cat ) {
				$category_id = (int) $cat['id'];
			}
		}

		// Create document record.
		$title   = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$context = sanitize_textarea_field( wp_unslash( $_POST['context'] ?? '' ) );

		if ( empty( $title ) ) {
			$title = pathinfo( $filename, PATHINFO_FILENAME );
			$title = str_replace( array( '-', '_' ), ' ', $title );
			$title = ucwords( $title );
		}

		$user_id = get_current_user_id();

		$wpdb->insert( $wpdb->prefix . 'zkv_documents', array(
			'attachment_id'        => 0,
			'uploaded_by'          => $user_id,
			'slug'                 => '',
			'title'                => $title,
			'original_name'        => $filename,
			'mime_type'            => $mime_type,
			'file_size'            => $file_size,
			'file_url'             => $file_path,
			'file_hash'            => $file_hash,
			'source_type'          => 'chat_upload',
			'description'          => '',
			'user_context'         => $context,
			'category_id'          => $category_id,
			'status'               => 'pending',
			'visibility'           => 'all_employees',
			'version'              => 1,
			'created_at'           => current_time( 'mysql' ),
			'updated_at'           => current_time( 'mysql' ),
		), array( '%d','%d','%s','%s','%s','%s','%d','%s','%s','%s','%s','%s','%d','%s','%s','%d','%s','%s' ) );

		$doc_id = $wpdb->insert_id;

		if ( ! $doc_id ) {
			@unlink( $file_path );
			wp_send_json_error( 'Failed to create document record.' );
		}

		// Schedule background indexing.
		wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( $doc_id ) );

		wp_send_json_success( array(
			'document_id' => $doc_id,
			'title'       => $title,
			'status'      => 'pending',
			'message'     => 'Document uploaded from chat. Ai indexing scheduled.',
		) );
	}

	/**
	 * Ask the Ai for a title, a category, and a description.
	 */
	private function get_ai_suggestions( $filename, $mime, $text, $vision_b64 = null ) {
		$defaults = array(
			'title'       => $this->filename_to_title( $filename ),
			'category'    => '',
			'description' => '',
		);

		// Get the Poe API key (properly decrypted).
		$api_key = self::get_poe_api_key();
		if ( ! self::ai_ready() ) {
			error_log( 'ZKV preanalyze: no Ai is set up, so its suggestions are skipped.' );
			return $defaults;
		}

		// Build category list for the Ai.
		$cats = class_exists( 'ZKV_Categories' ) ? ZKV_Categories::get_all() : array();
		$cat_list = '';
		foreach ( $cats as $c ) {
			$cat_list .= '- ' . $c['slug'] . ' (' . $c['label'] . '): ' . ( $c['description'] ?? '' ) . "\n";
		}

		error_log( 'ZKV preanalyze: Extracted ' . strlen( $text ) . ' chars of text. Categories: ' . count( $cats ) . '. Asking the Ai...' );

		// This app's own instructions, then what is the document's: the coder looks for names in the second.
		$prompt = array( array( 'type' => 'text', 'company' => true, 'text' => "You are a document classifier. Analyze this file and respond with ONLY a JSON object:
{
  \"title\": \"Short title, max 5 words, professional\",
  \"category_slug\": \"best-matching-slug-from-list-below\",
  \"description\": \"One sentence describing what this document is about\"
}

CATEGORIES:
{$cat_list}

TITLE RULES: Max 5 words. Keep names/numbers if useful. No dates, no file extensions, no ALL CAPS.
DESCRIPTION: only what is there, never a guess. If nothing of the file could be read, leave it empty.
Examples: \"Parking Rules\" not \"2026-01-15-parking-rules-v2.pdf\"
\"Holiday Schedule\" not \"2026 01 15 Holiday schedule\"

Respond with ONLY the JSON object." ), array( 'type' => 'text', 'text' => 'File: ' . ZKV_Indexer::name_for_ai( (string) $filename ) . " ({$mime})
" . ( '' !== trim( $text ) ? "Content preview:\n---\n{$text}\n---" : ( $vision_b64 ? 'A picture of its first page follows.' : 'Nothing could be read in it yet: go by its name alone.' ) ) ) );

		// An image-only PDF goes with a picture of its first page.
		if ( ! empty( $vision_b64 ) ) {
			array_push( $prompt, array( 'type' => 'image_url', 'image_url' => array( 'url' => 'data:image/jpeg;base64,' . $vision_b64 ) ) );
		}
		$response = self::poe_query( $api_key, $prompt, self::get_ai_model() );

		if ( strpos( $response, 'Error:' ) === 0 ) {
			error_log( 'ZKV preanalyze: the Ai returned an error (' . strlen( $response ) . ' bytes).' );
			return $defaults;
		}

		error_log( 'ZKV preanalyze: the Ai answered (' . strlen( $response ) . ' chars). Parsing JSON...' );

		$parsed = self::parse_llm_json( $response );
		if ( ! $parsed || ! is_array( $parsed ) ) {
			error_log( 'ZKV preanalyze: the answer was not JSON.' );
			return $defaults;
		}

		return array(
			'title'       => sanitize_text_field( $parsed['title'] ?? $defaults['title'] ),
			'category'    => sanitize_text_field( $parsed['category_slug'] ?? '' ),
			'description' => '' !== trim( $text ) || $vision_b64 ? sanitize_text_field( $parsed['description'] ?? '' ) : '',   // of a file nobody could read: nothing
		);
	}

	/**
	 * Is the Ai gateway key managed on Zorderz → Credentials? While it is, the settings
	 * screens show a note instead of the key field and saving never touches zkv_poe_api_key
	 * (the Credentials screen writes that row itself and refuses other writes). False when
	 * the credentials layer is absent.
	 */
	public static function poe_managed(): bool {
		return self::cred_managed( 'poe' );
	}

	/**
	 * Did this submit come from a form opened while $svc was managed (its hidden
	 * zdz_cred_managed[$svc] marker)? Then the stored rows are left alone even if the
	 * administrator pressed Undo on the Credentials screen since. A presence check only;
	 * no other POST value is read.
	 */
	public static function managed_posted( string $svc ): bool {
		return isset( $_POST['zdz_cred_managed'] ) && is_array( $_POST['zdz_cred_managed'] ) // phpcs:ignore WordPress.Security.NonceVerification -- the caller verified the form's nonce
			&& ! empty( $_POST['zdz_cred_managed'][ $svc ] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** Is $svc managed on Zorderz → Credentials? */
	public static function cred_managed( string $svc ): bool {
		return class_exists( 'ZDZ_Core_Credentials' )
			&& is_callable( array( 'ZDZ_Core_Credentials', 'engaged' ) )
			&& ZDZ_Core_Credentials::engaged( $svc );
	}

	/**
	 * The mail-in Microsoft 365 app (zkv_mail_config[tenant_id], [client_id],
	 * zkv_mail_secret) belongs to the Credentials screen while ms_vault_mail is managed
	 * there, or when the submit came from a form that showed it managed.
	 */
	public static function mail_app_locked(): bool {
		return self::cred_managed( 'ms_vault_mail' ) || self::managed_posted( 'ms_vault_mail' );
	}

	/** Where the Credentials screen lives. */
	private static function credentials_url(): string {
		$page = ( class_exists( 'ZDZ_Core_Credentials' ) && is_callable( array( 'ZDZ_Core_Credentials', 'page_url' ) ) )
			? (string) ZDZ_Core_Credentials::page_url() : '';
		return '' !== $page ? $page : admin_url( 'admin.php?page=zdz-core-credentials' );
	}

	/** The one line shown in place of the mail-in app fields while they are managed. */
	public static function managed_app_note_html(): string {
		return sprintf(
			/* translators: %s: link to the Credentials screen */
			esc_html__( 'Managed in %s, one set for every app.', 'zorderz' ),
			'<a href="' . esc_url( self::credentials_url() ) . '">' . esc_html__( 'Zorderz → Credentials', 'zorderz' ) . '</a>'
		);
	}

	/** The one line shown in place of the Ai gateway key field while it is managed. */
	public static function managed_note_html(): string {
		return sprintf(
			/* translators: %s: link to the Credentials screen */
			esc_html__( 'Managed in %s, one key for every app.', 'zorderz' ),
			'<a href="' . esc_url( self::credentials_url() ) . '">' . esc_html__( 'Zorderz → Credentials', 'zorderz' ) . '</a>'
		);
	}

	/**
	 * Get the Ai gateway (Poe) key.
	 *
	 *   1. The platform's credential store first (ZDZ_Core_Settings::get_credential) —
	 *      the key Zorderz → Credentials and Zorderz → Settings keep for every app.
	 *   2. This app's own copy (zkv_poe_api_key — encrypted or plaintext) only when the
	 *      platform holds none. While the key is managed on Credentials this copy is
	 *      kept equal to the platform's, so the order never changes the key in use.
	 * A missing key returns '' and callers degrade honestly (Ai suggestions skipped).
	 * Never logged, printed or sent to a browser.
	 */
	public static function get_poe_api_key() {
		$key = self::platform_key();
		if ( '' !== $key ) { return $key; }

		$own_key = get_option( 'zkv_poe_api_key', '' );
		if ( ! empty( $own_key ) ) {
			$decrypted = self::decrypt_key( $own_key );
			if ( ! empty( $decrypted ) ) { return $decrypted; }
			// Or it is stored as typed.
			if ( strlen( $own_key ) > 30 ) { return $own_key; }
		}

		return '';
	}

	/** The platform's Ai gateway key (Zorderz → Credentials / Settings), or ''. Server-side only. */
	private static function platform_key(): string {
		if ( ! class_exists( 'ZDZ_Core_Settings' ) ) {
			return '';
		}
		if ( is_callable( array( 'ZDZ_Core_Settings', 'get_credential' ) ) ) {
			return trim( (string) ZDZ_Core_Settings::get_credential( 'poe_api_key' ) );
		}
		if ( is_callable( array( 'ZDZ_Core_Settings', 'get_poe_api_key' ) ) ) {
			return trim( (string) ZDZ_Core_Settings::get_poe_api_key() );
		}
		return '';
	}

	/** Where the key in use comes from, in words for the settings screens (never the key). */
	public static function key_source(): string {
		if ( self::poe_managed() ) {
			return __( 'Zorderz → Credentials', 'zorderz' );
		}
		if ( '' !== self::platform_key() ) {
			return __( 'the platform key', 'zorderz' );
		}
		return ! empty( get_option( 'zkv_poe_api_key', '' ) ) ? __( "this app's own key", 'zorderz' ) : __( 'none', 'zorderz' );
	}

	public static function encrypt_key( $plaintext ) {
		$salt = wp_salt( 'auth' );
		$iv   = substr( hash( 'sha256', $salt ), 0, 16 );
		return openssl_encrypt( $plaintext, 'AES-256-CBC', $salt, 0, $iv );
	}

	public static function decrypt_key( $encrypted ) {
		if ( empty( $encrypted ) ) { return ''; }
		$salt   = wp_salt( 'auth' );
		$iv     = substr( hash( 'sha256', $salt ), 0, 16 );
		$result = openssl_decrypt( $encrypted, 'AES-256-CBC', $salt, 0, $iv );
		return ( ! empty( $result ) && strlen( $result ) > 10 ) ? $result : '';
	}

	/** What the platform's road is told about who asks: this app, its gateway model, and its own key where the platform has none. */
	private static function ai_context( string $api_key = '', string $model = '' ): array {
		// Only a model the business offers is called; '' or one outside the roster means the app's own (get_ai_model()).
		$model = self::approved_model( $model );
		return array(
			'caller'  => 'knowledge-vault',
			'user_id' => (int) get_current_user_id(),
			'model'   => '' !== $model ? $model : self::get_ai_model(),
			'key'     => '' === self::platform_key() ? $api_key : '',
		);
	}

	/** Can anything read a document here: the site's own Ai once it is set up, else the model gateway with a key and a model? */
	public static function ai_ready(): bool {
		return class_exists( 'ZDZ_LLM_Road' ) && ZDZ_LLM_Road::ready( 'extract', self::ai_context( self::get_poe_api_key() ) );
	}

	/** Who reads documents, or what is missing, in words for the settings screens. */
	public static function ai_words(): string {
		return class_exists( 'ZDZ_LLM_Road' ) ? ZDZ_LLM_Road::road_words( 'extract', self::ai_context( self::get_poe_api_key() ) ) : '';
	}

	/**
	 * Ask the Ai about a document: the site's Ai router as soon as it is set up, else the model
	 * gateway (ZDZ_LLM_Road). Customers' names, phones, emails, and streets the site knows are
	 * coded in the text before it leaves and put back in the answer, so what is stored and
	 * searched names them; gate codes are cut out; with no coder nothing is sent. What is
	 * written ON a page's picture cannot be coded: only documents that may be read by the Ai
	 * come here at all (never a Private one).
	 *
	 * @param string       $api_key     This app's own gateway key; used only where the platform holds none.
	 * @param string|array $prompt      A text, or parts: { type: 'text', text, company: true for this app's own
	 *                                  instructions } and { type: 'image_url', image_url: { url: a data: address } }.
	 * @param string       $model       The gateway's model; '' = the app's.
	 * @param float        $temperature For the gateway.
	 * @return string The answer, or 'Error: ' and a sentence a person can act on.
	 */
	public static function poe_query( $api_key, $prompt, $model = '', $temperature = 0.0 ) {
		if ( ! class_exists( 'ZDZ_LLM_Road' ) ) {
			return 'Error: The Ai is not available on this site.';
		}
		$parts    = array();
		$pictures = false;
		foreach ( is_array( $prompt ) ? $prompt : array( array( 'type' => 'text', 'text' => (string) $prompt ) ) as $p ) {
			if ( 'image_url' !== ( $p['type'] ?? '' ) ) {
				$parts[] = $p;
				continue;
			}
			if ( ! preg_match( '#^data:(image/[a-z]+);base64,(.+)$#s', (string) ( $p['image_url']['url'] ?? '' ), $m ) ) {
				return 'Error: A page could not be read as a picture.';
			}
			$parts[]  = array( 'type' => 'image', 'media_type' => $m[1], 'data' => $m[2] );
			$pictures = true;
		}
		$r = ZDZ_LLM_Road::ask(
			$pictures ? 'read_document' : 'extract',
			array( 'content' => $parts, 'temperature' => (float) $temperature, 'json' => true ),   // every answer kept here is JSON
			self::ai_context( (string) $api_key, (string) $model )
		);
		return is_wp_error( $r ) ? 'Error: ' . $r->get_error_message() : (string) $r['text'];
	}

	/**
	 * Extract JSON from an Ai response (may be wrapped in markdown fences).
	 */
	public static function parse_llm_json( $response ) {
		if ( preg_match( '/```json\s*(.*?)\s*```/s', $response, $m ) ) {
			return json_decode( $m[1], true );
		}
		if ( preg_match( '/\{.*\}/s', $response, $m ) ) {
			return json_decode( $m[0], true );
		}
		return null;
	}

	private function filename_to_title( $filename ) {
		$name = pathinfo( $filename, PATHINFO_FILENAME );
		$name = preg_replace( '/^\d{4}[-_\s]*\d{2}[-_\s]*\d{2}[-_\s]*/', '', $name ); // Strip leading dates
		$name = str_replace( array( '-', '_', '.' ), ' ', $name );
		$name = preg_replace( '/\s+/', ' ', trim( $name ) );
		return ucwords( strtolower( $name ) );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Upload (the file is usually in the Vault folder already, from the look at it)
	//
	//  Answers at once; the document shows in the list as "Processing" while
	//  the Ai reads it afterwards.
	// ──────────────────────────────────────────────────────────────

	public function ajax_upload() {
		ob_start();
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { ob_end_clean(); wp_send_json_error( 'Access denied.' ); }

		if ( ! ZKV_ACL::may_upload( get_current_user_id() ) ) { ob_end_clean(); wp_send_json_error( ZKV_ACL::no_upload() ); }

		// Try to reuse file from preanalyze step.
		$temp_key = sanitize_text_field( wp_unslash( $_POST['temp_key'] ?? '' ) );
		$temp_data = null;
		if ( ! empty( $temp_key ) ) {
			$temp_data = get_transient( $temp_key );
			if ( $temp_data ) {
				delete_transient( $temp_key );
				if ( class_exists( 'ZKV_Private' ) ) { ZKV_Private::temp_claim( (string) ( $temp_data['file'] ?? '' ) ); }
			}
		}
		// Keep private needs a usable key BEFORE anything is stored - a locked key must
		// not leave a plain file and a failed row behind.
		if ( '1' === sanitize_text_field( wp_unslash( $_POST['private'] ?? '' ) ) && 'transcript_private' !== sanitize_text_field( wp_unslash( $_POST['visibility'] ?? '' ) )
			&& ( ! class_exists( 'ZKV_Private' ) || ! ZKV_Private::available() || null === ZKV_Private::key( true ) ) ) {
			if ( $temp_data && ! empty( $temp_data['file'] ) && class_exists( 'ZKV_Private' ) ) { ZKV_Private::temp_discard( (string) $temp_data['file'] ); }
			ob_end_clean();
			wp_send_json_error( class_exists( 'ZKV_Private' ) && ZKV_Private::available()
				? 'The Private key is locked. An administrator must enter the recovery code (Knowledge settings) first. Nothing was saved.'
				: 'This server cannot keep documents Private. Nothing was saved.' );
		}

		// If no preanalyzed file, handle fresh upload.
		if ( ! $temp_data ) {
			if ( empty( $_FILES['file'] ) ) {
				ob_end_clean();
				wp_send_json_error( 'No file uploaded.' );
			}
			$file = $_FILES['file'];
			if ( ! empty( $file['size'] ) && (int) $file['size'] > ZKV_MAX_UPLOAD_BYTES ) {
				ob_end_clean();
				wp_send_json_error( 'File exceeds ' . size_format( ZKV_MAX_UPLOAD_BYTES ) . ' limit.' );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			if ( function_exists( 'zkv_create_secure_vault_dir' ) ) { zkv_create_secure_vault_dir(); }
			$vf = function( $u ) { $u['path'] = ZKV_VAULT_DIR; $u['url'] = ZKV_VAULT_URL; $u['subdir'] = ''; return $u; };
			add_filter( 'upload_dir', $vf );
			$result = wp_handle_upload( $file, array( 'test_form' => false, 'mimes' => $this->allowed_mimes(), 'unique_filename_callback' => array( 'ZKV_File_Names', 'upload_name_cb' ) ) ); // a random name
			remove_filter( 'upload_dir', $vf );
			if ( ! empty( $result['error'] ) ) { ob_end_clean(); wp_send_json_error( $result['error'] ); }
			$temp_data = array(
				'file'      => $result['file'],
				'url'       => $result['url'],
				'type'      => $result['type'],
				'name'      => $file['name'],
				'size'      => filesize( $result['file'] ),
				'file_hash' => hash_file( 'sha256', $result['file'] ),
			);
		}

		// Private - no media attachment and no image sizes (each would be a plain copy); the file is
		// encrypted before this request answers (below). A private transcript cannot also be Private yet.
		$want_private = '1' === sanitize_text_field( wp_unslash( $_POST['private'] ?? '' ) );
		if ( $want_private && 'transcript_private' === sanitize_text_field( wp_unslash( $_POST['visibility'] ?? '' ) ) ) {
			ob_end_clean();
			wp_send_json_error( 'A private transcript cannot also be Private yet. Choose one.' );
		}
		$att_id = 0;
		if ( ! $want_private ) {
		// Create WP attachment (private).
		$att_id = wp_insert_attachment( array(
			'guid'           => $temp_data['url'] ?? '',
			'post_mime_type' => $temp_data['type'],
			'post_title'     => sanitize_file_name( pathinfo( $temp_data['file'], PATHINFO_FILENAME ) ),
			'post_content'   => '',
			'post_status'    => 'private',
			'post_author'    => get_current_user_id(),
		), $temp_data['file'] );

		if ( is_wp_error( $att_id ) || ! $att_id ) {
			ob_end_clean();
			wp_send_json_error( 'Failed to register file.' );
		}

		wp_generate_attachment_metadata( $att_id, $temp_data['file'] );
		update_post_meta( $att_id, '_zkv_vault_document', '1' );
		} // end of the ordinary (not Private) media attachment

		// What the person sent is theirs, and the index leaves it alone: a title or a category they typed or changed. One the
		// Ai suggested and nobody touched stays the index's to improve (title_edited, category_edited; without those fields
		// it counts as the person's). A blank title is left for the index to fill.
		$title        = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$title_locked = ( '' !== trim( $title ) && ( ! isset( $_POST['title_edited'] ) || '1' === sanitize_text_field( wp_unslash( $_POST['title_edited'] ) ) ) ) ? 1 : 0;
		if ( empty( $title ) ) {
			$title = $this->filename_to_title( $temp_data['name'] );
		}

		$category_id     = null;
		$category_locked = 0;
		$cat_slug = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
		if ( ! empty( $cat_slug ) && class_exists( 'ZKV_Categories' ) ) {
			$cat = ZKV_Categories::get_by_slug( $cat_slug );
			if ( $cat ) { $category_id = (int) $cat['id']; $category_locked = ( ! isset( $_POST['category_edited'] ) || '1' === sanitize_text_field( wp_unslash( $_POST['category_edited'] ) ) ) ? 1 : 0; }
		}

		// 'transcript_private' is the uploader's own choice, and the only thing that makes a transcript private. It holds from
		// the insert on, before any text is indexed, so its text is never searchable by others, not for an instant.
		$visibility = in_array( $_POST['visibility'] ?? '', array( 'all_employees', 'admin_only', 'transcript_private' ), true )
		              ? $_POST['visibility'] : 'all_employees';
		$transcript_status = ( 'transcript_private' === $visibility ) ? 'detected' : '';

		// Generate slug from Ai-suggested title.
		$slug = '';
		if ( function_exists( 'zkv_generate_slug' ) ) {
			$slug = zkv_generate_slug( $title, 0 ); // ID 0, will update after insert
		}

		// Insert document record — IMMEDIATELY visible with "pending" status.
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'zkv_documents', array(
			'attachment_id' => (int) $att_id,
			'uploaded_by'   => get_current_user_id(),
			'slug'          => $slug,
			'title'         => $title,
			'original_name' => sanitize_file_name( $temp_data['name'] ),
			'mime_type'     => $temp_data['type'],
			'file_size'     => (int) $temp_data['size'],
			'file_url'      => $temp_data['file'],
			'file_hash'     => $temp_data['file_hash'] ?? '',
			'source_type'   => $temp_data['source_type'] ?? 'upload',
			'description'   => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ),
			'user_context'  => sanitize_textarea_field( wp_unslash( $_POST['user_context'] ?? '' ) ),
			'category_id'   => $category_id,
			'status'        => 'pending',
			'visibility'    => $visibility,
			'is_private'    => $want_private ? 1 : 0,
			'transcript_status' => $transcript_status,
			'title_locked'    => $title_locked,
			'category_locked' => $category_locked,
			'version'       => 1,
			'created_at'    => current_time( 'mysql' ),
			'updated_at'    => current_time( 'mysql' ),
		) );

		$doc_id = (int) $wpdb->insert_id;

		// Fix slug uniqueness now that we have the real ID.
		if ( function_exists( 'zkv_generate_slug' ) && $doc_id > 0 ) {
			$final_slug = zkv_generate_slug( $title, $doc_id );
			$wpdb->update( $wpdb->prefix . 'zkv_documents',
				array( 'slug' => $final_slug ),
				array( 'id' => $doc_id ),
				array( '%s' ), array( '%d' )
			);
		}

		// Private - encrypt now and index from the person's own words; no Ai job is scheduled.
		if ( $want_private && $doc_id > 0 ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ), ARRAY_A );
			$r   = $row ? ZKV_Private::finish_private( $row ) : 'Not saved.';
			if ( true !== $r ) {
				// Nothing half-made stays: the row and the plain file go.
				$wpdb->delete( $wpdb->prefix . 'zkv_index', array( 'document_id' => $doc_id ), array( '%d' ) );
				$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $doc_id ), array( '%d' ) );
				ZKV_Private::temp_discard( (string) $temp_data['file'] );
				ob_end_clean();
				wp_send_json_error( (string) $r . ' Nothing was saved.' );
			}
			ZKV_Private::log( 'uploaded_private', $doc_id, get_current_user_id() );
			ob_end_clean();
			wp_send_json_success( array( 'document_id' => $doc_id, 'title' => $title, 'status' => 'indexed', 'private' => true ) );
		}

		// Read by the Ai in the background, so this request answers at once.
		wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( $doc_id ) );

		// Return SUCCESS immediately — document is now in the list.
		ob_end_clean();
		wp_send_json_success( array(
			'document_id' => $doc_id,
			'title'       => $title,
			'status'      => 'pending',
		) );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Search
	// ──────────────────────────────────────────────────────────────

	public function ajax_search() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }

		$query = trim( sanitize_text_field( wp_unslash( $_POST['query'] ?? '' ) ) );
		if ( '' === $query ) { wp_send_json_success( array() ); }
		$results = self::find( $query, $this->visibility_sql( 'd' ) . $this->category_sql( sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) ) ) );

		foreach ( $results as &$r ) {
			$u = get_userdata( (int) $r['uploaded_by'] );
			$r['uploader_name'] = $u ? $u->display_name : 'Unknown';
			$r = $this->sanitize_for_frontend( $r ); // Strip private paths
		}

		wp_send_json_success( $results );
	}

	/** The states the list and the search show. A document the Ai could not read is still there to open. */
	const SHOWN = "'indexed','pending','processing','encrypting','failed'";

	const MAX_FOUND = 30;

	/** " AND ..." for one of the buttons above the list, '' for All. */
	private function category_sql( string $slug ): string {
		global $wpdb;
		if ( '__pricing' === $slug ) {   // the "Price sources" button
			return ' AND d.is_pricing_authority = 1';
		}
		$cat = '' !== $slug && class_exists( 'ZKV_Categories' ) ? ZKV_Categories::get_by_slug( $slug ) : null;
		return $cat ? $wpdb->prepare( ' AND d.category_id = %d', (int) $cat['id'] ) : '';
	}

	/**
	 * The documents a few typed words find, the best first: those whose title has them, then what the word index says, then
	 * those that have every word somewhere (part of a word, a short or a common one, a name in another script, a document
	 * the Ai has not read), and only when none of these finds any, the ones whose own text has them.
	 *
	 * @param string $and " AND ..." on `d`: who may see what, and which category. Prepared by the caller.
	 */
	public static function find( string $query, string $and ): array {
		global $wpdb;
		$cols = 'd.id, d.slug, d.title, d.original_name, d.mime_type, d.file_size, d.file_url, d.status, d.visibility, d.is_private, d.uploaded_by, d.created_at, i.synopsis, i.document_type, i.tags';
		$from = "FROM {$wpdb->prefix}zkv_documents d LEFT JOIN {$wpdb->prefix}zkv_index i ON i.document_id = d.id AND i.is_current = 1";
		$got  = array();
		// The words stand before the table's name in the statement below: brackets among them would have WordPress look for a table called "the".
		$words = class_exists( 'ZKV_ZANA_Bridge' ) ? ZKV_ZANA_Bridge::search_words( $query ) : strtr( $query, '()', '  ' );
		$add   = static function ( $rows ) use ( &$got ) {
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				if ( count( $got ) < self::MAX_FOUND ) {
					$got += array( (int) $r['id'] => $r );
				}
			}
		};
		$each = static function ( string $sql, int $places ) use ( $wpdb, $query ) {   // every word, in any of these places
			$out = array();
			$val = array();
			foreach ( array_slice( preg_split( '/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY ) ?: array( $query ), 0, 6 ) as $word ) {
				$out[] = '( ' . $sql . ' )';
				$val   = array_merge( $val, array_fill( 0, $places, '%' . $wpdb->esc_like( $word ) . '%' ) );
			}
			return $wpdb->prepare( implode( ' AND ', $out ), $val ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is one of the fixed texts below, a placeholder for every word.
		};
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fixed texts of this class, table names, and what the caller and $each prepared.
		$tail = ' AND d.status IN (' . self::SHOWN . ") {$and} ORDER BY d.created_at DESC, d.id DESC LIMIT " . self::MAX_FOUND;
		$add( $wpdb->get_results( "SELECT {$cols} {$from} WHERE " . $each( 'd.title LIKE %s', 1 ) . $tail, ARRAY_A ) );
		$add( $wpdb->get_results( $wpdb->prepare(
			"SELECT {$cols}, MATCH(i.search_text) AGAINST(%s IN NATURAL LANGUAGE MODE) AS relevance
			 FROM {$wpdb->prefix}zkv_index i JOIN {$wpdb->prefix}zkv_documents d ON d.id = i.document_id
			 WHERE i.is_current = 1 AND d.status = 'indexed' AND MATCH(i.search_text) AGAINST(%s IN NATURAL LANGUAGE MODE) {$and}
			 ORDER BY relevance DESC LIMIT " . self::MAX_FOUND,
			$words, $words
		), ARRAY_A ) );
		$add( $wpdb->get_results( "SELECT {$cols} {$from} WHERE " . $each( 'd.title LIKE %s OR d.original_name LIKE %s OR d.description LIKE %s OR d.user_context LIKE %s OR i.search_text LIKE %s', 5 ) . $tail, ARRAY_A ) );
		if ( ! $got ) {
			$add( $wpdb->get_results( "SELECT {$cols} {$from} WHERE EXISTS ( SELECT 1 FROM {$wpdb->prefix}zkv_chunks c WHERE c.document_id = d.id AND " . $each( 'c.search_text LIKE %s', 1 ) . ' )' . $tail, ARRAY_A ) );
		}
		// phpcs:enable
		return array_values( $got );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: List Documents
	// ──────────────────────────────────────────────────────────────

	public function ajax_list() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }

		global $wpdb;
		$page     = max( 1, (int) ( $_POST['page'] ?? 1 ) );
		$per_page = min( 50, max( 1, (int) ( $_POST['per_page'] ?? 20 ) ) );
		$offset   = ( $page - 1 ) * $per_page;
		$vis      = $this->visibility_sql( 'd' );

		$d = $wpdb->prefix . 'zkv_documents';
		$i = $wpdb->prefix . 'zkv_index';

		$where = 'WHERE d.status IN (' . self::SHOWN . ") {$vis} " . $this->category_sql( sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) ) );

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$d} d {$where}" );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT d.id, d.slug, d.title, d.original_name, d.mime_type, d.file_size,
			        d.file_url, d.status, d.is_private, d.uploaded_by, d.created_at, d.category_id,
			        i.synopsis, i.document_type, i.tags
			 FROM {$d} d
			 LEFT JOIN {$i} i ON i.document_id = d.id AND i.is_current = 1
			 {$where}
			 ORDER BY d.created_at DESC, d.id DESC
			 LIMIT %d OFFSET %d",
			$per_page, $offset
		), ARRAY_A );

		if ( ! is_array( $rows ) ) { $rows = array(); }

		foreach ( $rows as &$r ) {
			$u = get_userdata( (int) $r['uploaded_by'] );
			$r['uploader_name'] = $u ? $u->display_name : 'Unknown';
			$r = $this->sanitize_for_frontend( $r ); // Strip private paths
		}

		wp_send_json_success( array(
			'documents' => $rows,
			'total'     => $total,
			'page'      => $page,
			'per_page'  => $per_page,
			'pages'     => (int) ceil( $total / max( 1, $per_page ) ),
		) );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Get Document
	// ──────────────────────────────────────────────────────────────

	public function ajax_get() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }

		global $wpdb;
		$id  = (int) ( $_POST['document_id'] ?? 0 );
		$vis = $this->visibility_sql( 'd' );

		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT d.*, i.synopsis, i.key_entities, i.key_facts, i.document_type, i.tags, i.summary_json
			 FROM {$wpdb->prefix}zkv_documents d
			 LEFT JOIN {$wpdb->prefix}zkv_index i ON i.document_id = d.id AND i.is_current = 1
			 WHERE d.id = %d {$vis}",
			$id
		), ARRAY_A );

		if ( ! $doc ) { wp_send_json_error( 'Not found.' ); }

		$u = get_userdata( (int) $doc['uploaded_by'] );
		$doc['uploader_name'] = $u ? $u->display_name : 'Unknown';
		$uploaded_by_id    = (int) $doc['uploaded_by'];                    // read before the row is cut to what the screen needs
		$transcript_status = (string) ( $doc['transcript_status'] ?? '' );
		$doc = $this->sanitize_for_frontend( $doc ); // Strip private paths
		unset( $doc['file_hash'], $doc['summary_json'] ); // never needed by the screen
		if ( ! $this->is_admin_user() && $uploaded_by_id !== get_current_user_id() ) {
			unset( $doc['processing_error'] );   // why it was not read: for whoever can do something about it
		} else {
			$doc['processing_error'] = (string) preg_replace( '/^Error:\s*/', '', (string) ( $doc['processing_error'] ?? '' ) );
		}
		$doc['may_retry'] = $this->may_retry( $id ) ? 1 : 0;

		// Private and outside links.
		$me = get_current_user_id();
		$doc['is_private']      = ! empty( $doc['is_private'] ) ? 1 : 0;
		$doc['can_set_private'] = ( $uploaded_by_id === $me || $this->is_admin_user() )
			&& ! ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_transcript_visibility( $doc['visibility'] ?? '' ) ) ? 1 : 0;
		$doc['can_share_out']   = ( class_exists( 'ZKV_Ext_Links' ) && null !== ZKV_Ext_Links::shareable_doc( $id, $me ) ) ? 1 : 0;
		$doc['links']           = ( $doc['can_share_out'] || $uploaded_by_id === $me || $this->is_admin_user() ) && class_exists( 'ZKV_Ext_Links' )
			? ZKV_Ext_Links::for_document( $id, $me ) : array();
		$doc['link_days']       = class_exists( 'ZKV_Ext_Links' ) ? ZKV_Ext_Links::choices() : array();
		$doc['key_state']       = ( $doc['is_private'] && class_exists( 'ZKV_Private' ) ) ? ZKV_Private::key_state() : '';

		// What the screen shows of a transcript. The query above let in only somebody who speaks in it or was given all of it;
		// this decides which of the two screens they get.
		if ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_transcript_visibility( $doc['visibility'] ?? '' ) ) {
			$uid = get_current_user_id();
			$doc['is_transcript']   = true;
			$doc['viewer_is_party'] = ZKV_ACL::is_party( $uid, $id );
			$doc['viewer_is_sharee'] = ! $doc['viewer_is_party'];
			$doc['viewer_is_uploader'] = ( $uploaded_by_id === $uid );
			$doc['transcript_status']  = $transcript_status;

			if ( $doc['viewer_is_party'] ) {
				$parties = array();
				$my_label = '';
				foreach ( ZKV_ACL::parties( $id ) as $p ) {
					$pu = get_userdata( (int) $p['user_id'] );
					$parties[] = array(
						'user_id'       => (int) $p['user_id'],
						'name'          => $pu ? $pu->display_name : ( '#' . $p['user_id'] ),
						'speaker_label' => $p['speaker_label'],
						'match_method'  => $p['match_method'],
					);
					if ( (int) $p['user_id'] === $uid ) { $my_label = $p['speaker_label']; }
				}
				$doc['parties']  = $parties;
				$doc['my_label'] = $my_label;

				$shares = array();
				foreach ( ZKV_ACL::live_shares( $id ) as $s ) {
					$su = get_userdata( (int) $s['shared_with'] );
					$by = get_userdata( (int) $s['shared_by'] );
					$shares[] = array(
						'id'         => (int) $s['id'],
						'with_name'  => $su ? $su->display_name : ( '#' . $s['shared_with'] ),
						'by_name'    => $by ? $by->display_name : ( '#' . $s['shared_by'] ),
						'scope'      => $s['scope'],
						'expires_at' => $s['expires_at'],
					);
				}
				$doc['shares'] = $shares;
			} else {
				// Given all of it: who shared it and until when. No list of the people in it, and no sharing on.
				$grantor = null;
				global $wpdb;
				$now = esc_sql( current_time( 'mysql' ) );
				$grantor_id = $wpdb->get_var( $wpdb->prepare(
					"SELECT shared_by FROM {$wpdb->prefix}zkv_doc_shares
					 WHERE document_id = %d AND shared_with = %d AND scope = 'whole'
					   AND revoked_at IS NULL AND ( expires_at IS NULL OR expires_at > '{$now}' )
					 ORDER BY id DESC LIMIT 1",
					$id, $uid
				) );
				$expires = $wpdb->get_var( $wpdb->prepare(
					"SELECT expires_at FROM {$wpdb->prefix}zkv_doc_shares
					 WHERE document_id = %d AND shared_with = %d AND scope = 'whole'
					   AND revoked_at IS NULL AND ( expires_at IS NULL OR expires_at > '{$now}' )
					 ORDER BY id DESC LIMIT 1",
					$id, $uid
				) );
				$gu = $grantor_id ? get_userdata( (int) $grantor_id ) : null;
				$doc['shared_by_name']    = $gu ? $gu->display_name : 'a party';
				$doc['share_expires_at']  = $expires;
			}
		}

		wp_send_json_success( $doc );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Delete Document
	// ──────────────────────────────────────────────────────────────

	public function ajax_delete() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }

		global $wpdb;
		$id      = (int) ( $_POST['document_id'] ?? 0 );
		$user_id = get_current_user_id();

		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $id
		), ARRAY_A );

		if ( ! $doc ) { wp_send_json_error( 'Not found.' ); }

		// For somebody who is neither its uploader nor an administrator, a private transcript does not exist. Those two may
		// delete it (which shows them nothing of it), the administrator from the queue.
		$is_transcript = class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_transcript_visibility( $doc['visibility'] );
		if ( $is_transcript && ! $this->is_admin_user() && (int) $doc['uploaded_by'] !== $user_id ) {
			wp_send_json_error( 'Not found.' );
		}

		// Only owner or admin can delete.
		if ( ! $this->is_admin_user() && (int) $doc['uploaded_by'] !== $user_id ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$wpdb->delete( $wpdb->prefix . 'zkv_index', array( 'document_id' => $id ), array( '%d' ) );
		if ( ! empty( $doc['attachment_id'] ) ) {
			wp_delete_attachment( (int) $doc['attachment_id'], true );
		}
		$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $id ), array( '%d' ) );
		// The file goes too when it sits in the Vault folder and no other document names it.
		ZKV_File_Names::delete_file( (string) ( $doc['file_url'] ?? '' ) );

		// And everything kept beside it: its text, and a transcript's people, shares, and lines.
		$wpdb->delete( $wpdb->prefix . 'zkv_chunks', array( 'document_id' => $id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_doc_parties', array( 'document_id' => $id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_doc_shares', array( 'document_id' => $id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_transcript_lines', array( 'document_id' => $id ), array( '%d' ) );
		if ( class_exists( 'ZKV_Ext_Links' ) ) { ZKV_Ext_Links::delete_for_document( $id ); } // its outside links stop
		if ( class_exists( 'ZKV_Indexer' ) ) { ZKV_Indexer::forget_parts( $id ); }
		if ( $is_transcript && class_exists( 'ZKV_ACL' ) ) {
			ZKV_ACL::log( 'transcript_deleted', $id, $user_id );
			ZKV_ACL::reset_cache();
		}

		// The chat's list of documents is stale now.
		if ( class_exists( 'ZKV_ZANA_Bridge' ) && method_exists( 'ZKV_ZANA_Bridge', 'invalidate_cache' ) ) {
			ZKV_ZANA_Bridge::invalidate_cache();
		}
		if ( class_exists( 'ZKV_Bridge' ) ) { ZKV_Bridge::invalidate_cache(); }

		wp_send_json_success( array( 'deleted' => true ) );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Categories
	// ──────────────────────────────────────────────────────────────

	public function ajax_categories() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		wp_send_json_success( ZKV_Categories::get_all() );
	}

	// ──────────────────────────────────────────────────────────────
	//  Media Library Filter
	// ──────────────────────────────────────────────────────────────

	public function filter_media_library( $query ) {
		if ( ! isset( $query['meta_query'] ) || ! is_array( $query['meta_query'] ) ) {
			$query['meta_query'] = array();
		}
		$query['meta_query'][] = array(
			'key'     => '_zkv_vault_document',
			'compare' => 'NOT EXISTS',
		);
		return $query;
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Update Context — edit user_context on an existing doc
	// ──────────────────────────────────────────────────────────────

	/**
	 * Rename a document or move it to another category, so a title the index got wrong (two different forms
	 * given the same title, say) can be put right. The uploader or an administrator - the same rule
	 * as editing its context. A title or category set here is the person's, so a re-index keeps it. The link
	 * (/vault/<slug>) does not change, so links already shared keep working.
	 */
	public function ajax_update_details() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid document ID.' ); }
		global $wpdb;
		// Only a document this person may see (one "not found" for missing and hidden alike), and then the uploader or an
		// admin - the Vault's own admin rule, the one that shows the button.
		$vis = $this->visibility_sql( 'd' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis is the Vault's own fixed fragment.
		$doc = $wpdb->get_row( $wpdb->prepare( "SELECT d.id, d.uploaded_by, d.visibility FROM {$wpdb->prefix}zkv_documents d WHERE d.id = %d {$vis}", $doc_id ), ARRAY_A );
		if ( ! $doc ) { wp_send_json_error( 'Document not found.' ); }
		if ( (int) $doc['uploaded_by'] !== get_current_user_id() && ! $this->is_admin_user() ) {
			wp_send_json_error( 'Only the uploader or admins can rename or re-file a document.' );
		}
		$set = array();
		if ( isset( $_POST['title'] ) ) {
			$title = sanitize_text_field( wp_unslash( (string) $_POST['title'] ) );
			if ( function_exists( 'mb_substr' ) ) { $title = mb_substr( $title, 0, 200 ); }
			if ( '' === trim( $title ) ) { wp_send_json_error( 'A title cannot be blank.' ); }
			$set['title']        = $title;
			$set['title_locked'] = 1;
		}
		if ( isset( $_POST['category'] ) ) {
			$slug = sanitize_title( wp_unslash( (string) $_POST['category'] ) );
			$cat  = ( '' !== $slug && class_exists( 'ZKV_Categories' ) ) ? ZKV_Categories::get_by_slug( $slug ) : null;
			if ( '' !== $slug && ! $cat ) { wp_send_json_error( 'Unknown category.' ); }
			$set['category_id']     = $cat ? (int) $cat['id'] : null;
			$set['category_locked'] = $cat ? 1 : 0;   // "General" (blank) hands the choice back to the index
		}
		if ( ! $set ) { wp_send_json_error( 'Nothing to change.' ); }
		$set['updated_at'] = current_time( 'mysql' );
		$ok = false !== $wpdb->update( $wpdb->prefix . 'zkv_documents', $set, array( 'id' => $doc_id ) );
		if ( ! $ok ) { wp_send_json_error( 'That could not be saved.' ); }
		// Searchable by its new name at once (search reads the index, not the document row) - as editing context does.
		if ( isset( $set['title'] ) ) {
			$idx = $wpdb->get_row( $wpdb->prepare( "SELECT id, search_text FROM {$wpdb->prefix}zkv_index WHERE document_id = %d AND is_current = 1", $doc_id ), ARRAY_A );
			if ( $idx ) {
				$wpdb->update( $wpdb->prefix . 'zkv_index', array( 'search_text' => $set['title'] . ' ' . $idx['search_text'] ), array( 'id' => (int) $idx['id'] ), array( '%s' ), array( '%d' ) );
			}
		}
		// The chat's cached Vault inventory carries titles: drop it so the next answer uses the new one.
		if ( class_exists( 'ZKV_ZANA_Bridge' ) && method_exists( 'ZKV_ZANA_Bridge', 'invalidate_cache' ) ) { ZKV_ZANA_Bridge::invalidate_cache(); }
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT title, category_id, title_locked, category_locked FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ), ARRAY_A );
		wp_send_json_success( $row );
	}

	public function ajax_update_context() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }

		$doc_id  = (int) ( $_POST['document_id'] ?? 0 );
		$context = sanitize_textarea_field( wp_unslash( $_POST['user_context'] ?? '' ) );

		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid document ID.' ); }

		global $wpdb;
		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT uploaded_by FROM {$wpdb->prefix}zkv_documents WHERE id = %d",
			$doc_id
		), ARRAY_A );

		if ( ! $doc ) { wp_send_json_error( 'Document not found.' ); }

		if ( (int) $doc['uploaded_by'] !== get_current_user_id() && ! $this->is_admin_user() ) {   // the Vault's own admin rule, as the button
			wp_send_json_error( 'Only the uploader or admins can edit context.' );
		}

		$wpdb->update(
			$wpdb->prefix . 'zkv_documents',
			array( 'user_context' => $context, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $doc_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		// Update search_text in index to include new context.
		$idx = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, search_text FROM {$wpdb->prefix}zkv_index WHERE document_id = %d AND is_current = 1",
			$doc_id
		), ARRAY_A );
		if ( $idx ) {
			$search = $idx['search_text'] . ' ' . $context;
			$wpdb->update(
				$wpdb->prefix . 'zkv_index',
				array( 'search_text' => $search ),
				array( 'id' => (int) $idx['id'] ),
				array( '%s' ), array( '%d' )
			);
		}

		wp_send_json_success( array( 'saved' => true ) );
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: read a document again. Administrators; and whoever filed one that could not be read.
	// ──────────────────────────────────────────────────────────────

	/** May this person have it read again without being an administrator? They filed it, and it was not read. */
	private function may_retry( int $doc_id ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE id = %d AND uploaded_by = %d AND status = 'failed' AND is_private = 0", $doc_id, get_current_user_id()
		) );
	}

	public function ajax_reindex() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }

		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( ! current_user_can( 'manage_options' ) && ! $this->may_retry( $doc_id ) ) { wp_send_json_error( 'Admin only.' ); }
		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid document ID.' ); }

		if ( ! class_exists( 'ZKV_Indexer' ) ) { wp_send_json_error( 'Indexer not available.' ); }

		// Now, not in the background: the person waits for it.
		$result = ZKV_Indexer::reindex( $doc_id );

		if ( $result['success'] ) {
			// An administrator who does not speak in a transcript may have it read again, and is not sent its summary.
			$synopsis = $result['synopsis'] ?? '';
			if ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_transcript( $doc_id )
			     && ! ZKV_ACL::can_view_whole( get_current_user_id(), $doc_id ) ) {
				$synopsis = '';
			}
			// A long document is read in several requests, each by itself.
			$on = (string) ( $result['goes_on'] ?? '' );
			wp_send_json_success( array( 'message' => '' !== $on ? 'It is a long one: ' . $on . ', and the rest is being read now. Look again in a few minutes.' : 'Re-indexed successfully.', 'goes_on' => $on, 'synopsis' => $synopsis ) );
		} else {
			global $wpdb;
			$words = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d", $doc_id ) );
			wp_send_json_error( ( $result['error'] ?? 'Unknown error' ) . ( $words > 0 ? ' The search finds the document by its own words all the same.' : '' ) );
		}
	}


	// ──────────────────────────────────────────────────────────────
	//  AJAX: Settings — save/get ZKV configuration (admin only)
	// ──────────────────────────────────────────────────────────────

	public function ajax_save_settings() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( 'Admin only.' ); }

		$api_key = sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) );
		// Only a model the business offers is stored; '' means "the platform's model".
		$model   = self::approved_model( sanitize_text_field( wp_unslash( $_POST['ai_model'] ?? '' ) ) );

		if ( self::poe_managed() || self::managed_posted( 'poe' ) ) {
			// Managed on Zorderz → Credentials, or sent from a screen that showed it managed:
			// the row is the Credentials screen's (an empty field here would delete it, and a
			// write would be refused there).
		} elseif ( ! empty( $api_key ) ) {
			// Encrypt and store.
			$encrypted = self::encrypt_key( $api_key );
			update_option( 'zkv_poe_api_key', $encrypted ?: $api_key );
		} else {
			delete_option( 'zkv_poe_api_key' );
		}

		update_option( 'zkv_ai_model', $model );

		// Quick test the key.
		$test_key = self::get_poe_api_key();
		$test = '';
		if ( self::ai_ready() ) {
			$test = self::poe_query( $test_key, 'Reply with exactly: OK', self::get_ai_model() );
		}

		wp_send_json_success( array(
			'saved'       => true,
			'key_set'     => ! empty( $test_key ),
			'key_source'  => self::key_source(),
			'test_result' => substr( $test, 0, 100 ),
		) );
	}

	public function ajax_get_settings() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( 'Admin only.' ); }

		$key     = self::get_poe_api_key();
		$managed = self::poe_managed();
		$masked  = '';
		if ( ! $managed && ! empty( $key ) ) {
			$masked = substr( $key, 0, 8 ) . '...' . substr( $key, -4 );
		}

		// Managed: no part of the key leaves the server.
		wp_send_json_success( array(
			'api_key_masked' => $masked,
			'api_key_set'    => ! empty( $key ),
			'ai_model'       => (string) get_option( 'zkv_ai_model', '' ),
			'ai_model_used'  => self::get_ai_model(),
			'model_choices'  => self::model_choices(),
			'has_own_key'    => ! $managed && ! empty( get_option( 'zkv_poe_api_key', '' ) ),
			'key_source'     => self::key_source(),
			'managed'        => $managed,
			'ai_words'       => self::ai_words(),
		) );
	}

	/** The Model Registry slot this app's calls resolve through. */
	const MODEL_SLOT = 'knowledge';

	/**
	 * The models the business offers, handle => label, from the Model Registry's roster
	 * (`zdz_model_choices`, filled by a connections pack). Empty = no roster: any handle
	 * the gateway accepts may be typed.
	 *
	 * @return array<string,string>
	 */
	public static function model_choices(): array {
		$raw = class_exists( 'ZDZ_Model_Registry' ) ? ZDZ_Model_Registry::choices() : array();
		$out = array();
		foreach ( (array) $raw as $k => $v ) {
			$handle = is_int( $k ) ? (string) $v : (string) $k;
			$handle = trim( $handle );
			if ( '' !== $handle ) {
				$out[ $handle ] = is_int( $k ) ? $handle : (string) $v;
			}
		}
		return $out;
	}

	/**
	 * Only a model the business offers is ever stored or called. The registry moves a handle that is gone to its successor;
	 * with a roster configured, a handle outside it becomes '' ("use the platform's model"), never a guess at another one.
	 * With no roster, any non-empty handle stands.
	 *
	 * @param string $model
	 * @return string
	 */
	public static function approved_model( $model ) {
		$model = trim( (string) $model );
		if ( '' === $model ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Model_Registry' ) ) {
			$model = ZDZ_Model_Registry::remap( $model );
		}
		$choices = self::model_choices();
		if ( $choices && ! isset( $choices[ $model ] ) ) {
			return '';
		}
		return $model;
	}

	/**
	 * The model this app's calls really use: the stored choice through approved_model(),
	 * else the registry's `knowledge` slot (which falls back to the platform base model).
	 * '' when nothing is configured anywhere — callers then skip the Ai step.
	 */
	public static function get_ai_model() {
		$model = self::approved_model( (string) get_option( 'zkv_ai_model', '' ) );
		if ( '' === $model && class_exists( 'ZDZ_Model_Registry' ) ) {
			$model = (string) ZDZ_Model_Registry::model_for( self::MODEL_SLOT );
		}
		return $model;
	}

	// ──────────────────────────────────────────────────────────────
	//  AJAX: Paste Text
	// ──────────────────────────────────────────────────────────────

	public function ajax_paste_text() {
		ob_start();
		try {

		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { ob_end_clean(); wp_send_json_error( 'Access denied.' ); }
		if ( ! ZKV_ACL::may_upload( get_current_user_id() ) ) { ob_end_clean(); wp_send_json_error( ZKV_ACL::no_upload() ); }

		$pasted_text = wp_unslash( $_POST['text'] ?? '' );
		if ( strlen( trim( $pasted_text ) ) < 10 ) {
			ob_end_clean();
			wp_send_json_error( 'Please paste at least a few sentences of text.' );
		}

		$title       = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$category    = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
		$description = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );
		// The same choice as an upload has: transcripts are pasted at least as often.
		$visibility  = in_array( $_POST['visibility'] ?? '', array( 'all_employees', 'admin_only', 'transcript_private' ), true )
		               ? $_POST['visibility'] : 'all_employees';
		$transcript_status = ( 'transcript_private' === $visibility ) ? 'detected' : '';
		// Private paste - written encrypted from the start, never shown to an Ai service.
		$want_private = '1' === sanitize_text_field( wp_unslash( $_POST['private'] ?? '' ) );
		if ( $want_private && 'transcript_private' === $visibility ) {
			ob_end_clean();
			wp_send_json_error( 'A private transcript cannot also be Private yet. Choose one.' );
		}
		if ( $want_private && ( ! class_exists( 'ZKV_Private' ) || ! ZKV_Private::available() || null === ZKV_Private::key( true ) ) ) {
			ob_end_clean();
			wp_send_json_error( 'Documents cannot be kept Private right now (the key is locked, or this server cannot encrypt). Nothing was saved.' );
		}

		// Ensure vault dir exists.
		if ( function_exists( 'zkv_create_secure_vault_dir' ) ) {
			zkv_create_secure_vault_dir();
		}

		// Save text as .txt file in vault.
		$safe_title = sanitize_file_name( $title ?: 'pasted-text' );
		$filename   = current_time( 'Y-m-d' ) . '-' . $safe_title . '.txt';
		if ( $want_private ) {
			// Written encrypted from the start: no plain copy is ever on disk.
			$file_path = ZKV_Private::encrypt_string( $pasted_text );
			if ( '' === $file_path ) {
				ob_end_clean();
				wp_send_json_error( 'The text could not be encrypted (is the Private key locked?). Nothing was saved.' );
			}
		} else {
			// A random name (ZKV_File_Names); the row keeps $filename.
			$file_path = ZKV_VAULT_DIR . '/' . ZKV_File_Names::random_name( $filename );
			file_put_contents( $file_path, $pasted_text );
		}

		// Compute content hash.
		$file_hash = hash( 'sha256', $pasted_text );

		// Check for duplicate.
		global $wpdb;
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, title, original_name FROM {$wpdb->prefix}zkv_documents WHERE file_hash = %s AND is_private = 0 LIMIT 1",
			$file_hash
		), ARRAY_A );
		if ( $existing ) {
			@unlink( $file_path );
			ob_end_clean();
			$seen = ZKV_ACL::title_for( get_current_user_id(), (int) $existing['id'] );
			wp_send_json_error( '' !== $seen ? 'This exact text already exists in the vault as "' . $seen . '".' : self::there_and_closed() );
		}

		// A title or category the person typed is theirs (the index fills only what they left blank).
		$title_locked    = '' !== trim( $title ) ? 1 : 0;
		$category_locked = '' !== trim( $category ) ? 1 : 0;
		// Ai suggestions if no title provided.
		if ( empty( $title ) && $want_private ) {
			// Never the text's first line (often the sensitive part): a plain, dated name.
			$title = 'Private note ' . date_i18n( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y g:i a' ) : 'M j, Y g:i a' ), current_time( 'timestamp' ) );
		}
		if ( empty( $title ) ) {
			$first       = mb_strcut( $pasted_text, 0, 4000, 'UTF-8' );
			$suggestions = $this->get_ai_suggestions( $filename, 'text/plain', ZKV_Words::ready( $first, false, false, strlen( $first ) < strlen( $pasted_text ) ) );
			$title = $suggestions['title'] ?: $safe_title;
			if ( empty( $category ) ) { $category = $suggestions['category']; }
			if ( empty( $description ) ) { $description = $suggestions['description']; }
		}

		// Resolve category.
		$category_id = null;
		if ( ! empty( $category ) && class_exists( 'ZKV_Categories' ) ) {
			$cat_row = $wpdb->get_row( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}zkv_categories WHERE slug = %s",
				$category
			), ARRAY_A );
			if ( $cat_row ) { $category_id = (int) $cat_row['id']; }
		}

		// Generate slug.
		$slug = '';
		if ( function_exists( 'zkv_generate_slug' ) ) {
			$slug = zkv_generate_slug( $title, 0 );
		}

		// Insert document record.
		$wpdb->insert( $wpdb->prefix . 'zkv_documents', array(
			'attachment_id' => 0,
			'uploaded_by'   => get_current_user_id(),
			'slug'          => $slug,
			'title'         => $title,
			'original_name' => $filename,
			'mime_type'     => 'text/plain',
			'file_size'     => strlen( $pasted_text ),
			'file_url'      => $file_path,
			'file_hash'     => $file_hash,
			'source_type'   => 'paste',
			'description'   => $description,
			'user_context'  => sanitize_textarea_field( wp_unslash( $_POST['user_context'] ?? '' ) ),
			'category_id'   => $category_id,
			'status'        => 'pending',
			'visibility'    => $visibility,
			'is_private'    => $want_private ? 1 : 0,
			'transcript_status' => $transcript_status,
			'title_locked'    => $title_locked,
			'category_locked' => ( $category_locked && $category_id ) ? 1 : 0,
			'version'       => 1,
			'created_at'    => current_time( 'mysql' ),
			'updated_at'    => current_time( 'mysql' ),
		) );

		$doc_id = (int) $wpdb->insert_id;

		// Fix slug uniqueness.
		if ( function_exists( 'zkv_generate_slug' ) && $doc_id > 0 ) {
			$final_slug = zkv_generate_slug( $title, $doc_id );
			$wpdb->update( $wpdb->prefix . 'zkv_documents',
				array( 'slug' => $final_slug ),
				array( 'id' => $doc_id ),
				array( '%s' ), array( '%d' )
			);
		}

		// Private - indexed now from the person's own words; no Ai job.
		if ( $want_private && $doc_id > 0 ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ), ARRAY_A );
			$r   = $row ? ZKV_Private::finish_private( $row ) : 'Not saved.';
			ob_end_clean();
			if ( true !== $r ) { wp_send_json_error( (string) $r ); }
			ZKV_Private::log( 'pasted_private', $doc_id, get_current_user_id() );
			wp_send_json_success( array( 'document_id' => $doc_id, 'title' => $title, 'private' => true ) );
		}

		// Schedule deep Ai indexing.
		if ( $doc_id > 0 ) {
			wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( $doc_id ) );
			spawn_cron();
		}

		ob_end_clean();
		wp_send_json_success( array( 'document_id' => $doc_id, 'title' => $title ) );

		} catch ( \Throwable $e ) {
			ob_end_clean();
			wp_send_json_error( 'Paste text error: ' . $e->getMessage() );
		}
	}

	// ──────────────────────────────────────────────────────────────
	//  THE FILE, FOR WHOEVER MAY OPEN THE DOCUMENT
	//
	//  Signed in, a fresh nonce, the app, and the access rule; then the
	//  file, from inside the Vault folder or uploads only.
	// ──────────────────────────────────────────────────────────────

	public function ajax_download() {
		// Signed in.
		if ( ! is_user_logged_in() ) {
			status_header( 403 );
			die( 'Authentication required.' );
		}

		// From our own page.
		if ( ! check_ajax_referer( ZKV_NONCE, 'nonce', false ) ) {
			status_header( 403 );
			die( 'Invalid security token.' );
		}

		// Holds the app.
		if ( ! $this->check_access() ) {
			status_header( 403 );
			die( 'Access denied.' );
		}

		$doc_id = (int) ( $_GET['id'] ?? 0 );
		if ( $doc_id <= 0 ) {
			status_header( 400 );
			die( 'Invalid document ID.' );
		}

		// A document this person may open. A transcript is there only for whoever speaks in it or was given all of it; for
		// everyone else, administrators included, it is as absent as an id that was never used.
		global $wpdb;
		$vis = $this->visibility_sql( 'd' );
		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT d.file_url, d.original_name, d.mime_type, d.is_private
			 FROM {$wpdb->prefix}zkv_documents d
			 WHERE d.id = %d {$vis}",
			$doc_id
		), ARRAY_A );

		if ( ! $doc ) {
			status_header( 404 );
			die( 'Document not found.' );
		}

		$file_path = $doc['file_url']; // This is a filesystem path, not a URL.
		if ( ! empty( $file_path ) && ! file_exists( $file_path ) ) {
			$renamed = ZKV_File_Names::renamed( $file_path ); // renamed a moment ago
			if ( '' !== $renamed ) { $file_path = $renamed; }
		}
		if ( empty( $file_path ) || ! file_exists( $file_path ) ) {
			status_header( 404 );
			die( 'File not found on server.' );
		}

		$real_path = realpath( $file_path );
		// Inside the Vault folder or uploads, with the folder separator required after the root (ZKV_File_Names).
		if ( ! $real_path || ! ZKV_File_Names::is_allowed_path( $real_path ) ) {
			status_header( 403 );
			die( 'Access denied.' );
		}

		// Serve the file securely.
		$mime = $doc['mime_type'] ?: 'application/octet-stream';
		$name = $doc['original_name'] ?: basename( $file_path );

		// Prevent caching by proxies/CDN.
		header( 'Cache-Control: private, no-cache, no-store, must-revalidate' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		// A Private document is decrypted on the way out (and refused while the key is locked).
		if ( ! empty( $doc['is_private'] ) ) {
			if ( ! class_exists( 'ZKV_Private' ) || ! ZKV_Private::is_encrypted_file( $real_path ) || null === ZKV_Private::key( false ) ) {
				status_header( 503 );
				die( 'This Private document is locked until an administrator enters the recovery code.' );
			}
			zkv_serve_file_headers( $mime, $name );
			ZKV_Private::stream( $real_path );
			exit;
		}

		// Content headers (Content-Type + nosniff + safe Content-Disposition, shared helper).
		zkv_serve_file_headers( $mime, $name );
		header( 'Content-Length: ' . filesize( $real_path ) );

		// Stream the file and exit.
		readfile( $real_path );
		exit;
	}

	/**
	 * A document row as the screen may have it: the path on this server becomes the document's address.
	 */
	private function sanitize_for_frontend( $row ) {
		if ( ! is_array( $row ) ) return $row;
		$id   = $row['document_id'] ?? $row['id'] ?? 0;
		$slug = $row['slug'] ?? '';
		if ( $id > 0 ) {
			$row['file_url'] = zkv_secure_url( (int) $id, $slug );
		} else {
			$row['file_url'] = '';
		}
		return $row;
	}

	// ──────────────────────────────────────────────────────────────
	//  A PDF's text, read by the browser
	//  Where the host blocks exec(), pdftotext cannot run: the browser reads
	//  the PDF with pdf.js and sends the text here to be stored.
	// ──────────────────────────────────────────────────────────────

	/**
	 * How many pieces of text a document has: the page asks before it reads the PDF itself.
	 */
	public function ajax_check_chunks() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid ID.' ); }

		// For a document this person may not see: 0 pieces and no type, like an id that was never used.
		global $wpdb;
		$vis  = $this->visibility_sql( 'd' );
		$mime = $wpdb->get_var( $wpdb->prepare(
			"SELECT d.mime_type FROM {$wpdb->prefix}zkv_documents d WHERE d.id = %d {$vis}",
			$doc_id
		) );
		$count = 0;
		if ( null !== $mime ) {
			$count = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d",
				$doc_id
			) );
		}
		wp_send_json_success( array(
			'chunk_count' => $count,
			'mime_type'   => $mime,
			// A Private document keeps no extracted text, so the browser never extracts one.
			'needs_browser_extract' => ( $count === 0 && $mime === 'application/pdf' && ! ( class_exists( 'ZKV_Private' ) && ZKV_Private::is_private( $doc_id ) ) ),
		) );
	}

	/**
	 * Store the text the browser read from a PDF.
	 */
	public function ajax_browser_chunks() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( 'Admin only.' ); }

		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		$text   = wp_unslash( $_POST['extracted_text'] ?? '' );

		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid document ID.' ); }
		if ( strlen( $text ) < 100 ) { wp_send_json_error( 'Extracted text too short (' . strlen( $text ) . ' chars).' ); }

		// Verify document exists
		global $wpdb;
		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d",
			$doc_id
		), ARRAY_A );
		if ( ! $doc ) { wp_send_json_error( 'Document not found.' ); }

		if ( ! class_exists( 'ZKV_Indexer' ) ) { wp_send_json_error( 'Indexer not loaded.' ); }

		// Store chunks from the browser-extracted text
		$count = ZKV_Indexer::store_content_chunks( $doc_id, $text, $doc );

		error_log( 'ZKV: the browser read doc ' . $doc_id . ': '
			. strlen( $text ) . ' characters, ' . $count . ' pieces stored.' );

		if ( $count > 0 ) {
			wp_send_json_success( array(
				'message'     => $count . ' chunks created from browser-extracted text.',
				'chunk_count' => $count,
				'text_length' => strlen( $text ),
			) );
		} else {
			wp_send_json_error( 'Chunk creation failed: text may be empty or corrupt.' );
		}
	}

	// ══════════════════════════════════════════════════════════════
	//  Private documents, the recovery code, outside links
	// ══════════════════════════════════════════════════════════════

	/** A document this person may see, and may change (its uploader or an admin), or null. */
	private function own_or_admin_doc( $doc_id ) {
		global $wpdb;
		$vis = $this->visibility_sql( 'd' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis is the Vault's own fixed fragment.
		$doc = $wpdb->get_row( $wpdb->prepare( "SELECT d.* FROM {$wpdb->prefix}zkv_documents d WHERE d.id = %d {$vis}", (int) $doc_id ), ARRAY_A );
		if ( ! $doc ) { return null; }
		if ( (int) $doc['uploaded_by'] !== get_current_user_id() && ! $this->is_admin_user() ) { return null; }
		return $doc;
	}

	/** Private on or off: the uploader or an admin. Off sends the document to the Ai service (the screen asked). */
	public function ajax_set_private() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() || ! class_exists( 'ZKV_Private' ) ) { wp_send_json_error( 'Access denied.' ); }
		$doc = $this->own_or_admin_doc( absint( $_POST['document_id'] ?? 0 ) );
		if ( ! $doc ) { wp_send_json_error( 'Only the uploader or an admin can change this.' ); }
		$on = '1' === sanitize_text_field( wp_unslash( $_POST['private'] ?? '' ) );
		$r  = $on ? ZKV_Private::make_private( (int) $doc['id'], get_current_user_id() )
			: ZKV_Private::make_ordinary( (int) $doc['id'], get_current_user_id() );
		if ( true !== $r ) { wp_send_json_error( (string) $r ); }
		wp_send_json_success( array( 'is_private' => $on ? 1 : 0 ) );
	}

	/** Administrators: the key's state, and whether the recovery code was written down. */
	public function ajax_private_status() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'ZKV_Private' ) ) { wp_send_json_error( 'Admin only.' ); }
		global $wpdb;
		wp_send_json_success( array(
			'state'      => ZKV_Private::key_state(),
			'code_saved' => ZKV_Private::code_saved() ? 1 : 0,
			'count'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE is_private = 1" ),
		) );
	}

	/** Administrators (manage_options): show the recovery code. Every showing is logged. */
	public function ajax_private_code() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'ZKV_Private' ) ) { wp_send_json_error( 'Admin only.' ); }
		if ( 'ready' !== ZKV_Private::key_state() ) {
			wp_send_json_error( 'none' === ZKV_Private::key_state() ? 'There is no Private key yet. It is made with the first Private document.' : 'The key is locked. Enter the recovery code instead.' );
		}
		ZKV_Private::log( 'recovery_code_shown', 0, get_current_user_id() );
		nocache_headers();
		wp_send_json_success( array( 'code' => ZKV_Private::recovery_code() ) );
	}

	public function ajax_private_saved() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'ZKV_Private' ) ) { wp_send_json_error( 'Admin only.' ); }
		ZKV_Private::mark_code_saved( get_current_user_id() );
		wp_send_json_success( array( 'code_saved' => 1 ) );
	}

	public function ajax_private_unlock() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'ZKV_Private' ) ) { wp_send_json_error( 'Admin only.' ); }
		if ( class_exists( 'ZDZ_Share_Link' ) && ! ZDZ_Share_Link::rate_ok( 'zkv-unlock', 5, 600 ) ) {
			wp_send_json_error( 'Too many tries. Wait ten minutes.' );
		}
		$r = ZKV_Private::unlock( sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) );
		ZKV_Private::log( true === $r ? 'private_unlocked' : 'private_unlock_failed', 0, get_current_user_id() );
		if ( true !== $r ) { wp_send_json_error( (string) $r ); }
		wp_send_json_success( array( 'state' => ZKV_Private::key_state() ) );
	}

	/** Share outside: a link for the days that were chosen (ZKV_Ext_Links::choices()). The url (with its token) is returned once, to the person who made it. */
	public function ajax_link_create() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() || ! class_exists( 'ZKV_Ext_Links' ) ) { wp_send_json_error( 'Access denied.' ); }
		$r = ZKV_Ext_Links::create( absint( $_POST['document_id'] ?? 0 ), get_current_user_id(), array(
			'days'      => absint( $_POST['days'] ?? 0 ),
			'recipient' => sanitize_text_field( wp_unslash( $_POST['recipient'] ?? '' ) ),
			'source'    => 'vault',
		) );
		if ( is_wp_error( $r ) ) { wp_send_json_error( $r->get_error_message() ); }
		nocache_headers();
		wp_send_json_success( $r );
	}

	/** The upload form was cleared or closed: its Ai step's file goes now (only the person's own, only if unclaimed). */
	public function ajax_discard_temp() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() || ! class_exists( 'ZKV_Private' ) ) { wp_send_json_error( 'Access denied.' ); }
		$key = sanitize_text_field( wp_unslash( $_POST['temp_key'] ?? '' ) );
		// The transient key carries the person's id - nobody can discard another person's file.
		if ( 0 !== strpos( $key, 'zkv_temp_' . get_current_user_id() . '_' ) ) { wp_send_json_error( 'Not yours.' ); }
		$t = get_transient( $key );
		if ( $t && ! empty( $t['file'] ) ) { ZKV_Private::temp_discard( (string) $t['file'] ); delete_transient( $key ); }
		wp_send_json_success( array( 'discarded' => $t ? 1 : 0 ) );
	}

	public function ajax_link_revoke() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() || ! class_exists( 'ZKV_Ext_Links' ) ) { wp_send_json_error( 'Access denied.' ); }
		$r = ZKV_Ext_Links::revoke( absint( $_POST['link_id'] ?? 0 ), get_current_user_id() );
		if ( true !== $r ) { wp_send_json_error( (string) $r ); }
		wp_send_json_success( array( 'stopped' => 1 ) );
	}

	// ══════════════════════════════════════════════════════════════
	//  PRIVATE TRANSCRIPTS: the administrators' queue
	//
	//  The only thing administrators see of a transcript, and never its
	//  text: the file's name, who uploaded it, the date, the speakers'
	//  labels, and, when asked (and logged), one line around a label.
	//  Tying a speaker to an account lets THAT person in, not the
	//  administrator.
	// ══════════════════════════════════════════════════════════════

	/** Administrators only (manage_options), as this app's settings. */
	private function require_transcript_admin() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Admin only.' );
		}
		if ( ! class_exists( 'ZKV_ACL' ) || ! class_exists( 'ZKV_Transcript' ) ) {
			wp_send_json_error( 'Transcript module not loaded.' );
		}
	}

	/**
	 * What waits: documents that look like a transcript, and transcripts no account was matched to. No text. A private one's
	 * title is left out too, because the Ai wrote it from the text; the file's name says which it is.
	 */
	public function ajax_transcript_queue() {
		$this->require_transcript_admin();
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT d.id, d.title, d.original_name, d.source_type, d.visibility,
			        d.transcript_status, d.uploaded_by, d.created_at
			 FROM {$wpdb->prefix}zkv_documents d
			 WHERE d.transcript_status IN ('suggested','latent','detected')
			 ORDER BY d.created_at DESC LIMIT 100",
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $r ) {
			$is_private = ZKV_ACL::is_transcript_visibility( $r['visibility'] );
			$u = get_userdata( (int) $r['uploaded_by'] );
			$item = array(
				'id'            => (int) $r['id'],
				'status'        => $r['transcript_status'],
				'original_name' => $r['original_name'],
				// The title only while it is still an ordinary document that everyone sees.
				'title'         => $is_private ? '' : $r['title'],
				'uploader'      => $u ? $u->display_name : 'Unknown',
				'source_type'   => $r['source_type'],
				'created_at'    => $r['created_at'],
				'is_private'    => $is_private,
			);
			if ( $is_private ) {
				$item['parties'] = count( ZKV_ACL::party_user_ids( (int) $r['id'] ) );
				$unmatched = ZKV_Transcript::unmatched_labels( (int) $r['id'] );
				$item['unmatched_labels'] = array_keys( $unmatched );
			}
			$out[] = $item;
		}
		wp_send_json_success( array( 'items' => $out ) );
	}

	/** It is a transcript: make it private and match its speakers. */
	public function ajax_transcript_confirm() {
		$this->require_transcript_admin();
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid document ID.' ); }

		global $wpdb;
		$status = $wpdb->get_var( $wpdb->prepare(
			"SELECT transcript_status FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
		) );
		if ( 'suggested' !== (string) $status ) {
			wp_send_json_error( 'Only suggested documents can be confirmed.' );
		}

		$res = ZKV_Transcript::confirm_transcript( $doc_id, get_current_user_id() );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res['error'] ?? 'Confirm failed.' );
		}
		wp_send_json_success( array(
			'status'    => $res['status'],
			'parties'   => $res['parties'],
			'unmatched' => $res['unmatched'],
			'message'   => 'active' === $res['status']
				? 'Now private: live for its ' . $res['parties'] . ' matched ' . ( 1 === (int) $res['parties'] ? 'party' : 'parties' ) . '.'
				: 'Now private: no speakers matched; it is latent until you bind the right people.',
		) );
	}

	/** It is none: drop the suggestion, or make it an ordinary document again. */
	public function ajax_transcript_reject() {
		$this->require_transcript_admin();
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 ) { wp_send_json_error( 'Invalid document ID.' ); }

		global $wpdb;
		$status = $wpdb->get_var( $wpdb->prepare(
			"SELECT transcript_status FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
		) );
		// Not one that is in use: that is somebody's private conversation, and making it public is no answer of a queue.
		if ( ! in_array( (string) $status, array( 'suggested', 'latent', 'detected' ), true ) ) {
			wp_send_json_error( 'Only suggested or latent items can be marked not-a-transcript.' );
		}
		ZKV_Transcript::mark_not_transcript( $doc_id, get_current_user_id() );
		wp_send_json_success( array( 'message' => 'Marked as not a transcript.' ) );
	}

	/** This speaker is that person (match_method 'manual'). */
	public function ajax_transcript_bind() {
		$this->require_transcript_admin();
		$doc_id  = (int) ( $_POST['document_id'] ?? 0 );
		$user_id = (int) ( $_POST['user_id'] ?? 0 );
		$label   = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked in require_transcript_admin()
		if ( $doc_id < 1 || $user_id < 1 ) { wp_send_json_error( 'Invalid parameters.' ); }

		$res = ZKV_Transcript::bind_party( $doc_id, $label, $user_id, get_current_user_id() );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res['error'] ?? 'Bind failed.' );
		}
		wp_send_json_success( array(
			'parties' => count( ZKV_ACL::party_user_ids( $doc_id ) ),
			'message' => 'Bound. The transcript is now live for that person.',
		) );
	}

	/** That person does not speak in it after all. With nobody left it waits in the queue again. */
	public function ajax_transcript_unbind() {
		$this->require_transcript_admin();
		$doc_id  = (int) ( $_POST['document_id'] ?? 0 );
		$user_id = (int) ( $_POST['user_id'] ?? 0 );
		if ( $doc_id < 1 || $user_id < 1 ) { wp_send_json_error( 'Invalid parameters.' ); }
		ZKV_Transcript::remove_party( $doc_id, $user_id, get_current_user_id() );
		wp_send_json_success( array( 'parties' => count( ZKV_ACL::party_user_ids( $doc_id ) ) ) );
	}

	/** One line around a label nobody was matched to; logged. */
	public function ajax_transcript_context() {
		$this->require_transcript_admin();
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		$label  = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked in require_transcript_admin()
		if ( $doc_id < 1 || '' === $label ) { wp_send_json_error( 'Invalid parameters.' ); }
		wp_send_json_success( array(
			'snippets' => ZKV_Transcript::context_snippets( $doc_id, $label, get_current_user_id() ),
		) );
	}

	/**
	 * The people a speaker can be, and a transcript can be shared with: every account with an email address but the shared
	 * device, whether or not it holds the Knowledge app.
	 */
	public function ajax_vault_users() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		$out = array();
		foreach ( get_users( array( 'fields' => 'all' ) ) as $user ) {
			if ( in_array( 'zdz_general', (array) $user->roles, true ) || ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_shared_device( $user ) ) ) { continue; }
			if ( empty( $user->user_email ) ) { continue; }
			$out[] = array( 'id' => (int) $user->ID, 'name' => $user->display_name );
		}
		usort( $out, function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
		wp_send_json_success( array( 'users' => $out ) );
	}

	// ══════════════════════════════════════════════════════════════
	//  Uploader confirms who may see a private transcript
	// ══════════════════════════════════════════════════════════════

	/** True if the caller uploaded this document, or is an admin. */
	private function is_uploader_or_admin( $doc_id ) {
		if ( current_user_can( 'manage_options' ) ) { return true; }
		global $wpdb;
		$up = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT uploaded_by FROM {$wpdb->prefix}zkv_documents WHERE id = %d", (int) $doc_id ) );
		return $up > 0 && $up === get_current_user_id();
	}

	/**
	 * Who the speakers of a waiting transcript are, for its uploader to confirm: names and unmatched labels, never the text.
	 */
	public function ajax_transcript_detected() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		if ( ! class_exists( 'ZKV_Transcript' ) ) { wp_send_json_error( 'Not found.' ); }
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 || ! $this->is_uploader_or_admin( $doc_id ) ) { wp_send_json_error( 'Not found.' ); }
		wp_send_json_success( ZKV_Transcript::detected_parties( $doc_id ) );
	}

	/**
	 * The uploader says who may see it. Lets in exactly those among the speakers found, and puts the transcript in use.
	 * Once only (while it is 'pending_confirm').
	 */
	public function ajax_transcript_confirm_parties() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		if ( ! class_exists( 'ZKV_Transcript' ) ) { wp_send_json_error( 'Not found.' ); }
		global $wpdb;
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		if ( $doc_id < 1 || ! $this->is_uploader_or_admin( $doc_id ) ) { wp_send_json_error( 'Not found.' ); }

		$status = (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT transcript_status FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ) );
		if ( 'pending_confirm' !== $status ) { wp_send_json_error( 'This transcript has already been confirmed.' ); }

		$ids = json_decode( wp_unslash( $_POST['user_ids'] ?? '[]' ), true );
		if ( ! is_array( $ids ) ) { $ids = array(); }
		$res = ZKV_Transcript::confirm_parties( $doc_id, $ids, get_current_user_id() );
		if ( empty( $res['ok'] ) ) { wp_send_json_error( $res['error'] ?? 'Confirm failed.' ); }
		$granted = (int) ( $res['granted'] ?? 0 );
		wp_send_json_success( array(
			'granted' => $granted,
			'parties' => (int) ( $res['parties'] ?? 0 ),
			'message' => $granted > 0
				? 'Confirmed: ' . $granted . ' ' . ( 1 === $granted ? 'person' : 'people' ) . ' can now see this transcript.'
				: 'Confirmed: this transcript stays private to you for now.',
		) );
	}

	// ══════════════════════════════════════════════════════════════
	//  PRIVATE TRANSCRIPTS: sharing, by whoever speaks in one
	// ══════════════════════════════════════════════════════════════

	/**
	 * The transcript line by line, to choose an excerpt from. Only for somebody who speaks in it: nobody else can share it.
	 */
	public function ajax_transcript_lines() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		if ( ! class_exists( 'ZKV_ACL' ) || ! class_exists( 'ZKV_Transcript' ) ) {
			wp_send_json_error( 'Not found.' );
		}
		$doc_id = (int) ( $_POST['document_id'] ?? 0 );
		$uid    = get_current_user_id();
		// Nobody else learns that it exists, administrators included.
		if ( $doc_id < 1 || ! ZKV_ACL::is_party( $uid, $doc_id ) ) {
			wp_send_json_error( 'Not found.' );
		}
		wp_send_json_success( array( 'lines' => ZKV_Transcript::lines( $doc_id ) ) );
	}

	/**
	 * Share a transcript. Only somebody who speaks in it can: whoever it was shared with cannot share it on, and an
	 * administrator cannot give away what is not theirs.
	 */
	public function ajax_share_create() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		if ( ! class_exists( 'ZKV_ACL' ) || ! class_exists( 'ZKV_Transcript' ) ) {
			wp_send_json_error( 'Not found.' );
		}
		global $wpdb;

		$doc_id  = (int) ( $_POST['document_id'] ?? 0 );
		$with_id = (int) ( $_POST['with_user_id'] ?? 0 );
		$scope   = ( 'excerpt' === ( $_POST['scope'] ?? '' ) ) ? 'excerpt' : 'whole';
		$mode    = ( 'redact' === ( $_POST['mode'] ?? '' ) ) ? 'redact' : 'select';
		$days    = max( 0, min( 365, (int) ( $_POST['expires_days'] ?? 0 ) ) );
		$uid     = get_current_user_id();

		// Only somebody who speaks in it. "Not found" for everyone else.
		if ( $doc_id < 1 || ! ZKV_ACL::is_party( $uid, $doc_id ) ) {
			wp_send_json_error( 'Not found.' );
		}
		$recipient = get_userdata( $with_id );
		if ( ! $recipient ) { wp_send_json_error( 'Choose a person to share with.' ); }
		if ( $with_id === $uid ) { wp_send_json_error( 'That is you.' ); }
		if ( in_array( 'zdz_general', (array) $recipient->roles, true ) || ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_shared_device( $recipient ) ) ) {
			wp_send_json_error( 'The shared device cannot receive private content.' );
		}
		if ( ZKV_ACL::is_party( $with_id, $doc_id ) ) {
			wp_send_json_error( 'That person is already a party: they have full access.' );
		}
		// They need not hold the Knowledge app: a share opens this one transcript (or its excerpt) and nothing else, at its own
		// address and on /vault/shared.

		$expires_at = $days > 0
			? date( 'Y-m-d H:i:s', current_time( 'timestamp' ) + $days * DAY_IN_SECONDS )
			: null;

		$excerpt_text = null;
		$span_map     = null;
		if ( 'excerpt' === $scope ) {
			$ranges_raw = json_decode( wp_unslash( $_POST['ranges'] ?? '[]' ), true );
			if ( ! is_array( $ranges_raw ) || empty( $ranges_raw ) ) {
				wp_send_json_error( 'Pick at least one line range.' );
			}
			$built = ZKV_Transcript::materialize_excerpt( $doc_id, $mode, $ranges_raw );
			if ( is_wp_error( $built ) ) {
				wp_send_json_error( $built->get_error_message() );
			}
			$excerpt_text = $built['text'];
			$span_map     = $built['span_map'];
		}

		$wpdb->insert( $wpdb->prefix . 'zkv_doc_shares', array(
			'document_id'  => $doc_id,
			'shared_by'    => $uid,
			'shared_with'  => $with_id,
			'scope'        => $scope,
			'excerpt_mode' => 'excerpt' === $scope ? $mode : '',
			'excerpt_text' => $excerpt_text,
			'span_map'     => $span_map,
			'expires_at'   => $expires_at,
			'created_at'   => current_time( 'mysql' ),
		) );
		$share_id = (int) $wpdb->insert_id;
		if ( $share_id < 1 ) { wp_send_json_error( 'Share failed.' ); }

		ZKV_ACL::log( 'transcript_shared', $doc_id, $uid,
			'share=' . $share_id . ' with=' . $with_id . ' scope=' . $scope
			. ( $expires_at ? ' expires=' . $expires_at : ' no-expiry' ) );
		if ( 'excerpt' === $scope ) {
			ZKV_ACL::log( 'excerpt_created', $doc_id, $uid,
				'share=' . $share_id . ' mode=' . $mode . ' map=' . substr( (string) $span_map, 0, 300 ) );
		}
		ZKV_ACL::reset_cache();

		// The address of a whole transcript, for the person sharing to pass on. It is also on the other person's /vault/shared.
		$whole_url = '';
		if ( 'whole' === $scope ) {
			$slug = $wpdb->get_var( $wpdb->prepare(
				"SELECT slug FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ) );
			if ( $slug ) { $whole_url = home_url( '/vault/' . $slug ); }
		}

		wp_send_json_success( array(
			'share_id'    => $share_id,
			'scope'       => $scope,
			'excerpt_url' => 'excerpt' === $scope ? home_url( '/vault/excerpt/' . $share_id ) : '',
			'whole_url'   => $whole_url,
			'shared_page' => home_url( '/vault/shared' ),
			'message'     => 'whole' === $scope
				? 'Shared: ' . $recipient->display_name . ' can now open this transcript (view only, never in their chat). They can find it under “Shared with me.”'
				: 'Excerpt shared with ' . $recipient->display_name . '. Only the selected lines exist in their copy.',
		) );
	}

	/** Revoke a share — whoever speaks in the transcript may end any of its shares. */
	public function ajax_share_revoke() {
		check_ajax_referer( ZKV_NONCE, 'nonce' );
		if ( ! $this->check_access() ) { wp_send_json_error( 'Access denied.' ); }
		if ( ! class_exists( 'ZKV_ACL' ) ) { wp_send_json_error( 'Not found.' ); }
		global $wpdb;

		$share_id = (int) ( $_POST['share_id'] ?? 0 );
		$uid      = get_current_user_id();
		$share    = $share_id > 0 ? $wpdb->get_row( $wpdb->prepare(
			"SELECT id, document_id FROM {$wpdb->prefix}zkv_doc_shares WHERE id = %d",
			$share_id
		), ARRAY_A ) : null;

		// Only for somebody who speaks in that transcript.
		if ( ! $share || ! ZKV_ACL::is_party( $uid, (int) $share['document_id'] ) ) {
			wp_send_json_error( 'Not found.' );
		}

		$wpdb->update( $wpdb->prefix . 'zkv_doc_shares',
			array( 'revoked_at' => current_time( 'mysql' ) ),
			array( 'id' => $share_id ), array( '%s' ), array( '%d' )
		);
		ZKV_ACL::log( 'transcript_share_revoked', (int) $share['document_id'], $uid, 'share=' . $share_id );
		ZKV_ACL::reset_cache();
		wp_send_json_success( array( 'revoked' => true ) );
	}
}

new ZKV_Dashboard();
