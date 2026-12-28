<?php
/**
 * ZL_Lead_Handoff: leads as the Estimates app shows them, and what comes back when one gets an estimate.
 *
 *   mine( person )              the leads that are theirs to work, for the Leads tab in Estimates
 *   by_person( viewer )         every assigned lead, by the salesperson who has it, for "Team leads" (the caller checks that
 *                               the viewer may see other people's)
 *   one( lead, person )         one lead whole, for whoever may act on it: an estimate is started from it
 *   estimate_made( lead, … )    an estimate exists for a lead: a line on the lead's trail. A lead is not "contacted" by it: that
 *                               is said by the person who called
 *
 * Contact details and prices are held to the viewer's rights in Leads (ZL_Permissions) here, on the server; what they may not
 * see is left out whole, never masked, because a masked phone number is still offered as a number to call. An address that
 * asked for no email is left out too. The shared device and an account in Privacy View get nothing.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZL_Lead_Handoff {

	/** The most leads one list reads. */
	const MINE_MAX = 200;
	const TEAM_MAX = 1000;

	/** The columns a list needs. */
	const COLS = 'l.id, l.batch_id, l.freshbooks_client_id, l.nutshell_contact_id, l.nutshell_lead_id, l.first_name, l.last_name, l.organization, l.email, l.phone, l.city, l.territory, l.score, l.contact_status, l.purchase_summary, l.purchase_history, l.assigned_user_id, l.assigned_at';

	/** Is the app ready to say anything to this person? */
	public static function open_to( int $uid ): bool {
		return $uid > 0 && ! ZL_Lead_Assignment::is_kiosk( $uid ) && ! ZL_Lead_Groups::pv_on( $uid ) && ZL_Lead_Groups::app_user( $uid ) && ZL_ZANA_Bridge::is_available();
	}

	/** @return array<int,array> what is still to do first, then the newest assignment, then the score; `estimate`: the number of the last estimate made from it, '' for none */
	public static function mine( int $uid ): array {
		if ( ! self::open_to( $uid ) ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT ' . self::COLS . " FROM {$wpdb->prefix}zl_leads l WHERE l.assigned_user_id = %d" . ZL_Lead_Groups::work_sql( 'l' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the columns and work_sql() are fixed text over the app's own tables
			. " ORDER BY ( l.contact_status <> 'pending' ) ASC, l.assigned_at DESC, l.score DESC LIMIT %d",
			$uid, self::MINE_MAX ), ARRAY_A );
		return self::rows( is_array( $rows ) ? $rows : array(), $uid, true );
	}

	/** @return array<int,array{user_id:int,salesperson:string,pending:int,leads:array}> by the salesperson's name */
	public static function by_person( int $viewer ): array {
		if ( ! ZL_ZANA_Bridge::is_available() || ZL_Lead_Assignment::is_kiosk( $viewer ) || ZL_Lead_Groups::pv_on( $viewer ) ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT ' . self::COLS . " FROM {$wpdb->prefix}zl_leads l WHERE l.assigned_user_id > 0" . ZL_Lead_Groups::work_sql( 'l' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the columns and work_sql() are fixed text over the app's own tables
			. " ORDER BY l.assigned_user_id ASC, ( l.contact_status <> 'pending' ) ASC, l.assigned_at DESC, l.score DESC LIMIT %d",
			self::TEAM_MAX ), ARRAY_A );
		$rows = self::rows( is_array( $rows ) ? $rows : array(), $viewer, false );
		if ( count( $rows ) >= self::TEAM_MAX ) {
			error_log( 'Zorderz Leads: the list of assigned leads stops at ' . self::TEAM_MAX . '; there are more.' );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$who = (int) $r['assigned_user_id'];
			if ( ! isset( $out[ $who ] ) ) {
				$out[ $who ] = array( 'user_id' => $who, 'salesperson' => ZL_Lead_Groups::name_of( $who ), 'pending' => 0, 'leads' => array() );
			}
			$out[ $who ]['pending'] += 'pending' === $r['contact_status'] ? 1 : 0;
			$out[ $who ]['leads'][]  = $r;
		}
		usort( $out, static function ( $a, $b ) {
			return strcasecmp( $a['salesperson'], $b['salesperson'] );
		} );
		return $out;
	}

	/** One lead whole, as this person may see it, for somebody who may act on it; else null. */
	public static function one( int $lead_id, int $uid ): ?array {
		if ( $lead_id <= 0 || ! self::open_to( $uid ) || ! ZL_Lead_Assignment::current_user_can_act_on_lead( $lead_id, $uid ) ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLS . " FROM {$wpdb->prefix}zl_leads l WHERE l.id = %d" . ZL_Lead_Groups::work_sql( 'l' ), $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the columns and work_sql() are fixed text over the app's own tables
		return is_array( $row ) ? self::rows( array( $row ), $uid, true )[0] : null;
	}

	/**
	 * An estimate was made for a lead: found by this app's own id, or by its number in the CRM. The CRM learns it from Estimates,
	 * so the line stays here.
	 *
	 * @param int    $lead_id this app's lead, 0 when only the CRM's is known
	 * @param string $crm_id  the lead's id in the CRM, '' when it has none
	 */
	public static function estimate_made( int $lead_id, string $crm_id, string $number, int $by ): void {
		global $wpdb;
		$number = trim( $number );
		if ( '' === $number || ! ZL_ZANA_Bridge::is_available() ) {
			return;
		}
		$rows = $lead_id > 0
			? $wpdb->get_results( $wpdb->prepare( "SELECT id, batch_id FROM {$wpdb->prefix}zl_leads WHERE id = %d", $lead_id ), ARRAY_A )
			: ( '' !== $crm_id ? $wpdb->get_results( $wpdb->prepare( "SELECT id, batch_id FROM {$wpdb->prefix}zl_leads WHERE nutshell_lead_id = %s ORDER BY id DESC LIMIT 1", $crm_id ), ARRAY_A ) : array() );
		foreach ( (array) $rows as $r ) {
			/* translators: 1: an estimate's number, 2: a person */
			ZL_Lead_Groups::insert_events( array( array( (int) $r['id'], (int) $r['batch_id'], ZL_Lead_Groups::now_utc(), $by, 'estimate', sprintf( __( 'Estimate #%1$s made by %2$s', 'zorderz' ), $number, ZL_Lead_Groups::name_of( $by ) ), 'skip' ) ) );
		}
	}

	/** Rows as the viewer may see them. $with_estimates: say which already have one. */
	private static function rows( array $rows, int $viewer, bool $with_estimates ): array {
		$sees = ZL_Permissions::user_can( 'view_contact_info', $viewer );
		$rows = class_exists( 'ZL_No_Email' ) ? ZL_No_Email::flag( $rows, $viewer ) : $rows;
		$has  = $with_estimates ? self::estimates( array_map( 'intval', array_column( $rows, 'id' ) ) ) : array();
		foreach ( $rows as $i => $r ) {
			$r             = ZL_Permissions::maybe_scrub_lead( $r, $viewer );
			$r['email']    = $sees && empty( $r['no_email'] ) ? (string) $r['email'] : '';
			$r['phone']    = $sees ? (string) $r['phone'] : '';
			$r['estimate'] = $has[ (int) $r['id'] ] ?? '';
			unset( $r['no_email_undo'] );
			$rows[ $i ] = $r;
		}
		return array_values( $rows );
	}

	/** lead id => the number of the last estimate made from it. */
	private static function estimates( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_filter( $ids ), 200 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is one %d for each lead
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT lead_id, detail FROM {$wpdb->prefix}zl_lead_events WHERE kind = 'estimate' AND lead_id IN ({$in}) ORDER BY id ASC", ...$chunk ), ARRAY_A ) as $e ) {
				if ( preg_match( '/#(\S+)/', (string) $e['detail'], $m ) ) {
					$out[ (int) $e['lead_id'] ] = $m[1];
				}
			}
		}
		return $out;
	}
}
