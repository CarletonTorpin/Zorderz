<?php
/**
 * ZJOB_Part_Marks — the drawings and notes on a Project's photos.
 *
 * The platform keeps the drawings (ZDZ_Media_Marks): each person's is their own and is seen by whom they choose. Jobs does
 * three things for the photos of an opened Project, and decides nothing the platform decides:
 *
 *   whose they are   a drawing begun on an opened Project belongs to it (context "project:<id>") and starts shared with
 *                    "This Project's people". Who they are is Jobs' to say (audience()): the people confirmed on it, on any
 *                    step, or on another estimate of the same home; with the option `zjob_marks_for` at 'open' (rules.yml
 *                    `jobs.photo_notes_for`), everybody who may open the Project. Either way only while they may open it,
 *                    and never the shared device or an account in Privacy View.
 *   Notes on photos  every note this person may read on the Project's photos: what it says, who wrote it, their step here
 *                    and when; the people of the Project first, then the newest.
 *   the outline      how many drawings and notes this person sees on each photo, for its tile.
 *
 * The photos are the ones the opened Project shows this very person (ZJOB_Project_Media::view()), so Jobs vouches for the
 * photo; each drawing's own sharing still decides whether it is shown. The page asks once the Project is drawn: opening one
 * never waits for it.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Marks {

	const FOR_OPTION = 'zjob_marks_for';
	const MAX_NOTES  = 60;

	/** @var array<string,bool> "person|project" => on it?, once a request */
	private static $on = array();

	public static function init(): void {
		ZJOB_Project_Parts::add( 'marks', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zdz_media_layer_audience', array( __CLASS__, 'audience' ), 10, 3 );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_action( 'wp_ajax_zjob_photo_marks', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
	}

	public static function flush_memo(): void {
		self::$on = array();
	}

	public static function words( $w ) {
		return ( is_array( $w ) ? $w : array() ) + array(
			'photoNotes'     => __( 'Notes on photos', 'zorderz' ),
			'photoNotesHint' => __( 'Written on this Project\'s photos. Tap one to see it on its photo.', 'zorderz' ),
			'photoNoteYou'   => __( 'You', 'zorderz' ),
			'photoNoteAdmin' => __( 'Not shared: you see it as an administrator', 'zorderz' ),
			'photoNotesMore' => __( '%s more not shown.', 'zorderz' ),
			'photoNoteGone'  => __( 'That photo is not on this Project now. Open the Project again.', 'zorderz' ),
		);
	}

	/** Does the platform here keep drawings and notes? */
	public static function ready(): bool {
		return class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'notes_for_ids' ) && method_exists( 'ZDZ_User_Media', 'marks_for_ids' );
	}

	/** 'people': the people confirmed on the Project; 'open': whoever may open it. */
	public static function seen_by(): string {
		return 'open' === get_option( self::FOR_OPTION, 'people' ) ? 'open' : 'people';
	}

	/* ── who the Project's people are ───────────────────────────────────────────────────────────────────── */

	/**
	 * zdz_media_layer_audience ( bool $yes, int $viewer, string $context ): is this person one of "This Project's people"? The
	 * platform asks only for a drawing shared with them, and only once it knows that the viewer may see the photo.
	 */
	public static function audience( $yes, $viewer = 0, $context = '' ): bool {
		if ( $yes ) {
			return true;
		}
		$viewer = (int) $viewer;
		if ( $viewer <= 0 || ! is_string( $context ) || 0 !== strpos( $context, 'project:' ) ) {
			return false;
		}
		$pid = substr( $context, 8 );
		$k   = $viewer . '|' . $pid;
		if ( ! isset( self::$on[ $k ] ) ) {
			try {
				self::$on[ $k ] = self::on_project( $viewer, $pid );
			} catch ( \Throwable $e ) {
				self::$on[ $k ] = false; // it could not be told: the drawing stays with whoever made it
			}
		}
		return self::$on[ $k ];
	}

	private static function on_project( int $viewer, string $pid ): bool {
		$project = ZJOB_Project_Locate::is_id( $pid ) && ZJOB_My_Next::is_person( $viewer ) && ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $viewer ) ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $project || ! Zjob_Project_Visibility::may_view_project( $viewer, $project ) ) {
			return false;
		}
		if ( 'open' === self::seen_by() ) {
			return true;
		}
		foreach ( class_exists( 'ZJOB_Photo_Relevance' ) ? ZJOB_Photo_Relevance::own_ids( $project ) : array( $pid ) as $id ) { // the other estimates of its home count while they are shown together
			if ( in_array( $viewer, array_map( 'intval', array_column( ZJOB_Project_People::confirmed( $id ), 'user_id' ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/* ── the notes, and what each photo carries ─────────────────────────────────────────────────────────── */

	/** media id => the first photo of the Project's media that carries it. */
	private static function photos( array $media ): array {
		$out = array();
		foreach ( array( 'linked', 'record', 'near', 'named' ) as $k ) {
			foreach ( (array) ( $media[ $k ]['items'] ?? array() ) as $it ) {
				if ( (int) ( $it['media_id'] ?? 0 ) > 0 && ! isset( $out[ (int) $it['media_id'] ] ) ) {
					$out[ (int) $it['media_id'] ] = $it;
				}
			}
		}
		return $out;
	}

	/**
	 * { notes: [ { media_id, text, name, step, mine, unshared, when, thumb_url } ], more, photos: [ media id => { marks_n,
	 * notes_n, can_mark } ] } for one person who may open the Project.
	 *
	 * @param array $media the Project's photos as this person is shown them (ZJOB_Project_Media::view())
	 */
	public static function of( array $project, array $media, int $viewer ): array {
		$out    = array( 'notes' => array(), 'more' => 0, 'photos' => array() );
		$photos = self::ready() && $viewer > 0 ? self::photos( $media ) : array();
		if ( ! $photos ) {
			return $out;
		}
		$out['photos'] = (array) ZDZ_User_Media::marks_for_ids( array_keys( $photos ), $viewer, true );
		$steps         = array();
		$words         = ZJOB_Project_People::labels();
		foreach ( ZJOB_Project_People::confirmed( (string) $project['id'] ) as $role => $c ) {
			$steps[ (int) $c['user_id'] ][] = $words[ $role ] ?? $role;
		}
		$list = array();
		foreach ( (array) ZDZ_User_Media::notes_for_ids( array_keys( $photos ), $viewer, true ) as $n ) {
			$mid = (int) ( $n['media_id'] ?? 0 );
			if ( ! isset( $photos[ $mid ] ) || '' === trim( (string) ( $n['text'] ?? '' ) ) ) {
				continue;
			}
			$at     = (string) ( $n['at'] ?? '' );
			$list[] = array(
				'media_id'  => $mid,
				'text'      => (string) $n['text'],
				'name'      => (string) ( $n['name'] ?? '' ),
				'step'      => implode( ', ', $steps[ (int) ( $n['by'] ?? 0 ) ] ?? array() ),
				'mine'      => ! empty( $n['mine'] ),
				'unshared'  => 'admin' === (string) ( $n['seen_as'] ?? '' ), // its writer did not share it: an administrator chose to see everyone's
				'at'        => $at,
				'when'      => preg_match( '/\A\d{4}-\d{2}-\d{2}/', $at ) ? ZJOB_Visits::day_words( substr( $at, 0, 10 ) ) : '',
				'thumb_url' => (string) ( $photos[ $mid ]['thumb_url'] ?? '' ),
			);
		}
		usort( $list, static function ( $a, $b ) {
			return array( '' === $a['step'], $b['at'] ) <=> array( '' === $b['step'], $a['at'] );
		} );
		$out['more']  = max( 0, count( $list ) - self::MAX_NOTES );
		$out['notes'] = array_slice( $list, 0, self::MAX_NOTES );
		return $out;
	}

	/** The opened Project says only that there are drawings to ask for. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $project, $jobs, $visible );
		return self::ready() && $uid > 0 ? array( 'on' => true ) : null;
	}

	/** POST zjob_photo_marks { nonce, project_id } -> of(). For whoever may open the Project; never in Privacy View. */
	public static function ajax(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		if ( ! ZJOB_My_Next::is_person( $uid ) || ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() )
			|| ( class_exists( 'ZDZ_Plugin_API' ) && class_exists( 'ZJOB_Projects_App' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		$p = ZJOB_Project_Locate::is_id( $pid ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			wp_send_json_error( array( 'message' => __( 'That project is not available.', 'zorderz' ) ), 404 );
		}
		$out = self::of( $p, ZJOB_Project_Media::view( $p, Zjob_Install_Date::visible_rows( $uid, Zjob_Project::jobs_for( $pid ) ), $uid ), $uid );
		wp_send_json_success( class_exists( 'ZJOB_Sealed' ) ? ZJOB_Sealed::deep( $out ) : $out );
	}
}
