<?php
/**
 * ZDZ_Price_Book_Alone - in a job sold at one price: the customer takes the parts and does the work alone, all of it or a part
 * of it. What they take costs a share of the price, or the materials only; the rest is priced as always.
 *
 * On a package (ZDZ_Price_Book_Packages), its `alone`; without it nothing here changes a line:
 *
 *   name, text   the line that carries the price of what the customer does, and what stands under it
 *   words        what a person says when the customer does the work alone. They call for it when an estimate is changed in
 *                words, and in a line's name they say that it is that line
 *   share        percent of a part's price (0 to 100); none: only parts with a price of their own for it are known
 *   rest         the name of the line for what is left to the team; none: the package's own name
 *   always       parts the customer does as soon as they do any of it
 *   and on a part or an extra: `alone`, its price then (the materials only), before the share
 *
 * On an estimate each of the two lines stands over its own parts: a part belongs to the line it stands under. So the customer
 * reads what they do and what the team does, and an estimate that was saved, or changed in the billing system, says it by
 * itself. Each of the two is then worked out as a package of its own (passes()).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZDZ_Price_Book_Alone {

	/** `alone` as it is kept, or null for none; what is wrong with it goes to $bad. */
	private static function clean_alone( $v, array $parts, array $extras, array &$bad ): ?array {
		$own  = array_filter( array_merge( $parts, $extras ), static function ( $r ) { return isset( $r['alone'] ); } );
		$v    = is_array( $v ) ? $v : array();
		$name = self::text( $v['name'] ?? '', 120 );
		$x    = $v['share'] ?? null;
		$x    = null === $x || '' === $x ? null : $x;
		$out  = array( 'name' => $name, 'text' => self::text( $v['text'] ?? '', 300 ), 'words' => self::words( $v['words'] ?? array() ), 'share' => null === $x ? null : ( is_numeric( $x ) ? (float) $x : -1.0 ), 'rest' => self::text( $v['rest'] ?? '', 120 ), 'always' => array() );
		foreach ( self::words( $v['always'] ?? array() ) as $w ) {
			$id = self::named( $w, $parts );
			if ( null === $id ) {
				/* translators: %s: what was typed */
				$bad[] = sprintf( __( '"%s" is not one of its parts, so it cannot be one the customer always does.', 'zorderz' ), $w );
				continue;
			}
			$out['always'][] = $id;
		}
		if ( ! $own && '' === $name . $out['text'] . $out['rest'] . implode( '', $out['words'] ) . implode( '', $out['always'] ) && null === $out['share'] ) {
			return null;
		}
		if ( '' === $name ) {
			$bad[] = __( 'the line for a customer who does the work alone needs a name.', 'zorderz' );
		} elseif ( 0 === strcasecmp( $name, $out['rest'] ) ) {
			$bad[] = __( 'the line for what the customer does and the one for the rest have the same name.', 'zorderz' );
		}
		if ( null !== $out['share'] && ( $out['share'] < 0 || $out['share'] > 100 ) ) {
			$bad[] = __( 'the share of the price for a customer who does the work alone is a percent from 0 to 100.', 'zorderz' );
		} elseif ( null === $out['share'] && ! $own ) {
			$bad[] = __( 'for a customer who does the work alone it needs a share of the price, or a price of its own on a part.', 'zorderz' );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ which line is whose */

	/** Is this the line that carries the price of what the customer does alone? */
	private static function alone_line( array $p, array $li ): bool {
		$name = (string) ( $li['description'] ?? '' );
		if ( '' === trim( $name ) || self::no_goods( $li ) ) {
			return false;
		}
		$own = self::hit( array( $p['alone']['name'] ), $name );
		if ( $own > 0 ) {
			return $own >= self::hit( array_filter( array( $p['name'], $p['alone']['rest'] ), 'strlen' ), $name );
		}
		return self::hit( $p['alone']['words'], $name ) > 0 && 'total' === ( self::read( $p, $li, false )['is'] ?? '' );
	}

	/**
	 * The lines of $items that belong to what the customer does alone: { mine: [ key => true ], heads: its own lines, last: the
	 * last line under it, moved: those that are the customer's wherever they stand }; null when nothing on it is.
	 */
	private static function section( array $p, array $items, array $skip ): ?array {
		$heads = array();
		foreach ( isset( $p['alone'] ) ? $items : array() as $k => $li ) {
			if ( is_array( $li ) && ! isset( $skip[ $k ] ) && self::alone_line( $p, $li ) ) {
				$heads[] = $k;
			}
		}
		if ( ! $heads ) {
			return null;
		}
		$under  = false;
		$rest   = false;   // a line for the rest was there
		$mine   = array_fill_keys( $heads, true );
		$last   = $heads[0];
		$moved  = array();
		$before = array();
		$outs   = array();   // lines that are never charged beside it
		$team   = 0;         // parts that are left to the team
		foreach ( $items as $k => $li ) {
			if ( isset( $mine[ $k ] ) ) {
				$under = true;
				$last  = $k;
				continue;
			}
			$r = is_array( $li ) && ! isset( $skip[ $k ] ) ? self::read( $p, $li, false ) : null;
			if ( null === $r ) {
				continue;
			}
			if ( 'out' === $r['is'] ) {
				$outs[] = $k;
			} elseif ( 'total' === $r['is'] ) {
				$under = false;
				$rest  = true;
			} elseif ( $under ) {
				$mine[ $k ] = true;
				$last       = $k;
			} elseif ( 'part' === $r['is'] && in_array( $r['part'], $p['alone']['always'], true ) ) {
				$moved[] = $k;
			} else {
				$team++;
				$before = $rest ? $before : array_merge( $before, array( $k ) );
			}
		}
		if ( ! $rest && count( $mine ) === count( $heads ) && $before ) {   // its line was put under the parts, or beside them: they are all the customer's
			$mine += array_fill_keys( array_merge( $before, $moved ), true );
			$moved = array();
			$team -= count( $before );
		}
		$mine += $team > 0 ? array() : array_fill_keys( $outs, true );   // nothing is left for the team: they come off with what the customer does
		return array( 'mine' => $mine + array_fill_keys( $moved, true ), 'heads' => $heads, 'last' => $last, 'moved' => $moved );
	}

	/** The package as the customer pays for it who does the work alone: every price a share of the full one, or the materials only. */
	private static function for_alone( array $p, array $heads ): array {
		$a  = $p['alone'];
		$by = null === $a['share'] ? null : $a['share'] / 100;
		foreach ( array( 'parts', 'extras' ) as $what ) {
			foreach ( $p[ $what ] as $id => $r ) {
				if ( isset( $r['alone'] ) ) {
					$p[ $what ][ $id ]['price'] = $r['alone'];
				} elseif ( null !== $r['price'] ) {
					$p[ $what ][ $id ]['price'] = null === $by ? null : $r['price'] * $by;
				}
				if ( null === $p[ $what ][ $id ]['price'] ) {
					$p[ $what ][ $id ]['by'] = null === $r['price'] ? $by : null;   // of the price its line has; null: nobody knows it
				}
			}
		}
		return array( 'id' => $p['id'] . '~alone', 'name' => $a['name'], 'text' => $a['text'], 'heads' => $heads ) + $p;
	}

	/**
	 * A package as it stands on these lines: [ id => { p: the package to work out, not: lines that are not its, rest: is it what
	 * is left to the team?, last, moved (section()) } ]. Once, as always, unless the customer does something alone: then what
	 * they do is one, and what is left another.
	 */
	private static function passes( array $p, array $items, array $skip = array() ): array {
		$s = self::section( $p, $items, $skip );
		if ( null === $s ) {
			return array( $p['id'] => array( 'p' => $p, 'not' => array(), 'rest' => false ) );
		}
		$name = '' !== $p['alone']['rest'] ? $p['alone']['rest'] : $p['name'];
		return array(
			$p['id'] . '~alone' => array( 'p' => self::for_alone( $p, $s['heads'] ), 'not' => array_diff_key( $items, $s['mine'] ), 'rest' => false, 'last' => $s['last'], 'moved' => $s['moved'] ),
			$p['id']            => array( 'p' => array( 'name' => $name, 'words' => array_merge( array( $p['name'] ), $p['words'] ) ) + $p, 'not' => $s['mine'], 'rest' => true ),
		);
	}

	/**
	 * Every package on these lines, each as passes() has it, with the package as the business wrote it (`whole`). $skip: lines
	 * that are another package's already; read anew for each one, so that whoever walks through them can add to it.
	 */
	private static function each_pass( array $items, array &$skip ): \Generator {
		foreach ( self::all() as $p ) {
			foreach ( self::passes( $p, $items, $skip ) as $id => $pass ) {
				yield $id => $pass + array( 'whole' => $p );
			}
		}
	}

	/** The one line of a package under the name that is right now: "the rest" only while there is one. */
	private static function head_name( array $whole, bool $rest, string $name ): string {
		$r = $whole['alone']['rest'] ?? '';
		return '' === $r || 0 !== strcasecmp( trim( $name ), $rest ? $whole['name'] : $r ) ? $name : ( $rest ? $r : $whole['name'] );
	}

	/* ------------------------------------------------------------------ what somebody said */

	/** Do these words say that the customer does the work of this package alone? */
	private static function calls( array $p, string $words ): bool {
		return isset( $p['alone'] ) && self::hit( $p['alone']['words'], $words ) > 0;
	}

	/** How many of each part these words name ("25 path lights and 2 floods"): [ part or extra id => number ]. */
	private static function counts_in( array $p, string $words ): array {
		$out = array();
		preg_match_all( '/(?<![\d.,x\x{00D7}])\d{1,4}(?![\d.,]*\d)\s*[)x\x{00D7}]?\s*/iu', $words, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $n ) {
			$tail = (string) substr( $words, $n[1] + strlen( $n[0] ), 200 );
			$tail = mb_check_encoding( $tail, 'UTF-8' ) ? $tail : (string) mb_convert_encoding( $tail, 'UTF-8', 'UTF-8' );
			$best = '';
			$most = 0;
			foreach ( $p['parts'] + $p['extras'] as $id => $r ) {
				$h = self::hit( self::own_words( $r ), $tail, true );
				if ( $h > $most ) {
					$best = (string) $id;
					$most = $h;
				}
			}
			if ( '' !== $best ) {
				$out[ $best ] = ( $out[ $best ] ?? 0 ) + (int) $n[0];
			}
		}
		return $out;
	}

	/**
	 * An estimate changed in words that say the customer does the work alone, while its lines do not say it: the lines parted,
	 * { items, flags }. The parts the words name with a number are the customer's; without any, all of them are. apply() then
	 * works out both prices. An estimate whose lines say it already, that has nothing of such a package, or whose lines said it
	 * before the change ($was: the words may just as well take it back), stays as it is.
	 */
	public static function part_by_words( array $items, string $words, array $was = array() ): array {
		$items = array_values( $items );
		$flags = array();
		foreach ( self::all() as $p ) {
			if ( ! self::calls( $p, $words ) || null !== self::section( $p, $items, array() ) || null !== self::section( $p, $was, array() ) ) {
				continue;
			}
			$w = self::work_out( $p, $items );
			if ( null === $w ) {
				continue;
			}
			$said  = self::counts_in( $p, $words );
			$left  = $said;
			$alone = array();
			$team  = array();
			$first = null;
			foreach ( $w['lines'] as $k => $r ) {
				if ( 'out' === $r['is'] ) {
					continue;
				}
				$id    = 'extra' === $r['is'] ? $r['extra'] : $r['part'];
				$qty   = self::count_of( $items[ $k ] );
				$take  = ! $said || in_array( $id, $p['alone']['always'], true ) ? $qty : min( $qty, (float) ( $left[ $id ] ?? 0 ) );
				$first = $first ?? $k;
				if ( isset( $left[ $id ] ) ) {
					$left[ $id ] = max( 0, $left[ $id ] - $take );
				}
				foreach ( array( array( &$alone, $take ), array( &$team, $qty - $take ) ) as $to ) {
					if ( $to[1] > 0 ) {
						$to[0][] = array( 'quantity' => floor( $to[1] ) === $to[1] ? (int) $to[1] : $to[1] ) + $items[ $k ];
					}
				}
			}
			if ( ! $alone ) {
				continue;
			}
			/* translators: 1: the package, 2: how many of which parts */
			$flags[] = sprintf( __( '%1$s: your words say that the customer does this alone: %2$s.', 'zorderz' ), $p['name'], implode( ', ', array_map( static function ( $li ) { return self::num( self::count_of( $li ) ) . ' x ' . trim( (string) $li['description'] ); }, $alone ) ) );
			foreach ( array_filter( $left ) as $id => $n ) {
				$r = $p['parts'][ $id ] ?? $p['extras'][ $id ];
				/* translators: 1: a part's name, 2: how many more */
				$flags[] = sprintf( __( '%1$s: your words name %2$s more than the estimate has.', 'zorderz' ), $r['name'], self::num( $n ) );
			}
			$heads = $w['totals'];
			$first = min( array_merge( $heads, array( $first ) ) );
			$new   = array_merge( array( array( 'description' => $p['alone']['name'], 'sub_description' => $p['alone']['text'], 'quantity' => 1, 'unit_price' => 0.0, 'notes' => '' ) ), $alone );
			if ( $team && $heads ) {
				$new[] = $items[ $heads[0] ];
			} elseif ( $team ) {
				$new[] = array( 'description' => '' !== $p['alone']['rest'] ? $p['alone']['rest'] : $p['name'], 'sub_description' => $p['text'], 'quantity' => 1, 'unit_price' => 0.0, 'notes' => '' );
			}
			$new  = array_merge( $new, $team );
			$gone = array_fill_keys( array_merge( $heads, array_keys( array_filter( $w['lines'], static function ( $r ) { return 'out' !== $r['is']; } ) ) ), true );
			$out  = array();
			foreach ( $items as $k => $li ) {
				if ( $k === $first ) {
					$out = array_merge( $out, $new );
				}
				if ( ! isset( $gone[ $k ] ) ) {
					$out[] = $li;
				}
			}
			$items = $out;
		}
		return array( 'items' => $items, 'flags' => $flags );
	}

	/** One sentence for each package these words call for while no line says so: the price is then for work the team does. */
	public static function unsaid( array $items, string $words ): array {
		$out = array();
		foreach ( self::all() as $p ) {
			if ( self::calls( $p, $words ) && null === self::section( $p, $items, array() ) && null !== self::work_out( $p, $items ) ) {
				/* translators: 1: the package, 2: the name of a line */
				$out[] = sprintf( __( '%1$s: the words say that the customer does some of this work alone, and the price is for work your team does. Add a line "%2$s" over the parts they take.', 'zorderz' ), $p['name'], $p['alone']['name'] );
			}
		}
		return $out;
	}

	/** How the Ai writes it down, under what it is told of the package. */
	private static function alone_prompt( array $p ): string {
		$words = array_slice( array_filter( $p['alone']['words'], static function ( $w ) { return 0 !== strpos( $w, 're:' ); } ), 0, 12 );
		return '  When the customer does this work alone, or a part of it' . ( $words ? ' (' . implode( ', ', $words ) . ')' : '' ) . ': write the line "' . $p['alone']['name'] . '", quantity 1, unit_price 0.00, and under it one line for each part the customer takes, with the count they take. Then the line "' . ( '' !== $p['alone']['rest'] ? $p['alone']['rest'] : $p['name'] ) . '", unit_price 0.00, and under it the parts that are left, with what is left of each count. When the customer takes all of it, leave that second line out.';
	}
}
