<?php
/**
 * The logs' small site (route-planner-logs.php) with what zones, bookings and Place yard signs need beside it: their
 * tables, a lock two requests share, strokes a finger draws, Jobs with its customers' homes, and a town to find corners in.
 *
 * THE TOWN, in metres east and north of its middle. Model Pkwy, the busy road, runs west to east through it. Three streets go
 * north from it, each the only way out for the courts at its side:
 *
 *   Example Rd  at    0: First Ct at 200 and Second Ct at 400 with 60 homes each, Third Ct at 600 with 100. Exampleton (EX).
 *   Sample Way  at 1000: Fourth Ct at 300 with 120 homes. Sampletown (ST) on its west side, Northtown (NT) on its east.
 *   Quarry Ln   at 2600: Fifth Ct at 300 with 80 homes. Exampleton, in the ranker's second neighbourhood.
 *
 * It has a school map of its own, with no school on it until a test puts one there.
 *
 * @package Zorderz\Tests
 */

require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-plugin-api.php';   // who holds the app, as the platform says it
require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-outbound.php';     // every request goes out by it, so none leaves a test
require_once __DIR__ . '/route-planner-logs.php';
foreach ( array( 'rules', 'schools', 'spots', 'trailer-ask', 'trailer' ) as $zdz_rps_part ) {   // the trailer's own search, where it is there
	if ( is_file( ZRP_DIR . 'includes/class-zrp-' . $zdz_rps_part . '.php' ) ) {
		require_once ZRP_DIR . 'includes/class-zrp-' . $zdz_rps_part . '.php';
	}
}
unset( $zdz_rps_part );
if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? (int) ( $r['response']['code'] ?? 0 ) : 0; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $len = 12, $special = true, $extra = false ) { return substr( str_repeat( md5( (string) mt_rand() ), 3 ), 0, (int) $len ); }
}

class ZDZ_Test_RpSigns {

	const OWNER  = ZDZ_Test_Rpl::OWNER;
	const ANN    = ZDZ_Test_Rpl::ANN;
	const BO     = ZDZ_Test_Rpl::BO;
	const DEVICE = ZDZ_Test_Rpl::DEVICE;
	const PV     = ZDZ_Test_Rpl::PV;
	const OFFICE = 20;   // the office: books for others
	const TECH   = 21;   // the viewer tier

	/** The middle of the made-up town: Example Pkwy meets Model Rd here. */
	const LAT = 40.0;
	const LNG = -90.0;

	/** Three customers' Projects, their ids as Jobs makes them. */
	const HOME_A = ZDZ_Test_Rpl::PROJECT;
	const HOME_B = '01J8ZQ4T7M0000000000000002';
	const HOME_C = '01J8ZQ4T7M0000000000000003';

	/** Locks held by "another request": name => true. */
	public static $taken = array();
	private static $held = array();

	/** Jobs: the homes it offers (its own rows), whether it had more, how many it finished near a point (a callable), its word on an answer (a callable), and all it was asked and told. */
	public static $homes  = array();
	public static $cut    = false;
	public static $counts = null;
	public static $says   = null;
	public static $asked  = array();
	public static $told   = array();

	/** The town's schools: [ name, east, north ] each. */
	public static $schools = array();

