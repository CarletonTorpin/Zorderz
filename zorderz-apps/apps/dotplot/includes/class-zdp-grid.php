<?php
/**
 * ZDP_Grid: a plot in, rows and dots out. Read from the apps' own tables each time; nothing is kept.
 *
 * WHAT IT COSTS: one count of the rows, one read of the rows, and one read for each mark (at most four). Never one for each
 * row. A plot of more than CELLS cells is refused before a dot is read, with the ways to make it smaller.
 *
 * FOUR ANSWERS FOR A MARK, never two: it is there (ok), it is there and nothing happened (none), this person may not see it
 * (withheld: it was never read), or it could not be read (unread). A blank cell is the finding a plot is made for, so it
 * must never stand for the last two.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Grid {

	/** More cells than this are too many for a phone to draw. The filter zdz_dotplot_cells changes it. */
	const CELLS = 30000;

	public static function cells_most(): int {
		return max( 1000, (int) apply_filters( 'zdz_dotplot_cells', self::CELLS ) );
	}

	/**
	 * The plot as it stands now, for this person. One of the same plot at a time for one person.
	 *
	 * @param mixed $spec
	 * @return array|WP_Error
	 */
	public static function draw( $spec, int $uid, string $which = 'new' ) {
		$ctx = ZDP_Access::of( $uid );
		if ( ZDP_Access::NONE === $ctx['tier'] ) {
			return new WP_Error( 'zdp_closed', $ctx['why'], array( 'status' => 403 ) );
		}
		$spec = ZDP_Spec::check( $spec );
		if ( is_wp_error( $spec ) ) {
			return $spec;
		}
		$lock = ZDP_Lock::take( $uid . '|' . $which );
		if ( '' === $lock ) {
			return new WP_Error( 'zdp_busy', __( 'This plot is being drawn already, maybe in another tab. Try again in a moment.', 'zorderz' ) );
		}
		try {
			return self::run( $spec, ZDP_Access::of( $uid, $spec['rows'] ) );
		} finally {
			ZDP_Lock::release( $uid . '|' . $which, $lock );
		}
	}

	private static function run( array $spec, array $ctx ) {
		$days  = ZDP_Spec::days( $spec );
		$cols  = count( $days );
		$kind  = ZDP_Rows::get( $spec['rows'] );
		$state = array();
		$read  = array();
		foreach ( $spec['marks'] as $key ) {
			$m             = ZDP_Marks::get( $key );
			$state[ $key ] = ZDP_Marks::may( $m, $ctx ) ? 'ok' : 'withheld';
			if ( 'ok' === $state[ $key ] ) {
				$read[ $key ] = $m;
			}
		}
		if ( ! $read ) {
			return self::nothing( $spec, $days, $state, __( 'There is nothing on this plot for you.', 'zorderz' ) );
		}

		$by      = $spec['sort']['by'];
		$own     = isset( $kind['sorts'][ $by ] );   // an order the rows' own statement gives
		$top     = $spec['top'];
		$most    = self::cells_most();
		$rows    = array();
		$total   = 0;
		$cut     = false;
		if ( $kind['rows'] ) {
			$total = (int) ( call_user_func( $kind['rows'], $ctx, array( 'count_only' => true ) )['total'] ?? 0 );
			if ( $total < 1 ) {
				return self::nothing( $spec, $days, $state, __( 'There are no rows here for you to see.', 'zorderz' ) );
			}
			$fits = $total * $cols <= $most;
			if ( ! $fits && ( ! $top || ! $own || $top * $cols > $most ) ) {
				return self::too_big( $kind, $total, $cols, $most );
			}
			$args = array( 'limit' => $fits ? 0 : $top ) + ( $own ? array( 'orderby' => $by, 'order' => $spec['sort']['dir'] ) : array() );
			$rows = (array) ( call_user_func( $kind['rows'], $ctx, $args )['rows'] ?? array() );
			$cut  = ! $fits;
		}

		$keys = array_column( $rows, 'key' );
		if ( array_filter( $read, static function ( $m ) { return $m['nobody']; } ) ) {
			$keys[] = ZDP_Marks::NOBODY;
		}
		$at    = array_flip( $days );
		$cells = array();
		$names = array();
		$left  = array();
		$list  = array_values( $spec['marks'] );
		foreach ( $read as $key => $m ) {
			$got = ZDP_Marks::count( $m, array( 'rows' => $spec['rows'], 'keys' => $keys, 'from' => $days[0], 'to' => $days[ $cols - 1 ], 'viewer' => $ctx['viewer'], 'tier' => $ctx['tier'] ) );
			if ( null === $got ) {
				$state[ $key ] = 'unread';
				continue;
			}
			$i  = array_search( $key, $list, true );
			$on = 0;
			foreach ( $got['rows'] as $r ) {
				list( $row, $day, $n ) = array( (string) $r[0], (string) $r[1], (int) $r[2] );
				if ( $n < 1 || ! isset( $at[ $day ] ) ) {
					continue;
				}
				$cells[ $row ][ $at[ $day ] ][ $i ] = ( $cells[ $row ][ $at[ $day ] ][ $i ] ?? 0 ) + $n;
				$on++;
			}
			$names        += $got['names'];
			$left[ $key ]  = $got['unmatched'];
			$state[ $key ] = $on ? 'ok' : 'none';
		}

		if ( ! $kind['rows'] ) {   // the rows are what the events named
			foreach ( $names as $key => $label ) {
				$rows[] = array( 'key' => (string) $key, 'label' => $label, 'sub' => '', 'groups' => array() );
			}
			$total = count( $rows );
			if ( ! $rows && ! isset( $cells[ ZDP_Marks::NOBODY ] ) ) {
				return self::nothing( $spec, $days, $state, __( 'Nothing happened in these days.', 'zorderz' ) );
			}
			if ( ( $top ? min( $top, $total ) : $total ) * $cols > $most ) {
				return self::too_big( $kind, $total, $cols, $most );
			}
		}

		$stats = array();
		foreach ( $rows as $r ) {
			$stats[ $r['key'] ] = self::stats( $cells[ $r['key'] ] ?? array(), $cols );
		}
		if ( ! $own ) {
			$rows = self::sorted( $rows, $stats, $by, $spec['sort']['dir'] );
		}
		if ( $top && count( $rows ) > $top ) {
			$rows = array_slice( $rows, 0, $top );
			$cut  = true;
		}
		$shown = count( $rows );
		$bands = self::bands( $rows, $spec['group'], $kind );
		if ( isset( $cells[ ZDP_Marks::NOBODY ] ) ) {
			$stats[ ZDP_Marks::NOBODY ] = self::stats( $cells[ ZDP_Marks::NOBODY ], $cols );
			$bands[]                    = array( 'path' => array(), 'rows' => array( array( 'key' => ZDP_Marks::NOBODY, 'label' => __( 'Nobody on the team', 'zorderz' ), 'sub' => '' ) ), 'nobody' => true );
		}

		$here = array();
		foreach ( $bands as $b ) {
			foreach ( $b['rows'] as $r ) {
				if ( isset( $cells[ $r['key'] ] ) ) {
					$here[ $r['key'] ] = self::keyed( array_map( array( __CLASS__, 'keyed' ), $cells[ $r['key'] ] ) );
				}
			}
		}
		return self::answer( $spec, $days, $state, $bands, $here, $stats, array( 'shown' => $shown, 'total' => $total, 'cut' => $cut, 'left' => array_filter( $left ) ) );
	}

	/** An array whose keys are numbers, as JSON writes an object of it, not a list. */
	private static function keyed( array $a ) {
		return (object) $a;
	}

	/** Where a row's dots begin and end, how many there are, and its longest silence, in columns. */
	public static function stats( array $row, int $cols ): array {
		$at    = array_map( 'intval', array_keys( $row ) );
		$total = array_sum( array_map( 'array_sum', $row ) );
		sort( $at );
		if ( ! $at ) {
			return array( 'first' => null, 'last' => null, 'total' => 0, 'gap' => $cols, 'days' => 0 );
		}
		$end = $at[ count( $at ) - 1 ];
		$gap = $cols - 1 - $end;
		for ( $i = 1; $i < count( $at ); $i++ ) {
			$gap = max( $gap, $at[ $i ] - $at[ $i - 1 ] - 1 );
		}
		return array( 'first' => $at[0], 'last' => $end, 'total' => (int) $total, 'gap' => $gap, 'days' => count( $at ) );
	}

	/** Rows in an order worked out from their dots. A row without a dot has no first or last one: it stands at the end. */
	private static function sorted( array $rows, array $stats, string $by, string $dir ): array {
		$way = 'desc' === $dir ? -1 : 1;
		usort( $rows, static function ( $a, $b ) use ( $stats, $by, $way ) {
			$x = $stats[ $a['key'] ][ $by ];
			$y = $stats[ $b['key'] ][ $by ];
			if ( null === $x || null === $y ) {
				return ( ( null === $x ) <=> ( null === $y ) ) ?: strcasecmp( (string) $a['label'], (string) $b['label'] );
			}
			return ( ( $x <=> $y ) * $way ) ?: strcasecmp( (string) $a['label'], (string) $b['label'] );
		} );
		return $rows;
	}

	/** The rows in bands. A band's order is the one its kind of row declares (the steps of the work), else by name. */
	private static function bands( array $rows, array $by, array $kind ): array {
		$clean = static function ( $r ) { return array( 'key' => (string) $r['key'], 'label' => (string) $r['label'], 'sub' => (string) ( $r['sub'] ?? '' ) ); };
		if ( ! $by ) {
			return array( array( 'path' => array(), 'rows' => array_map( $clean, $rows ) ) );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$path = array();
			foreach ( $by as $g ) {
				$path[] = '' !== (string) ( $r['groups'][ $g ] ?? '' ) ? (string) $r['groups'][ $g ] : __( '(none)', 'zorderz' );
			}
			$id = (string) wp_json_encode( $path );
			$out[ $id ]['path']   = $path;
			$out[ $id ]['rows'][] = $clean( $r );
		}
		$out = array_values( $out );
		usort( $out, static function ( $a, $b ) use ( $by, $kind ) {
			foreach ( $by as $i => $g ) {
				$order = array_map( 'strval', (array) ( $kind['bands'][ $g ] ?? array() ) );
				$x     = array_search( $a['path'][ $i ], $order, true );
				$y     = array_search( $b['path'][ $i ], $order, true );
				$c     = false !== $x && false !== $y ? $x <=> $y : strcasecmp( $a['path'][ $i ], $b['path'][ $i ] );
				if ( $c ) {
					return $c;
				}
			}
			return 0;
		} );
		return $out;
	}

	/* ── the answer ─────────────────────────────────────────────────────────────────────────────────────────── */

	private static function answer( array $spec, array $days, array $state, array $bands, array $cells, array $stats, array $of ): array {
		$marks = array();
		foreach ( $spec['marks'] as $key ) {
			$m       = ZDP_Marks::get( $key );
			$marks[] = array( 'key' => $key, 'label' => $m['label'], 'state' => $state[ $key ], 'now' => 'current' === $m['history'], 'by_name' => 'name' === $m['basis'], 'unit' => $m['unit'] );
		}
		return array(
			'spec'  => $spec,
			'title' => ZDP_Spec::name( $spec ),
			'days'  => $days,
			'today' => current_time( 'Y-m-d' ),
			'marks' => $marks,
			'bands' => $bands,
			'cells' => (object) $cells,
			'stats' => (object) $stats,
			'shown' => $of['shown'],
			'total' => $of['total'],
			'notes' => self::notes( $spec, $marks, $of ),
		);
	}

	private static function nothing( array $spec, array $days, array $state, string $why ): array {
		$out          = self::answer( $spec, $days, $state, array(), array(), array(), array( 'shown' => 0, 'total' => 0, 'cut' => false, 'left' => array() ) );
		$out['empty'] = $why;
		return $out;
	}

	/** What stands under the plot. A mark that was kept back is named there, never on the plot itself. */
	private static function notes( array $spec, array $marks, array $of ): array {
		$out  = array();
		$with = static function ( string $state ) use ( $marks ): string {
			return implode( ', ', array_column( array_filter( $marks, static function ( $m ) use ( $state ) { return $state === $m['state']; } ), 'label' ) );
		};
		if ( '' !== $with( 'withheld' ) ) {
			/* translators: %s: marks, for example "Invoice paid" */
			$out[] = array( 'kind' => 'warn', 'text' => sprintf( __( 'Not on this plot: %s.', 'zorderz' ), $with( 'withheld' ) ) );
		}
		if ( '' !== $with( 'unread' ) ) {
			/* translators: %s: marks, for example "Survey sent" */
			$out[] = array( 'kind' => 'warn', 'text' => sprintf( __( 'Could not be read just now: %s. That does not mean there were none.', 'zorderz' ), $with( 'unread' ) ) );
		}
		if ( '' !== $with( 'none' ) ) {
			/* translators: %s: marks, for example "Review left" */
			$out[] = array( 'kind' => 'info', 'text' => sprintf( __( 'None in these days: %s.', 'zorderz' ), $with( 'none' ) ) );
		}
		if ( $of['cut'] ) {
			$sorts = ( ZDP_Rows::get( $spec['rows'] )['sorts'] ?? array() ) + ZDP_Rows::dot_sorts();
			/* translators: 1: how many rows are shown, 2: how many there are, 3: the order ("Most active") */
			$out[] = array( 'kind' => 'info', 'text' => sprintf( __( 'The first %1$s of %2$s rows, sorted by: %3$s.', 'zorderz' ), number_format_i18n( $of['shown'] ), number_format_i18n( $of['total'] ), $sorts[ $spec['sort']['by'] ] ?? '' ) );
		}
		foreach ( $marks as $m ) {
			$n = (int) ( $of['left'][ $m['key'] ] ?? 0 );
			if ( $n > 0 ) {
				/* translators: 1: a number, 2: a mark ("Survey sent") */
				$out[] = array( 'kind' => 'info', 'text' => sprintf( _n( '%1$s “%2$s” names nobody on the team, or two people at once. It is not drawn.', '%1$s “%2$s” name nobody on the team, or two people at once. They are not drawn.', $n, 'zorderz' ), number_format_i18n( $n ), $m['label'] ) );
			}
		}
		foreach ( $marks as $m ) {
			if ( $m['now'] && 'ok' === $m['state'] ) {
				/* translators: %s: a mark, for example "Estimate sent" */
				$out[] = array( 'kind' => '', 'text' => sprintf( __( '“%s” shows the last time only: when it happens again, the dot moves.', 'zorderz' ), $m['label'] ) );
			}
		}
		if ( array_filter( $marks, static function ( $m ) { return $m['by_name'] && 'ok' === $m['state']; } ) ) {
			$out[] = array( 'kind' => '', 'text' => __( 'Some dots were matched by a person’s name, not by their account.', 'zorderz' ) );
		}
		return $out;
	}

	private static function too_big( array $kind, int $rows, int $cols, int $most ): WP_Error {
		return new WP_Error( 'zdp_cells', sprintf(
			/* translators: 1: a number of rows, 2: a number of days, 3: how many rows would fit, 4: ways to sort ("Name, Number"), may be empty */
			'' !== implode( '', $kind['sorts'] )
				? __( '%1$s rows over %2$s days are too many to draw. Choose fewer days, or only the first %3$s rows, sorted by one of these: %4$s.', 'zorderz' )
				: __( '%1$s rows over %2$s days are too many to draw. Choose fewer days, or only the first %3$s rows.', 'zorderz' ),
			number_format_i18n( $rows ), number_format_i18n( $cols ), number_format_i18n( max( 1, (int) floor( $most / max( 1, $cols ) ) ) ), implode( ', ', $kind['sorts'] )
		) );
	}
}
