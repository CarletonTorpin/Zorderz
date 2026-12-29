<?php
/**
 * ZEST_Paper_Words - the words on an estimate and an invoice: "Prepared For", "Date of Issue", "Amount Due".
 *
 *   the app's own   say(), translated like every other word of the app
 *   the business's  option zest_paper_words { key: text, lang: "es" }, typed on Zorderz -> Settings ("Words on your paper")
 *                   or given by an Identity Pack (document-conventions.yml, estimate.words); a word left out is the app's
 *
 * One list for everything a customer reads: the printed page (ZEST_Doc_Renderer), and the Document desk's email, page, and
 * PDF, which ask own() with the words they print otherwise.
 *
 * lang() is the language the words are in, for the page's own mark: a browser reads the page aloud, breaks its words, and
 * offers to translate it by that.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Paper_Words {

	const OPTION = 'zest_paper_words';
	const LONGEST = 60;

	/** The app's own word for each key, translated. */
	public static function all(): array {
		return array(
			'estimate'        => __( 'Estimate', 'zorderz' ),
			'invoice'         => __( 'Invoice', 'zorderz' ),
			'prepared_for'    => __( 'Prepared For', 'zorderz' ),
			'billed_to'       => __( 'Billed To', 'zorderz' ),
			'ship_to'         => __( 'Ship To', 'zorderz' ),
			'customer_tax_no' => __( 'Tax number', 'zorderz' ),
			'estimate_date'   => __( 'Estimate Date', 'zorderz' ),
			'date_of_issue'   => __( 'Date of Issue', 'zorderz' ),
			'due_date'        => __( 'Due Date', 'zorderz' ),
			'estimate_number' => __( 'Estimate Number', 'zorderz' ),
			'invoice_number'  => __( 'Invoice Number', 'zorderz' ),
			'reference'       => __( 'Reference', 'zorderz' ),
			'description'     => __( 'Description', 'zorderz' ),
			'rate'            => __( 'Rate', 'zorderz' ),
			'qty'             => __( 'Qty', 'zorderz' ),
			'line_total'      => __( 'Line Total', 'zorderz' ),
			'subtotal'        => __( 'Subtotal', 'zorderz' ),
			'discount'        => __( 'Discount', 'zorderz' ),
			'shipping'        => __( 'Shipping', 'zorderz' ),
			'tax'             => __( 'Tax', 'zorderz' ),
			/* translators: between a tax and the amount it is worked out on: "VAT 19% on 840.34" */
			'tax_on'          => __( 'on', 'zorderz' ),
			/* translators: before a tax that is inside the prices: "Includes VAT 19% on 840.34" */
			'tax_inside'      => __( 'Includes', 'zorderz' ),
			'estimate_total'  => __( 'Estimate Total', 'zorderz' ),
			'total'           => __( 'Total', 'zorderz' ),
			'amount_paid'     => __( 'Amount Paid', 'zorderz' ),
			'amount_due'      => __( 'Amount Due', 'zorderz' ),
			'notes'           => __( 'Notes', 'zorderz' ),
			'terms'           => __( 'Terms', 'zorderz' ),
			'ways_to_pay'     => __( 'Ways to pay', 'zorderz' ),
			'print'           => __( 'Print / Save as PDF', 'zorderz' ),
		);
	}

	/**
	 * The business's words as a form or a pack gives them, checked: { words, why }. A word is one line of at most LONGEST
	 * characters; `lang` a language code. why: what could not be kept, '' when all of it could.
	 */
	public static function check( $v ): array {
		$known = self::all();
		$out   = array();
		$why   = '';
		foreach ( is_array( $v ) ? $v : array() as $k => $w ) {
			$k = (string) $k;
			$w = is_scalar( $w ) && ! is_bool( $w ) ? trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', (string) $w ) ) : '';
			if ( '' === $w ) {
				continue;   // the app's own
			}
			if ( 'lang' === $k ) {
				$w = str_replace( '_', '-', $w );
				if ( 1 === preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $w ) ) {
					$out['lang'] = $w;
				} else {
					$why = '' !== $why ? $why : __( 'The language of the words is a code such as es or pt-BR.', 'zorderz' );
				}
			} elseif ( ! isset( $known[ $k ] ) ) {
				/* translators: %s: a key of an Identity Pack */
				$why = '' !== $why ? $why : sprintf( __( 'There is no word "%s" on the paper.', 'zorderz' ), $k );
			} elseif ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $w ) : strlen( $w ) ) > self::LONGEST ) {
				/* translators: 1: a word of the paper, 2: how many characters */
				$why = '' !== $why ? $why : sprintf( __( 'What stands for "%1$s" has at most %2$d characters.', 'zorderz' ), $known[ $k ], self::LONGEST );
			} elseif ( $w !== $known[ $k ] ) {
				$out[ $k ] = $w;
			}
		}
		return array( 'words' => $out, 'why' => $why );
	}

	/** The business's own words: key => text (and lang); [] until it has some. */
	public static function mine(): array {
		return self::check( function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array() )['words'];
	}

	/** The word for this key: the business's, else the app's. */
	public static function say( string $key ): string {
		return self::mine()[ $key ] ?? ( self::all()[ $key ] ?? '' );
	}

	/** The business's word for this key, else $else as it is. */
	public static function own( string $key, string $else ): string {
		return self::mine()[ $key ] ?? $else;
	}

	/**
	 * The language the words are in, as a browser reads it: with words of the business's own, the language they were said to
	 * be in, else the Business Profile's; else the site's language where the app's words are translated into it, else "en".
	 */
	public static function lang(): string {
		$mine = self::mine();
		$site = str_replace( '_', '-', function_exists( 'get_locale' ) ? (string) get_locale() : 'en' );
		if ( isset( $mine['lang'] ) ) {
			return $mine['lang'];
		}
		$l = 'en';
		if ( $mine ) {
			$own = class_exists( 'ZDZ_Business_Profile' ) ? str_replace( '_', '-', (string) ZDZ_Business_Profile::get( 'locale.locale', '' ) ) : '';
			$l   = '' !== $own ? $own : $site;
		} elseif ( 'Invoice' !== self::all()['invoice'] || 'Billed To' !== self::all()['billed_to'] ) {
			$l = $site;
		}
		return 1 === preg_match( '/^([A-Za-z]{2,3})(?:-[A-Za-z0-9]{2,8})*\z/', $l, $m ) && 'en' !== strtolower( $m[1] ) ? $l : 'en';
	}
}
