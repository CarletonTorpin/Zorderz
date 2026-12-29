<?php
/**
 * ZIM_Notifications
 *
 * Notification queue and dispatch.
 *
 * QUIET HOURS DEFER, THEY DO NOT DROP (design rule 7):
 *   If a push would fire during a user's quiet hours, we store it in
 *   wp_zim_notification_queue with release_at = end-of-quiet-hours. The
 *   per-minute cron picks it up at that time. Multiple queued items collapse
 *   into a single digest push at release time.
 *
 * FIRE POLICY:
 *   Pushes fire ONLY on:
 *     (a) @mentions, OR
 *     (b) the first unread message in an otherwise-read conversation.
 *   Not on every incoming message. Queue-level dedup keeps it quiet.
 *
 * EMAIL FALLBACK:
 *   Users who declined Web Push (zero subscription rows) receive an email
 *   digest instead. Throttled to once per 30 minutes per (user, conversation).
 *   The 30 minutes begin with an email that went; one the mail service refuses is
 *   tried twice more (EMAIL_AGAIN).
 *
 * ONCE EACH: a run marks a notice as gone out before it sends it (claim()), so two
 *   runs at the same time send it once, and one that stops in the middle does not
 *   begin with the same notice every minute.
 *
 * SOFT-DELETE CANCELLATION (design rule 4):
 *   When a message is soft-deleted, its queued-but-not-yet-fired notifications
 *   are cancelled (cancelled_at set). Pushes we already fired can't be
 *   recalled — that's fine; the user clicks through and sees the placeholder.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Notifications {

	const OPT_QUIET_HOURS_PREFIX = 'zim_quiet_hours_';
	const META_LAST_EMAIL_PREFIX = 'zim_last_email_convo_';

	/** After how many minutes an email the mail service refused is tried again: the first time, the second time. */
	const EMAIL_AGAIN = array( 10, 60 );

	/**
	 * Queue a push for an @mention.
	 */
	public static function queue_mention( $user_id, $conversation_id, $message_id, $author_user_id ) {
		$payload = array(
			'kind'           => 'mention',
			'author_user_id' => (int) $author_user_id,
		);
		self::queue( (int) $user_id, (int) $conversation_id, (int) $message_id, 'mention', $payload );
	}

	/**
	 * Queue a "first unread in this conversation" push for every non-author
	 * member who was caught up (last_read_message_id == previous head).
	 */
	public static function maybe_queue_first_unread( $conversation_id, $new_message_id, $author_user_id ) {
		global $wpdb;
		$conversation_id = (int) $conversation_id;
		$author_user_id  = (int) $author_user_id;
		$new_message_id  = (int) $new_message_id;

		// Find members who were caught up — their last_read_message_id is the
		// most recent message before this one (or 0 and no messages existed).
		$prev_max = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(MAX(id), 0) FROM {$wpdb->prefix}zim_messages
			  WHERE conversation_id = %d AND id < %d",
			$conversation_id,
			$new_message_id
		) );

		$caught_up = $wpdb->get_col( $wpdb->prepare(
			"SELECT user_id FROM {$wpdb->prefix}zim_members
			  WHERE conversation_id = %d
			    AND user_id <> %d
			    AND last_read_message_id >= %d",
			$conversation_id,
			$author_user_id,
			$prev_max
		) );

		foreach ( $caught_up as $uid ) {
			self::queue( (int) $uid, $conversation_id, $new_message_id, 'first_unread', array(
				'kind'           => 'first_unread',
				'author_user_id' => $author_user_id,
			) );
		}
	}

	/**
	 * Queue a notification. Computes release_at based on the recipient's
	 * quiet hours. Returns the queued row's id (ZIM_Notices hands it to the
	 * caller of zim_queue_notice), or 0 when nothing was queued.
	 */
	public static function queue( $user_id, $conversation_id, $message_id, $kind, array $payload ) {
		global $wpdb;
		// An account in Privacy View is never notified: no email (it would carry the message unmasked and a
		// reply-by-email token), no push. It reads its one thread in the app, masked.
		if ( class_exists( 'ZIM_Privacy_View' ) && ZIM_Privacy_View::on( (int) $user_id ) ) {
			return 0;
		}
		$release_at = self::compute_release_at( $user_id );

		$ok = $wpdb->insert(
			$wpdb->prefix . 'zim_notification_queue',
			array(
				'user_id'         => $user_id,
				'conversation_id' => $conversation_id,
				'message_id'      => $message_id,
				'kind'            => $kind,
				'release_at'      => $release_at,
				'created_at'      => current_time( 'mysql', true ),
				'payload_json'    => wp_json_encode( $payload ),
			),
			array( '%d','%d','%d','%s','%s','%s','%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Cancel pending (not-yet-fired) notifications for a message. Used when
	 * the message is soft-deleted before its push left the queue.
	 */
	public static function cancel_for_message( $message_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zim_notification_queue
			    SET cancelled_at = NOW()
			  WHERE message_id = %d AND fired_at IS NULL AND cancelled_at IS NULL",
			(int) $message_id
		) );
	}

	/**
	 * Cron tick (every minute): send all due, un-fired, un-cancelled jobs.
	 * Merges jobs for same (user, conversation) into single digest pushes.
	 */
	public static function dispatch_due() {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT id, user_id, conversation_id, message_id, kind, payload_json
			   FROM {$wpdb->prefix}zim_notification_queue
			  WHERE release_at <= UTC_TIMESTAMP()
			    AND fired_at IS NULL
			    AND cancelled_at IS NULL
			  ORDER BY user_id, conversation_id, id
			  LIMIT 500",
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			return;
		}

		// Group by (user, conversation).
		$groups = array();
		foreach ( $rows as $r ) {
			$key = $r['user_id'] . ':' . $r['conversation_id'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array();
			}
			$groups[ $key ][] = $r;
		}

		foreach ( $groups as $group ) {
			$group = self::claim( $group );
			if ( ! $group ) {
				continue;
			}
			try {
				self::fire_group( $group );
			} catch ( \Throwable $e ) { // one person's notice that breaks something does not hold up the others
				self::dbg( 'a notice stopped with ' . get_class( $e ) . ': user=' . (int) $group[0]['user_id'] . ' conv=' . (int) $group[0]['conversation_id'] );
			}
		}
	}

	/**
	 * Mark these rows as gone out, and answer with the ones that were still waiting: another run may have taken some of
	 * them, and a message may have been deleted since they were read.
	 */
	private static function claim( array $group ) {
		global $wpdb;
		return array_values( array_filter( $group, static function ( $r ) use ( $wpdb ) {
			return 1 === (int) $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}zim_notification_queue
				    SET fired_at = NOW()
				  WHERE id = %d AND fired_at IS NULL AND cancelled_at IS NULL",
				(int) $r['id']
			) );
		} ) );
	}

	/**
	 * Send one group of queued notifications for a single (user,conversation)
	 * as either a single push or a digest, depending on count. The rows are
	 * marked as gone out already (claim()).
	 */
	private static function fire_group( array $group ) {
		global $wpdb;
		$user_id         = (int) $group[0]['user_id'];
		$conversation_id = (int) $group[0]['conversation_id'];

		// Another app's notice has no conversation. ZIM_Notices delivers it (one
		// push, or a digest after quiet hours).
		if ( 0 === $conversation_id ) {
			if ( class_exists( 'ZIM_Notices' ) ) {
				ZIM_Notices::fire( $group );
			}
			return;
		}

		// Verify the recipient still has access and is still a member.
		// (Guards race: user removed from channel while their push was queued.)
		if ( ! zim_user_has_access( $user_id )
		     || ! ZIM_Membership::is_member( $user_id, $conversation_id ) ) {
			return;
		}

		// Read in the app before the notice went out (the two were talking, or quiet hours are over and the person has
		// already looked): nothing is left to tell them.
		$read  = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT last_read_message_id FROM {$wpdb->prefix}zim_members WHERE conversation_id = %d AND user_id = %d",
			$conversation_id,
			$user_id
		) );
		$group = array_values( array_filter( $group, static function ( $r ) use ( $read ) {
			return (int) $r['message_id'] > $read;
		} ) );
		if ( ! $group ) {
			return;
		}

		$conv  = ZIM_Channels::get( $conversation_id );
		$label = self::conversation_label( $conv, $user_id );
		$is_dm = ( $conv && isset( $conv->kind ) && 'dm' === $conv->kind );

		// The first unread message that mentions the person waits here twice: it is told once, as the mention.
		$mentions = array_filter( $group, static function ( $r ) { return 'mention' === $r['kind']; } );
		$tell     = array_merge( $mentions, array_filter( $group, static function ( $r ) use ( $mentions ) {
			return 'mention' !== $r['kind'] && ! in_array( (string) $r['message_id'], array_map( 'strval', array_column( $mentions, 'message_id' ) ), true );
		} ) );

		$mention_count = 0; $unread_count = 0;
		foreach ( $tell as $r ) {
			if ( 'mention' === $r['kind'] ) { $mention_count++; }
			if ( 'first_unread' === $r['kind'] ) { $unread_count++; }
		}

		if ( count( $tell ) === 1 ) {
			$r   = $tell[0];
			$p   = json_decode( (string) $r['payload_json'], true ) ?: array();
			$author = get_userdata( (int) ( $p['author_user_id'] ?? 0 ) );
			$author_name = $author ? $author->display_name : 'Someone';

			$push_payload = array(
				'title' => 'mention' === $r['kind']
					? $author_name . ' mentioned you' . ( $is_dm ? '' : ' in ' . $label )
					: ( $is_dm ? 'New message from ' . $label : 'New message in ' . $label ),
				'body'  => 'Tap to open.',
				'url'   => self::deep_link_url( $conversation_id ),
				'tag'   => 'zim-' . $conversation_id,
				'conversation_id' => $conversation_id,
			);
		} else {
			// Digest.
			$parts = array();
			if ( $mention_count > 0 ) {
				$parts[] = $mention_count . ' ' . _n( 'mention', 'mentions', $mention_count, 'zorderz' );
			}
			if ( $unread_count > 0 ) {
				$parts[] = $unread_count . ' ' . _n( 'message', 'messages', $unread_count, 'zorderz' );
			}
			$push_payload = array(
				'title' => $is_dm ? 'New from ' . $label : 'New activity in ' . $label,
				'body'  => implode( ' · ', $parts ),
				'url'   => self::deep_link_url( $conversation_id ),
				'tag'   => 'zim-' . $conversation_id,
				'conversation_id' => $conversation_id,
			);
		}

		// An email that is tried again: its push went out the first time.
		if ( array_filter( $group, static function ( $r ) { return 0 === self::email_tries( $r ); } ) ) {
			try {
				ZIM_Push::send_to_user( $user_id, $push_payload );
			} catch ( \Throwable $e ) { // the email still goes
				self::dbg( 'a push stopped with ' . get_class( $e ) . ': user=' . $user_id );
			}
		}

		// ── Email delivery ─────────────────────────────────────────
		// DMs email the recipient the ACTUAL message text (plus a
		// reply address that routes a reply back into the DM) REGARDLESS of
		// push-subscription status, because the whole point is reply-by-email.
		// Channels send an email digest ONLY as a
		// fallback for users with no active push subscription.
		self::dbg( sprintf(
			'fire_group: user=%d conv=%d kind=%s group_size=%d',
			$user_id, $conversation_id, ( $conv && isset( $conv->kind ) ? $conv->kind : '??' ), count( $group )
		) );

		if ( $is_dm ) {
			// One rich DM email covering this (user, conversation) group. Quiet
			// hours are already honoured: these jobs only fire once release_at
			// has passed. Per-conversation 30-min cooldown still applies so a
			// burst of DMs doesn't fan out into a pile of emails.
			$done = self::maybe_send_dm_email( $user_id, $conversation_id, $group, $label );
		} else {
			// Channel fallback: email only when there is no push.
			$has_push = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}zim_push_subscriptions WHERE user_id = %d",
				$user_id
			) );
			$done = 0 !== $has_push || self::maybe_send_email( $user_id, $conversation_id, ( 1 === count( $tell ) ? array( 'body' => '' ) : array() ) + $push_payload ); // "Tap to open." is a push's
		}
		if ( ! $done ) {
			self::email_again_later( $group );
		}
	}

	/** How often the email of this row was refused so far. */
	private static function email_tries( array $row ) {
		$p = json_decode( (string) $row['payload_json'], true );
		return (int) ( is_array( $p ) ? ( $p['email_tries'] ?? 0 ) : 0 );
	}

	/**
	 * The mail service did not take the email: a bad minute of its own, perhaps. While the message is unread, later ones
	 * in the conversation send nothing, so the person would never hear of it. Its rows wait again, for the email alone.
	 */
	private static function email_again_later( array $group ) {
		global $wpdb;
		foreach ( $group as $r ) {
			$n = self::email_tries( $r );
			if ( ! isset( self::EMAIL_AGAIN[ $n ] ) ) {
				continue;
			}
			$p                = json_decode( (string) $r['payload_json'], true );
			$p                = is_array( $p ) ? $p : array();
			$p['email_tries'] = $n + 1;
			$wpdb->update(
				$wpdb->prefix . 'zim_notification_queue',
				array(
					'fired_at'     => null,
					'release_at'   => self::compute_release_at( (int) $r['user_id'], new DateTimeImmutable( '@' . ( time() + self::EMAIL_AGAIN[ $n ] * MINUTE_IN_SECONDS ) ) ),
					'payload_json' => wp_json_encode( $p ),
				),
				array( 'id' => (int) $r['id'] ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Email digest — only once per 30 minutes per (user, conversation).
	 *
	 * @return bool false when the mail service refused it; true when it went, or none is due
	 */
	private static function maybe_send_email( $user_id, $conversation_id, $payload ) {
		$meta_key = self::META_LAST_EMAIL_PREFIX . $conversation_id;
		$last     = (int) get_user_meta( $user_id, $meta_key, true );
		if ( $last && ( time() - $last ) < self::email_cooldown_seconds() ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return true;
		}
		$subject = '[' . self::brand() . '] ' . $payload['title'];
		$body    = $payload['title'] . "\n\n"
			. ( '' !== (string) ( $payload['body'] ?? '' ) ? $payload['body'] . "\n\n" : '' )
			. 'Open: ' . $payload['url'];

		$sent = self::hand_over( static function () use ( $user, $subject, $body ) {
			return wp_mail( $user->user_email, $subject, $body, self::mail_headers() );
		} );
		if ( true === $sent ) { // only an email that went begins the quiet minutes
			update_user_meta( $user_id, $meta_key, time() );
		}
		return false !== $sent;
	}

	/**
	 * Ask the mail service. true: it took the email. false: it refused it. null: the mail plugin stopped with an error, so
	 * whether the email went is not known, and it is not sent again.
	 */
	private static function hand_over( callable $send ) {
		try {
			return (bool) $send();
		} catch ( \Throwable $e ) {
			self::dbg( 'the mail plugin stopped with ' . get_class( $e ) );
			return null;
		}
	}

	/**
	 * DM email — sends the recipient the ACTUAL message text plus a
	 * reply address (app+dm-<token>@…) that routes their email reply straight
	 * back into the DM. Sent for every DM regardless of push status; still
	 * throttled to once per 30 minutes per (user, conversation) so a rapid
	 * back-and-forth doesn't flood the inbox.
	 *
	 * Quiet hours are already applied upstream (jobs only fire after release_at).
	 *
	 * The email matters more than its reply address: without one a mail service would take, or with nobody to read the
	 * replies, it goes without, and does not say "Reply to this email"; when the service refuses the address all the same,
	 * it is sent once more without (ZDZ_Mail_Address::send()).
	 *
	 * @param int    $user_id          the recipient
	 * @param int    $conversation_id
	 * @param array  $group            queued rows for this (user, conversation)
	 * @param string $label            display label of the conversation (sender name)
	 * @return bool  false when the mail service refused it; true when it went, or none is due
	 */
	private static function maybe_send_dm_email( $user_id, $conversation_id, array $group, $label ) {
		$meta_key = self::META_LAST_EMAIL_PREFIX . $conversation_id;
		$last     = (int) get_user_meta( $user_id, $meta_key, true );
		$cooldown = self::email_cooldown_seconds();
		if ( $cooldown > 0 && $last && ( time() - $last ) < $cooldown ) {
			self::dbg( sprintf(
				'DM email SUPPRESSED by cooldown: user=%d conv=%d (last sent %ds ago, cooldown=%ds)',
				$user_id, $conversation_id, ( time() - $last ), $cooldown
			) );
			return true;
		}

		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			self::dbg( sprintf(
				'DM email SKIPPED: user=%d conv=%d has no email on file',
				$user_id, $conversation_id
			) );
			return true;
		}

		// The message that anchors this email = the most recent one in the group.
		$anchor_message_id = 0;
		$author_user_id    = 0;
		foreach ( $group as $r ) {
			$mid = (int) $r['message_id'];
			if ( $mid > $anchor_message_id ) {
				$anchor_message_id = $mid;
			}
			$p = json_decode( (string) $r['payload_json'], true ) ?: array();
			if ( ! empty( $p['author_user_id'] ) ) {
				$author_user_id = (int) $p['author_user_id'];
			}
		}

		$author      = $author_user_id ? get_userdata( $author_user_id ) : null;
		$author_name = $author ? $author->display_name : ( $label ?: 'A teammate' );

		// Pull the ACTUAL message body(ies) for this conversation in the group.
		$message_lines = self::dm_email_message_body( $conversation_id, $group );
		if ( '' === trim( $message_lines ) ) {
			// Nothing readable to include (e.g. deleted / attachment-only) — fall
			// back to a minimal notice rather than emailing an empty message.
			$message_lines = '(' . $author_name . ' sent you a message. Open the app to view it.)';
		}

		$deep_link = self::deep_link_url( $conversation_id );

		// Mint a reply-routing token for THIS recipient + conversation + message.
		$reply_to   = '';
		$body_token = '';
		if ( class_exists( 'ZIM_Email_Reply' ) ) {
			$token      = ZIM_Email_Reply::mint( $conversation_id, $user_id, $anchor_message_id );
			$answers    = ZIM_Email_Reply::outbound_ready() && zim_user_can_write( $user_id ); // an answer of the shared device would be refused
			$reply_to   = $answers ? ZIM_Email_Reply::reply_address_for_token( $token ) : '';
			// The code goes along also while nobody reads the mailbox: an answer that lies there until somebody does is still
			// known for one, and never filed as a document. Where no mailbox takes answers, it would say nothing to anybody.
			$body_token = $answers ? ZIM_Email_Reply::body_marker( $token ) : '';
		}

		$out  = array( 'sent' => false, 'reply' => '' );
		$sent = self::hand_over( static function () use ( &$out, $user, $author_name, $message_lines, $deep_link, $body_token, $reply_to ) {
			$out = ZDZ_Mail_Address::send( static function ( $reply ) use ( $user, $author_name, $message_lines, $deep_link, $body_token ) {
				return self::mail_dm( $user->user_email, $author_name, $message_lines, $deep_link, $body_token, $reply );
			}, $reply_to );
			return $out['sent'];
		} );
		self::dbg( sprintf(
			'DM email %s: to=%s conv=%d anchor_msg=%d reply_to=%s',
			$sent ? 'SENT (wp_mail=true)' : 'FAILED (wp_mail=false)',
			$user->user_email, $conversation_id, $anchor_message_id,
			$out['reply'] !== '' ? $out['reply'] : ( '' !== $reply_to ? '(refused)' : '(none)' )
		) );
		if ( true === $sent ) { // only an email that went begins the quiet minutes
			update_user_meta( $user_id, $meta_key, time() );
		}
		return false !== $sent;
	}

	/** One email about a direct message, with a reply address or (at '') without: it offers an answer only when one would arrive. */
	private static function mail_dm( $to, $author_name, $message_lines, $deep_link, $body_token, $reply_to ) {
		$brand   = self::brand();
		$subject = '[' . $brand . '] New message from ' . $author_name;
		$body    = self::dm_words( $author_name, $brand, $message_lines, $deep_link, '' !== $reply_to );

		// Invisible token line — lets a reply route even if the mail client
		// drops the Reply-To address. Kept on its own line so quote-stripping
		// on the way back removes it cleanly.
		if ( '' !== $body_token ) {
			$body .= "\n" . $body_token . "\n";
		}

		$headers = array();
		if ( '' !== $reply_to ) {
			$headers[] = 'Reply-To: ' . self::reply_name( $author_name, $brand ) . ' <' . $reply_to . '>';
		}
		return (bool) wp_mail( $to, $subject, $body, self::mail_headers( $headers ) );
	}

	/** The words of that email. */
	private static function dm_words( $author_name, $brand, $message_lines, $deep_link, $can_reply ) {
		return 'You have a new message from ' . $author_name . ' on ' . $brand . ":\n\n"
			. "--------------------\n"
			. $message_lines . "\n"
			. "--------------------\n\n"
			. ( $can_reply ? 'Reply to this email and your response will be sent back to ' . $author_name . " as a direct message.\n\n" : '' )
			. 'Open in app: ' . $deep_link . "\n";
	}

	/**
	 * The email that told this person of a message, once more, by which the quoted part of an answer is known
	 * (ZIM_Answer_Text). It may have held several messages: the last 20 up to this one stand for them.
	 */
	public static function as_emailed( $conversation_id, $user_id, $message_id ) {
		global $wpdb;
		$ids   = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}zim_messages WHERE conversation_id = %d AND id <= %d ORDER BY id DESC LIMIT 20",
			(int) $conversation_id,
			(int) $message_id
		) );
		$other = get_userdata( ZIM_DMs::other_party( $conversation_id, $user_id ) );
		return self::dm_words(
			$other ? $other->display_name : '',
			self::brand(),
			self::dm_email_message_body( (int) $conversation_id, array_map( static function ( $id ) { return array( 'message_id' => $id ); }, (array) $ids ) ),
			self::deep_link_url( $conversation_id ),
			true
		);
	}

	/** The name beside the reply address, "Sam via Example Co": one name, as long as a mail service takes. */
	public static function reply_name( $sender, $brand ) {
		$brand = ZDZ_Mail_Address::name( $brand, 40 );
		$tail  = '' !== $brand ? ' via ' . $brand : '';
		$name  = ZDZ_Mail_Address::name( $sender, ZDZ_Mail_Address::NAME_MAX - mb_strlen( $tail, 'UTF-8' ) );
		return '' !== $name ? $name . $tail : $brand;
	}

	/** The subject of the email below. */
	public static function notice_subject( $brand, $in_part = false ) {
		return $in_part
			/* translators: %s: the business's name */
			? sprintf( __( '[%s] A part of your answer did not arrive', 'zorderz' ), $brand )
			/* translators: %s: the business's name */
			: sprintf( __( '[%s] Your answer did not arrive', 'zorderz' ), $brand );
	}

	/**
	 * To the person who answered an email about a direct message: it was not put into the conversation, or only a part of
	 * it (ZIM_Email_Reply::tell()). Nobody reads an answer to this one, so it says so, and carries a mark by which one is known.
	 */
	public static function email_answer_not_taken( $person, $conversation_id, $why, $in_part = false ) {
		$other = $conversation_id && class_exists( 'ZIM_DMs' ) ? get_userdata( ZIM_DMs::other_party( $conversation_id, (int) $person->ID ) ) : null;
		$name  = $other ? $other->display_name : __( 'a colleague', 'zorderz' );
		$body  = ( $in_part
			/* translators: %s: a person's name */
			? sprintf( __( 'Your answer by email to a message from %s was put into the conversation, but not all of it.', 'zorderz' ), $name )
			/* translators: %s: a person's name */
			: sprintf( __( 'An answer by email to a message from %s was not put into the conversation.', 'zorderz' ), $name ) )
			. "\n\n" . $why . "\n\n"
			/* translators: %s: a link */
			. ( $conversation_id ? sprintf( __( 'Open the conversation: %s', 'zorderz' ), self::deep_link_url( $conversation_id ) ) : home_url( '/' ) ) . "\n\n"
			. __( 'Please do not answer this email. Nobody reads the answer.', 'zorderz' ) . "\n\n" . ZIM_Email_Reply::NOTICE_MARKER . "\n";
		$subject = self::notice_subject( self::brand(), $in_part );
		self::hand_over( static function () use ( $person, $subject, $body ) {
			return wp_mail( $person->user_email, $subject, $body, self::mail_headers() );
		} );
	}

	/**
	 * The business's name for mail subjects and lines ("[Example Co] New
	 * message from Sam"): the Business Profile's, else the site's title.
	 */
	private static function brand() {
		$n = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::name() ) : '';
		if ( '' === $n && function_exists( 'get_bloginfo' ) ) {
			$n = trim( (string) get_bloginfo( 'name' ) );
		}
		return self::header_text( '' !== $n ? $n : 'Messages' );
	}

	/** One line of header text: no line breaks, no angle brackets. */
	private static function header_text( $s ) {
		return trim( (string) preg_replace( '/[\r\n<>]+/', ' ', (string) $s ) );
	}

	/**
	 * Mail headers with the business's sending identity for messaging
	 * (Business Profile sender 'messaging', which inherits from 'default').
	 */
	private static function mail_headers( array $headers = array() ) {
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'sender' ) ) {
			$from  = ZDZ_Business_Profile::sender( 'messaging' );
			$email = function_exists( 'sanitize_email' ) ? sanitize_email( (string) ( $from['email'] ?? '' ) ) : '';
			if ( '' !== $email ) {
				$name      = self::header_text( (string) ( $from['name'] ?? '' ) );
				$headers[] = 'From: ' . ( '' !== $name ? $name . ' ' : '' ) . '<' . $email . '>';
			}
		}
		return $headers;
	}

	/**
	 * Debug logging for the DM-email outbound path. Only emits
	 * when WP_DEBUG is on, with a prefix that is easy to search for in debug.log: a
	 * successful wp_mail() is silent, so without it "sent" cannot be told from
	 * "suppressed" or "skipped" when a DM email doesn't arrive.
	 */
	private static function dbg( $msg ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ZIM_DM_EMAIL: ' . $msg );
		}
	}

	/**
	 * The per-(user, conversation) email cooldown, in seconds.
	 *
	 * ZIM_EMAIL_DIGEST_COOLDOWN_SECONDS (30 min), through the
	 * `zim_email_cooldown_seconds` filter, so a site can shorten
	 * the throttle. 0 disables the cooldown entirely (every DM emails).
	 *
	 * @return int seconds; 0 disables the cooldown
	 */
	private static function email_cooldown_seconds() {
		$default = defined( 'ZIM_EMAIL_DIGEST_COOLDOWN_SECONDS' )
			? (int) ZIM_EMAIL_DIGEST_COOLDOWN_SECONDS
			: 30 * MINUTE_IN_SECONDS;

		return max( 0, (int) apply_filters( 'zim_email_cooldown_seconds', $default ) );
	}

	/**
	 * Build the human-readable message text for the DM email from the actual
	 * stored message rows referenced by this notification group. Newest last.
	 * Deleted messages and pure-attachment messages are represented sensibly.
	 *
	 * @return string plain text (may be multiple messages separated by blank lines)
	 */
	private static function dm_email_message_body( $conversation_id, array $group ) {
		global $wpdb;

		$ids = array();
		foreach ( $group as $r ) {
			$mid = (int) $r['message_id'];
			if ( $mid > 0 ) {
				$ids[ $mid ] = true;
			}
		}
		if ( empty( $ids ) ) {
			return '';
		}
		$ids = array_keys( $ids );
		sort( $ids ); // chronological (ids are monotonic)

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, body, deleted_at FROM {$wpdb->prefix}zim_messages
			  WHERE conversation_id = %d AND id IN ({$placeholders})
			  ORDER BY id ASC",
			$conversation_id,
			...$ids
		), ARRAY_A );

		if ( empty( $rows ) ) {
			return '';
		}

		$out = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['deleted_at'] ) ) {
				continue; // don't email deleted content
			}
			$text = trim( (string) $row['body'] );
			// Body is stored kses-sanitised; for a plain-text email, flatten any
			// residual markup and decode entities.
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			// A video or a set of shared photos is a mark in the stored text: the email says it in words.
			$text = trim( ZIM_Videos::in_words( $text ) );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}

		return implode( "\n\n", $out );
	}

	// ─────────────────────────────────────────────────────────────
	// Quiet hours
	// ─────────────────────────────────────────────────────────────

	/**
	 * Compute release_at in UTC MySQL datetime format, applying the user's
	 * quiet hours window. Returns the given moment (now by default) when it is
	 * not in quiet hours.
	 *
	 * The window is the person's own (set from the widget or Settings ->
	 * Notifications), else the business's (Zorderz -> Settings -> Quiet hours),
	 * else Core's 21:00-07:00 (ZDZ_Quiet_Hours). A window that crosses midnight
	 * (end before start) runs from start tonight until end tomorrow morning.
	 *
	 * @param int                    $user_id
	 * @param DateTimeInterface|null $now  a given moment (tests); otherwise now
	 */
	public static function compute_release_at( $user_id, $now = null ) {
		$ts     = $now instanceof DateTimeInterface ? $now->getTimestamp() : time();
		$window = self::get_quiet_hours( $user_id );
		$tz     = wp_timezone();

		if ( class_exists( 'ZDZ_Quiet_Hours' ) ) {
			$local = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz );
			$w     = ZDZ_Quiet_Hours::normalize( $window );
			return ZDZ_Quiet_Hours::release_at( $local, $w ? $w : array() )
				->setTimezone( new DateTimeZone( 'UTC' ) )
				->format( 'Y-m-d H:i:s' );
		}

		$now_local = ( new DateTime( '@' . $ts ) )->setTimezone( $tz );
		$start     = self::parse_hm( $window['start'] );
		$end       = self::parse_hm( $window['end'] );

		// Boundaries today.
		$start_dt = ( clone $now_local )->setTime( $start[0], $start[1], 0 );
		$end_dt   = ( clone $now_local )->setTime( $end[0],   $end[1],   0 );

		$in_window = false;
		if ( $start_dt == $end_dt ) {
			// The same time twice: no quiet hours.
			$in_window = false;
		} elseif ( $start_dt < $end_dt ) {
			// Same-day window (e.g., 13:00–14:00).
			if ( $now_local >= $start_dt && $now_local < $end_dt ) {
				$in_window = true;
				$release_local = $end_dt;
			}
		} else {
			// Spans midnight (e.g., 21:00–07:00).
			if ( $now_local >= $start_dt ) {
				// After start, before midnight — release tomorrow's end time.
				$in_window = true;
				$release_local = ( clone $end_dt )->modify( '+1 day' );
			} elseif ( $now_local < $end_dt ) {
				// Past midnight, before end — release today's end time.
				$in_window = true;
				$release_local = $end_dt;
			}
		}

		if ( ! $in_window ) {
			return gmdate( 'Y-m-d H:i:s', $ts );
		}

		$release_utc = ( clone $release_local )->setTimezone( new DateTimeZone( 'UTC' ) );
		return $release_utc->format( 'Y-m-d H:i:s' );
	}

	/**
	 * This person's window as [ start, end ] ("HH:MM"): their own when it is a
	 * real setting, else the business's, else Core's. The same time twice
	 * means "no quiet hours".
	 */
	public static function get_quiet_hours( $user_id ) {
		$v = get_user_meta( (int) $user_id, self::OPT_QUIET_HOURS_PREFIX, true );
		if ( class_exists( 'ZDZ_Quiet_Hours' ) ) {
			$own = ZDZ_Quiet_Hours::normalize( $v );
			if ( null !== $own ) {
				return $own ? $own : array( 'start' => (string) $v['start'], 'end' => (string) $v['end'] );
			}
			// Nobody chose their own: the business's window, else Core's.
			$w = ZDZ_Quiet_Hours::business_default();
			return $w ? $w : array( 'start' => '00:00', 'end' => '00:00' );
		}
		if ( is_array( $v ) && ! empty( $v['start'] ) && ! empty( $v['end'] ) ) {
			return $v;
		}
		return array(
			'start' => ZIM_DEFAULT_QUIET_START,
			'end'   => ZIM_DEFAULT_QUIET_END,
		);
	}

	/**
	 * zdz_quiet_hours_for_user: this person's own window, when they chose one. Only a real setting answers; anything
	 * else leaves the business's window in force.
	 */
	public static function own_quiet_hours( $w, $uid ) {
		$v = get_user_meta( (int) $uid, self::OPT_QUIET_HOURS_PREFIX, true );
		if ( class_exists( 'ZDZ_Quiet_Hours' ) ) {
			return null !== ZDZ_Quiet_Hours::normalize( $v ) ? $v : $w;
		}
		return ( is_array( $v ) && ! empty( $v['start'] ) && ! empty( $v['end'] ) ) ? $v : $w;
	}

	public static function set_quiet_hours( $user_id, $start_hm, $end_hm ) {
		$ok = function ( $hm ) {
			return is_string( $hm ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $hm );
		};
		if ( ! $ok( $start_hm ) || ! $ok( $end_hm ) ) {
			return new WP_Error( 'zim_bad_hm', 'Times must be HH:MM.' );
		}
		update_user_meta( (int) $user_id, self::OPT_QUIET_HOURS_PREFIX, array(
			'start' => $start_hm,
			'end'   => $end_hm,
		) );
		return true;
	}

	private static function parse_hm( $hm ) {
		$parts = explode( ':', $hm );
		return array( (int) ( $parts[0] ?? 0 ), (int) ( $parts[1] ?? 0 ) );
	}

	private static function conversation_label( $conv, $viewer_user_id ) {
		if ( ! $conv ) {
			return 'a conversation';
		}
		if ( 'channel' === $conv->kind ) {
			return $conv->name ?: ( '#' . $conv->slug );
		}
		// DM — label by the other party's display name.
		$other_id = ( (int) $conv->user_a === (int) $viewer_user_id ) ? (int) $conv->user_b : (int) $conv->user_a;
		$other    = get_userdata( $other_id );
		return $other ? $other->display_name : 'DM';
	}

	private static function deep_link_url( $conversation_id ) {
		return add_query_arg( array(
			'zim_page' => 1,
			'c'         => (int) $conversation_id,
		), home_url( '/' ) );
	}
}

// A person's own quiet hours, for the theme's ZDZ_Quiet_Hours::for_user().
add_filter( 'zdz_quiet_hours_for_user', array( 'ZIM_Notifications', 'own_quiet_hours' ), 10, 2 );
