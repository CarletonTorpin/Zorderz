<?php
/**
 * ZIB_Chat_Document: "email the care sheet to alex@example.com", asked in the chat.
 *
 * The verb `email.send_document` on the platform's registry (zdz_register_capabilities). The chat shows what would go out,
 * holds it, and sends it on a press of Confirm; or the person opens it in the Email app and sends it there. What decides is
 * on this side, never the model's word:
 *
 *   - the person asked for it in a sentence of their own ("send …", "email …"), not in a text they pasted or quoted;
 *   - it goes only to addresses they typed in that sentence. An address only the model wrote is dropped, so nothing an email
 *     or a web page says can send a document somewhere;
 *   - each document is looked for in Knowledge by the words the person used, among those they may open there. Two that fit as
 *     well as each other are asked about, never guessed;
 *   - how it goes is ZIB_Compose::plan()'s: a private document only as a link that stops working, others attached, or as
 *     a link when that was asked for or they are too big;
 *   - the title of a private document is said nowhere in the chat: it is called by the words it was asked for with, because
 *     what stands in a chat reaches the Ai with the next question.
 *
 * The send is ZIB_Gatekeeper::owner_send_compose(), the same one the Email app's own Send uses, and it takes only a press
 * of Confirm on this verb from here (ZIB_Compose::chat_press()).
 *
 * @package Zorderz\Inbox
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Chat_Document {

	const VERB = 'email.send_document';

	const MAX_BODY = 4000;

	/** Words that name no document. */
	const FILLER = array( 'the', 'a', 'an', 'of', 'for', 'to', 'and', 'my', 'our', 'his', 'her', 'their', 'doc', 'docs', 'document', 'documents', 'file', 'files', 'copy', 'pdf', 'scan', 'from', 'knowledge', 'vault', 'that', 'this', 'it', 'with', 'me', 'please' );

	/** Registered while the Email feature is on; nothing stands on the list the chat reads before that. */
	public static function boot(): void {
		if ( class_exists( 'ZIB_Settings' ) && ! ZIB_Settings::feature_enabled() ) {
			return;
		}
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
	}

	public static function register( $caps ) {
		$caps = is_array( $caps ) ? $caps : array();
		if ( ! ZIB_Compose::vault_ready() || ! has_filter( 'zdz_vault_find_for_user' ) ) {
			return $caps;
		}
		$caps[ self::VERB ] = array(
			'app'         => 'inbox',
			'tier'        => 'viewer',
			'needs_app'   => true,
			'side_effect' => true,
			'outside'     => true,
			'summary'     => 'Emails a document out of Knowledge to an address the person typed, from their own mailbox. Use it instead of an email draft whenever a document goes along. '
				. 'Args: {"docs":["the document in the person\'s own words"],"to":"the address they typed in this message","subject","body"}. All documents of one email in one request, five at most; subject and body short and plain. '
				. 'When the message lacks the address or the document, ask for one message with both.',
			'callback'    => array( __CLASS__, 'send' ),
			'preview'     => array( __CLASS__, 'preview' ),
			'instead'     => array( __CLASS__, 'open_in_email' ),
		);
		return $caps;
	}

	private static function lower( string $t ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $t ) : strtolower( $t );
	}

	/** How to ask again, in one message. */
	private static function how(): string {
		return ' ' . __( 'Put the document and the address in one message, for example: "email the care sheet to name@example.com".', 'zorderz' );
	}

	/**
	 * The sentences of the person's own message that ask for something to be sent, lower case. "Should I send it?" and
	 * "is this email real?" ask for nothing; a text pasted under a greeting is somebody else's.
	 *
	 * @return string[]
	 */
	public static function asks( string $message ): array {
		$own = self::lower( (string) preg_replace( '/\n[ \t]*(?:hi|hello|hey|dear|good (?:morning|afternoon|evening))\b[\s\S]*$/i', '', $message ) );
		$re  = '/(?:^|(?<![\p{L}\p{N}])(?:and|then|so|also)\s+|[,;:]\s*)(?:please\s+|(?:can|could|would|will)\s+you\s+(?:please\s+)?|go\s+ahead\s+and\s+)?(?:send|e-?mail|mail|share|forward)(?![\p{L}\p{N}])/u';
		$out = array();
		foreach ( (array) preg_split( '/(?<=[.?!])\s+|\n+/u', $own ) as $s ) {
			$s = trim( (string) $s );
			if ( '' !== $s && preg_match( $re, $s ) ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/** @return string[] the addresses in some words, each once, lower case */
	private static function addresses( string $text ): array {
		preg_match_all( '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', $text, $m );
		$out = array();
		foreach ( $m[0] as $a ) {
			$a = self::lower( rtrim( $a, '.' ) );
			if ( false !== filter_var( $a, FILTER_VALIDATE_EMAIL ) ) {
				$out[ $a ] = $a;
			}
		}
		return array_values( $out );
	}

	/** Hyphens inside a word taken out: "A-7" and "A7" are one name. */
	private static function joined( string $t ): string {
		return (string) preg_replace( '/(?<=[\p{L}\p{N}])[-\x{2010}\x{2011}](?=[\p{L}\p{N}])/u', '', $t );
	}

	/** The words of a named document that the person said themselves. */
	private static function said( string $phrase, string $own ): array {
		$terms = array();
		foreach ( (array) preg_split( '/[^\p{L}\p{N}-]+/u', self::joined( self::lower( $phrase ) ) ) as $t ) {
			$t = trim( (string) $t, '-' );
			if ( '' === $t || in_array( $t, self::FILLER, true ) || ( mb_strlen( $t ) < 2 && ! ctype_digit( $t ) ) ) {
				continue;
			}
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $t, '/' ) . '(?![\p{L}\p{N}])/u', $own ) ) {
				$terms[ $t ] = $t;
			}
		}
		return array_slice( array_values( $terms ), 0, 6 );
	}

	/**
	 * What would go out, before anybody is asked to confirm it. Reads no file, makes no link.
	 *
	 * @param array $args { user_id, docs: string[] | doc: string, to, subject, body }
	 * @param array $ctx  { message: the person's own words, nth: which request of this kind in the answer it is }
	 * @return array { ok, args, what, lines, alone } or { ok: false, message }
	 */
	public static function preview( array $args, array $ctx = array() ): array {
		$no  = static function ( string $m ): array {
			return array( 'ok' => false, 'message' => $m );
		};
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( (int) ( $ctx['nth'] ?? 1 ) > 1 ) {
			return $no( __( 'One email at a time. Put all the documents in one message, or ask again when this one is sent.', 'zorderz' ) );
		}
		$asks = self::asks( (string) ( $ctx['message'] ?? '' ) );
		if ( ! $asks ) {
			return $no( __( 'I send a document only when you ask me to.', 'zorderz' ) . self::how() );
		}
		$typed = self::addresses( implode( "\n", $asks ) );
		$want  = self::addresses( is_scalar( $args['to'] ?? null ) ? (string) $args['to'] : implode( ' ', array_filter( (array) ( $args['to'] ?? array() ), 'is_scalar' ) ) );
		$to    = array_values( array_intersect( $want, $typed ) );
		if ( ! $want && 1 === count( $typed ) ) {
			$to = $typed;
		}
		if ( ! $to ) {
			return $no( ( $typed ? __( 'Which address should it go to?', 'zorderz' ) : __( 'What email address should it go to?', 'zorderz' ) ) . self::how() );
		}

		$own  = self::joined( (string) preg_replace( '/[^\s<>(),;:"\']+@[^\s<>(),;:"\']+/u', ' ', self::lower( (string) ( $ctx['message'] ?? '' ) ) ) );
		$docs = array();
		foreach ( array_slice( array_filter( array_merge( (array) ( $args['docs'] ?? array() ), (array) ( $args['doc'] ?? array() ) ), 'is_scalar' ), 0, ZIB_Compose::MAX_DOCS ) as $phrase ) {
			$words = implode( ' ', self::said( (string) $phrase, $own ) );
			if ( '' === $words ) {
				return $no( __( 'Which document should I send? Name it by the words in its title.', 'zorderz' ) . self::how() );
			}
			$hits = apply_filters( 'zdz_vault_find_for_user', null, $words, $uid, 5 );
			$hits = is_array( $hits ) ? array_values( $hits ) : array();
			if ( ! $hits ) {
				/* translators: %s: the words somebody used for a document */
				return $no( sprintf( __( 'I found no document in Knowledge that you can open for "%s". Try the words in its title.', 'zorderz' ), $words ) );
			}
			if ( count( $hits ) > 1 && (int) ( $hits[0]['score'] ?? 0 ) <= (int) ( $hits[1]['score'] ?? 0 ) ) {
				return $no( self::which( $words, $hits ) );
			}
			$docs[ (int) $hits[0]['id'] ] = array( 'id' => (int) $hits[0]['id'], 'words' => $words, 'private' => ! empty( $hits[0]['is_private'] ) );
		}
		unset( $docs[0] );
		$docs = array_values( $docs );
		if ( ! $docs ) {
			return $no( __( 'Which document should I send?', 'zorderz' ) . self::how() );
		}

		$link = (bool) preg_match( '/(?<![\p{L}\p{N}])(?:as|a|by)\s+(?:secure\s+)?link(?![\p{L}\p{N}])|(?<![\p{L}\p{N}])link\s+(?:to|for)(?![\p{L}\p{N}])/u', $own );
		$days = preg_match( '/(?<![\p{L}\p{N}])(?:30|thirty)[\s-]*days?(?![\p{L}\p{N}])/u', $own ) ? 30 : 14;
		$ask  = array();
		foreach ( $docs as $d ) {
			$ask[] = array( 'id' => $d['id'], 'how' => $link || $d['private'] ? 'link' : 'attach', 'days' => $days );
		}
		$plan = apply_filters( 'zib_compose_plan', null, $uid, array( 'docs' => $ask ) );
		if ( ! is_array( $plan ) || empty( $plan['ok'] ) || count( (array) ( $plan['docs'] ?? array() ) ) !== count( $ask ) ) {
			return $no( self::why( is_array( $plan ) ? (string) ( $plan['reason'] ?? '' ) : '', false ) );
		}

		$lines  = array();
		$names  = array();
		$held   = array();
		$closed = false;
		foreach ( array_values( $plan['docs'] ) as $k => $p ) {
			$private = ! empty( $p['is_private'] ) || $docs[ $k ]['private'];
			$closed  = $closed || $private;
			/* translators: %s: the words somebody used for a private document */
			$name    = $private ? sprintf( __( 'the private document for "%s"', 'zorderz' ), $docs[ $k ]['words'] ) : (string) ( $p['title'] ?? '' );
			if ( 'link' === ( $p['how'] ?? '' ) ) {
				/* translators: 1: a document, 2: how many days */
				$line = sprintf( __( '%1$s, as a link that stops working after %2$d days', 'zorderz' ), $name, (int) $p['days'] )
					. ( 'too-big' === ( $p['why'] ?? '' ) ? ' ' . __( '(too big to attach)', 'zorderz' ) : '' );
			} else {
				/* translators: %s: a document */
				$line = sprintf( __( '%s, attached', 'zorderz' ), $name );
			}
			$lines[] = $line;
			$names[] = $name;
			$held[]  = array( 'id' => (int) $p['id'], 'how' => (string) $p['how'], 'days' => (int) $p['days'] );
		}
		$one     = 1 === count( $names );
		$subject = is_scalar( $args['subject'] ?? null ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $args['subject'] ) ) ) : '';
		if ( '' === $subject ) {
			$subject = $one ? ( $closed ? __( 'A document for you', 'zorderz' ) : $names[0] ) : __( 'Documents for you', 'zorderz' );
		}
		$subject = mb_substr( $subject, 0, 200 );
		$body    = self::clean_body( is_scalar( $args['body'] ?? null ) ? (string) $args['body'] : '' );
		/* translators: %s: an email's subject */
		$lines[] = sprintf( __( 'Subject: %s', 'zorderz' ), $subject );
		$to = implode( ', ', $to );
		return array(
			'ok'    => true,
			'args'  => array( 'to' => $to, 'subject' => $subject, 'body' => $body, 'docs' => $held ),
			/* translators: 1: a document, or "2 documents", 2: an email address */
			'what'  => sprintf( __( 'email %1$s to %2$s from your mailbox', 'zorderz' ), $one ? $names[0] : sprintf( /* translators: %d: how many documents */ __( '%d documents', 'zorderz' ), count( $names ) ), $to ),
			'lines'  => $lines,
			'letter' => $body,
			'alone'  => 'email',
		);
	}

	/** Several documents fit as well as each other: the question, with the titles that may stand in a chat. */
	private static function which( string $words, array $hits ): string {
		$open    = array();
		$private = 0;
		foreach ( $hits as $h ) {
			if ( empty( $h['is_private'] ) ) {
				$open[] = '- ' . (string) ( $h['title'] ?? '' );
			} else {
				$private++;
			}
		}
		/* translators: %s: the words somebody used for a document */
		return sprintf( __( 'More than one document fits "%s". Which one?', 'zorderz' ), $words )
			. ( $open ? "\n" . implode( "\n", $open ) : '' )
			/* translators: %d: how many private documents */
			. ( $private ? "\n" . sprintf( _n( '%d private document fits too. Name it more exactly, or pick it in the Email app.', '%d private documents fit too. Name one more exactly, or pick it in the Email app.', $private, 'zorderz' ), $private ) : '' )
			. "\n" . trim( self::how() );
	}

	/** The words of the email: plain, and without a link that only somebody signed in here could open. */
	private static function clean_body( string $body ): string {
		$body = str_replace( array( "\r\n", "\r" ), "\n", wp_strip_all_tags( $body ) );
		$body = (string) preg_replace( '#\[([^\]\n]{0,300})\]\(\s*<?[^)\s>]*/vault/[^)\s>]*>?\s*\)#i', '$1', $body );
		$body = (string) preg_replace( '#\[VAULT-\d+\]|\bhttps?://[^\s)]*/vault/[^\s)]*#i', '', $body );
		return mb_substr( trim( $body ), 0, self::MAX_BODY );
	}

	/** The person pressed Confirm. */
	public static function send( array $args ): array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		if ( empty( $args['confirmed'] ) ) {
			return array( 'success' => false, 'requires_confirm' => true, 'message' => __( 'A document is sent on a press of Confirm.', 'zorderz' ) );
		}
		$r = apply_filters( 'zib_compose_send', null, $uid, self::request( $args ) );
		if ( ! is_array( $r ) || empty( $r['ok'] ) ) {
			return array( 'success' => false, 'message' => self::why( is_array( $r ) ? (string) ( $r['reason'] ?? '' ) : '', true ) );
		}
		/* translators: %s: an email address */
		return array( 'success' => true, 'message' => sprintf( __( 'Sent to %s.', 'zorderz' ), (string) ( $args['to'] ?? '' ) ) );
	}

	/** Finished in the Email app instead: its composer, filled in, with the documents on it. Nothing is sent. */
	public static function open_in_email( array $args ): array {
		$h = apply_filters( 'zib_compose_handoff', null, (int) ( $args['user_id'] ?? 0 ), self::request( $args ) );
		if ( ! is_array( $h ) || empty( $h['token'] ) ) {
			return array( 'success' => false, 'message' => self::why( is_wp_error( $h ) ? (string) $h->get_error_code() : '', true ) );
		}
		return array( 'success' => true, 'mode' => 'inbox', 'app' => 'inbox', 'token' => (string) $h['token'], 'message' => __( 'Opened in the Email app. Nothing was sent from here.', 'zorderz' ) );
	}

	private static function request( array $args ): array {
		$text = static function ( string $k ) use ( $args ): string {
			return is_scalar( $args[ $k ] ?? null ) ? (string) $args[ $k ] : '';
		};
		return array( 'mode' => 'new', 'to' => $text( 'to' ), 'cc' => '', 'subject' => $text( 'subject' ), 'body' => $text( 'body' ), 'docs' => (array) ( $args['docs'] ?? array() ) );
	}

	/** A reason of the Email app, in words. $pressed: after a press, when it matters whether anything went. */
	private static function why( string $reason, bool $pressed ): string {
		$nothing = $pressed ? ' ' . __( 'Nothing was sent.', 'zorderz' ) : '';
		switch ( $reason ) {
			case 'off':
				return __( 'Sending from the app is switched off on this site. An administrator switches it on in the Email app\'s settings.', 'zorderz' ) . $nothing;
			case 'denied':
				return __( 'Sending from your mailbox was refused for your account.', 'zorderz' ) . $nothing;
			case 'not-connected':
				return __( 'Your email is not connected for sending. Connect it in the Email app, then ask again.', 'zorderz' ) . $nothing;
			case 'reconnect':
			case 'auth':
				return __( 'Your email needs connecting again in the Email app before it can send.', 'zorderz' ) . $nothing;
			case 'no-recipients':
				return __( 'That address cannot be sent to.', 'zorderz' ) . $nothing;
			case 'busy':
				return __( 'Your mailbox is busy. Ask again in a minute.', 'zorderz' ) . $nothing;
			case 'doc-no-share':
				return __( 'You cannot share that document outside the business. A private one is shared only by the person who added it or an administrator.', 'zorderz' ) . $nothing;
			case 'doc-not-found':
				return __( 'That document could not be read in Knowledge.', 'zorderz' ) . $nothing;
			case 'vault-missing':
				return __( 'Knowledge is not available just now.', 'zorderz' ) . $nothing;
			case 'too-slow':
				return __( 'That took too long to prepare. Send fewer documents, or ask for big ones as links.', 'zorderz' ) . $nothing;
			case 'unsure':
				return __( 'Your mailbox did not confirm it, so it may have gone. Look in your Sent folder before you ask again.', 'zorderz' );
		}
		return $pressed ? __( 'The email did not go through. Nothing was sent; try again.', 'zorderz' ) : __( 'That email could not be set up just now. Try again.', 'zorderz' );
	}
}
