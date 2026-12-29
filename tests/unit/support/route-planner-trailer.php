<?php
/**
 * A small county for the tests of "Park the trailer", on top of the site in route-planner-logs.php.
 *
 * Model Rd, a major road, runs west to east along 40.0 N. Neighbourhoods open onto it, each by one street running north:
 *
 *   A   Example Pkwy (101 to 106): five courts of 60 homes, five subdivisions. All in Exampleton (EX).
 *   A2  Quarry Ln (201), 510 m west of A: 120 homes.
 *   B   Sample Way (301, 302): courts of 80 and 120 homes; Example Elementary stands by its entrance. Exampleton.
 *   C   Test Ave (401, 402): 160 homes. Drawn northward, Sampletown (ST) on its left, Northtown (NT) on its right.
 *   D   Spare Blvd (451), 900 m east of C: 100 homes. Exampleton.
 *
 * The verbs answer as the apps do, from this map; $asked keeps what each was asked. The forecast is calm but for the days in
 * $gusts. The Ai router answers from a list ($router->script) and keeps every call.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/route-planner-logs.php';

if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $len = 12, $special = true, $extra = false ) { return substr( str_repeat( md5( (string) mt_rand() ), 3 ), 0, (int) $len ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}

$zdz_rpt_root = dirname( __DIR__, 3 );
foreach ( array( '/zorderz/inc/class-zdz-outbound.php', '/zorderz/inc/class-zdz-model-registry.php', '/zorderz/inc/class-zdz-core-llm.php', '/zorderz-apps/apps/doorhangers/includes/class-zdh-geo.php', '/zorderz-apps/apps/doorhangers/includes/class-zdh-walk-rules.php' ) as $zdz_rpt_file ) {
	require_once $zdz_rpt_root . $zdz_rpt_file;
}
unset( $zdz_rpt_root, $zdz_rpt_file );

/** The Ai router, answering from a list: each call takes the next answer; every call is kept. */
class ZDZ_Test_Rpt_Router {
	public $script = array();
	public $calls  = array();
	public function handle( $role, array $req, array $ctx = array() ) {
		$this->calls[] = array( 'role' => $role, 'req' => $req, 'ctx' => $ctx );
		$a = array_shift( $this->script );
		$a = is_callable( $a ) ? $a( $role, $req, $ctx ) : $a;
		return null === $a ? new WP_Error( 'zdz_llm_empty', 'nothing left to say' ) : $a;
	}
}

/** The reader of rules, saying which places it asked cron to read. The same rows as the app's own. */
class ZDZ_Test_Rpt_Rules extends ZRP_Rules {
	public static $asked = array();
	protected static function schedule( $jur ) { self::$asked[] = (string) $jur; }
}

class ZDZ_Test_Rpt {

	const LAT    = 40.0;
	const AT     = array( 'A' => -90.0, 'A2' => -90.006, 'B' => -89.95, 'C' => -89.9, 'D' => -89.8894 );
	const LAYER  = array( 'label' => 'Example school map', 'url' => 'https://maps.example.com/arcgis/rest/services/Schools/MapServer/0/query', 'fields' => array( 'name' => 'SCHNAME', 'short_name' => 'SHORT', 'kind' => 'TYP' ), 'kinds' => array( 'EL' => 'elementary', 'PR' => 'private' ) );
	const T      = 'wp_zrp_trailer_rules';

	/** @var ZDZ_Test_Rpt_Router */
	public static $router;
	public static $asked   = array();   // verb => what it was asked, in order
	public static $gusts   = array();   // Y-m-d => mph, all day; 10 where a day is not here
	public static $schools = array();   // features as the school map answers them; null: it is down
	public static $posted  = array();   // what the school map was asked
	public static $hung    = array();   // rows of doorhangers.hung_streets
	public static $tags    = array();   // rows of routeplanner.street_tags
	public static $rank    = null;      // the ranker's answer in place of the usual one

	/** Y-m-d, $n days from today. */
	public static function day( $n ) { return gmdate( 'Y-m-d', strtotime( gmdate( 'Y-m-d' ) . ' 12:00:00 UTC' ) + $n * 86400 ); }
	public static function weekday( $ymd ) { return (int) gmdate( 'w', strtotime( $ymd . ' 12:00:00 UTC' ) ); }

	/** Days from today to the next such weekday after $after. */
	public static function next( $weekday, $after = 0 ) {
		for ( $i = $after + 1; self::weekday( self::day( $i ) ) !== $weekday; $i++ ) {
			continue;
		}
		return $i;
	}

