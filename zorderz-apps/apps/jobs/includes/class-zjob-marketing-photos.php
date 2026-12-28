<?php
/**
 * ZJOB_Marketing_Photos — "Photos taken here" on a marketing card: what was photographed at a trailer, a yard sign or a
 * walk while it was out.
 *
 * A street corner has no house, so a place alone says little. A photo is listed only when it was taken inside one of the
 * item's spans: a place (a point and a radius, or a walk's box) and a from-to, as the item's own app says when it is
 * asked (`zdz_marketing_where( null, int $viewer, string $key )`: spans, proof, never, never_wp, never_unread, app). Each
 * photo says why it is there ("40 ft from sign 3"); the item's proof photos come first. Nothing is written: no link, no
 * copy, no "this is the sign's photo". It is a report, and the person reading it judges it.
 *
 * WHO. Someone who may see marketing here (may_see()), about an item its own app answers for; never the shared device or
 * a Privacy View account. WHICH PHOTOS. The rule of a Project's panel (ZJOB_Project_Photos::privacy_sql()), and another
 * person's photo only when it is of a Project this person is tied to (ZJOB_Photo_Relevance::for_strip()). Never one the
 * app lists in never or never_wp (where a trailer was left, a map of a walk), one with no place (but a proof photo), a
 * document, or one the photo check found not to be a photo.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Marketing_Photos {

	const KEY_RE    = '/\A[a-z][a-z0-9_-]{0,23}:[1-9]\d{0,11}\z/';
	const TIME_RE   = '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/';
	const LIMIT     = 12;  // shown; the rest is a number
	const SCAN_CAP  = 300; // rows read for the spans, newest first; a read that hit it says so
	const MAX_SPANS = 60;
	const MAX_IDS   = 100; // proof photos taken from one answer
	const NEVER_MAX = 500; // photos to keep out taken from one answer
	const MAX_R     = 200; // metres: no answer may ask for a wider circle
	const MAX_BOX   = 0.5; // degrees a side of a walk's box

	public static function init(): void {
		add_action( 'wp_ajax_zjob_marketing_photos', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
	}

	/** May this person see marketing here? The marketing page's own rule; until there is one, the admin tier only. */
	public static function may_see( int $uid ): bool {
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) || ZJOB_Photo_Relevance::privacy_view( $uid ) ) {
			return false;
		}
		return class_exists( 'ZJOB_Marketing' ) && method_exists( 'ZJOB_Marketing', 'may_see' ) ? (bool) ZJOB_Marketing::may_see( $uid ) : ZJOB_Photo_Relevance::is_admin( $uid );
	}

	/** POST zjob_marketing_photos { nonce, key } -> { items, more, capped, cut, reason, unchecked? }. */
	public static function ajax(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( ! self::may_see( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Marketing is not open to you here.', 'zorderz' ) ), 403 );
		}
		$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$out = self::for_key( $uid, $key );
		if ( null === $out ) {
			wp_send_json_error( array( 'message' => __( 'Photos cannot be matched to this one.', 'zorderz' ) ), 404 );
		}
		wp_send_json_success( $out );
	}

	/** An item's key if this may be asked about it, else ''. PURE. */
	public static function valid_key( $k ): string {
		return is_string( $k ) && strlen( $k ) <= 40 && preg_match( self::KEY_RE, $k ) && 0 !== strpos( $k, 'pvtest:' ) ? $k : '';
	}

	/** Where and when the item was out, as its app says; null when no app answers for this person and this very key. */
	public static function where( int $uid, string $key ): ?array {
		try {
			$w = apply_filters( 'zdz_marketing_where', null, $uid, $key );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $w ) && $key === ( $w['key'] ?? null ) ? $w : null;
	}

	/** The answer's spans that make sense: { name, from, to, at: [ lat, lng, metres ] | box: [ s, w, n, e ] }[]. PURE. */
	public static function spans_of( array $w, ?bool &$cut = null ): array {
		$out = array();
		$cut = false;
		foreach ( is_array( $w['spans'] ?? null ) ? $w['spans'] : array() as $sp ) {
			$from = is_array( $sp ) && is_string( $sp['from'] ?? null ) ? $sp['from'] : '';
			$to   = is_array( $sp ) && is_string( $sp['to'] ?? null ) ? $sp['to'] : '';
			if ( ! preg_match( self::TIME_RE, $from ) || ! preg_match( self::TIME_RE, $to ) || strcmp( $from, $to ) > 0 ) {
				continue;
			}
			$name = is_string( $sp['name'] ?? null ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $sp['name'] ) ) ) : '';
			$one  = array( 'name' => mb_substr( $name, 0, 40 ), 'from' => $from, 'to' => $to );
			$nums = static function ( $v, int $n ): ?array {
				$v = is_array( $v ) ? array_values( $v ) : array();
				return $n === count( $v ) && $n === count( array_filter( $v, 'is_numeric' ) ) ? array_map( 'floatval', $v ) : null;
			};
			if ( isset( $sp['at'] ) ) {
				$a = $nums( $sp['at'], 3 );
				if ( ! $a || ! ZJOB_Project_Locate::is_point( $a[0], $a[1] ) || $a[2] <= 0 || $a[2] > self::MAX_R ) {
					continue;
				}
				$one['at'] = $a;
			} else {
				$b = $nums( $sp['box'] ?? null, 4 );
				if ( ! $b || $b[0] > $b[2] || $b[1] > $b[3] || $b[2] - $b[0] > self::MAX_BOX || $b[3] - $b[1] > self::MAX_BOX || abs( $b[0] ) > 90 || abs( $b[2] ) > 90 || abs( $b[1] ) > 180 || abs( $b[3] ) > 180 ) {
					continue;
				}
				$one['box'] = $b;
			}
			if ( count( $out ) >= self::MAX_SPANS ) {
				$cut = true;
				break;
			}
			$out[] = $one;
		}
		return $out;
	}

	/** Whole numbers above 0 from an answer's list, each once, at most $max. PURE. */
	public static function ids_of( $list, int $max = self::MAX_IDS ): array {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $v ) {
			$v = is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) && strlen( $v ) <= 12 ) ? (int) $v : 0;
			if ( $v > 0 ) {
				$out[ $v ] = $v;
			}
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return array_values( $out );
	}

	/** Which span a photo was taken in, the nearest place first: { d, name, area }, or null. */
	private static function match( array $r, array $spans ): ?array {
		$t    = substr( (string) ( $r['captured_at'] ?: $r['created_at'] ), 0, 19 );
		$best = null;
		if ( ! is_numeric( $r['gps_lat'] ?? null ) || ! is_numeric( $r['gps_lng'] ?? null ) ) {
			return null;
		}
		$lat = (float) $r['gps_lat'];
		$lng = (float) $r['gps_lng'];
		foreach ( $spans as $sp ) {
			if ( strcmp( $t, $sp['from'] ) < 0 || strcmp( $t, $sp['to'] ) > 0 ) {
				continue;
			}
			if ( isset( $sp['at'] ) ) {
				$d = ZJOB_Project_Locate::dist_m( $lat, $lng, $sp['at'][0], $sp['at'][1] );
				if ( $d <= $sp['at'][2] && ( null === $best || $best['area'] || $d < $best['d'] ) ) {
					$best = array( 'd' => $d, 'name' => $sp['name'], 'area' => false );
				}
			} elseif ( null === $best && $lat >= $sp['box'][0] && $lat <= $sp['box'][2] && $lng >= $sp['box'][1] && $lng <= $sp['box'][3] ) {
				$best = array( 'd' => 0.0, 'name' => $sp['name'], 'area' => true );
			}
		}
		return $best;
	}

	private static function why( array $m ): string {
		$name = $m['name'];
		if ( $m['area'] ) {
			/* translators: %s: the name of a walk. */
			return '' !== $name ? sprintf( __( 'In the area of %s', 'zorderz' ), $name ) : __( 'In the walk\'s area', 'zorderz' );
		}
		$name = '' !== $name ? $name : __( 'it', 'zorderz' );
		if ( $m['d'] <= 2 ) {
			/* translators: %s: what the photo was taken at, e.g. "sign 3". */
			return sprintf( __( 'At %s', 'zorderz' ), $name );
		}
		/* translators: 1: a distance, 2: what it is measured from, e.g. "40 ft from sign 3". */
		return sprintf( __( '%1$s from %2$s', 'zorderz' ), ZJOB_Project_Photos::distance_words( $m['d'] ), $name );
	}

	/**
	 * The photos taken around one marketing item, for one person: { items, more, capped, cut, reason, unchecked? }. Null
	 * when it is not theirs to ask about, no app answers, or the app could not say what must be kept out.
	 */
	public static function for_key( int $uid, string $key ): ?array {
		global $wpdb;
		$key = self::valid_key( $key );
		$w   = '' !== $key && self::may_see( $uid ) ? self::where( $uid, $key ) : null;
		if ( null === $w || ! empty( $w['never_unread'] ) ) {
			return null;
		}
		$out    = array( 'items' => array(), 'more' => 0, 'capped' => false, 'cut' => false, 'reason' => '' );
		$spans  = self::spans_of( $w, $cut );
		$proof  = self::ids_of( $w['proof'] ?? array(), self::MAX_IDS + 1 );
		$never  = array_flip( self::ids_of( $w['never'] ?? array(), self::NEVER_MAX ) );
		$never2 = array_flip( self::ids_of( $w['never_wp'] ?? array(), self::NEVER_MAX ) );

		$out['cut'] = $cut || count( $proof ) > self::MAX_IDS;
		$proof      = array_slice( $proof, 0, self::MAX_IDS );
		if ( ! $spans && ! $proof ) {
			$out['reason'] = __( 'Nothing to match yet: photos are matched to where and when it was out, once its own photo counts.', 'zorderz' );
			return $out;
		}
		$keep    = static function ( array $r ) use ( $never, $never2 ): bool {
			return ! isset( $never[ (int) $r['id'] ] ) && ! isset( $never2[ (int) ( $r['wp_attachment_id'] ?? 0 ) ] ) && ! ZJOB_Project_Photos::is_document( $r );
		};
		$select  = 'SELECT ' . ZJOB_Project_Photos::COLS . " FROM {$wpdb->prefix}zdz_user_media m WHERE ";
		$privacy = ZJOB_Project_Photos::privacy_sql( $uid, true );
		$has     = static function ( string $json ) use ( $wpdb ): string {
			return '%' . $wpdb->esc_like( $json ) . '%';
		};
		$planner = $has( '"app":"' . ZJOB_Photo_Relevance::PLANNER_APP . '"' );
		$a_photo = $wpdb->prepare( ' AND ( m.meta_json IS NULL OR m.meta_json NOT LIKE %s )', $has( '"not_a_photo"' ) );

		// Its own proof photos, in the app's order. The Route Planner's uploads are its own to show.
		$first = array();
		if ( $proof ) {
			$also = ZJOB_Photo_Relevance::PLANNER_APP === (string) ( $w['app'] ?? '' ) ? $wpdb->prepare( ' OR m.source_app = %s', ZJOB_Photo_Relevance::PLANNER ) : '';
			$rows = $wpdb->get_results( $select . 'm.id IN (' . implode( ',', $proof ) . ') AND ( 1 = 1' . $privacy . $also . ' )' . $a_photo, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL, whole numbers, and clauses prepared above.
			$by   = array_column( is_array( $rows ) ? $rows : array(), null, 'id' );
			foreach ( $proof as $id ) {
				if ( isset( $by[ $id ] ) && $keep( $by[ $id ] ) ) {
					$first[ $id ] = array( 'row' => $by[ $id ], 'why' => __( 'Proof', 'zorderz' ), 'proof' => true, 'd' => null );
				}
			}
		}

		// Photos taken there while it was out.
		$hits = array();
		if ( $spans ) {
			$where = array();
			foreach ( $spans as $sp ) {
				$b = $sp['box'] ?? null;
				if ( ! $b ) {
					list( $dy, $dx ) = ZJOB_Project_Locate::reach( $sp['at'][0], $sp['at'][2] * 1.2 );
					$b               = array( $sp['at'][0] - $dy, $sp['at'][1] - $dx, $sp['at'][0] + $dy, $sp['at'][1] + $dx );
				}
				$where[] = $wpdb->prepare( '( m.gps_lat BETWEEN %f AND %f AND m.gps_lng BETWEEN %f AND %f AND COALESCE( m.captured_at, m.created_at ) BETWEEN %s AND %s )', $b[0], $b[2], $b[1], $b[3], $sp['from'], $sp['to'] );
			}
			// Not where a trailer was left, and not another person's private photo of a sign.
			$not  = $wpdb->prepare( ' AND ( m.meta_json IS NULL OR ( m.meta_json NOT LIKE %s AND NOT ( m.source_app = %s AND m.meta_json LIKE %s ) ) )', $has( '"kind":"trailer_end"' ), ZJOB_Photo_Relevance::PLANNER, $has( '"role":"end"' ) );
			$not .= $wpdb->prepare( " AND NOT ( COALESCE( m.privacy, '' ) = 'private' AND COALESCE( m.user_id, 0 ) <> %d AND m.meta_json IS NOT NULL AND m.meta_json LIKE %s AND ( m.meta_json LIKE %s OR m.meta_json LIKE %s ) )", $uid, $planner, $has( '"kind":"sign"' ), $has( '"kind":"sign_photo"' ) );
			$rows = $wpdb->get_results( $select . '( ' . implode( ' OR ', $where ) . ' )' . $privacy . $a_photo . $not . ' ORDER BY COALESCE( m.captured_at, m.created_at ) DESC, m.id DESC LIMIT ' . self::SCAN_CAP, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL and clauses prepared above.
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				$out['reason'] = __( 'The photos could not be read just now.', 'zorderz' );
				return $out;
			}
			$out['capped'] = count( $rows ) >= self::SCAN_CAP;
			list( $rows, $unread, $some ) = ZJOB_Photo_Relevance::for_strip( array_values( array_filter( $rows, static function ( $r ) use ( $keep, $first ) {
				return ! isset( $first[ (int) $r['id'] ] ) && $keep( $r );
			} ) ), $uid );
			foreach ( $rows as $r ) {
				$m = self::match( $r, $spans );
				if ( $m ) {
					$hits[] = array( 'row' => $r, 'why' => self::why( $m ), 'proof' => false, 'd' => $m['area'] ? null : $m['d'],
						'sort' => array( $m['area'] ? 1 : 0, $m['area'] ? 0 : (int) round( $m['d'] ) ), 't' => (string) ( $r['captured_at'] ?: $r['created_at'] ) );
				}
			}
			usort( $hits, static function ( $a, $b ) { // the nearest first, then the newest
				return array( $a['sort'], $b['t'], (int) $b['row']['id'] ) <=> array( $b['sort'], $a['t'], (int) $a['row']['id'] );
			} );
			$why = ZJOB_Photo_Relevance::unchecked_reason( $unread, $some, 'photo', true );
			if ( '' !== $why ) {
				$out['unchecked'] = true;
				$out['reason']    = $why;
			}
		}
		$all         = array_merge( array_values( $first ), $hits );
		$out['more'] = max( 0, count( $all ) - self::LIMIT );
		foreach ( array_slice( $all, 0, self::LIMIT ) as $h ) {
			$out['items'][] = ZJOB_Project_Photos::item( $h['row'], $uid ) + array( 'why' => $h['why'], 'proof' => $h['proof'], 'distance_m' => null === $h['d'] ? null : (int) round( $h['d'] ) );
		}
		if ( empty( $out['unchecked'] ) && ! $out['items'] ) {
			$out['reason'] = ZJOB_Photo_Relevance::is_admin( $uid ) ? __( 'No photos were taken here while it was out.', 'zorderz' ) : __( 'No photos here to show you.', 'zorderz' );
		}
		return $out;
	}
}
