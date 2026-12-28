<?php
/**
 * ZRCPT_Writer -- lays out and records every receipt.
 *
 * ZRCPT_Receipt_Builder makes the words (from the invoice, the photos and the business's own sentences); this class
 * builds the page around them and the record the generator stores. page() puts together the business's letterhead
 * (zrcpt_render_letterhead(), from the Business Profile), the street and the work date, the words, the material cards,
 * the invoice links of a receipt that covers several invoices, the photos the generator checked (in its order), the
 * business's closing line and how to reach it. ZRCPT_Finalize then adds the invoice panel and the full-size photos and
 * sanitizes the whole page, as for every receipt.
 *
 * Every word is escaped here, whoever wrote it, and every link and photo address is checked to be a web address.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Writer {

	const MAX_SECTIONS = 6;
	const MAX_ITEMS    = 12;

	/* ================================================================== the page */

	/**
	 * The receipt page.
	 *
	 * $w, the words (ZRCPT_Receipt_Builder::words_for(); every key but address_short may be left out):
	 *   address_short, headline, intro, colour, thanks, questions, footer_note, photos_head, photos_note    text
	 *   unit_summary    the count in a few words (kept with the record, not printed)
	 *   sections        [ { heading, items: string[] } ]
	 *   cards           [ { title, subtitle, url, badge, documents, specifications, about, note } ], card_headings; a card
	 *                   may have blocks { heading, note, list: [ { role, title, rows } ] }: the grades that were used
	 *   photos_link     array( before, number, after ): the link down to the photos
	 *   photos_none     what a receipt without a photo says instead
	 *   warranty        array( heading, text )
	 *
	 * $ctx: heading (the document's), install_date (as printed), photo_urls (checked, in order), invoice_links (number =>
	 * customer-facing link; listed only for a receipt covering several invoices: the invoice panel carries a single one),
	 * closing_line, contact (phone, email, web), lang.
	 */
	public static function page( array $w, array $ctx ): string {
		$heading = trim( (string) ( $ctx['heading'] ?? '' ) );
		$heading = '' !== $heading ? $heading : __( 'Completed Work', 'zorderz' );
		$address = (string) ( $w['address_short'] ?? '' );
		$date    = trim( (string) ( $ctx['install_date'] ?? '' ) );
		$photos  = array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) ( $ctx['photo_urls'] ?? array() ) ) ), array( __CLASS__, 'web_address' ) ) );

		$h   = array();
		$h[] = '<!DOCTYPE html>';
		$h[] = '<html lang="' . self::attr( (string) ( $ctx['lang'] ?? 'en' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		$h[] = '<title>' . self::html( $heading . ( '' !== $address ? ' · ' . $address : '' ) ) . '</title>';
		$h[] = '<style>' . self::css() . '</style>';
		$h[] = '</head><body><main class="zrcpt-page">';
		$h[] = function_exists( 'zrcpt_render_letterhead' )
			? (string) zrcpt_render_letterhead( array( 'heading' => $heading, 'subheading' => $address ) )
			: '<header class="zrcpt-letterhead" style="padding:24px 28px;"><h1 style="margin:0;font-size:22px;">' . self::html( $heading ) . '</h1></header>';
		$h[] = '<div class="zrcpt-body">';

		$facts = '';
		if ( '' !== $address ) {
			$facts .= '<p class="zrcpt-address">' . self::html( $address ) . '</p>';
		}
		if ( '' !== $date ) {
			/* translators: %s: the date the work was done */
			$facts .= '<p class="zrcpt-date">' . self::html( sprintf( __( 'Work completed: %s', 'zorderz' ), $date ) ) . '</p>';
		}
		$h[] = '' !== $facts ? '<section class="zrcpt-facts">' . $facts . '</section>' : '';
		$h[] = self::para( $w['headline'] ?? '', 'zrcpt-headline' );
		$h[] = self::para( $w['intro'] ?? '', 'zrcpt-intro' );
		$h[] = self::para( $w['colour'] ?? '', 'zrcpt-colour' );
		if ( $photos ) {
			$h[] = self::photos_link( (array) ( $w['photos_link'] ?? array() ), count( $photos ) );
		}
		foreach ( array_slice( (array) ( $w['sections'] ?? array() ), 0, self::MAX_SECTIONS ) as $sec ) {
			$h[] = self::section( (array) $sec );
		}
		foreach ( (array) ( $w['cards'] ?? array() ) as $card ) {
			$h[] = self::card( (array) $card, (array) ( $w['card_headings'] ?? array() ) );
		}
		$warranty = array_map( 'strval', array_values( (array) ( $w['warranty'] ?? array() ) ) );
		if ( '' !== trim( $warranty[1] ?? '' ) ) {
			$h[] = '<section class="zrcpt-section zrcpt-warranty"><h2>' . self::html( $warranty[0] ) . '</h2>' . self::para( $warranty[1] ) . '</section>';
		}
		$h[] = self::invoice_list( (array) ( $ctx['invoice_links'] ?? array() ) );
		$h[] = $photos ? '' : self::para( $w['photos_none'] ?? '', 'zrcpt-photos-none' );
		$h[] = self::gallery( $photos, (string) ( $w['photos_head'] ?? '' ), (string) ( $w['photos_note'] ?? '' ) );
		$h[] = self::para( $ctx['closing_line'] ?? '', 'zrcpt-closing' );
		$h[] = self::para( $w['thanks'] ?? '', 'zrcpt-thanks' );
		$h[] = self::contact( (string) ( $w['questions'] ?? '' ), (array) ( $ctx['contact'] ?? array() ) );
		$h[] = self::para( $w['footer_note'] ?? '', 'zrcpt-footer-note' );
		$h[] = '<p class="zrcpt-print"><a href="#" data-zrcpt-print="1">' . self::html( __( 'Print this page', 'zorderz' ) ) . '</a></p>';
		$h[] = '</div></main></body></html>';
		return implode( "\n", array_filter( $h, 'strlen' ) );
	}

	/** The page's own look. The one colour in it is the business's (Business Profile, Brand). */
	private static function css(): string {
		$brand = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.600', '#433FBD' ) : '#433FBD';
		$brand = preg_match( '/^#[0-9A-Fa-f]{6}$/', $brand ) ? $brand : '#433FBD';
		return 'body{margin:0;background:#f4f5f7;color:#1d2327;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
			. 'a{color:' . $brand . '}h2{font-size:17px;margin:0 0 6px}h3{font-size:14px;margin:0 0 4px}ul{margin:0;padding-left:20px}'
			. '.zrcpt-page{max-width:760px;margin:0 auto;background:#fff}.zrcpt-body{padding:20px 28px 28px}'
			. '.zrcpt-paid-panel,.zrcpt-before-fs,.zrcpt-fs-gallery{max-width:760px;box-sizing:border-box;margin-left:auto;margin-right:auto}.zrcpt-paid-panel{background:#fff}' // ZRCPT_Finalize's, as wide as the page
			. '.zrcpt-facts,.zrcpt-section,.zrcpt-photos,.zrcpt-card,.zrcpt-invoices{margin:0 0 16px}.zrcpt-facts p{margin:0}'
			. '.zrcpt-address{font-weight:600}.zrcpt-date{color:#50575e}.zrcpt-headline{font-size:18px;margin:0 0 8px}.zrcpt-intro,.zrcpt-colour{margin:0 0 12px}'
			. '.photo-cta{display:inline-block;margin:0 0 16px;font-weight:600}'
			. '.zrcpt-card{border:1px solid #dcdcde;border-radius:8px;padding:14px 16px}.zrcpt-card-sub{margin:0 0 8px;color:#50575e}'
			. '.zrcpt-badge{display:inline-block;margin:0 0 8px;padding:2px 10px;border:1px solid ' . $brand . ';border-radius:999px;font-size:13px;font-weight:600}'
			. '.zrcpt-card-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}'
			. '.zrcpt-rows{list-style:none;padding:0}.zrcpt-rows li{display:flex;justify-content:space-between;gap:10px;padding:3px 0;border-top:1px solid #f0f0f1;font-size:14px}'
			. '.zrcpt-rows .label{color:#50575e}.zrcpt-rows .value{text-align:right;overflow-wrap:anywhere}.zrcpt-card p{font-size:14px;margin:0 0 6px}.zrcpt-card-note{color:#50575e}'
			. '.gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}'
			. '.gallery-item img{width:100%;height:150px;object-fit:cover;border-radius:6px;display:block;cursor:zoom-in}'
			. '.gallery-note{color:#50575e;font-size:13px;margin-top:6px}'
			. '.zrcpt-closing,.zrcpt-thanks{margin:16px 0 0;font-weight:600}.zrcpt-contact{margin:20px 0 0;padding:14px 0 0;border-top:1px solid #dcdcde}.zrcpt-contact p{margin:0 0 4px}'
			. '.zrcpt-footer-note{margin:12px 0 0;color:#50575e;font-size:13px}.zrcpt-print{margin:20px 0 0}'
			. '@media print{body{background:#fff}.zrcpt-print,.photo-cta{display:none}.zrcpt-card,.gallery-item{break-inside:avoid;page-break-inside:avoid}}';
	}

	private static function para( $text, string $class = '' ): string {
		$text = trim( (string) $text );
		return '' === $text ? '' : '<p' . ( '' !== $class ? ' class="' . self::attr( $class ) . '"' : '' ) . '>' . self::html( $text ) . '</p>';
	}

	/** One heading and its items. */
	private static function section( array $sec ): string {
		$heading = trim( (string) ( $sec['heading'] ?? '' ) );
		$items   = '';
		foreach ( array_slice( (array) ( $sec['items'] ?? array() ), 0, self::MAX_ITEMS ) as $it ) {
			$items .= '' !== trim( (string) $it ) ? '<li>' . self::html( (string) $it ) . '</li>' : '';
		}
		if ( '' === $heading && '' === $items ) {
			return '';
		}
		return '<section class="zrcpt-section">' . ( '' !== $heading ? '<h2>' . self::html( $heading ) . '</h2>' : '' ) . ( '' !== $items ? '<ul>' . $items . '</ul>' : '' ) . '</section>';
	}

	/** One material: what it is, its papers, its specifications, and what the business says about it. */
	private static function card( array $c, array $headings ): string {
		$title = trim( (string) ( $c['title'] ?? '' ) );
		if ( '' === $title ) {
			return '';
		}
		$cols = array();
		$list = '';
		foreach ( (array) ( $c['documents'] ?? array() ) as $d ) {
			$list .= '<li><span class="label">' . self::html( (string) ( $d['name'] ?? '' ) ) . '</span><span class="value">' . self::html( (string) ( $d['note'] ?? '' ) ) . '</span></li>';
		}
		if ( '' !== $list ) {
			$cols[] = '<div><h3>' . self::html( (string) ( $headings['documents'] ?? '' ) ) . '</h3><ul class="zrcpt-rows">' . $list . '</ul></div>';
		}
		$list = '';
		foreach ( (array) ( $c['specifications'] ?? array() ) as $r ) {
			$list .= '<li><span class="label">' . self::html( (string) ( $r['label'] ?? '' ) ) . '</span><span class="value">' . self::linked( (string) ( $r['value'] ?? '' ), (string) ( $r['url'] ?? '' ) ) . '</span></li>';
		}
		if ( '' !== $list ) {
			$cols[] = '<div><h3>' . self::html( (string) ( $headings['specifications'] ?? '' ) ) . '</h3><ul class="zrcpt-rows">' . $list . '</ul></div>';
		}
		if ( '' !== trim( (string) ( $c['about'] ?? '' ) ) ) {
			$cols[] = '<div><h3>' . self::html( (string) ( $headings['about'] ?? '' ) ) . '</h3>' . self::para( $c['about'] ) . '</div>';
		}
		return '<section class="zrcpt-card"><h2>' . self::linked( $title, (string) ( $c['url'] ?? '' ) ) . '</h2>'
			. self::para( $c['subtitle'] ?? '', 'zrcpt-card-sub' ) . self::para( $c['badge'] ?? '', 'zrcpt-badge' )
			. ( $cols ? '<div class="zrcpt-card-grid">' . implode( '', $cols ) . '</div>' : '' )
			. self::para( $c['note'] ?? '', 'zrcpt-card-note' ) . '</section>' . self::grades( (array) ( $c['blocks'] ?? array() ) );
	}

	/** The second card of a material that was used in more than one grade: each with its own rows. Its one style stands on it: every other page stays as it is, to the byte. */
	private static function grades( array $b ): string {
		$list = '';
		foreach ( (array) ( $b['list'] ?? array() ) as $g ) {
			$rows = '';
			foreach ( (array) ( $g['rows'] ?? array() ) as $r ) {
				$rows .= '<li><span class="label">' . self::html( (string) ( $r['label'] ?? '' ) ) . '</span><span class="value">' . self::linked( (string) ( $r['value'] ?? '' ), (string) ( $r['url'] ?? '' ) ) . '</span></li>';
			}
			$list .= '<div>' . self::para( $g['role'] ?? '', 'zrcpt-card-sub' ) . '<h3>' . self::html( (string) ( $g['title'] ?? '' ) ) . '</h3>' . ( '' !== $rows ? '<ul class="zrcpt-rows">' . $rows . '</ul>' : '' ) . '</div>';
		}
		return '' === $list ? '' : '<section class="zrcpt-card zrcpt-grades"><h2>' . self::html( (string) ( $b['heading'] ?? '' ) ) . '</h2>' . self::para( $b['note'] ?? '', 'zrcpt-card-sub' ) . '<div class="zrcpt-card-grid" style="gap:20px">' . $list . '</div></section>';
	}

	/** The link down to the photos. Its number stands in an element of its own: removing a photo rewrites it. */
	private static function photos_link( array $parts, int $n ): string {
		$parts = array_pad( array_map( 'strval', array_values( $parts ) ), 3, '' );
		if ( '' === trim( $parts[0] . $parts[2] ) ) {
			return '';
		}
		return '<a href="#gallery" class="photo-cta">' . self::html( $parts[0] ) . ( '' !== $parts[1] ? '<span class="photo-count">' . $n . '</span>' : '' ) . self::html( $parts[2] ) . '</a>';
	}

	/** One link per invoice, for a receipt that covers more than one. */
	private static function invoice_list( array $by_number ): string {
		$links = '';
		$n     = 0;
		foreach ( $by_number as $num => $url ) {
			$url = trim( (string) $url );
			if ( self::web_address( $url ) ) {
				$n++;
				/* translators: %s: invoice number */
				$links .= '<li><a href="' . self::attr( $url ) . '" target="_blank" rel="noopener nofollow">' . self::html( sprintf( __( 'View invoice #%s', 'zorderz' ), (string) $num ) ) . '</a></li>';
			}
		}
		return $n > 1 ? '<section class="zrcpt-invoices"><h2>' . self::html( __( 'Invoices', 'zorderz' ) ) . '</h2><ul>' . $links . '</ul></section>' : '';
	}

	/**
	 * The photos. Photo removal and reordering find the gallery by the exact opening of its note, straight after it, and
	 * the page's script opens any .gallery-item photo larger.
	 */
	private static function gallery( array $photos, string $heading, string $note ): string {
		if ( ! $photos ) {
			return '';
		}
		$items = '';
		foreach ( $photos as $i => $url ) {
			/* translators: %d: photo number */
			$items .= "\n" . '            <div class="gallery-item"><img src="' . self::attr( $url ) . '" alt="' . self::attr( sprintf( __( 'Photo %d', 'zorderz' ), $i + 1 ) ) . '" loading="eager"></div>';
		}
		$heading = '' !== trim( $heading ) ? $heading : __( 'Photos of the work', 'zorderz' );
		$note    = '' !== trim( $note ) ? $note : __( 'Tap a photo to see it larger.', 'zorderz' );
		return '<section class="zrcpt-photos" id="gallery"><h2>' . self::html( $heading ) . '</h2>' . "\n"
			. '<div class="gallery">' . $items . "\n" . '        </div>' . "\n"
			. '<div class="gallery-note">' . self::html( $note ) . '</div></section>';
	}

	/** Whom to ask, and how: the business's phone, email address and web site, those it has set. */
	private static function contact( string $question, array $c ): string {
		$ways  = array();
		$phone = trim( (string) ( $c['phone'] ?? '' ) );
		$dial  = (string) preg_replace( '/[^0-9+]/', '', $phone );
		if ( strlen( $dial ) >= 3 ) {
			$ways[] = '<a href="tel:' . self::attr( $dial ) . '">' . self::html( $phone ) . '</a>';
		}
		$email = trim( (string) ( $c['email'] ?? '' ) );
		if ( preg_match( '/^[^\s@<>"]+@[^\s@<>"]+$/', $email ) ) {
			$ways[] = '<a href="mailto:' . self::attr( $email ) . '">' . self::html( $email ) . '</a>';
		}
		$web = trim( (string) ( $c['web'] ?? '' ) );
		if ( self::web_address( $web ) ) {
			$ways[] = self::linked( (string) preg_replace( '#^https?://(?:www\.)?|/$#i', '', $web ), $web );
		}
		if ( ! $ways && '' === trim( $question ) ) {
			return '';
		}
		return '<section class="zrcpt-contact">' . self::para( $question ) . ( $ways ? '<p>' . implode( ' &middot; ', $ways ) . '</p>' : '' ) . '</section>';
	}

	/* ================================================================== the record */

	/** The name of a receipt's page from its street line; '' when the street has nothing a name can be made of. */
	public static function slug( string $street ): string {
		$name = function_exists( 'sanitize_title' ) ? (string) sanitize_title( $street ) : strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $street ) );
		return trim( $name, '-' );
	}

	/**
	 * The receipt record the generator stores: address_short, vanity_slug, install_date, unit_summary, html_base64.
	 */
	public static function receipt( array $w, array $ctx ): array {
		return array(
			'address_short' => (string) $w['address_short'],
			'vanity_slug'   => self::slug( (string) $w['address_short'] ),
			'install_date'  => (string) ( $ctx['install_date'] ?? '' ),
			'unit_summary'  => (string) ( $w['unit_summary'] ?? '' ),
			'html_base64'   => base64_encode( self::page( $w, $ctx ) ),
		);
	}

	/* ================================================================== helpers */

	/** Text, as a link when it has a web address. */
	private static function linked( string $text, string $url ): string {
		$url = trim( $url );
		return self::web_address( $url ) ? '<a href="' . self::attr( $url ) . '" target="_blank" rel="noopener nofollow">' . self::html( $text ) . '</a>' : self::html( $text );
	}

	/** An https or http address (a page or a photo), nothing else. */
	private static function web_address( string $url ): bool {
		return '' !== $url && (bool) preg_match( '#^https?://[^\s"<>]+$#i', $url );
	}

	private static function html( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function attr( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