	public static function open() {
		ZDZ_Test_Rpl::open( gmdate( 'Y-m-d H:i:s' ) );
		$o = &$GLOBALS['zdz_test_options'];
		$o['zrp_jurisdictions'] = array(
			'EX' => array( 'name' => 'Exampleton', 'search' => 'Town of Exampleton', 'places' => array( 'Old Town' ) ),
			'NT' => array( 'name' => 'Northtown', 'search' => 'City of Northtown' ),
			'ST' => array( 'name' => 'Sampletown', 'search' => 'Village of Sampletown', 'hosts' => array( 'rules.example.org' ) ),
		);
		$o['zrp_school_layer']        = self::LAYER;
		$o['zdz_model_slot_llm_primary'] = 'example-large-1';
		$o['zdz_llm_budgets']         = array( 'app' => 10, 'all' => 12 );
		$o['zrp_settings']['trailer_read_rules'] = 1;
		self::$asked   = array();
		self::$gusts   = array();
		self::$posted  = array();
		self::$hung    = array();
		self::$tags    = array();
		self::$rank    = null;
		self::$schools = array(
			self::school( 'EXAMPLE ELEMENTARY', 'EL', 40.0004, self::AT['B'] + 0.0005 ),
			self::school( 'Example Private Prep', 'PR', 40.0085, self::AT['B'] ),
			self::school( 'Example Virtual Academy', 'EL', 40.0005, self::AT['B'] ),
			self::school( 'School Bus Yard', 'ZZ', 40.0005, self::AT['B'] ),
		);
		self::$router  = new ZDZ_Test_Rpt_Router();
		ZDZ_Test_Rpt_Rules::$asked = array();
		ZDZ_Core_LLM::set_instance( self::$router );
		ZDZ_Outbound::$transport = array( __CLASS__, 'answer' );
		self::verbs();
		self::forecast();
	}

	public static function close() {
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_Outbound::$transport = null;
		ZDZ_Test_Rpl::close();
	}

	private static function school( $name, $kind, $lat, $lng ) { return array( 'attributes' => array( 'SCHNAME' => $name, 'SHORT' => '', 'TYP' => $kind ), 'geometry' => array( 'x' => $lng, 'y' => $lat ) ); }

