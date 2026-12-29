<?php
/**
 * ZANA_Dotplot_Source: an invoice made and an invoice paid, as dots by day (Dot Plot): the last steps of a sale, after the
 * estimate written, sent, and accepted that Estimates shows. From this site's copy of the billing system only, so a plot
 * never waits for it; when the copy is behind, the plot is too.
 *
 * WHAT COUNTS is what the chat's own figures count (ZANA_Ledger_Figures): invoices dated that day with an amount, drafts
 * and deleted ones left out; paid ones on the day the last of it was paid, once nothing is owed.
 *
 * WHOSE. The salesperson code on the invoice, or the one Commission was told by hand. An invoice that carries two codes is on both
 * people's rows, as it is in each one's own count; one without a code, or whose code belongs to nobody here or to two people, is on
 * nobody's.
 *
 * That an invoice was paid is about money: only somebody who sees the company's revenue, or, on their own row, their own
 * commission, is shown it. No amount goes with either.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Dotplot_Source {

	public static function sources( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();
		if ( ! ZANA_Copy_First::kept( 'invoices' ) ) {
			return $sources; // no copy yet: nothing to offer, rather than an empty plot that looks like no sales
		}
		foreach ( array( 'invoice.raised' => array( __( 'Invoiced', 'zorderz' ), 6, false ), 'invoice.paid' => array( __( 'Invoice paid', 'zorderz' ), 7, true ) ) as $key => list( $label, $stage, $money ) ) {
			$sources[] = array(
				'key'         => $key,
				'label'       => $label,
				'entities'    => array( 'party' ),
				'family'      => 'sale',
				'stage'       => (string) $stage,
				'money_class' => $money,
				'marks'       => array( 'nobody' => true, 'count' => array( __CLASS__, 'count' ) ),
			);
		}
		return $sources;
	}

	public static function count( array $q, array $mark ): array {
		$paid = 'invoice.paid' === $mark['key'];
		$of   = ZDP_Marks::who( 'code', false, $q )['row'];
		$sum  = array();
		foreach ( ZANA_Ledger_Figures::rows( 'invoices', array( $q['from'], $q['to'] ), $paid ? 'paid' : '' ) as $r ) {
			if ( (float) $r['amount'] <= 0 || ( $paid && (float) ( $r['outstanding'] ?? 0 ) > 0.004 ) ) {
				continue;
			}
			$rows = array();
			foreach ( ZANA_Ledger_Access::clean_codes( array( (string) ( $r['rep_code'] ?? '' ) ) ) as $code ) {
				$key = $of[ strtolower( $code ) ] ?? null;
				if ( null !== $key ) {
					$rows[ $key ] = true;
				}
			}
			if ( ! $rows ) {
				// Somebody else's invoice is not nobody's: only an administrator's plot knows everybody's codes.
				if ( 'all' !== $q['tier'] && self::is_somebodys( (string) ( $r['rep_code'] ?? '' ) ) ) {
					continue;
				}
				$rows[ ZDP_Marks::NOBODY ] = true;
			}
			$day = ZANA_Ledger_Figures::date_of( $r, $paid ? 'paid' : '' );
			foreach ( array_keys( $rows ) as $key ) {
				$sum[ $key . '|' . $day ] = ( $sum[ $key . '|' . $day ] ?? 0 ) + 1;
			}
		}
		return array( 'rows' => ZDP_Marks::rows_of( $sum ) );
	}

	private static function is_somebodys( string $codes ): bool {
		return (bool) array_intersect_key( ZANA_Ledger_Access::rep_map(), array_flip( ZANA_Ledger_Access::clean_codes( array( $codes ) ) ) );
	}
}
add_filter( 'zdz_report_sources', array( 'ZANA_Dotplot_Source', 'sources' ) );
