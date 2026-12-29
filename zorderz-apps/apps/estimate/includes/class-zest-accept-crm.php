<?php
/**
 * ZEST_Accept_Crm - an accepted estimate moves its lead in the CRM to the stage that comes after a yes, and a note on the
 * lead says so. Once for each estimate.
 *
 *   on_accepted()   zest_estimate_accepted: only marked here, so neither a person nor a customer's page waits for the CRM
 *   run( row )      cron: the lead that is positively this estimate's (ZEST_Nutshell::estimate_lead_id()), moved
 *                   (ZEST_Crm_Lead::move()), then the note. While the lead is still on its way, or the CRM does not answer,
 *                   again on TRIES
 *
 * The stage is the CRM mapping `milestones.accepted` (Zorderz -> Settings, "Stage a lead moves to when its estimate is
 * accepted", or mappings.yml `crm.accepted_stage`). None named: nothing is sent. A lead that stands further on already, or
 * is closed, is never moved back: it only gets the note.
 *
 * Where it got to stands on the estimate's own row, crm_sync_status: 0 nothing asked | 1 done | 2 waiting | 3 given up. A note
 * that is there already, from a try whose answer was lost, is not written again. An acceptance from before anybody watched, a
 * test estimate and a copy of the site send nothing.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Accept_Crm {

	const CRON    = 'zest_accept_crm';
	const DONE    = 1;
	const WAITING = 2;
	const GAVE_UP = 3;

	/** Seconds until the first try, and until each one after it. */
	const FIRST_S = 20;
	const TRIES   = array( 900, 3600, 10800, 43200, 86400, 86400 );

	/** @var callable|null tests: ( row id, try, seconds ) in place of WordPress' own cron */
	public static $scheduler = null;

	public static function init(): void {
		add_action( 'zest_estimate_accepted', array( __CLASS__, 'on_accepted' ), 40, 3 );
		add_action( self::CRON, array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'zest_daily_sync', array( __CLASS__, 'sweep' ) );
	}

	/** The stage's name (or id) in the CRM, '' when none is named. */
	public static function stage(): string {
		$map = (array) apply_filters( 'zdz_crm_mappings', array() );
		$v   = $map['milestones']['accepted']['external_id'] ?? '';
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	private static function off(): bool {
		return '' === self::stage() || ! ZEST_Crm_Lead::ready() || ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() );
	}

	/** An estimate was accepted. Asks the CRM nothing and never throws. */
	public static function on_accepted( $row, $source = '', $detail = array() ): void {
		try {
			$id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
			if ( $id <= 0 || self::off() || ZEST_Access::is_pv_test( $row ) ) {
				return;
			}
			global $wpdb;
			$t = ZEST_DB::estimates_table();
			if ( ! empty( $detail['duplicate'] ) && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE billing_doc_id = %s AND id <> %d AND crm_sync_status IN ( 1, 2 )", (string) ( $row['billing_doc_id'] ?? '' ), $id ) ) > 0 ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
				return;   // another row of the same estimate moves the lead
			}
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET crm_sync_status = %d WHERE id = %d AND crm_sync_status IN ( 0, 3 )", self::WAITING, $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
				self::schedule( $id, 0, self::FIRST_S );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates (CRM lead): an accepted estimate was not marked for its lead (' . get_class( $e ) . ').' );
		}
	}

	private static function schedule( int $id, int $try, int $in ): void {
		if ( null !== self::$scheduler ) {
			call_user_func( self::$scheduler, $id, $try, $in );
			return;
		}
		wp_schedule_single_event( time() + $in, self::CRON, array( $id, $try ) );
	}

	/** One estimate's lead. One run at a time has it (a named lock the database drops if the run dies). */
	public static function run( $id, $try = 0 ): void {
		global $wpdb;
		$id   = (int) $id;
		$try  = max( 0, (int) $try );
		$lock = 'zest_accept_crm_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $id );
		$held = $id > 0 ? $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) : '0';
		if ( null !== $held && '0' === (string) $held ) {
			return;
		}
		$did = '';
		try {
			$did = self::tell( $id );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates (CRM lead): the lead of accepted estimate row ' . $id . ' was not moved (' . get_class( $e ) . ').' );
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		if ( 'none' === $did ) {
			return;
		}
		if ( '' === $did && isset( self::TRIES[ $try ] ) ) {
			self::schedule( $id, $try + 1, self::TRIES[ $try ] );
			return;
		}
		$wpdb->update( ZEST_DB::estimates_table(), array( 'crm_sync_status' => 'done' === $did ? self::DONE : self::GAVE_UP ), array( 'id' => $id ) );
		if ( 'done' !== $did ) {
			error_log( 'Zorderz Estimates (CRM lead): the lead of accepted estimate row ' . $id . ' was not moved: ' . ( '' === $did ? 'the CRM did not take it' : $did ) . '.' );
		}
	}

	/** done | '' (again later) | none (nothing waits) | why it is given up. */
	private static function tell( int $id ): string {
		$row = ZEST_Access::row( $id );
		if ( ! is_array( $row ) || self::WAITING !== (int) ( $row['crm_sync_status'] ?? 0 ) || empty( $row['accepted_at'] ) ) {
			return 'none';   // done before, or the acceptance was taken back
		}
		$stage = self::stage();
		if ( self::off() || 'void' === (string) $row['status'] ) {
			return 'no stage is named, or no CRM is connected';
		}
		$lead = ZEST_Nutshell::estimate_lead_id( $row );
		if ( $lead <= 0 ) {
			return 0 === $lead ? 'it has no lead' : '';
		}
		$r   = ZEST_Crm_Lead::move( (string) $lead, $stage );
		$did = $r['did'];
		if ( 'error' === $did ) {
			return '';
		}
		if ( 'no_stage' === $did ) {
			return 'the CRM knows no stage of the name this site has';
		}
		$note = self::note( $row, $did, $r['stage'] );
		$has  = ZEST_Crm_Lead::has_line( (string) $lead, (string) strtok( $note, "\n" ) );
		if ( null === $has || ( ! $has && ! ZEST_Crm_Lead::note( (string) $lead, $note ) ) ) {
			return '';
		}
		return 'done';
	}

	/** The note. Its first line is looked for again, so it is never translated. */
	private static function note( array $row, string $did, string $stage ): string {
		$by   = (int) ( $row['accepted_by'] ?? 0 );
		$who  = $by > 0 ? ZEST_Salesperson::initials_of( $by ) : '';
		$num  = ltrim( (string) ( $row['billing_doc_num'] ?? '' ), '#' );
		$out  = array( 'The customer accepted estimate #' . $num . '.' );
		$out[] = in_array( $did, array( 'moved', 'there' ), true ) ? 'This lead stands on "' . $stage . '" now.' : 'This lead is further on already, so it stays where it is.';
		if ( $by > 0 ) {
			$out[] = '(' . ( 'paper' === (string) ( $row['accepted_source'] ?? '' ) ? 'The signature on paper was' : 'It was' ) . ' recorded by ' . ( '' !== $who ? $who : 'user ' . $by ) . '.)';
		}
		return implode( "\n", $out );
	}

	/** Twice a day: one whose cron event was lost gets a new one; what has waited a week is given up. */
	public static function sweep(): void {
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, accepted_at FROM {$t} WHERE crm_sync_status = %d ORDER BY id ASC LIMIT 200", self::WAITING ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$id = (int) $r['id'];
			if ( (int) strtotime( (string) $r['accepted_at'] . ' UTC' ) < time() - WEEK_IN_SECONDS ) {
				$wpdb->update( $t, array( 'crm_sync_status' => self::GAVE_UP ), array( 'id' => $id ) );
				continue;
			}
			$waits = false;
			for ( $try = 0; $try <= count( self::TRIES ) && ! $waits; $try++ ) {
				$waits = (bool) wp_next_scheduled( self::CRON, array( $id, $try ) );
			}
			if ( ! $waits ) {
				self::schedule( $id, 0, self::FIRST_S );
			}
		}
	}

	/** Deactivation: nothing waits in cron; sweep() takes it up again once the app is back. */
	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON );
		}
	}
}
