<?php
/**
 * ZEST_Desk_Pdf - the PDF of an estimate or invoice kept on the site, drawn here in plain PHP: no library, no other
 * program, nothing stored.
 *
 *   ZEST_Desk::pdf_sheet()  ──►  ZEST_Desk_Pdf::make( sheet )  ──►  the bytes of a PDF 1.4 file
 *   (the customer's document,     (this file: where each word goes;
 *    every word as it prints)      no store, network, clock or write)
 *
 * The paper: the logo at the left and the company at the right, four columns (who, dates, number, the amount in large
 * type), a heavy rule over the lines, thin rules between them, the totals at the right. US Letter or A4, as the
 * Business Profile says. Helvetica and Helvetica-Bold are the PDF's own two fonts, so nothing is embedded but the logo.
 *
 * The same sheet gives the same bytes: no date of making, no random id (/ID is a hash of what is in the file), numbers
 * written without the server's language, page streams left uncompressed (a server's zlib could differ). Nothing but
 * drawing: no link, script, form, action or attached file, and every string escaped (escape()).
 *
 * Letters: the two fonts print Windows-1252. A short fixed table makes look-alikes plain (plain()); any other letter means
 * no PDF at all ('letters'), never a "?" in a customer's name. The customer's page then says to use the browser's Print.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Desk_Pdf {

	const MAX_PAGES = 20;

	/* The page, in points (72 an inch): width, height. y runs down from the top here and is turned over where it is written. */
	const LETTER = array( 612, 792 );
	const A4     = array( 595, 842 );
	const LEFT   = 40;
	const TOP    = 40;

	/* Colours as the file wants them (0 to 1): ink, label, rule, grey, and the green of an approval. */
	const INK   = '0 0 0';
	const LABEL = '0.310 0.412 0.478';
	const RULE  = '0.800 0.820 0.851';
	const GREY  = '0.294 0.333 0.388';
	const GREEN = '0.082 0.502 0.239';

	/* The logo: at most this many bytes; as it is up to LOGO_AS_IS, else drawn again smaller; at most this many pixels to draw. */
	const LOGO_BYTES  = 2000000;
	const LOGO_AS_IS  = 400000;
	const LOGO_PIXELS = 4000000;

	/**
	 * The two fonts' widths (1/1000 of the size) for every Windows-1252 letter, from Adobe's own metrics (Helvetica.afm,
	 * Helvetica-Bold.afm): "width:code point,code point ...".
	 */
	const HELVETICA      = '191:39 222:105,106,108,8216,8217,8218 260:124,166 278:32,33,44,46,47,58,59,73,91,92,93,102,116,160,183,204,205,206,207,236,237,238,239 333:40,41,45,96,114,161,168,173,175,178,179,180,184,185,710,732,8220,8221,8222,8249,8250 334:123,125 350:8226 355:34 365:186 370:170 389:42 400:176 469:94 500:74,99,107,115,118,120,121,122,231,253,255,353,382 537:182 556:35,36,48,49,50,51,52,53,54,55,56,57,63,76,95,97,98,100,101,103,104,110,111,112,113,117,162,163,164,165,167,171,181,187,224,225,226,227,228,229,232,233,234,235,240,241,242,243,244,245,246,249,250,251,252,254,402,8211,8224,8225,8364 584:43,60,61,62,126,172,177,215,247 611:70,84,90,191,223,248,381 667:38,65,66,69,75,80,83,86,88,89,192,193,194,195,196,197,200,201,202,203,221,222,352,376 722:67,68,72,78,82,85,119,199,208,209,217,218,219,220 737:169,174 778:71,79,81,210,211,212,213,214,216 833:77,109 834:188,189,190 889:37,230 944:87,339 1000:198,338,8212,8230,8240,8482 1015:64';
	const HELVETICA_BOLD = '238:39 278:32,44,46,47,73,92,105,106,108,160,183,204,205,206,207,236,237,238,239,8216,8217,8218 280:124,166 333:33,40,41,45,58,59,91,93,96,102,116,161,168,173,175,178,179,180,184,185,710,732,8249,8250 350:8226 365:186 370:170 389:42,114,123,125 400:176 474:34 500:122,382,8220,8221,8222 556:35,36,48,49,50,51,52,53,54,55,56,57,74,95,97,99,101,107,115,118,120,121,162,163,164,165,167,171,182,187,224,225,226,227,228,229,231,232,233,234,235,253,255,353,402,8211,8224,8225,8364 584:43,60,61,62,94,126,172,177,215,247 611:63,70,76,84,90,98,100,103,104,110,111,112,113,117,181,191,223,240,241,242,243,244,245,246,248,249,250,251,252,254,381 667:69,80,83,86,88,89,200,201,202,203,221,222,352,376 722:38,65,66,67,68,72,75,78,82,85,192,193,194,195,196,197,199,208,209,217,218,219,220 737:169,174 778:71,79,81,119,210,211,212,213,214,216 833:77 834:188,189,190 889:37,109,230 944:87,339 975:64 1000:198,338,8212,8230,8240,8482';

	/** Windows-1252's letters from 0x80 to 0x9F, by code point (the rest are Latin-1's own). */
	const CP1252 = array( 0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87, 0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F );

	/** Look-alikes made plain: the letter on the left prints as the words on the right, which mean the same. */
	const PLAIN = array(
		"\u{2032}" => "'", "\u{2033}" => '"', "\u{2212}" => '-', "\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-', "\u{2015}" => "\u{2014}", "\u{2192}" => '->', "\u{2190}" => '<-',
		"\u{2264}" => '<=', "\u{2265}" => '>=', "\u{2044}" => '/', "\u{2215}" => '/', "\u{02BC}" => "'", "\u{02B9}" => "'", "\u{02BA}" => '"', "\u{201B}" => "'", "\u{201F}" => '"', "\u{FF0C}" => ',',
		"\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2000}" => ' ', "\u{2001}" => ' ', "\u{2002}" => ' ', "\u{2003}" => ' ', "\u{2004}" => ' ', "\u{2005}" => ' ', "\u{2006}" => ' ', "\u{2007}" => ' ', "\u{2008}" => ' ', "\u{2009}" => ' ', "\u{200A}" => ' ', "\u{205F}" => ' ', "\u{3000}" => ' ',
		"\u{25AA}" => "\u{2022}", "\u{25CF}" => "\u{2022}", "\u{25E6}" => "\u{2022}", "\u{2023}" => "\u{2022}", "\u{25A0}" => "\u{2022}", "\u{2219}" => "\u{00B7}", "\u{22C5}" => "\u{00B7}",
		"\u{2028}" => "\n", "\u{2029}" => "\n", "\u{0085}" => "\n",
		// Text pasted from an old Windows program keeps Windows-1252's own bytes as U+0080 to U+009F: the letters they stood for
		// there (U+0085, above, is a line break); the five it never used are nothing.
		"\u{0080}" => "\u{20AC}", "\u{0082}" => "\u{201A}", "\u{0083}" => "\u{0192}", "\u{0084}" => "\u{201E}", "\u{0086}" => "\u{2020}", "\u{0087}" => "\u{2021}", "\u{0088}" => "\u{02C6}", "\u{0089}" => "\u{2030}",
		"\u{008A}" => "\u{0160}", "\u{008B}" => "\u{2039}", "\u{008C}" => "\u{0152}", "\u{008E}" => "\u{017D}", "\u{0091}" => "\u{2018}", "\u{0092}" => "\u{2019}", "\u{0093}" => "\u{201C}", "\u{0094}" => "\u{201D}",
		"\u{0095}" => "\u{2022}", "\u{0096}" => "\u{2013}", "\u{0097}" => "\u{2014}", "\u{0098}" => "\u{02DC}", "\u{0099}" => "\u{2122}", "\u{009A}" => "\u{0161}", "\u{009B}" => "\u{203A}", "\u{009C}" => "\u{0153}",
		"\u{009E}" => "\u{017E}", "\u{009F}" => "\u{0178}", "\u{0081}" => '', "\u{008D}" => '', "\u{008F}" => '', "\u{0090}" => '', "\u{009D}" => '',
		// Money signs the fonts have not: the currency's own letters.
		"\u{20B9}" => 'Rs ', "\u{20A8}" => 'Rs ', "\u{20A9}" => 'KRW ', "\u{20AA}" => 'ILS ', "\u{20B1}" => 'PHP ', "\u{20A6}" => 'NGN ', "\u{20BA}" => 'TRY ', "\u{0E3F}" => 'THB ', "\u{20AB}" => 'VND ', "\u{20B4}" => 'UAH ',
		"\u{20BD}" => 'RUB ', "\u{20B8}" => 'KZT ', "\u{20AD}" => 'LAK ', "\u{20AE}" => 'MNT ', "\u{20B2}" => 'PYG ', "\u{20B5}" => 'GHS ', "\u{20A1}" => 'CRC ', "\u{20BE}" => 'GEL ', "\u{20BC}" => 'AZN ',
	);

	/** Fractions Windows-1252 has not: after a whole number a space first, so 36 and seven eighths never reads 367/8. */
	const FRACTIONS = array( "\u{215B}" => '1/8', "\u{215C}" => '3/8', "\u{215D}" => '5/8', "\u{215E}" => '7/8', "\u{2153}" => '1/3', "\u{2154}" => '2/3' );

	/** A letter typed as its base and a mark: the marks, each with the bases and the composed letters Windows-1252 has. */
	const MARKS = array(
		"\u{0300}" => array( 'AEIOUaeiou', 'ÀÈÌÒÙàèìòù' ),
		"\u{0301}" => array( 'AEIOUYaeiouy', 'ÁÉÍÓÚÝáéíóúý' ),
		"\u{0302}" => array( 'AEIOUaeiou', 'ÂÊÎÔÛâêîôû' ),
		"\u{0303}" => array( 'ANOano', 'ÃÑÕãñõ' ),
		"\u{0308}" => array( 'AEIOUYaeiouy', 'ÄËÏÖÜŸäëïöüÿ' ),
		"\u{030A}" => array( 'Aa', 'Åå' ),
		"\u{0327}" => array( 'Cc', 'Çç' ),
		"\u{030C}" => array( 'SZsz', 'ŠŽšž' ),
	);

	/** @var array<string,array<int,int>> font => byte => width */
	private static $widths = array();

	/** @var array{0:string,1:string}|null the business's money sign, when the fonts have not got it, and the code that prints instead */
	private static $sign = null;

	private $w;
	private $h;
	private $right;
	private $bottom;            // nothing but the foot goes below
	private $pages = array();   // each page's drawing, as text
	private $y     = 0.0;
	private $cols  = array();   // the table's heading, while its rows are drawn (each new page starts with it)
	private $mark  = 0;         // 0 until the table's heading is on this page

	private function __construct( array $size ) {
		list( $this->w, $this->h ) = $size;
		$this->right               = $this->w - self::LEFT;
		$this->bottom              = $this->h - 44;
	}

	/**
	 * The PDF of a sheet, or why there is none.
	 *
	 * @param array $s Strings only, each exactly as it prints (ZEST_Desk::pdf_sheet()): title, noun, number, logo (a PNG or
	 *   JPEG file's path or ''), biz { name, lines[] }, to_label, to[], ship_label, ship[], dates[] and refs[] of [ label,
	 *   value, bold ], big [ label, value ] or null, small, cols[4], lines[] of [ name, description, rate, qty, amount ],
	 *   totals[] of [ label, value, bold ], totals_note, approved, pays_label, pays[] of [ when, how, amount ], balance,
	 *   how_label, how[] of [ label, words ], how_note, notes_label, notes, terms_label, terms. Optional: page ('letter' or
	 *   'a4', else by the business's country) and lang (else the business's language).
	 * @return array{ok:bool, pdf?:string, pages?:int, why?:string, char?:string} why: 'letters' (char: the first letter it
	 *   can't print), 'long' (over MAX_PAGES), 'tall' (the names and addresses at the top run off the first page) or 'error'.
	 */
	public static function make( array $s ): array {
		self::$sign = self::odd_sign();
		try {
			$p = new self( self::paper( $s['page'] ?? '' ) );
			return $p->draw( $s );
		} catch ( ZEST_Desk_Pdf_Stop $e ) {
			return array( 'ok' => false, 'why' => $e->why, 'char' => $e->char );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a PDF could not be drawn (' . get_class( $e ) . ').' );   // never a value
			return array( 'ok' => false, 'why' => 'error', 'char' => '' );
		}
	}

	/** The first letter of these words the PDF can't print, or '' (asked before the ways to pay are kept). */
	public static function cannot_print( string $t ): string {
		self::$sign = self::odd_sign();
		try {
			self::enc( $t );
			return '';
		} catch ( ZEST_Desk_Pdf_Stop $e ) {
			return $e->char;
		}
	}

	/** The paper: what the sheet asks for, else what the business prints on. */
	private static function paper( $ask ): array {
		$ask = is_scalar( $ask ) ? strtolower( trim( (string) $ask ) ) : '';
		if ( 'letter' === $ask || 'a4' === $ask ) {
			return 'a4' === $ask ? self::A4 : self::LETTER;
		}
		return self::on_letter() ? self::LETTER : self::A4;
	}

	/** Does the business print on US Letter (Business Profile: its choice, else its country's paper)? */
	public static function on_letter(): bool {
		return ! class_exists( 'ZDZ_Business_Profile_Paper' ) || 'letter' === ZDZ_Business_Profile_Paper::size();
	}

	/** The business's own money sign when the fonts can't print it, and what prints before a figure instead; else null. */
	private static function odd_sign(): ?array {
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '';
		if ( '' === $sign || 1 === preg_match( '/^[\x20-\x7E]*\z/', $sign ) ) {
			return null;
		}
		self::$sign = null;
		try {
			self::enc( $sign );
			return null;
		} catch ( ZEST_Desk_Pdf_Stop $e ) {
			$code = strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', '' ) ) );
			return array( $sign, 1 === preg_match( '/^[A-Z]{3}\z/', $code ) ? $code . ' ' : '' );
		}
	}

	/* ================================================================ the paper, top to bottom */

	private function draw( array $s ): array {
		$get  = static function ( string $k ) use ( $s ): string {
			return is_scalar( $s[ $k ] ?? null ) ? (string) $s[ $k ] : '';
		};
		$list = static function ( string $k ) use ( $s ): array {
			return is_array( $s[ $k ] ?? null ) ? array_values( $s[ $k ] ) : array();
		};
		$wide = $this->right - self::LEFT;
		$this->page();

		// the logo, and what it is and whose at the right
		$logo = self::picture( $get( 'logo' ) );
		$end  = self::TOP;
		if ( null !== $logo ) {
			$lw = 184.0;
			$lh = min( 130.0, $lw * $logo['h'] / $logo['w'] );
			$lw = $lh * $logo['w'] / $logo['h'];
			$this->put( sprintf( 'q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q', $lw, $lh, self::LEFT, $this->h - self::TOP - $lh ) );
			$end = self::TOP + $lh;
		}
		$y    = self::TOP + 20;
		$biz  = is_array( $s['biz'] ?? null ) ? $s['biz'] : array();
		$noun = self::enc( $get( 'noun' ) );
		$this->right_text( $this->right, $y, 'b', self::fit( $noun, 'b', 22, 300 ), self::INK, $noun );
		$y += 20;
		foreach ( array_merge( array( (string) ( $biz['name'] ?? '' ) ), (array) ( $biz['lines'] ?? array() ) ) as $i => $l ) {
			foreach ( self::wrap( self::enc( (string) $l ), 0 === $i ? 'b' : 'r', 10, 270 ) as $w ) {
				$this->right_text( $this->right, $y, 0 === $i ? 'b' : 'r', 10, 0 === $i ? self::INK : self::GREY, $w );
				$y += 13;
			}
		}
		$this->y = max( $end, $y - 6 ) + 22;

		// four columns: who, when, which, and the amount in large type
		$top = $this->y;
		$to  = $top;
		foreach ( array( array( $get( 'to_label' ), $list( 'to' ) ), array( $get( 'ship_label' ), $list( 'ship' ) ) ) as $n => $who ) {
			if ( ! $who[1] ) {
				continue;
			}
			$to = $this->column( self::LEFT, $to + ( $n && $to > $top ? 7 : 0 ), 166, array( array( $who[0], implode( "\n", array_map( 'strval', $who[1] ) ), false ) ) );
		}
		$da = $this->column( 212, $top, 116, $list( 'dates' ) );
		$re = $this->column( 332, $top, 120, $list( 'refs' ) );
		$bg = $top;
		if ( is_array( $s['big'] ?? null ) ) {
			$say = self::enc( (string) ( $s['big'][0] ?? '' ) );
			$this->right_text( $this->right, $top + 9, 'r', self::fit( $say, 'r', 9.5, $this->right - 454 ), self::LABEL, $say );
			$amt  = self::enc( (string) ( $s['big'][1] ?? '' ) );
			$size = self::fit( $amt, 'r', 24, $this->right - 454, 9 );
			$this->right_text( $this->right, $top + 14 + $size * 0.85, 'r', $size, self::INK, $amt );
			$bg = $top + 18 + $size;
		}
		$this->y = max( $to, $da, $re, $bg );
		if ( $this->y > $this->bottom ) {
			throw new ZEST_Desk_Pdf_Stop( 'tall' );   // the four columns stand on the first page; what would run off it is no PDF
		}
		if ( '' !== $get( 'small' ) ) {
			$this->y += 8;
			$this->block( $get( 'small' ), 'r', 8.5, 11, self::LABEL, self::LEFT, $wide );
		}

		// the lines
		$this->y   += 16;
		$this->cols = array_map( static function ( $c ) {
			return self::enc( (string) $c );
		}, array_pad( $list( 'cols' ), 4, '' ) );
		$this->room( 60 );
		if ( 0 === $this->mark ) {
			$this->heading();
		}
		foreach ( $list( 'lines' ) as $l ) {
			$this->row( array_map( 'strval', array_pad( array_values( (array) $l ), 5, '' ) ) );
		}
		$this->cols = array();

		// the totals, kept together
		$tot  = $list( 'totals' );
		$note = '' !== $get( 'totals_note' ) ? self::wrap( self::enc( $get( 'totals_note' ) ), 'b', 10.5, 270 ) : array();
		$this->y += 9;
		$this->room( 17 * count( $tot ) + 14 * count( $note ) + 10 );
		foreach ( $tot as $i => $t ) {
			$t    = array_pad( array_values( (array) $t ), 3, '' );
			$bold = ! empty( $t[2] );
			if ( $bold && $i > 0 ) {
				$this->rule( $this->right - 236, $this->y + 2, $this->right, 0.6, self::RULE );
				$this->y += 5;
			}
			$font = $bold ? 'b' : 'r';
			$sum  = self::enc( (string) $t[1] );
			$this->right_text( $this->right - 92, $this->y + 11, $font, 10, $bold ? self::INK : self::LABEL, self::enc( (string) $t[0] ) );
			$this->right_text( $this->right, $this->y + 11, $font, self::fit( $sum, $font, 10, 86 ), self::INK, $sum );
			$this->y += 16;
		}
		if ( $note ) {
			$this->y += 4;
			foreach ( $note as $w ) {
				$this->right_text( $this->right, $this->y + 11, 'b', 10.5, self::INK, $w );
				$this->y += 14;
			}
		}

		// an approved estimate says so
		if ( '' !== $get( 'approved' ) ) {
			$this->y += 10;
			$this->room( 18 );
			$this->block( $get( 'approved' ), 'b', 11, 14, self::GREEN, self::LEFT, $wide );
		}

		$this->money( $list( 'pays' ), $get( 'pays_label' ), $get( 'balance' ), $list( 'how' ), $get( 'how_label' ), $get( 'how_note' ) );

		foreach ( array( 'notes', 'terms' ) as $k ) {
			if ( '' === trim( $get( $k ) ) ) {
				continue;
			}
			$this->y += 14;
			$this->room( 30 );
			$this->label( $get( $k . '_label' ) );
			$this->block( $get( $k ), 'r', 10, 13, self::INK, self::LEFT, $wide );
		}

		// the foot of every page
		$m = count( $this->pages );
		foreach ( array_keys( $this->pages ) as $i ) {
			/* translators: 1: a page's number, 2: how many pages there are */
			$w = self::enc( $get( 'number' ) . " \u{00B7} " . sprintf( __( 'Page %1$d of %2$d', 'zorderz' ), $i + 1, $m ) );
			$this->pages[ $i ] .= $this->words( ( $this->w - self::width( $w, 'r', 8.5 ) ) / 2, $this->h - 24, 'r', 8.5, self::LABEL, $w );
		}
		return array( 'ok' => true, 'pdf' => $this->file( $logo, $get( 'title' ), $get( 'lang' ) ), 'pages' => $m );
	}

	/**
	 * An invoice's money: what was paid and what is owed at the left, how to pay it at the right, side by side and never cut
	 * by the foot of a page; with a long list of payments or of ways to pay, one under the other.
	 */
	private function money( array $pays, string $pays_label, string $balance, array $how, string $how_label, string $how_note ): void {
		if ( ! $pays && '' === $balance && ! $how ) {
			return;
		}
		// what was paid: each row's date, how and amount, a long "how" on as many rows as it takes
		$paid = array();
		$tall = $pays ? 20 : 0;
		foreach ( $pays as $p ) {
			$p      = array_pad( array_values( (array) $p ), 3, '' );
			$sum    = self::enc( (string) $p[2] );
			$at     = '' === (string) $p[0] ? 0 : 108;
			$rows   = self::wrap( self::enc( (string) $p[1] ), 'r', 10, 250 - $at - self::width( $sum, 'r', 10 ) - 8 );
			$paid[] = array( self::enc( (string) $p[0] ), $rows, $sum, $at );
			$tall  += 14 * count( $rows );
		}
		$tall += '' === $balance ? 0 : 3 + 15 * count( self::wrap( self::enc( $balance ), 'b', 12, 262 ) );

		$beside = $this->ways( $how, $how_label, $how_note, 324 );
		$half   = $how && count( $pays ) <= 8 && max( $tall, $beside['tall'] ) <= 360;
		$ways   = $half ? $beside : $this->ways( $how, $how_label, $how_note, self::LEFT );

		$this->y += 12;
		$this->room( 12 + ( $half ? max( $tall, $ways['tall'] ) : min( 100, $tall ) ) );
		$this->rule( self::LEFT, $this->y, $this->right, 0.6, self::RULE );
		$this->y += 10;
		$top      = $this->y;

		if ( $paid ) {
			$this->label( $pays_label );
			foreach ( $paid as $p ) {
				$this->room( 14 );
				$this->text( self::LEFT, $this->y + 10, 'r', 10, self::INK, $p[0] );
				$this->right_text( self::LEFT + 250, $this->y + 10, 'r', 10, self::INK, $p[2] );
				foreach ( $p[1] as $i => $w ) {
					if ( $i > 0 ) {
						$this->room( 14 );
					}
					$this->text( self::LEFT + $p[3], $this->y + 10, 'r', 10, self::INK, $w );
					$this->y += 14;
				}
			}
			$this->y += 6;
		}
		if ( '' !== $balance ) {
			$this->room( 18 );
			$this->block( $balance, 'b', 12, 15, self::INK, self::LEFT, $half ? 262 : $this->right - self::LEFT );
			$this->y += 3;
		}
		if ( ! $how ) {
			return;
		}
		$end = $this->y;
		if ( $half ) {
			$this->y = $top;
		} else {
			$this->y += 6;
			$this->room( min( $ways['tall'], 120 ) );
		}
		$this->text( $ways['x'], $this->y + 9, 'r', 9.5, self::LABEL, self::enc( $how_label ) );
		$this->y += 14;
		foreach ( $ways['rows'] as $r ) {
			$n = max( count( $r[0] ), count( $r[1] ) );
			$this->room( min( 13 * $n, 200 ) );   // one way to pay is kept together
			for ( $i = 0; $i < $n; $i++ ) {
				$this->room( 13 );
				$this->text( $ways['x'], $this->y + 10, 'b', 10, self::INK, $r[0][ $i ] ?? '' );
				$this->text( $ways['x'] + $ways['in'], $this->y + 10, 'r', 10, self::INK, $r[1][ $i ] ?? '' );
				$this->y += 13;
			}
			$this->y += 1;
		}
		if ( '' !== $how_note ) {
			$this->y += 4;
			$this->block( $how_note, 'r', 10, 13, self::INK, $ways['x'], $this->right - $ways['x'] );
		}
		$this->y = $half ? max( $end, $this->y ) : $this->y;
	}

	/** The ways to pay laid out from $x: each label beside its words, both on as many rows as they take; and how tall that is. */
	private function ways( array $how, string $label, string $note, float $x ): array {
		$room = $this->right - $x;
		$in   = 0.0;
		foreach ( $how as $h ) {
			$in = max( $in, self::width( self::enc( (string) ( $h[0] ?? '' ) ), 'b', 10 ) );
		}
		$in   = min( $in, $room * 0.4 );
		$rows = array();
		$tall = $how ? 14 : 0;
		foreach ( $how as $h ) {
			$r      = array( self::wrap( self::enc( (string) ( $h[0] ?? '' ) ), 'b', 10, $in + 0.01 ), self::wrap( self::enc( (string) ( $h[1] ?? '' ) ), 'r', 10, $room - $in - 7 ) );
			$rows[] = $r;
			$tall  += 13 * max( count( $r[0] ), count( $r[1] ) ) + 1;
		}
		$tall += '' === $note ? 0 : 4 + 13 * count( self::wrap( self::enc( $note ), 'r', 10, $room ) );
		return array( 'x' => $x, 'in' => $in + 7, 'rows' => $rows, 'tall' => $tall );
	}

	/** One column of the four: each field its label, then its value (a field with no label is drawn alone). Answers where it ends. */
	private function column( float $x, float $y, float $w, array $fields ): float {
		foreach ( array_values( $fields ) as $n => $f ) {
			$f  = array_pad( array_values( (array) $f ), 3, false );
			$y += $n > 0 ? 7 : 0;
			if ( '' !== (string) $f[0] ) {
				foreach ( self::wrap( self::enc( (string) $f[0] ), 'r', 9.5, $w ) as $l ) {
					$this->text( $x, $y + 9, 'r', 9.5, self::LABEL, $l );
					$y += 13;
				}
			}
			foreach ( self::wrap( self::enc( (string) $f[1] ), $f[2] ? 'b' : 'r', 10, $w ) as $l ) {
				$this->text( $x, $y + 9, $f[2] ? 'b' : 'r', 10, self::INK, $l );
				$y += 13;
			}
		}
		return $y;
	}

	/** The table's heading, under its heavy rule. */
	private function heading(): void {
		$this->rule( self::LEFT, $this->y, $this->right, 2.0, self::LABEL );
		$this->text( self::LEFT, $this->y + 16, 'r', 10, self::LABEL, $this->cols[0] );
		foreach ( array( 156, 78, 0 ) as $i => $off ) {
			$this->right_text( $this->right - $off, $this->y + 16, 'r', self::fit( $this->cols[ $i + 1 ], 'r', 10, 72 ), self::LABEL, $this->cols[ $i + 1 ] );
		}
		$this->y   += 22;
		$this->mark = 1;
	}

	/** One line of the document: its name and words at the left, its three figures beside the first row of them. */
	private function row( array $l ): void {
		$w    = $this->right - 156 - 74 - self::LEFT;
		$name = self::wrap( self::enc( $l[0] ), 'b', 10, $w );
		$desc = '' !== trim( $l[1] ) ? self::wrap( self::enc( $l[1] ), 'r', 9, $w ) : array();
		$this->room( 8 + 13 + ( count( $name ) > 1 || $desc ? 12 : 0 ) + 6 );
		$this->y += 7;
		foreach ( array( 156 => $l[2], 78 => $l[3], 0 => $l[4] ) as $off => $v ) {
			$v = self::enc( $v );
			$this->right_text( $this->right - $off, $this->y + 9.5, 'r', self::fit( $v, 'r', 10, 72 ), self::INK, $v );
		}
		foreach ( array( array( $name, 'b', 10, 13, self::INK ), array( $desc, 'r', 9, 11.5, self::GREY ) ) as $part ) {
			foreach ( $part[0] as $t ) {
				$this->room( $part[3] );
				$this->text( self::LEFT, $this->y + 9.5, $part[1], $part[2], $part[4], $t );
				$this->y += $part[3];
			}
		}
		$this->y += 6;
		$this->rule( self::LEFT, $this->y, $this->right, 0.6, self::RULE );
	}

	/** A part's small heading. */
	private function label( string $t ): void {
		$this->text( self::LEFT, $this->y + 9, 'r', 9.5, self::LABEL, self::enc( $t ) );
		$this->y += 14;
	}

	/** Words over as many rows, and pages, as they take. */
	private function block( string $t, string $font, float $size, float $lead, string $colour, float $x, float $w ): void {
		$rows = self::wrap( self::enc( $t ), $font, $size, $w );
		$n    = count( $rows );
		foreach ( $rows as $i => $l ) {
			// never one row alone at the top of the next page: the last two go together
			$this->room( 2 === $n - $i ? 2 * $lead : $lead );
			$this->text( $x, $this->y + $size, $font, $size, $colour, $l );
			$this->y += $lead;
		}
	}

	/* ================================================================ pages and marks */

	private function page(): void {
		if ( count( $this->pages ) >= self::MAX_PAGES ) {
			throw new ZEST_Desk_Pdf_Stop( 'long' );
		}
		$this->pages[] = '';
		$this->y       = self::TOP;
		$this->mark    = 0;
	}

	/** This much room, on this page or a new one (which starts with the table's heading while its lines are drawn). */
	private function room( float $h ): void {
		if ( $this->y + $h <= $this->bottom ) {
			return;
		}
		$this->page();
		if ( $this->cols ) {
			$this->heading();
			$this->y += 4;
		}
	}

	private function put( string $op ): void {
		$this->pages[ count( $this->pages ) - 1 ] .= $op . "\n";
	}

	private function text( float $x, float $y, string $font, float $size, string $colour, string $bytes ): void {
		if ( '' !== $bytes ) {
			$this->pages[ count( $this->pages ) - 1 ] .= $this->words( $x, $y, $font, $size, $colour, $bytes );
		}
	}

	private function right_text( float $x, float $y, string $font, float $size, string $colour, string $bytes ): void {
		$this->text( $x - self::width( $bytes, $font, $size ), $y, $font, $size, $colour, $bytes );
	}

	private function rule( float $x0, float $y, float $x1, float $thick, string $colour ): void {
		$this->put( sprintf( '%s rg %.2F %.2F %.2F %.2F re f', $colour, $x0, $this->h - $y - $thick, $x1 - $x0, $thick ) );
	}

	/** One piece of text, drawn (y: its baseline from the top). The only place a string enters a page: escaped here. */
	private function words( float $x, float $y, string $font, float $size, string $colour, string $bytes ): string {
		return sprintf( 'BT %s rg /%s %.1F Tf %.2F %.2F Td (', $colour, 'b' === $font ? 'F2' : 'F1', $size, $x, $this->h - $y ) . self::escape( $bytes ) . ") Tj ET\n";
	}

	/** A string as the file wants it: no control characters, and \, ( and ) escaped, so nothing typed can end it. */
	private static function escape( string $bytes ): string {
		return strtr( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $bytes ), array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) );
	}

	/* ================================================================ letters */

	/** Look-alikes made plain and invisible joiners taken out, base-and-mark letters composed; UTF-8 in, UTF-8 out. */
	private static function plain( string $t ): string {
		$t = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $t );
		$t = (string) preg_replace( '/[\x{00AD}\x{034F}\x{061C}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}]/u', '', $t );
		foreach ( self::MARKS as $mark => $pair ) {
			if ( false !== strpos( $t, $mark ) ) {
				$to = (array) preg_split( '//u', $pair[1], -1, PREG_SPLIT_NO_EMPTY );
				foreach ( str_split( $pair[0] ) as $i => $base ) {
					$t = str_replace( $base . $mark, $to[ $i ], $t );
				}
			}
		}
		foreach ( self::FRACTIONS as $f => $w ) {
			if ( false !== strpos( $t, $f ) ) {
				$t = (string) preg_replace( '/(?<=\d)' . $f . '/u', ' ' . $w, $t );
				$t = str_replace( $f, $w, $t );
			}
		}
		if ( null !== self::$sign && false !== strpos( $t, self::$sign[0] ) ) {
			$t = (string) preg_replace( '/' . preg_quote( self::$sign[0], '/' ) . '(?=\s?\d)/u', self::$sign[1], $t );
		}
		$t = strtr( $t, self::PLAIN );
		return (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/', '', $t );
	}

	/** Words as the fonts' own bytes (Windows-1252); a letter they have not stops the PDF ('letters'). */
	private static function enc( string $t ): string {
		if ( '' === $t ) {
			return '';
		}
		if ( 1 !== preg_match( '//u', $t ) ) {
			throw new ZEST_Desk_Pdf_Stop( 'letters', "\u{FFFD}" );
		}
		$out = '';
		foreach ( (array) preg_split( '//u', self::plain( $t ), -1, PREG_SPLIT_NO_EMPTY ) as $c ) {
			if ( 1 === strlen( $c ) ) {
				$out .= $c;
				continue;
			}
			$n = self::cp( $c );
			if ( $n >= 0xA0 && $n <= 0xFF ) {
				$out .= chr( $n );
			} elseif ( isset( self::CP1252[ $n ] ) ) {
				$out .= chr( self::CP1252[ $n ] );
			} else {
				throw new ZEST_Desk_Pdf_Stop( 'letters', $c ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by make() and cannot_print(), which answer the letter as data: it is never printed from here
			}
		}
		return $out;
	}

	/** A UTF-8 letter's code point (no mbstring needed). */
	private static function cp( string $c ): int {
		$b = array_values( (array) unpack( 'C*', $c ) );
		if ( 1 === count( $b ) ) {
			return $b[0];
		}
		$n = $b[0] >= 0xF0 ? $b[0] & 0x07 : ( $b[0] >= 0xE0 ? $b[0] & 0x0F : $b[0] & 0x1F );
		for ( $i = 1, $len = count( $b ); $i < $len; $i++ ) {
			$n = ( $n << 6 ) | ( $b[ $i ] & 0x3F );
		}
		return $n;
	}

	/** How wide these bytes print, in points. */
	private static function width( string $bytes, string $font, float $size ): float {
		return self::units( $bytes, $font ) * $size / 1000;
	}

	/** The size, from this one down by half points, at which these bytes fit this room (never under $least). */
	private static function fit( string $bytes, string $font, float $size, float $room, float $least = 6 ): float {
		while ( $size > $least && self::width( $bytes, $font, $size ) > $room ) {
			$size -= 0.5;
		}
		return $size;
	}

	/** The same in the font's own whole units (a thousandth of its size), so that words can be added up exactly. */
	private static function units( string $bytes, string $font ): int {
		if ( ! isset( self::$widths[ $font ] ) ) {
			$map = array();
			foreach ( explode( ' ', 'b' === $font ? self::HELVETICA_BOLD : self::HELVETICA ) as $part ) {
				list( $w, $cps ) = explode( ':', $part );
				foreach ( explode( ',', $cps ) as $cp ) {
					$cp = (int) $cp;
					$map[ $cp < 0x100 ? $cp : self::CP1252[ $cp ] ] = (int) $w;
				}
			}
			self::$widths[ $font ] = $map;
		}
		$n = 0;
		for ( $i = 0, $len = strlen( $bytes ); $i < $len; $i++ ) {
			$n += self::$widths[ $font ][ ord( $bytes[ $i ] ) ] ?? 0;
		}
		return $n;
	}

	/**
	 * Bytes cut into rows that fit: at the line breaks typed, then at spaces (runs of them as one, as the page's pre-line
	 * does), then, for a word wider than the row, inside it. An empty row stays an empty row. Each word is measured once,
	 * however long the text.
	 *
	 * @return string[]
	 */
	private static function wrap( string $bytes, string $font, float $size, float $w ): array {
		$out  = array();
		$gap  = self::units( ' ', $font );
		$fits = static function ( int $u ) use ( $size, $w ): bool {
			return $u * $size / 1000 <= $w;
		};
		foreach ( explode( "\n", $bytes ) as $line ) {
			$cur  = '';
			$used = 0;   // of $cur, in the font's units
			foreach ( (array) preg_split( '/ +/', trim( $line, ' ' ) ) as $word ) {
				$u = self::units( $word, $font );
				if ( '' === $cur ? $fits( $u ) : $fits( $used + $gap + $u ) ) {
					$used = '' === $cur ? $u : $used + $gap + $u;
					$cur  = '' === $cur ? $word : $cur . ' ' . $word;
					continue;
				}
				if ( '' !== $cur ) {
					$out[] = $cur;
				}
				if ( ! $fits( $u ) ) {   // a word wider than the row: cut where the row is full, walking it once however long it is
					$from = 0;
					$u    = 0;
					for ( $i = 0, $len = strlen( $word ); $i < $len; $i++ ) {
						$one = self::units( $word[ $i ], $font );
						if ( $i > $from && ! $fits( $u + $one ) ) {
							$out[] = substr( $word, $from, $i - $from );
							$from  = $i;
							$u     = 0;
						}
						$u += $one;
					}
					$word = substr( $word, $from );
				}
				$cur  = $word;
				$used = $u;
			}
			$out[] = $cur;
		}
		while ( count( $out ) > 1 && '' === end( $out ) ) {
			array_pop( $out );
		}
		return $out;
	}

	/* ================================================================ the logo */

	/**
	 * The logo as the file can hold it, { w, h, data, space, filter }, or null: then the paper has none. An 8-bit RGB PNG with no
	 * transparency and a plain JPEG go in as they are; any other picture (transparent, a palette, interlaced, large) is drawn
	 * again on white, no bigger than the paper prints it, where the server can (GD).
	 */
	private static function picture( string $file ): ?array {
		if ( '' === $file || false !== strpos( $file, '://' ) || ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > self::LOGO_BYTES ) {
			return null;
		}
		$b    = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local picture (a path with a scheme is refused above), never an address
		$easy = self::png( $b ) ?? self::jpeg( $b );
		if ( null !== $easy && strlen( $b ) <= self::LOGO_AS_IS ) {
			return $easy;
		}
		return self::redrawn( $b ) ?? $easy;
	}

	/** An 8-bit RGB PNG with no transparency and no interlace: its compressed bytes as they are (a PDF reads them with the PNG predictor). */
	private static function png( string $b ): ?array {
		if ( 0 !== strpos( $b, "\x89PNG\r\n\x1a\n" ) ) {
			return null;
		}
		$at  = 8;
		$len = strlen( $b );
		$w   = 0;
		$h   = 0;
		$d   = '';
		$end = false;
		while ( $at + 12 <= $len ) {
			$n    = unpack( 'N', substr( $b, $at, 4 ) )[1];
			$type = substr( $b, $at + 4, 4 );
			if ( $n > $len - $at - 12 ) {
				return null;
			}
			$data = substr( $b, $at + 8, $n );
			if ( 'IHDR' === $type ) {
				$ih = 13 === $n ? unpack( 'Nw/Nh/Cdepth/Ctype/Ccomp/Cfilter/Clace', $data ) : array( 'depth' => 0 );
				if ( 8 !== $ih['depth'] || 2 !== $ih['type'] || 0 !== $ih['comp'] || 0 !== $ih['filter'] || 0 !== $ih['lace'] || $ih['w'] < 1 || $ih['h'] < 1 || $ih['w'] > 4000 || $ih['h'] > 4000 ) {
					return null;
				}
				$w = (int) $ih['w'];
				$h = (int) $ih['h'];
			} elseif ( 'tRNS' === $type ) {
				return null;
			} elseif ( 'IDAT' === $type ) {
				$d .= $data;
			} elseif ( 'IEND' === $type ) {
				$end = true;
				break;
			}
			$at += 12 + $n;
		}
		if ( ! $end || 0 === $w || '' === $d || $w * $h > self::LOGO_PIXELS ) {
			return null;
		}
		$whole = $h * ( 1 + 3 * $w );
		$raw   = function_exists( 'gzuncompress' ) ? @gzuncompress( $d, $whole + 1 ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged picture is answered with "no logo", not a warning in a customer's download
		if ( null !== $raw && ( false === $raw || strlen( $raw ) !== $whole ) ) {
			return null;   // the picture's data is not whole
		}
		return array( 'w' => $w, 'h' => $h, 'data' => $d, 'space' => '/DeviceRGB', 'filter' => sprintf( '/Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns %d >>', $w ) );
	}

	/** A baseline or progressive 8-bit JPEG in grey or in three colours: its bytes as they are. */
	private static function jpeg( string $b ): ?array {
		$len = strlen( $b );
		if ( 0 !== strpos( $b, "\xFF\xD8\xFF" ) || false === strrpos( $b, "\xFF\xD9" ) ) {
			return null;
		}
		for ( $at = 2; $at + 9 < $len; ) {
			if ( "\xFF" !== $b[ $at ] ) {
				return null;
			}
			$m = ord( $b[ $at + 1 ] );
			if ( 0xFF === $m ) {
				$at++;   // a fill byte
				continue;
			}
			if ( 0x01 === $m || ( $m >= 0xD0 && $m <= 0xD8 ) ) {
				$at += 2;
				continue;
			}
			if ( 0xDA === $m || 0xD9 === $m ) {
				return null;
			}
			if ( $m >= 0xC0 && $m <= 0xCF && 0xC4 !== $m && 0xC8 !== $m && 0xCC !== $m ) {
				$f = unpack( 'Cdepth/nh/nw/Cparts', substr( $b, $at + 4, 6 ) );
				if ( $m > 0xC2 || 8 !== $f['depth'] || ! in_array( $f['parts'], array( 1, 3 ), true ) || $f['w'] < 1 || $f['h'] < 1 || $f['w'] > 4000 || $f['h'] > 4000 ) {
					return null;
				}
				return array( 'w' => (int) $f['w'], 'h' => (int) $f['h'], 'data' => $b, 'space' => 1 === $f['parts'] ? '/DeviceGray' : '/DeviceRGB', 'filter' => '/Filter /DCTDecode' );
			}
			$at += 2 + max( 2, unpack( 'n', substr( $b, $at + 2, 2 ) )[1] );
		}
		return null;
	}

	/** Any picture GD reads, on white, at most 900 by 640: as a plain PNG. */
	private static function redrawn( string $b ): ?array {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'getimagesizefromstring' ) || ! function_exists( 'imagepng' ) ) {
			return null;
		}
		$size = @getimagesizefromstring( $b ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that is no picture is answered with "no logo", not a warning in a customer's download
		if ( ! is_array( $size ) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::LOGO_PIXELS ) {
			return null;
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$from = @imagecreatefromstring( $b ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged picture is answered with "no logo", not a warning in a customer's download
		if ( false === $from ) {
			return null;
		}
		$w  = (int) $size[0];
		$h  = (int) $size[1];
		$to = imagecreatetruecolor( $w, $h );
		imagefilledrectangle( $to, 0, 0, $w, $h, (int) imagecolorallocate( $to, 255, 255, 255 ) );
		imagecopy( $to, $from, 0, 0, 0, 0, $w, $h );   // at its own size first: only this copy leaves out a picture's one clear colour
		$by = min( 900 / $w, 640 / $h );
		if ( $by < 1 ) {
			$sw    = max( 1, (int) round( $w * $by ) );
			$sh    = max( 1, (int) round( $h * $by ) );
			$small = imagecreatetruecolor( $sw, $sh );
			imagecopyresampled( $small, $to, 0, 0, 0, 0, $sw, $sh, $w, $h );
			$to = $small;
		}
		ob_start();
		imagepng( $to, null, 9 );
		return self::png( (string) ob_get_clean() );
	}

	/* ================================================================ the file */

	/** Words for the file's own record (its title): plain letters as they are, anything else as UTF-16. */
	private static function info( string $t ): string {
		$t = trim( str_replace( "\n", ' ', self::plain( $t ) ) );
		if ( 1 === preg_match( '/^[\x20-\x7E]*\z/', $t ) ) {
			return '(' . self::escape( $t ) . ')';
		}
		$hex = 'FEFF';
		foreach ( (array) preg_split( '//u', $t, -1, PREG_SPLIT_NO_EMPTY ) as $c ) {
			$n    = self::cp( $c );
			$hex .= $n > 0xFFFF ? sprintf( '%04X%04X', 0xD800 | ( ( $n - 0x10000 ) >> 10 ), 0xDC00 | ( ( $n - 0x10000 ) & 0x3FF ) ) : sprintf( '%04X', $n );
		}
		return '<' . $hex . '>';
	}

	private function file( ?array $logo, string $title, string $lang ): string {
		$lang = '' !== $lang ? $lang : ( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::js_locale() : 'en-US' );
		$lang = 1 === preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $lang ) ? $lang : 'en-US';
		$enc  = '/Encoding /WinAnsiEncoding';
		$obj  = array(
			1 => '<< /Type /Catalog /Pages 2 0 R /Lang (' . $lang . ') /ViewerPreferences << /DisplayDocTitle true >> >>',
			2 => '',
			3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica ' . $enc . ' >>',
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold ' . $enc . ' >>',
			5 => '<< /Title ' . self::info( $title ) . ' >>',
		);
		$pic  = '';
		if ( null !== $logo ) {
			$obj[6] = sprintf( '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 %s /Length %d >>', $logo['w'], $logo['h'], $logo['space'], $logo['filter'], strlen( $logo['data'] ) )
				. "\nstream\n" . $logo['data'] . "\nendstream";
			$pic = ' /XObject << /Im1 6 0 R >>';
		}
		$kids = array();
		$n    = count( $obj );
		foreach ( $this->pages as $draw ) {
			$obj[ ++$n ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $this->w . ' ' . $this->h . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>' . $pic . ' >> /Contents ' . ( $n + 1 ) . ' 0 R >>';
			$kids[]      = $n . ' 0 R';
			$obj[ ++$n ] = '<< /Length ' . strlen( $draw ) . " >>\nstream\n" . $draw . "\nendstream";
		}
		$obj[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $kids ) . ' >>';
		$out    = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$xref   = "0000000000 65535 f \n";
		for ( $i = 1; $i <= $n; $i++ ) {
			$xref .= str_pad( (string) strlen( $out ), 10, '0', STR_PAD_LEFT ) . " 00000 n \n";
			$out  .= $i . " 0 obj\n" . $obj[ $i ] . "\nendobj\n";
		}
		$id = md5( $out );
		return $out . "xref\n0 " . ( $n + 1 ) . "\n" . $xref . 'trailer << /Size ' . ( $n + 1 ) . ' /Root 1 0 R /Info 5 0 R /ID [<' . $id . '> <' . $id . ">] >>\nstartxref\n" . strlen( $out ) . "\n%%EOF\n";
	}
}

/** Why a PDF was not made: 'letters' (and the letter), 'long' or 'tall'. */
class ZEST_Desk_Pdf_Stop extends \Exception {

	/** @var string */
	public $why;

	/** @var string */
	public $char;

	public function __construct( string $why, string $char = '' ) {
		parent::__construct( $why );
		$this->why  = $why;
		$this->char = $char;
	}
}
