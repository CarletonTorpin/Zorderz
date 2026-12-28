<?php
/**
 * ZKV_Mailbox - reads the Microsoft 365 mailbox that staff forward documents to (documents@example.com, say).
 *
 * Every five minutes WordPress signs in to Microsoft as an app (client credentials), reads the new letters in the Inbox,
 * and hands each to ZKV_Email_Ingest. This site only ever calls out: there is no webhook, no route, and nothing for a
 * visitor to reach.
 *
 * The Azure app needs the APPLICATION permission Mail.Read, with an administrator's consent, and no more. Mail.Send is not
 * needed: answers go out through wp_mail().
 *
 * WHICH LETTERS ARE NEW this site knows by itself (letters()): those it handled, and from when on it looks. Whether somebody
 * has opened a letter says nothing, but for the ones that came before the list began, or while this reader was off for a day
 * or longer. With Mail.ReadWrite a handled letter is also marked as read and moved to a folder. That is tidiness: nothing
 * may depend on it, because Mail.Read allows neither.
 *
 * NOTHING OLD IS FILED BY ITSELF. What lay unread in the Inbox before the list began is counted, and the settings page asks
 * an administrator (count_older(), answer_older()).
 *
 * A LETTER WITH TROUBLE HOLDS UP NOBODY. One that cannot be had whole just now waits: it is tried again after the new ones,
 * then once an hour, for a day. One over which the server stops is begun three times. Then the settings page says so.
 *
 * EACH LETTER ONCE. Messages reads the same mailbox while this reader is off, for the answers to its emails. Both keep one list
 * of the letters they handled (letter_begin(), letter_done()), and only one of them is at work at a time (hold()).
 *
 * CREDENTIALS. The Vault's own (the options below), or, when it has none, the Scheduler's Microsoft connection
 * (ZSCH_Settings), so that one Azure app can serve the whole site. The secret is in an option of its own, is not
 * autoloaded, and never leaves the server.
 *
 * Not set up, or switched off: nothing happens. While Microsoft cannot be reached, mail waits for the next time.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Mailbox {

	const TOKEN_URL_TMPL = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';
	const GRAPH_BASE     = 'https://graph.microsoft.com/v1.0';
	const SCOPE          = 'https://graph.microsoft.com/.default';

	const OPT_CONFIG = 'zkv_mail_config'; // mailbox, tenant_id, client_id, enabled
	const OPT_SECRET = 'zkv_mail_secret'; // client secret (isolated, non-autoloaded)
	const OPT_TOKEN  = 'zkv_mail_token';  // cached app-only bearer + expiry + cred fingerprint
	const OPT_STATE  = 'zkv_mail_state';  // folder ids, last-poll summary, what could not be taken in
	const OPT_LETTERS = 'zkv_mail_letters'; // the letters that were handled, by mailbox (letters())
	const OPT_OLDER  = 'zkv_mail_older';  // unread letters from before the list began. Only a look writes it
	const OPT_ANSWER = 'zkv_mail_older_answer'; // what an administrator said about them. Only the settings page writes it
	const OPT_HOLD   = 'zkv_mail_hold';   // which reader is at work, and until when

	const CRON_HOOK     = 'zkv_mail_poll_event';
	const CRON_SCHEDULE = 'zkv_five_min';
	const BATCH_SIZE    = 10;   // messages read each time
	const MAX_LETTERS   = 1000; // how many handled messages are remembered, so that none is filed twice
	const MAX_OLDER     = 500;  // how many older ones are counted at a time
	const MAX_DONE      = 5000; // so many handled older ones: then they are not counted again
	const MAX_TRIES     = 3;    // how often a message is begun over which the server stops; then it is given up, and said
	const WAIT_S        = 86400; // how long a message waits that Microsoft does not give whole...
	const WAIT_TRIES    = 5;    // ...and how often it is asked for at least: a day without Microsoft is none
	const HOLD_S        = 240;  // how long a reader may be silent over one message before the other one takes over
	const HOST_S        = 55;   // every request to Microsoft is over so long after our own began: many servers end it after sixty
	const DAYS_BACK     = 30;   // how late a message may turn up in the Inbox: somebody takes it out of Junk, and it keeps its time
	const LIST_SIZE     = 500;  // rows on one page of the list; they carry no words
	const LIST_PAGES    = 5;
	const LOGO_BYTES    = 51200; // a picture inside the text that is smaller is taken for the logo of a signature
	const HEAD          = 'id,subject,from,sender,toRecipients,ccRecipients,receivedDateTime,internetMessageId,hasAttachments,internetMessageHeaders'; // the headers: an out-of-office message says there what it is
	const FIELDS        = self::HEAD . ',body';

	// Mailbox folders we file messages into after handling.
	const FOLDER_PROCESSED = 'Vault Processed';
	const FOLDER_REJECTED  = 'Vault Rejected';
	const FOLDER_FAILED    = 'Vault Failed';

	/** @var int while a look runs: when it must be done with Microsoft (Unix time); 0: no such limit */
	private static $until = 0;

	// ── Boot / cron wiring ─────────────────────────────────────────

	public static function boot() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'poll' ) );
	}

	public static function register_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 300,
				// Not translated: cron_schedules can run before the translations are loaded.
				'display'  => 'Every 5 Minutes (Zorderz Knowledge Vault mail)',
			);
		}
		return $schedules;
	}

	/**
	 * Read the mailbox on a schedule while the switch is on, and only then.
	 * Runs on init.
	 */
	public static function maybe_schedule() {
		$active    = self::is_active();
		$scheduled = wp_next_scheduled( self::CRON_HOOK );

		if ( $active && ! $scheduled ) {
			wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
		} elseif ( ! $active && $scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	// ── Settings ───────────────────────────────────────────────────

	/**
	 * The Vault's own settings, without the secret.
	 *
	 * @return array{mailbox:string,tenant_id:string,client_id:string,enabled:bool}
	 */
	public static function get_config() {
		$cfg = get_option( self::OPT_CONFIG, array() );
		if ( ! is_array( $cfg ) ) { $cfg = array(); }
		return wp_parse_args( $cfg, array(
			'mailbox'   => '',
			'tenant_id' => '',
			'client_id' => '',
			'enabled'   => false,
		) );
	}

	public static function update_config( array $patch ) {
		$cfg = self::get_config();
		$was = $cfg;
		foreach ( array( 'mailbox', 'tenant_id', 'client_id', 'enabled' ) as $k ) {
			if ( array_key_exists( $k, $patch ) ) {
				if ( 'enabled' === $k ) {
					$cfg[ $k ] = (bool) $patch[ $k ];
				} elseif ( 'mailbox' === $k ) {
					$cfg[ $k ] = sanitize_email( (string) $patch[ $k ] );
				} else {
					$cfg[ $k ] = sanitize_text_field( (string) $patch[ $k ] );
				}
			}
		}
		update_option( self::OPT_CONFIG, $cfg );
		if ( strtolower( (string) $was['mailbox'] ) !== strtolower( (string) $cfg['mailbox'] ) || (bool) $was['enabled'] !== (bool) $cfg['enabled'] ) {
			self::switched( strtolower( (string) $was['mailbox'] ), ! empty( $was['enabled'] ), strtolower( (string) $cfg['mailbox'] ), ! empty( $cfg['enabled'] ) );
		}
	}

	/**
	 * Somebody switched the reader off or on, or gave it another mailbox. It is written down when a mailbox stopped being read, and
	 * when a new one began. (A reader that cannot look, because Microsoft or this site's background jobs stand still, was never
	 * switched off: everything that comes in meanwhile is filed afterwards.)
	 */
	private static function switched( string $old, bool $was_on, string $box, bool $on ): void {
		$all = self::fresh( self::OPT_LETTERS );
		if ( $was_on && '' !== $old && ( $old !== $box || ! $on ) && is_array( $all[ $old ] ?? null ) && empty( $all[ $old ]['away'] ) ) {
			$all[ $old ]['away'] = time();
			update_option( self::OPT_LETTERS, $all, false );
		}
		if ( $on && '' !== $box && ( ! $was_on || $old !== $box ) ) { self::update_state( array( 'on_at' => time() ) ); }
	}

	public static function set_secret( $secret ) {
		if ( '' === (string) $secret ) {
			delete_option( self::OPT_SECRET );
			return;
		}
		update_option( self::OPT_SECRET, (string) $secret, false );
	}

	public static function get_secret() {
		return (string) get_option( self::OPT_SECRET, '' );
	}

	public static function has_secret() {
		return '' !== self::get_secret();
	}

	/**
	 * The credentials used: the Vault's own, else the Scheduler's Microsoft connection.
	 *
	 * @return array{tenant_id:string,client_id:string,secret:string,source:string}
	 */
	public static function effective_credentials() {
		$cfg = self::get_config();
		if ( ! empty( $cfg['tenant_id'] ) && ! empty( $cfg['client_id'] ) && self::has_secret() ) {
			return array(
				'tenant_id' => $cfg['tenant_id'],
				'client_id' => $cfg['client_id'],
				'secret'    => self::get_secret(),
				'source'    => 'vault',
			);
		}
		// The Scheduler's connection.
		if ( class_exists( 'ZSCH_Settings' ) && is_callable( array( 'ZSCH_Settings', 'get_config' ) ) && is_callable( array( 'ZSCH_Settings', 'get_secret' ) ) ) {
			$s_cfg    = (array) ZSCH_Settings::get_config();
			$s_secret = (string) ZSCH_Settings::get_secret();
			if ( ! empty( $s_cfg['tenant_id'] ) && ! empty( $s_cfg['client_id'] ) && '' !== $s_secret ) {
				return array(
					'tenant_id' => $s_cfg['tenant_id'],
					'client_id' => $s_cfg['client_id'],
					'secret'    => $s_secret,
					'source'    => 'scheduler',
				);
			}
		}
		return array( 'tenant_id' => '', 'client_id' => '', 'secret' => '', 'source' => 'none' );
	}

	/** Configured = mailbox address + usable credentials (own or scheduler). */
	public static function is_configured() {
		$cfg   = self::get_config();
		$creds = self::effective_credentials();
		return ! empty( $cfg['mailbox'] ) && 'none' !== $creds['source'];
	}

	/** Active = configured AND the enable switch is on. */
	public static function is_active() {
		$cfg = self::get_config();
		return ! empty( $cfg['enabled'] ) && self::is_configured();
	}

	// ── State (folder ids, last-poll summary) ─────────────────────

	public static function get_state() {
		$s = get_option( self::OPT_STATE, array() );
		if ( ! is_array( $s ) ) { $s = array(); }
		// Folders, troubles, and the last good look belong to one mailbox: another address begins anew.
		$box = self::box();
		if ( isset( $s['box'] ) && $box !== $s['box'] ) {
			unset( $s['folders'], $s['ok_at'], $s['refused'], $s['troubles'], $s['last_poll'], $s['last_result'], $s['on_at'] );
		}
		unset( $s['place'], $s['back'] );
		return array_merge( array(
			'folders'   => array(),   // display name → Graph folder id
			'on_at'     => 0,         // when somebody switched the reader on for this mailbox (unix time)
			'ok_at'     => 0,         // when the last look went through to its end (unix time)
			'last_poll' => '',
			'last_result' => '',      // never empty after a look: an empty one is what a reader that stands still leaves
			'refused'   => 0,         // when Microsoft last said no to marking a letter as read (unix time)
			'troubles'  => array(),   // the last letters that could not be taken in: [ noted, an answer?, received, why ]
		), $s, array( 'box' => $box ) );
	}

	/** The mailbox that is read, as the lists here are called. */
	private static function box(): string {
		return strtolower( (string) self::get_config()['mailbox'] );
	}

	private static function update_state( array $patch ) {
		$s = array_merge( self::get_state(), $patch );
		if ( null !== get_option( self::OPT_LETTERS, null ) ) { unset( $s['seen_ids'], $s['trying'] ); }   // they are in the one list now
		update_option( self::OPT_STATE, $s, false );
	}

	/**
	 * Is the mailbox really being read? Set up and switched on, and the last look went through to its end less than an hour
	 * ago. For an app that wants to promise somebody that their answer arrives.
	 */
	public static function is_reading(): bool {
		if ( ! self::is_active() ) { return false; }
		$s   = self::get_state();
		$age = time() - (int) $s['ok_at'];
		return $age >= 0 && $age < HOUR_IN_SECONDS && 0 !== strpos( (string) $s['last_result'], 'ERROR' );
	}

	// ── The place: where a reader that cannot mark a letter goes on ──

	/** One name for a message that does not change when it is read again. */
	private static function name_of( array $msg ): string {
		return (string) ( $msg['internetMessageId'] ?? '' ) ?: (string) ( $msg['id'] ?? '' );
	}

	/**
	 * A reader is done with this message: the place it goes on from. { at: when that message arrived, ids: the messages of that
	 * same second it is done with }. PURE: whoever reads keeps it.
	 */
	public static function pass( array $place, array $msg ): array {
		$at    = strtotime( (string) ( $msg['receivedDateTime'] ?? '' ) );
		$at    = $at ? gmdate( 'Y-m-d\TH:i:s\Z', $at ) : '';
		$place = self::a_place( $place );
		if ( '' === $at || $at < $place['at'] ) { return $place; }
		$ids   = $at === $place['at'] ? $place['ids'] : array();
		$ids[] = self::name_of( $msg );
		return array( 'at' => $at, 'ids' => array_values( array_unique( $ids ) ) );
	}

	/** What is kept of a place, checked: it goes into a question to Microsoft. */
	private static function a_place( $place ): array {
		$at = is_array( $place ) && preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) ( $place['at'] ?? '' ) ) ? (string) $place['at'] : '';
		return array( 'at' => $at, 'ids' => '' !== $at && is_array( $place['ids'] ?? null ) ? array_map( 'strval', $place['ids'] ) : array() );
	}

	// ── One reader at a time ───────────────────────────────────────

	/** An option as the database has it now: the other reader may have written it since this request began. */
	private static function fresh( string $option ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( $option, null );
	}

	private static function held(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPT_HOLD ) );
	}

	/**
	 * Take the mailbox for one look. A reader that said nothing for HOLD_S (keep()) was stopped, and its place is free.
	 *
	 * @param string $who 'vault' or 'messages'.
	 * @return string a token for keep() and let_go(); '' while another look is under way.
	 */
	public static function hold( string $who ): string {
		global $wpdb;
		$token = preg_replace( '/[^a-z]/', '', strtolower( $who ) ) . '-' . wp_generate_password( 20, false );
		$value = $token . '|' . ( time() + self::HOLD_S );
		$mine  = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPT_HOLD, $value ) );
		if ( 1 !== (int) $mine ) {
			$old   = self::held();
			$until = (int) substr( (string) strrchr( '|' . $old, '|' ), 1 );
			if ( $until > time() && $until <= time() + self::HOLD_S + 60 ) { return ''; }   // (later than that: the clock was put back)
			$mine = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPT_HOLD, $old ) );
		}
		if ( 1 !== (int) $mine ) { return ''; }
		self::fresh( self::OPT_STATE );
		return $token;
	}

	/** Still at it: to be called before every letter. False: another reader has taken over, and this one stops at once. */
	public static function keep( string $token ): bool {
		global $wpdb;
		$old = self::held();
		$new = $token . '|' . ( time() + self::HOLD_S );
		if ( '' === $token || 0 !== strpos( $old, $token . '|' ) ) { return false; }
		return $old === $new || 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new, self::OPT_HOLD, $old ) );
	}

	/** The look is over. */
	public static function let_go( string $token ): void {
		global $wpdb;
		if ( '' !== $token ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", self::OPT_HOLD, $wpdb->esc_like( $token . '|' ) . '%' ) );
		}
	}

	// ── The letters that were handled, by whichever reader ─────────

	/**
	 * This mailbox's list.
	 *   l       one entry a letter: "d<received>" when somebody is done with it, and the sign of the folder it belongs in, else {
	 *             id   where it is; its key is its Message-ID, for the id changes when it is moved
	 *             t    when it was received
	 *             k    what it was begun as
	 *             n    how often it was begun; p: opened just now, and not yet begun
	 *             w    how often it had to wait, s: since when, x: when it is tried again
	 *             g    it was Microsoft that did not give the letter itself
	 *             o    it is one of the older ones
	 *             f    its files that are stored already (letter_file()) }
	 *   floor   nothing received up to here is looked at again: letters from before may have been forgotten
	 *   start   where the list begins; older letters: count_older()
	 *   began   since when it is kept: of letters from before, an opened one was somebody's own business
	 *   newest  when the newest letter was received that this reader is done with
	 *   had     when Microsoft last gave a letter
	 *   blind   when a letter was given up that Microsoft had never given
	 *   away    since when somebody has switched this reader off, or to another mailbox; 0 while it is on
	 */
	private static function letters(): array {
		$all  = self::fresh( self::OPT_LETTERS );
		$mine = is_array( $all ) ? ( $all[ self::box() ] ?? array() ) : null;
		if ( null === $mine ) {
			// The first time: what each reader remembered by itself before there was one list.
			$s    = get_option( self::OPT_STATE, array() );
			$had  = array_merge( (array) ( is_array( $s ) ? ( $s['seen_ids'] ?? array() ) : array() ), (array) get_option( 'zim_email_reply_self_seen', array() ) );
			$mine = array( 'l' => array() );
			foreach ( array_filter( $had, 'is_string' ) as $id ) { $mine['l'][ self::key_of( $id ) ] = 'd' . time(); }
		}
		$out = array( 'l' => is_array( $mine['l'] ?? null ) ? $mine['l'] : array() );
		foreach ( array( 'floor', 'start', 'began', 'newest', 'had', 'blind', 'away' ) as $k ) { $out[ $k ] = (int) ( $mine[ $k ] ?? 0 ); }
		return $out;
	}

	/** What a letter is known by, in this list and in the documents it made (their column 'letter'); '' when it has no name. */
	public static function letter_key( array $msg ): string {
		return '' !== self::name_of( $msg ) ? self::key_of( self::name_of( $msg ) ) : '';
	}

	private static function key_of( string $name ): string {
		return substr( md5( $name ), 0, 16 );
	}

	private static function received( array $msg ): int {
		return (int) strtotime( (string) ( $msg['receivedDateTime'] ?? '' ) );
	}

	private static function keep_letters( array $mine ): void {
		$over = count( $mine['l'] ) - self::MAX_LETTERS;
		if ( $over > 0 ) {
			// The oldest go, and it is kept how far back the list still knows them all.
			$at = array_map( static function ( $e ) { return is_string( $e ) ? (int) substr( $e, 1 ) : PHP_INT_MAX; }, $mine['l'] );
			asort( $at );
			foreach ( array_slice( $at, 0, $over, true ) as $k => $t ) {
				unset( $mine['l'][ $k ] );
				$mine['floor'] = max( $mine['floor'], min( $t, time() ) );
			}
		}
		$all = get_option( self::OPT_LETTERS, array() );
		$box = self::box();
		$all = is_array( $all ) ? $all : array();
		unset( $all[ $box ] );
		update_option( self::OPT_LETTERS, array_slice( $all, -2, null, true ) + array( $box => $mine ), false );   // and those of two mailboxes read before
	}

	/** Write one letter's entry into the list; null takes it out. */
	private static function note_letter( string $key, $entry ): void {
		$mine = self::letters();
		if ( null === $entry ) { unset( $mine['l'][ $key ] ); } else { $mine['l'][ $key ] = $entry; }
		self::keep_letters( $mine );
	}

	private static function entry_of( array $msg ) {
		return self::letters()['l'][ self::key_of( self::name_of( $msg ) ) ] ?? null;
	}

	/** What is known of a letter: '' nothing, 'begun' a reader began and never finished, 'done'. */
	public static function letter_state( array $msg ): string {
		$e = self::entry_of( $msg );
		return null === $e ? '' : ( is_string( $e ) ? 'done' : 'begun' );
	}

	/**
	 * A reader begins with a letter: noted before anything is done with it, so that a server that stops meanwhile leaves a trace.
	 * An answer that was begun and never finished may have been posted: it is not begun again. A document is, a few times: the
	 * second time its file and its text are known (ZKV_Email_Ingest).
	 *
	 * @param string $kind 'answer' (to a message), 'document', or 'other'.
	 * @return bool may this reader act on it?
	 */
	public static function letter_begin( array $msg, string $kind ): bool {
		if ( '' === self::name_of( $msg ) ) { return false; }
		$mine = self::letters();
		$e    = $mine['l'][ self::key_of( self::name_of( $msg ) ) ] ?? null;
		if ( is_string( $e ) ) { return false; }
		$at = self::received( $msg );
		if ( 'answer' === $kind && ( 'answer' === ( $e['k'] ?? '' ) || ( ! $e && $at > 0 && $at <= $mine['floor'] ) ) ) { return false; }
		$e = (array) $e + array( 'id' => (string) ( $msg['id'] ?? '' ), 't' => $at, 'n' => 0, 'w' => 0, 's' => time(), 'x' => 0 );
		if ( empty( $e['p'] ) ) {   // else take() has counted it
			if ( $e['n'] >= self::MAX_TRIES ) { return false; }
			$e['n']++;
		}
		unset( $e['p'] );
		self::note_letter( self::key_of( self::name_of( $msg ) ), array( 'k' => $kind ) + $e );
		return true;
	}

	/** A reader is done with a letter, however that went: it is never acted on again. */
	public static function letter_done( array $msg ): void {
		if ( '' !== self::name_of( $msg ) ) { self::note_letter( self::key_of( self::name_of( $msg ) ), 'd' . ( self::received( $msg ) ?: time() ) ); }
	}

	/**
	 * The files of a letter that were stored before it was finished, each by its own mark (ZKV_Email_Ingest): they need not be
	 * fetched again. So a letter with many large ones comes in over several looks. With $what, one more of them.
	 */
	public static function letter_file( array $msg, string $file = '', array $what = array() ): array {
		$e = self::entry_of( $msg );
		$f = is_array( $e ) ? (array) ( $e['f'] ?? array() ) : array();
		if ( '' !== $file && is_array( $e ) ) {
			$f[ $file ] = $what;
			self::note_letter( self::key_of( self::name_of( $msg ) ), array( 'f' => $f ) + $e );
		}
		return $f;
	}

	// ── Token (client credentials, cached, fingerprinted) ─────────

	/**
	 * Sign in, or use the token already there. It is kept with a mark of the credentials it was made with, so changing them
	 * makes a new one at once.
	 *
	 * @return string|WP_Error
	 */
	public static function get_token() {
		$creds = self::effective_credentials();
		if ( 'none' === $creds['source'] ) {
			return new WP_Error( 'zkv_mail_unconfigured', 'Email-in is not configured (missing tenant/client/secret).' );
		}
		$fingerprint = md5( $creds['tenant_id'] . '|' . $creds['client_id'] . '|' . md5( $creds['secret'] ) );

		$cached = get_option( self::OPT_TOKEN, null );
		if ( is_array( $cached )
			&& ! empty( $cached['access_token'] )
			&& ! empty( $cached['expires_at'] )
			&& $cached['expires_at'] > time()
			&& ( $cached['fingerprint'] ?? '' ) === $fingerprint ) {
			return $cached['access_token'];
		}

		$url  = sprintf( self::TOKEN_URL_TMPL, rawurlencode( $creds['tenant_id'] ) );
		$resp = wp_remote_post( $url, array(
			'timeout' => self::time_for( 20 ),
			'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			'body'    => array(
				'client_id'     => $creds['client_id'],
				'client_secret' => $creds['secret'],
				'grant_type'    => 'client_credentials',
				'scope'         => self::SCOPE,
			),
		) );

		if ( is_wp_error( $resp ) ) { return $resp; }
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $code < 200 || $code >= 300 || empty( $json['access_token'] ) ) {
			$desc = is_array( $json ) ? ( $json['error_description'] ?? $json['error'] ?? 'unknown' ) : 'unknown';
			self::log( 'token error HTTP ' . $code . ': ' . ( is_string( $desc ) ? $desc : wp_json_encode( $desc ) ) );
			return new WP_Error( 'zkv_mail_token', 'Could not authenticate with Microsoft 365 (HTTP ' . $code . ').' );
		}

		update_option( self::OPT_TOKEN, array(
			'access_token' => (string) $json['access_token'],
			// Refresh 5 minutes early to avoid edge expiry mid-poll.
			'expires_at'   => time() + max( 60, (int) ( $json['expires_in'] ?? 3600 ) - 300 ),
			'fingerprint'  => $fingerprint,
		), false );

		return (string) $json['access_token'];
	}

	// ── Low-level Graph request helper ─────────────────────────────

	/** How many seconds a request may take: $most, or what is left of the look; 0 when that is too little to begin one. */
	private static function time_for( int $most ): int {
		$left = self::$until ? self::$until - time() : $most;
		return $left < 5 ? 0 : min( $most, $left );
	}

	/**
	 * Perform a Graph call against the configured mailbox's user node.
	 *
	 * @param string      $method  GET|POST|PATCH
	 * @param string      $path    Path under /users/{mailbox}, starting with '/'; or the whole address of a list's next page.
	 * @param array|null  $body    JSON body for POST/PATCH.
	 * @param bool        $raw     true → return raw body string instead of decoded JSON.
	 * @return array{ok:bool,code:int,data:mixed,error:string}
	 */
	private static function request( $method, $path, $body = null, $raw = false ) {
		$late  = array( 'ok' => false, 'code' => 0, 'data' => null, 'error' => __( 'No time was left in this look.', 'zorderz' ) );
		if ( ! self::time_for( 30 ) ) { return $late; }
		$cfg   = self::get_config();
		$token = self::get_token();
		if ( is_wp_error( $token ) ) {
			return array( 'ok' => false, 'code' => 0, 'data' => null, 'error' => $token->get_error_message() );
		}
		if ( ! self::time_for( 30 ) ) { return $late; }

		// The next page of a list has an address of its own, which Microsoft hands out whole. The sign-in goes to no other server.
		$url  = 0 === strpos( $path, self::GRAPH_BASE . '/' ) ? $path : self::GRAPH_BASE . '/users/' . rawurlencode( $cfg['mailbox'] ) . $path;
		$args = array(
			'method'  => $method,
			'timeout' => self::time_for( 30 ),
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode( $body );
		}

		$resp = wp_remote_request( $url, $args );
		if ( is_wp_error( $resp ) ) {
			return array( 'ok' => false, 'code' => 0, 'data' => null, 'error' => $resp->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body_raw = wp_remote_retrieve_body( $resp );

		// One-shot recovery from a token revoked/expired server-side.
		if ( 401 === $code ) {
			delete_option( self::OPT_TOKEN );
			$token = self::time_for( 20 ) ? self::get_token() : new WP_Error( 'zkv_mail_late', '' );
			if ( ! is_wp_error( $token ) && self::time_for( 30 ) ) {
				$args['headers']['Authorization'] = 'Bearer ' . $token;
				$args['timeout']                  = self::time_for( 30 );
				$resp = wp_remote_request( $url, $args );
				if ( ! is_wp_error( $resp ) ) {
					$code     = (int) wp_remote_retrieve_response_code( $resp );
					$body_raw = wp_remote_retrieve_body( $resp );
				}
			}
		}

		if ( $code < 200 || $code >= 300 ) {
			$json = json_decode( $body_raw, true );
			$msg  = is_array( $json ) && isset( $json['error']['message'] ) ? $json['error']['message'] : ( 'HTTP ' . $code );
			return array( 'ok' => false, 'code' => $code, 'data' => $json, 'error' => $msg );
		}

		return array(
			'ok'    => true,
			'code'  => $code,
			'data'  => $raw ? $body_raw : json_decode( $body_raw, true ),
			'error' => '',
		);
	}

	// ── Mailbox operations ─────────────────────────────────────────

	/** List unread Inbox messages, oldest first, bounded batch. */
	public static function list_unread() {
		return self::list_after( array() );
	}

	/**
	 * The oldest messages of the Inbox that a reader is not done with (pass()), at most BATCH_SIZE of them, whether somebody has
	 * opened them or not. An empty place: the unread ones, from the beginning. For Messages, which reads the mailbox while this
	 * reader is off.
	 */
	public static function list_after( array $place ) {
		$place = self::a_place( $place );
		// Microsoft wants what $orderby names to come first in $filter too: hence the first test, true of any letter at first.
		$path = '/mailFolders/inbox/messages?' . http_build_query( array(
			'$filter'  => 'receivedDateTime ge ' . ( $place['at'] ?: '1970-01-01T00:00:00Z and isRead eq false' ),
			'$top'     => min( 1000, self::BATCH_SIZE + count( $place['ids'] ) ),   // those of the last second it is done with come along
			'$orderby' => 'receivedDateTime asc',
			// The addresses it was sent to tell Messages which conversation an answer belongs to (<mailbox>+dm-<token>@...).
			'$select'  => self::FIELDS,
		) );
		$r = self::request( 'GET', $path );
		if ( ! $r['ok'] ) { return $r; }
		$got = ( is_array( $r['data'] ) && ! empty( $r['data']['value'] ) ) ? (array) $r['data']['value'] : array();
		$new = array_filter( $got, static function ( $m ) use ( $place ) { return is_array( $m ) && ! in_array( self::name_of( $m ), $place['ids'], true ); } );
		$r['messages'] = array_slice( array_values( $new ), 0, self::BATCH_SIZE );
		return $r;
	}

	/**
	 * Up to when this mailbox's letters are handled, as Email-In left it (unix time; 0: it never read it). Messages goes on from
	 * there when it reads alone.
	 */
	public static function handled_to(): int {
		$mine = self::letters();
		$at   = max( $mine['newest'], $mine['floor'] );
		foreach ( $mine['l'] as $e ) { $at = is_array( $e ) && empty( $e['o'] ) && ! empty( $e['t'] ) ? min( $at, (int) $e['t'] - 1 ) : $at; }
		return $mine['start'] ? max( 0, min( $at, time() ) ) : 0;
	}

	/**
	 * What came with a message, without its content.
	 *
	 * What is no file (an email inside the email, a link) stands in the list with the reason, 'no_file', for whoever sent it. The
	 * mark "inside the text" says little: some mail programs give it to every photo and PDF that somebody attached. So only a
	 * small picture that carries it is passed over: the logo of a signature. The other pictures inside the text stand at the
	 * end, for only so many files of an email are taken, and a signed offer goes before the photos around it.
	 *
	 * @return array[]|null null when Microsoft did not say: that is not "none".
	 */
	public static function list_attachments( $message_id ) {
		$next = '/messages/' . rawurlencode( $message_id ) . '/attachments?' . http_build_query( array(
			'$select' => 'id,name,contentType,size,isInline',
		) );
		$all = array();
		for ( $page = 0; '' !== $next && $page < self::LIST_PAGES; $page++ ) {
			$r = self::request( 'GET', $next );
			if ( ! $r['ok'] || ! is_array( $r['data']['value'] ?? null ) ) { return null; }
			$all  = array_merge( $all, $r['data']['value'] );
			$next = (string) ( $r['data']['@odata.nextLink'] ?? '' );
		}
		$out    = array();
		$inside = array();
		foreach ( array_filter( $all, 'is_array' ) as $att ) {
			$type   = (string) ( $att['@odata.type'] ?? '' );
			$inline = ! empty( $att['isInline'] );
			$row    = array(
				'id'          => (string) ( $att['id'] ?? '' ),
				'name'        => (string) ( $att['name'] ?? '' ) ?: 'attachment',
				'contentType' => (string) ( $att['contentType'] ?? '' ),
				'size'        => (int) ( $att['size'] ?? 0 ),
			);
			if ( '#microsoft.graph.fileAttachment' !== $type ) {
				$row['no_file'] = '#microsoft.graph.itemAttachment' === $type ? __( 'an email inside the email: forward it by itself', 'zorderz' ) : __( 'a link, not a file', 'zorderz' );
			} elseif ( preg_match( '~^image/(png|jpeg)$~i', $row['contentType'], $m ) && false === strpos( $row['name'], '.' ) ) {
				$inline       = true;   // a picture inside the text is not always marked, but its name has no ending then
				$row['name'] .= '.' . strtolower( $m[1] );
			}
			$file    = empty( $row['no_file'] );
			$picture = $file && $inline && preg_match( '~^image/|\.(png|jpe?g|gif|bmp|webp|heic|svg)$~i', $row['contentType'] . ' ' . $row['name'] );
			// A part of the message without a name: a mail program made a file of it (the words behind a photo), nobody attached it.
			$scrap   = $file && preg_match( '~^ATT\d+\.(html?|bin|dat|c' . ( $inline ? '|txt' : '' ) . ')$~i', $row['name'] );
			if ( $row['size'] < self::LOGO_BYTES && ( $picture || $scrap ) ) { continue; }
			if ( $picture ) { $inside[] = $row; } else { $out[] = $row; }
		}
		return array_merge( $out, $inside );
	}

	/** Fetch one attachment's raw bytes via /$value (works at any size we allow); null when they did not come. */
	public static function attachment_bytes( $message_id, $attachment_id ) {
		$path = '/messages/' . rawurlencode( $message_id ) . '/attachments/' . rawurlencode( $attachment_id ) . '/$value';
		$r    = self::request( 'GET', $path, null, true );
		return $r['ok'] ? (string) $r['data'] : null;
	}

	/** Mark a message read. It needs Mail.ReadWrite, as moving it does (put_away()). */
	public static function mark_read( $message_id ) {
		return self::request( 'PATCH', '/messages/' . rawurlencode( $message_id ), array( 'isRead' => true ) );
	}

	/**
	 * Move a message to one of our outcome folders (created on demand).
	 * Non-fatal on failure: a letter that was handled is remembered.
	 */
	public static function file_message( $message_id, $folder_name ) {
		$folder_id = self::ensure_folder( $folder_name );
		if ( '' === $folder_id ) { return false; }
		$r = self::request( 'POST', '/messages/' . rawurlencode( $message_id ) . '/move', array( 'destinationId' => $folder_id ) );
		if ( ! $r['ok'] && 404 === $r['code'] ) {
			// Folder was deleted since we cached its id — re-ensure once and retry.
			self::forget_folder( $folder_name );
			$folder_id = self::ensure_folder( $folder_name );
			if ( '' !== $folder_id ) {
				$r = self::request( 'POST', '/messages/' . rawurlencode( $message_id ) . '/move', array( 'destinationId' => $folder_id ) );
			}
		}
		return ! empty( $r['ok'] );
	}

	/** Find-or-create a top-level mail folder by display name; cache its id. */
	private static function ensure_folder( $name ) {
		$state = self::get_state();
		if ( ! empty( $state['folders'][ $name ] ) ) {
			return (string) $state['folders'][ $name ];
		}

		// Look it up (displayName filter needs escaped single quotes).
		$safe = str_replace( "'", "''", $name );
		$r = self::request( 'GET', '/mailFolders?' . http_build_query( array(
			'$filter' => "displayName eq '" . $safe . "'",
			'$select' => 'id,displayName',
		) ) );
		$id = '';
		if ( $r['ok'] && ! empty( $r['data']['value'][0]['id'] ) ) {
			$id = (string) $r['data']['value'][0]['id'];
		} else {
			$c = self::request( 'POST', '/mailFolders', array( 'displayName' => $name ) );
			if ( $c['ok'] && ! empty( $c['data']['id'] ) ) {
				$id = (string) $c['data']['id'];
			}
		}

		if ( '' !== $id ) {
			$state = self::get_state();
			$state['folders'][ $name ] = $id;
			self::update_state( array( 'folders' => $state['folders'] ) );
		}
		return $id;
	}

	private static function forget_folder( $name ) {
		$state = self::get_state();
		unset( $state['folders'][ $name ] );
		self::update_state( array( 'folders' => $state['folders'] ) );
	}

	// ── Which letters are new ──────────────────────────────────────

	private static function iso( int $time ): string { return gmdate( 'Y-m-d\TH:i:s\Z', $time ); }

	/**
	 * This mailbox's list, begun with the first look. It starts when somebody switched the reader on, or where the last look of an
	 * earlier version left off, a day back at most, or now; and an hour before that. When the reader was off for a day or longer,
	 * what somebody opened in that time was their own business. Both are counted to the switching on, not to the first look that
	 * Microsoft answers: what came in between is filed, opened or not.
	 */
	private static function begin(): array {
		$mine = self::letters();
		$on   = (int) self::get_state()['on_at'];
		if ( ! $mine['start'] ) {
			$last          = (string) self::get_state()['last_poll'];   // of an earlier version only while nobody has switched this one on: a look that failed writes it too
			$last          = '' !== $last ? max( time() - DAY_IN_SECONDS, (int) strtotime( get_gmt_from_date( $last ) . ' UTC' ) ) : 0;
			$mine['start'] = min( time(), $on ?: ( $last ?: time() ) ) - HOUR_IN_SECONDS;
			$mine['began'] = min( time(), $on ?: time() );
		} elseif ( $mine['away'] ) {
			$on            = self::is_active() ? min( time(), max( $mine['away'], $on ) ) : time();
			$mine['began'] = $on - $mine['away'] > DAY_IN_SECONDS ? $on : $mine['began'];
		}
		if ( self::is_active() ) { $mine['away'] = 0; }   // else somebody only pressed "Check Mailbox Now"
		return $mine;
	}

	/** One row of a list of letters, or null. */
	private static function row( $m ): ?array {
		$at = is_array( $m ) ? self::received( $m ) : 0;
		if ( ! $at || '' === (string) ( $m['id'] ?? '' ) ) { return null; }
		return array(
			'id'   => (string) $m['id'],
			'key'  => self::key_of( self::name_of( $m ) ),
			'at'   => $at,
			'read' => ! empty( $m['isRead'] ),
		);
	}

	/**
	 * The letters nobody has handled, oldest first; at most one more than a look takes (then there are more). Those that were
	 * handled and still lie there unread: 'left'. And where each of the others is now: 'at', key → id.
	 *
	 * @return array{ok:bool,error:string,rows:array[],left:array[],at:string[],floor:int}
	 */
	private static function new_letters( array $mine ): array {
		$from = max( $mine['floor'], $mine['start'], min( $mine['newest'], time() ) - self::DAYS_BACK * DAY_IN_SECONDS );
		// Microsoft wants what $orderby names to come first in $filter too.
		$next = '/mailFolders/inbox/messages?' . http_build_query( array(
			'$filter'  => 'receivedDateTime ge ' . self::iso( $from ),
			'$orderby' => 'receivedDateTime asc',
			'$top'     => self::LIST_SIZE,
			'$select'  => 'id,internetMessageId,receivedDateTime,isRead',
		) );
		$out  = array( 'ok' => true, 'error' => '', 'rows' => array(), 'left' => array(), 'at' => array(), 'floor' => $mine['floor'] );
		$last = 0;
		for ( $page = 0; '' !== $next && $page < self::LIST_PAGES; $page++ ) {
			$r = self::request( 'GET', $next );
			if ( ! $r['ok'] ) { return array( 'ok' => false, 'error' => (string) $r['error'] ) + $out; }
			foreach ( (array) ( $r['data']['value'] ?? array() ) as $m ) {
				$row = self::row( $m );
				if ( ! $row || isset( $out['at'][ $row['key'] ] ) ) { continue; }
				$out['at'][ $row['key'] ] = $row['id'];
				$last                     = max( $last, $row['at'] );
				$e                        = $mine['l'][ $row['key'] ] ?? null;
				if ( is_string( $e ) ) {
					if ( ! $row['read'] && count( $out['left'] ) < self::BATCH_SIZE ) { $out['left'][] = array( 'done' => substr( $e, -1 ) ) + $row; }
					continue;
				}
				if ( ! empty( $e['id'] ) || $row['at'] <= max( $mine['floor'], $mine['start'] ) || ( $row['read'] && $row['at'] <= $mine['began'] ) ) { continue; }
				$out['rows'][] = array( 'listed' => true ) + $row;
				if ( count( $out['rows'] ) > self::BATCH_SIZE ) { break 2; }
			}
			$next = (string) ( $r['data']['@odata.nextLink'] ?? '' );
		}
		// So many letters and none of them new: the next look goes on behind them, or it would come to these again.
		if ( ! $out['rows'] && '' !== $next && $last ) { $out['floor'] = max( $mine['floor'], min( $last - 1, time() ) ); }
		return $out;
	}

	// ── One letter ─────────────────────────────────────────────────

	/**
	 * One letter: fetch it, hand it on, remember it, put it away.
	 *
	 * @param array $row id, key, at; listed when this look saw it in the Inbox, older when it is one of those from before the list began.
	 */
	private static function take( array $row, array &$sum ): void {
		$sum['begun']++;
		$key = $row['key'];
		$e   = self::letters()['l'][ $key ] ?? null;
		if ( is_string( $e ) ) { self::drop_older( $key, true ); return; }   // the other reader was faster
		$e    = array( 'id' => $row['id'], 't' => $row['at'], 'o' => (int) ! empty( $row['older'] ) ) + (array) $e + array( 'k' => '', 'n' => 0, 'w' => 0, 's' => time(), 'x' => 0 );
		$stop = $e['n'] >= self::MAX_TRIES;
		$last = $e['s'] < time() - self::WAIT_S && $e['w'] + 1 >= self::WAIT_TRIES;
		if ( ! $stop ) {
			// Written down first: if the server stops over it (memory, time), the next look knows, and takes the others before it.
			self::note_letter( $key, array( 'n' => $e['n'] + 1, 'p' => 1, 'x' => time() + MINUTE_IN_SECONDS ) + $e );
		}
		$r = self::request( 'GET', '/messages/' . rawurlencode( $e['id'] ) . '?' . http_build_query( array( '$select' => $stop ? self::HEAD : self::FIELDS ) ) );
		if ( 404 === (int) $r['code'] && empty( $row['listed'] ) ) {   // no longer there. What it has made already knows its letter, should it come back
			self::note_letter( $key, null );
			if ( $e['o'] ) { self::drop_older( $key ); $sum['gone']++; }
			return;
		}
		$msg = $r['ok'] && is_array( $r['data'] ) ? $r['data'] : array();
		if ( $stop && ( $msg || $last ) ) {
			$got = self::given_up( $msg, 'answer' === $e['k'] );
		} elseif ( ! $msg ) {
			$sum['lost']++;
			/* translators: %s: what Microsoft said */
			$got = array( 'status' => 'later', 'reason' => sprintf( __( 'Microsoft did not give the letter: %s', 'zorderz' ), $r['error'] ?: __( 'no answer', 'zorderz' ) ) );
		} else {
			$sum['had']++;
			$got = self::handle( $msg, $e, $last );
		}
		$status = (string) $got['status'];
		$reason = (string) preg_replace( '/[^\s<>"]+@[^\s<>"]+/', __( '(an address)', 'zorderz' ), (string) ( $got['reason'] ?? '' ) );
		if ( 'later' === $status && ! $last ) {
			$e = array( 'n' => $stop ? $e['n'] : 0, 'g' => (int) ! $msg, 'w' => $e['w'] + 1, 'x' => time() + ( $e['w'] + 1 < 3 ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS ) ) + (array) ( self::letters()['l'][ $key ] ?? $e );
			unset( $e['p'] );
			self::note_letter( $key, $e );
			$sum['later']++;
			$sum['errors'][] = $reason;
			return;
		}

		$is = array(   // what became of it → where it is counted, and the folder it goes into
			'stored'           => array( 'stored', self::FOLDER_PROCESSED ),
			'duplicate'        => array( 'duplicates', self::FOLDER_PROCESSED ),
			'messaging'        => array( 'messaging', self::FOLDER_PROCESSED ),   // it answered a direct message, and is posted there
			'messaging_failed' => array( 'messaging_failed', '' !== (string) ( $got['folder'] ?? '' ) ? (string) $got['folder'] : self::FOLDER_FAILED ),
			'rejected'         => array( 'rejected', self::FOLDER_REJECTED ),
			'left'             => array( 'left', '' ),
		);
		list( $count, $folder ) = $is[ $status ] ?? array( 'failed', self::FOLDER_FAILED );

		// Before anything else: from here on it is handled.
		$mine              = self::letters();
		$mine['l'][ $key ] = 'd' . $row['at'] . ( ( 'messaging_failed' === $status ? 'm' : ( array( self::FOLDER_REJECTED => 'r', self::FOLDER_FAILED => 'f' )[ $folder ] ?? '' ) ) );
		$mine['newest']    = max( $mine['newest'], $row['at'] );
		$mine['blind']     = $msg ? $mine['blind'] : time();
		self::keep_letters( $mine );
		self::drop_older( $key, true );

		$sum[ $count ]++;
		if ( 'later' === $status ) {
			/* translators: %s: why */
			$reason = sprintf( __( 'Given up after a day. %s', 'zorderz' ), $reason );
		}
		if ( in_array( $count, array( 'failed', 'messaging_failed' ), true ) ) { $sum['errors'][] = '' !== $reason ? $reason : __( 'unknown error', 'zorderz' ); }
		self::log( 'letter ' . $key . ' → ' . $status . ( '' !== $reason ? ' (' . $reason . ')' : '' ) );

		// With Mail.Read alone no folder in the mailbox says what became of a letter: the settings page does.
		if ( '' !== $reason && empty( $got['quiet'] ) && ! in_array( $count, array( 'duplicates', 'messaging' ), true ) ) {
			$l = (array) self::get_state()['troubles'];
			array_unshift( $l, array( time(), in_array( $count, array( 'messaging_failed', 'left' ), true ) ? 1 : 0, $row['at'], $reason ) );
			self::update_state( array( 'troubles' => array_slice( $l, 0, 5 ) ) );
		}
		if ( '' !== $folder ) { self::put_away( $row, $folder, $sum ); }
	}

	/** Hand a letter to the ingester, or, when it was begun before and is an answer, ask Messages what became of it. */
	private static function handle( array $msg, array $e, bool $last ): array {
		try {
			$answer = ZKV_Email_Ingest::is_answer( $msg );
			if ( $answer && $e['o'] ) {
				return array( 'status' => 'left', 'reason' => __( 'It is an old one, and stays in the mailbox: in its conversation it would stand as if written today.', 'zorderz' ) );
			}
			$may = self::letter_begin( $msg, $answer ? 'answer' : 'document' );
			if ( ! $may && $answer && class_exists( 'ZIM_Email_Reply' ) ) {
				return ZKV_Email_Ingest::answered( ZIM_Email_Reply::handle_unfinished( $msg ) );   // begun before, and never finished
			}
			if ( ! $may && ! $answer ) { return array( 'status' => 'duplicate', 'reason' => '' ); }   // another look has just handled it
			return ZKV_Email_Ingest::ingest( $msg, $e['n'] > 0 || $e['w'] > 0, $last );
		} catch ( \Throwable $x ) {
			// One message that cannot be handled must not stop the others.
			self::log( 'ingest exception: ' . $x->getMessage() );
			if ( empty( $answer ) ) { self::tell( $msg, __( 'Something went wrong on the server. Send it again, or add its files in the Knowledge app.', 'zorderz' ) ); }
			return array( 'status' => 'failed', 'reason' => $x->getMessage() );
		}
	}

	/** The server stopped over it each time. Its words are not asked for again: they may be what stops it. */
	private static function given_up( array $msg, bool $answer ): array {
		/* translators: %d: how many times */
		$why = sprintf( __( 'The server stopped over it %d times.', 'zorderz' ), self::MAX_TRIES );
		if ( $answer && class_exists( 'ZIM_Email_Reply' ) ) {
			return $msg ? ZKV_Email_Ingest::answered( ZIM_Email_Reply::handle_graph_message( $msg, true ) ) : array( 'status' => 'messaging_failed', 'reason' => $why );
		}
		if ( $msg ) { self::tell( $msg, __( 'The server stopped each time it tried. Send its files one by one, or add them in the Knowledge app.', 'zorderz' ) ); }
		return array( 'status' => 'failed', 'reason' => $why );
	}

	/** Say to whoever sent a letter why it was not filed. An email that cannot go must not hold up the others. */
	private static function tell( array $msg, string $why ): void {
		try {
			ZKV_Email_Ingest::tell_refused( $msg, $why );
		} catch ( \Throwable $e ) {
			self::log( 'could not tell the sender: ' . $e->getMessage() );
		}
	}

	/**
	 * Tidy the mailbox, where Microsoft lets us: mark the letter as read and move it. Nothing depends on it. After a "no" it is
	 * asked again a day later. One that failed and was put away is forgotten: somebody may put it back into the Inbox to have
	 * it tried again.
	 *
	 * @return bool did the mailbox take it?
	 */
	private static function put_away( array $row, string $folder, array &$sum ): bool {
		$refused = (int) self::get_state()['refused'];
		if ( $refused > time() - DAY_IN_SECONDS ) { return false; }
		$r = self::mark_read( $row['id'] );
		if ( in_array( (int) $r['code'], array( 401, 403 ), true ) ) {
			self::update_state( array( 'refused' => time() ) );
			return false;
		}
		if ( empty( $r['ok'] ) ) { return false; }   // a bad minute: the next look finds it unread and handled ('left')
		if ( $refused ) { self::update_state( array( 'refused' => 0 ) ); }
		if ( ! self::file_message( $row['id'], $folder ) ) {
			$sum['not_moved']++;
		} elseif ( self::FOLDER_FAILED === $folder ) {
			self::note_letter( $row['key'], null );
		}
		return true;
	}

	// ── Letters from before the list began ─────────────────────────

	/**
	 * Count the unread letters, from before the list starts, of people who may file. They are not read by themselves: some are
	 * months old, and somebody may have filed them by hand since. The settings page asks an administrator. An answer to a direct
	 * message is not among them: it would stand in its conversation as if written today.
	 */
	private static function count_older(): void {
		$o = self::older_list();
		if ( 'file' === self::older_answer() && $o['counted'] && ! $o['from'] && ! $o['letters'] && ! array_filter( self::letters()['l'], static function ( $e ) { return is_array( $e ) && ! empty( $e['o'] ); } ) ) {
			delete_option( self::OPT_ANSWER );   // done with all it was said of. One that turns up later is asked about
		}
		// These were all; but somebody may have taken one out of Junk since, and it keeps its time. So once a day it is counted again,
		// while it is known which of them were handled.
		if ( $o['counted'] && ! $o['from'] && $o['counted'] < time() - DAY_IN_SECONDS && '' === self::older_answer() && count( $o['done'] ) < self::MAX_DONE ) { $o['from'] = 1; }
		if ( $o['counted'] && ( ! $o['from'] || count( $o['letters'] ) >= self::MAX_OLDER ) ) { return; }   // these are all; or enough for now
		$mine         = self::letters();
		$o['counted'] = time();
		$o['error']   = '';
		$next         = '/mailFolders/inbox/messages?' . http_build_query( array(
			'$filter'  => 'receivedDateTime ge ' . self::iso( $o['from'] ) . ' and receivedDateTime lt ' . self::iso( $mine['start'] + 1 ) . ' and isRead eq false',
			'$orderby' => 'receivedDateTime asc',
			'$top'     => self::LIST_SIZE,
			'$select'  => 'id,internetMessageId,receivedDateTime,isRead,from,sender,toRecipients,ccRecipients',
		) );
		$ours = array();
		for ( $page = 0; '' !== $next && $page < self::LIST_PAGES; $page++ ) {
			$r = self::request( 'GET', $next );
			if ( ! $r['ok'] ) {   // what is counted stands, and the next look goes on from there
				$o['error'] = $o['letters'] ? '' : (string) $r['error'];
				break;
			}
			foreach ( (array) ( $r['data']['value'] ?? array() ) as $m ) {
				$row = self::row( $m );
				if ( ! $row || isset( $mine['l'][ $row['key'] ] ) || isset( $o['letters'][ $row['key'] ] ) || isset( $o['done'][ $row['key'] ] ) ) { continue; }
				if ( count( $o['letters'] ) >= self::MAX_OLDER ) { break 2; }
				$o['from'] = $row['at'];
				$who       = ZKV_Email_Ingest::address_of( $m );
				$ours[ $who ] = $ours[ $who ] ?? ZKV_Email_Ingest::may_file( $who );
				if ( ! $ours[ $who ] ) { continue; }
				if ( ZKV_Email_Ingest::is_answer( $m ) ) { $o['answers'][ $row['key'] ] = 1; } else { $o['letters'][ $row['key'] ] = array( $row['id'], $row['at'] ); }
			}
			$next = (string) ( $r['data']['@odata.nextLink'] ?? '' );
			if ( '' === $next ) { $o['from'] = 0; }   // that was all
		}
		update_option( self::OPT_OLDER, $o, false );
	}

	/** { box; letters: key → [ id, received ]; done: the keys of those that were handled; answers; from: counted up to there, 0 when all are; counted: when; error }. */
	private static function older_list(): array {
		$o = self::fresh( self::OPT_OLDER );
		return ( is_array( $o ) && self::box() === ( $o['box'] ?? null ) ? $o : array() ) + array( 'box' => self::box(), 'letters' => array(), 'done' => array(), 'answers' => array(), 'from' => 1, 'counted' => 0, 'error' => '' );
	}

	/** One less. $done: it was handled, and that is kept here: the list of letters forgets its oldest. */
	private static function drop_older( string $key, bool $done = false ): void {
		$o = self::older_list();
		if ( ! isset( $o['letters'][ $key ] ) ) { return; }
		unset( $o['letters'][ $key ] );
		if ( $done ) { $o['done'][ $key ] = 1; }
		update_option( self::OPT_OLDER, $o, false );
	}

	/** What an administrator said about this mailbox's older letters: 'file', 'leave', or ''. */
	private static function older_answer(): string {
		$a = self::fresh( self::OPT_ANSWER );
		return is_array( $a ) && self::box() === ( $a['box'] ?? null ) ? (string) ( $a['say'] ?? '' ) : '';
	}

	/** For the settings page: how many older letters wait, from when to when, and whether they are being filed. */
	public static function older(): array {
		$o  = self::older_list();
		$a  = self::older_answer();
		$at = 'leave' === $a ? array() : array_column( $o['letters'], 1 );
		return array(
			'n'       => count( $at ),
			'first'   => $at ? min( $at ) : 0,
			'last'    => $at ? max( $at ) : 0,
			'more'    => $o['counted'] && $o['from'] > 0,   // the count is not at its end
			'answers' => $o['counted'] > time() - 30 * DAY_IN_SECONDS ? count( $o['answers'] ) : 0,   // said for thirty days
			'error'   => (string) $o['error'],
			'filing'  => 'file' === $a,
		);
	}

	/** An administrator's word: file them (ten at a look, after the new ones), or leave them, or the rest of them, where they are. */
	public static function answer_older( bool $file ): void {
		update_option( self::OPT_ANSWER, array( 'box' => self::box(), 'say' => $file ? 'file' : 'leave' ), false );
	}

	// ── The poll tick ──────────────────────────────────────────────

	/**
	 * Cron entry: hand each new letter to the ingester.
	 *
	 * @param bool $force  true (admin "Check now") polls even while disabled,
	 *                     as long as the connection is configured.
	 * @return array ran (bool), note (the last check, in words), errors (list), and a count for each thing that can become of a letter.
	 */
	public static function poll( $force = false ) {
		$sum = array( 'ran' => false, 'note' => '', 'errors' => array() ) + array_fill_keys( array( 'stored', 'duplicates', 'rejected', 'failed', 'messaging', 'messaging_failed', 'left', 'later', 'gone', 'begun', 'had', 'lost', 'ill', 'not_moved' ), 0 );

		if ( $force !== true ) { $force = false; } // cron passes no args; guard against WP passing hook args.
		if ( ( ! $force && ! self::is_active() ) || ( $force && ! self::is_configured() ) ) {
			$sum['errors'][] = $force ? __( 'Email-In is not set up.', 'zorderz' ) : __( 'Email-In is not switched on.', 'zorderz' );
			return $sum;
		}
		if ( ! class_exists( 'ZKV_Email_Ingest' ) ) {
			$sum['errors'][] = 'Ingest class missing.';
			return $sum;
		}

		$token = self::hold( 'vault' );
		if ( '' === $token ) {
			$sum['errors'][] = __( 'Another look is running just now.', 'zorderz' );
			return $sum;
		}
		// Other jobs may have run in this request before. (A server that lets a request run longer: raise the filter.)
		self::$until = ( 'cli' === PHP_SAPI ? time() : absint( wp_unslash( $_SERVER['REQUEST_TIME'] ?? time() ) ) ) + max( 5, (int) apply_filters( 'zkv_mail_look_seconds', self::HOST_S ) );
		try {
			self::look( $token, $sum );
		} finally {
			self::$until = 0;
			self::let_go( $token );
		}
		return $sum;
	}

	/** One look: the new letters; then those that had trouble before; then the older ones, if an administrator said so. */
	private static function look( string $token, array &$sum ): void {
		$mine = self::begin();
		if ( null === get_option( self::OPT_LETTERS, null ) ) { self::keep_letters( $mine ); }   // the first list begins now, whether Microsoft answers or not
		$list = self::new_letters( $mine );
		if ( ! $list['ok'] ) {
			$sum['errors'][] = $list['error'];
			self::note( $sum['note'] = 'ERROR: ' . $list['error'] );
			return;
		}
		$mine['floor'] = $list['floor'];
		self::keep_letters( $mine );   // another mailbox's list is kept from here on: it has answered

		$more = false;
		$lost = 0;
		$full = static function () use ( &$sum, &$lost ): bool { return $sum['begun'] >= self::BATCH_SIZE || $sum['lost'] - $lost > 1 || ! self::time_for( 30 ); };
		$mine_yet = static function () use ( $token, &$sum ): bool {
			if ( self::keep( $token ) ) { return true; }
			$sum['errors'][] = __( 'This look took too long, and another one went on.', 'zorderz' );
			return false;
		};
		foreach ( $list['rows'] as $row ) {
			if ( $full() ) { $more = true; break; }
			if ( ! $mine_yet() ) { return; }
			self::take( $row, $sum );
		}

		$due = array_filter( self::letters()['l'], static function ( $e ) { return is_array( $e ) && ! empty( $e['id'] ) && (int) ( $e['x'] ?? 0 ) <= time(); } );
		if ( $due && ! $full() ) {
			self::finish( $sum, $more );   // the note stands before they are tried: one of them may stop the server
			foreach ( $due as $key => $e ) {
				if ( $full() ) { break; }
				if ( ! $mine_yet() ) { return; }
				if ( ! empty( $e['o'] ) && 'file' !== self::older_answer() ) { self::note_letter( (string) $key, null ); continue; }
				self::take( array( 'id' => (string) ( $list['at'][ $key ] ?? $e['id'] ), 'key' => (string) $key, 'at' => (int) $e['t'], 'listed' => isset( $list['at'][ $key ] ), 'older' => ! empty( $e['o'] ) ), $sum );
			}
			$lost = $sum['lost'];   // that these could not be had again says nothing about the older ones
		}

		if ( 'file' === self::older_answer() ) {
			foreach ( self::older_list()['letters'] as $key => $x ) {
				$e = self::letters()['l'][ $key ] ?? null;
				if ( is_array( $e ) ) { continue; }   // it had trouble before
				if ( is_string( $e ) ) { self::drop_older( (string) $key, true ); continue; }   // a look ended between its two notes
				if ( $full() ) { $more = true; break; }
				if ( 'file' !== self::older_answer() ) { break; }   // somebody says "Leave the rest" just now
				if ( ! $mine_yet() ) { return; }
				self::take( array( 'id' => (string) $x[0], 'key' => (string) $key, 'at' => (int) $x[1], 'older' => true ), $sum );
			}
		}
		// It gave up a letter that Microsoft never gave, and none has come since: does it give one now?
		if ( ! $sum['had'] && self::letters()['blind'] > self::letters()['had'] && $list['at'] && self::time_for( 30 ) ) {
			$r           = self::request( 'GET', '/messages/' . rawurlencode( (string) end( $list['at'] ) ) . '?' . http_build_query( array( '$select' => self::HEAD ) ) );
			$sum['had'] += (int) ( $r['ok'] && ! empty( $r['data'] ) );
		}
		// Handled earlier, and still unread because the mailbox did not take the change: now it may.
		foreach ( $list['left'] as $row ) {
			$folder = array( 'r' => self::FOLDER_REJECTED, 'f' => self::FOLDER_FAILED, 'm' => class_exists( 'ZIM_Email_Reply' ) ? ZIM_Email_Reply::FOLDER_FAILED : self::FOLDER_FAILED )[ $row['done'] ] ?? self::FOLDER_PROCESSED;
			if ( ! self::time_for( 30 ) || ! self::put_away( $row, $folder, $sum ) ) { break; }
		}
		self::finish( $sum, $more );

		// New documents were scheduled for Ai indexing: nudge cron now.
		if ( $sum['stored'] > 0 && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		if ( ! $more && ! $sum['lost'] ) { self::count_older(); }
	}

	/**
	 * What a look came to. The list, but not the letters: that is no reading, and Messages must know it (is_reading()). A letter that
	 * does not come while others do is its own trouble, and says nothing about the mailbox.
	 */
	private static function finish( array &$sum, bool $more ): void {
		$mine = self::letters();
		if ( $sum['had'] ) {
			$mine['had'] = time();
			self::keep_letters( $mine );
		}
		if ( $more && ! $sum['begun'] ) {   // other jobs of the same request had taken it
			$sum['ill']      = 1;
			$sum['errors'][] = __( 'No time was left in this look, and mail waits.', 'zorderz' );
		}
		if ( $mine['blind'] > $mine['had'] || array_filter( $mine['l'], static function ( $e ) use ( $mine ) { return is_array( $e ) && ! empty( $e['g'] ) && (int) ( $e['s'] ?? 0 ) > $mine['had']; } ) ) {
			$sum['ill']      = 1;
			$sum['errors'][] = __( 'Microsoft gives the list of the emails, but not the emails.', 'zorderz' ) . ' ' . ( $sum['errors'] ? (string) end( $sum['errors'] ) : '' );
		}
		$sum['ran'] = $sum['had'] || ! $sum['ill'];
		if ( ! $sum['ran'] ) {
			self::note( $sum['note'] = 'ERROR: ' . trim( (string) end( $sum['errors'] ) ) );
			return;
		}
		$words = array(
			/* translators: %d: how many emails */
			'stored'           => __( '%d filed', 'zorderz' ),
			/* translators: %d: how many emails */
			'duplicates'       => __( '%d filed already', 'zorderz' ),
			/* translators: %d: how many emails */
			'rejected'         => __( '%d refused', 'zorderz' ),
			/* translators: %d: how many emails */
			'failed'           => __( '%d failed', 'zorderz' ),
			/* translators: %d: how many emails */
			'messaging'        => __( '%d put into a conversation', 'zorderz' ),
			/* translators: %d: how many emails */
			'messaging_failed' => __( '%d meant for a conversation, not placed', 'zorderz' ),
			/* translators: %d: how many emails */
			'left'             => __( '%d left in the mailbox', 'zorderz' ),
			/* translators: %d: how many emails */
			'gone'             => __( '%d no longer in the Inbox', 'zorderz' ),
		);
		$parts = array();
		foreach ( $words as $k => $w ) {
			if ( $sum[ $k ] ) { $parts[] = sprintf( $w, $sum[ $k ] ); }
		}
		$say   = array( $parts ? implode( ', ', $parts ) . '.' : ( $more ? __( 'Mail waits.', 'zorderz' ) : __( 'No new mail.', 'zorderz' ) ) );
		if ( $more ) { $say[] = __( 'More at the next look.', 'zorderz' ); }
		$waits = count( array_filter( $mine['l'], 'is_array' ) );
		if ( $waits ) {
			/* translators: %d: how many emails */
			$say[] = sprintf( _n( '%d email waits and is tried again.', '%d emails wait and are tried again.', $waits, 'zorderz' ), $waits );
		}
		if ( $sum['not_moved'] ) {
			/* translators: %d: how many emails */
			$say[] = sprintf( _n( '%d was marked as read, but could not be moved to a folder.', '%d were marked as read, but could not be moved to a folder.', $sum['not_moved'], 'zorderz' ), $sum['not_moved'] );
		}
		self::update_state( array( 'ok_at' => time() ) );
		self::note( $sum['note'] = implode( ' ', $say ) );
	}

	private static function note( string $text ): void {
		self::update_state( array( 'last_poll' => current_time( 'mysql' ), 'last_result' => $text ) );
	}

	// ── Admin helpers ──────────────────────────────────────────────

	/** Token + Inbox reachability check for the settings screen. */
	public static function test_connection() {
		if ( ! self::is_configured() ) {
			return array( 'ok' => false, 'message' => 'Not configured: enter the mailbox address plus tenant ID, client ID and secret (or configure the Scheduler\'s Microsoft connection).' );
		}
		$r = self::request( 'GET', '/mailFolders/inbox?' . http_build_query( array( '$select' => 'displayName,totalItemCount,unreadItemCount' ) ) );
		if ( ! $r['ok'] ) {
			$hint = '';
			if ( in_array( $r['code'], array( 403, 404 ), true ) ) {
				$hint = '. Check that the Azure app has the APPLICATION permission Mail.Read with admin consent, and that the mailbox address is right.';
			}
			return array( 'ok' => false, 'message' => 'Connection failed: ' . $r['error'] . $hint );
		}
		$creds = self::effective_credentials();
		return array(
			'ok'      => true,
			'message' => 'Connected to ' . self::get_config()['mailbox'] . '. Inbox has '
				. (int) ( $r['data']['unreadItemCount'] ?? 0 ) . ' unread of '
				. (int) ( $r['data']['totalItemCount'] ?? 0 ) . ' messages'
				. ( 'scheduler' === $creds['source'] ? ' (using the Scheduler\'s Microsoft credentials)' : '' ) . '.',
		);
	}

	/** Settings-screen status line data. */
	public static function status() {
		$cfg   = self::get_config();
		$creds = self::effective_credentials();
		$state = self::get_state();
		$next  = wp_next_scheduled( self::CRON_HOOK );
		return array(
			'configured'  => self::is_configured(),
			'enabled'     => ! empty( $cfg['enabled'] ),
			'cred_source' => $creds['source'],
			'mailbox'     => $cfg['mailbox'],
			'last_poll'   => $state['last_poll'],
			'last_result' => $state['last_result'],
			'reading'     => self::is_reading(),
			'tidies'      => ! $state['refused'],   // may it mark and move a letter? (true before the first try)
			'troubles'    => array_values( array_filter( (array) $state['troubles'], static function ( $t ) { return is_array( $t ) && (int) ( $t[0] ?? 0 ) > time() - 30 * DAY_IN_SECONDS; } ) ),
			'next_poll'   => $next ? gmdate( 'H:i:s', $next + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) : '',
		);
	}

	private static function log( $msg ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZKV_Mailbox: ' . $msg );
		}
	}
}

ZKV_Mailbox::boot();
