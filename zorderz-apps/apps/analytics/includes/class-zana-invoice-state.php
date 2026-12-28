<?php
/**
 * ZANA_Invoice_State — one rule for "where does this invoice's money stand?". Pure.
 *
 * The billing system's numeric status says draft, sent, viewed or paid; "partial", "unpaid", "outstanding" and "overdue"
 * are not among them. So the payment state is read from the billing system's own words (v3_status, payment_status), the
 * amounts (paid / outstanding) and the due date. Of the numbers only the two that say paid are trusted for it (4, and 5 for
 * one collected from a saved card: ZDZ_Compensation::PAID_STATUS_CODES); draft, sent and viewed keep their numeric meaning.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Invoice_State {

	/** Filter words that mean a payment state rather than a status code. */
	const PAYMENT_WORDS = array( 'partial', 'unpaid', 'outstanding', 'overdue' );

	/** The plain status words' numeric meaning. */
	const STATUS_CODES = array( 'draft' => 0, 'sent' => 1, 'viewed' => 2, 'paid' => 4 );

	public static function is_payment_filter( $filter ): bool {
		return in_array( strtolower( trim( (string) $filter ) ), self::PAYMENT_WORDS, true );
	}

	/** Paid by the billing system's own word or number: also one it collected from a saved card (ZDZ_Compensation). */
	private static function says_paid( int $status, array $words ): bool {
		$codes = defined( 'ZDZ_Compensation::PAID_STATUS_CODES' ) ? ZDZ_Compensation::PAID_STATUS_CODES : array( 4, 5 );
		$paid  = method_exists( 'ZDZ_Compensation', 'paid_words' ) ? ZDZ_Compensation::paid_words() : array( 'paid', 'autopaid', 'auto-paid' );
		return in_array( $status, $codes, true ) || array() !== array_intersect( $words, $paid );
	}

	private static function money( $v ) {
		if ( is_array( $v ) ) {
			$v = $v['amount'] ?? null;
		}
		return ( null === $v || '' === $v ) ? null : (float) $v;
	}

	/** 'paid' | 'partial' | 'overdue' | 'outstanding' | 'draft'. $today: Y-m-d. */
	public static function payment_state( array $doc, string $today ): string {
		$status = (int) ( $doc['status'] ?? -1 );
		$ps     = strtolower( (string) ( $doc['payment_status'] ?? '' ) );
		$v3     = strtolower( (string) ( $doc['v3_status'] ?? '' ) );
		$paid   = self::money( $doc['paid'] ?? null );
		$out    = self::money( $doc['outstanding'] ?? null );
		$due    = (string) ( $doc['due_date'] ?? '' );
		$amt    = self::money( $doc['amount'] ?? null );
		if ( 'draft' === $v3 ) {
			return 'draft';
		}
		// nothing left to pay is paid: a paid-up invoice, one settled by a credit, a $0 invoice
		if ( self::says_paid( $status, array( $ps, $v3 ) )
			|| ! empty( $doc['date_paid'] ) || ( null !== $out && $out <= 0.004 )
			|| ( null === $out && null !== $paid && null !== $amt && $paid >= $amt - 0.004 && $amt > 0 ) ) {
			return 'paid';
		}
		$some_paid = null !== $paid && $paid > 0.004 && ( null !== $out ? $out > 0.004 : ( null === $amt || $paid < $amt - 0.004 ) );
		if ( 'partial' === $ps || 'partial' === $v3 || $some_paid ) {
			return 'partial';
		}
		if ( 'overdue' === $v3 || ( '' !== $due && $due < $today ) ) {
			return 'overdue';
		}
		return 'outstanding';
	}

	/** Does this invoice match a status filter word? Anything unknown is not a match. */
	public static function matches( array $doc, $filter, string $today ): bool {
		$f = strtolower( trim( (string) $filter ) );
		if ( '' === $f ) {
			return true;
		}
		if ( self::is_payment_filter( $f ) ) {
			$state = self::payment_state( $doc, $today );
			if ( 'partial' === $f || 'overdue' === $f ) {
				return $state === $f;
			}
			return in_array( $state, array( 'partial', 'overdue', 'outstanding' ), true );
		}
		if ( isset( self::STATUS_CODES[ $f ] ) ) {
			if ( 'paid' === $f && 'paid' === self::payment_state( $doc, $today ) ) {
				return true;
			}
			return (int) ( $doc['status'] ?? -1 ) === self::STATUS_CODES[ $f ];
		}
		return strtolower( (string) ( $doc['status'] ?? '' ) ) === $f;
	}
}
