<?php
/**
 * ZSTOCK_Access — who sees what things cost, and who keeps the supplier list.
 *
 * Both are for the owner and administrators: somebody who may manage the site, or whose first role is an administrator's
 * (ZDZ_User_Roles::is_admin_role()). The shared device and an account in Privacy View never have either.
 *
 * COSTS. What an item costs, what an order came to, and what the stock is worth. A business may open them to everyone who
 * has Stock (option `zstock_costs_for`).
 *
 * Hiding a figure on the page is not enough: strip_money() takes the money out of an answer before it is sent, at every
 * depth, and every answer of the app goes through it (ZSTOCK_Dashboard::answer()). A page shows a money column or tile
 * only when the figure is there.
 *
 * SUPPLIERS. The list decides whose mail can add orders under Incoming.
 *
 * In an Identity Pack: rules.yml `stock.costs_for`; parties.yml `suppliers`, the list itself.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSTOCK_Access {

	const COSTS_OPT = 'zstock_costs_for';

	/** Who sees costs: the owner and administrators, or everyone who has Stock. The first is what holds until somebody chooses. */
	const COSTS = array( 'admins', 'everyone' );

	/** Every key under which an answer of Stock may carry money. */
	const MONEY_KEYS = array( 'unit_cost', 'cost_per_unit', 'total_value', 'total', 'total_amount', 'subtotal', 'tax', 'estimated_cost', 'unit_price' );

	public static function clean_costs( $v ): string {
		return in_array( $v, self::COSTS, true ) ? $v : self::COSTS[0];
	}

	public static function costs_for(): string {
		return self::clean_costs( get_option( self::COSTS_OPT, self::COSTS[0] ) );
	}

	/** The owner or an administrator: may manage the site, or the first role is an administrator's. */
	public static function is_admin( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( user_can( $uid, 'manage_options' ) ) {
			return true;
		}
		$u    = get_userdata( $uid );
		$role = ( $u && ! empty( $u->roles ) ) ? (string) reset( $u->roles ) : '';
		return is_callable( array( 'ZDZ_User_Roles', 'is_admin_role' ) )
			? (bool) ZDZ_User_Roles::is_admin_role( $role )
			: in_array( $role, array( 'administrator', 'zdz_owner', 'zdz_admin' ), true );
	}

	/** An account that sees nothing of the business's money, whatever its role: nobody, the shared device, Privacy View. */
	private static function never( int $uid ): bool {
		return $uid <= 0 || ZSTOCK_Orders::is_kiosk( $uid )
			|| ( is_callable( array( 'ZDZ_Privacy_View', 'is_on' ) ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	/** May this person see costs, order totals, and the value of the stock? */
	public static function sees_money( int $uid ): bool {
		return ! self::never( $uid ) && ( 'everyone' === self::costs_for() || self::is_admin( $uid ) );
	}

	/** May this person see and change the supplier list? */
	public static function keeps_suppliers( int $uid ): bool {
		return ! self::never( $uid ) && self::is_admin( $uid );
	}

	/** An answer without its money: the keys are gone, not emptied, so a page can tell "not for you" from "nothing". PURE. */
	public static function strip_money( $answer ) {
		if ( ! is_array( $answer ) ) {
			return $answer;
		}
		$out = array();
		foreach ( $answer as $k => $v ) {
			if ( is_string( $k ) && in_array( $k, self::MONEY_KEYS, true ) ) {
				continue;
			}
			$out[ $k ] = is_array( $v ) ? self::strip_money( $v ) : $v;
		}
		return $out;
	}

	/** An answer as this person may have it. */
	public static function for_person( $answer, int $uid ) {
		return self::sees_money( $uid ) ? $answer : self::strip_money( $answer );
	}

	/* ------------------------------------------------------------------ Identity Pack */

	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! is_callable( array( 'ZDZ_Identity_Pack', 'option_consumer' ) ) ) {
			return $consumers;
		}
		$consumers['stock']           = ZDZ_Identity_Pack::option_consumer( __( 'Stock', 'zorderz' ), 'rules', array( 'stock.costs_for' ), array( __CLASS__, 'plan_rules' ) );
		$consumers['stock-suppliers'] = ZDZ_Identity_Pack::option_consumer( __( 'Stock: suppliers', 'zorderz' ), 'parties', array( 'suppliers' ), array( __CLASS__, 'plan_suppliers' ) );
		return $consumers;
	}

	/** rules.yml stock.costs_for: admins or everyone. */
	public static function plan_rules( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'stock.costs_for';
		if ( in_array( $data[ $path ], self::COSTS, true ) ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, self::COSTS_OPT, $data[ $path ] );
		} else {
			/* translators: %s: the words a pack may write here */
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( 'One of these: %s.', 'zorderz' ), implode( ', ', self::COSTS ) ) );
		}
		return $plan;
	}

	/** parties.yml suppliers: [ { name, match } ], held to what the settings page holds it to. */
	public static function plan_suppliers( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$rows = is_array( $data['suppliers'] ) ? array_values( $data['suppliers'] ) : array();
		$ok   = array();
		foreach ( $rows as $i => $r ) {
			$one = ZSTOCK_Suppliers::clean( array( $r ) );
			if ( $one ) {
				$ok[] = $one[0];
			} else {
				/* translators: %d: which row of the list */
				$plan['refused'][] = array( 'path' => 'suppliers', 'why' => sprintf( __( 'Row %d needs a name and the supplier’s own address or @domain (not yours, and not a whole free-mail domain).', 'zorderz' ), $i + 1 ) );
			}
		}
		$ok = ZSTOCK_Suppliers::clean( $ok );
		if ( $ok ) {
			ZDZ_Identity_Pack::plan_option( $plan, 'suppliers', ZSTOCK_Suppliers::OPTION, $ok );
		}
		return $plan;
	}
}
