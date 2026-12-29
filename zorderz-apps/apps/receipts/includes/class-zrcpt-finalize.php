<?php
/**
 * ZRCPT_Finalize: what is added to a receipt's page after its words, and the last look before it is stored.
 *
 *   1. finalize_html() adds its sections at the end: the invoice panel, the photos of how it looked before the work when
 *      the receipt has some, and the photos in full size, for paper and email. Each stands between two marks (HTML
 *      comments), so doing it again takes the old ones out first and gives the same page.
 *   2. The invoice panel says "Payment in Full" only when the billing system says that every invoice is paid
 *      (resolve_payment()) and the platform's own check agrees (ZDZ_Answer_Authority::payment_claimed()). In any doubt
 *      it says "Your Invoice" and claims nothing.
 *   3. sanitize() cleans the page (ZRCPT_Sanitize) every time it is written.
 *
 * The labels are the business's where it wrote its own (filter zrcpt_receipt_section_text). Nothing here needs
 * WordPress, so each part has a unit test.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Finalize {

	/* ── The marks around each section ── */
	const FS_GALLERY_START = '<!--ZRCPT:FS_GALLERY:START-->';
	const FS_GALLERY_END   = '<!--ZRCPT:FS_GALLERY:END-->';
	const BEFORE_START     = '<!--ZRCPT:BEFORE:START-->';
	const BEFORE_END       = '<!--ZRCPT:BEFORE:END-->';
	const PAID_INV_START   = '<!--ZRCPT:PAID_INV:START-->';
	const PAID_INV_END     = '<!--ZRCPT:PAID_INV:END-->';

	/** What its sections are called, and their background, until the business writes its own. */
	const LABELS = array(
		'after_heading'          => 'After the work',
		'fullsize_gallery_label' => 'Photos (full size)',
		'before_heading'         => 'Before the work',
		'before_note'            => 'These photos show how it looked before the work.',
		'fullsize_gallery_bg'    => '#f4f4f4',
		'paid_invoice_heading'   => 'Paid Invoice · Payment in Full',
		'unpaid_invoice_heading' => 'Your Invoice',
		'invoice_numbers_label'  => 'Invoice numbers',
		'invoice_number_label'   => 'Invoice number',
		'open_invoice_label'     => 'Open invoice online',
		'scan_invoice_label'     => 'Scan to open your invoice',
	);

	/**
	 * Put the invoice panel and the full-size photos at the end of the page, in place of any that are there.
	 *
	 * @param string $html The page.
	 * @param array  $ctx  {
	 *   @type string[] $photo_urls       The photos, in order.
	 *   @type string[] $before_urls      Photos of how it looked before the work, in order. Usually none.
	 *   @type string   $invoice_url      The invoice's customer link (it can have a #/link/ part).
	 *   @type string[] $invoice_numbers  The invoice numbers to show.
	 *   @type array    $payment_sources  What the billing system says of each invoice (see resolve_payment()).
	 * }
	 * @return string
	 */
	public static function finalize_html( string $html, array $ctx ): string {
		$html = self::strip_section( $html, self::FS_GALLERY_START, self::FS_GALLERY_END );
		$html = self::strip_section( $html, self::BEFORE_START, self::BEFORE_END );
		$html = self::strip_section( $html, self::PAID_INV_START, self::PAID_INV_END );

		$paid    = self::build_paid_panel( $ctx );
		$before  = self::build_before_gallery( (array) ( $ctx['before_urls'] ?? array() ), $ctx );
		$gallery = self::build_fullsize_gallery( (array) ( $ctx['photo_urls'] ?? array() ), $ctx, '' !== $before );

		$append = $paid . $before . $gallery;
		if ( '' === $append ) {
			return $html;
		}
		return self::insert_before_body_close( $html, $append );
	}

	/**
	 * The page with other full-size photos, everything else as it is: after a photo was removed or moved.
	 *
	 * @param string   $html       The stored page.
	 * @param string[] $photo_urls The photos, in order.
	 * @return string
	 */
	public static function refresh_fullsize_gallery( string $html, array $photo_urls ): string {
		$html    = self::strip_section( $html, self::FS_GALLERY_START, self::FS_GALLERY_END );
		$gallery = self::build_fullsize_gallery( $photo_urls, array(), false !== strpos( $html, self::BEFORE_START ) );
		if ( '' === $gallery ) {
			return $html;
		}
		return self::insert_before_body_close( $html, $gallery );
	}

	/* ───────────────────────────── Sections ──────────────────────────────── */

	/**
	 * The full-size photos, one a row. '' without photos. On a receipt with photos of before the work they are headed as
	 * those of after it.
	 */
	public static function build_fullsize_gallery( array $photo_urls, array $ctx = array(), bool $after = false ): string {
		$label = $after ? self::section_text( 'after_heading', $ctx ) : self::section_text( 'fullsize_gallery_label', $ctx );
		$body  = self::gallery( $photo_urls, $label, '', 'zrcpt-fs-gallery', 'zrcpt-fs-item', 'width:100%;height:auto;display:block;margin:0 auto;', $ctx );
		return '' === $body ? '' : self::FS_GALLERY_START . $body . self::FS_GALLERY_END;
	}

	/** The photos of how it looked before the work, one a row, each with a frame that sets it apart. '' without photos. */
	public static function build_before_gallery( array $photo_urls, array $ctx = array() ): string {
		$body = self::gallery(
			$photo_urls,
			self::section_text( 'before_heading', $ctx ),
			self::section_text( 'before_note', $ctx ),
			'zrcpt-before-fs',
			'zrcpt-before-fs-item',
			'width:100%;height:auto;display:block;margin:0 auto;box-sizing:border-box;border:3px solid #9a6700;',
			$ctx
		);
		return '' === $body ? '' : self::BEFORE_START . $body . self::BEFORE_END;
	}

	private static function gallery( array $photo_urls, string $label, string $note, string $class, string $item, string $style, array $ctx ): string {
		$items = '';
		foreach ( $photo_urls as $u ) {
			$eu = self::esc_url( (string) $u );
			if ( '' === $eu ) {
				continue; // no web address
			}
			$items .= '<div class="' . $item . '" style="margin:0 0 12px;">'
				. '<img src="' . $eu . '" alt="" loading="lazy" style="' . $style . '" />'
				. '</div>';
		}
		if ( '' === $items ) {
			return '';
		}
		$bg = self::section_text( 'fullsize_gallery_bg', $ctx );

		return '<section class="' . $class . '" style="background:' . self::esc_attr( $bg ) . ';padding:20px;margin-top:24px;">'
			. '<h2 style="font-size:15px;margin:0 0 12px;text-align:center;">' . self::esc_html( $label ) . '</h2>'
			. ( '' !== $note ? '<p style="font-size:13px;margin:0 0 12px;text-align:center;">' . self::esc_html( $note ) . '</p>' : '' )
			. $items
			. '</section>';
	}

	/**
	 * The invoice panel: its heading (paid or not, claim_paid()), the invoice's number, and its link as text, as a
	 * button, and as a QR code, so a printed receipt still leads to the invoice.
	 */
	public static function build_paid_panel( array $ctx ): string {
		$link    = trim( (string) ( $ctx['invoice_url'] ?? '' ) );
		$numbers = array();
		foreach ( (array) ( $ctx['invoice_numbers'] ?? array() ) as $n ) {
			$n = trim( (string) $n );
			if ( '' !== $n ) {
				$numbers[] = $n;
			}
		}
		$numbers = array_values( array_unique( $numbers ) );

		// Nothing to show without a link or a number. An address of the billing system's staff view (#/invoice/) opens
		// for no customer: it is no link.
		$has_link = ( '' !== $link && false === stripos( $link, '#/invoice/' ) );
		if ( ! $has_link && empty( $numbers ) ) {
			return '';
		}

		$claim_paid = self::claim_paid( $ctx );

		$heading = $claim_paid
			? self::section_text( 'paid_invoice_heading', $ctx )
			: self::section_text( 'unpaid_invoice_heading', $ctx );

		$body = '<h2 style="font-size:16px;margin:0 0 10px;">' . self::esc_html( $heading ) . '</h2>';

		if ( ! empty( $numbers ) ) {
			$label = ( count( $numbers ) > 1 )
				? self::section_text( 'invoice_numbers_label', $ctx )
				: self::section_text( 'invoice_number_label', $ctx );
			$body .= '<p style="margin:0 0 8px;">' . self::esc_html( $label ) . ': '
				. self::esc_html( implode( ', ', $numbers ) ) . '</p>';
		}

		if ( $has_link ) {
			// Through esc_attr(), not esc_url(): the customer link works only with its #/link/ part.
			$href = self::esc_attr( $link );
			$open = self::section_text( 'open_invoice_label', $ctx );
			$body .= '<p style="margin:0 0 6px;word-break:break-all;font-size:12px;color:#555;">' . self::esc_html( $link ) . '</p>';
			$body .= '<p style="margin:0;"><a href="' . $href . '" target="_blank" rel="noopener nofollow" '
				. 'style="display:inline-block;padding:8px 14px;background:' . self::brand_hex() . ';color:#fff;text-decoration:none;border-radius:4px;">'
				. self::esc_html( $open ) . '</a></p>';
			// The same link as a code to scan, for paper. An address too long for a code has none.
			$scan = self::section_text( 'scan_invoice_label', $ctx );
			$code = class_exists( 'ZRCPT_QR' ) ? ZRCPT_QR::svg( $link, 132, $scan ) : '';
			$body .= '' !== $code ? '<div class="zrcpt-invoice-code" style="margin:14px 0 0;">' . $code . '<p style="margin:4px 0 0;font-size:12px;color:#555;">' . self::esc_html( $scan ) . '</p></div>' : '';
		}

		return self::PAID_INV_START
			. '<section class="zrcpt-paid-panel" style="border:1px solid #ddd;border-radius:6px;padding:16px;margin-top:24px;">'
			. $body
			. '</section>'
			. self::PAID_INV_END;
	}

	/* ─────────────────────── Payment-claim resolution ────────────────────── */

	/**
	 * May the panel say that the invoices are paid? Only when resolve_payment() says so and the platform's check of money
	 * claims (ZDZ_Answer_Authority::payment_claimed()) agrees with the amounts. Without that check: no.
	 */
	public static function claim_paid( array $ctx ): bool {
		$sources = (array) ( $ctx['payment_sources'] ?? array() );
		if ( empty( $sources ) ) {
			return false;
		}
		$pay = self::resolve_payment( $sources );

		$amount_due  = 0.0;
		$amount_paid = 0.0;
		$have_amounts = false;
		foreach ( $sources as $s ) {
			if ( isset( $s['amount'] ) && is_numeric( $s['amount'] ) ) {
				$amount_due += (float) $s['amount'];
				$have_amounts = true;
			}
			if ( isset( $s['paid'] ) && is_numeric( $s['paid'] ) ) {
				$amount_paid += (float) $s['paid'];
			}
		}

		$claim_ctx = array(
			'sor_outcomes' => $pay['paid'] ? array( 'paid' ) : array(),
			'sor_backed'   => ( $pay['paid'] && $have_amounts ),
		);
		if ( $have_amounts ) {
			$claim_ctx['amount_paid'] = $amount_paid;
			$claim_ctx['amount_due']  = $amount_due;
		}

		if ( class_exists( 'ZDZ_Answer_Authority' ) && method_exists( 'ZDZ_Answer_Authority', 'payment_claimed' ) ) {
			return (bool) ZDZ_Answer_Authority::payment_claimed( $claim_ctx );
		}
		return false;
	}

	/**
	 * What the billing system's answers come to: paid only when there is at least one and every one is paid. An invoice
	 * without a status is not, and neither is a void one, though nothing is owed on it.
	 *
	 * @param array $sources Each: ['status'=>string, 'amount'=>?float,
	 *                        'outstanding'=>?float, 'paid'=>?float, 'number'=>?string].
	 * @return array{resolved:bool,paid:bool,source_count:int}
	 */
	public static function resolve_payment( array $sources ): array {
		$paid_states = self::paid_status_set();
		$void_states = self::void_status_set();

		$any_resolved = false;
		$all_paid     = true;

		foreach ( $sources as $s ) {
			$status = strtolower( trim( (string) ( $s['status'] ?? '' ) ) );
			if ( '' === $status ) {
				$all_paid = false;
				continue;
			}
			$any_resolved = true;

			$is_void = in_array( $status, $void_states, true );
			// Nothing owed on an amount, and no word for "paid": taken for a void one.
			if ( ! $is_void
				&& isset( $s['outstanding'], $s['amount'] )
				&& is_numeric( $s['outstanding'] ) && is_numeric( $s['amount'] )
				&& (float) $s['amount'] > 0.0
				&& 0.0 === (float) $s['outstanding']
				&& ! in_array( $status, $paid_states, true ) ) {
				$is_void = true;
			}

			$is_paid = in_array( $status, $paid_states, true ) && ! $is_void;
			if ( ! $is_paid ) {
				$all_paid = false;
			}
		}

		return array(
			'resolved'     => $any_resolved,
			'paid'         => ( $any_resolved && $all_paid ),
			'source_count' => count( $sources ),
		);
	}

	/**
	 * The billing system's words for "paid": the site's one list of them (ZDZ_Compensation::paid_words()), which the
	 * filter `zrcpt_payment_paid_statuses` can change.
	 */
	public static function paid_status_set(): array {
		$default = method_exists( 'ZDZ_Compensation', 'paid_words' ) ? ZDZ_Compensation::paid_words() : array( 'paid', 'autopaid', 'auto-paid' );
		if ( function_exists( 'apply_filters' ) ) {
			$v = apply_filters( 'zrcpt_payment_paid_statuses', $default );
			if ( is_array( $v ) && ! empty( $v ) ) {
				return array_values( array_map( static function ( $s ) {
					return strtolower( trim( (string) $s ) );
				}, $v ) );
			}
		}
		return $default;
	}

	/** The billing system's words for a void invoice (filter `zrcpt_payment_void_statuses`). */
	public static function void_status_set(): array {
		$default = array( 'void', 'voided' );
		if ( function_exists( 'apply_filters' ) ) {
			$v = apply_filters( 'zrcpt_payment_void_statuses', $default );
			if ( is_array( $v ) && ! empty( $v ) ) {
				return array_values( array_map( static function ( $s ) {
					return strtolower( trim( (string) $s ) );
				}, $v ) );
			}
		}
		return $default;
	}

	/* ─────────────────────────── Sanitizing ─────────────────────────── */

	/**
	 * Clean a page before it is stored (ZRCPT_Sanitize::clean()). The marks around its sections are comments, which
	 * the sanitizer takes out: they are carried through as text. A clean page does not change.
	 */
	public static function sanitize( string $html ): string {
		if ( '' === $html ) {
			return $html;
		}
		$sent = array(
			'%%ZRCPT_FSG_S%%' => self::FS_GALLERY_START,
			'%%ZRCPT_FSG_E%%' => self::FS_GALLERY_END,
			'%%ZRCPT_BEF_S%%' => self::BEFORE_START,
			'%%ZRCPT_BEF_E%%' => self::BEFORE_END,
			'%%ZRCPT_PIV_S%%' => self::PAID_INV_START,
			'%%ZRCPT_PIV_E%%' => self::PAID_INV_END,
		);
		foreach ( $sent as $ph => $orig ) {
			$html = str_replace( $orig, $ph, $html );
		}
		$html = ZRCPT_Sanitize::clean( $html );
		return strtr( $html, $sent );
	}

	/* ────────────────────────────── Internals ────────────────────────────── */

	/** The page without anything between these two marks, and without the marks. */
	private static function strip_section( string $html, string $start, string $end ): string {
		$pattern = '/' . preg_quote( $start, '/' ) . '.*?' . preg_quote( $end, '/' ) . '/s';
		$out = preg_replace( $pattern, '', $html );
		return is_string( $out ) ? $out : $html;
	}

	/** The page with $append before its first </body>, else at the end. */
	private static function insert_before_body_close( string $html, string $append ): string {
		$pos = stripos( $html, '</body>' );
		if ( false !== $pos ) {
			return substr( $html, 0, $pos ) . $append . substr( $html, $pos );
		}
		return $html . $append;
	}

	/** One label or colour of a section, through the filter `zrcpt_receipt_section_text`. */
	private static function section_text( string $key, array $ctx = array() ): string {
		$default = self::LABELS[ $key ];
		if ( function_exists( 'apply_filters' ) ) {
			$v = apply_filters( 'zrcpt_receipt_section_text', $default, $key, $ctx );
			if ( is_string( $v ) && '' !== $v ) {
				return $v;
			}
		}
		return $default;
	}

	private static function esc_url( string $u ): string {
		$u = trim( $u );
		if ( '' === $u ) {
			return '';
		}
		if ( function_exists( 'esc_url' ) ) {
			return (string) esc_url( $u );
		}
		// Without WordPress (unit tests): a web address, with what would end an attribute encoded.
		if ( ! preg_match( '#^https?://#i', $u ) ) {
			return '';
		}
		return str_replace( array( '"', "'", '<', '>', ' ' ), array( '%22', '%27', '%3C', '%3E', '%20' ), $u );
	}

	private static function esc_attr( string $s ): string {
		if ( function_exists( 'esc_attr' ) ) {
			return (string) esc_attr( $s );
		}
		return str_replace(
			array( '&', '"', "'", '<', '>' ),
			array( '&amp;', '&quot;', '&#039;', '&lt;', '&gt;' ),
			$s
		);
	}

	/** The business's brand colour for a mail button (Business Profile → Brand, step 600), else Zorderz' own. */
	private static function brand_hex(): string {
		$v = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.ramp.600', '#433FBD' ) : '#433FBD';
		return preg_match( '/^#[0-9A-Fa-f]{6}$/', $v ) ? $v : '#433FBD';
	}

	private static function esc_html( string $s ): string {
		if ( function_exists( 'esc_html' ) ) {
			return (string) esc_html( $s );
		}
		return str_replace(
			array( '&', '"', "'", '<', '>' ),
			array( '&amp;', '&quot;', '&#039;', '&lt;', '&gt;' ),
			$s
		);
	}
}
