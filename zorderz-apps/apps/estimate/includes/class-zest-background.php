<?php
/**
 * ZEST_Background — background parse processing (loopback relay).
 *
 * A photo parse can take 30-90s; running it inline blocks the request. The widget
 * enqueues a job (rows in zest_parse_jobs), a non-blocking loopback request processes
 * it, and the widget polls status. All endpoints are nonce-checked and scoped to the
 * job's own user: a caller can only read and queue their own jobs. What waits on the screen until an
 * estimate is made from it, and a job that nobody works on, are ZEST_Readings' part.
 * The dictation of a Privacy View account's test estimate is queued by ZEST_PV_Test
 * (enqueue_as_nobody()), which also answers for it: the widget's poll knows no such job.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Background {

	/** @var ZEST_Estimate_Engine|null */
	private static $engine = null;

	public static function boot( $engine = null ): void {
		if ( $engine instanceof ZEST_Estimate_Engine ) {
			self::$engine = $engine;
		}
		add_action( 'wp_ajax_zest_enqueue_parse', array( __CLASS__, 'ajax_enqueue' ) );
		add_action( 'wp_ajax_zest_job_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_zest_photo', array( __CLASS__, 'ajax_photo' ) );
		// The loopback runner is a SEPARATE request — register it on every load, not
		// only after an enqueue, or the background job never runs. Signature-gated.
		add_action( 'wp_ajax_zest_run_loopback', array( __CLASS__, 'ajax_loopback' ) );
		add_action( 'wp_ajax_nopriv_zest_run_loopback', array( __CLASS__, 'ajax_loopback' ) );
		add_action( 'zest_run_parse_job', array( __CLASS__, 'run_job' ) );
		add_action( 'zest_cleanup_stale_jobs', array( __CLASS__, 'cleanup_stale' ) );
		if ( ! wp_next_scheduled( 'zest_cleanup_stale_jobs' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'zest_cleanup_stale_jobs' );
		}
	}

	public static function engine(): ZEST_Estimate_Engine {
		if ( ! self::$engine ) {
			self::$engine = new ZEST_Estimate_Engine();
		}
		return self::$engine;
	}

	/** Is there an Ai that reads photos and works out a change said in words? Typed lines are read from the catalog without one. */
	public static function reads(): bool {
		return self::engine()->ai()->is_configured();
	}

	/**
	 * zest_photo { photo }: one picture of a handwritten note, kept as the person's own private photo in Media, on its way
	 * to the reader. { url }: the address a parse job takes (images[]). Refused before anything is kept when no Ai is set
	 * up, for only the Ai reads a picture.
	 */
	public static function ajax_photo(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		if ( ! self::reads() ) {
			wp_send_json_error( array( 'message' => __( 'Photos are read by the Ai, and it is not set up on this site. Type the items instead.', 'zorderz' ) ) );
		}
		$tmp = isset( $_FILES['photo']['tmp_name'] ) && is_string( $_FILES['photo']['tmp_name'] ) ? $_FILES['photo']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- a server path, checked with is_uploaded_file(); nonce verified in ZEST_Access::guard() above
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) || ! class_exists( 'ZDZ_User_Media' ) ) {
			wp_send_json_error( array( 'message' => __( 'The photo did not arrive. It may be too large for this site. Try again with a smaller one.', 'zorderz' ) ) );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$name  = isset( $_FILES['photo']['name'] ) ? sanitize_file_name( (string) wp_unslash( $_FILES['photo']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- sanitize_file_name() around it; nonce verified in ZEST_Access::guard() above
		$heic  = 1 === preg_match( '/\.hei[cf]\z/i', $name );
		$other = __( 'This is a photo in the iPhone\'s own format (HEIC), and this site cannot open it. Send it as a JPEG: on the iPhone choose Settings, Camera, Formats, Most Compatible, or take a screenshot of it.', 'zorderz' );
		if ( $heic && ! ( function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => 'image/heic' ) ) ) ) {
			wp_send_json_error( array( 'message' => $other ) );
		}
		$att = media_handle_upload( 'photo', 0, zdz_team_file_post(), zdz_team_file_overrides( array( 'mimes' => array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif' ) + ( $heic ? array( 'heic' => 'image/heic', 'heif' => 'image/heif' ) : array() ) ) ) );
		if ( is_wp_error( $att ) ) {
			wp_send_json_error( array( 'message' => __( 'The photo could not be used. Send a JPEG or a PNG.', 'zorderz' ) ) );
		}
		$url = (string) wp_get_attachment_url( $att );
		if ( $heic && ! preg_match( '/\.(?:jpe?g|png|webp)\z/i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {   // WordPress keeps such a photo as a JPEG where its picture library can
			wp_delete_attachment( $att, true );
			wp_send_json_error( array( 'message' => $other ) );
		}
		ZDZ_User_Media::save( array(
			'user_id'          => $uid,
			'file_url'         => $url,
			'wp_attachment_id' => $att,
			'filename'         => sanitize_file_name( isset( $_FILES['photo']['name'] ) ? (string) wp_unslash( $_FILES['photo']['name'] ) : 'note.jpg' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- sanitize_file_name() around it; nonce verified in ZEST_Access::guard() above
			'media_type'       => 'photo',
			'source_app'       => ZEST_APP_ID,
			'source_ref'       => 'est-note:' . $att,
			'privacy'          => 'private',
		) );
		wp_send_json_success( array( 'url' => $url ) );
	}

	/** Enqueue a parse job for the current user and kick a loopback runner. */
	public static function ajax_enqueue(): void {
		if ( ! check_ajax_referer( ZEST_NONCE, 'nonce', false ) || ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		$uid   = get_current_user_id();
		$text  = isset( $_POST['text'] ) ? sanitize_textarea_field( ZEST_Any_Words::mails( (string) wp_unslash( $_POST['text'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_textarea_field() around it: mails() only keeps an address in pointed brackets from being cut out as a tag
		$imgs  = ZEST_Estimate_Photos::to_read( isset( $_POST['images'] ) ? (array) wp_unslash( $_POST['images'] ) : array(), $uid ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every address goes through esc_url_raw() there, and only the person's own photos are kept
		if ( null === $imgs ) {
			wp_send_json_error( array( 'message' => ZEST_Estimate_Photos::not_theirs() ) );
		}
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$kind  = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$key   = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$ctx   = array( 'user_id' => $uid );
		// An 'import' job carries the text of a finished estimate or invoice (a PDF): read word for
		// word, nothing priced (parse_document()).
		if ( 'import' === $mode ) {
			$ctx['mode'] = 'import';
			if ( in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
				$ctx['kind'] = $kind;
			}
		} elseif ( 'modify' === $mode ) {
			// words, a photo, or both with changes for an estimate: read and applied in the worker
			$ctx['mode']            = 'modify';
			$ctx['estimate_number'] = isset( $_POST['estimate_number'] ) ? sanitize_text_field( wp_unslash( $_POST['estimate_number'] ) ) : '';
			$ctx['estimate_id']     = isset( $_POST['estimate_id'] ) ? (int) $_POST['estimate_id'] : 0;
			$text                   = isset( $_POST['instruction'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instruction'] ) ) : $text;
			$_POST['for_id']        = $ctx['estimate_id'];
			$ctx                   += self::meant_for( $uid );
			if ( class_exists( 'ZEST_Sealed' ) && $ctx['estimate_id'] > 0 ) {   // a gate code goes with that estimate's others
				$text = ZEST_Sealed::cut( $text, array( 'estimate', (string) $ctx['estimate_id'] ) );
			}
		} elseif ( 'measure' === $mode ) {
			// measurements for an estimate that is made already: read as an operator's words are, without a price
			$ctx += array( 'mode' => 'measure', 'measure' => true, 'is_operator_mode' => true, 'is_new_estimate' => false, 'for' => isset( $_POST['for'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['for'] ) ), 0, 40 ) : '' );
		} else {
			$ctx = self::new_ctx( $uid );
		}

		// gate codes are sealed before the words are stored or read (the hold rides with the job)
		$text = (string) apply_filters( 'zest_parse_input', $text );
		if ( class_exists( 'ZEST_Sealed' ) && '' !== ZEST_Sealed::current_hold() ) {
			$ctx['seal_hold'] = ZEST_Sealed::current_hold();
		}

		$put = ZEST_Readings::put( $uid, $text, $imgs, $ctx, $key );
		if ( $put['id'] <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'It could not be taken in just now. What you typed is still here: try again in a minute.', 'zorderz' ) ) );
		}
		if ( $put['new'] && ZEST_Readings::its_turn( $put['id'], $uid, (string) ( $ctx['group'] ?? '' ) ) ) {
			self::call( $put['id'] );
		}
		wp_send_json_success( array( 'job' => $put['id'] ) );
	}

	/**
	 * How words and photos for a new estimate are read for this person: an operator types an estimate in for somebody else, so
	 * nothing on it is priced. With what the screen said of it: the estimate its lines are for, and its place among several that
	 * were sent together.
	 */
	public static function new_ctx( int $uid ): array {
		return array(
			'user_id'          => $uid,
			'is_operator_mode' => user_can( $uid, 'zest_create_zero_estimates' ) && ! ZEST_Access::is_admin_tier( $uid ),
			'is_new_estimate'  => true,
		) + self::meant_for( $uid );
	}

	/** { for: the estimate this is for, group, number }: only an estimate that is this person's own. */
	private static function meant_for( int $uid ): array {
		$out = array();
		$row = isset( $_POST['for_id'] ) ? ZEST_Access::row( absint( wp_unslash( $_POST['for_id'] ) ), $uid ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- each caller checked the nonce first
		if ( is_array( $row ) && ZEST_Access::may_open( $row, $uid ) ) {
			$out['for'] = array( 'id' => (int) $row['id'], 'number' => (string) $row['billing_doc_num'], 'customer' => (string) $row['customer_name'] );
		}
		$group = isset( $_POST['group'] ) ? sanitize_key( wp_unslash( $_POST['group'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
		if ( preg_match( '/\A[a-f0-9]{8,40}\z/', $group ) ) {
			$out['group']  = $group;
			$out['number'] = isset( $_POST['number'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['number'] ) ), 0, 40 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
			$out          += ZEST_Reading_Photos::sent_along( $uid );
		}
		return $out;
	}

	/** Call the worker for a queued job of the person who asks: a request that is not waited for. */
	public static function call( int $job_id ): void {
		wp_remote_post( admin_url( 'admin-ajax.php' ), array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'body'      => array( 'action' => 'zest_run_loopback', 'job' => $job_id, 'sig' => self::sig( $job_id ) ),
			'cookies'   => $_COOKIE,
		) );
	}

	/**
	 * Queue typed words for $uid and start their worker without the visitor's cookies, so it runs as nobody signed in: of a
	 * Privacy View account's requests only a few are let through, and the worker's is none of them. A gate code in the
	 * words is cut and kept nowhere. The job's id, or 0 when it could not be kept.
	 */
	public static function enqueue_as_nobody( int $uid, string $text, array $ctx ): int {
		$job_id = ZEST_Readings::put( $uid, class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( $text ) : $text, array(), array( 'user_id' => $uid ) + $ctx )['id'];
		if ( $job_id > 0 ) {
			wp_remote_post( admin_url( 'admin-ajax.php' ), array(
				'timeout'  => 0.01,
				'blocking' => false,
				'body'     => array( 'action' => 'zest_run_loopback', 'job' => $job_id, 'sig' => self::sig( $job_id, 0 ) ),
				'cookies'  => array(),
			) );
		}
		return $job_id;
	}

	/** The loopback entry — verifies the signature, then runs the job. */
	public static function ajax_loopback(): void {
		$job = isset( $_POST['job'] ) ? (int) $_POST['job'] : 0;
		$sig = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : '';
		if ( $job <= 0 || ! hash_equals( self::sig( $job ), $sig ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		self::run_job( $job );
		wp_die();
	}

	/** Process one queued job: parse (vision when images present) and store the result. */
	public static function run_job( $job_id ): void {
		global $wpdb;
		$job_id = (int) $job_id;
		$table  = ZEST_DB::jobs_table();
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $job_id ), ARRAY_A );
		if ( ! $row || 'queued' !== $row['status'] ) {
			return;
		}
		if ( 1 !== (int) $wpdb->update( $table, array( 'status' => 'running', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $job_id, 'status' => 'queued' ) ) ) {
			return;   // another worker has it
		}
		ZEST_Progress::set( $job_id, 'reading', 30 );

		$ctx    = (array) json_decode( (string) $row['context_json'], true );
		$images = (array) json_decode( (string) $row['image_urls'], true );
		$engine = self::engine();

		if ( 'import' === ( $ctx['mode'] ?? '' ) ) {
			// Verbatim import parse: returns { ok, doc, warnings, error } — no pricing.
			$result = $engine->parse_document( (string) $row['input_text'], $ctx );
		} elseif ( 'modify' === ( $ctx['mode'] ?? '' ) && class_exists( 'ZEST_Dashboard' ) && method_exists( 'ZEST_Dashboard', 'compute_update_preview' ) ) {
			// a photo with changes: worked out to a preview and its hash, which the person confirms
			// (zest_update). Nothing is written here.
			$result = ZEST_Dashboard::compute_update_preview( array(
				'estimate_number' => (string) ( $ctx['estimate_number'] ?? '' ),
				'estimate_id'     => (int) ( $ctx['estimate_id'] ?? 0 ),
				'instruction'     => (string) $row['input_text'],
				'image_urls'      => $images,
				'confirm_hash'    => '',
				'doc'             => null,
			), (int) $row['user_id'] );
			$result['image_urls'] = array_values( array_map( 'strval', $images ) );   // they stay with the estimate once the change is made
		} elseif ( ! empty( $images ) ) {
			$read   = static function () use ( $engine, $images, $ctx, $row ): array {
				return $engine->parse_vision( $images, $ctx + array( 'typed' => (string) $row['input_text'] ) );   // what was typed beside the photos counts too
			};
			$result = 'measure' === ( $ctx['mode'] ?? '' ) ? ZEST_Sizes::apart( $read ) : $read();
			if ( ! empty( $result['ok'] ) && 'measure' !== ( $ctx['mode'] ?? '' ) ) {
				$result['estimate']['image_urls'] = array_values( array_map( 'strval', $images ) );   // they stay with the estimate that is made from them (ZEST_Estimate_Photos)
			}
		} else {
			$result = $engine->parse( (string) $row['input_text'], $ctx );
		}
		if ( empty( $ctx['mode'] ) ) {
			$result = ZEST_Rounded::made( $result, (int) $row['user_id'], (int) ( $ctx['for']['id'] ?? 0 ) );
		}

		ZEST_Progress::set( $job_id, 'pricing', 80 );
		if ( class_exists( 'ZEST_Sealed' ) ) {
			ZEST_Sealed::adopt( (string) ( $ctx['seal_hold'] ?? '' ) );
		}
		if ( empty( $ctx['_pv_test'] ) ) {   // (a test's words were cut of codes before they were kept, and none is kept for one)
			$result = (array) apply_filters( 'zest_parse_result', $result );   // a code a model read off a photo is never stored plain
		}
		$ok     = ! empty( $result['ok'] );
		$was    = $ok ? null : ZEST_Reading_Photos::before( $row, $ctx, (string) ( $result['error'] ?? '' ) );
		if ( null !== $was ) {   // read before from its words alone: that reading stands
			$result = $was;
			$ok     = true;
		}
		// one that was given up while this was still at work is ready after all; one that was closed meanwhile stays closed
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, result_json = %s, error_msg = %s, updated_at = %s WHERE id = %d AND status IN ('running','error')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix plus a fixed name (ZEST_DB::jobs_table())
			$ok ? 'done' : 'error', (string) wp_json_encode( $result ), $ok ? '' : (string) ( $result['error'] ?? __( 'It could not be read. Try again.', 'zorderz' ) ), current_time( 'mysql' ), $job_id ) );
		ZEST_Progress::set( $job_id, $ok ? 'done' : 'error', 100 );
		$next = ! empty( $ctx['group'] ) ? ZEST_Readings::next_of( (int) $row['user_id'], (string) $ctx['group'] ) : 0;
		if ( $next > 0 ) {
			self::call( $next );   // several that were sent together are read one after the other
		}
	}

	/** Poll a job's status/result — scoped to the caller's own jobs. */
	public static function ajax_status(): void {
		if ( ! check_ajax_referer( ZEST_NONCE, 'nonce', false ) || ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		global $wpdb;
		$job_id = isset( $_POST['job'] ) ? (int) $_POST['job'] : 0;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . ZEST_DB::jobs_table() . ' WHERE id = %d AND user_id = %d',
			$job_id, get_current_user_id()
		), ARRAY_A );
		$ctx = $row ? (array) json_decode( (string) $row['context_json'], true ) : array();
		if ( ! $row || ! empty( $ctx['_pv_test'] ) ) {   // a test estimate's dictation makes a test estimate only (ZEST_PV_Test)
			wp_send_json_error( array( 'message' => 'Job not found.' ), 404 );
		}
		$row = ZEST_Readings::looked_after( $row, true );
		if ( class_exists( 'ZEST_Sealed' ) ) {
			ZEST_Sealed::adopt( (string) ( $ctx['seal_hold'] ?? '' ) );
		}
		$result = 'done' === $row['status'] ? json_decode( (string) $row['result_json'], true ) : null;
		$result = is_array( $result ) ? ZEST_Reading_Photos::on_result( $result, (array) json_decode( (string) $row['context_json'], true ) ) : null;
		if ( $result && empty( $ctx['mode'] ) ) {   // one that was read before the business rounded its prices, too
			$result = ZEST_Rounded::made( $result, (int) $row['user_id'], (int) ( $ctx['for']['id'] ?? 0 ) );
		}
		wp_send_json_success( array(
			'status'   => $row['status'],
			'progress' => ZEST_Progress::get( $job_id ),
			'result'   => is_array( $result ) ? apply_filters( 'zest_parse_result', $result ) : null,
			'error'    => (string) $row['error_msg'],
			'reading'  => in_array( (string) ( $ctx['mode'] ?? '' ), array( '', 'modify' ), true ) ? ZEST_Readings::view( $row ) : null,
		) );
	}

	/** Drop jobs that are older than anything waits (ZEST_Readings::KEEP_DAYS), so the queue never grows without bound. */
	public static function cleanup_stale(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZEST_DB::jobs_table() . ' WHERE created_at < %s', ZEST_Readings::oldest() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
	}

	/** The worker's pass for one job, good for the person who started it ($as: for that user id instead). */
	private static function sig( int $job_id, ?int $as = null ): string {
		return wp_hash( 'zest_job_' . $job_id . '|' . ( null === $as ? get_current_user_id() : $as ) );
	}
}
