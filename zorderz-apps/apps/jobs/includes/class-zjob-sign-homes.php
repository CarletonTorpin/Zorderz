<?php
/**
 * ZJOB_Sign_Homes — homes where finished work could carry a yard sign, and how much finished work stands near a corner.
 * The app that places yard signs asks; this app answers, because it owns the Projects.
 *
 *   jobs.sign_homes          a read verb on the platform's registry: the homes near some points where work was finished
 *                            lately, only on Projects the asker may open
 *   zjob_sign_home_counts    a filter for server code: how many homes with finished work stand near each of some points
 *   zjob_sign_home_answer    a filter for server code: what the homeowner said, kept on the Project
 *
 * FINISHED is the rule the salesperson's home tile counts by (ZJOB_Installed_Counts): every job on the Project is
 * finished, and the last one finished inside the window, on the business's calendar; or somebody marked it finished on a day of
 * the window, and then that day decides. Never a test Project, nor one closed out for another reason.
 *
 * WHERE THE HOUSE IS: a point of the platform's address cache whose match agrees with the address as written
 * (ZJOB_Project_Locate::agreed_points()): the Project's address first, then those of its jobs, the newest first. A house
 * with no such point is left out. Where nothing can check a point there is no answer at all.
 *
 * WHAT IS SAID
 *   homes    the Project's id, a key for its home, the point, the day the work finished, and the street with no house
 *            number, out of the geocoder's own words and never the address as somebody typed it, which can carry a name.
 *            Never a customer's name, a phone number, a house number or an amount.
 *   counts   numbers, of all homes, whoever may open them. Each is counted from the middle of its CELL_M square, so that no
 *            number of questions places a house more closely than that. They are for corners a search found, never for
 *            points somebody chose: no verb, route or request reaches them.
 *   nobody   on the shared device or in Privacy View gets an answer. A read that failed is an error, never "none"; so is more
 *            finished work than can be read whole, because that answer could miss a house.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Sign_Homes {

	const VERB   = 'jobs.sign_homes';
	const COUNTS = 'zjob_sign_home_counts';
	const ANSWER = 'zjob_sign_home_answer';

	/** Option: { days, near_days, near_m }, as an Identity Pack sets them (rules.yml marketing.sign_homes). */
	const OPTION = 'zjob_sign_homes';

	/** Until a business sets its own: homes finished in the last `days`; work near a corner, the last `near_days` within `near_m` metres. */
	const RULES = array( 'days' => 180, 'near_days' => 90, 'near_m' => 400 );

	/** The smallest and the largest each may be. */
	const LIMITS = array( 'days' => array( 1, 730 ), 'near_days' => array( 1, 730 ), 'near_m' => array( 200, 2000 ) );

	const CELL_M     = 400.0; // the square a counted home is placed in, in metres; not for a business to make smaller
	const MAX_PINS   = 24;    // points in one question for homes
	const MAX_M      = 400;   // the widest circle around each of them, in metres
	const MAX_POINTS = 60;    // points in one question for counts
	const MAX_ROWS   = 3000;  // Projects read for one answer
	const MAX_JOBS   = 24000; // and jobs
	const MAX_OUT    = 60;    // homes in one answer, the newest first
	const MAX_ASKS   = 300;   // questions per person per day, homes and counts together: a brake on a page that runs away

	/** What a home needs of each job, beside what the Project rule reads. */
	const JOB_COLUMNS = array( 'worker_done_at', 'closed_at', 'updated_at', 'customer_name', 'crm_contact_id' );

	/** Injected in tests: "now" as a unix time. */
	public static $now = null;

	public static function init(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
		add_filter( self::COUNTS, array( __CLASS__, 'counts_filter' ), 10, 2 );
		add_filter( self::ANSWER, array( __CLASS__, 'answer' ), 10, 2 );
	}

	public static function register( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'callable'   => array( __CLASS__, 'from_capability' ),
			'descriptor' => array(
				'verb'          => self::VERB,
				'source'        => 'jobs',
				'app'           => 'jobs',
				'min_tier'      => 'viewer',
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'confirm'       => false,
				'needs_app'     => false, // whoever places yard signs asks; the Project rule shapes the answer
				'summary'       => __( 'Homes near given map points where work was finished lately, for a yard sign: the street only, and only Projects the asker may open, the newest first.', 'zorderz' ),
			),
		);
		return $caps;
	}

	/** The business's numbers, each inside its limits. @return array{days:int,near_days:int,near_m:int} */
	public static function rules(): array {
		$set = get_option( self::OPTION, array() );
		$set = apply_filters( 'zjob_sign_home_rules', ( is_array( $set ) ? $set : array() ) + self::RULES );
		$out = array();
		foreach ( self::RULES as $k => $usual ) {
			$n         = is_array( $set ) && is_numeric( $set[ $k ] ?? null ) ? (int) $set[ $k ] : $usual;
			$out[ $k ] = max( self::LIMITS[ $k ][0], min( self::LIMITS[ $k ][1], $n ) );
		}
		return $out;
	}

	/* ── the homes ───────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * jobs.sign_homes { mode: 'homes', points: [ [ lat, lng ] or { lat, lng }, … ], m } to { success, mode, homes, count,
	 * cut, m, days, verb }. A home is { key: 'p:<project id>', project_id, home: 'h:<key>' or 'p:<project id>', lat, lng,
	 * street, finished: 'Y-m-d' }. `cut` says there were more than one answer holds. Who asks (user_id, is_kiosk) is
	 * stamped by the registry, never taken from the caller.
	 */
	public static function from_capability( array $args ): array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || self::shut_out( $uid ) ) {
			return array( 'denied' => true ) + self::failed( __( 'Not on the shared device or in Privacy View.', 'zorderz' ) );
		}
		if ( 'homes' !== ( $args['mode'] ?? '' ) ) {
			return self::failed( __( 'Ask for the homes, with points.', 'zorderz' ) ); // never the counts
		}
		$pts = self::points( $args['points'] ?? null, self::MAX_PINS );
		if ( ! is_array( $pts ) ) {
			return self::failed( $pts );
		}
		$m = self::num( $args['m'] ?? null );
		if ( null === $m || $m < 1 || $m > self::MAX_M ) {
			/* translators: %d: metres */
			return self::failed( sprintf( __( 'How far from the points: 1 to %d m.', 'zorderz' ), self::MAX_M ) );
		}
		if ( ! self::spend( $uid ) ) {
			return self::failed( __( 'That is as many homes as can be looked up in a day. Try again tomorrow.', 'zorderz' ) );
		}
		try {
			return self::homes( $pts, $m, $uid );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs ' . self::VERB . ': the Projects could not be read (' . get_class( $e ) . ').' );
			return self::failed( __( 'The Projects could not be read just now.', 'zorderz' ) );
		}
	}

	private static function homes( array $pts, float $m, int $uid ): array {
		$days = self::rules()['days'];
		$done = self::finished( $days );
		if ( null === $done ) {
			return self::failed( __( 'There is more finished work than one answer can hold.', 'zorderz' ) );
		}
		$near = array_filter( $done, static function ( $h ) use ( $pts, $m ) {
			foreach ( $pts as $p ) {
				if ( ZJOB_Project_Locate::dist_m( $p[0], $p[1], $h['lat'], $h['lng'] ) <= $m ) {
					return true;
				}
			}
			return false;
		} );
		usort( $near, static function ( $a, $b ) { // ids are text, in the order they were made
			$day = strcmp( $b['on'], $a['on'] );
			return 0 !== $day ? $day : strcmp( $b['project']['id'], $a['project']['id'] );
		} );
		$homes = array();
		$cut   = false;
		foreach ( $near as $h ) {
			$pid = $h['project']['id'];
			if ( isset( $homes[ $h['home'] ] ) || self::marked_test( $pid ) || ! Zjob_Project_Visibility::may_view_project( $uid, $h['project'] ) ) {
				continue; // a home with several Projects is offered once, by its newest this person may open
			}
			if ( count( $homes ) >= self::MAX_OUT ) {
				$cut = true;
				break;
			}
			$homes[ $h['home'] ] = array(
				'key'        => 'p:' . $pid,
				'project_id' => $pid,
				'home'       => $h['home'],
				'lat'        => round( $h['lat'], 6 ),
				'lng'        => round( $h['lng'], 6 ),
				'street'     => self::street_words( $h['words'] ),
				'finished'   => $h['on'],
			);
		}
		return array( 'success' => true, 'mode' => 'homes', 'homes' => array_values( $homes ), 'count' => count( $homes ), 'cut' => $cut, 'm' => (int) round( $m ), 'days' => $days, 'verb' => self::VERB );
	}

	private static function failed( string $why ): array {
		return array( 'success' => false, 'error' => $why, 'verb' => self::VERB );
	}

	/* ── the counts ──────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * zjob_sign_home_counts( null, { points: [ … ] } ) to { success, counts: int[] in the same order, radius_m, days }, for
	 * the signed-in person. Server code only: see the top of this file.
	 */
	public static function counts_filter( $res, $args = array() ) {
		if ( null !== $res ) {
			return $res; // somebody answered already
		}
		$no  = static function ( string $why ): array {
			return array( 'success' => false, 'error' => $why );
		};
		$uid = (int) get_current_user_id();
		if ( self::shut_out( $uid ) ) {
			return array( 'denied' => true ) + $no( __( 'Not on the shared device or in Privacy View.', 'zorderz' ) );
		}
		$raw = is_array( $args ) ? ( $args['points'] ?? array() ) : array();
		$pts = array() === $raw ? array() : self::points( $raw, self::MAX_POINTS );
		if ( ! is_array( $pts ) ) {
			return $no( $pts );
		}
		$rules = self::rules();
		$out   = array( 'success' => true, 'counts' => array(), 'radius_m' => $rules['near_m'], 'days' => $rules['near_days'] );
		if ( ! $pts ) {
			return $out;
		}
		if ( ! self::spend( $uid ) ) {
			return $no( __( 'That is as many homes as can be looked up in a day. Try again tomorrow.', 'zorderz' ) );
		}
		try {
			$done = self::finished( $rules['near_days'] );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs ' . self::COUNTS . ': the Projects could not be read (' . get_class( $e ) . ').' );
			return $no( __( 'The Projects could not be read just now.', 'zorderz' ) );
		}
		if ( null === $done ) {
			return $no( __( 'There is more finished work than one answer can hold.', 'zorderz' ) );
		}
		$near = array_fill( 0, count( $pts ), array() );
		foreach ( $done as $h ) {
			list( $lat, $lng ) = self::cell_of( $h['lat'], $h['lng'] );
			foreach ( $pts as $i => $p ) {
				if ( ZJOB_Project_Locate::dist_m( $p[0], $p[1], $lat, $lng ) <= $rules['near_m'] ) {
					$near[ $i ][ $h['home'] ] = true; // a home once, however many of its Projects finished
				}
			}
		}
		$out['counts'] = array_map( 'count', $near );
		return $out;
	}

	/** The middle of the square a point is in: one fixed grid for everybody, CELL_M by CELL_M. PURE. */
	public static function cell_of( float $lat, float $lng ): array {
		$dy = rad2deg( self::CELL_M / 6371000.0 );
		$y  = ( floor( $lat / $dy ) + 0.5 ) * $dy;
		$dx = $dy / max( 0.2, cos( deg2rad( $y ) ) );
		return array( $y, ( floor( $lng / $dx ) + 0.5 ) * $dx );
	}

	/* ── finished work, and where it stands ──────────────────────────────────────────────────────────────── */

	/**
	 * The Projects finished in the last $days days whose house can be placed: { project (its facts, as Zjob_Project::brief()
	 * gives them), on: 'Y-m-d', home, lat, lng, words (the geocoder's own, else '') }[]. Null when there are more than one
	 * answer can hold. Throws when they could not be read.
	 */
	public static function finished( int $days ): ?array {
		global $wpdb;
		$tz   = ZJOB_My_Counts::tz();
		$from = ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( $tz )->modify( '-' . $days . ' days' )->setTime( 0, 0 )
			->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		// Every job finished or changed since then; which Projects are finished is decided below, on all their jobs.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; every value is a placeholder.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZJOB_DB::table() . " WHERE status = 'done' AND ( worker_done_at >= %s OR closed_at >= %s OR updated_at >= %s ) LIMIT %d", $from, $from, $from, self::MAX_JOBS + 1 ) );
		if ( ! is_array( $ids ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'jobs' );
		}
		$of = count( $ids ) > self::MAX_JOBS ? null : self::read( Zjob_Project::of_jobs( $ids ) );
		if ( null === $of ) {
			return null;
		}
		$today = ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( $tz );
		$since = $today->modify( '-' . $days . ' days' )->format( 'Y-m-d' );
		$hand  = self::read( ZJOB_Project_Marks::finished_between( $since, $today->format( 'Y-m-d' ), self::MAX_ROWS + 1 ) );
		$pids  = array_values( array_unique( array_merge( array_filter( array_map( 'strval', $of ), 'strlen' ), $hand ) ) );
		if ( count( $pids ) > self::MAX_ROWS ) {
			return null;
		}
		$cleared = array_map( 'intval', (array) ZJOB_Handoff::cleared_ids() );
		$done    = array();
		foreach ( array_chunk( $pids, 200 ) as $part ) {
			$index = ZJOB_Project_Locate::ready() ? self::read( ZJOB_Project_Locate::rows( $part ) ) : array();
			$marks = self::read( ZJOB_Project_Marks::rows( $part ) );
			foreach ( self::read( Zjob_Project::brief( $part, self::JOB_COLUMNS ) ) as $pid => $p ) {
				$mark = $marks[ $pid ] ?? ZJOB_Project_Marks::NONE;
				$at   = $p && '' === $mark['installed_on'] ? ZJOB_Installed_Counts::finished_at( $p['jobs'], $cleared ) : '';
				$on   = '' !== $mark['installed_on'] ? $mark['installed_on'] : ( '' !== $at && $at >= $from ? ZJOB_My_Counts::local_day( $at, $tz ) : '' );
				if ( ! $p || '' === $on || $on < $since || ZJOB_Project_Marks::is_dropped( $mark ) ) {
					continue; // a mark's own day decides, never its jobs
				}
				$place = self::where( (string) $pid, $p['jobs'], $index[ $pid ] ?? null );
				if ( ! $place['is_test'] ) {
					$done[] = array( 'project' => $p, 'on' => $on ) + $place;
				}
			}
		}
		$at   = $done ? self::read( ZJOB_Project_Locate::agreed_points( array_merge( ...array_column( $done, 'addresses' ) ) ) ) : array();
		$own  = self::geocoders();
		$out  = array();
		foreach ( $done as $h ) {
			foreach ( $h['addresses'] as $a ) {
				if ( isset( $at[ $a ] ) ) {
					$out[] = array(
						'project' => $h['project'],
						'on'      => $h['on'],
						'home'    => '' !== $h['home_key'] ? 'h:' . $h['home_key'] : 'p:' . $h['project']['id'],
						'lat'     => $at[ $a ]['lat'],
						'lng'     => $at[ $a ]['lng'],
						'words'   => in_array( $at[ $a ]['provider'], $own, true ) ? $at[ $a ]['matched'] : '',
					);
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * What is kept of a Project's place, or worked out from its jobs before the index lists it: its home, whether it is a
	 * test, and the addresses to look for, in order.
	 */
	private static function where( string $pid, array $jobs, ?array $row ): array {
		$say = static function ( string $col ) use ( $jobs ): string {
			foreach ( $jobs as $j ) { // the oldest job first, as the Project itself reads them
				if ( '' !== trim( (string) ( $j[ $col ] ?? '' ) ) ) {
					return trim( (string) $j[ $col ] );
				}
			}
			return '';
		};
		if ( $row ) {
			$first = trim( $row['address'] );
			$home  = $row['home_key'];
			$test  = $row['is_test'];
		} else {
			$first = $say( 'customer_address' );
			$first = '' !== $first ? $first : trim( Zjob_Project::customer_facts( $pid )['address'] );
			$home  = ZJOB_Project_Homes::home_key( ZJOB_Project_Homes::client_of( $pid, $jobs ), $first );
			$test  = ZJOB_Project_Locate::is_test( $pid, $say( 'customer_name' ) );
		}
		$all = array( $first );
		foreach ( array_reverse( $jobs ) as $j ) {
			$all[] = trim( (string) ( $j['customer_address'] ?? '' ) );
		}
		return array( 'home_key' => $home, 'is_test' => $test, 'addresses' => array_values( array_unique( array_filter( $all, 'strlen' ) ) ) );
	}

	/** Marked as a test since the index last looked? */
	private static function marked_test( string $pid ): bool {
		return class_exists( 'Zjob_Project_PV_Test' ) && ZJOB_Project_Locate::is_test( $pid, '' );
	}

	/** An answer that could be read, or an end to it. */
	private static function read( ?array $rows ): array {
		if ( null === $rows ) {
			throw new RuntimeException( 'unread' );
		}
		return $rows;
	}

	/* ── the street ──────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The geocoders whose words are a map's own. The site's own geocoder is one; a resolver plugged in beside it may hand an
	 * address back as it was typed, name and all, so its words are not shown until the business names it here.
	 *
	 * @return string[] names as the address cache keeps them
	 */
	private static function geocoders(): array {
		$own  = substr( (string) apply_filters( 'zdz_media_geocode_provider_label', 'networked' ), 0, 48 );
		$list = apply_filters( 'zjob_sign_home_geocoders', array( '' !== $own ? $own : 'networked' ) );
		return array_map( 'strval', is_array( $list ) ? $list : array() );
	}

	/**
	 * The street out of a geocoder's words, with no house number: "Example Ave", "4th St", "US Highway 20". '' when it
	 * cannot be told: words in one piece with no comma (the town runs into the street), no house number to take off, more
	 * than six words, or a postcode at the end. What follows a dash, a bracket, "c/o", ";" or ":" is dropped, and so is a
	 * unit. Words all in capitals are put in title case; any others are left as they came. PURE apart from the country's
	 * custom of where the number stands.
	 */
	public static function street_words( string $words ): string {
		$parts = array_values( array_filter( array_map( 'trim', (array) preg_split( '/[,\n]/', $words ) ), 'strlen' ) );
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$n     = (int) array_key_first( preg_grep( '/\d/', $parts ) ); // a building's name may stand before the number
		$line  = (string) ( $parts[ $n ] ?? '' );
		$house = '\d+\p{L}?(?:[-\/][0-9\p{L}]+)?';
		if ( preg_match( '/\A' . $house . '\z/u', $line ) ) {
			$line = (string) ( $parts[ $n + 1 ] ?? '' ); // "12, Example Street, …"
		} elseif ( preg_match( '/\A' . $house . '\s+(.+)\z/u', $line, $m ) ) {
			$line = $m[1];
		} elseif ( class_exists( 'ZDZ_Maps' ) && ZDZ_Maps::number_last() && preg_match( '/\A(.+?)\s+' . $house . '\z/u', $line, $m ) ) {
			$line = $m[1];
		} else {
			return '';
		}
		$line = (string) preg_split( '/\s+-+\s+|\s*\(|\s+(?:c\/o|attn:?|care\s+of)(?:\s|$)|[;:]|(?<=\p{L})\//iu', $line )[0];
		$line = (string) preg_replace( '/\s+(?:apt|apartment|unit|ste|suite|spc|space|lot|bldg|building|#)\s*\.?\s*[\w-]*\s*\z/iu', '', trim( $line ) );
		$w    = array_values( array_filter( (array) preg_split( '/\s+/u', $line ), static function ( $t ) {
			return '' !== $t && '#' !== $t && ! preg_match( '/\A\d+\/\d+\z/', $t ); // a house number's "1/2"
		} ) );
		if ( ! $w || count( $w ) > 6 || preg_match( '/\A\d{5,}\z/', (string) end( $w ) ) ) {
			return '';
		}
		$st = implode( ' ', $w );
		if ( ! preg_match( '/\p{Ll}/u', $st ) ) {
			$st = function_exists( 'mb_convert_case' ) ? mb_convert_case( mb_strtolower( $st, 'UTF-8' ), MB_CASE_TITLE, 'UTF-8' ) : ucwords( strtolower( $st ) );
			$st = (string) preg_replace_callback( '/\b\d+(?:St|Nd|Rd|Th)\b|\b(?:Ne|Nw|Se|Sw|Us)\b|\b(?:Mc|O\')\p{Ll}/u', static function ( $m ) {
				$t = $m[0];
				return ctype_digit( $t[0] ) ? strtolower( $t ) : ( 2 === strlen( $t ) ? strtoupper( $t ) : substr( $t, 0, 2 ) . ucfirst( substr( $t, 2 ) ) );
			}, $st );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $st, 0, 80, 'UTF-8' ) : substr( $st, 0, 80 );
	}

	/* ── what the homeowner said ─────────────────────────────────────────────────────────────────────────── */

	/**
	 * zjob_sign_home_answer( null, { project_id, answer: 'yes'|'no'|'check', user_id, asked: bool, was: ''|'yes' } ) to
	 * { ok: true, note_id, notified } or { ok: false, code, message } (bad, not_here, gone, not_yours, not_saved).
	 *
	 * A yes or a no is kept as a note on the Project's newest job, in fixed words, and the people on the Project are told.
	 * "Asked by" when `asked` (the person who will place the sign asked), else "Recorded by". `was` 'yes' on a no: the
	 * homeowner took a yes back. 'check' keeps nothing and says only whether that person could answer for this home. Server
	 * code only: no verb, route or request reaches it.
	 */
	public static function answer( $res, $args = array() ) {
		if ( null !== $res ) {
			return $res;
		}
		$args = is_array( $args ) ? $args : array();
		$uid  = is_numeric( $args['user_id'] ?? null ) ? (int) $args['user_id'] : 0;
		$pid  = is_string( $args['project_id'] ?? null ) ? $args['project_id'] : '';
		$said = $args['answer'] ?? '';
		$no   = static function ( string $code, string $message ): array {
			return array( 'ok' => false, 'code' => $code, 'message' => $message );
		};
		if ( $uid <= 0 || ! ZJOB_Project_Locate::is_id( $pid ) || ! in_array( $said, array( 'yes', 'no', 'check' ), true ) ) {
			return $no( 'bad', __( 'Which home, and what did they say?', 'zorderz' ) );
		}
		if ( self::shut_out( $uid ) ) {
			return $no( 'not_here', __( 'Not on the shared device or in Privacy View.', 'zorderz' ) );
		}
		$facts = Zjob_Project::brief( array( $pid ) );
		if ( null === $facts ) {
			return $no( 'not_saved', __( 'That could not be saved. Try again.', 'zorderz' ) );
		}
		$p = $facts[ $pid ] ?? null;
		if ( ! $p ) {
			return $no( 'gone', __( 'That Project is not there any more.', 'zorderz' ) );
		}
		if ( ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			return $no( 'not_yours', __( 'Only someone who may open that Project can record the homeowner\'s answer.', 'zorderz' ) );
		}
		if ( 'check' === $said ) {
			return array( 'ok' => true, 'note_id' => 0 );
		}
		$jobs = array_map( 'intval', array_column( $p['jobs'], 'id' ) );
		$line = self::words( $said, 'yes' === ( $args['was'] ?? '' ), ! empty( $args['asked'] ), $uid );
		$note = $jobs ? ZJOB_Notes::add( max( $jobs ), $uid, $line ) : 0;
		if ( $note <= 0 ) {
			return $no( 'not_saved', __( 'That could not be saved. Try again.', 'zorderz' ) );
		}
		$told = 0;
		$who  = array( 'customer_name' => Zjob_Project::customer_facts( $pid )['name'] ) + $p;
		foreach ( $p['participants'] as $to ) {
			$told += (int) $to !== $uid && ZJOB_Notify::project_note( $who, $uid, (int) $to, $line ) ? 1 : 0;
		}
		return array( 'ok' => true, 'note_id' => $note, 'notified' => $told );
	}

	/** The line that is kept: what the homeowner said, who has it from them, and the day. */
	private static function words( string $said, bool $was_yes, bool $asked, int $uid ): string {
		$u    = get_userdata( $uid );
		$name = $u ? trim( (string) $u->display_name ) : '';
		$name = '' !== $name ? $name : __( 'someone', 'zorderz' );
		$day  = ZJOB_Visits::day_words( ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( ZJOB_My_Counts::tz() )->format( 'Y-m-d' ) );
		if ( 'yes' === $said ) {
			$line = __( 'Yard sign at this home: the homeowner said yes.', 'zorderz' );
		} else {
			$line = $was_yes ? __( 'Yard sign at this home: the homeowner changed their mind and said no.', 'zorderz' ) : __( 'Yard sign at this home: the homeowner said no.', 'zorderz' );
		}
		$line .= ' ' . ( $asked
			/* translators: 1: a person's name, 2: a day, "Fri Nov 27" */
			? sprintf( __( 'Asked by %1$s, %2$s.', 'zorderz' ), $name, $day )
			/* translators: 1: a person's name, 2: a day, "Fri Nov 27" */
			: sprintf( __( 'Recorded by %1$s, %2$s.', 'zorderz' ), $name, $day ) );
		return 'yes' === $said ? $line : $line . ' ' . __( 'This home will not be offered for a yard sign again.', 'zorderz' );
	}

	/* ── small parts ─────────────────────────────────────────────────────────────────────────────────────── */

	/** Nobody signed in, the shared device, or an account in Privacy View (a check that fails counts as one). */
	private static function shut_out( int $uid ): bool {
		return $uid <= 0 || ! ZJOB_My_Next::is_person( $uid ) || ZJOB_Marketing::privacy_view( $uid );
	}

	/** One question of the day for this person; false when they have had enough for today. */
	private static function spend( int $uid ): bool {
		$key  = 'zjob_sign_homes_' . $uid . '_' . gmdate( 'Ymd', self::now() );
		$used = (int) get_transient( $key );
		if ( $used >= self::MAX_ASKS ) {
			return false;
		}
		set_transient( $key, $used + 1, DAY_IN_SECONDS );
		return true;
	}

	/** Points from a caller as [ [ lat, lng ], … ], or a sentence saying what is wrong with them: never half of them. */
	private static function points( $raw, int $max ) {
		if ( ! is_array( $raw ) || ! $raw ) {
			return __( 'Points (lat, lng) are needed.', 'zorderz' );
		}
		if ( count( $raw ) > $max ) {
			/* translators: %d: a number of points */
			return sprintf( __( 'At most %d points.', 'zorderz' ), $max );
		}
		$out = array();
		foreach ( $raw as $p ) {
			$lat = is_array( $p ) ? self::num( $p['lat'] ?? ( $p[0] ?? null ) ) : null;
			$lng = is_array( $p ) ? self::num( $p['lng'] ?? ( $p[1] ?? null ) ) : null;
			if ( null === $lat || null === $lng || abs( $lat ) > 90 || abs( $lng ) > 180 ) {
				return __( 'Each point needs a lat and a lng.', 'zorderz' );
			}
			$out[] = array( $lat, $lng );
		}
		return $out;
	}

	/** A number from a caller, or null. */
	private static function num( $v ): ?float {
		return ( is_int( $v ) || is_float( $v ) || is_string( $v ) ) && is_numeric( $v ) && is_finite( (float) $v ) ? (float) $v : null;
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}
}
