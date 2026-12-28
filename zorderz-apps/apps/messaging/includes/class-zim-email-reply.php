<?php
/**
 * ZIM_Email_Reply — the two-way email ↔ DM bridge.
 *
 * TWO HALVES:
 *
 *   OUTBOUND (see ZIM_Notifications::send_dm_email):
 *     When a DM is delivered as an email alert, the email carries the ACTUAL
 *     message text and a Reply-To of  <mailbox>+dm-<token>@<mail-domain> . The same
 *     opaque token also stands at the bottom of the body, so a
 *     reply survives even a mail client that drops Reply-To.
 *     The address is there only when a reply would arrive (reply_address()): a
 *     mail service takes it, and somebody reads the mailbox behind it.
 *
 *   INBOUND (this class):
 *     The recipient replies to that email. The Knowledge Vault's Microsoft-Graph
 *     poller (ZKV_Mailbox::poll → ZKV_Email_Ingest::ingest) is the SINGLE reader
 *     of the business's shared app mailbox. Before it turns a message into a vault document
 *     it asks us — message_is_dm_reply($msg) — and if we claim it, hands the raw
 *     Graph message to handle_graph_message($msg). We verify the token, confirm
 *     the sender IS the person the DM was addressed to, strip the quoted history,
 *     and post the clean reply back into the DM through ZIM_Messages::post() as
 *     that user. The message never becomes a vault document.
 *
 * WHY THE VAULT READS AND WE DON'T (usually):
 *     Two independent pollers marking the same inbox read would race. So the
 *     vault's poll is authoritative and hands DM replies off to us. While the vault's
 *     Email-In is switched OFF, self_poll() takes over on the same 5-minute cadence but
 *     claims ONLY <mailbox>+dm-* messages, leaving everything else untouched. The two
 *     never run at once (self_poll no-ops whenever ZKV_Mailbox is active).
 *
 * TOKEN (signed, compared in constant time, for this one purpose):
 *     "2{conversation}-{recipient}-{message}.{signature}": the three numbers in base 36, and 100 bits of
 *     HMAC-SHA256( "v2:{conversation}:{recipient}:{message}", secret ) in base 32, which is 20 characters.
 *     It stands in an ADDRESS, and an address may have 64 characters before its @, the mailbox's own name
 *     and "+dm-" included. So it is short: 27 to 45 characters. Small letters, digits, "-", and one dot,
 *     because some mail systems write addresses in small letters.
 *     secret  = wp_options 'zim_email_reply_secret' (64 hex, auto-generated,
 *               NON-autoloaded, server-side only, never localized / returned).
 *     The token proves routing; it is NOT a capability: the sender must still
 *     match the intended recipient, and ZIM_Messages::post() re-checks write
 *     permission (refused to the shared device) server-side.
 *     Emails sent by older versions carry a longer one, which is still read and never made:
 *     base64url( "v1:{conversation}:{recipient}:{message}" ) . '.' . base64url( all 256 bits ).
 *
 * AN ANSWER THAT CANNOT BE TAKEN IN is dropped and logged, and the person it was addressed for is told, at
 *     the address of their account (tell()). So is one of which only a part went in. Nobody else ever gets an
 *     email from here, and an automatic reply is neither an answer nor told anything. An answer to that very
 *     notice is dropped with a word in the audit log: as a document it would be open to the team.
 *
 * WHO SENT IT is what the letter says of itself, so its head is asked too (refuted()): where the business's own
 *     mail service found the sender false, nothing is posted, and administrators are told.
 *
 * ONCE: a message keeps the letter it came from (zim_messages.letter_hash, unique), so the same letter is never
 *     posted twice, whichever reader brings it, and how often.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Email_Reply {

	/** wp_options key holding the per-install HMAC secret (non-autoloaded). */
	const OPT_SECRET = 'zim_email_reply_secret';

	/** wp_options key holding the bridge config (enabled, mailbox_base, mail_domain). */
	const OPT_CONFIG = 'zim_email_reply_config';

	/** Plus-tag prefix on the reply address local-part: <mailbox>+dm-<token>@domain. */
	const PLUS_TAG = 'dm-';

	/** The shape of a token, in small letters. */
	const TOKEN_SHAPE = '/^2([0-9a-z]{1,12})-([0-9a-z]{1,12})-([0-9a-z]{1,12})\.[a-z2-7]{20}$/D';

	/** Invisible in-body token marker (belt-and-suspenders if Reply-To is dropped). */
	const BODY_MARKER_OPEN  = '[[zim-dm:';
	const BODY_MARKER_CLOSE = ']]';

	/** Stands in an email that says an answer was not taken in. An answer to that one is known by it: it is no document. */
	const NOTICE_MARKER = '[[zim-notice]]';

	/** Self-poll cron (does its work only while the Knowledge Vault mailbox is NOT active). */
	const CRON_HOOK     = 'zim_email_reply_self_poll';
	const CRON_SCHEDULE = 'zim_every_minute'; // registered by the bootstrap already
	const SELF_POLL_EVERY = 300;               // seconds; guarded to run ~5-minutely
	const SELF_POLL_TS_OPT = 'zim_email_reply_last_self_poll';
	const SELF_PLACE_OPT   = 'zim_email_reply_self_place'; // how far self-poll has read (ZKV_Mailbox::pass()), and when it last could: [ place, at ]

	/** Mailbox folder the vault files an unroutable DM reply into. */
	const FOLDER_FAILED = 'Messaging Failed';

	/** What an out-of-office program puts before the subject it answers, in some languages; a colon, "Re:", or nothing follows. */
	const AWAY = 'auto(?:matic)?[ -]?(?:reply|response)|out of (?:the )?office|(?:i am |i.m )on (?:vacation|holiday|leave)|vacation (?:reply|response)'
		. '|automatische (?:antwort|nachricht)|abwesenheit(?:snotiz|smeldung)|nicht im büro|réponse automatique|absence du bureau|respuesta automática|fuera de (?:la )?oficina|resposta automática|ausência temporária|fora do escritório'
		. '|risposta automatica|fuori (?:sede|ufficio)|automatisch antwoord|automatiskt svar|automatisk svar|autosvar|automaattinen vastaus|automatyczna odpowiedź|automatická odpověď'
		. '|otomatik yanıt|ofis dışında|автоответ|автоматический ответ|自動応答|自動返信|自动答复|自动回复|رد تلقائي';

	/** Words of the same kind that a document can be called too ("Vacation: the rules"): only before a subject that is answered. */
	const AWAY_BEFORE = 'auto|ooo|vacation|on (?:vacation|holiday|leave)|away(?: from (?:my|the) [a-z]+)?|absente?|absence|abwesend|abwesenheit|ausente|ausência|assente|afwezig(?:heid)?|frånvaro|fravær|poissa|nieobecność|nepřítomnost';

	/** The alert about an answer whose sender is false. */
	const ALERT = 'zim_false_sender';

	/** How often a day one person is told that an answer of theirs was not taken in. */
	const TELLS_A_DAY = 5;

	/** @var bool|null Whether the mailbox is read, in place of looking (tests). */
	public static $reads = null;

	// ──────────────────────────────────────────────────────────────
	//  Boot
	// ──────────────────────────────────────────────────────────────

	/**
	 * Wire the (guarded) self-poll fallback. Safe to call once from the
	 * bootstrap's zim_load_includes(). The primary inbound path is the vault
	 * handoff and needs no wiring here.
	 */
	public static function boot() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'self_poll' ) );
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'register_alert_type' ) );

		// Keep a recurring self-poll scheduled; self_poll() no-ops while the
		// vault mailbox is active, so this is cheap insurance, not a second reader.
		add_action( 'init', array( __CLASS__, 'maybe_schedule_self_poll' ) );
	}

	public static function maybe_schedule_self_poll() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// Reuse the plugin's existing one-minute schedule; self_poll() throttles
			// itself to ~5 minutes and bails entirely when the vault is active.
			wp_schedule_event( time() + 120, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	// ──────────────────────────────────────────────────────────────
	//  Config
	// ──────────────────────────────────────────────────────────────

	/**
	 * Bridge config. Defaults derive from the Knowledge Vault mailbox config so
	 * the mailbox is configured in ONE place (the vault Email-In screen):
	 *   mailbox_base = local part of the vault mailbox (e.g. "app")
	 *   mail_domain  = domain of the vault mailbox (e.g. "example.com")
	 *
	 * @return array{enabled:bool,mailbox_base:string,mail_domain:string}
	 */
	public static function get_config() {
		$saved = get_option( self::OPT_CONFIG, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$base   = '';
		$domain = '';
		if ( class_exists( 'ZKV_Mailbox' ) ) {
			$mb = ZKV_Mailbox::get_config();
			$addr = is_array( $mb ) ? (string) ( $mb['mailbox'] ?? '' ) : '';
			if ( '' !== $addr && false !== strpos( $addr, '@' ) ) {
				list( $base, $domain ) = explode( '@', $addr, 2 );
			}
		}

		return wp_parse_args( $saved, array(
			'enabled'      => true,
			'mailbox_base' => $base,
			'mail_domain'  => $domain,
		) );
	}

	/** True when we know enough to MINT a reply address (base + domain + enabled). */
	public static function outbound_ready() {
		$c = self::get_config();
		return ! empty( $c['enabled'] ) && '' !== $c['mailbox_base'] && '' !== $c['mail_domain'];
	}

	/**
	 * The reply address for a token:  {base}+{PLUS_TAG}{token}@{domain}
	 * Returns '' when a reply would not arrive: the mailbox is not configured, nobody reads it, or its own name is so
	 * long that no mail service would take the address (the caller then omits Reply-To but still embeds the in-body token,
	 * where a mailbox for answers is set up at all: outbound_ready()).
	 */
	public static function reply_address_for_token( $token ) {
		if ( ! self::outbound_ready() || ! self::mailbox_is_read() ) {
			return '';
		}
		$c       = self::get_config();
		$address = $c['mailbox_base'] . '+' . self::PLUS_TAG . $token . '@' . $c['mail_domain'];
		return ZDZ_Mail_Address::ok( $address ) ? $address : '';
	}

	/**
	 * Will somebody take in what comes to the mailbox behind the reply address? The Knowledge Vault says it of its own
	 * reader; while that one is switched off, self_poll() is the reader, and it is asked the same: could it look into the
	 * mailbox within the last hour? If not, a reply would lie there unseen. Without a reply address it goes to the address
	 * the site sends from, like the reply to any other email of the site.
	 */
	public static function mailbox_is_read() {
		if ( null !== self::$reads ) {
			return self::$reads;
		}
		try {
			if ( ! class_exists( 'ZKV_Mailbox' ) ) {
				return false;
			}
			if ( ZKV_Mailbox::is_active() ) {
				return class_exists( 'ZKV_Email_Ingest' ) && method_exists( 'ZKV_Email_Ingest', 'is_reading' ) && ZKV_Email_Ingest::is_reading();
			}
		} catch ( \Throwable $e ) { // the email matters more than its reply address
			return false;
		}
		$age = time() - (int) ( self::self_place()['at'] ?? 0 );
		return $age >= 0 && $age < HOUR_IN_SECONDS;
	}

	/** What an administrator should know about answers by email: 'on', or why the emails offer none. */
	public static function state() {
		$c = self::get_config();
		if ( empty( $c['enabled'] ) ) {
			return 'off';
		}
		if ( ! self::outbound_ready() ) {
			return 'no_mailbox';
		}
		// The numbers of a site in everyday use: a conversation and a person of up to 2 characters, a message of up to 3.
		if ( ! ZDZ_Mail_Address::ok( $c['mailbox_base'] . '+' . self::PLUS_TAG . self::mint( 999, 999, 9999 ) . '@' . $c['mail_domain'] ) ) {
			return 'too_long';
		}
		return self::mailbox_is_read() ? 'on' : 'not_read';
	}

	// ──────────────────────────────────────────────────────────────
	//  Token (opaque, signed, constant-time)
	// ──────────────────────────────────────────────────────────────

	private static function secret() {
		$s = get_option( self::OPT_SECRET, '' );
		if ( ! is_string( $s ) || strlen( $s ) < 32 ) {
			$s = bin2hex( random_bytes( 32 ) ); // 64 hex chars
			update_option( self::OPT_SECRET, $s, false ); // NON-autoloaded, server-side only
		}
		return $s;
	}

	private static function b64url_encode( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	private static function b64url_decode( $txt ) {
		$txt = strtr( (string) $txt, '-_', '+/' );
		$pad = strlen( $txt ) % 4;
		if ( $pad ) {
			$txt .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( $txt, true );
	}

	/** 100 bits of a signature, in small letters and digits: 20 characters. */
	private static function short_signature( $payload ) {
		$bits = '';
		foreach ( str_split( substr( hash_hmac( 'sha256', $payload, self::secret(), true ), 0, 13 ) ) as $byte ) {
			$bits .= sprintf( '%08b', ord( $byte ) );
		}
		$out = '';
		foreach ( str_split( substr( $bits, 0, 100 ), 5 ) as $five ) {
			$out .= 'abcdefghijklmnopqrstuvwxyz234567'[ bindec( $five ) ];
		}
		return $out;
	}

	/**
	 * Mint a routing token for a specific delivered DM (its shape: at the top of this file).
	 *
	 * @param int $conversation_id
	 * @param int $recipient_user_id  the user the email is being SENT to
	 * @param int $message_id         the message that triggered this email
	 * @return string  opaque url/email-safe token
	 */
	public static function mint( $conversation_id, $recipient_user_id, $message_id ) {
		$ids = array( max( 0, (int) $conversation_id ), max( 0, (int) $recipient_user_id ), max( 0, (int) $message_id ) );
		return '2' . implode( '-', array_map( static function ( $id ) {
			return base_convert( (string) $id, 10, 36 );
		}, $ids ) ) . '.' . self::short_signature( 'v2:' . implode( ':', $ids ) );
	}

	/**
	 * Verify + decode a token.
	 *
	 * @return array{conversation_id:int,recipient_user_id:int,message_id:int}|false
	 */
	public static function verify( $token ) {
		$token = trim( (string) $token );
		if ( preg_match( self::TOKEN_SHAPE, strtolower( $token ), $m ) ) {
			$ids = array( intval( $m[1], 36 ), intval( $m[2], 36 ), intval( $m[3], 36 ) );
			// Made again from the numbers it names, and compared whole, in constant time.
			return hash_equals( self::mint( $ids[0], $ids[1], $ids[2] ), $m[0] )
				? array( 'conversation_id' => $ids[0], 'recipient_user_id' => $ids[1], 'message_id' => $ids[2] )
				: false;
		}
		// An email an older version sent.
		if ( '' === $token || false === strpos( $token, '.' ) ) {
			return false;
		}
		list( $p_b64, $s_b64 ) = explode( '.', $token, 2 );
		$payload = self::b64url_decode( $p_b64 );
		$sig     = self::b64url_decode( $s_b64 );
		if ( false === $payload || false === $sig ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $payload, self::secret(), true );
		if ( ! hash_equals( $expected, $sig ) ) { // constant-time
			return false;
		}
		// payload = v1:conv:uid:mid
		$parts = explode( ':', $payload );
		if ( count( $parts ) !== 4 || 'v1' !== $parts[0] ) {
			return false;
		}
		return array(
			'conversation_id'   => (int) $parts[1],
			'recipient_user_id' => (int) $parts[2],
			'message_id'        => (int) $parts[3],
		);
	}

	/** The invisible in-body marker string carrying the token. */
	public static function body_marker( $token ) {
		return self::BODY_MARKER_OPEN . $token . self::BODY_MARKER_CLOSE;
	}

	// ──────────────────────────────────────────────────────────────
	//  Inbound — detection + handling (called by the vault handoff)
	// ──────────────────────────────────────────────────────────────

	/**
	 * Does this Graph message look like a reply to a DM alert email?
	 * True if any recipient address is  {base}+{PLUS_TAG}...  OR the body
	 * carries a well-formed in-body token marker.
	 *
	 * Detection is deliberately loose (either signal); AUTHORITY comes later
	 * from token verification + sender match in handle_graph_message().
	 *
	 * @param array $msg Graph message resource.
	 */
	public static function message_is_dm_reply( $msg ) {
		if ( ! is_array( $msg ) ) {
			return false;
		}
		// 1) Plus-tagged recipient address.
		if ( '' !== self::extract_token_from_recipients( $msg ) ) {
			return true;
		}
		// 2) In-body token marker (survives Reply-To stripping).
		$body = self::raw_body_text( $msg );
		if ( '' !== self::extract_token_from_body( $body ) ) {
			return true;
		}
		// 3) An answer to our notice that an answer did not arrive.
		return self::answers_a_notice( $msg );
	}

	/** Is this an answer to "Your answer did not arrive"? By the mark in the quoted text, or by the subject. */
	private static function answers_a_notice( $msg ) {
		if ( false !== strpos( wp_strip_all_tags( self::raw_body_text( $msg ) ), self::NOTICE_MARKER ) ) {
			return true;
		}
		foreach ( array( false, true ) as $in_part ) {
			$subject = str_replace( "\x01", '.+', preg_quote( ZIM_Notifications::notice_subject( "\x01", $in_part ), '/' ) );
			if ( preg_match( '/' . $subject . '\s*$/iu', (string) ( $msg['subject'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Handle a claimed DM-reply Graph message. Returns a small status array the
	 * vault ingester maps onto its own outcome (handled → filed under
	 * FOLDER_FAILED on failure, or Processed on success).
	 *
	 * The same letter again, after a stop or from the other reader, is posted no second time and answered with ok.
	 *
	 * @param array $msg
	 * @param bool  $only_look Post nothing: say whether the letter was posted before, and if not, tell the person.
	 * @return array{ok:bool,reason:string,message_id:int}
	 */
	public static function handle_graph_message( $msg, $only_look = false ) {
		if ( ! is_array( $msg ) ) {
			return self::fail( 'not a message' );
		}

		// ── 1. Token (recipient plus-tag first, then in-body marker) ──
		$token = self::extract_token_from_recipients( $msg );
		if ( '' === $token ) {
			$token = self::extract_token_from_body( self::raw_body_text( $msg ) );
		}
		if ( '' === $token ) {
			if ( self::answers_a_notice( $msg ) ) {
				$who = get_user_by( 'email', self::from_email( $msg ) );
				if ( $who ) { // a stranger's letter with such a subject is no news
					/* translators: %s: a person's name */
					self::note( sprintf( __( '%s answered the notice about an answer by email. That answer was put nowhere: it lies in the mailbox.', 'zorderz' ), $who->display_name ) );
				}
				return self::fail( 'an answer to a notice, which nobody reads' );
			}
			self::tell_unplaced( $msg );
			return self::fail( 'no token on message' );
		}

		$claim = self::verify( $token );
		if ( ! $claim ) {
			self::tell_unplaced( $msg );
			return self::fail( 'token failed verification' );
		}
		if ( self::is_automatic( $msg ) ) {
			return self::fail( 'an automatic reply, not an answer' );
		}
		if ( self::is_passed_on( $msg ) ) {
			return array( 'quiet' => true ) + self::fail( 'our own email, passed on: nobody has answered it' );
		}
		$letter = self::letter( $msg );
		$posted = '' !== $letter ? ZIM_Messages::of_letter( $letter ) : 0;
		if ( $posted > 0 ) {
			return array( 'ok' => true, 'reason' => 'posted before', 'message_id' => $posted );
		}

		$conversation_id   = (int) $claim['conversation_id'];
		$recipient_user_id = (int) $claim['recipient_user_id'];

		// ── 2. Sender must BE the person the DM was addressed to ──
		$from_email = self::from_email( $msg );
		if ( '' === $from_email ) {
			return self::fail( 'no sender address' );
		}
		$recipient = get_userdata( $recipient_user_id );
		if ( ! $recipient || empty( $recipient->user_email ) ) {
			return self::fail( 'token recipient is not a WP user' );
		}
		if ( ! zim_user_has_access( $recipient_user_id ) ) {
			return self::fail( 'the person has no access to the app any more' );
		}
		if ( ! self::sender_is_recipient( $from_email, (string) $recipient->user_email ) ) {
			// Someone other than the intended recipient replied (or a forward).
			// Never post as them; drop it.
			self::tell( $recipient, $conversation_id, __( 'It came from another email address than the one of your account here. If it was you, answer from that address. If somebody else answered, nothing was done with it.', 'zorderz' ) );
			return self::fail( 'reply sender ' . $from_email . ' != intended recipient' );
		}

		$why = self::refuted( $msg );
		if ( '' !== $why ) {
			self::note(
				/* translators: 1: a person's name, 2: what the mail service said, like "dmarc=fail" */
				sprintf( __( 'An answer by email in the name of %1$s was not posted. The mail service says that somebody else sent it (%2$s).', 'zorderz' ), $recipient->display_name, $why ),
				$recipient
			);
			return self::fail( 'the sender is not who it says: ' . $why );
		}

		// ── 3. The recipient must still be a member of that DM ──
		if ( ! class_exists( 'ZIM_Membership' )
		     || ! ZIM_Membership::is_member( $recipient_user_id, $conversation_id ) ) {
			return self::fail( 'sender no longer a member of conversation ' . $conversation_id );
		}

		if ( $only_look ) {
			self::tell( $recipient, $conversation_id, __( 'The server stopped twice while it was put into the conversation.', 'zorderz' ) );
			return self::fail( 'the server stopped at this letter before' );
		}

		// ── 4. The person's own words, without the quoted email, signature, and marker ──
		$read  = ZIM_Answer_Text::read(
			self::raw_body_text( $msg ),
			self::body_type( $msg ),
			ZIM_Notifications::as_emailed( $conversation_id, $recipient_user_id, (int) $claim['message_id'] ),
			(string) $recipient->display_name
		);
		$reply = $read['text'];
		if ( '' === $reply ) {
			self::tell( $recipient, $conversation_id, __( 'No words of yours were found in it. Write above the quoted message, not below it. Photos and files can be sent in the app.', 'zorderz' ) );
			return self::fail( 'empty reply after quote-strip' );
		}
		// Guard against pathological length, and never half a character: the database refuses one.
		if ( strlen( $reply ) > 20000 ) {
			$reply          = mb_strcut( $reply, 0, 20000, 'UTF-8' );
			$read['missed'] = true;
		}

		// ── 5. Post into the DM as the recipient (post() re-checks write perms) ──
		if ( ! class_exists( 'ZIM_Messages' ) ) {
			return self::fail( 'messaging model unavailable' );
		}
		$res = ZIM_Messages::post( $conversation_id, $recipient_user_id, wp_slash( $reply ), array(), $letter ); // it takes the slashes of a request off
		if ( is_wp_error( $res ) && 'zim_letter_known' === $res->get_error_code() ) {
			return array( 'ok' => true, 'reason' => 'posted before', 'message_id' => (int) $res->get_error_data() ); // another reader, a moment ago
		}
		if ( is_wp_error( $res ) ) {
			self::tell( $recipient, $conversation_id, __( 'It could not be put into the conversation.', 'zorderz' ) );
			return self::fail( 'post rejected: ' . $res->get_error_code() );
		}

		self::log( sprintf(
			'posted email reply from %s into conversation %d (message %d)',
			$from_email,
			$conversation_id,
			is_array( $res ) ? (int) ( $res['message_id'] ?? 0 ) : 0
		) );
		if ( $read['missed'] ) {
			self::tell( $recipient, $conversation_id, __( 'Only the beginning of it is in the conversation. Words between or below the quoted lines were left out, or it was too long. Send the rest in the app.', 'zorderz' ), true );
		} elseif ( ! empty( $msg['hasAttachments'] ) ) {
			$key = 'zim_files_told_' . $recipient_user_id;
			if ( ! get_transient( $key ) ) { // once a day: a logo in a signature comes along as a file too
				set_transient( $key, 1, DAY_IN_SECONDS );
				self::tell( $recipient, $conversation_id, __( 'The words are in the conversation, but not the files. Photos and files can be sent in the app.', 'zorderz' ), true );
			}
		}

		return array(
			'ok'         => true,
			'reason'     => '',
			'message_id' => is_array( $res ) ? (int) ( $res['message_id'] ?? 0 ) : 0,
		);
	}

	/**
	 * Was this sent by a machine: an out-of-office message, or a note that an email could not be delivered? By the lines of
	 * its head when the reader of the mailbox hands them on (internetMessageHeaders), by its sender, and by how its subject
	 * begins: a mail program puts these words before the subject it answers. An answer a person wrote begins with "Re:".
	 */
	public static function is_automatic( $msg ) {
		foreach ( (array) ( $msg['internetMessageHeaders'] ?? array() ) as $h ) {
			$name  = strtolower( trim( (string) ( $h['name'] ?? '' ) ) );
			$value = strtolower( trim( (string) ( $h['value'] ?? '' ) ) );
			if ( ( 'auto-submitted' === $name && '' !== $value && 0 !== strpos( $value, 'no' ) )
				|| ( 'precedence' === $name && in_array( $value, array( 'auto_reply', 'bulk', 'junk' ), true ) )
				|| in_array( $name, array( 'x-autoreply', 'x-autorespond' ), true ) ) {
				return true;
			}
		}
		if ( preg_match( '/^(?:mailer-daemon@|postmaster@|microsoftexchange[0-9a-f]{20,}@)/i', self::from_email( $msg ) ) ) {
			return true;
		}
		$subject = (string) ( $msg['subject'] ?? '' );
		return 1 === preg_match( '/^\s*(?:' . self::AWAY . ')\s*(?:$|[:：]|[-\x{2013}\x{2014}]\s|(?:re|aw|sv|vs|antw|odp|ynt)\s*:)/iu', $subject )
			|| 1 === preg_match( '/^\s*(?:' . self::AWAY_BEFORE . ')\s*(?:[:：]\s*(?:(?:re|aw|sv|vs|antw|odp|ynt)\s*:|\[)|(?:re|aw|sv|vs|antw|odp|ynt)\s*:)/iu', $subject )
			|| 1 === preg_match( '/^\s*(?:undeliver(?:able|ed)\b|delivery status notification|(?:mail )?delivery (?:has )?fail|mail delivery (?:failed|subsystem)|returned mail\b|unzustellbar\b|non remis\b|no se puede entregar\b)/iu', $subject );
	}

	/**
	 * Is this our own email about a direct message, passed on to the mailbox, by a person or by a rule that forwards everything?
	 * Its subject says so, and it was not sent to the address for answers. PURE.
	 */
	public static function is_passed_on( $msg ) {
		return '' === self::extract_token_from_recipients( $msg )
			&& 1 === preg_match( '/^\s*(?:fwd?|wg|tr|rv|enc|i|vb|vl|doorst|pd|ilt|továbbítás|転送|转发|轉寄)\s*[:：]/iu', (string) ( $msg['subject'] ?? '' ) );
	}

	/** An answer whose mark or address arrived damaged: nobody can tell whose conversation it belongs to. Whoever of us wrote it hears so. */
	private static function tell_unplaced( $msg ) {
		$who = get_user_by( 'email', self::from_email( $msg ) );
		if ( ! $who || ! zim_user_has_access( (int) $who->ID ) || self::is_automatic( $msg ) || self::is_passed_on( $msg ) || '' !== self::refuted( $msg ) ) {
			return;
		}
		self::tell( $who, 0, __( 'The line in it that says which conversation it belongs to is damaged. Write your answer in the app.', 'zorderz' ) );
	}

	/**
	 * Tell a person that an answer of theirs was not taken in, and why. Always to the address of their account, never to
	 * where the answer came from, and a few times a day at most.
	 */
	private static function tell( $person, $conversation_id, $why, $in_part = false ) {
		$key = 'zim_answer_told_' . (int) $person->ID;
		$n   = (int) get_transient( $key );
		if ( $n >= self::TELLS_A_DAY || ! class_exists( 'ZIM_Notifications' ) ) {
			return;
		}
		set_transient( $key, $n + 1, DAY_IN_SECONDS );
		ZIM_Notifications::email_answer_not_taken( $person, $conversation_id, $why, $in_part );
	}

	/**
	 * Did the business's mail service find that somebody else sent this? '' when it did not, or says nothing. By the first
	 * Authentication-Results line of the head, which is the last one written: any other may have come with the letter.
	 *   - dmarc=fail: the owner of the sender's domain says that such a letter is not theirs;
	 *   - without a good DKIM signature: spf=fail (the owner allows no other servers), or both SPF and DKIM failed.
	 * A domain that has set up neither ("none") is taken as before: many small businesses have not. PURE.
	 */
	public static function refuted( $msg ) {
		foreach ( (array) ( $msg['internetMessageHeaders'] ?? array() ) as $h ) {
			if ( 'authentication-results' !== strtolower( trim( (string) ( $h['name'] ?? '' ) ) ) ) {
				continue;
			}
			$said = array();
			foreach ( array( 'dmarc', 'spf', 'dkim' ) as $k ) { // there can be more than one signature
				preg_match_all( '/(?:^|[\s;])' . $k . '\s*=\s*([a-z]+)/i', (string) preg_replace( '/\([^()]*\)/', ' ', (string) ( $h['value'] ?? '' ) ), $m );
				$said[ $k ] = array_map( 'strtolower', $m[1] );
			}
			if ( in_array( 'fail', $said['dmarc'], true ) ) {
				return 'dmarc=fail';
			}
			if ( in_array( 'pass', $said['dmarc'], true ) || in_array( 'pass', $said['dkim'], true ) ) {
				return '';
			}
			$spf  = $said['spf'][0] ?? '';
			$dkim = $said['dkim'][0] ?? '';
			return 'fail' === $spf || ( 'softfail' === $spf && in_array( $dkim, array( 'fail', 'permerror' ), true ) ) ? "spf={$spf}, dkim=" . ( '' !== $dkim ? $dkim : 'none' ) : '';
		}
		return '';
	}

	/** A line in the audit log. About a false sender ($as: the person named) administrators hear too, once a day for each person. */
	private static function note( $words, $as = null ) {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( $as ? (int) $as->ID : 0, 'zim_email_not_posted', $words, 'zdz-internal-messaging', array() );
		}
		$key = $as ? 'zim_answer_refuted_' . (int) $as->ID : '';
		if ( '' === $key || get_transient( $key ) || ! class_exists( 'ZDZ_Alert_Router' ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		foreach ( get_users( array( 'role__in' => array( 'administrator', 'zdz_owner', 'zdz_admin' ), 'fields' => 'ID', 'number' => 50 ) ) as $uid ) {
			ZDZ_Alert_Router::send( self::ALERT, (int) $uid, __( 'A false sender', 'zorderz' ), $words . ' ' . __( 'The email is still in the mailbox.', 'zorderz' ), array( 'plugin' => 'zdz-internal-messaging', 'sender_id' => (int) $uid ) );
		}
	}

	/** @param ZDZ_Alert_Router $router */
	public static function register_alert_type( $router ) {
		$router->register_type( self::ALERT, array(
			'label'            => __( 'A false sender', 'zorderz' ),
			'description'      => __( 'Somebody tried to answer a message by email in the name of one of the team.', 'zorderz' ),
			'default_channels' => array( 'in_app' ),
			'source_plugin'    => 'zdz-internal-messaging',
			'category'         => 'system',
		) );
	}

	/**
	 * Is the reply's sender the person the message was emailed to? Both addresses present and equal, ignoring case.
	 * The token proves routing only; this is what stops a forwarded email being posted as its recipient.
	 */
	public static function sender_is_recipient( $from_email, $recipient_email ) {
		$a = strtolower( trim( (string) $from_email ) );
		$b = strtolower( trim( (string) $recipient_email ) );
		return '' !== $a && '' !== $b && false !== strpos( $a, '@' ) && hash_equals( $b, $a );
	}

	// ──────────────────────────────────────────────────────────────
	//  Self-poll fallback (only when the vault mailbox is NOT active)
	// ──────────────────────────────────────────────────────────────

	/**
	 * Cron tick. Runs ONLY when the Knowledge Vault mailbox is inactive, so the
	 * two never read the same inbox at once. Claims ONLY <mailbox>+dm-* messages,
	 * leaving all other unread mail untouched (never marks it read, never files).
	 * What it leaves would stand in its way for good, since the mailbox gives ten letters at a time: so it reads on from
	 * where it was (ZKV_Mailbox::list_after() and pass()).
	 *
	 * The list of letters that were dealt with, and the lock, are the mailbox's, for both readers (ZKV_Mailbox::hold(),
	 * letter_begin(), letter_done()): an answer the other reader has posted is known here.
	 */
	public static function self_poll() {
		// Primary path owns the inbox whenever it's active — stand down.
		if ( ! class_exists( 'ZKV_Mailbox' ) || ZKV_Mailbox::is_active() || ! method_exists( 'ZKV_Mailbox', 'hold' ) ) {
			return;
		}
		if ( ! self::outbound_ready() ) {
			return; // mailbox not configured yet
		}

		// Throttle to ~5 minutes even though the schedule is 1-minute.
		$last = (int) get_option( self::SELF_POLL_TS_OPT, 0 );
		if ( $last && ( time() - $last ) < ( self::SELF_POLL_EVERY - 15 ) ) {
			return;
		}
		$token = ZKV_Mailbox::hold( 'messages' );
		if ( '' === $token ) {
			return; // the other reader, or an earlier look, is still at work
		}
		try {
			update_option( self::SELF_POLL_TS_OPT, time(), false );
			$place = (array) ( self::self_place()['place'] ?? array() );
			if ( empty( $place['at'] ) ) {
				// The first look by itself goes on where the last one of an earlier version was, a day back at most, or begins now; and an
				// hour before that. An older answer would stand in its conversation as if written today.
				$place = array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', min( time(), max( $last ? $last : time(), time() - DAY_IN_SECONDS ) ) - HOUR_IN_SECONDS ), 'ids' => array() );
			}
			$done = is_callable( array( 'ZKV_Mailbox', 'handled_to' ) ) ? ZKV_Mailbox::handled_to() - HOUR_IN_SECONDS : 0;
			if ( $done > (int) strtotime( (string) $place['at'] ) ) {
				$place = array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', $done ), 'ids' => array() );   // Email-In read it meanwhile, and the answers among it
			}
			$list  = ZKV_Mailbox::list_after( $place );
			if ( empty( $list['ok'] ) ) {
				return; // the time of the last good look stays: mailbox_is_read() counts from it
			}
			$looked = time();
			foreach ( (array) ( $list['messages'] ?? array() ) as $msg ) {
				if ( ! ZKV_Mailbox::keep( $token ) ) {
					return; // another reader has taken over
				}
				// ONLY claim DM replies. Leave everything else UNREAD for the vault (or a human).
				if ( '' !== (string) ( $msg['id'] ?? '' ) && self::message_is_dm_reply( $msg ) ) {
					self::take( $msg );
				}
				$place = ZKV_Mailbox::pass( $place, $msg );
				update_option( self::SELF_PLACE_OPT, array( 'place' => $place, 'at' => $looked ), false ); // after each: a look can be cut off
			}
			update_option( self::SELF_PLACE_OPT, array( 'place' => $place, 'at' => $looked ), false );
		} finally {
			ZKV_Mailbox::let_go( $token );
		}
	}

	/** One letter that is an answer: posted, or refused, once, and put away. */
	private static function take( $msg ) {
		$ok = true;
		if ( 'done' !== ZKV_Mailbox::letter_state( $msg ) ) {
			try {
				$r = ZKV_Mailbox::letter_begin( $msg, 'answer' ) ? self::handle_graph_message( $msg ) : self::handle_unfinished( $msg );
			} catch ( \Throwable $e ) { // one that breaks something does not hold up the others
				$r = self::fail( 'stopped with ' . get_class( $e ) );
			}
			ZKV_Mailbox::letter_done( $msg );
			$ok = ! empty( $r['ok'] );
		}
		ZKV_Mailbox::mark_read( (string) $msg['id'] );
		if ( ! $ok ) {
			ZKV_Mailbox::file_message( (string) $msg['id'], self::FOLDER_FAILED );
		}
	}

	/**
	 * An answer that a reader began and never finished: the server stopped. A message keeps the letter it came from, so
	 * the answer is either in the conversation (it is found there) or was never posted (it is posted now). A letter that
	 * stops the server a second time is given up, and the person is told.
	 *
	 * @return array{ok:bool,reason:string,message_id:int} as handle_graph_message()
	 */
	public static function handle_unfinished( $msg ) {
		$letter = self::letter( $msg );
		if ( '' === $letter ) {
			return self::handle_graph_message( $msg, true );
		}
		$key   = 'zim_letter_again_' . substr( $letter, 0, 32 );
		$again = (bool) get_transient( $key );
		set_transient( $key, 1, DAY_IN_SECONDS );
		return self::handle_graph_message( $msg, $again );
	}

	/** One name for the letter a message came from: its message id, hashed. '' when it has none. */
	private static function letter( $msg ) {
		$id = trim( (string) ( $msg['internetMessageId'] ?? '' ) );
		$id = '' !== $id ? $id : trim( (string) ( $msg['id'] ?? '' ) );
		return '' !== $id ? hash( 'sha256', $id ) : '';
	}

	/** How far self_poll() has read, and when it last could: [ place, at ]. */
	private static function self_place() {
		$p = get_option( self::SELF_PLACE_OPT, array() );
		return is_array( $p ) ? $p : array();
	}

	// ──────────────────────────────────────────────────────────────
	//  Graph message field helpers
	// ──────────────────────────────────────────────────────────────

	private static function from_email( $msg ) {
		foreach ( array( 'from', 'sender' ) as $k ) {
			if ( ! empty( $msg[ $k ]['emailAddress']['address'] ) ) {
				return sanitize_email( $msg[ $k ]['emailAddress']['address'] );
			}
		}
		return '';
	}

	private static function body_type( $msg ) {
		return strtolower( (string) ( $msg['body']['contentType'] ?? 'text' ) );
	}

	private static function raw_body_text( $msg ) {
		return (string) ( $msg['body']['content'] ?? '' );
	}

	/**
	 * Pull the token out of the recipient addresses (To + Cc). Looks for
	 * local-part of the form  {base}+{PLUS_TAG}{token} . Base is matched
	 * loosely (any local part) so a mail system that rewrites the base still
	 * routes as long as the +dm-<token> tag survives.
	 */
	public static function extract_token_from_recipients( $msg ) {
		$addresses = array();
		foreach ( array( 'toRecipients', 'ccRecipients' ) as $bucket ) {
			if ( ! empty( $msg[ $bucket ] ) && is_array( $msg[ $bucket ] ) ) {
				foreach ( $msg[ $bucket ] as $r ) {
					// Keep ORIGINAL case: an older email's token after "+dm-" is base64url
					// and case-sensitive. Only the tag match itself is case-insensitive.
					$a = (string) ( $r['emailAddress']['address'] ?? '' );
					if ( '' !== $a ) {
						$addresses[] = $a;
					}
				}
			}
		}

		$tag = '+' . self::PLUS_TAG; // "+dm-"
		foreach ( $addresses as $addr ) {
			$at    = strpos( $addr, '@' );
			$local = ( false === $at ) ? $addr : substr( $addr, 0, $at );
			// Case-insensitive search for the tag, case-preserving token extract.
			$pos = stripos( $local, $tag );
			if ( false !== $pos ) {
				$token = substr( $local, $pos + strlen( $tag ) );
				$token = self::sanitize_token( $token );
				if ( '' !== $token ) {
					return $token;
				}
			}
		}
		return '';
	}

	/** Pull the token out of an in-body marker [[zim-dm:TOKEN]] (html or text). */
	public static function extract_token_from_body( $body ) {
		if ( '' === (string) $body ) {
			return '';
		}
		$open  = preg_quote( self::BODY_MARKER_OPEN, '/' );
		$close = preg_quote( self::BODY_MARKER_CLOSE, '/' );
		// Body may be HTML with entities/tags between marker chars; decode first.
		$decoded = html_entity_decode( wp_strip_all_tags( (string) $body ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '/' . $open . '([A-Za-z0-9._\-]+)' . $close . '/', $decoded, $m ) ) {
			return self::sanitize_token( $m[1] );
		}
		// Fall back to scanning the raw body too (marker might sit inside a tag-free run).
		if ( preg_match( '/' . $open . '([A-Za-z0-9._\-]+)' . $close . '/', (string) $body, $m ) ) {
			return self::sanitize_token( $m[1] );
		}
		return '';
	}

	private static function sanitize_token( $token ) {
		$token = trim( (string) $token );
		if ( preg_match( self::TOKEN_SHAPE, strtolower( $token ) ) ) {
			return strtolower( $token );
		}
		// An older email's: base64url + a single '.' separator.
		if ( ! preg_match( '/^[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+$/', $token ) ) {
			return '';
		}
		return $token;
	}

	/** The person's own words of a reply (ZIM_Answer_Text), when the email it answers is not at hand. */
	public static function extract_reply_text( $body, $type ) {
		return ZIM_Answer_Text::read( (string) $body, (string) $type )['text'];
	}

	// ──────────────────────────────────────────────────────────────
	//  Small helpers
	// ──────────────────────────────────────────────────────────────

	private static function fail( $reason ) {
		self::log( 'DM reply dropped: ' . $reason );
		return array( 'ok' => false, 'reason' => $reason, 'message_id' => 0 );
	}

	private static function log( $msg ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZIM_Email_Reply: ' . $msg );
		}
	}
}
