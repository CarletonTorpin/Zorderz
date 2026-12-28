<?php
/**
 * ZJOB_Photo_Match — finding the photos that are a job's, when a person asks it to look ("Look for photos of this job").
 *
 * WHAT IT LOOKS AT, strongest first:
 *   1. photos taken or uploaded for this very job: added at once;
 *   2. photos its worker took during the booked visit (SLACK minutes either side): probable;
 *   3. photos taken at its address, by anyone: suggested, or probable when a sharp fix by the job's own people says so;
 *   and one that is both 2 and 3 is confirmed.
 *
 * NEXT DOOR. Customers can be direct neighbours, and an address's point is worked out along the street: it can stand in
 * the road or before the wrong house. So nothing is confirmed while it may be somebody else's (doubtful()): a photo
 * taken from another job, tied to another customer's Project, or named after another customer (its tag, note, or title
 * says their whole name: a place never outvotes a name), never is; and when another customer's job nearby was
 * due around the same time, the photo must be told apart:
 *   the lot    which property lot it stands well inside (ZJOB_Parcels, when the business has a layer of lots);
 *   the trail  where the same person's photos just before and after it stand;
 *   the visit  whose booked hours it falls in, and which address it is clearly nearer.
 * Not told apart: it stays a suggestion, and a person says. What was confirmed before by these rules is checked again.
 *
 * It never offers a trailer's pick-up photo or a photo of the Route Planner's, and never one a person took off this job.
 * The distances and minutes are starting values; a business may tune them on the filter `zjob_photo_match`.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Photo_Match {

	/** The starting values: metres and minutes. */
	const LIMITS = array(
		'same_house_m' => 15.0,  // two addresses' points this close may be one house's
		'same_point_m' => 2.0,   // two addresses with no street to compare, at one point
		'tight_m'      => 30.0,  // a phone's fix this sharp is a good one
		'slack_min'    => 90,    // a visit's photos may be this early or late
		'clear_min'    => 60,    // this long outside the other visit's hours is not at it
		'reach_min'    => 180,   // a visit can run over by this much
		'trail_min'    => 20,    // photos this close in time say where the person was
		'trail_near_m' => 20.0,  // one photo of the trail, this close, is enough
		'lot_radius_m' => 200.0, // the lots read around a job
	);

	/** Words that name one dwelling of several, and the forms a unit is written in. */
	const DWELLING = array( 'upper', 'lower', 'rear', 'front', 'back', 'upstairs', 'downstairs', 'basement' );
	const UNIT_RE  = '/(?:(?<=\s)(apt|apartment|unit|ste|suite|spc|space|bldg|building|lot|no)(?:\.?\s*#\s*|\.\s*|\s+|(?=\d))|#\s*)([\w-]*\d[\w-]*|[a-z])(?:\s+([a-z])(?=\s))?(?=\s)/u';

	/** One of the LIMITS, as this business has it. */
	public static function lim( string $key ): float {
		$d = (float) self::LIMITS[ $key ];
		if ( ! function_exists( 'apply_filters' ) ) {
			return $d;
		}
		$v = (array) apply_filters( 'zjob_photo_match', self::LIMITS );
		return isset( $v[ $key ] ) && is_numeric( $v[ $key ] ) && (float) $v[ $key ] >= 0 ? (float) $v[ $key ] : $d;
	}

	/** Rows of a query, or null when it could not be read. */
	private static function rows( string $sql, array $args = array() ): ?array {
		global $wpdb;
		$r = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- each caller's own fixed SQL over the app's tables; every value is a placeholder or a whole number.
		return is_array( $r ) && '' === (string) $wpdb->last_error ? $r : null;
	}

	/** Jobs with their point (job_lat, job_lng; null when not located) and their Project's id ('' for none). Null when unread. */
	private static function placed( array $jobs ): ?array {
		$of  = Zjob_Project::of_jobs( array_column( $jobs, 'id' ) );
		$pts = ZJOB_Project_Locate::points_for( array_column( $jobs, 'customer_address' ) );
		if ( null === $of ) {
			return null;
		}
		foreach ( $jobs as $i => $j ) {
			$p                       = $pts[ trim( (string) ( $j['customer_address'] ?? '' ) ) ] ?? null;
			$jobs[ $i ]['job_lat']    = $p ? $p['lat'] : null;
			$jobs[ $i ]['job_lng']    = $p ? $p['lng'] : null;
			$jobs[ $i ]['project_id'] = (string) ( $of[ (int) $j['id'] ] ?? '' );
		}
		return $jobs;
	}

	private static function accuracy( $meta_json ): ?float {
		$m = json_decode( (string) $meta_json, true );
		return is_array( $m ) && isset( $m['gps_accuracy'] ) && is_numeric( $m['gps_accuracy'] ) ? (float) $m['gps_accuracy'] : null;
	}

	/** Look, write what was found, and say so: { attached, confirmed, suggested, candidates: { media_id, method, confidence, distance_m }[] }. */
	public static function find( array $job, int $limit = 60 ): array {
		$out = array( 'attached' => 0, 'confirmed' => 0, 'suggested' => 0, 'candidates' => array() );
		$id  = (int) ( $job['id'] ?? 0 );
		if ( $id <= 0 || ! ZJOB_Media::ready() ) {
			return $out;
		}
		$limit = max( 1, min( 200, $limit ) );
		$um    = $GLOBALS['wpdb']->prefix . 'zdz_user_media';
		$jm    = ZJOB_Media::table();
		$at    = self::placed( array( $job ) );
		$known = null !== $at; // is its Project known? If not, nothing found for it can be told from a neighbour's
		$job   = $known ? $at[0] : array( 'job_lat' => null, 'job_lng' => null, 'project_id' => '' ) + $job;
		$found = array();
		$when  = array(); // photo => [ taken, lat, lng ]
		$meta  = array(); // photo => its data

		// 1. Taken or uploaded for this job.
		foreach ( (array) self::rows( "SELECT id, meta_json FROM {$um} WHERE meta_json LIKE %s ORDER BY captured_at ASC LIMIT %d", array( '%' . $GLOBALS['wpdb']->esc_like( '"job_id":' . $id ) . '%', $limit ) ) as $r ) {
			$m = json_decode( (string) $r['meta_json'], true );
			if ( is_array( $m ) && (int) ( $m['job_id'] ?? 0 ) === $id ) { // "12" is also found inside "123"
				$found[ (int) $r['id'] ] = array( 'method' => 'asserted', 'confidence' => 'confirmed', 'distance_m' => null );
			}
		}
		// 2. Its worker's, during the visit.
		$win    = self::window( $job );
		$worker = (int) ( $job['assigned_user_id'] ?? 0 );
		if ( $win && $worker > 0 ) {
			foreach ( (array) self::rows( "SELECT id, captured_at, gps_lat, gps_lng, source_app, media_type, meta_json FROM {$um} WHERE user_id = %d AND captured_at BETWEEN %s AND %s ORDER BY captured_at ASC LIMIT %d", array( $worker, $win['from'], $win['to'], $limit ) ) as $r ) {
				if ( ! isset( $found[ (int) $r['id'] ] ) && self::may_offer( $r ) ) {
					$found[ (int) $r['id'] ] = array( 'method' => 'schedule', 'confidence' => 'probable', 'distance_m' => null );
					$when[ (int) $r['id'] ]  = array( (string) $r['captured_at'], $r['gps_lat'], $r['gps_lng'] );
					$meta[ (int) $r['id'] ]  = (string) $r['meta_json'];
				}
			}
		}
		// 3. At its address.
		if ( null !== $job['job_lat'] ) {
			list( $dy, $dx ) = ZJOB_Project_Locate::reach( $job['job_lat'], ZJOB_Project_Photos::radius_m() * 1.2 );
			foreach ( (array) self::rows( "SELECT id, user_id, captured_at, gps_lat, gps_lng, source_app, media_type, meta_json FROM {$um} WHERE gps_lat BETWEEN %f AND %f AND gps_lng BETWEEN %f AND %f ORDER BY captured_at DESC LIMIT %d", array( $job['job_lat'] - $dy, $job['job_lat'] + $dy, $job['job_lng'] - $dx, $job['job_lng'] + $dx, $limit * 3 ) ) as $r ) {
				$mid = (int) $r['id'];
				$acc = self::accuracy( $r['meta_json'] );
				$v   = self::may_offer( $r ) ? ZDZ_Geocoder::same_property( (float) $r['gps_lat'], (float) $r['gps_lng'], $job['job_lat'], $job['job_lng'], $acc ) : array( 'same' => false );
				if ( ! $v['same'] ) {
					continue;
				}
				if ( isset( $found[ $mid ] ) ) {
					if ( 'schedule' === $found[ $mid ]['method'] ) { // the visit and the place agree
						$found[ $mid ] = array( 'method' => 'schedule', 'confidence' => 'confirmed', 'distance_m' => $v['distance_m'] );
					}
					continue;
				}
				$theirs        = in_array( (int) $r['user_id'], array( $worker, (int) ( $job['created_by'] ?? 0 ) ), true );
				$found[ $mid ] = array(
					'method'     => 'geo',
					'confidence' => $theirs && null !== $acc && $acc <= self::lim( 'tight_m' ) ? 'probable' : 'suggested',
					'distance_m' => $v['distance_m'],
				);
			}
		}
		// Nothing is confirmed while it may be somebody else's.
		$sure = array();
		foreach ( $found as $mid => $f ) {
			if ( 'asserted' !== $f['method'] && 'confirmed' === $f['confidence'] ) {
				$sure[] = $mid;
			}
		}
		$doubt = $sure ? ( $known ? self::doubtful( $job, $sure, $meta, $when ) : null ) : array();
		foreach ( $found as $mid => $f ) {
			if ( null === $doubt && 'asserted' !== $f['method'] ) {
				unset( $found[ $mid ] ); // it could not be checked: nothing is guessed at all
			} elseif ( $doubt && in_array( $mid, $doubt, true ) ) {
				$found[ $mid ]['confidence'] = 'suggested';
			}
		}
		$again = $known ? self::check_again( $job, $win ) : array();
		foreach ( $again as $c ) {
			$out[ $c['confidence'] ]++;
			$out['candidates'][] = $c;
		}
		// Write what is new.
		$have = array();
		foreach ( $found ? (array) self::rows( "SELECT media_id FROM {$jm} WHERE job_id = %d", array( $id ) ) : array() as $r ) {
			$have[ (int) $r['media_id'] ] = true;
		}
		foreach ( $found as $mid => $f ) {
			if ( isset( $have[ $mid ] ) ) {
				continue;
			}
			$mine = 'asserted' === $f['method'];
			$r    = ZJOB_Media::attach( $id, $mid, $f + array( 'actor_id' => $mine ? $worker : 0 ) );
			if ( empty( $r['ok'] ) ) {
				continue;
			}
			if ( $mine ) {
				$out['attached']++;
				continue;
			}
			$out[ 'confirmed' === $f['confidence'] ? 'confirmed' : 'suggested' ]++;
			$out['candidates'][] = array( 'media_id' => $mid ) + $f;
		}
		ZJOB_Photo_Relevance::flush_memo();
		return $out;
	}

	/** May this row be offered for a job at all? A photo or a video, not the Route Planner's. */
	private static function may_offer( array $r ): bool {
		return ! ZJOB_Project_Photos::is_document( $r ) && ! ZJOB_Photo_Relevance::pickup( $r ) && ! ZJOB_Photo_Relevance::from_planner( $r );
	}

	/**
	 * What these rules confirmed or only suggested before, checked again now that more may be known: one that is in doubt
	 * goes back to a suggestion, and one that no longer is becomes the job's. Never a photo a person decided on.
	 *
	 * @return array<int,array{media_id:int,method:string,confidence:string,distance_m:int|null}> what changed
	 */
	private static function check_again( array $job, ?array $win ): array {
		$id   = (int) $job['id'];
		$rows = self::rows( 'SELECT l.media_id, l.confidence, m.user_id, m.captured_at, m.gps_lat, m.gps_lng, m.source_app, m.media_type, m.meta_json FROM ' . ZJOB_Media::table() . " l JOIN {$GLOBALS['wpdb']->prefix}zdz_user_media m ON m.id = l.media_id WHERE l.job_id = %d AND l.detached_at IS NULL AND l.match_method = %s", array( $id, ZJOB_Photo_Relevance::GUESS ) );
		$old  = array();
		$new  = array();
		$meta = array();
		$when = array();
		$dist = array();
		foreach ( (array) $rows as $r ) {
			$mid          = (int) $r['media_id'];
			$meta[ $mid ] = (string) $r['meta_json'];
			$when[ $mid ] = array( (string) $r['captured_at'], $r['gps_lat'], $r['gps_lng'] );
			if ( 'confirmed' === (string) $r['confidence'] ) {
				$old[] = $mid;
				continue;
			}
			if ( ! $win || null === $job['job_lat'] || (int) $r['user_id'] !== (int) ( $job['assigned_user_id'] ?? 0 ) || null === $r['gps_lat'] || null === $r['gps_lng']
				|| (string) $r['captured_at'] < $win['from'] || (string) $r['captured_at'] > $win['to'] || ! self::may_offer( $r ) ) {
				continue;
			}
			$v = ZDZ_Geocoder::same_property( (float) $r['gps_lat'], (float) $r['gps_lng'], $job['job_lat'], $job['job_lng'], self::accuracy( $r['meta_json'] ) );
			if ( $v['same'] ) {
				$new[]        = $mid;
				$dist[ $mid ] = (int) round( $v['distance_m'] );
			}
		}
		$out = array();
		foreach ( $old ? (array) self::doubtful( $job, $old, $meta, $when ) : array() as $mid ) {
			if ( $GLOBALS['wpdb']->update( ZJOB_Media::table(), array( 'confidence' => 'suggested' ), array( 'job_id' => $id, 'media_id' => $mid, 'match_method' => ZJOB_Photo_Relevance::GUESS, 'confidence' => 'confirmed' ) ) ) {
				$out[] = array( 'media_id' => $mid, 'method' => 'schedule', 'confidence' => 'suggested', 'distance_m' => null );
				ZJOB_Media::say( $id, 'photo_added', 0, __( 'A photo taken during the scheduled visit is now only a suggestion: it may be another job\'s.', 'zorderz' ), array( 'media_id' => $mid, 'method' => 'schedule' ) );
			}
		}
		$doubt = $new ? self::doubtful( $job, $new, $meta, $when ) : null;
		foreach ( null === $doubt ? array() : array_diff( $new, $doubt ) as $mid ) {
			$r = ZJOB_Media::attach( $id, $mid, array( 'method' => 'schedule', 'confidence' => 'confirmed', 'distance_m' => $dist[ $mid ] ) );
			if ( ! empty( $r['upgraded'] ) ) {
				$out[] = array( 'media_id' => $mid, 'method' => 'schedule', 'confidence' => 'confirmed', 'distance_m' => $dist[ $mid ] );
			}
		}
		return $out;
	}

	/* ── Somebody else's? ────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Which of these photos may be another customer's. Null when it could not be checked.
	 *
	 * @param array $job   with job_lat, job_lng and project_id (placed())
	 * @param int[] $ids   photos
	 * @param array $meta  photo => its data (JSON)
	 * @param array $when  photo => [ taken, lat, lng ]
	 * @return int[]|null
	 */
	public static function doubtful( array $job, array $ids, array $meta, array $when ): ?array {
		$id  = (int) $job['id'];
		$own = array();
		if ( '' !== $job['project_id'] ) {
			$project = Zjob_Project::get( $job['project_id'] );
			if ( ! $project ) {
				return null;
			}
			$own = ZJOB_Photo_Relevance::own_ids( $project );
		}
		$links = array();
		foreach ( array_chunk( array_values( $ids ), ZJOB_Photo_Relevance::MAX_IDS ) as $part ) {
			$got = ZJOB_Photo_Relevance::links( $part, false ); // what the hourly pass thinks is not asked
			if ( null === $got ) {
				return null;
			}
			$links += $got;
		}
		$out = array();
		$acc = array();
		foreach ( $ids as $mid ) {
			$m           = json_decode( (string) ( $meta[ $mid ] ?? '' ), true );
			$from        = is_array( $m ) ? (int) ( $m['job_id'] ?? 0 ) : 0;
			$acc[ $mid ] = self::accuracy( $meta[ $mid ] ?? '' );
			$l           = $links[ $mid ] ?? null;
			if ( ( $from > 0 && $from !== $id ) || ( $l && ! $l['guess'] && array_diff( $l['projects'], $own ) ) ) {
				$out[ $mid ] = $mid; // taken from another job, or of another customer's Project
			}
		}
		$named = ZJOB_Project_Photos::named_after_others( array_diff( $ids, $out ), array( 'id' => $job['project_id'], 'customer_name' => (string) ( $job['customer_name'] ?? '' ), 'customer_address' => (string) ( $job['customer_address'] ?? '' ), 'lat' => $job['job_lat'], 'lng' => $job['job_lng'] ) );
		if ( null === $named ) {
			return null;
		}
		$out += array_combine( $named, $named );
		$left = array_values( array_diff( $ids, $out ) );
		$due  = $left ? self::others_due( $job, $own ) : array();
		if ( null === $due ) {
			return null;
		}
		$say  = $left ? self::lot_say( $job, $left, $when, $acc, $due ) : array();
		$out += array_filter( array_combine( array_keys( $say ), array_keys( $say ) ) ?: array(), static function ( $mid ) use ( $say ) {
			return 'there' === $say[ $mid ];
		} );
		return array_values( $out + self::nearer_there( $job, array_values( array_diff( $left, array_keys( $say ) ) ), $when, $acc, $due ) );
	}

	/** Other customers' jobs close by, due within two days of this one, each with its window in `win`. Null when unread. */
	private static function others_due( array $job, array $own ): ?array {
		$start = (string) ( $job['scheduled_start_utc'] ?? '' );
		$t0    = self::is_time( $start ) ? strtotime( $start . ' UTC' ) : false;
		if ( null === $job['job_lat'] || false === $t0 ) {
			return array();
		}
		// Another customer's visit, never a Privacy View account's test, which nobody but the two may learn of from a doubt.
		$test = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::jobs_sql( 0 ) : '';
		$rows = self::rows( 'SELECT id, status, customer_address, scheduled_start_utc, scheduled_end_utc, scheduled_tz FROM ' . ZJOB_DB::table() . " WHERE id <> %d AND status <> 'cancelled' AND scheduled_start_utc BETWEEN %s AND %s{$test} ORDER BY id ASC LIMIT 1000", array( (int) $job['id'], gmdate( 'Y-m-d H:i:s', $t0 - 2 * 86400 ), gmdate( 'Y-m-d H:i:s', $t0 + 2 * 86400 ) ) );
		$rows = null === $rows ? null : self::placed( $rows );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $o ) {
			if ( null === $o['job_lat'] || ZJOB_Project_Locate::dist_m( $job['job_lat'], $job['job_lng'], $o['job_lat'], $o['job_lng'] ) > 600
				|| ( '' !== $o['project_id'] && in_array( $o['project_id'], $own, true ) ) || self::same_house( $job, $o ) ) {
				continue;
			}
			$o['win'] = self::window( $o );
			if ( $o['win'] ) {
				$out[] = $o;
			}
		}
		return $out;
	}

	/** By the visits' hours and the distances alone: which of these photos may be at one of the other jobs? */
	private static function nearer_there( array $job, array $ids, array $when, array $acc, array $due ): array {
		$out   = array();
		$house = self::lim( 'same_house_m' );
		$mine  = self::has_end( $job ) ? self::window( $job, 0 ) : null;
		foreach ( $ids ? $due : array() as $o ) {
			$win   = $o['win'];
			$clear = $mine && self::has_end( $o ) ? self::window( $o, (int) self::lim( 'clear_min' ) ) : null;
			$reach = self::window( $o, (int) self::lim( 'reach_min' ) );
			foreach ( $ids as $mid ) {
				$w = $when[ $mid ] ?? null;
				if ( ! $w || '' === $w[0] || null === $w[1] || null === $w[2] ) {
					continue;
				}
				$in_win   = $w[0] >= $win['from'] && $w[0] <= $win['to'];
				$in_reach = $reach && $w[0] >= $reach['from'] && $w[0] <= $reach['to'];
				$day      = substr( $w[0], 0, 10 );
				if ( ! $in_win && ! $in_reach && ( $day < substr( $win['from'], 0, 10 ) || $day > substr( $win['to'], 0, 10 ) ) ) {
					continue;
				}
				$there = ZJOB_Project_Locate::dist_m( (float) $w[1], (float) $w[2], $o['job_lat'], $o['job_lng'] );
				$here  = ZJOB_Project_Locate::dist_m( (float) $w[1], (float) $w[2], $job['job_lat'], $job['job_lng'] );
				if ( ! $in_win ) {
					if ( $here > $there + $house && ( $in_reach || $there <= $house ) ) {
						$out[ $mid ] = $mid;
					}
					continue;
				}
				if ( $here + max( $house, (float) ( $acc[ $mid ] ?? 0 ) ) < $there ) {
					continue; // clearly here
				}
				if ( $there + $house >= $here && $clear && $w[0] >= $mine['from'] && $w[0] <= $mine['to'] && ( $w[0] < $clear['from'] || $w[0] > $clear['to'] ) ) {
					continue; // during this visit, and well outside the other
				}
				$out[ $mid ] = $mid;
			}
		}
		return $out;
	}

	/* ── The lot and the trail ───────────────────────────────────────────────────────────────────────────── */

	/**
	 * What the property lots, and where the same person's other photos stand, say of each photo: 'here', 'there', or
	 * nothing (left out).
	 */
	private static function lot_say( array $job, array $ids, array $when, array $acc, array $due ): array {
		if ( ! class_exists( 'ZJOB_Parcels' ) || ! ZJOB_Parcels::available() || null === $job['job_lat'] ) {
			return array();
		}
		$radius = self::lim( 'lot_radius_m' );
		ZJOB_Parcels::ensure( $job['job_lat'], $job['job_lng'], $radius, true );
		$lots = ZJOB_Parcels::lots_near( $job['job_lat'], $job['job_lng'], $radius + 50 );
		$mine = $lots ? ZJOB_Parcels::lots_of_address( (string) $job['customer_address'], $lots ) : array();
		if ( ! $mine ) {
			return array(); // the lots do not know this address: nothing can be told from them
		}
		list( $several, $theirs ) = self::on_lots( $job, $mine, $lots, $due );
		$where = static function ( $lat, $lng, ?float $a, string $taken ) use ( $lots, $mine, $several, $theirs ): string {
			$loc = ZJOB_Parcels::locate( (float) $lat, (float) $lng, $a, $lots );
			if ( ! $loc['sure'] ) {
				return '';
			}
			if ( in_array( $loc['in'][0], $mine, true ) ) {
				return $several ? '' : 'here'; // a lot of several homes says nothing about which of them
			}
			$day = substr( $taken, 0, 10 );
			foreach ( $theirs[ $loc['in'][0] ] ?? array() as $d ) {
				if ( '' !== $day && $day >= $d[0] && $day <= $d[1] ) {
					return 'there';
				}
			}
			return '';
		};
		$say    = array();
		$unsure = array();
		foreach ( $ids as $mid ) {
			$w = $when[ $mid ] ?? null;
			if ( ! $w || null === $w[1] || null === $w[2] ) {
				continue;
			}
			$v = $where( $w[1], $w[2], $acc[ $mid ] ?? null, $w[0] );
			if ( '' !== $v ) {
				$say[ $mid ] = $v;
			} elseif ( '' !== $w[0] ) {
				$unsure[] = $mid;
			}
		}
		return $unsure ? $say + self::trail_say( $job, $unsure, $when, $due, $lots, $mine, $where, $radius ) : $say;
	}

	/** Is this job's lot the home of more than one household, and which lots are the other jobs', on which days? */
	private static function on_lots( array $job, array $mine, array $lots, array $due ): array {
		$hk      = self::house_key( (string) $job['customer_address'] );
		$several = count( $mine ) > 1 || false !== strpos( $hk, ' unit ' ) || false !== strpos( $hk, ' bldg ' );
		foreach ( $mine as $lot ) {
			$several = $several || (int) ( $lots[ $lot ]['units'] ?? 0 ) > 1;
		}
		$theirs = array();
		foreach ( $due as $o ) {
			$ad = (string) $o['customer_address'];
			$at = ZJOB_Parcels::lots_of_address( $ad, $lots );
			foreach ( $at as $lot ) {
				if ( in_array( $lot, $mine, true ) ) {
					$several = true;
				} else {
					$theirs[ $lot ][] = array( substr( $o['win']['from'], 0, 10 ), substr( $o['win']['to'], 0, 10 ) );
				}
			}
			if ( $at ) {
				continue;
			}
			// An address the lots do not have may be one more home on this very lot ("40A", "40 1/2", a home behind).
			$bare = ZJOB_Parcels::bare( $ad );
			if ( ( $bare !== $ad && array_intersect( ZJOB_Parcels::lots_of_address( $bare, $lots ), $mine ) )
				|| array_intersect( ZJOB_Parcels::home_lots( $o['job_lat'], $o['job_lng'], $lots, self::lim( 'same_house_m' ) ), $mine ) ) {
				$several = true;
			}
			if ( ! ZJOB_Parcels::elsewhere( $ad, $o['job_lat'], $o['job_lng'], $lots, $mine, self::lim( 'same_house_m' ) ) ) {
				foreach ( $mine as $lot ) {
					$several = $several || ZJOB_Parcels::between( $ad, $lots[ $lot ], $lots );
				}
			}
		}
		return array( $several, $theirs );
	}

	/**
	 * A photo no lot could settle, by where the same person stood just before and just after it. One at the other house on
	 * either side leaves it there, unless it is clearly nearer this one; two at this house, or one very close to it, and
	 * the photo at this lot's edge, put it here.
	 */
	private static function trail_say( array $job, array $ids, array $when, array $due, array $lots, array $mine, callable $where, float $radius ): array {
		$um   = $GLOBALS['wpdb']->prefix . 'zdz_user_media';
		$mins = (int) self::lim( 'trail_min' ) * 60;
		$own  = self::rows( "SELECT id, user_id FROM {$um} WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' );
		$who  = array();
		foreach ( (array) $own as $r ) {
			if ( (int) $r['user_id'] > 0 ) {
				$who[ (int) $r['id'] ] = (int) $r['user_id'];
			}
		}
		if ( ! $who ) {
			return array();
		}
		$times = array_map( static function ( $mid ) use ( $when ) {
			return (string) $when[ $mid ][0];
		}, $ids );
		list( $dy, $dx ) = ZJOB_Project_Locate::reach( $job['job_lat'], $radius + 50 );
		$trail = self::rows( "SELECT id, user_id, captured_at, gps_lat, gps_lng, meta_json FROM {$um} WHERE user_id IN (" . implode( ',', array_unique( $who ) ) . ') AND captured_at BETWEEN %s AND %s AND gps_lat BETWEEN %f AND %f AND gps_lng BETWEEN %f AND %f', array(
			gmdate( 'Y-m-d H:i:s', strtotime( min( $times ) . ' UTC' ) - $mins ),
			gmdate( 'Y-m-d H:i:s', strtotime( max( $times ) . ' UTC' ) + $mins ),
			$job['job_lat'] - $dy,
			$job['job_lat'] + $dy,
			$job['job_lng'] - $dx,
			$job['job_lng'] + $dx,
		) );
		$stood = array(); // person => { when, where, photo, lat, lng }
		foreach ( (array) $trail as $t ) {
			$v = $where( $t['gps_lat'], $t['gps_lng'], self::accuracy( $t['meta_json'] ), (string) $t['captured_at'] );
			if ( '' !== $v ) {
				$stood[ (int) $t['user_id'] ][] = array( strtotime( (string) $t['captured_at'] . ' UTC' ), $v, (int) $t['id'], (float) $t['gps_lat'], (float) $t['gps_lng'] );
			}
		}
		$say = array();
		foreach ( $ids as $mid ) {
			$t0     = strtotime( (string) $when[ $mid ][0] . ' UTC' );
			$lat    = (float) $when[ $mid ][1];
			$lng    = (float) $when[ $mid ][2];
			$before = null;
			$after  = null;
			foreach ( $stood[ $who[ $mid ] ?? 0 ] ?? array() as $p ) {
				if ( $p[2] === $mid || abs( $p[0] - $t0 ) > $mins ) {
					continue;
				}
				if ( $p[0] <= $t0 && ( null === $before || $p[0] > $before[0] ) ) {
					$before = $p;
				} elseif ( $p[0] > $t0 && ( null === $after || $p[0] < $after[0] ) ) {
					$after = $p;
				}
			}
			$sides = array_values( array_filter( array( $before, $after ) ) );
			if ( in_array( 'there', array_column( $sides, 1 ), true ) ) {
				$here  = ZJOB_Project_Locate::dist_m( $lat, $lng, $job['job_lat'], $job['job_lng'] );
				$clear = true;
				foreach ( $due as $o ) {
					$clear = $clear && $here + self::lim( 'same_house_m' ) < ZJOB_Project_Locate::dist_m( $lat, $lng, $o['job_lat'], $o['job_lng'] );
				}
				if ( ! $clear ) {
					$say[ $mid ] = 'there';
				}
				continue;
			}
			$loc = ZJOB_Parcels::locate( $lat, $lng, null, $lots );
			if ( $loc['in'] && ! array_intersect( $loc['in'], $mine ) && $loc['edge'] >= ZJOB_Parcels::EDGE_MIN_M ) {
				continue; // well inside a lot that is not this one's
			}
			$hugs = false;
			foreach ( $mine as $lot ) {
				$hugs = $hugs || ZJOB_Parcels::distance_to( $lat, $lng, $lots[ $lot ] ) < ZJOB_Parcels::EDGE_MIN_M;
			}
			if ( $hugs && ( 2 === count( $sides ) || ( $sides && ZJOB_Project_Locate::dist_m( $lat, $lng, $sides[0][3], $sides[0][4] ) <= self::lim( 'trail_near_m' ) ) ) ) {
				$say[ $mid ] = 'here';
			}
		}
		return $say;
	}

	/* ── Addresses ───────────────────────────────────────────────────────────────────────────────────────── */

	/** Are these two jobs at one house? By street, building and unit when both say; else only at one very point. */
	public static function same_house( array $a, array $b ): bool {
		$ka = self::house_key( (string) ( $a['customer_address'] ?? '' ) );
		$kb = self::house_key( (string) ( $b['customer_address'] ?? '' ) );
		$d  = null !== ( $a['job_lat'] ?? null ) && null !== ( $b['job_lat'] ?? null ) ? ZJOB_Project_Locate::dist_m( $a['job_lat'], $a['job_lng'], $b['job_lat'], $b['job_lng'] ) : null;
		if ( '' !== $ka && '' !== $kb ) {
			return $ka === $kb && ( null === $d || $d <= self::lim( 'same_house_m' ) );
		}
		return null !== $d && $d <= self::lim( 'same_point_m' );
	}

	/**
	 * One household's key: its number and street written one way, then its building and unit ("12 oak st bldg 2 unit b").
	 * '' when the address begins with no house number. PURE.
	 */
	public static function house_key( string $address ): string {
		$street = '';
		$bldg   = array();
		$unit   = array();
		foreach ( (array) preg_split( '/[,\r\n]+/', strtolower( $address ) ) as $piece ) {
			$piece = ' ' . trim( (string) preg_replace( '/\s+/', ' ', (string) $piece ) ) . ' ';
			$piece = (string) preg_replace_callback( self::UNIT_RE, static function ( $m ) use ( &$bldg, &$unit ) {
				$n = $m[2] . ( $m[3] ?? '' );
				if ( 'bldg' === $m[1] || 'building' === $m[1] ) {
					$bldg[] = $n;
				} else {
					$unit[] = $n;
				}
				return ' ';
			}, $piece );
			if ( '' === $street ) {
				$street = self::street_of( $piece, $unit );
			}
		}
		return '' === $street ? '' : $street . ( $bldg ? ' bldg ' . implode( ' ', $bldg ) : '' ) . ( $unit ? ' unit ' . implode( ' ', $unit ) : '' );
	}

	/** The number and street in one piece of an address, street words written one way; what follows may be a unit. PURE. */
	private static function street_of( string $piece, array &$unit ): string {
		$p     = (string) preg_replace( '/\s+(?:(?!(?:st|dr|rd|ln|ct|pl|sq|pt)\s)[a-z]{2}\s+)?\d{5}(?:-\d{4})?\s*$/u', '', ' ' . trim( $piece ) );
		$words = array_values( array_filter( (array) preg_split( '/\s+/', trim( (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $p ) ) ), 'strlen' ) );
		if ( count( $words ) < 2 || ! preg_match( '/^\d/u', (string) $words[0] ) ) {
			return '';
		}
		$map  = ZJOB_Repair_Log::SUFFIX;
		$ends = array_merge( array_keys( $map ), array_values( $map ) );
		$dirs = array( 'n', 's', 'e', 'w', 'north', 'south', 'east', 'west' );
		$n    = count( $words );
		$last = 0;
		for ( $i = 2; $i < $n; $i++ ) {
			if ( in_array( $words[ $i ], $ends, true ) && ! in_array( $words[ $i ], $dirs, true ) ) {
				$last = $i;
			}
		}
		$cut = $last > 0 ? $last + 1 : $n;
		if ( $last > 0 && $cut < $n ) {
			$next = (string) $words[ $cut ];
			if ( ( in_array( $next, $dirs, true ) && ( 1 === strlen( $next ) || $cut + 1 === $n ) )
				|| ( in_array( $words[ $last ], array( 'hwy', 'highway', 'rd', 'road', 'rte', 'route' ), true ) && preg_match( '/^\d+$/', $next ) ) ) {
				$cut++; // "Oak St N", "Highway 12"
			} elseif ( preg_match( '/^(?:\d{1,4}[a-z]?|[a-z])$/', $next ) || in_array( $next, self::DWELLING, true ) ) {
				$unit[] = $next;
			}
		}
		return implode( ' ', array_map( static function ( $w ) use ( $map ) {
			return $map[ $w ] ?? $w;
		}, array_slice( $words, 0, $cut ) ) );
	}

	/* ── Visits ──────────────────────────────────────────────────────────────────────────────────────────── */

	private static function is_time( string $t ): bool {
		return '' !== $t && 0 !== strpos( $t, '0000' );
	}

	private static function has_end( array $job ): bool {
		return self::is_time( (string) ( $job['scheduled_end_utc'] ?? '' ) );
	}

	/**
	 * A job's visit as the clock on the wall there read, widened by $slack minutes each way: { from, to }, or null when
	 * it is not booked. A photo keeps the time its phone showed, so the two compare. No end time: two hours.
	 */
	public static function window( array $job, ?int $slack = null ): ?array {
		$start = (string) ( $job['scheduled_start_utc'] ?? '' );
		if ( ! self::is_time( $start ) ) {
			return null;
		}
		$slack = max( 0, null === $slack ? (int) self::lim( 'slack_min' ) : $slack );
		try {
			$tz  = (string) ( $job['scheduled_tz'] ?? '' );
			$tz  = '' !== $tz ? new DateTimeZone( $tz ) : ( function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) );
			$utc = new DateTimeZone( 'UTC' );
			$s   = new DateTimeImmutable( $start, $utc );
			$e   = self::has_end( $job ) ? new DateTimeImmutable( (string) $job['scheduled_end_utc'], $utc ) : $s->modify( '+2 hours' );
			return array(
				'from' => $s->modify( '-' . $slack . ' minutes' )->setTimezone( $tz )->format( 'Y-m-d H:i:s' ),
				'to'   => $e->modify( '+' . $slack . ' minutes' )->setTimezone( $tz )->format( 'Y-m-d H:i:s' ),
			);
		} catch ( \Throwable $ex ) {
			return null;
		}
	}
}