	/** The site, with this part's tables, at $at (UTC). */
	public static function open( $at = '2026-01-05 16:00:00' ) {
		ZDZ_Test_Rpl::open( $at );
		$GLOBALS['zdz_test_options']['zrp_db_version'] = ZRP_DB_VERSION;
		$GLOBALS['zdz_test_user_roles']               += array( self::OFFICE => array( 'zdz_operator' ), self::TECH => array( 'zdz_tech' ) );
		$GLOBALS['zdz_test_user_names']               += array( self::OFFICE => 'Casey Office', self::TECH => 'Devin Tech' );
		foreach ( array( self::OFFICE, self::TECH ) as $u ) {
			$GLOBALS['zdz_test_user_meta'][ $u ]['zdz_allowed_apps'] = array( 'route-planner' );
		}
		$GLOBALS['zdz_test_users'] = array_map( function ( $u ) { return get_userdata( $u ); }, array_keys( $GLOBALS['zdz_test_user_roles'] ) );
		$inc  = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/route-planner/includes/';
		$make = new ReflectionMethod( 'ZDZ_Test_Rpl_DB', 'declared' );
		$make->setAccessible( true );
		$have = $GLOBALS['wpdb']->get_col( "SELECT name FROM sqlite_master WHERE type = 'table'" );
		$make->invoke( $GLOBALS['wpdb'], (string) file_get_contents( $inc . 'class-zrp-zones.php' ), 't', array_diff( array( 'wp_zrp_zones' ), $have ) );
		if ( class_exists( 'ZRP_Sign_Rules' ) ) {
			$make->invoke( $GLOBALS['wpdb'], str_replace( 'static::t()', 'self::t()', (string) file_get_contents( $inc . 'class-zrp-rules.php' ) ), 't', array_diff( array( 'wp_zrp_trailer_rules', 'wp_zrp_sign_rules' ), $have ) );
		}
		$watch = $GLOBALS['zdz_test_filters']['query'];
		ZDZ_Test_Rpl::filter( 'query', function ( $sql ) use ( $watch ) { return $watch( preg_replace( '/^INSERT IGNORE INTO/', 'INSERT OR IGNORE INTO', $sql ) ); } );   // as SQLite writes it
		self::$taken = array();
		self::$held  = array();
		$pdo         = $GLOBALS['wpdb']->pdo;
		$pdo->sqliteCreateFunction( 'GET_LOCK', function ( $name, $wait ) {
			if ( isset( self::$taken[ $name ] ) ) {
				return 0;
			}
			self::$held[ $name ] = 1 + ( self::$held[ $name ] ?? 0 );
			return 1;
		}, 2 );
		$pdo->sqliteCreateFunction( 'RELEASE_LOCK', function ( $name ) {
			if ( empty( self::$held[ $name ] ) ) {
				return null;
			}
			self::$held[ $name ]--;
			return 1;
		}, 1 );
		$GLOBALS['wpdb']->is_mysql = true;
		ZRP_Zones::flush();
		ZRP_Book::$here      = array();
		ZRP_Sign_Find::$ours = null;
		foreach ( array( 'homes' => array(), 'cut' => false, 'counts' => null, 'says' => null, 'asked' => array(), 'told' => array(), 'schools' => array() ) as $k => $v ) {
			self::$$k = $v;
		}
	}

	public static function close() {
		ZDZ_Outbound::$transport = null;
		ZDZ_Test_Rpl::close();
		unset( $GLOBALS['zdz_test_users'] );
		ZRP_Zones::flush();
	}

	/** Locks this request still holds: none after an answer. */
	public static function held() { return array_filter( self::$held ); }

	/** For a test that needs other parts of the app: skipped where they are not on the site. */
	public static function needs( $test, ...$classes ) {
		foreach ( $classes as $c ) {
			if ( ! class_exists( $c ) ) {
				$test->markTestSkipped( 'needs ' . $c );
			}
		}
	}

	/** A route of a class, called as the page calls it, as the person signed in: the answer's data, or the error. */
	public static function call( $class, $cb, array $params = array() ) {
		$r = call_user_func( array( $class, $cb ), new ZDZ_Test_Rpl_Request( $params ) );
		return is_wp_error( $r ) ? $r : $r->get_data();
	}

	/** Metres east and north of the middle (or of $from), as a point. */
	public static function at( $east, $north, array $from = array( self::LAT, self::LNG ) ) {
		return array( $from[0] + $north / 110540.0, $from[1] + $east / ( 111320.0 * cos( deg2rad( $from[0] ) ) ) );
	}

