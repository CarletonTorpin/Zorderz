<?php
/**
 * ZEST_Sizes - what was measured, kept apart from the words.
 *
 * Some businesses do not want sizes on the customer's paper: with them, any other firm can quote the same job. The team
 * needs them all the same, to cut, order, and install. When the business says so (Zorderz -> Settings, "Sizes on the
 * customer's paper"; option zest_sizes_on_paper, document-conventions.yml `estimate.sizes_on_paper: team_only`), the size of
 * each line stands in its own field ($li['dimensions']), shown in the review as "Team only", written in square brackets on
 * the CRM lead, where the preparation app reads it, and taken out of every word that goes to the customer. Until then
 * ("keep") nothing here changes a line.
 *
 * Three layers keep a size off the paper, for any one of them can fail:
 *   prompt()   the Ai is told to write sizes in their own field and nowhere else
 *   settle()   a size left in a line's words is moved to that field, when the line is read and again before it is saved
 *   paper()    the lines on their way to the customer are cleaned once more, whoever wrote them
 *
 * A SIZE THAT IS PART OF A NAME STAYS: "60x40 cotton" is a kind of cotton. Such names are the ones the business lists
 * (zest_size_names, `estimate.size_names`) and those of its own catalog, the items' names and other words.
 *
 * Two lines that read the same once their sizes are gone are told apart: "(Set 1)", "(Set 2)".
 *
 * What a line says about itself (its note) goes on the paper too when the business wants that (zest_line_notes,
 * `estimate.line_notes_on_paper`): customer_text().
 *
 * Sizes are read in inches, feet, millimetres, centimetres, and metres; the words for them are English, as the rest of
 * the parser's are.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-same-lines.php';

final class ZEST_Sizes {

	const OPT       = 'zest_sizes_on_paper';
	const NAMES_OPT = 'zest_size_names';
	const NOTES_OPT = 'zest_line_notes';

	/** The size field's longest text. */
	const MOST = 200;

	/** @var bool are measurements being read (apart())? */
	private static $apart = false;

	/** While $read runs, sizes are kept apart whatever the business chose for its paper: measurements are read for the team. */
	public static function apart( callable $read ) {
		$was         = self::$apart;
		self::$apart = true;
		try {
			return $read();
		} finally {
			self::$apart = $was;
		}
	}

	/** Are sizes the team's alone? */
	public static function team_only(): bool {
		return self::$apart || 'team_only' === ( function_exists( 'get_option' ) ? get_option( self::OPT, 'keep' ) : 'keep' );
	}

	/** Does the note of a line stand on the customer's paper? */
	public static function notes_on_paper(): bool {
		return 'paper' === ( function_exists( 'get_option' ) ? get_option( self::NOTES_OPT, 'team' ) : 'team' );
	}

	/** A list of names, from a list or from one text with commas; each with a figure in it. */
	public static function clean_names( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : (array) preg_split( '/\s*[,\r\n]\s*/u', is_scalar( $v ) ? (string) $v : '' ) as $n ) {
			$n = is_scalar( $n ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $n ) ) ) : '';
			if ( '' !== $n && mb_strlen( $n ) <= 80 && 1 === preg_match( '/\d/', $n ) ) {
				$out[ mb_strtolower( $n ) ] = $n;
			}
		}
		return array_slice( array_values( $out ), 0, 200 );
	}

	/* ------------------------------------------------------------------ reading sizes in words */

	const NUMBER = '(?:\d+(?:[.,]\d+)?(?:[\s\-]+\d{1,2}\/\d{1,2}|\s?[\x{00BC}-\x{00BE}\x{2150}-\x{215E}])?|\d{1,2}\/\d{1,2}|[\x{00BC}-\x{00BE}\x{2150}-\x{215E}])[+\-]?';
	const UNIT   = '(?:inch(?:es)?(?![\p{L}])|in\.(?![\p{L}])|["\x{201C}\x{201D}\x{2033}]|\'\'|[\'\x{2019}\x{2032}](?![\p{L}])|f(?:ee|oo)t(?![\p{L}])|ft(?![\p{L}])\.?|(?:milli|centi)?met(?:er|re)s?(?![\p{L}])|(?-i:mm|cm|m)(?![\p{L}\p{N}]))';
	const LABEL  = '(?:\s*(?:w(?:ide|idth)?|h(?:igh|eight)?|tall|d(?:eep|epth)?|long|length|dia(?:meter)?)(?![\p{L}])\.?)';

	/** One size as a pattern: "24 x 36", "2' 6\" by 80\"", "10 in. W x 20 in. H", "36x48x2"; else one measure with its unit: "48 inches". */
	private static function pattern(): string {
		$feet = '\d{1,3}\s*[\'\x{2019}\x{2032}]\s*-?\s*' . self::NUMBER . '\s*(?:' . self::UNIT . ')?';
		$side = '(?:' . $feet . '|' . self::NUMBER . '\s*(?:' . self::UNIT . '|in(?=\s*(?:$|[,.;:)\]\-\x{00D7}]|(?:w|h|x|by|wide|high|tall|deep|long)(?![\p{L}]))))?)' . self::LABEL . '?';
		$many = $side . '(?:\s*(?:x|\x{00D7}|by(?=\s*\d))\s*' . $side . '){1,2}';
		$one  = '(?:' . $feet . '|' . self::NUMBER . '\s*-?\s*(?:' . self::UNIT . '|in(?=\s+(?:wide|high|tall|deep|long|dia)(?![\p{L}]))))' . self::LABEL . '?';
		return '/(?<![\p{L}\p{N}.,\/$\x{20AC}\x{00A3}#])(?:' . $many . '|' . $one . ')(?![\p{N}])/iu';
	}

	/** @var array<string,array> what the names of one set of settings come to */
	private static $kept = array();

	/** The names a size belongs to, as patterns, the longest first. */
	private static function names(): array {
		$own = function_exists( 'get_option' ) ? self::clean_names( get_option( self::NAMES_OPT, array() ) ) : array();
		$key = md5( (string) wp_json_encode( $own ) ) . ':' . ZEST_Catalog::version();
		if ( isset( self::$kept[ $key ] ) ) {
			return self::$kept[ $key ];
		}
		$all = $own;
		foreach ( ZEST_Catalog::kinds() as $id ) {
			$item = ZEST_Catalog::get( (string) $id );
			foreach ( $item ? array_merge( array( $item['display_name'] ?? '' ), (array) ( $item['aliases'] ?? array() ) ) : array() as $n ) {
				$n = is_array( $n ) ? ( $n['value'] ?? '' ) : $n;
				$n = is_scalar( $n ) ? trim( (string) $n ) : '';
				// a size with a word of its own: a bare "4x22" that people say for an item is a size like any other
				if ( 1 === preg_match( self::pattern(), $n ) && 1 === preg_match( '/\p{L}{2,}/u', (string) preg_replace( self::pattern(), ' ', $n ) ) ) {
					$all[] = $n;
				}
			}
		}
		$all = array_values( array_unique( $all ) );
		usort( $all, static function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
		$out = array();
		foreach ( $all as $n ) {
			preg_match_all( '/\d+(?:[.,]\d+)?|\p{L}+|[^\s\p{L}\d]/u', $n, $m );
			$bits = array_map( static function ( $t ) {
				if ( 1 === preg_match( '/^[x\x{00D7}]$/iu', $t ) ) {
					return '[x\x{00D7}]';
				}
				return 1 === preg_match( '/^["\x{201C}\x{201D}\x{2033}]$/u', $t ) ? '["\x{201C}\x{201D}\x{2033}]' : preg_quote( $t, '/' );
			}, $m[0] );
			$out[] = '/(?<![\p{L}\p{N}.,])' . implode( '[\s\-]*', $bits ) . '(?![\p{L}\p{N}])/iu';
		}
		self::$kept = array( $key => $out );
		return $out;
	}

	/** Tests, and a catalog that was changed in this request. */
	public static function flush(): void {
		self::$kept = array();
	}

	/** The text with the names a size belongs to put away, and what was put away. */
	private static function put_away( string $text ): array {
		$away = array();
		foreach ( self::names() as $p ) {
			$text = (string) preg_replace_callback( $p, static function ( $m ) use ( &$away ) {
				$away[] = $m[0];
				return "\u{E000}" . strtr( (string) ( count( $away ) - 1 ), '0123456789', 'abcdefghij' ) . "\u{E001}";
			}, $text );
		}
		return array( $text, $away );
	}

	private static function bring_back( string $text, array $away ): string {
		return $away ? (string) preg_replace_callback( '/\x{E000}([a-j]+)\x{E001}/u', static function ( $m ) use ( $away ) {
			return $away[ (int) strtr( $m[1], 'abcdefghij', '0123456789' ) ] ?? '';
		}, $text ) : $text;
	}

	/** The sizes a text names, as it writes them, each once; a size that is part of a name is none. */
	public static function in_words( string $text ): array {
		if ( 1 !== preg_match( '/[\d\x{00BC}-\x{00BE}\x{2150}-\x{215E}]/u', $text ) ) {
			return array();
		}
		list( $text ) = self::put_away( $text );
		preg_match_all( self::pattern(), $text, $m );
		return array_values( array_unique( array_map( static function ( $s ) { return trim( (string) preg_replace( '/\s+/u', ' ', $s ) ); }, $m[0] ?? array() ) ) );
	}

	/** The text without its sizes, and without the punctuation they leave behind. A text without one comes back as it is. */
	public static function without( string $text ): string {
		if ( ! self::in_words( $text ) ) {
			return $text;
		}
		list( $t, $away ) = self::put_away( $text );
		$t = (string) preg_replace( self::pattern(), "\u{E002}", $t );
		$t = (string) preg_replace( '/\b(?:size|sizes|dimensions?|measur(?:es|ing|ements?)|at|approx\.?|about)\s*[:=]?\s*(?=\x{E002})/iu', '', $t );
		$t = (string) preg_replace( '/(?<=\x{E002})\s*(?:in size|each|of)\b/iu', '', $t );
		$t = str_replace( "\u{E002}", '', $t );
		$t = (string) preg_replace( array( '/\(\s*[,;x\x{00D7}\-]*\s*\)|\[\s*[,;x\x{00D7}\-]*\s*\]/u', '/([(\[])\s*[,;\-]\s*/u', '/\s*[,;\-]\s*([)\]])/u', '/\s*([,;])(?:\s*[,;])+/u', '/([,;])\s*(?=[.)])/u', '/\s+([,;.)])/u', '/ [\-\x{2013}\x{2014}](?: [\-\x{2013}\x{2014}])+ /u', '/[ \t]{2,}/' ), array( '', '$1', '$1', '$1', '', '$1', ' - ', ' ' ), $t );
		$t = (string) preg_replace( array( '/^[\s,;:\-\x{2013}\x{2014}]+/u', '/[\s,;:\-\x{2013}\x{2014}]+$/u' ), '', $t );
		return trim( self::bring_back( $t, $away ) );
	}

	/** A line's size as { short, long, w, h } in inches, or null when it has none that can be read. */
	public static function wh( array $li ): ?array {
		if ( ! class_exists( 'ZDZ_Price_Book' ) || ! method_exists( 'ZDZ_Price_Book', 'parse_wh' ) ) {
			return null;
		}
		foreach ( array( $li['dimensions'] ?? '', self::first_in( (string) ( $li['description'] ?? '' ) . ' ' . (string) ( $li['sub_description'] ?? '' ) ) ) as $t ) {
			list( $w, $h ) = ZDZ_Price_Book::parse_wh( is_scalar( $t ) ? (string) $t : '' );
			if ( null !== $w && null !== $h ) {
				return array( 'w' => (float) $w, 'h' => (float) $h );
			}
		}
		return null;
	}

	private static function first_in( string $text ): string {
		return implode( ', ', self::in_words( $text ) );
	}

	/* ------------------------------------------------------------------ an estimate's lines */

	/** Is this a line that measures nothing: the location, money off, a tax? Its words are left as they are. */
	private static function speaks( array $li ): bool {
		$d = (string) ( $li['description'] ?? '' );
		return ! empty( $li['is_discount'] ) || (float) ( $li['unit_price'] ?? 0 ) < 0 || ZEST_Added_Measurements::is_metadata_line( $li )
			|| 1 === preg_match( '/\b(?:discount|credit|price\s*adjust|reduction|coupon)\b/i', $d );
	}

	/** One line of text, from what the Ai or a stored line has for a size (a text, or [ w, h ]). */
	private static function field( $v ): string {
		if ( is_array( $v ) ) {
			$v = implode( ' x ', array_map( 'strval', array_filter( $v, 'is_scalar' ) ) );
		}
		return is_scalar( $v ) ? mb_substr( ZEST_Added_Measurements::one_line( (string) $v ), 0, self::MOST ) : '';
	}

	/**
	 * Each line's size in its own field, and out of its words: a size only the words had is moved, so nobody loses one. $words
	 * false: the words are left as they are (they are still to be priced by). Nothing changes while sizes stay on the paper.
	 */
	public static function settle( array $items, bool $words = true ): array {
		if ( ! self::team_only() ) {
			return $items;
		}
		foreach ( $items as $k => $li ) {
			if ( ! is_array( $li ) || self::speaks( $li ) ) {
				continue;
			}
			$size  = self::field( $li['dimensions'] ?? '' );
			$plain = self::plain( $size );
			foreach ( array( 'description', 'sub_description', 'notes' ) as $f ) {
				$t = is_scalar( $li[ $f ] ?? null ) ? (string) $li[ $f ] : '';
				foreach ( self::in_words( $t ) as $s ) {
					if ( '' === $plain || false === strpos( $plain, self::plain( $s ) ) ) {
						$size  = self::field( '' === $size ? $s : $size . ', ' . $s );
						$plain = self::plain( $size );
					}
				}
				$w = $words ? self::without( $t ) : $t;
				if ( $w !== $t && ( '' !== $w || 'description' !== $f ) ) {   // a line is never left without a name
					$items[ $k ][ $f ] = $w;
				}
			}
			if ( '' !== $size ) {
				$items[ $k ]['dimensions'] = $size;
			}
		}
		return $items;
	}

	/** A size as it is compared: "24 in. X 36" and "24x36" say the same. */
	private static function plain( string $s ): string {
		return (string) preg_replace( '/inch(?:es)?|in\.?|["\x{201C}\x{201D}\x{2033}\s]/iu', '', strtr( mb_strtolower( $s ), array( "\u{00D7}" => 'x', 'by' => 'x' ) ) );
	}

	/** The words a second line of the same name gets behind it. */
	private static function set_words( int $n ): string {
		/* translators: %d: 1, 2, 3 ... : which of several lines with the same name this is, on the customer's estimate */
		return '(' . sprintf( __( 'Set %d', 'zorderz' ), $n ) . ')';
	}

	/**
	 * A line's text without the "(Set 2)" that this app put behind it, however often: at its end, or before the note that is
	 * printed after it. Where the note was all there was in front of it, no dash is left standing.
	 */
	public static function without_set( string $text ): string {
		$p = '(?:[^\S\n]*' . str_replace( '87654321', '\d{1,3}', preg_quote( self::set_words( 87654321 ), '/' ) ) . ')+';
		$t = (string) preg_replace( '/' . $p . '(?=\s*$| - )/u', '', $text );
		return $t === $text ? $text : rtrim( (string) preg_replace( '/^\s*- /u', '', $t ) );
	}

	/** The same for comparing two versions of a line; the text as it is while this app numbers nothing. */
	public static function without_sets( string $text ): string {
		return self::team_only() ? self::without_set( $text ) : $text;
	}

	/** What several of these lines are called: name => true. A line of the billing system's has its name in `name`. */
	private static function shared( array ...$all ): array {
		$out = array();
		foreach ( $all as $lines ) {
			$n = array();
			foreach ( $lines as $l ) {
				$k = is_array( $l ) ? ( $l['name'] ?? ( $l['description'] ?? '' ) ) : '';
				$k = is_scalar( $k ) ? mb_strtolower( trim( (string) $k ) ) : '';
				$n[ $k ] = ( $n[ $k ] ?? 0 ) + 1;
			}
			$out += array_filter( $n, static function ( $c ) { return $c > 1; } );
		}
		unset( $out[''] );
		return $out;
	}

	/**
	 * The lines as the billing system has them, as they were before this app told lines of one name apart. $mine: the same
	 * estimate's lines as this app has them. "(Set 2)" on a line whose name no other one has, in either, is somebody's own.
	 */
	public static function read_back( array $items, array $mine = array() ): array {
		$many = self::team_only() ? self::shared( $items, $mine ) : array();
		foreach ( $many ? $items : array() as $k => $li ) {
			$name = is_array( $li ) ? ( $li['name'] ?? ( $li['description'] ?? '' ) ) : '';
			$f    = is_array( $li ) && isset( $li['name'] ) ? 'description' : 'sub_description';
			if ( is_scalar( $name ) && isset( $many[ mb_strtolower( trim( (string) $name ) ) ] ) && is_string( $li[ $f ] ?? null ) ) {
				$items[ $k ][ $f ] = self::without_set( $li[ $f ] );
			}
		}
		return $items;
	}

	/**
	 * The lines as the customer gets them. Sizes that are the team's are gone, and lines of the same name are numbered; else
	 * nothing changes.
	 */
	public static function paper( array $items ): array {
		if ( ! self::team_only() ) {
			return $items;
		}
		$items = self::settle( $items );
		$same  = array();
		foreach ( $items as $k => $li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			unset( $items[ $k ]['dimensions'], $items[ $k ]['measurements'] );
			if ( self::speaks( $li ) ) {   // settle() leaves the words of a location or a discount; the customer reads them as well
				foreach ( array( 'sub_description', 'notes' ) as $f ) {
					if ( is_string( $li[ $f ] ?? null ) ) {
						$items[ $k ][ $f ] = self::without( $li[ $f ] );
					}
				}
				continue;
			}
			$name = mb_strtolower( trim( (string) ( $li['description'] ?? '' ) ) );
			if ( '' !== $name && ! ZEST_Price_Book_Lines::has_option( (string) ( $li['sub_description'] ?? '' ) ) ) {
				$same[ $name ][] = $k;
			}
		}
		foreach ( $same as $keys ) {
			foreach ( count( $keys ) > 1 ? $keys : array() as $n => $k ) {
				$items[ $k ]['sub_description'] = trim( self::without_set( (string) ( $items[ $k ]['sub_description'] ?? '' ) ) . ' ' . self::set_words( $n + 1 ) );
			}
		}
		return $items;
	}

	/** What the Ai remarks on its own reading: how it priced or converted something, what it was unsure of. Never a customer's to read. */
	const REMARKS = array(
		'OUT_OF_SCOPE\s*:.*',
		'\[[^\]]*(?:auto-?priced|verify|ambiguous)[^\]]*\]',
		'(?:explicitly )?(?:auto-?)?priced? (?:at|from|as)\b[^.;]*(?:\.\d+[^.;]*)?',
		'price (?:from|per) (?:the )?(?:guide|catalog|list)[^.;]*(?:\.\d+[^.;]*)?',
		'custom price (?:specified|given)[^.;]*',
		'dimensions? converted[^.;]*(?:\.\d+[^.;]*)?',
		'listed as [\'"\x{201C}][^\'"\x{201D}]*[\'"\x{201D}]',
		'(?:please )?(?:verify|confirm) (?:with|by|before)\b[^.;]*',
		'(?:low|medium) confidence[^.;]*',
		'(?:conflicting|contradictory)[^.;]*',
	);

	/** The note of a line as the customer may read it. */
	public static function note( array $li ): string {
		$t = is_scalar( $li['notes'] ?? null ) ? ZEST_Added_Measurements::one_line( (string) $li['notes'] ) : '';
		if ( '' === $t ) {
			return '';
		}
		foreach ( self::REMARKS as $r ) {
			$t = (string) preg_replace( '/(?:^|(?<=[\s.;,\-]))' . $r . '\.?/iu', ' ', $t );
		}
		$t = trim( (string) preg_replace( array( '/\s{2,}/u', '/\s+([.,;])/u', '/^[\s.,;:\-\x{2013}\x{2014}]+|[\s,;:\-\x{2013}\x{2014}]+$/u' ), array( ' ', '$1', '' ), $t ) );
		return self::team_only() ? self::without( $t ) : $t;
	}

	/** What stands under a line's name on the customer's paper: its own text, and its note where the business prints notes. */
	public static function customer_text( array $li ): string {
		$sub  = (string) ( $li['sub_description'] ?? '' );
		$note = self::notes_on_paper() && ! self::speaks( $li ) ? self::note( $li ) : '';
		return '' === $note || false !== mb_stripos( $sub, $note ) ? $sub : ( '' === trim( $sub ) ? $note : rtrim( $sub ) . ' - ' . $note );
	}

	/** This app's own lines as its own printed estimate shows them: paper(), each line's text with its note where notes are printed. */
	public static function printed( array $items ): array {
		$notes = self::notes_on_paper();
		$items = self::paper( $items );
		foreach ( $notes ? $items : array() as $k => $li ) {
			if ( is_array( $li ) ) {
				$items[ $k ]['sub_description'] = self::customer_text( $li );
			}
		}
		return $items;
	}

	/** What a line has for the team alone: its size, its side, and its note. */
	const TEAM = array( 'dimensions', 'side', 'notes' );

	/** The team's part of a line as a text: two lines with the same one have the same. */
	public static function of_team( array $li ): string {
		return (string) wp_json_encode( array_filter( array_intersect_key( $li, array_flip( self::TEAM ) ) ) );
	}

	/**
	 * What this app's copy of a line, $old, still says once the line reads as $new: all that $new says nothing of. Not its words
	 * and prices under the billing system's names (a row that was brought in); not a sum that was worked out for another quantity
	 * or price; nor a note that is printed for the customer and was taken out of the words.
	 */
	public static function rest( array $new, array $old ): array {
		$is = static function ( array $l ): array { return array( round( (float) ( $l['quantity'] ?? 1 ), 4 ), round( (float) ( $l['unit_price'] ?? 0 ), 4 ) ); };
		if ( $is( $new ) !== $is( $old ) ) {
			unset( $old['line_total'], $old['total'], $old['amount'] );
		}
		unset( $old['name'], $old['full_description'], $old['qty'], $old['unit_cost'], $old['rate'] );
		$note = self::notes_on_paper() ? self::note( $old ) : '';
		if ( '' !== $note && false === mb_stripos( (string) ( $new['sub_description'] ?? '' ), $note ) ) {
			unset( $old['notes'] );
		}
		return $old;
	}

	/**
	 * The team's part of lines that were written anew, taken over from the same lines as they stood (ZEST_Same_Lines). When it
	 * could be two lines' it is nobody's: a wrong size is worse than none.
	 */
	public static function keep( array $new, array $old, array $fields = self::TEAM ): array {
		$old = array_values( array_filter( $old, 'is_array' ) );
		$at  = array_keys( $new );
		foreach ( ZEST_Same_Lines::pairs( $new, $old, array( __CLASS__, 'of_team' ) ) as $i => $k ) {
			$from = array_intersect_key( self::rest( $new[ $at[ $i ] ], $old[ $k ] ), array_flip( $fields ) );
			foreach ( array_filter( $from ) as $f => $v ) {
				if ( empty( $new[ $at[ $i ] ][ $f ] ) ) {
					$new[ $at[ $i ] ][ $f ] = $v;
				}
			}
		}
		return $new;
	}

	/* ------------------------------------------------------------------ what the person and the Ai are told */

	/** One sentence for each line whose size is outside what its item is made in (ZEST_Catalog::size_bounds()). */
	public static function outside( array $items ): array {
		$out = array();
		foreach ( $items as $li ) {
			$wh = is_array( $li ) && ! self::speaks( $li ) ? self::wh( $li ) : null;
			$id = $wh ? ( ZEST_Catalog::classify( (string) ( $li['description'] ?? '' ) ) ?? ZEST_Catalog::classify( trim( (string) ( $li['description'] ?? '' ) . ' ' . (string) ( $li['sub_description'] ?? '' ) ) ) ) : null;
			$b  = null !== $id ? ZEST_Catalog::size_bounds( $id ) : null;
			if ( ! $b || self::fits( $b, $wh['w'], $wh['h'] ) ) {
				continue;
			}
			$item = ZEST_Catalog::get( $id );
			$made = array();
			foreach ( array( 'w' => __( 'wide', 'zorderz' ), 'h' => __( 'high', 'zorderz' ) ) as $side => $word ) {
				$lo = $b[ 'min_' . $side ];
				$hi = $b[ 'max_' . $side ];
				if ( null !== $lo || null !== $hi ) {
					/* translators: 1: smallest, 2: largest, both inches, 3: wide or high */
					$made[] = null !== $lo && null !== $hi ? sprintf( __( '%1$s" to %2$s" %3$s', 'zorderz' ), self::in( $lo ), self::in( $hi ), $word )
						/* translators: 1: inches, 2: wide or high */
						: ( null !== $hi ? sprintf( __( 'up to %1$s" %2$s', 'zorderz' ), self::in( $hi ), $word ) : sprintf( __( 'from %1$s" %2$s', 'zorderz' ), self::in( $lo ), $word ) );
				}
			}
			/* translators: 1: a line, 2: width, 3: height, both inches, 4: an item, 5: the sizes it is made in */
			$say   = sprintf( __( '%1$s: %2$s" x %3$s" is outside the sizes %4$s is made in (%5$s).', 'zorderz' ), (string) $li['description'], self::in( $wh['w'] ), self::in( $wh['h'] ), (string) ( $item['display_name'] ?? $id ), implode( ', ', $made ) );
			$out[] = $say . ( self::fits( $b, $wh['h'], $wh['w'] ) ? ' ' . __( 'Turned round it fits: check which is the width.', 'zorderz' ) : '' );
		}
		return array_values( array_unique( $out ) );
	}

	private static function fits( array $b, float $w, float $h ): bool {
		return ( null === $b['min_w'] || $w >= $b['min_w'] - 1e-6 ) && ( null === $b['max_w'] || $w <= $b['max_w'] + 1e-6 )
			&& ( null === $b['min_h'] || $h >= $b['min_h'] - 1e-6 ) && ( null === $b['max_h'] || $h <= $b['max_h'] + 1e-6 );
	}

	private static function in( float $v ): string {
		return ZEST_Added_Measurements::inches( $v );
	}

	/** The Ai's instruction when sizes are the team's; '' otherwise. $change: for a change to an estimate, whose photographed sizes go there too. */
	public static function prompt( bool $change = false ): string {
		if ( ! self::team_only() ) {
			return '';
		}
		$names = self::clean_names( function_exists( 'get_option' ) ? get_option( self::NAMES_OPT, array() ) : array() );
		return "## Sizes (team only)\nWrite the size of one piece in that line's \"dimensions\", as it was given, width first: \"24 x 36\". Keep fractions and units. NEVER write a size in description, sub_description, or notes: those reach the customer, whatever the input asks for. Two sizes of one product are two lines."
			. ( $change ? "\nA line that has \"dimensions\" keeps them unless the instruction gives another size." : '' )
			. ( $names ? "\nThese are names, not sizes, and stay in the words: " . implode( '; ', array_slice( $names, 0, 40 ) ) . '.' : '' );
	}

	/** The Ai's instruction when a line's note is printed for the customer; '' otherwise. */
	public static function notes_prompt(): string {
		return self::notes_on_paper() ? "## Notes on a line\nA line's \"notes\" are printed under that line on the customer's paper: only what the input says about that one line and the customer should read (\"match existing color\"). Never how you read, priced, or converted something, and no question of your own: put that in the line's \"flag\"." : '';
	}
}
