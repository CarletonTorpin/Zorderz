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

	/** A customer who has an estimate this many days and said nothing is asked once more. */
	const ASK_DAYS = 3;

	/** An invoice that did not go out is named for this long. */
	const SEND_DAYS = 60;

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

	/** Whose estimate is it, where it is the only one and one person runs everything; else ''. */
	private static function only( array $ids ): string {
		if ( 1 !== count( $ids ) || ! ZEST_Sheet::alone() ) {
			return '';
		}
		global $wpdb;
		return trim( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT customer_name FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', (int) reset( $ids ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
	}

	/** What one person began to write and did not save: it was read, and then the phone rang. Before the first estimate too. */
	private static function begun( int $uid ): array {
		$all = ZEST_Sheet::alone() && ZEST_Access::is_admin_tier( $uid ) ? ZEST_Usual::begun( $uid ) : array();
		if ( ! $all ) {
			return array();
		}
		$who = trim( (string) $all[0]['name'] );
		/* translators: %s: a customer's name */
		$of  = ! empty( $all[0]['billed'] ) ? __( 'You began an invoice for %s', 'zorderz' ) : __( 'You began an estimate for %s', 'zorderz' );
		$one = 1 === count( $all );
		return array( array(
			'key'   => 'begun',
			'text'  => $one ? ( '' !== $who ? sprintf( $of, $who ) : __( 'You began an estimate', 'zorderz' ) )
				/* translators: %d: how many estimates */
				: sprintf( _n( '%d estimate is begun and not saved', '%d estimates are begun and not saved', count( $all ), 'zorderz' ), count( $all ) ),
			'app'   => 'estimate-creator',
			'open'  => array_filter( array( 'tab' => 'new', 'reading' => $one ? (int) $all[0]['job'] : 0 ) ),
			'order' => 7,
		) );
	}

	/**
	 * Whom to write to once more, for somebody who works alone and has no office for it: whoever has not paid in time, whose invoice
	 * was made and never went out, and whoever has an estimate for some days and said nothing. One of a kind is named, and opens with the words ready.
	 *
	 * @param array[] $still the open estimates no work was begun on (ZEST_Lists::undecided())
	 */
	private static function chase( int $uid, array $still ): array {
		if ( ! ZEST_Sheet::alone() || ! ZEST_Own_Invoice::here() || ! ZEST_Access::is_admin_tier( $uid ) ) {
			return array();
		}
		global $wpdb;
		$out  = array();
		$name = static function ( array $r ): string { $n = trim( (string) $r['customer_name'] ); return '' !== $n ? $n : __( 'A customer', 'zorderz' ); };
		$late = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source_estimate_id, customer_name, total_amount, amount_paid FROM ' . ZEST_DB::invoices_table() . " WHERE status <> 'void' AND total_amount - amount_paid > 0.004 AND sent_at IS NOT NULL AND due_date < %s ORDER BY due_date, id LIMIT 50", ZEST_Book::today() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		if ( $late ) {
			$one   = 1 === count( $late ) && (int) $late[0]['source_estimate_id'] > 0;
			$out[] = array(
				'key'   => 'late_pay',
				/* translators: 1: a customer's name, 2: an amount of money */
				'text'  => $one ? sprintf( __( '%1$s has not paid yet: %2$s', 'zorderz' ), $name( $late[0] ), ZEST_Doc_Renderer::amount( ZEST_Own_Invoice::owed( $late[0] ) ) )
					/* translators: %d: how many invoices */
					: sprintf( _n( '%d invoice is not paid in time', '%d invoices are not paid in time', count( $late ), 'zorderz' ), count( $late ) ),
				'app'   => 'estimate-creator',
				'open'  => $one ? array( 'estimate_id' => (int) $late[0]['source_estimate_id'], 'do' => 'bill' ) : array( 'tab' => 'invoices' ),
				'order' => 6,
			);
		}
		$new = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source_estimate_id, customer_name, amount_paid FROM ' . ZEST_DB::invoices_table() . " WHERE status NOT IN ( 'void', 'draft' ) AND total_amount - amount_paid > 0.004 AND sent_at IS NULL AND source_estimate_id > 0 AND created_at >= %s ORDER BY id LIMIT 50", gmdate( 'Y-m-d H:i:s', time() - self::SEND_DAYS * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
		$new = array_values( array_filter( $new, static function ( $r ): bool {   // one that was made to note a deposit on goes out once the work is done
			$work = (float) $r['amount_paid'] > 0 ? apply_filters( 'zest_visit_of', null, (int) $r['source_estimate_id'] ) : null;
			return ! is_array( $work ) || ! empty( $work['done'] );
		} ) );
		if ( $new ) {   // made, and then the phone rang
			$one   = 1 === count( $new );
			$out[] = array(
				'key'   => 'bill_unsent',
				/* translators: %s: a customer's name */
				'text'  => $one ? sprintf( __( 'The invoice for %s is not sent yet', 'zorderz' ), $name( $new[0] ) )
					/* translators: %d: how many invoices */
					: sprintf( _n( '%d invoice is not sent yet', '%d invoices are not sent yet', count( $new ), 'zorderz' ), count( $new ) ),
				'app'   => 'estimate-creator',
				'open'  => $one ? array( 'estimate_id' => (int) $new[0]['source_estimate_id'], 'do' => 'bill' ) : array( 'tab' => 'invoices' ),
				'order' => 7,
			);
		}
		$ids   = array_map( 'intval', array_column( array_filter( $still, static function ( $r ) { return ! empty( $r['out'] ); } ), 'id' ) );
		$quiet = $ids ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, customer_name FROM ' . ZEST_DB::estimates_table() . ' WHERE id IN (' . implode( ',', $ids ) . ') AND sent_at < %s ORDER BY sent_at, id LIMIT 50', gmdate( 'Y-m-d H:i:s', time() - self::ASK_DAYS * DAY_IN_SECONDS ) ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app and whole numbers
		if ( $quiet ) {
			$one   = 1 === count( $quiet );
			$out[] = array(
				'key'   => 'no_answer',
				/* translators: %s: a customer's name */
				'text'  => $one ? sprintf( __( '%s has not answered yet. Ask again?', 'zorderz' ), $name( $quiet[0] ) )
					/* translators: %d: how many customers */
					: sprintf( _n( '%d customer has not answered yet', '%d customers have not answered yet', count( $quiet ), 'zorderz' ), count( $quiet ) ),
				'app'   => 'estimate-creator',
				'open'  => $one ? array( 'estimate_id' => (int) $quiet[0]['id'], 'do' => 'ask' ) : array( 'tab' => 'open' ),
				'order' => 30,
			);
		}
		return $out;
	}

	/** Filter zdz_home_day. */
	public static function say( $day, $uid = 0 ) {
		$uid = (int) $uid;
		if ( ! is_array( $day ) || ! ZDZ_Plugin_API::get_instance()->user_can_access_app( $uid, 'estimate-creator' ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on() ) ) {
			return $day;
		}
		$any            = self::has_work();
		$day['steps'][] = array( 'key' => 'estimate', 'label' => __( 'Write your first estimate', 'zorderz' ), 'done' => $any, 'app' => 'estimate-creator', 'open' => array( 'tab' => 'new' ), 'order' => 30 );
		$day['notes'] = array_merge( (array) ( $day['notes'] ?? array() ), self::begun( $uid ) );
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
				'text'  => '' !== self::only( $bill ) ? sprintf( /* translators: %s: a customer's name */ __( 'The job for %s is finished, and has no invoice yet', 'zorderz' ), self::only( $bill ) ) : sprintf( _n( '%d finished job has no invoice yet', '%d finished jobs have no invoice yet', count( $bill ), 'zorderz' ), count( $bill ) ),
				'app'   => 'estimate-creator',
				'open'  => array( 'estimate_id' => $bill[0], 'do' => 'bill' ),
				'order' => 8,
			);
		}
		$day['notes']   = array_merge( (array) ( $day['notes'] ?? array() ), self::chase( $uid, $still ) );
		$day['tiles'][] = array( 'key' => 'waiting', 'value' => $n['waiting'], 'label' => __( 'Waiting for a yes', 'zorderz' ), 'app' => 'estimate-creator', 'open' => array( 'tab' => 'open' ), 'order' => 20 );
		if ( $n['to_send'] > 0 ) {
			$one            = 1 === $n['to_send'] ? array_values( array_filter( $still, static function ( $r ) { return self::divide( array( $r ) )['to_send'] > 0; } ) ) : array();
			$day['notes'][] = array(
				'key'   => 'to_send',
				/* translators: %d: how many estimates */
				'text'  => $one && '' !== self::only( array( (int) $one[0]['id'] ) ) ? sprintf( /* translators: %s: a customer's name */ __( 'The estimate for %s is not sent yet', 'zorderz' ), self::only( array( (int) $one[0]['id'] ) ) ) : sprintf( _n( '%d estimate is not sent yet', '%d estimates are not sent yet', $n['to_send'], 'zorderz' ), $n['to_send'] ),
				'app'   => 'estimate-creator',
				'open'  => array( 'tab' => 'open' ) + ( $one ? array( 'estimate_id' => (int) $one[0]['id'], 'do' => 'send' ) : array() ),
				'order' => 20,
			);
		}
		return $day;
	}
}
