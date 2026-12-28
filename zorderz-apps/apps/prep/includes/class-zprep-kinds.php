<?php
/**
 * Zorderz Prep: the kinds of piece this shop cuts, and what each is cut from.
 *
 * All of it is the business's own (Prep settings, or an Identity Pack: catalog.yml prep.kinds and prep.spare_sheet,
 * rules.yml prep.first_roll). None of it is set to begin with; a piece is then cut as it is noted, and the table decides the
 * roll.
 *
 *   a kind          the words that name it on an invoice, an estimate or a measurement note. A line of text is one kind:
 *                   the first in the list whose words are on it. A kind may be an Item Engine item (its key is the id)
 *   its blank       the standard size it is cut to when no size was given. With `extra` it is ALWAYS cut from the blank:
 *                   the blank itself, or the measured size made that much wider and longer where that is larger, to be
 *                   trimmed to size afterwards
 *   needs_size      never added at its standard size by code: it has to be measured
 *   the spare sheet one sheet that goes with a job when something is billed that nobody gave a size for
 *   the first roll  the roll width tried first in a colour; the others are for a piece that roll cannot take
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Kinds {

	const OPT       = 'zprep_kinds';       // list of { key, label, words[], blank { w, h } | null, extra | null, needs_size }
	const SHEET_OPT = 'zprep_spare_sheet'; // { w, h, label }
	const ROLL_OPT  = 'zprep_first_roll';  // colour, or * for every colour => width in inches

	/** A piece whose kind the business has not named. It is not ONE kind of piece: two of them may be two products. */
	const OTHER = 'other';

	/** The row kind of the spare sheet. */
	const SHEET = 'spare_sheet';

	const MAX_KINDS = 60;
	const MAX_WORDS = 40;
	const MAX_IN    = 240; // a side longer than this is a typing slip

	/** Keys that mean something else in Prep. */
	const RESERVED = array( self::OTHER, self::SHEET, 'custom' );

	/* ------------------------------------------------------------------ the list, cleaned */

	/** A size { w, h } in inches from { w, h }, a pair, or "12x24"; null when it is not one. */
	public static function clean_size( $raw ): ?array {
		if ( is_string( $raw ) && preg_match( '/^\s*(\d+(?:\.\d+)?)\s*"?\s*[xX×]\s*(\d+(?:\.\d+)?)\s*"?\s*$/u', $raw, $m ) ) {
			$raw = array( 'w' => $m[1], 'h' => $m[2] );
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$w = $raw['w'] ?? ( $raw[0] ?? null );
		$h = $raw['h'] ?? ( $raw[1] ?? null );
		if ( ! is_numeric( $w ) || ! is_numeric( $h ) || (float) $w <= 0 || (float) $h <= 0 || (float) $w > self::MAX_IN || (float) $h > self::MAX_IN ) {
			return null;
		}
		return array( 'w' => round( (float) $w, 2 ), 'h' => round( (float) $h, 2 ) );
	}

	private static function one_line( $raw, int $max ): string {
		$v = is_scalar( $raw ) ? trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', strip_tags( (string) $raw ) ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	/**
	 * The kinds as data, in the order given. Accepts a list of { key, ... } or a map key => { ... }. A kind with no key,
	 * a reserved key or a key used before is left out. PURE apart from sanitize_key.
	 *
	 * @return array<string,array{key:string,label:string,words:string[],blank:?array,extra:?float,needs_size:bool}>
	 */
	public static function clean_kinds( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$key = substr( sanitize_key( (string) ( $v['key'] ?? ( is_string( $k ) ? $k : '' ) ) ), 0, 60 );
			if ( '' === $key || in_array( $key, self::RESERVED, true ) || isset( $out[ $key ] ) ) {
				continue;
			}
			$words = array();
			$given = $v['words'] ?? array();
			foreach ( is_array( $given ) ? $given : explode( ',', (string) $given ) as $w ) {
				$w = self::one_line( $w, 60 );
				if ( '' !== $w && count( $words ) < self::MAX_WORDS ) {
					$words[ self::lower( $w ) ] = $w;
				}
			}
			$extra = $v['extra'] ?? null;
			$out[ $key ] = array(
				'key'        => $key,
				'label'      => self::one_line( $v['label'] ?? '', 60 ),
				'words'      => array_values( $words ),
				'blank'      => self::clean_size( $v['blank'] ?? null ),
				'extra'      => ( is_numeric( $extra ) && (float) $extra >= 0 && (float) $extra <= 24 ) ? round( (float) $extra, 2 ) : null,
				'needs_size' => ! empty( $v['needs_size'] ),
			);
			if ( count( $out ) >= self::MAX_KINDS ) {
				break;
			}
		}
		return $out;
	}

	/** The spare sheet as data: { w, h, label }, or null when none is set. */
	public static function clean_spare_sheet( $raw ): ?array {
		$size = self::clean_size( is_array( $raw ) || is_string( $raw ) ? $raw : null );
		if ( ! $size ) {
			return null;
		}
		return array( 'w' => $size['w'], 'h' => $size['h'], 'label' => is_array( $raw ) ? self::one_line( $raw['label'] ?? '', 60 ) : '' );
	}

	/** The first rolls as data: colour (or *) => width. Accepts one number (every colour) or a map. */
	public static function clean_first_roll( $raw ): array {
		if ( is_numeric( $raw ) ) {
			$raw = array( '*' => $raw );
		}
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $color => $width ) {
			$color = strtolower( trim( (string) $color ) );
			if ( preg_match( '/^(\*|[a-z0-9 _\-]{1,32})$/', $color ) && is_numeric( $width ) && (int) $width > 0 && (int) $width <= self::MAX_IN ) {
				$out[ $color ] = (int) $width;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the list, as Prep reads it */

	/** @var array{0:mixed,1:array}|null the stored list and what it cleaned to. */
	private static $kinds = null;
	/** @var array{0:string,1:array<string,string>} what the answers below were worked out from, and the answers. */
	private static $seen = array( '', array() );
	/** @var array<string,string> kind => the pattern that finds its words. */
	private static $found = array();

	/** Forget what this request worked out (the settings changed). */
	public static function flush(): void {
		self::$kinds = null;
		self::$seen  = array( '', array() );
		self::$found = array();
	}

	/** The kinds of piece this shop cuts: key => kind, in the order a line of text is tried against them. */
	public static function all(): array {
		$raw = get_option( self::OPT, array() );
		if ( null === self::$kinds || self::$kinds[0] !== $raw ) {
			self::flush();
			self::$kinds = array( $raw, self::clean_kinds( $raw ) );
		}
		return self::$kinds[1];
	}

	public static function get( string $kind ): ?array {
		return self::all()[ $kind ] ?? null;
	}

	/** The spare sheet, or null: { w, h, label }. */
	public static function spare_sheet(): ?array {
		$s = self::clean_spare_sheet( get_option( self::SHEET_OPT, null ) );
		if ( $s && '' === $s['label'] ) {
			$s['label'] = __( 'Spare sheet (just in case)', 'zorderz' );
		}
		return $s;
	}

	/** The roll width tried first in a colour, or 0: none is set, or the shop does not stock that width in it. */
	public static function first_roll( string $color ): int {
		$map   = self::clean_first_roll( get_option( self::ROLL_OPT, array() ) );
		$color = strtolower( trim( $color ) );
		/**
		 * The roll width tried first in a colour. 0: none, and the table decides.
		 *
		 * @param int    $width
		 * @param string $color
		 */
		$width = (int) apply_filters( 'zprep_first_roll', $map[ $color ] ?? ( $map['*'] ?? 0 ), $color );
		return ( $width > 0 && in_array( $width, ZPREP_Settings::roll_widths_for_color( $color ), true ) ) ? $width : 0;
	}

	/** The words of the "Auto" roll choice: it also says which width is tried first, where the business has set one. */
	public static function auto_roll_label(): string {
		$colors = array_values( array_unique( array_map( 'strval', ZPREP_Settings::roll_colors() ) ) );
		$first  = array();
		foreach ( $colors as $color ) {
			$width = self::first_roll( $color );
			if ( $width > 0 ) {
				$first[ $width ][] = $color;
			}
		}
		if ( ! $first ) {
			return __( 'Auto', 'zorderz' );
		}
		if ( 1 === count( $first ) && count( $colors ) === count( reset( $first ) ) ) {
			/* translators: %d: a roll width in inches. */
			return sprintf( __( 'Auto: %d" first', 'zorderz' ), key( $first ) );
		}
		$each = array();
		foreach ( $first as $width => $of ) {
			/* translators: 1: a roll width in inches, 2: one or more colours. */
			$each[] = sprintf( __( '%1$d" first for %2$s', 'zorderz' ), $width, implode( ', ', $of ) );
		}
		/* translators: %s: which roll width is tried first in which colours. */
		return sprintf( __( 'Auto (%s)', 'zorderz' ), implode( '; ', $each ) );
	}

	/* ------------------------------------------------------------------ what a line of text is */

	private static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** A hyphen or a space that only looks like one (pasted from a word processor) is the plain one. */
	private static function plain( string $text ): string {
		$p = preg_replace( array( '/[\x{2010}-\x{2015}\x{2212}]/u', '/[\x{00A0}\x{2007}\x{202F}]/u' ), array( '-', ' ' ), $text );
		return is_string( $p ) ? $p : $text; // not UTF-8: as it came
	}

	/** Does the text hold a size in brackets: [24" x 36"]? */
	public static function has_size( string $text ): bool {
		return 1 === preg_match( '/\[\s*\d+(?:\.\d+)?\s*"?\s*[xX×]\s*\d+/u', $text );
	}

	/** Is this one of a document's own lines (work, a charge, a link, an address), never a piece? */
	public static function is_document_line( string $text ): bool {
		$l  = strtolower( $text );
		$is = (bool) preg_match( '#\binstallation\b|\binstall\b|\b(?:appt\.?|appointment)\s*summary\b|\btax\b|\bfees?\b|\bdiscount\b|\bdeposit\b|\bsurcharge\b|\breceipt\b|\blink\b|https?://|\blocation\b#', $l );
		/**
		 * Is this line of an invoice, an estimate or a measurement note something other than a piece? For words of the
		 * business's own language; what Core recognises above stays recognised.
		 *
		 * @param bool   $is
		 * @param string $text
		 */
		return $is || (bool) apply_filters( 'zprep_document_line', $is, $text );
	}

	/** The words for a piece of any kind, as in "Total of 12 pieces": Core's, the catalog's unit names, and the business's own. */
	public static function piece_words(): array {
		$words = array( 'piece', 'pieces', 'unit', 'units', 'panel', 'panels' );
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			$sub = ZPREP_Settings::queue_subtype();
			foreach ( ZDZ_Item_Engine::all( '' !== $sub ? array( 'subtype' => $sub ) : array() ) as $item ) {
				$words[] = (string) ( $item['unit_noun_singular'] ?? '' );
				$words[] = (string) ( $item['unit_noun_plural'] ?? '' );
			}
		}
		$words = (array) apply_filters( 'zprep_total_words', $words );
		$words = array_map( static function ( $w ) { return is_string( $w ) ? self::lower( trim( $w ) ) : ''; }, $words );
		return array_values( array_unique( array_filter( $words, 'strlen' ) ) );
	}

	/** How many pieces a "Total of N pieces" line says, or 0 when the text has none. */
	public static function total_of( string $text ): int {
		if ( false === stripos( $text, 'total of' ) ) {
			return 0;
		}
		$words = implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, self::piece_words() ) );
		return preg_match( '/\btotal of\s+(\d{1,4})\s+(?:[\p{L}\-]+\s+){0,2}(?:' . $words . ')(?![\p{L}\p{N}])/iu', self::plain( $text ), $m ) ? (int) $m[1] : 0;
	}

	/** Are this kind's words on the line? A hyphen, a space or nothing between two words is the same, and so is a plural s. */
	private static function names( array $kind, string $text ): bool {
		$key = $kind['key'];
		if ( ! isset( self::$found[ $key ] ) ) {
			$words = $kind['words'] ? $kind['words'] : array( '' !== $kind['label'] ? $kind['label'] : str_replace( array( '-', '_' ), ' ', $key ) );
			$alts  = array();
			foreach ( $words as $w ) {
				$parts = array_filter( (array) preg_split( '/[\s\-]+/u', self::plain( $w ) ), 'strlen' );
				if ( $parts ) {
					$alts[] = implode( '[\s\-]*', array_map( static function ( $p ) { return preg_quote( $p, '/' ); }, $parts ) );
				}
			}
			self::$found[ $key ] = $alts ? '/(?<![\p{L}\p{N}])(?:' . implode( '|', $alts ) . ')(?:s|es)?(?![\p{L}\p{N}])/iu' : '';
		}
		return '' !== self::$found[ $key ] && 1 === preg_match( self::$found[ $key ], $text );
	}

	/** Does the catalog say, in so many words, that this item comes ready made? */
	private static function is_premade_item( ?array $item ): bool {
		return is_array( $item ) && '' !== (string) ( $item['id'] ?? '' ) && ! ZPREP_Settings::is_cuttable_piece( (string) $item['id'], 'rectangle' );
	}

	/**
	 * Which catalog item the text names, and whether that settles it: 'cut' (a piece this shop cuts), 'not_cut' (a ready-made
	 * unit, or an item of another product line than the queue's), or '' (nothing sure).
	 *
	 * @return array{0:string,1:string} the answer and the item's id.
	 */
	private static function by_item( string $text ): array {
		$any = ZPREP_Settings::item_match( $text );
		if ( ! is_array( $any ) || '' === (string) ( $any['id'] ?? '' ) ) {
			return array( '', '' );
		}
		if ( self::is_premade_item( $any ) ) {
			return array( 'not_cut', (string) $any['id'] );
		}
		$sub = ZPREP_Settings::queue_subtype();
		if ( '' === $sub ) {
			// No product line is bound to the queue: only an item the catalog says is made here is sure to be a piece.
			$made = is_array( $any['attributes'] ?? null ) && ! empty( $any['attributes']['is_fabricated'] );
			return array( $made ? 'cut' : '', (string) $any['id'] );
		}
		$ours = (string) ( $any['subtype'] ?? '' ) === $sub ? $any : ZPREP_Settings::item_match( $text, array( 'subtype' => $sub ) );
		if ( is_array( $ours ) && '' !== (string) ( $ours['id'] ?? '' ) ) {
			return array( self::is_premade_item( $ours ) ? 'not_cut' : 'cut', (string) $ours['id'] );
		}
		return array( 'not_cut', (string) $any['id'] );
	}

	/**
	 * Is this line of text a piece the shop cuts, and of which kind? '' when it is not one. The one rule for every record
	 * a job is held against: a line of an invoice or an estimate, a line of the measurements, a row Prep read.
	 *
	 * Not a piece: a document's own line, a "Total of N pieces" line, a ready-made unit, an item of another product
	 * line. Else the first kind in the list whose words are on it; else the catalog item it names; else, when it
	 * carries a size, OTHER.
	 */
	public static function of_text( string $text ): string {
		$list = self::all();
		$sig  = ZPREP_Settings::queue_subtype() . '|' . ( class_exists( 'ZDZ_Item_Engine' ) ? (string) ZDZ_Item_Engine::version() : '' );
		if ( self::$seen[0] !== $sig ) {
			self::$seen = array( $sig, array() );
		}
		if ( isset( self::$seen[1][ $text ] ) ) {
			return self::$seen[1][ $text ];
		}
		$kind = self::kind_of( self::plain( $text ), $list );
		if ( count( self::$seen[1] ) < 2000 ) {
			self::$seen[1][ $text ] = $kind;
		}
		return $kind;
	}

	private static function kind_of( string $text, array $list ): string {
		if ( '' === trim( $text ) || self::is_document_line( $text ) || self::total_of( $text ) > 0 ) {
			return '';
		}
		return self::kind_named( $text, $list );
	}

	/** Which kind of piece a text speaks of, also where it is a document's own line ("Side panel removed before the installation"); or ''. */
	public static function named_in( string $text ): string {
		return '' !== trim( $text ) ? self::kind_named( self::plain( $text ), self::all() ) : '';
	}

	private static function kind_named( string $text, array $list ): string {
		list( $is, $id ) = self::by_item( $text );
		// A ready-made unit is one whatever other words are on its line. (Another product line gives way to a word of the list.)
		if ( 'not_cut' === $is && self::is_premade_item( ZPREP_Settings::item_get( $id ) ) ) {
			return '';
		}
		foreach ( $list as $key => $kind ) {
			if ( self::names( $kind, $text ) || $key === $id ) {
				return (string) $key;
			}
		}
		if ( '' !== $is ) {
			return 'cut' === $is ? $id : '';
		}
		return self::has_size( $text ) ? self::OTHER : '';
	}

	/** Is this line surely nothing Prep cuts: a ready-made unit, or an item of another product line? (Nothing sure: false.) */
	public static function is_not_cut_here( string $text ): bool {
		$text = self::plain( $text );
		if ( '' === trim( $text ) || '' !== self::of_text( $text ) ) {
			return false;
		}
		return 'not_cut' === self::by_item( $text )[0];
	}

	/** Is there anything to tell a piece by: a list, a product line bound to the queue, or an item made here? */
	public static function known(): bool {
		if ( self::all() ) {
			return true;
		}
		if ( ! class_exists( 'ZDZ_Item_Engine' ) ) {
			return false;
		}
		$sub = ZPREP_Settings::queue_subtype();
		return array() !== ZDZ_Item_Engine::all( '' !== $sub ? array( 'subtype' => $sub ) : array( 'attributes' => array( 'is_fabricated' => true ) ) );
	}

	/* ------------------------------------------------------------------ what a kind is called */

	/** The name the business gave this kind in Prep's list (or the spare sheet's), or ''. */
	public static function own_label( string $kind ): string {
		if ( self::SHEET === $kind ) {
			$s = self::spare_sheet();
			return $s ? $s['label'] : __( 'Spare sheet (just in case)', 'zorderz' );
		}
		$k = self::get( $kind );
		return $k ? $k['label'] : '';
	}

	/** A tally for the office to read: "2 × Side panel, 9 × Table top"; "11 pieces" where the kinds are not known. */
	public static function words( array $tally ): string {
		if ( ! empty( $tally['bundle'] ) || empty( $tally['types'] ) ) {
			$n = (int) ( $tally['total'] ?? 0 );
			/* translators: %d: how many pieces. */
			return sprintf( _n( '%d piece', '%d pieces', $n, 'zorderz' ), $n );
		}
		$parts = array();
		foreach ( (array) $tally['types'] as $kind => $n ) {
			$parts[] = (int) $n . ' × ' . ( self::OTHER === (string) $kind ? __( 'other', 'zorderz' ) : ZPREP_Settings::kind_label( (string) $kind ) );
		}
		return implode( ', ', $parts );
	}

	/* ------------------------------------------------------------------ what it is cut from */

	/** The standard size this kind is cut to when no size was given, or null: { w, h }. */
	public static function blank_for( string $kind ): ?array {
		$k = self::get( $kind );
		return $k ? $k['blank'] : null;
	}

	/** Is this kind always cut from its blank (or its size plus the extra), and trimmed later? */
	public static function from_blank( string $kind ): bool {
		$k = self::get( $kind );
		return null !== $k && null !== $k['extra'] && ( null !== $k['blank'] || $k['extra'] > 0 ) && ZPREP_Settings::is_cuttable_piece( $kind, 'rectangle' );
	}

	/** May code add a piece of this kind at its standard size, when it is billed and nobody gave a size? */
	public static function may_add( string $kind ): bool {
		$k = self::get( $kind );
		return self::OTHER !== $kind && self::SHEET !== $kind && ! ( $k && $k['needs_size'] ) && is_array( ZPREP_Settings::default_dimensions_for( $kind ) );
	}

	/**
	 * The size a piece of this kind is cut at, or null when it is cut as it is noted.
	 *
	 * Every measured size is cut `extra` wider and `extra` longer, and never smaller than the blank. A size nobody measured
	 * ($standard: the shop's standard, filled in for a line with none) is the blank itself, never padded again. The
	 * answer lies the way the blank does, so one blank is one size however the size was written down.
	 *
	 * @return array{w:float,h:float}|null
	 */
	public static function cut_size( string $kind, ?float $w, ?float $h, bool $standard = false ): ?array {
		if ( ! self::from_blank( $kind ) ) {
			return null;
		}
		$k     = self::get( $kind );
		$blank = $k['blank'];
		$known = null !== $w && null !== $h && $w > 0 && $h > 0;
		if ( $standard || ! $known ) {
			return $blank;
		}
		$long  = max( $w, $h ) + $k['extra'];
		$short = min( $w, $h ) + $k['extra'];
		if ( $blank ) {
			$long  = max( $long, max( $blank['w'], $blank['h'] ) );
			$short = max( $short, min( $blank['w'], $blank['h'] ) );
		}
		$tall = $blank ? $blank['h'] > $blank['w'] : $h > $w;
		return $tall ? array( 'w' => (float) $short, 'h' => (float) $long ) : array( 'w' => (float) $long, 'h' => (float) $short );
	}

	/* ------------------------------------------------------------------ the settings box: one kind per line */

	private static function num( float $n ): string {
		return rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' );
	}

	/** The kinds as lines of "key | Label | words, words | 40x20 +5 | needs size". */
	public static function to_text( array $kinds ): string {
		$out = array();
		foreach ( $kinds as $k ) {
			$size  = $k['blank'] ? self::num( $k['blank']['w'] ) . 'x' . self::num( $k['blank']['h'] ) : '';
			$size  = trim( $size . ( null !== $k['extra'] ? ' +' . self::num( $k['extra'] ) : '' ) );
			$parts = array( $k['key'], $k['label'], implode( ', ', $k['words'] ), $size, $k['needs_size'] ? 'needs size' : '' );
			while ( count( $parts ) > 1 && '' === end( $parts ) ) {
				array_pop( $parts );
			}
			$out[] = implode( ' | ', $parts );
		}
		return implode( "\n", $out );
	}

	/** Those lines back as data. A line that does not begin with a key is left out. */
	public static function from_text( string $text ): array {
		$list = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line ) );
			if ( '' === $parts[0] ) {
				continue;
			}
			$tail   = implode( ' ', array_slice( $parts, 3 ) );
			$list[] = array(
				'key'        => $parts[0],
				'label'      => '' !== ( $parts[1] ?? '' ) || sanitize_key( $parts[0] ) === $parts[0] ? ( $parts[1] ?? '' ) : $parts[0],   // "Floor lamp" alone is a name, not a key
				'words'      => $parts[2] ?? '',
				'blank'      => preg_match( '/(\d+(?:\.\d+)?)\s*"?\s*[xX×]\s*(\d+(?:\.\d+)?)/u', $tail, $m ) ? array( 'w' => $m[1], 'h' => $m[2] ) : null,
				'extra'      => preg_match( '/\+\s*(\d+(?:\.\d+)?)/', $tail, $m ) ? $m[1] : null,
				'needs_size' => (bool) preg_match( '/needs\s*(?:a\s*)?size/i', $tail ),
			);
		}
		return self::clean_kinds( $list );
	}
}