	/** The school map. */
	public static function answer( $how, $method, $url, $args ) {
		self::$posted[] = array( $method, $url, $args['body'] );
		if ( null === self::$schools ) {
			return new WP_Error( 'http', 'timed out' );
		}
		$box  = json_decode( $args['body']['geometry'] ?? 'null', true );
		$here = array_values( array_filter( self::$schools, function ( $f ) use ( $box ) { return ! $box || ( $f['geometry']['x'] >= $box['xmin'] && $f['geometry']['x'] <= $box['xmax'] && $f['geometry']['y'] >= $box['ymin'] && $f['geometry']['y'] <= $box['ymax'] ); } ) );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'features' => $here ) ) );
	}

	/* ── the roads ── */

	public static function seg( $id, $name, $f, $t, array $a, array $b, $kind, $homes = 0, array $more = array() ) {
		return $more + array( 'id' => $id, 'name' => $name, 'key' => strtolower( $name ), 'path' => array( $a, $b ), 'fnode' => $f, 'tnode' => $t, 'kind' => $kind, 'busy' => 'major' === $kind, 'homes' => $homes, 'subdivision' => 0, 'left_jurisdiction' => 'EX', 'right_jurisdiction' => 'EX', 'speed' => 25 );
	}

	/** Every road of the county. */
	public static function roads() {
		$at  = self::AT;
		$n   = function ( $i ) { return round( self::LAT + 0.001 * $i, 6 ); };
		$out = array(
			self::seg( 1, 'Model Rd', 3, 2, array( 40.0, -90.012 ), array( 40.0, $at['A2'] ), 'major' ),
			self::seg( 2, 'Model Rd', 2, 1, array( 40.0, $at['A2'] ), array( 40.0, $at['A'] ), 'major' ),
			self::seg( 3, 'Model Rd', 1, 4, array( 40.0, $at['A'] ), array( 40.0, -89.99 ), 'major' ),
			self::seg( 4, 'Model Rd', 41, 40, array( 40.0, -89.96 ), array( 40.0, $at['B'] ), 'major' ),
			self::seg( 5, 'Model Rd', 40, 42, array( 40.0, $at['B'] ), array( 40.0, -89.94 ), 'major' ),
			self::seg( 6, 'Model Rd', 51, 50, array( 40.0, -89.91 ), array( 40.0, $at['C'] ), 'major' ),
			self::seg( 7, 'Model Rd', 50, 60, array( 40.0, $at['C'] ), array( 40.0, $at['D'] ), 'major' ),
			self::seg( 8, 'Model Rd', 60, 61, array( 40.0, $at['D'] ), array( 40.0, -89.88 ), 'major' ),
			self::seg( 201, 'Quarry Ln', 2, 31, array( 40.0, $at['A2'] ), array( $n( 1 ), $at['A2'] ), 'collector' ),
			self::seg( 251, 'Kiln Ct', 31, 32, array( $n( 1 ), $at['A2'] ), array( $n( 1 ), $at['A2'] + 0.001 ), 'local', 120, array( 'subdivision' => 506 ) ),
			self::seg( 301, 'Sample Way', 40, 43, array( 40.0, $at['B'] ), array( $n( 1 ), $at['B'] ), 'collector' ),
			self::seg( 302, 'Sample Way', 43, 44, array( $n( 1 ), $at['B'] ), array( $n( 2 ), $at['B'] ), 'collector' ),
			self::seg( 351, 'Sixth Ct', 43, 45, array( $n( 1 ), $at['B'] ), array( $n( 1 ), $at['B'] + 0.001 ), 'local', 80, array( 'subdivision' => 507 ) ),
			self::seg( 352, 'Seventh Ct', 44, 46, array( $n( 2 ), $at['B'] ), array( $n( 2 ), $at['B'] + 0.001 ), 'local', 120, array( 'subdivision' => 507 ) ),
			self::seg( 401, 'Test Ave', 50, 53, array( 40.0, $at['C'] ), array( $n( 1.2 ), $at['C'] ), 'collector', 0, array( 'left_jurisdiction' => 'ST', 'right_jurisdiction' => 'NT' ) ),
			self::seg( 402, 'Test Ave', 53, 54, array( $n( 1.2 ), $at['C'] ), array( $n( 2.4 ), $at['C'] ), 'collector', 0, array( 'left_jurisdiction' => 'ST', 'right_jurisdiction' => 'NT' ) ),
			self::seg( 451, 'Spare Blvd', 60, 63, array( 40.0, $at['D'] ), array( $n( 1 ), $at['D'] ), 'collector' ),
			self::seg( 452, 'Spare Ct', 63, 64, array( $n( 1 ), $at['D'] ), array( $n( 1 ), $at['D'] + 0.001 ), 'local', 100 ),
			self::seg( 453, 'Eighth Ct', 54, 55, array( $n( 2.4 ), $at['C'] ), array( $n( 2.4 ), $at['C'] + 0.001 ), 'local', 160, array( 'left_jurisdiction' => 'NT', 'right_jurisdiction' => 'NT' ) ),
		);
		for ( $i = 1; $i <= 6; $i++ ) {
			$out[] = self::seg( 100 + $i, 'Example Pkwy', 1 === $i ? 1 : 9 + $i, 10 + $i, array( $n( $i - 1 ), $at['A'] ), array( $n( $i ), $at['A'] ), 'collector' );
		}
		foreach ( array( 1 => 'First Ct', 'Second Ct', 'Third Ct', 'Fourth Ct', 'Fifth Ct' ) as $i => $name ) {
			$out[] = self::seg( 150 + $i, $name, 10 + $i, 20 + $i, array( $n( $i ), $at['A'] ), array( $n( $i ), $at['A'] + 0.001 ), 'local', 60, array( 'subdivision' => 500 + $i ) );
		}
		return $out;
	}

	/** The box of an area around one entrance, as a search makes it. */
	public static function box( $where ) {
		$c = array( 40.004, self::AT[ $where ] + 0.002 );
		$w = ZRP_Trailer::half_lng( $c[0] );
		return array( 'xmin' => round( $c[1] - $w, 6 ), 'ymin' => round( $c[0] - ZRP_Trailer::HALF_LAT, 6 ), 'xmax' => round( $c[1] + $w, 6 ), 'ymax' => round( $c[0] + ZRP_Trailer::HALF_LAT, 6 ) );
	}

	/** The roads of a box, as doorhangers.area_roads sends them. */
	public static function roads_in( array $box ) {
		return array_values( array_filter( self::roads(), function ( $s ) use ( $box ) {
			foreach ( $s['path'] as $p ) {
				if ( $p[0] >= $box['ymin'] && $p[0] <= $box['ymax'] && $p[1] >= $box['xmin'] && $p[1] <= $box['xmax'] ) {
					return true;
				}
			}
			return false;
		} ) );
	}

	/* ── the other apps ── */

	private static function verbs() {
		$verb = function ( $name, callable $fn ) {
			return array( 'verb' => $name, 'tier' => 'staff', 'side_effect' => false, 'needs_app' => false, 'callback' => function ( $a ) use ( $name, $fn ) {
				self::$asked[ $name ][] = array_diff_key( $a, array( 'user_id' => 1, 'is_kiosk' => 1 ) );
				return $fn( $a ) + array( 'success' => true, 'verb' => $name );
			} );
		};
		$rows = array();
		foreach ( array( 'A' => 'Example Heights', 'B' => 'Sample Park', 'A2' => 'Quarry End', 'C' => 'Test Meadows' ) as $k => $name ) {
			$rows[] = array( 'name' => $name, 'town' => 'C' === $k ? 'Northtown' : 'Exampleton', 'zip' => '00001', 'lat' => 40.004, 'lon' => self::AT[ $k ] + 0.002, 'mix' => 60, 'ingredients' => array( 'owners' => array( 'value' => 72, 'score' => 70 ), 'older_homes' => array( 'value' => 0.41, 'score' => 50 ) ) );
		}
		$meta  = array( 'owners' => array( 'label' => 'Owner-occupied', 'unit' => '% of the homes', 'zip_wide' => true ), 'older_homes' => array( 'label' => 'Older homes', 'unit' => '% built before 1980', 'zip_wide' => true ) );
		$verbs = array(
			$verb( 'charts.prospect', function () use ( $rows, $meta ) { return is_array( self::$rank ) ? self::$rank : array( 'rows' => $rows, 'ingredients' => $meta ); } ),
			$verb( 'doorhangers.area_roads', function ( $a ) {
				$segs = self::roads_in( $a['envelope'] );
				return $segs ? array( 'segments' => $segs, 'counts' => array( 'homes' => array_sum( array_column( $segs, 'homes' ) ) ), 'truncated' => false, 'source' => 'region' ) : array( 'success' => false, 'error' => 'no_roads', 'message' => 'The map has no roads in that box.' );
			} ),
			$verb( 'routeplanner.street_tags', function () { return array( 'streets' => self::$tags ); } ),
			$verb( 'doorhangers.hung_streets', function () { return array( 'rows' => self::$hung ); } ),
		);
		ZDZ_Test_Rpl::filter( 'zdz_register_capabilities', function () use ( $verbs ) { return array_column( $verbs, null, 'verb' ); } );
		ZDZ_Capabilities::flush();
	}

	/** A verb is not on the site. */
	public static function without( $verb ) {
		$all = $GLOBALS['zdz_test_filters']['zdz_register_capabilities'];
		ZDZ_Test_Rpl::filter( 'zdz_register_capabilities', function ( $x ) use ( $all, $verb ) { return array_diff_key( $all( $x ), array( $verb => 1 ) ); } );
		ZDZ_Capabilities::flush();
	}

	/** Sixteen days, hour by hour, as the weather service gives them. */
	public static function om() {
		$t = array();
		$g = array();
		$d = array();
		for ( $i = 0; $i < 16; $i++ ) {
			$d[] = self::day( $i );
			for ( $h = 0; $h < 24; $h++ ) {
				$t[] = self::day( $i ) . sprintf( 'T%02d:00', $h );
				$g[] = self::$gusts[ self::day( $i ) ] ?? 10;
			}
		}
		return array( 'hourly' => array( 'time' => $t, 'wind_gusts_10m' => $g ), 'daily' => array( 'time' => $d ), 'tz' => 'UTC' );
	}

	/** The forecast kept for every area, as it is now; null: the service does not answer and nothing was kept. */
	public static function forecast( $om = false ) {
		$om = false === $om ? self::om() : $om;
		foreach ( array( 'A', 'B', 'C', 'A2' ) as $k ) {
			$key = 'zrp_wx_' . md5( ZRP_Weather::cell( 40.004, self::AT[ $k ] + 0.002 ) );
			unset( $GLOBALS['zdz_test_transients'][ $key ] );
			if ( null !== $om ) {
				$GLOBALS['zdz_test_transients'][ $key ] = $om;
			}
		}
		if ( null === $om ) {
			$GLOBALS['zdz_test_transients']['zrp_wx_down'] = 'unreachable';
		}
	}

	/* ── what a reading of a place's rules gives ── */

	const TEXT = 'Town of Exampleton Municipal Code. Section 45.21 makes it unlawful to park a trailer that has no motor on a public street between 1:00 a.m. and 5:00 a.m., or within 60 feet of an intersection at any time. Section 45.22 limits parking on a street to 72 hours. No mobile billboard ordinance was found; chapters searched: Title 4 (Traffic and Vehicles), Title 11 (Signs). Section 117.05 governs temporary signs on private property.';
	const PAGE = 'https://www.exampleton.gov/code/title4.pdf';

	public static function cites() { return array( array( 'url' => self::PAGE, 'title' => 'Exampleton Code, Title 4' ), array( 'url' => 'https://library.municode.com/xx/exampleton/title11', 'title' => 'Exampleton Code, Title 11' ) ); }

	/** One answer of the fixed shape: its section, its page's number, and what it says. */
	public static function says( $section, $source, array $more ) { return $more + array( 'section' => $section, 'source' => $source, 'quote' => '', 'conflict' => false ); }

	/** The table the second call makes of TEXT, with parts of it changed. */
	public static function shape( array $over = array() ) {
		return $over + array(
			'street'      => self::says( 'Section 45.21', 1, array( 'verdict' => 'allowed', 'says' => 'Trailers may park on a street, not from 1 to 5 and not within 60 feet of an intersection.' ) ),
			'max_hours'   => self::says( 'Section 45.22', 1, array( 'value' => 72 ) ),
			'overnight'   => self::says( 'Section 45.21', 1, array( 'verdict' => 'not_allowed', 'from' => '1:00', 'to' => '5:00', 'quote' => 'between 1:00 a.m. and 5:00 a.m.' ) ),
			'corner_ft'   => self::says( 'Section 45.21', 1, array( 'value' => 60 ) ),
			'private_lot' => self::says( 'Section 117.05', 2, array( 'verdict' => 'unclear' ) ),
			'searched'    => array( 'Title 4 (Traffic and Vehicles)', 'Title 11 (Signs)' ),
			'amended'     => false,
		);
	}

	/** The two calls of one reading. */
	public static function answers( array $over = array(), $text = self::TEXT, $cites = null ) {
		$x = self::shape( $over );
		return array( array( 'text' => $text, 'citations' => $cites ?? self::cites(), 'stop' => 'end_turn' ), array( 'text' => json_encode( $x ), 'json' => $x, 'citations' => array(), 'stop' => 'end_turn' ) );
	}

	/** A place's rules as read and checked, saved. */
	public static function read( $jur, array $over = array(), $text = self::TEXT, $cites = null ) {
		$GLOBALS['wpdb']->elsewhere( 'INSERT OR IGNORE INTO ' . self::T . " (jur, status, queued_at) VALUES ('$jur', 'queued', '" . ZRP_Rules::now() . "')" );
		ZRP_Rules::save_reading( $jur, ZRP_Rules::check( self::shape( $over ), $text, $cites ?? self::cites(), $jur ) );
		return ZRP_Rules::effective( $jur );
	}

	/** A field of a place's row, moved $seconds into the past. */
	public static function aged( $jur, $field, $seconds ) { $GLOBALS['wpdb']->elsewhere( 'UPDATE ' . self::T . " SET $field = '" . gmdate( 'Y-m-d H:i:s', time() - $seconds ) . "' WHERE jur = '$jur'" ); }
	public static function put( $jur, $set ) { $GLOBALS['wpdb']->elsewhere( 'UPDATE ' . self::T . " SET $set WHERE jur = '$jur'" ); }

	/* ── the routes ── */

	/** A route's answer: its data, or its WP_Error. */
	public static function call( $route, array $params = array() ) {
		$r = call_user_func( array( 'ZRP_Trailer', 'rest_' . $route ), new WP_REST_Request( $params ) );
		return is_wp_error( $r ) ? $r : $r->get_data();
	}

	/** The whole search: ask, every area, pick. [ ask, pick ]. */
	public static function search( array $params = array() ) {
		$a = self::call( 'ask', $params );
		if ( is_wp_error( $a ) ) {
			return array( $a, $a );
		}
		foreach ( $a['areas'] as $area ) {
			self::call( 'area', array( 'ask' => $a['ask'], 'key' => $area['key'] ) );
		}
		return array( $a, self::call( 'pick', array( 'ask' => $a['ask'] ) ) );
	}
}
