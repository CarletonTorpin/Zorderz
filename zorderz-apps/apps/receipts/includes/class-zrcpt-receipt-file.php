<?php
/**
 * ZRCPT_Receipt_File: a receipt as a PDF file, /receipt/<token>/?download=pdf.
 *
 * WHAT IT SAYS is what the receipt's page says: the page a person approved is read from top to bottom and its words are
 * laid out for paper, so the file never says anything else than the page. Then come the photos in full size, the
 * invoice's QR code, and the page's own address. Only the small gallery is left out: its photos are the full-size ones.
 *
 * WHO GETS IT is decided before it is asked: ZRCPT_Receipt::receipt_template() answers it after every check of the page
 * itself (the link, its date, the approval, the limit on requests, the sanitizer).
 *
 * A photo is read from this site's uploads; one of another address (an image CDN with files of its own) is fetched, up
 * to FETCH_BYTES each and FETCH_SECONDS in all. A photo that cannot be had is counted, and the file says how many are
 * missing: it never looks complete when it is not.
 *
 * The finished file is kept for a day in the server's own temporary folder, under a name that cannot be guessed, when
 * that folder is outside the web site; elsewhere it is made each time.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Receipt_File {

	const QUERY         = 'download'; // ?download=pdf
	const MAX_PHOTOS    = 40;         // filter zrcpt_pdf_max_photos
	const MAX_EDGE      = 1100;       // pixels of a photo's longer side (filter zrcpt_pdf_photo_px)
	const FETCH_BYTES   = 26214400;
	const FETCH_SECONDS = 25;
	const KEEP          = DAY_IN_SECONDS;

	const INK   = array( 29, 35, 39 );
	const QUIET = array( 80, 87, 94 );

	private $pdf;
	private $env;       // see make()
	private $brand;
	private $line = ''; // the paragraph being gathered
	private $href = ''; // the one web address in it
	private $urls = array();
	private $missing = 0;
	private $in_full = false;
	private $paired  = false; // the receipt has photos of before the work
	private $under   = '';
	private $nth     = 0;

	/** Can this server make a receipt's file, and can the file print every letter of this page? */
	public static function can( string $html ): bool {
		return '' !== $html && class_exists( 'DOMDocument' ) && function_exists( 'imagecreatefromstring' )
			&& '' === ZRCPT_PDF::unprintable( html_entity_decode( strip_tags( (string) preg_replace( '#<(style|script|title)\b.*?</\1>#is', ' ', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The file.
	 *
	 * @param string $html The page as it is stored (a test receipt's with its TEST line).
	 * @param array  $env  { url: the page's own address, name: the business, disk: callable( address ): the photo's file
	 *                     on this server or '', fetch: may another address be fetched? }
	 * @return string '' when the page cannot be read
	 */
	public static function make( string $html, array $env ): string {
		$one = new self( $env );
		return $one->compose( $html );
	}

	private function __construct( array $env ) {
		$this->env   = $env + array( 'url' => '', 'name' => '', 'disk' => null, 'fetch' => true );
		$hex         = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.600', '#433FBD' ) : '#433FBD';
		$this->brand = array_map( 'hexdec', str_split( preg_match( '/^#[0-9A-Fa-f]{6}$/', $hex ) ? substr( $hex, 1 ) : '433FBD', 2 ) );
	}

	private function compose( string $html ): string {
		$dom  = new DOMDocument();
		$was  = libxml_use_internal_errors( true );
		$read = $dom->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $was );
		$body = $read ? $dom->getElementsByTagName( 'body' )->item( 0 ) : null;
		if ( ! $body ) {
			return '';
		}
		$title         = $dom->getElementsByTagName( 'title' )->item( 0 );
		$this->pdf     = new ZRCPT_PDF( ZRCPT_PDF::letter(), $title ? self::tidy( $title->textContent ) : '', (string) $this->env['name'] );
		$this->in_full = false !== strpos( $html, 'zrcpt-fs-item' );
		foreach ( iterator_to_array( $dom->getElementsByTagName( 'div' ) ) as $el ) { // the TEST line first: a page has it after its end
			if ( self::has( $el, 'zrcpt-test-banner' ) ) {
				$this->pdf->text( self::tidy( $el->textContent ), array( 'size' => 11, 'bold' => true ) );
				$this->pdf->space( 8 );
			}
		}
		$this->walk( $body );
		$this->end_line();
		$this->missing_line();
		if ( '' !== $this->env['url'] ) {
			$this->pdf->rule();
			$this->pdf->text( __( 'This receipt online:', 'zorderz' ), array( 'size' => 10, 'rgb' => self::QUIET ) );
			$this->pdf->text( $this->env['url'], array( 'size' => 10, 'rgb' => $this->brand, 'link' => $this->env['url'] ) );
		}
		return $this->pdf->output();
	}

	/* ================================================================== the page, from top to bottom */

	private function walk( DOMNode $n ): void {
		foreach ( iterator_to_array( $n->childNodes ) as $c ) {
			if ( XML_TEXT_NODE === $c->nodeType ) {
				$this->line .= $c->nodeValue;
			} elseif ( $c instanceof DOMElement ) {
				$this->element( $c );
			}
		}
	}

	private function element( DOMElement $e ): void {
		$tag = strtolower( $e->tagName );
		if ( in_array( $tag, array( 'style', 'script', 'title', 'svg', 'button', 'template', 'noscript', 'input', 'video', 'iframe' ), true )
			|| self::has( $e, 'photo-cta' ) || self::has( $e, 'zrcpt-print' ) || self::has( $e, 'gallery-note' ) || self::has( $e, 'zrcpt-test-banner' ) || self::has( $e, 'lightbox' ) || 'lightbox' === $e->getAttribute( 'id' )
			|| ( $this->in_full && ( self::has( $e, 'zrcpt-photos' ) || self::has( $e, 'gallery' ) ) ) ) {
			return;
		}
		if ( 'br' === $tag ) {
			$this->line .= ' ';
			return;
		}
		if ( 'img' === $tag ) {
			if ( self::is_photo( $e ) ) {
				$this->end_line();
				$this->photo( $e->getAttribute( 'src' ) );
			}
			return;
		}
		if ( in_array( $tag, array( 'a', 'span', 'strong', 'b', 'em', 'i', 'small', 'u', 'sup', 'sub', 'code', 'time', 'abbr', 'label', 'font', 'mark' ), true ) ) {
			$to = 'a' === $tag ? trim( $e->getAttribute( 'href' ) ) : '';
			if ( preg_match( '#^(?:https?://|mailto:|tel:)#i', $to ) ) {
				$this->href = '' === $this->href || $to === $this->href ? $to : '-'; // two addresses in one line: no link
			}
			if ( self::has( $e, 'value' ) && '' !== trim( $this->line ) ) {
				$this->line = rtrim( $this->line ) . ': '; // a row of a card: its label, then its value
			}
			$this->walk( $e );
			return;
		}
		$this->end_line();
		if ( self::has( $e, 'zrcpt-letterhead' ) ) {
			$this->letterhead( $e );
			return;
		}
		if ( self::has( $e, 'zrcpt-paid-panel' ) ) {
			$this->invoice( $e );
			return;
		}
		if ( self::has( $e, 'zrcpt-fs-gallery' ) || self::has( $e, 'zrcpt-before-fs' ) ) {
			$this->pdf->add_page();
			$heading      = $e->getElementsByTagName( 'h2' )->item( 0 );
			$this->paired = $this->paired || self::has( $e, 'zrcpt-before-fs' );
			$this->under  = $this->paired && $heading ? self::tidy( $heading->textContent ) : ''; // before or after stands under every photo
			$this->nth    = 0;
		}
		if ( 'hr' === $tag ) {
			$this->pdf->rule();
			return;
		}
		$this->walk( $e );
		$this->end_line( self::style_of( $e, $tag ) );
	}

	/** How the words straight inside an element are printed. */
	private static function style_of( DOMElement $e, string $tag ): array {
		if ( in_array( $tag, array( 'h1', 'h2' ), true ) ) {
			return array( 'size' => 'h1' === $tag ? 18 : 14, 'bold' => true, 'above' => 10 );
		}
		if ( in_array( $tag, array( 'h3', 'h4', 'h5', 'h6', 'th' ), true ) ) {
			return array( 'size' => 11.5, 'bold' => true, 'above' => 6 );
		}
		if ( 'li' === $tag ) {
			$rows = $e->parentNode instanceof DOMElement && self::has( $e->parentNode, 'zrcpt-rows' );
			return array( 'mark' => $rows ? '' : "\u{2022}", 'after' => 2 );
		}
		if ( self::has( $e, 'zrcpt-headline' ) ) {
			return array( 'size' => 14 );
		}
		if ( self::has( $e, 'zrcpt-address' ) || self::has( $e, 'zrcpt-closing' ) || self::has( $e, 'zrcpt-thanks' ) || self::has( $e, 'zrcpt-badge' ) ) {
			return array( 'bold' => true );
		}
		if ( self::has( $e, 'zrcpt-footer-note' ) || self::has( $e, 'zrcpt-card-sub' ) || self::has( $e, 'zrcpt-card-note' ) ) {
			return array( 'size' => 10, 'rgb' => self::QUIET );
		}
		return array();
	}

	/** Print the paragraph gathered so far. */
	private function end_line( array $o = array() ): void {
		$text       = self::tidy( $this->line );
		$href       = $this->href;
		$this->line = '';
		$this->href = '';
		if ( '' === $text ) {
			return;
		}
		$o += array( 'size' => 11, 'rgb' => self::INK );
		if ( '' !== $href && '-' !== $href ) {
			$o['link'] = $href;
			$o['rgb']  = $this->brand;
		}
		$this->pdf->space( (float) ( $o['above'] ?? 0 ) );
		if ( ! empty( $o['bold'] ) && isset( $o['above'] ) ) {
			$this->pdf->ensure( $o['size'] * 1.4 + 34 ); // a heading never stands alone at the foot of a page
		}
		if ( '' !== (string) ( $o['mark'] ?? '' ) ) {
			$this->pdf->ensure( $o['size'] * 1.4 );
			$at = $this->pdf->y();
			$this->pdf->line( $o['mark'], array( 'size' => $o['size'] ) );
			$this->pdf->move_to( $at );
			$o['x']     = ZRCPT_PDF::MARGIN + 14;
			$o['width'] = $this->pdf->width() - 14;
		}
		$this->pdf->text( $text, $o );
		$this->pdf->space( (float) ( $o['after'] ?? 6 ) );
	}

	/** The business's band at the top: its name, what the document is, the street, and how to reach the business. */
	private function letterhead( DOMElement $e ): void {
		$lines = array();
		$add   = function ( string $text, array $o ) use ( &$lines ) {
			foreach ( ZRCPT_PDF::wrap( $text, $o['size'], ! empty( $o['bold'] ), $this->pdf->width() ) as $l ) {
				$lines[] = array( $l, $o );
			}
		};
		$add( (string) $this->env['name'], array( 'size' => 20.0, 'bold' => true ) );
		foreach ( iterator_to_array( $e->childNodes ) as $c ) {
			if ( $c instanceof DOMElement && ! self::has( $c, 'zrcpt-lh-brand' ) && ! in_array( strtolower( $c->tagName ), array( 'style', 'script', 'svg' ), true ) ) {
				$add( self::tidy( $c->textContent ), 'h1' === strtolower( $c->tagName ) ? array( 'size' => 14.0, 'bold' => true ) : array( 'size' => self::has( $c, 'zrcpt-lh-meta' ) ? 9.5 : 11.5 ) );
			}
		}
		$high = 44.0;
		foreach ( $lines as $l ) {
			$high += $l[1]['size'] * 1.4;
		}
		$top = $this->pdf->y() > ZRCPT_PDF::MARGIN ? $this->pdf->y() : 0.0; // under a TEST line, or at the edge of the paper
		$this->pdf->box( 0, $top, $this->pdf->page_width(), $high, $this->brand );
		$this->pdf->move_to( $top + 22 );
		foreach ( $lines as $l ) {
			$this->pdf->line( $l[0], $l[1] + array( 'rgb' => array( 255, 255, 255 ) ) );
		}
		$this->pdf->move_to( $top + $high + 20 );
	}

	/** The invoice panel: its words, then its link as text and as a code to scan. */
	private function invoice( DOMElement $e ): void {
		$link = '';
		foreach ( iterator_to_array( $e->getElementsByTagName( 'a' ) ) as $a ) {
			$link = $link ? $link : trim( $a->getAttribute( 'href' ) );
		}
		$code = preg_match( '#^https?://#i', $link ) ? ZRCPT_QR::matrix( $link ) : array();
		$this->pdf->ensure( $code ? 220 : 90 );
		$this->pdf->rule();
		$this->walk( $e );
		$this->end_line();
		if ( $code ) {
			$side = 104.0;
			$cell = $side / count( $code );
			$top  = $this->pdf->y() + 6;
			foreach ( ZRCPT_QR::runs( $code ) as $r ) {
				$this->pdf->box( ZRCPT_PDF::MARGIN + 6 + $r[0] * $cell, $top + $r[1] * $cell, $r[2] * $cell, $cell, array( 0, 0, 0 ) );
			}
			$this->pdf->move_to( $top + $side + 14 );
		}
	}

	/* ================================================================== photos */

	/** A photo of the work: one of the page's galleries, not a logo or a small sign. */
	private static function is_photo( DOMElement $img ): bool {
		for ( $p = $img->parentNode; $p instanceof DOMElement; $p = $p->parentNode ) {
			if ( self::has( $p, 'zrcpt-letterhead' ) ) {
				return false;
			}
			if ( self::has( $p, 'zrcpt-fs-gallery' ) || self::has( $p, 'zrcpt-before-fs' ) || self::has( $p, 'gallery' ) || self::has( $p, 'gallery-item' ) ) {
				return true;
			}
		}
		return false;
	}

	private function photo( string $url ): void {
		$url = trim( $url );
		if ( '' === $url || isset( $this->urls[ $url ] ) ) {
			return;
		}
		$this->urls[ $url ] = true;
		$this->nth++;
		$img                = count( $this->urls ) <= max( 1, (int) apply_filters( 'zrcpt_pdf_max_photos', self::MAX_PHOTOS ) ) ? $this->picture( $url ) : null;
		if ( null === $img ) {
			$this->missing++;
			return;
		}
		$this->pdf->photo( $img, 560.0, '' !== $this->under ? $this->under . ' (' . $this->nth . ')' : '' );
	}

	private function missing_line(): void {
		if ( $this->missing > 0 ) {
			$this->pdf->space( 6 );
			/* translators: %d: how many photos */
			$this->pdf->text( sprintf( _n( '%d photo is not in this file. It is on the receipt\'s page.', '%d photos are not in this file. They are on the receipt\'s page.', $this->missing, 'zorderz' ), $this->missing ), array( 'size' => 11, 'bold' => true ) );
		}
	}

	/** One photo as { data: JPEG bytes, w, h, channels }, upright and no larger than the paper needs; null when it cannot be had. */
	private function picture( string $url ): ?array {
		$file = $this->env['disk'] ? (string) call_user_func( $this->env['disk'], $url ) : '';
		$raw  = '' !== $file ? (string) @file_get_contents( $file ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this site's uploads; one that cannot be read is counted as missing
		if ( '' === $raw && '' === $file && $this->env['fetch'] && preg_match( '#^https?://#i', $url ) ) {
			$this->env['until'] = $this->env['until'] ?? time() + self::FETCH_SECONDS;
			if ( time() < $this->env['until'] ) {
				$got = wp_safe_remote_get( $url, array( 'timeout' => 10, 'redirection' => 2, 'limit_response_size' => self::FETCH_BYTES + 1 ) );
				$raw = 200 === (int) wp_remote_retrieve_response_code( $got ) ? (string) wp_remote_retrieve_body( $got ) : '';
				$raw = strlen( $raw ) > self::FETCH_BYTES ? '' : $raw;
			}
		}
		return '' === $raw ? null : self::jpeg( $raw, max( 200, (int) apply_filters( 'zrcpt_pdf_photo_px', self::MAX_EDGE ) ) );
	}

	/** Bytes of a picture as a JPEG of at most $edge pixels a side, turned the way its camera held it; null when they are none. */
	public static function jpeg( string $raw, int $edge ): ?array {
		$is = @getimagesizefromstring( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- bytes that are no picture answer false
		if ( ! $is || $is[0] < 1 || $is[1] < 1 || $is[0] * $is[1] > 120000000 ) {
			return null;
		}
		$turn = 1;
		if ( IMAGETYPE_JPEG === $is[2] ) {
			$exif = function_exists( 'exif_read_data' ) ? @exif_read_data( 'data://image/jpeg;base64,' . base64_encode( substr( $raw, 0, 131072 ) ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a photo without these facts, or with broken ones, stays as it is
			$turn = (int) ( is_array( $exif ) ? ( $exif['Orientation'] ?? 1 ) : 1 );
			if ( $turn < 2 && max( $is[0], $is[1] ) <= $edge && in_array( (int) ( $is['channels'] ?? 3 ), array( 1, 3 ), true ) ) {
				return array( 'data' => $raw, 'w' => (int) $is[0], 'h' => (int) $is[1], 'channels' => (int) ( $is['channels'] ?? 3 ) );
			}
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$im = @imagecreatefromstring( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a kind of picture this server cannot open answers false
		if ( ! $im ) {
			return null;
		}
		$scale = min( 1, $edge / max( $is[0], $is[1] ) );
		$w     = max( 1, (int) round( $is[0] * $scale ) );
		$h     = max( 1, (int) round( $is[1] * $scale ) );
		$out   = imagecreatetruecolor( $w, $h );
		imagefill( $out, 0, 0, imagecolorallocate( $out, 255, 255, 255 ) );
		imagecopyresampled( $out, $im, 0, 0, 0, 0, $w, $h, $is[0], $is[1] );
		unset( $im );
		$by = array( 3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90 );
		if ( isset( $by[ $turn ] ) ) {
			$out = imagerotate( $out, $by[ $turn ], 0 );
		}
		if ( in_array( $turn, array( 2, 4, 5, 7 ), true ) ) { // a camera that saved it mirrored
			imageflip( $out, IMG_FLIP_HORIZONTAL );
		}
		ob_start();
		imagejpeg( $out, null, 82 );
		$data = (string) ob_get_clean();
		return '' === $data ? null : array( 'data' => $data, 'w' => imagesx( $out ), 'h' => imagesy( $out ), 'channels' => 3 );
	}

	/* ================================================================== the kept copy */

	/**
	 * Where this receipt's file is kept between two requests; '' on a server whose temporary folder the web can reach. $url:
	 * the receipt's link, which is printed in the file, so a receipt that was given a new link gets a new file.
	 */
	public static function kept_as( int $post_id, string $html, string $url ): string {
		$dir = realpath( (string) get_temp_dir() );
		if ( false === $dir || ! is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- only asked
			return '';
		}
		foreach ( array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '', (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ) as $web ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the server's own setting, only compared
			$web = '' !== $web ? realpath( $web ) : false;
			if ( false !== $web && 0 === strpos( $dir . '/', rtrim( $web, '/' ) . '/' ) ) {
				return '';
			}
		}
		return $dir . '/' . self::name_of( $post_id ) . substr( hash( 'sha256', ZRCPT_VERSION . ( ZRCPT_PDF::letter() ? 'l' : 'a' ) . '|' . $url . '|' . $html ), 0, 24 ) . '.pdf';
	}

	/** Keep one, and drop this receipt's older ones and every one older than a day. */
	public static function keep( string $file, int $post_id, string $bytes ): void {
		if ( '' === $file ) {
			return;
		}
		self::forget( $post_id );
		foreach ( (array) glob( dirname( $file ) . '/zrcpt-*.pdf' ) as $old ) {
			if ( @filemtime( $old ) < time() - self::KEEP ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- another request may have dropped it already
				wp_delete_file( $old );
			}
		}
		$new = $file . '.' . wp_generate_password( 8, false );
		if ( false !== @file_put_contents( $new, $bytes, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the server's own temporary folder; without it the file is made again
			@chmod( $new, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as above
			@rename( $new, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- whole or not at all: another request never reads half a file
		}
	}

	/** One kept copy, not older than a day; '' without one. */
	public static function kept( string $file ): string {
		return '' !== $file && is_file( $file ) && filemtime( $file ) >= time() - self::KEEP ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the server's own temporary folder
	}

	/** Drop what is kept of a receipt: it was made again, or moved to the trash. */
	public static function forget( int $post_id ): void {
		foreach ( (array) glob( rtrim( (string) get_temp_dir(), '/' ) . '/' . self::name_of( $post_id ) . '*' ) as $old ) {
			wp_delete_file( $old );
		}
	}

	private static function name_of( int $post_id ): string {
		return 'zrcpt-' . substr( hash_hmac( 'sha256', 'zrcpt-pdf|' . $post_id, (string) wp_salt( 'auth' ) ), 0, 24 ) . '-';
	}

	/* ================================================================== helpers */

	private static function has( DOMElement $e, string $class ): bool {
		return in_array( $class, preg_split( '/\s+/', $e->getAttribute( 'class' ) ), true );
	}

	private static function tidy( string $s ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}
}
