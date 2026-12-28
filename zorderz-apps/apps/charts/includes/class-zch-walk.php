<?php
/**
 * What a street is like to walk, as far as the Charts hub knows it, for Doorhangers and the Route Planner. The hub keeps
 * these facts from public maps (heights, land use, roads) and answers them on its walk_only block: health and walk_facts,
 * nothing of the business's records.
 *
 *   charts.walk_facts   For up to 1,500 road segments (the ids Doorhangers' segments carry, from the region's own road
 *                       records), what each is like to walk:
 *                         z0, z1, rise, fall, ta, tb, gmax, cl, cr   its hill: metres above the sea at its first and last
 *                             point, metres up and down walking first to last, walking time against flat ground each way,
 *                             the steepest stretch in percent, how the ground lies beside it on each side
 *                         schools [[level, metres]]   H, M, E or O (high, middle, elementary, other) within 400 m
 *                         church, shop               metres to a church (150 at most), to a shopping centre (30 at most)
 *                         sw                         sidewalks, 0 to 2 sides, where the region keeps them
 *                         p0, p1                     its first and last point [lat, lng], so the caller can tell which
 *                                                    way the hub walked it
 *                       A segment the hub knows nothing about is left out. Public facts about public roads: never a
 *                       customer, a house or an address. The asker must hold Doorhangers or the Route Planner; never the
 *                       shared device, an account in Privacy View or nobody signed in. Nothing here decides what a fact
 *                       means for a walk; Doorhangers weighs them.
 *
 * Every number is checked again before it is passed on: a field out of its range is dropped, the hill's fields together.
 * The same set of segments is kept a day once the hub has finished building its facts (they change only when it builds
 * again, which is rare). A plan waits 6 seconds for them at most and is planned without them otherwise.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Walk {
	const VERB     = 'charts.walk_facts';
	const CALLER   = 'app:zch-walk';
	const MAX_SEGS = 1500;            // the hub's own limit, and Doorhangers'.
	const CACHE_S  = 86400;
	const WAIT     = 6;
	const LEVELS   = array( 'H', 'M', 'E', 'O' );
	/** How far outside the region's box a point may lie, in degrees: a road runs on past the edge of a map. */
	const BOX_PAD  = 0.25;
	/** Metres above the sea a road can be. */
	const LOWEST   = -500;
	const HIGHEST  = 9000;

	/** The access block for the hub: walk_facts and health only. */
	public static function block(): array {
		return ZCH_Door::block( self::CALLER, 'walk_only', array( 'walk_facts' ) );
	}

	public static function descriptors(): array {
		return array(
			self::VERB => array(
				'verb'          => self::VERB,
				'provider'      => 'charts',
				'app'           => ZCH_APP_ID,
				'tier'          => 'viewer',
				'needs_app'     => false,
				'callback'      => array( __CLASS__, 'from_capability' ),
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'chat'          => false,
				'summary'       => 'For Doorhangers and the Route Planner: for up to 1,500 road segments, what each is like to walk as the Charts hub knows it: its hill (heights, climb each way, walking time against flat ground, steepest stretch, the ground beside it), schools within 400 m by level, a church within 150 m, a shopping centre within 30 m, and sidewalks where the region keeps them. Public facts about public roads only. For holders of Doorhangers or the Route Planner; never the shared device.',
			),
		);
	}

	private static function no( string $why, string $msg, bool $denied = false ): array {
		$out = array( 'success' => false, 'verb' => self::VERB, 'message' => $msg );
		if ( $denied ) {
			$out['denied'] = true;
			$out['reason'] = $why;
		} else {
			$out['error'] = $why;
		}
		return $out;
	}

	/* ── the question and the answer, checked ───────────────────────────── */

	/** The segment ids asked: positive whole numbers, each once, in order; null when not a list or too many. */
	public static function clean_ids( $raw ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_SEGS ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $v ) {
			if ( is_string( $v ) && ctype_digit( $v ) ) {
				$v = (int) $v;
			}
			if ( is_int( $v ) && $v > 0 && $v < 2147483648 ) {
				$out[ $v ] = $v;
			}
		}
		return array_values( $out );
	}

	private static function num( $v, float $lo, float $hi ): ?float {
		if ( ! is_int( $v ) && ! is_float( $v ) ) {
			return null;
		}
		$f = (float) $v;
		return is_finite( $f ) && $f >= $lo && $f <= $hi ? $f : null;
	}

	/** Where this site's roads are: the region's own box in Doorhangers' settings, a little wider, or the whole globe. [south, north, west, east] */
	public static function box(): array {
		$b = class_exists( 'ZDH_Geo' ) && method_exists( 'ZDH_Geo', 'source' ) ? ( ZDH_Geo::source()['bbox'] ?? array() ) : array();
		if ( ! is_array( $b ) || 4 !== count( $b ) ) {
			return array( -90.0, 90.0, -180.0, 180.0 );
		}
		$b = array_map( 'floatval', array_values( $b ) );         // kept as [west, south, east, north].
		return array( $b[1] - self::BOX_PAD, $b[3] + self::BOX_PAD, $b[0] - self::BOX_PAD, $b[2] + self::BOX_PAD );
	}

	private static function point( $p, array $box ): ?array {
		if ( ! is_array( $p ) || 2 !== count( $p ) ) {
			return null;
		}
		$lat = self::num( $p[0] ?? null, $box[0], $box[1] );
		$lng = self::num( $p[1] ?? null, $box[2], $box[3] );
		return null === $lat || null === $lng ? null : array( round( $lat, 6 ), round( $lng, 6 ) );
	}

	/** One segment's facts as this site passes them on: each field checked, the hill's together; null if there are none. */
	public static function clean_fact( $f, ?array $box = null ): ?array {
		if ( ! is_array( $f ) ) {
			return null;
		}
		$box = null === $box ? self::box() : $box;
		$p0  = self::point( $f['p0'] ?? null, $box );
		$p1  = self::point( $f['p1'] ?? null, $box );
		if ( null === $p0 || null === $p1 ) {
			return null;
		}
		$out  = array();
		$hill = array(
			'z0'   => self::num( $f['z0'] ?? null, self::LOWEST, self::HIGHEST ),
			'z1'   => self::num( $f['z1'] ?? null, self::LOWEST, self::HIGHEST ),
			'rise' => self::num( $f['rise'] ?? null, 0, 5000 ),
			'fall' => self::num( $f['fall'] ?? null, 0, 5000 ),
			'ta'   => self::num( $f['ta'] ?? null, 0.5, 5 ),
			'tb'   => self::num( $f['tb'] ?? null, 0.5, 5 ),
			'gmax' => self::num( $f['gmax'] ?? null, 0, 60 ),
		);
		if ( ! in_array( null, $hill, true ) ) {
			$out = $hill;
			foreach ( array( 'cl', 'cr' ) as $k ) {
				$v = self::num( $f[ $k ] ?? null, -50, 50 );
				if ( null !== $v ) {
					$out[ $k ] = $v;
				}
			}
		}
		$schools = array();
		foreach ( is_array( $f['schools'] ?? null ) ? array_slice( $f['schools'], 0, 4 ) : array() as $s ) {
			if ( ! is_array( $s ) || 2 !== count( $s ) || ! in_array( $s[0] ?? null, self::LEVELS, true ) ) {
				continue;
			}
			$m = self::num( $s[1] ?? null, 0, 400 );
			if ( null !== $m && ! isset( $schools[ $s[0] ] ) ) {
				$schools[ $s[0] ] = array( $s[0], (int) round( $m ) );
			}
		}
		if ( $schools ) {
			$out['schools'] = array_values( $schools );
		}
		foreach ( array( 'church' => 150, 'shop' => 30 ) as $k => $max ) {
			$v = self::num( $f[ $k ] ?? null, 0, $max );
			if ( null !== $v ) {
				$out[ $k ] = (int) round( $v );
			}
		}
		if ( in_array( $f['sw'] ?? null, array( 0, 1, 2 ), true ) ) {
			$out['sw'] = $f['sw'];
		}
		return $out ? $out + array( 'p0' => $p0, 'p1' => $p1 ) : null;
	}

	/** The registry callback. $args: segs, a list of segment ids, plus what ZDZ_Capabilities::invoke() stamps. */
	public static function from_capability( array $args ): array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( ! empty( $args['is_kiosk'] ) || ZCH_Access::is_kiosk( $uid ) ) {
			return self::no( 'kiosk', __( 'Not available on the shared device.', 'zorderz' ), true );
		}
		if ( ZCH_Door::privacy_view( $uid ) ) {
			return self::no( 'privacy_view', __( 'Not available at this access level', 'zorderz' ), true );
		}
		if ( $uid <= 0 ) {
			return self::no( 'signed_out', __( 'Sign in first.', 'zorderz' ), true );
		}
		if ( ! ZCH_Gates::holds_canvassing( $uid ) ) {
			return self::no( 'no_app', __( 'Street facts are for people who hold Doorhangers or the Route Planner.', 'zorderz' ), true );
		}
		$ids = self::clean_ids( $args['segs'] ?? null );
		if ( null === $ids ) {
			return is_array( $args['segs'] ?? null )
				/* translators: %d: how many road segments may be asked at a time */
				? self::no( 'too_many', sprintf( __( 'At most %d segments at a time.', 'zorderz' ), self::MAX_SEGS ) )
				: self::no( 'no_segments', __( 'Which road segments? Give segs, a list of ids.', 'zorderz' ) );
		}
		if ( ! $ids ) {
			return array( 'success' => true, 'verb' => self::VERB, 'ready' => true, 'built' => '', 'facts' => array() );
		}
		$sorted = $ids;
		sort( $sorted );
		$key = 'zch_wf_' . md5( implode( ',', $sorted ) );
		$hit = get_transient( $key );
		if ( is_array( $hit ) && is_array( $hit['facts'] ?? null ) ) {
			return array( 'success' => true, 'verb' => self::VERB, 'ready' => true, 'built' => (string) ( $hit['built'] ?? '' ), 'facts' => $hit['facts'], 'cached' => true );
		}
		if ( ZCH_Hub_Client::backed_off() ) {
			return self::no( 'hub_unavailable', __( 'The Charts hub did not answer a moment ago; try again in a few minutes.', 'zorderz' ) );
		}
		$client = ZCH_Door::client();
		if ( ! $client ) {
			return self::no( 'hub_unavailable', ZCH_Config::local_message() );
		}
		if ( ! ZCH_Store::rate_ok( $uid ) ) {
			return self::no( 'rate_limited', __( 'Too many Charts requests in a minute. Try again shortly.', 'zorderz' ) );
		}
		$reply = $client->call( 'walk_facts', array( 'access' => self::block(), 'segs' => $ids ), 'wp_' . $uid, wp_date( 'Y-m-d' ), self::WAIT );
		$code  = $reply['error']['code'] ?? null;
		ZCH_Store::audit( 'walk_facts', ! empty( $reply['ok'] ), $code, count( $ids ), $client->last_ms, null, self::CALLER );
		if ( empty( $reply['ok'] ) ) {
			if ( 'hub_unavailable' === $code ) {
				ZCH_Hub_Client::failed();
				return self::no( 'hub_unavailable', __( 'The Charts hub did not answer.', 'zorderz' ) );
			}
			if ( in_array( $code, array( 'forbidden', 'bad_request' ), true ) ) {
				// The ids sent are always clean here, so a bad request is a hub that does not know the op, never ours.
				return self::no( 'hub_too_old', __( 'The Charts hub does not keep street facts yet.', 'zorderz' ) );
			}
			if ( 'walkfacts_off' === $code ) {
				return self::no( 'hub_off', __( 'Street facts are switched off on the Charts hub. They are switched on in the hub\'s own settings.', 'zorderz' ) );
			}
			return self::no( 'hub_error', __( 'Charts could not read the street facts.', 'zorderz' ) );
		}
		ZCH_Hub_Client::answered();
		$d     = is_array( $reply['data'] ?? null ) ? $reply['data'] : array();
		$ready = ! empty( $d['ready'] );
		$asked = array_flip( $ids );
		$box   = self::box();
		$facts = array();
		foreach ( $ready && is_array( $d['facts'] ?? null ) ? $d['facts'] : array() as $id => $f ) {
			$id = is_int( $id ) || ctype_digit( $id ) ? (int) $id : 0;
			$c  = isset( $asked[ $id ] ) ? self::clean_fact( $f, $box ) : null;      // only what was asked.
			if ( null !== $c ) {
				$facts[ (string) $id ] = $c;
			}
		}
		$built = is_string( $d['built'] ?? null ) && preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $d['built'] ) ? $d['built'] : '';
		if ( $ready && '' !== $built ) {      // not while the hub's first build is still under way.
			set_transient( $key, array( 'built' => $built, 'facts' => $facts ), self::CACHE_S );
		}
		return array( 'success' => true, 'verb' => self::VERB, 'ready' => $ready, 'built' => $built, 'facts' => $facts );
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter(
		'zdz_register_capabilities',
		function ( $caps ) {
			return array_merge( is_array( $caps ) ? $caps : array(), ZCH_Walk::descriptors() );
		},
		20
	);
}
