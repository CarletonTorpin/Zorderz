<?php
/**
 * ZEST_Sheet - what an opened estimate says of itself beside its lines, and what an administrator may do with the record.
 *
 *   state( row, doc, from, uid )   where it stands: approved by whom and when, changed after that, sent when, accepted how and
 *                                  when, the address it goes to, and what this person can do now. `fp` is the copy they are
 *                                  looking at: Approve sends it back, and a copy that changed meanwhile is not approved
 *                                  unseen (ZEST_Approve)
 *   paper( row, doc, from )        what the customer reads around the lines: who it is for, the days, the terms, and how the
 *                                  total is made up
 *
 *   zest_sheet_refresh {id}        the billing system asked now: its status, what happened to the estimate there (sent,
 *                                  opened, answered) and what the customer wrote on it. An acceptance or an invoice it shows
 *                                  is recorded, as the watch would (ZEST_Accept_Watch)
 *   zest_sheet_original {id}       what it was made from: the words, the photo, and what was left out; gate codes cut
 *   zest_sheet_off {id, back}      the admin tier: the record off every list (status void), or back where it was. The billing
 *                                  system and the CRM are not told, and the answer says so. For somebody who works alone its invoice,
 *                                  what was paid on it, and its job go along, and come back with it
 *   zest_sync_now, zest_sync_counts   the admin tier: the round that otherwise runs twice a day, now; and how many
 *                                  estimates there are, in the billing system, and told to the CRM
 *
 * Every action: the nonce, never the shared device or Privacy View, and the estimate is this person's (ZEST_Access).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-own-mail.php';   // the site's own email, where nothing else sends
require_once __DIR__ . '/class-zest-own-text.php';   // and a text from the phone of whoever works alone

final class ZEST_Sheet {

	const MOST      = 20;    // events, and messages, shown at most
	const MAX_WORDS = 1000;  // characters of one message
	const SYNC_S    = 60;    // seconds between two rounds that somebody asks for

	public static function init(): void {
		add_action( 'wp_ajax_zest_make_invoice', array( __CLASS__, 'ajax_invoice' ) );
		add_action( 'wp_ajax_zest_sheet_refresh', array( __CLASS__, 'ajax_refresh' ) );
		add_action( 'wp_ajax_zest_sheet_original', array( __CLASS__, 'ajax_original' ) );
		add_action( 'wp_ajax_zest_sheet_off', array( __CLASS__, 'ajax_off' ) );
		add_action( 'wp_ajax_zest_sync_now', array( __CLASS__, 'ajax_sync' ) );
		add_action( 'wp_ajax_zest_sync_counts', array( __CLASS__, 'ajax_counts' ) );
	}

	private static function cut( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return class_exists( 'ZDZ_Sealed' ) ? (string) ZDZ_Sealed::cut( $v ) : $v;
	}

	/** A person as a line on the sheet names them: their code, else their name. */
	private static function who( int $uid ): string {
		$code = $uid > 0 && class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::initials_of( $uid ) : '';
		$u    = '' === $code && $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (string) $u->display_name : $code;
	}

	/** A stored moment (UTC) as the business writes a day and a time, or ''. */
	public static function moment( string $utc ): string {
		$t = '' !== $utc ? (int) strtotime( $utc . ' UTC' ) : 0;
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() . ' ' . ZDZ_Business_Profile::time_format() : 'n/j/Y g:i a';
		return $t > 0 ? ( function_exists( 'wp_date' ) ? (string) wp_date( $f, $t ) : gmdate( $f, $t ) ) : '';
	}

	/** A plain day ("Y-m-d") as the business writes it, or ''. */
	private static function day( string $ymd ): string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return '';
		}
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y';
		return gmdate( $f, (int) strtotime( $ymd . ' 12:00:00 UTC' ) );
	}

	/* ------------------------------------------------------------------ where it stands */

	/** The newest send: { on, desk }; a re-send from the Document desk counts, when it is newer than the app's own. */
	private static function sent( array $row ): array {
		$own  = (string) ( $row['sent_at'] ?? '' );
		$bid  = (string) ( $row['billing_doc_id'] ?? '' );
		$desk = '' !== $bid && class_exists( 'ZEST_Follow_Clock' ) ? (string) ( ZEST_Follow_Clock::desk_map( array( $bid ) )[ $bid ]['s'] ?? '' ) : '';
		$by   = '' !== $desk && $desk > $own;
		return array( 'on' => self::moment( $by ? $desk : $own ), 'desk' => $by );
	}

	private static function accepted( array $row ): string {
		if ( empty( $row['accepted_at'] ) && ! in_array( (string) ( $row['status'] ?? '' ), array( 'accepted', 'converted' ), true ) ) {
			return '';
		}
		$on = ! empty( $row['accepted_at'] ) ? ZEST_Accept_Record::day( (string) $row['accepted_at'] ) : '';
		$by = self::alone() ? '' : self::who( (int) ( $row['accepted_by'] ?? 0 ) );   // nobody else could have
		if ( '' === $on ) {
			return __( 'Accepted', 'zorderz' );
		}
		switch ( (string) ( $row['accepted_source'] ?? '' ) ) {
			case 'paper':
				/* translators: %s: a date */
				return sprintf( __( 'Accepted %s: signed on paper', 'zorderz' ), $on );
			case 'agreement':
				/* translators: %s: a date */
				return sprintf( __( 'Accepted %s: the customer signed the agreement', 'zorderz' ), $on );
			case 'desk':
				/* translators: %s: a date */
				return sprintf( __( 'Accepted %s: the customer approved it on their page', 'zorderz' ), $on );
		}
		/* translators: 1: a date, 2: a person's code or name */
		return '' !== $by ? sprintf( __( 'Accepted %1$s, recorded by %2$s', 'zorderz' ), $on, $by ) : sprintf( /* translators: %s: a date */ __( 'Accepted %s', 'zorderz' ), $on );
	}

	/**
	 * @return array{ word:string, approved:string, approved_by:string, approved_on:string, sent_on:string, sent_desk:bool, accepted:string, email:string, needs_email:bool,
	 *                said_no:bool (somebody who works alone noted it), own_mail:bool (this site emails it itself), by_text:bool, tel:string (ZEST_Own_Text: from their own phone), alone:bool (alone()), invoice:array|null (own_invoice()), elsewhere:bool, needs_price:bool, fp:string,
	 *                may:array<string,bool> }
	 */
	public static function state( array $row, array $doc, string $from, int $uid ): array {
		$unread = '' !== (string) ( $row['billing_doc_id'] ?? '' ) && 'billing' !== $from;   // the billing system's, and not read just now
		$ok     = (string) ( $row['approved_fp'] ?? '' );
		$fp     = ZEST_Approve::approval_fp( $doc );
		$sent   = self::sent( $row );
		$void   = 'void' === (string) ( $row['status'] ?? '' );
		$done   = null !== ZEST_Accept_Record::refusal( $row );
		$away   = 0 !== (int) ( $doc['vis_state'] ?? 0 );
		$email  = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' ) : trim( (string) ( $row['customer_email'] ?? '' ) );
		$admin  = ZEST_Access::is_admin_tier( $uid );
		$can    = ZEST_Billing_Doc::available();
		$own    = ZEST_Own_Mail::offered( $row );
		$no     = self::alone() && ZEST_Accept_Record::said_no( $row );   // nothing goes to them, until it is open again
		return array(
			'word'        => $away ? __( 'Archived', 'zorderz' ) : ZEST_Lists::word( $row ),
			'approved'    => '' === $ok ? 'no' : ( $unread ? 'unread' : ( hash_equals( $ok, $fp ) ? 'yes' : 'changed' ) ),
			'approved_by' => '' === $ok ? '' : self::who( (int) ( $row['approved_by'] ?? 0 ) ),
			'approved_on' => '' === $ok ? '' : self::moment( (string) ( $row['approved_at'] ?? '' ) ),
			'sent_on'     => $sent['on'],
			'sent_desk'   => $sent['desk'],
			'accepted'    => self::accepted( $row ),
			'email'       => $email,
			'needs_email' => ZEST_Lists::needs_email( $row ) || ( $own && '' === $email ),
			'own_mail'    => $own,
			'tel'         => ZEST_Own_Text::offered( $row ) ? ZEST_Own_Text::number( $row ) : '',
			'by_text'     => ZEST_Own_Text::offered( $row ),
			'alone'       => self::alone(),
			'said_no'     => $no,
			'invoice'     => $no ? null : self::own_invoice( $row ),
			/** The work of this estimate, where Jobs knows it: { job, when, done, started }. @param array|null $is @param int $id */
			'visit'       => self::alone() ? apply_filters( 'zest_visit_of', null, (int) $row['id'] ) : null,
			'deposit'     => self::alone() ? ZEST_Deposit_Limit::asked( (string) ( $row['notes'] ?? '' ) ) : 0,
			'elsewhere'   => self::elsewhere( $row ),
			'needs_price' => ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $doc ) ) <= 0.004,
			'fp'          => $unread ? '' : $fp,
			'may'         => array(
				'approve' => ! $void && ! $away && ! $no,
				'send'    => ! $void && ! $away && ! $no && ( $can || $own || ( class_exists( 'ZEST_Away' ) && ZEST_Away::can_email( $row, $uid ) ) ),
				'invoice' => ! $void && ! $no && null !== self::own_invoice( $row ),
				'accept'  => ! $done && ! $away,
				'person'  => ! $void,
				'refresh' => $can && '' !== (string) ( $row['billing_doc_id'] ?? '' ),
				'off'     => $admin && ! $void,
				'back'    => $admin && $void,
			) + ( self::alone() ? array( 'no' => ! $away && ZEST_Accept_Record::says_no( $row ) ) : array() ),   // a team records a no with its follow-up
		);
	}

	/**
	 * Does one person run everything here? Then nobody approves for somebody else: the press that sends it is the approval. The
	 * server approves and checks it like any other; only the screen asks once in place of three times.
	 */
	public static function alone(): bool {
		return class_exists( 'ZDZ_Home_Start' ) && ZDZ_Home_Start::alone();
	}

	/** Does the billing system or the CRM have something of this estimate, which taking it off the lists here leaves there? */
	private static function elsewhere( array $row ): bool {
		return '' !== trim( (string) ( $row['billing_doc_id'] ?? '' ) ) || '' !== ZEST_Crm_Lead::id( $row['nutshell_lead_id'] ?? '' );
	}

	/**
	 * The invoice this site makes of the estimate itself, where no billing system does: { id (0: none yet), number, url, facts
	 * (ZEST_Own_Invoice::facts(), where this site sends it and notes its payments) }, for whoever
	 * may keep invoices here (as on the page of all documents); null for anybody else, for an estimate that is not this site's alone, and
	 * for one the Document desk makes the invoice of (ZEST_Desk_Door).
	 */
	public static function own_invoice( array $row ): ?array {
		if ( '' !== (string) ( $row['billing_doc_id'] ?? '' ) || 'estimate' !== (string) ( $row['doc_type'] ?? 'estimate' ) || ZEST_Access::is_pv_test( $row )
			|| ! function_exists( 'zest_rest_admin_only' ) || ! zest_rest_admin_only() ) {
			return null;
		}
		$id = (int) ( $row['converted_invoice_id'] ?? 0 );
		if ( $id > 0 ) {
			global $wpdb;
			$no = $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_number FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name; the id is a placeholder
			if ( null !== $no && self::alone() && 'void' === (string) ( $row['status'] ?? '' ) ) {
				return null;   // it went off the lists with the estimate, and comes back with it
			}
			if ( null !== $no ) {
				return array( 'id' => $id, 'number' => (string) $no, 'url' => home_url( self::alone() ? '/?zest_inv=' . $id : '/?zdz_docs=1#invoice-' . $id ), 'facts' => class_exists( 'ZEST_Own_Invoice' ) ? ZEST_Own_Invoice::facts( $id, $row ) : null );
			}
		}
		if ( ZEST_FreshBooks::is_configured() ) {
			return null;   // a billing system makes the next ones; one that was made here before it was connected is still opened
		}
		if ( class_exists( 'ZEST_Desk_Door' ) && null !== ZEST_Desk_Door::for_row( $row, 'local', (int) get_current_user_id() ) ) {
			return null;   // the Document desk has this estimate and makes its invoice: never one here and one there
		}
		return array( 'id' => 0, 'number' => '', 'url' => '' );   // none yet, or the one it had is gone
	}

	/** zest_make_invoice { id }: an invoice of this site's own from the estimate as it is now. Pressed twice, it is one invoice. */
	public static function ajax_invoice(): void {
		list( , $row ) = ZEST_Access::load_owned( 'id', true );
		if ( null === self::own_invoice( $row ) ) {
			wp_send_json_error( array( 'message' => __( 'The invoice of this estimate is made elsewhere, or by an administrator.', 'zorderz' ) ), 403 );
		}
		if ( 'void' === (string) ( $row['status'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'This estimate was taken off the lists. Put it back first.', 'zorderz' ) ) );
		}
		if ( ! (int) ( $row['converted_invoice_id'] ?? 0 ) && class_exists( 'ZEST_Price_Book_Lines' ) && ZEST_Price_Book_Lines::has_options( (array) ( ZEST_Deposit_Check::doc_for( $row, false )[0]['lines'] ?? array() ) ) ) {
			wp_send_json_error( array( 'code' => 'options', 'message' => __( 'This estimate still offers two options of one line, and its total counts both. Remove the one the customer did not choose, then make the invoice.', 'zorderz' ) ) );
		}
		$id  = (int) ZEST_Doc_Renderer::convert_estimate_to_invoice( (int) $row['id'] );
		$now = $id > 0 ? self::own_invoice( ZEST_Access::row( (int) $row['id'] ) ?: $row ) : null;
		if ( ! $now || ! $now['id'] ) {
			wp_send_json_error( array( 'message' => __( 'The invoice could not be made just now. Try again in a minute.', 'zorderz' ) ) );
		}
		/* translators: %s: an invoice's number */
		wp_send_json_success( $now + array( 'message' => sprintf( __( 'Invoice #%s is made.', 'zorderz' ), $now['number'] ) ) );
	}

	/** Around the lines, as the customer's copy has it. */
	public static function paper( array $row, array $doc, string $from ): array {
		$s     = static function ( $v ): string { return self::cut( $v ); };
		$bill  = 'billing' === $from;
		$date  = $bill ? (string) ( $doc['create_date'] ?? '' ) : (string) ( ! empty( $row['doc_date'] ) ? $row['doc_date'] : substr( (string) ( $row['created_at'] ?? '' ), 0, 10 ) );
		$city  = trim( $s( $row['customer_city'] ?? '' ) . ', ' . trim( $s( $row['customer_state'] ?? '' ) . ' ' . $s( $row['customer_zip'] ?? '' ) ), ', ' );
		return array(
			'number' => (string) ( $row['billing_doc_num'] ?? '' ),
			'to'     => array_values( array_filter( array( $s( $row['customer_name'] ?? '' ), $s( $row['customer_org'] ?? '' ) !== $s( $row['customer_name'] ?? '' ) ? $s( $row['customer_org'] ?? '' ) : '', $s( $row['customer_street'] ?? '' ), $city ), 'strlen' ) ),
			'date'   => self::day( $date ),
			'terms'  => $s( $doc['terms'] ?? '' ),
			'notes'  => $bill ? $s( $doc['notes'] ?? '' ) : ZEST_Accept_Record::kept_inside( $s( $doc['notes'] ?? '' ) ),   // who recorded the yes stands under "Where it stands"
		);
	}

	/* ------------------------------------------------------------------ asking the billing system now */

	/** The first of these keys that holds words. */
	private static function first( array $from, array $keys ): string {
		foreach ( $keys as $k ) {
			$v = $from[ $k ] ?? '';
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				return trim( $v );
			}
		}
		return '';
	}

	/** A time the billing system gives, as the business reads one; what is no time is left out. */
	private static function their_time( string $v ): string {
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2})(?::\d{2})?)?/', $v, $m ) ) {
			return '';
		}
		return self::day( $m[1] );
	}

	/**
	 * What happened to the estimate there, and what was written on it: { events: [ { what, on } ], messages: [ { who, text,
	 * on } ] }, the newest first where they carry days. The billing system does not promise the shape of either, so an entry
	 * that says nothing readable is left out, never guessed at.
	 */
	public static function activity( array $est ): array {
		$out  = array( 'events' => array(), 'messages' => array() );
		$logs = is_array( $est['audit_logs'] ?? null ) ? $est['audit_logs'] : ( is_array( $est['auditlogs'] ?? null ) ? $est['auditlogs'] : array() );
		foreach ( $logs as $l ) {
			$what = is_array( $l ) ? self::first( $l, array( 'event', 'action', 'type', 'description', 'name' ) ) : '';
			if ( '' !== $what && count( $out['events'] ) < self::MOST ) {
				$out['events'][] = array( 'what' => ucfirst( mb_substr( self::cut( str_replace( '_', ' ', $what ) ), 0, 120, 'UTF-8' ) ), 'on' => self::their_time( self::first( $l, array( 'created_at', 'date', 'timestamp', 'logged_at', 'updated' ) ) ) );
			}
		}
		foreach ( is_array( $est['comments'] ?? null ) ? $est['comments'] : array() as $c ) {
			$text = is_array( $c ) ? self::first( $c, array( 'comment', 'content', 'body', 'text', 'message' ) ) : '';
			if ( '' !== $text && count( $out['messages'] ) < self::MOST ) {
				$text = trim( wp_strip_all_tags( $text ) );
				$out['messages'][] = array( 'who' => mb_substr( self::cut( self::first( $c, array( 'commenter', 'author', 'name', 'fname', 'username' ) ) ), 0, 80, 'UTF-8' ), 'text' => mb_substr( self::cut( $text ), 0, self::MAX_WORDS, 'UTF-8' ), 'on' => self::their_time( self::first( $c, array( 'created_at', 'date', 'timestamp', 'updated' ) ) ) );
			}
		}
		return $out;
	}

	/** { ok, message, state, events, messages } */
	public static function refresh( array $row, int $uid ): array {
		$bid = (string) ( $row['billing_doc_id'] ?? '' );
		if ( '' === $bid || ! ZEST_Billing_Doc::available() ) {
			return array( 'ok' => false, 'message' => __( 'This estimate is not in the billing system, so there is nothing to ask there.', 'zorderz' ) );
		}
		$got = ZEST_Billing_Doc::with_activity( $bid );
		if ( null === $got ) {
			return array( 'ok' => false, 'message' => __( 'The billing system could not be read just now. Try again in a minute.', 'zorderz' ) );
		}
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::keep_status( array( $row ), $got );
		}
		if ( ZEST_FreshBooks::reads_accepted( $got ) ) {
			ZEST_Accept_Watch::stamp( $row, 'sync', 0, ZEST_Accept_Watch::is_backlog( $row, $got ), $got );
		}
		$row = ZEST_Access::row( (int) $row['id'] ) ?: $row;
		list( $doc, $from ) = isset( $got['lines'] ) ? array( $got, 'billing' ) : ZEST_Deposit_Check::doc_for( $row );
		$said = ZEST_Billing_Doc::is_invoiced( $got ) ? __( 'An invoice was made from this estimate in the billing system.', 'zorderz' ) : '';
		return array( 'ok' => true, 'message' => $said, 'state' => self::state( $row, $doc, $from, $uid ) ) + self::activity( $got );
	}

	public static function ajax_refresh(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$r = self::refresh( $row, $uid );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => $r['message'] ) );
		}
		wp_send_json_success( $r );
	}

	/* ------------------------------------------------------------------ what it was made from */

	/** { words, photos: [ { thumb, full } ], left_out: [ { what, why } ] } */
	public static function original( array $row, int $uid ): array {
		$out = array();
		$rej = json_decode( (string) ( $row['rejected_json'] ?? '' ), true );
		foreach ( is_array( $rej ) ? array_slice( $rej, 0, 50 ) : array() as $r ) {
			$what = is_array( $r ) ? self::first( $r, array( 'text', 'description', 'name' ) ) : ( is_string( $r ) ? trim( $r ) : '' );
			if ( '' !== $what ) {
				$out[] = array( 'what' => self::cut( $what ), 'why' => is_array( $r ) ? self::cut( self::first( $r, array( 'reason', 'reject_reason' ) ) ) : '' );
			}
		}
		/**
		 * The photos an estimate was made from, as { thumb, full }: addresses that check who asks, never a file's own. Another
		 * part of the app that keeps photos with their estimate adds them here.
		 *
		 * @param array $photos []
		 * @param array $row    The estimate.
		 * @param int   $uid    Who is looking.
		 */
		$photos = (array) apply_filters( 'zest_estimate_photos', array(), $row, $uid );
		$own    = (string) ( $row['image_url'] ?? '' );
		if ( ! $photos && preg_match( '#^https?://#i', $own ) ) {
			$photos[] = array( 'thumb' => $own, 'full' => $own );
		}
		$list = array();
		foreach ( $photos as $p ) {
			$full = is_array( $p ) ? esc_url_raw( (string) ( $p['full'] ?? '' ) ) : '';
			if ( '' !== $full ) {
				$list[] = array( 'thumb' => esc_url_raw( (string) ( $p['thumb'] ?? $full ) ), 'full' => $full );
			}
		}
		return array( 'words' => self::cut( $row['input_text'] ?? '' ), 'photos' => $list, 'left_out' => $out );
	}

	public static function ajax_original(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		wp_send_json_success( self::original( $row, $uid ) );
	}

	/* ------------------------------------------------------------------ off the lists, and back */

	/** { ok, message } The record off every list, or back as what it was: the days on it say what. */
	public static function off( array $row, int $uid, bool $back ): array {
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			return array( 'ok' => false, 'message' => __( 'Only an administrator can take an estimate off the lists.', 'zorderz' ) );
		}
		global $wpdb;
		$t  = ZEST_DB::estimates_table();
		$id = (int) $row['id'];
		if ( $back ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = CASE WHEN converted_invoice_id > 0 THEN 'converted' WHEN accepted_at IS NOT NULL THEN 'accepted' WHEN sent_at IS NOT NULL THEN 'sent' ELSE 'created' END WHERE id = %d AND status = 'void'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'void' WHERE id = %d AND doc_type = 'estimate'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
		}
		$now = ZEST_Access::row( $id );
		if ( ! is_array( $now ) || $back === ( 'void' === (string) $now['status'] ) ) {
			return array( 'ok' => false, 'message' => __( 'That could not be saved just now. Try again in a minute.', 'zorderz' ) );
		}
		if ( self::alone() ) {   // nobody else would take them off one by one
			ZEST_Own_Invoice::off( $now, $back );
			/** One person took an estimate off the lists, or put it back. Its job goes with it. @param int $id @param bool $back */
			do_action( 'zest_taken_off', $id, $back );
		}
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::forget_due();
		}
		error_log( 'Zorderz Estimates: estimate id ' . $id . ( $back ? ' is back on the lists' : ' was taken off the lists' ) . ' by user ' . $uid . '.' );
		return array( 'ok' => true, 'message' => $back
			? __( 'It is back on the lists.', 'zorderz' )
			: ( self::elsewhere( $row )
				? __( 'It is off the lists. Nothing was changed in the billing system or in the CRM: if it should be gone there too, do that there. You still find it in History, to put it back.', 'zorderz' )
				: __( 'It is off the lists. You still find it in History, to put it back.', 'zorderz' ) ) );
	}

	public static function ajax_off(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$r = self::off( $row, $uid, isset( $_POST['back'] ) && '1' === $_POST['back'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => $r['message'] ) );
		}
		wp_send_json_success( array( 'message' => $r['message'] ) );
	}

	/* ------------------------------------------------------------------ the round, now */

	private static function admin(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This is for the owner and administrators.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	/**
	 * { estimates, billing, crm }: how many there are, how many the billing system has, and how many the CRM has a lead for. Each
	 * estimate once: rows of one share its id in the billing system.
	 */
	public static function counts(): array {
		global $wpdb;
		$t   = ZEST_DB::estimates_table();
		$one = "CASE WHEN billing_doc_id = '' THEN CONCAT('row ', id) ELSE billing_doc_id END";
		$r   = $wpdb->get_row( "SELECT COUNT(DISTINCT {$one}) AS n, COUNT(DISTINCT CASE WHEN billing_doc_id <> '' THEN billing_doc_id END) AS b, COUNT(DISTINCT CASE WHEN crm_lead_id <> '' THEN {$one} END) AS c FROM {$t} WHERE doc_type = 'estimate' AND status <> 'void'" . ZEST_Access::real_sql(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed name, $one a fixed text; real_sql() one of two fixed texts; no value in it
		return array( 'estimates' => (int) ( $r['n'] ?? 0 ), 'billing' => (int) ( $r['b'] ?? 0 ), 'crm' => (int) ( $r['c'] ?? 0 ) );
	}

	public static function ajax_counts(): void {
		self::admin();
		wp_send_json_success( self::counts() + array( 'can' => ZEST_FreshBooks::is_configured() ) );
	}

	public static function ajax_sync(): void {
		self::admin();
		if ( ! ZEST_FreshBooks::is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'The billing system is not connected.', 'zorderz' ) ) );
		}
		global $wpdb;
		$lock = 'zest_sync_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( ( null !== $held && '0' === (string) $held ) || get_transient( 'zest_sync_now' ) ) {
			wp_send_json_error( array( 'message' => __( 'This was done a moment ago, or is being done now. Wait a minute.', 'zorderz' ) ) );
		}
		try {
			set_transient( 'zest_sync_now', 1, self::SYNC_S );
			ignore_user_abort( true );
			$did = ZEST_Dashboard::cron_sync_estimates();
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		if ( 0 === $did['read'] && $did['of'] > 0 ) {
			wp_send_json_error( array( 'message' => self::sync_words( $did ) ) );
		}
		wp_send_json_success( self::counts() + array( 'can' => true, 'message' => self::sync_words( $did ) ) );
	}

	/** A round (ZEST_Dashboard::cron_sync_estimates()) in a sentence or two: how many of how many were compared, and what ended it. */
	private static function sync_words( array $did ): string {
		$down   = 'down' === $did['why'];
		$signin = __( 'The billing system refused the sign-in. Connect it again under Zorderz → Credentials.', 'zorderz' );
		$denied = __( 'The billing system does not let this connection read estimates. Connect it again under Zorderz → Credentials, with access to estimates.', 'zorderz' );
		if ( 0 === $did['of'] ) {
			return __( 'There was nothing to compare: every estimate in the billing system is accepted, or none is there.', 'zorderz' );
		}
		if ( 0 === $did['read'] ) {
			$why = array( 'signin' => $signin, 'off' => $signin, 'denied' => $denied . ' ' . __( 'Nothing was compared.', 'zorderz' ) );
			return $down ? __( 'The billing system does not answer. Nothing was compared. Try again in a few minutes.', 'zorderz' )
				: ( $why[ $did['why'] ] ?? __( 'The billing system answered, and gave none of the estimates. Nothing was compared.', 'zorderz' ) );
		}
		$say = $did['read'] === $did['of']
			/* translators: %d: a number of estimates */
			? sprintf( _n( 'The %d estimate that is not accepted yet was compared with the billing system.', 'All %d estimates that are not accepted yet were compared with the billing system.', $did['of'], 'zorderz' ), $did['of'] )
			/* translators: 1: how many were compared, 2: how many there are */
			: sprintf( __( '%1$d of the %2$d estimates that are not accepted yet were compared with the billing system.', 'zorderz' ), $did['read'], $did['of'] );
		$end = array(
			'down'   => __( 'Then it stopped answering. Try again in a few minutes.', 'zorderz' ),
			'signin' => $signin,
			'off'    => $signin,
			'denied' => $denied,
			'time'   => __( 'Then the time for one round was up. Press again in a minute for the next ones.', 'zorderz' ),
			'most'   => __( 'Press again in a minute for the next ones.', 'zorderz' ),
		);
		$gone = $did['asked'] - $did['read'];
		return $say . ( isset( $end[ $did['why'] ] ) ? ' ' . $end[ $did['why'] ]
			/* translators: %d: a number of estimates */
			: ( $gone > 0 ? ' ' . sprintf( __( 'It gave no document for %d of them.', 'zorderz' ), $gone ) : '' ) );
	}
}