	/** Points of a stroke given as [ east, north ] in metres. */
	public static function stroke( array $en ) { return array_map( function ( $p ) { return self::at( $p[0], $p[1] ); }, $en ); }

	/** A circle a finger draws: $r metres round ($east, $north), $n points; $wobble as a share of the radius. */
	public static function ring( $r = 300, $east = 0, $north = 0, $n = 64, $wobble = 0.0 ) {
		$o = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$a   = 2 * M_PI * $i / $n;
			$rr  = $r * ( 1 + $wobble * sin( 7 * $a ) );
			$o[] = array( $east + $rr * cos( $a ), $north + $rr * sin( $a ) );
		}
		return self::stroke( $o );
	}

	/**
	 * One stroke round a circle of $r, a point every $step metres: a way in from $lead metres outside ($lead below 0: begun
	 * in the middle), round to $end degrees (more than 360 runs on, fewer lifts short), the last 60 degrees drifting
	 * $drift metres outward.
	 */
	public static function lap( $r, $lead, $end, $drift = 0.0, $step = 20.0 ) {
		$o = array();
		for ( $x = 0.0; $lead < 0 && $x < $r - 1; $x += $step ) {
			$o[] = array( $x, 0.0 );
		}
		for ( $x = $r + $lead; $lead > 0 && $x > $r + 1; $x -= $step ) {
			$o[] = array( $x, 0.0 );
		}
		for ( $d = 0.0, $by = max( 0.5, rad2deg( $step / $r ) ); $d <= $end + 1e-9; $d += $by ) {
			$rr  = $r + $drift * max( 0.0, ( $d - ( $end - 60 ) ) / 60 );
			$o[] = array( $rr * cos( deg2rad( $d ) ), $rr * sin( deg2rad( $d ) ) );
		}
		return self::stroke( $o );
	}

	/** Two areas circled in one stroke: one of $ra, then $gap metres on, one of $rb. $begin: 'edge' or 'middle'. */
	public static function two( $ra, $gap, $rb, $begin = 'edge', $miss = 0.0 ) {
		$o = array();
		for ( $x = 0.0; 'middle' === $begin && $x < $ra - 1; $x += 20 ) {
			$o[] = array( $x, 0.0 );
		}
		for ( $d = 0; $d <= 360; $d += 3 ) {
			$rr  = $ra + $miss * max( 0.0, ( $d - 300 ) / 60 );
			$o[] = array( $rr * cos( deg2rad( $d ) ), $rr * sin( deg2rad( $d ) ) );
		}
		for ( $x = $ra + $miss + 20; $x < $ra + $gap; $x += 20 ) {
			$o[] = array( $x, 0.0 );
		}
		for ( $d = 180; $d <= 540; $d += 2 ) {
			$o[] = array( $ra + $gap + $rb + $rb * cos( deg2rad( $d ) ), $rb * sin( deg2rad( $d ) ) );
		}
		return self::stroke( $o );
	}

	/** Does the shape hold the point ($east, $north), with the line's own grace? 'big', 'small' or 'shape' for one refused. */
	public static function holds( $shape, $east, $north ) {
		if ( is_wp_error( $shape ) ) {
			return $shape->get_error_code();
		}
		$p = self::at( $east, $north );
		return ZRP_Zones::inside( array( 'poly' => $shape['poly'], 'box' => $shape['box'] ), $p[0], $p[1], ZRP_Zones::EDGE_M );
	}

	/** A zone drawn by $uid: its row for the page. */
	public static function zone( $uid, array $params = array() ) {
		ZDZ_Test_Rpl::be( $uid );
		$r = self::call( 'ZRP_Zones', 'rest_create', $params + array( 'poly' => self::ring(), 'name' => 'Northtown' ) );
		return is_wp_error( $r ) ? $r : $r['zone'];
	}

	/** A proven drop of signs, one at each [ east, north ], by $uid: the drop's id. */
	public static function drop( $uid, array $en, array $log = array() ) {
		$it = ZDZ_Test_Rpl::log( $uid, 'signs', $log );
		foreach ( $en as $p ) {
			$at = self::at( $p[0], $p[1] );
			ZDZ_Test_Rpl::shoot( $uid, $it['id'], 'sign', $at[0], $at[1] );
		}
		ZRP_Zones::flush();
		return $it['id'];
	}

	/** A row as an earlier request left it: written, and not in this request's history. Its id. */
	public static function earlier( $table, array $row ) {
		$watch = $GLOBALS['zdz_test_filters']['query'];
		unset( $GLOBALS['zdz_test_filters']['query'] );
		$ok = $GLOBALS['wpdb']->insert( $table, $row );
		$GLOBALS['zdz_test_filters']['query'] = $watch;
		if ( ! $ok ) {
			throw new RuntimeException( $GLOBALS['wpdb']->last_error );
		}
		return (int) $GLOBALS['wpdb']->insert_id;
	}

	/** A booking of a trailer for $uid, from and to in UTC, at the middle of town: its id. */
	public static function booking( $uid, $trailer, $from, $to, array $more = array() ) {
		$now = ZRP_Mkt::utc();
		return self::earlier( 'wp_zrp_placements', $more + array(
			'kind'       => 'trailer',
			'trailer'    => $trailer,
			'user_id'    => $uid,
			'state'      => 'planned',
			'promoting'  => 'Lamp repair',
			'plan_at'    => $from,
			'plan_due'   => $to,
			'plan_lat'   => self::LAT,
			'plan_lng'   => self::LNG,
			'plan_where' => 'Example Pkwy & Model Rd',
			'plan_jur'   => 'EX',
			'plan_city'  => 'Exampleton',
			'plan_hours' => 48,
			'booked_by'  => $uid,
			'booked_at'  => $now,
			'created_at' => $now,
			'updated_at' => $now,
		) );
	}

	/**
	 * A drop of signs booked for $uid, Tuesday at nine for four weeks, as Do it writes it: its id. $pins: [ east, north ] each,
	 * and with it 'home' (a Project's id: a customer's home), 'key' (Jobs' name for that home), 'days', 'where'.
	 */
	public static function pins( $uid, array $pins, array $more = array() ) {
		$now = ZRP_Mkt::utc();
		$id  = self::booking( $uid, '', '2026-01-06 09:00:00', '2026-02-03 09:00:00', $more + array( 'kind' => 'signs', 'design' => 'corner', 'plan_where' => 'Example Rd & Model Pkwy', 'plan_near' => 'signs', 'plan_hours' => 672 ) );
		foreach ( array_values( $pins ) as $i => $p ) {
			$at   = self::at( $p[0], $p[1] );
			$home = (string) ( $p['home'] ?? '' );
			self::earlier( 'wp_zrp_signs', array(
				'placement_id' => $id,
				'n'            => $i + 1,
				'user_id'      => $uid,
				'state'        => 'planned',
				'promoting'    => 'Lamp repair',
				'design'       => $more['design'] ?? 'corner',
				'plan_lat'     => round( $at[0], 7 ),
				'plan_lng'     => round( $at[1], 7 ),
				'plan_where'   => $p['where'] ?? ( '' !== $home ? 'Near Sample Ave' : 'Example Rd & Model Pkwy' ),
				'plan_jur'     => 'EX',
				'plan_city'    => 'Exampleton',
				'plan_days'    => $p['days'] ?? 28,
				'created_at'   => $now,
				'updated_at'   => $now,
			) + ( '' !== $home ? array( 'plan_kind' => 'home', 'plan_home' => ZRP_Sign_Homes::key( $p['key'] ?? 'p:' . $home ), 'plan_project' => $home, 'home_project' => $home, 'at_home' => 1, 'home_by' => 'pin' ) : array() ) );
		}
		return $id;
	}

	/** A drop's signs and pins as the table holds them, by number. */
	public static function signs( $pid ) { return array_column( ZRP_Mkt::signs_of( $pid, true ), null, 'n' ); }

	/** A drop started now by $uid, the camera open for it or not. */
	public static function started( $uid, $pid, $camera = false ) {
		ZDZ_Test_Rpl::be( $uid );
		return self::press( 'rest_drop', array( 'id' => $pid, 'camera' => $camera ? 1 : 0 ) );
	}

	/** Jobs is on the site: it takes homeowners' answers, and says how many homes it finished near a corner when $counts is set. */
	public static function jobs() {
		ZDZ_Test_Rpl::filter( 'zjob_sign_home_answer', function ( $x, $a ) {
			self::$told[] = $a;
			return self::$says ? call_user_func( self::$says, $a ) : array( 'ok' => true, 'note_id' => 'check' === $a['answer'] ? 0 : count( self::$told ) );
		} );
		ZDZ_Test_Rpl::filter( 'zjob_sign_home_counts', function ( $x, $a ) {
			self::$asked['counts'][] = $a;
			return self::$counts ? array( 'success' => true, 'counts' => array_map( function ( $p ) { return call_user_func( self::$counts, $p['lat'], $p['lng'] ); }, $a['points'] ), 'radius_m' => 400, 'days' => 90 ) : array( 'success' => false, 'error' => 'unread' );
		} );
	}

	/** They said yes, or They said no, on a drop's pin number $n, as the person signed in. */
	public static function said( $pid, $n, $answer ) { return self::press( 'rest_answer', array( 'id' => self::signs( $pid )[ $n ]['id'], 'answer' => $answer ), 'ZRP_Sign_Homes' ); }

	/** A home Jobs offers, at ($east, $north), finished on a day: its row as jobs.sign_homes answers it. */
	public static function home( $project, $east, $north, $finished = '2025-11-10', array $more = array() ) {
		$at = self::at( $east, $north );
		return $more + array( 'key' => 'p:' . $project, 'project_id' => $project, 'home' => 'p:' . $project, 'lat' => round( $at[0], 7 ), 'lng' => round( $at[1], 7 ), 'street' => 'Sample Ave', 'finished' => $finished );
	}

	/* ── the town ── */

	private static function road( $id, $name, $from, $to, array $a, array $b, $kind, $homes = 0, $left = 'EX', $right = 'EX' ) {
		return array( 'id' => $id, 'name' => $name, 'key' => zrp_street_key( $name ), 'path' => self::stroke( array( $a, $b ) ), 'fnode' => $from, 'tnode' => $to, 'kind' => $kind, 'busy' => 'major' === $kind, 'major' => 'major' === $kind, 'homes' => $homes, 'subdivision' => $homes ? $id : 0, 'left_jurisdiction' => $left, 'right_jurisdiction' => $right, 'speed' => 25 );
	}

	/** Every road of the town. */
	public static function roads() {
		return array(
			self::road( 1, 'Model Pkwy', 101, 1, array( -1500, 0 ), array( 0, 0 ), 'major' ),
			self::road( 2, 'Model Pkwy', 1, 2, array( 0, 0 ), array( 1000, 0 ), 'major' ),
			self::road( 3, 'Model Pkwy', 2, 3, array( 1000, 0 ), array( 2600, 0 ), 'major' ),
			self::road( 4, 'Model Pkwy', 3, 102, array( 2600, 0 ), array( 4000, 0 ), 'major' ),
			self::road( 11, 'Example Rd', 1, 11, array( 0, 0 ), array( 0, 200 ), 'collector' ),
			self::road( 12, 'Example Rd', 11, 12, array( 0, 200 ), array( 0, 400 ), 'collector' ),
			self::road( 13, 'Example Rd', 12, 13, array( 0, 400 ), array( 0, 600 ), 'collector' ),
			self::road( 14, 'First Ct', 11, 14, array( 0, 200 ), array( 120, 200 ), 'local', 60 ),
			self::road( 15, 'Second Ct', 12, 15, array( 0, 400 ), array( 120, 400 ), 'local', 60 ),
			self::road( 16, 'Third Ct', 13, 16, array( 0, 600 ), array( 120, 600 ), 'local', 100 ),
			self::road( 21, 'Sample Way', 2, 21, array( 1000, 0 ), array( 1000, 300 ), 'collector', 0, 'ST', 'NT' ),
			self::road( 22, 'Fourth Ct', 21, 22, array( 1000, 300 ), array( 1120, 300 ), 'local', 120, 'NT', 'NT' ),
			self::road( 31, 'Quarry Ln', 3, 31, array( 2600, 0 ), array( 2600, 300 ), 'collector' ),
			self::road( 32, 'Fifth Ct', 31, 32, array( 2600, 300 ), array( 2720, 300 ), 'local', 80 ),
		);
	}

	/** The town, with the apps a search asks: the ranker, the roads, the survey, the hangers' streets and Jobs; $without: verbs that are not there. */
	public static function town( array $without = array(), array $hung = array() ) {
		$GLOBALS['zdz_test_options']['zrp_jurisdictions'] = array(
			'EX' => array( 'name' => 'Exampleton', 'search' => 'Town of Exampleton' ),
			'NT' => array( 'name' => 'Northtown', 'search' => 'City of Northtown' ),
			'ST' => array( 'name' => 'Sampletown', 'search' => 'Village of Sampletown' ),
		);
		$GLOBALS['zdz_test_options']['zrp_school_layer'] = array( 'label' => 'Example school map', 'url' => 'https://maps.example.com/schools/query', 'fields' => array( 'name' => 'NAME', 'kind' => 'KIND' ), 'kinds' => array( 'E' => 'elementary' ) );
		ZDZ_Outbound::$transport = function () {
			$f = array_map( function ( $s ) { $at = self::at( $s[1], $s[2] ); return array( 'attributes' => array( 'NAME' => $s[0], 'KIND' => 'E' ), 'geometry' => array( 'x' => $at[1], 'y' => $at[0] ) ); }, self::$schools );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'features' => $f ) ) );
		};
		$row   = function ( $name, $east ) {
			$at = self::at( $east, 400 );
			return array( 'name' => $name, 'town' => 'Exampleton', 'zip' => '00001', 'lat' => $at[0], 'lon' => $at[1], 'mix' => 60, 'ingredients' => array( 'owners' => array( 'value' => 72, 'score' => 60 ) ) );
		};
		$verbs = array(
			ZRP_Plan::rank_verb()      => function () use ( $row ) { return array( 'rows' => array( $row( 'Model Estates', 500 ), $row( 'Quarry End', 2700 ) ), 'ingredients' => array( 'owners' => array( 'label' => 'Owner-occupied' ) ) ); },
			'doorhangers.area_roads'   => function ( $a ) {
				$b  = $a['envelope'];
				$in = array_values( array_filter( self::roads(), function ( $r ) use ( $b ) { return (bool) array_filter( $r['path'], function ( $p ) use ( $b ) { return $p[0] >= $b['ymin'] && $p[0] <= $b['ymax'] && $p[1] >= $b['xmin'] && $p[1] <= $b['xmax']; } ); } ) );
				return array( 'segments' => $in, 'counts' => array( 'homes' => array_sum( array_column( $in, 'homes' ) ) ), 'truncated' => false );
			},
			'routeplanner.street_tags' => function () { return array( 'streets' => array() ); },
			'doorhangers.hung_streets' => function () use ( $hung ) { return array( 'rows' => $hung ); },
			ZRP_Sign_Homes::VERB       => function ( $a ) {
				if ( count( $a['points'] ) > 24 || $a['m'] < 1 || $a['m'] > 400 ) {   // what Jobs refuses to look at
					return array( 'success' => false );
				}
				$near = function ( $h ) use ( $a ) { return (bool) array_filter( $a['points'], function ( $p ) use ( $h, $a ) { return ZRP_Mkt::dist( $p['lat'], $p['lng'], $h['lat'], $h['lng'] ) <= $a['m']; } ); };
				return array( 'homes' => array_values( array_filter( self::$homes, $near ) ), 'cut' => self::$cut );
			},
		);
		$verbs = array_diff_key( $verbs, array_flip( $without ) );
		ZDZ_Test_Rpl::filter( 'zdz_register_capabilities', function () use ( $verbs ) {
			$out = array();
			foreach ( $verbs as $name => $fn ) {
				$out[ $name ] = array( 'verb' => $name, 'tier' => 'viewer', 'side_effect' => false, 'needs_app' => false, 'callback' => function ( $a ) use ( $name, $fn ) {
					self::$asked[ $name ][] = $a;
					return $fn( $a ) + array( 'success' => true, 'verb' => $name );
				} );
			}
			return $out;
		} );
		ZDZ_Capabilities::flush();
	}

	/** What a place's rules say, written by the owner. */
	public static function rule( $jur, array $values = array() ) {
		$ok = ZRP_Sign_Rules::set_person( $jur, self::OWNER, $values + array( 'corner' => 'allowed', 'home' => 'allowed', 'section' => 'Section 1.10', 'url' => 'https://www.exampleton.gov/code' ) );
		if ( true !== $ok ) {
			throw new RuntimeException( $ok->get_error_message() );
		}
	}

	/** Place yard signs as the page does it, by $uid: asked, each area read, picked. The pick's answer with the search's id ('ask') and its first answer ('search'); or the error. */
	public static function find( $uid, array $params = array() ) {
		ZDZ_Test_Rpl::be( $uid );
		$a = self::call( 'ZRP_Sign_Find', 'rest_ask', $params );
		if ( is_wp_error( $a ) ) {
			return $a;
		}
		foreach ( $a['areas'] as $area ) {
			$r = self::call( 'ZRP_Trailer', 'rest_area', array( 'ask' => $a['ask'], 'key' => $area['key'] ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		$p = self::pick( $a['ask'] );
		return is_wp_error( $p ) ? $p : $p + array( 'ask' => $a['ask'], 'search' => $a );
	}

	public static function pick( $ask ) {
		ZRP_Sign_Find::$ours = null;
		return self::call( 'ZRP_Sign_Find', 'rest_pick', array( 'ask' => $ask ) );
	}

	/** Do it, for a pick's own pins and homes (or the ids given). */
	public static function book( array $pick, array $params = array() ) {
		return self::press( 'rest_book', $params + array( 'ask' => $pick['ask'], 'pins' => array_column( array_merge( $pick['pins'], $pick['homes'] ), 'id' ) ), 'ZRP_Sign_Find' );
	}

	/** A route of the bookings, inside its history as the app wraps it, as the person signed in. */
	public static function press( $cb, array $params = array(), $class = 'ZRP_Book' ) {
		$r = call_user_func( ZRP_Events::wrap( array( $class, $cb ) ), new ZDZ_Test_Rpl_Request( $params ) );
		return is_wp_error( $r ) ? $r : $r->get_data();
	}

	/** A trailer parked and proven at ($east, $north): the log's id. */
	public static function parked( $uid, $east, $north, array $log = array() ) {
		$it = ZDZ_Test_Rpl::log( $uid, 'trailer', $log );
		$at = self::at( $east, $north );
		ZDZ_Test_Rpl::shoot( $uid, $it['id'], 'trailer_start', $at[0], $at[1] );
		ZRP_Zones::flush();
		return $it['id'];
	}
}
