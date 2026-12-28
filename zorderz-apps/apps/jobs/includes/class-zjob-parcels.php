<?php
/**
 * ZJOB_Parcels — the property lots: which house's lot a photo stands in.
 *
 * An address's point on the map is worked out along the street, so it stands in front of the house, in the road or before
 * the wrong one often enough that the distance to it cannot tell two neighbours apart. A phone's fix is a few metres to a
 * few tens of metres off. A property lot's outline can tell: a photo well inside one lot, and one only, is of that lot's
 * house (locate(): at least EDGE_MIN_M and ACC_FACTOR times its stated error from every edge, NO_ACC_M with none).
 *
 * OPTIONAL. Many regions publish their lots as a map layer (an ArcGIS feature layer). The business names its region's in
 * the option `zjob_property_lots` (Settings → Zorderz Jobs, or territories.yml `property_lots`; filter
 * `zjob_property_lots`):
 *     { label, url: "https://…/query",
 *       fields: { lot, number, street, and optionally fraction, direction, suffix, postcode, units, order },
 *       bbox: [ south, north, west, east ], street_types: { their spelling: the usual one } }
 * With none set, available() is false, nothing is asked, and photos are told apart by time and distance alone.
 *
 * WHAT IS ASKED. Only a box of coordinates: no name, address or customer leaves the site. The lots of one cell of the map
 * (CELL degrees square) are read at a time and kept KEEP_DAYS. A cell that was not answered is asked again after RETRY_S.
 * One press reads at most MAX_FETCH boxes (MAX_BOX cells a side, up to MAX_PAGES pages each) and waits DEADLINE seconds
 * in all, so nobody waits long on somebody else's service. A lot the layer no longer has is dropped when a read covers it.
 *
 * It decides nothing about who sees a photo: it says which lot a point is in. ZJOB_Photo_Match and ZJOB_Photo_Places ask.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Parcels {

	const OPTION      = 'zjob_property_lots';
	const OPT_READY   = 'zjob_parcels_ready';
	const OPT_EMPTY   = 'zjob_parcels_empty_at';
	const CELL        = 0.002;    // degrees: a cell is about 220 m from north to south
	const KEEP_DAYS   = 180;      // lots change rarely
	const RETRY_S     = 3600;     // a cell the layer did not answer
	const CUT_RETRY_S = 86400;    // a cell with more lots than MAX_PAGES pages
	const MAX_FETCH   = 4;        // boxes read in one press
	const MAX_BOX     = 3;        // cells a side in one box
	const TIMEOUT     = 4;        // seconds for one request
	const DEADLINE    = 8;        // seconds in all for one press
	const MAX_PAGES   = 3;
	const EDGE_MIN_M  = 3.0;      // closer than this to a lot's edge is not "in" it
	const ACC_FACTOR  = 1.5;      // nor closer than this times the photo's stated error
	const NO_ACC_M    = 8.0;      // nor, with no stated error, closer than this
	const M_PER_DEG   = 111320.0;

	/** What a layer may be asked for: our name for a field => is it needed? */
	const FIELDS = array( 'lot' => true, 'number' => true, 'street' => true, 'fraction' => false, 'direction' => false, 'suffix' => false, 'postcode' => false, 'units' => false, 'order' => false );

	/** What a layer may call a field. */
	const FIELD_NAME = '/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/';

	/** Other spellings of common street types. A region's own come from its configuration. */
	const TYPES = array( 'av' => 'ave', 'avn' => 'ave', 'blv' => 'blvd', 'boul' => 'blvd', 'circ' => 'cir', 'crt' => 'ct', 'drv' => 'dr', 'hiway' => 'hwy', 'hway' => 'hwy',
		'parkwy' => 'pkwy', 'pkway' => 'pkwy', 'pky' => 'pkwy', 'str' => 'st', 'terr' => 'ter', 'wy' => 'way' );

	/** Words that say what kind of street it is, besides those ZJOB_Repair_Log::SUFFIX knows. */
	const OTHER_TYPES = array( 'alley', 'aly', 'bend', 'cove', 'crest', 'crossing', 'glen', 'hill', 'knoll', 'lake', 'loop', 'mall', 'mews', 'park', 'pass',
		'path', 'plaza', 'plz', 'point', 'ridge', 'row', 'run', 'square', 'sq', 'view', 'vista', 'walk', 'xing' );
	const UNIT_WORDS  = array( 'apt', 'apartment', 'unit', 'ste', 'suite', 'spc', 'space', 'bldg', 'building', 'lot', 'no' );
	const DIRS        = array( 'n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw', 'north', 'south', 'east', 'west' );

	/** @var int boxes this request may read (the hourly pass sets its own) */
	public static $budget = self::MAX_FETCH;
	/** @var float seconds this request may wait on the layer */
	public static $deadline = self::DEADLINE;
	/** @var callable|null for tests: function ( string $url, array $params ): ?string, the layer's answer */
	public static $fetch = null;
	/** @var bool in this request: the kept lots could not be read; the layer did not answer; it did; it had no lots where some are expected */
	public static $unread   = false;
	public static $failed   = false;
	public static $answered = false;
	public static $empty    = false;

	/** @var array|null|false the region's layer (false: not read yet) */
	private static $source = false;
	/** @var bool|null */
	private static $ready   = null;
	private static $fetched = 0;
	private static $spent   = 0.0;
	/** @var array<string,array> lot number => lot, this request */
	private static $lots = array();
	/** @var array<string,array> lots_near()'s answers, this request */
	private static $near = array();

	public static function init(): void {
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $h ) {
			add_action( $h . self::OPTION, array( __CLASS__, 'on_source_changed' ), 10, 0 );
		}
	}

	/* ── The region's layer ──────────────────────────────────────────────────────────────────────────────── */

	/** The configured layer, checked; null when there is none. */
	public static function source(): ?array {
		if ( false === self::$source ) {
			$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
			$raw = function_exists( 'apply_filters' ) ? apply_filters( 'zjob_property_lots', $raw ) : $raw;
			self::$source = self::clean( $raw );
		}
		return self::$source;
	}

	/** Is there a layer to ask, and somewhere to keep what it says? */
	public static function available(): bool {
		return null !== self::source() && self::ready();
	}

	/**
	 * A layer's configuration as this class uses it, or null when it is not one: an https address ending in /query, and
	 * plain field names, at least the lot's number, the house number and the street. PURE.
	 */
	public static function clean( $raw ): ?array {
		$raw = is_array( $raw ) ? $raw : array();
		$url = trim( is_scalar( $raw['url'] ?? '' ) ? (string) ( $raw['url'] ?? '' ) : '' );
		if ( ! preg_match( '#\Ahttps://[^\s?\#"\'<>]+/query\z#i', $url ) ) {
			return null;
		}
		$out = array( 'label' => '', 'url' => $url, 'fields' => array(), 'bbox' => null, 'street_types' => array() );
		foreach ( self::FIELDS as $k => $needed ) {
			$f = $raw['fields'][ $k ] ?? '';
			$f = is_string( $f ) && preg_match( self::FIELD_NAME, $f ) ? $f : '';
			if ( $needed && '' === $f ) {
				return null;
			}
			$out['fields'][ $k ] = $f;
		}
		if ( is_string( $raw['label'] ?? null ) ) {
			$out['label'] = mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F<>]+/', ' ', $raw['label'] ) ), 0, 120, 'UTF-8' ); // by letters: a name cut inside one could not be saved
		}
		$b = is_array( $raw['bbox'] ?? null ) ? array_values( $raw['bbox'] ) : array();
		if ( 4 === count( $b ) && 4 === count( array_filter( $b, 'is_numeric' ) ) ) {
			$b = array_map( 'floatval', $b );
			if ( $b[0] < $b[1] && $b[2] < $b[3] && $b[0] >= -90 && $b[1] <= 90 && $b[2] >= -180 && $b[3] <= 180 ) {
				$out['bbox'] = $b;
			}
		}
		foreach ( is_array( $raw['street_types'] ?? null ) ? $raw['street_types'] : array() as $from => $to ) {
			$from = strtolower( trim( (string) $from ) );
			$to   = is_scalar( $to ) ? strtolower( trim( (string) $to ) ) : '';
			if ( preg_match( '/\A[a-z]{1,12}\z/', $from ) && preg_match( '/\A[a-z]{1,12}\z/', $to ) ) {
				$out['street_types'][ $from ] = $to;
			}
		}
		return $out;
	}

	/** Another layer: what the last one said no longer counts. */
	public static function on_source_changed(): void {
		global $wpdb;
		self::flush_memo();
		if ( self::ready() ) {
			$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
			$wpdb->query( 'DELETE FROM ' . self::cells_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
		}
	}

	/** Is this point where the layer is said to have lots? No when its extent is not configured. */
	public static function in_region( float $lat, float $lng ): bool {
		$b = self::source()['bbox'] ?? null;
		return is_array( $b ) && $lat >= $b[0] && $lat <= $b[1] && $lng >= $b[2] && $lng <= $b[3];
	}

	/* ── What is kept ────────────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_parcels';
	}

	public static function cells_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_parcel_cells';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t  = self::table();
		$c  = self::cells_table();
		$cs = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			lot_no VARCHAR(40) NOT NULL DEFAULT '',
			house_num INT(10) UNSIGNED NOT NULL DEFAULT 0,
			house_frac VARCHAR(8) NOT NULL DEFAULT '',
			street_dir VARCHAR(4) NOT NULL DEFAULT '',
			street VARCHAR(64) NOT NULL DEFAULT '',
			street_type VARCHAR(12) NOT NULL DEFAULT '',
			postcode VARCHAR(10) NOT NULL DEFAULT '',
			units SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
			outline LONGTEXT NULL,
			min_lat DECIMAL(10,7) NOT NULL DEFAULT 0,
			max_lat DECIMAL(10,7) NOT NULL DEFAULT 0,
			min_lng DECIMAL(10,7) NOT NULL DEFAULT 0,
			max_lng DECIMAL(10,7) NOT NULL DEFAULT 0,
			fetched_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY lot_no (lot_no),
			KEY at_box (min_lat, max_lat),
			KEY fetched_at (fetched_at)
		) {$cs};" );
		dbDelta( "CREATE TABLE {$c} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			cell VARCHAR(24) NOT NULL DEFAULT '',
			state VARCHAR(8) NOT NULL DEFAULT '',
			lots INT(10) UNSIGNED NOT NULL DEFAULT 0,
			fetched_at DATETIME NULL DEFAULT NULL,
			tried_at DATETIME NULL DEFAULT NULL,
			cut_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY cell (cell),
			KEY tried_at (tried_at)
		) {$cs};" );
		$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $c ) ) === $c;
		update_option( self::OPT_READY, $ok ? 1 : 0, true );
		self::$ready = null;
	}

	public static function ready(): bool {
		if ( null === self::$ready ) {
			self::$ready = function_exists( 'get_option' ) && 1 === (int) get_option( self::OPT_READY, 0 );
		}
		return self::$ready;
	}

	public static function flush_memo(): void {
		self::$source   = false;
		self::$ready    = null;
		self::$fetched  = 0;
		self::$spent    = 0.0;
		self::$lots     = array();
		self::$near     = array();
		self::$unread   = false;
		self::$failed   = false;
		self::$answered = false;
		self::$empty    = false;
	}

	/** Drop what was not read again for twice as long as it is kept. */
	public static function trim(): void {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - 2 * self::KEEP_DAYS * 86400 );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE fetched_at < %s', $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::cells_table() . ' WHERE tried_at < %s', $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
	}

	/** Rows of this class's own queries, or null when they could not be read (and `unread` says so). */
	private static function rows( string $sql, array $args ): ?array {
		global $wpdb;
		$r = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL over the class's own tables; every value is a placeholder.
		if ( ! is_array( $r ) || '' !== (string) $wpdb->last_error ) {
			self::$unread = true;
			return null;
		}
		return $r;
	}

	/** Every cell within $radius_m of a point: [ [ row, column ], … ]. PURE. */
	private static function cells_around( float $lat, float $lng, float $radius_m ): array {
		$dy  = $radius_m / self::M_PER_DEG;
		$dx  = $radius_m / ( self::M_PER_DEG * max( 0.01, cos( deg2rad( $lat ) ) ) );
		$out = array();
		for ( $a = (int) floor( ( $lat - $dy ) / self::CELL ); $a <= (int) floor( ( $lat + $dy ) / self::CELL ); $a++ ) {
			for ( $b = (int) floor( ( $lng - $dx ) / self::CELL ); $b <= (int) floor( ( $lng + $dx ) / self::CELL ); $b++ ) {
				$out[] = array( $a, $b );
			}
		}
		return $out;
	}

	private static function key( array $c ): string {
		return $c[0] . ':' . $c[1];
	}

	/** Is a cell's middle where the layer should have lots? */
	private static function cell_in_region( array $c ): bool {
		return self::in_region( ( $c[0] + 0.5 ) * self::CELL, ( $c[1] + 0.5 ) * self::CELL );
	}

	/**
	 * Make sure the lots within $radius_m of a point are kept here. $fetch false: only look at what is kept (a page).
	 * True when every cell has been read (an old reading counts); false when the layer was asked and did not give them;
	 * null when they were not asked for (this press has read enough, a cell was tried lately, $fetch is false) or what is
	 * kept could not be read.
	 */
	public static function ensure( float $lat, float $lng, float $radius_m, bool $fetch ): ?bool {
		if ( ! self::available() ) {
			return null;
		}
		$cells = self::cells_around( $lat, $lng, $radius_m );
		$keys  = array_map( array( __CLASS__, 'key' ), $cells );
		$rows  = self::rows( 'SELECT cell, state, lots, fetched_at, tried_at, cut_at FROM ' . self::cells_table() . ' WHERE cell IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', $keys );
		if ( null === $rows ) {
			return null;
		}
		$have = array_column( $rows, null, 'cell' );
		$ts   = static function ( $v ): int {
			return $v ? (int) strtotime( $v . ' UTC' ) : 0;
		};
		$now  = time();
		$read = array();
		$want = array();
		foreach ( $cells as $c ) {
			$k  = self::key( $c );
			$r  = $have[ $k ] ?? null;
			$ok = $r && in_array( (string) $r['state'], array( 'ok', 'ok0' ), true );
			if ( $ok ) {
				$read[ $k ] = true;
				// "No lots" where some are expected is asked once more, soon: it may have been a hiccup.
				$once = 'ok' === (string) $r['state'] && 0 === (int) $r['lots'] && self::cell_in_region( $c );
				if ( $ts( $r['fetched_at'] ) > $now - ( $once ? self::CUT_RETRY_S : self::KEEP_DAYS * 86400 ) ) {
					continue;
				}
			}
			if ( ! $r || ( $ts( $r['tried_at'] ) < $now - self::RETRY_S && $ts( $r['cut_at'] ) < $now - self::CUT_RETRY_S ) ) {
				$want[] = $c;
			}
		}
		$failed = false;
		$blocks = array();
		foreach ( $fetch ? $want : array() as $c ) {
			$blocks[ (int) floor( $c[0] / self::MAX_BOX ) . ':' . (int) floor( $c[1] / self::MAX_BOX ) ][] = $c;
		}
		foreach ( $blocks as $block ) {
			if ( self::spent_up() ) {
				break;
			}
			$got = self::fetch_cells( $block );
			if ( true === $got ) {
				foreach ( $block as $c ) {
					$read[ self::key( $c ) ] = true;
				}
			} elseif ( false === $got ) {
				$failed = true;
			}
		}
		if ( count( $read ) === count( $cells ) ) {
			return true;
		}
		return $failed ? false : null;
	}

	private static function spent_up(): bool {
		return self::$fetched >= self::$budget || self::$spent >= self::$deadline;
	}

	/**
	 * Read the lots of some neighbouring cells, in one box, and keep them. True: read; false: the layer did not give
	 * them; null: too many for one read and this press ran out before every cell was read on its own.
	 */
	private static function fetch_cells( array $cells ): ?bool {
		global $wpdb;
		self::$fetched++;
		$as   = array_column( $cells, 0 );
		$bs   = array_column( $cells, 1 );
		$box  = array( min( $as ) * self::CELL, ( max( $as ) + 1 ) * self::CELL, min( $bs ) * self::CELL, ( max( $bs ) + 1 ) * self::CELL );
		$feat = array();
		$ok   = false;
		$cut  = false;
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$data = self::ask( $box, count( $feat ) );
			if ( null === $data || ( $page > 0 && ! $data['features'] ) ) {
				break;
			}
			$feat = array_merge( $feat, $data['features'] );
			if ( empty( $data['exceededTransferLimit'] ) ) {
				$ok = true;
				break;
			}
			$cut = true;
		}
		if ( ! $ok && $cut && count( $cells ) > 1 ) { // too many lots at once: one cell at a time
			$all = true;
			foreach ( $cells as $c ) {
				$one = self::spent_up() ? null : self::fetch_cells( array( $c ) );
				if ( false === $one ) {
					$all = false;
				} elseif ( null === $one && true === $all ) {
					$all = null;
				}
			}
			return $all;
		}
		if ( $ok && ! $feat && self::held( $box ) ) {
			$ok = false; // "none", where lots are kept: not believed
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$per = $ok ? self::keep( $feat, $box, $now ) : array();
		foreach ( $cells as $c ) {
			$k     = self::key( $c );
			$prev  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, state, lots FROM ' . self::cells_table() . ' WHERE cell = %s', $k ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
			$state = 'ok';
			if ( $ok && ! $feat ) {
				if ( $prev && in_array( (string) $prev['state'], array( 'ok', 'ok0' ), true ) && 0 === (int) $prev['lots'] ) {
					$state = 'ok0'; // twice empty: it is
				} elseif ( self::cell_in_region( $c ) ) {
					self::$empty = true;
					update_option( self::OPT_EMPTY, $now, false );
				}
			}
			$row = $ok ? array( 'state' => $state, 'lots' => $feat ? max( 1, (int) ( $per[ $k ] ?? 0 ) ) : 0, 'fetched_at' => $now, 'tried_at' => $now, 'cut_at' => null ) : array( 'tried_at' => $now );
			if ( ! $ok && $cut && 1 === count( $cells ) ) {
				$row['cut_at'] = $now;
			}
			if ( $prev ) {
				$wpdb->update( self::cells_table(), $row, array( 'id' => (int) $prev['id'] ) );
			} else {
				$wpdb->insert( self::cells_table(), array( 'cell' => $k ) + $row + array( 'state' => 'error' ) );
			}
		}
		return $ok;
	}

	/** Keep one box's lots, and drop those the layer no longer has there. @return array<string,int> cell => lots in it */
	private static function keep( array $feat, array $box, string $now ): array {
		global $wpdb;
		$t   = self::table();
		$per = array();
		$got = array();
		foreach ( $feat as $f ) {
			$lot = self::lot_from( $f );
			if ( ! $lot ) {
				continue;
			}
			$got[] = $lot['lot'];
			$row   = array(
				'lot_no' => $lot['lot'], 'house_num' => $lot['num'], 'house_frac' => $lot['frac'], 'street_dir' => $lot['pre'], 'street' => $lot['street'],
				'street_type' => $lot['suffix'], 'postcode' => $lot['zip'], 'units' => $lot['units'], 'outline' => wp_json_encode( $lot['rings'] ),
				'min_lat' => $lot['box'][0], 'max_lat' => $lot['box'][1], 'min_lng' => $lot['box'][2], 'max_lng' => $lot['box'][3], 'fetched_at' => $now,
			);
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE lot_no = %s", $lot['lot'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
			if ( $id > 0 ) {
				$wpdb->update( $t, $row, array( 'id' => $id ) );
			} else {
				$wpdb->insert( $t, $row );
			}
			$k         = self::key( array( (int) floor( ( $lot['box'][0] + $lot['box'][1] ) / 2 / self::CELL ), (int) floor( ( $lot['box'][2] + $lot['box'][3] ) / 2 / self::CELL ) ) );
			$per[ $k ] = ( $per[ $k ] ?? 0 ) + 1;
		}
		$gone = $got ? ' AND lot_no NOT IN (' . implode( ',', array_fill( 0, count( $got ), '%s' ) ) . ')' : '';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE min_lat >= %f AND max_lat <= %f AND min_lng >= %f AND max_lng <= %f" . $gone, array_merge( $box, $got ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table; one %s per lot.
		self::$lots = array();
		self::$near = array();
		return $per;
	}

	/** Is any kept lot in this box? Yes when that cannot be read. */
	private static function held( array $box ): bool {
		$rows = self::rows( 'SELECT outline FROM ' . self::table() . ' WHERE max_lat >= %f AND min_lat <= %f AND max_lng >= %f AND min_lng <= %f LIMIT 500', $box );
		if ( null === $rows ) {
			return true;
		}
		foreach ( $rows as $r ) {
			$rings = json_decode( (string) $r['outline'], true );
			foreach ( is_array( $rings ) ? $rings : array() as $ring ) {
				foreach ( (array) $ring as $p ) {
					if ( (float) $p[0] >= $box[0] && (float) $p[0] <= $box[1] && (float) $p[1] >= $box[2] && (float) $p[1] <= $box[3] ) {
						return true;
					}
				}
			}
			foreach ( array( array( 0, 2 ), array( 0, 3 ), array( 1, 2 ), array( 1, 3 ) ) as $c ) { // a lot bigger than the box
				if ( is_array( $rings ) && null !== self::inside( $box[ $c[0] ], $box[ $c[1] ], $rings ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** One request to the layer: { features, exceededTransferLimit? }, or null when it gave no good answer. */
	private static function ask( array $box, int $offset ): ?array {
		$src = self::source();
		if ( ! $src || self::$spent >= self::$deadline ) {
			return null;
		}
		$f    = $src['fields'];
		$want = array_filter( array_diff_key( $f, array( 'order' => 1 ) ), 'strlen' );
		$ask  = array(
			'where'             => '1=1',
			'geometry'          => sprintf( '%.6F,%.6F,%.6F,%.6F', $box[2], $box[0], $box[3], $box[1] ),
			'geometryType'      => 'esriGeometryEnvelope',
			'inSR'              => '4326',
			'spatialRel'        => 'esriSpatialRelIntersects',
			'outFields'         => implode( ',', array_unique( array_values( $want ) ) ),
			'returnGeometry'    => 'true',
			'outSR'             => '4326',
			'geometryPrecision' => '6',
			'orderByFields'     => '' !== $f['order'] ? $f['order'] : $f['lot'],
			'resultOffset'      => (string) $offset,
			'resultRecordCount' => '2000',
			'f'                 => 'json',
		);
		$t0   = microtime( true );
		$body = null;
		if ( is_callable( self::$fetch ) ) {
			$body = call_user_func( self::$fetch, $src['url'], $ask );
		} elseif ( class_exists( 'ZDZ_Outbound' ) ) {
			// The safe call: never a private address, at most two redirects, each checked again. Sent in the body, so the
			// place is in no address log.
			$res = ZDZ_Outbound::send( 'POST', $src['url'], array( 'timeout' => max( 1, min( self::TIMEOUT, (int) ceil( self::$deadline - self::$spent ) ) ), 'body' => $ask ), false, 2 );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$body = (string) wp_remote_retrieve_body( $res );
			}
		}
		self::$spent += microtime( true ) - $t0;
		$data = is_string( $body ) ? json_decode( $body, true ) : null;
		$good = is_array( $data ) && is_array( $data['features'] ?? null ) && empty( $data['error'] );
		if ( $good ) {
			self::$answered = true;
		} else {
			self::$failed = true;
		}
		return $good ? $data : null;
	}

	/** One of the layer's features as a lot: { lot, num, frac, pre, street, suffix, zip, units, rings, box }, or null. */
	private static function lot_from( $f ): ?array {
		$src = self::source();
		$at  = is_array( $f ) && is_array( $f['attributes'] ?? null ) ? $f['attributes'] : array();
		$geo = is_array( $f ) ? ( $f['geometry']['rings'] ?? null ) : null;
		$val = static function ( string $k ) use ( $at, $src ): string {
			$v = '' !== $src['fields'][ $k ] ? ( $at[ $src['fields'][ $k ] ] ?? '' ) : '';
			return is_scalar( $v ) ? trim( (string) $v ) : '';
		};
		// by letters, not bytes: half a letter at the end and the database refuses the whole lot
		$cut = static function ( string $s, int $n ): string {
			return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n, 'UTF-8' ) : substr( $s, 0, $n );
		};
		$lot = substr( (string) preg_replace( '/[^0-9A-Za-z]/', '', $val( 'lot' ) ), 0, 40 );
		if ( '' === $lot || ! is_array( $geo ) ) {
			return null;
		}
		$rings = array();
		$box   = array( 90.0, -90.0, 180.0, -180.0 );
		foreach ( $geo as $ring ) {
			$out = array();
			foreach ( is_array( $ring ) ? $ring : array() as $p ) {
				if ( ! is_array( $p ) || ! is_numeric( $p[0] ?? null ) || ! is_numeric( $p[1] ?? null ) ) {
					continue;
				}
				$lat   = round( (float) $p[1], 6 );
				$lng   = round( (float) $p[0], 6 );
				$out[] = array( $lat, $lng );
				$box   = array( min( $box[0], $lat ), max( $box[1], $lat ), min( $box[2], $lng ), max( $box[3], $lng ) );
			}
			if ( count( $out ) >= 3 ) {
				$rings[] = $out;
			}
		}
		if ( ! $rings ) {
			return null;
		}
		return array(
			'lot'    => $lot,
			'num'    => max( 0, min( 4294967295, (int) $val( 'number' ) ) ),
			'frac'   => substr( (string) preg_replace( '/[^0-9\/]/', '', $val( 'fraction' ) ), 0, 8 ),
			'pre'    => strtolower( $cut( $val( 'direction' ), 4 ) ),
			'street' => strtolower( $cut( (string) preg_replace( '/\s+/', ' ', $val( 'street' ) ), 64 ) ),
			'suffix' => self::suffix( $val( 'suffix' ) ),
			'zip'    => substr( (string) preg_replace( '/[^0-9]/', '', $val( 'postcode' ) ), 0, 5 ),
			'units'  => max( 0, min( 65535, (int) $val( 'units' ) ) ),
			'rings'  => $rings,
			'box'    => $box,
		);
	}

	/** Every kept lot within $radius_m of a point (a wide net: test each): [ lot number => lot ]. Null when unread. */
	public static function lots_near( float $lat, float $lng, float $radius_m ): ?array {
		if ( ! self::available() ) {
			return array();
		}
		$mk = sprintf( '%.6F:%.6F:%d', $lat, $lng, (int) $radius_m );
		if ( isset( self::$near[ $mk ] ) ) {
			return self::$near[ $mk ];
		}
		$dy   = $radius_m / self::M_PER_DEG;
		$dx   = $radius_m / ( self::M_PER_DEG * max( 0.01, cos( deg2rad( $lat ) ) ) );
		$rows = self::rows( 'SELECT lot_no, house_num, house_frac, street_dir, street, street_type, postcode, units, outline, min_lat, max_lat, min_lng, max_lng FROM ' . self::table() . '
			  WHERE min_lat BETWEEN %f AND %f AND max_lat >= %f AND max_lng >= %f AND min_lng <= %f', array( $lat - $dy - 0.01, $lat + $dy, $lat - $dy, $lng - $dx, $lng + $dx ) );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$k = (string) $r['lot_no'];
			if ( ! isset( self::$lots[ $k ] ) ) {
				$rings = json_decode( (string) $r['outline'], true );
				if ( ! is_array( $rings ) || ! $rings ) {
					continue;
				}
				self::$lots[ $k ] = array(
					'lot' => $k, 'num' => (int) $r['house_num'], 'frac' => (string) $r['house_frac'], 'pre' => (string) $r['street_dir'], 'street' => (string) $r['street'],
					'suffix' => (string) $r['street_type'], 'zip' => (string) $r['postcode'], 'units' => (int) $r['units'], 'rings' => $rings,
					'box' => array( (float) $r['min_lat'], (float) $r['max_lat'], (float) $r['min_lng'], (float) $r['max_lng'] ),
				);
			}
			$out[ $k ] = self::$lots[ $k ];
		}
		return self::$near[ $mk ] = $out;
	}

	/** Has a cell near this point been read empty only once, where lots are expected? Null when unread. */
	public static function empty_once( float $lat, float $lng, float $radius_m ): ?bool {
		$keys = array_map( array( __CLASS__, 'key' ), self::cells_around( $lat, $lng, $radius_m ) );
		$rows = self::rows( 'SELECT cell FROM ' . self::cells_table() . " WHERE state = 'ok' AND lots = 0 AND cell IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') LIMIT 1', $keys );
		return null === $rows ? null : (bool) $rows;
	}

	/* ── Where a point is (all PURE) ─────────────────────────────────────────────────────────────────────── */

	/**
	 * Which lots a point is in, how far from the edge, and is that sure: { in: string[], edge: metres, sure }. Sure when
	 * it is in one lot only and further from every edge than the fix may be off.
	 */
	public static function locate( float $lat, float $lng, ?float $accuracy_m, array $lots ): array {
		$in   = array();
		$edge = 0.0;
		foreach ( $lots as $k => $lot ) {
			$b = $lot['box'] ?? null;
			if ( is_array( $b ) && ( $lat < $b[0] || $lat > $b[1] || $lng < $b[2] || $lng > $b[3] ) ) {
				continue;
			}
			$d = self::inside( $lat, $lng, (array) $lot['rings'] );
			if ( null !== $d ) {
				$in[] = (string) $k;
				$edge = max( $edge, $d );
			}
		}
		$need = null === $accuracy_m || $accuracy_m <= 0 ? self::NO_ACC_M : max( self::EDGE_MIN_M, self::ACC_FACTOR * $accuracy_m );
		return array( 'in' => $in, 'edge' => $edge, 'sure' => 1 === count( $in ) && $edge >= $need );
	}

	/** How far inside an outline a point is, in metres; null when it is outside (a hole in it is outside). */
	public static function inside( float $lat, float $lng, array $rings ): ?float {
		$cos  = max( 0.01, cos( deg2rad( $lat ) ) );
		$odd  = false;
		$best = INF;
		foreach ( $rings as $ring ) {
			$n = count( $ring );
			for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
				$yi = ( (float) $ring[ $i ][0] - $lat ) * self::M_PER_DEG;
				$xi = ( (float) $ring[ $i ][1] - $lng ) * self::M_PER_DEG * $cos;
				$yj = ( (float) $ring[ $j ][0] - $lat ) * self::M_PER_DEG;
				$xj = ( (float) $ring[ $j ][1] - $lng ) * self::M_PER_DEG * $cos;
				if ( ( $yi > 0 ) !== ( $yj > 0 ) && 0 < ( $xj - $xi ) * ( 0 - $yi ) / ( $yj - $yi ) + $xi ) {
					$odd = ! $odd;
				}
				$best = min( $best, self::to_edge( $xi, $yi, $xj, $yj ) );
			}
		}
		return $odd ? $best : null;
	}

	/** Metres from the origin to the segment between two points. */
	private static function to_edge( float $x1, float $y1, float $x2, float $y2 ): float {
		$dx = $x2 - $x1;
		$dy = $y2 - $y1;
		$l  = $dx * $dx + $dy * $dy;
		$t  = $l > 0 ? max( 0.0, min( 1.0, -( $x1 * $dx + $y1 * $dy ) / $l ) ) : 0.0;
		return sqrt( ( $x1 + $t * $dx ) ** 2 + ( $y1 + $t * $dy ) ** 2 );
	}

	/** Metres from a point to a lot, 0 when it is in it. */
	public static function distance_to( float $lat, float $lng, array $lot ): float {
		$rings = (array) ( $lot['rings'] ?? array() );
		if ( null !== self::inside( $lat, $lng, $rings ) ) {
			return 0.0;
		}
		$cos  = max( 0.01, cos( deg2rad( $lat ) ) );
		$best = INF;
		foreach ( $rings as $ring ) {
			$n = count( $ring );
			for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
				$best = min( $best, self::to_edge(
					( (float) $ring[ $i ][1] - $lng ) * self::M_PER_DEG * $cos,
					( (float) $ring[ $i ][0] - $lat ) * self::M_PER_DEG,
					( (float) $ring[ $j ][1] - $lng ) * self::M_PER_DEG * $cos,
					( (float) $ring[ $j ][0] - $lat ) * self::M_PER_DEG
				) );
			}
		}
		return $best;
	}

	/** The lots a home at this point is on: those it stands in, else the nearest within $max_m. @return string[] */
	public static function home_lots( float $lat, float $lng, array $lots, float $max_m ): array {
		$in = self::locate( $lat, $lng, null, $lots )['in'];
		if ( $in ) {
			return $in;
		}
		$best = INF;
		$near = array();
		foreach ( $lots as $k => $lot ) {
			$d = self::distance_to( $lat, $lng, $lot );
			if ( $d < $best - 0.5 ) {
				$best = $d;
				$near = array( (string) $k );
			} elseif ( abs( $d - $best ) <= 0.5 ) {
				$near[] = (string) $k;
			}
		}
		return $best <= $max_m ? $near : array();
	}

	/* ── An address against the lots (all PURE but for the region's street types) ────────────────────────── */

	/** A street type or direction written the usual way ("Avenue", "AV" and "ave" are one). */
	public static function suffix( string $s ): string {
		$s   = strtolower( trim( $s, " .\t" ) );
		$own = self::source()['street_types'] ?? array();
		$s   = $own[ $s ] ?? ( self::TYPES[ $s ] ?? $s );
		return substr( ZJOB_Repair_Log::SUFFIX[ $s ] ?? $s, 0, 12 );
	}

	private static function is_type( string $w ): bool {
		$w     = strtolower( $w );
		$own   = self::source()['street_types'] ?? array();
		$types = array_diff_key( ZJOB_Repair_Log::SUFFIX, array_flip( array( 'north', 'south', 'east', 'west' ) ) );
		return isset( $types[ $w ] ) || in_array( $w, $types, true ) || isset( self::TYPES[ $w ] ) || isset( $own[ $w ] ) || in_array( $w, $own, true ) || in_array( $w, self::OTHER_TYPES, true );
	}

	/** Does this word end a street's name ("st", "avenue"), here or as the region writes it? */
	public static function is_street_type( string $w ): bool {
		$own = class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'street_end_words' ) ? array_map( 'mb_strtolower', ZDZ_Sealed::street_end_words() ) : array();
		return self::is_type( $w ) || in_array( mb_strtolower( $w ), $own, true );
	}

	/** An address taken apart: { num, frac, words, zip }, or null when it begins with no house number. */
	public static function addr( string $address ): ?array {
		$a     = strtolower( $address );
		$first = trim( (string) ( preg_split( '/[,\r\n]+/', $a )[0] ?? '' ) );
		$zip   = preg_match( '/\b(\d{5})(?:-\d{4})?\s*$/', trim( $a ), $m ) ? $m[1] : '';
		$frac  = preg_match( '/^\s*\d+\s+(\d\/\d)\s/', $first . ' ', $m ) ? $m[1] : '';
		if ( '' !== $frac ) {
			$first = (string) preg_replace( '/^(\s*\d+)\s+\d\/\d/', '$1', $first );
		}
		$words = preg_split( '/\s+/', trim( (string) preg_replace( '/[^a-z0-9 ]+/', ' ', $first ) ) );
		if ( count( $words ) < 2 || ! ctype_digit( $words[0] ) ) {
			return null;
		}
		$num = (int) array_shift( $words );
		return $num > 0 ? array( 'num' => $num, 'frac' => $frac, 'words' => array_values( $words ), 'zip' => $zip ) : null;
	}

	/** An address without the fraction or letter after its number ("40 1/2 Oak St", "40A Oak St": "40 Oak St"). */
	public static function bare( string $address ): string {
		return (string) preg_replace( '/^(\s*\d+)(?:\s+\d\/\d|[a-z]|-\d+[a-z]?)(?=[\s,])/i', '$1', $address );
	}

	private static function starts( array $words, array $name ): bool {
		return $name && array_slice( $words, 0, count( $name ) ) === $name;
	}

	/** The lots that are at this address: number, fraction and street agree, and no part that both give differs. @return string[] */
	public static function lots_of_address( string $address, array $lots ): array {
		$a   = self::addr( $address );
		$out = array();
		foreach ( $a ? $lots : array() as $k => $lot ) {
			if ( (int) $lot['num'] !== $a['num'] || '' === (string) $lot['street'] || (string) ( $lot['frac'] ?? '' ) !== $a['frac'] ) {
				continue;
			}
			$words = $a['words'];
			$name  = explode( ' ', (string) $lot['street'] );
			if ( $words && in_array( $words[0], array( 'n', 's', 'e', 'w', 'north', 'south', 'east', 'west' ), true ) ) {
				if ( '' !== (string) $lot['pre'] && self::suffix( $words[0] ) !== (string) $lot['pre'] ) {
					continue;
				}
				if ( '' !== (string) $lot['pre'] || ! self::starts( $words, $name ) ) {
					array_shift( $words );
				}
			}
			if ( ! self::starts( $words, $name ) ) {
				continue;
			}
			$next = (string) ( $words[ count( $name ) ] ?? '' );
			if ( '' !== $next && ! ctype_digit( $next[0] ) && ! self::is_type( $next ) && ! in_array( $next, self::UNIT_WORDS, true ) && ! in_array( $next, self::DIRS, true ) ) {
				continue; // "12 Oak Hollow Rd" is not on "Oak"
			}
			if ( '' !== $next && '' !== (string) $lot['suffix'] && self::is_type( $next ) && self::suffix( $next ) !== (string) $lot['suffix'] ) {
				continue;
			}
			if ( '' !== $a['zip'] && '' !== (string) $lot['zip'] && $a['zip'] !== (string) $lot['zip'] ) {
				continue;
			}
			$out[] = (string) $k;
		}
		return $out;
	}

	/** Does the address say more than its lot does: a unit, a building, a home behind? Then the lot has several homes. */
	public static function extra_words( string $address, array $lot ): bool {
		$parts = array_values( array_filter( array_map( 'trim', (array) preg_split( '/[,\r\n]+/', strtolower( $address ) ) ), 'strlen' ) );
		while ( count( $parts ) > 1 && preg_match( '/^(usa|us|u\.s\.a\.?|united states( of america)?|[a-z]{2}( \d{5}(-\d{4})?)?|\d{5}(-\d{4})?)$/', end( $parts ) ) ) {
			array_pop( $parts );
		}
		if ( count( $parts ) > 2 || ( 2 === count( $parts ) && preg_match( '/\b(cottage|adu|guest|rear|back house|granny|studio|in-law|carriage house)\b/', $parts[1] ) ) ) {
			return true;
		}
		$a = self::addr( $address );
		if ( ! $a ) {
			return false;
		}
		$words = $a['words'];
		$name  = explode( ' ', (string) ( $lot['street'] ?? '' ) );
		if ( $words && in_array( $words[0], self::DIRS, true ) && ! self::starts( $words, $name ) ) {
			array_shift( $words );
		}
		if ( ! self::starts( $words, $name ) ) {
			return false;
		}
		$rest = array_slice( $words, count( $name ) );
		if ( $rest && self::is_type( $rest[0] ) ) {
			array_shift( $rest );
		}
		return (bool) array_diff( $rest, self::DIRS );
	}

	private static function differ( array $a, array $b, string $k ): bool {
		return '' !== (string) ( $a[ $k ] ?? '' ) && '' !== (string) ( $b[ $k ] ?? '' ) && (string) $a[ $k ] !== (string) $b[ $k ];
	}

	/** Would this address be on that lot if its house number were the lot's? */
	private static function on_street_of( array $a, string $address, array $lot ): bool {
		return (bool) self::lots_of_address( $address, array( 'x' => array( 'num' => $a['num'], 'frac' => $a['frac'] ) + $lot ) );
	}

	/** Is this address numbered between this lot's own number and the next one on its side of the street? Then it may be a home on it. */
	public static function between( string $address, array $lot, array $lots ): bool {
		$a = self::addr( $address );
		$n = (int) ( $lot['num'] ?? 0 );
		if ( ! $a || $n <= 0 || '' === (string) ( $lot['street'] ?? '' ) || $a['num'] === $n || ( $a['num'] % 2 ) !== ( $n % 2 ) || ! self::on_street_of( $a, $address, $lot ) ) {
			return false;
		}
		$up = null;
		$dn = null;
		foreach ( $lots as $o ) {
			$m = (int) ( $o['num'] ?? 0 );
			if ( $m <= 0 || $m === $n || ( $m % 2 ) !== ( $n % 2 ) || (string) ( $o['street'] ?? '' ) !== (string) $lot['street']
				|| self::differ( $o, $lot, 'suffix' ) || self::differ( $o, $lot, 'pre' ) || self::differ( $o, $lot, 'zip' ) ) {
				continue;
			}
			if ( $m > $n ) {
				$up = null === $up ? $m : min( $up, $m );
			} else {
				$dn = null === $dn ? $m : max( $dn, $m );
			}
		}
		$up = $up ?? $n + 4;
		$dn = $dn ?? max( 0, $n - 4 );
		return ( $a['num'] > $n && $a['num'] < $up ) || ( $a['num'] < $n && $a['num'] > $dn );
	}

	/** Is this address's point on a lot that is not one of $mine and could not be this address's street? Then it is somewhere else. */
	public static function elsewhere( string $address, float $lat, float $lng, array $lots, array $mine, float $reach_m ): bool {
		$a = self::addr( $address );
		foreach ( $a ? self::home_lots( $lat, $lng, $lots, $reach_m ) : array() as $k ) {
			if ( in_array( $k, $mine, true ) || ! isset( $lots[ $k ] ) ) {
				continue;
			}
			$o = $lots[ $k ];
			if ( '' === (string) ( $o['street'] ?? '' ) || (int) ( $o['num'] ?? 0 ) <= 0 || ! self::on_street_of( $a, $address, $o ) ) {
				return true;
			}
		}
		return false;
	}
}
