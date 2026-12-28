<?php
/**
 * ZRCPT Media: the photos a person already took in the app, as sets to make a receipt from.
 *
 * The Camera and Media apps keep every photo in the shared store (ZDZ_User_Media), with the time and
 * place it was taken. When somebody makes a receipt they need not upload them again: this class reads
 * the photos and groups them into sets.
 *
 * WHOSE PHOTOS: everybody has their own. The owner and administrators have the whole team's, because the
 * person in the office who makes the receipt is seldom the one who took the photos (sees_team()).
 *
 *   A set is what was uploaded together in the Media app (meta_json.batch.id): a person grouped those
 *   photos, so they are one set whatever their times say, and never mixed with others. Photos without
 *   such a mark are one set as long as one person took them, on one day, in one place, for one job, with
 *   no long pause.
 *
 * The newest set comes first (role 'newest'), then the one before it ('previous'), then the others
 * ('older'); its day is offered as the date of the work. The person chooses the sets and the photos.
 *
 * On the shared device these are the shared account's own photos. Without the theme's store there are no
 * sets, and the photos are uploaded.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZRCPT_Media {

	/** A pause this long between two photos starts another set: a morning and an afternoon visit are two. */
	const SESSION_GAP_SECONDS = 4 * 3600;

	/** Two photos farther apart than this are of two places, when both say where they were taken. */
	const GEO_CLUSTER_METERS = 100.0;

	/** How many days back photos are offered, until the business sets another number (lookback_days()). */
	const LOOKBACK_DAYS = 180;
	const MAX_LOOKBACK  = 1100; // three years

	/** Is the shared media store available on this install? */
	public static function is_available(): bool {
		return class_exists( 'ZDZ_User_Media' )
			&& method_exists( 'ZDZ_User_Media', 'get_user_media' );
	}

	/** Is this a number of days that photos can be offered from? */
	public static function days_ok( $v ): bool {
		return is_scalar( $v ) && 1 === preg_match( '/\A[0-9]{1,4}\z/', trim( (string) $v ) ) && (int) $v >= 1 && (int) $v <= self::MAX_LOOKBACK;
	}

	/** How many days back photos are offered: the Receipts settings, else LOOKBACK_DAYS (filter `zrcpt_photo_lookback_days`). */
	public static function lookback_days(): int {
		$opts = get_option( ZRCPT_Receipt::OPTION_KEY, array() );
		$days = is_array( $opts ) ? (int) ( $opts['photo_days'] ?? 0 ) : 0;
		$days = $days >= 1 && $days <= self::MAX_LOOKBACK ? $days : self::LOOKBACK_DAYS;
		return max( 1, (int) apply_filters( 'zrcpt_photo_lookback_days', $days ) );
	}

	/**
	 * Does this person choose from the whole team's photos? The owner and administrators: whoever may manage the site, or
	 * has a role that counts as an administrator's (ZDZ_User_Roles::is_admin_role()). Never an account in Privacy View,
	 * nor the shared device, whatever else they may do.
	 */
	public static function sees_team( int $user_id ): bool {
		if ( $user_id <= 0 || ZRCPT_Privacy_View::on( $user_id ) || ZRCPT_Houses::is_shared_device( $user_id ) ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		$user = get_userdata( $user_id );
		foreach ( $user && class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_admin_role' ) ? (array) ( $user->roles ?? array() ) : array() as $role ) {
			if ( ZDZ_User_Roles::is_admin_role( (string) $role ) ) {
				return true;
			}
		}
		return false;
	}

	/* ================================================================
	 * PUBLIC API
	 * ================================================================ */

	/**
	 * Recent photos, as sets, the newest first.
	 *
	 * @param int   $user_id  WordPress user ID.
	 * @param array $opts {
	 *     @type bool   $team            Everybody's photos, not only this person's. The caller has asked sees_team().
	 *     @type int    $lookback_days   How many days back (lookback_days()).
	 *     @type int    $max_photos      Hard cap on photos scanned (default 400).
	 * }
	 * @return array {
	 *     @type bool   available   Whether the store was reachable.
	 *     @type array  sessions    List of sessions, newest first. Each:
	 *         {
	 *           id            string  Stable per-result id ("sess-0", ...).
	 *           role          string  'newest' | 'previous' | 'older'.
	 *           captured_at   string  Best capture timestamp for the session.
	 *           date_display  string  Human date (e.g. "May 27, 2026").
	 *           photo_count   int
	 *           taken_by      int     Who took them.
	 *           has_gps       bool
	 *           gps_lat       float|null  Session centroid latitude.
	 *           gps_lng       float|null  Session centroid longitude.
	 *           photos        array   [ { media_id, attachment_id, url, thumb,
	 *                                     captured_at, gps_lat, gps_lng, filename } ]
	 *         }
	 *     @type int    total_photos
	 * }
	 */
	public static function get_sessions_for_user( int $user_id, array $opts = [] ): array {
		$out = [ 'available' => false, 'sessions' => [], 'total_photos' => 0 ];
		if ( $user_id <= 0 || ! self::is_available() ) {
			return $out;
		}
		$out['available'] = true;

		$lookback_days = max( 1, (int) ( $opts['lookback_days'] ?? self::lookback_days() ) );
		$max_photos    = max( 1, (int) ( $opts['max_photos'] ?? 400 ) );

		// Photos only: a sketch or a document is another media_type.
		$which = [ 'media_type' => 'photo', 'limit' => $max_photos, 'order' => 'DESC' ];
		$rows  = ! empty( $opts['team'] ) && method_exists( 'ZDZ_User_Media', 'get_all_media' )
			? ZDZ_User_Media::get_all_media( $which )
			: ZDZ_User_Media::get_user_media( $user_id, $which );

		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return $out;
		}

		$cutoff_ts = time() - ( $lookback_days * 86400 );
		$photos = [];
		foreach ( $rows as $r ) {
			$cap = self::row_timestamp( $r );
			if ( $cap === null ) continue;
			if ( $cap < $cutoff_ts ) continue;

			$lat = isset( $r['gps_lat'] ) && $r['gps_lat'] !== null && $r['gps_lat'] !== '' ? (float) $r['gps_lat'] : null;
			$lng = isset( $r['gps_lng'] ) && $r['gps_lng'] !== null && $r['gps_lng'] !== '' ? (float) $r['gps_lng'] : null;

			// What was uploaded together in the Media app has one mark; a photo of the Camera has none.
			$batch_id = ''; $batch_note = ''; $job_id = 0;
			$mj = trim( (string) ( $r['meta_json'] ?? '' ) );
			if ( $mj !== '' ) {
				$meta   = json_decode( $mj, true );
				$job_id = is_array( $meta ) ? (int) ( $meta['job_id'] ?? 0 ) : 0; // the job that was open on the camera
				if ( is_array( $meta ) && ! empty( $meta['batch'] ) && is_array( $meta['batch'] ) ) {
					$batch_id   = (string) ( $meta['batch']['id'] ?? '' );
					$batch_note = (string) ( $meta['batch']['note'] ?? '' );
				}
			}

			// A small picture that every browser shows: a row can have none, or a HEIC file, which most browsers do not
			// draw. WordPress has its own sizes of the attachment.
			$aid   = (int) ( $r['wp_attachment_id'] ?? 0 );
			$url   = (string) ( $r['file_url'] ?? '' );
			$thumb = trim( (string) ( $r['thumbnail_url'] ?? '' ) );
			$is_heic = (bool) preg_match( '/\.(heic|heif)(\?|#|$)/i', $url );
			if ( ( $thumb === '' || $thumb === $url ) && $aid > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
				$wp_thumb = wp_get_attachment_image_url( $aid, 'medium' );
				if ( ! $wp_thumb ) { $wp_thumb = wp_get_attachment_image_url( $aid, 'thumbnail' ); }
				if ( $wp_thumb ) { $thumb = (string) $wp_thumb; }
			}
			if ( $thumb === '' ) { $thumb = $url; }
			// The same for the photo itself, which goes on the receipt.
			if ( $is_heic && $aid > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
				$safe = wp_get_attachment_image_url( $aid, 'large' );
				if ( ! $safe ) { $safe = wp_get_attachment_image_url( $aid, 'full' ); }
				if ( $safe && ! preg_match( '/\.(heic|heif)(\?|#|$)/i', (string) $safe ) ) {
					$url = (string) $safe;
				}
			}

			$photos[] = [
				'media_id'      => (int) ( $r['id'] ?? 0 ),
				// media_id is the row in ZDZ_User_Media, this the WordPress attachment: a receipt keeps this one.
				'attachment_id' => $aid,
				'url'           => $url,
				'thumb'         => $thumb,
				'filename'      => (string) ( $r['filename'] ?? '' ),
				'captured_at'   => gmdate( 'Y-m-d H:i:s', $cap ),
				'_ts'           => $cap,
				'gps_lat'       => $lat,
				'gps_lng'       => $lng,
				'batch_id'      => $batch_id,
				'batch_note'    => $batch_note,
				'job_id'        => $job_id,
				'taken_by'      => (int) ( $r['user_id'] ?? 0 ),
			];
		}

		$out['total_photos'] = count( $photos );
		if ( empty( $photos ) ) {
			return $out;
		}

		usort( $photos, function ( $a, $b ) { return $b['_ts'] <=> $a['_ts']; } );

		$sessions = self::sessionize( $photos );

		foreach ( $sessions as $i => &$s ) {
			$s['role'] = [ 'newest', 'previous' ][ $i ] ?? 'older';
		}
		unset( $s );

		$out['sessions'] = $sessions;
		return $out;
	}

	/* ================================================================
	 * WHERE A PHOTO WAS TAKEN STAYS ON THE SERVER
	 *
	 * get_sessions_for_user() returns coordinates: they can be a customer's home.
	 * Whatever goes to a browser passes through sanitize_sessions_for_client()
	 * first, which takes every one of them out.
	 * ================================================================ */

	/**
	 * The sets as a browser may have them: no coordinate, and `loc_status`, a word for whether the set says where it was
	 * taken ('located' or 'unlocated'). Whether that place is this job's house is ZRCPT_Houses' to say.
	 *
	 * @param array $sessions From get_sessions_for_user()['sessions'].
	 */
	public static function sanitize_sessions_for_client( array $sessions ): array {
		$out = array();
		foreach ( $sessions as $s ) {
			if ( is_array( $s ) ) {
				$out[] = self::strip_coordinates( $s ) + array( 'loc_status' => empty( $s['has_gps'] ) ? 'unlocated' : 'located', 'selectable' => true );
			}
		}
		return $out;
	}

	/**
	 * A set without its coordinates, its own and each photo's. `has_gps` (yes or no) stays.
	 */
	private static function strip_coordinates( array $session ): array {
		unset( $session['gps_lat'], $session['gps_lng'] );
		if ( ! empty( $session['photos'] ) && is_array( $session['photos'] ) ) {
			$session['photos'] = array_map( static function ( $p ) {
				if ( is_array( $p ) ) {
					unset( $p['gps_lat'], $p['gps_lng'] );
				}
				return $p;
			}, $session['photos'] );
		}
		return $session;
	}

	/* ================================================================
	 * THE SETS
	 * ================================================================ */

	/**
	 * Group photos into sets: what was uploaded together is one set (see the top of this file), and the others are
	 * split where is_new_session() says so, one person's after another's: two crews at work at the same hour are two sets,
	 * not a new one at every photo.
	 *
	 * @param array $photos The photos, newest first.
	 * @return array The sets, newest first.
	 */
	private static function sessionize( array $photos ): array {
		$batches = [];   // batch_id => photos
		$loose   = [];   // the others
		foreach ( $photos as $p ) {
			$bid = (string) ( $p['batch_id'] ?? '' );
			if ( $bid !== '' ) { $batches[ $bid ][] = $p; }
			else               { $loose[] = $p; }
		}
		usort( $loose, static function ( $a, $b ) {
			return ( $a['taken_by'] ?? 0 ) <=> ( $b['taken_by'] ?? 0 ) ?: $b['_ts'] <=> $a['_ts'];
		} );

		$groups  = [];
		$current = [];
		$flush = function () use ( &$groups, &$current ) {
			if ( empty( $current ) ) return;
			$groups[] = $current;
			$current  = [];
		};
		$prev = null;
		foreach ( $loose as $p ) {
			if ( $prev !== null && self::is_new_session( $prev, $p ) ) {
				$flush();
			}
			$current[] = $p;
			$prev = $p;
		}
		$flush();

		foreach ( $batches as $bp ) {
			$groups[] = $bp;
		}

		// By the newest photo of each: sess-0 is the newest set.
		usort( $groups, function ( $a, $b ) {
			$na = 0; foreach ( $a as $p ) { if ( $p['_ts'] > $na ) $na = $p['_ts']; }
			$nb = 0; foreach ( $b as $p ) { if ( $p['_ts'] > $nb ) $nb = $p['_ts']; }
			return $nb <=> $na;
		} );

		$sessions = [];
		foreach ( $groups as $i => $g ) {
			usort( $g, function ( $a, $b ) { return $b['_ts'] <=> $a['_ts']; } );
			$sessions[] = self::finalize_session( $g, $i );
		}

		return $sessions;
	}

	/**
	 * Does photo $b, taken before $a, start another set?
	 */
	private static function is_new_session( array $a, array $b ): bool {
		$ba = (string) ( $a['batch_id'] ?? '' );
		$bb = (string) ( $b['batch_id'] ?? '' );
		if ( $ba !== '' || $bb !== '' ) {
			return $ba !== $bb;
		}

		if ( (int) ( $a['taken_by'] ?? 0 ) !== (int) ( $b['taken_by'] ?? 0 ) ) return true;

		// The job open on the camera says which house this is: two jobs, or a job and none, are never one set, however
		// close together the photos were taken.
		if ( (int) ( $a['job_id'] ?? 0 ) !== (int) ( $b['job_id'] ?? 0 ) ) return true;

		$gap = abs( $a['_ts'] - $b['_ts'] );

		if ( $gap > self::SESSION_GAP_SECONDS ) return true;

		if ( gmdate( 'Y-m-d', $a['_ts'] ) !== gmdate( 'Y-m-d', $b['_ts'] ) ) return true;

		if ( $a['gps_lat'] !== null && $a['gps_lng'] !== null
			&& $b['gps_lat'] !== null && $b['gps_lng'] !== null ) {
			$d = self::haversine_m( $a['gps_lat'], $a['gps_lng'], $b['gps_lat'], $b['gps_lng'] );
			if ( $d > self::GEO_CLUSTER_METERS ) return true;
		}

		return false;
	}

	/**
	 * One set as get_sessions_for_user() gives it: its middle, its day, and its photos.
	 *
	 * @param array $photos Its photos, newest first.
	 * @param int   $index  Its place in the list, from 0.
	 */
	private static function finalize_session( array $photos, int $index ): array {
		$lat_sum = 0.0; $lng_sum = 0.0; $geo_n = 0;
		$newest_ts = 0;
		foreach ( $photos as $p ) {
			if ( $p['gps_lat'] !== null && $p['gps_lng'] !== null ) {
				$lat_sum += $p['gps_lat']; $lng_sum += $p['gps_lng']; $geo_n++;
			}
			if ( $p['_ts'] > $newest_ts ) $newest_ts = $p['_ts'];
		}

		$has_gps = $geo_n > 0;
		$c_lat   = $has_gps ? round( $lat_sum / $geo_n, 7 ) : null;
		$c_lng   = $has_gps ? round( $lng_sum / $geo_n, 7 ) : null;

		$batch_id = ''; $batch_note = '';
		foreach ( $photos as $p ) {
			if ( ! empty( $p['batch_id'] ) ) {
				$batch_id   = (string) $p['batch_id'];
				$batch_note = (string) ( $p['batch_note'] ?? '' );
				break;
			}
		}

		$clean = array_map( function ( $p ) {
			return [
				'media_id'      => $p['media_id'],
				'attachment_id' => $p['attachment_id'] ?? 0,
				'url'           => $p['url'],
				'thumb'         => $p['thumb'],
				'captured_at'   => $p['captured_at'],
				'gps_lat'       => $p['gps_lat'],
				'gps_lng'       => $p['gps_lng'],
				'filename'      => $p['filename'],
			];
		}, $photos );

		return [
			'id'           => 'sess-' . $index,
			'role'         => 'older', // overwritten by caller
			'captured_at'  => gmdate( 'Y-m-d H:i:s', $newest_ts ),
			'date_display' => self::format_date( $newest_ts ),
			'date_input'   => gmdate( 'Y-m-d', $newest_ts ), // for <input type=date>
			'photo_count'  => count( $clean ),
			'has_gps'      => $has_gps,
			'gps_lat'      => $c_lat,
			'gps_lng'      => $c_lng,
			// uploaded together, and the note typed then
			'is_batch'     => ( $batch_id !== '' ),
			'batch_note'   => $batch_note,
			'taken_by'     => (int) ( $photos[0]['taken_by'] ?? 0 ),
			'photos'       => $clean,
		];
	}

	/* ================================================================
	 * SMALL HELPERS
	 * ================================================================ */

	/**
	 * Best timestamp for a media row, as a Unix epoch. EXIF captured_at wins;
	 * otherwise created_at (upload time). Returns null if neither parses.
	 */
	private static function row_timestamp( array $r ): ?int {
		$cap = trim( (string) ( $r['captured_at'] ?? '' ) );
		if ( $cap !== '' && $cap !== '0000-00-00 00:00:00' ) {
			$ts = strtotime( $cap );
			if ( $ts ) return $ts;
		}
		$created = trim( (string) ( $r['created_at'] ?? '' ) );
		if ( $created !== '' ) {
			$ts = strtotime( $created );
			if ( $ts ) return $ts;
		}
		return null;
	}

	/** Format an epoch as "May 27, 2026". */
	private static function format_date( int $ts ): string {
		return gmdate( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y' ), $ts );
	}

	/**
	 * Great-circle distance between two lat/lng points, in meters.
	 */
	private static function haversine_m( float $lat1, float $lng1, float $lat2, float $lng2 ): float {
		$R = 6371000.0; // Earth radius in meters
		$dLat = deg2rad( $lat2 - $lat1 );
		$dLng = deg2rad( $lng2 - $lng1 );
		$a = sin( $dLat / 2 ) ** 2
			+ cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $dLng / 2 ) ** 2;
		$c = 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
		return $R * $c;
	}
}
