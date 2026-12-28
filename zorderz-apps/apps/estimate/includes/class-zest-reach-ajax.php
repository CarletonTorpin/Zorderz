<?php
/**
 * ZEST_Reach_Ajax - the requests behind Send an email, Send a text and Call them, and the one press that records a try.
 *
 *   zest_reach_open    {id, kind: email | text | call, again}
 *          call        the number to dial and the questions for afterwards. No Ai.
 *          email, text a draft written for THIS estimate (ZEST_Reach_Words), the address or number it goes to, and whether
 *                      Send from the person's own mailbox is ready. An email of theirs that may have gone is settled first.
 *   zest_reach_send    {draft_id, subject, body, resend}
 *                      the person's own Send, after the screen's five seconds to undo. Their own email draft, under a day
 *                      old, claimed by one update. Through the Email app's zib_app_send (only inside this very request),
 *                      ALWAYS to the customer's address as this site holds it now, never one from the request. An answer
 *                      that it may have gone is never tried again. Sent: the try is recorded ("Emailed").
 *   zest_reach_settle  {draft_id, went: 1 | 0}
 *                      the person says whether an email that may have gone went.
 *   zest_fu_tap        {id, kind: voicemail | call | text | email, expect, draft_id}
 *                      a try, recorded by one press: "Tried, no answer" with its channel and no note. draft_id names the
 *                      email that went from the phone's own mail app.
 *
 * A text and a call go from the person's own phone, so the app cannot know they happened: the screen asks how it went
 * and records the answer with zest_fu_tap, or with zest_fu_answer for "Talked with them".
 *
 * WHO: whoever may answer the follow-up (ZEST_Followup_Ajax::may_answer()); never the shared device; never an account in
 * Privacy View. Another app's page that draws the three buttons posts here too, with the nonces ZEST_Follow_Lines gave
 * it for these requests alone. Every check is made again on every request.
 *
 * Nothing here writes to the billing system, and no log line names a customer or holds a word of a message.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Reach_Ajax {

	/** The nonces for another app's page: one for the recorded try, one for the rest. */
	const TAP_NONCE   = 'zest_fu_tap';
	const REACH_NONCE = 'zest_reach';
	/** The name the Email app knows this app's Send by (ZIB_Compose::APP_PRESS). */
	const SEND_AS     = 'estimates';

	public static function init(): void {
		add_action( 'wp_ajax_zest_fu_tap', array( __CLASS__, 'ajax_tap' ) );
		add_action( 'wp_ajax_zest_reach_open', array( __CLASS__, 'ajax_open' ) );
		add_action( 'wp_ajax_zest_reach_send', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_zest_reach_settle', array( __CLASS__, 'ajax_settle' ) );
	}

	/** A refusal: { ok: false, message, status?, ...what the screen needs to go on }. */
	private static function no( string $message, array $more = array() ): array {
		return array( 'ok' => false, 'message' => $message ) + $more;
	}

	/** One posted value as text, slashes off; '' when it is not one. */
	private static function posted( string $key ): string {
		$v = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every caller verified its nonce in ZEST_Followup_Ajax::gate() first; each value is checked or cleaned where it is used
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** Send an answer: a refusal keeps every field the screen needs (what may have gone, the draft to settle). */
	private static function reply( array $r ): void {
		$ok     = ! empty( $r['ok'] );
		$status = (int) ( $r['status'] ?? 0 );
		unset( $r['ok'], $r['status'] );
		if ( $ok ) {
			wp_send_json_success( $r );
		}
		if ( $status > 0 ) {
			wp_send_json_error( $r, $status );
		}
		wp_send_json_error( $r );
	}

	private static function gate(): int {
		$uid = ZEST_Followup_Ajax::gate( true, self::REACH_NONCE );
		ZEST_Reach::ensure_table();
		return $uid;
	}

	/* ================================================================ the estimate */

	/**
	 * The estimate a request names, when this person may write to its customer now: { row } or { no }. An estimate whose
	 * customer said no is not written to again from here; reopening it is the way back.
	 */
	private static function estimate( int $id, int $uid, bool $settling = false ): array {
		$row = ZEST_Access::row( $id );
		if ( ! $row || ( method_exists( 'ZEST_Privacy_View', 'sees_row' ) && ! ZEST_Privacy_View::sees_row( $row, $uid ) ) ) {
			return array( 'no' => self::no( __( 'This app has no record of that estimate, so it can\'t be followed up from here.', 'zorderz' ) ) );
		}
		$latest = ZEST_Followup::latest( $id );
		if ( ! ZEST_Followup_Ajax::may_answer( $uid, $row, ZEST_Followup::is_waiting( $latest ) ? $latest : null ) ) {
			return array( 'no' => self::no( __( 'You can only follow up your own estimates.', 'zorderz' ), array( 'status' => 403 ) ) );
		}
		if ( $settling ) {
			return array( 'row' => $row );
		}
		$why = ZEST_Follow_Clock::on() ? ZEST_Followup_Ajax::not_open( $row ) : __( 'Writing to customers from the estimate list is switched off on this site.', 'zorderz' );
		if ( '' === $why && $latest && 'done' === $latest['state'] && ! empty( $latest['declined'] ) ) {
			$why = __( 'This estimate is among the declined ones. Reopen it first.', 'zorderz' );
		}
		return '' === $why ? array( 'row' => $row ) : array( 'no' => self::no( $why ) );
	}

	/* ================================================================ the sender */

	/** The sender's phone for an email's sign-off: theirs, else the business's. */
	private static function sender_phone( int $uid ): string {
		return class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_user_phone' ) ? trim( (string) ZDZ_Core_Settings::get_user_phone( $uid ) ) : '';
	}

	/** The sender's first name: the voice's, else their profile's, else the first word of the name they show. */
	private static function sender_first( int $uid, string $from_voice ): string {
		foreach ( array( $from_voice, (string) get_user_meta( $uid, 'first_name', true ) ) as $n ) {
			if ( '' !== trim( $n ) ) {
				return trim( $n );
			}
		}
		$u = get_userdata( $uid );
		return (string) ( preg_split( '/\s+/u', trim( (string) ( $u ? $u->display_name : '' ) ) )[0] ?? '' );
	}

	/** May this person Send from the screen now, and if not why: { ready, why, label }. */
	public static function send_state( int $uid ): array {
		$plan  = has_filter( 'zib_app_send' ) ? apply_filters( 'zib_compose_plan', null, $uid, array() ) : null;
		$ready = is_array( $plan ) && ! empty( $plan['ok'] );
		return array( 'ready' => $ready, 'why' => $ready ? '' : self::send_words( is_array( $plan ) ? (string) ( $plan['reason'] ?? '' ) : 'not-here' ), 'label' => __( 'Send', 'zorderz' ) );
	}

	/** A reason the Email app gives for not sending, in words (its own where it has them). */
	public static function send_words( string $reason ): string {
		if ( is_callable( array( 'ZIB_Compose', 'app_send_words' ) ) ) {
			return ZIB_Compose::app_send_words( $reason );
		}
		if ( 'not-here' === $reason ) {
			return __( 'Sending from here is not available on this site. Use Open in Mail.', 'zorderz' );
		}
		if ( 'not-connected' === $reason ) {
			return __( 'Connect your email in the Email app to send from here. Open in Mail works now.', 'zorderz' );
		}
		return __( 'The email could not be sent. Try again, or use Open in Mail.', 'zorderz' );
	}

	/* ================================================================ zest_reach_open */

	public static function ajax_open(): void {
		$uid   = self::gate();
		$again = trim( self::posted( 'again' ) );
		self::reply( self::open( ZEST_Followup_Ajax::request_id(), $uid, sanitize_key( self::posted( 'kind' ) ), '1' === $again ) );
	}

	public static function open( int $id, int $uid, string $kind, bool $again ): array {
		if ( ! in_array( $kind, ZEST_Reach::KINDS, true ) ) {
			return self::no( __( 'Email, text or call?', 'zorderz' ) );
		}
		$e = self::estimate( $id, $uid );
		if ( isset( $e['no'] ) ) {
			return $e['no'];
		}
		$row     = $e['row'];
		$contact = ZEST_Reach::contact( $row );
		$base    = array( 'ok' => true, 'kind' => $kind, 'id' => $id, 'number' => ltrim( (string) $row['billing_doc_num'], '#' ), 'how' => ZEST_Reach::how()[ $kind ] );
		$no_to   = 'email' === $kind
			? __( 'There is no email address for this customer on the estimate or in the billing system.', 'zorderz' )
			: __( 'There is no phone number for this customer on the estimate or in the billing system.', 'zorderz' );
		if ( 'call' === $kind ) {
			return '' === $contact['call'] ? self::no( $no_to )
				: $base + array( 'to' => $contact['call'], 'to_label' => ZEST_Reach::phone_label( $contact['call'] ), 'first_name' => $contact['first'] );
		}
		$mine = 'email' === $kind ? ZEST_Reach::own_open( $id, $uid ) : null;
		if ( $mine && $mine['going'] ) {
			return self::no( __( 'An email you sent on this estimate is still going out. Wait a few minutes, then look in your Sent folder.', 'zorderz' ) );
		}
		if ( $mine ) {
			return $base + array( 'settle' => true, 'draft_id' => (int) $mine['row']['id'], 'subject' => (string) $mine['row']['subject'],
				'message' => __( 'An email you sent on this estimate may have gone. Check your Sent folder, then say whether it went.', 'zorderz' ) );
		}
		$to = $contact[ $kind ];
		if ( '' === $to ) {
			return self::no( $no_to );
		}
		if ( ! ZEST_Reach_Words::has_ai() ) {
			return self::no( __( 'Drafting needs the site\'s Ai, which is not set up here.', 'zorderz' ) );
		}
		ZEST_Reach_Words::start_deadline();
		/* translators: %d: how many drafts a person may have written in a day */
		$full = self::no( sprintf( __( 'You have written today\'s %d drafts. More tomorrow.', 'zorderz' ), ZEST_Reach::DRAFTS_PER_DAY ) );
		if ( ZEST_Reach::drafts_today( $uid ) >= ZEST_Reach::DRAFTS_PER_DAY ) {
			return $full;
		}
		$clock = ZEST_Follow_Clock::for_rows( array( $row ) )[ $id ] ?? array();
		// Reserved first and counted with it in: of two at once only the later one loses the day's last draft, and a draft
		// that fails stays counted.
		$lost = self::no( __( 'The draft could not be kept. Try again.', 'zorderz' ) );
		$rid  = ZEST_Reach::reserve( $id, $uid, $kind, (string) ( $clock['stage'] ?? '' ), $contact['first'] );
		if ( $rid <= 0 ) {
			return $lost;
		}
		if ( ZEST_Reach::drafts_today( $uid, $rid ) > ZEST_Reach::DRAFTS_PER_DAY ) {
			return $full;
		}
		$voice  = ZEST_Reach_Words::voice();
		$facts  = ZEST_Reach::facts( $row, $contact, $clock, self::sender_first( $uid, (string) $voice['first_name'] ), 'email' === $kind ? self::sender_phone( $uid ) : '' );
		$others = ZEST_Reach::others( $kind, $id, $again );
		$own    = array_filter( $others, static function ( $o ) use ( $id ) {
			return (int) $o['estimate_id'] === $id;
		} );
		$close  = static function ( array $r ) use ( $contact, $others, $facts ): array {
			return ZEST_Reach_Words::closest( array( 'subject' => $r['subject'], 'body' => $r['body'], 'first_name' => $contact['first'] ), $others, $facts['sender_first'] );
		};
		$res = ZEST_Reach_Words::write( $kind, $voice, $facts, ZEST_Reach_Words::avoid_list( $own ) );
		if ( isset( $res['error'] ) ) {
			return self::no( $res['error'] );
		}
		// Never alike: too close to another message, and time left: written once more, told what to stay away from.
		$near    = $close( $res );
		$retried = $near && ZEST_Reach_Words::seconds_left() >= ZEST_Reach_Words::UNIQUE_RETRY_MIN_S;
		if ( $retried ) {
			$r2 = ZEST_Reach_Words::write( $kind, $voice, $facts, ZEST_Reach_Words::avoid_list( array_merge( $near, $others ) ) );
			if ( ! isset( $r2['error'] ) ) {
				$res  = $r2;
				$near = $close( $res );
			}
		}
		if ( ! ZEST_Reach::fill( $rid, $res['subject'], $res['body'], (string) $res['model'], (bool) $near ) ) {
			return $lost;
		}
		$name = trim( (string) ( $row['customer_name'] ?? '' ) );
		$at   = 'email' === $kind ? '<' . $to . '>' : ZEST_Reach::phone_label( $to );
		return $base + array(
			'draft_id'    => $rid,
			'subject'     => $res['subject'],
			'body'        => $res['body'],
			'to'          => $to,
			'to_label'    => '' === $name ? $at : $name . ( 'email' === $kind ? ' ' : ' · ' ) . $at,
			'first_name'  => $contact['first'],
			'stage'       => $facts['stage'],
			'send'        => 'email' === $kind ? self::send_state( $uid ) : null,
			'unique'      => array( 'compared' => count( $others ), 'retried' => $retried, 'close' => (bool) $near ),
			// Said before Send is pressed, too; Send asks again.
			'heads_up'    => 'email' === $kind && ( ZEST_Reach::recent_sent( $id, $to, $rid ) || ZEST_Reach::mailed_recently( $id ) ) ? self::recent_words() : '',
			'voice_state' => $voice['voice_state'],
			'rules_used'  => count( $voice['rules'] ),
			'text_max'    => ZEST_Reach::TEXT_MAX,
		);
	}

	private static function recent_words(): string {
		return __( 'This customer was emailed about this estimate less than a day ago.', 'zorderz' );
	}

	/* ================================================================ zest_reach_send */

	public static function ajax_send(): void {
		$uid = self::gate();
		self::reply( self::send( (int) preg_replace( '/\D/', '', self::posted( 'draft_id' ) ), $uid, self::posted( 'subject' ), self::posted( 'body' ), '1' === self::posted( 'resend' ) ) );
	}

	/** The person's own Send. $subject and $body: the words as they read them; $again: "Send another anyway". */
	public static function send( int $id, int $uid, string $subject, string $body, bool $again ): array {
		$gone   = __( 'It may have gone. Check your Sent folder before sending again.', 'zorderz' );
		$going  = __( 'That email is already going out. Wait a moment, then look in your Sent folder.', 'zorderz' );
		$late   = self::no( __( 'That draft can no longer be sent. Press Send an email to write a new one.', 'zorderz' ) );
		$d      = ZEST_Reach::get( $id );
		if ( ! $d || (int) $d['user_id'] !== $uid || 'email' !== $d['kind'] ) {
			return $late;   // not this person's email draft: one sentence, whatever it is
		}
		if ( 'sent' === $d['state'] ) {
			return self::no( __( 'That email was already sent.', 'zorderz' ), array( 'done' => true ) );
		}
		if ( in_array( $d['state'], array( 'sending', 'unsure' ), true ) ) {
			$stale = ZEST_Reach::stale( $d );
			return self::no( $stale ? $gone : $going, array( 'unsure' => true, 'settle' => $stale, 'draft_id' => $id ) );
		}
		if ( 'draft' !== $d['state'] || ZEST_Reach::now() - (int) strtotime( (string) $d['created_at'] . ' UTC' ) > ZEST_Reach::DRAFT_LIFE_S ) {
			return $late;
		}
		$est = (int) $d['estimate_id'];
		$e   = self::estimate( $est, $uid );
		if ( isset( $e['no'] ) ) {
			return $e['no'];
		}
		// The words go as the person read them: only control characters (and, in the subject, line breaks) come out.
		$subject = trim( (string) preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', $subject ) );
		$body    = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace( array( "\r\n", "\r" ), "\n", $body ) ) );
		if ( '' === $subject || '' === $body ) {
			return self::no( __( 'Write a subject and a message first.', 'zorderz' ) );
		}
		if ( mb_strlen( $subject ) > ZEST_Reach::SUBJECT_MAX || mb_strlen( $body ) > ZEST_Reach::BODY_MAX ) {
			return self::no( __( 'The subject is at most 200 characters and the message at most 10,000.', 'zorderz' ) );
		}
		if ( preg_match( ZEST_Reach::PLACEHOLDER, $subject . "\n" . $body ) ) {
			return self::no( __( 'Fill in or take out the [bracketed] part before sending.', 'zorderz' ) );
		}
		if ( ZEST_Reach::left_code( $subject . "\n" . $body ) ) {
			return self::no( __( 'The draft still holds a hidden code. Try another.', 'zorderz' ) );
		}
		$flat   = static function ( $x ): string {
			return trim( (string) preg_replace( '/\s+/u', ' ', (string) $x ) );
		};
		$edited = $flat( $subject ) !== $flat( $d['subject'] ) || $flat( $body ) !== $flat( $d['body'] );   // in words, not in spaces
		if ( ! empty( $d['close_to'] ) && ! $edited ) {
			return self::no( __( 'This draft reads too close to another email. Change a line, or press Try another.', 'zorderz' ) );
		}
		$to = ZEST_Reach::contact( $e['row'] )['email'];   // never anything from the request
		if ( '' === $to ) {
			return self::no( __( 'There is no email address for this customer on the estimate or in the billing system.', 'zorderz' ) );
		}
		if ( ! ZEST_Reach::claim( $id, $to ) ) {
			return self::no( $going, array( 'unsure' => true ) );   // a second press loses; nothing went from this one
		}
		// Checked AFTER the claim, so two drafts of one estimate pressed at once never both go.
		$other = ZEST_Reach::other_going( $est, $id );
		if ( null !== $other ) {
			ZEST_Reach::release( $id );
			$mine = (int) $other['user_id'] === $uid && ZEST_Reach::stale( $other );   // theirs to settle, here and now
			return self::no( __( 'Another email for this estimate is going out, or may have gone. Look in your Sent folder before sending another.', 'zorderz' ), $mine
				? array( 'settle' => true, 'unsure' => true, 'draft_id' => (int) $other['id'], 'subject' => (string) $other['subject'] ) : array() );
		}
		if ( ! $again && ( ZEST_Reach::mailed_recently( $est ) || ZEST_Reach::recent_sent( $est, $to, $id ) ) ) {
			ZEST_Reach::release( $id );
			return self::no( self::recent_words() . ' ' . __( 'Send another anyway?', 'zorderz' ), array( 'recent' => true ) );
		}
		$res = apply_filters( 'zib_app_send', null, $uid, array( 'app' => self::SEND_AS, 'to' => $to, 'subject' => $subject, 'body' => $body ) );
		if ( null === $res ) {   // no Email app, or its feature is off
			ZEST_Reach::release( $id );
			return self::no( self::send_words( 'not-here' ) );
		}
		$reason = is_array( $res ) ? ( ! empty( $res['ok'] ) ? 'ok' : (string) ( $res['reason'] ?? 'error' ) ) : 'unsure';
		if ( 'unsure' === $reason ) {
			ZEST_Reach::settle( $id, 'unsure', $subject, $body, $edited );
			return self::no( $gone, array( 'unsure' => true, 'draft_id' => $id ) );
		}
		if ( 'ok' !== $reason ) {
			ZEST_Reach::release( $id );
			return self::no( self::send_words( $reason ) );
		}
		ZEST_Reach::settle( $id, 'sent', $subject, $body, $edited );
		return array( 'ok' => true, 'sent' => true, 'draft_id' => $id ) + self::log_email( $e['row'], $uid );
	}

	/* ================================================================ zest_reach_settle */

	public static function ajax_settle(): void {
		$uid = self::gate();
		self::reply( self::settle( (int) preg_replace( '/\D/', '', self::posted( 'draft_id' ) ), $uid, self::posted( 'went' ) ) );
	}

	/** $went: '1' it went (marked sent, and recorded as a send is), '0' it did not (never sent from that draft). */
	public static function settle( int $id, int $uid, string $went ): array {
		$d = ZEST_Reach::get( $id );
		if ( ! $d || (int) $d['user_id'] !== $uid || 'email' !== $d['kind'] || ! in_array( $went, array( '0', '1' ), true ) ) {
			return self::no( __( 'There is no email of yours to settle there.', 'zorderz' ) );
		}
		if ( ! ZEST_Reach::stale( $d ) ) {
			if ( 'sent' === $d['state'] ) {
				return self::no( __( 'That email was already recorded as sent.', 'zorderz' ) );
			}
			return self::no( 'sending' === $d['state']
				? __( 'It is still going out. Wait a few minutes, then say again.', 'zorderz' )
				: __( 'That email has not been sent, so there is nothing to settle.', 'zorderz' ) );
		}
		$e = self::estimate( (int) $d['estimate_id'], $uid, true );
		if ( isset( $e['no'] ) ) {
			return $e['no'];
		}
		if ( ! ZEST_Reach::resolve( $id, '1' === $went ) ) {
			return self::no( __( 'That email was settled already. Look again.', 'zorderz' ) );
		}
		return '1' === $went ? array( 'ok' => true, 'went' => true ) + self::log_email( $e['row'], $uid ) : array( 'ok' => true, 'went' => false );
	}

	/**
	 * After an email went: the try, recorded as one press records it, but never refused for a screen drawn earlier (the
	 * email went already). { logged, log_why, follow }: a record that cannot be written is said, never a reason to say the
	 * email failed.
	 */
	private static function log_email( array $row, int $uid ): array {
		$est = (int) $row['id'];
		$r   = array( 'ok' => false, 'message' => '' );
		try {
			for ( $i = 0; $i < 3; $i++ ) {
				$r = ZEST_Followup_Ajax::record( $row, $uid, array( 'answer' => 'tried', 'outcome' => '', 'channel' => 'email', 'note' => '', 'expect' => ZEST_Followup::token( ZEST_Followup::latest( $est ) ) ) );
				if ( ! empty( $r['ok'] ) || 'changed' !== ( $r['code'] ?? '' ) ) {
					break;   // someone else recorded something in between: read it again
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: an email that went was not recorded on estimate id ' . $est . ' (' . get_class( $e ) . ').' );
		}
		return array(
			'logged'  => ! empty( $r['ok'] ),
			'log_why' => ! empty( $r['ok'] ) ? '' : trim( __( 'It went, but it was not recorded on the estimate. Use Record a follow-up.', 'zorderz' ) . ' ' . (string) ( $r['message'] ?? '' ) ),
			'follow'  => $r['follow'] ?? null,
		);
	}

	/* ================================================================ zest_fu_tap */

	public static function ajax_tap(): void {
		$uid = ZEST_Followup_Ajax::gate( true, self::TAP_NONCE );
		self::reply( self::tap( ZEST_Followup_Ajax::request_id(), $uid, sanitize_key( self::posted( 'kind' ) ), self::posted( 'expect' ), (int) preg_replace( '/\D/', '', self::posted( 'draft_id' ) ) ) );
	}

	/** One press: a try by that channel, on the follow-up the screen showed. $draft: the email that went from Open in Mail. */
	public static function tap( int $id, int $uid, string $kind, string $expect, int $draft = 0 ): array {
		if ( ! in_array( $kind, ZEST_Follow_Clock::LOG_KINDS, true ) ) {
			return self::no( __( 'Say what you did: left a message, tried to call, texted or emailed.', 'zorderz' ) );
		}
		$e = self::estimate( $id, $uid, true );
		if ( isset( $e['no'] ) ) {
			return $e['no'];
		}
		$r = ZEST_Followup_Ajax::record( $e['row'], $uid, array( 'answer' => 'tried', 'outcome' => '', 'channel' => $kind, 'note' => '', 'expect' => $expect ) );
		if ( ! empty( $r['ok'] ) && 'email' === $kind && $draft > 0 ) {
			ZEST_Followup::quiet( static function () use ( $draft, $uid, $id, $e ) {
				return ZEST_Reach::mark_mailed( $draft, $uid, $id, ZEST_Reach::contact( $e['row'] )['email'] );
			}, false );
		}
		return $r;
	}
}
