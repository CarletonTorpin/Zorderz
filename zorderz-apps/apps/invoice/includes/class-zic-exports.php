<?php
/**
 * CSV export of invoices for the invoicing module.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIC_Exports {

	public static function handle_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do this.', 'zorderz' ) );
		}
		check_admin_referer( 'zic_export_csv' );
		$rows = (array) ZIC_DB::all_invoices_for_export();
		$pays = ZIC_DB::payments_for( array_column( $rows, 'id' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="zic-invoices-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		ZDZ_Csv::put(
			$out,
			array( 'id', 'token', 'client_name', 'client_email', 'description', 'amount', 'refunded', 'currency', 'freshbooks_invoice_id', 'status', 'created_at', 'paid_at', 'pay_url' )
		);
		foreach ( $rows as $r ) {
			$is = ZIC_Payment_Engine::standing( $r, $pays[ (int) $r['id'] ] ?? array() );   // as the Invoices page says it
			ZDZ_Csv::put(
				$out,
				array(
					$r['id'],
					$r['token'],
					ZIC_Links::client( $r ),
					$r['client_email'],
					$r['description'],
					ZIC_Money::plain( $r['amount_cents'], $r['currency'] ),
					ZIC_Money::plain( $is['back'], $is['by'] ? $is['by']['currency'] : $r['currency'] ),
					$r['currency'],
					$r['freshbooks_invoice_id'],
					$is['status'],
					get_date_from_gmt( (string) $r['created_at'] ),   // the site's time: a payment of the evening of the 31st is in that month
					empty( $r['paid_at'] ) ? '' : get_date_from_gmt( (string) $r['paid_at'] ),
					home_url( '/pay/' . $r['token'] ),
				)
			);
		}
		fclose( $out );
		exit;
	}
}
