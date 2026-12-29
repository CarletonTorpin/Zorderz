<?php
/**
 * ZDZ_Price_Book_Packages - one price for a whole job, its parts listed with a count and no price.
 *
 * Some work is sold as one thing: "Outdoor lighting, installed" for one price, and under it what is in it, twelve path
 * lights and two flood lights, each with its count. The customer sees what they get and what it comes to, not what each
 * part costs. The price is worked out here from the count and the price of each part, never by the Ai and never by hand,
 * so the same notes always give the same price.
 *
 * A business describes its packages on Zorderz -> Price Book, or in its Identity Pack (pricing.yml `price_book.packages`);
 * they are kept in the option zdz_price_book_packages. Without one, nothing here changes a line.
 *
 *   id, name      the package, and the name of the one line that carries the price
 *   text          what stands under that line when nothing else does
 *   words         other ways that line is said
 *   parts         [ { id, name, words, price } ]  what it is made of. price: of one; none: the line's own price (from the
 *                 catalog, or as somebody gave it)
 *   general       names that say "one of the parts" and not which; the text under the line then says it
 *   general_part  the part meant when nothing says which ('' : the line is not counted, and that is said)
 *   sizes         [ { of, short, long, area, part } ]  a size that makes a line another part: in order, the first whose
 *                 limits hold the size (inches, either way round; none given: any size) names the part. of: the part the
 *                 words name ('' : a general name)
 *   extras        [ { id, name, words, price, with, each, count_words } ]  something that is in the price as well: each one
 *                 adds its price and, when `with` names a part, `each` pieces of that part. "2 large" says another number of
 *                 pieces, where `large` is one of count_words
 *   leave_out     [ { words, note } ]  what is never charged beside it: the line comes off, and note tells the team
 *   alone         what it costs when the customer takes the parts and does the work alone (ZDZ_Price_Book_Alone)
 *
 * apply() works on an estimate's lines ({ description, sub_description, dimensions, quantity, unit_price, ... }) and keeps
 * how it came to the price on them (`pb`, internal). A line is told by its name; the text under it is read for a size, and
 * for the part when the name is a general one. A line's notes are never read. A part whose price nobody knows stops the
 * working out, and that is said: a price that is too low is worse than none.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-zdz-price-book-alone.php';

final class ZDZ_Price_Book_Packages {

	use ZDZ_Price_Book_Alone;

	const OPTION     = 'zdz_price_book_packages';
	const PACK_PATH  = 'price_book.packages';
	const MAX        = 20;    // packages
	const MAX_PARTS  = 60;    // parts, extras, or rows of sizes in one
	const MAX_EACH   = 6;     // pieces of a part one extra takes, as said on its line

	public static function boot(): void {
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
	}

	/** The business's packages, checked; none until it has one. */
	public static function all(): array {
		$v = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		return is_array( $v ) && $v ? self::clean( $v )[0] : array();
	}

	/* ------------------------------------------------------------------ what is kept */

	/**
	 * A list of packages as it is kept, and what is wrong with it: [ packages, errors ]. A package with an error is left out.
	 *
	 * @return array{0:array[],1:string[]}
	 */
	public static function clean( $v ): array {
		$out    = array();
		$errors = array();
		$seen   = array();
		if ( ! is_array( $v ) || count( $v ) > self::MAX ) {
			/* translators: %d: how many */
			return array( array(), array( sprintf( __( 'A list of at most %d packages.', 'zorderz' ), self::MAX ) ) );
		}
		foreach ( array_values( $v ) as $n => $p ) {
			$bad  = array();
			$name = is_array( $p ) ? self::text( $p['name'] ?? '', 120 ) : '';
			/* translators: %d: the package's place in the list */
			$who  = '' !== $name ? '"' . $name . '"' : sprintf( __( 'Package %d', 'zorderz' ), $n + 1 );
			if ( '' === $name ) {
				$errors[] = $who . ': ' . __( 'it needs a name.', 'zorderz' );
				continue;
			}
			$id = self::id( $p['id'] ?? '', $name );
			if ( isset( $seen[ $id ] ) ) {
				$errors[] = $who . ': ' . __( 'another package has the same id.', 'zorderz' );
				continue;
			}
			$parts = self::rows( $p['parts'] ?? array(), $who, $bad );
			if ( ! $parts && ! $bad ) {
				$bad[] = __( 'it needs at least one part.', 'zorderz' );
			}
			$extras = self::rows( $p['extras'] ?? array(), $who, $bad, $parts );
			$sizes  = array();
			foreach ( is_array( $p['sizes'] ?? null ) ? array_slice( array_values( $p['sizes'] ), 0, self::MAX_PARTS ) : array() as $s ) {
				$of   = is_array( $s ) ? self::named( $s['of'] ?? '', $parts ) : null;
				$part = is_array( $s ) ? self::named( $s['part'] ?? '', $parts ) : null;
				$lim  = array();
				foreach ( array( 'short', 'long', 'area' ) as $k ) {
					$x = is_array( $s ) ? ( $s[ $k ] ?? null ) : null;
					$x = null === $x || '' === $x ? null : ( is_numeric( $x ) && (float) $x > 0 && (float) $x < 1000000 ? (float) $x : false );
					$lim[ $k ] = $x;
				}
				if ( null === $of || null === $part || '' === $part || in_array( false, $lim, true ) ) {
					$bad[] = __( 'a row about sizes names a part it does not have, or a size that is no number.', 'zorderz' );
					continue;
				}
				$sizes[] = array( 'of' => $of, 'short' => $lim['short'], 'long' => $lim['long'], 'area' => $lim['area'], 'part' => $part );
			}
			$leave = array();
			foreach ( is_array( $p['leave_out'] ?? null ) ? array_slice( array_values( $p['leave_out'] ), 0, self::MAX_PARTS ) : array() as $l ) {
				$l = is_array( $l ) && array_key_exists( 'words', $l ) ? $l : array( 'words' => $l );
				$w = self::words( $l['words'] );
				if ( ! $w ) {
					$bad[] = __( 'a row of what is never charged beside it has no words.', 'zorderz' );
					continue;
				}
				$leave[] = array( 'words' => $w, 'note' => self::text( $l['note'] ?? '', 200 ) );
			}
			$gen  = self::words( $p['general'] ?? array() );
			$meant = self::named( $p['general_part'] ?? '', $parts );
			if ( null === $meant ) {
				$bad[] = __( 'the part a general name means is not one of its parts.', 'zorderz' );
			}
			$alone = self::clean_alone( $p['alone'] ?? null, $parts, $extras, $bad );
			if ( $bad ) {
				foreach ( array_unique( $bad ) as $b ) {
					$errors[] = $who . ': ' . $b;
				}
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'           => $id,
				'name'         => $name,
				'text'         => self::text( $p['text'] ?? '', 300 ),
				'words'        => self::words( $p['words'] ?? array() ),
				'parts'        => $parts,
				'general'      => $gen,
				'general_part' => (string) $meant,
				'sizes'        => $sizes,
				'extras'       => $extras,
				'leave_out'    => $leave,
			) + ( null !== $alone ? array( 'alone' => $alone ) : array() );
		}
		return array( $out, $errors );
	}

	/** The parts of a package, or (with $parts) its extras. */
	private static function rows( $v, string $who, array &$bad, ?array $parts = null ): array {
		$out = array();
		foreach ( is_array( $v ) ? array_slice( array_values( $v ), 0, self::MAX_PARTS ) : array() as $r ) {
			$name = is_array( $r ) ? self::text( $r['name'] ?? '', 120 ) : '';
			if ( '' === $name ) {
				$bad[] = __( 'every part and every extra needs a name.', 'zorderz' );
				continue;
			}
			$id = self::id( $r['id'] ?? '', $name );
			if ( isset( $out[ $id ] ) || isset( $parts[ $id ] ) ) {
				/* translators: %s: a part's name */
				$bad[] = sprintf( __( 'two of its parts or extras are both "%s".', 'zorderz' ), $name );
				continue;
			}
			$price = $r['price'] ?? null;
			$price = null === $price || '' === $price ? null : $price;
			if ( null !== $price && ( ! is_numeric( $price ) || (float) $price < 0 || (float) $price > self::max_money() ) ) {
				/* translators: %s: a part's name */
				$bad[] = sprintf( __( 'the price of "%s" is no amount.', 'zorderz' ), $name );
				continue;
			}
			$row = array( 'id' => $id, 'name' => $name, 'words' => self::words( $r['words'] ?? array() ), 'price' => null === $price ? null : round( (float) $price, 2 ) );
			$own = $r['alone'] ?? null;   // its price for a customer who does the work alone
			if ( null !== $own && '' !== $own ) {
				if ( ! is_numeric( $own ) || (float) $own < 0 || (float) $own > self::max_money() ) {
					/* translators: %s: a part's name */
					$bad[] = sprintf( __( 'the price of "%s" for a customer who does the work alone is no amount.', 'zorderz' ), $name );
					continue;
				}
				$row['alone'] = round( (float) $own, 2 );
			}
			if ( null !== $parts ) {
				$with = self::named( $r['with'] ?? '', $parts );
				if ( null === $with ) {
					/* translators: %s: an extra's name */
					$bad[] = sprintf( __( '"%s" takes a part the package does not have.', 'zorderz' ), $name );
					continue;
				}
				$row += array( 'with' => $with, 'each' => max( 1, min( self::MAX_EACH, (int) ( $r['each'] ?? 1 ) ) ), 'count_words' => self::words( $r['count_words'] ?? array() ) );
			}
			$out[ $id ] = $row;
		}
		return $out;
	}

	/** The id of one of these parts, given by its id or its name; '' for none; null when it is not one of them. */
	private static function named( $v, array $parts ): ?string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		if ( '' === $v || isset( $parts[ $v ] ) ) {
			return $v;
		}
		foreach ( $parts as $id => $p ) {
			if ( 0 === strcasecmp( $p['name'], $v ) ) {
				return (string) $id;
			}
		}
		return null;
	}

	private static function id( $v, string $name ): string {
		$v = is_scalar( $v ) ? strtolower( trim( (string) $v ) ) : '';
		if ( 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}\z/', $v ) ) {
			return $v;
		}
		$v = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name ) ), '-' );
		return '' !== $v ? substr( $v, 0, 64 ) : 'p' . substr( md5( $name ), 0, 12 );
	}

	private static function text( $v, int $max ): string {
		return is_scalar( $v ) ? ZDZ_Price_Book::clean_text( (string) $v, $max ) : '';
	}

	/** Words or phrases: a list, or one text with commas between them. */
	private static function words( $v ): array {
		$v   = is_array( $v ) ? $v : ( is_scalar( $v ) ? (array) preg_split( '/\s*[,\r\n]\s*/u', (string) $v ) : array() );
		$out = array();
		foreach ( array_slice( $v, 0, 60 ) as $w ) {
			$w = self::text( $w, 200 );
			if ( '' !== $w ) {
				$out[ mb_strtolower( $w ) ] = $w;
			}
		}
		return array_values( $out );
	}

	private static function max_money(): float {
		return ZDZ_Price_Book::MAX_MONEY * ( class_exists( 'ZDZ_Business_Profile' ) ? (float) ZDZ_Business_Profile::money_scale() : 1.0 );
	}

	/* ------------------------------------------------------------------ reading a line */

	/**
	 * One word or phrase as a pattern: whole words in any case, one or many of them, any space or hyphen between them. "re:..."
	 * is a pattern as it stands; one that cannot be read is nothing.
	 */
	private static function pattern( string $w ): string {
		if ( 0 === strpos( $w, 're:' ) ) {
			$p = '/' . str_replace( '/', '\/', substr( $w, 3 ) ) . '/iu';
			return '' !== substr( $w, 3 ) && false !== @preg_match( $p, '' ) ? $p : '';   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern from the price book that does not compile is left out
		}
		$parts = (array) preg_split( '/[\s\-]+/u', $w, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parts ) {
			return '';
		}
		$last           = count( $parts ) - 1;
		$parts[ $last ] = mb_strlen( $parts[ $last ] ) > 3 ? (string) preg_replace( '/(?<!s)s\z/iu', '', $parts[ $last ] ) : $parts[ $last ];
		return '/(?<![\p{L}\p{N}])' . implode( '[\s\-]*', array_map( static function ( $p ) {
			return preg_quote( $p, '/' );
		}, $parts ) ) . '(?:e?s)?(?![\p{L}\p{N}])/iu';
	}

	/** How many letters of $text the longest of these words takes; 0 when it names none. */
	private static function hit( array $words, string $text, bool $at_start = false ): int {
		$most = 0;
		foreach ( $words as $w ) {
			$p = self::pattern( (string) $w );
			if ( '' !== $p && preg_match( $p, $text, $m, PREG_OFFSET_CAPTURE ) && ( ! $at_start || '' === trim( substr( $text, 0, $m[0][1] ), " \t-,:.\u{2013}\u{2014}" ) ) ) {
				$most = max( $most, mb_strlen( $m[0][0] ), 1 );
			}
		}
		return $most;
	}

	private static function own_words( array $row ): array {
		return array_merge( array( $row['name'] ), $row['words'] );
	}

	/** The part this text names, by the longest of its words; '' for none. */
	private static function part_in( array $p, string $text ): string {
		$best = '';
		$most = 0;
		foreach ( $p['parts'] as $id => $row ) {
			$n = self::hit( self::own_words( $row ), $text );
			if ( $n > $most ) {
				$best = (string) $id;
				$most = $n;
			}
		}
		return $best;
	}

	/** Is this no line of goods or work: money off, a credit, a tax, a line that only says something? */
	private static function no_goods( array $li ): bool {
		$d = (string) ( $li['description'] ?? '' );
		return ! empty( $li['is_discount'] ) || (float) ( $li['unit_price'] ?? 0 ) < 0
			|| ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_metadata_line( $d, $li['unit_price'] ?? 0 ) )
			|| 1 === preg_match( '/^\s*(?:property\s+)?location\b|\b(?:discount|credit|price\s*adjust|reduction|coupon)\b|^\s*tax\b/i', $d );
	}

	/** The line's size in inches, [ short, long ], or null: its own field, else its words. */
	private static function size_of( array $li ): ?array {
		foreach ( array( $li['dimensions'] ?? '', (string) ( $li['description'] ?? '' ) . ' ' . (string) ( $li['sub_description'] ?? '' ) ) as $t ) {
			list( $w, $h ) = ZDZ_Price_Book::parse_wh( is_scalar( $t ) ? (string) $t : '' );
			if ( null !== $w && null !== $h ) {
				return array( min( $w, $h ), max( $w, $h ) );
			}
		}
		return null;
	}

	/** The name without the package's own name in it: "Outdoor lighting - flood light" is a flood light. */
	private static function rest_of( array $own, string $name ): string {
		usort( $own, static function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
		foreach ( $own as $w ) {
			$x    = self::pattern( (string) $w );
			$name = '' !== $x ? (string) preg_replace( $x, ' ', $name ) : $name;
		}
		return $name;
	}

	/**
	 * What a line is in a package: { is: total | part | extra | out, part, extra, size_made }, or null when it is none of its
	 * lines. part '' : a general name, and nothing says which part. $by_size false: by its words alone.
	 */
	private static function read( array $p, array $li, bool $by_size = true ): ?array {
		$name = (string) ( $li['description'] ?? '' );
		if ( '' === trim( $name ) || self::no_goods( $li ) ) {
			return null;
		}
		$is   = static function ( string $what, string $part = '', string $extra = '', bool $made = false ): array {
			return array( 'is' => $what, 'part' => $part, 'extra' => $extra, 'size_made' => $made );
		};
		$own  = array_merge( array( $p['name'] ), $p['words'], array_filter( array( $p['alone']['rest'] ?? '' ), 'strlen' ) );
		$all  = self::hit( $own, $name ) > 0;
		$rest = $all ? self::rest_of( $own, $name ) : $name;
		foreach ( $p['extras'] as $id => $x ) {   // an extra is told by how the name begins: a line that only mentions one is not it
			if ( self::hit( self::own_words( $x ), $name, true ) || self::hit( self::own_words( $x ), $rest, true ) ) {
				return $is( 'extra', '', (string) $id );
			}
		}
		$part = self::part_in( $p, $rest );
		if ( '' === $part && $all ) {
			return $is( 'total' );
		}
		if ( '' === $part ) {
			if ( ! self::hit( $p['general'], $name ) ) {
				foreach ( $p['leave_out'] as $n => $l ) {
					if ( self::hit( $l['words'], $name ) ) {
						return $is( 'out', (string) $n );
					}
				}
				return null;
			}
			$part = self::part_in( $p, (string) ( $li['sub_description'] ?? '' ) );
		}
		$size = $by_size ? self::size_of( $li ) : null;
		$by   = null === $size ? null : self::part_by_size( $p, $part, $size );
		$made = null !== $by && $by !== $part;
		$part = $made ? $by : $part;
		return $is( 'part', '' !== $part ? $part : $p['general_part'], '', $made );
	}

	/** The part this size makes a line that is $of ('' : a general name); null when no row speaks of it. */
	private static function part_by_size( array $p, string $of, array $size ): ?string {
		foreach ( $p['sizes'] as $s ) {
			if ( $s['of'] === $of
				&& ( null === $s['short'] || $size[0] <= $s['short'] + 1e-6 )
				&& ( null === $s['long'] || $size[1] <= $s['long'] + 1e-6 )
				&& ( null === $s['area'] || $size[0] * $size[1] <= $s['area'] + 1e-6 ) ) {
				return $s['part'];
			}
		}
		return null;
	}

	/** How many pieces one extra takes: "2 large" on its line, else what the package says. A size ("10 x 12 large") is no number of them. */
	private static function each_of( array $x, array $li ): int {
		$t = (string) ( $li['description'] ?? '' ) . ' ' . (string) ( $li['sub_description'] ?? '' );
		foreach ( $x['count_words'] as $w ) {
			$p = self::pattern( (string) $w );
			if ( '' !== $p && preg_match( '/(?<![\dx\x{00D7}.])(?<![x\x{00D7}]\s)\b([1-' . self::MAX_EACH . '])\s*x?\s*' . substr( $p, 1, -3 ) . '/iu', $t, $m ) ) {
				return (int) $m[1];
			}
		}
		return $x['each'];
	}

	private static function count_of( array $li ): float {
		$q = $li['quantity'] ?? 1;
		return is_numeric( $q ) ? max( 0.0, (float) $q ) : 1.0;
	}

	/* ------------------------------------------------------------------ working it out */

	/**
	 * What one package comes to on these lines, or null when none of them is a part of it: { total (null: a part has no
	 * price), lines: [ key => what read() said, with unit ], totals: [ keys of lines that carry the price ], rows (the working
	 * out), short: [ names without a price ] }. $skip: lines that are another package's.
	 */
	private static function work_out( array $p, array $items, array $skip = array(), bool $by_size = true ): ?array {
		$lines  = array();
		$totals = array();
		$rows   = array();
		$short  = array();
		$sum    = 0.0;
		$any    = false;
		foreach ( $items as $k => $li ) {
			$r = is_array( $li ) && ! isset( $skip[ $k ] ) ? self::role( $p, $k, $li, $by_size ) : null;
			if ( null === $r ) {
				continue;
			}
			if ( 'total' === $r['is'] ) {
				$totals[] = $k;
				continue;
			}
			if ( 'out' === $r['is'] ) {
				$lines[ $k ] = $r;
				continue;
			}
			$any = true;
			$qty = self::count_of( $li );
			if ( 'extra' === $r['is'] ) {
				$x      = $p['extras'][ $r['extra'] ];
				$each   = '' !== $x['with'] ? self::each_of( $x, $li ) : 0;
				$one    = $each ? $p['parts'][ $x['with'] ]['price'] : 0.0;
				$unit   = null === $x['price'] || null === $one ? null : $x['price'] + $each * $one;
				$name   = $x['name'];
				$rows[] = array( 'extra' => $r['extra'], 'name' => $name, 'qty' => $qty, 'unit' => $unit, 'with' => $x['with'], 'pieces' => $each * $qty );
			} else {
				$part   = '' !== $r['part'] ? $p['parts'][ $r['part'] ] : null;
				$unit   = $part ? ( $part['price'] ?? self::own_price( $li ) ) : null;
				$unit   = null !== $unit && $part && array_key_exists( 'by', $part ) ? ( null === $part['by'] ? null : $unit * $part['by'] ) : $unit;
				$name   = $part ? $part['name'] : (string) $li['description'];
				$rows[] = array( 'part' => $r['part'], 'name' => $name, 'qty' => $qty, 'unit' => $unit );
			}
			$lines[ $k ] = $r + array( 'unit' => $unit );
			if ( null === $unit ) {
				$short[ $name ] = $name;
			} else {
				$sum += $unit * $qty;
			}
		}
		return $any ? array( 'total' => $short ? null : self::round( $sum ), 'lines' => $lines, 'totals' => $totals, 'rows' => $rows, 'short' => array_values( $short ) ) : null;
	}

	/** What this line is in the package: its own line where that is known already (`heads`), else as read() says. */
	private static function role( array $p, $k, array $li, bool $by_size = true ): ?array {
		return in_array( $k, $p['heads'] ?? array(), true ) ? array( 'is' => 'total', 'part' => '', 'extra' => '', 'size_made' => false ) : self::read( $p, $li, $by_size );
	}

	/** What one of a line costs when the package has no price for the part: the line's own price, or the one it was worked out with. */
	private static function own_price( array $li ): ?float {
		foreach ( array( $li['unit_price'] ?? null, $li['pb']['full'] ?? null, $li['pb']['unit'] ?? null ) as $v ) {
			if ( is_numeric( $v ) && (float) $v > 0 ) {
				return (float) $v;
			}
		}
		return null;
	}

	private static function round( float $v ): float {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'round_money' ) ? (float) ZDZ_Business_Profile::round_money( $v ) : round( $v, 2 );
	}

	/**
	 * The lines with every package worked out: one line carries the price, the parts and extras stand with their count at no
	 * price, and what is never charged beside it is gone. { items, flags }; flags: one plain sentence for each thing somebody
	 * should know.
	 *
	 * $was: the lines as they stood before a change. The price is then worked out again only when what is in the package
	 * changed: a price somebody set stays when only a word did. $by_size false: a size makes no line another part (the person
	 * asked for the prices to be left alone).
	 */
	public static function apply( array $items, ?array $was = null, bool $by_size = true ): array {
		$items  = array_values( $items );
		$was    = null === $was ? null : array_values( $was );
		$flags  = array();
		$mine   = array();   // lines of a package that was worked out
		$theirs = array();   // the same, as they stood before
		$gone   = array();
		$first  = array();   // key => a line to stand before it
		$after  = array();   // key => lines to stand behind it
		$before = null === $was ? array() : iterator_to_array( self::each_pass( $was, $theirs ) );
		foreach ( self::each_pass( $items, $mine ) as $id => $pass ) {
			$p = $pass['p'];
			$w = self::work_out( $p, $items, $mine + $pass['not'], $by_size );
			if ( null === $w ) {
				foreach ( $pass['rest'] ? $items : array() as $k => $li ) {   // the customer does all of it: the line for the rest has nothing to carry
					if ( is_array( $li ) && ! isset( $mine[ $k ] ) && ! isset( $pass['not'][ $k ] ) && 'total' === ( self::read( $p, $li, false )['is'] ?? '' ) ) {
						$gone[ $k ] = $mine[ $k ] = true;
						/* translators: %s: a line's name */
						$flags[] = sprintf( __( '"%s" is taken off: the customer does all of that work alone.', 'zorderz' ), (string) $li['description'] );
					}
				}
				continue;
			}
			$b      = isset( $before[ $id ] ) ? self::work_out( $before[ $id ]['p'], $was, $theirs + $before[ $id ]['not'], $by_size ) : null;
			$mine   += array_fill_keys( array_merge( array_keys( $w['lines'] ), $w['totals'] ), true );
			$theirs += $b ? array_fill_keys( array_merge( array_keys( $b['lines'] ), $b['totals'] ), true ) : array();
			$at     = $w['totals'][0] ?? null;
			$had    = $b && $b['totals'] ? self::round( (float) ( $was[ $b['totals'][0] ]['unit_price'] ?? 0 ) * self::count_of( $was[ $b['totals'][0] ] ) ) : 0.0;
			$same   = $had > 0 && null !== $at && null !== $b['total'] && null !== $w['total'] && abs( $b['total'] - $w['total'] ) < 0.005;
			if ( $w['short'] ) {
				/* translators: 1: the package, 2: names of its parts */
				$flags[] = sprintf( __( '%1$s: no price is known for %2$s, so the one price was not worked out. Give it one on the Price Book\'s page, or price the job by hand.', 'zorderz' ), $p['name'], implode( ', ', $w['short'] ) );
				if ( $had <= 0 || null === $at ) {
					continue;
				}
			}
			$team = array();
			foreach ( $w['lines'] as $k => $r ) {
				if ( 'out' === $r['is'] ) {
					$gone[ $k ] = true;
					$note       = $p['leave_out'][ (int) $r['part'] ]['note'];
					$team       = isset( $p['heads'] ) ? $team : array_merge( $team, array( '' !== $note ? $note : (string) $items[ $k ]['description'] ) );   // nothing for the team to do where the customer does it
					/* translators: 1: a line's name, 2: the package */
					$flags[] = sprintf( __( '"%1$s" is taken off: it is in the price of %2$s.', 'zorderz' ), (string) $items[ $k ]['description'], $p['name'] );
					continue;
				}
				if ( $r['size_made'] && ! self::hit( self::own_words( $p['parts'][ $r['part'] ] ), (string) $items[ $k ]['description'] ) ) {
					$items[ $k ]['description'] = $p['parts'][ $r['part'] ]['name'];   // the billing system keeps no size: the words must say which part it is
				}
				$full = 'part' === $r['is'] && '' !== $r['part'] && array_key_exists( 'by', $p['parts'][ $r['part'] ] ) ? self::own_price( $items[ $k ] ) : null;   // a share was taken of the line's own price: the whole of it stays known
				$items[ $k ]['unit_price'] = 0.0;
				$items[ $k ]['pb']         = array( 'kind' => 'package_' . $r['is'], 'package' => $p['id'], 'part' => 'extra' === $r['is'] ? $r['extra'] : $r['part'], 'unit' => $r['unit'], 'priced' => null !== $r['unit'], 'flags' => array() ) + ( null !== $full ? array( 'full' => $full ) : array() );
			}
			if ( null !== $at ) {
				$items[ $at ]['description'] = self::head_name( $pass['whole'], $pass['rest'], (string) $items[ $at ]['description'] );
			}
			if ( ! empty( $pass['moved'] ) ) {
				$after[ $pass['last'] ] = $pass['moved'];
			}
			foreach ( array_slice( $w['totals'], 1 ) as $k ) {
				$items[ $k ]['unit_price'] = 0.0;   // said twice, charged once
				$items[ $k ]['pb']         = array( 'kind' => 'package_part', 'package' => $p['id'], 'part' => '', 'unit' => 0.0, 'priced' => true, 'flags' => array() );
			}
			if ( $same || $w['short'] ) {
				continue;   // the price stands as it was
			}
			foreach ( $w['rows'] as $row ) {
				if ( '' !== (string) ( $row['with'] ?? '' ) ) {
					/* translators: 1: an extra, 2: how many, 3: pieces of a part, 4: the part */
					$team[] = sprintf( __( '%1$s (in the price): %2$s, with %3$s of %4$s', 'zorderz' ), $row['name'], self::num( $row['qty'] ), self::num( $row['pieces'] ), $p['parts'][ $row['with'] ]['name'] );
				}
			}
			$line = null !== $at ? $items[ $at ] : array( 'description' => $p['name'], 'sub_description' => '', 'quantity' => 1, 'unit_price' => 0.0, 'notes' => '' );
			$old  = self::round( (float) ( $line['unit_price'] ?? 0 ) * self::count_of( $line ) );
			$sums = array_filter( array( $w['total'], $b['total'] ?? null ), 'is_numeric' );
			if ( $old > 0 && ! array_filter( $sums, static function ( $s ) use ( $old ) { return abs( $s - $old ) < 0.005; } ) ) {
				/* translators: 1: the package, 2: the price worked out, 3: the price the line had */
				$flags[] = sprintf( __( '%1$s: %2$s, worked out from its parts (the line had %3$s). Use a discount line for a negotiated price.', 'zorderz' ), $p['name'], self::money( $w['total'] ), self::money( $old ) );
			}
			$line['sub_description'] = '' !== trim( (string) ( $line['sub_description'] ?? '' ) ) ? $line['sub_description'] : $p['text'];
			$line['quantity']        = 1;
			$line['unit_price']      = $w['total'];
			$line['pb']              = array( 'kind' => 'package', 'package' => $p['id'], 'total' => $w['total'], 'parts' => $w['rows'], 'team' => $team, 'priced' => true, 'flags' => array() );
			if ( null !== $at ) {
				$items[ $at ] = $line;
			} else {
				$first[ min( array_keys( array_filter( $w['lines'], static function ( $r ) { return 'out' !== $r['is']; } ) ) ) ] = $line;
			}
		}
		$out   = array();
		$moved = $after ? array_fill_keys( array_merge( ...array_values( $after ) ), true ) : array();
		foreach ( $items as $k => $li ) {
			if ( isset( $first[ $k ] ) ) {
				$out[] = $first[ $k ];
			}
			if ( ! isset( $gone[ $k ] ) && ! isset( $moved[ $k ] ) ) {
				$out[] = $li;
			}
			foreach ( $after[ $k ] ?? array() as $m ) {
				$out[] = $items[ $m ];
			}
		}
		return array( 'items' => $out, 'flags' => $flags );
	}

	/**
	 * Lines on their way to be saved, whose counts somebody may have changed since the price was worked out: worked out again
	 * where the count of a part changed and the price is still the one that was worked out, else as they are.
	 */
	public static function still_right( array $items ): array {
		$none = array();
		foreach ( self::each_pass( $items, $none ) as $pass ) {
			$p  = $pass['p'];
			$w  = self::work_out( $p, $items, $pass['not'] );
			$at = $w['totals'][0] ?? null;
			$pb = null !== $at && is_array( $items[ $at ]['pb'] ?? null ) ? $items[ $at ]['pb'] : array();
			$is = is_numeric( $pb['total'] ?? null ) ? array( (float) $pb['total'], class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::round_price( (float) $pb['total'] ) : (float) $pb['total'] ) : array( 0.0, 0.0 );   // as it was worked out, and as the house rounds that
			$pr = (float) ( null !== $at ? ( $items[ $at ]['unit_price'] ?? 0 ) : 0 );
			if ( $w && ( $pb['package'] ?? '' ) === $p['id'] && is_numeric( $pb['total'] ?? null ) && null !== $w['total'] && abs( $w['total'] - (float) $pb['total'] ) >= 0.005
				&& min( abs( $pr - $is[0] ), abs( $pr - $is[1] ) ) < 0.005 ) {
				return self::apply( $items )['items'];
			}
		}
		return $items;
	}

	/** The keys of the lines at no price whose price is in a package's line on the same estimate, worked out from the lines themselves. */
	public static function covered( array $items ): array {
		$out  = array();
		$none = array();
		foreach ( self::each_pass( $items, $none ) as $pass ) {
			$in     = array();
			$priced = false;
			foreach ( $items as $k => $li ) {
				$r = is_array( $li ) && ! isset( $pass['not'][ $k ] ) ? self::role( $pass['p'], $k, $li ) : null;
				if ( null === $r || 'out' === $r['is'] ) {
					continue;
				}
				$has    = (float) ( $li['unit_price'] ?? 0 ) > 0;
				$priced = $priced || ( 'total' === $r['is'] && $has );
				if ( ! $has ) {
					$in[] = $k;
				}
			}
			$out = $priced ? array_merge( $out, $in ) : $out;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * What the change from $was to $now (lines as the billing system has them: { name, description, qty, rate }) makes of each
	 * package's price: [ index in $now of the line that carries it => the price, worked out again ]. Only where what is in the
	 * package changed, every part has a price, and nobody changed that line's price in the same step.
	 */
	public static function again( array $was, array $now ): array {
		$shape = static function ( array $lines ): array {
			return array_map( static function ( $l ) {
				return array( 'description' => (string) ( $l['name'] ?? '' ), 'sub_description' => (string) ( $l['description'] ?? '' ), 'quantity' => $l['qty'] ?? 1, 'unit_price' => $l['rate'] ?? 0 );
			}, array_values( $lines ) );
		};
		$a   = $shape( $was );
		$b   = $shape( $now );
		$out = array();
		$none = array();
		$had  = iterator_to_array( self::each_pass( $a, $none ) );
		foreach ( self::each_pass( $b, $none ) as $id => $pass ) {
			$x = isset( $had[ $id ] ) ? self::work_out( $had[ $id ]['p'], $a, $had[ $id ]['not'] ) : null;
			$y = self::work_out( $pass['p'], $b, $pass['not'] );
			if ( ! isset( $had[ $id ] ) && $y && null !== $y['total'] && array_filter( array_column( $a, 'unit_price' ) ) && (float) $b[ $y['totals'][0] ]['unit_price'] <= 0 && 1.0 === self::count_of( $b[ $y['totals'][0] ] ) ) {
				$out[ $y['totals'][0] ] = $y['total'];   // a line for what the customer does alone was put on in this step, without a price
				continue;
			}
			if ( ! $x || ! $y || ! $x['totals'] || ! $y['totals'] || null === $y['total'] || null === $x['total'] || abs( $x['total'] - $y['total'] ) < 0.005 ) {
				continue;
			}
			$old = $a[ $x['totals'][0] ];
			$new = $b[ $y['totals'][0] ];
			if ( (float) $old['unit_price'] <= 0 || abs( (float) $old['unit_price'] - (float) $new['unit_price'] ) >= 0.005 || 1.0 !== self::count_of( $new ) ) {
				continue;   // not priced as one yet, or the person set its price in this very step
			}
			$out[ $y['totals'][0] ] = $y['total'];
		}
		return $out;
	}

	/**
	 * The jobs at one price among a document's lines ({ name, description, qty, rate }), for the screen where they are changed:
	 * [ { line, name, total (what its parts come to), parts: [ line => what one of it adds ] } ], only those with a price.
	 */
	public static function jobs( array $lines ): array {
		$items = array_map( static function ( $l ) {
			return array( 'description' => (string) ( $l['name'] ?? '' ), 'sub_description' => (string) ( $l['description'] ?? '' ), 'quantity' => $l['qty'] ?? 1, 'unit_price' => $l['rate'] ?? 0 );
		}, array_values( $lines ) );
		$out   = array();
		$none  = array();
		foreach ( self::each_pass( $items, $none ) as $pass ) {
			$w = self::work_out( $pass['p'], $items, $pass['not'] );
			if ( ! $w || null === $w['total'] || ! $w['totals'] || (float) $items[ $w['totals'][0] ]['unit_price'] <= 0 ) {
				continue;
			}
			$parts = array();
			foreach ( $w['lines'] as $k => $r ) {
				if ( isset( $r['unit'] ) ) {
					$parts[ $k ] = $r['unit'];
				}
			}
			$out[] = array( 'line' => $w['totals'][0], 'name' => $items[ $w['totals'][0] ]['description'], 'total' => $w['total'], 'parts' => $parts );
		}
		return $out;
	}

	private static function num( $v ): string {
		return rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' );
	}

	private static function money( float $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $v ) : '$' . number_format( $v, 2 );
	}

	/** How the Ai writes the lines of a package: counts, never a price. '' without one. */
	public static function prompt_block(): string {
		$out = array();
		foreach ( self::all() as $p ) {
			$names = array_map( static function ( $r ) { return $r['name'] . ( $r['words'] ? ' (' . implode( ', ', array_slice( array_filter( $r['words'], static function ( $w ) { return 0 !== strpos( $w, 're:' ); } ), 0, 8 ) ) . ')' : '' ); }, $p['parts'] );
			$b     = array( '- "' . $p['name'] . '" is sold at ONE price. Its parts: ' . implode( '; ', $names ) . '. Write one line for each part, named as here, with its quantity and unit_price 0.00.' );
			foreach ( $p['extras'] as $x ) {
				$b[] = '  "' . $x['name'] . '" is in that price too: one line, unit_price 0.00, its quantity the number of them' . ( $x['count_words'] ? '; when more than one piece goes with each, write "(N ' . $x['count_words'][0] . ')" in its sub_description' : '' ) . '.';
			}
			foreach ( $p['leave_out'] as $l ) {
				$b[] = '  Never charge beside it: ' . implode( ', ', $l['words'] ) . '.';
			}
			if ( isset( $p['alone'] ) ) {
				$b[] = self::alone_prompt( $p );
			}
			$out[] = implode( "\n", $b );
		}
		return $out ? "## One price for the whole job\nThe system works out the one price from the parts and their counts and adds the line that carries it. Do not add anything up.\n" . implode( "\n", $out ) : '';
	}

	/* ------------------------------------------------------------------ the Identity Pack */

	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		$consumers['price-book-packages'] = ZDZ_Identity_Pack::option_consumer( __( 'Price book: one price for a whole job', 'zorderz' ), 'pricing', array( self::PACK_PATH ), array( __CLASS__, 'pack_plan' ) );
		return $consumers;
	}

	/** pricing.yml price_book.packages: the whole list, or nothing of it. */
	public static function pack_plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		if ( array_key_exists( self::PACK_PATH, $data ) ) {
			list( $ok, $errors ) = self::clean( $data[ self::PACK_PATH ] );
			if ( $errors ) {
				$plan['refused'][] = array( 'path' => self::PACK_PATH, 'why' => implode( ' ', array_slice( $errors, 0, 5 ) ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, self::PACK_PATH, self::OPTION, $ok );
			}
		}
		return $plan;
	}
}
