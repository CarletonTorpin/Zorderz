<?php
/**
 * What may cross the totals door (ZCH_Agg), in either direction. No WordPress and no memory: lists and rules only.
 *
 *   clean_spec()    a spec rebuilt from a list of what this level allows. Any other key or value refuses the whole spec:
 *                   nothing is dropped quietly, so nobody gets an answer to a question they did not ask.
 *   shape()         the hub's answer rebuilt from the fields this level has: a title, chips, the "read as" lines, a
 *                   caption, notes, rows of [period, group, figure] and a total. Nothing else the hub might send is passed
 *                   on. The hub holds the same rules; this is the second lock.
 *   shape_vocab()   the closed lists a spec may use, rebuilt the same way.
 *   reply_labels()  which of the business's own labels a reply holds, for Privacy View (see there).
 *
 * THE SMALL-GROUP RULE, as held here. A group of fewer than the least number of customers (5, or more where the hub is
 * set to more) has no figure and is not listed or counted: listed, it would say that it is not empty. So a row passes
 * only with its flag exactly false and a number for its figure, a count of customers below the least is not passed on,
 * and an answer with no row left reads "fewer than 5", as the hub's own does.
 *
 * THE TOTAL. A total that counts each job or customer once, less ONE row, is the figure of everybody outside that row, and
 * that can be one customer. So a table in which a job or a customer can be in two rows (overlaps()) has no total here,
 * whatever was sent; any other table has one only when it is the rows' own sum, which says nothing that the rows do not;
 * and where a row was not passed on there is none.
 *
 * The sentences below are compared word for word by Privacy View and by the assistant, on both ends, so they are said
 * exactly as they stand here.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Agg_Shape {

	const REFUSAL = 'Not available at this access level';
	const TOO_BIG = 'That is too many groups to show at once. Ask for a shorter period or fewer groups.';

	/**
	 * Characters nobody types and nobody sees: controls, format marks, private-use and unassigned code points, line and
	 * paragraph separators, and the fillers, joiners and variation selectors that are not drawn. One of them inside an
	 * e-mail address, a phone number or a name splits it for a rule while it still reads whole on the screen. Taken out of
	 * everything that leaves (text()); a refusal in anything that comes in.
	 */
	const UNSEEN = '\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}';

	const MAX_LIST  = 40;       // values in one filter (the hub's own limit).
	const MAX_ROWS  = 4000;     // rows in one reply (the hub's own limit).
	const MIN_FLOOR = 5;        // the smallest group that ever has a figure: never lower, whatever is sent.

	const MEASURES     = array( 'jobs', 'customers', 'units', 'revenue', 'avg_job' );
	const MONEY        = array( 'revenue', 'avg_job' );
	const GRAINS       = array( 'none', 'year', 'month' );
	const SPLIT        = '/^(?:none|area|zip|product|tag_[a-z0-9_]{1,40})$/D';
	const LIST_FILTERS = array( 'areas', 'zips', 'regions', 'products', 'work_types', 'tags', 'exclude_areas', 'exclude_products', 'exclude_work_types', 'exclude_tags' );
	const SPEC_KEYS    = array( 'measure', 'periods', 'grain', 'split', 'filters' );
	/** One period: a month or longer, never a day or a week. */
	const YM           = '(?:19|20)[0-9]{2}(?:-(?:q[1-4]|h[12]|winter|spring|summer|fall|(?:0[1-9]|1[0-2])))?';
	/** A job-size bound is one of these and nothing between: a bound moved a cent at a time would read out single invoices. */
	const SIZES        = array( 100, 250, 500, 750, 1000, 1500, 2000, 2500, 3000, 4000, 5000, 7500, 10000, 15000, 20000, 25000, 50000, 100000 );
	const CHIPS        = array( 'measure', 'when', 'town', 'region', 'zip', 'product', 'work', 'detail', 'not', 'payment', 'size', 'split', 'grain' );
	/** The heads of the hub's "read as" lines at this level: a line under any other is not passed on. */
	const HEADS        = array( 'Measure', 'Dates', 'Products', 'Details', 'Work', 'Towns', 'Region', 'ZIP codes', 'Left out', 'Job size', 'Split' );
	/** The hub's fixed notes, %d the reply's least group: no other sentence is passed on as a note. */
	const NOTES        = array(
		'A group with fewer than %d customers is never listed here and is in no total.',
		'A job can carry several details, so these groups overlap.',
		'A job covering two products counts once under each product.',
		'There is no total for this table: a job or a customer can be in more than one of its groups.',
		'Units include estimates where a line has one price for a whole lot.',
		'Some jobs have no unit count; they are left blank, not zero.',
	);

	/* ── a spec on its way to the hub ───────────────────────────────────── */

	/** Is this one period a month or longer? (The hub checks again, and that its records can answer it.) */
	public static function period_ok( $token ): bool {
		if ( ! is_string( $token ) || '..' === $token ) {
			return false;
		}
		// Not "mtd" or "qtd": the running month and quarter are never whole months.
		return 1 === preg_match( '/^(?:all|ytd|this_year|last_[0-9]{1,3}[my]|' . self::YM . '|(?:' . self::YM . '|start)?\.\.(?:' . self::YM . '|now|today)?)$/D', $token );
	}

	/** One value of a filter, as text() would write it and at most 80 characters. */
	private static function value_ok( $x ): bool {
		return is_string( $x ) && '' !== $x && strlen( $x ) <= 240 && mb_check_encoding( $x, 'UTF-8' ) && mb_strlen( $x, 'UTF-8' ) <= 80
			&& 1 === preg_match( '/^[^' . self::UNSEEN . ']+$/Du', $x );
	}

	/** The filters of a spec, rebuilt; null when anything in them is not this level's. */
	private static function clean_filters( $raw, bool $money ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > 16 ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $k => $v ) {
			$k = (string) $k;
			if ( in_array( $k, self::LIST_FILTERS, true ) ) {
				if ( null === $v || array() === $v || '' === $v ) {
					continue;
				}
				if ( ! is_array( $v ) || count( $v ) > self::MAX_LIST || array_values( $v ) !== $v ) {
					return null;
				}
				foreach ( $v as $x ) {
					if ( ! self::value_ok( $x ) || ( 'zips' === $k && 1 !== preg_match( '/^[0-9]{5}$/D', $x ) ) ) {
						return null;
					}
				}
				$out[ $k ] = array_values( array_unique( $v ) );
			} elseif ( 'payment' === $k ) {
				if ( null === $v || '' === $v || 'any' === $v ) {
					continue;
				}
				if ( 'paid' !== $v && 'unpaid' !== $v ) {
					return null;
				}
				$out[ $k ] = $v;
			} elseif ( 'job_min' === $k || 'job_max' === $k ) {
				if ( null === $v ) {
					continue;
				}
				if ( ! $money || null === self::number( $v ) || ! in_array( (float) $v, array_map( 'floatval', self::SIZES ), true ) ) {
					return null;
				}
				$out[ $k ] = (float) $v;
			} else {
				return null;
			}
		}
		return $out;
	}

	/**
	 * A spec rebuilt from the allow-list, or null (refused): measure, periods (one), grain, split and filters. What is not
	 * said reads as the hub reads it (jobs, all years, no time split, no grouping). A dollar measure or a job-size bound
	 * only with $money.
	 */
	public static function clean_spec( $raw, $money ): ?array {
		if ( ! is_array( $raw ) || ! $raw || array_diff( array_map( 'strval', array_keys( $raw ) ), self::SPEC_KEYS ) ) {
			return null;
		}
		$measure = array_key_exists( 'measure', $raw ) ? $raw['measure'] : 'jobs';
		if ( ! is_string( $measure ) || ! in_array( $measure, self::MEASURES, true ) || ( ! $money && in_array( $measure, self::MONEY, true ) ) ) {
			return null;
		}
		$out = array( 'measure' => $measure );
		if ( array_key_exists( 'periods', $raw ) ) {
			$p = is_string( $raw['periods'] ) ? array( $raw['periods'] ) : $raw['periods'];
			if ( ! is_array( $p ) || 1 !== count( $p ) || ! isset( $p[0] ) || ! is_string( $p[0] ) ) {
				return null;
			}
			$token = strtolower( trim( $p[0] ) );
			if ( ! self::period_ok( $token ) ) {
				return null;
			}
			if ( 'all' !== $token ) {
				$out['periods'] = array( $token );
			}
		}
		if ( isset( $raw['grain'] ) ) {
			if ( ! is_string( $raw['grain'] ) || ! in_array( $raw['grain'], self::GRAINS, true ) ) {
				return null;
			}
			if ( 'none' !== $raw['grain'] ) {
				$out['grain'] = $raw['grain'];
			}
		}
		if ( isset( $raw['split'] ) ) {
			if ( ! is_string( $raw['split'] ) || 1 !== preg_match( self::SPLIT, $raw['split'] ) ) {
				return null;
			}
			if ( 'none' !== $raw['split'] ) {
				$out['split'] = $raw['split'];
			}
		}
		if ( isset( $raw['filters'] ) ) {
			$filters = self::clean_filters( $raw['filters'], (bool) $money );
			if ( null === $filters ) {
				return null;
			}
			if ( $filters ) {
				$out['filters'] = $filters;
			}
		}
		return $out;
	}

	/* ── small readers ──────────────────────────────────────────────────── */

	/**
	 * A line of text as it may leave: one line, no angle brackets (the page writes text, and a field with a tag in it is
	 * read as HTML on the way), nothing unseen (UNSEEN), every kind of space one plain space, at most $max characters.
	 */
	protected static function text( $v, int $max ): string {
		if ( ! is_string( $v ) || ! mb_check_encoding( $v, 'UTF-8' ) ) {
			return '';
		}
		$s = (string) preg_replace( '/[\t\n\r\x0B\f\p{Zl}\p{Zp}]+/u', ' ', $v );      // a line break of any kind is a space ...
		$s = (string) preg_replace( '/[' . self::UNSEEN . ']+/u', '', $s );           // ... then nothing unseen ...
		$s = trim( (string) preg_replace( '/[<>\p{Z}\s]+/u', ' ', $s ) );             // ... then one plain space for any run of them.
		return mb_substr( $s, 0, $max, 'UTF-8' );
	}

	/** Up to $most lines of a list, each as text() writes it. */
	protected static function texts( $v, int $max, int $most ): array {
		$out = array();
		foreach ( is_array( $v ) ? array_slice( array_values( $v ), 0, $most ) : array() as $x ) {
			$t = self::text( $x, $max );
			if ( '' !== $t ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/** { key, label } with a key of the given form, or null. */
	private static function pair( $v, string $key_form ): ?array {
		if ( ! is_array( $v ) || ! is_string( $v['key'] ?? null ) || 1 !== preg_match( $key_form, $v['key'] ) ) {
			return null;
		}
		return array( 'key' => $v['key'], 'label' => self::text( $v['label'] ?? '', 60 ) );
	}

	private static function one_of( array $words ): string {
		return '/^(?:' . implode( '|', $words ) . ')$/D';
	}

	private static function day( $v ): string {
		return is_string( $v ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $v ) ? $v : '';
	}

	/** A figure as it came, or null when it is not a number. */
	private static function number( $v ) {
		return ( is_int( $v ) || is_float( $v ) ) && is_finite( (float) $v ) ? $v : null;
	}

	/** A whole number of things, 0 for anything else. */
	private static function count_of( $v ): int {
		return ( is_int( $v ) && $v >= 0 ) || ( is_float( $v ) && $v >= 0 && floor( $v ) === $v ) ? (int) $v : 0;
	}

	/** The least group a reply names, never below the floor. */
	private static function least( $v ): int {
		return max( self::MIN_FLOOR, self::count_of( $v ) );
	}

	protected static function not_available(): array {
		return array( 'status' => 'not_available', 'message' => self::REFUSAL );
	}

	/* ── the hub's answer ───────────────────────────────────────────────── */

	/**
	 * Can one job or one customer be in two rows of this table? Distinct customers in any table (a customer has jobs in two
	 * years, two towns, two products); any grouping by a detail (a line carries two tags of one group); jobs and the
	 * average job by product (a job covers two products).
	 */
	public static function overlaps( $measure, $split ): bool {
		return 'customers' === $measure || 0 === strpos( (string) $split, 'tag_' ) || ( 'product' === $split && in_array( $measure, array( 'jobs', 'avg_job' ), true ) );
	}

	/** A "read as" line stands under one of the hub's own heads at this level ("Towns: ..."), or it is not passed on. */
	private static function head_of( $line ): string {
		$at = is_string( $line ) ? strpos( $line, ': ' ) : false;
		return false !== $at && in_array( substr( $line, 0, $at ), self::HEADS, true ) ? substr( $line, 0, $at ) : '';
	}

	/**
	 * The caption is the hub's one sentence, "Largest: <a group, a period or a ZIP code the rows hold>, <figure>.", its
	 * figure a row's own under that name. Anything else is no caption: nothing about a group that does not show, no free
	 * words, and no figure that is not on the table.
	 *
	 * The hub writes the figure as its own settings say the business does: "$1,234.50", "€1.234,50", "kr1 234,50" or
	 * "CHF 1’234.50". Each of the four reads one way only: thousands stand in threes, cents are one or two digits after the
	 * other mark. The sign is a currency's, or the business's own (letters otherwise would be words).
	 */
	private static function caption( string $said, array $rows ): string {
		$own  = class_exists( 'ZDZ_Business_Profile', false ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '';
		$sign = '(?:' . ( '' !== $own ? preg_quote( $own, '/' ) . '|' : '' ) . '\p{Sc}) ?';
		if ( 1 !== preg_match( '/^Largest: (.+), (?:' . $sign . ')?(-?)([0-9]{1,3}(?:([,.\x{2019} ])[0-9]{3})(?:\4[0-9]{3})*|[0-9]+)(?:(?!\4)[.,]([0-9]{1,2}))?\.$/Du', $said, $m ) ) {
			return '';
		}
		$figure = (float) ( $m[2] . preg_replace( '/[^0-9]/', '', $m[3] ) . '.' . ( $m[5] ?? '' ) );
		foreach ( $rows as $r ) {
			$names = array( $r[0], $r[1] );
			if ( 1 === preg_match( '/^[0-9]{5}(?: |$)/', $r[1] ) ) {
				$names[] = 'ZIP ' . substr( $r[1], 0, 5 );
			}
			if ( in_array( $m[1], $names, true ) && abs( (float) $r[2] - $figure ) < 0.005 ) {
				return $said;
			}
		}
		return '';
	}

	/**
	 * The total of the rows that show, or null (THE TOTAL, at the top). Of one row it is that same group's figures: its
	 * figure must be the row's, and its customers or jobs too when that is what the row counts. One that is not may be the
	 * groups' that do not show.
	 */
	private static function total( $t, array $rows, string $measure, string $split, bool $money ): ?array {
		if ( ! is_array( $t ) || null === self::number( $t['value'] ?? null ) ) {
			return null;
		}
		$out  = array( 'value' => $t['value'] );
		$near = 'units' === $measure ? 0.51 : 0.006;      // units are shown rounded.
		if ( 1 === count( $rows ) ) {
			$one = (float) $rows[0][2];
			if ( abs( $one - (float) $t['value'] ) > $near || ( in_array( $measure, array( 'customers', 'jobs' ), true ) && (float) self::count_of( $t[ $measure ] ?? null ) !== $one ) ) {
				return null;
			}
			foreach ( array( 'customers', 'jobs' ) as $k ) {
				if ( array_key_exists( $k, $t ) ) {
					$out[ $k ] = self::count_of( $t[ $k ] );
				}
			}
			if ( $money && null !== self::number( $t['revenue'] ?? null ) ) {
				$out['revenue'] = $t['revenue'];
			}
			return $out;
		}
		if ( self::overlaps( $measure, $split ) ) {
			return null;
		}
		return 'avg_job' === $measure || abs( array_sum( array_column( $rows, 2 ) ) - (float) $t['value'] ) <= $near ? $out : null;
	}

	/** Names the rows hold, in the hub's order. A name with no row is left out: alone it would say that the group is there. */
	private static function named( $list, int $max, array $have ): array {
		$have = array_fill_keys( $have, true );
		$out  = array();
		foreach ( self::texts( $list, $max, self::MAX_ROWS ) as $x ) {
			if ( isset( $have[ $x ] ) ) {
				$out[ $x ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out + $have ) );
	}

	/**
	 * The hub's answer, rebuilt from the fields this level has. Anything this class does not know reads as a refusal.
	 * status: ok | small (no group of the least size: the question itself, or every group of its table) | too_big |
	 * not_available.
	 */
	public static function shape( $d, $money ): array {
		$status = is_array( $d ) && is_string( $d['status'] ?? null ) ? $d['status'] : '';
		if ( 'too_big' === $status ) {
			return array( 'status' => 'too_big', 'message' => self::TOO_BIG );
		}
		if ( 'ok' !== $status && 'small' !== $status ) {
			return self::not_available();
		}
		$measure = self::pair( $d['measure'] ?? null, self::one_of( self::MEASURES ) );
		$split   = self::pair( $d['split'] ?? null, self::SPLIT );
		$grain   = self::pair( $d['grain'] ?? null, self::one_of( self::GRAINS ) );
		if ( ! $measure || ! $split || ! $grain || ( ! $money && in_array( $measure['key'], self::MONEY, true ) ) ) {
			return self::not_available();
		}
		$meta  = is_array( $d['meta'] ?? null ) ? $d['meta'] : array();
		$min   = self::least( $meta['min_customers'] ?? 0 );
		$chips = array();
		foreach ( is_array( $d['chips'] ?? null ) ? array_slice( array_values( $d['chips'] ), 0, 60 ) : array() as $c ) {
			$label = is_array( $c ) ? self::text( $c['label'] ?? '', 90 ) : '';
			if ( '' !== $label && in_array( $c['k'] ?? null, self::CHIPS, true ) ) {
				$chips[] = array( 'kind' => $c['k'], 'label' => $label );
			}
		}
		// The spec said back (the card may fill its pickers from it) passes the same list as a spec that is sent, and every
		// value in it must be what text() would write; else it is not said back at all.
		$spec  = self::clean_spec( $d['spec'] ?? null, $money );
		$plain = null !== $spec;
		if ( $plain ) {
			array_walk_recursive(
				$spec,
				function ( $v ) use ( &$plain ) {
					$plain = $plain && ( ! is_string( $v ) || self::text( $v, 240 ) === $v );
				}
			);
		}
		$out = array(
			'status'        => $status,
			'kind'          => 'number' === ( $d['intent'] ?? '' ) ? 'number' : 'chart',
			'title'         => self::text( $d['title'] ?? '', 200 ),
			'chips'         => $chips,
			'read_as'       => array_values( array_filter( self::texts( $d['read_as'] ?? null, 160, 12 ), array( __CLASS__, 'head_of' ) ) ),
			'measure'       => $measure,
			'split'         => $split,
			'grain'         => $grain,
			'spec'          => $plain ? $spec : new stdClass(),
			'min_customers' => $min,
			'meta'          => array( 'date' => self::day( $meta['through'] ?? null ) ),       // the last day counted.
		);
		if ( 'small' === $status ) {
			return $out;
		}
		if ( ! is_array( $d['rows'] ?? null ) || count( $d['rows'] ) > self::MAX_ROWS ) {
			return array( 'status' => 'too_big', 'message' => self::TOO_BIG );
		}
		$rows = array();
		foreach ( $d['rows'] as $r ) {
			$r      = is_array( $r ) ? array_values( $r ) : array();
			$period = self::text( $r[0] ?? '', 20 );
			$group  = self::text( $r[1] ?? '', 90 );
			if ( 4 !== count( $r ) || '' === $period || '' === $group ) {
				return self::not_available();
			}
			if ( false === $r[3] && null !== self::number( $r[2] ) && ( 'customers' !== $measure['key'] || $r[2] >= $min ) ) {
				$rows[] = array( $period, $group, $r[2], false );
			}
		}
		$whole = count( $rows ) === count( $d['rows'] );            // was every row the hub sent passed on?
		$t     = is_array( $d['total'] ?? null ) ? $d['total'] : array();
		if ( $whole && 1 === count( $rows ) && array_key_exists( 'customers', $t ) && self::count_of( $t['customers'] ) < $min ) {
			$rows = array();                                         // one figure, and the hub itself says it is of too few customers.
		}
		if ( ! $rows ) {
			// An answer of "ok" with nothing in it would say that something is there.
			$out['status'] = 'small';
			return $out;
		}
		$notes = array();
		foreach ( self::NOTES as $n ) {
			$notes[] = sprintf( $n, $min );
		}
		$out['caption'] = $whole ? self::caption( self::text( $d['caption'] ?? '', 300 ), $rows ) : '';
		$out['notes']   = array_values( array_intersect( self::texts( $d['notes'] ?? null, 300, 8 ), $notes ) );
		$out['periods'] = self::named( $d['periods'] ?? null, 20, array_column( $rows, 0 ) );
		$out['groups']  = self::named( $d['groups'] ?? null, 90, array_column( $rows, 1 ) );
		$out['rows']    = $rows;
		$out['total']   = $whole ? self::total( $t, $rows, $measure['key'], $split['key'], (bool) $money ) : null;
		return $out;
	}

	/** The hub's lists, rebuilt the same way; null when they are not lists this level knows. $ask: may this person ask in words? */
	public static function shape_vocab( $d, $money, $ask ): ?array {
		if ( ! is_array( $d ) || 'ok' !== ( $d['status'] ?? '' ) || ! is_array( $d['filters'] ?? null ) ) {
			return null;
		}
		$pairs    = function ( $list, string $form ): array {
			$out = array();
			foreach ( is_array( $list ) ? array_slice( array_values( $list ), 0, 60 ) : array() as $x ) {
				$out[] = self::pair( $x, $form );
			}
			return array_values( array_filter( $out ) );
		};
		$measures = array_values(
			array_filter(
				$pairs( $d['measures'] ?? null, self::one_of( self::MEASURES ) ),
				function ( $m ) use ( $money ) {
					return $money || ! in_array( $m['key'], self::MONEY, true );
				}
			)
		);
		if ( ! $measures ) {
			return null;
		}
		$f    = $d['filters'];
		$tags = array();
		foreach ( is_array( $f['tags'] ?? null ) ? array_slice( array_values( $f['tags'] ), 0, 40 ) : array() as $g ) {
			if ( is_array( $g ) && is_string( $g['split'] ?? null ) && 1 === preg_match( '/^tag_[a-z0-9_]{1,40}$/D', $g['split'] ) ) {
				$tags[] = array( 'group' => self::text( $g['group'] ?? '', 60 ), 'split' => $g['split'], 'tags' => self::texts( $g['tags'] ?? null, 80, 200 ) );
			}
		}
		$zips  = array_values( preg_grep( '/^[0-9]{5}$/D', array_filter( is_array( $f['zips'] ?? null ) ? array_slice( $f['zips'], 0, 2000 ) : array(), 'is_string' ) ) );
		$years = is_array( $d['years'] ?? null ) ? array_values( $d['years'] ) : array();
		$span  = 2 === count( $years ) && is_int( $years[0] ) && is_int( $years[1] ) && $years[0] >= 1990 && $years[0] <= $years[1] && $years[1] <= 2100;
		$sized = $money && ! empty( $f['job_size'] );
		$sent  = array_map( 'floatval', array_filter( is_array( $f['job_sizes'] ?? null ) ? $f['job_sizes'] : array(), 'is_numeric' ) );
		return array(
			'status'        => 'ok',
			'min_customers' => self::least( $d['min_customers'] ?? 0 ),
			'ask'           => $ask && ! empty( $d['reader'] ),
			'measures'      => $measures,
			'grains'        => $pairs( $d['grains'] ?? null, self::one_of( self::GRAINS ) ),
			'splits'        => $pairs( $d['splits'] ?? null, self::SPLIT ),
			'filters'       => array(
				'areas'      => self::texts( $f['areas'] ?? null, 80, 500 ),
				'regions'    => self::texts( $f['regions'] ?? null, 80, 100 ),
				'zips'       => $zips,
				'zip_places' => self::texts( $f['zip_places'] ?? null, 80, 2000 ),
				'products'   => self::texts( $f['products'] ?? null, 80, 200 ),
				'work_types' => self::texts( $f['work_types'] ?? null, 80, 100 ),
				'tags'       => $tags,
				'payment'    => array( 'any', 'paid', 'unpaid' ),
				'job_size'   => $sized,
				'job_sizes'  => $sized ? array_values( array_intersect( self::SIZES, $sent ) ) : array(),
			),
			'years'         => $span ? $years : array(),
			'meta'          => array( 'date' => self::day( $d['through'] ?? null ) ),
		);
	}

	/* ── the business's own labels, for Privacy View ────────────────────── */

	/**
	 * Does this look like a label of the lists? A label given to Privacy View is spared its guess at names, so one that
	 * holds an "@", a telephone number, five digits in a row or a web address's shape (a dot and no space) is not given,
	 * and is read like any text.
	 */
	public static function label_like( $x ): bool {
		return is_string( $x ) && '' !== $x && self::text( $x, 90 ) === $x && false === strpos( $x, '@' )
			&& 0 === preg_match( '/[0-9]{5}|(?<![0-9])\(?[0-9]{3}\)?[ .\-]{0,2}[0-9]{3}[ .\-]{1,2}[0-9]{4}(?![0-9])/', $x )
			&& ( false === strpos( $x, '.' ) || false !== strpos( $x, ' ' ) );
	}

	/** Every label of the lists that looks like one: towns, regions, places, products, work types, tags, measures, groupings. */
	public static function labels_of( $v ): array {
		if ( ! is_array( $v ) || ! is_array( $v['filters'] ?? null ) ) {
			return array();
		}
		$f   = $v['filters'];
		$out = array();
		foreach ( array( 'areas', 'regions', 'zip_places', 'products', 'work_types' ) as $k ) {
			$out = array_merge( $out, array_values( (array) ( $f[ $k ] ?? array() ) ) );
		}
		foreach ( (array) ( $f['tags'] ?? array() ) as $g ) {
			$out = array_merge( $out, array( $g['group'] ?? '' ), array_values( (array) ( $g['tags'] ?? array() ) ) );
		}
		foreach ( array( 'measures', 'grains', 'splits' ) as $k ) {
			$out = array_merge( $out, array_column( (array) ( $v[ $k ] ?? array() ), 'label' ) );
		}
		return array_values( array_unique( array_filter( $out, array( __CLASS__, 'label_like' ) ) ) );
	}

	/** Every text of one reply that may be a label: of its groups, chips, measure, grouping and time split; or, of the lists, all. */
	private static function labels_in( array $body ): array {
		if ( isset( $body['measures'] ) ) {
			return self::labels_of( $body );
		}
		$out = array();
		foreach ( array( 'measure', 'split', 'grain' ) as $k ) {
			$out[] = is_array( $body[ $k ] ?? null ) ? ( $body[ $k ]['label'] ?? '' ) : '';
		}
		foreach ( (array) ( $body['groups'] ?? array() ) as $g ) {
			$out[] = $g;
			if ( is_string( $g ) && 1 === preg_match( '/^[0-9]{5} (.+)$/Du', $g, $m ) ) {
				$out[] = $m[1];                       // the place after a ZIP code.
			}
		}
		foreach ( (array) ( $body['chips'] ?? array() ) as $c ) {
			$l     = is_array( $c ) && is_string( $c['label'] ?? null ) ? $c['label'] : '';
			$out[] = $l;
			$out[] = 0 === strpos( $l, 'Not ' ) ? substr( $l, 4 ) : '';
		}
		return array_filter( $out, 'is_string' );
	}

	/**
	 * What Privacy View need not hide in one reply: of the kept lists' labels only those THIS reply holds (so a name made of
	 * other words on the lists is still caught), the heads of its "read as" lines with their colon (bare, the word would be
	 * spared wherever it stood), and the fixed sentences it holds, its notes and its message. $fixed: those messages.
	 */
	public static function reply_labels( $body, $lists, array $fixed = array() ): array {
		if ( ! is_array( $body ) ) {
			return array();
		}
		$out = in_array( $body['message'] ?? null, $fixed, true ) ? array( $body['message'] ) : array();
		$min = self::least( $body['min_customers'] ?? 0 );
		foreach ( self::NOTES as $n ) {
			if ( in_array( sprintf( $n, $min ), (array) ( $body['notes'] ?? array() ), true ) ) {
				$out[] = sprintf( $n, $min );
			}
		}
		$known = self::labels_of( $lists );
		if ( $known ) {
			$out = array_merge( $out, array_intersect( $known, self::labels_in( $body ) ) );
			foreach ( (array) ( $body['read_as'] ?? array() ) as $line ) {
				$head = self::head_of( $line );
				if ( '' !== $head ) {
					$out[] = $head . ':';
				}
			}
		}
		return array_values( array_unique( $out ) );
	}
}
