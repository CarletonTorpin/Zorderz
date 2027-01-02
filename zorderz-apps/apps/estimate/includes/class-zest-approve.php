<?php
/**
 * ZEST_Approve - Approve and Send, with every check in front of them.
 *
 *   zest_approve {id, fp?, language_ok?, disaster_repair?}
 *     1. the estimate is the person's (ZEST_Access), never the shared device, and still the copy they looked at (fp, the
 *        fingerprint the screen was given with it): one that changed since is not approved unseen;
 *     2. refused while it surely asks a deposit over the limit (ZEST_Deposit_Check) or still offers two options of one
 *        line (ZEST_Price_Book_Lines: the total counts both until one is chosen);
 *     3. where the payment-notes switch wants a schedule (ZEST_Terms_Note::wanted) and the estimate is in a schedule
 *        group, the schedule block goes into the notes (in the billing system and this app's copy); a schedule typed by
 *        hand under the same heading refuses instead of a second one; an estimate that left scope loses the block;
 *     4. with the agreements app: the language question is asked once per estimate (an administrator may answer again),
 *        ensure() makes or refreshes the agreement, and the person who approves signs for the business, when they see
 *        prices (someone who doesn't approves as before and signs nothing, so Send waits for someone who does).
 *   zest_send {id, to?}
 *     to: the address the person was shown, only compared: an estimate that has another one by now is not sent;
 *     only an approved estimate, and only the copy that was approved: Approve keeps a fingerprint of the estimate as it
 *     was approved (approval_fp: its lines, notes, terms, customer, total and reference), and any change since, here or
 *     in the billing system, means approving again;
 *     the deposit check again; an in-scope estimate whose schedule is missing or out of date is refused; with the
 *     agreements app, an agreement the business has not signed for this copy is refused; one archived in the billing
 *     system, and one without a price (unless this person may give those out), stays here; then the billing system emails it
 *     (its copy checked for gate codes first), or this site does where there is nothing else to send with (ZEST_Own_Mail), and
 *     this app's row says sent. One send at a time, and none within RESEND_S of
 *     the last, so two presses never write to a customer twice.
 *
 * Both record the action in the Usage view (ZDZ_Usage, through zest_usage()). Nothing here is a model's.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-own-lines.php';
require_once __DIR__ . '/class-zest-own-mail.php';   // the site's own email, where nothing else sends

class ZEST_Approve {

	/** Seconds after a send in which the same estimate is not sent again. */
	const RESEND_S = 60;

	public static function init(): void {
		add_action( 'wp_ajax_zest_approve', array( __CLASS__, 'ajax_approve' ) );
		add_action( 'wp_ajax_zest_send', array( __CLASS__, 'ajax_send' ) );
	}

	private static function sees_prices( int $uid ): bool {
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return false;
		}
		$p = class_exists( 'ZEST_Dashboard' ) ? ZEST_Dashboard::get_resolved_permissions( $uid ) : array( 'view_pricing' => true );
		return ! empty( $p['view_pricing'] );
	}

	/**
	 * What an approval is bound to: the estimate exactly as it is, every line's words, quantity and price, the notes,
	 * the terms, the customer and the address printed on it, the total and the reference.
	 */
	public static function approval_fp( array $doc ): string {
		$lines = ZEST_Line_Edits::lines_from_doc( $doc );
		$amt   = is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['amount'] ?? 0 ) : ( $doc['amount'] ?? 0 );
		$notes = (string) ( $doc['notes'] ?? '' );
		$parts = array(
			// (the line "Mark accepted" adds changes nothing the customer was asked to say yes to)
			ZEST_Line_Edits::base_hash( $lines, class_exists( 'ZEST_Accept_Record' ) ? ZEST_Accept_Record::without_line( $notes ) : $notes ),
			trim( (string) ( $doc['terms'] ?? '' ) ),
			(string) ( $doc['customerid'] ?? '' ),
			number_format( is_numeric( $amt ) ? (float) $amt : 0.0, 2, '.', '' ),
			trim( (string) ( $doc['po_number'] ?? '' ) ),
			implode( '/', array_map( static function ( $k ) use ( $doc ) {
				return trim( is_scalar( $doc[ $k ] ?? null ) ? (string) $doc[ $k ] : '' );
			}, array( 'fname', 'lname', 'organization', 'street', 'street2', 'city', 'province', 'code', 'country', 'currency_code' ) ) ),
		);
		return hash( 'sha256', 'zest-approve-v1|' . implode( '|', $parts ) );
	}

	/** Is this copy the one that was approved? { code, message } when not, else null. */
	public static function approval_refusal( array $row, array $doc ): ?array {
		$fp = (string) ( $row['approved_fp'] ?? '' );
		if ( '' === $fp ) {
			return array( 'code' => 'needs_approval', 'message' => __( 'Approve this estimate before sending it: open it, check it and press Approve.', 'zorderz' ) );
		}
		if ( ! hash_equals( $fp, self::approval_fp( $doc ) ) ) {
			return array( 'code' => 'needs_approval', 'message' => __( 'This estimate changed after it was approved, so it was not sent. Check it again and approve it.', 'zorderz' ) );
		}
		return null;
	}

	/** The local row follows a write: these columns (codes cut by the zest_row_data filter). */
	private static function update_row( array $row, array $data ): void {
		global $wpdb;
		$data['seal_hold'] = (string) ( $row['seal_hold'] ?? '' );   // a new code is sealed under the row's own hold
		$data = array_intersect_key( (array) apply_filters( 'zest_row_data', $data, (int) get_current_user_id() ), $data );
		$wpdb->update( ZEST_DB::estimates_table(), $data, array( 'id' => (int) $row['id'] ) );
	}

	/** Write new notes (and terms) where the estimate lives: the billing system (when it has it) and this app's row. */
	private static function write_notes( array $row, array $doc, string $from, string $notes, ?string $terms ): array {
		if ( 'billing' === $from ) {
			$f = array( 'notes' => $notes );
			if ( null !== $terms ) {
				$f['terms'] = $terms;
			}
			$res = ZEST_Billing_Doc::put( 'estimate', (string) $row['billing_doc_id'], $f, (string) ( $doc['create_date'] ?? '' ) );
			if ( empty( $res['ok'] ) ) {
				return $res;
			}
		}
		$data = array( 'notes' => $notes, 'updated_at' => current_time( 'mysql', true ) );
		if ( null !== $terms ) {
			$data['terms'] = $terms;
		}
		self::update_row( $row, $data );
		return array( 'ok' => true, 'error' => '' );
	}

	/**
	 * Approve one estimate. $in: fp (the copy the person looked at, '' not said), language_ok ('yes' | 'no' | ''),
	 * disaster_repair ('yes' | 'no' | ''). Returns { ok, code, message, ask? }; ask = 'language' when the agreement needs the
	 * language answer first (nothing written).
	 */
	public static function approve( array $row, int $uid, array $in = array() ): array {
		if ( ZEST_Access::is_pv_test( $row ) ) {
			return array( 'ok' => false, 'code' => 'pv_test', 'message' => ZEST_PV_Test::words( 'fixed' ) );   // no agreement, no schedule, no billing write
		}
		if ( 'void' === (string) ( $row['status'] ?? '' ) ) {
			return array( 'ok' => false, 'code' => 'void', 'message' => __( 'This estimate was taken off the lists. Put it back first.', 'zorderz' ) );
		}
		// What is approved is what stands on the screen: one that never got the business's own lines gets them now, and is looked at again.
		$own = ZEST_Own_Lines::before_it_goes( $row, $uid );
		if ( $own['look'] ) {
			return array( 'ok' => false, 'code' => 'moved', 'message' => $own['said'] );
		}
		$row = $own['row'];
		// One that is only in this app goes to the billing system first: from there it can be emailed.
		$moved = class_exists( 'ZEST_Dashboard' ) ? ZEST_Dashboard::to_billing( $row, $uid ) : array( 'row' => $row, 'message' => '' );
		if ( (string) ( $moved['row']['billing_doc_id'] ?? '' ) !== (string) ( $row['billing_doc_id'] ?? '' ) ) {
			$in['fp'] = '';   // made there a moment ago from the very copy that was looked at
		}
		if ( ! empty( $moved['look'] ) ) {
			return array( 'ok' => false, 'code' => 'moved', 'message' => $moved['message'] );
		}
		$r = self::approve_now( $moved['row'], $uid, $in );
		if ( '' !== $moved['message'] . $own['said'] ) {
			$r['message'] = trim( (string) ( $r['message'] ?? '' ) . ' ' . trim( $moved['message'] . ' ' . $own['said'] ) );
		}
		return $r;
	}

	private static function approve_now( array $row, int $uid, array $in ): array {
		$id = (int) $row['id'];
		list( $doc, $from ) = ZEST_Deposit_Check::doc_for( $row );
		$seen = (string) ( $in['fp'] ?? '' );
		if ( '' !== $seen && ! hash_equals( self::approval_fp( $doc ), $seen ) ) {
			return array( 'ok' => false, 'code' => 'moved', 'message' => __( 'This estimate changed since you opened it, so it was not approved. Look at it as it is now, then approve it.', 'zorderz' ) );
		}
		$no = ZEST_Deposit_Check::refusal( $row, $doc, 'approved', $uid );
		if ( $no ) {
			return array( 'ok' => false ) + $no;
		}
		if ( class_exists( 'ZEST_Price_Book_Lines' ) && ZEST_Price_Book_Lines::has_options( (array) ( $doc['lines'] ?? array() ) ) ) {
			return array( 'ok' => false, 'code' => 'options', 'message' => __( 'This estimate still offers two options of one line, and its total counts both. Remove the one the customer did not choose, then approve.', 'zorderz' ) );
		}
		$sees  = self::sees_prices( $uid );
		$notes = (string) ( $doc['notes'] ?? '' );
		$plan  = ZEST_Payment_Plan::build( $doc );
		$plan['tax_included'] = ZEST_Terms_Note::tax_included( $doc );
		$want  = ZEST_Terms_Note::wanted( $doc + array( 'customer_name' => (string) ( $row['customer_name'] ?? '' ) ) );
		$seam  = ZEST_Terms_Note::seam() && $plan['in_scope'] && $plan['ok'] && $want;

		// the language answer, when an agreement may follow
		$lang = isset( $in['language_ok'] ) ? (string) $in['language_ok'] : '';
		if ( in_array( $lang, array( 'yes', 'no' ), true ) && ! ZEST_Terms_Note::set_language( $id, 'yes' === $lang, $uid ) ) {
			return array( 'ok' => false, 'code' => 'language_kept', 'message' => __( 'The answer kept for this estimate is No. An administrator can answer again.', 'zorderz' ) );
		}
		$ans = ZEST_Terms_Note::language( $id );
		if ( $seam && $sees && null === $ans ) {
			return array( 'ok' => false, 'code' => 'ask', 'ask' => 'language', 'message' => __( 'Was the sale made in the agreement\'s language? Answer once for this estimate.', 'zorderz' ) );
		}
		// the staff questions the job's legal packs ask (a disaster repair, ...): answered once per estimate, never assumed
		$answers = array();
		if ( $seam ) {
			$region = ZEST_Deposit_Check::region( $row );
			foreach ( ZEST_Terms_Note::staff_questions( $region ) as $qid => $key ) {
				$given = (string) ( $in[ $key ] ?? '' );
				if ( in_array( $given, array( 'yes', 'no' ), true ) ) {
					ZEST_Terms_Note::set_staff_answer( $id, $qid, 'yes' === $given );
				}
				$answers[ $key ] = ZEST_Terms_Note::staff_answer( $id, $qid );
				if ( null === $answers[ $key ] && $sees ) {
					$ask = ZEST_Terms_Note::staff_words( $region )[ $qid ] ?? '';
					return array( 'ok' => false, 'code' => 'ask', 'ask' => $key, 'message' => trim( $ask . ' ' . __( 'The agreement for this job asks a question first. Answer it once for this estimate.', 'zorderz' ) ) );
				}
			}
		}

		// the schedule in the notes
		$url = '';
		if ( $want && $plan['in_scope'] ) {
			if ( ! $plan['ok'] ) {
				return array( 'ok' => false, 'code' => 'plan', 'message' => __( 'The payment schedule can\'t be worked out:', 'zorderz' ) . ' ' . implode( '; ', $sees ? $plan['why'] : $plan['why_plain'] ) . '.' );
			}
			if ( ZEST_Terms_Note::lookalike( $notes ) ) {
				return array( 'ok' => false, 'code' => 'lookalike', 'message' => __( 'The notes already hold a payment schedule typed by hand. Take it out, then approve: the app writes the schedule itself.', 'zorderz' ) );
			}
			$url   = ZEST_Terms_Note::link_for( $id );
			$block = ZEST_Terms_Note::render( $plan, '' !== $url ? ZEST_Terms_Note::link_line( $url ) : ZEST_Terms_Note::phone_line() );
			$new   = ZEST_Terms_Note::put( $notes, $block );
			if ( $new !== $notes ) {
				$w = self::write_notes( $row, $doc, $from, $new, ZEST_Terms_Note::TERMS );
				if ( empty( $w['ok'] ) ) {
					return array( 'ok' => false, 'code' => 'write', 'message' => (string) $w['error'] );
				}
				$doc['notes'] = $new;
			}
		} elseif ( ZEST_Terms_Note::has_block( $notes ) ) {
			$w = self::write_notes( $row, $doc, $from, ZEST_Terms_Note::take_out( $notes ), null );
			if ( empty( $w['ok'] ) ) {
				return array( 'ok' => false, 'code' => 'write', 'message' => (string) $w['error'] );
			}
		}

		// the agreement
		$signed = false;
		$said   = '';
		if ( $seam ) {
			$req = ZEST_Terms_Note::request( $row, $doc, $plan, $ans, $answers );
			if ( is_array( $req ) ) {
				$r = ZEST_Terms_Note::ensure( $req );
				if ( $r['ok'] && $sees ) {
					$s      = ZEST_Terms_Note::contractor_sign( $id, $uid, (string) $req['doc_hash'] );
					$signed = ! empty( $s['ok'] );
					$said   = $signed ? '' : (string) $s['message'];
				} elseif ( ! $r['ok'] && ! in_array( $r['code'], array( 'mode_off', 'absent' ), true ) ) {
					$said = (string) $r['message'];
				}
				$key = ZEST_Terms_Note::signed_key( $doc, $plan, (string) ( $row['billing_doc_num'] ?? '' ), (string) ( $doc['create_date'] ?? substr( (string) ( $row['created_at'] ?? '' ), 0, 10 ) ) );
				ZEST_Terms_Note::settle( $id, $key, $signed, $uid, $req, ZEST_Terms_Note::seller( $row )['uid'] );
			}
			// An agreement made just now has its link only now: it goes into the notes, where the customer finds it.
			$made = $signed && '' === $url ? ZEST_Terms_Note::link_for( $id ) : '';
			if ( '' !== $made ) {
				$new = ZEST_Terms_Note::put( (string) ( $doc['notes'] ?? '' ), ZEST_Terms_Note::render( $plan, ZEST_Terms_Note::link_line( $made ) ) );
				$w   = self::write_notes( $row, $doc, $from, $new, null );
				if ( ! empty( $w['ok'] ) ) {
					$doc['notes'] = $new;
				} else {
					$said = __( 'The agreement\'s link could not be put on the estimate just now. Approve it again before you send it.', 'zorderz' );
				}
			}
		}
		// bound to the copy as it is now, the billing system's own words read back after any write above
		if ( 'billing' === $from && class_exists( 'ZEST_Billing_Doc' ) ) {
			$now = ZEST_Billing_Doc::read( 'estimate', (string) $row['billing_doc_id'] );
			$doc = is_array( $now ) ? $now : $doc;
		} elseif ( 'local' === $from ) {
			$doc = ZEST_Deposit_Check::doc_for( ZEST_Access::row( $id ) ?: $row, false )[0];
		}
		$fp = self::approval_fp( $doc );
		self::update_row( $row, array( 'approved_at' => current_time( 'mysql', true ), 'approved_by' => $uid, 'approved_fp' => $fp ) );
		if ( function_exists( 'zest_usage' ) ) {
			zest_usage( 'estimate_approved', $id );
		}
		$msg = __( 'Approved.', 'zorderz' );
		if ( $signed ) {
			$msg .= ' ' . __( 'The agreement is signed for the business and ready for the customer.', 'zorderz' );
		}
		if ( '' !== $said ) {
			$msg .= ' ' . $said;
		}
		return array( 'ok' => true, 'code' => 'ok', 'message' => $msg, 'signed' => $signed, 'same' => '' !== $seen && hash_equals( $fp, $seen ) );   // same: what stands on the screen is that very copy, and need not be read again
	}

	/** May this person send an estimate that comes to nothing? The admin tier, and whoever may save one without prices (ZEST_Making::sellers_may_zero() among them). */
	private static function may_send_unpriced( int $uid ): bool {
		$may = ZEST_Access::is_admin_tier( $uid ) || user_can( $uid, 'zest_create_zero_estimates' ) || ZEST_Making::sellers_may_zero();
		return $may && (bool) apply_filters( 'zdz_allow_zero_total', $may, array( 'path' => 'send' ) );
	}

	/** Why this estimate may not be sent now, or null. */
	public static function send_refusal( array $row, array $doc, int $uid ): ?array {
		if ( 'void' === (string) ( $row['status'] ?? '' ) ) {
			return array( 'code' => 'void', 'message' => __( 'This estimate was taken off the lists. Put it back first.', 'zorderz' ) );
		}
		if ( 0 !== (int) ( $doc['vis_state'] ?? 0 ) ) {
			return array( 'code' => 'archived', 'message' => __( 'This estimate is archived or deleted in the billing system, so it was not sent.', 'zorderz' ) );
		}
		if ( ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $doc ) ) <= 0 && ! self::may_send_unpriced( $uid ) ) {
			return array( 'code' => 'no_price', 'message' => __( 'This estimate has no price yet. Price it before sending it.', 'zorderz' ) );
		}
		$no = self::approval_refusal( $row, $doc );
		if ( $no ) {
			return $no;
		}
		$no = ZEST_Deposit_Check::refusal( $row, $doc, 'sent', $uid );
		if ( $no ) {
			return $no;
		}
		$id   = (int) $row['id'];
		$plan = ZEST_Payment_Plan::build( $doc );
		$want = ZEST_Terms_Note::wanted( $doc + array( 'customer_name' => (string) ( $row['customer_name'] ?? '' ) ) );
		if ( $want && $plan['in_scope'] && null === ZEST_Terms_Note::valid_block( $doc, $id ) ) {
			return array( 'code' => 'schedule', 'message' => __( 'The payment schedule in the notes is missing or out of date. Approve the estimate again, then send it.', 'zorderz' ) );
		}
		if ( $want && ! $plan['in_scope'] && ZEST_Terms_Note::has_block( (string) ( $doc['notes'] ?? '' ) ) ) {
			return array( 'code' => 'schedule', 'message' => __( 'The notes hold a payment schedule this estimate no longer has. Approve it again, then send it.', 'zorderz' ) );
		}
		if ( $want && $plan['in_scope'] && ZEST_Terms_Note::seam() ) {
			$st  = ZEST_Terms_Note::status_for( $id );
			$key = ZEST_Terms_Note::signed_key( $doc, $plan, (string) ( $row['billing_doc_num'] ?? '' ), (string) ( $doc['create_date'] ?? substr( (string) ( $row['created_at'] ?? '' ), 0, 10 ) ) );
			$ok  = 'signed' === ZEST_Terms_Note::settled( $id, $key ) || ( null !== $st && in_array( $st['state'], array( 'signed', 'window_closed', 'change_pending' ), true ) );
			if ( null !== $st && 'none' !== $st['state'] && ! $ok ) {
				return array( 'code' => 'unsigned', 'message' => __( 'The business has not signed the agreement for this copy of the estimate. Someone who sees prices approves it first, then send it.', 'zorderz' ) );
			}
		}
		return null;
	}

	public static function send( array $row, int $uid ): array {
		if ( ZEST_Access::is_pv_test( $row ) ) {
			return array( 'ok' => false, 'code' => 'pv_test', 'message' => ZEST_PV_Test::words( 'fixed' ) );   // it goes to its administrator alone (ZEST_PV_Test::send())
		}
		global $wpdb;
		$id   = (int) $row['id'];
		$lock = 'zest_send_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $id );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( null !== $held && '0' === (string) $held ) {
			return array( 'ok' => false, 'code' => 'sending', 'message' => __( 'This estimate is being sent right now. Wait a moment, then look at it before trying again.', 'zorderz' ) );
		}
		try {
			if ( get_transient( 'zest_sent_now_' . $id ) ) {
				return array( 'ok' => false, 'code' => 'just_sent', 'message' => __( 'It was sent a moment ago. Wait a minute before sending it again.', 'zorderz' ) );
			}
			$r = self::send_now( $row, $uid );
			if ( ! empty( $r['ok'] ) ) {
				set_transient( 'zest_sent_now_' . $id, 1, self::RESEND_S );
			}
			return $r;
		} finally {
			if ( '1' === (string) $held ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	private static function send_now( array $row, int $uid ): array {
		$own = ZEST_Own_Lines::before_it_goes( $row, $uid );   // approved before there was a paper for it: what goes out is what was approved
		if ( $own['look'] ) {
			return array( 'ok' => false, 'code' => 'moved', 'message' => $own['said'] );
		}
		$row                = $own['row'];
		list( $doc, $from ) = ZEST_Deposit_Check::doc_for( $row );
		if ( 'billing' !== $from && '' !== (string) ( $row['billing_doc_id'] ?? '' ) ) {
			return array( 'ok' => false, 'code' => 'unread', 'message' => __( 'The billing system could not be read just now, so nothing was sent. Try again in a minute.', 'zorderz' ) );
		}
		$no = self::send_refusal( $row, $doc, $uid );
		if ( $no ) {
			return array( 'ok' => false ) + $no;
		}
		$own  = 'billing' !== $from && ZEST_Own_Mail::offered( $row );   // no billing system and no Document desk: this site emails it itself
		$away = 'billing' !== $from && ! $own && class_exists( 'ZEST_Away' ) && ZEST_Away::can_email( $row, $uid );   // the Document desk emails it
		if ( 'billing' !== $from && ! $own && ! $away ) {
			return array( 'ok' => false, 'code' => 'no_billing', 'message' => __( 'This estimate is not in a billing system that can email it. Print it or send it from there.', 'zorderz' ) );
		}
		$r = $own ? ZEST_Own_Mail::send( $row, $uid ) : ( $away ? ZEST_Away::email( $row, $uid ) : ZEST_Billing_Doc::email( (string) $row['billing_doc_id'], (string) ( $row['customer_email'] ?? '' ) ) );
		if ( empty( $r['ok'] ) ) {
			return array( 'ok' => false, 'code' => 'send', 'message' => (string) $r['error'] );
		}
		$before = self::went( $row, (int) ( $r['status'] ?? 0 ) );
		/* translators: %s: an email address */
		return array( 'ok' => true, 'code' => 'ok', 'message' => $before ? sprintf( __( 'Sent again to %s.', 'zorderz' ), (string) $row['customer_email'] ) : sprintf( __( 'Sent to %s.', 'zorderz' ), (string) $row['customer_email'] ) );
	}

	/** It went to the customer: noted on the estimate. $status: what the billing system gave the new email, or 0. Was it sent before? */
	public static function went( array $row, int $status = 0 ): bool {
		$before = '' !== (string) ( $row['sent_at'] ?? '' ) || 'sent' === (string) ( $row['status'] ?? '' );
		$done   = ! empty( $row['accepted_at'] ) || in_array( (string) ( $row['status'] ?? '' ), array( 'accepted', 'converted' ), true );
		$data   = array( 'sent_at' => current_time( 'mysql', true ) ) + ( $done ? array() : array( 'status' => 'sent' ) );   // an accepted one sent once more stays accepted
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			// The follow-up line starts again from this send, on the status the billing system gave the new email.
			$data += ZEST_Follow_Clock::on() && $status > 0 ? ZEST_Follow_Clock::status_fields( $status, (int) ( $row['billing_status'] ?? 0 ) ) : array();
		}
		self::update_row( $row, $data );
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::forget_due();
		}
		if ( function_exists( 'zest_usage' ) ) {
			zest_usage( $before ? 'estimate_resent' : 'estimate_sent', (int) $row['id'] );
		}
		return $before;
	}

	public static function ajax_approve(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$in = array(
			'fp'              => isset( $_POST['fp'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['fp'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- hex only; nonce verified in ZEST_Access::load_owned() above
			'language_ok'     => isset( $_POST['language_ok'] ) ? sanitize_key( wp_unslash( $_POST['language_ok'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
			'disaster_repair' => isset( $_POST['disaster_repair'] ) ? sanitize_key( wp_unslash( $_POST['disaster_repair'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		);
		foreach ( isset( $_POST['answers'] ) && is_array( $_POST['answers'] ) ? wp_unslash( $_POST['answers'] ) : array() as $k => $v ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- each key and value checked here; nonce verified in ZEST_Access::load_owned() above
			if ( preg_match( '/^[a-z][a-z0-9_]{0,30}$/', (string) $k ) && 'fp' !== $k && in_array( $v, array( 'yes', 'no' ), true ) && '' === (string) ( $in[ $k ] ?? '' ) ) {
				$in[ $k ] = $v;
			}
		}
		$r = self::approve( $row, $uid, $in );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( $r );
		}
		wp_send_json_success( $r );
	}

	public static function ajax_send(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$to = isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? ZEST_FreshBooks::clean_email( sanitize_text_field( wp_unslash( $_POST['to'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( '' !== $to && 0 !== strcasecmp( $to, ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' ) ) ) {
			wp_send_json_error( array( 'code' => 'other_address', 'message' => __( 'Somebody changed the email address of this estimate since you opened it, so it was not sent. Look at the address, then send it.', 'zorderz' ) ) );
		}
		$r = self::send( $row, $uid );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( $r );
		}
		wp_send_json_success( $r );
	}
}
