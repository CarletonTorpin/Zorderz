<?php
/**
 * ZANA_Actions — what the chat may ask an app to do, and the Confirm card that does it.
 *
 * Every action the chat can take is a verb on the platform's registry (ZDZ_Capabilities, filter
 * `zdz_register_capabilities`), with its own side_effect, app and needs_app. The model never runs one. It may write an
 * action block in its answer:
 *
 *     [ZDZ_ACTION]{"verb":"appointment.create","args":{…}}[/ZDZ_ACTION]
 *
 * (or an app's own marker, published on `zdz_chat_markers` with the verb it stands for), and this class decides what
 * becomes of it, in this order:
 *
 *   1. a marker narrated in backticks is defused first (an explanation never runs);
 *   2. PROVENANCE: a block that appears word for word in the data the turn was given, or in what the person pasted, was
 *      echoed from a record, not decided: it is refused and logged (indirect injection);
 *   3. the registry decides who may: an unknown verb, the shared device, a tier below the verb's, an app the person
 *      cannot open — each is refused in words. A Privacy View account changes nothing, ever;
 *   4. a READ runs through ZDZ_Capabilities::invoke() (which stamps the signed-in person over anything the model wrote)
 *      and the app's own words are shown under its name; a failure is "I couldn't check <app> just now", never "none";
 *      A write may say itself what it would do: its registry row carries `preview`, called with the arguments and
 *      { message: the person's own words, nth: which block of this verb it is, beside: the arguments of the answer's other blocks
 *      of it }, which writes nothing and answers
 *      { ok, message } when it cannot be done (a question or a refusal: no card), or { ok: true, args: what Confirm runs with,
 *      what: "plan a route of 12 houses", lines: what the card lists, letter: the words that would be sent, alone: true when no message to a teammate is drafted
 *      beside it, 'email' when no email is };
 *   5. a WRITE goes through ZDZ_Capabilities::invoke() too, which answers needs_confirm and runs nothing. Its arguments
 *      are stored here (per person AND chat, 10 minutes, at most five open), and the answer gets a Confirm card. At most
 *      ten write blocks per verb per person per hour are held; the rest are refused. A row with `instead` can also be
 *      finished in the app itself: the card gets an "Open in <app>" button, and that press hands the app the stored arguments
 *      ({ mode: 'inbox', app, token }) and spends the card (open_instead()).
 *
 * NO TEXT THE PERSON TYPES EVER COMMITS A WRITE. Only a press of Confirm does (confirm()): it consumes the stored row
 * exactly once (an atomic claim in the database, so two presses or a retried request never write twice), asks the
 * registry again whether this person may (their tier or the app may have changed), runs the verb's own callback with the
 * STORED arguments, the person stamped over them and `confirmed` set, and records the press with who pressed it. Nothing
 * from the press is read but the row's id. A lost row means "ask again": it fails closed, never open.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-read-words.php';

class ZANA_Actions {

	/** How long a held action stays confirmable: long enough to read and think, short enough that tomorrow cannot commit tonight's. */
	const TTL = 600;

	const PREFIX     = 'zana_pact_';
	const IDX_PREFIX = 'zana_pactidx_';
	const CLAIM      = '_zana_pact_claim_';

	/** More open previews than this in one chat is confusion: the oldest is dropped. */
	const MAX_PENDING = 5;

	/** Write blocks held per verb, per person, per hour. */
	const RATE_CAP = 10;

	/** The longest arguments a block may carry (bytes of JSON). */
	const MAX_ARGS = 20000;

	/** Seams for the tests: callable( $verb, $uid ) => reason; callable( $verb ) => row|null; callable( $verb, $args ) => array. */
	public static $why_not = null;
	public static $get     = null;
	public static $invoke  = null;

	/** @var string the verb a press of Confirm is running now */
	private static $pressing = '';

	/** Is this verb being run by a person's press of Confirm, now? For an app that acts on nothing else. */
	public static function pressing( string $verb ): bool {
		return '' !== $verb && $verb === self::$pressing;
	}

	/** @var string[] what apps answered, and the server wrote, into this turn's answer; and the verbs the answer asked for */
	private static $said = array();
	private static $verbs = array();

	/** The parts of this turn's answer that are an app's words or a card, not the model's (for the outbound gate). */
	public static function said(): array {
		return self::$said;
	}

	/** The verbs this turn's answer asked for. */
	public static function asked_for(): array {
		return self::$verbs;
	}

	/** A turn starts: nothing has been asked for yet. */
	public static function reset(): void {
		self::$said  = array();
		self::$verbs = array();
	}

	/* ───────────────────────────── the registry ───────────────────────────── */

	private static function why_not( string $verb, int $uid ): string {
		if ( is_callable( self::$why_not ) ) {
			return (string) call_user_func( self::$why_not, $verb, $uid );
		}
		return class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::why_not( $verb, $uid ) : 'unknown';
	}

	private static function get( string $verb ): ?array {
		if ( is_callable( self::$get ) ) {
			$r = call_user_func( self::$get, $verb );
			return is_array( $r ) ? $r : null;
		}
		return class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::get( $verb ) : null;
	}

	private static function invoke( string $verb, array $args ): array {
		if ( is_callable( self::$invoke ) ) {
			return (array) call_user_func( self::$invoke, $verb, $args );
		}
		return class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::invoke( $verb, $args ) : array( 'success' => false, 'denied' => true, 'reason' => 'unknown' );
	}

	/** The refusal for a registry reason, in words. */
	public static function refusal_words( string $why, string $verb ): string {
		switch ( $why ) {
			case 'kiosk':
				return __( 'That isn\'t available on the shared device, so I didn\'t do it.', 'zorderz' );
			case 'tier':
			case 'app':
				return __( 'That isn\'t available on your account, so I didn\'t do it.', 'zorderz' );
			case 'signed_out':
				return __( 'You need to be signed in for that.', 'zorderz' );
			case 'privacy_view':
				return __( 'This account can look, not change anything, so I didn\'t do it.', 'zorderz' );
			default:
				/* translators: %s: an action name */
				return sprintf( __( '"%s" isn\'t something the apps here can do, so I didn\'t do anything.', 'zorderz' ), self::defuse( $verb ) );
		}
	}

	/* ───────────────────────────── reading the answer ───────────────────────────── */

	/**
	 * Every action block in an answer: [ { block, verb, args (array|null when unreadable) } ], in order. The generic
	 * marker names its verb inside; an app's own marker (from `zdz_chat_markers`, a row with `verb` and `token` of the
	 * form "[OPEN]…[/OPEN]") stands for its verb and carries only the arguments.
	 */
	public static function blocks( string $text ): array {
		$out = array();
		if ( preg_match_all( '/\[ZDZ_ACTION\](.*?)\[\/ZDZ_ACTION\]/s', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$j    = strlen( $x[1] ) <= self::MAX_ARGS ? json_decode( trim( $x[1] ), true ) : null;
				$verb = is_array( $j ) && is_string( $j['verb'] ?? null ) ? strtolower( trim( $j['verb'] ) ) : '';
				$out[] = array(
					'block' => $x[0],
					'verb'  => $verb,
					'args'  => is_array( $j ) && '' !== $verb ? ( is_array( $j['args'] ?? null ) ? $j['args'] : array() ) : null,
				);
			}
		}
		foreach ( self::app_markers() as $verb => $tags ) {
			$re = '/' . preg_quote( $tags[0], '/' ) . '(.*?)' . preg_quote( $tags[1], '/' ) . '/s';
			if ( preg_match_all( $re, $text, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $x ) {
					$j     = strlen( $x[1] ) <= self::MAX_ARGS ? json_decode( trim( $x[1] ), true ) : null;
					$out[] = array( 'block' => $x[0], 'verb' => $verb, 'args' => is_array( $j ) ? $j : null );
				}
			}
		}
		return $out;
	}

	/** Apps' own markers: verb => [ open, close ]. Only well-formed "[NAME]…[/NAME]" tokens naming a dotted verb. */
	public static function app_markers(): array {
		$map = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_chat_markers', array() ) : array();
		$out = array();
		foreach ( (array) $map as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['verb'] ?? null ) || ! is_string( $row['token'] ?? null ) ) {
				continue;
			}
			$verb = strtolower( $row['verb'] );
			if ( ! preg_match( '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $verb ) ) {
				continue;
			}
			if ( preg_match( '/^(\[([A-Z][A-Z0-9_]{2,40})\])…(\[\/\2\])$/u', $row['token'], $t ) && 'ZDZ_ACTION' !== $t[2] ) {
				$out[ $verb ] = array( $t[1], $t[3] );
			}
		}
		return $out;
	}

	/**
	 * The answer with each action block replaced by what became of it. $ctx: user_id, session_id, is_kiosk,
	 * privacy_view, sources (the texts the turn was given: the fenced data and the person's own message), msg_id.
	 */
	public static function process( string $answer, array $ctx ): string {
		self::reset();
		$answer = ZANA_Markers::defuse_narrated( $answer );
		$blocks = self::blocks( $answer );
		if ( ! $blocks ) {
			return $answer;
		}
		$uid   = (int) ( $ctx['user_id'] ?? 0 );
		$sid   = (int) ( $ctx['session_id'] ?? 0 );
		$nth   = array();
		$alone = '';
		foreach ( $blocks as $at => $b ) {
			$nth[ $b['verb'] ] = ( $nth[ $b['verb'] ] ?? 0 ) + 1;
			$ctx['nth']        = $nth[ $b['verb'] ];
			$ctx['beside']     = array_values( array_filter( array_column( array_filter( array_diff_key( $blocks, array( $at => 1 ) ), static function ( $o ) use ( $b ) { return $o['verb'] === $b['verb']; } ), 'args' ), 'is_array' ) );
			$ctx['alone']      = &$alone;
			$words         = self::outcome( $b, $uid, $sid, $ctx );
			$answer        = self::replace_once( $answer, $b['block'], $words );
			self::$said[]  = trim( $words );
			self::$verbs[] = $b['verb'];
		}
		// one thing was asked for and it waits on its card: a draft of the same message beside it is not a second one
		$drafts = array( 'dm' => '/\[ZANA_DM_DRAFT:[^\]]*\][\s\S]*?\[\/ZANA_DM_DRAFT\]\s*/', 'email' => '/\[ZDZ_EMAIL_DRAFT(?::[^\]\n]*)?\][\s\S]*?\[\/ZDZ_EMAIL_DRAFT\]\s*/' );
		return isset( $drafts[ $alone ] ) ? (string) preg_replace( $drafts[ $alone ], '', $answer ) : $answer;
	}

	/** The changes a card on the chat's page may ask for by its own button: an estimate's (its lines, and Send). */
	const FROM_PAGE = array( 'estimate.modify', 'estimate.send' );

	/**
	 * A button of a card on the page asks for a change ("Save", "Send to customer"): held as if it had been asked for in
	 * words, with the same checks and the same Confirm. Nothing is changed. '' when this button may not ask.
	 */
	public static function from_page( int $uid, int $sid, string $verb, array $args ): string {
		if ( $uid <= 0 || $sid <= 0 || ! in_array( $verb, self::FROM_PAGE, true ) || strlen( (string) wp_json_encode( $args ) ) > self::MAX_ARGS ) {
			return '';
		}
		$ctx = array( 'nth' => 1, 'alone' => '', 'privacy_view' => class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
		return trim( self::outcome( array( 'block' => '', 'verb' => $verb, 'args' => $args ), $uid, $sid, $ctx ) );
	}

	private static function replace_once( string $hay, string $needle, string $with ): string {
		$p = strpos( $hay, $needle );
		return false === $p ? $hay : substr( $hay, 0, $p ) . $with . substr( $hay, $p + strlen( $needle ) );
	}

	/** What one block becomes: a refusal, an app's answer, or a held write with its Confirm card. */
	private static function outcome( array $b, int $uid, int $sid, array &$ctx ): string {
		// provenance: echoed from data, not decided
		foreach ( (array) ( $ctx['sources'] ?? array() ) as $src ) {
			if ( is_string( $src ) && '' !== $src && false !== stripos( $src, $b['block'] ) ) {
				error_log( 'ZANA_Actions: an action block appeared word for word in the data or the pasted text; refused.' );
				return "\u{26A0}\u{FE0F} " . __( 'I found that action inside pasted or record text, so I didn\'t run it. If you want it done, ask me directly.', 'zorderz' ) . "\n\n";
			}
		}
		if ( null === $b['args'] ) {
			return "\u{26A0}\u{FE0F} " . __( 'I couldn\'t read that request, so I haven\'t done anything. Please ask again.', 'zorderz' ) . "\n\n";
		}
		$verb = $b['verb'];
		$why  = self::why_not( $verb, $uid );
		if ( '' === $why && ( ! empty( $ctx['is_kiosk'] ) ) ) {
			$why = 'kiosk';
		}
		$row = self::get( $verb );
		if ( '' !== $why || ! $row ) {
			return self::refusal_words( '' !== $why ? $why : 'unknown', $verb ) . "\n\n";
		}
		$app = self::app_label( (string) ( $row['app'] ?? '' ) );
		if ( empty( $row['side_effect'] ) ) {
			$r = self::invoke( $verb, $b['args'] );
			return self::render_read( $r, $app ) . "\n\n";
		}
		if ( ! empty( $ctx['privacy_view'] ) ) {
			return self::refusal_words( 'privacy_view', $verb ) . "\n\n";
		}
		$r = self::invoke( $verb, $b['args'] );
		if ( empty( $r['needs_confirm'] ) ) {
			// a write the registry did not hold (refused on the way in): its words, never a commit
			return self::render_refused( $r ) . "\n\n";
		}
		$row_args = $b['args'];
		$preview  = '';
		$lines    = null;
		$letter   = '';
		if ( is_callable( $row['preview'] ?? null ) ) {
			$p = self::preview( $row['preview'], $row_args, $uid, $ctx );
			if ( empty( $p['ok'] ) ) {
				$say = trim( (string) ( $p['message'] ?? '' ) );
				return ( '' !== $say ? self::defuse( $say ) : __( 'That cannot be done just now, and nothing was changed.', 'zorderz' ) ) . "\n\n";
			}
			$row_args = is_array( $p['args'] ?? null ) ? $p['args'] : $row_args;
			$preview  = self::defuse( trim( (string) ( $p['what'] ?? '' ) ) );
			$lines    = is_array( $p['lines'] ?? null ) ? $p['lines'] : null;
			$letter   = is_string( $p['letter'] ?? null ) ? self::quoted( $p['letter'] ) : '';
		}
		if ( ! self::rate_ok( $verb, $uid ) ) {
			/* translators: %d: how many held actions an hour */
			return "\u{26A0}\u{FE0F} " . sprintf( __( 'That is more than %d of these this hour, so I\'ve paused this one as a safety cap. It resets within the hour; ask again then, or do it in the app.', 'zorderz' ), self::RATE_CAP ) . "\n\n";
		}
		$preview = '' !== $preview ? $preview : self::describe( $verb, $row_args, $row );
		$id       = self::store( $uid, $sid, $verb, $row_args, $preview, ! empty( $ctx['is_kiosk'] ), (int) ( $ctx['msg_id'] ?? 0 ) );
		if ( '' === $id ) {
			return __( 'I couldn\'t hold that for you to confirm, so nothing was done. Please ask again.', 'zorderz' ) . "\n\n";
		}
		if ( ! empty( $p['alone'] ) ) {
			$ctx['alone'] = is_string( $p['alone'] ) ? $p['alone'] : 'dm';
		}
		$opens = is_callable( $row['instead'] ?? null ) ? (string) ( $row['app'] ?? '' ) : '';
		/* translators: %s: what the action would do */
		return sprintf( __( 'I can %s. Nothing has happened yet: press Confirm to do it.', 'zorderz' ), $preview ) . "\n" . ( null === $lines ? self::details( $row_args ) : self::listed( $lines ) ) . $letter . ZANA_Markers::confirm( $id, $opens ) . "\n\n";
	}

	/** What a write says it would do, before it is held. The person asking is stamped on, as on every call. */
	private static function preview( callable $fn, array $args, int $uid, array $ctx ): array {
		foreach ( array( 'user_id', 'requesting_user_id', 'is_kiosk', 'tier', 'confirmed' ) as $k ) {
			unset( $args[ $k ] );
		}
		$who = array( 'user_id' => $uid, 'requesting_user_id' => $uid, 'is_kiosk' => false, 'tier' => class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::bridge_tier( $uid ) : '' );
		try {
			$r = call_user_func( $fn, $who + $args, array( 'message' => self::own_words( (string) ( $ctx['message'] ?? '' ) ), 'nth' => (int) ( $ctx['nth'] ?? 1 ), 'beside' => (array) ( $ctx['beside'] ?? array() ) ) );
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Actions: a preview failed (' . get_class( $e ) . ').' );
			$r = null;
		}
		return is_array( $r ) ? $r : array( 'ok' => false );
	}

	/** What the person typed themselves: without a card they shared, and without lines they quoted. */
	private static function own_words( string $message ): string {
		$at      = strpos( $message, 'ZDZ-DATA-START' );
		$message = false === $at ? $message : substr( $message, 0, $at );
		$message = (string) preg_replace( '/^[ \t]*(?:>|&gt;).*$/m', '', $message );
		return class_exists( 'ZANA_Email_Turn' ) && method_exists( 'ZANA_Email_Turn', 'own_words' ) ? (string) ZANA_Email_Turn::own_words( $message ) : $message;
	}

	/**
	 * Did a confirmed action do what it said? Only an app that says so in every way it has: a refusal, a question back, or
	 * a `false` in either of the two words apps use is a no, whatever stands beside it.
	 */
	public static function went_through( $r ): bool {
		if ( ! is_array( $r ) ) {
			return false;
		}
		foreach ( array( 'denied', 'refused', 'needs_clarify', 'needs_confirm', 'requires_confirm' ) as $k ) {
			if ( ! empty( $r[ $k ] ) ) {
				return false;
			}
		}
		foreach ( array( 'success', 'ok' ) as $k ) {
			if ( array_key_exists( $k, $r ) && empty( $r[ $k ] ) ) {
				return false;
			}
		}
		return ! empty( $r['success'] ) || ! empty( $r['ok'] );
	}

	/** What the app said about a press, in words; a code is for code. */
	private static function said_by( $r ): string {
		foreach ( array( 'message', 'error', 'note' ) as $k ) {
			$m = is_array( $r ) && is_string( $r[ $k ] ?? null ) ? trim( $r[ $k ] ) : '';
			if ( '' !== $m && preg_match( '/\s/', $m ) ) {
				return $m;
			}
			if ( 'message' === $k && '' !== $m ) {
				return $m;
			}
		}
		return '';
	}

	/** A read's answer, as the app wrote it, under the app's name. */
	public static function render_read( array $r, string $app ): string {
		if ( ! empty( $r['denied'] ) ) {
			return self::refusal_words( (string) ( $r['reason'] ?? 'tier' ), '' );
		}
		$msg = ! empty( $r['success'] ) || ! empty( $r['ok'] ) || ! empty( $r['needs_clarify'] ) ? ZANA_Read_Words::of( $r ) : '';
		if ( '' === $msg ) {
			$why = ZANA_Read_Words::why( $r );
			/* translators: %s: an app's name */
			return sprintf( __( 'I couldn\'t check %s just now.', 'zorderz' ), $app ) . ( '' !== $why ? ' ' . self::defuse( $why ) : '' );
		}
		$msg = self::openers( self::defuse( mb_substr( trim( $msg ), 0, 2000 ) ), $r['documents'] ?? null );
		/* translators: %s: an app's name */
		return '**' . sprintf( __( 'From %s:', 'zorderz' ), $app ) . "**\n" . $msg;
	}

	/**
	 * The numbers of the documents an app listed, as openers: a press shows the document under its line (chat-kit.js). One
	 * alone opens by itself when the answer arrives. Only a number the app handed over beside its words, never one the
	 * words merely hold.
	 */
	private static function openers( string $msg, $documents ): string {
		$docs = array_values( array_filter( (array) $documents, static function ( $d ) {
			return is_array( $d ) && in_array( $d['kind'] ?? '', array( 'invoice', 'estimate' ), true ) && ZDZ_Doc_Number::ok( (string) ( $d['number'] ?? '' ) );
		} ) );
		$at   = 0;
		foreach ( $docs as $d ) {
			$n   = '#' . $d['number'];
			$pos = preg_match( '/' . preg_quote( $n, '/' ) . '(?![\p{L}\p{N}-]|[.\/_:][\p{L}\p{N}])/u', $msg, $m, PREG_OFFSET_CAPTURE, $at ) ? (int) $m[0][1] : -1;
			if ( $pos < 0 ) {
				continue;   // left out of the words, or said another way
			}
			$link = '<a href="#" data-zana-doc-kind="' . $d['kind'] . '" data-zana-doc-number="' . esc_attr( $d['number'] ) . '"' . ( 1 === count( $docs ) ? ' data-zana-doc-open="1"' : '' ) . '>' . $n . '</a>';
			$msg  = substr( $msg, 0, $pos ) . $link . substr( $msg, $pos + strlen( $n ) );
			$at   = $pos + strlen( $link );
		}
		return $msg;
	}

	private static function render_refused( array $r ): string {
		if ( ! empty( $r['denied'] ) ) {
			return self::refusal_words( (string) ( $r['reason'] ?? 'tier' ), (string) ( $r['verb'] ?? '' ) );
		}
		$m = (string) ( $r['message'] ?? ( $r['error'] ?? '' ) );
		return '' !== $m ? self::defuse( $m ) : __( 'That did not go through, and nothing was changed.', 'zorderz' );
	}

	/** The app's name for the reader: its registered label, else its id. */
	public static function app_label( string $app ): string {
		if ( '' === $app ) {
			return __( 'the platform', 'zorderz' );
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'get_instance' ) ) {
			$apps = ZDZ_Plugin_API::get_instance()->get_all_apps();
			if ( isset( $apps[ $app ] ) && is_object( $apps[ $app ] ) && method_exists( $apps[ $app ], 'get_config' ) ) {
				$cfg = (array) $apps[ $app ]->get_config();
				$l   = trim( (string) ( $cfg['nm'] ?? ( $cfg['name'] ?? '' ) ) );
				if ( '' !== $l ) {
					return $l;
				}
			}
		}
		return ucwords( str_replace( array( '-', '_' ), ' ', $app ) );
	}

	/**
	 * What a held action IS, in words: the card's line, the record of the press and the note on a spent card. A name the
	 * model wrote is defused, never echoed raw.
	 */
	public static function describe( string $verb, array $args, ?array $row = null ): string {
		$who = '';
		foreach ( array( 'customer', 'name', 'assignee', 'to', 'title' ) as $k ) {
			$v = $args[ $k ] ?? '';
			if ( is_array( $v ) ) {
				$v = trim( (string) ( $v['name'] ?? ( ( $v['first_name'] ?? '' ) . ' ' . ( $v['last_name'] ?? '' ) ) ) );
			}
			if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				$who = mb_substr( trim( (string) $v ), 0, 80 );
				break;
			}
		}
		$what = self::names()[ $verb ] ?? str_replace( array( '.', '_' ), ' ', $verb );
		/* translators: 1: what the action does, 2: for whom */
		return self::defuse( '' !== $who ? sprintf( __( '%1$s (%2$s)', 'zorderz' ), $what, $who ) : $what );
	}

	/** The platform's own changes, as a person would say them after "I can". */
	private static function names(): array {
		return array(
			'agreements.record_paper' => __( 'record an agreement signed on paper', 'zorderz' ),
			'appointment.create'      => __( 'book an appointment', 'zorderz' ),
			'contact.log'             => __( 'log a contact with a customer', 'zorderz' ),
			'doorhangers.plan'        => __( 'plan a door-hanger route', 'zorderz' ),
			'email.send_document'     => __( 'email a document', 'zorderz' ),
			'estimate.attach_email'   => __( 'put an email address on an estimate', 'zorderz' ),
			'estimate.create'         => __( 'make an estimate', 'zorderz' ),
			'estimate.modify'         => __( 'change an estimate', 'zorderz' ),
			'estimate.send'           => __( 'email an estimate to its customer', 'zorderz' ),
			'estimate.stub'           => __( 'make an empty estimate for a lead', 'zorderz' ),
			'jobs.handoff'            => __( 'hand part of a job to someone', 'zorderz' ),
			'lead.assign'             => __( 'give leads to someone', 'zorderz' ),
			'lead.create'             => __( 'add a lead', 'zorderz' ),
			'referrals.close'         => __( 'close a referral', 'zorderz' ),
			'referrals.email'         => __( 'open an email about a referral', 'zorderz' ),
			'referrals.find'          => __( 'search the web for a company to refer a customer to', 'zorderz' ),
			'referrals.vet'           => __( 'mark a company as vetted', 'zorderz' ),
			'survey.exclude'          => __( 'leave a customer out of the surveys', 'zorderz' ),
		);
	}

	/**
	 * What exactly would be done, a line for each thing the action was given, so the person confirms what will happen and
	 * not a summary of it. The words are the model's: one line each, defused, and never more than a card can hold.
	 */
	public static function details( array $args ): string {
		$say = static function ( $v ) use ( &$say ): string {
			if ( is_bool( $v ) ) {
				return $v ? __( 'yes', 'zorderz' ) : __( 'no', 'zorderz' );
			}
			if ( is_array( $v ) ) {
				if ( isset( $v['quantity'], $v['unit_price'] ) && is_scalar( $v['quantity'] ) && is_scalar( $v['unit_price'] ) ) {
					$rest = array_diff_key( $v, array( 'quantity' => 1, 'unit_price' => 1 ) );
					/* translators: 1: how many, 2: what, 3: the price of one */
					return sprintf( __( '%1$s × %2$s at %3$s', 'zorderz' ), $say( $v['quantity'] ), $say( $rest ), $say( $v['unit_price'] ) );
				}
				return implode( ', ', array_filter( array_map( $say, $v ), 'strlen' ) );
			}
			return is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/', ' ', (string) $v ) ) : '';
		};
		$lines = array();
		foreach ( $args as $k => $v ) {
			if ( in_array( $k, array( 'confirmed', 'user_id', 'requesting_user_id', 'session_id' ), true ) ) {
				continue;
			}
			$label = ucfirst( str_replace( '_', ' ', (string) preg_replace( '/_local$/', '', (string) $k ) ) );
			$many  = is_array( $v ) && $v && array_keys( $v ) === range( 0, count( $v ) - 1 ) && is_array( $v[0] );
			foreach ( $many ? $v : array( $v ) as $one ) {
				$words = $say( $one );
				if ( '' !== $words ) {
					$lines[] = '- ' . self::defuse( $label . ': ' . ( mb_strlen( $words ) > 300 ? mb_substr( $words, 0, 299 ) . '…' : $words ) );
				}
			}
		}
		return self::fold( $lines );
	}

	/** The lines an app gave for its action, each on one line of the card. */
	private static function listed( array $lines ): string {
		$lines = array_filter( array_map( static function ( $l ): string {
			return is_scalar( $l ) ? trim( (string) preg_replace( '/\s+/', ' ', (string) $l ) ) : '';
		}, $lines ), 'strlen' );
		return self::fold( array_map( static function ( string $l ): string {
			return '- ' . self::defuse( mb_strlen( $l ) > 300 ? mb_substr( $l, 0, 299 ) . '…' : $l );
		}, array_values( $lines ) ) );
	}

	/** The most of a letter that a card shows: as long as the longest one an app sends from here (ZIB_Chat_Document::MAX_BODY). */
	const MAX_LETTER = 4000;

	/** The words that would go out, whole and set apart as they are written. Of a longer letter the card says how much of it is not shown. */
	private static function quoted( string $text ): string {
		$text = trim( str_replace( "\r", '', $text ) );
		if ( '' === $text ) {
			return '';
		}
		$more = mb_strlen( $text ) - self::MAX_LETTER;
		$text = self::defuse( $more > 0 ? rtrim( mb_substr( $text, 0, self::MAX_LETTER ) ) : $text );
		return "\n> " . str_replace( "\n", "\n> ", $text ) . "\n\n"
			/* translators: %d: how many letters of an email are not shown */
			. ( $more > 0 ? sprintf( __( 'The letter goes on: %d more characters are not shown here. Open it in its app to read all of it.', 'zorderz' ), $more ) . "\n\n" : '' );
	}

	/** At most as many lines as a card can hold, the rest as a number. */
	private static function fold( array $lines ): string {
		if ( count( $lines ) > 25 ) {
			/* translators: %d: how many more lines there are */
			$lines = array_merge( array_slice( $lines, 0, 24 ), array( '- ' . sprintf( __( 'and %d more', 'zorderz' ), count( $lines ) - 24 ) ) );
		}
		return $lines ? implode( "\n", $lines ) . "\n" : '';
	}

	/** Anything marker-shaped in model text, broken so echoing it cannot arm a verb or draw a card. */
	public static function defuse( string $text ): string {
		return (string) preg_replace( '/\[(\/?\s*Z[A-Z]*_[A-Z0-9_]+)(?::[^\]]*)?\s*\]/i', '($1)', $text );
	}

	/** One more held write for this verb and person this hour? (Counted when it is.) */
	private static function rate_ok( string $verb, int $uid ): bool {
		$key = 'zana_mcap_' . substr( md5( $verb ), 0, 10 ) . '_' . $uid . '_' . (int) floor( time() / 3600 );
		$n   = (int) get_transient( $key );
		if ( $n >= self::RATE_CAP ) {
			return false;
		}
		set_transient( $key, $n + 1, 3660 );
		return true;
	}

	/* ───────────────────────────── the store ───────────────────────────── */

	public static function row_key( int $uid, int $sid, string $id ): string {
		return self::PREFIX . $uid . '_' . $sid . '_' . preg_replace( '/[^a-f0-9]/i', '', $id );
	}

	public static function index_key( int $uid, int $sid ): string {
		return self::IDX_PREFIX . $uid . '_' . $sid;
	}

	/**
	 * Canonical form of an argument set: keys sorted at every depth (maps only — a list keeps its order), strings
	 * trimmed, so the same payload with its keys in another order is the same action.
	 */
	public static function normalize_args( array $args ): array {
		$out = array();
		foreach ( $args as $k => $v ) {
			$out[ $k ] = is_array( $v ) ? self::normalize_args( $v ) : ( is_string( $v ) ? trim( $v ) : $v );
		}
		if ( array_keys( $out ) !== range( 0, count( $out ) - 1 ) ) {
			ksort( $out, SORT_STRING );
		}
		return $out;
	}

	/** Hold a previewed write. Returns its id, or '' when nothing was stored (the shared device, no person, no chat). */
	public static function store( int $uid, int $sid, string $verb, array $args, string $preview = '', bool $is_kiosk = false, int $msg_id = 0 ): string {
		if ( $is_kiosk || $uid <= 0 || $sid <= 0 || '' === $verb ) {
			return '';
		}
		$now = time();
		$id  = bin2hex( random_bytes( 16 ) );
		$row = array(
			'id'          => $id,
			'verb'        => $verb,
			'args'        => self::normalize_args( $args ),
			'preview'     => $preview,
			'user_id'     => $uid,
			'session_id'  => $sid,
			'created_at'  => $now,
			'expires_at'  => $now + self::TTL,
			'consumed_at' => 0,
			'msg_id'      => $msg_id,
		);
		set_transient( self::row_key( $uid, $sid, $id ), $row, self::TTL );
		$idx   = self::read_index( $uid, $sid );
		$idx[] = $id;
		if ( count( $idx ) > self::MAX_PENDING ) {
			foreach ( array_splice( $idx, 0, count( $idx ) - self::MAX_PENDING ) as $old ) {
				delete_transient( self::row_key( $uid, $sid, $old ) );
			}
		}
		self::write_index( $uid, $sid, $idx );
		return $id;
	}

	/** One live row, or null. */
	public static function get_row( int $uid, int $sid, string $id ): ?array {
		return self::read_row( $uid, $sid, $id );
	}

	/** Take the row and burn it: returned exactly once; every later call for the same id gets null. */
	public static function consume( int $uid, int $sid, string $id ): ?array {
		$row = self::read_row( $uid, $sid, $id );
		if ( null === $row ) {
			return null;
		}
		if ( ! self::claim( $uid, $sid, $id ) ) {
			error_log( 'ZANA_Actions: a second request tried to consume a held action while the first held it; refused.' );
			return null;
		}
		// burn first, hand back second: a lost commit is recoverable, a double one is not
		delete_transient( self::row_key( $uid, $sid, $id ) );
		self::write_index( $uid, $sid, array_values( array_diff( self::read_index( $uid, $sid ), array( $id ) ) ) );
		$row['consumed_at'] = time();
		return $row;
	}

	/** Cancel: the row goes, nothing runs. */
	public static function cancel( int $uid, int $sid, string $id ): bool {
		if ( null === self::read_row( $uid, $sid, $id ) ) {
			return false;
		}
		delete_transient( self::row_key( $uid, $sid, $id ) );
		self::write_index( $uid, $sid, array_values( array_diff( self::read_index( $uid, $sid ), array( $id ) ) ) );
		return true;
	}

	/**
	 * A person pressed Confirm. Runs the held write from its STORED arguments, after asking the registry again.
	 *
	 * @return array{success:bool,message:string}
	 */
	public static function confirm( int $uid, int $sid, string $id ): array {
		$fail = function ( $m ) { return array( 'success' => false, 'message' => $m ); };
		if ( $uid <= 0 || (int) get_current_user_id() !== $uid ) {
			return $fail( __( 'You need to be signed in for that.', 'zorderz' ) );
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return $fail( self::refusal_words( 'privacy_view', '' ) );
		}
		$row = self::consume( $uid, $sid, $id );
		if ( null === $row ) {
			return $fail( __( 'That preview has expired or was already used. Ask again and I\'ll show it again.', 'zorderz' ) );
		}
		$verb = (string) $row['verb'];
		$why  = self::why_not( $verb, $uid );
		$c    = self::get( $verb );
		if ( '' !== $why || ! $c || empty( $c['side_effect'] ) || ! is_callable( $c['callback'] ?? null ) ) {
			self::record( $uid, $verb, (string) $row['preview'], false );
			return $fail( self::refusal_words( '' !== $why ? $why : 'unknown', $verb ) );
		}
		$args = (array) $row['args'];
		foreach ( array( 'user_id', 'requesting_user_id', 'is_kiosk', 'tier', 'confirmed' ) as $k ) {
			unset( $args[ $k ] );
		}
		$args['user_id']            = $uid;
		$args['requesting_user_id'] = $uid;
		$args['is_kiosk']           = false;   // the shared device never holds a row (why_not refused it above too)
		$args['tier']               = class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::bridge_tier( $uid ) : '';
		$args['confirmed']          = true;    // the person pressed Confirm: that IS the confirmation
		self::$pressing = $verb;
		try {
			$r = call_user_func( $c['callback'], $args );
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Actions: ' . $verb . ' failed on Confirm - ' . get_class( $e ) );
			$r = array( 'success' => false );
		} finally {
			self::$pressing = '';
		}
		$ok = self::went_through( $r );
		self::record( $uid, $verb, (string) $row['preview'], $ok );
		$msg = self::said_by( $r );
		if ( ! $ok && '' !== $msg && ! empty( $r['needs_clarify'] ) ) {
			$msg .= ' ' . __( 'Nothing was done: ask again with that.', 'zorderz' );
		}
		return array(
			'success' => $ok,
			'message' => self::defuse( '' !== $msg ? $msg : ( $ok ? __( 'Done.', 'zorderz' ) : __( 'That did not go through.', 'zorderz' ) ) ),
		) + self::opened_by( $r, $ok ) + ( $ok && 0 === strpos( $verb, 'estimate.' ) && is_array( $r ) && ZDZ_Doc_Number::ok( (string) ( $r['number'] ?? '' ) ) ? array( 'document' => array( 'kind' => 'estimate', 'number' => (string) $r['number'] ) ) : array() );
	}

	/** What a done action opens for the person: a draft in their mail program, or the Email app's composer. Nothing else of the app's answer travels. */
	private static function opened_by( $r, bool $ok ): array {
		$out = array();
		if ( $ok && is_string( $r['href'] ?? null ) && 0 === stripos( $r['href'], 'mailto:' ) ) {
			$out['open_href'] = $r['href'];
		}
		if ( $ok && 'inbox' === ( $r['mode'] ?? '' ) && preg_match( '/^[a-f0-9]{32}$/', (string) ( $r['token'] ?? '' ) ) ) {
			$out['open_app'] = array( 'app' => preg_replace( '/[^a-z0-9\-]/', '', (string) ( $r['app'] ?? 'inbox' ) ), 'handoff' => (string) $r['token'] );
		}
		return $out;
	}

	/**
	 * A person pressed "Open in <app>" on a held action: the app takes the stored arguments over and the person finishes it
	 * there. Nothing is done here. The card is spent only when the app took it, so a failed press leaves Confirm as it was; a
	 * card that was used while the app was asked opens nothing.
	 *
	 * @return array{success:bool,message:string,open_app?:array,spent?:bool}
	 */
	public static function open_instead( int $uid, int $sid, string $id ): array {
		$gone = array( 'success' => false, 'spent' => true, 'message' => __( 'That preview has expired or was already used. Ask again and I\'ll show it again.', 'zorderz' ) );
		if ( $uid <= 0 || (int) get_current_user_id() !== $uid || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return array( 'success' => false, 'message' => self::refusal_words( $uid > 0 ? 'privacy_view' : 'signed_out', '' ) );
		}
		$row = self::read_row( $uid, $sid, $id );
		if ( null === $row ) {
			return $gone;
		}
		$verb = (string) $row['verb'];
		$why  = self::why_not( $verb, $uid );
		$c    = self::get( $verb );
		if ( '' !== $why || ! $c || ! is_callable( $c['instead'] ?? null ) ) {
			return array( 'success' => false, 'message' => self::refusal_words( '' !== $why ? $why : 'unknown', $verb ) );
		}
		try {
			$r = call_user_func( $c['instead'], array( 'user_id' => $uid, 'requesting_user_id' => $uid, 'is_kiosk' => false ) + (array) $row['args'] );
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Actions: ' . $verb . ' could not be opened in its app (' . get_class( $e ) . ').' );
			$r = null;
		}
		$open = self::opened_by( $r, self::went_through( $r ) );
		if ( ! $open ) {
			$m = self::said_by( $r );
			return array( 'success' => false, 'message' => self::defuse( '' !== $m ? $m : __( 'That could not be opened just now.', 'zorderz' ) ) );
		}
		if ( null === self::consume( $uid, $sid, $id ) ) {
			return $gone;
		}
		self::record( $uid, $verb, (string) $row['preview'] . ' (' . __( 'opened in the app', 'zorderz' ) . ')', true );
		$m = self::said_by( $r );
		return array( 'success' => true, 'message' => self::defuse( '' !== $m ? $m : __( 'Opened in the app.', 'zorderz' ) ) ) + $open;
	}

	/** Every press is recorded: who, which verb, what it said it would do, and whether it went through. */
	private static function record( int $uid, string $verb, string $preview, bool $ok ): void {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( $uid, 'chat_action_confirmed', mb_substr( $preview, 0, 200 ), ZANA_LLM_Client::CALLER, array( 'verb' => $verb, 'ok' => $ok ) );
		}
	}

	/**
	 * Lookups that hand data to another app, or that the chat asks in a way of its own (its chart and records requests).
	 * A person has no use for their answer, so the model is not told of them.
	 */
	const NOT_ASKED = array(
		'agreements.record_paper',   // goes by the app's own number of an estimate, which nobody in a chat knows: recorded in Agreements
		'ask.quick', 'charts.gated_customers', 'charts.prospect', 'charts.records', 'charts.run', 'charts.survey', 'charts.walk_facts', 'chat.push_setup', 'clients.contacts',
		'doorhangers.area_houses', 'doorhangers.area_roads', 'doorhangers.hung_streets', 'estimate.card', 'estimate.contact_for', 'invoices.paid_recent', 'jobs.installs_near', 'jobs.sign_homes',
		'ledger.home_figures', 'ledger.lead_customers', 'messaging.push_setup', 'routeplanner.gate_codes', 'routeplanner.street_tags', 'routeplanner.zones',
		'territories.map', 'territories.preview_route', 'territories.route_for', 'writing.voice_for',
	);

	/** What the model must know to ask for a lookup whose own summary does not say it: what it is, and its arguments. */
	const HOW = array(
		'appointment.create'  => 'Book an appointment on the asker\'s calendar. Args: {"title","start_local":"YYYY-MM-DD HH:MM","end_local":"YYYY-MM-DD HH:MM","location"}.',
		'availability.lookup' => 'When a teammate is busy (or the whole team, without a name). Args: {"query":"a teammate\'s name","start":"YYYY-MM-DD","end":"YYYY-MM-DD"}; without dates, the next seven days.',
		'commission.calc'     => 'One person\'s commission for a period. Args: {"subject":"a name, or me","period":"this month"} or {"subject","date_start":"YYYY-MM-DD","date_end":"YYYY-MM-DD"}.',
		'contact.log'         => 'Args: {"channel":"call","outcome":"reached or attempt","lead_id":the lead\'s number,"note"}.',
		'contact.lookup'      => 'A customer\'s phone, email and address. Args: {"query":"name"}.',
		'doorhangers.lookup'  => 'Args: {"address":"100 Main St"}.',
		'doorhangers.plan'    => 'Args: {"streets":["Example Dr"],"city","zip","for":"me, or the name the person gave","due_by":"YYYY-MM-DD","hours":"9-11, 15-18","houses":how many at most,"piece":"what is hung","notes"}. Only when the person asks for a route; the streets and the name come from their words.',
		'hours.lookup'        => 'Args: {"period":"today, yesterday, this_week, last_week, this_month, last_month or this_year"}.',
		'lead.assign'         => 'Gives leads to a person. Args: {"assignee":"a name, or me","leads":[the numbers of leads as lead.find listed them in this chat]}. Never make up a number: without a list, ask lead.find first.',
		'lead.create'         => 'A new lead in the CRM, no estimate. Args: {"customer":{"first_name","last_name","organization","email","phone","street","city","state","zip"},"items":[{"description","quantity","dimensions","notes"}],"notes","salesperson","estimate_number":"only when an estimate exists already"}.',
		'jobs.handoff'        => 'Args: {"assignee":"a name, initials, or me","component":"which part","customer_name","source_ref":"the estimate\'s number","qty","notes"}.',
		'jobs.project_lookup' => 'For any question about where one job or project stands. Args: {"query":"the customer, part of the address, or the project\'s code"}.',
		'lead.find'           => 'A list of leads. Args, each optional: {"city","territory","contact_status","assigned_to":"initials","within_days":30}.',
		'lead.lookup'         => 'One customer\'s leads and where they stand. Args: {"customer":"name"}.',
		'roles.who_can'       => 'Args: {"query":"the item or the work","person"}.',
		'schedule.lookup'     => 'The appointments on the asker\'s calendar (for an administrator, on a named teammate\'s). Args: {"start":"YYYY-MM-DD","end":"YYYY-MM-DD","query":"a teammate\'s name"}; without dates, the next seven days.',
		'stock.lookup'        => 'Args: {"query":"the item"}.',
		'survey.counts'       => 'How the satisfaction surveys went: customers called, reached, review emails sent, reviews left. Args: {"from":"YYYY-MM-DD","to":"YYYY-MM-DD","reviews":how many of the newest reviews to list, only when the person asks to read some}; without dates, this month.',
		'survey.exclude'      => 'Args: {"customer":"name","email","reason":"why, in the person\'s words"}. A reason is needed: ask for it when they gave none.',
		'survey.lookup'       => 'Args: {"query":"the customer\'s name"}.',
		'territories.for_zip' => 'Args: {"zip"}.',
		'territories.of_person' => 'Args: {"person":"me"}.',
	);

	/** The verbs this person may use from the chat, for the prompt: [ verb => { summary, writes } ]. */
	public static function available( int $uid ): array {
		$out = array();
		if ( ! class_exists( 'ZDZ_Capabilities' ) ) {
			return $out;
		}
		foreach ( ZDZ_Capabilities::all() as $verb => $c ) {
			if ( ! in_array( $verb, self::NOT_ASKED, true ) && '' === ZDZ_Capabilities::why_not( $verb, $uid ) ) {
				$out[ $verb ] = array( 'summary' => (string) $c['summary'], 'writes' => ! empty( $c['side_effect'] ) );
			}
		}
		return $out;
	}

	/** The prompt's section on actions ('' when the person may use none). */
	public static function prompt_block( int $uid, bool $no_writes = false ): string {
		$verbs = self::available( $uid );
		if ( ! $verbs ) {
			return '';
		}
		$lines = array();
		foreach ( $verbs as $verb => $v ) {
			if ( $no_writes && $v['writes'] ) {
				continue;
			}
			$lines[] = '- ' . $verb . ( $v['writes'] ? ' (changes something: the person confirms it)' : ' (looks something up)' )
				. rtrim( ': ' . trim( mb_substr( $v['summary'], 0, 240 ) . ' ' . ( self::HOW[ $verb ] ?? '' ) ), ': ' );
		}
		if ( ! $lines ) {
			return '';
		}
		return "APP ACTIONS (what you may ask an app to do; only these):\n" . implode( "\n", $lines ) . "\n"
			. 'To ask for one, write exactly ' . ZANA_Markers::ACTION_OPEN . '{"verb":"<verb>","args":{…}}' . ZANA_Markers::ACTION_CLOSE
			. ' on its own line. You never do the action yourself: a lookup is shown to the person as the app answers it, and anything that changes something waits for the person to press Confirm. Never say it is done.';
	}

	/* ───────────────────────────── internals ───────────────────────────── */

	/**
	 * The atomic half of consume(): one winner per action id, ever. INSERT IGNORE against the options table's unique
	 * name is the portable atomic primitive WordPress has; exactly one caller gets one row. The row stays as the record
	 * that this id was spoken for (sweep_claims() clears old ones). Without a database handle the claim cannot be made
	 * atomically, so the commit does not happen: a refused press can be repeated, a double write cannot be undone.
	 */
	private static function claim( int $uid, int $sid, string $id ): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! isset( $wpdb->options ) ) {
			return false;
		}
		$name = self::CLAIM . md5( $uid . ':' . $sid . ':' . $id );
		$n    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
		if ( 1 === (int) $n ) {
			self::sweep_claims();
			return true;
		}
		return false;
	}

	private static function sweep_claims(): void {
		global $wpdb;
		if ( 1 !== mt_rand( 1, 50 ) || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! isset( $wpdb->options ) ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %s", '\_zana\_pact\_claim\_%', (string) ( time() - self::TTL * 6 ) ) );
	}

	private static function read_index( int $uid, int $sid ): array {
		$idx = get_transient( self::index_key( $uid, $sid ) );
		return is_array( $idx ) ? array_values( array_filter( $idx, 'is_string' ) ) : array();
	}

	private static function write_index( int $uid, int $sid, array $idx ): void {
		if ( ! $idx ) {
			delete_transient( self::index_key( $uid, $sid ) );
			return;
		}
		set_transient( self::index_key( $uid, $sid ), array_values( $idx ), self::TTL );
	}

	/** A row, or null when it is missing, malformed, expired, consumed, or not this person's and chat's. */
	private static function read_row( int $uid, int $sid, string $id ): ?array {
		if ( '' === $id || ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return null;
		}
		$row = get_transient( self::row_key( $uid, $sid, $id ) );
		if ( ! is_array( $row ) || ! isset( $row['verb'], $row['args'], $row['expires_at'] ) ) {
			return null;
		}
		// the row's own clock, not the transient's: a stale cache must never bring a commit back
		if ( (int) $row['expires_at'] <= time() || ! empty( $row['consumed_at'] ) ) {
			return null;
		}
		if ( (int) ( $row['user_id'] ?? 0 ) !== $uid || (int) ( $row['session_id'] ?? 0 ) !== $sid ) {
			return null;
		}
		return $row;
	}
}
