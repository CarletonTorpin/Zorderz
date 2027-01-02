<?php
/**
 * ZEST_Doc_Renderer: estimates and invoices as a page to print, and the staff page that lists them.
 *
 * One renderer for both. It takes a NORMALIZED document array and gives a printable HTML
 * page: the logo and the ways to pay at the top left, the business at the top right, a
 * Description/Rate/Qty/Line Total table with the text under each name, the totals
 * ("Estimate Total (GBP)" on an estimate; Total, Amount Paid and "Amount Due (GBP)" on an
 * invoice, in the business's currency and number format), Notes and Terms.
 *
 * The header comes from ZDZ_Business_Profile. render_html() reads nothing from the site
 * but that, so it can be tested alone; from_estimate_row(), import_estimate() and the
 * invoice methods stand between it and the app's tables.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-paper-words.php';
require_once __DIR__ . '/class-zest-invoice-numbers.php';

class ZEST_Doc_Renderer {

	/** The ways to pay a printed document names at its top, as the business lists them. */
	const PAY_NAMES_OPT = 'zest_paper_pay_names';
	/** In how many days an invoice made from an estimate is due (0: at once); 30 until the business says. */
	const DUE_DAYS_OPT = 'zest_invoice_due_days';
	/** Which paper the usual terms (zest_default_terms) stand on: 'all' (the default) or 'desk', the Document desk's only. */
	const TERMS_FOR_OPT = 'zest_usual_terms_for';

	/* ────────────────────────────── helpers ─────────────────────────────── */

	private static function e( $s ) {
		return function_exists( 'esc_html' )
			? esc_html( (string) $s )
			: htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/** An amount as the business writes money, for a sentence. */
	public static function amount( float $v ): string {
		return html_entity_decode( strip_tags( (string) self::money( $v ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Money as billing paperwork prints it: "$1,080.00", "−$175.00", or ($signed false) "1,080.00"; the business's sign and
	 * number format ("€1.080,00"), and no cents in a currency that has none.
	 */
	private static function money( $v, $signed = true ) {
		$v     = (float) $v;
		$minus = $v < 0 ? "\u{2212}" : ''; // U+2212 MINUS SIGN, as printed paperwork has it
		if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
			return $minus . ( $signed ? '$' : '' ) . number_format( abs( $v ), 2 );
		}
		$places = method_exists( 'ZDZ_Business_Profile', 'money_places' ) ? ZDZ_Business_Profile::money_places() : 2;
		return $minus . ( $signed ? ZDZ_Business_Profile::sign() : '' ) . ZDZ_Business_Profile::number( abs( $v ), $places );
	}

	/** The currency beside a total: " (GBP)", as the Document desk's paper has it; '' when the business names none. */
	private static function currency() {
		$code = class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', '' ) ) ) : 'USD';
		return '' !== $code ? ' (' . $code . ')' : '';
	}

	/** A plain number in the business's number format, with no more decimals than it has: "1.5", "1,5", "1,200". */
	private static function plain( $n, $places ) {
		$n    = round( (float) $n, $places );
		$text = rtrim( rtrim( number_format( $n, $places, '.', '' ), '0' ), '.' );
		$has  = false === strpos( $text, '.' ) ? 0 : strlen( $text ) - strpos( $text, '.' ) - 1;
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $n, $has ) : number_format( $n, $has );
	}

	/** A quantity, with every decimal its line's amount was worked out with (four at most). */
	private static function qty( $q ) {
		return self::plain( $q, 4 );
	}

	/** An amount rounded as the business's currency is paid. */
	private static function round_money( $v ) {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'round_money' ) ? (float) ZDZ_Business_Profile::round_money( $v ) : round( (float) $v, 2 );
	}

	/**
	 * One line's amount: price x quantity, rounded by itself, half up, as the Document desk and the billing system do it (with
	 * the desk's own exact arithmetic where the figures are its kind), so a paper's total is the sum of the lines above it.
	 */
	public static function line_amount( $rate, $qty ) {
		$cents = round( (float) $rate * 100 );
		if ( class_exists( 'ZEST_Docs_Gate' ) && (float) $qty >= 0 && abs( (float) $rate * 100 - $cents ) < 0.000001 ) {
			$exact = ZEST_Docs_Gate::line_cents( number_format( (float) $qty, 4, '.', '' ), (int) $cents );
			if ( null !== $exact && abs( (float) $qty - round( (float) $qty, 4 ) ) < 0.0000001 ) {
				return $exact / 100;
			}
		}
		return self::round_money( (float) $rate * (float) $qty );
	}

	/** Infer a line's kind when the stored line does not carry one. */
	private static function line_kind( array $li ) {
		if ( ! empty( $li['kind'] ) ) {
			return (string) $li['kind'];
		}
		$desc = strtolower( trim( (string) ( $li['description'] ?? '' ) ) );
		$id   = strtolower( (string) ( $li['id'] ?? '' ) );
		$price = (float) ( $li['unit_price'] ?? $li['rate'] ?? 0 );
		if ( 'location' === $id || strpos( $desc, 'location' ) === 0 ) {
			return 'context';
		}
		if ( abs( $price ) < 0.005 && ( preg_match( '/^tax(?:es)?\b/', $desc ) || ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_metadata_line( $desc, $price ) ) ) ) {
			return 'context';   // a line that only says something, "tax included" or one of the business's own
		}
		if ( strpos( $desc, 'discount' ) === 0 || $price < 0 ) {
			return 'discount';
		}
		return 'item';
	}

	/** Normalize a raw items array: fill kind, rate, line_total. */
	public static function normalize_items( array $items ) {
		$out = array();
		foreach ( $items as $li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			$rate = (float) ( $li['unit_price'] ?? $li['rate'] ?? 0 );
			$q    = (float) ( $li['quantity'] ?? $li['qty'] ?? 1 );
			$lt   = self::amount_of( $li );
			$sub  = (string) ( $li['sub_description'] ?? $li['sub'] ?? '' );
			if ( '' === $sub && ! empty( $li['attribution'] ) ) {
				$sub = (string) $li['attribution'];
			}
			$out[] = array(
				'kind'        => self::line_kind( $li ),
				'description' => (string) ( $li['description'] ?? '' ),
				'sub'         => $sub,
				'rate'        => $rate,
				'qty'         => $q,
				'line_total'  => $lt,
			);
		}
		return $out;
	}

	/** A raw line's amount: the one it states (an imported document's lot, say), else price x quantity; each rounded by itself. */
	private static function amount_of( array $li ) {
		return array_key_exists( 'line_total', $li )
			? self::round_money( $li['line_total'] )
			: self::line_amount( (float) ( $li['unit_price'] ?? $li['rate'] ?? 0 ), (float) ( $li['quantity'] ?? $li['qty'] ?? 1 ) );
	}

	/** The single totals engine: subtotal (the rounded lines added up), header discount, tax/shipping, total. */
	public static function compute_totals( array $items, $discount_type = 'none', $discount_value = 0, $tax = 0, $shipping = 0 ) {
		$subtotal = 0.0;
		foreach ( $items as $li ) {
			$subtotal += is_array( $li ) ? self::amount_of( $li ) : 0.0;
		}
		$subtotal = self::round_money( $subtotal );
		$discount_amount = 0.0;
		$discount_label  = '';
		if ( 'percent' === $discount_type && (float) $discount_value > 0 ) {
			$discount_amount = self::round_money( $subtotal * ( (float) $discount_value / 100 ) );
			$discount_label  = self::plain( $discount_value, 2 ) . '% ' . ZEST_Paper_Words::say( 'discount' );
		} elseif ( 'amount' === $discount_type && (float) $discount_value != 0 ) {
			$discount_amount = (float) $discount_value;
			$discount_label  = ZEST_Paper_Words::say( 'discount' );
		}
		$total = round( $subtotal - $discount_amount + (float) $tax + (float) $shipping, 2 );
		return array(
			'subtotal'        => $subtotal,
			'discount_label'  => $discount_label,
			'discount_amount' => $discount_amount,
			'tax'             => (float) $tax,
			'shipping'        => (float) $shipping,
			'total'           => $total,
		);
	}

	/** What an estimate's own paper comes to: the total render_estimate() prints for this row. */
	public static function row_total( array $r ): float {
		$d = self::from_estimate_row( $r );
		$t = self::compute_totals( self::normalize_items( $d['items'] ), $d['discount_type'], $d['discount_value'], $d['tax'], $d['shipping'] );
		return round( (float) $t['total'], 2 );
	}

	/* ─────────────────────────── company header ─────────────────────────── */

	/** The business as the head of a paper, from the Business Profile: `numbers` are the registration numbers its paper carries. What is empty is left out. */
	public static function company_block() {
		$name = 'Company';
		$phone = '';
		$addr_lines = array();
		$tagline = '';
		$logo_html = '';
		$numbers = class_exists( 'ZDZ_Business_Profile_Paper' ) ? ZDZ_Business_Profile_Paper::registration_lines() : array();
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$name    = (string) ZDZ_Business_Profile::name();
			$phone   = (string) ZDZ_Business_Profile::get( 'contact.phone', '' );
			$tagline = (string) ZDZ_Business_Profile::get( 'identity.tagline', '' );
			$addr    = (array) ZDZ_Business_Profile::get( 'contact.address', array() );
			$street  = trim( (string) ( $addr['street'] ?? $addr['line1'] ?? '' ) );
			$city    = trim( (string) ( $addr['city'] ?? $addr['locality'] ?? '' ) );
			$state   = trim( (string) ( $addr['state'] ?? $addr['region'] ?? '' ) );
			$zip     = trim( (string) ( $addr['postal'] ?? $addr['zip'] ?? $addr['postcode'] ?? $addr['postal_code'] ?? '' ) );
			if ( '' !== $street ) {
				$addr_lines[] = $street;
			}
			$cityline = trim( $city . ( '' !== $state ? ', ' . $state : '' ) . ( '' !== $zip ? '  ' . $zip : '' ), ' ,' );
			if ( '' !== $cityline ) {
				$addr_lines[] = $cityline;
			}
			if ( empty( $addr_lines ) ) {
				$al = (string) ZDZ_Business_Profile::address_line();
				if ( '' !== $al ) {
					$addr_lines[] = $al;
				}
			}
			if ( is_callable( array( 'ZDZ_Business_Profile', 'logo_html' ) ) ) {
				// White document background → 'light' background → dark-ink logo.
				$logo_html = (string) ZDZ_Business_Profile::logo_html( 'wide', 'light', 46 );
			}
		}
		/**
		 * The ways to pay named at the top of a printed document.
		 *
		 * @param string[] $labels The business's own list (pay_names()), else the names of its "How to pay" rows; none until
		 *                         it has some.
		 */
		$pay = apply_filters( 'zdz_doc_payment_methods', self::pay_names() );
		return array(
			'name'       => $name,
			'phone'      => $phone,
			'addr_lines' => $addr_lines,
			'numbers'    => $numbers,
			'tagline'    => $tagline,
			'logo_html'  => $logo_html,
			'payment'    => is_array( $pay ) ? $pay : array(),
		);
	}

	/* ─────────────────────────── the renderer ───────────────────────────── */

	/**
	 * Render a normalized document to a full, printable HTML page.
	 *
	 * $doc keys: kind ('estimate'|'invoice'), number, date, due_date, reference,
	 * customer{lines:[]}, items[], discount_type, discount_value, tax, shipping,
	 * amount_paid, notes, terms, company{} (optional; defaults to company_block()).
	 */
	public static function render_html( array $doc ) {
		$kind    = ( ( $doc['kind'] ?? 'estimate' ) === 'invoice' ) ? 'invoice' : 'estimate';
		$company = $doc['company'] ?? ( function_exists( 'add_filter' ) ? self::company_block() : array( 'name' => 'Company', 'payment' => array() ) );
		$items   = self::normalize_items( $doc['items'] ?? array() );
		$t       = self::compute_totals( $items, $doc['discount_type'] ?? 'none', $doc['discount_value'] ?? 0, $doc['tax'] ?? 0, $doc['shipping'] ?? 0 );

		$w = static function ( string $key ): string { return self::e( ZEST_Paper_Words::say( $key ) ); };

		// ── company header ──
		$logo = ! empty( $company['logo_html'] )
			? $company['logo_html']
			: '<span class="word">' . self::e( $company['name'] ?? 'Company' ) . '</span>';
		$tagline = ! empty( $company['tagline'] ) ? '<div class="tagline">' . self::e( $company['tagline'] ) . '</div>' : '';
		$pills = '';
		foreach ( (array) ( $company['payment'] ?? array() ) as $p ) {
			$pills .= '<span class="pill">' . self::e( $p ) . '</span> ';
		}
		$pay_row = $pills ? '<div class="pay"><b>' . $w( 'ways_to_pay' ) . ':</b> ' . $pills . '</div>' : '';
		$co_addr = '';
		foreach ( array_merge( (array) ( $company['addr_lines'] ?? array() ), (array) ( $company['numbers'] ?? array() ) ) as $l ) {
			$co_addr .= '<br>' . self::e( $l );
		}
		$co_phone = ! empty( $company['phone'] ) ? '<br>' . self::e( $company['phone'] ) : '';

		// ── meta columns ──
		$cust_lines = '';
		foreach ( (array) ( $doc['customer']['lines'] ?? array() ) as $l ) {
			if ( '' !== trim( (string) $l ) ) {
				$cust_lines .= self::e( $l ) . '<br>';
			}
		}
		$ref = (string) ( $doc['reference'] ?? '' );
		if ( 'estimate' === $kind ) {
			$col3 = self::lab( ZEST_Paper_Words::say( 'estimate_number' ) ) . self::val( $doc['number'] ?? '' );
			if ( '' !== $ref ) {
				$col3 .= '<div class="gap"></div>' . self::lab( ZEST_Paper_Words::say( 'reference' ) ) . self::val( $ref );
			}
			$meta = '<div class="col"><div class="lab">' . $w( 'prepared_for' ) . '</div><div class="val">' . $cust_lines . '</div></div>'
				. '<div class="col">' . self::lab( ZEST_Paper_Words::say( 'estimate_date' ) ) . self::val( $doc['date'] ?? '' ) . '</div>'
				. '<div class="col">' . $col3 . '</div>';
		} else {
			$col2 = self::lab( ZEST_Paper_Words::say( 'date_of_issue' ) ) . self::val( $doc['date'] ?? '' )
				. '<div class="gap"></div>' . self::lab( ZEST_Paper_Words::say( 'due_date' ) ) . self::val( $doc['due_date'] ?? '' );
			$col3 = self::lab( ZEST_Paper_Words::say( 'invoice_number' ) ) . self::val( $doc['number'] ?? '' )
				. '<div class="gap"></div>' . self::lab( ZEST_Paper_Words::say( 'reference' ) ) . self::val( '' !== $ref ? $ref : ' ' );
			$paid = (float) ( $doc['amount_paid'] ?? 0 );
			$due  = max( 0, $t['total'] - $paid );
			$col4 = '<div class="lab">' . $w( 'amount_due' ) . self::currency() . '</div><div class="bigdue">' . self::money( $due ) . '</div>';
			$meta = '<div class="col"><div class="lab">' . $w( 'billed_to' ) . '</div><div class="val">' . $cust_lines . '</div></div>'
				. '<div class="col">' . $col2 . '</div>'
				. '<div class="col">' . $col3 . '</div>'
				. '<div class="col amt">' . $col4 . '</div>';
		}

		// ── line rows ──
		$rows = '';
		foreach ( $items as $li ) {
			$sub = '' !== $li['sub'] ? '<div class="isub">' . self::e( $li['sub'] ) . '</div>' : '';
			$rows .= '<tr><td class="desc"><div class="iname">' . self::e( $li['description'] ) . '</div>' . $sub . '</td>'
				. '<td>' . self::money( $li['rate'] ) . '</td>'
				. '<td>' . self::qty( $li['qty'] ) . '</td>'
				. '<td>' . self::money( $li['line_total'] ) . '</td></tr>';
		}

		// ── totals ──
		$tr = '<div class="row"><span class="l">' . $w( 'subtotal' ) . '</span><span class="r">' . self::money( $t['subtotal'], false ) . '</span></div>';
		if ( '' !== $t['discount_label'] ) {
			$tr .= '<div class="row"><span class="l">' . self::e( $t['discount_label'] ) . '</span><span class="r">' . self::money( -abs( $t['discount_amount'] ), false ) . '</span></div>';
		}
		if ( (float) $t['shipping'] != 0 ) {
			$tr .= '<div class="row"><span class="l">' . $w( 'shipping' ) . '</span><span class="r">' . self::money( $t['shipping'], false ) . '</span></div>';
		}
		$taxes = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::rows( array_filter( (array) ( $doc['items'] ?? array() ), 'is_array' ), (string) ( $doc['discount_type'] ?? 'none' ), (float) ( $doc['discount_value'] ?? 0 ) ) : array( 'rows' => array(), 'added' => 0 );
		if ( $taxes['rows'] && $taxes['added'] === (int) round( $t['tax'] * 100 ) ) {   // a line for each tax, where they are the tax of this document
			foreach ( $taxes['rows'] as $r ) {
				$tr .= '<div class="row"><span class="l">' . self::e( ZEST_Tax::label( $r, self::money( $r['net'] / 100, false ) ) ) . '</span><span class="r">' . self::money( $r['tax'] / 100, false ) . '</span></div>';
			}
		} else {
			$tr .= '<div class="row"><span class="l">' . $w( 'tax' ) . '</span><span class="r">' . self::money( $t['tax'], false ) . '</span></div>';
		}
		if ( 'estimate' === $kind ) {
			$tr .= '<div class="row grand"><span class="l">' . $w( 'estimate_total' ) . self::currency() . '</span><span class="r">' . self::money( $t['total'] ) . '</span></div>';
		} else {
			$paid = (float) ( $doc['amount_paid'] ?? 0 );
			$tr  .= '<div class="row grand"><span class="l">' . $w( 'total' ) . '</span><span class="r">' . self::money( $t['total'], false ) . '</span></div>';
			$tr  .= '<div class="row"><span class="l">' . $w( 'amount_paid' ) . '</span><span class="r">' . self::money( $paid, false ) . '</span></div>';
			$tr  .= '<div class="row grand"><span class="l">' . $w( 'amount_due' ) . self::currency() . '</span><span class="r">' . self::money( max( 0, $t['total'] - $paid ) ) . '</span></div>';
		}

		// ── notes / terms ──
		$tail = '';
		$notes = self::for_customer( $doc['notes'] ?? '' );
		if ( '' !== $notes ) {
			$tail .= '<div class="section"><div class="lab">' . $w( 'notes' ) . '</div><p>' . self::e( $notes ) . '</p></div>';
		}
		if ( ! empty( $doc['terms'] ) ) {
			$tail .= '<div class="section"><div class="lab">' . $w( 'terms' ) . '</div><p>' . self::e( $doc['terms'] ) . '</p></div>';
		}

		$title = $w( $kind ) . ' ' . self::e( $doc['number'] ?? '' );
		$css   = self::css();

		return '<!DOCTYPE html><html lang="' . self::e( ZEST_Paper_Words::lang() ) . '"><head><meta charset="utf-8"><title>' . $title . '</title><style>' . $css . '</style></head><body>'
			. '<button class="printbtn" onclick="window.print()">' . $w( 'print' ) . '</button>'
			. '<div class="page"><div class="top"><div><div class="logo-row">' . $logo . '</div>' . $tagline . $pay_row . '</div>'
			. '<div class="co"><div class="cn">' . self::e( $company['name'] ?? '' ) . '</div>' . $co_phone . $co_addr . '</div></div>'
			. '<div class="meta">' . $meta . '</div>'
			. '<table class="items"><thead><tr><th class="desc">' . $w( 'description' ) . '</th><th>' . $w( 'rate' ) . '</th><th>' . $w( 'qty' ) . '</th><th>' . $w( 'line_total' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
			. '<div class="totals">' . $tr . '</div>' . $tail
			. '</div></body></html>';
	}

	/**
	 * The same paper as plain words, each as it prints: what ZEST_Desk_Pdf::make() draws. $doc as render_html() takes it.
	 */
	public static function sheet( array $doc ): array {
		$say     = array( 'ZEST_Paper_Words', 'say' );
		$inv     = 'invoice' === ( $doc['kind'] ?? 'estimate' );
		$company = $doc['company'] ?? self::company_block();
		$items   = self::normalize_items( $doc['items'] ?? array() );
		$t       = self::compute_totals( $items, $doc['discount_type'] ?? 'none', $doc['discount_value'] ?? 0, $doc['tax'] ?? 0, $doc['shipping'] ?? 0 );
		$totals  = array( array( $say( 'subtotal' ), self::money( $t['subtotal'], false ), false ) );
		if ( '' !== $t['discount_label'] ) {
			$totals[] = array( $t['discount_label'], self::money( -abs( $t['discount_amount'] ), false ), false );
		}
		if ( (float) $t['shipping'] != 0 ) {
			$totals[] = array( $say( 'shipping' ), self::money( $t['shipping'], false ), false );
		}
		$taxes = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::rows( array_filter( (array) ( $doc['items'] ?? array() ), 'is_array' ), (string) ( $doc['discount_type'] ?? 'none' ), (float) ( $doc['discount_value'] ?? 0 ) ) : array( 'rows' => array(), 'added' => 0 );
		if ( $taxes['rows'] && $taxes['added'] === (int) round( $t['tax'] * 100 ) ) {
			foreach ( $taxes['rows'] as $r ) {
				$totals[] = array( ZEST_Tax::label( $r, self::money( $r['net'] / 100, false ) ), self::money( $r['tax'] / 100, false ), false );
			}
		} else {
			$totals[] = array( $say( 'tax' ), self::money( $t['tax'], false ), false );
		}
		$paid = (float) ( $doc['amount_paid'] ?? 0 );
		$big  = array( $say( 'estimate_total' ) . self::currency(), self::money( $t['total'] ) );
		if ( $inv ) {
			$totals[] = array( $say( 'total' ), self::money( $t['total'], false ), true );
			$totals[] = array( $say( 'amount_paid' ), self::money( $paid, false ), false );
			$big      = array( $say( 'amount_due' ) . self::currency(), self::money( max( 0, $t['total'] - $paid ) ) );
		}
		$totals[] = array( $big[0], $big[1], true );
		$dates    = array( array( $inv ? $say( 'date_of_issue' ) : $say( 'estimate_date' ), (string) ( $doc['date'] ?? '' ), false ) );
		if ( $inv && '' !== (string) ( $doc['due_date'] ?? '' ) ) {
			$dates[] = array( $say( 'due_date' ), (string) $doc['due_date'], false );
		}
		$refs = array( array( $inv ? $say( 'invoice_number' ) : $say( 'estimate_number' ), (string) ( $doc['number'] ?? '' ), true ) );
		if ( '' !== (string) ( $doc['reference'] ?? '' ) ) {
			$refs[] = array( $say( 'reference' ), (string) $doc['reference'], false );
		}
		$pay = array_filter( array_map( 'strval', (array) ( $company['payment'] ?? array() ) ), 'strlen' );
		return array(
			'title'       => $say( $inv ? 'invoice' : 'estimate' ) . ' ' . (string) ( $doc['number'] ?? '' ),
			'noun'        => $say( $inv ? 'invoice' : 'estimate' ),
			'number'      => (string) ( $doc['number'] ?? '' ),
			'logo'        => class_exists( 'ZEST_Desk' ) ? ZEST_Desk::logo_file() : '',
			'biz'         => array( 'name' => (string) ( $company['name'] ?? '' ), 'lines' => array_values( array_filter( array_merge( array( (string) ( $company['phone'] ?? '' ) ), (array) ( $company['addr_lines'] ?? array() ), (array) ( $company['numbers'] ?? array() ) ), 'strlen' ) ) ),
			'to_label'    => $inv ? $say( 'billed_to' ) : $say( 'prepared_for' ),
			'to'          => array_values( array_filter( array_map( 'strval', (array) ( $doc['customer']['lines'] ?? array() ) ), 'strlen' ) ),
			'ship_label'  => '',
			'ship'        => array(),
			'dates'       => $dates,
			'refs'        => $refs,
			'big'         => $big,
			'small'       => '',
			'cols'        => array( $say( 'description' ), $say( 'rate' ), $say( 'qty' ), $say( 'line_total' ) ),
			'lines'       => array_map( static function ( $li ) { return array( $li['description'], $li['sub'], self::money( $li['rate'] ), self::qty( $li['qty'] ), self::money( $li['line_total'] ) ); }, $items ),
			'totals'      => $totals,
			'totals_note' => '',
			'approved'    => '',
			'pays_label'  => '',
			'pays'        => array(),
			'balance'     => '',
			'how_label'   => $say( 'ways_to_pay' ),
			'how'         => array_map( static function ( $p ) { return array( $p, '' ); }, array_values( $pay ) ),
			'how_note'    => '',
			'notes_label' => $say( 'notes' ),
			'notes'       => self::for_customer( $doc['notes'] ?? '' ),
			'terms_label' => $say( 'terms' ),
			'terms'       => (string) ( $doc['terms'] ?? '' ),
			'lang'        => ZEST_Paper_Words::lang(),
		);
	}

	/** "Tax number: 000000000", the customer's own under their address, or '' without one. */
	public static function tax_no_line( $no ): string {
		$no = self::clean_tax_no( $no );
		if ( '' === $no ) {
			return '';
		}
		$what = ZEST_Paper_Words::say( 'customer_tax_no' );
		return class_exists( 'ZDZ_Business_Profile_Paper' ) ? ZDZ_Business_Profile_Paper::numbered( $what, $no ) : $what . ': ' . $no;
	}

	/** A customer's tax number as it is kept: one line of at most 60 characters. */
	public static function clean_tax_no( $no ): string {
		$no = is_scalar( $no ) && ! is_bool( $no ) ? trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', (string) $no ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $no, 0, 60 ) : substr( $no, 0, 60 );
	}

	/** The terms of an estimate or invoice whose own are left empty: the business's usual ones, unless it keeps them for the Document desk. */
	public static function usual_terms(): string {
		$own = 'desk' === get_option( self::TERMS_FOR_OPT, 'all' ) ? '' : get_option( 'zest_default_terms', '' );
		/** The terms of a paper that has none of its own; '' prints none. */
		return (string) apply_filters( 'zdz_doc_terms', is_scalar( $own ) ? trim( (string) $own ) : '' );
	}

	/** The notes as the customer reads them: who recorded a yes is for the business (ZEST_Accept_Record::kept_inside()). */
	private static function for_customer( $notes ): string {
		$notes = (string) $notes;
		return class_exists( 'ZEST_Accept_Record' ) ? ZEST_Accept_Record::kept_inside( $notes ) : $notes;
	}

	/** In how many days an invoice made from an estimate is due, when nobody says: the business's number, else 30. */
	public static function due_days(): int {
		$own = get_option( self::DUE_DAYS_OPT, '' );
		$own = is_scalar( $own ) && 1 === preg_match( '/^\d{1,3}\z/', (string) $own ) ? min( 365, (int) $own ) : 30;
		/** In how many days an invoice made from an estimate is due, when nobody says. */
		return max( 0, (int) apply_filters( 'zest_invoice_due_days', $own ) );
	}

	private static function lab( $s ) { return '<div class="lab">' . self::e( $s ) . '</div>'; }
	private static function val( $s ) { return '<div class="val">' . self::e( $s ) . '</div>'; }

	private static function css() {
		return '
*{box-sizing:border-box}
body{font-family:Helvetica,Arial,sans-serif;color:#232a2f;font-size:10.5pt;line-height:1.45;margin:0;background:#f2f4f7}
.page{background:#fff;max-width:820px;margin:24px auto;padding:34px 40px 60px;box-shadow:0 1px 6px rgba(0,0,0,.12)}
.printbtn{position:fixed;top:16px;right:16px;background:#2f6db0;color:#fff;border:0;border-radius:7px;padding:9px 14px;font-size:13px;font-weight:700;cursor:pointer;box-shadow:0 1px 4px rgba(0,0,0,.2)}
.top{display:flex;justify-content:space-between;align-items:flex-start}
.logo-row{display:flex;align-items:center;gap:9px}
.word{font-size:27px;font-weight:800;color:#12233b;letter-spacing:-.3px}
.tagline{font-size:8.5pt;color:#5b6675;margin-top:3px}
.pay{margin-top:9px;font-size:7.5pt;color:#333;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.pay b{font-style:italic;font-weight:700}
.pill{border:1px solid #9aa6b2;border-radius:5px;padding:1px 7px;font-weight:700;font-size:7.5pt;color:#33414d}
.co{text-align:right;font-size:10pt;line-height:1.5}
.co .cn{font-weight:700}
.meta{display:flex;gap:20px;margin-top:30px}
.meta .col{flex:1}
.meta .col.amt{text-align:right}
.gap{height:10px}
.lab{color:#4f7d97;font-size:10pt;margin-bottom:2px}
.val{color:#232a2f;font-size:10pt}
.bigdue{font-size:27px;font-weight:700;color:#232a2f;margin-top:1px}
table.items{width:100%;border-collapse:collapse;margin-top:26px}
table.items thead th{color:#4f7d97;font-weight:400;font-size:10pt;text-align:right;padding:0 0 7px;border-bottom:2px solid #3f7286}
table.items thead th.desc{text-align:left}
table.items tbody td{padding:11px 0;border-bottom:1px solid #e4e6e9;vertical-align:top;text-align:right}
table.items tbody td.desc{text-align:left}
.iname{color:#232a2f}
.isub{color:#5a6470;font-size:9pt;margin-top:1px}
.totals{width:52%;margin-left:auto;margin-top:16px}
.totals .row{display:flex;justify-content:space-between;padding:4px 0}
.totals .row.grand{border-top:1px solid #cfd8dd;margin-top:4px;padding-top:9px}
.totals .row.grand .l{color:#4f7d97}
.section{margin-top:30px}
.section .lab{margin-bottom:3px}
.section p{margin:0;max-width:86%}
@media print{body{background:#fff}.page{box-shadow:none;margin:0;max-width:none;padding:0}.printbtn{display:none}@page{size:' . ( class_exists( 'ZEST_Desk_Pdf' ) && ! ZEST_Desk_Pdf::on_letter() ? 'A4' : 'Letter' ) . ';margin:16mm}}
';
	}

	/* ─────────────────── WordPress glue over zest_estimates ──────────────── */

	/** Build a normalized $doc from a zest_estimates row (array). */
	public static function from_estimate_row( array $r ) {
		$items = json_decode( (string) ( $r['items_json'] ?? '[]' ), true );
		if ( ! is_array( $items ) ) {
			$items = array();
		}
		if ( '' === (string) ( $r['doc_number'] ?? '' ) ) {   // one that was brought in from a finished paper reads as that paper does
			$items = ZEST_Sizes::printed( $items );
		}
		$lines = array();
		$push  = function ( $v ) use ( &$lines ) { $v = trim( (string) $v ); if ( '' !== $v ) { $lines[] = $v; } };
		$push( $r['customer_name'] ?? '' );
		$push( $r['customer_org'] ?? '' );
		$push( $r['customer_street'] ?? '' );
		$push( $r['customer_phone'] ?? '' );
		$city = trim( (string) ( $r['customer_city'] ?? '' ) );
		$st   = trim( (string) ( $r['customer_state'] ?? '' ) );
		$zip  = trim( (string) ( $r['customer_zip'] ?? '' ) );
		$cl   = trim( $city . ( '' !== $st ? ', ' . $st : '' ) . ( '' !== $zip ? '  ' . $zip : '' ), ' ,' );
		$push( $cl );
		$push( self::tax_no_line( $r['customer_tax_no'] ?? '' ) );

		$date = (string) ( $r['doc_date'] ?? '' );
		if ( '' === $date || '0000-00-00' === $date ) {
			$date = substr( (string) ( $r['created_at'] ?? '' ), 0, 10 );
		}
		$date_disp = $date ? date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format( true ) : 'm/d/Y' ), strtotime( $date ) ) : '';

		$terms = (string) ( $r['terms'] ?? '' );
		if ( '' === $terms ) {
			$terms = self::usual_terms();
		}

		return array(
			'kind'           => 'estimate',
			'number'         => (string) ( $r['doc_number'] ?? '' ) ?: (string) ( $r['billing_doc_num'] ?? '' ) ?: (string) ( $r['id'] ?? '' ),
			'date'           => $date_disp,
			'reference'      => (string) ( $r['reference'] ?? '' ),
			'customer'       => array( 'lines' => $lines ),
			'items'          => $items,
			'discount_type'  => (string) ( $r['discount_type'] ?? 'none' ),
			'discount_value' => (float) ( $r['discount_value'] ?? 0 ),
			'tax'            => (float) ( $r['tax_amount'] ?? 0 ),
			'shipping'       => (float) ( $r['shipping_amount'] ?? 0 ),
			'notes'          => (string) ( $r['notes'] ?? '' ),
			'terms'          => $terms,
		);
	}

	/** Render an estimate by id for the person signed in, or '' if not found (a test estimate that is not theirs to see is not). */
	public static function render_estimate( $id ) {
		$row = ZEST_Access::row( (int) $id, (int) get_current_user_id() );
		if ( ! $row ) {
			return '';
		}
		return self::render_html( self::from_estimate_row( $row ) );
	}

	/**
	 * Import a normalized document as an estimate row. Returns the new id (0 on failure).
	 * Its number, date and totals stay as they are given.
	 *
	 * $as: what is known beside the document by whoever brings it in from the billing system, on the row's own columns:
	 * its id, number, customer and status there (billing_*), who made it (created_by) and its status here. A request's
	 * document never carries these.
	 */
	public static function import_estimate( array $doc, array $as = array() ) {
		global $wpdb;
		$cust  = (array) ( $doc['customer'] ?? array() );
		$items = (array) ( $doc['items'] ?? array() );
		$item_count = 0;
		foreach ( self::normalize_items( $items ) as $li ) {
			if ( 'item' === $li['kind'] ) {
				$item_count++;
			}
		}
		$date = (string) ( $doc['date'] ?? '' );
		$mysql_date = $date ? date( 'Y-m-d', strtotime( $date ) ) : null;

		$data = array(
			'customer_name'   => (string) ( $cust['name'] ?? '' ),
			'customer_org'    => (string) ( $cust['org'] ?? '' ),
			'customer_email'  => (string) ( $cust['email'] ?? '' ),
			'customer_phone'  => (string) ( $cust['phone'] ?? '' ),
			'customer_street' => (string) ( $cust['street'] ?? '' ),
			'customer_city'   => (string) ( $cust['city'] ?? '' ),
			'customer_state'  => (string) ( $cust['state'] ?? '' ),
			'customer_zip'    => (string) ( $cust['zip'] ?? '' ),
			'customer_tax_no' => self::clean_tax_no( $cust['tax_no'] ?? '' ),
			'salesperson'     => (string) ( $doc['salesperson'] ?? '' ),
			'reference'       => (string) ( $doc['reference'] ?? '' ),
			'notes'           => (string) ( $doc['notes'] ?? '' ),
			'terms'           => (string) ( $doc['terms'] ?? '' ),
			'doc_number'      => (string) ( $doc['number'] ?? '' ),
			'doc_date'        => $mysql_date,
			'discount_type'   => in_array( ( $doc['discount_type'] ?? 'none' ), array( 'none', 'percent', 'amount' ), true ) ? (string) ( $doc['discount_type'] ?? 'none' ) : 'none',
			'discount_value'  => (float) ( $doc['discount_value'] ?? 0 ),
			'tax_amount'      => (float) ( $doc['tax'] ?? 0 ),
			'shipping_amount' => (float) ( $doc['shipping'] ?? 0 ),
			'items_json'      => wp_json_encode( array_values( $items ) ),
			'rejected_json'   => '[]',
			'input_text'      => (string) ( $doc['source_text'] ?? '' ),
			'item_count'      => $item_count,
			'status'          => 'imported',
			'created_by'      => get_current_user_id(),
			'created_at'      => $mysql_date ? ( $mysql_date . ' 12:00:00' ) : current_time( 'mysql' ),
			'seal_hold'       => '',
		);
		$data = array_merge( $data, array_intersect_key( $as, array_flip( array( 'status', 'created_by', 'billing_doc_id', 'billing_doc_num', 'billing_cust_id', 'billing_status' ) ) ) );
		if ( class_exists( 'ZEST_Sealed' ) ) {
			ZEST_Sealed::reset();   // codes cut from this row are kept under this row's own hold, never the one before it
		}
		/** This filter is documented in class-zest-dashboard.php: the row about to be stored (gate codes are cut here). */
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, (int) $data['created_by'] ), $data );
		$ok   = $wpdb->insert( $table = ZEST_DB::estimates_table(), $data );
		$eid = $ok ? (int) $wpdb->insert_id : 0;
		if ( $eid > 0 && function_exists( 'do_action' ) ) {
			// an imported estimate gets its Project too (see class-zest-dashboard.php)
			do_action( 'zest_estimate_saved', $eid, array( 'source' => 'import', 'created_by' => (int) ( $data['created_by'] ?? 0 ) ) );
		}
		return $eid;
	}

	/**
	 * Render a normalized IMPORT $doc (flat customer{name,org,…}) to printable HTML for the
	 * manual-import review panel, reusing render_html(). Maps the flat customer fields to the
	 * display "lines" render_html expects. Pure render — no DB, no side effect. It renders a
	 * DRAFT for human review only; it imports nothing.
	 */
	public static function preview_html( array $doc ) {
		$c = (array) ( $doc['customer'] ?? array() );
		if ( ! isset( $c['lines'] ) ) {
			$lines = array();
			$push  = function ( $v ) use ( &$lines ) { $v = trim( (string) $v ); if ( '' !== $v ) { $lines[] = $v; } };
			$push( $c['name'] ?? '' );
			$push( $c['org'] ?? '' );
			$push( $c['street'] ?? '' );
			$push( $c['phone'] ?? '' );
			$city = trim( (string) ( $c['city'] ?? '' ) );
			$st   = trim( (string) ( $c['state'] ?? '' ) );
			$zip  = trim( (string) ( $c['zip'] ?? '' ) );
			$cl   = trim( $city . ( '' !== $st ? ', ' . $st : '' ) . ( '' !== $zip ? '  ' . $zip : '' ), ' ,' );
			$push( $cl );
			$push( self::tax_no_line( $c['tax_no'] ?? '' ) );
			$doc['customer'] = array( 'lines' => $lines );
		}
		return self::render_html( $doc );
	}

	/* ───────────────────────── invoices ───────────────────────── */
	// The document, and a record of the money received for it. Customer details are on
	// the document itself; a payment here is a note of money that came in elsewhere.

	/** Build a normalized invoice $doc from a zest_invoices row. */
	public static function from_invoice_row( array $r ) {
		$items = json_decode( (string) ( $r['items_json'] ?? '[]' ), true );
		if ( ! is_array( $items ) ) {
			$items = array();
		}
		$lines = array();
		$push  = function ( $v ) use ( &$lines ) { $v = trim( (string) $v ); if ( '' !== $v ) { $lines[] = $v; } };
		$push( $r['customer_name'] ?? '' );
		$push( $r['customer_org'] ?? '' );
		$push( $r['customer_street'] ?? '' );
		$push( $r['customer_phone'] ?? '' );
		$city = trim( (string) ( $r['customer_city'] ?? '' ) );
		$st   = trim( (string) ( $r['customer_state'] ?? '' ) );
		$zip  = trim( (string) ( $r['customer_zip'] ?? '' ) );
		$cl   = trim( $city . ( '' !== $st ? ', ' . $st : '' ) . ( '' !== $zip ? '  ' . $zip : '' ), ' ,' );
		$push( $cl );
		$push( self::tax_no_line( $r['customer_tax_no'] ?? '' ) );
		$fmt = function ( $d ) { $d = (string) $d; return ( $d && '0000-00-00' !== $d ) ? date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format( true ) : 'm/d/Y' ), strtotime( $d ) ) : ''; }; // the business's date format, as paper writes it
		$terms = (string) ( $r['terms'] ?? '' );
		if ( '' === $terms ) {
			$terms = self::usual_terms();
		}
		return array(
			'kind'           => 'invoice',
			'number'         => (string) ( $r['invoice_number'] ?? '' ) ?: (string) ( $r['id'] ?? '' ),
			'date'           => $fmt( $r['doc_date'] ?? ( $r['created_at'] ?? '' ) ),
			'due_date'       => $fmt( $r['due_date'] ?? '' ),
			'reference'      => (string) ( $r['reference'] ?? '' ),
			'customer'       => array( 'lines' => $lines ),
			'items'          => $items,
			'discount_type'  => (string) ( $r['discount_type'] ?? 'none' ),
			'discount_value' => (float) ( $r['discount_value'] ?? 0 ),
			'tax'            => (float) ( $r['tax_amount'] ?? 0 ),
			'shipping'       => (float) ( $r['shipping_amount'] ?? 0 ),
			'amount_paid'    => (float) ( $r['amount_paid'] ?? 0 ),
			'notes'          => class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() ? ZEST_Deposit_Limit::without( (string) ( $r['notes'] ?? '' ) ) : (string) ( $r['notes'] ?? '' ),   // "due when you approve this estimate" is over by then: what was paid stands on the invoice
			'terms'          => $terms,
		);
	}

	/** Render an invoice by id, or '' if not found. */
	public static function render_invoice( $id ) {
		global $wpdb;
		$t   = ZEST_DB::invoices_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A );
		if ( ! $row ) {
			return '';
		}
		return self::render_html( self::from_invoice_row( $row ) );
	}

	/** The next invoice's number (ZEST_Invoice_Numbers), taken: nobody else gets it. */
	public static function next_invoice_number() {
		return ZEST_Invoice_Numbers::take();
	}

	/** Insert an invoice row from a normalized $doc (preserves number/date/totals). Returns id. */
	public static function import_invoice( array $doc ) {
		global $wpdb;
		$cust  = (array) ( $doc['customer'] ?? array() );
		$items = (array) ( $doc['items'] ?? array() );
		$tot   = self::compute_totals( self::normalize_items( $items ), $doc['discount_type'] ?? 'none', $doc['discount_value'] ?? 0, $doc['tax'] ?? 0, $doc['shipping'] ?? 0 );
		$total = (float) $tot['total'];
		$paid  = (float) ( $doc['amount_paid'] ?? 0 );
		$status = ( $paid >= $total && $total > 0 ) ? 'paid' : ( $paid > 0 ? 'partial' : ( ! empty( $doc['status'] ) ? (string) $doc['status'] : 'sent' ) );
		$date       = (string) ( $doc['date'] ?? '' );
		$due        = (string) ( $doc['due_date'] ?? '' );
		$mysql_date = $date ? date( 'Y-m-d', strtotime( $date ) ) : null;
		$mysql_due  = $due ? date( 'Y-m-d', strtotime( $due ) ) : null;
		$number     = (string) ( $doc['number'] ?? '' );

		$data = array(
			'invoice_number'     => $number,
			'source_estimate_id' => (int) ( $doc['source_estimate_id'] ?? 0 ),
			'customer_name'      => (string) ( $cust['name'] ?? '' ),
			'customer_org'       => (string) ( $cust['org'] ?? '' ),
			'customer_email'     => (string) ( $cust['email'] ?? '' ),
			'customer_phone'     => (string) ( $cust['phone'] ?? '' ),
			'customer_street'    => (string) ( $cust['street'] ?? '' ),
			'customer_city'      => (string) ( $cust['city'] ?? '' ),
			'customer_state'     => (string) ( $cust['state'] ?? '' ),
			'customer_zip'       => (string) ( $cust['zip'] ?? '' ),
			'customer_tax_no'    => self::clean_tax_no( $cust['tax_no'] ?? '' ),
			'salesperson'        => (string) ( $doc['salesperson'] ?? '' ),
			'reference'          => (string) ( $doc['reference'] ?? '' ),
			'items_json'         => wp_json_encode( array_values( $items ) ),
			'discount_type'      => in_array( ( $doc['discount_type'] ?? 'none' ), array( 'none', 'percent', 'amount' ), true ) ? (string) ( $doc['discount_type'] ?? 'none' ) : 'none',
			'discount_value'     => (float) ( $doc['discount_value'] ?? 0 ),
			'tax_amount'         => (float) ( $doc['tax'] ?? 0 ),
			'shipping_amount'    => (float) ( $doc['shipping'] ?? 0 ),
			'notes'              => (string) ( $doc['notes'] ?? '' ),
			'terms'              => (string) ( $doc['terms'] ?? '' ),
			'total_amount'       => $total,
			'amount_paid'        => $paid,
			'status'             => $status,
			'doc_date'           => $mysql_date,
			'due_date'           => $mysql_due,
			'created_by'         => get_current_user_id(),
			'created_at'         => $mysql_date ? ( $mysql_date . ' 12:00:00' ) : current_time( 'mysql' ),
			'updated_at'         => current_time( 'mysql' ),
			'paid_at'            => ( 'paid' === $status ) ? ( $mysql_date ? $mysql_date . ' 12:00:00' : current_time( 'mysql' ) ) : null,
		);
		if ( ! $wpdb->insert( ZEST_DB::invoices_table(), $data ) ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		if ( $paid > 0 ) {
			$wpdb->insert( ZEST_DB::payments_table(), array(
				'invoice_id'  => $id,
				'method'      => (string) ( $doc['payment_method'] ?? 'other' ),
				'amount'      => $paid,
				'note'        => 'Imported opening balance',
				'received_at' => $mysql_date,
				'created_by'  => get_current_user_id(),
				'created_at'  => current_time( 'mysql' ),
			) );
		}
		if ( ctype_digit( $number ) && ( (int) $number + 1 ) > (int) get_option( 'zest_invoice_next', 0 ) ) {
			update_option( 'zest_invoice_next', (int) $number + 1, false );
		}
		return $id;
	}

	/**
	 * A list of ways to pay to name on paper, cleaned: names of one line and at most 40 characters, each once, at most 10. A
	 * text is taken apart at its commas and line ends.
	 *
	 * @param mixed $v a list, or one text.
	 * @return string[]
	 */
	public static function clean_pay_names( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : (array) preg_split( '/[,\r\n]+/', is_scalar( $v ) ? (string) $v : '' ) as $name ) {
			$name = is_scalar( $name ) ? trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $name ) ) ) : '';
			if ( '' !== $name ) {
				$out[ function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 40 ) : substr( $name, 0, 40 ) ] = true;
			}
		}
		return array_map( 'strval', array_slice( array_keys( $out ), 0, 10 ) );
	}

	/**
	 * Notes a customer's own tax number on one estimate or invoice of this site ('' takes it off). false when there is no such
	 * document, or it could not be kept.
	 */
	public static function set_customer_tax_no( string $kind, int $id, $no ): bool {
		global $wpdb;
		$t   = 'invoice' === $kind ? ZEST_DB::invoices_table() : ZEST_DB::estimates_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus one of two fixed names (ZEST_DB)
		if ( ! $row || ( 'invoice' !== $kind && ZEST_Access::is_pv_test( $row ) ) ) {
			return false;
		}
		return false !== $wpdb->update( $t, array( 'customer_tax_no' => self::clean_tax_no( $no ) ), array( 'id' => $id ) );
	}

	/** The staff page's button for it. */
	private static function tax_no_button( string $kind, array $r ): string {
		$no = self::clean_tax_no( $r['customer_tax_no'] ?? '' );
		return ' <button class="btn ghost" data-act="taxno" data-kind="' . $kind . '" data-id="' . (int) $r['id'] . '" data-now="' . self::e( $no ) . '" title="' . self::e( '' !== $no ? $no : 'None yet' ) . '">Tax number</button>';
	}

	/** The ways to pay the Business Profile lists (On your paper, "Ways to pay"). */
	public static function profile_pay_names(): array {
		return class_exists( 'ZDZ_Business_Profile' ) ? self::clean_pay_names( ZDZ_Business_Profile::get( 'documents.payment_methods', array() ) ) : array();
	}

	/** The ways to pay named at the top of a printed document: the Business Profile's list, else the one of the Settings page, else the names of its "How to pay" rows. */
	public static function pay_names(): array {
		$own = self::profile_pay_names();
		if ( $own ) {
			return $own;
		}
		$own = function_exists( 'get_option' ) ? self::clean_pay_names( get_option( self::PAY_NAMES_OPT, array() ) ) : array();
		return $own ? $own : ( class_exists( 'ZEST_Desk' ) ? ZEST_Desk::pay_line_labels() : array() );
	}

	/** The ways a payment can be recorded here: key => label. The Document desk's list, and "other". */
	public static function pay_ways(): array {
		$ways = class_exists( 'ZEST_Desk' ) ? array_map( static function ( $m ) { return (string) $m['label']; }, ZEST_Desk::pay_methods() ) : array();
		return $ways + array( 'other' => __( 'Other', 'zorderz' ) );
	}

	/**
	 * Convert an estimate into a trackable invoice. Returns the invoice's id (0 on failure, and for a test estimate). An
	 * estimate becomes one invoice: pressed again, on another tab or by another person, it answers the one it has. One
	 * conversion at a time, so two estimates never take the same number either.
	 */
	public static function convert_estimate_to_invoice( $estimate_id, array $opts = array() ) {
		$make = static function () use ( $estimate_id, $opts ) { return self::make_invoice( (int) $estimate_id, $opts ); };
		return class_exists( 'ZEST_Desk_Catchup' ) && function_exists( 'wp_cache_delete' ) ? (int) ZEST_Desk_Catchup::locked( 'zest_convert', $make, 30, 8.0 ) : $make();
	}

	private static function make_invoice( int $estimate_id, array $opts ): int {
		global $wpdb;
		$et = ZEST_DB::estimates_table();
		$e  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$et} WHERE id = %d", (int) $estimate_id ), ARRAY_A );
		if ( ! $e || ZEST_Access::is_pv_test( $e ) ) {
			return 0;
		}
		$has = (int) ( $e['converted_invoice_id'] ?? 0 );
		$it  = ZEST_DB::invoices_table();
		if ( $has > 0 && $has === (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$it} WHERE id = %d", $has ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $it is $wpdb->prefix plus a fixed name (ZEST_DB::invoices_table())
			return $has;
		}
		$doc      = self::from_estimate_row( $e );
		$today    = current_time( 'Y-m-d' );
		$due_days = isset( $opts['due_days'] ) ? (int) $opts['due_days'] : self::due_days();
		$due      = date( 'Y-m-d', strtotime( $today . ' +' . $due_days . ' days' ) );
		$given    = ! empty( $opts['number'] ) ? (string) $opts['number'] : '';
		$number   = '' !== $given ? $given : self::next_invoice_number();
		$inv_doc  = array(
			'number'             => $number,
			'source_estimate_id' => (int) $estimate_id,
			'date'               => $today,
			'due_date'           => $due,
			'reference'          => (string) ( $e['reference'] ?? '' ),
			'salesperson'        => (string) ( $e['salesperson'] ?? '' ),
			'customer'           => array(
				'name'   => $e['customer_name'] ?? '',
				'org'    => $e['customer_org'] ?? '',
				'email'  => $e['customer_email'] ?? '',
				'phone'  => $e['customer_phone'] ?? '',
				'street' => $e['customer_street'] ?? '',
				'city'   => $e['customer_city'] ?? '',
				'state'  => $e['customer_state'] ?? '',
				'zip'    => $e['customer_zip'] ?? '',
				'tax_no' => $e['customer_tax_no'] ?? '',
			),
			'items'              => $doc['items'],
			'discount_type'      => $doc['discount_type'],
			'discount_value'     => $doc['discount_value'],
			'tax'                => $doc['tax'],
			'shipping'           => $doc['shipping'],
			'notes'              => $doc['notes'],
			'terms'              => $doc['terms'],
			'amount_paid'        => 0,
			'status'             => 'sent',
		);
		$inv_id = self::import_invoice( $inv_doc );
		if ( '' === $given ) {
			ZEST_Invoice_Numbers::done( $number, (bool) $inv_id );
		}
		if ( ! $inv_id ) {
			return 0;
		}
		$wpdb->update( $et, array( 'converted_invoice_id' => $inv_id, 'status' => 'converted' ), array( 'id' => (int) $estimate_id ) );
		return $inv_id;
	}

	/** Record a payment against an invoice and recompute paid/status/due (an amount below zero takes one back). Returns a summary; nothing is recorded, and that is said, when there is no amount. */
	public static function record_payment( $invoice_id, $amount, $method = 'other', $note = '', $received_at = '' ) {
		global $wpdb;
		$it  = ZEST_DB::invoices_table();
		$inv = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$it} WHERE id = %d", (int) $invoice_id ), ARRAY_A );
		if ( ! $inv ) {
			return array( 'ok' => false, 'error' => 'not_found' );
		}
		$amount = round( (float) $amount, 2 );
		if ( abs( $amount ) < 0.005 ) {
			return array( 'ok' => false, 'error' => 'amount' );
		}
		$kept = $wpdb->insert( ZEST_DB::payments_table(), array(
			'invoice_id'  => (int) $invoice_id,
			'method'      => is_string( $method ) && preg_match( '/\A[a-z][a-z0-9_]{0,19}\z/', $method ) ? $method : 'other',
			'amount'      => $amount,
			'note'        => (string) $note,
			'received_at' => $received_at ? date( 'Y-m-d', strtotime( $received_at ) ) : current_time( 'Y-m-d' ),
			'created_by'  => get_current_user_id(),
			'created_at'  => current_time( 'mysql' ),
		) );
		if ( ! $kept ) {
			return array( 'ok' => false, 'error' => 'not_saved' );
		}
		$pt    = ZEST_DB::payments_table();
		$paid  = round( (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$pt} WHERE invoice_id = %d", (int) $invoice_id ) ), 2 );
		$total = (float) $inv['total_amount'];
		$status = ( $paid >= $total && $total > 0 ) ? 'paid' : ( $paid > 0 ? 'partial' : ( 'draft' === $inv['status'] ? 'draft' : 'sent' ) );
		$wpdb->update( $it, array(
			'amount_paid' => $paid,
			'status'      => $status,
			'paid_at'     => ( 'paid' === $status ) ? current_time( 'mysql' ) : null,
			'updated_at'  => current_time( 'mysql' ),
		), array( 'id' => (int) $invoice_id ) );
		return array( 'ok' => true, 'invoice_id' => (int) $invoice_id, 'amount_paid' => $paid, 'total' => $total, 'amount_due' => max( 0, round( $total - $paid, 2 ) ), 'status' => $status );
	}

	/* ─────────────────── management console ────────────────── */

	/** Gather estimates + invoices (no test estimate) and render the staff console page. */
	public static function render_console() {
		global $wpdb;
		$et   = ZEST_DB::estimates_table();
		$it   = ZEST_DB::invoices_table();
		$ests = $wpdb->get_results( "SELECT * FROM {$et} WHERE 1 = 1" . ZEST_Access::real_sql() . ' ORDER BY id DESC LIMIT 300', ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL -- $et is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()); real_sql() one of two fixed texts
		$invs = $wpdb->get_results( "SELECT * FROM {$it} ORDER BY id DESC LIMIT 300", ARRAY_A ) ?: array();
		return self::render_console_html( $ests, $invs );
	}

	private static function badge( $status ) {
		$s = strtolower( (string) $status );
		$label = ucfirst( $s );
		return '<span class="badge b-' . self::e( $s ) . '">' . self::e( $label ) . '</span>';
	}

	/** The staff page's HTML; $ctx takes the site's own addresses and nonces in a test. */
	public static function render_console_html( array $ests, array $invs, array $ctx = array() ) {
		$company = $ctx['company'] ?? ( function_exists( 'add_filter' ) ? self::company_block() : array( 'name' => 'Company' ) );
		$rest    = $ctx['rest_base'] ?? ( function_exists( 'rest_url' ) ? rest_url( ( defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1' ) . '/' ) : '/wp-json/zorderz/v1/' );
		$nonce   = $ctx['nonce'] ?? ( function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '' );
		$home    = $ctx['home'] ?? ( function_exists( 'home_url' ) ? home_url( '/' ) : '/' );
		// Importing a PDF: the parse queue uses admin-ajax with the ZEST nonce; pdf.js and import.js
		// load from ZEST_URL.
		$ajax   = $ctx['ajax_url'] ?? ( function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '/wp-admin/admin-ajax.php' );
		$znonce = $ctx['zest_nonce'] ?? ( function_exists( 'wp_create_nonce' ) ? wp_create_nonce( defined( 'ZEST_NONCE' ) ? ZEST_NONCE : 'zest_nonce' ) : '' );
		$aurl   = $ctx['asset_base'] ?? ( defined( 'ZEST_URL' ) ? ZEST_URL : '' );
		$aver   = $ctx['asset_ver'] ?? ( function_exists( 'zest_asset_ver' ) ? zest_asset_ver( 'assets/js/import.js' ) : ( defined( 'ZEST_VERSION' ) ? ZEST_VERSION : '1' ) );

		$fmt = function ( $d ) { $d = (string) $d; return ( $d && '0000-00-00' !== $d ) ? date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format( true ) : 'm/d/Y' ), strtotime( $d ) ) : ''; }; // the business's date format, as paper writes it
		$cust = function ( $r ) {
			$n = trim( (string) ( $r['customer_name'] ?? '' ) );
			$o = trim( (string) ( $r['customer_org'] ?? '' ) );
			return self::e( $o !== '' ? ( $n !== '' ? $n . ' · ' . $o : $o ) : $n );
		};

		// Estimates rows.
		$erows = '';
		foreach ( $ests as $e ) {
			$items = json_decode( (string) ( $e['items_json'] ?? '[]' ), true );
			$t = self::compute_totals( self::normalize_items( is_array( $items ) ? $items : array() ), $e['discount_type'] ?? 'none', $e['discount_value'] ?? 0, $e['tax_amount'] ?? 0, $e['shipping_amount'] ?? 0 );
			$num = (string) ( $e['doc_number'] ?? '' ) ?: (string) ( $e['billing_doc_num'] ?? '' ) ?: ( '#' . (int) $e['id'] );
			$date = $fmt( $e['doc_date'] ?? ( $e['created_at'] ?? '' ) );
			$conv = (int) ( $e['converted_invoice_id'] ?? 0 );
			$actions = '<a class="btn ghost" href="' . self::e( $home ) . '?zest_doc=' . (int) $e['id'] . '" target="_blank" rel="noopener">View</a>';
			if ( $conv > 0 ) {
				$actions .= ' <a class="lnk" href="' . self::e( $home ) . '?zest_inv=' . $conv . '" target="_blank" rel="noopener">→ Invoice</a>';
			} else {
				$actions .= ' <button class="btn" data-act="convert" data-id="' . (int) $e['id'] . '">Convert to invoice</button>' . self::tax_no_button( 'estimate', $e );
			}
			$status = $conv > 0 ? 'converted' : ( (string) ( $e['status'] ?? 'created' ) );
			$erows .= '<tr><td class="mono" data-l="Number">' . self::e( $num ) . '</td><td data-l="Date">' . self::e( $date ) . '</td><td data-l="Customer">' . $cust( $e ) . '</td><td class="r" data-l="Total">' . self::money( $t['total'] ) . '</td><td data-l="Status">' . self::badge( $status ) . '</td><td class="act">' . $actions . '</td></tr>';
		}
		if ( '' === $erows ) {
			$erows = '<tr><td colspan="6" class="empty">No estimates yet.</td></tr>';
		}

		// Invoices rows (+ inline payment form row).
		$ways = '';
		foreach ( self::pay_ways() as $key => $label ) {
			$ways .= '<option value="' . self::e( $key ) . '">' . self::e( $label ) . '</option>';
		}
		$today = function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : date( 'Y-m-d' );
		$irows = '';
		foreach ( $invs as $v ) {
			$total = (float) ( $v['total_amount'] ?? 0 );
			$paid  = (float) ( $v['amount_paid'] ?? 0 );
			$due   = max( 0, round( $total - $paid, 2 ) );
			$num   = (string) ( $v['invoice_number'] ?? '' ) ?: ( '#' . (int) $v['id'] );
			$date  = $fmt( $v['doc_date'] ?? ( $v['created_at'] ?? '' ) );
			$status = (string) ( $v['status'] ?? 'draft' );
			if ( 'paid' !== $status && 'void' !== $status && ! empty( $v['due_date'] ) && $v['due_date'] < $today ) {
				$status = 'overdue';
			}
			$actions = '<a class="btn ghost" href="' . self::e( $home ) . '?zest_inv=' . (int) $v['id'] . '" target="_blank" rel="noopener">View</a>';
			if ( 'paid' !== (string) ( $v['status'] ?? '' ) && 'void' !== (string) ( $v['status'] ?? '' ) ) {
				$actions .= ' <button class="btn" data-act="pay" data-id="' . (int) $v['id'] . '">Record payment</button>';
			}
			$actions .= self::tax_no_button( 'invoice', $v );
			$irows .= '<tr id="invoice-' . (int) $v['id'] . '"><td class="mono" data-l="Number">' . self::e( $num ) . '</td><td data-l="Date">' . self::e( $date ) . '</td><td data-l="Customer">' . $cust( $v ) . '</td><td class="r" data-l="Total">' . self::money( $total ) . '</td><td class="r" data-l="Paid">' . self::money( $paid ) . '</td><td class="r due" data-l="Due">' . self::money( $due ) . '</td><td data-l="Status">' . self::badge( $status ) . '</td><td class="act">' . $actions . '</td></tr>';
			$irows .= '<tr class="payrow" data-for="' . (int) $v['id'] . '" style="display:none"><td colspan="8"><div class="payform">'
				. '<span>Record a payment on ' . self::e( $num ) . ':</span> '
				. '<input class="amt" type="number" aria-label="Amount" data-due="' . number_format( max( 0, $due ), 2, '.', '' ) . '" step="' . ( 0 === (int) self::money_marks()['places'] ? '1' : '0.01' ) . '" min="0" placeholder="Amount" value="' . number_format( max( 0, $due ), (int) self::money_marks()['places'], '.', '' ) . '"> '
				. '<select class="method">' . $ways . '</select> '
				. '<input class="note" type="text" placeholder="Note (optional)"> '
				. '<button class="btn primary" data-act="savepay" data-id="' . (int) $v['id'] . '">Save payment</button>'
				. '</div></td></tr>';
		}
		if ( '' === $irows ) {
			$irows = '<tr><td colspan="8" class="empty">No invoices yet.</td></tr>';
		}

		$logo = ! empty( $company['logo_html'] ) ? $company['logo_html'] : '<strong>' . self::e( $company['name'] ?? 'Zorderz' ) . '</strong>';
		$css  = self::console_css();
		$js   = self::console_js( $rest, $nonce );

		$import_card    = self::import_card_html();
		$import_scripts = self::import_scripts( $rest, $nonce, $ajax, $znonce, $aurl, $aver );

		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Estimates &amp; Invoices</title><style>' . $css . '</style></head><body>'
			. '<header class="bar"><div class="brand">' . $logo . '</div><div class="h1">Estimates &amp; Invoices</div></header>'
			. '<main>'
			. '<div id="msg" class="msg" hidden></div>'
			. '<section class="card"><h2>Estimates</h2><table class="list"><thead><tr><th>Number</th><th>Date</th><th>Customer</th><th class="r">Total</th><th>Status</th><th>Actions</th></tr></thead><tbody>' . $erows . '</tbody></table></section>'
			. '<section class="card"><h2>Invoices</h2><table class="list"><thead><tr><th>Number</th><th>Date</th><th>Customer</th><th class="r">Total</th><th class="r">Paid</th><th class="r">Due</th><th>Status</th><th>Actions</th></tr></thead><tbody>' . $irows . '</tbody></table></section>'
			. $import_card
			. '</main><script>' . $js . '</script>' . $import_scripts . '</body></html>';
	}

	/**
	 * The "Import a PDF" card + empty review panel. All behaviour lives in import.js; this
	 * is just the static shell. The review panel is populated with an editable draft after
	 * the client extracts + parses; nothing is imported until the operator confirms.
	 */
	private static function import_card_html() {
		return '<section class="card" id="import-card">'
			. '<h2>Import a PDF</h2>'
			. '<p class="hint">Upload an existing estimate or invoice PDF. The text is read in your browser, parsed into a draft, and shown below for review. Nothing is imported until you confirm.</p>'
			. '<div class="importbar">'
			. '<label class="filelbl">Choose PDF<input id="imp-file" type="file" accept="application/pdf"></label>'
			. '<select id="imp-kind" title="Document type"><option value="">Auto-detect type</option><option value="estimate">Estimate</option><option value="invoice">Invoice</option></select>'
			. '<span id="imp-fname" class="fname"></span>'
			. '</div>'
			. '<div id="imp-status" class="impstatus" hidden></div>'
			. '<div id="imp-manual" class="manual" hidden>'
			. '<p class="hint">Little or no text was found: this PDF may be scanned images. Paste the document text here (or type the details), then parse.</p>'
			. '<textarea id="imp-text" rows="8" placeholder="Paste the estimate or invoice text here…"></textarea>'
			. '<div><button class="btn primary" id="imp-parse-text">Parse pasted text</button></div>'
			. '</div>'
			. '<div id="imp-review" class="review" hidden></div>'
			. '</section>';
	}

	/**
	 * Inject the vendored pdf.js + import.js as direct <script src> tags (this console page
	 * is a standalone document with no wp_head/wp_enqueue), preceded by an inline config
	 * object. workerSrc points at the VENDORED worker, never a CDN. All values are escaped.
	 */
	private static function import_scripts( $rest, $nonce, $ajax, $znonce, $aurl, $aver ) {
		// pdf.js is an ES module (vendor/pdfjs, see its README); import.js loads it with a
		// dynamic import() from these URLs, so there is no separate <script> tag for it.
		$v    = rawurlencode( (string) $aver );
		$conf = array(
			'rest'      => (string) $rest,
			'restNonce' => (string) $nonce,
			'ajaxurl'   => (string) $ajax,
			'nonce'     => (string) $znonce,
			'money'     => self::money_marks(),
			'pdfLib'    => (string) $aurl . 'assets/js/vendor/pdfjs/pdf.min.js?v=' . $v,
			'pdfWorker' => (string) $aurl . 'assets/js/vendor/pdfjs/pdf.worker.min.js?v=' . $v,
		);
		$cfg      = function_exists( 'wp_json_encode' ) ? wp_json_encode( $conf ) : json_encode( $conf );
		$importjs = self::e( $aurl . 'assets/js/import.js' ) . '?v=' . $v;
		return '<script>window.zestImport=' . $cfg . ';</script>'
			. '<script src="' . $importjs . '"></script>';
	}

	/** How this business writes money, for the console's own script (the page stands alone, without the theme's kit). */
	private static function money_marks() {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money_marks' )
			? ZDZ_Business_Profile::money_marks() : array( 'sign' => '$', 'point' => '.', 'group' => ',', 'places' => 2 );
	}

	private static function console_css() {
		return '
*{box-sizing:border-box}
body{margin:0;font-family:Helvetica,Arial,sans-serif;color:#232a2f;background:#f2f4f7;font-size:14px}
.bar{display:flex;align-items:center;gap:16px;background:#fff;border-bottom:1px solid #e3e8ef;padding:12px 24px}
.bar .brand{font-size:16px;color:#12233b}
.bar .h1{font-size:15px;font-weight:700;color:#4f7d97}
main{max-width:1040px;margin:22px auto;padding:0 18px}
.card{background:#fff;border:1px solid #e6e9ee;border-radius:10px;padding:16px 18px;margin-bottom:20px;box-shadow:0 1px 3px rgba(0,0,0,.05)}
@media (max-width:760px){
.card{overflow-x:auto}td{padding:9px 8px}
.bar{padding:12px 18px;flex-wrap:wrap;gap:2px 16px}
.list,.list tbody,.list tr{display:block;width:100%}
.list thead{position:absolute;left:-9999px}
.list tr{padding:10px 0;border-bottom:1px solid #e6e9ee}
.list tr:last-child{border-bottom:0}
.list td,.list td.r{display:flex;justify-content:space-between;gap:14px;padding:3px 0;border:0;text-align:right}
.list td[data-l]::before{content:attr(data-l);color:#5b6675;text-align:left}
.list td.act{flex-wrap:wrap;justify-content:flex-start;align-items:center;gap:8px;padding-top:8px;white-space:normal}
.list td.empty{display:block;text-align:center}
.list .btn{display:inline-flex;align-items:center;min-height:44px;padding:9px 14px;font-size:14px;text-decoration:none}
.list .payform{width:100%}
.list .payform input,.list .payform select{width:100%;min-height:44px;font-size:16px}
}
.card h2{margin:2px 0 12px;font-size:15px;color:#12233b}
table{width:100%;border-collapse:collapse}
th{text-align:left;font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:#7a8794;font-weight:700;padding:6px 10px;border-bottom:2px solid #eef1f5}
td{padding:9px 10px;border-bottom:1px solid #f0f2f5;vertical-align:middle}
td.r,th.r{text-align:right}
td.due{font-weight:700}
.mono{font-variant-numeric:tabular-nums;color:#12233b;font-weight:600}
.empty{color:#8a94a6;text-align:center;padding:18px}
.badge{display:inline-block;padding:2px 9px;border-radius:11px;font-size:11px;font-weight:700;text-transform:capitalize}
.b-draft{background:#eceff3;color:#5b6675}.b-created{background:#eceff3;color:#5b6675}
.b-sent{background:#e5effb;color:#2563a8}.b-imported{background:#e5effb;color:#2563a8}
.b-accepted{background:#e6f6ec;color:#1b7a44}.b-paid{background:#e6f6ec;color:#1b7a44}
.b-partial{background:#fdf0dd;color:#a9701a}
.b-converted{background:#e3f4f5;color:#1f7a86}
.b-overdue{background:#fbe6e6;color:#b3261e}.b-void{background:#eceff3;color:#8a94a6}
.btn{border:1px solid #c3ccd6;background:#fff;color:#26415a;border-radius:6px;padding:5px 10px;font-size:12.5px;font-weight:600;cursor:pointer}
.btn:hover{background:#f5f8fb}
.btn.ghost{color:#4f7d97}
.btn.primary{background:#2f6db0;border-color:#2f6db0;color:#fff}
.btn:disabled{opacity:.6;cursor:default}
.card tr:target td{background:#fff8e1}
.lnk{color:#1f7a86;font-size:12.5px;text-decoration:none;font-weight:600}
td.act{white-space:nowrap}
.payform{display:flex;align-items:center;gap:8px;flex-wrap:wrap;background:#f7f9fc;border:1px dashed #cfd8e2;border-radius:8px;padding:10px 12px}
.payform input,.payform select{padding:5px 8px;border:1px solid #c3ccd6;border-radius:6px;font-size:13px}
.payform .amt{width:120px}
.msg{margin:0 0 14px;padding:10px 14px;border-radius:8px;font-weight:600}
.msg.ok{background:#e6f6ec;color:#1b7a44}.msg.err{background:#fbe6e6;color:#b3261e}
.hint{color:#5b6675;font-size:13px;margin:2px 0 12px}
.importbar{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.filelbl{display:inline-flex;align-items:center;gap:8px;border:1px solid #c3ccd6;background:#fff;border-radius:6px;padding:6px 10px;font-size:12.5px;font-weight:600;color:#26415a;cursor:pointer}
.filelbl input{font-size:12px}
#imp-kind{padding:6px 8px;border:1px solid #c3ccd6;border-radius:6px;font-size:13px}
.fname{color:#5b6675;font-size:12.5px}
.impstatus{margin-top:12px;padding:8px 12px;border-radius:8px;background:#eef3f8;color:#26415a;font-size:13px;font-weight:600}
.impstatus.err{background:#fbe6e6;color:#b3261e}.impstatus.warn{background:#fdf0dd;color:#a9701a}
.manual{margin-top:12px}
.manual textarea{width:100%;padding:9px 11px;border:1px solid #c3ccd6;border-radius:8px;font-size:13px;font-family:inherit;margin-bottom:8px}
.review{margin-top:16px;border-top:1px solid #eef1f5;padding-top:14px}
.review h3{margin:0 0 10px;font-size:14px;color:#12233b}
.review .warns{margin-bottom:12px}
.review .warn{background:#fdf0dd;color:#a9701a;border-radius:7px;padding:7px 11px;font-size:12.5px;font-weight:600;margin-bottom:6px}
.review .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px 14px;margin-bottom:14px}
.review .fld{display:flex;flex-direction:column;gap:3px}
.review .fld.wide{grid-column:1/-1}
.review .fld label{font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#7a8794;font-weight:700}
.review .fld input,.review .fld select,.review .fld textarea{padding:6px 8px;border:1px solid #c3ccd6;border-radius:6px;font-size:13px;font-family:inherit}
.litable{width:100%;border-collapse:collapse;margin-bottom:8px}
.litable th{font-size:10.5px}
.litable td{padding:5px 6px;border-bottom:1px solid #f0f2f5;vertical-align:middle}
.litable input,.litable select{width:100%;padding:5px 6px;border:1px solid #d3dae2;border-radius:5px;font-size:12.5px;font-family:inherit}
.litable input.r{text-align:right}
.litable td.r,.litable th.r{text-align:right}
.litable .liqty{width:64px}.litable .lirate,.litable .lilt{width:96px}
.litable .lidel{border:1px solid #e0b4b0;background:#fff;color:#b3261e;border-radius:5px;padding:3px 8px;font-size:12px;cursor:pointer;font-weight:700}
.adj{display:flex;gap:16px;flex-wrap:wrap;align-items:center;margin:10px 0 14px}
.adj label{font-size:12.5px;color:#26415a;font-weight:600;display:inline-flex;align-items:center;gap:6px}
.adj input,.adj select{padding:5px 8px;border:1px solid #c3ccd6;border-radius:6px;font-size:13px}
.adj input{width:100px;text-align:right}
.totbar{display:flex;flex-direction:column;gap:3px;align-items:flex-end;margin:6px 0 14px;font-size:13px}
.totbar .trow{display:flex;gap:24px;min-width:260px;justify-content:space-between}
.totbar .grand{font-weight:800;color:#12233b;border-top:1px solid #cfd8dd;padding-top:5px;margin-top:3px}
.totbar .flag{background:#fbe6e6;color:#b3261e;border-radius:7px;padding:6px 11px;font-weight:700;align-self:stretch;text-align:center}
.prevwrap{margin:8px 0 16px}
.prevhd{display:flex;align-items:center;gap:12px;margin-bottom:6px;font-size:12.5px;color:#7a8794;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.prevframe{width:100%;height:420px;border:1px solid #e6e9ee;border-radius:8px;background:#fff}
.confirmbar{display:flex;gap:10px;align-items:center}
';
	}

	private static function console_js( $rest, $nonce ) {
		$rest_js  = wp_json_encode( $rest );
		$nonce_js = wp_json_encode( $nonce );
		$marks_js = wp_json_encode( self::money_marks() );
		return 'const REST=' . $rest_js . ',NONCE=' . $nonce_js . ',MARKS=' . $marks_js . ';' . <<<'JS'

function msg(t,ok){var m=document.getElementById("msg");m.textContent=t;m.className="msg "+(ok?"ok":"err");m.hidden=false;if(m.scrollIntoView)m.scrollIntoView({block:"nearest"});}
function money(v){var p=Math.abs(v).toFixed(MARKS.places).split(".");return (v<0?"-":"")+MARKS.sign+p[0].replace(/\B(?=(\d{3})+$)/g,MARKS.group)+(p[1]?MARKS.point+p[1]:"");}
/* What was done is said on the page that is loaded again after it. */
function again(t){try{sessionStorage.setItem("zdz_docs_said",t);}catch(e){}location.reload();}
(function(){var t="";try{t=sessionStorage.getItem("zdz_docs_said")||"";sessionStorage.removeItem("zdz_docs_said");}catch(e){}if(t)msg(t,true);})();
async function api(p,b){try{const r=await fetch(REST+p,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":NONCE},body:JSON.stringify(b||{})});const j=await r.json().catch(function(){return null;});return {http:r.status,j:j};}catch(e){return {http:0,j:null};}}
/* No answer: it may have been done all the same, so nothing offers the same press again unlooked. */
function lost(r){return r.http===0||r.http>=500?" It may have gone through all the same: load this page again and look before you press again.":"";}
document.addEventListener("click",async function(e){
var b=e.target.closest("[data-act]");if(!b||b.disabled)return;var act=b.dataset.act,id=b.dataset.id,r;
if(act==="convert"){b.disabled=true;b.textContent="Converting…";r=await api("estimate/"+id+"/convert",{});if(r.j&&r.j.ok){again("Converted to invoice.");}else{b.disabled=false;b.textContent="Convert to invoice";msg(r.http===409&&r.j&&r.j.message?r.j.message:"Convert failed (HTTP "+r.http+")."+lost(r),false);}}
else if(act==="taxno"){var no=prompt("The customer's own tax number, for their paper. Leave it empty for none.",b.dataset.now);if(no===null)return;
b.disabled=true;r=await api(b.dataset.kind+"/"+id+"/tax-number",{tax_no:no});if(r.j&&r.j.ok){again("Tax number saved.");}else{b.disabled=false;msg("It could not be saved (HTTP "+r.http+")."+lost(r),false);}}
else if(act==="pay"){var row=document.querySelector('.payrow[data-for="'+id+'"]');if(row)row.style.display=(row.style.display==="none"?"":"none");}
else if(act==="savepay"){var w=b.closest(".payrow"),box=w.querySelector(".amt"),amt=parseFloat(box.value||"0"),due=parseFloat(box.dataset.due||"0");
if(!(amt>0)){msg("Type the amount that was paid.",false);box.focus();return;}
if(amt>due+0.004&&!confirm("That is "+money(amt-due)+" more than the "+money(due)+" still due. Record it all the same?"))return;
b.disabled=true;r=await api("invoice/"+id+"/payment",{amount:amt,method:w.querySelector(".method").value,note:w.querySelector(".note").value});
if(r.j&&r.j.ok){again("Payment of "+money(amt)+" recorded. "+money(r.j.amount_due)+" still due.");}else{b.disabled=false;msg("Payment failed (HTTP "+r.http+")."+lost(r),false);}}
});
JS;
	}
}
