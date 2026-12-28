<?php
/**
 * ZEST_Change_Note - one note on the estimate's CRM lead for each save of a billing document made in this app: what
 * changed, line by line, who changed it, when and why. The preparation app reads the lead, so a count changed on the
 * paper is never news to the people who make the pieces.
 *
 *   queue( batch )      after the billing system took a save: its history rows wait for a note, posted from cron (the CRM
 *                       never holds up a save)
 *   run( batch )        cron: the lead that is positively this estimate's (ZEST_Nutshell::estimate_lead_id(), the rule
 *                       "Add measurements" uses; an invoice's note goes to the lead of the estimate it was made from), the
 *                       note, and with it the sizes given for extra pieces (ZEST_FB_Sizes)
 *   "Tell the CRM again"  zest_bv_retell {kind, id}: every change of one document the CRM does not have, tried now, by
 *                       someone who may change that document
 *
 * OFF UNTIL A BUSINESS SWITCHES IT ON: option zest_change_notes_mode, off (the default) / test (test customers only) / on
 * (Zorderz -> Settings, or rules.yml `estimates.change_notes`). Off, a save is recorded in this app's own history and
 * nothing is sent.
 *
 * WHERE A NOTE GOT TO is kept on the history rows (crm_lead): the lead that holds it; or NO_LEAD (no lead names the
 * estimate), REFUSED (the CRM did not take it, tried again on TRIES), POSTING, QUEUED; NONE: no note was wanted.
 *
 * ONE NOTE, ONCE. A batch is posted by one run at a time, under a named lock the database drops if the run dies, and
 * claimed first. A second try reads the lead and does not post a note that is already there (its answer was lost); one
 * that arrives after a later change to the same document is already noted says so.
 *
 * THE WORDS. The first line, the labels and the sentences about counts are read by the preparation app, so they are
 * fixed and never translated:
 *     === ZDZ Measurements - CHANGES SAVED ===
 *     Change saved: 2026-01-05T18:00:00Z             when the change was made; always there
 *     Estimate #: 1001                               these two only when this save's own measurements block is already on
 *     Note written: 2026-01-05T18:00:00Z             the lead: the change is then not read on top of a block that holds it
 * No price, no square bracket and no multiplication sign is written (a bracket reads as a size, the sign as a count), and
 * every access code is cut on the way out.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Change_Note {

	const CRON     = 'zest_change_note';
	const MODE_OPT = 'zest_change_notes_mode';

	/** The notes' names, in their first line. */
	const SAVED   = 'CHANGES SAVED';
	const OUTSIDE = 'CHANGED IN BILLING';

	/** crm_lead on a history row, when it is not a lead's id. */
	const NONE    = 0;
	const NO_LEAD = -1;
	const REFUSED = -2;
	const POSTING = -3;
	const QUEUED  = -4;

	/** Seconds until each next try of a note the CRM did not take. */
	const TRIES = array( 900, 900, 900, 3600, 3600, 10800, 10800, 43200 );

	/** A change older than this many days is history: nobody is asked to tell the CRM about it. */
	const UNTOLD_DAYS = 7;

	/** A note still on its way after this many seconds is not on its way any more. */
	const STUCK_S = 600;

	/** Most changes one press of "Tell the CRM again" tries. */
	const RETELL_N = 5;

	/** @var callable|null tests: ( batch, seconds, again, try ) in place of WordPress' own cron */
	public static $scheduler = null;

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'run' ), 10, 3 );
		add_action( 'wp_ajax_zest_bv_retell', array( __CLASS__, 'ajax_retell' ) );
	}

	/** off | test | on */
	public static function mode(): string {
		$m = (string) get_option( self::MODE_OPT, 'off' );
		return in_array( $m, array( 'test', 'on' ), true ) ? $m : 'off';
	}

	/** Does a change to this billing document go to the CRM? */
	public static function wanted( array $doc ): bool {
		$m = self::mode();
		if ( 'off' === $m || ! class_exists( 'ZEST_Nutshell' ) || ! ZEST_Nutshell::client() ) {
			return false;
		}
		return 'on' === $m || ( class_exists( 'ZEST_Terms_Note' ) && ZEST_Terms_Note::is_test_doc( $doc ) );
	}

	/** A note's first line, by the preparation app's own marker. */
	public static function heading( string $what ): string {
		return '=== ' . ( defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER' ) : 'ZDZ Measurements' ) . ' - ' . $what . ' ===';
	}

	/** A time as the notes carry one: UTC, "2026-01-05T18:00:00Z". */
	public static function stamp( int $t ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $t );
	}

	/** A time as the team reads it, in the business's own way. */
	public static function when( int $t ): string {
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() . ' ' . ZDZ_Business_Profile::time_format() : 'n/j/Y g:i a';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $t ) : gmdate( $f, $t );
	}

	private static function table(): string {
		return ZEST_DB::line_changes_table();
	}

	/** Run $fn with the database's own error printing off: a failed statement must never print a line's words. */
	private static function quiet( callable $fn ) {
		global $wpdb;
		$had = is_object( $wpdb ) && method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
		try {
			return $fn();
		} finally {
			if ( null !== $had ) {
				$wpdb->suppress_errors( $had );
			}
		}
	}

	/* ================================================================== after a save */

	/** The saved batch waits for its note. True: a note is on its way. */
	public static function queue( string $batch ): bool {
		global $wpdb;
		$got = self::quiet( static function () use ( $wpdb, $batch ) {
			return $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET crm_lead = %d WHERE batch = %s AND state = 'saved' AND crm_lead = 0", self::QUEUED, $batch ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::line_changes_table())
		} );
		if ( ! $got ) {
			return false;
		}
		self::schedule( $batch, 5, '', 0 );
		return true;
	}

	private static function schedule( string $batch, int $in, string $again, int $try ): void {
		if ( is_callable( self::$scheduler ) ) {
			call_user_func( self::$scheduler, $batch, $in, $again, $try );
		} elseif ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + $in, self::CRON, array( $batch, $again, $try ) );
			if ( $in < 60 && function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	/* ================================================================== posting (cron, or a person) */

	/**
	 * Post one batch's note. $again: '' the queued run; 'refused' the CRM did not take it before; 'person' somebody pressed
	 * "Tell the CRM again" (a change that found no lead is tried too). $try: how many tries went before.
	 */
	public static function run( $batch, $again = '', $try = 0 ): void {
		global $wpdb;
		$batch = (string) preg_replace( '/[^a-f0-9]/', '', (string) $batch );
		if ( '' === $batch ) {
			return;
		}
		$lock = 'zest_note_' . md5( $batch );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '0' === (string) $held && null !== $held ) {
			return;   // another run has this batch right now
		}
		try {
			$state = self::post( $batch, '1' === (string) $held, (string) $again );
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		$try = max( 0, (int) $try );
		if ( self::REFUSED === $state && 'person' !== $again && isset( self::TRIES[ $try ] ) ) {
			self::schedule( $batch, self::TRIES[ $try ], 'refused', $try + 1 );
		}
	}

	/** Under the batch's lock. Returns where the note got to, or null when there was nothing for this run to do. */
	private static function post( string $batch, bool $locked, string $again ): ?int {
		global $wpdb;
		$t = self::table();
		// Under the lock a batch "being posted" can only be a dead run's: it is taken up again.
		$back = array_merge( 'person' === $again ? array( self::NO_LEAD, self::REFUSED ) : ( 'refused' === $again ? array( self::REFUSED ) : array() ), $locked ? array( self::POSTING ) : array() );
		$rows = self::quiet( static function () use ( $wpdb, $t, $batch, $back, &$again ) {
			$put_back = $back ? (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET crm_lead = %d WHERE batch = %s AND state = 'saved' AND crm_lead IN (" . implode( ',', $back ) . ')', self::QUEUED, $batch ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL -- $t is $wpdb->prefix plus a fixed name; $back holds this class's own whole numbers
			$again    = $put_back > 0 ? 'again' : '';   // a second try: the CRM may already hold this note
			// claimed first, so two overlapping runs never post two notes
			$got = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET crm_lead = %d WHERE batch = %s AND state = 'saved' AND crm_lead = %d", self::POSTING, $batch, self::QUEUED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::line_changes_table())
			return $got ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE batch = %s ORDER BY id ASC", $batch ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
		} );
		if ( ! is_array( $rows ) || ! $rows ) {
			return null;   // nothing saved, or another run took it
		}
		$state = self::REFUSED;
		try {
			$state = self::post_rows( $batch, $rows, 'again' === $again );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a change note could not be posted (' . get_class( $e ) . ').' );
		}
		self::quiet( static function () use ( $wpdb, $t, $batch, $state ) {
			return $wpdb->update( $t, array( 'crm_lead' => $state ), array( 'batch' => $batch ) );
		} );
		if ( self::NO_LEAD === $state && class_exists( 'ZEST_FB_Sizes' ) ) {
			ZEST_FB_Sizes::no_lead( $batch );   // the sizes wait with the change for a lead
		}
		return $state;
	}

	private static function post_rows( string $batch, array $rows, bool $again ): int {
		$first = $rows[0];
		$est   = self::estimate_of( (string) $first['doc_kind'], (string) $first['billing_id'], (string) $first['doc_number'] );
		if ( null === $est ) {
			return self::REFUSED;   // the billing system did not say which estimate the invoice came from: not "no lead"
		}
		$lead = '' !== $est['number'] ? self::lead_of( $est ) : 0;
		if ( $lead <= 0 ) {
			return 0 === $lead ? self::NO_LEAD : self::REFUSED;
		}
		$plain = self::text( $rows, $est['number'], ZEST_FB_Sizes::note_lines( $batch ), false );
		// Whether a measurements block goes with this change is decided first, and it is posted BEFORE this note: only a note
		// whose block is on the lead carries the two lines that keep the change from being read twice.
		$plan = ZEST_FB_Sizes::plan( $batch, $lead, $est['number'], $first, $plain );
		try {
			$stamped = ! empty( $plan['post'] ) ? ZEST_FB_Sizes::post_block( $batch, $lead, $est['number'], $plan ) : ! empty( $plan['stamp'] );
		} finally {
			ZEST_FB_Sizes::release( $plan );
		}
		if ( null === $stamped ) {
			return self::REFUSED;   // the CRM's answer to the block was lost and the lead could not say: the note waits, never read wrong
		}
		$note = $stamped ? self::text( $rows, $est['number'], ZEST_FB_Sizes::note_lines( $batch ), true ) : $plain;
		if ( $again ) {
			if ( self::on_lead( $lead, $note ) ) {
				return $lead;
			}
			if ( self::later_noted( $rows ) ) {
				$note .= "\n(Posted late. A later change to this " . ( 'invoice' === $first['doc_kind'] ? 'invoice' : 'estimate' ) . ' is already noted on this lead; where they differ, the later one stands.)';
			}
		}
		return ZEST_Nutshell::add_lead_note( $lead, $note ) ? $lead : self::REFUSED;
	}

	/**
	 * The estimate a billing document belongs to: { number, billing_id, row: this app's row or null }. An invoice's is the
	 * one it was made from ('' when it was made from none). Null: the billing system could not say just now.
	 */
	public static function estimate_of( string $kind, string $id, string $number ): ?array {
		if ( 'invoice' !== $kind ) {
			$row = ZEST_Billing_View::local_row( array( 'id' => $id ), 'estimate' );
			return array( 'number' => ZDZ_Doc_Number::bare( $number ), 'billing_id' => $id, 'row' => $row );
		}
		$got = ZEST_Billing_Doc::fetch( 'invoice', $id, '', 15 );
		if ( '' !== $got['why'] ) {
			return null;
		}
		$eid = is_array( $got['doc'] ) ? (string) preg_replace( '/\D/', '', (string) ( $got['doc']['estimateid'] ?? '' ) ) : '';
		if ( '' === ltrim( $eid, '0' ) ) {
			return array( 'number' => '', 'billing_id' => '', 'row' => null );
		}
		$row = ZEST_Billing_View::local_row( array( 'estimateid' => $eid ), 'invoice' );
		if ( $row ) {
			return array( 'number' => ZDZ_Doc_Number::bare( $row['billing_doc_num'] ), 'billing_id' => $eid, 'row' => $row );
		}
		$est = ZEST_Billing_Doc::fetch( 'estimate', $eid, '', 15 );
		if ( '' !== $est['why'] ) {
			return null;
		}
		return array( 'number' => is_array( $est['doc'] ) ? ZDZ_Doc_Number::bare( $est['doc']['estimate_number'] ?? '' ) : '', 'billing_id' => $eid, 'row' => null );
	}

	/**
	 * The CRM lead that is positively this estimate's: its id, 0 when there is none, -1 when nothing is known just now (the CRM
	 * could not be read, or the lead is still on its way). Which lead an estimate has stands on this app's own row of it, for
	 * one of the Document desk's too; one that was made in the billing system itself has no row, and no lead anybody here
	 * knows of.
	 */
	public static function lead_of( array $est ): int {
		return is_array( $est['row'] ?? null ) ? ZEST_Nutshell::estimate_lead_id( $est['row'] ) : 0;
	}

	/** The note. $stamped: this save's measurements block is on the lead (see the header). */
	private static function text( array $rows, string $est_num, array $sizes, bool $stamped ): string {
		$first = $rows[0];
		$at    = (int) strtotime( (string) $first['created_at'] . ' UTC' );
		$inv   = 'invoice' === $first['doc_kind'];
		$out   = array( self::heading( self::SAVED ) );
		$out[] = ( $inv ? 'Invoice' : 'Estimate' ) . ' #' . $first['doc_number'] . ( $inv ? ' (estimate #' . $est_num . ')' : '' )
			. " \u{00B7} saved by " . ( '' !== (string) $first['initials'] ? $first['initials'] : 'user ' . (int) $first['user_id'] ) . " \u{00B7} " . self::when( $at );
		$out[] = 'Change saved: ' . self::stamp( $at );
		if ( $stamped ) {
			$out[] = 'Estimate #: ' . $est_num;
			$out[] = 'Note written: ' . self::stamp( $at );
		}
		$log = array();
		foreach ( $rows as $r ) {
			$log[] = array( 'line_no' => (int) $r['line_no'], 'type' => (string) $r['change_type'], 'field' => (string) $r['field'], 'before' => (string) $r['before_text'], 'after' => (string) $r['after_text'], 'label' => (string) ( $r['line_label'] ?? '' ) );
		}
		foreach ( ZEST_Line_Edits::note_lines( $log ) as $l ) {
			$out[] = "\u{2022} " . ( $inv ? 'On invoice #' . $first['doc_number'] . ': ' : '' ) . $l;
		}
		foreach ( $sizes as $l ) {
			$out[] = $l;
		}
		if ( '' !== trim( (string) $first['reason'] ) ) {
			$out[] = 'Why: ' . ZEST_Line_Edits::plain_words( (string) $first['reason'], 300 );
		}
		$out[] = '(Saved in the Estimates app.)';
		return implode( "\n", $out );
	}

	/** Does the lead already hold this very note? Every line of it, the two that follow a block aside. */
	private static function on_lead( int $lead, string $note ): bool {
		$client = ZEST_Nutshell::client();
		$the    = $client && method_exists( $client, 'read_lead' ) ? $client->read_lead( $lead ) : null;
		foreach ( is_array( $the ) ? ZEST_Added_Measurements::lead_note_bodies( $the ) : array() as $body ) {
			if ( self::same_note( (string) $body, $note ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is this body that note? (Two saves by one person in one minute share a heading; their lines tell them apart.) */
	public static function same_note( string $body, string $note ): bool {
		foreach ( explode( "\n", $note ) as $l ) {
			$l = trim( $l );
			if ( '' !== $l && ! preg_match( '/^(?:Estimate #|Note written):/', $l ) && false === strpos( $body, $l ) ) {
				return false;
			}
		}
		return '' !== trim( $note );
	}

	/** Is a later change to the same document already on the lead? */
	private static function later_noted( array $rows ): bool {
		global $wpdb;
		$last = $rows[ count( $rows ) - 1 ];
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE doc_kind = %s AND billing_id = %s AND state = 'saved' AND id > %d AND crm_lead > 0", (string) $last['doc_kind'], (string) $last['billing_id'], (int) $last['id'] ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::line_changes_table())
	}

	/* ================================================================== the document's screen */

	/** One history row's note, in words ('' when no note was wanted). */
	public static function words( int $crm_lead ): string {
		if ( $crm_lead > 0 ) {
			return __( 'On the CRM lead.', 'zorderz' );
		}
		$w = array(
			self::NO_LEAD => __( 'No CRM lead names this estimate, so the CRM does not have it.', 'zorderz' ),
			self::REFUSED => __( 'Not on the CRM lead yet: the CRM did not take it. It is tried again.', 'zorderz' ),
			self::POSTING => __( 'On its way to the CRM lead.', 'zorderz' ),
			self::QUEUED  => __( 'On its way to the CRM lead.', 'zorderz' ),
		);
		return $w[ $crm_lead ] ?? '';
	}

	/** This document's saved changes of the last days that the CRM does not have, oldest first (batches). */
	private static function untold_batches( string $kind, string $id, int $limit ): array {
		global $wpdb;
		$got = self::quiet( static function () use ( $wpdb, $kind, $id, $limit ) {
			return $wpdb->get_col( $wpdb->prepare(
				'SELECT batch FROM ' . self::table() . " WHERE doc_kind = %s AND billing_id = %s AND state = 'saved' AND created_at > %s AND ( crm_lead IN (%d,%d) OR ( crm_lead IN (%d,%d) AND created_at < %s ) ) GROUP BY batch ORDER BY MIN(id) ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::line_changes_table())
				$kind, $id, gmdate( 'Y-m-d H:i:s', time() - self::UNTOLD_DAYS * 86400 ), self::NO_LEAD, self::REFUSED, self::POSTING, self::QUEUED, gmdate( 'Y-m-d H:i:s', time() - self::STUCK_S ), $limit
			) );
		} );
		return is_array( $got ) ? array_values( array_filter( array_map( 'strval', $got ), 'strlen' ) ) : array();
	}

	/**
	 * How many of this document's changes the CRM does not have. A note on its way is not one, nor a save that wanted none,
	 * nor anything once a business wants no notes for this document ($doc).
	 */
	public static function untold( string $kind, string $id, array $doc ): int {
		$n = '' !== $id && self::wanted( $doc ) ? count( self::untold_batches( $kind, $id, 50 ) ) : 0;
		return $n + ( class_exists( 'ZEST_Outside_Watch' ) && ZEST_Outside_Watch::is_untold( $kind, $id ) ? 1 : 0 );
	}

	/** "Tell the CRM again": every untold change of one document, tried now, by someone who may change it. */
	public static function ajax_retell(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		$kind = isset( $_POST['kind'] ) && 'invoice' === $_POST['kind'] ? 'invoice' : 'estimate'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard() above
		$id   = isset( $_POST['id'] ) ? (string) preg_replace( '/\D/', '', (string) wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- digits only; nonce verified in ZEST_Access::guard() above
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'The document was not understood. Close it and open it again.', 'zorderz' ) ) );
		}
		$got = ZEST_Billing_Doc::fetch( $kind, $id, '', 15 );
		if ( ! is_array( $got['doc'] ) ) {
			wp_send_json_error( array( 'message' => __( 'The billing system could not be read just now. Try again in a minute.', 'zorderz' ) ) );
		}
		if ( ! ZEST_Billing_View::owns( $got['doc'], $kind, $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'You can only do this on your own estimates and invoices.', 'zorderz' ) ), 403 );
		}
		global $wpdb;
		$lock = 'zest_retell_' . $kind . '_' . $id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			wp_send_json_error( array( 'message' => __( 'This is already being done. Give it a moment.', 'zorderz' ) ) );
		}
		try {
			$out = self::retell( $kind, $id, $got['doc'], ZEST_Billing_View::sees_prices( $uid ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		wp_send_json_success( $out );
	}

	/** Try every untold change now: { message, untold, history, outside }. */
	public static function retell( string $kind, string $id, array $doc, bool $money = true ): array {
		$before = self::untold( $kind, $id, $doc );
		foreach ( self::wanted( $doc ) ? self::untold_batches( $kind, $id, self::RETELL_N ) : array() as $batch ) {
			self::run( $batch, 'person' );
		}
		if ( class_exists( 'ZEST_Outside_Pass' ) ) {
			ZEST_Outside_Pass::post_now( $kind, $id );
		}
		$after = self::untold( $kind, $id, $doc );
		$view  = class_exists( 'ZEST_Outside_Watch' ) ? ZEST_Outside_Watch::for_view( $kind, $id ) : null;
		if ( 0 === $after && 'held' === ( $view['state'] ?? '' ) ) {
			$msg = __( 'The changes made in the app are in the CRM. Changes made in the billing system itself are kept here.', 'zorderz' );
		} elseif ( 0 === $after ) {
			$msg = __( 'The CRM has it now.', 'zorderz' );
		} elseif ( $after < $before ) {
			/* translators: %d: how many changes */
			$msg = sprintf( _n( 'Some of it reached the CRM. %d change is still not there.', 'Some of it reached the CRM. %d changes are still not there.', $after, 'zorderz' ), $after );
		} else {
			$msg = __( 'It still did not reach the CRM. If no lead names this estimate, or its lead has no measurements yet, "Add measurements" puts that right; otherwise try again in a minute.', 'zorderz' );
		}
		return array( 'message' => $msg ) + ZEST_Billing_View::changes_of( $doc, $kind, $money );
	}

	/** Deactivation: nothing waits in cron; a note not posted yet stays on its history rows. */
	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON );
		}
	}
}
