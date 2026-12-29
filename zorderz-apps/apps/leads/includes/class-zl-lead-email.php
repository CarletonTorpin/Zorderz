<?php
/**
 * Zorderz Leads: an e-mail to a lead, written for that one customer and sent from the person's own mailbox.
 *
 * Three requests, each on one lead the person may work (ZL_Dashboard::lead_to_work()):
 *
 *   zl_draft_email      a draft for this customer (ZL_Email_Words), never too like the group's others. Its row is reserved
 *                       before the Ai is asked, so a draft that failed counts in the day too.
 *   zl_send_lead_email  the person's own press, after the card's five seconds to undo. One e-mail, to the address the lead's
 *                       row holds (never one from the request), through Inbox's one door for other apps (zib_app_send).
 *   zl_log_email        "Sent it" after Open in Mail; or, for an e-mail that may have gone, whether it did.
 *
 * A row of zl_lead_emails goes 'draft' -> 'sending' by ONE update (a second press loses) -> 'sent'; or back to 'draft' when
 * nothing went; or 'unsure' when it may have gone. An 'unsure' one is NEVER sent again by itself: its sender, the lead's
 * owner or a lead admin says whether it went. 'logged' went from a mail app. 'failed' can no longer be sent.
 *
 * WHO IS NEVER SENT TO, checked again at the press, after the row is claimed:
 *   - someone who asked not to be e-mailed (ZL_No_Email);
 *   - a customer (one ADDRESS, whichever lead and whichever search) with another e-mail going out, or one that may have gone;
 *   - a customer e-mailed within a day, unless the person was told of exactly that e-mail and said to send another.
 *
 * A Privacy View account writes drafts for its own test leads and sends a TEST to its administrator, never to a customer; and
 * nobody else e-mails its test leads. A deleted search empties its e-mails' words and keeps their address and time, so the
 * rules above still hold.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Email {

	/** Drafts one person may have written in a day (the `zl_email_drafts_per_day` filter); a Privacy View account's drafts, and its TEST e-mails. */
	const DRAFTS_PER_DAY    = 50;
	const PV_DRAFTS_PER_DAY = 10;
	const PV_SENDS_PER_DAY  = 10;

	const SUBJECT_MAX = 200;
	const BODY_MAX    = 10000;
	const ADDR_MAX    = 190;

	/** How many of the group's other e-mails a draft is compared with. */
	const COMPARE_MAX = 30;

	/** A second e-mail to one customer within this long goes only on the person's say. */
	const RESEND_WINDOW_S = DAY_IN_SECONDS;
	/** A 'sending' row older than this may have gone: the request that held it died. */
	const SENDING_STALE_S = 300;
	/** A plain e-mail marked again within this long is the same one. */
	const TEMPLATE_TWIN_S = 600;

	/** A gap the writer left ("[name]"), and a code of the Ai router's that nobody opened. Neither is ever sent. */
	const PLACEHOLDER   = '/\[[^\]\n]{1,40}\]/u';
	const LEFTOVER_CODE = '/[⟦⟧]/u';

	/** What stands for the model on a row the Ai has not filled yet, and on one for an e-mail no Ai wrote. */
	const RESERVED = 'reserved';
	const TEMPLATE = 'template';

	/** @var callable|null ( to, subject, body ) => bool, in place of wp_mail() (tests) */
	public static $mailer = null;

	public static function init(): void {
		add_action( 'wp_ajax_zl_draft_email', array( __CLASS__, 'ajax_draft_email' ) );
		add_action( 'wp_ajax_zl_send_lead_email', array( __CLASS__, 'ajax_send_lead_email' ) );
		add_action( 'wp_ajax_zl_log_email', array( __CLASS__, 'ajax_log_email' ) );
		add_action( 'zl_batch_deleted', array( __CLASS__, 'on_batch_deleted' ) );
	}

	/* ─────────────────────────────── small helpers ─────────────────────────────── */

	private static function now(): int {
		return null !== ZL_Lead_Groups::$now ? (int) ZL_Lead_Groups::$now : time();
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', self::now() - $ago );
	}

	/** The start of the business's day, UTC: the day's limits count from here. */
	private static function day_start(): string {
		$day = ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( ZL_Lead_Groups::tz() )->setTime( 0, 0 );
		return $day->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Run one prepared statement; how many rows it changed (0 when it failed). */
	private static function change( string $prepared ): int {
		global $wpdb;
		return (int) $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller in this class hands over $wpdb->prepare()'s own result
	}

	/** A lead's address as it is compared and kept: lower case. */
	public static function addr( array $lead ): string {
		return strtolower( trim( (string) ( $lead['email'] ?? '' ) ) );
	}

	/** One plain address that a mailbox can send to. */
	public static function valid_email( string $e ): bool {
		$e = trim( $e );
		return '' !== $e && strlen( $e ) <= self::ADDR_MAX && false === strpbrk( $e, " ,;<>\r\n" ) && (bool) filter_var( $e, FILTER_VALIDATE_EMAIL );
	}

	/** A field of the request as text; '' when it is absent or not text. The caller has checked the nonce. */
	private static function post( string $k ): string {
		return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- gate() has checked the nonce; every caller cleans it with clean_subject(), clean_body() or a list of allowed values
	}

	private static function clean_subject( string $s ): string {
		return trim( sanitize_text_field( $s ) );
	}

	private static function clean_body( string $s ): string {
		return trim( sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", $s ) ) );
	}

	/** Does the code of a private detail still stand in these words, in whatever brackets? */
	public static function left_code( string $words ): bool {
		return 1 === preg_match( self::LEFTOVER_CODE, $words ) || ( class_exists( 'ZDZ_Private_Codes' ) && ZDZ_Private_Codes::in_words( $words ) );
	}

	/** What stands in the way of sending these words, in words; '' when nothing does. */
	private static function bad_words( string $subject, string $body ): string {
		if ( '' === $subject || '' === $body ) {
			return __( 'Write a subject and a message first.', 'zorderz' );
		}
		if ( mb_strlen( $subject ) > self::SUBJECT_MAX || mb_strlen( $body ) > self::BODY_MAX ) {
			return __( 'The subject is at most 200 characters and the message at most 10,000.', 'zorderz' );
		}
		if ( preg_match( self::PLACEHOLDER, $subject . "\n" . $body ) ) {
			return __( 'Fill in or take out the [bracketed] part before sending.', 'zorderz' );
		}
		return self::left_code( $subject . "\n" . $body ) ? __( 'The draft still holds a hidden code. Try another.', 'zorderz' ) : '';
	}

	/** The words more than one place says. */
	private static function say( string $k ): string {
		switch ( $k ) {
			case 'no-address':
				return __( 'This lead has no email address.', 'zorderz' );
			case 'no-contact':
				return __( 'You cannot see this lead\'s contact details, so you cannot email them from here.', 'zorderz' );
			case 'test-group':
				return __( 'This is a Privacy View account\'s test search: its emails go only as a TEST from that account.', 'zorderz' );
			case 'may-have-gone':
				return __( 'It may have gone. Check your Sent folder before sending again.', 'zorderz' );
			case 'going-now':
				return __( 'Another email to this customer is going out right now. Try again in a minute.', 'zorderz' );
			case 'on-its-way':
				return __( 'That email is already on its way.', 'zorderz' );
			case 'already-sent':
				return __( 'That email was already sent.', 'zorderz' );
			case 'not-yours':
				return __( 'That draft is not one you can send.', 'zorderz' );
			case 'closed':
				return __( 'That draft can no longer be sent. Press Email to write a new one.', 'zorderz' );
			case 'nothing-to-mark':
				return __( 'That email has not been sent, so there is nothing to mark.', 'zorderz' );
			case 'not-here':
				return __( 'Sending from here is not available on this site. Use Open in Mail.', 'zorderz' );
		}
		return '';
	}

	/* ─────────────────────────────── the gate ─────────────────────────────── */

	/**
	 * What every request here checks: the nonce, the app, never the shared device, a lead this person may work now. Every
	 * refusal is answered here.
	 *
	 * @return array [ user id, the lead's row (every column), its search's row, is this a Privacy View account, is the lead of
	 *               such an account's test search ]
	 */
	private static function gate(): array {
		global $wpdb;
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( __( 'Not available to this account.', 'zorderz' ), 403 );
		}
		$uid  = (int) get_current_user_id();
		$id   = (int) ZL_Dashboard::lead_to_work( $uid )['id'];
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zl_leads WHERE id = %d", $id ), ARRAY_A );
		if ( ! is_array( $lead ) ) {
			wp_send_json_error( __( 'Lead not found', 'zorderz' ) );
		}
		$batch = ZL_Lead_Groups::batch( (int) $lead['batch_id'] ) ?? array( 'id' => (int) $lead['batch_id'], 'pv_test' => 0 );
		return array( $uid, $lead, $batch, ZL_Lead_Groups::pv_on( $uid ), ZL_Lead_Groups::is_account_row( $batch ) );
	}

	private static function may_see_contact( int $uid ): bool {
		return ZL_Permissions::user_can( 'view_contact_info', $uid );
	}

	/** May this person work this lead (theirs, or a lead admin)? A Privacy View account settles nobody's e-mail. */
	private static function may_act( int $lead_id, int $uid ): bool {
		return ! ZL_Lead_Groups::pv_on( $uid ) && ZL_Lead_Assignment::current_user_can_act_on_lead( $lead_id, $uid );
	}

	/** The lead as the card needs it after an action. */
	private static function lead_state( int $lead_id ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT contact_status, callback_on FROM {$wpdb->prefix}zl_leads WHERE id = %d", $lead_id ), ARRAY_A );
		return array( 'id' => $lead_id, 'contact_status' => (string) ( $r['contact_status'] ?? '' ), 'callback_on' => (string) ( $r['callback_on'] ?? '' ) );
	}

	/**
	 * The lead was e-mailed: contacted, through the one status routine, with one 'emailed' event (its subject, never its
	 * body). The lead is read again first: a send takes seconds, and it may have changed or gone meanwhile.
	 *
	 * @return string what it did to the lead's group: 'closed', 'reopened' or ''
	 */
	private static function contacted( int $lead_id, int $by, string $detail ): string {
		global $wpdb;
		$now = $wpdb->get_row( $wpdb->prepare( "SELECT id, batch_id, nutshell_lead_id, contacted_at, contact_status, contact_notes FROM {$wpdb->prefix}zl_leads WHERE id = %d", $lead_id ), ARRAY_A );
		if ( ! is_array( $now ) || 'dropped' === (string) $now['contact_status'] ) {
			return '';
		}
		return (string) ZL_Dashboard::apply_contact_status( $lead_id, 'contacted', (string) ( $now['contact_notes'] ?? '' ), 'email', $by, 'emailed', $detail, $now )['group'];
	}

	/* ─────────────────────────────── the draft ─────────────────────────────── */

	/** Drafts this person has asked for today, up to and including row $upto when given. An e-mail no Ai wrote is none. */
	private static function drafts_today( int $uid, int $upto = 0 ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zl_lead_emails WHERE user_id = %d AND created_at >= %s AND model <> %s AND ( %d = 0 OR id <= %d )", $uid, self::day_start(), self::TEMPLATE, $upto, $upto ) );
	}

	/** zl_draft_email: lead_id, again (1: another one, unlike this lead's earlier ones too). */
	public static function ajax_draft_email(): void {
		global $wpdb;
		list( $uid, $lead, $batch, $pv, $test ) = self::gate();
		ZL_Email_Words::start_deadline( $pv );
		if ( ! $pv && ! self::may_see_contact( $uid ) ) {
			wp_send_json_error( self::say( 'no-contact' ) );
		}
		$again = sanitize_key( self::post( 'again' ) );
		if ( ! in_array( $again, array( '', '0', '1' ), true ) ) {
			wp_send_json_error( __( 'That could not be read. Try again.', 'zorderz' ) );
		}
		$again = '1' === $again;
		if ( ! self::valid_email( (string) ( $lead['email'] ?? '' ) ) ) {
			wp_send_json_error( self::say( 'no-address' ) );
		}
		$asked_not = $test ? '' : ZL_No_Email::why_not( self::addr( $lead ) );
		if ( in_array( $asked_not, array( 'listed', 'crm' ), true ) ) {
			wp_send_json_error( array( 'message' => ZL_No_Email::words( $asked_not ), 'no_email' => true ) );
		}

		// No draft: for a colleague's own lead the card then offers the plain e-mail for their mail app, with what Send would
		// have said about this customer.
		$none = static function ( string $why ) use ( $test, $lead, $uid, $asked_not ): void {
			wp_send_json_error( $test ? $why : array( 'message' => $why, 'fallback' => true, 'heads_up' => self::heads_up( $lead, $uid, $asked_not ) ) );
		};
		$cap  = $pv ? self::PV_DRAFTS_PER_DAY : max( 1, (int) apply_filters( 'zl_email_drafts_per_day', self::DRAFTS_PER_DAY ) );
		/* translators: %d: a number of drafts */
		$full = sprintf( __( 'Today\'s %d drafts are written. More tomorrow.', 'zorderz' ), $cap );
		if ( self::drafts_today( $uid ) >= $cap ) {
			$none( $full );
		}
		if ( ! ZL_Email_Words::has_ai() ) {
			$none( __( 'Drafting needs the app\'s Ai, which is not set up here.', 'zorderz' ) );
		}
		if ( ZL_Email_Words::told_outside() ) {
			$none( ZL_Email_Words::outside_words() );
		}
		$ok = $wpdb->insert( $wpdb->prefix . 'zl_lead_emails', array(
			'lead_id' => (int) $lead['id'], 'batch_id' => (int) $lead['batch_id'], 'user_id' => $uid, 'state' => 'failed', 'via' => '', 'subject' => '', 'body' => '', 'edited' => 0,
			'model'   => self::RESERVED, 'created_at' => self::utc(),
		), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ) );
		$id = $ok ? (int) $wpdb->insert_id : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( __( 'The draft could not be kept. Try again.', 'zorderz' ) );
		}
		if ( self::drafts_today( $uid, $id ) > $cap ) {   // of two asked for at once only the later one loses
			self::change( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zl_lead_emails WHERE id = %d AND state = 'failed' AND subject = ''", $id ) );
			$none( $full );
		}

		$premise = trim( (string) ( $batch['premise'] ?? '' ) );
		$voice   = ZL_Email_Words::voice( '' !== $premise ? $premise : trim( (string) ( $batch['product_filter'] ?? '' ) ) );
		$sender  = ZL_Email_Words::sender_first( $uid, $voice['first_name'] );
		$facts   = ZL_Email_Words::facts( $lead, $batch, $sender, ZL_Email_Words::sender_phone( $uid ), self::now() );
		$others  = self::others( $lead, $again );
		$own     = $again ? array_filter( $others, static function ( $o ) use ( $lead ) { return (int) $o['lead_id'] === (int) $lead['id']; } ) : array();
		$near    = static function ( array $draft ) use ( $lead, $others, $sender ): array {
			return ZL_Email_Words::closest( array( 'subject' => $draft['subject'], 'body' => $draft['body'], 'first_name' => (string) ( $lead['first_name'] ?? '' ) ), $others, $sender );
		};
		$draft = ZL_Email_Words::write( $voice, $facts, ZL_Email_Words::avoid_list( $own ) );
		if ( isset( $draft['error'] ) ) {
			$none( $draft['error'] );
		}
		$close = $near( $draft );
		$twice = $close && ZL_Email_Words::seconds_left() >= ZL_Email_Words::UNIQUE_RETRY_MIN_S;
		if ( $twice ) {   // once more, told what to stay away from; still close: kept, and said
			$other = ZL_Email_Words::write( $voice, $facts, ZL_Email_Words::avoid_list( array_merge( $close, $others ) ) );
			if ( ! isset( $other['error'] ) ) {
				$draft = $other;
				$close = $near( $draft );
			}
		}
		$subject = self::clean_subject( $draft['subject'] );
		$body    = self::clean_body( $draft['body'] );

		// The search may have been deleted while the Ai wrote, and its rows emptied: then these words are never written back.
		$there = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l INNER JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id WHERE l.id = %d", (int) $lead['id'] ) );
		$kept  = $there > 0 ? self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'draft', subject = %s, body = %s, model = %s WHERE id = %d AND state = 'failed' AND model = %s",
			$subject, $body, mb_substr( (string) $draft['model'], 0, 40 ), $id, self::RESERVED ) ) : 0;
		if ( 1 !== $kept ) {
			self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET subject = '', body = '', model = '' WHERE id = %d AND state = 'failed'", $id ) );
			wp_send_json_error( __( 'That search was deleted.', 'zorderz' ) );
		}
		$name = trim( trim( (string) ( $lead['first_name'] ?? '' ) ) . ' ' . trim( (string) ( $lead['last_name'] ?? '' ) ) );
		$name = '' !== $name ? $name : trim( (string) ( $lead['organization'] ?? '' ) );
		wp_send_json_success( array(
			'draft_id'    => $id,
			'lead_id'     => (int) $lead['id'],
			'subject'     => $subject,
			'body'        => $body,
			'to_label'    => trim( $name . ' <' . trim( (string) $lead['email'] ) . '>' ),
			// A colleague may read a draft for a Privacy View account's test lead, never send or log one.
			'send'        => $test && ! $pv ? array( 'ready' => false, 'why' => self::say( 'test-group' ), 'label' => __( 'Send', 'zorderz' ) ) : self::send_state( $uid, $pv ),
			'mail_app'    => ! $test,
			'heads_up'    => $test ? null : self::heads_up( $lead, $uid, $asked_not ),
			'read_only'   => $pv,
			'unique'      => array( 'compared' => count( $others ), 'retried' => $twice, 'close' => (bool) $close ),
			'voice_state' => $voice['voice_state'],
			'rules_used'  => $pv ? 0 : count( $voice['rules'] ),
			'learns'      => ! $test && $voice['learning'],
		) );
	}

	/**
	 * What Send would say about this customer, said before Open in Mail too; null when nothing stands in the way.
	 *
	 * @return array|null {message, hold}: hold is true while another e-mail to them is going out or may have gone, and Open in
	 *                    Mail waits for it; else it is a warning only
	 */
	private static function heads_up( array $lead, int $uid, string $asked_not = '' ): ?array {
		$b = self::block( (int) $lead['id'], self::addr( $lead ), 0, $uid, -1 );
		if ( null !== $b ) {
			return array( 'message' => $b['message'], 'hold' => empty( $b['recent'] ) );
		}
		return 'unknown' === $asked_not ? array( 'message' => ZL_No_Email::words( 'unknown' ), 'hold' => false ) : null;
	}

	/** May this person Send from the card, and if not why: {ready, why, label}. */
	private static function send_state( int $uid, bool $pv ): array {
		if ( $pv ) {
			$ok = '' !== self::admin_address();
			return array( 'ready' => $ok, 'why' => $ok ? '' : __( 'Your administrator needs an email address before a TEST can go.', 'zorderz' ), 'label' => __( 'Send TEST to your administrator', 'zorderz' ) );
		}
		if ( ! has_filter( 'zib_app_send' ) ) {
			return array( 'ready' => false, 'why' => self::say( 'not-here' ), 'label' => __( 'Send', 'zorderz' ) );
		}
		if ( is_callable( array( 'ZIB_Compose', 'app_send_state' ) ) ) {
			$s = ZIB_Compose::app_send_state( $uid );
			return array( 'ready' => ! empty( $s['ready'] ), 'why' => (string) ( $s['why'] ?? '' ), 'label' => (string) ( $s['label'] ?? __( 'Send', 'zorderz' ) ) );
		}
		$plan = apply_filters( 'zib_compose_plan', null, $uid, array() );
		$ok   = is_array( $plan ) && ! empty( $plan['ok'] );
		return array( 'ready' => $ok, 'why' => $ok ? '' : self::refusal_words( is_array( $plan ) ? (string) ( $plan['reason'] ?? 'not-connected' ) : 'not-here' ), 'label' => __( 'Send', 'zorderz' ) );
	}

	/** Why Inbox sent nothing: its own sentence, the same in every app. */
	private static function refusal_words( string $reason ): string {
		if ( is_callable( array( 'ZIB_Compose', 'app_send_words' ) ) ) {
			return (string) ZIB_Compose::app_send_words( $reason );
		}
		if ( 'not-connected' === $reason ) {
			return __( 'Connect your email in the Email app to send from here. Open in Mail works now.', 'zorderz' );
		}
		return 'not-here' === $reason ? self::say( 'not-here' ) : __( 'The email could not be sent. Try again, or use Open in Mail.', 'zorderz' );
	}

	/**
	 * The e-mails a draft is compared with, newest first: those of OTHER leads in the same search that are drafts, went or may
	 * have; with $again this lead's own as well.
	 */
	private static function others( array $lead, bool $again ): array {
		global $wpdb;
		$read = static function ( bool $own ) use ( $wpdb, $lead ): array {
			return (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT e.lead_id, e.subject, e.body, l.first_name, l.last_name, l.organization FROM {$wpdb->prefix}zl_lead_emails e LEFT JOIN {$wpdb->prefix}zl_leads l ON l.id = e.lead_id
				 WHERE ( ( %d = 1 AND e.lead_id = %d ) OR ( %d = 0 AND e.batch_id = %d AND e.lead_id <> %d ) )
				   AND e.state IN ('draft', 'sending', 'unsure', 'sent', 'logged', 'test_sent') AND e.subject <> '' ORDER BY e.id DESC LIMIT %d",
				$own ? 1 : 0, (int) $lead['id'], $own ? 1 : 0, (int) $lead['batch_id'], (int) $lead['id'], self::COMPARE_MAX ), ARRAY_A );
		};
		return $again ? array_merge( $read( true ), $read( false ) ) : $read( false );
	}

	/* ─────────────────────────────── the rows' states ─────────────────────────────── */

	/** Is this 'sending' row old enough that it may have gone? */
	private static function stale( array $row ): bool {
		$at = strtotime( (string) ( $row['sent_at'] ?? '' ) . ' UTC' );
		return $at && self::now() - $at > self::SENDING_STALE_S;
	}

	/**
	 * The row draft_id names, when it is this lead's and this person's and still a draft. Any other case is answered here; one
	 * that is going out or may have gone says so (unsure), so the card never offers Send for it again.
	 *
	 * @param bool $settling one that may have gone is given back too: to its sender, or to whoever may work the lead now
	 * @param bool $closed_ok so is a draft that was closed because another e-mail of its lead went
	 */
	private static function own_draft( array $lead, int $uid, bool $settling = false, bool $closed_ok = false ): array {
		global $wpdb;
		$id = ZL_Lead_Groups::post_id( 'draft_id' );
		if ( null === $id ) {
			wp_send_json_error( __( 'That number could not be read.', 'zorderz' ) );
		}
		$row = $id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zl_lead_emails WHERE id = %d", $id ), ARRAY_A ) : null;
		if ( ! is_array( $row ) || (int) $row['lead_id'] !== (int) $lead['id'] ) {
			wp_send_json_error( self::say( 'not-yours' ) );
		}
		$state = (string) $row['state'];
		$maybe = 'unsure' === $state || ( 'sending' === $state && self::stale( $row ) );
		$done  = in_array( $state, array( 'sent', 'logged', 'test_sent' ), true );
		if ( (int) $row['user_id'] !== $uid && ! ( $settling && ( $maybe || $done ) && self::may_act( (int) $lead['id'], $uid ) ) ) {
			wp_send_json_error( self::say( 'not-yours' ) );
		}
		if ( 'draft' === $state || ( $settling && $maybe ) || ( $closed_ok && 'failed' === $state && '' !== trim( (string) $row['subject'] ) && self::RESERVED !== (string) $row['model'] ) ) {
			return $row;
		}
		if ( $maybe ) {
			wp_send_json_error( array( 'message' => self::say( 'may-have-gone' ), 'unsure' => true, 'draft_id' => (int) $row['id'] ) );
		}
		if ( 'sending' === $state ) {
			wp_send_json_error( array( 'message' => self::say( 'on-its-way' ), 'unsure' => true ) );
		}
		wp_send_json_error( array( 'message' => self::say( $done ? 'already-sent' : 'closed' ), 'closed' => true ) );   // the card lets go of it
		return array();   // never reached: the answer above ends the request
	}

	/** draft -> sending, by ONE update: of two presses only one wins. Its time and its address are kept from here on. */
	private static function claim( int $id, string $addr ): bool {
		global $wpdb;
		return 1 === self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'sending', sent_at = %s, to_addr = %s WHERE id = %d AND state = 'draft'", self::utc(), $addr, $id ) );
	}

	/**
	 * Nothing went: a draft again. When its search was deleted meanwhile (which made this claim 'unsure' and emptied its
	 * words) it is closed instead. sent_at is set first, because the database reads the new state in what follows.
	 */
	private static function release( int $id ): void {
		global $wpdb;
		self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET sent_at = CASE WHEN state = 'sending' THEN NULL ELSE sent_at END, state = CASE WHEN state = 'sending' THEN 'draft' ELSE 'failed' END
			WHERE id = %d AND state IN ('sending', 'unsure')", $id ) );
	}

	/** Once an e-mail of this lead went, or may have, its other drafts can no longer be sent. */
	private static function close_others( int $lead_id, int $id ): void {
		global $wpdb;
		self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'failed' WHERE lead_id = %d AND id <> %d AND state = 'draft'", $lead_id, $id ) );
	}

	/**
	 * May another e-mail go to this customer now? A customer is an ADDRESS, whichever lead and whichever search it was mailed
	 * from. null when it may; else why not:
	 *   - another of theirs is going out: nothing went, try again;
	 *   - another may have gone: {unsure: true}, with its draft_id when this person may settle it from this card. One of a
	 *     search that was deleted since can be settled nowhere, so it counts as one that went, at its time;
	 *   - one went within a day: {recent: true, recent_id}, unless it is exactly the one the person was told of ($told).
	 * A TEST to an administrator and a row that failed never reached the customer, and never count.
	 *
	 * @param int $told the newest e-mail the person was warned of and said to follow anyway; -1: none; PHP_INT_MAX: the day is
	 *                  not asked (an e-mail that already went from a mail app is only recorded)
	 */
	private static function block( int $lead_id, string $addr, int $except, int $uid, int $told ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.id, e.lead_id, e.user_id, e.state, e.sent_at, l.id AS live FROM {$wpdb->prefix}zl_lead_emails e LEFT JOIN {$wpdb->prefix}zl_leads l ON l.id = e.lead_id
			 WHERE ( ( e.to_addr <> '' AND e.to_addr = %s ) OR ( e.to_addr = '' AND e.lead_id = %d ) ) AND e.id <> %d AND e.state IN ('sending', 'unsure', 'sent', 'logged')
			 ORDER BY e.id DESC", $addr, $lead_id, $except ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return array( 'message' => __( 'This customer\'s earlier emails could not be read. Try again in a minute.', 'zorderz' ) );   // never taken for "none"
		}
		$newest = array( '', 0 );
		foreach ( $rows as $r ) {
			$open = in_array( (string) $r['state'], array( 'sending', 'unsure' ), true ) && ! empty( $r['live'] );
			if ( $open && 'sending' === (string) $r['state'] && ! self::stale( $r ) ) {
				return array( 'message' => self::say( 'going-now' ) );
			}
			if ( $open ) {
				$mine = (int) $r['lead_id'] === $lead_id && ( (int) $r['user_id'] === $uid || self::may_act( $lead_id, $uid ) );
				return array( 'message' => __( 'An email to this customer may still be going out, or may have gone. Check your Sent folder before sending another.', 'zorderz' ), 'unsure' => true, 'draft_id' => $mine ? (int) $r['id'] : 0 );
			}
			$at = array( (string) ( $r['sent_at'] ?? '' ), (int) $r['id'] );   // the newest by its time: a draft written earlier can go later
			$ts = strtotime( $at[0] . ' UTC' );
			if ( $ts && self::now() - $ts < self::RESEND_WINDOW_S && $at > $newest ) {
				$newest = $at;
			}
		}
		if ( 0 === $newest[1] || PHP_INT_MAX === $told || $newest[1] === $told ) {
			return null;
		}
		return array(
			/* translators: %s: a date and a time */
			'message'   => sprintf( __( 'This customer was emailed less than a day ago (%s). Send another only if you mean to.', 'zorderz' ), ZL_Lead_Groups::local_time( $newest[0] ) ),
			'recent'    => true,
			'recent_id' => $newest[1],
		);
	}

	/* ─────────────────────────────── sending ─────────────────────────────── */

	/**
	 * zl_send_lead_email: lead_id, draft_id, subject, body; resend=1 with resend_after, the number of the e-mail the person
	 * was told of, for a second one within a day.
	 */
	public static function ajax_send_lead_email(): void {
		global $wpdb;
		list( $uid, $lead, , $pv, $test ) = self::gate();
		if ( $pv ) {
			self::send_test( $uid, $lead );
			return;
		}
		$row = self::own_draft( $lead, $uid );
		if ( $test ) {
			wp_send_json_error( self::say( 'test-group' ) );
		}
		if ( ! self::may_see_contact( $uid ) ) {
			wp_send_json_error( self::say( 'no-contact' ) );
		}
		$subject = self::clean_subject( self::post( 'subject' ) );
		$body    = self::clean_body( self::post( 'body' ) );
		$bad     = self::bad_words( $subject, $body );
		if ( '' !== $bad ) {
			wp_send_json_error( $bad );
		}
		$told = '1' === self::post( 'resend' ) ? (int) ZL_Lead_Groups::post_id( 'resend_after' ) : 0;
		$told = $told > 0 ? $told : -1;

		// The recipient is the lead's own address as the database holds it now, never anything from the request.
		$to = trim( (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$wpdb->prefix}zl_leads WHERE id = %d", (int) $lead['id'] ) ) );
		if ( ! self::valid_email( $to ) ) {
			wp_send_json_error( self::say( 'no-address' ) );
		}
		$addr = strtolower( $to );
		$why  = ZL_No_Email::why_not( $addr );
		if ( '' !== $why ) {
			wp_send_json_error( array( 'message' => ZL_No_Email::words( $why ), 'no_email' => 'unknown' !== $why ) );
		}
		$id = (int) $row['id'];
		if ( ! self::claim( $id, $addr ) ) {
			wp_send_json_error( self::say( 'going-now' ) );   // a second press, or another tab: nothing went from this one
		}
		// Asked once the row is claimed: of two drafts to one customer pressed at once, each sees the other going out.
		$block = self::block( (int) $lead['id'], $addr, $id, $uid, $told );
		$why   = null === $block ? ZL_No_Email::why_not( $addr, false ) : '';
		if ( null !== $block || '' !== $why ) {
			self::release( $id );
			wp_send_json_error( $block ?? array( 'message' => ZL_No_Email::words( $why ), 'no_email' => 'unknown' !== $why ) );
		}

		try {
			$res = apply_filters( 'zib_app_send', null, $uid, array( 'app' => 'leads', 'to' => $to, 'subject' => $subject, 'body' => $body ) );
		} catch ( \Throwable $e ) {
			$res = false;   // it broke while it was sending: nobody can say whether it went
		}
		if ( null === $res ) {
			self::release( $id );
			wp_send_json_error( self::say( 'not-here' ) );
		}
		$reason = is_array( $res ) ? ( ! empty( $res['ok'] ) ? 'ok' : (string) ( $res['reason'] ?? 'error' ) ) : 'unsure';
		$edited = $subject !== trim( (string) $row['subject'] ) || $body !== trim( (string) $row['body'] );
		if ( 'unsure' === $reason ) {
			// Never tried again, never a draft again. Kept with the words that may have gone.
			self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'unsure', subject = %s, body = %s, edited = %d WHERE id = %d AND state = 'sending'", $subject, $body, $edited ? 1 : 0, $id ) );
			self::close_others( (int) $lead['id'], $id );
			if ( $edited ) {
				ZL_Email_Learning::learn( $uid, $lead, $row, $subject, $body );
			}
			wp_send_json_error( array( 'message' => self::say( 'may-have-gone' ), 'unsure' => true, 'draft_id' => $id ) );
		}
		if ( 'ok' !== $reason ) {
			self::release( $id );
			wp_send_json_error( self::refusal_words( $reason ) );
		}
		$now = self::utc();
		if ( 1 !== self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'sent', via = 'inbox', sent_at = %s, subject = %s, body = %s, edited = %d WHERE id = %d AND state = 'sending'", $now, $subject, $body, $edited ? 1 : 0, $id ) ) ) {
			// Its search was deleted while it went: recorded as sent, without its words, and it still counts for the address.
			self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'sent', via = 'inbox', sent_at = %s WHERE id = %d AND state = 'unsure'", $now, $id ) );
		}
		self::close_others( (int) $lead['id'], $id );
		if ( $edited ) {
			ZL_Email_Learning::learn( $uid, $lead, $row, $subject, $body );
		}
		/* translators: 1: a person, 2: the email's subject */
		$group = self::contacted( (int) $lead['id'], $uid, sprintf( __( 'Emailed by %1$s from their mailbox: %2$s', 'zorderz' ), ZL_Lead_Groups::name_of( $uid ), $subject ) );
		wp_send_json_success( array( 'sent' => true, 'via' => 'inbox', 'at' => $now, 'draft_id' => $id, 'edited' => $edited, 'lead' => self::lead_state( (int) $lead['id'] ), 'group' => $group ) );
	}

	/** The address of the administrator a Privacy View account works with; '' when there is none. */
	private static function admin_address(): string {
		$admin = class_exists( 'ZDZ_Privacy_View' ) ? (int) ZDZ_Privacy_View::dm_partner() : 0;
		$u     = $admin > 0 ? get_userdata( $admin ) : null;
		$e     = $u ? trim( (string) ( $u->user_email ?? '' ) ) : '';
		return self::valid_email( $e ) ? $e : '';
	}

	/**
	 * A Privacy View account's Send: the STORED draft, whatever the request held, by the site's own mail to its administrator
	 * only, marked TEST. Never the lead's address, at most once a day for a lead and PV_SENDS_PER_DAY in all. Its test lead is
	 * marked contacted; nothing reaches the CRM.
	 */
	private static function send_test( int $uid, array $lead ): void {
		global $wpdb;
		// One left 'sending' by a request that died cannot be settled by this account: after five minutes it is given up, and
		// the one it is sending now is a draft again.
		$want = (int) ZL_Lead_Groups::post_id( 'draft_id' );
		self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET sent_at = CASE WHEN id = %d THEN NULL ELSE sent_at END, state = CASE WHEN id = %d THEN 'draft' ELSE 'failed' END
			WHERE user_id = %d AND state = 'sending' AND sent_at < %s", $want, $want, $uid, self::utc( self::SENDING_STALE_S ) ) );
		$row = self::own_draft( $lead, $uid );
		$to  = self::admin_address();
		if ( '' === $to ) {
			wp_send_json_error( __( 'Your administrator needs an email address before a TEST can go.', 'zorderz' ) );
		}
		$id = (int) $row['id'];
		if ( ! self::claim( $id, '' ) ) {
			wp_send_json_error( self::say( 'on-its-way' ) );
		}
		$before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zl_lead_emails WHERE lead_id = %d AND id <> %d AND state IN ('sending', 'test_sent') AND sent_at > %s", (int) $lead['id'], $id, self::utc( self::RESEND_WINDOW_S ) ) );
		$mine   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT sent_at FROM {$wpdb->prefix}zl_lead_emails WHERE id = %d", $id ) );
		// Counted in the order they were claimed, so of two at once only the later one loses.
		$today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zl_lead_emails WHERE user_id = %d AND state IN ('sending', 'test_sent') AND sent_at >= %s AND ( sent_at < %s OR ( sent_at = %s AND id <= %d ) )",
			$uid, self::day_start(), $mine, $mine, $id ) );
		if ( $before > 0 || $today > self::PV_SENDS_PER_DAY ) {
			self::release( $id );
			/* translators: %d: a number of emails */
			wp_send_json_error( $before > 0 ? __( 'This test lead was emailed less than a day ago. Try again tomorrow.', 'zorderz' ) : sprintf( __( 'At most %d TEST emails go a day. Try again tomorrow.', 'zorderz' ), self::PV_SENDS_PER_DAY ) );
		}
		$subject = '[' . __( 'TEST', 'zorderz' ) . '] ' . (string) $row['subject'];
		$body    = __( 'TEST: written for a test lead by your Privacy View account. Nothing was sent to the customer.', 'zorderz' ) . "\n\n" . (string) $row['body'];
		try {
			$ok = is_callable( self::$mailer ) ? (bool) call_user_func( self::$mailer, $to, $subject, $body ) : (bool) wp_mail( $to, $subject, $body );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( ! $ok ) {
			self::release( $id );
			wp_send_json_error( __( 'The TEST email could not be sent. Try again.', 'zorderz' ) );
		}
		self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'test_sent', via = 'test_admin' WHERE id = %d AND state IN ('sending', 'unsure')", $id ) );
		self::close_others( (int) $lead['id'], $id );
		/* translators: 1: a person, 2: the email's subject */
		$group = self::contacted( (int) $lead['id'], $uid, sprintf( __( 'Emailed by %1$s as a TEST to their administrator: %2$s', 'zorderz' ), ZL_Lead_Groups::name_of( $uid ), (string) $row['subject'] ) );
		wp_send_json_success( array( 'sent' => true, 'via' => 'test_admin', 'at' => $mine, 'draft_id' => $id, 'lead' => self::lead_state( (int) $lead['id'] ), 'group' => $group ) );
	}

	/* ─────────────────────────────── marking ─────────────────────────────── */

	/**
	 * zl_log_email: lead_id, draft_id, and one of two things:
	 *   without `went`   "Sent it" after Open in Mail, by the person whose draft it is, with the subject and body the card
	 *                    handed to the mail app. draft_id 0 and a subject: the plain e-mail, which no Ai wrote.
	 *   went 1 or 0      an e-mail that may have gone from the mailbox: it went, or it did not. Said by its sender, or by
	 *                    whoever may work the lead now; it is its sender's either way.
	 * Never a Privacy View account, and never on its test leads.
	 */
	public static function ajax_log_email(): void {
		global $wpdb;
		list( $uid, $lead, , $pv, $test ) = self::gate();
		if ( $pv || $test ) {
			wp_send_json_error( self::say( 'test-group' ) );
		}
		$went = self::post( 'went' );
		if ( ! in_array( $went, array( '', '0', '1' ), true ) ) {
			wp_send_json_error( __( 'That could not be read. Try again.', 'zorderz' ) );
		}
		$settling = '' !== $went;
		$lead_id  = (int) $lead['id'];
		$addr     = self::addr( $lead );
		if ( 0 === ZL_Lead_Groups::post_id( 'draft_id' ) ) {
			if ( $settling ) {
				wp_send_json_error( self::say( 'nothing-to-mark' ) );
			}
			self::log_plain( $lead, $uid, $addr );
			return;
		}
		$row   = self::own_draft( $lead, $uid, true, ! $settling );
		$id    = (int) $row['id'];
		$from  = (int) $row['user_id'];
		$draft = in_array( (string) $row['state'], array( 'draft', 'failed' ), true );
		$now   = self::utc();
		if ( $settling && ! $draft ) {
			if ( '0' === $went ) {
				self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'failed' WHERE id = %d AND state IN ('unsure', 'sending')", $id ) );
				wp_send_json_success( array( 'logged' => false, 'went' => false, 'draft_id' => $id, 'lead' => self::lead_state( $lead_id ), 'group' => '' ) );
			}
			// The address it was claimed for stays: the lead's may have changed since.
			if ( 1 !== self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'sent', via = 'inbox', to_addr = CASE WHEN to_addr = '' THEN %s ELSE to_addr END WHERE id = %d AND state IN ('unsure', 'sending')", $addr, $id ) ) ) {
				wp_send_json_error( self::say( 'already-sent' ) );
			}
			self::close_others( $lead_id, $id );
			/* translators: 1: a person, 2: the email's subject */
			$group = self::contacted( $lead_id, $from, sprintf( __( 'Emailed by %1$s from their mailbox: %2$s', 'zorderz' ), ZL_Lead_Groups::name_of( $from ), (string) $row['subject'] ) );
			wp_send_json_success( array( 'logged' => true, 'went' => true, 'via' => 'inbox', 'at' => (string) ( $row['sent_at'] ?? $now ), 'draft_id' => $id, 'lead' => self::lead_state( $lead_id ), 'group' => $group ) );
		}
		if ( $settling ) {
			wp_send_json_error( self::say( 'nothing-to-mark' ) );
		}
		if ( $from !== $uid ) {
			wp_send_json_error( self::say( 'not-yours' ) );   // only its writer says that it went from their own mail app
		}
		if ( $draft ) {
			// Never beside another of this customer's that is going out or may have gone. The day is not asked: this one went.
			$block = self::block( $lead_id, $addr, $id, $uid, PHP_INT_MAX );
			if ( null !== $block ) {
				wp_send_json_error( $block );
			}
		}
		// The words the card handed to the mail app, when they are whole; else the draft's own. For one that may have gone from
		// the mailbox, the mailbox's words stand.
		$subject = self::clean_subject( self::post( 'subject' ) );
		$body    = self::clean_body( self::post( 'body' ) );
		$handed  = $draft && '' === self::bad_words( $subject, $body );
		$subject = $handed ? $subject : (string) $row['subject'];
		$body    = $handed ? $body : (string) $row['body'];
		$edited  = $handed && ( $subject !== trim( (string) $row['subject'] ) || $body !== trim( (string) $row['body'] ) );
		if ( 1 !== self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET state = 'logged', via = 'mail_app', sent_at = %s, to_addr = CASE WHEN to_addr = '' THEN %s ELSE to_addr END, subject = %s, body = %s,
			edited = CASE WHEN %d = 1 THEN 1 ELSE edited END WHERE id = %d AND state IN ('draft', 'unsure', 'sending', 'failed')", $now, $addr, $subject, $body, $edited ? 1 : 0, $id ) ) ) {
			wp_send_json_error( self::say( 'already-sent' ) );
		}
		self::close_others( $lead_id, $id );
		if ( $edited ) {
			ZL_Email_Learning::learn( $uid, $lead, $row, $subject, $body );
		}
		wp_send_json_success( array( 'logged' => true, 'via' => 'mail_app', 'at' => $now, 'draft_id' => $id, 'group' => self::went_by_mail_app( $lead_id, $uid, $subject ), 'lead' => self::lead_state( $lead_id ) ) );
	}

	private static function went_by_mail_app( int $lead_id, int $uid, string $subject ): string {
		/* translators: 1: a person, 2: the email's subject */
		return self::contacted( $lead_id, $uid, sprintf( __( 'Emailed by %1$s from their mail app: %2$s', 'zorderz' ), ZL_Lead_Groups::name_of( $uid ), $subject ) );
	}

	/** "Sent it" for the plain e-mail: a row of its own, by the same rules; the same one marked twice is one. */
	private static function log_plain( array $lead, int $uid, string $addr ): void {
		global $wpdb;
		$lead_id = (int) $lead['id'];
		$subject = self::clean_subject( self::post( 'subject' ) );
		if ( '' === $subject || mb_strlen( $subject ) > self::SUBJECT_MAX ) {
			wp_send_json_error( __( 'Say which email went: its subject, at most 200 characters.', 'zorderz' ) );
		}
		$block = self::block( $lead_id, $addr, 0, $uid, PHP_INT_MAX );
		if ( null !== $block ) {
			wp_send_json_error( $block );
		}
		$now = self::utc();
		$ok  = $wpdb->insert( $wpdb->prefix . 'zl_lead_emails', array(
			'lead_id' => $lead_id, 'batch_id' => (int) $lead['batch_id'], 'user_id' => $uid, 'state' => 'logged', 'via' => 'mail_app', 'subject' => $subject, 'body' => '', 'edited' => 0,
			'model'   => self::TEMPLATE, 'created_at' => $now, 'sent_at' => $now, 'to_addr' => strlen( $addr ) <= self::ADDR_MAX ? $addr : '',
		), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ) );
		$id = $ok ? (int) $wpdb->insert_id : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( __( 'It could not be marked. Try again.', 'zorderz' ) );
		}
		// Looked at once it is written: of two presses at once the later row gives way.
		$twin = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zl_lead_emails WHERE lead_id = %d AND user_id = %d AND state = 'logged' AND via = 'mail_app' AND model = %s AND id < %d AND sent_at >= %s",
			$lead_id, $uid, self::TEMPLATE, $id, self::utc( self::TEMPLATE_TWIN_S ) ) );
		if ( $twin > 0 ) {
			self::change( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zl_lead_emails WHERE id = %d", $id ) );
			wp_send_json_error( self::say( 'already-sent' ) );
		}
		self::close_others( $lead_id, $id );
		wp_send_json_success( array( 'logged' => true, 'via' => 'mail_app', 'at' => $now, 'draft_id' => $id, 'group' => self::went_by_mail_app( $lead_id, $uid, $subject ), 'lead' => self::lead_state( $lead_id ) ) );
	}

	/* ─────────────────────────────── what other parts of the app ask ─────────────────────────────── */

	/** The leads of this search with an e-mail that went or may have (ZL_Lead_Groups::touched()): filing never drops them. */
	public static function touched_leads( int $batch_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT lead_id FROM {$wpdb->prefix}zl_lead_emails WHERE batch_id = %d AND state IN ('sending', 'unsure', 'sent', 'logged', 'test_sent')", $batch_id ) ) );
	}

	/**
	 * A search was deleted. Its e-mails keep who, when and the address (the day's limits and the rules for a customer count
	 * them) and lose their words. A draft can no longer be sent; one going out right now may have gone.
	 */
	public static function on_batch_deleted( $batch_id ): void {
		global $wpdb;
		self::change( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_emails SET subject = '', body = '', model = CASE WHEN model = %s THEN model ELSE '' END,
			state = CASE WHEN state = 'draft' THEN 'failed' WHEN state = 'sending' THEN 'unsure' ELSE state END WHERE batch_id = %d", self::TEMPLATE, (int) $batch_id ) );
	}
}

ZL_Lead_Email::init();
