<?php
/**
 * ZEST_Home_Day: what Estimates says on the day at the top of the home screen (the theme's ZDZ_Home_Start).
 *
 *   owed      what is still to come on the invoices, for somebody who sees prices
 *   waiting   the estimates a customer has and has not answered
 *   to send   the ones that are written and were never sent: a sentence with something to do in it
 *   to bill   the ones whose work is finished and that have no invoice, where this site makes the invoices
 *   a step    "Write your first estimate", until there is one
 *
 * The rows are the ones the person's own Open and Invoices lists show, so home never counts one they cannot open. Nothing is
 * asked of a billing system, and nothing is written.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Home_Day {

	public static function init(): void {
		add_filter( 'zdz_home_day', array( __CLASS__, 'say' ), 20, 2 );
		add_filter( 'zdz_home_has_work', array( __CLASS__, 'has_work' ) );
		add_filter( 'zest_to_bill', array( __CLASS__, 'bill_these' ), 10, 2 );
	}

	/** Is there an estimate here at all? */
	public static function has_work( $has = false ): bool {
		if ( $has ) {
			return true;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( 'SELECT id FROM ' . ZEST_DB::estimates_table() . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
	}

	/**
	 * How the open estimates divide: { waiting, to_send }. One whose customer has it and has said nothing waits; one with a
	 * price that was never sent is to be sent. One without a price is neither yet.
	 *
	 * @param array[] $rows this app's rows, each with `out` (the customer has it) and `total`
	 */
	public static function divide( array $rows ): array {
		$n = array( 'waiting' => 0, 'to_send' => 0 );
		foreach ( $rows as $r ) {
			if ( ! empty( $r['out'] ) ) {
				++$n['waiting'];
			} elseif ( (float) ( $r['total'] ?? 0 ) > 0.004 ) {
				++$n['to_send'];
			}
		}
		return $n;
	}

	/** What is still to come, and on how many invoices. A draft in the billing system is not owed yet; this site has no such state to wait for. */
	public static function owed( array $invoices ): array {
		$sum = 0.0;
		$n   = 0;
		foreach ( $invoices as $i ) {
			if ( (float) ( $i['owed'] ?? 0 ) > 0.004 && ( ! empty( $i['own'] ) || 'draft' !== ( $i['state'] ?? '' ) ) ) {
				$sum += (float) $i['owed'];
				++$n;
			}
		}
		return array( 'sum' => round( $sum, 2 ), 'n' => $n );
	}

	/** The ids of the finished work without an invoice that this site can make (ZEST_Sheet::own_invoice()), the oldest first, for whoever makes them. */
	private static function to_bill( int $uid ): array {
		if ( ! ZEST_Access::is_admin_tier( $uid ) || ! ZEST_Own_Invoice::here() ) {
			return array();
		}
		/** The estimates whose work is finished. Jobs answers. */
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) apply_filters( 'zest_work_done', array() ) ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT id FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $ids ) . ") AND converted_invoice_id = 0 AND billing_invoice_id = '' AND COALESCE( billing_doc_id, '' ) = '' AND doc_type = 'estimate' AND status <> 'void'" . ZEST_Access::real_sql() . ' ORDER BY id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app and int-cast ids
		return array_map( 'intval', (array) $rows );
	}

	/** Filter zest_to_bill: the same for Jobs, whose finished card has "Make the invoice". */
	public static function bill_these( $ids, $uid = 0 ): array {
		return array_merge( (array) $ids, self::to_bill( (int) $uid ) );
	}

	/** Filter zdz_home_day. */
	public static function say( $day, $uid = 0 ) {
		$uid = (int) $uid;
		if ( ! is_array( $day ) || ! ZDZ_Plugin_API::get_instance()->user_can_access_app( $uid, 'estimate-creator' ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on() ) ) {
			return $day;
		}
		$any            = self::has_work();
		$day['steps'][] = array( 'key' => 'estimate', 'label' => __( 'Write your first estimate', 'zorderz' ), 'done' => $any, 'app' => 'estimate-creator', 'open' => array( 'tab' => 'new' ), 'order' => 30 );
		if ( ! $any ) {
			return $day;
		}
		$open = ZEST_Lists::undecided( $uid );
		/** The estimates among these ids that work was begun on: the customer said yes, whatever the paper says. Jobs answers. */
		$begun = array_map( 'intval', (array) apply_filters( 'zest_work_begun', array(), array_column( $open, 'id' ) ) );
		$still = array_values( array_filter( $open, static function ( $r ) use ( $begun ) { return ! in_array( $r['id'], $begun, true ); } ) );
		$n     = self::divide( $still );
		if ( ZEST_Billing_View::sees_prices( $uid ) && ZEST_Access::is_admin_tier( $uid ) && ! ( class_exists( 'ZEST_Desk' ) && ZEST_Desk::links_live() ) ) {   // the desk's invoices are read over the network: no figure is better than one without them
			$book           = ZEST_Book::invoices();
			$owed           = self::owed( (array) ( $book['rows'] ?? array() ) );
			$day['tiles'][] = array( 'key' => 'owed', 'value' => $owed['sum'], 'money' => true, 'label' => __( 'Owed to you', 'zorderz' ), 'app' => 'estimate-creator', 'open' => array( 'tab' => 'invoices' ), 'order' => 10 );
		}
		$bill = self::to_bill( $uid );
		if ( $bill ) {
			$day['notes'][] = array(
				'key'   => 'to_bill',
				/* translators: %d: how many finished jobs */
				'text'  => sprintf( _n( '%d finished job has no invoice yet', '%d finished jobs have no invoice yet', count( $bill ), 'zorderz' ), count( $bill ) ),
				'app'   => 'estimate-creator',
				'open'  => array( 'estimate_id' => $bill[0], 'do' => 'bill' ),
				'order' => 8,
			);
		}
		$day['tiles'][] = array( 'key' => 'waiting', 'value' => $n['waiting'], 'label' => __( 'Waiting for a yes', 'zorderz' ), 'app' => 'estimate-creator', 'open' => array( 'tab' => 'open' ), 'order' => 20 );
		if ( $n['to_send'] > 0 ) {
			$one            = 1 === $n['to_send'] ? array_values( array_filter( $still, static function ( $r ) { return self::divide( array( $r ) )['to_send'] > 0; } ) ) : array();
			$day['notes'][] = array(
				'key'   => 'to_send',
				/* translators: %d: how many estimates */
				'text'  => sprintf( _n( '%d estimate is not sent yet', '%d estimates are not sent yet', $n['to_send'], 'zorderz' ), $n['to_send'] ),
				'app'   => 'estimate-creator',
				'open'  => array( 'tab' => 'open' ) + ( $one ? array( 'estimate_id' => (int) $one[0]['id'], 'do' => 'send' ) : array() ),
				'order' => 20,
			);
		}
		return $day;
	}
}
