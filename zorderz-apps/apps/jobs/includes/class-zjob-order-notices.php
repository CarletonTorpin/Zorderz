<?php
/**
 * ZJOB_Order_Notices — people hear of a material order when it becomes their turn, or when it moved on.
 *
 * Two people have to agree on an order, so each hears of the other, through the platform's alert router (the bell, and a
 * push where the person allows it; kind "jobs"):
 *
 *   asked       shop stock was asked for, or changed after it was approved       who answers such requests
 *   sold        confirmed as sold                                                the people who check and order materials
 *   checked     confirmed as checked                                             the seller, and who started the order
 *   ordered     marked ordered: the PO, how, by whom, and the day                both of them, who confirmed it, and whoever
 *   reopened    "Ordered" was taken back                                         does the work on the Project's jobs
 *   approved    a request for shop stock was answered, with the words said       whoever asked
 *   declined
 *
 * Never the person who did it, never the shared device, and never somebody who could not open the order. A title names no
 * customer (it stands on a lock screen); the words do. The same words to the same person are not sent twice in ten minutes.
 * No amount, and no access code. A notice that cannot be sent never fails what the person did.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Order_Notices {

	const TYPE = 'zjob_material_order';

	const MAX_PEOPLE = 12;

	public static function init(): void {
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'register_type' ) );
	}

	public static function register_type( $router ): void {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::TYPE, array(
				'label'            => __( 'Material orders', 'zorderz' ),
				'description'      => __( 'A material order was asked for, confirmed, ordered, approved, or declined, and it concerns you.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),
				'source_plugin'    => 'jobs',
				'category'         => 'jobs',
			) );
		}
	}

	/* ------------------------------------------------------------------ who */

	/** The site's administrators, who do each of these while nobody is named for it. @return int[] */
	private static function administrators(): array {
		if ( ! function_exists( 'get_users' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) get_users( array( 'role__in' => array( 'administrator', 'zdz_owner', 'zdz_admin' ), 'fields' => 'ID', 'number' => 50 ) ) as $u ) {
			$id = (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
			if ( ZJOB_Project_Orders::site_admin( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Whom an event concerns, before anybody is left out. $order as it stands after the event.
	 *
	 * @return int[]
	 */
	public static function concerned( string $event, array $order, array $project ): array {
		$by    = static function ( string $k ) use ( $order ): int {
			return is_array( $order[ $k ] ?? null ) ? (int) ( $order[ $k ]['by'] ?? 0 ) : 0;
		};
		$asker = (int) ( $order['created_by'] ?? 0 );
		if ( 'asked' === $event ) {
			return ZJOB_Project_Orders::approvers() ?: self::administrators();
		}
		if ( in_array( $event, array( 'approved', 'declined' ), true ) ) {
			return array( $asker );
		}
		$operators = ZJOB_Project_Orders::operators() ?: self::administrators();
		if ( 'sold' === $event ) {
			return array_merge( $operators, array( $asker ) );
		}
		$out = array( $asker, $by( 'seller_ok' ) );
		if ( ! ZJOB_Project_Orders::is_stock( $order ) ) {
			$seller = class_exists( 'ZJOB_Project_People' ) ? (int) ( ZJOB_Project_People::confirmed( (string) $project['id'] )['seller']['user_id'] ?? 0 ) : 0;
			$out[]  = $seller > 0 ? $seller : (int) ( $project['created_by'] ?? 0 );
		}
		if ( in_array( $event, array( 'ordered', 'reopened' ), true ) ) {
			$out[] = $by( 'operator_ok' );
			foreach ( ZJOB_Project_Orders::is_stock( $order ) || ! class_exists( 'Zjob_Project' ) ? array() : (array) Zjob_Project::jobs_for( (string) $project['id'] ) as $j ) {
				$out[] = 'cancelled' === (string) ( $j['status'] ?? '' ) ? 0 : (int) ( $j['assigned_user_id'] ?? 0 );
			}
		}
		return $out;
	}

	/** May this person be told: a real person, who could open the order from the notice? */
	private static function may_hear( int $uid, array $order, array $project ): bool {
		if ( $uid <= 0 || ! ( class_exists( 'ZJOB_My_Next' ) ? ZJOB_My_Next::is_person( $uid ) : true ) || ! function_exists( 'get_userdata' ) || ! get_userdata( $uid ) ) {
			return false;
		}
		if ( ZJOB_Project_Orders::is_stock( $order ) ) {
			return ZJOB_Project_Orders::desk_ok( $uid );
		}
		if ( class_exists( 'ZJOB_Project_PV_Test' ) && ! ZJOB_Project_PV_Test::sees( $uid, $project ) ) {
			return false; // a test of an account in Privacy View concerns only the two of it
		}
		return ZJOB_Accept_Notice::can_open( $uid, $project );
	}

	/* ------------------------------------------------------------------ the words */

	/** The title: what happened, and the Project's code. Never a customer. */
	private static function title( string $event, array $project ): string {
		$t = array(
			'asked'    => __( 'Shop stock was asked for', 'zorderz' ),
			'sold'     => __( 'A material order to check', 'zorderz' ),
			'checked'  => __( 'Your material order was checked', 'zorderz' ),
			'ordered'  => __( 'Materials were ordered', 'zorderz' ),
			'reopened' => __( 'A material order is open again', 'zorderz' ),
			'approved' => __( 'Your request for shop stock was approved', 'zorderz' ),
			'declined' => __( 'Your request for shop stock was declined', 'zorderz' ),
		)[ $event ] ?? '';
		$code = trim( (string) ( $project['human_code'] ?? '' ) );
		return $t . ( '' !== $code && '' !== $t ? ' (' . $code . ')' : '' );
	}

	/**
	 * What happened, in words. $by is the first name of whoever did it.
	 *
	 * @param array $more event 'asked': why, changed; 'sold' and 'checked': other (the first name on the other side), diff
	 *                    (compare()); 'ordered': placed_by, via, day (in words); 'approved' and 'declined': answer
	 */
	public static function words( string $event, array $order, string $by, array $more = array() ): string {
		$form = ZJOB_Project_Orders::form( (string) $order['form'] );
		$name = $form ? ZJOB_Order_Fill::short( $form ) : (string) $order['form'];
		$po   = (string) ( $order['po'] ?? '' );
		$by   = '' !== $by ? $by : __( 'Somebody', 'zorderz' );
		$tail = static function ( string $s ): string {
			return '' === $s ? '' : ' "' . rtrim( $s, '. ' ) . '".';
		};
		switch ( $event ) {
			case 'asked':
				return ( ! empty( $more['changed'] )
					/* translators: 1: a first name, 2: an order form's name */
					? sprintf( __( '%1$s changed the shop-stock order "%2$s" after it was approved. It needs your answer again.', 'zorderz' ), $by, $name )
					/* translators: 1: a first name, 2: an order form's name */
					: sprintf( __( '%1$s asks for shop stock (%2$s):', 'zorderz' ), $by, $name ) ) . ( empty( $more['changed'] ) ? $tail( (string) ( $more['why'] ?? '' ) ) : '' );
			case 'approved':
				/* translators: 1: a first name, 2: a purchase order number */
				return sprintf( __( '%1$s approved it. Its PO is %2$s.', 'zorderz' ), $by, $po ) . $tail( (string) ( $more['answer'] ?? '' ) );
			case 'declined':
				/* translators: %s: a first name */
				return sprintf( __( '%s declined it:', 'zorderz' ), $by ) . $tail( (string) ( $more['answer'] ?? '' ) );
			case 'reopened':
				/* translators: 1: a first name, 2: an order form's name */
				return sprintf( __( '%1$s took back "Ordered" on the order "%2$s". It is open again.', 'zorderz' ), $by, $name );
			case 'ordered':
				$via = ZJOB_Project_Orders::via_labels()[ (string) ( $more['via'] ?? '' ) ] ?? '';
				/* translators: 1: an order form's name, 2: "PO-1001" or "no PO" */
				$out = sprintf( __( 'The order "%1$s" was placed on %2$s', 'zorderz' ), $name, '' !== $po ? $po : __( 'no PO', 'zorderz' ) );
				/* translators: 1: "at the counter", 2: a first name, 3: a day */
				return $out . ': ' . trim( sprintf( __( '%1$s by %2$s, %3$s.', 'zorderz' ), $via, (string) ( $more['placed_by'] ?? '' ), (string) ( $more['day'] ?? '' ) ) );
		}
		$body = (array) ( $order[ 'sold' === $event ? 'seller_ok' : 'operator_ok' ]['body'] ?? $order['body'] );
		$n    = count( (array) ( $body['units'] ?? array() ) ) + count( (array) ( $body['parts'] ?? array() ) );
		$out  = 'sold' === $event
			/* translators: 1: a first name, 2: an order form's name, 3: how many lines */
			? sprintf( _n( '%1$s confirmed the order "%2$s" as sold: %3$d line.', '%1$s confirmed the order "%2$s" as sold: %3$d lines.', $n, 'zorderz' ), $by, $name, $n )
			/* translators: 1: a first name, 2: an order form's name, 3: how many lines */
			: sprintf( _n( '%1$s checked the order "%2$s": %3$d line.', '%1$s checked the order "%2$s": %3$d lines.', $n, 'zorderz' ), $by, $name, $n );
		if ( ! isset( $more['diff'] ) ) {
			return $out . ' ' . ( 'sold' === $event ? __( 'It waits to be checked.', 'zorderz' ) : __( 'The seller has not confirmed it yet.', 'zorderz' ) );
		}
		$other = '' !== (string) ( $more['other'] ?? '' ) ? (string) $more['other'] : __( 'the other side', 'zorderz' );
		return $out . ' ' . ( ! $more['diff']
			/* translators: %s: a first name */
			? sprintf( __( 'It matches what %s confirmed.', 'zorderz' ), $other )
			/* translators: 1: a first name, 2: the differences in words */
			: sprintf( __( 'It differs from what %1$s confirmed (theirs first, now this): %2$s', 'zorderz' ), $other, ZJOB_Project_Orders::diff_words( $more['diff'] ) ) );
	}

	/* ------------------------------------------------------------------ telling them */

	/** Tell everybody an event concerns. @return int how many were told */
	public static function tell( string $event, array $order, array $project, int $actor, array $more = array() ): int {
		$n = 0;
		try {
			$title = self::title( $event, $project );
			if ( '' === $title || ! class_exists( 'ZDZ_Alert_Router' ) || ! class_exists( 'ZJOB_Accept_Notice' ) ) {
				return 0;
			}
			$stock    = ZJOB_Project_Orders::is_stock( $order );
			$customer = trim( (string) ( $project['customer_name'] ?? '' ) );
			$text     = ( ! $stock && '' !== $customer ? $customer . '. ' : '' ) . self::words( $event, $order, ZJOB_Accept_Notice::first_name_of( $actor ), $more );
			$text     = class_exists( 'ZJOB_Sealed' ) ? (string) ZJOB_Sealed::cut( $text ) : $text;
			foreach ( array_unique( array_map( 'intval', self::concerned( $event, $order, $project ) ) ) as $uid ) {
				if ( $uid === $actor || ! self::may_hear( $uid, $order, $project ) ) {
					continue;
				}
				$once = 'zjob_on_' . md5( $uid . '|' . (int) $order['id'] . '|' . $title . '|' . $text );
				if ( get_transient( $once ) ) {
					continue;
				}
				set_transient( $once, 1, 600 );
				if ( ZDZ_Alert_Router::send( self::TYPE, $uid, $title, $text, array(
					'plugin'     => 'jobs',
					'source_id'  => (int) $order['id'],
					'project_id' => $stock ? '' : (string) $project['id'],
					'url'        => $stock ? ZJOB_Accept_Notice::link( 'desk', '' ) : ZJOB_Accept_Notice::link( (string) $project['id'], 'orders' ),
					'push_body'  => __( 'Tap to open it.', 'zorderz' ),
					'sender_id'  => $actor,
				) ) ) {
					$n++;
				}
				if ( $n >= self::MAX_PEOPLE ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a notice about a material order failed (' . get_class( $e ) . ').' );
		}
		return $n;
	}
}
