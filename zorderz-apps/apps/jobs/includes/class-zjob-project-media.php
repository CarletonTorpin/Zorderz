<?php
/**
 * ZJOB_Project_Media — the photos people put on a Project, and everything an opened Project shows of photos.
 *
 * {prefix}zdz_project_media holds one row each time a person adds a photo: which Project, which photo, how they came to it
 * (HOWS: at its address, by the customer's name, their own, or picked by someone who sees everyone's), who and when.
 * Taking it off keeps the row with who did and when. Adding is a write on the Project: for the people who may act on it
 * (Zjob_Project_Visibility::actor_may_use_project()), and only a photo they are shown there or their own. The photo id
 * comes from a request, so it is always checked first (visible_on()).
 *
 * view() is what an opened Project gets: the photos added to it and to the other estimates of its home, those on its
 * jobs, those at its address, those naming its customer, the documents there, and the jobs whose camera this person may
 * open. A photo is listed once, in the first of these it is in.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_Media {

	const OPT_READY = 'zjob_project_media_ready';
	const LIMIT     = 60;
	const MAX_PARTS = 12; // estimates of one home whose added photos are shown together
	const HOWS      = array( 'near', 'named', 'own', 'picked' );

	/** @var bool|null */
	private static $ready = null;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_project_photo_link', array( __CLASS__, 'ajax_link' ) );
		add_action( 'wp_ajax_zjob_project_photos', array( __CLASS__, 'ajax_photos' ) );
		// No _nopriv variants.
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_project_media';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id VARCHAR(64) NOT NULL DEFAULT '',
			media_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			how VARCHAR(8) NOT NULL DEFAULT '',
			added_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			added_at DATETIME NULL DEFAULT NULL,
			removed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			removed_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY project_id (project_id),
			KEY media_id (media_id),
			KEY added_by (added_by)
		) " . $wpdb->get_charset_collate() . ';' );
		$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		update_option( self::OPT_READY, $ok ? 1 : 0, true );
		self::$ready = null;
	}

	public static function ready(): bool {
		if ( null === self::$ready ) {
			self::$ready = 1 === (int) get_option( self::OPT_READY, 0 );
		}
		return self::$ready;
	}

	public static function flush_memo(): void {
		self::$ready = null;
	}

	/* ── Who ─────────────────────────────────────────────────────────────────────────────────────────────── */

	/** May this person put photos on this Project? The people who may act on it; never by being shown it. */
	public static function may_link( int $uid, array $project ): bool {
		return $uid > 0 && ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) && ! ZJOB_Photo_Relevance::privacy_view( $uid )
			&& Zjob_Project_Visibility::actor_may_use_project( $uid, $project );
	}

	/** May they take this one off: the admin tier, or whoever added it while they may still act on the Project. */
	private static function may_unlink( int $uid, int $added_by, bool $can_link ): bool {
		return ZJOB_Photo_Relevance::is_admin( $uid ) || ( $added_by === $uid && $can_link );
	}

	/* ── Reading ─────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The photos people added to these Projects, for one person: { on, items, can_link, unchecked?, reason? }.
	 *
	 * @param string[] $project_ids the opened Project and any others of its home (each one this person may open)
	 * @param array    $project     the opened Project
	 */
	public static function linked( array $project_ids, array $project, int $viewer ): array {
		global $wpdb;
		$out = array( 'on' => self::ready(), 'items' => array(), 'can_link' => false );
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), array( 'ZJOB_Project_Locate', 'is_id' ) ) ) );
		if ( ! self::ready() || $viewer <= 0 || ! $ids ) {
			return $out;
		}
		$out['can_link'] = self::may_link( $viewer, $project );
		$plain           = ZJOB_Project_Photos::privacy_sql( $viewer, false, $project );
		$privacy         = '';
		if ( '' !== $plain ) {
			// One added from "at this address" stays as readable as it was there; any other, as the Media library says.
			$near = array();
			foreach ( $ids as $pid ) {
				$part   = (string) ( $project['id'] ?? '' ) === $pid ? $project : ( Zjob_Project::get( $pid ) ?? $project );
				$near[] = $wpdb->prepare( '( l.project_id = %s', $pid ) . ZJOB_Project_Photos::privacy_sql( $viewer, true, $part ) . ' )';
			}
			$privacy = " AND ( ( l.how = 'near' AND ( " . implode( ' OR ', $near ) . " ) ) OR ( l.how <> 'near'" . $plain . ' ) )';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the app's own tables, one %s per id; the privacy clauses are prepared by their owner.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT l.project_id, l.how, l.added_by, l.added_at, ' . ZJOB_Project_Photos::COLS . ' FROM ' . self::table() . " l JOIN {$wpdb->prefix}zdz_user_media m ON m.id = l.media_id WHERE l.removed_at IS NULL AND l.project_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')', $ids ) . $privacy . ' ORDER BY COALESCE( m.captured_at, m.created_at ) DESC LIMIT ' . self::LIMIT, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return array( 'unchecked' => true, 'reason' => __( 'The photos added here could not be read just now.', 'zorderz' ) ) + $out;
		}
		list( $rows, $unread, $some ) = ZJOB_Photo_Relevance::for_project( $rows, $project, $viewer );
		$why                          = ZJOB_Photo_Relevance::unchecked_reason( $unread, $some, 'added' );
		if ( '' !== $why ) {
			$out['unchecked'] = true;
			$out['reason']    = $why;
		}
		$seen = array();
		foreach ( $rows as $r ) {
			if ( isset( $seen[ (int) $r['id'] ] ) || ZJOB_Project_Photos::is_document( $r ) ) {
				continue;
			}
			$seen[ (int) $r['id'] ] = true;
			$owner                  = (int) $r['photographer_id'];
			$from                   = class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'provenance' ) ? (int) ZDZ_User_Media::provenance( $r )['uploaded_by'] : $owner;
			$out['items'][]         = ZJOB_Project_Photos::item( $r, $viewer ) + array(
				'project_id'  => (string) $r['project_id'],
				'uploaded_by' => $from !== $owner ? ZJOB_Project_Photos::person( $from ) : '',
				'added_by'    => ZJOB_Project_Photos::person( (int) $r['added_by'] ),
				'how'         => (string) $r['how'],
				'can_unlink'  => self::may_unlink( $viewer, (int) $r['added_by'], $out['can_link'] ),
			);
		}
		return $out;
	}

	/** Everything an opened Project shows of photos, for one person who may open it. See the head of the file. */
	public static function view( array $project, array $jobs, int $viewer ): array {
		$pid   = (string) ( $project['id'] ?? '' );
		$parts = array( $pid );
		foreach ( array_slice( ZJOB_Photo_Relevance::own_ids( $project ), 1, self::MAX_PARTS - 1 ) as $other ) {
			$p = Zjob_Project::get( $other );
			if ( $p && Zjob_Project_Visibility::may_view_project( $viewer, $p ) ) {
				$parts[] = $other;
			}
		}
		$out = array(
			'linked'      => self::linked( $parts, $project, $viewer ),
			'record'      => ZJOB_Media::record( array_column( $jobs, 'id' ), $viewer, $project ),
			'near'        => ZJOB_Project_Photos::near_project( $project, $viewer ),
			'named'       => ZJOB_Project_Photos::named_project( $project, $viewer ),
			'docs'        => ZJOB_Project_Photos::documents_near_project( $project, $viewer ),
			'camera_jobs' => ZJOB_Media::camera_jobs( $jobs, $viewer ),
		);
		$seen = array();
		foreach ( array( 'linked', 'record', 'near', 'named' ) as $k ) {
			$keep = array();
			foreach ( (array) ( $out[ $k ]['items'] ?? array() ) as $it ) {
				if ( ! isset( $seen[ $it['media_id'] ] ) ) {
					$seen[ $it['media_id'] ] = true;
					$keep[]                  = $it;
				}
			}
			if ( isset( $out[ $k ]['items'] ) ) {
				$out[ $k ]['items'] = $keep;
			}
		}
		return $out;
	}

	/* ── Adding and taking off ───────────────────────────────────────────────────────────────────────────── */

	/**
	 * Which way this person comes to this photo on this Project (one of HOWS), or '' when they do not; $why then says
	 * 'no' or 'unread' (it could not be checked just now).
	 */
	public static function visible_on( int $media_id, array $project, int $viewer, string &$why = '' ): string {
		global $wpdb;
		$why = 'no';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, media_type, filename, file_url, source_app, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id = %d", $media_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			$why = '' !== (string) $wpdb->last_error ? 'unread' : 'no';
			return '';
		}
		if ( ZJOB_Project_Photos::is_document( $row ) ) {
			return '';
		}
		$no = ZJOB_Photo_Relevance::add_refusal( $row, $project );
		if ( '' !== $no ) {
			$why = $no;
			return '';
		}
		$how = '';
		if ( in_array( $media_id, array_column( ZJOB_Project_Photos::near_project( $project, $viewer, 60 )['items'] ?? array(), 'media_id' ), true ) ) {
			$how = 'near';
		} elseif ( in_array( $media_id, array_column( ZJOB_Project_Photos::named_project( $project, $viewer, 60 )['items'] ?? array(), 'media_id' ), true ) ) {
			$how = 'named';
		} elseif ( (int) $row['user_id'] === $viewer ) {
			$how = 'own';
		} elseif ( ZJOB_Project_Photos::sees_others( $viewer ) ) {
			$how = 'picked';
		}
		$why = '' === $how ? 'no' : '';
		return $how;
	}

	/**
	 * Put a photo on a Project, or take it off.
	 *
	 * @return true|WP_Error codes: zjob_photo_missing (no such Project for this person), _denied, _unseen, _unread, _off
	 */
	public static function link( string $project_id, int $media_id, bool $add, int $actor ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return new WP_Error( 'zjob_photo_off', __( 'Not available yet. Reload in a minute.', 'zorderz' ) );
		}
		$project = ZJOB_Project_Locate::is_id( $project_id ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! Zjob_Project_Visibility::may_view_project( $actor, $project ) ) {
			return new WP_Error( 'zjob_photo_missing', __( 'That project is not available.', 'zorderz' ) );
		}
		$can = self::may_link( $actor, $project );
		$cur = self::row_of( $project_id, $media_id );
		if ( ! $add ) {
			if ( ! $cur ) {
				return true;
			}
			if ( ! self::may_unlink( $actor, (int) $cur['added_by'], $can ) ) {
				return new WP_Error( 'zjob_photo_denied', __( 'Only the person who added it, or an administrator, can take it off.', 'zorderz' ) );
			}
			$ok = $wpdb->update( self::table(), array( 'removed_at' => current_time( 'mysql', true ), 'removed_by' => $actor ), array( 'id' => (int) $cur['id'] ), array( '%s', '%d' ), array( '%d' ) );
			ZJOB_Photo_Relevance::flush_memo();
			return false === $ok ? new WP_Error( 'zjob_photo_write', __( 'That could not be saved. Try again.', 'zorderz' ) ) : true;
		}
		if ( ! $can ) {
			return new WP_Error( 'zjob_photo_denied', __( 'You cannot add photos to this project.', 'zorderz' ) );
		}
		if ( $cur ) {
			return true;
		}
		$why = '';
		$how = self::visible_on( $media_id, $project, $actor, $why );
		if ( '' === $how ) {
			return new WP_Error( 'unread' === $why ? 'zjob_photo_unread' : 'zjob_photo_unseen', ZJOB_Photo_Relevance::refusal_words( $why ) );
		}
		return self::put( $project_id, $media_id, $how, $actor ) ? true : new WP_Error( 'zjob_photo_write', __( 'That could not be saved. Try again.', 'zorderz' ) );
	}

	/** The live row for a photo on a Project, or null. */
	private static function row_of( string $project_id, int $media_id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, added_by FROM ' . self::table() . ' WHERE project_id = %s AND media_id = %d AND removed_at IS NULL ORDER BY id ASC LIMIT 1', $project_id, $media_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
		return is_array( $r ) ? $r : null;
	}

	private static function put( string $project_id, int $media_id, string $how, int $actor ): bool {
		global $wpdb;
		$ok = $wpdb->insert( self::table(), array( 'project_id' => $project_id, 'media_id' => $media_id, 'how' => $how, 'added_by' => $actor, 'added_at' => current_time( 'mysql', true ) ), array( '%s', '%d', '%s', '%d', '%s' ) );
		ZJOB_Photo_Relevance::flush_memo();
		return (bool) $ok;
	}

	/** For other server code: put a person's own photo on a Project they may act on. True when it is there afterwards. */
	public static function link_own( string $project_id, int $media_id, int $uid ): bool {
		global $wpdb;
		if ( ! self::ready() || ! ZJOB_Project_Locate::is_id( $project_id ) || $media_id <= 0 || $uid <= 0 ) {
			return false;
		}
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, media_type, filename, file_url, source_app, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id = %d", $media_id ), ARRAY_A );
		$project = is_array( $row ) && (int) $row['user_id'] === $uid && ! ZJOB_Project_Photos::is_document( $row ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! self::may_link( $uid, $project ) || ! ZJOB_Photo_Relevance::may_add( $row, $project ) ) {
			return false;
		}
		return self::row_of( $project_id, $media_id ) || self::put( $project_id, $media_id, 'own', $uid );
	}

	/* ── Requests ────────────────────────────────────────────────────────────────────────────────────────── */

	private static function gate(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This action is not available on the shared device.', 'zorderz' ) ), 403 );
		}
		if ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && class_exists( 'ZJOB_Projects_App' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		return $uid;
	}

	/** POST zjob_project_photo_link { nonce, project_id, media_id, remove } -> { project_id, media_id, linked }. */
	public static function ajax_link(): void {
		$uid = self::gate();
		// phpcs:disable WordPress.Security.NonceVerification -- checked in gate().
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$mid = isset( $_POST['media_id'] ) ? (int) $_POST['media_id'] : 0;
		$add = empty( $_POST['remove'] );
		// phpcs:enable
		$r = self::link( $pid, $mid, $add, $uid );
		if ( is_wp_error( $r ) ) {
			$code = array( 'zjob_photo_missing' => 404, 'zjob_photo_denied' => 403, 'zjob_photo_unseen' => 403, 'zjob_photo_unread' => 409 );
			wp_send_json_error( array( 'message' => $r->get_error_message() ), $code[ $r->get_error_code() ] ?? 400 );
		}
		wp_send_json_success( array( 'project_id' => $pid, 'media_id' => $mid, 'linked' => $add ) );
	}

	/** POST zjob_project_photos { nonce, project_id } -> { media }: view() alone, for when the camera closes. */
	public static function ajax_photos(): void {
		$uid = self::gate();
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$p   = ZJOB_Project_Locate::is_id( $pid ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			wp_send_json_error( array( 'message' => __( 'That project is not available.', 'zorderz' ) ), 404 );
		}
		$jobs  = Zjob_Install_Date::visible_rows( $uid, Zjob_Project::jobs_for( $pid ) );
		$media = self::view( $p, $jobs, $uid );
		wp_send_json_success( array( 'project_id' => $pid, 'media' => class_exists( 'ZJOB_Sealed' ) ? ZJOB_Sealed::deep( $media ) : $media ) );
	}
}
