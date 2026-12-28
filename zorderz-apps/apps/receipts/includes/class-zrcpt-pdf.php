<?php
/**
 * ZRCPT_PDF: a small PDF writer with no dependencies, for a receipt as a file (ZRCPT_Receipt_File says what is on it).
 *
 * PDF 1.4 with the two Helvetica faces every reader has (none is embedded), filled boxes, lines of text, wrapped
 * paragraphs, links, and photos as the JPEG bytes they already are. The same input always gives the same file.
 *
 * Positions are measured from the top of the page downwards, in points (72 to the inch). The paper is A4 or US Letter
 * (letter() says which the business prints on).
 *
 * THE LETTERS IT CAN PRINT are those of Western European languages. A Latin letter with another accent is written
 * without it; for any other script unprintable() names the first letter, and the caller says that there is no file
 * rather than handing out one with holes in it.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_PDF {

	const LETTER = array( 612.0, 792.0 );
	const A4     = array( 595.28, 841.89 );
	const MARGIN = 54.0;
	const FOOT   = 24.0; // room kept above the bottom margin for the page number

	private $w;
	private $h;
	private $title;
	private $footer;
	private $pages = array();
	private $buf   = '';
	private $imgs  = array();
	private $links = array();
	private $named = 0;
	private $y     = self::MARGIN;

	/** @param string $footer stands at the foot of every page, beside "Page 1 of 3" */
	public function __construct( bool $letter = true, string $title = '', string $footer = '' ) {
		list( $this->w, $this->h ) = $letter ? self::LETTER : self::A4;
		$this->title  = $title;
		$this->footer = $footer;
	}

	/** Does the business print on US Letter? The Business Profile's paper size, else what its country prints on. */
	public static function letter(): bool {
		if ( class_exists( 'ZDZ_Business_Profile_Paper' ) && method_exists( 'ZDZ_Business_Profile_Paper', 'size' ) ) {
			return 'a4' !== ZDZ_Business_Profile_Paper::size();
		}
		return ! class_exists( 'ZEST_Desk_Pdf' ) || ! method_exists( 'ZEST_Desk_Pdf', 'on_letter' ) || ZEST_Desk_Pdf::on_letter();
	}

	public function page_width(): float {
		return $this->w;
	}

	public function width(): float {
		return $this->w - 2 * self::MARGIN;
	}

	public function y(): float {
		return $this->y;
	}

	public function move_to( float $y ): void {
		$this->y = $y;
	}

	public function space( float $dy ): void {
		$this->y += $dy;
	}

	/** Room left on this page. */
	public function room(): float {
		return $this->h - self::MARGIN - self::FOOT - $this->y;
	}

	/** The room an empty page has. */
	public function page_room(): float {
		return $this->h - 2 * self::MARGIN - self::FOOT;
	}

	public function add_page(): void {
		$this->end_page();
		$this->y = self::MARGIN;
	}

	/** A new page when less than $need is left on this one. */
	public function ensure( float $need ): void {
		if ( $this->room() < $need && $this->y > self::MARGIN ) {
			$this->add_page();
		}
	}

	/* ================================================================== drawing */

	/** A filled box; $top is its upper edge. */
	public function box( float $x, float $top, float $w, float $h, array $rgb ): void {
		$this->buf .= self::rgb( $rgb ) . sprintf( " rg %.2F %.2F %.2F %.2F re f\n", $x, $this->h - $top - $h, $w, $h );
	}

	/** A thin line across the page, with room above and below it. */
	public function rule( float $pad = 9.0 ): void {
		$this->space( $pad );
		$this->ensure( 2.0 );
		$this->box( self::MARGIN, $this->y, $this->width(), 0.8, array( 221, 224, 228 ) );
		$this->space( $pad );
	}

	/**
	 * One line of text, not wrapped. $o: size, bold, rgb, x, lead (the height of the line), align ('left', 'center' or
	 * 'right'), link (a web address the line opens).
	 */
	public function line( string $text, array $o = array() ): void {
		$size = (float) ( $o['size'] ?? 11.0 );
		$bold = ! empty( $o['bold'] );
		$lead = (float) ( $o['lead'] ?? $size * 1.4 );
		$x    = (float) ( $o['x'] ?? self::MARGIN );
		$this->ensure( $lead );
		$long = self::text_width( $text, $size, $bold );
		if ( 'center' === ( $o['align'] ?? '' ) ) {
			$x = ( $this->w - $long ) / 2;
		} elseif ( 'right' === ( $o['align'] ?? '' ) ) {
			$x = $this->w - self::MARGIN - $long;
		}
		$this->buf .= sprintf( 'BT /F%d %.2F Tf ', $bold ? 2 : 1, $size ) . self::rgb( $o['rgb'] ?? array( 29, 35, 39 ) )
			. sprintf( ' rg %.2F %.2F Td (', $x, $this->h - $this->y - $size * 0.95 ) . self::literal( $text ) . ") Tj ET\n";
		if ( ! empty( $o['link'] ) ) {
			$this->links[] = array( 'box' => array( $x, $this->h - $this->y - $lead, $x + $long, $this->h - $this->y ), 'to' => (string) $o['link'] );
		}
		$this->y += $lead;
	}

	/** A paragraph, wrapped to $o['width'] (the page's width without it). */
	public function text( string $text, array $o = array() ): void {
		foreach ( self::wrap( $text, (float) ( $o['size'] ?? 11.0 ), ! empty( $o['bold'] ), (float) ( $o['width'] ?? $this->width() ) ) as $line ) {
			$this->line( $line, $o );
		}
	}

	/** A photo as wide as the page allows and at most $tall high, in the middle, with a line under it; never cut in two. */
	public function photo( array $img, float $tall, string $caption = '' ): void {
		if ( '' === (string) ( $img['data'] ?? '' ) || $img['w'] < 1 || $img['h'] < 1 ) {
			return;
		}
		$under = '' !== $caption ? 18.0 : 6.0;
		$scale = min( $this->width() / $img['w'], min( $tall, $this->page_room() - $under ) / $img['h'], 1.5 ); // a small photo is not blown up
		$w     = $img['w'] * $scale;
		$h     = $img['h'] * $scale;
		$this->ensure( $h + $under );
		$name         = 'Im' . ( ++$this->named );
		$this->buf   .= sprintf( "q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $w, $h, ( $this->w - $w ) / 2, $this->h - $this->y - $h, $name );
		$this->imgs[] = array( 'name' => $name ) + $img;
		$this->space( $h + 4 );
		if ( '' !== $caption ) {
			$this->line( $caption, array( 'size' => 9.5, 'rgb' => array( 80, 87, 94 ), 'align' => 'center', 'lead' => 14.0 ) );
		} else {
			$this->space( 2 );
		}
	}

	/* ================================================================== the file */

	public function output(): string {
		$this->end_page();
		$pages = $this->pages ? $this->pages : array( array( 'buf' => '', 'imgs' => array(), 'links' => array() ) );
		$obj   = array(
			3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
		);
		$next = 5;
		$kids = array();
		foreach ( $pages as $i => $p ) {
			$images = '';
			foreach ( $p['imgs'] as $im ) {
				$obj[ $next ] = '<< /Type /XObject /Subtype /Image /Width ' . (int) $im['w'] . ' /Height ' . (int) $im['h'] . ' /ColorSpace /' . ( 1 === (int) ( $im['channels'] ?? 3 ) ? 'DeviceGray' : 'DeviceRGB' )
					. ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $im['data'] ) . " >>\nstream\n" . $im['data'] . "\nendstream";
				$images      .= '/' . $im['name'] . ' ' . $next++ . ' 0 R ';
			}
			$notes = '';
			foreach ( $p['links'] as $l ) {
				$obj[ $next ] = '<< /Type /Annot /Subtype /Link /Border [0 0 0] /Rect [' . vsprintf( '%.2F %.2F %.2F %.2F', $l['box'] ) . '] /A << /S /URI /URI (' . self::escape( $l['to'] ) . ') >> >>';
				$notes       .= $next++ . ' 0 R ';
			}
			$body         = $p['buf'] . $this->foot( $i + 1, count( $pages ) );
			$obj[ $next ] = '<< /Length ' . strlen( $body ) . " >>\nstream\n" . $body . "\nendstream";
			$content      = $next++;
			$obj[ $next ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $this->w . ' ' . $this->h . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>'
				. ( '' !== $images ? ' /XObject << ' . $images . '>>' : '' ) . ' >> /Contents ' . $content . ' 0 R' . ( '' !== $notes ? ' /Annots [' . $notes . ']' : '' ) . ' >>';
			$kids[]       = $next++ . ' 0 R';
		}
		$obj[1]    = '<< /Type /Catalog /Pages 2 0 R >>';
		$obj[2]    = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $kids ) . ' >>';
		$info      = $next++;
		$obj[ $info ] = '<< /Title (' . self::literal( $this->title ) . ') /Producer (Zorderz) >>';
		$out       = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$at        = array();
		for ( $i = 1; $i < $next; $i++ ) {
			$at[] = strlen( $out );
			$out .= $i . " 0 obj\n" . $obj[ $i ] . "\nendobj\n";
		}
		$xref = strlen( $out );
		$out .= "xref\n0 " . $next . "\n0000000000 65535 f \n";
		foreach ( $at as $a ) {
			$out .= sprintf( "%010d 00000 n \n", $a );
		}
		return $out . "trailer\n<< /Size " . $next . ' /Root 1 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}

	private function end_page(): void {
		if ( '' !== $this->buf || $this->imgs ) {
			$this->pages[] = array( 'buf' => $this->buf, 'imgs' => $this->imgs, 'links' => $this->links );
		}
		$this->buf   = '';
		$this->imgs  = array();
		$this->links = array();
	}

	private function foot( int $page, int $of ): string {
		/* translators: 1: this page's number, 2: how many pages there are */
		$n    = sprintf( __( 'Page %1$d of %2$d', 'zorderz' ), $page, $of );
		$put  = function ( string $t, float $x ): string {
			return 'BT /F1 9.00 Tf 0.314 0.341 0.369 rg ' . sprintf( '%.2F %.2F Td (', $x, self::MARGIN - 18 ) . self::literal( $t ) . ") Tj ET\n";
		};
		$name = self::wrap( $this->footer, 9.0, false, $this->width() - 90 )[0] ?? '';
		return ( '' !== $name ? $put( $name, self::MARGIN ) : '' ) . $put( $n, $this->w - self::MARGIN - self::text_width( $n, 9.0, false ) );
	}

	/* ================================================================== letters */

	/** The first letter, figure, or sign of a sum or of money in $text that this file cannot print, or ''. Other signs (a small picture) are left out of the file. */
	public static function unprintable( string $text ): string {
		foreach ( self::letters( $text ) as $c ) {
			if ( '' === self::win( $c ) && preg_match( '/[\p{L}\p{N}\p{Sm}\p{Sc}]/u', $c ) ) {
				return $c;
			}
		}
		return '';
	}

	/** How wide $text is at $size. */
	public static function text_width( string $text, float $size, bool $bold = false ): float {
		static $of = array();
		$sum = 0;
		foreach ( self::letters( $text ) as $c ) {
			$k = ( $bold ? 'b' : 'r' ) . $c;
			if ( ! isset( $of[ $k ] ) ) {
				$w = self::win( $c );
				if ( strlen( $w ) > 1 ) { // one character written as two
					$of[ $k ] = (int) round( 1000 * self::text_width( $w, 1.0, $bold ) );
					$sum     += $of[ $k ];
					continue;
				}
				$n  = '' === $w ? 0 : ord( $w );
				$n  = $n > 126 ? ord( ( self::plain( $c ) . "\x00" )[0] ) : $n; // an accent makes no letter wider
				$t  = $bold ? self::BOLD : self::REGULAR;
				$of[ $k ] = '' === $w ? 0 : ( $n >= 32 && $n <= 126 ? $t[ $n - 32 ] : ( "\x95" === $w ? 350 : 556 ) );
			}
			$sum += $of[ $k ];
		}
		return $sum * $size / 1000;
	}

	/** $text in lines no wider than $max, broken between words; a word wider than that is cut. */
	public static function wrap( string $text, float $size, bool $bold, float $max ): array {
		$out = array();
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", trim( $text ) ) ) as $part ) {
			$line = '';
			foreach ( (array) preg_split( '/[ \t]+/', trim( $part ) ) as $word ) {
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( self::text_width( $try, $size, $bold ) <= $max ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$out[] = $line;
				}
				$line = '';
				foreach ( self::letters( $word ) as $c ) {
					if ( '' !== $line && self::text_width( $line . $c, $size, $bold ) > $max ) {
						$out[] = $line;
						$line  = '';
					}
					$line .= $c;
				}
			}
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	private static function rgb( array $c ): string {
		return sprintf( '%.3F %.3F %.3F', $c[0] / 255, $c[1] / 255, $c[2] / 255 );
	}

	/** @return string[] the characters of a text; broken bytes are left out */
	private static function letters( string $s ): array {
		$s = (string) preg_replace( '/[\x{200B}-\x{200F}\x{2060}\x{FE00}-\x{FE0F}\x{FEFF}]/u', '', function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : $s );
		return '' === $s ? array() : (array) preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
	}

	/** One character in the file's own encoding (Windows-1252), a letter of another accent without it; '' for one it does not have. */
	private static function win( string $c ): string {
		static $of = array();
		if ( strlen( $c ) < 2 ) {
			return "\t" === $c || "\n" === $c ? ' ' : ( ord( $c . "\x00" ) < 32 || 127 === ord( $c ) ? '' : $c );
		}
		if ( ! isset( $of[ $c ] ) ) {
			$same = array( "\u{00A0}" => ' ', "\u{2009}" => ' ', "\u{202F}" => ' ', "\u{2010}" => '-', "\u{2011}" => '-', "\u{2212}" => '-', "\u{2032}" => "'", "\u{2033}" => '"', "\u{2264}" => '<=', "\u{2265}" => '>=', "\u{2192}" => '>' );
			$w    = $same[ $c ] ?? '';
			if ( '' === $w && function_exists( 'iconv' ) ) {
				$w = (string) @iconv( 'UTF-8', 'Windows-1252', $c ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a character it does not have is what is being asked
			}
			$bare     = '' === $w ? self::plain( $c ) : '';
			$of[ $c ] = '' !== $w ? $w : ( preg_match( '/\A[\x20-\x7E]{1,2}\z/', $bare ) ? $bare : '' );
		}
		return $of[ $c ];
	}

	/** A Latin letter without its accent, else ''. */
	private static function plain( string $c ): string {
		$bare = function_exists( 'remove_accents' ) ? (string) remove_accents( $c ) : '';
		return $bare !== $c ? $bare : '';
	}

	private static function literal( string $s ): string {
		return self::escape( implode( '', array_map( array( __CLASS__, 'win' ), self::letters( $s ) ) ) );
	}

	private static function escape( string $s ): string {
		return strtr( $s, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ' ) );
	}

	/** How wide the characters 32 to 126 of Helvetica and Helvetica-Bold are, in thousandths of the size. */
	const REGULAR = array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 );
	const BOLD    = array( 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584 );
}
