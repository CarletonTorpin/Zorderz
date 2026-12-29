<?php
/**
 * ZEST_Desk_Door - from an opened estimate or invoice to the Document desk, in the same window (desk-layer.js).
 *
 * Two times the desk can do what Estimates cannot: a document of the desk stands for the estimate (it waits for the billing
 * system, or there is none), or the billing system does not answer and only the site's copy is on the screen. Then the desk
 * makes the invoice, takes a payment, sends it, and saves the PDF. On any other day there is no door: the billing system does
 * all of this.
 *
 * It opens nothing by itself: only somebody who may use the desk (ZEST_Desk::may_use()) and sees prices has the door, and the
 * desk decides again about the very document.
 *
 *   for_row( row, from, uid )       an estimate of this app; from: 'billing' when the billing system was read for it
 *   for_copy( kind, id, uid )       a document of the billing system, shown from the site's copy
 *   both: { what: { doc } or { old: { kind, id } }, label } or null
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Desk_Door {

	/** Every paper on the desk has its prices on it. */
	private static function may( int $uid ): bool {
		return class_exists( 'ZEST_Desk' ) && ZEST_Desk::may_use( $uid ) && ZEST_Billing_View::sees_prices( $uid );
	}

	/** The desk's document that stands for this estimate, or ''. */
	private static function doc_of( ?array $row ): string {
		$r = null !== $row && class_exists( 'ZEST_Away' ) ? ZEST_Away::stands_for( $row ) : null;
		return null !== $r ? (string) $r['doc_id'] : '';
	}

	/** Does the desk have this document of the billing system, for this person? */
	private static function has_old( string $kind, string $id, int $uid ): bool {
		return '' !== $id && class_exists( 'ZEST_Desk_Old' ) && ZEST_Desk_Old::allowed( $uid ) && null !== ZEST_Desk_Old::doc( $uid, $kind, $id, true );
	}

	private static function door( array $what, string $label ): array {
		return array( 'what' => $what, 'label' => $label );
	}

	public static function for_row( array $row, string $from, int $uid ): ?array {
		if ( 'void' === (string) ( $row['status'] ?? '' ) || ZEST_Access::is_pv_test( $row ) || ! self::may( $uid ) ) {
			return null;
		}
		$doc = self::doc_of( $row );
		if ( '' !== $doc ) {
			return self::door( array( 'doc' => $doc ), __( 'Make its invoice, or save a PDF', 'zorderz' ) );
		}
		$bid    = (string) ( $row['billing_doc_id'] ?? '' );
		$unread = 'billing' !== $from;
		if ( '' === $bid || ( ! $unread && ! ( class_exists( 'ZEST_Away' ) && ZEST_Away::is_silent( $uid ) ) ) || ! self::has_old( 'estimate', $bid, $uid ) ) {
			return null;
		}
		// an estimate that could not even be read is not sent from its own sheet
		return self::door( array( 'old' => array( 'kind' => 'estimate', 'id' => $bid ) ), $unread ? self::old_words( 'estimate' ) : __( 'Make its invoice, or save a PDF', 'zorderz' ) );
	}

	private static function old_words( string $kind ): string {
		return 'invoice' === $kind ? __( 'Send it, take a payment, or save a PDF', 'zorderz' ) : __( 'Send it, make its invoice, or save a PDF', 'zorderz' );
	}

	public static function for_copy( string $kind, string $id, int $uid ): ?array {
		if ( ! self::may( $uid ) ) {
			return null;
		}
		$doc = 'estimate' === $kind ? self::doc_of( ZEST_Billing_View::local_row( array( 'id' => $id ), 'estimate' ) ) : '';   // a change of it waits: that one is the newest
		if ( '' !== $doc ) {
			return self::door( array( 'doc' => $doc ), __( 'Make its invoice, or save a PDF', 'zorderz' ) );
		}
		return self::has_old( $kind, $id, $uid ) ? self::door( array( 'old' => array( 'kind' => $kind, 'id' => $id ) ), self::old_words( $kind ) ) : null;
	}
}
