<?php
/**
 * ZIM_Messages
 *
 * Message CRUD — post, edit (5-min window), soft-delete, fetch.
 *
 * WRITE PATH: post() → inserts row → ZIM_Mentions::reconcile() → returns
 * the set of newly-mentioned users → ZIM_Notifications::queue() fires a
 * push per user (respecting quiet hours).
 *
 * EDIT WINDOW (design rule 3):
 *   - Authors can edit for 5 minutes after send.
 *   - Edit re-runs mention parser, but ZIM_Mentions::reconcile() only
 *     triggers pushes for NEWLY-added users. Existing mentioned users get
 *     nothing. Removed mentions are audit-stamped but never notify.
 *
 * SOFT-DELETE (design rule 4):
 *   - Sets deleted_at + deleted_by_user_id.
 *   - Body preserved in the row for audit / subpoena / admin undelete.
 *   - Rendered body is "[deleted by user at HH:MM]".
 *   - Mention rows preserved (never physically removed). Preserves notification
 *     history integrity.
 *   - Attachment files purged 30 days later by cron (see ZIM_Attachments).
 *
 * NO-CACHE CONTRACT:
 *   Messages are returned directly from wp_zim_messages on every poll. We
 *   do NOT write message bodies to transients, wp_cache_set(), or any
 *   persistent cache.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Messages {

	/** The body as stored (after kses), or '' for a missing or deleted message. */
	public static function stored_body( $message_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT body, deleted_at FROM {$wpdb->prefix}zim_messages WHERE id = %d",
			(int) $message_id
		) );
		return ( $row && empty( $row->deleted_at ) ) ? (string) $row->body : '';
	}

	/** The message that came from this letter (post()), also a deleted one, or 0. */
	public static function of_letter( $letter ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}zim_messages WHERE letter_hash = %s", (string) $letter ) );
	}

	/**
	 * Post a new message.
	 *
	 * @param int    $conversation_id
	 * @param int    $author_user_id
	 * @param string $body
	 * @param int[]  $attachment_ids  wp_zim_attachments.id list (already uploaded)
	 * @param string $letter  the email it came from, hashed (ZIM_Email_Reply), or ''. The database holds a letter once, so
	 *                        it is posted once: the second time the answer is the error zim_letter_known (data: the message)
	 * @return array|WP_Error  on success: [ 'message_id', 'mentioned_user_ids' ]
	 */
	public static function post( $conversation_id, $author_user_id, $body, $attachment_ids = array(), $letter = '' ) {
		global $wpdb;

		$conversation_id = (int) $conversation_id;
		$author_user_id  = (int) $author_user_id;
		$body            = wp_unslash( (string) $body ); // WordPress adds slashes to request data.

		// First of all, and before wp_kses_post() below: the same chokepoint for an author in Privacy View, whatever the
		// caller (the composer, the chat's send, an email reply, REST, another app): only its direct conversation with
		// the administrator chosen for it, text only, starting with its prefix.
		if ( class_exists( 'ZIM_Privacy_View' ) && ZIM_Privacy_View::on( $author_user_id ) ) {
			if ( ! ZIM_Privacy_View::conversation_ok( $conversation_id, $author_user_id ) ) {
				return new WP_Error( 'zim_privacy_view', 'This account may post only in its conversation with the administrator chosen for it.' );
			}
			if ( array_filter( array_map( 'intval', (array) $attachment_ids ) ) ) {
				return new WP_Error( 'zim_text_only', 'Text only from this account.' );
			}
			$body = ZIM_Privacy_View::body( $body );
		}

		// A player of a video site this business chose (ZIM_Videos) becomes a
		// plain-text [zdz-video] token BEFORE sanitization: neither <iframe> nor <script>
		// survives kses, and the token carries only the numeric video id + chapter list,
		// which wp_kses_post() leaves alone. Any other iframe is NOT recognized and falls
		// through to the kses call below, which strips it. This runs AHEAD of kses and does not relax it.
		$body            = self::extract_video_embeds( $body );
		// Server-side sanitize at the single write chokepoint: a stored body can never carry
		// <script>/on*-handlers, whatever the client-side DOMPurify (loaded from a CDN) does.
		// Markdown chars (* _ # ` etc.) and safe formatting tags survive kses untouched.
		$body            = wp_kses_post( self::keep_typed_brackets( $body ) );

		// Membership check is the caller's job (AJAX gate).

		// Read-only roles (the shared device `zdz_general`) can never post. This
		// is the single model-layer chokepoint every write funnels through (AJAX
		// zim_post, the REST /post route the assistant's "post to #channel"
		// uses, email replies, zim_dm_send and any future caller), so a
		// forgotten gate at a higher layer cannot re-open a send path for the
		// shared account: the capability is removed, not merely discouraged.
		if ( function_exists( 'zim_user_can_write' ) && ! zim_user_can_write( $author_user_id ) ) {
			return new WP_Error(
				'zim_read_only',
				'This account has read-only messaging access and cannot send messages.'
			);
		}

		// Announcements channel: admins only.
		$conv = $wpdb->get_row( $wpdb->prepare(
			"SELECT kind, is_announcements FROM {$wpdb->prefix}zim_conversations WHERE id = %d",
			$conversation_id
		) );
		if ( ! $conv ) {
			return new WP_Error( 'zim_no_conversation', 'Conversation not found.' );
		}
		if ( ! empty( $conv->is_announcements )
		     && ! ZIM_Membership::is_channel_admin( $author_user_id, $conversation_id ) ) {
			return new WP_Error( 'zim_announcements_admin_only', 'Only admins can post in #announcements.' );
		}

		// Empty bodies allowed only if there's at least one attachment.
		$trimmed = trim( $body );
		if ( '' === $trimmed && empty( $attachment_ids ) ) {
			return new WP_Error( 'zim_empty_message', 'Message is empty.' );
		}

		$now = current_time( 'mysql', true );

		$row = array(
			'conversation_id' => $conversation_id,
			'author_user_id'  => $author_user_id,
			'body'            => $body,
			'created_at'      => $now,
		);
		if ( '' !== $letter ) {
			$known = self::of_letter( $letter );
			if ( $known > 0 ) {
				return new WP_Error( 'zim_letter_known', 'This email is in the conversation already.', $known );
			}
			$row['letter_hash'] = $letter;
			$loud               = $wpdb->suppress_errors( true ); // that another reader posts it in this moment is no fault to print
		}
		$ok = $wpdb->insert( $wpdb->prefix . 'zim_messages', $row, array( '%d','%d','%s','%s','%s' ) );
		if ( '' !== $letter ) {
			$wpdb->suppress_errors( $loud );
			$known = false === $ok ? self::of_letter( $letter ) : 0;
			if ( $known > 0 ) {
				return new WP_Error( 'zim_letter_known', 'This email is in the conversation already.', $known );
			}
		}
		if ( false === $ok ) {
			return new WP_Error( 'zim_insert_failed', 'Failed to store message.' );
		}
		$message_id = (int) $wpdb->insert_id;

		// Bump conversation last_message_at — drives sidebar ordering.
		$wpdb->update(
			$wpdb->prefix . 'zim_conversations',
			array( 'last_message_at' => $now ),
			array( 'id' => $conversation_id ),
			array( '%s' ),
			array( '%d' )
		);

		// Bind attachments to the message. Verify the caller owns them.
		if ( ! empty( $attachment_ids ) ) {
			ZIM_Attachments::bind_to_message( $attachment_ids, $message_id, $author_user_id );
		}

		// Author's read cursor advances automatically — they've "seen" their own msg.
		ZIM_Channels::mark_read( $conversation_id, $author_user_id, $message_id );

		// Mention pipeline — parse, filter to conversation members, reconcile, queue pushes.
		$mentioned_logins = ZIM_Mentions::parse( $body );
		$mentioned_ids    = ZIM_Mentions::resolve_for_conversation( $mentioned_logins, $conversation_id );
		$reconcile        = ZIM_Mentions::reconcile( $message_id, $mentioned_ids );

		// Queue pushes only for newly-added mentions (none on first-post since
		// reconcile is called fresh). Also queue a first-unread push per
		// non-author member when policy permits.
		if ( ! empty( $reconcile['added'] ) ) {
			foreach ( $reconcile['added'] as $uid ) {
				ZIM_Notifications::queue_mention( (int) $uid, $conversation_id, $message_id, $author_user_id );
			}
		}

		// First-unread push — fires ONLY if this is the first message in an
		// otherwise-read conversation for that user. Not per message (design rule 7
		// intent: not spammy).
		ZIM_Notifications::maybe_queue_first_unread( $conversation_id, $message_id, $author_user_id );

		// Action-only audit log for traceability.
		// We log that a send happened (actor, conversation_id, message_id,
		// byte-length, attachment-count, mention-count), but NEVER the
		// message body itself. This gives compliance/HR-type traceability
		// without storing conversation content in the audit stream.
		if ( class_exists( 'ZDZ_Admin_Dashboard' )
		     && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action(
				(int) $author_user_id,
				'zim_message_sent',
				sprintf( 'Sent message in conversation #%d', $conversation_id ),
				'zdz-internal-messaging',
				array(
					'conversation_id' => (int) $conversation_id,
					'message_id'      => (int) $message_id,
					'body_bytes'      => strlen( (string) $body ),
					'attachment_count'=> is_array( $attachment_ids ) ? count( $attachment_ids ) : 0,
					'mention_count'   => is_array( $mentioned_ids ) ? count( $mentioned_ids ) : 0,
				)
			);
		}

		// Other apps may act on a new message: `zim_message_posted` ( message id, conversation id, author's user id ).
		// It fires after the message is stored, so nothing a listener does can undo the send, and a listener's own
		// trouble never fails it.
		if ( function_exists( 'do_action' ) ) {
			try {
				do_action( 'zim_message_posted', $message_id, $conversation_id, $author_user_id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		return array(
			'message_id'         => $message_id,
			'mentioned_user_ids' => $mentioned_ids,
		);
	}

	/**
	 * Edit an existing message. Only the author, only within the edit window.
	 * Re-runs mention parser; reconcile() determines who (if anyone) gets a
	 * fresh push.
	 */
	public static function edit( $message_id, $author_user_id, $new_body ) {
		global $wpdb;

		$new_body = wp_unslash( (string) $new_body );
		// The edit path is a write chokepoint too: the video token, then the same
		// server-side sanitize as post(). Markdown and
		// safe formatting survive kses; injected <script>/on*-handlers do not.
		$new_body = self::extract_video_embeds( $new_body );
		$new_body = wp_kses_post( self::keep_typed_brackets( $new_body ) );

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, conversation_id, author_user_id, created_at, deleted_at
			   FROM {$wpdb->prefix}zim_messages WHERE id = %d",
			(int) $message_id
		) );
		if ( ! $row ) {
			return new WP_Error( 'zim_not_found', 'Message not found.' );
		}
		if ( (int) $row->author_user_id !== (int) $author_user_id ) {
			return new WP_Error( 'zim_not_author', 'Only the author can edit.' );
		}
		if ( ! empty( $row->deleted_at ) ) {
			return new WP_Error( 'zim_deleted', 'Cannot edit deleted message.' );
		}
		$age = time() - strtotime( $row->created_at . ' UTC' );
		if ( $age > ZIM_EDIT_WINDOW_SECONDS ) {
			return new WP_Error( 'zim_edit_window_closed', 'Edit window has closed.' );
		}
		if ( '' === trim( $new_body ) ) {
			return new WP_Error( 'zim_empty_message', 'Message is empty.' );
		}

		$wpdb->update(
			$wpdb->prefix . 'zim_messages',
			array(
				'body'      => $new_body,
				'edited_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $message_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		// A number edited out of the message is no longer shared.
		if ( class_exists( 'ZIM_Doc_Shares' ) ) {
			ZIM_Doc_Shares::prune_for_message( (int) $message_id, $new_body, (int) $author_user_id );
		}

		// Mention reconciliation (design rule 3): only `added` fires pushes.
		$mentioned_logins = ZIM_Mentions::parse( $new_body );
		$mentioned_ids    = ZIM_Mentions::resolve_for_conversation( $mentioned_logins, (int) $row->conversation_id );
		$reconcile        = ZIM_Mentions::reconcile( (int) $message_id, $mentioned_ids );

		if ( ! empty( $reconcile['added'] ) ) {
			foreach ( $reconcile['added'] as $uid ) {
				ZIM_Notifications::queue_mention(
					(int) $uid,
					(int) $row->conversation_id,
					(int) $message_id,
					(int) $author_user_id
				);
			}
		}

		return array( 'message_id' => (int) $message_id, 'reconcile' => $reconcile );
	}

	/**
	 * Soft-delete. Authors delete their own; admins can delete any.
	 * Cancels pending queued pushes for this message (see Notifications).
	 */
	public static function soft_delete( $message_id, $actor_user_id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, conversation_id, author_user_id, deleted_at
			   FROM {$wpdb->prefix}zim_messages WHERE id = %d",
			(int) $message_id
		) );
		if ( ! $row ) {
			return new WP_Error( 'zim_not_found', 'Message not found.' );
		}
		if ( ! empty( $row->deleted_at ) ) {
			return true; // already deleted — idempotent
		}

		$is_author = ( (int) $row->author_user_id === (int) $actor_user_id );
		$is_admin  = ZIM_Membership::is_channel_admin( $actor_user_id, (int) $row->conversation_id );
		if ( ! $is_author && ! $is_admin ) {
			return new WP_Error( 'zim_not_permitted', 'Not permitted to delete this message.' );
		}

		$wpdb->update(
			$wpdb->prefix . 'zim_messages',
			array(
				'deleted_at'         => current_time( 'mysql', true ),
				'deleted_by_user_id' => (int) $actor_user_id,
			),
			array( 'id' => (int) $message_id ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		// Cancel any queued-but-not-yet-fired notifications tied to this message.
		ZIM_Notifications::cancel_for_message( (int) $message_id );

		// A deleted message shares nothing any more: a share is for that one occasion.
		if ( class_exists( 'ZIM_Doc_Shares' ) ) {
			ZIM_Doc_Shares::revoke_for_message( (int) $message_id, (int) $actor_user_id );
		}

		// Audit admin force-deletes (not self-deletes — those are user action).
		// Theme contract: ZDZ_Admin_Dashboard::log_action( $user_id, $action_type, $detail, $app_id, $meta )
		// — global namespace, not \Zorderz\.
		if ( $is_admin && ! $is_author ) {
			if ( class_exists( 'ZDZ_Admin_Dashboard' )
			     && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				ZDZ_Admin_Dashboard::log_action(
					(int) $actor_user_id,
					'zim_admin_force_delete_message',
					sprintf(
						'Admin force-deleted message %d in conversation %d (original author %d)',
						(int) $message_id,
						(int) $row->conversation_id,
						(int) $row->author_user_id
					),
					'zdz-internal-messaging',
					array(
						'message_id'      => (int) $message_id,
						'conversation_id' => (int) $row->conversation_id,
						'original_author' => (int) $row->author_user_id,
					)
				);
			}
		}

		return true;
	}

	/**
	 * Fetch up to $limit messages with id > $since_id in the given conversation.
	 * The polling endpoint calls this on every tick.
	 *
	 * Returns messages in chronological order. Each row is hydrated with
	 * author display name, attachments, and mentions — one extra query per
	 * (attachments / mentions) batch, N+1 avoided.
	 */
	public static function fetch_since( $conversation_id, $since_id, $limit = 50 ) {
		global $wpdb;

		$conversation_id = (int) $conversation_id;
		$since_id        = (int) $since_id;
		$limit           = max( 1, min( 50, (int) $limit ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, conversation_id, author_user_id, body,
			        created_at, edited_at, deleted_at, deleted_by_user_id
			   FROM {$wpdb->prefix}zim_messages
			  WHERE conversation_id = %d AND id > %d
			  ORDER BY id ASC
			  LIMIT %d",
			$conversation_id,
			$since_id,
			$limit
		), ARRAY_A );

		return self::hydrate( $rows );
	}

	/** One message as the page draws it, or null. */
	public static function one( $message_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, conversation_id, author_user_id, body,
			        created_at, edited_at, deleted_at, deleted_by_user_id
			   FROM {$wpdb->prefix}zim_messages WHERE id = %d",
			(int) $message_id
		), ARRAY_A );
		return $row ? ( self::hydrate( array( $row ) )[0] ?? null ) : null;
	}

	/**
	 * Messages the reader already has (id up to $up_to_id) that were edited or deleted since $since_ts: a correction
	 * ("Thursday, not Friday") reaches a conversation that is open on somebody's screen. Looks at the newest 100.
	 */
	public static function fetch_changed( $conversation_id, $up_to_id, $since_ts ) {
		global $wpdb;
		$since_ts = (int) $since_ts;
		if ( (int) $up_to_id <= 0 || $since_ts <= 0 ) {
			return array();
		}
		$since = gmdate( 'Y-m-d H:i:s', $since_ts );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, conversation_id, author_user_id, body,
			        created_at, edited_at, deleted_at, deleted_by_user_id
			   FROM {$wpdb->prefix}zim_messages
			  WHERE conversation_id = %d AND id <= %d
			  ORDER BY id DESC
			  LIMIT 100",
			(int) $conversation_id,
			(int) $up_to_id
		), ARRAY_A );
		$rows  = array_filter( (array) $rows, static function ( $r ) use ( $since ) {
			return (string) $r['edited_at'] >= $since || (string) $r['deleted_at'] >= $since;
		} );
		return self::hydrate( array_reverse( array_values( $rows ) ) );
	}

	/**
	 * Fetch a page of historical messages (scroll-back). Returns messages
	 * older than $before_id, newest-first, most-recent-first in the returned
	 * array (frontend reverses before prepending).
	 */
	public static function fetch_before( $conversation_id, $before_id, $limit = 50 ) {
		global $wpdb;

		$conversation_id = (int) $conversation_id;
		$before_id       = (int) $before_id;
		$limit           = max( 1, min( 50, (int) $limit ) );

		$where_before = $before_id > 0 ? $wpdb->prepare( 'AND id < %d', $before_id ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, conversation_id, author_user_id, body,
			        created_at, edited_at, deleted_at, deleted_by_user_id
			   FROM {$wpdb->prefix}zim_messages
			  WHERE conversation_id = %d {$where_before}
			  ORDER BY id DESC
			  LIMIT %d",
			$conversation_id,
			$limit
		), ARRAY_A );

		// Return chronological for the UI.
		$rows = array_reverse( $rows );
		return self::hydrate( $rows );
	}

	/**
	 * "<rosa@example.com>", "<customer>", "<https://…>": something a person typed or pasted between angle brackets, not
	 * markup. The sanitizer would take it for an unknown tag and drop it, words and all; written as &lt; it stays what
	 * was typed. Every name that IS an HTML element keeps going to the sanitizer as before. PURE.
	 */
	public static function keep_typed_brackets( $body ) {
		$body = (string) $body;
		if ( false === strpos( $body, '<' ) ) {
			return $body;
		}
		static $elements = null;
		if ( null === $elements ) {
			$elements = array_flip( explode( ' ', 'a abbr acronym address applet area article aside audio b base basefont bdi bdo bgsound big blink blockquote body br button canvas caption center cite code col colgroup command content data datalist dd del details dfn dialog dir div dl dt element em embed fieldset figcaption figure font footer form frame frameset h1 h2 h3 h4 h5 h6 head header hgroup hr html i iframe image img input ins isindex kbd keygen label legend li link listing main map mark marquee math menu menuitem meta meter multicol nav nextid nobr noembed noframes noscript object ol optgroup option output p param picture plaintext portal pre progress q rb rp rt rtc ruby s samp script search section select shadow slot small source spacer span strike strong style sub summary sup svg table tbody td template textarea tfoot th thead time title tr track tt u ul var video wbr xmp xml' ) );
		}
		return (string) preg_replace_callback(
			'#<(/?)([a-z][^\s<>/]*)#i',
			static function ( $m ) use ( $elements ) {
				$name = strtolower( $m[2] );
				// A name with a dash or a namespace colon could be a custom or an SVG element: the sanitizer decides.
				return isset( $elements[ $name ] ) || preg_match( '/^[a-z][a-z0-9]*[-:][a-z0-9:-]*$/', $name ) && ! preg_match( '#^(?:https?|mailto|tel):#', $name )
					? $m[0]
					: '&lt;' . $m[1] . $m[2];
			},
			$body
		);
	}

	/** What the author typed, for the edit box: the stored text with its four entities read as characters. PURE. */
	public static function typed( $stored ) {
		return str_replace( array( '&lt;', '&gt;', '&quot;', '&amp;' ), array( '<', '>', '"', '&' ), (string) $stored );
	}

	/**
	 * Hydrate raw message rows with author name, attachments, and mentions.
	 * Also handles the [deleted by user at HH:MM] display-body rewrite.
	 */
	private static function hydrate( $rows ) {
		if ( empty( $rows ) ) {
			return array();
		}

		// Collect ids and authors.
		$message_ids = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$author_ids  = array_unique( array_map( 'intval', wp_list_pluck( $rows, 'author_user_id' ) ) );

		// Batch-load display names.
		$authors = array();
		foreach ( $author_ids as $uid ) {
			$u = get_userdata( $uid );
			$authors[ $uid ] = array(
				'id'    => $uid,
				'name'  => $u ? $u->display_name : __( 'Someone who left', 'zorderz' ),
				'login' => $u ? $u->user_login   : '',
			);
		}

		// Batch attachments + mentions.
		// Not even read for an account in Privacy View (reading one can mint its download token).
		$pv                     = class_exists( 'ZIM_Privacy_View' ) && ZIM_Privacy_View::on();
		$attachments_by_message = $pv ? array() : ZIM_Attachments::for_messages( $message_ids );
		$mentions_by_message    = ZIM_Mentions::for_messages( $message_ids );
		// The chat turn each of the viewer's own messages came from (ZIM_DM_Send), shown to them alone.
		$from_chat = class_exists( 'ZIM_DM_Send' ) ? ZIM_DM_Send::sources_for_viewer( get_current_user_id(), $rows ) : array();

		$out = array();
		foreach ( $rows as $r ) {
			$mid        = (int) $r['id'];
			$is_deleted = ! empty( $r['deleted_at'] );
			$body_out   = $is_deleted
				? self::deleted_placeholder( $r['deleted_at'] )
				: (string) $r['body'];

			// On soft-delete, hide attachments from UI but keep metadata.
			$attachments = ( $is_deleted || $pv ) ? array() : ( $attachments_by_message[ $mid ] ?? array() );

			$out[] = array(
				'id'              => $mid,
				'conversation_id' => (int) $r['conversation_id'],
				'author'          => $authors[ (int) $r['author_user_id'] ] ?? array(
					'id' => (int) $r['author_user_id'], 'name' => __( 'Someone who left', 'zorderz' ), 'login' => '',
				),
				'body'            => $body_out,
				'body_raw'        => $is_deleted ? '' : self::typed( $r['body'] ),
				'created_at'      => self::iso( $r['created_at'] ),
				'edited_at'       => $r['edited_at'] ? self::iso( $r['edited_at'] ) : null,
				'deleted'         => $is_deleted,
				'attachments'     => $attachments,
				'mentions'        => $mentions_by_message[ $mid ] ?? array(),
				'can_edit_until'  => $is_deleted
					? null
					: self::iso_from_ts( strtotime( $r['created_at'] . ' UTC' ) + ZIM_EDIT_WINDOW_SECONDS ),
				'from_chat'       => $from_chat[ $mid ] ?? null, // only ever set on the viewer's own message
			);
		}
		return $out;
	}

	private static function deleted_placeholder( $deleted_at_utc ) {
		$ts = strtotime( $deleted_at_utc . ' UTC' );
		if ( ! $ts ) {
			return '*[deleted by user]*';
		}
		// Localize to site timezone for display.
		$local = wp_date( 'H:i', $ts );
		return sprintf( '*[deleted by user at %s]*', $local );
	}

	private static function iso( $mysql_dt ) {
		if ( empty( $mysql_dt ) ) {
			return null;
		}
		$ts = strtotime( $mysql_dt . ' UTC' );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	private static function iso_from_ts( $ts ) {
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/* ═════════════════════════════════════════════════════════════════════
	 * Video embed — trusted-origin distillation.
	 *
	 * A video copied from a web page (a player + a clickable chapter
	 * list, marked up with the classes embed_classes() names) cannot survive the write
	 * chokepoint: wp_kses_post() strips <iframe>/<script>/<style> and the client
	 * DOMPurify re-strips on render, so the seeking script never runs and the raw
	 * chapter links fall through as blocked popups. Rather than WEAKEN either
	 * sanitizer, we recognize ONLY the player of a known video site and distil
	 * it — BEFORE kses — to a plain-text token:
	 *
	 *     [zdz-video]<hex>[/zdz-video]
	 *
	 * where <hex> is bin2hex(JSON) carrying ONLY the video's id, the key of an
	 * unlisted one, the site when it is not Vimeo, and the chapter list (seconds +
	 * label). The token is plain text: it passes wp_kses_post() untouched and is
	 * rebuilt on the client by wireVideoEmbeds() at that site's own fixed address.
	 *
	 * SECURITY:
	 *   - Runs strictly AHEAD of wp_kses_post(); the kses call is unchanged.
	 *   - An iframe whose origin is NOT on the list is left in place
	 *     and stripped by kses. Never an arbitrary iframe src.
	 *   - The video id has to have the shape that site's ids have; the key is alphanumeric.
	 *   - Which sites there are, and which play here: ZIM_Videos.
	 * ═════════════════════════════════════════════════════════════════════ */

	/**
	 * Distil the players of the chosen video sites in a raw body to [zdz-video] tokens.
	 *
	 * @param string $body  raw message body (pre-sanitization)
	 * @return string       body with those players replaced by tokens
	 */
	public static function extract_video_embeds( $body ) {
		$body = (string) $body;
		// Fast path: no iframe means nothing to distil; the body is unchanged and
		// kses handles it as any other text.
		if ( '' === $body || false === stripos( $body, '<iframe' ) ) {
			return $body;
		}
		$hosts = ZIM_Videos::hosts();
		if ( empty( $hosts ) ) {
			return $body;
		}

		$tokenized = false;
		// Bounded loop: each successful pass removes one embed, so it converges.
		for ( $i = 0; $i < 8; $i++ ) {
			list( $body, $did ) = self::tokenize_one_video( $body, $hosts );
			if ( ! $did ) {
				break;
			}
			$tokenized = true;
		}

		if ( $tokenized ) {
			// A chat message that pasted a video embed carries no legitimate
			// <script>/<style>; drop them (content included) so the distilled
			// message is clean. kses would neutralize the tags regardless — this
			// just avoids leaving the embed's inert script/style source as text.
			$body = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $body );
			$body = preg_replace( '#<script\b[^>]*/\s*>#i', '', $body );
			$body = preg_replace( '#<style\b[^>]*>.*?</style>#is', '', $body );
			// Strip any stray producer scaffolding not absorbed with a container.
			$cls  = self::embed_classes();
			$body = preg_replace( '#<a\b[^>]*\bclass\s*=\s*("|\')[^"\']*\b' . preg_quote( $cls['chapter'], '#' ) . '\b[^"\']*\1[^>]*>.*?</a>#is', '', $body );
			$body = preg_replace( '#<p\b[^>]*\bclass\s*=\s*("|\')[^"\']*\b' . preg_quote( $cls['heading'], '#' ) . '\b[^"\']*\1[^>]*>.*?</p>#is', '', $body );
		}

		return $body;
	}

	/** Option holding the class names the business's own video pages use (Identity Pack mappings.yml messaging.video_embed_classes). */
	const VIDEO_CLASSES_OPT = 'zim_video_embed_classes';

	/** Core's own class names for a chapter embed. */
	const VIDEO_CLASSES = array( 'embed' => 'zdz-video-embed', 'chapter' => 'zdz-video-chapter', 'heading' => 'zdz-video-heading', 'title' => 'zdz-video-title' );

	/** One class name as Messaging accepts it: letters, digits, "-" and "_", starting with a letter, or ''. */
	public static function clean_class_name( $v ) {
		$x = is_string( $v ) ? trim( $v ) : '';
		return preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,40}$/', $x ) ? $x : '';
	}

	/**
	 * The class names a chapter embed is marked up with: its container, a chapter link, the heading over the list and a
	 * chapter's title. Core's are its own (zdz-video-*); a business whose pages come from another producer names that
	 * producer's classes in its Identity Pack (mappings.yml messaging.video_embed_classes, option
	 * zim_video_embed_classes), and code with the zim_video_embed_classes filter. Letters, digits, "-" and "_" only, so
	 * a class name never changes a pattern.
	 *
	 * @return array{embed:string,chapter:string,heading:string,title:string}
	 */
	private static function embed_classes() {
		$d   = self::VIDEO_CLASSES;
		$own = function_exists( 'get_option' ) ? get_option( self::VIDEO_CLASSES_OPT, array() ) : array();
		foreach ( is_array( $own ) ? $own : array() as $k => $v ) {
			if ( isset( $d[ $k ] ) && '' !== self::clean_class_name( $v ) ) {
				$d[ $k ] = self::clean_class_name( $v );
			}
		}
		$c = function_exists( 'apply_filters' ) ? apply_filters( 'zim_video_embed_classes', $d ) : $d;
		foreach ( $d as $k => $v ) {
			$x       = is_array( $c ) && isset( $c[ $k ] ) ? self::clean_class_name( $c[ $k ] ) : '';
			$d[ $k ] = '' !== $x ? $x : $v;
		}
		return $d;
	}

	/** Registers mappings.yml messaging.video_embed_classes and messaging.video_hosts on the Identity Pack's consumer registry. */
	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$consumers['messaging-video'] = ZDZ_Identity_Pack::option_consumer( __( 'Messaging', 'zorderz' ), 'mappings', array( 'messaging.video_embed_classes' ), array( __CLASS__, 'plan_video_classes' ) );
		$consumers['messaging-video-sites'] = ZDZ_Identity_Pack::option_consumer( __( 'Messaging', 'zorderz' ), 'mappings', array( 'messaging.video_hosts' ), array( 'ZIM_Videos', 'plan' ) );
		return $consumers;
	}

	/**
	 * mappings.yml messaging.video_embed_classes { embed, chapter, heading, title } → the class names the business's
	 * own pages use around a video and its chapters, so a pasted chapter list is read. Any of the four may be given; the rest stay
	 * Core's. Each is one class name: letters, digits, "-" and "_", starting with a letter.
	 */
	public static function plan_video_classes( array $data ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'messaging.video_embed_classes';
		$raw  = $data[ $path ] ?? null;
		if ( ! is_array( $raw ) || ! $raw ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'Give the class names as embed, chapter, heading and title.' );
			return $plan;
		}
		$ok = array();
		foreach ( $raw as $k => $v ) {
			if ( ! is_string( $k ) || ! isset( self::VIDEO_CLASSES[ $k ] ) ) {
				$plan['refused'][] = array( 'path' => $path . '.' . $k, 'why' => 'Not a setting here (known: embed, chapter, heading, title).' );
			} elseif ( '' === self::clean_class_name( $v ) ) {
				$plan['refused'][] = array( 'path' => $path . '.' . $k, 'why' => 'One class name: letters, digits, "-" and "_", starting with a letter.' );
			} else {
				$ok[ $k ] = self::clean_class_name( $v );
			}
		}
		if ( $ok ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, self::VIDEO_CLASSES_OPT, $ok );
		}
		return $plan;
	}

	/**
	 * Tokenize the first player of a chosen site found. Prefers a full embed
	 * container (player + chapters); otherwise a bare trusted iframe.
	 *
	 * @return array{0:string,1:bool}  [ new body, whether an embed was tokenized ]
	 */
	private static function tokenize_one_video( $body, array $hosts ) {
		// 1) A full embed container (player + chapter list together).
		$cls = self::embed_classes();
		if ( preg_match(
			'/<div\b[^>]*\bclass\s*=\s*("|\')[^"\']*\b' . preg_quote( $cls['embed'], '/' ) . '\b[^"\']*\1[^>]*>/i',
			$body, $m, PREG_OFFSET_CAPTURE
		) ) {
			$open_start = (int) $m[0][1];
			$end        = self::match_div_container_end( $body, $open_start );
			if ( false !== $end ) {
				$container = substr( $body, $open_start, $end - $open_start );
				$token     = self::build_token_from_html( $container, $hosts );
				if ( null !== $token ) {
					// Absorb trailing whitespace + the producer's <style>/<script>
					// blocks (and HTML comments) that follow the container.
					$tail = substr( $body, $end );
					if ( preg_match(
						'/^(?:\s*(?:<style\b[^>]*>.*?<\/style>|<script\b[^>]*>.*?<\/script>|<script\b[^>]*\/\s*>|<!--.*?-->))*\s*/is',
						$tail, $tm
					) ) {
						$end += strlen( $tm[0] );
					}
					$body = substr( $body, 0, $open_start ) . $token . substr( $body, $end );
					return array( $body, true );
				}
			}
		}

		// 2) A bare trusted iframe (the site's own share code, no chapters).
		if ( preg_match_all( '/<iframe\b[^>]*>(?:.*?<\/iframe>)?/is', $body, $mm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $mm[0] as $frame ) {
				$frame_html = $frame[0];
				$frame_off  = (int) $frame[1];
				$parsed     = self::parse_video_iframe( $frame_html, $hosts );
				if ( null !== $parsed ) {
					$token = self::build_token( $parsed, self::collect_chapters( $body ) );
					$body  = substr( $body, 0, $frame_off ) . $token . substr( $body, $frame_off + strlen( $frame_html ) );
					return array( $body, true );
				}
			}
		}

		return array( $body, false );
	}

	/**
	 * Walk <div>/</div> tags from an opening <div> offset and return the byte
	 * offset just past its matching </div>. Regex cannot balance nesting on its
	 * own; this small depth counter does. Returns false if unbalanced.
	 */
	private static function match_div_container_end( $html, $open_start ) {
		if ( ! preg_match_all( '/<(\/?)div\b[^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE, $open_start ) ) {
			return false;
		}
		$depth = 0;
		foreach ( $tags[0] as $idx => $tag ) {
			$is_close = ( '/' === $tags[1][ $idx ][0] );
			$depth   += $is_close ? -1 : 1;
			if ( 0 === $depth ) {
				return (int) $tag[1] + strlen( $tag[0] );
			}
		}
		return false;
	}

	/**
	 * Build a token from a chunk of HTML that contains a trusted iframe and,
	 * optionally, chapter anchors. Returns null when no trusted iframe.
	 */
	private static function build_token_from_html( $html, array $hosts ) {
		if ( ! preg_match( '/<iframe\b[^>]*>/i', $html, $fm ) ) {
			return null;
		}
		$parsed = self::parse_video_iframe( $fm[0], $hosts );
		if ( null === $parsed ) {
			return null;
		}
		return self::build_token( $parsed, self::collect_chapters( $html ) );
	}

	/**
	 * The video an <iframe> tag plays, or null for anything that is not a player of a chosen site (ZIM_Videos::read()).
	 *
	 * @return array{site:string,id:string,hash:string}|null
	 */
	private static function parse_video_iframe( $iframe_tag, array $hosts ) {
		if ( ! preg_match( '/\bsrc\s*=\s*("|\')(.*?)\1/i', $iframe_tag, $sm ) ) {
			return null;
		}
		return ZIM_Videos::read( html_entity_decode( $sm[2], ENT_QUOTES ), $hosts );
	}

	/**
	 * Collect chapter markers from the chapter anchors: floored seconds + plain-text
	 * label. Labels are tag-stripped here and re-inserted via textContent on the
	 * client, so a hostile label can carry no markup through either layer.
	 *
	 * @return array<int,array{0:int,1:string}>
	 */
	private static function collect_chapters( $html ) {
		$chapters = array();
		$cls      = self::embed_classes();
		if ( preg_match_all(
			'/<a\b[^>]*\bclass\s*=\s*("|\')[^"\']*\b' . preg_quote( $cls['chapter'], '/' ) . '\b[^"\']*\1[^>]*>(.*?)<\/a>/is',
			$html, $am, PREG_SET_ORDER
		) ) {
			foreach ( $am as $a ) {
				$tag   = $a[0];
				$inner = $a[2];
				if ( ! preg_match( '/\bdata-t\s*=\s*("|\')\s*(\d+(?:\.\d+)?)\s*\1/i', $tag, $dm ) ) {
					continue;
				}
				$sec = (int) floor( (float) $dm[2] );
				if ( $sec < 0 ) {
					$sec = 0;
				}
				if ( preg_match( '/<span\b[^>]*\b' . preg_quote( $cls['title'], '/' ) . '\b[^>]*>(.*?)<\/span>/is', $inner, $ttl ) ) {
					$label = $ttl[1];
				} else {
					$label = $inner;
				}
				$label = trim( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES ) );
				if ( '' === $label ) {
					$label = self::clock_label( $sec );
				}
				$chapters[] = array( $sec, $label );
			}
		}
		return $chapters;
	}

	/**
	 * Assemble the [zdz-video] token. Payload keys are terse (v/h/c, and p for a site
	 * other than Vimeo) to keep the hex small; the client mirrors them.
	 */
	private static function build_token( array $video, array $chapters ) {
		$payload = array(
			'v' => (string) $video['id'],
			'h' => (string) $video['hash'],
			'c' => array_values( $chapters ),
		);
		if ( 'vimeo' !== $video['site'] ) {
			$payload['p'] = (string) $video['site'];
		}
		$json = wp_json_encode( $payload );
		if ( ! is_string( $json ) ) {
			return '';
		}
		// Hex is the safest inert carrier: [0-9a-f] survives kses, markdown,
		// DOMPurify and every regex untouched.
		return '[zdz-video]' . bin2hex( $json ) . '[/zdz-video]';
	}

	/** m:ss / h:mm:ss label for a chapter with no title text. */
	private static function clock_label( $sec ) {
		$sec = max( 0, (int) $sec );
		$h   = intdiv( $sec, 3600 );
		$m   = intdiv( $sec % 3600, 60 );
		$s   = $sec % 60;
		return $h > 0
			? sprintf( '%d:%02d:%02d', $h, $m, $s )
			: sprintf( '%d:%02d', $m, $s );
	}
}
