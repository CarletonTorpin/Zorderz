<?php
/**
 * ZJOB_Media — the photos on a job: which they are, how each came to be there, and how sure that is.
 *
 * One row per job and photo in {prefix}zdz_job_media. A photo gets there four ways:
 *
 *   asserted   taken from this job with the camera, or uploaded for it: a person said so by taking it here
 *   finish     one of the photos the job was marked complete with
 *   manual     a person tapped "Yes, this job's" on a suggestion
 *   schedule, geo, estimate   found by ZJOB_Photo_Match, when a person asked it to look
 *
 * and is `confirmed`, `probable` or `suggested`. Only a confirmed photo is the job's; the others are offered to a person,
 * who says Yes or No. No (detach()) is kept, so the matcher never offers the same photo for the same job again.
 *
 * WHO SEES THEM. The people who may open the job. A confirmed photo is the job's own and shown to all of them, except a
 * trailer's pick-up photo, a yard-sign photo at somebody else's home, and the Route Planner's other private photos; a
 * suggestion must be readable under the Media library's own rule and relevant to the person (ZJOB_Photo_Relevance).
 * for_jobs() hands other server code the ids and words only: an address is made for one viewer at a time (for_job()).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Media {

	const OPT_READY  = 'zjob_job_media_ready';
	const OPT_MARK   = 'zjob_job_media_backfill'; // { jobs, photos }: how far the first pass over older photos has come
	const CONFIDENCE = array( 'confirmed', 'probable', 'suggested' );
	const METHODS    = array( 'asserted', 'finish', 'schedule', 'geo', 'manual', 'estimate' );
	const ROLES      = array( 'site', 'finish', 'sketch', 'doc' );
	const CAMERA     = 'zdz-camera'; // the camera's app id

	/** @var bool|null */
	private static $ready = null;

	public static function init(): void {
		add_action( 'zcam_photo_saved', array( __CLASS__, 'on_camera_save' ), 10, 3 );
		add_action( 'zjob_job_audited', array( __CLASS__, 'on_job_audited' ), 30, 1 );
		add_action( 'wp_ajax_zjob_job_photos', array( __CLASS__, 'ajax_job_photos' ) );
		add_action( 'wp_ajax_zjob_find_media', array( __CLASS__, 'ajax_find_media' ) );
		add_action( 'wp_ajax_zjob_attach_media', array( __CLASS__, 'ajax_attach_media' ) );
		add_action( 'wp_ajax_zjob_detach_media', array( __CLASS__, 'ajax_detach_media' ) );
		// No _nopriv variants.
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_job_media';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			job_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			media_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			role VARCHAR(16) NOT NULL DEFAULT 'site',
			match_method VARCHAR(16) NOT NULL DEFAULT '',
			confidence VARCHAR(16) NOT NULL DEFAULT 'suggested',
			distance_m INT(11) NULL DEFAULT NULL,
			added_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			added_at DATETIME NULL DEFAULT NULL,
			detached_at DATETIME NULL DEFAULT NULL,
			detached_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY job_media (job_id, media_id),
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

	/** The photo half of both screens (assets/js/photos.js), with its words. Called as each screen is drawn. */
	public static function assets(): void {
		wp_enqueue_style( 'zjob-photos', ZJOB_URL . 'assets/css/photos.css', array(), zjob_asset_ver( 'assets/css/photos.css' ) );
		// Show code, on a job's card and on both opened screens: beside the photos wherever they are drawn.
		$show = class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'show_script' ) ? array( ZDZ_Sealed::show_script() ) : array();
		wp_enqueue_script( 'zjob-photos', ZJOB_URL . 'assets/js/photos.js', $show, zjob_asset_ver( 'assets/js/photos.js' ), true );
		wp_localize_script( 'zjob-photos', 'zjobPhotos', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( ZJOB_NONCE ),
			'words'   => self::words(),
		) );
		ZJOB_Job_Sheet::assets(); // a job can be opened wherever its photos are
	}

	/** What photos.js says, in the site's language; %s is a number or a name. */
	public static function words(): array {
		return array(
			'photo'        => __( 'Photo', 'zorderz' ),
			'photos'       => __( 'Photos', 'zorderz' ),
			/* translators: %s: how many photos. */
			'photosN'      => __( 'Photos (%s)', 'zorderz' ),
			/* translators: %s: how many photos a person is asked about. */
			'toCheck'      => __( '%s to check', 'zorderz' ),
			'open'         => ZJOB_Jobs::solo() ? __( 'Details', 'zorderz' ) : __( 'Open', 'zorderz' ),
			'take'         => __( 'Take photos', 'zorderz' ),
			'noCamera'     => __( 'The camera could not be opened here.', 'zorderz' ),
			'jobPhotos'    => __( 'Photos of this job', 'zorderz' ),
			'thisJob'      => __( 'This job\'s photos', 'zorderz' ),
			'noneYet'      => __( 'No photos on this job yet.', 'zorderz' ),
			'maybe'        => __( 'May be this job\'s', 'zorderz' ),
			'sayYesNo'     => __( 'Say Yes or No. A No is remembered.', 'zorderz' ),
			'yes'          => __( 'Yes', 'zorderz' ),
			'no'           => __( 'No', 'zorderz' ),
			'find'         => __( 'Look for photos of this job', 'zorderz' ),
			'finish'       => __( 'Completion photo', 'zorderz' ),
			'off'          => __( 'Take off', 'zorderz' ),
			'offSure'      => __( 'Take it off?', 'zorderz' ),
			'added'        => __( 'Added to this job.', 'zorderz' ),
			'notThis'      => __( 'Not this job\'s. It will not be offered again.', 'zorderz' ),
			'taken'        => __( 'Taken off this job.', 'zorderz' ),
			'onProject'    => __( 'On this project', 'zorderz' ),
			'fromJobs'     => __( 'From its jobs', 'zorderz' ),
			/* translators: %s: how many photos. */
			'jobAsks'      => __( '%s more may be a job\'s: open the job\'s photos to say.', 'zorderz' ),
			'atAddress'    => __( 'At this address', 'zorderz' ),
			'named'        => __( 'Named after the customer', 'zorderz' ),
			'docs'         => __( 'Documents at this address', 'zorderz' ),
			'takenHere'    => __( 'Photos taken here', 'zorderz' ),
			'notAll'       => __( 'Not every photo could be looked at.', 'zorderz' ),
			'document'     => __( 'Document', 'zorderz' ),
			/* translators: %s: how many photos. */
			'more'         => __( '%s more not shown here.', 'zorderz' ),
			'add'          => __( 'Add', 'zorderz' ),
			'addLong'      => __( 'Add to this project', 'zorderz' ),
			'addedProject' => __( 'Added to this project.', 'zorderz' ),
			'takenProject' => __( 'Taken off this project.', 'zorderz' ),
			'locate'       => __( 'Find this address now', 'zorderz' ),
			'located'      => __( 'Found.', 'zorderz' ),
			'loading'      => __( 'Loading', 'zorderz' ),
			'close'        => __( 'Close', 'zorderz' ),
			'notYours'     => __( 'You cannot change the photos of this job.', 'zorderz' ),
			'noJob'        => __( 'That job could not be found.', 'zorderz' ),
			'codeKept'     => __( 'A code for this job is kept sealed.', 'zorderz' ),
			/* translators: %s: a person's name */
			'uploadedBy'   => __( 'Uploaded by %s', 'zorderz' ),
			/* translators: %s: a person's name */
			'addedBy'      => __( 'Added here by %s', 'zorderz' ),
			'kiosk'        => __( 'Not available on the shared device.', 'zorderz' ),
			'signIn'       => __( 'Please sign in again.', 'zorderz' ),
			'failed'       => __( 'That did not work. Try again.', 'zorderz' ),
			'noAnswer'     => __( 'The server did not answer. Try again.', 'zorderz' ),
			'noNet'        => __( 'No connection. Try again.', 'zorderz' ),
		);
	}

	/** Whole numbers above 0, each once. PURE. */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
	}

	/* ── How a photo gets here ───────────────────────────────────────────────────────────────────────────── */

	/** The camera saved a photo that was opened from a job: it is that job's, when this person may work on it. */
	public static function on_camera_save( $media_id, $job_id, $user_id ): void {
		$media_id = (int) $media_id;
		$job_id   = (int) $job_id;
		$user_id  = (int) $user_id;
		if ( $media_id <= 0 || $job_id <= 0 || $user_id <= 0 || ! class_exists( 'ZJOB_Handoff' ) ) {
			return;
		}
		$job = ZJOB_Handoff::get( $job_id );
		if ( ! $job ) {
			return;
		}
		if ( ! ZJOB_Handoff::actor_can_manage( $user_id, $job ) ) {
			error_log( sprintf( 'Zorderz Jobs: person %d took a photo for job %d but may not work on it; the photo was not added to it.', $user_id, $job_id ) );
			return;
		}
		self::attach( $job_id, $media_id, array( 'method' => 'asserted', 'confidence' => 'confirmed', 'actor_id' => $user_id ) );
	}

	/** A job was marked complete with its finish photos: they are its photos too. Never breaks the job. */
	public static function on_job_audited( $context ): void {
		if ( ! is_array( $context ) || empty( $context['media_ids'] ) || empty( $context['job_id'] ) || ! class_exists( 'ZJOB_Handoff' ) ) {
			return;
		}
		try {
			$job = ZJOB_Handoff::get( (int) $context['job_id'] );
			if ( $job ) {
				self::sync_finish_photos( $job );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a job\'s finish photos could not be listed with its photos (' . get_class( $e ) . ').' );
		}
	}

	/** List a job's finish photos with its photos. @return int how many are on it */
	public static function sync_finish_photos( array $job, bool $quiet = true ): int {
		$id   = (int) ( $job['id'] ?? 0 );
		$mids = json_decode( (string) ( $job['finish_media_ids'] ?? '' ), true );
		$n    = 0;
		if ( $id > 0 && is_array( $mids ) ) {
			foreach ( self::ids( $mids ) as $mid ) {
				$r  = self::attach( $id, $mid, array( 'method' => 'finish', 'confidence' => 'confirmed', 'role' => 'finish', 'actor_id' => (int) ( $job['assigned_user_id'] ?? 0 ), 'quiet' => $quiet ) );
				$n += empty( $r['ok'] ) ? 0 : 1;
			}
		}
		return $n;
	}

	/**
	 * Put a photo on a job, or raise how sure that is. A photo a person took off stays off, unless a person puts it back.
	 *
	 * @param array $args { method, confidence, role, actor_id, distance_m, quiet: no history line }
	 * @return array{ok:bool,error:string,upgraded:bool}
	 */
	public static function attach( int $job_id, int $media_id, array $args = array() ): array {
		global $wpdb;
		$no = static function ( string $why ): array {
			return array( 'ok' => false, 'error' => $why, 'upgraded' => false );
		};
		if ( $job_id <= 0 || $media_id <= 0 ) {
			return $no( 'bad_request' );
		}
		if ( ! self::ready() ) {
			return $no( 'not_ready' );
		}
		$method = in_array( (string) ( $args['method'] ?? '' ), self::METHODS, true ) ? (string) $args['method'] : 'manual';
		$conf   = in_array( (string) ( $args['confidence'] ?? '' ), self::CONFIDENCE, true ) ? (string) $args['confidence'] : 'confirmed';
		$role   = in_array( (string) ( $args['role'] ?? '' ), self::ROLES, true ) ? (string) $args['role'] : 'site';
		$actor  = max( 0, (int) ( $args['actor_id'] ?? 0 ) );
		$dist   = isset( $args['distance_m'] ) && is_numeric( $args['distance_m'] ) ? (int) round( (float) $args['distance_m'] ) : null;
		$t      = self::table();
		$was    = $wpdb->get_row( $wpdb->prepare( "SELECT id, confidence, detached_at FROM {$t} WHERE job_id = %d AND media_id = %d", $job_id, $media_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
		if ( is_array( $was ) ) {
			$off = null !== $was['detached_at'];
			if ( $off && ! in_array( $method, array( 'manual', 'asserted' ), true ) ) {
				return $no( 'previously_detached' );
			}
			if ( ! $off && self::rank( $conf ) <= self::rank( (string) $was['confidence'] ) ) {
				return array( 'ok' => true, 'error' => '', 'upgraded' => false );
			}
			$set = array( 'role' => $role, 'match_method' => $method, 'confidence' => $conf, 'distance_m' => $dist, 'detached_at' => null, 'detached_by' => 0 );
			if ( $actor > 0 ) {
				$set['added_by'] = $actor; // the person who said Yes, not the pass that only suggested it
			}
			$ok = false !== $wpdb->update( $t, $set, array( 'id' => (int) $was['id'] ) );
			if ( ! $ok ) {
				return $no( 'update_failed' );
			}
		} else {
			$ok = $wpdb->insert( $t, array(
				'job_id'       => $job_id,
				'media_id'     => $media_id,
				'role'         => $role,
				'match_method' => $method,
				'confidence'   => $conf,
				'distance_m'   => $dist,
				'added_by'     => $actor,
				'added_at'     => current_time( 'mysql', true ),
			) );
			if ( ! $ok ) {
				return $no( 'insert_failed' );
			}
		}
		if ( 'confirmed' === $conf && empty( $args['quiet'] ) ) {
			self::say( $job_id, 'photo_added', $actor, self::link_words( $method, $dist ), array( 'media_id' => $media_id, 'method' => $method, 'count' => 1 ) );
		}
		return array( 'ok' => true, 'error' => '', 'upgraded' => is_array( $was ) );
	}

	/**
	 * Which of these are a person's own photos of the last day that they themselves put on this job, with the camera opened
	 * from it or by saying so: as good a finish photo as one uploaded to it. Never one that was only matched to it.
	 *
	 * @return int[]
	 */
	public static function own_on_job( int $job_id, int $uid, array $ids ): array {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids || $job_id <= 0 || $uid <= 0 || ! self::ready() ) {
			return array();
		}
		$since = ( new DateTimeImmutable( current_time( 'mysql' ) ) )->modify( '-1 day' )->format( 'Y-m-d H:i:s' ); // as a photo's row keeps its time
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table and the media store's; whole numbers only in the list.
		$got = $wpdb->get_col( $wpdb->prepare( 'SELECT l.media_id FROM ' . self::table() . " l JOIN {$wpdb->prefix}zdz_user_media m ON m.id = l.media_id WHERE l.job_id = %d AND l.detached_at IS NULL AND l.confidence = 'confirmed' AND l.match_method = 'asserted' AND l.added_by = %d AND m.user_id = %d AND m.media_type = 'photo' AND m.created_at >= %s AND l.media_id IN (" . implode( ',', $ids ) . ')', $job_id, $uid, $uid, $since ) );
		return array_map( 'intval', is_array( $got ) ? $got : array() );
	}

	/** Take a photo off a job. The row stays, so it is never offered for this job again. */
	public static function detach( int $job_id, int $media_id, int $actor ): array {
		global $wpdb;
		$n = self::ready() ? $wpdb->update( self::table(), array( 'detached_at' => current_time( 'mysql', true ), 'detached_by' => max( 0, $actor ) ), array( 'job_id' => $job_id, 'media_id' => $media_id ) ) : 0;
		if ( ! $n ) {
			return array( 'ok' => false, 'error' => 'not_found' );
		}
		self::say( $job_id, 'photo_removed', $actor, __( 'A photo was taken off this job.', 'zorderz' ), array( 'media_id' => $media_id ) );
		return array( 'ok' => true, 'error' => '' );
	}

	/** One line in the job's history. */
	public static function say( int $job_id, string $type, int $actor, string $words, array $context ): void {
		if ( class_exists( 'ZJOB_Handoff' ) ) {
			ZJOB_Handoff::record_event( $job_id, $type, $actor, $words, $context );
		}
	}

	/** How a photo came to a job, as its history says it. */
	public static function link_words( string $method, ?int $dist ): string {
		switch ( $method ) {
			case 'asserted':
				return __( 'A photo taken from this job was added.', 'zorderz' );
			case 'finish':
				return __( 'A completion photo was added.', 'zorderz' );
			case 'schedule':
				return __( 'A photo taken during the scheduled visit was added.', 'zorderz' );
			case 'estimate':
				return __( 'A photo from the estimate was added.', 'zorderz' );
			case 'geo':
				return null === $dist ? __( 'A photo taken at the address was added.', 'zorderz' )
					/* translators: %s: a distance, e.g. "60 ft". */
					: sprintf( __( 'A photo taken %s from the address was added.', 'zorderz' ), ZJOB_Project_Photos::distance_words( (float) $dist ) );
		}
		return __( 'A photo was added to this job.', 'zorderz' );
	}

	private static function rank( string $confidence ): int {
		$i = array_search( $confidence, self::CONFIDENCE, true );
		return false === $i ? 0 : count( self::CONFIDENCE ) - (int) $i;
	}

	/* ── Reading them ────────────────────────────────────────────────────────────────────────────────────── */

	/** One job's photos for one person, finish photos last. See for_job_judged(). */
	public static function for_job( int $job_id, bool $include_suggested = false, int $viewer = 0 ): array {
		return self::for_job_judged( $job_id, $include_suggested, $viewer )['media'];
	}

	/**
	 * One job's photos for one person: { media, reason }. `reason` says when some could not be checked or the list could
	 * not be read (never "none"). The caller has checked that this person may open the job.
	 */
	public static function for_job_judged( int $job_id, bool $include_suggested = false, int $viewer = 0 ): array {
		global $wpdb;
		$viewer = $viewer > 0 ? $viewer : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( $job_id <= 0 || $viewer <= 0 || ! self::ready() ) {
			return array( 'media' => array(), 'reason' => '' );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables and fixed SQL; the id is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.job_id, l.media_id, l.role, l.match_method, l.confidence, l.distance_m, ' . ZJOB_Project_Photos::COLS . ' FROM ' . self::table() . " l JOIN {$wpdb->prefix}zdz_user_media m ON m.id = l.media_id
			  WHERE l.job_id = %d AND l.detached_at IS NULL" . ( $include_suggested ? '' : " AND l.confidence = 'confirmed'" ) . " ORDER BY ( l.role = 'finish' ) ASC, m.captured_at ASC, l.id ASC",
			$job_id
		), ARRAY_A );
		// phpcs:enable
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return array( 'media' => array(), 'reason' => ZJOB_Photo_Relevance::read_failed( 'job' ) );
		}
		if ( ! $rows ) {
			return array( 'media' => array(), 'reason' => '' );
		}
		$project                = self::project_of( $job_id );
		list( $rows, $reason ) = self::judge( $rows, $project, $viewer, 'job' );
		$can                    = array();
		foreach ( $rows as $r ) {
			if ( 'confirmed' !== (string) $r['confidence'] ) {
				$can[ (int) $r['media_id'] ] = $r;
			}
		}
		foreach ( array_chunk( array_keys( $can ), ZJOB_Photo_Relevance::MAX_IDS ) as $part ) {
			ZJOB_Photo_Relevance::links( $part ); // read together, then asked one by one
		}
		$out = array();
		foreach ( $rows as $r ) {
			$mid  = (int) $r['media_id'];
			$item = self::item( $r, $viewer );
			if ( isset( $can[ $mid ] ) ) {
				$item['can_attach'] = null !== $project && ZJOB_Photo_Relevance::may_add( $r, $project );
			}
			$out[] = $item;
		}
		return array( 'media' => $out, 'reason' => $reason );
	}

	/** One photo as a job's list hands it out: how it came here, and never where on the map it was taken. */
	private static function item( array $r, int $viewer ): array {
		$meta = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
		return ZJOB_Project_Photos::item( $r, $viewer ) + array(
			'note'         => ZJOB_Project_Photos::quotable( (string) ( $r['description'] ?? '' ), 300 ),
			'has_gps'      => null !== ( $r['gps_lat'] ?? null ) && null !== ( $r['gps_lng'] ?? null ),
			'gps_accuracy' => is_array( $meta ) && isset( $meta['gps_accuracy'] ) ? (float) $meta['gps_accuracy'] : null,
			'role'         => (string) $r['role'],
			'match_method' => (string) $r['match_method'],
			'confidence'   => (string) $r['confidence'],
			'distance_m'   => null !== $r['distance_m'] ? (int) $r['distance_m'] : null,
			'why'          => self::why( $r ),
		);
	}

	/** Why a suggestion is offered, in words; '' for a photo that is the job's. */
	private static function why( array $r ): string {
		if ( 'confirmed' === (string) $r['confidence'] ) {
			return '';
		}
		if ( 'schedule' === (string) $r['match_method'] ) {
			return __( 'Taken during the scheduled visit', 'zorderz' );
		}
		return null !== $r['distance_m'] ? ZJOB_Project_Photos::why( (float) $r['distance_m'] ) : __( 'May be this job\'s', 'zorderz' );
	}

	/**
	 * Which of a list's rows this person is shown: [ rows, reason ]. $project: the job's Project, array() when it is in
	 * none, null when that could not be read (then only the person's own photos, and the list says why).
	 */
	private static function judge( array $rows, ?array $project, int $viewer, string $what ): array {
		if ( null === $project ) {
			if ( ZJOB_Photo_Relevance::is_admin( $viewer ) ) {
				return array( $rows, '' );
			}
			return array( array_values( array_filter( $rows, static function ( $r ) use ( $viewer ) {
				return (int) $r['photographer_id'] === $viewer && ! ZJOB_Photo_Relevance::pickup( $r ) && ! ZJOB_Photo_Relevance::from_planner( $r );
			} ) ), ZJOB_Photo_Relevance::unchecked_reason( true, false, $what ) );
		}
		$ask  = array();
		$mine = array();
		foreach ( $rows as $r ) {
			$sure = 'confirmed' === (string) $r['confidence'];
			if ( ! $sure && ! ZJOB_Project_Photos::may_read( $r, $viewer, $project ) ) {
				continue;
			}
			$ask[] = $r;
			// The job's own photos. One the matcher confirmed by itself is judged like any other.
			if ( $sure && ZJOB_Photo_Relevance::GUESS !== (string) $r['match_method'] ) {
				$mine[ (int) $r['id'] ] = true;
			}
		}
		list( $kept, $unread, $some, $capped ) = ZJOB_Photo_Relevance::for_project( $ask, $project, $viewer, $mine );
		return array( $kept, ZJOB_Photo_Relevance::unchecked_reason( $unread, $some, $what, false, $capped ) );
	}

	/** A job's Project (Zjob_Project::get()), array() when it is in none, null when it could not be read. */
	private static function project_of( int $job_id ): ?array {
		$pid = Zjob_Project::of_job( $job_id );
		return null === $pid ? null : ( '' === $pid ? array() : Zjob_Project::get( $pid ) );
	}

	/**
	 * The photos of several jobs, newest first, for other server code: { job_id, media_id, role, confidence, match_method,
	 * title, note, captured_at, photographer }. No address: that is made for one viewer (for_job()). Who may see each is
	 * the caller's to ask.
	 */
	public static function for_jobs( array $job_ids, bool $include_suggested = false, int $limit = 60 ): array {
		global $wpdb;
		$ids = self::ids( $job_ids );
		if ( ! $ids || ! self::ready() ) {
			return array();
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables and fixed SQL; whole numbers only.
		$rows = $wpdb->get_results( 'SELECT l.job_id, l.media_id, l.role, l.confidence, l.match_method, m.title, m.description, m.captured_at, m.user_id AS photographer_id FROM ' . self::table() . " l JOIN {$wpdb->prefix}zdz_user_media m ON m.id = l.media_id
			WHERE l.job_id IN (" . implode( ',', $ids ) . ') AND l.detached_at IS NULL' . ( $include_suggested ? '' : " AND l.confidence = 'confirmed'" ) . ' ORDER BY m.captured_at DESC, l.id DESC LIMIT ' . max( 1, min( 200, $limit ) ), ARRAY_A );
		// phpcs:enable
		return array_map( static function ( $r ) {
			return array(
				'job_id'       => (int) $r['job_id'],
				'media_id'     => (int) $r['media_id'],
				'title'        => (string) $r['title'],
				'note'         => (string) $r['description'],
				'captured_at'  => (string) $r['captured_at'],
				'photographer' => ZJOB_Project_Photos::person( (int) $r['photographer_id'] ),
				'role'         => (string) $r['role'],
				'confidence'   => (string) $r['confidence'],
				'match_method' => (string) $r['match_method'],
			);
		}, is_array( $rows ) ? $rows : array() );
	}

	/**
	 * A Project's photos from its jobs, for one person: { items, confirmed, suggested, reason, failed? }. Judged as each
	 * job's own list judges them, from one read. At most $limit items, newest first; the counts are of all of them.
	 */
	public static function record( array $job_ids, int $viewer, array $project, int $limit = 24 ): array {
		global $wpdb;
		$out = array( 'items' => array(), 'confirmed' => 0, 'suggested' => 0, 'reason' => '' );
		$ids = self::ids( $job_ids );
		if ( ! $ids || $viewer <= 0 || ! self::ready() ) {
			return $out;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables and fixed SQL; whole numbers only.
		$rows = $wpdb->get_results( 'SELECT l.job_id, l.media_id, l.role, l.match_method, l.confidence, l.distance_m, ' . ZJOB_Project_Photos::COLS . ' FROM ' . self::table() . " l JOIN {$wpdb->prefix}zdz_user_media m ON m.id = l.media_id
			WHERE l.job_id IN (" . implode( ',', $ids ) . ') AND l.detached_at IS NULL ORDER BY COALESCE( m.captured_at, m.created_at ) DESC, l.id DESC', ARRAY_A );
		// phpcs:enable
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return array( 'reason' => ZJOB_Photo_Relevance::read_failed( 'record' ), 'failed' => true ) + $out;
		}
		list( $rows, $out['reason'] ) = self::judge( $rows, $project, $viewer, 'record' );
		foreach ( $rows as $r ) {
			if ( 'confirmed' !== (string) $r['confidence'] ) {
				$out['suggested']++;
				continue;
			}
			$out['confirmed']++;
			if ( count( $out['items'] ) < $limit ) {
				$out['items'][] = array( 'job_id' => (int) $r['job_id'] ) + self::item( $r, $viewer );
			}
		}
		return $out;
	}

	/** The same counts without the photos: { confirmed, suggested, reason, failed? }. */
	public static function judged_counts( array $job_ids, int $viewer, array $project ): array {
		$r = self::record( $job_ids, $viewer, $project, 0 );
		unset( $r['items'] );
		if ( ! empty( $r['failed'] ) ) {
			$r['reason'] = ZJOB_Photo_Relevance::read_failed( 'counts' );
		}
		return $r;
	}

	/** How many photos are on each job: [ job id => { confirmed, suggested } ]. A number only; one read. A photo deleted since is not counted. */
	public static function counts_for( array $job_ids ): array {
		global $wpdb;
		$ids = self::ids( $job_ids );
		$out = array();
		if ( $ids && self::ready() ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; whole numbers only.
			foreach ( (array) $wpdb->get_results( 'SELECT l.job_id, SUM( l.confidence = \'confirmed\' ) AS confirmed, SUM( l.confidence <> \'confirmed\' ) AS suggested FROM ' . self::table() . " l JOIN {$wpdb->prefix}zdz_user_media m ON m.id = l.media_id WHERE l.detached_at IS NULL AND l.job_id IN (" . implode( ',', $ids ) . ') GROUP BY l.job_id', ARRAY_A ) as $r ) {
				$out[ (int) $r['job_id'] ] = array( 'confirmed' => (int) $r['confirmed'], 'suggested' => (int) $r['suggested'] );
			}
		}
		return $out;
	}

	/**
	 * What a job's card in the list needs of photos and the map, for all of them in one read each: `photos` (how many are
	 * the job's), `photos_ask` (how many a person may be asked about), `photos_open` (they may open its photos),
	 * `can_photo` (the camera may open from it) and `map` ({ lat, lng } or null, for Directions).
	 *
	 * @param array[] $cards the cards, each with its `id` and `customer_address`
	 * @param array[] $rows  the jobs they were made from
	 */
	public static function on_cards( array $cards, array $rows, int $viewer ): array {
		$n   = self::counts_for( array_column( $cards, 'id' ) );
		$map = ZJOB_Map_Point::for_addresses( array_column( $cards, 'customer_address' ) );
		$cam = array_flip( array_column( self::camera_jobs( $rows, $viewer ), 'id' ) );
		$by  = array_column( $rows, null, 'id' );
		foreach ( $cards as $i => $c ) {
			$cards[ $i ]['photos']      = (int) ( $n[ (int) $c['id'] ]['confirmed'] ?? 0 );
			$cards[ $i ]['photos_ask']  = (int) ( $n[ (int) $c['id'] ]['suggested'] ?? 0 );
			$cards[ $i ]['photos_open'] = isset( $by[ (int) $c['id'] ] ) && self::may_open( $viewer, $by[ (int) $c['id'] ] );
			$cards[ $i ]['can_photo']   = isset( $cam[ (int) $c['id'] ] );
			$cards[ $i ]['map']         = $map[ trim( (string) $c['customer_address'] ) ] ?? null;
		}
		return $cards;
	}

	/** May this person open and answer for a job's photos: those who may work on it, never the shared device or Privacy View. */
	private static function may_open( int $viewer, array $job ): bool {
		return $viewer > 0 && ! ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $viewer ) ) && ! ZJOB_Photo_Relevance::privacy_view( $viewer )
			&& ZJOB_Handoff::actor_can_manage( $viewer, $job );
	}

	/** The open jobs this person may work on and take photos from (they hold the camera): { id, label }[]. */
	public static function camera_jobs( array $jobs, int $viewer ): array {
		$out = array();
		if ( class_exists( 'ZDZ_Plugin_API' ) && ! ZDZ_Plugin_API::user_can_access_app( $viewer, self::CAMERA ) ) {
			return $out;
		}
		foreach ( $jobs as $j ) {
			if ( (int) ( $j['id'] ?? 0 ) <= 0 || in_array( (string) ( $j['status'] ?? '' ), array( 'done', 'cancelled' ), true ) || ! self::may_open( $viewer, $j ) ) {
				continue;
			}
			$label = function_exists( 'zjob_component_label' ) ? zjob_component_label( (string) ( $j['component'] ?? '' ) ) : (string) ( $j['component'] ?? '' );
			$out[] = array( 'id' => (int) $j['id'], 'label' => ZJOB_Jobs::count_of( $j['qty'] ?? 0 ) > 1 ? $label . ' (' . ZJOB_Jobs::count_of( $j['qty'] ) . ')' : $label );
		}
		return $out;
	}

	/** Which of these photos are this person's own (the admin tier: any that exist). Null when unread. */
	public static function own_photos( array $ids, int $viewer ): ?array {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids || $viewer <= 0 ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT id, user_id FROM {$wpdb->prefix}zdz_user_media WHERE id IN (" . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- a fixed table name; whole numbers only.
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$ok = array();
		foreach ( $rows as $r ) {
			if ( (int) $r['user_id'] === $viewer || ZJOB_Photo_Relevance::is_admin( $viewer ) ) {
				$ok[] = (int) $r['id'];
			}
		}
		return array_values( array_intersect( $ids, $ok ) );
	}

	/* ── Saying Yes ──────────────────────────────────────────────────────────────────────────────────────── */

	/** May this person put this photo on this job? */
	public static function may_attach( int $job_id, int $media_id, int $viewer ): bool {
		return '' === self::attach_refusal( $job_id, $media_id, $viewer );
	}

	/**
	 * Why not: 'no', 'unread' (it could not be checked just now) or ''. Only a photo the person is shown on this job, or
	 * their own; never a pick-up photo or a yard-sign photo at another home, whoever asks. The id comes from a request,
	 * so it is never taken at its word.
	 */
	public static function attach_refusal( int $job_id, int $media_id, int $viewer ): string {
		global $wpdb;
		if ( $job_id <= 0 || $media_id <= 0 || $viewer <= 0 ) {
			return 'no';
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, source_app, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id = %d", $media_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return '' !== (string) $wpdb->last_error ? 'unread' : 'no';
		}
		$project = self::project_of( $job_id );
		if ( null === $project ) {
			return 'unread';
		}
		$why = ZJOB_Photo_Relevance::add_refusal( $row, $project );
		if ( '' !== $why || (int) $row['user_id'] === $viewer || ZJOB_Photo_Relevance::is_admin( $viewer ) ) {
			return $why;
		}
		$list = self::for_job_judged( $job_id, true, $viewer );
		if ( in_array( $media_id, array_column( $list['media'], 'media_id' ), true ) ) {
			return '';
		}
		return ZJOB_Photo_Relevance::read_failed( 'job' ) === $list['reason'] ? 'unread' : 'no';
	}

	/** Look for photos that are this job's (ZJOB_Photo_Match). Only when a person asks: it writes what it finds. */
	public static function find_candidates( array $job, int $limit = 60 ): array {
		return ZJOB_Photo_Match::find( $job, $limit );
	}

	/** How many of the photos just found this person is shown. PURE. */
	public static function shown_new( array $candidates, array $media ): int {
		return count( array_intersect( array_unique( array_map( 'intval', array_column( $candidates, 'media_id' ) ) ), array_map( 'intval', array_column( $media, 'media_id' ) ) ) );
	}

	/* ── Photos from before this list was kept ───────────────────────────────────────────────────────────── */

	/**
	 * The first pass over older jobs and photos, a few at a time: finish photos, and photos taken or uploaded for a job by
	 * someone who may work on it. No history line: nothing happened today. @return int rows looked at; 0 when done
	 */
	public static function backfill( int $limit = 200 ): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$mark = get_option( self::OPT_MARK, array() );
		$mark = array( 'jobs' => (int) ( $mark['jobs'] ?? 0 ), 'photos' => (int) ( $mark['photos'] ?? 0 ) );
		$was  = $mark;
		$lim  = max( 1, min( 1000, $limit ) );
		$n    = 0;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; values are placeholders.
		$jobs = $wpdb->get_results( $wpdb->prepare( 'SELECT id, assigned_user_id, finish_media_ids FROM ' . ZJOB_DB::table() . " WHERE id > %d AND finish_media_ids IS NOT NULL AND finish_media_ids <> '' ORDER BY id ASC LIMIT %d", $mark['jobs'], $lim ), ARRAY_A );
		foreach ( is_array( $jobs ) ? $jobs : array() as $j ) {
			self::sync_finish_photos( $j );
			$mark['jobs'] = (int) $j['id'];
			$n++;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id > %d AND source_app IN ('zdz-camera','jobs') AND meta_json LIKE %s ORDER BY id ASC LIMIT %d", $mark['photos'], '%' . $wpdb->esc_like( '"job_id":' ) . '%', $lim ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$mark['photos'] = (int) $r['id'];
			$meta           = json_decode( (string) $r['meta_json'], true );
			$jid            = is_array( $meta ) ? (int) ( $meta['job_id'] ?? 0 ) : 0;
			$job            = $jid > 0 ? ZJOB_Handoff::get( $jid ) : null;
			$n++;
			if ( $job && ZJOB_Handoff::actor_can_manage( (int) $r['user_id'], $job ) ) {
				self::attach( $jid, (int) $r['id'], array( 'method' => 'asserted', 'confidence' => 'confirmed', 'actor_id' => (int) $r['user_id'], 'quiet' => true ) );
			}
		}
		if ( $mark !== $was ) {
			update_option( self::OPT_MARK, $mark, false );
		}
		return $n;
	}

	/* ── Requests ────────────────────────────────────────────────────────────────────────────────────────── */

	/** The gate every request here shares: [ person, job ], or the request ends. */
	private static function gate(): array {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => 'kiosk_forbidden' ), 403 );
		}
		// A second lock behind the platform's own list of what a Privacy View account may ask for.
		if ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$job = $id > 0 ? ZJOB_Handoff::get( $id ) : null;
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => $id > 0 ? 'not_found' : 'bad_request' ), $id > 0 ? 404 : 400 );
		}
		if ( ! ZJOB_Handoff::actor_can_manage( $uid, $job ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		return array( $uid, $job );
	}

	/** The job's photos as every request here answers with them. */
	private static function reply( int $uid, array $job, array $more = array() ): array {
		$got = self::for_job_judged( (int) $job['id'], true, $uid );
		return array(
			'id'           => (int) $job['id'],
			'media'        => $got['media'],
			'media_reason' => $got['reason'],
			'access'       => class_exists( 'ZJOB_Sealed' ) ? ZJOB_Sealed::of_job( $job, $uid ) : null, // the way in stands above the photos
		) + $more;
	}

	/** POST zjob_job_photos { nonce, id } -> { id, media, media_reason, access }. */
	public static function ajax_job_photos(): void {
		list( $uid, $job ) = self::gate();
		wp_send_json_success( self::reply( $uid, $job ) );
	}

	/** POST zjob_find_media { nonce, id } -> the photos, and how many were added and suggested. */
	public static function ajax_find_media(): void {
		list( $uid, $job ) = self::gate();
		// The person asked, so its address is looked up now if it never was: without a point nothing can be near it.
		$addr = trim( (string) ( $job['customer_address'] ?? '' ) );
		if ( '' !== $addr && ZJOB_Project_Locate::available() && ! ZJOB_Project_Locate::points_for( array( $addr ) )
			&& ZJOB_Project_Locate::askable( $addr ) && ZJOB_Project_Locate::rate_ok( $uid ) && ZJOB_Project_Locate::site_ok() ) {
			try {
				ZDZ_Geocoder::resolve( $addr );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Jobs: an address lookup failed (' . get_class( $e ) . ').' );
			}
		}
		$found = self::find_candidates( $job );
		$out   = self::reply( $uid, $job );
		// Counted as this person is shown them; one the schedule and the map agree on is added, not a suggestion.
		$sure  = array_filter( $found['candidates'], static function ( $c ) {
			return 'confirmed' === (string) $c['confidence'];
		} );
		$maybe = array_filter( $found['candidates'], static function ( $c ) {
			return 'confirmed' !== (string) $c['confidence'];
		} );
		$added = (int) $found['attached'] + self::shown_new( $sure, $out['media'] );
		$sugg  = self::shown_new( $maybe, $out['media'] );
		if ( ! $added && ! $sugg ) {
			$words = __( 'No more photos of this job were found.', 'zorderz' );
		} else {
			$words = implode( ' ', array_filter( array(
				/* translators: %d: photos. */
				$added ? sprintf( _n( '%d photo added.', '%d photos added.', $added, 'zorderz' ), $added ) : '',
				/* translators: %d: photos. */
				$sugg ? sprintf( _n( '%d may be this job\'s: say Yes or No.', '%d may be this job\'s: say Yes or No.', $sugg, 'zorderz' ), $sugg ) : '',
			) ) );
		}
		wp_send_json_success( $out + array( 'attached' => $added, 'suggested' => $sugg, 'message' => trim( $words . ' ' . $out['media_reason'] ) ) );
	}

	/** POST zjob_attach_media { nonce, id, media_id }: "Yes, this job's". */
	public static function ajax_attach_media(): void {
		list( $uid, $job ) = self::gate();
		$mid = isset( $_POST['media_id'] ) ? (int) $_POST['media_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$why = $mid > 0 ? self::attach_refusal( (int) $job['id'], $mid, $uid ) : 'no';
		if ( '' !== $why ) {
			wp_send_json_error( array( 'message' => ZJOB_Photo_Relevance::refusal_words( $why ) ), 'unread' === $why ? 409 : 403 );
		}
		$r = self::attach( (int) $job['id'], $mid, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => $uid ) );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => __( 'That could not be saved. Try again.', 'zorderz' ) ), 400 );
		}
		ZJOB_Photo_Relevance::flush_memo();
		wp_send_json_success( self::reply( $uid, $job ) );
	}

	/** POST zjob_detach_media { nonce, id, media_id }: "No", or take it off. */
	public static function ajax_detach_media(): void {
		list( $uid, $job ) = self::gate();
		$mid = isset( $_POST['media_id'] ) ? (int) $_POST['media_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$r   = self::detach( (int) $job['id'], $mid, $uid );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => __( 'That photo is not on this job.', 'zorderz' ) ), 404 );
		}
		ZJOB_Photo_Relevance::flush_memo();
		wp_send_json_success( self::reply( $uid, $job ) );
	}
}
