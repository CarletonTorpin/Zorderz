<?php
/**
 * ZML_Photo_Size: the size of a product in a photo, whoever says it: a person on the labels page, a list, the pack, or the
 * reader, that measured it.
 *
 * KEPT as width x height with its unit, "10x20in", "30.5x60cm", "300x600mm", or by its one measure, "18in round"; never as
 * it was typed. The unit stays with it, so a size means the same after the business changes the way it measures.
 *
 * READ from what people write: 10 x 20, 10" × 20", 15 by 30 1/2, 9-5/8 x 40, 12w x 36h, 30,5 x 60 cm, 0.3 x 0.6 m, 15 round,
 * Ø 60 cm. A number without a unit is in the look's (photo_look.size_unit, else the Business Profile's: inches, or
 * centimeters), and a size in another one is turned into it. The words for "round" are photo_look.round_words beside Core's.
 * What can be read in two ways is not read. tests/fixtures/photo-sizes.json is the table that holds this class and the
 * reader's own pack (hub/zorderz_hub/photo_look.py) to the same rules.
 *
 * MEASURED in the photo: the reader says it in its version tag, "+s10x20", the last part of it, in the look's unit where it
 * names none. Every other part of a tag is left alone, and a tag without this one, an older reader's, says no size.
 *
 * OFFERED: a kind's own sizes (photo_look.kinds, `sizes`), the usual one first. Another may always be typed.
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZML_Photo_Size {

	/** The units, in millimeters. */
	const MM = array( 'in' => 25.4, 'cm' => 10.0, 'mm' => 1.0 );

	/** What they are called when somebody types one, and meters. */
	const NAMES = array(
		'in' => array( 'in', 'inch', 'inches', '"' ),
		'cm' => array( 'cm', 'cms', 'centimeter', 'centimeters', 'centimetre', 'centimetres' ),
		'mm' => array( 'mm', 'mms', 'millimeter', 'millimeters', 'millimetre', 'millimetres' ),
		'm'  => array( 'm', 'meter', 'meters', 'metre', 'metres' ),
	);

	const LONGEST_MM = 15240.0;          // 50 feet, where the pack says no size_range
	const TYPED_MAX  = 60;

	const NUMBER = '([0-9]{1,5}(?:\.[0-9]{1,3})?)';
	const ROUND  = array( 'round', 'diameter', 'dia', 'across', 'ø', '⌀' );

	/* ── The business's way of measuring ──────────────────────────────────────────────────────────── */

	/** The unit of a number that has none: in, cm or mm. */
	public static function unit( array $look ): string {
		$u = $look['size_unit'] ?? '';
		return isset( self::MM[ $u ] ) ? $u : ( ZDZ_Business_Profile::metric() ? 'cm' : 'in' );
	}

	/** The units in full, inside a sentence. */
	private static function in_full(): array {
		return array( 'in' => __( 'inches', 'zorderz' ), 'cm' => __( 'centimeters', 'zorderz' ), 'mm' => __( 'millimeters', 'zorderz' ) );
	}

	/** The look's unit in full, inside a sentence. */
	public static function unit_words( array $look ): string {
		return self::in_full()[ self::unit( $look ) ];
	}

	/** Do the business's kinds have sizes? */
	public static function on( array $look ): bool {
		return array() !== self::offered( $look );
	}

	/** Every kind's sizes, each once, to pick from. */
	public static function offered( array $look ): array {
		$all = array();
		foreach ( $look['kinds'] ?? array() as $k ) {
			$all = array_merge( $all, $k['sizes'] ?? array() );
		}
		return array_values( array_unique( $all ) );
	}

	/** The size a kind usually has; '' when none is offered, or its sizes differ too much to say one (usual_size: no). */
	public static function usual( string $kind, array $look ): string {
		$k = array_column( $look['kinds'], null, 'key' )[ $kind ] ?? array();
		return false === ( $k['usual_size'] ?? true ) ? '' : (string) ( $k['sizes'][0] ?? '' );
	}

	/* ── Reading one ──────────────────────────────────────────────────────────────────────────────── */

	/**
	 * A size as it is kept; '' for none, null when it does not read as one.
	 *
	 * @param string $had A size that was kept before: it reads also when the business has narrowed its size_range since.
	 */
	public static function read( $v, array $look, string $had = '' ): ?string {
		if ( ! is_string( $v ) || strlen( $v ) > self::TYPED_MAX || ! mb_check_encoding( $v, 'UTF-8' ) ) {
			return null;
		}
		$t = self::plain( $v );
		if ( '' === $t ) {
			return '';
		}
		$two = preg_split( '/ ?(?:x|by) ?/', $t );
		$out = self::across( $t, $look );
		if ( null === $out && 2 === count( $two ) ) {
			$a = self::side( $two[0] );
			$b = self::side( $two[1] );
			if ( null === $a || null === $b || ( '' !== $a[2] && $a[2] === $b[2] ) ) {
				return null;
			}
			$a[1] = '' !== $a[1] ? $a[1] : $b[1];   // a unit that is said once is that of both
			$b[1] = '' !== $b[1] ? $b[1] : $a[1];
			$out  = self::kept( 'h' === $a[2] || 'w' === $b[2] ? array( $b, $a ) : array( $a, $b ), false, $look );
		}
		if ( null !== $out && ! self::allowed( $out, $look ) && ( '' === $had || $out !== self::read( $had, array( 'size_range' => array() ) + $look ) ) ) {
			return null;
		}
		return $out;
	}

	/** The one measure of a round thing, as it is kept; null when the text says none. */
	private static function across( string $t, array $look ): ?string {
		$words = self::round_words( $look );
		usort( $words, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		$w = '(' . implode( '|', array_map( static function ( $x ) { return preg_quote( $x, '/' ); }, $words ) ) . ')';
		if ( ! preg_match( '/\A(.+?) ?' . $w . '\.?\z/u', $t, $m ) ) {
			if ( ! preg_match( '/\A' . $w . ' ?(.+)\z/u', $t, $m ) ) {
				return null;
			}
			$m = array( $t, $m[2], $m[1] );
		}
		$side = self::side( $m[1] );
		if ( in_array( $m[2], array( 'diameter', 'dia' ), true ) && preg_match( '/\A(.+) in\z/', $m[1], $in ) ) {
			$named = self::side( $in[1] );   // "60 cm in diameter"; "60 in diameter" is inches only where inches are what is meant without a unit
			$side  = '' !== ( $named[1] ?? '' ) ? $named : ( 'in' === self::unit( $look ) ? $side : null );
		}
		return null === $side || '' !== $side[2] ? null : self::kept( array( $side ), true, $look );
	}

	/** One side: { how long, its unit (a key of NAMES) or '', 'w' or 'h' where it says which, or '' }; null when it is none. */
	private static function side( string $t ): ?array {
		$units = array();
		foreach ( self::NAMES as $u => $names ) {
			$units += array_fill_keys( $names, $u );
		}
		foreach ( self::in_full() as $u => $name ) {
			$units += array( mb_strtolower( $name, 'UTF-8' ) => $u );
		}
		$names = array_map( static function ( $x ) { return preg_quote( (string) $x, '/' ); }, array_keys( $units ) );
		$part  = '([0-9]{1,2})\/([0-9]{1,2})';
		if ( ! preg_match( '/\A(?:' . self::NUMBER . '(?:[ -]+' . $part . ')?|' . $part . ') ?(' . implode( '|', $names ) . ')?\.? ?(?:(w|wide|width)|(h|high|height|tall))?\.?\z/u', $t, $m ) ) {
			return null;
		}
		$m += array_fill( 0, 9, '' );
		$up   = (int) ( '' !== $m[2] ? $m[2] : $m[4] );
		$down = (int) ( '' !== $m[3] ? $m[3] : $m[5] );
		if ( '' !== $m[2] . $m[4] && ( $up < 1 || $up >= $down || false !== strpos( $m[1], '.' ) ) ) {
			return null;   // no part of a whole, or one beside a decimal
		}
		return array( (float) $m[1] + ( $down > 0 ? $up / $down : 0 ), $units[ $m[6] ] ?? '', '' !== $m[7] ? 'w' : ( '' !== $m[8] ? 'h' : '' ) );
	}

	/** One length, a number or with its unit, as it is kept ("2in"); '' when it is none. */
	public static function length( $v, array $look ): string {
		$side = is_int( $v ) || is_float( $v ) ? array( (float) $v, '', '' ) : ( is_string( $v ) ? self::side( self::plain( $v ) ) : null );
		return null !== $side && $side[0] > 0 && '' === $side[2] ? self::number( self::turned( $side[0], $side[1], $look ) ) . self::unit( $look ) : '';
	}

	/**
	 * Lower case, one kind of x, of quotes and of dashes, fractions in figures, and a point for the decimal mark. A comma before
	 * one or two digits is one everywhere; before three, only the business's own mark is: the other stands between thousands.
	 */
	private static function plain( string $v ): string {
		$t = strtr( mb_strtolower( $v, 'UTF-8' ), array(
			'×' => 'x', '✕' => 'x', "''" => '"', '”' => '"', '“' => '"', '″' => '"',
			"\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-',
			'½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅛' => ' 1/8', '⅜' => ' 3/8', '⅝' => ' 5/8', '⅞' => ' 7/8',
		) );
		if ( ',' === substr( ZDZ_Business_Profile::typed_number( '1.5' ), 1, 1 ) ) {
			$t = (string) preg_replace( array( '/(?<=[0-9])\.(?=[0-9]{3}(?![0-9]))/', '/(?<=[0-9]),(?=[0-9]{3}(?![0-9]))/' ), array( '?', '.' ), $t );
		}
		$t = (string) preg_replace( '/(?<=[0-9]),(?=[0-9]{1,2}(?![0-9]))/', '.', $t );
		return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
	}

	/** A length in the look's unit. One already in it is left as it is. */
	private static function turned( float $v, string $unit, array $look ): float {
		$to = self::unit( $look );
		return '' === $unit || $unit === $to ? $v : round( $v * ( 'm' === $unit ? 1000 : self::MM[ $unit ] ) / self::MM[ $to ], array( 'in' => 2, 'cm' => 1, 'mm' => 0 )[ $to ] );
	}

	/** One or two sides as they are kept; null when one is nothing. */
	private static function kept( array $sides, bool $round, array $look ): ?string {
		$out = array();
		foreach ( $sides as $side ) {
			$v = round( self::turned( $side[0], $side[1], $look ), 2 );
			if ( $v <= 0 ) {
				return null;
			}
			$out[] = self::number( $v );
		}
		return implode( 'x', $out ) . self::unit( $look ) . ( $round ? ' round' : '' );
	}

	/** Is every side of a size within what the business's sizes can be? */
	private static function allowed( string $size, array $look ): bool {
		$p     = (array) self::parts( $size );
		$sides = array_map( 'floatval', array_filter( array( $p[0] ?? '', $p[1] ?? '' ), 'strlen' ) );
		$range = ! empty( $look['size_range'] ) ? array_map( 'floatval', $look['size_range'] ) : array( 0.0, self::LONGEST_MM / self::MM[ self::unit( $look ) ] );   // "2in", in the look's unit since ZML_Photo_Look_Pack::clean()
		return $sides && min( $sides ) >= $range[0] && max( $sides ) <= $range[1];
	}

	private static function number( float $v ): string {
		return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}

	/** The words that say one measure goes across a round thing: the business's own first, and Core's. */
	private static function round_words( array $look ): array {
		return array_unique( array_map( static function ( $w ) { return mb_strtolower( (string) $w, 'UTF-8' ); }, array_merge( $look['round_words'] ?? array(), array( __( 'round', 'zorderz' ) ), self::ROUND ) ) );
	}

	/* ── In words ─────────────────────────────────────────────────────────────────────────────────── */

	/** A kept size in parts: [ width or diameter, height or '', unit, is it round ]; null when it is none. */
	private static function parts( string $size ): ?array {
		return preg_match( '/\A' . self::NUMBER . '(?:x' . self::NUMBER . ')?(in|cm|mm)( round)?\z/', $size, $m ) && ( '' === $m[2] ) === isset( $m[4] ) ? array( $m[1], $m[2], $m[3], isset( $m[4] ) ) : null;
	}

	/** The one that is shown. */
	private static function round_word( array $look ): string {
		return (string) ( $look['round_words'][0] ?? __( 'round', 'zorderz' ) );
	}

	/** On screen: "10 x 20 in", "30,5 x 60 cm", "15 in round"; '' for none. */
	public static function words( string $size, array $look ): string {
		$p = self::parts( $size );
		if ( null === $p ) {
			return '';
		}
		/* translators: a unit after a number, as short as it is written: 10 in. */
		$unit = array( 'in' => __( 'in', 'zorderz' ), 'cm' => __( 'cm', 'zorderz' ), 'mm' => __( 'mm', 'zorderz' ) )[ $p[2] ];
		$a    = ZDZ_Business_Profile::typed_number( $p[0] );
		return $p[3] ? "{$a} {$unit} " . self::round_word( $look ) : "{$a} x " . ZDZ_Business_Profile::typed_number( $p[1] ) . " {$unit}";
	}

	/** In a box to type in: as read() takes it, and with its unit only when that is not the look's. */
	public static function typed( string $size, array $look ): string {
		$p = self::parts( $size );
		if ( null === $p ) {
			return '';
		}
		$unit = self::unit( $look ) === $p[2] ? '' : ' ' . $p[2];
		$a    = ZDZ_Business_Profile::typed_number( $p[0] );
		return $p[3] ? "{$a}{$unit} " . self::round_word( $look ) : "{$a} x " . ZDZ_Business_Profile::typed_number( $p[1] ) . $unit;
	}

	/** Its part of a tag: 10x20, 15-5x30, 30-5x60cm, 15-round; '' for none. */
	public static function tag( string $size, array $look ): string {
		$p = self::parts( $size );
		if ( null === $p ) {
			return '';
		}
		$word = strtolower( (string) ( $look['round_words'][0] ?? '' ) );
		return str_replace( '.', '-', $p[0] . ( $p[3] ? '' : 'x' . $p[1] ) ) . ( 'in' === $p[2] ? '' : $p[2] ) . ( $p[3] ? '-' . ( preg_match( '/\A[a-z0-9]{1,20}\z/', $word ) ? $word : 'round' ) : '' );
	}

	/** What a size has to look like, for whoever typed one that does not read. */
	public static function say( array $look ): string {
		$of  = self::offered( $look );
		$box = array_values( preg_grep( '/ round\z/', $of, PREG_GREP_INVERT ) );
		$eg  = $box ? self::typed( $box[0], $look ) : array( 'in' => '10 x 20', 'cm' => '30 x 60', 'mm' => '300 x 600' )[ self::unit( $look ) ];
		/* translators: 1: a unit, in full, 2: a size, e.g. "10 x 20", 3: the size of a round thing, e.g. "15 round". */
		$say = sprintf( __( 'A size is width x height in %1$s, like %2$s, or one measure and a word, like %3$s.', 'zorderz' ), self::unit_words( $look ), $eg, array( 'in' => '18', 'cm' => '60', 'mm' => '600' )[ self::unit( $look ) ] . ' ' . self::round_word( $look ) );
		if ( ! empty( $look['size_range'] ) ) {
			list( $a, $b ) = array_map( static function ( $v ) { return ZDZ_Business_Profile::typed_number( (string) preg_replace( '/[a-z]+\z/', '', $v ) ); }, $look['size_range'] );
			/* translators: 1: the shortest side a size may have, 2: the longest: numbers. */
			$say .= ' ' . sprintf( __( 'No side is under %1$s or over %2$s.', 'zorderz' ), $a, $b );
		}
		return $say;
	}

	/* ── The reader's, and the usual one ──────────────────────────────────────────────────────────── */

	/**
	 * The size the reader measured, from its version tag; '' when it says none. A tag as long as one may be can have been
	 * cut short, and half a size is another size: then there is none.
	 */
	public static function measured( string $ver, array $look ): string {
		if ( strlen( $ver ) >= ZML_See::TAG_LEN || ! preg_match_all( '/\+s(' . self::NUMBER . 'x' . self::NUMBER . ')(in|cm|mm)?(?=\+|\z)/', $ver, $m, PREG_SET_ORDER ) ) {
			return '';
		}
		$last = end( $m );
		return (string) self::read( self::number( (float) $last[2] ) . 'x' . self::number( (float) $last[3] ) . ( $last[4] ?? '' ), $look );
	}

	/** What to say of a draft's size: { size, how }. how: 'photo', measured there; 'usual', the one its kind comes in; ''. */
	public static function of_draft( ?array $form, string $ver, array $look ): array {
		$kind = is_string( $form['main_kind'] ?? null ) ? $form['main_kind'] : '';
		if ( ! in_array( $kind, array_column( $look['kinds'], 'key' ), true ) ) {
			return array( 'size' => '', 'how' => '' );
		}
		$size = self::measured( $ver, $look );
		if ( '' !== $size ) {
			return array( 'size' => $size, 'how' => 'photo' );
		}
		$size = self::usual( $kind, $look );
		return array( 'size' => $size, 'how' => '' !== $size ? 'usual' : '' );
	}
}
