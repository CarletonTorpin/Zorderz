<?php
/**
 * ZANA_DM_Card — a message the chat drafted for a teammate or a team channel, sent only when the person presses Send or
 * Post, once.
 *
 * The model may draft a message to a teammate as `[ZANA_DM_DRAFT:@login]the message[/ZANA_DM_DRAFT]`. Nothing is sent
 * from that. The server reads each draft (hold()):
 *   - the recipient must be one signed-up person (by login, e-mail or name slug), not the asker, and the draft's text
 *     must not be empty or over 4,000 characters; anything else becomes a plain note and no card;
 *   - a good draft is HELD for this person and this chat for 10 minutes (a transient, never the model's words alone),
 *     and the answer carries the card: `[ZANA_DM_DRAFT:<32 hex id>|@login|Display Name]text[/ZANA_DM_DRAFT]`.
 * The press is the admin-ajax action `zana_confirm_zim_dm` (id, session_id, nonce `zana_nonce`): the held draft is
 * claimed once (one winner per id, ever: INSERT IGNORE on the options table), checked to be this person's and this
 * chat's, and handed to the messaging app's own seam:
 *   apply_filters( 'zim_dm_send', null, sender, recipient, text, [ 'source' => [ app: chat, session_id, message_id ] ] )
 * Messages owns the write (who may send — never the shared device or a read-only role —, the conversation, the post,
 * and, in Privacy View, only to the one administrator chosen for the account). The answer is { success,
 * conversation_id, message }; the card in the saved answer then reads what happened, so a reloaded chat never shows an
 * armed card. Without the messaging app the press says so and nothing is sent.
 *
 * A post for a team channel goes the same way: `[ZANA_POST_DRAFT:#channel]the post[/ZANA_POST_DRAFT]`, held only for a
 * channel this person may write in (Messages says which: filter `zim_postable_channels`), its card
 * `[ZANA_POST_DRAFT:<32 hex id>|#channel|Channel name]…`, and the press handed to `zim_channel_post`. Where Messages has no
 * such seam the draft stays a card to copy.
 *
 * Before the press, the person may change a held draft's words (revise(): the same person, chat and recipient, plain
 * text, the hold's remaining time); what Send sends is always the server's copy.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_DM_Card {

	const OPEN    = '[ZANA_DM_DRAFT:';
	const CLOSE   = '[/ZANA_DM_DRAFT]';
	const POST    = '[ZANA_POST_DRAFT:';
	const POSTED  = '[/ZANA_POST_DRAFT]';
	const TTL     = 600;
	const MAX_LEN = 4000;
	const PREFIX  = 'zana_dm_';
	const CLAIM   = '_zana_dm_claim_';
	const ACTION  = 'zana_confirm_zim_dm';

	/** Tests hand in: the recipient lookup (callable $who => ?array{uid,name,login}), the claim (callable $key => bool). */
	public static $recipient = null;
	public static $claim     = null;

	public static function boot(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax_confirm' ) );
	}

	/** Is the messaging app's seam answering? */
	public static function available(): bool {
		return function_exists( 'has_filter' ) && (bool) has_filter( 'zim_dm_send' );
	}

	/** The channels this person may post in: slug => name. Null when Messages cannot be asked. */
	public static function channels( int $uid ): ?array {
		if ( $uid <= 0 || ! function_exists( 'has_filter' ) || ! has_filter( 'zim_channel_post' ) || ! has_filter( 'zim_postable_channels' ) ) {
			return null;
		}
		$out = array();
		foreach ( (array) apply_filters( 'zim_postable_channels', null, $uid ) as $c ) {
			if ( is_array( $c ) && preg_match( '/^[a-z0-9_-]{1,60}$/', (string) ( $c['slug'] ?? '' ) ) ) {
				$out[ (string) $c['slug'] ] = trim( str_replace( array( '|', ']', '[', "\n" ), ' ', (string) ( $c['name'] ?? $c['slug'] ) ) );
			}
		}
		return $out;
	}

	/** The instructions block ('' when messages cannot be sent from here). */
	public static function prompt_block( int $uid ): string {
		$channels = self::channels( $uid );
		$posts    = $channels ? 'POSTS IN A TEAM CHANNEL: when the person asks you to post or share something with the team or in a channel, write the post as' . "\n"
			. self::POST . '#channel]the post' . self::POSTED . "\n"
			. 'The channels: #' . implode( ', #', array_slice( array_keys( $channels ), 0, 40 ) ) . '. When it is not clear which one, ask. Nothing is posted until the person presses Post on it. One post per answer. Never claim it was posted.' : '';
		return trim( self::dm_block( $uid ) . "\n\n" . $posts );
	}

	private static function dm_block( int $uid ): string {
		if ( $uid <= 0 || ! self::available() ) {
			return '';
		}
		return 'DIRECT MESSAGES TO A TEAMMATE: when the person asks you to message someone on the team, write the message as' . "\n"
			. self::OPEN . "@<their login>]the message[/ZANA_DM_DRAFT]\n"
			. 'Nothing is sent until the person presses Send on it. One message per teammate. Never claim a message was sent.';
	}

	/** One recipient: '@login' → { uid, name, login } of one signed-up person, or null. */
	public static function recipient( string $who ): ?array {
		if ( is_callable( self::$recipient ) ) {
			$r = call_user_func( self::$recipient, $who );
			return is_array( $r ) ? $r : null;
		}
		$login = ltrim( trim( $who ), '@' );
		if ( '' === $login || ! function_exists( 'get_user_by' ) ) {
			return null;
		}
		$u = get_user_by( 'login', $login );
		if ( ! $u && is_email( $login ) ) {
			$u = get_user_by( 'email', $login );
		}
		if ( ! $u ) {
			$u = get_user_by( 'slug', sanitize_title( $login ) );
		}
		if ( ! $u ) {
			return null;
		}
		$name = trim( $u->first_name . ' ' . $u->last_name );
		return array( 'uid' => (int) $u->ID, 'name' => '' !== $name ? $name : (string) $u->display_name, 'login' => (string) $u->user_login );
	}

	/**
	 * Every draft in an answer becomes a held card (or a plain note). The model's own text is never sent as written
	 * from here: the card carries an id the server holds.
	 */
	public static function hold( string $answer, int $uid, int $session_id ): string {
		$answer = false === stripos( $answer, self::POST ) ? $answer : self::hold_posts( $answer, $uid, $session_id );
		if ( false === strpos( $answer, self::OPEN ) ) {
			return $answer;
		}
		$re  = '/\[ZANA_DM_DRAFT:\s*(@?[A-Za-z0-9_.@\-]{1,100})\s*\]([\s\S]*?)\[\/ZANA_DM_DRAFT\]/';
		$out = preg_replace_callback( $re, function ( $m ) use ( $uid, $session_id ) {
			$body = trim( (string) $m[2] );
			$to   = self::recipient( (string) $m[1] );
			if ( $uid <= 0 || $session_id <= 0 || ! self::available() ) {
				return __( '(A message was drafted, but messages cannot be sent from the chat here.)', 'zorderz' ) . "\n\n" . $body;
			}
			if ( ! $to || (int) $to['uid'] === $uid ) {
				return __( '(I could not tell who that message is for: no one on the team has that login.)', 'zorderz' ) . "\n\n" . $body;
			}
			if ( '' === $body || mb_strlen( $body ) > self::MAX_LEN ) {
				return __( '(That message was empty or too long to send from the chat.)', 'zorderz' );
			}
			$id = bin2hex( random_bytes( 16 ) );
			set_transient( self::key( $uid, $session_id, $id ), array( 'to' => (int) $to['uid'], 'body' => $body, 'at' => time() ), self::TTL );
			$name = str_replace( array( '|', ']', '[' ), ' ', (string) $to['name'] );
			$log  = str_replace( array( '|', ']', '[' ), '', (string) $to['login'] );
			return self::OPEN . $id . '|@' . $log . '|' . trim( $name ) . ']' . $body . self::CLOSE;
		}, $answer );
		return is_string( $out ) ? $out : $answer;
	}

	/** The same for posts: held for a channel the person may write in; for another one the draft becomes a note that names theirs. */
	private static function hold_posts( string $answer, int $uid, int $session_id ): string {
		$mine = self::channels( $uid );
		if ( null === $mine || $session_id <= 0 ) {
			return $answer;   // a card to copy
		}
		$out = preg_replace_callback( '/\[ZANA_POST_DRAFT:\s*#?([A-Za-z0-9_-]{1,60})\s*\]([\s\S]*?)\[\/ZANA_POST_DRAFT\]/i', function ( $m ) use ( $mine, $uid, $session_id ) {
			$slug = strtolower( (string) $m[1] );
			$body = trim( (string) $m[2] );
			if ( ! isset( $mine[ $slug ] ) ) {
				/* translators: 1: a channel, 2: a list of channels */
				$which = $mine ? sprintf( __( '(You cannot post in #%1$s. Your channels: %2$s.)', 'zorderz' ), $slug, '#' . implode( ', #', array_keys( $mine ) ) ) : __( '(There is no team channel you can post in.)', 'zorderz' );
				return $which . "\n\n" . $body;
			}
			if ( '' === $body || mb_strlen( $body ) > self::MAX_LEN ) {
				return __( '(That message was empty or too long to send from the chat.)', 'zorderz' );
			}
			$id = bin2hex( random_bytes( 16 ) );
			set_transient( self::key( $uid, $session_id, $id ), array( 'channel' => $slug, 'body' => $body, 'at' => time() ), self::TTL );
			return self::POST . $id . '|#' . $slug . '|' . $mine[ $slug ] . ']' . $body . self::POSTED;
		}, $answer );
		return is_string( $out ) ? $out : $answer;
	}

	private static function key( int $uid, int $sid, string $id ): string {
		return self::PREFIX . md5( $uid . ':' . $sid . ':' . strtolower( $id ) );
	}

	/** One winner per id, ever. */
	private static function claim( string $key ): bool {
		if ( is_callable( self::$claim ) ) {
			return (bool) call_user_func( self::$claim, $key );
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			return false;
		}
		$n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::CLAIM . md5( $key ), (string) time() ) );
		if ( 1 === mt_rand( 1, 50 ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %s", '\_zana\_dm\_claim\_%', (string) ( time() - self::TTL * 6 ) ) );
		}
		return 1 === (int) $n;
	}

	/**
	 * The press. { success, message, conversation_id? }. Only the person and chat the draft was held for, only once,
	 * only through Messages' own seam.
	 */
	public static function confirm( int $uid, int $session_id, string $id ): array {
		$fail = function ( $m, $code = 'refused' ) { return array( 'success' => false, 'message' => $m, 'code' => $code ); };
		$id   = strtolower( $id );
		if ( $uid <= 0 || $session_id <= 0 || ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return $fail( __( 'That message is not waiting to be sent.', 'zorderz' ) );
		}
		if ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) {
			return $fail( __( 'Messages cannot be sent from the shared device.', 'zorderz' ) );
		}
		$key  = self::key( $uid, $session_id, $id );
		$held = get_transient( $key );
		if ( ! is_array( $held ) || ( empty( $held['to'] ) && empty( $held['channel'] ) ) || '' === (string) ( $held['body'] ?? '' ) ) {
			return $fail( __( 'That message has expired. Ask again and I\'ll draft it again.', 'zorderz' ) );
		}
		if ( ! self::claim( $key ) ) {
			return $fail( __( 'That message was already sent.', 'zorderz' ), 'already_sent' );
		}
		delete_transient( $key );
		$channel = (string) ( $held['channel'] ?? '' );
		if ( '' !== $channel ? null === self::channels( $uid ) : ! self::available() ) {
			return $fail( __( 'Messages is not available, so nothing was sent.', 'zorderz' ) );
		}
		$from = array( 'source' => array( 'app' => 'chat', 'session_id' => $session_id, 'message_id' => 0 ) );
		$r    = '' !== $channel
			? apply_filters( 'zim_channel_post', null, $uid, $channel, (string) $held['body'], $from )
			: apply_filters( 'zim_dm_send', null, $uid, (int) $held['to'], (string) $held['body'], $from );
		if ( is_wp_error( $r ) ) {
			return $fail( $r->get_error_message() );
		}
		if ( ! is_array( $r ) || empty( $r['conversation_id'] ) ) {
			return $fail( __( 'Messages did not take it, so nothing was sent.', 'zorderz' ) );
		}
		if ( '' !== $channel ) {
			/* translators: %s: a team channel */
			return array( 'success' => true, 'message' => sprintf( __( 'Posted in #%s.', 'zorderz' ), $channel ), 'channel' => $channel, 'conversation_id' => (int) $r['conversation_id'], 'message_id' => (int) ( $r['message_id'] ?? 0 ) );
		}
		return array( 'success' => true, 'message' => __( 'Sent.', 'zorderz' ), 'conversation_id' => (int) $r['conversation_id'], 'message_id' => (int) ( $r['message_id'] ?? 0 ) );
	}

	/**
	 * The person changed a held draft's words before sending it (Edit on the card). Only the person and the chat the
	 * draft is held for; the recipient stays as it was; plain text, not empty, at most MAX_LEN; the hold keeps the time
	 * it had left, so an edit never extends it; a draft that was sent or has expired is not brought back. The card in
	 * the saved answer gets the new words too, so a reloaded chat shows what Send will send. Never the shared device
	 * or an account in Privacy View. { success, body } | { success: false, message }.
	 */
	public static function revise( int $uid, int $session_id, string $id, string $body ): array {
		$fail = function ( $m ) { return array( 'success' => false, 'message' => $m ); };
		$id   = strtolower( $id );
		if ( $uid <= 0 || $session_id <= 0 || ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return $fail( __( 'That message is not waiting to be sent.', 'zorderz' ) );
		}
		if ( ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return $fail( __( 'Messages cannot be changed from this account.', 'zorderz' ) );
		}
		$key  = self::key( $uid, $session_id, $id );
		$held = get_transient( $key );
		$left = is_array( $held ) ? self::TTL - ( time() - (int) ( $held['at'] ?? 0 ) ) : 0;
		if ( ! is_array( $held ) || ( empty( $held['to'] ) && empty( $held['channel'] ) ) || $left <= 0 ) {
			return $fail( __( 'That message has expired. Ask again and I\'ll draft it again.', 'zorderz' ) );
		}
		// plain words only, and nothing that could read as a card's own brackets
		$body = trim( str_replace( array( self::OPEN, self::CLOSE, self::POST, self::POSTED ), '', wp_strip_all_tags( $body ) ) );
		if ( '' === $body || mb_strlen( $body ) > self::MAX_LEN ) {
			return $fail( __( 'That message is empty or too long to send from the chat.', 'zorderz' ) );
		}
		$held['body'] = $body;
		set_transient( $key, $held, $left );
		self::rewrite( $session_id, $uid, $id, $body );
		return array( 'success' => true, 'body' => $body );
	}

	/** The held card's words in the saved answer (its id, recipient and name stay). */
	private static function rewrite( int $session_id, int $uid, string $id, string $body ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! class_exists( 'ZANA_DB' ) ) {
			return;
		}
		$t    = ZANA_DB::messages_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, body FROM {$t} WHERE session_id = %d AND user_id = %d AND role = 'assistant' AND body LIKE %s", $session_id, $uid, '%' . $wpdb->esc_like( '_DRAFT:' . $id . '|' ) . '%' ), ARRAY_A );   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is this app's own (ZANA_DB), every value is a placeholder
		foreach ( (array) $rows as $row ) {
			$new = preg_replace_callback( '/(\[(ZANA_DM_DRAFT|ZANA_POST_DRAFT):' . $id . '\|[^\]]*\])[\s\S]*?(\[\/\2\])/', function ( $m ) use ( $body ) {
				return $m[1] . $body . $m[3];
			}, (string) $row['body'] );
			if ( is_string( $new ) && $new !== (string) $row['body'] ) {
				$wpdb->update( $t, array( 'body' => $new ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
			}
		}
	}

	/** The card in the saved answer becomes what happened. */
	public static function settle( int $session_id, int $uid, string $id, string $note ): void {
		global $wpdb;
		if ( $session_id <= 0 || $uid <= 0 || ! preg_match( '/^[a-f0-9]{32}$/', $id ) || ! isset( $wpdb ) ) {
			return;
		}
		$t    = ZANA_DB::messages_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, body FROM {$t} WHERE session_id = %d AND user_id = %d AND role = 'assistant' AND body LIKE %s", $session_id, $uid, '%' . $wpdb->esc_like( '_DRAFT:' . $id . '|' ) . '%' ), ARRAY_A );   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$body = (string) preg_replace( '/\[(ZANA_DM_DRAFT|ZANA_POST_DRAFT):' . $id . '\|[^\]]*\][\s\S]*?\[\/\1\]/', '(' . str_replace( '$', '\$', $note ) . ')', (string) $row['body'] );
			$wpdb->update( $t, array( 'body' => $body ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
		}
	}

	/** admin-ajax: the Send press, and the Post press. */
	public static function ajax_confirm(): void {
		check_ajax_referer( ZANA_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( ! class_exists( 'ZANA_REST' ) || ! ZANA_REST::can_access() ) {
			wp_send_json_error( array( 'message' => __( 'The chat is not available on this account.', 'zorderz' ) ), 403 );
		}
		$sid = absint( wp_unslash( $_POST['session_id'] ?? 0 ) );   // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$id  = sanitize_key( wp_unslash( (string) ( $_POST['id'] ?? '' ) ) );   // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$r   = self::confirm( $uid, $sid, $id );
		if ( preg_match( '/^[a-f0-9]{32}$/', $id ) && ( ! empty( $r['success'] ) || 'already_sent' === ( $r['code'] ?? '' ) ) ) {
			self::settle( $sid, $uid, $id, ! empty( $r['success'] ) && empty( $r['channel'] ) ? __( 'Message sent.', 'zorderz' ) : $r['message'] );
		}
		if ( empty( $r['success'] ) ) {
			wp_send_json_error( $r );
		}
		wp_send_json_success( $r );
	}
}
