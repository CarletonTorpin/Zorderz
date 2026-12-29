<?php
/**
 * ZDZ_Total_Check -- does a total written in an answer add up?
 *
 * An answer often ends a list or a table with a total. Every figure of it can stand in the records and the total still be
 * the total of something else: a row was left out, a figure was taken from another period. So the answer's own rows are
 * added up here and compared with the total under them. Nothing is changed: the caller (ZDZ_Answer_Authority::gate())
 * says under the answer that the two disagree, and lets the reader decide.
 *
 * WHAT IS A TOTAL: a table row whose first cell says total, or a line whose label, the words before its first amount,
 * starts or ends with it ("Total: $500", "Repairs subtotal $300"). Prose that mentions a total is not compared, and
 * neither is a sentence about a change ("total revenue fell $500").
 *
 * WHAT IS A ROW: every other line with an amount and a word, since the last heading or total. Averages, rates ("$35 an
 * hour"), and limits ("jobs over $1,000") are no amounts to add up. In a table, a total is compared with its own column.
 *
 * WHEN IN DOUBT, NOTHING IS SAID: rows often stand on two levels (documents and their lines, customers and what each
 * bought, a headline before the list). A total passes when it is the total of any level that makes sense there, and a
 * list of the first few ("top 5 customers") may have a total larger than what it shows.
 *
 * Pure: it reads a text and gives numbers back. The total words are English, as the platform's are.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Total_Check {

	/** A total and its rows may be this far apart. */
	const ROOM = 1.0;
	/** A label with more words than this is a sentence. */
	const LABEL_WORDS = 8;

	const TOTAL_RE = '/\b(?:sub-?)?totals?\b/i';
	/** A line about what could not be read or was left out is on another axis than the rows. */
	const ASIDE_RE = '/manual review|(?:could not|couldn\'t|cannot) be (?:parsed|read)|unparsed|unclassified|excluded from|left out|needs? review|requires? review/i';
	/** An age group of what is owed: "1-30 days late", "over 90 days", "not yet due". */
	const AGE_RE = '/^[\s\-*+|\x{2022}]*\**\s*(?:(?:\d{1,3}\s*[-\x{2013}\x{2014}]\s*\d{1,3}|over\s+\d{1,3}|more than\s+\d{1,3}|\d{1,3}\s*\+)\s*days?\b|(?:not yet due|current)\b)/iu';
	/** A row that is taken off rather than added: "Discount", "Less deposit". */
	const OFF_RE = '/\b(?:discounts?|credits?|refund(?:s|ed)?|less|deductions?|deposit|write-?offs?)\b/i';

	/** The words for what an amount is; a "collected" total is not the total of "billed" rows. */
	const MEASURES = array(
		'billed'      => array( 'billed', 'invoiced', 'revenue', 'sales', 'sold' ),
		'collected'   => array( 'collected', 'received', 'paid' ),
		'outstanding' => array( 'outstanding', 'owed', 'owing', 'open', 'due', 'unpaid' ),
	);

	/**
	 * @return array the totals that do not add up: { printed: float, rows: float[], raw: string as written, line: string }
	 */
	public static function run( string $text ): array {
		if ( ! preg_match( self::TOTAL_RE, $text ) || ! class_exists( 'ZDZ_Figure_Check' ) ) {
			return array();
		}
		// what a link points at and a document's number are no amounts
		$text  = (string) preg_replace( array( '/<a\s[^>]*>(.*?)<\/a>/si', '~https?://[^\s)]+~u', '/#\s?\d{3,}/u' ), array( '$1', '', '' ), $text );
		$lines = (array) preg_split( '/\r\n|\r|\n/', $text );
		$part  = self::shows_a_part( $text );
		$out   = array();
		$rows  = array();   // the rows since the last heading or total
		$subs  = array();   // the totals since the last heading
		$table = null;      // the table being read: { skip: column => true for averages, n: its columns }
		foreach ( $lines as $at => $raw ) {
			$line = trim( $raw );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^#{1,6}\s|^[-*_]{3,}\s*$/', $line ) ) {
				$rows  = array();
				$subs  = array();
				$table = null;
				continue;
			}
			if ( preg_match( self::ASIDE_RE, $line ) ) {
				continue;
			}
			$cells = self::cells( $line );
			if ( null !== $table && self::is_rule( $line ) ) {
				continue;
			}
			if ( null === $cells ) {
				$table = null;
			} elseif ( null === $table ) {
				$table = array( 'id' => $at, 'skip' => array(), 'bare' => array() );
				if ( self::is_rule( self::next_line( $lines, $at ) ) ) {
					foreach ( $cells as $i => $head ) {
						if ( preg_match( '/\b(?:avg|averages?|mean|median)\b/i', $head ) ) {
							$table['skip'][ $i ] = true;
						}
					}
					continue;   // the names of the columns
				}
			}
			if ( null !== $cells && $table['skip'] ) {
				foreach ( array_keys( $table['skip'] ) as $i ) {
					if ( isset( $cells[ $i ] ) ) {
						$cells[ $i ] = '';
					}
				}
				$line = '| ' . implode( ' | ', $cells ) . ' |';
			}

			$row = array(
				'at'    => $at,
				'line'  => $line,
				'money' => self::amounts( $line ),
				'cells' => null === $cells ? null : array_map( array( __CLASS__, 'amounts' ), $cells ),
				'table' => null === $cells ? null : $table['id'],
				'item'  => (bool) preg_match( '/^(?:[-*+\x{2022}]\s|\d{1,3}[.)]\s|\|)/u', $line ),
				'age'   => (bool) preg_match( self::AGE_RE, $line ),
				'count' => preg_match( '/\b(\d{1,5})\s+(?:invoices?|estimates?|quotes?|jobs?|orders?|documents?|items?)\b/i', $line, $m ) ? (int) $m[1] : null,
			);
			foreach ( null === $cells ? array() : $row['cells'] as $i => $m ) {
				if ( ! $m && preg_match( '/\d/', $cells[ $i ] ) ) {
					$table['bare'][ $i ] = true;   // a number written without a sign: that column is not judged
				}
			}
			$row['bare'] = $table['bare'] ?? array();
			if ( ! $row['money'] || ! preg_match( '/\p{L}/u', $line ) ) {
				continue;
			}
			if ( ! self::is_total( $line, $cells, $row['money'][0]['at'] ) ) {
				$rows[] = $row;
				continue;
			}
			if ( count( $rows ) >= 2 ) {
				foreach ( self::compare( $row, $rows, $subs, $lines, $part ) as $bad ) {
					$out[] = $bad;
				}
			}
			$subs[] = $row;
			$rows   = array();
		}
		return $out;
	}

	/* ─────────────────────────── a total and its rows ─────────────────────────── */

	/** The columns of one total that no reading of the rows above it adds up to. */
	private static function compare( array $total, array $rows, array $subs, array $lines, bool $part ): array {
		$own = array_values( array_filter( $rows, static function ( $r ) use ( $total ) { return null !== $total['table'] && $r['table'] === $total['table']; } ) );
		if ( null !== $total['table'] && count( $own ) >= 2 ) {
			return self::by_column( $total, $own, $subs, $part );
		}
		if ( null === $total['table'] && null !== $rows[0]['table'] && 1 === count( array_unique( array_map( 'strval', array_column( $rows, 'table' ) ) ) ) && ! in_array( null, array_column( $rows, 'table' ), true ) ) {
			return self::under_a_table( $total, $rows, $part );
		}
		$out  = array();
		$cols = count( $total['money'] );
		foreach ( $rows as $r ) {
			$cols = min( $cols, count( $r['money'] ) );
		}
		for ( $c = 0; $c < $cols; $c++ ) {
			$vals = array();
			foreach ( $rows as $r ) {
				$vals[] = $r['money'][ $c ];
			}
			$sub = array();
			foreach ( $subs as $s ) {
				if ( isset( $s['money'][ $c ] ) ) {
					$sub[] = $s['money'][ $c ]['value'];
				}
			}
			$bad = self::judge( $total['money'][ $c ], $vals, $rows, $sub, $part, self::label_of( $total ) );
			if ( null !== $bad && ! self::other_level( $total, $rows, $c, $lines, self::room( array_merge( $vals, array( $total['money'][ $c ] ) ) ) ) ) {
				$out[] = $bad + array( 'line' => $total['line'] );
			}
		}
		return $out;
	}

	/** In a table every total stands under its own column: an empty cell counts nothing, a cell with two amounts is not judged. */
	private static function by_column( array $total, array $rows, array $subs, bool $part ): array {
		$out = array();
		foreach ( $total['cells'] as $i => $sum ) {
			if ( 1 !== count( $sum ) || isset( $total['bare'][ $i ] ) ) {
				continue;
			}
			$vals = array();
			$used = array();
			foreach ( $rows as $r ) {
				$cell = $r['cells'][ $i ] ?? null;
				if ( null === $cell || count( $cell ) > 1 ) {
					continue 2;   // a row of another shape
				}
				if ( $cell ) {
					$vals[] = $cell[0];
					$used[] = $r;
				}
			}
			if ( count( $vals ) < 2 ) {
				continue;
			}
			$sub = array();
			foreach ( $subs as $s ) {
				if ( $s['table'] === $total['table'] && 1 === count( $s['cells'][ $i ] ?? array() ) ) {
					$sub[] = $s['cells'][ $i ][0]['value'];
				}
			}
			$bad = self::judge( $sum[0], $vals, $used, $sub, $part, self::label_of( $total ) );
			if ( null !== $bad ) {
				$out[] = $bad + array( 'line' => $total['line'] );
			}
		}
		return $out;
	}

	/** A total written as a line of its own under a table: it may be the total of any column. */
	private static function under_a_table( array $total, array $rows, bool $part ): array {
		$bad = null;
		foreach ( array_keys( $rows[0]['cells'] ) as $i ) {
			$vals = array();
			$used = array();
			foreach ( $rows as $r ) {
				if ( 1 === count( $r['cells'][ $i ] ?? array() ) ) {
					$vals[] = $r['cells'][ $i ][0];
					$used[] = $r;
				}
			}
			if ( count( $vals ) >= 2 ) {
				$bad = self::judge( $total['money'][0], $vals, $used, array(), $part, self::label_of( $total ) );
				if ( null === $bad ) {
					return array();
				}
			}
		}
		return null === $bad ? array() : array( $bad + array( 'line' => $total['line'] ) );
	}

	/** null: the total adds up, or cannot be judged. */
	private static function judge( array $printed, array $vals, array $rows, array $subs, bool $part, string $label ): ?array {
		$room = self::room( array_merge( $vals, array( $printed ) ) );
		$want = $printed['value'];
		$sum  = 0.0;
		$less = 0.0;
		foreach ( $vals as $k => $v ) {
			$sum  += $v['value'];
			$less += preg_match( self::OFF_RE, $rows[ $k ]['line'] ) ? -abs( $v['value'] ) : $v['value'];
		}
		$ok  = array( $sum, $less );
		$n   = count( $subs );
		if ( $n ) {   // "Subtotal", then a discount and a tax, then the total; or the total of several subtotals
			$all = array_sum( $subs );
			array_push( $ok, $subs[ $n - 1 ] + $sum, $subs[ $n - 1 ] + $less, $all + $sum, $all + $less );
		}
		foreach ( $ok as $s ) {
			if ( abs( $s - $want ) <= $room ) {
				return null;
			}
		}
		// what the total measures, against what its rows measure
		$of = '' !== self::measure( $printed['after'] ) ? self::measure( $printed['after'] ) : self::measure_in( $label );
		if ( '' !== $of ) {
			$are = array();
			foreach ( $vals as $k => $v ) {
				$are[ '' !== self::measure( $v['after'] ) ? self::measure( $v['after'] ) : ( 'billed' === $of ? '' : self::measure_in( $rows[ $k ]['line'] ) ) ] = true;
			}
			if ( 'billed' === $of ? ( 1 === count( $are ) && ! isset( $are[''] ) && ! isset( $are[ $of ] ) ) : array_diff( array_keys( $are ), array( '', $of ) ) ) {
				return null;
			}
		}
		if ( $part && $want > $sum ) {
			return null;
		}
		return array( 'printed' => $want, 'rows' => array_column( $vals, 'value' ), 'raw' => $printed['raw'] );
	}

	/** Rows of a plain list may stand on two levels: does the total belong to one of them? */
	private static function other_level( array $total, array $rows, int $c, array $lines, float $room ): bool {
		$want = $total['money'][ $c ]['value'];
		$sum  = static function ( array $of ) use ( $c ) {
			$s = 0.0;
			foreach ( $of as $r ) {
				$s += $r['money'][ $c ]['value'] ?? 0;
			}
			return $s;
		};
		$is   = static function ( array $of ) use ( $sum, $want, $room ) { return $of && abs( $sum( $of ) - $want ) <= $room; };
		$rest = array_slice( $rows, 1 );

		// a headline that says the total, or another count, before the list
		if ( ! $rows[0]['item'] && $is( $rest ) ) {
			$listed = count( array_filter( array_column( $rest, 'item' ) ) ) === count( $rest );
			if ( ( $listed && abs( $rows[0]['money'][ $c ]['value'] - $want ) <= $room )
				|| ( null !== $rows[0]['count'] && null !== $total['count'] && $rows[0]['count'] !== $total['count'] && count( $rest ) === $total['count'] ) ) {
				return true;
			}
		}
		// the block right above the total, with nothing but empty lines between its rows
		$block = array();
		$next  = $total['at'];
		for ( $i = count( $rows ) - 1; $i >= 0; $i-- ) {
			for ( $k = $rows[ $i ]['at'] + 1; $k < $next; $k++ ) {
				if ( '' !== trim( (string) $lines[ $k ] ) ) {
					break 2;
				}
			}
			array_unshift( $block, $rows[ $i ] );
			$next = $rows[ $i ]['at'];
		}
		if ( count( $block ) >= 2 && $is( $block ) ) {
			return true;
		}
		// plain lines with a list under each: the lines, or the lists
		$plain = array_values( array_filter( $rows, static function ( $r ) { return ! $r['item']; } ) );
		$list  = array_values( array_filter( $rows, static function ( $r ) { return $r['item']; } ) );
		if ( count( $plain ) >= 2 && $list && ( $is( $plain ) || $is( $list ) ) ) {
			return true;
		}
		// age groups beside the documents they are made of
		$age = array_values( array_filter( $rows, static function ( $r ) { return $r['age']; } ) );
		$not = array_values( array_filter( $rows, static function ( $r ) { return ! $r['age']; } ) );
		if ( $age && $not && ( $is( $age ) || $is( $not ) || ( ! $rows[0]['item'] && ! $rows[0]['age'] && null !== $rows[0]['count'] && $is( array_slice( $not, 1 ) ) ) ) ) {
			return true;
		}
		return $is( self::numbered( $rows ) );
	}

	/**
	 * "1. Alex: $400", then what Alex bought on plain lines, then "2. Sam: $300": the numbered rows, when they run 1, 2, 3
	 * and at least one other row stands under them. An empty list otherwise.
	 */
	private static function numbered( array $rows ): array {
		$top = array();
		$sub = 0;
		foreach ( $rows as $r ) {
			if ( preg_match( '/^(?:\*\*|__)?\s*(\d{1,3})[.)](?:\*\*|__)?\s/u', $r['line'], $m ) ) {
				if ( (int) $m[1] !== count( $top ) + 1 || ! preg_match( '/[:\x{2014}\x{2013}\x{00B7}-]\s*(?:\*\*|__)?\s*$/u', substr( $r['line'], 0, $r['money'][0]['at'] ) ) ) {
					return array();
				}
				$top[] = $r;
			} elseif ( $top ) {
				$sub++;
			}
		}
		return count( $top ) >= 2 && $sub ? $top : array();
	}

	/* ─────────────────────────── reading a line ─────────────────────────── */

	/** The amounts of a line that may be added up: { value, half: how far its rounding may be off, raw, at, after: the word behind it }. */
	private static function amounts( string $line ): array {
		$all = ZDZ_Figure_Check::money_in( $line );
		$out = array();
		foreach ( $all as $k => $m ) {
			$before = substr( $line, max( 0, $m['at'] - 24 ), min( 24, $m['at'] ) );
			$after  = substr( $line, $m['at'] + strlen( $m['raw'] ), 24 );
			if ( preg_match( '/\b(?:avg|average|mean)\b(?!-)(?:[ \t]*[:=]?[ \t]*|[ \t]+[a-z]{2,12}[ \t]*[:=]?[ \t]*)$/i', $before )
				|| preg_match( '/(?:\b(?:per|each)\s*[:=]?|@|(?:^|[\s\d])[x\x{00D7}])\s*$/iu', self::whole( $before ) )
				|| ( isset( $all[ $k + 1 ] ) && preg_match( '/\bat\s*$/i', $before ) )
				|| preg_match( '/^\s*(?:avg|average|mean|each|apiece|per|an?\s+(?:hour|day|piece|unit|visit))\b/i', $after )
				|| ( preg_match( '/^\s*\/\s*([a-z]+)/i', $after, $u ) && ! preg_match( '/^(?:mo|mos|months?|yrs?|years?|wks?|weeks?|days?)$/i', $u[1] ) )
				|| preg_match( '/^\s*[x\x{00D7}]\s?\d/iu', self::whole( $after ) ) ) {
				continue;   // an average or a rate
			}
			if ( preg_match( '/^\s*(?:\+|or\s+(?:more|greater|above|higher|over|less|lower|below|under)\b|and\s+(?:up|over|above|higher|under|below)\b)/i', $after )
				|| preg_match( '/\b(?:over|under|above|below|exceeding|at\s+least|at\s+most|(?:more|less|greater)\s+than|up\s+to)\s*$/i', $before ) ) {
				continue;   // a limit
			}
			$unit  = preg_match( '/(?:k|m|thousand|million)$/i', $m['raw'] );
			$minus = (bool) preg_match( '/(?:^|[\s(|:*])[-\x{2212}]$/u', self::whole( $before ) );
			$out[] = array(
				'value' => $minus ? -$m['value'] : $m['value'],
				'half'  => $unit ? $m['step'] / 2 : ( $m['step'] >= 1 ? 0.5 : 0.0 ),
				'raw'   => $m['raw'],
				'at'    => $m['at'],
				'after' => preg_match( '/^[ \t]{0,2}([A-Za-z]{3,})/', $after, $w ) ? strtolower( $w[1] ) : '',
			);
		}
		// "3 visits × $35 = $105": only what comes out counts
		$eq = strrpos( $line, '=' );
		if ( false !== $eq && count( $out ) > 1 ) {
			$end = array_values( array_filter( $out, static function ( $m ) use ( $eq ) { return $m['at'] > $eq; } ) );
			$out = 1 === count( $end ) ? $end : $out;
		}
		return $out;
	}

	/** A piece cut out of a text by its bytes, without half a character at either end. */
	private static function whole( string $s ): string {
		return function_exists( 'mb_convert_encoding' ) ? str_replace( '?', ' ', (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) ) : $s;
	}

	/** Is this line the total of the rows above it? */
	private static function is_total( string $line, ?array $cells, int $first ): bool {
		$bare = self::without_names( $line );
		if ( ! preg_match( self::TOTAL_RE, $bare ) ) {
			return false;
		}
		$start = '/^(?:grand\s+|sub-?)?totals?\b/i';
		if ( null !== $cells ) {
			foreach ( $cells as $c ) {
				if ( '' !== $c ) {
					return (bool) preg_match( $start, trim( str_replace( array( '*', '_' ), '', self::without_names( $c ) ) ) );
				}
			}
			return false;
		}
		$label = (string) preg_replace( '/^\s*(?:[-*\x{2022}+]|\d+[.)])\s+/u', '', substr( $line, 0, $first ) );
		$label = trim( str_replace( array( '**', '__' ), '', self::without_names( $label ) ) );
		if ( preg_match( '/[.!?;]\s/u', $label ) ) {
			return false;   // a label never runs across a sentence
		}
		$label = trim( (string) preg_replace( '/[\s:=\x{2014}\x{2013}(-]+$/u', '', $label ) );
		if ( '' === $label || count( (array) preg_split( '/\s+/', $label ) ) > self::LABEL_WORDS
			|| preg_match( '/\b(?:was|were|is|are|be|been|fell|falls?|rose|rises?|grew|grows?|dropped|drops?|declined?|increased?|decreased?|jumped|slipped|climbed|came|comes|ended|ends|put|puts|differs?|means|shows|went|goes|down|up|lower|higher|less|more|than|from)\b/i', $label ) ) {
			return false;
		}
		return preg_match( $start, $label ) || preg_match( '/\b(?:grand\s+|sub-?)?totals?\s*(?:\([^)]*\))?$/i', $label );
	}

	/** A business, or a product, may be named "Total something": that word is no total. */
	private static function without_names( string $line ): string {
		static $names = null;
		static $for   = '';
		$own = array();
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$own[] = (string) ZDZ_Business_Profile::get( 'identity.trading_name', '' );
		}
		$own[] = function_exists( 'get_option' ) ? (string) get_option( 'blogname', '' ) : '';
		/** Names that begin with "Total" and stand in answers, such as a supplier's or a product's. */
		$own = function_exists( 'apply_filters' ) ? (array) apply_filters( 'zdz_names_with_total', $own ) : $own;
		if ( null === $names || implode( "\n", $own ) !== $for ) {
			$for   = implode( "\n", $own );
			$names = array_values( array_filter( array_map( 'trim', array_map( 'strval', $own ) ), static function ( $n ) { return (bool) preg_match( '/^total.{2,}/i', $n ); } ) );
		}
		foreach ( $names as $n ) {
			$words = (array) preg_split( '/[\s\-]+|(?<=[a-z])(?=[A-Z])/', $n, -1, PREG_SPLIT_NO_EMPTY );
			$line  = (string) preg_replace( '/\b' . implode( '[\s\-]*', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, $words ) ) . '\b/iu', ' ', $line );
		}
		return $line;
	}

	/** The words of a total line in front of its first amount. */
	private static function label_of( array $total ): string {
		return substr( $total['line'], 0, $total['money'][0]['at'] );
	}

	private static function measure( string $word ): string {
		foreach ( self::MEASURES as $of => $words ) {
			if ( in_array( $word, $words, true ) ) {
				return $of;
			}
		}
		return '';
	}

	/** The one measure a text names; '' for none, or for two. */
	private static function measure_in( string $text ): string {
		$found = array();
		foreach ( self::MEASURES as $of => $words ) {
			if ( preg_match( '/\b(?:' . implode( '|', $words ) . ')\b/i', $text ) ) {
				$found[] = $of;
			}
		}
		return 1 === count( $found ) ? $found[0] : '';
	}

	/** How far a total and its rows may be apart: a unit of money, or what the rounding of all of them is likely to add up to. */
	private static function room( array $vals ): float {
		$sq = 0.0;
		foreach ( $vals as $v ) {
			$sq += $v['half'] * $v['half'];
		}
		return max( self::ROOM, 2 * sqrt( $sq ) );
	}

	/** Does the answer say that it shows only a part ("top 5", shares that do not reach the whole)? */
	private static function shows_a_part( string $text ): bool {
		if ( preg_match( '/\b(?:top|largest|biggest|first|newest|latest)\s+(?:\d+|three|four|five|six|seven|eight|nine|ten)\b|\btop\s+(?:customers|clients|accounts|cities|towns|people|sources|products|leads|jobs)\b|\branked\b|\bleaderboard\b|\bby\s+revenue\b|\b(?:and|plus)\s+\d+\s+(?:more|others?)\b/i', $text ) ) {
			return true;
		}
		if ( preg_match_all( '/(\d{1,3}(?:[.,]\d+)?)\s?%/', $text, $m ) && count( $m[1] ) >= 3 ) {
			$sum = array_sum( array_map( static function ( $p ) { return (float) str_replace( ',', '.', $p ); }, $m[1] ) );
			return $sum > 0 && $sum < 98;
		}
		return false;
	}

	/** The cells of a table line; null when it is none. */
	private static function cells( string $line ): ?array {
		if ( '' === $line || '|' !== $line[0] ) {
			return null;
		}
		$in = substr( $line, 1 );
		$in = '|' === substr( $in, -1 ) && '\\|' !== substr( $in, -2 ) ? substr( $in, 0, -1 ) : $in;
		return array_map( 'trim', (array) preg_split( '/(?<!\\\\)\|/', $in ) );
	}

	/** The line of dashes under a table's names. */
	private static function is_rule( string $line ): bool {
		return (bool) preg_match( '/^\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)*\|?\s*$/', trim( $line ) );
	}

	private static function next_line( array $lines, int $at ): string {
		for ( $i = $at + 1; $i < count( $lines ); $i++ ) {
			if ( '' !== trim( $lines[ $i ] ) ) {
				return $lines[ $i ];
			}
		}
		return '';
	}
}
