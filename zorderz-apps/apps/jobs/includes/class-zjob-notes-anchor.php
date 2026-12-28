<?php
/**
 * ZJOB_Notes_Anchor — what Notes asks Jobs: which Project a note or a reminder is about.
 *
 * Notes owns the notes; Jobs owns the Projects. Each question is a filter, and no answer is null (another plug-in may
 * have answered first, so an answer already given is left alone):
 *
 *   zdz_notes_project                 one Project as a note names it, for someone who may open it
 *   zdz_notes_project_candidates      the Projects this person may be standing at: from the note's own point, else from
 *                                     their own photos of the last RECENT_S seconds
 *   zdz_notes_find_projects           the Projects a few typed words name (a name, a street, a code), a number says, or a
 *                                     whole sentence speaks of; or their own
 *   zdz_notes_at_project              did their own photos of today put them at this Project?
 *   zdz_notes_on_job_ids              every Project this person is on
 *   zdz_notes_clean_for_project       a note's words without amounts, its access codes in the vault
 *   zdz_notes_project_words_to_code   the names and streets to replace for someone who may not read them
 *
 * A Project id is text. A name is never part of an answer, only the street and the town, and only of a Project the
 * person may open. "Sure" means one house and one Project, and nothing else near enough to be meant instead; when in
 * doubt the person is asked. Where the phone is comes from the note itself or from the person's own photos, never from
 * anything else a page sends, and each person's questions are counted by the day.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Notes_Anchor {

	const RECENT_S    = 7200;  // own photos this recent say where a person may be
	const SURE_S      = 1800;  // ... and this recent, where they are
	const PHOTOS      = 6;     // photos looked at for a guess
	const DAY_PHOTOS  = 48;    // photos of today looked at
	const SURE_NOTE_M = 60.0;  // a note written this close to one house is about it
	const TIE_M       = 10.0;  // two houses this alike in distance are not told apart
	const MAX_OFFERED = 3;
	const MAX_ON_JOB  = 3000;
	const MAX_ASKS    = 100;   // "where am I?" per person per day
	const MAX_FINDS   = 200;   // searches per person per day
	const FIND_MIN    = 3;     // letters a part of a name needs; with fewer it has to be a whole word ("Wu")
	const FIND_ROWS   = 200;   // Projects one search looks at, the newest first

	/** @var array<string,mixed> this request */
	private static $memo = array();

	public static function init(): void {
		add_filter( 'zdz_notes_project', array( __CLASS__, 'project' ), 10, 3 );
		add_filter( 'zdz_notes_project_candidates', array( __CLASS__, 'candidates' ), 10, 3 );
		add_filter( 'zdz_notes_find_projects', array( __CLASS__, 'find_projects' ), 10, 4 );
		add_filter( 'zdz_notes_at_project', array( __CLASS__, 'at_project' ), 10, 3 );
		add_filter( 'zdz_notes_on_job_ids', array( __CLASS__, 'on_job_ids' ), 10, 2 );
		add_filter( 'zdz_notes_clean_for_project', array( __CLASS__, 'clean' ), 10, 3 );
		add_filter( 'zdz_notes_project_words_to_code', array( __CLASS__, 'words_to_code' ), 10, 3 );
	}

	public static function flush_memo(): void {
		self::$memo = array();
	}

	/* ── One Project ─────────────────────────────────────────────────────────────────────────────────────── */

	/** Does this person use Projects at all (the app is theirs; never the shared device)? */
	public static function uses_projects( int $uid ): bool {
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) ) {
			return false;
		}
		return ! class_exists( 'ZDZ_Plugin_API' ) || ! class_exists( 'ZJOB_Projects_App' ) || ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID );
	}

	/** A Project and its jobs, for someone who may open it: [ project, jobs ], else null. */
	public static function open_for( int $uid, string $pid ): ?array {
		if ( ! ZJOB_Project_Locate::is_id( $pid ) || ! self::uses_projects( $uid ) ) {
			return null;
		}
		$k = 'open|' . $uid . '|' . $pid;
		if ( ! array_key_exists( $k, self::$memo ) ) {
			$out = null;
			try {
				$p   = Zjob_Project::get( $pid );
				$out = $p && Zjob_Project_Visibility::may_view_project( $uid, $p ) ? array( $p, Zjob_Project::jobs_for( $pid ) ) : null;
			} catch ( \Throwable $e ) {
				$out = null;
			}
			self::$memo[ $k ] = $out;
		}
		return self::$memo[ $k ];
	}

	/** The street a note names a Project by: "12 Oak St". */
	public static function street( string $address ): string {
		return ZJOB_Installs::street_line( $address );
	}

	private static function city( string $address ): string {
		return class_exists( 'ZJOB_My_Next' ) ? ZJOB_My_Next::city_of( $address ) : '';
	}

	/** Is it called off, or closed out? Nothing new is written about it by a guess. */
	private static function closed( array $p ): bool {
		return 'cancelled' === (string) ( $p['state'] ?? '' ) || '' !== ZJOB_Project_Marks::row( (string) ( $p['id'] ?? '' ) )['closed_reason'];
	}

	private static function is_test( array $p ): bool {
		return ZJOB_Project_Locate::is_test( (string) $p['id'], (string) $p['customer_name'] );
	}

	/** The day its work is booked for ('Y-m-d'), '' when it is not. */
	private static function install_day( string $pid, int $uid ): string {
		try {
			$e = Zjob_Install_Date::for_project( $pid, $uid );
			return Zjob_Install_Date::is_scheduled( $e ) ? (string) ( $e['date'] ?? '' ) : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** Is this person working on it: a job of theirs, a step they are confirmed on, or its visit? */
	private static function on_job( int $uid, string $pid, array $jobs ): bool {
		foreach ( $jobs as $j ) {
			if ( (int) ( $j['assigned_user_id'] ?? 0 ) === $uid && 'cancelled' !== (string) ( $j['status'] ?? '' ) ) {
				return true;
			}
		}
		return in_array( ZJOB_Project_Mine::kind( $uid, $pid ), array( 'seller', 'step', 'visit' ), true );
	}

	/** zdz_notes_project ( null, string $pid, int $uid ). */
	public static function project( $prev, $pid = '', $uid = 0 ) {
		$o = null === $prev ? self::open_for( (int) $uid, (string) $pid ) : null;
		if ( ! $o ) {
			return $prev;
		}
		list( $p, $jobs ) = $o;
		return array(
			'id'          => (string) $p['id'],
			'label'       => self::street( $p['customer_address'] ),
			'city'        => self::city( $p['customer_address'] ),
			'install_day' => self::install_day( (string) $p['id'], (int) $uid ),
			'on_job'      => self::on_job( (int) $uid, (string) $p['id'], $jobs ),
			'test'        => self::is_test( $p ),
			'marked_test' => self::marked_test( (string) $p['id'], (int) $uid ), // marked as one, not only named so
			'code'        => (string) ( $p['human_code'] ?? '' ),
		);
	}

	/**
	 * Is this Project marked as a test? For an account in Privacy View: as a test of its own, which is what lets it write
	 * there; for anybody else, as anybody's.
	 */
	private static function marked_test( string $pid, int $uid ): bool {
		if ( class_exists( 'ZJOB_Project_PV_Test' ) && method_exists( 'ZJOB_Project_PV_Test', 'is_for' ) && class_exists( 'ZDZ_Privacy_View' ) && false !== ZJOB_Project_PV_Test::is_pv( $uid ) ) {
			return ZJOB_Project_PV_Test::is_for( $pid, $uid );
		}
		return ZJOB_Project_Locate::is_test( $pid, '' );
	}

	/* ── Where is this person? ───────────────────────────────────────────────────────────────────────────── */

	private static function wall_now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) );
	}

	/** Their own photos between two moments (wall clock), newest first: { id, lat, lng, acc, at }[]. Null when unread. */
	public static function own_points( int $uid, string $from, string $to, int $limit = self::PHOTOS ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, gps_lat, gps_lng, meta_json, COALESCE( captured_at, created_at ) AS taken FROM {$wpdb->prefix}zdz_user_media WHERE user_id = %d AND media_type = 'photo' AND gps_lat IS NOT NULL AND gps_lng IS NOT NULL AND COALESCE( captured_at, created_at ) >= %s AND COALESCE( captured_at, created_at ) < %s ORDER BY COALESCE( captured_at, created_at ) DESC, id DESC LIMIT %d", $uid, $from, $to, max( 1, $limit ) ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			if ( ZJOB_Project_Locate::is_point( $r['gps_lat'], $r['gps_lng'] ) ) {
				$out[] = array( 'id' => (int) $r['id'], 'lat' => (float) $r['gps_lat'], 'lng' => (float) $r['gps_lng'], 'acc' => ZJOB_Installs::accuracy_of( (string) $r['meta_json'] ), 'at' => (string) $r['taken'] );
			}
		}
		return $out;
	}

	/** Only the points whose stated accuracy says where somebody stood. */
	private static function good( ?array $pts ): array {
		$ok = ZJOB_Installs::usable_acc();
		return array_values( array_filter( (array) $pts, static function ( $p ) use ( $ok ) {
			return null !== $p['acc'] && $p['acc'] <= $ok;
		} ) );
	}

	/** The point a note was written at, when it is a real and usable one. PURE but for the platform's accuracy limit. */
	public static function note_point( $point ): ?array {
		$acc = is_array( $point ) && is_numeric( $point['acc'] ?? null ) ? (float) $point['acc'] : -1.0;
		if ( $acc < 0 || $acc > ZJOB_Installs::usable_acc() || ! ZJOB_Project_Locate::is_point( $point['lat'] ?? null, $point['lng'] ?? null ) ) {
			return null;
		}
		return array( 'id' => 0, 'lat' => (float) $point['lat'], 'lng' => (float) $point['lng'], 'acc' => $acc );
	}

	/** The houses the business works at that this point is at, nearest first: { house, m }[]. Null when unread. */
	private static function houses_at( array $pt ): ?array {
		$k = sprintf( 'houses|%.6F,%.6F', $pt['lat'], $pt['lng'] );
		if ( ! array_key_exists( $k, self::$memo ) ) {
			$houses = ZJOB_Installs::houses_worked_at( array( $pt ) );
			if ( null === $houses ) {
				return null;
			}
			$near = array();
			foreach ( $houses as $h ) {
				$v = ZJOB_Installs::verdict_for( $h, array( $pt ) );
				if ( 'match' === $v['verdict'] ) {
					$near[] = array( 'house' => $h, 'm' => $v['distance_m'] );
				}
			}
			usort( $near, static function ( $a, $b ) {
				return $a['m'] <=> $b['m'];
			} );
			self::$memo[ $k ] = $near;
		}
		return self::$memo[ $k ];
	}

	/** One more question of this kind today? Counted by the person's day. */
	private static function within_limit( int $uid, string $what, int $max ): bool {
		$k = 'zjob_notes_' . $what . '_' . $uid . '_' . self::wall_now()->format( 'Ymd' );
		$n = (int) get_transient( $k );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $k, $n + 1, 86400 );
		return true;
	}

	/** A Project as a note may be offered it, or null: one the person may open, not called off and no test. */
	private static function offer( int $uid, string $pid, string $why ): ?array {
		$o = self::open_for( $uid, $pid );
		if ( ! $o || self::closed( $o[0] ) || self::is_test( $o[0] ) ) {
			return null;
		}
		return array( 'id' => $pid, 'label' => self::street( $o[0]['customer_address'] ), 'city' => self::city( $o[0]['customer_address'] ), 'why' => $why, '_at' => (string) ( $o[0]['state_since'] ?? $o[0]['created_at'] ?? '' ) );
	}

	/** The offers, the one that moved last first, at most MAX_OFFERED; sure only when there is exactly one. */
	private static function finish( array $out, bool $sure ): array {
		usort( $out, static function ( $a, $b ) {
			return array( $b['_at'], $b['id'] ) <=> array( $a['_at'], $a['id'] );
		} );
		$sure = $sure && 1 === count( $out );
		return array_map( static function ( $o ) use ( $sure ) {
			unset( $o['_at'] );
			return $o + array( 'sure' => $sure );
		}, array_slice( $out, 0, self::MAX_OFFERED ) );
	}

	/** zdz_notes_project_candidates ( null, int $uid, ?array $point { lat, lng, acc } ). */
	public static function candidates( $prev, $uid = 0, $point = null ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid = (int) $uid;
		if ( ! self::uses_projects( $uid ) || ! self::within_limit( $uid, 'here', self::MAX_ASKS ) ) {
			return array();
		}
		try {
			$pt = self::note_point( $point );
			if ( $pt ) {
				return self::from_note( $uid, $pt );
			}
			$now = self::wall_now();
			$own = self::good( self::own_points( $uid, $now->modify( '-' . self::RECENT_S . ' seconds' )->format( 'Y-m-d H:i:s' ), $now->modify( '+1 minute' )->format( 'Y-m-d H:i:s' ) ) );
			return $own ? self::from_photo( $uid, $own[0], $own[0]['at'] >= $now->modify( '-' . self::SURE_S . ' seconds' )->format( 'Y-m-d H:i:s' ) ) : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/** The nearest house (or houses, when they cannot be told apart) with a Project this person may open. */
	private static function from_note( int $uid, array $pt ): array {
		$out   = array();
		$tied  = 0;
		$first = null;
		foreach ( (array) self::houses_at( $pt ) as $n ) {
			$here = array();
			foreach ( array_keys( $n['house']['projects'] ) as $pid ) {
				$here[ $pid ] = self::offer( $uid, (string) $pid, 'here' );
			}
			$here = array_filter( $here );
			if ( ! $here ) {
				continue;
			}
			$first = $first ?? $n['m'];
			if ( $n['m'] - $first > self::TIE_M ) {
				break;
			}
			$tied++;
			$out += $here;
		}
		return self::finish( $out, 1 === $tied && $first <= self::SURE_NOTE_M );
	}

	/** The same from the person's last photo; a house there whose Project they may not open leaves it unsure. */
	private static function from_photo( int $uid, array $pt, bool $fresh ): array {
		$near = (array) self::houses_at( $pt );
		$out  = array();
		$sure = $fresh;
		foreach ( $near as $n ) {
			if ( $n['m'] - $near[0]['m'] > self::TIE_M ) {
				break;
			}
			$here = 0;
			foreach ( array_keys( $n['house']['projects'] ) as $pid ) {
				$c = self::offer( $uid, (string) $pid, 'photos' );
				if ( $c ) {
					$out[ $pid ] = $c;
					$here++;
				} elseif ( ! self::open_for( $uid, (string) $pid ) ) {
					$p    = Zjob_Project::get( (string) $pid );
					$sure = $sure && ( ! $p || self::closed( $p ) || self::is_test( $p ) );
				}
			}
			$sure = $sure && $here > 0;
		}
		return $out ? self::finish( $out, $sure ) : array();
	}

	/** zdz_notes_at_project ( null, int $uid, string $pid ): their own photos of today, at this house and no other. */
	public static function at_project( $prev, $uid = 0, $pid = '' ) {
		if ( null !== $prev ) {
			return (bool) $prev;
		}
		$uid = (int) $uid;
		$pid = (string) $pid;
		$k   = 'at|' . $uid . '|' . $pid;
		if ( ! array_key_exists( $k, self::$memo ) ) {
			$yes = false;
			try {
				foreach ( self::open_for( $uid, $pid ) ? self::today( $uid ) : array() as $pt ) {
					$near = (array) self::houses_at( $pt );
					$tied = array_filter( $near, static function ( $n ) use ( $near ) {
						return $n['m'] - $near[0]['m'] <= self::TIE_M;
					} );
					$ours = array_filter( $tied, static function ( $n ) use ( $pid ) {
						return isset( $n['house']['projects'][ $pid ] );
					} );
					if ( $ours && count( $ours ) === count( $tied ) ) {
						$yes = true;
						break;
					}
				}
			} catch ( \Throwable $e ) {
				$yes = false;
			}
			self::$memo[ $k ] = $yes;
		}
		return self::$memo[ $k ];
	}

	private static function today( int $uid ): array {
		$k = 'today|' . $uid;
		if ( ! isset( self::$memo[ $k ] ) ) {
			$d                = self::wall_now()->setTime( 0, 0, 0 );
			self::$memo[ $k ] = self::good( self::own_points( $uid, $d->format( 'Y-m-d H:i:s' ), $d->modify( '+1 day' )->format( 'Y-m-d H:i:s' ), self::DAY_PHOTOS ) );
		}
		return self::$memo[ $k ];
	}

	/* ── Which Project is meant? ─────────────────────────────────────────────────────────────────────────── */

	/**
	 * zdz_notes_find_projects ( null, int $uid, string $words, string $how ): null when they were not looked for: past the daily limit, too
	 * few letters, a list that could not be read, or more hits or more Projects than one search looks at with none of theirs
	 * among them. One is sure only where every Project was looked at.
	 */
	public static function find_projects( $prev, $uid = 0, $words = '', $how = '' ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid   = (int) $uid;
		$how   = in_array( $how, array( 'said', 'number', 'estimate', 'invoice' ), true ) ? $how : '';
		$words = trim( mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', (string) $words ) ), 0, 'said' === $how ? 500 : 60 ) );
		$typed = '' !== $words;
		// A search matches names and streets in the clear: a Privacy View account has none, or it could spell them out.
		if ( ! self::uses_projects( $uid ) || ( $typed && ZJOB_Photo_Relevance::privacy_view( $uid ) ) ) {
			return array();
		}
		if ( ! self::within_limit( $uid, 'find', self::MAX_FINDS ) ) {
			return null;
		}
		$hits = array();
		if ( $typed ) {
			$hits = 'said' === $how ? self::spoken( $words ) : ( '' !== $how ? self::numbered( $uid, $words, $how ) : self::hits( $words ) );
		}
		if ( null === $hits ) {
			return null;
		}
		$admin = ZJOB_Photo_Relevance::is_admin( $uid );
		$out   = array();
		foreach ( $typed ? self::theirs( $uid, $hits['ids'] ) : self::own( $uid ) as $pid ) {
			$o = self::open_for( $uid, $pid );
			if ( ! $o || self::closed( $o[0] ) ) {
				continue;
			}
			$test = self::is_test( $o[0] );
			if ( $test && ( ! $typed || ! $admin ) ) {
				continue;
			}
			$out[] = array(
				'id'    => $pid,
				'label' => self::street( $o[0]['customer_address'] ),
				'city'  => self::city( $o[0]['customer_address'] ),
				'why'   => $typed ? 'named' : 'mine',
				'test'  => $test,
				'sure'  => $typed && 'said' !== $how && ( '' !== $how ? $hits['sure'] : self::called( $o[0], $words ) ),
			) + ( 'said' === $how ? array( 'said' => $hits['said'][ $pid ] ) : array() );
			if ( count( $out ) > self::MAX_OFFERED ) {
				break;
			}
		}
		if ( $typed && ! $out && ! $hits['all'] ) {
			return null;
		}
		$one = 1 === count( $out ) && ( ! $typed || $hits['whole'] );
		return array_map( static function ( $o ) use ( $one ) {
			$o['sure'] = $one && $o['sure'];
			return $o;
		}, array_slice( $out, 0, self::MAX_OFFERED ) );
	}

	/** Words that say nothing of whose job it is. */
	const LITTLE = 'the|a|an|to|at|on|in|of|for|from|by|with|is|are|was|were|be|has|have|had|it|its|this|that|these|those|we|you|they|he|she|i|my|our|your|his|her|their|not|no|or|if|so|as|up|off|out|all|do|does|did|will|can|then|than|when|until|before|after';

	/** They have a capital and are nobody. */
	const CALENDAR = 'monday|tuesday|wednesday|thursday|friday|saturday|sunday|january|february|march|april|may|june|july|august|september|october|november|december|easter|christmas';

	/**
	 * Does one of these words and pairs of words name this customer or street? The words that do, or ''. A pair stands side by
	 * side in a name or a street ("harbor view", "500 commerce"), or is a first and a last name; one word is a name's own, or
	 * with a capital the first of a street ("Tidewater"). PURE.
	 *
	 * @param array<int,string[]> $said words(): each one or two words
	 */
	public static function says( array $said, string $name, string $street ): string {
		$name   = ' ' . ZJOB_Project_Photos::norm( str_ireplace( ' and ', ' & ', $name ) ) . ' ';
		$street = ' ' . ZJOB_Project_Photos::norm( $street ) . ' ';
		$ends   = preg_match( '/^ (\S+) .* (\S+) $/u', $name, $m ) ? $m[1] . ' ' . $m[2] : '';
		foreach ( $said as $w ) {
			$k = ZJOB_Project_Photos::norm( implode( ' ', $w ) );
			$s = ZJOB_Project_Photos::norm( (string) preg_replace( "/(?:'s|s'?)$/u", '', implode( ' ', $w ) ) );   // "harbor view's", "the Whitlocks"
			foreach ( array_unique( array( $k, $s ) ) as $x ) {
				if ( '' === $x || ( 1 === count( $w ) && in_array( $x, array_merge( ZJOB_Project_Photos::BUSINESS_WORDS, ZJOB_Project_Photos::NAME_NOISE ), true ) ) ) {
					continue;
				}
				if ( preg_match( '/^\d/', $x ) ) {
					$at = 0 === strpos( $street, " $x " );
				} elseif ( 2 === count( $w ) ) {
					$at = $x === $ends || false !== strpos( $name . $street, " $x " );
				} else {
					$at = false !== strpos( $name, " $x " ) || ( preg_match( '/^\p{Lu}/u', $w[0] ) && preg_match( '/^ (?:\d\S* )?' . preg_quote( $x, '/' ) . ' /u', $street ) );
				}
				if ( $at ) {
					return implode( ' ', $w );
				}
			}
		}
		return '';
	}

	/** The words of a sentence that may name somebody, pairs first: each two side by side, then each that is no everyday word. PURE. @return array<int,string[]> */
	public static function words( string $s ): array {
		$two = array();
		$one = array();
		$s   = str_replace( array( "\u{2018}", "\u{2019}" ), "'", $s );
		$cap = preg_match_all( '/(?<![\p{L}\p{N}\'])\p{Ll}/u', $s ) > preg_match_all( '/(?<![\p{L}\p{N}\'])\p{Lu}/u', $s );   // does a capital say something here?
		foreach ( (array) preg_split( '/[^\p{L}\p{M}\p{N}\' .&-]+/u', (string) preg_replace( '/ (?:and|&) /iu', ' ', $s ) ) as $part ) {
			$last  = '';
			$first = '';
			$a     = false;
			$by    = false;   // "we start at dawn", "it is rocky there"
			$the   = false;   // "the art goes back on the wall" speaks of no Art; "the whitlocks" are people
			foreach ( (array) preg_split( '/[ .&-]+/u', (string) $part, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
				$w     = trim( $w, "'" );
				$thing = ( $the || $by ) && ! preg_match( '/\p{Lu}|\p{Lo}|s$/u', $w )
					&& ! ( $by && class_exists( 'ZDZ_Plain_Words' ) && ZDZ_Plain_Words::only_a_surname( ZJOB_Project_Photos::norm( $w ) ) );   // "at rivera" is Rivera's
				$alone = $the && ! preg_match( '/\p{Lu}|\p{Lo}/u', $w ) ? (string) preg_replace( '/s$/u', '', $w ) : $w;
				$by    = 1 === preg_match( '/^(?:at|by|before|after|until|till|since|is|was|are|were|gets?|got|looks?|feels?|so|very|too)$/iu', $w );
				$the   = 1 === preg_match( '/^(?:the|a|an|this|that|some|any|no)$/iu', $w );
				if ( '' === $w || preg_match( '/^(?:' . self::LITTLE . ')$/iu', $w ) ) {
					$last = '';
					$a    = 1 === preg_match( '/^an?$/iu', $w );
					continue;
				}
				if ( '' !== $last && ! preg_match( '/^\d/', $w ) && ! ( $a && ! preg_match( '/\p{Lu}|\p{Lo}/u', $last . $w ) ) ) {   // "a robin nest" is a bird's
					$two[] = array( $last, $w );
				}
				$named = $cap && '' !== $first && preg_match( '/^\p{Lu}/u', $w ) && ! preg_match( '/^(?:' . self::CALENDAR . ')(?:\'s|s)?$/iu', $w );   // "the slab at Kingfisher"
				$first = $w;
				if ( ! $thing && mb_strlen( $w ) > 2 && ! preg_match( '/\d/', $w ) && class_exists( 'ZDZ_Plain_Words' ) && ( $named || ! array_filter( array( $w, (string) preg_replace( "/(?:'s|s'?)$/u", '', $w ) ), static function ( $x ) { return ZDZ_Plain_Words::is_listed( ZJOB_Project_Photos::norm( $x ) ); } ) ) ) {
					$one[] = array( $alone );
				}
				$a    = $a && '' === $last;
				$last = $w;
			}
		}
		return array_merge( $two, $one );
	}

	/**
	 * The Projects that a whole sentence speaks of, by a customer or a street, in any letters: { ids, all, whole, said: [ id =>
	 * the words that do ] }; null when they could not be looked for.
	 */
	private static function spoken( string $sentence ): ?array {
		$said = self::words( $sentence );
		$rows = $said ? ZJOB_Project_Locate::with_words( $said ) : array();
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $id => $r ) {
			$w = self::says( $said, $r['name'], self::street( $r['address'] ) );
			if ( '' !== $w ) {
				$out[ $id ] = $w;
			}
		}
		uksort( $out, static function ( $a, $b ) use ( $rows ) { return array( $rows[ $b ]['begun_at'], $b ) <=> array( $rows[ $a ]['begun_at'], $a ); } );
		$some  = array_slice( $out, 0, self::FIND_ROWS, true );
		$whole = ZJOB_Project_Locate::complete();
		return array( 'ids' => array_map( 'strval', array_keys( $some ) ), 'all' => $whole && count( $some ) === count( $out ), 'whole' => $whole, 'said' => $some );
	}

	/**
	 * The Projects with this number: { ids, all, whole, sure }, null when they could not be looked for. Not sure is one of less than
	 * three digits: "job 4" may be the fourth of a list. $of: 'invoice', 'estimate', or
	 * 'number', which may be the Project's own code, whole or its last part ("42" of PRJ-2026-0042), or that of its paper. An
	 * invoice's number says something only to those who see billing.
	 */
	private static function numbered( int $uid, string $typed, string $of ): ?array {
		global $wpdb;
		$n = ZDZ_Doc_Number::key( ZDZ_Doc_Number::bare( $typed ) );
		if ( '' === $n || ! class_exists( 'ZJOB_Part_Search' ) || ! ZJOB_Part_Search::ready() ) {
			return null;
		}
		$bill = ZJOB_Part_Stage::sees_billing( $uid );
		if ( 'invoice' === $of && ! $bill ) {
			return null;
		}
		ZJOB_Part_Stage::place_some();
		$ids = array();
		do {
			$found = ZJOB_Part_Search::match( $n, $uid, count( $ids ), ZJOB_Part_Search::MOST );
			if ( '' !== (string) $wpdb->last_error ) {
				return null;
			}
			$ids = array_merge( $ids, $found['ids'] );
			$all = count( $ids ) >= $found['n'];
		} while ( ! $all && $found['ids'] && count( $ids ) < self::FIND_ROWS );
		$rows  = $ids ? ZJOB_Part_Stage::rows( $ids, false ) : array();
		$facts = $ids ? (array) Zjob_Project::brief( $ids ) : array();
		if ( null === $rows ) {
			return null;
		}
		$is = static function ( string $x ) use ( $n ): bool {
			$tail = preg_split( '/(?<=[-.\/_ #])/u', $x );
			for ( $i = 0, $k = count( $tail ); $i < $k; $i++ ) {
				if ( ZDZ_Doc_Number::same( implode( '', array_slice( $tail, $i ) ), $n ) ) {
					return true;   // "1042" of INV-1042, "2026/0014" of EST 2026/0014
				}
			}
			return false;
		};
		$has = static function ( string $code, array $papers, array $bills ) use ( $of, $bill, $is ): bool {
			$mine = array_merge( 'number' === $of ? array( $code ) : array(), 'invoice' !== $of ? $papers : array(), $bill && 'estimate' !== $of ? $bills : array() );
			return (bool) array_filter( $mine, $is );
		};
		$ids = array_values( array_filter( $ids, static function ( $id ) use ( $rows, $facts, $has ) {
			$code  = ZJOB_Part_Search::fold( (string) ( $facts[ $id ]['human_code'] ?? '' ) );
			$row   = $rows[ $id ] ?? array();
			$words = explode( ' | ', (string) ( $row['find_words'] ?? '' ) );
			$at    = array_search( $code, $words, true );   // the numbers of its estimates stand behind its code
			return $has( $code, false === $at ? array() : array_slice( $words, $at + 1 ), explode( ' | ', (string) ( $row['bill_words'] ?? '' ) ) );
		} ) );
		$new = ZJOB_Unlisted::in( ZJOB_Part_Stage::table() );   // those the list has not sorted yet
		if ( null === $new ) {
			return null;
		}
		foreach ( $new['rows'] as $id => $r ) {
			if ( ! in_array( (string) $id, $ids, true ) && $has( $r['human_code'], $r['numbers'], $r['invoices'] ) ) {
				$ids[] = (string) $id;
			}
		}
		return array( 'ids' => $ids, 'all' => $all && $new['all'], 'whole' => $new['all'], 'sure' => 1 === preg_match( '/\d(?:\D*\d){2}/', $n ) );
	}

	/**
	 * The Projects that hold these words: { ids, all (were there no more than one search looks at?), whole (was every Project
	 * looked at?) }; null when they were not looked for. A name of two letters ("Wu"), or of one where a letter is a word, has to stand there as a word.
	 */
	private static function hits( string $words ): ?array {
		global $wpdb;
		$few = mb_strlen( $words ) < self::FIND_MIN;
		if ( ( $few && ! preg_match( '/\p{L}\p{M}*\p{L}|\p{Lo}/u', $words ) ) || ! ZJOB_Project_Locate::ready() ) {
			return null;
		}
		$ids = ZJOB_Project_Locate::search( $words, self::FIND_ROWS );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$whole = ZJOB_Project_Locate::complete();
		$all   = $whole && count( $ids ) < self::FIND_ROWS;
		if ( $few && $ids ) {
			$rows = ZJOB_Project_Locate::rows( $ids );
			if ( null === $rows ) {
				return null;
			}
			$rows += array_map( static function ( $r ) { return array( 'name' => $r['customer_name'] ) + $r; }, ZJOB_Unlisted::in( ZJOB_Project_Locate::table() )['rows'] ?? array() );
			$ids   = array_values( array_filter( $ids, static function ( $id ) use ( $rows, $words ) {
				return isset( $rows[ $id ] ) && self::holds( $words, array( $rows[ $id ]['name'], $rows[ $id ]['address'] ) );
			} ) );
		}
		return array( 'ids' => $ids, 'all' => $all, 'whole' => $whole );
	}

	/** Those of these Projects this person may open, a few reads for many, so other people's never crowd theirs out. */
	private static function theirs( int $uid, array $pids ): Generator {
		foreach ( array_chunk( $pids, 50 ) as $part ) {
			$facts = (array) Zjob_Project::brief( $part );
			foreach ( $part as $pid ) {
				if ( isset( $facts[ $pid ] ) && Zjob_Project_Visibility::may_view_project( $uid, $facts[ $pid ] ) ) {
					yield $pid;
				}
			}
		}
	}

	/** This person's own live Projects, the newest first. @return string[] */
	private static function own( int $uid ): array {
		$ids = array();
		foreach ( Zjob_Project::list_for( $uid, array( 'limit' => 100, 'confirmed' => true ) ) as $wi ) {
			if ( ! in_array( (string) ( $wi['state'] ?? '' ), array( 'completed', 'cancelled' ), true ) ) {
				$ids[] = (string) $wi['id'];
			}
		}
		ZJOB_Photo_Relevance::prime( $ids );
		return array_slice( array_values( array_filter( $ids, static function ( $pid ) use ( $uid ) {
			return ZJOB_Photo_Relevance::worked_on( $uid, $pid );
		} ) ), 0, self::MAX_OFFERED + 1 );
	}

	/** Do these words name the Project whole: its code, or whole words of its customer's name, business or street? */
	private static function called( array $p, string $words ): bool {
		if ( 0 === strcasecmp( trim( (string) ( $p['human_code'] ?? '' ) ), $words ) ) {
			return true;
		}
		return self::holds( $words, array( $p['customer_name'], $p['customer_business'], self::street( $p['customer_address'] ) ) );
	}

	/** Do these words stand in one of these texts, whole? */
	private static function holds( string $words, array $texts ): bool {
		$re = '/(?<![\p{L}\p{N}])' . preg_quote( $words, '/' ) . '(?![\p{L}\p{N}])/iu';
		foreach ( $texts as $x ) {
			if ( '' !== (string) $x && preg_match( $re, (string) $x ) ) {
				return true;
			}
		}
		return false;
	}

	/** zdz_notes_on_job_ids ( null, int $uid ): every Project this person is on. */
	public static function on_job_ids( $prev, $uid = 0 ) {
		global $wpdb;
		if ( null !== $prev ) {
			return $prev;
		}
		$uid = (int) $uid;
		if ( ! self::uses_projects( $uid ) ) {
			return array();
		}
		$ids  = array_keys( ZJOB_Project_Mine::tied_ids( $uid ) );
		$jobs = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZJOB_DB::table() . " WHERE assigned_user_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT %d", $uid, self::MAX_ON_JOB ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; values are placeholders.
		$ids  = array_merge( $ids, array_values( (array) Zjob_Project::of_jobs( array_map( 'intval', (array) $jobs ) ) ) );
		$ids  = array_values( array_unique( array_filter( array_map( 'strval', $ids ), 'strlen' ) ) );
		if ( class_exists( 'Zjob_Project_PV_Test' ) && method_exists( 'Zjob_Project_PV_Test', 'filter_ids' ) ) {
			$ids = array_values( (array) Zjob_Project_PV_Test::filter_ids( $uid, $ids ) );
		}
		return array_slice( $ids, 0, self::MAX_ON_JOB );
	}

	/* ── A note's words ──────────────────────────────────────────────────────────────────────────────────── */

	/** zdz_notes_project_words_to_code ( null, string $pid, int $uid ): { names, streets }. */
	public static function words_to_code( $prev, $pid = '', $uid = 0 ) {
		$o = null === $prev ? self::open_for( (int) $uid, (string) $pid ) : null;
		if ( ! $o ) {
			return $prev;
		}
		$p     = $o[0];
		$names = array_filter( array( $p['customer_name'], $p['customer_business'] ), 'strlen' );
		$parts = preg_split( '/[\s,&]+/u', $p['customer_name'], -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $parts ) > 1 && mb_strlen( (string) end( $parts ) ) >= 3 ) {
			$names[] = (string) end( $parts );
		}
		$line    = self::street( $p['customer_address'] );
		$bare    = trim( (string) preg_replace( '/^\d+[A-Za-z]?\s+/', '', $line ) );
		$streets = array_filter( array( $line, mb_strlen( $bare ) >= 5 ? $bare : '' ), 'strlen' );
		return array( 'names' => array_values( array_unique( $names ) ), 'streets' => array_values( array_unique( $streets ) ) );
	}

	/** zdz_notes_clean_for_project ( null, string $text, string $pid ): { text, amounts, sealed }. */
	public static function clean( $prev, $text = '', $pid = '' ) {
		if ( null !== $prev || ! ZJOB_Project_Locate::is_id( (string) $pid ) ) {
			return $prev;
		}
		$raw  = (string) $text;
		$said = Zjob_Project_Resolver::without_amounts( $raw );
		$out  = class_exists( 'ZJOB_Sealed' ) ? (string) ZJOB_Sealed::seal( $said, array( 'job', 'p' . $pid ) ) : $said;
		return array( 'text' => $out, 'amounts' => $said !== $raw, 'sealed' => $out !== $said );
	}
}
