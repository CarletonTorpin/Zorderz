<?php
/**
 * ZRCPT_Guards: the pure decisions that keep one customer's receipt on that customer's
 * paperwork and photos.
 *
 *   - partition_invoices(): a receipt is for ONE billing customer. The first kept invoice
 *     fixes that customer; a later invoice of a different (or unconfirmable) customer is
 *     dropped, failing closed. When the receipt is bound to an item tag, invoices that do
 *     not carry the tag are dropped too, but that topic filter fails open: if it would drop
 *     every invoice, all are kept, so a receipt is never emitted empty.
 *   - link_write_allowed(): the last check before the receipt's public link is written
 *     onto a billing document. Blanking a link line is always allowed; writing one needs
 *     the receipt's customer and the document's customer to be known and equal.
 *   - doc_number(), same_number(): an invoice is known by its whole number, exactly as the
 *     billing system writes it. A-1001 and B-1001 are two invoices, often two customers'.
 *   - reuse_allowed(): which receipt page a generate updates. A page found by one of this
 *     job's invoice numbers is the same job and is reused (its link stays the same). A page
 *     found only by address or slug that is bound to OTHER invoices is a different job at
 *     the same place: a new page is made, so the second job never takes over the link the
 *     first job's customer already has.
 *
 *   - photo_address(): the photos of a receipt page are asked for over https.
 *
 * No WordPress calls: every input is passed in, so each rule is a unit test.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZRCPT_Guards {

	/**
	 * A photo's address as a receipt page keeps it: https, so that no browser holds it back as mixed content. A site
	 * that has no https itself (a practice site on somebody's own computer) keeps http, or its photos could not load.
	 *
	 * @param string $url  The photo's whole address.
	 * @param string $home The site's own address.
	 */
	public static function photo_address( string $url, string $home ): string {
		return 0 === stripos( $home, 'http://' ) && 0 === stripos( $url, rtrim( $home, '/' ) . '/' ) ? $url : (string) preg_replace( '/^http:\/\//i', 'https://', $url );
	}

	/**
	 * May the receipt link be written onto a document of customer $doc_customer_id?
	 *
	 * @param string $receipt_url         The link being written ('' = blank the line).
	 * @param string $expected_customer_id The receipt's billing customer id ('' = unresolved).
	 * @param string $doc_customer_id      The document's billing customer id ('' = unknown).
	 */
	public static function link_write_allowed( string $receipt_url, string $expected_customer_id, string $doc_customer_id ): bool {
		if ( '' === $receipt_url ) {
			return true; // removing a link never exposes anything
		}
		$expected_customer_id = trim( $expected_customer_id );
		$doc_customer_id      = trim( $doc_customer_id );
		return '' !== $expected_customer_id && '' !== $doc_customer_id && $doc_customer_id === $expected_customer_id;
	}

	/**
	 * Partition a receipt's source invoices.
	 *
	 * @param array    $docs        number => billing document (array with 'customerid'), in the
	 *                              order the reviewer chose; a number with no document is skipped.
	 * @param bool     $tag_only    true when the receipt is bound to an item tag.
	 * @param callable $matches_tag fn( array $doc ): bool — does the document carry the tag.
	 * @return array{kept:string[],anchor:string,dropped_tag:string[],dropped_customer:string[],fail_open:bool}
	 */
	public static function partition_invoices( array $docs, bool $tag_only, callable $matches_tag ): array {
		$kept    = array();
		$anchor  = '';
		$have    = false;
		$drop_t  = array();
		$drop_c  = array();
		foreach ( $docs as $num => $doc ) {
			$num = (string) $num;
			if ( ! is_array( $doc ) || empty( $doc ) ) {
				continue;
			}
			if ( $tag_only && ! $matches_tag( $doc ) ) {
				$drop_t[] = $num;
				continue;
			}
			$cid = trim( (string) ( $doc['customerid'] ?? '' ) );
			if ( $have && $cid !== $anchor ) {
				$drop_c[] = $num;
				continue;
			}
			if ( ! $have ) {
				$have   = true;
				$anchor = $cid;
			}
			$kept[] = $num;
		}
		$fail_open = false;
		if ( empty( $kept ) && ! empty( $drop_t ) ) {
			// The topic filter alone dropped everything: keep the set rather than emit an
			// empty receipt. No identity drop can have happened (that needs a kept anchor),
			// and link_write_allowed() still guards every write.
			$fail_open = true;
			$kept      = array();
			$anchor    = '';
			$have      = false;
			foreach ( $docs as $num => $doc ) {
				if ( ! is_array( $doc ) || empty( $doc ) ) {
					continue;
				}
				$cid = trim( (string) ( $doc['customerid'] ?? '' ) );
				if ( $have && $cid !== $anchor ) {
					$drop_c[] = (string) $num;
					continue;
				}
				if ( ! $have ) {
					$have   = true;
					$anchor = $cid;
				}
				$kept[] = (string) $num;
			}
			$drop_t = array();
		}
		return array(
			'kept'             => $kept,
			'anchor'           => $anchor,
			'dropped_tag'      => $drop_t,
			'dropped_customer' => $drop_c,
			'fail_open'        => $fail_open,
		);
	}

	/**
	 * May a generate for $want invoice numbers update an existing receipt page?
	 *
	 * @param bool  $matched_by_invoice the page was found by one of $want's invoice numbers.
	 * @param array $bound              invoice numbers the page is bound to (may be empty).
	 * @param array $want               invoice numbers this generate is for.
	 * @param bool  $digits_kept        the page keeps the digits of its numbers only (see same_number()).
	 */
	public static function reuse_allowed( bool $matched_by_invoice, array $bound, array $want, bool $digits_kept = false ): bool {
		if ( $matched_by_invoice ) {
			return true;
		}
		$bound = self::doc_numbers( $bound );
		if ( empty( $bound ) ) {
			return true; // an unbound page (saved before pages were bound to invoices)
		}
		foreach ( self::doc_numbers( $want ) as $w ) {
			foreach ( $bound as $b ) {
				if ( self::same_number( $b, $w, $digits_kept ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * A document's number as Receipts keeps it: as the billing system writes it (1001, INV-1001), without a "#" in
	 * front. '' when there is no digit in it.
	 */
	public static function doc_number( $number ): string {
		$n = is_scalar( $number ) ? (string) preg_replace( '/[\x00-\x20\x7F<>"\'`\\\\]+/', ' ', (string) $number ) : '';
		$n = trim( $n, ' #' );
		return strlen( $n ) <= 60 && preg_match( '/\d/', $n ) ? $n : '';
	}

	/** Those of a list, empties and repeats dropped. @return string[] */
	public static function doc_numbers( array $numbers ): array {
		return array_values( array_unique( array_filter( array_map( array( __CLASS__, 'doc_number' ), $numbers ), 'strlen' ) ) );
	}

	/**
	 * Are these the same document's number? Capital and small letters count as the same.
	 *
	 * @param bool $digits_kept $kept is from a receipt that keeps only the digits of its numbers, so "1001" may have
	 *                          been INV-1001. That is all such a receipt can say.
	 */
	public static function same_number( string $kept, string $want, bool $digits_kept = false ): bool {
		if ( '' === $kept || '' === $want ) {
			return false;
		}
		return 0 === strcasecmp( $kept, $want ) || ( $digits_kept && $kept === preg_replace( '/[^0-9]/', '', $want ) );
	}
}
