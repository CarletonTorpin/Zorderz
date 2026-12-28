<?php
/**
 * ZDP_Spec: what a plot is, and whether it can be drawn. A plot is described by a small array, whoever wrote it: the form,
 * the Ai, or a saved plot. Nothing in it is trusted: every field is held against what is registered on this site, and what
 * does not fit is refused with a sentence, never guessed at or quietly dropped.
 *
 *   rows    [ entity ]                       a kind of row (ZDP_Rows)
 *   window  [ last ] or [ from, to ]         the days: the last n (7 to 366, today included), or two dates
 *   marks   [ key, … ]                       up to three marks, or up to four steps of one thing
 *   draw    dots | spans | density           a dot a day; the wait between two steps of one thing; one mark, darker for more
 *   group   [ key, … ]                       at most two
 *   sort    [ by, dir ]
 *   top     n                                only the first n rows, 0 for all
 *   title                                    its name
 *
 * WHY THREE MARKS. Three can be told apart by everybody, also without colour. A fourth cannot, unless the marks are steps of one
 * thing: then they are one colour in four strengths, and their order says which is which.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Spec {

	const MARKS       = 3;
	const STEPS       = 4;
	const DRAW        = array( 'dots', 'spans', 'density' );
	const DAYS_LEAST  = 7;
	const DAYS_MOST   = 366;
	const DAYS_USUAL  = 84;
	const FIELDS      = array( 'rows', 'window', 'marks', 'draw', 'group', 'sort', 'top', 'title' );

	/**
	 * The plot, whole and in its shape, with `family` (the thing its marks are steps of, or ''), or why it cannot be drawn.
	 *
	 * @param mixed $in
	 * @return array|WP_Error
	 */
	public static function check( $in ) {
		if ( is_string( $in ) ) {
			$in = json_decode( $in, true );
		}
		if ( ! is_array( $in ) ) {
			return self::no( __( 'That is not a plot.', 'zorderz' ) );
		}
		foreach ( array_keys( $in ) as $k ) {
			if ( ! in_array( $k, self::FIELDS, true ) ) {
				/* translators: %s: a field's name */
				return self::no( sprintf( __( 'A plot has no field called “%s”.', 'zorderz' ), self::word( $k ) ) );
			}
		}

		$rows = ZDZ_Report_Spec::slug( is_array( $in['rows'] ?? null ) ? ( $in['rows']['entity'] ?? '' ) : ( $in['rows'] ?? '' ) );
		$kind = ZDP_Rows::get( $rows );
		if ( ! $kind ) {
			$have = array_column( ZDP_Rows::all(), 'label' );
			return self::no( $have
				/* translators: %s: a list, for example "A person on the team, A job" */
				? sprintf( __( 'Nothing here can be a row like that. A row can be: %s.', 'zorderz' ), implode( ', ', $have ) )
				: __( 'There is nothing to plot on this site yet.', 'zorderz' ) );
		}

		$window = self::window( is_array( $in['window'] ?? null ) ? $in['window'] : array() );
		if ( is_wp_error( $window ) ) {
			return $window;
		}

		$marks = array();
		foreach ( is_array( $in['marks'] ?? null ) ? array_values( $in['marks'] ) : array() as $key ) {
			$key = ZDZ_Report_Spec::slug( is_scalar( $key ) ? (string) $key : '' );
			$m   = ZDP_Marks::get( $key );
			if ( ! $m ) {
				/* translators: %s: a mark's key, for example "estimate.sent" */
				return self::no( sprintf( __( 'Nothing on this site is called “%s”. The app it comes from may be switched off.', 'zorderz' ), self::word( $key ) ) );
			}
			if ( ! in_array( $rows, $m['rows'], true ) ) {
				/* translators: 1: a mark ("Survey sent"), 2: a kind of row ("A job") */
				return self::no( sprintf( __( '“%1$s” does not go on rows of this kind (%2$s).', 'zorderz' ), $m['label'], $kind['label'] ) );
			}
			$marks[ $key ] = $m;
		}
		if ( ! $marks ) {
			return self::no( __( 'Pick at least one thing a dot means.', 'zorderz' ) );
		}
		// In the register's order, so the steps of one thing always read in their order.
		$marks  = array_intersect_key( ZDP_Marks::all(), $marks );
		$family = self::steps_of( $marks );
		$most   = '' !== $family ? self::STEPS : self::MARKS;
		if ( count( $marks ) > $most ) {
			return self::no( '' !== $family
				? __( 'Four steps are the most one plot can show: a fifth cannot be told from the one beside it.', 'zorderz' )
				: __( 'Three things are the most one plot can show, or four when they are steps of one thing. Make a second plot for the rest.', 'zorderz' ) );
		}

		$draw = is_scalar( $in['draw'] ?? 'dots' ) ? (string) ( $in['draw'] ?? 'dots' ) : '';
		if ( ! in_array( $draw, self::DRAW, true ) ) {
			return self::no( __( 'A plot can be drawn as dots, as waiting times, or by how many.', 'zorderz' ) );
		}
		if ( 'spans' === $draw && ( '' === $family || count( $marks ) < 2 ) ) {
			return self::no( __( 'A waiting time lies between two steps of one thing. These are not steps of one thing.', 'zorderz' ) );
		}
		if ( 'density' === $draw && count( $marks ) > 1 ) {
			return self::no( __( 'Darker for more works for one thing at a time.', 'zorderz' ) );
		}

		$group = array();
		foreach ( (array) ( $in['group'] ?? array() ) as $g ) {
			$g = is_scalar( $g ) ? (string) $g : '';
			if ( ! isset( $kind['groups'][ $g ] ) ) {
				return self::no( $kind['groups']
					/* translators: %s: a list, for example "Role" */
					? sprintf( __( 'These rows can be grouped by: %s.', 'zorderz' ), implode( ', ', $kind['groups'] ) )
					: __( 'These rows cannot be grouped.', 'zorderz' ) );
			}
			$group[ $g ] = $g;
		}
		if ( count( $group ) > 2 ) {
			return self::no( __( 'Group by two things at most.', 'zorderz' ) );
		}

		$sort  = is_array( $in['sort'] ?? null ) ? $in['sort'] : array();
		$by    = is_scalar( $sort['by'] ?? 'first' ) ? (string) ( $sort['by'] ?? 'first' ) : '';
		$sorts = $kind['sorts'] + ZDP_Rows::dot_sorts();
		if ( ! isset( $sorts[ $by ] ) ) {
			/* translators: %s: a list, for example "Name, Most recent" */
			return self::no( sprintf( __( 'These rows can be sorted by: %s.', 'zorderz' ), implode( ', ', $sorts ) ) );
		}

		return array(
			'rows'   => $rows,
			'window' => $window,
			'marks'  => array_keys( $marks ),
			'draw'   => $draw,
			'group'  => array_values( $group ),
			'sort'   => array( 'by' => $by, 'dir' => 'desc' === strtolower( is_scalar( $sort['dir'] ?? '' ) ? (string) ( $sort['dir'] ?? '' ) : '' ) ? 'desc' : 'asc' ),
			'top'    => max( 0, min( 1000, (int) ( is_scalar( $in['top'] ?? 0 ) ? $in['top'] ?? 0 : 0 ) ) ),
			'title'  => self::line( $in['title'] ?? '', 200 ),
			'family' => $family,
		);
	}

	/** What all these marks are steps of, or ''. One mark alone is no sequence. */
	public static function steps_of( array $marks ): string {
		$of = array_values( array_unique( array_column( $marks, 'family' ) ) );
		return count( $marks ) > 1 && 1 === count( $of ) ? (string) $of[0] : '';
	}

	/** @return array|WP_Error [ last ] or [ from, to ] */
	private static function window( array $w ) {
		$from = is_scalar( $w['from'] ?? null ) ? trim( (string) $w['from'] ) : '';
		$to   = is_scalar( $w['to'] ?? null ) ? trim( (string) $w['to'] ) : '';
		if ( '' !== $from || '' !== $to ) {
			$ok = ZDZ_Report_Spec::ymd( $from ) && ZDZ_Report_Spec::ymd( $to ) && $from <= $to;
			$n  = $ok ? self::days_between( $from, $to ) : 0;
			if ( ! $ok ) {
				return self::no( __( 'Give two dates, the first one before the second.', 'zorderz' ) );
			}
			if ( $n < self::DAYS_LEAST || $n > self::DAYS_MOST ) {
				return self::no( self::span_words() );
			}
			return array( 'from' => $from, 'to' => $to );
		}
		$last = is_numeric( $w['last'] ?? self::DAYS_USUAL ) ? (int) ( $w['last'] ?? self::DAYS_USUAL ) : 0;
		return $last < self::DAYS_LEAST || $last > self::DAYS_MOST ? self::no( self::span_words() ) : array( 'last' => $last );
	}

	private static function span_words(): string {
		return __( 'A plot holds between 7 and 366 days: under a week there is no pattern to see, and more than a year does not fit.', 'zorderz' );
	}

	/** The days of a plot as they are today, oldest first. */
	public static function days( array $spec ): array {
		$utc = new DateTimeZone( 'UTC' );
		if ( isset( $spec['window']['from'] ) ) {
			$from = $spec['window']['from'];
			$n    = self::days_between( $from, $spec['window']['to'] );
		} else {
			$n    = (int) $spec['window']['last'];
			$from = ( new DateTimeImmutable( current_time( 'Y-m-d' ) . ' 12:00:00', $utc ) )->modify( '-' . ( $n - 1 ) . ' days' )->format( 'Y-m-d' );
		}
		$at  = new DateTimeImmutable( $from . ' 12:00:00', $utc );
		$out = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = $at->modify( "+{$i} days" )->format( 'Y-m-d' );
		}
		return $out;
	}

	private static function days_between( string $from, string $to ): int {
		return (int) round( ( strtotime( $to . ' 12:00:00 UTC' ) - strtotime( $from . ' 12:00:00 UTC' ) ) / 86400 ) + 1;
	}

	/** A name for a plot that was given none. */
	public static function name( array $spec ): string {
		if ( '' !== $spec['title'] ) {
			return $spec['title'];
		}
		$kind  = ZDP_Rows::get( $spec['rows'] );
		$marks = array_map( static function ( $k ) { return (string) ( ZDP_Marks::get( $k )['label'] ?? $k ); }, $spec['marks'] );
		/* translators: 1: what the dots mean ("Estimate written, Estimate sent"), 2: what a row is ("people") */
		return mb_substr( sprintf( __( '%1$s, by day: %2$s', 'zorderz' ), implode( ', ', $marks ), (string) ( $kind['plural'] ?? '' ) ), 0, 200 );
	}

	/** One line of somebody's words, without markup. */
	private static function line( $v, int $most ): string {
		return mb_substr( trim( sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ), 0, $most );
	}

	/** A name out of a request as it may stand in a sentence. */
	private static function word( $v ): string {
		return mb_substr( preg_replace( '/[^A-Za-z0-9_.\- ]/', '', (string) $v ), 0, 40 );
	}

	private static function no( string $why ): WP_Error {
		return new WP_Error( 'zdp_spec', $why );
	}
}
