<?php
/**
 * ZDP_Marks: what a dot can mean, and how many of it there were, by row and day.
 *
 * WHERE MARKS COME FROM. Each app names its own on the platform's register of report sources (the filter
 * zdz_report_sources) in a file of its own, class-*-dotplot-source.php. This class names none. Two kinds of source:
 *
 *   marks    something an app dates in a table of its own. The source carries `marks`:
 *              table      the table, without the site's prefix
 *              stamp      the column (or a fixed SQL expression) that says when
 *              clock      whose time that is: 'utc', 'site' (the business's own time), 'day' (a date without a time), or
 *                         'server' (the database server's own time)
 *              by         [ kind of row => column ]: whose it is ('party': a person; 'job': a job)
 *              basis      how that column names a person: 'account' (their account's number), 'code' (their salesperson
 *                         code), or 'name' (their name as it is shown; two people with one name get none of it)
 *              where      what the app itself leaves out of its counts: fixed SQL beginning with ' AND ', or a callable
 *                         ( $q ) that gives it
 *              distinct   a fixed SQL expression: count each value once a day, as the app does
 *              history    'kept', or 'current' where the time is written over (the plot then shows how things stand
 *                         now, not how they stood then)
 *              nobody     true: 0 in that column means that no person did it (the customer, the system), and that is shown
 *                         as a row of its own
 *              unit       'minutes' when what is counted is time; '' for things
 *              admin      true: for administrators only
 *              may        callable( $ctx ): bool, a further rule of the app's own on who may be shown it (ZDP_Access::of())
 *              count      a callable ( $q, $source ) in place of the columns, for an app that counts in another way. It
 *                         gives [ 'rows' => [ [ key, day, n ] ], 'unmatched' => n ], or null when it could not read
 *   events   something an app sent to the Flow outbox; ZDZ_Report_Sources reads those, with its own rules on who may
 *            see which event.
 *
 * `family` and `stage` (a number) put marks in one order, the steps of one thing: four of those fit one plot, and the
 * wait between them can be drawn.
 *
 * WHICH DAY. A dot stands in the column of the business's own day. A time kept in UTC is moved by the offset that was in
 * force at that time, so the days around a change of the clocks are right too.
 *
 * COUNTS AGREE. A mark counts what its app counts, with the app's own exclusions (test records, cleared jobs, removed
 * rows): tests/integration/StatementsDotPlotTest.php holds each beside the app's own figure.
 *
 * A read that fails is null, never "nothing happened".
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Marks {

	/** The row of what no person did, and of what no single person could be found for. */
	const NOBODY = '-1';

	const CLOCKS = array( 'utc', 'site', 'day', 'server' );
	const BASES  = array( 'account', 'code', 'name' );

	/** @var array<string,array>|null this request's marks */
	private static $all = null;

	public static function flush(): void {
		self::$all = null;
		if ( class_exists( 'ZDZ_Report_Sources' ) ) {
			ZDZ_Report_Sources::flush();
		}
	}

	/** Every mark there is, as key => what is known of it, the steps of one thing together and in order. */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$out = array();
		foreach ( class_exists( 'ZDZ_Report_Sources' ) ? ZDZ_Report_Sources::sources() : array() as $key => $s ) {
			$one = self::shape( (string) $key, $s );
			if ( $one ) {
				$out[ $key ] = $one;
			}
		}
		$at = array_flip( array_keys( $out ) );
		$of = array();
		foreach ( $out as $key => $m ) {
			$of[ $key ] = '' !== $m['family'] ? min( array_map( static function ( $k ) use ( $at ) { return $at[ $k ]; }, self::keys_of( $out, $m['family'] ) ) ) : $at[ $key ];
		}
		uksort( $out, static function ( $a, $b ) use ( $out, $of, $at ) {
			return array( $of[ $a ], $out[ $a ]['stage'], $at[ $a ] ) <=> array( $of[ $b ], $out[ $b ]['stage'], $at[ $b ] );
		} );
		return self::$all = $out;
	}

	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	private static function keys_of( array $all, string $family ): array {
		return array_keys( array_filter( $all, static function ( $m ) use ( $family ) { return $m['family'] === $family; } ) );
	}

	/** One source as this app uses it, or null for one that cannot be plotted by day. */
	private static function shape( string $key, array $s ): ?array {
		$m   = is_array( $s['marks'] ?? null ) ? $s['marks'] : null;
		$out = array(
			'key'     => $key,
			'label'   => (string) $s['label'],
			'rows'    => (array) $s['entities'],
			'as'      => array(),
			'family'  => is_numeric( $s['stage'] ?? '' ) ? (string) $s['family'] : '',
			'stage'   => is_numeric( $s['stage'] ?? '' ) ? (int) $s['stage'] : 0,
			'money'   => ! empty( $s['money_class'] ),
			'history' => 'current' === ( $m['history'] ?? '' ) ? 'current' : 'kept',
			'basis'   => in_array( $m['basis'] ?? '', self::BASES, true ) ? (string) $m['basis'] : 'account',
			'nobody'  => ! empty( $m['nobody'] ),
			'unit'    => 'minutes' === ( $m['unit'] ?? '' ) ? 'minutes' : '',
			'admin'   => ! empty( $m['admin'] ),
			'marks'   => $m,
		);
		if ( null === $m ) {
			// An event source says "rep" or "salesperson" where this app says a person.
			foreach ( $out['rows'] as $i => $name ) {
				$row                 = in_array( $name, ZDZ_Report_Spec::PARTY_ENTITIES, true ) ? ZDP_Access::PEOPLE : $name;
				$out['rows'][ $i ]   = $row;
				$out['as'][ $row ]   = $out['as'][ $row ] ?? $name;
			}
			$out['rows']   = array_values( array_unique( $out['rows'] ) );
			$out['nobody'] = true;
			return $out;
		}
		if ( ! is_callable( $m['count'] ?? null ) ) {
			$ok = '' !== (string) ( $m['table'] ?? '' ) && '' !== (string) ( $m['stamp'] ?? '' ) && in_array( $m['clock'] ?? '', self::CLOCKS, true );
			if ( ! $ok || array_diff( $out['rows'], array_keys( (array) ( $m['by'] ?? array() ) ) ) ) {
				error_log( 'Zorderz Dot Plot: the mark ' . $key . ' does not say how it is counted.' );
				return null;
			}
		}
		return $out;
	}

	/** The marks a person may put on rows of this kind. $ctx: ZDP_Access::of(). */
	public static function for_rows( string $rows, array $ctx ): array {
		return array_filter( self::all(), static function ( $m ) use ( $rows, $ctx ) {
			return in_array( $rows, $m['rows'], true ) && self::may( $m, $ctx );
		} );
	}

	/** May this mark be read for this person? Asked before anything is read. */
	public static function may( array $m, array $ctx ): bool {
		if ( ZDP_Access::NONE === $ctx['tier'] || ( $m['money'] && empty( $ctx['money'] ) ) || ( $m['admin'] && ZDP_Access::ALL !== $ctx['tier'] ) ) {
			return false;
		}
		$own = $m['marks']['may'] ?? null;
		return null === $own || ( is_callable( $own ) && (bool) call_user_func( $own, $ctx ) );
	}

	/* ── counting ───────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * How many of one mark, by row and day. $q: rows (the kind of row), keys (string[], the rows on the plot; for rows an
	 * event itself names, none), from, to (the business's days, both in), viewer, tier.
	 *
	 * @return array{rows:array<int,array{0:string,1:string,2:int}>,unmatched:int,names:array<string,string>}|null null: it could not be read
	 */
	public static function count( array $m, array $q ): ?array {
		try {
			if ( null === $m['marks'] ) {
				$got = self::from_events( $m, $q );
			} elseif ( is_callable( $m['marks']['count'] ?? null ) ) {
				$got = call_user_func( $m['marks']['count'], $q, $m );
			} else {
				$got = self::from_table( $m['marks'], $m, $q );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Dot Plot: ' . $m['key'] . ' could not be counted (' . get_class( $e ) . ').' );
			return null;
		}
		return is_array( $got ) ? array( 'rows' => (array) ( $got['rows'] ?? array() ), 'unmatched' => (int) ( $got['unmatched'] ?? 0 ), 'names' => (array) ( $got['names'] ?? array() ) ) : null;
	}

	/** The plain case: one dated column, one column that says whose. One statement; two or three over a change of the clocks. */
	public static function from_table( array $d, array $m, array $q ): ?array {
		global $wpdb;
		$who = self::who( $m['basis'], $m['nobody'], $q );
		if ( ! $who['raw'] && ZDP_Access::ALL !== $q['tier'] ) {
			return array( 'rows' => array() );
		}
		$table = $wpdb->prefix . preg_replace( '/[^A-Za-z0-9_]/', '', (string) $d['table'] );
		$col   = (string) $d['by'][ $q['rows'] ];
		$stamp = (string) $d['stamp'];
		$where = is_callable( $d['where'] ?? null ) ? (string) call_user_func( $d['where'], $q ) : (string) ( $d['where'] ?? '' );
		$n     = '' !== (string) ( $d['distinct'] ?? '' ) ? 'COUNT(DISTINCT ' . $d['distinct'] . ')' : 'COUNT(*)';
		// Everybody's names or codes are read for an administrator, so what belongs to nobody can be said; else only the rows asked for.
		$all   = ZDP_Access::ALL === $q['tier'] && 'account' !== $m['basis'];
		$num   = 'account' === $m['basis'];
		$in    = $all ? '' : " AND {$col} IN (" . implode( ',', array_fill( 0, count( $who['raw'] ), $num ? '%d' : '%s' ) ) . ')';
		$sum   = array();
		$left  = 0;
		foreach ( self::spans( (string) $d['clock'], (string) $q['from'], (string) $q['to'] ) as $span ) {
			$day  = 'day' === $d['clock'] ? $stamp : ( 0 === $span['shift'] ? "DATE({$stamp})" : 'DATE(DATE_ADD(' . $stamp . ', INTERVAL ' . (int) $span['shift'] . ' SECOND))' );
			$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every name and fragment is a fixed text of the app that owns the table (ZDP_Marks, "marks"); every value is a placeholder
				"SELECT {$col} AS whose, {$day} AS d, {$n} AS n FROM {$table} WHERE {$stamp} >= %s AND {$stamp} < %s{$where}{$in} GROUP BY whose, d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
				array_merge( array( $span['from'], $span['to'] ), $all ? array() : $who['raw'] )
			), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				error_log( 'Zorderz Dot Plot: ' . $m['key'] . ' could not be read from its table.' );
				return null;
			}
			foreach ( $rows as $r ) {
				$raw = $num ? (string) (int) $r['whose'] : self::fold( (string) $r['whose'] );
				$key = $who['row'][ $raw ] ?? null;
				if ( null === $key ) {
					$left += $all && '' !== $raw ? (int) $r['n'] : 0;
					continue;
				}
				$at         = $key . '|' . substr( (string) $r['d'], 0, 10 );
				$sum[ $at ] = ( $sum[ $at ] ?? 0 ) + (int) $r['n'];
			}
		}
		return array( 'rows' => self::rows_of( $sum ), 'unmatched' => $left );
	}

	/** [ 'key|day' => n ] as rows. */
	public static function rows_of( array $sum ): array {
		$out = array();
		foreach ( $sum as $at => $n ) {
			list( $key, $day ) = explode( '|', (string) $at, 2 );
			$out[]             = array( $key, $day, (int) $n );
		}
		return $out;
	}

	/** What an app sent to the outbox, read by the platform with its own rules, for the rows on the plot. */
	private static function from_events( array $m, array $q ): ?array {
		$r = ZDZ_Report_Sources::read( array( 'source' => $m['key'], 'entity' => $m['as'][ $q['rows'] ] ?? $q['rows'], 'axis' => 'count', 'window' => array( 'from' => $q['from'], 'to' => $q['to'] ), '__viewer' => $q['viewer'] ) );
		if ( empty( $r['ok'] ) ) {
			return null;
		}
		$people = ZDP_Access::PEOPLE === $q['rows'];
		$keys   = array_flip( array_map( 'strval', (array) $q['keys'] ) );
		$out    = array( 'rows' => array(), 'names' => array() );
		$label  = array_column( (array) $r['rows'], 'label', 'id' );
		foreach ( (array) $r['cells'] as $id => $days ) {
			$id  = (string) $id;
			$key = 0 === strpos( $id, '__' ) ? self::NOBODY : ( $people ? preg_replace( '/^p:/', '', $id ) : $id );
			if ( $people && ! isset( $keys[ $key ] ) ) {
				continue; // somebody this person does not see, or a code that is nobody's account
			}
			if ( ! $people && self::NOBODY !== $key ) {
				$out['names'][ $key ] = (string) ( $label[ $id ] ?? $id );
			}
			foreach ( (array) $days as $day => $n ) {
				$out['rows'][] = array( $key, (string) $day, (int) $n );
			}
		}
		return $out;
	}

	/* ── whose ──────────────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * What the column may hold for the rows on the plot, and the row each value stands for. A name two people share is
	 * nobody's: a person whose dots are missing can be asked about, dots on the wrong person's row cannot.
	 *
	 * @return array{raw:array,row:array<string,string>}
	 */
	public static function who( string $basis, bool $nobody, array $q ): array {
		$raw = array();
		$row = array();
		$two = array();
		foreach ( (array) $q['keys'] as $key ) {
			$key = (string) $key;
			if ( self::NOBODY === $key ) {
				if ( $nobody && 'account' === $basis ) {
					$raw[]    = 0;
					$row['0'] = self::NOBODY;
				}
				continue;
			}
			$has = 'account' === $basis ? array( (int) $key ) : ( 'code' === $basis ? self::codes_of( (int) $key ) : array( self::name_of( (int) $key ) ) );
			foreach ( $has as $v ) {
				$at = 'account' === $basis ? (string) $v : self::fold( (string) $v );
				if ( '' === $at ) {
					continue;
				}
				if ( isset( $row[ $at ] ) && $row[ $at ] !== $key ) {
					$two[ $at ] = true;
				}
				$row[ $at ] = $key;
				$raw[]      = $v;
			}
		}
		foreach ( array_keys( $two ) as $at ) {
			unset( $row[ $at ] );
		}
		$raw = array_values( array_unique( array_filter( $raw, static function ( $v ) use ( $row, $basis ) {
			return isset( $row[ 'account' === $basis ? (string) $v : self::fold( (string) $v ) ] );
		} ) ) );
		return array( 'raw' => $raw, 'row' => $row );
	}

	/** A name or a code as two of them are compared: the database does not tell capitals apart either. */
	private static function fold( string $s ): string {
		return mb_strtolower( trim( $s ), 'UTF-8' );
	}

	/** A person's salesperson codes: the Jobs app's list, else the platform's one. */
	public static function codes_of( int $uid ): array {
		if ( class_exists( 'ZJOB_Scope' ) && method_exists( 'ZJOB_Scope', 'sp_codes_for' ) ) {
			return ZJOB_Scope::sp_codes_for( $uid );
		}
		$c = class_exists( 'ZDZ_Salesperson_Code' ) ? strtoupper( trim( ZDZ_Salesperson_Code::get( $uid ) ) ) : '';
		return '' !== $c ? array( $c ) : array();
	}

	private static function name_of( int $uid ): string {
		$u = get_userdata( $uid );
		return $u ? trim( (string) $u->display_name ) : '';
	}

	/* ── when ───────────────────────────────────────────────────────────────────────────────────────────────── */

	public static function zone(): DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}

	/**
	 * The days from..to in a column's own clock: pieces of time over which one offset held, each with its two ends (the
	 * second is out) and how many seconds bring a time of the column to the business's day.
	 *
	 * @return array<int,array{from:string,to:string,shift:int}>
	 */
	public static function spans( string $clock, string $from, string $to, ?DateTimeZone $zone = null ): array {
		$utc = new DateTimeZone( 'UTC' );
		if ( 'day' === $clock || 'site' === $clock ) {
			$end = ( new DateTimeImmutable( $to . ' 12:00:00', $utc ) )->modify( '+1 day' )->format( 'Y-m-d' );
			$h   = 'day' === $clock ? '' : ' 00:00:00';
			return array( array( 'from' => $from . $h, 'to' => $end . $h, 'shift' => 0 ) );
		}
		$zone = $zone ?? self::zone();
		$a    = ( new DateTimeImmutable( $from . ' 00:00:00', $zone ) )->getTimestamp();
		$b    = ( new DateTimeImmutable( $to . ' 00:00:00', $zone ) )->modify( '+1 day' )->getTimestamp();
		$own  = 'server' === $clock ? self::server_offset() : 0;
		$cuts = array( $a );
		foreach ( (array) $zone->getTransitions( $a, $b ) as $i => $t ) {
			if ( $i > 0 && $t['ts'] > $a && $t['ts'] < $b ) {
				$cuts[] = (int) $t['ts'];
			}
		}
		$cuts[] = $b;
		$out    = array();
		for ( $i = 0; $i < count( $cuts ) - 1; $i++ ) {
			$out[] = array(
				'from'  => gmdate( 'Y-m-d H:i:s', $cuts[ $i ] + $own ),
				'to'    => gmdate( 'Y-m-d H:i:s', $cuts[ $i + 1 ] + $own ),
				'shift' => $zone->getOffset( ( new DateTimeImmutable( '@' . $cuts[ $i ] ) ) ) - $own,
			);
		}
		return $out;
	}

	/** How far the database server's own time is from UTC, in seconds. */
	private static function server_offset(): int {
		global $wpdb;
		$r = $wpdb->get_row( 'SELECT NOW() AS here, UTC_TIMESTAMP() AS utc', ARRAY_A );
		$a = strtotime( (string) ( $r['here'] ?? '' ) . ' UTC' );
		$b = strtotime( (string) ( $r['utc'] ?? '' ) . ' UTC' );
		return $a && $b ? (int) ( round( ( $a - $b ) / 60 ) * 60 ) : 0;
	}
}
