<?php
/**
 * ZL_Dashboard_Tile: "N leads to contact" on a salesperson's home screen, and who is a salesperson here.
 *
 * The item goes onto the theme's list of things to do (`zdz_dashboard_action_items`). Its numbers are the signed-in person's
 * own assigned leads, counted on the server, kept for two minutes and counted again when one of them changes. When they
 * cannot be counted they read zero: a tile must never break the page. The CRM is not asked.
 *
 * is_rep_mode() is the one place that says who sees only their own leads: whoever has the app and is no administrator, no
 * operator and not the shared device. The widget and its requests both ask it.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Dashboard_Tile {

	/** Transient key prefix for the per-user count cache. */
	const CACHE_PREFIX = 'zl_myleads_counts_';

	/** Count cache TTL (seconds). Short — assignment can change any time. */
	const CACHE_TTL = 120;

	/* ═══════════════════════════════════════════════════════════════════════
	 * BOOTSTRAP
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Wire the theme action-items registration. Called once from the plugin
	 * bootstrap. Safe to call even if the theme filter never fires.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'zdz_dashboard_action_items', array( __CLASS__, 'register_action_item' ), 10, 2 );
		// Bust a user's count cache whenever their lead state changes.
		add_action( 'zl_lead_status_changed', array( __CLASS__, 'bust_cache_for_user' ), 10, 1 );
		add_action( 'zl_leads_assigned',      array( __CLASS__, 'bust_cache_for_user' ), 10, 1 );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WHO SEES ONLY THEIR OWN LEADS
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Does this person see only the leads assigned to them?
	 *
	 * @param int|null $user_id
	 * @return bool
	 */
	public static function is_rep_mode( $user_id = null ): bool {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( ! class_exists( 'ZL_Lead_Assignment' ) ) {
			return false;
		}
		if ( ZL_Lead_Assignment::is_kiosk( $user_id ) ) {
			return false;
		}
		if ( ZL_Lead_Assignment::is_lead_admin( $user_id ) ) {
			return false;
		}
		return user_can( $user_id, 'zdz_access_app' ) || user_can( $user_id, 'read' );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * COUNTS
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * The current (or given) user's assigned-lead counts for the tile/banner.
	 * Cached briefly; always returns a well-formed array (never throws).
	 *
	 * @param int|null $user_id
	 * @return array { new_today:int, open_pending:int, total:int }
	 */
	public static function get_counts( $user_id = null ): array {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$safe    = array( 'new_today' => 0, 'open_pending' => 0, 'total' => 0 );
		if ( ! $user_id || ! class_exists( 'ZL_Lead_Assignment' ) ) {
			return $safe;
		}

		$key    = self::CACHE_PREFIX . $user_id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['new_today'], $cached['open_pending'], $cached['total'] ) ) {
			return $cached;
		}

		try {
			$counts = array(
				'new_today'    => ZL_Lead_Assignment::count_assigned( $user_id, array( 'new_today' => true, 'pending_only' => true ) ),
				'open_pending' => ZL_Lead_Assignment::count_assigned( $user_id, array( 'pending_only' => true ) ),
				'total'        => ZL_Lead_Assignment::count_assigned( $user_id ),
			);
			set_transient( $key, $counts, self::CACHE_TTL );
			return $counts;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: _Dashboard_Tile::get_counts error: ' . $e->getMessage() );
			return $safe;
		}
	}

	/**
	 * Invalidate a user's cached counts (called on assignment / status change).
	 *
	 * @param int $user_id
	 * @return void
	 */
	public static function bust_cache_for_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			delete_transient( self::CACHE_PREFIX . $user_id );
		}
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * THEME ACTION-ITEMS REGISTRATION
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Contribute a "leads to contact" item to the platform's unified queue.
	 * Item shape per the theme contract (handle_dashboard_items):
	 *   plugin, label, count, app_id, icon, color, urgency.
	 *
	 * It counts the leads that still wait to be contacted, and says how many of them are new today.
	 *
	 * @param array $items   Items registered so far.
	 * @param int   $user_id The dashboard's current user.
	 * @return array
	 */
	public static function register_action_item( $items, $user_id ): array {
		if ( ! is_array( $items ) ) {
			$items = array();
		}
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return $items;
		}

		if ( class_exists( 'ZL_Lead_Assignment' ) && ZL_Lead_Assignment::is_kiosk( $user_id ) ) {
			return $items;
		}

		$counts = self::get_counts( $user_id );
		$open   = (int) $counts['open_pending'];
		if ( $open <= 0 ) {
			return $items;
		}

		$today = (int) $counts['new_today'];
		if ( $today > 0 ) {
			$label   = sprintf(
				/* translators: 1: total pending leads, 2: leads new today */
				_n( '%1$d lead to contact (%2$d new today)', '%1$d leads to contact (%2$d new today)', $open, 'zorderz' ),
				$open, $today
			);
			$urgency = 'high';
		} else {
			$label   = sprintf(
				_n( '%d lead to contact', '%d leads to contact', $open, 'zorderz' ),
				$open
			);
			$urgency = $open >= 5 ? 'medium' : 'low';
		}

		$items[] = array(
			'plugin'  => 'zorderz',
			'label'   => $label,
			'count'   => $open,
			'app_id'  => 'leads', // matches zdz_register_apps id
			'icon'    => 'user-check',
			'color'   => '#E69F00', // the Sales group's colour
			'urgency' => $urgency,
		);

		return $items;
	}
}
