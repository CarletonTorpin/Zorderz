<?php
/**
 * ZPREP_Shop_Notice — the bell notice to whoever a waiting shop order goes to. It clears itself.
 *
 *   one notice an order   to the person shop orders go to (ZPREP_Photo_Order::routers()), or, with nobody named, to each
 *                         manager (at most ZPREP_Photo_Order::MAX_ROUTERS). Never the sender, the shared device or an account
 *                         in Privacy View. A TEST order rings only the administrator that account may message.
 *   it clears itself      marked read the moment the order stops waiting: taken, given to someone, removed, or taken back.
 *                         So the bell never holds a notice about an order that no longer needs anyone, and reading it early
 *                         loses nothing: the order stands at the top of the list until somebody handles it.
 *   what it says          the title is safe on a lock screen (a push shows the title only). The message says who sent it,
 *                         its reference and how many pieces; never the order's name, which may be a customer's.
 *
 * Through ZDZ_Alert_Router only. With no router nothing is sent and nothing breaks: the order still waits in the list.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Shop_Notice {

	const TYPE = 'zprep_shop_order';
	/** Who each waiting order's notice went to ({ order id: user ids }), so it clears for them even if the setting changes. */
	const OPT_SENT  = 'zprep_shop_notice_to';
	const SENT_KEEP = 300;
	/** The kind of notice this is, in the alert router's settings: these notices alone. */
	const CATEGORY = 'shop_orders';

	public static function init(): void {
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'register_types' ) );
		add_filter( 'zdz_alert_role_category_grants', array( __CLASS__, 'grants' ) );
	}

	/**
	 * Being named to take shop orders is enough to be told of one: by default a role in the field or on the floor gets no
	 * bell at all. The roles of the people named get the bell and push for CATEGORY, which holds these notices and no
	 * other, and they are sent to nobody but the people named. The site's own switches and each person's choices stand
	 * over this as over any notice.
	 */
	public static function grants( $grants ) {
		$grants = is_array( $grants ) ? $grants : array();
		foreach ( ZPREP_Photo_Order::routers() as $uid ) {
			$u = get_userdata( $uid );
			foreach ( $u ? (array) $u->roles : array() as $role ) {
				$had             = $grants[ $role ] ?? array();
				$grants[ $role ] = is_array( $had ) ? $had : array();
				$grants[ $role ][ self::CATEGORY ] = array( 'in_app', 'push' );
			}
		}
		return $grants;
	}

	public static function register_types( $router ): void {
		if ( ! is_object( $router ) || ! method_exists( $router, 'register_type' ) ) {
			return;
		}
		$router->register_type( self::TYPE, array(
			'label'            => __( 'A shop order is waiting', 'zorderz' ),
			'description'      => __( 'The shop sent an order for you to cut or give to someone. It clears itself once the order is taken or removed.', 'zorderz' ),
			'default_channels' => array( 'in_app', 'push' ),
			'source_plugin'    => 'prep',
			'category'         => self::CATEGORY,
		) );
	}

	/** Who is told that an order from $sender is waiting. */
	public static function recipients( int $sender ): array {
		if ( $sender > 0 && class_exists( 'ZPREP_Privacy_View' ) && ZPREP_Privacy_View::on( $sender ) ) {
			$admin = ZPREP_Privacy_View::admin_id(); // a test order: the account's own administrator, or nobody
			return $admin > 0 && $admin !== $sender ? array( $admin ) : array();
		}
		$to = ZPREP_Photo_Order::routers();
		$to = $to ? $to : ZPREP_Photo_Order::managers( ZPREP_Photo_Order::MAX_ROUTERS + 1 ); // one more, in case the sender is among them
		$to = array_filter( $to, static function ( $u ) use ( $sender ) { return $u !== $sender && ! ZPREP_Photo_Order::excluded( $u ); } );
		return array_slice( array_values( $to ), 0, ZPREP_Photo_Order::MAX_ROUTERS );
	}

	/** The words of the notice. Never the order's name. */
	public static function message( array $row, int $sender, int $pieces ): string {
		$who = self::first_name( $sender );
		$who = '' !== $who ? $who : __( 'The shop', 'zorderz' );
		$ref = trim( (string) ( $row['ref_code'] ?? '' ) );
		/* translators: %d: pieces. */
		$n = $pieces > 0 ? sprintf( _n( '%d piece', '%d pieces', $pieces, 'zorderz' ), $pieces ) : __( 'an order', 'zorderz' );
		return '' !== $ref
			/* translators: 1: a person, 2: an order's reference, 3: how many pieces. */
			? sprintf( __( '%1$s sent order %2$s: %3$s. Cut it or give it to someone in Prep.', 'zorderz' ), $who, $ref, $n )
			/* translators: 1: a person, 2: how many pieces. */
			: sprintf( __( '%1$s sent %2$s. Cut it or give it to someone in Prep.', 'zorderz' ), $who, $n );
	}

	private static function first_name( int $uid ): string {
		$first = $uid > 0 ? trim( (string) get_user_meta( $uid, 'first_name', true ) ) : '';
		if ( '' !== $first ) {
			return $first;
		}
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		$d = $u ? trim( (string) $u->display_name ) : '';
		return '' === $d ? '' : (string) preg_split( '/\s+/', $d )[0];
	}

	/** An order was sent and waits: tell its people, once each. Never throws. */
	public static function sent( ?array $row, int $sender ): void {
		if ( ! ZPREP_Remakes::is_asked( $row ) || ! class_exists( 'ZDZ_Alert_Router' ) ) {
			return;
		}
		try {
			$id = (int) $row['id'];
			$to = self::recipients( $sender );
			if ( ! $to ) {
				return;
			}
			$sent        = self::kept();
			$sent[ $id ] = $to;
			update_option( self::OPT_SENT, array_slice( $sent, -self::SENT_KEEP, null, true ), false );
			$words = self::message( $row, $sender, (int) ZPREP_Remakes::figures( $row )['pieces'] );
			foreach ( $to as $uid ) {
				try {
					ZDZ_Alert_Router::send( self::TYPE, $uid, __( 'A shop order is waiting for you', 'zorderz' ), $words, array(
						'plugin'    => 'prep',
						'source_id' => $id,
						'sender_id' => $sender,
						'url'       => home_url( '/' ),
						'push_body' => __( 'Tap to open Prep.', 'zorderz' ),
					) );
				} catch ( \Throwable $e ) { // one that fails keeps nobody else from being told
					self::failed( 'sent', $e );
				}
			}
		} catch ( \Throwable $e ) {
			self::failed( 'sent', $e );
		}
	}

	private static function failed( string $what, \Throwable $e ): void {
		error_log( 'Prep [shop order] a notice was not ' . $what . ': ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the class of the error only.
	}

	/** An order stopped waiting: every unread notice about it is marked read, for whoever it went to. Never throws. */
	public static function clear( int $id ): int {
		if ( $id <= 0 || ! class_exists( 'ZDZ_Alert_Router' ) ) {
			return 0;
		}
		$done = 0;
		try {
			$sent = self::kept();
			foreach ( (array) ( $sent[ $id ] ?? array() ) as $uid ) {
				foreach ( ZDZ_Alert_Router::get_notifications( (int) $uid, true, 200 ) as $n ) {
					$n = (array) $n;
					if ( self::TYPE === (string) ( $n['alert_type'] ?? '' ) && $id === (int) ( $n['source_id'] ?? 0 ) && ZDZ_Alert_Router::mark_read( (int) $n['id'], (int) $uid ) ) {
						++$done;
					}
				}
			}
			if ( isset( $sent[ $id ] ) ) {
				unset( $sent[ $id ] );
				update_option( self::OPT_SENT, $sent, false );
			}
		} catch ( \Throwable $e ) {
			self::failed( 'cleared', $e );
		}
		return $done;
	}

	private static function kept(): array {
		$sent = get_option( self::OPT_SENT, array() );
		return is_array( $sent ) ? $sent : array();
	}
}
